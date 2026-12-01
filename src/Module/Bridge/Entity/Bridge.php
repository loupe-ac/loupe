<?php

declare(strict_types=1);

namespace App\Module\Bridge\Entity;

use App\Module\Account\Entity\User;
use App\Module\Bridge\Repository\BridgeRepository;
use App\Module\Bridge\ValueObject\CliInstallMethod;
use App\Module\Bridge\ValueObject\CliUpdateState;
use App\Module\Bridge\ValueObject\WorkSubject;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One CLI bridge as its last heartbeat described it. The row belongs to an
 * account rather than a project, because one bridge follows several projects,
 * and each heartbeat replaces it.
 *
 * The key is the owner and the bridge id together, so two accounts that share
 * one config directory, and so one bridge id, each keep a row of their own.
 *
 * @phpstan-type HookRow array{package: string, ref: string, event: string, lastRunAt: ?string, outcome: string, error: ?string}
 * @phpstan-type SkillRow array{package: string, version: string, state: 'current'|'failed', reason: ?string}
 * @phpstan-type WorkerPoolRow array{name: string, size: int, inUse: int, queued: int}
 * @phpstan-type FailedProjectRow array{projectId: string, reason: string, temporary?: bool}
 * @phpstan-type AccountRow array{name: string, harness: string, state: 'ready'|'failing', reason: ?string, used?: bool, kinds?: list<string>, stopAt?: int, failedProjects?: list<FailedProjectRow>, appPrompts?: bool, cause?: 'login', temporary?: bool, loginExpiresAt?: string}
 * @phpstan-type CommandParamRow array{name: string, pattern: string, description: ?string}
 * @phpstan-type CommandEntryRow array{name: string, description: ?string, params: list<CommandParamRow>, run: list<string>, timeout: string, projectId?: ?string, exceptProjects?: list<string>}
 * @phpstan-type ProjectCommandEntryRow array{name: string, description: ?string, params: list<CommandParamRow>, run: list<string>, timeout: string}
 * @phpstan-type WorktreeRow array{projectId: string, branch: string, path: string}
 * @phpstan-type RepositoryRow array{projectId: string, path: string, remoteUrl: string}
 * @phpstan-type RepositoryEntryRow array{projectId: string, state: string, branch: string, confirmedBlob: string, pendingBlob: string, diff: string, diffTruncated: bool}
 * @phpstan-type GitIdentityRow array{projectId: string, mode: 'agent_account'|'app_token'|'machine', commitName: string, pushLogin: string, githubUserId: ?int}
 */
#[ORM\Entity(repositoryClass: BridgeRepository::class)]
#[ORM\Table(name: 'bridges')]
// One owner's bridges hold distinct names. The predicate is written the way
// Postgres stores it, so migrate-diff stays quiet.
#[ORM\UniqueConstraint(name: 'uniq_bridges_owner_name', columns: ['owner_id', 'name'], options: ['where' => '(name IS NOT NULL)'])]
class Bridge
{
    public const int MAX_CLI_VERSION_LENGTH = 100;

    public const int MAX_UPDATE_VERSION_LENGTH = 100;

    public const int MAX_NAME_LENGTH = 40;

    /** Refuses control characters alone, as the CLI does before it sends, because a refused name fails the whole heartbeat. Empty matches, because a blank name clears it. */
    public const string NAME_PATTERN = '/^\P{Cc}*$/uD';

    /** The capability of a bridge that reads commands from the outbox and the heartbeat reply. */
    public const string CAPABILITY_COMMANDS = 'commands';

    /** The cause of a failing account whose harness login expired. */
    public const string ACCOUNT_CAUSE_LOGIN = 'login';

    public const string CAPABILITY_PATTERN = '/^[a-z][a-z0-9-]{0,39}$/D';

    /** A card kind, or `<subject>:<kind>` for a kind of another subject, because one kind name runs one subject only. */
    public const string WORK_KIND_PATTERN = '/^(?:[a-z][a-z0-9-]{0,39}:)?[a-z][a-z0-9-]{0,39}$/D';

