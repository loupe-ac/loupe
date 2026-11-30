<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Board\Entity\BoardAutomationSettings;
use App\Module\Board\Event\BoardAutomationSettingsSaved;
use App\Module\Board\EventListener\EvaluateHeldDocumentsOnBoardAutomationTurnedOn;
use App\Module\Bridge\Event\WorkRequestChanged;
use App\Module\Bridge\EventListener\EvaluateDocumentOnWorkRequestChanged;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Bridge\WorkSubject\DocumentWorkSubjectHandler;
use App\Module\Bridge\WorkSubject\WorkSubjectHandlers;
use App\Module\Workflow\Command\EvaluateDueWorkflowDocumentsCommand;
use App\Module\Workflow\Command\EvaluateDueWorkflowDocumentsHandler;
use App\Module\Workflow\Contract\ChangesRequestedSince;
use App\Module\Workflow\Contract\DocumentEvaluations;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Entity\DocumentRuleBaseline;
use App\Module\Workflow\Messenger\EvaluateDocument;
use App\Module\Workflow\Messenger\EvaluateDocumentHandler;
use App\Module\Workflow\Repository\DocumentRuleBaselineRepository;
use App\Module\Workflow\Scheduler\EvaluateDueDocumentsTask;
use App\Tests\Support\ScheduledTasks;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class DocumentTriggersTest extends KernelTestCase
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

    public function test_the_shipped_app_has_no_document_rule_and_queues_nothing(): void
    {
        $evaluations = self::getContainer()->get(DocumentEvaluations::class);
        self::assertInstanceOf(DocumentEvaluations::class, $evaluations);

        self::assertFalse($evaluations->isOn());
    }

    public function test_the_container_knows_the_document_subject(): void
    {
        $subjects = $this->service(WorkSubjectHandlers::class);

        self::assertTrue($subjects->has('document'));
        self::assertInstanceOf(DocumentWorkSubjectHandler::class, $subjects->for('document'));
    }

    public function test_the_due_document_task_runs_every_minute(): void
    {
        self::assertSame('* * * * *', ScheduledTasks::cronExpressions(self::getContainer())[EvaluateDueDocumentsTask::class] ?? null);
    }

    public function test_each_document_gets_one_message(): void
    {
        $this->trigger()->forDocuments([$this->documentId, $this->documentId->toRfc4122()]);

        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122())], $this->bus->messages);
    }

    public function test_a_due_retry_asks_for_an_evaluation_only_once_it_is_due(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $this->settle($this->rowRequest(), WorkRequestState::Refused, 'failed');
        $this->pass();

        self::assertSame(0, ($this->dueHandler([]))(new EvaluateDueWorkflowDocumentsCommand()));
        $this->clock->modify('+2 minutes');
        self::assertSame(1, ($this->dueHandler([]))(new EvaluateDueWorkflowDocumentsCommand()));
        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122())], $this->bus->messages);

        $this->pass();
        self::assertSame(0, ($this->dueHandler([]))(new EvaluateDueWorkflowDocumentsCommand()), 'The retry opened, so nothing is due.');
        self::assertSame(DocumentRuleOutcome::Live, $this->existingRow()->outcome);
    }

    public function test_the_activation_pass_runs_once_for_each_rule(): void
    {
        $other = Uuid::v7();
        $source = new RecordingChangesRequestedSince([$this->documentId, $other]);

        self::assertSame(2, ($this->dueHandler([$source]))(new EvaluateDueWorkflowDocumentsCommand()));
        self::assertSame(0, ($this->dueHandler([$source]))(new EvaluateDueWorkflowDocumentsCommand()));

        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122()), new EvaluateDocument($other->toRfc4122())], $this->bus->messages);
        self::assertEquals(new \DateTimeImmutable('2026-10-02 11:00:00'), $source->since);
        self::assertEquals($this->clock->now(), $this->baseline()->activatedAt);
    }

    public function test_no_source_leaves_the_rule_to_activate_later(): void
    {
        self::assertSame(0, ($this->dueHandler([]))(new EvaluateDueWorkflowDocumentsCommand()));

        self::assertNull($this->baseline()->activatedAt);
    }

    public function test_the_subject_handler_knows_only_the_documents_of_the_project(): void
    {
        $handler = new DocumentWorkSubjectHandler($this->directory(), $this->trigger());

        self::assertTrue($handler->subjectExists($this->project, $this->documentId));
        self::assertFalse($handler->subjectExists($this->workflowProject('other'), $this->documentId));
        self::assertFalse($handler->subjectExists($this->project, Uuid::v7()));
    }

    public function test_each_end_and_each_change_of_a_document_request_asks_for_an_evaluation(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $request = $this->rowRequest();
        $handler = new DocumentWorkSubjectHandler($this->directory(), $this->trigger());
        $listener = new EvaluateDocumentOnWorkRequestChanged($this->trigger());

        $handler->onSettled($request);
        $handler->onExpired($request);
        $listener(new WorkRequestChanged(Uuid::v7(), 'document', $this->documentId, Uuid::v7(), WorkRequestState::Cancelled));
        $listener(new WorkRequestChanged(Uuid::v7(), 'card', Uuid::v7(), Uuid::v7(), WorkRequestState::Cancelled));

        self::assertCount(3, $this->bus->dispatched(EvaluateDocument::class));
    }

    public function test_the_message_reaches_the_pass_which_ends_the_row_of_a_removed_rule(): void
    {
        $this->world->requestChanges();
        $this->pass();
        $request = $this->rowRequest();
        $message = $this->service(EvaluateDocumentHandler::class);

        // The app of the container has no document rule, so the test rule counts as removed.
        $message(new EvaluateDocument($this->documentId->toRfc4122()));

        self::assertSame(DocumentRuleOutcome::Ended, $this->existingRow()->outcome);
        $this->em()->refresh($request);
        self::assertSame(WorkRequestState::Cancelled, $request->state);
    }

    public function test_the_switch_on_of_the_automation_asks_for_the_held_documents(): void
    {
        $this->em()->persist(new BoardAutomationSettings($this->project, enabled: false));
        $this->em()->flush();
        $this->world->requestChanges();
        $this->pass();
        $listener = new EvaluateHeldDocumentsOnBoardAutomationTurnedOn($this->trigger());

        $listener(new BoardAutomationSettingsSaved($this->project, false));
        self::assertSame([], $this->bus->messages);
        $listener(new BoardAutomationSettingsSaved($this->project, true));

        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122())], $this->bus->messages);
    }

    private function baseline(): DocumentRuleBaseline
    {
        return $this->service(DocumentRuleBaselineRepository::class)->findOneByRuleId(TestDocumentRules::RULE_ID) ?? throw new \LogicException('Stored.');
    }

    /** @param list<ChangesRequestedSince> $sources */
    private function dueHandler(array $sources): EvaluateDueWorkflowDocumentsHandler
    {
        return new EvaluateDueWorkflowDocumentsHandler($this->states(), $this->service(DocumentRuleBaselineRepository::class), $this->appRules(), $this->trigger(), $this->em(), $this->clock, $this->logger, $sources);
    }
}
