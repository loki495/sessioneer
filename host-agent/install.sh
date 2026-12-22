#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(dirname "$SCRIPT_DIR")"
UNIT_DIR="$HOME/.config/systemd/user"
RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"

# agent.php unconditionally requires vendor/autoload.php (lib/Push.php's
# Web Push dependency) - a missing vendor/ breaks the host agent entirely,
# not just the push feature, so this is no longer optional the way it
# might look from the push feature being itself opt-in.
if [ ! -d "$REPO_ROOT/vendor" ]; then
    echo "Installing Composer dependencies..."
    composer install --no-interaction --working-dir="$REPO_ROOT"
fi

if [ ! -f "$SCRIPT_DIR/.env" ]; then
    cp "$SCRIPT_DIR/.env.example" "$SCRIPT_DIR/.env"
    echo "Created $SCRIPT_DIR/.env from .env.example - edit it (CLAUDE_BIN at"
    echo "least - see below) before this actually works."
fi

# CLAUDE_BIN has no safe default (see Config::claude_bin()), but PATH is a
# reasonable place to find it: record what `command -v claude` resolves to
# (the same way CODEX_BIN is recorded below), so the headless manager gets
# installed on a fresh setup instead of silently staying off. Only warn when
# there is genuinely nothing to record.
if ! grep -qE '^CLAUDE_BIN=\S' "$SCRIPT_DIR/.env" 2>/dev/null; then
    DETECTED_CLAUDE_BIN="$(command -v claude 2>/dev/null || true)"

    if [ -n "$DETECTED_CLAUDE_BIN" ]; then
        printf '\nCLAUDE_BIN=%s\n' "$DETECTED_CLAUDE_BIN" >> "$SCRIPT_DIR/.env"
        echo
        echo "CLAUDE_BIN not set in $SCRIPT_DIR/.env - recorded $DETECTED_CLAUDE_BIN (from PATH)."
    else
        echo
        echo "WARNING: CLAUDE_BIN is not set in $SCRIPT_DIR/.env and no 'claude' is on PATH -"
        echo "New Session will fail until it is. Run \`which claude\` and set it, e.g.:"
        echo "  CLAUDE_BIN=/path/to/claude"
    fi
fi

# The systemd unit files are checked in as templates (@REPO_ROOT@/
# @PHP_BIN@/@SOCKET_GROUP@ placeholders, never a literal path baked in) -
# substituted here into the real files systemd actually reads, rather than
# a plain `cp`, so a fresh clone on a different machine (different
# username, different clone location) gets units that actually point at
# ITS OWN paths instead of silently carrying over the original author's.
PHP_BIN="$(command -v php)"
SOCKET_GROUP="$(id -gn)"
HOME_DIR="$HOME"
# opencode-serve.service needs the real `opencode` binary path. Prefer the
# explicitly-configured OPENCODE_BIN from .env (same source Config::
# opencode_bin() reads), falling back to PATH so a fresh clone without a
# .env yet still installs a unit whose ExecStart isn't a literal empty path.
OPENCODE_BIN="$(grep -E '^OPENCODE_BIN=\S' "$SCRIPT_DIR/.env" 2>/dev/null | head -1 | cut -d= -f2- || true)"
if [ -z "$OPENCODE_BIN" ]; then
    OPENCODE_BIN="$(command -v opencode || true)"
fi
OLLAMA_BIN="$(command -v ollama || true)"
# Quick Prompt's optional router model, served on the address QUICK_PROMPT_ROUTER_URL names.
OLLAMA_HOST="$(grep -E '^QUICK_PROMPT_ROUTER_URL=\S' "$SCRIPT_DIR/.env" 2>/dev/null | head -1 | cut -d= -f2- || true)"
OLLAMA_HOST="${OLLAMA_HOST#*://}"
OLLAMA_HOST="${OLLAMA_HOST%%/*}"
# The chat server `--agent ollama` talks to (OLLAMA_URL, default 127.0.0.1:11434).
OLLAMA_CHAT_HOST="$(grep -E '^OLLAMA_URL=\S' "$SCRIPT_DIR/.env" 2>/dev/null | head -1 | cut -d= -f2- || true)"
OLLAMA_CHAT_HOST="${OLLAMA_CHAT_HOST:-127.0.0.1:11434}"
OLLAMA_CHAT_HOST="${OLLAMA_CHAT_HOST#*://}"
OLLAMA_CHAT_HOST="${OLLAMA_CHAT_HOST%%/*}"
CODEX_BIN="$(grep -E '^CODEX_BIN=\S' "$SCRIPT_DIR/.env" 2>/dev/null | head -1 | cut -d= -f2- || true)"
if [ -z "$CODEX_BIN" ]; then
    CODEX_BIN="$(command -v codex || true)"
