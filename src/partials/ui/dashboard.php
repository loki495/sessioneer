<?php $this->layout('ui/layout', ['title' => 'Sessioneer', 'attentionLink' => false]) ?>
<?php /* Inside the wide layout's iframe (a session page sent the pane to /, after archive or kill) the dashboard must not nest: ask the shell to close the pane. The server cannot tell: the service worker's fetch hides Sec-Fetch-Dest. */ ?>
<script>if (window.parent !== window) { try { window.parent.postMessage({ sessioneer: 'close' }, window.location.origin); } catch (e) {} }</script>
<div id="ui-app" data-csrf="<?= $this->e($csrfToken) ?>" data-interactive-limit="<?= (int)$inboxConfig['interactive_limit'] ?>" data-summary-enabled="<?= $inboxConfig['summary_enabled'] ? 1 : 0 ?>"<?= $inboxConfig['task_url_template'] !== null ? ' data-task-url="' . $this->e($inboxConfig['task_url_template']) . '"' : '' ?> data-counts="<?= $this->e(json_encode($counts)) ?>">

<header class="ui-appbar">
  <div class="ui-appbar-title">
    <h1>Sessioneer</h1>
    <p id="ui-subtitle" class="ui-muted ui-small"></p>
  </div>
  <button type="button" class="ui-icon-btn" id="ui-open-settings" aria-label="Settings">&#9881;</button>
</header>

