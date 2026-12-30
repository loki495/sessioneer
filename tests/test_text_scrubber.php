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
 *    on, `\"x` glued to text), bare and JSON-wrapped: both values are gone (over-redaction accepted);
 *  - a value closing on a later line with a word character right after the close (`\"docs token: \"SECRET2 more`)
 *    redacts the rest of that line. Not required: a close followed by whitespace or `, ; } ] ) " \`;
 *  - a later-line quote right after `[=:]\s*` or an auth scheme opens a value and never closes the one before:
 *    consecutive unclosed `password="` lines, an opening `\"` followed by a space, a plain `"` after an escaped one,
 *    `\"\\` before the value, and a key ending the closing line with its value on the next line all lose every value;
 *  - an unquoted value ends before a `,` followed by another keyword key (token, secret, password, passwd, api key,
 *    authorization, bearer) and a separator (`token=abc,password: hunter2`), while a comma not followed by such a key
 *    stays inside the value (`password=a,b,c` loses all three);
 *  - a `-u` / `--user` credential argument in `user:pass` shape loses the whole argument, user name included (`curl -u
 *    bob:hunter2`, `--user=`, quoted); `-u bob` and `-u` flags without that shape (`sort -u`, `ps -u root`) are
 *    byte-identical to the input;
 *  - `api key is` followed by a separator (`API Key is: hunter2`, `api key is = hunter2`) loses the value; `:=` and `:-`
 *    separators lose the whole value (`PASSWORD := hunter2`, `token :- x`, `my_Bearer :-Bearer X`);
 *  - `Authorization: Digest ...` loses the rest of its line (the whole parameter list); a doubled quote inside a quoted
 *    value (`'it''s x'`, `"it""s x"`) is part of the value, while an empty `''` value keeps the text after it;
 *  - a fixed list of prose, paths, URLs and code is byte-identical to the output of the code before these rules;
 *  - 200-400 KB adversarial inputs for the rules above finish in under a second, are not empty and lose the planted
 *    secret;
 *  - a quoted value closing on a later line right after `=`, `:` or `>` (`password="AAAA<LF>BBBB=="<LF>next line`,
 *    base64 padding, single quotes) is a close, not an opening: the value is redacted whole and the text after stays;
 *  - an empty quoted value glued to the secret after a no-separator key (`Bearer secret:""SK1Q`) loses the secret;
 *  - patch regressions (R1-R6 groups): 250-490 KB comma/`,a`/unclosed-quote-line runs give a non-empty result without
 *    the secret in under a second; a doubled quote ending a line, or an unclosed value, never closes on a later line's
 *    key value (`secret is "`, `:=`, `=>`, `api key is: "`); text on a later line before a key is redacted with the
 *    value; a `-u` argument never cuts a quoted key value (`-u bob:"hunter 2"`); a multi-line value closing with a
 *    doubled quote is redacted whole; a comma before an `is`-separated key (`token=abc,password is hunter2`) ends the
 *    value and both lose their secret;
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
 * Accepted limits (no assertions):
 *  - a bare `API Key is hunter2` (no separator after `is`) reads like prose (`the api key is abc123 failed` is kept), so
 *    its value may stay;
 *  - a key in the middle of a later closing line whose own quoted value opens there and closes on a further line
 *    (`password: \"hunter2<LF>see \"docs token: \"abc<LF>SECRET2\" end`) may leave the further line visible;
 *  - a glued `-ubob:pw` credential and time-like `-u 10:30` are not covered; the line after a Digest header is not
 *    asserted either way;
 *  - `https://token@Bearer hunter2` may keep `hunter2`: the no-separator `token` takes `@Bearer` as its value;
 *  - `Bearer SK2Q.api key=x` may keep `SK2Q`: letting a key prefix contain `.` would change every dotted key and make
 *    `token ` before a long `a-` run quadratic;
 *  - `-u` over-redaction of non-credential `x:y` arguments (`-u 1000:1000`, `-u python script.py:12`, `uniq -u a:b`)
 *    is accepted; R7e only requires that `-u` never takes the next line;
 *  - not asserted: `token:="n"SK7Q`, `secret := password hunter2`, `token,SK3Qapikey=` and `token:""token<LF>SK5Q`.
 *  - the authorization rule runs before the key rules and can eat the closing quote of an earlier multi-line value
 *    (`password="abc<LF>hunter2 Authorization: Digest response="r""`);
 *  - a `-u user:pass` inside a quoted string redacts the rest of the line (`echo "curl -u bob:pw" and then more prose`);
 *  - with pcre.jit=0, 250 KB of `a""` after an unclosed `password="` may return '' (JIT on is fine);
 *  - text glued after a closed quote with `:=`, `:-` or `is:` separators is not asserted.
 *  - `-u` argument quoting with escaped quotes is only partly covered: `-u "bob:pa\"ss word"` leaves `ss word"`, and
 *    `-u \"bob:hunter2\"` is not redacted.
 *  - a triple-quoted value taken by a strict key strands an earlier loose-key value that relies on a doubled quote:
 *    `mysecret='it''s x token='''abc''' tail` leaves `'s x` (the code before R10 leaked `abc` instead; a plain later
 *    value `token='abc'` leaks the same way in both versions);
 *  - with pcre.jit on, one long word (`x_` repeated) after an open quote or after `password=,` empties the output from
 *    about 200 KB (before R10: about 600 KB), and the doubled-quote pre-pass from about 400 KB (before R10: about 1 MB);
 *    no secret leaks, the result is '' (fails closed);
 *  - text glued directly after a closing triple quote (`token """secret"""SECRET1`) keeps `SECRET1`, like plain quotes;
 *  - a run of 4 or 5 quotes as a value redacts to the end of the text (fails closed);
 *  - a triple-quoted value closes at the next run of 3 or more quotes, even on a later line.
 *  - an escaped quote inside a triple-quoted value keeps the first value open, so a later triple-quoted value leaks:
 *    `token="""a\""" password: """ X """` leaks `X`, and so does `token="""say \"hi\"""" password="""X"""` (the
 *    doubled-quote split counts the escaped quote in an even run);
 *  - `token="""abc\` at the end of the text leaves the trailing backslash;
 *  - after a comma, `token=abc,api key\" is: hunter2` and `token=abc,api key] is: hunter2` keep the second value: the
 *    key rule's lookahead allows only a plain quote after `key` (unchanged from before R12).
 * Patch regressions R7a-R7f: a doubled then escaped quote on the last line keeps the value open; 200-500 KB `,=`/`,a=`/
 * `,a:`/`,ab=`/`,a=b` runs stay non-empty, secret-free and under a second; `-u user:pass` never eats a following key
 * keyword (`secret`, `token`, `api key`, `Digest`) or an earlier value's closing quote; `-u` and a Digest header never
 * reach across a line break. R8: a key ending in a quote followed by `,key=value` (`getenv('X',api_key='hunter2')`) loses
 * the value, with or without a space after the comma.
 * R9: a same-line doubled quote (`msg="login password="abc"" token="SECRET9"`) never hides a later key's quoted value;
 * guards keep `it''s` values hidden and prose after an empty or closed value visible.
 * R10 (follow-up of the R9 patch):
 *  - R10a: a `,<word> is` ends an unquoted value only when <word> is a strict key name (an optional `prefix_`, the
 *    keyword, optional `_suffix` parts: `password`, `MY_SECRET`, `secret_key`, `bearer`, any case) or `api key is`
 *    followed by `=` or `:`. A word that merely contains a keyword (`secretsauce`, `mysecret`, `MySecret`) stays part
 *    of the value, so `password=Hunter,secretsauce is wrong` loses `Hunter` and `secretsauce` and keeps `is wrong`.
 *    With `=`, `:` or `=>` the loose any-word form still ends the value (`token=abc,accessToken: x` loses both);
 *    `password=a,b,c` loses all three; prose such as `the secretary is here` is byte-identical;
 *  - R10b: a triple-quoted value (`password="""abc def""" tail`, `'''`, a line break inside, a `password: ` key) loses
 *    every word and leaves no quote-delimited remainder (`"abc def"""`); the text after the close stays, and a later
 *    key's value is still redacted. Kept in its own group so it can move to the accepted limits if a linear-time
 *    pattern is not feasible;
 *  - R10b guards: doubled and empty quoted values behave as before (`"it""s x"`, `''` then prose, `a""`, a later key
 *    after them), triple-quoted prose with no key is byte-identical, and 250 KB / 1 MB runs of `"""`, `'''`, `a"""`
 *    and `a'''` after `password=` give a non-empty result in under a second;
 *  - R10c: inside an open multi-line value, a later line's word before a quote counts as a key with no separator or
 *    with `is` only under the strict key grammar, so `password="abc<LF>xyzsecret9 " tail` closes at that quote:
 *    `abc` and `xyzsecret9` are gone and `tail` stays (also `xyzsecret`, `xyzsecret is`, single quotes). A strict key
 *    (`my_secret "x"`, `secret is "x"`) and any key with `=`, `:`, `=>`, `:=` or `:-` (`accessToken: "x`) still opens
 *    its own value there, which is still redacted;
 *  - R10d: 200 KB to 1 MB runs of the new shapes (`,x is`, `,password is`, `,mysecret is`, `"""` after a planted
 *    secret, `x secret9 ` lines inside an open quote) are non-empty, lose the planted secret and finish in under 1 s.
 * R11 (review of the R10 patch):
 *  - R11a: an even run of 4 or 6 quotes closing a plain quoted value right before a later key
 *    (`password="a"""" token="SECRET1Z" tail`, single quotes, a space or a tab before the key, key forms `token:`,
 *    `token is`, `Bearer`, `accessToken:`, `api key is:`, `password =>`, first values after `password:`, `secret is`,
 *    `Bearer` or `Authorization:`) loses both the first value and the later key's value;
 *    `x_secret_y is: "SECRET1Z"""" Authorization ""SECRET2Z" ...` loses SECRET1Z and SECRET2Z;
 *  - R11b: an unquoted value glued to a run of 3 to 7 quotes glued to a key (`password=a"""token "SECRET1Z"`,
 *    `api_key: SECRET1Z"""apikey is: "SECRET2Z"`, the multi-line `secret"""token="<LF>SECRET1Z"`) loses every value;
 *  - R11 guards: a triple-quoted value closed by a 4-run, the 2-run split and odd 3- and 5-runs inside a quoted value
 *    still lose the later key's value; prose with a triple or even quote run and no keyword is byte-identical to the
 *    output of the code before R10; 1 MB of `"""" token="` and `a"""token "` is non-empty in under a second.
 * Accepted limit: in `... Authorization ""SECRET2Z" mysecret is: SECRET3Z,SECRET4Z` the last two values are not asserted.
 * R12 (security review of the R10 commit):
 *  - R12a: after a comma, a spaced `api key is` followed by `=` or `:` ends the value even with a key prefix or a quote
 *    after `key` (`token=abc,my_api key is: hunter2 ok`, `token=abc,"api key" is: hunter2 ok`, `db_api key is =`): both
 *    values are gone and `ok` stays; `token=abc,api key is: hunter2` and `token=abc,mysecret is fine` keep their R10
 *    behaviour, and `the api key is abc123 failed` is unchanged;
 *  - R12b: inside an open multi-line value, a later-line `my_api key is: "x` or `db_api key is = "x` (double or single
 *    quotes) opens its own value: the first value and SECRETX are gone and `tail` stays, like `api key is: "x`;
 *  - R12c: a backslash-escaped quote run inside a triple-quoted value (`password="""ab\"""cd SECRETY ef""" tail`, the
 *    `'''` / `\'''` form) does not close it: every word is gone and `tail` stays; a value ending in two backslashes
 *    before the closing run loses its text and keeps `tail`; 1 MB of `"""\`, `a\"""` (and the `'''` forms) after a
 *    planted `password="""` value is non-empty, loses the marker and finishes in under a second.
 * R13 (review of the R12 fix): an open quoted value is not ended at a later line's `api key] is:` or `api key\" is:`,
 * which the key rule does not redact, so `password="abc<LF>api key] is: ""SECRET1""` and
 * `password="abc<LF>my_api key\" is: ""SECRET1""` (and the single-quote forms) lose `abc` and `SECRET1`; a later-line
 * `my_api key is: "SECRET1" tail` still opens its own value and keeps `tail`.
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

