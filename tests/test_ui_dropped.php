<?php
declare(strict_types=1);

/**
 * The web side of the dashboard's "Dropped work" group, without a browser (test_ui_dropped_browser.php has the page
 * behaviour). Written before the implementation, from the Contract only. Intent notes per group:
 *  - view: App\Views\UiView::dropped_html() is '' unless the list reply's dropped_work is ok === true with items; else a
 *    server-rendered section #ui-dropped with the heading "Dropped work (N)" and one row per valid item (escaped title,
 *    #id, the how chip, the workdir basename, a git summary, and the Resume in new worker button, disabled with an
 *    explaining title when the item cannot be resumed); every string is escaped and a malformed item is skipped;
 *  - dashboard: GET / carries the section inside #ui-panel-sessions in #ui-dropped-slot directly after #ui-cards when
 *    the host list has an ok dropped_work with items, and no section for an absent key, ok false or no items or an
 *    unreachable host;
 *  - action: POST /action dropped_resume forwards exactly {action, task_id} (a digits-only string) to the host and returns
 *    the host reply unchanged (success and refusals); a missing or non-digit id is a handled ok false that never reaches
 *    the host; it has the same POST, CSRF and same-origin guards as every other action.
 * Runs against tests/fixtures/dropped_agent.php (a recording fake host agent); never starts a session.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/dropped.php';

use App\Views\UiView;

/** Parses an HTML fragment. */
function dom(string $html): DOMXPath
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>');

    return new DOMXPath($doc);
}

/** @return list<DOMElement> */
function nodes(DOMXPath $x, string $query, ?DOMNode $context = null): array
{
    $list = $context === null ? $x->query($query) : $x->query($query, $context);

    return $list === false ? [] : array_values(iterator_to_array($list));
}

