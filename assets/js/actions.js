/*!
 * Medix — page actions (data-on-click, data-on-change, ...).
 *
 * The Content-Security-Policy no longer allows inline event handlers, so buttons carry
 * data-on-click="openModal('x')" and this file runs them. It does NOT use eval: each action is
 * parsed here and may only call the functions listed below plus a few safe DOM methods, so
 * markup that someone manages to inject cannot call anything else.
 * Add a new page function to ACTIONS (tests/ActionAllowlistTest.php fails until you do).
 */
(function () {
  'use strict';

  var ACTIONS = {
    addConsentField: 1,
    addCustomField: 1,
    addCustomLabRow: 1,
    addFinalizeRow: 1,
    addInvoiceRow: 1,
    addPastInvoiceRow: 1,
    addProviderRow: 1,
    autoFillPatient: 1,
    calculateInvoiceOwed: 1,
    clearDeveloperErrorLogs: 1,
    closeAddRxModal: 1,
    closeChangePasswordModal: 1,
    closeEditRxModal: 1,
    closeModal: 1,
    closePastVisitModal: 1,
    closeTenantModal: 1,
    closeUserModal: 1,
    closeWebhookModal: 1,
    deleteWebhookSubscription: 1,
    encCopyKey: 1,
    encGenerateKey: 1,
    encLoad: 1,
    encRun: 1,
    fetchDeveloperErrorLogs: 1,
    fetchRedisDiagnostics: 1,
    filterUserRole: 1,
    flushRedisCache: 1,
    generateApiKeyPrompt: 1,
    initializeGitRepo: 1,
    nxAlertAudience: 1,
    nxDismissDevAlert: 1,
    nxToggleInsuranceOther: 1,
    onFinalizeInsuranceChange: 1,
    onFinalizeInventorySelect: 1,
    onInventoryItemSelect: 1,
    onPastInventorySelect: 1,
    openAddRxModal: 1,
    openChangePasswordModal: 1,
    openConsentForm: 1,
    openCreateInvoiceForVisit: 1,
    openDetailedRestockModal: 1,
    openDocumentViewer: 1,
    openEditLabModal: 1,
    openEditModal: 1,
    openEditRxModal: 1,
    openLocationModal: 1,
    openModal: 1,
    openPastVisitModal: 1,
    openTenantModal: 1,
    openUserModal: 1,
    openWebhookModal: 1,
    recalculateBillingInvoiceTotals: 1,
    recalculateFinalizeInvoiceTotals: 1,
    recalculatePastInvoiceTotals: 1,
    refreshGitStatus: 1,
    removeProviderRow: 1,
    renderConsentPreview: 1,
    revokeApiKey: 1,
    saveGitSettings: 1,
    searchUsers: 1,
    submitWebhookForm: 1,
    switchDevTab: 1,
    switchGitSubTab: 1,
    testDrive: 1,
    testRedisPing: 1,
    testWebhookEndpoint: 1,
    toggleDrive: 1,
    toggleFinalizeInvoiceFields: 1,
    toggleMobileSidebar: 1,
    toggleProviderDetails: 1,
    toggleRedisConfig: 1,
    triggerGitPull: 1,
    triggerStartRedisDaemon: 1,
    viewCardDetails: 1
  };
  // Members that may be read or called on this / event / a looked-up element / classList.
  var MEMBERS = { form: 1, submit: 1, closest: 1, remove: 1, close: 1, showModal: 1, parentElement: 1,
                  classList: 1, add: 1, toggle: 1, value: 1, target: 1, stopPropagation: 1, preventDefault: 1 };
  var NX_MEMBERS = { openModal: 1, closeModal: 1 };

  function Parser(src, el, ev) { this.s = src; this.i = 0; this.el = el; this.ev = ev; }
  var P = Parser.prototype;

  P.ws = function () { while (this.i < this.s.length && /\s/.test(this.s[this.i])) this.i++; };
  P.fail = function (m) { throw new Error(m + ' at ' + this.i + ' in: ' + this.s); };
  P.expect = function (c) { this.ws(); if (this.s[this.i] !== c) this.fail('expected ' + c); this.i++; };

  P.program = function () {
    var prevent = false;
    for (;;) {
      this.ws();
      if (this.i >= this.s.length) break;
      var isReturn = /^return\b/.test(this.s.slice(this.i));
      if (isReturn) this.i += 6;
      var v = this.expr();
      if (isReturn && v === false) prevent = true;
      this.ws();
      if (this.s[this.i] === ';') this.i++;
      else if (this.i < this.s.length) this.fail('unexpected text');
    }
    return prevent;
  };

  P.expr = function () {
    this.ws();
    if (this.s[this.i] === '!') { this.i++; return !this.expr(); }
    return this.chain();
  };

  P.string = function () {
    var q = this.s[this.i++], out = '';
    while (this.i < this.s.length && this.s[this.i] !== q) {
      var c = this.s[this.i++];
      if (c === '\\') {
        var n = this.s[this.i++];
        out += n === 'n' ? '\n' : n === 't' ? '\t' : n === 'u' ? String.fromCharCode(parseInt(this.s.substr(this.i, 4), 16)) : n;
        if (n === 'u') this.i += 4;
      } else out += c;
    }
    if (this.s[this.i] !== q) this.fail('unterminated string');
    this.i++;
    return out;
  };

  P.json = function () {
    var start = this.i, depth = 0, inStr = false, q = '';
    for (; this.i < this.s.length; this.i++) {
      var c = this.s[this.i];
      if (inStr) { if (c === '\\') this.i++; else if (c === q) inStr = false; continue; }
      if (c === '"') { inStr = true; q = c; }
      else if (c === '{' || c === '[') depth++;
      else if (c === '}' || c === ']') { depth--; if (depth === 0) { this.i++; break; } }
    }
    return JSON.parse(this.s.slice(start, this.i));
  };

  P.args = function () {
    var out = [];
    for (;;) {
      this.ws();
      if (this.s[this.i] === ')') { this.i++; return out; }
      out.push(this.expr());
      this.ws();
      if (this.s[this.i] === ',') this.i++;
    }
  };

  P.chain = function () {
    this.ws();
    var c = this.s[this.i], cur, self, root;
    if (c === "'" || c === '"') return this.string();
    if (c === '{' || c === '[') return this.json();
    if (/[0-9-]/.test(c)) {
      var m = /^-?\d+(\.\d+)?/.exec(this.s.slice(this.i));
      if (!m) this.fail('bad number');
      this.i += m[0].length;
      return parseFloat(m[0]);
    }
    var id = /^[A-Za-z_$][\w$]*/.exec(this.s.slice(this.i));
    if (!id) this.fail('unexpected character');
    this.i += id[0].length;
    var name = id[0];
    if (name === 'true') return true;
    if (name === 'false') return false;
    if (name === 'null') return null;
    if (name === 'undefined') return undefined;
    if (name === 'this') { cur = this.el; root = 'el'; }
    else if (name === 'event') { cur = this.ev; root = 'el'; }
    else if (name === 'document') { cur = document; root = 'document'; }
    else if (name === 'window') { cur = window; root = 'window'; }
    else if (name === 'NX') { cur = window.NX; root = 'NX'; }
    else if (name === 'confirm') { cur = window.confirm; self = window; root = 'call'; }
    else if (ACTIONS[name] === 1 && typeof window[name] === 'function') { cur = window[name]; self = window; root = 'call'; }
    else this.fail('not an allowed action: ' + name);

    for (;;) {
      this.ws();
      var ch = this.s[this.i];
      if (ch === '.') {
        this.i++;
        var mm = /^[A-Za-z_$][\w$]*/.exec(this.s.slice(this.i));
        if (!mm) this.fail('bad member');
        this.i += mm[0].length;
        var key = mm[0];
        var ok = (root === 'document' && key === 'getElementById' && cur === document) ||
                 (root === 'window' && key === 'print' && cur === window) ||
                 (root === 'NX' && NX_MEMBERS[key] === 1 && cur === window.NX) ||
                 (root === 'el' && MEMBERS[key] === 1) ||
                 (root === 'result' && MEMBERS[key] === 1);
        if (!ok) this.fail('member not allowed: ' + key);
        self = cur; cur = cur[key];
        if (root === 'document' || root === 'window' || root === 'NX') root = (typeof cur === 'function') ? root : 'result';
      } else if (ch === '(') {
        this.i++;
        if (typeof cur !== 'function') this.fail('not a function');
        var a = this.args();
        cur = cur.apply(self, a);
        self = undefined;
        if (root === 'document' || root === 'window' || root === 'NX' || root === 'call') root = 'result';
      } else return cur;
    }
  };

  function run(src, el, ev) {
    try {
      if (new Parser(src, el, ev).program()) ev.preventDefault();
    } catch (err) {
      if (window.console) console.error('Action blocked or invalid:', err.message);
    }
  }

  function handle(ev) {
    var attr = 'data-on-' + ev.type;
    var node = ev.target && ev.target.nodeType === 1 ? ev.target : (ev.target && ev.target.parentElement);
    if (ev.type === 'error') {                       // load errors do not bubble: target only
      if (node && node.hasAttribute && node.hasAttribute(attr)) run(node.getAttribute(attr), node, ev);
      return;
    }
    while (node && node !== document) {
      if (node.hasAttribute && node.hasAttribute(attr)) {
        run(node.getAttribute(attr), node, ev);
        if (ev.cancelBubble) break;
      }
      node = node.parentElement;
    }
  }

  // ---- data-css: per-element styles ------------------------------------------------------------
  // The policy refuses style="" attributes, so templates write data-css="width: 40%; color: #333"
  // and the values are applied here through the style API (allowed). Anything that could fetch
  // from another place (url(), @import, expression) is ignored.
  var BAD_CSS = /url\s*\(|expression|@import|javascript:|behaviou?r/i;
  function applyCss(el) {
    var src = el.getAttribute('data-css');
    if (!src || BAD_CSS.test(src)) return;
    src.split(';').forEach(function (decl) {
      var k = decl.indexOf(':');
      if (k < 1) return;
      var prop = decl.slice(0, k).trim().toLowerCase(), val = decl.slice(k + 1).trim(), pri = '';
      if (!/^(--)?[a-z][a-z0-9-]*$/.test(prop) || !val) return;
      if (/!\s*important$/i.test(val)) { val = val.replace(/!\s*important$/i, '').trim(); pri = 'important'; }
      el.style.setProperty(prop, val, pri);
    });
  }
  function applyCssTree(root) {
    if (root.nodeType !== 1) return;
    if (root.hasAttribute('data-css')) applyCss(root);
    var list = root.querySelectorAll('[data-css]');
    for (var i = 0; i < list.length; i++) applyCss(list[i]);
  }
  applyCssTree(document.documentElement);
  document.addEventListener('DOMContentLoaded', function () { applyCssTree(document.documentElement); });
  new MutationObserver(function (muts) {
    muts.forEach(function (m) {
      for (var i = 0; i < m.addedNodes.length; i++) applyCssTree(m.addedNodes[i]);
      if (m.type === 'attributes') applyCss(m.target);
    });
  }).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-css'] });

  // <select data-nx-goto> (page-size pickers): choosing an option opens its value. Only addresses on
  // this site are followed, so markup that someone manages to inject cannot send a person elsewhere.
  document.addEventListener('change', function (ev) {
    var el = ev.target;
    if (!el || !el.hasAttribute || !el.hasAttribute('data-nx-goto') || !el.value) return;
    try {
      var u = new URL(el.value, window.location.href);
      if (u.origin === window.location.origin) window.location.assign(u.href);
    } catch (e) { /* ignore a malformed address */ }
  }, false);

  // <button data-nx-pdf="address"> opens that PDF in the page's preview window (includes/pdf_preview.php).
  // Only addresses on this site are shown, and the window shows them inside a frame of this site.
  (function () {
    function modal() { return document.getElementById('nx-pdf-modal'); }
    function close() {
      var m = modal(); if (!m) return;
      m.hidden = true;
      var f = document.getElementById('nx-pdf-frame'); if (f) f.src = 'about:blank';
    }
    document.addEventListener('click', function (ev) {
      var t = ev.target && ev.target.closest ? ev.target.closest('[data-nx-pdf],[data-nx-pdf-close]') : null;
      if (!t) return;
      if (t.hasAttribute('data-nx-pdf-close')) { if (t === ev.target || t.tagName === 'BUTTON' || t.closest('button')) close(); return; }
      var m = modal(); if (!m) return;
      ev.preventDefault();
      try {
        var u = new URL(t.getAttribute('data-nx-pdf'), window.location.href);
        if (u.origin !== window.location.origin) return;
        var d = new URL(u.href); d.searchParams.set('download', '1');
        document.getElementById('nx-pdf-frame').src = u.href;
        document.getElementById('nx-pdf-download').href = d.href;
        document.getElementById('nx-pdf-title').textContent = t.getAttribute('data-nx-pdf-title') || 'Document preview';
        m.hidden = false;
        var c = m.querySelector('button[data-nx-pdf-close]'); if (c) c.focus();
      } catch (e) { /* ignore a malformed address */ }
    }, false);
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { var m = modal(); if (m && !m.hidden) close(); } }, false);
  })();


  // Row action menus (<details class="nx-rowmenu">): the list sits in a scrolling box, so the open menu is
  // placed on the screen next to its button; it closes on another click, Escape or scrolling.
  (function () {
    function closeAll(except) {
      var o = document.querySelectorAll('details.nx-rowmenu[open]');
      for (var i = 0; i < o.length; i++) if (o[i] !== except) o[i].removeAttribute('open');
    }
    document.addEventListener('toggle', function (ev) {
      var d = ev.target;
      if (!d || !d.classList || !d.classList.contains('nx-rowmenu') || !d.open) return;
      closeAll(d);
      var b = d.querySelector('summary').getBoundingClientRect(), p = d.querySelector('.nx-rowmenu-panel');
      var h = p.offsetHeight, w = p.offsetWidth;
      var top = b.bottom + 4; if (top + h > window.innerHeight - 8) top = Math.max(8, b.top - h - 4);
      var left = Math.min(Math.max(8, b.right - w), window.innerWidth - w - 8);
      p.style.top = top + 'px'; p.style.left = left + 'px';
      var first = p.querySelector('a,button'); if (first) first.focus();
    }, true);
    document.addEventListener('click', function (ev) {
      var inside = ev.target && ev.target.closest ? ev.target.closest('details.nx-rowmenu') : null;
      if (!inside || ev.target.closest('.nx-rowmenu-panel a, .nx-rowmenu-panel button')) closeAll(null);
    }, false);
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closeAll(null); }, false);
    window.addEventListener('scroll', function () { closeAll(null); }, true);
  })();

  // <button data-nx-email-kind="invoice|receipt"> opens the "send by email" window (billing list).
  (function () {
    var ACTION = { invoice: 'actions/send_invoice_email.php', receipt: 'actions/send_receipt_email.php' };
    document.addEventListener('click', function (ev) {
      var dlg = document.getElementById('nx-email-dlg'); if (!dlg) return;
      var t = ev.target && ev.target.closest ? ev.target.closest('[data-nx-email-kind],[data-nx-email-close]') : null;
      if (!t) return;
      if (t.hasAttribute('data-nx-email-close')) { dlg.close(); return; }
      var kind = t.getAttribute('data-nx-email-kind');
      if (!ACTION[kind]) return;
      var f = document.getElementById('nx-email-form');
      f.setAttribute('action', ACTION[kind]);
      f.elements['invoice_id'].value = t.getAttribute('data-nx-email-invoice') || '';
      f.elements['email'].value = t.getAttribute('data-nx-email-to') || '';
      document.getElementById('nx-email-title').textContent = 'Email ' + (t.getAttribute('data-nx-email-label') || kind);
      if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
      f.elements['email'].focus();
    }, false);
  })();


  // Tab bars wider than the screen (.nx-tabs-scroll): open with the current tab in view and mark which
  // side still has tabs hidden, so the fade on that side tells people to scroll.
  (function () {
    function mark(bar) {
      var more = [];
      if (bar.scrollLeft > 4) more.push('start');
      if (bar.scrollLeft + bar.clientWidth < bar.scrollWidth - 4) more.push('end');
      if (more.length) bar.setAttribute('data-more', more.join(' ')); else bar.removeAttribute('data-more');
    }
    function init() {
      var bars = document.querySelectorAll('.nx-tabs-scroll');
      for (var i = 0; i < bars.length; i++) (function (bar) {
        var cur = bar.querySelector('[aria-current="page"]');
        if (cur && bar.scrollWidth > bar.clientWidth) {
          var cr = cur.getBoundingClientRect(), br = bar.getBoundingClientRect();
          bar.scrollLeft = Math.max(0, bar.scrollLeft + (cr.left - br.left) - (br.width - cr.width) / 2);
        }
        mark(bar);
        bar.addEventListener('scroll', function () { mark(bar); }, { passive: true });
        bar.addEventListener('focusin', function () { window.setTimeout(function () { mark(bar); }, 200); });
      })(bars[i]);
      window.addEventListener('resize', function () { for (var j = 0; j < bars.length; j++) mark(bars[j]); });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
  })();

  ['click', 'change', 'input', 'submit', 'keyup'].forEach(function (t) { document.addEventListener(t, handle, false); });
  document.addEventListener('error', handle, true);
})();

/* Phone tab menu (<details class="nx-tabmenu">): closes on Esc or a tap outside it. */
(function () {
  function closeAll(except) {
    document.querySelectorAll('details.nx-tabmenu[open]').forEach(function (d) { if (d !== except) d.removeAttribute('open'); });
  }
  document.addEventListener('click', function (e) {
    closeAll(e.target && e.target.closest ? e.target.closest('details.nx-tabmenu') : null);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var d = document.querySelector('details.nx-tabmenu[open]');
    if (!d) return;
    d.removeAttribute('open');
    var sm = d.querySelector('summary'); if (sm) sm.focus();
  });
})();
