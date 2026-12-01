<?php

declare(strict_types=1);

namespace App\Module\Workflow\Service;

use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\DocumentWorkState;
use App\Module\Workflow\Contract\DocumentWorkStates;
use App\Module\Workflow\Entity\WorkflowRuleState;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

#[AsAlias(DocumentWorkStates::class)]
final readonly class StoredDocumentWorkStates implements DocumentWorkStates
{
    public function __construct(
        private WorkflowRuleStateRepository $workflowRuleStates,
    ) {
    }

    #[\Override]
    public function of(Uuid $documentId): array
    {
        return array_values(array_map(
            static fn (WorkflowRuleState $state): DocumentWorkState => new DocumentWorkState(
                $state->ruleId,
                $state->outcome ?? DocumentRuleOutcome::Ended,
                $state->reason,
                $state->stopCause,
                $state->workRequestId,
            ),
            $this->workflowRuleStates->findForDocument($documentId),
        ));
    }
}
