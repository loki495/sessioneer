<?php

declare(strict_types=1);

namespace HostAgent\Services;

/**
 * Reads a local file named by a transcript link. The browser runs inside the
 * container and cannot see host paths, so this is the only way a
 * `[doc](/home/andres/project/doc.md)` link can open at all.
 *
 * Reads are limited to Config::home_root(), the same boundary browse_dir()
 * enforces. The path goes through realpath() before the boundary check, so
 * `..` and symlinks that point outside the home directory are refused rather
 * than followed. `~/` is expanded against the real home root.
 *
 * Everything textual is served as text/*, never text/html: a local .html file
 * must never run script in this app's origin.
 */
class LocalFileService
{
    private const TEXT_PREVIEW_BYTES = 2097152;

    private const RAW_BYTES = 67108864;

    /** @var string[] */
    private const MARKDOWN_EXTENSIONS = ['md', 'markdown', 'mdown', 'mkd'];

    /** @var array<string, string> */
    private const IMAGE_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'ico' => 'image/x-icon',
    ];

    /** @var string[] */
    private const BINARY_EXTENSIONS = [
        'pdf', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'tar',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'mp3', 'mp4', 'm4a', 'mov', 'webm', 'ogg', 'wav', 'flac',
        'wasm', 'so', 'dll', 'exe', 'bin', 'dylib',
        'sqlite', 'sqlite3', 'db', 'pyc', 'class', 'jar',
    ];

    /** @var array<string, string> */
    private const LANGUAGES = [
        'js' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript', 'jsx' => 'javascript',
        'ts' => 'typescript', 'tsx' => 'typescript',
        'php' => 'php',
        'py' => 'python',
        'sh' => 'shell', 'bash' => 'shell', 'zsh' => 'shell', 'ksh' => 'shell',
        'json' => 'json', 'jsonc' => 'json', 'json5' => 'json',
        'yml' => 'yaml', 'yaml' => 'yaml',
        'css' => 'css', 'scss' => 'css', 'less' => 'css',
        'html' => 'html', 'htm' => 'html', 'xml' => 'html', 'svg' => 'html', 'xsl' => 'html',
        'sql' => 'sql',
        'ini' => 'ini', 'toml' => 'ini', 'conf' => 'ini', 'cfg' => 'ini', 'env' => 'ini', 'properties' => 'ini',
        'diff' => 'diff', 'patch' => 'diff',
    ];

    /**
     * Preview mode returns metadata plus the file's text (capped) for the
     * in-app viewer; raw mode returns base64 bytes + a media type for the
     * streaming endpoint, which is also what "Open original" hits.
     *
     * @return array<string, mixed>
     */
    public static function read_local_file(string $path, bool $raw = false): array
    {
        $target = trim($path);

        if ($target === '') {
            return ['ok' => false, 'message' => 'No file path given'];
        }

        $root = Config::home_root();
        $realRoot = $root !== '' ? realpath($root) : false;

        if ($realRoot === false || !is_dir($realRoot)) {
            return ['ok' => false, 'message' => 'Home directory is not configured correctly on the host'];
        }

        if ($target === '~' || str_starts_with($target, '~/')) {
            $target = $realRoot . substr($target, 1);
        }

        if (!str_starts_with($target, '/')) {
            return ['ok' => false, 'message' => 'Path must be absolute or start with ~/'];
        }

        $real = realpath($target);

        if ($real === false) {
            return ['ok' => false, 'message' => 'File not found'];
        }

        if ($real !== $realRoot && !str_starts_with($real . '/', $realRoot . '/')) {
            return ['ok' => false, 'message' => 'Path is outside the home directory'];
        }

        if (!is_file($real) || !is_readable($real)) {
            return ['ok' => false, 'message' => 'File not found'];
        }

        $stat = @stat($real);
        $size = $stat !== false ? (int)$stat['size'] : 0;
        $name = basename($real);
        $extension = strtolower(pathinfo($real, PATHINFO_EXTENSION));

        if ($raw) {
            if ($size > self::RAW_BYTES) {
                return ['ok' => false, 'message' => 'File is too large to open here'];
            }

            $data = @file_get_contents($real);

            if ($data === false) {
                return ['ok' => false, 'message' => 'Could not read file'];
            }

            return [
                'ok' => true,
                'data' => base64_encode($data),
                'media_type' => self::raw_media_type($extension, $real),
                'filename' => $name,
            ];
        }

        $kind = self::classify($extension, $real);
        $display = str_starts_with($real, $realRoot . '/') ? '~' . substr($real, strlen($realRoot)) : $real;

        $result = [
            'ok' => true,
            'path' => $real,
            'display_path' => $display,
            'name' => $name,
            'size' => $size,
            'mtime' => $stat !== false ? (int)$stat['mtime'] : 0,
            'kind' => $kind,
            'lang' => $kind === 'text' ? self::language($extension, $name) : '',
            'media_type' => self::media_type($extension) ?? 'application/octet-stream',
            'truncated' => false,
        ];

        if ($kind === 'image' || $kind === 'binary') {
            return $result;
        }

        $data = @file_get_contents($real, false, null, 0, self::TEXT_PREVIEW_BYTES + 4);

        if ($data === false) {
            return ['ok' => false, 'message' => 'Could not read file'];
        }

        $result['truncated'] = strlen($data) > self::TEXT_PREVIEW_BYTES;

        if ($result['truncated']) {
            $data = substr($data, 0, self::TEXT_PREVIEW_BYTES);
        }

        $result['text'] = self::valid_utf8($data);

        return $result;
    }

    private static function classify(string $extension, string $path): string
    {
        if (isset(self::IMAGE_TYPES[$extension])) {
            return 'image';
        }

        if (in_array($extension, self::MARKDOWN_EXTENSIONS, true)) {
            return 'markdown';
        }

        if (in_array($extension, self::BINARY_EXTENSIONS, true)) {
            return 'binary';
        }

        $head = (string)@file_get_contents($path, false, null, 0, 8192);

        if ($head !== '' && str_contains($head, "\0")) {
            return 'binary';
        }

        return 'text';
    }

    private static function media_type(string $extension): ?string
    {
        if (isset(self::IMAGE_TYPES[$extension])) {
            return self::IMAGE_TYPES[$extension];
        }

        if (in_array($extension, self::MARKDOWN_EXTENSIONS, true)) {
            return 'text/markdown; charset=utf-8';
        }

        return null;
    }

    /**
     * Raw mode's content type: an image keeps its own, Markdown and plain text
     * stay text/* (never text/html, so a local page cannot run script here),
     * and anything binary downloads instead of rendering as mojibake.
     */
    private static function raw_media_type(string $extension, string $path): string
    {
        if (isset(self::IMAGE_TYPES[$extension])) {
            return self::IMAGE_TYPES[$extension];
        }

        if (in_array($extension, self::MARKDOWN_EXTENSIONS, true)) {
            return 'text/markdown; charset=utf-8';
        }

        return self::classify($extension, $path) === 'binary' ? 'application/octet-stream' : 'text/plain; charset=utf-8';
    }

    private static function language(string $extension, string $name): string
    {
        if (isset(self::LANGUAGES[$extension])) {
            return self::LANGUAGES[$extension];
        }

        // Dotfiles carry their name as an "extension" (.bashrc -> bashrc).
        if (in_array(strtolower($name), ['.bashrc', '.zshrc', '.profile', '.bash_profile'], true)) {
            return 'shell';
        }

        return '';
    }

    /**
     * json_encode() fails on invalid UTF-8, and the preview text rides in a
     * JSON response, so substitute rather than return nothing at all.
     */
    private static function valid_utf8(string $data): string
    {
        if (preg_match('//u', $data) === 1) {
            return $data;
        }

        if (function_exists('mb_convert_encoding')) {
            return (string)mb_convert_encoding($data, 'UTF-8', 'UTF-8');
        }

        if (function_exists('iconv')) {
            $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $data);

            if ($clean !== false) {
                return $clean;
            }
        }

        return (string)preg_replace('/[\x80-\xFF]/', '?', $data);
    }
}
