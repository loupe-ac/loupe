<?php

declare(strict_types=1);

namespace App\Module\Review\Command;

use App\Exception\DomainErrors;
use App\Module\Review\Entity\Document;
use App\Module\Review\Entity\DocumentStatus;
use App\Module\Review\Entity\Series;
use App\Module\Review\Event\DocumentStatusChanged;
use App\Module\Review\Event\DocumentVersionPublished;
use App\Module\Review\Repository\CommentRepository;
use App\Module\Review\Repository\DocumentRepository;
use App\Module\Review\Repository\DocumentVersionRepository;
use App\Module\Review\Service\DocumentReferenceValidator;
use App\Module\Review\Service\DocumentSeriesApplier;
use App\Module\Review\Service\DocumentWorkLinksInterface;
use App\Module\Review\Service\MarkdownRenderer;
use App\Module\Review\Service\ReanchoringService;
use App\Module\Review\Service\SeriesConflictErrors;
use App\Module\Workflow\Contract\DocumentWriteGuard;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Ubermuda\AuditBundle\Auditor;
use Ubermuda\AuditBundle\AuditOutcome;
use Ubermuda\AuditBundle\AuditSubject;

/**
 * @phpstan-type RevisionSummary array{carried: int, orphaned: int, versionNumber: int}
 */
