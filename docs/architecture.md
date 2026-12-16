# Architecture

## Overview

The web UI runs in a Docker container that **never touches tmux, the host process table, or any other host-local process directly** — it only speaks a small JSON request/response protocol over a UNIX socket to a separate, host-native **agent** (`host-agent/`, installed directly on the host, not containerized).

For tmux-backed sessions (Claude Code's tmux runtime, Antigravity, and OpenCode's tmux fallback), this split exists so the container can never accidentally become the process that spawns tmux's own server (which would put it inside the container's filesystem namespace, unreachable from the host).

For headless runtimes (Codex always, OpenCode and Claude Code by default), the host agent instead proxies to a local server process: `codex app-server`, `opencode serve`, or, for Claude Code, a persistent host-native manager that owns one `claude -p` stream-json process per active session. Ollama is the exception that needs no server of its own: the conversation lives in Sessioneer's stores and each turn is a detached worker that calls the model's HTTP API. Either way, everything that has to run in the host's own namespace stays in one place.

**Practically, this means setup has two independent parts:**
- The host agent (native, via systemd `--user`)
- The container (Docker)

The host agent must be installed and running *before* the container starts.

For the full technical details, see the [CONTRIBUTING.md](../CONTRIBUTING.md#architecture-container--host-native-agent) section.

## Major Implementation Decisions

### Container/Host-Agent Split

The container/host-agent split exists for one specific reason: tmux auto-spawns its server as a child of whichever process first talks to an unstarted socket. If the container were that first process, the tmux server (and every session in it) would be born inside the container's own filesystem namespace — unreachable from the host, and pointing at paths that don't exist there.

Keeping all tmux/`/proc` access in a process that's always host-native makes that impossible by construction, not by convention.

### Session State Detection

Session state (blocked/working/idle) comes exclusively from each agent's own structured signal wherever the agent exposes one:
- **Claude Code** uses hooks (tmux runtime) or, for a headless session, the structured events of its own process, written to the session status store by the manager
- **Antigravity** uses hooks for lifecycle/identity and its pane for the actual approval dialog
- **OpenCode** uses its serve API, SQLite, permissions plugin, and (for TUI permissions) its pane
- **Codex** uses a bridge attached to the managed app-server daemon that Codex Remote also uses (a private `app-server --stdio` is the fallback when the daemon is down), and hooks as a fallback signal

Pane parsing is therefore limited to prompt shapes whose owning agent exposes no authoritative structured equivalent, rather than being a generic activity detector.

### Command Invocation

Every command the host agent runs goes through `proc_open()` with the command as an array, never a shell string. This isn't a hardening pass bolted on after the fact — it's the only way the app invokes a command, which rules out shell metacharacter injection by construction rather than by escaping. (Some test helpers and fixtures still shell out, only with escaped or constant arguments.)

### Frontend Compatibility

`public/js/*.js` is deliberately plain ES5 (no `const`/`let`/arrow functions/template literals) — mobile Safari compatibility issues were the repeated reason, since this is a PWA meant to be added to an iOS/Android home screen.

### Quick Prompt API

The token-authenticated `POST /api/quick-prompt` is a small additional socket client flow. The web service validates HTTP authentication/limits, parses explicit routing hints, and makes a bounded dispatch call. The host-side facade validates allowed project aliases and agent/model/account settings, reserves an optional idempotency key, and uses the existing Claude headless runtime/manager or Codex app-server runtime. HTTP completion probes are one-second state reads with per-call deadlines; the managed process outlives the HTTP response and disconnect. No new agent runner or queue is introduced. The container's only new state is its own SQLite rate-limit volume; host session and retry metadata remain host-side. Inline output requires a correlated terminal result and a short tool-free answer. See [Quick Prompt](quick-prompt.md).

### Project Status Page

`/project-status` follows the same split: the container only calls the `project_status` and `project_timeline` socket actions, and the host agent does everything else in `host-agent/lib/Services/ProjectStatus/*`. Dibs is read through configured commands (`SESSIONEER_PROJECTS_*`) that run `docker exec ... php artisan todo:agent:*` and print JSON, never by a direct database read; git is read with array-argv, `--no-optional-locks` commands, so nothing writes a lock or the index. Classification is pure host-side code with no model call. A failed read degrades its own card, or fails the whole page when no count can be trusted, and the assembled page is cached in `sessions.sqlite` with a stale-while-revalidate refresh. See [Project status page](ui.md#project-status-page-project-status) and [socket actions](socket.md#project-status-actions).
