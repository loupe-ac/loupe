<?php

declare(strict_types=1);

namespace App\Module\Bridge\Repository;

use App\Module\Account\Entity\User;
use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\ValueObject\RepositoryEntryState;
use App\Module\Project\Entity\Project;
use App\Module\Workflow\Contract\FactsPass;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Bridge>
 */
class BridgeRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly FactsPass $factsPass,
    ) {
        parent::__construct($registry, Bridge::class);
    }

    /**
     * Serialises the writers of one bridge of one owner until the transaction
     * ends: two first heartbeats, and a heartbeat against the timeout sweep.
     */
    public function lockForWrite(string $ownerId, Uuid $bridgeId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['bridge:'.$ownerId.':'.$bridgeId->toRfc4122()],
        );
    }

    /**
     * Held by each writer that can give open work a taker, until its transaction ends. The writers of one owner
     * share it, and it blocks lockAvailabilityForExpiry().
     */
    public function lockAvailabilityForWrite(string $ownerId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock_shared(hashtext(?))',
            ['bridge-availability:'.$ownerId],
        );
    }

    /** Keeps each writer of lockAvailabilityForWrite() out until the transaction ends, so a read of "no taker" stays true. */
    public function lockAvailabilityForExpiry(string $ownerId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['bridge-availability:'.$ownerId],
        );
    }

    /** Reloads the bridges of the owner, because a plain read keeps the values of a bridge that is already loaded. */
    public function refreshOfOwner(User $owner): void
    {
        $this->createQueryBuilder('b')
            ->andWhere('b.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * The bridges of the owner as the database holds them now.
     *
     * @return list<Bridge>
     */
    public function findOfOwnerAsStored(User $owner): array
    {
        return array_values($this->createQueryBuilder('b')
            ->andWhere('b.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult());
    }

    /** @return list<string> the ids of the projects for which a bridge reports a waiting repository entry change */
    public function findProjectIdsWithPendingRepositoryEntry(): array
    {
        /** @var list<string> $ids */
        $ids = $this->getEntityManager()->getConnection()->executeQuery(
            <<<'SQL'
                SELECT DISTINCT entry ->> 'projectId'
                FROM bridges, json_array_elements(bridges.repository_entries) AS entry
                WHERE entry ->> 'state' = :pending
                SQL,
            ['pending' => RepositoryEntryState::Pending->value],
        )->fetchFirstColumn();

        return $ids;
    }

    /** @return list<string> the ids of the projects that a bridge with an expired account login follows */
    public function findProjectIdsWithLoginFailingAccount(): array
    {
        /** @var list<string> $ids */
        $ids = $this->getEntityManager()->getConnection()->executeQuery(
            <<<'SQL'
                SELECT DISTINCT followed.id
                FROM bridges, json_array_elements_text(bridges.projects) AS followed(id)
                WHERE EXISTS (
                    SELECT 1 FROM json_array_elements(bridges.accounts) AS account
                    WHERE account ->> 'state' = :failing AND account ->> 'cause' = :login
                )
                SQL,
            ['failing' => 'failing', 'login' => Bridge::ACCOUNT_CAUSE_LOGIN],
        )->fetchFirstColumn();

        return $ids;
    }

    /**
     * The expiry dates are stored in one UTC ATOM form, so their text order is their time order. A row with no date
     * compares as null.
     *
     * @return list<string> the ids of the projects that a bridge follows with an account login that expires by the moment
     */
    public function findProjectIdsWithAccountLoginExpiringBy(\DateTimeImmutable $moment): array
    {
        /** @var list<string> $ids */
        $ids = $this->getEntityManager()->getConnection()->executeQuery(
            <<<'SQL'
                SELECT DISTINCT followed.id
                FROM bridges, json_array_elements_text(bridges.projects) AS followed(id)
                WHERE EXISTS (
                    SELECT 1 FROM json_array_elements(bridges.accounts) AS account
                    WHERE (account ->> 'loginExpiresAt') COLLATE "C" <= :moment
                )
                SQL,
            ['moment' => $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM)],
        )->fetchFirstColumn();

        return $ids;
    }

    /**
     * The bridges that follow the project, as the database holds them now. A caller can have them loaded from before
     * the heartbeat that it answers.
     *
     * @return array<string, Bridge> by RFC 4122 bridge id
     */
    public function findFollowingProjectAsStored(Project $project): array
    {
        $projectId = $project->requireId()->toRfc4122();
        $followers = [];
        foreach ($this->findOfOwnerAsStored($project->owner) as $bridge) {
            if (\in_array($projectId, $bridge->projects, true)) {
                $followers[$bridge->id->toRfc4122()] = $bridge;
            }
        }

        return $followers;
    }

    /** Serialises the name claims of one owner's bridges until the transaction ends. */
    public function lockNamesForWrite(string $ownerId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['bridge-name:'.$ownerId],
        );
    }

    public function isNameHeldByOther(User $owner, Uuid $bridgeId, string $name): bool
    {
        return null !== $this->createQueryBuilder('b')
            ->select('1')
            ->andWhere('b.owner = :owner')
            ->andWhere('b.id != :bridgeId')
            ->andWhere('b.name = :name')
            ->setParameter('owner', $owner)
            ->setParameter('bridgeId', $bridgeId, UuidType::NAME)
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneByOwnerAndId(User $owner, Uuid $id): ?Bridge
    {
        return $this->findOneBy(['owner' => $owner, 'id' => $id]);
    }

    /** The bridge of the project owner, and only while it follows the project. */
    public function findOneFollowingProject(string $projectId, string $bridgeId): ?Bridge
    {
        if (!Uuid::isValid($projectId) || !Uuid::isValid($bridgeId)) {
            return null;
        }

        $bridge = $this->createQueryBuilder('b')
            ->innerJoin(Project::class, 'p', Join::ON, 'p.owner = b.owner')
            ->andWhere('p.id = :projectId')
            ->andWhere('b.id = :bridgeId')
            ->setParameter('projectId', Uuid::fromString($projectId), UuidType::NAME)
            ->setParameter('bridgeId', Uuid::fromString($bridgeId), UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();

        return $bridge instanceof Bridge && \in_array(Uuid::fromString($projectId)->toRfc4122(), $bridge->projects, true) ? $bridge : null;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<Bridge>
     */
    public function findByOwnerAndIds(User $owner, array $ids): array
    {
        return $this->findBy(['owner' => $owner, 'id' => $ids]);
    }

    /**
     * The bridges of the project owner that follow the project.
     *
     * @return list<Bridge>
     */
    public function findFollowingProject(Project $project): array
    {
        $projectId = ($project->id ?? throw new \LogicException('A persisted project has an id.'))->toRfc4122();

        return $this->factsPass->remember('bridges-following-project:'.$projectId, fn (): array => array_values(array_filter(
            $this->findBy(['owner' => $project->owner]),
            static fn (Bridge $bridge): bool => \in_array($projectId, $bridge->projects, true),
        )));
    }

    /**
     * The bridges whose last heartbeat came in the window.
     *
     * @return list<Bridge>
     */
    public function findLastSeenBetween(\DateTimeImmutable $from, \DateTimeImmutable $before): array
    {
        return $this->createQueryBuilder('b')
            ->andWhere('b.lastSeenAt >= :from')
            ->andWhere('b.lastSeenAt < :before')
            ->setParameter('from', $from)
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();
    }

    /** The last heartbeat of a bridge, or null when no bridge has this id. */
    public function findLastSeenAt(Uuid $bridgeId): ?\DateTimeImmutable
    {
        $seenAt = $this->createQueryBuilder('b')
            ->select('b.lastSeenAt')
            ->andWhere('b.id = :id')
            ->setParameter('id', $bridgeId, UuidType::NAME)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $seenAt['lastSeenAt'] ?? null;
    }

    /** @return list<Bridge> */
    public function findByOwner(User $owner): array
    {
        return $this->factsPass->remember('bridges-of-owner:'.$owner->id, fn (): array => $this->findBy(['owner' => $owner], ['lastSeenAt' => 'DESC']));
    }

    /**
     * Every bridge of the owner in a stable order, for a list that walks by cursor.
     *
     * @return list<Bridge>
     */
    public function findByOwnerOrderedById(User $owner): array
    {
        return $this->findBy(['owner' => $owner], ['id' => 'ASC']);
    }
}
