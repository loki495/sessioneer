<?php
declare(strict_types=1);
require __DIR__ . '/lib/retention.php';

use HostAgent\History\{RetentionStore, RetentionCleaner, TranscriptSnapshots, TranscriptSnapshotSweep, HistoryStore, ClaudeHistoryImporter, ResultsExtractor};
use HostAgent\Stores\{LaunchLedgerStore, SidecarStore};
use HostAgent\Services\Config;

ret_case('Ledger pins preserve activity timestamps and survive sidecar deletion/rebind', static function (): void {
    ret_seed('pin');
    assert_equal(false, ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'missing', true, RET_NOW), 'pin never creates a row');
    assert_equal(true, ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'pin', true, RET_NOW), 'pin existing row');
    ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'pin', true, RET_NOW + 1);
    $r = LaunchLedgerStore::read('claude', 'pin');
    assert_equal(RET_NOW, $r['pinned_at'] ?? null, 'first pin timestamp wins');
    assert_equal(RET_NOW - 100, $r['last_seen_at'], 'pin does not fake new activity');
    ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'pin', false, RET_NOW + 2);
    assert_equal(null, LaunchLedgerStore::read('claude', 'pin')['pinned_at'] ?? null, 'unpin clears pin');

    SidecarStore::write_sidecar('test-retention-pin', ['agent' => 'claude', 'agent_session_id' => 'old-conv', 'cwd' => $GLOBALS['RET_ROOT']]);
    SidecarStore::set_pinned('test-retention-pin', true);
    assert_true(is_int(LaunchLedgerStore::read('claude', 'old-conv')['pinned_at'] ?? null), 'sidecar pins bound ledger conversation');
    SidecarStore::write_sidecar('test-retention-pin', ['agent' => 'claude', 'agent_session_id' => 'new-conv', 'cwd' => $GLOBALS['RET_ROOT']]);
    assert_true(is_int(LaunchLedgerStore::read('claude', 'new-conv')['pinned_at'] ?? null), 'pinned sidecar rebind pins new conversation');
    assert_true(is_int(LaunchLedgerStore::read('claude', 'old-conv')['pinned_at'] ?? null), 'rebind leaves old conversation pinned');
    SidecarStore::set_pinned('test-retention-pin', false);
    assert_equal(null, LaunchLedgerStore::read('claude', 'new-conv')['pinned_at'] ?? null, 'sidecar unpin mirrors');
    ret_call(LaunchLedgerStore::class, 'set_pinned', 'claude', 'new-conv', true);
    SidecarStore::set_custom_title('test-retention-pin', 'mirror unpinned sidecar');
    assert_true(is_int(LaunchLedgerStore::read('claude', 'new-conv')['pinned_at'] ?? null), 'ordinary mirror never unpins durable pin');
    SidecarStore::delete_sidecar('test-retention-pin');
    assert_true(is_int(LaunchLedgerStore::read('claude', 'old-conv')['pinned_at'] ?? null), 'archive retains pin');
});

ret_case('Approval store and newest tombstone map are scoped by agent and conversation', static function (): void {
    assert_equal(10, ret_call(RetentionStore::class, 'approve', 'claude', 'a', 10), 'approve returns timestamp');
    assert_equal(12, ret_call(RetentionStore::class, 'approve', 'claude', 'a', 12), 'approve replaces');
    assert_equal(12, ret_call(RetentionStore::class, 'approval', 'claude', 'a'), 'read approval');
    assert_equal(null, ret_call(RetentionStore::class, 'approval', 'codex', 'a'), 'other agent isolated');
    assert_equal(true, ret_call(RetentionStore::class, 'revoke', 'claude', 'a'), 'revoke present');
    assert_equal(false, ret_call(RetentionStore::class, 'revoke', 'claude', 'a'), 'revoke absent');
    ret_call(RetentionStore::class, 'record_cleanup', 'claude', 'a', 'closed', 2, 3, 20);
    ret_call(RetentionStore::class, 'record_cleanup', 'claude', 'a', 'approved', 1, 0, 30);
    ret_call(RetentionStore::class, 'record_cleanup', 'codex', 'a', 'closed', 9, 0, 40);
    assert_equal(['a' => 30], ret_call(RetentionStore::class, 'cleaned_at_map', 'claude'), 'latest timestamp per conversation');
    $rows = ret_call(RetentionStore::class, 'cleanups', 2);
    assert_equal([40, 30], is_array($rows) ? array_column($rows, 'cleaned_at') : null, 'newest first, limited');
});

