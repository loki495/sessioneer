<?php

declare(strict_types=1);

/**
 * The history search on the host (HostAgent\History\HistorySearchService::search(), host action `history_search`
 * routed by dispatch_action() in host-agent/lib/Sessions.php).
 *
 * Groups, each against an isolated history and ledger database seeded through HistoryStore::write_batch() and
 * LaunchLedgerStore::upsert()/mark_archived():
 *  - Request validation: q (missing, blank, wrong type, 200/201 characters), agent, workdir, task_id, since, until
 *    and limit (wrong type or range) each refused with a message naming the key and no data; extra keys ignored.
 *  - Reply shape: ok, matches, truncated; the exact key set of a match and the types of its values.
 *  - Matching: case-insensitive, several terms are ANDed in any order, whitespace-only gaps, no match is ok with [].
 *  - Literal terms: quotes, *, -, :, OR, NEAR, parentheses, _ and % carry no syntax and never raise an error.
 *  - Filters: agent, workdir (exact), task_id, since/until (inclusive, an entry with no `at` never matches), alone
 *    and combined; a conversation with no ledger row never matches workdir/task_id.
 *  - Order, limit and truncated: newest first (at desc, id desc), default 20, 1..100, exactly-limit is not truncated.
 *  - Ledger fields: null when the conversation has no ledger row, archived true only with archived_at.
 *  - Snippet: about 200 characters around a matching term, ... on a cut side only, control characters become
 *    spaces, multibyte text stays valid UTF-8, secrets not redacted at import never come back.
 *  - No-FTS fallback: history_fts and its triggers dropped and HistoryStore::$ftsMissing set; every earlier request
 *    gives an identical reply.
 *  - Read only: row counts and the bytes of both database files (and their -wal) are unchanged by a search.
 *  - dispatch_action routes history_search to HistorySearchService::search().
 *
 * No tmux, no claude and no network: the stores and the host action dispatcher only. The CLI is
 * test_cli_history_search.php, the dashboard page is test_ui_history_search.php.
 */

require __DIR__ . '/lib/session_state.php';

$root = state_env('history-search');
putenv('SESSIONEER_DEBUG');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\History\HistorySearchService;
use HostAgent\History\HistoryStore;
use HostAgent\Stores\LaunchLedgerStore;

/** Runs a call; a missing class or method shows as an error marker so each assertion fails alone instead of aborting the file. */
function attempt(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return ['<error>' => $e::class . ': ' . $e->getMessage()];
    }
}

/** @param array<string, mixed> $request */
function srch(array $request): array
{
    $reply = attempt(static fn (): array => HistorySearchService::search($request));

    return is_array($reply) ? $reply : ['<error>' => 'not an array'];
}

/** @var array<int, string> $KEYS entry id => the source_key the seed gave it, used as the entry's label */
$KEYS = [];

/** @param list<array{key: string, at: ?int, text: string, role?: string, kind?: string, tool?: ?string}> $entries */
function seed(string $agent, string $conversation, array $entries): void
{
    $pdo = HistoryStore::db();
    $rows = [];
    foreach ($entries as $i => $e) {
        $rows[] = ['source_key' => $e['key'], 'seq' => 0, 'position' => $i, 'generation' => 1, 'role' => $e['role'] ?? 'user', 'kind' => $e['kind'] ?? 'text',
            'tool_name' => $e['tool'] ?? null, 'tool_use_id' => null, 'at' => $e['at'], 'text' => $e['text'], 'full_chars' => mb_strlen($e['text']), 'trimmed' => false];
    }
    HistoryStore::write_batch($pdo, $agent, $conversation, $rows, ['path' => '/nowhere/' . $conversation . '.jsonl', 'profile' => null, 'inode' => 1, 'offset' => 1, 'line' => 1, 'generation' => 1, 'size' => 1, 'mtime' => 1, 'tail_hash' => ''], 1);
}

