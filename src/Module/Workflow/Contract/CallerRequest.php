<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\Uid\Uuid;

/** The work request behind the current call. All properties are null while the run of the credential is not reported. */
final readonly class CallerRequest
{
    public function __construct(
        public ?Uuid $requestId,
        public ?string $subjectType,
        public ?Uuid $subjectId,
    ) {
    }
}
