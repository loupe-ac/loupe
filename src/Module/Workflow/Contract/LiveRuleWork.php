<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** Reads the live work that a card rule holds. Bridge implements it. */
interface LiveRuleWork
{
    /** Null when the rule has no live request on the card. */
    public function documentOf(Uuid $cardId, string $ruleId): ?LiveRuleDocument;
}
