<?php

declare(strict_types=1);

namespace App\Module\Bridge\Command;

use App\Module\Bridge\Entity\Bridge;
use App\Module\Bridge\Entity\WorkRequest;
use App\Module\Bridge\Event\BridgeAccountReadingsStored;
use App\Module\Bridge\Event\BridgeAccountsChanged;
use App\Module\Bridge\Event\BridgeAvailabilityChanged;
use App\Module\Bridge\Event\BridgeNameChanged;
use App\Module\Bridge\Event\BridgeReported;
use App\Module\Bridge\Event\BridgeRepositoryEntriesChanged;
use App\Module\Bridge\Repository\BridgeClaimRefusalRepository;
use App\Module\Bridge\Repository\BridgeCommandRepository;
use App\Module\Bridge\Repository\BridgeHostSampleRepository;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\Repository\BridgeWorkMatchRepository;
use App\Module\Bridge\Repository\WorkerRunRepository;
use App\Module\Bridge\Repository\WorkRequestRepository;
use App\Module\Bridge\Service\AccountLimits;
use App\Module\Bridge\Service\AccountReadingRecorder;
use App\Module\Bridge\Service\BridgeLiveness;
use App\Module\Bridge\Service\CliCompatibility;
use App\Module\Bridge\Service\HeldProjects;
use App\Module\Bridge\Service\HostSampling;
use App\Module\Bridge\Service\InteractiveRuns;
use App\Module\Bridge\Service\WorkerRunChangedPublisher;
use App\Module\Bridge\Service\WorkerRunFactWriter;
use App\Module\Bridge\Service\WorkerRunRetentionPolicy;
use App\Module\Bridge\Service\WorkRequestLease;
use App\Module\Bridge\ValueObject\AccountReadingChange;
use App\Module\Bridge\ValueObject\AccountReadingReport;
use App\Module\Bridge\ValueObject\BridgeHostSampleReport;
use App\Module\Bridge\ValueObject\BridgeSessionReading;
use App\Module\Bridge\ValueObject\SkippedWorkRequest;
use App\Module\Bridge\ValueObject\WorkerRunChangeKind;
use App\Module\Bridge\ValueObject\WorkerRunCloseReason;
use App\Module\Bridge\ValueObject\WorkRequestState;
use App\Module\Project\Contract\ProjectMilestones;
use App\Module\Project\Repository\ProjectRepository;
use App\Security\LoginLivenessInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Ubermuda\AuditBundle\Auditor;
use Ubermuda\AuditBundle\AuditOutcome;
use Ubermuda\AuditBundle\AuditSubject;

/**
 * Creates or replaces the owner's row for one bridge. Another account's row
 * under the same bridge id is a different row and stays as it is.
 *
 * @phpstan-import-type AccountRow from Bridge
 * @phpstan-import-type RepositoryRow from Bridge
 * @phpstan-import-type RepositoryEntryRow from Bridge
 */