<main class="ui-main ui-main-wide">
  <div id="ui-banners">
    <?php if (!$agentReachable): ?>
      <div class="ui-banner ui-banner-bad" role="alert">
        <strong>Cannot reach the host agent.</strong>
        <span><?= $this->e($agentMessage) ?></span>
        <code>systemctl --user status sessioneer-agent.socket</code>
      </div>
    <?php endif ?>
    <?php if ($hooksMissing): ?>
      <div class="ui-banner ui-banner-warn">
        <strong>App hooks aren't fully installed.</strong>
        <span>Status, blocked prompts and transcripts can be stale until they are.</span>
        <button type="button" class="ui-btn ui-btn-warn" data-act="install-hook">Install hooks</button>
      </div>
    <?php endif ?>
  </div>

  <section class="ui-panel" id="ui-panel-sessions" data-panel="sessions">
    <div id="ui-away-slot"><?= \App\Views\UiView::away_banner_html($inboxConfig['away']) ?></div>
    <div class="ui-toolbar" id="ui-toolbar">
      <div class="ui-views" role="group" aria-label="View">
        <button type="button" class="ui-view-btn is-on" data-view="inbox" aria-pressed="true">Inbox</button>
        <button type="button" class="ui-view-btn" data-view="projects" aria-pressed="false">Projects</button>
        <button type="button" class="ui-view-btn" data-view="list" aria-pressed="false">List</button>
      </div>
      <div class="ui-toolbar-actions">
        <button type="button" class="ui-btn ui-btn-quiet ui-select-toggle" data-act="select-toggle" aria-pressed="false">Select</button>
        <button type="button" class="ui-btn ui-btn-quiet" data-act="digest-open">Digest</button>
        <button type="button" class="ui-btn ui-btn-quiet" data-act="away-open" id="ui-away-open"><?= $inboxConfig['away'] !== null ? 'Update away' : 'Away' ?></button>
        <button type="button" class="ui-btn ui-btn-quiet" data-act="mark-all-read" id="ui-mark-all">Mark all read</button>
      </div>
    </div>
    <div class="ui-toolbar-actions"><button type="button" class="ui-btn ui-btn-quiet" id="ui-review-sessions">Review sessions</button></div>
    <div id="ui-interactive-warning" class="ui-banner ui-banner-warn" role="status" hidden></div>
    <label class="ui-search">
      <span class="ui-sr">Filter current sessions</span>
      <input type="search" id="ui-session-filter" placeholder="Filter current sessions…" autocomplete="off">
    </label>
    <div class="ui-focusbar">
      <span class="ui-chip ui-focus-chip" data-focus-chip hidden>Focus: <span data-focus-label></span> <button type="button" class="ui-focus-clear" data-act="focus-clear" aria-label="Clear focus">&times;</button></span>
      <button type="button" class="ui-btn ui-btn-warn" id="ui-round-open" data-count="0" hidden>Answer round (0)</button>
    </div>
    <details class="ui-filter-fold" id="ui-session-filters">
    <summary>Filters</summary>
    <div class="ui-col">
    <select id="ui-focus-select" aria-label="Focus on a project"><option value="">All projects</option></select>
    <div class="ui-filters" role="tablist" aria-label="Filter sessions">
      <button type="button" class="ui-filter is-on" data-filter="all">All <b id="ui-n-all"><?= (int)$counts['total'] ?></b></button>
      <button type="button" class="ui-filter" data-filter="blocked">Needs input <b id="ui-n-blocked"><?= (int)$counts['blocked'] ?></b></button>
      <button type="button" class="ui-filter" data-filter="working">Working <b id="ui-n-working"><?= (int)$counts['working'] ?></b></button>
      <button type="button" class="ui-filter" data-filter="idle">Idle <b id="ui-n-idle"><?= (int)$counts['idle'] ?></b></button>
    </div>
    <?php $tagOptions = []; foreach ($sessions as $row) { foreach (($row['tags'] ?? []) as $tag) { $tagOptions[$tag] = $tag; } } sort($tagOptions); ?>
    <select id="ui-tag-filter" aria-label="Filter by tag"><option value="">All tags</option><?php foreach ($tagOptions as $tag): ?><option value="<?= $this->e($tag) ?>"><?= $this->e($tag) ?></option><?php endforeach ?></select>
    <div class="ui-filter-selects">
      <select id="ui-agent-filter" aria-label="Filter by agent"><option value="">All agents</option></select>
      <select id="ui-profile-filter" aria-label="Filter by profile"><option value="">All profiles</option></select>
    </div>
    </div>
    </details>
    <div id="ui-cards">
      <div id="ui-sessions" class="ui-stack"><?= $sessionsHtml ?></div>
      <div id="ui-inbox" class="ui-groups" hidden></div>
      <div id="ui-lanes" class="ui-lanes" hidden></div>
      <div id="ui-pool" hidden></div>
    </div>
    <div id="ui-dropped-slot"><?= $droppedHtml ?></div>
    <p id="ui-filter-empty" class="ui-muted ui-center" hidden>Nothing matches this filter.</p>
    <div id="ui-bare"><?= $bareHtml ?></div>
    <div id="ui-select-bar" class="ui-select-bar" role="toolbar" aria-label="Selected sessions" hidden>
      <span class="ui-select-count" role="status">0 selected</span>
      <button type="button" class="ui-btn ui-btn-quiet" data-select-shown>Select shown</button>
      <button type="button" class="ui-btn ui-btn-primary" data-select-message disabled>Message&hellip;</button>
      <button type="button" class="ui-btn ui-btn-quiet" data-select-schedule title="Schedule&hellip;" disabled><span class="ui-select-sched-text">Schedule&hellip;</span></button>
      <button type="button" class="ui-btn ui-btn-quiet" data-select-cancel>Cancel</button>
    </div>
    <details id="ui-wakes" class="ui-card ui-card-flat ui-col ui-fold" hidden><summary class="ui-section-title">Scheduled wake-ups (<span id="ui-wakes-n">0</span>)</summary><div id="ui-wakes-body" class="ui-stack"></div></details>
  </section>

  <section class="ui-panel" id="ui-panel-search" data-panel="search" hidden>
    <label class="ui-search">
      <span class="ui-sr">Search all sessions</span>
      <input type="search" id="ui-search-input" placeholder="Search every session's content&hellip;" autocomplete="off" enterkeyhint="search">
    </label>
    <div id="ui-search-results" class="ui-stack"></div>
  </section>

  <section class="ui-panel" id="ui-panel-archived" data-panel="archived" hidden>
    <label class="ui-search">
      <span class="ui-sr">Filter archived sessions</span>
      <input type="search" id="ui-archived-filter" placeholder="Filter archived by title or folder&hellip;" autocomplete="off">
    </label>
    <details class="ui-filter-fold" id="ui-archived-filters">
    <summary>Filters</summary>
    <div class="ui-filter-selects">
      <select id="ui-archived-agent-filter" aria-label="Filter archived by agent"><option value="">All agents</option></select>
      <select id="ui-archived-profile-filter" aria-label="Filter archived by profile"><option value="">All profiles</option></select>
    </div>
    </details>
    <a class="ui-btn ui-btn-quiet ui-block" href="/history-search">Search history</a>
    <a class="ui-btn ui-btn-quiet ui-block" href="/loose-ends">Loose ends</a>
    <div id="ui-archived" class="ui-stack"><p class="ui-muted ui-center">Loading&hellip;</p></div>
    <button type="button" class="ui-btn ui-btn-quiet ui-block" id="ui-archived-more" hidden>Show more</button>
  </section>

  <section class="ui-panel" id="ui-panel-status" data-panel="status" hidden>
    <a class="ui-card ui-card-flat ui-col" id="ui-project-status-link" href="/project-status">
      <h2 class="ui-section-title">Project status</h2>
      <span class="ui-muted ui-small">Per project: counts, bugs, requests, git state, dropped work and stale items.</span>
    </a>

    <details class="ui-card ui-card-flat ui-col ui-fold" open>
      <summary class="ui-section-title">Usage</summary>
      <div id="ui-quota" class="ui-quota"><span class="ui-muted ui-small">Loading&hellip;</span></div>
    </details>

    <details class="ui-card ui-card-flat ui-col ui-fold ui-health" id="ui-health">
      <summary class="ui-section-title">Health <span class="ui-chip" id="ui-health-chip">checking</span></summary>
      <div id="ui-health-body"><p class="ui-muted ui-small">Loading&hellip;</p></div>
    </details>

    <div class="ui-card ui-card-flat ui-col">
      <h2 class="ui-section-title">Notifications</h2>
      <?= \App\Views\PushNotifyView::push_notify_button_html($vapidPublicKey ?? '', $csrfToken) ?>
    </div>

    <?php if ($pushTimerSeconds !== null): ?>
      <div class="ui-card ui-card-flat ui-col">
        <h2 class="ui-section-title">Push-check interval</h2>
        <div class="ui-row">
          <select id="ui-push-interval" aria-label="Push-check interval">
            <?php $presets = array_unique(array_merge([5, 10, 15, 30, 60, 120], [$pushTimerSeconds])); sort($presets); ?>
            <?php foreach ($presets as $p): ?><option value="<?= (int)$p ?>"<?= $p === $pushTimerSeconds ? ' selected' : '' ?>><?= (int)$p ?>s</option><?php endforeach ?>
          </select>
          <button type="button" class="ui-btn" data-act="push-interval">Save</button>
        </div>
      </div>
    <?php endif ?>

  </section>
