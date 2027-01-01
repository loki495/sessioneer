# UI

A mobile-first UI: `/` is the dashboard, `/session` the session page and
`/archived-session` the archived view. The previous (classic) UI was removed;
its URLs answer 404 (git tag `classic-ui-final` marks the last state). The old
page URLs `/v2`, `/v2/session` and `/v2/archived-session` redirect to the plain
ones (query kept), and the JSON endpoints (`/action`, `/history`, `/archived-history`,
`/fragment`, `/archived`) also answer under `/v2/` for scripts cached before the rename. The other
JSON `*.php` endpoints are the API the pages call. Push notifications and Quick
Prompt session links open `/session`. A session card opens the session page, an
archived row the archived page. The file views (plan, todo, uploads) live in the session page's
details sheet.

## What it is made of

| Piece | Where |
|---|---|
| Routes `/`, `/session`, `/archived-session`, the redirecting `/v2*` page URLs, and the JSON `/history`, `/archived-history`, `/fragment`, `/archived`, `/status.php`, `/action` | `src/routes.php` |
| Pages, poll fragment, paged archived list, lazy health panel, history, JSON action endpoint | `src/lib/Controllers/UiController.php` |
| Render helpers (card, counts, archived and bare rows, session page) | `src/lib/Views/UiView.php` |
| Templates | `src/partials/ui/` |
| Design tokens and the dashboard's styling | `public/css/ui.css` (hand-written, no build step) |
| Session page styling | `public/css/ui-session.css` (uses the same tokens) |
| History search page (`/history-search`) | `UiController::historySearch()`; `UiView::history_search_page()`; `src/partials/ui/history-search.php` |
| Attention page (`/attention`, `/attention-count`) | `UiController::attention()`, `attentionCount()`; `UiView::attention_page()`; `src/partials/ui/attention*.php`; `public/js/ui-attention.js`, `ui-attention-badge.js` |
| Loose ends page (`/loose-ends`) | `UiController::looseEnds()`; `UiView::loose_ends_page()`; `src/partials/ui/loose-ends.php` |
| Project status page (`/project-status`, `/project-status-data`, `/project-timeline`) | `UiController::projectStatus()`, `projectStatusData()`, `projectTimeline()`; `UiView::project_status_page()`, `project_status_html()`, `project_timeline_html()`; `src/partials/ui/project-status*.php`, `project-card.php`, `project-timeline.php`; `public/css/ui-project-status.css`; `public/js/ui-project-status.js` (plain ES5) |
| Dashboard behaviour (tabs, filters, polling, actions) | `public/js/ui.js` (plain ES5) |
| Session-flow band (rotation and wait decisions) | `public/js/ui-flow.js` (plain ES5, mounts on `[data-flow-host]`) |
| Session page behaviour | `public/js/ui-session.js` (transcript, polling, prompts, footer; `public/js/ui-prompt.js` draws prompts and collects their answers, shared with the answer round) and `public/js/ui-session-sheets.js` (controls, details, files, search, viewers) |
| Sessions popup shared by the live and archived session pages | `public/js/ui-session-list.js` |

There is no framework and no build step. Browser push is subscribed from a
Notifications card in Settings (`push-notify.js`, which also keeps the CSRF token
the service worker needs to answer prompts from a notification).

## Design

### Select, send and schedule

Choose **Select** in the Sessions toolbar, select writable headless sessions in
any view, and open **Message…**. Selection survives filters and polls; Select
shown adds visible cards. The sheet checks current availability, optionally
includes working sessions or a list of other recipients, and sends one at a
time. Results distinguish sent, queued, skipped, failed and unknown replies.
Retry only targets known failures; check a session before retrying an unknown
reply. Stop prevents further sends after the current request.

**Schedule…** uses the same selection to queue one custom message at a chosen
local date and time. The sheet checks each conversation before confirmation,
then schedules one at a time and reports scheduled, already scheduled, rejected
or unknown outcomes per session. Stop prevents further requests. Check the
wake-up list before retrying an unknown result. Matching pending jobs are reused;
a changed conversation, unavailable job queue, stopped scheduler, or ambiguous
repeated clock-change minute is refused.

Choose **One minute after each session's own quota reset** instead of a time to
wake each session after its own agent and account resets (the first whole minute
after the reset, plus one minute). Each row shows that session's account, reset
and wake time; a session with no known future reset is shown as unavailable and
is not scheduled. The host checks the account and reset again before queueing and
refuses the request if either changed; the result shows the time actually used.

### Review sessions

**Review sessions** opens the New Session form with an editable review prompt;
choose the agent, model and working directory before starting. The prompt asks
the reviewer to inventory non-working sessions and recommend next actions using
available quota, context, claims and wake-up information. It instructs the
reviewer not to act on other sessions; the selected agent's permissions still
apply. Missing data and incomplete runtime coverage must be reported as unknown.
No session starts until the form is submitted.

If a review launch or its first message has an uncertain outcome, the form
shows a warning and, when known, a link to the created session. Check the
session list before explicitly allowing another launch. The launch record is
kept in the browser's server-side session, so the warning survives a reload or
navigation until you confirm with **I checked; allow another launch**. It does
not block launches from another browser or device.

### Saved messages

The send sheet and session composer offer **Saved**. Pick an entry to insert
its text, save the current text, or manage names, text, order and deletion.
Entries are shared between devices. Recipient-list entries are available only
in the multi-session sheet.

- **Tokens.** Every colour, radius, tap-target size and safe-area inset is a CSS
  custom property at the top of `ui.css`. Dark mode is the same set replaced
  under `<html data-theme="dark">`. An inline script in the layout sets it
  before first paint from the stored choice (Settings: match device / light /
  dark, kept in `localStorage`) or `prefers-color-scheme`. The Cool slate palette
  uses contrasting page, group and card surfaces with compact corner radii.
- **Desktop size.** From 1024px up the root font is 18px (every rem size scales with it), the centered
  column is 900px and sheets are about 700px wide, and the session bar's usage and
  context readout is larger. Below 1024px nothing changes.
- **Wide layout (1100px and up).** The dashboard is a sidebar (380px by default, resizable) and the open session shows beside it
  in one iframe of `/session?session=X&embed=1` (`public/js/ui-shell.js`, the `.ui-detail` pane). Clicking a
  card, or any link to `/session?session=X`, selects the session and pushes `/?session=X`, so reload, back and
  shared links land on it; `/?session=X&jump_line=N` and a standalone `/session?session=X` open the same
  shell, and `jump_line` is kept. In the sidebar the cards compress to dense rows: a one-line title with
  its star, pin and menu actions, then the age/status/context line and any project, wake-up or waiting
  chip; the full session name, folder, facts and preview stay hidden, and a blocked card keeps a
  two-line prompt with compact answer buttons. `embed=1` (also accepted on `/archived-session`) adds the `ui-embed` body
  class, which hides the back button; links to other sessions inside the pane are posted to the shell
  (`postMessage`) so the address stays in step. A session page that sends the pane to `/` (after archive or
  kill) makes the dashboard post `close`, which clears the pane instead of nesting the dashboard. The tab bar
  stays at the foot of the sidebar and is the view switcher: the session list stays in the sidebar, while
  Search, Archived and Status lie over the pane. With nothing selected the pane shows Status (usage, health,
  notifications). An archived transcript opens in the pane as `/archived-session?...&embed=1` under
  `/?archived=<conversation id>`, and a standalone `/archived-session` page moves there the same way. A page
  the pane is redirected to without `embed=1` (resume, rotate, archive) asks the shell to reload it embedded.
  "Take over in new session" closes the pane and opens the New session form in the shell. The `n` key, on the
  dashboard or inside the pane, opens the next session waiting on a prompt, wrapping at the end of the list;
  it does nothing while a field has focus or a dialog is open. Below 1100px the dashboard
  and session pages are unchanged, and `/?session=X` opens the full `/session` page. The width is one value
  in three places: the media query in `ui.css` and the query strings in `ui-shell.js` and `ui.js`.
  A drag handle (`#ui-resizer`) on the sidebar's right edge resizes it between 280px and 640px, always leaving
  400px for the pane. Arrow keys move it by 20px, a double-click restores 380px, and the width is kept in
  `localStorage` (`sessioneer.sidebarWidth`). Below 1100px the handle is hidden and nothing changes.
- **Navigation.** A bottom tab bar (Sessions, Search, Archived, Status; at the foot of the sidebar in the
  wide layout) with a
  badge for sessions needing input, a floating "+ New" button, and a Settings
  sheet. Sheets are `<dialog>` elements.
- **Depth.** Neutrals are slightly blue-tinted (page, card and inset shades differ), and one
  accent (`--accent`, with `--accent-soft` and `--accent-line` derived from it) draws
  structure: bar and footer rules, card and sheet borders, section titles, buttons and
  chips. Sheet headers stay fixed while the body scrolls. Each agent has a colour
  (`--agent-*`) used for its usage group tint. Starred sessions get a faint amber tint; pinned
  ones carry a blue pin
