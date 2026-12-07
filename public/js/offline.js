// Offline reading, on every page.
//
// public/sw.js caches the app shell and the reads that fill it (pages, /history,
// session detail, opened files) and serves the last copy when the server or
// Cloudflare Access cannot be reached. This file registers that worker on every
// load - the push code only registers it once notifications are enabled - asks
// iOS to keep the cache, and drives the banner that says when the copy was saved.
//
// The banner is deliberately a floating pill: the session page and the dashboard
// both own their bottom edge (composer, tab bar) and their top header, and a
// flow element there would shift the layout on every reconnect.
(function () {
  var banner = document.getElementById('sess-offline');
  var label = document.getElementById('sess-offline-text');
  var offlineNow = false;

  function relative(iso) {
    var at = Date.parse(iso || '');
    if (!isFinite(at)) { return ''; }
    var minutes = Math.max(0, Math.round((Date.now() - at) / 60000));
    if (minutes < 1) { return 'saved just now'; }
    if (minutes < 60) { return 'saved ' + minutes + ' min ago'; }
    var hours = Math.round(minutes / 60);
    if (hours < 24) { return 'saved ' + hours + ' h ago'; }

    return 'saved ' + Math.round(hours / 24) + ' d ago';
  }

  function show(cachedAt, generic) {
    offlineNow = true;
    document.documentElement.setAttribute('data-offline', '1');
    if (!banner || !label) { return; }
    var when = generic ? '' : relative(cachedAt);
    label.textContent = when === '' ? 'Offline - showing the saved copy' : 'Offline - ' + when;
    banner.hidden = false;
  }

  function hide() {
    offlineNow = false;
    document.documentElement.removeAttribute('data-offline');
    if (banner) { banner.hidden = true; }
  }

  window.SessioneerOffline = {
    isOffline: function () { return offlineNow; },
    markOffline: function (cachedAt) { show(cachedAt, !cachedAt); },
    markOnline: hide
  };

  if (navigator.onLine === false) { show(null, true); }
  window.addEventListener('online', hide);
  window.addEventListener('offline', function () { show(null, true); });

  if (!('serviceWorker' in navigator)) { return; }

  navigator.serviceWorker.addEventListener('message', function (event) {
    var data = event.data || {};
    if (data.type === 'sessioneer-offline') { show(data.at, !data.at); }
  });

  navigator.serviceWorker.register('/sw.js').catch(function () {});

  // Safari treats a site it has not used for a while as evictable. Asking for
  // persistent storage is the only lever a page has; a denied request is normal
  // and the cache then behaves like any other Safari storage.
  try {
    if (navigator.storage && navigator.storage.persist) { navigator.storage.persist().catch(function () {}); }
  } catch (error) {}
}());
