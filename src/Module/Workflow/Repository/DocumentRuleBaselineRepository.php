<?php

declare(strict_types=1);

namespace App\Module\Workflow\Repository;

use App\Module\Workflow\Entity\DocumentRuleBaseline;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DocumentRuleBaseline> */
class DocumentRuleBaselineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentRuleBaseline::class);
    }

    public function findOneByRuleId(string $ruleId): ?DocumentRuleBaseline
    {
        return $this->findOneBy(['ruleId' => $ruleId]);
    }
}
