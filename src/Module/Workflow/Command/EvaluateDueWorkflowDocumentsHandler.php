<?php

declare(strict_types=1);

namespace App\Module\Workflow\Command;

use App\Module\Workflow\Contract\ChangesRequestedSince;
use App\Module\Workflow\Contract\DocumentEvaluations;
use App\Module\Workflow\Repository\DocumentRuleBaselineRepository;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use App\Module\Workflow\Template\AppRules;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Uid\Uuid;

/**
 * The first run of a new image evaluates each verdict that came since the baseline of a rule, which also covers
 * a verdict that the old image saved after the migration. Answers how many documents it asked to evaluate.
 */
final readonly class EvaluateDueWorkflowDocumentsHandler
{
    public const int BATCH = 500;

    /** @param iterable<ChangesRequestedSince> $changesRequested */
    public function __construct(
        private WorkflowRuleStateRepository $workflowRuleStates,
        private DocumentRuleBaselineRepository $documentRuleBaselines,
        private AppRules $appRules,
        private DocumentEvaluations $evaluations,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private LoggerInterface $logger,

        #[AutowireIterator(ChangesRequestedSince::TAG)]
        private iterable $changesRequested,
    ) {
    }

    public function __invoke(EvaluateDueWorkflowDocumentsCommand $command): int
    {
        if (!$this->evaluations->isOn()) {
            return 0;
        }
        $now = $this->clock->now();
        $due = $this->workflowRuleStates->findDueDocumentIds($now, self::BATCH);
        $this->evaluations->forDocuments($due);
        $queued = \count($due);

        $sources = [...$this->changesRequested];
        // With no source, a pass would mark the rule as activated and evaluate nothing.
        if ([] === $sources) {
            return $queued;
        }
        foreach ($this->appRules->documentRules() as $rule) {
            $baseline = $this->documentRuleBaselines->findOneByRuleId($rule->id);
            if (null === $baseline || null !== $baseline->activatedAt) {
                continue;
            }
            // One transaction, so the stamp commits only with the messages it stands for.
            $activated = $this->em->wrapInTransaction(function () use ($sources, $baseline, $now): int {
                $documentIds = array_merge(...array_map(static fn (ChangesRequestedSince $source): array => $source->documentIds($baseline->baselineAt), $sources));
                $this->evaluations->forDocuments($documentIds);
                $baseline->activatedAt = $now;
                $this->em->flush();

                return \count(array_unique(array_map(static fn (Uuid $id): string => $id->toRfc4122(), $documentIds)));
            });
            $this->logger->info('workflow.document_rule_activated', ['ruleId' => $rule->id, 'documents' => $activated]);
            $queued += $activated;
        }

        return $queued;
    }
}