    /** The capability of a bridge that runs a command run again. */
    public const string CAPABILITY_RERUN_COMMAND = 'rerun-command';

    /** The capability of a bridge that reports the usage of an interactive run from the session transcript. */
    public const string CAPABILITY_SESSION_USAGE = 'session-usage';

    /** The capability of a bridge that takes a command of the kind `try-now`. */
    public const string CAPABILITY_TRY_NOW = 'try-now';

    /** The capability of a bridge that reports its git identities, so a heartbeat without it clears the stored rows. */
    public const string CAPABILITY_GIT_IDENTITIES = 'git-identities';

    /** The capability of a bridge that claims work requests. */
    public const string CAPABILITY_WORK_REQUESTS = 'work-requests';

    /** The capability of a bridge that resumes a session when its wait ends. A bridge without it claims no work request. */
    public const string CAPABILITY_WAITS = 'waits';

    /** The capability of a bridge that runs an interactive session. */
    public const string CAPABILITY_INTERACTIVE = 'interactive';

    /** The capability of a bridge that opens an interactive session on a card for a person. */
    public const string CAPABILITY_SESSION = 'session';

    /** The work kind of the session of an inbox item. Bridge does not import Inbox, so the subject type is spelled out. */
    private const string INBOX_ITEM_SESSION = 'inbox-item:'.WorkRequest::SESSION_KIND;

    /** Reported by a bridge that runs the prompts the app ships, for a request that carries one. */
    public const string CAPABILITY_APP_PROMPTS = 'app-prompts';

    /** The capability of a bridge that runs a command entry of its rule file for the inbox. */
    public const string CAPABILITY_RUN_COMMAND = 'run-command';

    /** The capability of a bridge that adds a proposed command entry to its rule file. */
    public const string CAPABILITY_ADD_ENTRY = 'add-entry';

    /** The capability of a bridge that confirms a waiting change of the repository entries of a project. */
    public const string CAPABILITY_CONFIRM_ENTRIES = 'confirm-entries';

    /** The prefix of the capability a request names for a subject that is no card. */
    public const string SUBJECT_CAPABILITY_PREFIX = 'subject-';

    /** Null when the last heartbeat carried no update report. */
    #[ORM\Column(name: 'update_state', length: 20, nullable: true, enumType: CliUpdateState::class)]
    public ?CliUpdateState $updateState = null;

    /** The version the update concerns, such as the one a rollback left. */
    #[ORM\Column(name: 'update_version', length: self::MAX_UPDATE_VERSION_LENGTH, nullable: true)]
    public ?string $updateVersion = null;

    /** Null when the last update report named no method, or one this server does not know. */
    #[ORM\Column(name: 'install_method', length: 20, nullable: true, enumType: CliInstallMethod::class)]
    public ?CliInstallMethod $installMethod = null;

    /**
     * The hooks the bridge runs, as its last heartbeat reported them.
     *
     * @var list<HookRow>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    public array $hooks = [];

    /**
     * The skill packages the bridge installed, as its last heartbeat reported them. Null until a bridge sends a report.
     *
     * @var list<SkillRow>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $skills = null;

    /**
     * The worker pools of the bridge and their use, as its last heartbeat
     * reported them. Null until a bridge sends a report.
     *
     * @var list<WorkerPoolRow>|null
     */
    #[ORM\Column(name: 'worker_pools', type: Types::JSON, nullable: true)]
    public ?array $workerPools = null;

    /** The server clock at the heartbeat that carried the worker pool rows. */
    #[ORM\Column(name: 'worker_pools_reported_at', nullable: true)]
    public ?\DateTimeImmutable $workerPoolsReportedAt = null;

