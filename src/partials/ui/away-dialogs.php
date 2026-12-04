<?php /* Away and the digest: filled and driven by public/js/ui-away.js. */ ?>
<dialog id="ui-away-dialog" class="ui-sheet ui-away">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Away</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <p class="ui-muted ui-small">Sessions keep running. While you are away a session that needs you is pushed at once, and the digest collects the rest for when you are back.</p>
    <label class="ui-field">Note (optional)
      <textarea rows="2" maxlength="300" data-away-note placeholder="Where you are or what to expect"></textarea>
    </label>
    <fieldset class="ui-away-choices" aria-label="Back around">
      <legend class="ui-muted ui-small">Back around</legend>
      <label class="ui-away-choice"><input type="radio" name="ui-away-until" value="none" checked> No time</label>
      <label class="ui-away-choice"><input type="radio" name="ui-away-until" value="1h"> 1 h</label>
      <label class="ui-away-choice"><input type="radio" name="ui-away-until" value="2h"> 2 h</label>
      <label class="ui-away-choice"><input type="radio" name="ui-away-until" value="4h"> 4 h</label>
      <label class="ui-away-choice"><input type="radio" name="ui-away-until" value="tonight"> Tonight 20:00</label>
      <label class="ui-away-choice"><input type="radio" name="ui-away-until" value="tomorrow"> Tomorrow 09:00</label>
    </fieldset>
    <p class="ui-small ui-away-error" data-away-message role="alert" hidden></p>
    <button type="button" class="ui-btn ui-btn-primary ui-block" data-act="away-start">Start away</button>
  </div>
</dialog>

<dialog id="ui-digest-dialog" class="ui-sheet ui-digest">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Digest</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <div data-digest-head class="ui-col"></div>
    <button type="button" class="ui-btn ui-btn-warn" data-act="digest-round" hidden>Answer round (0)</button>
    <div data-digest-body class="ui-col"></div>
  </div>
</dialog>
