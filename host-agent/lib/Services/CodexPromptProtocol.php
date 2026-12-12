<?php

declare(strict_types=1);

namespace HostAgent\Services;

/**
 * Pure, dependency-free translation between codex app-server's server-request
 * protocol (item/tool/requestUserInput, item/*RequestApproval,
 * mcpServer/elicitation/request) and Sessioneer's own blocked-prompt shape (BlockedPromptView/session.js's `question`/`options`/
 * `tool_input`/`prompt_questions` fields). Extracted out of
 * host-agent/codex_bridge.php - that script spawns a real
 * `codex app-server --stdio` process and binds a UNIX socket the instant it's
 * required, so these two functions had no way to be unit-tested while they
 * lived there as bare functions. classify_server_request() is the one decision
 * for any server request that carries an id: hold it as a prompt, answer it at
 * once, or refuse it with a JSON-RPC error, so app-server never waits on a
 * request nobody can answer. No behavior change from the original
 * normalize_prompt() side; prompt_response()'s item/tool/requestUserInput
 * branch is a real bug fix - see resolve_answer_texts()'s own docblock.
 */
final class CodexPromptProtocol
{
    public const ELICITATION = 'mcpServer/elicitation/request';

    private const PROMPT_METHODS = [
        'item/commandExecution/requestApproval',
        'item/fileChange/requestApproval',
        'item/permissions/requestApproval',
        'item/tool/requestUserInput',
    ];

