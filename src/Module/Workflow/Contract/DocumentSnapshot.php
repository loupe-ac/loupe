<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

final readonly class DocumentSnapshot
{
    /** The subject type of work about a document. */
    public const string SUBJECT_TYPE = 'document';

    public function __construct(
        public Uuid $projectId,
        public Uuid $documentId,
    ) {
    }
}
