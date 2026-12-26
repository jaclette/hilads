/* Hilads back office: the few behaviours every page shares. No framework, no build step. */
(function () {
  'use strict';
  var store = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  };

  // ── Theme: system by default, or the one picked with the toggle ──────
  function applyTheme(t) {
    if (t === 'light' || t === 'dark') document.documentElement.setAttribute('data-theme', t);
    else document.documentElement.removeAttribute('data-theme');
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-theme-toggle]');
    if (!b) return;
    var cur = store.get('admin_theme') || 'system';
    var next = cur === 'system' ? 'light' : cur === 'light' ? 'dark' : 'system';
    store.set('admin_theme', next);
    applyTheme(next);
    toast('Theme: ' + (next === 'system' ? 'same as this computer' : next));
  });

  // ── Toasts (flash messages are turned into toasts) ───────────────────
  function toastBox() {
    var box = document.querySelector('.toasts');
    if (!box) { box = document.createElement('div'); box.className = 'toasts'; box.setAttribute('role', 'status'); document.body.appendChild(box); }
    return box;
  }
  function toast(text, kind) {
    var t = document.createElement('div');
    t.className = 'toast' + (kind === 'error' ? ' error' : '');
    var span = document.createElement('span'); span.textContent = text; t.appendChild(span);
    var x = document.createElement('button'); x.type = 'button'; x.setAttribute('aria-label', 'Close'); x.textContent = '×';
    x.onclick = function () { t.remove(); }; t.appendChild(x);
    toastBox().appendChild(t);
    if (kind !== 'error') setTimeout(function () { t.remove(); }, 6000);
  }
  window.adminToast = toast;

  // ── Confirm dialog: <form data-confirm="Title" data-confirm-text="…" data-phrase="RESET"> ──
  // The typed phrase is also checked on the server; this only saves a round trip.
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f.matches || f.dataset.confirmed === '1') return;
    // The confirm can sit on the form, or on the button that submits it (row actions in a list form).
    var src = e.submitter && e.submitter.dataset && e.submitter.dataset.confirm ? e.submitter : f;
    if (!src.dataset || !src.dataset.confirm) return;
    e.preventDefault();
    var phrase = src.dataset.phrase || '';
    var d = document.createElement('dialog'); d.className = 'confirm';
    d.innerHTML = '<form method="dialog"><div class="dlg-body"><h2></h2><p></p>' +
      (phrase ? '<div class="field"><label>Type <span class="phrase"></span> to confirm</label><input autocomplete="off" spellcheck="false"></div>' : '') +
      '</div><div class="dlg-actions"><button class="btn" value="cancel">Cancel</button><button class="btn ' +
      (src.dataset.danger === '0' ? 'btn-primary' : 'btn-danger-solid') + '" value="ok"></button></div></form>';
    d.querySelector('h2').textContent = src.dataset.confirm;
    d.querySelector('p').textContent = src.dataset.confirmText || '';
    var ok = d.querySelector('button[value=ok]');
    ok.textContent = src.dataset.confirmButton || 'Confirm';
    if (phrase) {
      d.querySelector('.phrase').textContent = phrase;
      var inp = d.querySelector('input');
      ok.disabled = true;
      inp.addEventListener('input', function () { ok.disabled = inp.value.trim().toUpperCase() !== phrase.toUpperCase(); });
    }
    document.body.appendChild(d);
    d.addEventListener('close', function () {
      if (d.returnValue === 'ok') {
        if (phrase) {
          var h = f.querySelector('input[name=confirm_phrase]');
          if (!h) { h = document.createElement('input'); h.type = 'hidden'; h.name = 'confirm_phrase'; f.appendChild(h); }
          h.value = d.querySelector('input').value;
        }
        f.dataset.confirmed = '1';
        if (e.submitter && e.submitter.name) {
          var s = document.createElement('input'); s.type = 'hidden'; s.name = e.submitter.name; s.value = e.submitter.value; f.appendChild(s);
        }
        f.submit();
      }
      d.remove();
    });
    d.showModal();
    if (phrase) d.querySelector('input').focus();
  });

  // ── Phrase inputs on a page (Danger zone): enable the button only when it matches ──
  document.querySelectorAll('input[data-phrase-for]').forEach(function (inp) {
    var btn = document.getElementById(inp.dataset.phraseFor);
    if (!btn) return;
    var check = function () { btn.disabled = inp.value.trim().replace(/\s+/g, ' ').toUpperCase() !== inp.dataset.phrase.toUpperCase(); };
    inp.addEventListener('input', check); check();
  });

  // ── Sidebar: groups remember open/closed; mobile menu ────────────────
  document.querySelectorAll('details.navgroup[data-group]').forEach(function (g) {
    var k = 'admin_nav_' + g.dataset.group, v = store.get(k);
    if (v === 'closed' && !g.querySelector('[aria-current]')) g.removeAttribute('open');
    if (v === 'open') g.setAttribute('open', '');
    g.addEventListener('toggle', function () { store.set(k, g.open ? 'open' : 'closed'); });
  });
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-menu]')) { document.body.classList.toggle('nav-open'); return; }
    if (document.body.classList.contains('nav-open') && !e.target.closest('.sidebar')) document.body.classList.remove('nav-open');
  });

  // ── "/" focuses the search ───────────────────────────────────────────
  document.addEventListener('keydown', function (e) {
    if (e.key !== '/' || e.metaKey || e.ctrlKey) return;
    var t = e.target.tagName;
    if (t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || e.target.isContentEditable) return;
    var s = document.getElementById('admin-search');
    if (s) { e.preventDefault(); s.focus(); s.select(); }
  });

  // ── Filters that apply on change: <select data-autosubmit> ───────────
  document.addEventListener('change', function (e) {
    if (e.target.matches('[data-autosubmit]') && e.target.form) e.target.form.submit();
  });

  // ── Sortable tables: <table data-sortable> with <th data-sort> (client side, current page) ──
  document.querySelectorAll('table[data-sortable]').forEach(function (table) {
    table.querySelectorAll('th[data-sort]').forEach(function (th, idx) {
      th.addEventListener('click', function () {
        var col = Array.prototype.indexOf.call(th.parentNode.children, th);
        var dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
        table.querySelectorAll('th[aria-sort]').forEach(function (o) { o.removeAttribute('aria-sort'); });
        th.setAttribute('aria-sort', dir);
        var body = table.tBodies[0];
        var rows = Array.prototype.slice.call(body.rows);
        var num = th.dataset.sort === 'num';
        rows.sort(function (a, b) {
          var x = a.cells[col] ? (a.cells[col].dataset.v || a.cells[col].textContent.trim()) : '';
          var y = b.cells[col] ? (b.cells[col].dataset.v || b.cells[col].textContent.trim()) : '';
          var r = num ? (parseFloat(x.replace(/[^\d.-]/g, '')) || 0) - (parseFloat(y.replace(/[^\d.-]/g, '')) || 0) : x.localeCompare(y);
          return dir === 'ascending' ? r : -r;
        });
        rows.forEach(function (r) { body.appendChild(r); });
      });
    });
  });

  // ── Bulk selection: <table data-bulk> with .sel-all + .sel-row checkboxes, a .bulk bar ──
  document.querySelectorAll('[data-bulk]').forEach(function (scope) {
    var all = scope.querySelector('.sel-all'), bar = scope.querySelector('.bulk');
    var rows = function () { return scope.querySelectorAll('.sel-row'); };
    var sync = function () {
      var n = 0;
      rows().forEach(function (c) { var tr = c.closest('tr'); if (tr) tr.classList.toggle('sel', c.checked); if (c.checked) n++; });
      if (bar) { bar.hidden = n === 0; var c = bar.querySelector('.bulk-count'); if (c) c.textContent = n; }
      if (all) all.checked = n > 0 && n === rows().length;
    };
    if (all) all.addEventListener('change', function () { rows().forEach(function (c) { c.checked = all.checked; }); sync(); });
    scope.addEventListener('change', function (e) { if (e.target.classList.contains('sel-row')) sync(); });
    sync();
  });

  // ── Flash messages ───────────────────────────────────────────────────
  // Success messages become a toast; errors stay in the page where they are hard to miss.
  document.querySelectorAll('.flash-success').forEach(function (f) {
    toast(f.textContent.trim(), 'ok');
    f.remove();
  });
})();

