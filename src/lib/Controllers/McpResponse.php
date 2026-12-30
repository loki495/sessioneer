<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Views\McpAuthorizeView;

/** Shared response emission and logging for the MCP and OAuth controllers (no session or CSRF path). */
trait McpResponse
{
    /** @param array<string, mixed> $result */
    private function emit(array $result): void
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        http_response_code((int)($result['_http'] ?? 200));

        $headers = $result['_headers'] ?? null;
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                header((string)$name . ': ' . (string)$value);
            }
        }

        $location = $result['_location'] ?? null;
        if (is_string($location) && $location !== '') {
            header('Location: ' . $location);
            return;
        }

        $view = $result['_view'] ?? null;
        if (is_array($view)) {
            header('Content-Type: text/html; charset=utf-8');
            echo McpAuthorizeView::authorize_html($view);
            return;
        }

        header('Content-Type: application/json; charset=utf-8');
        $body = $result;
        unset($body['_http'], $body['_headers'], $body['_location'], $body['_view']);
        // PHP encodes an empty array as [], but a JSON Schema's "properties" must be an object; strict clients drop the whole tool list.
        if (isset($body['result']['tools']) && is_array($body['result']['tools'])) {
            foreach ($body['result']['tools'] as $i => $tool) {
                if (is_array($tool) && ($tool['inputSchema']['properties'] ?? null) === []) {
                    $body['result']['tools'][$i]['inputSchema']['properties'] = new \stdClass();
                }
            }
        }
        if ($body !== []) {
            echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    private function log_mcp(string $path, string $method, string $tool, string $client, int $status, float $duration): void
    {
        $parts = ['path=' . $path];
        if ($method !== '') $parts[] = 'method=' . $method;
        if ($tool !== '') $parts[] = 'tool=' . $tool;
        if ($client !== '') $parts[] = 'client=' . $client;
        $parts[] = 'status=' . $status;
        $parts[] = sprintf('%.1fms', $duration);
        error_log('MCP ' . implode(' ', $parts));
    }

    private static function read_body(int $cap): string
    {
        $stream = fopen('php://input', 'rb');
        $raw = $stream !== false ? stream_get_contents($stream, $cap) : false;
        if (is_resource($stream)) fclose($stream);
        return $raw === false ? '' : $raw;
    }

    /** @param array<string, mixed> $server */
    private static function content_type(array $server): string
    {
        return strtolower(trim(explode(';', (string)($server['CONTENT_TYPE'] ?? ''))[0]));
    }
}
