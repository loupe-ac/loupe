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

    public function testTheShippedAppHasNoDocumentRuleAndQueuesNothing(): void
    {
        $evaluations = self::getContainer()->get(DocumentEvaluations::class);
        self::assertInstanceOf(DocumentEvaluations::class, $evaluations);

        self::assertFalse($evaluations->isOn());
    }

    public function testTheContainerKnowsTheDocumentSubject(): void
    {
        $subjects = $this->service(WorkSubjectHandlers::class);

        self::assertTrue($subjects->has('document'));
        self::assertInstanceOf(DocumentWorkSubjectHandler::class, $subjects->for('document'));
    }

    public function testTheDueDocumentTaskRunsEveryMinute(): void
    {
        self::assertSame('* * * * *', ScheduledTasks::cronExpressions(self::getContainer())[EvaluateDueDocumentsTask::class] ?? null);
    }

    public function testEachDocumentGetsOneMessage(): void
    {
        $this->trigger()->forDocuments([$this->documentId, $this->documentId->toRfc4122()]);

        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122())], $this->bus->messages);
    }

    public function testADueRetryAsksForAnEvaluationOnlyOnceItIsDue(): void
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

    public function testTheActivationPassRunsOnceForEachRule(): void
    {
        $other = Uuid::v7();
        $source = $this->changesRequested([$this->documentId, $other]);

        self::assertSame(2, ($this->dueHandler([$source]))(new EvaluateDueWorkflowDocumentsCommand()));
        self::assertSame(0, ($this->dueHandler([$source]))(new EvaluateDueWorkflowDocumentsCommand()));

        self::assertEquals([new EvaluateDocument($this->documentId->toRfc4122()), new EvaluateDocument($other->toRfc4122())], $this->bus->messages);
        self::assertEquals(new \DateTimeImmutable('2026-10-02 11:00:00'), $source->since);
        self::assertEquals($this->clock->now(), $this->baseline()->activatedAt);
    }

    public function testNoSourceLeavesTheRuleToActivateLater(): void
    {
        self::assertSame(0, ($this->dueHandler([]))(new EvaluateDueWorkflowDocumentsCommand()));

        self::assertNull($this->baseline()->activatedAt);
    }

    public function testTheSubjectHandlerKnowsOnlyTheDocumentsOfTheProject(): void
    {
        $handler = new DocumentWorkSubjectHandler($this->directory(), $this->trigger());

        self::assertTrue($handler->subjectExists($this->project, $this->documentId));
        self::assertFalse($handler->subjectExists($this->workflowProject('other'), $this->documentId));
        self::assertFalse($handler->subjectExists($this->project, Uuid::v7()));
    }

    public function testEachEndAndEachChangeOfADocumentRequestAsksForAnEvaluation(): void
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

    public function testTheMessageReachesThePassWhichEndsTheRowOfARemovedRule(): void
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

    public function testTheSwitchOnOfTheAutomationAsksForTheHeldDocuments(): void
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

    /** @param list<Uuid> $documentIds */
    private function changesRequested(array $documentIds): ChangesRequestedSince
    {
        return new class($documentIds) implements ChangesRequestedSince {
            public ?\DateTimeImmutable $since = null;

            /** @param list<Uuid> $documentIds */
            public function __construct(private readonly array $documentIds)
            {
            }

            #[\Override]
            public function documentIds(\DateTimeImmutable $since): array
            {
                $this->since = $since;

                return $this->documentIds;
            }
        };
    }
}
