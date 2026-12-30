<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Mcp\OAuthServer;

/** The OAuth 2.1 discovery, registration, authorization and token entry points. */
final class OAuthController extends Controller
{
    use McpResponse;

    private const REGISTER_BODY_CAP = 8193;

    public function protectedResource(): void
    {
        $this->run('/.well-known/oauth-protected-resource', static fn(): array => (new OAuthServer())->protected_resource_metadata());
    }

    public function authorizationServer(): void
    {
        $this->run('/.well-known/oauth-authorization-server', static fn(): array => (new OAuthServer())->authorization_server_metadata());
    }

    public function register(): void
    {
        $this->run('/oauth/register', function (): array {
            return (new OAuthServer())->register(self::read_body(self::REGISTER_BODY_CAP), $_SERVER);
        });
    }

    public function authorize(): void
    {
        $this->run('/oauth/authorize', function (): array {
            $server = new OAuthServer();
            return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
                ? $server->authorize_submit($_POST, $_SERVER)
                : $server->authorize_form($_GET);
        });
    }

    public function token(): void
    {
        $this->run('/oauth/token', static fn(): array => (new OAuthServer())->token($_POST, $_SERVER));
    }

    /** @param callable():array<string, mixed> $action */
    private function run(string $path, callable $action): void
    {
        $start = microtime(true);
        try {
            $result = $action();
        } catch (\Throwable $e) {
            error_log('MCP failed: ' . $e::class);
            $result = ['_http' => 503, 'error' => 'temporarily_unavailable'];
        }
        $status = (int)($result['_http'] ?? 200);
        $this->log_mcp($path, '', '', self::client_prefix(), $status, (microtime(true) - $start) * 1000);
        $this->emit($result);
    }

    private static function client_prefix(): string
    {
        $clientId = null;
        if (isset($_POST['client_id']) && is_string($_POST['client_id'])) $clientId = $_POST['client_id'];
        elseif (isset($_GET['client_id']) && is_string($_GET['client_id'])) $clientId = $_GET['client_id'];
        // The id is client input: keep only its URL-safe characters so it cannot forge log lines.
        return is_string($clientId) ? substr((string)preg_replace('/[^A-Za-z0-9_-]/', '', $clientId), 0, 8) : '';
    }
}
