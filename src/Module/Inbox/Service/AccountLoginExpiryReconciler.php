<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Inbox\Entity\InboxAccountLoginExpiry;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Messenger\NotifyInboxOwner;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxAccountLoginExpiryRepository;
use App\Module\Inbox\Repository\InboxItemRepository;
use App\Module\Project\Entity\Project;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keeps one open notice for each account of a bridge that follows the project, while its login is near its expiry or
 * past it. A login that already failed is the case of AccountLoginReconciler, so the two never hold for one report.
 * The notice links no card. Running it twice changes nothing, so any trigger may ask again.
 */
final readonly class AccountLoginExpiryReconciler
{
    /** How long before the expiry of a login its notice opens. */
    public const string WARNING_WINDOW = '+3 days';

    public function __construct(
        private EntityManagerInterface $em,
        private BridgeRepository $bridges,
        private InboxAccountLoginExpiryRepository $inboxAccountLoginExpiries,
        private InboxItemRepository $inboxItems,
        private InboxItemCloser $closer,
        private InboxSearchIndexer $searchIndexer,
        private InboxChangedPublisher $inboxChanged,
        private InboxAvailability $inbox,
        private AccountLoginExpiryText $text,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }

    public function reconcile(Project $project): void
    {
        $outcome = $this->em->wrapInTransaction(function () use ($project): ?bool {
            $this->em->lock($project, LockMode::PESSIMISTIC_WRITE);

            $now = self::whole($this->clock->now());
            $enabled = $this->inbox->isEnabled();
            $episodes = $this->inboxAccountLoginExpiries->findOpenForProject($project);

            // Doctrine inserts before it updates, so an episode whose item closed elsewhere must end first.
            // A dismissed item keeps its episode until the fact ends.
            $ended = false;
            foreach ($episodes as $key => $episode) {
                if (InboxItemState::Open !== $episode->item->state && !$episode->item->isDismissed()) {
                    $episode->endedAt = $now;
                    unset($episodes[$key]);
                    $ended = true;
                }
            }
            if ($ended) {
                $this->em->flush();
            }

            if (!$enabled && [] === $episodes) {
                return null;
            }

            $followers = $this->bridges->findFollowingProjectAsStored($project);
            $until = $now->modify(self::WARNING_WINDOW);
            $expiring = $enabled ? self::expiring($followers, $until) : [];

            $closed = false;
            $opened = false;
            $edited = false;
            $reindex = [];

            foreach ($episodes as $key => $episode) {
                if (isset($expiring[$key]) || ($enabled && self::hasUnreadLogin($episode, $followers))) {
                    continue;
                }
                $this->close($episode, $enabled, $followers, $until, $now);
                $closed = true;
            }

            foreach ($expiring as $key => ['bridge' => $bridge, 'account' => $account, 'expiresAt' => $expiresAt]) {
                $episode = $episodes[$key] ?? null;
                if (null === $episode) {
                    $item = $this->open($project, $bridge, $account, $expiresAt, $now);
                    // The next item number reads the database, so the item must reach it first.
                    $this->em->flush();
                    $opened = true;
                    $reindex[] = $item;
                    continue;
                }
                if (!$episode->item->isDismissed() && $this->edit($episode->item, $bridge, $account, $expiresAt, $now)) {
                    $edited = true;
                    $reindex[] = $episode->item;
                }
            }

            if (!$closed && !$opened && !$edited) {
                return null;
            }
            $this->em->flush();
            foreach ($reindex as $item) {
                $this->searchIndexer->index($item);
            }

            return $closed || $opened;
        });

        if (true === $outcome) {
            $this->inboxChanged->changed($project);
        } elseif (false === $outcome) {
            $this->inboxChanged->pageChanged($project);
        }
    }

    /**
     * The accounts whose last heartbeat reports a login that expires by the moment, or expired, and that does not
     * fail for that reason. A quiet bridge counts, because its last report is still the best fact.
     *
     * @param array<string, Bridge> $followers
     *
     * @return array<string, array{bridge: Bridge, account: string, expiresAt: \DateTimeImmutable}> by InboxAccountLoginExpiry::keyOf()
     */
    private static function expiring(array $followers, \DateTimeImmutable $until): array
    {
        $expiring = [];
        foreach ($followers as $bridge) {
            foreach ($bridge->accounts ?? [] as $row) {
                $loginFailed = 'failing' === $row['state'] && Bridge::ACCOUNT_CAUSE_LOGIN === ($row['cause'] ?? null);
                if ($loginFailed || !isset($row['loginExpiresAt'])) {
                    continue;
                }
                $expiresAt = new \DateTimeImmutable($row['loginExpiresAt']);
                if ($expiresAt <= $until) {
                    $expiring[InboxAccountLoginExpiry::keyOf($bridge->id, $row['name'])] = ['bridge' => $bridge, 'account' => $row['name'], 'expiresAt' => $expiresAt];
                }
            }
        }
        ksort($expiring);

        return $expiring;
    }

    /**
     * Whether a following bridge reports the account as failing, for another cause than the login, with no date. A
     * restarted bridge has no date until a check reads the login, so such a row says nothing about the date.
     *
     * @param array<string, Bridge> $followers
     */
    private static function hasUnreadLogin(InboxAccountLoginExpiry $episode, array $followers): bool
    {
        $bridge = $followers[$episode->bridgeId->toRfc4122()] ?? null;

        return array_any(
            $bridge->accounts ?? [],
            static fn (array $row): bool => $row['name'] === $episode->account
                && 'failing' === $row['state']
                && Bridge::ACCOUNT_CAUSE_LOGIN !== ($row['cause'] ?? null)
                && !isset($row['loginExpiresAt']),
        );
    }

    private function open(Project $project, Bridge $bridge, string $account, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): InboxItem
    {
        $item = new InboxItem(
            project: $project,
            number: $this->inboxItems->nextNumber($project),
            kind: InboxItemKind::Notice,
            title: $this->text->title($account, $bridge->label, $expiresAt, $now),
            blocking: false,
            origin: InboxAskOrigin::Loupe,
            body: $this->text->body($account, $bridge->label, $expiresAt, $now),
            createdAt: $now,
            searchLanguage: $project->searchLanguage,
        );
        $this->em->persist($item);
        $this->em->persist(new InboxAccountLoginExpiry($project, $item, $bridge->id, $account, $now));
        // The Doctrine transport commits the message with the notice.
        $this->bus->dispatch(new NotifyInboxOwner(($item->id ?? throw new \LogicException('A persisted item has an id.'))->toRfc4122(), NotifyInboxOwnerKind::Notice));

        return $item;
    }

    /** Writes the title and the body again when the text changed. */
    private function edit(InboxItem $item, Bridge $bridge, string $account, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): bool
    {
        $title = $this->text->title($account, $bridge->label, $expiresAt, $now);
        $body = $this->text->body($account, $bridge->label, $expiresAt, $now);
        if ($title === $item->title && $body === $item->body) {
            return false;
        }

        $item->title = $title;
        $item->body = $body;
        $item->updatedAt = $now;

        return true;
    }

    /**
     * The notice is resolved when a bridge that still follows the project reports a date past the window for the
     * account, and the login did not fail. Any other end of the fact cancels it. A dismissed item keeps its state.
     *
     * @param array<string, Bridge> $followers
     */
    private function close(InboxAccountLoginExpiry $episode, bool $enabled, array $followers, \DateTimeImmutable $until, \DateTimeImmutable $now): void
    {
        $bridge = $followers[$episode->bridgeId->toRfc4122()] ?? null;
        $moved = $enabled && array_any(
            $bridge->accounts ?? [],
            static fn (array $row): bool => $row['name'] === $episode->account
                && !('failing' === $row['state'] && Bridge::ACCOUNT_CAUSE_LOGIN === ($row['cause'] ?? null))
                && isset($row['loginExpiresAt'])
                && new \DateTimeImmutable($row['loginExpiresAt']) > $until,
        );

        $this->closer->close($episode->item, $moved ? InboxItemState::Resolved : InboxItemState::Cancelled, InboxCloser::Loupe, InboxCloseCause::FactEnded, null, $now);
        $episode->endedAt = $now;
    }

    /** Whole seconds, like the stored columns. */
    private static function whole(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'), (int) $moment->format('s'));
    }
}
