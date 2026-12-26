// Admin charts, readable on hover (owner, 2026-12-25). Reads each .achart's data-chart (admin/_chart.php):
// - anywhere over a chart selects the nearest day: a vertical line, that day's points and bars highlighted;
// - a box next to the cursor: the full date, one line per series (colour, name, value; "8 of 20, 40%" for a rate),
//   the day's marks; the same day is highlighted on every chart of the page;
// - a click (or a tap) pins the box until a click elsewhere; a click on a mark (A, R, M) opens its details.
(function () {
  'use strict';
  var charts = [];
  var pinned = null;          // {chart, i, details}

  function fmtNum(v) {
    if (v === null || v === undefined) return '–';
    return Math.abs(v - Math.round(v)) < 1e-9 ? Math.round(v).toLocaleString('en') : (Math.round(v * 10) / 10).toLocaleString('en');
  }
  function fmt(v, unit, k) {
    if (v === null || v === undefined) return '–';
    if (unit === '%') {
      var p = Math.round(v * 100) + '%';
      return k ? fmtNum(k[0]) + ' of ' + fmtNum(k[1]) + ', ' + p : p;
    }
    return fmtNum(v) + (unit ? ' ' + unit : '') + (k ? ' (' + fmtNum(k[0]) + ' of ' + fmtNum(k[1]) + ')' : '');
  }
  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  var KIND = { app: 'App update', render: 'Render deploy', ad: 'Ad change' };

  function setup(el) {
    var d;
    try { d = JSON.parse(el.getAttribute('data-chart')); } catch (e) { return; }
    if (!d || !d.keys || !d.keys.length) return;
    var c = { el: el, d: d, svg: el.querySelector('svg'), tip: el.querySelector('.ac-tip'), cur: el.querySelector('.ac-cur'), i: -1 };
    c.byI = {};
    el.querySelectorAll('[data-i]').forEach(function (n) {
      var i = n.getAttribute('data-i');
      (c.byI[i] = c.byI[i] || []).push(n);
    });
    charts.push(c);
    fit(c);

    function indexAt(clientX) {
      var r = c.svg.getBoundingClientRect();
      var x = (clientX - r.left) * d.w / r.width;
      var best = 0, bd = Infinity;
      for (var i = 0; i < d.xs.length; i++) { var dd = Math.abs(d.xs[i] - x); if (dd < bd) { bd = dd; best = i; } }
      return best;
    }
    el.addEventListener('pointermove', function (ev) {
      if (pinned || ev.pointerType === 'touch') return;
      selectAll(d.keys[indexAt(ev.clientX)]);
      showTip(c, indexAt(ev.clientX), ev, false);
    });
    el.addEventListener('pointerleave', function () {
      if (!pinned) clearAll();
    });
    el.addEventListener('click', function (ev) {
      if (ev.target.closest && ev.target.closest('.ac-tip a')) return;     // a link in the box
      ev.stopPropagation();
      if (ev.target.closest && ev.target.closest('.ac-tip')) return;      // clicks inside the pinned box keep it
      var mark = ev.target.closest && ev.target.closest('.ac-mark');
      var i = mark ? +mark.getAttribute('data-i') : indexAt(ev.clientX);
      if (pinned && pinned.chart !== c) hideTip(pinned.chart);
      pinned = { chart: c, i: i, details: !!mark };
      selectAll(d.keys[i]);
      showTip(c, i, ev, true);
    });
  }

  // A phone (2026-12-26): the 900-wide drawing at 330 px would shrink its labels to 4 px. The chart gets a fixed
  // height, stretched to the width; texts and points are scaled back so labels read at 11 px and points stay round;
  // the dates are thinned so they never overlap; the value labels sit inside, above their line.
  function fit(c) {
    var svg = c.svg, vb = svg.viewBox && svg.viewBox.baseVal;
    if (!vb || !vb.width) return;
    var W = vb.width, H = vb.height;
    svg.style.height = ''; svg.removeAttribute('preserveAspectRatio');
    var rw = svg.getBoundingClientRect().width;
    var texts = svg.querySelectorAll('text'), dots = svg.querySelectorAll('circle');
    if (!c.orig) {
      c.orig = [];
      texts.forEach(function (t) { c.orig.push([t, t.getAttribute('x'), t.getAttribute('y'), t.getAttribute('text-anchor')]); });
    }
    c.orig.forEach(function (o) { var t = o[0]; t.setAttribute('x', o[1]); t.setAttribute('y', o[2]); if (o[3]) t.setAttribute('text-anchor', o[3]); t.removeAttribute('transform'); t.style.display = ''; });
    dots.forEach(function (d) { d.removeAttribute('transform'); });
    if (!rw || rw >= 560) { c.el.classList.remove('rt-fit'); return; }
    var th = Math.max(160, Math.min(220, Math.round(H * 0.85)));
    svg.setAttribute('preserveAspectRatio', 'none');
    svg.style.height = th + 'px';
    c.el.classList.add('rt-fit');
    var sx = rw / W, sy = th / H, f = 1.1;
    var dates = [];
    texts.forEach(function (t) {
      var x = +t.getAttribute('x'), y = +t.getAttribute('y'), fs = +(t.getAttribute('font-size') || 10);
      var k = (fs >= 10 ? f : 1);
      if (t.getAttribute('text-anchor') === 'end' && x < 80) { x = 2 / sx; t.setAttribute('x', x); t.setAttribute('text-anchor', 'start'); y = y - 5 / sy; t.setAttribute('y', y); }
      t.setAttribute('transform', 'translate(' + x + ' ' + y + ') scale(' + (k / sx) + ' ' + (k / sy) + ') translate(' + (-x) + ' ' + (-y) + ')');
      if (y >= H - 12) dates.push(t);
    });
    dates.sort(function (a, b) { return +a.getAttribute('x') - +b.getAttribute('x'); });
    var lastX = -1e9;
    dates.forEach(function (t, i) {
      var px = +t.getAttribute('x') * sx;
      var anchor = t.getAttribute('text-anchor');
      var left = anchor === 'end' ? px - 40 : anchor === 'middle' ? px - 20 : px;
      if (left - lastX < 8) { t.style.display = 'none'; return; }
      lastX = left + 42;
    });
    dots.forEach(function (d) {
      var cx = +d.getAttribute('cx'), cy = +d.getAttribute('cy');
      d.setAttribute('transform', 'translate(' + cx + ' ' + cy + ') scale(' + (1 / sx) + ' ' + (1 / sy) + ') translate(' + (-cx) + ' ' + (-cy) + ')');
    });
  }
  var rz;
  window.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(function () { charts.forEach(fit); }, 150); });

  function select(c, key) {
    var i = c.d.keys.indexOf(key);
    if (c.i === i) return;
    if (c.i >= 0) (c.byI[c.i] || []).forEach(function (n) { n.classList.remove('on'); });
    c.i = i;
    if (i < 0) { c.cur.setAttribute('visibility', 'hidden'); return; }
    (c.byI[i] || []).forEach(function (n) { n.classList.add('on'); });
    c.cur.setAttribute('x1', c.d.xs[i]); c.cur.setAttribute('x2', c.d.xs[i]);
    c.cur.setAttribute('visibility', 'visible');
  }
  function selectAll(key) { charts.forEach(function (c) { select(c, key); }); }
  function hideTip(c) { c.tip.hidden = true; c.tip.classList.remove('pinned'); }
  function clearAll() { charts.forEach(function (c) { select(c, null); hideTip(c); }); }

  function showTip(c, i, ev, pin) {
    charts.forEach(function (o) { if (o !== c) hideTip(o); });
    var d = c.d, h = '<div class="ac-date">' + esc(d.full[i]) + '</div>';
    d.series.forEach(function (s) {
      var k = s.k ? s.k[i] : null;
      h += '<div class="ac-row"><span class="ac-sw" style="background:' + esc(s.c) + '"></span><span class="ac-n">' + esc(s.n) + '</span>'
         + '<span class="ac-v">' + esc(fmt(s.v[i], s.u !== null && s.u !== undefined ? s.u : d.unit, k)) + '</span></div>';
    });
    if (d.grey && d.grey[i]) h += '<div class="ac-note">Grey: ' + esc(d.greyNote) + '</div>';
    var ms = d.marks[String(i)] || [];
    ms.forEach(function (m) {
      h += '<div class="ac-mk ac-' + esc(m.kind) + '">' + esc(m.label) + '</div>';
      if (pin && pinned && pinned.details) {
        if (m.detail) h += '<div class="ac-detail">' + esc(m.detail).replace(/\n/g, '<br>') + '</div>';
        if (m.href) h += '<div class="ac-detail"><a href="' + esc(m.href) + '" target="_blank" rel="noopener">Open ›</a></div>';
      }
    });
    if (pin) h += '<div class="ac-note">' + (ms.length && !pinned.details ? 'Click the mark (letter at the top) for its details · ' : '') + 'Click elsewhere to close</div>';
    c.tip.innerHTML = h;
    c.tip.hidden = false;
    c.tip.classList.toggle('pinned', !!pin);
    // Next to the cursor (or the day's line), inside the chart.
    var box = c.el.getBoundingClientRect(), r = c.svg.getBoundingClientRect();
    var x = ev && ev.clientX !== undefined && ev.clientX !== 0 ? ev.clientX - box.left : (c.d.xs[i] * r.width / c.d.w) + (r.left - box.left);
    var y = ev && ev.clientY ? ev.clientY - box.top : 20;
    var tw = c.tip.offsetWidth, th = c.tip.offsetHeight;
    var left = x + 14;
    if (left + tw > box.width) left = Math.max(0, x - tw - 14);
    if (left + tw > box.width) left = Math.max(0, box.width - tw);   // a phone: inside the chart, so inside the screen
    var top = Math.min(Math.max(0, y - th / 2), Math.max(0, box.height - th));
    c.tip.style.left = left + 'px';
    c.tip.style.top = top + 'px';
  }

  document.addEventListener('click', function () {
    if (!pinned) return;
    pinned = null;
    clearAll();
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && pinned) { pinned = null; clearAll(); }
  });

  function init() { document.querySelectorAll('.achart').forEach(setup); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
