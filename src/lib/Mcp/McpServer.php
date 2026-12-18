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

    /** @param callable(array<string, mixed>):array<string, mixed>|null $hostCall */
    public function __construct(?callable $hostCall = null)
    {
        $this->hostCall = \Closure::fromCallable($hostCall ?? static fn(array $request): array => AgentClient::agent_call_bounded($request, 10.0));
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
            'tools/list' => self::result($id, ['tools' => McpTools::definitions()]),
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
            'instructions' => 'Use the sessioneer tools to read tracked agent sessions.',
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
        if (!in_array($name, McpTools::NAMES, true)) {
            return self::error($id, -32602, 'Unknown tool');
        }
        $arguments = $params['arguments'] ?? [];
        $invalid = McpTools::validate($name, $arguments);
        if ($invalid !== null) {
            return self::error($id, -32602, $invalid);
        }
        $args = is_array($arguments) ? $arguments : [];
        try {
            $reply = ($this->hostCall)(['action' => 'mcp_read', 'tool' => $name, 'args' => $args]);
        } catch (\Throwable) {
            $reply = null;
        }
        // A bare {ok: false} is AgentClient's transport failure; a host refusal carries a message.
        $hostRefusal = is_array($reply) && ($reply['ok'] ?? null) === false && is_string($reply['message'] ?? null);
        if (!$hostRefusal && (!is_array($reply) || ($reply['ok'] ?? null) !== true)) {
            return self::result($id, [
                'content' => [['type' => 'text', 'text' => 'Sessioneer host agent is unavailable']],
                'structuredContent' => ['ok' => false],
                'isError' => true,
            ]);
        }
        return self::result($id, [
            'content' => [['type' => 'text', 'text' => json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'structuredContent' => $reply,
            'isError' => $hostRefusal,
        ]);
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