/** @return list<string> the labels of a reply's matches in reply order; a marker when the reply is not ok. */
function labels(array $reply): array
{
    global $KEYS;
    if (($reply['ok'] ?? null) !== true) {
        return ['<not ok: ' . json_encode($reply) . '>'];
    }

    return array_map(static fn (array $m): string => $KEYS[$m['entry_id'] ?? 0] ?? '<unknown entry ' . json_encode($m['entry_id'] ?? null) . '>', $reply['matches'] ?? []);
}

/** Asserts the reply is a refusal whose message names $key. */
function assert_refused(array $reply, string $key, string $what): void
{
    assert_equal(false, $reply['ok'] ?? null, "{$what}: ok is false");
    assert_true(is_string($reply['message'] ?? null) && str_contains($reply['message'], $key), "{$what}: the message names '{$key}' (got " . var_export($reply['message'] ?? null, true) . ')');
    assert_true(!array_key_exists('matches', $reply), "{$what}: no data in a refusal");
}

function snippet_of(string $query): string
{
    $reply = srch(['q' => $query]);

    return (string)($reply['matches'][0]['snippet'] ?? '<no match: ' . json_encode($reply) . '>');
}

$CONTROLS = '/[\x00-\x08\x0a-\x1f\x7f]/';

// --- Seed ----------------------------------------------------------------------------------------------------------
LaunchLedgerStore::upsert('claude', 'c1', ['session_name' => 's-one', 'workdir' => '/w/a', 'task_id' => 10, 'title' => 'Alpha'], 100);
LaunchLedgerStore::upsert('claude', 'c2', ['session_name' => 's-two', 'workdir' => '/w/b', 'task_id' => 11, 'title' => 'Bravo'], 100);
LaunchLedgerStore::mark_archived('claude', 'c2', 'killed', 200);
LaunchLedgerStore::upsert('claude', 'c4', ['session_name' => 's-four', 'workdir' => '/w/a', 'title' => 'Delta'], 100);
LaunchLedgerStore::upsert('claude', 'c5', ['session_name' => 's-five', 'workdir' => '/w/c', 'task_id' => 10, 'title' => 'Echo'], 100);

seed('claude', 'c1', [
    ['key' => 'k1', 'at' => 1000, 'text' => 'deploy the zebra service now'],
    ['key' => 'k2', 'at' => 2000, 'text' => 'zebra rollback and giraffe notes'],
    ['key' => 'k3', 'at' => null, 'text' => 'timeless zebra entry'],
]);
seed('claude', 'c2', [
    ['key' => 'k4', 'at' => 3000, 'text' => 'zebra giraffe parade', 'role' => 'assistant'],
    ['key' => 'k5', 'at' => 3000, 'text' => 'zebra tie breaker'],
]);
seed('codex', 'c3', [['key' => 'k6', 'at' => 4000, 'text' => 'zebra from codex', 'role' => 'assistant', 'kind' => 'tool_use', 'tool' => 'Bash']]);
seed('claude', 'c4', [['key' => 'k7', 'at' => 1500, 'text' => 'other text with zebra']]);
seed('claude', 'c5', [['key' => 'k8', 'at' => 2500, 'text' => 'zebra under task ten']]);

$long = str_repeat('filler ', 100);
seed('claude', 's1', [['key' => 's1', 'at' => 10, 'text' => $long . 'needlealpha ' . str_repeat('trailer ', 100)]]);
seed('claude', 's2', [['key' => 's2', 'at' => 10, 'text' => 'short needlebeta text']]);
seed('claude', 's3', [['key' => 's3', 'at' => 10, 'text' => 'needlegamma ' . str_repeat('tail ', 100)]]);
seed('claude', 's4', [['key' => 's4', 'at' => 10, 'text' => str_repeat('head ', 100) . 'needledelta']]);
seed('claude', 's5', [['key' => 's5', 'at' => 10, 'text' => "pre\x07fix\nneedleepsilon\tpost\x1b[31m"]]);
seed('claude', 's6', [['key' => 's6', 'at' => 10, 'text' => str_repeat('é', 150) . ' needlezeta ' . str_repeat('ü', 150)]]);
seed('claude', 's7', [['key' => 's7', 'at' => 10, 'text' => 'twoterm firstword ' . str_repeat('gap ', 200) . 'secondword end']]);
seed('claude', 'r1', [['key' => 'r1', 'at' => 10, 'text' => 'leakword key sk-ant-api03-ABCDEFGHIJKLMNOPQRSTUVWX and password=hunter2pass end']]);

