<?php

declare(strict_types=1);

namespace App\Module\Bridge\Workflow;

use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\CallerRun;
use App\Module\Project\Repository\ProjectRepository;
use App\Module\Workflow\Contract\CallerRequest;
use App\Module\Workflow\Contract\CallerWork;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

#[AsAlias(CallerWork::class)]
final readonly class BridgeCallerWork implements CallerWork
{
    public function __construct(
        private CallerRun $callerRun,
        private ProjectRepository $projects,
        private WorkRequestRepository $workRequests,
    ) {
    }

    #[\Override]
    public function of(Uuid $projectId): ?CallerRequest
    {
        if (null === $this->callerRun->workerRunKey()) {
            return null;
        }
        $project = $this->projects->find($projectId) ?? throw new \LogicException('A stored document has a project.');
        $run = $this->callerRun->workerRun($project);
        if (null === $run) {
            return new CallerRequest(null, null, null);
        }
        $request = null === $run->workRequestId ? null : $this->workRequests->find($run->workRequestId);

        return null === $request ? null : new CallerRequest($request->id, $request->subjectType, $request->subjectId);
    }
}