- **Cards.** One card per session: status dot and left accent (needs input,
  working, idle), title, the full session name in monospace under it, agent/account/runtime/worker chips, folder, age,
  context %, worktree, a one-line message preview. The name is the string agents use for the session
  (`claude-headless-20260101-1200`, a Codex thread id, `cc-…`), not the title, and the `...` menu has
  **Copy session name** for pasting into an agent. The agent chip also names the
  model and reasoning level the session is on ("Claude Code · Sonnet · high")
  when the agent reports them. A blocked prompt renders its
  question, its context and one full-width button per option. The whole card
  opens the session; star and the `...` menu (Rename, Copy session name, Take over for a terminal
  Claude session, Kill) sit above it.
- **Headless only.** `/` creates and resumes everything headless: there is no
  "Runs in" picker, an archived row has one Resume (it implies headless, for Claude
  `UiController` always passes `runtime=headless`), Antigravity (tmux-only) is not
  offered for new sessions, and nothing moves a session to a terminal. A session
  that still runs in a terminal (tmux; Claude or Antigravity) is listed and opened
  **read only**: a "Terminal, read only" chip, no composer, its prompt shown with every
  control disabled, and a note to take it over. Take over (card menu and session
  details) is the existing `switch_runtime` to headless; Claude only, since
  Antigravity cannot run headless.
- **Touch.** Controls are at least 44px, inputs are 16px (no iOS zoom), and the
  tab bar and sheets respect the safe-area inset.

## Data and actions

The page and its poll (`/fragment`, every 3s by default, paused while the tab
is hidden) call the host agent's `list` action. The poll
leaves the list alone while a card menu is open. Existing endpoints are reused
as they are: `/session_star.php`, `/session_rename.php`, `/session_tags.php`, `/answer_prompt.php`,
`/session_seen.php` (`session`; marks the newest transcript line seen), `/session_ask_dismiss.php` (`session`, `ask_id`; POST only, dismisses one open Codex ask), `/session_summary.php` (`session`; the on-demand summary), `/browse.php`, `/create_folder.php`, `/session_list_models.php`,
`/session_list_claude_profiles.php`, `/search_sessions.php`, `/quota.php`.

`POST /action` is the JSON action endpoint. It takes
`action` = `new`, `resume`, `switch_runtime`, `take_over`, `take_over_confirm`, `kill`, `kill_bare`, `cleanup`,
`install_hook`, `set_push_timer_interval`, `flow_rotate`, `flow_rotate_request`, `flow_continuation`, `flow_continue_rotate`, `flow_judge`, `flow_offer_dismiss`, `wake`, `wake_edit`, `wake_cancel`, `mark_all_seen`, `ask_context`, `away_set`, `away_clear` or `digest`, plus `csrf_token`, and answers `{ok, message, redirect?}`. `wake_cancel` (`job`) removes one scheduled wake-up through the host agent's `launch_wake_cancel`; `wake_edit` (`job`, `at`, `text`) replaces its time and prompt through `launch_wake_edit`; `away_set` (`until`, `note`) starts or updates away, `away_clear` ends it and returns the digest, and `digest` returns the digest; none passes a session snapshot to the page. `GET /wakes` lists them (`session`, `compact=1`) or, with `job`, returns one full prompt. `take_over` (a
bare process) answers with a redirect to the new headless session, or
`{needs_choice, pid, workdir, candidates, suggested_agent_session_id}` when the process
could not be identified (nothing is stopped yet); the page then shows a picker and posts
`take_over_confirm`. Both reach the host agent's `take_over_bare` / `take_over_bare_with_id`
with `runtime=headless`, so the final resume goes through the headless runtime, not a pane.
The four flow actions forward to the host agent's same-named action. `flow_rotate`
(`session`, `handoff_id`, optional `agent` and `profile`) starts the offer's receiver and
answers with a redirect to the new session; it refuses a handoff id that is not digits,
because a receiver is only started from a stored handoff. `flow_rotate_request` (`session`)
sends the `/rotate` turn to the idle source, so the source writes its own handoff and
starts the receiver; it refuses unless the source is idle and has a conversation id.
`flow_judge` (`session`) makes the one small model call for a close quota call and answers
`{flow}` with the decision. `flow_offer_dismiss` (`session`) dismisses the session's live
offer. `/action` has the same same-origin and CSRF checks as every other mutating endpoint.

Session tags appear as chips on dashboard cards and in the session page's
hierarchy row, including when there are no parent or child links. The dashboard
tag select filters cards by one tag; its options are rebuilt from each poll's
listed sessions and the selected value is retained. The details sheet includes
a Tags row and **Edit tags** action, which replaces the list using
comma-separated input. The New Session form accepts optional comma-separated
tags and sends them with the create request. For Claude it also has **Dibs task** (digits only, `task_id`) and **No task reason** (up to 200 characters, `no_task_reason`); a new Claude session with neither shows the no-task warning as a toast on the session page. Reviewer launches never warn. `POST /session_tags.php` accepts
`csrf_token`, `session`, `mode` (`add`, `remove` or `set`) and `tags[]`, returns
the host agent's JSON result, and forwards to `tags_set`; `POST /action` with
`action=tags` uses the same operation.

## The session-flow band

A session with a context or quota decision can show a band on its dashboard card. Reset-wait decisions can also
show on the session page and in its details sheet; the rotation chip is card-only. The band draws a decision the host agent has already stored: the `flow` the `list` overlay attaches to
an idle row whose cache is cold or whose context is at `CTX_GO_MAX` tokens or more, or the decision a live offer
carries when the row has none. The overlay reads stored Claude and Codex context snapshots in a batch, so an idle row at the context threshold gets a band even while its cache is warm. Missing or malformed readings stay unknown; this list path does not read transcripts or query live managers for context. Nothing is sent to the host and no model runs until someone taps a button.

A `ROTATE` decision draws one chip on the card ("Rotate: " and the reason) and no buttons; rotating is done in the session details Actions section,
with `/rotate`, `sessioneer --next` or the New Session form. The host actions behind the old buttons
(`flow_rotate`, `flow_rotate_request`, `flow_judge`) remain.

