<?php

declare(strict_types=1);

// Same-tier quota receiver (Dibs 3016). Written from the Contract only, before the implementation.
// Covers ModelTiers (parse, fromFile, modelMatches, sourceTier, hasEntry), the same-tier walk in
// FlowDecider::decide(..., $tiers), FlowService::next (receiver keys, plan agent limit, auto-start) and
// the cross-agent model rule of receiverRequest via FlowService::rotate dry_run.
// Isolation: the routing table is an in-memory fixture (the real model-routing.md is never read), temp
// SQLite files, fake runner, fake launch, no tmux, no agent process.
// Intent notes:
//  - ModelTiers: pure parsing of the "### Model routing by work type" section; every failure is a value
//    (tiers [] plus one warning), never an exception.
//  - sourceTier never downgrades: an ambiguous model with an unknown effort takes the highest matching tier.
//  - decider: quota-triggered receivers walk the source tier's entries in rank order; entry rank beats the
//    order of the receivers; an unknown tier keeps the old first-with-room choice but is never auto-started;
//    a frontier source gets a frontier receiver that is never auto-started.
//  - next: the plan body is read once per call for both `Auto-continue:` and `Auto-continue agents:`.
//  - auto-start passes the receiver's model and effort to the launch, and only when auto_start is true.

$autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $c): void {
        foreach (['HostAgent\\' => '/../host-agent/lib/', 'App\\' => '/../src/lib/'] as $prefix => $dir) {
            $f = __DIR__ . $dir . str_replace('\\', '/', substr($c, strlen($prefix))) . '.php';
            if (str_starts_with($c, $prefix) && is_file($f)) {
                require $f;
            }
        }
    });
}
require __DIR__ . '/lib/assert.php';

$dir = sys_get_temp_dir() . '/sessioneer-test-flow-same-tier-' . getmypid();
mkdir($dir, 0700, true);
register_shutdown_function(static function () use ($dir): void {
    exec('rm -rf ' . escapeshellarg($dir));
});
putenv("PUSH_SQLITE_FILE={$dir}/push.sqlite");
putenv("SESSIONS_SQLITE_FILE={$dir}/sessions.sqlite");
putenv("SIDECAR_DIR={$dir}/sidecars");
putenv("CACHE_DIR={$dir}/cache");
putenv('SESSIONEER_CLAIMS_CMD=fake-claims');
putenv('SESSIONEER_PLAN_CMD=fake-plan-show');
putenv('CLAUDE_BIN=/fake/claude');
putenv('CODEX_BIN=/fake/codex');

use HostAgent\SessionFlow\FlowDecider;
use HostAgent\SessionFlow\FlowService;
use HostAgent\SessionFlow\ModelTiers;
use HostAgent\SessionFlow\Thresholds;
use HostAgent\Stores\SessionOfferStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

const NOW = 2_000_000;

$ROUTING = <<<'MD'
# Model routing

Text before the section.
1. claude `claude-before-section`, high
**advanced**: a tier header before the section is ignored
1. claude `claude-also-before-section`, high

### Model routing by work type

The canonical list for picking agent, model and reasoning effort.
1. claude `claude-intro-entry`, high

**mechanical**: read/search, renames, formatting. Tell every worker the same.
1. opencode `opencode/deepseek-v4.1-flash-free` (saves Claude and Codex quota)
2. opencode `opencode-go/deepseek-v4.1-flash` (when the free model has no quota)
3. codex `gpt-6-luna`, low
4. claude `claude-haiku-5-5`, low
5. opencode `opencode-go/claude-haiku-5-5`, low
6. agy `gemini-3.8-flash-low`

**balanced**: the default.
1. claude `claude-sonnet-5-5`, medium
2. codex `gpt-6.1-terra`, medium
3. opencode `openai/gpt-6.1-terra`, medium
4. agy `gemini-3.8-flash-high`
5. agy `claude-sonnet-4-6`

**advanced**: planning, architecture.
1. claude `claude-opus-5-5`, high
2. codex `gpt-6.1-sol`, high
3. opencode `openai/gpt-6.1-sol`, high
4. agy `claude-opus-4-6-thinking`

**frontier**: the hardest problems only.
1. codex `gpt-6-astra`, max
2. claude `claude-fable-5-2`, max
3. claude `claude-opus-5-5`, max

- **Personas**: bullet lines are ignored, even with `claude-bullet`, high in them.
- claude `claude-bullet-entry`, high

## Another section

**frontier**: after the section, ignored
1. claude `claude-after-section`, max
MD;

$E = static fn (string $agent, string $model, ?string $effort): array => ['agent' => $agent, 'model' => $model, 'effort' => $effort];
$TIERS = [
    ['name' => 'mechanical', 'entries' => [
        $E('opencode', 'opencode/deepseek-v4.1-flash-free', null),
        $E('opencode', 'opencode-go/deepseek-v4.1-flash', null),
        $E('codex', 'gpt-6-luna', 'low'),
        $E('claude', 'claude-haiku-5-5', 'low'),
        $E('opencode', 'opencode-go/claude-haiku-5-5', 'low'),
        $E('agy', 'gemini-3.8-flash-low', null),
    ]],
    ['name' => 'balanced', 'entries' => [
        $E('claude', 'claude-sonnet-5-5', 'medium'),
        $E('codex', 'gpt-6.1-terra', 'medium'),
        $E('opencode', 'openai/gpt-6.1-terra', 'medium'),
        $E('agy', 'gemini-3.8-flash-high', null),
        $E('agy', 'claude-sonnet-4-6', null),
    ]],
    ['name' => 'advanced', 'entries' => [
        $E('claude', 'claude-opus-5-5', 'high'),
        $E('codex', 'gpt-6.1-sol', 'high'),
        $E('opencode', 'openai/gpt-6.1-sol', 'high'),
        $E('agy', 'claude-opus-4-6-thinking', null),
    ]],
    ['name' => 'frontier', 'entries' => [
        $E('codex', 'gpt-6-astra', 'max'),
        $E('claude', 'claude-fable-5-2', 'max'),
        $E('claude', 'claude-opus-5-5', 'max'),
    ]],
];

