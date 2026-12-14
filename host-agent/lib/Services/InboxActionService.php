<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\SessionSeenStore;
use HostAgent\Stores\SessionStateStore;

/** The Inbox's host actions. Each one re-resolves the session on a fresh listing; the client never supplies a conversation id or line. */
final class InboxActionService
{
    public const ASK_CONTEXT_PROMPT = 'Explain the question you are waiting on in at most 5 lines, for someone who forgot this work: what you are doing, what you need decided, the options, and what you recommend. Take no other action.';

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function mark_seen(array $request): array
    {
        $row = self::find($request);

        if ($row === null) {
            return ['ok' => false, 'message' => 'Session not found'];
        }

        if (self::conversation($row) === '') {
            return ['ok' => false, 'message' => 'This session has no conversation yet'];
        }

        return ['ok' => true] + self::mark($row, time());
    }

    /**
     * @return array<string, mixed>
     */
    public static function mark_all_seen(): array
    {
        $now = time();
        $marks = [];

        foreach (self::listing() as $row) {
            if (self::conversation($row) !== '') {
                $marks[] = [self::conversation($row), $now, self::line($row)];
            }
        }

        SessionSeenStore::mark_many($marks);

        return ['ok' => true, 'marked' => count($marks)];
    }

    /**
     * Closes one open ask as dismissed. The edit runs inside the store's write transaction, so a concurrent marker
     * replay adding another ask is kept; an id that is unknown or already closed stores nothing.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function ask_dismiss(array $request): array
    {
        $row = self::find($request);

        if ($row === null) {
            return ['ok' => false, 'message' => 'Session not found'];
        }

        $conversation = self::conversation($row);

        if ($conversation === '') {
            return ['ok' => false, 'message' => 'This session has no conversation yet'];
        }

        $id = $request['ask_id'] ?? null;

        if (!is_string($id) || preg_match('/^' . SessionStateService::ASK_ID . '\z/', $id) !== 1) {
            return ['ok' => false, 'message' => 'Invalid question id'];
        }

        $id = strtolower($id);
        $dismissed = false;
        $now = time();

        SessionStateStore::update($conversation, 'asks', static function (mixed $stored) use ($id, $now, &$dismissed): mixed {
            if (!is_array($stored)) {
                return $stored;
            }

            foreach ($stored as $i => $ask) {
                if (is_array($ask) && ($ask['id'] ?? null) === $id && ($ask['state'] ?? null) === 'open') {
                    $stored[$i]['state'] = 'dismissed';
                    $stored[$i]['closed_at'] = $now;
                    $stored[$i]['updated_at'] = $now;
                    $dismissed = true;

                    break;
                }
            }

            return $stored;
        });

        return $dismissed ? ['ok' => true] : ['ok' => false, 'message' => 'That question is not open'];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function ask_context(array $request): array
    {
        $row = self::find($request);

        if ($row === null) {
            return ['ok' => false, 'message' => 'Session not found'];
        }

        $id = self::conversation($row);
        $state = $id === '' ? '' : (string)(SessionStateStore::read($id)['state']['value'] ?? '');

        if (!StatusLine::is_waiting_on_andres($state)) {
            return ['ok' => false, 'message' => 'The session is not waiting on you with a status line'];
        }

        if (($row['working'] ?? false) === true || (string)($row['blocked_reason'] ?? '') !== '') {
            return ['ok' => false, 'message' => 'The session is busy or has a pending prompt; answer that instead'];
        }

        if (($row['runtime'] ?? null) !== 'headless' || ($row['writable'] ?? true) === false) {
            return ['ok' => false, 'message' => 'This session cannot be messaged from here'];
        }

        $sent = \sessioneer_dispatch_action(['action' => 'send_message', 'session' => $row['name'], 'text' => self::ASK_CONTEXT_PROMPT]);

        return ($sent['ok'] ?? false) === true ? ['ok' => true, 'message' => 'Asked'] : ['ok' => false, 'message' => (string)($sent['message'] ?? 'The message was not sent')];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function session_summary(array $request): array
    {
        if (!SessionSummaryService::enabled()) {
            return SessionSummaryService::summarize([], [], [], null, false);
        }

        $row = self::find($request);

        if ($row === null) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => 'Session not found'];
        }

        $hit = SessionSummaryService::cached($row);

        if ($hit !== null) {
            return $hit;
        }

        $id = self::conversation($row);
        $history = \sessioneer_dispatch_action(['action' => 'session_history', 'session' => $row['name'], 'limit' => 200]);

        return SessionSummaryService::summarize($row, $id === '' ? [] : SessionStateStore::read($id), is_array($history['entries'] ?? null) ? $history['entries'] : []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listing(): array
    {
        $rows = \sessioneer_dispatch_action(['action' => 'list'])['sessions'] ?? [];

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private static function find(array $request): ?array
    {
        $name = $request['session'] ?? null;

        if (!is_string($name) || $name === '') {
            return null;
        }

        foreach (self::listing() as $row) {
            if (($row['name'] ?? null) === $name) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function conversation(array $row): string
    {
        return is_string($row['agent_session_id'] ?? null) ? $row['agent_session_id'] : '';
    }

    /**
     * @param array<string, mixed> $row
     * @return array{at: int, line: ?int}
     */
    private static function mark(array $row, int $at): array
    {
        $line = self::line($row);
        SessionSeenStore::mark(self::conversation($row), $at, $line);

        return ['at' => $at, 'line' => $line];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function line(array $row): ?int
    {
        return is_int($row['last_message']['line'] ?? null) ? $row['last_message']['line'] : null;
    }
}
