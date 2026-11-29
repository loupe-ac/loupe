<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Service;

use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Event\BridgeRepositoryEntriesChanged;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Entity\InboxRepositoryEntryChange;
use App\Module\Inbox\Install\InboxInstallFlags;
use App\Module\Inbox\Messenger\NotifyInboxOwner;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Inbox\Service\RepositoryEntryChangeReconciler;
use App\Module\Project\Entity\Project;
use App\Tests\Module\Inbox\InboxFixtures;
use App\Tests\Module\Inbox\QueuedPushes;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class RepositoryEntryChangeReconcilerTest extends KernelTestCase
{
    use InboxFixtures;
    use QueuedPushes;

    private const string NOW = '2026-10-27 12:00:00';

    private EntityManagerInterface $em;
    private MockClock $clock;
    private Project $project;
    private Bridge $bridge;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock(self::NOW);
        self::getContainer()->set('clock', $this->clock);
        $this->em = $this->service(EntityManagerInterface::class);
        $this->project = $this->project($this->em, $this->owner($this->em, 'entry-change'), 'entry-change');
        $this->em->flush();
        $this->bridge = $this->bridge('studio');
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, true);
    }

    public function test_a_pending_change_opens_one_notice_that_keeps_the_snapshot_the_owner_reads(): void
    {
        $this->report($this->bridge, $this->row(diff: "implement (added)\n+ # Heading <script>alert(1)</script>\n"));

        $this->deliver();

        $change = $this->onlyChange();
        $item = $change->item;
        self::assertSame(InboxItemKind::Notice, $item->kind);
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertSame(InboxAskOrigin::Loupe, $item->origin);
        self::assertFalse($item->blocking);
        self::assertTrue($item->dismissible);
        self::assertSame('A change to .loupe/bridge.yaml waits on studio', $item->title);
        self::assertStringContainsString('studio', (string) $item->body);
        self::assertStringContainsString('main', (string) $item->body);
        self::assertStringContainsString('`loupe bridge entries confirm --project '.$this->project->slug.'`', (string) $item->body);
        // The diff is text of the repository, so it never enters the Markdown body.
        self::assertStringNotContainsString('implement', (string) $item->body);
        self::assertSame(
            [(string) $this->bridge->id, (string) $this->project->owner->id, 'b0b', 'main', 'c0c', "implement (added)\n+ # Heading <script>alert(1)</script>\n", false],
            [(string) $change->bridgeId, (string) $change->bridgeOwnerId, $change->pendingBlob, $change->branch, $change->confirmedBlob, $change->diff, $change->diffTruncated],
        );
        self::assertEquals([new NotifyInboxOwner((string) $item->id, NotifyInboxOwnerKind::Notice)], $this->queuedPushes());
    }

    public function test_the_body_shows_outside_names_as_written(): void
    {
        $this->bridge->name = 'a_*b*';
        $this->report($this->bridge, $this->row(branch: 'feat/[x](y)'));

        $this->deliver();

        $body = (string) $this->onlyChange()->item->body;
        self::assertStringContainsString('a\_\*b\*', $body);
        self::assertStringContainsString('feat\/\[x\]\(y\)', $body);
    }

    public function test_a_removal_opens_a_notice_with_an_empty_blob(): void
    {
        $this->report($this->bridge, $this->row(pendingBlob: ''));
        $this->deliver();
        $this->deliver();

        self::assertSame('', $this->onlyChange()->pendingBlob);
        self::assertStringContainsString('removes', (string) $this->onlyChange()->item->body);
    }

    public function test_a_repeated_event_changes_nothing_more(): void
    {
        $this->report($this->bridge, $this->row());
        $this->deliver();
        $updatedAt = $this->onlyChange()->item->updatedAt;
        $this->clock->sleep(60);

        $this->deliver();
        $this->deliver();

        self::assertEquals($updatedAt, $this->onlyChange()->item->updatedAt);
        self::assertCount(1, $this->queuedPushes());
    }

    public function test_one_bridge_and_another_each_get_a_notice(): void
    {
        $laptop = $this->bridge('laptop');
        $this->report($this->bridge, $this->row());
        $this->report($laptop, $this->row());

        $this->deliver();

        $changes = $this->changes();
        self::assertCount(2, $changes);
        self::assertEqualsCanonicalizing([(string) $this->bridge->id, (string) $laptop->id], array_map(static fn (InboxRepositoryEntryChange $change): string => (string) $change->bridgeId, $changes));
        self::assertNotSame($changes[0]->item->number, $changes[1]->item->number);
    }

    public function test_the_same_blob_rewrites_the_open_notice_in_place(): void
    {
        $this->report($this->bridge, $this->row(diff: 'git could not show it', truncated: true));
        $this->deliver();
        $itemId = (string) $this->onlyChange()->item->id;
        $this->clock->sleep(60);
        $this->report($this->bridge, $this->row(branch: 'trunk', confirmedBlob: 'd0d', diff: 'the whole diff'));

        $this->deliver();

        $change = $this->onlyChange();
        self::assertSame($itemId, (string) $change->item->id);
        self::assertSame(['b0b', 'trunk', 'd0d', 'the whole diff', false], [$change->pendingBlob, $change->branch, $change->confirmedBlob, $change->diff, $change->diffTruncated]);
        self::assertStringContainsString('trunk', (string) $change->item->body);
        self::assertGreaterThan($change->item->createdAt, $change->item->updatedAt);
        self::assertCount(1, $this->queuedPushes(), 'A rewrite sends no second push.');
    }

    public function test_a_newer_blob_closes_the_notice_and_opens_another(): void
    {
        $this->report($this->bridge, $this->row());
        $this->deliver();
        $this->report($this->bridge, $this->row(pendingBlob: 'beef', diff: 'newer'));

        $this->deliver();

        $changes = $this->changes();
        self::assertSame([['b0b', InboxItemState::Resolved], ['beef', InboxItemState::Open]], array_map(static fn (InboxRepositoryEntryChange $change): array => [$change->pendingBlob, $change->item->state], $changes));
        self::assertSame("implement (added)\n", $changes[0]->diff, 'The older notice keeps what the owner read.');
        self::assertNotNull($changes[0]->endedAt);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$changes[0]->item->closedBy, $changes[0]->item->closeCause]);
        self::assertCount(2, $this->queuedPushes());
    }

    /** @return iterable<string, array{string}> */
    public static function endingStates(): iterable
    {
        yield 'confirmed' => ['confirmed'];
        yield 'none' => ['none'];
        yield 'invalid' => ['invalid'];
        yield 'a row that is gone' => ['missing'];
        yield 'a project the bridge no longer follows' => ['unfollowed'];
        yield 'a bridge that is gone' => ['deleted'];
    }

    #[DataProvider('endingStates')]
    public function test_the_notice_closes_when_the_change_no_longer_waits(string $end): void
    {
        $this->report($this->bridge, $this->row());
        $this->deliver();
        match ($end) {
            'missing' => $this->report($this->bridge),
            // The list that the bridge omits stays stored, with the row of the project it left.
            'unfollowed' => $this->bridge->projects = [],
            'deleted' => $this->em->remove($this->bridge),
            default => $this->report($this->bridge, $this->row(state: $end, pendingBlob: '', diff: '')),
        };
        $this->em->flush();

        $this->deliver();

        $change = $this->onlyChange();
        self::assertNotNull($change->endedAt);
        self::assertSame([InboxItemState::Resolved, InboxCloser::Loupe, InboxCloseCause::FactEnded], [$change->item->state, $change->item->closedBy, $change->item->closeCause]);
    }

    public function test_an_unreadable_row_changes_nothing(): void
    {
        $this->report($this->bridge, $this->row());
        $this->deliver();
        $this->report($this->bridge, $this->row(state: 'unreadable', pendingBlob: '', diff: ''));

        $this->deliver();

        $change = $this->onlyChange();
        self::assertNull($change->endedAt);
        self::assertSame(InboxItemState::Open, $change->item->state);
        self::assertSame(['b0b', "implement (added)\n"], [$change->pendingBlob, $change->diff]);
    }

    public function test_a_bridge_that_never_sent_a_list_opens_nothing(): void
    {
        $this->deliver();

        self::assertSame([], $this->changes());
    }

    public function test_a_dismissed_notice_stays_dismissed_for_its_blob_and_opens_again_when_the_change_returns(): void
    {
        $this->report($this->bridge, $this->row());
        $this->deliver();
        $this->dismiss($this->onlyChange()->item);
        $this->report($this->bridge, $this->row(diff: 'another base'));
        $this->deliver();
        $this->report($this->bridge, $this->row(state: 'unreadable', pendingBlob: '', diff: ''));
        $this->deliver();
        $this->report($this->bridge, $this->row());
        $this->deliver();

        self::assertNull($this->onlyChange()->endedAt);
        self::assertSame("implement (added)\n", $this->onlyChange()->diff);
        self::assertCount(1, $this->queuedPushes());

        $this->report($this->bridge, $this->row(state: 'confirmed', pendingBlob: '', diff: ''));
        $this->deliver();
        self::assertSame(InboxItemState::Declined, $this->onlyChange()->item->state);
        self::assertNotNull($this->onlyChange()->endedAt);

        $this->report($this->bridge, $this->row());
        $this->deliver();

        self::assertSame([InboxItemState::Declined, InboxItemState::Open], array_map(static fn (InboxRepositoryEntryChange $change): InboxItemState => $change->item->state, $this->changes()));
    }

    public function test_a_newer_blob_after_a_dismissal_opens_a_new_notice(): void
    {
        $this->report($this->bridge, $this->row());
        $this->deliver();
        $this->dismiss($this->onlyChange()->item);
        $this->report($this->bridge, $this->row(pendingBlob: 'beef'));

        $this->deliver();

        self::assertSame([InboxItemState::Declined, InboxItemState::Open], array_map(static fn (InboxRepositoryEntryChange $change): InboxItemState => $change->item->state, $this->changes()));
    }

    public function test_with_the_inbox_off_nothing_opens_an_open_notice_closes_and_a_dismissed_one_stays(): void
    {
        $laptop = $this->bridge('laptop');
        $this->report($this->bridge, $this->row());
        $this->report($laptop, $this->row());
        $this->deliver();
        $dismissed = $this->changes()[0];
        $this->dismiss($dismissed->item);
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false);

        $this->deliver();

        $changes = $this->changes();
        self::assertCount(2, $changes);
        self::assertSame([InboxItemState::Declined, InboxItemState::Resolved], array_map(static fn (InboxRepositoryEntryChange $change): InboxItemState => $change->item->state, $changes));
        self::assertSame([null, true], array_map(static fn (InboxRepositoryEntryChange $change): ?bool => null === $change->endedAt ? null : true, $changes));

        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, true);
        $this->deliver();

        self::assertCount(3, $this->changes(), 'Only the closed one opens again.');
    }

    /** A heartbeat reconciles from the stored row, never from the copy that the process already holds. */
    public function test_the_reconciler_reads_the_bridge_row_again(): void
    {
        $this->report($this->bridge, $this->row());
        $this->em->getConnection()->update('bridges', ['repository_entries' => '[]'], ['id' => (string) $this->bridge->id]);

        $this->deliver();

        self::assertSame([], $this->changes());
    }

    public function test_another_account_that_names_the_project_opens_nothing(): void
    {
        $stranger = $this->owner($this->em, 'entry-change-stranger');
        $this->em->flush();
        $foreign = new Bridge($stranger, Uuid::v4(), [(string) $this->project->id], 'b4e39aa7', new \DateTimeImmutable());
        $foreign->repositoryEntries = [$this->row()];
        $this->em->persist($foreign);
        $this->em->flush();

        $this->deliver();

        self::assertSame([], $this->changes());
    }

    private function bridge(string $name): Bridge
    {
        $bridge = new Bridge($this->project->owner, Uuid::v4(), [(string) $this->project->id], 'b4e39aa7', new \DateTimeImmutable());
        $bridge->name = $name;
        $this->em->persist($bridge);
        $this->em->flush();

        return $bridge;
    }

    /** @return array{projectId: string, state: string, branch: string, confirmedBlob: string, pendingBlob: string, diff: string, diffTruncated: bool} */
    private function row(string $state = 'pending', string $branch = 'main', string $confirmedBlob = 'c0c', string $pendingBlob = 'b0b', string $diff = "implement (added)\n", bool $truncated = false): array
    {
        return ['projectId' => (string) $this->project->id, 'state' => $state, 'branch' => $branch, 'confirmedBlob' => $confirmedBlob, 'pendingBlob' => $pendingBlob, 'diff' => $diff, 'diffTruncated' => $truncated];
    }

    /** @param array{projectId: string, state: string, branch: string, confirmedBlob: string, pendingBlob: string, diff: string, diffTruncated: bool} ...$rows */
    private function report(Bridge $bridge, array ...$rows): void
    {
        $bridge->repositoryEntries = array_values($rows);
        $this->em->flush();
    }

    private function dismiss(InboxItem $item): void
    {
        $item->state = InboxItemState::Declined;
        $item->closedBy = InboxCloser::Owner;
        $item->closedAt = $this->clock->now();
        $this->em->flush();
    }

    /** Through the event, so the listener is part of what each test proves. */
    private function deliver(): void
    {
        $this->service(EventDispatcherInterface::class)->dispatch(new BridgeRepositoryEntriesChanged([(string) $this->project->id]));
    }

    /** @return list<InboxRepositoryEntryChange> oldest first, and by item number within one second */
    private function changes(): array
    {
        self::assertInstanceOf(RepositoryEntryChangeReconciler::class, $this->service(RepositoryEntryChangeReconciler::class));
        $changes = $this->service(InboxRepositoryEntryChangeRepository::class)->findAll();
        usort($changes, static fn (InboxRepositoryEntryChange $a, InboxRepositoryEntryChange $b): int => $a->item->number <=> $b->item->number);

        return $changes;
    }

    private function onlyChange(): InboxRepositoryEntryChange
    {
        $changes = $this->changes();
        self::assertCount(1, $changes);

        return $changes[0];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
