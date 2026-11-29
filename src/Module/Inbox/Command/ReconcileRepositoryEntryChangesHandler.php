<?php

declare(strict_types=1);

namespace App\Module\Inbox\Command;

use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Inbox\Service\InboxAvailability;
use App\Module\Inbox\Service\RepositoryEntryChangeReconciler;
use App\Module\Project\Repository\ProjectRepository;

/**
 * Visits each project with an open repository entry change, and each project for which a bridge reports one that
 * waits. While the inbox is off, only an open change has work, because its notice must close.
 *
 * A heartbeat announces only a change, so this covers what no heartbeat repeats: a reconcile that failed, the inbox
 * switched on while a change already waited, and a bridge row that is gone.
 */
final readonly class ReconcileRepositoryEntryChangesHandler
{
    public function __construct(
        private InboxAvailability $inbox,
        private ProjectRepository $projects,
        private BridgeRepository $bridges,
        private InboxRepositoryEntryChangeRepository $inboxRepositoryEntryChanges,
        private RepositoryEntryChangeReconciler $reconciler,
    ) {
    }

    /** @return int how many projects it reconciled */
    public function __invoke(ReconcileRepositoryEntryChangesCommand $command): int
    {
        $projectIds = array_values(array_unique([
            ...$this->inboxRepositoryEntryChanges->findProjectIdsWithOpenChange(),
            ...($this->inbox->isEnabled() ? $this->bridges->findProjectIdsWithPendingRepositoryEntry() : []),
        ]));

        $reconciled = 0;
        foreach ($projectIds as $projectId) {
            // A bridge row can name a project that was deleted.
            $project = $this->projects->find($projectId);
            if (null === $project) {
                continue;
            }
            $this->reconciler->reconcile($project);
            ++$reconciled;
        }

        return $reconciled;
    }
}
