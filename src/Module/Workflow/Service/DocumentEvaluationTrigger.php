<?php

declare(strict_types=1);

namespace App\Module\Workflow\Service;

use App\Module\Workflow\Contract\DocumentEvaluations;
use App\Module\Workflow\Messenger\EvaluateDocument;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use App\Module\Workflow\Template\AppRules;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/** The Doctrine transport commits each message with the transaction of the caller, so a caller may dispatch inside one. */
#[AsAlias(DocumentEvaluations::class)]
final readonly class DocumentEvaluationTrigger implements DocumentEvaluations
{
    public function __construct(
        private MessageBusInterface $bus,
        private AppRules $appRules,
        private WorkflowRuleStateRepository $workflowRuleStates,
    ) {
    }

    /** With no document rule, an evaluation would do nothing, so this queues none. */
    #[\Override]
    public function forDocuments(array $documentIds): void
    {
        if (!$this->isOn()) {
            return;
        }
        $unique = [];
        foreach ($documentIds as $documentId) {
            $unique[($documentId instanceof Uuid ? $documentId : Uuid::fromString($documentId))->toRfc4122()] = true;
        }
        foreach (array_keys($unique) as $documentId) {
            $this->bus->dispatch(new EvaluateDocument($documentId));
        }
    }

    #[\Override]
    public function forHeldOfProject(Uuid $projectId): void
    {
        if ($this->isOn()) {
            $this->forDocuments($this->workflowRuleStates->findHeldDocumentIds($projectId));
        }
    }

    #[\Override]
    public function isOn(): bool
    {
        return [] !== $this->appRules->documentRules();
    }
}
