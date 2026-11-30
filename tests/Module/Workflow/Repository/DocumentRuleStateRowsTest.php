<?php

declare(strict_types=1);

namespace App\Tests\Module\Workflow\Repository;

use App\Module\Workflow\Entity\WorkflowRuleState;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use App\Tests\Module\Workflow\WorkflowProjects;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/** One table holds the rows of card rules and of document rules. A card reader must neither fail on a document row nor return it. */
final class DocumentRuleStateRowsTest extends KernelTestCase
{
    use WorkflowProjects;

    public function testCardReadersSkipADocumentRow(): void
    {
        $project = $this->workflowProject('rows');
        $projectId = $project->id ?? throw new \LogicException('Flushed.');
        $now = new \DateTimeImmutable('2026-10-02 12:00:00');
        $cardId = Uuid::v7();
        $cardRequest = Uuid::v7();
        $documentRequest = Uuid::v7();

        $card = new WorkflowRuleState($cardId, $project, 'card-rule', $now);
        $document = WorkflowRuleState::forDocument(Uuid::v7(), $project, 'document-rule', $now);
        foreach ([[$card, $cardRequest], [$document, $documentRequest]] as [$state, $request]) {
            $state->dueAt = $now;
            $state->fingerprint = 'abc';
            $state->heldByWorkHoldSince = $now;
            $state->workRequestId = $request;
            $this->em()->persist($state);
        }
        $this->em()->flush();

        $repository = $this->repository();
        self::assertSame([], $repository->findDueCardIds($now, 10), 'The card row is under a work hold, and the document row is no card.');
        self::assertEquals([$cardId], $repository->findFingerprintedCardIds());
        self::assertEquals([$cardId], $repository->clearWorkHoldsOfProject($projectId, $now));
        self::assertSame([$cardId->toRfc4122()], $repository->findDueCardIds($now, 10));

        $repository->holdForRequests([$cardRequest, $documentRequest], $now);
        $this->em()->clear();
        $rows = $this->connection()->fetchAllKeyValue('SELECT rule_id, work_request_id FROM workflow_rule_states WHERE project_id = ?', [$projectId->toRfc4122()]);
        self::assertSame(['card-rule' => null, 'document-rule' => $documentRequest->toRfc4122()], [
            'card-rule' => $rows['card-rule'],
            'document-rule' => $rows['document-rule'],
        ]);
    }

    public function testADocumentRowMarksNoCard(): void
    {
        $project = $this->workflowProject('marks');
        $this->em()->flush();
        $this->connection()->executeStatement('DELETE FROM workflow_card_changes');

        foreach ([null, Uuid::v7()] as $checking) {
            if (null !== $checking) {
                $this->repository()->declareCheck($checking);
            }
            $state = WorkflowRuleState::forDocument(Uuid::v7(), $project, 'document-rule');
            $this->em()->persist($state);
            $this->em()->flush();
            $state->attempts = 2;
            $this->em()->flush();
            $this->em()->remove($state);
            $this->em()->flush();
        }

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM workflow_card_changes'));
    }

    public function testARowHasACardOrADocument(): void
    {
        $project = $this->workflowProject('check');
        $state = WorkflowRuleState::forDocument(Uuid::v7(), $project, 'document-rule');
        $this->em()->persist($state);
        $this->em()->flush();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('chk_workflow_rule_states_subject');
        $this->connection()->executeStatement('UPDATE workflow_rule_states SET card_id = ? WHERE id = ?', [Uuid::v7()->toRfc4122(), (string) $state->id]);
    }

    private function repository(): WorkflowRuleStateRepository
    {
        $repository = self::getContainer()->get(WorkflowRuleStateRepository::class);
        self::assertInstanceOf(WorkflowRuleStateRepository::class, $repository);

        return $repository;
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }
}