echo "ModelTiers: class\n";
$haveTiers = class_exists(ModelTiers::class);
assert_true($haveTiers, 'HostAgent\SessionFlow\ModelTiers exists');

if ($haveTiers) {
    echo "ModelTiers::parse\n";
    $p = ModelTiers::parse($ROUTING);
    assert_equal(['tiers', 'warnings'], array_keys($p), 'parse: result keys');
    assert_equal(['mechanical', 'balanced', 'advanced', 'frontier'], array_column($p['tiers'], 'name'), 'parse: tiers in file order');
    assert_equal($TIERS, $p['tiers'], 'parse: every entry, ranked, with agent, model and effort; parentheticals ignored; effort null when absent');
    assert_equal([], $p['warnings'], 'parse: a good section has no warnings');
    assert_equal(null, $p['tiers'][0]['entries'][0]['effort'], 'parse: effort null when absent');
    assert_equal('low', $p['tiers'][0]['entries'][3]['effort'], 'parse: effort read after the comma');
    $all = [];
    foreach ($p['tiers'] as $tier) {
        foreach ($tier['entries'] as $entry) {
            $all[] = $entry['model'];
        }
    }
    foreach (['claude-before-section', 'claude-also-before-section', 'claude-intro-entry', 'claude-bullet', 'claude-bullet-entry', 'claude-after-section'] as $stray) {
        assert_true(!in_array($stray, $all, true), "parse: '$stray' (outside the section, before a tier header, or a bullet) is ignored");
    }
    assert_equal(3, count($p['tiers'][3]['entries']), 'parse: a tier header after the section ends adds nothing to frontier');

    $small = ModelTiers::parse("### Model routing by work type\n\n**Balanced**: x\n1. codex `gpt-x`, High (a note)\n2. claude `claude-y`\n");
    assert_equal([['name' => 'balanced', 'entries' => [$E('codex', 'gpt-x', 'high'), $E('claude', 'claude-y', null)]]], $small['tiers'], 'parse: tier name and effort are lowercased, trailing parenthetical ignored');

    foreach (['no section' => "# Title\n\n**advanced**: x\n1. claude `claude-opus-5-5`, high\n", 'empty string' => '', 'section without tiers' => "### Model routing by work type\n\nJust prose.\n- a bullet\n"] as $label => $md) {
        $r = ModelTiers::parse($md);
        assert_equal([], $r['tiers'], "parse: $label gives no tiers");
        assert_equal(1, count($r['warnings']), "parse: $label gives exactly one warning");
        assert_true(is_string($r['warnings'][0] ?? null) && $r['warnings'][0] !== '', "parse: $label warning is a non-empty string");
    }
    $r = ModelTiers::parse("### Model routing by work type\n**advanced**: x\n1. claude `claude-opus-5-5`, high\n");
    assert_equal(1, count($r['tiers']), 'parse: a section that ends at end of file is read');

    echo "ModelTiers::fromFile\n";
    $file = $dir . '/routing.md';
    file_put_contents($file, $ROUTING);
    assert_equal(ModelTiers::parse($ROUTING), ModelTiers::fromFile($file), 'fromFile: same result as parse of the file contents');
    $missing = $dir . '/does-not-exist/model-routing.md';
    $r = ModelTiers::fromFile($missing);
    assert_equal([], $r['tiers'], 'fromFile: a missing file gives no tiers');
    assert_equal(1, count($r['warnings']), 'fromFile: a missing file gives exactly one warning');
    assert_true(str_contains((string) ($r['warnings'][0] ?? ''), $missing), 'fromFile: the warning names the path');
    $r = ModelTiers::fromFile($dir);
    assert_equal([[], 1], [$r['tiers'], count($r['warnings'])], 'fromFile: an unreadable path (a directory) gives no tiers and one warning');
    $empty = $dir . '/empty.md';
    file_put_contents($empty, '');
    $r = ModelTiers::fromFile($empty);
    assert_equal([[], 1], [$r['tiers'], count($r['warnings'])], 'fromFile: an empty file gives no tiers and one warning');

    echo "ModelTiers::modelMatches\n";
    $mm = static fn (string $a, string $src, string $entry): bool => ModelTiers::modelMatches($a, $src, $entry);
    assert_equal(true, $mm('claude', 'claude-opus-5-5', 'claude-opus-5-5'), 'matches: exact');
    assert_equal(true, $mm('claude', 'claude-opus-5-5[1m]', 'claude-opus-5-5'), 'matches: [1m] suffix stripped');
    assert_equal(true, $mm('claude', 'CLAUDE-Opus-5-5', 'claude-opus-5-5'), 'matches: case-insensitive');
    assert_equal(true, $mm('claude', 'claude-opus-5-5', 'Claude-Opus-5-5'), 'matches: case-insensitive on the entry too');
    foreach (['opus' => 'claude-opus-5-5', 'sonnet' => 'claude-sonnet-5-5', 'haiku' => 'claude-haiku-5-5', 'fable' => 'claude-fable-5-2'] as $alias => $full) {
        assert_equal(true, $mm('claude', $alias, $full), "matches: claude alias $alias");
        assert_equal(true, $mm('claude', strtoupper($alias), $full), "matches: claude alias $alias in capitals");
    }
    assert_equal(true, $mm('claude', 'opus[1m]', 'claude-opus-5-5'), 'matches: alias with [1m]');
    assert_equal(false, $mm('claude', 'sonnet', 'claude-opus-5-5'), 'matches: alias of another family');
    assert_equal(false, $mm('claude', 'opus', 'claude-sonnet-5-5'), 'matches: opus is not sonnet');
    assert_equal(false, $mm('claude', 'opus', 'gpt-6.1-sol'), 'matches: alias against a non-claude model');
    assert_equal(false, $mm('claude', 'claude-opus-4-6', 'claude-opus-5-5'), 'matches: a different full name is not an alias match');
    assert_equal(false, $mm('claude', 'opus-5', 'claude-opus-5-5'), 'matches: only a bare alias, not a prefix, is an alias');
    assert_equal(false, $mm('codex', 'opus', 'claude-opus-5-5'), 'matches: the alias rule is for agent claude only (codex)');
    assert_equal(false, $mm('opencode', 'opus', 'claude-opus-5-5'), 'matches: the alias rule is for agent claude only (opencode)');
    assert_equal(true, $mm('codex', 'gpt-6.1-sol', 'gpt-6.1-sol'), 'matches: other agents match exactly');
    assert_equal(true, $mm('codex', 'GPT-6.1-SOL[1m]', 'gpt-6.1-sol'), 'matches: other agents ignore case and [1m]');
    assert_equal(false, $mm('codex', 'gpt-6.1', 'gpt-6.1-sol'), 'matches: other agents never match by prefix');

    echo "ModelTiers::sourceTier\n";
    $st = static fn (string $a, ?string $m, ?string $e = null): ?string => ModelTiers::sourceTier($TIERS, $a, $m, $e);
    assert_equal('balanced', $st('claude', 'claude-sonnet-5-5', 'medium'), 'tier: a single match');
    assert_equal('balanced', $st('claude', 'sonnet', 'high'), 'tier: a single match by alias ignores a different effort');
    assert_equal('mechanical', $st('claude', 'claude-haiku-5-5', 'low'), 'tier: haiku is mechanical');
    assert_equal('mechanical', $st('codex', 'gpt-6-luna', 'high'), 'tier: codex luna is mechanical whatever the effort');
    assert_equal('balanced', $st('agy', 'claude-sonnet-4-6'), 'tier: agy claude-sonnet-4-6 is balanced (agent must match)');
    assert_equal('advanced', $st('claude', 'opus', 'high'), 'tier: opus with high is advanced');
    assert_equal('advanced', $st('claude', 'claude-opus-5-5[1m]', 'high'), 'tier: full opus name with [1m] and high is advanced');
    assert_equal('frontier', $st('claude', 'opus', 'max'), 'tier: opus with max is frontier');
    assert_equal('frontier', $st('claude', 'opus', null), 'tier: opus with no effort takes the highest tier, never a downgrade');
    assert_equal('frontier', $st('claude', 'opus', 'medium'), 'tier: opus with an effort no entry lists takes the highest tier');
    assert_equal('frontier', $st('claude', 'claude-fable-5-2', 'max'), 'tier: fable is frontier');
    assert_equal('advanced', $st('codex', 'gpt-6.1-sol', 'high'), 'tier: codex sol is advanced');
    assert_equal('frontier', $st('codex', 'gpt-6-astra', 'max'), 'tier: codex astra is frontier');
    assert_equal(null, $st('claude', 'claude-opus-4-1', 'high'), 'tier: an unlisted model is unknown');
    assert_equal(null, $st('claude', null, 'high'), 'tier: no model is unknown');
    assert_equal(null, $st('claude', '', 'high'), 'tier: an empty model is unknown');
    assert_equal(null, $st('gemini', 'claude-opus-5-5', 'high'), 'tier: an unknown agent is unknown');
    assert_equal(null, $st('codex', 'opus', 'high'), 'tier: the alias rule does not apply to codex');
    assert_equal(null, ModelTiers::sourceTier([], 'claude', 'claude-opus-5-5', 'high'), 'tier: no tiers is unknown');

    echo "ModelTiers::hasEntry\n";
    assert_equal(true, ModelTiers::hasEntry($TIERS, 'codex', 'gpt-6.1-sol'), 'hasEntry: a listed model');
    assert_equal(true, ModelTiers::hasEntry($TIERS, 'codex', 'GPT-6.1-SOL[1m]'), 'hasEntry: case-insensitive, [1m] stripped');
    assert_equal(true, ModelTiers::hasEntry($TIERS, 'claude', 'claude-opus-5-5'), 'hasEntry: claude opus is listed (advanced and frontier)');
    assert_equal(true, ModelTiers::hasEntry($TIERS, 'codex', 'gpt-6-luna'), 'hasEntry: a mechanical entry counts too');
    assert_equal(false, ModelTiers::hasEntry($TIERS, 'codex', 'gpt-9'), 'hasEntry: an unlisted model');
    assert_equal(false, ModelTiers::hasEntry($TIERS, 'claude', 'opus'), 'hasEntry: exact model, so a bare alias is not an entry');
    assert_equal(false, ModelTiers::hasEntry($TIERS, 'codex', 'claude-opus-5-5'), 'hasEntry: the agent must own the entry');
    assert_equal(false, ModelTiers::hasEntry($TIERS, 'codex', 'gpt-6.1'), 'hasEntry: no prefix match');
    assert_equal(false, ModelTiers::hasEntry([], 'codex', 'gpt-6.1-sol'), 'hasEntry: no tiers');
}

