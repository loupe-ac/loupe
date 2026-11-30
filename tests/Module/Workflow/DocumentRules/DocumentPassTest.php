<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Board\Entity\BoardAutomationSettings;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Workflow\Contract\DocumentRevisionFailed;
use App\Module\Workflow\Contract\DocumentRevisionFinished;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\VerdictReplacement;
use App\Module\Workflow\Engine\DocumentRetry;
use App\Module\Workflow\Messenger\EvaluateDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DocumentPassTest extends KernelTestCase
{
    use DocumentRuleScenario;

    #[\Override]
    protected function setUp(): void
    {
        $this->startScenario();
    }

    #[\Override]
    protected function tearDown(): void
    {
        TestDocumentRules::remove($this->rulesDirectory);
        parent::tearDown();
    }

    public function test_a_true_rule_opens_one_request_for_the_verdict(): void
    {
        $review = $this->world->requestChanges();

        $this->pass();
        $this->pass();

        self::assertCount(1, $this->requests());
        $request = $this->rowRequest();
        self::assertSame('document', $request->subjectType);
        self::assertSame('subject-document', $request->capability);
        self::assertSame(TestDocumentRules::KIND, $request->kind);
        self::assertSame(TestDocumentRules::RULE_ID, $request->ruleId);
        self::assertSame(TestDocumentRules::PROMPT_TEXT, $request->prompt);
        self::assertNull($request->cardNumber);
        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertSame($review, $this->existingRow()->servedReviewId?->toRfc4122());
        self::assertSame([], $this->ended);
    }

    public function test_a_false_rule_stores_nothing(): void
    {
        $this->pass();

        self::assertNull($this->row());
        self::assertSame([], $this->requests());
    }

    public function test_a_rule_with_no_baseline_acts_on_nothing(): void
    {
        $this->em()->getConnection()->executeStatement('DELETE FROM document_rule_baselines');
        $this->world->requestChanges();

        $this->pass();

        self::assertNull($this->row());
        self::assertSame([], $this->requests());
        self::assertContains('workflow.document_rule_without_baseline', array_column($this->logger->records, 'message'));
    }

    public function test_a_verdict_older_than_the_baseline_starts_nothing(): void
    {
        $this->world->requestChanges('2026-10-02 10:59:59');

        $this->pass();

        self::assertNull($this->row());
        self::assertSame([], $this->requests());
    }

    public function test_a_rule_that_cannot_read_its_facts_waits(): void
    {
        $this->world->requestChanges();
        $this->pass();

        $this->facts->failure = new \RuntimeException('down');
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertSame(WorkRequestState::Open, $this->rowRequest()->state);
    }

    public function test_a_newer_verdict_cancels_the_live_request_and_opens_another(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $first = $this->rowRequest();

        $second = $this->world->requestChanges();
        $this->pass('+1 minute');

        self::assertSame(WorkRequestState::Cancelled, $first->state);
        self::assertSame(WorkRequestState::Open, $this->rowRequest()->state);
        self::assertSame($second, $this->existingRow()->servedReviewId?->toRfc4122());
        self::assertCount(2, $this->requests());
    }

    public function test_a_covered_verdict_cancels_the_run_and_an_uncovered_one_opens_another(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $first = $this->rowRequest();

        $this->world->covered = true;
        $this->pass();

        self::assertSame(WorkRequestState::Cancelled, $first->state);
        self::assertSame(DocumentRuleOutcome::Covered, $this->existingRow()->outcome);
        self::assertNull($this->existingRow()->workRequestId);

        $this->world->covered = false;
        $this->pass('+1 minute');

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertCount(2, $this->requests());
        self::assertSame([], $this->ended);
    }

    /** @return iterable<string, array{VerdictReplacement}> */
    public static function replacements(): iterable
    {
        yield 'withdrawn' => [VerdictReplacement::Withdrawn];
        yield 'approved' => [VerdictReplacement::Approved];
        yield 'a new version of the owner' => [VerdictReplacement::NewVersion];
    }

    #[DataProvider('replacements')]
    public function test_a_replaced_verdict_stops_the_run(VerdictReplacement $replacement): void
    {
        $review = $this->world->requestChanges();
        $this->pass();
        $request = $this->rowRequest();
        $this->claim($request);

        if (VerdictReplacement::NewVersion === $replacement) {
            $this->world->publishVersion($review);
        } else {
            $this->world->end($review, $replacement);
        }
        $this->pass();

        self::assertSame(WorkRequestState::Cancelled, $request->state, 'A cancelled claim stops its worker.');
        self::assertSame(DocumentRuleOutcome::Stopped, $this->existingRow()->outcome);
        self::assertSame($replacement, $this->existingRow()->stopCause);
        self::assertNull($this->existingRow()->workRequestId);

        $this->world->requestChanges();
        $this->pass('+1 minute');

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertNull($this->existingRow()->stopCause);
    }

    public function test_a_document_with_no_bridge_ends_the_run_and_serves_again_later(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $first = $this->rowRequest();

        $this->world->bridgeRegistered = false;
        $this->pass();

        self::assertSame(WorkRequestState::Cancelled, $first->state);
        self::assertSame(DocumentRuleOutcome::Ended, $this->existingRow()->outcome);

        $this->world->bridgeRegistered = true;
        $this->pass('+1 minute');

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertCount(2, $this->requests());
    }

    public function test_the_own_version_of_the_run_stops_nothing_and_the_row_is_done_whatever_the_end(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $row = $this->existingRow();
        $row->answeredVersion = $this->world->publishVersion($row->servedReviewId?->toRfc4122());
        $this->em()->flush();

        $this->pass();
        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertSame(WorkRequestState::Open, $this->rowRequest()->state);

        $this->settle($this->rowRequest(), WorkRequestState::Refused, 'failed');
        $this->pass('+1 minute');
        $this->pass('+10 minutes');

        self::assertSame(DocumentRuleOutcome::Done, $this->existingRow()->outcome);
        self::assertEquals([new DocumentRevisionFinished($this->projectId(), $this->documentId, TestDocumentRules::RULE_ID, 2)], $this->ended);
        self::assertCount(1, $this->requests(), 'A run that wrote its version is never retried.');
    }

    public function test_a_done_request_with_no_version_fails(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $this->settle($this->rowRequest(), WorkRequestState::Done);

        $this->pass();
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Failed, $this->existingRow()->outcome);
        self::assertSame('no-version', $this->existingRow()->reason);
        self::assertEquals([new DocumentRevisionFailed($this->projectId(), $this->documentId, TestDocumentRules::RULE_ID, 'no-version')], $this->ended);
    }

    public function test_a_refusal_retries_after_each_backoff_and_then_fails(): void
    {
        $this->world->requestChanges();
        $this->pass();

        foreach ([1 => 2, 2 => 3] as $attempt => $minutes) {
            $this->settle($this->rowRequest(), WorkRequestState::Refused, 'failed');
            $settledAt = $this->clock->now();
            // The settle queues two evaluations, so the pass must count one refusal once.
            $this->pass();
            $this->pass();
            self::assertSame($attempt, $this->existingRow()->attempts);
            self::assertEquals($settledAt->modify(\sprintf('+%d minutes', $minutes)), $this->existingRow()->dueAt);
            self::assertSame([$this->documentId->toRfc4122()], $this->states()->findDueDocumentIds($settledAt->modify(\sprintf('+%d minutes', $minutes)), 10));

            $this->pass(\sprintf('+%d seconds', $minutes * 60 - 1));
            self::assertCount($attempt, $this->requests(), 'The retry is not due.');

            $this->pass('+1 second');
            self::assertCount($attempt + 1, $this->requests());
            self::assertNull($this->existingRow()->dueAt);
            self::assertSame($attempt, $this->existingRow()->attempts, 'A retry keeps the attempts.');
            self::assertSame(WorkRequestState::Open, $this->rowRequest()->state);
        }

        $this->settle($this->rowRequest(), WorkRequestState::Refused, 'timeout');
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Failed, $this->existingRow()->outcome);
        self::assertSame('timeout', $this->existingRow()->reason);
        self::assertEquals([new DocumentRevisionFailed($this->projectId(), $this->documentId, TestDocumentRules::RULE_ID, 'timeout')], $this->ended);
    }

    /** @return iterable<string, array{WorkRequestState, ?string, string}> */
    public static function endsWithNoRetry(): iterable
    {
        yield 'another refusal code' => [WorkRequestState::Refused, 'needs-person', 'needs-person'];
        yield 'an expiry' => [WorkRequestState::Expired, 'no-taker', 'no-taker'];
        yield 'an expiry with no reason' => [WorkRequestState::Expired, null, 'expired'];
        yield 'a cancel by another writer' => [WorkRequestState::Cancelled, null, 'cancelled'];
    }

    #[DataProvider('endsWithNoRetry')]
    public function test_other_ends_fail_at_once(WorkRequestState $state, ?string $reason, string $expected): void
    {
        $this->world->requestChanges();
        $this->pass();
        $this->settle($this->rowRequest(), $state, $reason);

        $this->pass();

        self::assertSame(DocumentRuleOutcome::Failed, $this->existingRow()->outcome);
        self::assertSame($expected, $this->existingRow()->reason);
        self::assertCount(1, $this->requests());
    }

    /** @return iterable<string, array{VerdictReplacement}> */
    public static function personEnds(): iterable
    {
        yield 'withdrawn' => [VerdictReplacement::Withdrawn];
        yield 'approved' => [VerdictReplacement::Approved];
    }

    #[DataProvider('personEnds')]
    public function test_a_failed_row_ends_with_its_verdict(VerdictReplacement $replacement): void
    {
        $review = $this->world->requestChanges();
        $this->pass();
        $this->settle($this->rowRequest(), WorkRequestState::Done);
        $this->pass();

        $this->world->end($review, $replacement);
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Ended, $this->existingRow()->outcome);
        self::assertNull($this->existingRow()->reason);
    }

    public function test_a_failed_row_stays_after_a_new_version_of_the_owner(): void
    {
        $review = $this->world->requestChanges();
        $this->pass();
        $this->settle($this->rowRequest(), WorkRequestState::Done);
        $this->pass();

        $this->world->publishVersion($review);
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Failed, $this->existingRow()->outcome);
    }

    public function test_automation_off_holds_the_verdict_and_the_switch_on_serves_it(): void
    {
        $settings = new BoardAutomationSettings($this->project, enabled: false);
        $this->em()->persist($settings);
        $this->em()->flush();
        $review = $this->world->requestChanges();

        $this->pass();
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Held, $this->existingRow()->outcome);
        self::assertSame($review, $this->existingRow()->servedReviewId?->toRfc4122());
        self::assertSame([], $this->requests());
        self::assertSame([$this->documentId->toRfc4122()], $this->states()->findHeldDocumentIds($this->projectId()));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM workflow_pending_baselines'));

        $settings->enabled = true;
        $this->em()->flush();
        $this->trigger()->forHeldOfProject($this->projectId());
        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122())], $this->bus->dispatched(EvaluateDocument::class));
        $this->pass();

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertCount(1, $this->requests());
    }

    public function test_automation_off_still_cancels_the_run_of_an_older_verdict(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $first = $this->rowRequest();
        $this->em()->persist(new BoardAutomationSettings($this->project, enabled: false));
        $this->em()->flush();

        $this->world->requestChanges();
        $this->pass();

        self::assertSame(WorkRequestState::Cancelled, $first->state);
        self::assertSame(DocumentRuleOutcome::Held, $this->existingRow()->outcome);
    }

    public function test_a_work_hold_still_opens_the_request_and_marks_it(): void
    {
        $this->workHolds->held = true;
        $this->world->requestChanges();

        $this->pass();

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertNotNull($this->rowRequest()->workHoldSince);
    }

    public function test_a_settle_of_a_request_that_the_row_no_longer_names_changes_nothing(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $first = $this->rowRequest();
        $this->world->requestChanges();
        $this->pass('+1 minute');
        $row = $this->existingRow();
        $updatedAt = $row->updatedAt;

        $first->reason = 'failed';
        $this->em()->flush();
        $this->pass('+1 minute');

        self::assertEquals($updatedAt, $this->existingRow()->updatedAt);
        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
    }

    public function test_a_removed_document_takes_its_rows_and_its_request(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $request = $this->rowRequest();
        $connection = $this->em()->getConnection();
        $connection->executeStatement('DELETE FROM document_versions WHERE document_id = ?', [$this->documentId->toRfc4122()]);
        $connection->executeStatement('DELETE FROM documents WHERE id = ?', [$this->documentId->toRfc4122()]);
        $this->em()->clear();

        $this->pass();

        self::assertNull($this->row());
        self::assertSame(WorkRequestState::Cancelled, $this->requests()[0]->state);
        self::assertSame($request->id?->toRfc4122(), $this->requests()[0]->id?->toRfc4122());
    }

    public function test_a_retry_holds_the_failed_row_and_the_rule_decides_again(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $this->settle($this->rowRequest(), WorkRequestState::Done);
        $this->pass();

        self::assertTrue($this->retry()->retry($this->documentId, TestDocumentRules::RULE_ID));
        self::assertSame(DocumentRuleOutcome::Held, $this->existingRow()->outcome);
        self::assertCount(1, $this->requests(), 'The retry itself starts nothing.');

        $this->pass('+1 minute');

        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
        self::assertSame(0, $this->existingRow()->attempts);
        self::assertCount(2, $this->requests());
    }

    public function test_a_retry_refuses_a_replaced_verdict_and_a_row_that_did_not_fail(): void
    {
        $this->world->requestChanges();
        $this->pass();
        self::assertFalse($this->retry()->retry($this->documentId, TestDocumentRules::RULE_ID));

        $this->settle($this->rowRequest(), WorkRequestState::Done);
        $this->pass();
        $this->world->requestChanges();

        self::assertFalse($this->retry()->retry($this->documentId, TestDocumentRules::RULE_ID));
        self::assertSame(DocumentRuleOutcome::Failed, $this->existingRow()->outcome);
        self::assertSame([], $this->bus->messages);
    }

    private function retry(): DocumentRetry
    {
        return new DocumentRetry($this->em(), $this->directory(), $this->states(), $this->factsReader(), $this->trigger(), $this->clock, $this->logger);
    }

    private function claim(WorkRequest $request): void
    {
        $request->state = WorkRequestState::Claimed;
        $this->em()->flush();
    }

    private function projectId(): Uuid
    {
        return $this->project->id ?? throw new \LogicException('Flushed.');
    }
}
