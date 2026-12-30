<?php
declare(strict_types=1);

/**
 * HostAgent\Services\ProjectStatus\ProjectGitService: read-only git facts for a project's repositories,
 * built on the same array-argv / --no-optional-locks approach as GitFactsService. All figures are checked
 * against a real temp repo built here (bare remote, clone, worktree, unmerged branch, dirty and untracked
 * files, one unpushed commit). No network, tmux, docker or real repository is touched.
 *
 * Assumed API (all static; the test pins these shapes):
 *
 *   ProjectGitService::repo(string $path, int $commits = 5): array
 *     $path may be a work-tree root, a sub-directory of it, or a linked worktree, with or without a
 *     trailing slash. Success result:
 *       ok            true
 *       path          string  the $path as given
 *       toplevel      string  realpath of the work tree containing $path (git --show-toplevel)
 *       common_dir    string  realpath of git --git-common-dir (identity of the repository)
 *       branch        ?string current branch of $path's work tree, null when detached
 *       upstream      ?string e.g. "origin/main", null when none
 *       default_branch ?string local branch the repo treats as default (origin/HEAD, else main/master)
 *       dirty         int     tracked paths with staged or unstaged changes (as GitFactsService)
 *       untracked     int     untracked entries (porcelain v2 "? " lines)
 *       unpushed      int     commits of the current branch that its upstream (or, without one, any
 *                             remote-tracking ref) lacks (as GitFactsService)
 *       commits       list of {sha: short sha, subject: string, date: ISO 8601 committer date exactly as
 *                             git %cI prints it; with a UTC committer date that is "...Z"} for the last $commits commits of HEAD, newest first
 *       unmerged      list of {branch: string, sha: short sha, date: ISO 8601, age_days: int} for local
 *                     branches not merged into default_branch, default branch excluded, sorted by
 *                     branch name; age_days = whole days since the branch tip's committer date
 *       worktrees     list of {path: realpath, branch: ?string, dirty: int, untracked: int, main: bool}
 *                     every worktree of the repository (main first, then linked ones sorted by path)
 *       message       null
 *     Failure (empty, missing or non-directory path, directory not in a git work tree, git failing):
 *       ok false, path as given, message non-empty string. Never throws.
 *
 *   ProjectGitService::repos(array $paths, int $commits = 5): array
 *     list of repo() results, one per distinct repository, in the order of first appearance in $paths.
 *     Paths whose common_dir is already seen (main checkout and its sibling worktrees, repeated paths)
 *     are dropped, the first one wins. Every path that fails yields its own degraded entry, in place;
 *     a failing path never changes or removes the entries of the others.
 *
 * Groups: figures on the main checkout, figures on a linked worktree path, unmerged branches, worktree
 * list, commit limit and parsing, path forms, degraded results, repos() de-duplication and isolation,
 * no writes (index, lock files, whole .git tree) including a control proving the check can fail.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\ProcessRunner;
use HostAgent\Services\ProjectStatus\ProjectGitService;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-project-status-git-' . bin2hex(random_bytes(6));
mkdir($root, 0700, true);
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

foreach ([
    'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
    'GIT_AUTHOR_NAME' => 'Test', 'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
    'GIT_COMMITTER_NAME' => 'Test', 'GIT_COMMITTER_EMAIL' => 'test@example.invalid', 'TZ' => 'UTC',
] as $key => $value) {
    putenv("{$key}={$value}");
}
putenv('GIT_OPTIONAL_LOCKS');

/** Runs git in $dir during setup; a failure aborts the test loudly rather than hiding behind later asserts. */
function git(string $dir, array $args, ?int $when = null): string
{
    if ($when !== null) {
        putenv('GIT_AUTHOR_DATE=@' . $when . ' +0000');
        putenv('GIT_COMMITTER_DATE=@' . $when . ' +0000');
    }
    $result = ProcessRunner::run_process(['git', '-C', $dir, ...$args]);
    putenv('GIT_AUTHOR_DATE');
    putenv('GIT_COMMITTER_DATE');

    if ($result['exit'] !== 0) {
        fwrite(STDOUT, 'SETUP FAILED: git ' . implode(' ', $args) . ': ' . $result['stderr'] . "\n");
        exit(2);
    }

    return trim($result['stdout']);
}

function commit(string $dir, string $file, string $content, string $subject, int $when): void
{
    file_put_contents($dir . '/' . $file, $content);
    git($dir, ['add', $file]);
    git($dir, ['commit', '-q', '-m', $subject], $when);
}

