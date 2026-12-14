<?php

declare(strict_types=1);

/**
 * Codex "open ask" feature, slice A (host side), written from the Contract before the implementation. Intent notes:
 *  - apply_asks: the pure merge of marker events into the stored list of ask entries. New ids append, an identical
 *    restatement is a no-op, a changed one updates in place, done closes, a closed ask only reopens on a strictly later
 *    event (so replaying the same rollout tail never revives a closed ask), at most 20 entries are kept (closed go first);
 *  - asks_from_text: only whole-line markers outside code fences count; every shape that looks like a marker but is
 *    not one (quoted, bulleted, inline, too long an id, empty question) must produce nothing; limits are cut multibyte safe;
 *  - rollout_path: finds a thread's rollout under sessions/ or archived_sessions/ and refuses ids that could escape;
 *  - record_codex_asks: reads only the last 1 MiB of the rollout, rejects on the cheap `[ask` check before any JSON
 *    decoding or database access, only trusts assistant output_text lines, takes the ask time from the line timestamp,
 *    and never throws (the hook stays silent);
 *  - SessionStateStore::update: one BEGIN IMMEDIATE read-modify-write with the change-only upsert;
 *  - hook wiring: codex/status.php records asks on Stop and PostToolUse and writes nothing when the rollout has none.
 * Contract gaps that are deliberately not asserted are listed in the builder's result report.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Services\CodexTranscriptService;
use HostAgent\Services\SessionStateService;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SqliteDb;

$root = state_env('codex-asks');

const CA_BASE = 1_800_000_000;
const CA_TAIL = 1_048_576;

/** Compare two values ignoring the key order of associative arrays (lists keep their order). */
function ca_norm(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }

    $value = array_map('ca_norm', $value);

    if (!array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

function ca_eq(mixed $expected, mixed $actual, string $message): void
{
    assert_equal(ca_norm($expected), ca_norm($actual), $message);
}

/** @param list<string> $options */
function ca_entry(string $id, string $question = 'Q?', array $options = [], string $state = 'open', int $asked = 100, ?int $updated = null, ?int $closed = null): array
{
    return ['id' => $id, 'question' => $question, 'options' => $options, 'state' => $state, 'asked_at' => $asked, 'updated_at' => $updated ?? $closed ?? $asked, 'closed_at' => $closed];
}

/** @param list<string> $options */
function ca_ask(string $id, string $question, array $options, int $at): array
{
    return ['type' => 'ask', 'id' => $id, 'question' => $question, 'options' => $options, 'at' => $at];
}

function ca_done(string $id, int $at): array
{
    return ['type' => 'done', 'id' => $id, 'at' => $at];
}

/** @param list<array<string, mixed>> $entries @return list<string> */
function ca_ids(array $entries): array
{
    $ids = array_map(static fn (array $e): string => (string)$e['id'], $entries);
    sort($ids);

    return $ids;
}

function ca_ts(int $offset): string
{
    return gmdate('Y-m-d\TH:i:s', CA_BASE + $offset) . '.123Z';
}

/** One rollout line. @param string|list<string> $texts */
function ca_line(string|array $texts, int $offset, string $role = 'assistant', string $type = 'response_item'): string
{
    $content = array_map(static fn (string $t): array => ['type' => $role === 'user' ? 'input_text' : 'output_text', 'text' => $t], (array)$texts);

    return json_encode(['timestamp' => ca_ts($offset), 'type' => $type, 'payload' => ['type' => 'message', 'role' => $role, 'content' => $content]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function ca_next_id(): string
{
    static $n = 0;

    return sprintf('019a0000-0000-7000-8000-%012d', ++$n);
}

function ca_rollout_file(string $id, bool $archived = false): string
{
    global $root;
    $dir = $root . '/home/.codex/' . ($archived ? 'archived_sessions' : 'sessions/2027/01/15');
    @mkdir($dir, 0700, true);

    return $dir . '/rollout-2027-01-15T08-00-00-' . $id . '.jsonl';
}

/** @param list<string> $lines */
function ca_write_rollout(string $id, array $lines, bool $archived = false): string
{
    $path = ca_rollout_file($id, $archived);
    file_put_contents($path, implode('', $lines));

    return $path;
}

/** @return list<array<string, mixed>> */
function ca_stored(string $id): array
{
    return (array)(state_value($id, 'asks') ?? []);
}

/** A filler line of exactly $length bytes (newline included), valid JSON, no marker. */
function ca_pad_line(int $length): string
{
    $prefix = '{"type":"event_msg","payload":{"pad":"';
    $suffix = "\"}}\n";

    return $prefix . str_repeat('x', $length - strlen($prefix) - strlen($suffix)) . $suffix;
}

/**
 * record_codex_asks in a separate process so the sessions database can be pointed elsewhere.
 *
 * @param array<string, mixed> $payload
 * @param array<string, string> $env
 * @return array{exit:int, stdout:string, stderr:string}
 */
function ca_record_in_child(string $id, array $payload, array $env = []): array
{
    global $root;
    $script = $root . '/record_child.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; ini_set("display_errors", "1"); '
        . '\HostAgent\Services\SessionStateService::record_codex_asks($argv[1], json_decode($argv[2], true)); echo "ok\n";');
    $p = proc_open(['php', $script, $id, json_encode($payload)], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + getenv());
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);

    return ['exit' => proc_close($p), 'stdout' => $stdout, 'stderr' => $stderr];
}

// ---------------------------------------------------------------------------------------------------------------
// A. apply_asks
// ---------------------------------------------------------------------------------------------------------------

inbox_group('apply_asks: a new id appends an open entry', static function (): void {
    $out = SessionStateService::apply_asks([], [ca_ask('db', 'Which database?', ['SQLite', 'Postgres'], 500)], 9999);
    ca_eq([ca_entry('db', 'Which database?', ['SQLite', 'Postgres'], 'open', 500, 500, null)], $out, 'asked_at and updated_at are the event time, closed_at is null');
    assert_true(array_is_list($out), 'the result is a list');
    $out = SessionStateService::apply_asks([ca_entry('a', 'A?', [], 'open', 100)], [ca_ask('b', 'B?', [], 600), ca_ask('c', 'C?', ['x'], 700)], 9999);
    assert_equal(['a', 'b', 'c'], array_column($out, 'id'), 'new ids are appended in event order after the stored ones');
    assert_equal([], SessionStateService::apply_asks([], [], 9999), 'no events and nothing stored gives an empty list');
    $stored = [ca_entry('a', 'A?', ['x'], 'open', 100, 150)];
    ca_eq($stored, SessionStateService::apply_asks($stored, [], 9999), 'no events leave the stored list as it was');
});

inbox_group('apply_asks: an identical restatement is a no-op, a changed one updates in place', static function (): void {
    $stored = [ca_entry('a', 'Which?', ['x', 'y'], 'open', 100, 100)];
    ca_eq($stored, SessionStateService::apply_asks($stored, [ca_ask('a', 'Which?', ['x', 'y'], 900)], 9999), 'same question and options later: updated_at is not touched');
    $out = SessionStateService::apply_asks($stored, [ca_ask('a', 'Which one?', ['x', 'y'], 900)], 9999);
    ca_eq([ca_entry('a', 'Which one?', ['x', 'y'], 'open', 100, 900, null)], $out, 'a changed question replaces it, keeps asked_at, moves updated_at');
    $out = SessionStateService::apply_asks($stored, [ca_ask('a', 'Which?', ['x', 'z'], 900)], 9999);
    ca_eq([ca_entry('a', 'Which?', ['x', 'z'], 'open', 100, 900, null)], $out, 'changed options alone count as a change');
    $out = SessionStateService::apply_asks($stored, [ca_ask('a', 'Which?', [], 900)], 9999);
    ca_eq([ca_entry('a', 'Which?', [], 'open', 100, 900, null)], $out, 'dropping the options is a change too');
    $out = SessionStateService::apply_asks($stored, [ca_ask('a', 'Which?', ['y', 'x'], 900)], 9999);
    assert_equal(['y', 'x'], $out[0]['options'] ?? null, 'a different option order is a change');
    $out = SessionStateService::apply_asks([ca_entry('a'), ca_entry('b', 'B?', [], 'open', 200)], [ca_ask('b', 'B changed?', [], 900)], 9999);
    assert_equal(['Q?', 'B changed?'], array_column($out, 'question'), 'only the named entry changes and the order is kept');
});

inbox_group('apply_asks: duplicate ids in one call', static function (): void {
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'One?', [], 10), ca_ask('a', 'One?', [], 20)], 9999);
    ca_eq([ca_entry('a', 'One?', [], 'open', 10, 10)], $out, 'the same ask twice is one entry with the first time');
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'One?', [], 10), ca_ask('a', 'Two?', [], 20)], 9999);
    ca_eq([ca_entry('a', 'Two?', [], 'open', 10, 20)], $out, 'a restated ask is one entry: the new text, the first asked_at, the later updated_at');
});

