# Feature reference

This is Sessioneer's current five-agent capability and implementation
reference. The README is the installation guide; this document answers which
agent supports a feature, what mechanism provides it, and where parity is
intentionally incomplete.

Legend: **✓** supported · **◐** supported with a caveat · **✗** unavailable ·
**—** not applicable.

## Runtime and integration map

| Agent | Session prefix | Runtime | Conversation source | Activity / blocked source | Write path |
|---|---:|---|---|---|---|
| Claude Code | `claude-headless-*` headless (default) / `cc-*` tmux | headless (`claude -p` owned by the headless manager) by default, or tmux | Claude JSONL | tmux: seven Claude hooks, narrow pane fallbacks; headless: the process's own event stream | tmux key input, or the manager's stdin |
| Antigravity | `ag-*` | tmux | `transcript_full.jsonl` | Four Antigravity hooks plus the pane for approval visibility | tmux key input |
| OpenCode | `ses_*` headless / `oc-*` tmux | `opencode serve` by default, tmux fallback | `opencode.db` | Serve API, SQLite, permissions plugin, and TUI pane where necessary | serve API or tmux key input |
| Codex | native thread UUID | headless only | Codex rollout JSONL and app-server | Bridge attached to the managed daemon Codex Remote also uses (private app-server as fallback); Codex hooks as a fallback signal | Persistent queue after materialization; private bridge for a new thread's first turn and owned prompt replies |
| Ollama | `ollama-headless-*` | headless only | Sessioneer's own JSONL under `$SIDECAR_DIR/ollama/` | The turn worker's own status writes; there are no prompts to answer | `POST /api/chat`, one detached worker per turn |

All host-only work goes through `host-agent/`; the web container never controls
tmux, agent daemons, process tables, or user configuration directly.

## Capability matrix

The dashboard supports selecting up to 20 writable headless sessions and sending
one message sequentially, with per-session results and optional recipient lists.
It can also schedule a shared message for selected sessions at a chosen time
or one minute after each session's own quota reset, checking conversation
identity and account and reporting each scheduling result.
The Review sessions button prepares an editable prompt for a new session to
assess inactive sessions and recommend next actions.
Saved messages are shared across devices and available in the session composer.

| Capability | Claude Code | Antigravity | OpenCode | Codex |
|---|---:|---:|---:|---:|
| List / open / kill | ✓ | ✓ | ✓ | ✓ (kill archives the thread) |
| Create in selected workdir | ✓ | ✓ | ✓ | ✓ |
| Launch, resume, wait and kill from the `sessioneer` CLI | ✓ | ✗ | ✓ serve-hosted, no effort, mode or tool flags | ✓ `--mode plan\|full`, `--effort`; needs `network_access` in a `workspace-write` sandbox |
| Context and rotation decisions for an idle headless session (`sessioneer --next`, `--rotate`, `--offer`; the dashboard and session-page flow band) | ✓ | ✗ | ◐ quota only, with no context reading; a rotation needs `--agent claude` or `codex` | ✓ |
| Resume archived session | ✓ | ✓ | ✓ | ✓ |
| tmux attach command | ◐ tmux runtime only | ✓ | ◐ TUI runtime only | — |
| Runs without a terminal (headless) | ✓ default, chosen per session | ✗ | ✓ default | ✓ always |
| Discover / take over a bare process | ✓ | ✗ | ✗ | ✗ |
| Working / idle state | ✓ hooks (tmux) / process events (headless) | ✓ hooks | ✓ serve/DB | ✓ bridge + hooks |
| Detect a pending permission | ✓ | ✓ pane | ✓ | ◐ owned prompts are answerable; Remote prompts are observe-only |
| Display exact tool details | ✓ hook | ◐ hook metadata + pane | ◐ depends on plugin/API shape | ◐ hook context for Remote; full bridge payload when owned |
| Approve / deny in Sessioneer | ✓ | ✓ | ✓ | ◐ Sessioneer-owned prompts only |
| Answer free-text / structured question | ✓ | ◐ agent UI dependent | ✓ | ◐ Sessioneer-owned prompts only |
| Multi-question form | ✓ | — | ◐ OpenCode question shape | ◐ Sessioneer-owned `request_user_input` and MCP elicitation forms |
| Send a normal message | ✓ | ✓ | ✓ | ✓ queued across owners after the thread is materialized |
| Interrupt active turn | ✓ | ✓ | ✓ | ◐ private-bridge-owned turn only |
| Select model when creating | ✓ | ✗ UI uses default | ✓ | ✓ |
| Switch model in a live session | ✓ | ✓ account-wide setting | ✓ | ✓ |
| Choose starting mode at creation | ✓ (CLI also `dontAsk`) | ◐ `accept edits` / `plan` | ✗ | ✗ |
| Per-session tool allow/deny lists (`--allowed-tools`, `--disallowed-tools`; CLI, new session) | ✓ | ✗ | ✗ | ✗ |
| Switch interaction mode in a live session | ✓ | ✗ | ✗ | ✗ |
| Switch reasoning effort in the UI | ✓ headless | ✗ | ✗ | ✓ |
| Live transcript and forward polling | ✓ | ✓ | ✓ | ✓ |
| Archived transcript / cwd / title | ✓ | ✓ | ✓ | ✓ |
| Dashboard-wide content search | ✓ | ✗ | ✓ | ✗ |
| Per-session content search | ✓ | ✗ | ✓ | ✗ |
| Usage / quota display | ✓ per configured account | ✓ optional timer | ✓ | ✓ app-server rate limits |
| Context-window % on the session page | ✓ both runtimes, when reported | ✗ | ✗ | ◐ bridge token-usage snapshot required |
| Git worktree indicator | ◐ tmux runtime only | ✗ | ✗ | ✗ |
| Multiple accounts (profiles) | ✓ | ✗ | ✗ | ✗ |
| File upload / attachment send | ✓ | ✓ | ✓ | ✓ |
| Web Push on needs-you / problem / finished state | ✓ | ✓ | ✓ | ✓, including observe-only Remote blocks |

## Claude Code implementation