ret_case('Cleanup removes only target entries/FTS/snapshots; cursor, transcript and ledger evidence survive', static function (): void {
    $path = ret_seed('clean');
    ret_seed('neighbor');
    ret_seed('clean', 1, true, true, 'codex');
    LaunchLedgerStore::record_event('claude', 'clean', 'goal', 'preserve evidence', RET_NOW - 5);
    LaunchLedgerStore::write_results('claude', 'clean', ['final_message' => 'keep result'], RET_NOW - 5);
    $ftsBefore = HistoryStore::fts_available() ? (int)HistoryStore::db()->query("SELECT COUNT(*) FROM history_fts WHERE history_fts MATCH 'retentionneedle'")->fetchColumn() : null;
    $cursor = HistoryStore::cursor('claude', 'clean');
    $ledger = LaunchLedgerStore::read('claude', 'clean');
    $result = LaunchLedgerStore::results('claude', 'clean');
    $events = LaunchLedgerStore::events('claude', 'clean');
    TranscriptSnapshots::snapshot('claude', 'clean', $path);
    $dir = Config::history_snapshot_dir() . '/claude/clean';
    file_put_contents($dir . '/.tmp-leftover', 'partial copy');
    ret_call(RetentionStore::class, 'approve', 'claude', 'clean', RET_NOW);
    assert_equal(['entries_removed' => 1, 'snapshots_removed' => 1], ret_call(RetentionCleaner::class, 'clean', 'claude', 'clean', 'approved', RET_NOW), 'real deletion counts');
    assert_equal(0, HistoryStore::count('claude', 'clean'), 'entries removed');
    assert_equal(1, HistoryStore::count('claude', 'neighbor'), 'neighbor untouched');
    assert_equal(1, HistoryStore::count('codex', 'clean'), 'other agent untouched');
    assert_equal($cursor, HistoryStore::cursor('claude', 'clean'), 'import cursor kept exactly');
    assert_equal($ledger, LaunchLedgerStore::read('claude', 'clean'), 'ledger row kept exactly');
    assert_equal($events, LaunchLedgerStore::events('claude', 'clean'), 'events preserved');
    assert_equal($result, LaunchLedgerStore::results('claude', 'clean'), 'results preserved');
    assert_equal("original transcript clean\n", file_get_contents($path), 'agent transcript untouched');
    assert_true(!is_dir($dir), 'snapshot directory and temporary remnants removed');
    assert_equal(null, ret_call(RetentionStore::class, 'approval', 'claude', 'clean'), 'approval consumed');
    if (HistoryStore::fts_available()) {
        assert_equal($ftsBefore - 1, (int)HistoryStore::db()->query("SELECT COUNT(*) FROM history_fts WHERE history_fts MATCH 'retentionneedle'")->fetchColumn(), 'FTS match count drops by exactly the deleted entry');
    }
    $latest = ret_call(RetentionStore::class, 'cleanups', 1)[0] ?? [];
    foreach (['agent' => 'claude', 'conversation_id' => 'clean', 'reason' => 'approved', 'entries_removed' => 1, 'snapshots_removed' => 1, 'cleaned_at' => RET_NOW] as $key => $value) assert_equal($value, $latest[$key] ?? null, "tombstone $key");
    ret_entry('claude', 'clean', $path, 2);
    assert_equal(['entries_removed' => 1, 'snapshots_removed' => 0], ret_call(RetentionCleaner::class, 'clean', 'claude', 'clean', 'closed', RET_NOW + 1), 'new activity can be cleaned again');
});

