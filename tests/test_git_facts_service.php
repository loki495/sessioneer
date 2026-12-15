<?php
declare(strict_types=1);

/**
 * HostAgent\Services\GitFactsService::facts regressions that the resume packet depends on: the
 * untracked count must not depend on the repository's own status.showUntrackedFiles setting, and an
 * untracked directory counts its files, not one entry. Temp repos only; nothing else is touched.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\GitFactsService;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-gitfacts-' . bin2hex(random_bytes(6));
mkdir($root . '/home', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
    'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
    'GIT_COMMITTER_NAME' => 'Fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid',
] as $key => $value) {
    putenv("{$key}={$value}");
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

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

function make_repo(string $path): string
{
    mkdir($path, 0700, true);
    git($path, 'init', '-q', '-b', 'main');
    file_put_contents($path . '/tracked.txt', "tracked\n");
    git($path, 'add', 'tracked.txt');
    git($path, 'commit', '-q', '-m', 'first');

    return $path;
}

echo "One untracked file, status.showUntrackedFiles=no in the repository\n";
$quiet = make_repo($root . '/quiet');
git($quiet, 'config', 'status.showUntrackedFiles', 'no');
file_put_contents($quiet . '/loose.txt', 'x');
assert_equal('', git($quiet, 'status', '--porcelain'), 'fixture: plain git status hides the untracked file under this setting');
$facts = GitFactsService::facts($quiet);
assert_true(is_array($facts), 'facts are returned');
assert_true(($facts['untracked'] ?? 0) >= 1, 'the untracked file is counted although the repository hides untracked files');
assert_equal(1, $facts['untracked'] ?? null, 'exactly one');
assert_equal(0, $facts['dirty'] ?? null, 'it is not a dirty tracked entry');

echo "An untracked directory counts its files\n";
$nested = make_repo($root . '/nested');
mkdir($nested . '/newdir/inner', 0700, true);
foreach (['newdir/a.txt', 'newdir/b.txt', 'newdir/inner/c.txt'] as $f) {
    file_put_contents($nested . '/' . $f, 'x');
}
assert_equal(3, GitFactsService::facts($nested)['untracked'] ?? null, 'three files in an untracked directory count as three, not one directory');
file_put_contents($nested . '/top.txt', 'x');
assert_equal(4, GitFactsService::facts($nested)['untracked'] ?? null, 'plus a top-level untracked file makes four');

echo "Both together, and ignored files stay out\n";
$both = make_repo($root . '/both');
git($both, 'config', 'status.showUntrackedFiles', 'no');
file_put_contents($both . '/.gitignore', "ignored/\n");
git($both, 'add', '.gitignore');
git($both, 'commit', '-q', '-m', 'ignore');
mkdir($both . '/newdir', 0700, true);
mkdir($both . '/ignored', 0700, true);
foreach (['newdir/a.txt', 'newdir/b.txt', 'newdir/c.txt', 'ignored/x.txt'] as $f) {
    file_put_contents($both . '/' . $f, 'x');
}
file_put_contents($both . '/tracked.txt', "changed\n");
$facts = GitFactsService::facts($both);
assert_equal([3, 1], [$facts['untracked'] ?? null, $facts['dirty'] ?? null], 'three untracked files, one modified tracked file, the ignored directory not counted');

test_exit();
