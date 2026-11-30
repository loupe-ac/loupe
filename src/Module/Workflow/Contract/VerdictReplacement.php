<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

enum VerdictReplacement: string
{
    case Withdrawn = 'withdrawn';

    case Approved = 'approved';

    case NewVersion = 'new-version';
}
