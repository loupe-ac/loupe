<?php

declare(strict_types=1);

namespace App\Module\Workflow\Template;

use App\Module\Workflow\Expression\Expression;

/** A rule of the app that acts on one document, and asks a bridge for work on it. */
final readonly class DocumentRule
{
    /**
     * @param list<string> $checks
     * @param list<string> $retryOn        the refusal codes that earn a retry, and any other code fails the run at once
     * @param list<int>    $backoffMinutes the wait before each retry, so its count is the number of retries
     */
    public function __construct(
        public string $id,
        public Expression $when,
        public string $kind,
        public string $prompt,
        public array $checks = [],
        public array $retryOn = [],
        public array $backoffMinutes = [],
    ) {
    }
}
