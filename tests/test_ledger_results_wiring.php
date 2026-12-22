<?php

declare(strict_types=1);

/**
 * Results refresh wired into the history import (ledger step 12): HostAgent\History\HistoryImportJob::run()
 * and HostAgent\History\LifecycleMarker::run() refresh a conversation's ledger results after importing
 * it, when the import added entries or the conversation has no results row yet.
 *
 * Groups:
 *  - J1 job, happy path: one pass over a Claude, a Codex and an OpenCode ledger conversation writes each
 *    one's results (final message, commits, tests); a transcript completed over several rounds ends
 *    with results covering all entries.
 *  - J2 job, nothing imported and results exist: a second pass leaves the stored results untouched
 *    (a sentinel written into the row survives).
 *  - J3 job, new lines: an appended transcript line refreshes the results (sentinel gone, new message).
 *  - J4 job, nothing imported but no results row yet (entries imported earlier, or the row removed): the
 *    pass creates it.
 *  - J5 job, results failure: a failure for one conversation in the middle of a pass is in `errors` under
 *    `<agent>:<id>`, logged as `sessioneer-history-import: <agent>:<id> results: <message>`, does not
 *    stop the conversations around it, does not undo its import, and the next pass (failure gone)
 *    creates the missing results; counts stay right.
 *  - J6 job, debug mode: a results failure throws a RuntimeException naming the conversation after the
 *    whole pass, with the lock released and the others done.
 *  - J7 job, no transcript: a ledger row whose transcript is missing makes no results row and no error.
 *  - M1..M5 LifecycleMarker::run(): results after import, untouched when nothing was imported, refreshed
 *    after an appended line, created when missing, no ledger row means no results and no error, a results
 *    failure listed in `errors`, logged, snapshot and import intact, debug mode throws.
 *
 * Everything under one temp root (HOME_ROOT, ledger, history, snapshots, opencode.db); no systemctl, tmux,
 * network or real transcript. A results failure is provoked with a SQLite trigger on ledger_results (it
 * raises "results boom" for one conversation id). Written before the implementation: a missing class or
 * method fails its checks instead of stopping the file.
 */

require __DIR__ . '/lib/ledger_results.php';

use HostAgent\History\ClaudeHistoryImporter;
use HostAgent\History\HistoryStore;
use HostAgent\History\LifecycleMarker;
use HostAgent\Services\Config;
use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SqliteDb;

const LR_JOB = 'HostAgent\\History\\HistoryImportJob';
const LR_PREFIX = 'sessioneer-history-import: ';

lr_root('ledger-results-wiring');
lr_assert_isolated();
$ROOT = $GLOBALS['LR_ROOT'];

function job(?int $budget = null): array
{
    if (!class_exists(LR_JOB) || !method_exists(LR_JOB, 'run')) {
        return ['<error>' => 'HistoryImportJob::run does not exist'];
    }
    $r = lr_guarded(static fn () => call_user_func([LR_JOB, 'run'], $budget));
    if (!is_array($r)) {
        return ['<error>' => 'run() did not return an array'];
    }
    ksort($r);

    return $r;
}

function marker(string $id): array
{
    $r = lr_guarded(static fn () => LifecycleMarker::run($id));

    return is_array($r) ? $r : ['<error>' => 'run() did not return an array'];
}

/** True when the ledger holds a results row (an error marker or null is not one). */
function has_results(string $agent, string $id): bool
{
    $r = lr_results($agent, $id);

    return is_array($r) && !isset($r['<error>']) && array_key_exists('final_message', $r);
}

function cnt(string $agent, string $id): int
{
    return HistoryStore::count($agent, $id);
}

function sentinel(string $agent, string $id): void
{
    try {
        $stmt = lr_raw_pdo()->prepare("UPDATE ledger_results SET final_message = 'SENTINEL', extracted_at = 5 WHERE agent = ? AND conversation_id = ?");
        $stmt->execute([$agent, $id]);
    } catch (Throwable) {
        // No ledger_results table yet: the checks that follow fail on their own.
    }
}

function claude_big(string $uuid, int $n): string
{
    $out = '';
    for ($i = 1; $i <= $n; $i++) {
        $text = "line {$i} " . str_repeat('plain words here ', 15);
        $out .= $i % 2 === 1
            ? lr_jl(['type' => 'user', 'uuid' => "bu-{$i}", 'message' => ['role' => 'user', 'content' => $text]])
            : lr_jl(['type' => 'assistant', 'uuid' => "ba-{$i}", 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]]]]);
    }

    return lr_claude_place($uuid, $out);
}

function lock_free(): bool
{
    $lock = Config::history_sqlite_path() . '.import.lock';
    if (!is_file($lock)) {
        return true;
    }
    $h = fopen($lock, 'c');
    $free = $h !== false && flock($h, LOCK_EX | LOCK_NB);
    if ($h !== false) {
        flock($h, LOCK_UN);
        fclose($h);
    }

    return $free;
}