echo "FlowDecider::decide with tiers\n";
$defaults = Thresholds::fromFile($dir . '/none.conf');
$src = static fn (?string $model, ?string $effort, string $agent = 'claude', string $profile = 'work'): array => [
    'source' => ['session' => 'cc-a', 'agent' => $agent, 'profile' => $profile, 'status' => 'idle', 'model' => $model, 'effort' => $effort],
    'context_tokens' => 20000,
    'idle_seconds' => 60,
    'quota' => ['session_pct' => 95, 'week_pct' => 10, 'resets_at' => NOW + 5000],
];
$room = ['session_pct' => 10, 'week_pct' => 10];
$full = ['session_pct' => 80, 'week_pct' => 10];
$decide = static fn (array $f, array $map, array $tiers): array => FlowDecider::decide($f, $map, $defaults, null, NOW, $tiers);
$get = static fn (?array $a, string $k): mixed => is_array($a) && array_key_exists($k, $a) ? $a[$k] : 'MISSING';
$shape = static fn (?array $r): array => $r === null ? [] : [$r['key'], $r['agent'], $r['profile'], $get($r, 'model'), $get($r, 'effort'), $get($r, 'tier'), $get($r, 'auto_start')];

$r = $decide($src('opus', 'high'), ['codex/default' => $room, 'claude/personal' => $room], $TIERS);
assert_equal('ROTATE', $r['state'], 'same tier: ROTATE');
assert_equal(['claude/personal', 'claude', 'personal', 'claude-opus-5-5', 'high', 'advanced', true], $shape($r['receiver']), 'advanced source: entry rank beats receivers order, receiver carries model, effort, tier, auto_start');
$keys = array_keys($r['receiver']);
sort($keys);
assert_equal(['agent', 'auto_start', 'effort', 'key', 'model', 'profile', 'tier'], $keys, 'receiver has exactly the seven keys');

