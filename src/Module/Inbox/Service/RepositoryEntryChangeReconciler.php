<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\ValueObject\RepositoryEntryState;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Entity\InboxRepositoryEntryChange;
use App\Module\Inbox\Messenger\NotifyInboxOwner;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxItemRepository;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Project\Entity\Project;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Keeps one open notice per bridge of a project while the bridge reports a change of the repository entries that
 * waits. The same blob rewrites the open notice, and another blob closes it and opens a new one.
 * It reads the bridge rows itself and never trusts an event, so a late or repeated trigger changes nothing.
 *
 * @phpstan-import-type RepositoryEntryRow from Bridge
 */
final readonly class RepositoryEntryChangeReconciler
{
    public function __construct(
        private EntityManagerInterface $em,
        private BridgeRepository $bridges,
        private InboxRepositoryEntryChangeRepository $inboxRepositoryEntryChanges,
        private InboxItemRepository $inboxItems,
        private InboxItemCloser $closer,
        private InboxSearchIndexer $searchIndexer,
        private InboxChangedPublisher $inboxChanged,
        private InboxAvailability $inbox,
        private RepositoryEntryChangeText $text,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
    ) {
    }

    public function reconcile(Project $project): void
    {
        $outcome = $this->em->wrapInTransaction(function () use ($project): ?bool {
            $this->em->lock($project, LockMode::PESSIMISTIC_WRITE);

            $now = self::whole($this->clock->now());
            $open = $this->inboxRepositoryEntryChanges->findOpenForProject($project);
            // A response that landed before the lock counts.
            $this->inboxItems->reloadChangeableColumns(array_map(static fn (InboxRepositoryEntryChange $change): InboxItem => $change->item, $open));
            $enabled = $this->inbox->isEnabled();

            $bridges = [];
            // A read after the lock, because a newer heartbeat can have replaced the rows that this process loaded.
            foreach ($this->bridges->findOfOwnerAsStored($project->owner) as $bridge) {
                $bridges[$bridge->id->toRfc4122()] = $bridge;
            }

            $kept = [];
            $rewritten = [];
            $moved = false;
            foreach ($open as $change) {
                $dismissed = $change->item->isDismissed();
                // A notice that closed in another way ends, so a change that still waits gets a new one.
                if (InboxItemState::Open !== $change->item->state && !$dismissed) {
                    $change->endedAt = $now;
                    continue;
                }
                $bridgeKey = $change->bridgeId->toRfc4122();
                if (!$enabled) {
                    // A dismissal holds while the inbox is off, so the same change opens no new notice later.
                    if (!$dismissed) {
                        $this->close($change, $now);
                        $moved = true;
                    }
                    $kept[$bridgeKey] = true;
                    continue;
                }

                $bridge = $bridges[$bridgeKey] ?? null;
                $row = self::rowOf($bridge, $project);
                if (false === $row) {
                    $kept[$bridgeKey] = true;
                    continue;
                }
                if (null === $bridge || null === $row || $row['pendingBlob'] !== $change->pendingBlob) {
                    $moved = $this->close($change, $now) || $moved;
                    continue;
                }
                $kept[$bridgeKey] = true;
                if (!$dismissed && $this->rewrite($change, $bridge, $row, $now)) {
                    $rewritten[] = $change->item;
                }
            }
            // Doctrine inserts before it updates, so an ended change must reach the database before a new one.
            $this->em->flush();

            $opened = [];
            foreach ($enabled ? $bridges : [] as $bridgeKey => $bridge) {
                $row = self::rowOf($bridge, $project);
                if (isset($kept[$bridgeKey]) || !\is_array($row)) {
                    continue;
                }
                $opened[] = $this->open($project, $bridge, $row, $now)->item;
                // The next notice takes the next number, which it reads from the stored items.
                $this->em->flush();
            }

            foreach ([...$rewritten, ...$opened] as $item) {
                $this->searchIndexer->index($item);
            }

            return $moved || [] !== $opened ? true : ([] === $rewritten ? null : false);
        });

        if (true === $outcome) {
            $this->inboxChanged->changed($project);
        } elseif (false === $outcome) {
            $this->inboxChanged->pageChanged($project);
        }
    }

    /**
     * The row of a change of the project that waits on the bridge, null when none waits, and false when the bridge
     * cannot tell: it never sent a list, or it could not read the state.
     *
     * @return RepositoryEntryRow|false|null
     */
    private static function rowOf(?Bridge $bridge, Project $project): array|false|null
    {
        $projectId = $project->requireId()->toRfc4122();
        // A bridge that sends no list keeps its rows, also the row of a project it no longer follows.
        if (null === $bridge || !\in_array($projectId, $bridge->projects, true)) {
            return null;
        }
        if (null === $bridge->repositoryEntries) {
            return false;
        }
        $row = $bridge->repositoryEntryFor($projectId);

        return match (RepositoryEntryState::tryFrom($row['state'] ?? '')) {
            RepositoryEntryState::Pending => $row,
            RepositoryEntryState::Unreadable => false,
            default => null,
        };
    }

    /** @param RepositoryEntryRow $row */
    private function open(Project $project, Bridge $bridge, array $row, \DateTimeImmutable $now): InboxRepositoryEntryChange
    {
        $item = new InboxItem(
            project: $project,
            number: $this->inboxItems->nextNumber($project),
            kind: InboxItemKind::Notice,
            title: $this->text->title($bridge->label),
            blocking: false,
            origin: InboxAskOrigin::Loupe,
            createdAt: $now,
            searchLanguage: $project->searchLanguage,
        );
        $item->body = $this->text->body($project, $bridge->label, $row['branch'], $row['pendingBlob']);
        $change = new InboxRepositoryEntryChange(
            $project,
            $item,
            $bridge->owner->id ?? throw new \LogicException('A stored user has an id.'),
            $bridge->id,
            $row['pendingBlob'],
            $now,
            $row['branch'],
            $row['confirmedBlob'],
            $row['diff'],
            $row['diffTruncated'],
        );
        $this->em->persist($item);
        $this->em->persist($change);
        // The Doctrine transport commits the message with the notice.
        $this->bus->dispatch(new NotifyInboxOwner(($item->id ?? throw new \LogicException('A persisted item has an id.'))->toRfc4122(), NotifyInboxOwnerKind::Notice));

        return $change;
    }

    /**
     * The same blob can read differently: a git that could not show it can show it later, or the confirmed copy changes.
     *
     * @param RepositoryEntryRow $row
     */
    private function rewrite(InboxRepositoryEntryChange $change, Bridge $bridge, array $row, \DateTimeImmutable $now): bool
    {
        $title = $this->text->title($bridge->label);
        $body = $this->text->body($change->project, $bridge->label, $row['branch'], $change->pendingBlob);
        if ([$change->item->title, $change->item->body, $change->branch, $change->confirmedBlob, $change->diff, $change->diffTruncated]
            === [$title, $body, $row['branch'], $row['confirmedBlob'], $row['diff'], $row['diffTruncated']]) {
            return false;
        }

        $change->branch = $row['branch'];
        $change->confirmedBlob = $row['confirmedBlob'];
        $change->diff = $row['diff'];
        $change->diffTruncated = $row['diffTruncated'];
        $change->item->title = $title;
        $change->item->body = $body;
        $change->item->updatedAt = $now;

        return true;
    }

    /** Ends the change, and answers whether this closed an open notice. */
    private function close(InboxRepositoryEntryChange $change, \DateTimeImmutable $now): bool
    {
        $change->endedAt = $now;

        return $this->closer->close($change->item, InboxItemState::Resolved, InboxCloser::Loupe, InboxCloseCause::FactEnded, null, $now);
    }

    /** Whole seconds, like the stored columns. */
    private static function whole(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'), (int) $moment->format('s'));
    }
}
