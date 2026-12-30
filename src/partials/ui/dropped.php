<section id="ui-dropped" class="ui-card ui-card-flat ui-col">
  <h2 class="ui-dropped-head">Dropped work (<?= count($rows) ?>)</h2>
  <?php foreach ($rows as $row): ?>
  <div class="ui-dropped-row" data-task="<?= (int)$row['id'] ?>">
    <div class="ui-title"><?= $this->e($row['title']) ?></div>
    <div class="ui-dropped-line">
      <span class="ui-chip ui-chip-id">#<?= (int)$row['id'] ?></span>
      <?php if ($row['how'] !== ''): ?><span class="ui-chip"><?= $this->e($row['how']) ?></span><?php endif ?>
    </div>
    <?php if ($row['dir'] !== ''): ?><div class="ui-dropped-line ui-dropped-path" title="<?= $this->e($row['dir']) ?>"><?= $this->e($row['dir']) ?></div><?php endif ?>
    <?php if ($row['git'] !== ''): ?><div class="ui-dropped-line ui-dropped-meta"><span><?= $this->e($row['git']) ?></span></div><?php endif ?>
    <div class="ui-card-actions">
      <button type="button" class="ui-btn" data-act="dropped-resume" data-task="<?= (int)$row['id'] ?>"<?= $row['can_resume'] ? '' : ' disabled title="' . $this->e('No workdir is known for this task, so it cannot be resumed from here') . '"' ?>>Resume in new worker</button>
    </div>
  </div>
  <?php endforeach ?>
</section>