$r = $decide($src('opus', 'high'), ['codex/default' => $room, 'claude/personal' => $full], $TIERS);
assert_equal(['codex/default', 'codex', 'default', 'gpt-6.1-sol', 'high', 'advanced', true], $shape($r['receiver']), 'advanced source, claude full: next entry, codex gpt-6.1-sol high');

$r = $decide($src('opus', 'high'), ['claude/personal' => $full, 'claude/q' => ['session_pct' => 10, 'week_pct' => 80]], $TIERS);
assert_equal(['PARK', null], [$r['state'], $r['receiver']], 'nothing with room: PARK and no receiver');
assert_true(str_ends_with((string) $r['why'], 'and no same-tier receiver has room'), 'PARK why ends with "and no same-tier receiver has room" (' . $r['why'] . ')');
assert_true(str_starts_with((string) $r['why'], 'quota at 95%'), 'PARK why keeps the quota why first');

$r = $decide($src('opus', 'high'), [], $TIERS);
assert_equal(['PARK', null], [$r['state'], $r['receiver']], 'empty map: PARK');
assert_true(str_ends_with((string) $r['why'], 'and no same-tier receiver has room'), 'empty map: same-tier why');

$r = $decide($src('opus', 'high'), ['opencode/default' => $room], $TIERS);
assert_equal(['PARK', null], [$r['state'], $r['receiver']], 'only an opencode account has room: its entry is skipped, PARK');

$r = $decide($src('opus', 'high'), ['claude/personal' => $room, 'codex/default' => $room, 'claude/q' => $room], $TIERS);
assert_true(!in_array($r['receiver']['model'] ?? '', ['claude-sonnet-5-5', 'gpt-6.1-terra', 'claude-haiku-5-5', 'gpt-6-luna'], true), 'advanced source never gets a balanced or mechanical model');

$r = $decide($src('claude-sonnet-5-5', 'medium'), ['codex/default' => $full, 'claude/personal' => $room], $TIERS);
assert_equal(['claude/personal', 'claude', 'personal', 'claude-sonnet-5-5', 'medium', 'balanced', true], $shape($r['receiver']), 'balanced source: claude sonnet medium');
$r = $decide($src('claude-sonnet-5-5', 'medium'), ['codex/default' => $room, 'claude/personal' => $full], $TIERS);
assert_equal(['codex/default', 'codex', 'default', 'gpt-6.1-terra', 'medium', 'balanced', true], $shape($r['receiver']), 'balanced source, claude full: codex terra medium');
$r = $decide($src('claude-sonnet-5-5', 'medium'), ['opencode/default' => $room], $TIERS);
assert_equal('PARK', $r['state'], 'balanced source with only opencode room: PARK');

$r = $decide($src('claude-haiku-5-5', 'low'), ['claude/personal' => $room, 'codex/default' => $room], $TIERS);
assert_equal(['codex/default', 'codex', 'default', 'gpt-6-luna', 'low', 'mechanical', true], $shape($r['receiver']), 'mechanical source: entry rank puts codex luna before claude haiku');
$r = $decide($src('claude-haiku-5-5', 'low'), ['claude/personal' => $room], $TIERS);
assert_equal(['claude/personal', 'claude', 'personal', 'claude-haiku-5-5', 'low', 'mechanical', true], $shape($r['receiver']), 'mechanical source, only claude has room: claude haiku low');

$r = $decide($src('gpt-6.1-sol', 'high', 'codex', 'default'), ['claude/personal' => $room, 'codex/q' => $room], $TIERS);
assert_equal(['claude/personal', 'claude', 'personal', 'claude-opus-5-5', 'high', 'advanced', true], $shape($r['receiver']), 'codex advanced source gets the claude advanced entry');

$r = $decide($src('opus', 'max'), ['claude/personal' => $room, 'codex/default' => $room], $TIERS);
assert_equal(['codex/default', 'codex', 'default', 'gpt-6-astra', 'max', 'frontier', false], $shape($r['receiver']), 'frontier source: frontier walk, auto_start false');
$r = $decide($src('opus', 'max'), ['claude/personal' => $room, 'codex/default' => $full], $TIERS);
assert_equal(['claude/personal', 'claude', 'personal', 'claude-fable-5-2', 'max', 'frontier', false], $shape($r['receiver']), 'frontier source, codex full: claude fable max, auto_start false');
$r = $decide($src('opus', null), ['claude/personal' => $room], $TIERS);
assert_equal('frontier', $r['receiver']['tier'] ?? null, 'opus with an unknown effort is treated as frontier, never downgraded');
assert_equal(false, $r['receiver']['auto_start'] ?? null, 'opus with an unknown effort: auto_start false');
$r = $decide($src('opus', 'max'), [], $TIERS);
assert_equal('PARK', $r['state'], 'frontier source, nothing with room: PARK');
assert_true(str_ends_with((string) $r['why'], 'and no same-tier receiver has room'), 'frontier PARK uses the same-tier why');

