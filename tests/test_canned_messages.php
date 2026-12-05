<?php

declare(strict_types=1);

/**
 * Saved messages: the host actions `canned_list`, `canned_save`, `canned_move` and `canned_delete` reached through
 * dispatch_action(). Written before the implementation, from the Contract only. Every store lives under a temp root.
 * Intent notes per group:
 *  - seeding: the two presets, in order, once; deleted ones stay deleted, also for a later process;
 *  - create: new entries go last; default name is the first line cut at 60; values are trimmed;
 *  - duplicate create: same text updates the flag of the existing entry and adds nothing;
 *  - edit: replaces name, text and flag, keeps id and position, requires a name, may create equal texts;
 *  - move/delete: neighbours swap, the ends do nothing, unknown ids are refusals;
 *  - validation: any malformed, empty or over-limit parameter is a handled refusal that stores nothing;
 *  - capacity: at most 30 entries, also under concurrent writers.
 */

require __DIR__ . '/lib/multi_send.php';

$root = ms_env('canned');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

const CM_CONTINUE = ['name' => 'Continue', 'text' => 'Continue your work.', 'include_recipients' => false];
const CM_COORDINATE = ['name' => 'Coordinate', 'text' => 'Check in with the other sessions listed below. Agree who owns which files and work before you change anything, then continue.', 'include_recipients' => true];

/** @return list<array<string, mixed>> */
function items(): array
{
    $reply = dispatch_action(['action' => 'canned_list']);

    if (($reply['ok'] ?? null) !== true || !is_array($reply['items'] ?? null)) {
        throw new RuntimeException('canned_list failed: ' . substr((string)json_encode($reply), 0, 200));
    }

    return $reply['items'];
}

/** @return list<string> */
function texts(): array
{
    return array_column(items(), 'text');
}

/** @param array<string, mixed> $fields @return array<string, mixed> */
function save(array $fields): array
{
    return dispatch_action(['action' => 'canned_save'] + $fields);
}

/** Creates an entry and returns its item. @return array<string, mixed> */
function add(string $text, bool $flag = false, ?string $name = null): array
{
    $reply = save(['text' => $text, 'include_recipients' => $flag] + ($name === null ? [] : ['name' => $name]));

    if (($reply['ok'] ?? null) !== true || !is_array($reply['item'] ?? null)) {
        throw new RuntimeException('canned_save failed: ' . substr((string)json_encode($reply), 0, 200));
    }

    return $reply['item'];
}

/** @param list<string> $textList Empties the store, then creates one entry per text. @return list<array<string, mixed>> */
function reset_to(array $textList): array
{
    foreach (items() as $item) {
        dispatch_action(['action' => 'canned_delete', 'id' => $item['id']]);
    }

    return array_map(static fn (string $t): array => add($t), $textList);
}

/** @param array<string, mixed> $item @return array<string, mixed> */
function without_id(array $item): array
{
    unset($item['id']);
    ksort($item);

    return $item;
}

function sorted_assoc(array $a): array
{
    ksort($a);

    return $a;
}

/**
 * Starts a separate PHP process that dispatches one request against the store under $storeRoot (this test's own store
 * when null) and prints the reply.
 *
 * @param array<string, mixed> $request
 * @return array{0: resource, 1: array<int, resource>}
 */
function spawn_dispatch(array $request, ?string $storeRoot = null): array
{
    $env = getenv();

    if ($storeRoot !== null) {
        foreach (['HOME' => '/home', 'HOME_ROOT' => '/home', 'SIDECAR_DIR' => '/sidecars', 'CACHE_DIR' => '/cache', 'SESSIONS_SQLITE_FILE' => '/sessions.sqlite', 'PUSH_SQLITE_FILE' => '/push.sqlite'] as $key => $path) {
            $env[$key] = $storeRoot . $path;
        }

        @mkdir($storeRoot . '/home', 0700, true);
        @mkdir($storeRoot . '/sidecars', 0700, true);
        @mkdir($storeRoot . '/cache', 0700, true);
    }

    $code = 'require ' . var_export(dirname(__DIR__) . '/host-agent/lib/Sessions.php', true) . '; echo json_encode(dispatch_action(json_decode(stream_get_contents(STDIN), true)));';
    $proc = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    fwrite($pipes[0], (string)json_encode($request));
    fclose($pipes[0]);

    return [$proc, $pipes];
}

