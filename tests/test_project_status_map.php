<?php
declare(strict_types=1);

/**
 * HostAgent\Services\ProjectStatus\ProjectMap: load(), resolve() and resolve_session(), the read-only map
 * from a project key (the `project <name>` tag, or a workdir basename, as InboxService::project_of yields
 * it) to a Dibs (area, group) pair, repo paths and tag aliases, read from a PHP config file
 * (PROJECTS_CONFIG_FILE, default host-agent/config/projects.php under the repo root). Each case writes its
 * own config file and real directories under an isolated temp root; nothing touches tmux, docker, the
 * network or a real Dibs, and loading must write nothing under the root.
 *
 * Groups: default path, missing/throwing/non-array file, entry defaults and shape, repo path handling
 * (home expansion, realpath, bad paths), area/group validation, duplicate repo / group / tag handling,
 * tag normalisation, known-group check, resolve() two-tier matching, resolve_session(), read-only.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use HostAgent\Services\ProjectStatus\ProjectMap;

$root = realpath(sys_get_temp_dir()) . '/sessioneer-test-project-status-map-' . bin2hex(random_bytes(6));
mkdir($root . '/home/code/homerepo', 0700, true);
foreach ([
    'HOME' => $root . '/home', 'HOME_ROOT' => $root . '/home',
    'SESSIONS_SQLITE_FILE' => $root . '/sessions.sqlite', 'PUSH_SQLITE_FILE' => $root . '/push.sqlite',
    'SIDECAR_DIR' => $root . '/sidecars', 'CACHE_DIR' => $root . '/cache',
    'TMUX_SOCKET' => $root . '/tmux.sock', 'CLAUDE_HEADLESS_SOCKET' => $root . '/mgr.sock',
    'CLAUDE_BIN' => '/nonexistent/claude', 'CODEX_BIN' => '/nonexistent/codex',
] as $key => $value) {
    putenv("{$key}={$value}");
}
foreach (['SESSIONEER_SELF', 'CODEX_THREAD_ID', 'CLAUDE_CONFIG_DIR', 'PROJECTS_CONFIG_FILE', 'SESSIONEER_REPO_ROOT'] as $key) {
    putenv($key);
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($root)));

// Real directories the configs point at.
$repos = $root . '/repos';
foreach (['a', 'b', 'c', 'd', 'sessioneer-repo', 'dibs-repo', 'x/shared', 'y/shared', 'z/dibs'] as $dir) {
    mkdir($repos . '/' . $dir, 0700, true);
}
file_put_contents($repos . '/plain-file', 'not a directory');
symlink($repos . '/a', $repos . '/a-link');
$configFile = $root . '/config/projects.php';
mkdir($root . '/config', 0700, true);

/** Writes the config file as a PHP file returning $entries, or as raw PHP source when given a string. */
function write_config(array|string $entries): void
{
    global $configFile;
    $source = is_string($entries) ? $entries : '<?php return ' . var_export($entries, true) . ';';
    file_put_contents($configFile, $source);
    putenv('PROJECTS_CONFIG_FILE=' . $configFile);
}

/** Calls a ProjectMap method; a missing class gives a result no assertion accepts, never a fatal. */
function pm(string $method, mixed ...$args): mixed
{
    if (!class_exists(ProjectMap::class)) {
        return $method === 'load'
            ? ['configured' => 'class HostAgent\\Services\\ProjectStatus\\ProjectMap is missing', 'errors' => [], 'projects' => []]
            : 'class HostAgent\\Services\\ProjectStatus\\ProjectMap is missing';
    }

    return ProjectMap::$method(...$args);
}

/** The project entry for $key from a load() result, or [] when absent. */
function proj(array $map, string $key): array
{
    $project = $map['projects'][$key] ?? null;

    return is_array($project) ? $project : [];
}

/** True when any error string in $errors contains $needle. */
function errs_have(array $errors, string $needle): bool
{
    foreach ($errors as $error) {
        if (is_string($error) && str_contains($error, $needle)) {
            return true;
        }
    }

    return false;
}

/** Like errs_have(), ignoring case (the Contract quotes a phrase, not its capitalisation). */
function errs_have_ci(array $errors, string $needle): bool
{
    foreach ($errors as $error) {
        if (is_string($error) && stripos($error, $needle) !== false) {
            return true;
        }
    }

    return false;
}