$now = time();
$day = 86400;
$subjects = ['base commit', "Fix \"quotes\" | pipe\ttab and unicode é ü", 'Unpushed local change'];

// Repository under test: main checkout with bare remote.
$remote = $root . '/remote.git';
$repo = $root . '/repo';
mkdir($repo, 0700, true);
git($root, ['init', '-q', '--bare', '-b', 'main', $remote]);
git($repo, ['init', '-q', '-b', 'main']);
git($repo, ['remote', 'add', 'origin', $remote]);
commit($repo, 'clean.txt', "clean\n", $subjects[0], $now - 30 * $day);
commit($repo, 'a.txt', "a\n", $subjects[1], $now - 20 * $day);
git($repo, ['push', '-q', '-u', 'origin', 'main']);
git($repo, ['remote', 'set-head', 'origin', 'main']);

// Unmerged branch with one commit ten days (and one hour) old; merged branch at main's tip.
git($repo, ['checkout', '-q', '-b', 'feature/unmerged']);
commit($repo, 'feature.txt', "f\n", 'Feature work', $now - 10 * $day - 3600);
git($repo, ['checkout', '-q', 'main']);
git($repo, ['branch', 'already-merged']);

// Linked worktree on its own branch at main's pushed tip.
$wt = $root . '/repo-wt';
git($repo, ['worktree', 'add', '-q', '-b', 'wt-branch', $wt]);
$wt = realpath($wt);

// The unpushed commit (main is now one ahead of origin/main).
commit($repo, 'b.txt', "b\n", $subjects[2], $now - $day);

// Dirty and untracked state: main has 2 dirty (one unstaged, one staged) and 2 untracked.
file_put_contents($repo . '/a.txt', "a changed\n");
file_put_contents($repo . '/staged.txt', "s\n");
git($repo, ['add', 'staged.txt']);
file_put_contents($repo . '/u1.txt', "u\n");
file_put_contents($repo . '/u2.txt', "u\n");
// Worktree has 1 dirty and 1 untracked.
file_put_contents($wt . '/a.txt', "a wt change\n");
file_put_contents($wt . '/wt-untracked.txt', "u\n");

// A second, unrelated repository with no remote at all.
$solo = $root . '/solo';
mkdir($solo, 0700, true);
git($solo, ['init', '-q', '-b', 'main']);
commit($solo, 'x.txt', "x\n", 'solo first', $now - 2 * $day);

// A plain directory that is not in any repository, and a plain file.
$plain = $root . '/plain';
mkdir($plain, 0700, true);
file_put_contents($root . '/file.txt', 'not a directory');

$repo = realpath($repo);
$solo = realpath($solo);
$commonDir = realpath($repo . '/.git');

/** repo() or repos() through a guard: a missing class gives a result no assertion accepts, never a fatal. */
function svc(string $method, mixed ...$args): mixed
{
    if (!class_exists(ProjectGitService::class)) {
        return 'class HostAgent\\Services\\ProjectStatus\\ProjectGitService is missing';
    }

    return ProjectGitService::$method(...$args);
}

/** Array result or []; keeps later key reads safe when the service is missing or misbehaves. */
function arr(mixed $value): array
{
    return is_array($value) ? $value : [];
}

/** A key's value, or a marker when the key is absent, so a present null is distinguishable from missing. */
function cell(array $row, string $key): mixed
{
    return array_key_exists($key, $row) ? $row[$key] : '<key missing>';
}

/** A UTC time as git 2.x prints %cI for a UTC committer date: a trailing Z, not +00:00. */
function utc_iso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

/** All file paths, sizes and nanosecond mtimes under $dir, plus the content hash of every index file. */
function snapshot(string $dir): array
{
    $out = ProcessRunner::run_process(['find', $dir, '-type', 'f', '-printf', '%p %s %T@' . "\n"]);
    $lines = array_filter(explode("\n", $out['stdout']), static fn (string $l): bool => $l !== '');
    sort($lines);
    $hashes = [];
    foreach ($lines as $line) {
        $file = explode(' ', $line)[0];
        if (basename($file) === 'index') {
            $hashes[$file] = sha1_file($file);
        }
    }

    return ['files' => $lines, 'index' => $hashes];
}

function lock_files(string $dir): array
{
    $out = ProcessRunner::run_process(['find', $dir, '-name', '*.lock']);
    $found = array_filter(explode("\n", $out['stdout']), static fn (string $l): bool => $l !== '');
    sort($found);

    return array_values($found);
}

