<?php
declare(strict_types=1);
require __DIR__ . '/lib/retention.php';

use HostAgent\History\RetentionPolicy;
use HostAgent\History\RetentionDibsReader;
use HostAgent\Services\Config;

ret_case('Retention days use Config default-on-invalid semantics', static function (): void {
    foreach ([null => 30, '0' => 30, '-1' => 30, 'abc' => 30, '1' => 1, '45' => 45] as $value => $expected) {
        putenv($value === '' ? 'HISTORY_RETENTION_DAYS' : 'HISTORY_RETENTION_DAYS=' . $value);
        assert_equal($expected, ret_call(Config::class, 'history_retention_days'), 'days: ' . var_export($value, true));
    }
});

ret_case('Policy precedence, parent gate, and exact age boundary', static function (): void {
    $old = ['state' => 'CLOSED', 'closed_at' => RET_NOW - 30 * RET_DAY, 'parent_state' => null];
    $cases = [
        [null, null, true, 'pinned', null], [1, null, true, 'pinned', null],
        [null, null, false, 'needs_approval', null], [1, null, false, 'unknown', null],
        [1, $old, false, 'eligible', RET_NOW],
        [1, array_replace($old, ['closed_at' => $old['closed_at'] + 1]), false, 'waiting', RET_NOW + 1],
        [1, array_replace($old, ['parent_state' => 'CLOSED']), false, 'eligible', RET_NOW],
        [1, array_replace($old, ['parent_state' => 'OPEN']), false, 'needs_approval', null],
        [1, array_replace($old, ['state' => 'OPEN', 'closed_at' => null]), false, 'needs_approval', null],
    ];
    foreach ($cases as $i => [$id, $task, $pin, $status, $eligible]) {
        assert_equal(['status' => $status, 'eligible_at' => $eligible], ret_call(RetentionPolicy::class, 'classify', $id, $task, $pin, RET_NOW, 30), "policy $i");
    }
});

ret_case('Dibs reader is off when unconfigured; strict shapes and subprocess failures', static function (): void {
    putenv('SESSIONEER_STEP_CMD');
    assert_equal(false, ret_call(RetentionDibsReader::class, 'configured'), 'command absent');
    assert_equal(null, ret_call(RetentionDibsReader::class, 'read', 7), 'off read is unknown');
    $good = ret_closed(7, 'CLOSED');
    foreach ([
        ['id' => 7, 'state' => 'OPEN'], $good,
        ['raw' => 'not JSON'], ['exit' => 3], ['id' => 8, 'state' => 'OPEN'],
        ['id' => 7, 'state' => 'DONE'], ['id' => 7, 'state' => 'CLOSED'],
        ['id' => 7, 'state' => 'CLOSED', 'closing' => ['closedAt' => 'bad']],
        ['id' => 7, 'state' => 'OPEN', 'parent' => ['state' => 1]],
    ] as $i => $reply) {
        ret_steps([7 => $reply]);
        $expected = match ($i) {
            0 => ['state' => 'OPEN', 'closed_at' => null, 'parent_state' => null],
            1 => ['state' => 'CLOSED', 'closed_at' => RET_NOW - 40 * RET_DAY, 'parent_state' => 'CLOSED'],
            default => null,
        };
        assert_equal($expected, ret_call(RetentionDibsReader::class, 'read', 7), "reader case $i");
        assert_equal("1\t7\n", (string)@file_get_contents((string)getenv('STEP_STUB_LOG')), 'one numeric positional argument');
    }
    ret_steps([7 => ['sleep' => 3] + $good]);
    putenv('SESSIONEER_STEP_CMD_TIMEOUT_SECONDS=1');
    $start = microtime(true);
    assert_equal(null, ret_call(RetentionDibsReader::class, 'read', 7), 'timeout is unknown');
    assert_true(microtime(true) - $start < 2.8, 'timeout bounds subprocess');
});

test_exit();