inbox_group('apply_asks: done', static function (): void {
    $stored = [ca_entry('a', 'A?', [], 'open', 100, 100)];
    $out = SessionStateService::apply_asks($stored, [ca_done('a', 400)], 9999);
    ca_eq([ca_entry('a', 'A?', [], 'done', 100, 400, 400)], $out, 'done closes an open ask: closed_at and updated_at are the event time');
    ca_eq([], SessionStateService::apply_asks([], [ca_done('ghost', 400)], 9999), 'done for an unknown id stores nothing');
    ca_eq($stored, SessionStateService::apply_asks($stored, [ca_done('ghost', 400)], 9999), 'and leaves the others alone');
    $dismissed = [ca_entry('d', 'D?', [], 'dismissed', 100, 300, 300)];
    ca_eq($dismissed, SessionStateService::apply_asks($dismissed, [ca_done('d', 400)], 9999), 'done on a dismissed ask leaves it dismissed, untouched');
    $done = [ca_entry('a', 'A?', [], 'done', 100, 400, 400)];
    ca_eq($done, SessionStateService::apply_asks($done, [ca_done('a', 800)], 9999), 'a second done on a done ask changes nothing (closed_at stays)');
    $out = SessionStateService::apply_asks([], [ca_done('a', 100), ca_ask('a', 'A?', [], 200)], 9999);
    ca_eq([ca_entry('a', 'A?', [], 'open', 200, 200)], $out, 'a done that comes before the ask in the events is ignored, the later ask opens');
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], 100), ca_done('a', 200)], 9999);
    ca_eq([ca_entry('a', 'A?', [], 'done', 100, 200, 200)], $out, 'ask then done in one call ends done');
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], 100), ca_ask('b', 'B?', [], 110), ca_done('a', 200)], 9999);
    assert_equal(['done', 'open'], array_column($out, 'state'), 'done closes only its own id');
});

inbox_group('apply_asks: reopening a closed ask needs a strictly later event', static function (): void {
    foreach (['done', 'dismissed'] as $state) {
        $closed = [ca_entry('a', 'Old?', ['x'], $state, 100, 500, 500)];
        ca_eq($closed, SessionStateService::apply_asks($closed, [ca_ask('a', 'Old?', ['x'], 400)], 9999), "{$state}: an event before closed_at changes nothing");
        ca_eq($closed, SessionStateService::apply_asks($closed, [ca_ask('a', 'New text?', ['y'], 500)], 9999), "{$state}: an event exactly at closed_at changes nothing, even with new text");
        $out = SessionStateService::apply_asks($closed, [ca_ask('a', 'New text?', ['y'], 501)], 9999);
        ca_eq([ca_entry('a', 'New text?', ['y'], 'open', 501, 501, null)], $out, "{$state}: a later event reopens with the event's text, asked_at and updated_at set to its time");
    }

    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], 10), ca_done('a', 20), ca_ask('a', 'A again?', [], 30)], 9999);
    ca_eq([ca_entry('a', 'A again?', [], 'open', 30, 30, null)], $out, 'ask, done, ask in one call: reopened by the third');
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], 10), ca_done('a', 20), ca_ask('a', 'A?', [], 15)], 9999);
    assert_equal('done', $out[0]['state'] ?? null, 'a replayed earlier ask after the done does not revive it');
    $replay = [ca_ask('a', 'A?', [], 10), ca_done('a', 20)];
    $once = SessionStateService::apply_asks([], $replay, 9999);
    ca_eq($once, SessionStateService::apply_asks($once, $replay, 9999), 'replaying the same tail on its own result is a fixed point');
});

inbox_group('apply_asks: cap of 20 entries', static function (): void {
    $closedDescending = [];

    for ($i = 0; $i < 20; $i++) {
        $closedDescending[] = ca_entry(sprintf('c%02d', $i), 'Q?', [], $i % 2 ? 'dismissed' : 'done', 10, 2000 - $i, 2000 - $i);
    }

    $out = SessionStateService::apply_asks($closedDescending, [ca_ask('new', 'N?', [], 3000)], 9999);
    assert_equal(20, count($out), 'twenty closed plus a new one is cut back to 20');
    assert_true(!in_array('c19', ca_ids($out), true), 'the closed one with the oldest closed_at (not the last in the list) is dropped');
    assert_true(in_array('new', ca_ids($out), true) && in_array('c00', ca_ids($out), true) && in_array('c18', ca_ids($out), true), 'the new ask and the other closed ones stay');
    assert_true(array_is_list($out), 'still a list');

    $mixed = [];

    for ($i = 0; $i < 15; $i++) {
        $mixed[] = ca_entry(sprintf('o%02d', $i), 'Q?', [], 'open', 100 + $i);
    }

    for ($i = 0; $i < 5; $i++) {
        $mixed[] = ca_entry(sprintf('x%02d', $i), 'Q?', [], 'done', 5, 800 + $i, 800 + $i);
    }

    $out = SessionStateService::apply_asks($mixed, [ca_ask('new', 'N?', [], 3000)], 9999);
    $ids = ca_ids($out);
    assert_equal(20, count($out), 'fifteen open, five closed and a new one: 20 kept');
    assert_true(!in_array('x00', $ids, true) && in_array('x01', $ids, true), 'only the oldest closed is dropped');
    assert_equal(15, count(array_filter($ids, static fn (string $id): bool => $id[0] === 'o')), 'every open ask survives while a closed one can go');

    $open = [];

    for ($i = 0; $i < 20; $i++) {
        $open[] = ca_entry(sprintf('o%02d', $i), 'Q?', [], 'open', 1000 - $i * 10);
    }

    $out = SessionStateService::apply_asks($open, [ca_ask('new', 'N?', [], 3000)], 9999);
    $ids = ca_ids($out);
    assert_equal(20, count($out), 'twenty open plus a new one: 20 kept');
    assert_true(!in_array('o19', $ids, true) && in_array('o18', $ids, true) && in_array('new', $ids, true), 'with no closed ask the open one with the oldest asked_at goes');

    $out = SessionStateService::apply_asks($open, [ca_ask('n1', 'N?', [], 3000), ca_ask('n2', 'N?', [], 3001), ca_ask('n3', 'N?', [], 3002)], 9999);
    $ids = ca_ids($out);
    assert_equal(20, count($out), 'three new asks at the cap: still 20');
    assert_true(in_array('n1', $ids, true) && in_array('n2', $ids, true) && in_array('n3', $ids, true), 'all three new ones are kept');
    assert_true(!in_array('o19', $ids, true) && !in_array('o18', $ids, true) && !in_array('o17', $ids, true) && in_array('o16', $ids, true), 'and the three oldest are dropped');

    $nineteen = array_slice($open, 0, 19);
    assert_equal(20, count(SessionStateService::apply_asks($nineteen, [ca_ask('new', 'N?', [], 3000)], 9999)), 'nineteen plus one is 20 with nothing dropped');
});

