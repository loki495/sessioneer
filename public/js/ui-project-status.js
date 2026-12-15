/* Sessioneer: the Project status page. The server renders the page body (stale list and cards); this file loads a
   project's timeline when its fold opens, re-fetches the body on Refresh and while the host agent is refreshing a stale
   cache, and, inside the wide layout's iframe (embed=1), hands session links to the shell. Plain ES5 (see CLAUDE.md). */
(function () {
  'use strict';

  var root = document.getElementById('ps');
  var body = document.getElementById('ps-body');
  if (!root || !body) { return; }

  var POLL_MS = 6000;
  var POLL_LIMIT = 5;
  var busy = false;
  var polls = 0;
  var pollTimer = 0;

  /** @param {string} url @param {function(Object)} done */
  function getJson(url, done) {
    var xhr = new XMLHttpRequest();
    xhr.open('GET', url);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
      done(xhr.status === 200 && data ? data : { ok: false, message: 'The server answered with HTTP ' + xhr.status });
    };
    xhr.onerror = function () { done({ ok: false, message: 'The server could not be reached' }); };
    xhr.send();
  }

  function isStale() { return !!body.querySelector('[data-ps-stale="1"]'); }

  /** Which folds are open, by project and position, so a re-render does not collapse what is being read. */
  function openFolds() {
    var open = [];
    var cards = body.querySelectorAll('.ps-card');
    for (var i = 0; i < cards.length; i++) {
      var folds = cards[i].querySelectorAll('details');
      for (var j = 0; j < folds.length; j++) {
        if (folds[j].open) { open.push(cards[i].getAttribute('data-project') + '|' + j); }
      }
    }
    return open;
  }

  function restoreFolds(open) {
    var cards = body.querySelectorAll('.ps-card');
    for (var i = 0; i < cards.length; i++) {
      var folds = cards[i].querySelectorAll('details');
      for (var j = 0; j < folds.length; j++) {
        var key = cards[i].getAttribute('data-project') + '|' + j;
        folds[j].open = open.indexOf(key) !== -1;
      }
    }
  }

  function schedulePoll() {
    window.clearTimeout(pollTimer);
    if (!isStale() || polls >= POLL_LIMIT) { return; }
    pollTimer = window.setTimeout(function () { polls += 1; load(); }, POLL_MS);
  }

  function load() {
    if (busy) { return; }
    busy = true;
    var button = document.getElementById('ps-refresh');
    if (button) { button.disabled = true; }
    getJson('/project-status-data', function (data) {
      busy = false;
      if (button) { button.disabled = false; }
      if (typeof data.html === 'string') {
        var open = openFolds();
        body.innerHTML = data.html;
        restoreFolds(open);
      } else {
        body.innerHTML = '<div class="ui-banner ui-banner-bad" role="alert" data-ps-failed="1"><strong>Project status is unavailable.</strong><span></span></div>';
        body.querySelector('span').textContent = data.message || 'Unknown error';
      }
      schedulePoll();
    });
  }

  var refresh = document.getElementById('ps-refresh');
  if (refresh) { refresh.addEventListener('click', function () { polls = 0; load(); }); }

  /** Fills a timeline fold from /project-timeline the first time it opens; a failure stays retryable. */
  function openTimeline(fold) {
    var target = fold.querySelector('.ps-timeline-body');
    if (!target || fold.getAttribute('data-loaded') === '1' || fold.getAttribute('data-loading') === '1') { return; }
    fold.setAttribute('data-loading', '1');
    target.textContent = 'Loading…';
    getJson('/project-timeline?project=' + encodeURIComponent(fold.getAttribute('data-ps-timeline') || ''), function (data) {
      fold.removeAttribute('data-loading');
      if (data.ok === true && typeof data.html === 'string') {
        fold.setAttribute('data-loaded', '1');
        target.className = 'ps-timeline-body';
        target.innerHTML = data.html;
      } else {
        target.className = 'ps-timeline-body ui-warn ui-small';
        target.textContent = 'The timeline could not be loaded: ' + (data.message || 'unknown error') + '. Close and open it to retry.';
      }
    });
  }

  // The toggle event does not bubble, so one capturing listener covers the folds a re-render replaces.
  document.addEventListener('toggle', function (e) {
    var fold = e.target;
    if (fold && fold.open && fold.hasAttribute && fold.hasAttribute('data-ps-timeline')) { openTimeline(fold); }
  }, true);

  // Folds restored open after a re-render are new elements whose toggle fires on their own; ones already open at load need a nudge.
  var initial = body.querySelectorAll('details[data-ps-timeline][open]');
  for (var i = 0; i < initial.length; i++) { openTimeline(initial[i]); }

  if (window.parent !== window && document.body.classList.contains('ui-embed')) {
    document.addEventListener('click', function (e) {
      var a = e.target && e.target.closest ? e.target.closest('a') : null;
      var m = a ? /^\/session\?session=([^&]+)$/.exec(a.getAttribute('href') || '') : null;
      if (!m || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
      e.preventDefault();
      window.parent.postMessage({ sessioneer: 'open', session: decodeURIComponent(m[1]), jump_line: '', replace: false }, window.location.origin);
    });
  }

  schedulePoll();
}());
