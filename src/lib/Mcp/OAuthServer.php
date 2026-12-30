<?php

declare(strict_types=1);

namespace App\Mcp;

/** The OAuth 2.1 / PKCE S256 authorization-code flow behind the MCP gateway. */
final class OAuthServer
{
    private \Closure $now;
    private OAuthStore $store;

    private const AUTH_REQUEST_TTL = 600;
    private const CODE_TTL = 60;

    /** @param callable():int|null $now */
    public function __construct(?callable $now = null)
    {
        $this->now = \Closure::fromCallable($now ?? static fn(): int => time());
        $this->store = new OAuthStore();
    }

    /** @return array<string, mixed>|null */
    private static function disabled(): ?array
    {
        return McpConfig::enabled() ? null : ['_http' => 404, 'error' => 'not_found'];
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return array<string, string> */
    private static function form_headers(): array
    {
        return [
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; style-src 'unsafe-inline'",
        ];
    }

    /** @param array<string, mixed> $server */
    private static function content_type(array $server): string
    {
        return strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0]));
    }

    private static function base_origin(): string
    {
        $parts = parse_url(McpConfig::base_url());
        if (!is_array($parts)) return '';
        $origin = (string)($parts['scheme'] ?? '') . '://' . (string)($parts['host'] ?? '');
        if (isset($parts['port'])) $origin .= ':' . $parts['port'];
        return $origin;
    }

    /** @param array<string, ?string> $params
     * @return array<string, mixed>
     */
    private static function redirect(string $redirectUri, array $params): array
    {
        $sep = str_contains($redirectUri, '?') ? '&' : '?';
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value === null) continue;
            $parts[] = $key . '=' . rawurlencode($value);
        }
        return ['_http' => 302, '_location' => $redirectUri . $sep . implode('&', $parts)];
    }

    /** @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function token_response(array $result): array
    {
        $result['_headers'] = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];
        return $result;
    }

    // -- metadata ---------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function protected_resource_metadata(): array
    {
        $disabled = self::disabled();
        if ($disabled !== null) return $disabled;
        return [
            '_http' => 200,
            'resource' => McpConfig::resource(),
            'authorization_servers' => [McpConfig::base_url()],
            'scopes_supported' => McpConfig::scopes_supported(),
            'bearer_methods_supported' => ['header'],
        ];
    }

    /** @return array<string, mixed> */
    public function authorization_server_metadata(): array
    {
        $disabled = self::disabled();
        if ($disabled !== null) return $disabled;
        $base = McpConfig::base_url();
        return [
            '_http' => 200,
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => McpConfig::scopes_supported(),
        ];
    }

    // -- registration (RFC 7591) -----------------------------------------------------------

    /** @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public function register(string $rawJson, array $server): array
    {
        $disabled = self::disabled();
        if ($disabled !== null) return $disabled;
        if (self::content_type($server) !== 'application/json') {
            return ['_http' => 415, 'error' => 'unsupported_media_type'];
        }
        if (strlen($rawJson) > 8192) {
            return ['_http' => 413, 'error' => 'input_too_large'];
        }
        try {
            $body = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['_http' => 400, 'error' => 'invalid_client_metadata'];
        }
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            return ['_http' => 400, 'error' => 'invalid_client_metadata'];
        }

        $redirectUris = $body['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || $redirectUris === [] || !array_is_list($redirectUris)) {
            return ['_http' => 400, 'error' => 'invalid_redirect_uri'];
        }
        foreach ($redirectUris as $uri) {
            if (!is_string($uri) || !in_array($uri, McpConfig::allowed_redirect_uris(), true)) {
                return ['_http' => 400, 'error' => 'invalid_redirect_uri'];
            }
        }

        $clientName = null;
        if (array_key_exists('client_name', $body)) {
            $name = $body['client_name'];
            if (!is_string($name) || mb_strlen($name) > 200) {
                return ['_http' => 400, 'error' => 'invalid_client_metadata'];
            }
            $clientName = trim($name);
        }
        if (array_key_exists('token_endpoint_auth_method', $body) && $body['token_endpoint_auth_method'] !== 'none') {
            return ['_http' => 400, 'error' => 'invalid_client_metadata'];
        }
        if (array_key_exists('grant_types', $body)) {
            $grantTypes = $body['grant_types'];
            if (!is_array($grantTypes) || !array_is_list($grantTypes)) return ['_http' => 400, 'error' => 'invalid_client_metadata'];
            foreach ($grantTypes as $grantType) {
                if (!is_string($grantType) || !in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
                    return ['_http' => 400, 'error' => 'invalid_client_metadata'];
                }
            }
        }
        if (array_key_exists('response_types', $body)) {
            $responseTypes = $body['response_types'];
            if (!is_array($responseTypes) || !array_is_list($responseTypes)) return ['_http' => 400, 'error' => 'invalid_client_metadata'];
            foreach ($responseTypes as $responseType) {
                if (!is_string($responseType) || !in_array($responseType, ['code'], true)) {
                    return ['_http' => 400, 'error' => 'invalid_client_metadata'];
                }
            }
        }

        $now = ($this->now)();
        $clientId = self::b64url(random_bytes(16));
        $limit = $this->store->register_client($clientId, $now, $redirectUris, $clientName);
        if ($limit !== null) {
            return ['_http' => 429, 'error' => 'temporarily_unavailable'];
        }

        $response = [
            '_http' => 201,
            'client_id' => $clientId,
            'client_id_issued_at' => $now,
        ];
        if ($clientName !== null) $response['client_name'] = $clientName;
        $response += [
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
        return $response;
    }

    // -- authorization ---------------------------------------------------------------------

    /** @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function authorize_form(array $query): array
    {
        $disabled = self::disabled();
        if ($disabled !== null) return $disabled;

        $clientId = $query['client_id'] ?? null;
        $client = is_string($clientId) ? $this->store->client($clientId) : null;
        if ($client === null) {
            return ['_http' => 400, 'error' => 'invalid_client'];
        }

        $redirectUri = $query['redirect_uri'] ?? null;
        if (!is_string($redirectUri) || !in_array($redirectUri, $client['redirect_uris'], true)) {
            return ['_http' => 400, 'error' => 'invalid_redirect_uri'];
        }

        $state = is_string($query['state'] ?? null) ? $query['state'] : null;
        $issuer = McpConfig::base_url();
        $fail = static fn(string $error): array => self::redirect($redirectUri, ['error' => $error, 'state' => $state, 'iss' => $issuer]);

        if (($query['response_type'] ?? null) !== 'code') {
            return $fail('unsupported_response_type');
        }
        if (($query['code_challenge_method'] ?? null) !== 'S256') {
            return $fail('invalid_request');
        }
        $challenge = $query['code_challenge'] ?? null;
        if (!is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) !== 1) {
            return $fail('invalid_request');
        }
        $resource = null;
        if (array_key_exists('resource', $query)) {
            $given = $query['resource'];
            if (!is_string($given) || rtrim($given, '/') !== McpConfig::resource()) {
                return $fail('invalid_target');
            }
            $resource = $given;
        }

        $requestId = self::b64url(random_bytes(16));
        $now = ($this->now)();
        $stored = $this->store->create_auth_request([
            'request_id_hash' => hash('sha256', $requestId),
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'state' => $state,
            'resource' => $resource,
            'expires_at' => $now + self::AUTH_REQUEST_TTL,
        ], $now);
        if (!$stored) {
            return ['_http' => 429, 'error' => 'temporarily_unavailable'];
        }

        return [
            '_http' => 200,
            '_headers' => self::form_headers(),
            '_view' => [
                'request_id' => $requestId,
                'client_name' => $client['client_name'],
                'redirect_host' => parse_url($redirectUri, PHP_URL_HOST) ?? '',
                'write_offered' => McpConfig::write_enabled(),
                'error' => null,
            ],
        ];
    }

    /** @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public function authorize_submit(array $post, array $server): array
    {
        $disabled = self::disabled();
        if ($disabled !== null) return $disabled;

        if (isset($server['HTTP_ORIGIN']) && $server['HTTP_ORIGIN'] !== self::base_origin()) {
            return ['_http' => 403, 'error' => 'origin_not_allowed'];
        }

        $requestId = $post['request_id'] ?? null;
        if (!is_string($requestId) || $requestId === '') {
            return ['_http' => 400, 'error' => 'invalid_request'];
        }
        $now = ($this->now)();
        $req = $this->store->find_auth_request(hash('sha256', $requestId));
        if ($req === null || (int)$req['used'] !== 0 || (int)$req['expires_at'] <= $now) {
            return ['_http' => 400, 'error' => 'invalid_request'];
        }

        if ($this->store->recent_failures($now) >= OAuthStore::MAX_LOCKOUT_FAILURES) {
            return ['_http' => 429, 'error' => 'temporarily_unavailable'];
        }

        $issuer = McpConfig::base_url();
        if (($post['decision'] ?? null) === 'deny') {
            $this->store->consume_auth_request(hash('sha256', $requestId));
            return self::redirect($req['redirect_uri'], ['error' => 'access_denied', 'state' => $req['state'], 'iss' => $issuer]);
        }

        $requestHash = hash('sha256', $requestId);
        $reservation = $this->store->reserve_attempt($requestHash, $now);
        if ($reservation['status'] === 'locked') {
            return ['_http' => 429, 'error' => 'temporarily_unavailable'];
        }
        if ($reservation['status'] !== 'ok') {
            return ['_http' => 400, 'error' => 'invalid_request'];
        }

        $hash = getenv('MCP_AUTHORIZE_PASSPHRASE_HASH');
        $passphrase = $post['passphrase'] ?? null;
        $ok = is_string($passphrase) && is_string($hash) && password_verify($passphrase, $hash);

        if (($post['decision'] ?? null) !== 'approve' || !$ok) {
            if (($reservation['attempts'] ?? 0) >= OAuthStore::MAX_ATTEMPTS_PER_REQUEST) {
                $this->store->consume_auth_request($requestHash);
            }
            $client = $this->store->client($req['client_id']);
            return [
                '_http' => 200,
                '_headers' => self::form_headers(),
                '_view' => [
                    'request_id' => $requestId,
                    'client_name' => $client !== null ? $client['client_name'] : null,
                    'redirect_host' => parse_url($req['redirect_uri'], PHP_URL_HOST) ?? '',
                    'write_offered' => McpConfig::write_enabled(),
                    'error' => 'Wrong passphrase',
                ],
            ];
        }

        $this->store->release_attempt($reservation['failure_id'] ?? 0);
        $code = self::b64url(random_bytes(32));
        // Write is granted only by the checkbox's exact value while the gate is on at this moment.
        $scope = McpConfig::write_enabled() && ($post['grant_write'] ?? null) === '1' ? 'sessions:read sessions:write' : 'sessions:read';
        $this->store->issue_code(hash('sha256', $code), $req['client_id'], $req['redirect_uri'], $req['code_challenge'], $now + self::CODE_TTL, $scope);
        $this->store->consume_auth_request(hash('sha256', $requestId));
        return self::redirect($req['redirect_uri'], ['code' => $code, 'state' => $req['state'], 'iss' => $issuer]);
    }

    // -- token endpoint (RFC 6749 §5) ------------------------------------------------------

    /** @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public function token(array $post, array $server): array
    {
        $disabled = self::disabled();
        if ($disabled !== null) return $disabled;
        if (self::content_type($server) !== 'application/x-www-form-urlencoded') {
            return self::token_response(['_http' => 400, 'error' => 'invalid_request']);
        }
        $grantType = $post['grant_type'] ?? null;
        if (!is_string($grantType) || $grantType === '') {
            return self::token_response(['_http' => 400, 'error' => 'invalid_request']);
        }
        if ($grantType === 'authorization_code') {
            return self::token_response($this->token_authorization_code($post));
        }
        if ($grantType === 'refresh_token') {
            return self::token_response($this->token_refresh($post));
        }
        return self::token_response(['_http' => 400, 'error' => 'unsupported_grant_type']);
    }

    /** @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function token_authorization_code(array $post): array
    {
        $code = $post['code'] ?? null;
        $redirectUri = $post['redirect_uri'] ?? null;
        $clientId = $post['client_id'] ?? null;
        $verifier = $post['code_verifier'] ?? null;
        if (!is_string($code) || !is_string($redirectUri) || !is_string($clientId) || !is_string($verifier)) {
            return ['_http' => 400, 'error' => 'invalid_request'];
        }
        if ($this->store->client($clientId) === null) {
            return ['_http' => 401, 'error' => 'invalid_client'];
        }
        if (array_key_exists('resource', $post)) {
            $resource = $post['resource'];
            if (!is_string($resource) || $resource !== McpConfig::resource()) {
                return ['_http' => 400, 'error' => 'invalid_target'];
            }
        }
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) !== 1) {
            return ['_http' => 400, 'error' => 'invalid_request'];
        }
        $challenge = self::b64url(hash('sha256', $verifier, true));
        $result = $this->store->exchange_code(hash('sha256', $code), $clientId, $redirectUri, $challenge, ($this->now)());
        if ($result['ok'] !== true) {
            return ['_http' => 400, 'error' => is_string($result['error'] ?? null) ? $result['error'] : 'invalid_grant'];
        }
        return [
            '_http' => 200,
            'access_token' => is_string($result['access_token'] ?? null) ? $result['access_token'] : '',
            'token_type' => 'Bearer',
            'expires_in' => McpConfig::access_ttl(),
            'refresh_token' => is_string($result['refresh_token'] ?? null) ? $result['refresh_token'] : '',
            'scope' => is_string($result['scope'] ?? null) ? $result['scope'] : 'sessions:read',
        ];
    }

    /** @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function token_refresh(array $post): array
    {
        $refreshToken = $post['refresh_token'] ?? null;
        $clientId = $post['client_id'] ?? null;
        if (!is_string($refreshToken) || !is_string($clientId)) {
            return ['_http' => 400, 'error' => 'invalid_request'];
        }
        $result = $this->store->rotate_refresh(hash('sha256', $refreshToken), $clientId, ($this->now)());
        if ($result['ok'] !== true) {
            return ['_http' => 400, 'error' => is_string($result['error'] ?? null) ? $result['error'] : 'invalid_grant'];
        }
        return [
            '_http' => 200,
            'access_token' => is_string($result['access_token'] ?? null) ? $result['access_token'] : '',
            'token_type' => 'Bearer',
            'expires_in' => McpConfig::access_ttl(),
            'refresh_token' => is_string($result['refresh_token'] ?? null) ? $result['refresh_token'] : '',
            'scope' => is_string($result['scope'] ?? null) ? $result['scope'] : 'sessions:read',
        ];
    }

    // -- bearer authentication -------------------------------------------------------------

    /** @return array<string, string>|null */
    public function authenticate(?string $authorizationHeader): ?array
    {
        if (!McpConfig::enabled()) return null;
        $token = null;
        if (is_string($authorizationHeader) && preg_match('/^Bearer ([^\s]+)$/iD', $authorizationHeader, $match) === 1) {
            $token = $match[1];
        }
        if (!is_string($token)) return null;
        return $this->store->authenticate_token(hash('sha256', $token), ($this->now)());
    }
}