inbox_group('apply_asks: now only stands in for a missing event time', static function (): void {
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], 0)], 777);
    ca_eq([ca_entry('a', 'A?', [], 'open', 777, 777)], $out, 'an ask with at 0 takes $now');
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], -5)], 777);
    assert_equal(777, $out[0]['asked_at'] ?? null, 'a negative at takes $now too');
    $out = SessionStateService::apply_asks([], [ca_ask('a', 'A?', [], 500)], 777);
    assert_equal(500, $out[0]['asked_at'] ?? null, 'a real at wins over $now');
    $out = SessionStateService::apply_asks([ca_entry('a', 'A?', [], 'open', 100)], [ca_done('a', 0)], 777);
    ca_eq([ca_entry('a', 'A?', [], 'done', 100, 777, 777)], $out, 'a done with at 0 closes at $now');
});

// ---------------------------------------------------------------------------------------------------------------
// B. asks_from_text
// ---------------------------------------------------------------------------------------------------------------

inbox_group('asks_from_text: the basic shapes', static function (): void {
    ca_eq([ca_ask('db', 'Which database?', ['SQLite', 'Postgres'], 42)], SessionStateService::asks_from_text('[ask db | Which database? | SQLite;Postgres]', 42), 'an ask with options');
    ca_eq([ca_ask('db', 'Which database?', [], 42)], SessionStateService::asks_from_text('[ask db | Which database?]', 42), 'the options part is optional: options is an empty list');
    ca_eq([ca_done('db', 42)], SessionStateService::asks_from_text('[ask-done db]', 42), 'ask-done gives a done event');
    ca_eq([ca_ask('db', 'Q?', [], 42)], SessionStateService::asks_from_text("Some prose first.\n\n[ask db | Q?]\n\nMore prose after.", 42), 'a marker line between prose lines is found');
    ca_eq([ca_ask('myid_1-x', 'Q?', [], 7)], SessionStateService::asks_from_text('[ask MyID_1-X | Q?]', 7), 'the id is stored lowercase');
    ca_eq([ca_done('myid', 7)], SessionStateService::asks_from_text('[ask-done MyId]', 7), 'a done id is lowercased too');
    ca_eq([ca_ask('9a', 'Q?', [], 7)], SessionStateService::asks_from_text('[ask 9a | Q?]', 7), 'an id may start with a digit');
    assert_equal([], SessionStateService::asks_from_text('', 42), 'empty text has no events');
    assert_equal([], SessionStateService::asks_from_text("Just prose.\nNothing to see.", 42), 'text with no marker has none');
    ca_eq([ca_ask('db', 'Q?', [], 42)], SessionStateService::asks_from_text("   \t[ask db | Q?]  \t", 42), 'the line is trimmed before matching');
    ca_eq([ca_ask('db', 'Q?', [], 42)], SessionStateService::asks_from_text("intro\r\n[ask db | Q?]\r\nafter\r\n", 42), 'Windows line endings do not hide a marker');
});

inbox_group('asks_from_text: several markers keep file order', static function (): void {
    $text = "[ask a | First?]\nprose\n[ask b | Second? | x;y]\n[ask-done a]";
    ca_eq([ca_ask('a', 'First?', [], 5), ca_ask('b', 'Second?', ['x', 'y'], 5), ca_done('a', 5)], SessionStateService::asks_from_text($text, 5), 'two asks and a done come back in order, each with the given time');
    $events = SessionStateService::asks_from_text("[ask a | One?]\n[ask a | Two?]", 5);
    $applied = SessionStateService::apply_asks([], $events, 9);
    ca_eq([ca_entry('a', 'Two?', [], 'open', 5, 5)], $applied, 'the same id twice in one text ends as one entry with the last wording');
});

inbox_group('asks_from_text: whitespace around the parts', static function (): void {
    ca_eq([ca_ask('db', 'Which?', ['A', 'B'], 1)], SessionStateService::asks_from_text('[ask   db   |   Which?   |   A ;  B  ]', 1), 'extra spaces around id, question and options are tolerated');
    ca_eq([ca_ask('db', 'Which?', ['A', 'B'], 1)], SessionStateService::asks_from_text('[ask db|Which?|A;B]', 1), 'no spaces at all also works');
    ca_eq([ca_done('db', 1)], SessionStateService::asks_from_text('[ask-done   db  ]', 1), 'a done marker tolerates extra spaces');
});

inbox_group('asks_from_text: options', static function (): void {
    ca_eq(['A', 'C'], SessionStateService::asks_from_text('[ask q | Q? | A;;  ; C;]', 1)[0]['options'] ?? null, 'empty options are dropped');
    assert_equal([], SessionStateService::asks_from_text('[ask q | Q? | ;; ;]', 1)[0]['options'] ?? 'missing', 'an options part with only separators is an empty list');
    ca_eq(['1', '2', '3', '4', '5', '6'], SessionStateService::asks_from_text('[ask q | Q? | 1;2;3;4;5;6;7;8]', 1)[0]['options'] ?? null, 'at most six options are kept (the first six)');
    ca_eq(['1', '2', '3', '4', '5', '6'], SessionStateService::asks_from_text('[ask q | Q? | 1;;2;3;4;5;6;7]', 1)[0]['options'] ?? null, 'empties do not count towards the six');
    $long = str_repeat('o', 100);
    assert_equal([str_repeat('o', 80)], SessionStateService::asks_from_text("[ask q | Q? | {$long}]", 1)[0]['options'] ?? null, 'an option is cut to 80 characters');
    $multi = str_repeat('é', 100);
    $cut = SessionStateService::asks_from_text("[ask q | Q? | {$multi};ñ]", 1)[0]['options'] ?? [];
    assert_equal([str_repeat('é', 80), 'ñ'], $cut, 'a multibyte option is cut at 80 characters, not bytes, and stays valid UTF-8');
    assert_true(mb_check_encoding($cut[0] ?? "\xff", 'UTF-8'), 'the cut option is valid UTF-8');
});

