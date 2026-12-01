<?php

declare(strict_types=1);

namespace App\Module\Workflow\Repository;

use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Entity\WorkflowRuleState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** @extends ServiceEntityRepository<WorkflowRuleState> */
class WorkflowRuleStateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkflowRuleState::class);
    }

    /**
     * Tells the change triggers which card the transaction checks, until it ends. They skip the rule states and
     * the pending baselines of that card, which the check writes itself.
     */
    public function declareCheck(Uuid $cardId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "SELECT set_config('app.workflow_checking_card', ?, true)",
            [$cardId->toRfc4122()],
        );
    }

    /** Serialises the evaluations of one card until the transaction ends. */
    public function lockCard(Uuid $cardId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            [self::cardLockKey($cardId)],
        );
    }

    /** The lock of lockCard() until unlockCardSession(). A session that holds it also gets the transaction lock at once. */
    public function lockCardSession(Uuid $cardId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('SELECT pg_advisory_lock(hashtext(?))', [self::cardLockKey($cardId)]);
    }

    public function unlockCardSession(Uuid $cardId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('SELECT pg_advisory_unlock(hashtext(?))', [self::cardLockKey($cardId)]);
    }

    private static function cardLockKey(Uuid $cardId): string
    {
        return 'workflow_card:'.$cardId->toRfc4122();
    }

    /**
     * Forgets the truth, the retries and the work count of the rules of the cards, in one statement, so it joins a caller's transaction.
     * The fingerprint and the subject pull request stay, for the pauses that compare against them. A managed state is stale after it.
     * It clears the ask item and withdraws nothing. Its caller releases held cards, and the inbox withdrew their items when the holds began.
     *
     * @param non-empty-list<Uuid> $cardIds
     */
    public function resetForCards(array $cardIds, \DateTimeImmutable $now): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE workflow_rule_states SET truth = false, attempts = 0, fires = 0, due_at = NULL, last_refusal = NULL,
             last_refusal_at = NULL, work_request_id = NULL, repaired = false, ask_item_id = NULL, held_by_blocker_since = NULL, held_by_work_hold_since = NULL, updated_at = :now
             WHERE card_id IN (:cardIds)',
            [
                'now' => $now,
                'cardIds' => array_map(static fn (Uuid $id): string => $id->toRfc4122(), $cardIds),
            ],
            ['now' => Types::DATETIME_IMMUTABLE, 'cardIds' => ArrayParameterType::STRING],
        );
    }

    /**
     * Turns the rule states that track one of the requests false and stamps them with the work hold, in one statement,
     * so it joins a caller's transaction. The request counted toward the work limit and did no work, so the count gives it back.
     * A managed state is stale after it.
     *
     * @param list<Uuid> $requestIds
     */
    public function holdForRequests(array $requestIds, \DateTimeImmutable $now): void
    {
        if ([] === $requestIds) {
            return;
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE workflow_rule_states SET truth = false, work_request_id = NULL, causes_at_open = NULL, due_at = NULL,
             fires = GREATEST(fires - 1, 0), held_by_work_hold_since = COALESCE(held_by_work_hold_since, :now), updated_at = :now
             WHERE work_request_id IN (:requestIds) AND card_id IS NOT NULL',
            ['now' => $now, 'requestIds' => array_map(static fn (Uuid $id): string => $id->toRfc4122(), $requestIds)],
            ['now' => Types::DATETIME_IMMUTABLE, 'requestIds' => ArrayParameterType::STRING],
        );
    }

    /**
     * Clears the work hold stamp of every rule state of the project, in one statement, so it joins a caller's transaction.
     * A managed state is stale after it.
     *
     * @return list<Uuid> the cards that had a stamp
     */
    public function clearWorkHoldsOfProject(Uuid $projectId, \DateTimeImmutable $now): array
    {
        /** @var list<string> $cardIds */
        $cardIds = $this->getEntityManager()->getConnection()->executeQuery(
            'UPDATE workflow_rule_states SET held_by_work_hold_since = NULL, updated_at = :now
             WHERE project_id = :project AND card_id IS NOT NULL AND held_by_work_hold_since IS NOT NULL RETURNING card_id',
            ['now' => $now, 'project' => $projectId->toRfc4122()],
            ['now' => Types::DATETIME_IMMUTABLE],
        )->fetchFirstColumn();

        return array_map(Uuid::fromString(...), array_values(array_unique($cardIds)));
    }

    /**
     * The cards among $cardIds that a move rule holds for an open blocker alone, with the blocker of the lowest number.
     * A card that has no open blocker now is left out, whatever the stamp says.
     *
     * @param list<string> $cardIds RFC 4122 ids
     *
     * @return list<array{card_id: string, since: string, number: int, title: string}>
     */
    public function findBlockerHolds(array $cardIds): array
    {
        if ([] === $cardIds) {
            return [];
        }

        /** @var list<array{card_id: string, since: string, number: int, title: string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT DISTINCT ON (st.card_id) st.card_id, st.held_by_blocker_since AS since, b.number, b.title
             FROM workflow_rule_states st
             JOIN board_card_links l ON l.target_card_id = st.card_id AND l.kind = \'blocks\'
             JOIN board_cards b ON b.id = l.source_card_id
             JOIN board_columns k ON k.id = b.column_id AND k.terminal = false
             WHERE st.card_id IN (:cards) AND st.held_by_blocker_since IS NOT NULL
             ORDER BY st.card_id, st.held_by_blocker_since, b.number',
            ['cards' => $cardIds],
            ['cards' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return $rows;
    }

    /**
     * @param list<string> $cardIds RFC 4122 ids
     *
     * @return array<string, string> card id => the earliest work hold stamp of its rule states
     */
    public function findWorkHoldsSince(array $cardIds): array
    {
        if ([] === $cardIds) {
            return [];
        }

        /** @var array<string, string> $rows */
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT card_id, MIN(held_by_work_hold_since) FROM workflow_rule_states
             WHERE card_id IN (:cards) AND held_by_work_hold_since IS NOT NULL GROUP BY card_id',
            ['cards' => $cardIds],
            ['cards' => ArrayParameterType::STRING],
        )->fetchAllKeyValue();

        return $rows;
    }

    /** @return list<\DateTimeImmutable> the due times of the retries that refused rules of the card earned, the earliest first */
    public function findRetryDueTimes(Uuid $cardId): array
    {
        return array_map(
            static fn (mixed $dueAt): \DateTimeImmutable => new \DateTimeImmutable((string) $dueAt),
            $this->getEntityManager()->getConnection()->fetchFirstColumn(
                'SELECT due_at FROM workflow_rule_states WHERE card_id = :card AND due_at IS NOT NULL AND last_refusal IS NOT NULL ORDER BY due_at',
                ['card' => $cardId->toRfc4122()],
            ),
        );
    }

    /** One statement, so it joins a caller's transaction. */
    public function deleteForCard(Uuid $cardId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM workflow_rule_states WHERE card_id = :card',
            ['card' => $cardId->toRfc4122()],
        );
    }

    public function findOneByAskItemId(Uuid $itemId): ?WorkflowRuleState
    {
        return $this->findOneBy(['askItemId' => $itemId]);
    }

    /**
     * Read fresh, because the caller holds the document lock and another transaction wrote the row before it got the lock.
     *
     * @return array<string, WorkflowRuleState> keyed by rule id
     */
    public function findForDocument(Uuid $documentId): array
    {
        /** @var list<WorkflowRuleState> $rows */
        $rows = $this->createQueryBuilder('s')
            ->andWhere('s.documentId = :document')
            ->setParameter('document', $documentId, UuidType::NAME)
            ->orderBy('s.ruleId', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $states = [];
        foreach ($rows as $state) {
            $states[$state->ruleId] = $state;
        }

        return $states;
    }

    /** @return list<string> RFC 4122 ids of the documents with a retry due at $now or before, the longest overdue first */
    public function findDueDocumentIds(\DateTimeImmutable $now, int $limit): array
    {
        return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT document_id FROM workflow_rule_states WHERE document_id IS NOT NULL AND outcome = :live AND document_due_at <= :now
             GROUP BY document_id ORDER BY MIN(document_due_at), document_id LIMIT :limit',
            ['live' => DocumentRuleOutcome::Live->value, 'now' => $now, 'limit' => $limit],
            ['now' => Types::DATETIME_IMMUTABLE, 'limit' => Types::INTEGER],
        ));
    }

    /** @return list<string> RFC 4122 ids of the documents of the project with a rule that waits to decide */
    public function findHeldDocumentIds(Uuid $projectId): array
    {
        return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT document_id FROM workflow_rule_states WHERE project_id = :project AND document_id IS NOT NULL AND outcome = :held ORDER BY document_id',
            ['project' => $projectId->toRfc4122(), 'held' => DocumentRuleOutcome::Held->value],
        ));
    }

    /**
     * One statement, so it joins a caller's transaction.
     *
     * @param list<Uuid> $documentIds
     */
    public function deleteForDocuments(array $documentIds): void
    {
        if ([] === $documentIds) {
            return;
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM workflow_rule_states WHERE document_id IN (:documents)',
            ['documents' => array_map(static fn (Uuid $id): string => $id->toRfc4122(), $documentIds)],
            ['documents' => ArrayParameterType::STRING],
        );
    }

    /** @return array<string, WorkflowRuleState> keyed by rule id */
    public function findForCard(Uuid $cardId): array
    {
        $states = [];
        foreach ($this->findBy(['cardId' => $cardId]) as $state) {
            $states[$state->ruleId] = $state;
        }

        return $states;
    }

    /**
     * The cards with a retry due at $now or before, the longest overdue first. A paused or held card
     * waits for its release, and its due time stays. A rule state that the project work hold stops waits for the hold end,
     * and the other due states of the card stay.
     *
     * @return list<string> RFC 4122 card ids
     */
    public function findDueCardIds(\DateTimeImmutable $now, int $limit): array
    {
        return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT card_id FROM workflow_rule_states state WHERE card_id IS NOT NULL AND due_at <= :now AND held_by_work_hold_since IS NULL
             AND NOT EXISTS (SELECT 1 FROM card_pauses pause WHERE pause.card_id = state.card_id AND pause.released_at IS NULL)
             AND NOT EXISTS (SELECT 1 FROM bridge_card_holds hold WHERE hold.project_id = state.project_id AND hold.card_id = state.card_id)
             GROUP BY card_id ORDER BY MIN(due_at), card_id LIMIT :limit',
            ['now' => $now, 'limit' => $limit],
            ['now' => Types::DATETIME_IMMUTABLE, 'limit' => Types::INTEGER],
        ));
    }

    /** @return list<Uuid> every card that has a rule state with a fingerprint */
    public function findFingerprintedCardIds(): array
    {
        return array_map(
            Uuid::fromString(...),
            array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn('SELECT DISTINCT card_id FROM workflow_rule_states WHERE card_id IS NOT NULL AND fingerprint IS NOT NULL ORDER BY card_id')),
        );
    }
}
