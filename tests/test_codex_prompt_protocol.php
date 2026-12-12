<?php

declare(strict_types=1);

/**
 * Unit tests for HostAgent\Services\CodexPromptProtocol - the normalize/
 * response logic extracted out of host-agent/codex_bridge.php
 * so it can be tested without spawning a real `codex app-server --stdio`
 * process or binding the bridge's UNIX socket. See PLAN.md Task 1 (fix A1:
 * Codex question-type prompts unanswerable) for the bug this fixes: the old
 * bridge code stringified a selected option's raw 1-based ordinal
 * ("1"/"2") instead of resolving it to the option's real label text before
 * sending it back to app-server.
 *
 * Pure functions, no process/socket/fixture setup needed - this file needs
 * nothing from tests/.env.testing.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/assert.php';

use HostAgent\Services\CodexPromptProtocol;

// --- normalize_prompt(): item/tool/requestUserInput (question-type) ---

$singleQuestionParams = [
    'itemId' => 'item-1',
    'questions' => [
        [
            'id' => 'q1',
            'question' => 'Which environment?',
            'options' => [
                ['label' => 'Staging'],
                ['label' => 'Production'],
            ],
        ],
    ],
];
$singleNormalized = CodexPromptProtocol::normalize_prompt('item/tool/requestUserInput', $singleQuestionParams);
assert_equal('question', $singleNormalized['tool_name'], 'single-question requestUserInput normalizes to tool_name=question');
assert_equal('Which environment?', $singleNormalized['question'], 'single-question normalize surfaces the first question text');
assert_equal(false, $singleNormalized['multi_question'], 'a 1-question prompt is not flagged multi_question');
assert_equal([['number' => 1, 'label' => 'Staging'], ['number' => 2, 'label' => 'Production']], $singleNormalized['options'], 'single-question normalize numbers the first question\'s options 1-based');
assert_equal($singleQuestionParams['questions'], $singleNormalized['tool_input']['questions'], 'normalize preserves the full raw questions array in tool_input for the multi-question form to read');
assert_equal('item-1', $singleNormalized['request_id'], 'normalize carries the itemId through as request_id');
assert_equal(false, $singleNormalized['is_folder_trust'], 'a question-type prompt is never the folder-trust dialog');

$twoQuestionParams = [
    'itemId' => 'item-2',
    'questions' => [
        ['id' => 'q1', 'question' => 'Deploy now?', 'options' => [['label' => 'Yes'], ['label' => 'No']]],
        ['id' => 'q2', 'question' => 'Notify team?', 'options' => [['label' => 'Yes'], ['label' => 'No']]],
    ],
];
$twoNormalized = CodexPromptProtocol::normalize_prompt('item/tool/requestUserInput', $twoQuestionParams);
assert_equal(true, $twoNormalized['multi_question'], 'a 2-question prompt is flagged multi_question');
assert_equal(2, count($twoNormalized['tool_input']['questions']), 'normalize keeps both questions in tool_input, not just the first');

// --- normalize_prompt(): each *requestApproval method (permission-type) ---

$commandApproval = CodexPromptProtocol::normalize_prompt('item/commandExecution/requestApproval', ['itemId' => 'c1', 'command' => 'rm -rf build']);
assert_equal('permission', $commandApproval['tool_name'], 'commandExecution approval normalizes to tool_name=permission');
assert_equal('Allow Codex to run this command?', $commandApproval['question'], 'commandExecution approval uses the command-run question text');
assert_equal('rm -rf build', $commandApproval['context'], 'commandExecution approval surfaces the raw command as context');
assert_equal(4, count($commandApproval['options']), 'permission-type prompt always offers the fixed 4-option menu');
assert_equal(['number' => 1, 'label' => 'Allow once'], $commandApproval['options'][0], 'permission-type option 1 is Allow once');
assert_equal(['number' => 2, 'label' => 'Allow for session'], $commandApproval['options'][1], 'permission-type option 2 is Allow for session');
assert_equal(['number' => 3, 'label' => 'Deny'], $commandApproval['options'][2], 'permission-type option 3 is Deny');
assert_equal(['number' => 4, 'label' => 'Deny and stop'], $commandApproval['options'][3], 'permission-type option 4 is Deny and stop');

$fileChangeApproval = CodexPromptProtocol::normalize_prompt('item/fileChange/requestApproval', ['itemId' => 'c2']);
assert_equal('Allow Codex to change files?', $fileChangeApproval['question'], 'fileChange approval uses the file-change question text');

$permissionsApproval = CodexPromptProtocol::normalize_prompt('item/permissions/requestApproval', ['itemId' => 'c3', 'reason' => 'needs network access']);
assert_equal('Grant additional permissions?', $permissionsApproval['question'], 'permissions approval uses the grant-permissions question text');
assert_equal('needs network access', $permissionsApproval['context'], 'permissions approval falls back to reason when there is no command');

// --- prompt_response(): item/tool/requestUserInput - THE BUG FIX ---

$pendingSingle = [
    'request_id' => 42,
    'method' => 'item/tool/requestUserInput',
    'params' => $singleQuestionParams,
    'prompt' => $singleNormalized,
];

// The core bug: selecting option 1 ("Staging") must resolve to the label
// text "Staging", not the raw ordinal "1" the old bridge code sent
// (array_map('strval', $value)). This assertion fails against the OLD
// codex_prompt_response() behavior and passes against the fix.
$response = CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => [1]]);
assert_equal(['Staging'], $response['answers']->q1['answers'] ?? null, 'selecting option 1 resolves to its real label text, not the raw ordinal "1"');
assert_true($response['answers']->q1['answers'][0] !== '1', 'the OLD bug (raw stringified ordinal as the answer) does not reproduce');

$response2 = CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => [2]]);
assert_equal(['Production'], $response2['answers']->q1['answers'] ?? null, 'selecting option 2 resolves to its real label text');

// Free text: {'text': '...'} shape from collectMultiQuestionAnswers().
$response3 = CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => [['text' => 'Some custom answer']]]);
assert_equal(['Some custom answer'], $response3['answers']->q1['answers'] ?? null, 'free-text answer is passed through verbatim');

// Multi-select: array of ordinals, each resolved to its own label -
// structurally unreachable from Codex's own questions today (they never
// set multiSelect), but the frontend form supports it generically.
$multiSelectQuestion = [
    'itemId' => 'item-3',
    'questions' => [
        ['id' => 'q1', 'question' => 'Which regions?', 'multiSelect' => true, 'options' => [['label' => 'US'], ['label' => 'EU'], ['label' => 'APAC']]],
    ],
];
$pendingMultiSelect = ['request_id' => 43, 'method' => 'item/tool/requestUserInput', 'params' => $multiSelectQuestion, 'prompt' => []];
$response4 = CodexPromptProtocol::prompt_response($pendingMultiSelect, ['answers' => [[1, 3]]]);
assert_equal(['US', 'APAC'], $response4['answers']->q1['answers'] ?? null, 'multi-select ordinals each resolve to their own label text, in order');

// Two-question prompt: answers matched by index against $pending's questions.
$pendingTwo = ['request_id' => 44, 'method' => 'item/tool/requestUserInput', 'params' => $twoQuestionParams, 'prompt' => $twoNormalized];
$response5 = CodexPromptProtocol::prompt_response($pendingTwo, ['answers' => [1, 2]]);
assert_equal(['Yes'], $response5['answers']->q1['answers'] ?? null, 'multi-question response resolves the first question\'s answer against its own options');
assert_equal(['No'], $response5['answers']->q2['answers'] ?? null, 'multi-question response resolves the second question\'s answer against its own options, not the first question\'s');

// --- prompt_response(): sad paths ---

// Out-of-range index - must never crash, falls back to the raw stringified
// ordinal defensively.
$responseOOB = CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => [99]]);
assert_equal(['99'], $responseOOB['answers']->q1['answers'] ?? null, 'an out-of-range option index falls back to the raw stringified ordinal instead of crashing');

// Malformed/missing options array on a question - must never crash.
$noOptionsQuestion = [
    'itemId' => 'item-4',
    'questions' => [['id' => 'q1', 'question' => 'No options here']],
];
$pendingNoOptions = ['request_id' => 45, 'method' => 'item/tool/requestUserInput', 'params' => $noOptionsQuestion, 'prompt' => []];
$responseNoOptions = CodexPromptProtocol::prompt_response($pendingNoOptions, ['answers' => [1]]);
assert_equal(['1'], $responseNoOptions['answers']->q1['answers'] ?? null, 'a missing options array falls back to the raw stringified ordinal instead of crashing');

// A question with no supplied answer at all - resolves to an empty list,
// never crashes on a missing index.
$responseMissing = CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => []]);
assert_equal([], $responseMissing['answers']->q1['answers'] ?? null, 'a question with no supplied answer resolves to an empty answers list');

// Malformed answers payload entirely (not an array) - treated as no answers.
$responseMalformed = CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => 'not-an-array']);
assert_equal([], $responseMalformed['answers']->q1['answers'] ?? null, 'a non-array answers payload is treated as no answers, never crashes');

// A question with no string id is skipped entirely - never fatals on a
// malformed question shape.
$pendingBadQuestionId = [
    'request_id' => 46,
    'method' => 'item/tool/requestUserInput',
    'params' => ['questions' => [['question' => 'no id field', 'options' => []]]],
    'prompt' => [],
];
$responseBadId = CodexPromptProtocol::prompt_response($pendingBadQuestionId, ['answers' => [1]]);
assert_equal([], (array)$responseBadId['answers'], 'a question missing a string id is skipped, never fatals');

// --- prompt_response(): permission-type (approve/deny) - unaffected by this fix ---

$pendingCommand = ['request_id' => 50, 'method' => 'item/commandExecution/requestApproval', 'params' => ['command' => 'ls'], 'prompt' => []];
assert_equal(['decision' => 'accept'], CodexPromptProtocol::prompt_response($pendingCommand, ['option' => 1]), 'command approval option 1 maps to decision=accept');
assert_equal(['decision' => 'acceptForSession'], CodexPromptProtocol::prompt_response($pendingCommand, ['option' => 2]), 'command approval option 2 maps to decision=acceptForSession');
assert_equal(['decision' => 'decline'], CodexPromptProtocol::prompt_response($pendingCommand, ['option' => 3]), 'command approval option 3 maps to decision=decline');
assert_equal(['decision' => 'cancel'], CodexPromptProtocol::prompt_response($pendingCommand, ['option' => 4]), 'command approval option 4 maps to decision=cancel');
assert_equal(null, CodexPromptProtocol::prompt_response($pendingCommand, ['option' => 0]), 'command approval rejects an unrecognized option number');
assert_equal(null, CodexPromptProtocol::prompt_response($pendingCommand, []), 'command approval rejects a request with no option at all');

$pendingPermissions = ['request_id' => 51, 'method' => 'item/permissions/requestApproval', 'params' => ['permissions' => ['network' => true]], 'prompt' => []];
$permResponse = CodexPromptProtocol::prompt_response($pendingPermissions, ['option' => 2]);
assert_equal(['network' => true], $permResponse['permissions'] ?? null, 'permissions approval passes through the pending permissions payload');
assert_equal('session', $permResponse['scope'] ?? null, 'permissions approval acceptForSession maps to scope=session');
assert_equal(null, CodexPromptProtocol::prompt_response($pendingPermissions, ['option' => 3]), 'permissions approval rejects a decline decision (only accept/acceptForSession are valid results for this method)');

// ===========================================================================
// MCP elicitation (mcpServer/elicitation/request) and the server-request
// classifier. Intent: every server request that carries an id gets exactly one
// decision - hold a prompt, reply at once, or answer with a JSON-RPC error - so
// app-server is never left waiting on something nobody can answer.
// ===========================================================================

const ELICIT = 'mcpServer/elicitation/request';

/** @param array<string,mixed> $extra */
function elicit_params(string $mode, array $extra = []): array
{
    return array_merge(['threadId' => 'th-1', 'serverName' => 'docs', 'mode' => $mode, 'message' => 'Please provide details'], $extra);
}

