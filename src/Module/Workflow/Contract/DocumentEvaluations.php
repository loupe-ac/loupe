<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** Asks the engine to evaluate documents again after their facts changed. */
interface DocumentEvaluations
{
    /**
     * Queues one evaluation per document. The message commits with the transaction of the caller.
     *
     * @param list<string|Uuid> $documentIds
     */
    public function forDocuments(array $documentIds): void;

    /** Queues each document of the project whose rule waits for the automation. Call it when the automation turns on. */
    public function forHeldOfProject(Uuid $projectId): void;

    /** False while the app has no document rule. A listener checks it before its own repository read. */
    public function isOn(): bool;
}
