<?php

declare(strict_types=1);

namespace App\Mcp;

use App\AgentClient;

/** The JSON-RPC 2.0 layer of the MCP gateway: framing, initialize/ping/tools/list and tools/call. */
final class McpServer
{
    private const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const DEFAULT_VERSION = '2025-06-18';
    private const VERSION = '1.0.0';

    private \Closure $hostCall;

    private const WRITE_TIMEOUT = 30.0;
    private const UNCONFIRMED = 'The host did not confirm the write; it may have happened. Check get_session before retrying.';
    private const AUDIT_UNAVAILABLE = 'Write audit unavailable; nothing was sent';
    private const RATE_LIMITED = 'Write rate limit reached; try again later';

    private const INSTRUCTIONS_READ = 'Use the sessioneer tools to read tracked agent sessions, the sessioneer CLI reference and the AI workflow docs.';
    private const INSTRUCTIONS_WRITE = 'Use the sessioneer tools to read tracked agent sessions, the sessioneer CLI reference and the AI workflow docs; when allowed, message, answer, start, resume, wake, rotate and stop sessions.';

    private bool $writeEffective;

    /** @param callable(array<string, mixed>):array<string, mixed>|null $hostCall
     * @param string $scope the scope stored on the caller's token; $client the first 8 characters of its OAuth client id
     */
    public function __construct(?callable $hostCall = null, string $scope = 'sessions:read', private readonly string $client = '')
    {
        // The gate is applied on every request, so closing it takes write away from tokens already granted it.
        $this->writeEffective = McpConfig::write_enabled() && in_array('sessions:write', explode(' ', $scope), true);
        $this->hostCall = \Closure::fromCallable($hostCall ?? static fn(array $request): array => AgentClient::agent_call_bounded($request, ($request['action'] ?? null) === 'mcp_write' ? self::WRITE_TIMEOUT : 10.0));
    }

