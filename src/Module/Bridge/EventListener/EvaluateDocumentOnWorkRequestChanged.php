<?php

declare(strict_types=1);

namespace App\Module\Bridge\EventListener;

use App\Module\Bridge\Event\WorkRequestChanged;
use App\Module\Workflow\Contract\DocumentEvaluations;
use App\Module\Workflow\Contract\DocumentSnapshot;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** A change that settles nothing, such as a cancel by a person, also changes what a document rule reads. */
#[AsEventListener]
final readonly class EvaluateDocumentOnWorkRequestChanged
{
    public function __construct(
        private DocumentEvaluations $evaluations,
    ) {
    }

    public function __invoke(WorkRequestChanged $event): void
    {
        if (DocumentSnapshot::SUBJECT_TYPE === $event->subjectType) {
            $this->evaluations->forDocuments([$event->subjectId]);
        }
    }
}
