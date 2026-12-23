(function () {
  'use strict';
  var root = document.getElementById('attn');
  if (!root) { return; }
  var buttons = root.querySelectorAll('button[data-act="attention-continue"]');
  function bind(button) {
    button.addEventListener('click', function () {
      if (button.disabled) { return; }
      var line = button.parentNode;
      while (line && line.tagName !== 'DETAILS') { line = line.parentNode; }
      var message = line ? line.querySelector('[data-attn-msg]') : null;
      if (!message) { return; }
      button.disabled = true;
      message.textContent = '';
      var xhr = new XMLHttpRequest();
      var finished = false;
      function done(data) {
        if (finished) { return; }
        finished = true;
        if (data && data.unknown === true) {
          message.textContent = 'The outcome is unknown. Reload this page and check sessions before trying again.';
        } else if (data && data.ok === true && typeof data.name === 'string' && data.name) {
          var link = document.createElement('a');
          link.className = 'ui-btn ui-btn-primary';
          link.textContent = 'Started';
          link.href = '/session?session=' + encodeURIComponent(data.name);
          button.parentNode.replaceChild(link, button);
        } else if (data && data.ok === false && typeof data.message === 'string' && data.message) {
          message.textContent = data.message;
          button.disabled = false;
        } else {
          message.textContent = 'The outcome is unknown. Reload this page and check sessions before trying again.';
        }
      }
      xhr.open('POST', '/action');
      xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.timeout = 60000;
      xhr.onload = function () {
        var data = null;
        if (xhr.status === 200) {
          try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
        }
        done(data);
      };
      xhr.onerror = xhr.ontimeout = function () { done(null); };
      xhr.send('action=attention_continue&csrf_token=' + encodeURIComponent(root.getAttribute('data-csrf')) + '&plan_id=' + encodeURIComponent(button.getAttribute('data-plan')));
    });
  }
  for (var i = 0; i < buttons.length; i++) { bind(buttons[i]); }
})();
