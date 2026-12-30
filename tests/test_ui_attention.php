<?php
declare(strict_types=1);

/**
 * Attention page, step 21 of Dibs plan 2996 (task 3082), Contract item 6 (web side), against a real php -S and a fake host
 * agent (tests/fixtures/attention_ui_agent.php, builders in tests/lib/attention_ui.php; never a real agent, Dibs or tmux).
 * Written from the Contract only. The browser behaviour of the badge and the Continue button is test_ui_attention_browser.php.
 *
 * API and markup assumed (decisions of this test builder are listed in the report):
 *   GET /attention: one `attention` host call; all=1 (exactly) also one `project_status` call and a section[data-section=projects];
 *   #attn[data-csrf]; h1 "Attention"; a[data-attention-toggle] "Show all" -> /attention?all=1 or "Action only" -> /attention (embed=1 kept);
 *   section[data-section=needs-you] headed "Needs you (N)" (N = plan lines with needs_action) with "Nothing needs you right now." when
 *   empty; section[data-section=loose-ends] headed "Loose ends (N)" (the reply's unattached items, linked to /archived-session or
 *   /session by agent_session_id); section[data-section=other-plans] only with all=1 (the lines that need no action).
 *   Plan line: details[data-plan=<id>][data-state=<state>]; summary = state label (Stalled, Waiting on you, Ready to merge, Active,
 *   Finished, Unknown), title, "Next: #<id> <title>" or "No open step", "Owner: <owner label>"; body = reason, project label, next_line,
 *   handoff, the stall mark's reason, attached loose end details; button[data-act=attention-continue][data-plan=<id>] "Continue" and
 *   [data-attn-msg] only when can_continue. Task 3169: every line with a next step that is not finished also has
 *   button[data-act=attention-form][data-mode=continue|manager] "Continue in form" / "New manager" carrying the line's launch hints
 *   as data-workdir/agent/profile/model (blank ones left out), a [data-attn-msg], and "Owned by <label>" when it has an owner.
 *   POST /action attention_prefill: plan_id digits and mode continue|manager, or a handled ok false with no host call. Banners: "Attention failed: <message>" for a host failure or an unreachable agent; one
 *   per failed source (text mentions project / loose end / wake / dibs). Every host string is escaped.
 *   GET /attention-count -> JSON {ok, count} from one `attention_count` host call. POST /action attention_continue: plan_id digits or
 *   {ok false, message "A numeric plan id is required"} with no host call; otherwise one host call and the reply passes through.
 *   Footer: footer.ui-attn-footer with a[data-attention-link][href=/attention] and b[data-attention-badge][hidden] on /attention,
 *   /loose-ends, /project-status, /history-search; the dashboard has the link in nav.ui-tabbar, the live and archived session pages
 *   in .sess-bar2; none of these anywhere with embed=1. public/js/ui-attention.js and ui-attention-badge.js are plain ES5 and loaded.
 *
 * Groups: page and host calls, sections and plan lines, form buttons, empty state, escaping, banners, embed, count endpoint,
 * continue action, prefill action, footer link everywhere, scripts.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/project_status_scenarios.php';
require __DIR__ . '/lib/attention_ui.php';

$stack = attn_start_stack(sys_get_temp_dir() . '/sessioneer-test-ui-attention-' . getmypid(), ['attention' => attn_populated(), 'project_status' => ps_page_populated(), 'count' => ['ok' => true, 'count' => 2, 'stale' => false]]);
$base = $stack['base'];
$downBase = $stack['down_base'];
register_shutdown_function($stack['stop']);

function section(DOMXPath $x, string $name): ?DOMElement
{
    return attn_nodes($x, '//section[@data-section="' . $name . '"]')[0] ?? null;
}

function line(DOMXPath $x, int $id): ?DOMElement
{
    return attn_nodes($x, '//details[@data-plan="' . $id . '"]')[0] ?? null;
}

/** @return list<int> plan ids of the lines inside a node, in page order */
function line_ids(DOMXPath $x, ?DOMNode $within): array
{
    return array_map(static fn (DOMElement $d): int => (int)$d->getAttribute('data-plan'), attn_in($x, $within, './/details[@data-plan]'));
}

function group(string $title, callable $body): void
{
    echo "{$title}\n";
    $body();
}

$get = static function (string $path, ?string $url = null) use ($base): array {
    $r = curl_request('GET', ($url ?? $base) . $path);

    return [$r, attn_dom($r['body']), attn_text($r['body'])];
};
$set = static function (array $state) use ($stack): void {
    ($stack['state'])($state);
};
$standard = static function (array $over = []) use ($set): void {
    $set($over + ['attention' => attn_populated(), 'project_status' => ps_page_populated(), 'count' => ['ok' => true, 'count' => 2, 'stale' => false]]);
};

