<?php

declare(strict_types=1);

namespace App\Module\Bridge\Event;

/** The state, the cause or the expiry date of an account of a bridge changed, or a bridge with an expired login or an expiry date changed the projects it follows. Dispatched after the commit, with ids only. */
final readonly class BridgeAccountsChanged
{
    /** @param list<string> $projectIds RFC 4122 ids of every project the bridge follows or followed */
    public function __construct(
        public array $projectIds,
    ) {
    }
}