/** @param array<string,mixed> $properties @param list<string> $required @return array<string,mixed> */
function form_params(array $properties, array $required = []): array
{
    return elicit_params('form', ['requestedSchema' => ['type' => 'object', 'properties' => $properties, 'required' => $required]]);
}

/** @param array<string,mixed> $params @return array<string,mixed> the pending record the bridge would hold */
function elicit_pending(array $params): array
{
    return ['request_id' => 900, 'method' => ELICIT, 'params' => $params, 'prompt' => CodexPromptProtocol::normalize_prompt(ELICIT, $params)];
}

/** @param array<string,mixed> $properties @param list<string> $required @return array<string,mixed> */
function form_pending(array $properties, array $required = []): array
{
    return elicit_pending(form_params($properties, $required));
}

/** The accepted content as a key-sorted array, or null when the result is not an accept. @return array<string,mixed>|null */
function accepted_content(?array $result): ?array
{
    if ($result === null || ($result['action'] ?? null) !== 'accept' || !is_object($result['content'] ?? null)) return null;
    $content = (array)$result['content'];
    ksort($content);
    return $content;
}

// --- classify_server_request(): methods answered with a held prompt ---

foreach (['item/commandExecution/requestApproval', 'item/fileChange/requestApproval', 'item/permissions/requestApproval', 'item/tool/requestUserInput'] as $promptMethod) {
    assert_equal(['action' => 'prompt'], CodexPromptProtocol::classify_server_request($promptMethod, ['threadId' => 'th-1']), "{$promptMethod} is held as a prompt");
}

