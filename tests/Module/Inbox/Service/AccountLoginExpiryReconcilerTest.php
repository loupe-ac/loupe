<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Service;

use App\Exception\DomainErrors;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Event\BridgeAccountsChanged;
use App\Module\Inbox\Command\ReconcileBridgeOutagesCommand;
use App\Module\Inbox\Command\ReconcileBridgeOutagesHandler;
use App\Module\Inbox\Command\RunInboxActionCommand;
use App\Module\Inbox\Command\RunInboxActionHandler;
use App\Module\Inbox\Command\WithdrawInboxItemCommand;
use App\Module\Inbox\Command\WithdrawInboxItemHandler;
use App\Module\Inbox\Entity\InboxAccountLoginExpiry;
use App\Module\Inbox\Entity\InboxActionKind;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Install\InboxInstallFlags;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxAccountLoginExpiryRepository;
use App\Module\Inbox\Repository\InboxAskRepository;
use App\Module\Inbox\Service\AccountLoginExpiryReconciler;
use App\Module\Inbox\Service\AccountLoginReconciler;
use App\Module\Inbox\Service\BridgeOutageReconciler;
use App\Module\Inbox\Service\ItemActions;
use App\Module\Inbox\View\ItemAction;
use App\Module\Project\Entity\Project;
use App\Security\LoginLivenessInterface;
use App\Tests\Module\Inbox\AccountLoginScenario;
use App\Tests\Module\Inbox\InboxFixtures;
use App\Tests\Module\Inbox\QueuedPushes;
use App\Tests\Support\StubLoginLiveness;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/** @phpstan-import-type AccountRow from Bridge */
final class AccountLoginExpiryReconcilerTest extends KernelTestCase
{
    use AccountLoginScenario;
    use InboxFixtures;
    use QueuedPushes;

    private const string IN_TWO_DAYS = '2026-10-18T18:17:58+00:00';

    private EntityManagerInterface $em;
    private MockClock $clock;
    private Project $project;
    private Bridge $bridge;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock(self::NOW);
        self::getContainer()->set('clock', $this->clock);
        self::getContainer()->set(LoginLivenessInterface::class, new StubLoginLiveness());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;

