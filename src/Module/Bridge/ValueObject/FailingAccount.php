<?php

declare(strict_types=1);

namespace App\Module\Bridge\ValueObject;

use Symfony\Component\Uid\Uuid;

/** An account of an online bridge that keeps it from one open work request: it failed its check for the project, or its login expired. */
final readonly class FailingAccount
{
    public function __construct(
        public Uuid $bridgeId,
        /** The label of the bridge. */
        public string $label,
        public string $account,
        /** The reason the bridge reported for the failed check. */
        public string $reason,
        /** `login` for an account whose login expired, and null for a failed check of the project. */
        public ?string $cause = null,
        /** True when the check only ran out of time, so the bridge can pass it on a later check. */
        public bool $temporary = false,
    ) {
    }
}
