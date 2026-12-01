<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

final readonly class DocumentWorkState
{
    public function __construct(
        public string $ruleId,
        public DocumentRuleOutcome $outcome,
        public ?string $reason,
        public ?VerdictReplacement $stopCause,
        public ?Uuid $workRequestId,
    ) {
    }
}
