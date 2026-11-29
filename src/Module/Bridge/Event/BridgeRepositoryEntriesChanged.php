<?php

declare(strict_types=1);

namespace App\Module\Bridge\Event;

/** A heartbeat changed the repository entry rows of these projects, or the bridge started or stopped following them. Dispatched after the commit, with ids only. */
final readonly class BridgeRepositoryEntriesChanged
{
    /** @param list<string> $projectIds RFC 4122 ids */
    public function __construct(
        public array $projectIds,
    ) {
    }
}
