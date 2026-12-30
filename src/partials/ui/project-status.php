<?php
$embed = !empty($embed);
$this->layout('ui/layout', ['title' => 'Project status', 'bodyClass' => $embed ? 'ui-embed' : '']);
?>
<?php $this->start('head') ?>
<link rel="stylesheet" href="<?= \App\Assets::versioned_url('/css/ui-project-status.css') ?>">
<?php $this->stop() ?>

<div id="ps" class="ps" data-stale="<?= $stale ? 1 : 0 ?>">
  <header class="ps-bar">
    <a class="ui-icon-btn ps-back" href="/" aria-label="All sessions">&#8249;</a>
    <h1 class="ps-title">Project status</h1>
    <button type="button" class="ui-btn ui-btn-quiet" id="ps-refresh">Refresh</button>
  </header>
  <main class="ps-main" id="ps-body" aria-live="polite"><?= $bodyHtml ?></main>
</div>
<script src="<?= \App\Assets::versioned_url('/js/ui-project-status.js') ?>"></script>
