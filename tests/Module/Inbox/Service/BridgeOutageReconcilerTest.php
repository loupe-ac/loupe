<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Service;

use App\Module\Board\Entity\Card;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\BridgeClaimRefusal;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Inbox\Entity\InboxAccountLogin;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxBridgeOutage;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Install\InboxInstallFlags;
use App\Module\Inbox\Messenger\NotifyInboxOwner;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxAccountLoginRepository;
use App\Module\Inbox\Repository\InboxBridgeOutageRepository;
use App\Module\Inbox\Service\BridgeOutageReconciler;
use App\Module\Project\Entity\Project;
use App\Security\LoginLivenessInterface;
use App\Tests\Module\Inbox\InboxFixtures;
use App\Tests\Module\Inbox\QueuedPushes;
use App\Tests\Support\StubLoginLiveness;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/** @phpstan-import-type AccountRow from Bridge */
final class BridgeOutageReconcilerTest extends KernelTestCase
{
    use InboxFixtures;
    use QueuedPushes;

    private const string NOW = '2026-10-16 12:00:00';
    private const string ONLINE_INTRO = 'A bridge is online, but none can take the work of these cards:';
    private const string GENERIC_REMEDY = 'Map this kind of work in the bridge rule file, or set `appPrompts: true`. Run `loupe update` if the bridge is old.';

    private EntityManagerInterface $em;
    private MockClock $clock;
    private BridgeOutageReconciler $reconciler;
    private Project $project;
    private Card $card;

    private StubLoginLiveness $logins;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock(self::NOW);
        self::getContainer()->set('clock', $this->clock);
        $this->logins = new StubLoginLiveness();
        self::getContainer()->set(LoginLivenessInterface::class, $this->logins);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $reconciler = self::getContainer()->get(BridgeOutageReconciler::class);
        self::assertInstanceOf(BridgeOutageReconciler::class, $reconciler);
        $this->reconciler = $reconciler;

