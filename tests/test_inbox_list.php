<?php

declare(strict_types=1);

/**
 * Phase 3 (dashboard Inbox), the host's `list` reply and InboxService::annotate(). Written before the implementation,
 * from the Contract only; everything runs on an isolated HOME_ROOT, sessions database and sidecar dir with headless
 * Claude sidecars (no process, no tmux, no manager). Intent notes per group:
 *  - annotate: a batch of rows gains record, seen and inbox, in the same order, with the rest of each row untouched;
 *    `blocks` counts the listed sessions that wait on a session with a live entry; waiting-since is kept across calls;
 *  - interactive: the warning counts non-worker sessions in the four needs_* buckets, running, your_move or problem, exactly;
 *    the limit is host config, default 3;
 *  - list action: every real row carries the three keys (Contract 1), unread/changes follow what was stored and
 *    viewed, a pending prompt's since is the first observation and survives later lists, and a conversation-less
 *    row has an empty record and seen null;
 *  - inbox_config: the list reply carries the host config the page needs (Contract 11.5), session_detail the
 *    record, seen and inbox of its row (Contract 11.6);
 *  - detail and filters (Contract 13.4, 13.5): session_detail computes inbox without writing wait times (since equals the
 *    list's, other sessions' stored wait times survive, blocks counts the sessions that wait on it); a tag_filter list
 *    observes nothing and deletes nothing; a flow decision may come from offer.decision;
 *  - degrade: a broken session_seen table leaves `list` ok with seen null (Contract 9);
 *  - config docs (Contract 14.11): every Inbox host key is documented in host-agent/.env.example (the host agent's
 *    file), and the root .env.example (the web container's) does not mention them;
 *  - push tick: the push-check timer script observes pending prompts whether or not Web Push is configured (Contract 2).
 */

require __DIR__ . '/lib/session_state.php';
require __DIR__ . '/lib/inbox.php';

$root = state_env('inbox-list');
putenv('CLAUDE_BIN=' . $root . '/no-such-claude');
putenv('HEADLESS_SYNC_SECONDS=0');
putenv('INBOX_INTERACTIVE_LIMIT');
require_once dirname(__DIR__) . '/host-agent/lib/Sessions.php';

use HostAgent\Services\InboxService;
use HostAgent\Stores\InboxWaitStore;
use HostAgent\Stores\SessionSeenStore;
use HostAgent\Stores\SessionStateStore;
use HostAgent\Stores\SessionStatusStore;
use HostAgent\Stores\SidecarStore;
use HostAgent\Stores\SqliteDb;

/** A time near now: the seen store prunes old rows on write, so small invented stamps would vanish at once. */
function ibl_t(int $offset): int
{
    static $base = null;
    $base ??= time() - 20000;

    return $base + $offset;
}

/** @return array<string, mixed> a listed row, the way the `list` action builds it, for annotate() */
function ibl_row(string $name, ?string $conversation, array $over = []): array
{
    return $over + [
        'name' => $name, 'agent_session_id' => $conversation, 'title' => "Title {$name}", 'activity' => ibl_t(9800), 'working' => false,
        'blocked_reason' => null, 'last_turn_error' => null, 'quota_exhausted' => null, 'waiting_on' => [], 'tags' => [],
        'workdir' => '/home/u/www/alpha', 'kind' => 'user', 'prompt_options' => [], 'prompt_request_id' => null,
        'last_message' => ['role' => 'assistant', 'line' => 6],
    ];
}

