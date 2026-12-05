<?php

declare(strict_types=1);

namespace HostAgent\Stores;

use HostAgent\Services\Config;

/**
 * The saved messages (`canned_messages`) behind the `canned_*` host actions. Every operation runs in one write
 * transaction, so parallel requests cannot pass the entry limit, duplicate a text or seed twice. It lives in the
 * push database because that one survives a reboot; the sessions database is on tmpfs by default.
 *
 * @phpstan-type Item array{id: int, name: string, text: string, include_recipients: bool}
 */
final class CannedMessageStore
{
    private const MAX_ENTRIES = 30;

    private const MAX_NAME = 60;

    private const MAX_TEXT = 4000;

    private const PRESETS = [
        ['Continue', 'Continue your work.', 0],
        ['Coordinate', 'Check in with the other sessions listed below. Agree who owns which files and work before you change anything, then continue.', 1],
    ];

    private const UNKNOWN = ['ok' => false, 'message' => 'That saved message no longer exists'];

    /** @return array<string, mixed> */
    public static function list_items(): array
    {
        return self::transaction(static fn (\PDO $db): array => ['ok' => true, 'items' => self::items($db)]);
    }

    /**
     * Without `id` creates an entry, or updates the flag of the one that already has this text.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function save(array $request): array
    {
        $id = $request['id'] ?? null;
        $name = $request['name'] ?? null;
        $text = self::clean($request['text'] ?? null, self::MAX_TEXT);
        $flag = $request['include_recipients'] ?? false;

        if ($id !== null && (!is_int($id) || $id < 1)) {
            return self::UNKNOWN;
        }

        if ($text === null) {
            return ['ok' => false, 'message' => 'The message must be 1 to ' . self::MAX_TEXT . ' characters'];
        }

        if ($name === null && $id === null) {
            $name = mb_substr(preg_split('/\R/u', $text)[0] ?? '', 0, self::MAX_NAME, 'UTF-8');
        }

        $name = self::clean($name, self::MAX_NAME);

        if ($name === null || strpbrk($name, "\r\n") !== false) {
            return ['ok' => false, 'message' => 'The name must be one line of 1 to ' . self::MAX_NAME . ' characters'];
        }

        if (!is_bool($flag)) {
            return ['ok' => false, 'message' => 'include_recipients must be true or false'];
        }

        return self::transaction(static function (\PDO $db) use ($id, $name, $text, $flag): array {
            if ($id !== null) {
                if (self::find($db, $id) === null) {
                    return self::UNKNOWN;
                }

                $db->prepare('UPDATE canned_messages SET name = ?, text = ?, include_recipients = ? WHERE id = ?')
                    ->execute([$name, $text, (int)$flag, $id]);

                return ['ok' => true, 'item' => self::find($db, $id)];
            }

            $items = self::items($db);

            foreach ($items as $item) {
                if ($item['text'] === $text) {
                    $db->prepare('UPDATE canned_messages SET include_recipients = ? WHERE id = ?')->execute([(int)$flag, $item['id']]);

                    return ['ok' => true, 'item' => self::find($db, $item['id'])];
                }
            }

            if (count($items) >= self::MAX_ENTRIES) {
                return ['ok' => false, 'message' => 'There are already ' . self::MAX_ENTRIES . ' saved messages; delete one first'];
            }

            self::insert($db, $name, $text, (int)$flag);

            return ['ok' => true, 'item' => self::find($db, (int)$db->lastInsertId())];
        });
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function move(array $request): array
    {
        $id = $request['id'] ?? null;
        $direction = $request['direction'] ?? null;

        if (!is_int($id)) {
            return self::UNKNOWN;
        }

        if ($direction !== 'up' && $direction !== 'down') {
            return ['ok' => false, 'message' => 'The direction must be up or down'];
        }

        return self::transaction(static function (\PDO $db) use ($id, $direction): array {
            $ids = array_column(self::items($db), 'id');
            $at = array_search($id, $ids, true);

            if ($at === false) {
                return self::UNKNOWN;
            }

            $other = $at + ($direction === 'up' ? -1 : 1);

            if (isset($ids[$other])) {
                [$ids[$at], $ids[$other]] = [$ids[$other], $ids[$at]];
                $update = $db->prepare('UPDATE canned_messages SET position = ? WHERE id = ?');

                foreach ($ids as $position => $entry) {
                    $update->execute([$position, $entry]);
                }
            }

            return ['ok' => true, 'items' => self::items($db)];
        });
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function delete(array $request): array
    {
        $id = $request['id'] ?? null;

        if (!is_int($id)) {
            return self::UNKNOWN;
        }

        return self::transaction(static function (\PDO $db) use ($id): array {
            $delete = $db->prepare('DELETE FROM canned_messages WHERE id = ?');
            $delete->execute([$id]);

            return $delete->rowCount() === 1 ? ['ok' => true] : self::UNKNOWN;
        });
    }

    private static function clean(mixed $value, int $max): ?string
    {
        $value = is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim($value) : '';

        return $value === '' || mb_strlen($value, 'UTF-8') > $max ? null : $value;
    }

    /**
     * @param callable(\PDO): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private static function transaction(callable $work): array
    {
        $db = SqliteDb::connect(Config::push_sqlite_path(), SqliteDb::push_schema());
        // IMMEDIATE takes the write lock before the first read.
        $db->exec('BEGIN IMMEDIATE');

        try {
            // The marker, not an empty table, decides: deleted presets stay deleted.
            if ($db->exec('INSERT OR IGNORE INTO canned_seed (id) VALUES (1)') === 1) {
                foreach (self::PRESETS as [$name, $text, $flag]) {
                    self::insert($db, $name, $text, $flag);
                }
            }

            $result = $work($db);
            $db->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');

            throw $e;
        }
    }

    private static function insert(\PDO $db, string $name, string $text, int $flag): void
    {
        $db->prepare('INSERT INTO canned_messages (name, text, include_recipients, position) SELECT ?, ?, ?, COALESCE(MAX(position), -1) + 1 FROM canned_messages')
            ->execute([$name, $text, $flag]);
    }

    /** @return list<Item> */
    private static function items(\PDO $db): array
    {
        $statement = $db->query('SELECT id, name, text, include_recipients FROM canned_messages ORDER BY position, id');

        return array_map(static fn (array $row): array => [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'text' => (string)$row['text'],
            'include_recipients' => (bool)$row['include_recipients'],
        ], $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @return Item|null */
    private static function find(\PDO $db, int $id): ?array
    {
        foreach (self::items($db) as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }
}