    /**
     * The accounts the bridge checked, as its last heartbeat reported them. Null until a bridge sends a report.
     *
     * @var list<AccountRow>|null
     */
    #[ORM\Column(name: 'accounts', type: Types::JSON, nullable: true)]
    public ?array $accounts = null;

    /** The server clock at the heartbeat that carried the account rows. */
    #[ORM\Column(name: 'accounts_reported_at', nullable: true)]
    public ?\DateTimeImmutable $accountsReportedAt = null;

    /**
     * The command entries of the rule file, as the last heartbeat reported them. Null until a bridge sends a report.
     *
     * @var list<CommandEntryRow>|null
     */
    #[ORM\Column(name: 'command_entries', type: Types::JSON, nullable: true)]
    public ?array $commandEntries = null;

    /** The server clock at the heartbeat that carried the command entry rows. */
    #[ORM\Column(name: 'command_entries_reported_at', nullable: true)]
    public ?\DateTimeImmutable $commandEntriesReportedAt = null;

    /**
     * The worktrees of the followed projects, as the last heartbeat reported them. Null until a bridge sends a report.
     *
     * @var list<WorktreeRow>|null
     */
    #[ORM\Column(name: 'worktrees', type: Types::JSON, nullable: true)]
    public ?array $worktrees = null;

    /** The server clock at the heartbeat that carried the worktree rows. */
    #[ORM\Column(name: 'worktrees_reported_at', nullable: true)]
    public ?\DateTimeImmutable $worktreesReportedAt = null;

    /**
     * The repository folder and the origin remote of each followed project, as the last heartbeat reported them. Null until a bridge sends a report.
     *
     * @var list<RepositoryRow>|null
     */
    #[ORM\Column(name: 'repositories', type: Types::JSON, nullable: true)]
    public ?array $repositories = null;

    /** The server clock at the heartbeat that carried the repository rows. */
    #[ORM\Column(name: 'repositories_reported_at', nullable: true)]
    public ?\DateTimeImmutable $repositoriesReportedAt = null;

    /**
     * The state of the repository file of each followed project, as the last heartbeat reported it. Null until a
     * bridge sends a report. A diff holds text of one repository, so no list that a project reads returns these rows.
     *
     * @var list<RepositoryEntryRow>|null
     */
    #[ORM\Column(name: 'repository_entries', type: Types::JSON, nullable: true)]
    public ?array $repositoryEntries = null;

    /**
     * The git identity of each followed project on the machine, as the last heartbeat reported it. Null until a bridge sends a report.
     *
     * @var list<GitIdentityRow>|null
     */
    #[ORM\Column(name: 'git_identities', type: Types::JSON, nullable: true)]
    public ?array $gitIdentities = null;

    /** When the bridge read the git identity rows, on the server clock: the heartbeat time less the age the bridge reported. */
    #[ORM\Column(name: 'git_identities_reported_at', nullable: true)]
    public ?\DateTimeImmutable $gitIdentitiesReportedAt = null;

    /** Whether a person asked the bridge to start no new work. It stays until a person clears it. */
    #[ORM\Column(name: 'pause_requested', options: ['default' => false])]
    public bool $pauseRequested = false;

    /** When a person last changed the pause request, in either direction. */
    #[ORM\Column(name: 'pause_requested_at', nullable: true)]
    public ?\DateTimeImmutable $pauseRequestedAt = null;

    #[ORM\JoinColumn(name: 'pause_requested_by_id', nullable: true, onDelete: 'SET NULL')]
    #[ORM\ManyToOne(targetEntity: User::class)]
    public ?User $pauseRequestedBy = null;

    /** Whether the bridge said it is paused, as its last heartbeat reported it. Null until a bridge reports it. */
    #[ORM\Column(name: 'paused_reported', nullable: true)]
    public ?bool $pausedReported = null;

    /** The access token that the last heartbeat used, so the login is looked up once per refresh. */
    #[ORM\Column(name: 'login_access_token_id', length: 80, nullable: true)]
    public ?string $loginAccessTokenId = null;