seed('claude', 'l1', [['key' => 'l1', 'at' => 10, 'text' => 'quote "hello" here']]);
seed('claude', 'l2', [['key' => 'l2', 'at' => 10, 'text' => 'wild *star* card']]);
seed('claude', 'l4', [['key' => 'l4', 'at' => 10, 'text' => 'alpha or beta']]);
seed('claude', 'l4b', [['key' => 'l4b', 'at' => 10, 'text' => 'alpha beta']]);
seed('claude', 'l5', [['key' => 'l5', 'at' => 10, 'text' => 'alpha near beta']]);
seed('claude', 'l6', [['key' => 'l6', 'at' => 10, 'text' => '(paren) group']]);
seed('claude', 'l7', [['key' => 'l7', 'at' => 10, 'text' => 'col:val here']]);
seed('claude', 'l8', [['key' => 'l8', 'at' => 10, 'text' => 'minuspoint -negword here']]);
seed('claude', 'l8b', [['key' => 'l8b', 'at' => 10, 'text' => 'minuspoint other']]);
seed('claude', 'l9', [['key' => 'l9', 'at' => 10, 'text' => 'x a_b y']]);
seed('claude', 'l9b', [['key' => 'l9b', 'at' => 10, 'text' => 'x axb y']]);
seed('claude', 'l10', [['key' => 'l10', 'at' => 10, 'text' => 'up 100% now']]);
seed('claude', 'l10b', [['key' => 'l10b', 'at' => 10, 'text' => 'up 1000 now']]);

$bulk = [];
for ($i = 1; $i <= 25; $i++) {
    $bulk[] = ['key' => 'b' . $i, 'at' => 5000 + $i, 'text' => 'bulkword number ' . $i];
}
seed('claude', 'bulk', $bulk);

foreach (HistoryStore::db()->query('SELECT id, source_key FROM history_entries')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $KEYS[(int)$row['id']] = (string)$row['source_key'];
}
assert_equal(54, count($KEYS), 'seed: 54 history entries stored');

// --- Validation ----------------------------------------------------------------------------------------------------
echo "Validation\n";
assert_refused(srch([]), 'q', 'missing q');
assert_refused(srch(['q' => '']), 'q', 'empty q');
assert_refused(srch(['q' => " \t\n "]), 'q', 'blank q');
assert_refused(srch(['q' => 5]), 'q', 'integer q');
assert_refused(srch(['q' => ['zebra']]), 'q', 'array q');
assert_refused(srch(['q' => null]), 'q', 'null q');
assert_refused(srch(['q' => str_repeat('a', 201)]), 'q', '201-character q');
assert_equal(true, srch(['q' => str_repeat('a', 200)])['ok'] ?? null, 'a 200-character q is accepted');
assert_equal(true, srch(['q' => '  zebra  '])['ok'] ?? null, 'q is trimmed before the length check and use');
assert_equal(true, srch(['q' => str_repeat('a', 198) . ' '])['ok'] ?? null, 'padding is trimmed away');
foreach ([
    'agent' => ['agent', ['', 5, ['claude'], true]],
    'workdir' => ['workdir', ['', 5, ['/w/a']]],
    'task_id' => ['task_id', [0, -1, '10', 1.5, 'abc', true]],
    'since' => ['since', [-1, 'x', '100', 1.5]],
    'until' => ['until', [-1, 'x', '100', 1.5]],
    'limit' => ['limit', [0, 101, -5, '5', 1.5, 'many']],
] as [$key, $bad]) {
    foreach ($bad as $value) {
        assert_refused(srch(['q' => 'zebra', $key => $value]), $key, "{$key} = " . json_encode($value));
    }
}
foreach ([['since', 0], ['until', 0], ['limit', 1], ['limit', 100], ['task_id', 1]] as [$key, $value]) {
    assert_equal(true, srch(['q' => 'zebra', $key => $value])['ok'] ?? null, "{$key} = {$value} is the accepted edge");
}
$extra = srch(['q' => 'zebra', 'nonsense' => 'x', 'action' => 'history_search', 'from' => 'cc-x']);
assert_equal(true, $extra['ok'] ?? null, 'extra request keys are ignored');
assert_equal(labels(srch(['q' => 'zebra'])), labels($extra), '... and change nothing');

