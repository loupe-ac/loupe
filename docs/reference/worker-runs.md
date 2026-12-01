---
title: "Worker run API"
description: "The endpoints a command-line bridge reports its worker runs to, how the server infers a run it no longer hears about, and how long the server keeps the record."
---

A [command-line bridge](../extending/cli-bridge.md) runs a Claude Code worker
for each board event one of its rules matches. A worker that finishes reports
itself through a tool call, so the board shows what it did. A worker that
crashes, that is killed, or that never starts writes nothing.

These endpoints are where the bridge reports the run itself. The bridge reports
each state of a run as it happens, from the moment it accepts the event to the
moment the worker ends. The server keeps one row per run and a history of the
states the run reached. A bridge built before run states reports each run once,
when it ends. The project's [Worker runs page](../using/worker-runs.md) shows
what the server holds.

Every endpoint on this page authenticates with an OAuth token that carries the
agent scope. `loupe login` gets one. The firewall refuses a token that carries
the `site-review` or the `mcp` scope.

A route under `/api/v1` refuses with Problem JSON, as the
[API reference](api/index.md#errors) says. The status tables name the `code` of
each refusal.

## The states of a run

| State | Who sets it | Meaning |
|---|---|---|
| `queued` | the bridge | the bridge claimed the work request, and the run waits for a worker slot or for its card. A command run waits for its card only |
| `replaced` | the bridge | a newer event for the same card and rule took the place of this run in the queue |
| `resumed` | the bridge | the ask the session waited on closed, and the bridge resumes the session |
| `skipped` | the bridge | the session already read every answer of its ask, so the bridge does not resume it |
| `preparing` | the bridge | the bridge runs the `before` command of the work entry, and the worker process has not started |
| `running` | the bridge | the worker process started, or the command of a command run started |
| `stopping` | the bridge | a person asked the bridge to stop the run, and the worker process is still ending |
| `stopped` | the bridge | a person stopped the run. The bridge never resumes it |
| `waiting-for-person` | the bridge | the rule's `maxChain` cap stopped the run. A move by a person starts a new run |
| `dropped` | the bridge | the bridge stopped, a rule died, or a reload removed the rule, while the run still waited |
| `succeeded` | the bridge | the worker exited with code 0 with a structured result. A result from a new bridge has the status `finished`. A command run succeeds on exit code 0, with no result |
| `no-result` | the bridge | the worker exited with code 0, with no structured result |
| `unfinished` | the bridge | the worker exited with code 0 and the status `unfinished`: its work still runs or remains |
| `blocked` | the bridge | the worker exited with code 0 and the status `blocked`: it cannot go on without a person |
| `waiting` | the server | the run has a wait, and it ended with the result `unfinished` or no result. The session can resume. See [Waits](#waits) |
| `gave-up` | the bridge | the run did not finish, and the bridge already ran every resume its rule allows |
| `usage-limit` | the bridge | a usage limit stopped the run, and the bridge gave its work request back. The work starts again when an account has room |
| `network` | the bridge | a network outage stopped the run, and the bridge gave its work request back. The work waits five minutes, then starts again |
| `login-expired` | the bridge | the harness login of the account expired, and the bridge gave its work request back. The work starts again when the login works |
| `failed` | the bridge | the worker exited with any other code. A command run that ran past its timeout, was killed or never started fails with the exit code -1 |
| `not-started` | the bridge | the worker process never started |
| `timed-out` | the server | the bridge stopped sending its heartbeat while the run was open |
| `lost` | the server | the bridge reconnected, and it no longer holds the run |
| `closed` | the server | an interactive run ended. See [Interactive sessions](../using/worker-runs.md#interactive-sessions) |

The bridge of this release sends none of `replaced`, `resumed`, `skipped`,
`waiting-for-person` and `gave-up`, because Loupe decides each resume and the
bridge no longer coalesces or caps runs. The server still accepts them, so a
run from before the workflow engine keeps its history.

`queued`, `resumed`, `preparing`, `running` and `stopping` are open states. Every other state
closes the run. `succeeded`, `no-result`, `unfinished`, `blocked`,
`waiting`, `gave-up`, `usage-limit`, `network`, `login-expired`, `failed` and
`not-started` are the outcomes. Only
an outcome carries an exit code, a result flag, a result status, result fields
and a failure reason.

`stopped` is not an outcome. It closes the run with no exit code and no result,
and the bridge does not resume it. It can carry an output and a usage. A queued
run can go straight to `stopped`, so it has no start time.

A structured result is the JSON object that `claude` returns for the schema the
bridge passes. It holds a `status` of `finished`, `blocked`, `unfinished` or
`waiting`, a `summary`, and any optional fields the rule asks for. A worker that exits with
code 0 and gives none may have stopped before its work was done.

A bridge resumes a run that did not finish, on the same session, up to the cap
of its rule. Each resume is a new run, which names the run it continues. The
runs of one card that follow each other this way form a series.

## Reporting a run state

`PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}`

The handle is a project id or a project slug. A project name does not resolve.
`runId` is a uuid the bridge generates for each event it accepts. The server
identifies a run by its project, its `bridgeId` and its `runId`.

```json
{
  "bridgeId": "0199a0e2-9d4c-7c5e-9f2a-3b1c6d7e8f90",
  "state": "running",
  "at": "2026-09-13T10:00:00+00:00",
  "subjectType": "card",
  "subjectId": "0199a0e2-b1f3-7a44-9c11-2d3e4f506172",
  "cardNumber": 42,
  "workRequestId": "0199a0e2-c4d5-7e6f-8a9b-0c1d2e3f4a5b",
  "workKind": "implement",
  "ruleId": "implement-on-entry",
  "sessionId": "5f0c2b1e-8d4a-4c3b-9e2f-1a0b3c4d5e6f",
  "startedAt": "2026-09-13T10:00:00+00:00"
}
```

Every report carries the subject and the work request, so the first report the
server reads can create the run. The subject is what the work is about. It is
usually a card, and a module can name other subject types. The reports of one run can therefore arrive in any
order.

| Field | Rule |
|---|---|
| `bridgeId` | required. A uuid the bridge generates once and keeps. It points at no table, so any uuid is accepted |
| `state` | required. One of the seventeen states the bridge sets. The server refuses `timed-out`, `lost` and `closed` |
| `at` | required. When the run reached the state, on the bridge clock, as an RFC 3339 date |
| `subjectType` | required. What the run is about, such as `card`. It matches `^[a-z][a-z0-9-]{0,39}$`. The bridge copies it from the work request |
| `subjectId` | required. The uuid of the subject, which is the card id for a card. It is a plain value, so a deleted card leaves its run history intact |
| `cardNumber` | the short number the card shows, counting from 1 inside the project, at most 2147483647. It is a label for a person, and never identifies the card. Required for a `card` subject, and refused for any other subject. The bridge leaves it out for another subject |
| `workRequestId` | the uuid of the work request the run runs. A run of a person's resume or rerun names the request of the run it continues |
| `workKind` | the kind of the work request, such as `implement` or `fix`. It matches `^[a-z][a-z0-9-]{0,39}$` |
| `ruleId` | the id of the workflow rule that opened the work request. It matches `^[a-z0-9][a-z0-9._-]{0,99}$` |
| `kind` | `worker` or `command`. A missing or `null` value means `worker`. See [Command runs](#command-runs) |
| `sessionId` | the uuid of the session the worker runs as. Required for `running`, except on a command run. A harness that names its session with its own id sends that id in `harnessSessionId` |
| `startedAt` | when the worker started, on the bridge clock. Required for `running` |
| `endedAt` | when the worker ended, on the bridge clock. Required for an outcome. A `stopped` report may leave it out, and the server then uses `at`. The end, or `at` in its place, cannot be before the `startedAt` of the same report |
| `exitCode` | the process exit code, between -255 and 255. `succeeded`, `no-result`, `unfinished` and `blocked` need 0, `failed` needs any other code, and `not-started` needs `null` |
| `hasResult` | whether the worker gave a structured result. `no-result` needs `false`, and `succeeded`, `unfinished` and `blocked` refuse `false`. Send `null` for `not-started`, because a value is refused when `exitCode` is `null`. The server ignores it on a command run |
| `resultStatus` | the `status` of the structured result: `finished`, `blocked` or `unfinished`. It needs `hasResult: true`, so a command run cannot send it. `blocked` and `unfinished` need the state of the same name, and `succeeded` takes `finished` or `null`. A bridge from before the `waits` capability can still send `waiting`, and the server stores that run as `unfinished` |
| `resultReason` | why the run ended the way it did, such as `stacked` or `approval-stale`. It has at most 40 characters of lower-case letters, digits and hyphens, and starts with a letter. It needs `hasResult: true`, as `resultStatus` does. The server stores a code it does not know as `other` |
| `failureReason` | why the process never started, at most 1000 characters. Required for `not-started`, and refused with an exit code |
| `output` | what the worker printed, at most 4000 characters. Required for an outcome, and it may be empty. A `stopped` report may carry it, and a run keeps its output when the report has none |
| `askId` | the ask a `resumed` run continues, at most 100 characters |
| `replacedBy` | the `runId` of the run that replaced a `replaced` run, a uuid |
| `maxChain` | the cap that stopped a `waiting-for-person` run, a positive integer |
| `reason` | why a run was `dropped`: `shutdown`, `rule_dead` or `reload` |
| `resultFields` | the optional fields of the structured result, as a JSON object of at most 4000 bytes. A list is refused |
| `resumeSkipped` | why the bridge did not resume a run that did not finish, at most 50 characters. The bridge sends `card_moved`, `shutdown`, `rule_dead` or `reload` |
| `continues` | the `runId` of the run that this run resumes, a uuid |
| `usage` | the tokens the worker spent. See [Usage](#usage) |
| `wake` | on the outcome of a resumed run, why it resumed and what its first turn cost. See [Wake](#wake) |
| `workerPool` | the worker pool the bridge runs the worker in. It starts with a lower-case letter, and holds 1 to 40 lower-case letters, digits and hyphens, such as `default` |
| `experiment` | the experiment of the rule that ran the worker, such as `impl-model`. It matches `^[a-z0-9][a-z0-9_-]{0,63}$` |
| `variant` | the variant of the experiment that the card runs with, such as `sonnet`. It matches the same pattern |
| `requestedModel` | the model the variant asked for, such as `claude-sonnet-5-5`, at most 100 characters with no control characters |
| `switchedFrom` | the variant the card was pinned to before this run, when the rule no longer offers it. It matches the same pattern |
| `harness` | the harness that runs the worker, such as `claude-code` or `codex`. It starts with a lower-case letter, and holds 1 to 40 lower-case letters, digits and hyphens |
| `account` | the named harness account the worker uses. It holds 1 to 64 letters, digits, dots, underscores and hyphens, and starts with a letter or a digit. It is a short name, never a path or a key |
| `model` | the model the harness runs, at most 100 characters with no control characters |
| `harnessSessionId` | the id the harness gives the session, such as a Codex thread id. It holds 1 to 100 letters, digits, dots, colons, underscores and hyphens, and starts with a letter or a digit. Loupe keeps its own session id in `sessionId` |
| `harnessVersion` | the version of the harness binary that ran the worker, such as `2.1.301`. At most 100 characters with no control characters. Null from an older bridge |
| `cliVersion` | the version of the Loupe CLI that started the run, at most 100 characters with no control characters |
| `skillVersion` | the version of the Loupe plugin that the worker loaded, such as `5.5.0`. It holds 1 to 100 letters, digits, dots, plus signs and hyphens, and starts with a letter or a digit. The run stores it as `skill_version` |

A `gave-up` report needs the exit code, the result flag and the status of the
outcome the bridge would have resumed: `failed`, `no-result` or `unfinished`.
So the run keeps the fault it had.

A `usage-limit`, `network` or `login-expired` report needs the exit code and the
result flag of a run that ends as `failed` or `no-result`. The bridge sends
`usage-limit` when a usage limit stopped the run, `network` when a network outage
stopped it, and `login-expired` when the login of its account expired. In each
case it gives the work request back.

The server stores `continues`, `workRequestId`, `workKind` and `ruleId` from
the report that creates the run, and ignores them on a later report. A new run
of the `fix` kind queues the fix-run comment on the open pull request of its
card. It resolves
`continues` to a run of the same project and bridge, and stores no link for an
unknown `runId`. It stores `resultStatus`, `resultReason`, `resultFields` and
`resumeSkipped` from an outcome only.

The server stores `workerPool` from every report that carries it, a repeat of a
state included, so the run keeps the pool that the last report named. A report
with no `workerPool` keeps the stored pool. A bridge built before worker pools
sends none, and its runs have no pool. The bridge can move a queued run to
another pool before the run starts. Until the next report arrives, a queued run
can show the pool it had before the move.

The server stores `harness`, `account`, `model`, `harnessSessionId`, `harnessVersion`, `cliVersion` and `skillVersion` from
every report that carries them, a repeat of a state included. A report with no
value for a field keeps the stored value. So a value can arrive late: Codex
names its thread only after it starts, and the model can come with the outcome.
A blank value, or a value that breaks its rule, gets a 422. A bridge built
before harnesses sends none of the four fields. The runs from before this
release show the harness `claude-code`, because each bridge then ran Claude
Code. A command run runs no harness, so it has none of the four. The
[interactive launch report](../extending/cli-bridge.md#interactive-action)
takes the same four fields with the same rules.

The bridge sends `experiment`, `variant`, `requestedModel` and `switchedFrom`
on `running` and on the outcome, never on `queued`. A run with no experiment
sends none of them. A report that carries `experiment` must also carry
`variant`, and `requestedModel` and `switchedFrom` need `experiment`. The server
stores the four fields together from the first report that carries them, and
ignores them on a later report. A `not-started` outcome also fills them, because
the bridge resolves the [experiment pin](#resolving-an-experiment-pin) before it
starts the worker. A blank value, a value that breaks its rule, or a field
without its partner gets a 422.

The server checks the shape of `askId`, `replacedBy`, `maxChain` and `reason`,
and it does not store them.

### Command runs

A work entry with `action: command` runs a command with no agent, as
[Command action](../extending/cli-bridge.md#command-action) says. Each report
of such a run carries `"kind": "command"`. The server stores the kind from the
report that creates the run, and ignores it on a later report. A value other
than `worker` or `command` gets a 422.

A command run reports `running` with no `sessionId`. It ends as `succeeded`
with the exit code 0, or as `failed` with any other code. A command prints no
structured result, so the server ignores `hasResult` and refuses
`resultStatus`. A command run has no session and no usage. A bridge built
before command rules sends no `kind`, and its runs are worker runs.

A command that the owner starts from the inbox reports in the same way. Its
work request names the target bridge, a branch and the parameters. The run
shows in the inbox as Queued, Running, Succeeded or Failed, with the last lines
of the output. A refused request creates no run. Its reason is `entry-missing`,
`entry-changed`, `param-invalid`, `worktree-missing` or `placeholder-missing`. See
[Running an entry from the inbox](../extending/cli-bridge.md#running-an-entry-from-the-inbox).

### Usage

An outcome can carry the tokens the worker spent, per model. `claude -p
--verbose --output-format stream-json` returns them in `modelUsage`, on its
`result` line.

```json
{
  "usage": {
    "source": "reported",
    "models": {
      "claude-opus-5-5": {
        "inputTokens": 1200,
        "outputTokens": 340,
        "cacheReadTokens": 56000,
        "cacheWriteTokens": 7800,
        "costUsd": 0.4321
      }
    }
  }
}
```

| Field | Rule |
|---|---|
| `usage.source` | required. `reported` when Claude Code gave the counts, `estimated` when the bridge counted them |
| `usage.models` | required. An object keyed by model name, of at most 20 models. A name is 1 to 100 characters. An empty object means the worker spent nothing |
| `inputTokens`, `outputTokens`, `cacheReadTokens`, `cacheWriteTokens` | required. Integers of 0 or more |
| `costUsd` | the cost in US dollars, from 0 to 999999.999999. Send `null` for a model the bridge knows no price for. The server stores six decimal places |

The server checks the shape of `usage` on every state, and stores it only from
the outcome or the `stopped` report that closes the run. A repeat of that
report writes nothing. A run with no `usage` has unknown usage, which is what a
bridge built before the field leaves. A run whose `models` is empty spent nothing.

Reported counts replace estimated counts. Estimated counts never replace
reported counts, and a second report from the same source changes nothing. The
[session usage report](#reporting-the-usage-of-a-session) follows the same rule.

Send any timestamp in any offset. The server converts each one to UTC and
stores it to the second.

### Wake

An outcome or a `stopped` report of a resumed run can carry `wake`. The app
derives the gap, the cold flag and the gap bucket from these raw figures.

```json
{
  "wake": {
    "trigger": "ask-closed",
    "lastTurnAt": "2026-11-07T10:00:02Z",
    "firstTurn": {"inputTokens": 7, "cacheReadTokens": 300, "cacheWriteTokens": 900}
  }
}
```

| Field | Rule |
|---|---|
| `wake.trigger` | required. `ask-closed`, `inbox-action`, `person`, `agent`, `work-request` or `backfill` |
| `wake.lastTurnAt` | when the session last spoke before the resume. It cannot be after `startedAt` of the run. Null when the harness gives none |
| `wake.firstTurn` | the final token counts of the first turn after the resume, as integers of 0 or more. Null when the harness gives none |

A wake is cold when the cache write of the first turn is greater than its input
plus its cache read. The server stores the wake from the outcome or the
`stopped` report that closes the run, and keeps the first one it reads.

### Peak context

An outcome or a `stopped` report can carry `peakContextTokens`, an integer of 0
or more. It is the largest context of the main session during the run: the
largest `input_tokens + cache_read_input_tokens + cache_creation_input_tokens`
over the assistant lines of the stream whose `parent_tool_use_id` is null. The
lines of subagents do not count. A line counts only when it holds all three
fields, so a field that is missing reads as unknown, never as zero.

The bridge leaves the field out when no line counts, for example for a command
run. The server stores a value from the outcome or the `stopped` report, and a
report with no value keeps the stored value. A run with no value has an unknown
peak.

The `peak-context` metric reads this value. `metric_query` and the Analytics
page offer it on the run unit with the statistics `max`, `median`, `mean`, `p90`
and `count`.

### Harness events

An outcome or a `stopped` report can carry `harnessEvents`, an object that maps
a kind to a count. A kind is 1 to 64 characters of a-z, 0-9, `_`, `.` and `-`.
A count is an integer from 0 to 1,000,000,000. The object holds at most 100
kinds, and it is an object, never a list. The server refuses any other shape with
a 422. The bridge sends no event text.

The server stores the object as the report gave it. A report with no
`harnessEvents` keeps the stored object, and a report with an empty object `{}`
replaces it with an empty object. A run with no stored object has unknown
counts. A run with an object that lacks a kind has the count 0 for that kind.
[Harness events](../extending/cli-bridge.md#harness-events) says how the bridge
builds the object.

### How a report moves the run

A run moves forward only. The open states rank `queued`, then `resumed`, then
`preparing`, then `running`, then `stopping`, and every closed state ranks above them. A report
moves an open run when its state ranks higher than the state the run holds. A
late `running` therefore does not move a `stopping` run back. A report never moves
a closed run, with two exceptions:

- A report replaces `timed-out` when its state ranks at least as high as every
  state the bridge reported before. A late `queued` therefore does not reopen a
  run that already ran.
- A report replaces `lost` only when its state closes the run.

The server writes a history row for each state the run did not hold before, at
the time in `at`. It writes the row also when the state does not move the run,
so the history shows every state the bridge reported. A late `running` report
still fills a missing session and start time.

A report is safe to retry. A state the run already holds changes nothing, and
the server answers 200. A retry that reopens a `timed-out` run is the one
exception. It writes a new history row, and the server answers 201.

| Status | Body | When |
|---|---|---|
| 201 | `{"id":"<uuid>"}` | the state is new for this run, and the server wrote a history row |
| 200 | `{"id":"<uuid>"}` | the run already held this state, and the report changed nothing |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 404 | `route_not_found` or `http_404` | agent push is switched off on the instance |
| 422 | `invalid_run_id` | `runId` is not a uuid |
| 422 | `validation_failed` | the body is invalid, and each entry of the `errors` list names its field in `field` |
| 422 | `unknown_subject_type` | no module registers `subjectType` |
| 422 | `subject_not_found` | the project in the path holds no subject with that `subjectType` and `subjectId`. A subject of another project and a missing subject give the same code |
| 422 | `work_request_not_found` | the project in the path holds no work request with that `workRequestId` for this subject |
| 429 | `rate_limited` | the token went over the rate limit. See [Rate limit](#rate-limit) |

The server checks the subject and the work request only when the report creates the run. A later
report of a stored run is never refused for them, so a run keeps its history after its card is
deleted. A refused report stores nothing. The bridge logs it and does not retry it.

`id` is the server's own id for the run, which the Worker runs page shows as
the attempt ID. It is not the `runId`.

## Reporting the runs a bridge holds

`PUT /api/v1/bridge/bridges/{bridgeId}/runs`

The bridge sends this report each time it connects to the hub. It lists every
open run the bridge holds, across all its projects.

```json
{
  "runs": [
    {
      "runId": "0199a0e3-1a2b-7c3d-8e4f-5a6b7c8d9e0f",
      "projectId": "0192f3a1-4b2c-7d3e-8f10-a2b3c4d5e6f7",
      "state": "running"
    }
  ]
}
```

| Field | Rule |
|---|---|
| `runs` | required. A list of at most 1000 runs, which may be empty |
| `runs[].runId` | required. The uuid the bridge generated for the run |
| `runs[].projectId` | required. The uuid of the run's project |
| `runs[].state` | required. `queued`, `resumed`, `preparing`, `running` or `stopping` |

The server compares the list with the runs of that bridge that are open or
`timed-out`, in the projects the token's user owns:

- A run the list does not name becomes `lost`.
- A `timed-out` run the list names takes the state the list gives.
- An open run the list names does not change.
- A run the list names and the server does not hold stays unknown. Its own
  state report creates it.

Each change writes a history row, stamped with the server clock.

| Status | Body | When |
|---|---|---|
| 204 | | the report is taken |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `route_not_found` or `http_404` | `bridgeId` is not a uuid, or agent push is switched off on the instance |
| 422 | `validation_failed` | the body is invalid, and each entry of the `errors` list names its field in `field` |
| 429 | `rate_limited` | the token went over the rate limit. See [Rate limit](#rate-limit) |

## Reporting the usage of a session

`PUT /api/v1/bridge/projects/{handle}/worker-runs/sessions/{sessionId}/usage`

A session can run more than one worker process, because each resume runs a new
one. The bridge sends this report when it knows the usage of those processes
after their runs closed, such as from the session transcript.

```json
{
  "processes": [
    {"source": "estimated", "models": {"claude-opus-5-5": {"inputTokens": 1200, "outputTokens": 340, "cacheReadTokens": 56000, "cacheWriteTokens": 7800, "costUsd": 0.4321}}},
    {"source": "estimated", "models": {}}
  ]
}
```

| Field | Rule |
|---|---|
| `processes` | required. A list of 1 to 100 usage objects, one for each worker process of the session, in the order the processes started |
| `processes[]` | a usage object, with the rules of [Usage](#usage) |
| `runId` | optional. The id of one interactive run of the session. With it, `processes` holds exactly one usage object, the usage of that run |

The server finds the worker runs of that session in the project that have a
start time, and orders them by `startedAt`. An interactive run, and a run that
never started, is not a process. When the count of runs and the count of processes differ, the server
writes nothing and answers 409. A session with no runs is such a mismatch.

The server stores `startedAt` to the second. When two of those runs start in
the same second, the server cannot know which process came first. It then
writes nothing and answers 409 with `ambiguous_start_order`.

Otherwise each run takes the process at the same place in the list, with the
rule of [Usage](#usage). The report fills a run with unknown usage, and replaces
estimated counts with reported ones. It never replaces reported counts.

An interactive run has no worker process, so a report without `runId` never
reaches it. When such a run closes, the server sends a
`collect-session-usage` command to the bridges that can hold its transcript. See
[Pause and commands](bridge-heartbeat.md#pause-and-commands). The bridge that
holds it sends this report with the `runId` of the command and one usage object.
The server then gives that object to the interactive run of that id, in the
project and the session of the path, with the same rule. The run must have
ended. A run that still runs, a run of another session, a worker run and an
unknown id count as no run, so the server writes nothing and answers 409 with
`process_count_mismatch`. So does a list of more than one object.

| Status | Body | When |
|---|---|---|
| 200 | `{"runs":2,"updated":1}` | the counts match. `updated` counts the runs whose usage changed |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 404 | `route_not_found` or `http_404` | agent push is switched off on the instance, or the server has no such endpoint |
| 409 | `process_count_mismatch` | the session has another count of started worker runs, or `runId` names no ended interactive run of the session, and the server wrote nothing |
| 409 | `ambiguous_start_order` | two started worker runs of the session start in the same second, and the server wrote nothing |
| 422 | `invalid_session_id` | `sessionId` is not a uuid |
| 422 | `invalid_run_id` | `runId` is not a uuid |
| 422 | `validation_failed` | the body is invalid, and each entry of the `errors` list names its field in `field` |
| 429 | `rate_limited` | the token went over the rate limit. See [Rate limit](#rate-limit) |

## Reporting the wakes of a session

`PUT /api/v1/bridge/projects/{handle}/worker-runs/sessions/{sessionId}/wake`
adds wakes to runs that already ended. `loupe usage backfill-wakes` sends it
for the past transcripts of a machine.

```json
{"wakes": [null, {"trigger": "backfill", "lastTurnAt": "2026-09-20T10:00:02Z", "firstTurn": {"inputTokens": 7, "cacheReadTokens": 300, "cacheWriteTokens": 900}}]}
```

1. `wakes` has 1 to 100 entries, one for each started run of the session, in start order. A `null` entry leaves that run alone.
2. A run that already holds a wake keeps it.
3. The answer is 204, also when no run needed a wake.
4. The errors are the same as for the usage report of a session: 404 `project_not_found`, 409 `process_count_mismatch`, 409 `ambiguous_start_order` and 422 `invalid_session_id`. A `lastTurnAt` after the start of its run gives 422 `validation_failed`, and nothing is written.

## Reporting the tool calls of a run

`PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}/tool-calls`

The bridge sends this report when a worker ends, after the final state of the
run. `runId` is the uuid the bridge generated for the run. One request holds at
most 500 calls, so a long run sends more than one. The last request also
carries `timing`. [Tool calls](../extending/cli-bridge.md#tool-calls) says
what the bridge reads from the stream of the worker.

```json
{
  "calls": [
    {
      "seq": 1,
      "tool": "Bash",
      "kind": "shell",
      "startedAt": "2026-10-06T14:12:03.120Z",
      "durationMs": 840,
      "isError": false,
      "inSubagent": false,
      "backgroundId": null,
      "waitsOn": null,
      "signatures": ["git status"],
      "fullText": null
    }
  ],
  "timing": {"toolTimeMs": 412000, "idleGapMs": 0}
}
```

| Field | Rule |
|---|---|
| `calls` | required. A list of at most 500 calls, which may be empty |
| `calls[].seq` | required. The place of the call in the run, from 1 to 2147483647 |
| `calls[].tool` | required. The tool name, such as `Bash`, `Read` or `Agent`, of 1 to 64 characters |
| `calls[].kind` | `shell` for a call that runs shell commands, `subagent` for a call that starts a subagent, and `tool` for any other call. The harness adapter of the bridge sets it, so the server reads no tool name. `null` from a bridge older than call kinds |
| `calls[].startedAt` | required. When the call started, in any offset. The server stores it in UTC |
| `calls[].durationMs` | an integer of 0 or more. `null` when the stream holds no result of the call |
| `calls[].isError` | `true` when the tool answered with an error. `null` when the stream holds no result of the call |
| `calls[].inSubagent` | required. `true` when a subagent made the call |
| `calls[].backgroundId` | the id of the background task the call started, of at most 64 characters |
| `calls[].waitsOn` | the `backgroundId` of an earlier call that this call reads, of at most 64 characters |
| `calls[].signatures` | required. A list of at most 20 strings of at most 120 characters. For a call of the kind `shell`, the program and its subcommand for each command. For any other call, the tool name |
| `calls[].fullText` | the full input of the call, of at most 20000 characters. `null` unless the project collects full text |
| `timing.toolTimeMs` | an integer of 0 or more. The time the main session spent in tool calls, with overlaps counted once |
| `timing.idleGapMs` | an integer of 0 or more. The sum of each pause of more than 300 seconds between two timed lines of the stream |

The `insights.subcommand_programs` feature flag holds the programs that keep a
subcommand in a signature, as a comma list for the whole instance. You change
it at **`/admin/feature-flags`**. [Tool calls](../extending/cli-bridge.md#tool-calls)
gives its default.

`timing` is optional, and a `null` value in it is unknown. The server stores
`timing` on the run each time a request carries it.

The server finds the run by `runId` among the runs of the project, from any
bridge. It stores each call whose `seq` the run does not hold yet, and skips
the others. A retry is therefore safe, and it answers 200 with a lower
`stored`. Each request then rewrites the metrics row of the run, as
[Run metrics](#run-metrics) describes.

| Status | Body | When |
|---|---|---|
| 200 | `{"stored":12}` | the request is taken. `stored` counts the calls the server stored for the first time |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 404 | `run_not_found` | the project has no run with that `runId`, or two runs of the project share it |
| 404 | `route_not_found` or `http_404` | agent push is switched off on the instance, or the server has no such endpoint |
| 422 | `invalid_run_id` | `runId` is not a uuid |
| 422 | `validation_failed` | the body is invalid, and each entry of the `errors` list names its field in `field` |
| 429 | `rate_limited` | the token went over the rate limit. See [Rate limit](#rate-limit) |

The bridge reads a 404 with the code `route_not_found` or `http_404` as a server with no tool call
endpoint, and drops that batch with no retry. The batches of later runs still
try.

### Run metrics

The server keeps a metrics row for each run. Besides the duration, the cost and
the tokens, the row holds the timing of the run. The MCP tools
`worker_run_list` and `worker_run_get` show it in `metrics`, and
`worker_run_tool_calls` reads the calls one by one. A `null` value is unknown.

| Field | Value |
|---|---|
| `toolTimeMs` | the `timing.toolTimeMs` the bridge sent |
| `idleGapMs` | the `timing.idleGapMs` the bridge sent |
| `modelTimeMs` | the duration of the run less `toolTimeMs` and `idleGapMs`, and never below zero. `null` when one of them is unknown |
| `toolCalls` | the count of the calls of the run, the calls of subagents included |
| `failedCalls` | the count of the calls with `isError` true |
| `longestCallMs` | the longest `durationMs` of the calls |
| `subagentMs` | the sum of `durationMs` of the calls of the kind `subagent` in the main session. `null` when a call of the main session has no `kind` |
| `peakContextTokens` | the [peak context](#peak-context) the bridge sent |
| `meanCpuPct` | the mean use of all cores, in percent, over the host samples of the bridge within the run |
| `peakMemBytes` | the largest `memUsed` of those samples, in bytes |
| `peakSwapBytes` | the largest `swapUsed` of those samples, in bytes |
| `concurrentRuns` | the count of the runs of the same bridge whose time overlaps the run, the run itself included |
| `onBattery` | `true` when one of those samples has `onAc` false, and `false` when every sample with a known power source has `onAc` true |

`toolCalls`, `failedCalls`, `longestCallMs` and `subagentMs` are `null` for a
run with no stored call.

The host values read the [host samples](bridge-heartbeat.md#host-samples) of
the bridge from the start of the run to its end. The fact table stores them in
the columns `mean_cpu_pct`, `peak_mem_bytes`, `peak_swap_bytes`,
`concurrent_runs` and `on_battery`. `meanCpuPct`, `peakMemBytes` and
`peakSwapBytes` are `null` when the bridge sent no sample within the run, or
while the run has no end. A
bridge sends none while the `bridge.host_sampling_enabled` flag is off, or when
its `rules.yaml` sets `collect: false`. A run shorter than the sample interval
can also hold none. `onBattery` is also `null` when no sample knew the power
source. A sample that arrives after the run ended updates these values.

`concurrentRuns` needs no sample. It is `null` for a run with no bridge, no
start or no end. A run with no end counts as an overlap only while it is
`preparing`, `running` or `stopping`, so a lost run does not count forever.
Loupe takes the count when the run ends, and does not change it when another
run reports later. `bin/console app:bridge:rebuild-run-facts` counts every run
again from the stored times.

## Appending the output of a run

`PUT /api/v1/bridge/projects/{handle}/worker-runs/{runId}/output`

The bridge sends the live output of a command run in pieces. `runId` is the
uuid the bridge generated for the run, and the run must belong to the bridge
in `bridgeId`.

```json
{
  "bridgeId": "0199a0e2-b1f3-7a44-9c11-2d3e4f506180",
  "offset": 4096,
  "text": "build finished\n"
}
```

`offset` is the byte offset where `text` starts. `text` is valid UTF-8 of at
most 262144 bytes. The server stores the text only when `offset` equals the
number of bytes it holds. Any other offset stores nothing. The answer names
the bytes the server holds, so the bridge sends the missing text from there.

```json
{ "length": 4111, "capped": false }
```

The server keeps at most 1048576 bytes of output for a run. It cuts the text
that crosses the limit at a character boundary, answers `"capped": true`, and
takes no more text for the run. A 404 carries the code `project_not_found` or
`run_not_found`. A run key that is not a uuid gets `invalid_run_id` with a 422.
Each stored append tells the open run pages through Mercure with a
`worker_run.output` message. It carries the `runId` of the worker run and the new
`length`. The inbox page then reads `GET /projects/{id}/worker-runs/{runId}/output?from=N`.
The answer holds `text`, `length` and `cut`, with at most 64 KiB of text.
`GET /projects/{id}/worker-runs/{runId}/log` answers the whole log as plain text.
Both need a signed-in member of the project.

The output endpoint has its own limit, `agent_run_output`, of 240 requests in
one minute for each token. The retention sweep deletes the output of a run with
the run.

## Resolving an experiment pin

`PUT /api/v1/bridge/projects/{handle}/experiments/{experiment}/pins/{cardId}`

A rule can split its runs between the variants of an experiment. The bridge
draws a candidate variant for the card, and calls this endpoint before it starts
the worker. The server pins one variant to each card of each experiment, so the
later runs of a card keep the variant of its first run.

The handle follows the rules of the [run state report](#reporting-a-run-state).
`cardId` is the uuid of the card, and `experiment` is the experiment name.
The endpoint needs a token with the `agent` scope.

```json
{
  "candidate": "sonnet",
  "variants": ["opus", "sonnet"],
  "weights": [3, 1],
  "metrics": ["merge-rate", "cost"],
  "covers": ["fix", "implement"],
  "baseline": "opus"
}
```

| Field | Rule |
|---|---|
| `variants` | required. The variants the rule offers now, as a list of 1 to 32 unique names. Each name matches `^[a-z0-9][a-z0-9_-]{0,63}$` |
| `candidate` | required. The variant the bridge drew for the card. It must be one of `variants` |
| `weights` | optional. The weight of each variant, in the order of `variants`. Each weight is an integer from 1 to 1000000 |
| `covers` | optional. The work kinds the experiment covers, as a list of 1 to 32 unique kinds. Each kind matches `^(?:[a-z][a-z0-9-]{0,39}:)?[a-z][a-z0-9-]{0,39}$`, such as `implement` or `review:agent` |
| `baseline` | required. The variant the other variants are compared against. It must be one of `variants` |
| `metrics` | optional. The metric keys the Comparison tab of the experiment shows, in this order, as a list of 1 to 16 unique keys. Each key matches `^[a-z][a-z0-9_:-]{0,127}$`. A key such as `merge-rate` shows only when the workflow template of the project declares it |

The server keeps the latest valid `weights` of each experiment in a project. It
ignores a `weights` list that breaks its rule, and still resolves the pin. A
fault in `weights` never changes the answer, and never refuses the request.

The server stores the valid `covers` list with the weights, sorted. A request
with valid weights and no valid `covers` keeps the stored list, so a bridge that
sends none never clears it. A bridge that sends a new valid list replaces the
stored one. A fault in `covers` never refuses the request.

The server stores the `baseline` with the weights, and replaces the stored one
at each request that carries valid weights. A request with no `baseline`, or with
one that is not one of `variants`, gets a 422 and pins nothing.

The server stores the valid `metrics` with the weights, so a request with no
valid `weights` stores no metrics. A request with valid weights and no valid
`metrics` resets the list, and the Comparison tab then shows the default
metrics. The server keeps a key that it does not know, and the page shows a
note for it. A fault in `metrics` never refuses the request.

The server answers the variant the card runs with:

- A card with no pin takes the candidate, and the server stores it as the pin.
- A card whose pinned variant is still in `variants` keeps its pin, and the
  server ignores the candidate.
- A card whose pinned variant is no longer in `variants` takes the candidate.
  The answer names the old variant in `switchedFrom`.

```json
{"variant": "sonnet", "switchedFrom": "opus"}
```

`switchedFrom` is `null` when the pin did not move. Every call refreshes the
pin, so the pins of active cards outlive the [retention](#retention) window.
Two first calls for one card get the same answer, because the first pin stays.

| Status | Body | When |
|---|---|---|
| 200 | `{"variant":"sonnet","switchedFrom":null}` | the server resolved the variant of the card |
| 400 | `invalid_json` | the body is not valid JSON |
| 415 | `unsupported_media_type` | the `Content-Type` is not `application/json` |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `project_not_found` | the user has no project with that handle, another user's project counts as none, or the credential is bound to another project |
| 404 | `route_not_found` or `http_404` | agent push is switched off on the instance, or the server has no such endpoint |
| 422 | `invalid_card_id` | `cardId` is not a uuid |
| 422 | `invalid_experiment` | `experiment` breaks the name pattern |
| 422 | `invalid_variants` | the body is empty, `variants` breaks its rule, or `candidate` is not one of `variants` |
| 422 | `invalid_baseline` | `baseline` is missing, or is not one of `variants` |
| 429 | `rate_limited` | the token went over the rate limit. See [Rate limit](#rate-limit) |

The bridge reads a 404 with the code `route_not_found` or `http_404` as a server that has no pin
endpoint.

The bridge waits 10 seconds for the answer. On any failure, such as a timeout, a
network error or a status other than 200, it runs the candidate. It then logs
`experiment_pin_failed`. After a timeout, the server can still hold a pin for the
card, and the next run of the card then takes that pin.

## Timed out and lost

A run stays open until its bridge reports how it ended. A bridge that dies
cannot send that report, so the server closes the run itself.

A scheduled task runs each minute and marks each open run `timed-out` when its
bridge is quiet. A bridge is quiet when its last
[heartbeat](bridge-heartbeat.md) is older than three heartbeat intervals. The
interval is the `bridge.heartbeat_interval_seconds` flag or the default of 60
seconds, whichever is longer. A lowered flag therefore never shortens the wait. A bridge
that sent no heartbeat counts as quiet. In both cases, a run times out only when
its first report is older than that window, so a run that starts just after a
machine wakes stays open. One pass times out at most 500 runs, and the next pass takes the rest.
The task skips an interactive run, because no bridge holds it.

`timed-out` is a guess. A report from the bridge replaces it, and so does a
run inventory that names the run. `lost` is a fact: the bridge reconnected, and
it no longer holds the run. Only a report that closes the run replaces `lost`.

`app.bridge.run_timeout_schedule` in `config/services.yaml` is the cron
expression of the task. `app:time-out-worker-runs` runs the same pass by hand.
See [Console commands](commands.md).

Send `Accept: application/json` to get a 422 body as JSON, on any endpoint of
this page.

## Controls in the web UI

The project owner can stop, resume, run again and pause from the web UI. The pages and
their labels are in [Stop, resume and cancel](../using/worker-runs.md#stop-resume-and-cancel).
These routes serve them. Each route takes the session cookie and a CSRF token,
and needs the permission to manage the project. An agent token does not open
them.

| Route | What it does |
|---|---|
| `POST /projects/{id}/worker-runs/{runId}/stop` | asks the bridge to stop the run. It holds nothing |
| `POST /projects/{id}/worker-runs/{runId}/resume` | asks the bridge to resume the session of the run. Loupe refuses it while the agents on the card are paused |
| `POST /projects/{id}/worker-runs/{runId}/rerun` | asks the bridge to run the command of a failed command run again, as a new run |
| `POST /projects/{id}/worker-runs/{runId}/cancel-command` | withdraws the request that waits on the run |
| `POST /projects/{id}/worker-runs/card/{cardId}/pause` | pauses the agents on the card, and writes `board.card_held` |
| `POST /projects/{id}/worker-runs/card/{cardId}/release` | lets the agents on the card run again, and writes `board.card_released` |
| `POST /projects/{id}/agents/{bridgeId}/pause` | asks the bridge to take no new work |
| `POST /projects/{id}/agents/{bridgeId}/unpause` | ends the pause |

`{runId}` is the id the server gives the run, not the `runId` of the bridge.
Each route answers 303. A run route goes back to the list of runs, filtered to
the run, or to the runs section of the card when the request comes from that
section. A bridge route goes back to the card of the bridge on the agents page.

| Status | When |
|---|---|
| 403 | the CSRF token is missing or wrong, or the person cannot manage the project |
| 404 | the run is not in the project, or the bridge does not follow the project |

A refused request still answers 303, and the page then shows the reason as an
error:

| Reason | When |
|---|---|
| No bridge runs this session | the run names no bridge |
| The bridge of this run is no longer connected to your account | the account holds no row for the bridge. A pause gives the same refusal |
| This run already has a command that waits for its bridge | a request waits on the run |
| You cannot control an interactive session from here | the run is interactive |
| This run has no session to resume | a resume of a run with no `sessionId` |
| Only an ended run can resume | a resume of an open run, or of a run that ended as `succeeded`, `dropped`, `replaced`, `skipped`, `not-started` or `closed` |
| Only a queued or running run can stop | a stop of a run that is not `queued`, `resumed` or `running` |
| Only a command run can run again | a rerun of a run that is not a command run |
| Only a failed, timed-out or lost command run can run again | a rerun of a command run in any other state |
| Update the bridge to control its runs | the bridge does not report the `commands` capability, or a rerun when it does not report the `rerun-command` capability |
| This run has no command that waits | a cancel with no request that waits |
| Update the bridge to pause it | a pause of a bridge that does not report the `commands` capability. An unpause is always accepted |

A queued run of a bridge that reports a pause shows **Waiting: bridge paused**
in the web UI. The run keeps the state `queued`.

## Waits

A bridge worker opens a wait with the MCP tool `run_wait`.
See [Waiting for a condition](../using/mcp.md#waiting-for-a-condition).
A wait stores the card, the conditions, the time limit and the run that opened it.
A card has at most one open wait.
Loupe keeps the waits in an internal table, and no API shows them.

A chain is a run and all the runs that resume it.
The workflow template caps the number of waits in one chain.
The tool refuses a wait when the chain reached that cap.

Only the server sets the state `waiting`, and a bridge never reports it.
It applies when a run has a wait and the bridge reports `unfinished` or `no-result`.
The wait must be open.
It also applies when the wait ended in a way that resumes the session and no run resumed it yet.
The run keeps the exit code, the output and the result fields that the bridge reported.
A retried report of the same end changes nothing and writes no second state change.

A run that ends `finished` (`succeeded`) or `blocked` closes its open wait with the reason `run-finished`.
A wait that ended before the run keeps its own reason.
Any other end keeps its own state, such as `stopped`, `failed`, `usage-limit`, `network` or `login-expired`.
That end leaves an open wait as it is.

The state `waiting` can resume, as `unfinished` can.
It is no failure, no stop and no warning on the card.

### The owner controls of a wait

The status box of a card with an open wait offers three controls to a person who may manage the project.
Each control posts with a CSRF token.
A control on a card with no open wait changes nothing and shows an error.
See [A worker that waits](../using/board.md#a-worker-that-waits).

| Control | Route | End reason | Effect on the run |
|---|---|---|---|
| Resume now | `POST /projects/{id}/cards/{cardId}/wait/resume` | `resumed-by-person` | Loupe resumes the session. A run that still ends its turn resumes when it ends |
| Change the time limit | `POST /projects/{id}/cards/{cardId}/wait/limit` | none, the wait stays open | None. The new limit counts from the start of the wait, and the template maximum bounds it |
| Cancel the wait | `POST /projects/{id}/cards/{cardId}/wait/cancel` | `cancelled-by-person` | A parked run becomes `stopped` and nothing resumes it |

A move of the card to another column ends an open wait with `card-moved`.
A move into a terminal column ends it with `card-finished`.
A hold of the card ends it with `card-held`.
Each of these three ends stops a parked run, as a cancel does, and asks for no confirmation.
Any later closing report of that run, a failure or an interruption too, closes it as `stopped`.
A cancel, a move, a finish or a hold that ends a wait while its run still ends its turn forces the state `stopped` when the run closes.
The other end reasons leave the state of the run as the bridge reports it.

### A wait that ends while its bridge is offline

A wait is stranded when it ended in a way that resumes the session, its run is in the state `waiting`, and no run resumed it yet.
A run that still runs is not stranded, because its end sends the resume.
Only the bridge that holds the session can resume it.
When that bridge sends no heartbeat, the condition `card.run.wait_resume_stranded` is true.
The Lifecycle template then shows the card as **Stuck**, with the marker `wait-bridge-offline` and the label **Bridge offline**.
The remedy line says: "Start the bridge, or cancel the wait."

The wait keeps its end reason.
A task runs every minute and requests the resume again for each stranded wait whose bridge sends its heartbeat.
It skips a wait whose resume still waits for the bridge, so the bridge gets one resume at a time.
`app.bridge.stranded_wait_resume_schedule` in `config/services.yaml` is the cron expression of the task.

The status box of the stuck card offers two controls to a person who may manage the project.
**Change the time limit** does not show, because the wait has ended.
Each control posts with a CSRF token.

| Control | Route | Effect |
|---|---|---|
| Resume now | `POST /projects/{id}/cards/{cardId}/wait/resume` | Requests the `wait-ended` resume at once. The bridge runs it when it is back and the request has not expired. After that, the task requests it again |
| Cancel the wait | `POST /projects/{id}/cards/{cardId}/wait/cancel` | Stops the parked run, withdraws a resume that still waits for the bridge, and writes a `wait-ended` row with the reason `cancelled-by-person` to the card history. The run shows as `stopped`, so the wait is no longer stranded and the marker turns off |

A move, a finish or a hold of the card also stops the parked run of a stranded wait.
These changes ask for no confirmation, and each one writes a `wait-ended` history row.

### How a wait ends

Loupe tests the open wait of a card in each evaluation of the card.
The test runs when the automation of the project is on and when it is off.
A wait ends in one of these ways:

- A condition of the wait turns true. The end reason is `condition`, and Loupe keeps the conditions that were true.
- The time limit passes. The end reason is `timed-out`.
- The pull request of a condition leaves the card, or is no longer open. The end reason is `subject-gone`.

A condition about a pull request reads the pull request that the wait is bound to.
It does not read another pull request of the card.
Loupe ends the wait at once, also while the worker still finishes its turn.

When a wait ends, Loupe resumes the same session on the same bridge.
The resume has the cause `wait-ended`, and the prompt of the worker says why the wait ended.
The prompt names the conditions that were true, or says that the wait timed out, or that the pull request left the card.
When the run still runs, Loupe resumes the session as soon as the run ends.
A wait resumes once, because the run that continues the session is recorded on the wait.
A bridge that is too old to know the cause `wait-ended` refuses the resume.

While a wait is open, the card counts as having an active worker.
A run in the state `waiting` counts too, until a run resumes its ended wait.
The rules of the card that skip a card with an active worker stay quiet.

## Closing an interactive session

`POST /api/v1/bridge/interactive-sessions/{sessionId}/close` closes every open
interactive run of one session. The exit hook of the Loupe plugin calls it, through `loupe session end`.
The route names no project, because one session can work in several. It closes the runs in every project
that the token owner owns, and it leaves the runs of another account as they are.

The firewall admits agent-scoped tokens alone. The endpoint needs no feature flag, because a close needs no
push and a session that a person started needs no bridge. It shares the `agent_worker_runs` rate limit.

The answer is 200 with `{"closed": <number>}`. The number is 0 when the owner holds no open run of the session.
A session id that is not a UUID gets 422 with the code `invalid_session_id`.

The body is optional. `{"finished": true}` says the work of the session ended well. `loupe init` sends it on a
normal finish. Loupe then records the `init-finished` milestone of every project in which the session ran an init
run, whether that run is open or already closed. Without `finished`, or with `false`, the close records no milestone.
A `finished` value that is not a boolean gets 422 with the code `invalid_finished`.

## Reading the card run of a session

`GET /api/v1/bridge/interactive-sessions/{sessionId}/card-run` tells the session start hook of the Loupe plugin two
facts about one project. The first is the workflow template of the project. The second is whether the
session already holds an open interactive run on a card of that project.

The request names the project in the `X-Loupe-Project` header. The value is a project id or slug. The
endpoint does not fall back to the only project of the token owner. The firewall admits agent-scoped
tokens alone. The endpoint needs no feature flag. It shares the `agent_worker_runs` rate limit.

The answer is 200 with `{"template": "<key>", "openCardRun": <boolean>}`.

- `template` is the key of the workflow template, such as `lifecycle`. It is `null` when the project has no
  workflow template yet.
- `openCardRun` is true when the session has a running interactive run on a card of the project. It is
  false for a session with no run, for a closed run, and for a session id that belongs to another project
  or another account.

| Status | Body | When |
|---|---|---|
| 422 | `project_header_required` | the `X-Loupe-Project` header is missing or blank |
| 422 | `invalid_session_id` | the session id is not a UUID |
| 404 | `project_not_found` | the token owner has no such project. A project of another account gets the same answer as a project that does not exist |

An interactive run records why it closed, in `closeReason`:

| Reason | Meaning |
|---|---|
| `session-ended` | the session called `card_run_close`, or the exit hook closed it |
| `person` | a person closed it from the card or the Runs page |
| `card-moved` | the card moved to another column |
| `stale` | no sign of life for the time the `bridge.interactive_stale_after_seconds` flag sets, 12 hours by default; 0 switches it off |
| `session-gone` | the bridge that launched the session found its process gone |

A run that closed before the reason existed shows none.

## Feature flag and rate limit

The endpoints on this page, except the session close endpoint, need the
`agent.push.enabled` feature flag, as `GET /api/v1/bridge/events` does. A bridge reaches a worker only through the event
stream, so an instance with push off can produce no run to report, and each
of those endpoints answers 404 there.

### Rate limit

The endpoints on this page, except the output endpoint, share one limit,
`agent_worker_runs`, of 240
requests in one minute for each token. A run sends about four state reports,
and one tool call report for each 500 calls, with a minimum of one. A run in
an experiment adds one pin call. The limit lets a bridge drain a
full queue of 256 reports before its retries give up.

## What a missing record means

A missing record means "unknown", never "the worker did not run". The bridge
holds its outbound queue in memory. A bridge stopped with Ctrl-C or `SIGTERM`
gives each report it still holds one last attempt, in a short window. A bridge
that dies without warning loses what is in flight for good. Read the list of
runs as what the server was told, not as a complete history.

A run whose closing report never arrives stays open until the server closes it.
The timeout task marks it `timed-out`, or the next run inventory of its bridge
marks it `lost`.

The output is whatever the agent printed. It may carry file contents, paths or
anything else the agent chose to say, and anyone who can view the project can
read it.

## Retention

The server keeps a run record for 180 days, counted from when its first report
arrived. An hourly sweep at minute 20 deletes the rest, with their history.

The `bridge.run_retention_days` feature flag sets the window, and you change it
at **`/admin/feature-flags`**. An instance installed before the flag existed
takes the value from `app.bridge.default_run_retention_days` in
`config/services.yaml`, which is 180. A window below 1 day reads as 1 day, so a
typed zero cannot take the whole history.

`app:purge-worker-runs` runs the same sweep by hand. See
[Console commands](commands.md).

The sweep keeps the usage of a run it deletes. The usage row loses the link to
its run, and keeps its project, its card, its work kind and its source, so the spend
of a card outlives the run records. The sweep deletes the tool calls of a run
with the run. The metrics row of the run keeps their counts and their timing.

The sweep cuts on the server's arrival time rather than on the bridge clock. A
bridge with a wrong clock would otherwise stamp a run outside the window and
lose it on the next sweep.

The same sweep deletes each [experiment pin](#resolving-an-experiment-pin)
whose last resolve is older than the run retention window. The next run of that
card then picks a variant again. Every resolve refreshes a pin, so the sweep
takes only the pins of idle cards.

The same sweep also deletes each [host sample](bridge-heartbeat.md#host-samples)
whose `sampledAt` is older than the window.

The same sweep deletes each [wait](#waits) that opened before the window starts.

Deleting a project deletes its run records, its waits, its tool calls, its usage, its run facts, its experiment pins,
its experiment weights and its card holds with it. Deleting an account deletes
the same data of every project it owned, and removes the account's name from a hold it placed in
another project. The account's data export holds each run in
`worker_runs.json`, with its state, its history, its usage source, its worker pool, its `experiment`, `variant`,
`requestedModel` and `switchedFrom`, its `harness`, `account`, `model`, `harnessSessionId`, `harnessVersion`, `cliVersion` and `skillVersion`, its `workRequestId`, `workKind` and `ruleId`, and its `toolTimeMs`, `idleGapMs`, `peakContextTokens` and `harnessEvents`. It holds every usage
row in `worker_run_usage.json`. It holds every tool call in
`worker_run_tool_calls.json`, with its project, the `runKey` of its run, and the
fields of [the tool call report](#reporting-the-tool-calls-of-a-run). It holds the time of each run in each bucket in
`worker_run_bucket_times.json`, with its project, the `runKey` of its run, the `bucket` and the `ms`. It holds the fact row of each run in
`worker_run_facts.json`, with its outcome, its duration, its cost, its token sums and the
[run metrics](#run-metrics) of its timing, its peak context and its host.
A fact row stays after the retention sweep deletes its run. It holds every experiment pin in
`experiment_pins.json`, with its project, its card, its experiment, its variant,
and when the pin was created and last resolved. It holds the latest weights of
each experiment in `experiment_definitions.json`, with its project, its
experiment, its `weights` as a list of `name` and `weight` objects, its
`metrics` as a list of keys or null, and when the bridge sent them. It holds
every card hold in `bridge_card_holds.json`, with its project, its card, the run it stopped and
when it began. The run is null after the retention sweep deletes it.
