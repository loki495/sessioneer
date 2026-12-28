(function () {
  'use strict';
  var badges = document.querySelectorAll('[data-attention-badge]');
  if (!badges.length) { return; }

  // Every page that loads this script also loads offline.js, which nothing else
  // on the Attention and Loose ends pages clears: the pill would stay up after a
  // stray offline signal. This request runs on every load, so its answer is the
  // fresh-read proof. offline.js loads after this file, hence the lazy lookup.
  function reportConnection() {
    var offline = window.SessioneerOffline;
    if (!offline) { return; }
    if (xhr.getResponseHeader('X-Sessioneer-Offline') === '1') {
      offline.markOffline(xhr.getResponseHeader('X-Sessioneer-Cached-At'));
    } else {
      offline.markOnline();
    }
  }

  var xhr = new XMLHttpRequest();
  xhr.open('GET', '/attention-count');
  xhr.setRequestHeader('Accept', 'application/json');
  xhr.onload = function () {
    reportConnection();
    var data;
    try { data = JSON.parse(xhr.responseText); } catch (e) { return; }
    if (xhr.status !== 200 || !data || data.ok !== true || typeof data.count !== 'number' || data.count <= 0) { return; }
    for (var i = 0; i < badges.length; i++) {
      badges[i].textContent = String(data.count);
      badges[i].hidden = false;
    }
  };
  xhr.send();
})();