$FIXTURE_REPLY = 'All planned work is done.';
$n = 300;

echo "J1: one pass writes results for Claude, Codex and OpenCode conversations\n";
lr_fresh('j1');
$C1 = lr_uuid(++$n);
$X1 = lr_tid(++$n);
$O1 = 'ses_wiringone';
lr_claude_fixture($C1);
lr_codex_fixture($X1);
lr_oc_session($O1, 'composer phpstan', '{"exit_code": 1}', 'Oc closing.');
lr_ledger('claude', $C1, 3000);
lr_ledger('codex', $X1, 2000);
lr_ledger('opencode', $O1, 1000);
$r = job();
assert_equal([], $r['errors'] ?? '<none>', 'no errors in the pass');
assert_equal([3, 22 + 12 + 4], [$r['conversations'] ?? null, $r['imported'] ?? null], 'the summary still counts three conversations and every imported entry');
$rc = lr_results('claude', $C1);
assert_equal([$FIXTURE_REPLY, [['sha' => 'abc1234', 'subject' => 'Subject']], 22], [$rc['final_message'] ?? null, $rc['commits'] ?? null, $rc['source_entries'] ?? null], 'Claude results: final message, the commit and the entry count');
assert_equal(2, count($rc['tests'] ?? []), 'Claude results: two test runs');
$rx = lr_results('codex', $X1);
assert_equal(['Codex done.', [['sha' => 'def5678', 'subject' => 'Codex subject']], 12], [$rx['final_message'] ?? null, $rx['commits'] ?? null, $rx['source_entries'] ?? null], 'Codex results');
$ro = lr_results('opencode', $O1);
assert_equal(['Oc closing.', [['command' => 'composer phpstan', 'ok' => false]], 4], [$ro['final_message'] ?? null, $ro['tests'] ?? null, $ro['source_entries'] ?? null], 'OpenCode results');
assert_true(lock_free(), 'the import lock is free after the pass');

echo "J1: a transcript completed over several rounds ends with results over all of it\n";
lr_fresh('j1b');
putenv('HISTORY_IMPORT_MAX_BYTES=4096');
$B1 = lr_uuid(++$n);
claude_big($B1, 60);
lr_ledger('claude', $B1);
$r = job();
assert_equal(60, cnt('claude', $B1), 'precondition: all 60 entries were imported in one run');
$rb = lr_results('claude', $B1);
assert_equal(60, $rb['source_entries'] ?? null, 'source_entries covers every round');
assert_true(str_starts_with((string) ($rb['final_message'] ?? ''), 'line 60 '), 'the final message is the last reply of the whole transcript');
putenv('HISTORY_IMPORT_MAX_BYTES');

echo "J2: nothing imported and results exist: the stored results are left alone\n";
lr_fresh('j2');
$C2 = lr_uuid(++$n);
$path2 = lr_claude_fixture($C2);
lr_ledger('claude', $C2);
job();
assert_true(has_results('claude', $C2), 'precondition: the first pass wrote results');
sentinel('claude', $C2);
$r = job();
assert_equal(0, $r['imported'] ?? null, 'precondition: the second pass imported nothing');
$kept = lr_results('claude', $C2);
assert_equal(['SENTINEL', 5], [$kept['final_message'] ?? null, $kept['extracted_at'] ?? null], 'the second pass did not extract again');

