/* KALYX · Carrusel de galería y banner (L3b, ADR-0029). Mejora progresiva: sin JavaScript la
   galería se desplaza con scroll-snap y el banner muestra su primera diapositiva. Aquí se
   añaden flechas, puntos y avance automático (pausado al pasar el ratón, con el foco, con la
   pestaña oculta o si se prefiere reducir el movimiento). */
(function () {
  'use strict';
  // Sin catálogo (sitio en español) i18n.js no se carga: se sustituyen aquí los {parámetros}.
  var t = function (s, p) {
    if (window.KalyxI18n) return window.KalyxI18n.t(s, p);
    return s.replace(/\{(\w+)\}/g, function (m, k) { return p && Object.prototype.hasOwnProperty.call(p, k) ? String(p[k]) : m; });
  };
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function button(cls, label, text) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'k-carousel-btn ' + cls;
    b.setAttribute('aria-label', label);
    b.textContent = text;
    return b;
  }

  document.querySelectorAll('[data-k-carousel]').forEach(function (root) {
    var track = root.querySelector('.k-carousel-track');
    if (!track) return;
    var slides = Array.prototype.slice.call(track.children);
    if (slides.length < 2) return;
    var fade = root.getAttribute('data-transition') === 'fade';
    var index = 0;
    var dots = document.createElement('div');
    dots.className = 'k-carousel-dots';
    var dotButtons = slides.map(function (_, i) {
      var d = document.createElement('button');
      d.type = 'button';
      d.setAttribute('aria-label', t('Ir a {n} de {total}', { n: i + 1, total: slides.length }));
      d.addEventListener('click', function () { go(i, true); });
      dots.appendChild(d);
      return d;
    });

    function visibleIndex() {
      var left = track.scrollLeft;
      var best = 0;
      slides.forEach(function (s, i) { if (Math.abs(s.offsetLeft - track.offsetLeft - left) < Math.abs(slides[best].offsetLeft - track.offsetLeft - left)) best = i; });
      return best;
    }
    function paint() {
      dotButtons.forEach(function (d, i) { d.setAttribute('aria-current', String(i === index)); });
      if (fade) slides.forEach(function (s, i) { s.classList.toggle('is-active', i === index); s.setAttribute('aria-hidden', String(i !== index)); });
    }
    function go(i, user) {
      index = (i + slides.length) % slides.length;
      if (!fade) track.scrollTo({ left: slides[index].offsetLeft - track.offsetLeft, behavior: reduce ? 'auto' : 'smooth' });
      paint();
      if (user) restart();
    }
    var prev = button('k-carousel-prev', t('Anterior'), '‹');
    var next = button('k-carousel-next', t('Siguiente'), '›');
    prev.addEventListener('click', function () { go((fade ? index : visibleIndex()) - 1, true); });
    next.addEventListener('click', function () { go((fade ? index : visibleIndex()) + 1, true); });
    root.appendChild(prev);
    root.appendChild(next);
    root.appendChild(dots);
    if (!fade) track.addEventListener('scroll', function () { var i = visibleIndex(); if (i !== index) { index = i; paint(); } }, { passive: true });
    root.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') { e.preventDefault(); prev.click(); }
      if (e.key === 'ArrowRight') { e.preventDefault(); next.click(); }
    });

    var seconds = parseInt(root.getAttribute('data-autoplay') || '0', 10);
    var timer = null;
    var paused = false;
    function stop() { if (timer) { clearInterval(timer); timer = null; } }
    function restart() {
      stop();
      if (seconds > 1 && !reduce && !paused && !document.hidden) timer = setInterval(function () { go((fade ? index : visibleIndex()) + 1, false); }, seconds * 1000);
    }
    ['mouseenter', 'focusin'].forEach(function (t) { root.addEventListener(t, function () { paused = true; stop(); }); });
    ['mouseleave', 'focusout'].forEach(function (t) { root.addEventListener(t, function () { paused = false; restart(); }); });
    document.addEventListener('visibilitychange', restart);
    paint();
    restart();
  });
})();
