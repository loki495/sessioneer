<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<?php /* viewport-fit=cover is what makes env(safe-area-inset-*) non-zero in the iOS home-screen app. Zoom is off on every page: the scale limits cover Android, the gesture handlers below cover iOS Safari, which ignores them. */ ?>
<meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<title><?= $this->e($title) ?></title>
<link rel="manifest" href="/manifest.json">
<link rel="icon" type="image/png" href="/icons/icon-192.png">
<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
<meta name="apple-mobile-web-app-title" content="Sessioneer">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="color-scheme" content="light dark">
<?php /* Runs before first paint so a dark-mode user never sees a light flash. The choice is 'system' (default), 'light' or 'dark'. */ ?>
<script>
(function () {
  var pref = 'system';
  try { pref = localStorage.getItem('v2-theme') || 'system'; } catch (e) {}
  var dark = pref === 'dark' || (pref === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
  document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
})();
</script>
<script>
['gesturestart', 'gesturechange', 'gestureend'].forEach(function (name) {
  document.addEventListener(name, function (e) { e.preventDefault(); });
});
</script>
<link rel="stylesheet" href="<?= \App\Assets::versioned_url('/css/ui.css') ?>">
<?= $this->section('head') ?>
</head>
<body<?= !empty($bodyClass) ? ' class="' . $this->e($bodyClass) . '"' : '' ?>>
<?php /* One shared pin glyph: the session card, the sessions popup row and the details sheet all use it, and .ui-pin.is-on fills it. */ ?>
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false"><symbol id="ui-pin-glyph" viewBox="0 0 24 24"><path d="M12 17v5"/><path d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1z"/></symbol></svg>
<div id="sess-offline" class="sess-offline" role="status" aria-live="polite" hidden><span id="sess-offline-text">Offline - showing the saved copy</span></div>
<?= $this->section('content') ?>
<?php if (($attentionLink ?? true) !== false && !str_contains((string)($bodyClass ?? ''), 'ui-embed')): ?>
<footer class="ui-attn-footer"><?php $this->insert('ui/attention-link') ?></footer>
<?php endif ?>
<script src="<?= \App\Assets::versioned_url('/js/ui-attention-badge.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/offline.js') ?>"></script>
</body>
</html>