inbox_group('annotate: the three keys and what they are built from', static function (): void {
    SessionStateStore::merge('conv-a', ['goal' => 'Name the project', 'task' => 5, 'state' => 'Waiting on Andres: pick a name'], ibl_t(9000));
    SessionSeenStore::mark('conv-b', ibl_t(9500), 7);
    $rows = [
        ibl_row('A', 'conv-a'),
        ibl_row('B', 'conv-b', ['working' => true]),
        ibl_row('C', null),
        ibl_row('D', 'conv-d'),
    ];
    $out = InboxService::annotate($rows, ibl_t(10000));
    assert_equal(['A', 'B', 'C', 'D'], array_column($out, 'name'), 'the rows come back in the order they went in');
    assert_equal('Title A', $out[0]['title'] ?? null, 'and keep every key they had');
    foreach ($out as $row) {
        assert_true(array_key_exists('record', $row) && array_key_exists('seen', $row) && is_array($row['inbox'] ?? null), "row {$row['name']} has record, seen and inbox");
    }
    assert_equal(SessionStateStore::read('conv-a'), $out[0]['record'], 'the record is what SessionStateStore holds');
    assert_equal(['value' => 'Name the project', 'at' => ibl_t(9000)], $out[0]['record']['goal'] ?? null, 'as {value, at} per field');
    assert_equal(null, $out[0]['seen'], 'never viewed: seen is null');
    assert_equal(['at' => ibl_t(9500), 'line' => 7], $out[1]['seen'], 'a viewed conversation: seen is {at, line}');
    assert_equal([], (array)$out[2]['record'], 'a row with no conversation id has an empty record');
    assert_equal(null, $out[2]['seen'], 'and seen null');
    assert_equal([], (array)$out[3]['record'], 'a conversation with nothing stored has an empty record');
    assert_equal('needs_decide', $out[0]['inbox']['bucket'], 'A: the legacy status line makes it needs_decide');
    assert_equal(ibl_t(9000), $out[0]['inbox']['since'], 'A: since is the status line stamp');
    assert_equal(true, $out[0]['inbox']['unread'], 'A: the agent spoke last and it was never viewed');
    assert_equal('running', $out[1]['inbox']['bucket'], 'B: working');
    assert_equal(true, $out[1]['inbox']['unread'], 'B: activity is after the view');
    assert_equal('idle', $out[2]['inbox']['bucket'], 'C: nothing recorded');
    assert_equal(false, $out[2]['inbox']['unread'], 'C: no conversation, never unread');
    assert_equal('alpha', $out[0]['inbox']['project']['label'], 'the project comes from the working directory');
    assert_equal([], InboxService::annotate([], ibl_t(10000)), 'no rows, no rows');
});

inbox_group('annotate: changes since the last view', static function (): void {
    SessionStateStore::merge('conv-ch', ['goal' => 'G', 'now' => 'writing', 'last_test' => ['command' => 'x', 'ok' => true]], ibl_t(9000));
    SessionSeenStore::mark('conv-ch', ibl_t(8000), 1);
    $out = InboxService::annotate([ibl_row('ch', 'conv-ch')], ibl_t(10000));
    assert_equal(['goal', 'now', 'last_test'], $out[0]['inbox']['changes'], 'everything stamped after the view is listed');
    SessionSeenStore::mark('conv-ch', ibl_t(9500), 2);
    $out = InboxService::annotate([ibl_row('ch', 'conv-ch')], ibl_t(10000));
    assert_equal([], $out[0]['inbox']['changes'], 'viewing again clears them');
    SessionStateStore::merge('conv-ch', ['now' => 'testing'], ibl_t(9700));
    $out = InboxService::annotate([ibl_row('ch', 'conv-ch')], ibl_t(10000));
    assert_equal(['now'], $out[0]['inbox']['changes'], 'and a later change shows up alone');
});

inbox_group('annotate: blocks', static function (): void {
    $live = static fn (string $name, string $state = 'live'): array => ['name' => $name, 'state' => $state, 'since' => ibl_t(9000)];
    $rows = [
        ibl_row('T', 'conv-t'),
        ibl_row('U', 'conv-u'),
        ibl_row('V', 'conv-v', ['waiting_on' => [$live('T'), $live('ghost'), $live('U', 'ended')]]),
        ibl_row('W', 'conv-w', ['waiting_on' => [$live('T')]]),
        ibl_row('X', null, ['waiting_on' => [$live('T'), $live('V')]]),
    ];
    $out = array_column(InboxService::annotate($rows, ibl_t(10000)), 'inbox', 'name');
    assert_equal(3, $out['T']['blocks'], 'T is waited on by V, W and X');
    assert_equal(0, $out['U']['blocks'], 'an ended entry does not block');
    assert_equal(1, $out['V']['blocks'], 'V is waited on by X');
    assert_equal(0, $out['W']['blocks'], 'W is waited on by nobody');
    assert_equal(0, $out['X']['blocks'], 'neither is X, and a target that is not listed is just ignored');
});