assert_equal(['action' => 'prompt'], CodexPromptProtocol::classify_server_request(ELICIT, elicit_params('url', ['url' => 'https://example.com/auth', 'elicitationId' => 'e1'])), 'a url-mode elicitation is held as a prompt');
assert_equal(['action' => 'prompt'], CodexPromptProtocol::classify_server_request(ELICIT, form_params([])), 'a form with no properties is held as a prompt');
assert_equal(['action' => 'prompt'], CodexPromptProtocol::classify_server_request(ELICIT, form_params([
    'name' => ['type' => 'string', 'title' => 'Name', 'minLength' => 1, 'maxLength' => 20],
    'age' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 150],
    'ratio' => ['type' => 'number'],
    'ok' => ['type' => 'boolean'],
    'plain' => ['type' => 'string', 'enum' => ['a', 'b']],
    'legacy' => ['type' => 'string', 'enum' => ['a', 'b'], 'enumNames' => ['A', 'B']],
    'titled' => ['type' => 'string', 'oneOf' => [['const' => 'a', 'title' => 'A'], ['const' => 'b', 'title' => 'B']]],
    'multi' => ['type' => 'array', 'items' => ['enum' => ['x', 'y']], 'minItems' => 1, 'maxItems' => 2],
    'multiTitled' => ['type' => 'array', 'items' => ['anyOf' => [['const' => 'x', 'title' => 'X'], ['const' => 'y', 'title' => 'Y']]]],
], ['name'])), 'a form holding only supported field shapes (string, integer, number, boolean, enum, titled and legacy enum, multi-select) is held as a prompt');

