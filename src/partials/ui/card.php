<?php
  $isWorker = $kind === 'worker';
  $readOnly = $runtime !== 'headless';
  $hasFreeText = false;
  foreach ($promptOptions as $opt) {
    if (stripos((string)$opt['label'], 'type something') !== false) { $hasFreeText = true; }
  }
  $ib = $inbox ?? null;
  $searchText = implode(' ', array_merge([$name, $title, (string)$workdir, (string)$conversationId, (string)$agentLabel, (string)$agentId, (string)($ib['projectLabel'] ?? ''), (string)($ib['stateLine'] ?? ''), (string)$blockedReason, (string)$preview], $tags));
?>
<?php /* Whole-card tap target: the title link stretches over the card (.ui-link-cover::after); anything interactive sits above it. */ ?>
<article class="ui-card ui-status-<?= $this->e($status) ?><?= $depth > 0 ? ' ui-card-child ui-depth-' . (int)$depth : '' ?><?= $quotaOut ? ' ui-quota-out' : '' ?>" data-search="<?= $this->e($searchText) ?>" data-tags="<?= $this->e(implode(',', $tags)) ?>" data-session="<?= $this->e($name) ?>" data-agent="<?= $this->e(strtolower($agentId)) ?>" data-agent-label="<?= $this->e($agentLabel) ?>"<?= $profile !== null ? ' data-profile="' . $this->e(strtolower($profile)) . '" data-profile-label="' . $this->e($profile) . '"' : '' ?><?= $launchedBy !== null ? ' data-parent="' . $this->e($launchedBy) . '"' : '' ?> data-writable="<?= $writable ? 1 : 0 ?>" data-status="<?= $this->e($status) ?>" data-kind="<?= $this->e($kind) ?>" data-starred="<?= $starred ? 1 : 0 ?>" data-pinned="<?= $pinned ? 1 : 0 ?>"<?= $quotaOut ? ' data-quota="out"' : '' ?> data-has-wake="<?= !empty($pendingWake['count']) ? '1' : '0' ?>"<?php if ($ib !== null): ?> data-bucket="<?= $this->e($ib['bucket']) ?>" data-since="<?= $ib['since'] !== null ? (int)$ib['since'] : '' ?>" data-activity="<?= (int)$ib['activity'] ?>" data-project="<?= $this->e($ib['projectKey']) ?>" data-project-label="<?= $this->e($ib['projectLabel']) ?>" data-color="<?= (int)$ib['color'] ?>" data-unread="<?= $ib['unread'] ? 1 : 0 ?>" data-depth="<?= (int)$depth ?>"<?php endif ?>>
  <div class="ui-card-main">
    <div class="ui-card-head">
      <input type="checkbox" class="ui-select-box" data-select aria-label="Select <?= $this->e($title) ?>"<?= $writable ? '' : ' disabled' ?>>
      <span class="ui-dot ui-dot-<?= $this->e($status) ?>" role="img" aria-label="<?= $this->e($status === 'blocked' ? 'needs input' : $status) ?>"></span>
      <?php if ($ib !== null && $ib['unread']): ?><span class="ui-unread-dot" role="img" aria-label="unread"></span><?php endif ?>
      <a class="ui-title ui-link-cover" href="/session?session=<?= urlencode($name) ?>" data-title><?= $this->e($title) ?></a>
      <button type="button" class="ui-icon-btn ui-star<?= $starred ? ' is-on' : '' ?>" data-act="star" aria-pressed="<?= $starred ? 'true' : 'false' ?>" aria-label="<?= $starred ? 'Unstar' : 'Star' ?> session"><?= $starred ? '&#9733;' : '&#9734;' ?></button>
      <button type="button" class="ui-icon-btn ui-pin<?= $pinned ? ' is-on' : '' ?>" data-act="pin" aria-pressed="<?= $pinned ? 'true' : 'false' ?>" aria-label="<?= $pinned ? 'Unpin' : 'Pin' ?> session (exempt from automatic reaping)" title="<?= $pinned ? 'Pinned: automatic cleanup and rotation reaping leave it alone' : 'Pin to keep automatic cleanup and rotation reaping away' ?>"><svg class="ui-pin-glyph" aria-hidden="true"><use href="#ui-pin-glyph"></use></svg></button>
      <details class="ui-menu">
        <summary class="ui-icon-btn" aria-label="Session actions">&#8943;</summary>
        <div class="ui-menu-list">
          <?php if ($ib !== null): ?><button type="button" data-act="mark-read">Mark read</button><?php endif ?>
          <button type="button" data-act="rename" data-title="<?= $this->e($title) ?>">Rename</button>
          <button type="button" data-act="copy-name">Copy session name</button>
          <?php if ($readOnly && $agentId === 'claude'): ?>
            <button type="button" data-act="switch" data-runtime="headless">Take over</button>
          <?php endif ?>
          <button type="button" class="ui-danger-text" data-act="kill">Kill session</button>
        </div>
      </details>
    </div>

    <div class="ui-sess-name" title="Session name, as agents refer to it"><?= $this->e($name) ?></div>

    <div class="ui-chips">
      <?php if ($ib !== null): ?><button type="button" class="ui-chip ui-chip-project" data-act="focus" data-project="<?= $this->e($ib['projectKey']) ?>" title="Show only this project"><?= $this->e($ib['projectLabel']) ?></button><?php endif ?>
      <?php foreach ($tags as $tag): ?><span class="ui-chip ui-chip-tag"><?= $this->e($tag) ?></span><?php endforeach ?>
      <span class="ui-chip ui-agent-<?= $this->e($agentId) ?>"><?= $this->e($agentPill ?? $agentLabel) ?></span>
      <?php if ($profile !== null): ?><span class="ui-chip ui-chip-profile<?= $profile === 'Work' ? ' ui-chip-work' : '' ?>"><?= $this->e($profile) ?></span><?php endif ?>
      <?php if (!empty($permissionMode)): ?><span class="ui-chip ui-chip-mode" title="Permission mode"><?= $this->e((string)$permissionMode) ?></span><?php endif ?>
      <?php if ($readOnly): ?><span class="ui-chip ui-chip-warn">Terminal, read only</span><?php endif ?>
      <?php if ($isWorker): ?><span class="ui-chip ui-chip-accent">Worker</span><?php endif ?>
      <?php if (!empty($conversationId)): ?><span class="ui-chip ui-chip-id" title="Conversation <?= $this->e((string)$conversationId) ?>">&hellip;<?= $this->e(substr((string)$conversationId, -8)) ?></span><?php endif ?>
      <?php if (!empty($pendingWake)): ?><span class="ui-chip ui-chip-wake" data-wake-at="<?= (int)$pendingWake['next_at'] ?>" data-wake-count="<?= (int)$pendingWake['count'] ?>" title="Next wake-up <?= $this->e((string)$pendingWake['next_at_local']) ?>">&#9200; <?= (int)$pendingWake['count'] ?></span><?php endif ?>
      <?php foreach ($waiting as $w): ?><a class="ui-chip ui-chip-waiting<?= $w['ended'] ? ' is-ended' : '' ?>"<?= $w['ended'] ? ' title="waiting on ' . $this->e($w['name']) . ' (ended)" aria-label="waiting on ' . $this->e($w['name']) . ' (ended)"' : '' ?> href="/session?session=<?= urlencode($w['name']) ?>">waiting on <?= $this->e($w['name']) ?></a><?php endforeach ?>
      <button type="button" class="ui-chip ui-more-toggle" data-act="toggle-more" aria-expanded="false" aria-label="Show details">Details &#9662;</button>
    </div>

    <div class="ui-meta ui-status-line">
      <span class="ui-status-text"><?= $this->e($status === 'blocked' ? 'needs input' : $status) ?></span>
      <?php if ($status === 'working'): ?><div class="ui-thinking" aria-label="Thinking"><i></i><i></i><i></i></div><?php endif ?>
    </div>

    <?php if ($flowHtml !== ''): ?>
      <?= $flowHtml ?>
    <?php endif ?>

    <?php if ($ib !== null && $ib['needsYou']): ?>
      <div class="ui-meta ui-wait-line">
        <?php if ($ib['waiting'] !== null): ?><span class="ui-warn">waiting <?= $this->e($ib['waiting']) ?></span><?php endif ?>
        <?php if ($ib['blocks'] > 0): ?><span>blocks <?= (int)$ib['blocks'] ?></span><?php endif ?>
        <?php foreach ($ib['otherKinds'] as $kind): ?><span class="ui-chip ui-chip-warn" data-other-kind><?= $this->e($kind) ?></span><?php endforeach ?>
      </div>
    <?php endif ?>

    <div class="ui-card-more">
    <?php if ($isWorker && $parentSessionId !== null): ?>
      <div class="ui-muted ui-small">spawned by <a class="ui-inline-link" href="/session?session=<?= urlencode((string)$parentSessionId) ?>"><?= $this->e((string)$parentSessionId) ?></a></div>
    <?php endif ?>
    <?php if (!empty($workdir)): ?><div class="ui-path"><?= $this->e((string)$workdir) ?></div><?php endif ?>

    <div class="ui-meta">
      <span><?= $this->e($relativeTime) ?></span>
      <?php if ($contextPct !== null): ?><span class="<?= $contextPct >= 80 ? 'ui-warn' : '' ?>">ctx <?= $contextPct ?>%</span><?php endif ?>
      <?php if ($worktree !== null): ?><span class="ui-ellipsis"><?= $this->e((string)$worktree) ?></span><?php endif ?>
    </div>

    </div>

    <?php if ($status === 'blocked'): ?>
      <div class="ui-prompt">
        <p class="ui-prompt-title"><?= $this->e(class_exists(\HostAgent\Services\PromptBrief::class) ? \HostAgent\Services\PromptBrief::headline((string)$blockedReason) : (string)$blockedReason) ?></p>
        <?php if ($promptContext !== ''): ?><pre class="ui-prompt-context"><?= $this->e($promptContext) ?></pre><?php endif ?>
        <?php if ($readOnly || $promptIsFolderTrust || $promptHasQuestions || ($promptOptions === [])): ?>
          <?php /* Folder trust can end the session, multi-question needs the whole form, and an option-less prompt has nothing to tap: open the session. */ ?>
          <a class="ui-btn ui-btn-warn" href="/session?session=<?= urlencode($name) ?>"><?= $readOnly ? 'Open session' : 'Open session to answer' ?></a>
        <?php else: ?>
          <div class="ui-options">
            <?php foreach ($promptOptions as $opt): ?>
              <?php if (stripos((string)$opt['label'], 'type something') !== false): ?>
                <a class="ui-btn ui-btn-quiet" href="/session?session=<?= urlencode($name) ?>"><?= (int)$opt['number'] ?>. <?= $this->e((string)$opt['label']) ?></a>
              <?php else: ?>
                <button type="button" class="ui-btn ui-btn-warn" data-act="answer" data-option="<?= (int)$opt['number'] ?>" data-label="<?= $this->e((string)$opt['label']) ?>"><?= (int)$opt['number'] ?>. <?= $this->e((string)$opt['label']) ?></button>
              <?php endif ?>
            <?php endforeach ?>
          </div>
        <?php endif ?>
      </div>
    <?php endif ?>

    <div class="ui-card-more">
    <?php if ($status === 'blocked'): ?>
    <?php elseif ($ib !== null && $ib['stateLine'] !== null): ?>
      <p class="ui-preview ui-state-line"><?= $this->e($ib['stateLine']) ?></p>
    <?php elseif ($preview !== ''): ?>
      <p class="ui-preview<?= $status === 'working' ? ' ui-state-line' : '' ?>"><span class="ui-muted"><?= $this->e($previewRole === 'user' ? 'You' : 'Agent') ?>:</span> <?= $this->e($preview) ?></p>
    <?php endif ?>

    <?php if ($ib !== null): ?>
      <?php if ($ib['changes'] !== []): ?><p class="ui-small ui-muted ui-changes">Since you looked: <?= $this->e(implode(', ', $ib['changes'])) ?></p><?php endif ?>
    <?php endif ?>
    </div>

    <?php if ($ib !== null): ?>
      <?php if ($ib['task'] !== null || $ib['commitSha'] !== null || $ib['testOk'] !== null): ?>
        <div class="ui-chips ui-facts">
          <?php if ($ib['task'] !== null): ?><?php $dibsLabel = 'task ' . (int)$ib['task'] . (!empty($ib['dibs']['parentId']) ? ' · plan ' . (int)$ib['dibs']['parentId'] : '') . (!empty($ib['dibs']['otherCount']) ? ' · ' . (int)$ib['dibs']['otherCount'] . ' other' . ((int)$ib['dibs']['otherCount'] === 1 ? '' : 's') : ''); ?><?php if ($ib['taskHref'] !== null): ?><a class="ui-chip ui-chip-fact ui-chip-dibs" href="<?= $this->e($ib['taskHref']) ?>" target="_blank" rel="noopener noreferrer"><?= $this->e($dibsLabel) ?></a><?php else: ?><span class="ui-chip ui-chip-fact ui-chip-dibs"><?= $this->e($dibsLabel) ?></span><?php endif ?><?php endif ?>
          <?php if ($ib['commitSha'] !== null): ?><span class="ui-chip ui-chip-fact ui-chip-id" title="<?= $this->e($ib['commitSubject']) ?>"><?= $this->e($ib['commitSha']) ?></span><?php endif ?>
          <?php if ($ib['testOk'] !== null): ?><span class="ui-chip <?= $ib['testOk'] ? 'ui-chip-ok' : 'ui-chip-warn' ?>">tests <?= $ib['testOk'] ? 'passed' : 'failed' ?></span><?php endif ?>
        </div>
      <?php endif ?>
      <?php if ($ib['needsYou']): ?><div class="ui-card-foot"><button type="button" class="ui-btn ui-btn-quiet" data-act="more-context">More context</button></div><?php endif ?>
    <?php endif ?>
  </div>
</article>