/** A sorted, comparable list of the keys of every project. */
function keys(array $map): array
{
    $keys = array_keys($map['projects'] ?? []);
    sort($keys);

    return $keys;
}

/** Snapshot of every path under $dir with size, mtime and content hash, for the read-only check. */
function tree_snapshot(string $dir): array
{
    $snapshot = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $info) {
        $path = $info->getPathname();
        $snapshot[$path] = $info->isLink()
            ? 'link:' . readlink($path)
            : ($info->isFile() ? $info->getSize() . ':' . $info->getMTime() . ':' . md5_file($path) : 'dir:' . $info->getMTime());
    }
    ksort($snapshot);

    return $snapshot;
}

// ---------------------------------------------------------------------------------------------------
// Group: default config path. With PROJECTS_CONFIG_FILE unset, the file is
// <Config::sessioneer_repo_root()>/host-agent/config/projects.php.
// ---------------------------------------------------------------------------------------------------
echo "default config path\n";
$fakeRepoRoot = $root . '/fake-repo-root';
mkdir($fakeRepoRoot . '/host-agent/config', 0700, true);
putenv('SESSIONEER_REPO_ROOT=' . $fakeRepoRoot);
putenv('PROJECTS_CONFIG_FILE');
file_put_contents(
    $fakeRepoRoot . '/host-agent/config/projects.php',
    '<?php return ' . var_export(['fromdefault' => ['area' => 2, 'group' => 19]], true) . ';'
);
$map = pm('load');
assert_equal(true, $map['configured'] ?? null, 'default path: file under the repo root is read');
assert_equal(['fromdefault'], keys($map), 'default path: the project from that file is loaded');
putenv('PROJECTS_CONFIG_FILE=' . $root . '/config/other.php');
file_put_contents($root . '/config/other.php', '<?php return ' . var_export(['fromenv' => ['area' => 2, 'group' => 20]], true) . ';');
$map = pm('load');
assert_equal(['fromenv'], keys($map), 'PROJECTS_CONFIG_FILE overrides the default path');
putenv('PROJECTS_CONFIG_FILE');
unlink($fakeRepoRoot . '/host-agent/config/projects.php');
$map = pm('load');
assert_equal(false, $map['configured'] ?? null, 'default path: no file there means not configured');
putenv('SESSIONEER_REPO_ROOT');

// ---------------------------------------------------------------------------------------------------
// Group: missing, throwing and non-array files. Nothing configured is not an error; a broken file is.
// ---------------------------------------------------------------------------------------------------
echo "missing or broken file\n";
putenv('PROJECTS_CONFIG_FILE=' . $root . '/config/does-not-exist.php');
$map = pm('load');
assert_equal(false, $map['configured'] ?? null, 'missing file: configured is false');
assert_equal([], $map['errors'] ?? null, 'missing file: no file-level errors');
assert_equal([], $map['projects'] ?? null, 'missing file: no projects');

write_config('<?php throw new RuntimeException("boom from config");');
$map = pm('load');
assert_equal(true, $map['configured'] ?? null, 'throwing file: configured is true');
assert_true(count($map['errors'] ?? []) > 0, 'throwing file: a file-level error is reported');
assert_equal([], $map['projects'] ?? null, 'throwing file: no projects');

foreach (['int' => '<?php return 5;', 'string' => '<?php return "nope";', 'null' => '<?php return null;', 'nothing' => '<?php // no return'] as $label => $source) {
    write_config($source);
    $map = pm('load');
    assert_equal(true, $map['configured'] ?? null, "non-array ({$label}) file: configured is true");
    assert_true(count($map['errors'] ?? []) > 0, "non-array ({$label}) file: a file-level error is reported");
    assert_equal([], $map['projects'] ?? null, "non-array ({$label}) file: no projects");
}

write_config('<?php return [');
$map = pm('load');
assert_equal(true, $map['configured'] ?? null, 'syntax error file: configured is true');
assert_true(count($map['errors'] ?? []) > 0, 'syntax error file: a file-level error is reported');
assert_equal([], $map['projects'] ?? null, 'syntax error file: no projects');

write_config([]);
$map = pm('load');
assert_equal(true, $map['configured'] ?? null, 'empty array file: configured is true');
assert_equal([], $map['errors'] ?? null, 'empty array file: no errors');
assert_equal([], $map['projects'] ?? null, 'empty array file: no projects');

