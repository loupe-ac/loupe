<?php

declare(strict_types=1);

namespace App\Module\Workflow\Messenger;

use App\Module\Workflow\Command\EvaluateWorkflowDocumentCommand;
use App\Module\Workflow\Command\EvaluateWorkflowDocumentHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class EvaluateDocumentHandler
{
    public function __construct(
        private EvaluateWorkflowDocumentHandler $evaluateWorkflowDocument,
    ) {
    }

    public function __invoke(EvaluateDocument $message): void
    {
        ($this->evaluateWorkflowDocument)(new EvaluateWorkflowDocumentCommand(Uuid::fromString($message->documentId)));
    }
}