ret_case('Refresh after cleanup preserves and merges durable results across imported appends', static function (): void {
    $id = '00000000-0000-4000-8000-000000000016';
    $dir = getenv('HOME_ROOT') . '/.claude/projects/test-retention-results';
    mkdir($dir, 0700, true);
    $path = "$dir/$id.jsonl";
    copy(__DIR__ . '/fixtures/claude_history_results.jsonl', $path);
    try {
        LaunchLedgerStore::upsert('claude', $id, ['transcript_path' => $path], RET_NOW - 100);
        LaunchLedgerStore::mark_archived('claude', $id, 'test archive', RET_NOW - 100);
        assert_true(ClaudeHistoryImporter::import_file($path)['imported'] > 0, 'old evidence imported');
        assert_equal(true, ResultsExtractor::refresh('claude', $id), 'old evidence extracted');
        $old = LaunchLedgerStore::results('claude', $id);
        foreach (['commits', 'prs', 'tests', 'dibs'] as $key) assert_true(count($old[$key]) > 0, "fixture contains $key");
        assert_equal('All planned work is done.', $old['final_message'], 'fixture contains old final reply');
        $cursor = HistoryStore::cursor('claude', $id);
        RetentionCleaner::clean('claude', $id, 'closed', RET_NOW);
        assert_equal(0, HistoryStore::count('claude', $id), 'old evidence history deleted');
        assert_equal($cursor, HistoryStore::cursor('claude', $id), 'real importer cursor survives');

        $append = static function (array $row) use ($path): void {
            file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
        };
        $append(['type' => 'user', 'uuid' => 'ret-new-prompt', 'message' => ['role' => 'user', 'content' => 'Continue after retention']]);
        assert_equal(1, ClaudeHistoryImporter::import_file($path)['imported'], 'only appended prompt imported');
        assert_equal(true, ResultsExtractor::refresh('claude', $id), 'refresh with no new evidence succeeds');
        $preserved = LaunchLedgerStore::results('claude', $id);
        foreach (['final_message', 'commits', 'prs', 'tests', 'dibs'] as $key) assert_equal($old[$key], $preserved[$key], "prompt-only refresh preserves $key");

        $tool = static function (string $id, string $name, array $input, string $output) use ($append): void {
            $append(['type' => 'assistant', 'uuid' => "$id-call", 'timestamp' => '2033-05-18T03:33:21Z', 'message' => ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input],
            ]]]);
            $append(['type' => 'user', 'uuid' => "$id-output", 'message' => ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $output],
            ]]]);
        };
        $tool('ret-commit', 'Bash', ['command' => 'git commit -m Next'], '[session-ledger fed9876] Next');
        $tool('ret-pr', 'Bash', ['command' => 'gh pr create --title Next'], 'https://github.com/example/project/pull/99');
        $tool('ret-test', 'Bash', ['command' => 'php tests/test_retention_cleanup.php'], 'All tests passed');
        $tool('ret-dibs', 'mcp__dibs__todo_release', ['issueId' => 987], '{"ok":true}');
        assert_true(ClaudeHistoryImporter::import_file($path)['imported'] > 0, 'new result tool calls imported');
        $expected = [
            'final_message' => $old['final_message'],
            'commits' => [...$old['commits'], ['sha' => 'fed9876', 'subject' => 'Next']],
            'prs' => [...$old['prs'], 'https://github.com/example/project/pull/99'],
            'tests' => [...$old['tests'], ['command' => 'php tests/test_retention_cleanup.php', 'ok' => true]],
            'dibs' => [...$old['dibs'], ['action' => 'release', 'issue_id' => 987, 'at' => RET_NOW + 1]],
        ];
        for ($pass = 1; $pass <= 3; $pass++) {
            assert_equal(true, ResultsExtractor::refresh('claude', $id), "merge refresh $pass succeeds");
            $merged = LaunchLedgerStore::results('claude', $id);
            foreach ($expected as $key => $value) assert_equal($value, $merged[$key], "refresh $pass merges $key without loss or duplicates");
        }
        $append(['type' => 'assistant', 'uuid' => 'ret-new-final', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'New final reply after cleanup.']]]]);
        assert_equal(1, ClaudeHistoryImporter::import_file($path)['imported'], 'new final reply imported alone');
        $expected['final_message'] = 'New final reply after cleanup.';
        assert_equal(true, ResultsExtractor::refresh('claude', $id), 'new reply refresh succeeds');
        $merged = LaunchLedgerStore::results('claude', $id);
        foreach ($expected as $key => $value) assert_equal($value, $merged[$key], "new reply refresh retains merged $key");
    } finally {
        unlink($path);
    }
});