// --- Shape ---------------------------------------------------------------------------------------------------------
echo "Reply shape\n";
$all = srch(['q' => 'zebra']);
assert_equal(['matches', 'ok', 'truncated'], (static function () use ($all): array { $k = array_keys($all); sort($k); return $k; })(), 'a reply has exactly ok, matches and truncated');
assert_equal(true, $all['ok'] ?? null, 'ok is true');
assert_equal(false, $all['truncated'] ?? null, 'truncated is false when everything fits');
$expectedKeys = ['agent', 'archived', 'at', 'conversation_id', 'entry_id', 'kind', 'role', 'session_name', 'snippet', 'task_id', 'title', 'tool_name', 'workdir'];
foreach ($all['matches'] ?? [] as $m) {
    $k = array_keys($m);
    sort($k);
    assert_equal($expectedKeys, $k, 'a match has exactly the contract keys (entry ' . ($KEYS[$m['entry_id'] ?? 0] ?? '?') . ')');
}
$byKey = [];
foreach ($all['matches'] ?? [] as $m) {
    $byKey[$KEYS[$m['entry_id'] ?? 0] ?? '?'] = $m;
}
$k1 = $byKey['k1'] ?? [];
assert_equal(['claude', 'c1', 'user', 'text', null, 1000], [$k1['agent'] ?? '?', $k1['conversation_id'] ?? '?', $k1['role'] ?? '?', $k1['kind'] ?? '?', array_key_exists('tool_name', $k1) ? $k1['tool_name'] : '?', $k1['at'] ?? '?'], 'k1: agent, conversation, role, kind, tool_name and at');
assert_true(is_int($k1['entry_id'] ?? null) && is_int($k1['at'] ?? null) && is_string($k1['snippet'] ?? null), 'k1: entry_id and at are integers, snippet a string');
assert_equal(['assistant', 'tool_use', 'Bash'], [$byKey['k6']['role'] ?? '?', $byKey['k6']['kind'] ?? '?', $byKey['k6']['tool_name'] ?? '?'], 'k6: role, kind and tool_name come from the entry');
assert_equal(null, array_key_exists('at', $byKey['k3'] ?? []) ? $byKey['k3']['at'] : '?', 'k3: an entry with no time has at null');
assert_equal(['s-one', 'Alpha', '/w/a', 10, false], [$k1['session_name'] ?? '?', $k1['title'] ?? '?', $k1['workdir'] ?? '?', $k1['task_id'] ?? '?', $k1['archived'] ?? '?'], 'k1: ledger fields of the live row, archived false');
assert_equal(['s-two', 'Bravo', '/w/b', 11, true], [$byKey['k4']['session_name'] ?? '?', $byKey['k4']['title'] ?? '?', $byKey['k4']['workdir'] ?? '?', $byKey['k4']['task_id'] ?? '?', $byKey['k4']['archived'] ?? '?'], 'k4: ledger fields of the archived row, archived true');
assert_equal([null, null, null, null, false], [...array_map(static fn (string $key): mixed => array_key_exists($key, $byKey['k6'] ?? []) ? $byKey['k6'][$key] : '?', ['session_name', 'title', 'workdir', 'task_id']), $byKey['k6']['archived'] ?? '?'], 'k6: no ledger row gives null ledger fields and archived false');
assert_equal(null, array_key_exists('task_id', $byKey['k7'] ?? []) ? $byKey['k7']['task_id'] : '?', 'k7: a ledger row with no task gives task_id null');
assert_equal('Delta', $byKey['k7']['title'] ?? '?', 'k7: ... and its other ledger fields');