</main>

<?php if ($agentReachable): ?>
  <button type="button" class="ui-fab" id="ui-new" aria-label="New session">+ New</button>
<?php endif ?>

<nav class="ui-tabbar" aria-label="Main">
  <?php if (($_GET['embed'] ?? '') !== '1'): ?><?php $this->insert('ui/attention-link', ['tab' => true]) ?><?php endif ?>
  <button type="button" class="ui-tab is-on" data-tab="sessions"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg><span>Sessions</span><b id="ui-tab-badge" class="ui-badge" hidden></b></button>
  <button type="button" class="ui-tab" data-tab="search"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6"/><path d="m20 20-4-4"/></svg><span>Search</span></button>
  <button type="button" class="ui-tab" data-tab="archived"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v10h14V9M10 13h4"/></svg><span>Archived</span></button>
  <button type="button" class="ui-tab" data-tab="status"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h4l3-7 4 14 3-7h4"/></svg><span>Status</span></button>
</nav>

<?php /* Sheets are <dialog>s: focus trap, Esc and backdrop come from the platform. */ ?>
<dialog id="ui-takeover-dialog" class="ui-sheet">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Which conversation?</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <p class="ui-muted ui-small">The process was not identified for certain. Nothing is stopped until you pick one.</p>
    <p id="ui-takeover-none" class="ui-muted" hidden>No past conversations found for this folder.</p>
    <select id="ui-takeover-select" aria-label="Conversation"></select>
    <button type="button" class="ui-btn ui-btn-primary" id="ui-takeover-go">Take over as headless</button>
  </div>
</dialog>

