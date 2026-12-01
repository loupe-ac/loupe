<?php

declare(strict_types=1);

namespace App\Module\Workflow\Service;

use App\Module\Workflow\Contract\CallerRequest;
use App\Module\Workflow\Contract\CallerWork;
use App\Module\Workflow\Contract\DocumentDirectory;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\DocumentSnapshot;
use App\Module\Workflow\Contract\DocumentVerdictLog;
use App\Module\Workflow\Contract\DocumentWriteGuard;
use App\Module\Workflow\Contract\UnreadableKind;
use App\Module\Workflow\Entity\WorkflowRuleState;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

/**
 * A run about a document writes only to that document, and only while it is the live run of a rule and
 * its verdict stands. Every other caller passes.
 */
#[AsAlias(DocumentWriteGuard::class)]
final readonly class DocumentRunWriteGuard implements DocumentWriteGuard
{
    public function __construct(
        private DocumentDirectory $documents,
        private CallerWork $callerWork,
        private WorkflowRuleStateRepository $workflowRuleStates,
        private DocumentFactsReader $documentFacts,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function admit(Uuid $documentId, ?int $newVersion): ?string
    {
        $document = $this->documents->find($documentId);
        $caller = null === $document ? null : $this->callerWork->of($document->projectId);
        if (null === $document || null === $caller) {
            return null;
        }
        if (null === $caller->requestId) {
            return $this->admitUnreported($document);
        }
        if (DocumentSnapshot::SUBJECT_TYPE !== $caller->subjectType) {
            return null;
        }
        if (true !== $caller->subjectId?->equals($documentId)) {
            return $this->refused(self::OTHER_DOCUMENT, $document, $caller);
        }

        $state = array_find(
            $this->workflowRuleStates->findForDocument($documentId),
            static fn (WorkflowRuleState $state): bool => true === $state->workRequestId?->equals($caller->requestId),
        );
        if (null === $state || DocumentRuleOutcome::Live !== $state->outcome) {
            return $this->refused(DocumentWriteGuard::RUN_STOPPED, $document, $caller);
        }
        $refusal = $this->verdictRefusal($document, $state);
        if (null !== $refusal) {
            return $this->refused($refusal, $document, $caller);
        }
        if (null !== $newVersion) {
            $state->answeredVersion = $newVersion;
            $state->updatedAt = $this->clock->now();
        }

        return null;
    }

    /**
     * A run credential names no work until the run is reported. Refusing every such call would stop card
     * workers, so the guard refuses it only where it could be a stale document run: a document with a live run.
     * The refusal asks for another try, because a healthy worker passes once its report arrives.
     */
    private function admitUnreported(DocumentSnapshot $document): ?string
    {
        $live = array_any(
            $this->workflowRuleStates->findForDocument($document->documentId),
            static fn (WorkflowRuleState $state): bool => DocumentRuleOutcome::Live === $state->outcome,
        );

        return $live ? $this->refused(self::RUN_UNVERIFIED, $document, null) : null;
    }

    /**
     * No review came after the served verdict, and no version came after it except the answer of the run.
     * A read that failed proves neither, so it must not tell a healthy worker that its run stopped.
     */
    private function verdictRefusal(DocumentSnapshot $document, WorkflowRuleState $state): ?string
    {
        $facts = $this->documentFacts->read($document, $this->clock->now());
        if (UnreadableKind::Failed === $facts->unreadable(DocumentVerdictLog::class)?->kind) {
            return DocumentWriteGuard::RUN_UNVERIFIED;
        }
        if (null === $facts->keyFor(DocumentVerdictLog::class) || null !== $facts->unreadable(DocumentVerdictLog::class)) {
            return DocumentWriteGuard::RUN_STOPPED;
        }
        $log = $facts->get(DocumentVerdictLog::class);
        $stands = null === $state->answeredVersion
            ? null !== $log->newestReview && $log->newestReview->reviewId === $state->servedReviewId?->toRfc4122()
            : $log->newestVersion === $state->answeredVersion && null === $log->newestReview;

        return $stands ? null : DocumentWriteGuard::RUN_STOPPED;
    }

    private function refused(string $key, DocumentSnapshot $document, ?CallerRequest $caller): string
    {
        $this->logger->info('workflow.document_write_refused', [
            'documentId' => $document->documentId->toRfc4122(),
            'workRequestId' => $caller?->requestId?->toRfc4122(),
            'reason' => $key,
        ]);

        return $key;
    }
}
