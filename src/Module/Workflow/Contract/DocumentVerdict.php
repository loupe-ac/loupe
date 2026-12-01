<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

final readonly class DocumentVerdict
{
    /** @param string $reviewId the lower-case uuid of the review */
    public function __construct(
        public string $reviewId,
        public \DateTimeImmutable $at,
    ) {
    }
}
