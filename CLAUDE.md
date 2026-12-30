# CLAUDE.md

Delivery: PR. The default branch has required status checks, so changes land through a throwaway-branch PR (git-workflow skill, GH006); the remote branch name doesn't matter. Commit on the default branch locally; push only after explicit confirmation.

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A personal, single-user web UI for managing Claude Code, Codex, OpenCode
Antigravity and local Ollama sessions (tmux sessions `cc-*`, `oc-*`, `ag-*`,
headless ones including `claude-headless-*`/`ollama-headless-*`) on this dev box — list sessions, see blocked prompts, answer them, send
messages, view transcripts, kill sessions. No database server; state lives in a local SQLite file; no user accounts.
Dashboard access control is the network binding (LAN-only); the optional Quick Prompt API additionally requires a dedicated bearer token.

## Commands

```bash
bash tests/run.sh          # run the whole test suite
bash tests/run.sh --bail   # stop at the first failing test file
bash tests/run.sh --shard N/M  # Nth of M duration-balanced slices (tests/shard-weights.txt, seconds per file); CI runs 3 shards in parallel
bash tests/run.sh --live   # run ONLY the live smoke test (see below) - never part of the default run
```

No Composer test runner, no Pest, and nothing to build to run the app: the JS is
plain files and the CSS is hand-written. A dev-only `package.json` exists for
the JSDoc type-check (`npm run typecheck`) - see CONTRIBUTING.md. `tests/run.sh` runs each
`tests/test_*.php` directly via the `php` CLI. The default suite is
self-isolating: it points `TMUX_SOCKET`/`CLAUDE_BIN`/sidecar paths at
fixtures (`tests/.env.testing`), so it never touches the real tmux server
or spawns a real (billable) `claude` process, and `run.sh` always cleans
up its isolated tmux server + fixture processes on exit, failure, or
interrupt. One deliberate, opt-in exception:
`test_claude_trust_prompt_live.php` (any `*_live.php` file) spawns the
REAL `claude` binary in a fresh, never-before-trusted directory, to prove
the folder-trust dialog's detection/handling still matches whatever the
currently-installed CLI actually renders — added after a real
CLI version silently broke this app's trust-dialog handling (dropped its
option numbers, reversed the default order) with every fixture-based test
still green, since none of them replay anything but a frozen capture.
Still zero real API cost (only ever declines trust, before any model call
happens), but it's genuinely slower and needs the real binary installed,
so it only ever runs via `--live` — every other flag, including the plain
default run, always excludes it. See its own header comment for the full
reasoning.
`test_claude_headless_live.php` is the second live file: a real
`ClaudeHeadlessManager` driving the real `claude` (haiku, two short turns, a
few cents of subscription usage) to prove the stream-json handling and the
`apiKeySource == 'none'` guarantee still hold on the installed CLI. The
default suite covers the same manager two other ways with no real process:
`test_claude_headless_manager.php` against the scripted `fake_claude_stream`,
and `test_claude_headless_replay.php`, which plays every recorded
`tests/fixtures/claude_stream_json_*.ndjson` capture back through the manager
via `fake_claude_replay`.
`test_quick_prompt_router_live.php` is the third live file: the Quick Prompt
router's real Ollama model (`SESSIONEER_LIVE_ROUTER_URL`, default
`http://127.0.0.1:11435`) must still pick the agent, model, account and project
a realistic prompt names and still judge one-off versus long-running correctly
(model-dependent cases pass on a majority of 3 runs; the guard and the
unreachable/missing-model/timeout fallbacks are asserted strictly). It skips
itself when Ollama or the model is absent and makes no paid call.

To exercise a single area, run that one `tests/test_*.php` file directly
with `php` rather than the whole suite (check its own header comment for
what it covers and what fixtures it needs).

`packages/sessioneer-client` is a standalone Composer package with its own
dependency-free runner (`php packages/sessioneer-client/tests/run.php`); the
repo suite reaches it through `tests/test_sessioneer_client.php`, which just
requires that runner.

No Pint/Rector here — this is not a Laravel project. **PHPStan does run**,
though: `composer phpstan` (level 6 over `bin/sessioneer`, `host-agent/lib`, `host-agent/hooks`,
`src/lib` and `packages/sessioneer-client/src`), and CI gates on it, so run it
before pushing. Findings that predate a change live in
`phpstan-baseline.neon` — note that a baseline entry
is keyed to the exact method name, so renaming or extracting a method moves
its body out from under its entry and resurfaces the error.

The container never needs a rebuild for PHP/JS edits (`src/`, `public/`,
and `vendor/` are all bind-mounted); `docker compose up -d --build` is
only needed if `docker-compose.yml`'s inline Dockerfile itself changes
(docroot, CMD, PHP extensions, etc.). The host agent (`host-agent/`) also
runs directly off the checked-out repo path with no restart needed per
edit — each connection gets a fresh PHP process, spawned by systemd
socket activation. The persistent services are the exception: they load
their code once, so restart them after editing what they run
(`systemctl --user restart sessioneer-claude-headless-manager.service`,
`sessioneer-codex-bridge.service`, `sessioneer-opencode-events.service`).
Restarting the Claude headless manager stops every live headless process:
sessions resume on their next message and any open prompt is lost.

**This checkout is the live, in-use deployment**, so a saved edit under `src/`
or `public/` is live at once. Leave the site loading at every step: when code
starts reading a new env var, add it to the real `.env` and run
`docker compose up -d` in the same change, then check the LAN address and the
proxied hostnames return 200. Use a separate worktree for anything that could
break the page partway through.

## Architecture: two runtimes, one repo

The web UI (`src/`) runs in a Docker container. It **never touches tmux or
the host process table directly** — it can't; the container has no such
access. It only speaks a one-request-one-response JSON protocol over a UNIX
socket (`src/lib/AgentClient.php`) to a separate, host-native **agent**
(`host-agent/`, installed via `host-agent/install.sh`, run by systemd
socket activation — not containerized).

**Why the split exists**: tmux auto-spawns its server as a child of
whichever process first talks to an unstarted socket. If the container ever
became that first process, the tmux server (and every session in it) would
be born inside the container's own filesystem namespace, unreachable from
the host and pointing at paths that don't exist there. Keeping all tmux/
`/proc` access in a process that is *always* host-native, never
Docker-spawned, makes that impossible by construction — not by convention.

