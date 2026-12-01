---
title: "CLI commands"
description: "The commands of the loupe binary: setups, init, project link, the commands that read and change projects, cards, documents, feedback and artifacts through the public API, bridge run and stop, status, credential and agent-account."
---

The `loupe` binary runs on your machine. [Installing the CLI](../getting-started/cli.md)
says how to install it. [`cli/README.md`](../../cli/README.md) holds the full
detail of every command, and this page lists the ones you use most.

## Setups: `-c` and `LOUPE_CONFIG`

A setup is the folder that holds one login and everything that depends on it.
By default it is the `loupe` folder in your OS config directory. A second setup
lets you sign in to another Loupe instance, such as a preview, and keep your
real login and bridge as they are.

Every command takes the persistent flag `-c <folder>` or `--config <folder>`. The
variable `LOUPE_CONFIG` names a folder in the same way. The flag wins when you set
both. A relative path and a leading `~` become an absolute path.

```bash
loupe -c ~/loupe-preview login
loupe -c ~/loupe-preview init --project <uuid>
LOUPE_CONFIG=~/loupe-preview loupe status
```

The setup folder holds these files and folders:

- `config.json`, the login
- `rules.yaml`, the rule file
- `bridge.log`, the log of the bridge, and its dated files such as `bridge.2026-10-29.log`
- `bridge-<hash>.state.json`, one file for each bridge, which names its log
- `runs` and `worktrees`, the files of the workers
- `projects.json`, the project links of the setup
- `tmp`, the temporary files of the setup, with mode 0700

The CLI writes `LOUPE_CONFIG` into its own environment. The bridge, its workers,
`loupe mcp` and the Live review panel inherit it, so they use the same setup.
A command with neither the flag nor the variable uses the default setup, and
nothing changes for it.

A setup other than the default writes nothing outside its folder. It keeps its
temporary files in `tmp`, and it leaves the keychain alone.

A bridge listens on a Unix socket in the setup folder, at
`bridge-<hash>.sock`. The path must be shorter than 104 bytes, the limit on
macOS. The folder path can have about 78 characters. A longer path makes the bridge
refuse to start with the message `use a shorter setup folder than <folder>`.

A second bridge needs its own clone of the repository. Two bridges that read one
clone can name the same `card-<n>-...` branch, and Git refuses to check out one
branch in two worktrees.

### Project links in a setup

`loupe init` and `loupe project link` in a second setup write the link into
`projects.json` in the setup folder. They never read or write `.loupe.yaml`.
A link covers the whole Git repository. The key is the absolute path of
`git rev-parse --git-common-dir`, so every subfolder and every worktree of one
checkout finds the link. A folder outside Git is its own key.
`loupe mcp`, `loupe status` and `loupe artifact` read the link first, and use
`.loupe.yaml` only when the setup links no project. A `projects.json` that
fails to read stops them at start. When it breaks later, they keep the last
project of the link.

`loupe mcp`, `loupe status` and `loupe artifact` read the link of the setup first.
They use `.loupe.yaml` when the setup has no link. `loupe init` and
`loupe project link` do not use `.loupe.yaml` at all.

In a second setup, `loupe init` skips every step that writes a shared file. It
prints `skipped, a second setup leaves shared files alone` for the plugin, the
Codex and the Playwright steps. It writes no `.loupe/lifecycle.md`, no
`.mcp.json` and no Claude Code declaration. The rule file goes to `rules.yaml` in
the setup folder, and the bridge that starts is the bridge of the setup.

When the setup links the folder to a project, and you pass another `--project`,
the command stops:

```text
the setup <folder> links this folder to <project>: pass --force to replace the link, or leave out --project
```

`--force` replaces the link. `loupe project link` stops in the same way, with
`the setup <folder> links this folder to project <id> already: pass --force to replace the link`.

### Built setups

