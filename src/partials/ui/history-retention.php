<?php
$embed = !empty($embed);
$this->layout('ui/layout', ['title' => 'History retention', 'bodyClass' => $embed ? 'ui-embed' : '']);
$groups = ['needs_approval' => 'Needs approval', 'eligible' => 'Eligible', 'waiting' => 'Waiting', 'unknown' => 'Dibs unreadable', 'pinned' => 'Kept'];
?>
<main class="ui-stack">
  <header><a href="/history-search<?= $embed ? '?embed=1' : '' ?>">History search</a><h1 class="ui-section-title">History retention</h1></header>
  <p>Cleanup removes imported history and snapshots. Ledger records and extracted results stay. Kept conversations are never cleaned.</p>
<?php if ($banner !== null): ?>
  <div class="ui-banner<?= empty($banner['ok']) ? ' ui-banner-bad' : '' ?>" role="status"><?= $this->e((string)($banner['message'] ?? (!empty($banner['ok']) ? 'Retention preference saved.' : 'Retention request failed.'))) ?></div>
<?php endif ?>
<?php if (empty($result['ok'])): ?>
  <div class="ui-banner ui-banner-bad" role="alert"><?= $this->e((string)($result['message'] ?? 'Retention unavailable')) ?></div>
<?php else: ?>
  <p>Closed tasks without an open parent become eligible after <?= (int)($result['days'] ?? 30) ?> days.</p>
<?php if (($result['dibs'] ?? 'off') !== 'ok'): ?>
  <div class="ui-banner ui-banner-bad" role="alert">Dibs <?= ($result['dibs'] ?? 'off') === 'off' ? 'is not configured' : 'is unreadable or failed' ?>. Cleanup deletes nothing until every task can be checked.</div>
<?php endif ?>
<?php foreach ($groups as $status => $label): ?>
  <section class="ui-stack"><h2><?= $this->e($label) ?></h2>
<?php $rows = array_filter($result['conversations'] ?? [], static fn (array $r): bool => ($r['status'] ?? '') === $status); ?>
<?php if ($rows === []): ?><p class="ui-muted">None.</p><?php endif ?>
<?php foreach ($rows as $row): ?>
    <article class="ui-card ui-stack">
      <strong><?= $this->e((string)($row['title'] ?: $row['conversation_id'])) ?></strong>
      <span class="ui-muted"><?= $this->e((string)$row['agent']) ?> · <?= $this->e((string)$row['conversation_id']) ?> · <?= $this->e((string)($row['workdir'] ?? '')) ?></span>
      <span><?= (int)$row['entries'] ?> entries · <?= (int)$row['snapshots'] ?> snapshots</span>
<?php if ($row['eligible_at'] !== null): ?><span>Eligible <?= $this->e(gmdate('Y-m-d H:i', (int)$row['eligible_at'])) ?> UTC</span><?php endif ?>
<?php
    $buttons = $status === 'pinned' ? ['unkeep' => 'Unkeep'] : ['keep' => 'Keep'];
    if ($status === 'needs_approval') $buttons = (($row['approved_at'] ?? null) !== null ? ['revoke' => 'Revoke approval'] : ['approve' => 'Approve cleanup']) + $buttons;
?>
<?php foreach ($buttons as $op => $button): ?>
      <form method="post" action="/history-retention">
        <input type="hidden" name="csrf_token" value="<?= $this->e($csrfToken) ?>">
        <input type="hidden" name="agent" value="<?= $this->e((string)$row['agent']) ?>">
        <input type="hidden" name="conversation_id" value="<?= $this->e((string)$row['conversation_id']) ?>">
        <input type="hidden" name="op" value="<?= $this->e($op) ?>">
<?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif ?>
        <button class="ui-btn" type="submit"><?= $this->e($button) ?></button>
      </form>
<?php endforeach ?>
    </article>
<?php endforeach ?>
  </section>
<?php endforeach ?>
  <section class="ui-stack"><h2>Recently cleaned</h2>
<?php foreach ($result['cleaned'] ?? [] as $row): ?>
    <p><?= $this->e((string)$row['agent']) ?> · <?= $this->e((string)$row['conversation_id']) ?> · <?= $this->e((string)$row['reason']) ?> · <?= (int)$row['entries_removed'] ?> entries · <?= (int)$row['snapshots_removed'] ?> snapshots · <?= $this->e(gmdate('Y-m-d H:i', (int)$row['cleaned_at'])) ?> UTC</p>
<?php endforeach ?>
  </section>
<?php endif ?>
</main>
