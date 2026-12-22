<?php
declare(strict_types=1);
$request = json_decode((string)stream_get_contents(STDIN), true);
file_put_contents((string)getenv('RET_UI_LOG'), json_encode($request) . "\n", FILE_APPEND);
$scenario = json_decode((string)file_get_contents((string)getenv('RET_UI_SCENARIO')), true);
$action = $request['action'] ?? '';
if ($action === 'retention_list') echo json_encode($scenario);
elseif ($action === 'retention_approve') echo json_encode(['ok' => true, 'approved_at' => 2000000000]);
elseif ($action === 'retention_revoke') echo json_encode(['ok' => true, 'revoked' => true]);
elseif ($action === 'retention_pin') echo json_encode(['ok' => true, 'pinned' => $request['pinned'] ?? null]);
elseif ($action === 'history_search') echo json_encode(['ok' => true, 'matches' => [], 'truncated' => false]);
else echo json_encode(['ok' => false, 'message' => 'Unexpected fixture action']);
