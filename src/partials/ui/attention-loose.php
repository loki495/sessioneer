<?php
$id = is_string($item['conversation_id'] ?? null) ? $item['conversation_id'] : '';
$title = (string)($item['title'] ?? '') ?: ((string)($item['session_name'] ?? '') ?: $id);
$href = (!empty($item['archived']) ? '/archived-session' : '/session') . '?agent_session_id=' . urlencode($id) . (!empty($embed) ? '&embed=1' : '');
?>
<div class="ui-card ui-card-flat ui-col attn-loose">
<?php if ($id !== ''): ?><a class="ui-inline-link" href="<?= $this->e($href) ?>"><?= $this->e($title) ?></a><?php else: ?><strong><?= $this->e($title) ?></strong><?php endif ?>
  <span><?= $this->e((string)($item['detail'] ?? '')) ?></span>
<?php if (!empty($item['status_line'])): ?><span class="ui-muted ui-small"><?= $this->e((string)$item['status_line']) ?></span><?php endif ?>
</div>