/* Phone (owner, 2026-12-26): every Admin page at 360–430 px. Layout only, nothing a page shows or counts changes.
   On a phone: table rows become cards (3–4 fields, "More"), number tables scroll in their own box, filters fold
   behind one button with the active range, long explanations fold to two lines, the Send button stays above the
   keyboard, photos open full screen. Everywhere: Delete asks to confirm. A table opts out with data-keep-table
   (stays a table) or data-no-cards (left as it is); data-card-first="0,2,5" picks the fields shown first. */
(function () {
  'use strict';
  var phone = window.matchMedia('(max-width: 720px)');

  // ── Delete always asks (every width): a danger button, or a delete action, without its own confirm ──
  document.addEventListener('submit', function (e) {
    var f = e.target, b = e.submitter;
    if (!f || !f.matches || f.dataset.confirmed === '1' || (f.getAttribute('method') || '').toLowerCase() === 'dialog') return;
    var src = b && b.dataset && b.dataset.confirm ? b : f;
    if (src.dataset && src.dataset.confirm) return;
    var label = b ? (b.textContent || b.value || '').trim() : '';
    var del = /(^|\W)(delete|hard-delete|erase)(\W|$)/i;
    var isDel = (b && (b.classList.contains('btn-danger') || b.classList.contains('btn-danger-solid'))) ||
      del.test(label) || (b && del.test(b.value || '')) || del.test(f.getAttribute('action') || '');
    if (!isDel) return;
    (b || f).dataset.confirm = (label || 'Delete') + '?';
    (b || f).dataset.confirmText = (b || f).dataset.confirmText || 'Are you sure? This may not be undone.';
    (b || f).dataset.confirmButton = (b || f).dataset.confirmButton || (label || 'Delete');
  }, true);

  if (!phone.matches) return;
  var main = document.querySelector('.admin-main') || document.body;
  var txt = function (el) { return (el.textContent || '').replace(/\s+/g, ' ').trim(); };

  // ── Drawer: close on a link, my account in it; a short search placeholder ──
  var sb = document.querySelector('.sidebar');
  if (sb) sb.addEventListener('click', function (e) { if (e.target.closest('a')) document.body.classList.remove('nav-open'); });
  var s = document.getElementById('admin-search');
  if (s) s.placeholder = 'Search';

  // ── Tables ─────────────────────────────────────────────────────────
  var NUM = /^[\s\d.,:%+\-–—()/×x~<>≈·]*(k|m|h|d|min|s|ms|days?)?[\s\d.,:%+\-–—()/·]*$/i;
  function headers(table) {
    var row = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1] : null;
    if (!row) return null;
    var out = [];
    Array.prototype.forEach.call(row.cells, function (th) { var n = th.colSpan || 1; for (var i = 0; i < n; i++) out.push(txt(th)); });
    return out;
  }
  function scrollBox(el) {
    for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      var o = getComputedStyle(p).overflowX; if (o === 'auto' || o === 'scroll') return p;
    }
    return null;
  }
  function keep(table) {
    table.classList.add('rt-keep');
    var p = table.parentElement;
    if (!p.classList.contains('rt-scroll') && !(p.classList.contains('table-wrapper'))) {
      var w = document.createElement('div'); w.className = 'rt-scroll'; p.insertBefore(w, table); w.appendChild(table);
    }
  }
  // The card's title: the first text column (Player, Title, Question…), shown without its label.
  function firstText(tr, hs) {
    var col = 0;
    for (var k = 0; k < tr.cells.length; k++) {
      var td = tr.cells[k], i = col; col += td.colSpan || 1;
      if (td.classList.contains('rt-check') || td.classList.contains('rt-img') || td.classList.contains('rt-empty') || td.classList.contains('rt-act')) continue;
      return /^(#|id)$/i.test(hs[i] || '') ? -1 : i;
    }
    return -1;
  }
  function cards(table, hs) {
    table.classList.add('rt-cards');
    var first = (table.dataset.cardFirst || '').split(',').filter(function (x) { return x !== ''; }).map(Number);
    Array.prototype.forEach.call(table.tBodies, function (tb) {
      Array.prototype.forEach.call(tb.rows, function (tr) {
        var col = 0, shown = 0, extra = 0, cells = Array.prototype.slice.call(tr.cells);
        if (cells.length === 1 && (cells[0].colSpan || 1) > 1) { cells[0].classList.add('rt-full'); return; }
        cells.forEach(function (td) {
          var i = col; col += td.colSpan || 1;
          if ((td.colSpan || 1) >= hs.length && hs.length > 1) { td.classList.add('rt-full'); return; }
          var label = hs[i] || '';
          var hasCheck = td.querySelector('input[type=checkbox]') && txt(td) === '';
          var hasAct = !!td.querySelector('form, button, .btn, input[type=submit]') || td.classList.contains('td-actions');
          var hasImg = !!td.querySelector('img, video') && txt(td).length < 2;
          var empty = txt(td) === '' && !td.querySelector('img, video, input, svg, button, a');
          if (hasCheck) { td.classList.add('rt-check'); return; }
          if (empty) { td.classList.add('rt-empty'); return; }
          if (hasImg) { td.classList.add('rt-img'); return; }
          if (hasAct) { td.classList.add('rt-act'); return; }
          if (label) td.setAttribute('data-label', label);
          if (!td.querySelector(':scope > .rt-v')) { var v = document.createElement('div'); v.className = 'rt-v'; while (td.firstChild) v.appendChild(td.firstChild); td.appendChild(v); }
          var isFirst = first.length ? first.indexOf(i) >= 0 : shown < 4;
          if (isFirst) { if (shown === 0 && (!first.length || i === first[0]) && i === firstText(tr, hs)) { td.classList.add('rt-title'); td.removeAttribute('data-label'); } shown++; }
          else { td.classList.add('rt-extra'); extra++; }
        });
        if (extra > 0) {
          var mc = document.createElement('td'); mc.className = 'rt-morecell';
          var b = document.createElement('button'); b.type = 'button'; b.className = 'rt-more'; b.textContent = 'More (' + extra + ')';
          b.addEventListener('click', function () { var o = tr.classList.toggle('rt-open'); b.textContent = o ? 'Less' : 'More (' + extra + ')'; });
          mc.appendChild(b);
          var act = tr.querySelector('td.rt-act');
          tr.insertBefore(mc, act || null);
        }
      });
    });
  }
  main.querySelectorAll('table').forEach(function (t) {
    if (t.closest('.achart, dialog, .help-body, .rt-cards') || t.dataset.noCards !== undefined || t.classList.contains('mini')) return;
    var hs = headers(t);
    var box = t.getBoundingClientRect(), room = (scrollBox(t) || t.parentElement).clientWidth;
    var wide = t.scrollWidth > room + 2 || box.width > window.innerWidth;
    if (!hs || hs.length < 3) { if (wide) keep(t); return; }
    if (t.dataset.keepTable !== undefined) { keep(t); return; }
    // Mostly numbers (per-day and stats tables): it stays a table, in its own box, the first column fixed.
    var n = 0, all = 0;
    Array.prototype.forEach.call(t.tBodies, function (tb) { Array.prototype.forEach.call(tb.rows, function (tr) {
      Array.prototype.forEach.call(tr.cells, function (td, i) { if (i === 0) return; var x = txt(td); if (x === '') return; all++; if (NUM.test(x)) n++; });
    }); });
    if (all > 0 && n / all >= 0.6) { if (wide || hs.length > 3) keep(t); return; }
    if (!wide && hs.length <= 3) return;
    cards(t, hs);
  });

  // ── Filters: one "Filters" button showing the active range ───────────
  function fmtDate(v) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || ''); if (!m) return v; return +m[3] + ' ' + ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][+m[2] - 1]; }
  main.querySelectorAll('form').forEach(function (f) {
    if ((f.getAttribute('method') || 'get').toLowerCase() !== 'get' || f.closest('table, dialog, details.rt-filters, .help-body')) return;
    var ctrls = Array.prototype.filter.call(f.querySelectorAll('input, select'), function (i) { return i.type !== 'hidden' && i.type !== 'submit' && i.offsetParent !== null; });
    var links = f.querySelectorAll('a.btn');
    if (ctrls.length + links.length < 2) return;
    // Tabs stay outside, they scroll sideways.
    f.querySelectorAll(':scope nav.seg').forEach(function (nav) { f.parentNode.insertBefore(nav, f); });
    var parts = [], dates = Array.prototype.filter.call(ctrls, function (i) { return i.type === 'date' && i.value; });
    if (dates.length >= 2) parts.push(fmtDate(dates[0].value) + ' → ' + fmtDate(dates[1].value));
    else if (dates.length === 1) parts.push(fmtDate(dates[0].value));
    var on = f.querySelector('a.btn-primary, a[aria-current]');
    if (on && !dates.length) parts.push(txt(on));
    var more = 0;
    ctrls.forEach(function (i) {
      if (i.type === 'date') return;
      if (i.tagName === 'SELECT') { if (i.selectedIndex > 0) { more++; if (parts.length < 2) parts.push(txt(i.options[i.selectedIndex])); } }
      else if (i.type === 'checkbox' || i.type === 'radio') { /* defaults vary: not counted */ }
      else if (i.value) { more++; if (parts.length < 2) parts.push('“' + i.value + '”'); }
    });
    var d = document.createElement('details'); d.className = 'rt-filters';
    var sum = document.createElement('summary'); sum.innerHTML = '<span>Filters</span>';
    var sp = document.createElement('span'); sp.className = 'rt-fsum'; sp.textContent = parts.length ? '· ' + parts.join(' · ') : (more ? '· ' + more + ' on' : '');
    sum.appendChild(sp); d.appendChild(sum);
    f.parentNode.insertBefore(d, f); d.appendChild(f);
  });

  // ── Tabs: the current one scrolled into view ─────────────────────────
  main.querySelectorAll('nav.seg').forEach(function (nav) {
    var a = nav.querySelector('[aria-current]');
    if (a && nav.scrollWidth > nav.clientWidth) nav.scrollLeft = Math.max(0, a.offsetLeft - 24);
  });

  // ── Long explanations under titles: two lines, then "more" ───────────
  main.querySelectorAll('.page-head .sub, .card-head > .hint, .card-head > p, h2 + p.hint, h3 + p.hint, h4 + p.hint, h2 + .hint, .page-head + p.hint, p.hint, div.hint').forEach(function (p) {
    if (p.closest('table, form, .achart, .ac-wrap, .rt-clamp, details:not([open])') || p.querySelector('input, select, button, .btn, table')) return;
    var lh = parseFloat(getComputedStyle(p).lineHeight) || 20;
    // Under a title: past two lines. Any other note: past four lines (shorter ones read fine on a phone).
    var under = p.matches('.page-head .sub, .card-head > *, h2 + *, h3 + *, h4 + *, .page-head + *');
    if (p.scrollHeight <= lh * (under ? 2.6 : 4.6)) return;
    p.classList.add('rt-clamp');
    var b = document.createElement('button'); b.type = 'button'; b.className = 'rt-more-text'; b.textContent = 'more';
    b.addEventListener('click', function () { var c = p.classList.toggle('rt-clamp'); b.textContent = c ? 'more' : 'less'; });
    p.insertAdjacentElement('afterend', b);
  });

  // ── Forms: the Send button above the keyboard ────────────────────────
  main.querySelectorAll('form').forEach(function (f) {
    if ((f.getAttribute('method') || '').toLowerCase() !== 'post' || f.closest('table')) return;
    if (!f.querySelector('textarea') && f.querySelectorAll('input:not([type=hidden]), select').length < 3) return;
    if (f.getBoundingClientRect().height < window.innerHeight * 0.6) return;
    var subs = f.querySelectorAll('button[type=submit], button:not([type]), input[type=submit]');
    if (!subs.length) return;
    var last = subs[subs.length - 1], box = last.closest('.form-actions, .savebar') || last.parentElement;
    if (box === f || box.querySelector('textarea, input:not([type=hidden]):not([type=submit]), select')) box = last;
    box.classList.add('rt-sticky');
  });
  if (window.visualViewport) {
    var kb = function () { var v = window.visualViewport; document.documentElement.style.setProperty('--kb', Math.max(0, window.innerHeight - v.height - v.offsetTop) + 'px'); };
    window.visualViewport.addEventListener('resize', kb); window.visualViewport.addEventListener('scroll', kb);
  }

  // ── Photos open full screen on tap ───────────────────────────────────
  var IMG = /\.(jpe?g|png|webp|gif|heic)(\?|$)|\/photo-file|r2\.dev|\/uploads\//i;
  main.addEventListener('click', function (e) {
    var img = e.target.closest && e.target.closest('img');
    if (!img || img.closest('.achart, .rt-lightbox, label, button') || img.classList.contains('ico') || img.width > 220 || img.width < 24) return;
    var a = img.closest('a');
    var full = img.dataset.full || (a && IMG.test(a.getAttribute('href') || '') ? a.href : '') || img.currentSrc || img.src;
    if (!full) return;
    e.preventDefault(); e.stopPropagation();
    var lb = document.createElement('div'); lb.className = 'rt-lightbox'; lb.setAttribute('role', 'dialog'); lb.setAttribute('aria-label', 'Photo');
    var big = document.createElement('img'); big.src = full; big.alt = img.alt || '';
    big.onerror = function () { if (big.src !== img.src) big.src = img.src; };
    var bar = document.createElement('div'); bar.className = 'rt-lb-bar';
    if (a && !IMG.test(a.getAttribute('href') || '')) { var o = document.createElement('a'); o.href = a.href; o.textContent = 'Open'; if (a.target) o.target = a.target; bar.appendChild(o); }
    var x = document.createElement('button'); x.type = 'button'; x.textContent = 'Close'; bar.appendChild(x);
    lb.appendChild(big); lb.appendChild(bar);
    lb.addEventListener('click', function (ev) { if (!ev.target.closest('a')) lb.remove(); });
    document.body.appendChild(lb);
  }, true);
})();
