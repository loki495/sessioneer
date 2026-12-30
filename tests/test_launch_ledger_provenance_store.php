<?php

declare(strict_types=1);

/**
 * Launcher provenance in the stores (ledger step 3): the `launcher` and
 * `launcher_id` columns of a sidecar and of the launch ledger row.
 *
 * Intent per group:
 *  - Sidecar columns: a fresh sidecar reports both as null; SidecarStore::set_launcher()
 *    sets them only while launcher is still NULL (first wins, id included); a rewrite
 *    with write_sidecar() never clears them; an unknown session is a silent no-op.
 *  - Ledger mirror: set_launcher() copies both columns to the conversation's ledger
 *    row; a later session on the same conversation (a resume) keeps its own sidecar
 *    value but never rewrites the ledger row; a sidecar with no conversation id yet
 *    mirrors its launcher once the conversation is bound.
 *  - Ledger upsert: launcher and launcher_id are first-wins, every other field stays
 *    last-wins and a null never clears.
 *  - Failure: an unusable ledger file never makes set_launcher() throw and never
 *    loses the sidecar's own value.
 *
 * Isolated sidecar and ledger databases under a temp root; no process, model or network.
 */

require __DIR__ . '/lib/session_state.php';

use HostAgent\Stores\LaunchLedgerStore;
use HostAgent\Stores\SidecarStore;

$root = state_env('provenance-store');
putenv('SESSIONEER_DEBUG');

/** @param array<string, mixed> $over */
function seed(string $name, ?string $conv, array $over = []): void
{
    SidecarStore::write_sidecar($name, $over + [
        'workdir' => '/w/' . $name,
        'spawned_at' => time(),
        'agent_session_id' => $conv,
        'spawned_by_app' => true,
        'agent' => 'claude',
        'runtime' => 'headless',
    ]);
}

/** The value of a key, or '<missing>' when the key is absent (a null value is not absent). */
function field(array $row, string $key): mixed
{
    return array_key_exists($key, $row) ? $row[$key] : '<missing>';
}

function launcher_of(string $name): array
{
    $row = SidecarStore::read_sidecar($name);

    return $row === null ? ['<no sidecar>', '<no sidecar>'] : [field($row, 'launcher'), field($row, 'launcher_id')];
}

function ledger_pair(string $conv): array
{
    $row = LaunchLedgerStore::read('claude', $conv);

    return $row === null ? ['<no row>', '<no row>'] : [field($row, 'launcher'), field($row, 'launcher_id')];
}

echo "Sidecar columns\n";
seed('s-fresh', 'conv-fresh');
assert_equal([null, null], launcher_of('s-fresh'), 'a fresh sidecar reports launcher and launcher_id as null');
SidecarStore::set_launcher('s-fresh', 'cli', null);
assert_equal(['cli', null], launcher_of('s-fresh'), 'set_launcher records the kind with a null id');
SidecarStore::set_launcher('s-fresh', 'session', 'conv-parent');
assert_equal(['cli', null], launcher_of('s-fresh'), 'a second set_launcher changes neither column: the first launcher wins, id included');
seed('s-id', 'conv-id');
SidecarStore::set_launcher('s-id', 'mcp', 'abcd1234');
assert_equal(['mcp', 'abcd1234'], launcher_of('s-id'), 'a kind and an id are recorded together');
SidecarStore::set_launcher('s-id', 'cli', null);
SidecarStore::set_launcher('s-id', 'dashboard', 'other');
assert_equal(['mcp', 'abcd1234'], launcher_of('s-id'), 'later calls with a different kind or id change nothing');
foreach (['cli', 'session', 'mcp', 'dashboard', 'quick prompt', 'adopt', 'resume packet', 'rotation'] as $i => $kind) {
    seed("s-kind-{$i}", "conv-kind-{$i}");
    SidecarStore::set_launcher("s-kind-{$i}", $kind, $kind === 'cli' ? null : 'id.' . $i . ':x-y');
    assert_equal([$kind, $kind === 'cli' ? null : 'id.' . $i . ':x-y'], launcher_of("s-kind-{$i}"), "the kind '{$kind}' round-trips through the sidecar");
}

echo "A rewrite of the sidecar keeps the launcher\n";
seed('s-id', 'conv-id', ['title' => 'renamed', 'workdir' => '/w/moved']);
assert_equal(['mcp', 'abcd1234'], launcher_of('s-id'), 'write_sidecar with new fields does not clear the launcher');
assert_equal('renamed', SidecarStore::read_sidecar('s-id')['title'] ?? null, 'while its other fields were rewritten');
SidecarStore::write_sidecar('s-id', ['workdir' => '/w/bare', 'spawned_at' => time()]);
assert_equal(['mcp', 'abcd1234'], launcher_of('s-id'), 'nor does a minimal write_sidecar');