`ClaudeCodeAdapter` supports `RuntimeType::TMUX` and `RuntimeType::HEADLESS`
(see "Headless runtime" below). New sessions receive an explicit UUID through
`claude --session-id`; in tmux the `SessionStart` hook repairs the sidecar if
Claude rotates that ID after `/clear`, resume, or a fork (a headless session
follows the id from its process's own `init` events instead).

Sessioneer installs these entries in `~/.claude/settings.json`:

- `SessionStart`: bind or repair transcript identity.
- `UserPromptSubmit`: mark the session working and record mode.
- `PreToolUse`: retain full tool name/input, including `AskUserQuestion`.
- `PermissionRequest`: mark the session blocked with authoritative tool
  context.
- `Stop`: mark idle and retain last-response/error data.

Status writes are scoped by `SESSIONEER_SESSION_NAME`; Stop also records the
[session record](cli.md#session-record) for tracked tmux and headless sessions
through `SESSIONEER_SELF`. A manually started process without either variable
does not become tracked.
Sessioneer answers through the tmux TUI. Initial folder trust and the visible
tab of `AskUserQuestion` are read from the pane because Claude's hook payload
cannot represent those states completely. Multi-question calls retain the
full hook payload and are answered as a single validated key sequence.

Claude is the only integration with process-table discovery and **Take over**
for sessions started outside Sessioneer. Discovery covers not just a plain
`claude` process started by hand, but also a worker dispatched through the
CLI's own background daemon (a `bg-spare`/`bg-pty-host` warm-pool pair used
to start new/resumed sessions instantly) - identified with certainty via
either an explicit `--resume`/`--session-id` in the process's own argv, or
the daemon's own `~/.claude/daemon/roster.json` worker registry, never a
guess. The dashboard shows each identified bare row's real title
automatically (no click needed) and collapses a daemon worker's two real
processes (the pty-host wrapper, whose own cwd never leaves the daemon's
internal pool path, plus its REPL child, whose cwd is the real project
folder) into one row rather than showing both separately. **Take over** on
a daemon-managed worker kills both halves of the pair (not just the one
clicked) and resumes into the real project cwd, including projects under the system temporary directory. A wrapper takeover is refused before stopping either process if the roster and live child cannot corroborate that directory. A headless session's own
process is not a bare one: it is left out of the discovery list, and Kill and
Take over refuse it (stop it, or switch it to a terminal, from its own row).
Likewise a `claude` process whose parent is also `claude` (the worker `claude rc`
Remote Control spawns for its one conversation) is not listed; only the parent is.
Take over waits for the stopped process to actually exit (up to
`TAKE_OVER_EXIT_WAIT_SECONDS`, default 15) before resuming its conversation,
since a real Claude can take seconds to shut down; if it is still running at
the deadline the conversation is left for the Archived list and the message
says so. A row this can't identify
with certainty still falls back to the pre-existing closest-start-time
heuristic, clearly labeled as a guess. In tmux, model and permission-mode
changes drive Claude's own pickers. The model dropdowns (session page and New Session
form) list Claude's families and label each with the newest full name Sessioneer
has read for it ("Opus 5.5"), parsed from the raw model ids in transcripts and
headless status; a family not seen yet keeps its plain name. Quota comes from the status-line JSON marker of
tmux sessions and from the rate-limit events of headless sessions (a headless
process renders no status line); both write the same state for that account
(one row per account, keyed by its resolved config dir) through one merge
rule, and it is unavailable until either has run once.

Claude Code alone also supports multiple accounts ("profiles") - a session can
be spawned under a different `CLAUDE_CONFIG_DIR` (e.g. a separate work
account) instead of always using this process's own default, named in
`host-agent/config/agents.php`. The default (and a profile without a
`config_dir`) runs with `CLAUDE_CONFIG_DIR` removed from the launched
process's environment, so a value inherited from the spawner can never pick
the account (tmux and headless, new and resumed alike). A profile is picked from the New Session
form's Account selector when more than one is configured, persists on the
session's sidecar, and is threaded through spawn/resume, transcript lookup,
archived-session listing, and hook install/health checks so a work-profile
session behaves identically to the default account everywhere. A small
"Personal"/"Work" badge shows which account a session belongs to on every
session row, the session header, and the archived-session viewer, and the
quota footer shows one row per configured account instead of a single global
figure - each account's statusline write is tagged by its own
`CLAUDE_CONFIG_DIR` so two accounts' quota readings never overwrite each
other.

The push-check timer lists headless Claude sessions through the same code path
as the dashboard, so a headless session waiting on a prompt notifies with the
prompt itself.

Claude Code deletes its own transcripts once they are older than
`cleanupPeriodDays` (default 30). The daily `sessioneer-history-snapshot` timer
copies every transcript within `HISTORY_SNAPSHOT_MARGIN_DAYS` (default 7) of that
age into `HISTORY_SNAPSHOT_DIR`, one owner-only copy per content hash, and drops a
copy once a newer one of the same conversation contains it. The health box shows
each account's effective `cleanupPeriodDays` (managed settings, then the account's
`settings.json`, else 30) and turns red for an invalid value or a period no longer
than the margin. Project and local settings are not read. `install.sh` installs the
timer without enabling it; see docs/state.md, "Transcript snapshots".

The launch ledger also keeps what each conversation produced, taken from its imported
history: the final reply, commits, pull request URLs, test outcomes and the Dibs
comments, completions and releases it wrote. `sessioneer --ledger TARGET` prints them
under `Results:`; see docs/state.md, `ledger_results`.

`sessioneer --loose-ends` and the dashboard's Loose ends page list work that stopped
without a next owner, from the ledger joined with Dibs and the wake queue: an archived
conversation that never reported done while its plan has open steps, a conversation never
bound to a task or plan, "Waiting on other work" with nothing scheduled to wake it, a
plan whose newest handoff nobody picked up, and "Continue in a different session" with
nothing launched. See docs/cli.md, "Loose ends".

Archiving refuses an unfinished session (last state not done and no handoff on its task or
plan newer than its last turn) unless you confirm on the dashboard or pass
`sessioneer --kill TARGET --force-archive REASON`; the reason is kept on the ledger. See
docs/cli.md, "Archive guard".

A session that is done runs `sessioneer --finish`: Sessioneer checks that it holds no claim,
that its step is closed or handed off and that its plan has a next owner, then tells its
launcher it is done, or archives it once idle when it has no launcher. `--keep` renames it
"[idle: waiting for next job]" instead. A plan left with no next owner, by a finish or any
other archive, is marked stalled on the attention page. See docs/cli.md, "Archive lifecycle".

### Launch from the command line

