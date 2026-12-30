<?php
$embed = !empty($embed);
$this->layout('ui/layout', ['title' => 'History search', 'bodyClass' => $embed ? 'ui-embed' : '']);
$value = static fn (string $key): string => (string)($form[$key] ?? '');
?>
<main class="ui-stack">
  <header>
    <a class="ui-icon-btn" href="/" aria-label="All sessions">&#8249;</a>
    <h1 class="ui-section-title">History search</h1>
    <a href="/history-retention<?= $embed ? '?embed=1' : '' ?>">Retention</a>
  </header>
  <form method="get" action="/history-search" class="ui-stack">
    <?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif ?>
    <label>Text <input type="search" name="q" value="<?= $this->e($value('q')) ?>" maxlength="200" autocomplete="off"></label>
    <label>Agent <input type="text" name="agent" value="<?= $this->e($value('agent')) ?>" placeholder="claude, codex, opencode"></label>
    <label>Folder <input type="text" name="workdir" value="<?= $this->e($value('workdir')) ?>" placeholder="exact path"></label>
    <label>Task <input type="text" name="task" value="<?= $this->e($value('task')) ?>" inputmode="numeric"></label>
    <label>From <input type="date" name="since" value="<?= $this->e($value('since')) ?>"></label>
    <label>To <input type="date" name="until" value="<?= $this->e($value('until')) ?>"></label>
    <button type="submit" class="ui-btn">Search</button>
  </form>
<?php if ($error !== null): ?>
  <div class="ui-banner ui-banner-bad" role="alert"><?= $this->e($error) ?></div>
<?php elseif ($result !== null && ($result['ok'] ?? false) !== true): ?>
  <div class="ui-banner ui-banner-bad" role="alert">History search failed: <?= $this->e((string)($result['message'] ?? 'the host agent could not be reached')) ?></div>
<?php elseif ($result !== null && ($result['matches'] ?? []) === []): ?>
  <p class="ui-muted">No history matches.</p>
<?php elseif ($result !== null): ?>
  <div class="ui-stack">
<?php foreach ($result['matches'] as $match): ?>
<?php
    $id = (string)($match['conversation_id'] ?? '');
    $href = (!empty($match['archived']) ? '/archived-session' : '/session') . '?agent_session_id=' . urlencode($id) . ($embed ? '&embed=1' : '');
    $title = (string)($match['title'] ?? '') ?: ((string)($match['session_name'] ?? '') ?: $id);
?>
    <a class="ui-card ui-card-flat ui-col" href="<?= $this->e($href) ?>">
      <strong><?= $this->e($title) ?></strong>
      <span class="ui-muted ui-small"><?= $this->e((string)($match['agent'] ?? '')) ?> &middot; <?= $this->e((string)($match['role'] ?? '')) ?><?= is_int($match['at'] ?? null) ? ' &middot; ' . $this->e(gmdate('Y-m-d H:i', $match['at'])) . ' UTC' : '' ?><?= (string)($match['workdir'] ?? '') !== '' ? ' &middot; ' . $this->e((string)$match['workdir']) : '' ?><?= is_int($match['task_id'] ?? null) ? ' &middot; task ' . (int)$match['task_id'] : '' ?></span>
      <span><?= $this->e((string)($match['snippet'] ?? '')) ?></span>
    </a>
<?php endforeach ?>
<?php if (($result['truncated'] ?? false) === true): ?>
    <p class="ui-muted">More matches exist than are shown. Narrow the search.</p>
<?php endif ?>
  </div>
<?php endif ?>
</main>