// ---------------------------------------------------------------------------------------------------
// Group: entry shape and defaults for a fully valid project.
// ---------------------------------------------------------------------------------------------------
echo "entry shape\n";
write_config([
    'sessioneer' => ['label' => 'Sessioneer', 'area' => 2, 'group' => 19, 'repos' => [$repos . '/a', $repos . '/b'], 'tags' => ['Sess', 'se']],
    'bare' => ['area' => 3, 'group' => 7],
]);
$map = pm('load');
assert_equal(true, $map['configured'] ?? null, 'valid file: configured is true');
assert_equal([], $map['errors'] ?? null, 'valid file: no file-level errors');
assert_equal(['bare', 'sessioneer'], keys($map), 'valid file: both projects present');
assert_equal(
    ['key' => 'sessioneer', 'label' => 'Sessioneer', 'area' => 2, 'group' => 19, 'repos' => [$repos . '/a', $repos . '/b'], 'tags' => ['sess', 'se'], 'errors' => []],
    proj($map, 'sessioneer'),
    'valid project: exact shape, tags lower-cased, no errors'
);
assert_equal(
    ['key' => 'bare', 'label' => 'bare', 'area' => 3, 'group' => 7, 'repos' => [], 'tags' => [], 'errors' => []],
    proj($map, 'bare'),
    'minimal project: label defaults to the key, repos and tags default to empty'
);

// ---------------------------------------------------------------------------------------------------
// Group: repo path handling. ~/ expands against HOME_ROOT, repos are stored as realpath strings, and a
// relative, missing or non-directory path is a per-project error that leaves the other repos alone.
// ---------------------------------------------------------------------------------------------------
echo "repo paths\n";
write_config(['home' => ['area' => 2, 'group' => 19, 'repos' => ['~/code/homerepo']]]);
$map = pm('load');
assert_equal([$root . '/home/code/homerepo'], proj($map, 'home')['repos'] ?? null, '~/ expands against HOME_ROOT');
assert_equal([], proj($map, 'home')['errors'] ?? null, '~/ path to a real directory is not an error');

write_config(['links' => ['area' => 2, 'group' => 19, 'repos' => [$repos . '/a-link']]]);
$map = pm('load');
assert_equal([$repos . '/a'], proj($map, 'links')['repos'] ?? null, 'a symlink is stored as its realpath target');

write_config(['trail' => ['area' => 2, 'group' => 19, 'repos' => [$repos . '/b/../b/']]]);
$map = pm('load');
assert_equal([$repos . '/b'], proj($map, 'trail')['repos'] ?? null, 'a path with .. and a trailing slash is stored normalised');

write_config(['bad' => ['area' => 2, 'group' => 19, 'repos' => [
    $repos . '/c', 'relative/path', $repos . '/missing-dir', $repos . '/plain-file', '~/nowhere-here', $repos . '/d',
]]]);
$map = pm('load');
$bad = proj($map, 'bad');
assert_true($bad !== [], 'bad repo paths: the project is still present');
assert_equal([$repos . '/c', $repos . '/d'], $bad['repos'] ?? null, 'bad repo paths: only the valid repos remain, in order');
assert_equal(4, count($bad['errors'] ?? []), 'bad repo paths: one error per bad path');
assert_true(errs_have($bad['errors'] ?? [], 'relative/path'), 'a relative path gets an error naming it');
assert_true(errs_have($bad['errors'] ?? [], $repos . '/missing-dir'), 'a missing path gets an error naming it');
assert_true(errs_have($bad['errors'] ?? [], $repos . '/plain-file'), 'a path that is a file gets an error naming it');
assert_true(errs_have($bad['errors'] ?? [], '~/nowhere-here'), 'a missing ~/ path gets an error naming it');
assert_equal([], $map['errors'] ?? null, 'bad repo paths: no file-level error');

