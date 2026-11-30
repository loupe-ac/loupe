<?php

declare(strict_types=1);

namespace App\Tests\Module\Bridge\Service;

use App\Module\Account\Entity\User;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\BridgeClaimRefusal;
use App\Module\Bridge\Entity\BridgeWorkMatch;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Service\BridgeLiveness;
use App\Module\Bridge\Service\WorkTakers;
use App\Module\Bridge\ValueObject\AccountLimitCause;
use App\Module\Bridge\ValueObject\FailingAccount;
use App\Module\Bridge\ValueObject\RefusedTaker;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Bridge\ValueObject\WorkSubject;
use App\Module\Bridge\ValueObject\WorkTakerReading;
use App\Module\Bridge\ValueObject\WorkTakerState;
use App\Module\Bridge\Workflow\WorkTakerFacts;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Project\Entity\Project;
use App\Tests\Module\Bridge\BridgeScenario;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

final class WorkTakersTest extends KernelTestCase
{
    use BridgeScenario;

    private const string NOW = '2026-10-16 12:00:00';

    public function test_a_project_with_no_bridge_has_no_taker_from_the_start_of_the_wait(): void
    {
        [$project, $request] = $this->scenario('no-bridge');

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::None, $reading->state);
        self::assertEquals($request->createdAt, $reading->noTakerSince);
        self::assertNull($reading->quietAt);
    }

    public function test_capable_for_reads_a_kind_with_no_request(): void
    {
        [$project, , $owner] = $this->scenario('capable-for');

        self::assertSame(WorkTakerState::None, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', true)->state);

        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['fix']);
        $reading = $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', true);
        self::assertSame([WorkTakerState::NotCapable, true], [$reading->state, $reading->appPromptsMissing]);

        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['discovery']);
        self::assertSame(WorkTakerState::Available, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', false)->state);
    }

    public function test_capable_for_reads_the_work_kind_of_the_subject_type(): void
    {
        [$project, , $owner] = $this->scenario('capable-for-subject');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:review']);

        self::assertSame(WorkTakerState::Available, $this->service()->capableFor($project, 'analysis', 'review', false)->state);
        self::assertSame(WorkTakerState::NotCapable, $this->service()->capableFor($project, WorkSubject::CARD, 'review', false)->state);

        $bridge->workKinds = ['review'];
        $this->em()->flush();

        self::assertSame(WorkTakerState::NotCapable, $this->service()->capableFor($project, 'analysis', 'review', false)->state);
        self::assertSame(WorkTakerState::Available, $this->service()->capableFor($project, WorkSubject::CARD, 'review', false)->state);
    }

    public function test_capable_for_counts_a_failed_account_only_for_the_work_kind_of_the_subject_type(): void
    {
        [$project, , $owner] = $this->scenario('capable-for-subject-failed');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['review', 'analysis:review']);
        $bridge->accounts = [['name' => 'one', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['analysis:review'], 'failedProjects' => [['projectId' => (string) $project->id, 'reason' => 'claude is not on PATH']]]];
        $this->em()->flush();

        self::assertSame(WorkTakerState::NotCapable, $this->service()->capableFor($project, 'analysis', 'review', false)->state);
        self::assertSame(WorkTakerState::Available, $this->service()->capableFor($project, WorkSubject::CARD, 'review', false)->state);
    }

    public function test_capable_for_takes_app_prompts_only_for_work_that_ships_a_prompt(): void
    {
        [$project, , $owner] = $this->scenario('capable-for-prompts');
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: [], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);

        self::assertSame(WorkTakerState::Available, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', true)->state);
        self::assertSame(WorkTakerState::NotCapable, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', false)->state);
    }

    public function test_an_online_bridge_that_runs_the_kind_is_a_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('available');
        $this->bridge($owner, $project, seenSecondsAgo: 10);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_the_answer_changes_one_second_after_the_newest_online_taker_turns_quiet(): void
    {
        [$project, $request, $owner] = $this->scenario('quiet-at');
        $this->bridge($owner, $project, seenSecondsAgo: 100);
        $newest = $this->bridge($owner, $project, seenSecondsAgo: 10);

        $reading = $this->read($project, $request);

        self::assertEquals($newest->lastSeenAt->modify(\sprintf('+%d seconds', $this->window() + 1)), $reading->quietAt);
    }

    public function test_a_bridge_seen_exactly_at_the_quiet_limit_is_still_online(): void
    {
        [$project, $request, $owner] = $this->scenario('limit');
        $this->bridge($owner, $project, seenSecondsAgo: $this->window());

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_bridge_seen_one_second_past_the_quiet_limit_is_quiet(): void
    {
        [$project, $request, $owner] = $this->scenario('past-limit');
        $this->bridge($owner, $project, seenSecondsAgo: $this->window() + 1);

        self::assertSame(WorkTakerState::None, $this->read($project, $request)->state);
    }

    public function test_the_wait_counts_from_the_moment_the_last_taker_went_quiet(): void
    {
        [$project, $request, $owner] = $this->scenario('went-quiet', createdAt: '2026-10-16 08:00:00');
        $quiet = $this->bridge($owner, $project, seenSecondsAgo: 3600);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::None, $reading->state);
        self::assertEquals($quiet->lastSeenAt->modify(\sprintf('+%d seconds', $this->window())), $reading->noTakerSince);
    }

    public function test_the_wait_counts_from_the_request_when_the_bridge_went_quiet_before_it(): void
    {
        [$project, $request, $owner] = $this->scenario('quiet-before', createdAt: '2026-10-16 11:50:00');
        $this->bridge($owner, $project, seenSecondsAgo: 7200);

        self::assertEquals($request->createdAt, $this->read($project, $request)->noTakerSince);
    }

    public function test_a_reopened_request_counts_from_its_reopening(): void
    {
        [$project, $request] = $this->scenario('reopened', createdAt: '2026-10-16 08:00:00', reopenedAt: '2026-10-16 11:00:00');

        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:00:00'), $this->read($project, $request)->noTakerSince);
    }

    public function test_a_bridge_paused_by_a_person_or_by_its_own_report_is_paused(): void
    {
        [$project, $request, $owner] = $this->scenario('paused');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);

        $bridge->pauseRequested = true;
        $this->em()->flush();
        self::assertSame(WorkTakerState::Paused, $this->read($project, $request)->state);

        $bridge->pauseRequested = false;
        $bridge->pausedReported = true;
        $this->em()->flush();
        self::assertSame(WorkTakerState::Paused, $this->read($project, $request)->state);

        $bridge->pausedReported = false;
        $this->em()->flush();
        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_one_unpaused_online_bridge_beats_a_paused_one(): void
    {
        [$project, $request, $owner] = $this->scenario('mixed');
        $paused = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $paused->pausedReported = true;
        $this->bridge($owner, $project, seenSecondsAgo: 20);
        $this->em()->flush();

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_paused_bridge_that_went_quiet_leaves_no_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('paused-quiet');
        $paused = $this->bridge($owner, $project, seenSecondsAgo: 3600);
        $paused->pauseRequested = true;
        $this->em()->flush();

        self::assertSame(WorkTakerState::None, $this->read($project, $request)->state);
    }

    public function test_a_bridge_without_the_kind_is_no_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('other-kind');
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['fix']);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);
    }

    public function test_a_bridge_with_an_account_that_failed_the_project_for_the_kind_is_no_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('failed-project');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $this->failedAccounts($bridge, ['one', 'two'], [], (string) $project->id);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);

        $this->failedAccounts($bridge, ['one', 'two'], ['one'], (string) $project->id);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state, 'the bridge skips the kind when one variant account failed');
    }

    public function test_the_not_capable_reading_names_each_failed_account_and_its_bridge(): void
    {
        [$project, $request, $owner] = $this->scenario('failing-named');
        $older = $this->bridge($owner, $project, seenSecondsAgo: 20);
        $this->failedAccounts($older, ['three'], ['three'], (string) $project->id);
        $newer = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $this->failedAccounts($newer, ['one', 'two'], ['two'], (string) $project->id);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::NotCapable, $reading->state);
        self::assertEquals([
            new FailingAccount($newer->id, $newer->label, 'two', 'claude is not on PATH'),
            new FailingAccount($older->id, $older->label, 'three', 'claude is not on PATH'),
        ], $reading->failingAccounts);
    }

    public function test_a_working_bridge_beside_a_failing_one_leaves_an_available_reading_with_no_failed_account(): void
    {
        [$project, $request, $owner] = $this->scenario('failing-beside-working');
        $failing = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $this->failedAccounts($failing, ['one'], ['one'], (string) $project->id);
        $this->bridge($owner, $project, seenSecondsAgo: 20);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Available, $reading->state);
        self::assertSame([], $reading->failingAccounts);
    }

    public function test_the_not_capable_reading_names_the_failed_account_that_would_run_the_app_prompt(): void
    {
        [$project, $request, $owner] = $this->scenario('failing-app-prompt', prompt: 'Build {cardId}.');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: [], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);
        $this->failedAppPromptAccount($bridge, (string) $project->id);

        self::assertEquals([new FailingAccount($bridge->id, $bridge->label, 'one', 'claude is not on PATH')], $this->read($project, $request)->failingAccounts);
    }

    public function test_a_bridge_that_is_not_the_target_of_the_request_names_no_failed_account(): void
    {
        [$project, $untargeted, $owner] = $this->scenario('failing-not-target');
        $target = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['fix']);
        $other = $this->bridge($owner, $project, seenSecondsAgo: 20);
        $this->failedAccounts($other, ['one'], ['one'], (string) $project->id);
        $targeted = $this->seedWorkRequest($this->em(), $project, createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'), targetBridgeId: $target->id);

        self::assertEquals([new FailingAccount($other->id, $other->label, 'one', 'claude is not on PATH')], $this->read($project, $untargeted)->failingAccounts);

        $reading = $this->read($project, $targeted);

        self::assertSame(WorkTakerState::NotCapable, $reading->state);
        self::assertSame([], $reading->failingAccounts);

        $toOther = $this->seedWorkRequest($this->em(), $project, createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'), targetBridgeId: $other->id);

        self::assertEquals([new FailingAccount($other->id, $other->label, 'one', 'claude is not on PATH')], $this->read($project, $toOther)->failingAccounts);
    }

    public function test_a_bridge_that_cannot_take_the_work_for_another_cause_names_no_failed_account(): void
    {
        [$project, $request, $owner] = $this->scenario('failing-other-cause', capability: 'interactive');
        $able = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, 'interactive'];
        $named = $this->bridge($owner, $project, seenSecondsAgo: 10, capabilities: $able);
        $quiet = $this->bridge($owner, $project, seenSecondsAgo: $this->window() + 1, capabilities: $able);
        $unmapped = $this->bridge($owner, $project, seenSecondsAgo: 20, workKinds: ['fix'], capabilities: $able);
        $incapable = $this->bridge($owner, $project, seenSecondsAgo: 30);
        $elsewhere = $this->bridge($owner, $project, seenSecondsAgo: 40, capabilities: $able, follows: false);
        foreach ([$named, $quiet, $unmapped, $incapable, $elsewhere] as $bridge) {
            $this->failedAccounts($bridge, ['one'], ['one'], (string) $project->id);
        }

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::NotCapable, $reading->state);
        self::assertEquals([new FailingAccount($named->id, $named->label, 'one', 'claude is not on PATH')], $reading->failingAccounts);
    }

    public function test_a_failed_app_prompt_account_waits_on_the_no_capable_marker(): void
    {
        [$project, $request, $owner] = $this->scenario('failed-app-prompt', prompt: 'Build {cardId}.');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: [], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);
        $this->failedAppPromptAccount($bridge, (string) Uuid::v7());

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);

        $this->failedAppPromptAccount($bridge, (string) $project->id);

        $reading = $this->read($project, $request);
        self::assertSame([WorkTakerState::NotCapable, false], [$reading->state, $reading->appPromptsMissing]);
        self::assertSame($reading, new WorkTakerFacts(['implement' => $reading])->notCapable());
    }

    public function test_a_failed_app_prompt_account_holds_back_no_kind_that_another_entry_runs(): void
    {
        [$project, $request, $owner] = $this->scenario('failed-app-prompt-mapped', prompt: 'Build {cardId}.');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);
        $this->failedAppPromptAccount($bridge, (string) $project->id);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state, 'a command entry runs the kind on no account');
    }

    public function test_capable_for_counts_no_bridge_whose_account_failed_the_project(): void
    {
        [$project, , $owner] = $this->scenario('capable-for-failed');
        $mapped = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['discovery']);
        $mapped->accounts = [['name' => 'one', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['discovery'], 'failedProjects' => [['projectId' => (string) $project->id, 'reason' => 'claude is not on PATH']]]];
        $this->em()->flush();

        self::assertSame(WorkTakerState::NotCapable, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', true)->state);

        $prompts = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: [], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);
        $this->failedAppPromptAccount($prompts, (string) Uuid::v7());

        self::assertSame(WorkTakerState::Available, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', true)->state);

        $this->failedAppPromptAccount($prompts, (string) $project->id);

        self::assertSame(WorkTakerState::NotCapable, $this->service()->capableFor($project, WorkSubject::CARD, 'discovery', true)->state);
    }

    public function test_a_failure_of_another_project_keeps_the_bridge_a_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('failed-other-project');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $this->failedAccounts($bridge, ['one'], ['one'], (string) Uuid::v7());

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_bridge_that_reports_no_kinds_is_no_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('no-kinds');
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: []);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);
    }

    public function test_a_bridge_with_app_prompts_takes_every_kind_whose_request_carries_a_prompt(): void
    {
        [$project, $request, $owner] = $this->scenario('app-prompts', prompt: 'Build {cardId}.');
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: [], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    /** @return iterable<string, array{?string}> */
    public static function noPrompt(): iterable
    {
        yield 'no prompt' => [null];
        yield 'a blank prompt' => ["  \n"];
    }

    #[DataProvider('noPrompt')]
    public function test_a_bridge_with_app_prompts_takes_a_request_with_no_prompt_only_by_its_kind(?string $prompt): void
    {
        [$project, $request, $owner] = $this->scenario('app-prompts-no-prompt', prompt: $prompt);
        $appPrompts = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS];
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['fix'], capabilities: $appPrompts);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);

        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['implement'], capabilities: $appPrompts);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_the_wait_counts_from_the_moment_an_online_bridge_dropped_what_it_takes(): void
    {
        [$project, $request, $owner] = $this->scenario('narrowed', createdAt: '2026-10-16 08:00:00');
        $narrowed = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['fix']);
        $narrowed->narrowedAt = new \DateTimeImmutable('2026-10-16 11:58:00');
        $this->em()->flush();

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::NotCapable, $reading->state);
        self::assertEquals($narrowed->narrowedAt, $reading->noTakerSince);
    }

    public function test_a_bridge_that_left_the_project_still_bounds_the_wait(): void
    {
        [$project, $request, $owner] = $this->scenario('left', createdAt: '2026-10-16 08:00:00');
        $left = $this->bridge($owner, $project, seenSecondsAgo: 10, follows: false);
        $left->narrowedAt = new \DateTimeImmutable('2026-10-16 11:58:00');
        $this->em()->flush();

        self::assertEquals($left->narrowedAt, $this->read($project, $request)->noTakerSince);
    }

    public function test_a_narrowing_before_the_wait_leaves_the_start_of_the_wait(): void
    {
        [$project, $request, $owner] = $this->scenario('narrowed-before', createdAt: '2026-10-16 11:00:00');
        $narrowed = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['fix']);
        $narrowed->narrowedAt = new \DateTimeImmutable('2026-10-16 10:00:00');
        $this->em()->flush();

        self::assertEquals($request->createdAt, $this->read($project, $request)->noTakerSince);
    }

    public function test_a_bridge_without_the_capability_of_the_request_is_no_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('capability', capability: 'interactive');
        $this->bridge($owner, $project, seenSecondsAgo: 10);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);
    }

    public function test_a_request_about_another_subject_needs_the_subject_capability_and_its_kind_on_that_subject(): void
    {
        [$project, $request, $owner] = $this->scenario('subject', capability: 'subject-analysis', subject: new WorkSubject('analysis', Uuid::v7()));
        $analysis = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, 'subject-analysis'];
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:implement']);
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:report', 'implement'], capabilities: $analysis);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);

        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:implement'], capabilities: $analysis);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_bridge_with_app_prompts_takes_a_request_about_another_subject_that_carries_a_prompt(): void
    {
        [$project, $request, $owner] = $this->scenario('subject-prompt', capability: 'subject-analysis', prompt: 'Analyse.', subject: new WorkSubject('analysis', Uuid::v7()));
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:report'], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS]);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    /** The CLI runs the app prompt when the entry of the kind names another subject, as TestAppPromptRunsWhenTheEntryNamesAnotherSubject shows. */
    public function test_a_bridge_with_app_prompts_takes_a_prompted_kind_that_its_entry_maps_to_another_subject(): void
    {
        $appPrompts = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_APP_PROMPTS, 'subject-analysis'];
        [$project, $request, $owner] = $this->scenario('mapped-elsewhere-analysis', capability: 'subject-analysis', prompt: 'Analyse.', subject: new WorkSubject('analysis', Uuid::v7()));
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['implement'], capabilities: $appPrompts);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);

        [$project, $request, $owner] = $this->scenario('mapped-elsewhere-card', prompt: 'Build {cardId}.');
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:implement'], capabilities: $appPrompts);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_card_kind_of_another_subject_takes_no_card_request(): void
    {
        [$project, $request, $owner] = $this->scenario('card-kind-of-subject');
        $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: ['analysis:implement'], capabilities: [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, 'subject-analysis']);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);
    }

    public function test_a_bridge_that_does_not_follow_the_project_is_no_taker(): void
    {
        [$project, $request, $owner] = $this->scenario('not-followed');
        $this->bridge($owner, $project, seenSecondsAgo: 10, follows: false);

        self::assertSame(WorkTakerState::None, $this->read($project, $request)->state);
    }

    public function test_a_claimed_request_whose_bridge_went_quiet_reads_as_disconnected_until_its_lease_ends(): void
    {
        [$project, $request, $owner] = $this->scenario('claimed-quiet', state: WorkRequestState::Claimed);
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: $this->window() + 60);
        $request->bridgeId = $bridge->id;
        $request->leaseUntil = new \DateTimeImmutable('2026-10-16 12:20:00');
        $this->em()->flush();

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Disconnected, $reading->state);
        self::assertTrue($reading->claimed);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:20:00'), $reading->quietAt);
    }

    public function test_a_bridge_reads_quiet_from_its_quiet_time_and_not_one_second_before(): void
    {
        [$project, , $owner] = $this->scenario('quiet-time');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $liveness = self::getContainer()->get(BridgeLiveness::class);
        self::assertInstanceOf(BridgeLiveness::class, $liveness);

        $quietAt = $liveness->quietAt($bridge->lastSeenAt);

        self::assertEquals($bridge->lastSeenAt->modify(\sprintf('+%d seconds', $this->window() + 1)), $quietAt);
        self::assertTrue($bridge->lastSeenAt < $liveness->quietBefore($quietAt), 'quiet at the returned time');
        self::assertFalse($bridge->lastSeenAt < $liveness->quietBefore($quietAt->modify('-1 second')), 'online one second before');
    }

    public function test_a_claimed_request_with_a_quiet_bridge_reads_the_same_after_its_lease_ended(): void
    {
        [$project, $request, $owner] = $this->scenario('claimed-quiet-past-lease', state: WorkRequestState::Claimed);
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: $this->window() + 60);
        $request->bridgeId = $bridge->id;
        $request->leaseUntil = new \DateTimeImmutable('2026-10-16 11:30:00');
        $this->em()->flush();

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Disconnected, $reading->state);
        self::assertTrue($reading->claimed);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:30:00'), $reading->quietAt, 'the reaper write changes the answer, and the time stays the lease end');
    }

    public function test_a_quiet_bridge_changes_the_reading_at_the_returned_time_and_not_before(): void
    {
        [$project, $request, $owner] = $this->scenario('quiet-edge');
        $this->bridge($owner, $project, seenSecondsAgo: 10);
        $clock = $this->clock();

        $reading = $this->read($project, $request);
        $at = $reading->quietAt;
        self::assertNotNull($at);
        self::assertSame(WorkTakerState::Available, $reading->state);

        $clock->modify($at->modify('-1 second')->format('Y-m-d H:i:s'));
        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);

        $clock->modify($at->format('Y-m-d H:i:s'));
        self::assertSame(WorkTakerState::None, $this->read($project, $request)->state);
    }

    public function test_an_account_reset_changes_the_reading_at_the_returned_time_and_not_before(): void
    {
        [$project, $request, $owner] = $this->scenario('reset-edge');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['work' => ['implement']]);
        $this->reading($bridge, 'work', 'week', 100.0, '2026-10-16 12:00:30', true);
        $clock = $this->clock();

        $reading = $this->read($project, $request);
        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:00:30'), $reading->quietAt);

        $clock->modify('2026-10-16 12:00:29');
        self::assertSame(WorkTakerState::Limited, $this->read($project, $request)->state);

        $clock->modify('2026-10-16 12:00:30');
        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_network_wait_changes_the_reading_at_the_returned_time_and_not_before(): void
    {
        [$project, $request, $owner] = $this->scenario('network-edge', reopenedAt: '2026-10-16 11:58:00');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 12:03:00');
        $this->em()->flush();
        $clock = $this->clock();

        $reading = $this->read($project, $request);
        self::assertSame(WorkTakerState::Disconnected, $reading->state);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:03:00'), $reading->quietAt);

        $clock->modify('2026-10-16 12:02:59');
        $bridge->lastSeenAt = new \DateTimeImmutable('2026-10-16 12:02:50');
        $this->em()->flush();
        self::assertSame(WorkTakerState::Disconnected, $this->read($project, $request)->state);

        $clock->modify('2026-10-16 12:03:00');
        $bridge->lastSeenAt = new \DateTimeImmutable('2026-10-16 12:02:55');
        $this->em()->flush();
        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_claimed_request_whose_bridge_still_sends_heartbeats_has_no_reading(): void
    {
        [$project, $request, $owner] = $this->scenario('claimed-alive', state: WorkRequestState::Claimed);
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: $this->window());
        $request->bridgeId = $bridge->id;
        $request->leaseUntil = new \DateTimeImmutable('2026-10-16 12:20:00');
        $this->em()->flush();

        self::assertSame([], $this->service()->forRequests($project, [$request]));
    }

    public function test_an_open_request_that_waits_on_the_network_reads_as_disconnected_until_the_wait_ends(): void
    {
        [$project, $request, $owner] = $this->scenario('network-wait', reopenedAt: '2026-10-16 11:58:00');
        $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 12:03:00');
        $this->em()->flush();

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Disconnected, $reading->state);
        self::assertFalse($reading->claimed);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 12:03:00'), $reading->quietAt);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:58:00'), $reading->noTakerSince);
    }

    public function test_a_network_wait_that_has_ended_reads_like_any_open_request(): void
    {
        [$project, $request, $owner] = $this->scenario('network-ended');
        $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 11:59:00');
        $this->em()->flush();

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_an_ended_network_wait_stays_disconnected_while_its_target_bridge_is_quiet(): void
    {
        [$project, $request, $owner] = $this->scenario('network-ended-target-quiet', reopenedAt: '2026-10-16 11:00:00');
        $target = $this->bridge($owner, $project, seenSecondsAgo: 3600);
        $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 11:05:00');
        $request->targetBridgeId = $target->id;
        $this->em()->flush();

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Disconnected, $reading->state);
        self::assertSame($target->label, $reading->bridgeLabel);
        self::assertNull($reading->quietAt);
        self::assertEquals(new \DateTimeImmutable('2026-10-16 11:00:00'), $reading->noTakerSince);
    }

    public function test_an_ended_network_wait_stays_disconnected_while_no_bridge_is_online(): void
    {
        [$project, $request, $owner] = $this->scenario('network-ended-all-quiet');
        $this->bridge($owner, $project, seenSecondsAgo: 3600);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 11:05:00');
        $this->em()->flush();

        self::assertSame(WorkTakerState::Disconnected, $this->read($project, $request)->state);
    }

    public function test_an_ended_network_wait_whose_target_left_the_project_keeps_its_own_reading(): void
    {
        [$project, $request, $owner] = $this->scenario('network-ended-target-left');
        $target = $this->bridge($owner, $project, seenSecondsAgo: 3600, follows: false);
        $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 11:05:00');
        $request->targetBridgeId = $target->id;
        $this->em()->flush();

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $request)->state);
    }

    public function test_an_ended_network_wait_whose_target_is_back_reads_like_any_open_request(): void
    {
        [$project, $request, $owner] = $this->scenario('network-ended-target-back');
        $target = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 11:05:00');
        $request->targetBridgeId = $target->id;
        $this->em()->flush();

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_network_wait_reads_as_disconnected_whether_or_not_a_bridge_is_online(): void
    {
        [$project, $request] = $this->scenario('network-no-bridge');
        $request->waitCause = 'network';
        $request->waitUntil = new \DateTimeImmutable('2026-10-16 12:03:00');
        $this->em()->flush();

        self::assertSame(WorkTakerState::Disconnected, $this->read($project, $request)->state);
    }

    public function test_a_usage_limit_wait_is_not_a_disconnection(): void
    {
        [$project, $request, $owner] = $this->scenario('usage-wait');
        $this->bridge($owner, $project, seenSecondsAgo: 10);
        $request->waitCause = 'usage-limit';
        $this->em()->flush();

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_claimed_request_has_no_reading(): void
    {
        [$project, $request] = $this->scenario('claimed', state: WorkRequestState::Claimed);

        self::assertSame([], $this->service()->forRequests($project, [$request]));
    }

    public function test_a_request_is_limited_when_every_account_that_runs_its_kind_is_at_its_limit(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-all');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['one' => ['implement'], 'two' => ['implement']]);
        $this->reading($bridge, 'one', 'week', 100.0, '2026-10-20 17:00:00', true);
        $this->reading($bridge, 'two', 'session', null, '2026-10-17 09:00:00', true);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertNotNull($reading->limit);
        self::assertSame('two', $reading->limit->releasing->account);
        self::assertSame('session', $reading->limit->window->reading->window);
        self::assertNull($reading->limit->window->reading->usedPercent);
        self::assertSame(AccountLimitCause::Limit, $reading->limit->cause());
        self::assertEquals(new \DateTimeImmutable('2026-10-17 09:00:00', new \DateTimeZone('UTC')), $reading->limit->resetsAt);
        self::assertEquals(new \DateTimeImmutable(self::NOW)->modify(\sprintf('-10 seconds +%d seconds +1 second', $this->window())), $reading->quietAt, 'the bridge turns quiet before the reset');
        self::assertCount(2, $reading->limit->accounts);
    }

    public function test_an_account_at_its_stop_value_holds_the_request_with_the_cause_stop_until_its_latest_blocking_reset(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-stop');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['work' => ['implement']]);
        $this->reading($bridge, 'work', 'session', 96.0, '2026-10-16 15:00:00', false);
        $this->reading($bridge, 'work', 'week', 97.0, '2026-10-20 15:00:00', false);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertSame(AccountLimitCause::Stop, $reading->limit?->cause());
        self::assertSame('week', $reading->limit->window->reading->window);
        self::assertEquals(new \DateTimeImmutable('2026-10-20 15:00:00', new \DateTimeZone('UTC')), $reading->limit->resetsAt);
    }

    public function test_a_request_reads_available_while_an_account_that_runs_its_kind_has_room(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-room');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['one' => ['implement'], 'two' => ['implement'], 'other' => ['review']]);
        $this->reading($bridge, 'one', 'week', 100.0, '2026-10-20 17:00:00', true);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_the_session_of_an_inbox_item_is_limited_when_the_account_that_lists_the_card_session_is_at_its_limit(): void
    {
        $inboxSession = Bridge::workKindOf(InboxItem::SUBJECT_TYPE, WorkRequest::SESSION_KIND);
        [$project, $request, $owner] = $this->scenario('limited-inbox-session', capability: Bridge::CAPABILITY_SESSION, subject: new WorkSubject(InboxItem::SUBJECT_TYPE, Uuid::v7()));
        $request->kind = WorkRequest::SESSION_KIND;
        $bridge = $this->bridge($owner, $project, 10, [WorkRequest::SESSION_KIND, $inboxSession], [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, Bridge::CAPABILITY_SESSION]);
        $this->accounts($bridge, ['claude' => [WorkRequest::SESSION_KIND]]);
        $this->reading($bridge, 'claude', 'week', 100.0, '2026-10-20 17:00:00', true);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertSame(['claude'], array_map(static fn ($account) => $account->account, $reading->limit->accounts ?? []));
    }

    public function test_a_bridge_that_reports_no_kinds_per_account_is_not_limited(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-old-bridge');
        $bridge = $this->bridge($owner, $project, 10);
        $bridge->accounts = [['name' => 'work', 'harness' => 'claude', 'state' => 'ready', 'reason' => null]];
        $this->em()->flush();
        $this->reading($bridge, 'work', 'week', 100.0, '2026-10-20 17:00:00', true);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_the_account_the_bridge_matched_decides_even_when_another_account_has_room(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-match');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['one' => ['implement'], 'two' => ['implement']]);
        $this->reading($bridge, 'one', 'week', 100.0, '2026-10-20 17:00:00', true);
        $this->match($bridge, $request, 'one');

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertNotNull($reading->limit);
        self::assertSame(['one'], array_map(static fn ($account) => $account->account, $reading->limit->accounts));
    }

    public function test_a_request_matched_to_an_account_with_room_reads_available(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-match-room');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['one' => ['implement'], 'two' => ['implement']]);
        $this->reading($bridge, 'one', 'week', 100.0, '2026-10-20 17:00:00', true);
        $this->reading($bridge, 'two', 'week', 10.0, '2026-10-20 17:00:00', false);
        $this->match($bridge, $request, 'two');

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_a_limit_that_already_reset_blocks_nothing(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-reset');
        $bridge = $this->bridge($owner, $project, 10);
        $this->accounts($bridge, ['work' => ['implement']]);
        $this->reading($bridge, 'work', 'week', 100.0, '2026-10-16 11:59:59', true);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);
    }

    public function test_another_bridge_with_room_makes_the_request_available_and_the_first_release_speaks_for_the_wait(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-two-bridges');
        $limited = $this->bridge($owner, $project, 10);
        $this->accounts($limited, ['work' => ['implement']]);
        $this->reading($limited, 'work', 'week', 100.0, '2026-10-20 17:00:00', true);
        $free = $this->bridge($owner, $project, 20);
        $this->accounts($free, ['work' => ['implement']]);

        self::assertSame(WorkTakerState::Available, $this->read($project, $request)->state);

        $this->reading($free, 'work', 'week', 100.0, '2026-10-18 17:00:00', true);
        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertNotNull($reading->limit);
        self::assertEquals(new \DateTimeImmutable('2026-10-18 17:00:00', new \DateTimeZone('UTC')), $reading->limit->resetsAt);
        self::assertCount(2, $reading->limit->accounts);
    }

    public function test_a_request_bound_to_a_bridge_counts_that_bridge_alone(): void
    {
        [$project, , $owner] = $this->scenario('limited-target');
        $limited = $this->bridge($owner, $project, 10);
        $this->accounts($limited, ['work' => ['implement']]);
        $this->reading($limited, 'work', 'week', 100.0, '2026-10-20 17:00:00', true);
        $free = $this->bridge($owner, $project, 20);
        $this->accounts($free, ['work' => ['implement']]);
        $targeted = $this->seedWorkRequest($this->em(), $project, createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'), targetBridgeId: $limited->id);

        self::assertSame(WorkTakerState::Limited, $this->read($project, $targeted)->state);
    }

    public function test_a_request_bound_to_a_bridge_that_dropped_its_kind_is_not_available_on_another_bridge(): void
    {
        [$project, , $owner] = $this->scenario('target-dropped-kind');
        $target = $this->bridge($owner, $project, 10, workKinds: ['fix']);
        $this->bridge($owner, $project, 20);
        $targeted = $this->seedWorkRequest($this->em(), $project, createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'), targetBridgeId: $target->id);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $targeted)->state);
    }

    public function test_a_request_bound_to_a_bridge_that_left_the_project_is_not_available_on_another_bridge(): void
    {
        [$project, , $owner] = $this->scenario('target-left');
        $target = $this->bridge($owner, $project, 10, follows: false);
        $this->bridge($owner, $project, 20);
        $targeted = $this->seedWorkRequest($this->em(), $project, createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'), targetBridgeId: $target->id);

        self::assertNotSame(WorkTakerState::Available, $this->read($project, $targeted)->state);
    }

    public function test_a_paused_bridge_does_not_count_as_limited_and_a_free_bridge_beats_a_limited_one(): void
    {
        [$project, $request, $owner] = $this->scenario('limited-paused');
        $limited = $this->bridge($owner, $project, 10);
        $this->accounts($limited, ['work' => ['implement']]);
        $this->reading($limited, 'work', 'week', 100.0, '2026-10-20 17:00:00', true);
        $paused = $this->bridge($owner, $project, 20);
        $paused->pauseRequested = true;
        $this->em()->flush();

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Limited, $reading->state);
        self::assertNotNull($reading->limit);
        self::assertCount(1, $reading->limit->accounts);
    }

    public function test_a_bridge_the_server_refused_is_not_a_taker_of_that_request_and_is_listed_with_its_cause(): void
    {
        [$project, $request, $owner] = $this->scenario('refused');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $bridge->cliVersion = '1.32.0';
        $this->em()->flush();
        $this->refuse($bridge, $request, null);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::NotCapable, $reading->state);
        self::assertEquals([new RefusedTaker($bridge->label, null, true)], $reading->refusedTakers);
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function refusalCauses(): iterable
    {
        yield 'no account on an old CLI' => ['1.32.9', null, true];
        yield 'no account on the first naming CLI' => ['1.33.0', null, false];
        yield 'no account on a newer CLI' => ['2.0.0', null, false];
        yield 'no account on a build that is no semver' => ['b4e39aa7', null, false];
        yield 'a named account on an old CLI' => ['1.32.0', 'work', false];
    }

    #[DataProvider('refusalCauses')]
    public function test_the_version_gap_needs_no_account_in_the_claim_and_a_cli_older_than_the_first_naming_release(string $version, ?string $account, bool $gap): void
    {
        [$project, $request, $owner] = $this->scenario('refused-gap-'.md5($version.$account));
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $bridge->cliVersion = $version;
        $this->em()->flush();
        $this->refuse($bridge, $request, $account);

        $reading = $this->read($project, $request);

        self::assertEquals([new RefusedTaker($bridge->label, $account, $gap)], $reading->refusedTakers);
    }

    public function test_a_refusal_holds_back_the_request_it_names_and_no_other(): void
    {
        [$project, $refused, $owner] = $this->scenario('refused-only-one');
        $other = $this->seedWorkRequest($this->em(), $project, kind: 'implement', createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'));
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $this->refuse($bridge, $refused, null);

        self::assertSame(WorkTakerState::NotCapable, $this->read($project, $refused)->state);
        self::assertSame(WorkTakerState::Available, $this->read($project, $other)->state);
    }

    public function test_a_whole_account_login_failure_is_named_with_its_bridge_though_the_kind_is_off(): void
    {
        [$project, $request, $owner] = $this->scenario('login-account-off');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: []);
        $this->loginFailing($bridge, ['implement']);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::NotCapable, $reading->state);
        self::assertEquals([new FailingAccount($bridge->id, $bridge->label, 'one', 'login expired', Bridge::ACCOUNT_CAUSE_LOGIN)], $reading->failingAccounts);
        self::assertNull($this->service()->noTakerReason($request));
    }

    public function test_a_failing_account_of_another_cause_with_its_kind_off_is_not_named(): void
    {
        [$project, $request, $owner] = $this->scenario('other-cause-account-off');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: []);
        $this->loginFailing($bridge, ['implement'], cause: null);

        self::assertSame([], $this->read($project, $request)->failingAccounts);
        self::assertSame(WorkRequest::REASON_NO_CAPABLE_TAKER, $this->service()->noTakerReason($request));
    }

    public function test_a_login_failing_app_prompts_account_holds_a_prompted_subject_request_though_app_prompts_is_off(): void
    {
        [$project, $request, $owner] = $this->scenario('login-app-prompt', capability: 'subject-analysis', prompt: 'Analyse.', subject: new WorkSubject('analysis', Uuid::v7()), kind: 'analysis');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: []);
        $this->loginFailing($bridge, [], appPrompts: true);

        $reading = $this->read($project, $request);

        self::assertEquals([new FailingAccount($bridge->id, $bridge->label, 'one', 'login expired', Bridge::ACCOUNT_CAUSE_LOGIN)], $reading->failingAccounts);
        self::assertNull($this->service()->noTakerReason($request));
    }

    public function test_a_login_failing_app_prompts_account_holds_no_request_without_a_prompt(): void
    {
        [$project, $request, $owner] = $this->scenario('login-no-prompt', capability: 'subject-analysis', subject: new WorkSubject('analysis', Uuid::v7()), kind: 'analysis');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: []);
        $this->loginFailing($bridge, [], appPrompts: true);

        self::assertSame([], $this->read($project, $request)->failingAccounts);
        self::assertSame(WorkRequest::REASON_NO_CAPABLE_TAKER, $this->service()->noTakerReason($request));
    }

    public function test_a_login_failing_account_holds_a_subject_request_of_its_work_entry_though_the_capability_is_off(): void
    {
        [$project, $request, $owner] = $this->scenario('login-subject-entry', capability: 'subject-analysis', subject: new WorkSubject('analysis', Uuid::v7()), kind: 'analysis');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: []);
        $this->loginFailing($bridge, ['analysis:analysis']);

        self::assertEquals([new FailingAccount($bridge->id, $bridge->label, 'one', 'login expired', Bridge::ACCOUNT_CAUSE_LOGIN)], $this->read($project, $request)->failingAccounts);
        self::assertNull($this->service()->noTakerReason($request));
    }

    public function test_a_bridge_that_takes_no_work_requests_or_is_quiet_or_is_not_the_target_names_no_login_failure(): void
    {
        [$project, $request, $owner] = $this->scenario('login-not-taking');
        $stopped = $this->bridge($owner, $project, seenSecondsAgo: 10, workKinds: [], capabilities: []);
        $quiet = $this->bridge($owner, $project, seenSecondsAgo: $this->window() + 1, workKinds: []);
        $this->loginFailing($stopped, ['implement']);
        $this->loginFailing($quiet, ['implement']);

        self::assertSame([], $this->read($project, $request)->failingAccounts);
        self::assertSame(WorkRequest::REASON_NO_CAPABLE_TAKER, $this->service()->noTakerReason($request));

        $online = $this->bridge($owner, $project, seenSecondsAgo: 20, workKinds: []);
        $this->loginFailing($online, ['implement']);
        $targeted = $this->seedWorkRequest($this->em(), $project, kind: 'implement', createdAt: new \DateTimeImmutable('2026-10-16 11:00:00'), targetBridgeId: $stopped->id);

        self::assertEquals([new FailingAccount($online->id, $online->label, 'one', 'login expired', Bridge::ACCOUNT_CAUSE_LOGIN)], $this->read($project, $request)->failingAccounts);
        self::assertSame([], $this->read($project, $targeted)->failingAccounts);
    }

    public function test_an_account_with_a_login_failure_and_a_project_failure_is_named_once_with_the_login_cause(): void
    {
        [$project, $request, $owner] = $this->scenario('login-and-project');
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $failed = [['projectId' => (string) $project->id, 'reason' => 'claude is not on PATH']];
        $bridge->accounts = [
            ['name' => 'one', 'harness' => 'claude', 'state' => 'failing', 'reason' => null, 'kinds' => ['implement'], 'cause' => 'login', 'failedProjects' => $failed],
            ['name' => 'two', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => ['implement'], 'failedProjects' => $failed],
        ];
        $this->em()->flush();

        self::assertEquals([
            new FailingAccount($bridge->id, $bridge->label, 'two', 'claude is not on PATH'),
            new FailingAccount($bridge->id, $bridge->label, 'one', 'login expired', Bridge::ACCOUNT_CAUSE_LOGIN),
        ], $this->read($project, $request)->failingAccounts);
    }

    public function test_another_able_bridge_still_takes_a_request_that_one_bridge_was_refused(): void
    {
        [$project, $request, $owner] = $this->scenario('refused-other-takes');
        $refused = $this->bridge($owner, $project, seenSecondsAgo: 10);
        $this->bridge($owner, $project, seenSecondsAgo: 20);
        $this->refuse($refused, $request, null);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Available, $reading->state);
        self::assertSame([], $reading->refusedTakers);
    }

    public function test_a_quiet_refused_bridge_is_not_listed(): void
    {
        [$project, $request, $owner] = $this->scenario('refused-quiet');
        $quiet = $this->bridge($owner, $project, seenSecondsAgo: $this->window() + 60);
        $this->refuse($quiet, $request, null);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::None, $reading->state);
        self::assertSame([], $reading->refusedTakers);
    }

    /** @return iterable<string, array{string, string, ?string, bool}> */
    public static function requestsTheBridgeAnswers(): iterable
    {
        yield 'a confirmation on an app prompts bridge' => ['confirm-entries', Bridge::CAPABILITY_CONFIRM_ENTRIES, 'abc123', true];
        yield 'a removal with no prompt' => ['confirm-entries', Bridge::CAPABILITY_CONFIRM_ENTRIES, null, true];
        yield 'a confirmation with no app prompts' => ['confirm-entries', Bridge::CAPABILITY_CONFIRM_ENTRIES, 'abc123', false];
        yield 'an added entry' => ['add-entry', Bridge::CAPABILITY_ADD_ENTRY, 'teardown: {}', false];
        yield 'a command run' => ['teardown', Bridge::CAPABILITY_RUN_COMMAND, null, true];
    }

    #[DataProvider('requestsTheBridgeAnswers')]
    public function test_a_request_that_starts_no_agent_needs_only_the_capability(string $kind, string $capability, ?string $prompt, bool $appPrompts): void
    {
        [$project, $request, $owner] = $this->scenario('answered-by-bridge', capability: $capability, prompt: $prompt, subject: new WorkSubject(InboxItem::SUBJECT_TYPE, Uuid::v7()), kind: $kind);
        $capabilities = [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS, $capability, ...($appPrompts ? [Bridge::CAPABILITY_APP_PROMPTS] : [])];
        $bridge = $this->bridge($owner, $project, seenSecondsAgo: 10, capabilities: $capabilities);
        // The app prompts account fails the project and is at its limit, and no agent runs on it.
        $this->failedAppPromptAccount($bridge, (string) $project->id);

        $reading = $this->read($project, $request);

        self::assertSame(WorkTakerState::Available, $reading->state);
        self::assertSame([], $reading->failingAccounts);
        self::assertNull($this->service()->noTakerReason($request));
    }

    /** @param list<string> $kinds */
    private function loginFailing(Bridge $bridge, array $kinds, bool $appPrompts = false, ?string $cause = Bridge::ACCOUNT_CAUSE_LOGIN): void
    {
        $row = ['name' => 'one', 'harness' => 'claude', 'state' => 'failing', 'reason' => 'login expired', 'kinds' => $kinds, 'appPrompts' => $appPrompts];
        if (Bridge::ACCOUNT_CAUSE_LOGIN === $cause) {
            $row['cause'] = $cause;
        }
        $bridge->accounts = [$row];
        $this->em()->flush();
    }

    private function refuse(Bridge $bridge, WorkRequest $request, ?string $account): void
    {
        $this->em()->persist(new BridgeClaimRefusal(Uuid::v7(), $bridge, $request, $account));
        $this->em()->flush();
    }

    /** @return array{Project, WorkRequest, User} */
    private function scenario(string $name, string $createdAt = '2026-10-16 11:00:00', ?string $reopenedAt = null, ?string $capability = null, WorkRequestState $state = WorkRequestState::Open, ?string $prompt = null, ?WorkSubject $subject = null, string $kind = 'implement'): array
    {
        self::bootKernel();
        self::getContainer()->set('clock', new MockClock(self::NOW));
        $em = $this->em();
        $owner = $this->user($em, 'work-takers-'.$name.'@example.com');
        $project = $this->project($em, $owner, 'Takers '.$name);
        $request = $this->seedWorkRequest($em, $project, kind: $kind, capability: $capability, state: $state, createdAt: new \DateTimeImmutable($createdAt), subject: $subject, reopenedAt: null === $reopenedAt ? null : new \DateTimeImmutable($reopenedAt), prompt: $prompt);

        return [$project, $request, $owner];
    }

    /**
     * @param list<string>      $workKinds
     * @param list<string>|null $capabilities
     */
    private function bridge(User $owner, Project $project, int $seenSecondsAgo, array $workKinds = ['implement'], ?array $capabilities = null, bool $follows = true): Bridge
    {
        $bridge = $this->seedBridge($this->em(), $owner, projects: $follows ? [(string) $project->id] : [], lastSeenAt: new \DateTimeImmutable(self::NOW)->modify(\sprintf('-%d seconds', $seenSecondsAgo)));
        $bridge->capabilities = $capabilities ?? [Bridge::CAPABILITY_WORK_REQUESTS, Bridge::CAPABILITY_WAITS];
        $bridge->workKinds = $workKinds;
        $this->em()->flush();

        return $bridge;
    }

    /** @param array<string, list<string>> $kinds the work kinds each account runs, by account name */
    private function accounts(Bridge $bridge, array $kinds): void
    {
        $bridge->accounts = array_map(static fn (string $name, array $runs): array => ['name' => $name, 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => $runs], array_keys($kinds), array_values($kinds));
        $this->em()->flush();
    }

    /**
     * @param list<string> $names  the accounts that run the implement kind
     * @param list<string> $failed the accounts that failed their check for the project
     */
    private function failedAccounts(Bridge $bridge, array $names, array $failed, string $projectId): void
    {
        $bridge->accounts = array_map(
            static fn (string $name): array => [
                'name' => $name,
                'harness' => 'claude',
                'state' => 'ready',
                'reason' => null,
                'kinds' => ['implement'],
                'failedProjects' => \in_array($name, $failed, true) ? [['projectId' => $projectId, 'reason' => 'claude is not on PATH']] : [],
            ],
            $names,
        );
        $this->em()->flush();
    }

    private function failedAppPromptAccount(Bridge $bridge, string $projectId): void
    {
        $bridge->accounts = [['name' => 'one', 'harness' => 'claude', 'state' => 'ready', 'reason' => null, 'kinds' => [], 'appPrompts' => true, 'failedProjects' => [['projectId' => $projectId, 'reason' => 'claude is not on PATH']]]];
        $this->em()->flush();
    }

    private function reading(Bridge $bridge, string $account, string $window, ?float $usedPercent, string $resetsAt, bool $limited): void
    {
        $this->seedAccountReading($this->em(), $bridge, '2026-10-16 11:00:00', $account, $window, $usedPercent, $resetsAt, $limited);
    }

    private function match(Bridge $bridge, WorkRequest $request, string $account): void
    {
        $this->em()->persist(new BridgeWorkMatch(Uuid::v7(), $bridge, $request, $account));
        $this->em()->flush();
    }

    private function read(Project $project, WorkRequest $request): WorkTakerReading
    {
        $readings = $this->service()->forRequests($project, [$request]);

        return $readings[($request->id ?? throw new \LogicException('Stored.'))->toRfc4122()] ?? throw new \LogicException('No reading.');
    }

    private function clock(): MockClock
    {
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    private function window(): int
    {
        $liveness = self::getContainer()->get(BridgeLiveness::class);
        self::assertInstanceOf(BridgeLiveness::class, $liveness);
        $now = new \DateTimeImmutable(self::NOW);

        return $now->getTimestamp() - $liveness->quietBefore($now)->getTimestamp();
    }

    private function service(): WorkTakers
    {
        $service = self::getContainer()->get(WorkTakers::class);
        self::assertInstanceOf(WorkTakers::class, $service);

        return $service;
    }
}
