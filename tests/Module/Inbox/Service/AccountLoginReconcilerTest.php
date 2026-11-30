<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Service;

use App\Exception\DomainErrors;
use App\Module\Board\Command\DeleteCardCommand;
use App\Module\Board\Command\DeleteCardHandler;
use App\Module\Board\Entity\Card;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Event\BridgeAccountsChanged;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Inbox\Command\MarkInboxItemsObsoleteCommand;
use App\Module\Inbox\Command\MarkInboxItemsObsoleteHandler;
use App\Module\Inbox\Command\RunInboxActionCommand;
use App\Module\Inbox\Command\RunInboxActionHandler;
use App\Module\Inbox\Command\WithdrawInboxItemCommand;
use App\Module\Inbox\Command\WithdrawInboxItemHandler;
use App\Module\Inbox\Entity\InboxAccountLogin;
use App\Module\Inbox\Entity\InboxActionKind;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Install\InboxInstallFlags;
use App\Module\Inbox\Messenger\NotifyInboxOwnerKind;
use App\Module\Inbox\Repository\InboxAskRepository;
use App\Module\Inbox\Repository\InboxItemRepository;
use App\Module\Inbox\Service\AccountLoginReconciler;
use App\Module\Inbox\Service\ItemActions;
use App\Module\Inbox\View\ItemAction;
use App\Module\Project\Entity\Project;
use App\Module\Workflow\Contract\Actor;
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

final class AccountLoginReconcilerTest extends KernelTestCase
{
    use AccountLoginScenario;
    use InboxFixtures;
    use QueuedPushes;

    private EntityManagerInterface $em;
    private MockClock $clock;
    private Project $project;
    private Card $card;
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

