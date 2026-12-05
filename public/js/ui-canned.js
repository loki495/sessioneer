/* Sessioneer saved messages: the menu behind a "Saved" button and the manage dialog, shared by the dashboard
   and the session page. Plain ES5 (see CLAUDE.md). Names and texts only ever go in through textContent or
   form values. */
(function () {
  'use strict';

  var opts = null;
  var menu = null;
  var menuButton = null;
  var items = [];
  var editing = null;
  var busy = false;

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) { node.className = cls; }
    if (text !== undefined) { node.textContent = text; }
    return node;
  }
  function button(text, cls, onClick) {
    var b = el('button', cls, text);
    b.type = 'button';
    b.addEventListener('click', onClick);
    return b;
  }

  // Also used by ui-select.js: arrays post as name[].
  function post(params) {
    var body = new URLSearchParams();
    body.append('csrf_token', opts.csrf);
    Object.keys(params).forEach(function (k) {
      var v = params[k];
      if (Array.isArray(v)) { v.forEach(function (item) { body.append(k + '[]', item); }); } else { body.append(k, v); }
    });
    return fetch('/action', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
    }).then(function (r) {
      return r.json().then(function (data) {
        return data && typeof data === 'object' && !Array.isArray(data) ? data : { ok: false, noReply: true, message: 'Unexpected response (' + r.status + ')' };
      }).catch(function () { return { ok: false, noReply: true, message: 'Unexpected response (' + r.status + ')' }; });
    }).catch(function () { return { ok: false, noReply: true, message: 'Network error' }; });
  }

  // ---- menu ----
  function closeMenu() {
    if (menu && menu.parentNode) { menu.parentNode.removeChild(menu); }
    menu = null;
    menuButton = null;
  }

  // Fixed, on whichever side of the button has more room; inside an open dialog so it stays in the top layer.
  function place(anchor) {
    var r = anchor.getBoundingClientRect();
    var above = r.top - 12;
    var below = window.innerHeight - r.bottom - 12;
    var up = above > below;
    menu.style.maxHeight = Math.max(up ? above : below, 150) + 'px';
    menu.style.left = Math.max(8, Math.min(r.right - menu.offsetWidth, window.innerWidth - menu.offsetWidth - 8)) + 'px';
    var top = up ? r.top - 4 - menu.offsetHeight : r.bottom + 4;
    menu.style.top = Math.max(8, Math.min(top, window.innerHeight - menu.offsetHeight - 8)) + 'px';
  }

  function pick(target, item) {
    var field = target.field;
    field.value = field.value.trim() === '' ? item.text : field.value.replace(/\s*$/, '') + '\n\n' + item.text;
    // Marked as a paste so the dictation watcher does not offer to send it.
    field.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertFromPaste' }));
    if (target.picked) { target.picked(item); }
  }

  function saveCurrent(target) {
    var params = { action: 'canned_save', text: target.field.value.trim() };
    if (target.listFlag && target.listFlag()) { params.include_recipients = '1'; }
    post(params).then(function (res) {
      opts.toast(res.ok ? 'Saved' : (res.message || 'Could not save'), !res.ok);
    });
  }

  function openMenu(anchor, target) {
    closeMenu();
    menuButton = anchor;
    post({ action: 'canned_list' }).then(function (res) {
      if (menuButton !== anchor || menu) { return; }
      if (!res.ok) { menuButton = null; opts.toast(res.message || 'Could not load saved messages', true); return; }
      menu = el('div', 'ui-saved-menu');
      menu.setAttribute('data-saved-menu', '');
      (res.items || []).forEach(function (item) {
        if (item.include_recipients && !target.showListed) { return; }
        var b = button(item.name, '', function () { closeMenu(); pick(target, item); });
        b.setAttribute('data-saved-item', '');
        menu.appendChild(b);
      });
      menu.appendChild(el('div', 'ui-saved-sep'));
      var save = button('Save current text', '', function () { closeMenu(); saveCurrent(target); });
      save.disabled = target.field.value.trim() === '';
      menu.appendChild(save);
      menu.appendChild(button('Manage…', '', function () { closeMenu(); openManage(); }));
      (anchor.closest('dialog') || document.body).appendChild(menu);
      place(anchor);
    });
  }

  function bind(anchor, target) {
    anchor.addEventListener('click', function () {
      if (menuButton === anchor) { closeMenu(); return; }
      openMenu(anchor, target);
    });
  }

  document.addEventListener('click', function (e) {
    if (menuButton && !menuButton.contains(e.target) && !(menu && menu.contains(e.target))) { closeMenu(); }
  }, true);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && menu) { e.preventDefault(); e.stopPropagation(); closeMenu(); }
  }, true);
  window.addEventListener('resize', function () { if (menu) { place(menuButton); } });

  // ---- manage dialog ----
  function dialog() { return /** @type {HTMLDialogElement} */ (document.getElementById('ui-canned-dialog')); }

  function showError(message) {
    var p = /** @type {HTMLElement} */ (dialog().querySelector('[data-canned-error]'));
    p.textContent = message || '';
    p.hidden = !message;
    if (message) { p.scrollIntoView({ block: 'nearest' }); }
  }

  function change(params, done) {
    if (busy) { return; }
    busy = true;
    showError('');
    post(params).then(function (res) {
      busy = false;
      if (!res.ok) { showError(res.message || 'Could not change the saved message'); return; }
      done(res);
      render();
    });
  }

  function editForm(row) {
    var name = el('input');
    name.type = 'text';
    name.value = editing.name;
    name.setAttribute('aria-label', 'Name');
    name.addEventListener('input', function () { editing.name = name.value; });
    var text = el('textarea');
    text.rows = 4;
    text.value = editing.text;
    text.setAttribute('aria-label', 'Text');
    text.addEventListener('input', function () { editing.text = text.value; });
    var label = el('label', 'ui-check');
    var flag = el('input');
    flag.type = 'checkbox';
    flag.checked = editing.flag;
    flag.addEventListener('change', function () { editing.flag = flag.checked; });
    label.appendChild(flag);
    label.appendChild(document.createTextNode(' Include the list of recipients'));
    var actions = el('div', 'ui-bulk-actions');
    actions.appendChild(button('Save', 'ui-btn ui-btn-primary', function () {
      var params = { action: 'canned_save', id: editing.id, name: editing.name, text: editing.text };
      if (editing.flag) { params.include_recipients = '1'; }
      change(params, function (res) {
        items = items.map(function (i) { return i.id === res.item.id ? res.item : i; });
        editing = null;
      });
    }));
    actions.appendChild(button('Cancel', 'ui-btn', function () { editing = null; showError(''); render(); }));
    [name, text, label, actions].forEach(function (node) { row.appendChild(node); });
  }

  function viewRow(row, item, index) {
    row.appendChild(el('strong', '', item.name));
    row.appendChild(el('p', 'ui-small ui-muted ui-canned-text', item.text));
    if (item.include_recipients) { row.appendChild(el('span', 'ui-small ui-muted', 'Includes the list of recipients')); }
    var actions = el('div', 'ui-bulk-actions');
    actions.appendChild(button('Edit', 'ui-btn', function () {
      editing = { id: item.id, name: item.name, text: item.text, flag: !!item.include_recipients };
      showError('');
      render();
    }));
    [['Move up', 'up', index === 0], ['Move down', 'down', index === items.length - 1]].forEach(function (move) {
      var b = button(move[0], 'ui-btn', function () {
        change({ action: 'canned_move', id: item.id, direction: move[1] }, function (res) { items = res.items || []; });
      });
      b.disabled = move[2];
      actions.appendChild(b);
    });
    actions.appendChild(button('Delete', 'ui-btn ui-btn-danger', function () {
      if (!window.confirm('Delete the saved message "' + item.name + '"?')) { return; }
      change({ action: 'canned_delete', id: item.id }, function () {
        items = items.filter(function (i) { return i.id !== item.id; });
      });
    }));
    row.appendChild(actions);
  }

  function render() {
    var list = dialog().querySelector('[data-canned-list]');
    list.textContent = '';
    if (!items.length) { list.appendChild(el('p', 'ui-muted', 'No saved messages.')); }
    items.forEach(function (item, index) {
      var row = el('div', 'ui-canned-row');
      row.setAttribute('data-canned-row', item.id);
      if (editing && editing.id === item.id) { editForm(row); } else { viewRow(row, item, index); }
      list.appendChild(row);
    });
  }

  function openManage() {
    post({ action: 'canned_list' }).then(function (res) {
      if (!res.ok) { opts.toast(res.message || 'Could not load saved messages', true); return; }
      items = res.items || [];
      editing = null;
      showError('');
      render();
      if (!dialog().open) { dialog().showModal(); }
    });
  }

  window['UiCanned'] = {
    attach: function (options) { opts = options; },
    bind: bind,
    post: post,
    closeMenu: closeMenu
  };
}());
