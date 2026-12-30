<?php
$embed = !empty($embed);
$this->layout('ui/layout', ['title' => 'Loose ends', 'bodyClass' => $embed ? 'ui-embed' : '']);
$suffix = $embed ? '&embed=1' : '';
?>
<main class="ui-stack">
  <header>
    <a class="ui-icon-btn" href="/" aria-label="All sessions">&#8249;</a>
    <h1 class="ui-section-title">Loose ends</h1>
  </header>
  <form method="get" action="/loose-ends" class="ui-stack">
    <?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif ?>
    <label>Days <input type="text" name="days" value="<?= $this->e($days) ?>" inputmode="numeric" placeholder="14"></label>
    <button type="submit" class="ui-btn">Show</button>
  </form>
<?php if ($error !== null): ?>
  <div class="ui-banner ui-banner-bad" role="alert"><?= $this->e($error) ?></div>
<?php elseif ($result === null || ($result['ok'] ?? false) !== true): ?>
  <div class="ui-banner ui-banner-bad" role="alert">Loose ends failed: <?= $this->e((string)($result['message'] ?? 'the host agent could not be reached')) ?></div>
<?php else: ?>
<?php if (($result['dibs'] ?? null) === 'off'): ?>
  <div class="ui-banner ui-banner-warn" role="status">Dibs is not configured (SESSIONEER_STEP_CMD), so unfinished-plan and handoff checks were skipped.</div>
<?php elseif (($result['dibs'] ?? null) === 'failed'): ?>
  <div class="ui-banner ui-banner-bad" role="alert">Some Dibs reads failed, so unfinished-plan and handoff checks may be incomplete.</div>
<?php endif ?>
<?php if (($result['wakes'] ?? null) === 'failed'): ?>
  <div class="ui-banner ui-banner-bad" role="alert">The wake queue could not be read, so waiting sessions were not checked.</div>
<?php endif ?>
<?php foreach ($groups as $case => $items): ?>
  <section class="ui-stack" data-case="<?= $this->e($case) ?>">
    <h2 class="ui-section-title"><?= $this->e($labels[$case]) ?> (<?= count($items) ?>)</h2>
<?php if ($items === []): ?>
    <p class="ui-muted">None.</p>
<?php endif ?>
<?php foreach ($items as $item): ?>
<?php
    $id = is_string($item['conversation_id'] ?? null) ? $item['conversation_id'] : '';
    $title = (string)($item['title'] ?? '') ?: ((string)($item['session_name'] ?? '') ?: $id);
    $meta = array_filter([
        (string)($item['agent'] ?? ''),
        $id === '' ? '' : (!empty($item['archived']) ? 'archived' : 'live'),
        is_int($item['plan_id'] ?? null) ? 'plan ' . $item['plan_id'] : '',
        is_int($item['task_id'] ?? null) ? 'task ' . $item['task_id'] : '',
        is_int($item['last_seen_at'] ?? null) ? 'last seen ' . gmdate('Y-m-d H:i', $item['last_seen_at']) . ' UTC' : '',
        is_int($item['handoff_at'] ?? null) ? 'handoff ' . gmdate('Y-m-d H:i', $item['handoff_at']) . ' UTC' : '',
        (string)($item['workdir'] ?? ''),
    ], static fn (string $part): bool => $part !== '');
?>
<?php if ($id !== ''): ?>
    <a class="ui-card ui-card-flat ui-col" href="<?= $this->e((!empty($item['archived']) ? '/archived-session' : '/session') . '?agent_session_id=' . urlencode($id) . $suffix) ?>">
<?php else: ?>
    <div class="ui-card ui-card-flat ui-col">
<?php endif ?>
      <strong><?= $this->e($title !== '' ? $title : 'plan ' . (string)($item['plan_id'] ?? '')) ?></strong>
      <span class="ui-muted ui-small"><?= $this->e(implode(' · ', $meta)) ?></span>
      <span><?= $this->e((string)($item['detail'] ?? '')) ?></span>
<?php if ((string)($item['status_line'] ?? '') !== ''): ?>
      <span class="ui-muted ui-small"><?= $this->e((string)$item['status_line']) ?></span>
<?php endif ?>
<?php if ($id !== ''): ?>
    </a>
<?php else: ?>
    </div>
<?php endif ?>
<?php endforeach ?>
  </section>
<?php endforeach ?>
<?php endif ?>
</main>
