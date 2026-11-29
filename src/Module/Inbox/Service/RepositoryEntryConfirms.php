<?php

declare(strict_types=1);

namespace App\Module\Inbox\Service;

use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Inbox\Entity\InboxActionKind;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxRepositoryEntryChange;
use App\Module\Inbox\Repository\InboxActionRepository;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;

/**
 * Says for each notice of a waiting repository entry change whether the owner can confirm it from Loupe.
 * The bridge checks everything again when it takes the request. A few reads for each such notice.
 */
final readonly class RepositoryEntryConfirms
{
    public const string LIVE = 'inbox.action.confirm-entries.disabled.live';
    public const string TRUNCATED = 'inbox.action.confirm-entries.disabled.truncated';
    public const string NOT_FOLLOWING = 'inbox.action.confirm-entries.disabled.not_following';
    public const string UNSUPPORTED = 'inbox.action.confirm-entries.disabled.unsupported';

    public function __construct(
        private InboxRepositoryEntryChangeRepository $inboxRepositoryEntryChanges,
        private InboxActionRepository $inboxActions,
        private WorkRequestRepository $workRequests,
        private BridgeRepository $bridges,
    ) {
    }

    /** The digest of the change as it is stored now, for a caller that shows no diff, so nothing it read can go stale. */
    public function currentDigest(InboxItem $item): ?string
    {
        return $this->inboxRepositoryEntryChanges->findOneForItem($item)?->shownDigest();
    }

    /**
     * @param list<InboxItem> $items
     *
     * @return array<string, ?string> for each item of a change, by the RFC 4122 item id: why Confirm is off, or null
     */
    public function disabledReasons(array $items): array
    {
        $changes = $this->inboxRepositoryEntryChanges->findByItems(array_values(array_filter($items, static fn (InboxItem $item): bool => InboxItemKind::Notice === $item->kind)));
        if ([] === $changes) {
            return [];
        }
        $live = $this->liveConfirms(array_values(array_map(static fn (InboxRepositoryEntryChange $change): InboxItem => $change->item, $changes)));

        $reasons = [];
        foreach ($changes as $itemId => $change) {
            $reasons[$itemId] = match (true) {
                isset($live[$itemId]) => self::LIVE,
                $change->diffTruncated => self::TRUNCATED,
                default => $this->bridgeReason($change),
            };
        }

        return $reasons;
    }

    private function bridgeReason(InboxRepositoryEntryChange $change): ?string
    {
        $bridge = $this->bridges->findOneFollowingProject($change->project->requireId()->toRfc4122(), $change->bridgeId->toRfc4122());

        return match (true) {
            null === $bridge => self::NOT_FOLLOWING,
            !$bridge->takesEntryConfirms() => self::UNSUPPORTED,
            default => null,
        };
    }

    /**
     * @param list<InboxItem> $items
     *
     * @return array<string, true> the items with a confirm request that is queued or claimed
     */
    private function liveConfirms(array $items): array
    {
        $requestIds = [];
        foreach ($this->inboxActions->findByItems($items) as $itemId => $actions) {
            foreach ($actions as $action) {
                if (InboxActionKind::ConfirmEntries === $action->kind && null === $action->cancelledAt && null !== $action->workRequestId) {
                    $requestIds[$itemId][] = $action->workRequestId;
                }
            }
        }

        $requests = $this->workRequests->findByIds(array_merge(...array_values($requestIds)));
        $live = [];
        foreach ($requestIds as $itemId => $ids) {
            if (array_any($ids, static fn ($id): bool => true === ($requests[(string) $id] ?? null)?->state->isLive())) {
                $live[$itemId] = true;
            }
        }

        return $live;
    }
}