final readonly class ReviseDocumentHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MarkdownRenderer $renderer,
        private ReanchoringService $reanchoringService,
        private CommentRepository $comments,
        private DocumentVersionRepository $documentVersions,
        private DocumentReferenceValidator $referenceValidator,
        private DocumentSeriesApplier $seriesApplier,
        private SeriesConflictErrors $conflicts,
        private Auditor $auditor,
        private DocumentWorkLinksInterface $workLinks,
        private EventDispatcherInterface $events,
        private DocumentWriteGuard $documentWriteGuard,
        private DocumentRepository $documents,
    ) {
    }

    /**
     * @return RevisionSummary
     */
    public function __invoke(ReviseDocumentCommand $command): array
    {
        $document = $command->document;

        if (\strlen($command->markdown) > Document::MAX_MARKDOWN_BYTES) {
            throw new DomainErrors(['markdown' => Document::MARKDOWN_TOO_LARGE]);
        }

        // Checked before the transaction opens: an over-long title would
        // otherwise reach Postgres inside wrapInTransaction and roll back the
        // whole revision — new version, re-anchored comments and all — as a 500
        // rather than a field error.
        $description = trim($command->description);
        if ('' === $description) {
            throw new DomainErrors(['description' => 'review.revise.error.description_blank']);
        }

        $title = null === $command->title ? null : trim($command->title);
        if (null !== $title) {
            if ('' === $title) {
                throw new DomainErrors(['title' => 'review.rename.error.blank']);
            }

            if (mb_strlen($title) > Document::MAX_TITLE_LENGTH) {
                throw new DomainErrors(['title' => 'review.rename.error.too_long']);
            }
        }

        // Validated before the transaction opens, so a set holding one bad id
        // never reaches the clear-and-re-add below: the whole revision is
        // rejected rather than landing with the good references only.
        $references = null === $command->references
            ? null
            : $this->referenceValidator->validated($document->project, $document, $command->references);

        // Both null means "leave the placement alone"; a blank name is how a
        // revision takes a document out of its series. Validated out here for
        // the same reason as the title: a rejected placement must not roll a
        // whole revision back as a 500.
        $placesInSeries = null !== $command->seriesName || null !== $command->seriesOrdinal;
        if ($placesInSeries) {
            Series::normalizePlacement($command->seriesName, $command->seriesOrdinal);
        }

        $newVersionNumber = 0;

        $summary = $this->em->wrapInTransaction(function () use ($document, $command, $description, $title, $references, $placesInSeries, &$newVersionNumber): array|DomainErrors {
            // Card edits lock the project first, and revisions use the same order. FOR UPDATE on the project would
            // deadlock with a verdict undo, which holds the document and then takes a key share on the project.
            // The document lock comes before the number below is read, so two concurrent revisions serialize here.
            $this->documents->lockForRevision($document);

            $previousVersion = $this->documentVersions->findLatest($document);
            if (null !== $command->versionNumber && $previousVersion->versionNumber !== $command->versionNumber) {
                return new DomainErrors(['versionNumber' => 'review.revise.error.stale_version']);
            }
            // Under the two locks above, which the document pass also takes before it cancels a run.
            $documentId = $document->id ?? throw new \LogicException('A persisted document has an id.');
            $refusal = $this->documentWriteGuard->admit($documentId, null);
            if (null !== $refusal) {
                return new DomainErrors(['document' => $refusal]);
            }
            if (null !== $command->workLinkIds) {
                try {
                    $this->workLinks->synchronize($document, $command->workLinkIds);
                } catch (DomainErrors $errors) {
                    return $errors;
                }
            }

            // Stores the number as the answer of a document run, after the last refusal that returns without a rollback,
            // and before the new version exists, because the guard compares with the versions as they are.
            $refusal = $this->documentWriteGuard->admit($documentId, $previousVersion->versionNumber + 1);
            if (null !== $refusal) {
                throw new DomainErrors(['document' => $refusal]);
            }

            $newVersion = $document->addVersion(
                $command->markdown,
                $this->renderer->render($command->markdown),
                $description,
            );

            // A revision may also correct the title; leaving it out means "keep
            // the current one" rather than "clear it".
            if (null !== $title) {
                $document->title = $title;
            }

            // A list replaces the whole set, so leaving it out is the only way to
            // keep the current references — an empty list is how they are cleared.
            if (null !== $references) {
                $document->clearReferences();
                foreach ($references as $reference) {
                    $document->addReference($reference);
                }
            }

            if ($placesInSeries) {
                $this->seriesApplier->apply($document, $command->seriesName, $command->seriesOrdinal);
            }

            // Collect all open (unresolved) comments from the previous version. Orphaned-but-
            // unresolved comments are intentionally included so they are re-evaluated against the
            // new text: if the quoted passage reappears in this revision, the copy re-anchors and
            // is no longer orphaned; otherwise it carries forward still orphaned (one copy per
            // version, not an accumulating duplicate).
            $openComments = $this->comments->findOpenByVersion($previousVersion);

            // Re-anchor them onto the new version; copies are attached to $newVersion->comments.
            $summary = $this->reanchoringService->reanchor($openComments, $newVersion);

            // A draft stays out of review until someone publishes it.
            if (DocumentStatus::Draft !== $document->status) {
                $document->status = DocumentStatus::InReview;
            }

            // Flush: the new version is persisted explicitly above; version → comments cascade persists the copies.
            try {
                $this->em->flush();
            } catch (UniqueConstraintViolationException $e) {
                throw $this->conflicts->forViolation($e) ?? $e;
            }

            $newVersionNumber = $newVersion->versionNumber;

            return [
                'carried' => $summary['carried'],
                'orphaned' => $summary['orphaned'],
                'versionNumber' => $newVersion->versionNumber,
            ];
        });

        if ($summary instanceof DomainErrors) {
            throw $summary;
        }

        // After the commit, never inside it: the sink drains at kernel.terminate,
        // so a record written in the closure outlives a rollback.
        $this->auditor->record(
            'review.document_revised',
            AuditOutcome::Success,
            [
                'documentId' => (string) $document->id,
                'projectId' => (string) $document->project->id,
                'versionNumber' => $newVersionNumber,
                'titleChanged' => null !== $title,
                'referencesReplaced' => null !== $references,
                'seriesChanged' => $placesInSeries,
                'workLinkCount' => null === $command->workLinkIds ? null : \count($command->workLinkIds),
                'commentsCarried' => $summary['carried'],
                'commentsOrphaned' => $summary['orphaned'],
            ],
            new AuditSubject('document', (string) $document->id),
        );
        $projectId = $document->project->id ?? throw new \LogicException('A persisted project has an id.');
        $documentId = $document->id ?? throw new \LogicException('A persisted document has an id.');
        $this->events->dispatch(new DocumentVersionPublished($projectId, $documentId, $newVersionNumber));
        $this->events->dispatch(new DocumentStatusChanged($projectId, $documentId));

        return $summary;
    }
}