// --- Matching and order --------------------------------------------------------------------------------------------
echo "Matching and order\n";
$order = array_values(array_filter(labels($all), static fn (string $l): bool => $l !== 'k3'));
assert_equal(['k6', 'k5', 'k4', 'k8', 'k2', 'k7', 'k1'], $order, 'newest first by at, the same at newest id first');
assert_true(in_array('k3', labels($all), true), 'an entry with no time still matches an unfiltered search');
assert_equal(labels(srch(['q' => 'zebra'])), labels(srch(['q' => 'ZEBRA'])), 'matching is case-insensitive');
assert_equal(['k4', 'k2'], labels(srch(['q' => 'zebra giraffe'])), 'two terms: both must match, newest first');
assert_equal(['k4', 'k2'], labels(srch(['q' => 'giraffe zebra'])), 'term order does not matter');
assert_equal(['k4', 'k2'], labels(srch(['q' => "  zebra \t giraffe\n"])), 'any run of whitespace separates terms');
assert_equal([], labels(srch(['q' => 'zebra nonexistentword'])), 'a term nothing contains means no match');
$none = srch(['q' => 'nonexistentword']);
assert_equal([true, [], false], [$none['ok'] ?? null, $none['matches'] ?? null, $none['truncated'] ?? null], 'no match is ok with an empty list and truncated false');
assert_equal(['k4', 'k2'], labels(srch(['q' => 'zebra giraffe', 'agent' => 'claude'])), 'the terms are ANDed within one entry, not across a conversation');
assert_equal([], labels(srch(['q' => 'parade rollback'])), 'two terms in different entries of different conversations do not match');

// --- Literal terms -------------------------------------------------------------------------------------------------
echo "Literal terms\n";
assert_equal(['l1'], labels(srch(['q' => '"hello"'])), 'quotes around a term: ok, matches the text');
assert_equal(['l1'], labels(srch(['q' => '"hello'])), 'an unbalanced quote does not raise an error');
assert_equal(['l2'], labels(srch(['q' => '*star*'])), '* is literal: *star* finds the text');
assert_equal([], labels(srch(['q' => 'zeb*'])), '* is not a prefix wildcard');
assert_equal(['l4'], labels(srch(['q' => 'alpha OR beta'])), 'OR is a term, not a connective');
assert_equal(['l5'], labels(srch(['q' => 'alpha NEAR beta'])), 'NEAR is a term, not an operator');
assert_equal(['l6'], labels(srch(['q' => '(paren)'])), 'parentheses are literal');
assert_equal(['l7'], labels(srch(['q' => 'col:val'])), ': is literal, not a column filter');
assert_true(in_array('l8', labels(srch(['q' => 'minuspoint -negword'])), true), '- is literal, not NOT: the entry holding -negword is found');
foreach (['(', ')', '"', '""', 'AND', 'NOT', 'NEAR/2', 'a:b:c', '^', '+', '-', '*', '%', '_', "'", '\\', 'a"b', '"unterminated phrase'] as $hostile) {
    $reply = srch(['q' => $hostile]);
    assert_equal(true, $reply['ok'] ?? null, 'FTS syntax ' . json_encode($hostile) . ' never makes the search fail');
}
assert_equal(['l9'], labels(srch(['q' => 'a_b'])), '_ is not a single-character wildcard');
assert_equal(['l10'], labels(srch(['q' => '100%'])), '% is not a wildcard');

