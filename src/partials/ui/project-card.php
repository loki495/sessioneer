<?php
$key = (string)($card['key'] ?? '');
$counts = is_array($card['counts'] ?? null) ? $card['counts'] : [];
$inflight = is_array($card['inflight'] ?? null) ? $card['inflight'] : [];
$bugs = is_array($card['bugs'] ?? null) ? $card['bugs'] : [];
$requests = is_array($card['requests'] ?? null) ? $card['requests'] : [];
$repos = is_array($card['repos'] ?? null) ? $card['repos'] : null;
$plan = is_array($card['plan'] ?? null) ? $card['plan'] : null;
$next = is_array($card['next_up'] ?? null) ? $card['next_up'] : null;
$mapped = !empty($card['mapped']);
?>
<article class="ps-card<?= !empty($card['degraded']) ? ' is-degraded' : '' ?>" id="<?= $this->e($anchor) ?>" data-project="<?= $this->e($key) ?>">
  <header class="ps-card-head">
    <h2 class="ps-card-title"><?= $this->e((string)($card['label'] ?? $key)) ?></h2>
    <?php if (!$mapped): ?><span class="ui-chip" title="No repository is mapped to this Dibs group, so there is no git section">no repo</span><?php endif ?>
    <?php if (!empty($card['degraded'])): ?><span class="ui-chip ui-chip-warn">degraded</span><?php endif ?>
  </header>

  <?php if (!empty($card['degraded'])): ?>
    <div class="ui-banner ui-banner-warn ps-degraded" role="status">
      <strong>Some data is missing.</strong>
      <span><?= $this->e((string)($card['message'] ?? '')) ?></span>
    </div>
  <?php endif ?>

  <dl class="ps-counts">
    <?php foreach ($countLabels as $field => $label): ?>
      <?php $n = $counts[$field] ?? null ?>
      <div class="ps-count ps-count-<?= $this->e($field) ?><?= is_int($n) ? ($n === 0 ? ' is-zero' : '') : ' is-unknown' ?>"<?= is_int($n) ? '' : ' title="Unavailable"' ?>>
        <dt><?= $this->e($label) ?></dt>
        <dd><?= is_int($n) ? $n : '&ndash;' ?></dd>
      </div>
    <?php endforeach ?>
  </dl>

  <?php if ($plan !== null && (int)($plan['total'] ?? 0) > 0): ?>
    <?php $total = (int)$plan['total']; $closed = min($total, (int)($plan['closed'] ?? 0)) ?>
    <div class="ps-plan">
      <div class="ps-plan-line ui-small"><span>Plan #<?= (int)($plan['plan_id'] ?? 0) ?></span><span class="ui-muted"><?= $closed ?> of <?= $total ?> steps done</span></div>
      <div class="ps-bar-track" role="img" aria-label="<?= $closed ?> of <?= $total ?> plan steps done"><span style="width: <?= (int)round($closed * 100 / $total) ?>%"></span></div>
    </div>
  <?php endif ?>

  <?php if ($next !== null): ?>
    <div class="ps-next">
      <span class="ps-label">Next up</span>
      <span class="ps-next-title">#<?= (int)($next['id'] ?? 0) ?> <?= $this->e((string)($next['title'] ?? '')) ?></span>
      <?php if (!empty($next['handoff'])): ?><span class="ui-muted ui-small ps-handoff"><?= $this->e((string)$next['handoff']) ?></span><?php endif ?>
    </div>
  <?php endif ?>

  <?php if ($inflight !== []): ?>
    <div class="ps-section">
      <span class="ps-label">In flight (<?= count($inflight) ?>)</span>
      <ul class="ps-list ps-inflight">
        <?php foreach ($inflight as $task): ?>
          <?php $session = is_array($task['session'] ?? null) ? $task['session'] : null ?>
          <li class="ps-task<?= !empty($task['dropped']) ? ' is-dropped' : '' ?>" data-task="<?= (int)($task['id'] ?? 0) ?>">
            <span class="ps-task-title">#<?= (int)($task['id'] ?? 0) ?> <?= $this->e((string)($task['title'] ?? '')) ?></span>
            <?php if (!empty($task['dropped'])): ?><span class="ui-chip ui-chip-warn ps-dropped">dropped</span><?php endif ?>
            <?php if ($session !== null && !empty($session['session_name'])): ?>
              <a class="ui-inline-link ui-small ps-session" href="/session?session=<?= $this->e(rawurlencode((string)$session['session_name'])) ?>"><?= $this->e((string)$session['session_name']) ?></a>
            <?php elseif (empty($task['dropped'])): ?>
              <span class="ui-muted ui-small">claim held, no tracked session</span>
            <?php endif ?>
          </li>
        <?php endforeach ?>
      </ul>
    </div>
  <?php endif ?>

  <details class="ps-fold ps-bugs"<?= $bugs === [] ? '' : ' open' ?>>
    <summary><span>Bugs</span><span class="ui-chip<?= $bugs === [] ? '' : ' ui-chip-warn' ?>"><?= is_int($counts['bugs'] ?? null) ? (int)$counts['bugs'] : '&ndash;' ?></span></summary>
    <?php if ($bugs === []): ?>
      <p class="ui-muted ui-small ps-none"><?= is_int($counts['bugs'] ?? null) ? 'No open bugs.' : 'Not available.' ?></p>
    <?php else: ?>
      <ul class="ps-list">
        <?php foreach ($bugs as $bug): ?>
          <li class="ps-task"><span class="ps-task-title">#<?= (int)($bug['id'] ?? 0) ?> <?= $this->e((string)($bug['title'] ?? '')) ?></span><?php if (($bug['bucket'] ?? '') === 'in_progress'): ?><span class="ui-chip ui-chip-accent">in progress</span><?php endif ?></li>
        <?php endforeach ?>
      </ul>
    <?php endif ?>
  </details>

  <details class="ps-fold ps-requests">
    <summary><span>Requests</span><span class="ui-chip"><?= is_int($counts['requests'] ?? null) ? (int)$counts['requests'] : '&ndash;' ?></span></summary>
    <?php if ($requests === []): ?>
      <p class="ui-muted ui-small ps-none"><?= is_int($counts['requests'] ?? null) ? 'No open requests.' : 'Not available.' ?></p>
    <?php else: ?>
      <ul class="ps-list">
        <?php foreach ($requests as $request): ?>
          <li class="ps-task"><span class="ps-task-title">#<?= (int)($request['id'] ?? 0) ?> <?= $this->e((string)($request['title'] ?? '')) ?></span></li>
        <?php endforeach ?>
      </ul>
    <?php endif ?>
  </details>

  <?php if ($repos !== null): ?>
    <details class="ps-fold ps-git" open>
      <summary><span>Git</span><span class="ui-chip"><?= count($repos) ?> repo<?= count($repos) === 1 ? '' : 's' ?></span></summary>
      <?php if ($repos === []): ?><p class="ui-muted ui-small ps-none">No repository is mapped.</p><?php endif ?>
      <?php foreach ($repos as $repo): ?>
        <?php if (empty($repo['ok'])): ?>
          <div class="ps-repo is-failed">
            <code class="ps-path"><?= $this->e((string)($repo['path'] ?? '')) ?></code>
            <span class="ui-warn ui-small">Git could not be read: <?= $this->e((string)($repo['message'] ?? 'unknown error')) ?></span>
          </div>
          <?php continue ?>
        <?php endif ?>
        <?php
        $commits = is_array($repo['commits'] ?? null) ? $repo['commits'] : [];
        $unmerged = is_array($repo['unmerged'] ?? null) ? $repo['unmerged'] : [];
        $linked = array_values(array_filter(is_array($repo['worktrees'] ?? null) ? $repo['worktrees'] : [], static fn ($w): bool => is_array($w) && empty($w['main'])));
        $dirty = (int)($repo['dirty'] ?? 0) + (int)($repo['untracked'] ?? 0);
        ?>
        <div class="ps-repo">
          <div class="ps-repo-head">
            <strong class="ps-repo-name"><?= $this->e(basename((string)($repo['toplevel'] ?? $repo['path'] ?? ''))) ?></strong>
            <?php if (!empty($repo['branch'])): ?><span class="ui-chip ui-chip-id"><?= $this->e((string)$repo['branch']) ?></span><?php endif ?>
            <?php if ($dirty > 0): ?><span class="ui-chip ui-chip-warn"><?= $dirty ?> uncommitted</span><?php endif ?>
            <?php if ((int)($repo['unpushed'] ?? 0) > 0): ?><span class="ui-chip ui-chip-warn"><?= (int)$repo['unpushed'] ?> unpushed</span><?php endif ?>
            <?php if ($dirty === 0 && (int)($repo['unpushed'] ?? 0) === 0): ?><span class="ui-chip ui-chip-ok">clean</span><?php endif ?>
          </div>
          <?php if ($commits !== []): ?>
            <ul class="ps-list ps-commits">
              <?php foreach ($commits as $commit): ?>
                <li><code class="ps-sha"><?= $this->e((string)($commit['sha'] ?? '')) ?></code> <span><?= $this->e((string)($commit['subject'] ?? '')) ?></span></li>
              <?php endforeach ?>
            </ul>
          <?php endif ?>
          <?php if ($unmerged !== []): ?>
            <p class="ui-small ps-unmerged"><span class="ps-label">Unmerged into <?= $this->e((string)($repo['default_branch'] ?? 'the default branch')) ?></span>
              <?php foreach ($unmerged as $branch): ?><span class="ui-chip ui-chip-id"><?= $this->e((string)($branch['branch'] ?? '')) ?> &middot; <?= (int)($branch['age_days'] ?? 0) ?>d</span> <?php endforeach ?></p>
          <?php endif ?>
          <?php if ($linked !== []): ?>
            <p class="ui-small ps-worktrees"><span class="ps-label">Worktrees</span>
              <?php foreach ($linked as $worktree): ?><span class="ui-chip ui-chip-id"><?= $this->e(basename((string)($worktree['path'] ?? ''))) ?><?= ((int)($worktree['dirty'] ?? 0) + (int)($worktree['untracked'] ?? 0)) > 0 ? ' &middot; dirty' : '' ?></span> <?php endforeach ?></p>
          <?php endif ?>
        </div>
      <?php endforeach ?>
    </details>
  <?php endif ?>

  <?php if ($mapped): ?>
    <details class="ps-fold ps-timeline" data-ps-timeline="<?= $this->e($key) ?>">
      <summary><span>7-day timeline</span></summary>
      <div class="ps-timeline-body ui-muted ui-small">Loading&hellip;</div>
    </details>
  <?php endif ?>
</article>