/** True when $needle appears in $out as a standalone run, not inside a longer word (so `a` is not found in `[redacted]`). */
function scrub_has_word(string $out, string $needle): bool
{
    return preg_match('/(?<![A-Za-z0-9])' . preg_quote($needle, '/') . '(?![A-Za-z0-9])/', $out) === 1;
}

inbox_group('an unquoted value ends before a comma that starts another key', static function (): void {
    $cases = [
        ['token=abc,password: hunter2', ['abc', 'hunter2']],
        ['token=abc,password=hunter2', ['abc', 'hunter2']],
        ['token=abc,secret: hunter2', ['abc', 'hunter2']],
        ['api_key=abc,token:hunter2 end', ['abc', 'hunter2']],
        ['token=abc, password: hunter2', ['abc', 'hunter2']],
    ];

    foreach ($cases as [$input, $secrets]) {
        $out = TextScrubber::scrub($input, 2000);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "'{$input}': '{$secret}' is gone from '{$out}'");
        }

        assert_true($out !== '', "'{$input}': the result is not empty");
    }

    $whole = TextScrubber::scrub('password=a,b,c', 2000);

    foreach (['a', 'b', 'c'] as $part) {
        assert_true(!scrub_has_word($whole, $part), "'password=a,b,c': '{$part}' is gone from '{$whole}'");
    }

    $plainKey = TextScrubber::scrub('password=alpha1,note=gamma3 end', 2000);
    assert_true(!str_contains($plainKey, 'alpha1') && !str_contains($plainKey, 'gamma3'), "a comma before a non-keyword key stays inside the value: '{$plainKey}'");

    $tail = TextScrubber::scrub('password=alpha1,beta2,gamma3 end', 2000);

    foreach (['alpha1', 'beta2', 'gamma3'] as $part) {
        assert_true(!str_contains($tail, $part), "'password=alpha1,beta2,gamma3 end': '{$part}' is gone from '{$tail}'");
    }

    assert_true(str_contains($tail, 'end'), "'password=alpha1,beta2,gamma3 end': 'end' remains in '{$tail}'");
});