foreach (['unlisted model' => $src('mystery-model', 'high'), 'null model' => $src(null, null), 'unknown effort-less alias' => $src('mystery', null)] as $label => $facts) {
    $r = $decide($facts, ['codex/default' => $room, 'claude/personal' => $room], $TIERS);
    assert_equal('ROTATE', $r['state'], "unknown tier ($label): ROTATE");
    assert_equal(['codex/default', 'codex', 'default', null, null, null, false], $shape($r['receiver']), "unknown tier ($label): first account with room, model, effort and tier null, auto_start false");
    $keys = array_keys($r['receiver']);
    sort($keys);
    assert_equal(['agent', 'auto_start', 'effort', 'key', 'model', 'profile', 'tier'], $keys, "unknown tier ($label): the same seven keys");
}
$r = $decide($src('mystery-model', 'high'), ['codex/default' => $full, 'claude/personal' => $room], $TIERS);
assert_equal('claude/personal', $r['receiver']['key'] ?? null, 'unknown tier: skips an account without room');
$r = $decide($src('mystery-model', 'high'), ['codex/default' => $full], $TIERS);
assert_equal('PARK', $r['state'], 'unknown tier, nothing with room: PARK');
assert_true(str_ends_with((string) $r['why'], 'and no receiver has room') && !str_contains((string) $r['why'], 'same-tier'), 'unknown tier PARK keeps the existing "and no receiver has room"');

$r = $decide($src('opus', 'high'), ['codex/default' => $room, 'claude/personal' => $room], []);
assert_equal(['codex/default', 'codex', 'default', null, null, null, false], $shape($r['receiver']), 'tiers [] behaves as an unknown tier');
$r = FlowDecider::decide($src('opus', 'high'), ['codex/default' => $room, 'claude/personal' => $room], $defaults, null, NOW);
assert_equal(['codex/default', 'codex', 'default', null, null, null, false], $shape($r['receiver']), 'the tiers argument defaults to an unknown tier');

$ctx = $src('opus', 'high');
$ctx['context_tokens'] = 260000;
$ctx['quota'] = ['session_pct' => 10, 'week_pct' => 10, 'resets_at' => null];
$r = $decide($ctx, ['claude/personal' => $room], $TIERS);
assert_equal(['ROTATE', null], [$r['state'], $r['receiver']], 'a context rotate still has no receiver');

echo "FlowService::next\n";
$UUID = '11111111-1111-4111-8111-111111111111';
$sessions = [
    'src-adv' => ['opus', 'high'],
    'src-fr' => ['opus', 'max'],
    'src-unk' => ['mystery-model', 'high'],
    'src-nomodel' => [null, null],
];
$seed = static function () use ($sessions, $UUID): void {
    foreach (array_keys($sessions) as $name) {
        SidecarStore::write_sidecar($name, ['workdir' => '/w/' . $name, 'agent_session_id' => $UUID, 'agent' => 'claude', 'runtime' => 'headless', 'profile' => 'work']);
        SessionStatusStore::write_status($name, ['status' => 'idle', 'mode' => 'plan']);
    }
};
$reset = static function () use ($dir, $seed): void {
    foreach (glob($dir . '/*.sqlite*') ?: [] as $f) {
        @unlink($f);
    }
    SqliteDb::reset_connections_for_tests();
    $seed();
};
$rooms = [
    'claude/work' => ['session_pct' => 95, 'week_pct' => 10, 'resets_at' => NOW + 5000],
    'claude/personal' => ['session_pct' => 10, 'week_pct' => 10, 'resets_at' => NOW + 5000],
    'codex/default' => ['session_pct' => 10, 'week_pct' => 10, 'resets_at' => NOW + 5000],
];
/**
 * @param array<string, mixed> $o plan (runner reply), receivers, quotas, tiers (shape array, callable, or 'absent'), launch
 * @return array{0: array<string, mixed>, 1: object}
 */
$make = static function (array $o = []) use ($sessions, $rooms, $dir, $TIERS): array {
    $log = new stdClass();
    $log->launch = [];
    $log->runner = [];
    $log->tiers = 0;
    $quotas = $o['quotas'] ?? $rooms;
    $n = 0;
    $tiers = array_key_exists('tiers', $o) ? $o['tiers'] : ['tiers' => $TIERS, 'warnings' => []];
    $deps = [
        'clock' => static fn (): int => NOW,
        'facts' => static function (string $s, array $row) use ($sessions): ?array {
            if (!isset($sessions[$s])) {
                return null;
            }
            return [
                'context_tokens' => 20000,
                'idle_seconds' => 60,
                'source' => ['agent' => 'claude', 'profile' => 'work', 'status' => 'idle', 'model' => $sessions[$s][0], 'effort' => $sessions[$s][1]],
            ];
        },
        'quota' => static fn (string $k): ?array => $quotas[$k] ?? null,
        'receivers' => $o['receivers'] ?? ['codex/default', 'claude/personal'],
        'thresholds' => Thresholds::fromFile($dir . '/none.conf'),
        'sessions' => static fn (): array => ['src-adv'],
        'launch' => static function (array $req) use ($log, &$n, $o): array {
            $log->launch[] = $req;
            if (isset($o['launch'])) {
                return $o['launch']($req);
            }
            $n++;
            $name = 'recv-' . $n;
            SidecarStore::write_sidecar($name, ['workdir' => $req['workdir'] ?? null, 'agent' => $req['agent'] ?? 'claude', 'runtime' => 'headless']);
            return ['ok' => true, 'name' => $name, 'message' => ''];
        },
        'runner' => static function (string $command, string $arg) use ($log, $o): array {
            $log->runner[] = [$command, $arg];
            if ($command === 'fake-claims') {
                return ['exit' => 0, 'stdout' => '[]'];
            }
            return $o['plan'] ?? ['exit' => 0, 'stdout' => "# Plan\n\nAuto-continue: on\n"];
        },
    ];
    if ($tiers !== 'absent') {
        $deps['tiers'] = is_callable($tiers) ? $tiers : static function () use ($tiers, $log): array {
            $log->tiers++;
            return $tiers;
        };
    }
    return [$deps, $log];
};
$planCalls = static fn (object $log): int => count(array_filter($log->runner, static fn (array $c): bool => $c[0] === 'fake-plan-show'));
$recv = static fn (array $r): array => [$r['receiver']['key'] ?? null, $get($r['receiver'] ?? null, 'model'), $get($r['receiver'] ?? null, 'effort'), $get($r['receiver'] ?? null, 'tier'), $get($r['receiver'] ?? null, 'auto_start')];