// Make the index entries of one clean tracked file stale in both work trees, so any git command that is
// allowed to refresh the index would rewrite it.
touch($repo . '/clean.txt', $now + 60);
touch($wt . '/clean.txt', $now + 60);

// ---------------------------------------------------------------------------------------------------
// Group: no writes. Intent: the page polls constantly while agents work in these repos; a refreshed
// index or a leftover lock would break or stall them. Run first, before any other call can hide a write.
// ---------------------------------------------------------------------------------------------------
echo "no writes\n";
$gitDir = $repo . '/.git';
$before = snapshot($gitDir);
$locksBefore = lock_files($gitDir);
svc('repo', $repo);
svc('repo', $wt);
svc('repo', $solo);
svc('repo', $plain);
svc('repos', [$repo, $wt, $solo, $plain, $root . '/missing']);
$after = snapshot($gitDir);
$soloBefore = snapshot($solo . '/.git');
svc('repo', $solo);
assert_true(count($before['index']) >= 2, 'setup: the main index and the linked worktree index both exist');
assert_equal($before['index'], $after['index'], 'index content (main and worktree) is unchanged by repo() and repos()');
assert_equal($before['files'], $after['files'], 'every file under .git (names, sizes, nanosecond mtimes, index mtimes) is unchanged');
assert_equal([], $locksBefore, 'setup: no lock file exists before the calls');
assert_equal([], lock_files($gitDir), 'no index.lock or other *.lock is left under .git (main or worktree gitdir)');
assert_equal([], lock_files($wt), 'no lock file appears in the linked worktree directory');
assert_equal($soloBefore, snapshot($solo . '/.git'), 'a repo without a remote is also left unchanged');

// ---------------------------------------------------------------------------------------------------
// Group: main checkout figures.
// Intent: every number the card shows must match what the temp repo was built with.
// ---------------------------------------------------------------------------------------------------
echo "main checkout\n";
$r = arr(svc('repo', $repo, 3));
assert_equal(true, $r['ok'] ?? null, 'a work-tree root returns ok true');
assert_equal(null, cell($r, 'message'), 'a successful result has message null');
assert_equal($repo, $r['path'] ?? null, 'path echoes the path as given');
assert_equal($repo, $r['toplevel'] ?? null, 'toplevel is the work tree root');
assert_equal($commonDir, $r['common_dir'] ?? null, 'common_dir is the realpath of the repository .git directory');
assert_equal('main', $r['branch'] ?? null, 'branch is the checked-out branch');
assert_equal('origin/main', $r['upstream'] ?? null, 'upstream is origin/main');
assert_equal('main', $r['default_branch'] ?? null, 'default_branch comes from origin/HEAD');
assert_equal(2, $r['dirty'] ?? null, 'dirty counts one unstaged and one staged change, not untracked files');
assert_equal(2, $r['untracked'] ?? null, 'untracked counts the two untracked files');
assert_equal(1, $r['unpushed'] ?? null, 'unpushed counts the one commit origin/main lacks');

$shas = [
    git($repo, ['rev-parse', '--short', 'HEAD']),
    git($repo, ['rev-parse', '--short', 'HEAD~1']),
    git($repo, ['rev-parse', '--short', 'HEAD~2']),
];
$dates = [utc_iso($now - $day), utc_iso($now - 20 * $day), utc_iso($now - 30 * $day)];
$expectedCommits = [];
foreach ([2, 1, 0] as $i => $subjectIndex) {
    $expectedCommits[] = ['sha' => $shas[$i], 'subject' => $subjects[$subjectIndex], 'date' => $dates[$i]];
}
assert_equal($expectedCommits, $r['commits'] ?? null, 'commits: last 3, newest first, with short sha, exact subject (quotes, pipe, tab, unicode) and ISO date');

// ---------------------------------------------------------------------------------------------------
// Group: commit limit. Intent: N bounds the list; a larger N returns everything, not an error.
// ---------------------------------------------------------------------------------------------------
echo "commit limit\n";
assert_equal(1, count(arr(arr(svc('repo', $repo, 1))['commits'] ?? null)), 'N=1 returns one commit');
assert_equal($subjects[2], arr(arr(arr(svc('repo', $repo, 1))['commits'] ?? null)[0] ?? null)['subject'] ?? null, 'N=1 returns the newest commit');
assert_equal(3, count(arr(arr(svc('repo', $repo, 50))['commits'] ?? null)), 'N larger than the history returns all 3 commits');
assert_equal(3, count(arr(arr(svc('repo', $repo))['commits'] ?? null)), 'the default N (5) returns all 3 commits of this repo');
assert_equal([], arr(svc('repo', $repo, 0))['commits'] ?? null, 'N=0 returns an empty commits list');

