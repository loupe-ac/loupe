<?php

declare(strict_types=1);

namespace App\Module\Workflow\Scheduler;

use App\Module\Workflow\Command\EvaluateDueWorkflowDocumentsCommand;
use App\Module\Workflow\Command\EvaluateDueWorkflowDocumentsHandler;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/** Queues the document evaluations that no event asks for: a due retry, and the activation pass of a new rule. */
#[AsCronTask('%app.workflow.evaluate_due_schedule%')]
final readonly class EvaluateDueDocumentsTask
{
    public function __construct(
        private EvaluateDueWorkflowDocumentsHandler $evaluateDueWorkflowDocuments,
    ) {
    }

    public function __invoke(): void
    {
        ($this->evaluateDueWorkflowDocuments)(new EvaluateDueWorkflowDocumentsCommand());
    }
}
