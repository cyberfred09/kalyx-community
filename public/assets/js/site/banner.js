/* KALYX · Banner ampliado (V4-c3b). Mejora progresiva sobre el HTML del servidor:
   - parallax: el fondo se desplaza más despacio que la página (--k-par por CSSOM);
   - máquina de escribir: el título se escribe letra a letra al mostrarse la diapositiva (los
     lectores de pantalla leen el título completo desde el principio);
   - vídeos de fondo: solo se reproduce el de la diapositiva visible.
   Con prefers-reduced-motion no hay parallax ni escritura y los vídeos quedan en pausa. */
(function () {
  'use strict';
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  document.querySelectorAll('[data-k-banner]').forEach(function (root) {
    var slides = Array.prototype.slice.call(root.querySelectorAll('.k-banner-slide'));
    var fade = root.getAttribute('data-transition') === 'fade';
    var typewriter = root.classList.contains('k-banner-text-typewriter');

    // ---- Vídeos: en pausa los ocultos (fundido) y todos si se pide menos movimiento.
    function syncVideos() {
      slides.forEach(function (s) {
        var v = s.querySelector('video');
        if (!v) return;
        var visible = !fade || s.classList.contains('is-active');
        if (reduce || !visible) { v.pause(); }
        else if (v.paused) { v.preload = 'auto'; var p = v.play(); if (p && p.catch) p.catch(function () {}); }
      });
    }

    // ---- Máquina de escribir.
    var typed = new WeakSet();
    function type(title) {
      if (!title || typed.has(title)) return;
      typed.add(title);
      var full = title.textContent;
      title.setAttribute('aria-label', full);
      var shown = document.createElement('span');
      shown.setAttribute('aria-hidden', 'true');
      title.textContent = '';
      title.appendChild(shown);
      title.classList.add('is-typing');
      var i = 0;
      var step = Math.max(25, Math.min(70, 1800 / Math.max(1, full.length)));
      (function next() {
        i++;
        shown.textContent = full.slice(0, i);
        if (i < full.length) setTimeout(next, step);
        else setTimeout(function () { title.classList.remove('is-typing'); }, 1200);
      })();
    }
    function typeVisible() {
      if (!typewriter || reduce) return;
      slides.forEach(function (s) { if (!fade || s.classList.contains('is-active')) type(s.querySelector('.k-banner-title')); });
    }

    // carousel.js cambia is-active en el fundido: se escucha el cambio de clase.
    if (fade && 'MutationObserver' in window) {
      new MutationObserver(function () { syncVideos(); typeVisible(); })
        .observe(root, { subtree: true, attributes: true, attributeFilter: ['class'] });
    }
    // Empieza al entrar en pantalla (si el banner está más abajo, no se escribe sin que se vea).
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) { if (e.isIntersecting) { typeVisible(); io.disconnect(); } });
      }, { threshold: .3 });
      io.observe(root);
    } else {
      typeVisible();
    }
    syncVideos();

    // ---- Parallax.
    if (root.classList.contains('k-banner-fx-parallax') && !reduce) {
      var ticking = false;
      var paint = function () {
        ticking = false;
        var r = root.getBoundingClientRect();
        if (r.bottom < 0 || r.top > window.innerHeight) return;
        // Hasta un 9 % del alto en cada sentido (el fondo está ampliado un 20 %).
        var max = r.height * 0.09;
        var y = Math.max(-max, Math.min(max, -r.top * 0.25));
        root.style.setProperty('--k-par', y.toFixed(1) + 'px');
      };
      window.addEventListener('scroll', function () { if (!ticking) { ticking = true; requestAnimationFrame(paint); } }, { passive: true });
      paint();
    }
  });
})();