inbox_group('annotate: the waiting time of a pending prompt', static function (): void {
    $prompt = static fn (string $requestId, array $over = []): array => ibl_row('P', 'conv-p', $over + ['blocked_reason' => 'Allow Bash?', 'prompt_request_id' => $requestId, 'prompt_options' => [['number' => 1, 'label' => 'Yes'], ['number' => 2, 'label' => 'No']]]);
    $since = static fn (array $rows, int $now): mixed => InboxService::annotate($rows, $now)[0]['inbox']['since'] ?? 'missing';
    assert_equal(20000, $since([$prompt('r1')], 20000), 'first sight: since is the observation time');
    assert_equal(20000, $since([$prompt('r1')], 20500), 'the same prompt keeps it');
    assert_equal(21000, $since([$prompt('r2')], 21000), 'a new prompt replaces it');
    assert_equal(ibl_t(9800), $since([ibl_row('P', 'conv-p')], 21500), 'once answered, since is plain activity again');
    assert_equal(22000, $since([$prompt('r2')], 22000), 'the same request id after a gap is a new wait');
    $other = ibl_row('Q', 'conv-q');
    assert_equal(22000, $since([$prompt('r2'), $other], 22500), 'with other rows around, unchanged');
    InboxService::annotate([$other], 23500);
    assert_equal(24000, $since([$prompt('r2')], 24000), 'a session that was not listed in between starts a new wait');
});

inbox_group('project_of: the main repository of the folder, unless tagged', static function () use ($root): void {
    $repo = $root . '/code/shop-front';
    $tree = $root . '/code/shop-front-wt';
    mkdir($repo . '/.git/worktrees/wt', 0700, true);
    mkdir($repo . '/src/lib', 0700, true);
    mkdir($tree . '/src', 0700, true);
    file_put_contents($tree . '/.git', "gitdir: {$repo}/.git/worktrees/wt\n");
    $of = static fn (array $row): array => InboxService::project_of($row);

    foreach ([$repo, $repo . '/src/lib/', $tree, $tree . '/src'] as $dir) {
        assert_equal(['key' => 'shop front', 'label' => 'shop-front'], $of(['workdir' => $dir]), "{$dir} belongs to the main checkout");
    }

    assert_equal(['key' => 'gone', 'label' => 'gone'], $of(['workdir' => $root . '/code/gone']), 'a missing folder keeps its own name');
    assert_equal(['key' => 'shop front', 'label' => 'shop front'], $of(['workdir' => $root, 'tags' => ['project shop front']]), 'a tag wins and shares the folder key');
});

inbox_group('interactive_count and interactive_limit', static function (): void {
    $r = static fn (string $bucket, string $kind = 'user'): array => ['kind' => $kind, 'inbox' => ['bucket' => $bucket]];
    assert_equal(0, InboxService::interactive_count([]), 'no rows: 0');
    assert_equal(3, InboxService::interactive_count([$r('needs_prompt'), $r('running'), $r('your_move')]), 'exactly 3 interactive sessions');
    assert_equal(4, InboxService::interactive_count([$r('needs_run'), $r('running'), $r('your_move'), $r('problem')]), 'a fourth makes 4');
    assert_equal(4, InboxService::interactive_count([$r('needs_prompt'), $r('needs_run'), $r('needs_review'), $r('needs_decide')]), 'each of the four needs_* buckets counts');
    assert_equal(0, InboxService::interactive_count([$r('needs_you')]), 'the old needs_you bucket no longer counts');
    assert_equal(0, InboxService::interactive_count([$r('waiting'), $r('idle'), $r('waiting')]), 'waiting and idle do not count');
    assert_equal(1, InboxService::interactive_count([$r('needs_prompt', 'worker'), $r('needs_run', 'worker'), $r('needs_review', 'worker'), $r('needs_decide', 'worker'), $r('running', 'worker'), $r('your_move', 'worker'), $r('problem', 'worker'), $r('needs_decide')]), 'workers never count');
    assert_equal(2, InboxService::interactive_count([['inbox' => ['bucket' => 'running']], ['kind' => null, 'inbox' => ['bucket' => 'problem']]]), 'a row with no kind is not a worker');
    assert_equal(5, InboxService::interactive_count(array_fill(0, 5, $r('running'))), 'a repeated bucket counts every row');
    assert_equal(3, InboxService::interactive_limit(), 'the default limit is 3');
    putenv('INBOX_INTERACTIVE_LIMIT=5');
    assert_equal(5, InboxService::interactive_limit(), 'INBOX_INTERACTIVE_LIMIT sets it');
    putenv('INBOX_INTERACTIVE_LIMIT');
    assert_equal(3, InboxService::interactive_limit(), 'and unsetting it restores the default');
});