fi

render_unit() {
    sed \
        -e "s|@REPO_ROOT@|$REPO_ROOT|g" \
        -e "s|@PHP_BIN@|$PHP_BIN|g" \
        -e "s|@SOCKET_GROUP@|$SOCKET_GROUP|g" \
        -e "s|@OPENCODE_BIN@|$OPENCODE_BIN|g" \
        -e "s|@CODEX_BIN@|$CODEX_BIN|g" \
        -e "s|@OLLAMA_BIN@|$OLLAMA_BIN|g" \
        -e "s|@OLLAMA_HOST@|$OLLAMA_HOST|g" \
        -e "s|@OLLAMA_CHAT_HOST@|$OLLAMA_CHAT_HOST|g" \
        -e "s|@HOME@|$HOME|g" \
        "$SCRIPT_DIR/systemd/$1" > "$UNIT_DIR/$1"
}

mkdir -p "$UNIT_DIR"
render_unit sessioneer-agent.socket
render_unit sessioneer-agent@.service

systemctl --user daemon-reload
systemctl --user enable --now sessioneer-agent.socket

echo "Installed. Socket should now exist at: $RUNTIME_DIR/sessioneer-agent.sock"
ls -la "$RUNTIME_DIR/sessioneer-agent.sock"

echo
echo "The container's own .env needs APP_GID set to match SocketGroup"
echo "above (\"$SOCKET_GROUP\"): $(getent group "$SOCKET_GROUP" | cut -d: -f3)"

# Push-notification timer: files installed, deliberately NOT enabled/started
# here - it's a no-op until VAPID keys are generated and set in .env anyway
# (see push_configured() in lib/Push.php), and starting a new recurring
# background service is worth a deliberate opt-in rather than happening
# silently on every install.sh run. See the README for the full setup
# (generate keys, set them in .env, then enable the timer yourself).
render_unit sessioneer-push-check.service
cp "$SCRIPT_DIR/systemd/sessioneer-push-check.timer" "$UNIT_DIR/sessioneer-push-check.timer"
systemctl --user daemon-reload

echo
echo "Push-notification timer units installed but NOT enabled - see the"
echo "README's \"Web Push notifications\" section, then run:"
echo "  systemctl --user enable --now sessioneer-push-check.timer"

# Antigravity quota-poll timer: same "installed, not auto-enabled" reasoning
# as the push-check timer above - a no-op until ANTIGRAVITY_BIN is set in
# .env anyway (see antigravity_quota_poll.php), and starting a new
# recurring background service is worth a deliberate opt-in.
render_unit sessioneer-antigravity-quota-check.service
cp "$SCRIPT_DIR/systemd/sessioneer-antigravity-quota-check.timer" "$UNIT_DIR/sessioneer-antigravity-quota-check.timer"
systemctl --user daemon-reload

echo
echo "Antigravity quota-poll timer units installed but NOT enabled - only"
echo "useful if you've set ANTIGRAVITY_BIN in .env, then run:"
echo "  systemctl --user enable --now sessioneer-antigravity-quota-check.timer"

# Session-flow reaper: archives a rotated source once it is idle and claim-free.
# Enabled here only when SESSIONEER_CLAIMS_CMD is set in .env; without it the reaper has nothing to check.
render_unit sessioneer-flow-reap.service
cp "$SCRIPT_DIR/systemd/sessioneer-flow-reap.timer" "$UNIT_DIR/sessioneer-flow-reap.timer"
systemctl --user daemon-reload

echo
if grep -qE '^SESSIONEER_CLAIMS_CMD=\S' "$SCRIPT_DIR/.env" 2>/dev/null; then
    systemctl --user enable --now sessioneer-flow-reap.timer
    echo "Session-flow reap timer enabled (SESSIONEER_CLAIMS_CMD is set in .env)."
else
    echo "Session-flow reap timer units installed but NOT enabled - only useful once"
    echo "SESSIONEER_CLAIMS_CMD is set in .env, then run:"
    echo "  systemctl --user enable --now sessioneer-flow-reap.timer"
