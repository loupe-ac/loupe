<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

/** Where one document rule stands on one document. */
enum DocumentRuleOutcome: string
{
    /** A run serves the verdict: it waits, runs, or waits for its retry. */
    case Live = 'live';

    /** The rule waits to decide, because the automation of the project is off or a person asked for a retry. */
    case Held = 'held';

    case Failed = 'failed';

    case Stopped = 'stopped';

    case Done = 'done';

    case Covered = 'covered';

    case Ended = 'ended';
}