inbox_group('asks_from_text: the question', static function (): void {
    $long = str_repeat('q', 350);
    assert_equal(str_repeat('q', 300), SessionStateService::asks_from_text("[ask q | {$long}]", 1)[0]['question'] ?? null, 'a question is cut to 300 characters');
    $multi = str_repeat('é', 350);
    $question = SessionStateService::asks_from_text("[ask q | {$multi} | A;B]", 1)[0]['question'] ?? '';
    assert_equal(str_repeat('é', 300), $question, 'a multibyte question is cut at 300 characters');
    assert_true(mb_check_encoding($question, 'UTF-8'), 'and stays valid UTF-8');
    ca_eq([ca_ask('q', '¿Qué base de datos? ¡Elegí!', ['PostgreSQL', 'MariaDB', 'ñandú'], 1)], SessionStateService::asks_from_text('[ask q | ¿Qué base de datos? ¡Elegí! | PostgreSQL;MariaDB;ñandú]', 1), 'multibyte text in the question and options survives intact');
    ca_eq([ca_ask('q', 'Use "quotes", <tags> & [brackets]?', [], 1)], SessionStateService::asks_from_text('[ask q | Use "quotes", <tags> & [brackets]?]', 1), 'brackets inside the question do not break the marker');
});

inbox_group('asks_from_text: the id', static function (): void {
    $forty = str_repeat('a', 40);
    ca_eq([ca_ask($forty, 'Q?', [], 1)], SessionStateService::asks_from_text("[ask {$forty} | Q?]", 1), 'a 40 character id is accepted');
    assert_equal([], SessionStateService::asks_from_text('[ask ' . str_repeat('a', 41) . ' | Q?]', 1), 'a 41 character id never matches');
    assert_equal([], SessionStateService::asks_from_text('[ask-done ' . str_repeat('a', 41) . ']', 1), 'a 41 character done id never matches');
    assert_equal([], SessionStateService::asks_from_text('[ask -db | Q?]', 1), 'an id cannot start with a hyphen');
    assert_equal([], SessionStateService::asks_from_text('[ask _db | Q?]', 1), 'or an underscore');
    assert_equal([], SessionStateService::asks_from_text('[ask d.b | Q?]', 1), 'or contain a dot');
    assert_equal([], SessionStateService::asks_from_text('[ask é1 | Q?]', 1), 'or a non-ASCII letter');
    assert_equal([], SessionStateService::asks_from_text('[ask my db | Q?]', 1), 'or a space');
    assert_equal([], SessionStateService::asks_from_text('[ask  | Q?]', 1), 'an empty id never matches');
    assert_equal([], SessionStateService::asks_from_text('[ask-done]', 1), 'a done marker needs an id');
    assert_equal([], SessionStateService::asks_from_text('[ask-done a b]', 1), 'and only one');
});

inbox_group('asks_from_text: malformed brackets never match', static function (): void {
    foreach ([
        '[ask db | ]' => 'an empty question',
        '[ask db |    | A;B]' => 'a blank question before options',
        '[ask db]' => 'no question part',
        '[ask db | Q?' => 'no closing bracket',
        'ask db | Q?]' => 'no opening bracket',
        '[ask db | Q?] trailing words' => 'text after the closing bracket',
        '[asks db | Q?]' => 'the word asks',
        '[Ask db | Q?]x' => 'a stray character after the marker',
        '[ask-done db] extra' => 'text after a done marker',
        '(ask db | Q?)' => 'round brackets',
        '[ask db | Q? | A;B | extra part]' => 'one part too many',
    ] as $line => $why) {
        assert_equal([], SessionStateService::asks_from_text($line, 1), "{$why}: nothing");
    }

    assert_equal([], SessionStateService::asks_from_text('[ask-done]', 1), 'a bare ask-done: nothing');
});

inbox_group('asks_from_text: only whole lines count', static function (): void {
    foreach ([
        '> [ask db | Q?]' => 'a quoted line',
        '>[ask db | Q?]' => 'a quote with no space',
        '`[ask db | Q?]`' => 'a line in backticks',
        '`[ask db | Q?]' => 'a line starting with a backtick',
        '- [ask db | Q?]' => 'a dash bullet',
        '* [ask db | Q?]' => 'a star bullet',
        '1. [ask db | Q?]' => 'a numbered item',
        '12. [ask db | Q?]' => 'a longer number',
        'Please answer [ask db | Q?]' => 'text before the bracket',
        'I think [ask db | Q?] is good' => 'a marker inside a sentence',
        'Done: [ask-done db]' => 'a done marker after text',
        '> [ask-done db]' => 'a quoted done marker',
        '- [ask-done db]' => 'a bulleted done marker',
        'x[ask db | Q?]' => 'a character glued before the bracket',
    ] as $line => $why) {
        assert_equal([], SessionStateService::asks_from_text("prose\n{$line}\nmore", 1), "{$why}: nothing");
    }
});

inbox_group('asks_from_text: code fences hide markers', static function (): void {
    assert_equal([], SessionStateService::asks_from_text("```\n[ask db | Q?]\n```", 1), 'inside a plain backtick fence: nothing');
    assert_equal([], SessionStateService::asks_from_text("```markdown\n[ask db | Q?]\n[ask-done x]\n```", 1), 'inside a fence with an info string: nothing');
    assert_equal([], SessionStateService::asks_from_text("~~~\n[ask db | Q?]\n~~~", 1), 'inside a tilde fence: nothing');
    ca_eq([ca_ask('real', 'Real?', [], 1)], SessionStateService::asks_from_text("```\n[ask fenced | Hidden?]\n```\n[ask real | Real?]", 1), 'a marker after the closing fence matches again');
    ca_eq([ca_ask('real', 'Real?', [], 1)], SessionStateService::asks_from_text("[ask real | Real?]\n```\n[ask fenced | Hidden?]\n```", 1), 'a marker before the fence still matches');
    ca_eq([ca_ask('real', 'Real?', [], 1)], SessionStateService::asks_from_text("~~~\n[ask fenced | Hidden?]\n~~~\n```\n[ask fenced2 | Hidden?]\n```\n[ask real | Real?]", 1), 'two fences of different kinds in turn');
    assert_equal([], SessionStateService::asks_from_text("```\n[ask-done db]\n```", 1), 'a done marker in a fence: nothing');
});

inbox_group('asks_from_text: the existing work line and status line extraction is not disturbed', static function (): void {
    $id = 'ca-work-1';
    $r = run_hook('codex/status.php', ['session_id' => $id, 'hook_event_name' => 'Stop', 'last_assistant_message' => "[work 12 | Goal text | feature]\n[ask q1 | Which?]\nNow: thinking\nWaiting on Andres: pick one."]);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], 'the hook still exits 0 with neutral JSON');
    assert_equal('Goal text', state_value($id, 'goal'), 'the work line still sets the goal');
    assert_equal('thinking', state_value($id, 'now'), 'Now: is still read');
    assert_equal('Waiting on Andres: pick one.', state_value($id, 'state'), 'the status line is still read');
});

