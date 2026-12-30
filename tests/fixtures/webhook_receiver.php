<?php
// Mock end-state webhook receiver for tests/test_webhook_service.php and tests/test_push_trigger_webhook.php, run via
// `php -S` on 127.0.0.1 only. It contacts nothing. Every request is appended to the file named by
// WEBHOOK_RECEIVER_LOG as one JSON line {path, method, headers (lower-cased names), body (raw)}.
// The response comes from the JSON file named by WEBHOOK_RECEIVER_CONTROL, re-read on every request:
//   {"status": 500, "sleep": 8, "location": "/second"}
// status defaults to 200, sleep is seconds to wait before answering (logged first), location adds a Location header
// (use with a 3xx status). No control file means 200. Any path may be posted to; a path is just logged.

$log = getenv('WEBHOOK_RECEIVER_LOG');
$control = getenv('WEBHOOK_RECEIVER_CONTROL');

if (is_string($log) && $log !== '') {
    file_put_contents($log, json_encode([
        'path' => parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH),
        'method' => $_SERVER['REQUEST_METHOD'],
        'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
        'body' => (string)file_get_contents('php://input'),
    ], JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
}

$settings = [];

if (is_string($control) && $control !== '' && is_file($control)) {
    $decoded = json_decode((string)file_get_contents($control), true);
    $settings = is_array($decoded) ? $decoded : [];
}

if (($settings['sleep'] ?? 0) > 0) {
    sleep((int)$settings['sleep']);
}

if (isset($settings['location'])) {
    header('Location: ' . $settings['location']);
}

http_response_code((int)($settings['status'] ?? 200));
echo 'ok';