// --- classify_server_request(): elicitations answered at once with decline ---

foreach (['openai/userVerification', 'openai/form', 'openaiForm', 'something/new', ''] as $mode) {
    $classified = CodexPromptProtocol::classify_server_request(ELICIT, elicit_params($mode));
    assert_equal('reply', $classified['action'] ?? null, "elicitation mode '{$mode}' is answered at once");
    assert_equal(['action' => 'decline'], $classified['result'] ?? null, "elicitation mode '{$mode}' is declined");
    assert_true(is_string($classified['note'] ?? null) && $classified['note'] !== '', "elicitation mode '{$mode}' carries a note");
    assert_contains(ELICIT, (string)($classified['note'] ?? ''), "the note for mode '{$mode}' names the method");
    assert_contains('docs', (string)($classified['note'] ?? ''), "the note for mode '{$mode}' names the MCP server");
    assert_true(!str_contains((string)($classified['note'] ?? ''), "\n"), "the note for mode '{$mode}' is one line");
}

$noMode = elicit_params('form');
unset($noMode['mode']);
assert_equal('reply', CodexPromptProtocol::classify_server_request(ELICIT, $noMode)['action'] ?? null, 'an elicitation with no mode at all is declined');

$formNoSchema = elicit_params('form');
assert_equal(['action' => 'decline'], CodexPromptProtocol::classify_server_request(ELICIT, $formNoSchema)['result'] ?? null, 'a form with no requestedSchema is declined');
assert_equal(['action' => 'decline'], CodexPromptProtocol::classify_server_request(ELICIT, elicit_params('form', ['requestedSchema' => 'nope']))['result'] ?? null, 'a form whose requestedSchema is not an object is declined');
assert_equal(['action' => 'decline'], CodexPromptProtocol::classify_server_request(ELICIT, elicit_params('form', ['requestedSchema' => ['type' => 'object', 'properties' => 'nope']]))['result'] ?? null, 'a form whose properties are not an object is declined');
assert_equal(['action' => 'decline'], CodexPromptProtocol::classify_server_request(ELICIT, form_params(['x' => 'not-a-schema']))['result'] ?? null, 'a property whose schema is not an object is declined');

$unsupportedShapes = [
    'nested object' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
    'array of objects' => ['type' => 'array', 'items' => ['type' => 'object']],
    'unknown type' => ['type' => 'null'],
    'invented type' => ['type' => 'color'],
];
foreach ($unsupportedShapes as $label => $shape) {
    $classified = CodexPromptProtocol::classify_server_request(ELICIT, form_params(['ok' => ['type' => 'string'], 'bad' => $shape]));
    assert_equal('reply', $classified['action'] ?? null, "a form with a {$label} property is answered at once, even beside supported ones");
    assert_equal(['action' => 'decline'], $classified['result'] ?? null, "a form with a {$label} property is declined");
}

// --- classify_server_request(): every other method is a JSON-RPC error ---

