<?php

declare(strict_types=1);

namespace App\Module\Workflow\Entity;

use App\Module\Workflow\Repository\DocumentRuleBaselineRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * The time from which one document rule acts, for the whole instance. The migration that ships a rule writes its row,
 * so a rule with no row acts on no verdict.
 */
#[ORM\Entity(repositoryClass: DocumentRuleBaselineRepository::class)]
#[ORM\Table(name: 'document_rule_baselines')]
#[ORM\UniqueConstraint(name: 'uniq_document_rule_baselines_rule', columns: ['rule_id'])]
class DocumentRuleBaseline
{
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\Id]
    public private(set) ?Uuid $id = null;

    /** When the activation pass ran. Null until it has. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $activatedAt = null;

    public function __construct(
        #[ORM\Column(length: 100)]
        public readonly string $ruleId,

        /** A verdict that is older starts no run. */
        #[ORM\Column]
        public readonly \DateTimeImmutable $baselineAt,
    ) {
    }
}
