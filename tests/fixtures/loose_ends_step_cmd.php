<?php
declare(strict_types=1);

// Stand-in for SESSIONEER_STEP_CMD: the map file named by LE_STEP_MAP holds one reply per Dibs id
// (a document, or {"exit": N}, {"raw": "text"}, {"sleep": N}); an id with no entry exits 2.
// Every call is logged to LE_STEP_LOG as "<argument count>\t<id>".
file_put_contents((string)getenv('LE_STEP_LOG'), (count($argv) - 1) . "\t" . ($argv[1] ?? '') . "\n", FILE_APPEND);
$map = json_decode((string)file_get_contents((string)getenv('LE_STEP_MAP')), true);
$reply = $map[$argv[1] ?? ''] ?? ['exit' => 2];
if (isset($reply['sleep'])) {
    sleep((int)$reply['sleep']);
}
if (array_key_exists('raw', $reply)) {
    echo $reply['raw'];
} else {
    echo json_encode($reply);
}
exit((int)($reply['exit'] ?? 0));
