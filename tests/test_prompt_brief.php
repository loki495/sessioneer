<?php
declare(strict_types=1);

/**
 * HostAgent\Services\PromptBrief and public/js/ui-prompt.js: a question written as a decision brief (Decide,
 * Context, Why, Risk, optional If no answer; the older Where, Reversible and No answer markers read the same) is
 * parsed into parts, shown as its Decide line in lists, notifications, the digest and dashboard cards, and drawn
 * by the browser as a headline, context, recommendation and risk chip. A question that is not a brief is left
 * alone. The JS half runs in node with a stub window; no browser is needed.
 */

require __DIR__ . '/lib/assert.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use HostAgent\Services\NotificationContentBuilder;
use HostAgent\Services\PromptBrief;

$brief = "Decide: Apply the Rector fixes?\nContext: 2 test files differ; PHPStan and tests pass.\nWhy: Small, matches the earlier fix.\nRisk: low, undo with git revert\nIf no answer: I wait.";

$parsed = PromptBrief::parse($brief);
assert_equal('Apply the Rector fixes?', $parsed['decide'] ?? null, 'parse: the Decide line');
assert_equal('2 test files differ; PHPStan and tests pass.', $parsed['context'] ?? null, 'parse: the Context line');
assert_equal('Small, matches the earlier fix.', $parsed['why'] ?? null, 'parse: the Why line');
assert_equal('low', $parsed['riskLevel'] ?? null, 'parse: risk low, the note after the comma is ignored for the level');
assert_equal('I wait.', $parsed['default'] ?? null, 'parse: If no answer');

$legacy = PromptBrief::parse("Where: the hooks.\nDecide: which name\nWhy: both work\nReversible: yes, high stakes\nNo answer: keep the old name");
assert_equal('the hooks.', $legacy['context'] ?? null, 'legacy: Where reads as Context');
assert_equal('high', $legacy['riskLevel'] ?? null, 'legacy: yes, high stakes reads as high');
assert_equal('keep the old name', $legacy['default'] ?? null, 'legacy: No answer reads as If no answer');
assert_equal('irreversible', PromptBrief::parse("Decide: x\nRisk: irreversible")['riskLevel'] ?? null, 'risk: irreversible');
assert_equal('irreversible', PromptBrief::parse("Decide: x\nReversible: no")['riskLevel'] ?? null, 'legacy: Reversible no reads as irreversible');
assert_equal('', PromptBrief::parse("Decide: x\nRisk: medium")['riskLevel'] ?? null, 'risk: an unknown value has no level');
assert_equal('a b', PromptBrief::parse("Decide: a\n  b")['decide'] ?? null, 'parse: a continuation line joins the part above');
$repeated = "Decide: x\nContext: first.\nContext: second.\nWhy: one.\nWhy: two.";
assert_equal('first. second.', PromptBrief::parse($repeated)['context'] ?? null, 'parse: a repeated marker adds to its part');
assert_equal('one. two.', PromptBrief::parse($repeated)['why'] ?? null, 'parse: a repeated Why keeps both lines');
assert_equal(null, PromptBrief::parse('Ready to proceed with this plan?'), 'parse: plain text is not a brief');
assert_equal(null, PromptBrief::parse("Context: only context\nWhy: no decide line"), 'parse: no Decide line, no brief');

assert_equal('Apply the Rector fixes?', PromptBrief::headline($brief), 'headline: a brief shows its Decide line');
assert_equal('Do you want to proceed?', PromptBrief::headline('Do you want to proceed?'), 'headline: plain text unchanged');

assert_equal('Apply the Rector fixes?', NotificationContentBuilder::push_blocked_body(['blocked_reason' => $brief]), 'push: a brief notifies with its Decide line only');
assert_equal('Plain question?', NotificationContentBuilder::push_blocked_body(['blocked_reason' => 'Plain question?']), 'push: a plain question is unchanged');

// ---- the browser half, in node ----
$node = trim((string)shell_exec('command -v node'));
if ($node === '') {
    fwrite(STDOUT, "  SKIP: node not installed, ui-prompt.js checks skipped\n");
    test_exit();
}

