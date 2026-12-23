<?php

declare(strict_types=1);

namespace App;

/**
 * The container never touches tmux or the host process table directly.
 * It only knows how to speak a one-request-one-response JSON protocol
 * over a single UNIX socket, bind-mounted in from the host, where a
 * host-native systemd-activated agent (see host-agent/) does the actual
 * work. See README.md for why: tmux auto-starts a server as a child of
 * whichever process first talks to an unstarted socket, so that process
 * must always be a genuine host process, never this container.
 */
class AgentClient
{
    public static function agent_socket_path(): string
    {
        $path = getenv('SESSIONEER_AGENT_SOCKET');
        return $path !== false && $path !== '' ? $path : '/run/sessioneer-agent.sock';
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function agent_call(array $request): array
    {
        $socket = @stream_socket_client('unix://' . self::agent_socket_path(), $errno, $errstr, 5);

        if ($socket === false) {
            return [
                'ok' => false,
                'message' => "Cannot reach host agent ({$errstr}). Is the sessioneer-agent.socket systemd unit running on the host?",
            ];
        }

        fwrite($socket, json_encode($request));
        stream_socket_shutdown($socket, STREAM_SHUT_WR);

        $raw = stream_get_contents($socket);
        fclose($socket);

        $decoded = json_decode((string)$raw, true);

        if (!is_array($decoded)) {
            return ['ok' => false, 'message' => 'Malformed response from host agent'];
        }

        return $decoded;
    }

    /**
     * A mutation that may have completed must not turn a lost host response
     * into a definite refusal. Only use for the bulk wake scheduling action.
     *
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public static function agent_call_wake_schedule(array $request): array
    {
        $mode = $request['mode'] ?? 'custom';
        if (!is_string($mode) || !in_array($mode, ['custom', 'reset'], true)) {
            return ['ok' => false, 'message' => 'Invalid scheduling mode'];
        }
        $at = $request['at'] ?? null;
        if (!(is_int($at) || (is_string($at) && preg_match('/^[0-9]+$/D', $at) === 1))) {
            return ['ok' => false, 'message' => 'Invalid schedule time'];
        }
        $timestamp = filter_var($at, FILTER_VALIDATE_INT);
        if ($timestamp === false) {
            return ['ok' => false, 'message' => 'Invalid schedule time'];
        }
        $expectedAt = intdiv($timestamp, 60) * 60;
        $payload = json_encode($request);
        if ($payload === false) {
            return ['ok' => false, 'message' => 'Could not encode the scheduling request'];
        }
        $socket = @stream_socket_client('unix://' . self::agent_socket_path(), $errno, $errstr, 5);
        if ($socket === false) {
            return ['ok' => false, 'message' => 'Cannot reach host agent; no scheduling request was sent'];
        }
        $unknown = ['ok' => false, 'noReply' => true, 'message' => 'The wake-up may have been scheduled. Check scheduled wake-ups before retrying.'];
        try {
            if (!stream_set_timeout($socket, 30)) {
                return ['ok' => false, 'message' => 'Could not configure the host connection; no scheduling request was sent'];
            }
            $offset = 0;
            $length = strlen($payload);
            while ($offset < $length) {
                $written = @fwrite($socket, substr($payload, $offset));
                if ($written === false || $written === 0) {
                    // Once a write is attempted we cannot prove what the host received.
                    return $unknown;
                }
                $offset += $written;
            }
            if (!@stream_socket_shutdown($socket, STREAM_SHUT_WR)) {
                return $unknown;
            }
            $raw = @stream_get_contents($socket, 1048577);
            $meta = stream_get_meta_data($socket);
            if ($raw === false || strlen($raw) > 1048576 || $meta['timed_out']) {
                return $unknown;
            }
            $response = json_decode($raw, true);
            if (!is_array($response) || !is_bool($response['ok'] ?? null)) {
                return $unknown;
            }
            if ($response['ok'] === true) {
                $actualAt = $response['at'] ?? null;
                $matchesTime = is_int($actualAt) && ($mode === 'reset'
                    ? $actualAt % 60 === 0 && abs($actualAt - $expectedAt) <= 120
                    : $actualAt === $expectedAt);
                return is_int($response['job'] ?? null) && $response['job'] > 0
                    && $matchesTime
                    && is_bool($response['existing'] ?? null)
                    ? $response : $unknown;
            }
            return is_string($response['message'] ?? null) && $response['message'] !== '' ? $response : $unknown;
        } finally {
            fclose($socket);
        }
    }

    /**
     * Reviewer creation and first-message delivery must never be replayed after
     * dispatch: both the host socket and the runtime's own socket can lose a reply.
     *
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    public static function agent_call_reviewer(array $request): array
    {
        return self::agent_call_mutation($request, false, 30);
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function agent_call_attention_continue(array $request): array
    {
        return self::agent_call_mutation($request, true, 50);
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function agent_call_mutation(array $request, bool $acceptRefusal, int $timeout): array
    {
        $payload = json_encode($request);
        if ($payload === false) {
            return ['ok' => false, 'unknown' => false, 'message' => 'Could not encode the request; nothing was sent'];
        }
        $socket = @stream_socket_client('unix://' . self::agent_socket_path(), $errno, $errstr, 5);
        if ($socket === false) {
            return ['ok' => false, 'unknown' => false, 'message' => 'Cannot reach the host agent; nothing was sent'];
        }
        $unknown = ['ok' => false, 'unknown' => true, 'message' => 'The request may have completed. Check the session before trying again.'];
        try {
            if (!stream_set_timeout($socket, $timeout)) {
                return ['ok' => false, 'unknown' => false, 'message' => 'Could not configure the connection; nothing was sent'];
            }
            $offset = 0;
            while ($offset < strlen($payload)) {
                $written = @fwrite($socket, substr($payload, $offset));
                if ($written === false || $written === 0) { return $unknown; }
                $offset += $written;
            }
            if (!@stream_socket_shutdown($socket, STREAM_SHUT_WR)) { return $unknown; }
            $raw = @stream_get_contents($socket, 1048577);
            $meta = stream_get_meta_data($socket);
            if ($raw === false || strlen($raw) > 1048576 || $meta['timed_out']) { return $unknown; }
            $response = json_decode($raw, true);
            // A host refusal can itself be an obscured manager-socket failure.
            // Retain a known name even if the runtime could not confirm launch.
            if (!is_array($response)) { return $unknown; }
            if (($response['ok'] ?? null) !== true) {
                if ($acceptRefusal && ($response['ok'] ?? null) === false && !isset($response['name'])
                    && is_string($response['message'] ?? null) && $response['message'] !== '') {
                    return $response;
                }
                return is_string($response['name'] ?? null) ? $unknown + ['name' => $response['name']] : $unknown;
            }
            return $response;
        } finally {
            fclose($socket);
        }
    }
    /** A deadline across connect/write/read, used by Quick Prompt only.
     * Closing this client socket never cancels a managed agent session.
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public static function agent_call_bounded(array $request, float $seconds): array
    {
        if ($seconds <= 0) return ['ok' => false];
        $deadline = microtime(true) + $seconds;
        $socket = @stream_socket_client('unix://' . self::agent_socket_path(), $errno, $errstr, min(0.5, $seconds));
        if ($socket === false) return ['ok' => false];
        stream_set_blocking($socket, false);
        $payload = json_encode($request, JSON_THROW_ON_ERROR);
        $offset = 0;
        $raw = '';
        try {
            while ($offset < strlen($payload)) {
                if (!self::wait_socket($socket, $deadline, true)) return ['ok' => false];
                $written = @fwrite($socket, substr($payload, $offset));
                if ($written === false) return ['ok' => false];
                $offset += $written;
            }
            stream_socket_shutdown($socket, STREAM_SHUT_WR);
            while (!feof($socket)) {
                if (!self::wait_socket($socket, $deadline, false)) return ['ok' => false];
                $chunk = @fread($socket, 65536);
                if ($chunk === false) return ['ok' => false];
                $raw .= $chunk;
                if (strlen($raw) > 1048576) return ['ok' => false];
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : ['ok' => false];
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private static function wait_socket($socket, float $deadline, bool $writing): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) return false;
        $read = $writing ? null : [$socket];
        $write = $writing ? [$socket] : null;
        $except = null;
        $seconds = (int)$remaining;
        return @stream_select($read, $write, $except, $seconds, (int)(($remaining - $seconds) * 1000000)) > 0;
    }

}
