<?php

declare(strict_types=1);

namespace App\Module\Workflow\Command;

/** Queues the documents with a due retry, and runs the activation pass of each new document rule. It carries no data. */
final readonly class EvaluateDueWorkflowDocumentsCommand
{
}