group('the default page: one host call, action only', static function () use ($get, $stack, $standard): void {
    $standard();
    [$r, $x, $text] = $get('/attention');
    assert_equal(200, $r['status'], 'GET /attention: 200');
    assert_contains('<title>', $r['body'], 'a full page with a title');
    assert_equal([['action' => 'attention']], ($stack['requests'])(), 'exactly one host call, attention, and no project_status');
    $app = attn_nodes($x, '//*[@id="attn"]')[0] ?? null;
    assert_true($app !== null && $app->getAttribute('data-csrf') !== '', '#attn carries a data-csrf token');
    $h1 = attn_nodes($x, '//h1')[0] ?? null;
    assert_equal('Attention', $h1 === null ? null : attn_node_text($h1), 'the h1 is Attention');

    $toggle = attn_nodes($x, '//a[@data-attention-toggle]');
    assert_equal(1, count($toggle), 'one toggle link');
    assert_equal(['Show all', '/attention?all=1'], [attn_node_text($toggle[0] ?? null), ($toggle[0] ?? null)?->getAttribute('href')], 'the toggle says Show all and links /attention?all=1');

    $needs = section($x, 'needs-you');
    assert_true($needs !== null, 'the needs-you section exists');
    assert_contains('Needs you (2)', $needs === null ? '' : attn_node_text($needs), 'headed Needs you (2)');
    assert_equal([100, 200], line_ids($x, $needs), 'it holds the two lines that need action, in the host\'s order');
    $loose = section($x, 'loose-ends');
    assert_true($loose !== null, 'the loose-ends section exists');
    assert_contains('Loose ends (2)', $loose === null ? '' : attn_node_text($loose), 'headed Loose ends (2)');
    assert_equal(null, section($x, 'other-plans'), 'no other-plans section in the default view');
    assert_equal(null, section($x, 'projects'), 'no projects section in the default view');
    foreach ([300, 400, 500] as $hidden) {
        assert_equal(null, line($x, $hidden), "plan {$hidden} (no action needed) is not shown by default");
    }
    $hrefs = array_map(static fn (DOMElement $a): string => $a->getAttribute('href'), attn_in($x, $loose, './/a[@href]'));
    assert_true(in_array('/archived-session?agent_session_id=conv-arch', $hrefs, true), 'an archived loose end links to /archived-session');
    assert_true(in_array('/session?agent_session_id=conv-live', $hrefs, true), 'a live one links to /session');
    assert_contains('Archived loose one', attn_node_text($loose), 'the loose end detail is shown');
    assert_equal(0, preg_match('/<body class="ui-embed"/', $r['body']), 'a plain visit has no embed class');
});

group('Show all: a second host call and every section', static function () use ($get, $stack, $standard): void {
    $standard();
    [$r, $x, $text] = $get('/attention?all=1');
    assert_equal(200, $r['status'], 'GET /attention?all=1: 200');
    $calls = array_map(static fn ($q) => $q['action'] ?? null, ($stack['requests'])());
    sort($calls);
    assert_equal(['attention', 'project_status'], $calls, 'one attention call and one project_status call');
    assert_equal([100, 200], line_ids($x, section($x, 'needs-you')), 'needs-you is unchanged');
    $other = section($x, 'other-plans');
    assert_true($other !== null, 'an other-plans section exists');
    assert_equal([300, 400, 500], line_ids($x, $other), 'it holds the lines that need no action');
    $projects = section($x, 'projects');
    assert_true($projects !== null, 'a projects section exists');
    $projectText = $projects === null ? '' : attn_node_text($projects);
    assert_contains('Sessioneer', $projectText, 'it renders the project cards (first project)');
    assert_contains('Dotfiles', $projectText, 'and the second');
    assert_true(section($x, 'loose-ends') !== null, 'loose ends stay');
    $toggle = attn_nodes($x, '//a[@data-attention-toggle]');
    assert_equal(['Action only', '/attention'], [attn_node_text($toggle[0] ?? null), ($toggle[0] ?? null)?->getAttribute('href')], 'the toggle says Action only and links /attention');

    foreach (['0', '2', 'yes', '', 'true'] as $other) {
        ($stack['clear_log'])();
        [$r, $x] = $get('/attention?all=' . $other);
        assert_equal(200, $r['status'], "all={$other}: 200");
        assert_equal([['action' => 'attention']], ($stack['requests'])(), "all={$other}: only all=1 asks for the project cards");
        assert_equal(null, section($x, 'projects'), "all={$other}: no projects section");
    }

    $standard(['project_status' => ['ok' => false, 'message' => 'Dibs is down']]);
    [$r, $x] = $get('/attention?all=1');
    assert_equal(200, $r['status'], 'a failing project_status still renders the page');
    assert_equal([100, 200], line_ids($x, section($x, 'needs-you')), 'with the needs-you section intact');
});

