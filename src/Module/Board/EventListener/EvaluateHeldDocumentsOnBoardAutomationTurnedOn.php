<?php

declare(strict_types=1);

namespace App\Module\Board\EventListener;

use App\Module\Board\Event\BoardAutomationSettingsSaved;
use App\Module\Workflow\Contract\DocumentEvaluations;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** A document rule that was due while the automation was off decides again. */
#[AsEventListener]
final readonly class EvaluateHeldDocumentsOnBoardAutomationTurnedOn
{
    public function __construct(
        private DocumentEvaluations $evaluations,
    ) {
    }

    public function __invoke(BoardAutomationSettingsSaved $event): void
    {
        if ($event->turnedOn) {
            $this->evaluations->forHeldOfProject($event->project->id ?? throw new \LogicException('A persisted project has an id.'));
        }
    }
}