// ---------------------------------------------------------------------------------------------------
// Group: area/group validation. Not a positive int is a per-project error; the project stays, with 0.
// ---------------------------------------------------------------------------------------------------
echo "area and group validation\n";
foreach ([
    'zero area' => ['area' => 0, 'group' => 19],
    'negative area' => ['area' => -2, 'group' => 19],
    'string area' => ['area' => '2', 'group' => 19],
    'float area' => ['area' => 2.5, 'group' => 19],
    'null area' => ['area' => null, 'group' => 19],
    'missing area' => ['group' => 19],
] as $label => $entry) {
    write_config(['p' => $entry]);
    $p = proj(pm('load'), 'p');
    assert_true($p !== [], "{$label}: the project is still present");
    assert_equal(0, $p['area'] ?? null, "{$label}: area becomes 0");
    assert_equal(19, $p['group'] ?? null, "{$label}: the valid group is kept");
    assert_true(count($p['errors'] ?? []) > 0, "{$label}: a per-project error is reported");
}
foreach ([
    'zero group' => ['area' => 2, 'group' => 0],
    'negative group' => ['area' => 2, 'group' => -1],
    'string group' => ['area' => 2, 'group' => '19'],
    'bool group' => ['area' => 2, 'group' => true],
    'missing group' => ['area' => 2],
] as $label => $entry) {
    write_config(['p' => $entry]);
    $p = proj(pm('load'), 'p');
    assert_true($p !== [], "{$label}: the project is still present");
    assert_equal(0, $p['group'] ?? null, "{$label}: group becomes 0");
    assert_equal(2, $p['area'] ?? null, "{$label}: the valid area is kept");
    assert_true(count($p['errors'] ?? []) > 0, "{$label}: a per-project error is reported");
}
write_config(['p' => ['area' => 'x', 'group' => 'y', 'repos' => [$repos . '/a']]]);
$p = proj(pm('load'), 'p');
assert_equal([0, 0], [$p['area'] ?? null, $p['group'] ?? null], 'both bad: area and group are 0');
assert_equal([$repos . '/a'], $p['repos'] ?? null, 'both bad: valid repos are kept');

// ---------------------------------------------------------------------------------------------------
// Group: a non-array entry is a present project with an error, 0 area/group and nothing else.
// ---------------------------------------------------------------------------------------------------
echo "non-array entry\n";
write_config(['broken' => 'oops', 'fine' => ['area' => 2, 'group' => 19], 'num' => 7]);
$map = pm('load');
assert_equal(['broken', 'fine', 'num'], keys($map), 'non-array entries: every project stays present');
foreach (['broken', 'num'] as $key) {
    $p = proj($map, $key);
    assert_equal([0, 0, [], []], [$p['area'] ?? null, $p['group'] ?? null, $p['repos'] ?? null, $p['tags'] ?? null], "{$key}: area/group 0, no repos or tags");
    assert_equal($key, $p['label'] ?? null, "{$key}: label defaults to the key");
    assert_true(count($p['errors'] ?? []) > 0, "{$key}: an error is reported");
}
assert_equal([], proj($map, 'fine')['errors'] ?? null, 'a valid project beside broken ones has no errors');

// ---------------------------------------------------------------------------------------------------
// Group: duplicate repo across projects (compared by realpath). Both projects get an error naming the
// other one and lose the repo; nothing is guessed. Unrelated repos and projects are untouched.
// ---------------------------------------------------------------------------------------------------
echo "duplicate repo\n";
write_config([
    'alpha' => ['area' => 2, 'group' => 19, 'repos' => [$repos . '/a', $repos . '/c']],
    'beta' => ['area' => 2, 'group' => 20, 'repos' => [$repos . '/a-link', $repos . '/d']],
    'gamma' => ['area' => 2, 'group' => 21, 'repos' => [$repos . '/b']],
]);
$map = pm('load');
assert_equal(['alpha', 'beta', 'gamma'], keys($map), 'duplicate repo: all projects stay present');
assert_equal([$repos . '/c'], proj($map, 'alpha')['repos'] ?? null, 'duplicate repo: removed from the first project, its other repo stays');
assert_equal([$repos . '/d'], proj($map, 'beta')['repos'] ?? null, 'duplicate repo: removed from the second project (symlink = same repo), its other repo stays');
assert_true(errs_have(proj($map, 'alpha')['errors'] ?? [], 'beta'), 'duplicate repo: first project error names the other project');
assert_true(errs_have(proj($map, 'beta')['errors'] ?? [], 'alpha'), 'duplicate repo: second project error names the other project');
assert_equal([], proj($map, 'gamma')['errors'] ?? null, 'duplicate repo: an unrelated project has no errors');
assert_equal([$repos . '/b'], proj($map, 'gamma')['repos'] ?? null, 'duplicate repo: an unrelated project keeps its repo');