// ---------------------------------------------------------------------------------------------------------------
// C. rollout_path
// ---------------------------------------------------------------------------------------------------------------

inbox_group('rollout_path: finds a thread rollout', static function (): void {
    $live = ca_next_id();
    $archived = ca_next_id();
    $live_path = ca_write_rollout($live, [ca_line('hello', 0)]);
    $archived_path = ca_write_rollout($archived, [ca_line('hello', 0)], true);
    assert_equal($live_path, CodexTranscriptService::rollout_path($live), 'a live thread is found under sessions/YYYY/MM/DD');
    assert_equal($archived_path, CodexTranscriptService::rollout_path($archived), 'an archived thread is found under archived_sessions');
    assert_equal(null, CodexTranscriptService::rollout_path(ca_next_id()), 'an unknown thread gives null');
    assert_equal(null, CodexTranscriptService::rollout_path(substr($live, 0, 20)), 'a prefix of an id is not a match');
    assert_equal(null, CodexTranscriptService::rollout_path(''), 'an empty id gives null');
    foreach (['../x', 'a/b', '..', 'a b', 'a.b', "a\0b", '*', '?', '[a-z]', '019a*', 'é', "x\n"] as $bad) {
        assert_equal(null, CodexTranscriptService::rollout_path($bad), 'an id with characters outside [A-Za-z0-9_-] gives null: ' . json_encode($bad));
    }
});

// ---------------------------------------------------------------------------------------------------------------
// D. SessionStateStore::update
// ---------------------------------------------------------------------------------------------------------------

inbox_group('SessionStateStore::update: read-modify-write of one field', static function (): void {
    $seen = [];
    $out = SessionStateStore::update('u1', 'asks', static function (mixed $current) use (&$seen): mixed {
        $seen[] = $current;

        return [['id' => 'a']];
    }, 100);
    assert_equal([null], $seen, 'an absent field is passed to the callback as null');
    assert_equal([['id' => 'a']], $out, 'update returns the new value');
    assert_equal(['value' => [['id' => 'a']], 'at' => 100], SessionStateStore::read('u1')['asks'] ?? null, 'the value is stored with the given at');

    $out = SessionStateStore::update('u1', 'asks', static function (mixed $current) use (&$seen): mixed {
        $seen[] = $current;

        return $current;
    }, 200);
    assert_equal([['id' => 'a']], $seen[1] ?? 'missing', 'the callback gets the decoded current value');
    assert_equal([['id' => 'a']], $out, 'returning the same value returns it');
    assert_equal(100, SessionStateStore::read('u1')['asks']['at'] ?? null, 'an unchanged value keeps its old at');

    $out = SessionStateStore::update('u1', 'asks', static fn (mixed $current): mixed => array_merge((array)$current, [['id' => 'b']]), 300);
    assert_equal([['id' => 'a'], ['id' => 'b']], $out, 'a changed value is returned');
    assert_equal(300, SessionStateStore::read('u1')['asks']['at'] ?? null, 'a changed value moves at');

    SessionStateStore::merge('u1', ['goal' => 'Keep me'], 50);
    SessionStateStore::update('u1', 'asks', static fn (mixed $c): mixed => $c, 400);
    assert_equal(['value' => 'Keep me', 'at' => 50], SessionStateStore::read('u1')['goal'] ?? null, 'other fields are untouched');

    $out = SessionStateStore::update('u1', 'asks', static fn (mixed $c): mixed => null, 500);
    assert_equal(null, $out, 'returning null returns null');
    assert_true(!array_key_exists('asks', SessionStateStore::read('u1')), 'and deletes the field');
    assert_true(array_key_exists('goal', SessionStateStore::read('u1')), 'only that field');

    $called = [];
    $out = SessionStateStore::update('u2', 'asks', static function (mixed $c) use (&$called): mixed {
        $called[] = $c;

        return null;
    }, 600);
    assert_equal([[null], null], [$called, $out], 'null on an absent field: the callback ran with null and nothing was stored');
    assert_equal([], SessionStateStore::read('u2'), 'no row appears');

    $before = time();
    SessionStateStore::update('u3', 'asks', static fn (mixed $c): mixed => ['x'], null);
    $at = SessionStateStore::read('u3')['asks']['at'] ?? 0;
    assert_true($at >= $before && $at <= time() + 1, 'without an at, the current time is used');

    $odd = [['id' => 'é', 'question' => 'Qué "tal" | ; [x]?', 'options' => [], 'closed_at' => null]];
    SessionStateStore::update('u4', 'asks', static fn (mixed $c): mixed => $odd, 700);
    SessionStateStore::update('u4', 'asks', static fn (mixed $c): mixed => $c, 800);
    assert_equal($odd, state_value('u4', 'asks'), 'a structured value with unicode, quotes and nulls round-trips');
    assert_equal(700, SessionStateStore::read('u4')['asks']['at'] ?? null, 'and an identical rewrite keeps at');
});

inbox_group('SessionStateStore::update: a throwing callback leaves nothing half done', static function (): void {
    SessionStateStore::update('u5', 'asks', static fn (mixed $c): mixed => [['id' => 'keep']], 100);

    try {
        SessionStateStore::update('u5', 'asks', static function (mixed $c): mixed {
            throw new RuntimeException('boom');
        }, 200);
    } catch (Throwable) {
    }

    assert_equal([['id' => 'keep']], state_value('u5', 'asks'), 'the stored value is unchanged');
    SessionStateStore::update('u5', 'asks', static fn (mixed $c): mixed => [['id' => 'later']], 300);
    assert_equal([['id' => 'later']], state_value('u5', 'asks'), 'and the next update works (no transaction is left open)');
});

inbox_group('SessionStateStore::update: concurrent writers lose nothing', static function (): void {
    global $root;
    SessionStateStore::update('counter', 'n', static fn (mixed $c): mixed => 0, 1);
    $script = $root . '/incr.php';
    file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; '
        . 'for ($i = 0; $i < 40; $i++) { \HostAgent\Stores\SessionStateStore::update("counter", "n", static fn ($c) => ((int)$c) + 1, 2 + $i); }');
    $procs = [];

    for ($i = 0; $i < 3; $i++) {
        $procs[] = proc_open(['php', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes[$i], null, getenv());
    }

    $codes = [];

    foreach ($procs as $i => $p) {
        fclose($pipes[$i][0]);
        stream_get_contents($pipes[$i][1]);
        stream_get_contents($pipes[$i][2]);
        $codes[] = proc_close($p);
    }

    assert_equal([0, 0, 0], $codes, 'three writer processes finish cleanly');
    SqliteDb::reset_connections_for_tests();
    assert_equal(120, state_value('counter', 'n'), 'three processes times forty increments is 120: every read-modify-write was serialised');
});

inbox_group('SessionStateStore::update: asks survive a new connection', static function (): void {
    $entries = [ca_entry('persist', 'Kept?', ['y', 'n'], 'open', 100, 100)];
    SessionStateStore::update('u6', 'asks', static fn (mixed $c): mixed => $entries, 100);
    SqliteDb::reset_connections_for_tests();
    ca_eq($entries, state_value('u6', 'asks'), 'the stored list reads back after the connections were reset');
});