echo "An unknown session is a no-op\n";
$before = count(LaunchLedgerStore::list([], 1000));
$threw = false;
try {
    SidecarStore::set_launcher('no-such-session', 'cli', null);
} catch (\Throwable) {
    $threw = true;
}
assert_equal(false, $threw, 'set_launcher on an unknown session does not throw');
assert_equal(null, SidecarStore::read_sidecar('no-such-session'), 'and creates no sidecar');
assert_equal($before, count(LaunchLedgerStore::list([], 1000)), 'and no ledger row');

echo "Ledger mirror\n";
seed('s-led', 'conv-led');
assert_equal([null, null], ledger_pair('conv-led'), 'the ledger row the sidecar write made has no launcher yet');
SidecarStore::set_launcher('s-led', 'adopt', 'plan-800');
assert_equal(['adopt', 'plan-800'], ledger_pair('conv-led'), 'set_launcher mirrors both columns into the conversation\'s ledger row');
seed('s-led-2', 'conv-led');
SidecarStore::set_launcher('s-led-2', 'dashboard', null);
assert_equal(['dashboard', null], launcher_of('s-led-2'), 'a second session on the conversation keeps its own sidecar value');
assert_equal(['adopt', 'plan-800'], ledger_pair('conv-led'), 'but the ledger row keeps the first launcher');
assert_equal(1, count(LaunchLedgerStore::find('conv-led')), 'one row per conversation');

echo "A sidecar bound to its conversation later\n";
seed('s-late', null);
SidecarStore::set_launcher('s-late', 'rotation', null);
assert_equal(['rotation', null], launcher_of('s-late'), 'the sidecar records the launcher with no conversation id');
assert_equal(['<no row>', '<no row>'], ledger_pair('conv-late'), 'no ledger row exists yet');
seed('s-late', 'conv-late');
assert_equal(['rotation', null], ledger_pair('conv-late'), 'binding the conversation mirrors the launcher into the new ledger row');
assert_equal(['rotation', null], launcher_of('s-late'), 'and the sidecar keeps it');

echo "Ledger upsert\n";
LaunchLedgerStore::upsert('claude', 'conv-up', ['launcher' => 'cli', 'launcher_id' => 'first', 'model' => 'a', 'workdir' => '/w/a']);
LaunchLedgerStore::upsert('claude', 'conv-up', ['launcher' => 'mcp', 'launcher_id' => 'second', 'model' => 'b']);
assert_equal(['cli', 'first'], ledger_pair('conv-up'), 'launcher and launcher_id are first-wins');
assert_equal('b', LaunchLedgerStore::read('claude', 'conv-up')['model'] ?? null, 'other fields stay last-wins');
LaunchLedgerStore::upsert('claude', 'conv-up', ['launcher' => null, 'launcher_id' => null, 'model' => null]);
assert_equal(['cli', 'first'], ledger_pair('conv-up'), 'a null never clears the launcher');
assert_equal('b', LaunchLedgerStore::read('claude', 'conv-up')['model'] ?? null, 'nor another field');
assert_equal('/w/a', LaunchLedgerStore::read('claude', 'conv-up')['workdir'] ?? null, 'a field a later upsert omits is kept');
LaunchLedgerStore::upsert('claude', 'conv-pair', ['launcher' => 'cli', 'launcher_id' => null]);
LaunchLedgerStore::upsert('claude', 'conv-pair', ['launcher' => 'adopt', 'launcher_id' => 'plan-9']);
assert_equal(['cli', null], ledger_pair('conv-pair'), 'the pair is first-wins as a whole: a first launcher with no id is not given a later launcher\'s id');
LaunchLedgerStore::upsert('codex', 'conv-up', ['launcher' => 'adopt']);
assert_equal(['cli', 'first'], ledger_pair('conv-up'), 'a row of another agent on the same conversation id is separate');
assert_equal('adopt', LaunchLedgerStore::read('codex', 'conv-up')['launcher'] ?? null, 'with its own launcher');

echo "A broken ledger never fails set_launcher\n";
$good = (string)getenv('LEDGER_SQLITE_FILE');
file_put_contents($root . '/not-a-dir', 'x');
putenv('LEDGER_SQLITE_FILE=' . $root . '/not-a-dir/ledger.sqlite');
seed('s-broken', 'conv-broken');
$threw = null;
try {
    SidecarStore::set_launcher('s-broken', 'cli', null);
} catch (\Throwable $e) {
    $threw = $e::class . ': ' . $e->getMessage();
}
assert_equal(null, $threw, 'set_launcher does not throw when the ledger cannot be opened');
assert_equal(['cli', null], launcher_of('s-broken'), 'and the sidecar still has the launcher');
putenv('LEDGER_SQLITE_FILE=' . $good);

test_exit();