`bin/sessioneer` starts a headless Claude (or, with `--agent codex`, Codex, or
`--agent opencode`, a serve-hosted OpenCode) session with a first prompt, resumes
an archived conversation, or delivers a prompt to the session already tracking a
conversation id, so scripts and other sessions can spawn a continuation that
shows up in the dashboard. `--agent ollama` launches a local chat model.
`--list` shows headless sessions and `--kill` stops
one (refusing a working or blocked session without `--force`). `--show` prints a
session with the prompt it is blocked on and its [session record](cli.md#session-record)
(goal, task, status line, last commit and test; written by the Claude and Codex hooks).
`--answer` answers it, `--interrupt`
stops its turn, `--wake TARGET --at TIME [prompt]` schedules an `at` job that sends the prompt (default `continue`) to the session later, `--bare` lists Claude processes running in a terminal Sessioneer
did not start and `--take-over` continues one as a headless session. `--usage` prints
the last known usage stats for every agent and Claude account as JSON. `--wait [--timeout N]` blocks until the launched session is idle and
prints its final assistant message, exiting 1 on an error or timeout. `--effort LEVEL` sets the reasoning level of a new or resumed session (agent + model + effort in one launch). Claude and Codex; see
[cli.md](cli.md).

**Quota reset scheduling.** `sessioneer --resets` lists each agent profile's stored reset time; `sessioneer --schedule-reset AGENT[:PROFILE] --approve` with `--wake TARGET`, `--handoff ID` or `--plan ID` queues one `at` job a minute after it (host actions `flow_resets` and `flow_schedule`; the dashboard band's per-profile **Wait for reset** buttons post the same action, and only a tap does). A wake resumes the conversation; a handoff or plan starts a fresh session of that agent and profile with the continuation prompt. A wake must name the session's own agent and profile. Looking for the pending job and creating one are one locked step (a lock file in the cache directory), so concurrent identical requests queue one job. The request is refused before any job when approval is missing, the agent, profile, reset or context is wrong, the reset time sent differs by more than 120 seconds from the stored one (stale; the job time and repeat check use the stored reset), or `atd` is not running (`SESSIONEER_ATD_CHECK_CMD`, default `systemctl is-active --quiet atd`). A repeat returns the pending job. Fresh-start jobs appear in `--wake-list` and the wake-ups fold (as a new session, with no session link) and are cancelled only through `--wake-cancel`. See [cli.md](cli.md).

**Scheduled wake-ups.** The pending wake-ups are read from the `at` queue on each request; Sessioneer keeps no record of its own. Only jobs this checkout created are listed or changed: a job counts when its body parses in full to the shape `--wake` writes and runs this checkout's `bin/sessioneer`. Other `at` jobs are never shown, changed or removed. Each wake-up shows its time, its state (`scheduled`, `running` or `overdue`), its session, and a 160-character prompt preview; the full prompt loads on demand. The dashboard rows also show the agent, the account, the model and the working directory. The model is the one the conversation is on, or `default model` for a job that starts a new session. **Edit** changes a waiting wake-up's time and prompt from the dashboard or the session details sheet. Because `at` cannot change a job, Sessioneer queues the replacement first and then removes the old job, so the job number changes. A job that starts a new session keeps its opening `Continue from the handoff in Dibs task N` or `Continue Dibs plan N`. A session cannot edit a wake-up. Cancel checks the job again in the same request and removes it only while it is still waiting, so a running wake-up cannot be cancelled. The session details sheet lists that session's wake-ups, each with Cancel behind a confirm step. The dashboard has a closed **Scheduled wake-ups (N)** fold at the foot of the Sessions panel, hidden when there are none and refreshed every 60 seconds while the page is visible. A session card shows a clock chip (count and next time) while it has a wake-up pending. The archived-session page does not list wake-ups. Cancel is allowed from a session, but a session that wants to cancel a wake-up the user did not request must first ask the user with the ask-user tool. Nothing in the code enforces this; the rule is written in the `--wake-cancel` help text and in [cli.md](cli.md). Two settings are read from the host agent's environment: `AT_BIN` (default `at`) names the `at` binary, and `WAKE_CHIP_CACHE_TTL_SECONDS` (default 15; 0 turns the cache off) sets how long the card chips reuse one queue read, so a dashboard poll does not start `at` for every card. The cache lives in the per-user cache directory and is cleared by any schedule, edit or cancel.

### Headless runtime

A Claude session can also run without a terminal. Sessioneer's headless runtime
drives the installed `claude` binary as a child process (`claude -p` with
stream-json input and output) on your own logged-in claude.ai account: usage
counts against the plan's own windows (the five-hour and seven-day limits the
quota footer shows) and no API key is involved. That is a different thing from
the Claude Agent SDK library, which authenticates with an API key or a Claude
Platform account and bills pay-as-you-go. Sessioneer enforces the difference: it
removes `ANTHROPIC_API_KEY`/`ANTHROPIC_AUTH_TOKEN` from the process, never passes
`--bare` (which ignores the login), kills a process whose `init` event reports an
`apiKeySource` other than `none` and refuses further starts until that is fixed,
and refuses new starts while Claude reports pay-as-you-go overage in use; the
health box shows both conditions. Headless is the default runtime for new
Claude sessions; tmux remains a fully supported runtime, chosen per session.

This is for one person running their own installed CLI on their own login. It
is not meant to be hosted for other people: Anthropic's terms do not let a third
party offer claude.ai login or its rate limits in their own product (README,
"Intended use").

One persistent host-native service, `sessioneer-claude-headless-manager.service`
(installed by `host-agent/install.sh` once `CLAUDE_BIN` is set), owns one process
per active session, and the socket-activated host agent talks to it over a UNIX
socket. The process is a cache and the session's sidecar row is the truth: a
session with no process ("dormant") is resumed with `--resume` by its next
message, a process idle for `CLAUDE_HEADLESS_IDLE_SECONDS` (default 1800) is
stopped, and at most `CLAUDE_HEADLESS_MAX_CHILDREN` (default 8) run at once. The
service loads its code once, so restart it after editing it; restarting it stops
every process, sessions resume on their next message, and any open prompt is
lost.

A message waits briefly for the process's `UserPromptSubmit` hooks to run before
it is acknowledged. If a hook refuses the prompt (for example one that holds the
first message after a long idle gap because the prompt cache has expired), the
sender gets "Prompt not sent: <the hook's reason>" instead of a delivery
confirmation: the CLI exits non-zero and the dashboard shows the same text as the
session's last turn error. Re-sending the same prompt goes through.

The New Session form's "Runs in" list preselects Headless, with Terminal (tmux)
as the alternative; a new session started while the manager is down fails with a
"Cannot reach Claude headless manager" message rather than quietly opening a
terminal. Existing conversations move with the **Headless** button on an
archived Claude row or the per-row switch between runtimes (the old process is
stopped completely first, and a busy session or one with no transcript yet is
refused); Resume and Take over are headless as well, and the archived row's **Terminal** button is the opt-in to a pane. Permission approvals, `AskUserQuestion`
(single and multi-question; any question, multi-select included, also takes a typed answer, sent as a
`{"text": ...}` entry next to the checked option positions), plan approval, interrupt, queued messages, image
attachments and model, permission-mode and reasoning-effort changes all work through the process's
own structured events, and the transcript view still reads the same transcript
file. Concurrent permission prompts (parallel subagents) queue by request id: the
dashboard shows the oldest, the next appears once it is answered, and the session
stays blocked until the queue is empty. A turn ending normally leaves open
requests answerable (a subagent may still be waiting on one); an aborted turn
or the process exiting clears them (see "Known parity gaps"). A permission mode that Claude does not apply (`auto` was silently ignored on
2.1.278) is flagged on the session instead of trusted. There is no terminal to
attach to; to continue a conversation in one, switch the session to the terminal
runtime. A headless session's own process never appears under "other Claude
processes", and Kill and Take over refuse it.

