<?php

declare(strict_types=1);

/**
 * Step 18, the overrides and the dashboard side of the archive guard. Written from the Contract only.
 *
 * Intent per group:
 *  - CLI request: `sessioneer --kill TARGET --force-archive REASON` (also `--force-archive=REASON`) sends launch_kill
 *    with force_archive set to the reason, beside force only when --force is given; without the flag there is no
 *    force_archive key. Every --kill sends `from` = the CLI's own self (SESSIONEER_SELF, else CODEX_THREAD_ID), and no
 *    `from` key when neither is set.
 *  - CLI refusals: --force-archive with anything but --kill gives "--force-archive only applies to --kill"; a blank
 *    reason gives "--force-archive needs a reason of 1 to 200 characters"; both exit 1, print nothing on stdout and
 *    send nothing. A guard refusal from the host exits 1 and shows its message.
 *  - CLI text: --help documents --force-archive under --kill; `--ledger TARGET` prints
 *    "Archived over the guard: <reason>" when the row has a force_archive_reason, nothing otherwise.
 *  - Dashboard (UiController): POST /action kill and archive_idle forward force_archive only when it is a non-empty
 *    string (kill keeps force: true, archive_idle sends no force); a host refusal's needs_archive_confirm and message
 *    reach the page so the confirm prompt can open; cleanup appends " (kept unfinished: a, b)".
 *  - JS (static, ES5): the four archive buttons (ui.js kill and kill-search, ui-session-sheets.js kill, ui-session.js
 *    archive) handle needs_archive_confirm with window.prompt(message + '\n\nArchive anyway? Reason (kept on the
 *    ledger):', ''), send "Confirmed on the dashboard" for a blank answer and resend with force_archive.
 *  - Docs: docs/cli.md documents --force-archive; docs/state.md the two ledger columns.
 * Runs against a recording fake host agent (tests/lib/cli_flow.php) and a php -S server for the dashboard; nothing is
 * stopped, launched or written outside the temp directory.
 */

putenv('SESSIONEER_AGENT_SOCKET=' . sys_get_temp_dir() . '/sessioneer-test-archive-guard-cli-never.sock');

require __DIR__ . '/lib/cli_flow.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';

set_time_limit(180);

const GUARD_TAIL = 'archive anyway with --force-archive REASON or confirm on the dashboard';
const PROMPT_SUFFIX_RE = '/\\\\n\\\\nArchive anyway\? Reason \(kept on the ledger\):/';

$rig = new CliFlowRig('archive-guard-cli-' . getmypid());
$scratch = sys_get_temp_dir() . '/sessioneer-test-archive-guard-cli-' . getmypid();
@mkdir($scratch, 0700, true);
$server = null;

$guardRefusal = [
    'ok' => false, 'name' => 'claude-headless-1', 'needs_archive_confirm' => true,
    'archive_guard' => ['reason' => 'no_task', 'end_state' => null, 'task_id' => null, 'plan_id' => null, 'handoff_at' => null, 'last_turn_at' => null],
    'message' => 'Session claude-headless-1 is not finished: its last state is not recorded and it has no Dibs task to look for a handoff on; ' . GUARD_TAIL . '.',
];