echo "J3: an appended transcript line refreshes the results\n";
file_put_contents($path2, lr_jl(['type' => 'assistant', 'uuid' => 'appended-1', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Appended closing words']]]]), FILE_APPEND);
$r = job();
assert_equal(1, $r['imported'] ?? null, 'precondition: one line imported');
$fresh = lr_results('claude', $C2);
assert_equal(['Appended closing words', 23], [$fresh['final_message'] ?? null, $fresh['source_entries'] ?? null], 'the results were extracted again: new final message, 23 entries');
assert_true(($fresh['extracted_at'] ?? 0) > 5, 'extracted_at moved on');

echo "J4: nothing imported but no results row yet: the pass creates it\n";
lr_fresh('j4');
$C4 = lr_uuid(++$n);
lr_claude_fixture($C4);
lr_ledger('claude', $C4);
$imp = lr_guarded(static fn () => ClaudeHistoryImporter::import_conversation($C4));
assert_equal(22, $imp['imported'] ?? null, 'precondition: imported without a results refresh');
assert_equal(null, lr_results('claude', $C4), 'precondition: no results yet');
$r = job();
assert_equal(0, $r['imported'] ?? null, 'the pass imports nothing');
assert_equal($FIXTURE_REPLY, lr_results('claude', $C4)['final_message'] ?? null, 'but the missing results are created');
try {
    lr_raw_pdo()->exec('DELETE FROM ledger_results');
} catch (Throwable) {
}
assert_equal(null, lr_results('claude', $C4), 'precondition: results removed behind the code\'s back');
job();
assert_equal($FIXTURE_REPLY, lr_results('claude', $C4)['final_message'] ?? null, 'the next pass re-creates them');

echo "J5: a results failure in the middle of a pass\n";
lr_fresh('j5');
$A5 = lr_uuid(++$n);
$B5 = lr_uuid(++$n);
$D5 = lr_uuid(++$n);
$X5 = lr_tid(++$n);
foreach ([$A5, $B5, $D5] as $id) {
    lr_claude_fixture($id);
}
lr_codex_fixture($X5);
lr_ledger('claude', $A5, 5000);
lr_ledger('claude', $B5, 4000);
lr_ledger('codex', $X5, 3500);
lr_ledger('claude', $D5, 3000);
assert_true(lr_break_results_for($B5), 'precondition: ledger_results exists and now refuses a write for the middle conversation');
$before = lr_log_offset();
$r = job();
assert_equal(1, count($r['errors'] ?? []), 'exactly one error in the summary');
assert_equal(["claude:{$B5}"], array_keys($r['errors'] ?? []), 'keyed <agent>:<conversation id>');
assert_contains('results boom', (string) (($r['errors'] ?? [])["claude:{$B5}"] ?? ''), 'with the failure message');
assert_equal([4, 22 + 22 + 12 + 22], [$r['conversations'] ?? null, $r['imported'] ?? null], 'all four conversations were handled and every entry counted');
assert_equal(22, cnt('claude', $B5), 'the failed conversation stays imported');
assert_equal(null, lr_results('claude', $B5), 'and has no results');
foreach (['claude' => [$A5, $D5], 'codex' => [$X5]] as $agent => $ids) {
    foreach ($ids as $id) {
        assert_true(has_results($agent, $id), "{$agent} {$id}: the conversations before and after it still got results");
    }
}
$logged = array_values(array_filter(lr_lines(lr_log_since($before)), static fn (string $l): bool => str_contains($l, LR_PREFIX)));
assert_equal(1, count($logged), 'one import log line for it');
assert_true(str_contains($logged[0] ?? '', LR_PREFIX . "claude:{$B5} results: ") && str_contains($logged[0] ?? '', 'results boom'), 'logged as `sessioneer-history-import: <agent>:<id> results: <message>`');
assert_true(lock_free(), 'the lock is released');
lr_unbreak_results();
$r = job();
assert_equal([[], 0], [$r['errors'] ?? null, $r['imported'] ?? null], 'the next pass: no error, nothing imported');
assert_equal($FIXTURE_REPLY, lr_results('claude', $B5)['final_message'] ?? null, 'the next pass writes the missing results (imported earlier, no results row)');

lr_fresh('j5b');
$X6 = lr_tid(++$n);
$C6 = lr_uuid(++$n);
lr_codex_fixture($X6);
lr_claude_fixture($C6);
lr_ledger('codex', $X6, 2000);
lr_ledger('claude', $C6, 1000);
assert_true(lr_break_results_for($X6), 'precondition: results refused for the Codex conversation');
$r = job();
assert_equal(["codex:{$X6}"], array_keys($r['errors'] ?? []), 'a Codex results failure is keyed codex:<id>');
assert_true(has_results('claude', $C6), 'the Claude conversation after it got results');

echo "J6: debug mode throws after the whole pass\n";
lr_fresh('j6');
$A7 = lr_uuid(++$n);
$B7 = lr_uuid(++$n);
$D7 = lr_uuid(++$n);
foreach ([$A7, $B7, $D7] as $id) {
    lr_claude_fixture($id);
}
lr_ledger('claude', $A7, 3000);
lr_ledger('claude', $B7, 2000);
lr_ledger('claude', $D7, 1000);
lr_ledger('claude', lr_uuid(++$n), 500);
assert_true(lr_break_results_for($B7), 'precondition: results refused for the middle conversation');
putenv('SESSIONEER_DEBUG=1');
$before = lr_log_offset();
$caught = lr_thrown(static fn () => call_user_func([LR_JOB, 'run']));
putenv('SESSIONEER_DEBUG');
assert_true(str_starts_with($caught, 'RuntimeException: '), 'run() throws a RuntimeException (got ' . $caught . ')');
assert_contains("claude:{$B7}", $caught, 'the message names the conversation');
assert_true(has_results('claude', $A7) && has_results('claude', $D7), 'the conversations around it still got results before the throw');
assert_equal(22, cnt('claude', $B7), 'its import is kept');
assert_equal(1, count(array_filter(lr_lines(lr_log_since($before)), static fn (string $l): bool => str_contains($l, LR_PREFIX . "claude:{$B7} results: "))), 'the failure is logged once as in production');
assert_true(lock_free(), 'the lock is released after the throw');

echo "J7: a missing transcript is neither results nor an error\n";
lr_fresh('j7');
lr_ledger('claude', lr_uuid(++$n), 900);
lr_ledger('codex', lr_tid(++$n), 800);
$r = job();
assert_equal([[], 2, 0], [$r['errors'] ?? null, $r['missing'] ?? null, $r['imported'] ?? null], 'two missing, no errors');
assert_equal([], lr_raw_rows(), 'no results rows');

// ------------------------------------------------------------------ LifecycleMarker

echo "M1: run() writes results after the import\n";
lr_fresh('m1');
$M1 = lr_uuid(++$n);
$path = lr_claude_fixture($M1);
lr_ledger('claude', $M1);
$r = marker($M1);
assert_equal([[], 22], [$r['errors'] ?? null, $r['imported'] ?? null], 'precondition: imported, no errors');
$res = lr_results('claude', $M1);
assert_equal([$FIXTURE_REPLY, [['sha' => 'abc1234', 'subject' => 'Subject']], 22], [$res['final_message'] ?? null, $res['commits'] ?? null, $res['source_entries'] ?? null], 'results written by the hook worker');

echo "M2: nothing imported and results exist: left alone\n";
sentinel('claude', $M1);
$r = marker($M1);
assert_equal(0, $r['imported'] ?? null, 'precondition: nothing imported');
assert_equal(['SENTINEL', 5], [lr_results('claude', $M1)['final_message'] ?? null, lr_results('claude', $M1)['extracted_at'] ?? null], 'the stored results are untouched');

echo "M3: an appended line refreshes the results\n";
file_put_contents($path, lr_jl(['type' => 'assistant', 'uuid' => 'appended-m', 'message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Marker closing words']]]]), FILE_APPEND);
$r = marker($M1);
assert_equal(1, $r['imported'] ?? null, 'precondition: one line imported');
assert_equal(['Marker closing words', 23], [lr_results('claude', $M1)['final_message'] ?? null, lr_results('claude', $M1)['source_entries'] ?? null], 'results refreshed');

