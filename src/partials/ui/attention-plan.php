<?php
$labels = ['stalled' => 'Stalled', 'waiting_on_andres' => 'Waiting on you', 'ready_to_merge' => 'Ready to merge', 'active' => 'Active', 'finished' => 'Finished', 'unknown' => 'Unknown'];
$state = (string)($plan['state'] ?? 'unknown');
$next = is_array($plan['next_step'] ?? null) ? $plan['next_step'] : null;
$progress = is_array($plan['progress'] ?? null) ? $plan['progress'] : null;
$formable = $next !== null && $state !== 'finished';
$ownerKind = (string)($plan['owner']['kind'] ?? 'none');
$launch = [];
foreach (['workdir', 'agent', 'profile', 'model'] as $key) {
    $value = $plan['launch'][$key] ?? null;
    if (is_string($value) && $value !== '') {
        $launch[$key] = $value;
    }
}
?>
<details class="attn-plan" data-plan="<?= (int)($plan['plan_id'] ?? 0) ?>" data-state="<?= $this->e($state) ?>">
  <summary>
    <span class="ui-chip attn-state"><?= $this->e($labels[$state] ?? 'Unknown') ?></span>
    <strong><?= $this->e((string)($plan['title'] ?? '')) ?></strong>
    <span class="ui-muted ui-small"><?= $next === null ? 'No open step' : 'Next: #' . (int)($next['id'] ?? 0) . ' ' . $this->e((string)($next['title'] ?? '')) ?></span>
    <span class="ui-muted ui-small">Owner: <?= $this->e((string)($plan['owner']['label'] ?? 'Nobody')) ?></span>
  </summary>
  <div class="ui-stack attn-plan-body">
    <p><?= $this->e((string)($plan['reason'] ?? '')) ?></p>
    <p class="ui-muted ui-small"><?= $this->e((string)($plan['project']['label'] ?? '')) ?><?php if ($progress !== null): ?> · <?= (int)($progress['closed'] ?? 0) ?>/<?= (int)($progress['total'] ?? 0) ?> steps closed, <?= (int)($progress['open'] ?? 0) ?> open<?php endif ?></p>
<?php if (!empty($plan['next_line'])): ?><p class="attn-text">NEXT: <?= $this->e((string)$plan['next_line']) ?></p><?php endif ?>
<?php if (!empty($plan['handoff'])): ?><pre class="attn-text"><?= $this->e((string)$plan['handoff']) ?></pre><?php endif ?>
<?php if (is_array($plan['stall_mark'] ?? null)): ?>
    <p><?= $this->e((string)($plan['stall_mark']['reason'] ?? '')) ?><?php if (!empty($plan['stall_mark']['marked_by'])): ?> <span class="ui-muted">— <?= $this->e((string)$plan['stall_mark']['marked_by']) ?></span><?php endif ?></p>
<?php endif ?>
<?php foreach (is_array($plan['loose_ends'] ?? null) ? $plan['loose_ends'] : [] as $item): ?>
    <?php if (is_array($item)): ?><?php $this->insert('ui/attention-loose', ['item' => $item, 'embed' => $embed]) ?><?php endif ?>
<?php endforeach ?>
<?php if (!empty($plan['can_continue']) || $formable): ?>
    <div class="attn-actions">
<?php if (!empty($plan['can_continue'])): ?>
      <button type="button" class="ui-btn ui-btn-primary" data-act="attention-continue" data-plan="<?= (int)($plan['plan_id'] ?? 0) ?>">Continue</button>
<?php endif ?>
<?php if ($formable): ?>
<?php foreach (['continue' => 'Continue in form', 'manager' => 'New manager'] as $mode => $label): ?>
      <button type="button" class="ui-btn" data-act="attention-form" data-mode="<?= $mode ?>" data-plan="<?= (int)($plan['plan_id'] ?? 0) ?>"<?php foreach ($launch as $key => $value): ?> data-<?= $key ?>="<?= $this->e($value) ?>"<?php endforeach ?>><?= $label ?></button>
<?php endforeach ?>
<?php endif ?>
    </div>
<?php if ($formable && in_array($ownerKind, ['session', 'claim', 'wake'], true)): ?>
    <p class="ui-muted ui-small">Owned by <?= $this->e((string)($plan['owner']['label'] ?? '')) ?>: a new session runs beside it.</p>
<?php endif ?>
    <p class="ui-small" role="status" aria-live="polite" data-attn-msg></p>
<?php endif ?>
  </div>
</details>
