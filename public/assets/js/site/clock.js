/* KALYX · Reloj y cuenta atrás (L3c). El servidor pinta el estado inicial; aquí se actualiza
   cada segundo con la zona horaria elegida (Intl). Sin JavaScript, la cuenta atrás muestra la
   fecha de destino. */
(function () {
  'use strict';
  // Sin catálogo (sitio en español) i18n.js no se carga: se sustituyen aquí los {parámetros}.
  var t = function (s, p) {
    if (window.KalyxI18n) return window.KalyxI18n.t(s, p);
    return s.replace(/\{(\w+)\}/g, function (m, k) { return p && Object.prototype.hasOwnProperty.call(p, k) ? String(p[k]) : m; });
  };
  var clocks = Array.prototype.slice.call(document.querySelectorAll('[data-k-clock]'));
  if (!clocks.length) return;

  function parts(date, tz) {
    var out = {};
    new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour12: false, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
      .formatToParts(date).forEach(function (p) { out[p.type] = p.value; });
    out.hour = out.hour === '24' ? '00' : out.hour;
    return out;
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }

  function tick() {
    var now = new Date();
    clocks.forEach(function (el) {
      var mode = el.getAttribute('data-mode');
      var tz = el.getAttribute('data-tz') || undefined;
      var sec = el.getAttribute('data-sec') === '1';
      if (mode === 'countdown') {
        var target = Date.parse(el.getAttribute('data-target'));
        var left = Math.max(0, Math.floor((target - now.getTime()) / 1000));
        if (left === 0) {
          if (!el.classList.contains('k-clock-done')) {
            el.classList.add('k-clock-done');
            var units = el.querySelector('.k-clock-units');
            var done = document.createElement('span');
            done.className = 'k-clock-finished';
            done.textContent = el.getAttribute('data-done') || '';
            if (units) units.replaceWith(done);
          }
          return;
        }
        var values = { d: Math.floor(left / 86400), h: Math.floor(left % 86400 / 3600), m: Math.floor(left % 3600 / 60), s: left % 60 };
        el.querySelectorAll('[data-u]').forEach(function (n) { n.textContent = pad(values[n.getAttribute('data-u')]); });
        return;
      }
      var p;
      try { p = parts(now, tz); } catch (e) { p = parts(now, undefined); }
      var h = parseInt(p.hour, 10), m = parseInt(p.minute, 10), s = parseInt(p.second, 10);
      if (mode === 'analog') {
        var set = function (cls, deg) { var hand = el.querySelector('.k-clock-' + cls); if (hand) hand.setAttribute('transform', 'rotate(' + deg + ' 50 50)'); };
        set('hour', (h % 12) * 30 + m * 0.5);
        set('minute', m * 6 + s * 0.1);
        set('second', s * 6);
        var face = el.querySelector('.k-clock-face');
        if (face && s === 0) face.setAttribute('aria-label', t('Reloj: {hora}', { hora: pad(h) + ':' + pad(m) }));
        return;
      }
      var text;
      if (el.getAttribute('data-h12') === '1') {
        text = ((h % 12) || 12) + ':' + pad(m) + (sec ? ':' + pad(s) : '') + (h < 12 ? ' AM' : ' PM');
      } else {
        text = pad(h) + ':' + pad(m) + (sec ? ':' + pad(s) : '');
      }
      var time = el.querySelector('.k-clock-time');
      if (time) time.textContent = text;
      var date = el.querySelector('.k-clock-date');
      if (date) date.textContent = p.day + '/' + p.month + '/' + p.year;
    });
  }
  tick();
  setTimeout(function () { tick(); setInterval(tick, 1000); }, 1000 - (Date.now() % 1000));
})();
