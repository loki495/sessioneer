<?php

declare(strict_types=1);

namespace HostAgent\Ledger;

use HostAgent\Services\{Config, ProcessRunner};

/**
 * Reads Dibs documents for the loose-ends view through SESSIONEER_STEP_CMD,
 * once per id per call. Sessioneer never writes to Dibs.
 */
final class LooseEndsDibsReader
{
    public const MAX_READS = 60;

    /** @var array<int, array<string, mixed>|null> */
    private array $docs = [];

    private bool $failed = false;

    /** @param int|null $maxTimeoutSeconds caps SESSIONEER_STEP_CMD_TIMEOUT_SECONDS for each read */
    public function __construct(private readonly ?int $maxTimeoutSeconds = null)
    {
    }

    public static function configured(): bool
    {
        return trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', '')) !== '';
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * The document, or null when it could not be read (then failed() is true).
     *
     * @return array{id: int, state: string, title: ?string, body: ?string, parent: ?array{id: int, state: string}, children: list<array{id: int, state: string}>, comments: list<array{id: int, body: string, created_at: int}>}|null
     */
    public function read(int $id): ?array
    {
        if (array_key_exists($id, $this->docs)) {
            return $this->docs[$id];
        }
        if (!self::configured() || $id < 1 || count($this->docs) >= self::MAX_READS) {
            $this->failed = true;

            return null;
        }

        $doc = self::parse($id, $this->fetch($id));
        $this->docs[$id] = $doc;
        if ($doc === null) {
            $this->failed = true;
        }

        return $doc;
    }

    /**
     * A document already read in this call, without running the command.
     *
     * @return array{id: int, state: string, title: ?string, body: ?string, parent: ?array{id: int, state: string}, children: list<array{id: int, state: string}>, comments: list<array{id: int, body: string, created_at: int}>}|null
     */
    public function cached(int $id): ?array
    {
        return $this->docs[$id] ?? null;
    }

    private function fetch(int $id): mixed
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_STEP_CMD', ''));
        $timeout = max(1, (int)Config::sessioneer_config('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS', '30'));
        if ($this->maxTimeoutSeconds !== null) {
            $timeout = min($timeout, max(1, $this->maxTimeoutSeconds));
        }
        $result = ProcessRunner::run_process(['timeout', '-k', '5', (string)$timeout, 'sh', '-c', $command . ' "$1"', 'sh', (string)$id]);

        return $result['exit'] === 0 ? json_decode($result['stdout'], true) : null;
    }

    /** @return array{id: int, state: string, title: ?string, body: ?string, parent: ?array{id: int, state: string}, children: list<array{id: int, state: string}>, comments: list<array{id: int, body: string, created_at: int}>}|null */
    private static function parse(int $id, mixed $doc): ?array
    {
        if (!is_array($doc) || ($doc['id'] ?? null) !== $id || !self::is_state($doc['state'] ?? null)) {
            return null;
        }

        $parent = null;
        if (isset($doc['parent'])) {
            $parent = self::ref($doc['parent']);
            if ($parent === null) {
                return null;
            }
        }

        $children = [];
        foreach (is_array($doc['children'] ?? null) ? $doc['children'] : [] as $child) {
            $ref = self::ref($child);
            if ($ref === null) {
                return null;
            }
            $children[] = $ref;
        }

        $comments = [];
        $items = $doc['comments']['items'] ?? [];
        foreach (is_array($items) ? $items : [] as $comment) {
            $at = is_array($comment) && is_string($comment['createdAt'] ?? null) ? strtotime($comment['createdAt']) : false;
            // Dibs gives a comment its date once it reaches GitHub; until then it was only now written.
            if (is_array($comment) && array_key_exists('createdAt', $comment) && $comment['createdAt'] === null) {
                $at = time();
            }
            if (!is_array($comment) || !is_int($comment['id'] ?? null) || !is_string($comment['body'] ?? null) || $at === false) {
                return null;
            }
            $comments[] = ['id' => $comment['id'], 'body' => $comment['body'], 'created_at' => $at];
        }

        return [
            'id' => $id,
            'state' => $doc['state'],
            'title' => is_string($doc['title'] ?? null) ? $doc['title'] : null,
            'body' => is_string($doc['body'] ?? null) ? $doc['body'] : null,
            'parent' => $parent,
            'children' => $children,
            'comments' => $comments,
        ];
    }

    /** @return array{id: int, state: string}|null */
    private static function ref(mixed $value): ?array
    {
        return is_array($value) && is_int($value['id'] ?? null) && self::is_state($value['state'] ?? null)
            ? ['id' => $value['id'], 'state' => $value['state']]
            : null;
    }

    private static function is_state(mixed $state): bool
    {
        return $state === 'OPEN' || $state === 'CLOSED';
    }
}
