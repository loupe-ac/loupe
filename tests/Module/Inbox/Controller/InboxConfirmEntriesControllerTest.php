<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Controller;

use App\Module\Bridge\Command\ClaimWorkRequestCommand;
use App\Module\Bridge\Command\ClaimWorkRequestHandler;
use App\Module\Bridge\Command\SettleWorkRequestCommand;
use App\Module\Bridge\Command\SettleWorkRequestHandler;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Inbox\Entity\InboxAction;
use App\Module\Inbox\Entity\InboxActionKind;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Repository\InboxActionRepository;
use App\Module\Inbox\Repository\InboxRepositoryEntryChangeRepository;
use App\Module\Inbox\Service\ItemActions;
use App\Module\Inbox\Service\RepositoryEntryChangeReconciler;
use App\Module\Inbox\View\ItemAction;
use App\Module\Project\Entity\Project;
use App\Tests\Module\Inbox\InboxScenario;
use App\Tests\Module\Workflow\WorkflowProjects;
use App\Tests\Support\AcceptedTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/** The notice of a waiting change of the repository entries, and its Confirm action. */
final class InboxConfirmEntriesControllerTest extends WebTestCase
{
    use InboxScenario;
    use WorkflowProjects;

    private const string DIFF = "implement (added)\n+ run: [bin/setup]\n+ # **bold** <script>alert(1)</script> [link](https://example.com) card:1\n";