`PARK` and `WAIT` offer **Wait for reset** (dismisses the offer) and, below it, one **Wait for reset: AGENT PROFILE, in 2 h 5 min**
button per profile with a stored reset time. The page render asks the host for those times (`flow_resets`) only when
a band is `PARK` or `WAIT`. Each button carries `data-flow-wait-reset`, `data-agent`, `data-profile` and
`data-reset-at`; nothing is posted on render, poll or dismissal. A tap posts `flow_schedule` with `approved: true`
(set by `UiController`, never by the page), `expected_reset_at` (the host refuses it as stale only when it is more than 120 seconds from the stored reset) and one context: the offer's handoff id or plan id
(with the session's folder), else the session (a wake of its conversation). The band then shows the job id and time,
or the host's refusal. For a wake (an offer with no handoff or plan) only the session's own agent and profile get a button, because the host refuses a wake whose session runs under another account; a handoff or plan offers every profile. `WARM_TIGHT` is one chip carrying the reason, with no button.
`GO`, `CHECKPOINT`, `DONE` and `UNKNOWN` draw nothing. **Continue here** and **Wait for reset** dismiss the
offer, which removes every band of that session. The session page is served with `Cache-Control: no-store` so a
browser never shows a stale band or reset time.

A tap disables that band's buttons and marks it busy, so the dashboard's poll does not replace the band under the
tap. A failed action shows its message inside the band and removes the message after ten seconds, so the poll
resumes; a started receiver opens its new session, and a dismissed offer takes its band away. The thresholds are
in [cli.md](cli.md#context-quotas-and-rotation).

## Dashboard views

The Sessions tab has a three-way toggle: **Inbox** (the default), **Projects** and **List**. The device remembers
the choice and each section's open or closed state. The tag, agent and account filters, **Show worker sessions**,
**Hide idle unstarred** and the project focus apply to all three views. The host agent classifies every row (see the
Inbox boundary in `CLAUDE.md`); the page only places the server-rendered cards, so the three views share one poll and
one render path.

The **Filter current sessions** field searches the session name, title, project,
working directory, agent, full conversation ID, tags, current state or prompt,
and last-message preview as you type. It applies in all three views and survives
polls and view changes for the current page. Empty groups disappear. The separate
Search tab searches full transcript content, including archived sessions.
The other dashboard filters are under a collapsed **Filters** control; the search
field remains visible. The archived view has its own collapsed filter control.

**Inbox** shows an **Out of quota** section before Problems when any visible session has a
confirmed exhausted account quota. It splits those sessions into **Wake scheduled**
and **No wake scheduled**, regardless of their current status. The normal Inbox
classification is retained for counts and the answer round; project and list
views retain their existing grouping. An unknown quota reading does not put a
session in this section. Filters, including Hide idle unstarred, still apply.

The remaining Inbox cards have one section per non-empty bucket, titled `<label> (N)`, in this order. Each section has a contrasting status edge and its own surface; on wider screens, sections wrap side by side.

1. **Running** (`running`): working sessions. Starts collapsed.
2. **Problems** (`problem`): a turn error or an exhausted quota (exhausted sessions appear in **Out of quota** instead).
3. **Blocked on a prompt** (`needs_prompt`): a pending permission or question prompt, or an open Codex ask.
4. **Waiting on you to run something** (`needs_run`): an idle session whose status line starts with
   `Waiting on Andres to run:`.
5. **Waiting for your review** (`needs_review`): `Waiting on Andres to review:`, or a session on a plan the Attention
   snapshot has as ready to merge.
6. **Waiting on your decision or input** (`needs_decide`): `Waiting on Andres to decide:`, or the older
   `Waiting on Andres:`.
7. **Waiting** (`waiting`): a status line `Waiting on other work:`, a live waiting-on entry, a pending wake-up, or a
   flow decision of `PARK` or `WAIT`.
8. **Ready for you** (`your_move`): a status line that says the work is done, safe to archive or can continue in this or
   a different session, or a flow decision of `ROTATE`.
9. **Idle** (`idle`): everything else. Starts collapsed.

A session can wait for several things at once. Each line of `## Waiting on` may start with `run:`, `review:` or
`decide:` (no tag means decide). The card sits in one section, the first of sections 3 to 6 that applies, and shows a
chip with a count for every other kind still open, such as `Run (2)`. A prompt therefore outranks the other kinds; once
it is answered the card moves to the next one. These four sections sort the longest wait first.

The status line comes from the final reply, which the UI reads in the rule 1226 format: `## Result` first, optional
sections (`## Unverified`, `## Blocked by`, `## Decisions for Andres`, `## Waiting on`, `## Links`), and `## Status`
last. `## Status` ends with exactly one status phrase, below optional `Now:`, `This session:` and `Plan <id>:` lines (`Safe to archive this session.`, `Continue in this session: ...`,
`Continue in a different session: ...`, `Waiting on Andres to run: ...`, `Waiting on Andres to review: ...`,
`Waiting on Andres to decide: ...`, `Waiting on other work: ...`, or the older `Waiting on Andres: ...` and `All planned
work is done.`), with trailing `[complete ...]` or `[work ...]` lines ignored. A reply with no `## Status` heading still parses
by the old rule: the status line among its last three non-empty lines. Each line of `## Waiting on` is one waiting item;
the digest lists them one per line, while the Inbox keeps one card in one bucket per session.

A working session is **Running** even when its status line still says it waits on you; only a prompt or an open ask
outranks that. Every other section sorts newest activity first. Worker sessions are not
nested under their parent in Inbox or Projects; a card shows a "spawned by" line instead. **Hide idle unstarred**
hides only unstarred, unpinned cards in the **Idle** bucket here: a pinned idle card stays visible, because a pin
exists to keep that session in sight.

**Projects** has one lane per project, sorted by label without regard to case. Inside a lane, cards retain their existing bucket
priority (the section order above), then sort as in the Inbox. The lane header shows `<label> (N)` and `N need you`, counting sections 3 to 6, when that count is not zero. A
project is the text after `project ` in the session's first tag that starts with it (the tag `project breach check`
gives `breach check`), otherwise the last segment of the working directory, otherwise `other`.
A folder inside a git repository, or one of its worktrees, counts as the main checkout's folder name. `-`, `_` and
spaces in a repository's name are one and the same when its sessions are grouped with a tag.

The session page header shows the same project pill, in the card's colour; an archived session's pill comes from its
folder. To change it, open the details sheet and use **Change** on the **Project** row, which sets the `project <name>`
tag (an empty name goes back to the folder). The session's context share is in the usage readout at the right of the
header, not in the line under the title.

**List** is the flat list with **All**, **Needs input**, **Working** and **Idle**. Its **Needs input** filter still
means a pending prompt.

Each project has one of eight fixed colors, chosen from a hash of its name, shown as a stripe on the card, on the
project chip and on the lane header. The palette is readable in the light and dark themes.

**Project focus.** Choosing a project from the focus menu, or tapping a card's project chip, shows only that
project's cards in every view. A removable **Focus: <label>** chip shows the state. The device remembers it.

**Width.** From 900 px up the dashboard uses the full width (capped at 2000 px). Each Inbox section lays its cards out
in columns at least 340 px wide, and Projects lanes sit side by side in columns at least 300 px wide with horizontal
scroll. Below 900 px everything is one column and lanes are collapsible sections.

**Interactive warning.** When more than the limit (default 3, `INBOX_INTERACTIVE_LIMIT`) of non-worker sessions are
in one of the four sections that need you, **Running**, **Ready for you** or **Problems**, a banner reads "N interactive sessions. Past L is
hard to keep in mind: finish or park one." The New Session sheet shows the same line. The tab badge, the page title
prefix and the subtitle count the sessions in the four sections that need you.

### Dropped work

A **Dropped work (N)** group lists Dibs tasks that were started and left, the same items as `sessioneer --dropped`
([cli.md](cli.md#dropped-work)). It sits right after the session cards, outside the Inbox, Projects and List
groupings, and is not touched by the filters. Each row shows the title, the task id, the `how` chip (`lapsed` or
`abandoned`), the work directory's last segment and git facts (branch, dirty and unpushed counts, when the directory
is a git work tree). The list is read from a cache of `DROPPED_DASHBOARD_CACHE_SECONDS` (default 60) that a detached
worker refreshes, so a page load never waits on the Dibs command. The group is hidden when `SESSIONEER_DROPPED_CMD`
is unset, when the list is empty, and whenever the list could not be read (cold cache, command failure, wrong output
shape, failing claims check): it fails closed and never shows a stale or partial list.

**Resume in new worker** starts a headless Claude session on that task, with the same resume packet as
`sessioneer --resume-packet ID --launch` ([cli.md](cli.md#resume-packet)). Only a tap starts a worker; nothing runs
automatically. The browser sends only the task id; the host reads the work directory from a fresh list, never from
the request. The button is disabled when no work directory is known. The host refuses, with the reason as a toast,
when:

- a tracked session is already bound to the task;
- the task is no longer dropped on that fresh list, or the list cannot be read;
- the `claude/personal` quota is at or above `QUOTA_PARK` (an unreadable quota does not block);
- another tap for the same task holds its per-task lock (two taps start one worker).

A started row's button becomes a **Started** chip linking to the new session. Tests: `tests/test_dropped_dashboard.php`
(host list and cache), `tests/test_dropped_resume.php` (the `dropped_resume` action), `tests/test_ui_dropped.php` and
`tests/test_ui_dropped_browser.php` (the group and the button).

### Card content

On top of the usual card:

- A project chip and color stripe. An unread card shows a dot before its bold title.
- One state line: the recorded "now" when set, else the status line, else the usual preview. A working session ignores the status line and shows the preview (newest agent text) instead, because the status line is only rewritten when a turn ends and is stale mid-turn.
- Fact chips when the session recorded them: `task N` (a link that opens in a new tab when `TASK_URL_TEMPLATE` is set,
  with `{id}` replaced), the last commit's short SHA (its subject is the tooltip) and the last test result.
- "Since you looked: " followed by the names that changed (goal, status line, now, decisions, commit, tests) when you
  have viewed the session before.
- On cards that need you (sections 3 to 6): "waiting 2 h", a chip per other kind of wait and, when other sessions wait on this one, "blocks 2", plus a **More context**
  button.
- **Mark read** in the card menu, and **Mark all read** in the Sessions toolbar next to the view buttons (Inbox and
  Projects only).

Answer buttons, folder trust, multi-question prompts and read-only behavior on the card are unchanged.

**Decision brief.** A question written as a decision brief (rule 930: `Decide:`, `Context:`, `Why:`, `Risk:` as `low`,
`high` or `irreversible`, and an optional `If no answer:`, one per line; a repeated marker adds to its part; the
older `Where:`, `Reversible:` and `No answer:` markers read the same) is drawn by `UiPrompt.briefHtml` (`public/js/ui-prompt.js`) on the session page,
in the answer round and inside question forms: the Decide line as a bold headline, the Context line muted below it, the
Why line in an accent-edged callout, a risk chip (Low risk green, High risk amber, Cannot be undone red) with the
note after its comma, and the default in italics. A `(Recommended)` option label gets a small **Recommended** tag; the
label text itself is unchanged, so the answer sent back still matches. Dashboard cards, the list rows, push
notifications and the digest show only the Decide line (`HostAgent\Services\PromptBrief::headline`, and
`UiPrompt.headline` in the browser). Any question without a Decide line is drawn as before. Test:
`tests/test_prompt_brief.php` (the browser half runs in node).

### Read state

A card is unread when the newest transcript entry is not yours and either you have never viewed the session or its
activity is newer than your last view. The server stores the read state, so every device shares it. **Mark read** and
**Mark all read** record the newest transcript line the host sees on a fresh listing; the page never sends a line
number. Rows older than 90 days are pruned when a mark is written.

The wait time on a **Blocked on a prompt** card is the time the host first saw that prompt (a prompt's request id, or a hash of
its text and options when it has none). The host records it on every dashboard poll and every push-check timer tick,
so with no dashboard open the time is accurate to the timer interval. A narrowed listing (a tag filter) records
nothing.

### Answer round

**Answer round (N)** appears above the Inbox and Projects views when N visible **Blocked on a prompt** cards exist (after
filters and focus). Sessions waiting for you to run, review or decide something are not part of it. It opens a full-screen sheet over a snapshot of those sessions in Inbox order and shows "k of N".

Each step fetches that session's detail again before it draws. A session no longer blocked on a prompt shows "Already
handled" and the round moves on after about 1.5 s. A step shows the headline, project, goal, now, decisions, last
commit, last test, waiting time and blocks, then one of:

- For a pending prompt: the newest agent message before it (plain text, up to 2000 characters, left out when the
  last entry is not the agent's), then the prompt as the session page shows it. That is the title, the tool context headed
  `Awaiting approval: <tool>`, the folder-trust note, and every option as `<number>. <label>` with its description
  (from the AskUserQuestion tool input when the labels match). A multi-question prompt shows its full form: each
  question with its header, options, single or multi select and its free-text choice. It is answered in place,
  for terminal sessions too. An option, a folder-trust option or **Type something** posts to `/answer_prompt.php`
  with `expected_label` and, when the detail has one, `expected_request_id` (`text` for a typed answer). **Send
  answers** posts the session page's `answers` JSON to `/answer_multi_question.php`; while a question is unanswered
  or a chosen free-text answer is empty nothing is sent and the step says "Answer every question before sending."
- For a prompt answered outside Sessioneer (Codex Remote, with a note), a prompt with neither options nor
  questions, or a read-only session: **Open session to answer**, a link to the session page.
- For an open Codex ask with no pending prompt: the status line, the newest agent message (plain text, up to 2000 characters) and a reply
  box sent through `/session_send.php` with **Send**.

Every step has **Skip**, **More context**, **Open session** and **Close**. An answer or reply moves to the next step.
A refused answer (the prompt changed or the request id no longer matches) shows the host's message and fetches the
step again. After the last step the sheet shows "All caught up", closes and refreshes the dashboard.

### Away and digest

The Sessions toolbar has **Digest**, **Away** and **Mark all read**. Away tells Sessioneer you are not at your screen; it changes notifications and the digest only, never what a session does (docs/cli.md, "Away and digest").

- **Away** opens a dialog with a note field (300 characters) and the return time choices **No time**, **1 h**, **2 h**, **4 h**, **Tonight 20:00** and **Tomorrow 09:00**. **Tonight 20:00** is disabled from a minute before 20:00. **Start away** posts `away_set` to `POST /action` with `note` and `until`. The browser works out `until` from the choice in its own time zone and sends unix seconds (empty for no time). The web side refuses a time that is past or more than 30 days ahead without calling the host, and the host checks it again. While away the button reads **Update away**, and the dialog opens with the current note; a second start keeps the original start time and replaces the note and return time.
- While away, the banner above the toolbar reads `Away since 14:02, back around 16:00 · <note>` (`back around 16:00 (passed)` once the return time has gone by) with **Back** and **Digest** buttons. Away stays on after the return time until Back. The server draws the banner into every dashboard fragment from the list reply's `inbox_config.away`, carrying `data-since`, `data-until` and `data-note` on `#ui-away-banner`; the browser fills in the times in its own zone. Back on another device or in the CLI therefore clears the banner at the next poll. A fragment requested before a Back or Start on this page is ignored when it arrives late, so it cannot bring an old banner back.
- **Back** posts `away_clear`, removes the banner and opens the digest sheet with the digest it returns. When another tab or the CLI already ended away, it shows "Not away" and removes the banner.
- **Digest** (toolbar and banner) posts `digest` and opens the sheet at any time, covering the current away, else the last one, else 24 hours.
- The sheet starts with the period (`Away since 14:02 (2 h 10 m so far). Note: ... Back around 16:00.`, `Away 14:02 to 17:40 (3 h 38 m).` after Back, or `Since 09:15 (8 h 25 m).`), then the groups **Blocked on a prompt**, **Waiting on you to run something**, **Waiting for your review**, **Waiting on your decision or input**, **Done**, **Still running**, **Failed or ended** and **Waiting on other work** with counts; empty groups are left out, a group cut at 50 shows "N more not shown", and `Nothing changed.` and `Idle: N` close it. Each item links to its session and shows the headline, a project chip and color, an `ended` chip for a conversation no longer listed, the status line (else the recorded now), the commit short SHA and subject, the test result, the waiting time, blocks, and the question with its option labels.
- **Answer round (N)** appears when **Blocked on a prompt** has items. It closes the sheet and starts the answer round over those session names, whatever the dashboard's filters.

Stable hooks: `[data-act=away-open|away-start|away-back|digest-open|digest-round]`, `#ui-away-banner`, `[data-digest-group=<group>]` with `data-count`, and `[data-digest-item]`.

### More context

**More context** opens a sheet with up to three separate parts, in this order. A part with nothing to show is not
drawn.

1. **Recorded facts**, shown at once with no model call: goal and task, now, status line, decisions, last commit, last
   test and the waiting time, each with its relative time.
2. **Summary**, labelled "Summary by <model>, may be wrong" with the time it was generated. Nothing runs until you tap
   **Summarize**. The host reads the last 40 user and agent text entries (no tool output), redacts secret-shaped text,
   adds the pending question and the recorded goal, and makes one model call on your own login with no tools, no MCP
   servers and no API key. The result is plain text of at most five lines. It is cached per conversation, transcript
   length and prompt version, so a repeat tap on an unchanged transcript costs nothing. A failure shows the host's
   reason (disabled, busy, unavailable, timeout, failed) and caches nothing. `INBOX_SUMMARY_ENABLED=0` hides the button.
3. **Ask the session**, only for a session waiting on a `Waiting on Andres ...` status line with no pending prompt, in a writable headless session. It sends one message
   asking the session to explain its question in at most five lines and take no other action; the session spends a
   turn of its own model. The host re-checks on a fresh listing that the session is idle with no pending prompt, and
   sends nothing otherwise. It is not offered for a pending prompt, because typed text could select an option in a
   terminal and would only queue behind the tool call in a headless session.

No timer or poll ever starts a summary or a question.

## Dashboard coverage

Covered: Inbox, Projects and List views with project focus, read state, the answer round and More context (see Dashboard views), live session list with status/agent/account/runtime/worker/starred
state and ordering, needs-input / working / idle filters, an agent and an
account select beside the tag filter, one-tap answers to
single-question prompts, star, rename, kill, take over a terminal session as headless, new session (agent, account, model, starting mode, task
tools, an optional first message, folder browser with new folder), "Hide idle unstarred", "Show worker
sessions", poll interval, kill inactive > 12h, bare-process list with Take over (headless) and kill, scheduled wake-ups fold (hidden when empty) with agent, account, model, folder, full prompt, Edit and Cancel, a clock chip on cards with a pending wake-up,
lazy archived list, one page of 100 rows at a time with Show more, filtered by the host
(the text box, agent and account), the same agent and account selects, Resume (headless), content
search across live and archived sessions with Archive/Unarchive, usage meters
per agent, health checks, hook install banner, push-check interval, agent
unreachable banner, light/dark.

Deferred: bare-process Identify (Take over and Kill are there; identifying a
bare process as a particular conversation is not), "Show last 3 messages" on a
card, answering a free-text, multi-question or folder-trust prompt on the card
itself (the card opens the session page for those), Web Push
subscribe/unsubscribe, pull to refresh, a "New content"
divider and per-block highlight colours, and the full-screen draft editor.
There is no sidebar: the sessions popup in the session page replaces it.

Health is lazy too: the page renders a placeholder and `GET /status.php` fetches
the checks the first time the Status tab opens (cached for a minute in the
browser), because `health_check` is the slowest host-agent call and sits in a
fold most visits never open.

The agent and account selects on the dashboard, the archived list and the
session page's popup share one remembered choice (`sessioneer-sessions-agent-filter`
and `sessioneer-sessions-profile-filter` in `localStorage`), so choosing Work in
one place narrows the other two. Their options come from the rows each list
already has, so a new agent or account needs no list to maintain; a saved choice
stays selectable even when no row currently has it.

## Session page (`/session?session=<name>`)

Use `/session?agent_session_id=<conversation id>` for a link that follows a
conversation between its live session and its archived transcript. Archiving
saves the tracking name for older links. Both forms preserve `jump_line` when
redirecting.

One column, three parts: a sticky bar (back with a badge counting other sessions
that need input, title with status and chips, search, details menu), the
transcript as the only scroller, and a footer (scroll buttons, controls summary,
message box). The shell follows the visual viewport, so the footer stays above
the iOS keyboard and a pinch-zoom does not resize it.

Claude sessions show their profile in the dashboard, session list and header.
The default Claude account is labelled Personal. Work uses a blue pill in
both themes. Untracked Claude processes with no identified account show Profile unknown.

When the latest assistant reply ends with `Safe to archive this session.` or
`All planned work is done.`, an idle session offers **Archive session** below
the transcript. Confirming opens the archived conversation. Sessioneer rechecks
the session state before archiving.

**Archive guard confirm.** When the host refuses to archive an unfinished session
(its reply has `needs_archive_confirm`; docs/cli.md, "Archive guard"), the four archive
buttons (**Kill** on a card, **Archive** on a search hit, **Kill session** in the session
details sheet and **Archive session** on the session page) open a browser prompt with
the host's message and "Archive anyway? Reason (kept on the ledger):". Cancel leaves
the session alone. OK resends the same action with `force_archive` set to the reason,
or to `Confirmed on the dashboard` when the answer is blank; the host stores it on the
ledger row. **Kill inactive > 12h** never asks: it keeps unfinished sessions and its
message ends with `(kept unfinished: a, b)`.

**No zoom.** Every page sets `maximum-scale=1, user-scalable=no` in its viewport meta and
`touch-action: pan-x pan-y` on `html`; the layout also cancels the `gesture*` events, which iOS
Safari raises for a pinch even when the meta tag forbids it.

**Voice input.** `public/js/ui-voice.js` adds a mic button to the session footer and a **Dictate the
first message** button to the New session form; both stay hidden when the browser has no
`SpeechRecognition`/`webkitSpeechRecognition`. One tap starts a hands-free flow:

1. **Listen.** Speak the whole message. Recognition that ends on its own (iOS does after a pause) is
   restarted and the pieces are joined.
2. **Stop on a pause.** After the chosen silence (2, 3 or 5 seconds, default 3, kept as
   `v2-voice-pause`; "Never" means tap **Stop**) listening ends. Ten seconds with no speech at all also ends it.
3. **Read back.** The transcript is spoken with `speechSynthesis` (`v2-voice-readback`, on by default) and is editable. If the browser has not started speaking after 2 seconds, the panel says so and points at
   the iPhone ringer switch and volume.
4. **Spoken command.** After the read back the panel listens once for a short phrase (`v2-voice-commands`,
   on by default): "send" (also "yes", "confirm", "go ahead"; on the form "use it"), "add more" or "continue",
   "clear" or "retry", "cancel". It only accepts up to four words and ignores any phrase with a negation, so
   "don't send" never sends. Three listening attempts of 8 seconds each (a no-speech or aborted error counts as heard nothing and listens
   again; any other error is named in the status); after that the buttons remain.
   The buttons (**Send** / **Use this text**, **Add more**, **Clear**, **Read back**) always work.

A large banner at the top of the panel shows the current mode in words and colour: **Starting the
microphone**, **Listening** (red, pulsing dot), **Reading it back** (blue), **Your turn: say send, add
more or clear** (bold, fast pulse), **Paused: choose below** or **Not listening** (error). **Add more**
and **Clear** wait 0.4 seconds before starting the next recognizer, because iOS refuses one that starts
while the previous is still closing; a start that still fails is retried once.

Nothing is sent until you confirm. On the form **Use this text** only fills the first message; **Start
session** still creates the session. A blocked or failing recognizer shows its error code and where to
allow it: a web page cannot open iOS Settings, and home-screen apps have historically not offered
recognition, in which case the keyboard's own mic key still works.

**Keyboard dictation prompt.** The same script watches the session message box and the form's first
message. The browser gives no "dictation stopped" event, so an input that adds at least 8 characters at
once (not a paste, drop or delete) counts as dictation; after the same pause a bar offers **Send** (session
page only), **Add more** and **Clear**. One-character typing, pastes and edits never show it, and typing
after a phrase hides it.

**Wrapping.** Transcript entries, tool-call headlines and code frames wrap long unbroken text
(`overflow-wrap: anywhere`) instead of widening the page. Code blocks (fenced text and tool output) do
not wrap: they scroll inside their own frame, sideways for long lines and up to 16rem tall. The Details sheet's
View section has **Wrap long lines in code blocks** (off by default, kept in `localStorage` as
`v2s-wrapcode`) to wrap them instead.

**Code blocks.** Every fenced block in message text gets Copy and Full screen, however short.
A fence indented under a list item is a code block too, with the fence's indent removed from
each line. Inline code and quotes are not fenced and get no buttons. A fence's info string (` ```json `), or the
content itself when it has none, picks a highlighter: JSON, JavaScript/TypeScript, PHP, Python, shell,
YAML, CSS, HTML/XML, SQL, INI/TOML and diff. Highlighting is a small tokenizer in `markdown.js` (no
build step, no dependency) and stops at 20,000 characters, above which the block stays plain text.

**Headings, quotes, rules and task lists.** `#`–`######` lines become headings, `>` lines a quote,
`---`/`***`/`___` a horizontal rule, and `- [ ]`/`- [x]` list items render as disabled checkboxes.

**File links.** A link whose target is an absolute path (`/home/andres/project/doc.md`) or starts with
`~/` opens in the in-app viewer rather than the browser: the host reads the file (home directory only,
see below) and the page renders it by type — Markdown as a document, other text highlighted by
extension, images as the image, and anything binary with a download link. The same rules turn app
routes (`/session?session=…`) away, so only real file paths are treated as files. A link to another
site opens in a new tab; a link to this app's own pages navigates in place.

**File viewer.** Full screen, a file link and the archived page's file links all use one overlay:
Close, Copy (text and Markdown only), Open original (the raw file, `/session_file_raw.php`) and the
file's path. Markdown is rendered with the same renderer as messages, so its own file links stack: a
relative target there (`setup.md`, `../README.md`, `notes.md#top`) resolves against the open file's
folder and opens in the same viewer, while `#anchor`, `mailto:` and other schemes stay plain text.
The host refuses anything outside the home directory after `realpath()` (symlinks included), expands
`~`, caps a text preview at 2 MB (saying so) and never serves text as `text/html`.

**Tables.** A Markdown pipe table in message text (a header row, a `|---|` delimiter row with the same
number of cells, then rows) is drawn as a table in its own scroll box: sideways when it is wider than the
message, and up to 70% of the screen height with the header row kept in view (the latest-reply panel, which
already scrolls, has no height cap on tables). Outer pipes are optional, `:` in the delimiter row sets
alignment, and `\|` or a pipe inside inline code stays in its cell. Short rows are padded and surplus cells
join the last column. Cell text wraps at 22rem (55% of the screen width on narrow screens). Tables inside
fenced blocks or tool output stay as plain text.

**Scroll buttons.** Up and down step to the previous or next visible user or assistant message
(tool calls are not stops). Down treats a message that cannot reach the top edge as the end, so it
cannot stall on the last messages, and a landed message counts as passed even when it reads a
fraction of a pixel low (`NAV_SLACK`). Up loads older messages at the top. Last jumps to the newest
message; on an archived page opened at a search hit it first loads every later page.

**Rendering.** The server renders only the shell and a bootstrap JSON (the
session detail, hex-escaped so transcript text cannot close the `<script>`); the
transcript comes from `/history` (the `session_history` action plus
`include_thinking`) and is drawn by one client renderer for the first page,
"Load older", and the live tail. An archived page opened on a search hit (`jump_line`) ends at the hit and has a **Load newer** button that calls `/archived-history` with `after` set to the last line shown (50 at a time; a short page hides the button, since `after` carries no `has_more`). Archived pages never poll. Each user and assistant message is a bubble or
free text with Markdown (`markdown.js`). Links written as `[title](URL)` render as anchors (see
**File links** above for which ones open a file, this app, or a new tab). Every tool
call and its result is one collapsed `<details>` whose headline is the call's
description; pretty-printed JSON results; plan, question, subagent,
task-notification and agent-message cards; inline images and attachments as thumbnails. Polling is
`session_detail` plus `session_history?after=<newest line>` on the same interval
setting as the dashboard, paused while the tab is hidden, and a rotated transcript
(`/clear`, `/compact`, `--resume`) restarts from its first page.

**Blocked prompts** (the panel above the footer, answered through
`answer_prompt.php` / `answer_multi_question.php`):

- No heading repeats the first question. A question form shows its questions
  only; a permission prompt shows its tool context and one button per option.
- The agent's own text before the prompt (the latest assistant text of the
  current turn that is on screen) sits in a panel above the options. If the agent
  wrote no text before asking, nothing is shown: the transcript has nothing to
  show. What Sessioneer used to hide were each option's `description` and the
  question's `header`; both are shown now (multi-question forms and one-question
  prompts alike).
- Every question can be answered with typed text, multi-select included
  ("Type something..." next to the boxes, sent as `[1, {"text": "..."}]`).
  Multi-select typed answers are enabled for headless Claude only: the terminal
  (tmux) key driver cannot combine a checkbox and typed text, and OpenCode
  questions have their own answer shape.
- Permission prompts, free-text replies, multi-question forms and a pending
  OpenCode `question` block all use the same builders, an
  answer shows an optimistic reply and is rolled back with the reason when the
  agent refuses it, and "Confirm before sending prompt answers" is a view option.
  A pending OpenCode `question` block in the transcript is read-only: the prompt
  panel below is the one answer surface, so the same question is not offered
  twice (numbered buttons above, radio form below).

**Open questions** (the panel `#sess-asks`, right below the prompt panel): a Codex session's open `[ask]`
markers (`record.asks` in the session detail, state `open` only, oldest `asked_at` first) are listed under the heading
"Open questions", whether or not the session is working and with no pending permission prompt. Each question has one
button per option, **Reply** and **Dismiss**; question and option texts are shown as plain text. An option button sends
`Answer to ask <id>: <option>` through the composer's send path (optimistic bubble included) and leaves the ask open,
because the agent closes it with `[ask-done <id>]`. **Reply** puts `Answer to ask <id>: ` in the message box, focuses it
and sends nothing. **Dismiss** posts `/session_ask_dismiss.php` (`session`, `ask_id`) and the ask leaves the panel at
the next poll; the host refuses an unknown or already closed id, which shows a toast and keeps the ask. A session that is
read only or runs in a terminal still lists its asks with the buttons disabled. The panel is rebuilt only when the open
asks change.

**Footer.** Send (reads Queue while the agent is working), Stop (interrupt, after a confirmation; solid red while usable),
attach files (uploaded to the project, removed again when the chip is removed),
a draft kept per session, Shift+Enter sends (not on a touch screen, where Enter is always a newline and the Send button sends). Up and down buttons jump one message
at a time and skip tool calls; the bottom button shows a dot when new content
arrived off screen. The controls button opens model, permission mode and effort
(Claude), the model catalog (Codex with effort, OpenCode, Ollama) or the fixed
Antigravity list; each change posts to its JSON endpoint and the next poll
shows what the session actually ended up with.

**Answered questions.** An answered question form (Claude Code's and OpenCode's
`User has answered your questions: "Q"="A", ...` result) is drawn as Question /
Answer rows instead of one paragraph, and so is the optimistic reply sent from the
page. The text is parsed with a regex, with the exact pairs this browser sent
(kept in `localStorage`, the last 12 per session) preferred, because a quote inside
an answer is ambiguous; text that does not match stays raw. OpenCode's in-transcript
question block carries the whole result text (`answer_output`). Codex writes no
recognizable answer text in its transcript, so its answers stay as they are.

**Keyboard shortcuts.** On a physical keyboard, with no field focused and no popup open: `D` opens the
details sheet, `S` the sessions popup, `R` focuses the message box (hidden while a prompt waits or when the session is read-only) and `A` focuses the first control of the
blocked prompt (then Tab, Space and Enter work as usual; a terminal session's prompt is read-only, so it says
there is nothing to answer). Escape in the message box leaves it so the shortcuts work again. Shortcuts
with Ctrl, Alt, Cmd or Shift held are left to the browser. The archived page has `D` and `S`. In the
wide layout's pane, `N` also opens the next session waiting on a prompt.

**Sessions and usage popups.** The header's title opens the details sheet and its usage readout (an icon
when there is nothing to read out) opens the usage popup. The bar's list button (or a swipe left) opens a
popup of every session: pinned first, then starred, then needs-input, working and idle, newest
activity first within each tier (pinned rows show a blue pin, starred rows are faintly amber), a filter box,
a star toggle and a pin toggle per row,
tap to switch. The Sessions and Usage popups open at full height and do not
resize once their content arrives. Each row shows the full session name in monospace (the string an agent
uses), agent (with its model and
reasoning level when known),
account, runtime and context chips, a clock chip with the number and next time of
its scheduled wake-ups, folder and
age, and what the session waits on or its last message. A swipe right goes back in
history (the dashboard when there is none). The header's back arrow, a 48px target with a badge for other sessions that need input, opens the dashboard and shows a spinner from the tap until the page changes. Swipes work anywhere except where a
finger may be scrolling (a code block, a field), need 80px of mostly horizontal
travel, ignore the outer 24px (left to the browser's own back/forward gestures) and
are ignored while a popup is open. Every sheet (`public/js/ui-sheets.js`, both pages)
closes on a tap outside it, a swipe down from its fixed header, or a swipe right anywhere inside it (not over a field, code block or sideways-scrolling area, nor from the screen edges).
The session details popup header has icon-only Sessions, Star and Pin buttons plus Rename and Kill; the open session is highlighted and flagged "Current" in the sessions popup. Other sessions are grouped using the host's Inbox buckets, with empty groups hidden by the filter. Each row also shows the session's working directory, with the home directory written as `~`. Two dropdowns under the filter box narrow the other sessions by agent and by profile (Claude accounts); their options come from the rows, and the choice is kept in `localStorage` so it survives reopening the popup and reloading the page. The open session stays at the top whatever the dropdowns say. Collapsed tool calls show their relative time and expose the full timestamp on hover; an expanded result shows its own time when available.

When the optional Dibs lookup is configured, the details popup shows the current claimed task, its parent and sibling states, with links to other known sessions holding sibling claims. Task links use `TASK_URL_TEMPLATE`. If the lookup is unavailable, the section is omitted.

Dashboard cards show one task chip with the parent plan and number of other claim holders when available. The sessions popup shows a compact task chip; the full plan and sibling details remain in the session details sheet. A cold or unavailable lookup does not hold up the list: the host refreshes its shared cache in the background.
The details popup's Actions section has **Wake up session at…** for any session with a conversation id: it opens a form with a date-time picker and a prompt prefilled with `continue, quota refreshed`, converts the time to a unix time in the browser, and posts `wake` to `/action`, which sends the CLI's `launch_wake` (an `at` job, see docs/cli.md `--wake`). **Share as Markdown** exports the messages loaded on the device as Markdown (headings per message, tool calls and output fenced, images and files named) and hands it to the share sheet, or to the clipboard where there is none; older messages that were never loaded are left out and the export says so. A quota-finished reply offers the same form: when an idle session's newest assistant message reports an exhausted quota (Claude's "You've hit your usage limit", Codex's upgrade notice, OpenCode's rate-limit or 429 text), or when one of the account's windows is 5% or less from full, a **Schedule wake-up at reset** button appears under the transcript; tapping it opens the wake form prefilled at least one minute after the earliest future reset among that account's quota windows, or the clock time in the message when the account has no stored reset. While that note is up it owns the reset action, so the session-flow band's own Wait for reset buttons hide, and the details sheet's copy of the band never shows them at all: one schedule action on screen.

A scheduled wake-up is visible without opening a sheet: a clock chip sits just above the
message box (**Wake-up scheduled · next …**) with the count and the next time, and
tapping it opens the Session details sheet where the same wake-ups are listed and can
be cancelled. While one is queued the schedule actions disappear — the quota note, the
flow band's Wait for reset buttons and the sheet's Wake up session at… — because the
chip and its list already cover the same reset; they return when the last wake-up runs
or is cancelled. Under that form, `#sess-wakes` lists this session's pending wake-ups, fetched from `GET /wakes?session=…&compact=1` when the sheet opens and after a schedule or cancel. Each row has **Show full prompt** (loaded on first use, shown as text) and **Cancel**, which asks for confirmation with `window.confirm` before posting `wake_cancel`. Each row links to the session with its title (the card's title cascade; the session name or the last 8 characters of the conversation id follow it in muted text). **Edit** opens a form in the row with the current time and full prompt; a running wake-up has no Edit button, and the list is not redrawn while a form is open. The dashboard's wake-up fold uses the same rows and buttons, plus a line with the agent, account, model and folder; `public/js/ui-wakes.js` holds the handlers both pages share. It also has **Take over in new session** for any session with a conversation id. It launches nothing: it opens the dashboard's New Session form prefilled and editable. The prefill travels in `sessionStorage` (read once), never in the URL, so a link from another site cannot prefill a prompt or folder. The agent and account come from the stored flow decision's receiver, with no model call (the session's own when that decision names none), the model is carried over only when agent and account are unchanged, the folder is the session's, and the first message is `/takeover <agent> [profile] <conversation id>`.
The bar also carries a very small stacked readout for this session's agent and
account: 5-hour use, weekly use and context (`UiQuota.mini`, from `/quota.php?session=`,
refreshed every five minutes; context follows the detail poll). It opens the same popup
as the gauge button, which stays.
The gauge button opens this session's context share and the usage meters (this
session's agent first, every Claude account when several are configured), rendered
by `public/js/ui-quota.js`, shared with the dashboard's Status tab: each agent a
tinted group, reset times in Pacific time plus a relative one. On the Status tab
Usage and Health fold; Health starts collapsed when every check passes and each
health group is collapsed on its own unless one of its checks fails. While a popup,
viewer or full-screen text is open the page behind it does not scroll. The keyboard
fix (the shell follows the visual viewport's offset as well as its height) cannot be
exercised off a real iPhone.

**Images.** A thumbnail opens a full-screen layer above the footer and every
sheet; tapping toggles fit and natural size (scroll to pan). Pinch zoom is off. "Open original" opens the file.

**Details sheet.** One panel per topic. Details: session name and id, workdir and
resume command (copy), branch, worktree, account, runtime, context %. Actions: star,
rename, take over a terminal session (headless), kill. Then the task list; todo file (full
screen), plan and handoff files, uploaded files (open, delete, delete all); view
options: show reasoning text, show subagent calls, confirm answers, poll
interval. **Search** looks through this session (jumping to the hit, with a
"Back to latest" notice) or all sessions (live ones open in the session page,
archived ones in the archived page).

Reasoning text: the toggle re-fetches the transcript with `include_thinking`.
Claude Code writes empty reasoning blocks for models that do not persist it, so
the toggle shows nothing for them.

### Read state and More context on the session page

The page marks its session seen after its first render and again on a detail poll when the newest transcript line
changed, at most once every 20 s and only while the page is visible. The archived page does not. A pending prompt
shows a **More context** button that opens the same sheet as the dashboard.

### Session page coverage

Covered: transcript rendering (tool calls and results, thinking indicator,
reasoning text, subagent calls, plan/question/task-notification cards, images,
attachments, pretty JSON), live updates, load earlier and load back to the last
message, blocked prompts (permission, free text, multi-question, typed answers
everywhere, option descriptions, text before the prompt), message footer
(send, queue, interrupt, attachments), model / mode / effort per agent, status,
context %, branch, worktree, account and runtime chips, plan and todo files,
task list, uploads, in-session and all-session search, rename, star, kill, switch
runtime, resume command, copy buttons, other-sessions-need-input badge, one
message up and down, zoomable images, light and dark.

Deferred: Web Push subscribe, pending messages surviving a reload,
the "New content" divider and per-block highlight colours (new entries flash instead), and the full-screen
text editor for long drafts.

### Session hierarchy

Rows carry `launched_by` and `waiting_on` (see docs/cli.md, "Hierarchy fields"). On the dashboard a card whose `launched_by` names another listed card sits directly under it (`ui-card-child`, `data-parent`, indented up to three steps; deeper rows keep their real `data-parent` at the third step). A child whose parent is not listed stays at the top level with its `spawned by` link, and a launch cycle renders every row once. Each waiting target is a `waiting on NAME` chip (`ui-chip-waiting`, greyed with `is-ended`, a muted colour with 4.5:1 contrast, plus a `waiting on NAME (ended)` title and aria-label, when the target is not live; an archived session reads `unknown`) linking to that session. The sessions popup nests and badges rows within each Inbox group and pins the open session on top; relatives in different groups appear in their own groups. The session page shows `Launched by`, `Launched:` and the badges as links, in a line under the bar and in the details sheet.

### Quota tint

A row whose `quota_exhausted` is exactly `true` (docs/cli.md, "Quota field") gets a dim red background so you can see which sessions cannot work until a reset. The dashboard card carries class `ui-quota-out` and `data-quota="out"`; the sessions popup row (`.sess-srow`) carries the same. `false`, `null` and a missing field render plain. Text keeps 4.5:1 contrast on the tint (3:1 for the blocked status bar), the status dot and star are no worse than on a healthy card, and the current popup row keeps its inset outline. The tint changes the background only: borders, outlines, the status bar and the nesting accent stay as on an untinted row. The quota reading behind it is cached for 30 seconds (docs/cli.md, "Quota field"), so polls do not pay the roughly 0.5 s cost of reading it.

## Project status page (`/project-status`)

A read-only page that answers "what is the state of each project" from the host agent's `project_status` action
([socket](socket.md#project-status-actions)); it is a different thing from the dashboard's **Projects** view, which groups
sessions into lanes. It opens from the **Project status** link at the top of the dashboard's Status tab, and the back
arrow returns to the dashboard. `GET /project-status?embed=1` is the variant for the wide layout's pane: the back link is
hidden and a session link posts the same `open` message to the shell that the session page uses (the shell itself does not
load this page on its own; the pane only ever shows a session or an archived transcript).

The page is rendered on the server and is never built from a model call. From top to bottom:

- **Updated N min ago**, with `· refreshing…` when the host agent returned a stale cached page. While that note is shown the
  page fetches `/project-status-data` (the same body as JSON, `{ok, stale, html}`) every 6 seconds, at most 5 times, and swaps
  the body in; **Refresh** does the same once. Folds the reader had open stay open across a swap.
- **Stale (n)**: the cross-project stale list, above the cards. Each row has the kind (dropped task, untouched task,
  uncommitted changes, unpushed commits, unmerged branch, idle worktree), a link to the project's card, the age in days, what
  it is (task id and title, or branch and path) and the host's reason. The oldest come first. With nothing stale it says so.
- One **card per project**: the five counts (done, in progress, planned, bugs, requests), the newest plan's progress bar, the
  next-up task with its handoff line, the in-flight claims (a task whose claim has no live session carries a **dropped**
  badge, one with a session links to it), the bug and request lists, and the git section per repository (branch, uncommitted
  and unpushed counts or **clean**, the last five commits, branches not merged into the default branch with their age,
  and sibling worktrees). Git, and Bugs when there are any, start open; the rest are folds. A group with no mapped repository has no git
  section and no timeline and carries a **no repo** chip.
- **7-day timeline**: a fold on every mapped card. The first time it opens it fetches `/project-timeline?project=<key>`
  (a JSON `{ok, html}` or `{ok: false, message}`) and shows seven UTC days, today first, each with the tasks closed, the
  commits and the sessions that were active. Opening it again does not fetch again; a failed load shows the reason and a
  later open retries.

States. **Populated** is the above. **Degraded**: a card whose source failed carries a **degraded** chip and a banner with
the host's message (for example that closed-task counts need `SESSIONEER_PROJECTS_SUMMARY_CMD`, or that a plan could not be
read); a count the host could not read is a dash, never a zero, and a repository that could not be read says so on its
own row. A timeline source that failed is announced inside the timeline in the same way. **Empty**: no card is drawn and the
page says how to add a project. **Failed**: when the host answers `ok: false` (Dibs unreadable) or cannot be reached, the
page shows only an unavailable banner with the message, with no counts and no stale list.

Layout: one column up to 759px, two columns from 760px and three from 1500px, with no horizontal scroll at 390px,
1100px or wider (every agent string wraps). Every string from the host agent is HTML-escaped. The page goes through the
service worker like any other page, so the last copy is available offline. Tests: `tests/test_ui_project_status.php`
(the page, its states, escaping and both JSON endpoints against a fake host agent) and
`tests/test_ui_project_status_browser.php` (the layout at 390, 1100 and 1600px, the timeline, Refresh, polling and the
embed variant in Chrome; set `PS_SCREENSHOT_DIR` to a directory to write a screenshot per width).

## History search page (`/history-search`)

`UiController::historySearch()`, `UiView::history_search_page()` and `src/partials/ui/history-search.php`. A GET form with text, agent, folder, task and two dates (From, To); a blank text shows the form only and makes no host call. With text it sends one `history_search` request ([socket](socket.md#history-search-action)): From is the start of that day in UTC and To the end of its day in UTC, task a whole number of 1 or more, empty fields are left out. A bad task, a bad date or text over 200 characters shows a message and sends nothing. Results are rendered on the server with every field escaped: title (else session name, else conversation id), agent, role, time, folder, task and snippet. A row links to `/archived-session?agent_session_id=<id>` when the ledger marks it archived and to `/session?agent_session_id=<id>` otherwise; a truncated reply says more matches exist, and a host refusal or an unreachable agent shows "History search failed: ..." instead of an empty result. `embed=1` is kept through a hidden field and the row links. The Archived panel on the dashboard links here ("Search history"). Tests: `tests/test_ui_history_search.php` (fake host agent `tests/fixtures/history_search_ui_agent.php`); there is no browser test. The MCP connector does not expose it.

## Attention page (`/attention`)

**Attention** brings plans needing action and unattached loose ends onto one page. Each plan appears once, with a state, next step and owner. The default **Needs you** section shows **Stalled**, **Ready to merge** and **Waiting on you** plans; expanding a line shows its reason, progress, project, NEXT line, handoff, explicit stall mark and related loose ends. **Show all** also shows active, finished and unknown plans, project cards and the stale list. **Action only** returns to the default view. The existing Project status and Loose ends pages remain available.

A stalled plan with a next step has a **Continue** button. It asks the host to re-read the plan, choose its first ready step, check existing live sessions and quota, recover the workdir and launch a resume packet with the step's model and effort. The button stays disabled while the request is pending and becomes a **Started** session link on success. A refusal is shown in the plan line and leaves the button available to retry. If the reply is lost or invalid, the outcome is unknown: the button stays disabled and asks you to reload and check sessions before trying again. Continue needs the optional `SESSIONEER_STEP_CMD` host setting.

Every plan with a next step that isn't finished also has **Continue in form** and **New manager**. Both open the dashboard's **New Session** form filled in, so you can check or change the folder, account and prompt before launching; nothing starts until you submit it. **Continue in form** fills the resume packet of the plan's first ready step and sets **Dibs task** to that step. **New manager** fills the `sessioneer --adopt` dry-run prompt (the plan's board and the manager rules) and sets **Dibs task** to the plan. The folder is the step checkpoint's `workdir:` line when one exists, else the folder of the newest session that worked on the plan or one of its steps, else the project's first repository. The account and model come from that same session. When Dibs can't give the full prompt (no `SESSIONEER_STEP_CMD`, `--adopt` needs `SESSIONEER_DROPPED_CMD` too, or the read fails), the form opens with a short prompt naming the plan and the line says why first. A plan that already has an owner says that the new session runs beside it.

An **Attention** link appears in the footer of each page, in the dashboard tab bar and in the live or archived session footer, where it is an icon button with `aria-label` and `title` "Attention" instead of text. Its badge counts plans needing action, excluding unattached loose ends. The badge reads `/attention-count` once per page load; an unknown count remains hidden. That endpoint reads only the cache and schedules a background refresh when cold or stale. The attention page reads the cached host snapshot; source failures have individual banners. `embed=1` preserves embedded navigation and omits the footer link and badge.

Implementation: `UiController::attention()` makes one `attention` host call, plus `project_status` only for `all=1`. `UiView::attention_page()` renders `src/partials/ui/attention*.php`. `POST /action` with `attention_continue` validates the numeric plan id under the existing CSRF and same-origin guards; `attention_prefill` also validates `mode` (`continue` or `manager`) and calls the read-only host action of that name (`HostAgent\Attention\AttentionPrefillService`). Each plan line carries `launch` hints (`workdir`, `agent`, `profile`, `model`) from `AttentionService`. The form reads them once from the `ui-new-prefill` sessionStorage entry, which now also takes `task`; the top window navigates, so the form opens in the wide layout too. The ES5 scripts are `public/js/ui-attention.js` and `public/js/ui-attention-badge.js`. Tests: `tests/test_ui_attention.php`, `tests/test_ui_attention_browser.php` and `tests/test_attention_prefill.php`.

## Loose ends page (`/loose-ends`)

`UiController::looseEnds()`, `UiView::loose_ends_page()` and `src/partials/ui/loose-ends.php`. One `loose_ends` host call per load ([socket](socket.md#loose-ends-action)); a Days field (1 to 365, default 14) is sent as `days` when given, and a bad value shows a message and sends nothing. The page shows one group per case, each with its count: Unfinished on an open plan, No task or plan, Waiting with nothing to wake it, Handoff not picked up, Continue elsewhere, never launched. A conversation item links to `/archived-session?agent_session_id=<id>` when archived and `/session?agent_session_id=<id>` otherwise and shows agent, state, plan or task, last seen, folder, the detail and the last status line; a handoff item shows the plan title, plan, task and handoff time. Banners say when the host call failed, when Dibs is off or a Dibs read failed, and when the wake queue could not be read. `embed=1` is kept on the form and links. The Archived panel on the dashboard links here ("Loose ends"). Tests: `tests/test_ui_loose_ends.php`; there is no browser test. The MCP connector does not expose it.

## Offline reading

`public/sw.js` (`public/js/offline.js` registers it on every page) keeps the last copy of what was read and serves it when the server, the tunnel or Cloudflare Access cannot be reached. Navigations and same-origin reads are network-first with a cache fallback: the session page, its `/history` pages, session detail, the session list, the dashboard fragment and opened files (`/session_file.php`, `/session_file_raw.php`, uploaded attachments). A cross-origin redirect counts as offline, because that is how Access answers.

What that means in practice:

- The **first** load only registers the worker; from the next load on, whatever was read is cached. A page never opened on the device answers "Not saved offline yet".
- While a served copy is shown, a pill at the top says **Offline - saved N ago**, and the page carries `data-offline="1"`. The next successful read, or a fresh online load, clears it. The dashboard and session pages clear it from their own polls; the Attention and Loose ends pages clear it from the `/attention-count` read that `ui-attention-badge.js` makes on every load (`X-Sessioneer-Offline: 1` keeps or shows the pill, any other answer hides it).
- A POST (send, answer, rename) is never answered from cache: offline it fails like any other network error.
- Everything is per **origin**. The same site reached through two hostnames (Cloudflare and a Tailscale `*.ts.net` name) has two independent caches and two Home Screen apps.
- Nothing expires by itself. A cache entry stays until iOS or the user removes it: Safari's **Settings → Safari → Advanced → Website Data**, or storage pressure. A Home Screen web app is exempt from the 7-day cap on script-writable storage that a plain Safari tab gets, which is the main reason to install it; the page also asks for persistent storage.
- A service worker that is replaced does not drop the read cache (only caches whose names are no longer used are deleted), so a deploy does not empty it; the next online visit simply refreshes what it reads.

**Share as Markdown** in the details sheet exports the messages loaded on the device (headings per message, tool calls and output fenced, images and files named) to the share sheet, or the clipboard where there is none. It is the copy that survives even a cleared cache, and it lists what it left out when older messages were never loaded.

## Archived-session page (`/archived-session?agent_session_id=<id>`)

A dormant conversation opens in the same page shell as the session page,
booted read only (`archived: true` in the bootstrap, `jump_line` supported).
The transcript comes from `/archived-history` (the
`archived_session_history` call as JSON entries, rendered by the same
`ui-session.js` code, so bubbles, tool calls, images and attachments match the
live page); there is no polling and no composer. Each archived row also shows the full conversation id
in monospace, because that is what an agent names when it refers to the conversation. The same left swipe as a live
session opens the sessions popup (`public/js/ui-session-list.js`, shared by both
pages, with the agent and profile filters), and a right swipe goes back in
history or to the dashboard when there is none. `ui-archived.js` adds the
details sheet, search and **Resume**: a footer button and a details-sheet action
posting `resume` (headless, with the account) to `/action` and following the
redirect into the new live session. That is also how an archived conversation is
unarchived. Search covers this conversation (jumping to the hit) and all
sessions (live hits open the session page, archived ones this page). Archived
rows on the dashboard and archived search hits link here. The JSON
endpoints it uses (`archived_session_search.php`, `archived_session_attachment.php`,
`search_sessions.php`) are the shared API and stay. Antigravity conversations (no
headless form) show no Resume.

## Host-agent additions for the session page

Additive changes:

- `session_history` takes `include_thinking`. Only then are an assistant's
  reasoning blocks returned, as `{kind: "thinking", text}` blocks; a model that
  does not persist its reasoning writes empty ones, which stay dropped.
- `session_detail` carries `starred` and `resume_command` (the `cd ... && claude
  --resume <id>` line, with the account's `CLAUDE_CONFIG_DIR` and binary when the
  session runs under a work profile; Codex and OpenCode have their own forms,
  Ollama and Antigravity none).
- `session_detail` includes `tags`, a list of normalized strings, empty when
  the session has no tags. The dashboard `list` rows carry the same field.

- A headless Claude `AskUserQuestion` answer may carry a typed answer inside a
  multi-select list (`[1, {"text": "..."}]`); a blank one is refused.

The preview server talks to the installed host agent (the live checkout), so
these show up on it only after they are merged and deployed.

## Running a second instance

The container serves `public/` with `php -S` behind a bind-mount. To
preview a worktree on the LAN without touching it, run the same server natively:

```bash
cd <worktree>
composer install   # vendor/ is not committed
SESSIONEER_AGENT_SOCKET=/run/user/1000/sessioneer-agent.sock \
SESSIONEER_BIND_ADDR=<lan ip> PHP_CLI_SERVER_WORKERS=4 \
  php -S <lan ip>:<free port> -t public public/index.php
```

It talks to the real host agent, so actions are real. The Host allowlist accepts
the bind address.

The Details Actions section checks `flow_continuation` once when opened and recommends Rotate session or Take over in new session, with a reason. A live idle source with a readable empty claims list and a current handoff or plan recommends rotation; unavailable or unsafe facts recommend takeover. The check is read-only. Rotate posts `flow_continue_rotate`, which checks the source, claims and offer again before starting a receiver; an idle source without ready context or clear claims is asked to prepare rotation instead. Both choices remain available, including on archived conversations, where rotation is refused if the source is unavailable.

## Collapsed card details

A dashboard card shows its title row, its chips, the flow band, the fact chips (task, commit, tests), the wait line, More context and a blocked prompt. The session name, folder,
status line, preview and "since you looked" lines sit under a **Details** chip and start collapsed. The
open state is kept per session name in memory (`state.cardOpen`) and re-applied after every poll, so a refresh
does not close a card you opened.

## History retention page

History search links to **Retention** (`/history-retention`). Archived conversations
with imported history or snapshots appear under **Needs approval**, **Eligible**,
**Waiting**, **Dibs unreadable** or **Kept**. Waiting shows the eligibility date.
**Approve cleanup** and **Revoke approval** manage consent for open or unbound work;
**Keep** pins a conversation durably and **Unkeep** clears that pin. Kept sessions
are never cleaned. **Recently cleaned** shows cleanup reasons and removed counts.
A banner explains when Dibs is off or unreadable. All preference forms require the
session CSRF token and same origin; each response refreshes the list. The page
preserves embedded mode. Saving approval does not run cleanup immediately.
