<?php

declare(strict_types=1);

namespace App\Module\Inbox\EventListener;

use App\Module\Bridge\Event\BridgeRepositoryEntriesChanged;
use App\Module\Inbox\Service\RepositoryEntryChangeReconciler;
use App\Module\Project\Repository\ProjectRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** Makes the notices of each project match what its bridges report now. */
#[AsEventListener]
final readonly class ReconcileRepositoryEntryChangesOnBridgeRepositoryEntriesChanged
{
    public function __construct(
        private ProjectRepository $projects,
        private RepositoryEntryChangeReconciler $reconciler,
    ) {
    }

    public function __invoke(BridgeRepositoryEntriesChanged $event): void
    {
        foreach ($event->projectIds as $projectId) {
            // A bridge can drop a project that no longer exists.
            $project = $this->projects->find($projectId);
            if (null !== $project) {
                $this->reconciler->reconcile($project);
            }
        }
    }
}