    /**
     * Decides what the bridge does with a server request that carries an id:
     * `prompt` (hold it for a human), `reply` (answer `result` at once) or
     * `error` (answer a JSON-RPC error). `note` is a one-line text for the
     * session's last error and the bridge log. An elicitation the dashboard
     * cannot render (an OpenAI-specific mode, an unknown mode, a form with an
     * unsupported field) is declined rather than left to hang the turn.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function classify_server_request(string $method, array $params): array
    {
        if (in_array($method, self::PROMPT_METHODS, true)) {
            return ['action' => 'prompt'];
        }
        if ($method !== self::ELICITATION) {
            $name = self::one_line($method);
            return [
                'action' => 'error',
                'code' => -32601,
                'message' => "Unsupported server request: {$name}",
                'note' => "Codex sent {$name}, which Sessioneer cannot answer; replied with an error",
            ];
        }

        $mode = is_string($params['mode'] ?? null) ? $params['mode'] : '';
        if ($mode === 'url' || ($mode === 'form' && self::elicitation_fields($params) !== null)) {
            return ['action' => 'prompt'];
        }
        $server = self::one_line((string)(is_string($params['serverName'] ?? null) ? $params['serverName'] : ''));
        return [
            'action' => 'reply',
            'result' => ['action' => 'decline'],
            'note' => 'Declined ' . self::ELICITATION . " from MCP server {$server}: mode '" . self::one_line($mode) . "' is not supported",
        ];
    }

    /**
     * Normalizes one codex app-server server-request into Sessioneer's blocked-
     * prompt shape. item/tool/requestUserInput (Codex's AskUserQuestion
     * equivalent) becomes tool_name 'question', carrying every question
     * (not just the first) in tool_input.questions for the multi-question
     * form to read; the three *RequestApproval methods become tool_name
     * 'permission' with the fixed four-option accept/acceptForSession/
     * decline/cancel menu. An MCP elicitation is a 'question' with one
     * question per schema property, or a 'permission' with Accept/Decline/
     * Cancel when it is a url request or a form with nothing to fill in.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function normalize_prompt(string $method, array $params): array
    {
        if ($method === self::ELICITATION) {
            return self::normalize_elicitation($params);
        }

        if ($method === 'item/tool/requestUserInput') {
            $questions = is_array($params['questions'] ?? null) ? $params['questions'] : [];
            $first = is_array($questions[0] ?? null) ? $questions[0] : [];
            $options = [];
            foreach (($first['options'] ?? []) as $index => $option) {
                if (is_array($option) && is_string($option['label'] ?? null)) {
                    $options[] = ['number' => $index + 1, 'label' => $option['label']];
                }
            }
            return [
                'tool_name' => 'question',
                'question' => (string)($first['question'] ?? 'Codex needs input'),
                'context' => '',
                'options' => $options,
                'multi_question' => count($questions) > 1,
                'is_folder_trust' => false,
                'tool_input' => ['questions' => $questions],
                'request_id' => (string)($params['itemId'] ?? ''),
            ];
        }

        $command = is_string($params['command'] ?? null) ? $params['command'] : '';
        $reason = is_string($params['reason'] ?? null) ? $params['reason'] : '';
        $question = $method === 'item/fileChange/requestApproval'
            ? 'Allow Codex to change files?'
            : ($method === 'item/permissions/requestApproval' ? 'Grant additional permissions?' : 'Allow Codex to run this command?');

        return [
            'tool_name' => 'permission',
            'question' => $question,
            'context' => $command !== '' ? $command : $reason,
            'options' => [
                ['number' => 1, 'label' => 'Allow once'],
                ['number' => 2, 'label' => 'Allow for session'],
                ['number' => 3, 'label' => 'Deny'],
                ['number' => 4, 'label' => 'Deny and stop'],
            ],
            'multi_question' => false,
            'is_folder_trust' => false,
            'tool_input' => $params,
            'request_id' => (string)($params['itemId'] ?? ''),
        ];
    }

    /**
     * Builds the JSON-RPC result codex_bridge.php sends back to app-server
     * for a pending server request, from the answers Sessioneer's frontend
     * collected. `$pending` is the bridge's own stored
     * {request_id, method, params, prompt} entry (see codex_bridge.php's
     * $pendingPrompts); `$answers` is whatever the client posted -
     * `['option' => int]` for a permission-type prompt, or
     * `['answers' => [...]]` for a question-type one (the shape
     * collectMultiQuestionAnswers() in public/js/common.js builds: one entry
     * per question, each an int ordinal, an array of int ordinals
     * (multi-select), or `{'text': '...'}`). An elicitation takes `['option' =>
     * int]` (url or empty form: 1 accept, 2 decline, 3 cancel) or `['answers' =>
     * [...]]` in schema property order; a violation of the schema returns null.
     *
     * @param array{request_id:int|string,method:string,params:array<string,mixed>,prompt:array<string,mixed>} $pending
     * @param array<string,mixed> $answers
     * @return array<string,mixed>|null
     */
    public static function prompt_response(array $pending, array $answers): ?array
    {
        $method = $pending['method'];
        if ($method === self::ELICITATION) {
            return self::elicitation_response($pending['params'], $answers);
        }
        if ($method === 'item/tool/requestUserInput') {
            $questions = is_array($pending['params']['questions'] ?? null) ? $pending['params']['questions'] : [];
            $supplied = is_array($answers['answers'] ?? null) ? $answers['answers'] : [];
            $mapped = [];
            foreach ($questions as $index => $question) {
                if (!is_array($question) || !is_string($question['id'] ?? null)) continue;
                $mapped[$question['id']] = ['answers' => self::resolve_answer_texts($question, $supplied[$index] ?? null)];
            }
            return ['answers' => (object)$mapped];
        }

        $decision = match ((int)($answers['option'] ?? 0)) {
            1 => 'accept',
            2 => 'acceptForSession',
            3 => 'decline',
            4 => 'cancel',
            default => null,
        };
        if ($decision === null) return null;

        if ($method === 'item/permissions/requestApproval') {
            if ($decision !== 'accept' && $decision !== 'acceptForSession') return null;
            return [
                'permissions' => $pending['params']['permissions'] ?? (object)[],
                'scope' => $decision === 'acceptForSession' ? 'session' : 'turn',
            ];
        }
        return ['decision' => $decision];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private static function normalize_elicitation(array $params): array
    {
        $server = is_string($params['serverName'] ?? null) ? $params['serverName'] : '';
        $message = is_string($params['message'] ?? null) ? $params['message'] : '';
        $fields = self::elicitation_fields($params);
        $base = [
            'question' => $message,
            'is_folder_trust' => false,
            'tool_input' => $params,
            'request_id' => is_string($params['elicitationId'] ?? null) ? $params['elicitationId'] : '',
        ];

        if ($fields === null || $fields === []) {
            $url = is_string($params['url'] ?? null) ? $params['url'] : '';
            return $base + [
                'tool_name' => 'permission',
                'context' => ($params['mode'] ?? null) === 'url' ? "{$server}: {$url}" : $server,
                'options' => [
                    ['number' => 1, 'label' => 'Accept'],
                    ['number' => 2, 'label' => 'Decline'],
                    ['number' => 3, 'label' => 'Cancel'],
                ],
                'multi_question' => false,
            ];
        }

        $questions = [];
        foreach ($fields as $field) {
            $text = $field['title'] ?? $field['key'];
            $options = [];
            foreach ($field['labels'] as $label) {
                $options[] = ['label' => $label];
            }
            $questions[] = [
                'header' => $field['title'] ?? $field['key'],
                'question' => $field['description'] !== null ? "{$text}: {$field['description']}" : $text,
                'options' => $options,
                'multiSelect' => $field['type'] === 'array',
                'custom' => $field['values'] === null && $field['type'] !== 'boolean',
            ];
        }
        $numbered = [];
        foreach ($questions[0]['options'] as $index => $option) {
            $numbered[] = ['number' => $index + 1, 'label' => $option['label']];
        }
        $base['tool_input']['questions'] = $questions;
        return $base + [
            'tool_name' => 'question',
            'context' => $server,
            'options' => $numbered,
            'multi_question' => count($questions) > 1,
        ];
    }

    /**
     * The one reading of an elicitation's requestedSchema, shared by the
     * classifier, the prompt and the answer so they cannot disagree. Null for
     * anything but a form whose schema is well formed and holds only supported
     * fields (string, number, integer, boolean, single or multi enum). `values`
     * is the answerable set for an enum (null otherwise), `labels` what the
     * human sees for each.
     *
     * @param array<string,mixed> $params
     * @return list<array{key:string,title:?string,description:?string,type:string,values:?list<string>,labels:list<string>,schema:array<string,mixed>,required:bool}>|null
     */
    private static function elicitation_fields(array $params): ?array
    {
        $schema = $params['requestedSchema'] ?? null;
        if (($params['mode'] ?? null) !== 'form' || !is_array($schema) || !is_array($schema['properties'] ?? null)) {
            return null;
        }
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        $fields = [];
        foreach ($schema['properties'] as $key => $property) {
            if (!is_array($property)) return null;
            $type = $property['type'] ?? null;
            $values = null;
            $labels = [];
            if ($type === 'array') {
                $items = $property['items'] ?? null;
                $choices = is_array($items) ? self::enum_choices($items, 'anyOf') : null;
                if ($choices === null) return null;
                [$values, $labels] = $choices;
            } elseif ($type === 'string') {
                if (isset($property['enum']) || isset($property['oneOf'])) {
                    $choices = self::enum_choices($property, 'oneOf');
                    if ($choices === null) return null;
                    [$values, $labels] = $choices;
                }
            } elseif ($type === 'boolean') {
                $labels = ['Yes', 'No'];
            } elseif ($type !== 'number' && $type !== 'integer') {
                return null;
            }

            $fields[] = [
                'key' => (string)$key,
                'title' => is_string($property['title'] ?? null) && $property['title'] !== '' ? $property['title'] : null,
                'description' => is_string($property['description'] ?? null) && $property['description'] !== '' ? $property['description'] : null,
                'type' => $type,
                'values' => $values,
                'labels' => $labels,
                'schema' => $property,
                'required' => in_array((string)$key, $required, true),
            ];
        }
        return $fields;
    }

    /**
     * Enum values and their display labels from either a plain `enum` (with
     * optional legacy `enumNames`) or a titled list of {const, title}.
     *
     * @param array<string,mixed> $schema
     * @return array{0:list<string>,1:list<string>}|null
     */
    private static function enum_choices(array $schema, string $titledKey): ?array
    {
        $values = [];
        $labels = [];
        if (is_array($schema['enum'] ?? null)) {
            $names = is_array($schema['enumNames'] ?? null) ? array_values($schema['enumNames']) : [];
            foreach (array_values($schema['enum']) as $index => $value) {
                if (!is_string($value)) return null;
                $values[] = $value;
                $labels[] = is_string($names[$index] ?? null) ? $names[$index] : $value;
            }
        } elseif (is_array($schema[$titledKey] ?? null)) {
            foreach ($schema[$titledKey] as $option) {
                if (!is_array($option) || !is_string($option['const'] ?? null)) return null;
                $values[] = $option['const'];
                $labels[] = is_string($option['title'] ?? null) ? $option['title'] : $option['const'];
            }
        }
        return $values === [] ? null : [$values, $labels];
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $answers
     * @return array<string,mixed>|null
     */
    private static function elicitation_response(array $params, array $answers): ?array
    {
        $fields = self::elicitation_fields($params);
        if ($fields === null || $fields === []) {
            return match ((int)($answers['option'] ?? 0)) {
                1 => ['action' => 'accept', 'content' => (object)[]],
                2 => ['action' => 'decline'],
                3 => ['action' => 'cancel'],
                default => null,
            };
        }
        if (!is_array($answers['answers'] ?? null)) return null;

        $content = [];
        foreach ($fields as $index => $field) {
            $answer = $answers['answers'][$index] ?? null;
            if ($answer === null) {
                if ($field['required']) return null;
                continue;
            }
            $value = self::elicitation_value($field, $answer);
            if ($value === null) return null;
            $content[$field['key']] = $value;
        }
        return ['action' => 'accept', 'content' => (object)$content];
    }

    /**
     * One field's submitted answer as the JSON value the schema asks for, or
     * null when it does not fit the schema.
     *
     * @return string|int|float|bool|list<string>|null
     * @param array{key:string,title:?string,description:?string,type:string,values:?list<string>,labels:list<string>,schema:array<string,mixed>,required:bool} $field
     */
    private static function elicitation_value(array $field, mixed $answer): string|int|float|bool|array|null
    {
        $schema = $field['schema'];

        if ($field['type'] === 'array') {
            if (!is_array($answer) || !array_is_list($answer)) return null;
            $picked = [];
            foreach ($answer as $ordinal) {
                $value = is_int($ordinal) ? ($field['values'][$ordinal - 1] ?? null) : null;
                if ($value === null) return null;
                $picked[] = $value;
            }
            if (is_int($schema['minItems'] ?? null) && count($picked) < $schema['minItems']) return null;
            if (is_int($schema['maxItems'] ?? null) && count($picked) > $schema['maxItems']) return null;
            return $picked;
        }

        if ($field['values'] !== null || $field['type'] === 'boolean') {
            if (!is_int($answer)) return null;
            return $field['type'] === 'boolean'
                ? ([1 => true, 2 => false][$answer] ?? null)
                : ($field['values'][$answer - 1] ?? null);
        }

        if (!is_array($answer) || !is_string($answer['text'] ?? null)) return null;
        $text = $answer['text'];

        if ($field['type'] === 'string') {
            $length = mb_strlen($text);
            if (is_int($schema['minLength'] ?? null) && $length < $schema['minLength']) return null;
            if (is_int($schema['maxLength'] ?? null) && $length > $schema['maxLength']) return null;
            return $text;
        }

        $text = trim($text);
        if (!is_numeric($text)) return null;
        $number = $text + 0;
        if (!is_finite((float)$number)) return null;
        if ($field['type'] === 'integer' && is_float($number)) {
            if ($number !== floor($number)) return null;
            $number = (int)$number;
        }
        if (is_numeric($schema['minimum'] ?? null) && $number < $schema['minimum']) return null;
        if (is_numeric($schema['maximum'] ?? null) && $number > $schema['maximum']) return null;
        return $number;
    }

    private static function one_line(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /**
     * Resolves one question's submitted answer to the real text app-server
     * expects, instead of the bug this replaces: the old bridge code did
     * `array_map('strval', $value)` over whatever the frontend sent, so a
     * selected option's 1-based ordinal (what collectMultiQuestionAnswers()
     * actually submits - see its own docblock in public/js/common.js) became
     * the literal string "1"/"2" instead of the option's real label text.
     * Free text happened to survive only by accident (strval() over
     * {text: "foo"} yields ["foo"]); that shape is now read explicitly
     * instead of relying on the coincidence.
     *
     * @param array<string,mixed> $question one of $pending['params']['questions']
     * @param mixed $value the submitted value for this question: an int
     *   ordinal (single-select), an array of int ordinals (multi-select -
     *   not reachable from Codex's own questions today since they never set
     *   multiSelect, but the frontend form supports it generically), a
     *   {'text': string} free-text shape, or null (no answer supplied)
     * @return array<int,string>
     */
    private static function resolve_answer_texts(array $question, mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $options = is_array($question['options'] ?? null) ? $question['options'] : [];

        if (is_array($value) && is_string($value['text'] ?? null)) {
            return [$value['text']];
        }

        if (is_array($value)) {
            $texts = [];
            foreach ($value as $ordinal) {
                $texts[] = self::resolve_option_label($options, $ordinal);
            }
            return $texts;
        }

        return [self::resolve_option_label($options, $value)];
    }

    /**
     * Looks up a 1-based option ordinal's label text. Never crashes on an
     * out-of-range index or a malformed/missing options array - falls back
     * defensively to the raw stringified ordinal so a shape mismatch still
     * produces SOME answer rather than throwing mid-turn.
     *
     * @param array<int,mixed> $options
     */
    private static function resolve_option_label(array $options, mixed $ordinal): string
    {
        if (is_numeric($ordinal)) {
            $index = (int)$ordinal - 1;
            $label = is_array($options[$index] ?? null) ? ($options[$index]['label'] ?? null) : null;
            if (is_string($label)) {
                return $label;
            }
        }

        return is_scalar($ordinal) ? (string)$ordinal : '';
    }
}