group('plan lines: summary and body', static function () use ($get, $standard): void {
    $standard(['attention' => attn_reply([
        attn_line(100, 'stalled', ['stall_mark' => ['plan_id' => 100, 'reason' => 'STALLMARK-REASON', 'marked_by' => 'andres', 'marked_at' => 1766400000],
            'loose_ends' => [attn_loose('ATTACHED-LOOSE-DETAIL', ['task_id' => 101])]]),
        attn_line(200, 'waiting_on_andres', ['next_step' => null, 'can_continue' => false, 'owner' => ['kind' => 'andres', 'label' => 'Andres', 'conversation_id' => null, 'session_name' => null]]),
        attn_line(250, 'ready_to_merge', ['can_continue' => false]),
        attn_line(300, 'active', ['owner' => ['kind' => 'session', 'label' => 'claude-headless-5', 'conversation_id' => 'conv-5', 'session_name' => 'claude-headless-5']]),
        attn_line(400, 'finished'),
        attn_line(500, 'unknown'),
    ])]);
    [$r, $x] = $get('/attention?all=1');
    $labels = [100 => 'Stalled', 200 => 'Waiting on you', 250 => 'Ready to merge', 300 => 'Active', 400 => 'Finished', 500 => 'Unknown'];
    $states = [100 => 'stalled', 200 => 'waiting_on_andres', 250 => 'ready_to_merge', 300 => 'active', 400 => 'finished', 500 => 'unknown'];
    assert_equal([100, 200, 250], line_ids($x, section($x, 'needs-you')), 'stalled, waiting and ready to merge are in needs-you');
    assert_equal([300, 400, 500], line_ids($x, section($x, 'other-plans')), 'active, finished and unknown are in other-plans');
    foreach ($labels as $id => $label) {
        $d = line($x, $id);
        assert_true($d !== null, "plan {$id}: a details element");
        if ($d === null) {
            continue;
        }
        assert_equal($states[$id], $d->getAttribute('data-state'), "plan {$id}: data-state");
        $summary = attn_in($x, $d, './summary')[0] ?? null;
        $s = $summary === null ? '' : attn_node_text($summary);
        assert_true($summary !== null, "plan {$id}: a summary");
        assert_contains($label, $s, "plan {$id}: the summary has the state label {$label}");
        assert_contains("Plan {$id} title", $s, "plan {$id}: and the title");
    }
    $s100 = attn_node_text(attn_in($x, line($x, 100), './summary')[0] ?? null);
    assert_contains('Next: #101 Step 101 title', $s100, 'plan 100: the summary names the next step');
    assert_contains('Owner: Nobody', $s100, 'plan 100: and the owner');
    $s200 = attn_node_text(attn_in($x, line($x, 200), './summary')[0] ?? null);
    assert_contains('No open step', $s200, 'plan 200: no next step reads No open step');
    assert_true(!str_contains($s200, 'Next: #'), 'plan 200: and no Next: line');
    assert_contains('Owner: Andres', $s200, 'plan 200: owner Andres');
    assert_contains('Owner: claude-headless-5', attn_node_text(attn_in($x, line($x, 300), './summary')[0] ?? null), 'plan 300: a session owner shows its label');

    $body = attn_node_text(line($x, 100));
    foreach (['Reason for 100', 'Alpha', 'claude | next for 100', 'Handoff text 100', 'STALLMARK-REASON', 'ATTACHED-LOOSE-DETAIL'] as $needle) {
        assert_contains($needle, $body, "plan 100: the body shows {$needle}");
    }
    $none = attn_node_text(line($x, 200));
    assert_true(!str_contains($none, 'STALLMARK-REASON') && !str_contains($none, 'ATTACHED-LOOSE-DETAIL'), 'plan 200: nothing of plan 100\'s mark or loose ends');

    $buttons = attn_nodes($x, '//button[@data-act="attention-continue"]');
    assert_equal(['100'], array_map(static fn (DOMElement $b): string => $b->getAttribute('data-plan'), $buttons), 'only the can_continue line has a Continue button');
    assert_equal('Continue', attn_node_text($buttons[0] ?? null), 'labelled Continue');
    assert_true(count(attn_in($x, line($x, 100), './/*[@data-attn-msg]')) === 1, 'with one [data-attn-msg] in its line');
    assert_equal(1, count(attn_in($x, line($x, 100), './/button[@data-act="attention-continue"]')), 'the button is inside its own line');
    assert_equal(0, count(attn_in($x, line($x, 200), './/button[@data-act="attention-continue"]')), 'none in a line that cannot be continued');
});