// ---------------------------------------------------------------------------------------------------------------
// C. record_codex_asks
// ---------------------------------------------------------------------------------------------------------------

inbox_group('record_codex_asks: stores an ask from an assistant line, with the line time', static function (): void {
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('Thinking about it.', 0), ca_line("Here is my question.\n[ask db | Which database? | SQLite;Postgres]", 30)]);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('db', 'Which database?', ['SQLite', 'Postgres'], 'open', CA_BASE + 30, CA_BASE + 30, null)], ca_stored($id), 'found by thread id: the entry takes its time from the line timestamp (unix seconds)');
    $at = SessionStateStore::read($id)['asks']['at'] ?? null;
    SessionStateService::record_codex_asks($id, []);
    assert_equal($at, SessionStateStore::read($id)['asks']['at'] ?? null, 'a second run over the same rollout changes nothing');
    ca_eq([ca_entry('db', 'Which database?', ['SQLite', 'Postgres'], 'open', CA_BASE + 30, CA_BASE + 30, null)], ca_stored($id), 'and does not duplicate or restamp the entry');
    SqliteDb::reset_connections_for_tests();
    assert_equal(1, count(ca_stored($id)), 'the entry is there on a new connection');
});

inbox_group('record_codex_asks: an archived rollout is found too', static function (): void {
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask arch | From the archive?]', 5)], true);
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['arch'], array_column(ca_stored($id), 'id'), 'archived_sessions is searched');
});

inbox_group('record_codex_asks: transcript_path in the payload', static function (): void {
    global $root;
    $id = ca_next_id();
    $other = ca_next_id();
    $path = ca_write_rollout($other, [ca_line('[ask viapath | Via payload?]', 3)]);
    SessionStateService::record_codex_asks($id, ['transcript_path' => $path]);
    assert_equal(['viapath'], array_column(ca_stored($id), 'id'), 'a readable file under HOME/.codex/ is read');

    $id = ca_next_id();
    @mkdir($root . '/elsewhere', 0700, true);
    file_put_contents($root . '/elsewhere/rollout-x.jsonl', ca_line('[ask outside | Outside HOME .codex?]', 3));
    SessionStateService::record_codex_asks($id, ['transcript_path' => $root . '/elsewhere/rollout-x.jsonl']);
    assert_equal([], ca_stored($id), 'a path outside HOME/.codex/ is not read');
    SessionStateService::record_codex_asks($id, ['transcript_path' => $root . '/home/.codex/../../elsewhere/rollout-x.jsonl']);
    assert_equal([], ca_stored($id), 'a ../ path that resolves outside is not read either');
    SessionStateService::record_codex_asks($id, ['transcript_path' => '/etc/passwd']);
    assert_equal([], ca_stored($id), 'an unrelated file is not read');

    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask fallback | By thread id?]', 3)]);
    SessionStateService::record_codex_asks($id, ['transcript_path' => $root . '/home/.codex/sessions/2027/01/15/does-not-exist.jsonl']);
    assert_equal(['fallback'], array_column(ca_stored($id), 'id'), 'a missing transcript_path falls back to the rollout found by id');
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask fallback2 | By thread id?]', 3)]);
    SessionStateService::record_codex_asks($id, ['transcript_path' => $root . '/elsewhere/rollout-x.jsonl']);
    assert_equal(['fallback2'], array_column(ca_stored($id), 'id'), 'a refused transcript_path falls back to the rollout found by id');
    foreach ([null, 5, ['x'], ''] as $bad) {
        $id = ca_next_id();
        ca_write_rollout($id, [ca_line('[ask typed | Odd payload?]', 3)]);
        SessionStateService::record_codex_asks($id, ['transcript_path' => $bad]);
        assert_equal(['typed'], array_column(ca_stored($id), 'id'), 'a non-path transcript_path (' . json_encode($bad) . ') is ignored and the id lookup is used');
    }
});

inbox_group('record_codex_asks: which lines count', static function (): void {
    $id = ca_next_id();
    $marker = '[ask only | Should not store?]';
    ca_write_rollout($id, [
        ca_line($marker, 1, 'user'),
        ca_line($marker, 2, 'developer'),
        json_encode(['timestamp' => ca_ts(3), 'type' => 'event_msg', 'payload' => ['type' => 'agent_message', 'message' => $marker]]) . "\n",
        json_encode(['timestamp' => ca_ts(4), 'type' => 'event_msg', 'payload' => ['type' => 'task_complete', 'last_agent_message' => $marker]]) . "\n",
        json_encode(['timestamp' => ca_ts(5), 'type' => 'response_item', 'payload' => ['type' => 'function_call_output', 'output' => $marker]]) . "\n",
        json_encode(['timestamp' => ca_ts(6), 'type' => 'response_item', 'payload' => ['type' => 'reasoning', 'summary' => [['type' => 'summary_text', 'text' => $marker]]]]) . "\n",
        json_encode(['timestamp' => ca_ts(7), 'type' => 'response_item', 'payload' => ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'input_text', 'text' => $marker]]]]) . "\n",
        json_encode(['timestamp' => ca_ts(8), 'type' => 'turn_context', 'payload' => ['note' => $marker]]) . "\n",
    ]);
    SessionStateService::record_codex_asks($id, []);
    assert_equal([], ca_stored($id), 'user, developer, event_msg, task_complete, tool output, reasoning, a non-output_text item and other lines are all ignored');

    $id = ca_next_id();
    ca_write_rollout($id, [ca_line($marker, 1, 'user'), ca_line('[ask real | Real one?]', 2)]);
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['real'], array_column(ca_stored($id), 'id'), 'only the assistant line contributes when both are present');

    $id = ca_next_id();
    ca_write_rollout($id, [ca_line(['[ask m1 | One?]', 'prose between', '[ask m2 | Two? | a;b]'], 10)]);
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['m1', 'm2'], array_column(ca_stored($id), 'id'), 'every output_text of one line is read, in order');

    $id = ca_next_id();
    ca_write_rollout($id, [ca_line("```\n[ask fenced | Hidden?]\n```", 10), ca_line("> [ask quoted | Hidden?]\n- [ask bullet | Hidden?]", 11)]);
    SessionStateService::record_codex_asks($id, []);
    assert_equal([], ca_stored($id), 'the marker grammar applies: fenced, quoted and bulleted markers in a rollout store nothing');

    $id = ca_next_id();
    ca_write_rollout($id, [
        "not json at all [ask junk | Junk?]\n",
        '{"timestamp":"' . ca_ts(1) . '","type":"response_item","payload":{"type":"message","role":"assistant","content":[{"type":"output_text","text":"[ask broken | Cut off?]' . "\n",
        ca_line('[ask good | Still works?]', 20),
        "\n",
    ]);
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['good'], array_column(ca_stored($id), 'id'), 'malformed JSON lines that contain [ask are skipped without losing the valid line after them');
});