inbox_group('a -u / --user credential argument is redacted', static function (): void {
    $cases = [
        'curl -u bob:hunter2 https://example.com end',
        'curl --user bob:hunter2 https://example.com end',
        'curl --user=bob:hunter2 https://example.com end',
        "curl -u 'bob:hunter2' https://example.com end",
        'curl --user "bob:hunter2" https://example.com end',
    ];

    foreach ($cases as $input) {
        $out = TextScrubber::scrub($input, 2000);
        assert_true(!str_contains($out, 'hunter2'), "'{$input}': 'hunter2' is gone from '{$out}'");
        assert_true(!scrub_has_word($out, 'bob'), "'{$input}': the user name 'bob' is gone too from '{$out}'");
        assert_true(str_contains($out, 'end'), "'{$input}': the text after the argument remains in '{$out}'");
    }

    $kept = [
        'curl -u bob https://example.com' => 'curl -u bob https://example.com',
        'sort -u names.txt | uniq -c' => 'sort -u names.txt | uniq -c',
        'ps -u root -o pid,cmd' => 'ps -u root -o pid,cmd',
        'use -u for unbuffered output' => 'use -u for unbuffered output',
    ];

    foreach ($kept as $input => $expected) {
        assert_equal($expected, TextScrubber::scrub($input, 2000), "'{$input}' is byte-identical");
    }
});

inbox_group('a spaced API key followed by is and a separator loses its value', static function (): void {
    foreach (['API Key is: hunter2', 'api key is: hunter2', 'api key is = hunter2'] as $input) {
        $out = TextScrubber::scrub($input, 2000);
        assert_true(!str_contains($out, 'hunter2'), "'{$input}': 'hunter2' is gone from '{$out}'");
        assert_true($out !== '', "'{$input}': the result is not empty");
    }
});

inbox_group('the := and :- separators lose the whole value', static function (): void {
    $out = TextScrubber::scrub('PASSWORD := hunter2', 2000);
    assert_true(!str_contains($out, 'hunter2'), "'PASSWORD := hunter2': 'hunter2' is gone from '{$out}'");
    assert_true($out !== '', "'PASSWORD := hunter2': the result is not empty");

    $out = TextScrubber::scrub('token :- x', 2000);
    assert_true(!scrub_has_word($out, 'x'), "'token :- x': 'x' is gone from '{$out}'");
    assert_true($out !== '', "'token :- x': the result is not empty");

    $out = TextScrubber::scrub('token :- VALUE9 end', 2000);
    assert_true(!str_contains($out, 'VALUE9'), "'token :- VALUE9 end': 'VALUE9' is gone from '{$out}'");

    $bearer = TextScrubber::scrub('my_Bearer :-Bearer X', 2000);
    assert_true(!scrub_has_word($bearer, 'X'), "'my_Bearer :-Bearer X': 'X' is gone from '{$bearer}'");
    assert_true($bearer !== '', "'my_Bearer :-Bearer X': the result is not empty");
});

inbox_group('a Digest authorization header loses its whole parameter list', static function (): void {
    $input = 'Authorization: Digest username="a", response="abc123def"';
    $out = TextScrubber::scrub($input, 2000);

    foreach (['username', '"a"', 'response', 'abc123def'] as $part) {
        assert_true(!str_contains($out, $part), "'{$input}': '{$part}' is gone from '{$out}'");
    }

    assert_true($out !== '', "'{$input}': the result is not empty");
});

inbox_group('a doubled quote is part of the quoted value', static function (): void {
    foreach (["secret='it''s hunter2'", 'secret="it""s hunter2"'] as $input) {
        $out = TextScrubber::scrub($input, 2000);

        foreach (['it', 's hunter2', 'hunter2'] as $part) {
            assert_true(!scrub_has_word($out, $part), "'{$input}': '{$part}' is gone from '{$out}'");
        }

        assert_true($out !== '', "'{$input}': the result is not empty");
    }

    foreach (["secret='it''s hunter2' end", 'secret="it""s hunter2" end'] as $input) {
        $out = TextScrubber::scrub($input, 2000);
        assert_true(!str_contains($out, 'hunter2'), "'{$input}': 'hunter2' is gone from '{$out}'");
        assert_true(str_contains($out, 'end'), "'{$input}': the text after the closing quote remains in '{$out}'");
    }

    $empty = TextScrubber::scrub("secret='' then text", 2000);
    assert_true(str_contains($empty, 'then text'), "an empty '' value keeps the text after it: '{$empty}'");
});

inbox_group('a later-line quote after a separator opens a value instead of closing one', static function (): void {
    $out = TextScrubber::scrub("password=\"hunter1\npassword=\"hunter2\npassword=\"hunter3", 2000);

    foreach (['hunter1', 'hunter2', 'hunter3'] as $secret) {
        assert_true(!str_contains($out, $secret), "three unclosed password=\" lines: '{$secret}' is gone from '{$out}'");
    }

    assert_true($out !== '', 'three unclosed password=" lines: the result is not empty');

    $shapes = [
        '(a) \\" then a space' => "password: \\\"hunter2\npassword: \\\" SECRET2 more",
        '(b) plain " on both lines' => "password: \"hunter2\npassword: \"SECRET2 more",
        '(c) \\" then \\\\ before the value' => "password: \\\"hunter2\npassword: \\\"\\\\SECRET2 more",
        '(d) key ending the closing line' => "password: \\\"hunter2\nsee \\\"docs and token:\nSECRET2",
        '(d) variant, key right after the close' => "password: \\\"hunter2\nsee \\\"docs token:\nSECRET2 more",
    ];

    foreach ($shapes as $label => $input) {
        $out = TextScrubber::scrub($input, 2000);
        assert_true(!str_contains($out, 'SECRET2'), "{$label}: 'SECRET2' is gone from '{$out}'");
        assert_true(!str_contains($out, 'hunter2'), "{$label}: 'hunter2' is gone from '{$out}'");
        assert_true($out !== '', "{$label}: the result is not empty");
    }
});

