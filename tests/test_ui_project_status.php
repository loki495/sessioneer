<?php
declare(strict_types=1);

/**
 * The web side of the Project status page, against a fake host agent (tests/fixtures/project_status_ui_agent.php, scenarios
 * from tests/lib/project_status_scenarios.php; never Dibs, git or a real agent): GET /project-status in its populated,
 * degraded (a card that says what failed, a count it could not read shown as a dash, a git failure on one repo), empty and
 * failed states and with the agent down, the stale list above the cards, escaping of every agent-supplied string, the
 * embed=1 variant, GET /project-status-data (the same body as JSON), GET /project-timeline (seven days newest first, the
 * degraded sources, the unknown project, the exact request the agent sees), the dashboard's link, and that the page's own
 * script is plain ES5. The browser behaviour (drill-down, 390px and 1100px+ layout) is test_ui_project_status_browser.php.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/free_port.php';
require __DIR__ . '/lib/project_status_scenarios.php';

/** @return array{process: resource, port: int}|null */
function psui_start_server(string $agentSocket): ?array
{
    $port = test_free_port();
    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', dirname(__DIR__) . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SESSIONEER_AGENT_SOCKET' => $agentSocket])
    );

    if (!is_resource($process)) {
        return null;
    }

    fclose($pipes[0]);
    $deadline = microtime(true) + 3.0;

    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);

        if ($conn !== false) {
            fclose($conn);

            return ['process' => $process, 'port' => $port];
        }

        usleep(50000);
    }

    proc_terminate($process);
    proc_close($process);

    return null;
}

/** @return list<array<string, mixed>> */
function psui_requests(string $log): array
{
    return array_map(static fn (string $l): array => json_decode($l, true), array_values(array_filter(explode("\n", (string)@file_get_contents($log)))));
}

$agentSocket = sys_get_temp_dir() . '/sessioneer-test-ui-project-status-agent.sock';
$log = sys_get_temp_dir() . '/sessioneer-test-ui-project-status.log';
$scenarioFile = sys_get_temp_dir() . '/sessioneer-test-ui-project-status-scenario.json';
@unlink($log);
putenv('PS_UI_LOG=' . $log);
putenv('PS_UI_SCENARIO=' . $scenarioFile);
/** @param array<string, mixed> $status @param array<string, mixed> $timelines */
$scenario = static function (array $status, array $timelines = []) use ($scenarioFile): void {
    file_put_contents($scenarioFile, json_encode(['status' => $status, 'timelines' => $timelines]));
};
$scenario(ps_page_populated(), ['sessioneer' => ps_timeline()]);

$agentHarness = start_harness(['php', __DIR__ . '/fixtures/project_status_ui_agent.php'], $agentSocket);
$server = psui_start_server($agentSocket);
$downServer = psui_start_server(sys_get_temp_dir() . '/sessioneer-test-ui-project-status-no-such-agent.sock');

if ($server === null || $downServer === null) {
    fwrite(STDERR, "project status: could not start php -S\n");
    stop_harness($agentHarness, $agentSocket);
    exit(1);
}

$base = "http://127.0.0.1:{$server['port']}";
$downBase = "http://127.0.0.1:{$downServer['port']}";

