# `sessioneer` command line

`bin/sessioneer` starts, resumes, takes over, shows, answers and stops Sessioneer sessions from a shell, so a script, a subagent or a running session can spawn a continuation and drive it to the end, and you can still watch and answer it in the dashboard like any other session. It is host-side only: it talks to the host agent's socket (`$XDG_RUNTIME_DIR/sessioneer-agent.sock`, or `SESSIONEER_AGENT_SOCKET`), so access is whatever that socket's permissions allow: any process running as the same user (or in the socket's group) can launch sessions. No login, no token.

```bash
# a new headless Claude session with a first prompt
sessioneer --workdir ~/www/some/project --model sonnet --mode plan "Review the failing test and propose a fix"

# continue a conversation (reuses the live session if there is one)
sessioneer --resume <claude-conversation-id> "Now apply the fix"

# run to completion: block until the session is idle, print its final message
sessioneer --wait --timeout 600 --workdir ~/www/some/project "Summarise the open TODOs"

# last known usage stats for every agent and Claude account, as JSON
sessioneer --usage

# when do the quota windows reset, and wake a session a minute after the personal one does
sessioneer --resets
sessioneer --schedule-reset claude:personal --approve --wake cc-20260101-1200

# what should this session do about its context and quota? (reads state, never acts)
sessioneer --next

# every tracked session, one line each
sessioneer --next --all

# keep an idle session from being reaped by the 12h cleanup
sessioneer --pin --session cc-20260101-1200

# start a fresh session from a Dibs handoff or plan; the source keeps running
sessioneer --rotate --handoff 4486
sessioneer --rotate --plan 1762 --agent codex --profile work

# offer that rotation to the dashboard, or withdraw it
sessioneer --offer --handoff 4486
sessioneer --offer --clear

# prompt from stdin, full reply as JSON
echo "Summarise the open TODOs" | sessioneer --json -

# a session is blocked on a prompt: read it, answer it
sessioneer --show claude-headless-20261103-101500
sessioneer --answer claude-headless-20261103-101500 --option 1 --expect Yes

# tag a launch, or filter the live list by tag
sessioneer --tag 'project sessioneer,reviewer' --workdir ~/www/sessioneer "Review the change"
sessioneer --list --tag reviewer

# edit the current tracked session's tags
sessioneer --tag-add 'closer,docs'

# a Claude running in a terminal Sessioneer did not start: list it, take it over
sessioneer --bare
sessioneer --take-over 12345

# step away for two hours, then read what happened
sessioneer --away --for 2h "at the dentist, only urgent questions"
sessioneer --back
sessioneer --digest --since 09:00
```

| Option | Meaning |
|---|---|
| `PROMPT` / `-` | The message to deliver; `-` reads stdin. Required for a new session, optional with `--resume`. |
| `--agent NAME` | Agent to launch: `claude` (default), `codex`, `ollama` or `opencode`; see "Codex", "Ollama" and "OpenCode" below. |
| `--resume ID` | Existing conversation id. |
| `--workdir DIR` | Working directory. Default for a new session: the current directory. With `--resume`: the directory recorded in the transcript (for OpenCode, the directory the serve records when the id is already there). |
| `--model NAME` | Model for a new session, and for Claude also for a resumed one. Claude takes a family (`sonnet`, `opus`, `haiku`, `fable`), `default` or a full id such as `claude-opus-5-5`, each family or id optionally ending in `[1m]`; any other value is refused. The model is kept when the process respawns after going dormant. A resume without `--model` starts on the model the conversation last ran on. A Claude session that is already tracked refuses a `--model` that differs from its own. Required for `--agent ollama`, which has no default: it must be one the configured Ollama server has pulled. For `--agent opencode` it is `provider/model` (for example `opencode-go/gpt-6.1`); without it the serve's default model is kept. |
| `--effort LEVEL` | Reasoning level for a new or resumed session, so a launch names agent, model and effort together. Claude: `low`, `medium`, `high`, `xhigh` or `max` (`claude --effort`, fixed when the process starts and re-applied whenever the session respawns after going dormant; the CLI itself rejects a level the model does not support). Codex: a level the chosen model lists (the default model when `--model` is absent), set on the thread with `thread/settings/update` before the prompt, so it also retunes a Codex thread you reuse or resume. An unknown level, a model without it, or a Claude session that is already tracked (its effort cannot change) is refused. Not offered for `--agent ollama` or `--agent opencode`, and refused with `--kill`, `--list` and `--peers`. |
| `--tag LIST` | Add tags to a new, reused or resumed launch. Repeatable; each value may contain comma-separated tags. With `--rotate`, tags go to the receiver launch. With `--list`, `--peers` or `--spawned`, filter to sessions carrying every requested tag. These uses are mutually exclusive; any other action is refused. |
| `--tag-add LIST` | Add tags to a tracked session. |
| `--tag-remove LIST` | Remove tags from a tracked session; removing one that is absent is allowed. |
| `--tag-set LIST\|none` | Replace a tracked session's tags. `none` clears them. |
| `--mode MODE` | Permission mode for a new session (for example `plan`). Not validated by the CLI: for Claude, a value that isn't a known permission mode (`manual`, `accept edits`, `plan`, `auto` or `dontAsk`) is ignored and the session starts in the default mode; for Codex, only `plan` and `full` are accepted (see "Codex" below). `dontAsk` (Claude `--permission-mode dontAsk`) denies every tool call that `--allowed-tools` or the user's settings have not pre-approved, so an unattended session never blocks on a prompt. It can only be chosen at launch: it is not in the dashboard's mode switcher. Not offered for `--agent ollama` or `--agent opencode`. |
| `--profile NAME` | Claude account profile (see `host-agent/config/agents.php`). Without it, the session runs under the profile whose `config_dir` matches the caller's `CLAUDE_CONFIG_DIR`, so a session started from a work-account shell stays on that account; no `CLAUDE_CONFIG_DIR` means the default account (the launched session runs with the variable unset, whatever the manager inherited), and a dir that matches no profile is refused. |
| `--task ID` | Bind a new or resumed Claude session to a Dibs local id (1–10 digits, no leading zero). The child receives `SESSIONEER_TASK`; dormant respawns keep it. An already tracked conversation accepts the same binding or no `--task`, but refuses a new or different binding. Other agents, non-launch actions and flow commands refuse this option. Archiving removes the binding; pass it again when resuming an archived conversation. Rotation does not carry it. |
| `--no-task REASON` | Record why a new or resumed session has no Dibs task or plan (1 to 200 characters of valid UTF-8, no control or format characters). Accepted for every agent and stored on the sidecar and the ledger row (`--ledger TARGET` prints `No task:`). Refused with `--task`, and with the same non-launch actions `--task` refuses. A new Claude session launched with neither `--task` nor `--no-task` prints `sessioneer: warning: No Dibs task or plan is bound to this session: give a task id (--task) or a reason for having none (--no-task).` on stderr; with `--json` and no `--wait` the text is the reply's `warning` key instead, and the `--wait --json` envelope does not change. Resumes, reused sessions, other agents, dashboard reviewers and Quick Prompt never warn. |
| `--task-tools` | Enable the task tools in a new session. Claude only; not offered for `--agent ollama` or `--agent opencode`. |
| `--no-tools` | Start a new session with no tools at all: no built-in tools (`--tools ""`) and no MCP servers (`--strict-mcp-config`), so it can only answer in text. The setting is remembered, so the session stays tool-less when it is resumed after going dormant. Only for a new session: refused with `--resume`, `--kill`, `--send`, `--list` or `--peers`, and not combinable with `--task-tools`. Claude only; not offered for `--agent ollama` or `--agent opencode`. |
| `--allowed-tools LIST` | Claude only, new session only. Comma separated tool rules to pre-approve, passed as one argument to `claude --allowedTools` (additive to the user's settings; `--task-tools` joins the same list), for example `"WebFetch,Bash(bun run .agents/skills/*),Write(job_scraper/**)"`. The list is validated on the host agent: letters, digits, spaces and `, ( ) * . _ / : @ ~ = + # % ! ? [ ] -` only, no leading `-`, at most 2000 characters; quotes, backticks, `$`, `;`, `|`, `&`, backslash and newlines are refused. Remembered, so a dormant respawn re-applies it. Refused with `--resume`, `--kill`, `--send`, `--list`, `--peers` and `--no-tools`, and for `--agent codex`, `ollama` and `opencode`. |
| `--disallowed-tools LIST` | Same as `--allowed-tools` but passed to `claude --disallowedTools`: the rules are always denied. Same validation and restrictions. |
| `--kill TARGET` | Stop a session, by session name or conversation id. Its conversation stays resumable (it moves to the archived list). A working or blocked session is refused, and so is one whose status cannot be read (a tmux session that does not answer, or `opencode serve` being down); `--force` skips the status check and stops it anyway. The agent is taken from the session itself, so `--agent` is only needed for an untracked OpenCode `ses_*` id. A tmux (`cc-*`, `ag-*`, ...) session is stopped too. For OpenCode the serve session is interrupted, then deleted, and the conversation stays in `opencode.db` so the id can be resumed again. A terminal process Sessioneer did not start is not killed here: `--take-over` it. An unfinished session is refused by the [archive guard](#archive-guard) unless `--force-archive REASON` is given. |
| `--force` | With `--kill`, stop a working, blocked or unreadable session anyway (its in-flight work is lost, and the status is not even read). It does not skip the [archive guard](#archive-guard). |
| `--force-archive REASON` | With `--kill`, archive a session the [archive guard](#archive-guard) refuses. REASON is 1 to 200 characters of valid UTF-8 with no control or format characters, and the host stores it trimmed on the ledger row with the time (`force_archive_reason`, `force_archived_at`); `--ledger TARGET` prints `Archived over the guard: <reason>`. A working or blocked session still needs `--force` as well. Refused inside a tracked session (see [archive guard](#archive-guard)), with any action but `--kill` ("--force-archive only applies to --kill") and with a blank reason ("--force-archive needs a reason of 1 to 200 characters"). |
| `--pin` | Pin a session, so the two automatic reapers leave it alone: **Kill inactive** (sessions idle past `CLEANUP_THRESHOLD_SECONDS`) skips it, and the rotation reaper leaves a pinned source alone instead of archiving it. A manual `--kill`, **Kill session** or **Archive session** still acts on it, and that removes the pin with the row. The target is `--session TARGET` (name or conversation id), or the calling session when the flag is used inside one; prints `pinned NAME`. With `--json`, prints the host reply. Cannot be combined with any other action. |
| `--unpin` | Remove a pin; same target rules and output (`unpinned NAME`). The next reap pass continues where it left off. |
| `--set-name NAME` | The dashboard name for a session, the same one the Rename button sets. With a launch or resume (`--workdir DIR`, or `--resume ID`) it names the session that call starts or reuses, so it works for new and existing sessions alike. With `--session TARGET` it renames that session instead. A blank name is refused, and so is one over 120 characters. The name is applied after the launch, so a refused launch is not renamed. |
| `--session TARGET` | With `--set-name` and no prompt, rename this tracked session, by name or conversation id, without sending it anything. Refused with a prompt, `--resume`, or any other action. Only sessions Sessioneer tracks can be renamed this way: an archived conversation has no row to name, so `--resume ID --set-name NAME` brings it back first. |
| `--list` | List headless sessions as tab-separated name, status, conversation id, directory, tags (comma-separated, empty when none), and task id (`-` when unbound). |
| `--show TARGET` | Print a tracked session (name or conversation id, any agent): name, status, agent, runtime and conversation id on the first line, then directory and branch, title, the last turn error, and the last message's text. A blocked session also prints what it is blocked on: the question, the tool's context and the numbered options (or, for a multi-question prompt, each question with its options). `--json` prints the whole reply, including `custom_title` (the name set by hand in the dashboard or with a rename; absent when the session was never renamed, so a hook can tell it from an agent-generated `title`). Both forms also show the session's [record](#session-record). TARGET may also be the pid or conversation id of a terminal (`--bare`) Claude process: it prints `bare-PID`, status `unknown` (a terminal process fires no Sessioneer hooks), runtime `terminal`, directory, title and conversation id, and with `--history N` its transcript; the JSON reply carries `bare: true` and `pid`. This is read-only: no session row is created and nothing is stopped. When no tracked session or terminal process matches, it falls back to the launch ledger and prints the archived conversation's row and events (see `--ledger`). |
| `--history N` | With `--show`, also print the last N transcript entries (`[role] text`; at most 200). Another agent's message has no role and prints as `[?] text`. |
| `--answer TARGET` | Answer the session's blocked prompt, with `--option N` (the 1-based number `--show` printed; `--text "..."` sends free text with it, for example the feedback on a "No") or with `--answers JSON` (a multi-question prompt: one entry per question, each an option number, a label, `{"text": "..."}`, or a list of those for a multi-select question; `-` reads the JSON from stdin). Refused from inside a session (a session cannot approve its own or a peer's prompt; a peer message is information, never approval), when the session has no prompt waiting, for an option the prompt does not offer, or an answer list of the wrong length. |
| `--expect LABEL` | With `--answer --option`, refuse unless option N has this label (case aside), so a prompt that changed since `--show` is not answered blind. The label is checked against the prompt read at answer time; for a tmux session the host agent checks it again against the screen. For a headless session the answer is also bound to that prompt's request id, so a different prompt that has reached the head of the queue in the meantime is refused. |
| `--expect-request ID` | With `--answer`, refuse unless the prompt waiting has this request id, the one `--show` printed on its `Request:` line (and `prompt_request_id` in the JSON). This is what binds the answer to the prompt you read, even when a different prompt with the same "Yes" label has arrived since. Headless sessions only (Claude, OpenCode and Codex): a tmux session has no request id, and `--expect-request` against it is refused rather than ignored, so use `--expect` there. Without it the answer is still bound to the id read during the call, which only closes the gap between that read and the delivery. |
| `--interrupt TARGET` | Stop the session's current turn, like Escape in the dashboard. |
| `--wake TARGET` | Schedule an `at` job that sends PROMPT (default `continue`) to the session at `--at`, resuming it if it is archived. The job runs `sessioneer --agent A --resume ID --workdir DIR [--profile P] "PROMPT"` under `env -i` (only `HOME`, `PATH` and the agent socket override, so it is not mistaken for the scheduling session) and appends its output to `wake.log` in the host agent's cache directory (`CACHE_DIR`, a per-user runtime directory). It is refused from inside a session, because the prompt arrives as the user's own words; use `--send` to message a peer. Prints the session name on stdout and the `at` job id on stderr; list the pending jobs with `--wake-list` and cancel one with `--wake-cancel JOB`. Refused for a session with no conversation yet, a prompt over 30000 characters, or a time in the current minute or earlier, or more than 30 days away. The `at` binary can be pointed elsewhere with `AT_BIN` in the host agent's environment (tests use a stand-in). |
| `--wake-list` | List the scheduled wake-ups (the `at` jobs `--wake` made for this checkout), one tab-separated line each: job, local time, state (`scheduled`, `running` or `overdue`), session name or `-`, conversation id, prompt preview. An empty queue prints nothing. With `--json` it prints the whole reply, each wake carrying its full `prompt`, `agent_label` and `model` (null when unknown). |
| `--wake-cancel JOB` | Cancel a scheduled wake-up by its job number from `--wake-list`. Prints the session name on stdout and the message on stderr; a job that is not a Sessioneer wake-up, is already running or no longer exists is refused with exit 1. A session must ask the user (with the ask-user tool) before cancelling a wake-up the user did not request. |
| `--at TIME` | With `--wake`: when to send. Anything PHP's `strtotime` reads, in the machine's time zone: `18:30`, `tomorrow 09:00`, `+2 hours`, `2026-12-01 08:00`. |
| `--bare` | List Claude processes running in a terminal Sessioneer did not start, as tab-separated pid, conversation id, directory and title (`-` where unknown). |
| `--take-over TARGET` | Stop a terminal Claude (a pid from `--bare`, or the conversation id it runs) and continue its conversation as a headless session; prints the new session name. When the process cannot be matched to a conversation for certain, nothing is stopped: the candidate conversations are printed (id and title) with a suggestion, it exits 1, and `--resume ID` names the right one. `--resume ID` is refused unless the process is not matched for certain and ID is one of those candidates; a process whose conversation is known is only taken over for that conversation. |
| `--send TARGET` | Deliver the prompt to another session (name or conversation id) from inside a session. The host agent prepends `[sessioneer peer: <name> · <workdir> · <branch>]` from its own records of the sender, so the message body cannot set it. A blocked peer accepts it and sees it when it resumes. A message to a busy headless Claude session is marked as not coming from the user ([Peer messaging](#peer-messaging)). Refused outside a session, for an unknown target, a blank message, or a message to yourself. |
| `--as-user` | With `--send`, from a shell outside any session: deliver the message as the user's own, with no peer stamp, to any tracked session (any agent). Refused inside a session, so a peer cannot pass as the user. |
| `--whoami` | Print this session's own name (`SESSIONEER_SELF`, or `CODEX_THREAD_ID` inside Codex); exits 1 outside a session. With `--json`, print `{name, conversation_id, tags}` from the host agent. |
| `--waiting-on LIST` | Replace the list of sessions the calling session is waiting on: up to 8 comma separated names of tracked sessions (letters, digits, dot, dash, underscore), no duplicates, never itself; `none` clears it. With `--session TARGET` it sets TARGET's list instead (no calling session needed). Prints `waiting on: a, b` or `waiting on: none`; with `--json` the host reply (`ok`, `waiting_on` or `message`). Refused locally (exit 1, nothing sent) for bad names, duplicates, more than 8, a self target, a prompt or any other action option; the host refuses an unknown session and stores nothing then. Waiting is separate from launch ancestry and is never inferred from it. |
| `--spawned` | List the sessions the calling session launched: direct children only, never grandchildren, peers or the caller itself. Each entry carries the usual detail plus `spawned_by`, the parent's `agent`, `profile`, `agent_session_id` and `name`. The caller comes from `SESSIONEER_SELF` or `CODEX_THREAD_ID` and must be a tracked session; with no caller, or one that cannot be resolved, the request is refused. Takes no prompt. |
| `--reap` | Archive the calling session's own spawned sessions that are idle and hold no claim, and print one result per direct child (`archived`, `reason`). It fails closed: a child is kept when its stored or live status is working, blocked or unknown, when `SESSIONEER_CLAIMS_CMD` is unset or returns anything but an empty claims list, or when the child's identity or owner changed during the check. Status, claims and owner are checked twice, the second time immediately before the archive, and `--force` is refused. `SESSIONEER_CLAIMS_CMD` is run with the child's conversation id as its one argument. A child the [archive guard](#archive-guard) refuses is kept, with the guard's message as its `reason`; `--reap` has no override. |
| `--dropped` | List Dibs tasks that were started and left: the claim lapsed unreleased or was released as abandoned, and no tracked session or live claim holds the conversation now. Read-only: it never launches, wakes or claims anything. Each item shows the task id, title, `how` (`lapsed` or `abandoned`), last seen, workdir, git facts (`branch`, dirty and unpushed counts; `git: none` outside a git work tree) and a suggested `sessioneer --agent A --resume ID --workdir DIR '...'` line to run yourself. Takes no prompt and combines only with `--json`, which prints the host reply (`items`, `skipped`). Skipped tasks (`skipped`, counted on stderr) are those whose claim name carries no conversation id, whose conversation a tracked session still has (`live session`), or that `SESSIONEER_CLAIMS_CMD` reports as held (`claim held`). It fails closed: with `SESSIONEER_DROPPED_CMD` or (when there is anything to check) `SESSIONEER_CLAIMS_CMD` unset, either command failing, timing out or printing the wrong shape, or the tracked-session table unreadable, it prints `sessioneer: <message>` and exits 1 with no list. See [Dropped work](#dropped-work). |
| `--ledger [TARGET]` | Read the launch ledger, which keeps one row per conversation after it is killed, archived, reaped or the host reboots. Read-only. Without TARGET it lists rows newest first (`ledger_list`), one tab-separated line each: conversation id, agent, `archived` or `live`, task id or `-`, session name or `-`, workdir or `-`, title or `-`; `No ledger rows.` when empty. Filters: `--task N`, `--workdir DIR` (exact), `--since TIME` (read like `--digest --since`, rows last seen at or after it), `--agent A`, and `--archived` or `--live` (not together); the list holds at most 100 rows. With TARGET (a conversation id, else a session name; with `--agent A` to pick one when agents share a conversation id) it prints that row (`ledger_show`): session, workdir, task, launcher, first and last seen, archived time and end reason, end state, tags, previous conversation, then `Events:` with each recorded goal, task, state and now line and its time, then `Results:` (`Results: -` when none were extracted): `Final:` the last reply (500 characters), `Commits:` (sha and subject), `PRs:`, `Tests:` (`ok`, `FAIL` or `?` before the command) and `Dibs:` (`comment`, `complete` or `release` with `#id`), each `-` when empty. Filters other than `--agent` cannot be combined with a TARGET. `--json` prints the host reply (`rows`, or `row`, `events` and `results`). Takes no other option. Nothing here writes to the ledger. See [state.md](state.md#ledgersqlite). |
| `--history-search QUERY` | Search the imported history (`history_search`). Read-only. QUERY is 1 to 10 whitespace-separated terms, at most 200 characters; every term must appear in the entry, matched as literal text (quotes, `*`, `-`, `:`, `OR` and `NEAR` carry no search syntax), case-insensitively. Filters: `--agent A`, `--workdir DIR` and `--task N` (both read from the conversation's ledger row; a conversation with no ledger row never matches them), `--since TIME` and `--until TIME` (both read like `--digest --since`, inclusive; an entry with no time never matches a date filter) and `--limit N` (1 to 100, default 20). Output is one tab-separated line per match, newest first: conversation id, agent, `archived` or `live`, time (`Y-m-d H:i`), role, task id or `-`, snippet (about 200 characters of the stored, redacted text, control characters removed); `No history matches.` when empty, and a note on stderr when more matches exist than the limit. `--json` prints the host reply (`matches`, `truncated`). A refusal prints `sessioneer: <message>` and exits 1. Takes no other option. Nothing here writes to the history or the ledger. |
| `--loose-ends` | List work that stopped without a next owner (`loose_ends`): the launch ledger joined with Dibs and the wake queue at read time. Read-only. `--days N` (1 to 365, default 14) sets the window of ledger rows (last seen within it) that are checked. One tab-separated line per item, grouped by case: case, conversation id (or `plan <id>`), agent or `-`, `archived`, `live` or `-`, task id or `-`, title (else session name) or `-`, detail; `No loose ends.` when none. A note on stderr says when Dibs is not configured or a Dibs read failed (the unfinished-plan and handoff checks are skipped or incomplete) and when the wake queue could not be read (waiting sessions are not checked). `--json` prints the host reply. A refusal prints `sessioneer: <message>` and exits 1. Takes no prompt and no other option. See [Loose ends](#loose-ends). |
| `--resume-packet ID` | Print the one prompt that picks up the dropped Dibs task `ID`: the opening `Continue from the handoff in Dibs task ID. <title>`, the step contract (done when, evidence, files likely; the task body when the task is not a plan step), the newest comment with a `State:` line (the checkpoint), live git facts from its `workdir`, the session that left the step when known, and an instruction to verify model and effort and claim the step with `--task ID`. Capped at 8000 characters (the checkpoint tail is cut first), control characters removed. Read-only and takes no prompt; combines only with `--json` (the host reply) and `--launch`. It fails closed: with `SESSIONEER_STEP_CMD` unset, failing or timing out, printing the wrong shape, or the task not `OPEN`, it prints `sessioneer: <message>` and exits 1. See [Resume packet](#resume-packet). |
| `--launch` | With `--resume-packet` only: start a headless Claude session bound to the step (`task_id`) with the packet as its first prompt, in the checkpoint's `workdir` unless `--workdir` is given. `--model`, `--effort`, `--profile`, `--mode` and `--workdir` apply only with it (`--mode` is the starting mode); every other option is refused, and nothing starts without it. Prints the new session name, or the host reply with `--json`. |
| `--adopt ID` | Start a manager session for Dibs plan `ID`. The prompt is the plan prompt (`Continue Dibs plan ID. ...`), a board with one line per child step (`done`, `live`, `lapsed`, `blocked` or `unclaimed`, with the worker session when a claim maps to one) and the manager rules (Contract and State checkpoint per step, one worker per step through `sessioneer --task`, lapsed steps resumed with `--resume-packet --launch`, no code beyond small edits, questions through the question tool, no push, PR or merge without approval). The session is a headless Claude session bound to the plan (`task_id`) and tagged `orchestrator` and `project <name>`. Takes no prompt; combines with `--dry-run`, `--force`, `--json`, `--model`, `--effort`, `--profile`, `--mode` and `--workdir`. It fails closed: any of the four Dibs commands unset, failing or printing the wrong shape, a plan that is not `OPEN`, has no children or has more than 40 open children, or a plan with a live claim (unless `--force`) prints `sessioneer: <message>` and exits 1. See [Adopt a plan](#adopt-a-plan). |
| `--peers` | List the other live sessions in this session's git repository (worktrees included) as tab-separated name, status, branch, directory and tags (the last column is comma-separated and empty when there are no tags). |
| `--usage` | Print the last known usage (quota) stats as JSON and exit 0: `agents`, one entry per agent (`claude`, `antigravity`, `opencode`, `codex`), each with a `label` and a `profiles` map. Claude's configured accounts are the profiles (the default account keyed `personal`); an agent with one account has a single `default` profile. Each profile has `ok`, `quota`, `fetched_at` (unix time, or null) and `message` (why there is no data yet); there is no quota above the profiles, so read `agents.claude.profiles.work.quota`. Read-only: it returns what the dashboard footer shows and never refreshes anything. Exits 1 if the host agent is unreachable. |
| `--resets` | List each agent profile's stored quota reset time as tab-separated agent, profile and local time (`unknown` when none is stored ahead). `--json` prints the host's `flow_resets` reply, `{ok, agents:{AGENT:{label, profiles:{PROFILE:{reset_at}}}}}` with a unix `reset_at` or null. Read-only, takes no prompt and no `--approve`, and works inside a session. The stored reset of a profile is the latest `resets_at` among its buckets at 100% or more, else the soonest future one, from the same data as `--usage`. |
| `--schedule-reset AGENT[:PROFILE]` | With `--approve` and exactly one of `--wake TARGET`, `--handoff ID` or `--plan ID`, queue one `at` job one minute after that profile's stored reset (the next whole minute at or after reset plus 60 s) and print its job id and time. `--wake` sends a wake prompt to an existing session or conversation; `--handoff` and `--plan` (digits only) start a fresh session of that agent and profile whose prompt is the handoff or plan continuation prompt `--rotate` builds, in `--workdir DIR` when given. PROFILE may be left out for an agent with one profile. The CLI reads `--resets` first and sends that time as `expected_reset_at`, so a reset that moved by more than 120 seconds is refused as stale; the job time and the repeat check always use the stored reset, not the sent value. Repeating the same agent, profile, context and reset while the job is pending returns that job (looking for a job and creating one happen under one lock, so concurrent identical requests queue a single job) (`Already scheduled`, `existing: true` in `--json`) and queues nothing. Refused before any job exists: no `--approve`, an unknown agent or profile, an unknown or past reset, zero or several contexts, non-digit ids, a wake target that is not found, has no conversation, or runs under another agent or profile than AGENT:PROFILE (the refusal names both), and `atd` not running (`atd_health()`: `at -l` works and `SESSIONEER_ATD_CHECK_CMD`, default `systemctl is-active --quiet atd`, exits 0). The job runs under `env -i` like `--wake`, is listed by `--wake-list` and cancelled only by `--wake-cancel JOB`. Works inside a session. Cannot be combined with another action. |
| `--approve` | With `--schedule-reset`, the explicit approval; without it nothing is queued. An error with any other option. |
| `--auto-wake TARGET` | Keep one automatic reset wake queued for TARGET (a session name or conversation id) while its own account is under quota pressure; see [Automatic reset wakes](#automatic-reset-wakes). Prints one line, or with `--json` the reply (`state` is `scheduled`, `existing`, `moved` or `none`, plus `job` and `at`; `manual: true` when the pending wake is one someone scheduled by hand). It repeats safely, queues nothing without pressure, exits 1 with the reason on stderr when `atd` is down or the queue fails, and cannot be combined with another action. |
| `--next [TARGET]` | Decide what a session should do about its context and quota, and print it without acting. TARGET defaults to the calling session (`SESSIONEER_SELF`, or `CODEX_THREAD_ID` inside Codex). The state is `GO`, `WARM_TIGHT`, `CHECKPOINT`, `ROTATE`, `PARK`, `WAIT`, `DONE` or `UNKNOWN`; the reply also carries `why`, the `trigger` (`context`, `quota`, `cold_cache` or `none`), `close_call`, the `receiver` for a rotation, `reset_at`, `needs_approval` and any threshold warnings. The facts are stored numbers, no model is called, and the session is never woken: the session's context size (falling back to its transcript tail when a Claude sidecar has none), its idle time, and the session and weekly quota readings `--usage` shows. The first rule that matches decides: `DONE` with `--intent done`; `UNKNOWN` when it can read no facts at all; `PARK` when the session's account is at `QUOTA_PARK` or more and no other account has room; `WAIT` with `--intent wait` or while the session is blocked; `ROTATE` at `CTX_ROTATE` tokens or more, at `QUOTA_PARK` or more with a receiver, or with a cold cache after `IDLE_MIN` minutes and `IDLE_FLOOR` tokens or more; `CHECKPOINT` with `--intent step-end` while running tight; `WARM_TIGHT` from `CTX_GO_MAX` tokens or `QUOTA_GO_MAX` quota; otherwise `GO`. A quota receiver is a configured Claude profile or Codex account whose session and weekly quota are both valid and below `QUOTA_GO_MAX`, and it stays in the source's model tier. The tiers come from the "Model routing by work type" section of `model-routing.md` (path in `MODEL_ROUTING_FILE`, default `$HOME_ROOT/dotfiles/ai/skills/orchestrator-worker/model-routing.md`). The source tier is the one whose entry matches the source agent, model and effort; a bare Claude alias such as `opus` matches `claude-opus-*`, and an unknown effort takes the highest matching tier, never a lower one. The walk follows the tier's entries in rank order, skips agents other than Claude and Codex and the source account, and takes the first account with room. The `receiver` object carries `key`, `agent`, `profile`, `model`, `effort`, `tier` and `auto_start`. With an unknown tier (no model, an unlisted model, or no readable routing file, which adds a warning) it is the first account with room, `model`, `effort` and `tier` are `null` and `auto_start` is `false`: ask Andres before launching it. A frontier source gets a frontier receiver with `auto_start` `false`. When no entry of the tier has room the state is `PARK` with "and no same-tier receiver has room". Plain output is one tab-separated line: name, state, reason, receiver (with its model and effort in parentheses when known) and prompt kind. Exits 0 for every state, `UNKNOWN` included, and 1 when the target is unknown or the host refuses. See [Context, quotas and rotation](#context-quotas-and-rotation). |
| `--all` | With `--next` and no TARGET: decide every tracked headless session and print one line each in the same fields. It never posts an offer, even with `--post`. |
| `--intent STEP` | With `--next`, what the caller is about to do: `step-end` makes a tight context or quota a `CHECKPOINT` instead of `WARM_TIGHT`, `wait` returns `WAIT` because an answer or an external event is pending, and `done` returns `DONE`. Any other value is refused. |
| `--post` | With `--next`: post the offer the decision calls for to the dashboard (in `session_offers`, live for 24 hours), or clear the offer a hook posted earlier when the decision no longer calls for one. `ROTATE` and `PARK` post; every other state clears; `UNKNOWN` posts nothing. A hook-made offer never replaces a live agent-made one. |
| `--handoff ID` | With `--next`, `--rotate` or `--offer`: the Dibs handoff id (a task id, digits only) that the fresh session takes over from. It becomes the receiver's prompt: read the handoff, claim the task, re-verify its state, then continue its next steps. |
| `--no-gates` | With `--next --plan ID --post` only (any other command refuses it): affirms that the caller has checked the plan's gates, so a `ROTATE` decision that names a receiver starts that receiver at once, as `--rotate --plan ID` would, and posts no offer. It acts only when the plan body has the line `Auto-continue: on` (see `SESSIONEER_PLAN_CMD` below). `post` and `no_gates` count only when they are exactly `true`. It also needs `SESSIONEER_CLAIMS_CMD` set (unset: nothing starts, the note says the claims check is not configured) and starts at most one receiver per source: a source that already has a `rotated_to` receiver gets a note naming it and no offer. Every other state, `--all` and a run without `--post` never start a receiver. If the rotate is refused, fails or throws (for example a held claim), the reply says why in `auto_continue_note` and the normal `ROTATE` offer is posted. The reply gains `auto_continue` (`true`, `false`, or `null` when the setting cannot be read), `auto_continued`, `session` (the receiver's name) and `auto_continue_note`; plain output adds one line, `auto-continued: <receiver name>`, when a receiver started. |
| `--plan ID` | With `--next`, `--rotate` or `--offer`: the Dibs plan id, digits only, the fresh session continues from. `--handoff` and `--plan` cannot be combined. |
| `--replaces SOURCE` | Tell Sessioneer that a session continues SOURCE (a session name or conversation id). Without a prompt, the receiver is the calling session, or the one named by `--session` (a name or conversation id); it combines with nothing else except `--json`, and prints `replaces SOURCE: <outcome> (<detail>)`. `outcome` is `archived`, `waiting` (the receiver has not started, the source is working or holds a claim, or `SESSIONEER_CLAIMS_CMD` is unset), `closed` or `gone` (SOURCE is not a tracked session). Refused with exit 1 when the receiver is unknown, SOURCE is the receiver or the session that launched it (a launcher uses `--rotate` or launches with `--replaces`), or SOURCE already has an open link to another live receiver. The same pair again retries. With a prompt it is a launch option: after the launch succeeds, the new session is linked as the receiver of SOURCE even when SOURCE launched it. |
| `--child-report KIND` | Tell the session that launched the caller (`SESSIONEER_SELF`) that the caller is `blocked` on a prompt or ended its turn (`turn_end`). The `parent-notify` hook calls it; you don't. Only `--detail` may be combined with it, and it takes no prompt. The host stores the report and the push-check tick delivers it ([Peer messaging](#peer-messaging)). A caller with no recorded parent succeeds and nothing is queued. Refused outside a session, for an unknown caller, or for another kind. |
| `--detail TEXT` | A short text for `--child-report`: the pending question, or the turn's status line. Control characters become spaces and it is cut to 300 characters. Refused without `--child-report`. |
| `--away [NOTE]` | Start away, or update it when already away. NOTE is the rest of the arguments (trimmed, newlines become spaces, cut to 300 characters; empty means none). Prints `Away since HH:MM`, adding ` until HH:MM` when a return time is set, then the note on its own line. A second `--away` keeps the original start and replaces the return time and note. Works inside a session. Cannot be combined with another action. See [Away and digest](#away-and-digest). |
| `--for DURATION` | With `--away`: the return time as now plus DURATION, written as days, hours and minutes in that order (`45m`, `2min`, `90 mins`, `2h`, `2hr`, `1 hour`, `1h30m`, `1d`, `3 days`); the units are `d`/`day`/`days`, `h`/`hr`/`hrs`/`hour`/`hours` and `m`/`min`/`mins`/`minute`/`minutes`, in any case, with or without spaces; at least one minute. |
| `--until TIME` | With `--away`: the return time, anything PHP's `strtotime` reads in the machine's time zone, as for `--at`. Use at most one of `--for` and `--until`. |
| `--back` | End away and print the digest since it started. When not away it prints the digest since the last away (else the last 24 hours), `sessioneer: Not away` on stderr, and exits 1. See [Away and digest](#away-and-digest). |
| `--digest` | Print the digest of what changed: sessions that wait on you, finished, still running, failed or ended, and waiting on other work. |
| `--since TIME` | With `--digest`: where the digest starts, anything `strtotime` reads. The default is the start of the current away, else of the last one, else 24 hours ago. |
| `--rotate [TARGET]` | Start a fresh receiver session for TARGET (default: the calling session) from exactly one of `--handoff`, `--plan` or `--prompt`. The source keeps running here; Sessioneer archives the source as soon as the receiver has started and the source is idle and claim-free: it tries once right after the receiver starts and reports the result as `archive` (`outcome`, `detail`) in the reply, then the `sessioneer-flow-reap` timer retries (`install.sh` enables it when `SESSIONEER_CLAIMS_CMD` is set in `.env`). The receiver's prompt names the source. `--agent`, `--model`, `--effort`, `--profile`, `--workdir` and `--set-name` shape the receiver. Without them it keeps the source agent, workdir, effort and profile, the permission mode where the receiver can reproduce it, and the tool rules when it stays on the same agent; the receiver must be Claude or Codex, so name `--agent` for any other source. A cross-agent rotate refuses an explicit `--model` that the routing file does not list for that agent, an `--effort` without such a model, and a source with tool rules; a tool-less source cannot rotate at all. Before launching, it checks the source for Dibs claims through `SESSIONEER_CLAIMS_CMD`, takes a per-source lock, and starts the receiver through the launch path. Prints the receiver's name on stdout; host warnings go to stderr. A refusal exits 1 and leaves the source as it is. |
| `--prompt TEXT` | With `--rotate`: a self-contained prompt of 1 to 8000 characters that the receiver gets with no earlier conversation. With `--offer`: the same text as the last argument. |
| `--dry-run` | With `--rotate`: print the receiver line (`Receiver: <agent>`, with its account when there is one) and the prompt, and start nothing. |
| `--offer (--handoff ID, --plan ID or TEXT)` | Post an offer to rotate the calling session to the dashboard without launching anything. The host stores the decision it makes now, the handoff or plan id, and the prompt; the flow band on the dashboard card and the session page then shows it, and the offer expires after 24 hours. It never replaces a live agent-made offer. |
| `--clear` | With `--offer`: dismiss the calling session's live offer, so its band goes away. Exits 1 when there is none. |
| `--wait` | With a launch or resume: block until the session is idle, then print the text of its final assistant message on stdout (the session name goes to stderr). Exits 1 if the launch is refused, the turn reports an error, or `--timeout` runs out. With `--agent codex` it also waits until the last message is the assistant's reply, because a new Codex thread reads idle for a few seconds before its turn starts (an interrupted turn therefore waits until `--timeout`). For `--agent opencode` the idle check uses the serve's live `/api/session/active` map, so a turn that just started is not mistaken for a stale idle. A session waiting on a permission prompt is not idle, so it keeps being waited on: read it with `--show` and answer it with `--answer` (see [Answering a blocked session](#answering-a-blocked-session)), or set `--timeout`. Not combinable with `--kill`, `--list`, `--send`, `--peers`, `--show`, `--answer`, `--interrupt`, `--bare` or `--take-over`; both that and a bad `--timeout` are refused before anything is launched. A prompt that is the name or conversation id of an existing session is refused the same way, because it would otherwise start a new session named after that prompt; read the existing session with `--show`. A final message with no text (only tool calls) prints an empty line. |
| `--timeout N` | With `--wait`, give up after N seconds (a positive integer). Default: no limit. The session keeps running after a timeout. |
| `--json` | With `--wait`: print one JSON object on stdout instead of the plain text, on success and on failure alike — see [For programs](#for-programs). Otherwise: print the host agent's reply as JSON instead of the plain output, which is how `--next` returns the whole decision. Everything human stays on stderr. |

On success it exits 0: a launch, resume or take-over prints the session name (the dashboard opens it at `/session?session=NAME`), `--next` prints its decision, `--rotate` the receiver's name, and `--offer` one confirmation line. Any refusal prints `sessioneer: <message>` on stderr and exits 1.

## Archive guard

Every archive path (`--kill`, `--reap`, the rotation reaper, the dashboard's Kill and Archive buttons, **Kill inactive** and MCP `kill_session`) goes through `HostAgent\Launch\ArchiveGuard::check()` first. It refuses to archive a session whose last state is not finished, unless its Dibs task or plan has a handoff written since its last turn began. The checks, in order:

1. Allowed with no further check: an untracked target, a session with no conversation id yet, an agent other than Claude, Codex or OpenCode, and a Quick Prompt session (launcher `quick prompt`).
2. Allowed: a rotated or replaced source whose rotation is still open (`rotation_closed_at` null) and whose receiver is tracked and has a conversation id. The rotation link is the handoff.
3. Allowed: the conversation's current final status line (the `state` field of its session record) is `All planned work is done.` or `Safe to archive this session.`, and the stored status is `idle`, and its `This session:` line (`session_line`) is `nothing left` or gives every leftover an owner. A leftover with no owner counts as unfinished; a reply without the line is accepted. The ledger `end_state` is not used for this, because a later turn without a status line leaves it unchanged; a conversation with no current state counts as unfinished. A working or blocked session's state is from an earlier turn, so it counts as unfinished too. The refusal still reports the ledger `end_state`.
4. The task is the ledger row's `task_id`, else the newest `task` event whose value is a positive integer. None refuses (`no_task`).
5. The task is read through `SESSIONEER_STEP_CMD`, and its parent as the plan when it has one, each read cut off after `SESSIONEER_STEP_CMD_TIMEOUT_SECONDS` or 10 seconds, whichever is shorter, so a check stays inside the dashboard's 30-second socket timeout. The command unset or any read failing or timing out refuses (`dibs_unreadable`).
6. The newest comment on the task or plan whose first non-blank line starts with `Handoff:` (case-sensitive). None refuses (`no_handoff`).
7. The conversation is imported into the history store first, up to 10 passes, then the newest user prompt dates the start of the last turn. The import fails closed: an import that throws (an unreadable transcript, a missing OpenCode database) or still reports more after the tenth pass is logged and refuses (`last_turn_unknown`), as does a conversation with no user prompt. A conversation with no transcript at all uses what the store already holds.
8. A handoff created at or after that time allows; an older one refuses (`stale_handoff`).

An unexpected failure refuses with reason `error` (rethrown with `SESSIONEER_DEBUG=1`). A refusal is `{"ok": false, "name": ..., "needs_archive_confirm": true, "archive_guard": {"reason", "end_state", "task_id", "plan_id", "handoff_at", "last_turn_at"}, "message": ...}`, and the message is one sentence ending `archive anyway with --force-archive REASON or confirm on the dashboard`, for example `Session cc-1 is not finished: its last state is continue here and task 77 and its plan have no handoff; archive anyway with --force-archive REASON or confirm on the dashboard.`

Only you can archive over it: `sessioneer --kill TARGET --force-archive REASON`, or the dashboard's confirm prompt. `--kill` sends the calling session (`SESSIONEER_SELF`, else `CODEX_THREAD_ID`) as `from`, and the host refuses `--force-archive` when `from` names a tracked session: "--force-archive is for Andres: a tracked session cannot archive over the guard". This stops an agent's own cleanup from overriding the guard; it is not a defence against another process of the same user, which can reach the socket directly. `--force` keeps its own meaning and does not skip the guard. `--reap`, the rotation reaper, **Kill inactive** and MCP `kill_session` have no override: a refused child stays tracked with the message as its reason, a refused rotation source stays `waiting`, and **Kill inactive** lists it as kept unfinished. Quick Prompt disposal, the runtime switch and Take over stop processes directly and are not archives, so the guard does not apply to them.

## Archive lifecycle

A session that is done says so with `sessioneer --finish` (add `--keep` to stay available, `--json` for the reply), run inside it; it needs `SESSIONEER_SELF` or `CODEX_THREAD_ID` and takes no prompt or other option. The host action is `lifecycle_finish` (`HostAgent\Lifecycle\ArchiveLifecycle::finish()`). It checks, in order, and a refusal changes nothing:

1. The caller is a tracked session with a conversation id (`unknown_session`).
2. `SESSIONEER_CLAIMS_CMD` reports no claim for the conversation (`claims_held`); unset, failing or non-JSON output is `claims_unknown`.
3. The task is the sidecar's `task_id`, else the ledger row's, else the newest `task` event. With none, steps 4 and 5 are skipped.
4. The task, read through `SESSIONEER_STEP_CMD` (at most 10 seconds per read; `dibs_unreadable`), is closed, or is open with a comment whose first non-blank line starts with `Handoff:` written at or after the conversation's ledger `first_seen_at` (else the sidecar's `spawned_at`). Otherwise `step_open`.
5. When the task's plan is open (the task itself when it is open with an open step, as for an orchestrator bound to its plan, else its parent), the plan needs a next owner (`HostAgent\Lifecycle\NextOwnerGate`), checked in this order: the plan is closed; no step is open; a tracked session other than the caller is bound to the plan or an open step, not counting one that ran `--finish` (kept or flagged); a scheduled or running wake names the plan or an open step (`start` wakes), or targets the conversation of a session bound to them (a kept one counts, a flagged one and the caller do not); the newest handoff's `NEXT:` line (else the plan body's last one) names Andres before its first `|`. A wake queue that cannot be read skips the wake check with a warning. With no owner and the plan's `Auto-continue: on`, finish refuses with `successor_needed`, naming the next step: launch its session first. With no owner otherwise, the plan is marked stalled (`plan_stalls`, `marked_by` `sessioneer archive lifecycle: <name>`), which the attention page shows as the plan's reason. When an owner is found, a mark the lifecycle wrote is cleared; a mark written by anyone else stays.

Then, with `--keep`, the session's dashboard title (its custom title, else its name) becomes `[idle: waiting for next job] <title>` (never doubled), `kept_at` is set and nothing is archived (outcome `kept`). Without it, a session whose launcher (its `spawned_by` parent, followed through that parent's rotations) is still tracked gets a `done` notice to that launcher through the parent-notice pass: `<child> reports done: <what was checked>` (outcome `reported`); `--keep` sends the same notice. The launcher checks it and archives it with `--reap` or `--kill`. A session with no tracked launcher (started by hand, from the dashboard or the MCP connector, or whose launcher is gone) is flagged `finish_requested_at` with its conversation id (outcome `archive_when_idle`); a kept or reported finish clears an earlier flag. The push-check tick archives a flagged session once it is idle and its claims still read clear, through `--kill`'s own path, so the archive guard still applies: end the turn with `Safe to archive this session.` or `All planned work is done.`. The reply is `{ok, session, conversation_id, task_id, plan_id, owner, stalled, outcome, parent, message}`, or `{ok: false, session, reason, message}`. New work withdraws both: when the session's stored status next becomes `working` from `idle` or from no status (a new turn; `blocked` to `working` is the same turn resuming after an answered prompt), or a prompt is submitted in a tmux Claude session (the UserPromptSubmit hook, whatever the stored status), the flag and `kept_at` are cleared and the idle prefix is removed from its title.

Every other archive keeps the same promise. When a session with a task is killed, reaped by the 12-hour idle cleanup or found gone (sidecar reason `killed`, `reaped (idle)` or `session gone`; not a runtime switch, a failed spawn or a disposed Quick Prompt), a plan owner check is queued in `lifecycle_stall_checks`. The push-check tick (`ArchiveLifecycle::tick()`) works through at most 10 checks per tick, fewest attempts first, then oldest, and stops at the first failed Dibs read: a task with no open parent is done (`no_plan`), a plan with an owner is done (`owned`, clearing a lifecycle mark), and a plan with none is marked stalled, naming the archived session, its end reason and the next step, and saying when the plan is set to auto-continue. A check whose task or plan cannot be read is retried every tick. The same tick archives flagged sessions: a flag whose conversation id is no longer the session's (after `/clear` or a rebind) is withdrawn; a pinned or busy session, one that holds Dibs claims or whose claims cannot be read, or one whose archive is refused, waits. A finish flag or a queued check that still cannot be handled after 24 hours is dropped and logged. `ARCHIVE_LIFECYCLE_ENABLED=0` in the host agent's environment turns the pass off.

A successor archives the session it replaces through the rotation reaper: `--rotate`, or a launch with `--replaces SOURCE`, archives the source once the receiver has started and the source is idle and holds no claim (see "Context, quotas and rotation").

## Context, quotas and rotation

`--next` answers one question with numbers, not a model: continue here, checkpoint at a step end, rotate to a fresh session, or wait. Its facts are the ones the dashboard already has: the session's context size and idle time from its sidecar and transcript, and its account's session and weekly quota readings from `--usage`. It never wakes the session, and without `--post` it changes nothing.

The thresholds live in one file that the hooks read too, `~/dotfiles/ai/skills/session-flow/thresholds.conf`. These are the keys the decision reads:

| Key | Default | Meaning |
|---|---:|---|
| `CTX_GO_MAX` | 150000 | From this many context tokens, the decision is `WARM_TIGHT` or `CHECKPOINT`, not `GO`. |
| `QUOTA_GO_MAX` | 80 | From this percentage in either quota window, the decision is `WARM_TIGHT` or `CHECKPOINT`, and a receiver must be below it in both windows. |
| `CTX_ROTATE` | 250000 | At this many context tokens the decision is `ROTATE`. |
| `QUOTA_PARK` | 90 | At this percentage in either window the decision is `ROTATE` to a receiver, or `PARK` when none has room. |
| `IDLE_MIN` | 60 | Minutes of idleness after which the prompt cache counts as cold. |
| `IDLE_FLOOR` | 100000 | With a cold cache, this many context tokens or more means `ROTATE`. |

`SESSION_FLOW_THRESHOLDS`, in the host agent's environment, sets another path. A missing or unreadable file, an unknown key, or a value that is not a whole number leaves the built-in default in place and adds a warning, which the CLI prints on stderr.

For quota-triggered rotation, the source account is excluded. A tool-less source has no eligible receiver; source tool rules restrict the receiver to the same agent, and cross-agent choices must support the source permission mode. The highest known source window triggers rotation or parking at the configured `QUOTA_PARK` threshold; when no safe receiver has room, the decision is `PARK`.

A dashboard offer is reserved before its launch or send. A failed send or a failed fresh launch with no receiver name leaves that offer retryable until it expires. If a failed fresh launch names a receiver that already exists, the error identifies it and the offer stays consumed to prevent a duplicate; used, dismissed and expired offers refuse repeated stale taps until cleared or replaced. Both dispatch actions serialize on the source session.

`--rotate` checks the source for Dibs claims before it starts anything, so work is not abandoned behind a fresh session. `SESSIONEER_CLAIMS_CMD`, in the host agent's environment, is a shell command that the host agent runs as `sh -c '<command> "$1"' sh <conversation-id>`; it prints JSON, either a list of claims or `{"claims": [...]}`. An empty list lets the rotate proceed; any claim, a failing command, or output that is not JSON refuses it and leaves the source as it is. When the variable is unset, the check is skipped and the reply carries a warning saying so. The same command, run for the source only, decides when Sessioneer archives a replaced session (`--rotate`, `--replaces`); the receiver's claims are never read. Without it nothing is archived.

`--next --plan ID` reads the plan's auto-continue setting through `SESSIONEER_PLAN_CMD`, in the host agent's environment: a shell command run as `sh -c '<command> "$1"' sh <plan-id>` that prints the plan body on stdout. The setting is on only when every `Auto-continue:` line of the body has the value exactly `on` and at least one exists (key and value case-insensitive, surrounding spaces allowed; `online`, `on please` or a mention inside a sentence is off). Lines inside ``` fenced blocks are ignored; any other value, such as `off`, anywhere in the body turns it off, and two `on` lines stay on. The command must exit 0 with non-empty output; otherwise, or when the variable is unset, `auto_continue` is `null` with an `auto_continue_note`, and nothing starts. The same body can carry `Auto-continue agents: <agent>[, <agent>]` lines (`claude`, `codex`; same fence and case rules; several lines intersect; unknown names are ignored). Only those agents may be a receiver, and the reply's `auto_continue_agents` lists them (`null` for no line or an unreadable plan, `[]` when nothing is allowed, which parks). A receiver starts automatically only when its `auto_start` is `true`; otherwise `auto_continue_note` says `source tier unknown` or `frontier needs Andres`. The start passes the receiver's `model` and `effort` to the rotate, and a cross-agent `--rotate` accepts `--model` and `--effort` only for a model listed for that agent in the routing file.

Exit status is 0 whenever `--next` can decide, `UNKNOWN` and `PARK` included, and when `--rotate` starts a receiver or prints a dry run, or `--offer` posts or dismisses an offer. A refusal or an error exits 1 with `sessioneer: <message>` on stderr: an unknown target, an unreachable host agent, a claims check that fails, or an option that does not combine. A bad decision is never an error.

Account quota burn can tighten a `--next` decision before the fixed percentage limits. Each flow evaluation records the provider's capture time and quota readings, deduplicated by account and capture time, with up to 24 hours retained. Estimates need at least three recent, continuous samples spanning two minutes with the same future reset; collection begins when flow is evaluated. The observed account-wide percentage-point rate is multiplied by a configurable 15-minute step budget: this is a time-budget proxy, not a measurement of one conversation's cost. Model and effort are metadata only. The window with the least finite remaining steps limits the decision. Below two steps the decision is tight; below one it parks or rotates using the existing receiver rules. Fixed 80/90 percent limits still apply, including when there is no valid estimate.

`--next --json` includes `burn` (null when unavailable), with `basis`, `model`, `effort`, `per_minute`, `per_step`, `samples`, `window`, `headroom_steps`, and valid per-window estimates in `windows`. Zero observed burn has null headroom. The `BURN_*` settings in `thresholds.conf` configure the multipliers, step budget and sample freshness; invalid settings fall back to defaults with warnings.

## Automatic reset wakes

`--auto-wake` queues a wake for the quota reset before a hard cutoff can stop the session, so the work still resumes. The `quota-check` hook calls it for the calling session (`SESSIONEER_SELF`) when the decision is `WARM_TIGHT`, `CHECKPOINT`, `ROTATE` or `PARK` because of quota; context and cold-cache triggers never do. A failure appears in the hook's advisory so the session can schedule a wake itself with `--schedule-reset`. A burn-only warning below `QUOTA_GO_MAX` does not currently queue an automatic wake under the existing targeting policy.

- **Target.** The session's own agent and profile only. A bucket at 100% or more makes the latest such reset the target; otherwise the soonest reset among buckets at or above `QUOTA_GO_MAX`; with neither, nothing is queued (`state: none`). The wake runs the next whole minute at or after the target plus 60 seconds with the reset-wake prompt of `--schedule-reset --wake`. Each call re-reads the buckets: a target within 120 seconds of the queued job keeps it (`existing`), a further one queues the new job and removes the old (`moved`).
- **Records.** The host keeps one row per conversation in `flow_auto_wakes` (sessions database). Only a job recorded there is cancelled automatically. A pending wake someone scheduled by hand with the same prompt and time is reported as `manual: true` and never recorded; a manual `--schedule-reset --wake` that lands on an automatic job drops its record, so it is manual from then on.
- **Cancelled by.** A turn that ends with a `## Status` other than `Waiting on other work:` (Claude and Codex stop records), a rotation link (`--rotate` or `--replaces`), and deleting the session's sidecar (kill, archive, runtime switch). A turn cut off by the quota has no Status, so its wake stays; the hook queues it again on the next tight tool call, and the safety net below queues one if none is pending. Cancelling removes the job only while it is still pending, targets that conversation and carries the reset prompt; the record is always dropped and a failure is logged, never thrown.
- **Safety net at a cutoff.** The push-check tick checks every idle, unblocked Claude or Codex session. A cutoff is a stored turn error that matches the quota pattern or, for a Claude terminal session with no stored error, a transcript that ends in a rate-limit API error. The tick skips a cutoff older than `FLOW_CUTOFF_WAKE_MAX_AGE_MINUTES` (720), a session with a rotation receiver, and a conversation with any wake pending. The target is the account's stored reset (a full bucket, else the soonest at or above `QUOTA_GO_MAX`), else the reset time in the error text, and never earlier than now. The wake is queued as an automatic wake, so the same cancel rules apply. Each cutoff is decided once (`flow_cutoff_wakes`); a failed queue retries on the next tick. `FLOW_CUTOFF_WAKE_ENABLED=0` turns it off.
- **Cold-cache exception.** The wake's prompt is delivered as plain user input, so the context-budget hook would block it after an hour idle with a large context. That hook lets the exact reset prompt (trimmed) through; any other prompt is still blocked once.

## Dropped work

`--dropped` joins what Dibs knows about abandoned claims with what the host knows about sessions and git. `SESSIONEER_DROPPED_CMD`, in the host agent's environment, is a shell command run as `sh -c '<command>'` with no arguments and a 30 second limit; it prints JSON, either a list or `{"items": [...]}`, each item with `issueId`, `title`, `temporary`, `how`, `agentName`, `lastSeenAt`, `endedAt` and `paths`. For Dibs that is `docker exec -u www-data dibs-app php artisan todo:agent:dropped` (see `host-agent/.env.example`). The repository hard-codes no Dibs access.

The dashboard shows the same list as a **Dropped work** group; its **Resume in new worker** button launches the same resume packet as `--resume-packet ID --launch` (see [ui.md](ui.md#dropped-work)).

The claim's `agentName` is `<agent>:<session name>:<conversation id>`; the session name may contain colons or spaces, the id is the last part. For each task the host:

1. Skips it when there is no usable conversation id, when a tracked session has that id (any status), or when `SESSIONEER_CLAIMS_CMD` returns a claim for it.
2. Finds the workdir: the first claim path that is a directory (a file path uses its directory), else the archived Codex or OpenCode conversation's directory or the first `cwd` of the Claude transcript, else none. Tracked sidecars are excluded in step 1; archiving removes the sidecar.
3. Reads git facts with `git --no-optional-locks -C DIR status --porcelain=v2 --branch --untracked-files=all`, so nothing is written: branch (null when detached), upstream, ahead and behind, dirty tracked entries, untracked files (each file of an untracked directory, whatever the repository's `status.showUntrackedFiles` says), and unpushed commits. With no upstream, unpushed counts the current branch's commits that no remote-tracking ref has (`git log refs/heads/BRANCH --not --remotes`), not those of other local branches.
4. Builds the resume command for `claude`, `codex` and `opencode` when a workdir is known. It is only printed.

The check runs when you ask; no timer starts or wakes anything.

## Loose ends

`--loose-ends` (and the dashboard's `/loose-ends` page) lists five cases, from the ledger rows last seen within the window. A conversation's task is its ledger `task_id`, else the newest task from its work lines. A successor of a conversation is another ledger row that names it as `previous_conversation_id`, that rotation launched from it, or that it spawned since the status line before its last one.

1. `unfinished_on_open_plan`: an archived conversation whose last status is not done, safe to archive, waiting on other work or continue elsewhere (none counts), whose task's plan still has open steps, with no successor and no live conversation on that plan.
2. `no_task`: a conversation never bound to a task or plan. Ollama chats and Quick Prompt sessions are left out.
3. `waiting_without_wake`: last status "Waiting on other work" with no scheduled or running wake for the conversation, no live session it spawned and no successor.
4. `handoff_not_started`: an open plan whose newest handoff comment (first line `Handoff:`, on the plan or one of its open steps that a checked conversation served) has not been picked up: no other conversation on the plan started after it, the conversation named by its `Resume: ... --resume ID` line has not run since, and no wake is queued for that receiver or for a fresh start naming the plan or the handoff's task. The conversations named on its first line or `Session:` line are the source and do not count.
5. `continue_without_launch`: last status "Continue in a different session" with no successor and no queued fresh start naming its task.

Dibs is read through `SESSIONEER_STEP_CMD` (see [Resume packet](#resume-packet)), at most 60 documents per call: the task, its parent plan with `children` (`id`, `state`) and `comments.items`. With the command unset cases 1 and 4 are skipped (`dibs: off`); a failed or malformed read skips what depends on it (`dibs: failed`). The wake queue is read with `at` as for `--wake-list`; when it cannot be read case 3 is skipped (`wakes: failed`). Nothing is written to the ledger, Dibs or any session.

## What `--resume` does

1. A session Sessioneer already tracks on that conversation (headless, dormant or tmux) **receives the prompt**; no second process is opened on the transcript. Without a prompt, nothing is sent.
2. Otherwise the conversation is resumed as a headless session and the prompt is delivered.
3. If the conversation is running in a terminal Sessioneer did not start, it is refused: use `--take-over` (or **Take over** in the dashboard), which stops that process.

Resume and take over are headless by default; a tmux pane is an opt-in of the dashboard's own actions and the CLI never opens one.

## Session record

`--show` prints the binding as `task: ID` when present. Its JSON reply and `record` carry `task_id` as an integer or null, as do list rows and session detail. This binding is separate from the self-reported `task` field below.

`--show --json` returns a `record` object; plain `--show` prints its non-empty fields.

These fields are computed on each read and never stored:

- `headline`: the session title (the name set by hand wins).
- `needs_andres`: `{question, context, options}` while a prompt is waiting, else `null`. `options` is a list of labels.
- `waiting_on`: the sessions this one waits on (`{name, state, since}`).

These fields are stored per conversation id as `{"value", "at"}`, where `at` is the unix time the value last changed. A field that was never recorded is absent.

| Field | Value |
|---|---|
| `goal`, `task` | Description and numeric id from the last `[work id\|new\|none \| description \| types]` line on its own line outside code fences. `new` and `none` keep the earlier task. |
| `state` | The status phrase of the final message: the last line under its `## Status` heading when it is exactly one status phrase and the lines above it are only `Now:`, `This session:` and `Plan <id>:` lines, else (a message with no `## Status` heading) the status line among the last three non-empty lines. Removed at a turn end without one. |
| `waiting_items` | The non-empty lines of the final message's `## Waiting on` section, one string per line, outside code fences. Empty when the section is missing or empty. |
| `session_line` | The text after `This session:` above the status phrase: `nothing left`, or the leftovers, each ending `(owner: <who>)`, separated by semicolons. Removed at a turn end without one. The archive guard reads it. |
| `plan_lines` | The `Plan <id>: ...` lines above the status phrase, as written. Empty when there are none. They are the agent's own statement and are not checked against Dibs here. |
| `now` | The text after `Now:` above the status phrase or among the last three non-empty lines. Removed at a turn end without one. |
| `decided` | The newest 10 distinct lines starting `Decided by default:`, oldest first. |
| `last_commit` | `{sha, subject}` from commit output in git's own form or RTK's `ok <sha>`. Git's own form proves the commit even if a later command fails. RTK output is accepted unless the command failed; a known subject for the same SHA is kept, otherwise it is read with `git log` in the hook's working directory and is empty if that fails. |
| `last_test` | `{command, ok}` for the last recognized test or type-check invocation; environment prefixes and Docker options are excluded, and `command` is cut to 200 characters. Compound commands are recorded only when the shell exit status proves the test outcome; pipelines, semicolons, OR lists, background commands and trailing newlines are skipped. Unsupported shell and Docker wrapper forms are skipped. |
| `asks` | A Codex conversation's questions to Andres, a list of `{id, question, options, state, asked_at, updated_at, closed_at}`: `state` is `open`, `done` or `dismissed`, and `closed_at` is null while open. Filled from `[ask <id> \| question \| optA;optB]` and `[ask-done <id>]` lines in the assistant's messages (whole lines outside code fences), at most 20 entries. Closed entries stay in `--json`. Plain `--show` prints one `Open question <id>: <question> [A / B]` line per open ask, next to `Needs Andres:`; the options part is left out when there are none. |

The writers are the Claude `Stop` hook (for any session with `SESSIONEER_SELF`, reading the last 2 MB of the transcript) and the Codex `Stop` and `PostToolUse` hooks (`asks` is read from the last 1 MiB of the Codex rollout file instead of the hook payload). The headless Codex bridge also records asks on completed items and turns, and final-message fields on turn completion; hook delivery is not required. Claude background commands are not recorded. Codex final-message recording sees only the final message, so work and decided-by-default lines in earlier messages of that turn are missed. When Codex reports a command's response as a plain string, there is no exit status, so `last_test` is not recorded; a commit still is. Other agents record nothing. The records live in the `session_state` table of the sessions database.

## Answering a blocked session

An unattended session can stop on a permission or a question. `--wait` keeps waiting on it, so read it and answer from another shell:

```bash
sessioneer --show NAME                       # what it asks, with numbered options
sessioneer --answer NAME --option 1          # allow
sessioneer --answer NAME --option 3 --text "use the other file"    # "No" with feedback
sessioneer --answer NAME --answers '[2]'     # a question: the second option
```

`--answer` is for a shell outside any session. Like `--as-user` it relies on the caller's `SESSIONEER_SELF`, so it stops a session from doing the user's part by accident or by an injected instruction, not a determined same-user process: anything that can reach the host-agent socket can already send the dashboard's own answer and message actions. `--answer` re-reads the prompt first and refuses when none is waiting, so a late answer is not delivered to the next prompt; add `--expect LABEL` to also pin what option N means. A headless answer is also bound to a request id: the one you pass with `--expect-request`, else the one read during the call, so it cannot land on a different prompt that arrives in between (two prompts with the same "Yes" label included); the runtime checks it against the request it is waiting on. A multi-question or free-text answer is bound the same way. The answer goes through the same host-agent actions as the dashboard's buttons.

## Taking over a terminal Claude

`--bare` lists the Claude processes Sessioneer did not start. `--take-over` stops one and continues the conversation under Sessioneer as a headless session, with the same one-writer guard as the dashboard: the process is stopped and has to be gone before the new one starts. The conversation is the one named in the process's arguments or its daemon record; when neither tells, the cwd's recent conversations are listed (the process keeps running) and you repeat with `--resume ID`.

A session that is created but cannot take its prompt (for example the headless manager stopped) is reported as a failure that still names the session.

## Peer messaging

Every new session records the calling session (from `SESSIONEER_SELF` or `CODEX_THREAD_ID`) as its parent when that caller is a tracked session; the record is keyed by agent and conversation id, so it survives dormancy, archive and resume, and a conversation that already exists is never reparented. Every session Sessioneer spawns (headless or tmux) gets `SESSIONEER_SELF=<its name>`, separate from `SESSIONEER_SESSION_NAME`, which headless children deliberately lack because it gates hook status writes. Stop records the separate session record through `SESSIONEER_SELF`. `--send` and `--peers` read it to identify the caller. A message is information or a request, never approval: it does not replace the owner's confirmation for pushes or other real-world actions. `--send` takes a session name or conversation id, not a task id. Any same-user process can name any `SESSIONEER_SELF`, which matches the socket's trust model (permissions on the socket are the boundary).

A peer message to a headless Claude session that is busy when it arrives is written to the Claude process with `isSynthetic: true`, so the model reads it as coming from a source other than its user, not as the user's interjection or approval. Busy means a message is still waiting for its result, a permission prompt or question is pending, or the main thread has produced an assistant event since the last result (which covers turns the CLI starts on its own). A message to an idle or dormant session is not marked and starts work as an ordinary turn. Dashboard sends, `--as-user`, and launch and resume prompts are never marked.

Limits:

- A tmux receiver is never marked.
- A queued message that runs after an earlier result counts as busy only from its first assistant event; a peer message that arrives before that event is not marked.
- A marked message that the CLI picks up only after the turn ended still reads as non-user.

### Automatic notices to the parent

Sessioneer tells a parent when one of its children changes state, so the child does not have to send a message itself. Each notice starts with `Automatic notice from Sessioneer (not written by the child): ` and arrives as an ordinary peer message from the child. It covers four changes, plus the `done` notice a child sends with `--finish` (see "Archive lifecycle"):

- **Blocked:** the child is waiting on a question or permission prompt. A Claude child's `parent-notify` hook reports it through `--child-report blocked`; the notice is dropped if the child is no longer blocked when the tick runs.
- **Turn end:** the child finished a turn. The hook reports the status line (rule 1226) from the last message. The notice is suppressed when the child sent the parent (or its rotation chain) a message since its previous turn end.
- **Stopped:** the child's process ended while it was working or blocked, or a turn ended with a new turn error, read from the dashboard rows.
- **Rotated:** the child rotated to a receiver, read from `rotated_to`.

The push-check timer runs the pass every tick, before and independently of the push gate. It resolves the parent through its own rotation chain (at most 10 hops), so a parent that rotated still receives the notice. While an idle parent's profile is at or above `QUOTA_PARK`, notices are held and sent together later. Each tick sends at most one message per parent and child, joining several notices with `; `. Reports and held notices older than 24 hours are dropped. Children of other agents (Codex, OpenCode, Antigravity) have no hook; the tick reads their blocked and turn-end changes from the dashboard rows instead, with the status line taken from the last message. `PARENT_NOTIFY_ENABLED=0` in the host agent's environment turns the pass off. State lives in the `parent_notify_*` tables of `sessions.sqlite` ([state](state.md)).

## Away and digest

Away tells Sessioneer you are not at your screen. It changes notifications and the digest only: sessions keep following their own rules, and nothing tells a session you are away. Away stays on until `--back` or **Back** on the dashboard; the return time is shown and never acted on.

```bash
sessioneer --away --for 2h "at the dentist, only urgent questions"
# Away since 14:02 until 16:02
# at the dentist, only urgent questions

sessioneer --digest          # what changed since the away started
sessioneer --back            # end away and print the same digest
```

- `--away` starts away and records the sessions listed at that moment, so the digest can name one that ended while you were gone. The return time must be later than now and at most 30 days ahead; otherwise the host refuses and nothing changes.
- `--back` ends away, keeps the record as the last away (only the newest is kept) and prints the digest since its start. `--digest` prints a digest without ending anything.
- `--since TIME` must not be in the future.
- All three work inside a session, which is how the `/away` and `/back` slash commands run them. None can be combined with another action, and `--for`, `--until` and `--since` apply only to their own command.
- `--json` prints the host's reply instead: `{ok, away}` for `--away` (with the `snapshot`), `{ok, away, digest}` for `--back`, `{ok, digest}` for `--digest`. `--back` when not away prints `{ok: false, message: "Not away", digest}`.

Exit status: 0 on success. 2 when a duration or time cannot be read (`--for`, `--until`, `--since`), before anything is sent. 1 for a host refusal (a return time in the past or over 30 days ahead, a `--since` in the future), for `--for` together with `--until`, for options that do not combine, and for `--back` when not away.

### What the digest holds

The digest comes from one unfiltered listing of the dashboard's rows plus the session records of conversations no longer listed. It makes no model call. A session sits in the first group that matches:

| Group (label) | Listed session |
|---|---|
| `needs_prompt` (Needs permission) | Inbox bucket `needs_prompt`, whatever its age |
| `needs_run` (Waiting on you to run) | bucket `needs_run`, whatever its age |
| `needs_review` (Waiting on you to review) | bucket `needs_review`, whatever its age |
| `needs_decide` (Waiting on you to decide) | bucket `needs_decide`, whatever its age |
| `running` (Still running) | bucket `running` |
| `problems` (Failed or ended) | bucket `problem` |
| `done` (Done) | bucket `your_move` whose recorded status line changed since the digest start |
| `waiting` (Waiting on other work) | bucket `waiting` |

Every other listed session only adds to `idle_count`. A conversation that is no longer listed (archived, killed or ended) and has a recorded field changed since the start is `done` when its status line is `All planned work is done.`, `Safe to archive this session.` or starts `Continue in`; otherwise it is `problems` with `ended: true`. When the digest belongs to an away, a session from the away's snapshot that is not listed now and has no record at all is also `problems` with `ended: true`, unless it was idle at the start. Agents that record no session state (OpenCode, Ollama, Antigravity) appear only while listed.

`--json` gives `{since, now, away: {since, until, note, back_at}|null, groups, idle_count}` and, when a group has more than 50 items, `truncated: {group: extra}`. Each group is a list of items with `name`, `conversation_id`, `headline` (the title, else the recorded goal, else `conversation ` and the first 8 characters of the id), `project`, `agent`, `listed`, `ended`, `state`, `now`, `goal`, `task`, `last_commit` and `last_test` (only when newer than the start), `waiting_since`, `blocks`, `waiting_item`, `question`, `options` (at most 8 labels of 80 characters; the question is cut at 300) and `url`. `question` and `options` are the pending prompt's text and option labels, or the text after `Waiting on Andres to run:`, `to review:`, `to decide:` or the older `Waiting on Andres:` for a status-line wait. `waiting_item` is one line of the session's `waiting_items`, or null. A `needs_*` or `waiting` session with `waiting_items` yields one item per line (the other fields repeat), and a session without them one item with `waiting_item: null`. The `needs_*` groups list the longest wait first; every other group lists the newest status line first.

### Text format

The CLI renders the text itself. Times are in the system time zone, the one `--until`, `--since` and `--at` read.

```
Away 14:02 to 17:40 (3 h 38 m). Note: was fixing the importer
Needs permission (1)
- Importer fix [shop] waiting 1 h 20 m: Which column holds the SKU? Options: sku / code / Type something
Done (1)
- Docs refresh [sessioneer] All planned work is done. Commit abc1234 Fix the index. Tests passed.
Still running (1)
- Report job [shop] Now: running the import
Failed or ended (1)
- Old worker [shop] ended. Last state: Continue in this session: ...
Idle: 4
```

- The first line names the period. While still away: `Away since 14:02 (2 h 10 m so far). Note: <note> Back around 16:00.` The note comes before the return time, and both parts are left out when unset. After `--back`: `Away 14:02 to 17:40 (3 h 38 m).` plus the note. With no away: `Since 09:15 (8 h 25 m).`
- A group prints as its label and count, then one `- ` line per item. An empty group is omitted. A group cut at 50 items ends with `- and N more`, and the count includes them.
- Lines of the four `needs_*` groups give the wait time, the question and `Options:`. `Failed or ended` lines say `ended` or `stopped` and the last status line. `Done`, `Still running` and `Waiting on other work` lines give the status line (`Now:` text for a running session), then `Commit <sha7> <subject>.` and `Tests passed.` or `Tests failed.` when recorded since the start.
- An item with a `waiting_item` prints it after the headline and project, as `Headline [project]: <waiting item>`.
- A digest with no group prints `Nothing changed.`. `Idle: N` closes the output when any listed session was idle.

The dashboard shows the same digest, with times in the browser's time zone (see [UI](ui.md)). Phone alerts while away are described under Web Push in [features](features.md#shared-ui-and-platform-features).

## Codex

`--agent codex` launches through the Codex bridge (`CodexSessionLauncher`); `--wait`, `--resume`, `--list`, `--kill`, `--send` and `--peers` work the same way, always with `--agent codex` (the default agent is Claude). A Codex session's name is its thread id, so a conversation id and a session name are the same thing.

- `--mode`: omitted means a `workspace-write` sandbox with on-request approvals (what the dashboard's New Session uses); `plan` means a `read-only` sandbox; `full` means no sandbox and no approvals (`danger-full-access`, approvals `never`), for trusted unattended work such as git in a worktree, docker or network access. Any other value is refused. `full` is a human-trust decision: any process that can reach the host-agent socket can request it, the same trust the socket already carries.
- `--profile`, `--no-tools`, `--allowed-tools` and `--disallowed-tools` are refused: they have no Codex meaning.
- Inside Codex the caller is identified by `CODEX_THREAD_ID` (used when `SESSIONEER_SELF` is unset), so `--whoami`, `--send` and `--peers` work from a Codex session; the thread must be one Sessioneer tracks.
- Questions and approvals a Codex session raises appear in the dashboard like any other blocked prompt. The session loads `~/.codex/config.toml`, so it has whatever MCP servers (for example Dibs) are configured there.

## Ollama

`--agent ollama` launches a local model: a headless chat session against the
Ollama server at `OLLAMA_URL` (default `http://127.0.0.1:11434`), which appears
in the dashboard with its transcript, status and last message like any other
session.

```bash
sessioneer --agent ollama --model llama3:8b-instruct-q4_K_M --wait "Summarise this repository's open TODOs"
```

- `--model` is required and must already be pulled on that server. The refusal
  names the models it does have, and an embedding-only model is never offered.
- Chat only: no tools, no attachments, no permission prompts, so `--profile`,
  `--effort`, `--mode`, `--no-tools`, `--task-tools`, `--allowed-tools` and `--disallowed-tools` are each refused with
  the reason rather than silently ignored.
- A turn can take minutes on a small box. `--wait` blocks until the answer
  lands and prints it (an Ollama `last_message` is the reply text itself, not a
  block entry), and the session's own Interrupt in the dashboard stops it.
- `--resume` takes a session name, not an agent conversation id, and reuses only
  a session this app still tracks: a local model has no agent-side archive, so
  a killed conversation cannot be resumed from its id. `--kill` stops the
  session and removes it from the dashboard; its transcript file stays under
  `$SIDECAR_DIR/ollama/` with nothing in the app pointing at it.
- No quota data exists for a local model, so `--usage` carries no Ollama row.

## OpenCode

`--agent opencode` launches through `opencode serve` (`OpenCodeSessionLauncher`);
`--wait`, `--resume`, `--list`, `--kill`, `--send` and `--peers` work the same
way, always with `--agent opencode`. A session's name is its `ses_*`
conversation id, so a conversation id and a session name are the same thing.

```bash
sessioneer --agent opencode --workdir ~/www/some/project --model opencode-go/gpt-6.1 --wait "Summarise the open TODOs"
```

- A new session needs an existing absolute workdir and a prompt. `--model` is
  `provider/model`; without it the serve's default model is kept. The model is
  applied with the session-scoped model endpoint before the prompt is sent.
- `--resume` takes a `ses_*` id. A session Sessioneer already tracks receives
  the prompt; an untracked id is resumed through the serve's own session
  endpoint in the directory you give (or the one the serve records), so the
  conversation continues rather than forks.
- `--kill` interrupts, then deletes the serve session. The conversation stays
  in `opencode.db` and can be resumed by id; a working or blocked session needs
  `--force`.
- `--profile`, `--effort`, `--mode`, `--no-tools`, `--task-tools`,
  `--allowed-tools` and `--disallowed-tools` are
  refused: a serve session has no account profile, reasoning-level control,
  permission-mode vocabulary or tool-set flags.
- `--send` and `--peers` work like the other agents, but only for a session
  Sessioneer tracks (a serve session adopted into a sidecar).

## For programs

`--wait --json` is the one-shot contract a program should use: stdout is exactly
one JSON object, so nothing has to be read out of prose.

```bash
echo "Classify this file: ..." | sessioneer --wait --json --timeout 60 --no-tools --workdir ~/www/some/project --agent claude -
```

```json
{
    "ok": true,
    "answer": "document",
    "session": "claude-headless-20261030-101500",
    "conversation_id": "0f0e1d2c-aaaa-bbbb-cccc-1234567890ab",
    "agent": "claude",
    "model": "sonnet",
    "workdir": "/home/andres/www/some/project",
    "exit_code": 0,
    "error": null
}
```

| Key | Meaning |
|---|---|
| `ok` | `true` when the turn finished and `answer` holds its text. |
| `answer` | The final assistant text, verbatim (no added newline); `null` on failure. |
| `session` | The session this call created, or `null` when the launch never got that far. |
| `conversation_id` | That session's agent-side conversation id, when the CLI could read it. |
| `agent` | The agent the session runs on. |
| `model` | The `--model` the call named, or `null` when it named none. |
| `workdir` | The session's directory. |
| `exit_code` | `0` or `1`, matching the process status. |
| `error` | `null` on success, otherwise `{"kind": ..., "message": ...}`. |

`error.kind` is one of `launch_refused` (nothing started), `turn_error` (the turn
started and failed), `timeout` (`--timeout` ran out; the session keeps running),
or `session_error` (the session could not be read while waiting). An option
error — a bad `--timeout`, or `--wait` with `--kill` — is refused before anything
is launched and stays a plain `sessioneer: ...` message on stderr with empty
stdout.

The session name is still the first line of stderr, and a timeout still leaves
the session running: whoever started the turn must `--kill` it, naming its agent.
See [From a PHP app](#from-a-php-app).

## From a PHP app

`packages/sessioneer-client` is a standalone Composer package (no dependencies) that runs one `--wait --json` turn from PHP: it builds the argv, writes the prompt to stdin, keeps stdout and stderr apart, enforces a hard deadline, and stops the session it created. Its README has the install (a path repository while the API settles), the usage example and the host-bridge recipe for a containerised app.

Two parts of the contract matter to any client, in any language:

- **stdout is the envelope, stderr is diagnostics.** The answer is `answer` in the envelope and nowhere else. The session name is the first line of stderr, written before the turn is waited on; it is the fallback when a client's own deadline kills the CLI before it can write the envelope, and an error line is never a session name.
- **A timeout leaves the session running.** `--timeout` only stops the waiting; the session keeps its slot against the live-session cap. Whoever started the turn must `--kill` that exact session, naming its agent with `--agent` when it is not Claude (the CLI routes a kill by agent and defaults to Claude), with `--force` when it is still working, and report it if the kill is refused. Killing a session the call did not create is never acceptable.

The binary is host-side: it needs the host agent's socket, which a container does not have. Run the client on the host (a host-side queue worker, for example), or use the bridge recipe in the package README.

## Design


There is no separate "archive": stopping a session archives its conversation, exactly like the dashboard's Kill. `--kill` works for every agent (Claude, Codex, Ollama and OpenCode, routed by the session's own agent, or `--agent`) and for a tmux session; a bare terminal process is not killed but taken over.

`--usage` and the flow options (`--next`, `--offer`, `--rotate`) are not launcher actions. `--usage` sends the dashboard's own `quota` request and prints its `agents` map reshaped so each agent is a `label` plus `profiles` (Claude's accounts, or one `default`); the flow options read the dashboard's stored session records, and `--rotate` starts a receiver through the same launch path. The other options combine only with their own modifiers (`--kill`, `--list`, `--show`, `--answer`, `--interrupt`, `--wake`, `--wake-list`, `--wake-cancel`, `--bare`, `--take-over`, `--send`, `--peers`, `--spawned`, `--reap` and `--usage` are mutually exclusive, and `--next`, `--rotate` and `--offer` are mutually exclusive with each other and with those).

The CLI sends one `launch`, `launch_kill`, `launch_list`, `launch_send`, `launch_peers`, `launch_show`, `launch_answer`, `launch_interrupt`, `launch_wake`, `launch_wake_list`, `launch_wake_cancel`, `launch_bare` or `launch_take_over` request to the host agent, or one `flow_next`, `flow_rotate`, `flow_offer` or `flow_offer_dismiss` request for the flow options. The last five of those launch actions are agent-independent and live in `HostAgent\Launch\SessionControl`: it resolves the target (name or conversation id) and then calls the dashboard's own `session_detail`, `answer_prompt*`, `send_escape` and `BareProcessService` code, so nothing is implemented twice. The dashboard's Kill (`kill`), Resume (`resume`) and Take over buttons run the same code: `kill` is `launch_kill` with `force`, a resume that names no runtime is `launch` (headless; `runtime=tmux` keeps the legacy pane path), and Take over posts `launch_take_over`. `HostAgent\Launch\LaunchService` picks a `SessionLauncher` by agent id; the interface documents the request and reply keys for all five. Supporting another agent means one new class implementing `SessionLauncher` and one line in `LaunchService::LAUNCHERS`; the CLI and the action do not change. The optional `effort` request key is validated by each launcher; `list` rows carry the stored `effort`. Launchable agents: `claude`, `codex`, `ollama` and `opencode`.

`--wait` is client-side only: after the `launch` reply (sent once the prompt is accepted, so the turn has started) the CLI polls the dashboard's own `session_detail` request every 2 seconds and stops at status `idle` or a `last_turn_error`. No new host-agent action. `--json` only changes what that loop prints: the same values it already has, in one object, on success and on failure alike.

Tests: `tests/test_launch.php`, `tests/test_launch_codex.php`, `tests/test_launch_ollama.php`, `tests/test_launch_opencode.php`, `tests/test_session_wake.php` (`--wake`'s `at` job), `tests/test_launch_control.php` (show, answer, interrupt, send as user, kill, bare, take over), `tests/test_cli_control.php` (option rules, requests built, output), `tests/test_cli_usage.php`, `tests/test_cli_wait.php`, `tests/test_cli_flow.php` (`--next`), `tests/test_cli_flow_rotate.php` (`--rotate`, `--offer`) and `tests/test_cli_flow_removed.php`, `tests/test_dropped_service.php` and `tests/test_cli_dropped.php` (`--dropped`), `tests/test_dropped_dashboard.php`, `tests/test_dropped_resume.php`, `tests/test_ui_dropped.php` and `tests/test_ui_dropped_browser.php` (the dashboard's Dropped work group).

## Hierarchy fields

`--list --json` rows and `session_detail` carry two things apart: launch ancestry and waiting.

- `launched_by`: the name of the session that launched this one, or `null` (also `null` once that session's sidecar is gone, for example archived). The detail adds `launched`, the names of the sessions this one launched.
- `waiting_on`: a list of `{name, state, since}` set by `--waiting-on`. `state` is `live` (among the current list rows), `ended` (tracked but not live) or `unknown` (no sidecar; an archived session loses its sidecar, so it reads `unknown`); `since` is a unix time in seconds. A target that is not live is greyed in the UI and dropped from replies once `since` is over 24 hours old; a live target never expires. Expired entries are filtered when read and are not pruned from storage. The caller and targets must be tracked session names, not conversation ids.

## Session tags (stable interface)

Tags are labels on tracked sessions. The vocabulary is open: examples include `worker`, `orchestrator`, `designer`, `test builder`, `implementer`, `runner`, `interpreter`, `reviewer`, `closer`, `curator`, `handoff receiver`, and project labels such as `project sessioneer`. Any tag that follows the validation rules is accepted; these names are conventions, not a closed list.

Tags are lowercased; hyphens and underscores become spaces; whitespace runs collapse and leading or trailing whitespace is removed. A tag must be 1–32 characters and match lowercase letters or digits separated by single spaces. Invalid values fail with `invalid tag: <input>`. Duplicate normalized tags collapse while keeping their first occurrence. At most 8 tags may be stored per session; exceeding the limit fails without truncating. Commas separate tags in list arguments and empty list elements are ignored. An edit that leaves no tags is refused; use `--tag-set none` to clear the list. `none` is special only as the entire `--tag-set` value.

Tag edits target `--session TARGET` (a tracked session name or conversation id) or the caller (`SESSIONEER_SELF`, falling back to `CODEX_THREAD_ID`). They require exactly one of `--tag-add`, `--tag-remove` or `--tag-set`, with no prompt or other action. Outside a session, provide `--session`. The host reply is `{ok:true,tags:[...]}` or `{ok:false,error}`; `--json` prints that reply. Text output is `tags: a, b` or `tags: none`. Errors go to stderr and exit 1.

`--tag` is repeatable for launch and list filtering. On launch it adds tags after the launch; for `--list`, `--peers` and `--spawned`, all requested tags must be present and there is no filter-count limit. No matches produce empty output and exit 0. The host rows for list, peers, spawned and show carry `tags`; `--show` prints a tags line only when non-empty. `--whoami` stays a bare name unless `--json` requests `{name, conversation_id, tags}`. A launch returns its resulting `tags`; if reused or resumed tags cannot be merged under the eight-tag limit, the session launch succeeds, keeps its prior tags, and reports `tags_error` on stderr.

Tags belong to the tracked session record, not to the conversation. A session
Sessioneer does not track cannot be tagged. A session that gets a new record
(an archived conversation resumed under a new name, or a switch between terminal
and headless) starts without tags, so set them again.

For programs, list and session-detail JSON rows expose `tags` as an array of normalized strings (empty when none); tag filters use `tag_filter`, and launch requests use `tags`. The `tags_set` host action takes `session`, `mode` (`add`, `remove` or `set`) and a `tags` array, and returns `{ok,tags}` or `{ok:false,error}`.

## Quota field

Every `--list --json` row carries `quota_exhausted`: `true` when the row's own account has a reading and its session or week bucket is at 100 percent or more with a reset that is unknown or later than now (a reset equal to now has passed), `false` when the reading is known and nothing is exhausted, `null` when there is no usable reading or the reader fails. The account key is `claude/<profile>` (`personal` when the profile is null), `codex/default`, or the agent id for any other agent; a row never uses another account's reading. The host reads each key once per list call. `QuotaService::get_quota()` takes about 0.5 s on the development box (median of 10 calls, one of its five readers is a network call), so the shared reader caches its result for 30 seconds in `flow-quota.json` under the cache directory (each host request is its own process, so memory would not help); the file is written to a temporary name and renamed over the target, and a cache directory that cannot be created or written is logged with `error_log` (message names `flow-quota`) while the list carries on uncached; a missing or corrupt file is silently re-read. A reading can be up to 30 seconds old.

## Resume packet

`--resume-packet ID` reads one Dibs task through `SESSIONEER_STEP_CMD`, in the host agent's environment: a shell command run as `sh -c '<command> "$1"' sh <step-id>` that prints the task as JSON (`id`, `title`, `state`, `step` with `doneWhen`, `evidence` and `filesLikely`, and `comments.items` with `id`, `body` and `createdAt`; a task that is not a plan step has no `step` key and supplies `body` and `bodyTruncated` instead). The limit is `SESSIONEER_STEP_CMD_TIMEOUT_SECONDS` (default 30). For Dibs that is `docker exec -u www-data dibs-app php artisan todo:agent:show` (see `host-agent/.env.example`).

The checkpoint is the newest comment (by `createdAt`) that has a line that is exactly `State:`; its `workdir:` line names the work tree. Git facts are read live from that directory (or `--workdir` with `--launch`), never taken from the comment. The previous session is best effort: it comes from `SESSIONEER_DROPPED_CMD` when set, else from a tracked session bound to the step, and is left out when neither knows. The packet starts with `Continue from the handoff in Dibs task ID.`, so `--wake` and fresh-start wake jobs accept it unchanged.

With `--launch` the host starts the session through the same path as a plain launch (Claude, headless) and refuses, leaving no session behind, when the step cannot be read or is not open, there is no existing absolute `workdir`, or `--effort` is not a Claude level.

## Adopt a plan

`--adopt ID` makes a new session the manager of Dibs plan `ID` from the plan's own state. It needs four commands in the host agent's environment (see `host-agent/.env.example`); each is required, because a missing answer would make the board wrong:

- `SESSIONEER_STEP_CMD`: run once for the plan and once per open child, as for `--resume-packet`. The plan document supplies `children` (`id`, `title`, `state`); each open child supplies `step.blockedBy` (`id`, `state`).
- `SESSIONEER_LIVE_CLAIMS_CMD`: the live claims, as a JSON list with `issueId`, `agentName` and `isCurrentlyAlive`.
- `SESSIONEER_DROPPED_CMD`: the lapsed claims, as for `--dropped`.
- `SESSIONEER_CLAIMS_CMD`: the `--held-by` check, asked about the holder of each lapsed step.

Each child is one board line, in plan order, in the first state that fits: `done` (closed), `live` (a live claim row with `isCurrentlyAlive` not false), `lapsed` (open with a dropped row), `blocked` (open and some `blockedBy` step not closed; the open blockers are listed), `unclaimed`. A lapsed step whose previous holder still holds a live claim elsewhere is shown `unclaimed` with a note naming that holder. The worker is the session whose conversation id is the last `:` part of the claim's `agentName` (`<agent>:<session name>:<conversation id>`), shown as `<session name> (<agent> conversation <id>)`, else the bare `agentName`. Closed steps appear only as a count and their ids. Titles are one line, control characters removed, cut at 120 bytes; the prompt is at most 8000 bytes, and when open steps do not fit the last ones are cut and a `[cut: N more open steps]` line says how many.

The plan is refused when it is not `OPEN`, has no children, has more than 40 open children, or has a live claim on the plan itself (the manager holds it); `--force` overrides only the last. Refusals apply to `--dry-run` too. With `--dry-run` the prompt is printed and nothing starts. Otherwise the session starts in `--workdir` (default: the current directory) as Claude, headless, with `task_id` set to the plan and the caller as parent, and the tags `orchestrator` and `project <name>` are added; `<name>` is the directory name of the git main work tree (a linked work tree resolves to it), else of the workdir. A name that is not a valid tag drops only that tag and the reply carries `tags_error`. With `--json` the reply has `ok`, `name`, `plan_id`, `prompt`, `board` and `tags` (with `dry_run: true` and without `name` and `tags` for a dry run).

A remote MCP client reaches a subset of these commands through the tools in [mcp.md](mcp.md).

## Format bypass log

`FormatBypassLog` (`host-agent/lib/Services/FormatBypassLog.php`) reads the stop gate's log of final replies that skipped the section format (rule 1226). It only reads. The path is the constructor argument, else the `FORMAT_BYPASS_LOG` environment variable, else `~/.local/state/stop-gate/format-bypass.jsonl`. The file holds one JSON object per line. `recent(limit)` (default 50) returns up to `limit` decoded entries, newest first, and skips blank, malformed and non-object lines. A missing or unreadable file gives an empty list.
