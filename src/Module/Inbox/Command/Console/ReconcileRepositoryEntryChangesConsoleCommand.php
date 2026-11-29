<?php

declare(strict_types=1);

namespace App\Module\Inbox\Command\Console;

use App\Module\Inbox\Command\ReconcileRepositoryEntryChangesCommand;
use App\Module\Inbox\Command\ReconcileRepositoryEntryChangesHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Opens and closes the notices of waiting repository entry changes, once. The scheduler runs the same work every
 * five minutes through the worker. This is the manual backstop.
 */
#[AsCommand(
    name: 'app:reconcile-repository-entry-changes',
    description: 'Open or close the notices of changes to .loupe/bridge.yaml that wait for a confirmation.',
)]
final class ReconcileRepositoryEntryChangesConsoleCommand extends Command
{
    public function __construct(
        private readonly ReconcileRepositoryEntryChangesHandler $reconcile,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $reconciled = ($this->reconcile)(new ReconcileRepositoryEntryChangesCommand());

        new SymfonyStyle($input, $output)->success(\sprintf('Reconciled %d project(s).', $reconciled));

        return Command::SUCCESS;
    }
}
