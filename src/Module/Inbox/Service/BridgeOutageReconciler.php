<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Board\Entity\Card;
use App\Module\Board\Repository\CardRepository;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\WorkTakers;
use App\Module\Bridge\ValueObject\FailingAccount;
use App\Module\Bridge\ValueObject\RefusedTaker;
use App\Module\Bridge\ValueObject\WorkTakerReading;
use App\Module\Bridge\ValueObject\WorkTakerState;
use App\Module\Inbox\Entity\InboxAccountLogin;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxBridgeOutage;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Messenger\NotifyInboxOwner;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxAccountLoginRepository;
use App\Module\Inbox\Repository\InboxBridgeOutageRepository;
use App\Module\Inbox\Repository\InboxItemRepository;
use App\Module\Project\Entity\Project;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Keeps one open notice per project while work has waited a set time with no
 * bridge online that could take it, and closes it when a bridge is back or the
 * waiting work ended. Running it twice changes nothing, so any trigger may ask again.
 *
 * The switches of the card waits do not gate this notice. Before the outage case it
 * runs the login case of AccountLoginReconciler, because the notice leaves out the
 * work that a login alert holds, and the expiry case of AccountLoginExpiryReconciler,
 * which yields to that alert. After it, it runs the account limit case of AccountLimitReconciler.
 */
