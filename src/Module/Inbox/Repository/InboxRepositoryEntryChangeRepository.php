<?php

declare(strict_types=1);

namespace App\Module\Inbox\Repository;

use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxRepositoryEntryChange;
use App\Module\Project\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<InboxRepositoryEntryChange> */
class InboxRepositoryEntryChangeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InboxRepositoryEntryChange::class);
    }

    /** @return list<InboxRepositoryEntryChange> */
    public function findOpenForProject(Project $project): array
    {
        return array_values($this->createQueryBuilder('change')
            ->addSelect('item')
            ->join('change.item', 'item')
            ->andWhere('change.project = :project')
            ->andWhere('change.endedAt IS NULL')
            ->setParameter('project', $project)
            ->orderBy('item.number', 'ASC')
            ->getQuery()
            ->getResult());
    }

    public function findOneForItem(InboxItem $item): ?InboxRepositoryEntryChange
    {
        return $this->findOneBy(['item' => $item]);
    }

    /**
     * @param list<InboxItem> $items
     *
     * @return array<string, InboxRepositoryEntryChange> keyed by the RFC 4122 item id
     */
    public function findByItems(array $items): array
    {
        $changes = [];
        foreach ([] === $items ? [] : $this->findBy(['item' => $items]) as $change) {
            $changes[(string) $change->item->id] = $change;
        }

        return $changes;
    }

    /** @return list<string> RFC 4122 ids */
    public function findProjectIdsWithOpenChange(): array
    {
        /** @var list<string> $ids */
        $ids = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT DISTINCT project_id FROM inbox_repository_entry_changes WHERE ended_at IS NULL',
        )->fetchFirstColumn();

        return $ids;
    }
}