<dialog id="ui-new-dialog" class="ui-sheet">
  <form method="dialog" id="ui-new-form" class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>New session</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <div id="ui-review-result" class="ui-banner ui-banner-warn" role="alert" hidden>
      <span id="ui-review-result-text"></span>
      <a id="ui-review-result-link" class="ui-inline-link" hidden>Open the created session</a>
      <button type="button" class="ui-btn" id="ui-review-reset" hidden>I checked; allow another launch</button>
    </div>
    <div id="ui-new-interactive-warning" class="ui-banner ui-banner-warn" role="status" hidden></div>

    <label class="ui-field">Agent
      <select id="ui-new-agent" name="agent">
        <?php foreach ($agentOptions as $key => $label): ?><option value="<?= $this->e($key) ?>"<?= $key === 'claude' ? ' selected' : '' ?>><?= $this->e($label) ?></option><?php endforeach ?>
      </select>
    </label>
    <label class="ui-field" id="ui-new-profile-wrap" hidden>Account
      <select id="ui-new-profile" name="profile"><option value="">Default</option></select>
    </label>
    <label class="ui-field">Model
      <select id="ui-new-model" name="model"><option value="">Default</option></select>
    </label>
    <label class="ui-field" data-agent-field>Starting mode
      <select id="ui-new-mode" name="starting_mode">
        <option value="" selected>Manual (default)</option>
        <?php foreach (\App\Views\UiView::MODE_OPTIONS as $modeKey => $modeLabel): ?>
          <?php if ($modeKey === 'manual') { continue; } ?>
          <option value="<?= $this->e($modeKey) ?>"><?= $this->e($modeLabel) ?></option>
        <?php endforeach ?>
      </select>
    </label>
    <label class="ui-check" data-agent-field><input type="checkbox" id="ui-new-tasktools"> Enable task tracking tools</label>
    <label class="ui-field" data-agent-field>Dibs task
      <input type="text" id="ui-new-task" name="task_id" inputmode="numeric" autocomplete="off" placeholder="Dibs id (optional)">
    </label>
    <label class="ui-field" data-agent-field>No task reason
      <input type="text" id="ui-new-no-task" name="no_task_reason" maxlength="200" autocomplete="off" placeholder="Why there is no task (optional)">
    </label>

    <label class="ui-field" id="ui-new-prompt-wrap">First message (optional)
      <label>Tags <input type="text" name="tags" placeholder="Comma separated"></label>
      <textarea id="ui-new-prompt" name="prompt" rows="3" placeholder="Sent as soon as the session starts"></textarea>
    </label>
    <button type="button" class="ui-btn ui-mic-btn" id="ui-new-mic" hidden>&#127908; Dictate the first message</button>

    <div class="ui-field">Working directory
      <div class="ui-browser">
        <div class="ui-browser-bar"><code id="ui-browser-path">Loading&hellip;</code><button type="button" class="ui-link-btn" id="ui-new-folder">+ Folder</button></div>
        <ul id="ui-browser-list"></ul>
      </div>
    </div>

    <button type="submit" class="ui-btn ui-btn-primary ui-block" id="ui-new-submit" disabled>Start session here</button>
  </form>
</dialog>

<dialog id="ui-settings-dialog" class="ui-sheet">
  <div class="ui-sheet-body">
    <div class="ui-sheet-head"><h2>Settings</h2><button type="button" class="ui-icon-btn" data-close aria-label="Close">&times;</button></div>
    <label class="ui-field">Theme
      <select id="ui-theme"><option value="system">Match device</option><option value="light">Light</option><option value="dark">Dark</option></select>
    </label>
    <label class="ui-field">Refresh every
      <select id="ui-poll">
        <option value="1000">1 second</option><option value="3000">3 seconds</option><option value="5000">5 seconds</option>
        <option value="10000">10 seconds</option><option value="15000">15 seconds</option>
      </select>
    </label>
    <label class="ui-check"><input type="checkbox" id="ui-show-workers"> Show worker sessions</label>
    <label class="ui-check"><input type="checkbox" id="ui-hide-idle"> Hide idle unstarred</label>
    <button type="button" class="ui-btn ui-btn-warn ui-block" data-act="cleanup">Kill sessions inactive &gt; 12h</button>
  </div>
</dialog>

<?= $this->insert('ui/round-dialog') ?>
<?= $this->insert('ui/context-dialog') ?>
<?= $this->insert('ui/away-dialogs') ?>
<?= $this->insert('ui/canned-dialog') ?>
<?= $this->insert('ui/send-dialog') ?>
<?= $this->insert('ui/bulk-wake-dialog') ?>

<div id="ui-toast" class="ui-toast" role="status" aria-live="polite" hidden></div>
</div>

<?php /* Wide layout (>= 1100px, ui.css): the pane beside the sidebar. One iframe of /session?embed=1, driven by ui-shell.js; below 1100px it is display:none and never loaded. */ ?>
<section class="ui-detail" id="ui-detail" aria-label="Session">
  <p class="ui-detail-empty ui-muted" id="ui-detail-empty">Select a session.</p>
  <iframe id="ui-detail-frame" class="ui-detail-frame" title="Session" hidden></iframe>
</section>
<?php /* Wide layout only (display:none below 1100px): the drag handle between sidebar and pane; ui-shell.js stores the width. */ ?>
<div class="ui-resizer" id="ui-resizer" role="separator" aria-orientation="vertical" aria-label="Resize the sidebar" tabindex="0"></div>

<script src="<?= \App\Assets::versioned_url('/js/ui-sheets.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-quota.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-flow.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-wakes.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-voice.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-prompt.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-inbox.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-away.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-canned.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-select.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui.js') ?>"></script>
<script src="<?= \App\Assets::versioned_url('/js/ui-shell.js') ?>"></script>
