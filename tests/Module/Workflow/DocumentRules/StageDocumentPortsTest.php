<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\DocumentRules;

use App\Module\Board\Workflow\BoardStageDocumentSelector;
use App\Module\Board\Workflow\DocumentsFacts;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\ValueObject\WorkRequestContext;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Bridge\ValueObject\WorkSubject;
use App\Module\Bridge\Workflow\BridgeLiveRuleWork;
use App\Module\Workflow\Contract\DocumentFacts;
use App\Module\Workflow\Contract\Facts;
use App\Module\Workflow\Contract\LiveRuleDocument;
use App\Tests\Module\Workflow\WorkflowProjects;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/** The two ports that tell which document a card rule revises. */
final class StageDocumentPortsTest extends KernelTestCase
{
    use WorkflowProjects;

    public function test_the_selector_filters_by_tag_and_status(): void
    {
        $facts = new Facts(new \DateTimeImmutable(), null, null, null, [DocumentsFacts::class => new DocumentsFacts([
            new DocumentFacts(['tech-design'], 'changes-requested', 'a'),
            new DocumentFacts(['tech-design'], 'approved', 'b'),
            new DocumentFacts(['spec'], 'changes-requested', 'c'),
        ])]);
        $selector = new BoardStageDocumentSelector();
        $ids = static fn (array $documents): array => array_map(static fn (DocumentFacts $document): string => $document->id, $documents);

        self::assertSame(['a'], $ids($selector->select($facts, 'tech-design', 'changes-requested')));
        self::assertSame(['a', 'b'], $ids($selector->select($facts, 'tech-design', null)));
    }

    public function test_live_rule_work_names_the_document_of_the_live_request(): void
    {
        $project = $this->workflowProject('live-rule');
        $cardId = Uuid::v7();
        $documentId = Uuid::v7()->toRfc4122();
        // Nothing in the app reads the port yet, so the container drops it and the test builds it.
        $requests = self::getContainer()->get(WorkRequestRepository::class);
        self::assertInstanceOf(WorkRequestRepository::class, $requests);
        $port = new BridgeLiveRuleWork($requests);

        self::assertNull($port->documentOf($cardId, 'revise'));

        $request = new WorkRequest($project, WorkSubject::CARD, $cardId, 1, 'revise', null, 'revise', new \DateTimeImmutable());
        $request->context = new WorkRequestContext(documentId: $documentId);
        $this->em()->persist($request);
        $this->em()->flush();

        self::assertEquals(new LiveRuleDocument($documentId), $port->documentOf($cardId, 'revise'));
        self::assertNull($port->documentOf($cardId, 'another'));

        $request->state = WorkRequestState::Cancelled;
        $this->em()->flush();

        self::assertNull($port->documentOf($cardId, 'revise'));
    }
}