inbox_group('record_codex_asks: an ask evolves over the rollout', static function (): void {
    $id = ca_next_id();
    $first = ca_line('[ask a | First wording?]', 10);
    $path = ca_write_rollout($id, [$first]);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('a', 'First wording?', [], 'open', CA_BASE + 10, CA_BASE + 10)], ca_stored($id), 'opened');
    file_put_contents($path, ca_line('[ask a | Better wording? | x;y]', 20), FILE_APPEND);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('a', 'Better wording?', ['x', 'y'], 'open', CA_BASE + 10, CA_BASE + 20)], ca_stored($id), 'restated with other text: asked_at kept, updated_at moves');
    file_put_contents($path, ca_line('Settled. [ask-done a]', 25) . ca_line("Settled.\n[ask-done a]", 30), FILE_APPEND);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('a', 'Better wording?', ['x', 'y'], 'done', CA_BASE + 10, CA_BASE + 30, CA_BASE + 30)], ca_stored($id), 'a done marker line closes it at the line time');
    $at = SessionStateStore::read($id)['asks']['at'] ?? null;
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('a', 'Better wording?', ['x', 'y'], 'done', CA_BASE + 10, CA_BASE + 30, CA_BASE + 30)], ca_stored($id), 'replaying the whole rollout keeps it done');
    assert_equal($at, SessionStateStore::read($id)['asks']['at'] ?? null, 'and writes nothing');
    file_put_contents($path, ca_line('[ask a | Back again?]', 40), FILE_APPEND);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('a', 'Back again?', [], 'open', CA_BASE + 40, CA_BASE + 40, null)], ca_stored($id), 'a later ask with the same id reopens it');
});

inbox_group('record_codex_asks: a dismissed ask stays dismissed on replay, a later timestamp reopens it', static function (): void {
    $id = ca_next_id();
    $dismissed = ca_entry('dq', 'Old question?', ['a'], 'dismissed', CA_BASE + 5, CA_BASE + 50, CA_BASE + 50);
    SessionStateStore::update($id, 'asks', static fn (mixed $c): mixed => [$dismissed], CA_BASE + 50);
    $path = ca_write_rollout($id, [ca_line('[ask dq | Old question? | a]', 5), ca_line('[ask dq | Reworded?]', 50)]);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([$dismissed], ca_stored($id), 'asks at or before closed_at (even reworded) do not revive it');
    file_put_contents($path, ca_line('[ask dq | After dismissal?]', 60), FILE_APPEND);
    SessionStateService::record_codex_asks($id, []);
    ca_eq([ca_entry('dq', 'After dismissal?', [], 'open', CA_BASE + 60, CA_BASE + 60, null)], ca_stored($id), 'an ask line after closed_at reopens it');
});

inbox_group('record_codex_asks: two asks and the 20 entry cap through the rollout', static function (): void {
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line("[ask one | First?]\n[ask two | Second? | a;b]", 7)]);
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['one', 'two'], array_column(ca_stored($id), 'id'), 'two markers in one text are two entries');

    $id = ca_next_id();
    $lines = [];

    for ($i = 0; $i < 25; $i++) {
        $lines[] = ca_line(sprintf('[ask n%02d | Question %d?]', $i, $i), $i);
    }

    ca_write_rollout($id, $lines);
    SessionStateService::record_codex_asks($id, []);
    $ids = ca_ids(ca_stored($id));
    assert_equal(20, count($ids), 'twenty five asks leave 20');
    assert_true(in_array('n24', $ids, true) && !in_array('n00', $ids, true), 'the newest are kept and the oldest dropped');
});

inbox_group('record_codex_asks: multibyte ask text', static function (): void {
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask ñ1 | ¿Cuál?]', 1), ca_line('[ask enc | ¿Qué hacemos con "ñandú" y 日本語? | Sí;No;日本語]', 2)]);
    SessionStateService::record_codex_asks($id, []);
    $stored = ca_stored($id);
    assert_equal(['enc'], array_column($stored, 'id'), 'a non-ASCII id is not a marker, the next one is');
    ca_eq(['Sí', 'No', '日本語'], $stored[0]['options'] ?? null, 'multibyte options round-trip through the rollout and the database');
    assert_equal('¿Qué hacemos con "ñandú" y 日本語?', $stored[0]['question'] ?? null, 'and the question');
});

inbox_group('record_codex_asks: only the last 1 MiB is read', static function (): void {
    $id = ca_next_id();
    $lines = [ca_line('[ask ancient | Too far back?]', 1)];
    $filler = ca_pad_line(8192);

    for ($i = 0; $i < (int)(CA_TAIL / 8192) + 4; $i++) {
        $lines[] = $filler;
    }

    ca_write_rollout($id, $lines);
    SessionStateService::record_codex_asks($id, []);
    assert_equal([], ca_stored($id), 'an ask more than 1 MiB before the end is not read');

    $id = ca_next_id();
    $lines[] = ca_line('[ask recent | Near the end?]', 99);
    ca_write_rollout($id, $lines);
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['recent'], array_column(ca_stored($id), 'id'), 'one inside the tail is read from the same large file');

    $id = ca_next_id();
    $cut = ca_line('Intro text then [ask cutme | Cut question?]', 1);
    $good = ca_line('[ask goodone | Good question?]', 2);
    $head = ca_pad_line(2000);
    $tailFiller = ca_pad_line(CA_TAIL - 100 - strlen($good));
    assert_true(strlen($cut) > 120, 'fixture: the line to be cut is longer than the cut');
    ca_write_rollout($id, [$head, $cut, $tailFiller, $good]);
    clearstatcache();
    assert_equal(strlen($head) + strlen($cut) + CA_TAIL - 100, (int)filesize(ca_rollout_file($id)), 'fixture: the seek point falls 100 bytes before the end of the cut line');
    SessionStateService::record_codex_asks($id, []);
    assert_equal(['goodone'], array_column(ca_stored($id), 'id'), 'the line cut by the seek is skipped (its ask is not stored) and the whole line after it is read');
});

inbox_group('record_codex_asks: the cheap reject touches nothing', static function (): void {
    global $root;
    $db = $root . '/fast-reject.sqlite';
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('Just prose, no marker.', 1), "not json at all\n", '{"half": ' . "\n", ca_line('and more prose', 2)]);
    $r = ca_record_in_child($id, [], ['SESSIONS_SQLITE_FILE' => $db]);
    assert_equal([0, "ok\n", ''], [$r['exit'], $r['stdout'], $r['stderr']], 'a rollout with no [ask and broken lines returns quietly');
    assert_true(!file_exists($db), 'and the database file was never even created: no database access');

    $id2 = ca_next_id();
    ca_write_rollout($id2, [ca_line('[ask touched | Control case?]', 3)]);
    $r = ca_record_in_child($id2, [], ['SESSIONS_SQLITE_FILE' => $db]);
    assert_equal([0, "ok\n"], [$r['exit'], $r['stdout']], 'control: a rollout with an ask runs fine');
    assert_true(file_exists($db), 'control: and does create the database');

    $r = ca_record_in_child(ca_next_id(), [], ['SESSIONS_SQLITE_FILE' => $root . '/never-created.sqlite']);
    assert_equal([0, "ok\n", ''], [$r['exit'], $r['stdout'], $r['stderr']], 'no rollout at all returns quietly');
    assert_true(!file_exists($root . '/never-created.sqlite'), 'with no database access either');
});

