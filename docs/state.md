# State storage

Conversations live in each agent's own transcript files. Sessioneer itself keeps only small SQLite stores about *which sessions it tracks* and their live status, plus one persistent store for push and quota state. There is no user table, no archive table and no transcript or archive retention setting: an "archived" session is just a transcript Sessioneer is not currently tracking, and killing a session deletes its normal tracking/status rows. Optional Quick Prompt reservations and compatibility metadata have their own lifetime (below).

## Core SQLite files

| File | Default location | Lifetime | Tables |
| --- | --- | --- | --- |
| `sessions.sqlite` | `$SIDECAR_DIR/sessions.sqlite` (`SESSIONS_SQLITE_FILE` overrides; `SIDECAR_DIR` defaults to `/run/user/<uid>/sessioneer-sessions`) | tmpfs, cleared on reboot (the tracked processes died with the reboot anyway) | `sidecars`, `session_status`, `pending_tools`, `session_state`, `session_offers`, `quota_snapshots`, `parent_notify_state`, `parent_notify_reports`, `parent_notify_held`, `parent_notify_sends`, `push_alerts`, `push_alert_attempts`, `push_alert_seed`, `webhook_state`, `webhook_outbox`, `webhook_seed` |
| `push.sqlite` | `host-agent/state/push.sqlite` (`PUSH_SQLITE_FILE` overrides) | persistent (a phone's push subscription must survive a reboot) | `push_subscriptions`, `push_session_state`, `push_quota_state`, `global_state`, `canned_messages`, `canned_seed` |
| `ledger.sqlite` | `host-agent/state/ledger.sqlite` (`LEDGER_SQLITE_FILE` overrides) | persistent; conversation rows never deleted | `launch_ledger`, `ledger_events`, `ledger_results`, `plan_stalls`, `lifecycle_stall_checks` |
| `history.sqlite` | `host-agent/state/history.sqlite` (`HISTORY_SQLITE_FILE` overrides) | persistent, created owner-only (0600); retention may prune it, never the ledger | `history_entries`, `history_cursors`, `history_fts` |

Saved messages and their one-time preset seed marker live in the persistent push database, so edits and deletions survive reboot.

These stores used to be JSON files written read-merge-write, which lost updates when two hooks fired close together (`PreToolUse` and `PermissionRequest` for the same tool call), and quota notifications could fire twice the same way. SQLite serialises writers, so each update is one atomic `UPDATE` or `INSERT ... ON CONFLICT DO UPDATE`: the race is closed structurally, not with a lock around the old read-modify-write.

Both are opened with WAL mode by one connection per request; the schemas live in `host-agent/lib/Stores/SqliteDb.php`, and columns added later are migrated in with `ALTER TABLE ... ADD COLUMN` on first use.

## `sessions.sqlite`

**`sidecars`** - one row per tracked session, its identity:

| Column | Meaning |
| --- | --- |
| `session_name` (primary key) | the session's stable ref: `cc-*`, `ag-*`, `oc-*` for tmux sessions, `claude-headless-*` for headless Claude, or the native id (`ses_*`, a Codex thread id) |
| `workdir`, `spawned_at`, `spawned_by_app` | where and when it was started, and whether Sessioneer started it |
| `waiting_on` | JSON list of `{name, since}`: the sessions this one is waiting on (`sessioneer --waiting-on`), at most 8; empty or NULL when none. Entries whose target is gone are filtered on read after 24 hours and not pruned. Set by `SidecarStore::set_waiting_on` and kept by sidecar rewrites |
| `task_id` | Optional Dibs local id bound at Claude launch or resume. The headless manager passes it as `SESSIONEER_TASK` on each spawn; it is independent of the self-reported `session_state.task`. The sidecar disappears on archive or kill, so the Dibs claim is the durable record. The launch ledger keeps the binding afterwards. |
| `finish_requested_at` | Unix time a session ran `sessioneer --finish` with no tracked launcher; the archive lifecycle tick archives it once idle and clears the flag, or drops it after 24 hours. Cleared when a new turn starts (`SidecarStore::withdraw_finish`). Set by `SidecarStore::set_finish_requested`; its own column, so a sidecar rewrite keeps it. |
| `finish_conversation_id` | The conversation id the finish request was made for; the tick withdraws the request when the session's `agent_session_id` no longer matches. Written with `finish_requested_at`. |
| `kept_at` | Unix time a session ran `sessioneer --finish --keep`; such a session is not counted as a plan owner. Cleared when a new turn starts. Set by `SidecarStore::set_kept`. |
| `no_task_reason` | Optional reason (1 to 200 characters) a launch gave for having no Dibs task or plan, set by `SidecarStore::set_no_task_reason` on a created or resumed launch; mirrored to the ledger row. |
| `launcher`, `launcher_id` | Who launched the session: kind `cli`, `session` (launcher_id is the calling session's conversation id), `mcp` (the connector's client id prefix), `dashboard`, `quick prompt` (the request key), `adopt`, `resume packet` or `rotation` (the source's conversation id). Own columns, set once by `SidecarStore::set_launcher`: the first launcher wins, and the ledger row keeps it across resumes. Only a created or resumed launch stamps it, never a send to an existing session. Only the MCP run tools may claim `mcp`; the host's `launch` action discards it from a socket client. |
| `tags` | JSON list of normalized session tags, empty when none. Up to 8 unique tags; edited through `SidecarStore::edit_tags` (read and write in one transaction) and retained when the sidecar is rewritten. |
| `agent` | `claude`, `antigravity`, `opencode` or `codex` |
| `agent_session_id` | the agent's current conversation id. A Claude id changes on `/clear` and on a fork: the `SessionStart` hook re-points it for tmux sessions, the headless manager from each `init` event |
| `runtime` | `headless`, or empty for tmux |
| `profile` | the Claude account (a `host-agent/config/agents.php` profile) the session runs under; empty is the default account |
| `title` | a title the agent or a sync supplied |
| `rotated_from`, `rotated_to` | set when a session started as another's receiver, and on the source that rotated to it; both stay empty for a session that never rotated |
| `rotation_closed_at` | set on a source when the `sessioneer-flow-reap` timer (`host-agent/flow_reap.php`, every 30 seconds; `install.sh` enables it when `SESSIONEER_CLAIMS_CMD` is set in `.env`) has archived it or found it or its receiver gone, or `--replaces` or a rotate attempted it right away with the same result; a new link for the source clears it; NULL means the reaper still visits it. `SidecarStore::read_sidecar()` returns it (an integer or null), and only a source whose rotation is still open (null) is exempt from the archive guard |
| `pinned` | set while the session is pinned (`sessioneer --pin`, the pin toggle on a session card or in the session details sheet). A pinned session is exempt from the two automatic reapers - **Kill inactive** skips it and reports it as kept, and the rotation reaper leaves a pinned source alone (`waiting`, "the source is pinned") - while **Kill session**, **Archive session** and `--kill` still act on it. Unpinning lets the next pass continue, and killing or archiving removes the pin with the row |

**`session_status`** - one row per tracked session, its live state: `status` (`idle`, `working`, `blocked`), `blocked_json` (the pending prompt), `mode`, `model`, `last_message`, `last_turn_error`, `token_usage_json`, `updated_at`.

**`session_state`** - per-conversation [session record](cli.md#session-record), one row per field (`conversation_id`, `field`, `value_json`, `at`). Claude Stop, Codex Stop/PostToolUse, and Codex bridge completion events populate it without model calls. A merge is one transaction; unchanged values keep their timestamp. Hook record reads and writes use a 500 ms busy timeout, then restore the connection timeout. Records survive normal tracking-row deletion and remain until the sessions database is cleared.

The optional `SESSIONEER_LIVE_CLAIMS_CMD` supplies a batched Dibs live-claim JSON list for session details. The host agent caches the result for 20 seconds by default (`SESSIONEER_LIVE_CLAIMS_CACHE_SECONDS`, clamped to 15–30), matches the conversation id at the end of the claim's agent name, and falls back to `session_state.task`. A failed, timed-out or malformed command returns no Dibs data; the cache is separate from session state and contains no claim capability tokens.

The `asks` field holds a Codex conversation's open questions as a JSON list of at most 20 entries `{id, question, options, state, asked_at, updated_at, closed_at}`. `id` is the lowercase marker id, `options` a list of at most 6 labels, `state` is `open`, `done` or `dismissed`, and `closed_at` is null while open. The Codex `Stop` and `PostToolUse` hooks and the headless bridge's `item/completed` and `turn/completed` events fold the markers found in the last 1 MiB of the thread's rollout file into it (`SessionStateService::record_codex_asks`, one `SessionStateStore::update` transaction): a new id appends an open entry, a restated ask with other text or options updates it in place, `[ask-done <id>]` closes it, and a closed ask reopens only on a marker stamped after its `closed_at`, so replaying the same tail changes nothing. When the list is full, closed entries go first (oldest `closed_at`), then the oldest open ones. The field is never written for a rollout with no marker. The host action `ask_dismiss` (`InboxActionService::ask_dismiss`, from the session page's **Dismiss**) sets one open entry to `dismissed` with `closed_at` and `updated_at` at the current time, in the same kind of transaction; an unknown or already closed id changes nothing.

The `waiting_items` field of `session_state` holds the lines of the final reply's `## Waiting on` section as a JSON list of strings (empty when the section is missing or empty). The digest reads it to list one item per line.

`session_line` (a string) and `plan_lines` (a JSON list of strings) hold the `This session:` and `Plan <id>:` lines above the final status phrase. The archive guard refuses a finished session whose `session_line` has a leftover with no `(owner: ...)`.

**`pending_tools`** - the exact, untruncated tool call a tmux session is about to run, written by the `PreToolUse` hook so a permission prompt can show it in full.

**`session_offers`** - at most one live offer per session: the decision it was posted with (a quota `receiver` in it carries `key`, `agent`, `profile`, `model`, `effort`, `tier` and `auto_start`; the last four are `null`/`false` when the source tier is unknown) (`origin` says whether a hook or the agent posted it), the handoff or plan id, the prompt, and `created_at`, `expires_at` (24 hours), `dismissed_at` and `launched_at`. The dashboard's list and session detail read it to draw the flow band, and `--next --post` and `--offer` write it. A `reservation` token identifies a dispatch attempt: a failed send or a failed launch with no receiver identity releases only that reservation, preserving its payload and expiry for retry without changing a replacement offer. A failed fresh launch that names an existing receiver keeps the offer consumed to prevent a duplicate. Used, dismissed and expired rows remain as tombstones so repeated stale taps are refused; an explicit continuation preparation can remove a dismissed or expired row only if it was never launched or reserved. Continuation receiver launches atomically reserve only the selected handoff and plan; a changed or missing offer is refused without consuming its replacement; an explicit clear or a new post removes or replaces them. A live agent-posted offer is not replaced by a hook-posted one.

**`quota_snapshots`** - account-wide quota history keyed by account and provider capture time, with only session and weekly percentages and reset times stored. Accounts and profiles have independent histories. Recording a snapshot prunes captures older than 24 hours; the tmpfs database clears on reboot.


**`project_status_cache`** - one row per key (`cache_key`, `value_json`, `fetched_at`): the assembled Project status page and the Attention page (key `attention`, `ProjectStatusCacheStore`), served for `PROJECT_STATUS_CACHE_TTL_SECONDS` and then refreshed in the background ([socket](socket.md#attention-actions)). Attention's badge reads only this cache; invalidation keeps the last value and marks it stale.

The four `parent_notify_*` tables belong to automatic parent notices ([Peer messaging](cli.md#automatic-notices-to-the-parent)); `ParentNotifyStore::db()` creates them.

| Table | Columns | Meaning |
| --- | --- | --- |
| `parent_notify_state` | `child` (primary key), `status`, `last_turn_error`, `rotated_to`, `last_turn_end_at`, `seen_at` | the child's dashboard state at the last tick, compared with the next tick to find a stop or a rotation |
| `parent_notify_reports` | `child`, `kind`, `detail`, `reported_at`; primary key (`child`, `kind`) | the latest hook report per kind (`blocked`, `turn_end`), written by `--child-report` and consumed by the tick |
| `parent_notify_held` | `id`, `child`, `kind`, `detail`, `created_at` | notices waiting for the parent: queued in the same tick, or held while an idle parent is out of quota; dropped after 24 hours |
| `parent_notify_sends` | `sender`, `target`, `at`; primary key (`sender`, `target`) | the last successful `--send` from one session to another, so a turn end the child already reported by message is not repeated |

The three `push_alert*` tables belong to the needs-you and problem push pass (`PushAlertStore`; see [Web Push](features.md#shared-ui-and-platform-features)). They share the sessions database, so a reboot clears them together and the next tick seeds again instead of replaying old waits.

| Table | Columns | Meaning |
| --- | --- | --- |
| `push_alerts` | `session_name` (primary key), `alert_key`, `kind` (`needs_you`, shared by the four `needs_*` buckets, or `problem`), `sent_at` | the one alert already handled for each session, so a wait or an error pushes once. A row is stored when its level is `digest` too, and when nobody is subscribed. It is removed when the session leaves that state or the list. `alert_key` is `r:<request id>` or `h:<sha1 of the question and option labels>` for a pending prompt (the same key the Inbox uses to time a wait), `a:<ask id>` for the newest open Codex ask (a prompt's key wins, an ask's beats the status line's), `s:<sha1 of the status line and its time>` for a "Waiting on Andres:" status line, and `p:<sha1 of the error text>` or `p:quota` for a problem |
| `push_alert_attempts` | `session_name` (primary key), `alert_key`, `attempts` | failed sends so far for the alert being retried; after the third failed attempt for one key the alert is stored as sent |
| `push_alert_seed` | `id` (always 1), `at` | written in the same transaction as the first `push_alerts` write. While it is absent, a tick stores every current wait and problem as sent and pushes nothing |

The three `webhook_*` tables belong to the end-state webhook pass (`WebhookStore`; see [webhook.md](webhook.md)). A reboot clears them, so the next enabled tick seeds again and sends nothing for states that already existed.

| Table | Columns | Meaning |
| --- | --- | --- |
| `webhook_state` | `session_name` (primary key), `transition_key`, `observed_at` | each listed session's last transition key: `blocked:<Inbox wait key, or sha1 of the status line and its time>`, `errored:<sha1 of the error text>`, `finished:<status line time>`, or `working`. A session whose state is unknown, or that only shows its account's exhausted quota, keeps its row; a session missing from a complete listing loses it |
| `webhook_outbox` | `id`, `delivery_id` (unique), `session_name`, `event`, `body`, `attempts`, `next_at`, `created_at` | events still to send, with their fixed JSON body; each attempt signs it again. At most 100 rows (the oldest go first); a row leaves on a 2xx, a permanent failure or its third failed attempt |
| `webhook_seed` | `id` (always 1), `fingerprint`, `at` | the HMAC-SHA256 of the URL keyed with the secret, for the configuration the state was seeded for. While it is absent or differs, a tick stores every current state, empties the outbox and sends nothing. A tick with the webhook off deletes all three tables' rows |

## `push.sqlite`

- `push_subscriptions`, `push_session_state` (each session's last `idle`/`working`/`blocked` state and since when, for the "finished" notification) and `push_quota_state` (which quota notifications already fired for each bucket).
- `global_state` - a key/JSON store for single-blob state: `quota_live_state` (the default Claude account) and `quota_live_state:<profile>` (each extra Claude account), `antigravity_quota_live_state`, `away` (the current away: `since`, `until`, `note` and a `snapshot` of every listed session's name, conversation id and Inbox bucket at the start; absent while not away), `away_last` (the newest finished away: the same fields plus `back_at`; replaced by the next one), `push_check_status`, `push_quota_check_status`, `headless_sessions_sync`, `codex_headless_sessions_sync`, `opencode_models`, `claude_models_seen` (the newest raw model id read per Claude family, which labels the model dropdown), and `tui_layout_mismatch`.

## `ledger.sqlite`

**`plan_stalls`** - one optional mark per Dibs plan: `plan_id` (primary key), `reason`, `marked_by` and `marked_at` (unix seconds). `PlanStallStore::mark()` upserts a positive id and a trimmed reason capped at 500 characters; `clear()` removes a mark, and `all()` lists newest marks first. Attention uses the mark as a stalled plan's reason. A mark does not override a live owner or a finished plan. The archive lifecycle writes marks with `marked_by` `sessioneer archive lifecycle: <session>` and clears only those when the plan has an owner again (docs/cli.md, "Archive lifecycle").

**`lifecycle_stall_checks`** - archived sessions whose plan still has to be checked for a next owner: `agent` and `conversation_id` (primary key), `session_name`, `task_id`, `reason` (the sidecar's archive reason), `queued_at` and `attempts`. `SidecarStore` queues one when a session with a task is archived as `killed`, `reaped (idle)` or `session gone`; a second archive of the same conversation replaces it. The archive lifecycle tick deletes a check once handled, adds an attempt when Dibs cannot be read, and drops it after 24 hours.

**`launch_ledger`** - one row per agent and conversation id: session name, workdir, runtime, model, effort, Claude profile, Dibs task id, the no-task reason, launcher and launcher id, parent session (JSON), title, tags (JSON list), the previous conversation id, transcript path, `first_seen_at`, `last_seen_at`, and `archived_at` with `end_reason` once the conversation ends. `force_archive_reason` and `force_archived_at` record why and when it was archived over the archive guard (`--force-archive REASON` or the dashboard's confirm; docs/cli.md, "Archive guard"); they are set only by `LaunchLedgerStore::set_force_archive_reason()` after a successful forced kill, never by an upsert or a sidecar mirror, and stay null otherwise.

`LaunchLedgerStore` is its only writer. An upsert merges: a null field never clears a stored value. Ending a conversation sets `archived_at` and `end_reason`, and resuming it clears them. The store has no delete path, so a row outlives kill, archive, reap and a reboot. `SidecarStore` feeds it: every sidecar write that has a conversation id (`write_sidecar`, task, tags, effort, model, custom title, rotation) mirrors the row into the ledger and clears an earlier ending, so a resumed conversation is live again. A sidecar whose conversation id changes (`/clear`, compaction, rotation) archives the old row with reason `conversation replaced` and links the new row through `previous_conversation_id`. `delete_sidecar($name, $reason)` and `prune_orphaned_sidecars()` mirror the row first and then mark it archived with the caller's reason (`killed`, `reaped (idle)`, `spawn failed`, `runtime switch`, `quick prompt disposed`, `session gone`, default `removed`); the task binding stays on the row. A ledger failure is logged with `error_log` and never breaks the sidecar write; with `SESSIONEER_DEBUG=1` it is rethrown. A sidecar that has no conversation id yet has no ledger row. A host reboot wipes the sidecar database but not the ledger, and does not mark rows ended.

**`ledger_events`** - the history of what a conversation recorded about itself: one row per change of its `goal`, `task`, `state` (final status line) or `now` value, with the time (`agent`, `conversation_id`, `kind`, `value`, `at`). `SessionStateStore::merge` and `update` append an event only when a stored value actually changed, after their own transaction commits, for every ledger row with that conversation id; a removed field and a conversation with no ledger row record nothing. A changed `state` that is one of the status phrases also sets the row's `end_state`: `done`, `safe to archive`, `waiting on andres`, `waiting on other work`, `continue here` or `continue elsewhere`. A turn without a status line leaves the last `end_state` in place. Events and `end_state` are in `ledger.sqlite`, so they survive kill, archive, prune and a reboot. A failure is logged and never undoes the state write (rethrown with `SESSIONEER_DEBUG=1`).

**`ledger_results`** - what a conversation produced, one row per agent and conversation id, replaced on each refresh and never deleted: `final_message` (the last assistant reply), `commits` (`sha`, `subject`), `prs` (GitHub pull request URLs), `tests` (`command`, `ok`) and `dibs` (`action`, `issue_id`, `at`) as JSON lists, `source_entries` (history entries read) and `extracted_at`. `HostAgent\History\ResultsExtractor` computes it from `history.sqlite` only (already redacted and trimmed), never the transcript file, and `LaunchLedgerStore::write_results()` stores it; a conversation with no ledger row or no history gets none. Commits and test runs come from `SessionStateService::scan_calls()`, the same extractor the Stop hook uses for `last_commit` and `last_test`, over the shell calls (`command` in Claude and OpenCode, `cmd` in Codex) paired with their output: commits deduped by sha (50 newest), test runs in order (20 newest). A test's `ok` follows the output's `Exit code N`, `Exit code: N` or `"exit_code": N`; with no marker it is true for Claude and null (unknown) for Codex and OpenCode. Pull request URLs are taken from the output of `gh pr create|merge|edit|ready|close|reopen` (20 newest). Dibs entries are `todo_comment`, `todo_complete` and `todo_release` calls (any `dibs` tool prefix) whose output is not an error object and whose input has an `issueId` (100 newest). `HistoryImportJob` and the lifecycle hook worker refresh a conversation's results after its import when the import added entries or no results exist yet; a failure is logged (`sessioneer-history-import: <agent>:<id> results: <message>`), listed in the job's `errors`, and leaves the import in place.

**Reading it.** `LedgerService` (`ledger_list`, `ledger_show`) is read-only and `LaunchLedgerStore::find_by_session_name()` finds the rows a session name served (newest first). `sessioneer --ledger` is the CLI for both (docs/cli.md). `launch_show` (`sessioneer --show`) falls back to the ledger when no tracked session or terminal process matches the target: the reply carries `archived`, `status` (`archived` once `archived_at` is set, else `unknown`), the row as `ledger` and its events as `ledger_events`, and no transcript history yet. A conversation id held by two agents needs `agent` to pick one. `LooseEndsService` (`loose_ends`, `sessioneer --loose-ends`, `/loose-ends`) reads every row and the newest `task` and `state` events of each, joined with Dibs and the wake queue at read time ([cli](cli.md#loose-ends)).

The tests keep this file under their throwaway `SIDECAR_DIR`; `tests/run.sh` refuses to run when `LEDGER_SQLITE_FILE` points anywhere else.

## `history.sqlite`

Imported transcript history, kept apart from the ledger so retention can prune it without touching ledger rows. `HostAgent\History\ClaudeHistoryImporter` reads Claude Code transcripts (`<config dir>/projects/*/<conversation id>.jsonl`, every account from `Config::claude_profiles_to_scan()`); `HostAgent\History\CodexHistoryImporter` reads Codex rollouts (`~/.codex/sessions/*/*/*/rollout-<time>-<thread id>.jsonl` and `archived_sessions/`) into the same tables with `agent = codex`; only `response_item` lines produce rows (prompt, reply, tool call, tool output; developer messages, reasoning and the repeating `event_msg` lines are skipped). `HostAgent\History\OpenCodeHistoryImporter` reads OpenCode sessions from `opencode.db` (legacy `session`/`message`/`part` and 2.x `session_v2`/`session_message`) through `OpenCodeTranscriptService::history_source()`; its cursor counts messages instead of bytes (offset = messages consumed, `tail_hash` = last message id plus a content hash). A last message that grew while streaming is read again and only its new parts become rows; a different last id or fewer messages starts a new generation. A trailing legacy assistant message with no `time.completed` waits until the session has been quiet for 120 s. The Claude and Codex importers run on `HistoryCursorImport`, which owns the byte cursor.

**Import job.** `host-agent/history_import.php` (`HistoryImportJob::run()`), run once a minute by `sessioneer-history-import.timer`, imports the ledger's conversations: up to 1000 rows, newest first, archived ones included; Claude rows with the row's profile (every account when it has none), Codex and OpenCode rows by id, other agents skipped. A conversation that still has more after its pass is revisited until it is done or `HISTORY_IMPORT_BUDGET_SECONDS` (default 45) has passed since the run started; no new import starts after that and the rest waits for the next run. A conversation with no transcript counts as missing; one that throws is logged as `sessioneer-history-import: <agent>:<id>: <message>` and the others continue (with `SESSIONEER_DEBUG=1` the run then fails). A non-blocking `flock` on `<HISTORY_SQLITE_FILE>.import.lock` (0600) keeps runs from overlapping: a second run exits 0 at once. The script writes one stderr summary line when a pass imported something, left more or failed. `install.sh` installs the timer and service but does not enable them: `systemctl --user enable --now sessioneer-history-import.timer` turns the import on.

**`history_entries`** - one row per transcript entry: `agent`, `conversation_id`, `source_key` (the transcript line's `uuid`, else `g<generation>:l<line>`), `seq` (the entry's index within its line), `position` (line number within the generation), `generation`, `role` (`user` or `assistant`), `kind` (`prompt`, `reply`, `tool_call`, `tool_output` or `summary` for a compaction summary), `tool_name` and `tool_use_id` for tool entries, `at` (the line's timestamp), `text`, `full_chars` (the original length), `trimmed` and `imported_at`. `(agent, conversation_id, source_key, seq)` is unique, so a re-import or a rewritten file with the same lines adds no duplicates.

Entries come from `user` and `assistant` lines and from queued prompts (`attachment` lines of type `queued_command` in prompt mode). Sidechain and `isMeta` lines, thinking, images and every other line type (system, API request records, snapshots) are skipped. Every text goes through `HistoryText::redact()` before it is stored: `TranscriptRedactor` plus patterns for shapes transcripts carry often (config and `.env` names such as `DB_PASSWORD`, `aws_secret_access_key` and `define('DB_PASSWORD', ...)`, `mysql -p`, `sshpass -p`, `redis-cli -a`, `docker login -p`, `curl -u user:pass`, Kubernetes-style `name:`/`value:` pairs, YAML block scalars (`password: |` and its indented lines), dotted property keys (`fs.s3a.secret.key=`), XML `<name>`/`<value>` pairs and keyword-named elements (`<password>`), a keyword as one word of a quoted key (`"SecretString"`, with a quoted string value), PHP string concatenation (`'password' => $x . '...'`), Stripe, Google, GitLab and npm tokens, cookies, and known token prefixes right after a literal `\n` escape in JSON-shaped output). YAML block redaction also handles nested JSON escaping, quoted keys, diff and line-number gutters, and grep/ripgrep prefixes (including filenames with spaces). A head inside a JSON-escaped string whose indented body continues on the following raw lines is redacted too, also after an indented lead before the quote and after blank raw lines; the limits (for example a lone CR inside such a raw body, or a body after a raw-tab gutter) are listed in the header of `tests/test_history_text.php`. Long value-first blocks use the sibling field’s indentation to distinguish it from scalar content; PHP concatenation accepts escaped whitespace around its terms and assignment separator. Block-head comments are read through up to three JSON string layers, including a prefix cut before its closing quote; in an escaped fragment outside any JSON string (unquoted or single-quoted), the comment ends at the first escaped line break with the shortest backslash run on its physical line (at the raw line break when the line has none), so literal `\n` escapes inside the comment (one escape level deeper) are skipped. JSON-escaped ANSI colour codes are stripped before these checks. After that stripping, a lone carriage return (a CR not followed by a line feed) is stored as a line feed, so the line-based checks see its line break. Before that, a block head after a lone CR is redacted as if the CR were a line feed, while a gutter, diff `+`/`-` or grep prefix at the raw line start before the CR still belongs to its line; when that reading finds no body line, the match after the CR takes the head. A regex failure stores `[redacted]` instead of the text. A tool call's input is redacted before it is JSON-encoded: keys are redacted too, and any value under a secret-named key (password, token, secret, auth, credential, cookie, ...) becomes `[redacted]` whatever its type, and a long string value is cut before redaction so its cost stays bounded; the encoded text is then redacted again, so the stored tool call is not always valid JSON. Redaction runs over the kept length plus at least 8192 characters and the text is cut afterwards, so a secret straddling the cut is never half kept; when redaction shrinks the text (ANSI escapes, key blocks) the window doubles until the cut stays 4096 characters past the kept part. Tool calls, tool outputs and `!` command output in a prompt keep `HISTORY_TOOL_OUTPUT_MAX_CHARS` characters (default 4000), other text 50000; a cut text ends with `…[trimmed: <original length> chars]`. A line with a lone UTF-16 surrogate escape (output cut inside an emoji) or invalid UTF-8 is repaired and imported, not dropped.

**`history_cursors`** - one row per conversation: the transcript's resolved path, Claude profile, inode, byte offset, lines read, generation, size, mtime and `tail_hash` (sha1 of the 64 bytes before the offset) at the last import. A pass reads only complete lines after the offset (a line still being written waits for the next pass), at most `HISTORY_IMPORT_MAX_BYTES` per file (default 8 MiB; the line in progress is always finished). A file with the same size and mtime is skipped without a write. A file that shrank, moved, was replaced (another inode) or was rewritten in place (the bytes before the offset changed) starts a new generation from byte 0; rows already imported stay. The same conversation id under a second path while the first still exists is refused as a duplicate transcript, and `import_all()` imports a file reached through two account directories (a symlink) once. Entries and cursor are written in one `BEGIN IMMEDIATE` transaction, with the file re-checked under the lock, so a failure or a second importer never skips or double-counts a line. `import_all()` logs a failing file, lists it under `errors` and continues with the rest.

The file is kept owner-only (0600) on every open and uses `secure_delete`, so pruned or re-redacted text does not stay in free pages.

**`history_fts`** - an FTS5 index over `history_entries.text`, kept in step by triggers, created in one transaction only when SQLite has FTS5 and rebuilt when a trigger is missing (`HistoryStore::fts_available()`).

The tests keep this file under their throwaway `SIDECAR_DIR`; `tests/run.sh` refuses to run when `HISTORY_SQLITE_FILE` points anywhere else.

**Searching it.** `HistorySearchService` (`history_search`, `sessioneer --history-search`, the `/history-search` page) reads `history_entries` only, with the `history_fts` index when it exists and a LIKE test on every term always; it joins the ledger row for `workdir`, `task_id`, title and archived state ([socket](socket.md#history-search-action)).

## Transcript snapshots

Byte-for-byte copies of Claude Code transcripts, taken before the CLI's own `cleanupPeriodDays` cleanup can delete them. They live beside `history.sqlite` in `host-agent/state/snapshots` (`HISTORY_SNAPSHOT_DIR` overrides), laid out as `<agent>/<conversation id>/<sha256>.jsonl`: directories 0700, files 0600, each named after the sha256 of exactly the bytes it holds. `HostAgent\History\TranscriptSnapshots::snapshot()` reads the transcript once, writing a temp file in the conversation directory and renaming it into place; a copy whose hash already exists is not written again. After a new copy, every older copy of the same conversation whose bytes are an exact prefix of it is deleted, since it holds nothing the new one lacks; a copy of a rewritten or truncated transcript is not a prefix and stays. `list()` returns a conversation's copies, newest first.

**Daily sweep.** `host-agent/history_snapshot_sweep.php` (`TranscriptSnapshotSweep::run()`), run by `sessioneer-history-snapshot.timer` (`OnCalendar=daily`, `Persistent=true`), scans `<config dir>/projects/*/<uuid>.jsonl` of every account from `Config::claude_profiles_to_scan()`, once per real file. A transcript whose modification time is at least `cleanupPeriodDays - HISTORY_SNAPSHOT_MARGIN_DAYS` days old (margin default 7; floored at 0) is copied. The CLI does not document how it measures age or when its cleanup runs, which is what the margin is for. A cleanup tombstone suppresses another snapshot until the transcript modification time is later than the cleanup time; if the retention ledger is unreadable, the sweep keeps data by snapshotting normally (and rethrows in debug). A failing file is logged as `sessioneer-history-snapshot: <path>: <message>` and the others continue (with `SESSIONEER_DEBUG=1` the run then fails). The script writes one stderr summary line when it made a copy or something failed. `install.sh` installs the timer and service but does not enable them: `systemctl --user enable --now sessioneer-history-snapshot.timer` turns the sweep on.

**Lifecycle hooks.** Claude's `Stop`, `SessionEnd` and `PreCompact` hooks start `sessioneer-history-hook@<conversation id>.service`, which imports that one conversation and snapshots its transcript at once instead of waiting for the timers ([hooks](hooks.md#stop--sessionend--precompact-history-lifecycle-markers)). `install.sh` installs the template unit and never starts it.

**Effective `cleanupPeriodDays`.** `ClaudeCleanupPolicy::effective()` reads `CLAUDE_MANAGED_SETTINGS_FILE` (default `/etc/claude-code/managed-settings.json`), then the account's `settings.json`; the first whole number of at least 1 wins, otherwise 30. A value the CLI rejects (0, negative, a string, a fraction) does not count and is listed; a missing or unparseable file is ignored. Project and local settings are per project and not read, so a project that sets a shorter period is not covered. The health box shows the result per account ("Transcript cleanup (cleanupPeriodDays)"), red when a value is invalid or the period is no longer than the margin.

The tests keep the snapshot directory under their throwaway `SIDECAR_DIR` and point `CLAUDE_MANAGED_SETTINGS_FILE` at a path that does not exist; `tests/run.sh` refuses to run when `HISTORY_SNAPSHOT_DIR` points anywhere else.

## Who writes the status

- **Claude in tmux, Antigravity, Codex hooks:** the agent's hooks (`SessionStart`, `UserPromptSubmit`, `PreToolUse`, `PermissionRequest`, `Stop`) fire immediately and update `session_status`; see [hooks](hooks.md).
- **Claude headless:** only the manager writes it (below).
- **OpenCode and Codex:** the `opencode serve` sync and events service, and the Codex bridge.

A throttled listing cache (`$CACHE_DIR/session_list.json`, about 0.9 s) coalesces concurrent dashboard polls, and a per-conversation `<sha1>.resume-lock` file in the sidecar directory keeps two resumes of one conversation from racing.

Three scans that change slowly have their own `$CACHE_DIR/cache-*.json` entries (`JsonCacheStore`): the Claude transcript listing and each Codex thread listing (30 and 55 seconds), and the archived list itself (20 seconds, keyed by the tracked conversation ids and the transcript file names, so a session that starts or stops or a new transcript is always a miss rather than a stale row). Entries older than an hour are dropped on the next write, which keeps the tmpfs cache directory bounded when the archived list's key changes as sessions come and go. They only make repeated user-triggered views cheap; the dashboard poll never reads them.

**Kill inactive** removes sessions idle for longer than `CLEANUP_THRESHOLD_SECONDS` (default 12 hours), except pinned sessions, which it reports as kept, and sessions the archive guard refuses, which it reports as `unfinished` and leaves running. A manual Kill still stops them.

## Headless Claude sessions

After updating the headless manager code, restart the persistent manager when it is idle or with approval to interrupt its sessions; children started by the old manager do not receive the new binding. Unbound sessions remain compatible before the restart.

A headless Claude session is a sidecar row with `agent = claude` and `runtime = headless`, named `claude-headless-<timestamp>` (the same `<agent>-headless-*` pattern any agent's headless sessions follow) rather than after the Claude UUID, because the UUID changes on `/clear` while the name must stay stable for URLs, status rows and push state. The row carries the account `profile` and the current `agent_session_id`.

The row is the truth and the process is a cache: a session with no running process is "dormant" and the next message starts one with `--resume`. The manager is the only writer of that session's `session_status` row; the hooks never write it. The transcript is still read from Claude's own `~/.claude/projects/<cwd>/<id>.jsonl`.

A write that throws (SQLITE_BUSY under WAL contention is the known case - a real incident, not a hypothetical) is queued and retried every housekeeping tick rather than lost, and `session_detail` cross-checks the manager's own live state for the one session on screen and self-heals the row on a mismatch, so a lost write can never leave a session looking dead forever.

Claude's account-wide rate-limit windows are kept in `global_state`: one row per distinct account, `quota_live_state` for the default account and one `quota_live_state:<profile>` per extra account. `Config::quota_live_state_key()` resolves the profile by its config dir before building the key, so the default account's row is reached whatever label the caller uses (`null` from the statusLine script, `personal` from the headless manager). Two writers feed it: the statusLine script of a tmux session, and the headless manager from its processes' rate-limit events (a headless process renders no status line). A moved `resets_at` always replaces a window. Within one window the manager's reading, which reflects the API response just received, replaces the stored figure even when lower (a manual quota reset keeps `resets_at`), while a status-line reading only raises it, because an idle session can render an old one. An idle TUI session that still holds the pre-reset figure can therefore put it back until the next headless reading.

A manager process that started before that resolution can still be writing the account name into `quota_live_state:personal` (it loaded the old code once and keeps running). `QuotaService::quota_from_statusline_state()` therefore reads both rows for the default account, prefers the newer `captured_at`, and copies it onto the canonical row, so a split never shows a frozen reading; restarting the manager converges it for good.

## Quick Prompt state

The optional Quick Prompt API adds two small SQLite stores:

| File | Location | Lifetime | Tables |
| --- | --- | --- | --- |
| `quick-prompt.sqlite` | `$SIDECAR_DIR/quick-prompt.sqlite` | Same storage lifetime as SIDECAR_DIR; no automatic reservation expiration | `requests` (hashed idempotency key, request fingerprint, saved result/reference), `sessions` (compatibility settings for Quick Prompt-created sessions) |
| `ollama/` | `$SIDECAR_DIR/ollama/` | Same storage lifetime as SIDECAR_DIR, so a reboot clears local-model conversations along with the sessions they belong to | `<session>.jsonl` (the conversation, the only copy), `<session>.partial`, `<session>.pid`, `<session>.prompt`, `worker.log` |
| `rate.sqlite` | `$QUICK_PROMPT_STATE_DIR/rate.sqlite`; Compose mounts a persistent named volume at `/var/www/quick-prompt-state` | Retained across web container recreation; old request timestamps pruned on each request | `requests` (rolling-minute authenticated request timestamps) |

`QuickPromptStore` uses the shared WAL connection helper. Reservations are atomic inserts, and each response/reference update is a short independent write; no transaction remains open during agent dispatch or completion waiting. Reusing a key never automatically repeats an uncertain dispatch. Quick Prompt records survive a normal session kill, so an old retry returns its saved reference instead of creating a duplicate session; this does not recreate a deleted conversation. Preserve SIDECAR_DIR if idempotency must survive reboot. The web limiter uses a brief `BEGIN IMMEDIATE` reservation and a one-second busy timeout, without storing credentials or prompts.

The Claude manager also holds a bounded terminal-result preview, request correlation ID, and tool-use flag in memory for the latest submitted turn. Sending another message clears the snapshot. Manager restart loses it, and Quick Prompt returns the session link when it cannot prove completion. Codex completion requires the native submission turn ID. See [Quick Prompt](quick-prompt.md) for schema and deployment configuration.

## History retention

The persistent ledger stores `pinned_at`, `retention_approvals` (agent, conversation id,
approval time) and `retention_cleanups` (reason, removed counts, cleanup time). Pins
survive sidecar removal. Mirroring a pinned sidecar pins its current conversation;
ordinary mirrors never clear a durable pin. Pinning does not update activity time.

Only archived ledger conversations with imported entries or snapshots are candidates.
With a readable configured `SESSIONEER_STEP_CMD`, a task closed for
`HISTORY_RETENTION_DAYS` (default 30, minimum 1; invalid values use 30), with no
parent or a closed parent, becomes eligible. More recently closed tasks wait until
the displayed date. Open tasks, open parents and unbound conversations require
approval at `/history-retention`. Kept conversations cannot be cleaned or approved.
An unreadable task is unknown. An unset command or any failed read refuses the
whole cleanup pass, including previously approved conversations.

Approval is valid only while archived, unpinned, needing approval, and with no
activity newer than the approval. Keep removes approval; Unkeep never restores it.
The cleanup job rechecks ledger state under a write lock immediately before deleting.

`php host-agent/history_retention.php --dry-run` lists planned cleanup in its stderr
summary without deleting. The job shares the history importer lock and skips if
busy. It reads each distinct task once per pass before deleting anything and cleans
at most 200 conversations, oldest archived first. Cleanup removes imported entries
(and their FTS index) and snapshot copies, retains the import cursor, original agent
transcript, ledger row, events and extracted results, and records actual removed
counts. A partial snapshot failure is recorded; eligible leftovers retry on a later run,
and approved leftovers need a fresh approval.
The snapshot sweep skips a cleaned transcript until its mtime advances beyond the
cleanup time. New transcript lines import normally from the retained cursor.

`install.sh` installs the daily `sessioneer-history-retention.service` and `.timer`
but never enables them. Review a dry run and enable explicitly when ready.

Retention limits: every bound candidate, including a kept conversation, participates
in Dibs preflight; an unreadable or deleted bound task refuses the whole pass.
Partial snapshot failures consume approval as well as recording the tombstone;
approved leftovers need a fresh approval before retrying. The import lock is
nonblocking, so a busy daily run waits until the next timer activation.

Approval freshness uses ledger activity. Resuming through Sessioneer updates the
ledger and invalidates consent; resuming the agent directly outside Sessioneer may
append content without changing that timestamp. Revoke approval before doing that.
History reads use SQLite secure deletion. A source rewritten or truncated after
cleanup may reset its cursor and re-import old content; this deliberately preserves
data rather than filtering potentially new entries with absent or old timestamps.