The footer groups model, permission mode and reasoning effort on one row, including
on narrow phones. Effort offers Default, Low, Medium, High, Xhigh and Max. Changes
are session-only, apply to subsequent requests without restarting the process, and
are saved for a dormant session's next message. Default clears the saved override.
Polling displays the CLI's applied level, including model or environment limits,
rather than assuming the requested level took effect. Rejections appear below
the controls; tmux and CLIs/models without live effort reporting show a disabled
effort selector. The control protocol was checked against Claude Code 2.1.306.

Slash commands are ordinary messages that start with `/` (checked against Claude
Code 2.1.278):

- Commands that run locally (`/context`, `/usage`, `/model <name>`, `/mcp`) answer
  without a model call, so they use no plan quota; the model does see their
  output on later turns. Prefer the model and mode pickers over `/model`, which
  report their result in a structured way.
- Terminal-only commands (`/theme`, `/add-dir`) reply "isn't available in this
  environment" and change nothing. In particular `/add-dir` cannot grant access to
  another directory mid-session; extra directories must be given when the process
  starts (`--add-dir`), which Sessioneer does not offer yet.
- A `/name` that Claude Code does not recognise is not rejected: it is sent to the
  model as an ordinary message and spends a turn, so a typo costs plan quota.
- A command sent while a turn is running is queued like any message.

The health box's "Claude Code headless" section reports the manager, the credential
in use (with the date the claude.ai login ends, taken from the `credential_expires_at` field of the
newest headless `result`; red within 10 days of it or after it, until `claude auth login`), the CLI version against the one this handling was verified on, capacity and
whether the quota footer is current. When it is stale, the detail names the account of the
manager's last reading and whether that reading was stored; a reading with no usable
`five_hour`/`seven_day` window is not stored and is logged by the manager.

### Claude Code implementation entry points