$script = <<<'JS'
var fs = require('fs'), vm = require('vm');
var ctx = { window: {}, document: { addEventListener: function () {} }, console: console };
ctx.window = ctx; vm.createContext(ctx);
vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), ctx);
var P = ctx.UiPrompt, out = {};
var brief = process.argv[3];
out.html = P.briefHtml(brief);
out.plain = P.briefHtml('Ready to proceed with this plan?');
out.headline = P.headline(brief);
out.plainHeadline = P.headline('Ready to proceed?');
out.xss = P.briefHtml('Decide: <img src=x onerror=1>?\nRisk: low');
out.legacy = P.briefHtml("Where: here\nDecide: pick\nWhy: why\nReversible: no\nNo answer: wait");
out.repeated = P.briefHtml('Decide: x\nContext: first.\nContext: second.\nWhy: one.\nWhy: two.');
out.label = P.labelHtml('Apply (Recommended)');
out.plainLabel = P.labelHtml('Skip');
out.form = P.multiForm([{ header: 'H', question: brief, options: [{ label: 'Apply (Recommended)', description: 'Next: do it.' }, { label: 'Skip', description: 'Next: no.' }] }], 'page', { agent: 'claude', runtime: 'headless' });
out.buttons = P.optionButtons([{ number: 1, label: 'Apply (Recommended)' }, { number: 2, label: 'Skip' }], 'page');
console.log(JSON.stringify(out));
JS;
$file = sys_get_temp_dir() . '/prompt-brief-' . bin2hex(random_bytes(5)) . '.js';
file_put_contents($file, $script);
try {
    $json = (string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__) . '/public/js/ui-prompt.js') . ' ' . escapeshellarg($brief) . ' 2>&1');
} finally {
    @unlink($file);
}
$js = json_decode($json, true);
assert_true(is_array($js), 'js: the script ran and printed JSON');
if (!is_array($js)) {
    fwrite(STDOUT, $json . "\n");
    test_exit();
}

assert_contains('class="ui-brief-decide">Apply the Rector fixes?', $js['html'], 'js: the headline');
assert_contains('class="ui-brief-context">2 test files differ', $js['html'], 'js: the context line');
assert_contains('<b>Why</b> Small, matches the earlier fix.', $js['html'], 'js: the recommendation callout');
assert_contains('ui-risk ui-risk-low">Low risk', $js['html'], 'js: the risk chip');
assert_contains('undo with git revert', $js['html'], 'js: the risk note');
assert_contains('If no answer: I wait.', $js['html'], 'js: the default');
assert_equal(null, $js['plain'], 'js: a plain question is not drawn as a brief');
assert_equal('Apply the Rector fixes?', $js['headline'], 'js: headline of a brief');
assert_equal('Ready to proceed?', $js['plainHeadline'], 'js: headline of plain text');
assert_true(!str_contains($js['xss'], '<img'), 'js: brief text is escaped');
assert_contains('ui-risk-irreversible', $js['legacy'], 'js: the older Reversible: no marker reads as irreversible');
assert_contains('class="ui-brief-context">first. second.</p>', $js['repeated'], 'js: a repeated marker adds to its part');
assert_contains('<b>Why</b> one. two.</p>', $js['repeated'], 'js: a repeated Why keeps both lines');
assert_equal('Apply<span class="ui-rec"> (Recommended)</span>', $js['label'], 'js: (Recommended) becomes a tag');
assert_equal('Skip', $js['plainLabel'], 'js: other labels unchanged');
assert_contains('data-label="Apply (Recommended)"', $js['buttons'], 'js: the answer label keeps its full text');
assert_contains('<span class="ui-rec"> (Recommended)</span>', $js['buttons'], 'js: the recommended option carries the tag');
assert_contains('class="ui-brief-decide"', $js['form'], 'js: a question form draws the brief');
assert_contains('data-lab>Apply<span class="ui-rec"> (Recommended)</span>', $js['form'], 'js: a form option tags the recommendation');

test_exit();
