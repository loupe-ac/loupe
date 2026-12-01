<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

interface DocumentWorkStates
{
    /** @return list<DocumentWorkState> the state of each document rule that has one for the document */
    public function of(Uuid $documentId): array;
}
