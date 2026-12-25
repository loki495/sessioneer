<?php

declare(strict_types=1);

/**
 * HostAgent\Services\TextScrubber::scrub(string $text, int $max): string, the redaction shared by QuickPromptService and
 * the end-state webhook. Intent notes per group:
 *  - each redaction rule removes its secret (a filesystem path, `token=...` style pairs, an email, a 24+ character token)
 *    without asserting the placeholder wording;
 *  - control characters and ANSI escapes are neutralised, whitespace collapses, the result is trimmed;
 *  - the cut: never longer than $max characters, multibyte text is not split, invalid UTF-8 gives '';
 *  - env-style keys (`DB_PASSWORD=`, `GITHUB_TOKEN:`), `password is <value>` and AWS access key ids are redacted, while
 *    `tokens used 500` and `secretary` are not;
 *  - URL userinfo is redacted, including passwords containing `@` or `/`; a key name containing a keyword anywhere
 *    (`accessToken=`, `tokenString=`, `authTokens=`, `clientSecret:`, `PGPASSWORD=`, `myApiKey=`) loses its value, as do
 *    `api key: x` and `api_key is x`; the spaced `api key` needs `=` or `:` (`api key is x` and `Invalid API key` are kept);
 *  - a value is redacted behind an auth scheme (`authToken: Basic ...`), in escaped JSON (`{\"password\": ...}`), after
 *    an arrow (`'password' => '...'`, `$cfg['api_key'] => "..."`), and a non-token key loses a numeric value;
 *  - a token count is not a key (`input_tokens: 1234`, `maxOutputTokens: 8192`); without `=` or `:` a keyword inside a
 *    word is left alone (`tokens used 500`);
 *  - a complete quoted value wins over an auth-scheme word: `password: "Bearer abc def"` (also single quotes, escaped
 *    JSON, a compound key, and the dedicated authorization rule) loses every word and the text after the quote stays;
 *  - URL userinfo has no length cap (300+ character punctuation passwords, passwords with `/` and `@`, username-only
 *    tokens) and an `@` inside the username (`bob@corp.com:s3cret@db`) is swallowed too; a URL with an email in its
 *    query may be redacted (fail closed, not asserted); `https://example.com:8080/path` is left alone;
 *  - a scheme word before a quoted value (`password: Bearer "abc def"`) loses the whole value; a URL glued to `-`, `.`,
 *    `+` or a digit is still found; userinfo with a quote or angle character is redacted; the no-path variants of the
 *    userinfo cases keep the host (`@db`), proving the URL rule and not the path rule did the work;
 *  - a key value later in the same run as a URL with a port (`{"url":"https://db:5432/app","password":"p@ssw0rd"}`,
 *    `?password=p@ss`, `?token=t@k3n`) is redacted, and `https://token:abc@h` still is with keys running first;
 *  - a keyword inside URL userinfo (`bob:hunter2-token@db`, `k3y.token@db`) does not leave the part before it visible;
 *  - an escaped quote does not end a quoted value (`password: "ab\"c def" end`, the single-quoted `\'` form, and a
 *    value inside a JSON-escaped string): every part of the value is gone and the text after the closing quote stays
 *    (not asserted for the JSON-escaped string, where over-redaction to the end of the string or line is accepted);
 *  - an unclosed quote (`password: "abc def`, `password: 'abc def`) loses the rest of its line, the next line stays;
 *  - a quoted value that closes on a later line is redacted through its closing quote (`password: "abc\ndef" tail`,
 *    single quotes, an escaped quote before the newline) and the text after the close stays;
 *  - a JSON-escaped quoted value holding a real newline (`{"m":"password: \"ab cd<LF>SECRET2 more\" end"}`, the bare
 *    `msg password: \"...` form) loses every part and keeps `end`, like the plain `"..."` form; with several newlines,
 *    CRLF, `\'`, `token`/`api_key`/`secret` keys or an escaped JSON key the parts are gone (over-redaction accepted);
 *    `note: \"ab<LF>cd\" end` keeps `end`; 300 KB of the leak shape scrubs in under a second;
 *  - an unclosed `\"` value never closes on a later line's opening `\"` (a second key's value, quoted speech two lines
 *    on, `\"x` glued to text), bare and JSON-wrapped: both values are gone (over-redaction accepted). Not required: an
 *    opening `\"` followed by a space on the next line, and consecutive unclosed plain `"` values;
 *  - a value closing on a later line with a word character right after the close (`\"docs token: \"SECRET2 more`)
 *    redacts the rest of that line. Not required: a close followed by whitespace or `, ; } ] ) " \`, and a key ending
 *    the closing line with its value on the next line;
 *  - an even number of backslashes before a quote closes the value (`password: "ab\\" end` keeps `end`);
 *  - an unclosed value holding an escaped quote (`password="abc\"def ghi jkl`, raw and escaped JSON, `'it\'s ...`,
 *    `Authorization: Bearer "a\"b c d`) is still redacted to the end of its line, leaving no fragment;
 *  - a key with no separator takes a value only on its own line and never a following `key:` (`use token password:
 *    hunter2`, `the token\npassword: hunter2`), and `password hunter2 ok` / `token is abc ok` lose the value, keep `ok`;
 *  - a long path (`x /a/a/...`, 10K and 200K segments) gives a non-empty result in under a second;
 *  - a no-separator key never leaks a value ending in `=` or `:` or on the next line (`Bearer dGVzdA==`, a quoted curl
 *    header, `password hunter2=`, `token abc=def`, `the token hunter2:`, `password\nhunter2`, `use token api key: x`),
 *    and `token ` before 400 KB of `password` stays under a second;
 *  - a no-separator value glued to a following key (`password hunter2password:`, `secret hunter2token=`,
 *    `password my_secret_value:`, `Bearer SK1Qapi key=x`) is still redacted;
 *  - a no-separator value with `.`, `-`, `=` or `:` inside or a spaced `api key` after it (`Bearer v1.secret=xyz`,
 *    `password ab.cd-token-==`, `Bearer SK1Qtokens-:SK2Q`, `token my_api key: x`) is still redacted, and `token ` before
 *    300 KB of `a-` then `api key` stays under a second;
 *  - 200-400 KB runs of key-name characters (`token_`, `a_token_`, `password_x_`) give a non-empty result in under a
 *    second (a PCRE failure would give '');
 *  - a raw `/` in a colon-form URL username (`https://us/er:pw@db end`) does not leave the password visible;
 *  - 200-400 KB inputs, including adversarial repeats (`a://a`, `token=`, `\"`, `=> `, `a://b@`, `x://bob@corp:`,
 *    `password: "Bearer `, escaped and unclosed quotes, `a://u/s:p`), scrub in under a second (linear time);
 *  - harmless text passes through unchanged;
 *  - QuickPromptService still scrubs to 240 (one reflection check lives here).
 * Assumption: a cut text may end with an ellipsis, so only the length bound is asserted.
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

use HostAgent\Services\TextScrubber;

inbox_group('redaction rules', static function (): void {
    $cases = [
        'absolute path' => ['Failed to read /home/andres/www/app/.env now', '/home/andres'],
        'two-segment path' => ['see /etc/passwd please', '/etc/passwd'],
        'home path' => ['open ~/projects/secret/file', 'projects/secret'],
        'token pair' => ['call failed token=abc123def456 retrying', 'abc123def456'],
        'password colon' => ['password: hunter2hunter2 was wrong', 'hunter2hunter2'],
        'api key' => ['api_key=sk_live_value_here failed', 'sk_live_value_here'],
        'bearer' => ['Bearer eyJhbGciOi.payload.sig rejected', 'eyJhbGciOi'],
        'email' => ['sent by jane.doe+x@example.co.uk yesterday', 'jane.doe'],
        '30 char token' => ['id ABCDEFGHIJKLMNOPQRSTUVWXYZ0123 end', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123'],
        'env style assignment' => ['DB_PASSWORD=hunter2 was rejected', 'hunter2'],
        'password is' => ['the password is hunter2 ok', 'hunter2'],
        'env style colon' => ['GITHUB_TOKEN: abc123 was rejected', 'abc123'],
        'aws access key id' => ['key AKIAIOSFODNN7EXAMPLE leaked', 'AKIAIOSFODNN7EXAMPLE'],
        'authorization bearer' => ['Authorization: Bearer xyz123 rejected', 'xyz123'],
        'authorization basic' => ['Authorization: Basic dXNlcjpwYXNz rejected', 'dXNlcjpwYXNz'],
        'json authorization' => ['sent {"authorization": "Bearer xyz123"} rejected', 'xyz123'],
        'json password with space' => ['sent {"password": "hunter 2"} rejected', 'hunter'],
        'json password tail' => ['sent {"password": "hunter 2"} rejected', '2"'],
        'quoted password with space' => ["login password='a b' rejected", 'a b'],
        '24 char token' => ['id abcdefghijklmnopqrstuvwx end', 'abcdefghijklmnopqrstuvwx'],
    ];

    foreach ($cases as $label => [$input, $secret]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, $secret), "{$label}: the secret is gone from '{$out}'");
        assert_true($out !== '', "{$label}: the rest of the text remains");
    }

    assert_true(str_contains(TextScrubber::scrub('token=abc123 failed again', 300), 'failed again'), 'text after a redacted pair stays');
    assert_true(str_contains(TextScrubber::scrub('tokens used 500', 300), 'tokens'), 'a keyword inside a plain word is not a secret key');
    assert_equal('secretary', TextScrubber::scrub('secretary', 300), 'secretary is unchanged');
    assert_equal('Safe to archive this session.', TextScrubber::scrub('Safe to archive this session.', 300), 'harmless text is unchanged');
    assert_equal('Waiting on Andres: pick a name', TextScrubber::scrub('Waiting on Andres: pick a name', 300), 'a waiting status line is unchanged');
    assert_true(str_contains(TextScrubber::scrub('a 23 chars word abcdefghijklmnopqrstuvw end', 300), 'abcdefghijklmnopqrstuvw'), 'a 23 character word is not a token');
    assert_equal('tokens used 500', TextScrubber::scrub('tokens used 500', 300), 'a keyword inside a plain word without = or : is unchanged');
});

inbox_group('userinfo, compound key names and spaced keys', static function (): void {
    $cases = [
        'url userinfo pair' => ['fetch https://user:pass@example.com/x failed', 'user:pass'],
        'url userinfo password' => ['fetch https://user:pass@example.com/x failed', 'pass@'],
        'postgres userinfo' => ['connect postgres://admin:s3cret@db/x failed', 's3cret'],
        'camelCase key =' => ['sent accessToken=abc123 again', 'abc123'],
        'camelCase key : with quotes' => ['sent clientSecret: "x y" again', 'x y'],
        'run-together key' => ['env PGPASSWORD=hunter2 set', 'hunter2'],
        'camelCase quoted value' => ["cfg myApiKey='a b' set", 'a b'],
        'spaced api key colon' => ['the api key: abc123 failed', 'abc123'],
        'underscored api_key is' => ['the api_key is abc123 failed', 'abc123'],
        'url password with @ (whole)' => ['fetch https://user:p@ss/word@host/x failed', 'p@ss'],
        'url password with / (tail)' => ['fetch https://user:p@ss/word@host/x failed', 'ss/word'],
        'redis empty user, @ in password' => ['connect redis://:a@b@cache:6379 failed', 'a@b'],
        'escaped json password' => ['sent {\"password\": \"hunter2\"} rejected', 'hunter2'],
        'arrow password' => ["cfg 'password' => 'hunter2' set", 'hunter2'],
        'arrow indexed api_key' => ['cfg $cfg[\'api_key\'] => "abc123" set', 'abc123'],
        'auth scheme after authToken' => ['sent authToken: Basic dXNlcjpwYXNz rejected', 'dXNlcjpwYXNz'],
        'auth scheme after proxyAuthorization' => ['sent proxyAuthorization: Basic dXNlcjpwYXNz rejected', 'dXNlcjpwYXNz'],
        'tokenString key' => ['sent tokenString=abc123 again', 'abc123'],
        'authTokens key' => ['sent authTokens=abc123 again', 'abc123'],
        'numeric password' => ['login password: 1234 rejected', '1234'],
    ];

    foreach ($cases as $label => [$input, $secret]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, $secret), "{$label}: the secret is gone from '{$out}'");
        assert_true($out !== '', "{$label}: the rest of the text remains");
    }
});

inbox_group('text that only resembles a secret key is kept', static function (): void {
    assert_true(str_contains(TextScrubber::scrub('the api key is abc123 failed', 300), 'abc123'), 'spaced api key without = or : is kept (accepted trade-off)');
    assert_equal('Your API key is invalid', TextScrubber::scrub('Your API key is invalid', 300), 'an API key message is unchanged');
    $login = TextScrubber::scrub('Invalid API key · Please run /login', 300);
    assert_true(str_contains($login, 'Invalid API key') && str_contains($login, '/login'), 'the login hint keeps its words and command');
    $usage = TextScrubber::scrub('input_tokens: 1234, max_tokens: 4096', 300);
    assert_true(str_contains($usage, '1234') && str_contains($usage, '4096'), 'plural token counters are not keys');
    assert_true(str_contains(TextScrubber::scrub('maxOutputTokens: 8192 exceeded', 300), '8192 exceeded'), 'a camelCase plural token counter is not a key');
});

inbox_group('quoted values win over auth schemes, long userinfo, @ in username', static function (): void {
    $quoted = [
        'double quoted Bearer' => ['password: "Bearer abc def" end', 'end'],
        'single quoted Basic' => ["password: 'Basic abc def' end", 'end'],
        'escaped json Bearer' => ['sent {\"password\": \"Bearer abc def\"} rejected', 'rejected'],
        'compound key Token' => ['clientSecret: "Token abc def" end', 'end'],
        'authorization quoted' => ['authorization: "Bearer abc def" end', 'end'],
        'json authorization quoted' => ['{"authorization": "Bearer abc def"} rejected', 'rejected'],
    ];

    foreach ($quoted as $label => [$input, $tail]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, 'abc'), "{$label}: abc is gone from '{$out}'");
        assert_true(!str_contains($out, 'def'), "{$label}: def is gone from '{$out}'");
        assert_true(!str_contains($out, 'def"'), "{$label}: no stray def\" tail in '{$out}'");
        assert_true(str_contains($out, $tail), "{$label}: the text after the value remains in '{$out}'");
    }

    $unquoted = TextScrubber::scrub('authToken: Basic dXNlcjpwYXNz rejected', 300);
    assert_true(!str_contains($unquoted, 'dXNlcjpwYXNz') && str_contains($unquoted, 'rejected'), 'an unquoted scheme value is still redacted');

    $long = [
        'long punctuation password' => ['https://user:' . str_repeat('p!#$%^&*()=+', 30) . '@host/x failed', 'p!#$'],
        'long password with / and @' => ['https://user:' . str_repeat('ab/c@d', 60) . '@host/x failed', 'ab/c@d'],
        'long password with / and @ (fragment)' => ['https://user:' . str_repeat('ab/c@d', 60) . '@host/x failed', 'c@dab'],
        'long username-only token' => ['https://' . str_repeat('t.k-', 80) . '@host/x failed', 't.k-t.k-'],
        '@ in username with password' => ['postgres://bob@corp.com:s3cret@db/x failed', 's3cret'],
        '@ in username (host part)' => ['postgres://bob@corp.com:s3cret@db/x failed', 'corp.com'],
        '@ in username without password' => ['https://bob@corp.com@host/x failed', 'corp.com'],
    ];

    foreach ($long as $label => [$input, $secret]) {
        $out = TextScrubber::scrub($input, 1000);
        assert_true(!str_contains($out, $secret), "{$label}: the secret is gone from '{$out}'");
        assert_true(str_contains($out, 'failed'), "{$label}: the text after the URL remains in '{$out}'");
    }

    $port = TextScrubber::scrub('https://example.com:8080/path ok', 300);
    assert_true(str_contains($port, 'example.com:8080') && str_contains($port, 'ok'), "a URL with a port and no userinfo is kept: '{$port}'");
});

inbox_group('scheme before quote, glued URLs, quote characters in userinfo, no-path userinfo', static function (): void {
    foreach (['password: Bearer "abc def" end', "token: Basic 'abc def' end", 'Authorization: Bearer "abc def" end'] as $input) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, 'abc') && !str_contains($out, 'def'), "scheme then quoted value is gone from '{$out}'");
        assert_true(str_contains($out, 'end'), "the tail remains in '{$out}'");
    }

    $glued = [
        ['see -https://user:s3cret@db end', 's3cret'],
        ['see ...postgres://u:s3cret@db end', 's3cret'],
        ['see .https://tok3n@db end', 'tok3n'],
        ['see 1https://user:s3cret@db end', 's3cret'],
        ["postgres://u:pa'ss@db end", "pa'ss"],
        ['postgres://u:p>ss@db end', 'p>ss'],
        ['https://tok"en@db end', 'tok"en'],
    ];

    foreach ($glued as [$input, $secret]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, $secret), "'{$input}': the secret is gone from '{$out}'");
        assert_true(str_contains($out, 'end'), "'{$input}': the tail remains in '{$out}'");
    }

    $noPath = [
        ['postgres://bob@corp.com:s3cret@db failed', ['s3cret', 'corp.com'], '@db'],
        ['https://bob@corp.com@host failed', ['corp.com'], '@host'],
        ['https://user:' . str_repeat('ab/c@d', 60) . '@host failed', ['ab/c@d', 'c@dab'], '@host'],
        ['https://' . str_repeat('t.k-', 80) . '@host failed', ['t.k-t.k-'], '@host'],
    ];

    foreach ($noPath as [$input, $secrets, $host]) {
        $out = TextScrubber::scrub($input, 1000);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "no path: '{$secret}' is gone from '{$out}'");
        }

        assert_true(str_contains($out, $host) && str_contains($out, 'failed'), "no path: the host {$host} and the tail remain in '{$out}'");
    }
});

inbox_group('key values after a URL with a port, key-first ordering', static function (): void {
    $cases = [
        ['{"url":"https://db:5432/app","password":"p@ssw0rd"}', ['ssw0rd', 'p@ss'], null],
        ['https://db:5432/app?password=p@ss end', ['@ss', 'p@ss'], 'end'],
        ['x https://db:5432/a?token=t@k3n&y=1 end', ['k3n'], 'end'],
        ['https://token:abc@h ok', ['abc'], 'ok'],
        ['https://user:password@host ok', ['password@host'], 'ok'],
    ];

    foreach ($cases as [$input, $gone, $tail]) {
        $out = TextScrubber::scrub($input, 300);

        foreach ($gone as $secret) {
            assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        }

        if ($tail !== null) {
            assert_true(str_contains($out, $tail), "'{$input}': '{$tail}' remains in '{$out}'");
        }
    }
});

inbox_group('keyword inside URL userinfo', static function (): void {
    $cases = [
        ['https://bob:hunter2-token@db end', 'hunter2'],
        ['https://bob:hunter2.secret@db end', 'hunter2'],
        ['postgres://bob:pa$$.password@db end', 'pa$$'],
        ['https://hunter2-bearer:x@db end', 'hunter2'],
        ['https://k3y.token@db end', 'k3y'],
        ['https://s3cretuser:x_token@db end', 's3cretuser'],
    ];

    foreach ($cases as [$input, $secret]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        assert_true(str_contains($out, 'end'), "'{$input}': the tail remains in '{$out}'");
    }
});

inbox_group('an escaped quote does not end a quoted value', static function (): void {
    $closed = [
        'double quoted \\"' => ['password: "ab\"c def" end', 'end'],
        "single quoted \\'" => ["password: 'ab\\'c def' end", 'end'],
        'key = with \\"' => ['token="ab\"c def" end', 'end'],
        'compound key with \\"' => ['clientSecret: "ab\"c def" end', 'end'],
        'json value with \\"' => ['sent {"password": "ab\"c def"} rejected', 'rejected'],
    ];

    foreach ($closed as $label => [$input, $tail]) {
        $out = TextScrubber::scrub($input, 300);

        foreach (['ab', 'c def', 'def'] as $secret) {
            assert_true(!str_contains($out, $secret), "{$label}: '{$secret}' is gone from '{$out}'");
        }

        assert_true(str_contains($out, $tail), "{$label}: the text after the closing quote remains in '{$out}'");
        assert_true(mb_strlen($out) <= 300, "{$label}: within the bound");
    }

    $json = json_encode(['m' => 'password: "ab\"c def" end'], JSON_THROW_ON_ERROR);
    assert_equal('{"m":"password: \"ab\\\\\"c def\" end"}', $json, 'the JSON-escaped input is the contract shape');
    $out = TextScrubber::scrub($json, 300);

    foreach (['ab', 'c def', 'def'] as $secret) {
        assert_true(!str_contains($out, $secret), "json-escaped string: '{$secret}' is gone from '{$out}'");
    }

    assert_true($out !== '', "json-escaped string: the result is not empty");
});

inbox_group('an unclosed quote redacts to the end of its line', static function (): void {
    foreach (['password: "abc def', "password: 'abc def", 'password: "abc def ghi', "password: 'abc def ghi"] as $input) {
        $out = TextScrubber::scrub($input, 300);

        foreach (['abc', 'def', 'ghi'] as $secret) {
            assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        }
    }

    foreach (['"', "'"] as $quote) {
        $out = TextScrubber::scrub("login password: {$quote}abc def\nnext line ok", 300);
        assert_true(!str_contains($out, 'abc') && !str_contains($out, 'def'), "unclosed {$quote} then a newline: the value is gone from '{$out}'");
        assert_true(str_contains($out, 'next line ok'), "unclosed {$quote} then a newline: the next line remains in '{$out}'");
        assert_true(str_contains($out, 'login'), "unclosed {$quote} then a newline: the text before the key remains in '{$out}'");
    }

    $two = TextScrubber::scrub("password: \"abc\ntoken: 'def\nstill here", 300);
    assert_true(!str_contains($two, 'abc') && !str_contains($two, 'def'), "two unclosed values on two lines are both gone from '{$two}'");
    assert_true(str_contains($two, 'still here'), "the third line remains in '{$two}'");
});

inbox_group('a quoted value closing on a later line, even backslashes before a quote', static function (): void {
    $spanning = [
        'double quoted across a newline' => ["password: \"abc\ndef\" tail", ['abc', 'def']],
        'single quoted across a newline' => ["password: 'abc\ndef' tail", ['abc', 'def']],
        'escaped quote before the newline' => ["password: \"ab\\\"c\ndef\" tail", ['ab', 'c def', 'def']],
        'escaped single quote before the newline' => ["password: 'ab\\'c\ndef' tail", ['ab', 'c def', 'def']],
    ];

    foreach ($spanning as $label => [$input, $secrets]) {
        $out = TextScrubber::scrub($input, 300);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "{$label}: '{$secret}' is gone from '{$out}'");
        }

        assert_true(str_contains($out, 'tail'), "{$label}: the text after the closing quote remains in '{$out}'");
    }

    $even = [
        'two backslashes' => ['password: "ab\\\\" end', 'end'],
        'four backslashes' => ['password: "ab\\\\\\\\" end', 'end'],
        'two backslashes, single quotes' => ["password: 'ab\\\\' end", 'end'],
        'escaped then even' => ['token="a\\"b\\\\" end', 'end'],
    ];

    foreach ($even as $label => [$input, $tail]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, 'ab') && !str_contains($out, 'a"b'), "{$label}: the value is gone from '{$out}' (input {$input})");
        assert_true(str_contains($out, $tail), "{$label}: the text after the closing quote remains in '{$out}' (input {$input})");
    }
});

inbox_group('a JSON-escaped quoted value holding a real newline is redacted whole', static function (): void {
    $secrets = ['ab', 'cd', 'SECRET2', 'more'];
    $keepEnd = [
        'json-wrapped \\" across a newline' => "{\"m\":\"password: \\\"ab cd\nSECRET2 more\\\" end\"}",
        'bare \\" across a newline' => "msg password: \\\"ab cd\nSECRET2 more\\\" end",
        'plain " across a newline' => "password: \"ab cd\nSECRET2 more\" end",
    ];

    foreach ($keepEnd as $label => $input) {
        $out = TextScrubber::scrub($input, 2000);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "{$label}: '{$secret}' is gone from '{$out}'");
        }

        assert_true($out !== '', "{$label}: the result is not empty");
        assert_true(mb_strlen($out) <= 2000, "{$label}: within the bound");
        assert_true(str_contains($out, 'end'), "{$label}: the text after the closing quote remains in '{$out}'");
    }

    $failClosed = [
        'several newlines' => "{\"m\":\"password: \\\"ab\ncd\nSECRET2\nmore\\\" end\"}",
        'CRLF inside' => "{\"m\":\"password: \\\"ab cd\r\nSECRET2 more\\\" end\"}",
        'bare CRLF inside' => "msg password: \\\"ab cd\r\nSECRET2 more\\\" end",
        "single-quoted \\'" => "msg password: \\'ab cd\nSECRET2 more\\' end",
        "json-wrapped single-quoted \\'" => "{\"m\":\"password: \\'ab cd\nSECRET2 more\\' end\"}",
        'token key' => "{\"m\":\"token: \\\"ab cd\nSECRET2 more\\\" end\"}",
        'api_key = key' => "{\"m\":\"api_key=\\\"ab cd\nSECRET2 more\\\" end\"}",
        'secret key' => "msg secret: \\\"ab cd\nSECRET2 more\\\" end",
        'escaped json key' => "{\\\"password\\\": \\\"ab cd\nSECRET2 more\\\"} end",
    ];

    foreach ($failClosed as $label => $input) {
        $out = TextScrubber::scrub($input, 2000);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "{$label}: '{$secret}' is gone from '{$out}'");
        }

        assert_true($out !== '', "{$label}: the result is not empty");
        assert_true(mb_strlen($out) <= 2000, "{$label}: within the bound");
    }

    foreach (["{\"m\":\"note: \\\"ab\ncd\\\" end\"}", "note: \\\"ab\ncd\\\" end", "{\"m\":\"note: \\\"ab\r\ncd\\\" end\"}"] as $input) {
        $out = TextScrubber::scrub($input, 2000);
        assert_true(str_contains($out, 'note') && str_contains($out, 'end'), "a non-secret key keeps its text: '{$out}'");
    }

    foreach (['json-wrapped' => "{\"m\":\"password: \\\"ab cd\nSECRET2 more\\\" end\"} ", 'bare' => "msg password: \\\"ab cd\nSECRET2 more\\\" end\n"] as $label => $unit) {
        $input = str_repeat($unit, intdiv(300 * 1024, strlen($unit)));
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "300 KB of the {$label} leak shape scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '' && mb_strlen($out) <= 2000, "300 KB of the {$label} leak shape is not empty and within the bound");
        assert_true(!str_contains($out, 'SECRET2'), "300 KB of the {$label} leak shape: 'SECRET2' is gone");
    }
});

inbox_group('an unclosed escaped value never closes on the next value\'s opening \\"', static function (): void {
    $cases = [
        'two password keys' => ["password: \\\"hunter2\npassword: \\\"SECRET2 more", ['hunter2', 'SECRET2', 'more']],
        'token then api_key' => ["token=\\\"abc\napi_key=\\\"SECRET2 more", ['abc', 'SECRET2', 'more']],
        'two Bearer headers' => ["Authorization: Bearer \\\"abc\nAuthorization: Bearer \\\"SECRET2 x", ['abc', 'SECRET2']],
        'quoted speech two lines later' => ["password: \\\"hunter2\nsome harmless note\nhe said \\\"SECRET2 hi\\\" ok", ['hunter2', 'SECRET2']],
        'escaped quote glued to text' => ["password: \\\"ab\nSECRET2\\\"x end", ['ab', 'SECRET2']],
    ];

    foreach ($cases as $label => [$input, $secrets]) {
        foreach (['bare' => $input, 'json-wrapped' => '{"m":"' . $input . '"}'] as $shape => $text) {
            $out = TextScrubber::scrub($text, 2000);

            foreach ($secrets as $secret) {
                assert_true(!str_contains($out, $secret), "{$label} ({$shape}): '{$secret}' is gone from '{$out}'");
            }

            assert_true($out !== '', "{$label} ({$shape}): the result is not empty");
            assert_true(mb_strlen($out) <= 2000, "{$label} ({$shape}): within the bound");
        }
    }
});

inbox_group('a later-line close followed by a word character redacts the rest of that line', static function (): void {
    $cases = [
        'token key after the close' => "password: \\\"hunter2\nsee \\\"docs token: \\\"SECRET2 more",
        'plain quoted key after the close' => "password: \\\"hunter2\nsee \\\"docs and password: \"SECRET2 more\" ok",
        'json-wrapped token key after the close' => "{\"m\":\"password: \\\"hunter2\nsee \\\"docs token: \\\"SECRET2 more\"}",
    ];

    foreach ($cases as $label => $input) {
        $out = TextScrubber::scrub($input, 2000);

        foreach (['hunter2', 'SECRET2', 'more'] as $secret) {
            assert_true(!str_contains($out, $secret), "{$label}: '{$secret}' is gone from '{$out}'");
        }

        assert_true($out !== '', "{$label}: the result is not empty");
        assert_true(mb_strlen($out) <= 2000, "{$label}: within the bound");
    }
});

inbox_group('an unclosed value with an escaped quote is redacted to the end of its line', static function (): void {
    $cases = [
        ['password="abc\"def ghi jkl', ['abc', 'def', 'ghi', 'jkl']],
        ['{"password":"ab\"cd efgh ijkl', ['cd', 'efgh', 'ijkl']],
        ['{\"password\":\"ab\\\\\"cd efgh ijkl', ['cd', 'efgh', 'ijkl']],
        ["password='it\\'s hunter2 more", ['hunter2', 'more']],
        ['Authorization: Bearer "a\"b c d', ['b c d', 'c d']],
    ];

    foreach ($cases as [$input, $fragments]) {
        $out = TextScrubber::scrub($input, 300);

        foreach ($fragments as $fragment) {
            assert_true(!str_contains($out, $fragment), "'{$input}': '{$fragment}' is gone from '{$out}'");
        }

        assert_true($out !== '', "'{$input}': the result is not empty");
    }
});

inbox_group('a key without a separator stays on its line and never takes a following key', static function (): void {
    foreach (['use token password: hunter2', "the token\npassword: hunter2", "MY_TOKEN_\napi key: hunter2"] as $input) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, 'hunter2'), "'{$input}': 'hunter2' is gone from '{$out}'");
    }

    foreach ([['password hunter2 ok', 'hunter2'], ['token is abc ok', 'abc']] as [$input, $secret]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        assert_true(str_contains($out, 'ok'), "'{$input}': 'ok' remains in '{$out}'");
    }
});

inbox_group('a no-separator key never leaks its value', static function (): void {
    $cases = [
        ['Bearer dGVzdA==', ['dGVzdA'], null],
        ['curl -H "x: Bearer dXNlcjpwYXNzd29yZA=="', ['dXNlcjpwYXNzd29yZA'], null],
        ['password hunter2=', ['hunter2'], null],
        ['token abc=def', ['abc', 'def'], null],
        ['the token hunter2:', ['hunter2'], 'the'],
        ["password\nhunter2", ['hunter2'], null],
        ['use token api key: hunter2', ['hunter2'], null],
        ['password hunter2password:', ['hunter2'], null],
        ['secret hunter2token=', ['hunter2'], null],
        ['password my_secret_value:', ['my_secret_value'], null],
        ['Bearer SK1Qapi key=x', ['SK1Qapi'], null],
        ['Bearer v1.secret=xyz', ['v1', 'xyz'], null],
        ['password ab.cd-token-==', ['ab.cd'], null],
        ['Bearer SK1Qtokens-:SK2Q', ['SK1Q', 'SK2Q'], null],
        ['token my_api key: VALUE1', ['VALUE1'], null],
        ['bearer x-api key: VALUE2', ['VALUE2'], null],
        ['token-api key: VALUE3', ['VALUE3'], null],
    ];

    foreach ($cases as [$input, $secrets, $kept]) {
        $out = TextScrubber::scrub($input, 300);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        }

        if ($kept !== null) {
            assert_true(str_contains($out, $kept), "'{$input}': '{$kept}' remains in '{$out}'");
        }
    }

    $start = microtime(true);
    $out = TextScrubber::scrub('token ' . str_repeat('password', 50000), 300);
    $elapsed = microtime(true) - $start;
    assert_true($elapsed < 1.0, "'token ' then 400 KB of 'password' scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
    assert_true(mb_strlen($out) <= 300, "'token ' then 400 KB of 'password' stays within the bound");

    $start = microtime(true);
    $out = TextScrubber::scrub('token ' . str_repeat('a-', 150000) . 'api key', 300);
    $elapsed = microtime(true) - $start;
    assert_true($elapsed < 1.0, "'token ' then 300 KB of 'a-' then 'api key' scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
    assert_true(mb_strlen($out) <= 300, "'token ' then 300 KB of 'a-' then 'api key' stays within the bound");
});

inbox_group('a long path does not empty the output', static function (): void {
    foreach (['10K segments' => 'x ' . str_repeat('/a', 10000), '200K segments' => 'x ' . str_repeat('/a', 200 * 1024)] as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 300);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "long path, {$label}: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "long path, {$label}: the result is not empty");
        assert_true(mb_strlen($out) <= 300, "long path, {$label}: within the bound");
    }
});

inbox_group('long key names stay fast and do not fail', static function (): void {
    $inputs = [
        "'token_' x 68K then =" => str_repeat('token_', 68 * 1024) . '=',
        "'token_' x 68K then : x" => str_repeat('token_', 68 * 1024) . ': x',
        "'token_' x 50K, no separator" => str_repeat('token_', 50 * 1024),
        "'a_token_' x 40K then =" => str_repeat('a_token_', 40 * 1024) . '=',
        "'a_token_' x 40K then = x" => str_repeat('a_token_', 40 * 1024) . '= x',
        "'password_x_' x 30K then =" => str_repeat('password_x_', 30 * 1024) . '=',
        "'password_x_' x 30K then : \"x\"" => str_repeat('password_x_', 30 * 1024) . ': "x"',
    ];

    foreach ($inputs as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 300);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "{$label}: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "{$label}: the result is not empty (no PCRE failure)");
        assert_true(mb_strlen($out) <= 300, "{$label}: within the bound");
    }
});

inbox_group('a raw / in a colon-form URL username', static function (): void {
    $cases = [
        ['https://us/er:pw@db end', 'pw', 'end'],
        ['postgres://a/b:s3cret@db failed', 's3cret', 'failed'],
        ['see postgres://a/b/c:s3cret@db/x failed', 's3cret', 'failed'],
    ];

    foreach ($cases as [$input, $secret, $tail]) {
        $out = TextScrubber::scrub($input, 300);
        assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        assert_true(str_contains($out, $tail), "'{$input}': '{$tail}' remains in '{$out}'");
    }
});

inbox_group('large input stays fast', static function (): void {
    $inputs = [
        'a' => str_repeat('a', 200 * 1024),
        'token' => str_repeat('token', 40 * 1024),
        'a://a' => str_repeat('a://a', 40 * 1024),
        'a://a:' => str_repeat('a://a:', 35 * 1024),
        'token=' => str_repeat('token=', 35 * 1024),
        'escaped quote' => str_repeat('\\"', 100 * 1024),
        'arrow' => str_repeat('=> ', 70 * 1024),
        '400 KB a then colon' => str_repeat('a', 400 * 1024) . ':',
        'a://b@' => str_repeat('a://b@', 60 * 1024),
        'x://bob@corp:' => str_repeat('x://bob@corp:', 30 * 1024),
        'a://' => str_repeat('a://', 100 * 1024),
        'a:// then @' => 'a://' . str_repeat('@', 400 * 1024),
        'a://u: then p@' => 'a://u:' . str_repeat('p@', 200 * 1024),
        'password: "Bearer ' => str_repeat('password: "Bearer ', 20 * 1024),
        "password: '" => str_repeat("password: '", 35 * 1024),
        '-https://u:p' => str_repeat('-https://u:p', 30 * 1024),
        'a://u:p-token' => str_repeat('a://u:p-token', 30 * 1024),
        "a://u:p'" => str_repeat("a://u:p'", 40 * 1024),
        'password: "a\\"' => str_repeat('password: "a\"', 30 * 1024),
        "password: 'a\\'" => str_repeat("password: 'a\\'", 30 * 1024),
        'json-escaped password: \\"a\\\\\\"' => str_repeat('password: \"a\\\\\"', 20 * 1024),
        'password: " then backslashes' => 'password: "' . str_repeat('\\', 300 * 1024) . '"',
        'password: " then \\" pairs' => 'password: "' . str_repeat('\\"', 150 * 1024),
        'unclosed password: " then words' => 'password: "' . str_repeat('a ', 150 * 1024),
        'unclosed password: " per line' => str_repeat("password: \"abc def\n", 15 * 1024),
        "unclosed password: ' per line" => str_repeat("password: 'abc def\n", 15 * 1024),
        'a://u/s:p' => str_repeat('a://u/s:p', 40 * 1024),
        'a:// then u/ then :p@db' => 'a://' . str_repeat('u/', 150 * 1024) . ':p@db',
        'a://u/ then :p@' => str_repeat('a://u/:p@', 40 * 1024),
        'password: "\\ then newline' => str_repeat("password: \"\\\n", 25 * 1024),
        "password: 'x\\' y then newline" => str_repeat("password: 'x\\' y\n", 20 * 1024),
        'token="\\"' => str_repeat('token="\\"', 35 * 1024),
    ];

    foreach ($inputs as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 300);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "large '{$label}' scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true(mb_strlen($out) <= 300, "large '{$label}' still respects the bound");
    }
});

inbox_group('control characters, whitespace and trimming', static function (): void {
    assert_equal('a b c', TextScrubber::scrub("a\x00b\x07c", 300), 'control characters become spaces');
    assert_true(!str_contains(TextScrubber::scrub("\x1b[31mred\x1b[0m text", 300), "\x1b"), 'ANSI escapes are removed');
    assert_true(str_contains(TextScrubber::scrub("\x1b[31mred\x1b[0m text", 300), 'red'), 'and the text they wrapped stays');
    assert_equal('one two three', TextScrubber::scrub("  one \n\n two\t\tthree  ", 300), 'whitespace collapses to single spaces and is trimmed');
    assert_equal('', TextScrubber::scrub('', 300), 'empty in, empty out');
    assert_equal('', TextScrubber::scrub("  \n\t ", 300), 'only whitespace gives an empty string');
});

inbox_group('the cut and invalid input', static function (): void {
    $long = str_repeat('word ', 200);

    foreach ([300, 240, 50, 10] as $max) {
        $out = TextScrubber::scrub($long, $max);
        assert_true(mb_strlen($out) <= $max && mb_strlen($out) > 0, "never longer than {$max} characters (got " . mb_strlen($out) . ')');
        assert_true(str_starts_with($out, 'word'), "the cut keeps the start of the text at {$max}");
    }

    $multi = TextScrubber::scrub(str_repeat('é', 500), 100);
    assert_equal(1, preg_match('//u', $multi), 'a multibyte cut is still valid UTF-8');
    assert_true(mb_strlen($multi) <= 100, 'and within the bound');
    assert_equal('', TextScrubber::scrub("bad \xff\xfe bytes", 300), 'invalid UTF-8 gives an empty string');
    assert_equal('exact', TextScrubber::scrub('exact', 5), 'text of exactly $max characters is not cut');
});

inbox_group('QuickPromptService still scrubs to 240', static function (): void {
    $method = (new ReflectionClass(\HostAgent\Services\QuickPromptService::class))->getMethod('scrub');
    $method->setAccessible(true);
    $out = $method->invoke(null, 'failed at /home/andres/x/y token=abcdef123456 ' . str_repeat('long text ', 100));
    assert_true(mb_strlen((string)$out) <= 240 && mb_strlen((string)$out) > 0, 'the result is at most 240 characters');
    assert_true(!str_contains((string)$out, '/home/andres') && !str_contains((string)$out, 'abcdef123456'), 'and redacted');
});

test_exit();
