<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

/** A condition over the facts of one document. A document rule takes only these, and a card rule takes none of them. */
interface DocumentCondition extends Condition
{
}