ret_case('Symlink snapshot directories are rejected before any history deletion', static function (): void {
    $outside = $GLOBALS['RET_ROOT'] . '/outside-snapshots';
    mkdir($outside, 0700);
    foreach (['conversation', 'agent', 'root'] as $level) {
        $id = 'symlink-' . $level;
        $path = ret_seed($id);
        $target = match ($level) {
            'conversation' => $outside,
            'agent' => $outside . '/' . $id,
            'root' => $outside . '/claude/' . $id,
        };
        if (!is_dir($target)) mkdir($target, 0700, true);
        $snapshot = $target . '/' . hash('sha256', 'outside snapshot') . '.jsonl';
        file_put_contents($snapshot, 'outside snapshot');
        file_put_contents($target . '/.tmp-outside', 'outside partial');
        $root = $GLOBALS['RET_ROOT'] . '/symlink-root-' . $level;
        $originalRoot = Config::history_snapshot_dir();
        if ($level === 'conversation') mkdir($root . '/claude', 0700, true);
        elseif ($level === 'agent') mkdir($root, 0700);
        $link = match ($level) {
            'conversation' => $root . '/claude/' . $id,
            'agent' => $root . '/claude',
            'root' => $root,
        };
        assert_true(symlink($outside, $link), "$level symlink fixture created");
        $entries = HistoryStore::entries('claude', $id);
        $cursor = HistoryStore::cursor('claude', $id);
        $cleanups = RetentionStore::cleanups();
        RetentionStore::approve('claude', $id, RET_NOW);
        putenv('HISTORY_SNAPSHOT_DIR=' . $root);
        $threw = false;
        try {
            RetentionCleaner::clean('claude', $id, 'approved', RET_NOW);
        } catch (RuntimeException) {
            $threw = true;
        } finally {
            putenv('HISTORY_SNAPSHOT_DIR=' . $originalRoot);
            unlink($link);
        }
        assert_true($threw, "$level symlink refused");
        assert_equal($entries, HistoryStore::entries('claude', $id), "$level symlink refusal precedes history deletion");
        assert_equal($cursor, HistoryStore::cursor('claude', $id), "$level refusal preserves cursor");
        assert_equal($cleanups, RetentionStore::cleanups(), "$level refusal records no cleanup");
        assert_equal(RET_NOW, RetentionStore::approval('claude', $id), "$level refusal does not consume approval");
        assert_equal('outside snapshot', file_get_contents($snapshot), "$level outside snapshot untouched");
        assert_equal('outside partial', file_get_contents($target . '/.tmp-outside'), "$level outside temporary file untouched");
        assert_equal("original transcript $id\n", file_get_contents($path), "$level transcript untouched");
    }
});

ret_case('remove_all leaves unrelated files and rejects traversal', static function (): void {
    $path = ret_seed('remove');
    TranscriptSnapshots::snapshot('claude', 'remove', $path);
    $dir = Config::history_snapshot_dir() . '/claude/remove';
    file_put_contents($dir . '/keep.txt', 'not a snapshot');
    assert_equal(1, ret_call(TranscriptSnapshots::class, 'remove_all', 'claude', 'remove'), 'only hash snapshots counted');
    assert_equal('not a snapshot', file_get_contents($dir . '/keep.txt'), 'unknown files preserved');
    foreach ([['../escape', 'remove'], ['claude', '../escape']] as [$agent, $id]) {
        $threw = false;
        try { ret_call(TranscriptSnapshots::class, 'remove_all', $agent, $id); } catch (InvalidArgumentException) { $threw = true; }
        assert_true($threw, 'invalid snapshot key refused');
    }
});

ret_case('Snapshot deletion failure records partial counts and rethrows for retry', static function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        echo "  SKIP: root ignores directory write permissions\n";
        return;
    }
    $path = ret_seed('partial-failure');
    TranscriptSnapshots::snapshot('claude', 'partial-failure', $path);
    $dir = Config::history_snapshot_dir() . '/claude/partial-failure';
    chmod($dir, 0500);
    $threw = false;
    try {
        ret_call(RetentionCleaner::class, 'clean', 'claude', 'partial-failure', 'closed', RET_NOW + 2);
    } catch (Throwable) { $threw = true; }
    finally { chmod($dir, 0700); }
    assert_true($threw, 'snapshot failure rethrown');
    assert_equal(0, HistoryStore::count('claude', 'partial-failure'), 'entry transaction already committed');
    assert_equal(1, count(TranscriptSnapshots::list('claude', 'partial-failure')), 'failed snapshot remains a candidate');
    $row = ret_call(RetentionStore::class, 'cleanups', 1)[0] ?? [];
    assert_equal('partial-failure', $row['conversation_id'] ?? null, 'partial cleanup recorded');
    assert_equal(1, $row['entries_removed'] ?? null, 'actual entries recorded');
    assert_equal(0, $row['snapshots_removed'] ?? null, 'no snapshot removal claimed');
});

