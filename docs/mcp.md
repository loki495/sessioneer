# Remote MCP server

Sessioneer can expose a small [Model Context Protocol](https://modelcontextprotocol.io) server at
`POST /mcp`, so a remote client such as a claude.ai custom connector can see what your sessions are
doing: which ones finished, are working, wait on a permission or question, hit a quota or errored.
It is off by default.

Reading is the default: twelve read tools. Ten write tools (`send_message`, `answer_prompt`,
`launch_session`, `resume_session`, `kill_session`, `schedule_wake`, `cancel_wake`, `schedule_reset`,
`rotate_session`, `offer_rotation`) exist only when you turn on `MCP_WRITE_ENABLED` and also tick the
write checkbox when you approve the client, so a token from an ordinary approval can only read.

The web container sends the host agent exactly two actions. `mcp_read` reaches
`HostAgent\Mcp\McpReadService`, which refuses every tool not on its read allowlist. `mcp_write`
reaches `HostAgent\Mcp\McpWriteService`, which refuses every tool not on its ten-tool allowlist and
hands the eight run tools to `McpRunService`. No model is called,
and every reply passes through `TranscriptRedactor` before it leaves the host. A value the redactor
cannot process (a regex error on a very large string) is replaced whole by `[redacted]`.
It also replaces the user and password of a URL (`scheme://user:pass@host`) and the value of an environment-style
assignment whose name ends in `PASSWORD`, `PASSWD`, `PWD`, `SECRET`, `TOKEN`, `API_KEY`, `APIKEY` or `_KEY`, with or without
an underscore before the suffix.

## Tools

| Tool | Arguments | Returns |
| --- | --- | --- |
| `list_sessions` | `filter` (one of `working`, `blocked_permission`, `blocked_question`, `quota`, `errored`, `finished`, `unknown`), `since` (unix time) | Tracked sessions with their end state |
| `get_session` | `target` (session name or conversation id, required), `history` (0 to 50 messages) | One tracked session: a fixed set of fields (`McpSessionView`) and its recent transcript. A terminal process that has no tracked session is never returned, and neither is an archived conversation that only the launch ledger knows. In the transcript only message and plan text are kept; a tool call, tool result, image or unknown block is reduced to its `kind` |
| `digest` | `since` (unix time) | Recent activity across sessions |
| `quota_resets` | none | When each account quota next resets |
| `list_ai_docs` | none | The tracked AI workflow docs (`path`, `bytes`) under `MCP_AI_DOCS_ROOT` |
| `get_ai_doc` | `path` (relative, from `list_ai_docs`, required) | One doc's content |
| `get_cli_usage` | `section` (a `##` or `###` heading of [cli.md](cli.md), case-insensitive) | The section list, or one section |
| `get_usage` | none | Usage and quota readings (the `quota` action) |
| `get_next` | exactly one of `target` or `all: true` | What the session flow advises; nothing is posted |
| `list_wakes` | `target` | Scheduled wake-ups, each prompt redacted then cut to 600 characters |
| `list_dropped` | none | Dropped work |
| `list_peers` | `target` (required) | Sessions in the same git repository |
| `send_message` (write) | `target` (required), `message` (1 to 4000 characters, not blank, required) | The delivery result |
| `answer_prompt` (write) | `target` (required), and either `option` (1 to 20) with `expected_label`, optionally `text`, or `answers` (1 to 10 entries); `expected_request_id` or `expected_fingerprint` (64 lowercase hex characters) to bind the answer to the prompt you read | `Answered`, or why not |

| `launch_session` (write) | `agent`, `workdir`, `prompt` (required); `model`, `effort`, `mode` (`default`, `plan`, `acceptEdits`, `auto`, `dontAsk`), `profile`, `title`, `task_id`, `no_task_reason` (1 to 200 characters; why there is no task, refused with `task_id`, never written to the audit params) | The launcher's reply; a new Claude session with neither `task_id` nor `no_task_reason` carries a `warning` |
| `resume_session` (write) | `agent`, `conversation_id` (required); `prompt`, `model`, `effort`, `profile`, `workdir` | The launcher's reply |
| `kill_session` (write) | `target` | Stops an idle session the archive guard allows; never forced, no override |
| `schedule_wake` (write) | `target`, `at` (unix seconds), `message` | The job number |
| `cancel_wake` (write) | `job` | The cancellation |
| `schedule_reset` (write) | `agent`, `expected_reset_at` (from `quota_resets`); `profile`; exactly one of `wake_target`, `handoff_id`, `plan_id`; `workdir` with a handoff or plan | The queued job |
| `rotate_session` (write) | `target`; exactly one of `handoff_id`, `plan_id`, `prompt`; `agent`, `model`, `effort`, `profile`, `workdir`, `title` | The rotation result; the source is archived as the CLI does |
| `offer_rotation` (write) | `target`; exactly one of `handoff_id`, `plan_id`, `prompt`, `clear: true` | The posted or dismissed offer |

Arguments are validated against each tool's JSON Schema in the web container before anything reaches
the host; an unknown property, a wrong type or an out-of-range value is a JSON-RPC `-32602` error.
A host refusal (for example an unknown session) comes back as a tool result with `isError: true` and
the host's message; an unreachable host agent comes back as `isError: true` with the text
"Sessioneer host agent is unavailable". A write gets a 30 second bound (a read keeps 10). When a
write has a transport failure, a timeout or a malformed host reply, the result is `isError: true`
with "The host did not confirm the write; it may have happened. Check get_session before
retrying.", and the audit outcome is `unavailable`.

### Write tools

The write tools are listed and callable only when `MCP_WRITE_ENABLED=1` and the caller's token holds
the `sessions:write` scope. The host agent has its own gate: `McpWriteService` refuses every call
("MCP write tools are disabled on the host") unless `MCP_WRITE_ENABLED=1` is also set in the host
agent's `host-agent/.env`. Turning a gate back on restores write to every earlier write token; to
revoke one, remove the connector (its tokens expire) or delete `mcp.sqlite`. Otherwise `tools/list` omits them and calling one is `-32602 Unknown
tool`, exactly as before they existed. Both carry `destructiveHint: true`, so claude.ai asks you to
confirm each call unless you turn that off.

- `send_message` delivers the text as a peer message, stamped
  `[sessioneer peer: MCP connector <client> · remote · -]`, where `<client>` is the first 8
  characters of the OAuth client id. It goes through the same peer path as `sessioneer --send`, so
  a session reads it as information from another agent, never as your own input or approval. The
  host socket is the trust boundary: any same-user process that can reach it can send `mcp_write`
  (and get this stamp) while the host gate is on. `launch_send` strips `external_sender`. Any
  `[sessioneer peer:` inside the message body is rewritten to `[quoted peer:`, so a body cannot
  forge a stamp. A message is refused when the receiver is a tmux session waiting on a prompt
  ("answer it with answer_prompt first"); a headless receiver still gets it.
- `answer_prompt` runs the same code as `sessioneer --answer`, against a fresh read of the session:
  it refuses an unknown session, a session with no prompt waiting, an option whose label is not
  `expected_label`, and an `expected_request_id` that is not the prompt waiting now. The answer
  must be bound to the prompt you read: a prompt with a request id (headless sessions) needs
  `expected_request_id`; a prompt with none (tmux sessions) needs `expected_fingerprint`, the
  `prompt_fingerprint` that `get_session` shows for a blocked session. Without it, or when the
  prompt has changed since, the call is refused. `answers`
  takes the same entries as `--answers` (an option number, a label, `{"text": "..."}`, or a list
  of those for a multi-select question). Read the prompt with `get_session` first: its
  `prompt_options` and `prompt_request_id` are what these checks compare against.

`answer_prompt` answers every prompt kind, including permission requests. Approving a permission
prompt lets that session run the command it asked for. Choosing a "Yes, and don't ask again" or
other always option writes a permanent allow rule for that project. Text that reaches the claude.ai chat (a web
page, a file, a session's own output) can try to steer the model into such an approval, so keep the
per-call confirmation on unless you accept that risk.

`message`, `text`, `expected_label` and every string inside `answers` are refused (JSON-RPC `-32602`
on the web side, `ok: false` on the host) when they are blank, or hold a control character: a C0
control other than newline and tab, DEL or a C1 control (U+0080 to U+009F).

At most `MCP_WRITE_RATE_LIMIT` write calls (default 10) are accepted in any rolling 10 minutes,
across all clients; past that a write returns `isError: true` with "Write rate limit reached; try
again later" and nothing reaches the host.

Run tools: every free text they deliver to an agent (`prompt`, `message`) is sent as
`[sessioneer peer: MCP connector <client> · remote · -] <text>`, with any `[sessioneer peer:` inside
the text rewritten to `[quoted peer:`; a rotation's own handoff or plan template is not stamped. Free
text (`prompt`, `message`, `title`) must not be blank or hold control characters; ids (`target`,
`conversation_id`) are 1 to 200 characters of `A-Z a-z 0-9 . _ : -`. The host builds each request
from whitelisted keys, so `from`, `force`, `as_user`, tool lists, `runtime`, `post`, `dry_run` and the like
are never forwarded (the web schemas reject them). `launch_session`, `resume_session`,
`schedule_reset` and `rotate_session` take a `workdir` only inside `MCP_LAUNCH_ROOTS`: an absolute path
whose realpath is a root or under one; the realpath is what is used. With the roots unset or empty,
`launch_session`, `resume_session`, `rotate_session` and a fresh-start `schedule_reset` (`handoff_id` or
`plan_id`) answer "Launching from MCP is not configured on the host (MCP_LAUNCH_ROOTS)"; `schedule_reset`
with only `wake_target` is not gated. Every launch, resume and rotate runs only in a directory under a root:
the given `workdir`, or for a tracked session its own cwd, is checked (a missing or empty one is refused), and an untracked
conversation needs a `workdir` to resume ("workdir is required to resume an untracked conversation"). Widen
`MCP_LAUNCH_ROOTS` to reach other directories. A fresh-start `schedule_reset` requires a `workdir` under a root. `launch_session`
with `mode` `default` sets no starting mode. `rotate_session` with a `prompt` puts the MCP stamp first in the
whole prompt the receiver gets. `kill_session` is never forced, so a working
or blocked session is refused. It also goes through the archive guard (docs/cli.md, "Archive guard"):
an unfinished session is refused with the guard's message, and there is no override over MCP (the tool
forwards only `target` and `agent`, so a `force_archive` argument is ignored). `resume_session` with a prompt is refused for a tmux session waiting on a
prompt. Rotation archives the source session when it is idle and holds no claims.

Every write call that passes validation is recorded in the `write_audit` table of `mcp.sqlite`. The
row is inserted as `pending` before the host call and updated with the final outcome afterwards. If
the insert fails the write is refused ("Write audit unavailable; nothing was sent") and the host is
not called; a failed update is logged by exception class and leaves the result unchanged (set
`SESSIONEER_DEBUG=1` to rethrow). The row holds:
time, the first 8 characters of the client id, tool, target, option number and expected label, the
number of answers, the character count of the message, prompt or text, `params` (run tools only: JSON of the non-free-text args
`agent`, `model`, `effort`, `mode`, `profile`, `workdir`, `task_id`, `at`, `job`, `handoff_id`, `plan_id`,
`wake_target`, `conversation_id`, `expected_reset_at`, `clear`), the outcome (`pending`, `ok`, `refused`,
`rate_limited` or `unavailable`) and the host's message (at most 200 characters). The message text
itself is never stored. Rows older than 90 days are deleted.

## Transport

Stateless Streamable HTTP: one JSON-RPC message per `POST /mcp` with `Content-Type:
application/json`, answered with one JSON body. There is no `Mcp-Session-Id`, no SSE stream and no
batching. Supported protocol versions are `2025-11-25`, `2025-06-18` and `2025-03-26`; an
unsupported `MCP-Protocol-Version` header is a 400.

`/mcp` answers, in this order:

1. 404 when MCP is disabled.
2. 405 (`Allow: POST`) for any other verb.
3. 403 when an `Origin` header is present (browsers never need this endpoint).
4. 401 without a valid bearer token, with `WWW-Authenticate: Bearer resource_metadata="<base>/.well-known/oauth-protected-resource"`, plus `error="invalid_token"` when a token was sent.
5. 429 (`Retry-After: 60`) over `MCP_RATE_LIMIT` requests in a rolling minute.
6. 415 for a non-JSON content type, 413 for a body over 64 KiB.

Every MCP and OAuth response carries `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`,
never starts the dashboard's cookie session and skips its CSRF check. The Host allowlist still
applies first; its 421 is JSON on these paths.

## Authorization (OAuth 2.1)

The bearer token comes from a built-in authorization server, which is what claude.ai's connector
flow expects:

- Discovery: `GET /.well-known/oauth-protected-resource` (also under `/mcp`) and `GET /.well-known/oauth-authorization-server`.
- Dynamic client registration (`POST /oauth/register`, RFC 7591): public clients only (`token_endpoint_auth_method: none`), and every redirect URI must be on `MCP_ALLOWED_REDIRECT_URIS`. At most 20 registrations per hour and 100 stored clients; a client older than a day with no live token and no pending authorize request is dropped to make room.
- `GET /oauth/authorize` shows a confirmation page (no JavaScript, not frameable) naming the client and its redirect host. You approve it by typing the authorize passphrase. Only PKCE `S256` is accepted.
- After 5 wrong passphrases in 15 minutes every approval is refused for the rest of that window. Each attempt is reserved atomically before the passphrase is checked, so concurrent attempts cannot exceed the count, and a correct one gives its reservation back. One authorize request allows 3 wrong passphrases before the client has to start over. The counter is global because behind a proxy the client IP cannot be trusted, so anyone who can reach `/oauth/authorize` can also keep you locked out; rate-limit that path at the proxy if this matters.
- The client name on the approval page is whatever the client registered, so it proves nothing; what protects you is that codes only ever go to the allowlisted redirect URIs.
- `POST /oauth/token` exchanges the single-use code (valid 60 s) for an opaque access token and a refresh token. Refresh tokens rotate on every use. Replaying a used code or an already rotated refresh token revokes every token descended from that code.
- Scopes: every token holds `sessions:read`. With `MCP_WRITE_ENABLED=1` the approval page shows an
  unchecked box, "Also allow this client to send messages to your sessions and answer their
  prompts"; only a token approved with it ticked also holds `sessions:write`. The client's own
  `scope` request does not decide this. A refreshed token keeps exactly the scope it had, so a
  read-only connector has to reconnect (remove and add it again) to get write.

`mcp.sqlite` stores only sha256 hashes of request ids, codes and tokens, never the plaintext. The
file is `0600` in a `0700` directory. Expired requests and tokens are pruned when a new authorize
request arrives, and at most 200 unexpired authorize requests are kept.

## Configuration

Set these in `.env`; `docker-compose.yml` passes them to the web container. MCP is enabled only when
the first three are all valid; otherwise every MCP and OAuth path is a 404 and nothing is written.

| Variable | Default | Meaning |
| --- | --- | --- |
| `MCP_ENABLED` | (off) | Must be exactly `1`. |
| `MCP_PUBLIC_BASE_URL` | (none) | The public origin clients use, for example `https://sessioneer.example.com`. `https` with no path, query or fragment; `http` only for `localhost` or `127.0.0.1`. |
| `MCP_AUTHORIZE_PASSPHRASE_HASH` | (none) | A `password_hash()` of the authorize passphrase; generate it with `bin/mcp-passphrase-hash`. |
| `MCP_ALLOWED_REDIRECT_URIS` | claude.ai and claude.com callbacks | Comma-separated, exact match. |
| `MCP_ACCESS_TOKEN_TTL` | `3600` | Seconds, 60 to 86400. |
| `MCP_REFRESH_TOKEN_TTL` | `2592000` | Seconds, 3600 to 7776000. |
| `MCP_RATE_LIMIT` | `60` | `/mcp` requests per rolling minute, 1 to 600. |
| `MCP_WRITE_ENABLED` | (off) | Must be exactly `1` to offer the write tools and the `sessions:write` scope. The host agent reads its own `MCP_WRITE_ENABLED` from `host-agent/.env` and refuses writes unless it is `1` too. |
| `MCP_WRITE_RATE_LIMIT` | `10` | Write calls per rolling 10 minutes, 1 to 100. |
| `MCP_LAUNCH_ROOTS` (host agent) | (none) | Colon-separated absolute directories run tools may use as `workdir`. Unset: no MCP launch, resume, rotate or fresh-start `schedule_reset`. Set in `host-agent/.env`. |
| `MCP_AI_DOCS_ROOT` (host agent) | (none) | A directory in a git work tree; its tracked regular files (at most 262144 bytes, no symlinks or submodules) are what `list_ai_docs` and `get_ai_doc` serve. Set in `host-agent/.env`. |
| `MCP_STATE_DIR` | `QUICK_PROMPT_STATE_DIR`, else the system temp dir | Where `mcp.sqlite` lives. The container uses the quick prompt state volume. |

Generate the passphrase hash:

```bash
bin/mcp-passphrase-hash
```

It asks for the passphrase twice (at least 16 characters) and prints
`MCP_AUTHORIZE_PASSPHRASE_HASH='...'`. Keep the single quotes in `.env`, so Compose does not expand
the `$` signs. Then run `docker compose up -d` so the container picks up the new values.

## Exposing it

The dashboard itself must stay off the internet. Expose only these paths through your reverse proxy
or tunnel, and keep every other path private:

- `/mcp`
- `/oauth/*`
- `/.well-known/oauth-protected-resource` and `/.well-known/oauth-protected-resource/mcp`
- `/.well-known/oauth-authorization-server`

Add the public hostname to `ALLOWED_HOSTS`. Each `/mcp` and `/oauth` request logs one line (path,
JSON-RPC method, tool, first 8 characters of the client id, status, duration) and never the
arguments, tokens, codes, passphrase or results.

## Connecting a client

In claude.ai, add a custom connector with the URL `<MCP_PUBLIC_BASE_URL>/mcp`. It registers itself,
opens the authorize page, and you approve it with the passphrase. To test from a shell, run the MCP
Inspector (`npx @modelcontextprotocol/inspector`), choose Streamable HTTP and the same URL, and
complete the same OAuth flow. To use the write tools, set `MCP_WRITE_ENABLED=1`, run
`docker compose up -d`, then remove and re-add the connector and tick the write box on the approval
page.