// --- Filters -------------------------------------------------------------------------------------------------------
echo "Filters\n";
$f = static fn (array $extra): array => labels(srch(['q' => 'zebra'] + $extra));
assert_equal(['k6'], $f(['agent' => 'codex']), 'agent codex');
assert_equal(['k5', 'k4', 'k8', 'k2', 'k7', 'k1', 'k3'], $f(['agent' => 'claude']), 'agent claude');
assert_equal([], $f(['agent' => 'opencode']), 'an agent with no history gives no match');
assert_equal(['k2', 'k7', 'k1', 'k3'], $f(['workdir' => '/w/a']), 'workdir is matched on the ledger row, exactly');
assert_equal([], $f(['workdir' => '/w']), 'a workdir prefix does not match');
assert_equal([], $f(['workdir' => '/w/A']), 'a workdir is case sensitive');
assert_equal(['k8', 'k2', 'k1', 'k3'], $f(['task_id' => 10]), 'task_id is matched on the ledger row');
assert_equal(['k5', 'k4'], $f(['task_id' => 11]), 'task_id 11');
assert_equal([], $f(['task_id' => 99]), 'a task with no conversation gives no match');
assert_true(!in_array('k6', $f(['task_id' => 10]), true) && !in_array('k6', $f(['workdir' => '/w/a']), true), 'a conversation with no ledger row never matches workdir or task_id');
assert_equal(['k6', 'k5', 'k4', 'k8', 'k2'], $f(['since' => 2000]), 'since is inclusive and drops entries with no time');
assert_equal(['k2', 'k7', 'k1'], $f(['until' => 2000]), 'until is inclusive and drops entries with no time');
assert_equal(['k6', 'k5', 'k4', 'k8', 'k2', 'k7', 'k1'], $f(['since' => 0]), 'since 0 drops only entries with no time');
assert_equal(['k5', 'k4'], $f(['since' => 3000, 'until' => 3000]), 'since equal to until keeps that second');
assert_equal(['k8', 'k2', 'k7'], $f(['since' => 1500, 'until' => 2500]), 'a window with both bounds inclusive');
assert_equal([], $f(['since' => 5000]), 'since after every entry gives none');
assert_equal(['k8', 'k2'], $f(['agent' => 'claude', 'since' => 2000, 'task_id' => 10]), 'agent, since and task combined');
assert_equal(['k2', 'k1', 'k3'], $f(['task_id' => 10, 'workdir' => '/w/a']), 'task and workdir combined');
assert_equal([], $f(['workdir' => '/w/a', 'agent' => 'codex']), 'workdir and a different agent combined');
assert_equal(['k4'], labels(srch(['q' => 'zebra giraffe', 'task_id' => 11])), 'terms and a filter combined');

// --- Limit and truncated -------------------------------------------------------------------------------------------
echo "Limit and truncated\n";
$d = srch(['q' => 'bulkword']);
assert_equal([20, true], [count($d['matches'] ?? []), $d['truncated'] ?? null], 'the default limit is 20 and says truncated');
assert_equal(['b25', 'b24', 'b23'], array_slice(labels($d), 0, 3), 'the kept matches are the newest');
assert_equal('b6', labels($d)[19] ?? null, '... down to the twentieth');
$l100 = srch(['q' => 'bulkword', 'limit' => 100]);
assert_equal([25, false], [count($l100['matches'] ?? []), $l100['truncated'] ?? null], 'limit 100 returns all 25, not truncated');
$l25 = srch(['q' => 'bulkword', 'limit' => 25]);
assert_equal([25, false], [count($l25['matches'] ?? []), $l25['truncated'] ?? null], 'exactly limit matches is not truncated');
$l24 = srch(['q' => 'bulkword', 'limit' => 24]);
assert_equal([24, true], [count($l24['matches'] ?? []), $l24['truncated'] ?? null], 'one more than limit is truncated');
$l1 = srch(['q' => 'bulkword', 'limit' => 1]);
assert_equal([['b25'], true], [labels($l1), $l1['truncated'] ?? null], 'limit 1 returns the newest and says truncated');
$few = srch(['q' => 'zebra', 'limit' => 3]);
assert_equal([['k6', 'k5', 'k4'], true], [labels($few), $few['truncated'] ?? null], 'limit 3 of 8 keeps the newest three');