    /** The CLI login that the access token of the last heartbeat belongs to. Null while no tagged refresh token backs it. */
    #[ORM\Column(name: 'login_id', type: UuidType::NAME, nullable: true)]
    public ?Uuid $loginId = null;

    /**
     * The features the bridge said it supports. Null from a bridge that reports none.
     *
     * @var list<string>|null
     */
    #[ORM\Column(name: 'capabilities', type: Types::JSON, nullable: true)]
    public ?array $capabilities = null;

    /**
     * The kinds of work the bridge can run, as its last heartbeat reported them, in the form of workKindOf(). Empty for a bridge that reports none.
     *
     * @var list<string>
     */
    #[ORM\Column(name: 'work_kinds', type: Types::JSON, options: ['default' => '[]'])]
    public array $workKinds = [];

    /** The server clock at the last beat of an online bridge that dropped a work kind, a capability or a followed project. */
    #[ORM\Column(name: 'narrowed_at', nullable: true)]
    public ?\DateTimeImmutable $narrowedAt = null;

    /** The server clock at the heartbeat that found the bridge quiet and made it live again. */
    #[ORM\Column(name: 'came_back_at', nullable: true)]
    public ?\DateTimeImmutable $cameBackAt = null;

    /** The name the bridge holds. Null while it asked for none, or while another bridge of the owner holds the one it asked for. */
    #[ORM\Column(name: 'name', length: self::MAX_NAME_LENGTH, nullable: true)]
    public ?string $name = null;

    /** The name the last heartbeat asked for. */
    #[ORM\Column(name: 'requested_name', length: self::MAX_NAME_LENGTH, nullable: true)]
    public ?string $requestedName = null;

    /** What a page calls the bridge. */
    public string $label {
        get => self::labelFor($this->id, $this->name);
    }

    /**
     * @param list<string> $projects
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\JoinColumn(nullable: false)]
        #[ORM\ManyToOne(targetEntity: User::class)]
        public readonly User $owner,

        /** The id the bridge generates on its first start, so the server never assigns it. Not readonly, because a refresh writes it again. */
        #[ORM\Column(type: UuidType::NAME)]
        #[ORM\Id]
        public private(set) Uuid $id,

        /** The ids of the owner's projects the bridge follows. Plain values, so a deleted project leaves no dangling key. */
        #[ORM\Column(type: Types::JSON)]
        public array $projects,

        #[ORM\Column(name: 'cli_version', length: self::MAX_CLI_VERSION_LENGTH)]
        public string $cliVersion,

