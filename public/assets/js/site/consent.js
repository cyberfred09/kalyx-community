/* KALYX · Aviso de privacidad (ADR-0033). La elección se guarda en el almacenamiento local del
   navegador (no es una cookie y no sale del dispositivo). Cualquier enlace a
   «#preferencias-privacidad» (p. ej. en la política) vuelve a mostrar el aviso. */
(function () {
  'use strict';
  var KEY = 'kalyx:privacy';
  var box = document.querySelector('[data-k-consent]');
  if (!box) return;
  function read() {
    try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return null; }
  }
  function choose(choice) {
    try { localStorage.setItem(KEY, JSON.stringify({ choice: choice, at: new Date().toISOString() })); } catch (e) { /* sin almacenamiento: dura esta visita */ }
    box.hidden = true;
    window.dispatchEvent(new CustomEvent('kalyx:privacy', { detail: { choice: choice } }));
  }
  box.querySelectorAll('[data-choice]').forEach(function (b) {
    b.addEventListener('click', function () { choose(b.getAttribute('data-choice')); });
  });
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href$="#preferencias-privacidad"]');
    if (!a) return;
    e.preventDefault();
    box.hidden = false;
    var first = box.querySelector('[data-choice]');
    if (first) first.focus();
  });
  var saved = read();
  if (!saved || (saved.choice !== 'accepted' && saved.choice !== 'rejected')) box.hidden = false;
})();
