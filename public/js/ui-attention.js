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

  // Continue in form / New manager: the host builds the prompt and task, the card carries the folder, agent, profile and
  // model of the plan's last session; the dashboard's New Session form reads them once from sessionStorage. The top
  // window navigates because, framed in the wide layout's pane, the dashboard would not open the form itself.
  var NOTE_DELAY_MS = 1500;
  var formButtons = root.querySelectorAll('button[data-act="attention-form"]');
  function bindForm(button) {
    button.addEventListener('click', function () {
      if (button.disabled) { return; }
      var line = button.parentNode;
      while (line && line.tagName !== 'DETAILS') { line = line.parentNode; }
      var message = line ? line.querySelector('[data-attn-msg]') : null;
      function say(text) { if (message) { message.textContent = text; } }
      button.disabled = true;
      say('Preparing the form…');
      var finished = false;
      function fail(text) {
        if (finished) { return; }
        finished = true;
        say(text);
        button.disabled = false;
      }
      function open(data) {
        if (finished) { return; }
        finished = true;
        // A manager is always a Claude session: the hints may come from a worker on another agent or a small model.
        var manager = button.getAttribute('data-mode') === 'manager';
        var agent = manager ? 'claude' : (button.getAttribute('data-agent') || 'claude');
        var prefill = { agent: agent, prompt: data.prompt };
        var workdir = typeof data.workdir === 'string' && data.workdir ? data.workdir : button.getAttribute('data-workdir');
        if (workdir) { prefill.workdir = workdir; }
        var profile = button.getAttribute('data-profile');
        if (profile && agent === 'claude') { prefill.profile = profile; }
        var model = button.getAttribute('data-model');
        if (model && !manager) { prefill.model = model; }
        if (data.task_id) { prefill.task = String(data.task_id); }
        try { window.sessionStorage.setItem('ui-new-prefill', JSON.stringify(prefill)); } catch (e) {
          finished = false;
          fail('Could not open the form');
          return;
        }
        var go = function () { (window.top || window).location.href = '/'; };
        if (typeof data.note === 'string' && data.note) {
          say(data.note + '. Opening the form with a short prompt.');
          window.setTimeout(go, NOTE_DELAY_MS);
        } else {
          go();
        }
      }
      var xhr = new XMLHttpRequest();
      xhr.open('POST', '/action');
      xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.timeout = 60000;
      xhr.onload = function () {
        var data = null;
        if (xhr.status === 200) {
          try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
        }
        if (data && data.ok === true && typeof data.prompt === 'string' && data.prompt) {
          open(data);
        } else {
          fail(data && typeof data.message === 'string' && data.message ? data.message : 'Could not prepare the form. Try again.');
        }
      };
      xhr.onerror = xhr.ontimeout = function () { fail('Could not prepare the form. Try again.'); };
      xhr.send('action=attention_prefill&csrf_token=' + encodeURIComponent(root.getAttribute('data-csrf'))
        + '&plan_id=' + encodeURIComponent(button.getAttribute('data-plan')) + '&mode=' + encodeURIComponent(button.getAttribute('data-mode')));
    });
  }
  for (var j = 0; j < formButtons.length; j++) { bindForm(formButtons[j]); }
  // Back from the form can restore this page from the back/forward cache with a button still disabled.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) { return; }
    for (var k = 0; k < formButtons.length; k++) {
      var fb = /** @type {HTMLButtonElement} */ (formButtons[k]);
      fb.disabled = false;
      var d = /** @type {HTMLElement | null} */ (fb.parentNode);
      while (d && d.tagName !== 'DETAILS') { d = /** @type {HTMLElement | null} */ (d.parentNode); }
      var m = d ? d.querySelector('[data-attn-msg]') : null;
      if (m) { m.textContent = ''; }
    }
  });
})();
