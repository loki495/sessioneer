<?php /* More context: recorded facts at once, a summary only on a tap, "ask the session" only where safe. Filled by public/js/ui-inbox.js. */ ?>
<dialog id="ui-context-dialog" class="ui-sheet ui-context">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>More context</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <p class="ui-muted ui-small" data-context-status>Loading&hellip;</p>
    <div data-context-body class="ui-col" hidden>
      <section class="ui-context-part" aria-label="Recorded facts">
        <h3 class="ui-section-title">Recorded facts</h3>
        <div data-context-facts></div>
      </section>
      <section class="ui-context-part" data-context-summary aria-label="Summary">
        <h3 class="ui-section-title">Summary</h3>
        <div data-context-summary-text class="ui-small"></div>
        <button type="button" class="ui-btn" data-act="summarize">Summarize</button>
      </section>
      <section class="ui-context-part" data-context-ask aria-label="Ask the session" hidden></section>
    </div>
  </div>
</dialog>
