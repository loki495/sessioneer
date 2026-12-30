<?php
declare(strict_types=1);

/**
 * public/js/markdown.js (the transcript renderer's inline markdown) in a real
 * browser engine: plain text, HTML escaping, bold/italic (both marker styles,
 * nesting, the unmatched-asterisk and underscore-word guards), code spans, both
 * list types, fenced blocks, pipe tables and the NUL-placeholder collision case. The
 * expected strings are the output of the PHP renderer this file replaced, so
 * the shipped format is unchanged.
 *
 * Skips (exit 0) when no Chrome is on the host. *_browser.php so tests/run.sh's
 * --no-browser/--browser filtering applies.
 */

require __DIR__ . '/lib/assert.php';
require __DIR__ . '/lib/cdp.php';

$markdownJs = (string)file_get_contents(dirname(__DIR__) . '/public/js/markdown.js');
// The page scripts define this global before markdown.js is used.
$escapeHtmlJs = "function escapeHtml(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\"/g, '&quot;').replace(/'/g, '&#39;'); }";

$p = fn (string $html): string => '<p class="whitespace-pre-wrap break-words">' . $html . '</p>';
$code = fn (string $html): string => '<code class="px-1 py-0.5 rounded bg-slate-800 text-slate-200 text-[0.85em] font-mono">' . $html . '</code>';
$cell = fn (string $tag, string $html, string $align): string => '<' . $tag . ($align !== '' ? ' class="md-align-' . $align . '"' : '') . '><div class="md-cell">' . $html . '</div></' . $tag . '>';
$th = fn (string $html, string $align = ''): string => $cell('th', $html, $align);
$td = fn (string $html, string $align = ''): string => $cell('td', $html, $align);
$table = fn (array $head, array $rows): string => '<div class="md-table" tabindex="0"><table><thead><tr>' . implode('', $head) . '</tr></thead>'
    . ($rows === [] ? '' : '<tbody>' . implode('', array_map(fn (array $row): string => '<tr>' . implode('', $row) . '</tr>', $rows)) . '</tbody>')
    . '</table></div>';