write_config([
    'one' => ['area' => 2, 'group' => 19, 'repos' => [$repos . '/a']],
    'two' => ['area' => 2, 'group' => 20, 'repos' => [$repos . '/a']],
    'three' => ['area' => 2, 'group' => 21, 'repos' => [$repos . '/a']],
]);
$map = pm('load');
foreach (['one', 'two', 'three'] as $key) {
    assert_equal([], proj($map, $key)['repos'] ?? null, "three-way duplicate repo: removed from {$key}");
    assert_true(count(proj($map, $key)['errors'] ?? []) > 0, "three-way duplicate repo: {$key} has an error");
}

// ---------------------------------------------------------------------------------------------------
// Group: duplicate Dibs (area, group) pair. Both projects get an error naming the other and stay present.
// ---------------------------------------------------------------------------------------------------
echo "duplicate group\n";
write_config([
    'alpha' => ['area' => 2, 'group' => 19],
    'beta' => ['area' => 2, 'group' => 19],
    'gamma' => ['area' => 3, 'group' => 19],
    'delta' => ['area' => 2, 'group' => 20],
]);
$map = pm('load');
assert_equal(['alpha', 'beta', 'delta', 'gamma'], keys($map), 'duplicate group: all projects stay present');
assert_true(errs_have(proj($map, 'alpha')['errors'] ?? [], 'beta'), 'duplicate group: first project error names the other project');
assert_true(errs_have(proj($map, 'beta')['errors'] ?? [], 'alpha'), 'duplicate group: second project error names the other project');
assert_equal([2, 19], [proj($map, 'alpha')['area'] ?? null, proj($map, 'alpha')['group'] ?? null], 'duplicate group: values are kept');
assert_equal([], proj($map, 'gamma')['errors'] ?? null, 'same group number in another area is not a duplicate');
assert_equal([], proj($map, 'delta')['errors'] ?? null, 'same area with another group is not a duplicate');

// ---------------------------------------------------------------------------------------------------
// Group: tags. Stored trimmed and lower-cased; an empty tag is an error; one alias claimed by two projects
// (compared lower-case) is an error on both and is removed from both.
// ---------------------------------------------------------------------------------------------------
echo "tags\n";
write_config(['t' => ['area' => 2, 'group' => 19, 'tags' => ['  Mixed Case  ', 'plain']]]);
$p = proj(pm('load'), 't');
assert_equal(['mixed case', 'plain'], $p['tags'] ?? null, 'tags are trimmed and lower-cased');
assert_equal([], $p['errors'] ?? null, 'valid tags: no errors');

write_config(['t' => ['area' => 2, 'group' => 19, 'tags' => ['ok', '', '   ']]]);
$p = proj(pm('load'), 't');
assert_true($p !== [], 'empty tags: the project is still present');
assert_equal(['ok'], $p['tags'] ?? null, 'empty tags: left out of the stored tags');
assert_true(count($p['errors'] ?? []) > 0, 'empty tags: an error is reported');

write_config([
    'alpha' => ['area' => 2, 'group' => 19, 'tags' => ['Shared', 'only-alpha']],
    'beta' => ['area' => 2, 'group' => 20, 'tags' => ['shared', 'only-beta']],
    'gamma' => ['area' => 2, 'group' => 21, 'tags' => ['only-gamma']],
]);
$map = pm('load');
assert_equal(['alpha', 'beta', 'gamma'], keys($map), 'duplicate tag: all projects stay present');
assert_equal(['only-alpha'], proj($map, 'alpha')['tags'] ?? null, 'duplicate tag: removed from the first project (case-insensitive)');
assert_equal(['only-beta'], proj($map, 'beta')['tags'] ?? null, 'duplicate tag: removed from the second project');
assert_true(errs_have(proj($map, 'alpha')['errors'] ?? [], 'beta'), 'duplicate tag: first project error names the other project');
assert_true(errs_have(proj($map, 'beta')['errors'] ?? [], 'alpha'), 'duplicate tag: second project error names the other project');
assert_equal([], proj($map, 'gamma')['errors'] ?? null, 'duplicate tag: an unrelated project has no errors');
assert_equal(['only-gamma'], proj($map, 'gamma')['tags'] ?? null, 'duplicate tag: an unrelated project keeps its tags');

