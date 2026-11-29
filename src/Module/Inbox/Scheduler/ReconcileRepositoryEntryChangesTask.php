<?php

declare(strict_types=1);

namespace App\Module\Inbox\Scheduler;

use App\Module\Inbox\Command\ReconcileRepositoryEntryChangesCommand;
use App\Module\Inbox\Command\ReconcileRepositoryEntryChangesHandler;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/** The backstop that opens and closes the notices of waiting repository entry changes. */
#[AsCronTask('%app.inbox.repository_entry_sweep_schedule%')]
final readonly class ReconcileRepositoryEntryChangesTask
{
    public function __construct(
        private ReconcileRepositoryEntryChangesHandler $reconcile,
    ) {
    }

    public function __invoke(): void
    {
        ($this->reconcile)(new ReconcileRepositoryEntryChangesCommand());
    }
}
