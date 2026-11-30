<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Board\Entity\Card;
use App\Module\Board\Repository\CardRepository;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\WorkTakers;
use App\Module\Bridge\ValueObject\WorkTakerState;
use App\Module\Inbox\Entity\InboxAccountLogin;
use App\Module\Inbox\Entity\InboxAsk;
use App\Module\Inbox\Entity\InboxAskItem;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Messenger\NotifyInboxOwner;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxAccountLoginRepository;
use App\Module\Inbox\Repository\InboxItemRepository;
use App\Module\Project\Entity\Project;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Keeps one open blocking alert for each account with an expired login on a bridge that follows the project, and
 * closes it when that is no longer so. The account state alone opens and closes it. The alert lists the cards whose
 * work only waits for the account, which can be none. Running it twice changes nothing, so any trigger may ask again.
 */
final readonly class AccountLoginReconciler
{
    public function __construct(
        private EntityManagerInterface $em,
        private BridgeRepository $bridges,
        private WorkRequestRepository $workRequests,
        private WorkTakers $workTakers,
        private CardRepository $cards,
        private InboxAccountLoginRepository $inboxAccountLogins,
        private InboxItemRepository $inboxItems,
        private InboxItemCloser $closer,
        private InboxSearchIndexer $searchIndexer,
        private InboxChangedPublisher $inboxChanged,
        private InboxCardTileRefresher $cardTiles,
        private InboxAvailability $inbox,
        private AccountLoginText $text,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }

    public function reconcile(Project $project): void
    {
        /** @var array<string, Card> $tiles the cards whose tile changed */
        $tiles = [];
        $outcome = $this->em->wrapInTransaction(function () use ($project, &$tiles): ?bool {
            $this->em->lock($project, LockMode::PESSIMISTIC_WRITE);

            $now = self::whole($this->clock->now());
            $enabled = $this->inbox->isEnabled();
            $episodes = $this->inboxAccountLogins->findOpenForProject($project);

            // Doctrine inserts before it updates, so an episode whose item closed elsewhere must end first.
            // A dismissed item keeps its episode until the account recovers.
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

            $followers = $this->followersOf($project);
            $failing = $enabled ? self::loginFailing($followers) : [];
            // The requests are read only when an alert opens or can still change.
            $edits = array_any(array_keys($failing), static fn (string $key): bool => !isset($episodes[$key]) || !$episodes[$key]->item->isDismissed());
            $waiting = $edits ? $this->waitingCards($project) : [];

            $closed = false;
            $opened = false;
            $edited = false;
            $reindex = [];

            foreach ($episodes as $key => $episode) {
                if (isset($failing[$key])) {
                    continue;
                }
                if (InboxItemState::Open === $episode->item->state) {
                    self::collect($tiles, array_values(array_map(static fn (InboxItemCard $link): Card => $link->card, $episode->item->cards->toArray())));
                }
                $this->close($episode, $enabled, $followers, $now);
                $closed = true;
            }

            foreach ($failing as $key => ['bridge' => $bridge, 'account' => $account]) {
                $episode = $episodes[$key] ?? null;
                $cards = $waiting[$key] ?? [];
                if (null === $episode) {
                    $item = $this->open($project, $bridge, $account, $cards, $now);
                    // The next item number reads the database, so the item must reach it first.
                    $this->em->flush();
                    self::collect($tiles, array_values($cards));
                    $opened = true;
                    $reindex[] = $item;
                    continue;
                }
                if (!$episode->item->isDismissed() && $this->edit($episode->item, $bridge, $account, $cards, $now, $tiles)) {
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
        $this->cardTiles->refreshCards($project, array_values($tiles));
    }

    /**
     * The bridges that follow the project, as the database holds them now. A caller can have them loaded from before
     * the heartbeat that this pass answers.
     *
     * @return array<string, Bridge> by RFC 4122 bridge id
     */
    private function followersOf(Project $project): array
    {
        $projectId = $project->requireId()->toRfc4122();
        $followers = [];
        foreach ($this->bridges->findOfOwnerAsStored($project->owner) as $bridge) {
            if (\in_array($projectId, $bridge->projects, true)) {
                $followers[$bridge->id->toRfc4122()] = $bridge;
            }
        }

        return $followers;
    }

    /**
     * The accounts whose last heartbeat reports an expired login. A quiet bridge counts, because its last report is
     * still the best fact.
     *
     * @param array<string, Bridge> $followers
     *
     * @return array<string, array{bridge: Bridge, account: string}> by InboxAccountLogin::keyOf()
     */
    private static function loginFailing(array $followers): array
    {
        $failing = [];
        foreach ($followers as $bridge) {
            foreach ($bridge->accounts ?? [] as $row) {
                if ('failing' === $row['state'] && Bridge::ACCOUNT_CAUSE_LOGIN === ($row['cause'] ?? null)) {
                    $failing[InboxAccountLogin::keyOf($bridge->id, $row['name'])] = ['bridge' => $bridge, 'account' => $row['name']];
                }
            }
        }
        ksort($failing);

        return $failing;
    }

    /**
     * The cards with an open request that no bridge can take now, by each account with an expired login that would run it.
     *
     * @return array<string, array<string, Card>> InboxAccountLogin::keyOf() => card id => card, in card number order
     */
    private function waitingCards(Project $project): array
    {
        $requests = [];
        foreach ($this->workRequests->findOpenOfCardsInProject($project) as $request) {
            $requests[($request->id ?? throw new \LogicException('A stored request has an id.'))->toRfc4122()] = $request;
        }

        /** @var array<string, array<string, Uuid>> $subjects */
        $subjects = [];
        foreach ($this->workTakers->forRequests($project, array_values($requests)) as $requestId => $reading) {
            if (WorkTakerState::NotCapable !== $reading->state) {
                continue;
            }
            foreach ($reading->failingAccounts as $account) {
                if (Bridge::ACCOUNT_CAUSE_LOGIN === $account->cause) {
                    $subjectId = $requests[$requestId]->subjectId;
                    $subjects[InboxAccountLogin::keyOf($account->bridgeId, $account->account)][$subjectId->toRfc4122()] = $subjectId;
                }
            }
        }

        $waiting = [];
        foreach ($subjects as $key => $ids) {
            $cards = $this->cards->findByIdsInProject($project, array_values($ids));
            usort($cards, static fn (Card $a, Card $b): int => $a->number <=> $b->number);
            foreach ($cards as $card) {
                $waiting[$key][($card->id ?? throw new \LogicException('A stored card has an id.'))->toRfc4122()] = $card;
            }
        }

        return $waiting;
    }

    /** @param array<string, Card> $cards */
    private function open(Project $project, Bridge $bridge, string $account, array $cards, \DateTimeImmutable $now): InboxItem
    {
        $item = new InboxItem(
            project: $project,
            number: $this->inboxItems->nextNumber($project),
            kind: InboxItemKind::Wait,
            title: $this->text->title($account, $bridge->label, \count($cards)),
            blocking: true,
            origin: InboxAskOrigin::Loupe,
            body: $this->text->body($account, $bridge->label, array_values($cards)),
            createdAt: $now,
            searchLanguage: $project->searchLanguage,
            accountLogin: true,
        );
        foreach ($cards as $card) {
            $item->cards->add(new InboxItemCard($item, $card, $now));
        }
        $this->em->persist($item);

        $ask = new InboxAsk(project: $project, sessionId: null, bridgeId: null, createdAt: $now);
        $ask->items->add(new InboxAskItem($ask, $item, $now));
        $this->em->persist($ask);
        // The Doctrine transport commits the message with the ask.
        $this->bus->dispatch(new NotifyInboxOwner(($ask->id ?? throw new \LogicException('A persisted ask has an id.'))->toRfc4122(), NotifyInboxOwnerKind::Ask));

        $this->em->persist(new InboxAccountLogin($project, $item, $bridge->id, $account, $now));

        return $item;
    }

    /**
     * Links the cards that wait now, unlinks the cards that no longer wait, and writes the title and body again
     * when the text changed.
     *
     * @param array<string, Card> $cards
     * @param array<string, Card> $tiles receives the cards it linked or unlinked
     */
    private function edit(InboxItem $item, Bridge $bridge, string $account, array $cards, \DateTimeImmutable $now, array &$tiles): bool
    {
        $linked = [];
        $changed = false;
        foreach ($item->cards->toArray() as $link) {
            $cardId = ($link->card->id ?? throw new \LogicException('A stored card has an id.'))->toRfc4122();
            if (!isset($cards[$cardId])) {
                $item->cards->removeElement($link);
                self::collect($tiles, [$link->card]);
                $changed = true;
                continue;
            }
            $linked[$cardId] = true;
        }
        foreach ($cards as $cardId => $card) {
            if (!isset($linked[$cardId])) {
                $item->cards->add(new InboxItemCard($item, $card, $now));
                self::collect($tiles, [$card]);
                $changed = true;
            }
        }

        $title = $this->text->title($account, $bridge->label, \count($cards));
        $body = $this->text->body($account, $bridge->label, array_values($cards));
        if (!$changed && $title === $item->title && $body === $item->body) {
            return false;
        }

        $item->title = $title;
        $item->body = $body;
        $item->updatedAt = $now;

        return true;
    }

    /**
     * The alert is resolved when the account of a bridge that still follows the project reads ready. Any other end
     * of the fact cancels it. A dismissed item keeps its state.
     *
     * @param array<string, Bridge> $followers
     */
    private function close(InboxAccountLogin $episode, bool $enabled, array $followers, \DateTimeImmutable $now): void
    {
        $bridge = $followers[$episode->bridgeId->toRfc4122()] ?? null;
        $recovered = $enabled && array_any(
            $bridge->accounts ?? [],
            static fn (array $row): bool => $row['name'] === $episode->account && 'ready' === $row['state'],
        );

        $this->closer->close($episode->item, $recovered ? InboxItemState::Resolved : InboxItemState::Cancelled, InboxCloser::Loupe, InboxCloseCause::FactEnded, null, $now);
        $episode->endedAt = $now;
    }

    /**
     * @param array<string, Card> $into
     * @param list<Card>          $cards
     */
    private static function collect(array &$into, array $cards): void
    {
        foreach ($cards as $card) {
            $into[(string) $card->id] = $card;
        }
    }

    /** Whole seconds, like the stored columns. */
    private static function whole(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'), (int) $moment->format('s'));
    }
}