group('form buttons: Continue in form and New manager', static function () use ($get, $standard): void {
    $launch = ['workdir' => '/w/"><b class="inj">x', 'agent' => 'claude', 'profile' => 'work', 'model' => null];
    $page = attn_populated();
    $page['plans'][0]['launch'] = $launch;
    $page['plans'][] = attn_line(600, 'waiting_on_andres', ['owner' => ['kind' => 'andres', 'label' => 'Andres', 'conversation_id' => null, 'session_name' => null]]);
    $standard(['attention' => $page]);
    [, $x] = $get('/attention?all=1');
    $plans = static function (string $mode) use ($x): array {
        $ids = array_map(static fn (DOMElement $b): string => $b->getAttribute('data-plan'), attn_nodes($x, '//button[@data-act="attention-form"][@data-mode="' . $mode . '"]'));
        sort($ids);

        return $ids;
    };
    assert_equal(['100', '300', '600'], $plans('continue'), 'Continue in form on every line with a next step that is not finished (stalled, active, waiting)');
    assert_equal(['100', '300', '600'], $plans('manager'), 'and New manager on the same lines');
    assert_equal(0, count(attn_nodes($x, '//b[@class="inj"]')), 'a hint that tries to close the attribute adds no element');
    $b = attn_in($x, line($x, 100), './/button[@data-act="attention-form"]');
    assert_equal(['Continue in form', 'New manager'], array_map('attn_node_text', $b), 'labelled Continue in form and New manager');
    assert_equal(['/w/"><b class="inj">x', 'claude', 'work', false], [$b[0]->getAttribute('data-workdir'), $b[0]->getAttribute('data-agent'), $b[0]->getAttribute('data-profile'), $b[0]->hasAttribute('data-model')],
        'the launch hints ride on the button, escaped, and a null hint is left out');
    assert_equal(false, attn_in($x, line($x, 300), './/button[@data-act="attention-form"]')[0]->hasAttribute('data-workdir'), 'a line without hints has no data-workdir');
    assert_equal(1, count(attn_in($x, line($x, 300), './/*[@data-attn-msg]')), 'a line with only the form buttons still has one [data-attn-msg]');
    assert_contains('Owned by claude-headless-5: a new session runs beside it.', attn_node_text(line($x, 300)), 'an owned line says the new session runs beside its owner');
    assert_true(!str_contains(attn_node_text(line($x, 100)), 'Owned by'), 'an unowned line does not');
    assert_true(!str_contains(attn_node_text(line($x, 600)), 'Owned by'), 'nor a line waiting on Andres (no session runs there)');
    assert_equal(0, count(attn_in($x, line($x, 400), './/button[@data-act="attention-form"]')), 'a finished line has none');
    assert_equal(0, count(attn_in($x, line($x, 200), './/button[@data-act="attention-form"]')), 'a line with no next step has none');
});

group('empty and quiet states', static function () use ($get, $standard): void {
    $standard(['attention' => attn_reply([attn_line(300, 'active'), attn_line(400, 'finished')])]);
    [$r, $x, $text] = $get('/attention');
    assert_contains('Needs you (0)', $text, 'nothing needing action: Needs you (0)');
    assert_contains('Nothing needs you right now.', $text, 'with the empty line');
    assert_equal([], line_ids($x, section($x, 'needs-you')), 'and no plan line');
    assert_contains('Loose ends (0)', $text, 'no loose ends: Loose ends (0)');
    assert_true(!str_contains($text, 'Attention failed'), 'no failure banner on a healthy page');
    assert_true(!str_contains(strtolower($text), 'could not be read'), 'and no source banner');

    $standard();
    $text = $get('/attention')[2];
    assert_true(!str_contains($text, 'Nothing needs you right now.'), 'the empty line is not shown when something needs you');
    assert_true(!str_contains($text, 'Attention failed'), 'no failure banner on a populated page either');
});

group('escaping of every host string', static function () use ($get, $standard): void {
    $evil = '<script>alert(1)</script>';
    $standard(['attention' => attn_reply([attn_line(100, 'stalled', [
        'title' => $evil, 'reason' => $evil, 'next_line' => $evil, 'handoff' => $evil, 'project' => ['key' => 'x', 'label' => $evil],
        'next_step' => ['id' => 101, 'title' => $evil], 'owner' => ['kind' => 'session', 'label' => $evil, 'conversation_id' => '"><script>x</script>', 'session_name' => $evil],
        'stall_mark' => ['plan_id' => 100, 'reason' => $evil, 'marked_by' => $evil, 'marked_at' => 1766400000],
        'loose_ends' => [attn_loose($evil, ['title' => $evil, 'conversation_id' => '"><script>x</script>'])],
    ])], [attn_loose($evil, ['title' => $evil, 'conversation_id' => '"><script>x</script>', 'session_name' => $evil, 'workdir' => $evil])],
        ['sources' => ['projects' => 'ok', 'loose_ends' => 'ok', 'wakes' => 'ok', 'dibs' => 'ok'], 'messages' => [$evil]])]);
    [$r, $x] = $get('/attention?all=1');
    assert_equal(200, $r['status'], 'a hostile reply renders');
    assert_true(!str_contains($r['body'], '<script>alert(1)</script>') && !str_contains($r['body'], '<script>x</script>'), 'no host-supplied script tag appears raw');
    assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $r['body'], 'it appears escaped');
    assert_equal(0, preg_match('#href="[^"]*"><script#', $r['body']), 'a hostile id cannot break out of its link');
    assert_equal(0, count(attn_nodes($x, '//script[contains(., "alert")]')), 'no script element holds the payload');

    $standard(['attention' => ['ok' => false, 'message' => 'Boom <i>x</i> "q"']]);
    $r = $get('/attention')[0];
    assert_contains('Attention failed: Boom &lt;i&gt;x&lt;/i&gt;', $r['body'], 'the failure message is escaped');
});

