---
title: "Command-line bridge"
description: "A Go binary that claims the work requests of the workflow and runs a Claude Code or Codex worker for each one. Preview."
---

`cli/` holds a small Go binary that closes the loop. The
[workflow](../using/workflows.md) of a board decides when work runs, and it
opens a work request for each piece of work. The bridge claims a request and
runs it. A worker runs on the harness of its account. On a Claude Code account
it is `claude -p --session-id <uuid> -- <prompt>`, with a new session id for
each worker. On a Codex account it is `codex exec`, as
[A Codex account](#a-codex-account) describes. It reads the card through the MCP, prints its
answer and exits. The bridge reports the exit code and the worker's structured
result, and posts the result of the request. An entry with
`action: interactive` opens an interactive session in a terminal instead, as
[Interactive action](#interactive-action) describes. An entry with
`action: command` runs a command with no agent, as
[Command action](#command-action) describes.
[Installing the CLI](../getting-started/cli.md) says how to install a release,
and `just cli-build` builds one from source. See
[`cli/README.md`](../../cli/README.md) for the commands, the flags and the file
format.

The configuration lives in `rules.yaml`, beside the CLI's `config.json`. Its
`work:` map names each kind of work the bridge runs, and what it runs for it.
The `projects` map gives each project the directory its workers run in. The
bridge refuses to start without the file. A file that still lists `rules:` or
an `experiments:` list fails to load, with a message that names the work map. The
bridge no longer matches events, so the event filters, `maxChain`, `resume` and
`maxResumes` are gone.

The bridge checks every project slug against the server before it subscribes,
and it stops on a slug you do not own. Its error then lists the slugs you own.
One bridge follows every project you own on one connection. It skips the work
requests of a project `rules.yaml` does not map, and logs that project once.

A project you create while the bridge runs reaches it with no restart. The
bridge skips that project until you map it in `rules.yaml` and run
`loupe bridge reload`. When a mapped project is deleted or stops being yours,
the bridge logs `project_gone` once, and runs no more work for it.

`loupe bridge reload` applies a changed `rules.yaml` to the running bridge. It
reaches the bridge over a local socket, `bridge-<hash>.sock` in the config
directory. The bridge parses the file and checks it against the server, and it
applies the file only when every check passes. A failed reload changes nothing,
and the command prints each problem and exits with status 1. A worker in flight
keeps running. A queued request stays when the new file still runs its kind with
the same action, and the bridge drops and logs the others.

`loupe bridge run -d` starts the bridge in the background and returns once the
bridge listens on its socket. The command runs the `loupe` binary again as a
detached process in a new session, and the log goes to `bridge.log` in the
config directory, or to `--log-file`. When the bridge ends at start, the command
prints why. When a bridge already reads the rule file, the command says so and
changes nothing. `loupe bridge stop` stops the bridge over the same socket. The
bridge ends its workers, sends their reports and exits, and the command returns
once the bridge has exited. It fails when no bridge reads the rule file.

One rule file serves one bridge, so a second `loupe bridge run` on the same file
refuses to start. Its error names the socket of the first bridge.

The `accounts` block of `rules.yaml` names the agent accounts that run the
workers, and `defaults.account` names the one an entry uses when it names none.
[Accounts](#accounts) gives the format, the model order and the permission
levels. A reload reads both again. The `--permission-mode` and `--model` flags
and the instance URL in `config.json` stay fixed until the bridge restarts. The `--max-workers` flag is deprecated and does nothing. Set
`maxWorkers` in `rules.yaml` instead. The bridge logs `max_workers_flag_ignored`
when it starts with the flag.

The optional `name:` key at the top of `rules.yaml` names the bridge. The web
UI shows the name in place of the bridge id. When the key is absent, the bridge
uses the host name of its machine up to the first dot, cut to 40 characters.
The default thus sends the host name to the server with each heartbeat. Set
`name: ""` to send no name, and the server then clears the name it holds. A
name holds at most 40 characters after trimming, and no control character. The
file fails to load for any other name, so the bridge refuses to start and a
reload fails. A reload sends the new name with the next heartbeat. Two bridges
of one account cannot hold one name, as
[The bridge name](../reference/bridge-heartbeat.md#the-bridge-name) says.

The optional `collect:` key at the top of `rules.yaml` turns the
[tool call report](#tool-calls) on or off. It is on when the key is absent.
Set `collect: false`, and the bridge sends no tool call and no timing of any
run. It also takes and sends no [host sample](#host-samples). A reload applies
a change to the key.

An `experiments:` block can split the runs of a worker entry between models or
accounts, as [Experiments](#experiments) describes.

The bridge authenticates with a token that carries the agent scope. `loupe
login` gets one through the OAuth device flow: it prints a link and a code, and
you choose **Allow** on that page. The CLI then refreshes the access token by
itself. There is no static token, so a machine where nobody can open a browser
cannot run the bridge. See [Connected apps](../using/connected-apps.md) for the
device flow. The token reaches `GET /api/v1/bridge/projects`, `POST /api/v1/projects`,
`GET /api/v1/bridge/events`,
`GET /api/v1/bridge/projects/{handle}/columns`,
`GET /api/v1/bridge/projects/{handle}/cards/{cardId}`,
`PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}`,
`PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}/tool-calls`,
`PUT /api/v1/bridge/projects/{handle}/interactive-runs/{sessionId}`,
`PUT /api/v1/bridge/bridges/{bridgeId}/runs`,
`PUT /api/v1/bridge/bridges/{bridgeId}/heartbeat`,
`POST /api/v1/bridge/bridges/{bridgeId}/work-requests/{workRequestId}/claim` and
`PUT /api/v1/bridge/bridges/{bridgeId}/work-requests/{workRequestId}/result`, and no
other endpoint.
The three run endpoints record the states and the tool calls of each worker
run, and the states of each interactive session, and the
[Worker run API](../reference/worker-runs.md) page covers them. The heartbeat
endpoint records that the bridge runs, and the
[Bridge heartbeat API](../reference/bridge-heartbeat.md) page covers it. The
same page covers the two work request endpoints. The firewall refuses a token that carries the
`site-review` or the `mcp` scope.

The handle is a project id or a project slug. A project name does not resolve.
The bridge reads the columns by the slug in `rules.yaml`.

A prompt holds validated identifiers, slugs and pull request values only, and
the bridge adds a fixed line that tells the agent to treat the card as data. A
work request also carries the context of its card: the number, the link and the
head commit of its pull request, the reason for a fix or a recovery, the
document that a revision works on, and the epic branch of the parent of the
card. The epic branch, such as `epic/852`, fills `{epicBranch}`. It is empty
when the card has no parent, or when the parent has no epic branch. The
workflow holds an epic child until its epic branch exists, so a set value names
a branch that exists. The bridge checks the shape of each value before it fills a
prompt or a command with it. [The work map](../../cli/README.md#the-work-map)
lists the placeholders.

The bridge is a supervisor. `maxWorkers` in `rules.yaml` bounds the workers
that run at once, three by default, and requests past the bound wait in a
queue. A card runs one worker at a time. A request for a busy card waits and
runs after that worker exits, so a later request for another card can start
first. A waiting request holds no claim, so another bridge can take it first.

When the server refuses a claim, the bridge remembers the request and ignores
its offers for a while. The wait is one minute. A lasting refusal (HTTP 422),
such as `account_unknown`, doubles the wait on each refusal in a row, up to 15
minutes. Any other failed claim starts the count again.
The bridge logs the wait as `retry_in_seconds` in `work_request_not_claimed`.
Other requests and other bridges are not affected. A restart, a successful
claim and a `loupe bridge reload` clear the wait. A lasting refusal also starts
an [update](#updates) check, at most once every 10 minutes.
Stopping the bridge drops whatever is still queued and logs the count, and each
card with its kind.

`workerPools` in `rules.yaml` splits `maxWorkers` into named pools, and a
worker entry takes its slots from one pool with `workerPool`. The reserved
`default` pool holds the slots the named pools leave, and serves each entry that
names no pool. A request waits only when its own pool is full, so a long run in
one pool never holds back the requests of another. A pool never borrows a free slot of another
pool. A reload that shrinks a pool stops no worker, and only holds back new
starts. Each run report names its pool in `workerPool`, and the heartbeat
reports the size and use of each pool in `workerPools`. The
[`cli/README.md`](../../cli/README.md) rule file reference gives the format and
the checks.

A project rename takes away the slug that `rules.yaml` maps. The bridge reads
`project.renamed` for that reason, and stops the work of the old slug until you
fix `rules.yaml` and run `loupe bridge reload`. A project that a JWT refresh no
longer lists stops its work too. The bridge logs `work_dead` for each. The
bridge names itself by a uuid it keeps in `config.json`.

The bridge reports every run to Loupe, from the moment it claims a work
request. A worker that finishes says so itself, by writing to the card through an MCP tool.
A worker that crashes, that a signal kills, or that never starts writes nothing
at all. A run that waits in the queue, or that the bridge sets aside, has no
worker to write anything. The bridge is the only witness of those runs.

The bridge gives each request it claims a new run id. It sends each state of the
run to `PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}` as the state happens.
One bridge follows several projects, so the handle is the id of the project of
the request. Each log line below goes with the state the bridge reports:

| Log line | State |
|---|---|
| `worker_queued` | `queued` |
| `worker_started` | `running` |
| `worker_finished` | `succeeded`, `blocked` or `unfinished` from the status for exit code 0, and `failed` for any other code |
| `worker_no_result` | `no-result` for exit code 0, and `failed` for any other code |
| `worker_failed` | `not-started` |
| `queue_dropped` | `dropped`, with the reason `shutdown`, `rule_dead` or `reload` |

Each report of a work run carries `workRequestId`, `workKind` and `ruleId`, the
id of the template rule that opened the request. A run that a person's resume or
rerun starts carries the kind of the run it continues.

The [Worker run API](../reference/worker-runs.md#the-states-of-a-run) page says
what each state means. The server adds `timed-out` and `lost` on its own. It
also sets `closed` on an interactive run, which no bridge holds.

A clean exit does not prove that the work finished. Every prompt asks for a
structured result. The bridge runs a Claude Code worker with
`--verbose --output-format stream-json` and `--json-schema`. claude prints one JSON line for each
step, and the bridge reads the first line of type `result`. A later `result`
line comes from a turn that a background task notification starts, and the
bridge ignores it. The bridge also reads the single JSON document of
`--output-format json`, so a run that an older bridge started still reports. The core schema requires `status`, which is
`finished`, `blocked` or `unfinished`, and a one-sentence `summary`. A worker with
no valid structured result logs `worker_no_result` at `ERROR`, and its record
carries `hasResult: false`. The stage skills still print a `STAGE RESULT:`
line, and the bridge does not read it. `cli/README.md` covers the schema in
full.

The core schema also takes an optional `reason`, a short code that says why
the run ended. The stage skills set it from the `[reason: <code>]` tag that ends
their `STAGE RESULT:` line. The bridge sends it as `resultReason`. The app keeps
a code it knows, stores `other` for a code it does not know, and stores nothing
when the field is absent. The worker run drawer shows the code. The reason
table in `plugins/loupe-lifecycle/skills/loupe-stage-product-design/references/stage-contract.md`
lists each code.

The core schema also takes an optional `title` and an optional list
`suggestedActions`. The `title` is one line that names the stop. The inbox uses it as the title
of the wait item, and falls back to the first sentence of the report when it is absent. Each
suggested action has an `action` key, a one-line `reason` and an optional `recommended` flag.
The bridge sends both fields in `resultFields`. The app keeps the built-in action keys it
knows, drops the other keys, and keeps three suggestions at most.
The [inbox](../using/inbox.md#titles-and-suggestions-from-the-agent)
shows the title, and uses a recommended suggestion as the main action.
A `run-command` suggestion also carries a `command` and an optional `proposedEntry`. The `command`
has the `entry` name, an optional `branch` and `params`. In the result schema, `params` is a list of
`name` and `value` objects, because the strict schema of Codex cannot hold a map with free keys.
The app also reads a map of names to values. The `proposedEntry` is the YAML of one command entry
without its name, at most 4,000 characters. The app drops a `run-command` suggestion with a
malformed `command`.

A worker that waits for a slow result, such as the checks of a pushed pull
request, calls the `run_wait` tool and ends with the status `unfinished`. Loupe
stores that run as `waiting` and resumes the same session when the wait ends.
The bridge resumes no run on its own. A run that ends `unfinished` posts `refused`
with its reason. A template whose `retryOn` lists `unfinished` retries the
request. The retry names the session to resume, and the bridge resumes it when this machine holds its
transcript.

A server older than the `unfinished` and `blocked` states refuses them with a
422. The bridge logs `report_failed` for that report and does not
retry it.

The bridge sets `CLAUDE_CODE_PRINT_BG_WAIT_CEILING_MS=0` for each worker. Without
it, `claude -p` ends a worker 600 seconds after its main turn when a background
subagent still runs, and exits 0. An operator who sets the variable, even to an
empty value, keeps that value.

At start, `loupe bridge run` removes the session variables of Claude Code from its own
environment: `CLAUDECODE`, `CLAUDE_CODE_SESSION_ID`, `CLAUDE_CODE_CHILD_SESSION`,
`CLAUDE_PID`, the messaging and bridge variables, and the like. It also removes the Loupe run
variables of an outer worker. Every worker, `before` command, hook and terminal window then
starts clean, so you can restart the bridge from a Claude Code session without the workers
turning transcript saving off. Settings such as `CLAUDE_CONFIG_DIR` stay.

The bridge also gives each worker a connect limit of 150 seconds for its MCP
servers. Claude Code waits 30 seconds by default, which is less than the
retries of `loupe mcp` can need. The bridge sets `MCP_TIMEOUT=150000`, and an
operator value, even an empty one, stays. For a Codex worker the bridge passes
`mcp_servers.loupe.startup_timeout_sec=150.0` and
`mcp_optional_startup_grace_ms=0`. The second setting stops Codex from hiding
the tools of a server that still starts after one second. A value of
`startup_timeout_sec` or `startup_timeout_ms` for the `loupe` server, or of
`mcp_optional_startup_grace_ms`, in `config.toml` or in the profile file, stays
and stops the matching setting of the bridge. Interactive sessions keep their
launch. A worker that still cannot connect reports `mcp-unreachable`, and the
[workflow](../using/workflows.md) retries the run.

Each outcome carries the tokens the worker process spent, per model, as the
`usage` field of the [Worker run API](../reference/worker-runs.md#usage). The
rest of this section covers a Claude Code worker.
[Codex metrics](#codex-metrics) covers a Codex worker. A worker that ends on its own prints `modelUsage` in its result line. The bridge
sends those counts with the source `reported`, and the cost claude computed.

claude's counts cover the whole session, so a resume would count the earlier
processes again. Before a resume starts, the bridge reads the last `cost-state`
line of the session transcript. claude writes that line as each process ends,
with the totals of the session. The bridge subtracts it from the counts the
resume prints, per model and per count, and a count never goes below zero. When
it cannot read the transcript, it sends the whole session marked `estimated`, so
a later reported count can replace it.

A killed process writes no `cost-state` line. claude restarts the session's
totals from the last line, so a resume after a killed process counts only its
own spend. The killed process keeps its own estimated report.

A worker the bridge kills prints nothing, and a worker that crashes can print no
result. The bridge then counts the assistant messages the process wrote to the
transcript after it started, in the session file and in the files of its
subagents. A streamed message repeats its entry, so the bridge counts each
message id once. It sends that sum marked `estimated`. With no transcript, the
run sends no `usage`, and Loupe reads its usage as unknown.

An estimate is low when claude made calls that write no assistant message. On
local transcripts, the sum matched claude's own counts for the main model. It
missed side calls, such as uncached calls to a second model.

The bridge finds the transcript at
`<config>/projects/<directory>/<session id>.jsonl`, where `<config>` is
`CLAUDE_CONFIG_DIR` or `~/.claude`. Subagent transcripts are in
`<session id>/subagents/` beside it. The bridge keeps the baseline in the run
record, so a run that a new image [adopts](#the-handover) reports the same way.

An estimate takes its cost from a price table in the bridge,
`cli/internal/transcript/prices.go`. The table holds Anthropic's list prices per
million tokens for input, output and cache reads, and the date they were read. A
cache write costs 1.25 times the input price for the five-minute cache, and 2
times for the one-hour cache. A model that is not in the table has a null cost,
and web search requests have no cost.

The bridge drops a usage the server would refuse, such as one with more than 20
models, and logs `usage_dropped`. The outcome still goes out.

`loupe usage backfill` sends the usage of worker runs that ended before the
bridge captured usage. It reads the `worker_started` lines of the bridge log
and the transcript of each session. It sends each session once, to the
[session usage report](../reference/worker-runs.md#reporting-the-usage-of-a-session),
with the login of `loupe bridge`. Each `worker_started` line is one process of
its session. The process ends at the first `worker_finished`, `worker_no_result`
or `worker_failed` line after it with the same card and rule, because a card
runs one worker at a time.

claude can write more than one `cost-state` line in a process, and each line
holds the session totals. A line belongs to the process that wrote the last
timed transcript entry above it. A process that ended on its own spent its last
line minus the line above its first line. The command sends that difference and
claude's own dollars, marked `reported`. A process with no line, or with timed
entries after its last line, was killed. The command sends the priced sum of its
messages up to its end, marked `estimated`.

A line or a message outside every process belongs to no process. That covers
the lines above the first process, and a resume by hand between the end of one
process and the start of the next. A process with no end line runs to the start
of the next. The command then prints a `warning` line for its session, because
the process can still run.

Run the command on the machine that ran the bridge, before claude deletes the
transcripts after about 30 days. Run it when the bridge has no worker in
flight, because a running process sends only what it spent so far. The command
skips a session that has no transcript, a run with no card, and a session
whose totals go down or do not follow the start order. `cli/README.md` lists
its flags and its output.

Each time the bridge connects to the hub, it sends the runs it holds to
`PUT /api/v1/bridge/bridges/{bridgeId}/runs`. A held run is one whose last state is
`queued`, `preparing`, `running` or `stopping`. Loupe marks `lost` each open or timed-out run
of that bridge that the list does not name. The bridge keeps its id across restarts, so
Loupe closes the open runs of a bridge that died when it next connects. The
inventory goes out after every state the
bridge queued before it.

Run reports and heartbeats go through one outbound queue, held in memory. Each
kind has its own delivery policy, and the kinds never wait on each other. Run
reports go out in order. A failed send waits one second, then
twice as long before each later attempt, up to sixty seconds. The bridge gives
up after ten attempts and logs `report_failed`.

When the bridge gives up on the closing state of a worker run, such as `failed`,
because Loupe was not reachable, it writes that report to an outbox directory
beside its cursor file and logs `report_kept`. The next connect sends the kept
reports, oldest first, before the run inventory. They take one place in the
queue together, and a retry starts at the first report Loupe did not answer.
The queue keeps two places for the kept reports and the inventory, so a queue
that an outage filled still takes them. A connect queues neither again while an
earlier copy still waits.
The bridge deletes a file when Loupe takes or refuses its report. A report that Loupe refused is never kept. A kept report that is
older than seven days is deleted, and the bridge logs `report_dropped`. A report
made for another Loupe instance or bridge id stays on disk and is never sent.
The result of a work request stays in memory only.

The bridge logs `report_folded` when Loupe answers 200 to a report the bridge
sends for the first time. For a state report, Loupe already held that state of
the run, so the report changed nothing.

Loupe answers 404 on both PUT endpoints when agent push is switched off. The
bridge reads a 404 as a refusal, as it reads every 4xx answer other than 408
and 429. It sends a refused report once, logs `report_failed`, and drops it.

Stopping the bridge with `Ctrl-C` or `SIGTERM` kills its workers, and those runs
are the ones only the bridge can report. An [update](#updates) kills no worker. So it gives each report one last attempt, in a window of five
seconds. It logs `report_dropped` with the count of the reports that miss the
window. A missing record therefore means "unknown", and never "the worker did
not run".

The bridge sends a heartbeat to `/api/v1/bridge/bridges/{bridgeId}/heartbeat` once at
start and then at the interval that `bridge.heartbeat_interval_seconds` gives,
60 seconds by default. The heartbeat names the projects the rule file maps and
the version of the bridge, and the state of its [update](#updates). The server
answers with the range of CLI versions it supports. A reload sends a heartbeat
at once with the new projects. The heartbeat has a latest-wins lane in the outbound
queue. A newer heartbeat replaces one that has not gone out, and a failed one
waits for the next interval. A slow or failing heartbeat never delays a run
report. A server with no heartbeat endpoint answers 404, and the bridge logs
`heartbeat_unsupported` once and keeps working.

There is no terminal UI. The bridge writes one JSON object per line to stdout
and to its log file, named by `--log-file`. Each line carries a stable `event`
key, so `jq` selects what you want. The log file is appended, so it is a history
across runs.

Each entry carries a `bridge` key with the bridge name: the `name:` of the rule
file, or the host name when the file sets none. Two bridges on one machine can
share one log file, and the key tells their entries apart.

### Log rotation

The bridge rotates its log once a day. The first entry of a new day moves the
file to a dated name, such as `bridge.2026-10-29.log` for `bridge.log`. The date
is the day of the last entry in the file. A log path with no extension gets the
date as a suffix. The bridge deletes each dated file that is more than 13 days
old, so it keeps about two weeks of history. The files keep mode 0600.

Several bridges can write one log file. Each entry takes a lock on `<log>.lock`,
so no bridge writes into a file that another bridge renamed.

Each bridge also writes `bridge-<hash>.state.json` beside its lock file. It
holds the name, the rule file, the log path, the process id, the CLI version
and the start time. The bridge never deletes it, so the log of a stopped bridge
stays easy to find.

### Read the log

`loupe bridge logs` prints the last entries of every bridge log on the machine,
merged by time. It reads the dated files after the live file.
`-n <count>` sets how many entries it prints, `--bridge <name>` keeps one
bridge, `--json` prints the lines as they are, and `-f` keeps reading. With
`-f`, a rotation loses and repeats no entry. The command reads local files and
needs no network. `loupe usage backfill` reads the dated files too, so a
rotation does not drop a session.

The bridge logs `connected` when the hub answers with an event stream, and
`stream_error` when a connection fails. A hub, proxy or login page that answers
200 with something other than `text/event-stream` is a failure. The error names
what arrived, such as `hub answered 200 with text/html (325 bytes), expected
text/event-stream`, and never the body. A stream that ends before the hub sent
any line, a heartbeat included, is a failure too. After a failure the bridge
waits before it connects again. The wait starts at 1 second and doubles up to 30
seconds. Only a stream that delivered a line resets it to 1 second.

The bridge logs `stream_closed` when a stream that delivered a line ends with no
error. `lived_s` is how long the stream stayed open, in seconds, and `events` is
the number of events it received. The hub closes each subscription on purpose
before its write timeout ends, so a clean close is normal. The hub of Loupe keeps
a subscription open for up to one hour. The subscriber token of the bridge also
lives one hour, so expect a `stream_closed` line every 48 to 60 minutes. The
bridge then connects again at once and catches up on what it missed.

The bridge logs `event_dropped` for an event it receives and does not act on.
`reason` says why. `unknown_type` is a type this bridge version does not know,
and the bridge logs it at warning level once per type, so a person knows to
update the bridge. `other_bridge` is a command for another bridge of the same
account, such as the answer to an ask of a session on another machine. The
bridge logs it at info level each time.

The bridge needs a Mercure hub to have anything to subscribe to.

## Accounts

An account is one login of an agent tool that runs workers. The `accounts`
block of `rules.yaml` names each account, and `defaults.account` names the
account of an entry that names none. A work entry and a variant of an
[experiment](#experiments) can set `account` to use another one. This account
is the agent login, and [Agent account](#agent-account) is the GitHub user
that pushes.

```yaml
envFile: ~/loupe/common.env

accounts:
  claude:
    harness: claude-code
    model: opus
  work:
    harness: claude-code
    configDir: ~/.claude-work
    model: claude-sonnet-5-5
    permissionMode: auto
    envFile: ~/loupe/work.env

defaults:
  account: claude
  permissions: workspace

work:
  tech-design:
    prompt: Use the loupe-stage-tech-design skill for card {cardNumber}.
  implement:
    account: work
    permissions: full
    prompt: Use the loupe-stage-implementation skill for card {cardNumber}.
```

| Field | Required | Purpose |
|---|---|---|
| `harness` | yes | The agent tool of the account, `claude-code` or `codex` |
| `configDir` | no | The Claude Code config folder of the account. The bridge sets `CLAUDE_CONFIG_DIR` to it for each run. A `codex` account refuses it |
| `codexHome` | no | The Codex home folder of a `codex` account. The bridge sets `CODEX_HOME` to it for each run. A `claude-code` account refuses it |
| `profile` | no | The Codex profile of a `codex` account, which names the file `<profile>.config.toml` in the Codex home folder. A `claude-code` account refuses it |
| `model` | no | The model of the account's runs, when the entry or the variant names none |
| `permissionMode` | no | A permission mode of the harness, when the entry or the variant names no level. For `codex` it is `read-only`, `workspace-write` or `danger-full-access` |
| `envFile` | no | An [environment file](#environment-files) that each run of the account reads |
| `stopAt` | no | The use of a window, in percent, at which Loupe stops new work on the account. A whole number from 1 to 100. The default is 95 |

An account name is 1 to 40 lowercase letters, digits and hyphens, and starts
with a letter. A file declares at most 50 accounts. `configDir`, `codexHome` and `envFile` are absolute paths or start with `~/`. A `profile` is 1 to 64 letters, digits, dots, underscores and hyphens, and starts with a letter or a digit.
Neither path has to exist when the file loads. `defaults.account` is required,
and it names an account of the block. The bridge refuses the file at start, and
a reload fails, when an entry names an account that the block does not declare.
The keys `defaults.model` and `defaults.permissionMode` and the `permissionMode`
of an entry are gone, and a file with `accounts` refuses them.

### Model and permissions

A run takes the first model that this list sets:

1. the `model` of the variant or the entry
2. the `model` of the account
3. the `--model` flag of `loupe bridge run`
4. the default of the harness, because the bridge passes no `--model`

`permissions` sets a permission level, on an entry, on a variant or in
`defaults.permissions`. The harness maps each level to a mode of its own:

| Level | Claude Code mode | Codex sandbox |
|---|---|---|
| `read-only` | `plan` | `read-only` |
| `workspace` | `auto` | `workspace-write` |
| `full` | `bypassPermissions` | `danger-full-access` |

A worker run takes the first mode that this list sets:

1. the level of the variant or the entry
2. the `permissionMode` of the account, which is a native mode of its harness
3. the level in `defaults.permissions`
4. the `--permission-mode` flag of `loupe bridge run`

A worker on a `codex` account that none of these set runs in the `workspace`
sandbox. The own default sandbox of Codex has no network, so a worker could not
reach the forge.

The `--model` and `--permission-mode` flags name Claude Code values. A run on a
`codex` account ignores both.

A variant with no `account` or no `permissions` takes the value of its entry.
An [interactive entry](#interactive-action) takes its mode from its own
`permissions` only. The model order is the same for it. The bridge log names
the mode that ran in the `permission_mode` field. The `worker_started` line
holds it for a run outside an experiment, and `worker_variant` holds it for an
experiment run. The `run.json` file of the run holds it as `permissionMode`. The run page in
Loupe does not show it.

Each run records its harness, its account and its model in Loupe. That holds
for worker runs and for interactive runs.

### Environment files

The top-level `envFile` and the `envFile` of an account name files of
environment variables for each agent run. A file holds one `KEY=VALUE` pair on
each line. A line can start with `export `, and a line that starts with `#` is
a comment. The bridge removes one pair of matching quotes around a value, and it
expands nothing.

The bridge reads the files at the start of each run, so a change needs no
reload and no restart. It reads the global file first, then the file of the
account, so the account value wins. A missing file or a bad line fails the run
before it starts. The reason names the file and the line, and never a value.

An environment file cannot set the config folder variable of its harness, which
is `CLAUDE_CONFIG_DIR` for `claude-code` and `CODEX_HOME` for `codex`. The run
fails when one does. Set `configDir`, or `codexHome`, on the account instead. An interactive launch writes the
variables into its launch script, because the terminal does not take the
bridge's environment. The script is readable by its owner only, and it deletes
itself when it runs.

### Worker environment

A worker does not get the whole environment of the bridge. The bridge builds the
environment of each worker from three sources: a base list of names, the
`passEnv` names of the rule file, and the [environment files](#environment-files)
of the run. Every other inherited variable stays out. The bridge adds its own
run variables, such as the session id, after the filter.

The base list holds these names:

- Process basics: `PATH`, `HOME`, `USER`, `LOGNAME`, `SHELL`, `TMPDIR`, `TERM`,
  `COLORTERM`, `NO_COLOR`, `LANG`, `LC_*`, `TZ`, `XDG_*` and
  `__CF_USER_TEXT_ENCODING`.
- Network: `HTTP_PROXY`, `HTTPS_PROXY`, `NO_PROXY`, `ALL_PROXY` with their
  lowercase forms, `SSL_CERT_FILE`, `SSL_CERT_DIR` and `NODE_EXTRA_CA_CERTS`.
- Tools: `DOCKER_HOST`, `DOCKER_CONTEXT`, `DOCKER_CONFIG`, `HOMEBREW_PREFIX`,
  `HOMEBREW_CELLAR` and `HOMEBREW_REPOSITORY`.
- Git: `GIT_AUTHOR_NAME`, `GIT_AUTHOR_EMAIL`, `GIT_COMMITTER_NAME` and
  `GIT_COMMITTER_EMAIL`. `SSH_AUTH_SOCK` passes only to a worker that has no
  [bridge credentials](#credentials-for-workers).
- Loupe: `LOUPE_CONFIG` and `LOUPE_URL`.
- The harness. A Claude Code worker gets `ANTHROPIC_*`, `CLAUDE_*` and
  `MCP_TIMEOUT`. A Codex worker gets `OPENAI_*` and `CODEX_*`.

`GIT_CONFIG_COUNT` and its `GIT_CONFIG_KEY_n` and `GIT_CONFIG_VALUE_n` entries
are not in the list, because a value can hold a token.

A tool that needs another variable fails until you add it. Add it in one of two
ways. A top-level `passEnv` list names variables that every worker gets. A name
that ends in `*` is a prefix. An account cannot set `passEnv`.

```yaml
passEnv: [JAVA_HOME, GIT_CONFIG_*]
```

A secret that only one account needs belongs in the env file of that account.
Env file values always reach the worker.

The whole bridge also restarts once on the filtered environment: when it
starts, it runs itself again in place, with the base lists of both harnesses, the
`passEnv` names and the variables that only the bridge reads. The process id and
the lock stay the same. `before` commands, command actions and hooks therefore
see the filtered environment as well. A process of the same user can read the
start environment of another process with `ps -E`, so a worker cannot read a
secret from the bridge, unless the name is in the base list or in `passEnv`.

The bridge logs `worker_env_dropped` at start and at each reload. It lists the
variables that a worker loses for each harness, in `claude_code` and `codex`, and
never a value. A name such as `OPENAI_API_KEY` can show under `claude_code` only,
because a Codex worker still gets it. A bridge that is already running
cannot get a dropped variable back. A reload that adds a `passEnv` name logs
`pass_env_needs_restart`, and changes nothing for that name. A reload that
removes a `passEnv` name the bridge holds fails at the `passEnv` stage and
changes nothing, because the process image keeps the value and `ps -E` shows it.
Restart the bridge to remove the name. Put the value in an
env file and run `loupe bridge reload`, or restart the bridge from a shell that
holds the variable while no worker runs. A name that you write before
`loupe update` reaches the new bridge, because the handover passes the old
environment on.

This list limits the environment of a worker and nothing else. The worker still
runs as your OS user. It can read every file that you can read, such as env files,
the CLI token store and Terraform state. It can also read the environment of a
running worker of another account. Keep production state and secrets off a host
that runs a bridge. To keep accounts apart, use a separate OS user for each.
The `env` block of the Claude settings file reaches the worker through Claude
Code itself, so the bridge cannot filter it.

### A second Claude Code account

Claude Code keeps a separate Keychain login for each config folder. So each
account with its own `configDir` logs in once. Run
`CLAUDE_CONFIG_DIR=~/.claude-work claude` with the folder of the account. Then
type `/login` in that session.

A Claude Code worker needs no `loupe` MCP server and no Loupe skills in its
config folder. The bridge passes the skill packages of the project with
`--plugin-dir`, and the `loupe` server with `--mcp-config`, when it starts the
worker. The server that the bridge passes wins over an entry of the same name in
the config folder or the repository. A resumed worker keeps the package
versions it started with, while the store still holds them. The bridge picks
the highest version of each package that meets `minCli` and whose `requires` the
store can meet, and a lower version when a higher one does not fit. The bridge
deletes a version 30 days after a newer one replaced it, unless a running worker
or an interactive session started with it, or a new worker of a project would
still get it. The bridge finds a running session in the process list of the
machine. When it cannot read that list, it deletes nothing until the next hourly
pass. The bridge writes the package versions of each session to
`<config dir>/skills/.records/`. When it cannot write that file, the run or the
interactive session does not start, and the run shows the reason.

A running bridge also [updates the skill packages](#skill-package-updates) by
itself, and it never restarts a worker for that.

A release of the bridge unpacks its starting copy of the packages when it starts.
When the store then holds no package, a Claude Code run or interactive session
does not start, and the run shows the reason. Fix that reason and restart the
bridge. A development build has no starting copy, so its worker uses the plugins
of its account.

### A worker account with its own plugins

Each worker runs `claude -p` with your user settings, so it loads every plugin
that you installed for interactive work. Some plugins start each session with
instructions that suit a person at a terminal, such as a block that tells the
agent to ask questions. A worker never asks a question. A worker account with
its own config folder loads only the plugins that you choose. Your interactive
sessions keep all of them, and the bridge needs no code change.

The steps below use the account name `claude-worker` and the folder
`~/.claude-worker`. Use other names if you like.

1. Log in once. Run `CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login`.
   Typing `/login` inside `CLAUDE_CONFIG_DIR=~/.claude-worker claude` also works.
2. Install the plugins that workers keep. Run each command with
   `CLAUDE_CONFIG_DIR=~/.claude-worker` in front. First add the marketplace
   with `claude plugin marketplace add <marketplace>`. Then run
   `claude plugin install <plugin>@<marketplace>` for each plugin. Editing
   `enabledPlugins` by hand does not install the plugin files.
3. Copy the other settings you want from `~/.claude/settings.json` into
   `~/.claude-worker/settings.json`, such as `model` and the `env` block. Leave
   out display keys such as `statusLine`. The `env` block can hold tokens, so
   keep the folder readable by you only.
4. Give the folder your personal instructions without a second copy. Make
   `~/.claude-worker/CLAUDE.md` hold one line, `@~/.claude/CLAUDE.md`. Then link
   the two folders: `ln -s ~/.claude/rules ~/.claude-worker/rules` and
   `ln -s ~/.claude/skills ~/.claude-worker/skills`. A later edit of the main
   file then reaches workers at once. Step 6 checks both links. When the
   `rules/` link does not load, import each rule file with its own line in
   `CLAUDE.md`. When the `skills/` link does not load, copy the folder.
5. Edit the rule file. Add the account, and make it the default:

   ```yaml
   accounts:
     claude:
       harness: claude-code
     claude-worker:
       harness: claude-code
       configDir: ~/.claude-worker
   defaults:
     account: claude-worker
   ```

   Add `account: claude` to each interactive entry that names no account, so
   your sessions keep every plugin. Entries on a `codex` account do not change.
   Then run `loupe bridge reload`.
6. Check the setup:
   1. `loupe status` shows `claude-worker` as passing.
   2. `CLAUDE_CONFIG_DIR=~/.claude-worker claude plugin list` lists only the
      plugins you chose.
   3. The next worker run loads no unwanted plugin block and can call a Loupe
      tool such as `card_get`.
   4. A session on the account can name a rule from `rules/`.
   5. The same session lists a skill from `~/.claude/skills`.

Run history records the account of each run, so runs before the switch show
`claude` and runs after it show `claude-worker`. A resume keeps the account of
the run it continues. `loupe usage backfill` reads transcripts from the
`CLAUDE_CONFIG_DIR` of its own shell, so set `CLAUDE_CONFIG_DIR=~/.claude-worker`
to backfill worker runs.

A plugin update in the main folder does not reach the worker folder. Update the
plugins of both folders.

### A Codex account

An account with `harness: codex` runs its workers with `codex exec`. The bridge
is tested with Codex 0.155.1, and needs `codex` on the `PATH` of the account.

```yaml
accounts:
  openrouter:
    harness: codex
    codexHome: ~/.codex
    profile: openrouter
    model: openrouter/free
    envFile: ~/loupe/openrouter.env
```

The profile `openrouter` is the file `~/.codex/openrouter.config.toml`:

```toml
model = "openrouter/free"
model_provider = "openrouter"

[model_providers.openrouter]
name = "OpenRouter"
base_url = "https://openrouter.ai/api/v1"
env_key = "OPENROUTER_API_KEY"
wire_api = "responses"
```

The profile names the variable in `env_key`. Put that variable in the
`envFile` of the account, such as `OPENROUTER_API_KEY=...`. An account with no
`profile` uses the login of the Codex home folder, which `codex login` makes.
A profile whose provider uses the OpenAI sign-in also uses that login.

The bridge passes the result schema to Codex with `--output-schema`, in the
strict form that the OpenAI API needs. Each object sets `additionalProperties`
to `false` and lists every property as required. An optional field, such as
`reason` or a field of `resultFields`, also takes `null`. The bridge reads a
`null` field as a field the worker did not set.

Each permission level maps to a sandbox of Codex. The `workspace` level
turns the network on. It also adds the git folder of the main repository as a
writable folder, because a worker in a git worktree keeps its index and refs
there. The `read-only` level turns the network off. The `full` level starts
Codex with `--dangerously-bypass-approvals-and-sandbox`, so Codex runs no
sandbox.

Codex does not read the Loupe tools until you add the MCP server to the Codex
home folder. Run this once for each Codex home folder:

```sh
CODEX_HOME=~/.codex codex mcp add loupe -- loupe mcp
```

The [account check](#account-checks) fails when the server is missing. A worker
without the Loupe tools cannot read its card.

Codex gets the Loupe skills as plugins, one for each package. `loupe init`
installs them in each Codex home of the rule file, from the copy in the CLI
and with no network. The bridge keeps them current. It installs a new version
in a home only when no worker runs on that home, and it tries again at the
hourly check. `loupe status` shows a home that waits. A worker that starts during
an install waits until the install ends. The bridge hides the skills of the
packages that a project does not use, with `skills.config`. A resumed Codex run
gets the newest version of each package.

When a project names a package that the store cannot give to Codex, the
[account check](#account-checks) fails that project with the fix `loupe update`,
and the bridge refuses to start a worker of that project.

A Codex home that `loupe init` set up before the plugins existed holds the
Loupe skills in `~/.agents/skills/`. The bridge installs the plugins in each
Codex home of the rule file. When no worker runs on any of those homes, it moves
each folder that carries the name of a plugin skill to `skills/backup/<date>/` in
the config folder. Codex would otherwise show each skill twice. Any other folder
stays, also one whose name starts with `loupe-`. The
[account check](#account-checks) accepts the old folders until then, and
afterwards it fails for a missing plugin, with the fix `loupe init`.

Codex starts an MCP server with a fixed set of environment variables, so
`LOUPE_SESSION_ID` on the `codex` process does not reach `loupe mcp`. The bridge
therefore passes the run id with `-c mcp_servers.loupe.env.LOUPE_SESSION_ID=<run id>`,
on a worker, a resume and an interactive launch. That key adds one variable, and
keeps the `env` and `env_vars` that your config sets. Without it, Loupe refuses a
tool that only a worker of the card can call, such as `agent_review_submit`.

`codex exec` runs with the approval policy `never`. At the `workspace` and
`read-only` levels, Codex refuses a Loupe tool call that needs approval. Add
this line by hand under `[mcp_servers.loupe]` in the profile file or in
`config.toml` of the Codex home folder:

```toml
[mcp_servers.loupe]
default_tools_approval_mode = "approve"
```

The check reads the home folder only. It does not read a `.codex/config.toml` in a
project, because Codex does not print the effective approval mode. A project file that
sets another mode can still block the Loupe tools.

A run at the `full` level works without the line. The account check still asks for it,
because the check does not know the levels of the rules. The bridge passes no approval override.

After each run, the bridge checks that Codex used the provider that the profile
names. A run on another provider fails with the message `codex ran on provider X
but profile P names Y`.

#### Prices from OpenRouter

A Codex run on OpenRouter has no price from the bridge. Loupe reads the billed
cost of the run from OpenRouter instead, because a list price is not the price
of the provider that served the run. The bridge finds such a run by the
`base_url` of its provider. The run is on OpenRouter when the host of that URL
is `openrouter.ai`. The provider name comes from the profile file first, then
from `config.toml`, and so does its `base_url`. The bridge reads them once,
when the run starts, so a profile change during the run does not change how
the bridge reports it.

For such a run, the bridge adds this override to `codex exec`, and to the
`codex` command of an interactive session. `<provider>` is
the name of the provider table and `<run key>` is the id of the run:

```text
-c model_providers.<provider>.http_headers.x-session-id="<run key>"
```

OpenRouter groups the requests of the run in one session with that header.
Codex keeps the headers that your profile sets. The bridge then reports the run
with token counts, no cost, and the cost source `openrouter`. A preset such as
`deepseek/deepseek-v4-flash@preset/relace-only` needs no price row for this.
An interactive Codex session on OpenRouter sends the header too, and keeps the
bridge price.

To run the workers of an account on a preset, follow these steps:

1. Create the preset on the [presets page](https://openrouter.ai/settings/presets/new)
   of OpenRouter, such as `relace-only` with Relace as its only provider.
2. Set `model` in the account of `rules.yaml` to the model and the preset,
   such as `deepseek/deepseek-v4-flash@preset/relace-only`.
3. Set the same value as `model` in the profile file of the account.
4. Run `loupe bridge reload`.

```yaml
accounts:
  openrouter:
    harness: codex
    codexHome: ~/.codex
    profile: openrouter
    model: deepseek/deepseek-v4-flash@preset/relace-only
    envFile: ~/loupe/openrouter.env
```

A gateway on another address is not found. Run `loupe update` on each bridge
host, because an older bridge sends no header and keeps the old pricing.

For a run that is not on OpenRouter, the bridge prices a Codex run only for a
model that its price table lists. A model that the table lacks has an unknown
cost. Add `openRouterPrices: true` at the top of `rules.yaml` to price the
models of OpenRouter too:

```yaml
openRouterPrices: true
```

The key is off when absent. Once on, the bridge reads the public list at
`https://openrouter.ai/api/v1/models`. It needs no key, and the host of the
bridge needs egress to `openrouter.ai`. A fetch times out after 10 seconds.

- The bridge saves the list in `openrouter-prices.json` in the config folder.
- A saved list younger than 24 hours replaces the call, so the bridge makes at most one call a day.
- The bridge checks the list at start, after a reload, and once an hour.
- A failed fetch never stops the bridge. The bridge uses an older saved list when one exists. Otherwise the cost of the model stays unknown.
- A model of the built-in table keeps its built-in price.
- A reload that removes the key empties the fetched prices, and the cost of those models is unknown again.
- A tier that omits the cache price keeps the cache price of the base tier.

Some models charge more for a long prompt. The list gives such a model a price
for each size of prompt. The bridge prices each reply at the price for the size
of its own prompt. A free model costs 0, which is not the same as unknown.

The bridge gives each run its own id, and Codex picks its own thread id. The
bridge keeps the pair in the `codex-threads` folder of its config folder, so
`resume` continues the right thread.

#### Codex metrics

A Codex run reports the same metrics as a Claude Code run. The bridge reads
them from the session file of the run in `<codexHome>/sessions/`, and from the
session file of each subagent, which Codex writes beside it:

1. The tool calls are the function calls and the custom tool calls of the
   files. A call of a subagent counts as made by a subagent.
2. The signatures of a shell call come from the commands that Codex ran inside
   it.
3. A `spawn_agent` call lasts until the last line of the session file of its
   subagent.
4. The peak context is the largest input of one reply of the main thread.
5. The tokens and the cost add the tokens of each subagent.

Codex does not document the session file, so a new Codex release can change
it. When the bridge cannot read the file of the run or of one subagent, the
tool calls, the timing and the peak context of the run are unknown, never zero.
The tokens then come from the total that Codex prints, which leaves out the
subagents.

Limits of this release:

- The cost of a Codex run is empty for a model that no price list holds, and
  for a run on OpenRouter, as [Prices from OpenRouter](#prices-from-openrouter)
  says.
- The `effort` of a work request does not reach Codex.

### Account checks

The bridge checks each account that the `accounts` block of `rules.yaml`
declares, when it starts and on each `loupe bridge reload`. It also checks an
account that no rule uses. A running bridge checks a failing account again, as
[Rechecks](#rechecks) says. A check of a Claude Code account asks two
questions:

1. Is `claude` on the `PATH` of the account, which an env file can set? A
   relative `PATH` entry counts from each project folder, as it does for a
   worker.
2. Does `claude auth status` pass with the environment of the account? That
   environment is the env files of the account and its `CLAUDE_CONFIG_DIR`. A
   key such as `ANTHROPIC_API_KEY` in an env file also passes. A CLI newer than
   2.10.3 also reads `loggedIn` and `loginExpiresAt` from the answer. The check
   fails when `loggedIn` is `false` or when `loginExpiresAt` is in the past. An
   answer that the bridge cannot read leaves the exit status to decide.

A CLI newer than 2.10.3 also keeps the `loginExpiresAt` of each Claude Code
account. It reads the date from the same `claude auth status` call, and reads no
other new field. The heartbeat sends the date as `loginExpiresAt`, in UTC with
no fraction, such as `2026-12-19T18:17:58Z`. A Codex account has no date. 3 days
before the date, Loupe opens a
[login expiry notice](../using/inbox.md#a-login-near-its-expiry) in the inbox of
each project that the bridge follows. These rules apply to the date:

- A check that reads no status keeps the last date. That is a check with no
  `claude`, or an `auth status` that fails or does not answer in time. It is
  also an answer that the bridge cannot read, or a `loginExpiresAt` that is no
  date.
- A status that the bridge reads and that holds no date removes the date.
- A reload keeps the date of an account whose harness and config folder do not
  change, until a check reads a new status. It drops the date of an account that
  it removes, or that moves to another config folder or harness.
- A restart or a handover to a new binary keeps no date. Only a check of the new
  process can give it one.

The check does not look for the `loupe` MCP server or the Loupe skills. The
bridge gives each Claude Code worker the skill packages of its project and the
`loupe` MCP server when the worker starts, so a worker account needs neither.

A check of a Codex account asks these questions:

1. Is `codex` on the `PATH` of the account?
2. Does the `codexHome` folder exist, when the account sets one?
3. Does the profile file exist, when the account sets a `profile`? If it does,
   the variable named by `env_key` in the profile must hold a value in the
   environment of the account.
4. Does `codex login status` pass? The check asks when the account sets no
   `profile`. It also asks when the profile names no `env_key` and its provider
   uses the OpenAI sign-in. That is the default `openai` provider, or a provider
   table with `requires_openai_auth = true`. A local provider such as `ollama`
   needs no login.
5. Does Codex see the `loupe` MCP server in each project folder? The check runs
   `codex [-p profile] mcp get loupe --json` there.
6. Does the Codex home hold each Loupe plugin that a project needs, and is it
   enabled? A project also fails when the skill store holds no Codex version of a
   package that it needs. The check reads the plugin list with
   `codex plugin list --json`. It reads no list when the old Loupe skill folders
   of the user home stand in for the plugins.

The MCP check fails in these cases:

- The account has no `loupe` server. Run
  `CODEX_HOME=<home> codex mcp add loupe -- loupe mcp`.
- The server is not `loupe mcp` over stdio, for example a server with a URL.
- The server is disabled.
- `loupe` is not on the `PATH` of the account.
- The command takes more than 10 seconds.
- The server has no `default_tools_approval_mode = "approve"` under
  `[mcp_servers.loupe]`. Add the line by hand, as
  [A Codex account](#a-codex-account) describes.

A failing account turns off its own entries only. An entry is off when its
account, or the account of a variant of an experiment that covers it, fails. Every other entry keeps
running, and a request for an entry that is off waits, as it does when no
bridge takes it. The log line `account_failed` names the account, the reason
and the detail. The heartbeat sends each account with its harness, its state
and a short reason, and the Agents page in Loupe shows them. The heartbeat also
marks a failure that is only a timeout, as [Rechecks](#rechecks) says. A path,
an email or a key never leaves the machine. `loupe status` runs the same checks.

A problem in one project fails only that project. The account stays ready for
its other projects, and the log line is `project_failed`. An entry is off for
that project when its account, or the account of a variant of an experiment that
covers it, fails the project. An app prompt is off when the default account
fails the project. A request for that work waits with no capable bridge. The
Agents page and `bridge_list` name the failed project that the viewer can read,
and they count the others.

The Agents page and `loupe status` mark an account that no rule uses as unused.
A failing unused account turns off no rule. Only a failing account that a rule
uses makes `loupe status` exit with a non-zero code.

#### Rechecks

A running bridge checks each failing account again after a wait, also an account
that fails for single projects only. A bridge on CLI 2.10.0 or earlier checks
again only on a reload or a restart.

A CLI newer than 2.10.3 also checks every declared account once a day, to read
the `loginExpiresAt` of each login. A new login moves that date, and no recheck
looks at a ready account. This daily check changes dates only. It turns no
account on or off, changes no reason, runs no probe and logs no failure. The
bridge sends a heartbeat at once when a date changed.

The daily check is due 24 hours after the bridge starts, and then 24 hours after
the last one that the bridge kept. The bridge reads the wall clock for this, at
the end of each recheck wait, also when no account fails. So the time that a
machine sleeps counts, and the check runs soon after the machine wakes. A clock
that goes back also makes it due. A recheck and the daily check never run at the
same time. The bridge drops the result of a daily check that ends while a reload
runs. It also drops the result when a reload applied during the check. A dropped
check stays due, so the bridge runs it again at the end of the next recheck
wait. `loupe bridge reload` reads each date at once.

A check command that does not answer in time is often a temporary fault. Each of
these account checks sets the wait for the next recheck:

- The bridge checks the accounts at the start.
- The bridge checks the failing accounts at each recheck.
- The bridge checks the accounts at each `loupe bridge reload` that it applies.

The wait is 30 seconds when a command in the check of a failing account does not
answer in time. This is also true when another problem is a real fault, such as
a project with no `claude` on its `PATH`. In all other cases, the wait is 5
minutes. A timeout in an account that a recheck heals completely does not make
the wait 30 seconds. The start does not wait for a recheck.

A recheck after a 30-second wait checks every failing account, also one that has
only real faults. The number of 30-second rechecks has no limit. A bridge on CLI
2.10.1 to 2.10.3 uses the 30-second wait only after the check at the start.

A recheck only turns work on. It also keeps the new date of each login that it
reads. [An expired login](#expired-logins) is the one
fault that a run can find. When an account or a project passes, the bridge
turns its entries on and sends a heartbeat at once. Loupe then offers the
waiting requests to the bridge, with no reload. An account or a project that is
ready stays ready, so a fault that starts while the bridge runs shows only after
a reload or a restart. When a recheck stops before the project checks, such as
on a lost login, the failed projects keep their old state.

The log line `account_recovered` or `project_recovered` names each part that
passes again. A part that still fails gets a new `account_failed` or
`project_failed` line only when its reason or its temporary mark changes.

The heartbeat can mark a failed account, or a failed project, as temporary. It
does so when each problem of that part is a check command that did not answer in
time. A timeout beside a real fault in the same part gives no mark. The heartbeat sends the mark
as [`temporary`](../reference/bridge-heartbeat.md) only when it is true. A
recheck that changes only the mark also sends a heartbeat at once. For a marked
project, the [notice](../using/inbox.md#notices) and the Agents page say that
the check timed out. They also say that the bridge checks it again within 5
minutes. A bridge on CLI 2.10.3 or earlier sends no mark.

Run `loupe bridge reload` to check at once. A reload does not wait for a recheck.
When the bridge applies the reload, a new wait starts, and the check of the
reload sets its length. The reload runs no extra recheck. A reload that fails
before the bridge applies it does not change the wait.

### Expired logins

This needs a CLI newer than 2.10.3. A Claude Code login can reach a time limit.
Then each run on the account fails until a person logs in again. A run counts as
such a failure when all of these are true:

- It ended with no good result and no structured result.
- It made no assistant turn. The message that Claude Code writes for the failure
  is no turn.
- A line of its output starts with `Failed to authenticate:` and names
  `claude auth login`.

A usage limit counts first. Another authentication error keeps the retries of a
failed run. A Codex run never counts.

The bridge then does these things:

1. It gives the work request back with the cause `login-expired`, so Loupe
   spends no retry. The run reads **Stopped at an expired login**.
2. It turns the account off and logs `account_failed`. It drops the queued
   offers of the account.
3. It sends a heartbeat at once. The account reads `failing` with the reason
   `login expired` and the cause `login`.

A resumed run has no work request to give back, such as the resume of a closed
inbox ask. When it fails in the same way, it reads as a failed run. The bridge
still turns the account off. Resume that run again after you log in.

A resume that waits in the queue for the account stays there. It starts when the
account works again, with no action from you. Other runs of its card do not wait
for it. The queue keeps it through a reload and a handover to a new binary. A
reload that removes its account drops it at once. A reload that stops running
its kind drops it when the account works again. These limits apply:

1. The bridge still refuses a resume that arrives while the account is off.
2. A restart or a shutdown drops a waiting resume.
3. The bridge stays busy while a resume waits. It also refuses the rerun of a
   command on that card.

A check that reads an account as not logged in also gives the cause `login`.

`claude auth status` can pass on a login that the service refuses. So an account
that a run turned off needs two things at the next [recheck](#rechecks).
`claude auth status` must pass, and then one probe run must succeed. A timeout of
such an account does not shorten the wait to 30 seconds, and its row carries no
temporary mark. A row with the cause `login` never carries the mark.
`loupe bridge reload` runs both at once. The probe runs in an empty temporary
folder, with the environment of the account:

```bash
claude -p --model haiku --tools "" --strict-mcp-config \
  --system-prompt "Reply with the word ok." --output-format json \
  --no-session-persistence --max-budget-usd 0.01 -- ok
```

The account comes back only when the result has the subtype `success` and no
error. The probe uses a small model with no tools, because a run with the
default model costs more than the cap. The probe has 60 seconds at most, and
less during a reload. Any other end keeps the account off until the next check.
The log line `account_probe_failed` says why.

A handover to a new binary keeps this state. A restart does not, so the next run
on a dead login turns the account off again.

An older Loupe refuses the cause `login-expired`. The bridge then settles the
request as refused with the reason `failed`, reports the run as failed, and
keeps the account off.

#### The fix command

Run `loupe bridge accounts` on the machine of the bridge. It prints each account
of each running bridge. An account that waits for a Claude Code login has a line
such as this one:

```text
    Fix: CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login
```

Run that command. The bridge takes the work back within 5 minutes, or at once
after `loupe bridge reload`.

The command also prints this line for a Claude Code login that ends within 3
days, or that has ended. It prints the expiry date above the line, also for an
account that waits for a login. After you log in to a
ready account, run `loupe bridge reload`. Without it, the new date can wait for
the daily check. [The CLI reference](../reference/cli.md#loupe-bridge-accounts)
describes the command.

### Account usage

The bridge reads how much of its limits each account has used, and sends the
readings to Loupe with the account rows of the heartbeat. Each row can carry
these keys. A Loupe that does not know a key ignores it.

| Key | Content |
|---|---|
| `kinds` | The work kinds that can run on the account, through a work entry or a variant of an experiment. A kind of another subject reads `<subject>:<kind>`. The account of the `session` entry also lists `inbox-item:session` |
| `stopAt` | The `stopAt` of the account, 95 when the file sets none |
| `readings` | The latest reading of each window since the last heartbeat |

A reading has these keys:

| Key | Content |
|---|---|
| `window` | `session` for a 5-hour window, `week` for a 7-day window, and `<n>h`, `<n>d` or `<n>m` for any other length |
| `usedPercent` | The use of the window in percent, from 0 to 200. It is `null` when the source gives no use |
| `resetsAt` | The reset time in UTC |
| `limited` | `true` when the window is at its limit |
| `source` | Where the reading came from: `claude-event`, `claude-status`, `claude-message` or `codex` |
| `readAt` | The time of the reading in UTC |

The bridge reads the usage while a run goes. On each heartbeat it reads the new
lines of the output file of each live run, from the place where it stopped. It
reads the rest after the run ends. The bridge keeps one reading for each window
of each account. It drops a reading that Loupe refuses: a reading with no reset
time, a reset time more than 31 days ahead, or a window name out of the pattern
of the heartbeat. A heartbeat that Loupe does not accept leaves the readings for
the next one.

A Claude Code account has three sources, in this order:

1. The `rate_limit_event` lines of the output carry `unifiedWindows`, with the
   `five_hour` and `seven_day` windows. This part of the output is not
   documented, so a Claude Code update can remove it. The source is
   `claude-event`. Claude Code gives `utilization` as a fraction, and the bridge
   multiplies it by 100. A window with no `resetsAt` takes the top-level
   `resetsAt` and `utilization` when `rateLimitType` names that window.
   Otherwise the bridge skips the window.
2. A `rate_limit_event` line also carries one window at its top level, with
   `status`, `resetsAt` and sometimes `utilization`. A `rejected` status means
   the window is limited. The window comes from `rateLimitType`. When the line
   has none, the window is `session` if the reset is at most 5 hours ahead, and
   `week` otherwise. The bridge sends this window when `unifiedWindows` gives
   no complete reading for it. The source is `claude-status`. This window often
   has no `utilization`, and `usedPercent` is then `null`.
3. The message "You've hit your session limit · resets 3:45pm" and the same
   forms for the weekly, Opus and Sonnet limits. The `session` limit reads the
   window `session`, and the others read `week`. The bridge reads the reset
   time in its own time zone, as the next time after now. A message whose
   reset time the bridge cannot read gives no reading. `usedPercent` is
   `null` and `limited` is `true`. The source is `claude-message`.

A Codex account has one source, the session file of the run. The bridge reads
`rate_limits.primary` and `rate_limits.secondary` of each token count line, and
keeps `used_percent` as it is. The window comes from `window_minutes`. A
non-null `rate_limit_reached_type` marks the window that it names as limited.
The source is `codex`.

### Usage on the Agents page

The Agents page draws two bars for each account, named **Session** and
**Week**, also before the first reading. A window of another length reads its length, such as
`3d`. Each bar shows the use in percent and the reset time. The bar stops at
100 %, and its label keeps the real value, such as 104 %. A window at its stop
value is amber, and a window at its limit is red. A tooltip on the bar gives the
age of the reading.

A window with no use value has an empty bar. Its label reads **At its limit**
when the reading is `limited`, and **Use not reported** otherwise. A window
whose reset time passed with no newer reading reads **Unknown**, with an empty
bar and no reset time. A window with no reading yet also reads **Unknown**.

The Worker pools and Accounts sections of each connection collapse. A section
opens on its own when it holds a problem: a pool with queued work, or an account
that fails or takes no new work. A section that you open or close keeps that
state while the page reloads during your visit. The summary line of a closed
Accounts section names each account with its worst state, such as
`claude near its limit · codex Unknown`.

The Agents page also lists the skill packages of each connection in a Skills
section. Each row shows the package, its version and its state, `Current` or
`Failed`. A failed package also shows the reason. The section opens on its own
when a package failed. A bridge that reports no skills shows no section.

### Migration and rollback

At each start, the bridge gives an account to a `rules.yaml` with no `accounts`
block. It adds the account `claude` with `harness: claude-code`, and sets
`defaults.account: claude`. The old `defaults.model` and
`defaults.permissionMode` move into that account. The `permissionMode` of each
entry becomes `permissions`:

| Old entry mode | Level |
|---|---|
| `plan` | `read-only` |
| `acceptEdits` | `workspace` |
| `auto` | `workspace` |
| `bypassPermissions` | `full` |

Any other entry mode stops the migration. The migration changes only those
lines, so comments and blank lines stay. The bridge logs
`accounts_migration_done` when it writes the file.

When the migration stops or cannot write the file, the bridge logs
`accounts_migration_failed`. The `block` field of that line holds the block to
paste. The bridge then runs with its worker entries, its interactive entries
and its app prompts off. It logs `agents_off` with the reason. Command entries
and hooks still run. Paste the block into the file. Change each entry
`permissionMode` to `permissions`. Then run `loupe bridge reload`.

An older CLI refuses a file with an `accounts` block. To roll back, keep a copy
of the file from before the upgrade. You can also remove the `accounts` block
and `defaults.account`, and put back the old lines by hand.

### Resume

A resume that a person or a closed inbox ask sends uses the account that the
run started on. It also keeps the model of that run. The bridge refuses the
resume when `rules.yaml` no longer holds that account. It also refuses it when
the account now names another harness. The reason names the account. An
automatic continuation of an unfinished run uses the account that the rule
names now.

The outcome report of a resumed run carries a `wake` object. It says what woke
the session, in these keys:

| Key | Meaning |
|---|---|
| `trigger` | The cause of the resume: `ask-closed`, `wait-ended`, `inbox-action`, `person`, `agent` or `work-request`. A work request that names the session of an unfinished run gives `work-request` |
| `lastTurnAt` | The time of the last assistant message of the session before the resume. The bridge reads it from the transcript before it starts the process |
| `firstTurn` | The `inputTokens`, `cacheReadTokens` and `cacheWriteTokens` of the first assistant message of the resume |

A streamed message repeats its line as it grows, so the bridge takes the
largest count of each field over the lines of the first message. A Codex
resume sends the `trigger` alone. A run that is no resume sends no `wake`.
The object holds a cause, a time and three counts. No message text leaves the
machine. An `agent` resume uses the prompt of a person's resume.

`loupe usage backfill-wakes` sends the same data for resumes that ended before
the bridge reported it, with the trigger `backfill`. It reads the bridge log
and the transcripts in the way `loupe usage backfill` does, and it needs a
Loupe version that takes session wakes.

## Expired login

A running bridge that finds its login expired does not retry every 30 seconds.
The first error puts the whole bridge in one waiting state. It writes one
`login_expired` event to the log with the message "Your Loupe login expired.
Run `loupe login` in another terminal. The bridge resumes by itself." On macOS
it also shows one notice, "Loupe bridge needs a new login". The notice needs
notifications for your terminal to be on in System Settings. While the login
stays expired, the bridge shows the notice again every hour.

While it waits, the bridge sends no heartbeat, starts no new claim and spends no
report retry. Workers that already run keep running. The bridge looks at
`config.json` every 5 seconds. When `loupe login` writes a new login, the bridge
writes a `login_resumed` event and carries on with no restart. A bridge that
starts with an expired login still exits, and the error tells you to run
`loupe login`.

Loupe also tells a quiet bridge with an expired login from other silence. The
server tags each refresh token with the login it belongs to, and a refresh
copies the tag to the new token. Each heartbeat records the login of its access
token on the bridge. When the bridge goes quiet and its login holds no refresh
token that is neither revoked nor expired, the Agents page, the Connect page
and Workshop show "Login expired", and `bridge_list` reports
`quietCause: login-expired`. Any other quiet bridge shows "Stale". A bridge
that went quiet before this feature, or whose last refresh answer was lost
more than the refresh grace period ago, still shows "Stale".

`loupe bridge status` shows whether a bridge waits for a new login, with the
last error and the running workers. `loupe status` adds a `Bridges:` line, and
it fails while a bridge waits for a login. See the
[CLI reference](../reference/cli.md#loupe-bridge-status).

## Tool calls

The harness adapter of the bridge reads each tool call of a worker. For Claude
Code, it reads the stream on claude's stdout. For Codex, it reads the session
file of the run and the session file of each subagent, as
[Codex metrics](#codex-metrics) says. When the worker ends, the bridge sends the calls after the final state of the
run, to `PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}/tool-calls`. One
request holds at most 500 calls. The last request also holds the tool time and
the idle time of the run, so a run with no call still sends one request.
[Reporting the tool calls of a run](../reference/worker-runs.md#reporting-the-tool-calls-of-a-run)
gives the fields.

A call holds its tool, its start, its duration, its error flag, and whether a
subagent made it. A call with no timestamp in the stream stays out. A call that
starts a background task holds the id of that task, and a later call whose
input names that id waits on it. A call that starts a subagent lasts until the
last line of its subagent, so a background subagent counts in full.

The adapter gives each call a kind. A call that runs shell commands is `shell`,
such as a Claude Code `Bash` call. A call that starts a subagent is `subagent`,
such as a Claude Code `Agent` or `Task` call or a Codex `spawn_agent` call. Any
other call is `tool`. The server reads the kind and never the tool name.

A call also holds signatures, which name what it ran. A `shell` call gets one
signature for each program its command runs, such as `grep` or `git status`.
A signature keeps the base name of the program and no argument. A program on
the subcommand list also keeps its second word, when that word is a lowercase
word of up to 31 characters. Any other call gets its tool name. A call holds at
most 20 signatures.

The `insights.subcommand_programs` feature flag holds the subcommand list, as a
comma list, and you change it at **`/admin/feature-flags`**. Its default is
`git,just,npm,pnpm,yarn,cargo,go,docker,gh,composer,make,pip,uv`, and an empty
value reads as the default. The flag is one list for the whole instance.
`GET /api/v1/bridge/projects` gives the list to the bridge as `subcommandPrograms` on
each project. The bridge keeps the answer for 10 minutes. When it cannot read
it, the bridge uses the default list.

`GET /api/v1/bridge/projects` also gives `collectFullText` on each project. The bridge
sends the full input text of a call only when that value is `true`. The
project setting **Collect the full text of each tool call** turns it on, in the
analysis settings on the
[Reports](../using/analytics.md#reports) tab. It is off by default.

A server with no tool call endpoint answers 404 with no error code or with the
code `route_not_found`. A server with agent push switched off answers 404 with
the code `http_404`. The bridge then logs
`tool_calls_unsupported` once. It drops that batch with no retry. The batches
of later runs still try, so the calls come back when agent push comes back on. Set `collect: false` in `rules.yaml` to send no tool call and no
timing at all.

## Skill packages of a project

`GET /api/v1/bridge/projects` also gives `skillPackages` and `needsProfile` on each
project. Both come from the workflow template of the project. `skillPackages`
lists the skill packages a worker of the project needs: `loupe` and
`loupe-lifecycle` for a Lifecycle project, and `loupe` for a Simple project.
`needsProfile` says whether the project needs a repository profile. The Simple
template needs none.

The route also gives `discoveryRemains`. It is `true` when the project has no
discovery run, or when its latest run failed. `loupe init` then names discovery
in its last lines. An app that sends no value counts as `true`.

Each project also carries a `github` object, which `loupe init` reads. It comes
from the stored repository check, so the route makes no call to GitHub.
`appInstalled` says whether the Loupe GitHub App is installed for the project.
`repositories` lists each GitHub repository with these fields:

- `path`: the repository path.
- `appInstalled`: whether a live installation of the Loupe GitHub App delivers
  this repository. A repository that the project claims through its own hook
  reads `false`, also when the App covers another repository of the project.
- `defaultBranch`: the default branch, or `null` before the first read.
- `rulesRead`: `ok`, `plan-limited` or `refused`, or `null` before the first
  read. `plan-limited` means the plan has no rules. `refused` means the last
  read failed.
- `reviewRequired`: whether the rules require an approving review, or `null`
  when unknown.
- `mergeApproval` and `mergeApprovalSource`: the resolved `merge-approval`
  setting and where it came from. The value is `null` while no source sets it.
- `mergeApprovalPullRequestUrl`: the pull request that writes the answer from the
  inbox into `.loupe.yaml`, or `null`. It is `null` once the file holds the setting.

An app that sends no `github` object reads as unknown, and `loupe init` then
asks no merge question.

The bridge reads the list at start, at each reload and once an hour. The read at
start and the read of a reload end before the bridge dispatches work. When reads
overlap, the answer of the read that began last wins. When a read fails, the
bridge keeps the last answer. An app that is older than this change,
or a project whose stored template copy has no valid value, sends `null`. The
bridge then gives that project every package it holds, and treats `needsProfile`
as `true`. A list counts as valid when it holds one or more different package
names. The bridge also gives every package it holds when it reads a list that
is not valid.

## Harness events

The harness adapter also counts the events that the harness writes beside the
messages of a run. The bridge sends the counts with the outcome of the run in
the field `harnessEvents`. The field is a map of
kind to count, such as `{"diagnostics": 3, "hook_success": 12}`. The bridge
sends only the kind and the count. It sends no event text and no payload.

For Claude Code, a kind comes from the transcript. An `attachment` line gives
the kind from its `attachment.type`. A `system` line gives the kind from its
`subtype`. A tool call that a `PreToolUse` hook refused counts under
`hook_refused`. Claude Code writes the refusal only as a failed tool result whose
text starts with `PreToolUse:`. For Codex, a kind comes from the type of an `event_msg` line of the
session file.

A kind is 1 to 64 characters of a-z, 0-9, `_`, `.` and `-`. A count is an
integer from 0 to 1,000,000,000. A report holds at most 100 kinds. The server
refuses a report that breaks these limits with a 422.

The server reads a missing `harnessEvents` as unknown counts, and an empty map
`{}` as the count 0 for every kind. So a bridge sends the field only when it
read the events of the run. The [Analytics](../using/analytics.md#harness-events)
page shows the counts as the **Harness events** metrics.

## Host samples

The bridge can sample the machine it runs on. A sample holds the use of each
CPU core, the memory in use and in total, the swap in use, the battery charge
and the power source. The bridge keeps up to 720 samples, and sends at most
60 of them with each
[heartbeat](../reference/bridge-heartbeat.md#host-samples), oldest first. The server uses
them for the host metrics of each run, as
[Run metrics](../reference/worker-runs.md#run-metrics) describes.

The bridge reads the CPU, the memory and the swap through gopsutil. It skips a
sample when one of them cannot be read. The battery source depends on the
system:

| System | Source |
|---|---|
| macOS | the output of `pmset -g batt` |
| Linux | the `power_supply` class under `/sys/class/power_supply`. A battery of a device such as a mouse does not count |
| other | none, so the charge and the power source are unknown |

A machine with no battery sends no charge. A power source that the bridge
cannot read is unknown, and the server stores it as `null`.

Two feature flags control the samples. Change them at
**`/admin/feature-flags`**:

| Flag | Default | Meaning |
|---|---|---|
| `bridge.host_sampling_enabled` | off | the bridges of the instance take samples |
| `bridge.host_sample_interval_seconds` | 60 | the seconds between two samples. A value below 5 reads as 60 |

To turn the samples on:

1. Open **`/admin/feature-flags`** as an admin.
2. Switch on `bridge.host_sampling_enabled`.
3. Optionally, set `bridge.host_sample_interval_seconds`.
4. Wait for each bridge to reconnect, or run `loupe bridge reload` for it.

The bridge reads both flags from the [events endpoint](#events-endpoint) at
start, at each reconnect and at each `loupe bridge reload`. A bridge with
`collect: false` in its `rules.yaml` takes no sample, whatever the flags say.

## Agent account

`loupe agent-account set` stores the token of a separate GitHub user for
agents in `config.json`. Each worker then pushes as that user. The token
stays on the machine, and Loupe never receives it. `show` prints the login and
the id, and `clear` removes the account.

When the bridge starts, it calls `GET /user` on the GitHub API with the stored
token. It reports the login that GitHub gives in the `gitIdentities` rows of
each heartbeat, with the mode `agent_account`. When the call fails, the bridge
logs `agent_account_check_failed` and reports an empty login, so a revoked token
never shows as set up. The bridge checks again at each reload and every ten
minutes.

Each worker gets these variables when an account is stored. The bridge
first removes the inherited `GH_TOKEN`, `GITHUB_TOKEN`, `GIT_AUTHOR_NAME`,
`GIT_AUTHOR_EMAIL`, `GIT_COMMITTER_NAME` and `GIT_COMMITTER_EMAIL`. It sets no
`GH_TOKEN`, so the token never sits in the environment of the worker.

| Variable | Value |
|---|---|
| `GIT_AUTHOR_NAME`, `GIT_COMMITTER_NAME` | The login |
| `GIT_AUTHOR_EMAIL`, `GIT_COMMITTER_EMAIL` | `<id>+<login>@users.noreply.github.com` |
| `LOUPE_RUN_ID`, `LOUPE_CONTROL_SOCKET` | The run, and the control socket of the bridge. See [Credentials for workers](#credentials-for-workers) |
| `GIT_TERMINAL_PROMPT`, `GCM_INTERACTIVE` | `0` and `never`, so git never asks a person for a password |
| `GIT_ASKPASS` | `false`, so git uses no askpass program of your machine when the bridge helper fails |
| `PATH` | The `bin` folder of the run first, which holds a `gh` wrapper |
| `GIT_CONFIG_KEY_n`, `GIT_CONFIG_VALUE_n` | Two `credential.https://github.com.helper` entries and two `url.https://github.com/.insteadOf` entries |
| `GIT_CONFIG_COUNT` | The inherited count plus four |

The first helper entry is empty, which removes every helper that your git
configuration names for `github.com`. The second helper runs
`loupe credential`, which asks the bridge for the login and the stored token each
time git needs them. The helper and the `gh` wrapper name the installed `loupe`
file, which every update replaces in place, so a worker that lives through
several updates keeps its credentials. The two `insteadOf` entries change a GitHub SSH remote,
`git@github.com:` or `ssh://git@github.com/`, to HTTPS. A worker then pushes
with the token, never with the SSH key of the machine. A rule in your own git
configuration that changes `https://github.com/` to SSH, with `insteadOf` or
`pushInsteadOf`, still wins over these entries. Remove such a rule on the
machine of the bridge. An inherited `GIT_CONFIG_COUNT` keeps its entries, and the
bridge numbers its own entries after them. A before command and a command
action keep the bridge's own environment, so they push as you.

## Credentials for workers

A worker gets its GitHub credentials from the bridge, and the bridge gets them
from one of two places. A worker with an [agent account](#agent-account) gets the
stored token and login. The bridge makes no call to Loupe for it.

Otherwise the bridge asks the [git token endpoint](#git-token-endpoint) each
time a worker starts, also when it holds a token already. The bridge reads
`owner/name` from every fetch and push address of the `origin` remote in the
folder of the worker, because git pushes to each push address. An address can be
`https://github.com/<owner>/<name>`, `git@github.com:<owner>/<name>` or
`ssh://git@github.com/<owner>/<name>`, each with or without `.git`. All the
addresses must name the same GitHub repository. An `https` address must hold no
password, because git then pushes with that password and never asks the bridge.
Any other SSH address of GitHub, such as one with a port, another user or an
uppercase host, is refused. The `insteadOf` entries do not change it, so git
would push it with the SSH key of the machine.

The bridge reads each address as the worker's git sees it, with the worker's
`insteadOf` entries added to your git configuration. When a rule of your own
still sends an address to SSH, the bridge refuses the address. Remove that rule
on the machine of the bridge.

| Answer | The worker |
|---|---|
| A token | is managed |
| 403 `git_identity_not_managed` | keeps the git setup of the machine, as without this feature |
| 404 with no error code or with `route_not_found`, from a server without the route | keeps the git setup of the machine |
| A folder with no `origin` remote, or an `origin` remote with no address on GitHub | keeps the git setup of the machine |
| Any other failure, such as 409, 502, a network error, a git command that fails, a remote whose addresses name different places, an address with a password, another SSH address of GitHub, or an address that a rule of your git configuration sends to SSH | is managed, and its credentials fail until the cause ends |

A managed worker gets the same environment as a worker with an agent account,
except for the git identity. The bridge leaves `GIT_AUTHOR_*` and
`GIT_COMMITTER_*` as they are, and git uses the identity of the machine. The
helper answers with the user name `x-access-token` and the App token. The
`insteadOf` entries send an SSH remote through HTTPS, as for the agent account.

The bridge keeps one token for each project and repository. It replaces the
token when less than five minutes remain. Requests that arrive together cause
one call. When a replacement fails, the bridge keeps using the old token until
it ends. When the endpoint answers that Loupe manages the identity no more, the
bridge drops the token at once.

Nothing falls back to the machine. When the helper, the `gh` wrapper or
`loupe credential` gets no token, it prints one line to stderr and exits with
status 1. The cause is the code the endpoint gave, such as `missing_grant` or
`no_installation`. The Connect page of the project shows the same cause, except
for `no_push_access`.

### The credential command

`loupe credential` prints a GitHub token for the run of the worker that calls
it. It reads `LOUPE_RUN_ID` and `LOUPE_CONTROL_SOCKET` from the environment, and
the bridge sets both.

| Call | Effect |
|---|---|
| `loupe credential` | Prints the bare token and a newline |
| `loupe credential get` | Reads a git credential request from stdin. For `protocol=https` and `host=github.com`, or no host, it prints `username=<login>`, `password=<token>` and a blank line. For any other request it prints nothing |
| `loupe credential store`, `loupe credential erase` | Does nothing and exits 0 |

The `gh` wrapper is the script `bin/gh` in the run folder. It finds the real
`gh` on the `PATH` without its own folder, gets a token from `loupe credential`,
and runs the real `gh` with `GH_TOKEN` set for that one call. It exits with 127
when no `gh` exists.

The command talks to the control socket of the bridge with the op `credential`:
`{"op":"credential","runId":"<id>"}`. The answer is one JSON line with `ok`,
`login`, `token`, `expiresAt` and `problem`. The bridge answers only for a run
that it started or adopted. It forgets a run when the worker ends. The socket
has mode 0600, so only your user can ask.

During an [update handover](#the-handover) the new image listens on the same
socket. `loupe credential` retries a refused or missing socket every 200
milliseconds for 5 seconds. The bridge writes the project and the credential
mode into `run.json`, so the new image answers for an adopted run. A worker
must run `loupe credential` each time it needs a token, and must never store
the token.

## Run credential

Each worker gets its own run credential from Loupe. Loupe reads from the
credential that a call comes from a worker, and which run makes it. The
`X-Loupe-Session` header can no longer make a worker pass as the owner or as
another run.

Before each launch, which means a start, a resume and a wake, the bridge asks
Loupe for a run token for that run. The bridge signs in with your login to ask.
The token reaches one project and carries no refresh token. It lives for 24
hours at the longest. Loupe revokes it when the bridge reports that the run
closed. The report goes through the bridge's report queue, so the revoke can
come late. When Loupe is unreachable, the bridge keeps the report and sends it
at a later connect, for 7 days at most. When the queue loses the report, the
token stays valid until it expires. In that window, a copy of the token that a
worker leaked can act as that worker in that one project.

The bridge puts three variables in the environment of the worker, and each
replaces an inherited value of the same name:

| Variable | Value |
|---|---|
| `LOUPE_RUN_TOKEN` | The run token |
| `LOUPE_URL` | The Loupe address of the bridge's own login |
| `LOUPE_PROJECT` | The id of the project of the run |

The `before` and `refresh` commands of a work entry never get these variables.
They run with the environment and the login of the bridge. A bridge that a worker starts never
inherits `LOUPE_RUN_TOKEN`. The Codex harness gets the three
variables through the environment of its MCP server, never as an argument, so a
process list does not show the token.

A failed mint fails the launch, and the run goes through the normal launch
failure path. A server with no mint route (HTTP 404) is an older server. The
launch goes on with no token, and that server still reads the session header
as a run identity, so a review run of that worker can succeed. A server with
the mint route no longer reads the session header, so it needs the token.

### What the token reaches

The token reaches the MCP endpoint of one project and three public routes:

1. `loupe artifact create` and `loupe artifact version create`, which post to the
   artifact routes.
2. `GET` on one card by number, which `loupe artifact create --card <number>`
   uses to find the card.

The token has no `public` scope, so the public routes of inbox actions,
verdicts and decisions refuse it. Loupe refuses a tool that only the owner can
call, such as an answer to an inbox item, a verdict on a document or an answer
to a decision, for any call that holds a run credential. The token cannot mint
another token. `loupe preview-token mint` and `loupe preview-token revoke`
therefore get HTTP 403 inside a worker. A project that mints a preview token
must do it in the `before` command of its work entry, which runs with the login
of the bridge.

A new `loupe` command that a skill adds for workers also gets HTTP 403 until
its route gets a grant for the run token.

### The CLI inside a worker

With `LOUPE_RUN_TOKEN` set, `loupe mcp`, the public commands and
`loupe preview-token` use the token and read no file of the login folder. They
take the address from `LOUPE_URL`. When `LOUPE_URL` is missing, they exit 4 and
name the variable, and never send the token to `https://app.loupe.ac`.
`loupe mcp` takes its project from `--project`, then `LOUPE_PROJECT`. The token
never refreshes, so a command never falls back to your login. A launch that runs
past 24 hours gets HTTP 401 until its next resume.

The other commands, such as `loupe hooks`, `loupe review` and `loupe status`,
still read the stored login.

### What it does not protect

A worker runs as your OS user. Your `loupe login` is a file that this user can
read. A worker that reads the file on purpose, for example when it follows
injected instructions, can call Loupe as you. It can then record a verdict,
answer a decision, run an inbox action, or file a review under another run. The
run credential does not stop this.

When you want a hard boundary, run the workers as a separate OS user that
cannot read your login folder.

### Bridges that are not updated

A bridge with a CLI from before the run credential never asks for a token.
Loupe does not read the session header as a run identity, so a worker of such a
bridge has no run identity. Its review runs fail with the message that no review
run is open, until you update the CLI of that bridge. Update the CLI of each
bridge when you deploy this release.

## Experiments

An experiment splits the cards of one or more kinds of work between models or
accounts. It lives in the top-level `experiments:` block of the rule file, and
the map key is the experiment name. The name has the shape of a variant name.
`covers` lists the kinds of work that run on the variant of the card.
`baseline` names the variant that the other variants are compared against, and
every experiment needs one. Each variant has a `name` and a `weight`, and it can
set a `model`, an `account` and `permissions`:

```yaml
experiments:
  implement-php-lsp:
    covers: [implement, fix]
    baseline: no-lsp
    variants:
      - {name: no-lsp, weight: 1}
      - name: lsp
        weight: 1
        account: claude-worker-lsp
        kinds:
          fix: {model: claude-opus-5-5}

work:
  implement:
    prompt: Implement card {cardNumber}.
    model: claude-sonnet-5-5
  fix:
    prompt: Fix card {cardNumber}.
```

Each covered kind asks the server for the pin of the card. The first covered run
of a card pins its variant, and every later covered run of the card takes the
same variant, a fix round included. A kind that `covers` does not list ignores
the experiment.

A setting of a variant for a kind takes the first value that is not empty, in
this order: the `kinds` entry of the variant for that kind, the variant, the
work entry, then the account, as [Model and permissions](#model-and-permissions)
says. A variant with no settings, such as `no-lsp` above, runs each covered kind
on the settings of its work entry. That variant is a good baseline, because it
runs the settings you had before the experiment. A weight sets the share of the cards, so
weights of 3 and 1 give the first variant three cards in four.

An experiment can also list its `metrics`. Each key is a metric key that the
`metric_list` MCP tool names, such as `cost` or `merge-rate`:

```yaml
experiments:
  implement:
    covers: [implement]
    baseline: opus
    variants:
      - {name: opus, weight: 1, model: opus}
      - {name: sonnet, weight: 1, model: claude-sonnet-5-5}
    metrics: [merge-rate, cost, duration]
```

The Comparison tab of the experiment shows the declared metrics in that order.
An experiment with no `metrics` shows the default six. The bridge sends the list
with each pin request, so the latest list wins. The bridge does not know the
metrics of the server, so it checks the shape of each key only. The server
shows a note for a key that it does not know. A key such as `merge-rate` is
known only when the workflow template of the project declares it.
A key can also name a bucket or a harness event, such as `bucket-calls:tests` or
`harness-events:edited_text_file`, so a metric key allows underscores and runs
to 128 characters.

An experiment can also set a `headline`. The headline picks the goal metric of
the experiment and its guards. A goal names a `metric` and says whether `lower`
or `higher` is `better`. A guard is a metric that must not get worse:

```yaml
experiments:
  implement:
    covers: [implement]
    baseline: opus
    variants:
      - {name: opus, weight: 1, model: opus}
      - {name: sonnet, weight: 1, model: claude-sonnet-5-5}
    headline:
      goal: {metric: hours-to-merge, better: lower}
      guards: [merge-rate, fix-rounds]
```

Each key is optional, but a headline needs at least one of `goal`, `guards` and
`controls`. An experiment with no
`goal` or no `guards` key uses the defaults of the server. An explicit
`guards: []` means no guards. The goal metric cannot also be a guard. A goal
with no `better` loads, and the Comparison tab then asks for a direction. The
bridge sends the headline with each pin request, and sends nothing when the
experiment has no headline. It checks the shape of each key only.

The `controls` key lists checks that a variant got its treatment. A control has
four fields, and all four are required:

```yaml
    headline:
      controls:
        - {metric: "harness-events:diagnostics", variant: lsp, expect: "> 0", share: 0.5}
```

`metric` is a metric key. `variant` is a variant of the same experiment. `expect` is
a comparison (`>`, `>=`, `<`, `<=` or `==`) and a number, such as `"> 0"` or
`">= 3"`. Quote the value, because YAML reads a bare `>` as a block scalar.
`share` is the share of the cards with a value that must meet the expectation.
It is above 0 and at most 1. The server judges the controls, and a control that
does not pass holds the goal of the Comparison tab, as
[Experiments](../using/experiments.md) says. The bridge sends the controls with
the headline in each pin request. An experiment can have at most 16 controls, and
two controls cannot share a metric and a variant.

To start a new trial on a kind of work without mixing it with an old one, give
the new experiment another name. The old experiment keeps its cards, its pins
and its figures. A card that a pin holds in the old experiment has no pin in the
new one, so it draws a variant again on its next run. The draw hashes the
experiment name, so a new name gives each card a new draw. An experiment page
leaves out a card that already ran a covered kind in another experiment, as
[Experiments](../using/experiments.md) says.

The bridge refuses the file, at start and on a reload, when:

- a work entry sets `variants`, `metrics`, `headline` or `experiment`. These keys
  moved into the `experiments:` block, and the message names the entry
- `experiments:` is a list, as in an old file
- an experiment name does not match `^[a-z0-9][a-z0-9_-]{0,63}$`
- `covers` is empty, or lists a kind twice
- an experiment has no `baseline`, or its `baseline` names no variant of that
  experiment
- a covered kind has no entry in `work:`, or its entry is an interactive entry,
  a command entry, or an entry for a subject other than a card
- two experiments cover the same kind
- a `kinds` entry of a variant names a kind that `covers` does not list
- a `headline` has no `goal`, no `guards` and no `controls`
- a control has no `share`, a `share` of 0 or above 1, an `expect` that is not a
  comparison and a number, a variant that the experiment does not declare, or a
  metric key that does not match the shape
- a headline lists more than 16 controls, or one metric and variant twice
- a `goal` has a `better` other than `lower` or `higher`, or a metric key that
  does not match the shape. A `goal` with no `better` loads
- a headline lists more than 16 guards, one guard twice, or the goal metric as
  a guard
- an experiment lists more than 16 metrics, or one metric twice
- a metric key does not match `^[a-z][a-z0-9_:-]{0,127}$`
- an experiment has no variants, or more than 32
- a variant has a weight below 1 or above 1,000,000
- a variant, or a `kinds` entry, has a model longer than 100 characters, with
  whitespace or with a control character
- a variant, or a `kinds` entry, names an account that the `accounts` block does
  not declare, or a `permissions` level other than `read-only`, `workspace` or
  `full`
- two variants of one experiment share a name
- a variant name does not match `^[a-z0-9][a-z0-9_-]{0,63}$`

A variant needs no `model` and no `account`, so a variant can be the baseline
that runs the settings of the work entry.

Before a worker starts, the bridge draws a candidate variant. It hashes the
experiment name and the card id onto the weights, so every bridge draws the same
candidate for a card, whatever the kind. The bridge then asks the server for the
pin of the card, through the
[experiment pin endpoint](../reference/worker-runs.md#resolving-an-experiment-pin).
The server keeps the first pin of each card, so a card keeps its variant on
every later covered run, resumes included. Each pin request also sends the
weight of each variant, the `covers` list and the `baseline`. The server keeps
the latest weights and the latest baseline of each experiment. A change of the
`baseline` applies at the next pin request of the experiment.

A change to the weights moves only the cards that have no pin yet. When you
remove a variant, its cards take the candidate on their next run. That run
records the old variant in `switchedFrom`.

The pin request has a timeout of 10 seconds. When it fails for any reason, the
bridge runs the candidate and logs `experiment_pin_failed` at level `WARN`. A
network error, an answer other than 200 and a server with no pin endpoint are
examples.

The `running` report and the outcome of the run carry `experiment`, `variant`,
`requestedModel` and `switchedFrom`. The
[Worker run API](../reference/worker-runs.md#reporting-a-run-state) page gives
their rules. A live run keeps its variant through an [update](#updates).

A work request that names its own model joins no experiment. The
[Experiments](../using/experiments.md) tab of the project's **Analytics** page
compares the variants of each experiment. To end an experiment, remove its block
from `experiments:`, and run `loupe bridge reload`. Each work entry then runs its
own settings again.

### Experiments of a project

A project can hold its own `experiments:` block, with the same keys as the
top-level block. Its experiments run on that project alone, and the project page
of the app lists them.

```yaml
projects:
  loupe:
    dir: ~/Code/loupe
    work:
      fix:
        prompt: Fix card {cardNumber}.
        before:
          run: [bin/worktrees/bridge-before.sh, '{cardNumber}']
    experiments:
      fix-sonnet-2:
        covers: [fix]
        baseline: opus
        variants:
          - {name: opus, weight: 1, model: claude-opus-5-5}
          - {name: sonnet, weight: 1, model: claude-sonnet-5-5}
```

- A project experiment covers the entry that the project runs for each kind in `covers`. That entry is the project's own entry, or the shared entry when the project lists none.
- A variant keeps the `before`, `refresh` and prompt of that entry, and sets only its model, account and permissions.
- A project experiment of a kind replaces a top-level experiment of the same kind for that project. `loupe bridge check` warns about the overlap.
- A kind in `covers` needs an entry in the project, in `work` or in the confirmed [repository file](#work-entries-of-a-repository) of the project. A project experiment cannot cover `repair`, the old name of `recover`. [A copy that fails its check](#a-copy-that-fails-its-check) says what happens while the bridge drops a copy.
- Two experiments with the same name cannot sit in the top-level block and in a project, because the app would join them into one trial. Two projects can use the same name.
- Cards are counted per project, so a trial on two projects shows as one trial on each project page.
- `loupe bridge reload` names a shared entry that a project experiment covers as `<slug>/<kind>`.

A CLI older than the release after v2.2.1 refuses an `experiments` key under a
project. Update the CLI before you add the block.

### Add the baseline to an experiment

A file with an experiment that has no `baseline` fails to load with the new
bridge. An update of a running bridge also fails its preflight against that
file, and rolls back. An older bridge refuses the key, because it reads the
known keys only. A running bridge reads the file only at start and on a reload,
so edit the file first and update after. The workers keep running:

1. Copy `rules.yaml` to a backup file next to it.
2. Add `baseline: <variant name>` to each block under `experiments:`. Name the
   variant that you want the other variants compared against.
3. Do not run `loupe bridge reload` before the update, because the running
   bridge still refuses the key.
4. Run `loupe update`. The preflight of the new binary reads the edited file,
   and the new image adopts the running workers.

With `autoUpdate: true`, edit the file before the release arrives. A release that
meets the old file rolls back and goes on the skip list in `update.json`, so run
`loupe update` by hand after the edit.

### Move an old file to the block

A file that still sets `variants` on a work entry fails to load with the new
bridge. An update of a running bridge also fails its preflight against that
file, and rolls back. A running bridge reads the file only at start and on a
reload, so edit the file first and update after. The workers keep running:

1. Copy `rules.yaml` to a backup file next to it.
2. Move the `variants`, `metrics`, `headline` and `experiment` keys of each work
   entry into a block of `experiments:`. The old `experiment` value becomes the
   map key, and the kind of the entry goes into `covers`. Without an
   `experiment` value, the map key is the name of the kind.
3. Move the model that each variant set into its own `model` and `kinds`, and
   set the `model` of the work entry for a kind that the variants do not name.
4. Run `loupe update`. The preflight of the new binary reads the edited file,
   and the new image adopts the running workers.

Do not run `loupe bridge reload` between steps 2 and 4, because the old bridge
refuses the new file. When no bridge runs, `loupe update` installs the binary,
and `loupe bridge run -d` starts it.

## Updates

A release build of the bridge can update itself. Automatic updates are off by
default, and `autoUpdate: true` in `rules.yaml` turns them on. A development
build, such as one from `just cli-build`, has no version. It never updates, and
it logs `update_skipped` at start.

On macOS, an update also installs the Live review panel of the new version. See [`loupe review ios`](../reference/cli.md#loupe-review-ios).

### The check

The server declares the CLI versions it supports as a caret range, `^2.0` today,
and sends it in its answer to each [heartbeat](../reference/bridge-heartbeat.md).
The bridge checks for a release after its first heartbeat, again when the range
changes, and then every hour plus a random delay of up to 10 minutes. A server
that sends no range starts no check.

A check reads the releases from
`GET https://api.github.com/repos/loupe-ac/loupe/releases`, 100 to a page and
newest first. Server releases share that list, so the check reads every page,
up to 10 pages. It picks the highest release that meets all of these
conditions:

- The release is not a draft or a prerelease, and its tag has the form
  `cli/vX.Y.Z`. The bridge skips every other tag, such as a plain `vX.Y.Z`.
- The version is inside the range.
- The version is not on the skip list.
- The release has the archive for this OS and CPU, `checksums.txt`, and the
  signature `checksums.txt.sig`. A release with no signature is no candidate.
  Releases from before signing began have none.

The bridge installs that release when the running version is lower, or when the
running version is below the range. A bridge above the range installs nothing,
because a lower version does not fit a newer server. When the running version is
outside the range and no release fits, the bridge logs `update_unavailable`
once and [drains](#draining).

Before it downloads an archive, the bridge reads `checksums.txt` and
`checksums.txt.sig` of the candidate, and checks the signature against the keys
built into the CLI. See [Release signatures](#release-signatures). It then
downloads the archive, and compares the SHA-256
of the archive with its line in `checksums.txt`. A mismatch logs
`update_rejected`, and the bridge installs nothing. A match logs
`update_verified`, and the bridge writes the binary to
`versions/<version>/loupe` in its config directory. A later check uses that
file again when it is still there. A worker never names that folder, because the
bridge deletes all but the two newest version folders.

Automatic updates are off unless `rules.yaml` holds `autoUpdate: true`. With
them off, the check stops before the download. The bridge logs
`update_available` once for each version and installs nothing. The agents page
then shows "Update available" and the version, with the command that installs
it. That command is `brew upgrade loupe` for a Homebrew install, and
`curl -fsSL https://<your Loupe>/install.sh | sh` in all other cases.
A bridge that runs a Homebrew binary acts as if updates are off, even with
`autoUpdate: true`, because only `brew upgrade loupe` replaces that binary. It
still updates the [skill packages](#skill-package-updates).

`loupe update auto on` or `loupe update auto off` sets the key. It adds the key
when the file has none, and changes a plain `true` or `false` on its line. When
it cannot change the line alone, it exits with status 1 and names the line to
edit. With `--keep`, a key that the file holds keeps its value. See
[`loupe update auto`](../../cli/README.md#loupe-update-auto).

An older CLI took a missing key as on. So the first start after a handover from
such a CLI adds `autoUpdate: true` to the rule file and logs
`auto_update_migrated`. `update.json` keeps this record for each rule file.
`defaultOff` lists each rule file that a new CLI started with, and no later
start of that file changes it. A start that is not a handover only adds the
file to `defaultOff`. When the file takes no new last line, the bridge logs
`auto_update_migration_failed` with the line to add by hand. It then adds the
file to `autoUpdatePending` and keeps updates on. Each later start of that rule
file, a handover or a plain restart, keeps updates on and tries again.

### Release signatures

Each release carries `checksums.txt.sig`, an SSH signature of `checksums.txt`
made with a release key. The CLI embeds the public keys that it trusts, the
active key and an offline backup key. The signature namespace is
`loupe-release`.

The check walks the candidates from the highest version down. For each one it
reads `checksums.txt` and its signature. When the signature is not valid for a
trusted key, the bridge logs `update_signature_rejected` with the version and
the reason, once for each version and process. It then tries the next lower
candidate. It installs the first release that verifies. So one bad release does
not block the updates below it. When no candidate verifies, the bridge installs
nothing and keeps its running version.

The server can also name release keys that the bridge must not trust. It sends
their fingerprints as `revokedReleaseKeys` beside `cliRange`, in the heartbeat
answer, in `GET /api/v1/bridge/events` and in `GET /api/versions`. The bridge
adds each one to `update.json` and never removes one. It refuses a signature
from a listed key, deletes a staged binary that such a key signed, and skips a
stored skill version that such a key signed. [Signing releases](../operating/release-signing.md)
covers the key rotation and the reinstall after a leak.

The skill package refresh makes the same check. A package version with a bad
signature is held back, and the refresh goes on to the next lower version. The
store keeps every version it holds, so a worker starts with the last good one.
The refresh writes the fingerprint of the key that verified a version into a
`.signer` file in the folder of that version.

### Skill package updates

The skill packages have their own release tags, `skills/<package>/vX.Y.Z`, and
their own version track. The bridge updates them in the same check as the CLI.
It reads the releases list once, and the CLI and the packages both use that
list. The check updates the packages when `autoUpdate: true` is set. The check
that `loupe update` starts updates them whatever the key says.

The bridge keeps every package that its store holds, and every package that the
skill list of a project names. For each package, it picks the highest release
that meets these conditions:

- The release is not a draft or a prerelease.
- The release has the archive `<package>_<version>.tar.gz`, `checksums.txt` and
  `checksums.txt.sig`.
- The store does not hold the version, and no higher version.

The bridge checks the signature of `checksums.txt`, as
[Release signatures](#release-signatures) says. It downloads the archive and
compares its SHA-256 with `checksums.txt`. It refuses an archive that holds an absolute path, a `..` path, a link that
leaves the package, a hard link, or more than 5000 entries or 50 MB. It
unpacks the archive in a temporary folder next to its place in the store, and
then renames the folder. So the store never holds a half-written version.

The bridge leaves a version out, and tries the next lower release, in these
cases:

- The `minCli` of the version is above the running CLI. A development build
  meets every `minCli`.
- The store cannot meet the whole `requires` set of the version, which also
  covers what those packages need in turn. The bridge tries again in the same
  check, so a package that needs a package of the same check can install after
  it.

The store can already hold a version above the one a worker gets, such as one
that a former CLI installed. That version stays out in the same way, and the
package reads as failed with the reason.

A failed update changes nothing else. The bridge logs
`skill_package_update_failed` with the reason, keeps the versions in the store,
and goes on with the CLI update. The result of the CLI update stays the same.
A package name with no release at all fails with the reason. A version is not
installed again once the store holds it, and a version that needs a newer CLI is
not downloaded again until the bridge restarts.

An update restarts nothing. A running worker keeps its package versions, and
the next worker of a project takes the new ones. The bridge logs
`skill_package_installed` for each version it adds.

The heartbeat carries one row for each package in `skills`. `version` is the
highest version in the store that the CLI can use, and `none` when there is
none. `state` is `current`, or `failed` with the `reason` of the last update.
The store keeps that failure, so a failure of a manual `loupe update` shows too,
also when that command runs in its own process. A failure ends when an update
of the package succeeds, or when the store holds another version.
The [agents page](#a-worker-account-with-its-own-plugins) shows the rows.
`loupe status` prints them too.

`loupe update` updates the packages first, and then the CLI. It prints one line
for each package, such as `skills: loupe 1.4.0 installed`. For a Homebrew install,
it updates the packages and then prints the `brew upgrade loupe` line.

### At start

A bridge reads `GET /api/versions` before it starts. This route needs no
sign-in, and it names the API versions and the CLI range of the server. A server
without the route is too old for this CLI, and the bridge exits with a sentence
that says to upgrade Loupe. A version outside the range gets one of these
results:

- A development build or a build of a checkout warns once on stderr and runs.
- A release binary updates itself when `autoUpdate` is `true`, and then exits
  with "start the bridge again". When it cannot, it exits with the reason. A
  directory that takes no new file is named in that reason.
- A release binary with `autoUpdate` off exits with "Run: loupe update".
- A release binary in a setup that runs the shared binary exits with
  "Run: LOUPE_CONFIG= loupe update". That command runs in the default setup, which
  owns the shared binary. A plain `loupe update` with `LOUPE_CONFIG` set or `-c`
  installs only the panel.
- A Homebrew binary exits with "Run: brew upgrade loupe".
- A binary above the range exits with "Upgrade the server".

### Draining

A running bridge that falls outside the range drains at once, and then tries the
same update. It starts no new work, and the runs that already started go on. This
also holds for a work offer in the heartbeat answer that states the new range.
When the update hands over, the new version takes work. When the update cannot
run, the drain goes on. The bridge keeps sending
[heartbeats](../reference/bridge-heartbeat.md) with the update state `draining`,
logs `bridge_draining` once, and checks again every hour. The agents page shows the chip "Draining: needs ^2.0". When the
version is back inside the range, because the bridge updated or the server
changed its range, the bridge logs `bridge_resumed` and takes work again. A
development build and a prerelease never drain.

A bridge in a setup that runs the shared binary, and a Homebrew binary, never
install a release. They drain in the same way, and `bridge_draining` names the
command that replaces the binary. They resume when the server changes its range.
After the command, start the bridge again, because a running bridge cannot hand
over to a binary that it did not install.

### Blocked

The bridge must be able to write the directory that holds its binary, after it
resolves symlinks. When it cannot, it logs `update_blocked` and the agents page
shows "Update blocked". This happens, for example, when the binary is in
`/usr/local/bin` and belongs to root. Move the binary to a directory you own,
such as `~/.local/bin`.

### The handover

The bridge replaces itself in the same process. These are the steps:

1. The bridge runs the new binary as `loupe bridge preflight`, with a limit of
   30 seconds. The new binary reads the rule file, runs the start checks
   against the server and calls `GET /api/v1/bridge/events`.
2. The bridge pauses. It starts no worker, and new requests wait in the queue.
3. The bridge waits up to 10 seconds for its run reports, its claims and its
   launches to go out. When they do not finish, the bridge resumes, logs
   `update_deferred`, and tries again at the next check. A reload in progress
   also defers the update.
4. The bridge writes its state to `handover-<hash>.json` in its config
   directory: the queue, the workers in flight, the chain counts and the id of
   the last event it read. It logs `update_handover`.
5. The bridge runs the new binary through `exec`. The process keeps its pid, the
   workers stay its children, and the lock and the control socket stay open.

The new version reads the state and takes over each worker, which logs
`worker_adopted`. It connects to the hub with the last event id, and the hub
replays what it published during the handover. The bridge drops each replayed
event it already handled, and logs `event_duplicate`.

A worker writes its output and its exit code to files, so the new version can
read how a worker ended that it did not start. Each worker has a directory
`runs/<runId>/` in the config directory, which holds `run.json`, `stdout`,
`stderr` and `status.exit`. The bridge deletes the directory after it reports the run.

The new version is healthy when its stream connects and one heartbeat lands,
both within 60 seconds. It then logs `update_applied`, and the agents page shows
"Up to date". It copies itself over the installed binary, through a rename in
the same directory, under `update.lock` in the config directory. It logs
`update_installed` when the installed binary changed. It deletes the staged
binaries except the new and the old version.

### Rollback

A new version that is not healthy in 60 seconds, or that fails to start, logs
`update_unhealthy`. It then runs the old binary through `exec`, with its current
state. When the old binary is healthy again, it logs `update_rolled_back` with
the reason `health`. The agents page shows "Rolled back from" and the version.
When run reports do not finish within 10 seconds, the new version logs `update_rollback_deferred`, keeps running and
waits another 60 seconds for its health.

A failed preflight or a failed `exec` also logs `update_rolled_back`, with the
reason `preflight` or `exec`. The old version then never stopped.

Some preflight failures are not a fault of the new binary. The preflight can
run out of time. The running version can also fail the same checks, for example
when the server answers 503 or the rule file has an error. The bridge then logs
`update_deferred` with the reason `preflight`, and the next check tries again.

Each rollback puts the version on the skip list in `update.json`, in the config
directory. The bridge never installs a skipped version on its own. A version
that a rollback started never hands over again. When it is not healthy either,
it logs `update_rollback_skipped` and keeps running.

### Recovery after a crash

A bridge can die between the handover and its health check. The handover file
then stays in the config directory, and the workers go on without a parent. The
next `loupe bridge run` on the same rule file reads that file, takes over the
workers that still run, and logs `update_recovered`. It follows each worker by
its pid, because the worker is no longer its child. When the bridge that died
ran another version, the start puts that version on the skip list and logs
`update_rolled_back` with the reason `crash`. So a supervisor that restarts the
bridge does not start the same crash again. A handover file that the
bridge cannot read moves to `handover-<hash>.json.bad`, and the bridge logs
`update_recovery_failed`.

### Updating by hand

`loupe update` asks each running bridge to check and install at once. With no
bridge running, it downloads, verifies and installs the release itself. It
ignores the skip list and `autoUpdate`. It refuses to update a binary that
Homebrew installed, and it then asks no bridge. It prints
`brew upgrade loupe`, changes nothing, and exits with status 1. A bridge that
runs a Homebrew binary also refuses the request of an older CLI. See
[`cli/README.md`](../../cli/README.md#loupe-update).

### Log events

| Event | What happened |
|---|---|
| `update_check` | A check starts |
| `update_available` | A release waits, and `autoUpdate` is not `true` |
| `update_unavailable` | The running version is outside the range, and no release fits |
| `update_blocked` | The bridge cannot write the directory of its binary |
| `update_download` | The bridge downloads a release |
| `update_verified` | The archive matches `checksums.txt` |
| `update_rejected` | The archive does not match, or holds no binary |
| `update_signature_rejected` | The signature of `checksums.txt` is missing or not valid for a trusted key. The event carries the version and the reason |
| `update_deferred` | The handover waits for the next check |
| `update_handover` | The bridge runs the new binary |
| `update_applied` | The new version is healthy |
| `update_installed` | The new binary replaced the installed one |
| `update_unhealthy` | The new version goes back to the old one |
| `update_rollback_deferred` | The rollback waits, because run reports are still in flight |
| `update_rolled_back` | A version went on the skip list |
| `update_recovered` | A start took over the handover of a bridge that died |
| `auto_update_migrated` | A handover from an older CLI added `autoUpdate: true` |
| `openrouter_prices_loaded` | The bridge loaded the OpenRouter price list. The event carries the model count |
| `openrouter_prices_failed` | A fetch of the price list failed, once for each run of failures. Level `WARN` |

[Output](../../cli/README.md#output) in `cli/README.md` lists every event with
its fields, the failure events included.

## Pause, stop and resume

The server can pause a bridge, stop or resume one of its runs, run a failed
command run again, and ask for the usage of an interactive run. Each heartbeat
tells the server that the bridge takes these commands, with
`capabilities: ["commands", "rerun-command", "session-usage"]`. It also names `git-identities`, because it reports its git identity, and `waits`, because it resumes a session when a wait ends.
[Pause and commands](../reference/bridge-heartbeat.md#pause-and-commands)
describes the protocol.

A paused bridge starts no queued run, and its running workers go on. It keeps
the pause in `pause.json` in the config directory, so a restart keeps it.

A stop of a queued run closes the run as `stopped`. A stop of a live worker
reports `stopping`, then sends SIGINT, SIGTERM and SIGKILL to the process group
of the worker. The flags `bridge.stop_sigterm_after_ms` and
`bridge.stop_sigkill_after_ms` set the waits between the signals. The run then
reports `stopped`, and the bridge never resumes it. A stop holds nothing, so
the next request of the card can start a worker. Against an older server with no
[held list](#held-cards), the bridge holds the card on a stop. It then starts
no worker for the card until a resume or a rerun of the card ends the hold.

A stop reaches the process group of the worker only. Work that the worker
started in another process tree keeps running, such as a PHPUnit run inside a
Docker container.

A resume continues the session of a run that ended, with a fixed prompt. The
bridge refuses it when it cannot read the card, when this machine holds no
transcript of the session, or when the work map no longer runs workers of the
kind of the run. [Resume](#resume) says which account a resume uses. Loupe
also sends a resume on its own when an
[inbox](../using/inbox.md) ask of the session closes. That resume names the
cause `ask-closed`, and its prompt tells the agent to read the answers. Loupe
resumes the session of a worker on its own when the [wait](../reference/worker-runs.md#waits)
of the worker ends. That resume names the cause `wait-ended`. The command
carries a `wait` object with the reason the wait ended and the conditions that were
true, and the prompt tells the agent why it resumed. The bridge needs the CLI
release that knows this cause, and an older bridge refuses the command. A resume
that the owner starts from an inbox item names the cause `inbox-action`. It uses
the prompt of a person's resume, plus a line that names the inbox item and the
action. The command carries the keys `inboxActionId`, `inboxItemId` and
`inboxItemNumber`. A work request that an inbox action sent carries the same
three keys. So does the first request of a rule after the owner retried its
pause from the inbox. The keys hold ids only. The line tells the agent to call
`inbox_get` with the item id and to read the note of that action. The prompt
of a work request also tells the agent to read the report of each stopped run
of the item with `worker_run_get`, because a new agent has no transcript of
that run. The bridge adds these lines only when the item id and the action id
are both set.

A rerun runs the command of a [command run](#command-action) again, after the
run ended as `failed`, `timed-out` or `lost`. The person selects **Run again**
on the run. The bridge queues the command as a new run that continues the
failed run. It refuses the rerun when the work map no longer runs a command of
the kind of the run, and when the card has a run that is open on this bridge.
It also refuses a command that reads a value the run lacks, such as the work
request id of a run from before the work map. A rerun or a resume carries the
context of the run's work request, so the command and the `before` command fill
the pull request and the document that the first run had. A bridge that does not report the
`rerun-command` capability gets no rerun, and the web UI disables the control.

A usage request asks for the token usage of one interactive run, which has no
worker process. The bridge reads the usage of the run's window from the
transcript of the session on this machine, subagents included, and
sends it as an estimate. It refuses the request when this machine holds no
transcript of the session. Only a bridge that reports the `session-usage`
capability gets a usage request.
[Pause and commands](../../cli/README.md#pause-and-commands) in `cli/README.md`
gives every field and log event.

## Before command

A worker entry can set `before`, a command that runs ahead of the worker. The
command makes or refreshes the folder the worker runs in, and prints that
folder as the last line of its output. The run reports the state `preparing`
while the command runs. It holds the run's worker slot and its card, so no
other run of the card starts first.

The run fails, and the worker does not start, when the command exits with a code
that is not 0, runs past its timeout, or prints a path that is not an existing
directory. It also fails when the bridge cannot read the command's output. The command runs again before each resume. A resumed conversation
starts in the folder its transcript records. It starts in the printed folder
only when the session has no transcript on this machine, or when the recorded
folder is gone. A recorded folder that the bridge cannot read fails the resume.

A failed `before` command reports its reason on the first line of the run output.
The second line is `command: <argv>`, the command with its placeholders filled.
Each argument is shell-quoted, and the line is cut at 300 bytes. The third line
is `command-sha256: <hex>`, the sha256 of the whole quoted command, so two
commands that differ after the cut never count as the same. The output of the
command follows. Loupe reads the command and the last output line to find a
setup failure that repeats (see [workflows](../using/workflows.md)). Pass a
secret to the `before` command through the environment, never as an argument,
because the argument now reaches Loupe in this line. A bridge older than this
release sends no `command:` line, and Loupe then names no command. This release
is the first CLI version that sends it.
[The before command](../../cli/README.md#the-before-command) in
`cli/README.md` gives the fields, the timeouts and the folder contract.

## Work entries of a project

One bridge can follow several projects that need different setup commands. A
project can list its own work entries under `projects.<slug>.work`. Each one
replaces the shared entry of the same kind for that project. A project uses the
shared entry for each kind it does not list.

```yaml
projects:
  loupe:
    dir: ~/Code/loupe
    work:
      implement:
        prompt: Implement card {cardNumber}.
        before:
          run: [bin/worktrees/bridge-before.sh, '{cardNumber}']
  make-plans:
    dir: ~/Code/make-plans
work:
  implement:
    prompt: Implement card {cardNumber}.
```

Here `make-plans` gets the shared entry and a plain worktree, and `loupe` gets
its own `before` command.

- A project entry has the same fields as a shared entry. It can be a [command entry](#command-action), with `action: command`.
- A project entry replaces the shared entry of its kind, whatever the action of each one. So a project that lists a worker entry does not run a shared command of that name.
- The bridge reports one list of kinds for all its projects. A kind that only one project lists is advertised and claimed. A request of that kind for another project runs the app prompt when `appPrompts` is on, and is skipped otherwise.
- A top-level experiment covers the shared entry only. A project entry of a covered kind runs without its variants. To run a trial on a project, put an `experiments:` block under the project, as [Experiments of a project](#experiments-of-a-project) says. An experiment covers only a worker entry about a card, so it never covers a command entry.
- `loupe bridge check` and `loupe bridge status` warn about a relative setup command that its project folder lacks, and about a kind that a project cannot run.
- `loupe bridge reload` names a project entry as `<slug>/<kind>` in its added, changed and removed lists.
- A [repository entry](#work-entries-of-a-repository) replaces both the project entry and the shared entry of its kind.

A bridge on a CLI older than this change refuses a `work` key under a project.
Move an entry under its project only after the CLI of the bridge machine is
updated.

A command entry under a project needs a CLI released after v2.10.2. An older CLI
refuses to load the whole rule file. Update the Loupe server before the CLI. An
older server ignores the heartbeat keys `projectId` and `exceptProjects`, so it
matches command entries by name alone. It can then show a project the command of
another project, or a shared command that the project replaces. The bridge still
checks the run against its own entry. It refuses the run as `entry-missing` when
the project has no such command, and as `entry-changed` when the `run` lists
differ.

## Work entries of a repository

A repository can commit its own work entries in `.loupe/bridge.yaml`, at its
root. The bridge runs them for the project whose folder holds that repository.
It runs only a copy that you confirmed for this machine. This needs the next
release of the CLI after v2.10.2.

```yaml
work:
  implement:
    prompt: Implement card {cardNumber}.
    before:
      run: [bin/worktrees/bridge-before.sh, '{cardNumber}']
  check:
    action: command
    run: [make, check]
    timeout: 10m
```

For its project, a repository entry replaces the entry of the same kind in
`rules.yaml`. That covers the [entry of the project](#work-entries-of-a-project)
and the shared entry. A kind that the repository does not list keeps its entry
from `rules.yaml`. A kind that only the repository lists is advertised and
claimed.

### The file

- The file holds one YAML document with the single key `work`. Write `work: {}` to list no entry.
- It is at most 64 KiB of UTF-8 text. No string in it holds a NUL byte.
- It takes no YAML anchor, alias or merge key (`<<`). The error names the line. Write each value out.
- `confirm` prints the entries as YAML. It refuses a file whose entries print as more than 64 KiB or 2000 lines.
- On the default branch it must be a regular file. `confirm` refuses a link.
- An entry takes the keys of an entry in `rules.yaml`, with the same rules for each `action`. It refuses `permissionMode`, so use `permissions`.
- An `account` and a `workerPool` must exist in `rules.yaml`. The file declares no account, pool, hook or launch command of its own.
- `action: interactive` needs `launch.command` in `rules.yaml`.
- The `timeout` of a command entry is at most 20 characters long, such as `10m`.

### What an entry inherits

A worker entry takes each of `account`, `model`, `permissions` and `workerPool`
that it leaves out from the `rules.yaml` entry that it replaces. An interactive
entry takes `account`, `model` and `permissions` the same way. A command entry
takes nothing. No entry takes `prompt`, `before`, `refresh`, `reset` or
`subject`, so write each one that you need.

An experiment of the project in `rules.yaml` can cover a repository entry, also
of a kind that only the repository lists. The file then loads only while a
confirmed copy lists that kind, or while the bridge drops a copy that
[may list it](#a-copy-that-fails-its-check). With no copy at all, the kind has
no entry and the file fails to load.
A top-level experiment covers the shared entry only.

### Permission rules

A repository entry cannot raise what an agent may do. The bridge compares it
with the `rules.yaml` entry that it replaces, as that entry is written. It does
not read the variants of an experiment. The levels, from tight to loose, are
`read-only`, `workspace` and `full`.

An entry that has a level, its own or an inherited one:

- `read-only` always passes.
- A higher level must not be looser than the level of the `rules.yaml` entry.
- When that entry names no level, `defaults.permissions` is the limit. This holds only when both entries run a worker, and neither of their accounts sets `permissionMode`.
- When neither of these gives a limit, the repository entry can name `read-only` only.

An agent entry that ends with no level must pass each rule here:

- A worker entry cannot replace an interactive entry that has no level. Set `permissions: read-only`, or keep `action: interactive`.
- An interactive entry cannot replace a worker. A session with no level takes its mode from the folder settings, and a flag of the bridge can limit any worker. With `appPrompts: true`, a kind that `rules.yaml` does not list runs a worker too. A level on the `rules.yaml` entry is inherited, so the interactive entry then has that level.
- An entry on another account than the `rules.yaml` entry passes when both accounts have the same harness, and the files give both the same mode. A mode that no file names is unknown, so it never passes this way. A worker entry also passes when `defaults.permissions` is set and neither account sets `permissionMode`. Otherwise set `permissions: read-only`, drop `account`, or set a level on the entry of `rules.yaml`. With no entry in `rules.yaml`, the comparison is with `defaults.account`.

These rules read no flag of `loupe bridge run`, so each load agrees.

A command entry has no level. It runs its command with your rights, so read each
command before you confirm it.

### Confirm the entries

Anybody who can commit to the default branch can change the file. The bridge
therefore runs only the bytes that you confirmed:

```bash
loupe bridge entries confirm --project loupe
```

The command asks origin for its default branch, fetches it and reads the file on
it. It prints each entry and each change against the confirmed copy, and asks
`Run these entries for loupe? [y/N]`. After a yes it stores those bytes in
`repository-entries/<slug>.yaml` in the config directory. It then asks the
running bridge to reload. See
[`loupe bridge entries confirm`](../reference/cli.md#loupe-bridge-entries-confirm).

A confirmation covers the text of the entries. It does not cover a script that a
command runs, and such a script can change with no new confirmation.

`loupe init` runs the same flow for the project of the repository, in its
entries step. [`loupe init`](../reference/cli.md#loupe-init) describes that
step. A running bridge asks you nothing, and never confirms a change on its own.
After a change of the file reaches the default branch, run one of the two
commands, or [confirm from the inbox](#confirm-from-the-inbox).

When `loupe init` starts its blocker agent, the agent can propose a first
`.loupe/bridge.yaml` for a repository that holds setup or teardown scripts. The
file goes in the `loupe/init` pull request. After the merge, you still confirm
it. This needs the `loupe-lifecycle` plugin 0.4.27 or later.

### Confirm from the inbox

A bridge can also take your confirmation from Loupe. It needs
[`acceptEntries: true`](#accept-entries-from-loupe) in `rules.yaml`, the key
that also lets Loupe add a command entry. This needs the next release of the CLI
after v2.10.2, and a Loupe server that sends the request.

Each [heartbeat](../reference/bridge-heartbeat.md) sends the key
`repositoryEntries`, with one row for each followed project. A row holds the
[state](#the-state-of-a-repository-file), the branch and the two blob ids. A
project with a change that waits reads `pending`, also behind a confirmed copy
that fails its check. The bridge sends this key with and without
`acceptEntries`. The capability `confirm-entries` goes out only with it.

Only a `pending` row holds a diff. It is the text that
`loupe bridge entries confirm` prints before its question, with the same
escapes. So Loupe receives the text of your entries and of the confirmed copy,
and the origin URL without its user and password.

The row marks its diff as cut in these cases. Confirm such a change in the
terminal.

- The diff is longer than 16 KiB. The bridge cuts it after a whole line when it can.
- The diffs of all projects take more than 512 KiB of the heartbeat. Each later one that does not fit is replaced by the command to run.
- The change cannot be shown. The file does not parse, is not a regular file or is too large. The diff then holds the reason.

The heartbeat reads local git alone, within 5 seconds for all projects. A
project that git cannot read in that time reads `unreadable`. A partial clone
lacks the blob of a new file, so the bridge fetches that blob after it notices
the change.

For a confirmation, Loupe sends a work request with the capability
`confirm-entries` to one bridge. The `prompt` field holds the id of the blob
that you saw, and is empty when you confirm the removal of the file. Loupe sends
no file text. The bridge starts no agent and takes no worker slot. It does this:

1. It checks that `acceptEntries` is on.
2. It fetches the default branch of origin, as it does to [notice a change](#how-the-bridge-notices-a-change). It never changes `origin/HEAD`, and `ssh` cannot ask you anything.
3. It compares the blob on that branch with the blob of the request. It never gives the id of the request to git.
4. It waits for a reload that already runs. It then checks again that `acceptEntries` is on, in the running rules and in `rules.yaml`, and that the project still has the same folder. It also checks that the fetched ref still holds the blob.
5. It checks the file as `loupe bridge entries confirm` does.
6. It stores the copy, with `inbox` as the path of the confirmation, or removes it. It then reloads, and settles the request as `done`. A request for a blob that is already confirmed reloads and is done.

The bridge refuses a request with one of these reason codes:

| Reason | Meaning |
|---|---|
| `not-accepted` | `acceptEntries` is off |
| `unknown-project` | The rule file maps no folder for the project, or the folder changed during the request |
| `fetch-failed` | The fetch failed, or the folder has no git origin. In the second case only the terminal can remove the copy |
| `blob-changed` | The default branch no longer holds the file that you saw |
| `check-failed` | The file fails its check, or its entries are too long to print. Also when it makes the bridge drop the copy of another project, which the terminal only warns about |
| `write-failed` | The bridge could not read or write the copy or the record of the fetch. Also when another confirmation, such as one in the terminal, changed the copy during the request. The bridge then keeps that copy |
| `reload-failed` | The reload failed |

After a failed reload, the bridge puts the old copy back, byte for byte, also
when that copy could not be read as a copy. With no old copy, it removes the new
one. It does the same when the reload succeeds and drops the new copy, and then
reloads again. That request gets `check-failed`. When another writer changed the
copy meanwhile, the bridge keeps it. A refusal logs `work_request_refused` with
the reason and the error. A confirmation logs `entries_confirmed` with the blob.

A compromised server can send this request without your click. It can confirm
only the file that the default branch of origin holds, so it also needs a push
to that branch. Leave `acceptEntries` off to keep each confirmation in your
terminal.

### How the bridge notices a change

The bridge fetches the default branch of origin for each project when it
starts, and again at each reload that it applies. It also fetches again when
the start of a new binary fails during an update. It does not wait for these
fetches, so a slow origin delays no start, reload or claim. At most 8 run at
once, and each one has 60 seconds. This needs the next release of the CLI after
v2.10.2.

- The bridge asks origin for its default branch and fetches that branch alone. When origin names none, it takes the branch of its last record, and then `origin/HEAD`.
- This fetch never changes `origin/HEAD`. You can set that ref by hand, and a new card worktree reads it first.
- Its git commands run in a session of their own, with `GIT_TERMINAL_PROMPT=0`. So `ssh` has no terminal to ask you on. A fetch that needs an answer fails.
- A fetch that loses a ref lock to another fetch runs again, three times in all.

The bridge then compares the file with the confirmed copy. It does the same
after the fetch for a new card worktree or a new
[inbox item worktree](#an-item-with-no-single-card). A run that reuses a
worktree fetches nothing.

| Log event | Level | Fields and meaning |
|---|---|---|
| `repository_entries_pending` | `INFO` | `project`, `branch`, `confirmed_blob`, `pending_blob`, `message`. A change of the file waits for you, also behind a confirmed copy that fails its check. The message gives the command that confirms it. It logs once for each change: again only when one of the two blobs changes, or after a time when nothing waited. A bridge that starts again logs it again |
| `account_probe_failed` | `INFO` | `account`, `reason`, `detail`. The probe or the check of an account with an expired login did not pass, so the account stays off. See [Expired logins](#expired-logins) |
| `repository_fetch_failed` | `INFO` | `project`, `error`. The fetch at a start or at a reload failed. The level is `INFO`, so an offline start leaves the last warning or error of `loupe bridge status` as it was |
| `repository_fetch_not_recorded` | `INFO` | `project`, `error`. The bridge could not write the record of a good fetch |

A good fetch leaves a record in `repository-fetches/<slug>.json` in the config
directory. It holds the project folder, the origin URL, the time and a default
branch. The record counts only for that folder and that origin. The bridge,
`loupe bridge entries confirm` and `loupe init` write it.

Fetches can end out of order. The record then keeps the branch of the fetch
that asked origin last, and the newest time of a fetch of that branch. A lock on
`repository-fetches/<slug>.lock` orders the writes of all processes.

The bridge stores only a branch name that origin gave. `confirm` and
`loupe init` store the branch that they read, also after a no. After the fetch
for a worktree, the bridge writes the time only when that fetch brought the
branch that the state reads. It then keeps the branch of the record.

### A copy that fails its check

A confirmed copy can stop passing, for example after you remove an account from
`rules.yaml` or lower a level there. The bridge also drops a copy that would make
it report more work kinds, capabilities or command entries than Loupe takes in a
heartbeat. Loupe takes 50 command entries, one for each shared command and one
for each command of a project. The bridge counts the projects in name order, so
the same files always drop the same copy.

The bridge then runs no repository entry of that project, so each kind falls
back to its entry in `rules.yaml`. The other projects keep their entries. The
bridge logs `repository_entries_invalid` with the project and the reason, at the
start and at each applied reload. `loupe init` lists the copy as something to
fix.

A project experiment can cover a kind that the dropped copy listed. When
`rules.yaml` alone gives that kind no worker entry for a card, the experiment
leaves the kind out, and the rest of the file loads. The experiment still covers
its other kinds. The reason in the log names each kind that it leaves out. When
the bridge cannot read the list of the dropped copy, this applies to each such
kind in the experiments of the project. A kind that the dropped copy did not list
still needs an entry, or the whole file fails to load.

[Accept entries from Loupe](#accept-entries-from-loupe) refuses a name that the
repository entries of the project hold. It also refuses an entry that would make
the bridge drop a copy.

### The state of a repository file

`loupe bridge check` prints the state of each project that has a file or a
confirmed copy. `loupe bridge status` prints a line for each project in the state
`pending`, `invalid` or `unreadable`.

| State | Meaning |
|---|---|
| `none` | There is no file and no confirmed copy. A folder with no git or no origin and no copy reads `none` too |
| `confirmed` | The file on the last fetched ref is the confirmed one |
| `pending` | The file differs from the confirmed copy, or no copy is confirmed yet. A file that the branch no longer holds is pending too, and so is a changed origin URL |
| `invalid` | The confirmed copy fails its check. It wins over `pending` |
| `unreadable` | There is an origin or a copy, and git cannot read the ref. The line gives the reason |

Neither command fetches. Each one reads `origin/<default branch>` as git last
fetched it. A change on origin therefore shows only after a fetch, by a
[running bridge](#how-the-bridge-notices-a-change), by `confirm`, by
`loupe init` or by you.

The default branch is the first of these that exists:

1. The branch in the record of the last good fetch.
2. The branch that `origin/HEAD` names.
3. The branch of the confirmed copy.

Both commands show how old the state can be. `loupe bridge check` ends the line
of a project with `(last good fetch at <time>)`, also when the project has no
file. Its `--json` output holds the
time as `repository.lastFetchAt`. `loupe bridge status` prints a
`Last fetch:` line for each project that has a record, in every state. With no
record, no time shows.

`loupe bridge reload` names a repository entry `<slug>/<kind> (repository)`.

## Worker isolation

`defaults.isolation` keeps the workers of different cards out of one checkout.
It takes `worktree` or `none`. The default is `worktree`, and the bridge refuses
the file at start for any other value.

```yaml
defaults:
  account: claude
  isolation: none
```

With `worktree`, the bridge makes a git worktree for a card before the first
worker of the card. The folder is `<config dir>/loupe/worktrees/<project>/card-<number>`,
next to the `runs` folder. It lies outside your repository, so the source
checkout stays clean. The worktree starts detached at the default branch of the
project. The bridge fetches `origin` first, and a failed fetch does not stop the
worktree. The fetch names the refspec
`+refs/heads/<branch>:refs/remotes/origin/<branch>`. So it updates the tracking
ref also when no refspec of the clone covers the branch. Without an `origin`
branch, the worktree starts at the local branch.

Later workers of the same card reuse the folder, with the changes the earlier
workers left. A resume still starts in the folder that its transcript records.
When the bridge cannot make the worktree, the run fails and its output gives the
reason. A new worktree has no installed dependencies, so a repository that needs
an install step still needs a [before command](#before-command).

The worktree applies to a worker of a work request about a card. It does not
apply to an entry with a `before` command, because the folder that command
prints wins. It does not apply to an interactive or a command entry. With
`none`, a worker runs in the project folder, as it did before the option existed.
A reload reads the option again, and a run that is already in progress keeps its
folder.

The bridge removes the worktree of a card on its `teardown` request when
`isolation` is `worktree`. It runs `git worktree remove --force` for the card
folder and then `git worktree prune` in the project folder. A folder that is
already gone is not an error. The run reports as a command run.

With no `teardown` entry for the project, shared or its own, the bridge does the
removal alone and starts no agent. A `teardown` entry with `action: command`
runs first, and the removal follows
whatever the command returned. A failed command keeps its exit code. A failed
removal fails the run only when the command passed, and its git output is in the
run output. A `teardown` entry that runs a worker or an interactive session
replaces the removal, so the bridge then leaves the worktree in place.

## Worker folders

Each card gets a folder of its own with no setup from you. With the default
`defaults.isolation: worktree`, the bridge makes a git worktree for the card at
`<config dir>/loupe/worktrees/<project slug>/card-<number>`, as
[Worker isolation](#worker-isolation) says. Set `defaults.isolation: none` to
run every worker in the project folder.

Write a `before` command when the folder needs setup that the bridge does not
do. Examples are an install step, a branch name of your own, or a folder that
lies somewhere else. The folder of the command wins over the worktree of the
bridge. Add `before` to each worker entry that edits code, usually `implement`
and `fix`:

```yaml
work:
  implement:
    before:
      run: [bin/worktree-for-card.sh, "{cardNumber}", "{cardId}"]
    prompt: |
      Loupe asks for {kind} work on card {cardNumber}.
```

The command follows this contract:

- The bridge runs it as an argv list, with no shell, in the project `dir`.
- Its elements can use `{cardNumber}` and `{cardId}`, and the context placeholders such as `{epicBranch}`.
- The last line of standard output that is not empty must be the folder path. A relative path resolves against the project `dir`.
- An exit code that is not 0 fails the run, and no agent starts.
- It runs again before each resume, so it must work when the folder already exists.
- The timeout is `15m` by default and `60m` at most.

Pass `{epicBranch}` to cut the folder of an epic child from its epic branch,
such as `--epic-branch={epicBranch}`. The value is empty for any other card, so
the command must then cut the folder from the default branch.

### Folder guard

When a `before` command prints a folder, the bridge checks it and starts no
worker when a check fails. The run then fails with a reason that starts with
`folder-refused` and names the folder. A command that prints no folder is not
checked.

- The folder must be a linked worktree of the project repository, at the top of that worktree. The main checkout, a folder inside a worktree and the folder of another repository fail.
- No other live run of the bridge may work in the folder. The bridge checks one folder at a time, so two runs that print the same folder cannot both start in it.
- The folder must belong to the card. The bridge keeps a claim file, `loupe-card`, in the git directory of the worktree (`git rev-parse --git-dir`). The file holds the card id, lies outside the working tree, and goes away with the worktree.

The bridge reads `git worktree list` just before the `before` command. A folder
with no claim file passes and gets the claim when the command made it in this
run. A folder that already existed and has no claim fails, because a person or
another tool can have made it.

A `before` command that fails still claims the worktree it made for the card,
so the next run of the card passes in that folder. The bridge claims it only
when the command made exactly one new worktree.

The `before` commands of one project run one at a time, from that list until
the check of the printed folder. So a worktree that another card's `before`
command makes cannot pass as the worktree of this run. Cards of one project
therefore wait for each other's `before` command. Cards of different projects
do not wait. A run that a new image adopts during a handover holds the same
lock until the check of its folder, so a new run of that project waits for it.

The bridge reads that list without a worktree whose folder is gone. So a
worktree that the `before` command makes again at the same path passes as new.

At its first start with the guard, the bridge stores the worktrees of each
project in `adoption.json` in its config folder. It also writes the file
`loupe-adopt` into the git directory of each of these worktrees. Such a worktree
passes once and gets its claim, so a card worktree that an older CLI made
resumes with no step from you. A worktree leaves the list when a card claims it,
or when it is gone. A new worktree at the same path has no `loupe-adopt` file,
so it does not pass through the list.

A `before` command that an older CLI started can still run when the new CLI
takes over. The new CLI then uses the adoption list as the worktree list of that
run. A worktree that the command makes after the first start therefore passes
as made in this run.

A worktree that you make by hand later needs a manual claim. The
`folder-refused` reason names the file. Write the card id into
`$(git -C <folder> rev-parse --git-dir)/loupe-card`, then resume the run.

A resumed session still starts in the folder where it began. A session that
began in the project folder stays there, and new workers use the new folders.

A folder from your own command needs your own cleanup. The workflow asks for
`teardown` each time a card reaches a terminal column. Add an entry that removes
the folder:

```yaml
work:
  teardown:
    action: command
    run: [bin/remove-worktree.sh, "{cardNumber}"]
```

### Reuse the worktree hooks of Claude Code

A repository can already make and remove its worktrees for Claude Code, with a
`WorktreeCreate` and a `WorktreeRemove` hook in `.claude/settings.json` or
`.claude/settings.local.json`. The hidden commands `loupe hook worktree-create`
and `loupe hook worktree-remove` run those hooks as bridge commands, so the
repository keeps one script for both uses. They need a CLI release that has
the `hook` command. `loupe init` checks each hook on its own. It proposes the
`before` entry for a `WorktreeCreate` hook. For either hook, it proposes a
`teardown` entry in the shared `work` map when no `teardown` entry runs for the
project. So a repository with only a `WorktreeRemove` hook gets its cleanup too.
When a `teardown` command entry already runs for the project, its own or the
shared one, it proposes to add the hook command to that entry.

```yaml
projects:
  make-plans:
    dir: ~/Code/make-plans
    work:
      implement:
        prompt: Implement card {cardNumber}.
        before:
          run: [loupe, hook, worktree-create, --project, "{project}", "card-{cardNumber}"]
work:
  teardown:
    action: command
    run: [loupe, hook, worktree-remove, --project, "{project}", "card-{cardNumber}"]
```

Both commands run in the project `dir` and read the settings files of that folder.
A project entry replaces the shared entry of its kind, so it needs a `prompt`
of its own. Copy the `prompt` and the other fields of the shared entry into it,
then add the `before` command.

- `worktree-create <name>` writes a JSON payload to stdin with three of the
  fields that Claude Code sends: `hook_event_name`, `cwd` and `name`. It sets `CLAUDE_PROJECT_DIR` to
  the project folder and runs the hook command with `sh -c`. It prints the last
  line of the hook output, which is the folder, and sends every other output line to stderr.
- Both commands find the worktree of a name with `git worktree list`. A worktree whose claim names that name and the `--project` slug matches first, in any folder and on any branch. Otherwise an unclaimed worktree whose folder or branch has that name matches.
- When the worktree of that name already exists, `worktree-create` prints its folder and skips the hook, because a `before` command runs again on each resume.
- `worktree-create` writes the claim file `loupe-hook-worktree` into the git dir of the worktree at the folder that the hook printed. A relative folder counts from the project folder. The claim holds the worktree name and the `--project` slug. That dir lies outside the working tree, and it goes away with the worktree. It does not claim a worktree that already existed before the hook ran, or a folder that is no linked worktree of the project. When the hook prints a worktree that another claim names, such as the hook worktree of another project, `worktree-create` fails and changes no claim.
- Both commands hold the lock file `loupe-hook-worktree.lock` in the common git dir of the repository. `worktree-create` holds it from the lookup to the claim, and `worktree-remove` from the lookup to the removal. So a second project entry that shares the repository waits while a hook runs, and never reuses a worktree before its claim lands.
- `worktree-create` fails when no `WorktreeCreate` command hook exists, when the hook exits with a code that is not 0, or when it prints no folder.
- `worktree-remove <name>` sends three of the fields of Claude Code: `hook_event_name`, `cwd` and `worktree_path`.
- `worktree-remove` acts only on a worktree that carries the claim of that name and slug, or that is the bridge worktree `<config dir>/worktrees/<project>/<name>` of the `--project` slug. It leaves any other worktree of that name, such as one that a person made, and says so on stderr.
- Two project entries can share one repository, and each bridge worktree of a card then has the same name. Both commands skip a worktree in the worktree folder of the bridge that belongs to another slug, and a worktree whose claim names another slug. Without `--project`, they skip every bridge worktree.
- Neither command sends `session_id`, `transcript_path` or the other common fields of a Claude Code hook. The bridge runs the commands before the worker session starts and after the last worker ends, so no session and no transcript exist. A hook that needs those fields does not work as a bridge command.
- A `WorktreeRemove` hook can leave the git removal to its caller, as Claude Code removes the worktree after the hook. When the worktree is still there after the hook, `worktree-remove` runs `git worktree remove --force` and `git worktree prune`. It does the same in a project with a `WorktreeCreate` hook and no `WorktreeRemove` hook.
- `worktree-remove` does nothing when the project has no such worktree, has neither worktree hook, or does not own the worktree.
- The command of the `teardown` entry does nothing in a project with no hook, so one entry in the shared `work` map serves every project.
- A project can list its own `teardown` command entry, which replaces the shared one for that project. Put in it each cleanup command that the project needs. This needs a CLI released after v2.10.2.
- When a `teardown` command entry already runs for the project, run both commands in it. Wrap them in `sh -c`, and pass each placeholder as an argument. `loupe init` proposes this change:

  ```yaml
  work:
    teardown:
      action: command
      run: [sh, -c, 'loupe hook worktree-remove --project "$1" "card-$2"; s=$?; bin/teardown.sh "$2" || exit; exit $s', sh, "{project}", "{cardNumber}"]
  ```

  Both commands run, and the entry fails when either fails.

A command entry waits until a running worker of the same card ends. The bridge
does not retry a failed command. With a bridge worktree, the bridge also
removes its own folder after a `teardown` command entry, or alone when no
`teardown` entry runs for the project. [Before command](#before-command)
and [Command action](#command-action) give the details.

## Refresh and reset commands

A worker entry can set `refresh` and `reset` next to `before`. They have the
same shape as `before`, and neither prints a folder. A worker runs
`loupe env refresh` or `loupe env reset`, and the bridge runs that command of
the worker's entry in the worker's folder. A skill can therefore ask for an
environment refresh after a merge, while the command itself stays in the rule
file. Exit code 0 means the command ran or the entry names none, 1 means it
failed, and 2 means the process is not a bridge worker.
[The refresh and reset commands](../../cli/README.md#the-refresh-and-reset-commands)
in `cli/README.md` gives the details.

## Recover entry

The workflow opens a `recover` request after the work of a rule fails and its
retries run out. The request names the failed rule in `{ruleId}` and the refusal
code in `{reason}`. A worker entry for it needs the `loupe-stage-recover` skill
and a folder that holds the card branch. This entry makes that folder with git
alone, so a broken app setup cannot stop the recovery:

```yaml
work:
  recover:
    permissions: full
    before:
      run: ["scripts/git-worktree", "{cardNumber}"]
      timeout: 5m
    reset:
      run: ["scripts/remove-worktree", "{cardNumber}"]
    prompt: |
      Use the loupe-stage-recover skill.
      Card {cardNumber} (cardId {cardId}) in project {project} (projectId {projectId}).
      Rule {ruleId} failed with {reason}.
```

`scripts/git-worktree` runs `git worktree add` for the card branch and prints
the folder. `scripts/remove-worktree` removes a folder that is broken, and the
worker asks for it with `loupe env reset`. Both scripts belong to your
repository. The recovery ends done when it fixes the cause, and the failed rule
then gets one last try. [Workflows](../using/workflows.md#pauses-and-retries)
describes the escalation.

## Command action

An entry with `action: command` runs a command for the card, and starts no
agent. Use it for a step that needs no judgement, such as the teardown of a
card's worktree when the card reaches `done`:

```yaml
work:
  teardown:
    action: command
    run: ["bin/teardown.sh", "{cardNumber}"]
```

A command entry can sit in the shared `work` map or under a project, as
[Work entries of a project](#work-entries-of-a-project) says.

`run` is an argv list, and no shell reads it. Under worktree isolation, the
bridge wraps the `run` of a `teardown` entry in `sh` to remove its worktree
afterwards. It passes each element unchanged, and the removal shares the
`timeout` of the entry. Each element takes the placeholders that a prompt takes. The command runs in the project's `dir`, with
the bridge's environment. `timeout` defaults to `10m`, and the check refuses
more than `60m`. The check refuses `prompt`, `account`, `model`,
`permissions`, `workerPool`, `before`, `refresh` and `reset` on a command
entry. A worker or interactive entry cannot set `params` or `description`.

### Command parameters

A command entry can set `description`, and `params`. `run` names a parameter
as a placeholder, such as `{out}`:

```yaml
work:
  design-export:
    action: command
    description: Export the weekly report
    params:
      out: { pattern: "var/[a-z-]+", description: The export folder }
    run: ["scripts/export-report", "{out}"]
```

Each parameter needs a `pattern` in RE2 syntax, with no lookahead and no
backreference. The bridge wraps it as `^(?:pattern)$`, so a value must match
whole. The value fills one element of `run` and never splits. The check refuses
a parameter with no pattern, a pattern that does not compile, and a name that is
a built-in placeholder. A pattern is only as strict as the operator writes it,
so write the narrowest pattern that fits. A loose pattern lets a value such as
`--exec=...` through.

The heartbeat lists the shared command entries and those of each project, with
their parameters. It also lists each worktree of the followed projects. It holds
at most 50 command entries, the shared ones first. When the rule file has more,
the bridge logs `command_entries_cut` with the names that it leaves out. It logs
the line at start and at each reload. Loupe cannot offer to run those entries.
[The heartbeat reference](../reference/bridge-heartbeat.md) gives the rows. The
bridge always reports the capability `run-command`.

### Running an entry from the inbox

When the owner confirms a "Run a command" action in the [inbox](../using/inbox.md#running-a-command),
Loupe opens a work request for this bridge only. The request names the entry, a
branch, a value for each parameter, and the `run` list that the owner confirmed. The bridge checks the request again
against its own `rules.yaml`, and settles it as refused, with a reason code,
when a check fails:

- `entry-missing`: the entry that runs for the project under that name is no
  command entry, or no entry has that name. The entry of the project comes
  first, then the shared one.
- `entry-changed`: the `run` list of the entry is not the one the owner
  confirmed.
- `param-invalid`: a value is missing, undeclared, or does not match the whole
  pattern.
- `worktree-missing`: `git worktree list` shows no folder with that branch.
- `placeholder-missing`: `run` uses a placeholder with no value.

The bridge runs the command in the folder of the branch. The run reports
`queued`, `running`, then `succeeded` or `failed`, with the end of the output,
as [Command runs](../reference/worker-runs.md#command-runs) says. The inbox
shows that state and output. A success closes the to-do or resumes the waiting
worker. A failure keeps the item open, with **Run again**.

While the command runs, the bridge merges its standard output and standard error
into one stream. About once a second it sends the new bytes to
`PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}/output`, with the byte `offset`
of the first byte. Loupe stores the text only when `offset` equals the number of
bytes it holds, and answers with that number as `length`. The bridge sends again
from `length` after a lost answer or a refused offset. The last piece goes out
before the report that ends the run. A stream that fails never fails the run.
[Appending the output of a run](../reference/worker-runs.md#appending-the-output-of-a-run)
has the request and the 1 MiB limit. The inbox page reads the stored log, so it
shows the output as it arrives and keeps it after the run.

Update the CLI before you add `params` to `rules.yaml`. A CLI from before this
change refuses the key, and the whole file fails to load. The output can
contain secrets that the command prints.

### Accept entries from Loupe

`acceptEntries: true` at the top of `rules.yaml` lets Loupe add a command entry
to the file, after the owner confirms. The bridge then reports the capability
`add-entry`. The key is off when it is absent.

The same key lets Loupe confirm a change to the
[work entries of a repository](#confirm-from-the-inbox). The bridge then also
reports the capability `confirm-entries`, which needs the next release of the
CLI after v2.10.2. A bridge that already has the key reports it after that
update.

You must set the key by hand. The bridge never sets it.

A compromised server could then add and run any command entry. It could run any
program as the bridge user. It could also confirm a file that somebody pushed to
the default branch of a repository. Turn the key on only when you accept that
risk.

When the owner chooses **Add to rules.yaml**, the server sends the bridge a work
request with the capability `add-entry`. The `prompt` field holds the entry
text: one YAML mapping with one key, the entry name. The bridge starts no agent
and takes no worker slot. It checks that the file still sets
`acceptEntries: true`, adds the entry to the shared `work` map, and checks the new
file as a normal load does. So each project runs the new command, unless it
lists its own entry of that name. It writes the file only when the checks pass.
It then reloads, as
`loupe bridge reload` does, and settles the request as `done` only when the
reload runs the entry. An add waits for a reload that already runs.

The bridge rewrites the whole file from its parsed YAML tree. Comments and
layout can change. Keep a copy of the file if the layout matters.

The bridge refuses a request with one of these reason codes, and leaves the
file as it was:

- `entry-invalid`: the text does not parse, holds more or less than one key,
  has a body that is no mapping, has an action other than `command`, or the
  new file fails its checks. An entry that would make the bridge drop the
  confirmed [repository entries](#work-entries-of-a-repository) of a project is
  one of them.
- `entry-exists`: the project of the request lists its own entry of this name,
  and that entry differs from the new one. For a project with no such entry, the
  shared `work` map holds a different entry of this name. An identical entry
  counts as present. The bridge then writes nothing, reloads, and settles the
  request as `done`. A confirmed entry of this name in the
  `.loupe/bridge.yaml` of the project gives this code too, even when the entry
  is the same.
- `not-accepted`: the file does not set `acceptEntries: true`.
- `write-failed`: the bridge could not read or write the file.
- `file-changed`: the file changed while the bridge added the entry. The
  bridge keeps the other edit and writes nothing. Try the add again.
- `reload-failed`: the bridge wrote the entry, and the reload after it failed.
  The bridge then puts the old file back, so the entry never shows as added
  while the bridge does not run it. When the file changed again after the
  write, the bridge keeps it, and the log line `entry_reload_failed` says so.

The bridge acts only on a request that names its own bridge id.

Update the CLI first. A CLI from before this change refuses `params` and
`acceptEntries` as unknown keys, and the whole file fails to load.

A command takes no worker slot. It holds its card, so it waits for a worker of
the card that runs, and a worker that arrives later waits for it. Commands on
different cards run at the same time. The run reports `queued`, then `running`
with no session. It ends as `succeeded` on exit code 0, and as `failed`
otherwise. A timeout, a kill, or a command that never starts gives the exit
code `-1`. The output of a failed run starts with the reason, and the end of the
command's output follows. Each report carries `"kind": "command"`, as
[Reporting a run state](../reference/worker-runs.md#reporting-a-run-state)
says.

The bridge does not retry a failed command. A person can select **Run again**,
as [Pause, stop and resume](#pause-stop-and-resume) says. A command that runs
when the bridge updates itself is handed over, and the new image waits for it.
[The command action](../../cli/README.md#the-command-action) in
`cli/README.md` gives every field and the queue rules.

## Work requests

A work request is one piece of work on one subject, such as a card, that the
server offers to the bridges. One bridge claims it, runs it, and posts the result. The top-level
`work:` map of `rules.yaml` says what the bridge runs for each kind of request.
[Workflows](../using/workflows.md#kinds-of-work) lists the kinds that the
shipped templates ask for.

```yaml
work:
  implement:
    prompt: Implement card {cardNumber} in project {project}.
  product-design:
    action: interactive
    prompt: /loupe-lifecycle:product-design {cardNumber}
  tech-design-session:
    action: interactive
    prompt: /loupe-lifecycle:tech-design {cardNumber}
  review:
    model: opus
    prompt: Run the loupe-stage-review skill for card {cardNumber} in project {project}.
  teardown:
    action: command
    run: ["bin/teardown.sh", "{cardNumber}"]
```

The key is the kind of work. Lifecycle asks for the kind `sync-epic` when a
child waits for a blocker outside its epic and the project has no GitHub App
installation. Its entry merges `origin/<default branch>` into a detached
`origin/epic/<n>`, pushes without force, and stops blocked on a conflict. It
also stops blocked when the merged pull requests of the blockers live in
another repository than `origin`. Loupe asks for this work only when that code
lives in one repository. The entry sets nothing else. When the run ends done,
Loupe records on the epic the blockers that were done when the work opened.

A worker entry takes `prompt`, `account`,
`model`, `permissions`, `before` and `workerPool`. A command entry takes
`run`, `timeout`, `description` and `params`. Each entry also takes `subject`.
The rule check refuses a field that the action does not use.

A work request is about a subject. The `subject` key of an entry names the
subject type that the entry runs, and it is `card` when you leave it out. An
entry skips a request about another subject type. An entry about a subject
that is no card cannot use `{cardId}` or `{cardNumber}`, and cannot open an
interactive session.

```yaml
work:
  analysis:
    subject: analysis
    model: sonnet
    prompt: Run the loupe-analysis skill for analysis {subjectId} of project {project}.
```

A bridge with `appPrompts: true` runs an analysis with no such entry, because
the request carries the prompt that Loupe ships. The `analysis` entry above
runs the analyses that the owner starts on the
[Reports](../using/analytics.md#reports) tab. The `loupe-analysis` skill of the
Loupe plugin does the work. A work request can name a model and an effort. A
request model replaces the `model` of the entry. A request effort reaches
claude as `--effort`. A work entry has no effort of its own. A request model
also skips the [experiment](#experiments) draw of a covered entry, so
the run joins no experiment. An analysis always names its model and its
effort.

A [discovery run](../using/workshop.md#run-discovery) is about a subject too, of
the type `discovery`. `{subjectId}` is the id of the run. Loupe asks for the kind
`discovery`, and for the kind `discovery-revise` after you ask for changes to the
report. A bridge with `appPrompts: true` runs both with no entry. A bridge
without it needs one entry for each kind, with `subject: discovery`. An entry
without that line runs work about a card, so it takes no discovery request.

```yaml
work:
  discovery:
    subject: discovery
    prompt: Run the loupe-discovery skill for discovery {subjectId} of project {project} (projectId {projectId}).
  discovery-revise:
    subject: discovery
    prompt: Run the loupe-discovery skill to revise the report of discovery {subjectId} of project {project} (projectId {projectId}).
```

A request about a subject that is no card gets no card worktree. With no
`before` command, its worker runs in the folder of the project. Uncommitted
changes in that folder can then show in a discovery report.

Both shipped workflow templates
request `teardown` each time a card reaches a terminal column. A `teardown`
request that no bridge takes waits until a bridge takes it, and the card does
not pause. With [worker isolation](#worker-isolation) on, the bridge removes
the worktree of the card without an agent. It does so after a `teardown`
command entry, or alone when no `teardown` entry runs for the project.

The `review` kind runs the `loupe-stage-review` skill of the Loupe plugin. The
worker reads the change of the pull request at its head commit, and sends its
findings with the `agent_review_submit` tool. It changes no file. Give the entry
its own `model`, because the reviewer should not be the model that wrote the
code. Use a `workerPool` apart from the `implement` entry, so a review does not
wait for a long implementation run. The entry needs a worktree only for the git
objects, so a `before` command is optional. A bridge with `appPrompts: true` and
no `review` entry runs the review prompt that Loupe ships with the request. That
run uses the account and the model defaults of an app prompt. A model that the
request names replaces the model. When a `fix` request starts for an agent
review, the `fix` entry runs
the `loupe-stage-fix-round` skill, which reads the findings from `card_get`.

The `design-review` kind runs the `loupe-stage-design-review` skill. The
worker reads a draft product design or a draft tech design, with its product
document, the code and the prototype, and sends its findings with the
`document_review_submit` tool. It changes no file and no document. Give the
entry its own `model`, and a `workerPool` apart from the design entries, as for
`review`. The entry needs no worktree, so it has no `before` command. A bridge
with `appPrompts: true` and no `design-review` entry runs the shipped prompt. A
bridge with no such entry and no `appPrompts` takes no design review. When no
bridge takes it, the request waits, the card shows that no bridge can run it, and
the draft stays hidden until the owner publishes it.

```yaml
work:
  design-review:
    model: opus
    prompt: |
      Use the loupe-stage-design-review skill.
      Card {cardNumber} (cardId {cardId}) in project {project} (projectId {projectId}).
      Loupe instance https://app.loupe.ac.
```

When a `product-design-revise` or `tech-design-revise` request starts for an
agent review, the same `loupe-stage-fix-round` skill answers the findings. It
revises the draft, and records one answer for each finding with the
`document_review_answer` tool. The request carries the reason `agent-review`.
Put the line `Fix reason: {reason}.` in the prompt of both entries, so the
worker can choose the agent review path. See
[Agent review of a design](../using/workflows.md#agent-review-of-a-design).

The file needs `work:`, or `appPrompts: true`. The bridge reports the
`work-requests` capability when the map has an entry or `appPrompts` is on.
A bridge without the `waits` capability claims no work request. A CLI of this
release always reports `waits`, so run `loupe update` on a bridge that lacks it.
The bridge reports
`interactive` too when an entry opens an interactive session. An entry for
the kind `session` makes it report `session` as well. It also
reports `subject-<type>` for each subject type other than `card` that an entry
names, such as `subject-analysis`. With `appPrompts: true`, it reports
`app-prompts` too, unless the account of `defaults.account` is off. A request
that needs a capability reaches only a bridge that reports it. A request that names a `subject-` capability and carries an app
prompt also reaches a bridge that reports `app-prompts`.

A rule that Loupe ships can send a prompt with its request. Set
`appPrompts: true` at the top of `rules.yaml` to run that prompt for a kind that
`work:` does not map. The prompt runs as a worker in the `default` pool, with
the `defaults` of the file. A model or an effort in the request replaces the
default model and sets the effort. An entry under `work:` always wins, unless
it names another subject type than the request. A bridge without
the key skips such a request, and the request waits until a bridge that maps the kind takes it.

The bridge finds the project of a request in `projects` through the project
id. A project rename marks the work of that project dead until you fix the file
and run `loupe bridge reload`.

The bridge claims a request when the run gets its worker slot, just before the
`before` command. When another bridge won the claim, the bridge runs nothing
and reports no run. Each heartbeat renews the lease of each claim the bridge
holds. The bridge stops the run, and posts no result, when the server says the
claim is lost, or when the request is cancelled or expires. Otherwise the run
posts `done` when it finishes, and `refused` with a reason when it does not. A
work run resumes only when the workflow retries it with a session to resume. Its
log lines name the rule `work:<kind>`.

[The work map](../../cli/README.md#the-work-map) in `cli/README.md` gives every
field, the placeholders and the result of each outcome.
[Work requests](../reference/bridge-heartbeat.md#work-requests) gives the
protocol.

## Hooks

A hook package runs a local program when the bridge starts, stops, gets busy or
goes idle. The `hooks:` list of `rules.yaml` names each package and the commit
it runs. [Bridge hooks](bridge-hooks.md) covers the events, the manifest, the
trust model and the Amphetamine package. These commands manage the list:

| Command | What it does |
|---|---|
| `loupe bridge hooks install <owner>/<repo>[/<path>]@<ref>` | Installs or updates a package from GitHub at one commit |
| `loupe bridge hooks list` | Shows the installed packages and their settings |
| `loupe bridge hooks remove <owner>/<repo>[/<path>]` | Removes a package from the rule file |
| `loupe bridge hooks set <owner>/<repo>[/<path>] <name>=<value>` | Sets one setting of a package |
| `loupe bridge hooks run <owner>/<repo>[/<path>] <event>` | Runs one hook now, from your terminal |

Run `loupe bridge reload` after `install`, `remove` or `set`.

## Events endpoint

`GET /api/v1/bridge/events` returns what a client needs to follow the events of every
project the token's user owns:

```json
{
  "hubUrl": "https://mercure.example.com/.well-known/mercure",
  "jwt": "<subscriber JWT>",
  "topic": "https://loupe.example.com/users/0192f3a1-0000-7d3e-8f10-a2b3c4d5e6f7/events",
  "projects": [
    {"id": "0192f3a1-4b2c-7d3e-8f10-a2b3c4d5e6f7", "slug": "my-app", "name": "My App"}
  ],
  "flags": {
    "inbox.enabled": false,
    "bridge.heartbeat_interval_seconds": 60,
    "bridge.stop_sigterm_after_ms": 7500,
    "bridge.stop_sigkill_after_ms": 2500,
    "bridge.host_sampling_enabled": false,
    "bridge.host_sample_interval_seconds": 60
  },
  "cliRange": "^2.0",
  "head": 4812
}
```

The request names the bridge in an `X-Loupe-Bridge` header. The server answers
`426` with Problem JSON. The `code` is `no_bridge_id` when the header is missing
or is not a UUID, `unknown_bridge` when the user has no bridge with that id, and
`no_work_requests` when the last heartbeat of the bridge does not list the
`work-requests` capability. The `detail` holds the message. The bridge sends a heartbeat
before its first call, and it stops on a `426`. The replay route below applies
the same check. Only the types `bridge.work_request`, `bridge.command`,
`board.card_held`, `board.card_released` and `project.renamed` reach the hub
and the replay. Every other event stays in the activity feed alone.

`head` is the highest outbox sequence of the projects that the user owns, as a
JSON integer. It is `0` when those projects hold no event. A bridge with no
saved cursor can start from it, and replay nothing older.

`cliRange` is the range of CLI versions that the server supports. `loupe update`
reads it when no bridge runs. A running bridge reads the same range from the
heartbeat reply.

`revokedReleaseKeys` lists the fingerprints of release keys that the bridge must
not trust, in the form `ssh-keygen -l` prints, such as `SHA256:...`. The list is
empty unless the operator revoked a key. See
[Release signatures](#release-signatures).

`flags` holds the feature flags a bridge reads. The server lists a flag here
only when its code names the flag, so no other flag reaches a token holder. A
value is a boolean or an integer, as the flag's type says. Today the map holds
six flags:

| Flag | Type | Value |
|---|---|---|
| `inbox.enabled` | boolean | `false` on an instance that holds no row for it |
| `bridge.heartbeat_interval_seconds` | integer | the seconds between two heartbeats, 60 on an instance that holds no row for it. A stored value below 10 reads as 60 |
| `bridge.stop_sigterm_after_ms` | integer | the milliseconds from SIGINT to SIGTERM when the bridge stops a run, 7500 on an instance that holds no row for it. A stored value below 100 reads as 7500 |
| `bridge.stop_sigkill_after_ms` | integer | the milliseconds from SIGTERM to SIGKILL when the bridge stops a run, 2500 on an instance that holds no row for it. A stored value below 100 reads as 2500 |
| `bridge.host_sampling_enabled` | boolean | whether the bridge takes [host samples](#host-samples), `false` on an instance that holds no row for it |
| `bridge.host_sample_interval_seconds` | integer | the seconds between two host samples, 60 on an instance that holds no row for it. A stored value below 5 reads as 60 |

The bridge reads the map at start, at each reconnect and at each
`loupe bridge reload`. A flag change therefore reaches a running bridge at its
next reconnect or reload.

`topic` is the user's own topic. The server publishes each event of a project on
the project's topic and on its owner's topic. The JWT expires after an hour, and
its `subscribe` claim lists the user's topic alone. A user with no project gets
an empty list and the same topic. The endpoint answers `404` when push is
switched off on the instance.

The hub URL and the JWT have the same size however many projects a user owns.
`projects` lists the projects at the moment of the call. A project created later
publishes on the same topic, so a subscriber receives its events with no new
call. Each event names its project in `projectId`.

Events reach the project owner's topic only. A person who is not the owner
receives no event there.

This endpoint replaced `GET /api/projects/{handle}/stream`. A CLI binary built
before the change calls the old route, gets `404`, and must be rebuilt.

### Replay

`GET /api/v1/bridge/events/replay?after=<sequence>` returns the events that a client
missed while it was stopped or reconnecting. It reads the outbox, which holds
every event, so it does not depend on the history of the hub.

```json
{
  "events": [
    {"id": "4811", "type": "bridge.work_request", "data": "{\"projectId\":\"0192f3a1-...\"}"},
    {"id": "4812", "type": "bridge.command", "data": "{\"projectId\":\"0192f3a1-...\"}"}
  ],
  "hasMore": false
}
```

1. `after` is a required integer, `0` or higher. A missing, non-integer or negative value answers `400` with the code `invalid_query`.
2. `id` is a string, the same text that the hub sends as the SSE id. It holds the outbox sequence, so parse it as a 64-bit integer.
3. `data` is the stored payload string, byte for byte what the hub sends.
4. The list holds the events of the projects that the user owns, in sequence order.
5. The route also returns events that the hub has not published yet.

A page holds at most 200 events with a sequence above `after`. `hasMore` is
`true` when more such events exist. Read the next page with the highest `id` of
the page as `after`.

The server takes a sequence at insert, and the row becomes visible at commit.
So a row can become visible after a higher row was already delivered. To cover
it, each page also repeats some events at or below `after`. The anchor is the
event with the highest sequence at or below `after`, in any project. The page
repeats the user's events at or below `after` that were created at most two
minutes before the anchor, at most 200 of them. When no anchor exists, the page
repeats nothing. A client must therefore drop an event whose `id` it already
handled.

The route needs an agent-scoped token, and answers `404` when push is switched
off. It allows 60 calls per minute per token.

#### How the bridge uses it

The bridge keeps a cursor in `cursor-<hash>.json` in its config directory,
beside the handover file. The file holds the highest sequence the bridge
handled, the floor, and the ids of the last events it handled. The bridge
writes it after each event it handles.

On every connect, the bridge reads the pages after its cursor before it reads
the stream. It drops an event whose `id` it handled already, and routes the
others as the hub sends them. The hub can send the events of a catch-up again
after it, so the bridge remembers the ids of the last 20000 events that
catch-ups read, and none of them runs twice. The server can repeat an event at
or below `after`, so the bridge never drops an event only because its `id` is
below the cursor. When a page fails, for example with `429`, the bridge logs
`catch_up_failed` and reads the stream live. The saved cursor then stays at the
page that failed, also across a restart, while live events run. The next
connect reads again from there, and a catch-up that reads to the last page
moves the cursor to the highest id it read. While the gap is open, the file
keeps the id of every event the bridge handled, so none of them runs twice.

A bridge with no cursor file starts from `head`, which also becomes its floor.
The bridge never runs a replayed event at or below the floor, so a first start
does not run the events that happened before it. A server that sends no `head`
gives the bridge no cursor, and the bridge then catches up nothing.

A replayed work request can be old. The bridge claims it before it runs, and the
server refuses the claim of a request that ended, so a stale request runs
nothing.

### Held cards

A person or an agent makes a card unmanaged, and Loupe then holds the card. A
stop of a run holds nothing. Loupe writes a `board.card_held` event when a
person selects **Make unmanaged**, an agent calls `card_hold`, or a client calls
`PUT /api/v1/projects/{project}/cards/{number}/hold`. It writes a
`board.card_released` event when a person selects **Manage again**, an agent
calls `card_release`, or a client calls `DELETE` on that path. The two events
have the same payload.

```json
{
  "type": "board.card_held",
  "subject": { "type": "card", "id": "01a0a1b2-0000-7c3d-8e4f-5a6b7c8d9e0f" },
  "projectId": "0192f3a1-4b2c-7d3e-8f10-a2b3c4d5e6f7",
  "actor": "human"
}
```

| Field | Meaning |
|---|---|
| `type` | `board.card_held` or `board.card_released` |
| `subject.type` | always `card` |
| `subject.id` | the card whose agents the person or the agent paused or let run |
| `projectId` | the project of the card |
| `actor` | `human` for a person on the card page, `agent` for an MCP call or a CLI sign-in on the public API, `api-key` for an API key on the public API |
| `apiKey` | only with the actor `api-key`: the `id` and the `name` of the key |

The bridge keeps the hold, starts no worker on a held card, and starts the
queued runs of the card on the release. A worker that runs when the hold starts
goes on, and so does the request it runs for. Loupe cancels each open work
request of the card when the hold starts. It offers no request of a held card
to a bridge, and it refuses a claim of one with `card_held`. It does not
reopen a lapsed claim of a held card until the hold ends.

`GET /api/v1/bridge/card-holds` returns the held cards of every project that the user
owns, in the order of the holds.

```json
{
  "holds": [
    {"projectId": "0192f3a1-...", "cardId": "01a0a1b2-..."}
  ]
}
```

The list is empty when no card is held. The route needs an agent-scoped token,
and allows 60 calls per minute per token. An older server answers `404`.

## Interactive action

An entry with `action: interactive` opens an interactive Claude Code or Codex
session in a terminal window, on the bridge's machine, as its account says. It is for Product design and for Tech design, so the
owner does not type `/loupe-lifecycle:product-design` or `/loupe-lifecycle:tech-design` by hand.
An entry without `action` is a worker entry.

```yaml
launch:
  command: ["open", "-a", "Terminal", "{script}"]

work:
  product-design:
    action: interactive
    prompt: /loupe-lifecycle:product-design {cardNumber}
  tech-design-session:
    action: interactive
    prompt: /loupe-lifecycle:tech-design {cardNumber}
```

The kind `tech-design-session` is asked for when the card has its "Interactive
session" switch on under Tech design. A request with the capability
`interactive` never runs as a headless worker. When the file has no
interactive entry for the kind, the bridge skips the request, even with
`appPrompts: true`. The request waits, and the card shows that no bridge can
run it. Run `loupe update` to get this
behaviour, and add the entry by hand when your file is older than this entry.

An interactive entry takes `prompt`, `account`, `model` and `permissions`. The check
refuses `before` and `workerPool` on it. It also refuses the action
on Windows, because the launch script is a POSIX shell script. The action works
on macOS and Linux.

The session gets `--permission-mode` only when the entry sets `permissions`.
The account's `permissionMode`, `defaults.permissions` and the bridge flag do
not fill it. So a worker default such as the `full` level never reaches a
session that a person drives. The model follows the order of
[Model and permissions](#model-and-permissions). The session gets the rendered
prompt only, with no result footer and no inbox line.

On a `codex` account the script runs `codex` with the profile, the model and
the sandbox flags of the entry's `permissions` level, and the prompt. It sets
`LOUPE_SESSION_ID` to the session id of the run, so the session can open its
run on the card. Codex picks its own thread id. The bridge keeps the folder and
the time of the launch, and later finds the Codex session file that started in
that folder after the launch. It needs that file to collect the usage of the
session. A session that has not started a thread yet has no usage to collect.
Two launches in one folder match their sessions in launch order. A launch that
never starts Codex can shift the match of a later launch in that folder for up
to a day, so the later run can report the usage of the wrong session.

The top-level `launch` block of `rules.yaml` names the command that opens the
terminal. It lives in `rules.yaml` because that file belongs to one machine, so
each machine sets its own launcher. A file with an interactive entry and no
`launch.command` fails to load. The bridge then refuses to start, and
`loupe bridge reload` keeps the old file.

| Field | Required | Purpose |
|---|---|---|
| `command` | with an interactive entry | The argv list of the launcher. No shell reads it. One element must hold `{script}` |
| `timeout` | no | How long the bridge waits for the launcher, such as `10s`. Defaults to 10 seconds |

`command` takes the placeholders `{script}`, `{dir}`, `{sessionId}`,
`{cardNumber}` and `{project}`.

For each launch, the bridge writes a script to
`<temp dir>/loupe-sessions/<sessionId>.sh`, with mode `0700`. The script deletes
itself, changes to the project's `dir`, and runs the harness. On a
`claude-code` account it runs `claude --session-id <sessionId> -- '<prompt>'`.
A terminal app can start with a short `PATH`. So the bridge finds the program at
the launch, on the `PATH` of the account, and writes the absolute path into the
script. The launch fails when the program is missing. An env file can put
`claude` on that `PATH`, so `claude` need not be on the `PATH` of the bridge.
A `claude-code` account without `claude` on its `PATH` is turned off by its
account check, and the other accounts run. The bridge never needs `claude` on
its own `PATH`. At start, it also deletes scripts older than one day.

The bridge runs the launcher with no shell, and never kills it. An exit with
code 0 within the timeout is a launch. A launcher that still runs at the timeout
is a launch too, and the bridge leaves it running, because some Linux terminals
wait until the window closes. A non-zero exit or an exec error is a failed
launch.

A launch uses no worker slot, and does not wait for a worker on the same card.
A paused bridge leaves an interactive request to another bridge.

The bridge reports each launch to
`PUT /api/v1/bridge/projects/{handle}/interactive-runs/{sessionId}`. The report names the
card as the subject, with `subjectType` `card`, `subjectId` and `cardNumber`. An
interactive run is about a card, so the server answers 422 to any other subject
type. A good launch opens an interactive run in the state `running`, with the
work kind and the bridge id. The report can also carry `harness`, `account`,
`model` and `harnessSessionId`, with the rules of the
[run state report](../reference/worker-runs.md#reporting-a-run-state). A retry
of the launch report fills these fields on the run it finds. The server answers 422 with
`subject_not_found` when the project in the path holds no such card, and 422 with
`work_request_not_found` when `workRequestId` names no work request of that card in the project.
The session's `/loupe-lifecycle:product-design` skill calls `card_run_open` with the same
session id, and takes over that run. So the
[Runs tab](../using/worker-runs.md#interactive-sessions) of the Activity page
shows one row. The run ends as `closed` when the skill calls `card_run_close`,
when the card moves, or when a person closes it on that page. A failed launch
records a `not-started` run, with the exit code and the launcher output as its
reason.

The prompt must close its own run, and the product design skill does. A prompt
that calls neither `card_run_open` nor `card_run_close` leaves the run open,
until the card moves or a person closes it.

An interactive run has no worker process, so the bridge sees none of its usage
as it runs. When the server asks, the bridge reads the usage of the run's
window from the local transcript and sends it as an estimate. See
[Pause, stop and resume](#pause-stop-and-resume).

### Session liveness

A bridge checks each interactive session that it launched, once a minute, and sends
the result in its heartbeat. The reply of each heartbeat names the sessions to
watch. For each one the bridge lists the processes of its own user with
`ps -axo pid=,args=` and looks for `--session-id <id>` in a command line, which
every Claude launch carries. It also reads when the transcript of the session
last changed. A machine where `ps` fails reports no answer for `alive`, and the
server then relies on the transcript time and the stale check. A Codex launch
carries no session id in its command line, so the bridge reports no answer for
`alive`. It reads when the Codex session file of the run last changed, in the
default Codex home and in the `codexHome` of each `codex` account. The field names are in the
[heartbeat reference](../reference/bridge-heartbeat.md#interactive-sessions). A
run whose process is gone closes at once, as
[stale sessions](../using/worker-runs.md#stale-sessions) says.

### Session entry

The action **Start an interactive session** on an inbox item opens a work
request of the kind `session`. When the item has exactly one card, the request
is about that card. [An item with no single card](#an-item-with-no-single-card)
is covered below. A `session` entry in `work:` tells the bridge what to open.

```yaml
launch:
  command: ["open", "-a", "Terminal", "{script}"]

work:
  session:
    action: interactive
    prompt: Work with the owner on card {cardNumber} in project {project}.
```

The entry must use `action: interactive`, and the file needs the `launch`
block. The bridge reports the capability `session` when the map has the entry.
The request needs that capability, and it names no bridge. The first bridge
that claims the request opens the terminal. So put the `session` entry on the
one machine where you want the terminal, as for
[Product design](#interactive-action).

The session always starts new. It never resumes the session of an earlier run
of the card. The prompt of the session names the inbox item by its number and
its id. It tells the agent to read your note with the `inbox_get` tool, and the
earlier report of the run with `worker_run_get`. The request holds no note text.

When the owner started the session from a suggestion with a prompt, the bridge
appends that text as the last part of the first message. It comes after the
prompt of the `session` entry and the inbox line. The text is what the owner
left in the field. An older bridge ignores it. The agent can still read the
suggestion with `inbox_get`.

A `session` request that no bridge claims expires after 2 minutes, and the
card does not pause. Loupe disables the action while no online bridge of the
project owner reports `session`.

#### An item with no single card

An inbox item can hold no card, or several. The session is then about the item,
and the request has the subject type `inbox-item` and no card number. The same
`session` entry opens it. No other entry takes an item subject. The prompt
placeholders `{cardId}` and `{cardNumber}` fill empty for such a session, so
word the prompt so that it reads well when it names no card.

The bridge opens that session in a new git worktree that it makes itself, in
every project. The bridge runs no project script. The worktree has no app, no
database and no containers of its own. The folder is
`worktrees/<project>/item-<n>` in the setup folder, where `<n>` is the number
of the inbox item. The branch is `inbox-<n>`, cut from the default branch of
`origin`. The bridge fetches that branch first when it can. The launch
command gets this folder as `{dir}`, and `{cardNumber}` is empty.

The bridge refuses the launch with a reason in these cases:

- The session of an earlier launch for the same item still runs, or the
  bridge cannot tell whether it runs, or it started less than 10 minutes ago.
- One check found the earlier session gone, and no second check confirms it
  yet. A launch counts as a check, so a second launch a moment later
  replaces the worktree.
- A branch `inbox-<n>` exists in the project already. The bridge does not
  replace a branch that it did not make.
- Git fails to make the worktree. The bridge leaves no folder and no branch
  behind.

The bridge removes the worktree and the branch `inbox-<n>` when the session
ends. It removes them also when the worktree holds unsaved work or commits that
are not pushed. Save the work you want to keep, with a push, before you end the
session. The bridge finds the end of a session as the heartbeat does: the
session id is no longer in the process list. It removes the worktree after two
checks in a row, 30 seconds apart, so one slow process list does not delete live work.
When `ps` fails, it removes nothing. A bridge that restarts reads a small file
next to each worktree, `item-<n>.session`, and goes on with the same checks. It
removes a folder `item-<n>` that has no such file. It never removes a
`card-<n>` worktree or the project folder.

A Codex session carries no session id in its command line, so the process
list cannot show that it ended. For a Codex session the bridge looks at the
Codex session file instead. It counts the session as ended when that file has
not changed for 24 hours. It then removes the worktree and the branch, and a
new session for the item can open.

The bridge reports the work kind `inbox-item:session` next to `session`, as
the [heartbeat reference](../reference/bridge-heartbeat.md#work-requests)
says. Loupe offers an item request only to a bridge that reports it. A bridge
from before this change never reports it, so it never gets such a request. The
bridge reports the launch of the session as an interactive run with
the subject type `inbox-item` and the id of the item, so the item shows the
session as running.

## Columns endpoint

`GET /api/v1/bridge/projects/{handle}/columns` returns the columns of one board, so
the bridge can resolve each project of its rule file at start. The handle is a
project id or a project slug. A project name does not resolve, and a handle
cannot hold a slash. The token's user must own the project.

```json
{
  "project": { "id": "01a0…", "slug": "my-app" },
  "columns": [
    { "slug": "backlog", "label": "Backlog", "terminal": false, "default": true, "backlog": true },
    { "slug": "done", "label": "Done", "terminal": true, "default": false, "backlog": false }
  ]
}
```

The columns come in board order. The board does not draw Backlog as a column,
but the list keeps it. `default` and `backlog` are
both true on that row alone. A seeded label is translated, and a label a person
typed comes back as typed. `project.slug` is the project's slug.

A refusal answers `application/problem+json`. The `code` names the cause, and the
tables of this section and of the next two list each code. A git token refusal
from GitHub adds `missing`.

```json
{
  "type": "https://loupe.ac/docs/reference/api/errors#project_not_found",
  "title": "Project not found",
  "status": 404,
  "code": "project_not_found",
  "detail": "No project answers this request."
}
```

| Status | `code` | When |
|---|---|---|
| 200 | | the user owns the project, and the body is the object above |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 429 | `rate_limited` | more than 60 reads in one minute from one token |

## Card endpoint

`GET /api/v1/bridge/projects/{handle}/cards/{cardId}` returns the column a card is
in now, and whether a person paused the agents on it. The bridge calls it before
a person's resume, and it refuses the resume when the read fails. The handle follows the same rules as the
columns endpoint, and `cardId` is the card's uuid.

```json
{ "cardId": "01a0a1b2-0000-7c3d-8e4f-5a6b7c8d9e0f", "number": 42, "column": "implementation", "held": false }
```

| Field | Meaning |
|---|---|
| `cardId` | the card the path names |
| `number` | the short number the card shows |
| `column` | the slug of the card's column |
| `held` | `true` when a person paused the agents on the card. A move of the card to another column by a person releases the hold. An older bridge ignores the key |

| Status | `code` | When |
|---|---|---|
| 200 | | the user owns the project and the project holds the card, and the body is the object above |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 404 | `card_not_found` | the project holds no card with that id, or `cardId` is not a uuid. A card of another project counts as none |
| 429 | `rate_limited` | more than 60 reads in one minute from one token, counted together with the columns endpoint |

## Git token endpoint

`POST /api/v1/bridge/projects/{handle}/git-token` returns a GitHub App token for one
repository of one project. The token opens that repository and no other, with
Contents and Pull requests write access, and Workflows write access when the
installation grants it. GitHub ends it after one hour. The handle follows the
same rules as the columns endpoint.

The JSON body names the repository as `owner/name`, as the git remote of the
worker names it. Loupe serves it only when a live installation of the GitHub App
delivers that repository to the project. The match ignores case. A project can
link several repositories, so each worker asks for the one it pushes to.

```json
{ "repository": "acme/site" }
```

```json
{ "token": "ghs_example", "expiresAt": "2026-10-18T14:00:00+00:00" }
```

A project holds the setting "Loupe manages the git identity of agents". It is on
for every project. With the setting off, the endpoint hands out no token.

| Status | `code` | When |
|---|---|---|
| 201 | | the user owns the project, the setting is on, and the installation grants the access, and the body is the object above |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 403 | `git_identity_not_managed` | the setting is off for the project |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 409 | `no_installation`, with `missing` empty | no live installation of the GitHub App delivers a repository to the project. `installation_suspended` names a suspended installation |
| 409 | `no_repository`, with `missing` empty | the project has installed repositories, and the named one is not among them |
| 422 | `validation_failed` | the body names no repository, or a value that is not `owner/name` |
| 409 | `app_not_configured`, with `missing` empty | the instance has no `GITHUB_APP_ID` or `GITHUB_APP_PRIVATE_KEY`, so Loupe cannot sign as the App |
| 409 | `missing_grant`, with `missing` such as `["contents"]` | the installation lacks write access to the permissions that `missing` names |
| 409 | `no_push_access`, with `missing` empty | GitHub says that the person who added the repository to the project has no write access to it now. Loupe asks before it mints a new token, and not while it serves a kept token |
| 429 | `rate_limited` | more than 60 requests in one minute from one token |
| 502 | `github_unavailable`, with `missing` empty | GitHub did not answer |

The Connect page of the project shows the same cause under "Agents of this
project cannot push", so the owner can install the App, grant the permission, or
turn the setting off.

The Connect page does not show `no_push_access`, because the page does not ask
GitHub about that person. To fix it, get write access on GitHub, or add the
repository again in the picker as a GitHub user who has write access.
