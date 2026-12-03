<?php /* The answer round: one pending question per step, drawn by public/js/ui-inbox.js from a fresh session_detail. */ ?>
<dialog id="ui-round-dialog" class="ui-sheet ui-round">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Answer round</h2><span class="ui-muted" data-round-progress></span></div>
    <div data-round-body class="ui-col"></div>
    <p class="ui-small ui-muted" data-round-message hidden></p>
    <div class="ui-round-controls">
      <button type="button" class="ui-btn" data-act="round-skip">Skip</button>
      <button type="button" class="ui-btn ui-btn-quiet" data-act="round-context">More context</button>
      <a class="ui-btn ui-btn-quiet" data-act="round-open" href="/">Open session</a>
      <button type="button" class="ui-btn ui-btn-quiet" data-act="round-close">Close</button>
    </div>
  </div>
</dialog>
