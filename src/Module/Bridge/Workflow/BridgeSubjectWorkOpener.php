<?php

declare(strict_types=1);

namespace App\Module\Bridge\Workflow;

use App\Exception\DomainErrors;
use App\Module\Bridge\Command\OpenWorkRequestCommand;
use App\Module\Bridge\Command\OpenWorkRequestHandler;
use App\Module\Bridge\Command\WorkRequestAlreadyLive;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\ValueObject\WorkRequestContext;
use App\Module\Bridge\ValueObject\WorkSubject;
use App\Module\Project\Repository\ProjectRepository;
use App\Module\Workflow\Contract\ActionOutcome;
use App\Module\Workflow\Contract\SubjectWorkOpener;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Lazy;
use Symfony\Component\Uid\Uuid;

/** Lazy, for the same reason as BridgeWorkLedger. */
#[AsAlias(SubjectWorkOpener::class)]
#[Lazy(SubjectWorkOpener::class)]
final readonly class BridgeSubjectWorkOpener implements SubjectWorkOpener
{
    public function __construct(
        private OpenWorkRequestHandler $openWorkRequest,
        private ProjectRepository $projects,
    ) {
    }

    #[\Override]
    public function open(Uuid $projectId, string $subjectType, Uuid $subjectId, string $kind, string $ruleId, ?string $prompt): ActionOutcome
    {
        try {
            $request = ($this->openWorkRequest)(new OpenWorkRequestCommand(
                project: $this->projects->find($projectId) ?? throw new \LogicException('A stored subject has a project.'),
                subject: new WorkSubject($subjectType, $subjectId),
                cardNumber: null,
                kind: $kind,
                // A bridge takes a subject request when it names the subject in its rule file, or runs app prompts.
                capability: Bridge::SUBJECT_CAPABILITY_PREFIX.$subjectType,
                ruleId: $ruleId,
                context: new WorkRequestContext(),
                prompt: $prompt,
            ));
        } catch (WorkRequestAlreadyLive $e) {
            return ActionOutcome::alreadyLive($e->ruleId);
        } catch (DomainErrors) {
            return ActionOutcome::refused('invalid-work-request');
        }

        return ActionOutcome::done($request->id);
    }
}