$reset();
[$deps, $log] = $make();
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_equal('ROTATE', $r['state'] ?? null, 'next: quota rotate');
assert_equal(['claude/personal', 'claude-opus-5-5', 'high', 'advanced', true], $recv($r), 'next: the receiver carries model, effort, tier and auto_start');
assert_equal('claude', $r['receiver']['agent'] ?? null, 'next: receiver agent');
assert_equal('personal', $r['receiver']['profile'] ?? null, 'next: receiver profile');

$reset();
[$deps] = $make(['quotas' => ['claude/personal' => ['session_pct' => 85, 'week_pct' => 10, 'resets_at' => null]] + $rooms]);
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_equal(['codex/default', 'gpt-6.1-sol', 'high', 'advanced', true], $recv($r), 'next: claude/personal full, so the codex advanced entry');

$reset();
[$deps] = $make(['receivers' => ['claude/work', 'claude/personal']]);
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_equal('claude/personal', $r['receiver']['key'] ?? null, 'next: the source account is never its own receiver');

$reset();
[$deps] = $make(['quotas' => ['claude/personal' => $full, 'codex/default' => $full] + $rooms]);
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_equal(['PARK', null], [$r['state'] ?? null, $get($r, 'receiver')], 'next: nothing with room is PARK');
assert_true(str_ends_with((string) ($r['why'] ?? ''), 'and no same-tier receiver has room'), 'next: PARK why names the missing same-tier receiver');

$reset();
[$deps] = $make();
$r = FlowService::next(['session' => 'src-fr'], $deps);
assert_equal(['codex/default', 'gpt-6-astra', 'max', 'frontier', false], $recv($r), 'next: frontier source gets a frontier receiver, auto_start false');

foreach (['src-unk' => 'unlisted model', 'src-nomodel' => 'no model'] as $name => $label) {
    $reset();
    [$deps] = $make();
    $r = FlowService::next(['session' => $name], $deps);
    assert_equal(['codex/default', null, null, null, false], $recv($r), "next: unknown tier ($label): first account with room, no model, auto_start false");
}
$reset();
[$deps] = $make(['tiers' => ['tiers' => [], 'warnings' => ['model routing: section missing']]]);
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_equal(['codex/default', null, null, null, false], $recv($r), 'next: tiers [] behaves as an unknown tier');
assert_true(in_array('model routing: section missing', $r['warnings'] ?? [], true), 'next: the tier warning appears in warnings');
$reset();
[$deps] = $make(['tiers' => 'absent']);
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_equal(['codex/default', null, null, null, false], $recv($r), 'next: an absent tiers dep behaves as an unknown tier');
assert_true(!in_array('model routing: section missing', $r['warnings'] ?? [], true), 'next: an absent tiers dep adds no tier warning');
$reset();
[$deps] = $make();
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_true(!in_array('model routing: section missing', $r['warnings'] ?? [], true), 'next: good tiers add no warning');

echo "FlowService::next plan agent limit\n";
$withPlan = static fn (string $body, array $o = []): array => $make(['plan' => ['exit' => 0, 'stdout' => $body]] + $o);
$noClaude = ['quotas' => ['claude/personal' => $full] + $rooms];
$ask = ['session' => 'src-adv', 'plan_id' => '3011'];

$reset();
[$deps, $log] = $withPlan("# Plan\n\nAuto-continue agents: claude\n", $noClaude);
$r = FlowService::next($ask, $deps);
assert_equal(['claude'], $get($r, 'auto_continue_agents'), 'limit: the reply carries auto_continue_agents');
assert_equal(['PARK', null], [$r['state'] ?? null, $get($r, 'receiver')], 'limit: claude only and only codex has room is PARK');
assert_equal(1, $planCalls($log), 'limit: the plan command ran once');
assert_equal([['fake-plan-show', '3011']], array_values(array_filter($log->runner, static fn (array $c): bool => $c[0] === 'fake-plan-show')), 'limit: the plan command got the plan id');

$reset();
[$deps, $log] = $withPlan("Auto-continue agents: claude\n", ['quotas' => ['claude/personal' => $room] + $rooms]);
$r = FlowService::next($ask, $deps);
assert_equal('claude/personal', $r['receiver']['key'] ?? null, 'limit: claude only, claude has room: claude receiver');

$reset();
[$deps, $log] = $withPlan("Auto-continue agents: codex\n");
$r = FlowService::next($ask, $deps);
assert_equal(['codex/default', 'gpt-6.1-sol', 'high', 'advanced', true], $recv($r), 'limit: codex only: the codex entry despite a higher claude entry');
assert_equal(['codex'], $r['auto_continue_agents'] ?? null, 'limit: codex only is reported');

$reset();
[$deps, $log] = $withPlan("AUTO-CONTINUE AGENTS: Claude, Codex\n");
$r = FlowService::next($ask, $deps);
$listed = $r['auto_continue_agents'] ?? [];
sort($listed);
assert_equal(['claude', 'codex'], $listed, 'limit: two names on one line, case-insensitive');
assert_equal('claude/personal', $r['receiver']['key'] ?? null, 'limit: both allowed: rank decides');

$reset();
[$deps, $log] = $withPlan("Auto-continue agents: claude, codex\nbody\nAuto-continue agents: codex\n");
$r = FlowService::next($ask, $deps);
assert_equal(['codex'], $r['auto_continue_agents'] ?? null, 'limit: several lines intersect');
assert_equal('codex/default', $r['receiver']['key'] ?? null, 'limit: the intersection decides the receiver');

