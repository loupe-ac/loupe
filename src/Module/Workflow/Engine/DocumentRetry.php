<?php

declare(strict_types=1);

namespace App\Module\Workflow\Engine;

use App\Module\Workflow\Contract\DocumentDirectory;
use App\Module\Workflow\Contract\DocumentEvaluations;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\DocumentRuleRetry;
use App\Module\Workflow\Contract\DocumentVerdictLog;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use App\Module\Workflow\Service\DocumentFactsReader;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

/** A retry only holds the row again, so the rule decides, and a retry starts nothing that the rule refuses. */
#[AsAlias(DocumentRuleRetry::class)]
final readonly class DocumentRetry implements DocumentRuleRetry
{
    public function __construct(
        private EntityManagerInterface $em,
        private DocumentDirectory $documents,
        private WorkflowRuleStateRepository $workflowRuleStates,
        private DocumentFactsReader $documentFacts,
        private DocumentEvaluations $evaluations,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function retry(Uuid $documentId, string $ruleId): bool
    {
        $retried = $this->em->wrapInTransaction(function () use ($documentId, $ruleId): bool {
            $document = $this->documents->lock($documentId);
            $state = $this->workflowRuleStates->findForDocument($documentId)[$ruleId] ?? null;
            if (null === $document || DocumentRuleOutcome::Failed !== $state?->outcome) {
                return false;
            }
            $now = $this->clock->now();
            $facts = $this->documentFacts->read($document, $now);
            if (null === $facts->keyFor(DocumentVerdictLog::class) || null !== $facts->unreadable(DocumentVerdictLog::class)
                || $facts->get(DocumentVerdictLog::class)->newestReview?->reviewId !== $state->servedReviewId?->toRfc4122()) {
                return false;
            }
            $state->outcome = DocumentRuleOutcome::Held;
            $state->attempts = 0;
            $state->answeredVersion = null;
            $state->reason = null;
            $state->workRequestId = null;
            $state->documentDueAt = null;
            $state->updatedAt = $now;
            // First, because a transport that handles the message inline reads the row again.
            $this->em->flush();
            $this->evaluations->forDocuments([$documentId]);

            return true;
        });
        if ($retried) {
            $this->logger->info('workflow.document_rule_retried', ['documentId' => $documentId->toRfc4122(), 'ruleId' => $ruleId]);
        }

        return $retried;
    }
}
