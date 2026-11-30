<?php

declare(strict_types=1);

namespace App\Module\Inbox\Command;

use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Inbox\Repository\InboxAccountLimitRepository;
use App\Module\Inbox\Repository\InboxAccountLoginRepository;
use App\Module\Inbox\Repository\InboxBridgeOutageRepository;
use App\Module\Inbox\Service\BridgeOutageReconciler;
use App\Module\Inbox\Service\InboxAvailability;
use App\Module\Project\Repository\ProjectRepository;

/**
 * Visits each project with an open work request about a card, each project that a
 * bridge with an expired login follows, and each project with an open outage, account
 * limit or login alert. While the inbox is off, only an open one has work, because it must close.
 */
final readonly class ReconcileBridgeOutagesHandler
{
    public function __construct(
        private InboxAvailability $inbox,
        private ProjectRepository $projects,
        private WorkRequestRepository $workRequests,
        private InboxBridgeOutageRepository $inboxBridgeOutages,
        private InboxAccountLimitRepository $inboxAccountLimits,
        private InboxAccountLoginRepository $inboxAccountLogins,
        private BridgeRepository $bridges,
        private BridgeOutageReconciler $reconciler,
    ) {
    }

    /** @return int how many projects it reconciled */
    public function __invoke(ReconcileBridgeOutagesCommand $command): int
    {
        $projectIds = array_values(array_unique([
            ...$this->inboxBridgeOutages->findProjectIdsWithOpenOutage(),
            ...$this->inboxAccountLimits->findProjectIdsWithOpenEpisode(),
            ...$this->inboxAccountLogins->findProjectIdsWithOpenEpisode(),
        ]));
        if ($this->inbox->isEnabled()) {
            $projectIds = array_values(array_unique([
                ...$projectIds,
                ...$this->workRequests->findProjectIdsWithOpenCardRequest(),
                ...$this->bridges->findProjectIdsWithLoginFailingAccount(),
            ]));
        }

        $reconciled = 0;
        foreach ($projectIds as $projectId) {
            // A project deleted after the read has nothing left to reconcile.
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