group('banners: host failure, unreachable agent, failed sources', static function () use ($get, $standard, $downBase): void {
    $standard(['attention' => ['ok' => false, 'message' => 'The host is unhappy']]);
    [$r, $x, $text] = $get('/attention');
    assert_equal(200, $r['status'], 'a host failure still renders the page');
    assert_contains('Attention failed: The host is unhappy', $text, 'with the Attention failed banner');
    assert_true(!str_contains($text, 'Nothing needs you right now.'), 'a failure is not shown as an empty result');
    assert_equal(0, count(attn_nodes($x, '//details[@data-plan]')), 'and shows no plan lines');

    [$r, $x, $text] = $get('/attention', $downBase);
    assert_equal(200, $r['status'], 'an unreachable agent still renders the page');
    assert_contains('Attention failed', $text, 'with the Attention failed banner');
    assert_true(!str_contains($text, 'Nothing needs you right now.'), 'not an empty result either');

    foreach (['projects' => 'project', 'loose_ends' => 'loose end', 'wakes' => 'wake', 'dibs' => 'dibs'] as $source => $word) {
        $sources = ['projects' => 'ok', 'loose_ends' => 'ok', 'wakes' => 'ok', 'dibs' => 'ok'];
        $sources[$source] = 'failed';
        $standard(['attention' => attn_reply([attn_line(100, 'stalled')], [], ['sources' => $sources, 'messages' => ['m']])]);
        [$r, $x, $text] = $get('/attention');
        assert_equal(200, $r['status'], "{$source} failed: the page renders");
        assert_true(!str_contains($text, 'Attention failed'), "{$source} failed: this is not a host failure");
        $banner = strtolower((string)preg_replace('/Needs you \(\d+\)|Loose ends \(\d+\)|Plan 100 title|Reason for 100|Alpha|Show all|Attention|Continue/', '', $text));
        assert_true(str_contains($banner, $word), "{$source} failed: a banner mentions \"{$word}\"");
        assert_equal([100], line_ids($x, section($x, 'needs-you')), "{$source} failed: the plan lines still show");
    }
    $standard(['attention' => attn_reply([attn_line(100, 'stalled')], [], ['sources' => ['projects' => 'failed', 'loose_ends' => 'failed', 'wakes' => 'failed', 'dibs' => 'failed'], 'messages' => []])]);
    $all = strtolower($get('/attention')[2]);
    foreach (['project', 'loose end', 'wake', 'dibs'] as $word) {
        assert_true(str_contains($all, $word), "every source failed: the page mentions \"{$word}\"");
    }
});

group('embed=1', static function () use ($get, $standard): void {
    $standard();
    [$r, $x] = $get('/attention?embed=1');
    assert_contains('<body class="ui-embed">', $r['body'], 'embed=1 marks the body');
    $toggle = attn_nodes($x, '//a[@data-attention-toggle]')[0] ?? null;
    $href = $toggle === null ? '' : $toggle->getAttribute('href');
    assert_true(str_contains($href, 'all=1') && str_contains($href, 'embed=1'), "the toggle keeps embed=1 ({$href})");
    [$r, $x] = $get('/attention?all=1&embed=1');
    $toggle = attn_nodes($x, '//a[@data-attention-toggle]')[0] ?? null;
    $href = $toggle === null ? '' : $toggle->getAttribute('href');
    assert_true(str_contains($href, 'embed=1') && !str_contains($href, 'all=1'), "Action only keeps embed=1 and drops all=1 ({$href})");
    assert_equal(0, count(attn_nodes($x, '//*[@data-attention-link]')), 'and no footer link in the embedded page');
});

group('GET /attention-count', static function () use ($stack, $standard, $base, $downBase): void {
    $standard();
    $r = curl_request('GET', "{$base}/attention-count");
    assert_equal(200, $r['status'], '200');
    assert_contains('application/json', $r['headers']['content-type'] ?? '', 'as JSON');
    $json = json_decode($r['body'], true);
    assert_equal([true, 2], [$json['ok'] ?? null, $json['count'] ?? 'missing'], '{ok: true, count: 2} from the host');
    assert_equal([['action' => 'attention_count']], ($stack['requests'])(), 'one attention_count host call');

    $standard(['count' => ['ok' => true, 'count' => null, 'stale' => true]]);
    $json = json_decode(curl_request('GET', "{$base}/attention-count?count=99")['body'], true);
    assert_equal([true, null], [$json['ok'] ?? null, is_array($json) && array_key_exists('count', $json) ? $json['count'] : 'missing'], 'a cold cache gives count null, never a client value');

    $standard(['count' => ['ok' => true, 'count' => 0, 'stale' => false]]);
    $json = json_decode(curl_request('GET', "{$base}/attention-count")['body'], true);
    assert_equal([true, 0], [$json['ok'] ?? null, $json['count'] ?? 'missing'], 'zero stays zero');

    $standard(['count' => ['ok' => false, 'message' => 'broken']]);
    $r = curl_request('GET', "{$base}/attention-count");
    $json = json_decode($r['body'], true);
    assert_true($r['status'] < 500 && is_array($json) && ($json['ok'] ?? null) === false && ($json['count'] ?? null) === null, 'a host failure is {ok: false, count: null}, not an error page');

    $r = curl_request('GET', "{$downBase}/attention-count");
    $json = json_decode($r['body'], true);
    assert_true($r['status'] < 500 && is_array($json) && ($json['ok'] ?? null) === false && ($json['count'] ?? null) === null, 'an unreachable agent is {ok: false, count: null}');
});

