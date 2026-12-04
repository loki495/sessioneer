<?php /* The away banner: the times in data-away-text are written by public/js/ui-away.js in the browser's zone. */ ?>
<div id="ui-away-banner" class="ui-banner ui-away-banner" role="status" data-since="<?= (int)$away['since'] ?>" data-until="<?= $away['until'] !== null ? (int)$away['until'] : '' ?>" data-note="<?= $this->e((string)($away['note'] ?? '')) ?>">
  <p class="ui-away-text" data-away-text>Away<?= $away['note'] !== null ? ' · ' . $this->e($away['note']) : '' ?></p>
  <div class="ui-away-actions">
    <button type="button" class="ui-btn ui-btn-primary" data-act="away-back">Back</button>
    <button type="button" class="ui-btn" data-act="digest-open">Digest</button>
  </div>
</div>
