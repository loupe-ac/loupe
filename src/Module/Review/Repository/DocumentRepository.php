<?php

declare(strict_types=1);

namespace App\Module\Review\Repository;

use App\Doctrine\SearchQuery;
use App\Doctrine\SubstringSearch;
use App\Module\Account\Entity\User;
use App\Module\Project\Entity\Project;
use App\Module\Review\Entity\Document;
use App\Module\Review\Entity\DocumentStatus;
use App\Module\Review\Entity\Series;
use App\Module\Review\Entity\Tag;
use App\Module\Review\View\DocumentPageOrder;
use App\Module\Review\View\DocumentPageQuery;
use App\Module\Review\View\DocumentPageRow;
use App\Module\Review\View\DocumentPosition;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Document>
 */
class DocumentRepository extends ServiceEntityRepository
{
    /**
     * Blocks another verdict lock and a FOR UPDATE lock, and waits for neither a key share nor
     * a plain update. An outbox insert holds a key share on the project row, and a verdict may
     * run inside the workflow engine pass that wrote it.
     */
    public const string VERDICT_LOCK = 'FOR NO KEY UPDATE';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Document::class);
    }

    /** Locks the project row and then the document row, in the order every verdict writer takes them. */
    public function lockForVerdict(Document $document): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeQuery('SELECT id FROM projects WHERE id = ? '.self::VERDICT_LOCK, [(string) $document->project->id]);
        $connection->executeQuery('SELECT id FROM documents WHERE id = ? '.self::VERDICT_LOCK, [(string) $document->id]);
    }

    /**
     * The order of lockForVerdict(), with FOR UPDATE on the document row. A revision can change the series place,
     * which a unique index covers, so a weaker lock would be raised during the write.
     */
    public function lockForRevision(Document $document): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $connection->executeQuery('SELECT id FROM projects WHERE id = ? '.self::VERDICT_LOCK, [(string) $document->project->id]);
        $connection->executeQuery('SELECT id FROM documents WHERE id = ? FOR UPDATE', [(string) $document->id]);
    }

    /** @return list<Document> */
    public function findByProject(Project $project): array
    {
        return $this->findBy(['project' => $project], ['createdAt' => 'DESC']);
    }

    /** How many documents the series holds, archived ones included. */
    public function countBySeries(Series $series): int
    {
        return $this->count(['series' => $series]);
    }

    /** The document already at this place in this series, if any. */
    public function findOneInSeriesAt(Series $series, int $ordinal): ?Document
    {
        return $this->findOneBy(['series' => $series, 'seriesOrdinal' => $ordinal]);
    }

    /**
     * Archived documents are excluded unless asked for: they stay reachable at
     * their own URL, but a list is the one place they are meant to leave.
     *
     * The filter arguments are optional because the MCP document_list tool shares
     * this method and exposes none of them.
     *
     * @param string|null $tagName    already normalised by {@see Tag::normalizeName()}
     * @param string|null $seriesName already normalised by {@see Series::normalizeName()}
     *
     * @return Paginator<Document>
     */
    public function findPaginatedByProject(
        Project $project,
        int $page,
        int $perPage,
        bool $includeArchived = false,
        ?string $search = null,
        ?DocumentStatus $status = null,
        ?string $tagName = null,
        ?string $seriesName = null,
    ): Paginator {
        $qb = $this->createQueryBuilder('d')
            // A to-one join, so it multiplies no rows and spares the list and
            // the MCP tool a query per document.
            ->leftJoin('d.series', 'documentSeries')
            ->addSelect('documentSeries')
            ->andWhere('d.project = :project')
            ->setParameter('project', $project)
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        $searchQuery = $this->applyListFilters($qb, $includeArchived, $search, $status, $tagName, $seriesName);

        // One series is an ordered set, so its own numbering outranks both
        // recency and the title match once the reader has asked for it.
        if (null !== $seriesName) {
            $qb->orderBy('d.seriesOrdinal', 'ASC');
        } elseif (null !== $searchQuery) {
            SubstringSearch::addTitleFirst($qb, 'd', 'title', $searchQuery);
            $qb->addOrderBy('d.createdAt', 'DESC');
        } else {
            $qb->orderBy('d.createdAt', 'DESC');
        }

        // created_at is TIMESTAMP(0) so same-second rows tie, and ranks tie far
        // more often still; without a unique tiebreak, offset pages can repeat or
        // skip a document.
        $qb->addOrderBy('d.id', 'DESC');

        return new Paginator($qb->getQuery());
    }

    /**
     * Narrows a list query to the filters of the documents list.
     *
     * @return SearchQuery|null the parsed search, which the order of a list reads
     */
    private function applyListFilters(
        QueryBuilder $qb,
        bool $includeArchived,
        ?string $search,
        ?DocumentStatus $status,
        ?string $tagName,
        ?string $seriesName,
    ): ?SearchQuery {
        if (!$includeArchived) {
            $qb->andWhere('d.archivedAt IS NULL');
        }

        // A plain WHERE: the status is a column on this table, not a relation.
        if (null !== $status) {
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }

        if (null !== $tagName) {
            $qb->innerJoin('d.tags', 'filterTag')
                ->andWhere('filterTag.name = :tagName')
                ->setParameter('tagName', $tagName);
        }

        if (null !== $seriesName) {
            $qb->innerJoin('d.series', 'filterSeries')
                ->andWhere('filterSeries.normalizedName = :seriesName')
                ->setParameter('seriesName', $seriesName);
        }

        $searchQuery = null === $search ? null : SearchQuery::parse($search);
        if (null !== $searchQuery) {
            SubstringSearch::andMatches($qb, 'd', ['title', 'searchText'], $searchQuery);
        }

        return $searchQuery;
    }

    /**
     * The documents of a project that the filters keep, out of the named ids.
     * A document that an update moved out of the filters is not in the answer.
     *
     * @param list<string> $ids
     *
     * @return list<Document>
     */
    public function findMatchingByIds(
        Project $project,
        array $ids,
        bool $includeArchived,
        ?string $search,
        ?DocumentStatus $status,
        ?string $tagName,
        ?string $seriesName,
    ): array {
        if ([] === $ids) {
            return [];
        }

        $qb = $this->createQueryBuilder('d')
            ->leftJoin('d.series', 'documentSeries')
            ->addSelect('documentSeries')
            ->andWhere('d.project = :project')
            ->andWhere('d.id IN (:ids)')
            ->setParameter('project', $project)
            ->setParameter('ids', $ids);
        $this->applyListFilters($qb, $includeArchived, $search, $status, $tagName, $seriesName);

        return $qb->getQuery()->getResult();
    }

    /** The newest document of a project, in the order that the count of new documents reads. */
    public function findNewestPosition(Project $project): ?DocumentPosition
    {
        $document = $this->createQueryBuilder('d')
            ->andWhere('d.project = :project')
            ->setParameter('project', $project)
            ->orderBy('d.createdAt', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $document instanceof Document ? DocumentPosition::of(new DocumentPageRow($document)) : null;
    }

    /**
     * How many documents that the filters keep sort after the cursor,
     * not counting the named ids. The list sorts new documents to its front.
     *
     * @param list<string> $excludedIds
     */
    public function countMatchingCreatedSince(
        Project $project,
        \DateTimeImmutable $since,
        ?Uuid $sinceId,
        array $excludedIds,
        bool $includeArchived,
        ?string $search,
        ?DocumentStatus $status,
        ?string $tagName,
        ?string $seriesName,
    ): int {
        $qb = $this->createQueryBuilder('d')
            ->select('COUNT(DISTINCT d.id)')
            ->andWhere('d.project = :project')
            ->setParameter('project', $project)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
        if (null === $sinceId) {
            $qb->andWhere('d.createdAt > :since');
        } else {
            $qb->andWhere('(d.createdAt > :since OR (d.createdAt = :since AND d.id > :sinceId))')
                ->setParameter('sinceId', $sinceId, UuidType::NAME);
        }
        if ([] !== $excludedIds) {
            $qb->andWhere('d.id NOT IN (:excluded)')->setParameter('excluded', $excludedIds);
        }
        $this->applyListFilters($qb, $includeArchived, $search, $status, $tagName, $seriesName);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * The ids of the documents the filters keep, or null when more than $limit match.
     *
     * @return list<string>|null
     */
    public function findMatchingIds(
        Project $project,
        int $limit,
        bool $includeArchived,
        ?string $search,
        ?DocumentStatus $status,
        ?string $tagName,
        ?string $seriesName,
    ): ?array {
        $qb = $this->createQueryBuilder('d')
            ->select('DISTINCT d.id AS id')
            ->andWhere('d.project = :project')
            ->setParameter('project', $project)
            ->setMaxResults($limit + 1);
        $this->applyListFilters($qb, $includeArchived, $search, $status, $tagName, $seriesName);

        $ids = array_values(array_map(static fn (array $row): string => strtolower((string) $row['id']), $qb->getQuery()->getArrayResult()));

        return \count($ids) > $limit ? null : $ids;
    }

    /** How many documents the filters keep, the whole list across its pages. */
    public function countMatching(
        Project $project,
        bool $includeArchived,
        ?string $search,
        ?DocumentStatus $status,
        ?string $tagName,
        ?string $seriesName,
    ): int {
        $qb = $this->createQueryBuilder('d')
            ->select('COUNT(DISTINCT d.id)')
            ->andWhere('d.project = :project')
            ->setParameter('project', $project);
        $this->applyListFilters($qb, $includeArchived, $search, $status, $tagName, $seriesName);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * One keyset page of a project's documents. Every order ends in the id, so rows that share
     * a creation second (the column holds whole seconds) walk in a fixed order. The page starts
     * after $after when one is given.
     *
     * @return list<DocumentPageRow>
     */
    public function findPageByProject(Project $project, DocumentPageQuery $query, int $limit, ?DocumentPosition $after): array
    {
        $order = $query->order;
        $descending = DocumentPageOrder::Newest === $order;
        $direction = $descending ? 'DESC' : 'ASC';
        $operator = $descending ? '<' : '>';

        $qb = $this->createQueryBuilder('d')
            ->leftJoin('d.series', 'documentSeries')
            ->addSelect('documentSeries')
            ->andWhere('d.project = :project')
            ->setParameter('project', $project)
            ->setMaxResults($limit);

        if (!$query->includeArchived) {
            $qb->andWhere('d.archivedAt IS NULL');
        }
        if (null !== $query->status) {
            $qb->andWhere('d.status = :status')->setParameter('status', $query->status);
        }
        if (null !== $query->tagName) {
            $qb->innerJoin('d.tags', 'filterTag')
                ->andWhere('filterTag.name = :tagName')
                ->setParameter('tagName', $query->tagName);
        }
        if (null !== $query->seriesName) {
            $qb->innerJoin('d.series', 'filterSeries')
                ->andWhere('filterSeries.normalizedName = :seriesName')
                ->setParameter('seriesName', $query->seriesName);
        }

        $searchQuery = null === $query->search ? null : SearchQuery::parse($query->search);
        if (null !== $searchQuery) {
            SubstringSearch::andMatches($qb, 'd', ['title', 'searchText'], $searchQuery);
        }
        $hit = DocumentPageOrder::Relevance === $order && null !== $searchQuery ? SubstringSearch::titleHit('d', 'title', $searchQuery) : null;

        if (DocumentPageOrder::Series === $order) {
            $qb->orderBy('d.seriesOrdinal', 'ASC')->addOrderBy('d.id', 'ASC');
            if (null !== $after) {
                $qb->andWhere('(d.seriesOrdinal > :afterOrdinal OR (d.seriesOrdinal = :afterOrdinal AND d.id > :afterId))')
                    ->setParameter('afterOrdinal', $after->ordinal)
                    ->setParameter('afterId', $after->id, UuidType::NAME);
            }
        } elseif (null !== $hit) {
            $qb->addSelect('('.$hit.') AS titleHit')
                ->orderBy('titleHit', 'DESC')
                ->addOrderBy('d.createdAt', 'ASC')
                ->addOrderBy('d.id', 'ASC');
            if (null !== $after) {
                $qb->andWhere(\sprintf('(%1$s < :afterHit OR (%1$s = :afterHit AND (d.createdAt > :afterAt OR (d.createdAt = :afterAt AND d.id > :afterId))))', $hit))
                    ->setParameter('afterHit', $after->titleHit)
                    ->setParameter('afterAt', $after->createdAt, Types::DATETIME_IMMUTABLE)
                    ->setParameter('afterId', $after->id, UuidType::NAME);
            }
        } else {
            $qb->orderBy('d.createdAt', $direction)->addOrderBy('d.id', $direction);
            if (null !== $after) {
                $qb->andWhere(\sprintf('(d.createdAt %1$s :afterAt OR (d.createdAt = :afterAt AND d.id %1$s :afterId))', $operator))
                    ->setParameter('afterAt', $after->createdAt, Types::DATETIME_IMMUTABLE)
                    ->setParameter('afterId', $after->id, UuidType::NAME);
            }
        }

        $rows = [];
        foreach ($qb->getQuery()->getResult() as $row) {
            $rows[] = $row instanceof Document
                ? new DocumentPageRow($row)
                : new DocumentPageRow($row[0], (int) $row['titleHit']);
        }

        return $rows;
    }

    /**
     * Hydrates the tag collections of a page of documents in one query, so
     * rendering the list does not fire one per row. Nothing is returned: the
     * collections are populated on the Document instances the caller already has.
     *
     * @param list<Document> $documents
     */
    public function preloadTags(array $documents): void
    {
        $this->preloadCollection($documents, 'tags');
    }

    /**
     * The same, for versions. Wanted by the data export, which reads every
     * version of every document the user owns.
     *
     * @param list<Document> $documents
     */
    public function preloadVersions(array $documents): void
    {
        $this->preloadCollection($documents, 'versions');
    }

    /**
     * The same, for outgoing references. Wanted by the data export, which reads
     * every document's references while assembling its row.
     *
     * @param list<Document> $documents
     */
    public function preloadReferences(array $documents): void
    {
        $this->preloadCollection($documents, 'references');
    }

    /**
     * The same, for the documents that point at each one.
     *
     * @param list<Document> $documents
     */
    public function preloadReferencedBy(array $documents): void
    {
        $this->preloadCollection($documents, 'referencedBy');
    }

    /**
     * Kept to one query per association rather than one fetch-join carrying all
     * of them: joining several collections at once multiplies their rows
     * together, so a document with 3 versions and 4 tags would hydrate from 12.
     *
     * @param list<Document>                                $documents
     * @param 'referencedBy'|'references'|'tags'|'versions' $association
     */
    private function preloadCollection(array $documents, string $association): void
    {
        if ([] === $documents) {
            return;
        }

        $this->createQueryBuilder('d')
            ->addSelect('c')
            ->leftJoin('d.'.$association, 'c')
            ->andWhere('d IN (:documents)')
            ->setParameter('documents', $documents)
            ->getQuery()
            ->getResult();
    }

    /**
     * The project and the series are fetch-joined because DocumentExporter
     * reads `$document->project->name` and `$document->series->name` per row: as
     * ManyToOne associations they are proxies, so without this the first read of
     * each distinct one costs its own SELECT.
     *
     * @return list<Document>
     */
    public function findByOwner(User $owner): array
    {
        /** @var list<Document> $documents */
        $documents = $this->createQueryBuilder('d')
            ->addSelect('p')
            ->addSelect('s')
            ->join('d.project', 'p')
            ->leftJoin('d.series', 's')
            ->andWhere('d.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('d.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $documents;
    }

    /**
     * How many documents of the project wait in one of the statuses. Archived
     * ones are left out, because a count that disagrees with the rows under it
     * reads as a bug. Anything that must account for every document that exists
     * (an export, a quota) counts its own way rather than calling this.
     *
     * @param list<DocumentStatus> $statuses
     */
    public function countByProjectAndStatuses(Project $project, array $statuses): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.project = :project')
            ->andWhere('d.archivedAt IS NULL')
            ->andWhere('d.status IN (:statuses)')
            ->setParameter('project', $project)
            ->setParameter('statuses', array_map(static fn (DocumentStatus $status): string => $status->value, $statuses))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * How many documents each project holds that are not archived, for several projects in one query —
     * the shell's project switcher lists every project on every page, so the
     * per-project form would be an N+1 on all of them.
     *
     * @param list<Project> $projects
     *
     * @return array<string, int> project id => count, projects with none omitted
     */
    public function countActiveByProjects(array $projects): array
    {
        if ([] === $projects) {
            return [];
        }

        /** @var list<array{id: mixed, total: mixed}> $rows */
        $rows = $this->createQueryBuilder('d')
            ->select('IDENTITY(d.project) AS id, COUNT(d.id) AS total')
            ->andWhere('d.project IN (:projects)')
            ->andWhere('d.archivedAt IS NULL')
            ->setParameter('projects', $projects)
            ->groupBy('d.project')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['id']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Reads the stored archive state back, past the loaded entity.
     *
     * A caller holding a row lock needs to see what a racing transaction
     * committed, and `Document` cannot be refreshed — Doctrine refuses to
     * rewrite its readonly `$createdAt` — so the two columns are selected on
     * their own instead.
     *
     * @return array{archivedAt: ?\DateTimeImmutable, archiveReason: ?string}
     */
    public function archiveStateOf(Document $document): array
    {
        /** @var array{archivedAt: ?\DateTimeImmutable, archiveReason: ?string} $state */
        $state = $this->createQueryBuilder('d')
            ->select('d.archivedAt', 'd.archiveReason')
            ->andWhere('d = :document')
            ->setParameter('document', $document)
            ->getQuery()
            ->getSingleResult();

        return $state;
    }

    /**
     * Reads the stored status and archive time back, past the loaded entity,
     * for the same reason as archiveStateOf().
     *
     * @return array{status: DocumentStatus, archivedAt: ?\DateTimeImmutable}
     */
    public function publishStateOf(Document $document): array
    {
        /** @var array{status: DocumentStatus, archivedAt: ?\DateTimeImmutable} $state */
        $state = $this->createQueryBuilder('d')
            ->select('d.status', 'd.archivedAt')
            ->andWhere('d = :document')
            ->setParameter('document', $document)
            ->getQuery()
            ->getSingleResult();

        return $state;
    }

    /**
     * Route-binding lookup: both ids arrive as raw strings from the router
     * (EntityValueResolver expr variables are never entities).
     */
    public function findOneByIdAndProjectId(string $id, string $projectId): ?Document
    {
        try {
            return $this->findOneBy(['id' => Uuid::fromString($id), 'project' => Uuid::fromString($projectId)]);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function findForUpdate(Document $document, Project $project): ?Document
    {
        return $this->createQueryBuilder('document')
            ->andWhere('document = :document')
            ->andWhere('document.project = :project')
            ->setParameter('document', $document)
            ->setParameter('project', $project)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }
}
