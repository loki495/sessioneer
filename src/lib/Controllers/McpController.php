<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Mcp\McpConfig;
use App\Mcp\McpServer;
use App\Mcp\OAuthServer;
use App\Mcp\OAuthStore;

/** The POST /mcp entry point: transport gate (disabled, verb, origin, bearer, rate limit, body), then McpServer. */
final class McpController extends Controller
{
    use McpResponse;

    private const MAX_BODY_BYTES = 65536;

    public function handle(): void
    {
        $start = microtime(true);
        $server = $_SERVER;
        $method = '';
        $tool = '';
        $client = '';
        $result = ['_http' => 404, 'error' => 'not_found'];

        try {
            if (McpConfig::enabled()) {
                if (($server['REQUEST_METHOD'] ?? '') === 'POST') {
                    if (!isset($server['HTTP_ORIGIN'])) {
                        $authorization = $server['HTTP_AUTHORIZATION'] ?? null;
                        $identity = (new OAuthServer())->authenticate(is_string($authorization) ? $authorization : null);
                        if ($identity !== null) {
                            $clientId = is_string($identity['client_id'] ?? null) ? $identity['client_id'] : '';
                            $client = substr($clientId, 0, 8);
                            if (OAuthStore::rate_limit() === null) {
                                if (self::content_type($server) === 'application/json') {
                                    $raw = self::read_body(self::MAX_BODY_BYTES + 1);
                                    if (strlen($raw) <= self::MAX_BODY_BYTES) {
                                        [$method, $tool] = self::rpc_intent($raw);
                                        $scope = is_string($identity['scope'] ?? null) ? $identity['scope'] : 'sessions:read';
                                        $result = (new McpServer(null, $scope, $client))->handle($raw, $server);
                                    } else {
                                        $result = ['_http' => 413, 'error' => 'input_too_large'];
                                    }
                                } else {
                                    $result = ['_http' => 415, 'error' => 'unsupported_media_type'];
                                }
                            } else {
                                header('Retry-After: 60');
                                $result = ['_http' => 429, 'error' => 'rate_limited'];
                            }
                        } else {
                            $www = 'Bearer resource_metadata="' . McpConfig::base_url() . '/.well-known/oauth-protected-resource"';
                            if (is_string($authorization) && $authorization !== '') $www .= ', error="invalid_token"';
                            header('WWW-Authenticate: ' . $www);
                            $result = ['_http' => 401, 'error' => 'invalid_token'];
                        }
                    } else {
                        $result = ['_http' => 403, 'error' => 'origin_not_allowed'];
                    }
                } else {
                    header('Allow: POST');
                    $result = ['_http' => 405, 'error' => 'method_not_allowed'];
                }
            }
        } catch (\Throwable $e) {
            error_log('MCP failed: ' . $e::class);
            $result = ['_http' => 503, 'error' => 'temporarily_unavailable'];
        }

        $status = (int)($result['_http'] ?? 200);
        $this->log_mcp('/mcp', $method, $tool, $client, $status, (microtime(true) - $start) * 1000);
        $this->emit($result);
    }

    /** @return array{string, string} the JSON-RPC method and tool name, sanitized for logging */
    private static function rpc_intent(string $raw): array
    {
        $message = json_decode($raw, true);
        if (!is_array($message)) return ['', ''];
        $method = is_string($message['method'] ?? null) && preg_match('#^[A-Za-z0-9._/-]{1,64}$#D', $message['method']) === 1 ? $message['method'] : '';
        $params = $message['params'] ?? null;
        $tool = is_array($params) && is_string($params['name'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $params['name']) === 1 ? $params['name'] : '';
        return [$method, $tool];
    }
}