- `host-agent/lib/Agents/ClaudeCodeAdapter.php`
- `host-agent/lib/Services/HookService.php`
- `host-agent/hooks/*.php`
- `host-agent/lib/Services/PromptInteractionService.php`
- `host-agent/lib/Services/TranscriptService.php`
- `host-agent/config/agents.php` (profile definitions)
- `host-agent/claude_headless_manager.php`, `host-agent/lib/Runtimes/ClaudeHeadlessManager.php` and `ClaudeHeadlessChild.php` (the persistent manager and its processes)
- `host-agent/lib/Runtimes/ClaudeHeadlessRuntime.php`, `ClaudeHeadlessManagerClient.php`, `ClaudeHeadlessPromptProtocol.php` (the runtime the host agent uses)
- `host-agent/lib/Services/SessionRuntimeSwitchService.php` (switching a session between runtimes)
- `host-agent/lib/Services/QuotaService.php` (per-account quota)
- `host-agent/lib/Services/QuotaLiveStateWriter.php` (merges both quota writers' readings)
- `host-agent/lib/Services/ClaudeHeadlessHealthService.php` (headless health-box checks)
- `src/lib/Views/UiView.php` (account badge)

## Antigravity implementation

`AntigravityAdapter` is tmux-only. As of `agy` 1.4.12 a headless mode exists
(`agy --print= --input-format stream-json --output-format stream-json`: one
NDJSON `{"event":"user","message":{"content":...}}` per turn, a `result` event
back, `--conversation <id>` to resume), but a tool that needs approval is
auto-denied there instead of prompting, so Sessioneer does not use it. A new `agy` process cannot be assigned a
conversation ID up front, so `PreInvocation` learns `conversationId` from the
first model turn and binds it to the `ag-*` sidecar.

Four hooks are stored under the `sessioneer` group in
`~/.gemini/config/hooks.json`:

- `PreInvocation`: bind identity and mark working.
- `PreToolUse`: save tool metadata while returning Antigravity's neutral/safe
  `ask` decision.
- `PostToolUse`: clear completed pending-tool metadata.
- `Stop`: mark idle and preserve the last response or pane-only turn error.

Antigravity's tested hook API does not reliably signal that its interactive
approval dialog is currently on screen. `AntigravityPromptParser` therefore
recognizes the live pane structurally and the normal tmux answer path drives
the actual dialog. This is a deliberate exception to hook-based lifecycle
tracking, not a general text-based working/idle heuristic.

The hooks are global to every `agy` process, but their scripts only persist
state when `SESSIONEER_SESSION_NAME` exists. Install them explicitly as shown
in the README. The separate quota timer periodically invokes `agy -p "/usage"`
and is opt-in. Live model switching changes Antigravity's account-wide default
because the CLI exposes no session-local equivalent.

Implementation entry points:

- `host-agent/lib/Agents/AntigravityAdapter.php`
- `host-agent/lib/Services/AntigravityHookService.php`
- `host-agent/hooks/antigravity/*.php`
- `host-agent/lib/Services/AntigravityPromptParser.php`
- `host-agent/lib/Services/AntigravityTranscriptService.php`

## OpenCode implementation

`OpenCodeAdapter` offers `RuntimeType::HEADLESS` first and tmux second. The
installer enables `opencode-serve.service` and `sessioneer-opencode-events.service`; the headless runtime uses
OpenCode's HTTP API for lifecycle, messages, questions, and prompt replies.
The TUI fallback is driven through tmux.

OpenCode assigns its `ses_*` identifier only after the first prompt creates a
database row. Sessioneer finds that row by workdir and spawn time and repairs
the sidecar reactively. Transcripts, token/cost data, and archive metadata come
from OpenCode's local SQLite database, reading both storage generations: the
legacy `session`/`message`/`part` tables and the `session_v2`/`session_message`
pair that 2.x writes new sessions to. A turn that ends in a provider error
appears in the transcript as an `Error: …` line rather than an empty reply.

The global `sessioneer-permissions.js` plugin mirrors a pending permission into
a local store, using v2's `ctx.permission.hook("evaluate")` and
`ctx.event.subscribe(...)`; the primary source is the directory-scoped
`GET /api/permission/request`, queried once per live session directory, so a
project-directory request is not hidden behind the server's own cwd. For TUI
sessions, the pane is the final authority that the permission dialog is still
visible; this prevents a stale plugin record from showing answer controls after
the dialog has gone away. Headless questions arrive over directory-scoped SSE and retain
their server request IDs in the status store, protected from polling resets.
Replies validate selections/custom text and use HTTP, including the scoped
legacy reply endpoint when the v2 route is unavailable. Transcript question
cards share the existing AJAX answer controls; SQLite remains the history source.

The health box verifies both `opencode-serve.service` and the installed plugin
file. Restart the service and existing TUIs after updating the plugin. OpenCode
supports model selection but has no equivalent to Sessioneer's Claude-style
mode enum. Dashboard-wide and per-session search use the OpenCode-specific
SQLite search implementation.

Implementation entry points:

- `host-agent/lib/Agents/OpenCodeAdapter.php`
- `host-agent/lib/Runtimes/HeadlessRuntime.php`
- `host-agent/lib/Runtimes/OpenCodeServeClient.php`
- `host-agent/opencode-plugins/sessioneer-permissions.js`
- `host-agent/lib/Services/OpenCodeTranscriptService.php`
- `host-agent/lib/Services/OpenCodeQuestionService.php`

## Codex implementation

`CodexAdapter` supports only `RuntimeType::HEADLESS`; there is no Codex tmux
path. Two separate transports serve different purposes:

1. `sessioneer-codex-bridge.service` holds a long-lived connection to the
   managed app-server daemon (WebSocket on `CODEX_DAEMON_SOCKET`), the one Codex
   Remote uses, or a private `codex app-server --stdio` child when the daemon is
   down. It creates threads, handles the first turn before a rollout exists,
   reads/archives threads, updates model/effort, and loads (`thread/resume`)
   every thread the daemon reports or that becomes active so it receives that
   thread's prompts.
2. `codex queue --thread <id> --message <text>` appends normal user messages
   through Codex's persistent thread queue once a rollout exists. This path is
   not tied to the private connection, so it works for a materialized thread
   started or currently loaded by Codex Remote. Queued turns are FIFO and wait
   behind an active turn.
   Accepted messages show a dimmed "Queued" entry until the transcript confirms
   them. The thinking indicator follows the live thread status.

Quota failures appear as a readable error in the session conversation, including
Codex's reset guidance when supplied. The latest turn is read directly so queued
turns are covered even when they run outside Sessioneer's private bridge. Starting
a new turn clears the previous error.

Approval and `request_user_input` response IDs are scoped to a connection, but
the daemon sends each request to every connection that has the thread loaded
and tells the others (`serverRequest/resolved`) once one has answered. With the
bridge attached to the daemon, a prompt is answerable in Sessioneer and in
Codex Remote, whoever started the thread. A request the bridge cannot receive
(the private fallback, or a thread it has not loaded yet) shows only as a
blocked status from the thread's `waitingOnApproval`/`waitingOnUserInput` flag
and the hooks, without answer controls. A pending prompt is dropped only by its
own resolved notice, an answer, or the thread leaving the active state, never
by an unrelated status event; an approval the automatic reviewer
(`approvals_reviewer`) settles itself clears the observe-only notice when its
review completes. Queueing another message neither answers a prompt nor
transfers ownership.

An MCP server's elicitation (`mcpServer/elicitation/request`) is a prompt too.
A `url` elicitation, and a `form` one with no fields, shows the server's
message with **Accept**, **Decline** and **Cancel**. A `form` with fields becomes
a question form: one question per field in schema order (single and multi-select
enums, Yes/No for a boolean, typed text for a string or number), with the
schema's `required`, length, range and item-count limits checked before anything
is sent; an answer that breaks one is refused and the prompt stays open.
**Interrupt** on a session with a pending elicitation cancels it first, which is
the way to decline a form. A request Sessioneer cannot show (a device-verification
or vendor form mode, a schema with an unsupported field type) is declined at
once, and any other server request it does not handle (`item/tool/call`, token
refresh, attestation, the legacy approval methods) gets a JSON-RPC error reply,
so Codex continues instead of waiting for an answer that never comes. Either way
the session's turn error line names the request that was refused until the next
turn starts, and the bridge logs it. A request that names no thread is refused
the same way.

Sessioneer installs one neutral observer command for eight Codex hook events:
`SessionStart`, `UserPromptSubmit`, `PreToolUse` matched to
`request_user_input`, `PermissionRequest`, wildcard `PostToolUse`, `Stop`,
`Interrupt`, and `SessionEnd`. The observer updates the local status store and
the [session record](cli.md#session-record). In particular, `PostToolUse` clears an external block after an approved
tool finishes. It always returns `{}` and never approves, denies, answers, or
blocks Codex itself.

Codex requires non-managed hooks to be trusted through `/hooks`. New sessions
load the trusted configuration; sessions already open when it changes should
be reopened or resumed. The managed daemon used by Codex Remote is bootstrapped
separately with `codex app-server daemon bootstrap --remote-control`. Its
restart preserves persisted threads but may interrupt an active turn. The
Sessioneer bridge has its own systemd lifecycle and clears prompts
whose connection-scoped response IDs became stale after a restart.

Codex open asks: a Codex agent can leave a question for Andres as a marker on a
whole line of its message, outside code fences: `[ask <id> | question | optA;optB]`
(options optional, at most 6) and `[ask-done <id>]` when it is settled. The `Stop`
and `PostToolUse` hooks read the markers from the thread's rollout file into the
record's `asks` field ([session record](cli.md#session-record)). The headless bridge
also reads asks after completed items and turns, so recording does not depend on
hook delivery. At turn completion it records the final assistant message too. While
an ask is open the session is in the Inbox **Blocked on a prompt** section even when it is working, the
session facts list it under "Open questions", `sessioneer --show` prints it, and
Web Push sends one "asks" push per ask id (the title is the session title plus
"asks", the body the newest question with its options and "(+N more)"). Agents emit
these markers when their instructions request them.

The session page lists the open asks under "Open questions" with one button per
option, a free-text **Reply** and **Dismiss** (see [ui.md](ui.md)). An option sends
`Answer to ask <id>: <option>` to the session and leaves the ask open until the agent
writes `[ask-done <id>]`; **Dismiss** runs the host action `ask_dismiss`, which marks
one open ask `dismissed` (a dismissed ask is not reopened by replaying older markers
and no longer puts the session there).

Implementation entry points:

- `host-agent/lib/Agents/CodexAdapter.php`
- `host-agent/lib/Runtimes/CodexHeadlessRuntime.php`
- `host-agent/codex_bridge.php`
- `host-agent/lib/Services/CodexHookService.php`
- `host-agent/hooks/codex/status.php`
- `host-agent/lib/Services/CodexTranscriptService.php`

## Ollama implementation

A local Ollama model is an agent in Sessioneer's own sense: it has a session
row, a transcript, a status and a dashboard page, and it is launched from the
New Session form or `sessioneer --agent ollama --model <pulled-model>`. It is
deliberately narrow.

- **Headless only, and Sessioneer owns the conversation.** There is no tmux
  pane and no agent-side session object. `OllamaTranscriptService` writes the
  turns to `$SIDECAR_DIR/ollama/<session>.jsonl` in the same
  `{type, message: {role, content}, timestamp}` shape a Claude line uses, so the
  existing transcript viewer, paging and copy affordances read it unchanged.
- **One detached worker per turn.** `OllamaHeadlessRuntime::send_message()`
  appends nothing and returns at once: it stages the prompt and forks
  `host-agent/ollama_turn_worker.php`, which streams `POST /api/chat`, writes
  the answer and sets the final status. A local model can take minutes on one
  answer, and the host agent answers one request per connection while the web
  container runs a single-threaded `php -S`, so an inline turn would freeze the
  dashboard. The worker is a cache, the transcript is the truth: a session whose
  worker died reports idle with "the answer stopped before it finished" rather
  than a permanent spinner. Requires PHP's `pcntl`; the health box says so when
  it is missing.
- **One turn at a time.** A second prompt while the model is answering is
  refused with that reason instead of being queued, so two answers can never
  interleave into one transcript. Interrupt stops the worker and discards the
  partial answer.
- **No tools, no prompts.** The model can only answer in text: no permission
  dialog, no mode, no effort, no attachments. The reason is practical - a small
  local model that invents tool calls is worse than one that answers, and a
  tool loop wants to be built once, against real models.
- **Models come from the server.** The picker lists whatever the configured
  Ollama has pulled, filtered by `/api/show`'s `capabilities` so an embedding
  model never appears as a chat choice. The endpoint is `OLLAMA_URL`
  (default `http://127.0.0.1:11434`), not the Quick Prompt router on 11435:
  that unit keeps one small classification model loaded and would evict it on
  every turn. `host-agent/install.sh` installs `sessioneer-ollama-chat.service`
  for a loopback `OLLAMA_URL`; `tests/ollama_session_classify_baseline_live.php`
  scores a model's classification of the tracked sessions against Sessioneer's
  own status data.
- **No quota row and no archive.** A local model has no usage window, and a
  killed session's transcript file stays on disk: there is no agent-side store
  to discover the conversation back from.

## Shared UI and platform features

- UI: the mobile-first web UI (`/`, `/session`, `/archived-session`; details, coverage and what is
  deferred in `docs/ui.md`). The old classic UI is gone (its URLs answer 404); the old `/v2` page
  URLs redirect to the plain ones.
- Attention: `/attention` brings stalled plans, plans waiting on you, ready-to-merge work and loose ends into one action list. Each plan shows its next step and owner, with a Continue button for stalled plans. Show all adds other plans, project cards and stale work. Every full page links to Attention with a cached badge counting plans that need action. Continue rechecks the plan, live sessions, blockers, quota and workdir before launching a resume packet; it needs `SESSIONEER_STEP_CMD`. **Continue in form** and **New manager** open the New Session form filled with the resume packet or a manager prompt, the Dibs task, and the folder and account of the plan's last session, so you can review them before launching. The existing project status and loose-ends pages remain available. Details in `docs/ui.md`, "Attention page".
- Project status: `/project-status`, linked from the dashboard's Status tab, shows one card per project (counts of
  done, in progress, planned, bugs and requests, plan progress, next up, in-flight claims with a dropped badge, git state,
  and a 7-day timeline) under a cross-project stale list. It is classified on the host from Dibs and git with no model
  call, served from a cache, and marks a card degraded, with the reason, when a source failed. Details in `docs/ui.md`,
  "Project status page", and the actions in `docs/socket.md`.
- Wide layout: from 1100px the session list is a sidebar and the open session or archived transcript shows
  beside it, Search, Archived and Status open over that pane, and `n` jumps to the next session waiting on a
  prompt. Details in `docs/ui.md`, "Wide layout".
- Dashboard Inbox: the Sessions tab opens on an Inbox that sorts every session by what you have to do with
  it (Running, Out of quota, Problems, Blocked on a prompt, Waiting on you to run something, Waiting for your
  review, Waiting on your decision or input, Waiting, Ready for you, Idle), with Projects (one color-coded lane per
  project) and List views one tap away and a project focus that narrows all three. Cards show the recorded
  goal, now line, task, last commit and last test, how long a prompt has waited, how many sessions it blocks,
  and what changed since you last looked. Read state is stored on the server and shared by your devices;
  **Mark read** and **Mark all read** clear it. A banner warns when more than three interactive sessions are
  active. **Answer round** walks through every session blocked on a prompt in turn, answering options, folder trust,
  multi-question forms and open Codex asks in place. **More context** shows the recorded facts at once, an on-demand model summary labelled as a
  summary, and, for a safe status-line wait, one message asking the session to explain itself. No model runs
  without a tap. Details in `docs/ui.md`; settings (`INBOX_*`, `TASK_URL_TEMPLATE`) in
  `host-agent/.env.example`.
- Dropped work: the dashboard lists Dibs tasks that were started and left (the `sessioneer --dropped` list)
  after the session cards, with a one-tap **Resume in new worker** that starts a headless Claude session from the
  step's resume packet (`--resume-packet ID --launch`). Hidden when `SESSIONEER_DROPPED_CMD` is unset or the list
  cannot be read; refuses a task that already has a worker, is no longer dropped, or when the quota is at the park
  line. Details in `docs/ui.md`, "Dropped work"; `DROPPED_DASHBOARD_CACHE_SECONDS` in `host-agent/.env.example`.
- Session names on cards: every card in the dashboard, the sessions popup and the archived list shows the
  session's own name in monospace under its title (the `claude-headless-…`, `cc-…`, `ag-…`, `oc-…` or
  Codex thread id an agent uses), and the card menu copies it. The title is free-form and can be a whole
  prompt; the name is the stable handle for asking an agent about that session.
