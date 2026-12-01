---
title: "The MCP endpoint"
description: "How an AI agent creates and revises documents, and how it signs in."
---

`POST /mcp` is a Model Context Protocol endpoint. An agent signs in with OAuth
and calls tools that create documents, revise them, and read back what humans
said. A long-form plan then gets considered review instead of scrolling past in
a terminal.

## Set up with one prompt

The Connect page of a project leads with `loupe init --project <project id>`, and
you can run it yourself. See [Run the bridge](../getting-started/run-the-bridge.md).
A coding agent can also do the setup for you. Open "Other ways to connect" on
the Connect page to find a short prompt with a Copy button. Paste
it into Claude Code or Codex, in the repository of the project:

```text
Set up Loupe for this repository. Run
curl -fsSL "https://loupe.example.com/setup.md?project=<project id>"
and follow the steps it prints, in order. Use curl, not a web fetch tool.
```

`/setup.md` is public and returns Markdown steps for an agent. The steps
install the CLI with `/install.sh` when `loupe version` fails, and stop on
Windows, which has no build. Then they run `loupe init`. That one command signs
in, links the repository to the project, connects the MCP server, installs the
skills, writes the rule file and starts the bridge. The agent asks you when a
step needs you, such as the browser approval of the sign-in. It never writes a
token or a password.

The Connect step of the first-run wizard shows the same prompt.

An agent that reads the public site also finds these steps. The head of the home
page links `/setup.md`, and `/llms.txt` on the site host links it.

The `project` parameter fills the project id into the `loupe init` command. The
page accepts only a UUID and ignores any other value. With no valid id, `loupe init`
asks you which project to use.

`loupe init` treats the two agents differently in two steps:

