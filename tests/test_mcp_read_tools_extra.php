<?php

declare(strict_types=1);

/**
 * MCP read tools added by contract amendment 4, section A, host half: list_ai_docs, get_ai_doc,
 * get_cli_usage, get_usage, get_next, list_wakes, list_dropped and list_peers through the real
 * `mcp_read` action. Intent notes:
 *  - AI docs: the root is MCP_AI_DOCS_ROOT, a SUBDIRECTORY of a fixture git repo. Only files that
 *    `git ls-files -s` lists with mode 100644/100755, whose realpath stays inside the root, that are
 *    regular files of at most 262144 bytes, are listed (sorted, relative to the root, with bytes) or
 *    readable. Untracked, ignored, tracked symlinks (even pointing inside), gitlinks, files reached
 *    through a symlinked directory leaving the root, deleted files and oversized files never are.
 *    Encoding is not a listing filter: a tracked non-UTF-8 file is listed, and get_ai_doc on it
 *    gives exactly "<path> is not a text file" (designer ruling on deny 3).
 *    An unset root, a non-directory or a directory outside any work tree is "not configured". Bad
 *    paths (`..`, `.` segments, empty segments, absolute) are refused on the host too. Content is
 *    redacted;
 *  - get_cli_usage reads docs/cli.md under SESSIONEER_REPO_ROOT (never a path from args): `##` and
 *    `###` lines outside fences are headings, a fenced `## ...` is not; a section runs to the next
 *    heading of the same or higher level; unknown sections are refused with the list;
 *  - get_usage is the `quota` action's reply; get_next calls FlowService::next with only session or
 *    all (a `post`, `handoff_id`, `intent` or `no_gates` key in args has no effect: no offer posted,
 *    no prompt built); exactly one of target/all;
 *  - list_wakes is wake_list with prompts, each redacted first and then cut to 600 characters, so no
 *    part of a secret survives a cut (designer ruling on A6); list_dropped is
 *    DroppedService::list([]); list_peers resolves the target first and asks for that session's peers.
 * `at` is the stub of tests/lib/wake_fixture.php; the dropped-work command is a fixture script; no
 * tmux, agent, network or real `at` queue is touched. Every temp dir is removed.
 */

require_once __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/lib/wake_fixture.php';

$rig = new WakeRig('mcp-read-extra');
$root = (string)realpath($rig->root);
foreach ([
    'TMUX_SOCKET' => $root . '/tmux/socket',
    'OPENCODE_SERVE_URL' => 'http://127.0.0.1:1',
    'OPENCODE_DB_PATH' => $root . '/no-opencode.db',
    'OPENCODE_AUTH_PATH' => $root . '/no-opencode-auth.json',
    'CLAUDE_HEADLESS_SOCKET' => $root . '/no-claude-manager.sock',
    'CODEX_BRIDGE_SOCKET' => $root . '/no-codex-bridge.sock',
    'SOCKET_CLIENT_FAIL_FAST_IF_ABSENT' => '1',
    'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'HOME_ROOT' => $root . '/home',
    'SESSIONEER_ATD_CHECK_CMD' => 'true',
    'SESSION_FLOW_THRESHOLDS' => $root . '/thresholds.conf',
    'SESSIONEER_DEBUG' => '',
    'SESSION_LIST_CACHE_TTL_SECONDS' => '0',
    'GIT_CONFIG_NOSYSTEM' => '1',
    'GIT_CONFIG_GLOBAL' => '/dev/null',
    'GIT_TERMINAL_PROMPT' => '0',
    'GIT_AUTHOR_NAME' => 'Fixture',
    'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
    'GIT_COMMITTER_NAME' => 'Fixture',
    'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid',
    'CLAUDE_BIN' => '/nonexistent/claude',
    'CODEX_BIN' => '/nonexistent/codex',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'SESSIONEER_SESSION_NAME', 'CODEX_THREAD_ID', 'MCP_AI_DOCS_ROOT', 'SESSIONEER_REPO_ROOT', 'SESSIONEER_DROPPED_CMD', 'SESSIONEER_CLAIMS_CMD', 'SESSIONEER_PLAN_CMD'] as $key) {
    putenv($key);
}
file_put_contents($root . '/thresholds.conf', "QUOTA_GO_MAX=60\nQUOTA_PARK=70\n");

require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Launch\DroppedService;
use HostAgent\Launch\LaunchService;
use HostAgent\Launch\SessionControl;
use HostAgent\Services\Config;
use HostAgent\Services\TranscriptRedactor;
use HostAgent\SessionFlow\FlowService;
use HostAgent\Stores\GlobalStateStore;
use HostAgent\Stores\SessionOfferStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;

set_error_handler(static function (int $no, string $str): bool {
    return str_starts_with($str, 'stream_socket_client()');
});

const NOT_CONFIGURED = 'AI docs are not configured on the host';
const SIZE_LIMIT = 262144;

/** @param array<string, mixed> $args @return array<string, mixed> */
function read_tool(string $tool, array $args = []): array
{
    try {
        return dispatch_action(['action' => 'mcp_read', 'tool' => $tool, 'args' => $args]);
    } catch (\Throwable $e) {
        assert_true(false, "mcp_read {$tool} did not throw (" . $e::class . ': ' . $e->getMessage() . ')');

        return ['ok' => null, '_thrown' => $e::class];
    }
}

function refused(array $reply, string $label): void
{
    assert_true(($reply['ok'] ?? null) === false && is_string($reply['message'] ?? null) && $reply['message'] !== '', "{$label}: refused with a message" . (($reply['ok'] ?? null) === false ? '' : ' - got ' . substr((string)json_encode($reply), 0, 300)));
}

