<?php /* Manage saved messages: filled and driven by public/js/ui-canned.js. */ ?>
<dialog id="ui-canned-dialog" class="ui-sheet">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Saved messages</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <p class="ui-canned-error" role="alert" data-canned-error hidden></p>
    <div class="ui-col" data-canned-list></div>
  </div>
</dialog>
