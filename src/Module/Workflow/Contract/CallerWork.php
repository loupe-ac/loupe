<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** Reads the work of the worker run that makes the current call. Bridge implements it. */
interface CallerWork
{
    /** Null for a call that holds no run credential, and for a run with no work request. */
    public function of(Uuid $projectId): ?CallerRequest;
}
