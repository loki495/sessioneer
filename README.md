# Sessioneer

[![CI](https://github.com/loki495/sessioneer/actions/workflows/ci.yml/badge.svg)](https://github.com/loki495/sessioneer/actions/workflows/ci.yml) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A self-hosted, LAN-only web UI for managing coding-agent sessions - Claude
Code (headless with no terminal by default, or `cc-*` in tmux), Antigravity
(`ag-*`, tmux-driven), OpenCode (native `ses_*`
IDs through its headless server by default, `oc-*` tmux as a fallback), and
Codex (native thread UUIDs, headless only, no tmux at all), plus local Ollama
models (`ollama-headless-*`, headless, chat only) - on your own dev
box. See blocked prompts, answer
them, send messages, view transcripts, and kill sessions, all from a phone
or any browser on your network. No accounts, no login - see "Network
binding" below for how access is actually controlled.

> **Early access**: Sessioneer is pre-release software (every GitHub release so far
> is marked pre-release, and there is no changelog yet). Interfaces, the on-disk
> state and the host-agent protocol may change between releases.

> **Note on scope**: this project's primary author runs it as a personal
> tool on their own machine, so day-to-day development is driven by that
> use case. It's shared here as a working example and a starting point for
> your own setup, not as a polished, actively-triaged public product -
> issues and PRs are welcome (see [CONTRIBUTING.md](CONTRIBUTING.md)), but
> treat it as "read the code, adapt it" rather than "install and forget."

## Screenshots

The dashboard lists tracked Claude Code, Codex, OpenCode, Antigravity and
Ollama sessions currently running on your box, one card per session, with a
filter for what needs input and the starred ones first:

![Dashboard listing active sessions](docs/screenshots/dashboard.png)

A session waiting on a tool-permission approval, with the numbered choices (1. Yes / 2. No)
answerable right in the browser:

![A session showing a blocked tool-permission prompt with numbered Yes/No choices](docs/screenshots/blocked-prompt.png)

The same two screens on a phone-sized viewport (this app is an installable
PWA, meant to be added to an iOS/Android home screen):

<img src="docs/screenshots/mobile-dashboard.png" alt="Dashboard on a mobile viewport" width="400">
<img src="docs/screenshots/mobile-blocked-prompt.png" alt="Blocked prompt on a mobile viewport" width="400">

The screenshots come from a canned demo agent with made-up sessions, never
from a real one.

## What it does

> For the exhaustive capability list and the per-agent coverage matrix
> (which agents support which feature, and where parity is partial), see
> [`docs/features.md`](docs/features.md).

- **Session list**: name/title, working directory, relative last-active
  time, agent, account and runtime, live context-usage percentage, and flow
  state (`idle` / `working` / `blocked`). Filter by needs-input, working or
  idle; star the sessions you care about and hide the idle ones you don't.
- **Blocked-on-input warning**: if a session needs a human decision (folder
  trust on first launch in a new directory, a tool-permission approval, a
  user input prompt), it shows with a count and an answer button, on the
  dashboard or straight on the session page.
- **Approve/deny tool permissions**: tool-use requires explicit approval in
  some agents (Claude Code, Antigravity); Sessioneer shows the blocked
  prompt in full (command, arguments, what's being written) and lets you
  approve or deny without touching the terminal.
- **Answer `AskUserQuestion` / `UserPrompt` prompts**: some agents ask
  follow-up questions during a run (`"which one: A or B?"`); Sessioneer
  shows them and collects answers, including typed answers.
- **Launch, drive and inspect from the command line**: `bin/sessioneer`
  starts, resumes, waits for, shows, answers, takes over and stops sessions
  for every supported agent, and lists the other sessions in a repository.
  See ["Command line"](#command-line) below and [`docs/cli.md`](docs/cli.md).
- **Quick Prompt (optional)**: a bearer-token `POST /api/quick-prompt` starts a
  new headless session from a phone shortcut (see "iOS Quick Prompt" below).
- **Remote MCP server (optional)**: a `POST /mcp` with its own OAuth 2.1 login,
  so a claude.ai connector can see session end states and, when you allow it,
  send a session a message or answer its prompt ([docs/mcp.md](docs/mcp.md)).
- **End-state webhook (optional)**: a signed JSON POST to a URL you choose when a
  session needs you, errors or finishes ([docs/webhook.md](docs/webhook.md)).
- **Rename sessions**: from a session card's `...` menu or the session page's
  details, set your own name for any session; leave it empty to go back to the
  agent's title.
- **Kill sessions**: stop a running session without killing the whole
  terminal/tmux. Its conversation stays resumable.
- **View transcripts**: read the full conversation history for a session,
  including all tool calls and results, images and attachments, with search
  inside the session or across every session (live and archived).
- **Archived sessions**: browse finished conversations and resume one as a
  new live session.
- **Mobile-first PWA**: responsive design, light and dark themes, works as an
  installed home-screen icon on iOS/Android, with Web Push notifications for
  sessions that need you or stopped (see "Web Push notifications" below).

The UI is the current, mobile-first redesign: `/` is the dashboard,
`/session` a session and `/archived-session` an archived conversation.

## Command line

`bin/sessioneer` is the host-side command-line client for the same host agent
the dashboard talks to, for scripts and for other agents' sessions. It needs no
login or token, and any process running as you already has its access. Put it
on your `PATH` with `ln -s "$PWD/bin/sessioneer" ~/.local/bin/sessioneer`.

```bash
# new headless Claude session with a first prompt
sessioneer --workdir ~/www/app --model sonnet --mode plan "Review the failing test"

# continue a conversation (a tracked session receives the prompt, no second process)
sessioneer --resume <conversation-id> "Now apply the fix"

# run to completion, then print the final answer
sessioneer --wait --timeout 600 "Summarise the open TODOs"

# a session is blocked on a prompt: read it, answer it safely
sessioneer --show <session>
sessioneer --answer <session> --option 1 --expect Yes

# list terminal Claude processes Sessioneer did not start, and take one over
sessioneer --bare
sessioneer --take-over <pid>

# talk to another session, from inside a session
sessioneer --peers
sessioneer --send <session> "The migration on my branch is ready to review"

# tag the new session, or filter peers by tag
sessioneer --tag 'project sessioneer,reviewer' --workdir ~/www/sessioneer "Review the change"
sessioneer --peers --tag reviewer

# decide whether to continue, checkpoint, rotate or wait (reads state, never acts)
sessioneer --next

# start a fresh session from a Dibs handoff; the old one keeps running
sessioneer --rotate --handoff <dibs-task-id>

# stop a session, or print the last known usage for every agent as JSON
sessioneer --kill <session>
sessioneer --usage
```

`--agent` picks `claude` (default), `codex`, `opencode` or `ollama`; `--model`,
`--effort`, `--mode`, `--profile` and the tool flags cover the launch options
each agent supports. `--json` prints machine-readable output.
[`docs/cli.md`](docs/cli.md) has every flag, the exact refusal rules and the
agent-specific notes.

## Network binding (read this)

There is **no dashboard login** - the network binding *is* its access control. The optional Quick Prompt endpoint additionally requires its own bearer token. The optional MCP server requires its own OAuth token, and only its paths may be exposed publicly ([docs/mcp.md](docs/mcp.md), "Exposing it"). This
app is intentionally **not** meant to be reachable from the public
internet - it can create and kill agent sessions on your machine.

- `docker-compose.yml` publishes the port as
  `"${BIND_ADDR}:${APP_PORT}:80"`. Set `BIND_ADDR` in `.env` to your
  machine's actual **LAN IP** (e.g. `192.168.1.50`), never `0.0.0.0`. Leave
  it at the default `127.0.0.1` if you only want to reach it from the host
  itself (e.g. via an SSH tunnel).
- If you put a reverse proxy in front of it, make sure **that proxy** is
  also LAN-only - it's easy to have this app's own bind address correctly
  restricted while an existing shared reverse proxy in front of it is
  bound more broadly, silently exposing this app anyway.
- The app only answers to `localhost`, `127.0.0.1`, `::1`, `BIND_ADDR` and
  the hostnames in `ALLOWED_HOSTS` (other `Host` headers get a 421), so a
  web page using DNS rebinding can't reach it. If you browse to it by any
  other name, such as a reverse-proxy hostname, add that name to
  `ALLOWED_HOSTS`.
- Consider a host firewall rule (`iptables`/`ufw`/`nftables`) restricting
  inbound `APP_PORT` to your LAN subnet as defense in depth.

## Requirements

- Linux with systemd user services (`systemd --user`) for the host agent.
- PHP 8.3+ on the host, with `pdo_sqlite` (`php -m | grep sqlite`) and, for
  a graceful shutdown of headless Claude sessions, `pcntl`. CI runs PHP 8.3, the minimum.
- Composer, and Docker with Docker Compose.
- `tmux`, if you use Antigravity (always tmux-driven), run Claude Code in a
  terminal instead of headless, or want OpenCode's tmux fallback.
- At least one of the CLIs you plan to manage: [Claude
  Code](https://claude.com/claude-code), [Codex](https://github.com/openai/codex),
  [OpenCode](https://opencode.ai), or Antigravity's `agy`. Sessioneer manages
  sessions for whichever of these you have installed; it doesn't install them.

## Setup

**Install and start the host agent before starting the container.** Docker
bind-mounts a source path that doesn't exist yet as an empty directory, so if
the container starts first, the agent socket inside it is a directory instead
of the real socket and every request fails with "Cannot reach host agent."

1. Clone the repo and install the host agent (runs natively under
   `systemd --user`, no containers):
   ```
   git clone https://github.com/loki495/sessioneer.git
   cd sessioneer
   ./host-agent/install.sh
   ```
   It installs Composer dependencies, creates `host-agent/.env` from
   `host-agent/.env.example`, records the `claude` it finds on `PATH` as
   `CLAUDE_BIN`, and enables the agent socket plus the services for each agent
   whose binary is set (the Claude headless manager, the Codex bridge, OpenCode
   serve). Set `CODEX_BIN`, `OPENCODE_BIN` or `ANTIGRAVITY_BIN` in
   `host-agent/.env` (`which <cli>`) for the agents you use, then re-run the
   script. It prints the fix if lingering is off, which the socket needs to
   survive logout and reboot.

   Check that the socket exists and is a socket (`s` in `ls -la`), not a
   directory:
   ```
   ls -la $XDG_RUNTIME_DIR/sessioneer-agent.sock
   ```

2. `cp .env.example .env` and set:
   - `APP_GID` to the group the installer set on the agent socket
     (`install.sh` prints it at the end).
   - `SESSIONEER_AGENT_SOCKET_HOST` to the socket from step 1, normally
     `/run/user/<your-uid>/sessioneer-agent.sock`.
   - `BIND_ADDR` / `APP_PORT`; see "Network binding" above.

3. Build and start the container:
   ```
   docker compose up -d --build
   ```
   PHP/JS edits under `src/` and `public/` never need a rebuild.

4. Open `http://<BIND_ADDR>:<APP_PORT>/` (`http://127.0.0.1:8091/` by default).

5. The dashboard's **Status** tab checks the prerequisites and each agent's
   integration. Its **Install hooks** button merges Sessioneer's Claude Code
   and Codex hooks into your existing hook files, leaving unrelated hooks in
   place. The agent sections below cover the remaining per-agent steps.

**Deploying behind a real web server instead of `php -S`**: point its
document root at `public/`, nothing else. Apache: enable `mod_rewrite` and
use `public/.htaccess` as-is. nginx: add the equivalent of
```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

## Intended use

Sessioneer is meant to be run by an individual, on their own machine, driving
agents signed in with their own account, API key or token. It is not built to be
hosted for other people or offered to third parties as a service, and it has no
user accounts to do that with. The Claude headless runtime runs your own
installed `claude` on your own login (see "Headless runtime" in
[`docs/features.md`](docs/features.md)); Anthropic's Agent SDK terms do not let
a third party offer claude.ai login or its rate limits in their own product, so
check each provider's current terms before running Sessioneer for anyone but
yourself.

## Architecture

For technical details on the container/host-agent split and major implementation decisions, see [`docs/architecture.md`](docs/architecture.md).

## Agent-specific setup and behavior

The common install above is enough to run the UI, but each agent obtains
identity, status, transcripts, prompts, and writes differently. These details
matter when diagnosing an idle-looking session or a prompt that cannot be
answered in Sessioneer.

| Agent | Runtime | Status / prompts | Extra setup |
|---|---|---|---|
| Claude Code | headless by default; tmux optional | tmux: Claude hooks, with narrow pane fallbacks for folder trust and `AskUserQuestion` UI state. Headless: the session process's own event stream, no hooks or pane | Click **Install hooks**; `host-agent/install.sh` installs the headless manager once `CLAUDE_BIN` is set |
| Antigravity | tmux only | Hooks provide lifecycle and conversation identity; the live pane identifies approval dialogs | Install its global hooks; optionally enable its quota timer |
| OpenCode | `opencode serve` by default; tmux fallback | Serve API + SQLite + global permissions plugin; tmux permissions also consult the live pane | Re-run `host-agent/install.sh` after setting `OPENCODE_BIN` |
| Codex | headless only | Bridge attached to the managed app-server daemon shared with Codex Remote (private app-server fallback); persistent queue + Codex hooks | Click **Install hooks**, trust them in Codex, and bootstrap Remote control when sharing with Codex Remote |

`bin/sessioneer --agent opencode` launches a serve-hosted session, reuses a
tracked one or resumes a `ses_*` id; see [`docs/cli.md`](docs/cli.md).

For detailed agent version compatibility and known quirks, see [`docs/agent-compatibility.md`](docs/agent-compatibility.md).

### Claude Code

New Claude sessions run headless by default (below); the tmux runtime
(`cc-*` sessions) is the alternative. In tmux, hooks in
`~/.claude/settings.json` (`SessionStart`, `PreToolUse`,
`PermissionRequest`, `UserPromptSubmit`, and `Stop`) maintain transcript
identity, flow state, permission details, mode, and the last response;
`Stop`, `SessionEnd` and `PreCompact` also ask for an immediate history
import and transcript snapshot ([`docs/hooks.md`](docs/hooks.md)). The
installer merges only Sessioneer's entries and refuses to overwrite malformed
JSON. The health check treats `$HOME`, `${HOME}` and a leading `~` as the home
directory, so a settings file kept in a dotfiles repo with portable paths still
counts as installed (the same goes for the Codex and Antigravity hook checks).
Already-running Claude sessions may need to be resumed or restarted
before newly-installed hooks take effect.

Permission approvals, free-text questions, multi-question
`AskUserQuestion`, message sending, escape, model/mode switching, and manual
`tmux attach` remain available. Folder trust and the currently-visible tab of
an `AskUserQuestion` are the deliberate pane-based exceptions because Claude's
hook payload does not contain enough UI state. Bare-process discovery and
**Take over** are currently Claude-only.

New sessions in the main UI run **headless**, with no terminal: the New Session
form has no "Runs in" picker, an archived session has one **Resume** (headless),
and a session that still runs in a terminal (tmux; Claude or Antigravity) is
listed and opened read-only with a **Take over** action for Claude that moves
it to headless. For a headless session Sessioneer runs the installed
`claude` binary (`claude -p`, stream-json)
on your own logged-in claude.ai account, through the
`sessioneer-claude-headless-manager.service` that `host-agent/install.sh`
installs. This is not the Claude Agent SDK library, which uses an API key or
Claude Platform account and bills pay-as-you-go: Sessioneer keeps API-key
variables out of the process and stops it if Claude reports an API-key
credential. Details and limits are in [docs/features.md](docs/features.md#headless-runtime);
after editing the manager's code, restart it with
`systemctl --user restart sessioneer-claude-headless-manager.service`.

Claude quota data is captured when a tmux session renders its configured status
line and, for headless sessions, from the rate-limit events the manager sees; it
can show unavailable until either has run once.

**Multiple accounts:** to run sessions under more than one Claude account
(e.g. a separate work login), add named profiles to
`host-agent/config/agents.php`, each with its own `config_dir` (the account's
`CLAUDE_CONFIG_DIR`) and optionally its own `bin`. Once configured, the New
Session form shows an Account selector; each configured account's hooks and
status-line quota capture need installing into that account's own
`CLAUDE_CONFIG_DIR`/`settings.json` the same way as the default account
above. A session's account is shown as a small badge on its row, header, and
archived view, and the quota footer shows one row per configured account.

### Antigravity

Sessioneer starts `ag-*` sessions in tmux. Install the four global hooks
(`PreToolUse`, `PostToolUse`, `PreInvocation`, and `Stop`) from the repository
root with:

```bash
php -r 'require "vendor/autoload.php"; print_r(\HostAgent\Services\AntigravityHookService::install_session_hook());'
```

They are merged under the `sessioneer` group in
`~/.gemini/config/hooks.json`, leaving other groups untouched. Because this is
a global Antigravity configuration, the hooks fire for every `agy` process;
the scripts use `SESSIONEER_SESSION_NAME` to make non-Sessioneer sessions a
no-op. Reopen existing sessions after installing or changing them.

The hooks provide working/idle state, tool metadata, and reactive binding to
Antigravity's real conversation ID. Antigravity does not expose an authoritative
"approval is currently visible" event, so Sessioneer confirms and answers the
actual approval dialog through the tmux pane. Model switching changes
Antigravity's account-wide default, not only the current session. The optional
quota poller is installed but disabled by default:

```bash
systemctl --user enable --now sessioneer-antigravity-quota-check.timer
```

### OpenCode

With `OPENCODE_BIN` configured, `host-agent/install.sh` installs and enables
`opencode-serve.service` and `sessioneer-opencode-events.service`, and copies
`host-agent/opencode-plugins/sessioneer-permissions.js` to
`~/.config/opencode/plugins/`. Restart the server and any already-running TUI
sessions after installing or updating the plugin:

```bash
systemctl --user restart opencode-serve.service
```

Headless sessions are the preferred path: Sessioneer talks directly to the
serve API for lifecycle, messages, questions, and permissions. The tmux TUI is
retained as a fallback. OpenCode creates its `ses_*` ID only after the first
prompt; Sessioneer binds it reactively from `opencode.db`. Pending permissions
come from the directory-scoped `GET /api/permission/request`, which Sessioneer
queries once per live session directory; the permissions plugin mirrors the
same request into a local store as a fallback. The Status tab checks both the
service and plugin file.

The events service listens to each tracked headless session's exact OpenCode
directory and records question prompts for Sessioneer's existing answer forms.
It reconnects independently of page visits; normal status polling preserves
pending event-fed questions. Question replies use their server request ID,
with a scoped legacy fallback where the v2 reply endpoint is unavailable.
Check the consumer with `systemctl --user status sessioneer-opencode-events.service`
and `journalctl --user -u sessioneer-opencode-events.service`.

OpenCode supports model selection but not Sessioneer's Claude-style
manual/accept-edits/plan mode vocabulary. Its quota display combines local
SQLite usage with the OpenCode Go usage endpoint when configured.

### Codex: shared threads and ownership

Sessioneer never puts Codex in tmux. `host-agent/install.sh` installs and
enables `sessioneer-codex-bridge.service`, which owns a private, persistent
`codex app-server --stdio` connection for thread creation, the first turn of
an unmaterialized thread, bridge-owned prompt responses, model/effort settings,
and lifecycle operations.
Check or restart it with:

```bash
systemctl --user status sessioneer-codex-bridge.service
systemctl --user restart sessioneer-codex-bridge.service
```

For a thread that already has a persisted rollout, the compose box sends via
Codex's persistent `codex queue --thread ... --message ...` path. That makes a
thread writable from Sessioneer even when Codex Remote started it or currently
has it loaded. Queue writes are FIFO and deferred while a turn is active; they
do not steal the active turn or its prompt ownership. The first message of a
brand-new, not-yet-materialized Sessioneer thread is the one exception and is
sent through the bridge that created it.

To share threads with Codex Remote, its managed daemon must be running with
remote control enabled:

```bash
codex app-server daemon bootstrap --remote-control
codex app-server daemon version
```

Use the absolute `CODEX_BIN` path here if `codex` is not on your shell's
`PATH`.

Rebootstrapping the managed daemon does not delete persisted Codex sessions,
so they remain resumable, but it can interrupt an active turn. Restarting the
Sessioneer bridge likewise clears any stale pending prompt because its response
ID died with the old connection.

The **Install hooks** button adds Sessioneer's observer to
`~/.codex/hooks.json` for `SessionStart`, `UserPromptSubmit`,
`PreToolUse(request_user_input)`, `PermissionRequest`, `PostToolUse`, `Stop`,
`Interrupt`, and `SessionEnd`. These hooks are intentionally passive: they
update Sessioneer's status and [session records](docs/cli.md#session-record)
and always return a neutral response.
Codex requires new or changed non-managed hooks to be reviewed and trusted in
`/hooks`; changing a hook definition changes its trust hash. Reopen or resume
sessions that were already open when the hook configuration changed. See the
[official Codex hooks documentation](https://developers.openai.com/codex/hooks).

The bridge connects to the managed daemon's WebSocket control socket
(`CODEX_DAEMON_SOCKET`, default `~/.codex/app-server-control/app-server-control.sock`),
the same daemon Codex Remote uses. A thread created there is visible in the
Codex app, and the daemon sends an approval or `request_user_input` to every
connection that has the thread loaded, so either side can answer and the other
is told it was resolved. The bridge loads every thread the daemon reports and
every thread that becomes active (a brand-new thread cannot be loaded until its
first turn has run, so it retries for about ten seconds). If the daemon is not
running or the setting is empty, the bridge falls back to a private
`app-server --stdio` child: its threads are invisible to Codex Remote, and a
prompt from a Remote-owned thread is then observability-only (blocked, no answer
buttons, "Approval required in Codex Remote").
The persistent queue solves cross-owner **messages**, not cross-owner **prompt
responses**.

### Ollama (local models)

A local model run by [Ollama](https://ollama.com) can be a session too: pick
`Ollama (local)` in New Session, choose one of the models that server has
pulled, and the conversation appears in the dashboard like any other, with its
transcript, status and last message. It is chat only - no file access, no
tools, no permission prompts - so it is useful for summaries, explanations and
cheap drafts rather than for changing code.

```bash
ollama pull llama3.1:8b            # any chat model, on the server you point at
# host-agent/.env
OLLAMA_URL=http://127.0.0.1:11434  # the default; never the Quick Prompt router's 11435
```

- The model list is read from the server, so nothing needs configuring per
  model; a server that is down is reported as unavailable rather than guessed
  at.
- One turn at a time per session, and a turn can take minutes on a small box:
  the session shows working until the answer lands, and Interrupt stops it.
- Turns run in a detached worker process, which needs PHP's `pcntl` extension
  (standard in a CLI build; the health box says so when it is missing).
- Keep the endpoint on loopback. Ollama has no authentication, so anything else
  is an open model server on your network.
- Conversations live under `$SIDECAR_DIR/ollama/`, which is tmpfs: they do not
  survive a reboot, and killing a session leaves the file with no dashboard
  entry to reopen it.

## Home screen bookmark

On a phone on the same LAN, open `http://<BIND_ADDR>:<APP_PORT>/` (or your
own HTTPS URL if you've set one up - required for Web Push, see below) and
use "Add to Home Screen" (Safari: Share → Add to Home Screen; Chrome: ⋮
menu → Add to Home Screen).

## Web Push notifications

Lets a session that needs you (a pending prompt or a "Waiting on Andres to run/review/decide:"
status line) or stopped on an error reach your phone without the tab open and
polling. While you are away (`sessioneer --away`) a wait pushes at once; otherwise
after two minutes unanswered. `PUSH_LEVEL_*` in `host-agent/.env.example` chooses
what pushes and what only shows in the digest. Off by default on a fresh checkout (no VAPID keys, no
timer running) - every piece is a harmless no-op until you opt in.

0. **Requires HTTPS - a hard platform requirement, not optional.** Service
   Workers (what Web Push is built on) are blocked entirely by the browser
   outside a secure context - plain `http://` never works for this
   specifically, silently (no error, the "Enable notifications" button
   just never appears). You need some way to serve this app over HTTPS
   with a certificate your phone trusts - a reverse proxy (Traefik, Caddy,
   nginx) with either a real certificate (Let's Encrypt, if this is
   reachable enough for that - unlikely for a LAN-only app) or a
   self-signed one you manually trust on your device works.

   If you go the self-signed route on iOS specifically: a "proceed
   anyway" click through Safari's own warning page does **not** carry over
   to a home-screen-installed app's separate WebView context - you need to
   actually install the certificate as a trusted profile (AirDrop/email
   yourself the `.crt`, not the `.key`; Settings will offer "Install
   Profile"; then separately enable full trust for it under Settings →
   General → About → Certificate Trust Settings). Keep the cert's validity
   under 398 days if you want it to be trustable via iOS's Certificate
   Trust Settings at all - Apple caps it there, and a longer-lived cert
   will silently never be trustable that way.

1. **Generate a VAPID keypair** (one-time, on the host):
   ```
   php -r "require 'vendor/autoload.php'; print_r(Minishlink\WebPush\VAPID::createVapidKeys());"
   ```
2. Put the two resulting keys, plus a contact address, in `host-agent/.env`:
   ```
   VAPID_PUBLIC_KEY=...
   VAPID_PRIVATE_KEY=...
   VAPID_SUBJECT=mailto:you@example.com
   ```
3. Reload the page in the browser you want notifications on and tap
   "Enable notifications" (only appears once the keys above are set).
   Requires the site to already be added to the home screen first - iOS
   Safari only exposes the Push API to a home-screen-launched PWA, not a
   regular browser tab.
4. Enable the timer that actually checks for sessions that need you and
   sends the pushes (installed but left disabled by `install.sh`, since
   starting a new recurring background service deserves a deliberate
   opt-in):
   ```
   systemctl --user enable --now sessioneer-push-check.timer
   ```

**iOS's subscription lifecycle is flaky, by design of the platform, not a
bug here**: a subscription can silently die after roughly 1-2 weeks. The
frontend's own mitigation: every page load with an existing subscription
silently re-POSTs it to stay fresh, so simply opening the app periodically
self-heals a subscription that's started to go stale.

See [CONTRIBUTING.md](CONTRIBUTING.md) for the full push-delivery
mechanism, notification-content details, and the quota-push variant.

## Current limitations

- No accounts, no multi-user support — this is a single-operator tool for one person's
  own dev box, gated by network binding, not a login (see "Network binding" above).
- Only manages sessions on the same host the container and host agent run on — no
  remote/multi-host session management.
- Feature parity across agents (Claude Code, Antigravity, OpenCode, Codex) is partial —
  see [`docs/features.md`](docs/features.md) for the exact per-agent coverage matrix.
- Content search currently covers Claude Code and OpenCode; bare/untracked-process
  discovery is Claude Code only.
- Web Push on iOS is inherently flaky (a platform limitation, not a bug here) — a
  subscription can silently die after 1-2 weeks; see "Web Push notifications" above.
- Browser coverage exercises the main rendered interactions, but live calls to
  third-party agent services still require explicit local verification.

## How it's tested

`bash tests/run.sh` runs a hermetic suite of plain PHP test scripts against
an isolated tmux server, throwaway SQLite files and fake agent binaries, so
it never touches your real sessions or spends plan usage. It covers the host
agent protocol, session lifecycle, each agent's prompt parsing against
captured real output, and the web UI, including headless-Chrome browser
tests. CI runs the full suite, PHPStan, a Composer audit and a JS syntax
check on every pull request, and merging to `master` requires it to pass.
`bash tests/run.sh --live` adds opt-in checks against the real installed
agent CLIs.

## iOS Quick Prompt

An optional token-authenticated `POST /api/quick-prompt` starts a new managed headless Claude (auto or plan mode) or Codex (read-only) session. It returns a short terminal answer or a trusted dashboard link after a bounded wait, with shared rate limiting and optional idempotency keys. Explicit first-line hints, or an optional local Ollama router reading the prompt, select validated agent/model/project/account settings; failed sessions and finished one-line answers are archived. [Configuration, API schema, security boundaries, and exact iOS Shortcut actions](docs/quick-prompt.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the architecture deep-dive, file
structure, hook rationale, development workflow, and testing details.

## License

[MIT](LICENSE)
