<?php

declare(strict_types=1);

namespace App\Module\Inbox\EventListener;

use App\Module\Bridge\Event\BridgeAccountsChanged;
use App\Module\Inbox\Service\AccountLoginReconciler;
use App\Module\Project\Repository\ProjectRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** A bridge can lose or regain the login of an account, so the alert of the account follows at once. */
#[AsEventListener]
final readonly class ReconcileAccountLoginsOnBridgeAccountsChanged
{
    public function __construct(
        private ProjectRepository $projects,
        private AccountLoginReconciler $reconciler,
    ) {
    }

    public function __invoke(BridgeAccountsChanged $event): void
    {
        foreach ($event->projectIds as $projectId) {
            // A project deleted after the heartbeat has nothing left to reconcile.
            $project = $this->projects->find($projectId);
            if (null !== $project) {
                $this->reconciler->reconcile($project);
            }
        }
    }
}
