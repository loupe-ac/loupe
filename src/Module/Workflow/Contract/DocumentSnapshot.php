<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

final readonly class DocumentSnapshot
{
    public function __construct(
        public Uuid $projectId,
        public Uuid $documentId,
    ) {
    }
}
