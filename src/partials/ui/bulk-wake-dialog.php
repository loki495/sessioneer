<?php /* Schedule one message for selected sessions. */ ?>
<dialog id="ui-bulk-wake" class="ui-sheet">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Schedule wake-ups</h2><button type="button" class="ui-icon-btn" data-wake-close aria-label="Close">&times;</button></div>
    <ul class="ui-bulk-rows" data-wake-rows></ul>
    <fieldset class="ui-bulk-wake-when">
      <legend class="ui-field">When</legend>
      <label class="ui-check"><input type="radio" name="ui-bulk-wake-mode" value="custom" checked> At a specific time</label>
      <label class="ui-check"><input type="radio" name="ui-bulk-wake-mode" value="reset"> One minute after each session's own quota reset</label>
    </fieldset>
    <div data-wake-custom>
      <label class="ui-field" for="ui-bulk-wake-at">Wake up at</label>
      <input type="datetime-local" id="ui-bulk-wake-at" required>
    </div>
    <label class="ui-field" for="ui-bulk-wake-text">Message</label>
    <textarea id="ui-bulk-wake-text" rows="4" required></textarea>
    <p class="ui-small" role="status" aria-live="polite" data-wake-status></p>
    <div class="ui-bulk-actions">
      <button type="button" class="ui-btn ui-btn-primary" data-wake-submit disabled>Schedule</button>
      <button type="button" class="ui-btn ui-btn-danger" data-wake-stop hidden>Stop</button>
      <button type="button" class="ui-btn ui-btn-primary" data-wake-done hidden>Done</button>
    </div>
  </div>
</dialog>