inbox_group('list action: every row carries record, seen and inbox', static function () use ($root): void {
    inbox_make_session($root, 'claude-headless-1700000001', 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa');
    inbox_make_session($root, 'claude-headless-1700000002', null, [], ['status' => 'idle'], ['dir' => 'beta']);
    SessionStateStore::merge('aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa', ['goal' => 'Ship Phase 3', 'state' => 'All planned work is done.', 'task' => 42], time() - 500);
    $rows = inbox_listed();
    $a = $rows['claude-headless-1700000001'] ?? [];
    $b = $rows['claude-headless-1700000002'] ?? [];
    assert_equal(2, count($rows), 'both sessions are listed');
    assert_equal('idle', $a['status'] ?? null, 'the existing keys are still there (status)');
    assert_equal('assistant', $a['last_message']['role'] ?? null, 'and last_message');
    assert_equal('Ship Phase 3', $a['record']['goal']['value'] ?? null, 'the stored record rides along');
    assert_true(array_key_exists('seen', $a) && $a['seen'] === null, 'seen is null for a conversation nobody viewed');
    assert_equal('your_move', $a['inbox']['bucket'] ?? null, 'the status line decides the bucket');
    assert_equal('alpha', $a['inbox']['project']['label'] ?? null, 'the project is the working directory name');
    assert_equal(true, $a['inbox']['unread'] ?? null, 'the agent spoke last and nothing was viewed: unread');
    assert_equal(0, $a['inbox']['blocks'] ?? null, 'nobody waits on it');
    assert_equal([], $a['inbox']['changes'] ?? 'missing', 'never viewed: no changes');
    assert_true(array_key_exists('record', $b) && (array)$b['record'] === [], 'a session with no conversation id has an empty record');
    assert_true(array_key_exists('seen', $b) && $b['seen'] === null, 'and seen null');
    assert_equal('beta', $b['inbox']['project']['label'] ?? null, 'its project comes from its own directory');
    assert_equal(false, $b['inbox']['unread'] ?? null, 'and it is never unread');
    assert_equal('idle', $b['inbox']['bucket'] ?? null, 'and idle');
});

inbox_group('list action: tags, waiting_on, viewing', static function () use ($root): void {
    $conv = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';
    inbox_make_session($root, 'claude-headless-1700000011', $conv, [['user', 'Go'], ['assistant', 'Done.']], ['status' => 'idle']);
    inbox_make_session($root, 'claude-headless-1700000012', null);
    SidecarStore::set_tags('claude-headless-1700000011', ['urgent', 'project Breach Check']);
    SidecarStore::set_waiting_on('claude-headless-1700000012', [['name' => 'claude-headless-1700000011', 'since' => time() - 60]]);
    $rows = inbox_listed();
    $row = $rows['claude-headless-1700000011'];
    assert_equal(['key' => 'breach check', 'label' => 'Breach Check'], $row['inbox']['project'] ?? null, 'a `project ...` tag names the project');
    assert_equal(1, $row['inbox']['blocks'] ?? null, 'the session another one waits on has blocks 1');
    assert_equal('waiting', $rows['claude-headless-1700000012']['inbox']['bucket'] ?? null, 'and the waiting session is in the waiting bucket');
    assert_equal(true, $row['inbox']['unread'] ?? null, 'unread before a view');
    $viewedAt = time() + 5;
    SessionSeenStore::mark($conv, $viewedAt, 2);
    $row = inbox_listed()['claude-headless-1700000011'];
    assert_equal(['at' => $viewedAt, 'line' => 2], $row['seen'] ?? null, 'seen reflects the stored view');
    assert_equal(false, $row['inbox']['unread'] ?? null, 'a view after the last activity: read');
    SessionStateStore::merge($conv, ['now' => 'a new thing'], $viewedAt + 15);
    $row = inbox_listed()['claude-headless-1700000011'];
    assert_equal(['now'], $row['inbox']['changes'] ?? null, 'a field stamped after the view is a change');
});

inbox_group('list action: a pending prompt is timed from its first observation', static function () use ($root): void {
    $conv = 'cccccccc-3333-4333-8333-cccccccccccc';
    $name = 'claude-headless-1700000021';
    inbox_make_session($root, $name, $conv, [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-A')]);
    $first = inbox_listed()[$name] ?? [];
    $t1 = $first['inbox']['since'] ?? null;
    assert_equal('needs_prompt', $first['inbox']['bucket'] ?? null, 'a pending prompt is needs_prompt');
    assert_true(is_int($t1) && abs($t1 - time()) <= 2, 'its since is about now (first observation)');
    sleep(2);
    assert_equal($t1, inbox_listed()[$name]['inbox']['since'] ?? null, 'a later list keeps the first observation time');
    SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => inbox_prompt('req-B')]);
    $changed = inbox_listed()[$name]['inbox']['since'] ?? null;
    assert_true(is_int($changed) && $changed >= $t1 + 2, 'a different prompt restarts it');
    SessionStatusStore::update_status($name, ['status' => 'idle', 'blocked' => null]);
    $after = inbox_listed()[$name]['inbox'] ?? [];
    assert_equal('idle', $after['bucket'] ?? null, 'once answered it is idle');
    $obs = InboxWaitStore::observe([['name' => $name, 'blocked_reason' => 'Do you want to proceed?', 'prompt_request_id' => 'req-B', 'prompt_options' => []]], 5);
    assert_equal(5, $obs[$name] ?? null, 'the answered prompt left no wait time behind');
});

inbox_group('list action: inbox_config carries the host config', static function (): void {
    putenv('INBOX_INTERACTIVE_LIMIT');
    putenv('INBOX_SUMMARY_ENABLED');
    putenv('TASK_URL_TEMPLATE');
    $config = dispatch_action(['action' => 'list'])['inbox_config'] ?? null;
    assert_true(is_array($config), 'the list reply has a top-level inbox_config');
    $config = (array)$config;
    assert_equal(['away', 'interactive_limit', 'summary_enabled', 'task_url_template'], inbox_sorted(array_keys($config)), 'with exactly the four documented keys (Phase 4 adds away)');
    assert_true(array_key_exists('away', $config) && $config['away'] === null, 'away is null while nobody is away');
    assert_equal(3, $config['interactive_limit'] ?? null, 'the interactive limit defaults to 3');
    assert_true(is_bool($config['summary_enabled'] ?? null), 'summary_enabled is a boolean');
    assert_true(array_key_exists('task_url_template', $config) && $config['task_url_template'] === null, 'the task url template is null when unset');
    putenv('INBOX_INTERACTIVE_LIMIT=5');
    putenv('INBOX_SUMMARY_ENABLED=0');
    putenv('TASK_URL_TEMPLATE=https://tasks.example/{id}');
    $config = (array)(dispatch_action(['action' => 'list'])['inbox_config'] ?? []);
    assert_equal(5, $config['interactive_limit'] ?? null, 'INBOX_INTERACTIVE_LIMIT is reported');
    assert_equal(false, $config['summary_enabled'] ?? null, 'INBOX_SUMMARY_ENABLED=0 is reported as false');
    assert_equal('https://tasks.example/{id}', $config['task_url_template'] ?? null, 'TASK_URL_TEMPLATE is reported as set');
    putenv('INBOX_SUMMARY_ENABLED=1');
    assert_equal(true, ((array)(dispatch_action(['action' => 'list'])['inbox_config'] ?? []))['summary_enabled'] ?? null, 'INBOX_SUMMARY_ENABLED=1 is reported as true');
    putenv('INBOX_INTERACTIVE_LIMIT');
    putenv('INBOX_SUMMARY_ENABLED');
    putenv('TASK_URL_TEMPLATE');
});

inbox_group('session_detail carries record, seen and inbox for its row', static function () use ($root): void {
    $conv = 'eeeeeeee-5555-4555-8555-eeeeeeeeeeee';
    $name = 'claude-headless-1700000041';
    inbox_make_session($root, $name, $conv, [['user', 'Go'], ['assistant', 'Done.']], ['status' => 'idle']);
    SessionStateStore::merge($conv, ['goal' => 'Detail goal', 'state' => 'Waiting on Andres: pick'], time() - 300);
    SessionSeenStore::mark($conv, time() - 1000, 1);
    $row = inbox_listed()[$name] ?? [];
    $detail = dispatch_action(['action' => 'session_detail', 'session' => $name]);
    assert_equal(true, $detail['ok'] ?? null, 'session_detail succeeds' . (($detail['ok'] ?? false) === true ? '' : ' - got ' . json_encode($detail)));
    assert_equal('Detail goal', $detail['record']['goal']['value'] ?? null, 'the detail has the stored record');
    assert_equal($row['seen'] ?? 'x', $detail['seen'] ?? 'y', 'and the same seen as the list row');
    assert_equal('needs_decide', $detail['inbox']['bucket'] ?? null, 'and its inbox bucket');
    assert_equal($row['inbox'] ?? 'x', $detail['inbox'] ?? 'y', 'identical to the list row inbox');
    $none = 'claude-headless-1700000042';
    inbox_make_session($root, $none, null, []);
    $bare = dispatch_action(['action' => 'session_detail', 'session' => $none]);
    assert_true(array_key_exists('record', $bare) && (array)$bare['record'] === [] && array_key_exists('seen', $bare) && $bare['seen'] === null && is_array($bare['inbox'] ?? null), 'a session with no conversation: empty record, seen null, an inbox block');
});

inbox_group('annotate: the flow decision is the row flow, else offer.decision (Contract 13.1)', static function (): void {
    $bucket = static fn (array $over): string => (string)(InboxService::annotate([ibl_row('F', 'conv-f', $over)], ibl_t(10000))[0]['inbox']['bucket'] ?? 'missing');
    assert_equal('waiting', $bucket(['flow' => null, 'offer' => ['decision' => 'PARK']]), 'offer.decision PARK alone is waiting');
    assert_equal('waiting', $bucket(['offer' => ['decision' => 'WAIT']]), 'WAIT with no flow key is waiting');
    assert_equal('your_move', $bucket(['flow' => null, 'offer' => ['decision' => 'ROTATE']]), 'ROTATE alone is your_move');
    assert_equal('idle', $bucket(['flow' => null, 'offer' => null]), 'neither is idle');
    assert_equal('idle', $bucket(['flow' => ['state' => 'OK'], 'offer' => ['decision' => 'PARK']]), 'a row flow wins over the offer');
});

inbox_group('session_detail: since is the list\'s, no wait time is written, other sessions\' survive', static function () use ($root): void {
    $convA = 'ffffffff-6666-4666-8666-ffffffffff01';
    $convB = 'ffffffff-6666-4666-8666-ffffffffff02';
    $a = 'claude-headless-1700000051';
    $b = 'claude-headless-1700000052';
    inbox_make_session($root, $a, $convA, [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-da')]);
    inbox_make_session($root, $b, $convB, [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-db')]);
    $first = inbox_listed();
    $sinceA = $first[$a]['inbox']['since'] ?? null;
    $sinceB = $first[$b]['inbox']['since'] ?? null;
    assert_true(is_int($sinceA) && is_int($sinceB), 'both pending prompts were observed by the list');
    sleep(2);
    $detail = dispatch_action(['action' => 'session_detail', 'session' => $a]);
    assert_equal('needs_prompt', $detail['inbox']['bucket'] ?? null, 'the detail of a pending prompt is needs_prompt');
    assert_equal($sinceA, $detail['inbox']['since'] ?? null, 'and its since is the stored first-seen time, the same as the list\'s');
    dispatch_action(['action' => 'session_detail', 'session' => $b]);
    $again = inbox_listed();
    assert_equal($sinceA, $again[$a]['inbox']['since'] ?? null, 'a detail call changed nothing for the session it read');
    assert_equal($sinceB, $again[$b]['inbox']['since'] ?? null, 'nor for another session\'s stored wait time');

    $c = 'claude-headless-1700000053';
    inbox_make_session($root, $c, 'ffffffff-6666-4666-8666-ffffffffff03', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-dc')]);
    $before = time();
    $detailC = dispatch_action(['action' => 'session_detail', 'session' => $c]);
    assert_equal('needs_prompt', $detailC['inbox']['bucket'] ?? null, 'a never listed pending prompt is needs_prompt in its detail');
    assert_true(is_int($detailC['inbox']['since'] ?? null), 'with an int since (its activity: nothing is stored yet)');
    sleep(2);
    $listedC = inbox_listed()[$c]['inbox']['since'] ?? null;
    assert_true(is_int($listedC) && $listedC >= $before + 1, 'the detail stored nothing: the first list observes it later (since ' . json_encode($listedC) . ', detail at ' . $before . ')');
});

inbox_group('session_detail: blocks counts the tracked sessions that wait on it', static function () use ($root): void {
    $target = 'claude-headless-1700000061';
    $waiter = 'claude-headless-1700000062';
    $second = 'claude-headless-1700000063';
    inbox_make_session($root, $target, 'ffffffff-6666-4666-8666-ffffffffff11');
    inbox_make_session($root, $waiter, null);
    inbox_make_session($root, $second, null);
    SidecarStore::set_waiting_on($waiter, [['name' => $target, 'since' => time() - 60]]);
    SidecarStore::set_waiting_on($second, [['name' => $target, 'since' => time() - 30]]);
    assert_equal(2, dispatch_action(['action' => 'session_detail', 'session' => $target])['inbox']['blocks'] ?? null, 'two other sessions wait on it: blocks 2');
    assert_equal(0, dispatch_action(['action' => 'session_detail', 'session' => $waiter])['inbox']['blocks'] ?? null, 'a session nobody waits on has blocks 0');
});

inbox_group('list with a tag_filter observes nothing and deletes nothing (Contract 13.5)', static function () use ($root): void {
    $d = 'claude-headless-1700000071';
    $e = 'claude-headless-1700000072';
    inbox_make_session($root, $d, 'ffffffff-6666-4666-8666-ffffffffff21', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-fd')]);
    inbox_make_session($root, $e, 'ffffffff-6666-4666-8666-ffffffffff22', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('req-fe')]);
    SidecarStore::set_tags($d, ['urgent']);
    $first = inbox_listed();
    $sinceD = $first[$d]['inbox']['since'] ?? null;
    $sinceE = $first[$e]['inbox']['since'] ?? null;
    assert_true(is_int($sinceD) && is_int($sinceE), 'both pending prompts were observed by an unfiltered list');
    sleep(2);
    $filtered = dispatch_action(['action' => 'list', 'tag_filter' => ['urgent']]);
    $names = array_column($filtered['sessions'] ?? [], 'name');
    assert_true(in_array($d, $names, true) && !in_array($e, $names, true), 'the filtered list holds only the tagged session');
    $after = inbox_listed();
    assert_equal($sinceE, $after[$e]['inbox']['since'] ?? null, 'the session the filter left out kept its wait time (not deleted, not restarted)');
    assert_equal($sinceD, $after[$d]['inbox']['since'] ?? null, 'and the tagged one kept its own');
});

inbox_group('push-check timer observes pending prompts, configured or not', static function () use ($root): void {
    $name = 'claude-headless-1700000031';
    inbox_make_session($root, $name, 'dddddddd-4444-4444-8444-dddddddddddd', [['user', 'Go'], ['assistant', 'May I?']], ['status' => 'blocked', 'blocked' => inbox_prompt('push-req')]);
    $rowFor = static fn (string $requestId): array => ['name' => 'claude-headless-1700000031', 'blocked_reason' => 'Do you want to proceed?', 'prompt_request_id' => $requestId, 'prompt_options' => []];
    $tick = static function (array $env): int {
        $base = array_diff_key(getenv(), ['VAPID_PUBLIC_KEY' => 1, 'VAPID_PRIVATE_KEY' => 1, 'SESSIONEER_SELF' => 1, 'SESSIONEER_SESSION_NAME' => 1]);
        $process = proc_open(['php', dirname(__DIR__) . '/host-agent/push_trigger.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env + $base);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        return proc_close($process);
    };
    $before = time();
    assert_equal(0, $tick([]), 'the tick runs with no Web Push configured');
    $seen = InboxWaitStore::observe([$rowFor('push-req')], 5)[$name] ?? null;
    assert_true(is_int($seen) && $seen >= $before && $seen <= time(), 'it recorded the pending prompt (since is the tick time, not the later probe)');
    SessionStatusStore::update_status($name, ['status' => 'idle', 'blocked' => null]);
    $tick([]);
    assert_equal(7, InboxWaitStore::observe([$rowFor('push-req')], 7)[$name] ?? null, 'a tick that finds the prompt gone drops its wait time');
    SessionStatusStore::update_status($name, ['status' => 'blocked', 'blocked' => inbox_prompt('push-req-2')]);
    SqliteDb::reset_connections_for_tests();
    $before = time();
    assert_equal(0, $tick(['VAPID_PUBLIC_KEY' => 'fake-public-key', 'VAPID_PRIVATE_KEY' => 'fake-private-key']), 'the tick runs with (fake) Web Push keys and no subscribers');
    $seen = InboxWaitStore::observe([$rowFor('push-req-2')], 5)[$name] ?? null;
    assert_true(is_int($seen) && $seen >= $before && $seen <= time(), 'it recorded the pending prompt then too');
});

inbox_group('degrade: a broken session_seen table leaves list ok with seen null (Contract 9)', static function () use ($root): void {
    inbox_make_session($root, 'claude-headless-1700000081', 'ffffffff-6666-4666-8666-ffffffffff31');
    SessionSeenStore::mark('ffffffff-6666-4666-8666-ffffffffff31', time(), 2);
    $pdo = new PDO('sqlite:' . \HostAgent\Services\Config::sessions_sqlite_path());
    $columns = array_values(array_filter($pdo->query('PRAGMA table_info(session_seen)')->fetchAll(PDO::FETCH_ASSOC), static fn (array $c): bool => (int)$c['pk'] === 0));
    assert_true($columns !== [], 'the session_seen table exists with a non-key column to break');
    $victim = (string)($columns[0]['name'] ?? 'at');
    SqliteDb::reset_connections_for_tests();
    $pdo->exec("ALTER TABLE session_seen RENAME COLUMN \"{$victim}\" TO \"{$victim}_broken\"");

    try {
        $reply = dispatch_action(['action' => 'list']);
        assert_equal(true, $reply['ok'] ?? null, 'list is still ok' . (($reply['ok'] ?? false) === true ? '' : ' - got ' . json_encode($reply)));
        $row = inbox_listed()['claude-headless-1700000081'] ?? null;
        assert_true(is_array($row), 'the session is still listed');
        assert_true(is_array($row) && array_key_exists('seen', $row) && $row['seen'] === null, 'with seen null');
        assert_true(is_array($row) && is_array($row['inbox'] ?? null) && is_string($row['inbox']['bucket'] ?? null), 'and a full inbox block');
    } finally {
        SqliteDb::reset_connections_for_tests();
        $pdo->exec("ALTER TABLE session_seen RENAME COLUMN \"{$victim}_broken\" TO \"{$victim}\"");
        SqliteDb::reset_connections_for_tests();
    }

    assert_equal(true, dispatch_action(['action' => 'list'])['ok'] ?? null, 'and list is ok again once the table is back');
});

assert_true(str_starts_with(\HostAgent\Services\Config::sessions_sqlite_path(), sys_get_temp_dir() . '/sessioneer-test-state-inbox-list-'), 'everything above ran on the isolated sessions database');

inbox_group('config docs: the Inbox keys live in host-agent/.env.example, not the root .env.example (Contract 14.11)', static function (): void {
    $host = (string)@file_get_contents(dirname(__DIR__) . '/host-agent/.env.example');
    $web = (string)@file_get_contents(dirname(__DIR__) . '/.env.example');
    assert_true($host !== '' && $web !== '', 'both example files exist');

    foreach (['INBOX_INTERACTIVE_LIMIT', 'INBOX_SUMMARY_ENABLED', 'INBOX_SUMMARY_MODEL', 'INBOX_SUMMARY_PROFILE', 'TASK_URL_TEMPLATE'] as $key) {
        assert_true(preg_match('/^#?\s*' . $key . '=/m', $host) === 1, "host-agent/.env.example documents {$key}");
        assert_true(!str_contains($web, $key), "the root .env.example does not mention {$key}");
    }

    assert_true(!str_contains($web, 'INBOX_'), 'nor any other INBOX_ key');
});

test_exit();