group('POST /action attention_continue', static function () use ($stack, $standard, $base, $downBase): void {
    $standard(['continue_replies' => [['ok' => true, 'name' => 'claude-headless-9990', 'step_id' => 101], ['ok' => false, 'message' => 'The Claude quota is at 95% (park line 90%), so nothing was started']]]);
    $jar = tempnam(sys_get_temp_dir(), 'sessioneer-attn');
    $page = curl_request('GET', "{$base}/attention", [], $jar);
    $csrf = (attn_nodes(attn_dom($page['body']), '//*[@id="attn"]')[0] ?? null)?->getAttribute('data-csrf') ?? '';
    assert_true($csrf !== '', 'the page gives a CSRF token');
    ($stack['clear_log'])();
    $post = static function (array $fields, bool $withCsrf = true, array $extra = [], ?string $url = null, ?string $cookies = null) use ($base, $csrf, $jar): array {
        $r = curl_request('POST', ($url ?? $base) . '/action', array_merge($extra, ['-d', http_build_query($fields + ($withCsrf ? ['csrf_token' => $csrf] : []))]), $cookies ?? $jar);

        return [$r['status'], json_decode($r['body'], true), $r['body']];
    };

    foreach (['missing' => [], 'empty' => ['plan_id' => ''], 'blank' => ['plan_id' => '   '], 'letters' => ['plan_id' => 'abc'], 'mixed' => ['plan_id' => '12x'], 'negative' => ['plan_id' => '-5'],
        'decimal' => ['plan_id' => '1.5'], 'array' => ['plan_id' => ['100']], 'injection' => ['plan_id' => '1; ls'], 'path' => ['plan_id' => '../x']] as $label => $extra) {
        [$status, $body] = $post(['action' => 'attention_continue'] + $extra);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false (status {$status})");
        assert_equal('A numeric plan id is required', $body['message'] ?? null, "{$label}: the exact message");
    }
    assert_equal([], ($stack['requests'])('attention_continue'), 'none of the bad ids reached the host agent');

    [$status, $body] = $post(['action' => 'attention_continue', 'plan_id' => '100']);
    assert_equal(200, $status, 'a good id: 200');
    assert_equal([true, 'claude-headless-9990'], [$body['ok'] ?? null, $body['name'] ?? null], 'the host reply passes through');
    $sent = ($stack['requests'])('attention_continue');
    assert_equal(1, count($sent), 'exactly one host call');
    assert_equal(['attention_continue', '100'], [$sent[0]['action'] ?? null, (string)($sent[0]['plan_id'] ?? '')], 'with the plan id');

    [$status, $body] = $post(['action' => 'attention_continue', 'plan_id' => '100']);
    assert_equal([false, 'The Claude quota is at 95% (park line 90%), so nothing was started'], [$body['ok'] ?? null, $body['message'] ?? null], 'a host refusal passes through with its message');

    ($stack['clear_log'])();
    assert_equal(403, curl_request('POST', "{$base}/action", ['-d', 'action=attention_continue&plan_id=100'], $jar)['status'], 'without a CSRF token: 403');
    assert_equal(403, curl_request('POST', "{$base}/action", ['-d', 'csrf_token=nope&action=attention_continue&plan_id=100'], $jar)['status'], 'with a wrong CSRF token: 403');
    assert_equal(403, curl_request('POST', "{$base}/action", ['-H', 'Origin: http://attacker.example', '-d', 'csrf_token=' . urlencode($csrf) . '&action=attention_continue&plan_id=100'], $jar)['status'], 'from another origin: 403');
    assert_equal(405, curl_request('GET', "{$base}/action?action=attention_continue&plan_id=100", [], $jar)['status'], 'as a GET: 405');
    assert_equal([], ($stack['requests'])('attention_continue'), 'none of the refused requests reached the host agent');

    $downJar = tempnam(sys_get_temp_dir(), 'sessioneer-attn-down');
    $downPage = curl_request('GET', "{$downBase}/attention", [], $downJar);
    $downCsrf = (attn_nodes(attn_dom($downPage['body']), '//*[@id="attn"]')[0] ?? null)?->getAttribute('data-csrf') ?? '';
    $reply = curl_request('POST', "{$downBase}/action", ['-d', 'csrf_token=' . urlencode($downCsrf) . '&action=attention_continue&plan_id=100'], $downJar);
    $body = json_decode($reply['body'], true);
    assert_true($reply['status'] < 500 && is_array($body) && ($body['ok'] ?? null) === false && is_string($body['message'] ?? null) && $body['message'] !== '', 'an unreachable agent is a handled ok false with a message');
    @unlink($jar);
    @unlink($downJar);
});

