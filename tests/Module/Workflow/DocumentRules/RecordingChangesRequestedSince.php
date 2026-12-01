<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Workflow\Contract\ChangesRequestedSince;
use Symfony\Component\Uid\Uuid;

final class RecordingChangesRequestedSince implements ChangesRequestedSince
{
    public ?\DateTimeImmutable $since = null;

    /** @param list<Uuid> $answer */
    public function __construct(
        private readonly array $answer,
    ) {
    }

    #[\Override]
    public function documentIds(\DateTimeImmutable $since): array
    {
        $this->since = $since;

        return $this->answer;
    }
}
