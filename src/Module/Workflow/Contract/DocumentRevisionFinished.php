<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** The run of a document rule ended after it wrote a version. Dispatched after the commit. */
final readonly class DocumentRevisionFinished
{
    public function __construct(
        public Uuid $projectId,
        public Uuid $documentId,
        public string $ruleId,
        public int $versionNumber,
    ) {
    }
}