// ---------------------------------------------------------------------------------------------------
// Group: unmerged branches. Intent: only branches with work not yet in the default branch are listed,
// with their age, so the stale list can flag forgotten ones.
// ---------------------------------------------------------------------------------------------------
echo "unmerged branches\n";
$unmerged = arr($r['unmerged'] ?? null);
assert_equal(['feature/unmerged'], array_column($unmerged, 'branch'), 'only feature/unmerged is listed: not main, not the merged branch, not wt-branch (at a merged commit)');
$feature = arr($unmerged[0] ?? null);
assert_equal(git($repo, ['rev-parse', '--short', 'feature/unmerged']), $feature['sha'] ?? null, 'unmerged entry has the short sha of the branch tip');
assert_equal(utc_iso($now - 10 * $day - 3600), $feature['date'] ?? null, 'unmerged entry has the ISO committer date of the tip');
assert_equal(10, $feature['age_days'] ?? null, 'age_days is the whole days since the tip commit (10 days and 1 hour is 10)');

// ---------------------------------------------------------------------------------------------------
// Group: worktrees. Intent: the sibling checkout is part of the repository, with its own branch and state.
// ---------------------------------------------------------------------------------------------------
echo "worktrees\n";
$trees = arr($r['worktrees'] ?? null);
assert_equal(2, count($trees), 'two worktrees are listed: the main checkout and the linked one');
assert_equal(
    ['path' => $repo, 'branch' => 'main', 'dirty' => 2, 'untracked' => 2, 'main' => true],
    arr($trees[0] ?? null),
    'first entry is the main worktree with its branch and dirtiness'
);
assert_equal(
    ['path' => $wt, 'branch' => 'wt-branch', 'dirty' => 1, 'untracked' => 1, 'main' => false],
    arr($trees[1] ?? null),
    'second entry is the linked worktree with its own branch and dirtiness'
);

// ---------------------------------------------------------------------------------------------------
// Group: linked worktree path. Intent: asking about the sibling returns its own state but the same repo.
// ---------------------------------------------------------------------------------------------------
echo "linked worktree path\n";
$w = arr(svc('repo', $wt));
assert_equal(true, $w['ok'] ?? null, 'a linked worktree path returns ok true');
assert_equal($wt, $w['toplevel'] ?? null, 'toplevel is the linked worktree root');
assert_equal($commonDir, $w['common_dir'] ?? null, 'common_dir equals the main checkout common_dir');
assert_equal('wt-branch', $w['branch'] ?? null, 'branch is the worktree branch');
assert_equal(null, cell($w, 'upstream'), 'the worktree branch has no upstream');
assert_equal(1, $w['dirty'] ?? null, 'dirty counts the worktree change only');
assert_equal(1, $w['untracked'] ?? null, 'untracked counts the worktree file only');
assert_equal(0, $w['unpushed'] ?? null, 'unpushed is 0: the branch tip is on the remote');
assert_equal($trees, $w['worktrees'] ?? null, 'the worktree list is the same whichever worktree is asked about');
assert_equal($unmerged, $w['unmerged'] ?? null, 'the unmerged list is the same whichever worktree is asked about');
assert_equal('main', $w['default_branch'] ?? null, 'default_branch is the repository default, not the worktree branch');

