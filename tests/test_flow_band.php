<?php

declare(strict_types=1);

/**
 * Step 7 of session-flow: the flow band, rendered from the stored overlay (no model turn, no host agent).
 * Written from the Contract only; it fails until src/partials/ui/flow-band.php and its callers exist.
 *
 * Markup pinned here (the Contract names the buttons, not the markup):
 *  host     <div class="ui-flow" data-flow-host data-flow-where="card|session|popup" data-flow-state="ROTATE"
 *                data-session="NAME" data-csrf="TOKEN"
 *                [data-handoff-id="ID"]          the offer's handoff id, only when the offer has one
 *                [data-prompt="TEXT"]            the offer's prompt, only when the offer has one (attribute-escaped)
 *                [data-receiver-agent="AGENT" data-receiver-profile="PROFILE"]   flow.receiver, when set
 *                data-agent="AGENT" data-profile="PROFILE" data-workdir="DIR" data-conversation="ID">   the source row
 *  buttons  <button type="button" class="ui-btn ui-flow-btn" data-flow-act="start|handoff|takeover|continue|wait|judge|edit">
 *           labels, exact: Start receiver | Hand off and start | Take over from transcript | Continue here |
 *           Wait for reset | Ask a small model | Edit in form
 *  chip     <span class="ui-chip ui-flow-chip" data-flow-chip>, with no data-flow-host and no button (WARM_TIGHT)
 *  reason   the decision's why text, HTML-escaped, inside the host
 * Which buttons (flow = the overlay decision; offer = row['offer'] with handoff_id, prompt, decision):
 *  - ROTATE: takeover, continue, edit always; start when the offer carries a handoff_id, else handoff
 *    (never both); judge only when close_call && trigger == quota && reset_at is set (the host refuses any
 *    other judge); never wait.
 *  - PARK and WAIT: wait; never start, handoff, judge or continue.
 *  - GO, UNKNOWN: nothing at all. WARM_TIGHT: the chip only.
 *  - A row with an offer and no flow key takes its state from offer['decision']['state'].
 *  - No flow and no offer: nothing.
 * Both the dashboard card (UiView::card_html) and the session page (UiView::session_page: where=session in
 * the conversation column, where=popup inside the details sheet) render the same partial.
 */

require __DIR__ . '/lib/assert.php';
require_once __DIR__ . '/../vendor/autoload.php';

use App\Views\UiView;

$decision = static fn (string $state, array $over = []): array => $over + [
    'state' => $state, 'why' => "why {$state}", 'trigger' => 'cold_cache', 'close_call' => false,
    'receiver' => null, 'reset_at' => null, 'needs_approval' => false, 'warnings' => [],
];
$base = ['name' => 'cc-flow', 'agent' => 'claude', 'profile' => 'work', 'runtime' => 'headless', 'status' => 'idle',
    'activity' => time() - 7200, 'workdir' => '/home/u/www/p', 'agent_session_id' => 'conv-1'];
$offer = static fn (array $over = []): array => $over + [
    'session_name' => 'cc-flow', 'origin' => 'agent', 'handoff_id' => null, 'plan_id' => null, 'prompt' => null,
    'decision' => $decision('ROTATE'),
];
$card = static fn (array $row): string => UiView::card_html($base + $row, 'tok');
$page = static fn (array $row): string => UiView::session_page(['sessionName' => 'cc-flow', 'csrfToken' => 'tok', 'found' => true, 'detail' => ['ok' => true] + $base + $row, 'jumpLine' => null]);
$acts = static function (string $html): array {
    preg_match_all('/<button\b[^>]*data-flow-act="([a-z]+)"/', $html, $m);

    return array_values(array_unique($m[1]));
};
$labelOf = static function (string $html, string $act): ?string {
    return preg_match('/<button\b[^>]*data-flow-act="' . $act . '"[^>]*>(.*?)<\/button>/s', $html, $m) === 1
        ? trim((string) preg_replace('/\s+/', ' ', strip_tags($m[1])))
        : null;
};
$has = static fn (string $html, array $want): bool => array_diff($want, $acts($html)) === [];
$none = static fn (string $html, array $not): bool => array_intersect($not, $acts($html)) === [];

echo "nothing to show\n";
foreach (['no overlay' => [], 'GO' => ['flow' => $decision('GO')], 'UNKNOWN' => ['flow' => $decision('UNKNOWN')]] as $label => $row) {
    foreach (['card' => $card($row), 'page' => $page($row)] as $where => $html) {
        assert_true(!str_contains($html, 'data-flow-host') && !str_contains($html, 'data-flow-act'), "$where, $label: no band, no buttons");
    }
}

echo "WARM_TIGHT: chip only\n";
foreach (['card' => $card(['flow' => $decision('WARM_TIGHT', ['trigger' => 'context'])]), 'page' => $page(['flow' => $decision('WARM_TIGHT', ['trigger' => 'context'])])] as $where => $html) {
    assert_contains('data-flow-chip', $html, "$where: the chip is shown");
    assert_true(!str_contains($html, 'data-flow-host') && $acts($html) === [], "$where: no host element and no buttons");
}

