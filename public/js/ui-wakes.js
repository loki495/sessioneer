/* Sessioneer wake-up rows, shared by the dashboard fold and the session info sheet.
   The server renders the rows (UiView::wakes_html); this wires their times, "Show full prompt",
   Edit and Cancel. Plain ES5 (see CLAUDE.md). */
(function () {
  'use strict';

  function closest(el, sel) {
    while (el && el.nodeType === 1) { if (el.matches(sel)) { return el; } el = el.parentNode; }
    return null;
  }

  // The tooltip keeps the host's local time; the text is the viewer's.
  function localize(root) {
    var times = root.querySelectorAll('time[data-at]');
    for (var i = 0; i < times.length; i++) {
      var d = new Date(Number(times[i].getAttribute('data-at')) * 1000);
      times[i].textContent = d.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
    }
  }

  function pad2(n) { return (n < 10 ? '0' : '') + n; }

  function localInput(t) {
    return t.getFullYear() + '-' + pad2(t.getMonth() + 1) + '-' + pad2(t.getDate()) + 'T' + pad2(t.getHours()) + ':' + pad2(t.getMinutes());
  }

  // A reload replaces the rows, so callers leave the list alone while a form holds unsaved typing.
  function editing(root) { return !!root.querySelector('form.ui-wake-edit:not([hidden])'); }

  function openEdit(row, button, opts) {
    var form = row.querySelector('form.ui-wake-edit');
    if (!form.hidden) { form.hidden = true; return; }
    button.disabled = true;
    opts.getJson('/wakes?job=' + encodeURIComponent(button.getAttribute('data-wake-edit'))).then(function (res) {
      button.disabled = false;
      if (!res || !res.ok) { opts.toast((res && res.message) || 'Could not load the prompt', true); return; }
      form.elements.at.value = localInput(new Date(Number(row.querySelector('time[data-at]').getAttribute('data-at')) * 1000));
      form.elements.text.value = res.prompt;
      form.hidden = false;
    }).catch(function () { button.disabled = false; opts.toast('Network error', true); });
  }

  // opts: toast(message, bad), getJson(url), post(url, params), refresh() to reload the list.
  function attach(root, opts) {
    root.addEventListener('click', function (e) {
      var show = closest(e.target, '[data-wake-show]');
      var cancel = closest(e.target, '[data-wake-cancel]');
      var edit = closest(e.target, '[data-wake-edit]');
      var close = closest(e.target, '[data-wake-edit-close]');
      var row = closest(e.target, '.ui-wake');
      if (!row || (!show && !cancel && !edit && !close)) { return; }
      if (edit) { openEdit(row, edit, opts); return; }
      if (close) { row.querySelector('form.ui-wake-edit').hidden = true; return; }

      if (show) {
        var pre = row.querySelector('pre.ui-wake-full');
        if (pre.getAttribute('data-loaded')) {
          pre.hidden = !pre.hidden;
          show.textContent = pre.hidden ? 'Show full prompt' : 'Hide full prompt';
          return;
        }
        opts.getJson('/wakes?job=' + encodeURIComponent(show.getAttribute('data-wake-show'))).then(function (res) {
          if (!res || !res.ok) { opts.toast((res && res.message) || 'Could not load the prompt', true); return; }
          pre.textContent = res.prompt;
          pre.setAttribute('data-loaded', '1');
          pre.hidden = false;
          show.textContent = 'Hide full prompt';
        }).catch(function () { opts.toast('Network error', true); });
        return;
      }

      var when = row.querySelector('time[data-at]').textContent;
      var preview = row.querySelector('.ui-wake-preview').textContent.slice(0, 80);
      if (!window.confirm('Cancel the wake-up at ' + when + ' that sends "' + preview + '"?')) { return; }
      cancel.disabled = true;
      opts.post('/action', { action: 'wake_cancel', job: cancel.getAttribute('data-wake-cancel') }).then(function (res) {
        opts.toast(res.message || (res.ok ? 'Cancelled' : 'Failed'), !res.ok);
        opts.refresh();
      }).catch(function () { cancel.disabled = false; opts.toast('Network error', true); });
    });

    root.addEventListener('submit', function (e) {
      var form = closest(e.target, 'form.ui-wake-edit');
      if (!form) { return; }
      e.preventDefault();
      var when = new Date(form.elements.at.value).getTime();
      if (!isFinite(when)) { opts.toast('Pick a time', true); return; }
      var save = form.querySelector('[type="submit"]');
      save.disabled = true;
      opts.post('/action', {
        action: 'wake_edit',
        job: closest(form, '.ui-wake').getAttribute('data-wake-job'),
        at: String(Math.floor(when / 1000)),
        text: form.elements.text.value
      }).then(function (res) {
        save.disabled = false;
        opts.toast(res.message || (res.ok ? 'Saved' : 'Failed'), !res.ok);
        if (res.ok) { form.hidden = true; opts.refresh(); }
      }).catch(function () { save.disabled = false; opts.toast('Network error', true); });
    });
  }

  window.UiWakes = { attach: attach, localize: localize, editing: editing };
}());