// ---------------------------------------------------------------------------------------------------
// Group: $knownGroups. A project whose (area, group) is absent from the list gets "unknown Dibs group";
// null skips the check.
// ---------------------------------------------------------------------------------------------------
echo "known groups\n";
write_config([
    'known' => ['area' => 2, 'group' => 19],
    'unknown' => ['area' => 2, 'group' => 99],
    'wrongarea' => ['area' => 5, 'group' => 19],
]);
$known = [['area' => 2, 'group' => 19], ['area' => 3, 'group' => 7]];
$map = pm('load', $known);
assert_equal([], proj($map, 'known')['errors'] ?? null, 'known group: a listed pair has no error');
assert_true(errs_have_ci(proj($map, 'unknown')['errors'] ?? [], 'unknown Dibs group'), 'unknown group number: per-project error "unknown Dibs group"');
assert_true(errs_have_ci(proj($map, 'wrongarea')['errors'] ?? [], 'unknown Dibs group'), 'known group number in another area: per-project error');
assert_equal(['known', 'unknown', 'wrongarea'], keys($map), 'known groups: projects with errors are still returned');
$map = pm('load', null);
assert_equal([], proj($map, 'unknown')['errors'] ?? null, 'knownGroups null: the check is skipped');
$map = pm('load');
assert_equal([], proj($map, 'unknown')['errors'] ?? null, 'knownGroups omitted: the check is skipped');
$map = pm('load', []);
assert_true(errs_have_ci(proj($map, 'known')['errors'] ?? [], 'unknown Dibs group'), 'empty knownGroups list: every project is unknown');

// ---------------------------------------------------------------------------------------------------
// Group: resolve(). $map is the load() result. Tier 1 matches the project key, the lower-cased label or a
// tag alias; only when nothing matches, tier 2 matches the basename of a repo path. Exactly one project
// returns its key; none or several return null.
// ---------------------------------------------------------------------------------------------------
echo "resolve\n";
write_config([
    'sessioneer' => ['label' => 'Sessioneer', 'area' => 2, 'group' => 19, 'repos' => [$repos . '/sessioneer-repo'], 'tags' => ['sess']],
    'dibs' => ['label' => 'Dibs Tool', 'area' => 2, 'group' => 20, 'repos' => [$repos . '/dibs-repo']],
    'multi' => ['area' => 2, 'group' => 21, 'tags' => ['multi', 'm']],
    'other' => ['area' => 2, 'group' => 22, 'repos' => [$repos . '/z/dibs']],
    'amb1' => ['label' => 'Shared Name', 'area' => 2, 'group' => 23],
    'amb2' => ['area' => 2, 'group' => 24, 'tags' => ['shared name']],
    'one' => ['area' => 2, 'group' => 25, 'repos' => [$repos . '/x/shared']],
    'two' => ['area' => 2, 'group' => 26, 'repos' => [$repos . '/y/shared']],
]);
$map = pm('load');
assert_equal([], $map['errors'] ?? null, 'resolve fixture: no file-level errors');
assert_equal('sessioneer', pm('resolve', $map, 'sessioneer'), 'tier 1: matches the project key');
assert_equal('dibs', pm('resolve', $map, 'dibs tool'), 'tier 1: matches the lower-cased label');
assert_equal('sessioneer', pm('resolve', $map, 'sess'), 'tier 1: matches a tag alias');
assert_equal('multi', pm('resolve', $map, 'multi'), 'tier 1: one project matching by key and tag is still one match');
assert_equal('sessioneer', pm('resolve', $map, 'sessioneer-repo'), 'tier 2: matches the basename of a repo path');
assert_equal('dibs', pm('resolve', $map, 'dibs'), 'tier 1 wins over a tier 2 repo basename of another project');
assert_equal(null, pm('resolve', $map, 'shared name'), 'tier 1: a label and a tag alias of two projects is ambiguous (null)');
assert_equal(null, pm('resolve', $map, 'shared'), 'tier 2: the same basename in two projects is ambiguous (null)');
assert_equal(null, pm('resolve', $map, 'nothing-like-this'), 'no match: null');
assert_equal(null, pm('resolve', $map, ''), 'empty key: null');
assert_equal(null, pm('resolve', $map, 'other-thing'), 'a partial match is not a match');
assert_equal(null, pm('resolve', ['configured' => false, 'errors' => [], 'projects' => []], 'sessioneer'), 'an empty map resolves nothing');

