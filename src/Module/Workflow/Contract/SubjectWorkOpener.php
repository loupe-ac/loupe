<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** Opens work about a subject that is no card. Bridge implements it. */
interface SubjectWorkOpener
{
    /** Answers done with the id of the new request, alreadyLive, or refused with a code. */
    public function open(Uuid $projectId, string $subjectType, Uuid $subjectId, string $kind, string $ruleId, ?string $prompt): ActionOutcome;
}
