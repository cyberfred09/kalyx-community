/* KALYX · Incrustados con carga al pulsar (ADR-0028). El marco ya viene construido por el
   servidor dentro de un <template>: aquí solo se muestra el botón y se inserta al pulsarlo.
   Sin JavaScript queda el enlace para abrir el contenido fuera. */
(function () {
  'use strict';
  function load(box, focus) {
    var tpl = box.querySelector('template.k-embed-frame');
    var frame = tpl && tpl.content.querySelector('iframe');
    if (!frame) return;
    box.replaceChildren(document.importNode(frame, true));
    var inserted = box.querySelector('iframe');
    if (inserted && focus) inserted.focus();
  }
  // Si el visitante aceptó el aviso de privacidad (consent.js, ADR-0033), se cargan sin pedir el clic.
  function accepted() {
    try { return (JSON.parse(localStorage.getItem('kalyx:privacy') || 'null') || {}).choice === 'accepted'; } catch (e) { return false; }
  }
  function loadAll() {
    document.querySelectorAll('[data-k-embed]').forEach(function (box) { load(box, false); });
  }
  document.querySelectorAll('[data-k-embed]').forEach(function (box) {
    var button = box.querySelector('.k-embed-load');
    if (!button) return;
    button.hidden = false;
    button.addEventListener('click', function () { load(box, true); });
  });
  if (accepted()) loadAll();
  window.addEventListener('kalyx:privacy', function (e) { if (e.detail && e.detail.choice === 'accepted') loadAll(); });
})();