final readonly class RecordBridgeHeartbeatHandler
{
    /** The reply repeats the outbox offers, so it needs no more than a bridge can start soon. */
    public const int MAX_WORK_REQUEST_OFFERS = 100;

    /** A run younger than this stays open on an alive: false reading, which may predate the launch. */
    private const string SESSION_GONE_GRACE = '-2 minutes';

    /** How far ahead of the server clock a sample may be, to allow for a small clock drift. */
    private const string MAX_SAMPLE_LEAD = '+5 minutes';

    public function __construct(
        private BridgeRepository $bridges,
        private BridgeCommandRepository $bridgeCommands,
        private WorkRequestRepository $workRequests,
        private BridgeHostSampleRepository $bridgeHostSamples,
        private AccountReadingRecorder $readings,
        private BridgeWorkMatchRepository $bridgeWorkMatches,
        private BridgeClaimRefusalRepository $bridgeClaimRefusals,
        private AccountLimits $accountLimits,
        private HostSampling $hostSampling,
        private WorkerRunRepository $workerRuns,
        private WorkerRunFactWriter $factWriter,
        private InteractiveRuns $interactiveRuns,
        private WorkerRunRetentionPolicy $retention,
        private WorkRequestLease $lease,
        private ProjectRepository $projects,
        private BridgeLiveness $liveness,
        private WorkerRunChangedPublisher $runsChanged,
        private EntityManagerInterface $em,
        private Auditor $auditor,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private HeldProjects $heldProjects,
        private LoginLivenessInterface $logins,
        private ProjectMilestones $milestones,
    ) {
    }

    public function __invoke(RecordBridgeHeartbeatCommand $command): RecordBridgeHeartbeatResult
    {
        $ownerId = (string) ($command->owner->id ?? throw new \LogicException('An authenticated user always has an id.'));
        $owned = $this->projects->findIdsOwnedBy($command->owner, $command->projects);
        $projects = array_values(array_filter($command->projects, static fn (string $id): bool => \in_array($id, $owned, true)));
        $repositoryEntries = null === $command->repositoryEntries ? null : self::followedEntries($command->repositoryEntries, $projects);
        // A bridge keeps the flag value it read at connect, so it can still send samples after sampling went off.
        $samples = $this->hostSampling->enabled() ? $this->inWindow($command->hostSamples, static fn (BridgeHostSampleReport $sample): \DateTimeImmutable => $sample->sampledAt) : [];

        // Two first heartbeats of one bridge would otherwise both miss the read
        // and one would trip the primary key.
        [$bridge, $created, $commands, $pauseChanged, $workRequests, $lostClaims, $blocked, $renamedIn, $poolsChanged, $followedBefore, $wasQuiet, $availabilityChanged, $usageChanged, $readingsStored, $entryProjects, $announceAccounts] = $this->em->wrapInTransaction(function () use ($command, $ownerId, $projects, $repositoryEntries, $samples): array {
            $this->bridges->lockForWrite($ownerId, $command->bridgeId);
            // Before any row lock, so a no-taker expiry reads the bridges before this heartbeat or after its commit.
            $this->bridges->lockAvailabilityForWrite($ownerId);

            $now = $this->clock->now();
            $bridge = $this->bridges->findOneByOwnerAndId($command->owner, $command->bridgeId);
            $created = null === $bridge;
            $followed = $bridge->projects ?? [];
            $wasQuiet = null !== $bridge && $bridge->lastSeenAt < $this->liveness->quietBefore($now);
            $pausedBefore = true === $bridge?->pausedReported;
            $capabilitiesBefore = $bridge?->capabilities;
            $kindsBefore = $bridge->workKinds ?? [];
            $accountsBefore = $bridge->accounts ?? [];
            $versionChanged = null !== $bridge && $bridge->cliVersion !== $command->cliVersion;
            $repositoriesBefore = $bridge->repositories ?? [];
            $entriesBefore = $bridge->repositoryEntries ?? [];
            if (null === $bridge) {
                $bridge = new Bridge($command->owner, $command->bridgeId, $projects, $command->cliVersion, $now);
                $bridge->hooks = $command->hooks ?? [];
                $this->em->persist($bridge);
            } else {
                $bridge->projects = $projects;
                $bridge->cliVersion = $command->cliVersion;
                $bridge->lastSeenAt = $now;
                if ($wasQuiet) {
                    $bridge->cameBackAt = $now;
                }
                if (null !== $command->hooks) {
                    $bridge->hooks = $command->hooks;
                }
            }

            if (null !== $command->skills) {
                $bridge->skills = $command->skills;
            }

            $bridge->updateState = $command->updateState;
            $bridge->updateVersion = $command->updateVersion;
            $bridge->installMethod = $command->installMethod;
            if (null !== $command->accessTokenId && $bridge->loginAccessTokenId !== $command->accessTokenId) {
                $bridge->loginAccessTokenId = $command->accessTokenId;
                $bridge->loginId = $this->logins->loginOfAccessToken($command->accessTokenId);
            }
            $poolsChanged = null !== $command->workerPools && $bridge->workerPools !== $command->workerPools;
            if (null !== $command->workerPools) {
                $bridge->workerPools = $command->workerPools;
                $bridge->workerPoolsReportedAt = $now;
            }
            $accountsChanged = null !== $command->accounts && $bridge->accounts !== $command->accounts;
            $usageChanged = $accountsChanged;
            if (null !== $command->accounts) {
                $bridge->accounts = $command->accounts;
                $bridge->accountsReportedAt = $now;
            }
            $readingChange = $this->readings->record($bridge, $command->accountReadings);
            $readingsStored = AccountReadingChange::Stored === $readingChange;
            $usageChanged = $readingChange->refreshesPage() || $usageChanged;
            if (null !== $command->commandEntries) {
                $bridge->commandEntries = $command->commandEntries;
                $bridge->commandEntriesReportedAt = $now;
            }
            if (null !== $command->worktrees) {
                $bridge->worktrees = $command->worktrees;
                $bridge->worktreesReportedAt = $now;
            }
            if (null !== $command->repositories) {
                $bridge->repositories = $command->repositories;
                $bridge->repositoriesReportedAt = $now;
            }
            if (null !== $repositoryEntries) {
                $bridge->repositoryEntries = $repositoryEntries;
            }
            $pauseChanged = null !== $command->paused && $bridge->pausedReported !== $command->paused;
            if (null !== $command->paused) {
                $bridge->pausedReported = $command->paused;
            }
            if (null !== $command->capabilities) {
                $bridge->capabilities = $command->capabilities;
            }
            $bridge->workKinds = $command->workKinds;
            if (null !== $command->gitIdentities) {
                $bridge->gitIdentities = $command->gitIdentities;
                $bridge->gitIdentitiesReportedAt = $now->modify(\sprintf('-%d seconds', $command->gitIdentitiesAge));
            } elseif (!\in_array(Bridge::CAPABILITY_GIT_IDENTITIES, $command->capabilities ?? [], true)) {
                // An older CLI pushes with the git setup of the machine, so the rows of a newer one no longer hold.
                $bridge->gitIdentities = null;
                $bridge->gitIdentitiesReportedAt = null;
            }
            // A new bridge, a bridge back from quiet and a bridge that reports other repositories change what the waiting cards can expect.
            $availabilityChanged = $created
                || $wasQuiet
                || $pausedBefore !== (true === $bridge->pausedReported)
                || (null !== $command->capabilities && self::sorted($capabilitiesBefore ?? []) !== self::sorted($command->capabilities))
                || self::sorted($kindsBefore) !== self::sorted($bridge->workKinds)
                || (null !== $command->repositories && self::repositoriesChanged($repositoriesBefore, $command->repositories))
                || [] !== array_diff($followed, $projects)
                || [] !== array_diff($projects, $followed);
            // An online bridge that drops what it takes starts the no-taker wait of the work it leaves.
            if (!$created && !$wasQuiet && (
                [] !== array_diff($kindsBefore, $bridge->workKinds)
                || [] !== array_diff($capabilitiesBefore ?? [], $bridge->capabilities ?? [])
                || [] !== array_diff($followed, $projects)
            )) {
                $bridge->narrowedAt = $now;
            }
            $heldName = $bridge->name;
            if ('' === $command->name) {
                // A release holds the lock until it commits, so a claim waiting on it reads the free name.
                if (null !== $bridge->name) {
                    $this->bridges->lockNamesForWrite($ownerId);
                }
                $bridge->name = null;
                $bridge->requestedName = null;
            } elseif (null !== $command->name) {
                $bridge->requestedName = $command->name;
                // The unique index keeps a held name off every other bridge, so only a new claim needs the check.
                if ($bridge->name !== $command->name) {
                    // Always taken after the bridge lock, so two heartbeats never wait on each other in reverse.
                    $this->bridges->lockNamesForWrite($ownerId);
                    $bridge->name = $this->bridges->isNameHeldByOther($command->owner, $command->bridgeId, $command->name) ? null : $command->name;
                }
            }

            if ([] !== $samples) {
                // The sample rows point at the bridge row, so a new bridge must reach the table first.
                $this->em->flush();
                $this->bridgeHostSamples->insertNew($command->owner->id ?? throw new \LogicException('An authenticated user always has an id.'), $command->bridgeId, $samples);
            }

            $lostClaims = [];
            if (null !== $command->workClaims) {
                $renewed = $this->workRequests->renewLeases($ownerId, $command->bridgeId, $command->workClaims, $this->lease->until($now));
                $named = array_values(array_unique(array_map(static fn (array $claim): string => $claim[0]->toRfc4122(), $command->workClaims)));
                $lostClaims = array_values(array_diff($named, $renewed));
            }
            // The new readings and the new bridge row must reach the database before the limits read them.
            $this->em->flush();
            $this->keepWorkMatches($bridge, $command->skipped);
            $this->keepClaimRefusals($bridge, $versionChanged || $accountsChanged);
            $blocked = $this->accountLimits->blockedOf($bridge);
            $workRequests = $bridge->takesWorkRequests()
                ? $this->workRequests->findOpenOffers($bridge->id, $bridge->projects, $bridge->capabilities ?? [], self::MAX_WORK_REQUEST_OFFERS, $this->heldProjects->among($bridge->projects), $now, array_map(strval(...), array_keys($blocked)))
                : [];

            // Read under the lock a new command takes, so the reply misses no command stored before it.
            return [$bridge, $created, $this->bridgeCommands->findPendingFor($command->owner, $command->bridgeId, $now), $pauseChanged, $workRequests, $lostClaims, $blocked,
                // A project the bridge stopped following can still hold a notice that names it.
                $heldName === $bridge->name ? [] : array_values(array_unique([...$followed, ...$projects])),
                $poolsChanged,
                $followed,
                $wasQuiet,
                $availabilityChanged,
                $usageChanged,
                $readingsStored,
                self::projectsWithOtherEntries($followed, $projects, $entriesBefore, $bridge->repositoryEntries ?? []),
                self::accountsNeedAnnouncing($accountsBefore, $bridge->accounts ?? [], $followed, $projects),
            ];
        });

        // After the commit, because reach() takes the project write lock. A set-up project costs one query.
        foreach ($this->projects->findIdsNotSetUp($projects) as $projectId) {
            $this->milestones->reach(Uuid::fromString($projectId), ProjectMilestones::BRIDGE_CONNECTED);
        }

        // After the commit, because the writer locks run rows and the bridge lock must not wait on them.
        // A resent batch inserts nothing and still recomputes, so a failed recompute gets a retry.
        $times = [
            ...array_map(static fn (BridgeHostSampleReport $sample): int => $sample->sampledAt->getTimestamp(), $samples),
            ...array_map(static fn (AccountReadingReport $reading): int => $reading->readAt->getTimestamp(), $this->inWindow($command->accountReadings, static fn (AccountReadingReport $reading): \DateTimeImmutable => $reading->readAt)),
        ];
        if ([] !== $times) {
            $this->factWriter->upsert($this->workerRuns->findEndedIdsOnBridgeBetween(
                $command->owner->id ?? throw new \LogicException('An authenticated user always has an id.'),
                $command->bridgeId,
                new \DateTimeImmutable('@'.min($times)),
                new \DateTimeImmutable('@'.max($times)),
            ));
        }

        // The Agents pill of the sidebar sums the pools of the live bridges that follow a project, so it reloads
        // when the pools change, the bridge follows another set or comes back from quiet, on the projects it left as well.
        // The Agents page also draws the usage bars and their age, so it reloads when the accounts or their readings change or age.
        $followedChanged = [] !== array_diff($followedBefore, $projects) || [] !== array_diff($projects, $followedBefore);
        $cameBack = $wasQuiet && null !== $bridge->workerPools;
        if ($pauseChanged || $poolsChanged || $followedChanged || $cameBack || $usageChanged) {
            foreach ($this->projects->findOwnedBy($command->owner, array_values(array_unique([...$followedBefore, ...$projects]))) as $project) {
                $this->runsChanged->runsChanged($project, WorkerRunChangeKind::State);
            }
        }

        if ($availabilityChanged) {
            $this->events->dispatch(new BridgeAvailabilityChanged(array_values(array_unique([...$followedBefore, ...$projects]))));
        }

        if ($readingsStored) {
            $this->events->dispatch(new BridgeAccountReadingsStored(array_values(array_unique([...$followedBefore, ...$projects]))));
        }

        $watchSessions = $this->applySessionReadings($command);

        $this->events->dispatch(new BridgeReported(array_values(array_unique([...$followedBefore, ...$projects]))));

        if ([] !== $renamedIn) {
            $this->events->dispatch(new BridgeNameChanged($this->projects->findOwnedBy($command->owner, $renamedIn)));
        }

        // A heartbeat that replaces the row is routine traffic, once a minute per
        // bridge, so only the first one reaches the audit trail.
        if ($created) {
            $this->auditor->record(
                'bridge.bridge_registered',
                AuditOutcome::Success,
                ['bridgeId' => (string) $bridge->id, 'projects' => \count($bridge->projects)],
                new AuditSubject('bridge', (string) $bridge->id),
            );
        }

        if ($announceAccounts) {
            $this->events->dispatch(new BridgeAccountsChanged(array_values(array_unique([...$followedBefore, ...$projects]))));
        }

        // Last, so a listener that fails stops no other event. A sweep reconciles what a failure leaves.
        if ([] !== $entryProjects) {
            $this->events->dispatch(new BridgeRepositoryEntriesChanged($entryProjects));
        }

        // A listener of the availability change can expire a request that the list holds.
        $workRequests = array_values(array_filter($workRequests, static fn (WorkRequest $request): bool => WorkRequestState::Open === $request->state));

        return new RecordBridgeHeartbeatResult($bridge, CliCompatibility::RANGE, $commands, $workRequests, $lostClaims, $watchSessions, $blocked);
    }

    /**
     * Applies the readings to the open interactive runs that this bridge launched, in any project of its owner, and
     * returns the sessions it has to report on next. A reading for any other session changes nothing.
     *
     * @return list<string> RFC 4122 session ids
     */
    private function applySessionReadings(RecordBridgeHeartbeatCommand $command): array
    {
        $now = $this->clock->now();
        $readings = [];
        foreach ($command->interactiveSessions as $reading) {
            $readings[$reading->sessionId->toRfc4122()] = $reading;
        }

        if ([] !== $readings) {
            $this->em->wrapInTransaction(function () use ($command, $readings, $now): void {
                $runs = $this->workerRuns->findOpenInteractiveOfBridgeForUpdate($command->bridgeId, $command->owner, array_map(static fn (BridgeSessionReading $reading): Uuid => $reading->sessionId, array_values($readings)));
                foreach ($runs as $run) {
                    $reading = $readings[$run->sessionId?->toRfc4122() ?? ''] ?? null;
                    $activity = null === $reading ? null : self::activityOf($reading, $now);
                    if (null !== $activity && (null === $run->lastActivityAt || $run->lastActivityAt < $activity)) {
                        $run->lastActivityAt = $activity;
                    }
                }
                $this->em->flush();
            });

            foreach ($readings as $reading) {
                if (false === $reading->alive) {
                    $this->interactiveRuns->closeLaunched($command->bridgeId, $command->owner, $reading->sessionId, $now->modify(self::SESSION_GONE_GRACE), WorkerRunCloseReason::SessionGone);
                }
            }
        }

        return $this->workerRuns->findOpenInteractiveSessionIdsOfBridge($command->bridgeId, $command->owner);
    }

    /**
     * Drops the matches whose request closed or whose account the bridge no longer lists with the kind of the
     * request, and adds the matches of the skipped requests. A heartbeat that omits a request keeps its match,
     * because Loupe holds the offer back from the bridge, which then has nothing to report.
     *
     * @param list<SkippedWorkRequest> $skipped
     */
    private function keepWorkMatches(Bridge $bridge, array $skipped): void
    {
        $ownerId = $bridge->owner->id ?? throw new \LogicException('An authenticated user always has an id.');
        $this->bridgeWorkMatches->deleteOfClosedRequests($ownerId, $bridge->id);

        $unlisted = [];
        foreach ($this->bridgeWorkMatches->findOfBridge($ownerId, $bridge->id) as $match) {
            if (!$bridge->accountRuns($match['account'], Bridge::workKindOf($match['subjectType'], $match['kind']))) {
                $unlisted[] = $match['id'];
            }
        }
        $this->bridgeWorkMatches->deleteByIds($unlisted);

        $requests = $this->workRequests->findByIds(array_map(static fn (SkippedWorkRequest $entry): Uuid => $entry->workRequestId, $skipped));
        foreach ($skipped as $entry) {
            $request = $requests[$entry->workRequestId->toRfc4122()] ?? null;
            if (null !== $request && $this->isOfferedTo($bridge, $request) && $bridge->accountRuns($entry->account, Bridge::workKindOf($request->subjectType, $request->kind))) {
                $this->bridgeWorkMatches->put($ownerId, $bridge->id, $entry->workRequestId, $entry->account);
            }
        }
    }

    /**
     * A new version or new accounts can end a refusal, so the bridge gets to claim again. Otherwise the heartbeat
     * drops only the refusals of requests that closed.
     */
    private function keepClaimRefusals(Bridge $bridge, bool $reportChanged): void
    {
        if ($reportChanged) {
            $this->bridgeClaimRefusals->deleteOfBridge($bridge->id);

            return;
        }

        $this->bridgeClaimRefusals->deleteOfClosedRequests($bridge->owner->id ?? throw new \LogicException('An authenticated user always has an id.'), $bridge->id);
    }

    /** Whether Loupe can offer the open request to the bridge. A report about any other request is dropped. */
    private function isOfferedTo(Bridge $bridge, WorkRequest $request): bool
    {
        $project = $request->project;

        return WorkRequestState::Open === $request->state
            && null !== $project->id
            && true === $project->owner->id?->equals($bridge->owner->id)
            && \in_array($project->id->toRfc4122(), $bridge->projects, true)
            && (null === $request->targetBridgeId || $request->targetBridgeId->equals($bridge->id))
            && $bridge->canRun($request);
    }

    /** A live process is a sign of life now. Otherwise the transcript time counts, never later than now. */
    private static function activityOf(BridgeSessionReading $reading, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (true === $reading->alive) {
            return $now;
        }

        return null === $reading->transcriptAt ? null : min($reading->transcriptAt, $now);
    }

    /**
     * Whether a row changed its state, its cause or its expiry date, or whether a bridge with an expired login or an
     * expiry date, before or now, follows another set of projects.
     *
     * @param list<AccountRow> $before
     * @param list<AccountRow> $after
     * @param list<string>     $followedBefore
     * @param list<string>     $followed
     */
    private static function accountsNeedAnnouncing(array $before, array $after, array $followedBefore, array $followed): bool
    {
        if (self::accountStates($before) !== self::accountStates($after)) {
            return true;
        }

        return self::sorted($followedBefore) !== self::sorted($followed)
            && array_any([...$before, ...$after], static fn (array $row): bool => isset($row['loginExpiresAt'])
                || ('failing' === $row['state'] && Bridge::ACCOUNT_CAUSE_LOGIN === ($row['cause'] ?? null)));
    }

    /**
     * @param list<AccountRow> $rows
     *
     * @return list<string> the name, the state, the cause and the expiry date of each row, in no order of the report
     */
    private static function accountStates(array $rows): array
    {
        return self::sorted(array_map(static fn (array $row): string => json_encode([$row['name'], $row['state'], $row['cause'] ?? null, $row['loginExpiresAt'] ?? null], \JSON_THROW_ON_ERROR), $rows));
    }

    /**
     * @param list<string> $items
     *
     * @return list<string>
     */
    private static function sorted(array $items): array
    {
        sort($items);

        return $items;
    }

    /**
     * The rows of the followed projects, which the owner holds, once per project. Another row could open an inbox
     * item in a project of another account.
     *
     * @param list<RepositoryEntryRow> $rows
     * @param list<string>             $projects
     *
     * @return list<RepositoryEntryRow>
     */
    private static function followedEntries(array $rows, array $projects): array
    {
        $followed = [];
        foreach ($rows as $row) {
            if (\in_array($row['projectId'], $projects, true)) {
                $followed[$row['projectId']] ??= $row;
            }
        }

        return array_values($followed);
    }

    /**
     * The projects that the bridge started or stopped following, and those whose entry row differs.
     *
     * @param list<string>             $followedBefore
     * @param list<string>             $followed
     * @param list<RepositoryEntryRow> $before
     * @param list<RepositoryEntryRow> $after
     *
     * @return list<string>
     */
    private static function projectsWithOtherEntries(array $followedBefore, array $followed, array $before, array $after): array
    {
        $before = array_column($before, null, 'projectId');
        $after = array_column($after, null, 'projectId');
        // Strict, because a loose comparison reads two blob ids such as 0e1 and 0e2 as equal numbers.
        $other = array_filter(
            array_keys($before + $after),
            static fn (string $id): bool => self::keyed($before[$id] ?? []) !== self::keyed($after[$id] ?? []),
        );

        return array_values(array_unique([...array_diff($followedBefore, $followed), ...array_diff($followed, $followedBefore), ...$other]));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed> by key, so the order of the keys counts for nothing
     */
    private static function keyed(array $row): array
    {
        ksort($row);

        return $row;
    }

    /**
     * @param list<RepositoryRow> $before
     * @param list<RepositoryRow> $after
     */
    private static function repositoriesChanged(array $before, array $after): bool
    {
        $rows = static fn (array $list): array => self::sorted(array_values(array_map(static fn (array $row): string => json_encode([$row['projectId'], $row['path'], $row['remoteUrl']], \JSON_THROW_ON_ERROR), $list)));

        return $rows($before) !== $rows($after);
    }

    /**
     * Drops the reports of a bridge with a wrong clock, so they neither escape the purge
     * nor widen the recompute window to every run of the bridge.
     *
     * @template T of object
     *
     * @param list<T>                         $reports
     * @param \Closure(T): \DateTimeImmutable $timeOf
     *
     * @return list<T>
     */
    private function inWindow(array $reports, \Closure $timeOf): array
    {
        $now = $this->clock->now();
        $oldest = $now->sub(new \DateInterval('P'.$this->retention->retentionDays().'D'));
        $latest = $now->modify(self::MAX_SAMPLE_LEAD);

        return array_values(array_filter(
            $reports,
            static fn (object $report): bool => $timeOf($report) >= $oldest && $timeOf($report) <= $latest,
        ));
    }
}
