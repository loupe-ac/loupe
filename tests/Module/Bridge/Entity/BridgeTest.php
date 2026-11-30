<?php

declare(strict_types=1);

namespace App\Tests\Module\Bridge\Entity;

use App\Module\Account\Entity\User;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Project\Entity\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class BridgeTest extends TestCase
{
    /** @return iterable<string, array{list<string>|null, ?string, bool}> */
    public static function capabilities(): iterable
    {
        yield 'no report' => [null, null, false];
        yield 'commands only' => [[Bridge::CAPABILITY_COMMANDS], null, false];
        yield 'work requests without waits' => [[Bridge::CAPABILITY_WORK_REQUESTS], null, false];
        yield 'waits without work requests' => [[Bridge::CAPABILITY_WAITS], null, false];
        yield 'work requests, no need' => [[Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS], null, true];
        yield 'work requests, a missing need' => [[Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS], Bridge::CAPABILITY_INTERACTIVE, false];
        yield 'work requests and the need' => [[Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_INTERACTIVE], Bridge::CAPABILITY_INTERACTIVE, true];
        yield 'the need alone' => [[Bridge::CAPABILITY_INTERACTIVE], Bridge::CAPABILITY_INTERACTIVE, false];
    }

    /** @param list<string>|null $capabilities */
    #[DataProvider('capabilities')]
    public function test_a_bridge_runs_a_request_when_it_takes_work_requests_and_reports_the_need(?array $capabilities, ?string $need, bool $runs): void
    {
        $bridge = new Bridge(new User('Riley Chen', 'riley@example.com', 'x'), Uuid::v4(), [], 'b4e39aa7', new \DateTimeImmutable());
        $bridge->capabilities = $capabilities;

        self::assertSame($runs, $bridge->canRun($this->request($need)));
        self::assertSame(null !== $capabilities && \in_array(Bridge::CAPABILITY_WORK_REQUESTS, $capabilities, true) && \in_array(Bridge::CAPABILITY_WAITS, $capabilities, true), $bridge->takesWorkRequests());
    }

    public function test_a_bridge_accepts_entries_only_when_it_reports_the_capability(): void
    {
        $bridge = new Bridge(new User('Riley Chen', 'riley@example.com', 'x'), Uuid::v4(), [], 'b4e39aa7', new \DateTimeImmutable());

        self::assertFalse($bridge->acceptsEntries());

        $bridge->capabilities = [Bridge::CAPABILITY_RUN_COMMAND];
        self::assertFalse($bridge->acceptsEntries());

        $bridge->capabilities = [Bridge::CAPABILITY_RUN_COMMAND, Bridge::CAPABILITY_ADD_ENTRY];
        self::assertTrue($bridge->acceptsEntries());
    }

    private const string PROJECT_A = '0199a3c4-0000-7000-8000-00000000000a';
    private const string PROJECT_B = '0199a3c4-0000-7000-8000-00000000000b';
    private const string PROJECT_C = '0199a3c4-0000-7000-8000-00000000000c';

    public function test_a_row_stored_with_neither_project_key_runs_for_every_project(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->commandEntries = [self::commandRow('export', 'old')];

        self::assertSame(self::commandRow('export', 'old'), $bridge->commandEntryFor('export', self::PROJECT_A));
        self::assertSame([self::commandRow('export', 'old')], $bridge->commandEntriesFor(self::PROJECT_A));
        self::assertNull($bridge->commandEntryFor('other', self::PROJECT_A));
    }

    /** @return iterable<string, array{bool}> */
    public static function rowOrders(): iterable
    {
        yield 'the shared row first' => [false];
        yield 'the project row first' => [true];
    }

    #[DataProvider('rowOrders')]
    public function test_each_project_gets_its_own_row_and_the_shared_row_unless_it_is_hidden(bool $reversed): void
    {
        $shared = self::commandRow('export', 'shared') + ['projectId' => null, 'exceptProjects' => [self::PROJECT_A, self::PROJECT_C]];
        $own = self::commandRow('export', 'own') + ['projectId' => self::PROJECT_A, 'exceptProjects' => []];
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->commandEntries = $reversed ? [$own, $shared] : [$shared, $own];

        self::assertSame($own, $bridge->commandEntryFor('export', self::PROJECT_A));
        self::assertSame($shared, $bridge->commandEntryFor('export', self::PROJECT_B));
        self::assertNull($bridge->commandEntryFor('export', self::PROJECT_C), 'The project hides the shared entry, and the other project row is not its own.');
        self::assertSame([self::commandRow('export', 'own')], $bridge->commandEntriesFor(self::PROJECT_A));
        self::assertSame([self::commandRow('export', 'shared')], $bridge->commandEntriesFor(self::PROJECT_B));
        self::assertSame([], $bridge->commandEntriesFor(self::PROJECT_C));
    }

    public function test_the_project_list_holds_one_row_for_each_name_the_project_runs(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->commandEntries = [
            self::commandRow('lint', 'shared lint') + ['projectId' => null, 'exceptProjects' => []],
            self::commandRow('export', 'shared export') + ['projectId' => null, 'exceptProjects' => [self::PROJECT_A]],
            self::commandRow('export', 'export of A') + ['projectId' => self::PROJECT_A],
            self::commandRow('secret', 'secret of B') + ['projectId' => self::PROJECT_B],
        ];

        self::assertSame([self::commandRow('lint', 'shared lint'), self::commandRow('export', 'export of A')], $bridge->commandEntriesFor(self::PROJECT_A));
        self::assertSame([self::commandRow('lint', 'shared lint'), self::commandRow('export', 'shared export'), self::commandRow('secret', 'secret of B')], $bridge->commandEntriesFor(self::PROJECT_B));
        self::assertNull($bridge->commandEntryFor('secret', self::PROJECT_A));
    }

    public function test_the_project_list_keeps_no_report_apart_from_an_empty_one(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');

        self::assertNull($bridge->commandEntriesFor(self::PROJECT_A));
        self::assertNull($bridge->commandEntryFor('export', self::PROJECT_A));

        $bridge->commandEntries = [];
        self::assertSame([], $bridge->commandEntriesFor(self::PROJECT_A));
    }

    /** @return array{name: string, description: string, params: list<array{name: string, pattern: string, description: null}>, run: list<string>, timeout: string} */
    private static function commandRow(string $name, string $description): array
    {
        return ['name' => $name, 'description' => $description, 'params' => [], 'run' => ['make', $name], 'timeout' => '5m'];
    }

    /** @return iterable<string, array{list<string>, ?string, ?string, bool}> */
    public static function appPrompts(): iterable
    {
        $reports = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS];

        yield 'a subject request with a prompt' => [$reports, 'subject-analysis', 'Run it.', true];
        yield 'a subject request with no prompt' => [$reports, 'subject-analysis', null, false];
        yield 'an interactive request with a prompt' => [$reports, Bridge::CAPABILITY_INTERACTIVE, 'Run it.', false];
        yield 'a subject request with a prompt, no app prompts' => [[Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS], 'subject-analysis', 'Run it.', false];
        yield 'app prompts without work requests' => [[Bridge::CAPABILITY_APP_PROMPTS], 'subject-analysis', 'Run it.', false];
    }

    /** @param list<string> $capabilities */
    #[DataProvider('appPrompts')]
    public function test_app_prompts_stand_in_for_a_subject_capability_only_when_the_request_carries_a_prompt(array $capabilities, ?string $need, ?string $prompt, bool $runs): void
    {
        $bridge = new Bridge(new User('Riley Chen', 'riley@example.com', 'x'), Uuid::v4(), [], 'b4e39aa7', new \DateTimeImmutable());
        $bridge->capabilities = $capabilities;

        self::assertSame($runs, $bridge->canRun($this->request($need, $prompt)));
    }

    public function test_a_named_bridge_takes_its_name_as_its_label(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->name = 'laptop';

        self::assertSame('laptop', $bridge->label);
    }

    public function test_a_bridge_with_no_name_takes_the_tail_of_its_id(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->requestedName = 'laptop';

        self::assertSame('0123456789ab', $bridge->label);
    }

    public function test_a_string_id_gives_the_same_label_as_a_uuid(): void
    {
        self::assertSame('0123456789ab', Bridge::labelFor('0199A3C4-0000-7000-8000-0123456789AB', null));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function accountsForAKind(): iterable
    {
        yield 'the account that lists the kind' => ['work', 'implement', true];
        yield 'the app prompts account for a kind it lists' => ['prompts', 'review', true];
        yield 'the app prompts account for a kind another account lists' => ['prompts', 'implement', false];
        yield 'the app prompts account for an unmapped kind' => ['prompts', 'discovery', true];
        yield 'another account for an unmapped kind' => ['work', 'discovery', false];
        yield 'an unlisted account for an unmapped kind' => ['other', 'discovery', false];
        yield 'the app prompts account for a mapped kind that no account runs' => ['prompts', 'teardown', false];
    }

    #[DataProvider('accountsForAKind')]
    public function test_an_account_runs_the_kinds_it_lists_and_the_app_prompts_account_runs_the_unmapped_kinds(string $account, string $workKind, bool $runs): void
    {
        self::assertSame($runs, $this->bridgeWithAppPrompts()->accountRuns($account, $workKind));
    }

    public function test_a_bridge_with_an_app_prompts_account_runs_no_unmapped_kind_on_no_account(): void
    {
        $bridge = $this->bridgeWithAppPrompts();

        self::assertFalse($bridge->runsOnNoAccount('discovery'));
        self::assertTrue($bridge->runsOnNoAccount('teardown'));
    }

    public function test_a_bridge_with_no_app_prompts_account_runs_an_unmapped_kind_on_no_account(): void
    {
        $bridge = $this->bridgeWithAppPrompts(appPrompts: false);

        self::assertTrue($bridge->runsOnNoAccount('discovery'));
        self::assertFalse($bridge->accountRuns('prompts', 'discovery'));
    }

    public function test_a_failed_app_prompts_account_fails_the_project_for_an_unmapped_kind_alone(): void
    {
        $bridge = $this->bridgeWithAppPrompts(failedProjects: [['projectId' => 'p1', 'reason' => 'The login expired.']]);

        self::assertTrue($bridge->failsProjectFor('p1', 'discovery'));
        self::assertFalse($bridge->failsProjectFor('p1', 'implement'));
        self::assertFalse($bridge->failsProjectFor('p2', 'discovery'));
    }

    public function test_the_project_failures_name_each_failed_account_that_runs_the_work_kind(): void
    {
        $bridge = $this->bridgeWithSession(['claude' => [WorkRequest::SESSION_KIND], 'other' => ['implement']]);

        self::assertSame(
            [['account' => 'claude', 'reason' => 'The login expired.', 'temporary' => false]],
            $bridge->projectFailures('p1', Bridge::workKindOf(InboxItem::SUBJECT_TYPE, WorkRequest::SESSION_KIND)),
        );
        self::assertSame([['account' => 'other', 'reason' => 'The login expired.', 'temporary' => false]], $bridge->projectFailures('p1', 'implement'));
        self::assertSame([], $bridge->projectFailures('p2', 'implement'));
    }

    public function test_the_project_failures_keep_the_reason_of_that_project_for_the_app_prompts_account(): void
    {
        $bridge = $this->bridgeWithAppPrompts(failedProjects: [
            ['projectId' => 'p2', 'reason' => 'claude is not on PATH'],
            ['projectId' => 'p1', 'reason' => 'The login expired.'],
        ]);

        self::assertSame([['account' => 'prompts', 'reason' => 'The login expired.', 'temporary' => false]], $bridge->projectFailures('p1', 'discovery'));
        self::assertSame([], $bridge->projectFailures('p1', 'implement'));
    }

    public function test_the_project_failures_keep_the_temporary_mark_of_that_project(): void
    {
        $bridge = $this->bridgeWithAppPrompts(failedProjects: [
            ['projectId' => 'p2', 'reason' => 'claude is not on PATH'],
            ['projectId' => 'p1', 'reason' => 'login check timed out', 'temporary' => true],
        ]);

        self::assertSame([['account' => 'prompts', 'reason' => 'login check timed out', 'temporary' => true]], $bridge->projectFailures('p1', 'discovery'));
        self::assertSame([['account' => 'prompts', 'reason' => 'claude is not on PATH', 'temporary' => false]], $bridge->projectFailures('p2', 'discovery'));
    }

    public function test_an_account_that_lists_the_card_session_runs_the_session_of_an_inbox_item(): void
    {
        $bridge = $this->bridgeWithSession(['claude' => [WorkRequest::SESSION_KIND], 'other' => ['implement']]);
        $inboxSession = Bridge::workKindOf(InboxItem::SUBJECT_TYPE, WorkRequest::SESSION_KIND);

        self::assertTrue($bridge->accountRuns('claude', $inboxSession));
        self::assertFalse($bridge->accountRuns('other', $inboxSession));
        self::assertFalse($bridge->runsOnNoAccount($inboxSession));
        self::assertTrue($bridge->failsProjectFor('p1', $inboxSession));
        self::assertFalse($bridge->failsProjectFor('p2', $inboxSession));
    }

    public function test_the_card_session_alias_covers_the_inbox_item_session_alone(): void
    {
        $bridge = $this->bridgeWithSession(['claude' => [WorkRequest::SESSION_KIND]]);

        self::assertFalse($bridge->accountRuns('claude', 'document:session'));
        self::assertFalse($bridge->accountRuns('claude', Bridge::workKindOf(InboxItem::SUBJECT_TYPE, 'review')));
    }

    public function test_an_account_that_lists_the_inbox_item_session_runs_it(): void
    {
        $inboxSession = Bridge::workKindOf(InboxItem::SUBJECT_TYPE, WorkRequest::SESSION_KIND);
        $bridge = $this->bridgeWithSession(['claude' => [WorkRequest::SESSION_KIND, $inboxSession]]);

        self::assertTrue($bridge->accountRuns('claude', $inboxSession));
        self::assertFalse($bridge->accountRuns('claude', 'implement'));
    }

    public function test_the_login_failures_name_the_failing_login_rows_that_list_the_work_kind(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->accounts = [
            self::accountRow('expired', ['implement'], 'failing', 'login'),
            self::accountRow('ready', ['implement']),
            self::accountRow('broken', ['implement'], 'failing'),
            self::accountRow('stale', ['implement'], 'ready', 'login'),
            self::accountRow('other', ['review'], 'failing', 'login'),
        ];

        self::assertSame(['expired'], array_column($bridge->loginFailures('implement', false), 'name'));
    }

    /** @return iterable<string, array{string, bool, list<string>}> */
    public static function loginFailuresOfTheAppPrompts(): iterable
    {
        yield 'an unmapped kind that runs from the prompt' => ['discovery', true, ['prompts']];
        yield 'an unmapped kind with no prompt' => ['discovery', false, []];
        yield 'a mapped kind that no account lists' => ['teardown', true, []];
        yield 'a kind that a ready account lists' => ['implement', true, []];
    }

    /** @param list<string> $names */
    #[DataProvider('loginFailuresOfTheAppPrompts')]
    public function test_the_app_prompts_account_counts_only_for_an_unmapped_kind_that_runs_from_a_prompt(string $workKind, bool $runsAsAppPrompt, array $names): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->workKinds = ['teardown'];
        $bridge->accounts = [
            self::accountRow('work', ['implement']),
            [...self::accountRow('prompts', [], 'failing', 'login'), 'appPrompts' => true],
        ];

        self::assertSame($names, array_column($bridge->loginFailures($workKind, $runsAsAppPrompt), 'name'));
    }

    /** @return iterable<string, array{?string, ?string, list<string>}> */
    public static function requestsForTheAppPromptsAccount(): iterable
    {
        yield 'a prompt and no capability' => [null, 'Analyse.', ['prompts']];
        yield 'a prompt and a subject capability' => ['subject-analysis', 'Analyse.', ['prompts']];
        yield 'a prompt and another capability' => [Bridge::CAPABILITY_INTERACTIVE, 'Analyse.', []];
        yield 'no prompt' => ['subject-analysis', null, []];
        yield 'a blank prompt' => ['subject-analysis', "  \n", []];
    }

    /** @param list<string> $names */
    #[DataProvider('requestsForTheAppPromptsAccount')]
    public function test_the_app_prompts_account_holds_a_request_only_when_its_prompt_can_stand_in(?string $capability, ?string $prompt, array $names): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->accounts = [[...self::accountRow('prompts', [], 'failing', 'login'), 'appPrompts' => true]];

        self::assertSame($names, array_column($bridge->loginFailuresFor($this->request($capability, $prompt)), 'name'));
    }

    public function test_an_account_that_lists_the_kind_holds_a_request_whatever_its_capability_and_prompt(): void
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->accounts = [self::accountRow('work', ['analysis:analysis'], 'failing', 'login')];

        self::assertSame(['work'], array_column($bridge->loginFailuresFor($this->request('subject-analysis')), 'name'));
    }

    /**
     * @param list<string>      $kinds
     * @param 'ready'|'failing' $state
     *
     * @return array{name: string, harness: string, state: 'ready'|'failing', reason: ?string, kinds: list<string>, cause?: 'login'}
     */
    private static function accountRow(string $name, array $kinds, string $state = 'ready', ?string $cause = null): array
    {
        $row = ['name' => $name, 'harness' => 'claude', 'state' => $state, 'reason' => null, 'kinds' => $kinds];
        if ('login' === $cause) {
            $row['cause'] = $cause;
        }

        return $row;
    }

    /** @param array<string, list<string>> $kinds */
    private function bridgeWithSession(array $kinds): Bridge
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->workKinds = ['implement', 'document:session', 'inbox-item:review', WorkRequest::SESSION_KIND, Bridge::workKindOf(InboxItem::SUBJECT_TYPE, WorkRequest::SESSION_KIND)];
        $bridge->accounts = array_map(
            static fn (string $name, array $listed): array => ['name' => $name, 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => $listed, 'failedProjects' => [['projectId' => 'p1', 'reason' => 'The login expired.']]],
            array_keys($kinds),
            array_values($kinds),
        );

        return $bridge;
    }

    /** @param list<array{projectId: string, reason: string, temporary?: bool}> $failedProjects */
    private function bridgeWithAppPrompts(bool $appPrompts = true, array $failedProjects = []): Bridge
    {
        $bridge = $this->bridge('0199a3c4-0000-7000-8000-0123456789ab');
        $bridge->workKinds = ['implement', 'review', 'teardown'];
        $bridge->accounts = [
            ['name' => 'work', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['implement']],
            ['name' => 'prompts', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['review'], 'failedProjects' => $failedProjects, 'appPrompts' => $appPrompts],
        ];

        return $bridge;
    }

    private function request(?string $capability, ?string $prompt = null): WorkRequest
    {
        $request = new WorkRequest(
            project: $this->createStub(Project::class),
            subjectType: 'analysis',
            subjectId: Uuid::v7(),
            cardNumber: null,
            kind: 'analysis',
            capability: $capability,
            ruleId: 'insights.analysis',
            createdAt: new \DateTimeImmutable(),
        );
        $request->prompt = $prompt;

        return $request;
    }

    private function bridge(string $id): Bridge
    {
        return new Bridge(new User('Riley Chen', 'riley@example.com', 'x'), Uuid::fromString($id), [], 'b4e39aa7', new \DateTimeImmutable());
    }
}
