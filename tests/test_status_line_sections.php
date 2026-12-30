<?php

declare(strict_types=1);

/**
 * HostAgent\Services\StatusLine::extract() and ::waiting_items(): reading the closing status of a final reply in the
 * rule 1226 section format (## Result ... ## Status) and, unchanged, in the old format. Written before the
 * implementation, from the Contract only. Interface assumed (the Contract names behaviour, not signatures):
 *   StatusLine::extract(string $text): string          the status phrase (trimmed) or '' when there is none
 *   StatusLine::waiting_items(string $text): list<string>  the non-empty trimmed lines of the "## Waiting on" section
 * Intent notes per group:
 *  - sections: the phrase is the body of "## Status", for each phrase, whatever optional sections come
 *    before it, and a trailing ```dibs fence and [complete ...]/[work ...] lines after it are ignored;
 *  - old format: with no "## Status" heading the last-three-non-empty-lines rule applies exactly as before
 *    (last match wins, trailing text on the line kept, a phrase four lines up is not seen);
 *  - waiting items: one item per line of "## Waiting on", none for a missing or empty section, fenced text ignored;
 *  - sad paths: a Status section is read strictly (exactly one phrase, no trailing text), CRLF reads like LF, a
 *    "## Status" inside a code fence is not a heading, unknown headings do not stop the reader.
 * Assumptions where the Contract is silent: when a real "## Status" heading exists, only its body counts (no fallback
 * to the last-three-lines rule); an unknown or out-of-order heading is the stop gate's problem, not the reader's.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/inbox.php';

use HostAgent\Services\StatusLine;

const SL_PHRASES = [
    'Safe to archive this session.',
    'Continue in this session: finish the parser tests.',
    'Continue in a different session: the reviewer, it needs a fresh context.',
    'Waiting on Andres: pick the branch.',
    'Waiting on Andres to run: the migration.',
    'Waiting on Andres to review: the diff.',
    'Waiting on Andres to decide: which branch.',
    'Waiting on other work: CI at noon.',
    'All planned work is done.',
];

function sl_reply(string $status, string $middle = ''): string
{
    return "## Result\nThe parser reads sections.\n\n" . $middle . "## Status\n" . $status . "\n";
}

inbox_group('sections: each phrase is read from ## Status', static function (): void {
    foreach (SL_PHRASES as $phrase) {
        assert_equal($phrase, StatusLine::extract(sl_reply($phrase)), "Result and Status only: {$phrase}");
    }

    $full = "## Result\nDone.\n\n## Unverified\nThe live run.\n\n## Blocked by\nNothing.\n\n## Decisions for Andres\nNone.\n\n## Waiting on\nCI at noon\n\n## Links\n[Plan](/p)\n\n## Status\n";

    foreach (SL_PHRASES as $phrase) {
        assert_equal($phrase, StatusLine::extract($full . $phrase . "\n"), "every optional section before it: {$phrase}");
    }

    assert_equal(SL_PHRASES[0], StatusLine::extract("## Result\nx\n\n## Status\n\n  " . SL_PHRASES[0] . "  \n\n"), 'blank lines and surrounding spaces around the phrase are trimmed');
    assert_equal(SL_PHRASES[3], StatusLine::extract(sl_reply(SL_PHRASES[3], "## Waiting on\nreviewer\n\n")), 'a Waiting on Andres status is not mixed up with a ## Waiting on section');
});

inbox_group('needs split: constants, wait_kind, is_waiting_on_andres, waiting_kinds', static function (): void {
    assert_equal('Waiting on Andres to run:', StatusLine::WAITING_RUN, 'WAITING_RUN');
    assert_equal('Waiting on Andres to review:', StatusLine::WAITING_REVIEW, 'WAITING_REVIEW');
    assert_equal('Waiting on Andres to decide:', StatusLine::WAITING_DECIDE, 'WAITING_DECIDE');
    assert_equal('run', StatusLine::wait_kind('Waiting on Andres to run: x'), 'wait_kind run');
    assert_equal('review', StatusLine::wait_kind('Waiting on Andres to review: x'), 'wait_kind review');
    assert_equal('decide', StatusLine::wait_kind('Waiting on Andres to decide: x'), 'wait_kind decide');
    assert_equal('decide', StatusLine::wait_kind('Waiting on Andres: x'), 'the legacy phrase is decide');
    assert_equal(null, StatusLine::wait_kind('Waiting on other work: x'), 'other work is null');
    assert_equal(null, StatusLine::wait_kind('All planned work is done.'), 'a ready line is null');
    assert_equal(null, StatusLine::wait_kind(''), 'empty is null');
    assert_equal(null, StatusLine::wait_kind('Waiting on Andres to run:'), 'a phrase with no text is null');
    assert_equal(null, StatusLine::wait_kind('Waiting on Andres to ponder: x'), 'an unknown kind is null');

    foreach (['Waiting on Andres: x', 'Waiting on Andres to run: x', 'Waiting on Andres to review: x', 'Waiting on Andres to decide: x'] as $state) {
        assert_equal(true, StatusLine::is_waiting_on_andres($state), "is_waiting_on_andres: {$state}");
    }

    assert_equal(false, StatusLine::is_waiting_on_andres('Waiting on other work: x'), 'other work is not Andres');
    assert_equal([['kind' => 'run', 'text' => 'a'], ['kind' => 'review', 'text' => 'b'], ['kind' => 'decide', 'text' => 'c']], StatusLine::waiting_kinds(['run: a', 'review: b', 'decide: c']), 'tagged lines');
    assert_equal([['kind' => 'decide', 'text' => 'plain line']], StatusLine::waiting_kinds(['plain line']), 'an untagged line is decide');
    assert_equal([['kind' => 'run', 'text' => 'a'], ['kind' => 'decide', 'text' => 'b']], StatusLine::waiting_kinds(['run: a', 'b']), 'tagged and untagged mix, in order');
    assert_equal([], StatusLine::waiting_kinds([]), 'no lines, no waits');
});

inbox_group('needs split: extract reads the new phrases, and a bare phrase is no status', static function (): void {
    foreach (['run', 'review', 'decide'] as $kind) {
        $line = "Waiting on Andres to {$kind}: the thing.";
        assert_equal($line, StatusLine::extract(sl_reply($line)), "section format: {$kind}");
        assert_equal($line, StatusLine::extract("Done.\n\n{$line}\n"), "old format: {$kind}");
        assert_equal('', StatusLine::extract(sl_reply("Waiting on Andres to {$kind}:")), "no text after the {$kind} phrase: no status");
    }

    assert_equal('Waiting on Andres: x', StatusLine::extract(sl_reply('Waiting on Andres: x')), 'the legacy phrase is still read');
    assert_equal('', StatusLine::extract(sl_reply('Waiting on Andres to ponder: x')), 'an unknown kind is not a status');
    assert_equal(1, preg_match(StatusLine::pattern(), 'Waiting on Andres to review: the diff'), 'the pattern matches a new phrase');
    assert_equal(['run: a', 'review: b', 'c'], StatusLine::waiting_items(sl_reply('Waiting on Andres to run: a.', "## Waiting on\nrun: a\nreview: b\nc\n\n")), 'waiting_items returns the raw lines, tags included');
});

inbox_group('sections: a trailing dibs fence and [complete]/[work] lines are ignored', static function (): void {
    $tail = "\n```dibs\nclaim 5\nrelease 5\n```\n[complete 5 | sha=abc1234 | notes]\n[work 5 | Parser tests]\n";

    foreach (SL_PHRASES as $phrase) {
        assert_equal($phrase, StatusLine::extract(sl_reply($phrase) . $tail), "phrase then the dibs block: {$phrase}");
    }

    assert_equal(SL_PHRASES[8], StatusLine::extract(sl_reply(SL_PHRASES[8]) . "[work none | tidy]\n"), 'only a [work] line after it');
    assert_equal(SL_PHRASES[8], StatusLine::extract(sl_reply(SL_PHRASES[8]) . "[complete 9 | sha=abc1234 | notes]"), 'only a [complete] line after it, no final newline');
    assert_equal(SL_PHRASES[7], StatusLine::extract(sl_reply(SL_PHRASES[7]) . "\n```dibs\nAll planned work is done.\n```\n"), 'a phrase inside the trailing dibs fence is not the status');
});

inbox_group('inventory: This session, Plan and Now lines above the phrase', static function (): void {
    $lines = "Now: idle\nThis session: docs (owner: 3141); push (owner: Andres)\nPlan 3134: 2 open steps: 3140 (owner: me), 3141 (NEXT: Andres | push)\nPlan 9: closed\n";

    foreach (SL_PHRASES as $phrase) {
        assert_equal($phrase, StatusLine::extract(sl_reply($lines . $phrase)), "the phrase below them is the status: {$phrase}");
    }

    $want = ['session' => 'docs (owner: 3141); push (owner: Andres)', 'plans' => ['Plan 3134: 2 open steps: 3140 (owner: me), 3141 (NEXT: Andres | push)', 'Plan 9: closed'], 'now' => 'idle'];
    assert_equal($want, StatusLine::inventory(sl_reply($lines . SL_PHRASES[0]) . "\n```dibs\nThis session: fenced\n```\n[complete 5 | n]\n"), 'each line is read, a fence and [complete] after them are not');
    assert_equal($want, StatusLine::inventory("Format: plain (short)\nDone.\n" . $lines . SL_PHRASES[0]), 'a reply without sections carries the same lines');
    assert_equal(SL_PHRASES[0], StatusLine::extract("Format: plain (short)\nDone.\n" . $lines . SL_PHRASES[0]), 'and its status is still read');

    $none = ['session' => null, 'plans' => [], 'now' => null];
    assert_equal($none, StatusLine::inventory(sl_reply(SL_PHRASES[0])), 'no lines: nothing');
    assert_equal($want, StatusLine::inventory("Done.\n" . $lines . SL_PHRASES[0] . "\nThanks."), 'a phrase followed by a last word still has its lines');
    assert_equal($none, StatusLine::inventory(''), 'empty text: nothing');
    assert_equal($none, StatusLine::inventory("This session: nothing left\nPlan 4: closed\nThat was the format.\n" . SL_PHRASES[0]), 'lines not directly above the phrase are prose');
    assert_equal($none, StatusLine::inventory("## Result\nThis session: x\nPlan 4: closed\n\n## Status\n" . SL_PHRASES[0]), 'nor are the same words in another section');
    assert_equal('', StatusLine::extract(sl_reply("Some prose.\n" . SL_PHRASES[0])), 'other text above the phrase: no status');
    assert_equal('', StatusLine::extract(sl_reply(SL_PHRASES[0] . "\nThis session: nothing left")), 'the phrase must be last');
    assert_equal('', StatusLine::extract(sl_reply('This session: nothing left')), 'the lines alone are no status');
});

inbox_group('inventory: a leftover needs an owner', static function (): void {
    foreach (['nothing left', 'nothing left.', 'docs (owner: Andres).', 'docs (owner: Andres (push))', 'docs (owner: 3141)', 'docs (owner: 3141); push (owner: Andres)'] as $ok) {
        assert_equal(true, StatusLine::leftovers_owned($ok), "owned: {$ok}");
    }

    foreach (['docs', 'docs (owner: )', 'docs (owner: 3141); push', '(owner: Andres)', 'docs (owner: 1);', 'docs (owner: 3141), push (urgent)', 'nothing left, mostly'] as $bad) {
        assert_equal(false, StatusLine::leftovers_owned($bad), "not owned: {$bad}");
    }
});

inbox_group('old format: the status phrase among the last three non-empty lines, as before', static function (): void {
    foreach (SL_PHRASES as $phrase) {
        assert_equal($phrase, StatusLine::extract("Fixed the bug.\n\n" . $phrase . "\n"), "last line: {$phrase}");
    }

    assert_equal('Waiting on Andres: x', StatusLine::extract("Waiting on Andres: x\nNow: y\n\nmore\n"), 'the third non-empty line from the end counts');
    assert_equal('', StatusLine::extract("Waiting on Andres: x\nNow: y\none\ntwo\nthree"), 'the fourth from the end does not');
    assert_equal('Safe to archive this session.', StatusLine::extract("Safe to archive this session.\n\n\n  \n"), 'trailing blank lines do not count as lines');
    assert_equal('Waiting on Andres: pick one', StatusLine::extract("  Waiting on Andres: pick one   \nNow: reading\n"), 'the line is trimmed');
    assert_equal('Continue in this session: a. Thanks for waiting.', StatusLine::extract("Continue in this session: a. Thanks for waiting."), 'old format keeps trailing text on the line, as the pattern does today');
    assert_equal('All planned work is done.', StatusLine::extract("Waiting on Andres: old\nAll planned work is done.\n"), 'the last matching line wins');
    assert_equal('', StatusLine::extract("Nothing special here.\nJust prose.\n"), 'no phrase: empty string');
    assert_equal('', StatusLine::extract(''), 'empty text: empty string');
    assert_equal('', StatusLine::extract("\n \n\t\n"), 'blank text: empty string');
    assert_equal('Safe to archive this session.', StatusLine::extract("Done.\r\nSafe to archive this session.\r\n"), 'old format with CRLF');
});

inbox_group('waiting items: one item per line of ## Waiting on', static function (): void {
    assert_equal([], StatusLine::waiting_items(sl_reply(SL_PHRASES[0])), 'no section: no items');
    assert_equal(['CI at noon'], StatusLine::waiting_items(sl_reply(SL_PHRASES[7], "## Waiting on\nCI at noon\n\n")), 'one line: one item');
    assert_equal(['CI at noon', 'review from the second session', 'Andres to approve the push'], StatusLine::waiting_items(sl_reply(SL_PHRASES[7], "## Waiting on\nCI at noon\nreview from the second session\nAndres to approve the push\n\n")), 'several lines: several items, in order');
    assert_equal(['a', 'b'], StatusLine::waiting_items(sl_reply(SL_PHRASES[7], "## Waiting on\n\n  a  \n\n\tb\n\n")), 'blank lines are not items and lines are trimmed');
    assert_equal(['one', 'two'], StatusLine::waiting_items("## Result\nx\n\n## Waiting on\none\ntwo\n\n## Links\n[L](/l)\n\n## Status\n" . SL_PHRASES[7] . "\n"), 'the section ends at the next heading; Links lines are not items');
    assert_equal(['one'], StatusLine::waiting_items("## Result\nx\n\n## Waiting on\none\n\n## Status\n" . SL_PHRASES[7] . "\n\n```dibs\nclaim 1\n```\n[work 1 | g]\n"), 'the dibs block after Status is not an item');
});

inbox_group('sad paths: no ## Status section', static function (): void {
    assert_equal('', StatusLine::extract("## Result\nDone, but I forgot the status.\n"), 'Result only: no status');
    assert_equal('', StatusLine::extract("## Result\nDone.\n\n## Links\n[L](/l)\n"), 'Result and Links: no status');
    assert_equal('', StatusLine::extract("## Result\nDone.\n\n## Status\n"), 'an empty Status section: no status');
    assert_equal('', StatusLine::extract("## Result\nDone.\n\n## Status\n\n```dibs\nclaim 5\n```\n[complete 5 | sha=abc1234 | n]\n"), 'a Status section holding only the dibs block: no status');
});

inbox_group('sad paths: unknown headings and a malformed Status body', static function (): void {
    assert_equal(SL_PHRASES[0], StatusLine::extract("## Result\nx\n\n## Surprise\ny\n\n## Status\n" . SL_PHRASES[0] . "\n"), 'an unknown heading before Status does not stop the reader');
    assert_equal(['a'], StatusLine::waiting_items("## Result\nx\n\n## Surprise\ny\n\n## Waiting on\na\n\n## Status\n" . SL_PHRASES[7] . "\n"), 'and does not hide ## Waiting on');
    assert_equal('', StatusLine::extract("## Result\nx\n\n## Status\nSafe to archive this session. Nothing else to do.\n"), 'a phrase with trailing text after an exact phrase is not a status');
    assert_equal('', StatusLine::extract("## Result\nx\n\n## Status\nAll planned work is done, thanks.\n"), 'a near-miss phrase is not a status');
    assert_equal('', StatusLine::extract("## Result\nx\n\n## Status\nContinue in this session:\n"), 'a prefix phrase with no text after the colon is not a status');
    assert_equal('', StatusLine::extract("## Result\nx\n\n## Status\nSafe to archive this session.\nAll planned work is done.\n"), 'two phrases in Status: not exactly one, so none');
    assert_equal('', StatusLine::extract("## Result\nx\n\n## Status\nDone for today.\n"), 'prose in Status: none');
    assert_equal('', StatusLine::extract("## Result\nSafe to archive this session.\n\n## Status\nDone for today.\n"), 'a phrase in Result does not rescue a bad Status section');
    assert_equal('Continue in this session: x.', StatusLine::extract("## Result\nx\n\n## Status\nContinue in this session: x.\n"), 'a prefix phrase with text is a status');
});

inbox_group('sad paths: CRLF input reads like LF', static function (): void {
    foreach (SL_PHRASES as $phrase) {
        $crlf = str_replace("\n", "\r\n", sl_reply($phrase) . "\n```dibs\nclaim 5\n```\n[complete 5 | sha=abc1234 | n]\n");
        assert_equal($phrase, StatusLine::extract($crlf), "CRLF: {$phrase}");
    }

    assert_equal(['one', 'two'], StatusLine::waiting_items(str_replace("\n", "\r\n", "## Result\nx\n\n## Waiting on\none\ntwo\n\n## Status\n" . SL_PHRASES[7] . "\n")), 'CRLF waiting items carry no carriage returns');
});

inbox_group('sad paths: a ## Status or ## Waiting on inside a code fence is not a heading', static function (): void {
    $fenced = "## Result\nThe format is:\n\n```\n## Status\nAll planned work is done.\n```\n\n";
    assert_equal(SL_PHRASES[0], StatusLine::extract($fenced . "## Status\n" . SL_PHRASES[0] . "\n"), 'the real Status after a fenced example wins');
    assert_equal(SL_PHRASES[7], StatusLine::extract($fenced . "## Status\n" . SL_PHRASES[7] . "\n\n```dibs\nclaim 5\n```\n"), 'also with a dibs block after it');
    assert_equal(['real'], StatusLine::waiting_items("## Result\nx\n\n```\n## Waiting on\nfake\n```\n\n## Waiting on\nreal\n\n## Status\n" . SL_PHRASES[7] . "\n"), 'a fenced ## Waiting on contributes no items');
    assert_equal([], StatusLine::waiting_items("## Result\nx\n\n```\n## Waiting on\nfake\n```\n\n## Status\n" . SL_PHRASES[0] . "\n"), 'and with no real section there are none');
    assert_equal(['a'], StatusLine::waiting_items("## Result\nx\n\n## Waiting on\na\n```\n## Status\nnot a heading\n```\n\n## Status\n" . SL_PHRASES[7] . "\n"), 'a fenced heading inside the section does not end it');
});

inbox_group('sad paths: empty ## Waiting on', static function (): void {
    assert_equal([], StatusLine::waiting_items("## Result\nx\n\n## Waiting on\n\n## Status\n" . SL_PHRASES[7] . "\n"), 'an empty section has no items');
    assert_equal([], StatusLine::waiting_items("## Result\nx\n\n## Waiting on\n   \n\t\n## Status\n" . SL_PHRASES[7] . "\n"), 'a whitespace-only section has no items');
    assert_equal([], StatusLine::waiting_items(''), 'empty text has no items');
    assert_equal([], StatusLine::waiting_items("Waiting on Andres: pick one\n"), 'an old-format status line is not a waiting section');
    assert_equal(SL_PHRASES[7], StatusLine::extract("## Result\nx\n\n## Waiting on\n\n## Status\n" . SL_PHRASES[7] . "\n"), 'an empty section does not hide the status');
});

inbox_group('the status pattern matches only at the start of a line', static function (): void {
    assert_equal(1, preg_match(StatusLine::pattern(), 'Waiting on Andres: pick one'), 'a status line matches');
    assert_equal(0, preg_match(StatusLine::pattern(), 'The report says "Waiting on Andres: x" in prose'), 'prose that quotes a status phrase does not match');
});

test_exit();
