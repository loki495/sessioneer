<?php
declare(strict_types=1);

// Per-task replies let one pass include good, malformed and failing reads without any service.
file_put_contents((string)getenv('STEP_STUB_LOG'), (count($argv) - 1) . "\t" . ($argv[1] ?? '') . "\n", FILE_APPEND);
$map = json_decode((string)file_get_contents((string)getenv('RET_STEP_MAP')), true);
$reply = $map[$argv[1] ?? ''] ?? ['exit' => 2];
// Simulate activity arriving after the candidate list was read, before deletion.
if (isset($reply['ledger_mutation'])) {
    $path = (string)getenv('LEDGER_SQLITE_FILE');
    if (!str_starts_with($path, sys_get_temp_dir() . '/sessioneer-test-state-retention-')) {
        throw new RuntimeException('Refusing non-test ledger mutation');
    }
    $mutation = $reply['ledger_mutation'];
    $db = new PDO('sqlite:' . $path);
    $sql = match ($mutation['op']) {
        'resume' => 'UPDATE launch_ledger SET archived_at = NULL WHERE agent = ? AND conversation_id = ?',
        'pin' => 'UPDATE launch_ledger SET pinned_at = 2000000000 WHERE agent = ? AND conversation_id = ?',
    };
    $db->prepare($sql)->execute(['claude', $mutation['id']]);
    unset($reply['ledger_mutation']);
}
if (isset($reply['sleep'])) sleep((int)$reply['sleep']);
if (isset($reply['raw'])) echo $reply['raw'];
else echo json_encode($reply);
exit((int)($reply['exit'] ?? 0));
