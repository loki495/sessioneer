<?php
declare(strict_types=1);

/**
 * HostAgent\Stores\JsonCacheStore: the small file cache behind the archived
 * list and the transcript/catalog listings. Covers a hit, an expired entry,
 * an unreadable entry treated as a miss, and the hourly prune that keeps the
 * tmpfs cache directory bounded when the archived list's key changes as
 * sessions start and stop.
 */

require __DIR__ . '/lib/assert.php';
require dirname(__DIR__) . '/vendor/autoload.php';

use HostAgent\Services\Config;
use HostAgent\Stores\JsonCacheStore;

$fixture = sys_get_temp_dir() . '/sessioneer-cache-store-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700, true);
putenv("CACHE_DIR={$fixture}");

if (Config::cache_dir() !== $fixture) {
    throw new RuntimeException('JsonCacheStore tests require an isolated cache dir');
}

try {
    assert_equal(null, JsonCacheStore::read('demo', 30), 'read: a cold key is a miss');

    JsonCacheStore::write('demo', ['rows' => [1, 2, 3]]);
    assert_equal(['rows' => [1, 2, 3]], JsonCacheStore::read('demo', 30), 'read: a written value comes back unchanged');
    assert_true(str_starts_with(JsonCacheStore::path('demo'), $fixture . '/'), 'path: entries stay inside CACHE_DIR');

    assert_equal(null, JsonCacheStore::read('demo', 0), 'read: a zero TTL is already expired');

    file_put_contents(JsonCacheStore::path('demo'), 'not json{');
    assert_equal(null, JsonCacheStore::read('demo', 30), 'read: unreadable content is a miss, not an error');

    // The prune drops only entries older than an hour.
    JsonCacheStore::write('old-family-a', ['n' => 1]);
    JsonCacheStore::write('old-family-b', ['n' => 2]);
    @touch(JsonCacheStore::path('old-family-a'), time() - 7200);
    @touch(JsonCacheStore::path('old-family-b'), time() - 7200);
    JsonCacheStore::write('new-family', ['n' => 3]);
    assert_equal(false, is_file(JsonCacheStore::path('old-family-a')), 'prune: an entry older than an hour is removed on the next write');
    assert_equal(false, is_file(JsonCacheStore::path('old-family-b')), 'prune: every stale entry is removed, not just the last one');
    assert_true(is_file(JsonCacheStore::path('new-family')), 'prune: the entry just written survives');

    JsonCacheStore::write('fresh-family', ['n' => 4]);
    assert_true(is_file(JsonCacheStore::path('fresh-family')), 'prune: a fresh entry from another family is kept');
} finally {
    foreach (glob($fixture . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($fixture);
}
