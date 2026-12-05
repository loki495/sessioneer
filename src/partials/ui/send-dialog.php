<?php /* Send one message to the selected sessions: filled and driven by public/js/ui-select.js. */ ?>
<dialog id="ui-bulk-dialog" class="ui-sheet">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Send to sessions</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <ul class="ui-bulk-rows" data-bulk-rows></ul>
    <div class="ui-bulk-compose">
      <textarea rows="4" data-bulk-text aria-label="Message" placeholder="Message"></textarea>
      <button type="button" class="ui-btn ui-btn-quiet" data-act="saved-open" aria-haspopup="true">Saved</button>
    </div>
    <label class="ui-check"><input type="checkbox" data-bulk-working> Also send to working sessions</label>
    <label class="ui-check"><input type="checkbox" data-bulk-list> Include the list of recipients</label>
    <div class="ui-col" data-bulk-preview hidden>
      <p class="ui-muted ui-small">Each recipient gets this list without itself.</p>
      <pre class="ui-bulk-preview"></pre>
    </div>
    <p class="ui-small" role="status" data-bulk-status hidden></p>
    <div class="ui-bulk-actions">
      <button type="button" class="ui-btn ui-btn-primary" data-bulk-send disabled>Send to 0</button>
      <button type="button" class="ui-btn ui-btn-danger" data-bulk-stop hidden>Stop</button>
      <button type="button" class="ui-btn ui-btn-warn" data-bulk-again hidden></button>
      <button type="button" class="ui-btn ui-btn-primary" data-bulk-done hidden>Done</button>
    </div>
  </div>
</dialog>