final readonly class BridgeOutageReconciler
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkRequestRepository $workRequests,
        private WorkTakers $workTakers,
        private CardRepository $cards,
        private InboxBridgeOutageRepository $inboxBridgeOutages,
        private InboxAccountLoginRepository $inboxAccountLogins,
        private InboxItemRepository $inboxItems,
        private InboxItemCloser $closer,
        private InboxSearchIndexer $searchIndexer,
        private InboxChangedPublisher $inboxChanged,
        private InboxAvailability $inbox,
        private AccountLoginReconciler $accountLogins,
        private AccountLoginExpiryReconciler $accountLoginExpiries,
        private AccountLimitReconciler $accountLimits,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private MessageBusInterface $bus,

        #[Autowire(param: 'app.inbox.bridge_outage_after_minutes')]
        private int $afterMinutes,

        #[Autowire(param: 'kernel.default_locale')]
        private string $locale,
    ) {
    }

    public function reconcile(Project $project): void
    {
        $this->accountLogins->reconcile($project);
        $this->accountLoginExpiries->reconcile($project);

        $outcome = $this->em->wrapInTransaction(function () use ($project): ?bool {
            $this->em->lock($project, LockMode::PESSIMISTIC_WRITE);

            $now = self::whole($this->clock->now());
            $enabled = $this->inbox->isEnabled();
            $outage = $this->inboxBridgeOutages->findOpenForProject($project);

            // Doctrine inserts before it updates, so an outage whose item closed
            // elsewhere must end in the database before a new one is inserted.
            // A dismissed item keeps its outage until the outage ends.
            if (null !== $outage && InboxItemState::Open !== $outage->item->state && !$outage->item->isDismissed()) {
                $outage->endedAt = $now;
                $outage = null;
                $this->em->flush();
            }

            $readings = $enabled ? $this->readings($project) : [];
            $held = $this->heldByLoginAlert($project, $readings);
            $withoutTaker = array_diff_key($this->withoutTaker($readings), $held);
            // The cards that only a login alert reports now, so the notice no longer names them.
            $moved = array_diff_key(self::subjectIds($held), self::subjectIds($withoutTaker));
            if (null !== $outage && [] === $withoutTaker) {
                $this->close($outage, $enabled, array_keys($moved), $now);
                $this->em->flush();

                return true;
            }

            // The delay decides when the notice opens. The notice then lists every waiting card at once.
            $cards = $this->cardsOf($project, $withoutTaker);
            if ([] === $cards) {
                return null;
            }

            $expired = array_values(array_unique(array_merge(...array_map(static fn (array $row): array => $row['reading']->expiredTakers, array_values($withoutTaker)))));
            sort($expired);
            $refused = self::refusedOf($withoutTaker);
            $failing = self::failingOf($withoutTaker);
            $online = array_any($withoutTaker, static fn (array $row): bool => WorkTakerState::NotCapable === $row['reading']->state);
            // Some waiting request has no line that names its cause.
            $unexplained = array_any($withoutTaker, static fn (array $row): bool => [] === $row['reading']->failingAccounts && [] === $row['reading']->refusedTakers);

            if (null === $outage) {
                $cutoff = $now->modify(\sprintf('-%d minutes', $this->afterMinutes));
                $due = array_filter($withoutTaker, static fn (array $row): bool => $row['reading']->noTakerSince <= $cutoff
                    && isset($cards[$row['request']->subjectId->toRfc4122()]));
                if ([] === $due) {
                    return null;
                }

                $outage = $this->open($project, $cards, self::earliest($due), $now, $online, $expired, $failing, $refused, $unexplained);
                $this->em->flush();
                $this->searchIndexer->index($outage->item);

                return true;
            }

            if ($outage->item->isDismissed() || !$this->extend($outage->item, $cards, $moved, $now, $online, $expired, $failing, $refused, $unexplained)) {
                return null;
            }
            $this->em->flush();
            $this->searchIndexer->index($outage->item);

            return false;
        });

        if (true === $outcome) {
            $this->inboxChanged->changed($project);
        } elseif (false === $outcome) {
            $this->inboxChanged->pageChanged($project);
        }

        // The second case: an account at its hard limit that holds open work of the project.
        $this->accountLimits->reconcile($project);
    }

    /** @return array<string, array{request: WorkRequest, reading: WorkTakerReading}> keyed by the id of the request */
    private function readings(Project $project): array
    {
        $byId = [];
        foreach ($this->workRequests->findOpenOfCardsInProject($project) as $request) {
            $byId[($request->id ?? throw new \LogicException('A stored request has an id.'))->toRfc4122()] = $request;
        }

        $rows = [];
        foreach ($this->workTakers->forRequests($project, array_values($byId)) as $requestId => $reading) {
            $rows[$requestId] = ['request' => $byId[$requestId], 'reading' => $reading];
        }

        return $rows;
    }

    /**
     * The requests that name an account with an expired login which has an open login alert, dismissed or not. The
     * alert reports them, so the notice does not.
     *
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $readings
     *
     * @return array<string, array{request: WorkRequest, reading: WorkTakerReading}>
     */
    private function heldByLoginAlert(Project $project, array $readings): array
    {
        $alerts = $this->inboxAccountLogins->findOpenForProject($project);

        return array_filter($readings, static fn (array $row): bool => array_any(
            $row['reading']->failingAccounts,
            static fn (FailingAccount $account): bool => Bridge::ACCOUNT_CAUSE_LOGIN === $account->cause
                && isset($alerts[InboxAccountLogin::keyOf($account->bridgeId, $account->account)]),
        ));
    }

    /**
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $rows
     *
     * @return array<string, true> by the RFC 4122 id of the subject
     */
    private static function subjectIds(array $rows): array
    {
        return array_fill_keys(array_map(static fn (array $row): string => $row['request']->subjectId->toRfc4122(), array_values($rows)), true);
    }

    /**
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $readings
     *
     * @return array<string, array{request: WorkRequest, reading: WorkTakerReading}>
     */
    private function withoutTaker(array $readings): array
    {
        return array_filter($readings, static fn (array $row): bool => \in_array($row['reading']->state, [WorkTakerState::None, WorkTakerState::NotCapable], true));
    }

    /**
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $rows
     *
     * @return array<string, Card> card id => card, in card number order
     */
    private function cardsOf(Project $project, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row['request']->subjectId->toRfc4122()] = $row['request']->subjectId;
        }

        $cards = [];
        foreach ($this->cards->findByIdsInProject($project, array_values($ids)) as $card) {
            $cards[($card->id ?? throw new \LogicException('A stored card has an id.'))->toRfc4122()] = $card;
        }
        uasort($cards, static fn (Card $a, Card $b): int => $a->number <=> $b->number);

        return $cards;
    }

    /**
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $rows
     */
    private static function earliest(array $rows): \DateTimeImmutable
    {
        $earliest = null;
        foreach ($rows as $row) {
            if (null === $earliest || $row['reading']->noTakerSince < $earliest) {
                $earliest = $row['reading']->noTakerSince;
            }
        }

        return $earliest ?? throw new \LogicException('A notice opens for at least one waiting request.');
    }

    /**
     * Each refused bridge once, whatever the number of requests it was refused.
     *
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $rows
     *
     * @return list<RefusedTaker>
     */
    private static function refusedOf(array $rows): array
    {
        $refused = [];
        foreach ($rows as $row) {
            foreach ($row['reading']->refusedTakers as $taker) {
                $refused[$taker->label."\0".$taker->account."\0".(int) $taker->versionGap] = $taker;
            }
        }
        ksort($refused);

        return array_values($refused);
    }

    /**
     * Each failed account once for each of its notice lines, whatever the number of requests it holds back.
     *
     * @param array<string, array{request: WorkRequest, reading: WorkTakerReading}> $rows
     *
     * @return list<FailingAccount>
     */
    private static function failingOf(array $rows): array
    {
        $failing = [];
        foreach ($rows as $row) {
            foreach ($row['reading']->failingAccounts as $account) {
                // The escaped form is equal exactly when the shown lines are equal.
                $failing[$account->label."\0".$account->account."\0".MarkdownLiteral::line($account->reason)."\0".(int) $account->temporary] = $account;
            }
        }
        ksort($failing);

        return array_values($failing);
    }

    /**
     * @param array<string, Card>  $cards
     * @param list<string>         $expired
     * @param list<FailingAccount> $failing
     * @param list<RefusedTaker>   $refused
     */
    private function open(Project $project, array $cards, \DateTimeImmutable $startedAt, \DateTimeImmutable $now, bool $online, array $expired, array $failing, array $refused, bool $unexplained): InboxBridgeOutage
    {
        $item = new InboxItem(
            project: $project,
            number: $this->inboxItems->nextNumber($project),
            kind: InboxItemKind::Notice,
            title: $this->translator->trans('inbox.bridge_outage.title', [], null, $this->locale),
            blocking: false,
            origin: InboxAskOrigin::Loupe,
            createdAt: $now,
            searchLanguage: $project->searchLanguage,
        );
        foreach ($cards as $card) {
            $item->cards->add(new InboxItemCard($item, $card, $now));
        }
        $item->body = $this->body($item, $online, $expired, $failing, $refused, $unexplained);
        $outage = new InboxBridgeOutage($project, $item, $startedAt);
        $this->em->persist($item);
        $this->em->persist($outage);
        // The Doctrine transport commits the message with the notice.
        $this->bus->dispatch(new NotifyInboxOwner(($item->id ?? throw new \LogicException('A persisted item has an id.'))->toRfc4122(), NotifyInboxOwnerKind::Notice));

        return $outage;
    }

    /**
     * Links the cards the item does not hold yet, unlinks the cards that a login alert took over, and writes
     * its body again when a card joined or left, or the text changed.
     *
     * @param array<string, Card>  $cards
     * @param array<string, true>  $moved   by card id
     * @param list<string>         $expired
     * @param list<FailingAccount> $failing
     * @param list<RefusedTaker>   $refused
     */
    private function extend(InboxItem $item, array $cards, array $moved, \DateTimeImmutable $now, bool $online, array $expired, array $failing, array $refused, bool $unexplained): bool
    {
        $linked = [];
        $relinked = false;
        foreach ($item->cards->toArray() as $link) {
            $cardId = ($link->card->id ?? throw new \LogicException('A stored card has an id.'))->toRfc4122();
            if (isset($moved[$cardId])) {
                $item->cards->removeElement($link);
                $relinked = true;
                continue;
            }
            $linked[$cardId] = true;
        }

        foreach ($cards as $cardId => $card) {
            if (!isset($linked[$cardId])) {
                $item->cards->add(new InboxItemCard($item, $card, $now));
                $relinked = true;
            }
        }
        $body = $this->body($item, $online, $expired, $failing, $refused, $unexplained);
        if (!$relinked && $body === $item->body) {
            return false;
        }

        $item->body = $body;
        $item->updatedAt = $now;

        return true;
    }

    /**
     * @param list<string>         $expired
     * @param list<FailingAccount> $failing
     * @param list<RefusedTaker>   $refused
     */
    private function body(InboxItem $item, bool $online, array $expired, array $failing, array $refused, bool $unexplained): string
    {
        $cards = array_map(static fn (InboxItemCard $link): Card => $link->card, $item->cards->toArray());
        usort($cards, static fn (Card $a, Card $b): int => $a->number <=> $b->number);

        $lines = array_map(
            fn (Card $card): string => '- '.$this->translator->trans('inbox.bridge_outage.body.card', ['%number%' => $card->number, '%title%' => MarkdownLiteral::line($card->title)], null, $this->locale),
            $cards,
        );

        $body = $this->translator->trans($online ? 'inbox.bridge_outage.body.intro_online' : 'inbox.bridge_outage.body.intro', [], null, $this->locale)
            ."\n\n".implode("\n", $lines);
        // While a bridge is online, the advice to start one is wrong, so only an expired login keeps this line.
        if (!$online || [] !== $expired) {
            $body .= "\n\n".$this->translator->trans('inbox.bridge_outage.body.remedy', ['%bridges%' => implode(', ', array_map(MarkdownLiteral::line(...), $expired)), '%count%' => \count($expired)], null, $this->locale);
        }
        // The `*` marker starts a new Markdown list. With `-`, the causes would join the list of cards.
        $causes = [...array_map($this->failingLine(...), $failing), ...array_map($this->refusedLine(...), $refused)];
        if ([] !== $causes) {
            $body .= "\n\n".implode("\n", $causes);
        }
        if ($online && $unexplained) {
            $body .= "\n\n".$this->translator->trans('inbox.bridge_outage.body.remedy_online', [], null, $this->locale);
        }

        return $body;
    }

    private function failingLine(FailingAccount $failing): string
    {
        $key = $failing->temporary ? 'inbox.bridge_outage.body.failing_account_temporary' : 'inbox.bridge_outage.body.failing_account';

        return '* '.$this->translator->trans($key, ['%account%' => $failing->account, '%bridge%' => MarkdownLiteral::line($failing->label), '%reason%' => MarkdownLiteral::line($failing->reason)], null, $this->locale);
    }

    private function refusedLine(RefusedTaker $taker): string
    {
        $key = match (true) {
            $taker->versionGap => 'inbox.bridge_outage.body.refused.version_gap',
            null !== $taker->account => 'inbox.bridge_outage.body.refused.account',
            default => 'inbox.bridge_outage.body.refused.no_account',
        };

        return '* '.$this->translator->trans($key, ['%bridge%' => MarkdownLiteral::line($taker->label), '%account%' => $taker->account ?? ''], null, $this->locale);
    }

    /**
     * A bridge is back when a card of the notice still has live work that no login alert holds. The notice is obsolete
     * when none has, because the waiting work ended, or a login alert reports it, with no bridge back.
     *
     * @param list<string> $moved the ids of the cards that only a login alert reports now
     */
    private function close(InboxBridgeOutage $outage, bool $enabled, array $moved, \DateTimeImmutable $now): void
    {
        $item = $outage->item;
        $cardIds = array_values(array_diff(array_map(static fn (InboxItemCard $link): string => ($link->card->id ?? throw new \LogicException('A stored card has an id.'))->toRfc4122(), $item->cards->toArray()), $moved));
        $recovered = $enabled && [] !== $this->workRequests->findLiveRowsForCards($cardIds);

        $this->closer->close($item, $recovered ? InboxItemState::Resolved : InboxItemState::Cancelled, InboxCloser::Loupe, InboxCloseCause::FactEnded, null, $now);
        $outage->endedAt = $now;
    }

    /** Whole seconds, like the stored columns. */
    private static function whole(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'), (int) $moment->format('s'));
    }
}