inbox_group('record_codex_asks: never throws', static function (): void {
    global $root;
    $id = ca_next_id();
    SessionStateService::record_codex_asks($id, []);
    SessionStateService::record_codex_asks($id, ['transcript_path' => $root . '/nope/nope.jsonl']);
    SessionStateService::record_codex_asks('../../etc/passwd', []);
    SessionStateService::record_codex_asks('', []);
    SessionStateService::record_codex_asks(str_repeat('z', 500), []);
    SessionStateService::record_codex_asks($id, ['transcript_path' => $root . '/home/.codex']);
    assert_equal([], SessionStateStore::read($id), 'a missing rollout, a bad id and a directory as transcript_path are quietly ignored and store nothing');

    $broken = $root . '/broken.sqlite';
    (new PDO('sqlite:' . $broken))->exec('CREATE TABLE session_state (bogus TEXT)');
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask dberr | Database broken?]', 3)]);
    $r = ca_record_in_child($id, [], ['SESSIONS_SQLITE_FILE' => $broken]);
    assert_equal([0, "ok\n", ''], [$r['exit'], $r['stdout'], $r['stderr']], 'a database error is swallowed: no exception, no output, no warning');

    $id = ca_next_id();
    ca_write_rollout($id, ["{\"timestamp\":\"not a date\",\"type\":\"response_item\",\"payload\":{\"type\":\"message\",\"role\":\"assistant\",\"content\":[{\"type\":\"output_text\",\"text\":\"[ask baddate | Odd time?]\"}]}}\n", "{\"type\":\"response_item\",\"payload\":{\"type\":\"message\",\"role\":\"assistant\",\"content\":\"[ask nocontent | String content?]\"}}\n"]);
    $r = ca_record_in_child($id, [], []);
    assert_equal([0, "ok\n", ''], [$r['exit'], $r['stdout'], $r['stderr']], 'odd line shapes (bad timestamp, string content) do not throw');
});

// ---------------------------------------------------------------------------------------------------------------
// E. Hook wiring
// ---------------------------------------------------------------------------------------------------------------

/** @param array<string, mixed> $payload */
function ca_hook(string $id, string $event, array $payload = []): void
{
    $r = run_hook('codex/status.php', ['session_id' => $id, 'hook_event_name' => $event] + $payload);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], "{$id} {$event}: exit 0 and neutral JSON");
}

inbox_group('hook: PostToolUse stores an ask mid-turn', static function (): void {
    $id = ca_next_id();
    $path = ca_write_rollout($id, [ca_line('[ask mid | Asked mid turn? | yes;no]', 11)]);
    ca_hook($id, 'PostToolUse', ['tool_name' => 'Bash', 'tool_input' => ['command' => 'echo hi'], 'tool_response' => 'hi', 'transcript_path' => $path]);
    ca_eq([ca_entry('mid', 'Asked mid turn?', ['yes', 'no'], 'open', CA_BASE + 11, CA_BASE + 11)], ca_stored($id), 'the ask in the rollout is stored');
    assert_equal('working', SessionStatusStore::read_status($id)['status'] ?? null, 'the status write is unchanged');

    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask byid | Found by id?]', 12)]);
    ca_hook($id, 'PostToolUse', ['tool_name' => 'Bash', 'tool_input' => ['command' => 'echo hi'], 'tool_response' => 'hi']);
    assert_equal(['byid'], array_column(ca_stored($id), 'id'), 'with no transcript_path the rollout is found by the session id');
});

inbox_group('hook: Stop stores an ask next to the existing fields', static function (): void {
    $id = ca_next_id();
    $path = ca_write_rollout($id, [ca_line("Done.\n[ask end | Ask at the end?]", 21)]);
    ca_hook($id, 'Stop', ['last_assistant_message' => "[work 7 | Ask goal | feature]\nWaiting on Andres: the answer.", 'transcript_path' => $path]);
    assert_equal(['end'], array_column(ca_stored($id), 'id'), 'the ask is stored');
    assert_equal('Ask goal', state_value($id, 'goal'), 'the work line is still recorded');
    assert_equal('Waiting on Andres: the answer.', state_value($id, 'state'), 'so is the status line');
    assert_equal('idle', SessionStatusStore::read_status($id)['status'] ?? null, 'and the status write');

    $id = ca_next_id();
    $path = ca_write_rollout($id, [ca_line('[ask closeme | Will close?]', 1), ca_line('[ask-done closeme]', 2)]);
    ca_hook($id, 'Stop', ['last_assistant_message' => 'All planned work is done.', 'transcript_path' => $path]);
    assert_equal(['done'], array_column(ca_stored($id), 'state'), 'a done marker in the rollout closes it');
});

inbox_group('hook: nothing is written without an ask', static function (): void {
    $id = ca_next_id();
    $path = ca_write_rollout($id, [ca_line('Plain prose, nothing to ask.', 1)]);
    ca_hook($id, 'PostToolUse', ['tool_name' => 'Bash', 'tool_input' => ['command' => 'echo hi'], 'tool_response' => 'hi', 'transcript_path' => $path]);
    assert_equal([], SessionStateStore::read($id), 'PostToolUse over a rollout with no ask writes no state row');
    ca_hook($id, 'Stop', ['transcript_path' => $path]);
    assert_true(!state_has($id, 'asks'), 'Stop over it stores no asks field');

    $id = ca_next_id();
    ca_hook($id, 'Stop', ['last_assistant_message' => "[ask nowhere | Only in the message?]"]);
    assert_true(!state_has($id, 'asks'), 'a marker only in last_assistant_message (no rollout) stores nothing: asks come from the rollout');

    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask ignored | Not on this event?]', 1)]);
    ca_hook($id, 'UserPromptSubmit', ['prompt' => 'hello']);
    assert_true(!state_has($id, 'asks'), 'UserPromptSubmit does not record asks (only Stop and PostToolUse do)');
});

inbox_group('hook: a broken database or rollout never breaks the hook', static function (): void {
    global $root;
    $broken = $root . '/hook-broken.sqlite';
    (new PDO('sqlite:' . $broken))->exec('CREATE TABLE session_state (bogus TEXT)');
    $id = ca_next_id();
    ca_write_rollout($id, [ca_line('[ask dberr | Broken db?]', 1)]);
    $r = run_hook('codex/status.php', ['session_id' => $id, 'hook_event_name' => 'PostToolUse', 'tool_name' => 'Bash', 'tool_input' => ['command' => 'echo hi'], 'tool_response' => 'hi'], ['SESSIONS_SQLITE_FILE' => $broken]);
    assert_equal([0, "{}\n"], [$r['exit'], $r['stdout']], 'exit 0 and neutral JSON when the ask cannot be stored');
    assert_equal('working', (new PDO('sqlite:' . $broken))->query("SELECT status FROM session_status WHERE session_name = '{$id}'")->fetchColumn(), 'the status is still written');

    $id = ca_next_id();
    $path = ca_write_rollout($id, ["garbage [ask x\n", "\x00\xff\xfe [ask y\n"]);
    ca_hook($id, 'Stop', ['last_assistant_message' => 'All planned work is done.', 'transcript_path' => $path]);
    assert_equal('idle', SessionStatusStore::read_status($id)['status'] ?? null, 'a garbage rollout does not stop the status write');
    assert_true(!state_has($id, 'asks'), 'and stores nothing');
});

test_exit();