$cases = [
    ['Just a plain reply, nothing special.', '<p class="whitespace-pre-wrap break-words">Just a plain reply, nothing special.</p>'],
    ['', ''],
    ['<script>alert(1)</script>', '<p class="whitespace-pre-wrap break-words">&lt;script&gt;alert(1)&lt;/script&gt;</p>'],
    ['a **bold** word', '<p class="whitespace-pre-wrap break-words">a <strong>bold</strong> word</p>'],
    ['a __bold__ word', '<p class="whitespace-pre-wrap break-words">a <strong>bold</strong> word</p>'],
    ['a *italic* word', '<p class="whitespace-pre-wrap break-words">a <em>italic</em> word</p>'],
    ['**bold with *nested* inside**', '<p class="whitespace-pre-wrap break-words"><strong>bold with <em>nested</em> inside</strong></p>'],
    ['This * is not italic because unmatched', '<p class="whitespace-pre-wrap break-words">This * is not italic because unmatched</p>'],
    ['my_variable_name stays intact', '<p class="whitespace-pre-wrap break-words">my_variable_name stays intact</p>'],
    ['run `**not bold**` literally', '<p class="whitespace-pre-wrap break-words">run <code class="px-1 py-0.5 rounded bg-slate-800 text-slate-200 text-[0.85em] font-mono">**not bold**</code> literally</p>'],
    ['[Inventory audit](https://sessioneer.example/session?session=claude-headless-20260101-120000)', '<p class="whitespace-pre-wrap break-words"><a href="https://sessioneer.example/session?session=claude-headless-20260101-120000" target="_blank" rel="noopener noreferrer">Inventory audit</a></p>'],
    ['[Archived \[worker\] <review>](https://sessioneer.example/archived-session?agent_session_id=abcd&jump_line=8)', '<p class="whitespace-pre-wrap break-words"><a href="https://sessioneer.example/archived-session?agent_session_id=abcd&amp;jump_line=8" target="_blank" rel="noopener noreferrer">Archived [worker] &lt;review&gt;</a></p>'],
    ['- [First](https://example.test/) and [Second](https://example.test/next)', '<ul class="list-disc pl-5 space-y-0.5"><li class="whitespace-pre-wrap break-words"><a href="https://example.test/" target="_blank" rel="noopener noreferrer">First</a> and <a href="https://example.test/next" target="_blank" rel="noopener noreferrer">Second</a></li></ul>'],
    ['[Unsafe](javascript:void(0)) [Invalid](https://?)', '<p class="whitespace-pre-wrap break-words">[Unsafe](javascript:void(0)) [Invalid](https://?)</p>'],
    ['[Ansible explained](/home/andres/www/site/docs/explained.md)', '<p class="whitespace-pre-wrap break-words"><a class="md-file-link" href="/session_file_raw.php?path=%2Fhome%2Fandres%2Fwww%2Fsite%2Fdocs%2Fexplained.md" data-file="/home/andres/www/site/docs/explained.md">Ansible explained</a></p>'],
    ['[Notes](~/notes.md)', '<p class="whitespace-pre-wrap break-words"><a class="md-file-link" href="/session_file_raw.php?path=~%2Fnotes.md" data-file="~/notes.md">Notes</a></p>'],
    ['[Session](/session?session=abc)', '<p class="whitespace-pre-wrap break-words">[Session](/session?session=abc)</p>'],
    ['[No path](/session)', '<p class="whitespace-pre-wrap break-words">[No path](/session)</p>'],
    ['[`[Example](https://example.test/)`](https://example.test/)', '<p class="whitespace-pre-wrap break-words"><a href="https://example.test/" target="_blank" rel="noopener noreferrer"><code class="px-1 py-0.5 rounded bg-slate-800 text-slate-200 text-[0.85em] font-mono">[Example](https://example.test/)</code></a></p>'],
    ['## Heading *two*', '<h2 class="md-heading md-heading-2">Heading <em>two</em></h2>'],
    ['> quoted **text**', '<blockquote class="md-quote">quoted <strong>text</strong></blockquote>'],
    ['---', '<hr class="md-hr">'],
    ["- [x] done\n- [ ] todo", '<ul class="list-disc pl-5 space-y-0.5"><li class="md-task"><input type="checkbox" disabled checked><span class="whitespace-pre-wrap break-words">done</span></li><li class="md-task"><input type="checkbox" disabled><span class="whitespace-pre-wrap break-words">todo</span></li></ul>'],
    ["```json\n{\"a\":1,\"ok\":true}\n```", '<pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1" data-lang="json"><code>{<span class="tok-key">&quot;a&quot;</span>:<span class="tok-num">1</span>,<span class="tok-key">&quot;ok&quot;</span>:<span class="tok-lit">true</span>}</code></pre>'],
    ["```php\n<?php\necho 'hi';\n```", '<pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1" data-lang="php"><code>&lt;?php' . "\n" . '<span class="tok-kw">echo</span> <span class="tok-str">&#39;hi&#39;</span>;</code></pre>'],
    ['`[Example](https://example.test/)`', '<p class="whitespace-pre-wrap break-words"><code class="px-1 py-0.5 rounded bg-slate-800 text-slate-200 text-[0.85em] font-mono">[Example](https://example.test/)</code></p>'],
    ["- a\n- b", '<ul class="list-disc pl-5 space-y-0.5"><li class="whitespace-pre-wrap break-words">a</li><li class="whitespace-pre-wrap break-words">b</li></ul>'],
    ["1. first\n2. second", '<ol class="list-decimal pl-5 space-y-0.5"><li class="whitespace-pre-wrap break-words">first</li><li class="whitespace-pre-wrap break-words">second</li></ol>'],
    ["3. third\n4. fourth", '<ol class="list-decimal pl-5 space-y-0.5" start="3"><li class="whitespace-pre-wrap break-words">third</li><li class="whitespace-pre-wrap break-words">fourth</li></ol>'],
    ["before\n```\nfoo `bar` baz\n```\nafter", '<p class="whitespace-pre-wrap break-words">before</p><pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1"><code>foo `bar` baz</code></pre><p class="whitespace-pre-wrap break-words">after</p>'],
    ["```\n<script>alert(1)</script>\n```", '<pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1"><code>&lt;script&gt;alert(1)&lt;/script&gt;</code></pre>'],
    ['the IC5 pin should not be corrupted', '<p class="whitespace-pre-wrap break-words">the IC5 pin should not be corrupted</p>'],
    ["| a | b |\n|---|---|\n| 1 | 2 |", $table([$th('a'), $th('b')], [[$td('1'), $td('2')]])],
    ["a | b\n--- | ---\n1 | 2", $table([$th('a'), $th('b')], [[$td('1'), $td('2')]])],
    ["| l | c | r | n |\n|:--|:-:|--:|---|", $table([$th('l'), $th('c', 'center'), $th('r', 'right'), $th('n')], [])],
    ["| **x** | <i> |\n|---|---|\n| `a|b` | c\\|d |", $table([$th('<strong>x</strong>'), $th('&lt;i&gt;')], [[$td($code('a|b')), $td('c|d')]])],
    ["| a | b |\n|---|---|\n| 1 |\n| 1 | 2 | 3 |\n|  |  |", $table([$th('a'), $th('b')], [[$td('1'), $td('')], [$td('1'), $td('2 | 3')], [$td(''), $td('')]])],
    ["before\n| a |\n|---|\n| 1 |\nafter\n- x | y", $p('before') . $table([$th('a')], [[$td('1')]]) . $p('after') . '<ul class="list-disc pl-5 space-y-0.5"><li class="whitespace-pre-wrap break-words">x | y</li></ul>'],
    ["a | b\n---", $p("a | b") . '<hr class="md-hr">'],
    ["| a | b |\n|---|", $p("| a | b |\n|---|")],
    ["run a | b\nthen c", $p("run a | b\nthen c")],
    ["```\n| a |\n|---|\n```", '<pre class="whitespace-pre overflow-auto rounded border border-slate-800 bg-slate-950/60 px-2 py-1.5 text-xs text-slate-300 my-1"><code>| a |' . "\n" . '|---|</code></pre>'],
];