try {
    echo "Populated page\n";
    $r = curl_request('GET', "{$base}/project-status");
    $html = $r['body'];
    assert_equal(200, $r['status'], 'GET /project-status: 200');
    assert_contains('<title>Project status</title>', $html, 'the page has its title');
    assert_equal(3, substr_count($html, '<article class="ps-card'), 'one card per project, unmapped groups included');
    assert_contains('data-project="sessioneer"', $html, 'a card carries its project key');
    assert_contains('Stale (2)', $html, 'the stale list counts its items');
    assert_true(strpos($html, 'id="ps-stale"') < strpos($html, 'id="ps-cards"'), 'the stale list sits above the cards');
    assert_contains('Dropped task', $html, 'a stale item names its kind');
    assert_contains('href="#ps-sessioneer"', $html, 'a stale item links to its project card');
    assert_contains('id="ps-sessioneer"', $html, '... which has that anchor');
    assert_contains('Unmerged branch', $html, 'a stale branch item is listed');
    assert_contains('44 days', $html, '... with its age');
    assert_contains('Updated 2 min ago', $html, 'the page says how old the snapshot is');
    assert_true(!str_contains($html, 'refreshing'), 'a fresh cache is not marked as refreshing');
    assert_equal(0, preg_match('/class="ui-embed"|<body class/', $html), 'a plain visit has no embed class');

    preg_match('#<article class="ps-card[^"]*" id="ps-sessioneer".*?</article>#s', $html, $m);
    $card = $m[0] ?? '';
    assert_true($card !== '', 'the Sessioneer card is found');
    assert_true(preg_match('#ps-count-done">\s*<dt>Done</dt>\s*<dd>12</dd>#', $card) === 1, 'the done count is shown');
    assert_true(preg_match('#ps-count-in_progress">\s*<dt>In progress</dt>\s*<dd>2</dd>#', $card) === 1, 'the in-progress count is shown');
    assert_true(preg_match('#ps-count-planned">\s*<dt>Planned</dt>\s*<dd>5</dd>#', $card) === 1, 'the planned count is shown');
    assert_true(preg_match('#ps-count-bugs">\s*<dt>Bugs</dt>\s*<dd>1</dd>#', $card) === 1, 'the bug count is shown');
    assert_true(preg_match('#ps-count-requests">\s*<dt>Requests</dt>\s*<dd>3</dd>#', $card) === 1, 'the request count is shown');
    assert_contains('6 of 9 steps done', $card, 'the plan progress is shown');
    assert_contains('width: 67%', $card, '... as a bar');
    assert_contains('Next up', $card, 'the next-up task is shown');
    assert_contains('Start with the view', $card, '... with its handoff line');
    assert_equal(1, substr_count($card, 'ps-dropped'), 'exactly one in-flight task shows the dropped badge');
    assert_true(preg_match('#is-dropped"[^>]*data-task="2902".*?ps-dropped#s', $card) === 1, '... the one with no live session');
    assert_contains('href="/session?session=claude-headless-live"', $card, 'a live claim links to its session');
    assert_contains('Crash on save', $card, 'the bug list shows the bug');
    assert_contains('Export CSV', $card, 'the request list shows its requests');
    assert_contains('3 uncommitted', $card, 'git: dirty and untracked files are summed');
    assert_contains('3 unpushed', $card, 'git: unpushed commits');
    assert_contains('feat/old-idea', $card, 'git: an unmerged branch');
    assert_contains('44d', $card, '... with its age');
    assert_contains('Unmerged into master', $card, '... and the branch it is unmerged into');
    assert_contains('ps-sha">abc1234', $card, 'git: a recent commit');
    assert_contains('Worktrees', $card, 'git: sibling worktrees are listed');
    assert_contains('-wt-side', $card, '... by folder name');
    assert_contains('data-ps-timeline="sessioneer"', $card, 'a mapped card has its timeline fold');
    assert_contains('class="ui-chip ui-chip-ok">clean', $html, 'a clean repository says so');

    preg_match('#<article class="ps-card[^"]*" id="ps-group-9".*?</article>#s', $html, $m);
    $unmapped = $m[0] ?? '';
    assert_true($unmapped !== '', 'the unmapped card is found');
    assert_contains('no repo', $unmapped, 'an unmapped card says it has no repository');
    assert_true(!str_contains($unmapped, 'ps-git') && !str_contains($unmapped, 'data-ps-timeline'), '... and has neither a git section nor a timeline');

    echo "Escaping\n";
    assert_true(!str_contains($html, '<script>alert(1)</script>'), 'an agent string with a script tag is never emitted raw');
    assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $html, '... it is escaped');
    assert_contains('Fix &lt;b&gt;the&lt;/b&gt; thing &amp; more', $html, 'a commit subject is escaped');
    assert_true(!str_contains($html, '<b>the</b>'), '... not rendered');

    echo "Embed\n";
    $embed = curl_request('GET', "{$base}/project-status?embed=1")['body'];
    assert_contains('<body class="ui-embed">', $embed, 'embed=1 marks the body');
    assert_contains('ps-back', $embed, '... the back link is still in the markup for CSS to hide');

    echo "Degraded page\n";
    $scenario(ps_page_degraded());
    $html = curl_request('GET', "{$base}/project-status")['body'];
    preg_match('#<article class="ps-card[^"]*" id="ps-sessioneer".*?</article>#s', $html, $m);
    $card = $m[0] ?? '';
    assert_contains('is-degraded', $card, 'a degraded card is marked');
    assert_contains('Some data is missing.', $card, '... and says so');
    assert_contains('SESSIONEER_PROJECTS_SUMMARY_CMD is not set', $card, '... naming what failed');
    assert_contains('Plan 2894 could not be read', $card, '... every note, not just the first');
    assert_true(preg_match('#ps-count-done is-unknown"[^>]*>\s*<dt>Done</dt>\s*<dd>&ndash;</dd>#', $card) === 1, 'a count the host could not read is a dash');
    assert_true(!str_contains($card, '<dd>0</dd>'), '... never a zero');
    assert_contains('Git could not be read: Not a directory', $card, 'a failed repository says so on that card');
    assert_contains('degraded', $card, 'the card carries a degraded chip');
    assert_true(!str_contains($html, 'class="ps-plan"') || !str_contains($card, 'ps-plan'), 'a card without a plan has no plan bar');
    assert_contains('data-ps-stale="1"', $html, 'a stale cache is flagged for the page to poll');
    assert_contains('refreshing', $html, '... and said in words');
    preg_match('#<article class="ps-card[^"]*" id="ps-dotfiles".*?</article>#s', $html, $m);
    assert_true(!str_contains($m[0] ?? 'x', 'is-degraded'), 'a healthy card beside it is not degraded');

    echo "Empty page\n";
    $scenario(['ok' => true, 'generated_at' => gmdate('c'), 'cache' => ['hit' => false, 'stale' => false], 'projects' => [], 'stale_items' => []]);
    $html = curl_request('GET', "{$base}/project-status")['body'];
    assert_contains('data-ps-empty="1"', $html, 'no projects: the empty state');
    assert_contains('No projects to show', $html, '... in words');
    assert_contains('Nothing is stale.', $html, 'no stale items: says so');
    assert_equal(0, substr_count($html, '<article'), '... and draws no card');

    echo "Failed page\n";
    $scenario(['ok' => false, 'message' => 'Dibs list failed <b>badly</b>']);
    $r = curl_request('GET', "{$base}/project-status");
    assert_equal(200, $r['status'], 'a failed read still renders the page');
    assert_contains('data-ps-failed="1"', $r['body'], 'the failure banner is shown');
    assert_contains('Project status is unavailable.', $r['body'], '... with its heading');
    assert_contains('Dibs list failed &lt;b&gt;badly&lt;/b&gt;', $r['body'], '... and the host message, escaped');
    assert_equal(0, substr_count($r['body'], '<article'), 'no card and so no count is drawn');
    assert_true(!str_contains($r['body'], 'ps-count'), '... nor any partial count');
    assert_true(!str_contains($r['body'], 'id="ps-stale"'), '... nor a stale list');

    echo "Agent down\n";
    $r = curl_request('GET', "{$downBase}/project-status");
    assert_equal(200, $r['status'], 'an unreachable agent still renders the page');
    assert_contains('Project status is unavailable.', $r['body'], 'with the failure banner');
    assert_equal(0, substr_count($r['body'], '<article'), 'and no card');

    echo "GET /project-status-data\n";
    $scenario(ps_page_degraded());
    $r = curl_request('GET', "{$base}/project-status-data");
    $json = json_decode($r['body'], true);
    assert_equal(200, $r['status'], '200');
    assert_equal(true, $json['ok'] ?? null, 'ok');
    assert_equal(true, $json['stale'] ?? null, 'the stale flag is passed on');
    assert_contains('id="ps-sessioneer"', (string)($json['html'] ?? ''), 'html is the page body');
    assert_true(!str_contains((string)($json['html'] ?? ''), '<html'), '... without the document around it');
    assert_contains('no-store', $r['headers']['cache-control'] ?? '', 'the JSON is never cached');
    $scenario(['ok' => false, 'message' => 'down']);
    $json = json_decode(curl_request('GET', "{$base}/project-status-data")['body'], true);
    assert_equal([false, false], [$json['ok'] ?? null, $json['stale'] ?? null], 'a failed page: not ok, not stale');
    assert_contains('Project status is unavailable.', (string)($json['html'] ?? ''), '... with the banner as html');
    $json = json_decode(curl_request('GET', "{$downBase}/project-status-data")['body'], true);
    assert_equal([false, false], [$json['ok'] ?? null, $json['stale'] ?? null], 'the data endpoint answers with the agent down');

    echo "GET /project-timeline\n";
    $scenario(ps_page_populated(), ['sessioneer' => ps_timeline(), 'dotfiles' => ['ok' => true, 'project' => 'dotfiles', 'days' => [], 'degraded' => ['commits' => 'Not a directory', 'sessions' => 'db <locked>']]]);
    @unlink($log);
    $r = curl_request('GET', "{$base}/project-timeline?project=sessioneer");
    $json = json_decode($r['body'], true);
    assert_equal(200, $r['status'], '200');
    assert_equal(true, $json['ok'] ?? null, 'ok');
    $html = (string)($json['html'] ?? '');
    assert_equal(7, substr_count($html, 'class="ps-day"'), 'seven days');
    assert_true(strpos($html, 'data-date="' . gmdate('Y-m-d') . '"') < strpos($html, 'data-date="' . gmdate('Y-m-d', time() - 6 * 86400) . '"'), 'newest day first');
    assert_contains('today (UTC)', $html, 'today is marked');
    assert_contains('#2900 Service &lt;i&gt;done&lt;/i&gt;', $html, 'a closed task, escaped');
    assert_contains('ps-sha">abc1234', $html, 'a commit');
    assert_contains('href="/session?session=claude-headless-live"', $html, 'a session links to its page');
    assert_contains('Nothing recorded.', $html, 'an empty day says so');
    assert_true(!str_contains($html, 'Part of the timeline is missing'), 'a healthy timeline has no degraded note');
    $seen = psui_requests($log);
    assert_equal([['action' => 'project_timeline', 'project' => 'sessioneer']], $seen, 'the agent got exactly the action and the project key');

    $json = json_decode(curl_request('GET', "{$base}/project-timeline?project=dotfiles")['body'], true);
    assert_contains('Part of the timeline is missing.', (string)($json['html'] ?? ''), 'degraded sources are announced');
    assert_contains('Commits: Not a directory', (string)($json['html'] ?? ''), '... each with its message');
    assert_contains('Sessions: db &lt;locked&gt;', (string)($json['html'] ?? ''), '... escaped');
    assert_contains('No days to show.', (string)($json['html'] ?? ''), 'a timeline with no days says so');

    $json = json_decode(curl_request('GET', "{$base}/project-timeline?project=nope")['body'], true);
    assert_equal(['ok' => false, 'message' => 'Unknown project'], $json, 'an unknown project is an error with the host message');
    $json = json_decode(curl_request('GET', "{$base}/project-timeline")['body'], true);
    assert_equal(false, $json['ok'] ?? null, 'no project key: an error');
    @unlink($log);
    curl_request('GET', "{$base}/project-timeline?project=" . str_repeat('a', 400));
    assert_equal(100, strlen((string)(psui_requests($log)[0]['project'] ?? '')), 'an overlong key is cut before it reaches the agent');

    echo "Routing and links\n";
    assert_equal(404, curl_request('POST', "{$base}/project-status")['status'], 'POST /project-status: not routed');
    assert_equal(404, curl_request('GET', "{$base}/v2/project-status")['status'], 'GET /v2/project-status: not routed');
    $dash = curl_request('GET', "{$base}/")['body'];
    assert_contains('id="ui-project-status-link" href="/project-status"', $dash, 'the dashboard links to the page');
    assert_equal(200, curl_request('GET', "{$base}/js/ui-project-status.js")['status'], 'the page script is served');
    assert_equal(200, curl_request('GET', "{$base}/css/ui-project-status.css")['status'], 'the page stylesheet is served');
    $page = curl_request('GET', "{$base}/project-status")['body'];
    assert_true(preg_match('#/js/ui-project-status\.js\?v=\d+#', $page) === 1 && preg_match('#/css/ui-project-status\.css\?v=\d+#', $page) === 1, 'both assets are cache-busted');

    echo "Plain ES5\n";
    $js = (string)file_get_contents(dirname(__DIR__) . '/public/js/ui-project-status.js');
    $code = preg_replace('#/\*.*?\*/#s', '', $js) ?? '';
    $code = preg_replace('#//[^\n]*#', '', $code) ?? '';
    assert_equal(0, preg_match('/=>|`|\b(const|let|class)\s|\bnew (Set|Map|Promise)\b|\bfetch\(|\.(includes|startsWith|endsWith)\(/', $code), 'the script uses no ES6 syntax or API');
} finally {
    foreach ([$server, $downServer] as $s) {
        if ($s !== null) {
            proc_terminate($s['process']);
            proc_close($s['process']);
        }
    }

    stop_harness($agentHarness, $agentSocket);
    @unlink($log);
    @unlink($scenarioFile);
}

test_exit();