try {
    // -----------------------------------------------------------------------------------------------------------------
    echo "CLI: --force-archive reaches the host with --kill\n";
    $rig->reply(['ok' => true, 'name' => 'claude-headless-1', 'message' => 'Session claude-headless-1 stopped; its conversation can be resumed']);
    foreach ([
        'separate argument' => [['--kill', 'claude-headless-1', '--force-archive', 'superseded by plan 12'], 'superseded by plan 12'],
        'equals form' => [['--kill', 'claude-headless-1', '--force-archive=superseded by plan 12'], 'superseded by plan 12'],
        'flag first' => [['--force-archive', 'unicode é ✓', '--kill', 'claude-headless-1'], 'unicode é ✓'],
    ] as $label => [$args, $reason]) {
        $rig->reset();
        [$code, , $err] = $rig->run($args);
        $req = $rig->requests()[0] ?? [];
        assert_equal(0, $code, "{$label}: exit 0 (stderr: {$err})");
        assert_equal(1, count($rig->requests()), "{$label}: one host call");
        assert_equal(['launch_kill', 'claude-headless-1', $reason], [$req['action'] ?? null, $req['target'] ?? null, $req['force_archive'] ?? null], "{$label}: launch_kill with force_archive set to the reason");
        assert_true(!array_key_exists('force', $req), "{$label}: no force key without --force");
    }
    $rig->reset();
    [$code] = $rig->run(['--kill', 'claude-headless-1', '--force', '--force-archive', 'stop it now']);
    $req = $rig->requests()[0] ?? [];
    assert_equal([0, true, 'stop it now'], [$code, $req['force'] ?? null, $req['force_archive'] ?? null], '--force and --force-archive together send both');
    $rig->reset();
    $rig->run(['--kill', 'claude-headless-1']);
    assert_true(!array_key_exists('force_archive', $rig->requests()[0] ?? ['force_archive' => 1]), 'without --force-archive the request has no force_archive key');
    $rig->reset();
    $rig->run(['--kill', 'claude-headless-1', '--force']);
    assert_true(!array_key_exists('force_archive', $rig->requests()[0] ?? ['force_archive' => 1]), '--force alone sends no force_archive');
    // R3: --kill names its caller so the host can refuse --force-archive from a tracked session.
    $rig->reset();
    $rig->run(['--kill', 'claude-headless-1', '--force-archive', 'r'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal('cc-self', $rig->requests()[0]['from'] ?? null, 'R3: --kill sends from = SESSIONEER_SELF');
    $rig->reset();
    $rig->run(['--kill', 'claude-headless-1'], ['SESSIONEER_SELF' => 'cc-self']);
    assert_equal('cc-self', $rig->requests()[0]['from'] ?? null, 'R3: --kill without --force-archive sends from too');
    $rig->reset();
    $rig->run(['--kill', 'claude-headless-1', '--force-archive', 'r'], ['SESSIONEER_SELF' => false]);
    $req = $rig->requests()[0] ?? null;
    assert_true(is_array($req) && !array_key_exists('from', $req), 'R3: with SESSIONEER_SELF unset the request has no from key');
    $rig->reset();
    $rig->run(['--kill', 'claude-headless-1', '--force-archive', 'r'], ['SESSIONEER_SELF' => false, 'CODEX_THREAD_ID' => 'thread-gk-codex-self']);
    assert_equal('thread-gk-codex-self', $rig->requests()[0]['from'] ?? null, 'R3: inside Codex --kill sends from = CODEX_THREAD_ID');

    echo "CLI: misplaced or blank --force-archive\n";
    foreach ([
        'a launch' => ['--workdir', '/tmp', '--force-archive', 'r', 'do the thing'],
        '--list' => ['--list', '--force-archive', 'r'],
        '--send' => ['--send', 'cc-1', 'hello', '--force-archive', 'r'],
        '--reap' => ['--reap', '--force-archive', 'r'],
        '--show' => ['--show', 'cc-1', '--force-archive', 'r'],
        '--resume' => ['--resume', 'conv-9', '--force-archive', 'r'],
    ] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "{$label} with --force-archive: exit 1");
        assert_contains('--force-archive only applies to --kill', $err, "{$label} with --force-archive: says why");
        assert_equal('', $out, "{$label} with --force-archive: nothing on stdout");
        assert_equal([], $rig->requests(), "{$label} with --force-archive: nothing sent");
    }
    foreach (['empty' => ['--kill', 'cc-1', '--force-archive', ''], 'spaces' => ['--kill', 'cc-1', '--force-archive', '   '], 'empty equals form' => ['--kill', 'cc-1', '--force-archive=']] as $label => $args) {
        $rig->reset();
        [$code, $out, $err] = $rig->run($args);
        assert_equal(1, $code, "blank reason ({$label}): exit 1");
        assert_contains('--force-archive needs a reason of 1 to 200 characters', $err, "blank reason ({$label}): says why");
        assert_equal('', $out, "blank reason ({$label}): nothing on stdout");
        assert_equal([], $rig->requests(), "blank reason ({$label}): nothing sent");
    }

    echo "CLI: a guard refusal\n";
    $rig->reply($guardRefusal);
    $rig->reset();
    [$code, $out, $err] = $rig->run(['--kill', 'claude-headless-1']);
    assert_equal(1, $code, 'guard refusal: exit 1');
    assert_contains(GUARD_TAIL, $out . $err, 'guard refusal: the host message is shown');

    echo "CLI: --help and --ledger\n";
    [$code, $out] = $rig->run(['--help']);
    assert_equal(0, $code, '--help: exit 0');
    $killAt = strpos($out, '--kill TARGET');
    $forceArchiveAt = strpos($out, '--force-archive');
    assert_true($forceArchiveAt !== false, '--help: lists --force-archive');
    assert_true($killAt !== false && $forceArchiveAt !== false && $forceArchiveAt > $killAt, '--help: --force-archive is documented under --kill');

    $row = ['agent' => 'claude', 'conversation_id' => 'conv-1', 'session_name' => 'claude-headless-1', 'workdir' => '/w/a', 'task_id' => null, 'launcher' => 'cli', 'launcher_id' => null,
        'first_seen_at' => 1000, 'last_seen_at' => 2000, 'archived_at' => 2000, 'end_reason' => 'killed', 'end_state' => null, 'tags' => [], 'previous_conversation_id' => null, 'no_task_reason' => null];
    $rig->reply(['ok' => true, 'row' => $row + ['force_archive_reason' => 'superseded by plan 12', 'force_archived_at' => 2000], 'events' => []]);
    [$code, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_equal(0, $code, '--ledger TARGET with a forced archive: exit 0');
    assert_true(preg_match('/^Archived over the guard: superseded by plan 12$/m', $out) === 1, '--ledger TARGET: an `Archived over the guard: <reason>` line');
    $rig->reply(['ok' => true, 'row' => $row + ['force_archive_reason' => null, 'force_archived_at' => null], 'events' => []]);
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_true(!str_contains($out, 'Archived over the guard'), '--ledger TARGET with a null reason: no such line');
    $rig->reply(['ok' => true, 'row' => $row, 'events' => []]);
    [, $out] = $rig->run(['--ledger', 'conv-1']);
    assert_true(!str_contains($out, 'Archived over the guard'), '--ledger TARGET without the key: no such line');

    // -----------------------------------------------------------------------------------------------------------------
    echo "Dashboard: UiController forwards force_archive\n";
    $port = test_free_port();
    $server = proc_open(
        ['php', '-d', 'session.save_path=' . $scratch, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $scratch . '/server.log', 'a']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $rig->socket])
    );
    $deadline = microtime(true) + 3.0;
    do {
        $c = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if (is_resource($c)) {
            fclose($c);
            break;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    $base = "http://127.0.0.1:{$port}";
    $jar = $scratch . '/cookies';
    $rig->reply(['ok' => true, 'sessions' => []]);
    $dashboard = curl_request('GET', $base . '/', [], $jar)['body'];
    $csrf = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $dashboard, $m) === 1 ? $m[1] : '';
    assert_true($csrf !== '', 'fixture: CSRF token read from the dashboard');
    $post = static function (array $fields) use ($base, $jar, $rig, $csrf): array {
        $rig->reset();
        $r = curl_request('POST', $base . '/action', ['--data-raw', http_build_query($fields + ['csrf_token' => $csrf])], $jar);

        return ['status' => $r['status'], 'json' => json_decode($r['body'], true), 'sent' => array_values(array_filter($rig->requests(), static fn (array $q): bool => ($q['action'] ?? null) === 'launch_kill'))];
    };

    $rig->reply(['ok' => true, 'name' => 'cc-x', 'message' => 'Session cc-x stopped']);
    $r = $post(['action' => 'kill', 'session' => 'cc-x', 'force_archive' => 'superseded by plan 12']);
    $sent = $r['sent'][0] ?? [];
    assert_equal(['cc-x', true, 'superseded by plan 12'], [$sent['target'] ?? null, $sent['force'] ?? null, $sent['force_archive'] ?? null], 'kill: launch_kill keeps force and carries force_archive');
    $r = $post(['action' => 'kill', 'session' => 'cc-x']);
    assert_true(!array_key_exists('force_archive', $r['sent'][0] ?? ['force_archive' => 1]), 'kill without force_archive: no key');
    $r = $post(['action' => 'kill', 'session' => 'cc-x', 'force_archive' => '']);
    assert_true(!array_key_exists('force_archive', $r['sent'][0] ?? ['force_archive' => 1]), 'kill with an empty force_archive: no key');
    $r = $post(['action' => 'archive_idle', 'session' => 'cc-x', 'force_archive' => 'Confirmed on the dashboard']);
    $sent = $r['sent'][0] ?? [];
    assert_equal(['cc-x', 'Confirmed on the dashboard'], [$sent['target'] ?? null, $sent['force_archive'] ?? null], 'archive_idle: launch_kill carries force_archive');
    assert_true(!array_key_exists('force', $sent), 'archive_idle: still no force');
    $r = $post(['action' => 'archive_idle', 'session' => 'cc-x']);
    assert_true(!array_key_exists('force_archive', $r['sent'][0] ?? ['force_archive' => 1]), 'archive_idle without force_archive: no key');

    echo "Dashboard: a guard refusal reaches the page\n";
    $rig->reply($guardRefusal);
    foreach (['kill', 'archive_idle'] as $action) {
        $r = $post(['action' => $action, 'session' => 'claude-headless-1']);
        assert_equal(200, $r['status'], "{$action} refused: HTTP 200");
        assert_equal(false, $r['json']['ok'] ?? null, "{$action} refused: ok false");
        assert_equal(true, $r['json']['needs_archive_confirm'] ?? null, "{$action} refused: needs_archive_confirm reaches the page");
        assert_equal($guardRefusal['message'], $r['json']['message'] ?? null, "{$action} refused: the guard message reaches the page");
    }
    $rig->reply(['ok' => false, 'name' => 'cc-x', 'message' => 'Session cc-x is working; stopping it would drop that work (use --force)']);
    $r = $post(['action' => 'archive_idle', 'session' => 'cc-x']);
    assert_true(empty($r['json']['needs_archive_confirm']), 'an ordinary refusal carries no needs_archive_confirm');

    echo "Dashboard: cleanup lists kept unfinished sessions\n";
    $rig->reply(['ok' => true, 'killed' => ['cc-old'], 'failed' => [], 'kept' => [], 'unfinished' => ['cc-a', 'cc-b']]);
    $r = $post(['action' => 'cleanup']);
    assert_contains(' (kept unfinished: cc-a, cc-b)', (string)($r['json']['message'] ?? ''), 'cleanup: the message appends the unfinished sessions');
    assert_contains('cc-old', (string)($r['json']['message'] ?? ''), 'cleanup: and still names the killed ones');
    $rig->reply(['ok' => true, 'killed' => ['cc-old'], 'failed' => [], 'kept' => [], 'unfinished' => []]);
    $r = $post(['action' => 'cleanup']);
    assert_true(!str_contains((string)($r['json']['message'] ?? ''), 'kept unfinished'), 'cleanup: nothing appended when none were kept');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $rig->stop();
    exec('rm -rf ' . escapeshellarg($scratch));
}

// ---------------------------------------------------------------------------------------------------------------------
echo "JS: the archive buttons confirm and resend (static, ES5)\n";
$public = dirname(__DIR__) . '/public/js';
$code = static function (string $file) use ($public): string {
    $lines = explode("\n", (string)file_get_contents($public . '/' . $file));

    return implode("\n", array_filter($lines, static fn (string $l): bool => !preg_match('#^\s*(//|/\*|\*)#', $l)));
};
foreach (['ui.js' => 'kill and kill-search', 'ui-session-sheets.js' => 'kill', 'ui-session.js' => 'archive'] as $file => $buttons) {
    $js = $code($file);
    assert_contains('needs_archive_confirm', $js, "{$file} ({$buttons}): reads needs_archive_confirm");
    assert_true(str_contains($js, 'window.prompt(') && preg_match(PROMPT_SUFFIX_RE, $js) === 1, "{$file} ({$buttons}): asks with window.prompt and the 'Archive anyway? Reason (kept on the ledger):' line");
    assert_true(preg_match("/['\"]Confirmed on the dashboard['\"]/", $js) === 1, "{$file} ({$buttons}): a blank answer sends 'Confirmed on the dashboard'");
    assert_true(preg_match('/\bforce_archive\b/', $js) === 1, "{$file} ({$buttons}): resends with force_archive");
    assert_true(preg_match('/(^|[^\w.])(const|let)\s/m', $js) === 0, "{$file}: no const or let");
    assert_true(!str_contains($js, '=>'), "{$file}: no arrow functions");
    assert_true(!str_contains($js, '`'), "{$file}: no template literals");
}
$sessionJs = $code('ui-session.js');
assert_true(preg_match("/archive_idle/", $sessionJs) === 1 && substr_count($sessionJs, 'archive_idle') >= 1, 'ui-session.js: the archive button still posts archive_idle');
$uiJs = $code('ui.js');
assert_true(str_contains($uiJs, 'kill-search') && preg_match("/action:\s*'kill'/", $uiJs) === 1, 'ui.js: both kill buttons still post kill');

echo "Docs\n";
$docs = dirname(__DIR__) . '/docs';
assert_contains('--force-archive', (string)@file_get_contents($docs . '/cli.md'), 'docs/cli.md documents --force-archive');
$state = (string)@file_get_contents($docs . '/state.md');
assert_true(str_contains($state, 'force_archive_reason') && str_contains($state, 'force_archived_at'), 'docs/state.md documents force_archive_reason and force_archived_at');

test_exit();
