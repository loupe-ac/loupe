<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

interface DocumentRuleRetry
{
    /**
     * Clears a failure while the served verdict is still the newest review, and queues an evaluation, so the rule
     * decides again. Answers false when there is nothing to retry.
     */
    public function retry(Uuid $documentId, string $ruleId): bool;
}