function text_of(DOMNode $node): string
{
    return trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

const BUTTON_QUERY = './/button[@data-act="dropped-resume"]';

/** The row that holds the Resume button of $taskId (the closest ancestor that has no other Resume button). */
function row_of(DOMXPath $x, int $taskId): ?DOMElement
{
    foreach (nodes($x, '//button[@data-act="dropped-resume"][@data-task="' . $taskId . '"]') as $button) {
        $row = $button->parentNode;

        while ($row instanceof DOMElement && count(nodes($x, BUTTON_QUERY, $row)) < 2) {
            if (!($row->parentNode instanceof DOMElement) || count(nodes($x, BUTTON_QUERY, $row->parentNode)) > 1) {
                break;
            }
            $row = $row->parentNode;
        }

        return $row instanceof DOMElement ? $row : null;
    }

    return null;
}

$items = [
    dropped_item(101, ['title' => 'Fix the login redirect', 'how' => 'lapsed', 'workdir' => '/home/user/www/alpha-app', 'git' => ['branch' => 'feat/login', 'dirty' => 2, 'unpushed' => 1], 'can_resume' => true]),
    dropped_item(102, ['title' => 'Old codex task', 'how' => 'abandoned', 'agent' => 'codex', 'workdir' => null, 'git' => null, 'can_resume' => false]),
];

inbox_group('view: nothing to show', static function () use ($items): void {
    assert_true(method_exists(UiView::class, 'dropped_html'), 'App\Views\UiView::dropped_html exists');
    foreach ([
        'no dropped_work key' => ['ok' => true, 'sessions' => []],
        'an empty list reply' => [],
        'dropped_work null' => ['dropped_work' => null],
        'dropped_work a string' => ['dropped_work' => 'oops'],
        'dropped_work an empty array' => ['dropped_work' => []],
        'ok false' => ['dropped_work' => ['ok' => false, 'items' => []]],
        'ok false even with items' => ['dropped_work' => ['ok' => false, 'items' => $items]],
        'ok a truthy string' => ['dropped_work' => ['ok' => '1', 'items' => $items]],
        'ok 1' => ['dropped_work' => ['ok' => 1, 'items' => $items]],
        'ok missing' => ['dropped_work' => ['items' => $items]],
        'ok true but no items' => ['dropped_work' => ['ok' => true, 'items' => []]],
        'ok true, items key missing' => ['dropped_work' => ['ok' => true]],
        'ok true, items not an array' => ['dropped_work' => ['ok' => true, 'items' => 'x']],
    ] as $label => $reply) {
        assert_equal('', UiView::dropped_html($reply), "{$label}: the empty string");
    }
});

inbox_group('view: the section and its rows', static function () use ($items): void {
    $html = UiView::dropped_html(['dropped_work' => dropped_work($items)]);
    $x = dom($html);
    $section = nodes($x, '//section[@id="ui-dropped"]');
    assert_equal(1, count($section), 'one section#ui-dropped');
    assert_equal('ui-card ui-card-flat ui-col', $section[0]->getAttribute('class') ?? '', 'with the card classes');
    $heading = nodes($x, '//section[@id="ui-dropped"]//*[self::h2 or self::h3 or self::summary or self::header]');
    assert_true($heading !== [] && text_of($heading[0]) === 'Dropped work (2)', 'headed "Dropped work (2)"; got ' . json_encode($heading !== [] ? text_of($heading[0]) : null));
    $buttons = nodes($x, BUTTON_QUERY);
    assert_equal(['101', '102'], array_map(static fn (DOMElement $b): string => $b->getAttribute('data-task'), $buttons), 'one Resume button per item, in order, with data-task');

    $row = row_of($x, 101);
    assert_true($row !== null, 'row 101 can be found around its button');
    $rowText = $row !== null ? text_of($row) : '';
    assert_contains('Fix the login redirect', $rowText, '101: the title');
    assert_contains('#101', $rowText, '101: #<task_id>');
    assert_contains('alpha-app', $rowText, '101: the workdir basename');
    assert_true(!str_contains($rowText, '/home/user/www'), '101: not the whole path');
    $chips = array_map('text_of', nodes($x, './/*[contains(concat(" ", normalize-space(@class), " "), " ui-chip ")]', $row));
    assert_true(in_array('lapsed', $chips, true), '101: the how is a ui-chip; chips: ' . json_encode($chips));
    assert_contains('feat/login', $rowText, '101: the git branch');
    assert_true(preg_match('/(\b2\s*dirty|dirty\s*:?\s*2\b)/i', $rowText) === 1, '101: the dirty count (2) next to the word dirty; got ' . json_encode($rowText));
    assert_true(preg_match('/(\b1\s*unpushed|unpushed\s*:?\s*1\b)/i', $rowText) === 1, '101: the unpushed count (1) next to the word unpushed');

    $button = $buttons[0] ?? null;
    assert_equal('button', $button?->tagName, '101: a button element');
    assert_equal('button', $button?->getAttribute('type'), '101: type=button (never submits a form)');
    assert_true(in_array('ui-btn', preg_split('/\s+/', (string)$button?->getAttribute('class')) ?: [], true), '101: class ui-btn');
    assert_equal('Resume in new worker', $button !== null ? text_of($button) : null, '101: the label');
    assert_true($button !== null && !$button->hasAttribute('disabled'), '101: enabled');

    $row2 = row_of($x, 102);
    $row2Text = $row2 !== null ? text_of($row2) : '';
    assert_contains('Old codex task', $row2Text, '102: the title');
    assert_contains('#102', $row2Text, '102: the id');
    assert_true(in_array('abandoned', array_map('text_of', nodes($x, './/*[contains(concat(" ", normalize-space(@class), " "), " ui-chip ")]', $row2)), true), '102: the how chip');
    assert_true(!str_contains(strtolower($row2Text), 'dirty') && !str_contains(strtolower($row2Text), 'unpushed'), '102: no git summary when git is null');
    $disabled = $buttons[1] ?? null;
    assert_true($disabled !== null && $disabled->hasAttribute('disabled'), '102: the button is disabled (can_resume false)');
    assert_true($disabled !== null && trim($disabled->getAttribute('title')) !== '', '102: with a title that explains why');
    assert_true($disabled !== null && stripos($disabled->getAttribute('title'), 'workdir') !== false || stripos((string)$disabled?->getAttribute('title'), 'folder') !== false || stripos((string)$disabled?->getAttribute('title'), 'directory') !== false, '102: the title mentions the missing workdir; got ' . json_encode($disabled?->getAttribute('title')));
    assert_equal('102', $disabled?->getAttribute('data-task'), '102: still carries data-task');
    assert_true(!str_contains($html, ' onclick=') && !str_contains($html, '<script'), 'no inline handler and no script in the markup');
});

inbox_group('view: every string is escaped', static function (): void {
    $evil = '<script>alert(1)</script> "double" \'single\' & <img src=x onerror=alert(2)>';
    $html = UiView::dropped_html(['dropped_work' => dropped_work([
        dropped_item(201, ['title' => $evil, 'how' => '<b>how</b>"', 'workdir' => '/home/x/<i>dir"x', 'git' => ['branch' => '"><svg onload=alert(3)>', 'dirty' => 1, 'unpushed' => 0]]),
    ])]);
    $x = dom($html);
    assert_equal([], nodes($x, '//script'), 'no script element');
    assert_equal([], nodes($x, '//img'), 'no img element');
    assert_equal([], nodes($x, '//svg'), 'no svg element');
    assert_equal([], nodes($x, '//b | //i'), 'no injected b or i element');
    assert_true(!str_contains($html, '<script>alert(1)') && !str_contains($html, '<img src=x') && !str_contains($html, '<svg onload'), 'the raw markup has none of the payloads');
    $row = row_of($x, 201);
    assert_true($row !== null && str_contains(text_of($row), $evil), 'the title shows as the literal text');
    assert_true($row !== null && str_contains(text_of($row), '<i>dir"x'), 'the workdir basename is literal text too');
    foreach (nodes($x, '//*[@*]') as $el) {
        foreach ($el->attributes as $attr) {
            assert_true(!preg_match('/^on/i', $attr->name), 'no on* attribute (' . $attr->name . ')');
        }
    }
    assert_equal(['201'], array_map(static fn (DOMElement $b): string => $b->getAttribute('data-task'), nodes($x, BUTTON_QUERY)), 'the button still works with data-task');
});

inbox_group('view: malformed items are skipped, a sparse one does not break', static function (): void {
    $warnings = [];
    set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
    try {
        $html = UiView::dropped_html(['dropped_work' => ['ok' => true, 'items' => [
            'not an array', 5, null, ['title' => 'no id'], ['task_id' => '301', 'title' => 'string id'], ['task_id' => 1.5, 'title' => 'float id'], ['task_id' => null, 'title' => 'null id'],
            dropped_item(302, ['title' => 'The good one']),
            ['task_id' => 303, 'title' => 'Bare item'],
        ], 'fetched_at' => time()]]);
    } finally {
        restore_error_handler();
    }
    $x = dom($html);
    assert_equal(['302', '303'], array_map(static fn (DOMElement $b): string => $b->getAttribute('data-task'), nodes($x, BUTTON_QUERY)), 'only the rows with an integer task_id are drawn');
    assert_true(!str_contains($html, 'no id') && !str_contains($html, 'string id') && !str_contains($html, 'float id') && !str_contains($html, 'null id'), 'the skipped titles are not in the markup');
    $heading = nodes($x, '//section[@id="ui-dropped"]//*[self::h2 or self::h3 or self::summary or self::header]');
    assert_equal('Dropped work (2)', $heading !== [] ? text_of($heading[0]) : null, 'the heading counts the rows drawn');
    assert_equal([], $warnings, 'no PHP warning or notice, even for an item with only task_id and title');
    $bare = row_of($x, 303);
    assert_true($bare !== null && str_contains(text_of($bare), 'Bare item') && str_contains(text_of($bare), '#303'), 'the bare item still shows its title and id');
});

$scratch = sys_get_temp_dir() . '/sessioneer-test-ui-dropped-' . getmypid();
$rows = [inbox_ui_row('dr-a', 'idle'), inbox_ui_row('dr-b', 'needs_prompt')];
$stack = dropped_start_stack($scratch, ['rows' => $rows, 'list_extra' => ['dropped_work' => dropped_work($items)]]);
$down = dropped_start_stack($scratch . '-down', [], false);
$base = $stack['base'];
$jar = tempnam(sys_get_temp_dir(), 'sessioneer-dropped-web');
$logPath = $stack['log_path'];
register_shutdown_function(static function () use ($stack, $down, $jar): void {
    ($stack['stop'])();
    ($down['stop'])();
    @unlink($jar);
});

/** @return array{status: int, body: string, csrf: string} */
$page = static function () use ($base, $jar): array {
    $r = curl_request('GET', "{$base}/", [], $jar);

    return ['status' => $r['status'], 'body' => $r['body'], 'csrf' => preg_match('/id="ui-app" data-csrf="([^"]+)"/', $r['body'], $m) === 1 ? $m[1] : ''];
};
$home = $page();
$csrf = $home['csrf'];
assert_equal(200, $home['status'], 'GET /: 200');
assert_true($csrf !== '', 'GET /: the page embeds a CSRF token');
$set = static function (array $state) use ($stack, $rows): void {
    ($stack['state'])($state + ['rows' => $rows]);
};
$resumeCalls = static fn (): array => array_map(static fn (array $r): array => array_diff_key($r, ['_t' => 1]), inbox_requests($logPath, 'dropped_resume'));
$post = static function (array $fields, bool $withCsrf = true, array $extra = []) use ($base, $csrf, $jar): array {
    $reply = curl_request('POST', $base . '/action', array_merge($extra, ['-d', http_build_query($fields + ($withCsrf ? ['csrf_token' => $csrf] : []))]), $jar);

    return [$reply['status'], json_decode($reply['body'], true), $reply['body']];
};

inbox_group('dashboard: the section is rendered into the sessions panel', static function () use ($home, $page, $set, $items): void {
    $body = $home['body'];
    assert_equal(1, preg_match_all('/id="ui-dropped"/', $body), 'one #ui-dropped section in GET /');
    assert_equal(1, preg_match_all('/id="ui-dropped-slot"/', $body), 'in one #ui-dropped-slot');
    assert_equal(1, preg_match('#<div id="ui-pool" hidden></div>\s*</div>\s*<div id="ui-dropped-slot">\s*<section id="ui-dropped" class="ui-card ui-card-flat ui-col">#', $body), 'the slot follows the #ui-cards div directly and holds the section');
    $panelStart = strpos($body, 'id="ui-panel-sessions"');
    $panelEnd = strpos($body, 'id="ui-panel-search"');
    $at = strpos($body, 'id="ui-dropped"');
    assert_true($panelStart !== false && $panelEnd !== false && $at !== false && $panelStart < $at && $at < $panelEnd, 'inside #ui-panel-sessions');
    assert_true($at !== false && $at < (int)strpos($body, 'id="ui-filter-empty"'), 'before the "Nothing matches this filter" line');
    $x = dom($body);
    assert_equal(['101', '102'], array_map(static fn (DOMElement $b): string => $b->getAttribute('data-task'), nodes($x, '//*[@id="ui-dropped"]//button[@data-act="dropped-resume"]')), 'with a button per item');
    assert_equal(1, count(nodes($x, '//*[@id="ui-dropped"]//button[@data-act="dropped-resume"][@disabled]')), 'one disabled (the item with no workdir)');
    $heading = nodes($x, '//*[@id="ui-dropped"]//*[self::h2 or self::h3 or self::summary or self::header]');
    assert_equal('Dropped work (2)', $heading !== [] ? text_of($heading[0]) : null, 'headed Dropped work (2)');

    $set(['list_extra' => ['dropped_work' => dropped_work([dropped_item(401, ['title' => '<script>window.__xss=1</script>"><img src=x onerror=alert(1)>'])])]]);
    $evil = $page()['body'];
    assert_true(!str_contains($evil, '<script>window.__xss') && !str_contains($evil, '<img src=x onerror'), 'a hostile title is escaped in the whole page');
    assert_true(str_contains($evil, '&lt;script&gt;window.__xss=1&lt;/script&gt;'), 'and shows up entity-encoded');
});

inbox_group('dashboard: no section when there is nothing to show', static function () use ($page, $set, $items): void {
    foreach ([
        'the key absent' => [],
        'ok false' => ['list_extra' => ['dropped_work' => ['ok' => false, 'items' => []]]],
        'ok false with items' => ['list_extra' => ['dropped_work' => ['ok' => false, 'items' => $items]]],
        'ok true, no items' => ['list_extra' => ['dropped_work' => dropped_work([])]],
        'a key of the wrong type' => ['list_extra' => ['dropped_work' => 'nope']],
    ] as $label => $state) {
        $set($state);
        $r = $page();
        assert_equal(200, $r['status'], "{$label}: the page loads");
        assert_true(!str_contains($r['body'], 'id="ui-dropped"'), "{$label}: no #ui-dropped section");
        assert_true(!str_contains($r['body'], 'data-act="dropped-resume"'), "{$label}: no Resume button");
        assert_equal(1, preg_match('#<div id="ui-dropped-slot">\s*</div>#', $r['body']), "{$label}: the slot is there and empty");
        assert_true(str_contains($r['body'], 'id="ui-cards"'), "{$label}: and the dashboard is otherwise intact");
    }
    $set(['list_extra' => ['dropped_work' => dropped_work($items)]]);
});

inbox_group('POST /action dropped_resume: forwarded as {action, task_id}', static function () use ($post, $resumeCalls, $stack, $logPath, $set, $items): void {
    @unlink($logPath);
    [$status, $body] = $post(['action' => 'dropped_resume', 'task_id' => '101']);
    assert_equal([200, true, 'claude-headless-9990'], [$status, $body['ok'] ?? null, $body['name'] ?? null], 'ok, with the host reply (name of the new session)');
    assert_equal([['action' => 'dropped_resume', 'task_id' => '101']], $resumeCalls(), 'the host got exactly {action, task_id} once, the id as a digits-only string');
    @unlink($logPath);
    $post(['action' => 'dropped_resume', 'task_id' => '102', 'workdir' => '/tmp/evil', 'conversation_id' => 'evil', 'agent_session_id' => 'evil', 'command' => 'rm -rf /', 'resume' => 'sessioneer --resume evil', 'model' => 'opus', 'profile' => 'work', 'prompt' => 'evil']);
    assert_equal([['action' => 'dropped_resume', 'task_id' => '102']], $resumeCalls(), 'extra client keys (workdir, conversation id, command, model ...) are dropped');
    @unlink($logPath);
    $post(['action' => 'dropped_resume', 'task_id' => '1234567890']);
    assert_equal('1234567890', $resumeCalls()[0]['task_id'] ?? null, 'a 10-digit id goes through as the string');

    foreach ([
        ['ok' => false, 'message' => 'Claude quota is at 93%, over the park line'],
        ['ok' => false, 'message' => 'That step already has a worker'],
        ['ok' => true, 'name' => 'claude-headless-77', 'packet' => 'Continue from the handoff', 'extra' => ['k' => 1]],
    ] as $reply) {
        ($stack['state'])(['rows' => [inbox_ui_row('dr-a', 'idle')], 'dropped_replies' => [$reply]]);
        [$status, $body] = $post(['action' => 'dropped_resume', 'task_id' => '101']);
        assert_equal([200, $reply], [$status, $body], 'the host reply comes back unchanged: ' . json_encode($reply['message'] ?? $reply['name']));
    }
});

inbox_group('POST /action dropped_resume: a bad id never reaches the host', static function () use ($post, $resumeCalls, $logPath, $stack): void {
    ($stack['state'])(['rows' => [inbox_ui_row('dr-a', 'idle')]]);
    @unlink($logPath);
    $cases = [
        'a missing id' => [],
        'an empty id' => ['task_id' => ''],
        'a word' => ['task_id' => 'abc'],
        'digits then letters' => ['task_id' => '12x'],
        'a negative number' => ['task_id' => '-5'],
        'a decimal' => ['task_id' => '1.5'],
        'two numbers' => ['task_id' => '1 2'],
        'a shell fragment' => ['task_id' => '5; touch /tmp/x'],
        'a path' => ['task_id' => '../../x'],
        'an array' => ['task_id' => ['101']],
        'a blank' => ['task_id' => '   '],
    ];

    foreach ($cases as $label => $fields) {
        [$status, $body] = $post(['action' => 'dropped_resume'] + $fields);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false (status {$status})");
        assert_true(is_string($body['message'] ?? null) && $body['message'] !== '' && $body['message'] !== 'Unknown action', "{$label}: with a message that is not 'Unknown action'");
    }

    assert_equal([], $resumeCalls(), 'none of them reached the host agent');
});

inbox_group('POST /action dropped_resume: guards', static function () use ($base, $jar, $csrf, $resumeCalls, $logPath, $stack): void {
    ($stack['state'])(['rows' => [inbox_ui_row('dr-a', 'idle')]]);
    @unlink($logPath);
    $fields = 'action=dropped_resume&task_id=101';
    assert_equal(403, curl_request('POST', $base . '/action', ['-d', $fields], $jar)['status'], 'without a CSRF token: 403');
    assert_equal(403, curl_request('POST', $base . '/action', ['-d', 'csrf_token=nope&' . $fields], $jar)['status'], 'with a wrong CSRF token: 403');
    assert_equal(403, curl_request('POST', $base . '/action', ['-H', 'Origin: http://attacker.example', '-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar)['status'], 'from another origin: 403');
    assert_equal(403, curl_request('POST', $base . '/action', ['-d', $fields])['status'], 'with no session cookie: 403');
    assert_equal(405, curl_request('GET', $base . '/action?' . $fields, [], $jar)['status'], 'as a GET: 405');
    assert_equal([], $resumeCalls(), 'none of the refused requests reached the host agent');
    $same = curl_request('POST', $base . '/action', ['-H', 'Origin: ' . $base, '-d', 'csrf_token=' . urlencode($csrf) . '&' . $fields], $jar);
    assert_equal(200, $same['status'], 'with the token and the same origin: 200');
    assert_equal(1, count($resumeCalls()), 'and exactly one host call');
});

inbox_group('degrade: no host agent', static function () use ($down): void {
    $downJar = tempnam(sys_get_temp_dir(), 'sessioneer-dropped-down');
    $page = curl_request('GET', $down['base'] . '/', [], $downJar);
    assert_equal(200, $page['status'], 'the dashboard still loads');
    assert_true(!str_contains($page['body'], 'id="ui-dropped"'), 'with no dropped section');
    $token = preg_match('/id="ui-app" data-csrf="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
    $reply = curl_request('POST', $down['base'] . '/action', ['-d', 'csrf_token=' . urlencode($token) . '&action=dropped_resume&task_id=101'], $downJar);
    $body = json_decode($reply['body'], true);
    assert_true($reply['status'] < 500 && is_array($body) && ($body['ok'] ?? null) === false && is_string($body['message'] ?? null), 'dropped_resume answers a handled ok false with a message (status ' . $reply['status'] . ')');
    @unlink($downJar);
});

test_exit();