    private KernelBrowser $client;
    private Project $project;
    private Bridge $bridge;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->project = $this->workflowProject('inbox-confirm');
        $owner = $this->project->owner;
        $owner->emailVerifiedAt = new \DateTimeImmutable();
        AcceptedTerms::stamp($owner, static::getContainer());
        $this->bridge = new Bridge($owner, Uuid::v4(), [(string) $this->project->id], 'b4e39aa7', new \DateTimeImmutable());
        $this->bridge->name = 'studio';
        $this->bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_ADD_ENTRY, Bridge::CAPABILITY_CONFIRM_ENTRIES];
        $this->em()->persist($this->bridge);
        $this->em()->flush();
        $this->setInboxFlag(true);
        $this->client->loginUser($owner);
    }

    public function test_the_notice_shows_the_diff_as_literal_text_and_offers_confirm(): void
    {
        $item = $this->notice();

        $crawler = $this->page($item);

        $thread = $crawler->filter('#inbox-item-'.$item->number);
        $change = $thread->filter('[data-inbox-entry-change="'.$item->number.'"]');
        self::assertCount(1, $change);
        $code = $change->filter('[data-testid="inbox-entry-change-diff"]');
        self::assertSame(self::DIFF, $code->text(normalizeWhitespace: false));
        self::assertCount(0, $code->children(), 'The diff is text, so it makes no element.');
        self::assertCount(1, $change->filter('.lp-code-dark--wrap'), 'The owner confirms what the block shows, so no line runs out of sight.');
        self::assertStringContainsString('main', $change->filter('.lp-code-dark__label')->text());
        self::assertContains('loupe bridge entries confirm --project '.$this->project->slug, $thread->filter('.lp-inbox-item__body code')->each(static fn (Crawler $code): string => $code->text()));
        self::assertStringContainsString('studio', $thread->filter('.lp-inbox-item__body')->text());
        $main = $thread->filter('.inbox-split__main');
        self::assertSame('Confirm', trim($main->text()));
        self::assertNull($main->attr('disabled'));
        self::assertSame($this->actionPath($item, 'confirm-entries'), parse_url((string) $main->attr('formaction'), \PHP_URL_PATH));
        self::assertCount(0, $thread->filter('[data-inbox-confirm-entries-off]'));
        self::assertCount(1, $thread->filter('[data-inbox-action="dismiss"]'));
    }

    public function test_confirm_opens_a_work_request_for_the_bridge_with_the_blob_of_the_item(): void
    {
        $item = $this->notice();

        $this->confirm($item);

        $action = $this->onlyAction($item);
        self::assertSame(InboxActionKind::ConfirmEntries, $action->kind);
        $request = $this->em()->find(WorkRequest::class, $action->workRequestId);
        self::assertInstanceOf(WorkRequest::class, $request);
        self::assertSame(
            ['confirm-entries', 'confirm-entries', 'inbox:confirm-entries', InboxItem::SUBJECT_TYPE, (string) $item->id, (string) $this->project->id, (string) $this->bridge->id, 'b0b', WorkRequestState::Open],
            [$request->kind, $request->capability, $request->ruleId, $request->subjectType, (string) $request->subjectId, (string) $request->project->id, (string) $request->targetBridgeId, $request->prompt, $request->state],
        );
        self::assertSame([(string) $action->id, (string) $item->id, $item->number], [(string) $request->inboxActionId, (string) $request->inboxItemId, $request->inboxItemNumber]);

        $crawler = $this->client->followRedirect();
        $status = $crawler->filter('#inbox-item-'.$item->number.' [data-inbox-action-status="queued"]');
        self::assertCount(1, $status);
        self::assertStringContainsString('confirmed the change at', $status->filter('.lp-form-hint')->text());
        self::assertCount(1, $status->filter('form.lp-inbox-thread__cancel'));
        $this->assertOff($crawler, $item, 'A confirmation of this change waits for the bridge, or the bridge works on it.');
        self::assertSelectorTextContains('body', 'Confirmation queued');
    }

    public function test_confirm_sends_an_empty_blob_for_a_removal(): void
    {
        $item = $this->notice(pendingBlob: '');

        $this->confirm($item);

        self::assertSame('', $this->em()->find(WorkRequest::class, $this->onlyAction($item)->workRequestId)?->prompt);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rewrites(): iterable
    {
        yield 'another diff' => ['diff', "implement (changed)\n+ run: [bin/other]\n"];
        yield 'another confirmed copy' => ['confirmedBlob', 'd0d'];
        yield 'another branch' => ['branch', 'trunk'];
    }

    /** A rewrite keeps the item and the pending blob, so only what the owner read tells the two versions apart. */
    #[DataProvider('rewrites')]
    public function test_a_confirm_of_a_notice_that_changed_since_the_page_loaded_is_refused(string $field, string $value): void
    {
        $item = $this->notice();
        $read = $this->shownDigest($item);
        $this->rewrite($field, $value);

        $this->confirm($item, $read);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#inbox-item-'.$item->number, 'The change was updated since you opened this page. Read it again, then confirm it.');
        self::assertSame([], $this->actionsOf($item));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM work_requests'));
        // The refused page shows the new version and carries its digest, so the owner can confirm what it shows.
        $fresh = (string) $this->client->getCrawler()->filter('[data-inbox-entry-change-digest]')->attr('value');
        self::assertNotSame($read, $fresh);
        $this->confirm($item, $fresh);
        self::assertCount(1, $this->actionsOf($item));
    }

    /** @return iterable<string, array{?string}> */
    public static function digestsThatNameNothing(): iterable
    {
        yield 'no digest' => [null];
        yield 'an empty digest' => [''];
        yield 'a wrong digest' => [str_repeat('0', 64)];
    }

    #[DataProvider('digestsThatNameNothing')]
    public function test_a_confirm_from_the_page_needs_the_digest_of_what_it_showed(?string $digest): void
    {
        $item = $this->notice();

        $this->post($this->actionPath($item, 'confirm-entries'), 'inbox_response_'.$item->id, null === $digest ? [] : ['entriesDigest' => $digest]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#inbox-item-'.$item->number, 'Read it again, then confirm it.');
        self::assertSame([], $this->actionsOf($item));
    }

    public function test_the_reply_form_carries_the_digest_of_the_shown_change(): void
    {
        $item = $this->notice();

        $digest = $this->page($item)->filter('#inbox-item-'.$item->number.' form.lp-inbox-thread__reply input[type="hidden"][name="inbox_response_'.$item->id.'[entriesDigest]"]');

        self::assertCount(1, $digest);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $digest->attr('value'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function disabledCases(): iterable
    {
        yield 'a bridge that does not accept entries' => ['capability', 'This bridge takes no confirmation from Loupe. Set acceptEntries in its rule file and update the CLI, or run the command on its machine.'];
        yield 'a bridge that takes no work requests' => ['work-requests', 'This bridge takes no confirmation from Loupe. Set acceptEntries in its rule file and update the CLI, or run the command on its machine.'];
        yield 'a diff that is cut' => ['truncated', 'Loupe does not hold the whole change, so you cannot confirm it here. Run the command on the machine of the bridge.'];
        yield 'a bridge that left the project' => ['unfollowed', 'The bridge no longer follows this project.'];
    }

    #[DataProvider('disabledCases')]
    public function test_confirm_stays_visible_with_its_reason_when_it_is_off_and_is_refused(string $case, string $reason): void
    {
        $item = $this->notice(truncated: 'truncated' === $case);
        $bridge = $this->em()->find(Bridge::class, ['owner' => $this->project->owner, 'id' => $this->bridge->id]) ?? throw new \LogicException('Stored.');
        match ($case) {
            'capability' => $bridge->capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS],
            'work-requests' => $bridge->capabilities = [Bridge::CAPABILITY_CONFIRM_ENTRIES],
            'unfollowed' => $bridge->projects = [],
            default => null,
        };
        $this->em()->flush();

        $this->assertOff($this->page($item), $item, $reason);
        $this->confirm($item);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#inbox-item-'.$item->number, 'This action no longer fits the item.');
        self::assertSame([], $this->actionsOf($item));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM work_requests'));
    }

    public function test_a_second_confirm_is_refused_while_the_first_one_is_live(): void
    {
        $item = $this->notice();
        $this->confirm($item);

        $this->confirm($item);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->actionsOf($item));
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM work_requests'));
    }

    public function test_a_done_confirmation_reads_confirmed(): void
    {
        $item = $this->notice();
        $this->confirm($item);
        $this->settle($item, WorkRequestState::Done);

        $status = $this->page($item)->filter('#inbox-item-'.$item->number.' [data-inbox-action-status="confirmed"]');

        self::assertCount(1, $status);
        self::assertStringContainsString('Confirmed on the bridge', $status->filter('.lp-status-chip')->text());
        self::assertStringContainsString('lp-status-chip--ok', (string) $status->filter('.lp-status-chip')->attr('class'));
    }

    public function test_a_refused_confirmation_shows_the_reason_and_offers_confirm_again(): void
    {
        $item = $this->notice();
        $this->confirm($item);
        $this->settle($item, WorkRequestState::Refused, 'fetch-failed');

        $crawler = $this->page($item);

        self::assertStringContainsString('Refused: fetch-failed', $crawler->filter('[data-inbox-action-status="refused"] .lp-status-chip')->text());
        self::assertNull($crawler->filter('#inbox-item-'.$item->number.' .inbox-split__main')->attr('disabled'));
    }

    public function test_cancelling_a_queued_confirmation_withdraws_its_request(): void
    {
        $item = $this->notice();
        $this->confirm($item);
        $action = $this->onlyAction($item);

        $this->post('/projects/'.$this->project->id.'/inbox/items/'.$item->id.'/actions/'.$action->id.'/cancel', 'inbox_action_cancel_'.$action->id);

        self::assertNotNull($this->onlyAction($item)->cancelledAt);
        self::assertSame(WorkRequestState::Cancelled, $this->em()->find(WorkRequest::class, $action->workRequestId)?->state);
    }

    public function test_a_stranger_cannot_confirm(): void
    {
        $item = $this->notice();
        $read = $this->shownDigest($item);
        $this->client->loginUser($this->signedUpUser($this->em(), 'inbox-confirm-stranger'));

        $this->confirm($item, $read);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->actionsOf($item));
    }

    public function test_confirm_is_the_default_action_of_the_notice_alone(): void
    {
        $item = $this->notice();

        $actions = array_map(static fn (ItemAction $action): array => [$action->kind, $action->default], $this->service(ItemActions::class)->forItem($item));

        self::assertSame([InboxActionKind::ConfirmEntries, true], $actions[0]);
        self::assertSame([InboxActionKind::Dismiss, false], $actions[1]);
    }

    private function assertOff(Crawler $crawler, InboxItem $item, string $reason): void
    {
        $thread = $crawler->filter('#inbox-item-'.$item->number);
        $main = $thread->filter('.inbox-split__main[data-inbox-action="confirm-entries"]');
        self::assertCount(1, $main, 'The button stays visible.');
        self::assertNotNull($main->attr('disabled'));
        self::assertSame($reason, trim($thread->filter('[data-inbox-confirm-entries-off]')->text()));
    }

    /** Through the reconciler, so the page reads what a heartbeat would leave. */
    private function notice(string $pendingBlob = 'b0b', bool $truncated = false): InboxItem
    {
        $this->bridge->repositoryEntries = [['projectId' => (string) $this->project->id, 'state' => 'pending', 'branch' => 'main', 'confirmedBlob' => 'c0c', 'pendingBlob' => $pendingBlob, 'diff' => self::DIFF, 'diffTruncated' => $truncated]];
        $this->em()->flush();
        $this->service(RepositoryEntryChangeReconciler::class)->reconcile($this->project);
        $changes = $this->service(InboxRepositoryEntryChangeRepository::class)->findAll();
        self::assertCount(1, $changes);

        return $changes[0]->item;
    }

    private function page(InboxItem $item): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$this->project->id.'/inbox?item='.$item->number);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function actionPath(InboxItem $item, string $kind): string
    {
        return '/projects/'.$this->project->id.'/inbox/items/'.$item->id.'/actions/'.$kind;
    }

    /** Posts what a page loaded now carries, unless the test names the digest of an older page. */
    private function confirm(InboxItem $item, ?string $digest = null): void
    {
        $this->post($this->actionPath($item, 'confirm-entries'), 'inbox_response_'.$item->id, ['entriesDigest' => $digest ?? $this->shownDigest($item)]);
    }

    private function shownDigest(InboxItem $item): string
    {
        $digest = $this->page($item)->filter('#inbox-item-'.$item->number.' [data-inbox-entry-change-digest]');

        // A page with no reply card carries none, such as the page while a confirmation is live.
        return 0 === $digest->count() ? '' : (string) $digest->attr('value');
    }

    /** The next heartbeat of the bridge reports one field otherwise, for the same blob. */
    private function rewrite(string $field, string $value): void
    {
        $bridge = $this->em()->find(Bridge::class, ['owner' => $this->project->owner, 'id' => $this->bridge->id]) ?? throw new \LogicException('Stored.');
        $rows = $bridge->repositoryEntries ?? throw new \LogicException('The notice came from a row.');
        $row = $rows[0];
        $bridge->repositoryEntries = [match ($field) {
            'diff' => [...$row, 'diff' => $value],
            'confirmedBlob' => [...$row, 'confirmedBlob' => $value],
            'branch' => [...$row, 'branch' => $value],
            default => throw new \LogicException($field),
        }];
        $this->em()->flush();
        $project = $this->em()->find(Project::class, $this->project->id) ?? throw new \LogicException('Stored.');
        $this->service(RepositoryEntryChangeReconciler::class)->reconcile($project);
    }

    /** @param array<string, string> $fields */
    private function post(string $url, string $formName, array $fields = []): void
    {
        // 'csrf-token' is the SameOriginCsrfTokenManager sentinel, which a same-origin Referer lets stand in for a signed token.
        $this->client->request(Request::METHOD_POST, $url, [$formName => [...$fields, '_token' => 'csrf-token']], [], ['HTTP_REFERER' => 'http://localhost'.$url]);
    }

    /** Claims and settles as the bridge does: it starts no agent, so its claim names no account. */
    private function settle(InboxItem $item, WorkRequestState $state, ?string $reason = null): void
    {
        $requestId = $this->onlyAction($item)->workRequestId ?? throw new \LogicException('A confirmation has a request.');
        $owner = ($this->em()->find(Project::class, $this->project->id) ?? throw new \LogicException('Stored.'))->owner;
        $bridge = $this->em()->find(Bridge::class, ['owner' => $owner, 'id' => $this->bridge->id]) ?? throw new \LogicException('Stored.');
        $bridge->accounts = [['name' => 'claude', 'harness' => 'claude-code', 'state' => 'ready', 'reason' => null, 'kinds' => [], 'appPrompts' => true]];
        $this->em()->flush();

        $claim = $this->service(ClaimWorkRequestHandler::class)(new ClaimWorkRequestCommand($owner, $this->bridge->id, $requestId, null));
        self::assertNull($claim->refusal);
        $token = $claim->request->claimToken ?? throw new \LogicException('A claimed request has a token.');
        $result = $this->service(SettleWorkRequestHandler::class)(new SettleWorkRequestCommand($owner, $this->bridge->id, $requestId, $token, $state, $reason));
        self::assertNull($result->refusal);
    }

    /** @return list<InboxAction> */
    private function actionsOf(InboxItem $item): array
    {
        $stored = $this->em()->find(InboxItem::class, $item->id) ?? throw new \LogicException('Stored.');

        return $this->service(InboxActionRepository::class)->findByItem($stored);
    }

    private function onlyAction(InboxItem $item): InboxAction
    {
        $actions = $this->actionsOf($item);
        self::assertCount(1, $actions);

        return $actions[0];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = static::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
