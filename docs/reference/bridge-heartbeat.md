---
title: "Bridge heartbeat API"
description: "The endpoint a command-line bridge posts to at a fixed interval, so the server knows the bridge is running."
---

A [command-line bridge](../extending/cli-bridge.md) posts a heartbeat at a fixed
interval while it runs. The server keeps one row per bridge, and each heartbeat
replaces that row. The row tells a person when the server last heard from the
bridge.

A heartbeat separates two states that otherwise look the same: no bridge runs,
and a bridge runs but no event reaches it. It does not say why no event reaches
a bridge. A drain that never ticks, for example, leaves a healthy bridge with
nothing to do.

## Posting a heartbeat

`PUT /api/v1/bridge/bridges/{bridgeId}/heartbeat`

The bridge authenticates with an OAuth token that carries the agent scope, as
it does for [worker runs](worker-runs.md). The firewall refuses a token that
carries the `site-review` or the `mcp` scope.

A route under `/api/v1` refuses with Problem JSON, as the
[API reference](api/index.md#errors) says. The status tables name the `code` of
each refusal.

`bridgeId` is the uuid the bridge generates on its first start and keeps in
`config.json`. The server takes it as a lower-case uuid of version 1 or 3 to 8.
The path holds no project, because one bridge follows several projects.

```json
{
  "projects": ["0199a0e2-9d4c-7c5e-9f2a-3b1c6d7e8f90"],
  "cliVersion": "1.0.0",
  "name": "homelab",
  "gitIdentities": [
    {"projectId": "0199a0e2-9d4c-7c5e-9f2a-3b1c6d7e8f90", "mode": "machine", "commitName": "Sam Owner", "pushLogin": "sam-owner", "githubUserId": 4821}
  ],
  "update": {"state": "rolled-back", "version": "1.1.0"},
  "workerPools": [
    {"name": "default", "size": 3, "inUse": 2, "queued": 0},
    {"name": "quick", "size": 1, "inUse": 1, "queued": 4}
  ],
  "workKinds": ["fix", "tech-design"],
  "accounts": [
    {"name": "claude", "harness": "claude-code", "state": "ready", "reason": null},
    {"name": "work", "harness": "claude-code", "state": "failing", "reason": "not logged in"}
  ],
  "hostSamples": [
    {
      "sampledAt": "2026-10-07T09:15:00Z",
      "cpuPct": [42.5, 18.0, 77.1, 9.3],
      "memUsed": 12884901888,
      "memTotal": 17179869184,
      "swapUsed": 0,
      "batteryPct": 81,
      "onAc": false
    }
  ]
}
```

| Field | Rule |
|---|---|
| `projects` | required. A list of at most 500 project ids, which may be empty. The server keeps the ids of projects the token's user owns, and drops every other id |
| `cliVersion` | required. The version of a release build, such as `1.0.0`, or the commit of a development build. 1 to 100 characters after trimming |
| `name` | optional. The name the web UI shows for the bridge. 1 to 40 characters after trimming, with no control character. A missing or `null` value keeps the name the server holds, and an empty or blank value clears it. See [The bridge name](#the-bridge-name) |
| `gitIdentities` | optional. A list of at most 500 rows, one for each followed project. A missing or `null` value keeps the rows the server holds when `capabilities` names `git-identities`, and clears them otherwise. An empty list clears them too. See [The git identity](#the-git-identity) |
| `gitIdentitiesAge` | optional. The number of seconds since the bridge read the `gitIdentities` rows, from 0 to 86400. The server dates the rows from that read, so the Connect page shows when the bridge checked the machine. A missing or `null` value is 0 |
| `pushLogin` | ignored. Older bridges send the login of their agent account. The server accepts the field and stores nothing from it |
| `update` | optional. The state of the bridge's own [update](../extending/cli-bridge.md#updates) |
| `update.state` | required in `update`. One of the states below |
| `update.version` | optional. The release the state is about, at most 100 characters |
| `update.install` | optional. How the CLI was installed. `homebrew` is the only value now. The server stores an unknown value as no value, and does not refuse the heartbeat |
| `hooks` | optional. A list of at most 100 rows, one for each event of each [hook package](../extending/bridge-hooks.md) the bridge runs. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `skills` | optional. A list of at most 20 rows, one for each skill package the bridge installed for its workers. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `workerPools` | optional. A list of at most 50 rows, one for each worker pool of the bridge. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `accounts` | optional. A list of at most 50 rows, one for each account the bridge checked. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `commandEntries` | optional. A list of at most 50 rows of the command entries in `rules.yaml` that the inbox can run, shared ones and those of a project. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `worktrees` | optional. A list of at most 200 rows, one for each worktree of each followed project folder. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `repositories` | optional. A list of at most 500 rows, one for each followed project whose folder the rule file names. A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `repositoryEntries` | optional. A list of at most 500 rows, one for each followed project, with the state of its [repository entries](#repository-entries). A missing or `null` value keeps the rows the server holds, and an empty list clears them |
| `paused` | optional. `true` when the bridge takes no new work now. A missing or `null` value keeps the state the server holds. See [Pause and commands](#pause-and-commands) |
| `capabilities` | optional. A list of at most 20 names of features the bridge supports. Each name starts with a lower-case letter, and holds 1 to 40 lower-case letters, digits and hyphens. `commands` says that the bridge takes commands. `rerun-command` says that the bridge takes a command of the kind `rerun-command`. `session-usage` says that the bridge takes a command of the kind `collect-session-usage`. `try-now` says that the bridge takes a command of the kind `try-now`. `work-requests` says that the bridge claims [work requests](#work-requests), `waits` says that it resumes a session when a wait ends, and a bridge without `waits` claims no work request, and `interactive` says that it runs an interactive session. `session` says that it opens an interactive session for a person, as the inbox action asks. `run-command` says that the bridge runs a command entry that the inbox names, and `add-entry` says that it adds a proposed command entry to `rules.yaml`. `confirm-entries` says that it confirms a waiting change of the [repository entries](#repository-entries) of a project, which needs `acceptEntries`. `git-identities` says that the bridge reports [its git identity](#the-git-identity). `app-prompts` says that the bridge runs the app prompt of a request. The server accepts it in place of a `subject-` capability when the request carries a prompt. A missing or `null` value keeps the list the server holds |
| `workKinds` | optional. A list of at most 50 kinds of work the bridge can run, such as `fix` or `tech-design`. It holds the kinds of the rule file whose agent and account are on. A kind whose subject is `card` is its bare name. A kind of another subject is `<subject>:<kind>`, such as `analysis:cost-report`. A bridge with the `session` entry also reports `inbox-item:session`. Each kind and each subject starts with a lower-case letter, and holds 1 to 40 lower-case letters, digits and hyphens. An empty list says that the bridge can run no kind. A missing or `null` value stores an empty list, so a bridge from before work kinds counts as able to run no kind until its CLI is upgraded |
| `workClaims` | optional. A list of at most 200 rows, one for each work request the bridge holds. Each row has an `id` and a `claimToken`, both uuids. The server renews the lease of each claim the bridge still holds, as [Work requests](#work-requests) says. A missing or `null` value renews nothing |
| `skipped` | optional. A list of at most 200 rows, one for each offered request that the bridge skipped since its last heartbeat, because the account it matched to the request is blocked. See [Skipped requests](#skipped-requests). A missing or `null` value changes nothing |
| `hostSamples` | optional. A list of at most 720 [host samples](#host-samples), oldest first. A missing, `null` or empty value stores nothing |

Each row of `hooks` holds these fields:

| Field | Rule |
|---|---|
| `package` | required. The package, as `owner/repo` or `owner/repo/path`, at most 300 characters after trimming |
| `ref` | required. The ref the operator installed, at most 100 characters after trimming |
| `event` | required. `start`, `stop`, `busy`, `idle` or `tick` |
| `lastRunAt` | optional. The time of the last run, as an RFC 3339 date. It is missing for a hook that has not run since the bridge started |
| `outcome` | required. `ok`, `failed`, `timeout` or `never` |
| `error` | optional. The end of the output of a failed or timed out run, or the error of a hook that could not start, at most 500 characters after trimming |

Each row of `skills` holds these fields:

| Field | Rule |
|---|---|
| `package` | required. The name of the package. It starts with a lower-case letter or a digit, then holds lower-case letters, digits, dots, underscores and hyphens, at most 100 characters |
| `version` | required. The version the bridge installed, at most 50 characters after trimming |
| `state` | required. `current` when the install worked, or `failed` when it did not |
| `reason` | optional. Why a `failed` package did not install, at most 500 characters after trimming. A blank value is stored as no reason |

Each row of `workerPools` holds these fields:

| Field | Rule |
|---|---|
| `name` | required. The pool name. It starts with a lower-case letter, and holds 1 to 40 lower-case letters, digits and hyphens. The pool that a bridge always has is `default` |
| `size` | required. The number of workers that the pool can run at the same time, an integer from 0 to 1000 |
| `inUse` | required. The number of workers that run in the pool now, an integer from 0 to 1000 |
| `queued` | required. The number of runs that wait for a worker of the pool, an integer from 0 to 1000 |

The counts cover every project that the bridge follows. The
[agents page](../using/worker-runs.md#bridge-health) shows them on the card of
the bridge, with the time of the heartbeat that carried them. The server
stamps that time from its own clock when a heartbeat carries a `workerPools`
list, an empty list included. A heartbeat with no list keeps the rows and their
time. A bridge that never sent a `workerPools` list shows no pools.

Each row of `accounts` holds these fields:

| Field | Rule |
|---|---|
| `name` | required. The account name from the `accounts` block of `rules.yaml`. It starts with a lower-case letter, and holds 1 to 40 lower-case letters, digits and hyphens |
| `harness` | required. The agent tool of the account, such as `claude-code`, with the same rule as `name` |
| `state` | required. `ready` when the last check of the account passed, and `failing` when it did not |
| `reason` | optional. Why the check failed, at most 200 characters after trimming. The server keeps it for a `failing` row only, and stores a blank value as no value |
| `cause` | optional. `login` when the account fails because its harness login expired. An empty value, `null` or a missing value means another cause. Any other value refuses the heartbeat. The server keeps it for a `failing` row only. See [Giving a request back for an expired login](#giving-a-request-back-for-an-expired-login) |
| `temporary` | optional. `true` when the check of the whole account failed only because it timed out, so a later check can pass. The CLI sends the key only when it is `true`, and never on a row with a `cause`. The server keeps it for a `failing` row only, and only when it is `true`. A missing value reads as `false`. `bridge_list` and the bridge API show it as `temporary`. The notice and the agents page do not change their text for this key. A bridge on CLI 2.10.3 or earlier does not send it |
| `loginExpiresAt` | optional. When the harness login of the account expires, as an RFC 3339 date, with or without a fraction, with `Z` or an offset. The server stores it in UTC with whole seconds. A missing, `null` or empty value stores no date. Any other value that is not such a date refuses the heartbeat. A date whose UTC year does not have four digits stores no date. A CLI newer than 2.10.3 sends it for a Claude Code account, and leaves it out when it knows no date. A Codex account has none. The [login expiry notice](../using/inbox.md#a-login-near-its-expiry) reads it. `bridge_list` and the bridge API show it as `loginExpiresAt`, and leave it out of a row with no date |
| `used` | optional. `false` when no rule uses the account, so a failing check turns off nothing. The CLI always sends it. A missing value reads as `true` |
| `kinds` | optional. The work kinds that can run on the account, with the same rule as `workKinds`, at most 50. An account with the `session` entry also lists `inbox-item:session`. The server keeps each kind once. A missing value stores no `kinds` for the row. The server counts an account that lists `session` as an account that runs `inbox-item:session`, because CLI 2.8.0 and older do not list it (CLI 2.8.1 lists it) |
| `stopAt` | optional. The percentage of use at which the account takes no new work, an integer from 1 to 100. A missing value stores no `stopAt` for the row, and the server reads 95 |
| `readings` | optional. A list of at most 8 rows, the latest reading of each usage window of the account. A missing or `null` value stores no reading |
| `failedProjects` | optional. The projects that the account failed its check for, each with a `projectId` and a `reason` of at most 200 characters. The account stays `ready` for its other projects. A kind that runs on the account then has no taker on this bridge for that project. A row can also hold `temporary`, `true` when the check of that project failed only because it timed out. The CLI sends the key only when it is `true`, and the server keeps only that value. A missing value reads as `false`. A bridge on CLI 2.10.3 or earlier does not send it. For such a row, the [notice](../using/inbox.md#notices) and the [agents page](../using/worker-runs.md#bridge-health) say that the check timed out, and they ask for no fix. `bridge_list` and the bridge API show the mark of the project as `projectFailureTemporary` |
| `appPrompts` | optional. `true` on the account that runs the app prompts of the bridge. A prompt of a kind that the rule file does not map runs on this account, so its `failedProjects` hold that work back too |

Each row of `readings` holds these fields:

| Field | Rule |
|---|---|
| `window` | required. The name of the usage window, such as `session` or `week`. It holds 1 to 16 lower-case letters and digits |
| `usedPercent` | optional. The use of the window as a percentage, from 0 to 200. A value above 100 is use past the limit. It is `null` or missing when the source gives no use |
| `resetsAt` | required. When the window resets, as an RFC 3339 date. It may be at most 31 days ahead of the server clock |
| `limited` | required. `true` when the tool says the account is at its limit |
| `source` | required. Where the bridge read the value, 1 to 40 characters after trimming |
| `readAt` | required. When the bridge read the value, as an RFC 3339 date |

The server stores a reading only when its `usedPercent`, `resetsAt` or
`limited` value differs from the latest reading it holds for the same bridge,
account and window. A reading with the same values moves the last seen time of
the stored reading forward, and the agents page counts the age of the reading
from that time. A moved last seen time reloads an open agents page. A window whose reset time has passed, with no newer
reading, counts as unknown and blocks nothing. The server deletes old
readings with the worker runs, and keeps the latest reading of each window of
each account. The account data export lists the readings in
`bridge_account_readings.json`. It lists the [Try now](#try-now) overrides in
`bridge_account_try_now.json`.

The [agents page](../using/worker-runs.md#bridge-health) shows the accounts on
the card of the bridge, with the time of the heartbeat that carried them. The
server stamps that time from its own clock when a heartbeat carries an
`accounts` list, an empty list included. A heartbeat with no list keeps the
rows and their time. A bridge that never sent an `accounts` list shows no
accounts.

Each row of `commandEntries` holds these fields:

| Field | Rule |
|---|---|
| `name` | required. The entry name, 1 to 100 characters |
| `description` | optional. What the entry does, at most 500 characters after trimming. The server stores a blank value as no value |
| `params` | required. A list of at most 20 parameters, which may be empty. Each parameter has a `name` of 1 to 100 characters, a `pattern` of 1 to 500 characters, and an optional `description` of at most 500 characters. A value must match the whole pattern |
| `run` | required. The argv of the entry with its placeholders, a list of 1 to 50 strings of at most 1000 characters each |
| `timeout` | required. The time limit of the entry, such as `10m`, at most 20 characters |
| `projectId` | optional. The project of an entry under `projects.<slug>.work`, as a uuid. A missing, `null` or empty value makes the row a shared one. The server stores the uuid in lower case |
| `exceptProjects` | optional. A list of at most 500 project uuids. These projects do not run the shared row. A missing value reads as an empty list. The server stores each uuid in lower case, once |

For a project, the server picks the row of a name in this order:

1. The row whose `projectId` is that project.
2. Otherwise the first row with no `projectId` whose `exceptProjects` does not
   hold the project.

With no such row, the project has no command of that name. When a shared row of
the name excepts the project, the inbox says that the project has its own entry
and offers no [add](../using/inbox.md#adding-a-proposed-entry). The
`bridge_list` tool and the project bridge API list the picked rows alone, one
for each name. Those rows hold `name`, `description`, `params`, `run` and
`timeout`. The account data export holds the rows as the server stores them.

The CLI sends the shared rows first, in name order. The rows of each project
follow, by project slug and name. `exceptProjects` names each project that lists
its own entry of that name, with any action. The CLI sends no row for a project
whose id it does not know. It sends the first 50 rows, so the cut drops project
rows before shared rows. It logs `command_entries_cut` with the names that it
leaves out, at start and at each reload. The server refuses a heartbeat that
holds more than 50 rows.

A CLI sends project rows only when it is released after v2.10.2. An older CLI
sends neither key, so each of its rows is shared. Update the server before the
CLI. An older server ignores both keys and matches rows by name alone.

Each row of `worktrees` holds these fields:

| Field | Rule |
|---|---|
| `projectId` | required. The project id, as a uuid. The server stores it in lower case |
| `branch` | required. The branch that the worktree has checked out, 1 to 255 characters |
| `path` | required. The folder of the worktree, 1 to 4096 characters |

Each row of `repositories` holds these fields:

| Field | Rule |
|---|---|
| `projectId` | required. The project id, as a uuid. The server stores it in lower case |
| `path` | required. The folder of the project in the rule file, with `~/` expanded, 1 to 4096 characters |
| `remoteUrl` | optional. The `origin` remote of that folder, at most 2048 characters. An empty value says the bridge could not read one |

The server stamps a report time from its own clock when a heartbeat carries a
`commandEntries`, `worktrees`, `repositories` or `gitIdentities` list, an empty list included. A
heartbeat with no list keeps the rows and their time. A heartbeat with no
`gitIdentities` list and no `git-identities` capability comes from an older
CLI, which pushes with the git setup of the machine. It clears the git identity
rows and their time. The
[`bridge_list`](../using/mcp.md) tool shows the entries to a worker.

### Repository entries

Each row of `repositoryEntries` says how `.loupe/bridge.yaml` of one project
compares with the copy that the owner of the bridge confirmed. See
[Confirm from the inbox](../extending/cli-bridge.md#confirm-from-the-inbox).

| Field | Rule |
|---|---|
| `projectId` | required. The project id, as a uuid. The server stores it in lower case |
| `state` | required. `none`, `confirmed`, `pending`, `invalid` or `unreadable` |
| `branch` | optional. The default branch of origin, at most 255 characters |
| `confirmedBlob` | optional. The blob id of the confirmed copy, at most 64 characters |
| `pendingBlob` | optional. The blob id of the change that waits, at most 64 characters. A `pending` row with an empty value says that the branch no longer holds the file |
| `diff` | optional. The change as text, at most 16384 characters. The server keeps it for a `pending` row alone |
| `diffTruncated` | optional. `true` when `diff` does not show the whole change. The server keeps it for a `pending` row alone |

A missing text reads as empty. The server replaces each NUL character with
`U+FFFD`. It drops each row whose project is not in `projects`, or whose project
the token's user does not own. It keeps the first row of each project.

The diff holds text of one repository. The `bridge_list` tool and the project
bridge API return no row of this list. The account data export holds the rows.

With the inbox on, the server keeps one open [notice](../using/inbox.md#a-change-to-the-repository-entries)
for each bridge and project with a `pending` row. It acts when a heartbeat
changes a row or the followed projects. A heartbeat with no such change does
nothing more. A sweep every five minutes does the rest, such as after the inbox
is turned on.

| Row of the project | The open notice |
|---|---|
| `pending`, the same `pendingBlob` | stays, and takes the new branch and diff |
| `pending`, another `pendingBlob` | closes, and a new notice opens |
| `confirmed`, `none` or `invalid` | closes |
| no row, in a list the bridge sent | closes |
| the bridge no longer follows the project | closes |
| `unreadable` | stays as it is |

A heartbeat with no `repositoryEntries` list keeps the stored rows, so the
notices follow those rows.

### Skipped requests

An account takes no new work at its hard limit, and also at or above its
`stopAt` value, which is 95 by default. The reply lists such an account in
`blockedAccounts`, with the time that it takes work again. The bridge matches a
request to one account first. When that account is blocked, the bridge skips the
request. It never tries another entry or another account for it.

The bridge reports each skipped request in `skipped` on its next heartbeat. Each
row holds these fields:

| Field | Rule |
|---|---|
| `workRequestId` | required. The id of the skipped request, a uuid |
| `account` | required. The account that the bridge matched to the request, with the same rule as the `name` of an account row |

Loupe keeps that match until the request is claimed or closes. The offers in
`workRequests` leave out a request whose matched account is blocked on this
bridge. The card of the request shows the same account. A heartbeat that leaves
a request out of `skipped` does not remove its match.

### Host samples

A host sample is one reading of the machine the bridge runs on. The bridge
takes samples only while the `bridge.host_sampling_enabled` flag is on, as
[Host samples](../extending/cli-bridge.md#host-samples) describes. Each row of
`hostSamples` holds these fields:

| Field | Rule |
|---|---|
| `sampledAt` | required. The time of the sample, as an RFC 3339 date. The server stores it in UTC, to the second |
| `cpuPct` | required. A list of at most 1024 numbers from 0 to 100, the use of each core in percent |
| `memUsed` | required. The memory in use, in bytes, an integer of 0 or more |
| `memTotal` | required. The total memory, in bytes, an integer of 0 or more |
| `swapUsed` | required. The swap in use, in bytes, an integer of 0 or more |
| `batteryPct` | optional. The charge of the battery, a number from 0 to 100. `null` on a machine with no battery, or when the bridge cannot read it |
| `onAc` | optional. `true` when the machine runs on mains power, and `false` when it runs on battery. `null` when the bridge cannot tell |

The bridge keeps each sample until a heartbeat that carries it is accepted. A
failed or replaced heartbeat loses no sample, because the next one carries it
again. The bridge keeps at most 720 samples, and drops the oldest past that
limit. A heartbeat carries at most 60 samples, oldest first, so a backlog
goes out over several heartbeats. A sample waits for the next heartbeat, so
the samples arrive at the heartbeat interval.

The server stores the samples only while `bridge.host_sampling_enabled` is on.
While the flag is off, it drops them and answers the heartbeat as usual. A
bridge keeps the flag value it read at its last connect, so it can still send
samples for a short time after the flag goes off. The server keeps one sample
for each account, bridge and second, and skips a sample it already holds.
It also drops a sample older than the `bridge.run_retention_days` window, or
more than five minutes ahead of the server clock.

A sample can arrive after the run it covers has ended. The server then updates
the [host metrics](worker-runs.md#run-metrics) of each ended run of that bridge
whose time holds the sample.

### The bridge name

The web UI shows the name of a bridge in place of its id. A bridge that holds
no name shows the last 12 characters of its id. The first characters of the id
are a timestamp, so two bridges that start at about the same time share them.

The bridges of one account hold different names. A bridge can ask for a name
that another bridge of the same account holds. The server then accepts the
heartbeat, stores the name it asked for, and gives it no name. The
[agents page](../using/worker-runs.md#bridge-health) shows a warning on that bridge.
The bridge gets the name at its next heartbeat after the other bridge clears or
changes it. Bridges of different accounts never clash.

### The git identity

Each row of `gitIdentities` says who a worker of one project commits and
pushes as on this machine. The bridge reads it at start and at each reload.
It reads a machine setup again every ten minutes. The token of any account
never reaches the server.

| Field | Rule |
|---|---|
| `projectId` | required. The project id, as a uuid. The server stores it in lower case |
| `mode` | required. `agent_account` when the machine has an [agent GitHub account](../getting-started/agent-github-account.md), `app_token` when Loupe manages the git identity of the project, or `machine` when the workers use the git setup of the machine |
| `commitName` | optional. The name that commits carry, at most 255 characters. For `machine`, the bridge reads `user.name` with `git config` |
| `pushLogin` | optional. The GitHub login the workers push as, 1 to 39 letters, digits and single hyphens. An empty value says the bridge could not read one |
| `githubUserId` | optional. The numeric GitHub user id of the login, or `null` when the bridge has none |

For a `machine` row, the bridge reads the push address with
`git remote get-url --push origin`. For an HTTPS address that holds a password,
such as `https://owner:<token>@github.com/acme/app.git`, it calls `GET /user`
with that password, because git pushes with it. For any other HTTPS address, it
asks `git credential fill` for a credential without a prompt, with the user
name of the address when it has one, and calls `GET /user` with it. For an SSH address, it runs `ssh -T -o BatchMode=yes`
and reads the login from the greeting "Hi <login>!". When neither probe gives a
login, `pushLogin` is empty, and the Connect page says the login is unknown.

For an `agent_account` row, the bridge asks GitHub for the login of the agent
account token at each refresh. When GitHub refuses the token or does not answer,
`pushLogin` is empty, and the Connect page says that GitHub did not confirm the
token.

The Git identity panel of the Connect page shows one line for each machine. The
Who pushes the code row of the
[readiness guide](../using/workshop.md#the-readiness-guide) is done when a
running bridge of the project reports mode `agent_account` with the login that
the owner recorded. The server compares the two logins without regard to case.

| `update.state` | Meaning |
|---|---|
| `current` | The running version is inside the range, and no newer release fits |
| `updating` | The bridge hands over to `version` now |
| `rolled-back` | The bridge went back from `version`, and skips it |
| `blocked` | The bridge cannot write the directory of its binary, so it cannot install `version` |
| `off` | `autoUpdate` is not `true`, and `version` waits |
| `dev` | A development build, which never updates |
| `draining` | The running version is outside the range, and no handover is running. The bridge starts no new work and keeps its heartbeat |

The bridge sends no `update` until its first check has a state. Each heartbeat
replaces the stored state, and a heartbeat with no `update` clears it. The
agents page shows a chip from the stored state: "Up to date", "Updating",
"Rolled back from" and the version, or "Update blocked". It shows "Needs ^2.0"
in place of all of them when `cliVersion` is outside the range, and a
development build always is. The state `draining` shows "Draining: needs ^2.0"
whatever the version. `off` with a `version` shows "Update available"
and the version, with the command that installs it: `brew upgrade loupe` when
`update.install` is `homebrew`, and
`curl -fsSL https://<your Loupe>/install.sh | sh` in all other cases. `off`
with no `version` and `dev` show no chip.

The server drops a project id it cannot match to one of the user's projects. It
does not refuse the heartbeat. A project deleted while a bridge runs stays in
that bridge's list until you remove it from the rule file and reload or restart
the bridge. A refusal would make a running bridge look silent. Another user's
project and a project that does not exist read the same.

The row keeps a deleted project's id until the next heartbeat drops it. Deleting
a project does not touch the rows of the bridges that follow it.

The server stamps `lastSeenAt` from its own clock. The bridge sends no time.

The bridge in `cli/` sends the heartbeat through its outbound queue, the same
queue that carries its worker run reports. The heartbeat has a latest-wins
policy: a newer heartbeat replaces one that has not gone out, and a failed one
is not sent again. The next interval sends a fresh one. A slow or failing
heartbeat never delays a run report.

A hook result does not send a heartbeat at once. The bridge sends the changed
hook rows and worker pool rows in a window of at most 10 seconds. After a failed
heartbeat, the bridge sends nothing else until the next interval. A reload and a
pause then reach the server up to one interval late.

| Status | Body | When |
|---|---|---|
| 200 | `{"cliRange":"^2.0","revokedReleaseKeys":[],"paused":false,"commands":[],"workRequests":[],"lostClaims":[]}` | the heartbeat is accepted |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope, such as `site-review` |
| 404 | `route_not_found` or `http_404` | `bridgeId` is not a uuid the server accepts, or agent push is switched off on the instance |
| 422 | `validation_failed` | the body is invalid, and each entry of the `errors` list names its field in `field` |
| 429 | `rate_limited` | more than 60 heartbeats in one minute from one token. The `Retry-After` header gives the seconds to wait |

The server keys a row by the account and the bridge id together. Two accounts
that share one config directory send the same bridge id, and each account keeps
a row of its own. A heartbeat never changes another account's row.

The first heartbeat of a bridge writes a `bridge.bridge_registered` record to
the audit log. A heartbeat that replaces the row writes none.

`cliRange` is the caret range of CLI versions the server supports. The bridge
installs a release inside it, as
[Updates](../extending/cli-bridge.md#updates) describes. A server built before
the range answers 204 with no body, and the bridge then checks for no update.

The limit counts per token. Several bridges can share one token, and at the
default interval each one posts once a minute.

The reply carries these fields:

| Field | Meaning |
|---|---|
| `cliRange` | the range of CLI versions the server supports |
| `revokedReleaseKeys` | the fingerprints of release keys that the bridge must not trust. It is empty unless the operator revoked a key. See [Release signatures](../extending/cli-bridge.md#release-signatures) |
| `paused` | `true` when the server asks the bridge to take no new work. See [Pause and commands](#pause-and-commands) |
| `commands` | the pending commands of the bridge, oldest first |
| `workRequests` | the open work requests the bridge can claim, oldest first. It is empty for a bridge that does not report `work-requests`. See [Work requests](#work-requests) |
| `lostClaims` | the ids from `workClaims` that the bridge no longer holds. It is empty when the body has no `workClaims` |
| `blockedAccounts` | the accounts of the bridge that take no new work now. Each row is `{"account":"claude","until":"2026-11-01T17:00:00+00:00"}`. `until` is when the account takes work again. See [Skipped requests](#skipped-requests) |

## The interval

The `bridge.heartbeat_interval_seconds` feature flag sets how often a bridge
posts, and you change it at **`/admin/feature-flags`**. The default is 60
seconds. An instance installed before the flag existed takes the value from
`app.bridge.default_heartbeat_interval_seconds` in `config/services.yaml`, which is 60.
A value below 10 reads as the default, because a shorter interval lets one
bridge spend most of its token's limit. The bridge applies the same floor to the
value it receives.

`GET /api/v1/bridge/events` shares the value with each bridge in its `flags` map. A bridge
reads the map at start, at each reconnect and at each `loupe bridge reload`, so
a change reaches a running bridge at its next reconnect or reload. A lower
interval makes the bridges of one token reach the limit sooner.

The project inbox page reads the interval too. It warns on an open ask when its
bridge sent no heartbeat in the last three intervals. See
[When a bridge goes quiet](../using/inbox.md#when-a-bridge-goes-quiet).

The [host samples](#host-samples) have a timer of their own. The
`bridge.host_sample_interval_seconds` flag sets it, and its default is 60
seconds. A value below 5 reads as the default. A shorter sample interval sends
more samples in each heartbeat, and no more heartbeats.

## Interactive sessions

A bridge that launches an interactive session reports its liveness in the heartbeat. The reply carries
`watchSessions`, the ids of the open interactive runs that this bridge launched, in any project of its owner.
The reply names a run until it closes, also when the bridge stopped following its project. For a Codex run, the
bridge reports `alive: null` and the time of the Codex session file, because a Codex process carries no session id
that the bridge can find.

The next heartbeat carries `interactiveSessions`, one reading for each watched session:

| Field | Meaning |
|---|---|
| `sessionId` | the session id |
| `alive` | `true` when the process of the session runs, `false` when it does not, and `null` when the harness cannot tell |
| `transcriptAt` | when the transcript of the session last changed, or `null` when the bridge found none |

An `alive` reading of `true` is a sign of life now. A `transcriptAt` time counts as a sign of life at that time,
and never later than now. An `alive` reading of `false` closes the run with the reason `session-gone`, when the run
started more than two minutes before. A reading for a session that this bridge did not launch changes nothing. An
`alive` reading of `false` for a Codex run closes nothing.
A bridge that predates the field sends none, and nothing changes for it.

## Open runs of a quiet bridge

A bridge that stops sending its heartbeat can no longer report how its runs
end. A task runs each minute and marks each open run of a quiet bridge
`timed-out`. A bridge is quiet when its last heartbeat is older than three
intervals, and a lowered flag never shortens that wait. A later report from the
bridge replaces the timeout.

The bridge also sends the runs it holds to `PUT /api/v1/bridge/bridges/{bridgeId}/runs`
each time it connects to the hub. The server marks `lost` each open or timed-out
run of that bridge that the list does not name. See
[Timed out and lost](worker-runs.md#timed-out-and-lost).

## Pause and commands

The server can ask a bridge to take no new work, to stop or resume one worker
run, and to run the command of a failed command run again. The project owner sends these requests from the web UI, as
[Controls in the web UI](worker-runs.md#controls-in-the-web-ui) says. The
server also asks for the usage of an interactive run when the run closes.

A pause is a state of the bridge row. `paused` in the heartbeat reply says
whether the server asks the bridge to pause. `paused` in the heartbeat body says
what the bridge does now. A pause never expires, so a bridge that was off
applies it when it comes back.

A stop, a resume, a rerun or a usage request is a command. The server stores it as pending and sends a
`bridge.command` event on the topic of the project. The heartbeat reply lists
the pending commands of the bridge again in `commands`, so a bridge that missed
the event gets it at its next heartbeat. The bridge ignores a command it already
holds, by `commandId`. Each command carries these fields:

| Field | Meaning |
|---|---|
| `type` | `bridge.command` |
| `projectId` | the project of the run |
| `subject` | `{"type":"bridge-command","id":<commandId>}` |
| `commandId` | the id of the command |
| `kind` | `stop-run`, `resume-run`, `rerun-command`, `collect-session-usage` or `try-now` |
| `bridgeId` | the bridge that must act. Another bridge drops the event |
| `runId` | the id the server gave the run, or `null` for a `try-now` command |
| `runKey`, `sessionId` | the run and its session, or `null` when the run has none |
| `subjectType`, `subjectId` | the subject of the run, such as `card` and the card id |
| `cardNumber` | the number of the card of a `card` subject, as a label for a person, or `null` for any other subject |
| `workRequestId`, `workKind`, `ruleId` | the work request of the run, or `null` for a run from before the work map. An interactive run opened with `card_run_open` carries its run name in `workKind`, such as `loupe:lifecycle-session`, up to 100 characters. A bridge takes that name in a `collect-session-usage` command from CLI 2.0.3. Any other command needs the work kind shape |
| `startedAt`, `endedAt` | the start and the end of the run, as RFC 3339 dates to the second, or `null` when the run has none |
| `expiresAt` | the time the command expires, as an RFC 3339 date |
| `cause` | `person` when a person asked, `ask-closed` when Loupe resumes a session whose ask the owner closed, `wait-ended` when Loupe resumes a session whose wait ended, `inbox-action` when the owner clicked an action on an inbox item, or `agent` when an agent asked through the `worker_run_resume` tool. The bridge words the resume prompt from it. An `inbox-action` or `agent` resume uses the prompt of a person's resume |
| `wait` | for a `wait-ended` resume, an object with `reason` (`condition`, `timed-out`, `subject-gone` or `resumed-by-person`) and `conditions`, the list of the conditions that were true, each with its `key` and its `pullRequest` token such as `pr:owner/repo#12`, or `null`. The bridge words the prompt from it. It is `null` for any other command |
| `context` | the context of the work request of the run, taken when the command was stored, with the seven keys of the [work request context](#work-requests). Each key is `null` for a run with no work request. A server from before the context sends no `context` key |
| `model`, `effort` | the [model and the effort](#work-requests) of the work request of the run, taken when the command was stored, or `null`. A resume runs with them, as the first run did. A server from before these keys sends none |
| `harness`, `account`, `runModel` | what the run started on, as its reports recorded them, or `null` when a report named none. A resume runs on that account, with that model. A server from before these keys sends none of them. A `try-now` command sets `account` to the account to try, and `harness` and `runModel` to `null` |

The `bridge.command_ttl_minutes` feature flag sets how long a command waits,
and you change it at **`/admin/feature-flags`**. The default is 15 minutes, from
`app.bridge.default_command_ttl_minutes` in `config/services.yaml`. A value
below 1 reads as the default. A task runs each minute and marks each pending
command past its time `expired`. `app.bridge.command_expiry_schedule` in the
same file sets when that task runs.

A `rerun-command` command names a command run that ended as `failed`,
`timed-out` or `lost`. The bridge runs the command of the run's rule again, as
a new run that continues that run. The server sends a rerun only to a bridge
that reports both the `commands` and the `rerun-command` capabilities. A rerun
holds no card, because the bridge starts a new run.

A `collect-session-usage` command names an interactive run that closed,
while the run has no usage. Each close asks: a `card_run_close` call, a person
on the worker run page, a card move and a card delete. The server sends it to
each bridge that reports both the `commands` and the `session-usage`
capabilities. A run that a bridge launched goes to that bridge alone. Any
other run goes to each such bridge of the owner that follows the project,
because the server does not know which machine ran the session. A command of
this kind has the cause `person`, and a person can never cancel it.

The bridge that holds the transcript of the session reads the usage of the
window from `startedAt` to `endedAt`. It sends that usage to
[the session usage endpoint](worker-runs.md#reporting-the-usage-of-a-session)
with the `runId` of the command, then answers `done`. A bridge that holds no
transcript answers `refused`. So does a bridge whose report the server refused,
such as with a 409. A `card_run_close` call on a closed run that has no usage
sends the commands again, when no such command waits.

### Try now

A person who may manage the project presses Try now on the Agents page or on
the status of a waiting card. The server then sends a command of the kind
`try-now` to the bridge that holds the account. It sends it only to a bridge
that reports both the `commands` and the `try-now` capabilities. The command
names no run, so every key of the run is `null`. `account` names the account.
This is the command as the heartbeat reply carries it in `commands`:

```json
{
  "type": "bridge.command",
  "projectId": "0198d5a5-7c45-7b0e-9c2e-3b1f6a1d0a10",
  "subject": {"type": "bridge-command", "id": "0198d5a5-9a10-7d3c-8a52-5f2d1c7e9b44"},
  "commandId": "0198d5a5-9a10-7d3c-8a52-5f2d1c7e9b44",
  "kind": "try-now",
  "bridgeId": "0198d5a4-1b2c-7e5f-b6a7-8d9c0e1f2a3b",
  "runId": null,
  "runKey": null,
  "sessionId": null,
  "subjectType": null,
  "subjectId": null,
  "cardNumber": null,
  "workRequestId": null,
  "workKind": null,
  "ruleId": null,
  "startedAt": null,
  "endedAt": null,
  "expiresAt": "2026-11-01T12:15:00+00:00",
  "cause": "person",
  "context": {"pullRequestNumber": null, "pullRequestUrl": null, "headSha": null, "reason": null, "documentId": null, "inboxActionId": null, "inboxItemNumber": null, "inboxItemId": null, "epicBranch": null},
  "model": null,
  "effort": null,
  "harness": null,
  "account": "claude",
  "runModel": null,
  "inboxActionId": null,
  "inboxItemNumber": null,
  "inboxItemId": null
}
```

The server stores an override for the account. While the override holds, the
account is not in `blockedAccounts`, and the server offers its waiting work
again, also when a reading shows a limit or a use at or above `stopAt`. The
server writes no reading for the press. The override ends at the first reading
of the account that the bridge read after the press, or 15 minutes after the
press, whichever comes first.

On the command, the bridge drops the account from its own blocked list and
claims the waiting work of the account as it would after any offer. It then
answers `done`. The server also pushes a `bridge.work_request` event for each
open request that the bridge matched to the account. A run that finds the limit
in place reads a limited reading, and the next heartbeat reports it. The server
then blocks the account again.

The bridge must report a reading with a `readAt` that is the time it read the
usage, not the time it sent it. A reading read before the press does not end
the override. A reading equal to the stored one ends it, although the server
stores no new row for it.

### Stop timings

A bridge stops a run in three steps. It sends SIGINT to the process group of
the worker. It sends SIGTERM when the worker is still alive after a delay, and
SIGKILL after a second delay. Two feature flags set the delays in milliseconds,
and you change them at **`/admin/feature-flags`**:

| Flag | Default | Meaning |
|---|---|---|
| `bridge.stop_sigterm_after_ms` | 7500 | the wait from SIGINT to SIGTERM |
| `bridge.stop_sigkill_after_ms` | 2500 | the wait from SIGTERM to SIGKILL |

The defaults come from `app.bridge.default_stop_sigterm_after_ms` and
`app.bridge.default_stop_sigkill_after_ms` in `config/services.yaml`. A value
below 100 reads as the default. `GET /api/v1/bridge/events` shares both values with each
bridge in its `flags` map. A change reaches a running bridge at its next
reconnect or `loupe bridge reload`.

### Acknowledging a command

`PUT /api/v1/bridge/bridges/{bridgeId}/commands/{commandId}`

The bridge sends its answer after it acts on a command. It uses the same token
as the heartbeat.

```json
{"state": "refused", "reason": "The session is not on this machine."}
```

| Field | Rule |
|---|---|
| `state` | required. `done`, `refused` or `open`. The state `open` gives the work back, as the next section says |
| `reason` | optional. Text of at most 1000 characters |

A pending command takes the state. A command that is already `done`, `refused`,
`expired` or `cancelled` keeps its state, so a second answer changes nothing.
An answer never changes the hold of the card.

The bridge refuses a rerun with one of these reasons:

| Reason | When |
|---|---|
| The rule of the run no longer runs a command on this bridge. | the rule is gone, or it no longer has `action: command` |
| The card has a run that is still open on this bridge. | a run of the card runs or waits in the queue, a rerun of the same run included |
| The command of the work entry needs values that the run does not hold: `{workRequestId}` | the `run` of the work entry names a placeholder that the rerun holds no value for, and the reason lists each one. A context placeholder never counts, because an empty context value is a real state |
The server writes a `bridge.command_settled` record to the audit log when an
answer settles a command.

| Status | Body | When |
|---|---|---|
| 200 | `{"commandId":"…","state":"done"}` | the answer is accepted. `state` is the stored state |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope |
| 404 | `command_not_found` | the command does not exist, or belongs to another account or another bridge |
| 404 | `route_not_found` or `http_404` | an id is not a uuid, or agent push is switched off on the instance |
| 422 | `invalid_state`, `invalid_reason` or `reason_too_long` | the body is invalid |
| 429 | `rate_limited` | the token sent too many reports. The route shares the limit of the [worker run reports](worker-runs.md) |

## Work requests

A work request is a piece of agent work on one subject that the server asks a
bridge to run. The subject is usually a card. One bridge claims it, runs it,
and sends the result. A rule of the [workflow](../using/workflows.md) opens a
request on a card when it asks for work. A module of the app can open a request
on a subject of its own type, and the server refuses a subject type that no
module handles.

A bridge that claims work requests reports the `work-requests` and `waits`
capabilities. A bridge without `waits` claims no work request, because it cannot
resume a session when a wait ends. The card then shows "A bridge is online, but
none can run this work", and `loupe update` fixes it. A request can also name a
capability that the bridge must report, such as `interactive`. A request with no
capability goes to each bridge that reports `work-requests` and `waits`.

The `loupe` CLI always reports `commands`, `rerun-command`, `session-usage` and
`waits`. It reports `work-requests` when the `work:` map of its rule file has an entry, and
`interactive` when an entry has `action: interactive`. An entry for the kind
`session` adds `session`, and the kind `inbox-item:session` in `workKinds`. That
kind says that the bridge opens the session of an inbox item that has no single
card. It reports
`app-prompts` when `appPrompts` is on. Each heartbeat sends
`workClaims`, with a row for each claim the CLI holds. A CLI that holds no
claim leaves the key out.
[The work map](../../cli/README.md#the-work-map) says how the CLI runs a
request.

The server offers a request to each bridge that follows the project of the
request and can run it. It sends a `bridge.work_request` event on the topic of
the project. The heartbeat reply lists the open requests again in
`workRequests`, so a bridge that missed the event gets the offer at its next
heartbeat. The reply leaves out the requests of a held card, and holds at most 100 requests. The server sends the event
again each time the state of a request changes, so a bridge drops an offer that
another bridge claimed. Each request carries these fields:

| Field | Meaning |
|---|---|
| `type` | `bridge.work_request` |
| `projectId` | the project of the request |
| `subject` | `{"type":"work-request","id":<workRequestId>}` |
| `workRequestId` | the id of the request |
| `kind` | the kind of work, such as `implement` |
| `capability` | the capability a bridge must report to claim the request, or `null` |
| `state` | `open`, `claimed`, `done`, `refused`, `expired` or `cancelled` |
| `subjectType`, `subjectId` | what the work is about, such as `card` and the card id. A module can name other subject types |
| `cardNumber` | the number of the card of a `card` subject, as a label for a person, or `null` for any other subject. It never identifies the card |
| `ruleId` | the id of the rule that opened the request |
| `createdAt` | the time the request opened, as an RFC 3339 date |
| `resumeSessionId` | the session of an unfinished run of the card and kind that the run resumes, or `null` for a fresh start |
| `context` | what the card held when the request opened. See the table below |
| `model` | the model the run uses over the model of the work entry, or `null`. A run with a request model joins no experiment |
| `effort` | the effort level the run passes to `claude --effort`: `low`, `medium`, `high`, `xhigh` or `max`, or `null` |
| `prompt` | the text of the app prompt that the rule names, or `null`. Only a rule that Loupe ships can name one. A bridge with `appPrompts: true` runs it for a kind that its `work:` map does not hold |
| `targetBridgeId` | the id of the one bridge that may claim the request, or `null` when any bridge that can run it may. The heartbeat reply offers the request to that bridge alone, and the claim of any other bridge answers `work_request_not_found`. A bridge ignores an event that names another bridge |
| `branch` | the git branch whose worktree a command entry runs in, or `null`. Set on a command that the owner ran from the inbox |
| `params` | an object of parameter name to value for a command entry, or `null` when the request has none. The bridge matches each value against the pattern of its parameter before it runs |
| `run` | the `run` list of the command entry, with its placeholders, as the owner confirmed it, or `null`. The bridge refuses the request as `entry-changed` when its entry holds another list |

The `context` object always holds nine keys. Each one is `null` when the card
held no such value. A server from before the context sends no `context` key.

| Key | Meaning |
|---|---|
| `pullRequestNumber` | the number of the pull request that the rule acts on |
| `pullRequestUrl` | the link to that pull request, as the card holds it. Only an `https` URL of at most 2000 characters is sent |
| `headSha` | the head commit of that pull request, as 7 to 64 lower-case hex digits. A later push leaves it behind |
| `reason` | `conflict`, `checks-failed` or `changes-requested`, from the state of that pull request. A request rule can set `agent-review` or another code with its `reason` parameter |
| `documentId` | the id of the one linked document that carries the tag of the `document` parameter of the request rule |
| `epicBranch` | the epic branch of the parent of the card, such as `epic/852`, or `null` when the card has no parent or no epic branch |
| `inboxActionId` | the id of the inbox action that asked for the request, or `null`. The agent reads the note of that action with `inbox_get`, so the note never travels in the request |
| `inboxItemNumber` | the number of the inbox item of that action, or `null` |
| `inboxItemId` | the id of that inbox item, or `null`. `inbox_get` takes this id, never the number |

The event and the reply never carry the claim token.

### Claiming a request

`POST /api/v1/bridge/bridges/{bridgeId}/work-requests/{workRequestId}/claim`

The bridge claims an open request before it starts the work. It uses the same
token as the heartbeat. The body names the account that the bridge chose for the
request: `{"account":"claude"}`. Of two bridges that claim
one request, one gets the claim and the other gets `already_claimed`.

```json
{
  "workRequestId": "0199a0e2-9d4c-7c5e-9f2a-3b1c6d7e8f90",
  "claimToken": "5b0a4c8e-2f61-4d3a-9c7e-8a1b2c3d4e5f",
  "leaseUntil": "2026-10-01T12:32:00+00:00",
  "workRequest": {"type": "bridge.work_request", "state": "claimed"}
}
```

`workRequest` holds every field of the table above. The bridge keeps
`claimToken`, and sends it back with the result and with each heartbeat. The
server writes a `bridge.work_request_claimed` record to the audit log. The
record holds no claim token.

| Status | Body | When |
|---|---|---|
| 200 | the claim | the bridge holds the claim |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope |
| 404 | `work_request_not_found` | the request does not exist, belongs to another account, or belongs to a project the bridge does not follow |
| 404 | `route_not_found` or `http_404` | an id is not a uuid, or agent push is switched off on the instance |
| 409 | `already_claimed` | the request is not open. Another bridge holds it, or its state is `done`, `refused`, `expired` or `cancelled` |
| 409 | `card_held` | a person or an agent holds the card of the request. A hold cancels the open requests of its card, so this answer covers a claim that races the hold |
| 409 | `project_held` | the project holds its new work, because a connected repository has a blocking gap in its last certain check. The reply covers every card request, and a claim that races the start of the hold. Claimed work goes on |
| 409 | `session_open` | an interactive session is open on the card of the request, and the request does not open a session. The request stays open, and the bridge claims it after the session closes |
| 409 | `waiting` | the request waits for a time that has not passed yet |
| 409 | `account_blocked` | the named account is at its hard limit, or at or above its stop value |
| 422 | `account_unknown` | the claim names no account, or an account that the last heartbeat does not list for the kind of the request |
| 422 | `unknown_bridge` | the server has no heartbeat of this bridge from this account |
| 422 | `capability_missing` | the bridge does not report `work-requests` and `waits`, or the capability the request needs |
| 429 | `rate_limited` | more than 60 claims in one minute from one token |

A request with the capability `run-command`, `add-entry` or `confirm-entries`
is the one exception to `account_unknown`. The bridge starts no agent for it, so
its claim names no account, and the server takes that claim.

A refused claim leaves the request open and spends no retry. The bridge tries
again at the next offer. A bridge from before the account field sends no
account, so each of its claims gets `account_unknown`. It claims no work until
you run `loupe update`.

### The lease

A claim holds a lease of 30 minutes. `app.bridge.work_request_lease_seconds` in
`config/services.yaml` sets it. A bridge that cannot reach Loupe for less than
that time, such as during an expired login, keeps its workers. Each heartbeat renews the leases of the claims
it names in `workClaims`. The server renews a claim only when this bridge holds
it with that token, and the project of the request belongs to the account of
the heartbeat. The reply names each other id in `lostClaims`. The bridge then
stops the worker of each lost claim, because another bridge can take the work.

A task runs each minute and opens again each claimed request whose lease ran
out. It clears the bridge and the token of the claim, and sends a
`bridge.work_request` event with the state `open`. Another bridge can then claim
the work of a bridge that stopped. `app.bridge.work_request_reopen_schedule` in
the same file sets when that task runs. `app:reopen-lapsed-work-requests` runs
the same sweep once by hand.

A second task runs each minute and expires each open request about a subject
other than a card that no bridge claimed within 2 hours. A reopen starts the
wait again. `app.bridge.subject_work_timeout_minutes` in the same file sets the
wait, and `app:expire-subject-work-requests` runs the same sweep once by hand.

A request about a subject other than a card can ask to fail when no bridge can
take it. Such a request expires at once when no online bridge follows its
project. It also expires when no online bridge can run the work. Loupe checks it
when the request opens, and when a bridge comes back, pauses, resumes or reports
other work kinds or projects. The same task checks it each minute too, because
other changes send no event. One example is a bridge that goes quiet. Before it
expires the request, Loupe reads the bridges again. A heartbeat or a claim of the
same owner cannot change that answer until the expiry ends.

This check leaves the request open while a bridge that can run the work is paused
or at a usage limit. It also leaves it open during the wait after a network
outage. After that wait, the check leaves it open while its bound bridge is
quiet, or while no bridge is online. An expired login of a bridge ends this
exception. A project that holds its new work keeps the request open. The 2 hour
limit applies to the request in all these states, except during a project hold.
No feature of Loupe asks for this yet.

An open request of a card has no time limit. It waits until a bridge claims it,
its rule cancels it, or the person who asked for it cancels the action. The one
exception is a `session` request of a person, which expires after 2 minutes,
because the person waits at the screen.

The claim stays with its holder after `leaseUntil` passes, until that task
opens the request again. Until then, the holder can still renew or settle the
claim. A bridge must therefore treat a claim as lost only when the reply names
it in `lostClaims`, or when the result answers `claim_lost`.

### Sending the result

`PUT /api/v1/bridge/bridges/{bridgeId}/work-requests/{workRequestId}/result`

The bridge sends the result after it ends the work. It uses the same token as
the heartbeat.

```json
{"claimToken": "5b0a4c8e-2f61-4d3a-9c7e-8a1b2c3d4e5f", "state": "refused", "reason": "worktree-dirty"}
```

| Field | Rule |
|---|---|
| `claimToken` | required. The token of the claim, a uuid |
| `state` | required. `done` or `refused` |
| `reason` | optional. A code, not text. It starts with a lower-case letter, and holds 1 to 64 lower-case letters, digits and hyphens. A blank value reads as no reason |

The claim token fences the claim. A bridge whose lease ran out, and whose
request another bridge then claimed, gets `claim_lost`, and the result of the
new holder stands. A second result with the same token and the same state
answers 200 and changes nothing. The first result wins, so the stored reason
stays the reason of the first result.
A result that settles the request sends a `bridge.work_request` event, and
writes a `bridge.work_request_settled` record to the audit log.

| Status | Body | When |
|---|---|---|
| 200 | `{"workRequestId":"…","state":"done"}` | the result is accepted. `state` is the stored state |
| 401 | `invalid_credentials` | the request carries no token |
| 403 | `credential_not_allowed` | the token carries another scope |
| 404 | `work_request_not_found` | the request does not exist, or belongs to another account |
| 404 | `route_not_found` or `http_404` | an id is not a uuid, or agent push is switched off on the instance |
| 409 | `claim_lost` | this bridge does not hold the claim with this token, or the request already settled with another state |
| 422 | `invalid_state`, `invalid_claim_token`, `invalid_reason`, `invalid_cause` or `invalid_hand_back` | the body is invalid |
| 429 | `rate_limited` | more than 60 results in one minute from one token |

### Giving a request back at a usage limit

A run that stops at a usage limit ends with the state `open`. The request opens
again, Loupe spends no retry, and the card shows Waiting. The body adds these
fields:

| Field | Rule |
|---|---|
| `cause` | required with `open`. `usage-limit` |
| `account` | required with `open`. The account of the run |
| `reading` | required with `open`. The reading that showed the limit, with the fields `window`, `usedPercent`, `resetsAt`, `limited` and `source` of a heartbeat reading |
| `sessionId` | optional. The session of the run, a uuid or `null` |
| `hasAssistantTurn` | required with `open`. `true` when the run did at least one assistant turn |

The request waits for the account, not for a time. It is offered again when the
account takes work: at its reset, when a reading shows the limit lifted early, or
at once to another bridge with room. A run with `hasAssistantTurn` set to `true`
waits for its own bridge, and the bridge resumes the same session.

### Giving a request back after a network outage

A run that a network outage stops ends with the state `open` and the cause
`network`. The request opens again, Loupe spends no retry, and the card shows
Waiting. The body has these fields:

| Field | Rule |
|---|---|
| `cause` | required with `open`. `network` |
| `account` | required with `open`. The account of the run |
| `sessionId` | optional. The session of the run, a uuid or `null` |
| `hasAssistantTurn` | required with `open`. `true` when the run did at least one assistant turn |

The body has no `reading`, and Loupe ignores one that it finds. Loupe stores no
reading and no account match for this cause.

```json
{"claimToken": "5b0a4c8e-2f61-4d3a-9c7e-8a1b2c3d4e5f", "state": "open", "cause": "network", "account": "work", "sessionId": null, "hasAssistantTurn": true}
```

No bridge may claim the request for five minutes. A claim in that time answers
409 `waiting`. A run with `hasAssistantTurn` set to `true` waits for its own bridge,
and the bridge resumes the same session.

A claim whose lease ran out while its bridge sent no heartbeat opens the same
way. The request waits five minutes, keeps the session of the last run of the
claim, and binds to that bridge when the run has a session.

### Giving a request back for an expired login

A run that fails because the harness login of its account expired ends with the
state `open` and the cause `login-expired`. The request opens again, and Loupe
spends no retry. The body has the same fields as for the cause `network`:
`account`, `sessionId` and `hasAssistantTurn`. Loupe stores no reading and no
account match for this cause, and ignores a `reading` that it finds.

```json
{"claimToken": "5b0a4c8e-2f61-4d3a-9c7e-8a1b2c3d4e5f", "state": "open", "cause": "login-expired", "account": "work", "sessionId": null, "hasAssistantTurn": false}
```

The request waits for no time, so Loupe can offer it again at once. A run with
`hasAssistantTurn` set to `true` waits for its own bridge, and the bridge
resumes the same session. The bridge takes no work on the account until the
login works.

The bridge also reports the account as `failing` with the `cause` `login` in its
heartbeat. A work request that this account would run then stays open when no
bridge can take it. That holds for a request that otherwise
[fails with no taker](../using/workflows.md#what-a-request-carries). The account holds a request when
its `kinds` list the work kind. For a kind that no account lists and that
`workKinds` leaves out, the account with `appPrompts` holds a request that has a
prompt. The request must name no capability, or one that starts with
`subject-`. A bridge that is quiet, or takes no work requests, holds nothing.

## Deletion and export

Deleting an account deletes the rows of its bridges and their commands. The
data export holds the bridges in `bridges.json`, with the stored update state,
version and install method, the hook rows, the skill rows, the worker pool rows with their
report time, the account rows with their report time, the command entry rows, the worktree rows and the repository rows, each with its report time, the repository entry rows, the pause state, the capabilities, the work kinds, the name the bridge holds,
the name it asked for and the push login. It holds the commands in
`bridge_commands.json`. Deleting an account also deletes the host samples of
its bridges. The data export holds them in `bridge_host_samples.json`, with the
bridge id and the fields of [Host samples](#host-samples).

The [retention](worker-runs.md#retention) sweep deletes each host sample older
than the `bridge.run_retention_days` window.

Deleting a project deletes its work requests. The data export holds the work
requests of the projects the account owns in `bridge_work_requests.json`. Each
row has its project, its card, its kind, its capability and its rule. It also
has its state, its bridge, its claim count, its lease, its reason and its times. The claim
token stays out of the export, because a bridge uses it as a credential.