        $this->project = $this->project($em, $this->owner($em, 'login-expiry'), 'login-expiry');
        $em->flush();
        $this->switchFlag($em, InboxInstallFlags::FLAG_INBOX_ENABLED, true);
        $this->bridge = $this->loginBridge($em, $this->project);
        $this->report(self::expiring(self::IN_TWO_DAYS));
    }

    public function test_a_login_that_expires_inside_the_window_opens_one_notice_that_links_no_card_and_pushes_it(): void
    {
        $this->reconcile();

        $episode = $this->onlyEpisode();
        $item = $episode->item;
        self::assertSame(['claude', $this->bridge->id->toRfc4122()], [$episode->account, $episode->bridgeId->toRfc4122()]);
        self::assertSame([InboxItemKind::Notice, InboxItemState::Open, InboxAskOrigin::Loupe], [$item->kind, $item->state, $item->origin]);
        self::assertFalse($item->blocking);
        self::assertFalse($item->accountLogin);
        self::assertTrue($item->dismissible);
        self::assertSame([], $item->cards->toArray());
        self::assertSame('The login of claude on bridge laptop expires on 2026-10-18', $item->title);
        self::assertSame(
            "The login of the account claude on bridge laptop expires on 2026-10-18 at 18:17 UTC. After that time, work on the account can fail until you log in again.\n\nOn the machine of bridge laptop, run `loupe bridge accounts` and follow its fix line. Then run `loupe bridge reload`. Without the reload, the bridge reads a new date only once a day.\n\nThis notice closes when a new login moves the date.",
            $item->body,
        );

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame([(string) $item->id, NotifyInboxOwnerKind::Notice], [$pushes[0]->subjectId, $pushes[0]->kind]);
        $asks = self::getContainer()->get(InboxAskRepository::class);
        self::assertInstanceOf(InboxAskRepository::class, $asks);
        self::assertSame([], $asks->findHolding($item));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function windowEdges(): iterable
    {
        yield 'three days ahead' => ['2026-10-19T12:00:00+00:00', true];
        yield 'one second past three days' => ['2026-10-19T12:00:01+00:00', false];
        yield 'this moment' => ['2026-10-16T12:00:00+00:00', true];
        yield 'long past' => ['2026-09-01T00:00:00+00:00', true];
    }

    #[DataProvider('windowEdges')]
    public function test_the_notice_opens_from_three_days_before_the_expiry(string $date, bool $opens): void
    {
        $this->report(self::expiring($date));

        $this->reconcile();

        self::assertCount($opens ? 1 : 0, $this->episodes());
    }

    public function test_the_text_of_a_past_date_says_that_the_login_expired(): void
    {
        $this->report(self::expiring('2026-10-16T09:05:00+00:00'));

        $this->reconcile();

        $item = $this->onlyEpisode()->item;
        self::assertSame('The login of claude on bridge laptop expired on 2026-10-16', $item->title);
        self::assertStringStartsWith('The login of the account claude on bridge laptop expired on 2026-10-16 at 09:05 UTC. Work on the account can fail until you log in again.', $item->body ?? '');
    }

    public function test_the_notice_turns_to_the_past_when_the_date_passes_and_pushes_no_second_time(): void
    {
        $this->reconcile();
        $item = $this->onlyEpisode()->item;
        $this->jobs()->reset();
        $this->clock->sleep(3 * 86400);

        $this->reconcile();

        self::assertSame('The login of claude on bridge laptop expired on 2026-10-18', $item->title);
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertCount(1, $this->episodes());
        self::assertSame([], $this->queuedPushes());
    }

    public function test_the_body_shows_a_bridge_name_as_text(): void
    {
        $this->bridge->name = '*mac*';
        $this->em->flush();

        $this->reconcile();

        self::assertStringContainsString('on bridge \\*mac\\* expires on', $this->onlyEpisode()->item->body ?? '');
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        $this->reconcile();
        $updatedAt = $this->onlyEpisode()->item->updatedAt;
        $this->jobs()->reset();
        $this->clock->sleep(60);

        $this->reconcile();

        self::assertEquals($updatedAt, $this->onlyEpisode()->item->updatedAt);
        self::assertSame([], $this->queuedPushes());
    }

    public function test_a_date_that_changes_inside_the_window_edits_the_notice(): void
    {
        $this->reconcile();
        $item = $this->onlyEpisode()->item;
        $this->jobs()->reset();
        $this->clock->sleep(60);

        $this->report(self::expiring('2026-10-17T08:00:00+00:00'));
        $this->reconcile();

        self::assertSame('The login of claude on bridge laptop expires on 2026-10-17', $item->title);
        self::assertStringContainsString('expires on 2026-10-17 at 08:00 UTC', $item->body ?? '');
        self::assertEquals($this->clock->now(), $item->updatedAt);
        self::assertSame($item, $this->onlyEpisode()->item);
        self::assertSame([], $this->queuedPushes());
    }

    public function test_the_notice_resolves_when_a_new_login_moves_the_date_past_the_window(): void
    {
        $this->reconcile();
        $episode = $this->onlyEpisode();

        $this->report(self::expiring('2026-11-16T12:00:00+00:00'));
        $this->reconcile();

        self::assertSame(InboxItemState::Resolved, $episode->item->state);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$episode->item->closedBy, $episode->item->closeCause]);
        self::assertNotNull($episode->endedAt);
    }

    /** @return iterable<string, array{string}> */
    public static function endsWithNoNewDate(): iterable
    {
        yield 'the login alert takes over' => ['login-failing'];
        yield 'the login alert takes over with a new date' => ['login-failing-moved'];
        yield 'the row has no date' => ['no-date'];
        yield 'the login alert takes over with no date' => ['login-failing-undated'];
        yield 'an unfollowed bridge whose check fails with no date' => ['unfollowed-unread'];
        yield 'a check that fails with no date while the inbox is off' => ['inbox-off-unread'];
        yield 'the bridge no longer reports the account' => ['no-account'];
        yield 'the bridge stops following the project' => ['unfollowed'];
        yield 'the bridge stops following the project with a new date' => ['unfollowed-moved'];
        yield 'the bridge is gone' => ['gone'];
        yield 'the inbox is off' => ['inbox-off'];
    }

    #[DataProvider('endsWithNoNewDate')]
    public function test_the_notice_is_cancelled_when_its_fact_ends_with_no_new_date(string $change): void
    {
        $this->reconcile();
        $episode = $this->onlyEpisode();
        $later = '2026-11-16T12:00:00+00:00';

        if ('inbox-off-unread' === $change) {
            $this->report(self::failingForAnotherCause());
        }
        match ($change) {
            'login-failing' => $this->bridge->accounts = [['loginExpiresAt' => self::IN_TWO_DAYS] + self::loginFailing()],
            'login-failing-moved' => $this->bridge->accounts = [['loginExpiresAt' => $later] + self::loginFailing()],
            'no-date' => $this->bridge->accounts = [self::ready()],
            'login-failing-undated' => $this->bridge->accounts = [self::loginFailing()],
            'unfollowed-unread' => [$this->bridge->projects, $this->bridge->accounts] = [[], [self::failingForAnotherCause()]],
            'no-account' => $this->bridge->accounts = [],
            'unfollowed' => $this->bridge->projects = [],
            'unfollowed-moved' => [$this->bridge->projects, $this->bridge->accounts] = [[], [self::expiring($later)]],
            'gone' => $this->em->remove($this->bridge),
            'inbox-off', 'inbox-off-unread' => $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false),
            default => throw new \LogicException('Unknown change.'),
        };
        $this->em->flush();
        $this->reconcile();

        self::assertSame(InboxItemState::Cancelled, $episode->item->state);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$episode->item->closedBy, $episode->item->closeCause]);
        self::assertNotNull($episode->endedAt);
        self::assertCount(1, $this->episodes());
    }

    /** A check that fails for another cause keeps the last date, which stays the best fact. */
    public function test_an_account_that_fails_for_another_cause_keeps_its_warning(): void
    {
        $this->report(['loginExpiresAt' => self::IN_TWO_DAYS] + self::failingForAnotherCause());

        $this->reconcile();

        self::assertSame(InboxItemState::Open, $this->onlyEpisode()->item->state);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function unreadStatuses(): iterable
    {
        yield 'an open notice, after a check that timed out' => [false, true];
        yield 'an open notice, after any other failed check' => [false, false];
        yield 'a dismissed notice, after a check that timed out' => [true, true];
        yield 'a dismissed notice, after any other failed check' => [true, false];
    }

    /** A restarted bridge has no date until a check reads the login, so such a row says nothing about the date. */
    #[DataProvider('unreadStatuses')]
    public function test_a_failing_row_with_no_date_leaves_the_notice_as_it_is(bool $dismissed, bool $temporary): void
    {
        $this->reconcile();
        $episode = $this->onlyEpisode();
        if ($dismissed) {
            $this->runAction($episode->item, InboxActionKind::Dismiss);
        }
        $read = static fn (): array => [$episode->item->state, $episode->item->title, $episode->item->body, $episode->item->updatedAt, $episode->endedAt];
        $before = $read();
        $this->jobs()->reset();
        // Past the date, so a pass that still edited the notice would change its text.
        $this->clock->sleep(3 * 86400);

        $this->report($temporary ? ['temporary' => true] + self::failingForAnotherCause() : self::failingForAnotherCause());
        $this->reconcile();
        $sweep = self::getContainer()->get(ReconcileBridgeOutagesHandler::class);
        self::assertInstanceOf(ReconcileBridgeOutagesHandler::class, $sweep);
        self::assertSame(1, $sweep(new ReconcileBridgeOutagesCommand()));

        self::assertSame($before, $read());
        self::assertCount(1, $this->episodes());

        // The recheck reads the same date again.
        $this->report(self::expiring(self::IN_TWO_DAYS));
        $this->reconcile();
        self::assertSame($episode, $this->onlyEpisode());
        self::assertNull($episode->endedAt);
        self::assertSame($before[0], $episode->item->state);
        self::assertSame([], $this->queuedPushes());
    }

    public function test_a_failing_row_with_no_date_opens_no_notice(): void
    {
        $this->report(self::failingForAnotherCause());

        $this->reconcile();

        self::assertSame([], $this->episodes());
    }

    /** @return iterable<string, array{bool}> */
    public static function passOrders(): iterable
    {
        yield 'the login alert first' => [true];
        yield 'the expiry warning first' => [false];
    }

    #[DataProvider('passOrders')]
    public function test_one_account_never_holds_an_open_warning_and_an_open_login_alert_after_both_passes(bool $loginFirst): void
    {
        $bothPasses = function () use ($loginFirst): void {
            $login = self::getContainer()->get(AccountLoginReconciler::class);
            self::assertInstanceOf(AccountLoginReconciler::class, $login);
            if ($loginFirst) {
                $login->reconcile($this->project);
                $this->reconcile();

                return;
            }
            $this->reconcile();
            $login->reconcile($this->project);
        };
        $open = fn (): array => [
            'warnings' => \count(array_filter($this->episodes(), static fn (InboxAccountLoginExpiry $episode): bool => InboxItemState::Open === $episode->item->state)),
            'alerts' => \count(array_filter($this->loginEpisodes(), static fn ($episode): bool => InboxItemState::Open === $episode->item->state)),
        ];

        $bothPasses();
        self::assertSame(['warnings' => 1, 'alerts' => 0], $open());

        $this->report(['loginExpiresAt' => self::IN_TWO_DAYS] + self::loginFailing());
        $bothPasses();
        self::assertSame(['warnings' => 0, 'alerts' => 1], $open());

        $this->report(self::expiring(self::IN_TWO_DAYS));
        $bothPasses();
        self::assertSame(['warnings' => 1, 'alerts' => 0], $open());
    }

    public function test_the_outage_pass_runs_the_expiry_case(): void
    {
        $outages = self::getContainer()->get(BridgeOutageReconciler::class);
        self::assertInstanceOf(BridgeOutageReconciler::class, $outages);

        $outages->reconcile($this->project);

        self::assertSame('claude', $this->onlyEpisode()->account);
    }

    public function test_a_quiet_bridge_keeps_the_notice_open(): void
    {
        $this->reconcile();
        $this->clock->sleep(3600);

        $this->reconcile();

        self::assertSame(InboxItemState::Open, $this->onlyEpisode()->item->state);
    }

    public function test_with_the_inbox_off_no_notice_opens(): void
    {
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false);

        $this->reconcile();

        self::assertSame([], $this->episodes());
    }

    public function test_each_bridge_and_account_gets_its_own_notice(): void
    {
        $this->report(self::expiring(self::IN_TWO_DAYS), self::expiring(self::IN_TWO_DAYS, 'personal'));
        $other = $this->loginBridge($this->em, $this->project, 'studio');
        $other->accounts = [self::expiring(self::IN_TWO_DAYS)];
        $this->em->flush();

        $this->reconcile();

        $titles = array_map(static fn (InboxAccountLoginExpiry $episode): string => $episode->item->title, $this->episodes());
        sort($titles);
        self::assertSame([
            'The login of claude on bridge laptop expires on 2026-10-18',
            'The login of claude on bridge studio expires on 2026-10-18',
            'The login of personal on bridge laptop expires on 2026-10-18',
        ], $titles);
        self::assertCount(3, array_unique(array_map(static fn (InboxAccountLoginExpiry $episode): int => $episode->item->number, $this->episodes())));
    }

    public function test_it_reads_the_account_state_as_stored_and_not_as_loaded(): void
    {
        $this->report(self::ready());
        $this->em->getConnection()->executeStatement('UPDATE bridges SET accounts = :accounts WHERE id = :id', ['accounts' => json_encode([self::expiring(self::IN_TWO_DAYS)], \JSON_THROW_ON_ERROR), 'id' => $this->bridge->id->toRfc4122()]);

        $this->reconcile();

        self::assertCount(1, $this->episodes());
    }

    public function test_a_change_of_the_bridge_accounts_reconciles_the_notice_at_once(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $dispatcher->dispatch(new BridgeAccountsChanged([(string) $this->project->id, (string) Uuid::v7()]));

        self::assertSame('claude', $this->onlyEpisode()->account);
    }

    public function test_a_dismissed_notice_stays_closed_until_the_fact_ends_and_a_new_fact_opens_a_new_one(): void
    {
        $this->reconcile();
        $first = $this->onlyEpisode();
        $this->runAction($first->item, InboxActionKind::Dismiss);
        $title = $first->item->title;
        $this->jobs()->reset();

        $this->report(self::expiring('2026-10-17T08:00:00+00:00'));
        $this->reconcile();

        self::assertSame(InboxItemState::Declined, $first->item->state);
        self::assertCount(1, $this->episodes());
        self::assertNull($first->endedAt);
        self::assertSame($title, $first->item->title, 'a dismissed notice is not edited');
        self::assertSame([], $this->queuedPushes());

        $this->report(self::expiring('2026-11-16T12:00:00+00:00'));
        $this->reconcile();
        self::assertNotNull($first->endedAt);
        self::assertSame(InboxItemState::Declined, $first->item->state);

        $this->report(self::expiring(self::IN_TWO_DAYS));
        $this->reconcile();
        self::assertCount(2, $this->episodes());
    }

    public function test_a_notice_closed_elsewhere_ends_its_episode_and_a_holding_fact_opens_a_new_one(): void
    {
        $this->reconcile();
        $first = $this->onlyEpisode();
        $first->item->state = InboxItemState::Cancelled;
        $first->item->closedAt = $this->clock->now();
        $this->em->flush();

        $this->reconcile();

        self::assertNotNull($first->endedAt);
        self::assertCount(2, $this->episodes());
    }

    public function test_the_notice_cannot_be_withdrawn_and_offers_dismiss_alone_when_no_bridge_opens_item_sessions(): void
    {
        $this->reconcile();
        $item = $this->onlyEpisode()->item;
        $actions = self::getContainer()->get(ItemActions::class);
        self::assertInstanceOf(ItemActions::class, $actions);
        self::assertSame([InboxActionKind::Dismiss], array_map(static fn (ItemAction $action): InboxActionKind => $action->kind, $actions->forItem($item)));

        $withdraw = self::getContainer()->get(WithdrawInboxItemHandler::class);
        self::assertInstanceOf(WithdrawInboxItemHandler::class, $withdraw);
        try {
            $withdraw(new WithdrawInboxItemCommand($item, 'Not needed', null));
            self::fail('The withdrawal went through.');
        } catch (DomainErrors $e) {
            self::assertSame(['itemId' => WithdrawInboxItemHandler::NOTICE_NOT_WITHDRAWABLE], $e->errors);
        }
        self::assertSame(InboxItemState::Open, $item->state);
    }

    /** @return AccountRow */
    private static function expiring(string $date, string $account = 'claude'): array
    {
        return ['loginExpiresAt' => $date] + self::ready($account);
    }

    /** @param AccountRow ...$rows */
    private function report(array ...$rows): void
    {
        $this->bridge->accounts = array_values($rows);
        $this->em->flush();
    }

    private function reconcile(): void
    {
        $reconciler = self::getContainer()->get(AccountLoginExpiryReconciler::class);
        self::assertInstanceOf(AccountLoginExpiryReconciler::class, $reconciler);
        $reconciler->reconcile($this->project);
    }

    private function runAction(InboxItem $item, InboxActionKind $kind): void
    {
        $run = self::getContainer()->get(RunInboxActionHandler::class);
        self::assertInstanceOf(RunInboxActionHandler::class, $run);
        $run(new RunInboxActionCommand(item: $item, kind: $kind, note: '', user: $item->project->owner));
    }

    /** @return list<InboxAccountLoginExpiry> */
    private function episodes(): array
    {
        $repository = self::getContainer()->get(InboxAccountLoginExpiryRepository::class);
        self::assertInstanceOf(InboxAccountLoginExpiryRepository::class, $repository);

        return array_values($repository->findBy([], ['startedAt' => 'ASC', 'id' => 'ASC']));
    }

    private function onlyEpisode(): InboxAccountLoginExpiry
    {
        $episodes = $this->episodes();
        self::assertCount(1, $episodes);

        return $episodes[0];
    }
}
