# Sockets

Sessioneer's web container never touches tmux, the process table or an agent directly. It talks to the host over UNIX sockets, and the host-native agent talks to the long-running services the same way. This page covers each socket and what to do when one stops answering.

## The host agent socket

`host-agent/systemd/sessioneer-agent.socket` listens on `%t/sessioneer-agent.sock`, which is `/run/user/<uid>/sessioneer-agent.sock` (`$XDG_RUNTIME_DIR/sessioneer-agent.sock` where that is set, as `bin/sessioneer` assumes). The socket is created with `SocketMode=0660` and the `SocketGroup` the installer writes into the unit (the installing user's primary group); those file permissions are the only access control on it. systemd starts one `sessioneer-agent@<connection>.service` (running `host-agent/agent.php`) per connection, with the socket as its stdin and stdout, so the agent needs no long-running process of its own.

**Protocol:** the client writes one JSON object, `{"action": "<name>", ...parameters}`, half-closes its write side and reads one JSON reply until end of stream. Replies carry `"ok": true|false` and, on failure, a `"message"`. An empty or malformed request gets `{"ok": false, "message": "Malformed request"}`. `src/lib/AgentClient.php` is the client the web UI uses; `bin/sessioneer` ([cli.md](cli.md)) is a second client, sending the `launch`, `launch_kill`, `launch_list`, `launch_send`, `launch_peers`, `launch_show`, `launch_answer`, `launch_interrupt`, `launch_bare`, `launch_take_over`, `flow_next`, `flow_rotate`, `flow_offer` and `flow_offer_dismiss` actions to start, resume, reuse, stop, list, message, show, answer, interrupt or take over sessions, or to decide, rotate or offer a fresh one (`launch` accepts an optional `effort`: a Claude level, or one the Codex model lists), and (with `--usage`) the existing `quota` action to read the last known usage stats. The web UI posts `flow_rotate`, `flow_rotate_request`, `flow_judge` and `flow_offer_dismiss` through `/action`; with the CLI's `flow_next` and `flow_offer` these are the six session-flow actions.

The web container gets the socket through a bind mount in `docker-compose.yml` (`${SESSIONEER_AGENT_SOCKET_HOST:-/run/user/1000/sessioneer-agent.sock}` to `/run/sessioneer-agent.sock`, with `SESSIONEER_AGENT_SOCKET` pointing at the container path). The socket is host-local:

1. Only one Sessioneer container can talk to a host's agent, and the container and agent must be on the same machine. There is no network layer.
2. The mount is of the socket **file**. If the socket unit is stopped and started, systemd creates a new file, and a container that is already running keeps the old, dead one until it is restarted.

### When the container cannot reach the agent

```bash
systemctl --user status sessioneer-agent.socket           # is it listening?
stat -c %i /run/user/$(id -u)/sessioneer-agent.sock       # host inode
docker exec sessioneer-app stat -c %i /run/sessioneer-agent.sock   # container inode
```

- Different inodes: the container holds a stale socket. Run `docker restart sessioneer-app`.
- The socket unit is inactive: `systemctl --user restart sessioneer-agent.socket`, then the container restart above.
- Unit files missing or unlinked (for example after moving dotfiles or systemd files around): restore them, then `systemctl --user daemon-reload` and start the socket.
- `systemctl --user list-units --state=failed` shows `sessioneer-agent@...` instances: each is one request whose client hung up before the reply was written (exit 255, a broken pipe in `agent.php`). One-off ones are harmless; a steady stream means something is connecting and closing without sending a request. Clear them with `systemctl --user reset-failed 'sessioneer-agent@*'`.

## Claude headless manager socket

Headless Claude sessions add a second, separate socket. The persistent `sessioneer-claude-headless-manager.service` listens on `/run/user/<uid>/sessioneer-claude-headless.sock` (override with `CLAUDE_HEADLESS_SOCKET`). Only the host agent talks to it, never the web container, so this socket is not bind-mounted anywhere.

The protocol is one request and one reply per connection, newline-delimited JSON: `{"method": "sessioneer/sendInput", "params": {...}}` answered by `{"ok": true|false, ...}`. Methods: `spawn`, `stop`, `sendInput`, `interrupt`, `pendingPrompt`, `answerPrompt`, `setMode`, `setModel`, `setEffort`, `status`, `list`, `health`, all under the `sessioneer/` prefix. Every request re-validates its session against the sidecar store, and a prompt answer must name the request id of the prompt that is pending right now.

`sessioneer/setEffort` accepts `session` and an `effort` string (`low`, `medium`, `high`, `xhigh`, `max`, or empty to clear the override). A live child receives session-scoped `apply_flag_settings`; only a successful acknowledgement persists the choice. A dormant session saves it without spawning. `sessioneer/status` with `include_effort: true` adds `current_effort`, `effort_available` and `effort_message`, using the live CLI's `get_settings.applied.effort`. Private effective settings and source paths never leave the manager. Ordinary status probes remain immediate and unchanged. The web's CSRF-guarded `POST /session_effort.php` reaches the host-agent `set_effort` action through the runtime interface.

If the manager is not running, the host agent returns a handled "Cannot reach Claude headless manager" message and tmux sessions are unaffected. The client retries only the connection itself, never a request whose bytes were already written, and read-only probes (the process listing, the health box) do not retry at all, so an absent manager costs nothing. The test suite sets `SOCKET_CLIENT_FAIL_FAST_IF_ABSENT=1` (tests/.env.testing) so a socket path that does not exist fails at once instead of retrying; leave it unset in production. Check it with `systemctl --user status sessioneer-claude-headless-manager.service`. The service loads its code once: restart it after editing it (that stops every headless process; sessions resume on their next message and any open prompt is lost).

## Other services

The Codex bridge listens on `CODEX_BRIDGE_SOCKET` (default `/run/user/<uid>/sessioneer-codex-bridge.sock`) with the same one-request, one-reply JSON shape as the Claude manager. OpenCode is reached over HTTP at `OPENCODE_SERVE_URL` (default `http://127.0.0.1:8889`), not a socket; it needs HTTP Basic auth (`opencode` plus the password in `~/.config/opencode/service.json`, overridable with `OPENCODE_PASSWORD`). Ollama is plain HTTP too, at `OLLAMA_URL` (default `http://127.0.0.1:11434`) with no auth at all - which is why it must stay on loopback.

## Quick Prompt actions

`quick_prompt_start` accepts `input` (the validated HTTP JSON schema) and `key` (a SHA-256 idempotency identifier). Host project/default/model restrictions are revalidated here. It creates through existing RuntimeProvider implementations and delivers the first prompt; it returns a fixed public error or `type: session`, `status`, `session_id`, and internal `request_id` / native Codex `turn_id`. `quick_prompt_status` accepts `session_id`, `request_id`, and Codex `turn_id`; only tracked Quick Prompt sessions can be inspected. It reports terminal completion (`completed`, bounded `text`, `has_tools`) from the Claude manager's result snapshot or Codex's completed native turn. `quick_prompt_dispose` accepts `session_id`, `request_id` and the final `response`; for a tracked session that is idle (and only then) it stops and archives it and stores `response` as the idempotent result, unless `QUICK_PROMPT_ARCHIVE_ANSWERS=0`. Failed turns and undeliverable prompts are archived by the start/status actions themselves. No action waits for the agent to finish or approves operations. See [quick-prompt.md](quick-prompt.md).

## History search action

`history_search` is read-only: it never reads a transcript and writes to neither the history nor the ledger database. Request: `q` (required, trimmed, at most 200 characters, at most 10 whitespace-separated terms that must all match literally and case-insensitively), optional `agent`, `workdir` (exact, taken from the conversation's ledger row), `task_id` (>= 1, ledger row), `since` and `until` (unix seconds, inclusive, compared with the entry's time), `limit` (1 to 100, default 20). A wrong type or range returns `{ok: false, message}` naming the key. Reply: `{ok: true, matches, truncated}`, newest first (entries with no time last). A match is `agent`, `conversation_id`, `entry_id`, `role`, `kind`, `tool_name`, `at`, `snippet` (about 200 characters around the first matching term, redacted again, control characters replaced by spaces, `...` on a cut side) and the ledger's `session_name`, `title`, `workdir`, `task_id` (null with no ledger row) and `archived`. With FTS5 each term is a quoted phrase that narrows the candidates; a LIKE test on every term always runs as well, so the reply is the same without FTS5. The MCP connector does not expose it.

## Loose ends action

`loose_ends` is read-only: it joins the launch ledger with Dibs (`SESSIONEER_STEP_CMD`) and the wake queue at read time and writes nothing. Request: optional `days` (integer 1 to 365, default 14; anything else returns `{ok: false, message}` naming `days`). Reply: `{ok: true, days, since, dibs, wakes, items}`, where `dibs` is `ok`, `off` (command unset) or `failed` (a read failed or printed the wrong shape) and `wakes` is `ok` or `failed`. Each item has `case` (`unfinished_on_open_plan`, `no_task`, `waiting_without_wake`, `handoff_not_started`, `continue_without_launch`, in that order, newest first within a case), `detail`, `agent`, `conversation_id`, `session_name`, `title`, `workdir`, `archived`, `last_seen_at`, `end_state`, `status_line`, `task_id`, `plan_id`, `comment_id`, `handoff_at` and `receiver`, null where they do not apply (a handoff item has no conversation; its `title` is the plan's). The cases are described in [cli.md](cli.md#loose-ends). The MCP connector does not expose it.

## Attention actions

`attention` takes no parameters and returns `{ok, generated_at, count, plans, loose_ends, stale_items, sources, messages, cache}`. It joins cached project plans with the ledger, live task bindings, claims, pending wakes, stall marks and loose ends. Each plan has its id, title, project, state, reason, next step, owner, progress, NEXT line, handoff, stall mark, attached loose ends and `can_continue`. Finished and unreadable plans take precedence, then live sessions, claims, wakes, a NEXT line naming Andres and the newest ledger state. Otherwise the plan is stalled. A waiting line mentioning push, merge or PR becomes ready to merge. The count includes stalled, waiting and ready-to-merge plans; unattached loose ends remain separate. Failed sources are named in `sources` and `messages` without hiding healthy results.

`attention_count` returns `{ok: true, count: int|null, stale}` from the attention cache only. A cold cache returns null and schedules a refresh; an expired cache returns its old count and schedules one. The badge never computes Dibs data inline. `attention` builds on a cold cache and otherwise serves a cached copy, refreshing in the background after `PROJECT_STATUS_CACHE_TTL_SECONDS`. The same detached worker refreshes project status first, then attention.

`attention_continue` accepts only `plan_id` (a positive Dibs id, integer or digit string). With `SESSIONEER_STEP_CMD` unset it refuses. Under a per-plan lock it rereads the open plan, refuses an existing session on the plan or any child, then searches at most ten open children for an open step with no open blocker. It checks the Claude personal quota against the park threshold and resolves an existing absolute workdir from the step's newest State checkpoint, else the newest plan comment naming a workdir. It launches through the resume packet service with that step's model and effort. Step selection has a 20-second budget with a three-second cap per Dibs read; the resume packet reread also has a three-second cap. The external timeout command allows five seconds to kill an unresponsive process. Success returns the launch reply plus `step_id` and makes the attention cache stale; refusals return `{ok: false, message}` without starting anything. The MCP connector does not expose these actions.

## Project status actions

Two read-only actions feed the Project status page. They never write to Dibs, git or a session.

`project_status` takes no parameters and returns `{ok: true, generated_at, projects, stale_items, cache: {hit, stale}}`: one card per mapped project (`host-agent/config/projects.php`, see `ProjectMap`), then one unmapped card for every other Dibs group that holds a task (found with the unfiltered `SESSIONEER_PROJECTS_CMD` list), and the cross-project stale list. A card carries `key`, `label`, `area`, `group`, `mapped`, `degraded`, `message`, `counts` (`done`, `in_progress`, `planned`, `bugs`, `requests`; a count that cannot be read is `null`, never a guess), `plan` and `next_up` (null without `SESSIONEER_PROJECTS_SHOW_CMD`), `inflight` (claimed open tasks with their `session` and `dropped` flag), `bugs`, `requests`, and `repos` (git facts per mapped repo, `null` for an unmapped card). A plan, summary, claim-join or git failure marks only its own card `degraded` with a `message`. A Dibs list that cannot be read fails the whole page (`{ok: false, message}`), because a partial count would pass for a real one; with the group list itself unavailable, a group that fails only degrades its own card, and the page fails when no card could be read at all. A failed page is never cached and never replaces a good cached one.

Each card also carries `plans`: at most ten open plan-labelled tasks with no plan ancestor, newest id first. An entry has `plan_id`, `title`, `read`, `total`, `open`, `closed`, `next_up`, `next_line` and `step_ids`. Progress, next up and the NEXT line are null when the plan cannot be read; child ids then come from group rows. The NEXT line comes from the newest trusted Handoff comment, else the last NEXT line of the body. The existing `plan` and `next_up` keys retain their meaning.

The assembled page is cached in the `project_status_cache` table of `sessions.sqlite` ([state](state.md)). A request inside `PROJECT_STATUS_CACHE_TTL_SECONDS` (default 60) is answered from it; an older copy is returned at once with `cache.stale: true` while a detached `host-agent/project_status_refresh.php` recomputes it (one at a time, guarded by an exclusive lock file in `CACHE_DIR`). Only a cold cache computes inline.

`project_timeline` takes `project` (a mapped project key) and returns `{ok: true, project, days, degraded}`: seven UTC day buckets, today last, each `{date, completions, commits, sessions}` merging Dibs tasks closed that day, commits across the project's repos and worktrees (de-duplicated by SHA), and sessions whose last status change fell on it. `degraded` maps a source (`completions`, `commits`, `sessions`) to its failure message; that source's lists stay empty. An unknown, empty or non-string `project` returns `{ok: false, message: "Unknown project"}`.

Tests: `tests/test_project_status_service.php` and `tests/test_project_status_actions.php`.

## History retention actions

- `retention_list`: returns `{ok, days, dibs, conversations, cleaned}`. `dibs` is
  `ok`, `off` or `failed`. Conversations carry agent, conversation_id, session_name,
  title, workdir, task_id, archived_at, last_seen_at, pinned, status, eligible_at,
  task_state, parent_state, valid approved_at (else null), entries and snapshots.
  Status is `pinned`, `eligible`, `waiting`, `needs_approval` or `unknown`; cleaned
  contains the newest 50 tombstones with reason, counts and timestamp.
- `retention_approve`: `{agent, conversation_id}`; revalidates current task state,
  archive, pin and history; returns `{ok: true, approved_at}`.
- `retention_revoke`: same identity; returns `{ok: true, revoked}`.
- `retention_pin`: same identity plus a real boolean `pinned`; returns `{ok: true, pinned}`.

Writes reject invalid identities or missing ledger rows with `{ok: false, message}`.
Agent names match `[a-z][a-z0-9_-]{0,31}`; conversation ids match
`[A-Za-z0-9_-]{1,128}`. Approval requires `needs_approval`; pins prevent approval.
Every list/request reads current Dibs state, deduplicating task reads in that request.
The normal socket timeout is 30 seconds; at about 0.3 seconds per distinct task,
roughly 100 tasks fit, fewer with a slower configured command. Large lists may time
out; no cleanup is performed by listing. No MCP tool exposes these actions.
