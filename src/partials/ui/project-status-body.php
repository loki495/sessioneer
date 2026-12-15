<?php if ($failed): ?>
<div class="ui-banner ui-banner-bad" role="alert" data-ps-failed="1">
  <strong>Project status is unavailable.</strong>
  <span><?= $this->e($message) ?></span>
</div>
<?php return; endif ?>

<p class="ui-muted ui-small ps-updated" data-ps-stale="<?= $stale ? 1 : 0 ?>"><?= $updated !== null ? 'Updated ' . $this->e($updated) : 'Update time unknown' ?><?= $stale ? ' &middot; refreshing&hellip;' : '' ?></p>

<section class="ps-stale" id="ps-stale" aria-labelledby="ps-stale-title">
  <h2 class="ui-section-title" id="ps-stale-title">Stale (<?= count($staleItems) ?>)</h2>
  <?php if ($staleItems === []): ?>
    <p class="ui-muted ps-none">Nothing is stale.</p>
  <?php else: ?>
    <ul class="ps-list ps-stale-list">
      <?php foreach ($staleItems as $item): ?>
        <li class="ps-stale-item" data-kind="<?= $this->e((string)($item['kind'] ?? '')) ?>">
          <span class="ui-chip ui-chip-warn"><?= $this->e($item['kind_label']) ?></span>
          <a class="ui-inline-link" href="#<?= $this->e($item['anchor']) ?>"><?= $this->e($item['project_label']) ?></a>
          <?php if (isset($item['age_days'])): ?><span class="ui-muted ui-small"><?= (int)$item['age_days'] ?> day<?= (int)$item['age_days'] === 1 ? '' : 's' ?></span><?php endif ?>
          <span class="ps-stale-what">
            <?php if (isset($item['id'])): ?>#<?= (int)$item['id'] ?> <?php endif ?>
            <?= $this->e((string)($item['title'] ?? $item['branch'] ?? '')) ?>
          </span>
          <?php if (!empty($item['path'])): ?><code class="ps-path"><?= $this->e((string)$item['path']) ?></code><?php endif ?>
          <span class="ui-muted ui-small"><?= $this->e((string)($item['reason'] ?? '')) ?></span>
        </li>
      <?php endforeach ?>
    </ul>
  <?php endif ?>
</section>

<?php if ($cardsHtml === ''): ?>
  <div class="ui-empty" data-ps-empty="1">
    <p class="ui-empty-title">No projects to show</p>
    <p class="ui-muted">Add <code>host-agent/config/projects.php</code> or create a Dibs group with a task in it.</p>
  </div>
<?php else: ?>
  <div class="ps-cards" id="ps-cards"><?= $cardsHtml ?></div>
<?php endif ?>