$relativeCases = [
    ['[Next step](02-install.md)', '/home/andres/www/site/docs', '<p class="whitespace-pre-wrap break-words"><a class="md-file-link" href="/session_file_raw.php?path=%2Fhome%2Fandres%2Fwww%2Fsite%2Fdocs%2F02-install.md" data-file="/home/andres/www/site/docs/02-install.md">Next step</a></p>'],
    ['[Readme](../README.md)', '/home/andres/www/site/docs', '<p class="whitespace-pre-wrap break-words"><a class="md-file-link" href="/session_file_raw.php?path=%2Fhome%2Fandres%2Fwww%2Fsite%2FREADME.md" data-file="/home/andres/www/site/README.md">Readme</a></p>'],
    ['[Section](notes.md#top)', '/home/andres/www/site/docs', '<p class="whitespace-pre-wrap break-words"><a class="md-file-link" href="/session_file_raw.php?path=%2Fhome%2Fandres%2Fwww%2Fsite%2Fdocs%2Fnotes.md" data-file="/home/andres/www/site/docs/notes.md">Section</a></p>'],
    ['[Top](#top)', '/home/andres/www/site/docs', '<p class="whitespace-pre-wrap break-words">[Top](#top)</p>'],
    ['[Remote](https://example.test/)', '/home/andres/www/site/docs', '<p class="whitespace-pre-wrap break-words"><a href="https://example.test/" target="_blank" rel="noopener noreferrer">Remote</a></p>'],
    ['[Absolute](/home/andres/www/site/docs/x.md)', '/home/andres/www/site', '<p class="whitespace-pre-wrap break-words"><a class="md-file-link" href="/session_file_raw.php?path=%2Fhome%2Fandres%2Fwww%2Fsite%2Fdocs%2Fx.md" data-file="/home/andres/www/site/docs/x.md">Absolute</a></p>'],
    ['[Next step](02-install.md)', '', '<p class="whitespace-pre-wrap break-words">[Next step](02-install.md)</p>'],
];

