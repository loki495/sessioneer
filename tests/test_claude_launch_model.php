<?php

declare(strict_types=1);

/**
 * The model a Claude session is launched with: a family selector or a full model
 * id reaches the process, anything else is refused instead of silently dropped,
 * and the model is kept when the process is respawned or the conversation is
 * resumed. Served by a REAL ClaudeHeadlessManager driving the scripted
 * tests/fixtures/fake_claude_stream; never spawns the real `claude`.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/claude_headless.php';

$root = sys_get_temp_dir() . '/sessioneer-test-claude-launch-model-' . getmypid();
@mkdir($root . '/home/.claude/projects', 0700, true);
@mkdir($root . '/work', 0700, true);

$realTmuxSocket = \HostAgent\Services\Config::tmux_socket();
$realSidecarDir = \HostAgent\Services\Config::sidecar_dir();

foreach ([
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'CLAUDE_BIN' => __DIR__ . '/fixtures/fake_claude',
    'CACHE_DIR' => $root . '/cache',
    'SIDECAR_DIR' => $root . '/sidecars',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
] as $key => $value) {
    putenv("{$key}={$value}");
}

if (\HostAgent\Services\Config::tmux_socket() === $realTmuxSocket || \HostAgent\Services\Config::sidecar_dir() === $realSidecarDir) {
    fwrite(STDERR, "REFUSING TO RUN: configuration resolves to the real host.\n");
    exit(1);
}

@mkdir((string)getenv('SIDECAR_DIR'), 0700, true);
@mkdir((string)getenv('CACHE_DIR'), 0700, true);
@mkdir(dirname((string)getenv('TMUX_SOCKET')), 0700, true);
putenv('HOME_ROOT=' . $root . '/home');
putenv('CLAUDE_HEADLESS_SOCKET=' . $root . '/mgr.sock');

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Agents\ClaudeCodeAdapter;
use HostAgent\Services\SelectableModel;
use HostAgent\Services\TranscriptService;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

/** @var array<int, array{proc: resource, sock: string, log: string, fake: string}> $managers */
$managers = [];

/** @var array<int, string> $made */
$made = [];

register_shutdown_function(static function () use (&$managers, &$made, $root): void {
    foreach ($managers as $m) {
        if (is_resource($m['proc'])) {
            @proc_terminate($m['proc'], SIGTERM);
            usleep(300000);
            @proc_terminate($m['proc'], SIGKILL);
            @proc_close($m['proc']);
        }
    }

    foreach ($made as $name) {
        SidecarStore::delete_sidecar($name);
        SessionStatusStore::delete_status($name);
    }

    exec('rm -rf ' . escapeshellarg($root));
});

/** @param array<string, mixed> $request @return array<string, mixed> */
function launch(array $request): array
{
    return dispatch_action(['action' => 'launch'] + $request);
}

$m = start_manager($root, 'mgr', ['CLAUDE_HEADLESS_MAX_CHILDREN' => '20']);

$spawns = static fn (): array => array_values(array_filter(fake_log($m), static fn (array $r): bool => isset($r['argv'])));
/** The --model value of the newest process start, null when it got none. */
$lastModel = static function () use ($spawns): ?string {
    $all = $spawns();
    $argv = $all === [] ? [] : $all[count($all) - 1]['argv'];
    $at = array_search('--model', $argv, true);

    return $at === false ? null : ($argv[$at + 1] ?? null);
};
$workdir = static function (string $name) use ($root): string {
    $dir = $root . '/work/' . $name;
    @mkdir($dir, 0700, true);

    return $dir;
};
/** Starts a session and waits for its first answer. @return array{name: string, id: string} */
$start = static function (string $words, array $extra) use ($m, &$made, $workdir): array {
    $new = launch(['prompt' => $words, 'workdir' => $workdir($words)] + $extra);
    assert_true(($new['ok'] ?? false) === true, "'{$words}' launches" . (($new['ok'] ?? false) === true ? '' : ' - got ' . json_encode($new)));
    $name = (string)($new['name'] ?? '');
    $made[] = $name;
    assert_true((bool)wait_until(static fn (): bool => has_result($m, "echo: {$words}") && status_is($name, 'idle')), "'{$words}' is answered");

    return ['name' => $name, 'id' => (string)(SidecarStore::read_sidecar($name)['agent_session_id'] ?? '')];
};

