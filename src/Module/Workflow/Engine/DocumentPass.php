<?php

declare(strict_types=1);

namespace App\Module\Workflow\Engine;

use App\Module\Project\Entity\Project;
use App\Module\Project\Repository\ProjectRepository;
use App\Module\Workflow\Contract\ActionOutcomeKind;
use App\Module\Workflow\Contract\CoversDocument;
use App\Module\Workflow\Contract\DocumentDirectory;
use App\Module\Workflow\Contract\DocumentRevisionFailed;
use App\Module\Workflow\Contract\DocumentRevisionFinished;
use App\Module\Workflow\Contract\DocumentRuleOutcome;
use App\Module\Workflow\Contract\DocumentSnapshot;
use App\Module\Workflow\Contract\DocumentVerdict;
use App\Module\Workflow\Contract\DocumentVerdictLog;
use App\Module\Workflow\Contract\Facts;
use App\Module\Workflow\Contract\SubjectWorkOpener;
use App\Module\Workflow\Contract\UnreadableKind;
use App\Module\Workflow\Contract\VerdictReplacement;
use App\Module\Workflow\Contract\WithdrawKind;
use App\Module\Workflow\Contract\WorkLedger;
use App\Module\Workflow\Contract\WorkState;
use App\Module\Workflow\Entity\WorkflowRuleState;
use App\Module\Workflow\Expression\ConditionLeaf;
use App\Module\Workflow\Repository\DocumentRuleBaselineRepository;
use App\Module\Workflow\Repository\WorkflowRuleStateRepository;
use App\Module\Workflow\Service\DocumentFactsReader;
use App\Module\Workflow\Service\WorkflowAutomation;
use App\Module\Workflow\Template\AppRules;
use App\Module\Workflow\Template\DocumentRule;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Runs the document rules of the app on one document. Each rule keeps one state row for the document, and
 * the row serves one verdict at a time. A document has no card pause, marker, wait or ask.
 *
 * The pass holds the project row lock and then the document row lock until it commits, as a verdict writer does.
 * It never takes FOR UPDATE on the project row, which would deadlock against a claim or a settle: both lock a
 * work request and then take a key share on the project, and this pass withdraws requests while it holds its locks.
 */
