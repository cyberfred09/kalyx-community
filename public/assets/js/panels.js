/*
 * KALYX · Panel en mosaico (v4, V4-a2). La rejilla de dos columnas de admin.css coloca los bloques
 * por filas; con este script cada bloque ocupa tantas filas de 4 px como mide, así que el
 * siguiente sube al hueco libre más alto de cualquiera de las dos columnas (sin huecos por la
 * diferencia de alturas). El orden de colocación sigue siendo de izquierda a derecha y hacia abajo.
 * Solo actúa cuando la rejilla está activa (1100 px o más y sin «una columna»). Sin el script, la
 * rejilla por filas sigue funcionando. Las alturas se recalculan con ResizeObserver.
 */
(function () {
  'use strict';
  var ROW = 4;
  var mq = window.matchMedia('(min-width: 1100px)');
  var body = document.body;

  function containers() {
    var list = Array.prototype.slice.call(document.querySelectorAll('.content, .panels'));
    document.querySelectorAll('.content > form').forEach(function (f) {
      if (f.querySelectorAll(':scope > .panel').length > 1) { list.push(f); }
    });
    return list;
  }

  function size(el) {
    var box = el.parentElement;
    if (!box || !box.classList.contains('is-masonry')) { return; }
    var cs = window.getComputedStyle(el);
    var h = el.getBoundingClientRect().height + parseFloat(cs.marginTop || '0') + parseFloat(cs.marginBottom || '0');
    el.style.gridRowEnd = 'span ' + Math.max(1, Math.ceil(h / ROW));
  }

  var ro = 'ResizeObserver' in window ? new ResizeObserver(function (entries) {
    entries.forEach(function (e) { size(e.target); });
  }) : null;

  function apply() {
    var on = mq.matches && !body.classList.contains('cols-one');
    containers().forEach(function (box) {
      var kids = Array.prototype.slice.call(box.children);
      if (on && window.getComputedStyle(box).display === 'grid') {
        box.classList.add('is-masonry');
        kids.forEach(function (k) { size(k); if (ro) { ro.observe(k); } });
      } else {
        box.classList.remove('is-masonry');
        kids.forEach(function (k) { if (ro) { ro.unobserve(k); } k.style.gridRowEnd = ''; });
      }
    });
  }

  if (mq.addEventListener) { mq.addEventListener('change', apply); } else if (mq.addListener) { mq.addListener(apply); }
  window.addEventListener('load', apply);
  apply();
})();
