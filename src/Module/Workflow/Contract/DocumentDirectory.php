<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** Finds and locks documents for the engine. Review implements it. */
interface DocumentDirectory
{
    public function find(Uuid $documentId): ?DocumentSnapshot;

    /**
     * Locks the project row and then the document row, in the order and the mode of a verdict writer, until the
     * transaction ends. Null when no document has the id.
     */
    public function lock(Uuid $documentId): ?DocumentSnapshot;
}