group('POST /action attention_prefill', static function () use ($stack, $standard, $base): void {
    $standard(['prefill_reply' => ['ok' => true, 'mode' => 'manager', 'prompt' => 'MANAGER', 'task_id' => 100, 'workdir' => null, 'note' => 'X']]);
    $jar = tempnam(sys_get_temp_dir(), 'sessioneer-attn');
    $page = curl_request('GET', "{$base}/attention", [], $jar);
    $csrf = (attn_nodes(attn_dom($page['body']), '//*[@id="attn"]')[0] ?? null)?->getAttribute('data-csrf') ?? '';
    ($stack['clear_log'])();
    $post = static function (array $fields) use ($base, $csrf, $jar): array {
        $r = curl_request('POST', "{$base}/action", ['-d', http_build_query($fields + ['csrf_token' => $csrf])], $jar);

        return [$r['status'], json_decode($r['body'], true)];
    };
    foreach (['missing id' => ['mode' => 'continue'], 'letters' => ['plan_id' => 'abc', 'mode' => 'continue'], 'array' => ['plan_id' => ['100'], 'mode' => 'continue']] as $label => $fields) {
        [$status, $body] = $post(['action' => 'attention_prefill'] + $fields);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false (status {$status})");
        assert_equal('A numeric plan id is required', $body['message'] ?? null, "{$label}: the exact message");
    }
    foreach (['missing mode' => [], 'other mode' => ['mode' => 'launch'], 'array mode' => ['mode' => ['continue']]] as $label => $fields) {
        [$status, $body] = $post(['action' => 'attention_prefill', 'plan_id' => '100'] + $fields);
        assert_true($status < 500 && is_array($body) && ($body['ok'] ?? null) === false, "{$label}: a handled ok false (status {$status})");
        assert_equal('The mode must be continue or manager', $body['message'] ?? null, "{$label}: the exact message");
    }
    assert_equal([], ($stack['requests'])('attention_prefill'), 'no bad request reached the host agent');

    [$status, $body] = $post(['action' => 'attention_prefill', 'plan_id' => '100', 'mode' => 'manager']);
    assert_equal([200, true, 'MANAGER', 100, 'X'], [$status, $body['ok'] ?? null, $body['prompt'] ?? null, $body['task_id'] ?? null, $body['note'] ?? null], 'the host reply passes through');
    $sent = ($stack['requests'])('attention_prefill');
    assert_equal([['attention_prefill', '100', 'manager']], array_map(static fn (array $r): array => [$r['action'] ?? null, (string)($r['plan_id'] ?? ''), $r['mode'] ?? null], $sent),
        'exactly one host call with the plan id and mode');
    assert_equal(403, curl_request('POST', "{$base}/action", ['-d', 'action=attention_prefill&plan_id=100&mode=continue'], $jar)['status'], 'without a CSRF token: 403');
});