foreach (['item/tool/call', 'account/chatgptAuthTokens/refresh', 'attestation/generate', 'applyPatchApproval', 'execCommandApproval', 'totally/unknown'] as $otherMethod) {
    $classified = CodexPromptProtocol::classify_server_request($otherMethod, ['threadId' => 'th-1']);
    assert_equal('error', $classified['action'] ?? null, "{$otherMethod} is answered with an error");
    assert_equal(-32601, $classified['code'] ?? null, "{$otherMethod} uses code -32601 (method not found)");
    assert_contains($otherMethod, (string)($classified['message'] ?? ''), "the error message for {$otherMethod} names the method");
    assert_contains($otherMethod, (string)($classified['note'] ?? ''), "the note for {$otherMethod} names the method");
    assert_true(!isset($classified['result']), "{$otherMethod} has no result to send");
}
$emptyMethod = CodexPromptProtocol::classify_server_request('', []);
assert_equal('error', $emptyMethod['action'] ?? null, 'an empty method name is answered with an error');
assert_equal(-32601, $emptyMethod['code'] ?? null, 'an empty method name uses code -32601');
assert_true(is_string($emptyMethod['message'] ?? null) && is_string($emptyMethod['note'] ?? null), 'an empty method name still carries a message and a note');

// --- normalize_prompt(): elicitation url mode and empty form (permission shape) ---

$urlParams = elicit_params('url', ['message' => 'Sign in to Docs', 'url' => 'https://example.com/auth', 'elicitationId' => 'e1']);
$urlPrompt = CodexPromptProtocol::normalize_prompt(ELICIT, $urlParams);
assert_equal('permission', $urlPrompt['tool_name'], 'a url elicitation is a permission prompt');
assert_equal('Sign in to Docs', $urlPrompt['question'], 'a url elicitation asks the request message');
assert_equal('docs: https://example.com/auth', $urlPrompt['context'], 'a url elicitation context is "<server>: <url>"');
assert_equal([['number' => 1, 'label' => 'Accept'], ['number' => 2, 'label' => 'Decline'], ['number' => 3, 'label' => 'Cancel']], $urlPrompt['options'], 'a url elicitation offers Accept, Decline, Cancel');
assert_equal(false, $urlPrompt['multi_question'], 'a url elicitation is not multi_question');
assert_equal($urlParams, $urlPrompt['tool_input'], 'a url elicitation keeps the raw params as tool_input');

$emptyForm = CodexPromptProtocol::normalize_prompt(ELICIT, form_params([]));
assert_equal('permission', $emptyForm['tool_name'], 'a form with no properties is a permission prompt');
assert_equal('Please provide details', $emptyForm['question'], 'an empty form asks the request message');
assert_equal('docs', $emptyForm['context'], 'an empty form context is just the server name');
assert_equal([['number' => 1, 'label' => 'Accept'], ['number' => 2, 'label' => 'Decline'], ['number' => 3, 'label' => 'Cancel']], $emptyForm['options'], 'an empty form offers Accept, Decline, Cancel');
assert_equal(false, $emptyForm['multi_question'], 'an empty form is not multi_question');

// --- normalize_prompt(): elicitation form with properties (question shape) ---

$singleEnum = CodexPromptProtocol::normalize_prompt(ELICIT, form_params([
    'env' => ['type' => 'string', 'title' => 'Environment', 'description' => 'Where to deploy', 'enum' => ['stage', 'prod']],
]));
assert_equal('question', $singleEnum['tool_name'], 'a form with properties is a question prompt');
assert_equal('Please provide details', $singleEnum['question'], 'a form prompt asks the request message');
assert_equal('docs', $singleEnum['context'], 'a form prompt context is the server name');
assert_equal(false, $singleEnum['multi_question'], 'a one-property form is not multi_question');
assert_equal(1, count($singleEnum['tool_input']['questions']), 'a one-property form has one question');
$q = $singleEnum['tool_input']['questions'][0];
assert_equal('Environment', $q['header'], 'the header is the property title');
assert_equal('Environment: Where to deploy', $q['question'], 'the question is "<title>: <description>"');
assert_equal([['label' => 'stage'], ['label' => 'prod']], $q['options'], 'a plain enum uses the raw strings as labels');
assert_equal(false, $q['multiSelect'] ?? false, 'a single-select enum is not multiSelect');
assert_equal(false, $q['custom'], 'an enum takes no free text');
assert_equal([['number' => 1, 'label' => 'stage'], ['number' => 2, 'label' => 'prod']], $singleEnum['options'], 'the top-level options are the first question\'s options, numbered from 1');