echo "Accepted values\n";
foreach (['sonnet', 'opus', 'haiku', 'fable', 'opus[1m]', 'claude-opus-5-5', 'claude-sonnet-5', 'claude-haiku-4-5-20251001', 'claude-opus-5-5[1m]'] as $value) {
    assert_true(SelectableModel::is_launch_value($value), "'{$value}' is a launch value");
    $argv = (new ClaudeCodeAdapter())->build_headless_argv(['model' => $value])['argv'];
    assert_equal($value, $argv[(int)array_search('--model', $argv, true) + 1] ?? null, "'{$value}' is passed to the CLI unchanged");
}
foreach (['default', '', 'not-a-real-model', 'opus-5', 'claude-opus', 'claude-gpt-5', '<synthetic>', 'claude-opus-5-5 --x', "claude-opus-5-5\n", '--claude-opus-5', 'default[1m]'] as $value) {
    assert_true(!SelectableModel::is_launch_value($value), json_encode($value) . ' is not a launch value');
}

echo "Refusals\n";
foreach (['opus-5', 'claude-opus', 'gpt-6', 'Opus'] as $i => $bad) {
    $refused = launch(['prompt' => 'hi', 'workdir' => $workdir("bad-{$i}"), 'model' => $bad]);
    assert_equal(false, $refused['ok'] ?? null, "--model {$bad} is refused");
    assert_contains("'{$bad}' is not a Claude model", (string)($refused['message'] ?? ''), "--model {$bad}: the reason names the value");
}
assert_equal([], SidecarStore::list_runtime_sidecars('headless'), 'no refused launch left a session behind');
assert_equal([], $spawns(), 'and none started a process');

echo "Full id, dormant respawn\n";
$full = $start('full id words', ['model' => 'claude-opus-5-5']);
assert_equal('claude-opus-5-5', $lastModel(), 'the process is started with the full id');
assert_equal('claude-opus-5-5', SidecarStore::read_sidecar($full['name'])['model'] ?? null, 'the sidecar remembers it');
$count = count($spawns());
assert_true((call($m, 'sessioneer/stop', ['session' => $full['name']])['ok'] ?? false) === true, 'the process is stopped');
$sent = launch(['agent_session_id' => $full['id'], 'prompt' => 'full id again']);
assert_equal(true, $sent['prompt_sent'] ?? null, 'a message to the dormant session is delivered');
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: full id again')), 'and answered');
assert_equal($count + 1, count($spawns()), 'by a new process');
assert_equal('claude-opus-5-5', $lastModel(), 'started with the same model');

echo "Tracked conversation with another model\n";
$other = launch(['agent_session_id' => $full['id'], 'prompt' => 'x', 'model' => 'haiku']);
assert_equal(false, $other['ok'] ?? null, 'a different --model on a tracked session is refused');
assert_contains('claude-opus-5-5', (string)($other['message'] ?? ''), 'naming the model it has');
$same = launch(['agent_session_id' => $full['id'], 'prompt' => 'same model words', 'model' => 'claude-opus-5-5']);
assert_equal(true, $same['prompt_sent'] ?? null, 'the same --model is accepted');
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: same model words') && status_is($full['name'], 'idle')), 'and answered');

echo "Live model change is kept\n";
assert_true((call($m, 'sessioneer/setModel', ['session' => $full['name'], 'model' => 'sonnet'])['ok'] ?? false) === true, 'the model is changed');
assert_equal('sonnet', SidecarStore::read_sidecar($full['name'])['model'] ?? null, 'the sidecar remembers the new one');
call($m, 'sessioneer/stop', ['session' => $full['name']]);
launch(['agent_session_id' => $full['id'], 'prompt' => 'after change']);
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: after change')), 'a message respawns it');
assert_equal('sonnet', $lastModel(), 'with the changed model');

echo "No model asked for\n";
$plain = $start('plain words', []);
assert_equal(null, $lastModel(), 'a launch without a model passes none');
assert_equal(null, SidecarStore::read_sidecar($plain['name'])['model'] ?? null, 'and stores none');
$defaulted = $start('default words', ['model' => 'default']);
assert_equal(null, $lastModel(), '"default" passes none');
assert_equal(null, SidecarStore::read_sidecar($defaulted['name'])['model'] ?? null, 'and stores none');