- Starring: the star on a session card (dashboard and session page) stores a `starred` flag in the
  session's sidecar. The list orders pinned sessions first, then starred, then blocked, working and
  idle, each newest activity first. "Hide idle unstarred" (dashboard, kept in localStorage) hides
  idle sessions that are neither starred nor pinned. Starred cards get a faint amber background.
- Pinning: the pin toggle (session card, sessions popup row, details sheet, or `sessioneer --pin`
  / `--unpin`) stores a `pinned` flag in the sidecar. A pinned session is exempt from the two
  automatic reapers: "Kill inactive" (`CLEANUP_THRESHOLD_SECONDS`, 12 hours) skips it and reports
  it as kept, and the rotation reaper leaves a pinned source alone instead of archiving it.
  Manual Kill, Archive and `--kill` still act, and removing the session removes the pin.
- Offline reading: the service worker caches the pages and reads already visited (transcripts,
  session detail, the list, opened files) and serves them when the server or Cloudflare Access is
  unreachable, with an "Offline - saved N ago" pill; nothing expires on its own, and an installed
  Home Screen app is exempt from Safari's 7-day cap on unvisited sites. The details sheet's
  **Share as Markdown** exports the loaded messages to Notes or Files, which is the copy a cleared
  cache cannot touch. Details in `docs/ui.md`, "Offline reading".
