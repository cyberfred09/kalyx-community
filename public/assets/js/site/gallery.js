/* KALYX · Galería ampliada (V4-c3a). Mejora progresiva sobre el HTML del servidor:
   - visor a pantalla completa (<dialog>) con teclado (← → Inicio Fin Esc), gestos (deslizar) y
     zoom (pulsar o doble toque; se mueve arrastrando). Sin JS, el enlace abre la imagen grande;
   - filtros por etiquetas (los botones están ocultos hasta aquí);
   - justificada: cada imagen crece según su proporción real;
   - «antes y después»: el deslizador nativo mueve el corte (--k-pos).
   Sin estilos en línea: solo propiedades por CSSOM (la CSP lo permite). */
(function () {
  'use strict';
  // Sin catálogo (sitio en español) i18n.js no se carga: se sustituyen aquí los {parámetros}.
  var t = function (s, p) {
    if (window.KalyxI18n) return window.KalyxI18n.t(s, p);
    return s.replace(/\{(\w+)\}/g, function (m, k) { return p && Object.prototype.hasOwnProperty.call(p, k) ? String(p[k]) : m; });
  };
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // ---- Justificada: proporción real de cada imagen (width/height del HTML).
  document.querySelectorAll('.k-gallery-justified .k-gallery-item').forEach(function (li) {
    var img = li.querySelector('img');
    var w = img && parseInt(img.getAttribute('width') || '0', 10);
    var h = img && parseInt(img.getAttribute('height') || '0', 10);
    if (w > 0 && h > 0) li.style.setProperty('--k-ar', String(Math.round((w / h) * 1000) / 1000));
  });

  // ---- Antes y después.
  document.querySelectorAll('[data-k-compare]').forEach(function (root) {
    var range = root.querySelector('.k-compare-range');
    if (!range) return;
    var paint = function () { root.style.setProperty('--k-pos', range.value + '%'); };
    range.addEventListener('input', paint);
    paint();
    root.classList.add('is-ready');
  });

  // ---- Filtros.
  document.querySelectorAll('[data-k-gallery]').forEach(function (root) {
    var bar = root.querySelector('.k-gallery-filters');
    if (!bar) return;
    var buttons = Array.prototype.slice.call(bar.querySelectorAll('[data-k-filter]'));
    var items = Array.prototype.slice.call(root.querySelectorAll('.k-gallery-item'));
    buttons.forEach(function (b) {
      b.addEventListener('click', function () {
        var key = b.getAttribute('data-k-filter');
        buttons.forEach(function (o) { o.setAttribute('aria-pressed', String(o === b)); });
        items.forEach(function (li) {
          var tags = (li.getAttribute('data-k-tags') || '').split('|');
          li.hidden = key !== '' && tags.indexOf(key) === -1;
        });
      });
    });
    bar.hidden = false;
  });

  // ---- Visor.
  var dialog = null, img, caption, counter, zoomBtn, list = [], index = 0, opener = null, zoomed = false;

  function button(cls, label, text) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'k-lightbox-btn ' + cls;
    b.setAttribute('aria-label', label);
    b.textContent = text;
    return b;
  }

  function build() {
    dialog = document.createElement('dialog');
    dialog.className = 'k-lightbox' + (reduce ? ' is-still' : '');
    dialog.setAttribute('aria-label', t('Visor de imágenes'));
    var figure = document.createElement('figure');
    figure.className = 'k-lightbox-figure';
    img = document.createElement('img');
    img.className = 'k-lightbox-img';
    img.alt = '';
    caption = document.createElement('figcaption');
    caption.className = 'k-lightbox-caption';
    figure.appendChild(img);
    figure.appendChild(caption);
    counter = document.createElement('p');
    counter.className = 'k-lightbox-count';
    counter.setAttribute('aria-live', 'polite');
    var close = button('k-lightbox-close', t('Cerrar'), '×');
    var prev = button('k-lightbox-prev', t('Anterior'), '‹');
    var next = button('k-lightbox-next', t('Siguiente'), '›');
    zoomBtn = button('k-lightbox-zoom', t('Ampliar'), '+');
    zoomBtn.setAttribute('aria-pressed', 'false');
    close.autofocus = true;
    [figure, counter, prev, next, zoomBtn, close].forEach(function (el) { dialog.appendChild(el); });
    document.body.appendChild(dialog);

    close.addEventListener('click', function () { dialog.close(); });
    prev.addEventListener('click', function () { show(index - 1); });
    next.addEventListener('click', function () { show(index + 1); });
    zoomBtn.addEventListener('click', function () { zoom(!zoomed, 50, 50); });
    // Pulsar fuera de la imagen (en el fondo) cierra.
    dialog.addEventListener('click', function (e) { if (e.target === dialog || e.target === figure) dialog.close(); });
    dialog.addEventListener('close', function () {
      zoom(false);
      document.documentElement.classList.remove('k-lightbox-open');
      if (opener) opener.focus();
    });
    dialog.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') { e.preventDefault(); show(index - 1); }
      else if (e.key === 'ArrowRight') { e.preventDefault(); show(index + 1); }
      else if (e.key === 'Home') { e.preventDefault(); show(0); }
      else if (e.key === 'End') { e.preventDefault(); show(list.length - 1); }
    });

    // Zoom: pulsar la imagen alterna; ampliada, el punto de origen sigue al puntero.
    img.addEventListener('click', function (e) {
      if (moved) return;
      var r = img.getBoundingClientRect();
      zoom(!zoomed, ((e.clientX - r.left) / r.width) * 100, ((e.clientY - r.top) / r.height) * 100);
    });
    var startX = 0, startY = 0, down = false, moved = false;
    dialog.addEventListener('pointerdown', function (e) { down = true; moved = false; startX = e.clientX; startY = e.clientY; });
    dialog.addEventListener('pointermove', function (e) {
      if (!down) return;
      if (Math.abs(e.clientX - startX) > 8 || Math.abs(e.clientY - startY) > 8) moved = true;
      if (zoomed && moved) {
        var r = img.getBoundingClientRect();
        img.style.setProperty('--k-ox', Math.min(100, Math.max(0, ((e.clientX - r.left) / r.width) * 100)) + '%');
        img.style.setProperty('--k-oy', Math.min(100, Math.max(0, ((e.clientY - r.top) / r.height) * 100)) + '%');
      }
    });
    dialog.addEventListener('pointerup', function (e) {
      if (!down) return;
      down = false;
      var dx = e.clientX - startX;
      // Deslizar (sin zoom) cambia de imagen.
      if (!zoomed && Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(e.clientY - startY)) show(index + (dx < 0 ? 1 : -1));
      setTimeout(function () { moved = false; }, 0);
    });
  }

  function zoom(on, x, y) {
    zoomed = on;
    dialog.classList.toggle('is-zoomed', on);
    zoomBtn.setAttribute('aria-pressed', String(on));
    zoomBtn.setAttribute('aria-label', on ? t('Reducir') : t('Ampliar'));
    zoomBtn.textContent = on ? '−' : '+';
    if (on) {
      img.style.setProperty('--k-ox', (x === undefined ? 50 : x) + '%');
      img.style.setProperty('--k-oy', (y === undefined ? 50 : y) + '%');
    }
  }

  function show(i) {
    if (!list.length) return;
    index = (i + list.length) % list.length;
    var a = list[index];
    var thumb = a.querySelector('img');
    zoom(false);
    img.src = a.getAttribute('href');
    img.alt = thumb ? thumb.alt : '';
    var cap = a.closest('figure') && a.closest('figure').querySelector('figcaption');
    caption.textContent = cap ? cap.textContent : '';
    caption.hidden = !caption.textContent;
    counter.textContent = t('{n} de {total}', { n: index + 1, total: list.length });
    dialog.classList.toggle('is-single', list.length < 2);
    // Precarga la siguiente y la anterior.
    [index + 1, index - 1].forEach(function (j) { var n = list[(j + list.length) % list.length]; if (n) (new Image()).src = n.getAttribute('href'); });
  }

  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-k-lightbox]');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0 || typeof HTMLDialogElement !== 'function') return;
    var root = a.closest('[data-k-gallery]');
    if (!root) return;
    e.preventDefault();
    if (!dialog) build();
    // Solo las visibles (respeta el filtro activo).
    list = Array.prototype.slice.call(root.querySelectorAll('a[data-k-lightbox]')).filter(function (l) { return !l.closest('[hidden]'); });
    opener = a;
    show(list.indexOf(a));
    document.documentElement.classList.add('k-lightbox-open');
    dialog.showModal();
  });
})();