| Step | Claude Code | Codex |
|---|---|---|
| MCP server | `loupe project link --mcp` declares `loupe mcp` at user scope | `loupe mcp` is declared to Codex with the project id |
| Skills | The Claude Code plugins, see [below](#the-claude-code-plugins) | The Loupe plugins, installed in each Codex home |

Codex gets the project id in its server declaration, and Claude Code reads it
from `.loupe.yaml`. At the end, the agent tells you to restart it. The new
session then calls `project_current` and names the project.

The prompt asks for curl because a web fetch tool can return a summary of the
page instead of the page. An agent that follows a summary can skip a step or
change a command.

## Connecting through the CLI

This is the way to connect, and the setup prompt above does it for you. One
sign-in serves every repository, and each repository names its own project, so
a new project needs no new login.

`loupe mcp` connects an agent to this endpoint with no token in any file. The
CLI already holds a login, so the command signs each request with it, and the
project comes from the repository rather than from the credential.

Install the CLI, sign in once, and name the project in each repository:

```bash
curl -fsSL https://<your Loupe>/install.sh | sh   # hosted: https://app.loupe.ac/install.sh
# or, with Homebrew: brew install loupe-ac/tap/loupe
loupe login                  # a browser sign-in, once per machine
cd ~/code/my-project
loupe project link           # writes .loupe.yaml, choosing from your projects
```

`loupe project link` also writes `.loupe/lifecycle.md` when the repository has none, also
when `.loupe.yaml` exists already.
[Getting started](../getting-started/index.md) and the
[repository profile](../extending/repository-profile.md) say what the file holds.

`loupe project link` then checks how Claude Code starts the `loupe` server. When nothing
does, it offers to declare it for every project:

```bash
claude mcp add --scope user loupe -- loupe mcp
```

One declaration serves every repository. Claude Code starts the command with the
repository as its working directory, and `loupe mcp` reads `.loupe.yaml` from
there, so the project comes from the repository rather than from the
declaration. A worktree gets it for free. A repository with no `.loupe.yaml`
still starts the server, with no project: your login then acts on your single
project, or refuses and asks which one when you own several. The refusal
names `loupe project link` as the fix.

`loupe mcp` reads `.loupe.yaml` again when the file changes, so a new project
reaches the agent at its next request. A file that fails to parse keeps the last
good project. A removed file sends no project, as if the repository had no
file. Each change writes one line to stderr, which an agent shows as this
server's log. With `--project`, the command never reads the file.

When something else already answers to the name, `loupe project link` says what it
starts and offers to remove it. Removing always asks, whatever flags you passed,
so a script never drops a declaration you made by hand. `--mcp` and `--no-mcp`
answer the create offer without being asked.

`loupe project link` never edits Claude Code's configuration file. Claude Code owns it,
rewrites it while it runs, and keeps its own backups beside it, so every change
runs `claude mcp` and lets Claude Code edit its own file.

### Committing the server to the repository

`loupe project link --mcp-json` writes `.mcp.json` instead, so everyone who clones the
repository gets the server:

```json
{
  "mcpServers": {
    "loupe": { "command": "loupe", "args": ["mcp"] }
  }
}
```

Every other server in that file is kept, and so is every other top-level key.
The file holds no credential, so committing it is safe. `.loupe.yaml` holds the
project id, which is not a secret either.

Two things come with it. An agent asks you to approve the server the first time,
because the file names programs to run and travels with the repository. And
`.mcp.json` is the lowest of Claude Code's three scopes, so a local or user
declaration of the same name hides it. `loupe project link` reports that rather than
leaving you to find it.

Loupe keeps each MCP session in its shared database, so a deploy and a request
that reaches another web container keep the session. A session ends only after
it is idle for 24 hours. Loupe then answers with a 404 and no body. A client
that follows the MCP specification reads that as "open a new session".

`loupe mcp` still adds two things. It opens the new session for a client that
does not. It also waits and tries again when Loupe answers with a rate limit or
a short outage, and it gives the agent an error for that one call when the wait
ends.

One sign-in is enough. `loupe login` asks for `agent mcp projects`, so the same
login serves `loupe bridge` and `loupe mcp`, and it covers every project you own
including ones you create later. The approval page says so before you allow it.

`loupe status` checks the setup. Run it in the repository. It calls
`project_current` through the MCP server and prints the name of the project.
When a rule file exists, it also checks each account of the file, as
[Account checks](../extending/cli-bridge.md#account-checks) says.

## Connecting by URL

A client that speaks OAuth can also connect with the endpoint URL alone, with
no CLI. Prefer this where the client is not on your own machine, such as Claude
reaching your instance from Anthropic's servers. The connection then binds to
one project, so a second project needs a second connection.

An MCP client that supports OAuth connects with the endpoint URL alone. You do
not copy a token. Claude Code and Claude connect this way.

In Claude Code, add the server, then sign in:

```bash
claude mcp add --transport http loupe https://loupe.example.com/mcp
claude mcp login loupe
```

The hosted instance answers at `https://app.loupe.ac/mcp`.

You can also run `/mcp` inside Claude Code and select the server. Claude Code
opens the Loupe consent page in your browser. Sign in, choose the project, and
select **Allow**.

In Claude, add a custom connector with the same URL, then connect it. Claude
reaches your instance from Anthropic's servers, so the instance must be
reachable from the internet over https. An instance on a private network or
behind a VPN works with Claude Code only.

The connection is bound to one project. The *Connected apps* section of your
account settings lists it and revokes it. See [Connected apps](connected-apps.md).

A client finds the sign-in in three steps:

1. `POST /mcp` with no token answers `401`. Its `WWW-Authenticate` header
   points at `/.well-known/oauth-protected-resource/mcp`.
2. That document names the endpoint as the resource and Loupe as its
   authorization server.
3. The client identifies itself with a Client ID Metadata Document. Its client
   id is an https URL, and Loupe fetches that document to learn the app's name
   and redirect addresses.

Loupe has no Dynamic Client Registration. A client that supports only that
cannot connect by URL. Connect it through the Loupe CLI instead, above.

For a self-hosted instance:

- `DEFAULT_URI` must be the https URL that clients use. The resource
  `https://<host>/mcp` and the issuer are built from it.
- `MCP_ALLOWED_HOSTS` must contain that host.
- The web container fetches a client's metadata document when a user connects
  that client. The fetch goes to public addresses only. An instance with no
  internet access cannot connect a new client, and every other feature works.

## There is no static token for MCP

`/mcp` accepts no static token. Every connection is an OAuth sign-in, and the
client refreshes it by itself. An [API key](api-keys.md) exists for the public
API, and `/mcp` refuses it with `401`.

Each sign-in needs a person at a browser once. An MCP client opens the consent
page. The Loupe CLI prints a device code for a page you open. A machine where
nobody can open a browser cannot get a credential for `/mcp`. CI and scripts
that call the public API use an [API key](api-keys.md).

A connection carries one scope. The `mcp` scope binds to the one project you
pick on the consent page, so every tool call knows which project it acts on.
The `agent` scope reaches the CLI endpoints. A connection bound to one project stays in that project on those endpoints too. A request for another project of yours gets `404 project_not_found`. The project list shows that one project only. The bridge routes, which name no project, answer `403 credential_not_owner_wide`, so a bound connection cannot run as a bridge. A sign-in that covers every project, such as `loupe login`, keeps them all. The
`site-review` scope reaches the comments of one project, which is what the
live-review widget uses. See [Connected apps](connected-apps.md) for the whole
table and for how to revoke a connection.

`403 credential_not_allowed` on a `/api/v1` path means the sign-in is valid and
carries the wrong scope for that endpoint. `/mcp` and an old `/api` path answer
`403 insufficient_scope` for the same case. Connect the client again with the
scope the endpoint needs.

A project's Connect page leads with `loupe init --project <project id>` and
lists the machines of the owner. It keeps the commands for the other ways on
this page in the "Other ways to connect" block, and links to the tools below.
The machine step of the first-run wizard at `/welcome/connect` shows the
install command, `loupe init --project <project id>` and the setup prompt, and
it lists what Loupe sees of the machine, live.

## The Claude Code plugins

The two plugins ship skills, and no MCP server. `loupe login` and `loupe init` set
the server up, so nothing here holds a credential and nothing asks you for one.

```bash
claude plugin marketplace add loupe-ac/loupe
claude plugin install loupe@loupe
claude plugin install loupe-lifecycle@loupe
```

`loupe` holds the core skills, and every project uses them. `loupe-lifecycle` holds
the design sessions and the card stages, and only a project on the Lifecycle
workflow uses them. Each plugin installs one skill for each part of working a
Loupe project:

| Skill | Covers |
|---|---|
| `loupe:loupe-documents` | Writing a document so the review UI reads well |
| `loupe:loupe-site-review` | Acting on widget comments and marking them addressed |
| `loupe:loupe-board` | Reading a board, writing a card, linking a pull request |
| `loupe:loupe-inbox` | Asking the project owner, and ending a turn on a blocking ask |
| `loupe:loupe-workers` | Reading worker runs and bridges, and stopping, resuming or cancelling a run |
| `loupe:loupe-analysis` | Running an analysis: a cost report, or a comparison of the variants of an experiment, with proposals |
| `loupe:loupe-discovery` | A read-only discovery run that writes the readiness report of a project |
| `loupe-lifecycle:product-design` | An interactive product design session with the owner, from a card or a one-line idea |
| `loupe-lifecycle:tech-design` | An interactive tech design session with the owner, from a card that has a product document or a card body |
| `loupe-lifecycle:loupe-stage-product-design` | One review round on a product document |
| `loupe-lifecycle:loupe-stage-tech-design` | A card entering the tech design column |
| `loupe-lifecycle:loupe-stage-implementation` | Building an approved design into a pull request |
| `loupe-lifecycle:loupe-stage-fix-round` | One round of review feedback, from a fix request or run by hand |
| `loupe-lifecycle:loupe-stage-review` | Reviewing the pull request of a card at its head commit |
| `loupe-lifecycle:loupe-stage-design-review` | Reviewing a draft product design or tech design |
| `loupe-lifecycle:loupe-stage-merge` | Merging a ready pull request, or updating one that is behind its base |
| `loupe-lifecycle:loupe-stage-recover` | Fixing the cause of failed work, after its retries run out |

The `loupe` plugin carried an MCP server until version 0.2.0, as an HTTP endpoint plus a
project API token you typed at install. Two things were wrong with it. A plugin
holds one set of config values per user, so that was one token across every
project you work in, and an MCP credential binds to one project. And the token
sat in your configuration for as long as the plugin was installed.

`loupe mcp` has neither problem. The project comes from `.loupe.yaml` in the
repository, so one setup serves every project, and the credential is an OAuth
login the CLI refreshes rather than a token you paste.

If you installed an older version, the plugin's server is still declared. Remove
it by reinstalling the plugin, and check with `claude mcp list`, which should
show `loupe` and no `plugin:loupe:loupe`.

## What the tools do

Roughly in the order an agent uses them:

| Tool | Purpose |
|---|---|
| `project_current` | Report which project this connection acts on, with its id, slug and name |
| `project_update` | Change the project's name, description, domain or search language. A new name also changes the slug |
| `project_origins_set` | Replace the list of site origins the sign-in widget may run on |
| `readiness_guide_set` | Show or hide the readiness checklist on the Workshop |
| `readiness_get` | Read the readiness checks of the project, each with its status, and the latest discovery run: its `state`, its `runId` and the `documentId` of its report. `readiness_report_submit` takes that `runId`. The `documentId` is null before the first report. It works while the Workshop guide is hidden |
| `discovery_start` | Start a read-only [discovery run](workshop.md#run-discovery). It creates no card. A running bridge must serve the project, the project needs a workflow with board automation on, and one run can be open at a time |
| `readiness_report_submit` | Submit the report of a [discovery run](workshop.md#review-the-report): the findings, and the cards it proposes. Loupe writes the report as a document for review. When the owner approves it, each ticked proposal becomes a card in Next. A run takes one report, and one revised version for each time you ask for changes |
| `workflow_get` | Read the [workflow](workflows.md) of the project: its template and its version, a 12-character hash of the template content, whether an approval covers a conflict resolution, the epic branch pattern, the written requirements, the resolved workflow settings with the source of each value, the id of the Loupe GitHub App, the board columns with the slot of each, and each kind of work with the rules that ask for it and its `checks` |
| `document_create` | Submit Markdown as a new document, or as a draft with `draft`; returns a review URL, the language it was stored in and its status |
| `document_revise` | Submit a new version, described by what changed |
| `document_publish` | Send a draft to review, so it reaches the reviewer's inbox |
| `document_get` / `document_list` | Read a document, or enumerate the project's, with search and filters |
| `document_get_review` | Verdict, threaded comments, answered decision blocks, and the agent reviews of the document, each with its card and the answer to each finding |
| `document_reply_to_comment` | Reply to a reviewer's thread |
| `document_mark_comment_addressed` | Mark a thread acted on |
| `document_decision_answer` | Record the owner's answer to a decision block, after the owner gave it in the chat |
| `document_decision_clear` | Clear the owner's answer to a decision block, after the owner asked for it in the chat |
| `document_verdict_submit` | Record the owner's verdict on a document, after the owner gave it in the chat |
| `document_verdict_withdraw` | Withdraw the newest verdict on a document, after the owner asked for it in the chat |
| `document_highlight` | Tint the passages to read first (off by default — see below) |
| `document_rename` | Change the title without minting a version |
| `document_archive` / `document_unarchive` | Take it out of the listing, or put it back |
| `document_set_tags` / `document_set_references` | Group it, or link it to sibling documents |
| `document_set_series` | Place it at a numbered position in an ordered set, or take it out of one |
| `tag_list` | The project's existing tag vocabulary |
| `series_list` | The project's series, each with its document count and highest position |
| `series_rename` | Rename a series; every document in it keeps its position |
| `feedback_list` | The project's live-review feedback, each item with the card it belongs to (off with the board, see below) |
| `feedback_mark_addressed` | Mark feedback items acted on, so the next `feedback_list` skips them (off with the board, see below) |
| `agent_review_submit` | Submit the review of a pull request of a card, with findings on file lines. A finding has the category `code` (the default) or `spec`, a gap between the pull request and the approved design. Only a `spec` finding can leave out the file and the lines. A `spec` finding can set `needsPerson` when a worker cannot settle it from the design and the code alone. The fix worker then asks the owner. Only a running worker of the card with the `code-review` role can call it. Loupe stores the review against the commit it names, and the `agent-review-check` forge write shows it as a check on the pull request. The result field `current` says whether that commit matches the last head commit that Loupe read from the forge |
| `document_review_submit` | Submit the review of a draft design document of a card, with findings that name no file. A finding can set `needsPerson` for a gap that only the owner can settle, and such a finding does not fail the review. Only a running worker of the card with the `design-review` role can call it, and only for a draft that the card links. Loupe stores the review against the version number it names. The result field `current` says whether that version is still the newest |
| `document_review_answer` | Answer each finding of the latest agent review that the card got for a draft design document as `fixed`, `not-changed` with a reason, or `to-owner`. Only a running worker of the card with the `design-revise` role can call it, once for each review, with one answer for every finding |
| `card_create` | Put a card on the project board, and return it with its `url`, the link to the card page (off with the board, see below) |
| `card_list` | Read a page of the board, filtered by status, type, reporter, parent, pause or state, with the board's columns. Each card has its `url`, the link to the card page |
| `board_columns` | List the board's columns, each with its slug, label, terminal flag, default flag and backlog flag, and the card types of the project |
| `card_search` | Search every card's title and body by part of a word, finished ones included. Each card has its `url`, the link to the card page |
| `card_get` | Read one card, with the pull requests and their stored state, the latest agent review of each pull request as `agentReview`, and the feedback linked to it. The `carriedTo` list of `agentReview` names each later head that Loupe made a carried check for. Its `postedAt` is null while that check is not posted yet. The answer holds the card and its `url`, the link to the card page |
| `card_get_history` | Read a page of one card's history, newest first: its creation, its moves and the automation's actions |
| `card_update` | Change a card, move it to another column, or give it a rank in its column with `position`, `beforeCard` or `afterCard`. The answer holds the card and its `url`, the link to the card page |
| `card_reorder` | Place a block of cards inside one column, at the top or bottom, or just above or below a card, in one call. See [How cards are ordered](board.md#how-cards-are-ordered) |
| `card_run_open` | Record an open interactive session on a card, and optionally move the card in the same step. On a Lifecycle board, pass the Implementation slug to start the work yourself with no worker. An older Lifecycle template refuses that move with a message that says the card is managed, so call the tool again with no `status`. A message that starts `worker:` means a worker holds the card, so make no edit. The answer holds the card and its `url`, the link to the card page. See [Work a card in a session](workflows.md#work-a-card-in-a-session) |
| `card_run_close` | Close the interactive run a session opened on a card, and ask the bridges for the usage of the run |
| `artifact_list` | List the stored design artifacts of the project, newest first (off with `artifacts.enabled`, see [Artifact tools](../extending/artifact-tools.md)) |
| `artifact_get` | Describe one artifact: its versions, and the files of one version |
| `artifact_read` | Read one file of an artifact, as text or as an image |
| `artifact_archive` / `artifact_unarchive` | Take an artifact out of the list, or put it back |
| `column_create` | Add a column at the end of the board, from a label |
| `column_update` | Rename a column, or set whether it is terminal |
| `column_reorder` | Put the columns in a new order; Backlog stays first |
| `column_delete` | Delete a column, and move its cards to `targetColumn` |
| `automation_settings_update` | Change the board's Automation settings |
| `inbox_ask` | Hand questions and to-dos to the project owner (off by default, see below) |
| `inbox_search` | Search every inbox item's title and body by words, closed ones included |
| `inbox_join` | Add an open item that an agent or a person asked to the session's own ask. A wait, a notice and a workflow question are refused |
| `inbox_list` | Read a page of inbox items, filtered by state, ask, session, card or document |
| `inbox_actions` | List the built-in actions an ask can suggest, and with a `cardId` the ones that fit that card now |
| `inbox_get` | Read one inbox item, with its answer and its links |
| `inbox_withdraw` | Withdraw an open item that is no longer needed, with a reason. Pass your `sessionId`: only the session that asked first can withdraw the item |
| `inbox_action_run` | Record the owner's `answer`, `complete` or `dismiss` of an inbox item after the owner decided in chat, or run another built-in action of it for the owner. A bridge worker session is refused for every action. A `run-command` shows a preview first, and runs only with the `runDigest` of that preview. A `start-session` takes `sessionPrompt`, the prompt the owner confirmed |
| `decision_list` | List the decisions of a card that the owner changed and that no worker has acted on yet. Each row gives `id`, `label`, `originalChoice`, `changedChoice`, `note` and `changedAt`. Off with the inbox |
| `decision_mark_addressed` | Mark changed decisions as acted on, by the `decisions` that `decision_list` gave. Pass each one as an object with its `id` and its `changedAt`, and pass your `sessionId`. A decision that the owner changed again after the list is refused, and nothing is marked then. An id of another project, an id with no change, and an id of another card than the card of your run are refused, and nothing is marked then. Off with the inbox |
| `worker_run_list` | Read a page of the worker runs, newest first, filtered by state, card, work kind, bridge, harness, account, model, words or the time a run ended. Each row gives the reason the run ended, its harness and account, its usage per model, its model, its experiment and variant, and its metrics. The metrics hold the sums of the run and its timing: the tool time, the model time, the idle gaps, the subagent time, and the count, failures and longest duration of its tool calls. They also hold the host of the run: the mean CPU use, the peak memory and swap, the count of runs that overlapped it on its bridge, and whether its machine ran on battery |
| `worker_run_get` | Read one worker run in full, with every run of its series, its state changes, its output, its metrics and the commands sent to its bridge |
| `worker_run_tool_calls` | Read a page of the tool calls of one worker run, in the order the worker made them. Each call gives its tool, its start, its duration, its error flag, whether a subagent made it, and its signatures. `perPage` defaults to 20, with a maximum of 100 |
| `bridge_host_samples` | Read a page of the host samples of the bridge that ran one worker run, oldest first, from the start of the run to its end, or to now while the run is open. Each sample gives its time, the use of each core, the memory and swap in use, the total memory, the battery charge and the power source. The samples cover the whole machine, so they cover every run on that bridge at that time. `perPage` defaults to 100, with a maximum of 500 |
| `metric_list` | List the metrics of the worker runs and the finished cards, with the units, statistics and groups each one takes. It adds one `bucket-time:<name>`, `bucket-time-all:<name>` and `bucket-calls:<name>` entry for each bucket that has tool calls on a run of the project |
| `metric_query` | Read one metric over time, by run or by card. Each group gives a series with a total, a point per period and the rows behind it. The metric `bucket-time:<name>` reads the time of the main-session tool calls of a run in one bucket, in milliseconds. A name is 1 to 64 characters of `a-z`, `0-9`, `_` and `-`. A run with no data for any bucket has an unknown value. The metrics `bucket-time-all:<name>` and `bucket-calls:<name>` read the time and the number of calls in a bucket with the subagents included. The range is `seven-days`, `thirty-days` (the default), `ninety-days` or `all`, and `seven-days` takes the bucket `day` alone. The metrics `bucket-time-each`, `bucket-time-all-each` and `bucket-calls-each` take no name and no group, and give one series for each bucket of the project. The argument `compare` is `off` (the default) or `previous`. The output always holds `window`, with the start and the end of each period, and its `previous` member is null when `compare` is `off`. With `previous`, each series gains `comparison`. `comparison` holds `previous` (the statistic over the previous period, with `value` and `rows`), `change` (with `value` and `kind`, which is `relative`, `points` for a rate, or `absolute` for a percent or when the previous value is 0), `likelyRange` (the ranges `current`, `previous` and `change`, each with `low` and `high`) and `sign`. `sign` is `clear` when the likely ranges of the two periods do not overlap, `not-clear-yet` when they overlap, and `not-enough-data` when a period has fewer than 5 cards with a known value. `change` is null when a period has no known value. `likelyRange` and `sign` are null for `sum`, `count` and `max`, and for the unit `reading`. `compare` `previous` refuses the range `all`. To combine metrics, leave out `metric` and `statistic` and pass `rows`, `formula` and `format`. `rows` holds up to six objects, each with a `letter` from A to F, a `metric` and a `statistic`. `formula` combines the letters with `+`, `-`, `*`, `/` and parentheses, such as `A / B`, in at most 200 characters. `format` is `auto` (the default), `number`, `percent`, `money` or `duration`. Each row reads its statistic for each bucket and group, and then the formula combines the results. Only a metric that adds up over runs can join a row. A point where a row has no known value, and a division by zero, give a null value. The output then holds `formula`, with the rows, the formula text, the format and the value type of the result, and `metric` and `statistic` are null. Each series has an empty `rows` list, and `rowsTotal` counts the runs or cards. A comparison holds `previous` and `change` and no `likelyRange` or `sign` |
| `graph_list` | List the saved graphs on the Dashboard of the project in the order the Dashboard draws them. Each graph gives its `id`, `name`, `position` (from 0), `width` (`half` or `full`), `showLegend`, its `settings` (`metric`, `unit`, `statistic`, `group`, `range`, `bucket`, `compare` and `chart`), `formula` and `broken`. `formula` is null for a graph of one metric. A formula graph gives its `rows` (each with `letter`, `metric` and `statistic`), its formula text and its `format`, and its `metric` and `statistic` settings hold the first row. `broken` is null or names what the graph reads that the project no longer has, such as a metric of any row. The answer also gives the `limit` of graphs, `removed` (the newest 20 graphs removed less than a day ago, each with `undoUntil`) and `removedOmitted`. The tool draws no chart. Read the data with `metric_query` |
| `graph_save` | Save a graph as a new tile at the end of the Dashboard. `unit` is required. Pass `metric` and `statistic` for a graph of one metric. To save a formula, leave them out and pass `rows`, `formula` and `format` as `metric_query` takes them. Unit and group must be allowed for every row, and a formula result does not add up, so `stacked-bars`, `percent-stacked` and `donut` are refused. `name`, `group`, `range` (default `ninety-days`), `bucket`, `compare` and `chart` are optional. A setting that the metric or the range cannot take gives a tool error that names the valid values, and nothing is saved. A full Dashboard, a chart type that the settings lock and a name over 120 characters give a tool error too. The answer gives the new `graph` and the list as `graph_list` answers it |
| `graph_update` | Change a saved graph by its `graphId`. Pass only what changes: `name`, any setting, `rows`, `formula`, `format`, `clearFormula`, `width` or `showLegend`. The whole set of settings must hold together, also the ones the graph kept. `rows` replaces all the rows. A graph of one metric becomes a formula graph when you pass both `rows` and `formula`. A bare `metric` or `statistic` on a formula graph is refused, because they hold its first row. `clearFormula` set to true turns a formula graph back into a graph of one metric on its first row, and it cannot go with `rows`, `formula` or `format`. The change applies at once and has no confirmation, so the answer gives `previous` with the earlier name, settings, formula, width and legend. When `previous.formula` is null, pass `clearFormula` to put a one-metric graph back. The answer also gives the `graph` and the list |
| `graph_move` | Move a saved graph to the place `position`, counted from 0. A position past the last place puts the graph last. The answer gives the `graph` and the list |
| `graph_remove` | Remove a saved graph in two calls. The first call has no `confirmation`. It removes nothing, and it answers `preview` with the graph and a `confirmation` code. After the owner agrees, the second call passes the `graphId` and the `confirmation`. The code works for one removal only, and it stops working when the graph changes or when anything removes or restores the graph. A session that a bridge started as a worker is refused at both calls. The answer of the removal gives `removedGraphId`, `undoUntil` and the list |
| `graph_restore` | Bring a removed graph back to its old place, as Undo does, for one day after its removal. A full Dashboard and a graph past the day give a tool error. The answer gives the `graph` and the list |
| `experiment_get` | Read the comparison of one experiment: the variants, each metric with its likely range per variant and whether it gives a clear answer, and one page of the cards, with the reasons a card is left out |
| `experiment_card_exclude` / `experiment_card_include` | Leave a card out of one experiment by hand with a reason, or put it back. The comparison drops an excluded card from every figure. `experiment_get` lists each card with its `pullRequestUrls` and its `exclusion` |
| `experiment_archive` / `experiment_unarchive` | Take an experiment out of the main Experiments list, or put it back. A run that Loupe first records after the archive brings the experiment back. `experiment_get` reports `archived` |
| `analysis_get` | Read one analysis, with its topic, its range, the experiment that an experiment analysis compares, its model and effort, its state and reason, its cost so far and its proposals |
| `analysis_report` | Finish an analysis with its report document and at most 20 proposals, each a `card` or a `bucket-rule` |
| `analytics_settings_get` | Read the analysis settings of the project: the default model and effort, the programs with subcommands, and whether the bridge sends the full text of each tool call |
| `analytics_settings_update` | Change the analysis settings of the project. `clearDefaultModel` or `clearDefaultEffort` set to true clears the project value, so the instance default applies. An empty model or effort also clears it, and an empty list of programs clears the project list |
| `bucket_rule_list` | List the time bucket rules of the project in the order they apply. Each rule gives its `id`, `position`, `pattern` and `bucket`, and the answer gives the `limit` of 50 rules |
| `bucket_rule_create` | Add a time bucket rule at the end of the list, with a `pattern` glob of at most 120 characters and a `bucket` name of 1 to 64 lower case letters, digits, underscores or hyphens. A bad pattern or bucket, or a project at its limit, gives a tool error. The answer is the list of rules |
| `bucket_rule_move` | Move a rule one place `up` or `down`, by its `ruleId`. The first rule cannot move up and the last cannot move down, so those moves change nothing. An id of another project gives a tool error. The answer is the list of rules |
| `bucket_rule_delete` | Delete a rule by its `ruleId`. An id of another project gives a tool error. The answer is the rules that remain |
| `bridge_list` | List the bridges that follow the project, with their name, their push login, their heartbeat, why a quiet bridge is quiet (`quietCause`: `login-expired`, `unknown`, or null for a live bridge), their pause, their worker pools, their account checks, their skill packages with version, state and failure reason, the command entries that they run for this project, whether they add a proposed entry (`acceptsEntries`) and their open runs |
| `worker_run_resume` | Ask the bridges to resume up to 50 ended worker runs, each resumed or refused on its own |
| `worker_run_stop` | Ask the bridge to stop a queued or running worker run. The stop does not make the card unmanaged, so call `card_hold` for that |
| `card_hold` | Make a card unmanaged, by `cardId` or `number`. The workflow makes no move and starts no work on the card, and no bridge starts a worker on it, until `card_release`. Loupe cancels the work requests of the card that no bridge took yet. A live run goes on |
| `card_release` | Make an unmanaged card managed again. The queued runs on the card then start, and the workflow asks again for the work that the card still needs |
| `card_pause_release` | End the workflow pause of a card, by `cardId` or `number`, so the paused rule runs again with a fresh budget. It ends a pause of kind `retries`, `work-limit` or `work-stopped`. It does not end a hold, which `card_release` ends |
| `bridge_command_cancel` | Withdraw the resume or stop command that waits on a worker run, before its bridge reads it |
| `run_wait` | Let a bridge worker wait for conditions of its card, with a time limit, and then end its turn. A refusal opens no wait. See [Waiting for a condition](#waiting-for-a-condition) |

### Waiting for a condition

A worker that a bridge runs calls `run_wait` when it needs a slow result.
An example is the checks of a pull request that the worker just pushed.
The worker names the conditions and a time limit, and then it ends its turn.
The run then shows the state `waiting`, and it uses no model.
Only a worker that a bridge runs can call the tool.
The token of the run carries the right to call it.

| Argument | Meaning |
|---|---|
| `sessionId` | The session id of the worker. A run credential accepts only the session of its own run |
| `conditions` | One to ten conditions. Each is an object with a `key`, optional `params`, and an optional `pullRequestUrl` |
| `limitMinutes` | How long to wait at most, in whole minutes, from 1 up to the longest wait of the workflow |

A `key` is a condition of the workflow or a marker key of its template.
`params` holds the parameters of the condition, as in a workflow rule.
A condition that reads a pull request needs a pull request that the card links and that is open.
Name it in `pullRequestUrl`.
Leave `pullRequestUrl` out when the card links exactly one open pull request.
Loupe then binds that one.
A condition that reads no pull request ignores `pullRequestUrl`.

The workflow template sets the longest wait and the number of waits in one chain.
The `waits:` section of the template holds both values.
A chain is a run and all the runs that resume it.
The defaults are 120 minutes and 10 waits.

When Loupe accepts the wait, the answer holds these fields:

| Field | Meaning |
|---|---|
| `waiting` | Always `true` |
| `waitId` | The id of the wait |
| `limitAt` | The time the wait ends at the latest, in ISO 8601 |
| `conditions` | Each condition with its `key` and `pullRequest`, which is the token of the bound pull request, such as `pr:owner/repo#12`, or null |
| `message` | The instruction to end the turn now |

The tool refuses the wait, with a plain reason, in these cases:

- The call does not use the credential of the run, or its `sessionId` is not the session of that run. Only the worker of a session opens its wait.
- The session has no open bridge worker run. An interactive session has none, and a run that ended has none.
- The run is not about a card.
- `limitMinutes` is under 1, or over the longest wait. The reason names the maximum.
- The chain already holds the most waits that the template allows. The reason says that the chain cap was reached.
- The run already opened a wait, also one that ended. A run opens one wait, and Loupe resumes it in a new run.
- The card already has an open wait. A card holds one wait at a time.
- A condition is unknown, or its parameters are invalid.
- A condition reads a pull request, and the call names none while the card links no open pull request, or several.
- The pull request in `pullRequestUrl` is not linked to the card, or it is not open.
- The same condition is named twice for the same pull request.
- A condition is true already. The reason lists the true conditions, so the worker reads their result and does not wait.

Each refusal names the condition key it is about.
A refusal opens no wait, so the worker can fix the call and try again.

### Changing the project settings

`project_update`, `project_origins_set` and `readiness_guide_set` change the
settings of the bound project, as **Project settings** does.
An argument that a call omits keeps its value. On `project_update`, an empty
`description` or `domain` clears it. A new name also changes the project slug,
so a bridge rule file that names the old slug stops matching.
`project_origins_set` replaces the whole list of allowed origins, and an empty
list clears it. The tools refuse what the settings pages refuse, and the error
names the argument to fix.

### Staging a draft

Pass `draft: true` to `document_create` to keep a document out of review.
A draft does not reach the reviewer's inbox, and `document_revise` keeps it a draft.
Call `document_publish` to send it to review.
For a document that is not a draft, `document_publish` changes nothing and returns `published: false`.
It refuses an archived document.

### Finding a document without reading every one

`document_list` returns one row per document. Each row carries the description of
the document's current version, which says what the document is about. Read that
instead of calling `document_get` on every row.

Four arguments narrow the list:

- `search` matches terms against every document's title and current content,
  anywhere inside a word and ignoring case. Quotes, a leading `-` and `or` work
  as they do in `card_search`. A document whose title carries every word comes
  first, and the newest document comes first in each group.
- `status` keeps one state: `draft`, `in-review`, `approved` or `changes-requested`. An
  unknown value is refused, and the error names the accepted values.
- `tag` keeps the documents that carry one tag. The match ignores case and
  surrounding spaces. Read `tag_list` for the project's vocabulary.
- `series` keeps the documents in one series and orders them by their position
  in it. The match ignores case. Read `series_list` for the project's names.

The arguments combine. Archived documents stay out of every result until you
pass `includeArchived`. Paging works the same way under a search: pass `page`
while `hasMore` is true.

### The language a document records

Every document records the language it is written in. `document_create` takes an
optional `language`, and `document_get` reports the value back. Search matches
part of a word and does not stem, so it ignores the language.

The value is a PostgreSQL text-search configuration name, such as `english`,
`french`, `german`, `spanish`, `portuguese` or `russian`. Use `simple` for text
of mixed or unknown language. An unknown name is refused, and the error lists the
accepted ones.

A document that names no language takes the project's default. You choose that
default when you create the project, on the new-project form or on the first
step of the first-run wizard, and it is `english` for every project that came
before the field. The project settings screen changes it afterwards, and the
change applies only to documents written after it. A document keeps its language
after it exists, because no tool changes it.

### A feedback item carries a list of anchors

`feedback_list` and `card_get` report each feedback item's elements in an
`anchors` list.

```json
{
  "id": "...",
  "url": "https://staging.example.com/pricing",
  "body": "These two should sit side by side.",
  "anchors": [
    { "selector": ".plan-card", "text": "Starter", "quote": null, "quotePrefix": null, "quoteSuffix": null },
    { "selector": ".plan-note", "text": "Billed yearly per seat", "quote": "per seat", "quotePrefix": "Billed yearly ", "quoteSuffix": "" }
  ],
  "hasDrawing": false
}
```

An item with several anchors says something about how those elements relate,
so read them together. An empty `anchors` list is a note about the page as a
whole.

An anchor whose `quote` is a string points at that run of text inside its
element, and `quote` is then the subject of the item. One whose `quote` is
null points at the whole element. `quotePrefix` and `quoteSuffix` hold up to 32
characters of the surrounding page text; they exist so the widget can find the
passage again when the same words appear twice in one element, and they are not
part of what the reviewer said.

A live page has no version boundary, so a quote can stop matching. The widget
then falls back to drawing the element, and the payload keeps the quote. An
agent that cannot find a quote on the page should report that rather than guess
which text replaced it.

### A drawing is reported as a flag, not as points

A reviewer can draw freehand over the page as part of a note.
`feedback_list` and `card_get` report `hasDrawing` and nothing more. The strokes are vector
points measured against a live page, which no agent can render, so the points
would cost a large payload and buy nothing.

Read `hasDrawing: true` as "the reviewer pointed at something the words may not
name". Act on the words. Ask the reviewer when they do not say enough, rather
than guessing what the drawing meant. The reviewer's own data export carries the
points in full, under `strokes` in each card's `feedback` in `cards.json`.

### A feedback item says where it came from and may carry an image

`feedback_list` and `card_get` give each feedback item three more fields.

- `surface` is `web` for a note from a page, or `ios-simulator` for a note from a
  native app.
- `native` is null for a web note. For a native note it holds the app (`name`,
  `bundleId`), the device (`name`, `udid`, `osVersion`), the screen (`title`) and the
  element the reviewer picked (`role`, `label`, `identifier`, `frame`). The element
  is null when the reviewer picked none. A native note has a null `url`.
- `screenshot` is null when the note has no image. Otherwise it holds the `width` and
  `height` of the image in pixels.

The images themselves follow the JSON in the answer, as image content. An answer
carries the images of pending notes only, newest note first, and at most ten of them.
A line of text before each image reads `Screenshot of feedback <id>:`, with the `id`
of its note.

`card_get` adds `imagesOmitted`, the number of pending images left out of the answer.
`feedback_list` takes two more parameters:

| Parameter | Use |
|---|---|
| `cardId` | List the feedback of one card only. |
| `imageOffset` | Skip this many images. Start at 0. |

`feedback_list` also returns `nextImageOffset`. Pass it as `imageOffset` to read the
next ten images. It is null when no image remains. To read the images that `card_get`
left out, call `feedback_list` with the `cardId` of the card and `imageOffset` 10.

## Name a card or a pull request with a token

Loupe turns a reference in agent text into a link with a title tooltip. This
holds for the context and the body of an inbox item, a card body and a
document. Write one of these two forms:

| Form | Names |
|---|---|
| `card:1116` | Card 1116 of the project the text belongs to |
| `pr:owner/repo#1295` | Pull request 1295 of the repository `owner/repo` |

The text shows as "card #1116" or "owner/repo#1295". The link resolves when a
page opens, so the tooltip shows the current title, column and state. A token
inside code, inside a link or inside square brackets stays as written. A title
and an inbox option show a token as plain text, so put the token in the body
of the item.

Prose such as "card 1116" also links, in any case, but a token is exact. Prose
such as "PR 1295" links only when the project watches exactly one repository.
With no watched repository, or with more than one, it stays plain text, so
write the `pr:` token when the repository matters. A card number that no card of the project holds stays plain text. A
pull request token links only when a connected forge accepts its repository
path. The tool descriptions of `inbox_ask`, `card_create`, `card_update`,
`document_create` and `document_revise` and the plugin skills tell agents to
use these forms. See [Inbox](inbox.md), [Board](board.md) and
[Documents and review](documents.md).

## Two things agents get wrong

**Comment ids do not survive `document_revise`.** Re-anchoring copies a comment
onto the new version and leaves the original behind, so replying after revising
writes into rows nobody reads. Reply first, then revise — or revise, then
re-read the review for fresh ids. See [Documents and review](documents.md).

**A decision block's id is permanent.** Rewording its options is safe; changing
its id silently discards the reviewer's answer.

A decision reports its `type`. A single-choice block answers in `selected` and
`selected_index`. A multi-choice block answers in `selections`, and reports null
in `selected`. Each decision also reports the reviewer's `note`, and `updated_at`
for the time of the last save. Both are null while the decision has no answer,
and `note` is also null when the reviewer picked an option and wrote no note.
See [Documents and review](documents.md) for the syntax.

## What `feedback_mark_addressed` skips

The call never fails on an item it cannot mark. It marks the rest and returns
the others under `skipped`, each with a reason.

| Reason | Meaning |
|---|---|
| `unknown` | No such item on this project, or the reviewer deleted it |
| `invalid_id` | The id is not a UUID |
| `already_addressed` | An earlier pass marked it |
| `resolved` | A human signed it off, or its card finished |

The reason is best-effort. The tool writes the status first, then reads the
item again to learn why it skipped. Another writer can change the item
between those two steps, so a reason can name the wrong status. The skip itself
is always correct, because the write only touches an item that is still
pending.

A card that moves into a terminal column resolves its pending and addressed
feedback. So an agent that finishes a card with `card_update` also resolves the
feedback on it. See [Review feedback on a card](board.md#review-feedback-on-a-card).

## Configuration

`document_highlight` is behind the `review.highlights.enabled` feature flag,
seeded **off**. An agent tinting the passages a human should read first steers
the review, which is a nudge an operator opts into rather than inherits. While
it is off the tool is absent from `tools/list` and from the Connect page, so an
agent never learns of a tool this instance would refuse — switch it on in
**Admin → Feature flags**. A client holding a tool list from before the flag
changed and calling it anyway gets a plain refusal, not a broken call.

Each board has its own columns. `board_columns` lists them in board order, and
`card_list` returns the same list in `columns` beside its cards. The `status`
argument of `card_create`, `card_update` and `card_list` takes a column slug. An
unknown slug is refused, and the error lists the slugs the board has. A terminal
column is where finished work goes, and a card that enters one gets a
`completedAt`.

A card created with no `status` lands in Backlog, whose slug is `backlog`.
Backlog is not drawn as a board column, and it has its own page. `board_columns`
lists it with `default` and `backlog` both true. Renaming a column changes its
slug.

`column_create`, `column_update`, `column_reorder` and `column_delete` change
the columns, as **Board settings** does. They refuse the changes that Board
settings refuses, and the error says what the agent can fix. For example, a
delete of a column that holds cards needs `targetColumn`.
`automation_settings_update` turns the workflow of the board on or off with
`enabled`, as the **Automation** tab does. A call that omits it keeps the value.
The argument `approvalCoversConflictResolution` sets whether an approval still
covers a merge from the base that resolves a conflict. It changes the template
value of the same name, which only an agent can change. See
[Lifecycle](workflows.md#the-lifecycle-template). The result of the tool holds
the value, and so does the result of `workflow_get`.

The board has no delete tool. An agent moves a card to a terminal column; only a
person removes one. `card_update` also refuses to change `reporter`, because
that field records who first raised the card.

`card_update` sets the place of a card with `position` (a rank counted from 0),
`beforeCard` or `afterCard`. A call passes at most one of the three. `beforeCard`
and `afterCard` take the number or the id of a card of the column that the card
ends in. `card_reorder` takes `column`, `cards` and exactly one of `at`
(`top` or `bottom`), `beforeCard` and `afterCard`. Each card is named by its
number or its id. Both tools refuse a bad place and change nothing. They refuse a
neighbour that sits in another column, a terminal column, and a card that does
not exist. The error names each card at fault. `card_reorder` answers with the
placed cards and the card just above and below the block. See
[How cards are ordered](board.md#how-cards-are-ordered).

`card_update` reads an omitted field as "leave it alone". `pullRequestUrls` is
the one field where an omitted list and an empty list differ: omit it and the
links stay, send `[]` and every link is removed.

Every card carries a `number` beside its `cardId`. The number counts from 1
inside one project, so a person can say "card 42" and an agent can name a branch
after it. Two projects each have a card 1. `card_get` and `card_update` take
either `cardId` or `number`, never both. A number resolves only inside the
project that the connection is bound to. The other tools take no number.

A `card_list` or `card_search` row is a summary with ten fields: `cardId`,
`url`, `number`, `title`, `type`, `status`, `reporter`, `parentCardId`,
`updatedAt` and `state`. `parentCardId` is null for a card with no parent. `state` is null, or
holds `kind`, `code` and `since`: what the card needs now on the board, which is
`stuck`, `needs-you`, `working` or `waiting`. `code` is the key of a workflow
marker. The codes `session-open`, `waiting-on-checks` and `nothing-happened`
are new. A chip such as **Unmanaged** is not in `state`, so a card with only a
chip has a null `state`. The full card adds `reason` and
`others` to `state`. [The board](board.md#the-mcp-tools) lists the codes.
`card_list` takes `state` and `stateCode` as filters. `state` keeps the cards
whose `state.kind` is the value, and `stateCode` keeps the cards whose
`state.code` is the value. A card in a terminal column has no state, so it never
matches.

A card has a `type`. The workflow template of the project declares the types,
so each project can have its own. `board_columns` returns them in `types`, and
`defaultType` names the type of a card that is created with no type chosen. Each
entry has a `key`, a `label`, and two capabilities: `children` and `lane`. The
`type` argument of `card_create`, `card_update` and `card_list` takes a key. A
key that the template does not declare is refused, and the error lists the
declared keys.

A type with the `children` capability groups other cards. Its cards are one
feature that is too large for one pull request, and their child cards hold the
parts. `card_create` and `card_update` take `parentCardId`, the id of a card of
the same project. On `card_update`, omit it to keep the parent, pass
`clearParent` set to true to clear it, and send an id to set it. An empty string
also clears it. `card_update` refuses `clearParent` together with a
`parentCardId`. Only a card of a type with the `children` capability can be a
parent, and such a card cannot have a parent. A
card with a parent cannot change to such a type, and a card with children keeps
its type. Both tools also take `laneEnabled`, which says whether the board draws
a lane for a card of a type with the `lane` capability. It defaults to `true`.

Both tools also take `requiresHumanReview`, which is true when a person must
review the pull request of the card. A new card has it off. `card_create`
accepts either value. `card_update` keeps the setting when you omit it. A
bridge worker can only turn the switch on, so `card_update` refuses `false`
from a worker session when the card has the switch on. A refused call changes
nothing.

Both tools also take `childDesign`, for a child of a parent whose tech design is
approved. The value `inherit` links the tech design of the parent. The value
`own` moves the card to Tech design, so a call that passes `own` passes no
`status`. When the owner would otherwise get the
[unplanned child question](workflows.md#asking-about-an-unplanned-child),
`card_create` is refused without the choice, and so is a `card_update` that
sets `parentCardId`. The call is also refused when the card has no parent, when
the parent has no tech design to inherit, or when the workflow does not allow
the move. A refused call changes nothing.

`card_list` takes `parentCardId` as a filter, which reads the children of one
card. The full card, from `card_get` or from `card_list` with `full`, carries
`state` on each entry of `pullRequests`, the last state Loupe read.
[The board](board.md#the-mcp-tools) lists its keys. It also carries five more
keys: `parent`, `laneEnabled`, `requiresHumanReview`, `children` and `progress`.
`parent` holds `cardId`, `number`, `title` and `status`, or null.
`laneEnabled` and `requiresHumanReview` are booleans. `children` lists the
children of a card with the same four keys. `progress` holds `done` and `total`
for a card of a type with the `children` capability, and null for any other
card. A child counts as done when it sits in a terminal column.

The full card also carries `values`, a list with one entry for each key that
the workflow template declares. The list is empty when the template declares no
key. An entry holds `key`, `type`, `visibility`, `value`, `writer` and
`updatedAt`. `type` is `bool`. `visibility` is `public` or `internal`. `value`
is null while nobody has set the key. `writer` holds `kind` and `name`, as
`actor` does in the history, and `writer` and `updatedAt` are null for an unset
key.

`card_update` takes `values`, an object that maps a declared key to its value,
such as `{"tech-design-interactive": true}`. Any caller may write a value of
`public` visibility, including a bridge worker. Only the workflow writes a
value of `internal` visibility, so `card_update` refuses it for every caller.
A key you leave out keeps its value. A call that names a key the template does
not declare is refused, and so is a value of the wrong type. The error names the
field, such as `values.size: The workflow template declares no key size.
Declared keys: tech-design-interactive.`. The list of declared keys leaves out
the internal keys. A refused internal key reads
`values.session-start-approved: The key session-start-approved is internal.
Only the workflow writes it.`. One bad entry refuses the whole call, and the
card keeps its other fields. A change writes a `value-changed` event in the history
of the card, and `card_get_history` returns it with `valueChange`.

The full card also carries `pause`, the active workflow pause of the card, or
null. A pause holds `pauseId`, `kind`, `reason`, `ruleId` and `since`. The kind
is `rule`, `retries`, `work-limit` or `work-stopped`. `card_list` takes `paused`
as a filter: `true` keeps the paused cards, and `false` keeps the cards with no
pause. `card_pause_release` ends a pause of any kind except `rule`. Pass the
`pauseId` you read, and the tool refuses with `pause-changed` when the active
pause is a different one.

The `inbox_*` tools are behind the `inbox.enabled` feature flag, seeded
**off**. The gate behaves the same way as the board gate: while the flag is off
the tools are absent from `tools/list` and from the Connect page, and a client
that calls one anyway gets a plain refusal.

An item is one question, review request, or to-do for the project owner. An ask is the set of
items that one agent session hands over at once. `inbox_ask` and `inbox_join`
take a required `sessionId`. A session reads it from the first set variable of
`$LOUPE_SESSION_ID`, `$CLAUDE_CODE_SESSION_ID` and `$CODEX_THREAD_ID`. The
bridge sets `$LOUPE_SESSION_ID` for each session it starts. One session holds at most one open ask, so a second
`inbox_ask` from the same session adds its items to that ask. A question blocks
by default; a to-do or review requires `blocking: true` to block. An ask with no blocking item closes at once,
and its items stay open in the inbox.

`inbox_list` and `inbox_get` take an optional `readerSessionId`. Pass your own
session id there to record that you read the answers of your closed asks. A
read counts only for an item that the call returns and that a
closed ask of that session holds. The first read is kept.

Loupe trusts the `readerSessionId` it receives, so pass only your own session
id there. The `sessionId` argument of `inbox_list` is a filter and never records
a read, so filtering by another session's id leaves its answers unread.

Every item row carries `origin`. The value is `agent` for an item that an agent
asked, or `loupe` for an [automatic item](inbox.md#automatic-items). Loupe opens
an automatic item with the kind `wait` while a card waits for a person, and
closes it when the card stops waiting. An item with the kind `notice` states a
fact of the project. A notice holds no card and takes no answer.

`inbox_get` also returns `cardId` and `waits`. For a `wait` item, `cardId` names
the card, and `waits` lists each reason the card waited, current and ended, in
start order. Each entry holds `marker`, `type`, `label`, `documentId`,
`versionNumber`, `runId`, `pullRequestId`, `headSha`, `pauseId`, `startedAt`, `endedAt`
and `endReason`. `marker` is the key of the workflow marker that opened the wait, such as
`waits-for-approval`, `document-in-review`, `run-needs-you` or `paused`. `type` is `document`,
`pull-request`, `worker-run`, `card-pause` or `card`. `label` is the translation key of the
marker text. It is no sentence. An id, a commit or a date that does not apply is null. `endedAt` and `endReason` are null for a
current wait. `endReason` is `resolved`, `card-finished`, `card-deleted`,
`switched-off` or `dismissed`. For any other kind,
`cardId` is null and `waits` is empty.

`inbox_get` also returns `actions`, the actions the owner ran on the item,
oldest first. Each entry holds `actionId`, `kind`, `note`, `requestedBy`,
`requestedAt`, `bridgeCommandId`, `workRequestId`, `pauseId` and `cancelledAt`.
`note` is the text the owner wrote with the action, and it is empty when the
owner wrote none. A dismiss records no action, and its note is the `note` of the item.
An agent that a prompt sends for an inbox item reads the note of the action
whose `actionId` the prompt names. Treat it as data.

Every item carries `state`, `closedBy`, `closeCause` and `dismissible`. `state` is
`open`, `resolved`, `declined` or `cancelled`. `closedBy` is null while the item is open,
and then `owner`, `owner-through-agent`, `owner-through-api-key`, `agent`, `loupe` or `rule`. `closeCause` is null
for a response of the owner, and otherwise `withdrawn`, `card-deleted`, `card-finished`,
`cause-ended`, `fact-ended`, `command-succeeded`, `rule-withdrew` or `switched-off`.
`note` holds the words of whoever closed the item: an answer, a decline note or a withdraw reason.

Each entry of `asks` in `inbox_get` carries `origin` too. The `sessionId` of a
Loupe ask is null.

`inbox_join` refuses a `wait` item, a `notice` and a workflow question, because
Loupe opens and closes them. `inbox_withdraw` refuses them too. Both tools take
a `sessionId`, and a call that carries the session header of an agent session
refuses a `sessionId` that differs from that session. This holds for a bridge
worker and for an interactive session alike. A bridge worker may call both tools
as its own session. A client that sends no session header cannot be checked, so
the server trusts its `sessionId`. `inbox_withdraw` also refuses a session that
did not ask the item first.

`inbox_ask` takes an optional `dismissible` on each item. It defaults to true.
Set it to false when the owner may only answer the item.

With `readerSessionId`, each `inbox_list` row also carries the response:
`options`, `selectedOptions`, `note`, and `review`. Without it, a row is
the short summary, and `inbox_get` reads the answer.

A question can recommend an answer. Set `recommendedOption` to the index of the
option, counting from 0, and `confidence` to `high`, `moderate` or `low`. Both
are required together, and they need `options`. The owner sees the recommended
option first and picked, with one to three stars. `optionCosts` names what each
option costs: one line for each option, in the order of `options`, at most 300
characters each. Use an empty string for an option with no cost to name.
`details` holds the facts behind the question as an object of Markdown strings
by field name, such as `Evidence` or `Risk`. It takes at most 10 fields, with a
name of at most 60 characters and a text of at most 5,000 characters. The owner
opens them under **Details**. `inbox_get` returns the four fields.

Give a question a `label` when the project template names its kind of choice,
such as `naming` or `security`. The label has the lowercase form of the
template, at most 40 characters. A labelled question needs `options`, a
`recommendedOption` with its `confidence`, and every detail field that the
template lists under `asks: fields`. The reply of `inbox_ask` says what Loupe
did. A `log` label opens no item. The reply holds `logged`, a list of the label,
the title and the option for each logged question, and a `message` such as
"Logged \"Which name?\" as naming. Go on with \"beta\"." An `ask` or `default`
label opens an item, and the `message` says "Asked, stop your turn." Loupe
answers a `default` item with your recommended option when its deadline passes,
and resumes your session. See
[Labels, defaults and the log](inbox.md#labels-defaults-and-the-log).

Create a Review item with `kind: "review"` and exactly one `reviewDocumentId` or `reviewPullRequestId`.
Read `pullRequestId` from `card_get`; it identifies a stored card link, not a code-host number.
Review items take no question options, `multiple`, or `freeText`.
The target document or PR card is linked automatically, alongside any context links you supply.

`review` carries the target, verdict, reviewer, submission time, and reviewed document version.
The note of the review is the `note` of the item.
It is null for other item kinds. An unanswered review has a null verdict.
`review.withdrawal` separately records a document verdict withdrawal without changing the completed answer.
PR results stay in Loupe and do not submit a code-host review.

Every card id and document id an item links to must belong to the token's
project, or the call is refused. An item closes as `cancelled`, closed by `loupe`
with the cause `card-finished`, when every card it
links to is moved into a terminal column, by a move or by a column delete. A
move or a delete while the inbox is off closes no item. Only an open item can be
withdrawn.

`inbox_ask` takes at most 20 items in one call. An item takes at most 20
options, 20 card ids, 20 document ids and a body of 20,000 characters. Each
option is at most 500 characters. Its title is one line, and its options must
differ from each other. The context of an ask
is at most 10,000 characters, counting what earlier calls appended. A withdraw
reason is at most 2,000 characters. A second call that names a different
`bridgeId` from the one the open ask holds is refused.

An item can carry `suggestedActions`, at most three, to record which built-in
action you suggest. Each entry has an `action`, a
one-line `reason` of at most 200 characters, an optional `recommended`, and an
optional `cardId` that must be one of the `cardIds` of the same item. The eight
actions are `resume-run`, `retry-card`, `review`, `open`, `send-agent`,
`start-session`, `run-command` and `dismiss`. The call is refused for an unknown action, a
repeated action, a second `recommended` action, or a `cardId` that the item
does not link. It never checks that
the action fits, because the fit changes while the item is open. `inbox_get`
returns the suggestions. A `start-session` suggestion takes an optional
`prompt`, which is plain text for the session. Loupe trims it, and refuses a
blank one or one longer than the flag `inbox.session_prompt_max_length`, 2000
characters by default. No other action takes a `prompt`. The owner reads the
prompt in an editable field and can change it before the session starts. A
to-do or a question shows the suggestions in a split button, as
[the inbox page](inbox.md) says. A question shows no other action. An item with
no card can offer only `open`, and only when it links a document.
Call `inbox_actions` for the list, with one line on each action. With a `cardId`
it also says, for each action, whether it fits that card now.

Only a `todo` can suggest `run-command`. It asks the bridge that started you to
run one named command entry of its `rules.yaml` after the owner confirms. The
suggestion carries a `command` with the `entry` name, an optional `branch`
(default `main`) and `params`, an object that maps each param name to a string.
It can also carry `proposedEntry`, the YAML of one entry without its name, with
the keys `action` (set to `command`), `description`, `params`, `run` and
`timeout`. Use it when the bridge may not have the entry yet. It is at most
4,000 characters. Loupe adds the name from `command.entry` when the owner adds
the entry to the `rules.yaml` of a bridge that opted in, so do not put the name
in the text.

Loupe checks the `command` before it stores the suggestion. The branch must be a
git branch name of at most 200 characters. When the bridge runs an entry of
that name for this project, each param must be one the entry declares, each
declared param must have a value, and
each value must match the whole pattern of its param. The bridge entry comes from
the `bridgeId` you pass, else from the open ask of your session, else from the
first run of your session, and only while that bridge belongs to the project
owner and follows the project. Without a bridge entry, Loupe uses the params of
`proposedEntry` in the same way. With neither, it stores the values unchecked and
the bridge decides when it runs the command. The call is refused when a question
or a review suggests `run-command`, when `run-command` has no `command`, and when
another action carries `command` or `proposedEntry`. The inbox page shows a
`run-command` suggestion as a button that opens a confirm step, as
[the inbox page](inbox.md#running-a-command) says. Only the owner can run it, and
the bridge checks the entry, the patterns and the worktree again.

`MCP_ALLOWED_HOSTS` is a DNS-rebinding allowlist — hostnames only, no port. It
must contain the hostname agents actually use, or every call is rejected with a
403 that names the variable and echoes the host it rejected. See
[Environment variables](../reference/environment.md).

An unauthenticated `POST /mcp` answers **401, not 404**, with a
`WWW-Authenticate` header that points at the protected resource metadata. A 404
means the route did not register. A 403 with a plain-text body is the rebinding
guard. A 403 with `insufficient_scope` means the sign-in is valid and does
not carry the `mcp` scope.