inbox_group('a multi-line quoted value whose close follows an equals sign is redacted whole', static function (): void {
    $cases = [
        ["password=\"AAAA\nBBBB==\"\nnext line", ['AAAA', 'BBBB'], 'next line'],
        ["password=\"line1\nQUJDREVGRw==\" tail", ['line1', 'QUJDREVGRw'], 'tail'],
        ["password=\"line1\nQUJDREVGRw==\n\"", ['line1', 'QUJDREVGRw'], null],
        ["password='line1\nQUJDREVGRw=' tail", ['line1', 'QUJDREVGRw'], 'tail'],
        ["password='AAAA\nBBBB=='\nnext line", ['AAAA', 'BBBB'], 'next line'],
        ["token=\"x\nfoo:\" tail", ['foo'], 'tail'],
        ["token=\"x\nHIDDENC:\" tail", ['HIDDENC'], 'tail'],
        ["token=\"x\nHIDDENG>\" tail", ['HIDDENG'], 'tail'],
        ["token='x\nHIDDENC:' tail", ['HIDDENC'], 'tail'],
        ["token='x\nHIDDENG>' tail", ['HIDDENG'], 'tail'],
    ];

    foreach ($cases as [$input, $secrets, $kept]) {
        $out = TextScrubber::scrub($input, 2000);
        $label = json_encode($input);

        foreach ($secrets as $secret) {
            assert_true(!str_contains($out, $secret), "{$label}: '{$secret}' is gone from '{$out}'");
        }

        assert_true($out !== '', "{$label}: the result is not empty");

        if ($kept !== null) {
            assert_true(str_contains($out, $kept), "{$label}: '{$kept}' remains in '{$out}'");
        }
    }
});

inbox_group('an empty quoted value glued to the secret after a no-separator key', static function (): void {
    $out = TextScrubber::scrub('Bearer secret:""SK1Q', 2000);
    assert_true(!str_contains($out, 'SK1Q'), "'Bearer secret:\"\"SK1Q': 'SK1Q' is gone from '{$out}'");
});

inbox_group('unrelated prose, paths, URLs and code keep their earlier output', static function (): void {
    $cases = [
        'Run composer install, then npm ci, then tests.' => 'Run composer install, then npm ci, then tests.',
        'name=foo,size=3,color: red' => 'name=foo,size=3,color: red',
        'x := 5; y := x + 1' => 'x := 5; y := x + 1',
        'echo ${NAME:-default} done' => 'echo ${NAME:-default} done',
        'SELECT \'it\'\'s\' FROM t WHERE a = \'\'' => 'SELECT \'it\'\'s\' FROM t WHERE a = \'\'',
        'sort -u names.txt | uniq -c' => 'sort -u names.txt | uniq -c',
        'ps -u root -o pid,cmd' => 'ps -u root -o pid,cmd',
        'ssh -p 2222 deploy@host' => 'ssh -p 2222 deploy@host',
        'tail -f /var/log/syslog' => 'tail -f [path]',
        'See https://example.com/docs/page?id=3 for details' => 'See https:/[path] for details',
        'Mon 10:30, Tue 11:45' => 'Mon 10:30, Tue 11:45',
        'func(a, b, c) returns 3' => 'func(a, b, c) returns 3',
        'The tokens field lists 3 items, see secretary notes.' => 'The tokens field lists 3 items, see secretary notes.',
        'Digest of changes: 4 files, 120 lines' => 'Digest of changes: 4 files, 120 lines',
        'git log --author=bob --since=2.weeks' => 'git log --author=bob --since=2.weeks',
        'time: 12:30, user: bob' => 'time: 12:30, user: bob',
        'key_count=3,value_count=4' => 'key_count=3,value_count=4',
        'a = b ? c : d' => 'a = b ? c : d',
        '{"name":"app","version":"1.2.3"}' => '{"name":"app","version":"1.2.3"}',
        'if (x == "a" || y == "b") { return; }' => 'if (x == "a" || y == "b") { return; }',
        'it\'s fine, isn\'t it?' => 'it\'s fine, isn\'t it?',
        'Status: done, Commits: none' => 'Status: done, Commits: none',
        'curl https://example.com/api -H "Accept: application/json"' => 'curl https:/[path] -H "Accept: application/json"',
        'docker compose up -d --build' => 'docker compose up -d --build',
        'PATH=/usr/local/bin:/usr/bin' => 'PATH=[path]:[path]',
        'Error: connection refused at 127.0.0.1:5432' => 'Error: connection refused at 127.0.0.1:5432',
        'He said "hello" and "goodbye"' => 'He said "hello" and "goodbye"',
        'retry in 5s, attempt 2 of 3' => 'retry in 5s, attempt 2 of 3',
        'Waiting on Andres: pick a name, then merge' => 'Waiting on Andres: pick a name, then merge',
        'use -u for unbuffered output' => 'use -u for unbuffered output',
    ];

    foreach ($cases as $input => $expected) {
        assert_equal($expected, TextScrubber::scrub($input, 2000), "'{$input}' keeps its earlier output");
    }
});

inbox_group('adversarial inputs for the comma, flag, separator and quote rules stay fast and still redact', static function (): void {
    $inputs = [
        "'token_' run" => ['password=PLANTED1 ' . str_repeat('token_', 50 * 1024) . '=x', 'PLANTED1'],
        'repeated unclosed password="' => ['token: PLANTED2 ' . str_repeat('password="', 30 * 1024), 'PLANTED2'],
        "many ',key:' joins" => [str_repeat('a=1,token:PLANTED3,', 16 * 1024), 'PLANTED3'],
        "contract 'a=1,token:x,' joins" => ['password=PLANTED3B ' . str_repeat('a=1,token:x,', 25 * 1024), 'PLANTED3B'],
        'many lines of password="' => [str_repeat("password=\"PLANTED4\n", 16 * 1024), 'PLANTED4'],
        'many lines of password: \\"' => [str_repeat("password: \\\"PLANTED5\n", 15 * 1024), 'PLANTED5'],
        'repeated -u user:pass' => [str_repeat('curl -u bob:PLANTED6 ', 15 * 1024), 'PLANTED6'],
        'repeated doubled quotes' => [str_repeat("secret='it''s PLANTED7' ", 13 * 1024), 'PLANTED7'],
        'repeated Digest headers' => [str_repeat('Authorization: Digest username="a", response="PLANTED8"' . "\n", 6 * 1024), 'PLANTED8'],
        'repeated API Key is:' => [str_repeat('API Key is: PLANTED9 ', 15 * 1024), 'PLANTED9'],
        'repeated :=' => [str_repeat('PASSWORD := PLANTEDA ', 15 * 1024), 'PLANTEDA'],
        'value with a long run of commas' => ['token=PLANTEDB,' . str_repeat('a,', 150 * 1024) . ' end', 'PLANTEDB'],
        'long ,a run then a key' => ['password=PLANTEDC' . str_repeat(',a', 150 * 1024) . ',token:x', 'PLANTEDC'],
    ];

    foreach ($inputs as $label => [$input, $secret]) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "adversarial {$label} (" . round(strlen($input) / 1024) . ' KB) scrubs in under 1 second (took ' . round($elapsed, 3) . 's)');
        assert_true($out !== '', "adversarial {$label}: the result is not empty (no PCRE failure)");
        assert_true(mb_strlen($out) <= 2000, "adversarial {$label}: within the bound");
        assert_true(!str_contains($out, $secret), "adversarial {$label}: '{$secret}' is gone");
    }
});

inbox_group('patch regressions: big comma and line runs stay non-empty and redact (R1)', static function (): void {
    $inputs = [
        'R1a long comma run' => 'password=PLANTED' . str_repeat(',', 250875) . ' end',
        'R1b long ,a run' => 'password=PLANTED' . str_repeat(',a', 200118) . ' end',
        'R1c unclosed secret=" then x lines' => 'secret="PLANTED' . str_repeat("x\n", 200118),
        'R1d unclosed secret=" then 40-char lines' => 'secret="PLANTED' . str_repeat("0123456789012345678901234567890123456789\n", 12000),
    ];

    foreach ($inputs as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "{$label}: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "{$label}: the result is not empty");
        assert_true(!str_contains($out, 'PLANTED'), "{$label}: 'PLANTED' is gone");
    }
});