// --- Snippet -------------------------------------------------------------------------------------------------------
echo "Snippet\n";
$mid = snippet_of('needlealpha');
assert_contains('needlealpha', $mid, 'a long text: the snippet holds the match');
assert_true(str_starts_with($mid, '...') && str_ends_with($mid, '...'), 'a long text: both cut sides are marked with ...');
assert_true(mb_strlen($mid) >= 150 && mb_strlen($mid) <= 230, 'a long text: about 200 characters (got ' . mb_strlen($mid) . ')');
assert_equal('short needlebeta text', snippet_of('needlebeta'), 'a short text comes back whole, without ...');
assert_equal('short needlebeta text', snippet_of('NEEDLEBETA'), 'a differently cased query keeps the stored case');
$head = snippet_of('needlegamma');
assert_true(str_starts_with($head, 'needlegamma') && str_ends_with($head, '...'), 'a match at the start: no leading ..., trailing ...');
$tail = snippet_of('needledelta');
assert_true(str_ends_with($tail, 'needledelta') && str_starts_with($tail, '...'), 'a match at the end: leading ..., no trailing ...');
$ctl = snippet_of('needleepsilon');
assert_equal(0, preg_match($CONTROLS, $ctl), 'control characters are gone from the snippet');
assert_contains('pre fix needleepsilon post', $ctl, 'a control character becomes a space');
$utf = snippet_of('needlezeta');
assert_true(mb_check_encoding($utf, 'UTF-8') && json_encode($utf) !== false, 'a snippet cut in multibyte text is valid UTF-8');
assert_contains('needlezeta', $utf, '... and holds the match');
$two = snippet_of('firstword secondword');
assert_true(str_contains($two, 'firstword') || str_contains($two, 'secondword'), 'terms far apart: the snippet is around one of them');
assert_true(mb_strlen($two) <= 230, 'terms far apart: still about 200 characters');

echo "Secrets never come back\n";
$leak = srch(['q' => 'leakword']);
assert_equal(['r1'], labels($leak), 'the entry is found');
$json = json_encode($leak);
assert_true(!str_contains($json, 'ABCDEFGHIJKLMNOPQRSTUVWX') && !str_contains($json, 'hunter2pass'), 'a token and a password stored unredacted are redacted in the reply');
$byWord = json_encode(srch(['q' => 'hunter2pass']));
assert_true(!str_contains($byWord, 'hunter2pass'), 'searching for the secret itself does not echo it');

// --- Read only -----------------------------------------------------------------------------------------------------
echo "Search never writes\n";
function db_state(): array
{
    $files = [getenv('HISTORY_SQLITE_FILE'), getenv('LEDGER_SQLITE_FILE')];
    foreach ($files as $f) {
        $pdo = new PDO('sqlite:' . $f);
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    }
    clearstatcache();
    $state = [];
    foreach ($files as $f) {
        foreach (['', '-wal'] as $suffix) {
            $state[basename($f) . $suffix] = is_file($f . $suffix) ? [filesize($f . $suffix), sha1_file($f . $suffix)] : null;
        }
    }
    $h = new PDO('sqlite:' . $files[0]);
    $l = new PDO('sqlite:' . $files[1]);
    $state['entries'] = (int)$h->query('SELECT COUNT(*) FROM history_entries')->fetchColumn();
    $state['cursors'] = (int)$h->query('SELECT COUNT(*) FROM history_cursors')->fetchColumn();
    $state['ledger'] = (int)$l->query('SELECT COUNT(*) FROM launch_ledger')->fetchColumn();

    return $state;
}

