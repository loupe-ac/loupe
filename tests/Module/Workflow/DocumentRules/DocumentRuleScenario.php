<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Bridge\Command\OpenWorkRequestHandler;
use App\Module\Bridge\Command\WithdrawWorkRequestHandler;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Metric\BuiltInMetricKeys;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\WorkerRunRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\CardHolds;
use App\Module\Bridge\Service\WorkRequestAnnouncer;
use App\Module\Bridge\Service\WorkTakers;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Bridge\Workflow\BridgeSubjectWorkOpener;
use App\Module\Bridge\Workflow\BridgeWorkLedger;
use App\Module\Bridge\WorkSubject\DocumentWorkSubjectHandler;
use App\Module\Bridge\WorkSubject\WorkSubjectHandlers;
use App\Module\Project\Entity\Project;
use App\Module\Project\Repository\ProjectRepository;
use App\Module\Review\Entity\Document;
use App\Module\Review\Repository\DocumentRepository;
use App\Module\Review\Service\ReviewDocumentDirectory;
use App\Module\Workflow\Action\Actions;
use App\Module\Workflow\Condition\Conditions;
use App\Module\Workflow\Contract\DocumentDirectory;
use App\Module\Workflow\Contract\DocumentRevisionFailed;
use App\Module\Workflow\Contract\DocumentRevisionFinished;
use App\Module\Workflow\Engine\DocumentPass;
use App\Module\Workflow\Entity\DocumentRuleBaseline;
use App\Module\Workflow\Entity\WorkflowRuleState;
use App\Module\Workflow\Repository\DocumentRuleBaselineRepository;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use App\Module\Workflow\Service\DocumentEvaluationTrigger;
use App\Module\Workflow\Service\DocumentFactsReader;
use App\Module\Workflow\Service\WorkflowAutomation;
use App\Module\Workflow\Template\AppRules;
use App\Module\Workflow\Template\TemplateMetricParser;
use App\Module\Workflow\Template\TemplateParser;
use App\Module\Workflow\Template\TemplatePrompts;
use App\Outbox\OutboxWriter;
use App\Tests\Module\Workflow\FakeWorkHolds;
use App\Tests\Module\Workflow\WorkflowProjects;
use App\Tests\Support\NoCardTitles;
use App\Tests\Support\RecordingLogger;
use App\Tests\Support\RecordingMessageBus;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;
use Ubermuda\AuditBundle\Auditor;

/** One document, one test document rule, and the real parts of the pass around the test facts. */
trait DocumentRuleScenario
{
    use WorkflowProjects;

    private TestDocumentFactProvider $facts;

    private TestDocument $world;

    private MockClock $clock;

    private FakeWorkHolds $workHolds;

    private RecordingLogger $logger;

    private RecordingMessageBus $bus;

    private Project $project;

    private Uuid $documentId;

    private string $rulesDirectory;

    /** @var list<DocumentRevisionFinished|DocumentRevisionFailed> */
    private array $ended = [];

    private function startScenario(bool $baseline = true): void
    {
        self::bootKernel();
        $this->facts = new TestDocumentFactProvider();
        $this->world = $this->facts->document;
        $this->clock = new MockClock('2026-10-02 12:00:00');
        $this->workHolds = new FakeWorkHolds();
        $this->logger = new RecordingLogger();
        $this->bus = new RecordingMessageBus();
        $this->ended = [];
        $this->rulesDirectory = TestDocumentRules::directory();

        $this->project = $this->workflowProject('document-rules');
        $document = new Document(owner: $this->project->owner, project: $this->project, title: 'Proposal');
        $document->addVersion('# Proposal', '<h1>Proposal</h1>', 'First');
        $this->em()->persist($document);
        if ($baseline) {
            $this->em()->persist(new DocumentRuleBaseline(TestDocumentRules::RULE_ID, new \DateTimeImmutable('2026-10-02 11:00:00')));
        }
        $this->em()->flush();
        $this->documentId = $document->id ?? throw new \LogicException('Flushed.');
    }