- Renaming: the Rename action on a session card's menu (dashboard; the session page's details
  sheet too) asks for a name and stores it in the
  session's sidecar as
  `custom_title`, for every agent. It overrides the agent's title in the list
  and in the session detail, survives the headless sync that rewrites the
  sidecar, and is dropped when the session is killed. An empty name clears it.
  Names are trimmed, whitespace-collapsed and capped at 120 characters.
- Session tags: dashboard cards and the session page show tag chips. The
  dashboard can filter to sessions carrying a selected tag. The details sheet
  can replace a session's tags, and the New Session form can assign tags at
  launch. Tags are free-form validated labels stored in the session sidecar;
  see [cli.md](cli.md#session-tags-stable-interface) for the stable vocabulary,
  normalization, limits and CLI/host contract.
- Dashboard and session-detail polling pause while the browser tab is hidden;
  manual refresh remains available.
- Transcript blocks support Markdown (including scrollable pipe tables), collapsing, copying, attachments,
  tool-call grouping, subagent/worker lineage, thinking state, and turn errors
  where the source agent records them.
- A message delivered to a Claude Code session while it is working shows where
  it arrived. Your own is a user message, so "load until the last user message"
  stops at it. Another agent's is an **Agent message** card headed "Message from
  <name>" (or "Message from another agent"); it stays visible when subagent
  calls are hidden. Both have a copy button and are searchable. A dimmed
  "Sending…" or "Queued" entry is replaced by a matching user message, not by
  another agent's message.
- A `sessioneer --send` peer message to a busy headless Claude session is marked
  as not coming from the user; idle and tmux receivers get it unmarked. The
  conditions and limits are in [Peer messaging](cli.md#peer-messaging).
- A parent session gets an automatic notice when a child it launched blocks on
  a prompt, ends its turn, stops or rotates, without the child sending a
  message. Rules and limits are in
  [Automatic notices to the parent](cli.md#automatic-notices-to-the-parent).
- Each tool call is one collapsed entry labelled by what it did ("Ran
  <command>", "Edit <path>", ...). When the call carries its own short
  description (Claude Code's Bash `description`, for example), that line
  sits above the label; calls without one show just the label.
- Worker sessions: an OpenCode or Codex session picked up by the headless
  session sync whose title (or first prompt line, for agents with no title
  flag) starts with
  `[WORKER session=<orchestration-id>/<task-id> parent=<parent-session-id>]`
  is treated as a worker dispatched by another session. tmux sessions are
  never tagged. It shows with the tag
  stripped from its title and a link to its parent, and is hidden from the
  dashboard and sidebar lists by default behind **Show worker sessions**. The
  match is lenient (a truncated tag still counts) and `parent=unknown` means
  no parent link. Any orchestrator can use the convention; nothing in
  Sessioneer creates the tag itself.
- Archived sessions are read-only until resumed. Transcript routing, cwd/title
  resolution, paging, and resume routing cover all four agents.
- A Claude session's title is, in order: a rename (`/rename` or `--name`, stored
  as `custom-title`/`agent-name`), Claude's own `ai-title`, the first prompt
  (shortened to 80 characters), then the working directory's name. Headless
  `claude -p` sessions never get an `ai-title`, so they show their first prompt.
- Plan/handoff/todo files are read-only views; todo Markdown is rendered in the
  sidebar.
- Web Push has two levels per kind, `now` (a push) and `digest` (no push; the digest shows it), set with
  `PUSH_LEVEL_NEEDS_YOU` (default `now`), `PUSH_LEVEL_FINISHED` and `PUSH_LEVEL_PROBLEM` (both default `digest`).
  A session that needs you (a pending prompt or a `Waiting on Andres to run:`, `to review:` or `to decide:` status line) pushes once per wait: at once
  while you are away, and after `PUSH_PRESENT_GRACE_SECONDS` (default 120) unanswered while you are present. A
  prompt push carries Approve and Deny actions where the prompt has them. A session that stopped on an error or an
  exhausted quota pushes once per error. A long-enough working-to-idle transition pushes when finished is `now`. For
  Codex Remote a needs-you push carries the notice "Approval required in Codex Remote." (or "Input required in Codex
  Remote."), directing the user back to the owning app.
- End-state webhook (optional): with `SESSIONEER_WEBHOOK_URL` and `SESSIONEER_WEBHOOK_SECRET` set, the push-check
  timer POSTs a signed JSON event once per transition when a session newly needs you, stops on an error or quota, or
  finishes, independently of Web Push. The payload carries ids, the state, the time, the ledger's task and launcher
  and a scrubbed status line, never paths or prompt text; delivery retries twice and is bounded. See
  [webhook.md](webhook.md).
- Away and digest: `sessioneer --away`, `--back` and `--digest` (docs/cli.md, "Away and digest"), the dashboard
  **Away** button, away banner and digest sheet (docs/ui.md), and the `/away` and `/back` slash commands. Away
  changes notifications and the digest only. The digest groups what waits on you (by kind), what finished, what still runs,
  what failed or ended and what waits on other work, since the away began, with no model call. **Answer round**
  from the digest answers every waiting prompt in place.
- The health panel is split into Global, Claude Code, OpenCode, and Codex
  checks. Antigravity hook installation and its optional quota timer currently
  use the manual commands in the README.
- Every session row, the session header, and the archived-session viewer show
  which account a session belongs to (currently meaningful for Claude Code
  only - see its implementation section above); the sidebar's own "This
  session" block shows the current session's id and working directory, each
  with a copy button.
- The session page header shows the workdir's current git branch under the
  title for every agent (any
  session has a workdir, whatever runs in it) - a plain `git branch
  --show-current` in that directory, refreshed on poll, blank for a non-git
  workdir or a detached HEAD. Separate from Claude's own tmux-only,
  statusline-derived worktree name. A headless session's title row also carries
  the same "Headless" pill the dashboard and sidebar rows use.
- Claude Code and Codex session pages show the current context-window percentage
  beside the branch, with the same reading in the expanded quota footer. Both
  update with session polling, including decreases after compaction. On mobile
  session pages, the quota toggle shows compact `5h 24%`, `wk 61%`, and `ctx 18%`
  sections for the selected session/account. Tapping it still opens the full
  table. Quota values refresh with quota polling and context with session polling,
  even while collapsed; unavailable values show a dash. Available 5-hour and
  weekly resets appear as absolute dates and local clock times, including the
  date for resets today, rather than relative countdowns. Reset dates use smaller
  type and stay on one line. The mobile toggle fills its own row with three evenly spaced,
  centered sections, with reset dates beneath the percentages and the model/mode/effort
  controls on the row below. Missing
  usage or a missing/invalid reported window shows `ctx unavailable`, rather than
  zero; context remains visible even when account quota data is unavailable.
  Claude terminal sessions read their own statusLine marker. Headless Claude
  uses the latest main-thread assistant input snapshot (`input_tokens` plus
  cache creation/read input tokens), divided by that model's reported
  `modelUsage.contextWindow`; output, streamed copies and subagent usage are
  excluded. Compaction, conversation/model changes and process respawn clear the
  snapshot until a new response reports usable data. Dormant sessions retain
  their last known reading. Existing records without a measured window stay
  unavailable until a response from the updated manager supplies one. Codex uses
  `thread/tokenUsage/updated.tokenUsage.last.totalTokens` and
  `modelContextWindow`; cumulative `total` counters remain separate footer
  totals and never supply context usage.

## Known parity gaps

1. Bare-process discovery and takeover are Claude Code only.
2. Transcript content search covers Claude Code and OpenCode, not Antigravity
   or Codex.
3. Antigravity must use its pane to confirm/answer approval UI because its hook
   signal is insufficient; model changes are account-wide.
4. OpenCode has no full status-hook plugin or Claude-style mode vocabulary.
5. Codex approvals and `request_user_input` prompts are answerable from
   Sessioneer only while the bridge is attached to the managed daemon and has the
   thread loaded (see the Codex section); with the private fallback they are
   visible but not answerable. Interrupt works only for a turn the bridge saw
   start, so it does not yet cover a turn the phone app started.
6. The dashboard **Install hooks** action covers Claude Code and Codex.
   Antigravity hooks remain an explicit manual install, and OpenCode's plugin is
   installed by `host-agent/install.sh`.
7. Claude headless sessions have no statusline-derived git worktree indicator:
   a headless process renders no terminal statusLine. Context-window usage comes
   from structured snapshots instead.
8. Claude headless sessions have no session-page control to switch runtime and
   no copyable `claude --resume <id>` command to continue in a terminal; the
   switch is on the dashboard row and archived row only. The New Session form
   still offers Headless when the manager is down and fails with a message
   rather than disabling the choice.
9. Resume and Take over are headless by default (the same path as
   `sessioneer --resume` and `--take-over`); a terminal session is an explicit
   opt-in on an archived row and is frozen: bug fixes only. Sessioneer cannot
   pass `--add-dir` to a headless process at start, so `/add-dir` has no way to
   grant another directory.
10. A Claude headless session queues concurrent permission prompts by request
    id and answers each by its own id; Claude withdrawing a request
    (`control_cancel_request`) drops only that entry, and a normally ended turn
    leaves open requests answerable so a waiting background subagent is not
    stranded. An aborted turn (after an interrupt) or the process exiting clears
    the queue. No recorded capture shows Claude withdrawing requests itself on
    an abort, so that clear is a guess at the CLI's behavior; a request that
    stays shown after Claude stopped waiting can be answered harmlessly or
    dismissed by interrupting the session.

## iOS Quick Prompt

The optional bearer-token `POST /api/quick-prompt` uses the existing Claude headless manager and Codex bridge, returns only terminal short answers inline, and otherwise returns a session link (including approval waits). It supports allowlisted project/model/profile choices, deterministic `@sessioneer` hints, bounded waiting, shared rate limiting, and optional idempotency keys. An optional local Ollama router picks agent/account/model/project from the prompt; a session that finishes with a short, tool-free answer is archived, as are failed ones. Claude starts in auto mode by default. Continuation is restricted to compatible live idle Quick Prompt Claude sessions in their original mode; Codex requests create fresh threads. See [quick-prompt.md](quick-prompt.md) for configuration and Shortcuts setup.

Session details recommend rotation or takeover based on the live source, claims and prepared handoff or plan. The recommendation is checked only when the details sheet opens, and rotation rechecks before acting.

## Remote MCP server

An optional MCP server at `POST /mcp` (stateless Streamable HTTP, JSON-RPC) offers twelve read tools: `list_sessions`, `get_session`, `digest`, `quota_resets`, `list_ai_docs`, `get_ai_doc`, `get_cli_usage`, `get_usage`, `get_next`, `list_wakes`, `list_dropped` and `list_peers`. They report each session's end state (finished, working, waiting on a permission or question, quota, errored) without a model call, and every reply is redacted on the host. With `MCP_WRITE_ENABLED=1` and a token approved with the write box ticked (`sessions:write`), ten write tools join them: `launch_session`, `resume_session`, `kill_session`, `schedule_wake`, `cancel_wake`, `schedule_reset`, `rotate_session` and `offer_rotation` (prompts stamped as the connector, workdirs limited to `MCP_LAUNCH_ROOTS`, a stop never forced) beside `send_message` delivers a peer message stamped as the MCP connector, and `answer_prompt` answers a blocked prompt, permission requests included, after re-checking the option label against a fresh read and binding the answer to the prompt you read (`expected_request_id` for a headless session, `expected_fingerprint` from `get_session`'s `prompt_fingerprint` for a tmux one). `send_message` is refused for a tmux session waiting on a prompt, and both tools refuse control characters and blank values. The host agent also needs `MCP_WRITE_ENABLED=1`. Writes are rate limited (`MCP_WRITE_RATE_LIMIT`) and audited without their text. Access needs an opaque bearer token from the built-in OAuth 2.1 server (dynamic client registration limited to allowlisted redirect URIs, PKCE S256, a passphrase-gated approval page with a global lockout, rotating refresh tokens with reuse revocation). It is off unless `MCP_ENABLED=1`. See [mcp.md](mcp.md).

### History retention

Archived imported history and snapshots can be cleaned after a bound task has been
closed for 30 days with no open parent. The period is configurable. Open or unbound
work needs dashboard approval; durable Keep pins always prevent cleanup. Dibs lookup
failures refuse the whole pass. Cursors, original transcripts, ledger records,
events and extracted results survive. The daily cleanup timer is installed disabled;
the entry script supports a dry run. See [storage and retention](state.md#history-retention).
