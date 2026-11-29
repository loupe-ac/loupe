<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Scheduler;

use App\Module\Bridge\Entity\Bridge;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Entity\InboxRepositoryEntryChange;
use App\Module\Inbox\Install\InboxInstallFlags;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Inbox\Scheduler\ReconcileRepositoryEntryChangesTask;
use App\Module\Project\Entity\Project;
use App\Tests\Module\Inbox\InboxFixtures;
use App\Tests\Support\ScheduledTasks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/** The backstop of the event: it finds a change that no event reconciled. */
final class ReconcileRepositoryEntryChangesTaskTest extends KernelTestCase
{
    use InboxFixtures;

    private EntityManagerInterface $em;
    private Project $project;
    private Bridge $bridge;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->project = $this->project($em, $this->owner($em, 'entry-sweep'), 'entry-sweep');
        $em->flush();
        $this->bridge = new Bridge($this->project->owner, Uuid::v4(), [(string) $this->project->id], 'b4e39aa7', new \DateTimeImmutable());
        // A diff that holds the words of the query must not matter.
        $this->bridge->repositoryEntries = [['projectId' => (string) $this->project->id, 'state' => 'pending', 'branch' => 'main', 'confirmedBlob' => '', 'pendingBlob' => 'b0b', 'diff' => "\"state\":\"pending\" \\ é\n", 'diffTruncated' => false]];
        $em->persist($this->bridge);
        $em->flush();
        $this->switchFlag($em, InboxInstallFlags::FLAG_INBOX_ENABLED, true);
    }

    public function test_the_sweep_is_registered_on_the_default_schedule_every_five_minutes(): void
    {
        self::assertSame('*/5 * * * *', ScheduledTasks::cronExpressions(self::getContainer())[ReconcileRepositoryEntryChangesTask::class] ?? null);
    }

    public function test_a_waiting_change_that_no_event_reported_gets_its_notice(): void
    {
        $this->task()();

        self::assertCount(1, $this->changes());
    }

    public function test_an_open_notice_closes_when_its_bridge_row_is_gone(): void
    {
        $this->task()();
        $this->em->getConnection()->delete('bridges', ['id' => (string) $this->bridge->id]);

        $this->task()();

        self::assertSame(InboxItemState::Resolved, $this->changes()[0]->item->state);
    }

    public function test_with_the_inbox_off_the_sweep_closes_the_open_notice_and_opens_none(): void
    {
        $this->task()();
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false);

        $this->task()();
        $this->task()();

        self::assertCount(1, $this->changes());
        self::assertSame(InboxItemState::Resolved, $this->changes()[0]->item->state);
    }

    public function test_the_console_command_runs_the_same_sweep(): void
    {
        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException('The kernel is booted.'))->find('app:reconcile-repository-entry-changes'));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Reconciled 1 project(s).', $tester->getDisplay());
        self::assertCount(1, $this->changes());
    }

    private function task(): ReconcileRepositoryEntryChangesTask
    {
        $task = self::getContainer()->get(ReconcileRepositoryEntryChangesTask::class);
        self::assertInstanceOf(ReconcileRepositoryEntryChangesTask::class, $task);

        return $task;
    }

    /** @return list<InboxRepositoryEntryChange> */
    private function changes(): array
    {
        $changes = self::getContainer()->get(InboxRepositoryEntryChangeRepository::class);
        self::assertInstanceOf(InboxRepositoryEntryChangeRepository::class, $changes);

        return array_values($changes->findAll());
    }
}