fi

# History import: imports the ledger's conversations into history.sqlite once a minute.
# Installed but never enabled here: turning it on is a deliberate step (docs/state.md).
render_unit sessioneer-history-import.service
cp "$SCRIPT_DIR/systemd/sessioneer-history-import.timer" "$UNIT_DIR/sessioneer-history-import.timer"
systemctl --user daemon-reload

echo
echo "History import timer units installed but NOT enabled - to start importing"
echo "transcripts into history.sqlite, run:"
echo "  systemctl --user enable --now sessioneer-history-import.timer"

# History snapshots: copies Claude transcripts nearing cleanupPeriodDays once a day.
# Installed but never enabled here, same as the import timer (docs/state.md).
render_unit sessioneer-history-retention.service
cp "$SCRIPT_DIR/systemd/sessioneer-history-retention.timer" "$UNIT_DIR/sessioneer-history-retention.timer"
echo "History retention timer installed but NOT enabled. After reviewing eligibility:"
echo "  systemctl --user enable --now sessioneer-history-retention.timer"

render_unit sessioneer-history-snapshot.service
cp "$SCRIPT_DIR/systemd/sessioneer-history-snapshot.timer" "$UNIT_DIR/sessioneer-history-snapshot.timer"
systemctl --user daemon-reload

echo
echo "History snapshot timer units installed but NOT enabled - to copy Claude"
echo "transcripts before cleanupPeriodDays deletes them, run:"
echo "  systemctl --user enable --now sessioneer-history-snapshot.timer"

# History lifecycle hook unit: the Stop, SessionEnd and PreCompact hooks start one instance per
# conversation (sessioneer-history-hook@<conversation id>.service). Installed here, never
# started or enabled: until both this unit and the hooks are installed the hooks do nothing.
render_unit sessioneer-history-hook@.service
systemctl --user daemon-reload

# OpenCode headless server: unlike the two timers above, this one IS
# enabled/started here - it's a live long-running daemon with no
# un-configured no-op state (a missing OPENCODE_BIN either fails the
# render or is caught by the health-check box), and the web UI/agent
# reads opencode.db directly regardless, so this server is genuinely part
# of the running setup rather than an opt-in extra. See
# PushHealthService::health_check() for the matching health-box entry.
if [ -n "$OPENCODE_BIN" ]; then
    render_unit opencode-serve.service
    render_unit sessioneer-opencode-events.service
    systemctl --user daemon-reload
    systemctl --user enable --now opencode-serve.service
    systemctl --user enable --now sessioneer-opencode-events.service
    echo
    echo "opencode-serve.service and sessioneer-opencode-events.service installed and enabled."
    systemctl --user is-active opencode-serve.service || true
    systemctl --user is-active sessioneer-opencode-events.service || true

else
    echo
    echo "WARNING: OPENCODE_BIN not set and no 'opencode' on PATH -"
    echo "opencode-serve.service NOT installed. Run \`which opencode\` and"
    echo "set OPENCODE_BIN in host-agent/.env, then re-run install.sh."
fi

# Quick Prompt's optional prompt router (docs/quick-prompt.md) needs a local
# Ollama. It is installed and started only when QUICK_PROMPT_ROUTER_URL is set
# to a loopback address (Ollama has no authentication) and `ollama` exists.
case "$OLLAMA_HOST" in
    127.0.0.1:*|localhost:*|'[::1]:'*)
        if [ -n "$OLLAMA_BIN" ]; then
            render_unit sessioneer-ollama.service
            systemctl --user daemon-reload
            systemctl --user enable --now sessioneer-ollama.service
            echo
            echo "sessioneer-ollama.service installed and enabled on $OLLAMA_HOST (pull the router model: ollama pull qwen3:4b)."
        else
            echo
            echo "WARNING: QUICK_PROMPT_ROUTER_URL is set but 'ollama' is not on PATH - the prompt router will be inactive."
        fi
        ;;
    '') ;;
    *)
        echo
        echo "QUICK_PROMPT_ROUTER_URL is not a loopback address: sessioneer-ollama.service NOT installed (run your own Ollama there)."
        ;;
esac

