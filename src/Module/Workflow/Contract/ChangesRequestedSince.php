<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/** Lists the documents that an activation pass evaluates. */
#[AutoconfigureTag(self::TAG)]
interface ChangesRequestedSince
{
    public const string TAG = 'app.workflow_changes_requested_since';

    /** @return list<Uuid> the documents whose newest review requests changes and is not older than the time */
    public function documentIds(\DateTimeImmutable $since): array;
}
