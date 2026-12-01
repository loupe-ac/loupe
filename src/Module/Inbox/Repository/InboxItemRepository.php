<?php

declare(strict_types=1);

namespace App\Module\Inbox\Repository;

use App\Doctrine\SearchLanguage;
use App\Module\Account\Entity\User;
use App\Module\Board\Entity\Card;
use App\Module\Inbox\Entity\InboxAsk;
use App\Module\Inbox\Entity\InboxAskItem;
use App\Module\Inbox\Entity\InboxAskOrigin;
use App\Module\Inbox\Entity\InboxCloseCause;
use App\Module\Inbox\Entity\InboxCloser;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Inbox\Entity\InboxItemDocument;
use App\Module\Inbox\Entity\InboxItemKind;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Entity\InboxLinkedPage;
use App\Module\Project\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<InboxItem>
 */
class InboxItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InboxItem::class);
    }

    public function findOpenForDiscoveryRun(Project $project, Uuid $runId): ?InboxItem
    {
        return $this->findOneBy(['project' => $project, 'discoveryRunId' => $runId, 'state' => InboxItemState::Open]);
    }

    /** Whether the run has an item, open or closed, for this report version or a later one. */
    public function hasForDiscoveryReportSince(Project $project, Uuid $runId, int $versionNumber): bool
    {
        return null !== $this->createQueryBuilder('i')
            ->select('i.id')
            ->andWhere('i.project = :project')
            ->andWhere('i.discoveryRunId = :runId')
            ->andWhere('i.discoveryReportVersion >= :versionNumber')
            ->setParameter('project', $project)
            ->setParameter('runId', $runId, UuidType::NAME)
            ->setParameter('versionNumber', $versionNumber)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The open items that ask a person something and name one of the cards, in one query, oldest first.
     * A wait item is Loupe's own mark of a card that waits for a person, and a notice names no card.
     *
     * @param list<string> $cardIds RFC 4122 ids
     *
     * @return list<array{card_id: string, number: int, title: string, created_at: string, blocking: bool}>
     */
    public function findOpenAsksOfCards(Project $project, array $cardIds): array
    {
        if ([] === $cardIds) {
            return [];
        }

        /** @var list<array{card_id: string, number: int, title: string, created_at: string, blocking: bool}> $rows */
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT ic.card_id, i.number, i.title, i.created_at, i.blocking
             FROM inbox_item_cards ic
             JOIN inbox_items i ON i.id = ic.item_id
             WHERE i.project_id = :project AND i.state = 'open' AND i.kind <> 'notice' AND NOT (i.origin = 'loupe' AND i.kind IN ('wait', 'review')) AND ic.card_id IN (:cards)
             ORDER BY i.created_at, i.id",
            ['project' => (string) ($project->id ?? throw new \LogicException('Project has no id.')), 'cards' => $cardIds],
            ['cards' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        return $rows;
    }

    /**
     * The oldest open item of each card of the project, linked by an ask or by a card wait, in one query. A list of card ids limits the read to those cards.
     *
     * @param list<Uuid>|null $cardIds
     *
     * @return array<string, int> card id => item number
     */
    public function findOldestOpenNumberPerCard(Project $project, ?array $cardIds = null): array
    {
        if ([] === $cardIds) {
            return [];
        }

        $params = ['project' => (string) ($project->id ?? throw new \LogicException('Project has no id.'))];
        $types = [];
        $cardFilter = '';
        if (null !== $cardIds) {
            $cardFilter = 'AND links.card_id IN (:cards)';
            $params['cards'] = array_map(static fn (Uuid $id): string => (string) $id, $cardIds);
            $types['cards'] = ArrayParameterType::STRING;
        }

        /** @var array<string, int> $numbers */
        $numbers = $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT DISTINCT ON (links.card_id) links.card_id, i.number
             FROM inbox_items i
             JOIN (SELECT item_id, card_id FROM inbox_item_cards UNION ALL SELECT item_id, card_id FROM inbox_card_watches) links ON links.item_id = i.id
             WHERE i.project_id = :project AND i.state = 'open' {$cardFilter}
             ORDER BY links.card_id, i.created_at, i.id",
            $params,
            $types,
        )->fetchAllKeyValue();

        return $numbers;
    }

    /** Read-then-write: a caller holds a lock on the project, or two items can take one number. */
    public function nextNumber(Project $project): int
    {
        $highest = $this->createQueryBuilder('i')
            ->select('MAX(i.number)')
            ->andWhere('i.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->getSingleScalarResult();

        return null === $highest ? 1 : ((int) $highest) + 1;
    }

    /**
     * The item's state as the database holds it, with the row locked for update.
     * The caller holds a transaction. A scalar read, because a refresh would
     * rewrite the readonly properties of the loaded entity.
     */
    public function lockedState(InboxItem $item): InboxItemState
    {
        $state = $this->createQueryBuilder('i')
            ->select('i.state')
            ->andWhere('i.id = :id')
            ->setParameter('id', $item->id, UuidType::NAME)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleScalarResult();

        return $state instanceof InboxItemState ? $state : InboxItemState::from((string) $state);
    }

    /**
     * One page of the project's items, newest number first. Each filter that is
     * not null narrows the page, and an id from another project matches nothing.
     *
     * @return Paginator<InboxItem>
     */
    public function findPageForProject(
        Project $project,
        ?InboxItemState $state,
        ?Uuid $askId,
        ?Uuid $sessionId,
        ?Uuid $cardId,
        ?Uuid $documentId,
        int $page,
        int $perPage,
    ): Paginator {
        $qb = $this->createQueryBuilder('i')
            ->orderBy('i.number', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);
        $this->narrow($qb, $project, $state, $askId, $sessionId, $cardId, $documentId);

        return new Paginator($qb->getQuery(), fetchJoinCollection: false);
    }

    /**
     * The rows that follow a position in the walk of the project's items, newest number first. A query
     * narrows the walk to the items it matches and keeps the order of the numbers.
     *
     * @return list<InboxItem>
     */
    public function findAfterNumber(
        Project $project,
        ?InboxItemState $state,
        ?Uuid $askId,
        ?Uuid $sessionId,
        ?Uuid $cardId,
        ?Uuid $documentId,
        ?string $query,
        ?int $before,
        int $limit,
    ): array {
        $qb = $this->createQueryBuilder('i')
            ->orderBy('i.number', 'DESC')
            ->setMaxResults($limit);
        $this->narrow($qb, $project, $state, $askId, $sessionId, $cardId, $documentId);

        if (null !== $before) {
            $qb->andWhere('i.number < :before')->setParameter('before', $before);
        }
        if (null !== $query) {
            $qb->andWhere(InboxSearchPredicate::match($qb, 'i', $this->searchLanguagesOf($project), $query));
        }

        /** @var list<InboxItem> $items */
        $items = $qb->getQuery()->getResult();

        return $items;
    }

    private function narrow(QueryBuilder $qb, Project $project, ?InboxItemState $state, ?Uuid $askId, ?Uuid $sessionId, ?Uuid $cardId, ?Uuid $documentId): void
    {
        $qb->andWhere('i.project = :project')->setParameter('project', $project);

        if (null !== $state) {
            $qb->andWhere('i.state = :state')->setParameter('state', $state);
        }
        if (null !== $askId) {
            $qb->andWhere(\sprintf('EXISTS (SELECT la.id FROM %s la JOIN la.ask a WHERE la.item = i AND a.id = :askId)', InboxAskItem::class))
                ->setParameter('askId', $askId, UuidType::NAME);
        }
        if (null !== $sessionId) {
            $qb->andWhere(\sprintf('EXISTS (SELECT ls.id FROM %s ls JOIN ls.ask s WHERE ls.item = i AND s.sessionId = :sessionId)', InboxAskItem::class))
                ->setParameter('sessionId', $sessionId, UuidType::NAME);
        }
        if (null !== $cardId) {
            $qb->andWhere(\sprintf('EXISTS (SELECT lc.id FROM %s lc JOIN lc.card c WHERE lc.item = i AND c.id = :cardId)', InboxItemCard::class))
                ->setParameter('cardId', $cardId, UuidType::NAME);
        }
        if (null !== $documentId) {
            $qb->andWhere(\sprintf('EXISTS (SELECT ld.id FROM %s ld JOIN ld.document d WHERE ld.item = i AND d.id = :documentId)', InboxItemDocument::class))
                ->setParameter('documentId', $documentId, UuidType::NAME);
        }
    }

    /**
     * One page of the project's items matching a full-text query, best match
     * first, closed items included.
     *
     * @return Paginator<InboxItem>
     */
    public function searchByProject(Project $project, string $query, int $page, int $perPage): Paginator
    {
        $qb = $this->createQueryBuilder('i')
            ->andWhere('i.project = :project')
            ->setParameter('project', $project)
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        $qb->andWhere(InboxSearchPredicate::match($qb, 'i', $this->searchLanguagesOf($project), $query))
            ->orderBy(InboxSearchPredicate::rank('i'), 'DESC')
            ->addOrderBy('i.number', 'DESC');

        return new Paginator($qb->getQuery(), fetchJoinCollection: false);
    }

    /** @return list<SearchLanguage> */
    public function searchLanguagesOf(Project $project): array
    {
        /** @var list<SearchLanguage|string> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('DISTINCT i.searchLanguage')
            ->andWhere('i.project = :project')
            ->setParameter('project', $project)
            ->getQuery()
            ->getSingleColumnResult();

        $languages = array_map(
            static fn (SearchLanguage|string $row): SearchLanguage => $row instanceof SearchLanguage ? $row : SearchLanguage::from($row),
            $rows,
        );

        return [] === $languages ? [SearchLanguage::DEFAULT] : $languages;
    }

    /**
     * The open items linked to any of the cards whose every linked card sits in
     * a terminal column, locked for update. The caller holds a transaction. A login alert never matches,
     * because it waits for an account and not for the work of its cards.
     *
     * @param list<string> $cardIds
     *
     * @return list<InboxItem>
     */
    public function findOpenWithEveryCardFinished(array $cardIds): array
    {
        /* @var list<InboxItem> */
        return $this->createQueryBuilder('i')
            ->andWhere(\sprintf('EXISTS (SELECT m.id FROM %s m WHERE m.item = i AND m.card IN (:cards))', InboxItemCard::class))
            ->andWhere('i.state = :open')
            ->andWhere('i.accountLogin = false')
            ->andWhere(\sprintf('NOT EXISTS (SELECT u.id FROM %s u JOIN u.card uc JOIN uc.column k WHERE u.item = i AND k.terminal = false)', InboxItemCard::class))
            ->setParameter('cards', array_map(static fn (string $id): string => Uuid::fromString($id)->toRfc4122(), $cardIds))
            ->setParameter('open', InboxItemState::Open)
            ->orderBy('i.number', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    /**
     * The open items of an agent or an API key linked to the card whose other
     * linked cards all sit in terminal columns, locked for update. An item with no other
     * card matches. The caller holds a transaction.
     *
     * @return list<InboxItem>
     */
    public function findOpenAgentItemsEndingWithCard(Card $card): array
    {
        /* @var list<InboxItem> */
        return $this->createQueryBuilder('i')
            ->andWhere(\sprintf('EXISTS (SELECT m.id FROM %s m WHERE m.item = i AND m.card = :card)', InboxItemCard::class))
            ->andWhere('i.state = :open')
            ->andWhere('i.origin IN (:asked)')
            ->andWhere(\sprintf('NOT EXISTS (SELECT u.id FROM %s u JOIN u.card uc JOIN uc.column k WHERE u.item = i AND u.card <> :card AND k.terminal = false)', InboxItemCard::class))
            ->setParameter('card', $card)
            ->setParameter('open', InboxItemState::Open)
            ->setParameter('asked', [InboxAskOrigin::Agent->value, InboxAskOrigin::ApiKey->value])
            ->orderBy('i.number', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();
    }

    /**
     * The ids of the ask's blocking items that are open as stored.
     *
     * @return list<string>
     */
    public function findOpenBlockingIdsOf(InboxAsk $ask): array
    {
        /** @var list<array{id: mixed}> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('i.id')
            ->join(InboxAskItem::class, 'l', Join::ON, 'l.item = i')
            ->andWhere('l.ask = :ask')
            ->andWhere('i.blocking = true')
            ->andWhere('i.state = :open')
            ->setParameter('ask', $ask)
            ->setParameter('open', InboxItemState::Open)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    /**
     * Every item in the projects the user owns, with its card and document links.
     *
     * @return list<InboxItem>
     */
    public function findByOwner(User $user): array
    {
        return array_values($this->createQueryBuilder('i')
            ->join('i.project', 'p')
            ->leftJoin('i.cards', 'c')
            ->addSelect('c')
            ->leftJoin('i.documents', 'd')
            ->addSelect('d')
            ->andWhere('p.owner = :user')
            ->setParameter('user', $user)
            ->orderBy('i.createdAt', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /** The project's item with this number, or null. */
    public function findOneByProjectAndNumber(Project $project, int $number): ?InboxItem
    {
        return $this->findOneBy(['project' => $project, 'number' => $number]);
    }

    /** The open item of the project that holds this dedupe key, or null. The caller holds the project lock. */
    public function findOpenByDedupeKey(Project $project, string $dedupeKey): ?InboxItem
    {
        return $this->findOneBy(['project' => $project, 'dedupeKey' => $dedupeKey, 'state' => InboxItemState::Open]);
    }

    /**
     * Loads the card links of every item in one query, so a page that names the
     * cards of many rows does not read them one item at a time.
     *
     * @param list<InboxItem> $items
     */
    public function loadCards(array $items): void
    {
        if ([] === $items) {
            return;
        }

        $this->createQueryBuilder('i')
            ->select('i', 'c', 'card')
            ->leftJoin('i.cards', 'c')
            ->leftJoin('c.card', 'card')
            ->andWhere('i IN (:items)')
            ->setParameter('items', $items)
            ->getQuery()
            ->getResult();
    }

    /**
     * Loads the document links of the items and their documents in one query, so a thread that reads them asks nothing more.
     *
     * @param list<InboxItem> $items
     */
    public function loadDocuments(array $items): void
    {
        if ([] === $items) {
            return;
        }

        $this->createQueryBuilder('i')
            ->select('i', 'd', 'document')
            ->leftJoin('i.documents', 'd')
            ->leftJoin('d.document', 'document')
            ->andWhere('i IN (:items)')
            ->setParameter('items', $items)
            ->getQuery()
            ->getResult();
    }

    /** The item with this id inside this project, so a URL cannot reach another project's item. */
    public function findOneByIdAndProjectId(string $itemId, string $projectId): ?InboxItem
    {
        if (!Uuid::isValid($itemId) || !Uuid::isValid($projectId)) {
            return null;
        }

        return $this->createQueryBuilder('i')
            ->andWhere('i.id = :itemId')
            ->andWhere('i.project = :projectId')
            ->setParameter('itemId', Uuid::fromString($itemId), UuidType::NAME)
            ->setParameter('projectId', Uuid::fromString($projectId), UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The project's items linked to one card or one document, each with the
     * memberships of every ask that holds it, in a single query.
     *
     * @return array{items: list<InboxItem>, memberships: list<InboxAskItem>}
     */
    public function findLinkedTo(Project $project, InboxLinkedPage $page, Uuid $targetId): array
    {
        [$linkClass, $targetField] = match ($page) {
            InboxLinkedPage::Card => [InboxItemCard::class, 'card'],
            InboxLinkedPage::Document => [InboxItemDocument::class, 'document'],
        };

        // No inverse collection leads from an item to its asks, so the memberships
        // come back as rows of their own beside the items.
        $rows = $this->createQueryBuilder('i')
            ->leftJoin(InboxAskItem::class, 'm', Join::ON, 'm.item = i')
            ->leftJoin('m.ask', 'a')
            ->leftJoin('i.cards', 'linkedCard')
            ->leftJoin('i.documents', 'linkedDocument')
            ->addSelect('m', 'a', 'linkedCard', 'linkedDocument')
            ->andWhere('i.project = :project')
            ->andWhere(\sprintf('EXISTS (SELECT t.id FROM %s t WHERE t.item = i AND t.%s = :target)', $linkClass, $targetField))
            ->setParameter('project', $project)
            ->setParameter('target', $targetId, UuidType::NAME)
            ->orderBy('i.number', 'ASC')
            ->addOrderBy('a.createdAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        $items = [];
        $memberships = [];
        foreach ($rows as $row) {
            if ($row instanceof InboxItem) {
                $items[(string) $row->id] = $row;
            } elseif ($row instanceof InboxAskItem) {
                $memberships[(string) $row->id] = $row;
            }
        }

        return ['items' => array_values($items), 'memberships' => array_values($memberships)];
    }

    /**
     * The open items whose deadline passed, oldest deadline first.
     *
     * @return list<InboxItem>
     */
    public function findPastDefaultsAt(\DateTimeImmutable $now, int $limit): array
    {
        return array_values($this->createQueryBuilder('i')
            ->andWhere('i.defaultsAt IS NOT NULL')
            ->andWhere('i.defaultsAt <= :now')
            ->andWhere('i.state = :open')
            ->setParameter('now', $now)
            ->setParameter('open', InboxItemState::Open)
            ->orderBy('i.defaultsAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult());
    }

    /** @return list<InboxItem> */
    public function findOldestOpen(Project $project, int $limit): array
    {
        return array_values($this->createQueryBuilder('i')
            ->andWhere('i.project = :project')
            ->andWhere('i.state = :open')
            ->setParameter('project', $project)
            ->setParameter('open', InboxItemState::Open)
            ->orderBy('i.number', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult());
    }

    /**
     * Open items that no open ask holds, such as a to-do left open in an ask
     * that already closed.
     *
     * @return list<InboxItem>
     */
    public function findOpenOutsideOpenAsks(Project $project): array
    {
        return array_values($this->createQueryBuilder('i')
            ->andWhere('i.project = :project')
            ->andWhere('i.state = :open')
            ->andWhere('NOT EXISTS (SELECT 1 FROM '.InboxAskItem::class.' l JOIN l.ask a WHERE l.item = i AND a.closedAt IS NULL)')
            ->setParameter('project', $project)
            ->setParameter('open', InboxItemState::Open)
            ->orderBy('i.number', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * The open items that no open ask holds, in every project the user owns, with their projects.
     *
     * @return list<InboxItem>
     */
    public function findOpenOutsideOpenAsksByOwner(User $user): array
    {
        return array_values($this->createQueryBuilder('i')
            ->join('i.project', 'p')
            ->addSelect('p')
            ->andWhere('p.owner = :user')
            ->andWhere('i.state = :open')
            ->andWhere('NOT EXISTS (SELECT 1 FROM '.InboxAskItem::class.' l JOIN l.ask a WHERE l.item = i AND a.closedAt IS NULL)')
            ->setParameter('user', $user)
            ->setParameter('open', InboxItemState::Open)
            ->orderBy('i.number', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * The open notices in every project the user owns.
     *
     * @return list<InboxItem>
     */
    public function findOpenNoticesByOwner(User $user): array
    {
        return array_values($this->createQueryBuilder('i')
            ->join('i.project', 'p')
            ->andWhere('p.owner = :user')
            ->andWhere('i.kind = :notice')
            ->andWhere('i.state = :open')
            ->setParameter('user', $user)
            ->setParameter('notice', InboxItemKind::Notice)
            ->setParameter('open', InboxItemState::Open)
            ->orderBy('i.createdAt', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Copies onto each entity every column that can change, as stored now. A
     * query hydrates no fresh copy of an entity already managed, and refresh()
     * would also reload the readonly columns, which Doctrine refuses.
     *
     * @param list<InboxItem> $items
     */
    public function reloadChangeableColumns(array $items): void
    {
        if ([] === $items) {
            return;
        }

        /** @var list<array{id: Uuid, kind: InboxItemKind, title: string, body: ?string, blocking: bool, options: list<string>, multiple: bool, freeText: bool, state: InboxItemState, selectedOptions: list<int>, closedBy: ?InboxCloser, closeCause: ?InboxCloseCause, note: ?string, dismissible: bool, updatedAt: \DateTimeImmutable, closedAt: ?\DateTimeImmutable}> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('i.id, i.kind, i.title, i.body, i.blocking, i.options, i.multiple, i.freeText, i.state, i.selectedOptions, i.closedBy, i.closeCause, i.note, i.dismissible, i.updatedAt, i.closedAt')
            ->andWhere('i IN (:items)')
            ->setParameter('items', $items)
            ->getQuery()
            ->getArrayResult();

        $byId = [];
        foreach ($rows as $row) {
            $byId[(string) $row['id']] = $row;
        }

        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        foreach ($items as $item) {
            $row = $byId[(string) $item->id] ?? null;
            if (null === $row) {
                continue;
            }
            $item->kind = $row['kind'];
            $item->title = $row['title'];
            $item->body = $row['body'];
            $item->blocking = $row['blocking'];
            $item->options = $row['options'];
            $item->multiple = $row['multiple'];
            $item->freeText = $row['freeText'];
            $item->state = $row['state'];
            $item->selectedOptions = $row['selectedOptions'];
            $item->closedBy = $row['closedBy'];
            $item->closeCause = $row['closeCause'];
            $item->note = $row['note'];
            $item->dismissible = $row['dismissible'];
            $item->updatedAt = $row['updatedAt'];
            $item->closedAt = $row['closedAt'];

            // The snapshot moves with the copy, so a later flush writes no stored value back.
            unset($row['id']);
            foreach ($row as $property => $value) {
                $unitOfWork->setOriginalEntityProperty(spl_object_id($item), $property, $value);
            }
        }
    }

    /**
     * Writes every response column from the entity, changed or not.
     *
     * A flush writes only what differs from the copy Doctrine loaded, so a
     * response cleared on a stale copy would leave another request's answer in place.
     */
    public function writeResponse(InboxItem $item): void
    {
        $this->createQueryBuilder('i')
            ->update()
            ->set('i.state', ':state')
            ->set('i.selectedOptions', ':selectedOptions')
            ->set('i.closedBy', ':closedBy')
            ->set('i.closeCause', ':closeCause')
            ->set('i.note', ':note')
            ->set('i.closedAt', ':closedAt')
            ->set('i.closedApiKeyId', ':closedApiKeyId')
            ->set('i.closedApiKeyName', ':closedApiKeyName')
            ->set('i.updatedAt', ':updatedAt')
            ->andWhere('i.id = :id')
            ->setParameter('state', $item->state->value)
            ->setParameter('selectedOptions', $item->selectedOptions, Types::JSON)
            ->setParameter('closedBy', $item->closedBy?->value)
            ->setParameter('closeCause', $item->closeCause?->value)
            ->setParameter('note', $item->note)
            ->setParameter('closedAt', $item->closedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('closedApiKeyId', $item->closedApiKeyId, UuidType::NAME)
            ->setParameter('closedApiKeyName', $item->closedApiKeyName)
            ->setParameter('updatedAt', $item->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $item->id, UuidType::NAME)
            ->getQuery()
            ->execute();
    }

    /**
     * @param list<Project> $projects
     *
     * @return array<string, int> keyed by project id; a project with no open item is absent
     */
    public function countOpenByProjects(array $projects): array
    {
        if ([] === $projects) {
            return [];
        }

        /** @var list<array{id: mixed, total: mixed}> $rows */
        $rows = $this->createQueryBuilder('i')
            ->select('IDENTITY(i.project) AS id, COUNT(i.id) AS total')
            ->andWhere('i.project IN (:projects)')
            ->andWhere('i.state = :open')
            ->setParameter('projects', $projects)
            ->setParameter('open', InboxItemState::Open)
            ->groupBy('i.project')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['id']] = (int) $row['total'];
        }

        return $counts;
    }

    /** How many rows the open side of the inbox page lists: the open asks, plus the open items that no open ask holds. */
    public function countOpenRowsByProject(Project $project): int
    {
        return $this->countOpenRowsByProjects([$project])[(string) $project->id] ?? 0;
    }

    /**
     * @param list<Project> $projects
     *
     * @return array<string, int> keyed by project id; a project with no open row is absent
     */
    public function countOpenRowsByProjects(array $projects): array
    {
        if ([] === $projects) {
            return [];
        }

        /** @var list<array{project_id: string, total: int|string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT project_id, COUNT(*) AS total FROM ('.self::openRowsSql('IN (:projects)').') open_rows GROUP BY project_id',
            ['projects' => array_map(static fn (Project $project): string => (string) ($project->id ?? throw new \LogicException('Project has no id.')), $projects)],
            ['projects' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        $counts = [];
        foreach ($rows as $row) {
            $counts[Uuid::fromString($row['project_id'])->toRfc4122()] = (int) $row['total'];
        }

        return $counts;
    }

    /** How many open rows the inbox pages list over every project the user owns, in one statement. */
    public function countOpenRowsOfOwner(User $owner): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ('.self::openRowsSql('IN (SELECT id FROM projects WHERE owner_id = :owner)').') open_rows',
            ['owner' => (string) ($owner->id ?? throw new \LogicException('User has no id.'))],
        );
    }

    /** One row for each open ask that holds an item, and one for each open item that no open ask holds. */
    private static function openRowsSql(string $projectScope): string
    {
        return "SELECT a.project_id FROM inbox_asks a
                 WHERE a.project_id {$projectScope} AND a.closed_at IS NULL
                   AND EXISTS (SELECT 1 FROM inbox_ask_items l WHERE l.ask_id = a.id)
                 UNION ALL
                 SELECT i.project_id FROM inbox_items i
                 WHERE i.project_id {$projectScope} AND i.state = 'open'
                   AND NOT EXISTS (SELECT 1 FROM inbox_ask_items l JOIN inbox_asks a ON a.id = l.ask_id WHERE l.item_id = i.id AND a.closed_at IS NULL)";
    }
}