echo "ROTATE on a card: one chip with the reason, never a button\n";
$close = $decision('ROTATE', ['trigger' => 'quota', 'close_call' => true, 'reset_at' => time() + 600, 'receiver' => ['key' => 'codex/main', 'agent' => 'codex', 'profile' => 'main']]);
$variants = [
    'no offer' => ['flow' => $decision('ROTATE')],
    'handoff offer' => ['flow' => $decision('ROTATE'), 'offer' => $offer(['handoff_id' => '4486', 'prompt' => 'Use the "handoff" <4486>'])],
    'receiver' => ['flow' => $decision('ROTATE', ['trigger' => 'quota', 'receiver' => ['key' => 'codex/main', 'agent' => 'codex', 'profile' => 'main'], 'needs_approval' => true])],
    'close call' => ['flow' => $close],
];
foreach ($variants as $label => $row) {
    $html = $card($row);
    assert_contains('data-flow-chip', $html, "card: $label shows the rotate chip");
    assert_contains('data-flow-state="ROTATE"', $html, "card: $label carries the state");
    assert_true($acts($html) === [] && !str_contains($html, 'data-flow-host'), "card: $label has no flow button and no host");
    assert_true(!str_contains($html, 'Use the "handoff" <4486>'), "card: $label never prints the raw prompt");
}
assert_contains('why ROTATE', $card(['flow' => $decision('ROTATE')]), 'card: the reason is shown');

echo "PARK and WAIT: wait for the reset\n";
foreach (['PARK', 'WAIT'] as $state) {
    $html = $card(['flow' => $decision($state, ['trigger' => 'quota', 'reset_at' => time() + 7200])]);
    assert_true($acts($html) === ['wait'], "card: $state offers Wait for reset only");
    assert_equal('Wait for reset', $labelOf($html, 'wait'), "card: $state wait label");
}

echo "an offer without flow\n";
$html = $card(['offer' => $offer(['handoff_id' => '7'])]);
assert_contains('data-flow-state="ROTATE"', $html, 'card: the state comes from the offer decision');
assert_true($acts($html) === [], 'card: and draws no button');
assert_true(!str_contains($card(['offer' => $offer(['decision' => $decision('GO')])]), 'data-flow-chip'), 'card: an offer whose decision is GO shows nothing');

echo "escaping\n";
$html = $card(['flow' => $decision('ROTATE', ['why' => '<script>alert(1)</script>'])]);
assert_true(!str_contains($html, '<script>alert(1)'), 'card: the reason is HTML-escaped');
assert_contains('&lt;script&gt;', $html, 'card: and shown escaped');
$html = UiView::card_html(['name' => 'a"b<c'] + $base + ['flow' => $decision('ROTATE')], 'to"k');
assert_true(!str_contains($html, 'data-session="a"b') && !str_contains($html, 'data-csrf="to"k'), 'card: session name and csrf are attribute-escaped');

echo "session page: rotation controls are hidden\n";
$withHandoff = ['flow' => $decision('ROTATE'), 'offer' => $offer(['handoff_id' => '4486', 'prompt' => 'Use the "handoff" <4486>'])];
$html = $page(['flow' => $withHandoff['flow'], 'offer' => $withHandoff['offer']]);
assert_true(!str_contains($html, 'data-flow-where="session"') && !str_contains($html, 'data-flow-where="popup"'), 'page: neither duplicate rotation band is shown');
assert_contains('ui-flow.js', $html, 'page: loads the flow script');
assert_true(!str_contains($html, 'ui-advise'), 'page: nothing of the advice UI');
assert_true($none($page(['flow' => $decision('ROTATE')]), ['handoff', 'takeover', 'continue', 'edit']), 'page: no rotation buttons');
assert_true(!str_contains($page(['flow' => $decision('WARM_TIGHT')]), 'data-flow-host'), 'page: WARM_TIGHT is a chip only');

echo "static assets\n";
$root = dirname(__DIR__);
assert_true(is_file($root . '/public/js/ui-flow.js'), 'public/js/ui-flow.js exists');
$js = is_file($root . '/public/js/ui-flow.js') ? (string)file_get_contents($root . '/public/js/ui-flow.js') : '';
foreach (['start', 'handoff', 'takeover', 'continue', 'wait', 'judge', 'edit'] as $act) {
    assert_true(str_contains($js, $act), "ui-flow.js handles the $act button");
}
foreach (['flow_rotate', 'flow_rotate_request', 'flow_offer_dismiss', 'flow_judge', 'data-flow-act', 'ui-new-prefill', '/action'] as $needle) {
    assert_contains($needle, $js, "ui-flow.js mentions $needle");
}
assert_true(!preg_match('/\b(const|let)\s|=>|`/', $js), 'ui-flow.js is plain ES5');
assert_true(!preg_match("/action['\"]?\s*:\s*['\"]advise/", $js) && stripos($js, 'advise') === false, 'ui-flow.js has no advise call');
$css = (string)file_get_contents($root . '/public/css/ui.css');
assert_contains('.ui-flow', $css, 'ui.css styles the band');
assert_true(stripos($css, 'ui-advise') === false, 'ui.css has no advise rules left');
assert_true(stripos((string)file_get_contents($root . '/public/js/ui.js'), 'ui-advise') === false, 'ui.js no longer mentions the advise panel');
$sheets = (string)file_get_contents($root . '/public/js/ui-session-sheets.js');
assert_true(!preg_match("/action['\"]?\s*:\s*['\"]advise/", $sheets), 'ui-session-sheets.js no longer posts the advise action');

test_exit();
