<?php

declare(strict_types=1);

/**
 * The MCP/OAuth HTTP routes (src/routes.php) and the bin/mcp-passphrase-hash generator. Routes:
 * the well-known metadata endpoints, register/authorize/token, and /mcp (registered on both verbs;
 * the GET 405 is controller-level and not unit-tested here). The generator is run through
 * proc_open with a piped stdin (non-TTY): a passphrase under 16 characters exits non-zero, and a
 * valid one prints the single-quoted MCP_AUTHORIZE_PASSPHRASE_HASH line whose hash password_verify()s.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

// ---- routes ---------------------------------------------------------------------------------

echo "Routes\n";
$path = '/front-controller-path';
$router = require __DIR__ . '/../src/routes.php';
assert_equal('/front-controller-path', $path, 'routes.php leaves the including front controller\'s $path untouched');

foreach ([
    'GET /.well-known/oauth-protected-resource',
    'GET /.well-known/oauth-protected-resource/mcp',
    'GET /.well-known/oauth-authorization-server',
    'POST /oauth/register',
    'GET /oauth/authorize',
    'POST /oauth/authorize',
    'POST /oauth/token',
    'POST /mcp',
    'GET /mcp',
] as $spec) {
    [$method, $routePath] = explode(' ', $spec, 2);
    assert_true($router->match($method, $routePath) !== null, "route registered: {$spec}");
}

// ---- generator ------------------------------------------------------------------------------

echo "Generator\n";
$bin = __DIR__ . '/../bin/mcp-passphrase-hash';

$run = static function (string $stdin) use ($bin): array {
    $cmd = [PHP_BINARY, $bin];
    $pipes = [];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($proc === false) {
        return [-1, '', ''];
    }
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), $stdout, $stderr];
};

// fewer than 16 characters is refused
[$exit, $stdout, $stderr] = $run("short\nshort\n");
assert_true($exit !== 0, 'a passphrase under 16 characters is refused (non-zero exit)');

// exactly 16 characters is accepted
$pass16 = 'abcdefghijklmnop';
[$exit, $stdout, $stderr] = $run($pass16 . "\n" . $pass16 . "\n");
assert_equal(0, $exit, 'a 16-character passphrase is accepted');
$matched = preg_match("/^MCP_AUTHORIZE_PASSPHRASE_HASH='(.+)'$/", trim($stdout), $m);
assert_equal(1, $matched, 'prints the single-quoted line');
assert_true($matched === 1 && password_verify($pass16, $m[1]), 'the printed hash password_verify()s');

// a longer passphrase
$pass = 'correct horse battery staple';
[$exit, $stdout, $stderr] = $run($pass . "\n" . $pass . "\n");
assert_equal(0, $exit, 'a longer passphrase is accepted');
$matched = preg_match("/^MCP_AUTHORIZE_PASSPHRASE_HASH='(.+)'$/", trim($stdout), $m2);
assert_equal(1, $matched, 'prints the single-quoted line for a longer passphrase');
assert_true($matched === 1 && password_verify($pass, $m2[1]), 'the longer printed hash password_verify()s');

test_exit();
