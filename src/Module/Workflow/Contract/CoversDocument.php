<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

/** A document condition that is true while other work revises the document. A document rule that reads it under `not:` is then covered. */
interface CoversDocument extends DocumentCondition
{
}