/** Asserts every needle is gone from the scrubbed input and the result is not empty. */
function scrub_hides(string $group, string $input, array $needles): void
{
    $out = TextScrubber::scrub($input, 2000);
    $shown = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    foreach ($needles as $needle) {
        assert_true(!str_contains($out, $needle), "{$group} {$shown}: '{$needle}' is gone from '{$out}'");
    }

    assert_true($out !== '', "{$group} {$shown}: the result is not empty");
}

inbox_group('patch regressions: a doubled quote at line end never closes on a later key (R2)', static function (): void {
    foreach ([
        "password=\"SK1Q\"\"\nsecret is \"SK2Q\" end",
        "password=\"SK1Q\"\"\npassword:=\"SK2Q\" end",
        "password=\"SK1Q\"\"\n'token' => \"SK2Q\" end",
        "password=\"SK1Q\"\"\n\$cfg['api_key'] => \"SK2Q\" end",
        "secret='SK1Q''\nsecret is 'SK2Q' end",
        "password=\"SK1Q\"\", \nsecret is \"SK2Q\" end",
    ] as $input) {
        scrub_hides('R2', $input, ['SK1Q', 'SK2Q']);
    }

    scrub_hides('R2', "password=\"hunter1\npassword:=\"hunter2\npassword:=\"hunter3", ['hunter1', 'hunter2', 'hunter3']);

    foreach (['password := "hunter2"', "'token' => \"hunter2\"", 'api key is: "hunter2"'] as $line2) {
        scrub_hides('R2', "password=\"hunter1\n" . $line2, ['hunter1', 'hunter2']);
    }
});

inbox_group('patch regressions: continuation text before a later-line key is redacted (R3)', static function (): void {
    foreach (['token: "', 'Bearer "', 'my token "', 'api key: "'] as $key) {
        scrub_hides('R3', "password=\"hunter1\nZZcontpart " . $key . 'abc" end', ['hunter1', 'ZZcontpart', 'abc']);
    }

    scrub_hides('R3', "secret='hunter1\nZZcontpart token: 'abc' end", ['hunter1', 'ZZcontpart', 'abc']);
    scrub_hides('R3', "secret=\"line one\nline two with my password \"quoted\" ok\"", ['line one', 'line two with my', 'quoted']);
});

inbox_group('patch regressions: a -u argument never cuts a quoted key value (R4)', static function (): void {
    scrub_hides('R4', '-u x:password="a b c"', ['b c']);
    scrub_hides('R4', '-u password:"hunter 2"', ['hunter', '2"']);
    scrub_hides('R4', "curl -u x:token='a b c' URL", ['b c']);
    scrub_hides('R4', "-u\npassword:\"hunter 2\"", ['hunter']);
    scrub_hides('R4', 'curl -u bob:"hunter 2" URL', ['hunter', '2"']);
});

inbox_group('patch regressions: a multi-line value closing with a doubled quote (R5)', static function (): void {
    scrub_hides('R5', "password=\"abc\ndef\"\" tail", ['abc', 'def']);
    scrub_hides('R5', "password='abc\ndef'' tail", ['abc', 'def']);
});

inbox_group('patch regressions: a comma before an is-separated key ends the value (R6)', static function (): void {
    scrub_hides('R6', 'token=abc,api key is: hunter2', ['abc', 'hunter2']);
    scrub_hides('R6', 'token=abc,password is hunter2', ['abc', 'hunter2']);
});

inbox_group('patch regressions: a doubled then escaped quote on the last line never ends the value (R7a)', static function (): void {
    scrub_hides('R7a', "password=\"abc\nhunter2\"\"\\\" end", ['hunter2']);
    scrub_hides('R7a', "password=\"abc\nhunter2\"\" x\\\"", ['hunter2']);
    scrub_hides('R7a', "password='abc\nhunter2'' x\\'", ['hunter2']);
    scrub_hides('R7a', "password='abc\nhunter2''\\' end", ['hunter2']);
    scrub_hides('R7a', 'apikey "' . "\nSK4Q\"\"\\\"", ['SK4Q']);
});

inbox_group('patch regressions: comma and separator runs stay within the backtrack limit (R7b)', static function (): void {
    foreach ([
        'password=,= x200000' => 'password=PLANTED' . str_repeat(',=', 200000),
        'password=,a= x166666' => 'password=PLANTED' . str_repeat(',a=', 166666),
        'password=,a: x166666' => 'password=PLANTED' . str_repeat(',a:', 166666),
        'token=,ab= x125000' => 'token=PLANTED' . str_repeat(',ab=', 125000),
        'token=,a=b x125000' => 'token=PLANTED' . str_repeat(',a=b', 125000),
    ] as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "R7b {$label}: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "R7b {$label}: the result is not empty");
        assert_true(!str_contains($out, 'PLANTED'), "R7b {$label}: 'PLANTED' is gone");
    }
});

inbox_group('patch regressions: a -u argument never eats a keyword the key rules need (R7c)', static function (): void {
    scrub_hides('R7c', 'curl -u bob:secret hunter2', ['hunter2']);
    scrub_hides('R7c', 'curl -u admin:token abc123', ['abc123']);
    scrub_hides('R7c', '-u :api key:SK0Q', ['SK0Q']);
    scrub_hides('R7c', '--user=apikey:Digest SK4Q', ['SK4Q']);
});

inbox_group('patch regressions: a -u argument never eats the close of an earlier value (R7d)', static function (): void {
    scrub_hides('R7d', "password=\"abc\ndef curl -u x:\" end", ['abc', 'def']);
});

inbox_group('patch regressions: a -u flag never reaches across a line break (R7e)', static function (): void {
    $out = TextScrubber::scrub("Run sort -u\nhttps://example.com/docs ok", 2000);
    assert_true(str_contains($out, 'ok'), "R7e 'Run sort -u<LF>https://...': 'ok' remains in '{$out}'");
    assert_true(!str_contains($out, 'sort -u [redacted]'), "R7e 'Run sort -u<LF>https://...': the next line is not taken as the -u argument in '{$out}'");
    assert_equal('cut -d: -f1 | sort -u error:missing file', TextScrubber::scrub("cut -d: -f1 | sort -u\nerror:missing file", 2000), "R7e 'cut -d: -f1 | sort -u<LF>error:missing file' is unchanged apart from whitespace");
});

inbox_group('patch regressions: the Digest rule never crosses a line break into a hidden value (R7f)', static function (): void {
    scrub_hides('R7f', "authorization:Digest\nSK1Q", ['SK1Q']);
});