$reset();
[$deps, $log] = $withPlan("Auto-continue agents: claude\nAuto-continue agents: codex\n");
$r = FlowService::next($ask, $deps);
assert_equal([], $get($r, 'auto_continue_agents'), 'limit: disjoint lines give an empty list, not no limit');
assert_equal(['PARK', null], [$r['state'] ?? null, $get($r, 'receiver')], 'limit: an empty result means no receiver');

$reset();
[$deps, $log] = $withPlan("Auto-continue agents: claude, gemini\n");
$r = FlowService::next($ask, $deps);
assert_equal(['claude'], $get($r, 'auto_continue_agents'), 'limit: unknown names are ignored');
$reset();
[$deps, $log] = $withPlan("Auto-continue agents: gemini, opencode\n");
$r = FlowService::next($ask, $deps);
assert_equal([], $get($r, 'auto_continue_agents'), 'limit: only unknown names gives an empty list');
assert_equal(['PARK', null], [$r['state'] ?? null, $get($r, 'receiver')], 'limit: only unknown names means no receiver');

$reset();
[$deps, $log] = $withPlan("```\nAuto-continue agents: claude\n```\n");
$r = FlowService::next($ask, $deps);
assert_equal(null, $get($r, 'auto_continue_agents'), 'limit: a line inside a code fence is ignored, so no limit');
assert_equal('claude/personal', $r['receiver']['key'] ?? null, 'limit: no limit leaves the normal choice');
$reset();
[$deps, $log] = $withPlan("```text\nAuto-continue agents: claude\n```\nAuto-continue agents: codex\n");
$r = FlowService::next($ask, $deps);
assert_equal(['codex'], $get($r, 'auto_continue_agents'), 'limit: only the line outside the fence counts');

$reset();
[$deps, $log] = $withPlan("# Plan\nnothing about agents\n");
$r = FlowService::next($ask, $deps);
assert_equal(null, $get($r, 'auto_continue_agents'), 'limit: no line means no limit (null)');

foreach (['exit non-zero' => ['exit' => 1, 'stdout' => "Auto-continue agents: claude\n"], 'empty output' => ['exit' => 0, 'stdout' => '']] as $label => $plan) {
    $reset();
    [$deps, $log] = $make(['plan' => $plan] + $noClaude);
    $r = FlowService::next($ask, $deps);
    assert_equal(null, $get($r, 'auto_continue_agents'), "limit: plan read failure ($label) means no limit");
    assert_equal('codex/default', $r['receiver']['key'] ?? null, "limit: plan read failure ($label): the codex receiver is still chosen");
    assert_equal(1, $planCalls($log), "limit: plan read failure ($label): the command ran once");
}
$reset();
putenv('SESSIONEER_PLAN_CMD');
[$deps, $log] = $make($noClaude);
$r = FlowService::next($ask, $deps);
assert_equal(null, $get($r, 'auto_continue_agents'), 'limit: the plan command unset means no limit');
assert_equal('codex/default', $r['receiver']['key'] ?? null, 'limit: the plan command unset: codex receiver');
putenv('SESSIONEER_PLAN_CMD=fake-plan-show');

$reset();
[$deps, $log] = $make();
$r = FlowService::next(['session' => 'src-adv'], $deps);
assert_true(array_key_exists('auto_continue_agents', $r), 'limit: the key is present without a plan id');
assert_equal(null, $get($r, 'auto_continue_agents'), 'limit: no plan id means no limit');
assert_equal(0, $planCalls($log), 'limit: no plan id, no plan command');

$reset();
[$deps, $log] = $withPlan("Auto-continue: on\nAuto-continue agents: claude\n", ['quotas' => ['claude/personal' => $room] + $rooms]);
$r = FlowService::next($ask, $deps);
assert_equal([true, ['claude']], [$r['auto_continue'] ?? null, $r['auto_continue_agents'] ?? null], 'limit: the Auto-continue: on parse is unchanged beside an agents line');
assert_equal(1, $planCalls($log), 'limit: one plan command call serves both parses');

echo "FlowService::next auto-start\n";
$gates = ['session' => 'src-adv', 'post' => true, 'plan_id' => '3011', 'no_gates' => true];
$onlyOn = "Auto-continue: on\n";

$reset();
[$deps, $log] = $withPlan($onlyOn);
$r = FlowService::next($gates, $deps);
assert_equal([true, true], [$r['auto_continue'] ?? null, $r['auto_continued'] ?? null], 'auto-start: same-tier receiver is started');
assert_equal(1, count($log->launch), 'auto-start: exactly one launch');
$l = $log->launch[0] ?? [];
assert_equal(['claude', 'personal', 'claude-opus-5-5', 'high'], [$l['agent'] ?? null, $l['profile'] ?? null, $l['model'] ?? null, $l['effort'] ?? null], 'auto-start: the launch carries the receiver model and effort');
assert_equal(1, $planCalls($log), 'auto-start: the plan command ran once for the whole call');

$reset();
[$deps, $log] = $withPlan($onlyOn, ['quotas' => ['claude/personal' => $full] + $rooms]);
$r = FlowService::next($gates, $deps);
$l = $log->launch[0] ?? [];
assert_equal([true, 'codex', 'gpt-6.1-sol', 'high'], [$r['auto_continued'] ?? null, $l['agent'] ?? null, $l['model'] ?? null, $l['effort'] ?? null], 'auto-start: a cross-agent receiver is launched with its listed model and effort');

$reset();
[$deps, $log] = $withPlan($onlyOn);
$r = FlowService::next(['session' => 'src-unk'] + $gates, $deps);
assert_equal([false, 0], [$r['auto_continued'] ?? null, count($log->launch)], 'auto-start: unknown tier starts nothing');
assert_contains('source tier unknown', (string) ($r['auto_continue_note'] ?? ''), 'auto-start: unknown tier note');
assert_equal('ROTATE', $r['state'] ?? null, 'auto-start: unknown tier keeps the ROTATE decision');
assert_equal('codex/default', $r['receiver']['key'] ?? null, 'auto-start: unknown tier still names an account to ask Andres about');
assert_true(SessionOfferStore::get('src-unk', NOW) !== null, 'auto-start: unknown tier posts the normal ROTATE offer');