    /** @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public function handle(string $raw, array $server): array
    {
        $version = $server['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
        if (is_string($version) && $version !== '' && !in_array($version, self::SUPPORTED_VERSIONS, true)) {
            return ['_http' => 400, 'jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Unsupported protocol version']];
        }

        try {
            $message = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::error(null, -32700, 'Parse error');
        }
        if (!is_array($message) || ($message !== [] && array_is_list($message))) {
            return self::error(null, -32600, 'Invalid Request');
        }
        if (($message['jsonrpc'] ?? null) !== '2.0') {
            return self::error(self::id_of($message), -32600, 'Invalid Request');
        }
        if (array_key_exists('result', $message) || array_key_exists('error', $message)) {
            return ['_http' => 202];
        }
        if (!array_key_exists('id', $message)) {
            return ['_http' => 202];
        }
        $method = $message['method'] ?? null;
        if (!is_string($method)) {
            return self::error(self::id_of($message), -32600, 'Invalid Request');
        }

        return $this->dispatch($message['id'], $method, $message);
    }

    /** @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function dispatch(mixed $id, string $method, array $message): array
    {
        return match ($method) {
            'initialize' => self::result($id, $this->initialize($message)),
            'ping' => self::result($id, []),
            'tools/list' => self::result($id, ['tools' => McpTools::definitions($this->writeEffective)]),
            'tools/call' => $this->tools_call($id, $message),
            default => self::error($id, -32601, 'Method not found'),
        };
    }

    /** @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function initialize(array $message): array
    {
        $params = $message['params'] ?? null;
        $requested = is_array($params) ? ($params['protocolVersion'] ?? null) : null;
        $protocolVersion = is_string($requested) && in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::DEFAULT_VERSION;
        return [
            'protocolVersion' => $protocolVersion,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'sessioneer', 'version' => self::VERSION],
            'instructions' => McpConfig::write_enabled() ? self::INSTRUCTIONS_WRITE : self::INSTRUCTIONS_READ,
        ];
    }

    /** @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function tools_call(mixed $id, array $message): array
    {
        $params = $message['params'] ?? null;
        if (!is_array($params)) {
            return self::error($id, -32602, 'Invalid params: a tool name is required');
        }
        $name = $params['name'] ?? null;
        if (!is_string($name)) {
            return self::error($id, -32602, 'Invalid params: a tool name is required');
        }
        $write = in_array($name, McpTools::WRITE_NAMES, true);
        if (!in_array($name, McpTools::NAMES, true) && !($write && $this->writeEffective)) {
            return self::error($id, -32602, 'Unknown tool');
        }
        $arguments = $params['arguments'] ?? [];
        $invalid = McpTools::validate($name, $arguments);
        if ($invalid !== null) {
            return self::error($id, -32602, $invalid);
        }
        $args = is_array($arguments) ? $arguments : [];
        if ($write) {
            return $this->write_call($id, $name, $args);
        }
        return self::result($id, self::envelope($this->host(['action' => 'mcp_read', 'tool' => $name, 'args' => $args])));
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function host(array $request): ?array
    {
        try {
            return ($this->hostCall)($request);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function write_call(mixed $id, string $name, array $args): array
    {
        $now = time();
        $run = in_array($name, McpRunTools::NAMES, true);
        $text = $args['message'] ?? $args['prompt'] ?? $args['text'] ?? null;
        $audit = [
            'at' => $now,
            'client' => $this->client,
            'tool' => $name,
            'target' => $run ? McpRunTools::audit_target($name, $args) : (string)$args['target'],
            'option' => is_int($args['option'] ?? null) ? $args['option'] : null,
            'label' => is_string($args['expected_label'] ?? null) ? mb_substr($args['expected_label'], 0, 200) : null,
            'answers' => is_array($args['answers'] ?? null) ? count($args['answers']) : null,
            'text_chars' => is_string($text) ? mb_strlen($text) : null,
            'params' => $run ? McpRunTools::audit_params($args) : null,
            'outcome' => 'rate_limited',
            'detail' => self::RATE_LIMITED,
        ];
        if (!OAuthStore::reserve_write($now)) {
            self::audit($audit);
            return self::result($id, [
                'content' => [['type' => 'text', 'text' => self::RATE_LIMITED]],
                'structuredContent' => ['ok' => false, 'message' => self::RATE_LIMITED],
                'isError' => true,
            ]);
        }
        try {
            $auditId = OAuthStore::audit_write(['outcome' => 'pending', 'detail' => null] + $audit);
        } catch (\Throwable $e) {
            error_log('MCP write audit failed: ' . $e::class);
            return self::result($id, [
                'content' => [['type' => 'text', 'text' => self::AUDIT_UNAVAILABLE]],
                'structuredContent' => ['ok' => false, 'message' => self::AUDIT_UNAVAILABLE],
                'isError' => true,
            ]);
        }
        $reply = $this->host(['action' => 'mcp_write', 'tool' => $name, 'args' => $args, 'client' => $this->client]);
        $hasMessage = is_array($reply) && is_string($reply['message'] ?? null);
        $outcome = match (true) {
            is_array($reply) && ($reply['ok'] ?? null) === true => 'ok',
            is_array($reply) && ($reply['ok'] ?? null) === false && $hasMessage => 'refused',
            default => 'unavailable',
        };
        try {
            OAuthStore::audit_finish($auditId, $outcome, $outcome !== 'unavailable' && $hasMessage ? mb_substr((string)$reply['message'], 0, 200) : null);
        } catch (\Throwable $e) {
            error_log('MCP write audit failed: ' . $e::class);
            if (McpConfig::debug()) throw $e;
        }
        return self::result($id, self::envelope($reply, self::UNCONFIRMED));
    }

    /** @param array<string, mixed> $row */
    private static function audit(array $row): void
    {
        try {
            OAuthStore::audit_write($row);
        } catch (\Throwable $e) {
            error_log('MCP write audit failed: ' . $e::class);
            if (McpConfig::debug()) throw $e;
        }
    }

    /** @param array<string, mixed>|null $reply
     * @param string|null $unconfirmed the text for a write the host did not confirm; null for a read
     * @return array<string, mixed>
     */
    private static function envelope(?array $reply, ?string $unconfirmed = null): array
    {
        // A bare {ok: false} is AgentClient's transport failure; a host refusal carries a message.
        $hostRefusal = is_array($reply) && ($reply['ok'] ?? null) === false && is_string($reply['message'] ?? null);
        if (!$hostRefusal && (!is_array($reply) || ($reply['ok'] ?? null) !== true)) {
            if ($unconfirmed !== null) {
                return [
                    'content' => [['type' => 'text', 'text' => $unconfirmed]],
                    'structuredContent' => ['ok' => false, 'message' => $unconfirmed],
                    'isError' => true,
                ];
            }
            return [
                'content' => [['type' => 'text', 'text' => 'Sessioneer host agent is unavailable']],
                'structuredContent' => ['ok' => false],
                'isError' => true,
            ];
        }
        return [
            'content' => [['type' => 'text', 'text' => json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'structuredContent' => $reply,
            'isError' => $hostRefusal,
        ];
    }

    /** @param array<string, mixed> $message */
    private static function id_of(array $message): mixed
    {
        $id = $message['id'] ?? null;
        return is_string($id) || is_int($id) ? $id : null;
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function result(mixed $id, array $result): array
    {
        return ['_http' => 200, 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['_http' => 200, 'jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
