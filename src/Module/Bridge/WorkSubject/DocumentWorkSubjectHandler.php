<?php

declare(strict_types=1);

namespace App\Module\Bridge\WorkSubject;

use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Project\Entity\Project;
use App\Module\Workflow\Contract\DocumentDirectory;
use App\Module\Workflow\Contract\DocumentEvaluations;
use App\Module\Workflow\Contract\DocumentSnapshot;
use Symfony\Component\Uid\Uuid;

/** The document rules read the end of their requests, so each end asks for an evaluation of the document. */
final readonly class DocumentWorkSubjectHandler implements WorkSubjectHandlerInterface
{
    public function __construct(
        private DocumentDirectory $documents,
        private DocumentEvaluations $evaluations,
    ) {
    }

    #[\Override]
    public static function subjectType(): string
    {
        return DocumentSnapshot::SUBJECT_TYPE;
    }

    #[\Override]
    public function subjectExists(Project $project, Uuid $subjectId): bool
    {
        return true === $this->documents->find($subjectId)?->projectId->equals($project->id ?? throw new \LogicException('A persisted project has an id.'));
    }

    #[\Override]
    public function onSettled(WorkRequest $request): void
    {
        $this->evaluations->forDocuments([$request->subjectId]);
    }

    #[\Override]
    public function onExpired(WorkRequest $request): void
    {
        $this->evaluations->forDocuments([$request->subjectId]);
    }
}