$browser = null;
$page = null;

try {
    $chromeBin = cdp_find_chrome();

    if ($chromeBin === null) {
        echo "  SKIP: no headless browser found - this test file has nothing else to check\n";
    } else {
        $browser = cdp_launch($chromeBin);
        $page = $browser !== null ? cdp_open_page($browser) : null;
    }

    if ($page !== null) {
        $setupOk = cdp_evaluate($page, $escapeHtmlJs . "\n" . $markdownJs . "\ntypeof renderMarkdown === 'function';");
        assert_true($setupOk === true, 'markdown.js evaluates cleanly and defines renderMarkdown()');

        if ($setupOk === true) {
            foreach ($cases as $i => [$input, $expected]) {
                assert_equal($expected, cdp_evaluate($page, 'renderMarkdown(' . json_encode($input) . ');'), "renderMarkdown: case #{$i} (" . substr(json_encode($input), 0, 40) . ')');
            }

            $render = fn (string $md): string => (string)cdp_evaluate($page, 'renderMarkdown(' . json_encode($md) . ');');

            // Indented fences (typical inside a list item) render as the same code block
            // as the unindented fence with the de-indented content.
            $indentedCases = [
                'indented fence, 3 spaces, bash' => ["   ```bash\n   cd /tmp && ls\n   ```", "```bash\ncd /tmp && ls\n```"],
                'indented fence, 2 spaces, no language' => ["  ```\n  foo `bar`\n  ```", "```\nfoo `bar`\n```"],
                'indented fence, nested code indentation kept' => ["   ```php\n   if (1) {\n       echo 'x';\n   }\n   ```", "```php\nif (1) {\n    echo 'x';\n}\n```"],
                'indented fence, code line indented less than fence' => ["    ```\n    deep\n  shallow\n    ```", "```\ndeep\nshallow\n```"],
                'indented fence between paragraphs' => ["before\n\n   ```json\n   {\"a\":1}\n   ```\n\nafter", "before\n\n```json\n{\"a\":1}\n```\n\nafter"],
            ];

            foreach ($indentedCases as $name => [$indented, $plain]) {
                $got = $render($indented);
                assert_equal($render($plain), $got, "renderMarkdown indented fence: {$name} matches the unindented fence");
                assert_true(preg_match('/CB\d/', $got) === 0, "renderMarkdown indented fence: {$name} has no CB<digit> text");
            }

            $listOut = $render("1. First\n2. Run this:\n\n   ```bash\n   cd /tmp && ls\n   ```\n\n3. Third");
            $bashBlock = $render("```bash\ncd /tmp && ls\n```");
            assert_true(str_contains($bashBlock, '<pre ') && str_contains($bashBlock, 'cd /tmp &amp;&amp; ls'), 'harness: unindented bash fence renders a code block');
            assert_true(str_contains($listOut, $bashBlock), 'renderMarkdown fenced block in a numbered list: the bash code block HTML is present');
            assert_true(preg_match('/CB\d/', $listOut) === 0, 'renderMarkdown fenced block in a numbered list: no CB<digit> text');

            foreach (['First', 'Run this:', 'Third'] as $item) {
                assert_true(preg_match('/<li[^>]*>[^<]*' . preg_quote($item, '/') . '/', $listOut) === 1, "renderMarkdown fenced block in a numbered list: '{$item}' is inside an <li>");
            }

            foreach ($relativeCases as $i => [$input, $base, $expected]) {
                assert_equal($expected, cdp_evaluate($page, 'renderMarkdown(' . json_encode($input) . ', null, ' . json_encode($base) . ');'), "renderMarkdown from a file folder: case #{$i} (" . substr(json_encode($input), 0, 40) . ')');
            }
        }
    }
} finally {
    if ($page !== null) {
        cdp_close_page($page);
    }

    if ($browser !== null) {
        cdp_shutdown($browser);
    }
}

test_exit();