ret_case('Kept import cursor avoids resurrection; sweep skips tombstones until transcript changes', static function (): void {
    $id = '00000000-0000-4000-8000-000000000014';
    $dir = getenv('HOME_ROOT') . '/.claude/projects/test-retention';
    mkdir($dir, 0700, true);
    $path = "$dir/$id.jsonl";
    $line = static fn (string $uuid, string $text): string => json_encode(['type' => 'user', 'uuid' => $uuid, 'message' => ['role' => 'user', 'content' => $text]]) . "\n";
    file_put_contents($path, $line('old', 'old retained line'));
    touch($path, RET_NOW - 40 * RET_DAY);
    ClaudeHistoryImporter::import_file($path);
    assert_equal(1, HistoryStore::count('claude', $id), 'import setup');
    ret_call(RetentionCleaner::class, 'clean', 'claude', $id, 'closed', RET_NOW);
    assert_equal(0, ClaudeHistoryImporter::import_file($path)['imported'], 'unchanged file is not reimported');
    $sweep = TranscriptSnapshotSweep::run(RET_NOW + 50 * RET_DAY);
    assert_equal(1, $sweep['skipped_cleaned'] ?? null, 'old transcript skipped by tombstone');
    assert_equal([], TranscriptSnapshots::list('claude', $id), 'deleted snapshot not recreated');
    file_put_contents($path, $line('new', 'new retained line'), FILE_APPEND);
    touch($path, RET_NOW + 1);
    assert_equal(1, ClaudeHistoryImporter::import_file($path)['imported'], 'append imported from kept cursor');
    assert_equal(['new retained line'], array_column(HistoryStore::entries('claude', $id), 'text'), 'only new history appears');
    $sweep = TranscriptSnapshotSweep::run(RET_NOW + 50 * RET_DAY);
    assert_equal(0, $sweep['skipped_cleaned'] ?? null, 'mtime after cleanup enables snapshot again');
    assert_equal(1, count(TranscriptSnapshots::list('claude', $id)), 'active transcript snapshotted');
});


ret_case('Snapshot sweep keeps data and logs when tombstone ledger is unreadable; debug rethrows', static function (): void {
    $root = $GLOBALS['RET_ROOT'];
    $id = '00000000-0000-4000-8000-000000000015';
    $path = getenv('HOME_ROOT') . '/.claude/projects/test-retention/' . $id . '.jsonl';
    file_put_contents($path, "fallback transcript\n");
    touch($path, RET_NOW - 40 * RET_DAY);
    file_put_contents($root . '/ledger-blocker', 'not a directory');
    $oldLedger = (string)getenv('LEDGER_SQLITE_FILE');
    $before = (string)@file_get_contents($root . '/error.log');
    putenv('LEDGER_SQLITE_FILE=' . $root . '/ledger-blocker/no.sqlite');
    try {
        TranscriptSnapshotSweep::run(RET_NOW + 50 * RET_DAY);
        assert_equal(1, count(TranscriptSnapshots::list('claude', $id)), 'ledger failure falls toward retaining a snapshot');
        assert_true(strlen((string)@file_get_contents($root . '/error.log')) > strlen($before), 'ledger read failure logged');
        putenv('SESSIONEER_DEBUG=1');
        $threw = false;
        try { TranscriptSnapshotSweep::run(RET_NOW + 50 * RET_DAY); } catch (Throwable) { $threw = true; }
        assert_true($threw, 'debug exposes tombstone read failure');
    } finally {
        putenv('LEDGER_SQLITE_FILE=' . $oldLedger);
        putenv('SESSIONEER_DEBUG');
    }
});

