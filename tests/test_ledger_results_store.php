<?php

declare(strict_types=1);

/**
 * The results half of the launch ledger (ledger step 12): the `ledger_results` table in ledger.sqlite and
 * LaunchLedgerStore::write_results() / results().
 *
 * Groups:
 *  - S1 schema: the table exists next to launch_ledger with the contract's columns and a primary key
 *    on agent + conversation_id; the ledger row readers do not grow a results key.
 *  - S2 round trip: write_results() returns true; results() decodes final_message, commits, prs, tests,
 *    dibs, source_entries and extracted_at (the given $now, else about now); the JSON columns hold JSON text.
 *  - S3 no ledger row: write_results() returns false and writes nothing (also when only another
 *    agent has a row for that conversation id); results() is null for an unknown or result-less row.
 *  - S4 replace: a second write replaces the previous row completely (one row, shorter lists, null message).
 *  - S5 isolation: two agents with one conversation id, two conversations, keep separate results.
 *  - S6 never deleted: there is no delete method; mark_archived, clear_archived, a later upsert and
 *    record_event leave the results alone.
 *  - S7 edge values: empty lists decode to [] (not null), unicode and large values survive, 50 commits.
 *
 * Isolated temp ledger only; no history, no tmux, no network. Written before the implementation: a missing
 * method fails its own checks instead of stopping the file.
 */

require __DIR__ . '/lib/ledger_results.php';

use HostAgent\Stores\LaunchLedgerStore;

lr_root('ledger-results-store');
lr_assert_isolated();