# Chat sessions (`--agent ollama`) get their own loopback server so a turn
# never evicts the router's model. Same loopback-only rule as above.
case "$OLLAMA_CHAT_HOST" in
    127.0.0.1:*|localhost:*|'[::1]:'*)
        if [ -n "$OLLAMA_BIN" ] && [ "$OLLAMA_CHAT_HOST" != "$OLLAMA_HOST" ]; then
            render_unit sessioneer-ollama-chat.service
            systemctl --user daemon-reload
            systemctl --user enable --now sessioneer-ollama-chat.service
            echo
            echo "sessioneer-ollama-chat.service installed and enabled on $OLLAMA_CHAT_HOST (pull a chat model: ollama pull qwen3:4b)."
        fi
        ;;
    *)
        echo
        echo "OLLAMA_URL is not a loopback address: sessioneer-ollama-chat.service NOT installed (run your own Ollama there)."
        ;;
esac

# Codex is always headless in Sessioneer. The bridge owns the long-lived
# bidirectional app-server connection needed for approvals and questions;
# no Codex process is spawned into tmux.
if [ -n "$CODEX_BIN" ]; then
    if ! grep -qE '^CODEX_BIN=\S' "$SCRIPT_DIR/.env" 2>/dev/null; then
        printf '\nCODEX_BIN=%s\n' "$CODEX_BIN" >> "$SCRIPT_DIR/.env"
    fi
    render_unit sessioneer-codex-bridge.service
    systemctl --user daemon-reload
    systemctl --user enable --now sessioneer-codex-bridge.service
    echo
    echo "sessioneer-codex-bridge.service installed and enabled (native app-server; no tmux)."
else
    echo
    echo "WARNING: no 'codex' on PATH and CODEX_BIN is unset - Codex sessions are unavailable."
fi

# Claude Code headless sessions (no tmux pane): the manager owns one long-lived
# `claude -p` stream-json process per active session and answers the request-
# per-process host agent over a UNIX socket, like the Codex bridge above. It
# needs CLAUDE_BIN and is an idle no-op until a headless session is created;
# tmux Claude sessions are unaffected either way.
# Without pcntl the manager cannot catch SIGTERM, so a `systemctl stop` would
# kill it before it could close its children gracefully.
if ! "$PHP_BIN" -r 'exit(function_exists("pcntl_async_signals") ? 0 : 1);'; then
    echo
    echo "WARNING: $PHP_BIN has no pcntl extension - the Claude headless manager will run,"
    echo "but cannot stop its sessions gracefully on shutdown. Enable pcntl for this PHP."
fi

if grep -qE '^CLAUDE_BIN=\S' "$SCRIPT_DIR/.env" 2>/dev/null; then
    render_unit sessioneer-claude-headless-manager.service
    systemctl --user daemon-reload
    systemctl --user enable --now sessioneer-claude-headless-manager.service
    echo
    echo "sessioneer-claude-headless-manager.service installed and enabled (headless Claude sessions; no tmux)."
else
    echo
    echo "sessioneer-claude-headless-manager.service NOT installed - set CLAUDE_BIN in $SCRIPT_DIR/.env and re-run this script."
fi

# OpenCode Sessioneer plugin: a fallback pending-permission signal (see
# host-agent/opencode-plugins/sessioneer-permissions.js). v2 serves pending
# permissions from GET /api/permission/request, which the host-agent reads
# first; the plugin records permission.ask events to a store the host-agent
# falls back to for any permission the server's own list does not show. It must
# load in the SERVE process (not just the TUIs), so it's installed here as a
# global plugin and the serve enable--now below picks it up.
# opencode-serve.service is enabled/restarted earlier in this script.
if [ -n "$OPENCODE_BIN" ]; then
    mkdir -p "${XDG_CONFIG_HOME:-$HOME/.config}/opencode/plugins"
    cp "$SCRIPT_DIR/opencode-plugins/sessioneer-permissions.js" "${XDG_CONFIG_HOME:-$HOME/.config}/opencode/plugins/sessioneer-permissions.js"
    echo
    echo "Sessioneer OpenCode plugin installed to ${XDG_CONFIG_HOME:-$HOME/.config}/opencode/plugins/sessioneer-permissions.js."
    echo "NOTE: opencode-serve.service was (re)started above so the serve loads it; the load is verified by the health-check box."
fi

echo
echo "Lingering must be enabled for this user so the socket survives"
echo "logouts/reboots without an active login session:"
loginctl show-user "$(whoami)" -p Linger 2>/dev/null || true
echo "If that shows Linger=no, run: sudo loginctl enable-linger $(whoami)"