$before = db_state();
foreach ([['q' => 'zebra'], ['q' => 'zebra giraffe', 'workdir' => '/w/a', 'since' => 1], ['q' => 'nonexistentword'], ['q' => '"('], ['q' => 'bulkword', 'limit' => 100]] as $req) {
    srch($req);
}
assert_equal($before, db_state(), 'row counts and database file bytes (history and ledger, with -wal) are unchanged');

// --- No-FTS fallback -----------------------------------------------------------------------------------------------
echo "Without FTS5\n";
$cases = [
    ['q' => 'zebra'], ['q' => 'zebra giraffe'], ['q' => 'ZEBRA', 'agent' => 'claude'], ['q' => 'zebra', 'workdir' => '/w/a'], ['q' => 'zebra', 'task_id' => 10],
    ['q' => 'zebra', 'since' => 2000], ['q' => 'zebra', 'until' => 2000], ['q' => 'zebra', 'since' => 1500, 'until' => 2500], ['q' => 'zebra', 'limit' => 3],
    ['q' => 'bulkword'], ['q' => 'bulkword', 'limit' => 24], ['q' => 'nonexistentword'],
    ['q' => '"hello"'], ['q' => '"hello'], ['q' => '*star*'], ['q' => 'zeb*'], ['q' => 'alpha OR beta'], ['q' => 'alpha NEAR beta'], ['q' => '(paren)'], ['q' => 'col:val'],
    ['q' => 'minuspoint -negword'], ['q' => 'a_b'], ['q' => '100%'],
    ['q' => 'needlealpha'], ['q' => 'needlebeta'], ['q' => 'needlegamma'], ['q' => 'needledelta'], ['q' => 'needleepsilon'], ['q' => 'needlezeta'], ['q' => 'leakword'],
    ['q' => '"'], ['q' => '('], ['q' => '*'],
];
$withFts = array_map('srch', $cases);
$hadFts = (int)HistoryStore::db()->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'history_fts'")->fetchColumn();
assert_equal(1, $hadFts, 'setup: the FTS table exists before it is dropped');
foreach ($withFts as $i => $reply) {
    assert_equal(true, $reply['ok'] ?? null, 'with FTS case ' . json_encode($cases[$i]) . ' is ok');
}
$missing = new ReflectionProperty(HistoryStore::class, 'ftsMissing');
$missing->setValue(null, true);
$pdo = HistoryStore::db();
$pdo->exec('DROP TRIGGER IF EXISTS history_entries_fts_insert; DROP TRIGGER IF EXISTS history_entries_fts_delete; DROP TRIGGER IF EXISTS history_entries_fts_update; DROP TABLE IF EXISTS history_fts');
unset($pdo);
assert_equal(0, (int)HistoryStore::db()->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'history_fts'")->fetchColumn(), 'setup: the FTS table is gone and stays gone');
$withoutFts = array_map('srch', $cases);
foreach ($cases as $i => $req) {
    assert_equal($withFts[$i], $withoutFts[$i], 'the same reply without FTS for ' . json_encode($req));
}
$before = db_state();
srch(['q' => 'zebra']);
srch(['q' => 'zebra', 'workdir' => '/w/a']);
assert_equal($before, db_state(), 'without FTS a search writes nothing either (the index is not rebuilt)');
assert_equal(0, (int)HistoryStore::db()->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'history_fts'")->fetchColumn(), '... and no FTS table appeared');

// --- Routing -------------------------------------------------------------------------------------------------------
echo "dispatch_action routes history_search\n";
assert_equal(srch(['q' => 'zebra', 'agent' => 'codex']), attempt(static fn (): array => dispatch_action(['action' => 'history_search', 'q' => 'zebra', 'agent' => 'codex'])), 'history_search gives what HistorySearchService::search gives');
$refused = attempt(static fn (): array => dispatch_action(['action' => 'history_search', 'q' => '']));
assert_refused(is_array($refused) ? $refused : [], 'q', 'a refusal through dispatch_action');

test_exit();