        /** The server clock at the last heartbeat. */
        #[ORM\Column(name: 'last_seen_at')]
        public \DateTimeImmutable $lastSeenAt,
    ) {
    }

    /**
     * The command entry that the project runs under the name: its own row, else a shared row that it does not hide.
     * A row with no `projectId` is shared.
     *
     * @return CommandEntryRow|null
     */
    public function commandEntryFor(string $name, string $projectId): ?array
    {
        $shared = null;
        foreach ($this->commandEntries ?? [] as $row) {
            if ($row['name'] !== $name) {
                continue;
            }
            $rowProject = $row['projectId'] ?? null;
            if ($rowProject === $projectId) {
                return $row;
            }
            if (null === $rowProject && !\in_array($projectId, $row['exceptProjects'] ?? [], true)) {
                $shared ??= $row;
            }
        }

        return $shared;
    }

    /** Whether the project does not run a shared entry of the name, because its rule file holds an entry of its own. */
    public function hidesSharedEntry(string $name, string $projectId): bool
    {
        return array_any($this->commandEntries ?? [], static fn (array $row): bool => $row['name'] === $name && null === ($row['projectId'] ?? null) && \in_array($projectId, $row['exceptProjects'] ?? [], true));
    }

    /**
     * The command entries that the project runs, one for each name. Null until a bridge sends a report.
     * The project reads this list, so it names its keys: a stored row also holds the ids of other projects.
     *
     * @return list<ProjectCommandEntryRow>|null
     */
    public function commandEntriesFor(string $projectId): ?array
    {
        if (null === $this->commandEntries) {
            return null;
        }

        $rows = [];
        foreach (array_unique(array_column($this->commandEntries, 'name')) as $name) {
            $row = $this->commandEntryFor($name, $projectId);
            if (null !== $row) {
                $rows[] = [
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'params' => $row['params'],
                    'run' => $row['run'],
                    'timeout' => $row['timeout'],
                ];
            }
        }

        return $rows;
    }

    public function takesCommands(): bool
    {
        return \in_array(self::CAPABILITY_COMMANDS, $this->capabilities ?? [], true);
    }

    public function takesReruns(): bool
    {
        return $this->takesCommands() && \in_array(self::CAPABILITY_RERUN_COMMAND, $this->capabilities ?? [], true);
    }

    public function acceptsEntries(): bool
    {
        return \in_array(self::CAPABILITY_ADD_ENTRY, $this->capabilities ?? [], true);
    }

    /** @return RepositoryEntryRow|null */
    public function repositoryEntryFor(string $projectId): ?array
    {
        return array_find($this->repositoryEntries ?? [], static fn (array $row): bool => $row['projectId'] === $projectId);
    }

    public function takesEntryConfirms(): bool
    {
        return $this->takesWorkRequests() && \in_array(self::CAPABILITY_CONFIRM_ENTRIES, $this->capabilities ?? [], true);
    }

    public function takesRunCommands(): bool
    {
        return $this->takesWorkRequests() && \in_array(self::CAPABILITY_RUN_COMMAND, $this->capabilities ?? [], true);
    }

    public function takesTryNow(): bool
    {
        return $this->takesCommands() && \in_array(self::CAPABILITY_TRY_NOW, $this->capabilities ?? [], true);
    }

    public function takesSessionUsage(): bool
    {
        return $this->takesCommands() && \in_array(self::CAPABILITY_SESSION_USAGE, $this->capabilities ?? [], true);
    }

    public function takesWorkRequests(): bool
    {
        $reported = $this->capabilities ?? [];

        return \in_array(self::CAPABILITY_WORK_REQUESTS, $reported, true) && \in_array(self::CAPABILITY_WAITS, $reported, true);
    }

    public function opensSessions(): bool
    {
        return $this->takesWorkRequests() && \in_array(self::CAPABILITY_SESSION, $this->capabilities ?? [], true);
    }

    /** Whether the bridge can claim the request: by its capability, or by app prompts for a subject request that carries a prompt. */
    public function canRun(WorkRequest $request): bool
    {
        if (!$this->takesWorkRequests()) {
            return false;
        }
        $capability = $request->capability;
        $reported = $this->capabilities ?? [];

        return null === $capability
            || \in_array($capability, $reported, true)
            || (null !== $request->prompt
                && self::appPromptsCover($capability)
                && \in_array(self::CAPABILITY_APP_PROMPTS, $reported, true));
    }

    /** Whether app prompts can stand in for the capability that a request names. */
    private static function appPromptsCover(?string $capability): bool
    {
        return null === $capability || str_starts_with($capability, self::SUBJECT_CAPABILITY_PREFIX);
    }

    /** The entry of `workKinds` that runs a request of $kind about a subject of $subjectType. */
    public static function workKindOf(string $subjectType, string $kind): string
    {
        return WorkSubject::CARD === $subjectType ? $kind : $subjectType.':'.$kind;
    }

    /** Whether a worker of the bridge can run the work kind on the account, by the last heartbeat. */
    public function accountRuns(string $account, string $workKind): bool
    {
        return array_any($this->accountsRunning($workKind), static fn (array $row): bool => $row['name'] === $account);
    }

    /**
     * Whether the bridge reports the kinds of every account and no account runs the work kind.
     * A claim of such work names no account, as the bridge answers it with no worker.
     */
    public function runsOnNoAccount(string $workKind): bool
    {
        if (null === $this->accounts) {
            return false;
        }

        return array_all($this->accounts, static fn (array $row): bool => isset($row['kinds'])) && [] === $this->accountsRunning($workKind);
    }

    /**
     * Whether an account that runs the work kind failed its check for the project, so the bridge skips that work of
     * the project. One failed variant of an experiment holds back the whole kind, as the bridge matches its entry.
     */
    public function failsProjectFor(string $projectId, string $workKind): bool
    {
        return [] !== $this->projectFailures($projectId, $workKind);
    }

    /**
     * The accounts that run the work kind and failed their check for the project, each with the reported reason.
     *
     * @return list<array{account: string, reason: string, temporary: bool}>
     */
    public function projectFailures(string $projectId, string $workKind): array
    {
        $failures = [];
        foreach ($this->accountsRunning($workKind) as $row) {
            foreach ($row['failedProjects'] ?? [] as $failed) {
                if ($failed['projectId'] === $projectId) {
                    $failures[] = ['account' => $row['name'], 'reason' => $failed['reason'], 'temporary' => $failed['temporary'] ?? false];
                }
            }
        }

        return $failures;
    }

    /**
     * The accounts with an expired login that would run the work kind. A bridge turns such an account off and then
     * reports neither its kinds nor app prompts, so this reads the account rows alone.
     *
     * @return list<AccountRow>
     */
    public function loginFailures(string $workKind, bool $runsAsAppPrompt): array
    {
        return array_values(array_filter(
            $this->accountsMatching($workKind, $runsAsAppPrompt),
            static fn (array $row): bool => 'failing' === $row['state'] && self::ACCOUNT_CAUSE_LOGIN === ($row['cause'] ?? null),
        ));
    }

    /**
     * The accounts with an expired login that would run the request.
     *
     * @return list<AccountRow>
     */
    public function loginFailuresFor(WorkRequest $request): array
    {
        return $this->loginFailures(
            self::workKindOf($request->subjectType, $request->kind),
            null !== $request->prompt && '' !== trim($request->prompt) && self::appPromptsCover($request->capability),
        );
    }

    /**
     * The accounts that list the work kind. A kind that no account lists and that the bridge does not map runs on the
     * account of its app prompts. A mapped kind that no account lists runs no agent, so it runs on no account.
     *
     * @return list<AccountRow>
     */
    private function accountsRunning(string $workKind): array
    {
        return $this->accountsMatching($workKind, true);
    }

    /** @return list<AccountRow> */
    private function accountsMatching(string $workKind, bool $orAppPrompts): array
    {
        $runs = array_values(array_filter($this->accounts ?? [], static fn (array $row): bool => self::accountLists($row, $workKind)));
        if ([] !== $runs || !$orAppPrompts || \in_array($workKind, $this->workKinds, true)) {
            return $runs;
        }

        return array_values(array_filter($this->accounts ?? [], static fn (array $row): bool => $row['appPrompts'] ?? false));
    }

    /**
     * Whether the account row lists the work kind. The card session entry also runs the session of an inbox item, and
     * a CLI up to 2.8.0 lists only `session` for it.
     *
     * @param AccountRow $row
     */
    public static function accountLists(array $row, string $workKind): bool
    {
        $kinds = $row['kinds'] ?? [];

        return \in_array($workKind, $kinds, true)
            || (self::INBOX_ITEM_SESSION === $workKind && \in_array(WorkRequest::SESSION_KIND, $kinds, true));
    }

    public function nameClashes(): bool
    {
        return null !== $this->requestedName && null === $this->name;
    }

    /** The name the bridge holds, or the tail of its id, because the head of a uuid v7 is a timestamp that two bridges can share. */
    public static function labelFor(Uuid|string $id, ?string $name): string
    {
        return $name ?? mb_substr(mb_strtolower((string) $id), -12);
    }
}