// ---------------------------------------------------------------------------------------------------
// Group: path forms and a repo without a remote.
// ---------------------------------------------------------------------------------------------------
echo "path forms\n";
mkdir($repo . '/sub/dir', 0700, true);
$s = arr(svc('repo', $repo . '/sub/dir'));
assert_equal(true, $s['ok'] ?? null, 'a sub-directory of a work tree returns ok true');
assert_equal($repo, $s['toplevel'] ?? null, 'a sub-directory resolves to the work tree root');
assert_equal($repo . '/sub/dir', $s['path'] ?? null, 'path echoes the sub-directory as given');
$t = arr(svc('repo', $repo . '/'));
assert_equal(true, $t['ok'] ?? null, 'a trailing slash is accepted');
assert_equal($repo . '/', $t['path'] ?? null, 'path echoes the trailing slash as given');
$o = arr(svc('repo', $solo));
assert_equal(true, $o['ok'] ?? null, 'a repository with no remote returns ok true');
assert_equal(null, cell($o, 'upstream'), 'no remote means upstream null');
assert_equal('main', $o['branch'] ?? null, 'branch is main');
assert_equal([], $o['unmerged'] ?? null, 'a repository with only its default branch has no unmerged branches');
assert_equal(1, count(arr($o['worktrees'] ?? null)), 'a repository without linked worktrees lists just its main worktree');
assert_equal(0, $o['dirty'] ?? null, 'a clean repository has dirty 0');
assert_equal(0, $o['untracked'] ?? null, 'a clean repository has untracked 0');
assert_equal(1, count(arr($o['commits'] ?? null)), 'commits has the single commit');

// ---------------------------------------------------------------------------------------------------
// Group: degraded results. Intent: one bad path says why and never throws or blocks the page.
// ---------------------------------------------------------------------------------------------------
echo "degraded\n";
foreach ([
    'a missing path' => $root . '/does-not-exist',
    'a path that is a file' => $root . '/file.txt',
    'a directory outside any repository' => $plain,
    'an empty path' => '',
] as $label => $path) {
    $d = arr(svc('repo', $path));
    assert_equal(false, $d['ok'] ?? null, "{$label}: ok false");
    assert_true(is_string($d['message'] ?? null) && trim($d['message']) !== '', "{$label}: message is a non-empty string");
    assert_equal($path, $d['path'] ?? null, "{$label}: path echoes the input");
    assert_true(!array_key_exists('commits', $d) && !array_key_exists('dirty', $d), "{$label}: no counts are present, so none can be shown as complete");
}

// ---------------------------------------------------------------------------------------------------
// Group: repos(). Intent: a project card has several paths; siblings collapse, failures stay local.
// ---------------------------------------------------------------------------------------------------
echo "repos()\n";
$missing = $root . '/missing';
$list = arr(svc('repos', [$missing, $repo, $wt, $solo, $repo . '/', $plain], 3));
assert_equal(4, count($list), 'six paths give four entries: bad, main+worktree+repeat collapsed to one, solo, bad');
assert_equal([false, true, true, false], array_column($list, 'ok'), 'entries keep the order of first appearance, with failures in place');
assert_equal([$missing, $repo, $solo, $plain], array_column($list, 'path'), 'the first path of a repository wins; the sibling worktree and the repeat are dropped');
assert_equal(true, $list[1]['ok'] ?? null, 'the main checkout entry is ok');
assert_equal(true, $list[2]['ok'] ?? null, 'the solo entry is ok');
assert_equal(arr(svc('repo', $repo, 3)), arr($list[1] ?? null), 'a repository entry equals repo() for the same path and N');
assert_equal(arr(svc('repo', $solo, 3)), arr($list[2] ?? null), 'a failure elsewhere in the list does not change another entry');
assert_true(is_string(arr($list[0] ?? null)['message'] ?? null) && ($list[0]['message'] ?? '') !== '', 'the missing path entry carries a message');
assert_true(is_string(arr($list[3] ?? null)['message'] ?? null) && ($list[3]['message'] ?? '') !== '', 'the non-git path entry carries a message');

$wtFirst = arr(svc('repos', [$wt, $repo]));
assert_equal(1, count($wtFirst), 'worktree listed before the main checkout still collapses to one entry');
assert_equal($wt, arr($wtFirst[0] ?? null)['path'] ?? null, 'the first path (the worktree) wins');
assert_equal([], svc('repos', []), 'no paths gives an empty list');
$allBad = arr(svc('repos', [$missing, $plain, $root . '/file.txt']));
assert_equal([false, false, false], array_column($allBad, 'ok'), 'all-bad paths give one degraded entry each (not collapsed together)');

// ---------------------------------------------------------------------------------------------------
// Group: control for the no-write check. Plain `git status` (allowed to take locks) must rewrite the
// stale index here; otherwise the earlier no-write assertions would pass vacuously.
// ---------------------------------------------------------------------------------------------------
echo "no-write control\n";
$indexBefore = snapshot($gitDir)['index'];
ProcessRunner::run_process(['git', '-C', $repo, 'status', '--porcelain']);
assert_true(snapshot($gitDir)['index'] !== $indexBefore, 'control: an ordinary git status refreshes the stale index, so the no-write assertions can fail');

test_exit();