final readonly class DocumentPass
{
    private const string NO_VERSION = 'no-version';
    private const string REQUEST_MISSING = 'request-missing';

    /** The wait before the pass opens again when another live request of the kind blocked the open. */
    private const string BLOCKED_OPEN_RETRY = '+1 minute';

    /** @var \ArrayObject<string, bool> the documents whose pass runs now, and whether a nested call asked for another one */
    private \ArrayObject $running;

    public function __construct(
        private EntityManagerInterface $em,
        private DocumentDirectory $documents,
        private ProjectRepository $projects,
        private AppRules $appRules,
        private DocumentFactsReader $documentFacts,
        private WorkflowRuleStateRepository $workflowRuleStates,
        private DocumentRuleBaselineRepository $documentRuleBaselines,
        private WorkLedger $ledger,
        private SubjectWorkOpener $opener,
        private WorkflowAutomation $automation,
        private EventDispatcherInterface $events,
        private LoggerInterface $logger,
    ) {
        /** @var \ArrayObject<string, bool> $running */
        $running = new \ArrayObject();
        $this->running = $running;
    }

    /**
     * An open and a withdrawal announce inside the pass, and a sync transport then runs the evaluation they ask for
     * inside it. That call only asks for one more pass, which runs after this one commits.
     */
    public function evaluate(Uuid $documentId, \DateTimeImmutable $now): void
    {
        $key = $documentId->toRfc4122();
        if ($this->running->offsetExists($key)) {
            $this->running[$key] = true;

            return;
        }

        $this->running[$key] = false;
        try {
            $this->evaluateOnce($documentId, $now);
            $again = $this->running[$key];
        } finally {
            unset($this->running[$key]);
        }
        if ($again) {
            $this->evaluate($documentId, $now);
        }
    }

    private function evaluateOnce(Uuid $documentId, \DateTimeImmutable $now): void
    {
        [$ended, $unreadable] = $this->em->wrapInTransaction(fn (): array => $this->evaluateLocked($documentId, $now));
        foreach ($ended as $event) {
            $this->events->dispatch($event);
        }
        // After the commit and the events, so a run that is done stays done.
        if (null !== $unreadable) {
            throw $unreadable;
        }
    }

    /** @return array{list<DocumentRevisionFinished|DocumentRevisionFailed>, ?DocumentFactsUnreadable} */
    private function evaluateLocked(Uuid $documentId, \DateTimeImmutable $now): array
    {
        $snapshot = $this->documents->lock($documentId);
        $states = $this->workflowRuleStates->findForDocument($documentId);
        if (null === $snapshot) {
            foreach ($states as $state) {
                $this->withdraw($state);
            }
            $this->workflowRuleStates->deleteForDocuments([$documentId]);

            return [[], null];
        }

        $rules = array_column(array_map(static fn (DocumentRule $rule): array => [$rule->id, $rule], $this->appRules->documentRules()), 1, 0);
        foreach (array_diff_key($states, $rules) as $state) {
            if (\in_array($state->outcome, [DocumentRuleOutcome::Live, DocumentRuleOutcome::Held], true)) {
                $this->withdraw($state);
                $this->close($state, DocumentRuleOutcome::Ended, $now);
            }
        }

        $ended = [];
        $unreadable = null;
        if ([] !== $rules) {
            $project = $this->projects->find($snapshot->projectId) ?? throw new \LogicException('A stored document has a project.');
            $facts = $this->documentFacts->read($snapshot, $now);
            $automated = $this->automation->runsFor($project);
            foreach ($rules as $rule) {
                $baseline = $this->documentRuleBaselines->findOneByRuleId($rule->id);
                if (null === $baseline) {
                    // A rule that shipped without its baseline would act on every old verdict.
                    $this->logger->warning('workflow.document_rule_without_baseline', ['ruleId' => $rule->id]);
                    continue;
                }
                $unreadable ??= self::failedRead($snapshot, $rule, $facts);
                array_push($ended, ...$this->runRule($snapshot, $project, $rule, $states[$rule->id] ?? null, $facts, $baseline->baselineAt, $automated, $now));
            }
        }
        $this->em->flush();

        return [$ended, $unreadable];
    }

    /** A source that is off, or that no provider gives, is no failure: the rule only waits. */
    private static function failedRead(DocumentSnapshot $document, DocumentRule $rule, Facts $facts): ?DocumentFactsUnreadable
    {
        foreach ([DocumentVerdictLog::class, ...$rule->when->reads()] as $class) {
            $unreadable = \is_string($class) ? $facts->unreadable($class) : null;
            if (UnreadableKind::Failed === $unreadable?->kind) {
                return new DocumentFactsUnreadable(\sprintf('The facts of the document %s cannot be read.', $document->documentId->toRfc4122()), previous: $unreadable->cause);
            }
        }

        return null;
    }

    /** @return list<DocumentRevisionFinished|DocumentRevisionFailed> */
    private function runRule(DocumentSnapshot $document, Project $project, DocumentRule $rule, ?WorkflowRuleState $state, Facts $facts, \DateTimeImmutable $baselineAt, bool $automated, \DateTimeImmutable $now): array
    {
        $log = null !== $facts->keyFor(DocumentVerdictLog::class) && null === $facts->unreadable(DocumentVerdictLog::class)
            ? $facts->get(DocumentVerdictLog::class)
            : null;
        $ended = [];
        // Before the rule, so an answered run reports its version before the row serves a newer verdict.
        $finished = null === $state ? null : $this->finishAnswered($document, $state, $log, $now);
        if (null !== $finished) {
            $ended[] = $finished;
        }

        // A rule that cannot read its facts waits, as a card rule does.
        if (null === $log || null !== $rule->when->unreadable($facts)) {
            return $ended;
        }

        if (!$rule->when->evaluate($facts)) {
            if (null !== $state) {
                $this->applyFalse($rule, $state, $facts, $log, $now);
            }

            return $ended;
        }

        $verdict = $log->newestReview;
        if (null === $verdict) {
            return $ended;
        }
        $served = $state?->servedReviewId?->toRfc4122();
        if (null === $state || $served !== $verdict->reviewId || DocumentRuleOutcome::Covered === $state->outcome
            || (DocumentRuleOutcome::Held === $state->outcome && $automated)) {
            if ($served !== $verdict->reviewId && $verdict->at < $baselineAt) {
                return $ended;
            }
            if (null === $state) {
                $state = WorkflowRuleState::forDocument($document->documentId, $project, $rule->id, $now);
                $this->em->persist($state);
            }
            $failed = $this->serve($document, $rule, $state, $verdict, $automated, $now);
        } else {
            $failed = DocumentRuleOutcome::Live === $state->outcome ? $this->advance($document, $rule, $state, $automated, $now) : null;
        }
        if (null !== $failed) {
            $ended[] = $failed;
        }

        return $ended;
    }

    /**
     * A run that wrote its version is done once its request ends, however it ends, because the version is the answer.
     * It is also done, and its request cancelled, once the document moves on: its version gets a review, or another version follows.
     */
    private function finishAnswered(DocumentSnapshot $document, WorkflowRuleState $state, ?DocumentVerdictLog $log, \DateTimeImmutable $now): ?DocumentRevisionFinished
    {
        $answered = $state->answeredVersion;
        if (DocumentRuleOutcome::Live !== $state->outcome || null === $answered || null === $state->workRequestId) {
            return null;
        }
        $request = $this->ledger->find($state->workRequestId);
        if (null !== $request && \in_array($request->state, [WorkState::Open, WorkState::Claimed], true)) {
            if (null === $log || ($log->newestVersion === $answered && null === $log->newestReview)) {
                return null;
            }
            $this->withdraw($state);
        }
        $state->outcome = DocumentRuleOutcome::Done;
        $state->documentDueAt = null;
        $state->updatedAt = $now;

        return new DocumentRevisionFinished($document->projectId, $document->documentId, $state->ruleId, $answered);
    }

    /** Serves a verdict from the start: the run of an older one stops, and the attempts count from zero. */
    private function serve(DocumentSnapshot $document, DocumentRule $rule, WorkflowRuleState $state, DocumentVerdict $verdict, bool $automated, \DateTimeImmutable $now): ?DocumentRevisionFailed
    {
        $this->withdraw($state);
        $state->servedReviewId = Uuid::fromString($verdict->reviewId);
        $state->attempts = 0;
        $state->answeredVersion = null;
        $state->reason = null;
        $state->stopCause = null;
        $state->documentDueAt = null;
        $state->workRequestId = null;
        $state->updatedAt = $now;
        if (!$automated) {
            $state->outcome = DocumentRuleOutcome::Held;

            return null;
        }

        return $this->open($document, $rule, $state, $now);
    }

    /** Reads how the request of the live row ended, or opens the retry that is due. */
    private function advance(DocumentSnapshot $document, DocumentRule $rule, WorkflowRuleState $state, bool $automated, \DateTimeImmutable $now): ?DocumentRevisionFailed
    {
        // A set due time means the pass counted the end of the last request already.
        if (null !== $state->documentDueAt || null === $state->workRequestId) {
            if (null !== $state->documentDueAt && $state->documentDueAt > $now) {
                return null;
            }
            $state->documentDueAt = null;
            $state->workRequestId = null;
            $state->updatedAt = $now;
            if (!$automated) {
                $state->outcome = DocumentRuleOutcome::Held;

                return null;
            }

            return $this->open($document, $rule, $state, $now);
        }

        $request = $this->ledger->find($state->workRequestId);
        if (null === $request) {
            return $this->fail($document, $state, self::REQUEST_MISSING, $now);
        }

        return match ($request->state) {
            WorkState::Open, WorkState::Claimed => null,
            WorkState::Done => $this->fail($document, $state, self::NO_VERSION, $now),
            WorkState::Refused => $this->refuse($document, $rule, $state, $request->reason ?? 'failed', $now),
            WorkState::Expired, WorkState::Cancelled => $this->fail($document, $state, $request->reason ?? $request->state->value, $now),
        };
    }

    private function open(DocumentSnapshot $document, DocumentRule $rule, WorkflowRuleState $state, \DateTimeImmutable $now): ?DocumentRevisionFailed
    {
        $outcome = $this->opener->open($document->projectId, DocumentSnapshot::SUBJECT_TYPE, $document->documentId, $rule->kind, $rule->id, $this->appRules->prompt($rule->prompt));
        if (ActionOutcomeKind::Done !== $outcome->kind) {
            return $this->fail($document, $state, $outcome->code ?? $outcome->kind->value, $now);
        }
        $state->outcome = DocumentRuleOutcome::Live;
        $state->workRequestId = $outcome->requestId;
        if ($outcome->alreadyLive) {
            $this->logger->warning('workflow.document_open_blocked', ['documentId' => $document->documentId->toRfc4122(), 'ruleId' => $rule->id]);
            $state->documentDueAt = $now->modify(self::BLOCKED_OPEN_RETRY);
        }

        return null;
    }

    private function refuse(DocumentSnapshot $document, DocumentRule $rule, WorkflowRuleState $state, string $code, \DateTimeImmutable $now): ?DocumentRevisionFailed
    {
        if (!\in_array($code, $rule->retryOn, true)) {
            return $this->fail($document, $state, $code, $now);
        }
        $backoff = $rule->backoffMinutes[$state->attempts] ?? null;
        if (null === $backoff) {
            return $this->fail($document, $state, $code, $now);
        }
        ++$state->attempts;
        $state->documentDueAt = $now->add(new \DateInterval(\sprintf('PT%dM', $backoff)));
        $state->updatedAt = $now;

        return null;
    }

    private function fail(DocumentSnapshot $document, WorkflowRuleState $state, string $reason, \DateTimeImmutable $now): DocumentRevisionFailed
    {
        $state->outcome = DocumentRuleOutcome::Failed;
        $state->reason = $reason;
        $state->documentDueAt = null;
        $state->updatedAt = $now;

        return new DocumentRevisionFailed($document->projectId, $document->documentId, $state->ruleId, $reason);
    }

    private function applyFalse(DocumentRule $rule, WorkflowRuleState $state, Facts $facts, DocumentVerdictLog $log, \DateTimeImmutable $now): void
    {
        $served = $state->servedReviewId?->toRfc4122();
        $replaced = null === $served ? null : $log->replacementOf($served);
        $endedByPerson = \in_array($replaced, [VerdictReplacement::Withdrawn, VerdictReplacement::Approved], true);
        $newer = null !== $served && null !== $log->newestReview && $log->newestReview->reviewId !== $served;
        $covered = array_any(
            $rule->when->leaves(),
            static fn (ConditionLeaf $leaf): bool => $leaf->condition instanceof CoversDocument && $leaf->evaluate($facts),
        );

        switch ($state->outcome) {
            case DocumentRuleOutcome::Live:
                // The new version of the run is its own answer, so the row waits for the request to settle.
                if (null !== $state->answeredVersion) {
                    return;
                }
                $this->withdraw($state);
                if ($endedByPerson) {
                    $this->stop($state, $replaced, $now);
                } elseif ($covered) {
                    $this->close($state, DocumentRuleOutcome::Covered, $now);
                } elseif (!$newer && null !== $replaced) {
                    $this->stop($state, $replaced, $now);
                } else {
                    $this->close($state, DocumentRuleOutcome::Ended, $now);
                    if (!$newer) {
                        // The verdict stands and no run serves it, so the rule serves it again once it is true.
                        $state->servedReviewId = null;
                    }
                }

                return;
            case DocumentRuleOutcome::Held:
                if (null !== $replaced || $newer) {
                    $this->close($state, $covered && !$endedByPerson ? DocumentRuleOutcome::Covered : DocumentRuleOutcome::Ended, $now);
                } elseif ($covered) {
                    $this->close($state, DocumentRuleOutcome::Covered, $now);
                }

                return;
            case DocumentRuleOutcome::Covered:
                if (null !== $replaced) {
                    $this->close($state, DocumentRuleOutcome::Ended, $now);
                }

                return;
            case DocumentRuleOutcome::Failed:
                if ($endedByPerson || $newer) {
                    $this->close($state, DocumentRuleOutcome::Ended, $now);
                }

                return;
            case DocumentRuleOutcome::Stopped:
                if ($newer) {
                    $this->close($state, DocumentRuleOutcome::Ended, $now);
                }

                return;
            default:
                return;
        }
    }

    private function stop(WorkflowRuleState $state, ?VerdictReplacement $cause, \DateTimeImmutable $now): void
    {
        $this->close($state, DocumentRuleOutcome::Stopped, $now);
        $state->stopCause = $cause;
    }

    private function close(WorkflowRuleState $state, DocumentRuleOutcome $outcome, \DateTimeImmutable $now): void
    {
        $state->outcome = $outcome;
        $state->workRequestId = null;
        $state->documentDueAt = null;
        $state->reason = null;
        $state->stopCause = null;
        $state->updatedAt = $now;
    }

    /** Cancels the request that the row names. A claimed request then stops its worker. A settled one stays as it is. */
    private function withdraw(WorkflowRuleState $state): void
    {
        if (null !== $state->workRequestId) {
            $this->ledger->withdraw($state->workRequestId, WithdrawKind::Cancelled);
        }
    }
}