$titledForm = CodexPromptProtocol::normalize_prompt(ELICIT, form_params([
    'size' => ['type' => 'string', 'oneOf' => [['const' => 's', 'title' => 'Small'], ['const' => 'l', 'title' => 'Large']]],
    'tone' => ['type' => 'string', 'enum' => ['fm', 'cs'], 'enumNames' => ['Formal', 'Casual']],
]));
assert_equal([['label' => 'Small'], ['label' => 'Large']], $titledForm['tool_input']['questions'][0]['options'], 'a titled enum shows the const titles as labels');
assert_equal([['label' => 'Formal'], ['label' => 'Casual']], $titledForm['tool_input']['questions'][1]['options'], 'a legacy enumNames enum shows the names as labels');
assert_equal('size', $titledForm['tool_input']['questions'][0]['header'], 'with no title the header is the property key');
assert_equal('size', $titledForm['tool_input']['questions'][0]['question'], 'with no title or description the question is the property key');
assert_equal(true, $titledForm['multi_question'], 'a two-property form is multi_question');
assert_equal([['number' => 1, 'label' => 'Small'], ['number' => 2, 'label' => 'Large']], $titledForm['options'], 'the top-level options come from the first question only');

$multiForm = CodexPromptProtocol::normalize_prompt(ELICIT, form_params([
    'tags' => ['type' => 'array', 'items' => ['enum' => ['x', 'y', 'z']]],
    'tiers' => ['type' => 'array', 'items' => ['anyOf' => [['const' => 'g', 'title' => 'Gold'], ['const' => 'b', 'title' => 'Bronze']]]],
]));
assert_equal([['label' => 'x'], ['label' => 'y'], ['label' => 'z']], $multiForm['tool_input']['questions'][0]['options'], 'a multi-select enum lists its raw strings');
assert_equal(true, $multiForm['tool_input']['questions'][0]['multiSelect'] ?? false, 'an array enum is multiSelect');
assert_equal(false, $multiForm['tool_input']['questions'][0]['custom'], 'a multi-select takes no free text');
assert_equal([['label' => 'Gold'], ['label' => 'Bronze']], $multiForm['tool_input']['questions'][1]['options'], 'a titled multi-select shows the const titles');
assert_equal(true, $multiForm['tool_input']['questions'][1]['multiSelect'] ?? false, 'a titled array enum is multiSelect');

$mixedForm = CodexPromptProtocol::normalize_prompt(ELICIT, form_params([
    'ok' => ['type' => 'boolean', 'title' => 'Proceed'],
    'note' => ['type' => 'string', 'description' => 'Anything to add'],
    'count' => ['type' => 'integer', 'title' => 'How many'],
    'ratio' => ['type' => 'number'],
]));
$mq = $mixedForm['tool_input']['questions'];
assert_equal(4, count($mq), 'a four-property form has four questions');
assert_equal(['Proceed', 'note', 'How many', 'ratio'], array_column($mq, 'header'), 'the questions follow the schema order');
assert_equal([['label' => 'Yes'], ['label' => 'No']], $mq[0]['options'], 'a boolean offers Yes and No');
assert_equal(false, $mq[0]['custom'], 'a boolean takes no free text');
assert_equal('note: Anything to add', $mq[1]['question'], 'with a description and no title the question is "<key>: <description>"');
assert_equal([], $mq[1]['options'] ?? [], 'a string has no options');
assert_equal(true, $mq[1]['custom'], 'a string takes free text');
assert_equal([], $mq[2]['options'] ?? [], 'an integer has no options');
assert_equal(true, $mq[2]['custom'], 'an integer takes free text');
assert_equal([], $mq[3]['options'] ?? [], 'a number has no options');
assert_equal(true, $mq[3]['custom'], 'a number takes free text');
assert_equal([['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']], $mixedForm['options'], 'a first-question boolean gives Yes/No as the top-level options');

$textFirst = CodexPromptProtocol::normalize_prompt(ELICIT, form_params(['note' => ['type' => 'string'], 'ok' => ['type' => 'boolean']]));
assert_equal([], $textFirst['options'], 'a first-question free-text property gives no top-level options');

// --- prompt_response(): elicitation, permission shape (url or empty form) ---

foreach (['url' => elicit_pending($urlParams), 'empty form' => elicit_pending(form_params([]))] as $label => $pendingPermission) {
    $accepted = CodexPromptProtocol::prompt_response($pendingPermission, ['option' => 1]);
    assert_equal('{"action":"accept","content":{}}', json_encode($accepted), "{$label}: option 1 accepts with an empty content object");
    assert_equal(['action' => 'decline'], CodexPromptProtocol::prompt_response($pendingPermission, ['option' => 2]), "{$label}: option 2 declines");
    assert_equal(['action' => 'cancel'], CodexPromptProtocol::prompt_response($pendingPermission, ['option' => 3]), "{$label}: option 3 cancels");
    assert_equal(null, CodexPromptProtocol::prompt_response($pendingPermission, ['option' => 4]), "{$label}: an option past 3 is rejected");
    assert_equal(null, CodexPromptProtocol::prompt_response($pendingPermission, ['option' => 0]), "{$label}: option 0 is rejected");
    assert_equal(null, CodexPromptProtocol::prompt_response($pendingPermission, []), "{$label}: no option is rejected");
}

