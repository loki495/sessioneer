<?php if ($degraded !== []): ?>
  <div class="ui-banner ui-banner-warn ps-degraded" role="status">
    <strong>Part of the timeline is missing.</strong>
    <?php foreach ($degraded as $source => $message): ?><span><?= $this->e(ucfirst((string)$source)) ?>: <?= $this->e($message) ?></span><?php endforeach ?>
  </div>
<?php endif ?>
<?php if ($days === []): ?>
  <p class="ui-muted ui-small">No days to show.</p>
<?php endif ?>
<ol class="ps-days">
  <?php foreach ($days as $i => $day): ?>
    <?php
    $completions = is_array($day['completions'] ?? null) ? $day['completions'] : [];
    $commits = is_array($day['commits'] ?? null) ? $day['commits'] : [];
    $sessions = is_array($day['sessions'] ?? null) ? $day['sessions'] : [];
    ?>
    <li class="ps-day" data-date="<?= $this->e((string)($day['date'] ?? '')) ?>">
      <h3 class="ps-day-head"><?= $this->e((string)($day['date'] ?? '')) ?><?= $i === 0 ? ' <span class="ui-muted">today (UTC)</span>' : '' ?></h3>
      <?php if ($completions === [] && $commits === [] && $sessions === []): ?>
        <p class="ui-muted ui-small ps-none">Nothing recorded.</p>
      <?php endif ?>
      <?php if ($completions !== []): ?>
        <ul class="ps-list ps-completions">
          <?php foreach ($completions as $done): ?><li><span class="ui-chip ui-chip-ok">closed</span> <span>#<?= (int)($done['id'] ?? 0) ?> <?= $this->e((string)($done['title'] ?? '')) ?></span></li><?php endforeach ?>
        </ul>
      <?php endif ?>
      <?php if ($commits !== []): ?>
        <ul class="ps-list ps-commits">
          <?php foreach ($commits as $commit): ?><li><code class="ps-sha"><?= $this->e((string)($commit['sha'] ?? '')) ?></code> <span><?= $this->e((string)($commit['subject'] ?? '')) ?></span></li><?php endforeach ?>
        </ul>
      <?php endif ?>
      <?php if ($sessions !== []): ?>
        <ul class="ps-list ps-sessions">
          <?php foreach ($sessions as $entry): ?>
            <?php $name = (string)($entry['session'] ?? '') ?>
            <li><span class="ui-chip">session</span> <a class="ui-inline-link" href="/session?session=<?= $this->e(rawurlencode($name)) ?>"><?= $this->e($name) ?></a></li>
          <?php endforeach ?>
        </ul>
      <?php endif ?>
    </li>
  <?php endforeach ?>
</ol>