### Request flow

1. `public/` is the document root - every request goes through
   `public/index.php`, the one front controller (standard Laravel/Symfony/
   Slim-style layout, not something tied to `php -S` specifically - it also
   works as a `php -S` router-script argument, which is how the Docker
   container actually runs it today; `public/.htaccess` covers Apache,
   nginx needs an equivalent `try_files` directive in its own config).
   `public/js/*.js` and `public/sw.js` are the only real static files there
   - `index.php` returns `false` for those two patterns and lets whatever's
   in front serve them directly.
2. `index.php` matches the request against `App\Http\Router`
   (`src/lib/Http/Router.php`, loaded via `src/routes.php`) - a
   deliberately simple exact-path matcher, no groups/middleware/path
   parameters yet. A match instantiates the mapped `App\Controllers\*`
   class (`src/lib/Controllers/`, one class per feature area -
   `DashboardController`, `SessionController`, `BrowseController`,
   `UploadController`, `PushController`, `QuotaController`) and calls the
   mapped method; no match is a hard 404. Every controller method is a
   thin action: call `AuthService` (CSRF/session - via one of
   `App\Controllers\Controller`'s two shared guard helpers,
   `require_post_json()`/`start_readonly_json()`, for everything except
   the full-page renders and `BrowseController`, which have their own
   reasons not to), call `AgentClient::agent_call([...])` to talk to the
   agent, then hand the result to an `App\Views\*` class to
   render - no inline HTML in the controllers themselves.