echo "M4: imported earlier with no results row: created\n";
lr_fresh('m4');
$M4 = lr_uuid(++$n);
lr_claude_fixture($M4);
lr_ledger('claude', $M4);
ClaudeHistoryImporter::import_conversation($M4);
assert_equal(null, lr_results('claude', $M4), 'precondition: no results');
$r = marker($M4);
assert_equal(0, $r['imported'] ?? null, 'nothing new imported');
assert_equal($FIXTURE_REPLY, lr_results('claude', $M4)['final_message'] ?? null, 'results created');

echo "M5: no ledger row means no results and no error\n";
lr_fresh('m5');
$M5 = lr_uuid(++$n);
lr_claude_fixture($M5);
$r = marker($M5);
assert_equal([[], 22], [$r['errors'] ?? null, $r['imported'] ?? null], 'import done, no errors');
assert_equal([], lr_raw_rows(), 'no results rows');
assert_true(is_string($r['snapshot'] ?? null), 'the snapshot is still taken');

echo "M6: a results failure is reported and does not undo the rest\n";
lr_fresh('m6');
$M6 = lr_uuid(++$n);
lr_claude_fixture($M6);
lr_ledger('claude', $M6);
assert_true(lr_break_results_for($M6), 'precondition: results refused');
$before = lr_log_offset();
$r = marker($M6);
$errors = $r['errors'] ?? [];
assert_equal(1, count($errors), 'one entry in errors');
assert_true(str_contains((string) ($errors[0] ?? ''), 'results') && str_contains((string) ($errors[0] ?? ''), 'results boom'), 'it names results and carries the message');
assert_equal(22, $r['imported'] ?? null, 'the import is reported');
assert_equal(22, cnt('claude', $M6), 'and kept');
assert_true(is_string($r['snapshot'] ?? null) && is_file($r['snapshot']), 'the snapshot is still taken');
assert_equal(1, preg_match('/' . preg_quote($M6, '/') . ' results: .*results boom/', lr_log_since($before)), 'logged with the conversation id and `results: <message>`');
putenv('SESSIONEER_DEBUG=1');
lr_fresh('m6b');
$M7 = lr_uuid(++$n);
lr_claude_fixture($M7);
lr_ledger('claude', $M7);
lr_break_results_for($M7);
$caught = lr_thrown(static fn () => LifecycleMarker::run($M7));
putenv('SESSIONEER_DEBUG');
assert_true(str_starts_with($caught, 'RuntimeException: ') && str_contains($caught, $M7), 'debug mode throws a RuntimeException naming the conversation (got ' . $caught . ')');
assert_equal(22, cnt('claude', $M7), 'the import is kept in debug mode too');

test_exit();