        $this->project = $this->project($em, $this->owner($em, 'account-login'), 'account-login');
        $this->card = $this->card($em, $this->project, 12);
        $em->flush();
        $this->switchFlag($em, InboxInstallFlags::FLAG_INBOX_ENABLED, true);
        $this->bridge = $this->loginBridge($em, $this->project);
    }

    public function test_a_login_failing_account_with_no_open_request_opens_one_blocking_alert_and_pushes_it_as_blocking(): void
    {
        $this->reconcile();

        $episode = $this->onlyEpisode();
        $item = $episode->item;
        self::assertSame(['claude', $this->bridge->id->toRfc4122()], [$episode->account, $episode->bridgeId->toRfc4122()]);
        self::assertSame(InboxItemKind::Wait, $item->kind);
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertSame(InboxAskOrigin::Loupe, $item->origin);
        self::assertTrue($item->blocking);
        self::assertTrue($item->accountLogin);
        self::assertFalse($item->isAutomatic());
        self::assertTrue($item->dismissible);
        self::assertSame('Log in to claude on bridge laptop', $item->title);
        self::assertSame(
            "The login of the account claude on bridge laptop expired. Work that only this account can take waits for a new login.\n\nOn the machine of bridge laptop, run `loupe bridge accounts` and follow its fix line. This alert closes when the login works.\n\nNo card waits for this account yet.",
            $item->body,
        );
        self::assertSame([], $item->cards->toArray());

        $asks = self::getContainer()->get(InboxAskRepository::class)->findHolding($item);
        self::assertCount(1, $asks);
        self::assertNull($asks[0]->sessionId);
        self::assertNull($asks[0]->bridgeId);
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame([(string) $asks[0]->id, NotifyInboxOwnerKind::Ask], [$pushes[0]->subjectId, $pushes[0]->kind]);
    }

    public function test_an_account_whose_only_open_request_is_about_an_inbox_item_gets_an_alert_with_no_card(): void
    {
        $this->bridge->accounts = [['name' => 'claude', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'kinds' => ['inbox-item:implement'], 'cause' => Bridge::ACCOUNT_CAUSE_LOGIN]];
        $this->em->persist(new WorkRequest(
            project: $this->project,
            subjectType: InboxItem::SUBJECT_TYPE,
            subjectId: Uuid::v7(),
            cardNumber: null,
            kind: 'implement',
            capability: null,
            ruleId: 'inbox:start-session',
            createdAt: new \DateTimeImmutable('2026-10-16 11:30:00'),
        ));
        $this->em->flush();

        $this->reconcile();

        $item = $this->onlyEpisode()->item;
        self::assertSame('Log in to claude on bridge laptop', $item->title);
        self::assertStringContainsString('No card waits for this account yet.', $item->body ?? '');
    }

    public function test_the_alert_lists_the_cards_that_wait_and_counts_them_in_its_title(): void
    {
        $this->card->title = 'Ship [it](https://example.com)';
        $this->waitingRequest($this->em, $this->card);

        $this->reconcile();

        $item = $this->onlyEpisode()->item;
        self::assertSame('Log in to claude on bridge laptop: 1 card waits', $item->title);
        self::assertStringContainsString("These cards wait for the account:\n\n- Card 12: Ship \\[it\\]\\(https\\:\\/\\/example\\.com\\)", $item->body ?? '');
        self::assertStringNotContainsString('No card waits', $item->body ?? '');
        self::assertSame([$this->card], $this->cardsOf($item));
    }

    public function test_the_body_shows_a_bridge_name_as_text(): void
    {
        $this->bridge->name = '*mac*';
        $this->em->flush();

        $this->reconcile();

        self::assertStringContainsString('on bridge \\*mac\\* expired.', $this->onlyEpisode()->item->body ?? '');
    }

    public function test_a_card_that_another_ready_account_of_the_same_bridge_can_take_is_not_listed(): void
    {
        $this->bridge->accounts = [self::loginFailing(), self::ready('spare')];
        $this->bridge->workKinds = ['implement'];
        $this->em->flush();
        $this->waitingRequest($this->em, $this->card);

        $this->reconcile();

        self::assertSame([], $this->cardsOf($this->onlyEpisode()->item));
    }

    public function test_a_card_that_another_online_bridge_can_take_is_not_listed(): void
    {
        $other = $this->loginBridge($this->em, $this->project, 'studio');
        $other->accounts = [self::ready()];
        $other->workKinds = ['implement'];
        $this->em->flush();
        $this->waitingRequest($this->em, $this->card);

        $this->reconcile();

        $item = $this->onlyEpisode()->item;
        self::assertSame([], $this->cardsOf($item));
        self::assertSame('Log in to claude on bridge laptop', $item->title);
    }

    public function test_a_card_whose_request_targets_another_bridge_is_not_listed(): void
    {
        $other = $this->loginBridge($this->em, $this->project, 'studio');
        $other->accounts = [self::ready('spare')];
        $this->em->flush();
        $this->waitingRequest($this->em, $this->card, targetBridgeId: $other->id);

        $this->reconcile();

        self::assertSame([], $this->cardsOf($this->onlyEpisode()->item));
    }

    public function test_the_same_account_on_two_bridges_gets_two_alerts(): void
    {
        $this->loginBridge($this->em, $this->project, 'studio');

        $this->reconcile();

        $titles = array_map(static fn (InboxAccountLogin $episode): string => $episode->item->title, $this->loginEpisodes());
        sort($titles);
        self::assertSame(['Log in to claude on bridge laptop', 'Log in to claude on bridge studio'], $titles);
        self::assertCount(2, array_unique(array_map(static fn (InboxAccountLogin $episode): int => $episode->item->number, $this->loginEpisodes())));
    }

    public function test_an_account_that_fails_for_another_cause_gets_no_alert(): void
    {
        $this->bridge->accounts = [self::failingForAnotherCause()];
        $this->em->flush();

        $this->reconcile();

        self::assertSame([], $this->loginEpisodes());
    }

    public function test_running_it_twice_changes_nothing(): void
    {
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $updatedAt = $this->onlyEpisode()->item->updatedAt;
        $this->jobs()->reset();
        $this->clock->sleep(60);
        $this->bridge->lastSeenAt = $this->clock->now();
        $this->em->flush();

        $this->reconcile();

        self::assertEquals($updatedAt, $this->onlyEpisode()->item->updatedAt);
        self::assertSame([], $this->queuedPushes());
    }

    public function test_a_change_of_the_waiting_cards_edits_the_alert_and_never_closes_it(): void
    {
        $this->reconcile();
        $this->jobs()->reset();
        $request = $this->waitingRequest($this->em, $this->card);
        $this->waitingRequest($this->em, $this->card($this->em, $this->project, 13));

        $this->reconcile();

        $item = $this->onlyEpisode()->item;
        self::assertSame('Log in to claude on bridge laptop: 2 cards wait', $item->title);
        self::assertSame([12, 13], array_map(static fn (Card $card): int => $card->number, $this->cardsOf($item)));
        self::assertSame([], $this->queuedPushes());

        $request->state = WorkRequestState::Cancelled;
        $this->em->flush();
        $this->reconcile();
        self::assertSame('Log in to claude on bridge laptop: 1 card waits', $item->title);

        $this->em->getConnection()->executeStatement('UPDATE work_requests SET state = \'cancelled\'');
        $this->em->clear();
        $this->project = $this->em->find(Project::class, $this->project->id) ?? throw new \LogicException('The project is stored.');
        $this->reconcile();

        $item = $this->onlyEpisode()->item;
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertSame('Log in to claude on bridge laptop', $item->title);
        self::assertSame([], $this->cardsOf($item));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM inbox_item_cards WHERE item_id = :item', ['item' => (string) $item->id]));
    }

    public function test_the_alert_resolves_when_the_account_reads_ready(): void
    {
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $episode = $this->onlyEpisode();

        $this->bridge->accounts = [self::ready()];
        $this->bridge->workKinds = ['implement'];
        $this->em->flush();
        $this->reconcile();

        self::assertSame(InboxItemState::Resolved, $episode->item->state);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$episode->item->closedBy, $episode->item->closeCause]);
        self::assertNotNull($episode->endedAt);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM inbox_asks WHERE closed_at IS NULL'));
    }

    /** @return iterable<string, array{string}> */
    public static function endsWithNoRecovery(): iterable
    {
        yield 'the account fails for another cause' => ['other-cause'];
        yield 'the bridge no longer reports the account' => ['no-account'];
        yield 'the bridge stops following the project' => ['unfollowed'];
        yield 'the bridge is gone' => ['gone'];
        yield 'the inbox is off' => ['inbox-off'];
    }

    #[DataProvider('endsWithNoRecovery')]
    public function test_the_alert_is_cancelled_when_its_fact_ends_with_no_recovery(string $change): void
    {
        $this->reconcile();
        $episode = $this->onlyEpisode();

        match ($change) {
            'other-cause' => $this->bridge->accounts = [self::failingForAnotherCause()],
            'no-account' => $this->bridge->accounts = [],
            'unfollowed' => $this->bridge->projects = [],
            'gone' => $this->em->remove($this->bridge),
            'inbox-off' => $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false),
            default => throw new \LogicException('Unknown change.'),
        };
        $this->em->flush();
        $this->reconcile();

        self::assertSame(InboxItemState::Cancelled, $episode->item->state);
        self::assertSame([InboxCloser::Loupe, InboxCloseCause::FactEnded], [$episode->item->closedBy, $episode->item->closeCause]);
        self::assertNotNull($episode->endedAt);
        self::assertCount(1, $this->loginEpisodes());
    }

    public function test_a_quiet_bridge_keeps_the_alert_open(): void
    {
        $this->reconcile();
        $this->clock->sleep(3600);

        $this->reconcile();

        self::assertSame(InboxItemState::Open, $this->onlyEpisode()->item->state);
    }

    public function test_with_the_inbox_off_no_alert_opens(): void
    {
        $this->switchFlag($this->em, InboxInstallFlags::FLAG_INBOX_ENABLED, false);

        $this->reconcile();

        self::assertSame([], $this->loginEpisodes());
    }

    public function test_it_reads_the_account_state_as_stored_and_not_as_loaded(): void
    {
        $this->bridge->accounts = [self::ready()];
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE bridges SET accounts = :accounts WHERE id = :id', ['accounts' => json_encode([self::loginFailing()], \JSON_THROW_ON_ERROR), 'id' => $this->bridge->id->toRfc4122()]);

        $this->reconcile();

        self::assertCount(1, $this->loginEpisodes());
    }

    public function test_a_change_of_the_bridge_accounts_reconciles_the_alert_at_once(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $dispatcher->dispatch(new BridgeAccountsChanged([(string) $this->project->id, (string) Uuid::v7()]));

        self::assertSame('claude', $this->onlyEpisode()->account);
    }

    public function test_a_dismissed_alert_stays_closed_until_the_account_recovers_and_a_new_loss_opens_a_new_one(): void
    {
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $first = $this->onlyEpisode();

        $this->runAction($first->item, InboxActionKind::Dismiss);

        self::assertSame(InboxItemState::Declined, $first->item->state);
        $this->waitingRequest($this->em, $this->card($this->em, $this->project, 13));
        $this->reconcile();
        self::assertCount(1, $this->loginEpisodes());
        self::assertNull($first->endedAt);
        self::assertSame([$this->card], $this->cardsOf($first->item), 'a dismissed alert is not edited');

        $this->bridge = $this->em->find(Bridge::class, ['owner' => $this->project->owner, 'id' => $this->bridge->id]) ?? throw new \LogicException('The bridge is stored.');
        $this->bridge->accounts = [self::ready()];
        $this->em->flush();
        $this->reconcile();
        self::assertNotNull($first->endedAt);
        self::assertSame(InboxItemState::Declined, $first->item->state);

        $this->bridge->accounts = [self::loginFailing()];
        $this->em->flush();
        $this->reconcile();
        self::assertCount(2, $this->loginEpisodes());
    }

    public function test_the_alert_cannot_be_withdrawn(): void
    {
        $this->reconcile();
        $item = $this->onlyEpisode()->item;
        $withdraw = self::getContainer()->get(WithdrawInboxItemHandler::class);
        self::assertInstanceOf(WithdrawInboxItemHandler::class, $withdraw);

        try {
            $withdraw(new WithdrawInboxItemCommand($item, 'Not needed', null));
            self::fail('The withdrawal went through.');
        } catch (DomainErrors $e) {
            self::assertSame(['itemId' => WithdrawInboxItemHandler::WAIT_NOT_WITHDRAWABLE], $e->errors);
        }
        self::assertSame(InboxItemState::Open, $item->state);
    }

    public function test_a_finished_card_does_not_cancel_the_alert(): void
    {
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $item = $this->onlyEpisode()->item;
        $this->card->column = $this->column($this->project, 'done');
        $this->em->flush();
        self::assertTrue($this->card->column->terminal);
        $obsolete = self::getContainer()->get(MarkInboxItemsObsoleteHandler::class);
        self::assertInstanceOf(MarkInboxItemsObsoleteHandler::class, $obsolete);

        // The card move, the column delete and the terminal change all reach this one handler.
        $closed = $this->em->wrapInTransaction(fn (): array => $obsolete(new MarkInboxItemsObsoleteCommand([(string) $this->card->id])));

        self::assertSame([], $closed);
        self::assertSame(InboxItemState::Open, $item->state);
    }

    public function test_a_deleted_card_leaves_the_alert_open(): void
    {
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $itemId = $this->onlyEpisode()->item->id;
        $delete = self::getContainer()->get(DeleteCardHandler::class);
        self::assertInstanceOf(DeleteCardHandler::class, $delete);
        $cardId = $this->card->id;
        // A delete runs in its own request, which has not loaded the alert.
        $this->em->clear();

        $delete(new DeleteCardCommand($this->em->find(Card::class, $cardId) ?? throw new \LogicException('The card is stored.'), Actor::Reviewer));

        $this->em->clear();
        $item = $this->em->find(InboxItem::class, $itemId);
        self::assertInstanceOf(InboxItem::class, $item);
        self::assertSame(InboxItemState::Open, $item->state);
        self::assertSame([], $item->cards->toArray());
    }

    public function test_the_alert_is_no_open_question_of_its_cards(): void
    {
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $items = self::getContainer()->get(InboxItemRepository::class);
        self::assertInstanceOf(InboxItemRepository::class, $items);

        self::assertSame([], $items->findOpenAsksOfCards($this->project, [(string) $this->card->id]));
    }

    public function test_the_alert_offers_only_open_and_dismiss(): void
    {
        $this->bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_SESSION];
        $this->card->column = $this->stageColumn($this->em, $this->project, 'tech-design');
        $this->em->flush();
        $this->waitingRequest($this->em, $this->card);
        $this->reconcile();
        $item = $this->onlyEpisode()->item;
        self::assertSame([$this->card], $this->cardsOf($item));

        self::assertSame([InboxActionKind::Open, InboxActionKind::Dismiss], $this->kinds($item));

        $this->runAction($item, InboxActionKind::Dismiss);
        $item = $this->em->find(InboxItem::class, $item->id) ?? throw new \LogicException('The item is stored.');
        self::assertSame([], $this->kinds($item));
    }

    public function test_the_alert_with_no_card_offers_only_dismiss(): void
    {
        $this->bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_SESSION];
        $this->em->flush();
        $this->reconcile();

        self::assertSame([InboxActionKind::Dismiss], $this->kinds($this->onlyEpisode()->item));
    }

    private function reconcile(): void
    {
        $reconciler = self::getContainer()->get(AccountLoginReconciler::class);
        self::assertInstanceOf(AccountLoginReconciler::class, $reconciler);
        $reconciler->reconcile($this->project);
    }

    private function runAction(InboxItem $item, InboxActionKind $kind): void
    {
        $run = self::getContainer()->get(RunInboxActionHandler::class);
        self::assertInstanceOf(RunInboxActionHandler::class, $run);
        $run(new RunInboxActionCommand(item: $item, kind: $kind, note: '', user: $item->project->owner));
    }

    /** @return list<InboxActionKind> */
    private function kinds(InboxItem $item): array
    {
        $actions = self::getContainer()->get(ItemActions::class);
        self::assertInstanceOf(ItemActions::class, $actions);

        return array_map(static fn (ItemAction $action): InboxActionKind => $action->kind, $actions->forItem($item));
    }

    private function onlyEpisode(): InboxAccountLogin
    {
        $episodes = $this->loginEpisodes();
        self::assertCount(1, $episodes);

        return $episodes[0];
    }

    /** @return list<Card> */
    private function cardsOf(InboxItem $item): array
    {
        $cards = array_values(array_map(static fn ($link): Card => $link->card, $item->cards->toArray()));
        usort($cards, static fn (Card $a, Card $b): int => $a->number <=> $b->number);

        return $cards;
    }
}
