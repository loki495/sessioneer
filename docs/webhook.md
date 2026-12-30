# End-state webhook

Sessioneer can POST a signed JSON event to one URL you choose when a session
newly needs you, stops on an error or finishes. It is off unless you configure
it, it works without Web Push, and it sends no prompt text, paths or raw errors.

## Configuration

Both variables go in the host agent environment (`host-agent/.env`). The
push-check timer reads them on every tick, so a change applies on the next tick
with no restart.

| Variable | Meaning |
| --- | --- |
| `SESSIONEER_WEBHOOK_URL` | The receiver. `https://` for any host; `http://` only for `localhost`, `127.0.0.1` or `[::1]`. At most 2048 bytes, no whitespace, no `user:password@` and no `#fragment`. |
| `SESSIONEER_WEBHOOK_SECRET` | The HMAC key, at least 32 bytes. Generate one with `openssl rand -hex 32`. |

The webhook is off when either variable is empty. When both are set but one is
invalid, every tick logs `sessioneer-push-check: webhook disabled - <reason>`
(`invalid url`, `url must use https` or `secret too short`) and sends nothing.
The URL and the secret never appear in a log.

The first tick after you enable the webhook, and the first tick after you change
the URL or the secret, records every session's current state and sends nothing,
so you are not flooded with events that happened before. A tick while the
webhook is off forgets that state and drops undelivered events, so turning it
back on later also starts quietly. A reboot does the same, because the state
lives in the tmpfs sessions database (docs/state.md, `webhook_*`).

## When it fires

The push-check timer (every 10 seconds) classifies each listed session the same
way the MCP server and `sessioneer --show` do, and fires once per transition:

| Event | `state` values | Fires when |
| --- | --- | --- |
| `blocked` | `blocked_permission`, `blocked_question` | a new prompt or question is waiting, including one that was already waiting when the session first appeared |
| `errored` | `errored`, `quota` | the session's last turn stopped on a new error text, including a quota or rate-limit error. An account running out of quota while its sessions sit idle fires nothing |
| `finished` | `finished` | the session's final status line changed. A session that is already idle when it first appears does not fire |

A session going back to work is recorded and fires nothing, so the next prompt,
error or finish fires again. A tick whose session listing failed or was
incomplete detects nothing and keeps the stored state, so a hiccup does not
replay events.

## Request

```http
POST <SESSIONEER_WEBHOOK_URL>
Content-Type: application/json
User-Agent: Sessioneer-Webhook/1
X-Sessioneer-Event: finished
X-Sessioneer-Delivery: 3f0c1d2e4b5a69788796a5b4c3d2e1f0
X-Sessioneer-Timestamp: 1766441460
X-Sessioneer-Signature: sha256=<hex>
```

```json
{
  "version": 1,
  "delivery_id": "3f0c1d2e4b5a69788796a5b4c3d2e1f0",
  "event": "finished",
  "state": "finished",
  "occurred_at": 1766441400,
  "session": "claude-headless-20260101-090000",
  "agent": "claude",
  "conversation_id": "00000000-0000-4000-8000-000000000001",
  "task_id": 42,
  "launcher": {"kind": "session", "id": "00000000-0000-4000-8000-000000000000"},
  "status_line": "All planned work is done."
}
```

| Key | Meaning |
| --- | --- |
| `version` | Payload format, currently `1`. |
| `delivery_id` | 32 random hex characters, the same on every retry of one event. Use it to ignore duplicates. |
| `event`, `state` | The event and the finer state from the table above. |
| `occurred_at` | Unix seconds when the tick saw the transition. |
| `session`, `agent`, `conversation_id` | The session name, its agent and its conversation id (`null` before it has one). |
| `task_id`, `launcher` | From the launch ledger: the Dibs task the session is bound to, and who launched it (`kind` such as `cli`, `session`, `dashboard` or `rotation`, and its `id`; docs/state.md, `launcher`). Each is `null` without a ledger row; `launcher` is then `{"kind": null, "id": null}`. |
| `status_line` | A scrubbed line of at most 300 characters, or `null`: the prompt's reason for `blocked`, the final status line for `finished` and for a question with no reason, the error for `errored`. Scrubbing removes control characters, credentials in a URL, a value after a word such as `token`, `secret`, `password`, `api_key` or `bearer` (also `api key`, and names like `DB_PASSWORD`, `accessToken` or `PGPASSWORD`, when `=`, `:`, `:=`, `:-` or `is` followed by a separator follows, including a second key joined by a comma, `token=a,password:b`, and a triple-quoted value `"""..."""`; token counts such as `max_tokens` are kept), the `user:pass` argument of `-u` and `--user`, authorization headers, paths, email addresses, AWS access key ids and any run of 24 or more token characters. |

The working directory, transcript path, account, model, title, tags and prompt
text are never sent.

## Verifying the signature

The signature is HMAC-SHA256 with your secret over the timestamp, a full stop
and the raw request body, hex encoded and prefixed `sha256=`. To verify a
request:

1. Read the raw body before any JSON parsing.
2. Reject the request when `X-Sessioneer-Timestamp` is more than about five
   minutes from your clock.
3. Compute `sha256=` + hex(HMAC-SHA256(secret, timestamp + "." + body)).
4. Compare it with `X-Sessioneer-Signature` in constant time.
5. Ignore a `delivery_id` you have already processed.

In PHP:

```php
$body = file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_SESSIONEER_TIMESTAMP'] ?? '';
$expected = 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
$ok = ctype_digit($ts) && abs(time() - (int)$ts) <= 300
    && hash_equals($expected, $_SERVER['HTTP_X_SESSIONEER_SIGNATURE'] ?? '');
```

Each attempt is signed again with a fresh timestamp, so a retry passes the
freshness check.

## Delivery and retries

- Events go to an outbox first and are sent oldest first: at most 10 per tick,
  and no new send starts after 6 seconds of sending.
- Each request has a 2 second connect timeout and a 4 second total timeout,
  verifies TLS, follows no redirect, ignores proxy environment variables and
  reads at most 4 KB of the response, which is otherwise ignored.
- A 2xx response is delivered. A 3xx or a 4xx other than 408 and 429 is dropped
  at once. A 408, 429, 5xx, timeout or connection failure is retried 30 seconds
  and then 60 seconds later; after the third failed attempt the event is
  dropped. After a timeout or connection failure no further send starts in that
  tick, so a receiver that is down costs each tick at most one timeout.
- The outbox holds at most 100 events; queuing beyond that drops the oldest.
- Every drop is logged with the session name, the event and a short cause
  (`HTTP 404`, `timeout`, `connect failed`, `bad body`), never the URL or the body.

## Implementation

`HostAgent\Services\WebhookService` (configuration, detection, payload,
signing and transport), `HostAgent\Stores\WebhookStore` (the three tables) and
`HostAgent\Services\TextScrubber` (shared with Quick Prompt error details).
`host-agent/push_trigger.php` runs the pass before the Web Push passes and
whether or not Web Push is configured; a crash in it is logged and does not
stop the other passes. Tests: `tests/test_webhook_service.php`,
`tests/test_push_trigger_webhook.php` and `tests/test_text_scrubber.php`, all
against a local `php -S` receiver (`tests/fixtures/webhook_receiver.php`).