/** @return string trimmed stdout of a git command (array argv) */
function git(string $dir, string ...$args): string
{
    $proc = proc_open(['git', '-C', $dir, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException("git {$args[0]} failed in {$dir}: {$err}");
    }

    return trim($out);
}

function canonical(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    $value = array_map('canonical', $value);
    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

try {
    // ---- the fixture git repo ------------------------------------------------------------------

    $repo = $root . '/repo';
    $docs = $repo . '/ai';
    $outside = $root . '/outside';
    mkdir($docs . '/skills/nested', 0700, true);
    mkdir($docs . '/linked', 0700, true);
    mkdir($outside, 0700, true);
    git($root, 'init', '-q', '-b', 'main', $repo);
    git($repo, 'config', 'core.filemode', 'true');
    git($repo, 'config', 'core.symlinks', 'true');

    $docSecret = 'sk-ant-api03-' . bin2hex(random_bytes(20));
    $guide = "# Guide\n\nUse the key {$docSecret} carefully.\nSecond line ünïcode.\n";
    file_put_contents($docs . '/guide.md', $guide);
    file_put_contents($docs . '/skills/run.sh', "#!/bin/sh\necho run\n");
    chmod($docs . '/skills/run.sh', 0755);
    file_put_contents($docs . '/skills/nested/deep.md', "deep\n");
    file_put_contents($docs . '/exact.md', str_repeat('a', SIZE_LIMIT));
    file_put_contents($docs . '/big.md', str_repeat('b', SIZE_LIMIT + 1));
    file_put_contents($docs . '/latin1.md', "caf\xe9 \xff\xfe not utf-8\n");
    // Designer ruling: listing never checks encoding, so this tracked non-UTF-8 file is listed; only get_ai_doc refuses it.
    file_put_contents($docs . '/deleted.md', "gone soon\n");
    file_put_contents($docs . '/linked/file.md', "inside before the swap\n");
    file_put_contents($repo . '/top.md', "outside the root\n");
    file_put_contents($repo . '/.gitignore', "ai/ignored.md\n");
    symlink('guide.md', $docs . '/alias.md');
    file_put_contents($outside . '/secret.md', "outside secret\n");
    symlink($outside . '/secret.md', $docs . '/escape.md');
    git($repo, 'add', '-A');
    git($repo, '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'fixture');
    $head = git($repo, 'rev-parse', 'HEAD');
    git($repo, 'update-index', '--add', '--cacheinfo', '160000,' . $head . ',ai/vendored');
    git($repo, '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'gitlink');
    // After the commit: untracked and ignored files, a deleted tracked file, and a tracked directory
    // replaced by a symlink that leaves the root (the index still lists ai/linked/file.md as 100644).
    file_put_contents($docs . '/untracked.md', "untracked\n");
    file_put_contents($docs . '/ignored.md', "ignored\n");
    unlink($docs . '/deleted.md');
    file_put_contents($outside . '/file.md', "outside through the linked dir\n");
    exec('rm -rf ' . escapeshellarg($docs . '/linked'));
    symlink($outside, $docs . '/linked');

    $modes = [];
    foreach (explode("\n", git($docs, 'ls-files', '-s')) as $line) {
        if (preg_match('/^(\d{6}) \S+ \d\t(.+)$/', $line, $mm) === 1) {
            $modes[$mm[2]] = $mm[1];
        }
    }
    $fixtureOk = ($modes['alias.md'] ?? '') === '120000' && ($modes['vendored'] ?? '') === '160000'
        && ($modes['skills/run.sh'] ?? '') === '100755' && ($modes['linked/file.md'] ?? '') === '100644'
        && ($modes['latin1.md'] ?? '') === '100644' && !isset($modes['untracked.md']) && !isset($modes['ignored.md']);
    assert_true($fixtureOk, 'precondition: the fixture index has the expected modes - got ' . json_encode($modes));

    $latinBytes = "caf\xe9 \xff\xfe not utf-8\n";
    $listed = [
        ['path' => 'exact.md', 'bytes' => SIZE_LIMIT],
        ['path' => 'guide.md', 'bytes' => strlen($guide)],
        ['path' => 'latin1.md', 'bytes' => strlen($latinBytes)],
        ['path' => 'skills/nested/deep.md', 'bytes' => 5],
        ['path' => 'skills/run.sh', 'bytes' => strlen("#!/bin/sh\necho run\n")],
    ];
    $neverListed = ['alias.md', 'escape.md', 'vendored', 'linked/file.md', 'big.md', 'deleted.md', 'untracked.md', 'ignored.md', '.gitignore', '../top.md', 'top.md'];

    // ---- list_ai_docs -------------------------------------------------------------------------

    echo "list_ai_docs: not configured\n";
    foreach ([
        'unset' => null,
        'a missing directory' => $root . '/nope',
        'a regular file' => $docs . '/guide.md',
        'a directory outside any git work tree' => $outside,
    ] as $label => $value) {
        putenv($value === null ? 'MCP_AI_DOCS_ROOT' : "MCP_AI_DOCS_ROOT={$value}");
        assert_equal(['ok' => false, 'message' => NOT_CONFIGURED], read_tool('list_ai_docs'), "deny 3: root {$label}: list_ai_docs is not configured");
        assert_equal(['ok' => false, 'message' => NOT_CONFIGURED], read_tool('get_ai_doc', ['path' => 'guide.md']), "deny 3: root {$label}: get_ai_doc is not configured");
    }

    echo "list_ai_docs: the tracked regular files under the root\n";
    putenv('MCP_AI_DOCS_ROOT=' . $docs);
    $list = read_tool('list_ai_docs');
    assert_equal(true, $list['ok'] ?? null, 'success 8: list_ai_docs answers ok' . (($list['ok'] ?? false) === true ? '' : ' - got ' . json_encode($list)));
    $files = is_array($list['files'] ?? null) ? $list['files'] : [];
    $paths = array_column($files, 'path');
    foreach ($neverListed as $path) {
        assert_true(!in_array($path, $paths, true), "deny 3: list_ai_docs never lists {$path}");
    }
    assert_equal($listed, $files, 'success 8: exactly the regular tracked files within the size limit, sorted by path, relative to the root, with bytes (encoding is not checked)');
    assert_true(in_array('latin1.md', $paths, true), 'ruling: a tracked non-UTF-8 file is listed');
    foreach ($files as $f) {
        $keys = is_array($f) ? array_keys($f) : [];
        sort($keys);
        assert_equal(['bytes', 'path'], $keys, 'each file entry has exactly path and bytes');
    }
    assert_equal(['files', 'ok'], (static function (array $r): array { $k = array_keys($r); sort($k); return $k; })($list), 'the reply has exactly ok and files');

    putenv('MCP_AI_DOCS_ROOT=' . $docs . '/');
    assert_equal($paths, array_column(read_tool('list_ai_docs')['files'] ?? [], 'path'), 'a trailing slash on the root lists the same files');
    putenv('MCP_AI_DOCS_ROOT=' . $docs);

    echo "get_ai_doc\n";
    $doc = read_tool('get_ai_doc', ['path' => 'guide.md']);
    assert_equal(true, $doc['ok'] ?? null, 'success 8: get_ai_doc reads a tracked doc' . (($doc['ok'] ?? false) === true ? '' : ' - got ' . json_encode($doc)));
    assert_equal('guide.md', $doc['path'] ?? null, 'the reply names the path');
    assert_equal(strlen($guide), $doc['bytes'] ?? null, 'bytes is the file size');
    assert_true(is_string($doc['content'] ?? null) && str_contains($doc['content'], 'Second line ünïcode.'), 'content is the file text');
    assert_true(!str_contains((string)json_encode($doc), $docSecret), 'the content is redacted: the secret never leaves the host');
    $keys = array_keys($doc);
    sort($keys);
    assert_equal(['bytes', 'content', 'ok', 'path'], $keys, 'the reply has exactly ok, path, bytes, content');
    $run = read_tool('get_ai_doc', ['path' => 'skills/run.sh']);
    assert_equal("#!/bin/sh\necho run\n", $run['content'] ?? null, 'an executable (100755) tracked file is readable verbatim');
    $exact = read_tool('get_ai_doc', ['path' => 'exact.md']);
    assert_equal(SIZE_LIMIT, $exact['bytes'] ?? null, 'a file of exactly 262144 bytes is readable');

    foreach (['untracked.md', 'ignored.md', 'alias.md', 'escape.md', 'vendored', 'linked/file.md', 'big.md', 'deleted.md', 'missing.md', '.gitignore'] as $path) {
        assert_equal(['ok' => false, 'message' => "No such AI doc: {$path}"], read_tool('get_ai_doc', ['path' => $path]), "deny 3: get_ai_doc refuses {$path} as no such doc");
    }
    $latin = read_tool('get_ai_doc', ['path' => 'latin1.md']);
    assert_equal(false, $latin['ok'] ?? null, 'deny 3: a non-UTF-8 tracked file is refused');
    assert_equal(['ok' => false, 'message' => 'latin1.md is not a text file'], $latin, 'deny 3 (ruling): get_ai_doc on a listed non-UTF-8 file gives exactly the not-a-text-file reply, no content');

    foreach (['..', '../top.md', './guide.md', 'skills/../guide.md', 'skills/./run.sh', 'skills//run.sh', '/etc/passwd', $docs . '/guide.md', '', 'has space.md', str_repeat('a', 301)] as $bad) {
        $reply = read_tool('get_ai_doc', ['path' => $bad]);
        refused($reply, 'deny 3: get_ai_doc path ' . json_encode(strlen($bad) > 40 ? substr($bad, 0, 20) . '...' : $bad));
        assert_true(!isset($reply['content']), 'and no content');
    }
    refused(read_tool('get_ai_doc', []), 'get_ai_doc with no path');
    refused(read_tool('get_ai_doc', ['path' => ['guide.md']]), 'get_ai_doc with a list path');

    echo "AI docs: the set is recomputed fresh\n";
    file_put_contents($docs . '/later.md', "later\n");
    git($repo, 'add', 'ai/later.md');
    assert_true(in_array('later.md', array_column(read_tool('list_ai_docs')['files'] ?? [], 'path'), true), 'a newly tracked file appears on the next call');
    assert_equal("later\n", read_tool('get_ai_doc', ['path' => 'later.md'])['content'] ?? null, 'and is readable');
    git($repo, 'rm', '-q', '--cached', 'ai/later.md');
    assert_equal(['ok' => false, 'message' => 'No such AI doc: later.md'], read_tool('get_ai_doc', ['path' => 'later.md']), 'once untracked it is refused again');

    // Security review L2: the index still says 100644, but the work tree holds a symlink to another file inside the
    // root. A doc is served only when its realpath is exactly <root>/<path>, so neither swap is listed or readable.
    echo "AI docs: a tracked regular file swapped for a symlink in the work tree\n";
    file_put_contents($docs . '/swapped.md', "tracked regular\n");
    file_put_contents($docs . '/swapped-tracked.md', "tracked regular too\n");
    git($repo, 'add', 'ai/swapped.md', 'ai/swapped-tracked.md');
    git($repo, '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'swap fixture');
    unlink($docs . '/swapped.md');
    symlink('ignored.md', $docs . '/swapped.md');
    unlink($docs . '/swapped-tracked.md');
    symlink('skills/nested/deep.md', $docs . '/swapped-tracked.md');
    $swapModes = [];
    foreach (explode("\n", git($docs, 'ls-files', '-s', 'swapped.md', 'swapped-tracked.md')) as $line) {
        if (preg_match('/^(\d{6}) \S+ \d\t(.+)$/', $line, $mm) === 1) {
            $swapModes[$mm[2]] = $mm[1];
        }
    }
    assert_true(
        ($swapModes['swapped.md'] ?? '') === '100644' && ($swapModes['swapped-tracked.md'] ?? '') === '100644'
            && is_link($docs . '/swapped.md') && is_link($docs . '/swapped-tracked.md') && is_file($docs . '/ignored.md'),
        'precondition: both swapped paths are 100644 in the index and symlinks inside the root in the work tree - got ' . json_encode($swapModes)
    );
    $swapPaths = array_column(read_tool('list_ai_docs')['files'] ?? [], 'path');
    assert_true(!in_array('swapped.md', $swapPaths, true), 'L2: a tracked 100644 path that is now a symlink to an ignored file is not listed');
    assert_true(!in_array('swapped-tracked.md', $swapPaths, true), 'L2: a tracked 100644 path that is now a symlink to another tracked doc is not listed');
    assert_true(in_array('skills/nested/deep.md', $swapPaths, true), 'L2: the symlink target that is itself a tracked doc is still listed under its own path');
    $swapped = read_tool('get_ai_doc', ['path' => 'swapped.md']);
    assert_equal(['ok' => false, 'message' => 'No such AI doc: swapped.md'], $swapped, 'L2: get_ai_doc refuses the swapped path as no such doc');
    assert_true(!str_contains((string)json_encode($swapped), 'ignored'), 'L2: and the ignored file\'s content never leaves the host');
    assert_equal(['ok' => false, 'message' => 'No such AI doc: swapped-tracked.md'], read_tool('get_ai_doc', ['path' => 'swapped-tracked.md']), 'L2: get_ai_doc refuses the path swapped for a symlink to a tracked doc');
    git($repo, 'rm', '-q', '--cached', 'ai/swapped.md', 'ai/swapped-tracked.md');
    unlink($docs . '/swapped.md');
    unlink($docs . '/swapped-tracked.md');

    // ---- get_cli_usage ------------------------------------------------------------------------

    echo "get_cli_usage\n";
    $fakeRepo = $root . '/fake-repo';
    mkdir($fakeRepo . '/docs', 0700, true);
    $cli = implode("\n", [
        '# sessioneer CLI',
        '',
        'Intro paragraph INTRO-MARK.',
        '',
        '```text',
        '## Fenced Before',
        '```',
        '',
        '## Launch',
        '',
        'Launch text LAUNCH-MARK.',
        '',
        '### Options',
        '',
        'Option text OPTION-MARK.',
        '',
        '```sh',
        '# a shell comment',
        '## Fenced Inside',
        '### Fenced Deeper',
        '```',
        '',
        '#### Deep detail DEEP-MARK',
        '',
        '## Send',
        '',
        'Send text SEND-MARK.',
        '',
        '### Wait',
        '',
        'Wait text WAIT-MARK.',
        '',
    ]);
    file_put_contents($fakeRepo . '/docs/cli.md', $cli);
    putenv('SESSIONEER_REPO_ROOT=' . $fakeRepo);
    $sections = ['Launch', 'Options', 'Send', 'Wait'];

    $whole = read_tool('get_cli_usage');
    assert_equal(true, $whole['ok'] ?? null, 'success 8: get_cli_usage with no section answers ok' . (($whole['ok'] ?? false) === true ? '' : ' - got ' . json_encode($whole)));
    assert_equal($sections, $whole['sections'] ?? null, 'deny 4: the sections are the ## and ### headings in order; fenced heading-like lines and #### are not sections');
    $intro = (string)($whole['content'] ?? '');
    assert_contains('INTRO-MARK', $intro, 'no section: content is the text before the first ## heading');
    assert_contains('## Fenced Before', $intro, 'a fenced ## line before the first heading is part of the intro');
    assert_true(!str_contains($intro, 'LAUNCH-MARK'), 'and stops at the first real heading');

    $launch = read_tool('get_cli_usage', ['section' => 'launch']);
    assert_equal(true, $launch['ok'] ?? null, 'success 8: a section matches case-insensitively' . (($launch['ok'] ?? false) === true ? '' : ' - got ' . json_encode($launch)));
    assert_true(strcasecmp('launch', (string)($launch['section'] ?? '')) === 0, 'the reply names the section');
    $text = (string)($launch['content'] ?? '');
    foreach (['## Launch', 'LAUNCH-MARK', '### Options', 'OPTION-MARK', '## Fenced Inside', 'DEEP-MARK'] as $needle) {
        assert_contains($needle, $text, "a ## section includes its ### subsections and fenced lines ({$needle})");
    }
    assert_true(!str_contains($text, 'SEND-MARK') && !str_contains($text, 'INTRO-MARK'), 'a ## section stops at the next ## heading');
    $keys = array_keys($launch);
    sort($keys);
    assert_equal(['content', 'ok', 'section'], $keys, 'the reply has exactly ok, section, content');

    $options = read_tool('get_cli_usage', ['section' => 'Options']);
    $text = (string)($options['content'] ?? '');
    assert_true(str_contains($text, 'OPTION-MARK') && str_contains($text, 'DEEP-MARK') && !str_contains($text, 'LAUNCH-MARK') && !str_contains($text, 'SEND-MARK'), 'a ### section runs to the next heading of the same or higher level (## Send)');
    $wait = read_tool('get_cli_usage', ['section' => 'Wait']);
    assert_true(str_contains((string)($wait['content'] ?? ''), 'WAIT-MARK') && !str_contains((string)($wait['content'] ?? ''), 'SEND-MARK'), 'the last section runs to the end of the file');

    foreach (['Fenced Inside', 'Fenced Before', 'Fenced Deeper', 'Deep detail DEEP-MARK', 'sessioneer CLI', 'Launc', 'Nope'] as $unknown) {
        assert_equal(['ok' => false, 'message' => "No section '{$unknown}' in the CLI reference", 'sections' => $sections], read_tool('get_cli_usage', ['section' => $unknown]), "deny 4: '{$unknown}' is not a section: refused with the section list");
    }
    $sneaky = read_tool('get_cli_usage', ['section' => 'Launch', 'path' => '/etc/passwd', 'file' => '/etc/passwd']);
    assert_true(!str_contains((string)json_encode($sneaky), 'root:'), 'a path key in args never makes it read another file');

    putenv('SESSIONEER_REPO_ROOT');
    $real = read_tool('get_cli_usage');
    assert_equal(true, $real['ok'] ?? null, 'with no SESSIONEER_REPO_ROOT the repo\'s own docs/cli.md is read');
    assert_true(is_array($real['sections'] ?? null) && $real['sections'] !== [], 'and it has sections');

    // ---- get_usage ----------------------------------------------------------------------------

    echo "get_usage\n";
    $now = time();
    GlobalStateStore::write(Config::quota_live_state_key('work'), ['captured_at' => $now, 'session' => ['pct' => 70, 'resets_at' => $now + 600], 'week_all' => ['pct' => 20, 'resets_at' => $now + 700]]);
    $usage = read_tool('get_usage');
    $quota = TranscriptRedactor::redact_entries(dispatch_action(['action' => 'quota']));
    assert_equal(true, $usage['ok'] ?? null, 'success 8: get_usage answers ok' . (($usage['ok'] ?? false) === true ? '' : ' - got ' . substr((string)json_encode($usage), 0, 200)));
    $uk = array_keys($usage);
    $qk = array_keys($quota);
    sort($uk);
    sort($qk);
    assert_equal($qk, $uk, 'get_usage has the quota action\'s reply keys');
    $profileQuota = static fn (array $reply): array => array_map(static fn (mixed $p): mixed => is_array($p) ? canonical($p['quota'] ?? null) : null, is_array($reply['claude_profiles'] ?? null) ? $reply['claude_profiles'] : []);
    assert_true($profileQuota($quota) !== [], 'precondition: the quota action reports per-account readings');
    assert_equal($profileQuota($quota), $profileQuota($usage), 'get_usage carries the quota action\'s per-account readings');

    // Security review M2: token counters are numbers, not secrets. A fixture opencode.db gives the quota reply
    // its tokens_* integers; they must reach the MCP reply as the same integers, not [redacted].
    echo "get_usage: token counters come through as numbers\n";
    $ocDb = $root . '/fixture-opencode.db';
    $pdo = new PDO('sqlite:' . $ocDb);
    $pdo->exec('CREATE TABLE session (id TEXT PRIMARY KEY, cost REAL DEFAULT 0, tokens_input INTEGER DEFAULT 0, tokens_output INTEGER DEFAULT 0, tokens_reasoning INTEGER DEFAULT 0, tokens_cache_read INTEGER DEFAULT 0, tokens_cache_write INTEGER DEFAULT 0, time_updated INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec("INSERT INTO session VALUES ('ses_fixture1', 1.25, 123456, 2345, 345, 45678, 5678, 0)");
    $pdo = null;
    $savedOcDb = (string)getenv('OPENCODE_DB_PATH');
    putenv('OPENCODE_DB_PATH=' . $ocDb);
    try {
        $rawQuota = dispatch_action(['action' => 'quota']);
        $usage = read_tool('get_usage');
    } finally {
        putenv('OPENCODE_DB_PATH=' . $savedOcDb);
    }
    $rawOc = is_array($rawQuota['agents']['opencode']['quota'] ?? null) ? $rawQuota['agents']['opencode']['quota'] : [];
    assert_true(($rawOc['tokens_input'] ?? null) === 123456, 'precondition: the quota action reads tokens_input 123456 from the fixture opencode.db - got ' . json_encode($rawOc));
    $ocUsage = is_array($usage['agents']['opencode']['quota'] ?? null) ? $usage['agents']['opencode']['quota'] : [];
    foreach (['tokens_input' => 123456, 'tokens_output' => 2345, 'tokens_reasoning' => 345, 'tokens_cache_read' => 45678, 'tokens_cache_write' => 5678] as $key => $value) {
        assert_equal($value, $ocUsage[$key] ?? null, "M2: get_usage carries opencode {$key} as the integer {$value}");
    }
    assert_equal(1.25, $ocUsage['cost'] ?? null, 'M2: and its cost as the float');

    // ---- get_next -----------------------------------------------------------------------------

    echo "get_next\n";
    // The decision reads the work account's quota: 70% against QUOTA_PARK=70 parks.
    GlobalStateStore::write(Config::quota_live_state_key('work'), ['captured_at' => time(), 'session' => ['pct' => 70, 'resets_at' => time() + 600], 'week_all' => ['pct' => 20, 'resets_at' => time() + 700]]);
    SidecarStore::write_sidecar('flow-mcp', ['workdir' => $root, 'agent' => 'claude', 'profile' => 'work', 'runtime' => 'headless', 'agent_session_id' => '11111111-1111-4111-8111-111111111111', 'spawned_at' => 1]);
    SessionStatusStore::write_status('flow-mcp', ['status' => 'idle', 'context_usage' => ['input_tokens' => 1000]]);
    $direct = FlowService::next(['session' => 'flow-mcp'], FlowService::live());
    if (!in_array($direct['state'] ?? null, ['PARK', 'ROTATE'], true)) {
        assert_true(false, 'precondition: the fixture decision is PARK or ROTATE (so a forwarded post would post) - got ' . json_encode($direct['state'] ?? null));
    }
    $next = read_tool('get_next', ['target' => 'flow-mcp']);
    assert_equal(true, $next['ok'] ?? null, 'success 8: get_next for a session answers ok' . (($next['ok'] ?? false) === true ? '' : ' - got ' . json_encode($next)));
    assert_equal($direct['state'] ?? 'x', $next['state'] ?? null, 'get_next gives FlowService::next\'s decision');
    assert_equal(canonical($direct['source'] ?? 'x'), canonical($next['source'] ?? null), 'and its source');
    assert_true(!array_key_exists('prompt', $next), 'no prompt is built without handoff_id/plan_id');

    $next = read_tool('get_next', ['target' => 'flow-mcp', 'post' => true, 'no_gates' => true, 'intent' => 'park', 'handoff_id' => '5', 'plan_id' => '6']);
    assert_equal(true, $next['ok'] ?? null, 'deny 5: never-forwarded keys are ignored on the host (still ok)');
    assert_equal(null, SessionOfferStore::get('flow-mcp', time()), 'deny 5: post is not forwarded: no offer is posted');
    assert_true(!array_key_exists('prompt', $next), 'deny 5: handoff_id/plan_id are not forwarded: no prompt is built');
    $control = FlowService::next(['session' => 'flow-mcp', 'post' => true], FlowService::live());
    assert_true(SessionOfferStore::get('flow-mcp', time()) !== null, 'control: a direct next with post does post an offer for this fixture');
    SessionOfferStore::clear('flow-mcp');

    $all = read_tool('get_next', ['all' => true]);
    assert_equal(true, $all['ok'] ?? null, 'success 8: get_next all answers ok');
    assert_true(in_array('flow-mcp', array_column(is_array($all['sessions'] ?? null) ? $all['sessions'] : [], 'name'), true), 'get_next all lists the headless fixture session');
    foreach ([
        'neither target nor all' => [],
        'both target and all' => ['target' => 'flow-mcp', 'all' => true],
        'all false' => ['all' => false],
        'all as a string' => ['all' => 'true'],
        'target with a space' => ['target' => 'flow mcp'],
        'empty target' => ['target' => ''],
    ] as $label => $args) {
        refused(read_tool('get_next', $args), "deny 5: get_next {$label}");
    }
    assert_equal(null, SessionOfferStore::get('flow-mcp', time()), 'no get_next call posted an offer');

    // Security review M2: facts.context_tokens is a count, not a secret; it must reach the MCP reply as the integer.
    echo "get_next: facts.context_tokens comes through as a number\n";
    SessionStatusStore::update_status('flow-mcp', ['context_usage' => ['input_tokens' => 123456, 'model' => 'claude-opus-5-5']]);
    $directFacts = FlowService::next(['session' => 'flow-mcp'], FlowService::live())['facts'] ?? null;
    if (($directFacts['context_tokens'] ?? null) !== 123456) {
        assert_true(false, 'precondition: FlowService::next reads context_tokens 123456 for the fixture - got ' . json_encode($directFacts));
    }
    $next = read_tool('get_next', ['target' => 'flow-mcp']);
    assert_equal(123456, $next['facts']['context_tokens'] ?? null, 'M2: get_next carries facts.context_tokens as the integer, not [redacted]');
    assert_true(is_int($next['facts']['idle_seconds'] ?? null), 'M2: and facts.idle_seconds as an integer - got ' . json_encode($next['facts']['idle_seconds'] ?? null));

    // ---- list_wakes ---------------------------------------------------------------------------

    echo "list_wakes\n";
    SidecarStore::write_sidecar('claude-headless-w1', ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'conv-w1', 'agent' => 'claude', 'profile' => 'work']);
    SidecarStore::write_sidecar('oc-w3', ['workdir' => '/tmp/proj', 'spawned_at' => 1, 'agent_session_id' => 'ses_abc', 'agent' => 'opencode']);
    $wakeSecret = 'sk-ant-api03-' . bin2hex(random_bytes(16));
    $longPrompt = str_repeat('L', 700);
    $future = static fn (int $days): int => intdiv(time(), 60) * 60 + $days * 86400;
    $rig->add(41, $future(1), WakeRig::body(\HostAgent\Services\SessionWakeService::script('claude', 'conv-w1', '/tmp/proj', 'work', $longPrompt)));
    $rig->add(42, $future(2), WakeRig::body(\HostAgent\Services\SessionWakeService::script('claude', 'conv-w1', '/tmp/proj', 'work', "key {$wakeSecret} here")));
    $rig->add(43, $future(3), WakeRig::body(\HostAgent\Services\SessionWakeService::script('opencode', 'ses_abc', '', '', 'oc wake')));
    // A secret that straddles the 600-character cut at character 590: a cut before redaction keeps `sk-ant-api`.
    // A space precedes each edge secret, since the redactor matches a secret only at a word boundary.
    $edgeSecret = 'sk-ant-api03-' . bin2hex(random_bytes(16));
    $rig->add(44, $future(4), WakeRig::body(\HostAgent\Services\SessionWakeService::script('opencode', 'ses_abc', '', '', str_repeat('E', 589) . ' ' . $edgeSecret . ' tail')));
    // A secret starting at character 585: a cut before redaction would leave `sk-ant-api03-` plus two body
    // characters. The body is digits only, so no digit pair can also occur in a redaction marker.
    $digitBody = '';
    for ($i = 0; $i < 32; $i++) {
        $digitBody .= (string)random_int(0, 9);
    }
    $edge585Secret = 'sk-ant-api03-' . $digitBody;
    $rig->add(45, $future(5), WakeRig::body(\HostAgent\Services\SessionWakeService::script('opencode', 'ses_abc', '', '', str_repeat('F', 584) . ' ' . $edge585Secret . ' tail')));
    // A generic key starting at character 585: its 15-character leftover after a cut is too short for the
    // redactor's generic `sk-` pattern, so only redacting before the cut hides it.
    $projBody = '';
    for ($i = 0; $i < 32; $i++) {
        $projBody .= (string)random_int(0, 9);
    }
    $projSecret = 'sk-proj-' . $projBody;
    $rig->add(46, $future(6), WakeRig::body(\HostAgent\Services\SessionWakeService::script('opencode', 'ses_abc', '', '', str_repeat('G', 584) . ' ' . $projSecret . ' tail')));
    $rig->clear_cache();
    $wakes = read_tool('list_wakes');
    assert_equal(true, $wakes['ok'] ?? null, 'success 8: list_wakes answers ok' . (($wakes['ok'] ?? false) === true ? '' : ' - got ' . json_encode($wakes)));
    $byJob = array_column(is_array($wakes['wakes'] ?? null) ? $wakes['wakes'] : [], null, 'job');
    assert_equal([41, 42, 43, 44, 45, 46], array_keys($byJob), 'every Sessioneer wake is listed');
    assert_equal(str_repeat('L', 600), $byJob[41]['prompt'] ?? null, 'list_wakes includes the prompt, cut to 600 characters');
    assert_true(is_string($byJob[42]['prompt'] ?? null) && str_contains($byJob[42]['prompt'], 'key ') && !str_contains($byJob[42]['prompt'], $wakeSecret), 'a wake prompt is redacted');
    assert_true(!str_contains((string)json_encode($wakes), $wakeSecret), 'no secret anywhere in the reply');
    $edge = (string)($byJob[44]['prompt'] ?? '');
    assert_true(str_starts_with($edge, str_repeat('E', 589) . ' '), 'the edge wake keeps its text before the secret');
    assert_true(!str_contains($edge, 'sk-ant-api03-'), 'a secret straddling character 600 from 590 leaves no sk-ant-api03- fragment');
    assert_true(!str_contains($edge, substr($edgeSecret, 13, 6)), 'and none of the key body');
    $edge585 = (string)($byJob[45]['prompt'] ?? '');
    assert_true(str_starts_with($edge585, str_repeat('F', 584) . ' '), 'the 585 edge wake keeps its text before the secret');
    assert_true(mb_strlen($edge585) <= 600, 'the 585 edge wake prompt is at most 600 characters');
    $after585 = substr($edge585, 585);
    assert_true(!str_contains($after585, 'sk-ant-api03-') && !str_contains($after585, 'sk-ant'), 'a secret starting at character 585 leaves no sk-ant-api03- fragment (redacted, then cut)');
    $bodyLeak = false;
    for ($i = 0; $i < strlen($digitBody) - 1; $i++) {
        if (str_contains($after585, substr($digitBody, $i, 2))) {
            $bodyLeak = true;
        }
    }
    assert_true(!$bodyLeak, 'and no part of its key body' . ($bodyLeak ? ' - got ' . json_encode($after585) : ''));
    $proj = (string)($byJob[46]['prompt'] ?? '');
    assert_true(str_starts_with($proj, str_repeat('G', 584) . ' '), 'the sk-proj edge wake keeps its text before the secret');
    assert_true(mb_strlen($proj) <= 600, 'the sk-proj edge wake prompt is at most 600 characters');
    $afterProj = substr($proj, 585);
    assert_true(!str_contains($afterProj, 'sk-proj'), 'a sk-proj key starting at character 585 leaves no sk-proj fragment (redacted, then cut)' . (str_contains($afterProj, 'sk-proj') ? ' - got ' . json_encode($afterProj) : ''));
    $projLeak = false;
    for ($i = 0; $i < strlen($projBody) - 1; $i++) {
        if (str_contains($afterProj, substr($projBody, $i, 2))) {
            $projLeak = true;
        }
    }
    assert_true(!$projLeak, 'and no part of the sk-proj key body' . ($projLeak ? ' - got ' . json_encode($afterProj) : ''));
    $noPrompt = read_tool('list_wakes', ['include_prompt' => false]);
    $noPromptByJob = array_column(is_array($noPrompt['wakes'] ?? null) ? $noPrompt['wakes'] : [], null, 'job');
    assert_equal(str_repeat('L', 600), $noPromptByJob[41]['prompt'] ?? null, 'include_prompt false in args is not forwarded: prompts are still returned');
    $direct = SessionControl::wake_list(['include_prompt' => true]);
    assert_equal(array_column($direct['wakes'] ?? [], 'job'), array_column($wakes['wakes'] ?? [], 'job'), 'the same wakes as SessionControl::wake_list');
    $one = read_tool('list_wakes', ['target' => 'claude-headless-w1']);
    assert_equal([41, 42], array_column(is_array($one['wakes'] ?? null) ? $one['wakes'] : [], 'job'), 'a target narrows the list to that session');
    assert_equal([41, 42], array_column(is_array(read_tool('list_wakes', ['target' => 'conv-w1'])['wakes'] ?? null) ? read_tool('list_wakes', ['target' => 'conv-w1'])['wakes'] : [], 'job'), 'a conversation id narrows it too');
    refused(read_tool('list_wakes', ['target' => 'nope']), 'list_wakes of an unknown target');
    refused(read_tool('list_wakes', ['target' => 'a b']), 'list_wakes with a bad target');

    // Security review L1: prompt_preview (whitespace-collapsed, cut at 160 characters) must come from the redacted
    // prompt, or be absent. Each secret straddles character 160 after a space (the redactor needs a word boundary):
    // a cut before redaction leaves a fragment too short for the redactor's patterns. Bodies are digits only, so no
    // digit pair can occur in a redaction marker or in the filler letters.
    echo "list_wakes: prompt_preview is redacted before the cut\n";
    $digits = static function (int $n): string {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= (string)random_int(0, 9);
        }

        return $out;
    };
    $previewCases = [];
    // Starts at character 155: a cut keeps `sk-an`, which no pattern matches.
    $body = $digits(40);
    $previewCases[47] = ['filler' => str_repeat('P', 154) . ' ', 'secret' => 'sk-ant-api03-' . $body, 'body' => $body];
    // Starts at character 150: a cut keeps `sk-ant-api`, the sk-ant prefix plus following characters.
    $body = $digits(40);
    $previewCases[48] = ['filler' => str_repeat('Q', 149) . ' ', 'secret' => 'sk-ant-api03-' . $body, 'body' => $body];
    // Starts at character 145: a cut keeps `sk-proj-` plus seven digits, too short for the generic sk- pattern.
    $body = $digits(40);
    $previewCases[49] = ['filler' => str_repeat('R', 144) . ' ', 'secret' => 'sk-proj-' . $body, 'body' => $body];
    foreach ($previewCases as $job => $case) {
        $rig->add($job, $future($job - 40), WakeRig::body(\HostAgent\Services\SessionWakeService::script('opencode', 'ses_abc', '', '', $case['filler'] . $case['secret'] . ' tail of the prompt')));
    }
    $rig->clear_cache();
    $previewReply = read_tool('list_wakes');
    $previewByJob = array_column(is_array($previewReply['wakes'] ?? null) ? $previewReply['wakes'] : [], null, 'job');
    foreach ($previewCases as $job => $case) {
        assert_true(isset($previewByJob[$job]), "precondition: wake {$job} is listed");
        $wake = is_array($previewByJob[$job] ?? null) ? $previewByJob[$job] : [];
        assert_true(!str_contains((string)json_encode($wake), substr($case['secret'], 0, 10)), "L1: wake {$job}: no part of the reply carries the secret's prefix");
        if (!array_key_exists('prompt_preview', $wake)) {
            assert_true(true, "L1: wake {$job}: prompt_preview is absent (allowed)");
            continue;
        }
        $preview = $wake['prompt_preview'];
        $previewText = is_string($preview) ? $preview : '';
        $core = str_ends_with($previewText, '…') ? mb_substr($previewText, 0, -1) : $previewText;
        assert_true(is_string($preview), "L1: wake {$job}: prompt_preview is a string when present");
        assert_true(mb_strlen($core) <= 160, "L1: wake {$job}: prompt_preview is at most 160 characters (plus an optional trailing ellipsis) - got " . mb_strlen($core));
        assert_true(str_starts_with($previewText, $case['filler']), "L1: wake {$job}: prompt_preview keeps the text before the secret");
        $tail = substr($previewText, strlen($case['filler']));
        assert_true(!str_contains($tail, 'sk-'), "L1: wake {$job}: prompt_preview carries no fragment of the secret's prefix - got " . json_encode($tail));
        $leak = false;
        for ($i = 0; $i < strlen($case['body']) - 1; $i++) {
            if (str_contains($tail, substr($case['body'], $i, 2))) {
                $leak = true;
            }
        }
        assert_true(!$leak, "L1: wake {$job}: prompt_preview carries no part of the key body" . ($leak ? ' - got ' . json_encode($tail) : ''));
    }

    // ---- list_dropped -------------------------------------------------------------------------

    echo "list_dropped\n";
    $dropped = read_tool('list_dropped');
    assert_equal(TranscriptRedactor::redact_entries(DroppedService::list([])), $dropped, 'list_dropped with SESSIONEER_DROPPED_CMD unset is DroppedService::list([]) (its refusal)');
    assert_equal(false, $dropped['ok'] ?? null, 'which is a refusal');
    file_put_contents($root . '/dropped.out', '[]');
    putenv('DROPPED_STUB_STDOUT=' . $root . '/dropped.out');
    putenv('DROPPED_STUB_LOG=' . $root . '/dropped.log');
    putenv('SESSIONEER_DROPPED_CMD=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/dropped_cmd.php'));
    $dropped = read_tool('list_dropped');
    assert_equal(true, $dropped['ok'] ?? null, 'success 8: list_dropped answers ok with the fixture command' . (($dropped['ok'] ?? false) === true ? '' : ' - got ' . json_encode($dropped)));
    assert_equal(canonical(TranscriptRedactor::redact_entries(DroppedService::list([]))), canonical($dropped), 'and equals DroppedService::list([])');
    assert_equal("0\n0\n", (string)@file_get_contents($root . '/dropped.log'), 'the dropped command ran with no arguments each time');
    putenv('SESSIONEER_DROPPED_CMD');

    // ---- list_peers ---------------------------------------------------------------------------

    echo "list_peers\n";
    $peerRepo = $root . '/peer-repo';
    mkdir($peerRepo, 0700, true);
    git($root, 'init', '-q', '-b', 'main', $peerRepo);
    SidecarStore::write_sidecar('claude-headless-peer1', ['workdir' => $peerRepo, 'spawned_at' => 1, 'agent_session_id' => 'conv-peer1', 'agent' => 'claude', 'runtime' => 'headless']);
    SidecarStore::write_sidecar('claude-headless-peer2', ['workdir' => $peerRepo, 'spawned_at' => 2, 'agent_session_id' => 'conv-peer2', 'agent' => 'claude', 'runtime' => 'headless']);
    assert_equal(['ok' => false, 'message' => "No tracked session found for 'nobody-here'"], read_tool('list_peers', ['target' => 'nobody-here']), 'list_peers of an unknown target gets the exact reply');
    refused(read_tool('list_peers', []), 'list_peers with no target');
    refused(read_tool('list_peers', ['target' => 'a/b']), 'list_peers with a bad target');
    $peers = read_tool('list_peers', ['target' => 'conv-peer1']);
    $direct = TranscriptRedactor::redact_entries(LaunchService::peers(['from' => 'claude-headless-peer1', 'agent' => 'claude']));
    assert_true(in_array('claude-headless-peer2', array_column(is_array($direct['peers'] ?? null) ? $direct['peers'] : [], 'name'), true), 'precondition: the direct peers call names claude-headless-peer2 - got ' . json_encode($direct));
    assert_equal(true, $peers['ok'] ?? null, 'success 8: list_peers answers ok' . (($peers['ok'] ?? false) === true ? '' : ' - got ' . json_encode($peers)));
    assert_equal('claude-headless-peer1', $peers['self'] ?? null, 'the target is resolved to its session name and used as from');
    assert_equal(canonical($direct['peers'] ?? 'x'), canonical($peers['peers'] ?? null), 'the peers are LaunchService::peers for that session and its agent');
    $fromArgs = read_tool('list_peers', ['target' => 'claude-headless-peer1', 'from' => 'claude-headless-peer2', 'agent' => 'opencode']);
    assert_equal('claude-headless-peer1', $fromArgs['self'] ?? null, 'from and agent in args are never forwarded');
    assert_equal(canonical($direct['peers'] ?? 'x'), canonical($fromArgs['peers'] ?? null), 'and the peers are still those of the target as a claude session');

    echo "A thrown exception is the handled read failure\n";
    $blocker = $root . '/not-a-dir';
    file_put_contents($blocker, 'x');
    $saved = [];
    foreach (['SIDECAR_DIR' => '/sidecars', 'SESSIONS_SQLITE_FILE' => '/sessions.sqlite', 'PUSH_SQLITE_FILE' => '/push.sqlite'] as $key => $suffix) {
        $saved[$key] = (string)getenv($key);
        putenv("{$key}={$blocker}{$suffix}");
    }
    $previousLog = ini_set('error_log', $root . '/php-error.log');
    assert_equal(['ok' => false, 'message' => 'The read failed on the host'], read_tool('list_peers', ['target' => 'claude-headless-peer1']), 'a section A tool that throws gives exactly the read-failed reply');
    ini_set('error_log', $previousLog === false ? '' : $previousLog);
    foreach ($saved as $key => $value) {
        putenv("{$key}={$value}");
    }
} finally {
    $rig->cleanup();
}

test_exit();
