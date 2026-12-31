/*!
 * Medix — global UI behaviours
 * Loaded on every authenticated page via includes/header.php.
 *
 *  - Toasts (NX.toast) — also replaces blocking window.alert()
 *  - Styled confirm dialogs for [data-nx-confirm] forms, links and buttons
 *  - Command palette (Ctrl/Cmd+K or "/"): pages, actions, live patient search
 *  - Keyboard shortcuts + help sheet ("?")
 *  - Light/dark theme and collapsible sidebar (remembered per browser)
 *  - Real-time notifications (SSE) with unread count, kept across page loads
 *  - Modals: Esc / backdrop click to close, focus on open
 *  - Double-submit protection on forms
 */
/** Escape text before it is placed in markup built as a string. */
function nxEsc(v) {
    return String(v === null || v === undefined ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}
function nxCanChart() { var c = (window.NX_CONTEXT || {}).can || {}; return (c.charts | 0) >= 1; }

(function () {
  'use strict';

  var ctx = window.NX_CONTEXT || {};
  var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
  var store = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} },
    del: function (k) { try { localStorage.removeItem(k); } catch (e) {} }
  };

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function el(tag, attrs, children) {
    var n = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) {
      if (k === 'class') n.className = attrs[k];
      else if (k === 'text') n.textContent = attrs[k];
      else if (k.indexOf('on') === 0) n.addEventListener(k.slice(2), attrs[k]);
      else n.setAttribute(k, attrs[k]);
    });
    (children || []).forEach(function (c) { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return n;
  }
  function icon(name, cls) { return el('span', { class: 'material-symbols-outlined ' + (cls || ''), 'aria-hidden': 'true', text: name }); }

  function relTime(ts) {
    var t = typeof ts === 'number' ? ts : Date.parse(String(ts || '').replace(' ', 'T'));
    if (!t) return '';
    var d = Math.round((Date.now() - t) / 1000);
    if (d < 45) return 'Just now';
    if (d < 3600) return Math.round(d / 60) + ' min ago';
    if (d < 86400) return Math.round(d / 3600) + ' h ago';
    return new Date(t).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
  }

  var NX = window.NX = window.NX || {};

  /* ---------------------------------------------------------------- Toasts */
  var toastHost;
  NX.toast = function (title, message, type, opts) {
    opts = opts || {};
    type = type || 'success';
    if (!toastHost) {
      toastHost = el('div', { class: 'nx-toasts', role: 'region', 'aria-live': 'polite', 'aria-label': 'Notifications' });
      document.body.appendChild(toastHost);
    }
    var icons = { success: 'check_circle', error: 'error', info: 'info', warning: 'warning' };
    var colors = { success: 'text-emerald-600', error: 'text-red-600', info: 'text-blue-600', warning: 'text-amber-600' };
    var close = el('button', { type: 'button', class: 'nx-icon-btn !w-7 !h-7 -mr-1 -mt-1', 'aria-label': 'Dismiss' }, [icon('close', '!text-[18px]')]);
    var body = el('div', { class: 'flex-1 min-w-0' }, [
      el('div', { class: 'text-sm font-semibold text-slate-900', text: title || '' }),
      message ? el('div', { class: 'text-[13px] text-slate-600 mt-0.5 break-words', text: message }) : null
    ]);
    if (opts.action) {
      body.appendChild(el('button', { type: 'button', class: 'mt-2 text-[13px] font-semibold text-blue-700 hover:underline', text: opts.action.label, onclick: function () { opts.action.run(); dismiss(); } }));
    }
    var t = el('div', { class: 'nx-toast is-' + type, role: type === 'error' ? 'alert' : 'status' }, [icon(icons[type] || 'info', colors[type] + ' fill'), body, close]);
    function dismiss() { t.classList.add('is-leaving'); setTimeout(function () { t.remove(); }, 200); }
    close.addEventListener('click', dismiss);
    toastHost.appendChild(t);
    var ttl = opts.duration || (type === 'error' ? 8000 : 4500);
    var timer = setTimeout(dismiss, ttl);
    t.addEventListener('mouseenter', function () { clearTimeout(timer); });
    t.addEventListener('mouseleave', function () { timer = setTimeout(dismiss, 2000); });
    return dismiss;
  };

  // alert() blocks the whole clinic workflow; show it as a toast instead.
  var nativeAlert = window.alert;
  window.alert = function (msg) {
    msg = String(msg == null ? '' : msg);
    var bad = /(error|fail|exception|invalid|denied|not configured|could not|unable)/i.test(msg);
    try { NX.toast(bad ? 'Something needs attention' : 'Done', msg, bad ? 'error' : 'success'); }
    catch (e) { nativeAlert(msg); }
  };

  /* --------------------------------------------------------------- Dialogs */
  var dialog;
  NX.confirm = function (message, opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      if (!window.HTMLDialogElement) { resolve(window.confirm(message)); return; }
      if (!dialog) {
        dialog = el('dialog', { class: 'nx-dialog', 'aria-labelledby': 'nx-dlg-title' });
        document.body.appendChild(dialog);
      }
      var danger = opts.danger !== undefined ? opts.danger : /(delete|remove|revoke|cancel|clear|flush|void|discard)/i.test(message);
      dialog.innerHTML = '';
      var ok = el('button', { type: 'button', class: 'nx-btn text-white ' + (danger ? 'bg-red-600 hover:bg-red-700' : 'bg-blue-700 hover:bg-blue-800'), text: opts.okLabel || (danger ? 'Yes, continue' : 'Continue') });
      var cancel = el('button', { type: 'button', class: 'btn-secondary', text: 'Cancel' });
      dialog.appendChild(el('div', { class: 'p-6' }, [
        el('div', { class: 'flex gap-4' }, [
          el('div', { class: 'w-10 h-10 rounded-full flex items-center justify-center shrink-0 ' + (danger ? 'bg-red-50 text-red-600' : 'bg-blue-50 text-blue-700') }, [icon(danger ? 'warning' : 'help')]),
          el('div', { class: 'min-w-0' }, [
            el('h2', { id: 'nx-dlg-title', class: 'text-base font-semibold text-slate-900', text: opts.title || (danger ? 'Please confirm' : 'Continue?') }),
            el('p', { class: 'text-sm text-slate-600 mt-1 break-words', text: message })
          ])
        ]),
        el('div', { class: 'flex justify-end gap-2 mt-6' }, [cancel, ok])
      ]));
      function done(v) { dialog.close(); resolve(v); }
      ok.addEventListener('click', function () { done(true); });
      cancel.addEventListener('click', function () { done(false); });
      dialog.addEventListener('cancel', function (e) { e.preventDefault(); done(false); }, { once: true });
      dialog.addEventListener('click', function (e) { if (e.target === dialog) done(false); });
      dialog.showModal();
      cancel.focus();
    });
  };

  // [data-nx-confirm] on forms, links and submit buttons
  document.addEventListener('click', function (e) {
    var trigger = e.target.closest('a[data-nx-confirm], button[data-nx-confirm], input[type=submit][data-nx-confirm]');
    if (!trigger || trigger.dataset.nxConfirmed) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    NX.confirm(trigger.getAttribute('data-nx-confirm')).then(function (yes) {
      if (!yes) return;
      if (trigger.tagName === 'A') { window.location.href = trigger.href; return; }
      trigger.dataset.nxConfirmed = '1';
      var form = trigger.form;
      if (form) {
        if (form.requestSubmit) form.requestSubmit(trigger); else trigger.click();
      } else trigger.click();
      setTimeout(function () { delete trigger.dataset.nxConfirmed; }, 0);
    });
  }, true);

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('form[data-nx-confirm]') || form.dataset.nxConfirmed) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    NX.confirm(form.getAttribute('data-nx-confirm')).then(function (yes) {
      if (!yes) return;
      form.dataset.nxConfirmed = '1';
      var submitter = e.submitter;
      if (form.requestSubmit) form.requestSubmit(submitter && submitter.form === form ? submitter : undefined); else form.submit();
      setTimeout(function () { delete form.dataset.nxConfirmed; }, 0);
    });
  }, true);

  /* ------------------------------------------- Double-submit protection */
  document.addEventListener('submit', function (e) {
    var form = e.target;
    setTimeout(function () {
      if (e.defaultPrevented || form.target === '_blank' || form.hasAttribute('data-nx-no-lock')) return;
      var btn = e.submitter || form.querySelector('button[type=submit], button:not([type])');
      if (!btn || btn.disabled) return;
      // Keep the clicked button's name/value in the request
      if (btn.name) {
        var h = el('input', { type: 'hidden', name: btn.name, value: btn.value });
        form.appendChild(h);
      }
      btn.classList.add('is-loading');
      btn.setAttribute('aria-busy', 'true');
      btn.disabled = true;
      setTimeout(function () { btn.disabled = false; btn.classList.remove('is-loading'); btn.removeAttribute('aria-busy'); }, 6000);
    }, 0);
  });
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    $all('button.is-loading').forEach(function (b) { b.disabled = false; b.classList.remove('is-loading'); });
  });

  /* ---------------------------------------------------------------- Modals */
  function isOverlay(n) {
    return !!(n && n.nodeType === 1 && n.tagName === 'DIV' && (n.hasAttribute('data-nx-modal') ||
      (/modal/i.test(n.id || '') && n.classList.contains('fixed') && n.classList.contains('inset-0'))));
  }
  function visibleModals() {
    return $all('[data-nx-modal], div[id*="odal"]').filter(function (m) {
      return isOverlay(m) && !m.classList.contains('hidden') && getComputedStyle(m).display !== 'none';
    });
  }
  function syncScrollLock() {
    document.body.classList.toggle('nx-scroll-locked', visibleModals().length > 0);
  }
  NX.openModal = function (id) {
    var m = document.getElementById(id);
    if (!m) return;
    // A dialog opened on top of another one is raised above it
    if (visibleModals().length) m.classList.add('nx-stacked');
    m.classList.remove('hidden');
    m.classList.add('flex');
    m.dataset.nxReturnFocus = '1';
    NX._lastFocus = document.activeElement;
    syncScrollLock();
    setTimeout(function () {
      var f = m.querySelector('[autofocus], input:not([type=hidden]):not([disabled]), select, textarea, button:not([aria-label="Close"])');
      if (f) try { f.focus({ preventScroll: true }); } catch (e) {}
    }, 30);
  };
  NX.closeModal = function (id) {
    var m = typeof id === 'string' ? document.getElementById(id) : id;
    if (!m) return;
    m.classList.add('hidden');
    m.classList.remove('nx-stacked');
    if (m.id === 'modal-document-viewer') { var f = $('#doc-viewer-frame'); if (f) f.src = 'about:blank'; }
    syncScrollLock();
    if (NX._lastFocus && NX._lastFocus.focus) try { NX._lastFocus.focus({ preventScroll: true }); } catch (e) {}
  };
  // A dialog rendered open by the server (an edit form reached by link) still
  // needs the page behind it to stop scrolling
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', syncScrollLock);
  } else {
    syncScrollLock();
  }

  // Close on backdrop click
  document.addEventListener('mousedown', function (e) {
    if (isOverlay(e.target) && !e.target.classList.contains('hidden') && !e.target.hasAttribute('data-nx-static')) {
      var target = e.target;
      document.addEventListener('mouseup', function up(ev) {
        if (ev.target === target) NX.closeModal(target);
      }, { once: true });
    }
  });

  /* ------------------------------------------------------- Menus/popovers */
  function bindMenu(btnId, menuId, onOpen) {
    var btn = document.getElementById(btnId), menu = document.getElementById(menuId);
    if (!btn || !menu) return null;
    function set(open) {
      menu.hidden = !open;
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open && onOpen) onOpen();
      if (open) { var first = menu.querySelector('a[href], button:not([disabled])'); if (first) try { first.focus({ preventScroll: true }); } catch (e) {} }
    }
    menu.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !menu.hidden) { e.stopPropagation(); set(false); try { btn.focus(); } catch (x) {} } });
    btn.addEventListener('click', function (e) { e.stopPropagation(); closeMenus(menu); set(menu.hidden); });
    document.addEventListener('click', function (e) { if (!menu.hidden && !menu.contains(e.target)) set(false); });
    menu.addEventListener('click', function (e) { if (e.target.closest('a, button.nx-menu-item')) set(false); });
    return { menu: menu, set: set };
  }
  var menus = [];
  function closeMenus(except) { menus.forEach(function (m) { if (m && m.menu !== except) m.set(false); }); }

  /* --------------------------------------------------------- Theme toggle */
  function applyThemeIcon() {
    var dark = document.documentElement.classList.contains('dark');
    $all('[data-nx-theme-icon]').forEach(function (i) { i.textContent = dark ? 'light_mode' : 'dark_mode'; });
    $all('[data-nx-theme-toggle]').forEach(function (b) { b.setAttribute('aria-label', dark ? 'Switch to light theme' : 'Switch to dark theme'); });
  }
  // 'system' follows the device; 'light'/'dark' are explicit
  NX.applyTheme = function (theme) {
    var dark = theme === 'dark' ||
      (theme === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.classList.toggle('dark', dark);
    applyThemeIcon();
  };
  NX.toggleTheme = function () {
    var dark = !document.documentElement.classList.contains('dark');
    document.documentElement.classList.toggle('dark', dark);
    store.set('nx-theme', dark ? 'dark' : 'light');
    applyThemeIcon();
    // Signed-in people have a saved theme that is applied on every page, so save
    // the choice there too; otherwise the next page would put the old theme back.
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta && window.fetch) {
      fetch('actions/theme_save.php', {
        method: 'POST', credentials: 'same-origin', keepalive: true,
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': meta.content },
        body: JSON.stringify({ theme: dark ? 'dark' : 'light' })
      }).catch(function () {});
    }
  };
  NX.toggleSidebar = function () {
    var c = !document.documentElement.classList.contains('nx-sidebar-collapsed');
    document.documentElement.classList.toggle('nx-sidebar-collapsed', c);
    store.set('nx-sidebar', c ? 'collapsed' : 'open');
    // Remember for this visit only; the saved preference is the starting point
    try { sessionStorage.setItem('nx-sidebar', c ? 'collapsed' : 'open'); } catch (e) {}
  };

  /* -------------------------------------------------------- Notifications */
  var notifKey = 'nx-notifs:' + (ctx.tenant || 'default');
  var notifs = [];
  try { notifs = JSON.parse(store.get(notifKey, '[]')) || []; } catch (e) { notifs = []; }
  function saveNotifs() { store.set(notifKey, JSON.stringify(notifs.slice(0, 30))); }
  function renderNotifs() {
    var list = $('#notif-list'), empty = $('#notif-empty'), badge = $('#notif-badge');
    if (!list) return;
    list.innerHTML = '';
    notifs.forEach(function (n) {
      var appt = /appointment|booked/i.test(n.title || '');
      var item = el('a', { href: n.patient_id ? (nxCanChart() ? 'patient_detail.php?id=' + encodeURIComponent(n.patient_id) : 'patients.php') : '#', class: 'flex gap-3 px-4 py-3 border-b border-slate-100 hover:bg-slate-50 transition ' + (n.read ? '' : 'bg-blue-50/40') }, [
        el('span', { class: 'w-8 h-8 rounded-full flex items-center justify-center shrink-0 ' + (appt ? 'bg-sky-100 text-sky-700' : 'bg-emerald-100 text-emerald-700') }, [icon(appt ? 'event_available' : 'person_add', '!text-[18px]')]),
        el('span', { class: 'min-w-0 flex-1' }, [
          el('span', { class: 'block text-[13px] font-semibold text-slate-900', text: n.title || 'Notification' }),
          el('span', { class: 'block text-[13px] text-slate-600 leading-snug', text: n.message || '' }),
          el('span', { class: 'block text-[11px] text-slate-400 mt-1', 'data-nx-time': n.receivedAt, text: relTime(n.receivedAt) })
        ]),
        n.read ? null : el('span', { class: 'nx-dot bg-blue-600 mt-1.5', 'aria-label': 'Unread' })
      ]);
      list.appendChild(item);
    });
    if (empty) empty.style.display = notifs.length ? 'none' : '';
    var unread = notifs.filter(function (n) { return !n.read; }).length;
    if (badge) {
      badge.textContent = unread > 9 ? '9+' : String(unread);
      badge.classList.toggle('hidden', unread === 0);
    }
    var bell = $('#notif-bell-btn');
    if (bell) bell.setAttribute('aria-label', unread ? 'Notifications, ' + unread + ' unread' : 'Notifications');
  }
  // Which alerts this person asked for (Settings → Alerts)
  function wantsAlert(data) {
    var p = ctx.alerts || {};
    if (data.type === 'patient_registered' && p.alert_patient_registered === false) return false;
    if (data.type === 'appointment_booked' && p.alert_appointment_booked === false) return false;
    return true;
  }

  function beep() {
    if (!(ctx.alerts || {}).alert_sound) return;
    try {
      var AC = window.AudioContext || window.webkitAudioContext;
      if (!AC) return;
      var c = new AC(), o = c.createOscillator(), g = c.createGain();
      o.type = 'sine'; o.frequency.value = 880;
      g.gain.setValueAtTime(0.0001, c.currentTime);
      g.gain.exponentialRampToValueAtTime(0.08, c.currentTime + 0.01);
      g.gain.exponentialRampToValueAtTime(0.0001, c.currentTime + 0.25);
      o.connect(g); g.connect(c.destination);
      o.start(); o.stop(c.currentTime + 0.26);
      setTimeout(function () { c.close(); }, 500);
    } catch (e) {}
  }

  function addNotif(data) {
    var key = [data.title, data.patient_id, data.timestamp].join('|');
    if (notifs.some(function (n) { return n.key === key; })) return;
    notifs.unshift({ key: key, title: data.title, message: data.message, patient_id: data.patient_id || '', receivedAt: Date.now(), read: false });
    saveNotifs();
    renderNotifs();
    beep();
    NX.toast(data.title, data.message, 'info', (data.patient_id && nxCanChart()) ? { action: { label: 'Open chart', run: function () { location.href = 'patient_detail.php?id=' + encodeURIComponent(data.patient_id); } } } : {});
  }
  window.addNotificationItem = addNotif; // legacy name
  window.clearAllNotifications = function () { notifs = []; saveNotifs(); renderNotifs(); };

  function startStream() {
    if (typeof EventSource === 'undefined') return;
    var es, retries = 0, closed = false;
    var idKey = 'nx-sse-id:' + (ctx.tenant || 'default');

    // Remember where the stream got to, so a reconnect — or the next page —
    // picks up from there instead of silently skipping what happened between.
    function lastId() { return store.get(idKey, ''); }
    function rememberId(id) { if (id) store.set(idKey, id); }

    function connect() {
      if (closed) return;
      var url = 'api/notifications/stream.php';
      var resumeFrom = lastId();
      if (resumeFrom) url += '?lastEventId=' + encodeURIComponent(resumeFrom);
      es = new EventSource(url);

      es.onmessage = function (event) {
        rememberId(event.lastEventId);
        var data;
        try { data = JSON.parse(event.data); } catch (e) { return; }
        retries = 0;
        if (data.status === 'unauthenticated' || data.enabled === false) {
          closed = true;
          es.close();
          var s = $('#notif-status');
          if (s) s.textContent = data.enabled === false
            ? 'Live updates are turned off for this clinic'
            : 'Sign in again to receive updates';
          return;
        }
        if (data.title && data.message && wantsAlert(data)) addNotif(data);
      };

      es.onerror = function () {
        // The server ends each stream after ~25s on purpose. The browser
        // reconnects on its own; we only step in once it has given up.
        if (es.readyState === EventSource.CLOSED && !closed) {
          retries++;
          if (retries < 10) setTimeout(connect, Math.min(30000, 2000 * retries));
          else {
            var s = $('#notif-status');
            if (s) s.textContent = 'Live updates are offline — reload to try again';
          }
        }
      };
    }

    connect();
    window.addEventListener('pagehide', function () { closed = true; if (es) es.close(); });

    // A background tab does not need a live connection, and each open stream
    // holds one PHP worker on the server. Hand it back while the tab is hidden;
    // on return the stream resumes from the last event it saw, so nothing is lost.
    document.addEventListener('visibilitychange', function () {
      if (closed) return;
      if (document.hidden) { if (es) { es.close(); es = null; } }
      else if (!es || es.readyState === EventSource.CLOSED) { retries = 0; connect(); }
    });
  }

  /* ------------------------------------------------------ Command palette */
  var palette, paletteInput, paletteList, paletteItems = [], paletteIndex = 0, searchTimer, searchSeq = 0;
  var actions = [
    { label: 'Register a new patient', icon: 'person_add', url: 'register_patient.php', need: ['patients', 2], keywords: 'new add patient create', hint: 'N' },
    { label: 'Book an appointment', icon: 'calendar_add_on', url: 'appointment.php?action=book', need: ['appointments', 2], keywords: 'schedule booking new' },
    { label: 'Start a clinical encounter', icon: 'stethoscope', url: 'clinical_visit.php', need: ['encounters', 2], keywords: 'visit consult soap' },
    { label: 'Create an invoice', icon: 'receipt_long', url: 'billing.php', need: ['billing', 2], keywords: 'bill charge payment' },
    { label: 'Switch light / dark theme', icon: 'contrast', run: function () { NX.toggleTheme(); }, keywords: 'dark mode theme night', hint: 'Shift D' },
    { label: 'Keyboard shortcuts', icon: 'keyboard', run: function () { NX.showHelp(); }, keywords: 'help keys', hint: '?' },
    { label: 'Sign out', icon: 'logout', url: 'actions/logout.php', keywords: 'logout exit' }
  ];

  function buildPalette() {
    palette = el('div', { class: 'nx-palette-backdrop', hidden: '', role: 'presentation' });
    var box = el('div', { class: 'nx-palette', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Search' });
    var wrap = el('div', { class: 'relative' }, [icon('search', 'absolute left-4 top-1/2 -translate-y-1/2 text-slate-400')]);
    paletteInput = el('input', { type: 'text', placeholder: 'Search patients by name, MRN or phone — or jump to a page', autocomplete: 'off', spellcheck: 'false', 'aria-controls': 'nx-palette-list', role: 'combobox', 'aria-expanded': 'true', 'aria-label': 'Search patients and pages' });
    wrap.appendChild(paletteInput);
    paletteList = el('div', { id: 'nx-palette-list', class: 'nx-palette-list', role: 'listbox' });
    var foot = el('div', { class: 'nx-palette-foot' }, [
      el('span', {}, [el('kbd', { text: '↑' }), ' ', el('kbd', { text: '↓' }), ' to move']),
      el('span', {}, [el('kbd', { text: 'Enter' }), ' to open']),
      el('span', {}, [el('kbd', { text: 'Esc' }), ' to close'])
    ]);
    box.appendChild(wrap); box.appendChild(paletteList); box.appendChild(foot);
    palette.appendChild(box);
    document.body.appendChild(palette);

    palette.addEventListener('mousedown', function (e) { if (e.target === palette) NX.closePalette(); });
    paletteInput.addEventListener('input', function () { paletteIndex = 0; renderPalette(paletteInput.value); });
    paletteInput.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); movePalette(1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); movePalette(-1); }
      else if (e.key === 'Enter') { e.preventDefault(); runPaletteItem(paletteItems[paletteIndex], e.ctrlKey || e.metaKey); }
      else if (e.key === 'Escape') { e.preventDefault(); NX.closePalette(); }
    });
  }
  function score(text, q) {
    text = text.toLowerCase();
    if (!q) return 1;
    if (text.indexOf(q) === 0) return 3;
    if (text.indexOf(' ' + q) !== -1) return 2;
    if (text.indexOf(q) !== -1) return 1;
    return 0;
  }
  function renderPalette(q, remote) {
    q = (q || '').trim().toLowerCase();
    var sections = [];
    if (remote && (remote.patients.length || remote.appointments.length)) {
      if (remote.patients.length) sections.push({ title: 'Patients', items: remote.patients.map(function (p) {
        return { label: p.name, icon: 'person', sub: [p.mrn, p.summary].filter(Boolean).join(' · '), meta: p.allergies ? 'Allergy: ' + p.allergies : p.phone, warn: !!p.allergies, url: (p.chart === false ? 'patients.php?q=' + encodeURIComponent(p.name) : 'patient_detail.php?id=' + encodeURIComponent(p.id)), initials: p.initials };
      }) });
      if (remote.appointments.length) sections.push({ title: 'Upcoming appointments', items: remote.appointments.map(function (a) {
        return { label: a.patient_name, icon: 'event', sub: a.doctor_name, meta: a.appointment_date + ' · ' + a.time, url: 'appointment.php?date=' + encodeURIComponent(a.appointment_date) };
      }) });
    } else if (remote && q.length >= 2) {
      sections.push({ title: 'Patients', empty: 'No patients match “' + q + '”.', items: [{ label: 'Register “' + q + '” as a new patient', icon: 'person_add', url: 'register_patient.php' }] });
    } else if (q.length >= 2) {
      sections.push({ title: 'Patients', loading: true, items: [] });
    }
    var pages = (ctx.nav || []).map(function (n) { return { label: n.label, icon: n.icon, url: n.url, s: Math.max(score(n.label, q), score(n.keywords || '', q) ? 1 : 0), hint: 'Page' }; })
      .filter(function (n) { return n.s > 0; }).sort(function (a, b) { return b.s - a.s; });
    var canDo = function (a) { return !a.need || !ctx.can || (ctx.can[a.need[0]] || 0) >= a.need[1]; };
    var acts = actions.filter(canDo).map(function (a) { return Object.assign({ s: Math.max(score(a.label, q), score(a.keywords || '', q) ? 1 : 0) }, a); })
      .filter(function (a) { return a.s > 0; });
    if (pages.length) sections.push({ title: q ? 'Pages' : 'Go to', items: pages.slice(0, q ? 5 : 10) });
    if (acts.length) sections.push({ title: 'Actions', items: acts.slice(0, q ? 4 : 7) });

    paletteList.innerHTML = '';
    paletteItems = [];
    sections.forEach(function (sec) {
      paletteList.appendChild(el('div', { class: 'nx-palette-section', text: sec.title }));
      if (sec.loading) paletteList.appendChild(el('div', { class: 'px-3 py-2 text-[13px] text-slate-500', text: 'Searching…' }));
      if (sec.empty) paletteList.appendChild(el('div', { class: 'px-3 pb-1 text-[13px] text-slate-500', text: sec.empty }));
      sec.items.forEach(function (it) {
        var idx = paletteItems.length;
        var lead = it.initials
          ? el('span', { class: 'nx-avatar w-8 h-8 text-[11px]', text: it.initials })
          : el('span', { class: 'w-8 h-8 rounded-lg bg-slate-100 text-slate-600 flex items-center justify-center shrink-0' }, [icon(it.icon, '!text-[18px]')]);
        var row = el('div', { class: 'nx-palette-item', role: 'option', id: 'nx-opt-' + idx, 'aria-selected': idx === paletteIndex ? 'true' : 'false' }, [
          lead,
          el('span', { class: 'min-w-0' }, [
            el('span', { class: 'block truncate font-medium', text: it.label }),
            it.sub ? el('span', { class: 'block truncate text-xs text-slate-500', text: it.sub }) : null
          ]),
          it.meta ? el('span', { class: 'nx-meta ' + (it.warn ? '!text-red-600 font-medium' : ''), text: it.meta }) : (it.hint ? el('span', { class: 'nx-meta', text: it.hint }) : null)
        ]);
        row.addEventListener('mousemove', function () { if (paletteIndex !== idx) { paletteIndex = idx; highlight(); } });
        row.addEventListener('click', function (e) { runPaletteItem(it, e.ctrlKey || e.metaKey); });
        paletteList.appendChild(row);
        paletteItems.push(it);
      });
    });
    if (!paletteItems.length && !(q.length >= 2 && !remote)) paletteList.appendChild(el('div', { class: 'nx-empty', text: 'Nothing matches that. Try a patient name or MRN.' }));
    if (paletteIndex >= paletteItems.length) paletteIndex = 0;
    highlight();

    if (!remote && q.length >= 2) {
      clearTimeout(searchTimer);
      var seq = ++searchSeq;
      searchTimer = setTimeout(function () {
        fetch('actions/quick_search.php?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
          .then(function (r) { return r.ok ? r.json() : { patients: [], appointments: [] }; })
          .catch(function () { return { patients: [], appointments: [] }; })
          .then(function (data) {
            if (seq !== searchSeq || palette.hidden) return;
            renderPalette(paletteInput.value, { patients: data.patients || [], appointments: data.appointments || [] });
          });
      }, 160);
    }
  }
  function highlight() {
    $all('.nx-palette-item', paletteList).forEach(function (r, i) { r.setAttribute('aria-selected', i === paletteIndex ? 'true' : 'false'); });
    var cur = document.getElementById('nx-opt-' + paletteIndex);
    if (cur) { cur.scrollIntoView({ block: 'nearest' }); paletteInput.setAttribute('aria-activedescendant', cur.id); }
  }
  function movePalette(d) {
    if (!paletteItems.length) return;
    paletteIndex = (paletteIndex + d + paletteItems.length) % paletteItems.length;
    highlight();
  }
  function runPaletteItem(it, newTab) {
    if (!it) return;
    if (it.run) { NX.closePalette(); it.run(); return; }
    if (it.url) { if (newTab) window.open(it.url, '_blank'); else window.location.href = it.url; }
  }
  NX.openPalette = function (initial) {
    if (!palette) buildPalette();
    palette.hidden = false;
    document.body.style.overflow = 'hidden';
    paletteInput.value = initial || '';
    paletteIndex = 0;
    renderPalette(paletteInput.value);
    setTimeout(function () { paletteInput.focus(); }, 10);
  };
  NX.closePalette = function () {
    if (!palette || palette.hidden) return;
    palette.hidden = true;
    document.body.style.overflow = '';
  };

  /* ------------------------------------------------------- Shortcut help */
  var helpDialog;
  var shortcuts = [
    ['Search patients and pages', [isMac ? '⌘' : 'Ctrl', 'K']],
    ['Search (alternative)', ['/']],
    ['Go to dashboard', ['G', 'D']],
    ['Go to patients', ['G', 'P']],
    ['Go to appointments', ['G', 'A']],
    ['Go to clinical encounter', ['G', 'E']],
    ['Go to billing', ['G', 'B']],
    ['Go to inventory', ['G', 'I']],
    ['Go to settings', ['G', 'S']],
    ['Go to the user guide', ['G', 'U']],
    ['Register a new patient', ['N']],
    ['Switch light / dark theme', ['Shift', 'D']],
    ['Collapse or expand sidebar', ['[']],
    ['Close a dialog or panel', ['Esc']],
    ['Show this list', ['?']]
  ];
  NX.showHelp = function () {
    if (!window.HTMLDialogElement) return;
    if (!helpDialog) {
      helpDialog = el('dialog', { class: 'nx-dialog !max-w-[460px]', 'aria-labelledby': 'nx-help-title' });
      var rows = shortcuts.map(function (s) {
        return el('div', { class: 'flex items-center justify-between py-2 border-b border-slate-100 last:border-0' }, [
          el('span', { class: 'text-sm text-slate-700', text: s[0] }),
          el('span', { class: 'flex gap-1' }, s[1].map(function (k) { return el('kbd', { text: k }); }))
        ]);
      });
      var close = el('button', { type: 'button', class: 'nx-icon-btn', 'aria-label': 'Close' }, [icon('close')]);
      helpDialog.appendChild(el('div', { class: 'p-6' }, [
        el('div', { class: 'flex items-start justify-between mb-3' }, [
          el('div', {}, [
            el('h2', { id: 'nx-help-title', class: 'text-base font-semibold text-slate-900', text: 'Keyboard shortcuts' }),
            el('p', { class: 'text-xs text-slate-500 mt-0.5', text: 'Shortcuts work anywhere except while typing in a field.' })
          ]), close
        ])
      ].concat(rows).concat([
        el('a', { href: 'user_guide.php', class: 'mt-4 inline-flex items-center gap-2 text-sm font-semibold text-blue-700 hover:underline' }, [icon('menu_book'), document.createTextNode('Open the full user guide')])
      ])));
      close.addEventListener('click', function () { helpDialog.close(); });
      helpDialog.addEventListener('click', function (e) { if (e.target === helpDialog) helpDialog.close(); });
      document.body.appendChild(helpDialog);
    }
    helpDialog.showModal();
  };

  /* ---------------------------------------------------- Keyboard routing */
  var gPending = 0;
  var goMap = { d: 'index.php', p: 'patients.php', a: 'appointment.php', e: 'clinical_visit.php', b: 'billing.php', i: 'inventory.php', s: 'settings.php', u: 'user_guide.php' };
  function typing(t) {
    return t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
  }
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'k' || e.key === 'K')) {
      e.preventDefault();
      if (palette && !palette.hidden) NX.closePalette(); else NX.openPalette();
      return;
    }
    if (e.key === 'Escape') {
      if (palette && !palette.hidden) { NX.closePalette(); return; }
      closeMenus();
      var open = visibleModals();
      if (open.length) { NX.closeModal(open[open.length - 1]); return; }
      var drawer = $('#mobileSidebar');
      if (drawer && drawer.classList.contains('translate-x-0') && window.toggleMobileSidebar) window.toggleMobileSidebar();
      return;
    }
    if (typing(e.target) || e.ctrlKey || e.metaKey || e.altKey) return;
    if (document.querySelector('dialog[open]')) return;
    var k = e.key;
    if (gPending && Date.now() - gPending < 1200 && goMap[k.toLowerCase()]) { e.preventDefault(); gPending = 0; location.href = goMap[k.toLowerCase()]; return; }
    gPending = 0;
    if (k === '/') { e.preventDefault(); NX.openPalette(); }
    else if (k === '?') { e.preventDefault(); NX.showHelp(); }
    else if (k === 'g' || k === 'G') { gPending = Date.now(); }
    else if (k === 'n' || k === 'N') { if (!e.shiftKey) location.href = 'register_patient.php'; }
    else if (k === 'D' && e.shiftKey) { NX.toggleTheme(); }
    else if (k === '[') { NX.toggleSidebar(); }
  });

  /* ------------------------------------------------- Live table filtering */
  // <input data-nx-filter="#tableId"> filters that table's body rows as you type.
  function bindTableFilters() {
    $all('input[data-nx-filter]').forEach(function (input) {
      var table = $(input.getAttribute('data-nx-filter'));
      if (!table) return;
      var counter = input.getAttribute('data-nx-filter-count') ? $(input.getAttribute('data-nx-filter-count')) : null;
      input.addEventListener('input', function () {
        var q = input.value.trim().toLowerCase(), shown = 0;
        $all('tbody tr', table).forEach(function (tr) {
          if (tr.hasAttribute('data-nx-empty-row')) return;
          var hit = !q || tr.textContent.toLowerCase().indexOf(q) !== -1;
          tr.style.display = hit ? '' : 'none';
          if (hit) shown++;
        });
        if (counter) counter.textContent = String(shown);
      });
    });
  }

  // <table data-nx-sortable> — click a header to sort the rows on this page.
  function bindSortableTables() {
    $all('table[data-nx-sortable]').forEach(function (table) {
      $all('thead th', table).forEach(function (th, col) {
        if (th.hasAttribute('data-nx-nosort') || !th.textContent.trim()) return;
        th.setAttribute('data-nx-sort', '');
        th.setAttribute('tabindex', '0');
        function sort() {
          var dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
          $all('thead th', table).forEach(function (h) { h.removeAttribute('aria-sort'); });
          th.setAttribute('aria-sort', dir);
          var body = table.tBodies[0];
          var rows = $all('tr', body).filter(function (r) { return !r.hasAttribute('data-nx-empty-row'); });
          rows.sort(function (a, b) {
            var ca = a.cells[col], cb = b.cells[col];
            var va = ca ? (ca.getAttribute('data-sort') || ca.textContent.trim()) : '';
            var vb = cb ? (cb.getAttribute('data-sort') || cb.textContent.trim()) : '';
            var na = parseFloat(va.replace(/[^0-9.\-]/g, '')), nb = parseFloat(vb.replace(/[^0-9.\-]/g, ''));
            var r = (!isNaN(na) && !isNaN(nb) && /^[^a-z]*$/i.test(va + vb)) ? na - nb : va.localeCompare(vb, undefined, { numeric: true, sensitivity: 'base' });
            return dir === 'ascending' ? r : -r;
          });
          rows.forEach(function (r) { body.appendChild(r); });
        }
        th.addEventListener('click', sort);
        th.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); sort(); } });
      });
    });
  }

  /* ---------------------------------------------- Password rule checker */
  function bindPasswordForm() {
    var form = $('[data-nx-password-form]');
    if (!form) return;
    var pw = form.querySelector('[name=new_password]'), cf = form.querySelector('[name=confirm_password]');
    var rules = { len: function (v) { return v.length >= 8; }, upper: function (v) { return /[A-Z]/.test(v); }, digit: function (v) { return /\d/.test(v); } };
    function check() {
      Object.keys(rules).forEach(function (r) {
        var li = form.querySelector('[data-rule="' + r + '"]');
        var ok = rules[r](pw.value);
        if (li) { li.classList.toggle('text-emerald-700', ok); li.firstElementChild.className = 'nx-dot ' + (ok ? 'bg-emerald-500' : 'bg-slate-300'); }
      });
      var mm = form.querySelector('[data-nx-pw-mismatch]');
      var mismatch = cf.value && cf.value !== pw.value;
      if (mm) mm.classList.toggle('hidden', !mismatch);
      cf.setCustomValidity(mismatch ? "Passwords don't match" : '');
    }
    pw.addEventListener('input', check);
    cf.addEventListener('input', check);
  }

  // Broken patient/doctor photos: hide the broken-image glyph and alt text
  document.addEventListener('error', function (e) {
    var t = e.target;
    if (t && t.tagName === 'IMG' && !t.classList.contains('nx-img-failed')) t.classList.add('nx-img-failed');
  }, true);

  /* -------------------------------------------------------------- Boot */
  /* ------------------------------------------------ Accessibility fix-ups
   * Server-rendered markup is tidied here once, so every page benefits without editing each template:
   * icon names are not read aloud, labels are tied to their field, dialogs get dialog semantics and
   * keep keyboard focus inside while open. Re-run (cheaply) whenever the page adds nodes. */
  var a11yId = 0;
  function a11yUid(p) { a11yId += 1; return p + a11yId; }
  function a11yIcons(root) {
    $all('.material-symbols-outlined:not([aria-hidden])', root).forEach(function (i) { i.setAttribute('aria-hidden', 'true'); });
  }
  function a11yLabels(root) {
    $all('label:not([for])', root).forEach(function (l) {
      if (l.querySelector('input, select, textarea')) return;
      var p = l.parentElement; if (!p) return;
      var c = null, kids = p.querySelectorAll('input:not([type=hidden]), select, textarea');
      for (var k = 0; k < kids.length; k++) { if (!kids[k].closest('label') && !(kids[k].id && document.querySelector('label[for="' + kids[k].id + '"]'))) { c = kids[k]; break; } }
      if (!c) return;
      if (!c.id) c.id = a11yUid('nx-f');
      l.setAttribute('for', c.id);
    });
  }
  function a11yDialogs(root) {
    $all('[data-nx-modal], div[id*="odal"]', root).forEach(function (m) {
      if (!isOverlay(m) || m.getAttribute('role')) return;
      m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true');
      if (!m.getAttribute('aria-label') && !m.getAttribute('aria-labelledby')) {
        var h = m.querySelector('h1, h2, h3');
        if (h) { if (!h.id) h.id = a11yUid('nx-h'); m.setAttribute('aria-labelledby', h.id); }
      }
    });
  }
  function a11yFocusables(box) {
    return $all('a[href], button:not([disabled]), input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])', box)
      .filter(function (n) { return n.offsetParent !== null || n === document.activeElement; });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Tab') return;
    var open = visibleModals(); if (!open.length) return;
    var box = open[open.length - 1], f = a11yFocusables(box);
    if (!f.length) return;
    if (!box.contains(document.activeElement)) { e.preventDefault(); f[0].focus(); return; }
    var first = f[0], last = f[f.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  });
  // Dialogs that other scripts open by removing "hidden": move focus in, and hand it back on close
  function a11yWatchDialogs() {
    if (!window.MutationObserver) return;
    var seen = new WeakMap();
    new MutationObserver(function (list) {
      list.forEach(function (r) {
        var m = r.target;
        if (!isOverlay(m)) return;
        var open = !m.classList.contains('hidden');
        if (open && !seen.get(m)) {
          seen.set(m, document.activeElement || true);
          if (!m.dataset.nxReturnFocus) setTimeout(function () {
            if (m.contains(document.activeElement)) return;
            var f = m.querySelector('[autofocus], input:not([type=hidden]):not([disabled]), select, textarea, button');
            if (f) try { f.focus({ preventScroll: true }); } catch (e) {}
          }, 30);
        } else if (!open && seen.get(m)) {
          var back = seen.get(m); seen.delete(m);
          if (!m.dataset.nxReturnFocus && back && back.focus) try { back.focus({ preventScroll: true }); } catch (e) {}
        }
      });
    }).observe(document.body, { subtree: true, attributes: true, attributeFilter: ['class'] });
  }
  var a11yTimer = null;
  function a11yPass() { a11yIcons(); a11yLabels(); a11yDialogs(); }
  function a11yWatchDom() {
    if (!window.MutationObserver) return;
    new MutationObserver(function () { clearTimeout(a11yTimer); a11yTimer = setTimeout(a11yPass, 150); })
      .observe(document.body, { childList: true, subtree: true });
  }

  function boot() {
    a11yPass(); a11yWatchDialogs(); a11yWatchDom();
    // Long tab bars: bring the current tab into view
    var curTab = $('nav.overflow-x-auto [aria-current]');
    if (curTab && curTab.scrollIntoView) try { curTab.scrollIntoView({ inline: 'center', block: 'nearest' }); } catch (e) {}
    $all('img').forEach(function (img) { if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) img.classList.add('nx-img-failed'); });
    if (ctx.toast && ctx.toast.title) NX.toast(ctx.toast.title, ctx.toast.message, ctx.toast.type === 'error' ? 'error' : (ctx.toast.type || 'success'));

    $all('[data-nx-mod]').forEach(function (k) { k.textContent = isMac ? '⌘' : 'Ctrl'; });
    $all('[data-nx-palette-open]').forEach(function (b) { b.addEventListener('click', function () { NX.openPalette(); }); });
    $all('[data-nx-help-open]').forEach(function (b) { b.addEventListener('click', function () { NX.showHelp(); }); });
    $all('[data-nx-theme-toggle]').forEach(function (b) { b.addEventListener('click', NX.toggleTheme); });
    $all('[data-nx-sidebar-toggle]').forEach(function (b) { b.addEventListener('click', NX.toggleSidebar); });
    $all('[data-nx-notif-clear]').forEach(function (b) { b.addEventListener('click', function (e) { e.stopPropagation(); window.clearAllNotifications(); }); });
    applyThemeIcon();

    menus.push(bindMenu('nx-profile-btn', 'nx-profile-menu'));
    menus.push(bindMenu('notif-bell-btn', 'notif-dropdown', function () {
      // Opening the panel marks everything as read
      setTimeout(function () {
        var changed = false;
        notifs.forEach(function (n) { if (!n.read) { n.read = true; changed = true; } });
        if (changed) { saveNotifs(); var b = $('#notif-badge'); if (b) b.classList.add('hidden'); }
      }, 1200);
    }));
    renderNotifs();
    startStream();

    bindTableFilters();
    bindSortableTables();
    bindPasswordForm();
    watchTables();

    // Keep relative timestamps fresh
    setInterval(function () { $all('[data-nx-time]').forEach(function (n) { n.textContent = relTime(+n.getAttribute('data-nx-time') || n.getAttribute('data-nx-time')); }); }, 60000);

    // Follow the OS theme while the user hasn't picked one
    if (window.matchMedia && !store.get('nx-theme', null)) {
      window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function (e) {
        if (store.get('nx-theme', null)) return;
        document.documentElement.classList.toggle('dark', e.matches);
        applyThemeIcon();
      });
    }
  }

  /* ---- Phones: turn wide tables into one card per row ---------------------
   * Copies each column heading onto its cells (data-label) and tags the table
   * nx-stack; custom.css does the rest below 768px. Skipped for tables that
   * hold form controls (editable line items) or opt out with data-nx-stack="off".
   * Rows added later by scripts are picked up by the observer. */
  var stackTimer = null;
  function stackTables(root) {
    $all('table', root || document).forEach(function (t) {
      if (t.getAttribute('data-nx-stack') === 'off') return;
      var heads = $all('thead th', t).map(function (th) { return (th.textContent || '').replace(/\s+/g, ' ').trim(); });
      if (!heads.length || heads.length < 3) return;
      var bodies = $all('tbody', t);
      if (!bodies.length) return;
      if (t.querySelector('tbody input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=submit]):not([type=button]), tbody select, tbody textarea') && t.getAttribute('data-nx-stack') !== 'on') return;
      t.classList.add('nx-stack');
      bodies.forEach(function (tb) {
        $all('tr', tb).forEach(function (tr) {
          var i = 0;
          Array.prototype.forEach.call(tr.children, function (td) {
            if (td.tagName !== 'TD') return;
            if (!td.hasAttribute('data-label')) td.setAttribute('data-label', td.hasAttribute('colspan') ? '' : (heads[i] || ''));
            i += parseInt(td.getAttribute('colspan') || '1', 10);
          });
        });
      });
    });
  }
  function watchTables() {
    stackTables();
    if (!window.MutationObserver) return;
    new MutationObserver(function () {
      clearTimeout(stackTimer);
      stackTimer = setTimeout(stackTables, 60);
    }).observe(document.body, { childList: true, subtree: true });
  }
  NX.stackTables = stackTables;

  /* Clinical note templates: "Use template" on a visit. Boxes that are empty are filled at once;
   * a box that already holds different text is only replaced after the doctor agrees. */
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-note-template-apply]');
    if (!btn) return;
    var sel = document.getElementById('note_template_picker');
    var opt = sel && sel.options[sel.selectedIndex];
    if (!opt || !opt.value) { NX.toast('Choose a template', 'Pick one from the list first.', 'error'); return; }
    var boxes = [['subjective', 'soap_subjective', 'Subjective'], ['objective', 'soap_objective', 'Objective'], ['plan', 'soap_plan', 'Plan']];
    var empty = [], clash = [];
    boxes.forEach(function (b) {
      var field = document.getElementById(b[1]);
      var text = opt.getAttribute('data-' + b[0]) || '';
      if (!field || !text) return;
      if (field.value.trim() === '') empty.push([field, text]);
      else if (field.value.trim() !== text.trim()) clash.push([field, text, b[2]]);
    });
    function put(list) {
      list.forEach(function (x) { x[0].value = x[1]; x[0].dispatchEvent(new Event('input', { bubbles: true })); });
    }
    put(empty);
    var hint = document.getElementById('note_template_hint');
    var hints = opt.getAttribute('data-hints') || '';
    if (hint) { hint.textContent = hints ? 'Template hint: ' + hints : ''; hint.classList.toggle('hidden', !hints); }
    if (!clash.length) {
      if (empty.length) NX.toast('Template used', opt.textContent.trim() + ' filled the empty boxes.');
      return;
    }
    var names = clash.map(function (x) { return x[2]; }).join(', ');
    NX.confirm('You have already typed in: ' + names + '. Replace it with the template text?').then(function (yes) {
      if (yes) put(clash);
    });
  });

  // Copy buttons (data-nx-copy) and "fill another field from the chosen option" (data-nx-fill)
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-nx-copy]'); if (!b) return;
    var text = b.getAttribute('data-nx-copy') || '';
    function done() { NX.toast('Copied', text, 'success'); }
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () {});
    else { var t = el('textarea', { text: text }); document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (x) {} t.remove(); }
  });
  document.addEventListener('change', function (e) {
    var s = e.target; if (!s || !s.getAttribute || !s.getAttribute('data-nx-fill')) return;
    var o = s.options && s.options[s.selectedIndex], f = s.form && s.form.elements[s.getAttribute('data-nx-fill')];
    if (o && f && o.getAttribute('data-fill')) f.value = o.getAttribute('data-fill');
  });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