foreach (['move', 'replace', 'rewrite', 'truncate'] as $mode) {
    ret_case("Post-cleanup cursor continuity: $mode", static function () use ($mode): void {
        $number = array_search($mode, ['move', 'replace', 'rewrite', 'truncate'], true) + 20;
        $id = sprintf('00000000-0000-4000-8000-%012d', $number);
        $dir = $GLOBALS['RET_ROOT'] . '/cursor-' . $mode;
        mkdir($dir . '/original', 0700, true);
        mkdir($dir . '/moved', 0700);
        $path = $dir . '/original/' . $id . '.jsonl';
        $line = static fn (string $uuid, string $text): string => json_encode([
            'type' => 'user', 'uuid' => $uuid, 'timestamp' => '2020-01-01T00:00:00Z',
            'message' => ['role' => 'user', 'content' => $text],
        ], JSON_THROW_ON_ERROR) . "\n";
        $oldBytes = $line('old-one', str_repeat('retired history ', 30)) . $line('old-two', 'also retired');
        file_put_contents($path, $oldBytes);
        LaunchLedgerStore::upsert('claude', $id, ['transcript_path' => $path], RET_NOW - 100);
        LaunchLedgerStore::mark_archived('claude', $id, 'test archive', RET_NOW - 100);
        assert_equal(2, ClaudeHistoryImporter::import_file($path)['imported'], "$mode imports original history");
        $before = HistoryStore::cursor('claude', $id);
        RetentionCleaner::clean('claude', $id, 'closed', RET_NOW);
        assert_equal(0, HistoryStore::count('claude', $id), "$mode cleanup removes original entries");
        assert_equal($before, HistoryStore::cursor('claude', $id), "$mode cleanup retains exact cursor");

        if ($mode === 'move') {
            $destination = $dir . '/moved/' . $id . '.jsonl';
            assert_true(rename($path, $destination), 'transcript moved');
            assert_true(!file_exists($path), 'old transcript path absent');
            $path = $destination;
            assert_equal($oldBytes, file_get_contents($path), 'move preserves original bytes');
            file_put_contents($path, $line('new-one', 'new activity'), FILE_APPEND);
        } elseif ($mode === 'replace') {
            file_put_contents($path . '.replacement', $oldBytes . $line('new-one', 'new activity'));
            assert_true(rename($path . '.replacement', $path), 'replacement installed atomically');
            clearstatcache(true, $path);
            assert_true(fileinode($path) !== $before['inode'], 'replacement has a different inode');
            assert_true(str_starts_with((string)file_get_contents($path), $oldBytes), 'replacement preserves complete original prefix');
        } else {
            $text = $mode === 'rewrite' ? str_repeat('different rewritten history ', 50) : 'short rewrite';
            file_put_contents($path, $line('rewritten', $text));
            clearstatcache(true, $path);
            assert_equal($before['inode'], fileinode($path), "$mode keeps original inode");
            assert_true($mode === 'rewrite' ? filesize($path) > $before['offset'] : filesize($path) < $before['offset'], "$mode fixture has expected size relative to cursor");
        }

        $result = ClaudeHistoryImporter::import_file($path);
        $reset = in_array($mode, ['rewrite', 'truncate'], true);
        assert_equal($reset, $result['reset'], "$mode resets only when prior bytes no longer match");
        assert_equal($before['generation'] + ($reset ? 1 : 0), $result['generation'], "$mode generation follows byte continuity");
        assert_equal(1, $result['lines'], "$mode reads only the required new line");
        assert_equal(1, $result['imported'], "$mode imports exactly one entry without resurrecting cleaned history");
        $rows = HistoryStore::entries('claude', $id);
        assert_equal([$reset ? 'rewritten' : 'new-one'], array_column($rows, 'source_key'), "$mode keeps only new source key");
        assert_equal([strtotime('2020-01-01T00:00:00Z')], array_column($rows, 'at'), "$mode imports old-timestamp new bytes without timestamp filtering");
        assert_equal([$reset ? 1 : $before['line'] + 1], array_column($rows, 'position'), "$mode position follows retained offset or reset");
        $after = HistoryStore::cursor('claude', $id);
        assert_equal(realpath($path), $after['path'], "$mode cursor follows current path");
        assert_equal(fileinode($path), $after['inode'], "$mode cursor follows current inode");
        assert_equal(strlen((string)file_get_contents($path)), $after['offset'], "$mode cursor reaches end of transcript");
        assert_equal(0, ClaudeHistoryImporter::import_file($path)['imported'], "$mode repeat import is idempotent");
        assert_equal($rows, HistoryStore::entries('claude', $id), "$mode repeat import keeps exact rows");
    });
}

test_exit();