        $this->project = $this->project($em, $this->owner($em, 'bridge-outage'), 'bridge-outage');
        $this->card = $this->card($em, $this->project, 12);
        $em->flush();
        $this->switchFlag($em, InboxInstallFlags::FLAG_INBOX_ENABLED, true);
    }

    public function test_work_that_waited_ten_minutes_with_no_bridge_opens_one_notice_that_holds_its_card(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');

        $this->reconciler->reconcile($this->project);

        $outage = $this->onlyOutage();
        $item = $outage->item;
        self::assertSame(InboxItemKind::Notice, $item->kind);
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertFalse($item->blocking);
        self::assertSame(InboxAskOrigin::Loupe, $item->origin);
        self::assertSame('No bridge can take work', $item->title);
        self::assertSame("No bridge is online that can take the work of these cards:\n\n- Card 12: Ship it\n\nStart a bridge, or run `loupe login`.", $item->body);
        self::assertSame($this->project->searchLanguage, $item->searchLanguage);
        self::assertSame([$this->card], $this->cardsOf($item));
        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:49:00'), $outage->startedAt);
        self::assertNull($outage->endedAt);
        self::assertSame(1, $this->searchHits('bridge'));
    }

    public function test_a_new_notice_queues_one_push_and_a_card_joining_it_queues_none(): void
    {
        $this->jobs()->reset();
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');

        $this->reconciler->reconcile($this->project);

        $item = $this->onlyOutage()->item;
        self::assertEquals([new NotifyInboxOwner((string) $item->id, NotifyInboxOwnerKind::Notice)], $this->queuedPushes());

        $this->waitingRequest($this->card($this->em, $this->project, 9), '2026-10-16 11:55:00');
        $this->em->flush();
        $this->reconciler->reconcile($this->project);

        self::assertCount(1, $this->queuedPushes(), 'the second pass only extended the open notice');
    }

    public function test_work_that_waited_less_than_ten_minutes_opens_nothing_until_the_tenth_minute_passes(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:50:01');

        $this->reconciler->reconcile($this->project);

        self::assertSame([], $this->outages());
        self::assertSame(0, $this->itemCount());

        $this->clock->sleep(1);
        $this->reconciler->reconcile($this->project);

        self::assertCount(1, $this->outages());
        self::assertSame(1, $this->itemCount());
    }

    public function test_a_paused_or_an_online_bridge_that_can_take_the_work_opens_nothing(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->pausedReported = true;
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame(0, $this->itemCount());

        $bridge->pausedReported = false;
        $this->em->flush();
        $this->reconciler->reconcile($this->project);

        self::assertSame(0, $this->itemCount());

        // The same request opens the notice once the bridge is quiet and ten minutes passed.
        $this->clock->sleep(3600);
        $this->reconciler->reconcile($this->project);

        self::assertSame(1, $this->itemCount());
    }

    public function test_a_card_whose_work_starts_to_wait_later_joins_the_open_notice_before_its_own_ten_minutes_pass(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $item = $this->onlyOutage()->item;
        $number = $item->number;
        $other = $this->card($this->em, $this->project, 9);
        $this->waitingRequest($other, '2026-10-16 11:55:00');
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        $outage = $this->onlyOutage();
        self::assertSame($item, $outage->item);
        self::assertSame($number, $outage->item->number);
        self::assertSame(1, $this->itemCount());
        self::assertSame([$other, $this->card], $this->cardsOf($outage->item));
        self::assertSame("No bridge is online that can take the work of these cards:\n\n- Card 9: Ship it\n- Card 12: Ship it\n\nStart a bridge, or run `loupe login`.", $outage->item->body);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:49:00'), $outage->startedAt);
    }

    public function test_the_notice_lists_every_waiting_card_when_it_opens(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $other = $this->card($this->em, $this->project, 9);
        $this->waitingRequest($other, '2026-10-16 11:55:00');
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        $outage = $this->onlyOutage();
        self::assertSame([$other, $this->card], $this->cardsOf($outage->item));
        self::assertSame("No bridge is online that can take the work of these cards:\n\n- Card 9: Ship it\n- Card 12: Ship it\n\nStart a bridge, or run `loupe login`.", $outage->item->body);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:49:00'), $outage->startedAt);
    }

    public function test_a_card_that_waited_less_than_ten_minutes_opens_nothing_when_the_due_card_is_deleted(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $other = $this->card($this->em, $this->project, 9);
        $this->waitingRequest($other, '2026-10-16 11:55:00');
        $this->em->remove($this->card);
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame([], $this->outages());
        self::assertSame(0, $this->itemCount());
    }

    public function test_a_second_reconcile_changes_nothing_and_each_project_gets_its_own_notice(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $second = $this->project($this->em, $this->project->owner, 'bridge-outage-second');
        $secondCard = $this->card($this->em, $second, 3);
        $this->waitingRequest($secondCard, '2026-10-16 11:40:00');
        $this->em->flush();

        $this->reconciler->reconcile($this->project);
        $this->reconciler->reconcile($this->project);
        $this->reconciler->reconcile($second);
        $this->reconciler->reconcile($second);

        $outages = $this->outages();
        self::assertCount(2, $outages);
        self::assertSame(2, $this->itemCount());
        self::assertSame([1], array_values(array_unique(array_map(static fn (InboxBridgeOutage $outage): int => $outage->item->number, $outages))));
        self::assertEqualsCanonicalizing([$this->project->id, $second->id], array_map(static fn (InboxBridgeOutage $outage): ?Uuid => $outage->project->id, $outages));
    }

    public function test_the_notice_closes_done_with_a_note_once_a_bridge_can_take_the_work(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $this->bridge(seenSecondsAgo: 5);
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        $outage = $this->onlyOutage();
        $item = $outage->item;
        self::assertSame(InboxItemState::Resolved, $item->state);
        self::assertNull($item->note);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$item->closedBy, $item->closeCause]);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $outage->endedAt);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $item->closedAt);
        self::assertSame([], $this->openOutages());
    }

    public function test_the_notice_closes_done_when_a_bridge_claimed_the_work(): void
    {
        $request = $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $request->state = WorkRequestState::Claimed;
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame(InboxItemState::Resolved, $this->onlyOutage()->item->state);
    }

    public function test_the_notice_closes_done_when_the_only_bridge_that_can_take_the_work_is_paused(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $this->bridge(seenSecondsAgo: 5)->pausedReported = true;
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame(InboxItemState::Resolved, $this->onlyOutage()->item->state);
    }

    public function test_the_notice_closes_obsolete_when_the_waiting_work_ended_with_no_bridge_back(): void
    {
        $request = $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $request->withdraw(WorkRequestState::Cancelled, new \DateTimeImmutable(self::NOW));
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        $outage = $this->onlyOutage();
        self::assertSame(InboxItemState::Cancelled, $outage->item->state);
        self::assertNull($outage->item->note);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$outage->item->closedBy, $outage->item->closeCause]);
        self::assertEquals(new \DateTimeImmutable(self::NOW), $outage->endedAt);
    }

    public function test_the_notice_closes_obsolete_while_the_inbox_is_off(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false);

        $this->reconciler->reconcile($this->project);

        self::assertSame(InboxItemState::Cancelled, $this->onlyOutage()->item->state);
        self::assertSame(1, $this->itemCount());
    }

    public function test_the_inbox_off_opens_no_notice(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false);

        $this->reconciler->reconcile($this->project);

        self::assertSame(0, $this->itemCount());
        self::assertSame([], $this->outages());
    }

    public function test_a_later_outage_opens_a_new_notice_after_the_first_closed(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $this->bridge(seenSecondsAgo: 5);
        $this->em->flush();
        $this->reconciler->reconcile($this->project);
        self::assertSame([], $this->openOutages());

        // The bridge turns quiet, and the work waits ten minutes more.
        $this->clock->sleep(3600);
        $this->reconciler->reconcile($this->project);

        $outages = $this->outages();
        self::assertCount(2, $outages);
        self::assertSame(2, $this->itemCount());
        $open = $this->openOutages();
        self::assertCount(1, $open);
        self::assertSame(2, $open[0]->item->number);
    }

    public function test_an_outage_whose_notice_was_closed_elsewhere_ends_and_a_new_one_opens_while_work_waits(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $first = $this->onlyOutage();
        $first->item->state = InboxItemState::Cancelled;
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertEquals(new \DateTimeImmutable(self::NOW), $first->endedAt);
        $open = $this->openOutages();
        self::assertCount(1, $open);
        self::assertNotSame($first, $open[0]);
        self::assertSame(2, $open[0]->item->number);
    }

    public function test_a_dismissed_notice_stays_closed_while_work_waits_and_its_outage_ends_when_a_bridge_is_back(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->reconciler->reconcile($this->project);
        $first = $this->onlyOutage();
        $first->item->state = InboxItemState::Declined;
        $first->item->closedBy = InboxCloser::Owner;
        $first->item->closedAt = new \DateTimeImmutable(self::NOW);
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame(1, $this->itemCount());
        self::assertNull($first->endedAt);

        $this->bridge(seenSecondsAgo: 5);
        $this->em->flush();
        $this->reconciler->reconcile($this->project);

        self::assertEquals(new \DateTimeImmutable(self::NOW), $first->endedAt);
        self::assertSame(InboxItemState::Declined, $first->item->state);
        self::assertSame([], $this->openOutages());
    }

    public function test_a_card_deleted_before_the_notice_opens_leaves_nothing_to_open(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:49:00');
        $this->em->remove($this->card);
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame([], $this->outages());
        self::assertSame(0, $this->itemCount());
    }

    public function test_a_notice_names_the_expired_login_and_follows_the_login_as_it_expires_and_returns(): void
    {
        $login = Uuid::v7();
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 3600);
        $bridge->loginId = $login;
        $bridge->name = 'macbookpro';
        $this->em->flush();

        $this->reconciler->reconcile($this->project);
        $item = $this->onlyOutage()->item;
        self::assertStringContainsString('Start a bridge, or run `loupe login`.', $this->bodyOf($item));

        $this->logins->expired = [$login->toRfc4122()];
        $this->clock->sleep(60);
        $this->reconciler->reconcile($this->project);
        self::assertStringContainsString('The login of macbookpro expired. Run `loupe login` on that machine.', $this->bodyOf($item));
        self::assertStringNotContainsString('Start a bridge', $this->bodyOf($item));
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:01:00'), $item->updatedAt);

        $this->logins->expired = [];
        $this->reconciler->reconcile($this->project);
        self::assertStringContainsString('Start a bridge, or run `loupe login`.', $this->bodyOf($item));
    }

    public function test_a_notice_names_the_expired_login_while_another_online_bridge_cannot_take_the_work(): void
    {
        $login = Uuid::v7();
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $quiet = $this->bridge(seenSecondsAgo: 3600);
        $quiet->loginId = $login;
        $quiet->name = 'macbookpro';
        $online = $this->bridge(seenSecondsAgo: 10);
        $online->workKinds = ['review'];
        $this->em->flush();
        $this->logins->expired = [$login->toRfc4122()];

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertSame(self::ONLINE_INTRO."\n\n- Card 12: Ship it\n\nThe login of macbookpro expired. Run `loupe login` on that machine.\n\n".self::GENERIC_REMEDY, $body);
    }

    public function test_a_notice_asks_for_a_login_on_each_machine_when_several_logins_expired(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $expired = [];
        foreach (['macbookpro', 'studio'] as $name) {
            $login = Uuid::v7();
            $bridge = $this->bridge(seenSecondsAgo: 3600);
            $bridge->loginId = $login;
            $bridge->name = $name;
            $expired[] = $login->toRfc4122();
        }
        $this->em->flush();
        $this->logins->expired = $expired;

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertStringContainsString('The logins of macbookpro, studio expired. Run `loupe login` on each of those machines.', $body);
        self::assertStringNotContainsString('that machine', $body);
    }

    public function test_a_notice_tells_the_owner_to_update_a_bridge_whose_old_cli_names_no_account(): void
    {
        $request = $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $bridge->cliVersion = '1.32.0';
        $this->refuse($bridge, $request, null);

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertSame(self::ONLINE_INTRO."\n\n- Card 12: Ship it\n\n* macbookpro runs a CLI that names no account in its claims. Run `loupe update` on that machine.", $body);
    }

    public function test_a_notice_names_the_account_that_the_server_refused(): void
    {
        $request = $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->refuse($bridge, $request, 'work');

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertStringStartsWith(self::ONLINE_INTRO, $body);
        self::assertStringContainsString('The server refused macbookpro for the account work. Check the account of the work entry or the experiment variant in `rules.yaml`, then run `loupe bridge reload`.', $body);
        self::assertStringNotContainsString(self::GENERIC_REMEDY, $body);
        self::assertStringNotContainsString('loupe update', $body);
    }

    public function test_a_notice_for_a_current_cli_that_named_no_account_points_at_the_work_entry(): void
    {
        $request = $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $bridge->cliVersion = '1.33.0';
        $this->refuse($bridge, $request, null);

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertStringStartsWith(self::ONLINE_INTRO, $body);
        self::assertStringContainsString('The server refused macbookpro because its claim named no account. Check the work entry in `rules.yaml`, then run `loupe bridge reload`.', $body);
        self::assertStringNotContainsString(self::GENERIC_REMEDY, $body);
        self::assertStringNotContainsString('loupe update', $body);
    }

    public function test_a_notice_lists_a_refused_bridge_once_for_all_the_requests_it_was_refused(): void
    {
        $other = $this->card($this->em, $this->project, 13);
        $this->em->flush();
        $first = $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $second = $this->waitingRequest($other, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->refuse($bridge, $first, 'work');
        $this->refuse($bridge, $second, 'work');

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertStringStartsWith(self::ONLINE_INTRO, $body);
        self::assertSame(1, substr_count($body, 'The server refused macbookpro'));
        self::assertStringNotContainsString(self::GENERIC_REMEDY, $body);
    }

    public function test_a_notice_names_the_failed_account_of_an_online_bridge_that_would_run_the_work(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => 'claude is not on PATH']);

        $this->reconciler->reconcile($this->project);

        $body = $this->bodyOf($this->onlyOutage()->item);
        self::assertSame(self::ONLINE_INTRO."\n\n- Card 12: Ship it\n\n* ".$this->accountLine('work', 'claude is not on PATH'), $body);
        self::assertStringNotContainsString('Start a bridge', $body);
        self::assertStringNotContainsString('No bridge is online', $body);
    }

    public function test_a_notice_adds_the_general_remedy_when_one_waiting_request_has_no_named_cause(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $other = $this->card($this->em, $this->project, 13);
        $this->em->flush();
        $this->waitingRequest($other, '2026-10-16 11:00:00', kind: 'review');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => 'claude is not on PATH']);

        $this->reconciler->reconcile($this->project);

        self::assertSame(
            self::ONLINE_INTRO."\n\n- Card 12: Ship it\n- Card 13: Ship it\n\n* ".$this->accountLine('work', 'claude is not on PATH')."\n\n".self::GENERIC_REMEDY,
            $this->bodyOf($this->onlyOutage()->item),
        );
    }

    public function test_an_open_notice_follows_the_failed_accounts_as_one_is_fixed_and_a_reason_changes(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $other = $this->card($this->em, $this->project, 13);
        $this->em->flush();
        $this->waitingRequest($other, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => 'claude is not on PATH', 'home' => 'not logged in']);
        $this->reconciler->reconcile($this->project);
        $item = $this->onlyOutage()->item;
        // Each failed account shows once, whatever the number of requests it holds back.
        self::assertStringEndsWith("\n\n* ".$this->accountLine('home', 'not logged in')."\n* ".$this->accountLine('work', 'claude is not on PATH'), $this->bodyOf($item));

        $this->clock->sleep(60);
        $this->accounts($bridge, ['work' => 'claude is not on PATH', 'home' => null]);
        $this->reconciler->reconcile($this->project);

        self::assertStringEndsWith("\n\n* ".$this->accountLine('work', 'claude is not on PATH'), $this->bodyOf($item));
        self::assertStringNotContainsString('not logged in', $this->bodyOf($item));
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:01:00'), $item->updatedAt);

        $this->clock->sleep(60);
        $this->accounts($bridge, ['work' => 'login check timed out', 'home' => null]);
        $this->reconciler->reconcile($this->project);

        self::assertStringEndsWith("\n\n* ".$this->accountLine('work', 'login check timed out'), $this->bodyOf($item));
        self::assertStringNotContainsString('not on PATH', $this->bodyOf($item));
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:02:00'), $item->updatedAt);
        self::assertSame(1, $this->itemCount());
    }

    public function test_a_timed_out_check_says_the_bridge_checks_it_again_and_a_fault_keeps_its_text(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['home' => 'not logged in', 'work' => 'login check timed out'], temporary: ['home' => false, 'work' => true]);

        $this->reconciler->reconcile($this->project);

        self::assertSame(
            self::ONLINE_INTRO."\n\n- Card 12: Ship it\n\n* ".$this->accountLine('home', 'not logged in')."\n* ".$this->timedOutLine('work', 'login check timed out'),
            $this->bodyOf($this->onlyOutage()->item),
        );
    }

    public function test_a_stored_failure_with_no_mark_keeps_the_text_of_a_fault(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => 'login check timed out']);
        self::assertArrayNotHasKey('temporary', $bridge->accounts[0]['failedProjects'][0] ?? []);

        $this->reconciler->reconcile($this->project);

        self::assertStringEndsWith("\n\n* ".$this->accountLine('work', 'login check timed out'), $this->bodyOf($this->onlyOutage()->item));
    }

    public function test_an_open_notice_is_rewritten_when_only_the_temporary_mark_changes(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => 'login check timed out'], temporary: ['work' => true]);
        $this->reconciler->reconcile($this->project);
        $item = $this->onlyOutage()->item;
        self::assertStringEndsWith("\n\n* ".$this->timedOutLine('work', 'login check timed out'), $this->bodyOf($item));

        $this->clock->sleep(60);
        $this->accounts($bridge, ['work' => 'login check timed out']);
        $this->reconciler->reconcile($this->project);

        self::assertStringEndsWith("\n\n* ".$this->accountLine('work', 'login check timed out'), $this->bodyOf($item));
        self::assertStringNotContainsString('checks it again', $this->bodyOf($item));
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:01:00'), $item->updatedAt);
    }

    public function test_a_fault_and_a_timeout_that_differ_in_the_mark_alone_each_get_a_line(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $failed = ['projectId' => (string) $this->project->id, 'reason' => 'login check timed out'];
        $bridge->accounts = [['name' => 'work', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['implement'], 'failedProjects' => [$failed, $failed + ['temporary' => true]]]];
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertStringEndsWith(
            "\n\n* ".$this->accountLine('work', 'login check timed out')."\n* ".$this->timedOutLine('work', 'login check timed out'),
            $this->bodyOf($this->onlyOutage()->item),
        );
    }

    public function test_a_reason_cannot_break_out_of_its_line_or_hide_text_as_markup(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => "no <path>\n\n```\r\n# heading\n- item"]);

        $this->reconciler->reconcile($this->project);

        $html = $this->renderedBody();
        self::assertCount(2, $html->filter('ul'), 'the cards and the causes are two lists');
        self::assertCount(2, $html->filter('li'));
        self::assertCount(0, $html->filter('h1, pre'));
        self::assertStringContainsString('no <path> ``` # heading - item. Fix the account', $html->filter('li')->last()->text());
    }

    public function test_a_card_title_that_looks_like_a_tag_stays_text_and_keeps_the_rest_of_the_notice(): void
    {
        $this->card->title = '<script>';
        $other = $this->card($this->em, $this->project, 13);
        $other->title = 'Render <details> blocks';
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $this->waitingRequest($other, '2026-10-16 11:00:00');

        $this->reconciler->reconcile($this->project);

        $html = $this->renderedBody();
        self::assertSame(['Card 12: <script>', 'Card 13: Render <details> blocks'], $html->filter('li')->each(static fn (Crawler $line): string => $line->text()));
        self::assertStringContainsString('Start a bridge, or run loupe login.', $html->text());
    }

    public function test_a_card_title_with_a_line_break_stays_on_the_line_of_its_card(): void
    {
        $this->card->title = "Ship it\n\n# Now\n```";
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');

        $this->reconciler->reconcile($this->project);

        $html = $this->renderedBody();
        self::assertCount(0, $html->filter('h1, pre'));
        self::assertSame(['Card 12: Ship it # Now ```'], $html->filter('li')->each(static fn (Crawler $line): string => $line->text()));
        self::assertStringContainsString('Start a bridge, or run loupe login.', $html->text());
    }

    public function test_a_bridge_label_stays_text_in_the_line_of_a_failed_account(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = '<b>mac*book*';
        $this->accounts($bridge, ['work' => 'not logged in']);

        $this->reconciler->reconcile($this->project);

        $html = $this->renderedBody();
        self::assertCount(0, $html->filter('b, em'));
        self::assertSame('The account work on <b>mac*book* fails its check for this project: not logged in. Fix the account, then run loupe bridge reload on that machine.', $html->filter('li')->last()->text());
    }

    public function test_a_bridge_label_stays_text_in_the_line_of_a_refused_bridge(): void
    {
        $request = $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = '<script>';
        $this->refuse($bridge, $request, 'work');

        $this->reconciler->reconcile($this->project);

        self::assertStringStartsWith('The server refused <script> for the account work. Check', $this->renderedBody()->filter('li')->last()->text());
    }

    public function test_a_bridge_label_stays_text_in_the_line_of_an_expired_login(): void
    {
        $login = Uuid::v7();
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 3600);
        $bridge->loginId = $login;
        $bridge->name = '<script>';
        $this->em->flush();
        $this->logins->expired = [$login->toRfc4122()];

        $this->reconciler->reconcile($this->project);

        self::assertStringContainsString('The login of <script> expired. Run loupe login on that machine.', $this->renderedBody()->text());
    }

    public function test_the_markdown_in_a_reason_stays_text(): void
    {
        $reason = 'run `codex login` [here](https://example.com) *now* **or** _later_ &amp; ![x](https://example.com/x.png) \\<br> https://example.com';
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'macbookpro';
        $this->accounts($bridge, ['work' => $reason]);

        $this->reconciler->reconcile($this->project);

        $line = $this->renderedBody()->filter('li')->last();
        self::assertCount(0, $line->filter('a, img, em, strong, br'));
        self::assertSame(['loupe bridge reload'], $line->filter('code')->each(static fn (Crawler $code): string => $code->text()), 'only the code span of the notice itself');
        self::assertSame('The account work on macbookpro fails its check for this project: '.$reason.'. Fix the account, then run loupe bridge reload on that machine.', $line->text());
    }

    public function test_the_search_finds_a_bridge_by_a_name_with_punctuation(): void
    {
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->name = 'studio-mac.local';
        $this->accounts($bridge, ['work' => 'not logged in']);

        $this->reconciler->reconcile($this->project);

        self::assertSame(1, $this->searchHits('studio-mac.local'));
    }

    /** The body as the page shows it, through the filter of the template. */
    private function renderedBody(): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler('<div>'.$twig->createTemplate('{{ body|inbox_markdown }}')->render(['body' => $this->bodyOf($this->onlyOutage()->item)]).'</div>');
    }

    /**
     * @param array<string, ?string> $accounts  the reason each account fails the project, or null when it passes, by account name
     * @param array<string, bool>    $temporary the accounts that carry the temporary mark, by account name
     */
    private function accounts(Bridge $bridge, array $accounts, array $temporary = []): void
    {
        $bridge->accounts = array_map(
            fn (string $name, ?string $reason): array => [
                'name' => $name,
                'harness' => 'claude',
                'state' => 'ready',
                'reason' => null,
                'kinds' => ['implement'],
                'failedProjects' => null === $reason ? [] : [['projectId' => (string) $this->project->id, 'reason' => $reason] + (($temporary[$name] ?? false) ? ['temporary' => true] : [])],
            ],
            array_keys($accounts),
            array_values($accounts),
        );
        $this->em->flush();
    }

    private function accountLine(string $account, string $reason): string
    {
        return \sprintf('The account %s on macbookpro fails its check for this project: %s. Fix the account, then run `loupe bridge reload` on that machine.', $account, $reason);
    }

    private function timedOutLine(string $account, string $reason): string
    {
        return \sprintf('The check of the account %s on macbookpro timed out: %s. The bridge checks it again within 5 minutes.', $account, $reason);
    }

    private function refuse(Bridge $bridge, WorkRequest $request, ?string $account): void
    {
        $this->em->persist(new BridgeClaimRefusal(Uuid::v7(), $bridge, $request, $account));
        $this->em->flush();
    }

    private function bodyOf(InboxItem $item): string
    {
        return $item->body ?? throw new \LogicException('A notice has a body.');
    }

    public function test_work_that_a_login_alert_holds_opens_no_notice(): void
    {
        $this->loginFailingBridge();
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');

        // One pass opens the login alert first, so the notice never lists the card.
        $this->reconciler->reconcile($this->project);

        self::assertSame([], $this->outages());
        self::assertCount(1, $this->loginAlerts());
        self::assertSame([12], $this->cardNumbersOf($this->loginAlerts()[0]->item));
    }

    public function test_a_dismissed_login_alert_still_keeps_its_work_off_the_notice(): void
    {
        $this->loginFailingBridge();
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $this->reconciler->reconcile($this->project);
        $alert = $this->loginAlerts()[0]->item;
        $alert->state = InboxItemState::Declined;
        $alert->closedBy = InboxCloser::Owner;
        $alert->closedAt = new \DateTimeImmutable(self::NOW);
        $this->em->flush();

        $this->reconciler->reconcile($this->project);

        self::assertSame([], $this->outages());
        self::assertCount(1, $this->loginAlerts());
    }

    public function test_the_notice_lists_only_the_work_that_no_login_alert_holds(): void
    {
        $this->loginFailingBridge();
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $other = $this->card($this->em, $this->project, 13);
        $this->waitingRequest($other, '2026-10-16 11:00:00', 'review');

        $this->reconciler->reconcile($this->project);

        self::assertSame([13], $this->cardNumbersOf($this->onlyOutage()->item));
        self::assertStringNotContainsString('Card 12:', $this->onlyOutage()->item->body ?? '');
        self::assertStringNotContainsString('login expired', $this->onlyOutage()->item->body ?? '');
    }

    public function test_a_card_that_a_login_alert_takes_over_leaves_the_open_notice(): void
    {
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->workKinds = [];
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $other = $this->card($this->em, $this->project, 13);
        $this->waitingRequest($other, '2026-10-16 11:00:00', 'review');
        $this->reconciler->reconcile($this->project);
        self::assertSame([12, 13], $this->cardNumbersOf($this->onlyOutage()->item));

        $bridge->accounts = [self::loginFailingRow()];
        $this->em->flush();
        $this->reconciler->reconcile($this->project);

        $item = $this->onlyOutage()->item;
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertSame([13], $this->cardNumbersOf($item));
        self::assertStringNotContainsString('Card 12:', $item->body ?? '');
    }

    public function test_the_notice_is_cancelled_when_only_work_of_a_login_alert_is_left(): void
    {
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->workKinds = [];
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $this->reconciler->reconcile($this->project);
        $outage = $this->onlyOutage();

        $bridge->accounts = [self::loginFailingRow()];
        $this->em->flush();
        $this->reconciler->reconcile($this->project);

        self::assertSame(InboxItemState::Cancelled, $outage->item->state);
        self::assertSame(InboxCloseCause::FactEnded, $outage->item->closeCause);
        self::assertNotNull($outage->endedAt);
        self::assertCount(1, $this->loginAlerts());
    }

    public function test_the_notice_resolves_when_a_bridge_takes_one_card_and_a_login_alert_holds_the_other(): void
    {
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->workKinds = [];
        $this->waitingRequest($this->card, '2026-10-16 11:00:00');
        $this->waitingRequest($this->card($this->em, $this->project, 13), '2026-10-16 11:00:00', 'review');
        $this->reconciler->reconcile($this->project);
        $outage = $this->onlyOutage();

        $bridge->accounts = [self::loginFailingRow()];
        $bridge->workKinds = ['review'];
        $this->em->flush();
        $this->reconciler->reconcile($this->project);

        self::assertSame(InboxItemState::Resolved, $outage->item->state);
    }

    /** @return AccountRow */
    private static function loginFailingRow(): array
    {
        return ['name' => 'claude', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'kinds' => ['implement'], 'cause' => Bridge::ACCOUNT_CAUSE_LOGIN];
    }

    private function loginFailingBridge(): Bridge
    {
        $bridge = $this->bridge(seenSecondsAgo: 10);
        $bridge->workKinds = [];
        $bridge->accounts = [self::loginFailingRow()];
        $this->em->flush();

        return $bridge;
    }

    /** @return list<InboxAccountLogin> */
    private function loginAlerts(): array
    {
        $repository = self::getContainer()->get(InboxAccountLoginRepository::class);
        self::assertInstanceOf(InboxAccountLoginRepository::class, $repository);

        return array_values($repository->findAll());
    }

    private function waitingRequest(Card $card, string $createdAt, string $kind = 'implement'): WorkRequest
    {
        $request = new WorkRequest(
            project: $card->project,
            subjectType: 'card',
            subjectId: $card->id ?? throw new \LogicException('A stored card has an id.'),
            cardNumber: $card->number,
            kind: $kind,
            capability: null,
            ruleId: 'implement-on-entry',
            createdAt: new \DateTimeImmutable($createdAt),
        );
        $this->em->persist($request);
        $this->em->flush();

        return $request;
    }

    private function bridge(int $seenSecondsAgo): Bridge
    {
        $bridge = new Bridge($this->project->owner, Uuid::v4(), [(string) $this->project->id], 'b4e39aa7', new \DateTimeImmutable(self::NOW)->modify(\sprintf('-%d seconds', $seenSecondsAgo)));
        $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
        $bridge->workKinds = ['implement'];
        $this->em->persist($bridge);
        $this->em->flush();

        return $bridge;
    }

    /** @return list<InboxBridgeOutage> */
    private function outages(): array
    {
        return array_values($this->repository()->findBy([], ['startedAt' => 'ASC', 'id' => 'ASC']));
    }

    /** @return list<InboxBridgeOutage> */
    private function openOutages(): array
    {
        return array_values(array_filter($this->outages(), static fn (InboxBridgeOutage $outage): bool => null === $outage->endedAt));
    }

    private function onlyOutage(): InboxBridgeOutage
    {
        $outages = $this->outages();
        self::assertCount(1, $outages);

        return $outages[0];
    }

    private function itemCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM inbox_items WHERE project_id IN (SELECT id FROM projects WHERE owner_id = :owner)', ['owner' => (string) $this->project->owner->id]);
    }

    /** @return list<Card> */
    private function cardsOf(InboxItem $item): array
    {
        $cards = array_map(static fn (InboxItemCard $link): Card => $link->card, array_values($item->cards->toArray()));
        usort($cards, static fn (Card $a, Card $b): int => $a->number <=> $b->number);

        return $cards;
    }

    /** @return list<int> */
    private function cardNumbersOf(InboxItem $item): array
    {
        return array_map(static fn (Card $card): int => $card->number, $this->cardsOf($item));
    }

    private function searchHits(string $query): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM inbox_items WHERE project_id = :project AND search_vector @@ websearch_to_tsquery('english', :query)",
            ['project' => (string) $this->project->id, 'query' => $query],
        );
    }

    private function repository(): InboxBridgeOutageRepository
    {
        $repository = self::getContainer()->get(InboxBridgeOutageRepository::class);
        self::assertInstanceOf(InboxBridgeOutageRepository::class, $repository);

        return $repository;
    }
}
