<?php
declare(strict_types=1);

/**
 * Exercises host-agent/lib/Services/LocalFileService.php against a throwaway
 * "home": ~ expansion, the home-directory boundary (including symlinks and
 * relative paths), markdown/text/image/binary classification, the preview cap
 * and the raw byte/media-type response.
 */

require __DIR__ . '/lib/assert.php';
require dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\Config;
use HostAgent\Services\LocalFileService;

$home = sys_get_temp_dir() . '/sessioneer-test-localfile-' . bin2hex(random_bytes(4));
$outside = sys_get_temp_dir() . '/sessioneer-test-localfile-outside-' . bin2hex(random_bytes(4));

mkdir($home . '/notes', 0700, true);
mkdir($home . '/docs', 0700, true);

file_put_contents($home . '/notes/todo.md', "# Todo\n\n- one task\n");
file_put_contents($home . '/docs/code.php', "<?php\necho 'hi';\n");
file_put_contents($home . '/docs/photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true) ?: '');
file_put_contents($home . '/docs/blob.bin', "abc\0def");
file_put_contents($home . '/docs/big.txt', str_repeat('a', 2097162));
file_put_contents($outside, 'secret');

@symlink($outside, $home . '/docs/escape.txt');

putenv('HOME_ROOT=' . $home);

function localfile_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $full = $dir . '/' . $entry;
        is_dir($full) && !is_link($full) ? localfile_rrmdir($full) : @unlink($full);
    }

    @rmdir($dir);
}

try {
    assert_equal($home, Config::home_root(), 'home_root: the fixture home is what the service will bound itself to');

    // --- markdown, absolute and ~-relative ---
    $md = LocalFileService::read_local_file($home . '/notes/todo.md');
    assert_equal(true, $md['ok'] ?? null, 'read_local_file: an absolute path inside the home is read');
    assert_equal('markdown', $md['kind'] ?? null, 'read_local_file: .md is markdown');
    assert_equal('~/notes/todo.md', $md['display_path'] ?? null, 'read_local_file: the home prefix is displayed as ~');
    assert_contains('- one task', is_string($md['text'] ?? null) ? $md['text'] : '', 'read_local_file: the text rides along for the viewer');
    assert_equal(false, $md['truncated'] ?? null, 'read_local_file: a small file is not marked truncated');

    $tilde = LocalFileService::read_local_file('~/notes/todo.md');
    assert_equal($md['path'] ?? null, $tilde['path'] ?? null, 'read_local_file: ~/ resolves to the same file');

    // --- source text, image and binary classification ---
    $php = LocalFileService::read_local_file($home . '/docs/code.php');
    assert_equal('text', $php['kind'] ?? null, 'read_local_file: source code is text');
    assert_equal('php', $php['lang'] ?? null, 'read_local_file: .php names the highlighter language');

    $png = LocalFileService::read_local_file($home . '/docs/photo.png');
    assert_equal('image', $png['kind'] ?? null, 'read_local_file: .png is an image');
    assert_equal('image/png', $png['media_type'] ?? null, 'read_local_file: an image reports its media type');
    assert_equal(false, isset($png['text']), 'read_local_file: an image gets no text preview');

    $bin = LocalFileService::read_local_file($home . '/docs/blob.bin');
    assert_equal('binary', $bin['kind'] ?? null, 'read_local_file: a NUL byte marks the file binary');

    // --- the preview cap ---
    $big = LocalFileService::read_local_file($home . '/docs/big.txt');
    assert_equal(true, $big['truncated'] ?? null, 'read_local_file: a file over the preview cap says so');
    assert_equal(2097152, is_string($big['text'] ?? null) ? strlen($big['text']) : 0, 'read_local_file: the preview stops at 2 MiB');

    // --- the home boundary ---
    $outsideRead = LocalFileService::read_local_file($outside);
    assert_equal(false, $outsideRead['ok'] ?? null, 'read_local_file: a real file outside the home is refused');
    assert_equal('Path is outside the home directory', $outsideRead['message'] ?? null, 'read_local_file: and says why');

    $escape = LocalFileService::read_local_file($home . '/docs/escape.txt');
    assert_equal(false, $escape['ok'] ?? null, 'read_local_file: a symlink out of the home is refused (realpath lands outside)');

    $relative = LocalFileService::read_local_file('notes/todo.md');
    assert_equal(false, $relative['ok'] ?? null, 'read_local_file: a relative path is refused');

    $missing = LocalFileService::read_local_file($home . '/notes/nope.md');
    assert_equal(false, $missing['ok'] ?? null, 'read_local_file: a missing file is refused');
    assert_equal('File not found', $missing['message'] ?? null, 'read_local_file: missing reads as not found');

    $directory = LocalFileService::read_local_file($home . '/notes');
    assert_equal(false, $directory['ok'] ?? null, 'read_local_file: a directory is not a file');

    $empty = LocalFileService::read_local_file('');
    assert_equal(false, $empty['ok'] ?? null, 'read_local_file: an empty path is refused');

    // --- raw mode backs "Open original" ---
    $raw = LocalFileService::read_local_file($home . '/notes/todo.md', true);
    assert_equal(true, $raw['ok'] ?? null, 'read_local_file raw: the file is returned');
    assert_equal("# Todo\n\n- one task\n", base64_decode((string)($raw['data'] ?? ''), true), 'read_local_file raw: the bytes are the file itself');
    assert_equal('text/markdown; charset=utf-8', $raw['media_type'] ?? null, 'read_local_file raw: markdown stays text (never text/html)');
    assert_equal('todo.md', $raw['filename'] ?? null, 'read_local_file raw: the download name is the basename');

    $rawImage = LocalFileService::read_local_file($home . '/docs/photo.png', true);
    assert_equal('image/png', $rawImage['media_type'] ?? null, 'read_local_file raw: an image keeps its real type');

    $rawBinary = LocalFileService::read_local_file($home . '/docs/blob.bin', true);
    assert_equal('application/octet-stream', $rawBinary['media_type'] ?? null, 'read_local_file raw: a binary file downloads instead of rendering as text');

    $rawText = LocalFileService::read_local_file($home . '/docs/code.php', true);
    assert_equal('text/plain; charset=utf-8', $rawText['media_type'] ?? null, 'read_local_file raw: source code is plain text, never text/html');
} finally {
    localfile_rrmdir($home);
    @unlink($outside);
}

test_exit();
