# Hooks: Structured Session State

Claude Code's hook system is how Sessioneer learns authoritative session state without relying purely on pane scraping. This document explains each hook and why it's necessary.

## SessionStart Hook

Claude Code can move a session to a different session-id transcript file (a new UUID under `~/.claude/projects/<cwd>/`) while staying in the same tmux pane/process: `/clear` and `--fork-session` do, and `SessionStart` also fires on `/compact` and `--resume`. Whether `/compact` and `--resume` change the id was only checked for a headless stream-json process on 2.1.278, where they kept the same id; the TUI has not been re-checked, and the hook does not depend on the answer because it simply rebinds to whatever id it reports.

Sessioneer's sidecar (one row per tracked session, under `SIDECAR_DIR`) records that session-id at spawn and has no other way to learn it changed. Without the hook, a change leaves the sidecar pointing at an abandoned, no-longer-growing transcript file forever after.

**The fix:** `host-agent/hooks/session_start.php`, registered as Claude Code's `SessionStart` hook (fires on every session start, matcher `*` so it covers `startup`/`resume`/`clear`/`compact`/`fork`), rebinds the sidecar's `agent_session_id` live every time it fires.

`create_agent_session()` passes `SESSIONEER_SESSION_NAME=<session name>` as a tmux pane environment variable (`tmux new-session -e ...`) specifically so the hook — inherited into that pane's `claude` process and anything it spawns — can tell which sidecar (if any) belongs to it. A plain `claude` session started by hand outside this app has no `SESSIONEER_SESSION_NAME` and the hook is a no-op for it.

**Note:** This only takes effect going forward. A session that already rotated before the hook was installed needs a one-time manual sidecar rebind (or its next natural `/clear`/`/compact`) to catch up.

## PreToolUse Hook

A blocked permission prompt's "preview" (the command being run, the file being written) is normally scraped straight from `tmux capture-pane` — just whatever's currently rendered in the pane. That has two independent size limits stacked on top of each other:

1. The pane's own height/width (a headless tmux session has no attached client to inherit a real terminal size from, so it defaults to 80x24 unless `TMUX_PANE_WIDTH`/`TMUX_PANE_HEIGHT` are configured larger — nowhere near enough for a large `Write` or a multi-line script to render in full)
2. `parse_blocking_prompt()`'s own context-window scan on top of whatever *did* render

Both are best-effort reconstructions of something that was never meant to be machine-read in the first place.

**The fix:** `host-agent/hooks/pre_tool_use.php`, registered as Claude Code's `PreToolUse` hook (fires immediately before every tool call, including ones that never end up needing approval — before any permission prompt is shown), sidesteps both limits by recording the tool call's `tool_name` and full, untruncated `tool_input` JSON straight from the hook's own stdin, no terminal rendering involved.

`build_session_entry()` prefers this recorded data over the pane-scraped context whenever a blocking prompt is currently detected *and* the recorded tool name matches the pane's own "● ToolName(...)" marker line (a cheap sanity check against showing a stale or mismatched previous tool call's data). The hook writes nothing to stdout and always exits `0`, which Claude Code treats as "no opinion" — it never approves, denies, or otherwise affects the real permission decision, only observes it.

Same `SESSIONEER_SESSION_NAME` mechanism as above: a plain `claude` session started by hand outside this app is a no-op.

The recorded pending-tool file is cleared once Sessioneer itself submits an answer to the prompt or the session is killed; it's otherwise just overwritten by the next tool call, so a stale leftover from answering outside this app only ever lingers until the *next* tool call fires the hook again.

## PermissionRequest / UserPromptSubmit / Stop Hooks

Beyond a blocked prompt's *content* (the `PreToolUse` hook above), three more things used to come only from scraping the rendered tmux pane:

