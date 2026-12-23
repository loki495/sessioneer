<?php
$embed = !empty($embed);
$this->layout('ui/layout', ['title' => 'Attention', 'bodyClass' => $embed ? 'ui-embed' : '']);
$query = array_filter(['all' => $all ? null : '1', 'embed' => $embed ? '1' : null], static fn ($v): bool => $v !== null);
$toggle = '/attention' . ($query === [] ? '' : '?' . http_build_query($query));
?>
<?php $this->start('head') ?>
<?php if ($all): ?><link rel="stylesheet" href="<?= \App\Assets::versioned_url('/css/ui-project-status.css') ?>"><?php endif ?>
<?php $this->stop() ?>
<main id="attn" class="ui-stack attn" data-csrf="<?= $this->e($csrfToken) ?>">
  <header class="attn-header">
    <a class="ui-icon-btn" href="/" aria-label="All sessions">&#8249;</a>
    <h1 class="ui-section-title">Attention</h1>
    <a class="ui-inline-link" data-attention-toggle href="<?= $this->e($toggle) ?>"><?= $all ? 'Action only' : 'Show all' ?></a>
  </header>
<?php if (($result['ok'] ?? false) !== true): ?>
  <div class="ui-banner ui-banner-bad" role="alert">Attention failed: <?= $this->e((string)($result['message'] ?? 'the host agent could not be reached')) ?></div>
<?php else: ?>
<?php foreach (['projects' => 'Project status', 'loose_ends' => 'Loose ends', 'wakes' => 'Wake queue', 'dibs' => 'Dibs'] as $key => $label): ?>
<?php if (($result['sources'][$key] ?? null) === 'failed'): ?>
  <div class="ui-banner ui-banner-warn" role="status"><?= $this->e($label) ?> could not be read. This page may be incomplete.</div>
<?php endif ?>
<?php endforeach ?>
<?php foreach (is_array($result['messages'] ?? null) ? $result['messages'] : [] as $message): ?>
  <p class="ui-muted ui-small"><?= $this->e((string)$message) ?></p>
<?php endforeach ?>
  <section class="ui-stack" data-section="needs-you">
    <h2 class="ui-section-title">Needs you (<?= count($needs) ?>)</h2>
<?php if ($needs === []): ?>
    <p class="ui-muted">Nothing needs you right now.</p>
<?php endif ?>
<?php foreach ($needs as $plan): ?>
    <?php $this->insert('ui/attention-plan', ['plan' => $plan, 'embed' => $embed]) ?>
<?php endforeach ?>
  </section>
  <section class="ui-stack" data-section="loose-ends">
    <h2 class="ui-section-title">Loose ends (<?= count($loose) ?>)</h2>
<?php if ($loose === []): ?><p class="ui-muted">None.</p><?php endif ?>
<?php foreach ($loose as $item): ?>
    <?php $this->insert('ui/attention-loose', ['item' => $item, 'embed' => $embed]) ?>
<?php endforeach ?>
  </section>
<?php if ($all): ?>
  <section class="ui-stack" data-section="other-plans">
    <h2 class="ui-section-title">Other plans (<?= count($other) ?>)</h2>
<?php foreach ($other as $plan): ?>
    <?php $this->insert('ui/attention-plan', ['plan' => $plan, 'embed' => $embed]) ?>
<?php endforeach ?>
  </section>
<?php endif ?>
<?php endif ?>
<?php if ($all): ?>
  <section class="ui-stack" data-section="projects">
    <h2 class="ui-section-title">Projects</h2>
    <?= $projectsHtml ?>
  </section>
<?php endif ?>
</main>
<script src="<?= \App\Assets::versioned_url('/js/ui-attention.js') ?>"></script>