group('the footer link and badge', static function () use ($get, $standard): void {
    $standard();
    $withFooter = ['/attention' => 'attention', '/loose-ends' => 'loose ends', '/project-status' => 'project status', '/history-search' => 'history search'];
    foreach ($withFooter as $path => $label) {
        [$r, $x] = $get($path);
        assert_equal(200, $r['status'], "{$label}: 200");
        $links = attn_nodes($x, '//footer[contains(@class, "ui-attn-footer")]//a[@data-attention-link]');
        assert_equal(1, count($links), "{$label}: one footer link");
        assert_equal('/attention', ($links[0] ?? null)?->getAttribute('href'), "{$label}: it goes to /attention");
        $badges = attn_nodes($x, '//footer[contains(@class, "ui-attn-footer")]//b[@data-attention-badge]');
        assert_equal(1, count($badges), "{$label}: one badge");
        assert_true(($badges[0] ?? null)?->hasAttribute('hidden') === true, "{$label}: hidden until the script shows it");
        assert_equal(1, count(attn_nodes($x, '//*[@data-attention-link]')), "{$label}: and no second link elsewhere on the page");
        assert_true(str_contains($r['body'], 'ui-attention-badge.js'), "{$label}: the badge script is loaded");
        [$e] = $get($path . '?embed=1');
        assert_equal(0, count(attn_nodes(attn_dom($e['body']), '//*[@data-attention-link]')) + count(attn_nodes(attn_dom($e['body']), '//*[@data-attention-badge]')), "{$label} embed=1: no link and no badge");
        assert_equal(200, $e['status'], "{$label} embed=1: 200");
    }
    assert_true(str_contains($get('/attention')[0]['body'], 'ui-attention.js'), '/attention loads the Continue script');

    [$r, $x] = $get('/');
    assert_equal(200, $r['status'], 'dashboard: 200');
    assert_equal(1, count(attn_nodes($x, '//nav[contains(@class, "ui-tabbar")]//a[@data-attention-link][@href="/attention"]')), 'dashboard: the link is in the tabbar');
    assert_equal(1, count(attn_nodes($x, '//*[@data-attention-link]')), 'dashboard: and nowhere else');
    assert_equal(0, count(attn_nodes($x, '//footer[contains(@class, "ui-attn-footer")]')), 'dashboard: no footer');
    assert_equal(1, count(attn_nodes($x, '//nav[contains(@class, "ui-tabbar")]//b[@data-attention-badge][@hidden]')), 'dashboard: a hidden badge beside the link');
    assert_true(str_contains($r['body'], 'ui-attention-badge.js'), 'dashboard: the badge script is loaded');

    foreach (['live session' => '/session?session=cc-20260101-1200', 'archived session' => '/archived-session?agent_session_id=99999999-8888-4777-a666-555555555555'] as $label => $path) {
        [$r, $x] = $get($path);
        assert_equal(200, $r['status'], "{$label}: 200");
        assert_equal(1, count(attn_nodes($x, '//*[contains(@class, "sess-bar2")]//a[@data-attention-link][@href="/attention"]')), "{$label}: the link is in .sess-bar2");
        assert_equal(1, count(attn_nodes($x, '//*[@data-attention-link]')), "{$label}: and nowhere else");
        assert_equal(0, count(attn_nodes($x, '//footer[contains(@class, "ui-attn-footer")]')), "{$label}: no footer");
        assert_equal(1, count(attn_nodes($x, '//*[contains(@class, "sess-bar2")]//a[@data-attention-link][@aria-label="Attention"][@title="Attention"]/svg[@aria-hidden="true"]')), "{$label}: the link is an icon with an Attention label and title");
        assert_equal(0, count(attn_nodes($x, '//*[contains(@class, "sess-bar2")]//a[@data-attention-link]/span')), "{$label}: and carries no visible text");
        assert_equal(1, count(attn_nodes($x, '//*[contains(@class, "sess-bar2")]//b[@data-attention-badge][@hidden]')), "{$label}: a hidden badge beside the link");
        assert_true(str_contains($r['body'], 'ui-attention-badge.js'), "{$label}: the badge script is loaded");
        [$e] = $get($path . (str_contains($path, '?') ? '&' : '?') . 'embed=1');
        assert_equal(200, $e['status'], "{$label} embed=1: 200");
        assert_equal(0, count(attn_nodes(attn_dom($e['body']), '//*[@data-attention-link]')), "{$label} embed=1: no link");
    }
});

group('missing session pages keep the Attention link', static function () use ($get, $standard): void {
    $standard();
    foreach (['live' => '/session?session=cc-not-real', 'archived' => '/archived-session?agent_session_id=00000000-0000-4000-a000-000000000000'] as $kind => $path) {
        [$reply, $dom, $text] = $get($path);
        assert_equal(200, $reply['status'], "missing {$kind} session renders a handled page");
        assert_contains('Session not found.', $text, "missing {$kind} session explains its state");
        assert_equal(1, count(attn_nodes($dom, '//footer[contains(@class, "ui-attn-footer")]//a[@data-attention-link][@href="/attention"]')), "missing {$kind} session keeps the footer Attention link");
        assert_equal(1, count(attn_nodes($dom, '//*[@data-attention-badge][@hidden]')), "missing {$kind} session keeps the hidden badge");
        assert_true(str_contains($reply['body'], 'ui-attention-badge.js'), "missing {$kind} session loads the badge script");
        [$embedded] = $get($path . '&embed=1');
        assert_equal(0, count(attn_nodes(attn_dom($embedded['body']), '//*[@data-attention-link or @data-attention-badge]')), "missing {$kind} embedded session omits the link and badge");
    }
});

group('the scripts are plain ES5', static function () use ($base): void {
    foreach (['/js/ui-attention.js', '/js/ui-attention-badge.js'] as $path) {
        $r = curl_request('GET', $base . $path);
        assert_equal(200, $r['status'], "{$path}: served");
        $code = (string)preg_replace(['#/\*.*?\*/#s', '#(?<![:\'"])//[^\n]*#'], '', $r['body']);
        assert_true($r['body'] !== '' && !str_contains($code, '=>'), "{$path}: no arrow function");
        assert_equal(0, preg_match('/(^|[^\w.$])(const|let)\s+[\w{\[$]/m', $code), "{$path}: no const or let");
        assert_true(!str_contains($code, '`'), "{$path}: no template literal");
        assert_equal(0, preg_match('/\bnew\s+Set\b|\bnew\s+Map\b|\bclass\s+\w+/', $code), "{$path}: no Set, Map or class");
    }
});

test_exit();