$reset();
[$deps, $log] = $withPlan($onlyOn);
$r = FlowService::next(['session' => 'src-nomodel'] + $gates, $deps);
assert_equal([false, 0], [$r['auto_continued'] ?? null, count($log->launch)], 'auto-start: a source with no model starts nothing');
assert_contains('source tier unknown', (string) ($r['auto_continue_note'] ?? ''), 'auto-start: no model note');

$reset();
[$deps, $log] = $withPlan($onlyOn);
$r = FlowService::next(['session' => 'src-fr'] + $gates, $deps);
assert_equal([false, 0], [$r['auto_continued'] ?? null, count($log->launch)], 'auto-start: a frontier source starts nothing');
assert_contains('frontier needs Andres', (string) ($r['auto_continue_note'] ?? ''), 'auto-start: frontier note');
assert_equal('frontier', $r['receiver']['tier'] ?? null, 'auto-start: the frontier receiver is still reported');
assert_true(SessionOfferStore::get('src-fr', NOW) !== null, 'auto-start: frontier posts the normal ROTATE offer');

$reset();
[$deps, $log] = $withPlan($onlyOn, ['tiers' => ['tiers' => [], 'warnings' => ['w']]]);
$r = FlowService::next($gates, $deps);
assert_equal([false, 0], [$r['auto_continued'] ?? null, count($log->launch)], 'auto-start: tiers [] starts nothing');
assert_contains('source tier unknown', (string) ($r['auto_continue_note'] ?? ''), 'auto-start: tiers [] note');

$reset();
[$deps, $log] = $withPlan($onlyOn, ['tiers' => 'absent']);
$r = FlowService::next($gates, $deps);
assert_equal([false, 0], [$r['auto_continued'] ?? null, count($log->launch)], 'auto-start: an absent tiers dep starts nothing');

$reset();
[$deps, $log] = $withPlan("Auto-continue: off\n");
$r = FlowService::next($gates, $deps);
assert_equal([false, 0], [$r['auto_continued'] ?? null, count($log->launch)], 'auto-start: Auto-continue off still starts nothing with a same-tier receiver');

$reset();
[$deps, $log] = $withPlan("Auto-continue: on\nAuto-continue agents: codex\n", ['quotas' => ['claude/personal' => $full] + $rooms]);
$r = FlowService::next($gates, $deps);
$l = $log->launch[0] ?? [];
assert_equal(['codex', 'gpt-6.1-sol'], [$l['agent'] ?? null, $l['model'] ?? null], 'auto-start: the agent limit and the model both reach the launch');

echo "FlowService::rotate receiverRequest (dry_run)\n";
$base = ['session' => 'src-adv', 'handoff_id' => '123', 'dry_run' => true];
$dry = static function (array $extra, array $o = []) use ($make, $base, $reset): array {
    $reset();
    [$deps] = $make($o);
    return FlowService::rotate($extra + $base, $deps);
};
$r = $dry(['agent' => 'codex', 'model' => 'gpt-6.1-sol', 'effort' => 'high']);
assert_equal(true, $r['ok'] ?? null, 'receiverRequest: a cross-agent model listed in tiers is accepted');
assert_equal(['codex', 'gpt-6.1-sol', 'high'], [$r['launch']['agent'] ?? null, $r['launch']['model'] ?? null, $r['launch']['effort'] ?? null], 'receiverRequest: the launch carries the model and its effort');
$r = $dry(['agent' => 'codex', 'model' => 'GPT-6.1-SOL']);
assert_equal(true, $r['ok'] ?? null, 'receiverRequest: the listed model matches case-insensitively');
assert_equal('gpt-6.1-sol', strtolower((string) ($r['launch']['model'] ?? '')), 'receiverRequest: the model reaches the launch');
$r = $dry(['agent' => 'codex', 'model' => 'gpt-9', 'effort' => 'high']);
assert_equal(false, $r['ok'] ?? null, 'receiverRequest: an unlisted cross-agent model is refused');
assert_equal('A cross-agent rotate cannot reuse the source model or effort; omit them', $r['message'] ?? null, 'receiverRequest: the refusal keeps today\'s message');
$r = $dry(['agent' => 'codex', 'model' => 'claude-opus-5-5']);
assert_equal(false, $r['ok'] ?? null, 'receiverRequest: a model listed only for another agent is refused');
$r = $dry(['agent' => 'codex', 'effort' => 'high']);
assert_equal(false, $r['ok'] ?? null, 'receiverRequest: a cross-agent effort without a model is refused');
assert_equal('A cross-agent rotate cannot reuse the source model or effort; omit them', $r['message'] ?? null, 'receiverRequest: effort-only refusal message');
$r = $dry(['agent' => 'codex', 'model' => 'gpt-6.1-sol'], ['tiers' => 'absent']);
assert_equal(false, $r['ok'] ?? null, 'receiverRequest: with no tiers dep a cross-agent model is refused as today');
$r = $dry(['agent' => 'codex', 'model' => 'gpt-6.1-sol'], ['tiers' => ['tiers' => [], 'warnings' => ['w']]]);
assert_equal(false, $r['ok'] ?? null, 'receiverRequest: with tiers [] a cross-agent model is refused as today');
$r = $dry(['agent' => 'codex']);
assert_equal(true, $r['ok'] ?? null, 'receiverRequest: a cross-agent rotate with no model or effort is unchanged');
$r = $dry(['model' => 'claude-sonnet-5-5', 'effort' => 'medium']);
assert_equal([true, 'claude-sonnet-5-5', 'medium'], [$r['ok'] ?? null, $r['launch']['model'] ?? null, $r['launch']['effort'] ?? null], 'receiverRequest: same-agent model and effort are unchanged');

echo "ok\n";
test_exit();
