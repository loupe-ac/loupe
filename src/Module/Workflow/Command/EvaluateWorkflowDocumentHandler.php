<?php

declare(strict_types=1);

namespace App\Module\Workflow\Command;

use App\Module\Workflow\Engine\Engine;
use Psr\Clock\ClockInterface;

final readonly class EvaluateWorkflowDocumentHandler
{
    public function __construct(
        private Engine $engine,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EvaluateWorkflowDocumentCommand $command): void
    {
        $this->engine->evaluateDocument($command->documentId, $this->clock->now());
    }
}