inbox_group('patch regressions: a quote-ended key followed by a comma and another key (R8)', static function (): void {
    foreach (["getenv('MY_SECRET',api_key='hunter2')", '"password",token="hunter2"', 'x("token",secret="hunter2")', "Bearer',token='hunter2'"] as $input) {
        scrub_hides('R8', $input, ['hunter2']);
        scrub_hides('R8 guard', str_replace(',', ', ', $input), ['hunter2']);
    }

    scrub_hides('R8 guard', 'token=abc,password: hunter2', ['abc', 'hunter2']);
    $out = TextScrubber::scrub('password=a,b,c', 2000);
    foreach (['a', 'b', 'c'] as $needle) {
        assert_true(!scrub_has_word($out, $needle), "R8 guard 'password=a,b,c': '{$needle}' is gone from '{$out}'");
    }
    assert_true($out !== '', "R8 guard 'password=a,b,c': the result is not empty");
    scrub_hides('R8 guard', 'token "a b"', ['a b']);
    scrub_hides('R8 guard', 'Bearer "x y"', ['x y']);
});

inbox_group('patch regressions: a same-line doubled quote before a later key and quoted value (R9)', static function (): void {
    scrub_hides('R9a', 'msg="login password="abc"" token="SECRET9"', ['SECRET9', 'abc']);
    scrub_hides('R9a', "msg='login password='abc'' token='SECRET9'", ['SECRET9', 'abc']);
    scrub_hides('R9a', 'x password="abc"" secret="SECRET9" y', ['SECRET9']);
    $out = TextScrubber::scrub('password="a""b" token="SECRET9"', 2000);
    foreach (['a', 'b', 'SECRET9'] as $needle) {
        assert_true(!scrub_has_word($out, $needle), "R9a guard 'password=\"a\"\"b\" token=\"SECRET9\"': '{$needle}' is gone from '{$out}'");
    }
    assert_true($out !== '', "R9a guard 'password=\"a\"\"b\"': the result is not empty");
    scrub_hides('R9b guard', "secret='it''s hunter2'", ['hunter2']);
    $out = TextScrubber::scrub("secret='' then text", 2000);
    assert_true(str_contains($out, 'then text'), "R9b guard \"secret='' then text\": 'then text' is kept in '{$out}'");
    $out = TextScrubber::scrub('password="abc" and more prose', 2000);
    assert_true(str_contains($out, 'and more prose') && !str_contains($out, 'abc'), "R9b guard 'password=\"abc\" and more prose': 'abc' is gone and the prose is kept in '{$out}'");
});

/** Asserts every needle is gone from the scrubbed input and every kept string remains. */
function scrub_hides_keeps(string $group, string $input, array $needles, array $kept): void
{
    scrub_hides($group, $input, $needles);
    $out = TextScrubber::scrub($input, 2000);
    $shown = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    foreach ($kept as $keep) {
        assert_true(str_contains($out, $keep), "{$group} {$shown}: '{$keep}' is kept in '{$out}'");
    }
}

inbox_group('patch regressions: a comma before a word and `is` ends the value only for a strict key name (R10a)', static function (): void {
    scrub_hides_keeps('R10a', 'password=Hunter,secretsauce is wrong', ['Hunter', 'secretsauce'], ['is wrong']);
    scrub_hides_keeps('R10a', 'token=abc,mysecret is fine', ['abc', 'mysecret'], ['is fine']);
    scrub_hides_keeps('R10a', 'token=abc,MySecret is fine', ['abc', 'MySecret'], ['is fine']);
    scrub_hides_keeps('R10a', 'token=abc,tokenizer is slow', ['abc', 'tokenizer'], ['is slow']);

    foreach ([
        'token=abc,password is hunter2',
        'token=abc,PASSWORD is hunter2',
        'token=abc,my_secret is hunter2',
        'token=abc,MY_SECRET is hunter2',
        'token=abc,secret_key is hunter2',
        'token=abc,db_password is hunter2',
        'token=abc,bearer is hunter2',
        'token=abc,api key is: hunter2',
        'token=abc,api key is = hunter2',
    ] as $input) {
        scrub_hides('R10a guard', $input, ['abc', 'hunter2']);
    }

    foreach ([
        'token=abc,password: hunter2',
        'token=abc,accessToken: hunter2',
        'token=abc,mysecret: hunter2',
        'token=abc,mysecret=hunter2',
        'token=abc,mysecret => hunter2',
    ] as $input) {
        scrub_hides('R10a guard', $input, ['abc', 'hunter2']);
    }

    $out = TextScrubber::scrub('token=abc,password: x', 2000);
    assert_true(!scrub_has_word($out, 'abc') && !scrub_has_word($out, 'x'), "R10a guard 'token=abc,password: x': both values are gone from '{$out}'");
    assert_true(str_contains($out, ','), "R10a guard 'token=abc,password: x': the value ends at the comma key, which keeps its own match, in '{$out}'");
    $out = TextScrubber::scrub('token=abc,accessToken: x', 2000);
    assert_true(!scrub_has_word($out, 'abc') && !scrub_has_word($out, 'x'), "R10a guard 'token=abc,accessToken: x': both values are gone from '{$out}'");
    $out = TextScrubber::scrub('password=a,b,c', 2000);
    foreach (['a', 'b', 'c'] as $needle) {
        assert_true(!scrub_has_word($out, $needle), "R10a guard 'password=a,b,c': '{$needle}' is gone from '{$out}'");
    }
    assert_true($out !== '', "R10a guard 'password=a,b,c': the result is not empty");
    scrub_hides('R10a guard', 'token=abc,api key is hunter2', ['abc']);

    foreach ([
        'the secretary is here',
        'the mysecret is fine',
        'the secretsauce is wrong',
        'the tokenizer is slow',
        'passwordless login is fine',
        'a,mysecret is fine',
        'tokenizer,secretsauce is wrong',
        'the secretary is here, mysecret is fine',
        'Your API key is invalid',
    ] as $input) {
        assert_equal($input, TextScrubber::scrub($input, 2000), "R10a control '{$input}' is unchanged");
    }
});

inbox_group('patch regressions: a triple-quoted value is redacted whole (R10b)', static function (): void {
    foreach ([
        'password="""abc def""" tail',
        "password='''abc def''' tail",
        "password=\"\"\"abc\ndef\"\"\" tail",
        "password='''abc\ndef''' tail",
        'password: """abc def""" tail',
    ] as $input) {
        scrub_hides_keeps('R10b', $input, ['abc', 'def', '"""', "'''"], ['tail']);
    }

    scrub_hides('R10b', "password=\"\"\"abc\ndef\"\"\"", ['abc', 'def', '"""']);
    scrub_hides_keeps('R10b', 'password="""abc def""" token="SECRETY" end', ['abc', 'def', 'SECRETY'], ['end']);
    scrub_hides_keeps('R10b', "password='''abc def''' token='SECRETY' end", ['abc', 'def', 'SECRETY'], ['end']);

    $start = microtime(true);
    $out = TextScrubber::scrub('password="""PLANTED ' . str_repeat('"""', 350 * 1024), 2000);
    $elapsed = microtime(true) - $start;
    assert_true($elapsed < 1.0, 'R10b 1 MB of """ after password="""PLANTED: scrubs in under 1 second (took ' . round($elapsed, 3) . 's)');
    assert_true($out !== '', 'R10b 1 MB of """ after password="""PLANTED: the result is not empty');
    assert_true(!str_contains($out, 'PLANTED'), "R10b 1 MB of \"\"\" after password=\"\"\"PLANTED: 'PLANTED' is gone");
});