echo "Resume of an archived conversation\n";
$projects = static function (string $dir, string $id, array $models) use ($root): void {
    $path = $root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $dir);
    @mkdir($path, 0700, true);
    $lines = [json_encode(['type' => 'user', 'cwd' => $dir, 'message' => ['role' => 'user', 'content' => 'hi']])];

    foreach ($models as [$model, $sidechain]) {
        $lines[] = json_encode(['type' => 'assistant', 'isSidechain' => $sidechain, 'message' => ['model' => $model, 'content' => []]]);
    }

    file_put_contents("{$path}/{$id}.jsonl", implode("\n", $lines) . "\n");
};
$resume = static function (string $dir, string $id, string $words, array $extra = []) use ($m, &$made): array {
    $reply = launch(['agent_session_id' => $id, 'workdir' => $dir, 'prompt' => $words] + $extra);

    if (is_string($reply['name'] ?? null)) {
        $made[] = $reply['name'];
        wait_until(static fn (): bool => has_result($m, "echo: {$words}"));
    }

    return $reply;
};

// A quota stop ends a transcript with a "<synthetic>" assistant message; a subagent has its own model.
$dir = $workdir('archived');
$id = '11111111-aaaa-4aaa-8aaa-111111111111';
$projects($dir, $id, [['claude-sonnet-5', false], ['claude-opus-5-5', false], ['claude-haiku-4-5', true], ['<synthetic>', false]]);
assert_equal('claude-opus-5-5', TranscriptService::find_resume_model($root . '/home/.claude/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $dir) . "/{$id}.jsonl"), 'the resume model is the last real main-chain one');
$resumed = $resume($dir, $id, 'resumed words');
assert_equal('resumed', $resumed['action'] ?? null, 'the conversation is resumed');
assert_equal('claude-opus-5-5', $lastModel(), 'on the model it last ran');
assert_equal('claude-opus-5-5', SidecarStore::read_sidecar((string)($resumed['name'] ?? ''))['model'] ?? null, 'and remembers it');

$dir = $workdir('archived-override');
$id = '22222222-aaaa-4aaa-8aaa-222222222222';
$projects($dir, $id, [['claude-opus-5-5', false]]);
$resume($dir, $id, 'override words', ['model' => 'haiku']);
assert_equal('haiku', $lastModel(), '--model on a resume wins over the transcript');

$dir = $workdir('archived-empty');
$id = '33333333-aaaa-4aaa-8aaa-333333333333';
$projects($dir, $id, []);
$resume($dir, $id, 'empty words');
assert_equal(null, $lastModel(), 'a conversation with no answer yet passes no model');

$dir = $workdir('archived-bad');
$id = '44444444-aaaa-4aaa-8aaa-444444444444';
$projects($dir, $id, [['claude-opus-5-5', false]]);
$before = count($spawns());
$refused = $resume($dir, $id, 'bad words', ['model' => 'opus-5']);
assert_equal(false, $refused['ok'] ?? null, 'a bad --model on a resume is refused');
assert_equal($before, count($spawns()), 'before any process starts');

echo "A dormant session stored before models were remembered\n";
$dir = $workdir('legacy');
$id = '55555555-aaaa-4aaa-8aaa-555555555555';
$projects($dir, $id, [['claude-opus-5-5', false]]);
$legacy = 'claude-headless-test-legacy-' . getmypid();
$made[] = make_legacy($legacy, $dir, $id);
$sent = launch(['agent_session_id' => $id, 'prompt' => 'legacy words']);
assert_equal($legacy, $sent['name'] ?? null, 'the tracked session takes the message - got ' . json_encode($sent['message'] ?? null));
assert_true((bool)wait_until(static fn (): bool => has_result($m, 'echo: legacy words')), 'a message respawns it');
assert_equal('claude-opus-5-5', $lastModel(), 'on the model its transcript last ran');

function make_legacy(string $name, string $workdir, string $id): string
{
    SidecarStore::write_sidecar($name, [
        'workdir' => $workdir, 'spawned_at' => time(), 'agent_session_id' => $id,
        'spawned_by_app' => true, 'agent' => 'claude', 'runtime' => 'headless', 'title' => null, 'profile' => null,
    ]);

    return $name;
}

test_exit();