// --- prompt_response(): elicitation form, accepted values ---

$allTypes = form_pending([
    'env' => ['type' => 'string', 'enum' => ['stage', 'prod']],
    'size' => ['type' => 'string', 'oneOf' => [['const' => 's', 'title' => 'Small'], ['const' => 'l', 'title' => 'Large']]],
    'tone' => ['type' => 'string', 'enum' => ['fm', 'cs'], 'enumNames' => ['Formal', 'Casual']],
    'tags' => ['type' => 'array', 'items' => ['enum' => ['x', 'y', 'z']]],
    'tiers' => ['type' => 'array', 'items' => ['anyOf' => [['const' => 'g', 'title' => 'Gold'], ['const' => 'b', 'title' => 'Bronze']]]],
    'ok' => ['type' => 'boolean'],
    'off' => ['type' => 'boolean'],
    'note' => ['type' => 'string'],
    'count' => ['type' => 'integer'],
    'ratio' => ['type' => 'number'],
]);
$allAccepted = CodexPromptProtocol::prompt_response($allTypes, ['answers' => [2, 1, 2, [1, 3], [2, 1], 1, 2, ['text' => 'hello'], ['text' => '42'], ['text' => '2.5']]]);
assert_equal('accept', $allAccepted['action'] ?? null, 'a fully answered form is accepted');
$content = (array)($allAccepted['content'] ?? new stdClass());
assert_equal('prod', $content['env'] ?? null, 'a single enum answer resolves to the enum string');
assert_equal('s', $content['size'] ?? null, 'a titled enum answer resolves to the const, not the title');
assert_equal('cs', $content['tone'] ?? null, 'a legacy enumNames answer resolves to the enum string, not the name');
assert_equal(['x', 'z'], $content['tags'] ?? null, 'a multi-select answer resolves to the list of strings in pick order');
assert_equal(['b', 'g'], $content['tiers'] ?? null, 'a titled multi-select answer resolves to the consts');
assert_equal(true, $content['ok'] ?? null, 'Yes resolves to true');
assert_equal(false, $content['off'] ?? null, 'No resolves to false');
assert_equal('hello', $content['note'] ?? null, 'a string answer is the text');
assert_equal(42, $content['count'] ?? null, 'an integer answer is an int');
assert_equal(2.5, $content['ratio'] ?? null, 'a number answer is a float when fractional');
assert_equal(10, count($content), 'every answered property appears in the content');

$wholeNumber = accepted_content(CodexPromptProtocol::prompt_response(form_pending(['n' => ['type' => 'number']]), ['answers' => [['text' => '3']]]));
assert_true(is_array($wholeNumber) && (is_int($wholeNumber['n'] ?? null) || is_float($wholeNumber['n'] ?? null)) && $wholeNumber['n'] == 3, 'a whole-number text for a number property parses to 3');

// --- prompt_response(): required, optional and unanswered ---

$reqOpt = form_pending(['a' => ['type' => 'string'], 'b' => ['type' => 'string']], ['a']);
assert_equal(['a' => 'x'], accepted_content(CodexPromptProtocol::prompt_response($reqOpt, ['answers' => [['text' => 'x']]])), 'an unanswered optional property is omitted');
assert_equal(['a' => 'x'], accepted_content(CodexPromptProtocol::prompt_response($reqOpt, ['answers' => [['text' => 'x'], null]])), 'an explicit null for an optional property omits it');
assert_equal(null, CodexPromptProtocol::prompt_response($reqOpt, ['answers' => [null, ['text' => 'y']]]), 'an unanswered required property makes the whole answer null');
assert_equal(null, CodexPromptProtocol::prompt_response($reqOpt, ['answers' => []]), 'no answers at all for a form with a required property is null');
assert_equal([], accepted_content(CodexPromptProtocol::prompt_response(form_pending(['a' => ['type' => 'string']]), ['answers' => []])), 'a form whose properties are all optional accepts with no values');
assert_equal(null, CodexPromptProtocol::prompt_response($reqOpt, ['option' => 1]), 'an option-only answer for a form is null');
assert_equal(null, CodexPromptProtocol::prompt_response($allTypes, ['option' => 1]), 'an option-only answer for a larger form is null');

// --- prompt_response(): violations return null ---