$cols = static function (): array {
    $out = [];
    foreach (lr_raw_pdo()->query('PRAGMA table_info(ledger_results)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $out[$c['name']] = ['type' => strtoupper((string) $c['type']), 'pk' => (int) $c['pk']];
    }

    return $out;
};

echo "S1: schema\n";
lr_fresh('s1');
lr_ledger('claude', 'conv-1');
$tables = lr_raw_pdo()->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(in_array('launch_ledger', $tables, true), 'precondition: launch_ledger exists');
assert_true(in_array('ledger_results', $tables, true), 'ledger.sqlite has the ledger_results table (tables: ' . implode(', ', $tables) . ')');
$c = $tables !== [] && in_array('ledger_results', $tables, true) ? $cols() : [];
foreach (['agent', 'conversation_id', 'final_message', 'commits', 'prs', 'tests', 'dibs', 'source_entries', 'extracted_at'] as $name) {
    assert_true(isset($c[$name]), "ledger_results has a {$name} column");
}
assert_true(($c['agent']['pk'] ?? 0) > 0 && ($c['conversation_id']['pk'] ?? 0) > 0, 'the primary key is agent + conversation_id');
foreach (['final_message', 'commits', 'prs', 'tests', 'dibs'] as $name) {
    assert_equal('TEXT', $c[$name]['type'] ?? null, "{$name} is TEXT");
}
foreach (['source_entries', 'extracted_at'] as $name) {
    assert_true(in_array($c[$name]['type'] ?? null, ['INT', 'INTEGER'], true), "{$name} is an integer column");
}
assert_equal([], lr_raw_rows(), 'a new ledger has no results rows');
$row = LaunchLedgerStore::read('claude', 'conv-1');
assert_true(is_array($row) && !array_key_exists('results', $row), 'LaunchLedgerStore::read() rows carry no results key');
$listed = LaunchLedgerStore::list([], 10);
assert_true(!array_key_exists('results', $listed[0] ?? []), 'LaunchLedgerStore::list() rows carry no results key');

echo "S2: write_results() and results() round trip\n";
lr_fresh('s2');
lr_ledger('claude', 'conv-1');
$sample = lr_sample_results();
assert_true(lr_write_results('claude', 'conv-1', $sample, 1796200000) === true, 'write_results() returns true for a ledger row');
$got = lr_results('claude', 'conv-1');
assert_equal($sample + ['extracted_at' => 1796200000], is_array($got) ? $got : null, 'results() returns what was written plus extracted_at, decoded');
assert_equal(
    ['agent' => 'claude', 'conversation_id' => 'conv-1', 'final_message' => 'All planned work is done.', 'source_entries' => 22, 'extracted_at' => 1796200000],
    array_intersect_key(lr_raw_rows()[0] ?? [], array_flip(['agent', 'conversation_id', 'final_message', 'source_entries', 'extracted_at'])) + [],
    'the scalar columns hold the plain values'
);
$raw = lr_raw_rows()[0] ?? [];
assert_equal($sample['commits'], json_decode((string) ($raw['commits'] ?? ''), true), 'commits is stored as JSON text');
assert_equal($sample['prs'], json_decode((string) ($raw['prs'] ?? ''), true), 'prs is stored as JSON text');
assert_equal($sample['tests'], json_decode((string) ($raw['tests'] ?? ''), true), 'tests is stored as JSON text, null ok kept');
assert_equal($sample['dibs'], json_decode((string) ($raw['dibs'] ?? ''), true), 'dibs is stored as JSON text');
$got = is_array($got) ? $got : [];
assert_true(is_int($got['source_entries'] ?? null) && is_int($got['extracted_at'] ?? null), 'source_entries and extracted_at decode as integers');
assert_true(is_int($got['dibs'][0]['issue_id'] ?? null) && is_int($got['dibs'][0]['at'] ?? null), 'dibs issue_id and at decode as integers');
$t2 = $got['tests'][2] ?? [];
assert_true(array_key_exists('ok', $t2) && $t2['ok'] === null, 'a test with ok null decodes with ok null');

lr_fresh('s2b');
lr_ledger('claude', 'conv-1');
$before = time();
assert_true(lr_write_results('claude', 'conv-1', lr_sample_results()) === true, 'write_results() without $now returns true');
$at = (lr_results('claude', 'conv-1')['extracted_at'] ?? 0);
assert_true(is_int($at) && $at >= $before && $at <= time() + 1, 'without $now, extracted_at is the current time');

echo "S3: no ledger row\n";
lr_fresh('s3');
assert_true(lr_write_results('claude', 'ghost', lr_sample_results(), 1796200000) === false, 'write_results() returns false when the conversation has no ledger row');
assert_equal([], lr_raw_rows(), 'and writes nothing');
assert_equal(null, lr_results('claude', 'ghost'), 'results() of an unknown conversation is null');
lr_ledger('codex', 'shared-id');
assert_true(lr_write_results('claude', 'shared-id', lr_sample_results(), 1796200000) === false, 'a row for another agent with that conversation id does not count');
assert_equal([], lr_raw_rows(), 'nothing written for the wrong agent');
assert_equal(null, lr_results('codex', 'shared-id'), 'a ledger row with no results has null results');
lr_ledger('claude', 'other');
assert_equal(null, lr_results('claude', 'other'), 'a different ledger row is still null');

echo "S4: a second write replaces the first\n";
lr_fresh('s4');
lr_ledger('claude', 'conv-1');
lr_write_results('claude', 'conv-1', lr_sample_results(), 100);
$second = ['final_message' => null, 'commits' => [], 'prs' => [], 'tests' => [], 'dibs' => [['action' => 'release', 'issue_id' => 9, 'at' => 5]], 'source_entries' => 3];
assert_true(lr_write_results('claude', 'conv-1', $second, 200) === true, 'the second write returns true');
assert_equal($second + ['extracted_at' => 200], lr_results('claude', 'conv-1'), 'results() shows only the second write: nothing of the first is merged in');
assert_equal(1, count(lr_raw_rows()), 'one row, not two');

echo "S5: isolation between agents and conversations\n";
lr_fresh('s5');
lr_ledger('claude', 'same-id');
lr_ledger('codex', 'same-id');
lr_ledger('claude', 'second');
lr_write_results('claude', 'same-id', lr_sample_results(['final_message' => 'from claude']), 10);
lr_write_results('codex', 'same-id', lr_sample_results(['final_message' => 'from codex']), 20);
assert_equal('from claude', lr_results('claude', 'same-id')['final_message'] ?? null, 'claude results kept apart');
assert_equal('from codex', lr_results('codex', 'same-id')['final_message'] ?? null, 'codex results kept apart');
assert_equal(null, lr_results('claude', 'second'), 'another conversation of the agent has none');
lr_write_results('claude', 'same-id', lr_sample_results(['final_message' => 'claude again']), 30);
assert_equal('from codex', lr_results('codex', 'same-id')['final_message'] ?? null, 'rewriting one agent leaves the other alone');
assert_equal(2, count(lr_raw_rows()), 'two rows');

echo "S6: results are never deleted\n";
lr_fresh('s6');
foreach (['delete_results', 'delete', 'clear_results', 'remove_results', 'prune_results'] as $m) {
    assert_true(!method_exists(LaunchLedgerStore::class, $m), "LaunchLedgerStore has no {$m}()");
}
lr_ledger('claude', 'conv-1', 1000, ['session_name' => 's-1']);
lr_write_results('claude', 'conv-1', lr_sample_results(), 100);
$expected = lr_results('claude', 'conv-1');
assert_true(LaunchLedgerStore::mark_archived('claude', 'conv-1', 'killed', 2000), 'precondition: archived');
assert_equal($expected, lr_results('claude', 'conv-1'), 'mark_archived keeps the results');
LaunchLedgerStore::clear_archived('claude', 'conv-1');
assert_equal($expected, lr_results('claude', 'conv-1'), 'clear_archived keeps the results');
lr_ledger('claude', 'conv-1', 3000, ['title' => 'Renamed', 'session_name' => 's-2']);
assert_equal($expected, lr_results('claude', 'conv-1'), 'a later upsert of the ledger row keeps the results');
LaunchLedgerStore::record_event('claude', 'conv-1', 'goal', 'A goal', 3100);
LaunchLedgerStore::set_end_state('claude', 'conv-1', 'done');
assert_equal($expected, lr_results('claude', 'conv-1'), 'events and end state keep the results');
assert_equal(1, count(lr_raw_rows()), 'still one results row');

echo "S7: edge values\n";
lr_fresh('s7');
lr_ledger('claude', 'conv-1');
$empty = ['final_message' => null, 'commits' => [], 'prs' => [], 'tests' => [], 'dibs' => [], 'source_entries' => 0];
lr_write_results('claude', 'conv-1', $empty, 1);
assert_equal($empty + ['extracted_at' => 1], lr_results('claude', 'conv-1'), 'empty lists decode to [] and a null message stays null (not "" and not null lists)');
$odd = "Done \u{2713} \"quoted\" back\\slash\nnewline \u{1F600}";
$fifty = [];
for ($i = 1; $i <= 50; $i++) {
    $fifty[] = ['sha' => sprintf('%07x', $i), 'subject' => "Commit {$i} \u{00e9}"];
}
$big = ['final_message' => $odd . str_repeat('x', 20000), 'commits' => $fifty, 'prs' => [], 'tests' => [], 'dibs' => [], 'source_entries' => 4096];
lr_write_results('claude', 'conv-1', $big, 2);
assert_equal($big + ['extracted_at' => 2], lr_results('claude', 'conv-1'), 'unicode, escapes, a 20 kB message and 50 commits round trip unchanged');
lr_write_results('claude', 'conv-1', ['final_message' => '', 'commits' => [], 'prs' => [], 'tests' => [], 'dibs' => [], 'source_entries' => 1], 3);
assert_equal('', lr_results('claude', 'conv-1')['final_message'] ?? '<missing>', 'an empty-string message stays an empty string');

test_exit();
