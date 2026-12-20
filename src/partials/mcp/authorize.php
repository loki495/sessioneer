<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Authorize Sessioneer</title>
<style>
  body { font-family: system-ui, sans-serif; background: #f4f4f5; color: #1f2937; display: flex; min-height: 100vh; align-items: center; justify-content: center; margin: 0; }
  .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 8px; padding: 24px; max-width: 420px; width: 100%; box-sizing: border-box; }
  h1 { font-size: 1.25rem; margin: 0 0 8px; }
  .muted { color: #6b7280; font-size: 0.9rem; margin: 0 0 16px; overflow-wrap: anywhere; }
  .error { background: #fee2e2; color: #b91c1c; padding: 8px 12px; border-radius: 6px; margin-bottom: 16px; }
  label { display: block; font-weight: 600; margin-bottom: 4px; }
  input[type=password] { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px; margin-bottom: 16px; }
  .write-grant { font-weight: 400; margin-bottom: 16px; }
  .actions { display: flex; gap: 12px; }
  button { flex: 1; padding: 10px; border: 0; border-radius: 6px; font-weight: 600; cursor: pointer; }
  .approve { background: #16a34a; color: #fff; }
  .deny { background: #e5e7eb; color: #1f2937; }
</style>
</head>
<body>
  <div class="card">
    <h1>Authorize Sessioneer</h1>
    <p class="muted"><?= $this->e($client_name ?? 'Sessioneer') ?> (hosted at <?= $this->e($redirect_host ?? '') ?>) wants to read your tracked agent sessions.</p>
    <?php if (($error ?? null) !== null): ?>
      <div class="error"><?= $this->e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="/oauth/authorize">
      <input type="hidden" name="request_id" value="<?= $this->e($request_id ?? '') ?>">
      <label for="passphrase">Authorize passphrase</label>
      <input type="password" id="passphrase" name="passphrase" autocomplete="current-password">
      <?php if (!empty($write_offered)): ?>
        <label class="write-grant"><input type="checkbox" name="grant_write" value="1"> Also allow this client to send messages to your sessions, answer their prompts, and start, resume, wake, rotate and stop sessions. Answering can approve a permission prompt, which lets that session run the command it asked for.</label>
      <?php endif; ?>
      <div class="actions">
        <button type="submit" name="decision" value="approve" class="approve">Approve</button>
        <button type="submit" name="decision" value="deny" class="deny">Deny</button>
      </div>
    </form>
  </div>
</body>
</html>
