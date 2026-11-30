<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

/** The document that the live request of a rule names. */
final readonly class LiveRuleDocument
{
    public function __construct(
        public ?string $documentId,
    ) {
    }
}