/** @param array{0: resource, 1: array<int, resource>} $spawned @return array<string, mixed> */
function collect(array $spawned): array
{
    [$proc, $pipes] = $spawned;
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $decoded = json_decode($out, true);

    return is_array($decoded) ? $decoded : ['crashed' => substr($out, 0, 200)];
}

/** @param array<string, mixed> $request @return array<string, mixed> */
function elsewhere(array $request, ?string $storeRoot = null): array
{
    return collect(spawn_dispatch($request, $storeRoot));
}

inbox_group('seeding: the two presets, in order', static function (): void {
    $reply = dispatch_action(['action' => 'canned_list']);
    assert_equal(true, $reply['ok'] ?? null, 'canned_list succeeds' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
    $list = items();
    assert_equal([sorted_assoc(CM_CONTINUE), sorted_assoc(CM_COORDINATE)], array_map('without_id', $list), 'Continue then Coordinate, with their texts and flags');
    assert_true(is_int($list[0]['id'] ?? null) && is_int($list[1]['id'] ?? null) && $list[0]['id'] !== $list[1]['id'], 'distinct integer ids');
    $keys = array_keys($list[0]);
    sort($keys);
    assert_equal(['id', 'include_recipients', 'name', 'text'], $keys, 'an item has exactly the Contract\'s keys');
    assert_equal($list, items(), 'a second list is identical: nothing is seeded twice');
});

inbox_group('seeding: deleted presets stay deleted', static function (): void {
    $list = items();
    assert_equal(['ok' => true], dispatch_action(['action' => 'canned_delete', 'id' => $list[0]['id']]), 'delete Continue');
    assert_equal([CM_COORDINATE['text']], texts(), 'only Coordinate is left');
    assert_equal([CM_COORDINATE['text']], array_column(elsewhere(['action' => 'canned_list'])['items'] ?? [], 'text'), 'also for another process');
    dispatch_action(['action' => 'canned_delete', 'id' => $list[1]['id']]);
    assert_equal([], items(), 'an emptied store stays empty');
    assert_equal(['ok' => true, 'items' => []], elsewhere(['action' => 'canned_list']), 'also for another process: no re-seed');
});

inbox_group('seeding: a first action other than list still gets the presets, before the new entry', static function () use ($root): void {
    $fresh = $root . '/fresh-save';
    $saved = elsewhere(['action' => 'canned_save', 'text' => 'mine', 'include_recipients' => false], $fresh);
    assert_equal(true, $saved['ok'] ?? null, 'save into an untouched store');
    assert_equal([CM_CONTINUE['text'], CM_COORDINATE['text'], 'mine'], array_column(elsewhere(['action' => 'canned_list'], $fresh)['items'] ?? [], 'text'), 'presets first, the new entry last');

    $parallel = $root . '/fresh-parallel';
    $spawned = array_map(static fn (): array => spawn_dispatch(['action' => 'canned_list'], $parallel), range(1, 6));
    array_map('collect', $spawned);
    assert_equal([CM_CONTINUE['text'], CM_COORDINATE['text']], array_column(elsewhere(['action' => 'canned_list'], $parallel)['items'] ?? [], 'text'), 'six first readers at once seed once');
});

inbox_group('create: appended last, reply is the item', static function (): void {
    reset_to([]);
    $a = add('first text', false, 'First');
    $b = add("second\ntext with <tags> & \"quotes\" \u{1F600}", true, 'Second');
    assert_equal(['include_recipients' => false, 'name' => 'First', 'text' => 'first text'], without_id($a), 'the item carries name, text and flag');
    assert_true(is_int($a['id']) && is_int($b['id']) && $a['id'] !== $b['id'], 'distinct integer ids');
    assert_equal([$a, $b], items(), 'listed in creation order, unchanged');
    $c = add('third', false, 'First');
    assert_equal([$a, $b, $c], items(), 'names need not be unique');
    assert_equal(false, (save(['text' => 'no flag given'])['item']['include_recipients'] ?? null), 'no flag means false');
});

inbox_group('create: default name and trimming', static function (): void {
    reset_to([]);
    assert_equal('Short first line', add("Short first line\nand more")['name'], 'the first line of the text');
    assert_equal('Windows first', add("Windows first\r\nsecond")['name'], 'without the carriage return');
    assert_equal(str_repeat('n', 60), add(str_repeat('n', 75) . "\nx")['name'], 'cut at 60');
    assert_equal(str_repeat("\u{e9}", 60), add(str_repeat("\u{e9}", 70))['name'], 'cut at 60 characters, not bytes');
    $item = add("\n\n   Padded text\nline two   \n\n");
    assert_equal(['Padded text', "Padded text\nline two"], [$item['name'], $item['text']], 'text is trimmed first; inner line breaks stay');
    assert_equal('Spaced name', add('another', false, "  Spaced name \n")['name'], 'a given name is trimmed');
});

inbox_group('create: an existing text updates its flag instead of adding', static function (): void {
    reset_to(['alpha', 'beta', 'gamma']);
    $before = items();
    $reply = save(['text' => 'beta', 'include_recipients' => true, 'name' => 'Other name']);
    assert_equal(true, $reply['ok'] ?? null, 'ok');
    assert_equal(sorted_assoc(['id' => $before[1]['id'], 'include_recipients' => true] + $before[1]), sorted_assoc($reply['item'] ?? []), 'the existing item, flag on, same id and name');
    $expected = $before;
    $expected[1]['include_recipients'] = true;
    assert_equal($expected, items(), 'same count and positions');
    save(['text' => "  beta \n", 'include_recipients' => false]);
    assert_equal($before, items(), 'compared after trim, and the flag can be switched off again');
    save(['text' => 'Beta', 'include_recipients' => false]);
    assert_equal(['alpha', 'beta', 'gamma', 'Beta'], texts(), 'a different case is a different text');
});

inbox_group('edit: replaces name, text and flag, keeps the position', static function (): void {
    $made = reset_to(['one', 'two', 'three']);
    $reply = save(['id' => $made[1]['id'], 'name' => ' Edited ', 'text' => " new two\nmore ", 'include_recipients' => true]);
    assert_equal(true, $reply['ok'] ?? null, 'ok');
    $expected = ['id' => $made[1]['id'], 'include_recipients' => true, 'name' => 'Edited', 'text' => "new two\nmore"];
    assert_equal($expected, sorted_assoc($reply['item'] ?? []), 'the item reflects the edit');
    assert_equal(['one', "new two\nmore", 'three'], texts(), 'the position is kept');
    save(['id' => $made[1]['id'], 'name' => 'Edited', 'text' => 'one', 'include_recipients' => false]);
    assert_equal(['one', 'one', 'three'], texts(), 'editing may produce two equal texts');
    assert_equal(false, items()[1]['include_recipients'], 'the flag was replaced too');
    save(['id' => $made[2]['id'], 'name' => 'Edited', 'text' => 'three', 'include_recipients' => false]);
    assert_equal(3, count(items()), 'an unchanged or renamed edit adds nothing');
});

inbox_group('edit and delete: unknown ids and a missing name are refused', static function (): void {
    $made = reset_to(['one', 'two']);
    $before = items();
    $unknown = max(array_column($made, 'id')) + 1000;
    ms_refused(save(['id' => $unknown, 'name' => 'x', 'text' => 'y', 'include_recipients' => false]), 'edit of an unknown id');
    ms_refused(save(['id' => $made[0]['id'], 'text' => 'y', 'include_recipients' => false]), 'edit with no name');
    ms_refused(dispatch_action(['action' => 'canned_move', 'id' => $unknown, 'direction' => 'up']), 'move of an unknown id');
    ms_refused(dispatch_action(['action' => 'canned_delete', 'id' => $unknown]), 'delete of an unknown id');
    assert_equal($before, items(), 'nothing changed or was created');
    assert_equal(['ok' => true], dispatch_action(['action' => 'canned_delete', 'id' => $made[0]['id']]), 'delete');
    ms_refused(dispatch_action(['action' => 'canned_delete', 'id' => $made[0]['id']]), 'deleting it again');
    ms_refused(save(['id' => $made[0]['id'], 'name' => 'x', 'text' => 'y', 'include_recipients' => false]), 'editing a deleted entry');
    assert_equal(['two'], texts(), 'the deleted entry did not come back');
});

inbox_group('move: swaps neighbours; the ends do nothing', static function (): void {
    $made = reset_to(['a', 'b', 'c']);
    [$a, $b, $c] = array_column($made, 'id');
    $move = static fn (int $id, string $dir): array => dispatch_action(['action' => 'canned_move', 'id' => $id, 'direction' => $dir]);
    $order = static fn (array $reply): array => [$reply['ok'] ?? null, array_column($reply['items'] ?? [], 'text')];

    assert_equal([true, ['a', 'b', 'c']], $order($move($a, 'up')), 'up at the top: ok, unchanged');
    assert_equal([true, ['a', 'b', 'c']], $order($move($c, 'down')), 'down at the bottom: ok, unchanged');
    assert_equal([true, ['b', 'a', 'c']], $order($move($b, 'up')), 'up swaps with the one above');
    assert_equal(['b', 'a', 'c'], texts(), 'and it is stored');
    assert_equal([true, ['b', 'c', 'a']], $order($move($a, 'down')), 'down swaps with the one below');
    $reply = $move($a, 'down');
    assert_equal(items(), $reply['items'] ?? null, 'the reply items are the full list as canned_list gives it');

    dispatch_action(['action' => 'canned_delete', 'id' => $c]);
    assert_equal([true, ['a', 'b']], $order($move($a, 'up')), 'move works across the gap a delete left');
    add('d');
    assert_equal(['a', 'b', 'd'], texts(), 'a new entry still goes last');

    $only = reset_to(['solo']);
    assert_equal([true, ['solo']], $order($move($only[0]['id'], 'up')), 'a single entry, up');
    assert_equal([true, ['solo']], $order($move($only[0]['id'], 'down')), 'a single entry, down');
});

inbox_group('validation: nothing malformed, empty or over the limit is stored', static function (): void {
    $made = reset_to(['keep one', 'keep two']);
    $before = items();
    $id = $made[0]['id'];
    $create = [
        'no text' => ['include_recipients' => false],
        'empty text' => ['text' => ''],
        'blank text' => ['text' => " \n\t "],
        'array text' => ['text' => ['x']],
        'number text' => ['text' => 5],
        '4001 characters' => ['text' => str_repeat('a', 4001)],
        '4001 multibyte characters' => ['text' => str_repeat("\u{e9}", 4001)],
        'empty name' => ['text' => 'fine', 'name' => ''],
        'blank name' => ['text' => 'fine', 'name' => '   '],
        '61 character name' => ['text' => 'fine', 'name' => str_repeat('n', 61)],
        'two line name' => ['text' => 'fine', 'name' => "one\ntwo"],
        'name with a carriage return' => ['text' => 'fine', 'name' => "one\rtwo"],
        'array name' => ['text' => 'fine', 'name' => ['x']],
        'flag as a string' => ['text' => 'fine', 'include_recipients' => 'no'],
        'flag as an array' => ['text' => 'fine', 'include_recipients' => [true]],
    ];

    foreach ($create as $label => $fields) {
        ms_refused(save($fields), "create, {$label}");
        ms_refused(save($fields + ['id' => $id, 'name' => 'Valid name']), "edit, {$label}");
    }

    foreach (['a word' => 'abc', 'digits then text' => $id . 'abc', 'zero' => 0, 'negative' => -1, 'a fraction' => $id + 0.5, 'an array' => [$id], 'an empty string' => '', 'true' => true] as $label => $bad) {
        ms_refused(save(['id' => $bad, 'name' => 'n', 'text' => 'changed', 'include_recipients' => false]), "save, id {$label}");
        ms_refused(dispatch_action(['action' => 'canned_move', 'id' => $bad, 'direction' => 'down']), "move, id {$label}");
        ms_refused(dispatch_action(['action' => 'canned_delete', 'id' => $bad]), "delete, id {$label}");
    }

    ms_refused(dispatch_action(['action' => 'canned_move', 'direction' => 'up']), 'move without an id');
    ms_refused(dispatch_action(['action' => 'canned_delete']), 'delete without an id');

    foreach (['missing' => [], 'empty' => ['direction' => ''], 'sideways' => ['direction' => 'left'], 'upper case' => ['direction' => 'DOWN'], 'array' => ['direction' => ['down']]] as $label => $extra) {
        ms_refused(dispatch_action(['action' => 'canned_move', 'id' => $id] + $extra), "move, direction {$label}");
    }

    assert_equal($before, items(), 'the store is exactly as it was');
});

inbox_group('limits: the largest accepted name and text', static function (): void {
    reset_to([]);
    $name = str_repeat("\u{e9}", 60);
    $text = str_repeat("\u{e9}", 4000);
    $item = add("  {$text}  ", false, "  {$name}  ");
    assert_equal([$name, $text], [$item['name'], $item['text']], '60 and 4000 characters after trim are accepted and kept whole');
    assert_equal('x', add('x')['text'], 'a one character text is accepted');
    assert_equal('y', add('another', false, 'y')['name'], 'and a one character name');
});

inbox_group('capacity: 30 entries at most', static function (): void {
    reset_to(array_map(static fn (int $i): string => "entry {$i}", range(1, 30)));
    $full = items();
    assert_equal(30, count($full), '30 entries fit');
    ms_refused(save(['text' => 'entry 31', 'include_recipients' => false]), 'the 31st');
    assert_equal($full, items(), 'nothing was added');
    $reply = save(['text' => 'entry 7', 'include_recipients' => true]);
    assert_equal(true, $reply['ok'] ?? null, 'saving an existing text at capacity only updates its flag');
    assert_equal(true, $reply['item']['include_recipients'] ?? null, 'flag updated');
    $reply = save(['id' => $full[0]['id'], 'name' => 'n', 'text' => 'edited at capacity', 'include_recipients' => false]);
    assert_equal(true, $reply['ok'] ?? null, 'editing at capacity works');
    dispatch_action(['action' => 'canned_delete', 'id' => $full[1]['id']]);
    assert_equal(true, save(['text' => 'entry 31', 'include_recipients' => false])['ok'] ?? null, 'a delete frees a place');
    assert_equal(30, count(items()), '30 again');
});

inbox_group('concurrency: parallel writers never pass the limit or duplicate a text', static function (): void {
    reset_to(array_map(static fn (int $i): string => "base {$i}", range(1, 25)));
    $spawned = array_map(static fn (int $i): array => spawn_dispatch(['action' => 'canned_save', 'text' => "parallel {$i}", 'include_recipients' => false]), range(1, 12));
    $replies = array_map('collect', $spawned);
    $list = items();
    assert_true(count($list) <= 30, 'never more than 30 entries (got ' . count($list) . ')');
    $accepted = array_values(array_filter($replies, static fn (array $r): bool => ($r['ok'] ?? null) === true));
    assert_equal(count($list) - 25, count($accepted), 'every accepted save is stored and every stored one was accepted');
    assert_true(count($accepted) >= 1, 'at least one parallel save got in');
    assert_equal([], array_values(array_filter($replies, static fn (array $r): bool => !isset($r['ok']))), 'no writer crashed');

    reset_to([]);
    $spawned = array_map(static fn (): array => spawn_dispatch(['action' => 'canned_save', 'text' => 'same text', 'include_recipients' => true]), range(1, 10));
    array_map('collect', $spawned);
    assert_equal(['same text'], texts(), 'ten parallel creates of one text make one entry');
});

test_exit();