1. The current permission mode (matching Claude Code's status-line text, e.g. "manual mode on")
2. Whether the session is actively working (matching an animated spinner glyph on the pane title)
3. Whether a permission prompt is blocking at all

All three are now fed by hook sequence:

- `host-agent/hooks/user_prompt_submit.php` (Claude Code's `UserPromptSubmit` hook, fires whenever a message is actually submitted) marks the session `working`, clears any previously-recorded blocked state, and withdraws a `sessioneer --finish` request or keep (docs/cli.md, "Archive lifecycle").
- `host-agent/hooks/permission_request.php` (Claude Code's `PermissionRequest` hook, fires when a permission prompt is shown) records the blocked state: `permission_mode` from Claude Code's status line, and `blocked_since` timestamp. This is what triggers "⚠️ blocked on input" on the dashboard.
- `host-agent/hooks/stop.php` (Claude Code's `Stop` hook, fires once Claude finishes responding, not while it's blocked on a permission prompt) marks the tmux session idle and clears any blocked state, then records its [session record](cli.md#session-record). Headless sessions also record this separate state when `SESSIONEER_SELF` is set.

Together, these three hooks own the full `blocked` / `working` / `idle` state machine without any pane scraping. If Claude Code's rendered state glyph ever changes, nothing breaks — Sessioneer uses the hooks, not the glyphs.

## Stop / SessionEnd / PreCompact: History Lifecycle Markers

Transcript history is captured by tailing transcripts in the background ([state](state.md#historysqlite)), not by per-event hooks. Three hooks only mark moments when an immediate import and a transcript snapshot are worth having: `Stop` (a turn ended), `SessionEnd` (the session is closing) and `PreCompact` (detail is about to be summarized away).

- `host-agent/hooks/session_end.php` and `host-agent/hooks/pre_compact.php` do nothing else; `host-agent/hooks/stop.php` does it last, after its status and session-record writes.
- Each calls `HostAgent\History\LifecycleMarker::trigger()`: for a payload `session_id` that is a UUID, in a session carrying `SESSIONEER_SELF` or `SESSIONEER_SESSION_NAME`, it runs `systemctl --user start --no-block sessioneer-history-hook@<conversation id>.service` (`SYSTEMCTL_BIN` overrides the binary) and waits at most 2 seconds, killing it after that. It never throws: a failure is logged with the prefix `sessioneer-history-hook: ` and the hook still writes nothing to stdout and exits 0.
- The work runs in that unit, not in the hook, for two reasons. The hook runs in Claude's environment, which lacks `host-agent/.env` (the history and snapshot paths); the unit loads it. And the unit runs outside the session's process tree, so the session exiting after `SessionEnd` cannot cut the import short. A start of an instance already running is a no-op.
- The unit runs `host-agent/history_hook_import.php <conversation id>` (`LifecycleMarker::run()`): it finds the transcript in any configured Claude account, imports it round after round until done or `HISTORY_IMPORT_BUDGET_SECONDS` has passed, then snapshots it (`TranscriptSnapshots::snapshot()`). A failing import still gets its snapshot and the reverse; with `SESSIONEER_DEBUG=1` the run then fails.
- `install.sh` installs `sessioneer-history-hook@.service` but never starts or enables it. Until the unit is installed, `systemctl start` fails and the hooks do nothing beyond logging that.

## Hook Installation and Scope

The dashboard's **Install hooks** action merges Sessioneer's seven entries into each configured Claude account's `settings.json` (`~/.claude/settings.json` for the default account), leaving every other entry alone and refusing to overwrite malformed JSON. The `Stop`, `SessionEnd` and `PreCompact` entries it adds carry `"timeout": 10`; an entry already present is never rewritten, so a `Stop` entry installed earlier keeps no timeout. The health box shows, per account, which of the seven are present.

Status writes require `SESSIONEER_SESSION_NAME`; the separate Stop session record requires `SESSIONEER_SELF`, which tracked tmux and headless sessions carry. A plain `claude` session started by hand without either variable is a no-op.

## Headless Session Status and Records

A headless Claude session (see [features](features.md#headless-runtime)) has no pane and no `SESSIONEER_SESSION_NAME`: the manager starts its process without that variable, so the hooks do not write its status. Stop still writes the separate session record through `SESSIONEER_SELF`. The manager is the single writer of that session's status, derived from the process's own structured events:

- a message written to the process is `working`; its `result` event is `idle` (with the error text when the turn failed)
- a `can_use_tool` request is a blocked prompt with the exact, untruncated tool input (the job `PreToolUse` and `PermissionRequest` do for tmux sessions)
- the session id is taken from each `init` event, so a `/clear` or fork is followed without `SessionStart`

The same installed hooks provide status for tracked tmux sessions and session records for tracked tmux and headless sessions.