    private function pass(?string $at = null): void
    {
        if (null !== $at) {
            $this->clock->modify($at);
        }
        $this->documentPass()->evaluate($this->documentId, $this->clock->now());
    }

    private function documentPass(): DocumentPass
    {
        $events = new EventDispatcher();
        foreach ([DocumentRevisionFinished::class, DocumentRevisionFailed::class] as $class) {
            $events->addListener($class, function (DocumentRevisionFinished|DocumentRevisionFailed $event): void {
                $this->ended[] = $event;
            });
        }
        $workRequests = $this->service(WorkRequestRepository::class);
        $subjects = new WorkSubjectHandlers([new DocumentWorkSubjectHandler($this->directory(), $this->trigger())], new NoCardTitles());
        $open = new OpenWorkRequestHandler($workRequests, $this->service(OutboxWriter::class), $this->em(), $this->clock, $this->service(Auditor::class), $this->service(WorkRequestAnnouncer::class), $this->service(WorkerRunRepository::class), $subjects, $this->workHolds);
        $withdraw = new WithdrawWorkRequestHandler($workRequests, $this->service(OutboxWriter::class), $this->em(), $this->clock, $this->service(Auditor::class), $this->service(WorkRequestAnnouncer::class), $subjects, $this->workHolds, $this->service(BridgeRepository::class), $this->service(WorkTakers::class));

        return new DocumentPass(
            $this->em(),
            $this->directory(),
            $this->service(ProjectRepository::class),
            $this->appRules(),
            $this->factsReader(),
            $this->states(),
            $this->service(DocumentRuleBaselineRepository::class),
            new BridgeWorkLedger($workRequests, $this->service(WorkerRunRepository::class), $withdraw, $this->service(CardHolds::class), $this->service(ProjectRepository::class), $this->service(WorkTakers::class)),
            new BridgeSubjectWorkOpener($open, $this->service(ProjectRepository::class)),
            $this->service(WorkflowAutomation::class),
            $events,
            $this->logger,
        );
    }

    private function directory(): DocumentDirectory
    {
        return new ReviewDocumentDirectory($this->service(DocumentRepository::class));
    }

    private function factsReader(): DocumentFactsReader
    {
        return new DocumentFactsReader([$this->facts], $this->em()->getConnection(), $this->logger);
    }

    private function appRules(): AppRules
    {
        return new AppRules(new TemplateParser(
            new Conditions([new TestChangesRequested(), new TestCovered(), new TestBridgeRegistered()]),
            $this->service(Actions::class),
            $this->service(TemplatePrompts::class),
            new TemplateMetricParser(new BuiltInMetricKeys()),
        ), $this->rulesDirectory);
    }

    private function trigger(): DocumentEvaluationTrigger
    {
        return new DocumentEvaluationTrigger($this->bus, $this->appRules(), $this->states());
    }

    private function states(): WorkflowRuleStateRepository
    {
        return $this->service(WorkflowRuleStateRepository::class);
    }

    private function row(): ?WorkflowRuleState
    {
        return $this->states()->findForDocument($this->documentId)[TestDocumentRules::RULE_ID] ?? null;
    }

    private function existingRow(): WorkflowRuleState
    {
        return $this->row() ?? throw new \LogicException('The rule has no row.');
    }

    /** @return list<WorkRequest> every request about the document, oldest first */
    private function requests(): array
    {
        return array_values($this->service(WorkRequestRepository::class)->findBy(['subjectId' => $this->documentId], ['createdAt' => 'ASC', 'id' => 'ASC']));
    }

    /** The request that the row names. */
    private function rowRequest(): WorkRequest
    {
        $id = $this->existingRow()->workRequestId ?? throw new \LogicException('The row names no request.');

        return $this->service(WorkRequestRepository::class)->find($id) ?? throw new \LogicException('The request is stored.');
    }

    /** What a bridge does when its worker ends. */
    private function settle(WorkRequest $request, WorkRequestState $state, ?string $reason = null): void
    {
        $request->state = $state;
        $request->reason = $reason;
        $request->settledAt = $this->clock->now();
        $this->em()->flush();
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
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
