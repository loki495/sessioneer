<?php

declare(strict_types=1);

/**
 * TranscriptRedactor: secrets in transcript text are replaced, ordinary content is kept.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

use HostAgent\Services\TranscriptRedactor;

$redact = static fn (string $text): string => TranscriptRedactor::redact($text);

echo "Authorization and bearer\n";
assert_equal('[redacted]', $redact('Bearer abc123'), 'a bearer token is replaced');
assert_equal('Authorization: [redacted]', $redact('Authorization: Basic dXNlcjpwYXNz'), 'an authorization header value is replaced');
assert_equal('Authorization: [redacted]', $redact('Authorization: Bearer abc123'), 'a bearer authorization header is replaced');

echo "Key and value\n";
assert_equal('token=[redacted]', $redact('token=abc123'), 'token= value is replaced keeping the key');
assert_equal('secret: [redacted]', $redact('secret: hunter2'), 'secret: value is replaced keeping the key');
assert_equal('password=[redacted]', $redact('password=p@ss'), 'password= value is replaced');
assert_equal('passwd: [redacted]', $redact('passwd: xyz'), 'passwd value is replaced');
assert_equal('api_key=[redacted]', $redact('api_key=abc'), 'api_key value is replaced');
assert_equal('API-KEY: [redacted]', $redact('API-KEY: abc'), 'api-key value is replaced');
assert_equal('client_secret=[redacted]', $redact('client_secret=abc'), 'client_secret value is replaced');
assert_equal('access_key: [redacted]', $redact('access_key: abc'), 'access_key value is replaced');
assert_equal('token=[redacted] ink', $redact('token=abc ink'), 'only the value is replaced');
assert_equal('api_key=[redacted]', $redact('api_key="a b"'), 'quoted values are replaced');

echo "Token shapes\n";
assert_equal('[redacted]', $redact('sk-ant-api03-abcdefghijk'), 'an Anthropic key is replaced');
assert_equal('[redacted]', $redact('sk-abcdefghijklmnopqrstuvwx'), 'a long sk- key is replaced');
assert_equal('[redacted]', $redact('ghp_abcdefghijklmnopqrstuvwx'), 'a ghp token is replaced');
assert_equal('[redacted]', $redact('gho_abcdefghijklmnopqrstuvwx'), 'a gho token is replaced');
assert_equal('[redacted]', $redact('github_pat_abcdefghijklmnopqrstuvwx'), 'a github_pat token is replaced');
assert_equal('[redacted]', $redact('AKIAABCDEFGHIJKLMNOP'), 'an AWS access key is replaced');
assert_equal('[redacted]', $redact('xoxb-12345-abcdef'), 'a Slack bot token is replaced');
assert_equal('[redacted]', $redact('xoxa-12345-abcdef'), 'a Slack app token is replaced');
assert_equal('[redacted]', $redact('xoxp-12345-abcdef'), 'a Slack user token is replaced');
assert_equal('[redacted]', $redact('eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijklmnop'), 'a JWT is replaced');

echo "PEM blocks\n";
$pem = "before\n-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----\nafter";
assert_equal("before\n[redacted]\nafter", $redact($pem), 'a PEM private key block is replaced whole');

echo "Environment assignments\n";
assert_equal('DB_PASSWORD=[redacted]', $redact('DB_PASSWORD=supersecret'), 'a *_PASSWORD env value is replaced');
assert_equal('APP_SECRET=[redacted]', $redact('APP_SECRET=abc123'), 'a *_SECRET env value is replaced');
assert_equal('GITHUB_TOKEN=[redacted]', $redact('GITHUB_TOKEN=abc123'), 'a *_TOKEN env value is replaced');
assert_equal('AWS_KEY=[redacted]', $redact('AWS_KEY=abc123'), 'a *_KEY env value is replaced');

echo "Environment names without an underscore before the suffix, PWD and API_KEY\n";
assert_equal('MYSQL_PWD=[redacted]', $redact('MYSQL_PWD=hunter2'), 'a *_PWD env value is replaced');
assert_equal('DBPASSWORD=[redacted]', $redact('DBPASSWORD=hunter2'), 'a PASSWORD suffix without an underscore is replaced');
assert_equal('APPSECRET=[redacted]', $redact('APPSECRET=hunter2'), 'a SECRET suffix without an underscore is replaced');
assert_equal('STRIPETOKEN=[redacted]', $redact('STRIPETOKEN=hunter2'), 'a TOKEN suffix without an underscore is replaced');
assert_equal('DB_PASSWD=[redacted]', $redact('DB_PASSWD=hunter2'), 'a *_PASSWD env value is replaced');
assert_equal('OPENAI_API_KEY=[redacted]', $redact('OPENAI_API_KEY=hunter2'), 'a *_API_KEY env value is replaced');
assert_equal('OPENAIAPIKEY=[redacted]', $redact('OPENAIAPIKEY=hunter2'), 'an APIKEY suffix without an underscore is replaced');
assert_equal('MYSQL_PWD=[redacted] mysql', $redact('MYSQL_PWD=hunter2 mysql'), 'only the value is replaced');
assert_equal('LANG=en_US.UTF-8', $redact('LANG=en_US.UTF-8'), 'an ordinary env assignment is unchanged');
assert_equal('HOSTNAME=devbox', $redact('HOSTNAME=devbox'), 'a name that merely contains a suffix letter run is unchanged');

echo "URL userinfo\n";
assert_equal('https://[redacted]@example.com/path', $redact('https://user:pass@example.com/path'), 'user and password in a URL are replaced');
assert_equal('postgres://[redacted]@db:5432/app', $redact('postgres://app:s3cret@db:5432/app'), 'userinfo in a database URL is replaced');
assert_equal('git+ssh://[redacted]@host/repo.git', $redact('git+ssh://deploy:abc@host/repo.git'), 'a scheme with a plus sign is covered');
assert_equal('https://[redacted]@example.com/', $redact('https://ghp_abcdefghijkl@example.com/'), 'a token-only userinfo is replaced');
assert_equal('https://example.com/path?next=a@b', $redact('https://example.com/path?next=a@b'), 'an @ after the host is not userinfo');
assert_equal('mail me at user@example.com', $redact('mail me at user@example.com'), 'a plain email address is unchanged');
assert_equal('see https://example.com/docs', $redact('see https://example.com/docs'), 'a URL without userinfo is unchanged');

echo "ANSI and unchanged content\n";
assert_equal('plain red text', $redact("\x1b[31mplain red text\x1b[0m"), 'ANSI escape sequences are stripped');
$prose = 'I updated the service and the parser handles it.';
assert_equal($prose, $redact($prose), 'normal prose is unchanged');
$sha = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4';
assert_equal($sha, $redact($sha), 'a 40-hex commit sha is unchanged');
$uuid = '123e4567-e89b-12d3-a456-426614174000';
assert_equal($uuid, $redact($uuid), 'a UUID is unchanged');
$path = '/home/andres/www/personal/sessioneer/tests/file.php';
assert_equal($path, $redact($path), 'a file path is unchanged');
$code = 'function redact(string $text): string { return $text; }';
assert_equal($code, $redact($code), 'ordinary code is unchanged');

echo "Invalid UTF-8\n";
assert_equal('[unreadable]', $redact("bad \xFF bytes"), 'invalid UTF-8 returns [unreadable]');

echo "Fail closed on a regex failure\n";
$pcre_jit = ini_get('pcre.jit');
$pcre_limit = ini_get('pcre.backtrack_limit');
$long_secret = 'password=hunter2hunter2 -----BEGIN PRIVATE KEY-----' . str_repeat('a', 5000);
assert_equal(1, preg_match('//u', $long_secret), 'the crafted input is valid UTF-8');
ini_set('pcre.jit', '0');
ini_set('pcre.backtrack_limit', '100');
$probe = @preg_replace('#-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|\z)#s', 'x', $long_secret);
assert_equal(null, $probe, 'the low backtrack limit makes a redactor pattern fail');
$failed = $redact($long_secret);
ini_set('pcre.jit', (string) $pcre_jit);
ini_set('pcre.backtrack_limit', (string) $pcre_limit);
assert_equal('[redacted]', $failed, 'a failing pattern redacts the whole value');
assert_equal(false, str_contains($failed, 'hunter2'), 'a failing pattern never leaks the secret');
assert_equal($prose, $redact($prose), 'ini settings are restored and normal text is unchanged');

echo "Entries\n";
$entries = [
    ['type' => 'text', 'text' => 'secret: hunter2', 'count' => 3, 'ok' => true, 'none' => null],
    ['nested' => ['content' => 'Bearer abc123', 'items' => ['sk-ant-api03-abcdefghijk', 7]]],
];
$redacted = TranscriptRedactor::redact_entries($entries);
assert_equal('secret: [redacted]', $redacted[0]['text'], 'entry string values are redacted');
assert_equal('text', $redacted[0]['type'], 'entry keys and non-secret strings are kept');
assert_equal(3, $redacted[0]['count'], 'integer values are unchanged');
assert_equal(true, $redacted[0]['ok'], 'boolean values are unchanged');
assert_equal(null, $redacted[0]['none'], 'null values are unchanged');
assert_equal('[redacted]', $redacted[1]['nested']['content'], 'nested strings are redacted');
assert_equal('[redacted]', $redacted[1]['nested']['items'][0], 'strings in nested lists are redacted');
assert_equal(7, $redacted[1]['nested']['items'][1], 'non-strings in nested lists are unchanged');

echo "Review fixes\n";
assert_equal('{"token": [redacted]}', $redact('{"token": "x"}'), 'a quoted JSON key still has its value replaced');
assert_equal('{"api_key":[redacted]}', $redact('{"api_key":"abc"}'), 'a compact JSON key is replaced');
assert_equal('run --password [redacted] now', $redact('run --password hunter2 now'), 'a --password flag value is replaced');
assert_equal('x --token=[redacted]', $redact('x --token=abc'), 'a --token= flag value is replaced');
assert_equal('[redacted]', $redact("-----BEGIN RSA PRIVATE KEY-----\nMIIabc"), 'a PEM block with no END marker is redacted to the end');
$entries = TranscriptRedactor::redact_entries(['password' => 'hunter2', 'db_key' => 'k', 'name' => 'ok', 'nested' => ['Authorization' => 'x', 'count' => 3]]);
assert_equal('[redacted]', $entries['password'], 'a value under a secret array key is replaced');
assert_equal('[redacted]', $entries['db_key'], 'including a *_key array key');
assert_equal('ok', $entries['name'], 'other values are kept');
assert_equal('[redacted]', $entries['nested']['Authorization'], 'nested secret keys are replaced');
assert_equal(3, $entries['nested']['count'], 'and other nested values are kept');

// Security review M2: a key that names a token redacts a string value only; a counter such as context_tokens is a
// number and must come through, or every token count in an MCP reply turns into [redacted].
echo "Token-named keys: only strings are redacted\n";
$entries = TranscriptRedactor::redact_entries([
    'facts' => ['context_tokens' => 123456, 'idle_seconds' => 12],
    'tokens_input' => 42,
    'tokens_output' => 0,
    'token_ratio' => 0.75,
    'max_tokens' => -1,
    'token_seen' => true,
    'token_missing' => false,
    'api_token' => 'abc123',
    'access_token' => 'xyz789',
    'session_token' => '123456',
    'nested' => ['refresh_token' => 'r-value', 'tokens_cached' => 7],
]);
assert_equal(123456, $entries['facts']['context_tokens'], 'M2: an int under context_tokens is kept as the int');
assert_equal(12, $entries['facts']['idle_seconds'], 'M2: its sibling is kept');
assert_equal(42, $entries['tokens_input'], 'M2: an int under tokens_input is kept');
assert_equal(0, $entries['tokens_output'], 'M2: a zero under tokens_output is kept');
assert_equal(0.75, $entries['token_ratio'], 'M2: a float under a token-named key is kept');
assert_equal(-1, $entries['max_tokens'], 'M2: a negative int under a token-named key is kept');
assert_equal(true, $entries['token_seen'], 'M2: true under a token-named key is kept');
assert_equal(false, $entries['token_missing'], 'M2: false under a token-named key is kept');
assert_equal(7, $entries['nested']['tokens_cached'], 'M2: a nested int under a token-named key is kept');
assert_equal('[redacted]', $entries['api_token'], 'M2: a string under api_token is still redacted');
assert_equal('[redacted]', $entries['access_token'], 'M2: a string under access_token is still redacted');
assert_equal('[redacted]', $entries['session_token'], 'M2: a numeric-looking string under a token key is still redacted (strings are never exempt)');
assert_equal('[redacted]', $entries['nested']['refresh_token'], 'M2: a nested string under refresh_token is still redacted');

test_exit();