inbox_group('patch regressions: doubled and empty quoted values are unchanged, triple-quote runs stay fast (R10b guards)', static function (): void {
    scrub_hides_keeps('R10b guard', 'password="it""s x" tail', ['it', 's x'], ['tail']);
    scrub_hides_keeps('R10b guard', "secret='it''s x' tail", ['it', 's x'], ['tail']);
    scrub_hides_keeps('R10b guard', 'password="a""b" tail', ['a""b'], ['tail']);
    scrub_hides_keeps('R10b guard', 'password="" then prose', [], ['then prose']);
    scrub_hides_keeps('R10b guard', "password='' then prose", [], ['then prose']);
    scrub_hides_keeps('R10b guard', 'password=a"" tail', ['a""'], ['tail']);
    scrub_hides_keeps('R10b guard', 'password="it""s x" token="SECRETY" end', ['it', 's x', 'SECRETY'], ['end']);
    scrub_hides_keeps('R10b guard', 'password="" token="SECRETY" end', ['SECRETY'], ['end']);

    foreach ([
        'def f(): """Return the secretary list.""" done',
        'He said """hi there""" twice',
        "note: '''a b''' ok",
        'He said "hello" and "goodbye"',
    ] as $input) {
        assert_equal($input, TextScrubber::scrub($input, 2000), "R10b control '{$input}' is unchanged");
    }

    foreach ([
        '250 KB of """' => 'password=' . str_repeat('"""', 85 * 1024),
        '1 MB of """' => 'password=' . str_repeat('"""', 350 * 1024),
        '250 KB of a"""' => 'password=' . str_repeat('a"""', 64 * 1024),
        '1 MB of a"""' => 'password=' . str_repeat('a"""', 256 * 1024),
        "1 MB of '''" => 'password=' . str_repeat("'''", 350 * 1024),
        "1 MB of a'''" => 'password=' . str_repeat("a'''", 256 * 1024),
    ] as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "R10b guard {$label} after password=: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "R10b guard {$label} after password=: the result is not empty");
    }
});

inbox_group('patch regressions: a later-line key without a separator or with `is` needs a strict key name (R10c)', static function (): void {
    scrub_hides_keeps('R10c', "password=\"abc\nxyzsecret9 \" tail", ['abc', 'xyzsecret9'], ['tail']);
    scrub_hides_keeps('R10c', "password=\"abc\nxyzsecret \" tail", ['abc', 'xyzsecret'], ['tail']);
    scrub_hides_keeps('R10c', "password=\"abc\nsecret9 \" tail", ['abc', 'secret9'], ['tail']);
    scrub_hides_keeps('R10c', "password=\"abc\nxyzsecret is \" tail", ['abc', 'xyzsecret'], ['tail']);
    scrub_hides_keeps('R10c', "password='abc\nxyzsecret9 ' tail", ['abc', 'xyzsecret9'], ['tail']);
    scrub_hides_keeps('R10c', 'password="PLANTED' . str_repeat("\nx secret9 ", 8) . '" tail', ['PLANTED', 'secret9'], ['tail']);

    foreach ([
        "password=\"abc\naccessToken: \"SECRETX\" tail",
        "password=\"abc\naccessToken = \"SECRETX\" tail",
        "password=\"abc\nclientSecret => \"SECRETX\" tail",
        "password=\"abc\nxyzsecret := \"SECRETX\" tail",
        "password=\"abc\nxyzsecret :- \"SECRETX\" tail",
        "password=\"abc\nxyzsecret = \"SECRETX\" tail",
        "password=\"abc\nmy_secret \"SECRETX\" tail",
        "password=\"abc\nsecret \"SECRETX\" tail",
        "password=\"abc\nsecret is \"SECRETX\" tail",
        "password=\"abc\nmy_secret is \"SECRETX\" tail",
    ] as $input) {
        scrub_hides_keeps('R10c guard', $input, ['abc', 'SECRETX'], ['tail']);
    }

    assert_equal('msg="x the secretary " tail', TextScrubber::scrub("msg=\"x\nthe secretary \" tail", 2000), "R10c control 'msg=\"x<LF>the secretary \" tail' is unchanged apart from whitespace");
    assert_equal('He said "the secretary is here" ok', TextScrubber::scrub("He said \"the secretary\nis here\" ok", 2000), "R10c control 'He said \"the secretary<LF>is here\" ok' is unchanged apart from whitespace");
});

inbox_group('patch regressions: big runs of the R10 shapes stay non-empty, fast and redact (R10d)', static function (): void {
    foreach ([
        ',x is run' => 'token=PLANTED' . str_repeat(',x is', 200 * 1024),
        ',password is run' => 'token=PLANTED' . str_repeat(',password is', 80 * 1024),
        ',mysecret is run' => 'token=PLANTED' . str_repeat(',mysecret is', 80 * 1024),
        ',mysecret glued run then is' => 'token=PLANTED' . str_repeat(',mysecret', 100 * 1024) . ' is fine',
        ',x is run 200 KB' => 'password=PLANTED' . str_repeat(',x is', 40 * 1024),
        'token: PLANTED then """ run' => 'token: PLANTED password=' . str_repeat('"""', 300 * 1024),
        'x secret9 lines in an open quote' => 'password="PLANTED' . str_repeat("\nx secret9 ", 80 * 1024),
        'x secret9 lines in a quote closed at the end' => 'password="PLANTED' . str_repeat("\nx secret9 ", 80 * 1024) . '" tail',
        'x secret9 long line in an open quote' => "password=\"PLANTED\n" . str_repeat('x secret9 ', 80 * 1024),
        'x secret9 long line closed at the end' => "password=\"PLANTED\n" . str_repeat('x secret9 ', 25 * 1024) . '" tail',
    ] as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "R10d {$label} (" . round(strlen($input) / 1024) . ' KB): scrubs in under 1 second (took ' . round($elapsed, 3) . 's)');
        assert_true($out !== '', "R10d {$label}: the result is not empty");
        assert_true(!str_contains($out, 'PLANTED'), "R10d {$label}: 'PLANTED' is gone");
    }
});

