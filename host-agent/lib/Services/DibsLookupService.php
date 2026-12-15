<?php

declare(strict_types=1);

namespace HostAgent\Services;

use HostAgent\Stores\SidecarStore;
use Throwable;

/** Cached, optional read-only view of the Dibs live claims command. */
class DibsLookupService
{
    /** @param list<array<string, mixed>> $sessions
     *  @return array{sessions:list<array<string, mixed>>, cards:array<string, array<string, mixed>>}
     */
    public static function annotate_list(array $sessions): array
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_LIVE_CLAIMS_CMD', ''));
        $rows = null;
        if ($command !== '') {
            $dir = Config::cache_dir();
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $path = $dir . '/dibs_live_claims.json';
            $ttl = max(15, min(30, (int)Config::sessioneer_config('SESSIONEER_LIVE_CLAIMS_CACHE_SECONDS', '20')));
            $cached = self::read_cache($path, hash('sha256', $command), $ttl);
            if ($cached['hit']) $rows = $cached['rows'];
            else self::start_refresh($dir);
        }
        $cards = [];
        foreach ($sessions as &$session) {
            $session['dibs'] = null;
            if ($rows === null) continue;
            $id = is_string($session['agent_session_id'] ?? null) ? $session['agent_session_id'] : '';
            $task = $session['record']['task']['value'] ?? null;
            $selected = null;
            foreach ($rows as $row) {
                if ($id !== '' && str_ends_with($row['agentName'], ':' . $id)) { $selected = $row; break; }
            }
            if ($selected === null && is_numeric($task) && (int)$task > 0) {
                foreach ($rows as $row) if ($row['issueId'] === (int)$task) { $selected = $row; break; }
                $selected ??= ['issueId' => (int)$task, 'state' => null, 'agentName' => null, 'displayAlive' => null, 'parent' => null, 'siblings' => []];
            }
            if ($selected === null) continue;
            $session['dibs'] = array_intersect_key($selected, array_flip(['issueId', 'state', 'agentName', 'displayAlive']));
            $related = [$selected['issueId']];
            if ($selected['parent'] !== null) $related[] = $selected['parent']['id'];
            foreach ($selected['siblings'] as $sibling) $related[] = $sibling['id'];
            $others = [];
            foreach ($rows as $claim) {
                if (!in_array($claim['issueId'], $related, true)) continue;
                $pos = strrpos($claim['agentName'], ':');
                $holder = $pos === false ? '' : substr($claim['agentName'], $pos + 1);
                if ($holder !== '' && $holder !== $id) $others[$holder] = true;
            }
            if (is_string($session['name'] ?? null)) $cards[$session['name']] = ['issueId' => $selected['issueId'], 'parentId' => $selected['parent']['id'] ?? null, 'otherCount' => count($others)];
        }
        unset($session);
        return ['sessions' => $sessions, 'cards' => $cards];
    }

    private static function start_refresh(string $dir): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_exec')) return;
        $marker = $dir . '/dibs-live-refresh';
        clearstatcache(true, $marker);
        $mtime = @filemtime($marker);
        if ($mtime !== false && time() - $mtime > 30) @rmdir($marker);
        if (!@mkdir($marker, 0700)) return;
        $worker = dirname(__DIR__, 2) . '/dibs_lookup_refresh.php';
        $pid = pcntl_fork();
        if ($pid === -1) { @rmdir($marker); return; }
        if ($pid > 0) return;
        // The socket response must not wait for the detached worker's descriptors.
        foreach (get_resources() as $resource) {
            if (get_resource_type($resource) === 'stream') @fclose($resource);
        }
        $stdin = @fopen('/dev/null', 'r');
        $stdout = @fopen('/dev/null', 'w');
        $stderr = @fopen('/dev/null', 'w');
        pcntl_exec(PHP_BINARY, [$worker]);
        @rmdir($marker);
        exit(1);
    }

    /** Called in the detached worker; releases the marker even on failure. */
    public static function refresh_cache(): void
    {
        try { self::claims(); } finally { @rmdir(Config::cache_dir() . '/dibs-live-refresh'); }
    }

    /** @return array<string, mixed>|null */
    public static function detail(?string $conversationId, ?int $fallbackTaskId): ?array
    {
        $rows = self::claims();
        if ($rows === null) return null;

        $selected = null;
        foreach ($rows as $row) {
            if ($conversationId !== null && $conversationId !== '' && str_ends_with($row['agentName'], ':' . $conversationId)) {
                $selected = $row;
                break;
            }
        }
        if ($selected === null && $fallbackTaskId !== null && $fallbackTaskId > 0) {
            foreach ($rows as $row) {
                if ($row['issueId'] === $fallbackTaskId) {
                    $selected = $row;
                    break;
                }
            }
            $selected ??= ['issueId' => $fallbackTaskId, 'title' => null, 'state' => null, 'parent' => null, 'siblings' => [], 'agentName' => null, 'isVerifiedLive' => null, 'isCurrentlyAlive' => null, 'recordedLiveness' => null, 'displayAlive' => null, 'expiresAt' => null];
        }
        if ($selected === null) return null;

        // The upstream contract is read-only; never propagate unexpected fields into the UI.
        $selected = array_intersect_key($selected, array_flip(['issueId', 'title', 'state', 'parent', 'siblings', 'agentName', 'isVerifiedLive', 'isCurrentlyAlive', 'recordedLiveness', 'displayAlive', 'expiresAt']));
        if (is_array($selected['parent'])) $selected['parent'] = array_intersect_key($selected['parent'], array_flip(['id', 'title']));
        if (is_array($selected['recordedLiveness'] ?? null)) $selected['recordedLiveness'] = array_intersect_key($selected['recordedLiveness'], array_flip(['alive', 'checkedAt', 'isStale']));
        $selected['holders'] = self::holders($rows, $selected['issueId'], $conversationId);
        if ($selected['parent'] !== null) $selected['parent']['holders'] = self::holders($rows, $selected['parent']['id'], $conversationId);

        foreach ($selected['siblings'] as &$sibling) {
            $sibling = array_intersect_key($sibling, array_flip(['id', 'title', 'state']));
            $sibling['holders'] = self::holders($rows, $sibling['id'], $conversationId);
        }
        unset($sibling);
        $template = Config::sessioneer_config('TASK_URL_TEMPLATE', '');
        $selected['taskUrlTemplate'] = preg_match('#^https?://#i', $template) === 1 ? $template : null;
        return $selected;
    }

    /** @param list<array<string, mixed>> $rows
     *  @return list<array{agentName:string, session:?string, isCurrent:bool}>
     */
    private static function holders(array $rows, int $issueId, ?string $conversationId): array
    {
        $holders = [];
        foreach ($rows as $claim) {
            if ($claim['issueId'] !== $issueId) continue;
            $agent = $claim['agentName'];
            $separator = strrpos($agent, ':');
            $id = $separator === false ? '' : substr($agent, $separator + 1);
            try {
                $session = $id !== '' ? SidecarStore::find_by_agent_session_id($id) : null;
            } catch (Throwable) {
                $session = null;
            }
            $holders[] = ['agentName' => $agent, 'session' => $session, 'isCurrent' => $id !== '' && $id === $conversationId];
        }
        return $holders;
    }

    /** @return list<array<string, mixed>>|null */
    private static function claims(): ?array
    {
        $command = trim(Config::sessioneer_config('SESSIONEER_LIVE_CLAIMS_CMD', ''));
        if ($command === '') return null;
        $dir = Config::cache_dir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $path = $dir . '/dibs_live_claims.json';
        $ttl = max(15, min(30, (int)Config::sessioneer_config('SESSIONEER_LIVE_CLAIMS_CACHE_SECONDS', '20')));
        $key = hash('sha256', $command);
        $cached = self::read_cache($path, $key, $ttl);
        if ($cached['hit']) return $cached['rows'];

        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) return null;
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        try {
            $cached = self::read_cache($path, $key, $ttl);
            if ($cached['hit']) return $cached['rows'];
            $result = ProcessRunner::run_process(['timeout', '-k', '5', '3', 'sh', '-c', $command]);
            $decoded = $result['exit'] === 0 && is_array(json_decode($result['stdout'])) ? json_decode($result['stdout'], true) : null;
            $rows = self::valid_rows($decoded) ? $decoded : null;
            @file_put_contents($path, json_encode(['key' => $key, 'rows' => $rows]), LOCK_EX);
            return $rows;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{hit:bool, rows:list<array<string, mixed>>|null} */
    private static function read_cache(string $path, string $key, int $ttl): array
    {
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        if ($mtime === false || time() - $mtime >= $ttl) return ['hit' => false, 'rows' => null];
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data) || ($data['key'] ?? null) !== $key || !array_key_exists('rows', $data)) return ['hit' => false, 'rows' => null];
        if ($data['rows'] !== null && !self::valid_rows($data['rows'])) return ['hit' => false, 'rows' => null];
        return ['hit' => true, 'rows' => $data['rows']];
    }

    private static function valid_rows(mixed $rows): bool
    {
        if (!is_array($rows) || !array_is_list($rows)) return false;
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['issueId'] ?? null) || $row['issueId'] < 1 || !is_string($row['title'] ?? null) || !is_string($row['state'] ?? null) || !is_string($row['agentName'] ?? null) || !is_string($row['expiresAt'] ?? null) || !is_array($row['siblings'] ?? null) || !array_is_list($row['siblings'])) return false;
            if (!is_bool($row['isVerifiedLive'] ?? null) || !array_key_exists('isCurrentlyAlive', $row) || !in_array($row['isCurrentlyAlive'], [true, false, null], true) || !array_key_exists('displayAlive', $row) || !in_array($row['displayAlive'], [true, false, null], true) || !array_key_exists('recordedLiveness', $row)) return false;
            $recorded = $row['recordedLiveness'];
            if ($recorded !== null && (!is_array($recorded) || !is_bool($recorded['alive'] ?? null) || !is_string($recorded['checkedAt'] ?? null) || !is_bool($recorded['isStale'] ?? null))) return false;
            if (!array_key_exists('parent', $row) || ($row['parent'] !== null && (!is_array($row['parent']) || !is_int($row['parent']['id'] ?? null) || !is_string($row['parent']['title'] ?? null)))) return false;
            foreach ($row['siblings'] as $sibling) {
                if (!is_array($sibling) || !is_int($sibling['id'] ?? null) || !is_string($sibling['title'] ?? null) || !is_string($sibling['state'] ?? null)) return false;
            }
        }
        return true;
    }
}