3. `AgentClient` opens the UNIX socket, writes one JSON request, reads one
   JSON response. `agent.php` (host-agent's entry point) is a per-connection
   process spawned by systemd; it decodes the request, dispatches on
   `action`, and writes back one JSON response.
4. Two dispatchers on the host-agent side: `Push.php`'s
   `dispatch_push_action()` handles `push_*` actions, falling through
   (`null`) to `Sessions.php`'s `dispatch_action()` for everything else.
   Both are now thin switches — the real logic lives in
   `host-agent/lib/Services/*` (the load-bearing ones are
   `Config`, `SessionService`, `SessionLifecycleService`,
   `PromptInteractionService`, `ArchivedSessionService`, `PlanFileService`,
   `TmuxService`, `TranscriptService`, `PromptParser`, `ProcessInspector`,
   `ProcessRunner`, `QuotaService`, `UploadService`, `HookService`, plus the
   push set) and `host-agent/lib/Stores/*` (`SidecarStore`,
   `PendingToolStore`, `SessionStatusStore`, `SessionListCacheStore`,
   `GlobalStateStore`, `PushSubscriptionStore`, `PushSessionStateStore`,
   `PushQuotaStateStore`, `SqliteDb`).

   Two more namespaces carry the multi-agent design and are where new
   agent/runtime work belongs — keep per-agent branching out of the services:
   `host-agent/lib/Agents/*` is WHICH agent (`AgentAdapter` + `AgentRegistry`,
   with `ClaudeCodeAdapter`/`CodexAdapter`/`OpenCodeAdapter`/
   `AntigravityAdapter`/`OllamaAdapter` behind it; what a new agent must answer
   is the interface, including `model_catalog()`, which feeds every model
   dropdown through `list_models`, and
   `tests/test_agent_adapter_contract.php` runs the same assertions against
   every registered adapter), and `host-agent/lib/Runtimes/*` is HOW it
   runs, independently of which agent it is (`TmuxRuntime` vs
   `HeadlessRuntime` behind `RuntimeProvider`/`RuntimeRegistry`/`RuntimeType`,
   plus `OpenCodeServeClient`, `CodexBridgeClient`, `CodexHeadlessRuntime`).
   All PSR-4 autoloaded under
   `HostAgent\Services`/`Stores`/`Agents`/`Runtimes`.

   `OllamaAdapter`/`OllamaHeadlessRuntime` are the chat-only local-model agent:
   no tmux, no tools, no permission prompts, one `POST /api/chat` turn run by
   `host-agent/ollama_turn_worker.php` in a `pcntl_fork`+`pcntl_exec` child (a
   local model takes minutes and `php -S` is single-threaded, so an inline turn
   would freeze every page; `proc_close` is not used because it waits). The
   conversation is Sessioneer's own JSONL under `$SIDECAR_DIR/ollama/`, written
   in Claude's line shape so the existing transcript reader, search and copy
   affordances work unchanged, and it is the only copy. `send_message` marks the
   session working *before* spawning, because a fast model finishes inside the
   spawn and the write would otherwise land on top of the worker's own idle; a
   `working` row whose worker is gone self-heals to idle with an error.

   Claude Code's headless runtime (no tmux pane) is a second persistent
   host-native service in the Codex bridge's mould:
   `sessioneer-claude-headless-manager.service` runs
   `host-agent/claude_headless_manager.php` (`ClaudeHeadlessManager`, one
   `ClaudeHeadlessChild` per active session, reached through
   `ClaudeHeadlessManagerClient` over a UNIX socket). Each child is a
   `claude -p` stream-json process on the user's own login (never
   `--bare`; API-key env vars stripped, and a child reporting an API-key
   credential source is killed) - the real CLI, not the Agent SDK library
   (which authenticates with an API key and bills pay-as-you-go). The
   process is a cache and the sidecar row
   (`runtime = headless`) is the truth: a session with no process is
   "dormant" and the next message respawns it with `--resume`. The manager
   is the sole writer of `session_status` for these sessions - its children
   get no `SESSIONEER_SESSION_NAME`, so the hooks below do not write their
   status; Stop records the separate session record through `SESSIONEER_SELF`.
   A write that throws (SQLITE_BUSY under WAL contention is the known
   case) is queued and retried every housekeeping tick rather than
   silently lost (`ClaudeHeadlessManager::persist_status()`); the session
   page's own `session_detail` call also cross-checks the manager's live
   state for the one session being viewed and self-heals the store on a
   mismatch (`ClaudeHeadlessRuntime::reconcile_with_live_status()`) - the
   dashboard list stays a plain DB/file read, no live check, on every
   session, every poll. `ClaudeHeadlessChild::$openTurns` tracks whether a
   turn is still in flight, but the stream-json protocol carries no per-turn
   correlation id: `on_result()` treats every `result` event as "the child's
   whole conversation loop is idle again" (resets `openTurns` to 0
   unconditionally) rather than decrementing by 1 per message sent, because a
   message queued mid-tool-call can get folded into the SAME turn's eventual
   result instead of producing its own (decrementing
   by 1 left sessions stuck showing "working" forever after this happened).
   Separately, `ClaudeHeadlessManager::check_stall()` (in `housekeeping()`)
   watches for a `working` child gone completely silent (no stream-json event
   at all, not even to its own diagnostic interrupt) for
   `CLAUDE_HEADLESS_STALL_INTERRUPT_SECONDS`/`CLAUDE_HEADLESS_STALL_KILL_SECONDS`
   (defaults 600s/120s - generous on purpose, since a single slow tool call
   also produces no stdout and must not be mistaken for a hang) and forcibly
   ends a genuinely wedged one so the existing dormant/lazy-resume path can
   recover it, rather than leaving it stuck indefinitely. Never applies to
   `blocked` (a pending prompt is normal to sit on).
   A `sessioneer/sendInput` with `await_hooks` (the runtime's `send_message`
   always sets it) is answered only once the prompt is past its
   `UserPromptSubmit` hooks: the stream's `hook_response` (only emitted because the
   child is launched with `--include-hook-events`) carrying
   `{"decision":"block"}` fails the call with `Prompt not sent: <reason>`
   (`ClaudeHeadlessManager::PROMPT_HELD_PREFIX`, also written to
   `last_turn_error`); a turn-start event, init following a passing prompt hook
   for an idle turn,
   or a timeout accepts it. The timeout is 15s for a newly started child and
   3s for an existing one. Without
   this a hook-refused prompt looked delivered and the session just sat idle.
   A peer send (`send_peer_message`) also sets `synthetic_if_busy`: the manager
   writes `isSynthetic: true` only if the child is busy then (`openTurns`,
   `pending`, or a main-thread assistant event since the last `result`).
   `ClaudeHeadlessChild::$pending` is an ordered queue of `can_use_tool`
   requests keyed by request_id (parallel subagents send several at once):
   the head is the prompt the dashboard shows, `answer_prompt` matches the
   posted request_id to its entry, the session stays `blocked` until the queue
   drains, a `control_cancel_request` drops just its entry, a normal `result`
   keeps open requests (a subagent may still be waiting) while an `aborted_*`
   one or process exit clears the whole queue.
   `tests/fixtures/claude_stream_json_*_v2_1_278.ndjson` (the full set) and
   `*_v2_1_302.ndjson` (basic, tool_permission, tool_denied; captured with
   `--setting-sources project` so no user plugins/hooks/paths leak, home
   rewritten to `/home/user`; 2.1.302 only adds `safety_stops` to `result`
   and four keys to `init`) and `*_v2_1_316.ndjson` (basic only; 2.1.316 adds `ultrathink_available` to `init` and `model_usage_since_last_result` to `result`)
   are the captured stream-json events and `tests/fixtures/fake_claude_stream`
   is the scripted stand-in the tests drive. `ClaudeHeadlessRuntime` is the
   `RuntimeProvider` face of it: a `create` request with `runtime=headless`
   selects it (headless is the default when `runtime` is absent, chosen by
   `ClaudeCodeAdapter::supported_runtimes()`' first entry; `runtime=tmux`
   selects a pane, anything else is rejected), its refs are
   `claude-headless-<timestamp>` (`HeadlessSessionName` - the pattern for any
   agent's headless sessions is `<agent>-headless-*`), and it derives the
   dashboard row, prompts and answers from the sidecar, the status store and
   the transcript file, never a pane (`ClaudeHeadlessPromptProtocol` reuses
   the same `PromptParser` option builders/classifier as the hook-fed tmux
   path). `RuntimeProvider` also carries `interrupt()`, `update_settings()`
   and `set_mode()`, so `Sessions.php` routes those through the interface
   instead of per-agent branches. The UI reaches it three ways: the New
   Session form's "Runs in" picker (Claude only), a "Headless" button on
   archived Claude rows (`resume` with `runtime=headless`; a resume naming no
   runtime is headless too, the **Terminal** button sends `runtime=tmux`), and a per-row
   switch button backed by the `switch_runtime` action
   (`SessionRuntimeSwitchService`: the old process is stopped completely
   before the new one starts, it refuses a busy session or one with no
   transcript yet, and the conversation id is what carries over). One
   process per transcript is enforced by
   `SessionLifecycleService::agent_session_id_already_live()`, which counts
   headless sessions as live, and by the per-conversation resume lock.
   `ContextUsage` calculates per-session context snapshots separately from
   cumulative token counters. The Claude manager persists the latest main-thread
   assistant input/cache snapshot plus its matching result `modelUsage` window
   in `SessionStatusStore.context_usage` (`context_usage_json`, an additive
   column). It replaces streamed copies, ignores subagent snapshots, and clears
   context on compaction, conversation/model changes and respawn. A missing
   measured window stays unknown; no model-size constants are guessed. Codex's
   stored bridge event already carries `tokenUsage.last` and `modelContextWindow`;
   page detail and quota use those, keeping `total` counters separate. The session
   header and quota footer follow the same detail-poll snapshot, independent of
   account quota availability. Existing Claude records need a new response from
   the updated manager before they can show a reading; installing manager changes
   still requires the idle/approved restart described above.
   Claude's footer effort selector uses `POST /session_effort.php` → host-agent
   `set_effort` → `RuntimeProvider::update_settings()` → manager `sessioneer/setEffort`.
   Live changes use session-scoped `apply_flag_settings` and persist only after ACK;
   an empty string clears the sidecar override, while dormant changes save without
   spawning. Detail polling requests status with `include_effort: true`, whitelisting
   only `get_settings.applied.effort` (never effective settings or source paths).
   The displayed level reflects CLI limits; unsupported tmux/CLI/model controls
   stay disabled. Model, mode and effort share the mobile footer row.
   A headless process renders no status line, so the manager writes each
   `rate_limit_event` into the per-account quota state itself, through
   `QuotaLiveStateWriter`, as live readings: unlike a status-line render, which
   can only raise a running window, one may lower it (a manual quota reset keeps
   `resets_at`).
   `Config::quota_live_state_key()` resolves the profile by config dir, so
   the manager's `personal` label and the statusLine's `null` both reach the
   default account's one `quota_live_state` row; the two writers must never
   build different keys for one account.
   The push-check timer builds its session list with
   `sessioneer_sessions_for_push()` - the dashboard's own merge - so any
   new headless agent's rows must be handled in
   `sessioneer_merge_headless_sessions()` or push will misread them.
   The same tick runs `ParentNotifyService::tick()` first, before and
   independently of the push gate, to send automatic parent notices
   (docs/cli.md, "Automatic notices to the parent"); `PARENT_NOTIFY_ENABLED=0`
   turns it off.
   The same tick runs `ArchiveLifecycle::tick()` (`HostAgent\Lifecycle`): it archives
   sessions that ran `sessioneer --finish` with no tracked launcher once idle, and
   works through `lifecycle_stall_checks` (queued by `SidecarStore` when a session
   with a task is killed, reaped or gone), marking a plan with no next owner
   (`NextOwnerGate`) stalled in `plan_stalls` for the attention page
   (docs/cli.md, "Archive lifecycle"); `ARCHIVE_LIFECYCLE_ENABLED=0` turns it off.
   After the Inbox annotation, the parent-notice pass and the cutoff-wake pass, and before the Web Push gate, the tick
   runs the end-state webhook pass
   (`WebhookService::tick()`, docs/webhook.md) whether or not Web Push is configured: off unless
   `SESSIONEER_WEBHOOK_URL` and `SESSIONEER_WEBHOOK_SECRET` are valid, it detects nothing on an incomplete listing,
   seeds silently on first enable, a URL or secret change, or after any disabled tick (which empties its tables), signs each attempt with HMAC-SHA256 and never logs the URL, secret
   or body. Its state is the `webhook_*` tables of the sessions database.
   The tick lists the sessions through the dashboard's overlay (`sessioneer_with_flow`), annotates them once with
   `InboxService::annotate()` (which observes prompt wait times) and runs three passes, each in its own try/catch
   (a crash is logged at once and rethrown after the last pass in debug): the finished pass
   (`PushDeliveryService::check_and_send_pushes()`), the alert pass (`check_and_send_alerts()`, with
   `PushAlertService::plan()`), then the quota pass, so an alert delivery failure has the last word on the delivery
   status. The alert pass pushes a row in any `needs_*` bucket (a prompt, or a wait for Andres to run, review or decide) once per wait,
   and a `problem` row once per error. Levels are `now` (push) or `digest` (the digest shows it): needs you defaults
   to `now`, finished and problem to `digest`, set by `PUSH_LEVEL_NEEDS_YOU`, `PUSH_LEVEL_FINISHED` and
   `PUSH_LEVEL_PROBLEM` in the host agent environment and read on every tick. A wait pushes at once while `AwayStore`
   holds an away record, else after `PUSH_PRESENT_GRACE_SECONDS`. Alerts live in `push_alerts` (sessions database)
   and are stored even at level `digest` or with no subscription; the first tick after `push_alert_seed` was never
   written stores every current alert and pushes nothing. A send no subscription accepted keeps the prior alert and
   is retried, 3 attempts per session and key (`push_alert_attempts`), then stored as sent. Anything that drops rows
   from the tick's list must count as degraded: a failed record, seen or wait-time read, a thrown annotation, or a
   failed tmux listing (`listing_ok` false). A degraded tick skips the alert pass. A failed listing also
   observes no wait times (the dashboard `list` action neither, and strips `listing_ok` from its reply) and skips the
   parent-notice and finish passes, leaving their stored state alone; the quota pass still runs. Only stderr
   `no server running` or `error connecting to <socket> (No such file or directory | Connection refused)` counts as
   an empty listing; any other tmux failure is a failed one. A missing row would otherwise delete its stored alert,
   wait start or notice state and the next healthy tick would push it again. A new source of list rows that can fail must set that flag.
   A slash command sent to a headless session is an ordinary user message:
   local ones (`/context`, `/usage`) answer without a model call, TUI-only ones
   (`/add-dir`, `/theme`) reply "isn't available in this environment", and an
   unrecognised `/name` is NOT rejected - it goes to the model and spends a
   turn (behaviour of 2.1.278; docs/features.md, "Headless runtime").
   The manager's own processes are not bare ones: `BareProcessService::
   managed_headless_pids()` (a no-retry probe of the manager) keeps them out of
   the "other Claude processes" list, and Kill/Take over refuse them.
   Take over waits for the process it stopped to actually exit (bounded by
   `TAKE_OVER_EXIT_WAIT_SECONDS`) before resuming: `resume_agent_session()`
   refuses a conversation whose process is still running, and a real Claude can
   take seconds to exit.
   `ClaudeHeadlessHealthService` is the "Claude Code headless" health-box
   section (service, spawn guard, credential, version, capacity, quota
   freshness).

   The dashboard Inbox is classified on the host, never in JS or by a model:
   `InboxService::annotate()` adds `record`, `seen` and `inbox` to every `list` row
   in the `dispatch_action` wrapper, after `sessioneer_with_flow`; `session_detail`
   gets the same keys read-only (`annotate_detail`, no wait-time writes). Prompt wait
   times are observed by `InboxWaitStore::observe()` from the unfiltered list (never a
   `tag_filter` one) and by the push-check tick, whether or not Web Push is
   configured. State lives in the `session_seen`, `inbox_waiting` and
   `session_summary` tables of the sessions database. No model call happens
   without a tap: the on-demand summary (`SessionSummaryService`) and
   `ask_context` run only from a button. The summary runs through `OneShotModel`
   (`claude -p`, `--setting-sources project`, tools and MCP off, API-key env
   removed, redacted prompt on stdin, `timeout -k`), shared with `CloseCallJudge`.
   Config keys `INBOX_*` and `TASK_URL_TEMPLATE` belong in `host-agent/.env.example`.
   See docs/ui.md, "Dashboard views".

   `bin/sessioneer` (docs/cli.md) is a second socket client besides the web
   container: it sends the `launch`, `launch_kill`, `launch_list`, `launch_send`, `launch_peers`, `launch_show`, `launch_answer`, `launch_interrupt`, `launch_bare` and `launch_take_over` actions (the last five are `HostAgent\Launch\SessionControl`, agent-independent: they resolve a session name or conversation id and run the dashboard's own detail, answer, escape and `BareProcessService` code; peer messaging: the host agent stamps the sender from `SESSIONEER_SELF`, which every spawned session carries, or from `CODEX_THREAD_ID` in a Codex session), which `HostAgent\Launch\
   LaunchService` routes to a per-agent `SessionLauncher` (the interface
   documents the request/reply keys; `ClaudeSessionLauncher`,
   `CodexSessionLauncher`, `OllamaSessionLauncher` and
   `OpenCodeSessionLauncher`, sharing the `PeerLookup` trait).
   A new agent's launch support is one class plus one line in
   `LaunchService::LAUNCHERS`, not a branch in `Sessions.php`. The Claude
   launcher creates a headless session, resumes one, or - when a sidecar
   already tracks the conversation id - sends the prompt to that session
   instead of opening a second process; a conversation held by a bare
   terminal process is refused (`--take-over`, or the dashboard's Take over,
   which posts the same `launch_take_over`). The dashboard's `kill` and plain
   `resume` actions are thin entries into `LaunchService::kill()` (forced) and
   `LaunchService::launch()`, so there is one implementation of each.
   `OpenCodeSessionLauncher` creates/resumes through `OpenCodeServeClient`
   (a session's name is its `ses_*` id), applies `--model` as
   `provider/model` with the session-scoped model endpoint, and kills by
   interrupting then deleting the serve session; `session_detail` reads the
   live `/api/session/active` map for an OpenCode working/idle state, which is
   what makes `--wait` see a turn finish instead of a stale stored idle.

   `flow_auto_wake` (`--auto-wake`, `SessionFlow\AutoWake`) keeps one reset wake per quota-pressured conversation, recorded in `AutoWakeStore` (`flow_auto_wakes`); only recorded jobs are cancelled (turn-end Status, rotation links, `SidecarStore::delete_sidecar`), never manual ones (docs/cli.md, "Automatic reset wakes").

   `packages/sessioneer-client` is the PHP side of that same CLI contract: a
   standalone Composer package a Laravel app uses to run one `sessioneer --wait
   --json` turn (argv/stdin, safe option tokens, separate streams, a hard
   deadline, the JSON envelope it reads the answer from, cleanup of the session
   it created). It is host-side by nature - it needs the
   agent socket - so a containerised app uses its host-bridge recipe instead of
   calling the socket from the container. The repo consumes it in no code path
   of its own; the package is tested through `tests/test_sessioneer_client.php`.
5. `App\Views\*` (`UiView` for the dashboard, session and archived pages and
   their cards, `PushNotifyView` for the Web Push control) is what controllers
   hand their `AgentClient` result to. Views extend `App\Views\View`, which owns a
   shared `League\Plates` engine rooted at `src/partials/` (`partials/ui/`,
   `partials/push-notify/`).

Both `App\` (→ `src/lib/`) and `HostAgent\` (→ `host-agent/lib/`) are
Composer PSR-4 autoloaded from the one root `composer.json` — `public/`,
`src/`, and `vendor/` are bind-mounted into the container as siblings
(mirroring the host's own repo-root layout) so the same autoloader works
in both places.

### Seven Claude Code hooks this app installs into `~/.claude/settings.json`

- **SessionStart** (`host-agent/hooks/session_start.php`) — Claude Code
  rotates to a new transcript-file UUID on `/clear`/`/compact`/`--resume`/
  `--fork-session` while staying in the same tmux pane. This hook rebinds
  the tracked session's sidecar to the new UUID every time it fires, or the
  app would keep reading an abandoned, no-longer-growing transcript file.
- **PreToolUse** (`host-agent/hooks/pre_tool_use.php`) — records the exact,
  untruncated `tool_name`/`tool_input` for a pending tool call straight from
  the hook's stdin, so a blocked permission prompt's preview doesn't depend
  on scraping a small, best-effort-rendered tmux pane. Never approves or
  denies anything — writes nothing to stdout, always exits 0. Also clears
  `SessionStatusStore`'s blocked state on every firing (see CONTRIBUTING.md) — a later tool call starting is itself proof any
  earlier permission prompt was already resolved, which is what actually
  clears a stale "waiting on input" prompt that PermissionRequest set for a
  tool call earlier in the same turn.
- **PermissionRequest** (`host-agent/hooks/permission_request.php`),
  **UserPromptSubmit** (`host-agent/hooks/user_prompt_submit.php`), and
  **Stop** (`host-agent/hooks/stop.php`) — feed `SessionStatusStore`
  (`HostAgent\Stores`, the `session_status` table in
  `Config::sessions_sqlite_path()`, one row per tracked session) with
  mode/working-status/blocked-prompt
  state, inferred from hook SEQUENCE (`UserPromptSubmit` → working,
  `PermissionRequest` → blocked, `Stop` → idle, `PreToolUse` → also clears
  blocked). **Mandatory, not a
  "prefer this, fall back to pane-scraping" cascade**:
  `SessionService::build_session_entry()` reads mode/working-status/
  blocked-prompt content EXCLUSIVELY from this file for every tool except
  `AskUserQuestion` — a session with no status file (hooks not installed)
  just reports unknown/idle/no-prompt, even if the pane shows a real one.
  Only two prompt shapes still need the live pane, structurally, regardless
  of hook installation: the initial folder-trust dialog (fires none of
  these hooks at all) and a SINGLE-question `AskUserQuestion`'s CONTENT (no
  tab bar exists for one question, so there's nothing to gain from the
  hook-fed `questions[]` over the pane). A MULTI-question `AskUserQuestion`
  (2+ questions) is answered entirely from the hook-fed `blocked.tool_input.
  questions[]` instead — `build_session_entry()` exposes it as
  `prompt_questions`, and `PromptInteractionService::answer_multi_question()` computes
  and sends the whole tab-bar key sequence in one shot (see
  `PromptParser::build_multi_question_key_sequence()` and CONTRIBUTING.md's
  "Answering a multi-question AskUserQuestion without reading the pane" for
  the confirmed mechanics) — no more Prev/Next tab navigation needed for
  this shape, so the old mechanism (`SessionService::navigate_prompt()`,
  `/session_navigate.php`, the `nav-prompt-btn` UI) was deleted outright,
  not left around unused. The pane-title-spinner-glyph working-status
  detection this replaced (`PromptParser::pane_title_is_working()`,
  `TmuxService::tmux_session_panes()`'s old `working` key) was deleted
  outright, not left around unused — see CONTRIBUTING.md for the full
  reasoning. All three are pure-observe, same as PreToolUse.

- **SessionEnd** (`host-agent/hooks/session_end.php`), **PreCompact**
  (`host-agent/hooks/pre_compact.php`) and, last, **Stop** are history
  lifecycle markers only: no import work runs in the hook itself.
  `HostAgent\History\LifecycleMarker::trigger()` starts
  `sessioneer-history-hook@<conversation id>.service` with a 2 s bounded,
  never-throwing `systemctl --user start --no-block`, and that unit (which
  loads `host-agent/.env`, unlike the hook's Claude environment) imports the
  conversation and snapshots its transcript. Installed entries carry
  `"timeout": 10`. See docs/hooks.md.

Status writes require `SESSIONEER_SESSION_NAME`; the separate Stop session
record requires `SESSIONEER_SELF`, which tracked tmux and headless sessions
carry. A plain `claude` session started by hand without either variable is
a no-op.

`SessionStateService` extracts work lines, final status/Now lines, decisions,
commit output and test outcomes without model calls. `SessionStateStore`
keeps one row per conversation field in `session_state`, with a timestamp
that changes only when the value changes. Hook record writes merge in one
transaction with a 500 ms busy timeout. Claude Stop records after its tmux
idle status write; Codex Stop/PostToolUse record after their status writes.
The Codex bridge also records asks after completed items and turns, and final-message
fields at turn completion, independently of hook delivery.
`sessioneer --show` and `--show --json` expose the record, adding the headline,
pending prompt and waiting-on sessions at read time. See docs/cli.md,
"Session record", for extraction limits and field shapes.

## Conventions worth knowing before editing

- **OpenCode server integration is v2-only.** Every call goes to the `/api`
  surface (`/api/session`, `/api/session/active`, `/api/permission/request`,
  `/api/model`); there is no v1 server left to fall back to. The permission and
  form lists are directory-scoped, so the headless sync queries them per live
  session workdir. v2 has no todo endpoint, so opencode sessions show no todo
  list in the sidebar.
  **Transcripts are read from both storage generations**:
  `OpenCodeTranscriptService` looks a session up in the legacy
  `session`/`message`/`part` tables and, when it has no row there, in 2.x's
  `session_v2`/`session_message` (`data.text` for a user message,
  `data.content[]` with text/reasoning/tool entries plus an optional
  `data.error` for an assistant one). New sessions exist only in the 2.x
  pair, so a reader that skips it shows every new opencode session as
  "Nothing recorded yet." - keep both paths when touching that class, and
  go through it (`list_all_transcripts()`, `find_transcript_path()`) rather
  than querying either table directly from another service: the archived
  list's own inline `session` query was hiding every post-upgrade session.
 - **OpenCode question events (v2 forms):** `GET /api/event` delivers
   `form.created/replied/cancelled` when scoped with the URL-encoded
   **exact session directory** in `x-opencode-directory`. The `question`
   tool creates a form whose `metadata.kind` is `question`; each field is
   one question (`key`, `title`, `description`, `options[{value,label}]`,
   `type` `string` or `multiselect`, `custom`). The host-native
   `sessioneer-opencode-events.service` consumes these into
   `SessionStatusStore`; throttled headless polling must preserve its live
   questions. Answer with `POST /api/session/{id}/form/{formID}/reply` and
   `{"answer":{"q0":"<value>"}}` (204 on success, 404 once the form is
   gone), mapping labels to option values. The serve server requires HTTP
   Basic auth (user `opencode`, password from
   `~/.config/opencode/service.json`), so every curl call carries
   `Config::opencode_curl_auth_args()`.

- **Claude Code multi-account ("profile") support: any new Claude-specific
  transcript/session-lookup function needs a `?string $profile = null`
  parameter, or it silently only works for the default account.** A session can be spawned under a
  different `CLAUDE_CONFIG_DIR` (a separate account, e.g. work), named in
  `host-agent/config/agents.php`. `Config::claude_config_dir($profile)` is
  the base every Claude-account-scoped FILESYSTEM path is built from (the
  default account is `~/.claude` there), whereas a spawned process's env comes
  from `ClaudeCodeAdapter::account_env()`: a profile with a `config_dir` sets
  `CLAUDE_CONFIG_DIR` explicitly, every other one (default, `personal`,
  unknown) has it REMOVED (null; tmux gets an `env -u` prefix, the headless
  manager drops it from the child env) because the CLI reads `~/.claude.json`
  only when it is unset and the spawner may carry another account's value; the profile name
  itself lives on the sidecar's `profile` column and flows through
  `SessionService::build_session_entry()`'s own `profile` field. A caller
  with no sidecar to consult (a bare/untracked process, an archived-session
  lookup with no explicit profile) should scan every configured account via
  `Config::claude_profiles_to_scan()` /
  `TranscriptRouter::find_claude_profile_for_session_id()` rather than only
  ever checking the default - the exact bug `archived_session_detail()` had
  before this convention was written down (an archived work-profile
  session reported "Session not found"). See `docs/features.md`'s "Claude
  Code implementation" section for the full user-facing picture (account
  badge, per-account quota footer).

- **Claude Code tools/hooks questions: check the real docs first, not
  memory.** Whenever a change or investigation touches what tools/hooks a
  Claude Code session has available (this came up
  investigating why `TodoWrite` wasn't available for the sidebar's Tasks
  feature), check the actual current docs before acting on assumption or
  a subagent's summary - both the model itself and a fresh subagent can
  hallucinate specific details (a version number, an env var name, a
  wrong explanation like "the MCP server disconnected") that sound
  confident but aren't real:
  - https://code.claude.com/docs/en/tools-reference - and specifically
    https://code.claude.com/docs/en/tools-reference#task-tool-availability
    for why `TodoWrite`/`TaskCreate`/`TaskGet`/`TaskUpdate`/`TaskList` may
    or may not be available on a given model (confirmed: disabled by
    default in Claude Code v2.1.233+ on Opus 4.8/Sonnet 5/Fable 5/Mythos 5
    and later, opt back in via `CLAUDE_CODE_ENABLE_TODO_TOOLS=1`, naming
    one in `--allowedTools`, or listing them in `--tools`).
  - https://code.claude.com/docs/en/hooks
  - https://code.claude.com/docs/en/commands - existing slash commands,
    before assuming one needs to be built from scratch.
  - https://code.claude.com/docs/en/cli-reference - CLI flags/parameters
    and their actual behavior (this is where `--tools`/`--allowedTools`/
    `--disallowedTools`/`--session-id`/etc. are documented).
  - Confirmed empirically, not just from docs: `--tools`
    REPLACES the session's built-in tool set with exactly what's named
    (e.g. `--tools=TaskCreate,TaskList` drops `Bash`/`Read`/`Write`/`Edit`
    entirely) - `--allowedTools` is ADDITIVE instead, naming a tool turns
    it on alongside the normal default set. For a real coding session
    that still needs Bash/Read/Write/Edit, `--allowedTools`/
    `CLAUDE_CODE_ENABLE_TODO_TOOLS=1` are the safe options, not `--tools`.

- **The UI (`/`, `/session`, `/archived-session`)** is `UiController`, `UiView`,
  `src/partials/ui/`, `public/css/ui.css`, `public/css/ui-session.css` and
  `public/js/ui*.js` plus the shared `markdown.js` and `push-notify.js`; see
  docs/ui.md. The classic UI is gone (tag `classic-ui-final` marks the last
  state); the JSON `*.php` endpoints stay as the API the pages call, and
  `POST /action` is the JSON action endpoint. Its CSS is hand-written around
  custom properties (no CSS build) and its JS is plain ES5. From 1100px
  `ui-shell.js` makes `/` a sidebar beside one same-origin iframe of
  `/session?embed=1` or `/archived-session?embed=1`, talking to it by
  `postMessage` (`open`, `next`, `close`); a page reached in the pane without
  `embed=1` asks to be reloaded with it, so a new redirect or session link needs
  no extra handling (docs/ui.md, "Wide layout"). Keep
  `tests/test_ui_wide_layout_browser.php`, `tests/test_ui_dashboard.php`, `tests/test_ui_session.php`,
  `tests/test_ui_session_browser.php`, `tests/test_ui_session_agent.php`,
  `tests/test_session_effort_context_browser.php` and
  `tests/test_opencode_question_page_browser.php` passing. The Project status page (`/project-status`: `UiController::projectStatus()`,
  `src/partials/ui/project-*.php`, `public/js/ui-project-status.js`, `public/css/ui-project-status.css`; docs/ui.md, "Project status page")
  has `tests/test_ui_project_status.php` and `tests/test_ui_project_status_browser.php`. The Attention page
  (`/attention`, `/attention-count`; `UiController::attention()`/`attentionCount()`,
  `UiView::attention_page()`, `src/partials/ui/attention*.php`, `public/js/ui-attention*.js`)
  joins actionable plans and loose ends, with projects under Show all and an Attention badge
  on every non-embedded page. Continue posts `attention_continue` through `/action` and needs
  the host's `SESSIONEER_STEP_CMD`; Continue in form and New manager post the read-only `attention_prefill` and open the
  dashboard's New Session form through the `ui-new-prefill` sessionStorage entry. See docs/ui.md, "Attention page";
  tests are `test_ui_attention.php` and `test_ui_attention_browser.php`.
- **`public/js/*.js` is plain ES5** (`var`, `function`, no `const`/`let`,
  arrow functions, `Set`, or template literals) — no transpiler in this
  project, and mobile Safari compatibility has repeatedly been the reason
  (see the iOS-specific comments throughout `ui-session.js`). Match
  this style; don't introduce ES6+ syntax.
- Every request re-validates state fresh rather than trusting client input:
  a session name for `kill`, an option number for `answer_prompt`, etc. are
  all re-checked against a fresh listing/whitelist inside the same request.
  Follow this pattern for any new state-changing action.
- All tmux/process invocations use `proc_open()` with the command as an
  **array**, never a shell string — no shell metacharacter injection
  surface. Keep new host-agent commands in this form.
- Comments explain WHY the code is the way it is: the non-obvious behavior
  or specific bug it guards against. Read them before assuming something is
  over-engineered, and keep new ones to that — no who, when or how-it-was-found
  narrative.
- Every transcript block the session page draws (`renderBlock()` in
  `ui-session.js`, the only renderer) carries `data-line="<line>"` - the block's
  own raw JSONL line number, used to scroll to and highlight a search result -
  and a copy button, so a new block kind needs both or it silently loses
  search-jump and copy support.
- Branch model actually used here: `master` is protected (the "Core tests
  (PHP 8.3)" check is required, the branch must be up to date, and this
  applies to admins), so every change goes through a short-lived branch and
  a pull request, rebased onto `master` before it merges. Changes big or
  risky enough that the live site could stop loading partway through (a
  multi-phase structural refactor, like the Plates-templating and
  front-controller/router migrations) are done in a separate git worktree.
  Once merged, delete the branch, local and remote. This repo does not use
  the generic global `master → local → feature` model.
- Prefer the portable shape. This repo is public (MIT licensed, with releases). When a design choice could go either
  toward "simplest for the one deployment this runs today" or "the
  standard/portable shape," default to the portable one, even if it's a
  bit more setup now. Concrete precedent: `public/index.php` is a
  conventional Laravel/Symfony/Slim-style front controller rather than a
  `php -S`-router-script-only trick, even though `php -S` is the only
  server this app actually runs on today - it still works as a `php -S`
  router-script argument, but also works unmodified behind Apache
  (`public/.htaccess`, added preemptively) or nginx (documented `try_files`
  equivalent in the README). Flag the trade-off if you're unsure it's
  worth the extra effort in a given case, but lean portable by default.

## Feature atlas

The authoritative Format v2 atlas is the Dibs issue **Feature atlas: Sessioneer**
(found with `todo_list` label `feature atlas`), with one comment per subsystem.
`.ai/feature-atlas/` is a gitignored fallback when Dibs is unreachable. Read the
atlas before re-deriving feature boundaries. Refresh touched entries after a
commit and re-stamp them after a rebase merge; the parent's Verified at advances
only when every subsystem is current or its owned files are unchanged.
`docs/features.md` remains the canonical public capability list.

## Shipping

Use a short-lived feature branch and PR from `origin` (`git@github.com:loki495/sessioneer.git`)
into protected `master`; **Core tests (PHP 8.3)** must pass and the branch must be
up to date. Confirm the exact remote/branch before pushing. Merge through GitHub,
then fetch and fast-forward the clean main checkout to `origin/master`. Never
rewrite another agent's branch or worktree. Refresh the Dibs atlas at the feature
commit and merged SHA. The main checkout is the live bind-mounted deployment:
prepare required private environment values before updating code, rebuild the web
image when its inline Dockerfile changes, and inspect HTTP response bodies after
deployment. Restart the Claude headless manager only when idle or with explicit
approval to interrupt its live sessions.

## Quick Prompt boundary

`POST /api/quick-prompt` is a narrowly scoped bearer-token endpoint; it bypasses browser cookie/CSRF authentication only for this route and rejects Origin submissions. Keep it opt-in and fail-closed. `App\Services\QuickPromptService` handles HTTP limits, routing hints and bounded wait; `HostAgent\Services\QuickPromptService` validates host alias/model/account configuration and dispatches through existing headless runtimes. `QuickPromptStore` owns short SQLite idempotency reservations and session metadata in SIDECAR_DIR. No paid model calls in tests. Claude inline answers require the manager's terminal result correlated to `quick_prompt_id`, never mere idle status or partial transcript text. Codex creates with read-only sandbox and on-request approvals; its continuation is deliberately refused. Claude starts in `auto` mode by default (`QUICK_PROMPT_DEFAULT_MODE`, `plan` allowed; the mode is passed as `--permission-mode` at spawn, which `-p` honours since 2.1.302, and the manager's init-vs-requested comparison plus `require_mode` fail closed if it is ever not applied) and the manager enforces the session's original mode on every delivery (`require_mode`). `HostAgent\Services\QuickPromptRouter` optionally asks a local Ollama model (`QUICK_PROMPT_ROUTER_URL`) for agent/account/model/project, accepting a pick only if its name appears in the prompt; it only picks among configured values, explicit client fields win, and any failure means defaults. A second router call (`classify()`) judges one-off versus long-running: long-running returns the session link at once with no inline answer or archiving; it never affects permissions or mode, and a failure means one-off. `host-agent/install.sh` installs and enables `sessioneer-ollama.service` only when the router URL is loopback. Created sessions are archived on agent failure/undeliverable prompt, and after a delivered inline answer (finished, short, tool-free) while the session is idle (`quick_prompt_dispose`); never a running, blocked or continued session. Errors carry a `reason` (quota, auth, service, crash, ...) and a scrubbed `detail` of the agent's own text (`QuickPromptService::scrub()` removes paths, secrets, tokens and addresses); caught exceptions never contribute text. Normal dashboard/CLI behavior is unchanged. See docs/quick-prompt.md for environment placement and deployment requirements.

## MCP boundary

`POST /mcp`, `/oauth/*` and the two OAuth `/.well-known/*` documents (`App\Mcp`, `McpController`, `OAuthController`) bypass the cookie session and CSRF like the Quick Prompt API, and are off unless `MCP_ENABLED=1` with a valid `MCP_PUBLIC_BASE_URL` and `MCP_AUTHORIZE_PASSPHRASE_HASH`. The web side may send the host agent only `action: mcp_read` with a tool from `McpTools::NAMES`, or `action: mcp_write` with a tool from `McpTools::WRITE_NAMES` (`send_message`, `answer_prompt` and the run tools `launch_session`, `resume_session`, `kill_session`, `schedule_wake`, `cancel_wake`, `schedule_reset`, `rotate_session`, `offer_rotation`, served by `McpRunService`); the host's `McpReadService` and `McpWriteService` keep their own allowlists and redact every reply. Write tools exist only when `MCP_WRITE_ENABLED=1` and the token holds `sessions:write`, which the passphrase holder grants with the approval page's checkbox (never the client's scope request; refresh keeps the scope). The host agent has its own gate: `McpWriteService::handle` refuses every call unless the host's `MCP_WRITE_ENABLED` is exactly `1` (`host-agent/.env`). The host socket is the trust boundary: any same-user process that can reach it can send `mcp_write` and get the `MCP connector` stamp while that gate is on; `launch_send` strips `external_sender`. `send_message` goes through the launchers' peer path with `external_sender` (a send is never user input), quotes `[sessioneer peer:` inside the body and is refused for a blocked tmux receiver. `answer_prompt` is `SessionControl::answer()` with no `from` and `require_binding`: `expected_request_id` when the prompt has one, else `expected_fingerprint` (`PromptFingerprint`, shown by `get_session` as `prompt_fingerprint`). Both layers refuse control characters and blank values. A write's audit row is inserted `pending` before the host call (an insert failure refuses the write) and updated afterwards; writes get a 30 s host bound. Writes are rate limited (`write_rate`) and audited without text (`write_audit`) in `mcp.sqlite`. The read tools are `list_sessions`, `get_session`, `digest`, `quota_resets`, `list_ai_docs`, `get_ai_doc`, `get_cli_usage`, `get_usage`, `get_next`, `list_wakes`, `list_dropped`, `list_peers`. Every free text a run tool delivers (`prompt`, `message`) is sent stamped `[sessioneer peer: MCP connector <client8> · remote · -]` with inner stamps quoted; workdirs must lie under the host's `MCP_LAUNCH_ROOTS`, and with the roots unset or empty launch, resume, rotate and a fresh-start `schedule_reset` (handoff or plan; it needs a workdir) are refused; every launch, resume and rotate runs only in a directory under a root (a given workdir, or the session's own cwd, is checked), an untracked conversation needs a workdir to resume, and widening `MCP_LAUNCH_ROOTS` is how other directories are reached; AI docs are the git-tracked regular files under `MCP_AI_DOCS_ROOT`; kill is never forced; `write_audit.params` holds non-free-text args only. Add no further tools or host actions without a new decision. `mcp.sqlite` (in the quick prompt state dir) holds only sha256 hashes of request ids, codes and tokens. Tests: `tests/test_mcp_oauth.php`, `test_mcp_server.php`, `test_mcp_routes.php`, `test_mcp_http.php` (real php -S), `test_mcp_read_service.php` and the `test_mcp_write*.php` files. See docs/mcp.md.