inbox_group('patch regressions: a run of quotes before a later key never hides that key\'s value (R11)', static function (): void {
    $r11a = [
        'password="a"""" token="SECRET1Z" tail',
        'Authorization: "a"""" token="SECRET1Z" tail',
        "password='a'''' token='SECRET1Z' tail",
        "password=\"a\"\"\"\"\ttoken=\"SECRET1Z\" tail",
        'password="a"""""" token="SECRET1Z" tail',
        "password='a'''''' token='SECRET1Z' tail",
        'password="a"""" token: "SECRET1Z" tail',
        'password="a"""" token is "SECRET1Z" tail',
        'password="a"""" Bearer "SECRET1Z" tail',
        'password="a"""" accessToken: "SECRET1Z" tail',
        'password="a"""" api key is: "SECRET1Z" tail',
        'password="a"""" password => "SECRET1Z" tail',
        'password: "a"""" token="SECRET1Z" tail',
        'secret is "a"""" token="SECRET1Z" tail',
        'Bearer "a"""" token="SECRET1Z" tail',
    ];

    foreach ($r11a as $input) {
        $out = TextScrubber::scrub($input, 2000);
        $shown = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        assert_true(!str_contains($out, 'SECRET1Z'), "R11a {$shown}: 'SECRET1Z' is gone from '{$out}'");
        assert_true(!scrub_has_word($out, 'a'), "R11a {$shown}: the first value 'a' is gone from '{$out}'");
        assert_true($out !== '', "R11a {$shown}: the result is not empty");
    }

    scrub_hides('R11a', 'x_secret_y is: "SECRET1Z"""" Authorization ""SECRET2Z" mysecret is: SECRET3Z,SECRET4Z', ['SECRET1Z', 'SECRET2Z']);

    foreach ([
        'password=a"""token "SECRET1Z" tail',
        'password=a"""Bearer "SECRET1Z" tail',
        'password=a""""token "SECRET1Z" tail',
        'password=a"""""""token "SECRET1Z" tail',
        'api_key: SECRET1Z"""apikey is: "SECRET2Z" tail',
        'token is SECRET1Z""""my_token: "SECRET2Z""',
        "secret\"\"\"token=\"\nSECRET1Z\"",
    ] as $input) {
        scrub_hides('R11b', $input, ['SECRET1Z', 'SECRET2Z']);
    }

    scrub_hides_keeps('R11 guard', 'password="""abc"""" token="SECRET1Z" tail', ['abc', 'SECRET1Z'], ['tail']);
    scrub_hides('R11 guard', 'password="abc"" token="SECRET1Z"', ['abc', 'SECRET1Z']);
    scrub_hides('R11 guard', 'password="a""" token="SECRET1Z"', ['SECRET1Z']);
    scrub_hides('R11 guard', 'password="a""""" token="SECRET1Z"', ['SECRET1Z']);

    foreach ([
        'he said """hello""" and left' => 'he said """hello""" and left',
        'a"""" b' => 'a"""" b',
        'he said """"hello"""" and left' => 'he said """"hello"""" and left',
        "it's '''fine''' ok" => "it's '''fine''' ok",
    ] as $input => $expected) {
        assert_equal($expected, TextScrubber::scrub($input, 2000), "R11 control '{$input}' keeps its earlier output");
    }

    foreach ([
        '1 MB of """" token="' => 'password="x' . str_repeat('"""" token="', 90 * 1024),
        '1 MB of a"""token "' => 'password=' . str_repeat('a"""token "', 96 * 1024),
    ] as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "R11 guard {$label}: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "R11 guard {$label}: the result is not empty");
    }
});

inbox_group('patch regressions: spaced api keys after a comma or on a later line, escaped triple quotes (R12)', static function (): void {
    foreach ([
        'token=abc,my_api key is: hunter2 ok',
        'token=abc,"api key" is: hunter2 ok',
        'token=abc,my_api key is = hunter2 ok',
        'token=abc,db_api key is: hunter2 ok',
    ] as $input) {
        scrub_hides_keeps('R12a', $input, ['abc', 'hunter2'], ['ok']);
    }

    scrub_hides('R12a guard', 'token=abc,api key is: hunter2', ['abc', 'hunter2']);
    scrub_hides_keeps('R12a guard', 'token=abc,mysecret is fine', ['abc', 'mysecret'], ['is fine']);
    assert_equal('the api key is abc123 failed', TextScrubber::scrub('the api key is abc123 failed', 2000), "R12a guard 'the api key is abc123 failed' is unchanged");

    foreach ([
        "password=\"abc\nmy_api key is: \"SECRETX\" tail",
        "password=\"abc\ndb_api key is = \"SECRETX\" tail",
        "password='abc\nmy_api key is: 'SECRETX' tail",
    ] as $input) {
        scrub_hides_keeps('R12b', $input, ['abc', 'SECRETX'], ['tail']);
    }

    scrub_hides_keeps('R12b guard', "password=\"abc\napi key is: \"SECRETX\" tail", ['abc', 'SECRETX'], ['tail']);

    scrub_hides_keeps('R12c', 'password="""ab\"""cd SECRETY ef""" tail', ['ab', 'cd', 'SECRETY', 'ef'], ['tail']);
    scrub_hides_keeps('R12c', "password='''ab\\'''cd SECRETY ef''' tail", ['ab', 'cd', 'SECRETY', 'ef'], ['tail']);
    scrub_hides_keeps('R12c', 'password="""abc\\\\""" tail', ['abc'], ['tail']);
    scrub_hides_keeps('R12c', "password='''abc\\\\''' tail", ['abc'], ['tail']);

    foreach ([
        '1 MB of """\\ after password="""PLANTED' => 'password="""PLANTED ' . str_repeat('"""\\', 256 * 1024),
        '1 MB of a\\""" after password="""PLANTED' => 'password="""PLANTED ' . str_repeat('a\\"""', 205 * 1024),
        "1 MB of '''\\ after password='''PLANTED" => "password='''PLANTED " . str_repeat("'''\\", 256 * 1024),
        "1 MB of a\\''' after password='''PLANTED" => "password='''PLANTED " . str_repeat("a\\'''", 205 * 1024),
    ] as $label => $input) {
        $start = microtime(true);
        $out = TextScrubber::scrub($input, 2000);
        $elapsed = microtime(true) - $start;
        assert_true($elapsed < 1.0, "R12c {$label}: scrubs in under 1 second (took " . round($elapsed, 3) . 's)');
        assert_true($out !== '', "R12c {$label}: the result is not empty");
        assert_true(!str_contains($out, 'PLANTED'), "R12c {$label}: 'PLANTED' is gone");
    }
});

inbox_group('patch regressions: an open value never ends before a later-line key the key rule cannot redact (R13)', static function (): void {
    foreach ([
        "password=\"abc\napi key] is: \"\"SECRET1\"\"",
        "password=\"abc\nmy_api key\\\" is: \"\"SECRET1\"\"",
        "password='abc\napi key] is: ''SECRET1''",
        "password='abc\nmy_api key\\' is: ''SECRET1''",
    ] as $input) {
        scrub_hides('R13', $input, ['abc', 'SECRET1']);
    }

    scrub_hides_keeps('R13 guard', "password=\"abc\nmy_api key is: \"SECRET1\" tail", ['abc', 'SECRET1'], ['tail']);
});

inbox_group('patch regressions: non-regression strings', static function (): void {
    scrub_hides('non-regression', "password=\"AAAA\nBBBB==\"", ['AAAA', 'BBBB']);
    assert_equal('the api key is abc123 failed', TextScrubber::scrub('the api key is abc123 failed', 2000), "'the api key is abc123 failed' is unchanged");
    assert_equal('Your API key is invalid', TextScrubber::scrub('Your API key is invalid', 2000), "'Your API key is invalid' is unchanged");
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