$withError = (function () use ($repos) {
    write_config(['bad' => ['area' => 'x', 'group' => 19, 'tags' => ['badtag']]]);

    return pm('load');
})();
assert_equal('bad', pm('resolve', $withError, 'badtag'), 'a project with errors still resolves');

// ---------------------------------------------------------------------------------------------------
// Group: resolve_session(). Same matching, starting from a session row via InboxService::project_of:
// a `project <name>` tag first, else the workdir basename.
// ---------------------------------------------------------------------------------------------------
echo "resolve_session\n";
write_config([
    'sessioneer' => ['label' => 'Sessioneer', 'area' => 2, 'group' => 19, 'repos' => [$repos . '/sessioneer-repo'], 'tags' => ['sess']],
    'dibs' => ['label' => 'Dibs Tool', 'area' => 2, 'group' => 20, 'repos' => [$repos . '/dibs-repo']],
    'one' => ['area' => 2, 'group' => 25, 'repos' => [$repos . '/x/shared']],
    'two' => ['area' => 2, 'group' => 26, 'repos' => [$repos . '/y/shared']],
]);
$map = pm('load');
assert_equal('sessioneer', pm('resolve_session', $map, ['tags' => ['project Sessioneer']]), 'row with a project tag: matches the project key (case-insensitive)');
assert_equal('dibs', pm('resolve_session', $map, ['tags' => ['project Dibs Tool']]), 'row with a project tag: matches the label');
assert_equal('sessioneer', pm('resolve_session', $map, ['tags' => ['project Sess']]), 'row with a project tag: matches a tag alias');
assert_equal('sessioneer', pm('resolve_session', $map, ['tags' => ['role worker', 'project Sessioneer']]), 'row with several tags: the project tag is used');
assert_equal('sessioneer', pm('resolve_session', $map, ['workdir' => '/x/y/sessioneer-repo']), 'row with only a workdir: matches the repo basename');
assert_equal('sessioneer', pm('resolve_session', $map, ['workdir' => '/x/y/sessioneer-repo/']), 'row with a trailing-slash workdir: matches the repo basename');
assert_equal('dibs', pm('resolve_session', $map, ['workdir' => '/anywhere/dibs']), 'row with only a workdir: the basename matches a project key');
assert_equal('sessioneer', pm('resolve_session', $map, ['tags' => ['project Sessioneer'], 'workdir' => '/x/y/dibs-repo']), 'the project tag wins over the workdir');
assert_equal(null, pm('resolve_session', $map, ['workdir' => '/x/y/unknown-thing']), 'row whose workdir matches nothing: null');
assert_equal(null, pm('resolve_session', $map, ['tags' => ['project Nothing Here']]), 'row whose project tag matches nothing: null');
assert_equal(null, pm('resolve_session', $map, ['workdir' => '/p/shared']), 'row whose workdir basename is ambiguous: null');
assert_equal(null, pm('resolve_session', $map, []), 'row with neither tag nor workdir: null');
assert_equal(null, pm('resolve_session', $map, ['tags' => ['plain'], 'workdir' => '']), 'row with no project tag and an empty workdir: null');

// ---------------------------------------------------------------------------------------------------
// Group: read-only. Loading and resolving write nothing under the temp root.
// ---------------------------------------------------------------------------------------------------
echo "read only\n";
write_config([
    'sessioneer' => ['area' => 2, 'group' => 19, 'repos' => [$repos . '/a', $repos . '/a-link', '~/code/homerepo', 'relative'], 'tags' => ['s', 'S', '']],
    'dup' => ['area' => 2, 'group' => 19, 'repos' => [$repos . '/b']],
]);
$before = tree_snapshot($root);
$map = pm('load', [['area' => 2, 'group' => 19]]);
pm('resolve', $map, 'sessioneer');
pm('resolve_session', $map, ['tags' => ['project Sessioneer']]);
pm('load');
assert_equal($before, tree_snapshot($root), 'load/resolve/resolve_session create, change or delete nothing under the temp root');

test_exit();
