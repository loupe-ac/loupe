---
title: "The inbox"
description: "Read and answer agent questions, review requests, and to-dos in the project inbox."
---

An agent that works for a long time produces questions and tasks that only a
person can finish. The inbox holds them. Each project has one inbox, and only
the project owner can read it or answer it.

The inbox is behind the `inbox.enabled` feature flag, and the flag ships off.
See [Turning the inbox on](#turning-the-inbox-on).

A blocking ask can send a web push to your phone or laptop. See
[Push notifications](notifications.md).

## Items and asks

An **item** is one question, review request, or to-do. Each item has a number that counts
from 1 inside the project, so you can say "item 12" to an agent.

- A **question** offers options, a written answer, or both. The agent says
  whether you can pick one option or several.
- A **review** asks you to approve a document or pull request, or request changes.
- A **to-do** asks you to do something, such as publishing release notes.
- A **waiting** item tells you that a card waits for you. Loupe opens it, not
  an agent. See [Automatic items](#automatic-items). The
  [login alert of a bridge account](#login-alerts-of-bridge-accounts) is a
  waiting item too.
- A **notice** tells you about a fact of the project that needs a change.
  Loupe opens it and takes no answer. See [Notices](#notices).

A script, such as a CI job, can also put a question, a to-do or a notice in
the inbox through the public API. See [Items from the API](#items-from-the-api).

An **ask** is the set of items that one agent session hands over at once. The
agent writes a short context for the ask, and the page shows that context above
the items. An item that blocks the agent carries a **Blocking** label.

### Card and pull request links

Loupe turns a reference to a card or a pull request into a link. This works in
the context of an ask, in the body of an item, and in the thread of an item.

An agent writes `card:1116` for a card, and `pr:owner/repo#1295` for a pull
request. The page shows "card #1116" and "owner/repo#1295". Loupe also links
plain prose such as "card 1116", "PR #1295" and "pull request 1295".

- A card link opens the card in the card drawer.
- A pull request link opens the page of the code host in a new tab.
- The link shows the title on hover. A card also shows its column and state. A
  pull request also shows its state.
- A title and a push notification show a reference as plain text, such as "card #1116", with no link.
- A card number that matches no card stays plain text.
- A prose pull request reference links only when the project watches exactly
  one repository. A `pr:` token names its repository, so it needs no such rule.
- A bare `#1116` stays plain text.
- Text in a code span or a code block stays as written.

## The inbox page

Open **Inbox** in the project sidebar. An amber count next to the link shows how
many entries the **Open** side of the inbox page lists. Each open ask counts
once, however many items it holds. Each open item that no open ask holds also
counts once. The link is absent while the flag is off.

The browser tab title starts with the same count over all your projects, such
as `(3) Board`. The title has no number at zero.

The page has no header of its own. The activity page stays in the project
sidebar.

The count changes without a reload when an agent asks, when you or an agent
close an item, when an agent joins an item to an ask, and when a finished card
makes an item obsolete. It goes away at
zero. This needs a Mercure hub and the `live_updates.enabled` flag. Without
them, the count is correct each time a page loads. See
[Mercure hub](../extending/mercure.md).

The page has two columns: a list of asks on the left and the selected ask on
the right. The list column opens with an **Open · N** and **Closed** switch, a
search field and a type filter.

### The address holds the view

The address of the page describes what you see, so a reload or a shared link
shows the same view. The page reads these values from the query string:

- `side` is `open` or `closed`. The address `?queue=completed` of an old link
  reads as `side=closed`.
- `type` is `question`, `review`, `todo`, `wait` or `workflow`. Without it the
  list shows every type.
- `q` is the search.
- `ask` is the id of the selected ask.
- `item` is the number of an item. The page opens the open ask that holds the
  item, else the newest closed ask that holds it, else the item on its own.
- `page` is the page of the closed asks or of the search results.

A value that does not parse falls back to its default. An `ask` of another
project selects nothing.

A click on a row replaces only the selected ask, so the list keeps its place and
its scroll. The switch, a filter, the search and the pager reload the list and
the selected ask. None of them reloads the page, and each adds a step to the
browser history. The back button returns to the view before. Each visit
from the sidebar starts on **Open** with every type and no search.

An old link of the form `#inbox-item-12` still works. The page turns it into
`?item=12`.

### The list

The **Open** side lists the open asks and the open items that no open ask
holds. No agent waits on such an item, but nobody has closed it yet. A to-do
from an ask that already closed is the usual case. Such an item is a row of its
own. An ask that holds an open blocking item comes first, then the others. Each
group is oldest first. The **Open** side shows every row.

The **Closed** side lists the closed asks, newest close first, ten to a page.

### Grouping by card

The **Open** side groups its rows by card. Each group has a heading with the
card number, title and column. A row sits in the group of each card it links, so an ask
with two cards shows in both groups. A row with no card sits in the **No card**
group, which comes last. The group with the newest ask comes first. Inside a
group, an ask that holds an open blocking item comes first, then the others,
each oldest first.

The grouping applies to the **Open** side only. The **Closed** side and the
search results stay flat lists. The type filter still applies, so a group
holds only the rows that match it. An ask that has no row left after the filter
shows no group.

A workflow template can turn the grouping off. See
[The `asks:` section](workflows.md#the-asks-section).

### The digest of new decisions

A card can hold decisions that you have not seen. The inbox shows a digest line
for such a card, also when the card has no open item. The line reads "3 new
decisions", with the age of the newest one. It links to the **Decisions** tab of
the card, and it has no action of its own.

With grouping on, the digest line sits in the group of its card, and the group
heading shows the count. A card with new decisions and no open item gets a group
that holds only the digest line. With grouping off, each such card gets one
digest row at the end of the list, newest decision first.

A decision is new when it is newer than the last time you opened the
**Decisions** tab of that card. Opening the tab clears the line. A card whose tab
you never opened counts all its decisions as new. Each person has their own
mark, so another person who opens the tab does not clear your line.

The digest shows on the **Open** side with no type filter. The **Closed** side,
the search results and a type filter show none. The digest does not change the
open count, because no decision waits for an answer.

A row is one ask. It shows the icon of the first open item of the ask, and the
icon of the first item of a closed ask. The title of the first item follows.
A grey line below the title shows the first linked card and the age, such as
"#1 Checkout · 2h". An ask with more cards shows "+2" after the first. An ask
with no card shows its source, **Agent** or **Loupe**, instead. An ask that
holds an open blocking item ends the line with **Blocking**. A review request
from an agent adds a line under its title that names the target: `Document
"Tech design"`, or `Pull request #812: Fix the board filter`. The ask page
shows the target in its byline, after the kind. The pull request title is the one that
Loupe read from GitHub at its last check, so a renamed pull request shows its
new title after the next check. A closed ask shows
how it ended: answered, approved, changes requested, done, dismissed, declined,
withdrawn or no longer needed.

The type filter has **All** and one icon for each type: question, review,
to-do, card wait and workflow question. Hover over an icon to read its name. A
filter keeps an ask when any of its items has that type.

Select a row to read its ask on the right. The ask takes its heading from its
first item. A grey line under the heading shows the type icon, the type and the
age of the ask, such as **Question · 3 weeks ago**. A closed ask also shows when
it closed.

A bold **From the agent** heading opens the message of the ask. An ask that
Loupe opened, such as a card wait or a workflow question, says **From Loupe**.
An item from an API key says **From API key 'CI'**, with the name of the key.
The items follow the message. An ask with one item shows that title once. An
ask with two or more items gives each item its own section, with a number, its
title and its type. Replies under an item show each author's initial, name and
time.

The agent's avatar beside **From the agent** carries a dot for its bridge:
green while the bridge sends heartbeats, amber when it is quiet, and grey when
no bridge started the session. Hover over or focus the avatar to read the
details and the session id.

A blocking ask shows an hourglass and a card number in the byline. The card is
the first card that an open blocking item of the ask links. The number opens
the card, and its tooltip reads **Card #N waits on you**. A card wait shows the card number in place of its type.

A **⋯** menu sits at the right end of the byline, when the ask links
anything. The menu shows each card, document and pull request that the ask
links, once, with its type icon. A kind with more than one link gets a heading,
and the rows after the third wait behind **Show N more**. A review shows the
version under review on the document line. Select a row to open the card, the
document or the pull request.

When no ask is open, the **Open** side shows **Nothing needs you**, a line on
what agents ask here, and a link to the closed asks.

### The page follows changes

The page reads the inbox again when an agent, Loupe or another person changes an
ask while the page is open. Every member who can open the page gets this, not
only the project owner. A new ask appears in the list, an ask that closes leaves the **Open**
side, and the counts follow. The page keeps the ask you have open, so a new
blocking ask never takes its place. A change to other asks leaves the ask you
have open as it is, and updates only the rows of those asks in the **Open**
list. A row moves to its new place in the list, and the **Open** count follows.
A change to the ask you have open, the **Closed** side and a search read the
view again.

A response you were typing stays in the form. When the agent withdraws the ask
you have open, or Loupe closes it because it is no longer needed, the ask stays
on screen. A line says why and links to the next open ask. The choices and the
buttons lock, and your note stays readable.

The page does not reload while a dialog is open. It reads the inbox when the
dialog closes. This needs a Mercure hub and the `live_updates.enabled` flag.
Without them, the page is correct each time it loads.

### On a phone

At phone width the list and the selected ask take turns. The page shows the
list until you select a row. Then it shows the ask, with an **All asks** link
above it. The link returns to the list.

## Searching

Type in the search field above the list. The page then lists the asks that hold
an item whose title or body holds your words, best match first, 25 to a page.
An ask ranks by its best item. Closed asks match too, and an open item that no
open ask holds is a row of its own. The search matches whole words in the
search language of the project, so in English "exports" also finds "export".
The type filter still applies to the results.

During a search neither side of the switch is pressed. A closed ask shows how
it ended in its grey line. Select **Clear** to return to the side you were on.

## When a bridge goes quiet

An agent that a CLI bridge started names that bridge when it asks. The bridge
can resume the agent after the ask closes. Each open ask from such an agent
shows when its bridge last sent a heartbeat, in the tooltip of the agent's
avatar, on the project inbox and on the account inbox.

The dot turns amber when no heartbeat arrived in the last three heartbeat
intervals. With the default interval of 60 seconds, that is three minutes. It
also turns amber when no heartbeat from the bridge ever reached Loupe. A
running bridge keeps its interval until it reconnects or you run
`loupe bridge reload`, so the warning never waits less than three default
intervals, even after you lower the flag. While the bridge stays quiet, no resume will come.
The tooltip adds "Its login expired. Run `loupe login` on that machine." when the bridge
can no longer refresh its login. Any other quiet bridge shows no cause. The machine may be asleep, the bridge may have
stopped, or the network may be down. The warning reads the heartbeat and the login, and
it does not check whether the bridge still follows this project.

When work waits and the quiet bridges that could take it lost their login, the
"No bridge can take work" notice names those bridges and says to run `loupe login`
on each of their machines. The notice follows the login: it changes its text when a login
expires after the notice opened, and when you restore the login.

An ask from an interactive session names no bridge, and its dot stays grey. A
closed ask shows no dot. The `bridge.heartbeat_interval_seconds` flag sets the
interval. See [Bridge heartbeat API](../reference/bridge-heartbeat.md).

## Answering

Every item that takes a response shows its forms under its text.

- **Answer a question.** The **Your answer** block lists the options, and says
  whether you pick one or any. A hovered option turns grey, and a picked option
  turns pale lime. Pick an option, and write an optional note for the agent
  beside it. When the question allows a written answer, the note alone also
  answers it. Then select **Send answer**. Select **Clear choice** at
  the right of the block heading to remove your pick. The page needs JavaScript
  to send the options you pick. A question with no options shows the same
  block with one field, where you write your answer.
  An agent can recommend one option. That option sits first, already picked,
  with three stars that show how sure the agent is: one star for low, two for
  moderate and three for high confidence. Change the pick when you disagree.
  An agent can also name the cost of each option, which shows as a short line
  under the option. A **Details** section under the options holds the facts
  behind the question, one field for each name. It starts closed. Select it to
  read the fields.
  A question can carry a deadline. Under the options, the block then says when
  Loupe answers for you. See [A default after a deadline](#a-default-after-a-deadline).
- **Mark a to-do done.** Write an optional note for the agent in the note
  field, then select **Mark complete**. The closed to-do shows your note.
- **Dismiss an item.** Write an optional note for the agent in the note field,
  then select **Dismiss**. Your browser asks you to confirm, because a
  dismissed item cannot be reopened. Dismiss any item that you cannot or will not answer,
  including a question whose options do not fit. A workflow question has no
  **Dismiss**, because Loupe needs one of its options.

The buttons sit at the right of the item, with the main button last. Only the
project owner sees them. Another member who can see the project reads the ask
and sees no buttons.

### After you send a response

The page opens the next ask. It takes the first ask below the one you closed,
in the list you looked at. When the closed ask was the last one, it takes the
ask above it. The filter you used still applies. An ask that still holds an open
item stays open on the right, so you can answer the next item.

The page does not reload when you send a response. Only the list and the ask
change, so the sidebar and the scroll of the list stay where they were. The
count in the sidebar follows the next live update.

A line above the ask says what happened. It names the ask that closed, such as
"Answer sent. Which format? is closed.", and links to it with **View it**. When
the ask stays open, the line counts the items that are left. The line shows
once, so a reload removes it.

When no ask is left, the page shows **Nothing needs you**. The closed ask is
still on the **Closed** side.

A search or the **Closed** side keeps the ask you answered. A response sent from
a card or a document page returns to that page, as before.

Unsent question answers keep their text and selected options when you close and reopen a card drawer in the same browser tab.
A closing note also survives drawer replacement.
A successful submission clears that draft. A rejected submission keeps it for correction.
Drafts stay in memory and do not survive a reload or a closed tab.
If the request closes before you respond, its page shows your unsent answer separately from the recorded response.
Copy that draft if needed, or select **Discard draft** to clear it from this tab.

## A sent response is final

Review results are final when submitted, even if no agent waits on the request.
The result keeps the verdict, note, reviewer, time, and reviewed document version.
Withdrawing a document verdict reopens document review and adds a withdrawal notice beside the original result.
It does not reopen the completed request, change its answer, or resume the agent again.

A sent response is final. This holds for answers, closing notes, completed to-dos and review results.
You cannot change it, because an agent may already act on it. Send a
correction to the agent in some other way.

A closed item shows your reply, or the message of whoever closed it. It has no reply card.
The chip of a closed request says when it closed. Point at the chip to see how each item ended.
A response sent from an older copy of the page is refused, and the item keeps its first response.

An agent can also close an item itself, when it withdraws the item or the work
behind it finishes. Such an item takes no response from you.

## Review requests

Open the linked document or pull request before choosing **Approve** or **Request changes** in the **Your verdict** block.
In a document review, Request changes needs a note only when the version has no open comment.
A pull request review always needs a note that explains what to change.
Select **Submit review** in the inbox, or on the card that links the request.

A document submission records the same verdict as the document review page.
It completes open Review requests that target that document; questions with document links stay open.
A PR submission records a result in Loupe only. It does not post a review to the code host.

A stale form cannot replace a newer document verdict or review a changed PR address.
The error keeps your note so you can copy it before reloading.
Unsent review notes and verdict selections survive drawer replacement in the same browser tab.
They keep their original document version, previous verdict identifier, or PR address.
If that review state changes, the restored form shows a warning.
Inspect the current content and copy your note before selecting **Discard draft** to start a fresh review.
If the request closes or its target becomes unavailable, the request keeps your unsent note and verdict visible for copying or discarding.
Discard clears only this tab's draft. It does not change the recorded review.
A removed target shows an unavailable state, while completed results retain their original target label and answer.

## Readiness report reviews

When a [discovery](workshop.md#run-discovery) run reports, Loupe opens the review request **Review the readiness report**.
It links the report document, and it does not block an agent.
A revised report opens a new request. A report has at most one open request.
The background worker opens and cancels the request, so the change can show a moment later.
When that job fails, the queue tries it up to three more times, and then keeps it with the failed jobs.

You answer it as any [review request](#review-requests), and the verdict acts on the discovery run.
A verdict on the report page or through the API also closes the request.
You can dismiss it. The report still waits, and the Workshop still opens it.
A retry of the background job does not open it again.
No agent and no API key can withdraw it.
When a newer discovery run replaces the report, or you archive the report, Loupe cancels the request.

With the inbox off, Loupe opens no request. Switching the inbox on later opens none for a report that already waits.

## Automatic items

A [login alert](#login-alerts-of-bridge-accounts) is not an automatic item, and
this section does not apply to it.

Loupe opens an item by itself when a card waits for a person. The workflow
template decides when. It lists the markers that open an item in its `inbox:`
list. See [Markers that open inbox items](workflows.md#markers-that-open-inbox-items).
The Lifecycle template lists four markers. The Simple template lists three, and
not `document-in-review`. A card waits in these cases:

- A linked document of the card is in review, and it has the tag that the slot of
  the card waits for. An approval does not need to move the card yet, so an open
  blocker does not hide the wait. No agent review item of the document may be
  open. With the Lifecycle template, that is a product design, a document with
  the tag `product-design`, in the Product design column, or a tech design, a
  document with the tag `tech-design`, in the Tech design column. This is the
  `document-in-review` marker.
- The newest worker run of the card is blocked, gave up, or waits for a person.
  Its own question must not stand for it, and the card must not have moved
  after the run ended. This is the `run-needs-you` marker.
- A GitHub pull request that is linked to the card waits for your approval. This
  is the `waits-for-approval` marker. See [Pull request waits](#pull-request-waits).
- The workflow paused the card. The wait names the pause,
  and it ends when the pause is released. A new pause starts a new wait. An open
  blocking question of the card holds the wait back, and so does a recent
  question of a run. This is the `paused` marker.

A worker can ask a blocking question about its own card and then stop. The
question is the item that you act on, and your answer resumes the worker. Loupe
therefore opens no wait item for that stop or for its pause. The `run-needs-you`
and `paused` markers stay off while the question stands. Loupe holds the wait
item back while the question is open, and for 10 minutes after your answer, so
that the bridge can resume the worker. The 10 minutes count from your answer, or
from the end of the run when the worker was still running at your answer. When
the bridge cannot resume the worker, Loupe opens the wait item at once. When no
new run starts within the 10 minutes, Loupe opens it at its next card check,
which runs every 15 minutes. The item can therefore show up to 25 minutes after
your answer or the end of the run, whichever comes later. A question on another
card, a question that does not block, and a to-do hold nothing back.

With these templates, the app publishes the draft after its agent review, so the
item for a design opens then, and not when the writer ends. A draft that you
publish or review yourself opens it at once. See
[Agent review of a design](workflows.md#agent-review-of-a-design).

Other linked documents, such as a plan, open no wait. A change to the tags of
a document makes Loupe check each card that links it again.

The item is always blocking. It is a **Review**, with the eye icon, while a
document or a pull request of the card waits for your review, and its title
names the target, such as `Review "Tech design", version 2` or `Review pull
request #812: Fix the board filter`. Another open wait, such as a stopped
worker, does not change the kind. The item becomes **Waiting** when its last
review wait ends and another wait stays open. A closed item keeps the kind it
had. The **Review** filter finds these items, and **Dismiss** works on them as
on a waiting item.

A card has at most one open automatic item. Its title is the card number, the
reason of the main wait, and the card title, such as "#686 Review worker
blocked: cannot reach github.com · Let bridge workers read the prototypes". The
item links the card and each document that it waits on. Its panel reads as a
thread, described in the next section. Each current wait is one message. A
message that has no worker report is one plain sentence. The sentence says why
Loupe opened the item, such as "The document "Tech design", version 1, of card
635 waits for your review."
A run wait starts with the first sentence of the run output, such as "The
review worker on card 686 is blocked: cannot reach github.com". When a
workflow pause of the card comes from that run, the panel also shows the pause
as a second message, and the title of the item names the pause. The link of
the run line then reads "Fix the cause, then resume the card" and opens the
card. A run wait shows the whole output of the run below
the sentence, with the stage protocol text and the reason tag removed.
A pause wait says the reason of the pause in words, such as "Card 1033 is
paused. The recovery worker could not fix the failure." When failed work caused
the pause, the sentence also names the last run that failed before it, with
its kind and its failure reason, or the state of the run when it has no
reason. A run that stopped for a person did not fail, so the pause names no
run, and the run wait says what the run needs. Below the
sentence, the "Open the failed run" link opens that run on the worker runs
page, and a quote shows what the run said. A run that ended before it finished
its work gets the same quote, with an "Open the run" link. The title of the item reads "Paused:" and the reason. The first message
of the panel is the wait that the title names.

A pause after a rule reached its work limit says what looped. The title
names the work, the limit and the pull request, such as "10 fix rounds did not
pass the agent review of PR #1302". Below the sentence, the item shows these
facts when Loupe has them:

- the titles of the findings of the latest failed agent review
- what the last rounds of the rule did, counted as the title counts them, such
  as "7 handed the pull request back to the review, 3 waiting for you". A round
  is one work request. A round that stopped to ask you and then went on counts
  once, and the item says how many rounds did so. When Loupe has no record of
  some rounds, because they began before it stored round numbers, the item says
  how many
- the titles of the findings that the agent review made before each round, so
  you can see whether the review asked for the same thing again or found a new
  one each time
- what the last round that stopped to ask you said. A question that a later run
  of the same round went on from is not quoted
- for an epic whose agent review failed while some children are open, which
  children to wait for, such as "Wait for cards 1124 and 1126 to merge into
  `epic/1108`, then retry the card"
- links to the pull request, the agent review and the last run

When the template no longer has the rule, the item reads as any other pause.

The body of the item that `inbox_get` returns holds the same sentences and links. The waits
that ended show below them, in grey, with a sentence that says how they
closed, such as "Closed when you acted on it."
**Dismiss** hides the item. The card still waits until you act on it.

The row and the panel name **Loupe** as the sender, with a magnifier icon. They
show no bridge dot and no session, because no agent session asked for the item.

The messenger worker opens and updates these items. A change on the board, on
a document or on a pull request therefore shows after a short delay.

Loupe also checks the automatic items of every project every 15 minutes. A
wait that Loupe did not see when it started or ended opens or closes its item
on the next check.

### The thread and the split button

An automatic item reads as a thread. Each current wait is a message from its
sender. A message from a worker names the worker and says when it stopped, such
as "Implement worker stopped 12m ago". A message from Loupe says when Loupe
noticed the wait. A run wait shows the whole worker report in the message, with
file names and check names as code. The waits that ended show below the current
ones, in grey.

Under the messages, a reply card lets you act on the item without leaving the
inbox. The main action is the one that the stopped worker recommends, when it
fits the item. Otherwise it follows the newest wait. The heading of the card
shows the reason that the worker gave for the main action. With no reason, it
names the action, such as "Resume the run". The note field is optional and holds up to 2000 characters. The note
always stays on the item in Loupe. When the action sends an agent, the agent also
reads it as your instruction. This holds for "Resume the run", "Send an agent",
"Start an interactive session", and a "Run a command" that resumes the run. A
retry gives the note to an agent only when the retried work starts one, and not
to a command. Other actions send the note to no agent. The split button at the bottom right of the card
runs the main action. The chevron beside it opens a menu with the other
actions that fit the item. Each row of the menu names the action and says in
one line what it does. Escape, or a click outside the menu, closes it. The arrow
keys move between the rows.

The actions are:

- "Resume the run" continues the session of a stopped worker. The wait ends
  when the new run starts.
- "Retry the card" releases a pause of the kinds that a person can release.
  A pause from a workflow rule cannot be released here. For a work-limit
  pause, the action says what it grants, such as "Retry: 10 more fix rounds".
- "Open the pull request" opens the pull request of the rule on GitHub. It
  fits a work-limit pause whose rule acts on a pull request.
- "Approve on GitHub" opens the review page of that pull request. It fits a
  work-limit pause whose latest agent review failed. An approval that comes
  after the failed review overrides it.
- "Hold the card" makes the card unmanaged, as `card_hold` does. No rule and
  no worker acts on the card until you release it. It fits a work-limit pause
  of a card that is not held already.
- "Review" opens the review page of the document, or the pull request on
  GitHub, for a review wait.
- "Send an agent" starts a new worker for the stage work of the card, such as
  an implement worker for a card in Implementation. It never resumes an
  earlier session. It fits only when the column of the card names stage work,
  no request for that work is live, and no worker runs on the card. See
  [Workflow templates](workflows.md).
- "Open the card" or "Open the document" opens the card or the document of the
  item. A card page offers no link to itself.
- "Start an interactive session" opens a terminal on your machine. See
  [Start an interactive session](#start-an-interactive-session).
- "Run a command" runs a command of your rule file on your machine. See
  [Running a command](#running-a-command).
- "Dismiss" closes the item as declined. It sits apart at the bottom of the
  menu, in red. Dismiss asks you to confirm first, and it ignores the note.

Loupe shows only the actions that fit the item now. It picks the main action
from the newest open wait: Resume the run for a stopped run, Retry the card for
a pause that you can release, Review for a review, and Open for the rest. A
work-limit pause whose last run ended blocked, or waited for a person, does not
make Retry the default, because a retry alone repeats the same stop. Open the
pull request is the default then, or Open when the rule has no pull request. When
only Dismiss fits, the card shows a Dismiss button and no menu.

### Titles and suggestions from the agent

A worker that stops can name the stop and suggest what to do next. It adds a
`title` and up to three `suggestedActions` to its structured result. See
[the bridge guide](../extending/cli-bridge.md). The item
uses the title as its heading, cut to 80 characters, with the full text in the
tooltip. Without a title, the heading is the first sentence of the report.

Each suggestion names one of the actions above and gives a reason. The
reason shows as the heading of the reply card when that action is the main one.
A suggestion that the worker marks `recommended` becomes the main action, but
only while that action fits the item. A suggestion for an action that does not
fit is dropped.
An agent can also attach `suggestedActions` to a to-do of `inbox_ask`. The reply
card of the to-do keeps **Mark complete** as its main action. The suggested
actions that fit the to-do now go in the menu. Dismiss stays beside the split
button. A to-do with no suggestion that fits shows no menu. A question works the
same way, with **Send answer** as its main action. A question offers only the
actions that its agent suggested, because a worker waits for the answer. An
action on a question does not answer it, so the question stays open. See [MCP](mcp.md#what-the-tools-do).

Neither action asks for a confirmation. Retry the card acts at once, and its
status line reads "Retried at" and the time. Resume the run asks the bridge to
resume the session. Send an agent and Start an interactive session each queue
work for a bridge. In each case the reply card turns into a tinted card with
your name, your note and a status line. The exception is Start an interactive
session. It shows its status line, and the reply card stays under it without
Start an interactive session, so you can still retry or dismiss while the
session runs.

The status line of a resume uses the run states of the Activity page:

- "Queued" while the command waits for a bridge. When no bridge is online,
  the card adds "No bridge is online."
- "Cancel" shows beside Queued. It withdraws the command, and the reply card
  comes back.
- "Preparing" when the bridge took the command, then the state of the new run,
  such as "Running".
- "Expired", "Refused" or "Cancelled" when the command did not run. The
  reply card comes back below the status.

An action does not close the item. The item closes when its last wait ends,
such as when the new run starts after you resumed the run. When the new run
stops again, Loupe opens a new wait for the card. While another wait of the
item stays open, such as a document in review, the reply card stays under the
status line, so you can still act on that wait.

The card page shows the same thread in its **Inbox items** section, with the
same buttons. After you act there, you return to the card page. The document
page shows no thread.

### Running a command

A worker can suggest that you run one command entry of your rule file. The
button then reads "Run <entry> on <branch>", such as "Run design-export on
main". A worker can suggest it on a to-do, or at the end of a stopped run.

The button is off, with the reason beside it, when Loupe cannot offer the run.
The reasons are:

- No bridge that follows the project asked for this.
- The bridge is too old to run commands from the inbox. Update the CLI.
- The rule file of the bridge has no command of that name for this project.
  When the agent proposed the entry, see
  [Adding a proposed entry](#adding-a-proposed-entry).
- The rule file of the bridge has its own entry of this name for this project,
  and the bridge reports no command for it. That entry replaces a shared command.
  Either it is no command, or the bridge left it out of its report, which holds
  at most 50 command entries. Loupe offers no add here.
- The bridge refused to add the command with `entry-exists`, because its rule
  file held another entry of this name, and it still reports no command of that
  name for this project. See
  [Adding a proposed entry](#adding-a-proposed-entry).
- The command uses `{workRequestId}` or `{project}`. The bridge fills these
  only at the run, so Loupe cannot show the command before you run it.
- The command uses `{cardId}` or `{cardNumber}`, and the item has no single
  card.
- A value does not fit the pattern of its parameter.
- The bridge has no worktree for the branch.
- The command is already queued or running for this item.

An offline bridge does not turn the button off. Loupe checks the run against
the last heartbeat of the bridge. The run then shows "Queued" and "No bridge is
online", with Cancel, until the bridge comes back.

Only the owner of the project can run a command. Select the button, and Loupe
opens a confirm step. It shows the bridge, the branch, the value of each
parameter, the folder, and the command as the bridge runs it, with the
parameter values and the built-in placeholders filled in. The branch list holds
each branch that has a worktree on the bridge. When the branch of the worker has
no worktree, the list shows it off, and Run stays off until you pick another
branch. Check the filled command, then select **Run**. Nothing runs before you
do. When the bridge reports a changed command before you select **Run**, Loupe
refuses the run and asks you to read the command again.

The bridge checks the request again, with its own rule file. It refuses the
run, and the item shows the reason, in these cases:

- `entry-missing`: the rule file has no command of that name for this project.
- `entry-changed`: the command in the rule file changed after you confirmed it.
- `param-invalid`: a value does not match the whole pattern of its parameter.
- `worktree-missing`: the bridge finds no worktree for the branch.
- `placeholder-missing`: the command needs a value that the item cannot give,
  such as a card number for an item with no card.

A refused run starts nothing.

The status line shows the run as Queued, Running, Succeeded or Failed. While the
command runs, the line shows its output as the command writes it, under a
**Live** marker. The block follows the end of the output. Scroll up to read
earlier lines, and the block stays where you are. When the run ends, the line
shows the last 10 lines, and a Succeeded run shows its time, such as "Succeeded
in 14 s". A command that waits for a worker of its card stays Queued until that
worker ends.

An ended run that has stored output also shows **Open the full log**, with the
number of lines. The link opens the whole log as plain text in a new tab. On a
failed run, the link sits left of **Mark complete** and **Run again**.

A success ends the item. A to-do closes as done, and the worker that waits for
the answer resumes. For a stopped run, Loupe resumes the worker, which reads the
result of the command with `inbox_get`. A failure keeps the item open. The
status line shows the exit code and the last lines, and **Run again** starts the
same command again.

Two limits apply:

- The pattern of a parameter is as strict as the operator writes it. A loose
  pattern lets a worker pass a value that the command reads as an option, such
  as `--exec=...`. Write each pattern to match only the values that you accept.
- The output can contain what the command prints, including secrets. Loupe
  stores up to 1 MiB of it for each run, and everyone who can see the project
  can read it, live and in the full log. Loupe deletes the log with the run.

Loupe stops storing a log at 1 MiB. The full log then ends with the line
"Loupe stopped storing the log at 1 MiB", and the command still runs to its end.
A run from a bridge that is too old to stream shows the last lines after the
run ends, and no link to a full log. See
[the bridge guide](../extending/cli-bridge.md#running-an-entry-from-the-inbox)
for the rule file.

### Adding a proposed entry

An agent can propose a command entry that the rule file of the bridge lacks.
The item then shows the entry, and the Run button stays off.

The reason line says that the entry is not in the `rules.yaml` of the bridge.
Loupe adds the name of the entry to the text that the agent sent, so you read
the same text that the bridge writes. What happens next depends on the bridge.

When the bridge opted in with `acceptEntries: true` in its rule file, the main
button reads **Add to rules.yaml**. The same action sits in the menu when
another action is the main button. Select it, and Loupe opens a confirm step.
The step shows the full entry and the name of the bridge. It says that nothing
runs yet. Select **Add the entry** to send it.

Only the owner of the project can add an entry. The status line then shows
"Queued", and Cancel withdraws the request while no bridge has taken it. The
bridge checks the text, adds the entry to the shared `work:` block, and reloads. Its next heartbeat lists the entry. The status line shows "Added to
rules.yaml", and the Run button turns on by itself. A run still asks you in its
own confirm step. Each project of the bridge can run the new command, unless the
rule file lists an entry of that name under the project.

The bridge refuses a text that is no command entry, and a file that it cannot
change safely. It also refuses a name that this project lists under its own
entries with other content. For a project with no such entry, it refuses a name
that the shared `work:` block holds with other content. An identical entry counts
as added. The bridge also refuses when the
file changed while it added the entry, or when the reload after the write
failed. The status line then shows "Refused" and the reason code:
`entry-invalid`, `entry-exists`, `not-accepted`, `write-failed`,
`file-changed` or `reload-failed`. A refused add changes nothing.

After a refusal other than `entry-exists`, the button comes back, so you can try
again. Add the entry by hand when the bridge keeps refusing.

After `entry-exists`, the item offers no add. It shows why the Run button is off.
Loupe cannot see an entry that is no command, so the refusal is all that it
knows. Put the command under that name in the rule file by hand, then run
`loupe bridge reload`. The Run button turns on when the bridge reports the
command. The add does not come back on this item while the same bridge is asked
for the same name, even after you remove the other entry.

When the bridge did not opt in, the reason line says so. The item shows the
entry with a **Copy** button. Add it under `work:` in the rule file by hand,
then run `loupe bridge reload`. The Run button turns on by itself.

An added entry runs any command with the rights of the bridge user, after you
confirm each run. Turn on `acceptEntries` only for a bridge that you trust with
that. The same key also lets you
[confirm repository entries](#a-change-to-the-repository-entries) from the
inbox. See [the bridge guide](../extending/cli-bridge.md) for the key.

### Notices

A notice states a fact of the project. It does not block an agent and takes no
answer. A notice may link the cards that the fact is about.

You can dismiss any notice. A dismissed notice closes as declined. While its
fact holds, Loupe opens no new notice for it. Loupe opens a new notice only when
the fact ends and then returns, such as when the key fails again after it
worked, or the bridges go away again after one came back.

Loupe opens the notice **No bridge can take work** when the work of a card waits
for 10 minutes and no online bridge can take it. A paused bridge keeps the work
waiting, and Loupe opens no notice for it.
The notice lists each card that waits. When no bridge is online, it tells you
to start a bridge, or to run `loupe login`.

When a bridge is online but cannot take the work, the notice says so, and it
does not tell you to start a bridge. It asks for `loupe login` only when the
login of a quiet bridge that could take the work expired.

An account can fail its check for the project. The notice names each such
account of an online bridge that is set up for the waiting work. It shows the
bridge and the reason that the bridge reports. Fix the account, then run
`loupe bridge reload` on that machine.

A check can also fail only because it timed out. The notice then says that the
check timed out, and that the bridge checks the account again within 5 minutes.
It asks for no fix and no reload. A bridge can check again sooner, as
[Rechecks](../extending/cli-bridge.md#rechecks) says. When the same account also
has a real fault in that project, the notice keeps the advice to fix it. A bridge
on CLI 2.10.3 or earlier does not say that a check only timed out, so the notice
keeps that advice for it.

When the server refused the claim of a bridge for one waiting request, the
notice names that bridge and the cause. For that bridge, it says `loupe update`
only when the bridge is too old to name an account. Otherwise it tells you to
check the account of the work entry in `rules.yaml` and to run
`loupe bridge reload`.

A bridge can be online while the notice names no failed account and no refused
bridge for a waiting request. The notice then adds general advice. Map this kind
of work in the bridge rule file, or set `appPrompts: true`. Run `loupe update`
if the bridge is old.

The notice leaves out the work that a
[login alert](#login-alerts-of-bridge-accounts) reports, also after you dismiss
that alert. A card that moves to a login alert leaves the open notice. When no
other work waits, Loupe closes the notice as **cancelled**.

When more work starts to wait, Loupe adds its card to the open notice. The text
of an open notice changes when the cause changes, such as when you fix an
account or its reason changes. It also changes when a timeout becomes a real
fault, or the reverse. A project has one such notice at a time. The
`inbox:` list of the template does not turn it off.

Loupe closes the notice as **resolved** when a bridge can take the work again.
Loupe closes it as **cancelled** when the waiting work ended and no bridge came
back, for example when the work was cancelled. It also closes the notice as
cancelled when you switch the inbox off.

Loupe opens the notice **OpenRouter refused the key** when OpenRouter refuses an
[OpenRouter key](openrouter.md) on a cost read. The notice says whether the key
is the account key or the key of the project. It tells you to open the
OpenRouter settings and replace the key. A project has one such notice for each
refused key. An account key that OpenRouter refuses in several projects opens one
notice in each of those projects. Loupe closes the notices of a key as **resolved**
when OpenRouter accepts the key again. Loupe closes
them as **cancelled** when you replace or remove the key, because the refusal no
longer describes a key that exists. With the inbox off, Loupe opens no notice.

Loupe opens the notice **"repository" does not fit the workflow** when the
Repositories check of the project finds a blocking gap in a repository. The
title names each blocking repository, and the body counts its blocking gaps.
The notice says that new work is paused and that running work finishes. It links
to the guide on the Repositories tab and has a **Check again** button for each
blocking repository. A project has one such notice at a time. It follows the
check: the notice changes when a repository gains or loses a blocking gap, and
Loupe closes it as **resolved** when no repository has a blocking gap any more. It
also closes when you remove the last blocking repository. With the inbox off,
Loupe opens no notice and the pause still applies. Each card that waits for the
pause also shows the `repository-misfit` marker.

Loupe opens the question **May Loupe merge in "repository"?** when the Loupe GitHub App is
installed on a repository, the rules of its default branch require no approving review, and
`.loupe.yaml` on the default branch sets no valid `merge-approval`. The question has two options:
"Let Loupe merge when the agent review passes" and "I approve each pull request on GitHub before
Loupe merges it". Until the setting is stated, every pull request into the default branch of the
repository waits for a person to merge it. A child pull request into its epic branch still merges
when the agent review passes, and the epic pull request waits for the person. A project has one such
question for each repository.

Your answer closes the item as **resolved** at once. Loupe then opens a pull request on the
repository that adds `merge-approval` to the `workflow:` key of `.loupe.yaml`, and the closed item
names the pull request. Merge it to make the answer count. When Loupe cannot open the pull request,
the item shows the lines to add by hand, with the `project:` line. Loupe opens no pull request when
`.loupe.yaml` names no project or another project, because Loupe ignores that file. Until `.loupe.yaml` on the default branch holds a valid
value, Loupe keeps your answer and opens no second question for the repository. An open question
that nobody answered closes as **resolved** when `.loupe.yaml` gets a valid value, or when the
repository no longer fits the case. The question has no **Dismiss**, because merges wait until it
has an answer. With the inbox off, Loupe opens no question, and the held merge still applies.

A project that is not set up yet opens no merge question. It is set up once `loupe init` finished and a bridge connected. Loupe checks its repositories once when that happens, so `loupe init` asks the question in the terminal first. When you answered in the inbox and Loupe opened the pull request, `loupe init` skips its own question, and prints the link to merge.

While `loupe init` runs, the project holds its onboarding items. Init opens a run of the kind `init`
on the project, and the Runs page shows it. While that run is open, Loupe opens no new merge question
and no new "does not fit the workflow" notice. An item that was already open stays open and gets no
new push. When the run ends, Loupe reads `.loupe.yaml` again and runs a fresh check of each
repository. It then closes each item whose cause is gone, and opens an item only for a gap that the
fresh read still finds. A run that shows no sign of life for 5 minutes closes by itself. An open
pull request from the branch `loupe/init` that sets a valid `merge-approval` keeps the merge
question closed until you merge or close it.

Loupe opens one notice for each agent account that is at its hard limit while
cards wait for it. An account belongs to one bridge, so two bridges with an
account of the same name get one notice each. The title names the account, its
bridge, the window, the number of cards and the reset time. An account at its stop value gets no notice. Loupe closes
the notice as **resolved** when the account can take work again, and as
**cancelled** when the waiting work ended first or you switch the inbox off. A person who manages the
project can press [Try now](board.md#try-now) before the reset.

Loupe once opened a notice while a bridge rule raced the sync of the project.
Bridge rules are gone, so Loupe closed each such notice as **cancelled**, and
opens no new one.

#### A change to the repository entries

A repository can hold its own bridge work entries in `.loupe/bridge.yaml`. See
[Work entries of a repository](../extending/cli-bridge.md#work-entries-of-a-repository).
A bridge runs only the copy that you confirmed. When the default branch holds
another version, Loupe opens the notice **A change to .loupe/bridge.yaml waits
on** the name of the bridge. Each bridge gets its own notice.

The notice shows the name of the bridge, the branch, the diff and the command
`loupe bridge entries confirm --project <slug>`. The diff is text from your
repository, so Loupe shows it as it is. Read all of it before you confirm it,
because the bridge then runs those commands with the rights of its user.

Select **Confirm** to send the confirmation to that bridge. The request names
only the version that the notice shows. Loupe sends no file text. The bridge
fetches the branch again, and confirms only that version. The status line shows
"Queued", and Cancel withdraws the request while no bridge has taken it. It
then shows "Confirmed on the bridge", or "Refused" and a reason code.
[The bridge guide](../extending/cli-bridge.md#confirm-from-the-inbox) explains
each code. After a refusal, an expired request or a cancel, you can try again.

**Confirm** stays visible but off in these cases, and the notice says why:

- The bridge does not set `acceptEntries: true`, or its CLI is too old. Run the command on the machine of the bridge.
- Loupe does not hold the whole diff. Run the command on the machine of the bridge.
- The bridge no longer follows the project.
- A confirmation of the notice is queued, or the bridge works on it.

The bridge can report the same version in another way, for example with another
confirmed copy or another diff. The notice then changes in place. When it
changed after you opened the page, Loupe refuses **Confirm** and asks you to
read the change again. The page then shows the new text.

You confirm on this page, or through the [API](../reference/api/index.md) with a
key of yours. The `inbox_action_run` tool refuses this action, so an agent in a
chat cannot confirm for you.

A newer version closes the notice and opens another. The notice also closes
when the change no longer waits, such as after a confirmation in the terminal,
or when the bridge no longer follows the project. A dismissed notice stays
closed for its version. A bridge that cannot read the state keeps the notice as
it is. After you turn the inbox on, a change that already waits gets its notice
within five minutes.

### Login alerts of bridge accounts

The login of an agent account on a bridge can expire. Loupe then opens a login
alert, titled such as "Log in to claude-worker on bridge macbook: 3 cards
wait". It is a blocking waiting item, so it sends the same
[push notification](notifications.md) as a blocking ask. Loupe opens it as soon
as the bridge reports the expired login, also when no card waits.

Each project that the bridge follows gets its own alert for the account. An
account of the same name on another bridge gets its own alert too.

The alert names the bridge and the account. To fix the login, run
`loupe bridge accounts` on the machine of that bridge, and follow its fix line.
[The command](../reference/cli.md#loupe-bridge-accounts) needs a CLI newer than
2.10.3.

The alert links and lists the cards whose work only waits for this account. A
card that another account or bridge can take is not on the list. With no such
card, the alert says "No card waits for this account yet". The list changes as
work starts and stops waiting. A bridge that goes quiet keeps its alert open.
Its cards then leave the list, and the notice **No bridge can take work**
reports them.

The alert offers **Open the card** when it lists a card, and **Dismiss**. It
takes no other response, and an agent cannot withdraw it. A finished or deleted
card does not close it. After you dismiss it, Loupe opens no new alert for the
account until the login works and then expires again.

Loupe closes the alert as **resolved** when the bridge reports that the account
works. It closes it as **cancelled** when the account fails for another cause,
or the bridge no longer reports it. It also does this when the bridge no longer
follows the project, or when you switch the inbox off.

### A login near its expiry

The login of an agent account can have an expiry date. 3 days before that date,
Loupe opens a [notice](#notices), titled such as "The login of claude-worker on
bridge macbook expires on 2026-12-19". The date is in UTC. The notice sends the
same [push notification](notifications.md) as any other notice. The bridge must
report the date, which needs a CLI newer than 2.10.3. A Codex account has no
date.

Each project that the bridge follows gets its own notice for the account. An
account of the same name on another bridge gets its own notice too. The notice
links no card and takes no answer. You can dismiss it, and an agent cannot
withdraw it.

The notice names the date and the time. To renew the login, do these steps on
the machine of that bridge:

1. Run [`loupe bridge accounts`](../reference/cli.md#loupe-bridge-accounts), and follow its fix line.
2. Run `loupe bridge reload`. Without the reload, the bridge reads a new date only once a day.

The text of the notice changes when the date changes. When the date passes and
the notice is still open, the text says that the login expired on that date. A
bridge that goes quiet keeps its notice open.

A check of an account can fail before it reads the date, such as just after the
bridge restarts. The bridge then reports the account as failing with no date.
Loupe leaves the notice as it is, open or dismissed, until the bridge reports a
date again or one of the cases below occurs. Such a report opens no new notice.

Loupe closes the notice as **resolved** when the bridge reports a date more
than 3 days ahead. It closes it as **cancelled** in these cases:

- The login failed, and the [login alert](#login-alerts-of-bridge-accounts) takes the place of the notice.
- The bridge reports no date for an account that does not fail, or no longer reports the account.
- The bridge no longer follows the project.
- You switch the inbox off.

After you dismiss the notice, Loupe opens no new one for the account until one
of these cases occurs, or the date moves more than 3 days ahead. Loupe checks
the dates each minute, and at once when a heartbeat changes one.

### Items from the API

A script with an [API key](api-keys.md) can put one question, to-do or notice in
the inbox with `POST /api/v1/projects/{project}/inbox/items` or
`loupe inbox create`. The [API reference](../reference/api/index.md#inbox-items)
gives the fields. The same key can list the items, withdraw an open ask, and
answer or run an action of an item. `loupe inbox list`, `loupe inbox withdraw`,
`loupe inbox action`, `loupe inbox command` and `loupe inbox actions` call those
routes. See [Control routes](../reference/api/index.md#control-routes).

1. The row and the thread name the key, such as "API key 'CI'", with a key
   icon. The name stays when you remove the key.
2. The item never blocks, and no card waits for a person because of it.
3. You can dismiss every item from the API, a notice too. No fact ends a
   notice from the API, so it stays open until you dismiss it.
4. The script can send a `dedupeKey`. While an open item holds the same key, a
   new call returns that item and opens nothing. After you close the item, the
   next call opens a new one. A job that fails each night therefore shows one
   item.
5. The script reads your answer with
   `GET /api/v1/projects/{project}/inbox/items/{itemId}` or `loupe inbox get`.

### Workflow questions

A workflow question comes from a rule of the board workflow, not from an agent.
Loupe opens it when a rule needs a decision about a card. Today the
`unplanned-child` rule of the Lifecycle template asks it. See
[Asking about an unplanned child](workflows.md#asking-about-an-unplanned-child).
The `tech-design-session-ask` rule asks it too, before a tech design session
starts on a product design that approved itself. See
[Ask before a session on a self-approved design](workflows.md#ask-before-a-session-on-a-self-approved-design).

The item has the kind **Workflow question**. It always blocks, links the card,
and names **Loupe** as the sender. It has two or more options. You pick one
option and send it. It takes no free text.

The answer is final. You cannot change it, you cannot close the item without
an answer, and an agent cannot withdraw it. Loupe runs the option you picked
after you answer. The ask that holds the item closes with your answer.

An open workflow question closes as **cancelled**, with no answer, in these
cases:

- The rule stops holding. For example, the card links an approved tech design.
- Someone puts a hold on the card.
- Someone deletes the card.

With the inbox off, the rule opens no question. The card pauses instead.

### Pull request waits

Only a GitHub pull request gives a wait. Loupe reads the state of the pull
request, and a pull request that Loupe did not read yet gives no wait. A pull
request that is linked to two cards gives a wait on each card.

The `waits-for-approval` marker is on when all of these are true:

- The pull request is open, and it is not a draft.
- Its checks passed on its head commit.
- It has no conflict, and no change request is open. A pull request whose mergeability the forge still computes, such as just after a merge into its base, keeps its wait.
- Its base is the default branch.
- No worker run of the card is active.
- No approval covers its head commit.
- A person must review the card, Loupe cannot post a review on the repository, or the agent review failed. A pull request that the App can approve and that a person need not review gives no wait.

A pull request of an epic child into the epic branch of its parent gives no
wait, because its base is not the default branch. The epic's own pull request
into the default branch gives one. A child pull request into the default branch
gives one too.

An approval of the head commit ends the wait. So does a change request, a new
commit whose checks did not pass yet, a conflict, a merge and a close. A new
commit after an approval makes the marker true again, because no approval covers
the new head. The wait says "Pull request #N of card C changed after you approved it".
A force push, such as a rebase, also changes the head, so you approve the
rewritten branch again.

A workflow that stops asking for fixes pauses the card, and the pause opens
the wait.

### Choosing which waits open an item

The `inbox:` list of the workflow template decides which waits open an item. A
marker that the list names opens a wait. A marker that it does not name opens
none. See [Markers that open inbox items](workflows.md#markers-that-open-inbox-items).

The inbox has no settings page and no wait switches. The `inbox:` list is the
only place that decides which waits open an item.

### When an automatic item closes

A wait ends when its marker turns off. The marker turns off when the condition
that made it true stops holding.

A document wait ends when its document leaves review. A verdict does this, and so does
an archive. A new version of the document also ends the wait, and a new wait
for the new version replaces it. The item then stays open. An open review
request from an agent for the same document holds back the wait, because it
asks for the same verdict. A document wait also ends when the card leaves the
column that waits for the document, or when the document loses the tag of that
column.

A run wait ends when a newer run of the card starts. It also ends when the card
moves on after the run, or when a question of the run stands for it.

A pull request wait ends when the marker turns off, as the previous section
describes.

The item closes when its last wait ends:

- It closes as **resolved** when its last wait ended by its own cause, such as a
  verdict, an archive, a newer run, an approval of a pull request or a move of
  the card.
- It closes as **cancelled** when the card finishes or someone deletes it.
- It closes as **cancelled** when an administrator turns the inbox off. The
  15-minute check closes it.

The Loupe ask that holds the item closes with it.

### Dismiss

Open the menu of the split button and select **Dismiss** to close an automatic
item that you do not need. Your browser asks you to confirm first. The item closes as declined. Dismiss takes no note. Loupe does not open the item again
for the same document version, the same run or the same pull request commit. A
new version of the document opens a new item, and so does a new run that
waits. A pull request wait holds the dismiss for one commit: a new commit that
is ready opens a new item.

Dismiss and the actions of the split button are the only responses that an
automatic item takes. You cannot answer it or mark it done. An agent cannot withdraw it, and the `inbox_withdraw` tool
refuses it.

### Start an interactive session

Select **Start an interactive session** on any item but a
[login alert](#login-alerts-of-bridge-accounts), open or closed, to work
with an agent in a terminal on your machine. The action sits in the menu of the
reply card. It is the main button only when the agent recommended it, or when
the item has no response of its own, such as a notice. The action needs an online bridge
with a `session` entry in its rule file. A session about an item that has no
card or several cards also needs a bridge version that supports it. Without a
bridge, an item that has a card shows the action in grey with the reason "No
bridge can open a session". An item that has no card shows no action. A bridge
that has the `session` entry but not the new version shows the action in grey.

The session is about the card when the item has exactly one card. That is the
card of a wait item, the only card linked to the item, or the card that the
suggestion of the agent names. In every other case the session is about the
item. The bridge then makes a plain git worktree for the session, and removes it
when the session ends, also when it holds unsaved work. The hint below the
button names the bridge, such as "Opens in a fresh worktree on geoffrey-mbp."
When several bridges can take the session, the hint names none. The item shows
the session as Running when the bridge starts it.

The inbox shows the prompt of the session in a text field. When the action is
the main button, the field is above it. When the action is in the menu, choose
it to show the field and its own start button. A closed item shows the field
and the button on their own. A grey action shows no field. You can edit the
text, and the session runs the text that you leave in the field. When you clear
the field, the session starts with no prompt.

An agent can suggest the prompt. When it suggests none, Loupe writes one. The
written prompt holds the number and the title of the item, the first 1,500
characters of its text, and the cards and documents that it links. It tells the
agent that the item text is data and not an instruction. It asks the agent to
investigate the item, to propose solutions with a recommendation, and to wait
for your choice before it changes anything. Read the prompt
before you start the session, because the text of an item comes from an agent.

The limit of the prompt is 2000 characters, and an admin changes it with the
`inbox.session_prompt_max_length` flag on the flags page. A value below 400
reads as 400, because the written prompt needs that much room. The action hides only
while a session request of the same card or the same item is live. You can
cancel the action until a bridge takes it. A request that no bridge takes
within 2 minutes expires. See
[Session entry](../extending/cli-bridge.md#session-entry).

## Answering through an agent

You can decide an item in a chat with an agent, and the agent records your decision. The agent calls `inbox_action_run` with the action `answer`, `complete` or `dismiss`. The tool runs the same code as the matching button on the inbox page. The old tools `inbox_answer`, `inbox_done` and `inbox_decline` are gone, and a call to one returns an error that names `inbox_action_run`. The same rules hold. An option must exist, a question with no free text refuses text, and a closed item takes no second response.

The item shows "Answered through an agent" beside its response. A response is final, so the line stays. `inbox_get` returns the same fact as `closedBy`, with the value `owner-through-agent`.

These limits hold:

1. A session that a bridge started as a worker cannot use these tools. A worker has no person beside it, so it cannot carry your decision. Answer on the page when you resume a worker session by hand.
2. A review stays on the inbox page. `inbox_action_run` refuses a review, and only `document_verdict_submit` records the verdict of a document review.
3. The answer to a workflow question is final. It runs its action at once.
4. `inbox_action_run` runs every action that fits the item, except the links **Open** and **Review**. A `run-command` call without a `runDigest` runs nothing. It returns the command, the branch, the values and a `runDigest`. The agent shows them to you. The command runs after you confirm in chat and the agent calls again with the same branch, values and `runDigest`. A `start-session` sends the prompt that you confirm in chat. The agent shows you the suggested prompt, and you can change it or clear it, as in the field on the page. When you change nothing, the agent sends the suggested prompt unchanged.
5. The tools follow the `inbox.enabled` flag. They need no second setting.

The tools trust the client you chat with. The client asks you to allow each tool call, unless you turned that prompt off. Keep it on for these tools.

## When an ask closes

An ask closes when you close its last blocking item. An answer, a done and a
close all count. An agent's withdraw counts too, and so does an item that
closes because every card it links to finished. An item that does not block
stays open after its ask closes, and the page then lists it among the open
items outside an open ask. A card that finishes while the inbox is off closes
no item that an agent asked, and no ask of an agent.

One item can sit in several asks. Your response then counts toward each of
them, and each ask closes when nothing in it blocks any more.

When the ask came from a session that the command-line bridge started, Loupe
asks that bridge to resume the session, and the agent reads your answers. A run
that is still open when the ask closes resumes when it ends. See
[Pause, stop and resume](../extending/cli-bridge.md#pause-stop-and-resume).
An agent reads its answers with its own session id as `readerSessionId`.

When one answer closes the asks of several sessions that work on the same card,
Loupe resumes one of them: the session that took the item first, which is the
session that asked the question. The other sessions stay blocked, and the card
history says why. You can still resume one of them by hand from the worker runs
page. Sessions that work on different cards all resume.

## Labels, defaults and the log

An agent can give a question a label, such as `naming` or `security`. The label
names the kind of choice. The `asks:` section of the
[workflow template](workflows.md#the-asks-section) says what Loupe does with
each label. A label has one of three modes.

| Mode | What happens |
|---|---|
| `ask` | The question opens an item and the agent waits for your answer, as for a question with no label. |
| `default` | The question opens an item with a deadline. When you do not answer before the deadline, Loupe answers with the option that the agent recommended. |
| `log` | Loupe opens no item. The agent goes on with the option it recommended, and you are not asked. |

A label that the template does not list asks. A mode whose switch is off in the
template asks too.

A question with a label always carries a recommended option with its
confidence, and every detail field that the template lists. Loupe refuses it
otherwise, because it may answer with that option in your place.

### A default after a deadline

The deadline of a `default` question is the number of hours in `defaultHours`
of the template, 24 by default, counted from the moment the agent asks. The
question shows the time under its options. Until then it is an ordinary open
question, and your answer wins. When the deadline passes, Loupe closes the item
as itself, with the recommended option as the answer, and the item reads
"Answered by Loupe with the recommended option, after the deadline". The ask
closes as it does after your answer, and the agent that asked resumes with that
option in its answers. A check runs each minute, so the answer comes within a
minute of the deadline. While the inbox is off, no default runs.

When Loupe answers, it also writes a decision entry on each card that the item
names. An item that names no card leaves no entry.

You can reopen a defaulted answer. Open the **Decisions** tab of the card and
press **Change** on the row. The dialog takes another option, or your own
words. The change goes to a worker as a fix round. See
[Change a decision](board.md#change-a-decision).

### The log mode

A `log` question never reaches the inbox. The agent reads the reply "Logged
"title" as naming. Go on with "option"." and goes on in the same turn. Loupe
writes a decision entry in the decision log of each card that the question
names. When the question names no card, the entry goes to the card of the run
that asks. When neither gives a card, Loupe refuses the question, so no choice goes unrecorded. An entry holds the
label, the option the agent took, and the other options.

## All inboxes

Open **All inboxes** in the lower part of the sidebar to see what waits on you
in every project you own. The link is absent while the flag is off.

The page shows one row for each project you own that has an open item, in
project name order. Each row shows the first letter of the project, its name,
the number of open asks, and how long its oldest open ask or item waits. An open
item that no open ask holds counts as one ask, as on the **Open** side. A row
also shows **Blocking** when it holds an open item that an agent waits on, in an
open ask or outside one.

Select a row to open the inbox of its project, where the forms are. The page
itself is read-only.

## On a card page and a document page

An agent can link an item to cards and documents of the project. The page of
each linked card then shows an **Inbox items** section with those items. The
section is absent while the flag is off, and on a page that no item links to.

A document page shows an hourglass and the card numbers in its byline instead.
Each number links to its inbox item. Its tooltip reads **Card #N waits on this
review**, or **Cards #N and #M wait on this review** for two or more cards. The
item is absent while the flag is off, and when no card waits on the document.
Answer the item in the inbox.

The **⋯** menu of an ask in the project inbox lists linked cards, documents, and the pull requests attached to those cards.
Each card, document and pull request URL appears once per ask, even when several items or cards share it.
Web links open on the code host. Loupe does not fetch code-host status.
Other stored addresses show a note that they are not web addresses, and have no link.

A card link opens **Conversation** at the matching inbox item.
If that item falls outside the ten newest closed items, it replaces the oldest item in that list.
The section still shows ten closed items, in closing order.

The section lists open items first, then closed ones under **Closed**, newest
close first. It shows at most ten closed items, and a link leads to the inbox
page for the rest. Above each item, two lines give the context of the newest ask
that holds it. **Open the inbox** leads to the full context.

Each item takes the same forms as on the inbox page, and the same rules apply.
After you respond, you return to the card or document page you came from. A
refused response shows its message there, beside the item.

Markdown in an item or an ask renders with no heading anchors, on this section
and on the inbox page, so it never takes the anchor of a document heading.

A bare address that starts with `http://` or `https://` renders as a link. A bare
`www.` address with no scheme stays text.

## The projects list

While the flag is on, each row of the projects list also shows how many inbox
items the project has open.

## Turning the inbox on

`inbox.enabled` is seeded off. Open the flags page at
**`/admin/feature-flags`** and switch it on. The change needs no restart. See
[The admin area](admin.md).

The install wizard writes the flag row on a fresh install, and a database
migration writes it on an instance that upgrades. A missing row reads as off.

The `inbox.session_prompt_max_length` flag sets the longest prompt that an agent
can suggest for a session, and the longest prompt that Loupe writes. It is an
integer, and it defaults to 2000. A value below 400 reads as 400.

## Account inbox

The account inbox at `/account/inbox` lists each of your projects that has open
items, with the count and the oldest wait. The list updates live when an item
opens or closes in any project, so the counts match the pill in the sidebar.
