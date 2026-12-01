<?php

declare(strict_types=1);

namespace App\Module\Workflow\Entity;

use App\Module\Project\Entity\Project;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\VerdictReplacement;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * What the engine remembers about one rule for one subject: a card rule of the template on a card, or a document
 * rule of the app on a document. A row names exactly one of the two, which a check constraint of the table holds.
 */
#[ORM\Entity(repositoryClass: WorkflowRuleStateRepository::class)]
#[ORM\Index(name: 'idx_workflow_rule_states_due_at', columns: ['due_at'])]
#[ORM\Index(name: 'idx_workflow_rule_states_document_due_at', columns: ['document_due_at'])]
#[ORM\Table(name: 'workflow_rule_states')]
#[ORM\UniqueConstraint(name: 'uniq_workflow_rule_states_card_rule', columns: ['card_id', 'rule_id'])]
#[ORM\UniqueConstraint(name: 'uniq_workflow_rule_states_document_rule', columns: ['document_id', 'rule_id'])]
class WorkflowRuleState
{
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\Id]
    public private(set) ?Uuid $id = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $truth = false;

    #[ORM\Column(options: ['default' => 0])]
    public int $attempts = 0;

    /** The requests the rule fired while it applied to the card. */
    #[ORM\Column(options: ['default' => 0])]
    public int $fires = 0;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $fingerprint = null;

    /** The time a retry of a card rule is due. Null on a document row. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $dueAt = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $lastRefusal = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastRefusalAt = null;

    /** The fingerprint of the last failed `before` command that the rule saw. Null when the last refusal was no setup failure. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $lastSetupFailure = null;

    /** The Forge pull request the rule acted on while it was true. No foreign key, as the row may go. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    public ?Uuid $subjectPullRequestId = null;

    /** The work request the rule opened last, which the engine reads when it settles. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    public ?Uuid $workRequestId = null;

    /**
     * The condition parts that held when the rule opened its live request. Null when no value was saved.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $causesAtOpen = null;

    /** True while the engine has started the recovery of the current escalation. */
    #[ORM\Column(name: 'repaired', options: ['default' => false])]
    public bool $recovered = false;

    /** The inbox item of the ask the rule opened and the engine has not withdrawn. No foreign key, as the item may go. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    public ?Uuid $askItemId = null;

    /** The resumed worker run that answered the last stop of the rule. No foreign key, as the run may go. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    public ?Uuid $answeringRunId = null;

    /** When the rule began to wait on an open blocker alone. Null while another condition keeps the rule false, or the rule is true. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $heldByBlockerSince = null;

    /** When the engine first held the rule's request because the project holds its new work. Null once the rule asks again or no longer holds. */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $heldByWorkHoldSince = null;

    /** The document of a document rule. Null on a card row. No foreign key, as the document may go. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    public ?Uuid $documentId = null;

    /**
     * The time a document rule opens its next request. Never $dueAt, because the previous image reads that column
     * as the due card of any row, and a rollback runs that image.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $documentDueAt = null;

    /** The review that the run of a document rule serves. */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    public ?Uuid $servedReviewId = null;

    /** The version that the run of a document rule wrote, which the write guard stores. */
    #[ORM\Column(nullable: true)]
    public ?int $answeredVersion = null;

    /** Where a document rule stands. Null on a card row. */
    #[ORM\Column(length: 20, nullable: true, enumType: DocumentRuleOutcome::class)]
    public ?DocumentRuleOutcome $outcome = null;

    /** The code of a failed document run. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $reason = null;

    /** What replaced the verdict of a stopped document run. */
    #[ORM\Column(length: 20, nullable: true, enumType: VerdictReplacement::class)]
    public ?VerdictReplacement $stopCause = null;

    public function __construct(
        /** No foreign key, as the card may go. A Board listener deletes the row through WorkflowRowCleanup. Null on a document row. */
        #[ORM\Column(type: UuidType::NAME, nullable: true)]
        public ?Uuid $cardId,

        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[ORM\ManyToOne(targetEntity: Project::class)]
        public readonly Project $project,

        #[ORM\Column(length: 100)]
        public readonly string $ruleId,

        #[ORM\Column]
        public \DateTimeImmutable $updatedAt = new \DateTimeImmutable(),
    ) {
    }

    public static function forDocument(Uuid $documentId, Project $project, string $ruleId, \DateTimeImmutable $now = new \DateTimeImmutable()): self
    {
        $state = new self(null, $project, $ruleId, $now);
        $state->documentId = $documentId;

        return $state;
    }

    /** Forgets the rule, for a card whose slot the rule does not apply to. The fingerprint stays. The caller withdraws the ask first. */
    public function reset(): void
    {
        $this->truth = false;
        $this->attempts = 0;
        $this->fires = 0;
        $this->dueAt = null;
        $this->lastRefusal = null;
        $this->lastRefusalAt = null;
        $this->lastSetupFailure = null;
        $this->subjectPullRequestId = null;
        $this->workRequestId = null;
        $this->causesAtOpen = null;
        $this->recovered = false;
        $this->askItemId = null;
        $this->answeringRunId = null;
        $this->heldByBlockerSince = null;
        $this->heldByWorkHoldSince = null;
    }
}
