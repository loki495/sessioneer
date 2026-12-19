# Remote MCP server (read-only)

Sessioneer can expose a small, read-only [Model Context Protocol](https://modelcontextprotocol.io)
server at `POST /mcp`, so a remote client such as a claude.ai custom connector can see what your
sessions are doing: which ones finished, are working, wait on a permission or question, hit a quota
or errored. It is off by default.

It has no write path. The web container sends the host agent exactly one action, `mcp_read`, and the
host side (`HostAgent\Mcp\McpReadService`) refuses every tool that is not on its own allowlist, so a
kill, send or answer cannot be reached through this door. No model is called, and every reply passes
through `TranscriptRedactor` before it leaves the host. A value the redactor cannot process (a regex
error on a very large string) is replaced whole by `[redacted]`.

## Tools

| Tool | Arguments | Returns |
| --- | --- | --- |
| `list_sessions` | `filter` (one of `working`, `blocked_permission`, `blocked_question`, `quota`, `errored`, `finished`, `unknown`), `since` (unix time) | Tracked sessions with their end state |
| `get_session` | `target` (session name or conversation id, required), `history` (0 to 50 messages) | One session with its recent transcript |
| `digest` | `since` (unix time) | Recent activity across sessions |
| `quota_resets` | none | When each account quota next resets |

Arguments are validated against each tool's JSON Schema in the web container before anything reaches
the host; an unknown property, a wrong type or an out-of-range value is a JSON-RPC `-32602` error.
A host refusal (for example an unknown session) comes back as a tool result with `isError: true` and
the host's message; an unreachable host agent comes back as `isError: true` with the text
"Sessioneer host agent is unavailable".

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
- The only scope is `sessions:read`.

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
complete the same OAuth flow.
