<?php

declare(strict_types=1);

/**
 * McpTools + McpServer (App\Mcp): the tool allowlist, JSON Schema definitions and validation, and
 * every JSON-RPC transport case the gateway handles. The host agent is a scripted closure that
 * records the exact request it receives, so the assertions prove a tools/call sends `mcp_read` and
 * nothing else, and that invalid input never reaches the host. No real host agent socket is used.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/assert.php';

use App\Mcp\McpServer;
use App\Mcp\McpTools;

// ---- tools ----------------------------------------------------------------------------------

echo "Tool names\n";
$readNames = ['list_sessions', 'get_session', 'digest', 'quota_resets', 'list_ai_docs', 'get_ai_doc', 'get_cli_usage', 'get_usage', 'get_next', 'list_wakes', 'list_dropped', 'list_peers'];
assert_equal($readNames, McpTools::NAMES, 'exactly the twelve read tools: the original four, then amendment 4 section A in order');

echo "Definitions\n";
$defs = McpTools::definitions();
assert_equal(12, count($defs), 'twelve read definitions');
$byName = [];
foreach ($defs as $d) {
    $byName[$d['name']] = $d;
}
assert_equal($readNames, array_keys($byName), 'one definition per name, in NAMES order');

foreach ($defs as $d) {
    foreach (['name', 'title', 'description', 'inputSchema', 'annotations'] as $k) {
        assert_true(array_key_exists($k, $d), "{$d['name']} has {$k}");
    }
    assert_true(is_string($d['title']) && $d['title'] !== '', "{$d['name']} title is a non-empty string");
    assert_true(is_string($d['description']) && $d['description'] !== '', "{$d['name']} description is a non-empty string");
    assert_equal(['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false], $d['annotations'], "{$d['name']} annotations");
    assert_equal('object', $d['inputSchema']['type'], "{$d['name']} schema type object");
    assert_equal(false, $d['inputSchema']['additionalProperties'], "{$d['name']} schema additionalProperties false");
    assert_true(is_array($d['inputSchema']['properties']), "{$d['name']} schema has properties");
}

$ls = $byName['list_sessions']['inputSchema'];
assert_equal('string', $ls['properties']['filter']['type'], 'list_sessions filter type');
assert_equal(['working', 'blocked_permission', 'blocked_question', 'quota', 'errored', 'finished', 'unknown'], $ls['properties']['filter']['enum'], 'list_sessions filter enum');
assert_equal('integer', $ls['properties']['since']['type'], 'list_sessions since type');
assert_equal(0, $ls['properties']['since']['minimum'], 'list_sessions since minimum');

$gs = $byName['get_session']['inputSchema'];
assert_equal('string', $gs['properties']['target']['type'], 'get_session target type');
assert_equal(1, $gs['properties']['target']['minLength'], 'get_session target minLength');
assert_equal(200, $gs['properties']['target']['maxLength'], 'get_session target maxLength');
assert_equal('^[A-Za-z0-9._:-]+$', $gs['properties']['target']['pattern'], 'get_session target pattern');
assert_equal(['target'], $gs['required'], 'get_session target required');
assert_equal('integer', $gs['properties']['history']['type'], 'get_session history type');
assert_equal(0, $gs['properties']['history']['minimum'], 'get_session history minimum');
assert_equal(50, $gs['properties']['history']['maximum'], 'get_session history maximum');

$dg = $byName['digest']['inputSchema'];
assert_equal('integer', $dg['properties']['since']['type'], 'digest since type');
assert_equal(0, $dg['properties']['since']['minimum'], 'digest since minimum');

assert_equal([], $byName['quota_resets']['inputSchema']['properties'], 'quota_resets has no properties');

// ---- validate -------------------------------------------------------------------------------

echo "Validate\n";
assert_equal(null, McpTools::validate('list_sessions', []), 'list_sessions {} valid');
assert_equal(null, McpTools::validate('list_sessions', null), 'null args counts as {}');
assert_equal(null, McpTools::validate('list_sessions', ['filter' => 'working']), 'filter valid');
assert_equal(null, McpTools::validate('list_sessions', ['since' => 0]), 'since 0 valid');
assert_equal(null, McpTools::validate('list_sessions', ['filter' => 'unknown', 'since' => 5]), 'both list_sessions args valid');
assert_equal(null, McpTools::validate('get_session', ['target' => 'cc-abc-123.COLON:x']), 'target valid');
assert_equal(null, McpTools::validate('get_session', ['target' => 'a', 'history' => 50]), 'history upper bound valid');
assert_equal(null, McpTools::validate('get_session', ['target' => 'a', 'history' => 0]), 'history lower bound valid');
assert_equal(null, McpTools::validate('digest', []), 'digest {} valid');
assert_equal(null, McpTools::validate('digest', ['since' => 1]), 'digest since valid');
assert_equal(null, McpTools::validate('quota_resets', []), 'quota_resets {} valid');

assert_true(McpTools::validate('list_sessions', 'not-array') !== null, 'scalar args invalid');
assert_true(McpTools::validate('list_sessions', 42) !== null, 'integer args invalid');
assert_true(McpTools::validate('list_sessions', [1, 2]) !== null, 'list args invalid');
assert_true(McpTools::validate('list_sessions', ['filter' => 'bogus']) !== null, 'unknown filter value');
assert_true(McpTools::validate('list_sessions', ['filter' => 5]) !== null, 'non-string filter');
assert_true(McpTools::validate('list_sessions', ['since' => -1]) !== null, 'negative since');
assert_true(McpTools::validate('list_sessions', ['since' => '5']) !== null, 'numeric-string since is not an integer');
assert_true(McpTools::validate('list_sessions', ['since' => true]) !== null, 'bool since is not an integer');
assert_true(McpTools::validate('list_sessions', ['bogus' => 1]) !== null, 'unknown property');
assert_true(McpTools::validate('get_session', []) !== null, 'get_session missing target');
assert_true(McpTools::validate('get_session', null) !== null, 'get_session null args');
assert_true(McpTools::validate('get_session', ['target' => '']) !== null, 'empty target');
assert_true(McpTools::validate('get_session', ['target' => str_repeat('a', 201)]) !== null, 'overlong target');
assert_true(McpTools::validate('get_session', ['target' => 'has space']) !== null, 'target pattern mismatch');
assert_true(McpTools::validate('get_session', ['target' => 5]) !== null, 'non-string target');
assert_true(McpTools::validate('get_session', ['target' => 'ok', 'history' => 51]) !== null, 'history over 50');
assert_true(McpTools::validate('get_session', ['target' => 'ok', 'history' => -1]) !== null, 'negative history');
assert_true(McpTools::validate('get_session', ['target' => 'ok', 'history' => '3']) !== null, 'numeric-string history');
assert_true(McpTools::validate('digest', ['since' => -1]) !== null, 'digest negative since');
assert_true(McpTools::validate('quota_resets', ['x' => 1]) !== null, 'quota_resets unknown property');
assert_true(McpTools::validate('unknown_tool', []) !== null, 'unknown name');
assert_true(McpTools::validate('', []) !== null, 'empty name');

// ---- McpServer ------------------------------------------------------------------------------

echo "McpServer\n";
$calls = [];
$reply = ['ok' => true, 'sessions' => []];
$hostCall = static function (array $request) use (&$calls, &$reply): array {
    $calls[] = $request;

    return $reply;
};
$server = new McpServer($hostCall);
$handle = static fn (string $raw): array => $server->handle($raw, []);

// transport / framing
assert_equal(400, $server->handle('{"jsonrpc":"2.0","id":1,"method":"ping"}', ['HTTP_MCP_PROTOCOL_VERSION' => '2099-01-01'])['_http'], 'unsupported protocol version is 400');
$r = $server->handle('{"jsonrpc":"2.0","id":1,"method":"ping"}', ['HTTP_MCP_PROTOCOL_VERSION' => '2099-01-01']);
assert_equal(-32600, $r['error']['code'], 'protocol version error code');
assert_equal(200, $server->handle('{"jsonrpc":"2.0","id":1,"method":"ping"}', ['HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18'])['_http'], 'supported protocol version passes');

$r = $handle('not json');
assert_equal(200, $r['_http'], 'not JSON is 200');
assert_equal('2.0', $r['jsonrpc'], 'parse error jsonrpc');
assert_equal(null, $r['id'], 'parse error id null');
assert_equal(-32700, $r['error']['code'], 'parse error code');

$r = $handle('[{"jsonrpc":"2.0","id":1,"method":"ping"}]');
assert_equal(-32600, $r['error']['code'], 'batch is -32600');
assert_equal(null, $r['id'], 'batch id null');

$r = $handle('{"id":1,"method":"ping"}');
assert_equal(-32600, $r['error']['code'], 'object without jsonrpc is -32600');
assert_equal(1, $r['id'], 'int id echoed');

$r = $handle('{"jsonrpc":"2.0","id":"x","method":5}');
assert_equal(-32600, $r['error']['code'], 'non-string method is -32600');
assert_equal('x', $r['id'], 'string id echoed');

assert_equal(['_http' => 202], $handle('{"jsonrpc":"2.0","method":"ping"}'), 'notification is 202 with an empty body');
assert_equal(['_http' => 202], $handle('{"jsonrpc":"2.0","id":1,"result":{}}'), 'response object is 202 with an empty body');

// initialize / ping / tools/list never reach the host
$calls = [];
$r = $handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}');
assert_equal(200, $r['_http'], 'initialize 200');
assert_equal(1, $r['id'], 'initialize id echoed');
assert_equal('2025-06-18', $r['result']['protocolVersion'], 'protocolVersion echoed');
assert_equal(false, $r['result']['capabilities']['tools']['listChanged'], 'listChanged false');
assert_equal('sessioneer', $r['result']['serverInfo']['name'], 'serverInfo name');
assert_true(is_string($r['result']['serverInfo']['version']) && $r['result']['serverInfo']['version'] !== '', 'serverInfo version is a non-empty string');
assert_true(array_key_exists('instructions', $r['result']), 'instructions present');

assert_equal('2025-03-26', $handle('{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}')['result']['protocolVersion'], '2025-03-26 echoed');
assert_equal('2025-11-25', $handle('{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}')['result']['protocolVersion'], '2025-11-25 echoed');
assert_equal('2025-06-18', $handle('{"jsonrpc":"2.0","id":3,"method":"initialize","params":{"protocolVersion":"2024-01-01"}}')['result']['protocolVersion'], 'unsupported protocolVersion falls back to 2025-06-18');

$r = $handle('{"jsonrpc":"2.0","id":4,"method":"ping"}');
assert_equal(200, $r['_http'], 'ping 200');
assert_equal([], $r['result'], 'ping result {}');

$r = $handle('{"jsonrpc":"2.0","id":5,"method":"tools/list"}');
assert_equal(McpTools::definitions(), $r['result']['tools'], 'tools/list returns the definitions');
assert_equal([], $calls, 'initialize/ping/tools/list never reach the host');

// tools/call
$r = $handle('{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"list_sessions","arguments":{}}}');
assert_equal(200, $r['_http'], 'tools/call 200');
assert_equal([['action' => 'mcp_read', 'tool' => 'list_sessions', 'args' => []]], $calls, 'host receives exactly mcp_read');
assert_equal(1, count($r['result']['content']), 'one content block');
assert_equal('text', $r['result']['content'][0]['type'], 'text block type');
assert_equal(json_encode(['ok' => true, 'sessions' => []]), $r['result']['content'][0]['text'], 'text is the JSON of the host reply');
assert_equal(['ok' => true, 'sessions' => []], $r['result']['structuredContent'], 'structuredContent is the host reply');
assert_equal(false, $r['result']['isError'], 'isError false when ok true');

// args passed through, and missing arguments defaults to []
$calls = [];
$reply = ['ok' => false, 'message' => 'nope'];
$r = $handle('{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"digest","arguments":{"since":5}}}');
assert_equal(['action' => 'mcp_read', 'tool' => 'digest', 'args' => ['since' => 5]], $calls[0], 'args passed through verbatim');
assert_equal(true, $r['result']['isError'], 'isError true when ok false');
$calls = [];
$r = $handle('{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"quota_resets"}}');
assert_equal(['action' => 'mcp_read', 'tool' => 'quota_resets', 'args' => []], $calls[0], 'missing arguments defaults to []');

// host call throws / returns no ok key
$server = new McpServer(static function (array $request): array { throw new RuntimeException('boom'); });
$r = $server->handle('{"jsonrpc":"2.0","id":9,"method":"tools/call","params":{"name":"quota_resets","arguments":{}}}', []);
assert_equal(true, $r['result']['isError'], 'a thrown host call is isError true');
assert_equal('Sessioneer host agent is unavailable', $r['result']['content'][0]['text'], 'thrown host call text');

$server = new McpServer(static function (array $request): array { return ['no' => 'ok-key']; });
$r = $server->handle('{"jsonrpc":"2.0","id":10,"method":"tools/call","params":{"name":"quota_resets","arguments":{}}}', []);
assert_equal(true, $r['result']['isError'], 'a reply with no ok key is isError true');
assert_equal('Sessioneer host agent is unavailable', $r['result']['content'][0]['text'], 'no ok key text');

// invalid tools/call never reaches the host
$calls = [];
$r = $handle('{"jsonrpc":"2.0","id":11,"method":"tools/call","params":{"name":"kill","arguments":{}}}');
assert_equal(-32602, $r['error']['code'], 'unknown tool is -32602');
assert_equal([], $calls, 'unknown tool never reaches the host');
$r = $handle('{"jsonrpc":"2.0","id":12,"method":"tools/call","params":{"name":"get_session","arguments":{"target":"has space"}}}');
assert_equal(-32602, $r['error']['code'], 'invalid args is -32602');
assert_true(is_string($r['error']['message']) && $r['error']['message'] !== '', 'validate message carried in the error');
assert_equal([], $calls, 'invalid args never reaches the host');
$r = $handle('{"jsonrpc":"2.0","id":13,"method":"tools/call","params":{}}');
assert_equal(-32602, $r['error']['code'], 'missing name is -32602');
assert_equal([], $calls, 'missing name never reaches the host');

// unknown method, and id echo
$r = $handle('{"jsonrpc":"2.0","id":14,"method":"resources/list"}');
assert_equal(-32601, $r['error']['code'], 'unknown method is -32601');
assert_equal('abc', $handle('{"jsonrpc":"2.0","id":"abc","method":"ping"}')['id'], 'string id echoed');

test_exit();
