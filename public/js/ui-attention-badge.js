(function () {
  'use strict';
  var badges = document.querySelectorAll('[data-attention-badge]');
  if (!badges.length) { return; }
  var xhr = new XMLHttpRequest();
  xhr.open('GET', '/attention-count');
  xhr.setRequestHeader('Accept', 'application/json');
  xhr.onload = function () {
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
