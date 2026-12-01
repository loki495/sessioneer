<?php
/**
 * The health checks, grouped by section. Rendered both lazily (GET
 * /status.php when the Status tab opens) and by the page's own tests; the
 * chips and the summary live in dashboard.php so the placeholder can show
 * before the checks arrive.
 *
 * @var array<int, array{section?:string, label?:string, key?:string, ok?:bool, detail?:?string}> $checks
 * @var array<string, array<int, array>> $groups
 */
?>
<?php foreach ($groups as $section => $sectionChecks): ?>
  <?php $groupOk = true; foreach ($sectionChecks as $check) { if (!($check['ok'] ?? false)) { $groupOk = false; } } ?>
  <details class="ui-fold-inner"<?= $groupOk ? '' : ' open' ?>>
  <summary class="ui-subtitle"><?= $this->e($section) ?> <span class="ui-chip <?= $groupOk ? 'ui-chip-ok' : 'ui-chip-warn' ?>"><?= $groupOk ? 'OK' : 'check' ?></span></summary>
  <ul class="ui-checks">
    <?php foreach ($sectionChecks as $check): ?>
      <li class="<?= ($check['ok'] ?? false) ? 'is-ok' : 'is-bad' ?>">
        <span class="ui-dot <?= ($check['ok'] ?? false) ? 'ui-dot-working' : 'ui-dot-blocked' ?>"></span>
        <span><?= $this->e((string)($check['label'] ?? $check['key'] ?? '')) ?>
          <?php if (!empty($check['detail'])): ?><small class="ui-muted"><?= $this->e((string)$check['detail']) ?></small><?php endif ?>
        </span>
      </li>
    <?php endforeach ?>
  </ul>
  </details>
<?php endforeach ?>
<?php if ($checks === []): ?><p class="ui-muted ui-small">No health data (the host agent may be unreachable).</p><?php endif ?>