$enumForm = form_pending(['env' => ['type' => 'string', 'enum' => ['stage', 'prod']]], ['env']);
assert_equal(['env' => 'stage'], accepted_content(CodexPromptProtocol::prompt_response($enumForm, ['answers' => [1]])), 'the lowest valid ordinal is accepted');
assert_equal(null, CodexPromptProtocol::prompt_response($enumForm, ['answers' => [3]]), 'an ordinal past the last option is null');
assert_equal(null, CodexPromptProtocol::prompt_response($enumForm, ['answers' => [0]]), 'ordinal 0 is null');
assert_equal(null, CodexPromptProtocol::prompt_response($enumForm, ['answers' => [-1]]), 'a negative ordinal is null');
assert_equal(null, CodexPromptProtocol::prompt_response($enumForm, ['answers' => [[1]]]), 'a list of picks for a single-select is null');

$multiLimits = form_pending(['t' => ['type' => 'array', 'items' => ['enum' => ['x', 'y', 'z']], 'minItems' => 2, 'maxItems' => 2]]);
assert_equal(['t' => ['x', 'z']], accepted_content(CodexPromptProtocol::prompt_response($multiLimits, ['answers' => [[1, 3]]])), 'a multi-select with exactly minItems and maxItems picks is accepted');
assert_equal(null, CodexPromptProtocol::prompt_response($multiLimits, ['answers' => [[1]]]), 'fewer than minItems picks is null');
assert_equal(null, CodexPromptProtocol::prompt_response($multiLimits, ['answers' => [[1, 2, 3]]]), 'more than maxItems picks is null');
assert_equal(null, CodexPromptProtocol::prompt_response($multiLimits, ['answers' => [[1, 4]]]), 'an out-of-range ordinal inside a multi-select is null');

$numbers = form_pending(['n' => ['type' => 'number', 'minimum' => 1, 'maximum' => 10]], ['n']);
assert_equal(['n' => 1], accepted_content(CodexPromptProtocol::prompt_response($numbers, ['answers' => [['text' => '1']]])), 'a number equal to the minimum is accepted');
assert_equal(['n' => 10], accepted_content(CodexPromptProtocol::prompt_response($numbers, ['answers' => [['text' => '10']]])), 'a number equal to the maximum is accepted');
assert_equal(null, CodexPromptProtocol::prompt_response($numbers, ['answers' => [['text' => '0.5']]]), 'a number below the minimum is null');
assert_equal(null, CodexPromptProtocol::prompt_response($numbers, ['answers' => [['text' => '11']]]), 'a number above the maximum is null');
assert_equal(null, CodexPromptProtocol::prompt_response($numbers, ['answers' => [['text' => 'abc']]]), 'a non-numeric number is null');
assert_equal(null, CodexPromptProtocol::prompt_response($numbers, ['answers' => [['text' => '5 apples']]]), 'a number with trailing text is null');

$integers = form_pending(['i' => ['type' => 'integer', 'minimum' => 0]], ['i']);
assert_equal(['i' => 7], accepted_content(CodexPromptProtocol::prompt_response($integers, ['answers' => [['text' => '7']]])), 'an integer property takes a whole number as an int');
assert_equal(null, CodexPromptProtocol::prompt_response($integers, ['answers' => [['text' => '2.5']]]), 'an integer property rejects a fractional number');
assert_equal(null, CodexPromptProtocol::prompt_response($integers, ['answers' => [['text' => '-1']]]), 'an integer below the minimum is null');
assert_equal(null, CodexPromptProtocol::prompt_response($integers, ['answers' => [['text' => 'x']]]), 'a non-numeric integer is null');

$strings = form_pending(['s' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 4]], ['s']);
assert_equal(['s' => 'ab'], accepted_content(CodexPromptProtocol::prompt_response($strings, ['answers' => [['text' => 'ab']]])), 'a string at minLength is accepted');
assert_equal(['s' => 'abcd'], accepted_content(CodexPromptProtocol::prompt_response($strings, ['answers' => [['text' => 'abcd']]])), 'a string at maxLength is accepted');
assert_equal(null, CodexPromptProtocol::prompt_response($strings, ['answers' => [['text' => 'a']]]), 'a string shorter than minLength is null');
assert_equal(null, CodexPromptProtocol::prompt_response($strings, ['answers' => [['text' => 'abcde']]]), 'a string longer than maxLength is null');

// --- the other four methods are unchanged by the elicitation support ---

assert_equal(['decision' => 'accept'], CodexPromptProtocol::prompt_response($pendingCommand, ['option' => 1]), 'command approval still maps option 1 to accept after the elicitation support');
assert_equal(['Staging'], CodexPromptProtocol::prompt_response($pendingSingle, ['answers' => [1]])['answers']->q1['answers'] ?? null, 'requestUserInput still resolves labels after the elicitation support');

echo "Codex prompt protocol tests passed.\n";
test_exit();