A setup is built when it holds `bin/loupe` or `build.json`. People who work on
Loupe build one with `just cli-setup <folder>`;
[`cli/README.md`](../../cli/README.md#setups-and-builds) gives the recipe.

A run in a built setup uses only the build that the recipe checked. Before it
handles any flag, `--help` and `--version` included, the CLI compares the size and
the SHA-256 of `bin/loupe` with `build.json`. It also checks that you own the
file and that no other user can write it. The CLI hands the run to
`bin/loupe` when another file runs. When a check fails, the command stops:

```text
<folder>/bin/loupe is not the build that just cli-setup checked; run just cli-setup <folder>
```

A setup that holds `build.json` and no `bin/loupe` stops too. It never falls back to the
shared binary.

The bridge and its workers run a pinned copy of the checked build, in
`tmp/pin/<sha256>/` in the setup folder. A rebuild reaches a running bridge only after you
stop it and start it again. A pin is hashed before reuse and before it runs. A changed pin is
copied again, and a run from a changed pin hands over to `bin/loupe`. A bridge start removes the pins of other builds that no run used
for seven days.

### Updates in a setup

A setup other than the default never replaces a binary.

- In a built setup, `loupe -c <folder> update` stops. The message names the
  checkout and the commit, and says to run `just cli-setup <folder>`. The bridge
  of the setup runs no update check and reports a build.
- In a setup that runs the shared binary, `loupe -c <folder> update` installs only the
  panel copy of the running version and the newest skill packages into the setup. It prints that the binary
  updates from the default setup. It asks no running bridge, and it runs for a
  Homebrew binary too. The bridge runs no CLI update check and reports that updates
  are off. With `autoUpdate: true`, it still updates the skill packages of the setup
  every hour. A release of the shared binary outside the server range
  [drains](../extending/cli-bridge.md#draining). To replace that binary, run
  `LOUPE_CONFIG= loupe update`, then start the bridge again.

## `loupe init`

Sets Loupe up for the repository you stand in. Run it once after you install
the CLI, and run it again to repair the setup. Each step skips itself when it is
done, so a second run changes nothing.

The steps, in order:

1. Check the folder, as the next section says.
2. Sign in, when you are not signed in.
3. Choose the project.
4. Link the repository, as `loupe project link` does.
5. Install the Loupe plugins that the project needs in Claude Code, or declare `loupe mcp` to Codex.
6. Write the rule file.
7. Ask whether to turn on automatic updates.
8. Confirm the work entries that the repository commits, as [The entries step](#the-entries-step) says.
9. Start the bridge in the background. A bridge that runs already reloads when the rule file or a confirmed copy changed.
10. Install the Playwright browser, when the repository uses Playwright.
11. Start an agent that looks for blockers, when the workflow of the project needs a profile and `.loupe/lifecycle.md` is missing.
12. Offer to start discovery, when onboarding is ready.
13. Report what remains, and print the project link. When the Loupe GitHub App does not cover the repository of the `origin` remote, or its state is unknown, the install link comes first. When the App reaches that repository and no project holds it, the line reads `Shared with Loupe, not in this project.` and the link opens the repository picker with that repository ticked. That state needs CLI 2.6.0 and a server that has the lookup route. An older server shows the install link as before. This step also reports the bridge check of the project, as [the last lines](#the-bridge-check-in-the-last-lines) say.

From the moment `loupe init` knows the project, it keeps an init run open on that project. While the run is open, the inbox opens no merge question and no notice about the repository, and it closes none that was open before. `loupe init` renews the run every minute and closes it when it ends, also on Ctrl-C. When `loupe init` ends with no error, the close also marks the init of the project as finished. A Ctrl-C or an error exit does not mark it. A run that stays quiet for five minutes closes by itself. When the server cannot hold the run, init prints `This Loupe server cannot hold the onboarding inbox items. They may appear while init runs.` and goes on. The hold and the finished mark need CLI 2.7.0 and a server that has the init run.

Before the profile step, when the App is missing, init asks `Install the Loupe GitHub App on <owner/name> now? [Y/n]`. This covers the three states of step 13: no install, a repository the App does not cover, and a repository the App reaches that no project holds. On yes, init opens the install link in your browser and prints it. It then shows `Waiting for the install… Press Enter to stop waiting.` and checks the project every 3 seconds. When the repository is in the project, init waits up to 60 seconds more for Loupe to read its rules, and goes on. Enter or Ctrl-C ends the wait. On Windows only Ctrl-C works, and the prompt says `Press Ctrl-C to stop waiting.` After the install, the browser shows a page that sends you back to the terminal. Opening the link needs `open` on macOS, `xdg-open` on Linux, or the default browser on Windows. With no terminal, init asks nothing and does not wait. The wait needs CLI 2.7.0.

When you confirm at least one change in the profile step, the agent puts all of them in one pull request from the branch `loupe/init`, titled `Set up Loupe`. Its body lists every change and ends with a fixed line that depends on whether the pull request holds the merge setting. The agent then asks `Merge the init pull request now? [Y/n]`, and merges with the first method the repository allows. When the pull request holds a valid merge setting, that setting counts once it merges, and while it is open the inbox does not ask the merge question again. A pull request with no merge setting does not stop the question. When you already answered the merge question in the inbox and Loupe opened its pull request, the agent skips the question, prints the link to merge, and keeps the merge setting out of the init pull request. When that pull request was closed without a merge, the agent says so and asks the question as usual. When the agent cannot read the state of that pull request, it says so, asks no merge question and adds no merge setting. Run init again when GitHub is reachable. A rerun adds new commits to the open pull request. Without `gh`, the agent pushes the branch and prints the link that opens the pull request. This needs CLI 2.7.0 and the `loupe-lifecycle` plugin that ships with it.

Each step prints one short line: a mark (`✓` done, `✗` failed, `·` skipped), the name of the step in one fixed-width column, and a short result. Paths under your home folder show as `~/…`. Steps that were set up already fold into one dimmed line, `· Already set up: sign in, MCP server, …`, after the last step. Colour appears only when the output is a terminal and `NO_COLOR` is unset. A pipe gets the same layout with no escape codes.

Before step 11, `loupe init` draws one table of the accounts in the rule file: account, agent and state. A failing account shows its reason in the state column and its fix on a line below the table. A failing account does not stop the agent.

Step 12 asks `Start discovery now? It runs a worker that checks the repository and lists what remains.` It asks only when all of these hold:

- The profile is complete, or the workflow needs none.
- No account that a work entry of this project uses fails for this project.
- `.loupe.yaml` and the profile are committed and pushed, because a worker reads only what the remote holds.
- No discovery run started yet, or the blocker agent ran in this `loupe init`, so a new report replaces one that predates it.

On a yes, `loupe init` starts discovery and prints `Discovery started: <link of the Workshop page>`. The run creates no card. The list of what remains arrives some minutes later, in the report, and the discovery row of the Workshop opens it. On a no, or with no terminal, nothing starts, and the last lines say `Start discovery with `loupe discovery start` when you are ready.` When a condition fails, nothing is asked. The last lines name what remains and say `Run `loupe init` again when these are done. It then offers to start discovery.`

The last lines come after step 12, and they name only the steps that remain, such as fixing an account, finishing the profile, pushing the two files and restarting Claude Code. They also hold the [bridge check of the project](#the-bridge-check-in-the-last-lines). They end with the link to the project page. `loupe init` exits with an error when an account that a work entry of this project uses fails for this project. A failure in another project does not change the exit status.

This ending needs the next release of the CLI after v2.1.0, and a Loupe instance that has the discovery route.

| Flag | Purpose |
|---|---|
| `--project` | The project, by id or slug, instead of a choice from a list |
| `--name` | Create a project with this name and link the repository to it. It cannot go with `--project`. A linked project needs `--force` |
| `--domain` | The domain of the new project. It needs `--name` |
| `--origin` | An allowed origin of the new project for the site-review widget. Repeat it for more. It needs `--name` |
| `--folder` | `root` or `current`. The folder to set up when you run `loupe init` below the root of the git repository. It skips the question |
| `--repoint` | Point the `projects` entry of the rule file at this folder, when it maps another directory. It skips the question |
| `--url` | The Loupe instance to sign in to. Else `LOUPE_URL`, else `https://app.loupe.ac` |
| `--allow-http` | Allow a plain `http://` address to a host that is not this machine, as [Plain HTTP](#plain-http) says |
| `--rules` | Read and write this rule file instead of the one in your config directory |
| `--reset` | Write the first-run rules again, and keep the `projects` map |
| `--agent` | The agent that writes the profile: `claude` or `codex`. With both installed and a terminal, `loupe init` asks once |
| `--verbose` | Print one line for each step, `<Step>: <state>, <reason>.`, with the full reason and no mark. Scripts read this form |
| `--review-profile` | Start the blocker agent also when `.loupe/lifecycle.md` exists |
| `--force`, `--mcp`, `--no-mcp`, `--mcp-json` | Work as they do for `loupe project link` |

The project list always shows when your login covers a project, also when it covers one. Its last row creates a new project. With no terminal, `loupe init` prints the list and stops. Pass `--project <slug>` to use a project, or `--name "<name>"` to create one.

### The entries step

Step 8 runs the flow of [`loupe bridge entries confirm`](#loupe-bridge-entries-confirm) for this project. It needs the next release of the CLI after v2.10.2.

It fetches the default branch of origin, shows each entry of `.loupe/bridge.yaml` and each change against the confirmed copy, and asks `Run these entries for <slug>? [y/N]`. The default is no, and `loupe init` has no `--yes`. The entries show with their full paths. With nothing to confirm, the step asks nothing. A yes stores the copy, or removes it when the file is gone. A running bridge then reloads in step 9.

The step asks only when stdin and the output are terminals. Else it shows the entries and confirms nothing. On macOS and Linux, it drops what you typed before the question.

Unlike `confirm`, the step never changes `origin/HEAD`. The [state check](../extending/cli-bridge.md#the-state-of-a-repository-file) then reads the branch from the record of the fetch. So when the step cannot write that record, it confirms nothing and keeps the old record.

The step never stops `loupe init`. It does not change the exit status, and it does not stop discovery. These lines can go into the list of what remains:

- With no terminal, or without a yes, a line that gives the command that confirms the change.
- After a failure, a line that gives the command that confirms the entries. A failed fetch is such a failure, also when the project shows no sign of a `.loupe/bridge.yaml`.
- A confirmed copy that the running bridge drops, also on a later run. The running bridge checks the copy itself, so its answer can differ from the check of `loupe init`. The line gives the reason that the bridge reports.

When the rule file cannot be read, the step adds no line. When the confirmed copy fails its check, the [bridge check](#the-bridge-check-in-the-last-lines) names the command. The step then adds no second line after a failure. It also adds no line for a dropped copy then, or after a failed start or reload of the bridge.

### The bridge check in the last lines

`loupe init` reads the rule file again at the end and checks the entries of this project. It uses the checks of [`loupe bridge check`](#loupe-bridge-check). When the rule file does not load, it adds no line, because the account check reports that. These items go into the list of what remains:

- A command whose program is missing. The line names the rule file and the project folder. It also names the entry (shared or of the project), the work kind, the field and the command. A relative path with a slash must exist in the project folder. An absolute path must exist. A name with no slash must be on your `PATH`. A program that holds a placeholder or `~` is not checked.
- A work kind that another project lists and this project does not, when `appPrompts` is off. Add a work entry for it, because a request of that kind for this project is skipped.
- Each other [warning of the rule file](#loupe-bridge-check) about this project, such as one about an experiment. A warning about another project does not show.

When a work kind that the rule file lists runs the app prompt for this project, one line that starts with `Note:` follows the list. It names each such kind, and that app prompt runs no `before` command. A kind that the rule file does not list at all gets no mention. The line also names the setup scripts that the repository holds. A setup script is a file in `bin`, `bin/worktrees` or `scripts` of the project folder whose name holds `setup`.

These lines do not stop discovery, and they do not change the exit status. They need the next release of the CLI after v2.10.2.

### The folder question

A bridge worker starts at the root of a copy of the repository. It finds the project file and the repository profile only at the root. So `loupe init` checks the folder first, before it writes anything.

- At the root, or outside a git repository, the step prints `Folder: skipped` and goes on.
- Below the root, on a terminal, it lists the root as choice 1, the default, and the current folder as choice 2. Choice 2 prints a warning that a worker cannot find that setup.
- `--folder root` runs every later step at the root, as if you ran `loupe init` there. A relative `--rules` path then resolves against the root. `--folder current` sets up the current folder and prints the warning.
- With no terminal and no `--folder`, the command stops before it writes anything. The error names the root and the flag.

### Two questions that replace an error

On a terminal, `loupe init` asks instead of stopping in two cases. With no terminal, it keeps the error.

- A `projects` entry of the rule file maps this project to another directory. The question is `projects.<slug> maps <old>. Point it at <folder>? [Y/n]`. A yes changes only that `dir`. A no stops the command. With no terminal, `--repoint` gives the yes. A bridge that runs reloads the rule file. A running worker keeps its folder. A queued run takes the new folder. A later teardown of a card worktree fails when the new folder is a clone other than the old one.
- A project name is taken, from `--name` or from the create row. When your login lists that project, the question is `You already have a project named <name>. Use it? [Y/n]`. A yes uses it. A no asks for another name. `--domain` and `--origin` apply to a new project only. With no terminal, `--name` stops with `pass --project <slug>`.

These flags and questions are in the CLI releases after 2.0.2.

[`loupe init`](../../cli/README.md#loupe-init) gives each step in full.

## `loupe discovery start`

Starts a discovery run for the project. A worker checks the repository against the profile and lists what remains before each kind of work can run. The command prints `Discovery started: <link of the Workshop page>`. The discovery row of that page opens the report when the worker has written it. It needs the next release of the CLI after v2.1.0. The run creates no card. Each CLI release that has the command works with a server that starts runs with no card, so the server asks for no newer CLI.

The bridge that runs the work is a separate matter. It takes discovery with `appPrompts: true`, or with `work:` entries that set [`subject: discovery`](../extending/cli-bridge.md#work-requests).

Before the call, the command checks the gate of `loupe init`, in the current folder: the profile is complete, the rule file of the bridge reads, no account that a work entry of the project uses fails for the project, and `.loupe.yaml` and the profile are pushed. It does not check whether a run started before. When the gate fails, it lists what remains and exits with status 1. The gate needs a stored login.

| Flag | Purpose |
|---|---|
| `--project` | The project, by id or slug, else `LOUPE_PROJECT`, the project link or `.loupe.yaml` |
| `--force` | Start without the gate. `LOUPE_API_KEY` serves with this flag |

## `loupe project link`

Writes `.loupe.yaml`, the file that names the Loupe project of a repository, and
checks how Claude Code starts the `loupe` MCP server. This command replaces the
old `loupe init`.

| Flag | Purpose |
|---|---|
| `--project` | The project id to write, instead of a choice from a list |
| `--force` | Set the project in an existing `.loupe.yaml`. The command keeps every other key and comment, and refuses a file that it cannot read |
| `--mcp` | Declare `loupe mcp` to Claude Code without asking |
| `--no-mcp` | Leave the MCP server alone without asking |
| `--mcp-json` | Write `.mcp.json` instead, to commit the server to the repository |

## `loupe project list`

Lists the projects that your login covers. Each row gives the id, the slug and
the name of one project. Give the id to `loupe init --project <id>` or to
`loupe project link --project <id>`.

```text
  ID                                    SLUG  NAME
* 01a0c0d9-905c-7922-a586-ccc8ce043704  dev   Dev Project
  01a0c0e1-1111-7922-a586-ccc8ce043705  -     Beta

* marks the project that .loupe.yaml names.
```

A star marks the project of the current directory on a terminal. In a setup other than the
default, the link of the setup names that project first, then `.loupe.yaml`. A
dash shows a project with no slug. When your login covers no project, the
command says so and exits with status 0.

The command reads the public API, so it takes the shared flags of
[the public API commands](#commands-for-the-public-api): `--format`, `--fields`,
`--limit`, `--cursor`, `--sort` and `--retry`. In a pipe, tsv holds no star.
`LOUPE_API_KEY` works here too. The next section covers the other
`loupe project` commands, `get`, `create` and `update`.

## Commands for the public API

The commands below call the [public API](api/index.md). Each one matches one
operation, and a test in CI fails when an operation has no command. A person
types them at a terminal, and a script or an agent runs them with an API key.

These commands are in beta, as the public API is. A command, a flag, a field
set or an exit code can change in a minor release until the beta ends. The
changelog names each change. `--help` on each group says "beta". After the
beta, no rename or removal comes without a new major version of the CLI.

The commands need a CLI release that holds them, and a Loupe server that has
the public API, the `fields` parameter and the `url` field. Run
`loupe card get --help` to see whether your CLI has them. A plugin and the CLI
update separately, so update both.

### Sign in and instance

A public command reads its credential in this order:

1. `LOUPE_API_KEY`, an [API key](../using/api-keys.md). The CLI never stores it.
   `LOUPE_URL` names the instance, else `https://app.loupe.ac`. A command with
   a key touches no config file.
2. The login of `loupe login`. A login from before the public API existed needs
   a new `loupe login`.

`loupe bridge`, `loupe mcp` and the other bridge commands ignore
`LOUPE_API_KEY` and use the login, because a key cannot reach a bridge route.

Inside a bridge worker, `LOUPE_RUN_TOKEN` wins over both. The bridge sets it,
with `LOUPE_URL` and `LOUPE_PROJECT`, and the CLI then reads no file of the
login folder. See [Run credential](../extending/cli-bridge.md#run-credential).

### Project

A command that needs a project finds it in this order:

1. `--project`, by id or slug
2. `LOUPE_PROJECT`
3. The project link of the setup, then `.loupe.yaml`
4. The one project that the credential reaches

When several projects are possible and none is named, the command exits 2 and
names the ways to choose. It never guesses.

### Groups

| Command | Operations |
|---|---|
| `loupe project` | `list`, `get`, `create`, `update`, and `link` from above |
| `loupe column` | `list`, `get`, `create`, `update`, `delete`, `reorder` |
| `loupe card` | `list`, `get`, `history`, `create`, `update`, `reorder`, `hold`, `release`, `pause-release` |
| `loupe experiment` | `list`, `get`, `update`, `cards`, `exclude`, `include` |
| `loupe tag` | `list` |
| `loupe series` | `list`, `rename` |
| `loupe metric` | `list`, `query` |
| `loupe analysis` | `list`, `get` |
| `loupe run` | `list`, `get`, `tool-calls`, `host-samples`, `stop`, `resume`, `resume-batch`, `cancel-command` |
| `loupe bridges` | `list`, `list-account` |
| `loupe feedback` | `list`, `get`, `address` |
| `loupe document` | `list`, `get`, `review`, `create`, `update`, `publish`, `revise`, `verdict`, `verdict-withdraw`, `decision-answer`, `decision-clear`, `reply`, `address`, `highlight`, and `version list` and `version get` |
| `loupe artifact` | `list`, `get`, `update`, `create`, `version create`, `read` |
| `loupe inbox` | `create`, `get`, `list`, `withdraw`, `action`, `command`, `actions` |
| `loupe graph` | `list`, `get`, `create`, `update`, `delete`, `restore` |
| `loupe bucket-rule` | `list`, `create`, `update`, `delete` |
| `loupe analytics-settings` | `get`, `update` |
| `loupe github` | `repository status` |
| `loupe workflow` | `show`, `automation show`, `automation set` |
| `loupe readiness` | `show`, `set` |

`loupe card list` filters by the state of a card with `--state` and
`--state-code`: `loupe card list --state working` lists the cards with the
working mark, and `--state-code run-open` narrows them to the running workers.
`--state` takes `stuck`, `needs-you`, `working` or `waiting`. A card in a
terminal column has no state. The flags need a CLI release after `cli/v2.0.1`
and a server that has the filters. A server without them ignores the flags and
answers every card.

`loupe experiment cards <experiment>` lists the cards of an experiment, with
their variant, pull request URLs and left-out reasons. `loupe experiment exclude
<experiment> <number> --reason "..."` leaves a card out of the comparison, and
`loupe experiment include <experiment> <number>` puts it back. These commands
need CLI 2.1.0 or later and a server that has the experiment routes.

`loupe experiment list` lists the experiments of a project, and `--archived` lists the archived ones. `loupe experiment get <experiment>` reads the comparison of one experiment. `loupe experiment update <experiment> --archived` archives it, and `--archived=false` brings it back. `loupe tag list` lists the tags with their document counts. `loupe series list` lists the series, and `loupe series rename <series> --name "..."` renames one. These commands need a CLI release after 2.6.0 and a server that has the routes.
`loupe metric list` lists the metrics of the project. `loupe metric query --unit run --metric cost --statistic sum` reads one metric over time, and `--rows` with `--formula` reads a formula. `--formula-format` sets how a formula result reads. `loupe analysis list` and `loupe analysis get <analysis>` read the analyses with their proposals. These commands need CLI 2.7.0 or later and a server that has the metric and analysis routes. The query has its own limit of 30 requests a minute.
`loupe run list` lists the worker runs of a project, and `--state`, `--card`, `--work-kind`, `--bridge`, `--harness`, `--account`, `--model`, `--ended-after`, `--ended-before` and `--q` narrow the list. `loupe run get <run>` reads one run with its series and its commands, `loupe run tool-calls <run>` lists its tool calls, and `loupe run host-samples <run>` lists the host samples of its bridge. `loupe run stop <run>` stops a run, `loupe run resume <run>` resumes one, and `loupe run resume-batch --run-ids <id>,<id>` resumes up to 50 runs and prints one row per run. `loupe run cancel-command <run>` withdraws the command that waits on a run. `loupe bridges list` lists the bridges that serve the project, and `loupe bridges list-account` lists every bridge of the account. These commands need a CLI release after 2.6.0 and a server that has the routes.

`loupe github repository status <owner/name> --project <slug>` tells whether the Loupe GitHub App reaches a repository and whether the project holds it. The answer is `in-project`, `free`, `other-project` or `not-shared`. Only the project owner may ask. The command needs CLI 2.6.0 or later and a server that has the lookup route.

`loupe card update` places a card in its column with `--position`, `--before-card`
or `--after-card`. `loupe card reorder` places a block of cards in one call:

```bash
loupe card update 42 --position 0
loupe card update 42 --after-card 17
loupe card reorder --column next --cards 42,17,30 --at top
loupe card reorder --column next --cards 42,17 --before-card 30
```

`--column` is the slug of an open column. `--cards` lists the cards of the block
from top to bottom, each by number or by id. Pass exactly one of `--at` (`top` or
`bottom`), `--before-card` and `--after-card`. A neighbour must be a card of the
column that is not in the list. The command prints the block and the card just
above and below it. The place flags need a CLI release after `cli/v2.5.6` and a
server that has the reorder route. The [API reference](api/index.md#place-a-card-in-its-column)
lists the refusals.

`loupe inbox create` puts one item in the inbox of the owner, and `loupe inbox
get <itemId>` reads it with the answer. A CI job can run
`loupe inbox create --kind notice --title "The weekly run failed" --dedupe-key weekly-ci`
with an API key, and the owner sees one open item for repeated failures.
A question takes `--options`, `--recommended-option` with `--confidence`,
`--option-costs`, and `--details` with a JSON object of Markdown by field name.
A list flag splits on commas, so pass a cost that holds a comma with `--input`.
A question can also take `--label`, which the item keeps. No mode applies to an item from the CLI, because nothing waits on it.
These flags need a CLI release after `cli/v2.9.0`. The `--label` flag needs a release after `cli/v2.9.0` that lists it in `loupe inbox create --help`.
The [API reference](api/index.md#inbox-items) gives the rules. The commands
need a CLI release after `cli/v2.0.2`, and a server with the inbox routes and
the inbox flag on.

`loupe inbox list` lists the items of a project, newest first, with the filters
`--state`, `--card`, `--document`, `--ask`, `--session` and `--q`.
`loupe inbox withdraw <itemId> --reason "..."` withdraws an open item.
`loupe inbox action <itemId> --action dismiss` runs an action, and `--note`,
`--selected-options`, `--branch`, `--params`, `--run-digest` and
`--session-prompt` give its fields. `loupe inbox command <itemId>` previews the
command of a `run-command` action and prints the `runDigest` that the action
needs. `loupe inbox actions` lists the actions a worker can suggest. These five
commands need a CLI release after `cli/v2.6.0`, and a server with the control
routes. With the inbox flag off they fail with `route_not_found`.

`loupe workflow show` reads the workflow of the project. `loupe workflow
automation show` reads the automation settings, and `loupe workflow automation
set` changes them with `--enabled`, `--stuck-delay-minutes` and
`--approval-covers-conflict-resolution`. `loupe readiness show` reads the
readiness checks, and `loupe readiness set --guide-shown=false` hides the
readiness guide. `loupe document highlight <documentId> --quotes "..."` replaces
the highlights of a document. Repeat `--quotes` for each quote, and wrap a quote
that holds a comma in double quotes. The command works only while the
`review.highlights.enabled` flag is on. These commands need a CLI release after
`cli/v2.6.0` and a server that has the routes. See the
[API reference](api/index.md#workflow-automation-and-readiness).

`loupe graph` manages the saved graphs of the Dashboard, `loupe bucket-rule`
manages the time bucket rules, and `loupe analytics-settings` reads and changes
the analytics settings. `loupe graph list --removed` lists the graphs that a
restore can bring back. `loupe graph update <graph> --position 0 --width full`
changes several fields in one transaction. `--settings` and `--rows` take JSON,
and the formula format is `--formula-format`, because `--format` picks the
output format. `loupe bucket-rule update <rule> --position 0` moves a rule.
`loupe bucket-rule delete` asks first, and `--yes` skips the question. The
[API reference](api/index.md#saved-graphs) gives the rules. The commands need a
CLI release after `cli/v2.6.0`.

The verbs are the words of the MCP tools, so `document_revise` is
`loupe document revise`. A flag is the API parameter in kebab-case:
`includeArchived` is `--include-archived`. `loupe <group> <command> --help`
lists them. The OpenAPI file and the list of API versions have no command,
because they need no sign-in. Use curl for them.

### Plain HTTP

The CLI sends tokens to the instance, so it refuses an `http://` address unless the host is this machine: `localhost`, a name that ends in `.localhost`, or a loopback IP such as `127.0.0.1` or `::1`. An address with no scheme is refused too. The check runs on `--url` and `LOUPE_URL`, on the stored login each time a command reads it, and on the event stream address that the server sends the bridge. A request that a server redirects from `https://` to plain HTTP on another host is refused as well.

To use an instance on plain HTTP on a trusted network, sign in with `loupe login --url http://192.168.1.10 --allow-http`. The login remembers the choice. A command that uses `LOUPE_API_KEY` reads no login, so set `LOUPE_ALLOW_HTTP=1` for it. A login that an older CLI stored for plain HTTP to another machine stops with a message until you sign in again with `--allow-http`. The flag and the variable need CLI 2.8.0 or later.

### Output

| Flag | Purpose |
|---|---|
| `--format` | `table`, `tsv`, `json` or `toon`. TOON is a compact text format for agents. A terminal gets a table, and a pipe gets tsv with no header. |
| `--fields` | The fields to print, as a comma list. `all` prints every field, so a list in a table or tsv gets one column for each field that its rows hold. On a read, the CLI sends the API parameter `fields`. |
| `--project` | The project, as above |
| `--retry` | Wait for `Retry-After` on a 429 answer and send the request once more. It waits at most 120 seconds. |

1. **A list returns one page.** `--limit` and `--cursor` work as the API
   parameters do, and `--cursor` takes a cursor or the whole `next` address.
   json and toon print `items` and `next`. A table and tsv write the next
   cursor to stderr. A list never walks pages by itself.
2. **An empty list succeeds.** It exits 0 and prints nothing in tsv.
3. **tsv.** A list prints one row per item, with the columns of `--fields` in
   the order you named them. Without `--fields`, it prints the default columns
   of the command. After the beta, a change to a tsv column counts as a
   breaking change. A tab, a newline and a backslash in a value are written as
   `\t`, `\n` and `\\`. A null is empty.
4. **One item.** It prints as `name` and value lines. Plain fields come first and
   long text such as `body` comes last. In tsv, one named field prints the bare
   value, so `loupe card get 42 --fields url` prints only the link.
5. **A table.** It shows short times such as "2h ago" and cuts wide values.
   json, toon and tsv hold the exact values.

### Writes

1. **Values.** Each field has a flag. `--body-file` reads long text, with `-` for
   stdin. `--input` reads a whole JSON body from a file or stdin. When both name
   a field, the flag wins. A list field such as `relatedCards` is replaced whole.
   The word `null` sets a nullable field to null. A real value of `null` in such
   a field needs `--input`.
2. **Output.** A write prints a note on stderr and the app link of the item on
   stdout. `--format` replaces the link with the answer. `--fields` picks fields
   of the answer. A name that the answer does not hold exits 2 before the CLI
   sends the write. A write on an item with no page, such as a column, prints no
   link.
3. **Retry.** `--idempotency-key <key>` sends that key on a create. When
   `LOUPE_IDEMPOTENCY_SEED` is set, the CLI derives a key for each create from
   the seed, the command, the project and the body. A rerun then repeats each
   answer, and two different creates stay different. The flag wins. With
   neither, the CLI sends no key.
4. **A missing value.** The command never prompts for it. It exits 2 and names
   the flag.
5. **`column delete`.** It is the only command that asks. A terminal gets a
   prompt, and `--yes` skips it. With no terminal and no `--yes`, it exits 2
   and changes nothing. A column that holds cards also needs
   `--target-column`. `--yes` never chooses a target. Without one, the API
   answers `column_target_required`, and the command exits 6.

### Exit codes

| Code | Meaning |
|---|---|
| `0` | Success |
| `1` | Any other failure, such as a 5xx, no network, or a 404 that is not an answer of the API |
| `2` | Bad usage, such as an unknown flag or a missing value |
| `4` | Sign-in: a 401, or a 403 with `credential_not_allowed` |
| `5` | Not found: a 404 from the API |
| `6` | Refused: any other 4xx, such as 409, 422 and 429 |

stdout stays empty on a failure. stderr starts with the code of the API, as in
`error: card_not_found: This project has no card with this number.` With
`--format json`, stderr holds the Problem JSON that the API sent. A 429 exits 6
at once and names the wait, unless you pass `--retry`.

### Environment variables

| Variable | Purpose |
|---|---|
| `LOUPE_API_KEY` | The API key of a public command. The CLI never stores it. |
| `LOUPE_URL` | The Loupe instance, else `https://app.loupe.ac`. With `LOUPE_RUN_TOKEN`, the only source, and a missing value exits 4 |
| `LOUPE_ALLOW_HTTP` | Set to `1` to allow a plain `http://` address to another machine, as [Plain HTTP](#plain-http) says |
| `LOUPE_PROJECT` | The project of a command that has no `--project`. The bridge sets it in a worker |
| `LOUPE_RUN_TOKEN` | The run token of a bridge worker. The bridge sets it. Never set it by hand |
| `LOUPE_IDEMPOTENCY_SEED` | Turns on a derived idempotency key for each create |
| `LOUPE_CONFIG` | The setup folder, as above |

### Artifacts

`loupe artifact create <path> --name <name>` stores a new artifact, and
`loupe artifact version create <artifact> <path>` adds a version. They replace
`loupe artifact push`, which stays as a hidden command that exits 2 and names
them. Any credential can store, a worker run included, and the commands send no
session id.
A worker serves these two commands, and `loupe mcp`, with its run token. Its
`loupe preview-token` gets HTTP 403, so mint a preview token in a `before`
command. [Storing from the command line](../using/artifacts.md#storing-from-the-command-line)
has the flags.

`loupe artifact read <artifact> <path>` gives the exact bytes of one file. Use
`--version-number` for an older version.

1. **Default.** stdout holds the bytes and nothing else, so
   `loupe artifact read <id> logo.png > logo.png` gives a correct file.
2. **A terminal.** A text file prints. A file that is not text exits 2, prints
   nothing and names `--output`. A file is text when it is valid UTF-8 and holds
   no control character except tab, newline and carriage return.
3. **`--output <file>`.** It writes the bytes to that file and leaves stdout
   empty. It exits 2 when the file exists, unless you pass `--clobber`. A failed
   read creates no file and changes no existing file. `--output -` writes to
   stdout, also on a terminal.
4. **No `--format` and no `--fields`.** The answer is a file, so each flag exits 2.
   `loupe artifact get` lists the files with their content type and size.

The shell empties the target of `>` before the command starts. A failed read
with `> logo.png` therefore leaves an empty file. Use `--output <file>
--clobber` to keep an existing file on a failure.

## `loupe bridge run` and `loupe bridge stop`

`loupe bridge run` reads the rule file, claims the work requests that the
workflow opens, and runs an agent for each one. The
[bridge page](../extending/cli-bridge.md) describes the rule file.

- `loupe bridge run` stays in the foreground and logs to stdout and to the log file.
- `loupe bridge run -d` starts the bridge in the background and returns once the bridge listens. The log goes to `bridge.log` in the config directory, or to `--log-file`.
- `loupe bridge stop` stops the bridge that reads the rule file. The bridge ends its workers, sends their reports and exits. The command fails when no bridge runs.
- `loupe bridge reload` applies a changed rule file to a running bridge.
- `loupe bridge status` shows the running bridges. See [`loupe bridge status`](#loupe-bridge-status).
- `loupe bridge accounts` shows their accounts and the command that fixes a login. See [`loupe bridge accounts`](#loupe-bridge-accounts).
- `loupe bridge check` loads the rule file and lists what a project cannot run. See [`loupe bridge check`](#loupe-bridge-check).
- `loupe bridge entries confirm` confirms the work entries that a repository commits. See [`loupe bridge entries confirm`](#loupe-bridge-entries-confirm).

`run`, `stop`, `reload`, `check` and `entries confirm` take `--rules` to name another rule file.

## `loupe bridge entries confirm`

```bash
loupe bridge entries confirm
loupe bridge entries confirm --project loupe
loupe bridge entries confirm --project loupe --yes
```

A repository can commit [work entries](../extending/cli-bridge.md#work-entries-of-a-repository)
in `.loupe/bridge.yaml`. The bridge runs only a copy that you confirmed, with
this command, with [`loupe init`](#loupe-init), or from the
[inbox of Loupe](../extending/cli-bridge.md#confirm-from-the-inbox). The inbox
path needs `acceptEntries: true` in the rule file. The command and the inbox
path need the next release of the CLI after v2.10.2.

| Flag | Default | Purpose |
|---|---|---|
| `--project` | each project with a change | Confirm the entries of this project alone |
| `--yes` | off | Confirm without the question |
| `--rules` | `rules.yaml` in your config directory | The rule file that maps the projects |

For each project, the command:

1. Asks origin for its default branch. When origin does not say, it uses the `origin/HEAD` that git recorded. It refuses a branch name that starts with `-`.
2. Fetches that branch. A failed fetch is an error, and nothing is confirmed. It then runs `git remote set-head origin <branch>`, and writes the branch and the time to the [record of the fetch](../extending/cli-bridge.md#how-the-bridge-notices-a-change). So the [state check](../extending/cli-bridge.md#the-state-of-a-repository-file) reads the same branch. It does both also when you answer no. When it cannot write the record, it removes the old one, prints a warning and goes on.
3. Reads `.loupe/bridge.yaml` on the fetched branch once, by its blob id.
4. Checks the file against the rule file and the other confirmed copies. A file that fails is not confirmed. When the file passes but makes the bridge drop the entries of another project, the command prints a warning.
5. Prints each entry and each change against the confirmed copy. Under `Summary for <slug>:` it then lists the added, changed, removed and unchanged kinds.
6. Asks `Run these entries for <slug>? [y/N]`. On macOS and Linux, it first drops what you typed before the question. When it cannot drop that input, it confirms nothing.
7. Stores the bytes that it read, and asks a running bridge to reload. With no running bridge, it says so.
8. Reads the status of the running bridge, and reports each stored copy that the bridge drops. `rules.yaml` can change while the question waits. With no running bridge or no status, it loads the rule file itself.

A value of an entry can hold a character that you cannot see: one that does not
print, or one that prints as blank space or as nothing. Examples are a tab, a
no-break space, a bidirectional control, a variation selector and U+3164. The
command prints such a value in double quotes, and writes the character as an
escape, such as `\u3164`. A newline in such a value shows as `\n`, and a
backslash of the value shows as `\\`. A value outside double quotes that reads
`\u3164` holds those six characters. In the other text of the command, such as
an error or an origin URL, each such character is escaped too, except a newline
and a tab. A backslash is not doubled there.

The command refuses entries that print as more than 64 KiB or 2000 lines. It
never cuts the text. A long confirmed copy that you compare against shows each
entry as added.

A file that the branch no longer holds is a change. A yes then removes the
confirmed copy. When nothing changed, the command says so.

A project folder can lose its git origin, or the folder can be gone, while a
copy is confirmed. The command then offers to remove the copy. The same question
and the same rules for `--yes` and for no terminal apply. When the rule file
already fails to load, such as for a folder that is gone, that failure does not
block a removal.

Without `--project`, it asks about each project that has a change, one at a time.
It skips a project with no git origin and no confirmed copy.

It asks only when stdin and the output are terminals. With no terminal on stdin,
or with the output in a file or a pipe, it confirms nothing unless you pass
`--yes`. The command exits
with status 1 when it does not confirm a change, also after a no. It also exits
with status 1 when it stored a copy that the bridge then drops. It exits with
status 0 in the other cases: each change is confirmed, or there is none.

## `loupe bridge check`

Loads the rule file as the bridge does, and makes no network call. It then lists
each warning, one line each:

- A `before`, `refresh`, `reset` or command path that the folder of its project lacks. Only a relative path with a slash counts.
- A work kind that one project lists and another project does not. A request of that kind for the second project runs the app prompt when `appPrompts` is on, and is skipped otherwise.
- A project entry of a kind that a top-level experiment covers. That experiment covers the shared entry only, so the project entry runs without the variants. Add an `experiments:` block under the project to run a trial on it.
- A project experiment that covers a kind that a top-level experiment also covers. The runs of that project leave the top-level experiment.

The command loads the confirmed [repository entries](../extending/cli-bridge.md#work-entries-of-a-repository)
too. Under `Repository entries:` it prints one line for each project that has a
`.loupe/bridge.yaml` or a confirmed copy, with its
[state](../extending/cli-bridge.md#the-state-of-a-repository-file). When one of
them is `pending`, `invalid` or `unreadable`, the first line says only that the
file loads. The command reads the last fetched refs and fetches nothing. A line
ends with `(last good fetch at <time>)` when a
[record of a fetch](../extending/cli-bridge.md#how-the-bridge-notices-a-change)
exists for the folder and the origin. A project with such a record and no file
gets a line too.

The command exits with status 1 when the file does not load, and 0 otherwise.
`loupe bridge status` shows the same warnings for a running bridge.

## `loupe bridge check --project`

`loupe bridge check --project <slug> --json` prints one JSON object for a project, from the machine of the bridge. Discovery reads it. The slug is the key of the project in the rule file. Both flags go together. The command makes no network call, and it needs the next release of the CLI after v2.1.0. The `app-prompt` action, the source `repository` and the `repository` object need the next release after v2.10.2.

| Field | Meaning |
|---|---|
| `project`, `dir`, `dirExists`, `rules` | The slug, its folder, whether the folder exists, and the rule file |
| `kinds[].kind`, `source`, `action` | A work kind that the bridge advertises. `source` is `repository`, `project`, `shared`, `app` or `none`. `repository` means that a confirmed entry of `.loupe/bridge.yaml` runs the kind. `action` is `worker`, `interactive`, `command`, `app-prompt` or `missing`. The last two are for a kind that another project lists and this project does not, as the text below says |
| `kinds[].account`, `harness` | The account and the harness of an agent entry |
| `kinds[].commands[]` | One item for each `before`, `refresh`, `reset` and `run` command, with `field`, `argv`, `checked`, `resolved` and `exists` |
| `repository.path`, `branch`, `state` | The repository file `.loupe/bridge.yaml`, the default branch that the state reads, and the [state](../extending/cli-bridge.md#the-state-of-a-repository-file): `none`, `confirmed`, `pending`, `invalid` or `unreadable`. `branch` can be empty |
| `repository.lastFetchAt` | The time of the last good fetch. The field is absent when no record exists for the folder and the origin. It needs the next release of the CLI after v2.10.2 |
| `repository.confirmedBlob`, `pendingBlob` | The git blob id of the confirmed copy, and of the file that waits for a confirmation. Each is empty when there is none. `pendingBlob` is also empty when the pending change removes the file |
| `repository.reason` | Why the state is `invalid` or `unreadable`. The other states have no such field |
| `accounts[].name`, `harness`, `configDir`, `configDirExists` | An account that a kind uses, and its configuration folder. `configDir` is empty for the default folder |
| `accounts[].mcpServers`, `mcpError` | The names of the MCP servers that the account config and the `.mcp.json` of the project declare, and the reason when a file cannot be read. A server that the config turns off is left out: a Codex table with `enabled = false`, or a name in `disabledMcpServers` or `disabledMcpjsonServers` of the project in `.claude.json` |

A kind has `source` `app` and `action` `app-prompt` when the rule file has `appPrompts: true`. It has `source` `none` and `action` `missing` when the file does not. CLI v2.10.2 and older report `missing` in both cases. An `app-prompt` row and a `missing` row have no `account`, no `harness` and no commands.

An `app-prompt` row does not say that every request of the kind runs:

- The bridge runs the prompt that the request carries. It skips a request with no prompt or with a prompt that is not valid.
- An app prompt opens no interactive session. The bridge skips a request that has the `interactive` capability. A `session` request can run its prompt as an unattended worker, so give the project a `session` entry.
- An app prompt runs on the account of `defaults.account`. Loupe refuses the claim when entries or experiment variants of the kind, in any project of the rule file, use only other accounts.

`checked` is false for a command with a placeholder or a `~`, which the command does not resolve. A path with a slash resolves in the project folder, and a bare name resolves on `PATH`. For Claude Code, the servers come from `.claude.json` and the `.mcp.json` of the project. For Codex, they come from the `[mcp_servers.<name>]` tables of `config.toml` and of the profile file. A server that a plugin brings is not listed.

## `loupe bridge status`

Shows every bridge that runs on this machine. The command asks each bridge over
its control socket and makes no network call. It prints one block for each
bridge, headed by the name of the bridge. A block shows:

- the rule file, the process id, the CLI version and the log file
- the login, which is `valid` or `expired, waiting for loupe login`
- the time of the last heartbeat that the server accepted
- the last warning or error of the log, with its time
- each warning of `loupe bridge check`
- a line for each project whose [repository file](../extending/cli-bridge.md#the-state-of-a-repository-file) is `pending`, `invalid` or `unreadable`. A bridge on CLI v2.10.2 or older shows no such line
- a `Last fetch:` line with the time of the last good fetch, for each project that has a [record](../extending/cli-bridge.md#how-the-bridge-notices-a-change). A bridge on CLI v2.10.2 or older shows no such line
- each running worker, with its card, its kind and its start time

A bridge on an older CLI cannot report its status. Its block says that the
bridge runs on an older CLI and tells you to run `loupe update`.

`--bridge <name>` shows the bridge with that name. When two running bridges
have the same name, the command stops and asks you to set `name:` in one rule
file. When no running bridge has the name, the command fails.

The command exits with status 0 when every bridge shown runs with a valid login.
It exits with status 1 when no bridge runs, or when a bridge shown waits for a
new login. With `--bridge`, the status covers that bridge only.

## `loupe bridge accounts`

Shows each account of each bridge that runs on this machine, with its state. It
needs a CLI newer than 2.10.3. Run it on the machine of the bridge. The command
asks each bridge over its control socket, so it shows what the bridge holds now.

```text
laptop
  claude (claude-code): ready
  claude-worker (claude-code): failing: login expired
    Fix: CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login

After you log in, the bridge takes the work back within 5 minutes. Run `loupe bridge reload` to check at once.
```

A Claude Code account that waits for a login gets a `Fix:` line. A folder in
your home reads as `~/`. Another folder, or one with a character such as a
space, reads as the full path, in quotes when the shell needs them. An account
with no config folder reads
`env -u CLAUDE_CONFIG_DIR claude auth login`, so the shell cannot add one. A Codex account gets no `Fix:`
line.

The command also warns of a login that ends soon. A Claude Code account whose
login ends within 3 days, or has ended, gets its expiry date in UTC and the same
`Fix:` line. This also needs a CLI newer than 2.10.3. An account that waits for a
login gets the date line too, when its date is that near or past. It keeps the
footer of an account that waits for a login.

```text
laptop
  claude-worker (claude-code): ready
    Login expiry date: 2026-12-19T18:17:58Z
    Fix: CLAUDE_CONFIG_DIR=~/.claude-worker claude auth login

After you log in, run `loupe bridge reload`. Without it, a failing account comes back within 5 minutes, but the new date of a ready account can wait for the daily check.
```

After that login, run `loupe bridge reload`. Without it, the bridge can take a
day to read the new date of a ready account, as
[Rechecks](../extending/cli-bridge.md#rechecks) says.

The bridge can hold an account whose `claude auth status` passes, as
[Expired logins](../extending/cli-bridge.md#expired-logins) says. An account
that no rule uses reads `unused`. An account that fails for single projects
lists each of them.

With no running bridge, the command checks the accounts of the rule file, as
`loupe status` does. That check cannot see a login that only a run finds dead.
`--rules <path>` names the file, and the command reads it only when no bridge
runs. `--bridge <name>` shows the bridge with that name.

A bridge on an older CLI cannot list its accounts. Its block tells you to run
`loupe update`. The command exits with status 1 when no bridge that it shows
could list its accounts. It also does so when it cannot read the rule file. A
failing account does not change the exit status.

## `loupe bridge logs`

`loupe bridge logs` prints the last entries of the bridge log. It reads files on this
machine, so it needs no network and no running bridge. It finds the log of each bridge
that ran here, also a stopped one, because every bridge leaves a state file that names
its log. It reads the dated files of a rotated log too, and merges the entries of all
bridges by time.

- `-n <count>` prints the last `count` entries. The default is 50.
- `-f` keeps reading and prints new entries until you stop it. It follows the log across the daily rotation.
- `--bridge <name>` keeps the last entries of one bridge. An entry that an older CLI wrote has no name, so it shows only without this flag. When two running bridges share the name, the command stops and asks you to set `name:` in one rule file.
- `--json` prints each entry as the bridge wrote it. Without it, the output is logfmt: the `time`, the `level` and the `event`, then the other keys of the entry.
- `--log-file <path>` reads that log in place of the logs of the bridges on this machine.

When it finds no log, the command names each path it checked.

## `loupe usage backfill-wakes`

`loupe usage backfill-wakes` sends what woke each resumed worker run to Loupe. Use it once, for the resumes that ended before the bridge reported wakes. It needs a CLI that holds the command and a Loupe version that takes session wakes.

- `--dry-run` prints the counts and sends nothing. It needs no login.
- `--log-file <path>` reads that bridge log and its dated files. The default is `bridge.log` in your config directory.
- `--project <id>` sends only the sessions of that project.

The command reads the `worker_started` lines of the bridge log and the Claude Code transcript of each session. For each worker process that resumed a session, it finds the pause before the process. The pause runs from the last assistant message before the process to the start of the process. The command sends the time of that last message, and the input tokens, cache read tokens and cache write tokens of that first message. It sends no message text.

It prints one line for each session, and then the count of pauses in three buckets: under 5 minutes, 5 minutes to 1 hour, and over 1 hour. Each bucket also gives the count of cold pauses. A pause is cold when the first message wrote more to the cache than it read as input and from the cache. Run the command on the machine that ran the bridge, before the transcripts expire after about 30 days.

[`loupe usage backfill`](../../cli/README.md#loupe-usage-backfill) sends the usage of past runs in the same way.

## `loupe status`

Checks the login, the project and the MCP connection with one real call. It
checks each account that the rule file declares too, as the bridge does at start.
[Account checks](../extending/cli-bridge.md#account-checks) lists the checks of
each agent. A failing account that a rule uses fails the check. An unused account
does not fail it, and neither does a failure for single projects only.

It prints a note, and never fails, when:

- Claude Code does not start `loupe mcp`
- the rule file sets no permission default
- the rule file has no `appPrompts` and no `work` entry
- the rule file maps no project to the current directory

It starts with two lines. `Setup:` gives the setup folder and what chose it, which
is `-c`, `LOUPE_CONFIG` or `the default`. `Binary:` gives the release version,
or `a build at <commit>` for a development build. In a built setup it reads
`a build of <checkout> at <commit>`.

The `Bridges:` line counts the running bridges and gives their login state, as in
`1 running, login valid.` or `none running.`. It reads the bridges with no
network call. No running bridge is reported and does not fail the check. A bridge
with an expired login fails the check, and the line points to `loupe bridge status`.

The `Skills:` lines give each skill package in the store with its highest usable
version and its state. A usable version is one that the CLI can run and whose
`requires` the store can meet. A running bridge from another setup can hold another
version, and that version gets its own line that names the bridge. When the last
update of a package failed on a running bridge, the line gives the version of that
bridge and the reason and names the bridge, with one line for each such bridge. They
are notes, and they never fail the check.

The last line on stdout is `loupe status: PASS` or `loupe status: FAIL`. Flags
are `--project` and `--rules`.

## `loupe session end`

Closes the open interactive runs of a Claude Code session that just ended. The
`SessionEnd` hook of the Loupe plugin starts it in the background. The hook
writes its JSON to stdin, and the command reads the `session_id` from it.

The command uses your stored login. It reads no project file and no setup link,
because one session can work in several projects. Loupe closes the runs of the
session in every project of your account, with the reason `session-ended`. The
command prints nothing on success. On failure it exits with 1 and prints the
reason on stderr, and the hook ignores that. A run that the hook did not close
closes later, as [stale sessions](../using/worker-runs.md#stale-sessions) says.

The hook does nothing on a machine where `loupe` is not on the `PATH`.

## `loupe session remind`

Reminds a Claude Code session to open a card run before it edits files. The `PreToolUse` hook of the Loupe plugin runs it before an `Edit` or `Write` call, and before a `gh pr create` command. The hook writes its JSON to stdin, and the command reads the `session_id`, the tool name and the command from it.

The command prints a reminder when all of these are true:

- `.loupe.yaml` in the working directory names a project, or the project link of the setup does. The link of a setup other than the default wins. A project that only the server picks as your single project does not count.
- The project uses the Lifecycle workflow template.
- The session has no open card run in that project.

The reminder tells the session to find or create the card and call `card_run_open` with the Implementation status. It tells the session to ignore the reminder when the work is not card work.

The command never blocks a tool call. It prints nothing and exits with 0 on every failure, such as no login, no network, an answer that takes more than 2 seconds, or an unknown answer. It prints nothing for a bridge worker, because a worker has a run already.

The command keeps a small state file for each session in the `session-remind` folder of the config folder, with mode 0600. A project with another template silences the session for good. A found open run, or a reminder just given, silences the session for 10 minutes. A `gh pr create` command always checks again.

The hook does nothing on a machine where `loupe` is not on the `PATH`.

## `loupe review ios`

Opens the Live review panel for an app in the local iOS Simulator. The panel sits beside the simulator window in Device Hub, in Xcode 27. It saves notes with a screenshot to the Loupe project. [Reviewing an iOS app in the simulator](../using/live-review.md#reviewing-an-ios-app-in-the-simulator) describes the review itself.

```bash
loupe review ios
```

The command takes no argument and no flag. Run it in the folder of your app. It reads `.loupe.yaml` in that folder for the project. Without that file, the panel lists your projects and remembers your pick for the folder. The command passes the project, the folder and its own path to the panel.

The command needs macOS and the panel of the running version. It looks for the panel in this order:

1. The `libexec` folder beside the binary, where Homebrew installs it.
2. The config folder of the CLI, in `live-review/<version>/`. On macOS this is `~/Library/Application Support/loupe/live-review/<version>/`.

In a setup other than the default, the command passes the setup to the panel. A built setup uses the
panel in `libexec/` of the setup folder only. A setup that runs the shared binary looks in `live-review/<version>/`
of the setup, then in the same folder of the default setup. The project comes from the link of the
setup first, then from `.loupe.yaml`.

On the first run, macOS asks for the Accessibility permission for **Live review**.

The command exits with status 1 and prints one of these messages:

| Message | Cause |
|---|---|
| `Live review for iOS needs macOS` | The command runs on another system, such as Linux. |
| `this is a development build of loupe, which has no installed Live review panel` | The binary has no release version. |
| `Live review is not installed; looked in <libexec> and <config folder>. Run loupe update, or reinstall loupe` | Neither folder holds the panel. |
| `could not open <panel>` | macOS could not start the app. |
| `read the project file` | `.loupe.yaml` exists and cannot be read. |

On success the command prints `Opened Live review for <folder>.`

## `loupe review` (hidden helpers)

`loupe review` holds hidden helpers for the Live review panel: `status`, `sign-in`, `projects`, `notes` and `save`. Each prints one JSON object on stdout. They are not a stable interface, so do not script against them. Only `loupe review ios` is stable.

`sign-in` starts a device sign-in, prints the code and the link, and exits. The panel then runs `status` until the sign-in ends. While nobody has approved the code, `status` prints `pending`. It finishes the sign-in with one token request at most per server interval. After an approval it saves the login and prints `ok`. After a denial or an expired code it prints `signedOut`.

A login that uses them needs a Loupe server release that lists the `site-review` scope for `loupe-cli`. An older server refuses the new scope at `loupe login`.

## `loupe hook` (hidden helpers)

`loupe hook worktree-create` and `loupe hook worktree-remove` run the `WorktreeCreate` and `WorktreeRemove` hooks of a project's `.claude/settings.json` as bridge commands. They are hidden, because the bridge runs them and a person seldom does. They need the first CLI release after 2.3.0. [Reuse the worktree hooks of Claude Code](../extending/cli-bridge.md#reuse-the-worktree-hooks-of-claude-code) gives the rule file entries, the payload and the claim.

## `loupe credential`

Prints a GitHub token for the worker that calls it. A worker runs it through
git and `gh`, and you seldom run it yourself. With the argument `get` it speaks
the git credential helper protocol. It needs `LOUPE_RUN_ID` and
`LOUPE_CONTROL_SOCKET`, which the bridge sets for a worker. See
[Credentials for workers](../extending/cli-bridge.md#credentials-for-workers).

## `loupe agent-account`

Stores the token of a separate GitHub user, so that the workers of the bridge
push as that user.

| Command | Effect |
|---|---|
| `loupe agent-account set` | Reads a token from standard input, checks it with GitHub and stores it |
| `loupe agent-account show` | Prints the login and the id |
| `loupe agent-account clear` | Removes the account |

See [Agent account](../extending/cli-bridge.md#agent-account) for what a worker
gets.
