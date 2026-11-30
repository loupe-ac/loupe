---
title: "AI Coding Workflow: Stages, Checkpoints and Team Roles"
description: "An AI coding workflow moves work from product design to merged code in clear stages, with human checkpoints at each handoff. Here is how teams set it up."
publishedAt: "2026-11-29T09:12:51.567095+00:00"
author: "loupe-team"
image:
  src: "https://media.loupe.ac/blog/01362395-b0e0-457c-8bcc-44394f357cf2/ai-coding-workflow-team-collaboration.jpg"
  width: 1672
  height: 941
wordCount: 3103
readingMinutes: 14
tags:
  - "ai coding workflow"
  - "AI coding agents"
  - "agent workflow"
  - "human review checkpoints"
  - "AI code review"
---
You type a short feature request into an AI coding tool and get a working draft in moments. Then you run the app, spot a missing edge case, and spend the rest of your afternoon untangling code you didn't write. Most developers know this exact frustration right now.

AI tools are no longer a side experiment. In the [2025 Stack Overflow Developer Survey](https://survey.stackoverflow.co/2025/ai) of 19,818 respondents, **84%** were using or planning to use AI tools in their development process, up from 76% the year before, and **51%** of professional developers used them daily. Autonomous agents are growing more slowly, with **31%** currently using them and **38%** saying they don't plan to use them.

The hesitation comes from how often AI output misses the mark by just a little. In the broader [2025 Stack Overflow survey results](https://survey.stackoverflow.co/2025/), **66%** of respondents reported frustration with solutions that are "almost right," and **45%** said debugging AI-generated code takes more time. Trust reflects that friction, with **46%** actively distrusting AI accuracy compared with **33%** who trust it.

Treating AI coding as a single prompt-and-accept step is what causes the mess. A reliable **AI coding workflow** works like a factory line, where agents handle small, bounded tasks and humans inspect and approve work at clear handoffs.

## The Six Stages of an AI Coding Workflow

Say your team needs to add a new billing export to a web app. Instead of writing one long prompt and hoping for a clean pull request, you move the feature down a six-station factory line. Each station has a worker that produces one clear artifact and an inspector that checks it before the conveyor moves.

Breaking work into bounded steps is where AI tools shine. In a [2023 controlled experiment with GitHub Copilot](https://arxiv.org/html/2302.06590), software developers implementing an HTTP server in JavaScript finished **55.8% faster** than a control group using normal online search and Stack Overflow (with a 95% confidence interval of 21% to 89%). The task was well defined and self-contained, so the tool didn't have to guess what the team wanted.

Here is how the six stages connect from first idea to merged code.

![A diagram illustrating the six sequential stages of an AI coding workflow from initial idea to final merge.](https://media.loupe.ac/blog/c4b57001-ae00-4546-aa01-657038f72680/ai-coding-workflow-process-diagram.jpg)

### How Work Moves From Idea to Merged Code

Every stage has one job for the agent and one clear decision for a human. Notice that no code gets written until both the product goal and the technical plan pass inspection.

1. **Product design:** An agent drafts the product document and a clickable prototype, a second agent reviews that draft, and you approve **product intent before code**.
2. **Tech design:** An agent writes the technical design from the approved product document, a second agent reviews it, and you comment and approve **design fit before build**.
3. **Implementation:** A worker agent builds the feature from the approved design, opens a pull request, and you decide **branch readiness before review**.
4. **Agent review:** A review agent checks the pull request against the approved design and sends back fixes, so you only inspect work that already clears the automated pass.
5. **Live review:** You open a preview deployment in your browser and confirm **preview behavior before merge**.
6. **Done:** The code merges, build notes are saved, and you approve **card closure**.

Use this table as a quick reference for who owns each handoff on your line.

| Stage | Agent does | Human decides |
| --- | --- | --- |
| Product design | Drafts the product document and prototype; a second agent reviews it | Approves the product before any code |
| Tech design | Writes the technical design from the approved product; a second agent reviews it | Comments, then approves the design |
| Implementation | Builds from the approved design and opens a pull request | Decides whether the branch is ready for review |
| Agent review | Checks the pull request against the approved design and requests fixes | Reviews only work that passes the agent check |
| Live review | Deploys a preview of the change | Tests the change in the browser and approves it |
| Done | Merges the work and records the notes | Confirms the card can close |

> Agents draft and check. People decide.

That split keeps your team in charge of product direction and code quality without asking engineers to hand-type every boilerplate file. When something looks wrong at station two, you fix a paragraph of text in minutes instead of rewriting five modules later.

## Routing Work Between Agents and Senior Developers

Sending every ticket to an agent will not make every engineer faster. A [randomized study of 16 experienced open-source developers](https://arxiv.org/html/2507.09089) completing 246 tasks found that allowing early-2025 AI tools increased completion time by **19%** rather than reducing it. The same paper notes a separate analysis of 2,755 projects and 1,699 developers where AI mainly sped up less-experienced programmers while senior contributors saw productivity fall by an average of **19%** from extra review and maintenance work.

Other large evaluations show real speedups when the task and setting fit. A [three-experiment study of 4,867 developers](https://economics.mit.edu/sites/default/files/inline-files/draft_copilot_experiments.pdf) found generative AI code assistance raised completed tasks by **26.08%** on average (with a standard error of 10.3%), along with a **13.55%** increase in weekly commits and a **38.38%** jump in weekly builds. Because results varied across companies, teams can't treat [AI coding agents](https://loupe.ac/blog/ai-coding-agents) as a blanket replacement for every assignment.

The practical answer is to route each card by three factors: how clear the task is, how big the blast radius in the repository could be, and how expensive the review will be for a senior engineer.

### Matching Each Task to the Right Owner

Think of task routing like sorting parts before they enter the factory floor. Simple, repeatable pieces go to automated machines, while delicate custom assemblies stay on a skilled bench.

| Task type | First owner | Why |
| --- | --- | --- |
| Small, clear bug fix in a familiar repository | Agent, with a human review | Scope is bounded and the review is quick |
| New feature with an approved design | Agent builds, senior reviewer checks | Design gives clear limits, review checks fit |
| Large refactor across many files | Developer leads, agent assists | Errors spread widely and review cost is high |
| Security, payments or privacy changes | Developer leads, human sign-off | Mistakes carry high risk |
| Prototype or throwaway script | Agent | Low risk and fast feedback matter most |
| Unclear requirements | Human first | Agents need clear context to succeed |

Senior engineers lose time when they spend an hour untangling a messy 20-file agent patch they could have written cleanly in half an hour. Keep them focused on architecture, high-risk domains, and tough reviews where their repository knowledge saves hours.

### Keeping Parallel Workers Out of Each Other's Way

Good routing still breaks down if two agents edit the same files at once or work from stale assumptions. We recommend a worktree script that the bridge runs before each worker starts, so workers run side by side in their own checkout instead of sharing one. That way, one broken experiment never pollutes another branch.

Context hygiene matters just as much as branch isolation. A worker sees only what you push, so you must read the lifecycle file, correct the guesses, and commit it before the agent starts. If your test command or build rule is wrong in that file, every worker will trip over the same mistake.

Stick to one clear rule when assigning cards: send bounded, well-described tasks to agents first, and keep unclear, high-risk, or familiar expert work with people.

## Automated Checks Before Human Review

Public benchmarks are a helpful starting point, not a promise for your codebase. On [SWE-bench Verified](https://www.swebench.com/verified), a human-validated subset of 500 real GitHub issues in real repositories, OpenAI reported that GPT-4o resolved **33.2%** with a strong agent scaffold compared with **16%** on the original benchmark. Because results shift so much with task curation and scaffolding, every repository needs its own automated acceptance harness before a human ever opens a diff.

Here are the six automated checks that should sit between an agent's code and a human reviewer's time.

![A checklist showing six automated processes for software development before a human review takes place.](https://media.loupe.ac/blog/cfca52f7-7bb5-4b5b-8bd9-f1bf1a4af92b/ai-coding-workflow-automated-checks.jpg)

### Six Automated Gates for Every Pull Request

Put these six gates in order so cheap, fast failures stop bad patches early. When any gate fails, the error log goes back to the coding agent for a fix, not into a teammate's inbox.

1. **Consistent environment setup:** Runs the exact same dependencies and config every time, catching "works on my machine" failures before tests even begin.
2. **Isolated branch or worktree:** Gives each task a clean sandbox, preventing merge collisions and stray files from unrelated work.
3. **Unit and integration tests:** Confirms existing features still work and new behavior passes the acceptance criteria.
4. **Lint and type checks:** Enforces your team's style rules and catches mismatched data shapes at compile time instead of in production.
5. **Security scans:** Flags known vulnerable packages, unsafe patterns, and leaked secrets early, which is essential when learning [how to secure AI-generated code](https://loupe.ac/blog/secure-ai-generated-code).
6. **Design-conformance agent review:** Uses a second agent to compare the changed files against your approved technical design, catching missing requirements or unapproved extras.

> **Inspection rule:** Never let a human reviewer act as a linter, type checker, or test runner. If a machine can catch a mistake, make the machine send it back to the agent first.

### Repo Setup Checklist and Health Signals

You can copy this baseline setup into any active repository to build your acceptance harness:

- **Pin Your Runtime and Setup Script:** Commit one deterministic command that installs packages and prepares a clean test database.
- **Wire Up Fast Local Checks:** Put unit tests, linting, and type checking in your CI pipeline and expose the same commands in your repo config so workers can run them locally.
- **Add Static Security Scanning:** Block pull requests that introduce hardcoded credentials or high-severity dependency flaws.
- **Require a Design Reference:** Link every pull request to its approved technical design so the review agent has a clear spec to check against.

Once those gates run on every pull request, watch five operational numbers: **pass rate on first execution**, **defect escape rate**, **fix-round count**, **token or API cost**, and **hours to merge**. Together, they show whether your agents are shipping reliable changes under your real constraints or just burning tokens on plausible-looking drafts.

## Human Checkpoints and the Metrics That Prove They Work

AI coding tools are now standard across engineering teams. In [GitHub's 2024 enterprise survey](https://github.blog/news-insights/research/survey-ai-wave-grows/) of 2,000 software-development-team respondents across the United States, Brazil, India, and Germany, more than **97%** reported using AI coding tools at work. With adoption that wide, the expensive failures rarely look like broken syntax. They look like clean, passing code that drifts away from what your users needed.

Human checkpoints are the safety net that catches drift while it's still cheap to fix.

![A woman checking a list at a checkpoint on a path leading toward a product goal flag.](https://media.loupe.ac/blog/fddc555d-ab95-49f4-bf00-0cc8e4921773/ai-coding-workflow-product-planning.jpg)

### Three Human Checkpoints and Hard Guardrails

You don't need a human watching every keystroke an agent types. You need sharp human eyes at three specific gates:

- **Product intent before design:** Read the product document and click through the prototype to catch scope creep, wrong business rules, and missing edge cases before anyone plans code.
- **Technical design before build:** Check the proposed architecture for security and privacy risks, data-model flaws, and gaps against the approved product document.
- **Live preview before merge:** Click through the running change in a real browser to verify that the actual behavior matches the approved design, not just the test suite.

Pair those human reviews with hard command guardrails so an eager worker can't bypass your process. For instance, a Claude Code hook blocks `git add -A`, `git add .`, `git commit -a`, `docker compose` in a worktree, `gh pr ready`, and `gh pr merge --admin`. Blocking those commands keeps agents from sweeping up stray files or force-merging work without a person signing off.

### Metrics That Show Your Checkpoints Are Holding

Faster code generation doesn't automatically mean faster, safer software delivery. Google's [2024 DORA report](https://cloud.google.com/blog/products/devops-sre/announcing-the-2024-dora-report) found that a **25%** increase in AI adoption was linked to a **7.5%** improvement in documentation quality, a **3.4%** improvement in code quality, and a **3.1%** increase in code-review speed. Yet the same research associated higher AI adoption with a **1.5%** decrease in delivery throughput and a **7.2%** reduction in delivery stability, pointing to weak delivery fundamentals and stressing small batch sizes and strong testing.

That gap is why you must measure the whole cycle with solid [AI agent observability](https://loupe.ac/blog/ai-agent-observability) instead of counting lines of generated code. Track these five numbers and watch for their warning signs.

| Metric | What it shows | Warning sign |
| --- | --- | --- |
| Hours to merge | Total time from start to merged code | Rising over several weeks |
| Fix rounds per card | How often work returns after review | More than two rounds on routine tasks |
| Merge rate | Share of agent pull requests that get merged | Falling below the team's usual level |
| Cost per finished card | Model and API spend per completed task | Cost rising without faster delivery |
| Defect escape rate | Bugs found after merge | Any rise after a workflow change |

If hours to merge creep up while fix rounds climb, your specs are probably too vague or your tasks are too big. Tighten the input at the product and tech design gates rather than asking reviewers to work harder at the end.

> If a person on your team can't explain what a change does and why it's safe, that change isn't ready to merge.

## A Small Feature From Idea to Merge

Seeing a workflow on paper is one thing; watching a real feature move through it makes each checkpoint click. Say your team needs to add a password reset email to a web app. Here is how that card moves from a two-line request to production code.

![A pencil sketch of an AI robot reviewing a password reset email for safety and accuracy.](https://media.loupe.ac/blog/e1cb29a6-65ff-4af0-a995-efbbdcc1e9a7/ai-coding-workflow-password-security.jpg)

### Design and Technical Sign-Off Before Code

**Stage 1, Product design:** An agent drafts the product document for the password reset flow along with a clickable prototype of the request form and confirmation screen. A second agent reviews the draft and flags a missing error message for invalid email formats. Then the **human checkpoint** happens: the product lead reads the draft, notices the agent assumed a 24-hour link expiry window, and shortens it to a tight expiry time before a single line of code gets written.

**Stage 2, Tech design:** Another agent reads that approved product document and writes the technical design, covering hashed single-use tokens, the transactional email template, and a strict rate limit on reset requests. A review agent checks the plan against the product doc and confirms every user state is covered. At the **human checkpoint**, a senior engineer verifies the hashing method and rate-limit rule, leaves one clarifying comment, and approves the technical design.

### Build, Fix Round and Live Preview

**Stage 3, Implementation:** A worker agent spins up in an isolated branch, implements the endpoint and email template from the approved design, runs the test suite, and opens a pull request. The implementation worker writes build notes tagged `build-notes` so any reviewer can immediately see which files changed, which commands ran, and why each decision was made. The developer confirms the branch is ready for review.

**Stage 4, Agent review:** A second agent compares the pull request diff against the approved technical design and catches a real miss: the endpoint sends reset emails without the required rate limit. The card automatically returns to the worker for a fix round instead of wasting a human reviewer's morning. The worker adds the rate limiter, writes a new test proving repeated requests get blocked, and responds to the review finding with evidence under a "Review answers" section, which the next agent review checks and passes.

**Stage 5, Live review:** We recommend preview deployments, a dedicated URL for each pull request, so you can review the change with the live review widget. At this **human checkpoint**, a teammate opens the preview URL, triggers a reset email, and clicks directly on the submit button to leave one note asking for clearer label text. The worker updates the copy, checks pass again, and the human approves the preview.

**Stage 6, Done:** The pull request merges cleanly into main, and both the `build-notes` and review answers stay archived on the card for future maintainers. The owner confirms the card can close.

Look at the final scorecard for that feature: one human correction before code, one automated fix round caught by the review agent, one tiny copy tweak in the browser, and a merged feature that matches the approved design.

## Start With One Checkpoint This Week

You don't need to build a six-stage factory on Monday morning. Teams that try to overhaul their whole process at once usually abandon it before Friday. Pick one predictable task type, like small bug fixes in a single repository, and put one clear human checkpoint in front of the agent.

### Your Two-Week Starter Plan

Run a tight experiment for two weeks so you have real evidence from your own codebase instead of guesses.

1. **Write down the design rules for one task type:** List the boundaries for a small bug fix, including which folders are off-limits, what tests must pass, and what a good pull request description looks like. Commit that file so every worker reads the same rules.
2. **Turn on the basic automated gates:** Make sure unit tests, linting, type checks, and a preview deployment run automatically on every agent branch before a person gets pinged.
3. **Track two numbers on every card for two weeks:** Record **hours to merge** and **fix rounds** for each finished task without adding extra dashboards or heavy ceremony.

At the end of two weeks, review those two numbers with your junior and senior developers. If fix rounds stay low and hours to merge drop, add your next checkpoint, such as requiring an approved technical design on small features. If review time rises, adjust your routing rules so tricky tasks stay with humans first.

> Steady, reviewed progress beats the fastest first draft every single week.

If you want one system designed around this staged approach, Loupe is a software factory for coding agents that runs on your own terms, with your agents, your machine, and your rules. Starting with one checkpoint, one task type, and two tracked numbers will tell you inside a fortnight whether an **AI coding workflow** saves time for your repository and your team.

---

Ready to replace ad-hoc prompting with a clear, inspectable workflow? Loupe connects the coding agents already running on your machine to a board-based review system with built-in product design, technical design, dual-agent review, and live browser previews. Explore how to run coding agents under your own rules by visiting [Loupe](https://loupe.ac).
