/*
 * KALYX · Editor de temas (v4, V4-b). Vista previa en vivo: cada cambio del formulario se envía a
 * /admin/layout/theme/variables, que valida las fichas y devuelve las variables CSS (la misma
 * función que pinta el sitio, ThemeCss). Se aplican en la página de muestra con CSSOM
 * (style.setProperty), compatible con la CSP. Al cambiar las fuentes se recarga la muestra con
 * ellas, porque sus @font-face los pinta el servidor.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-theme-form]');
  var frame = document.querySelector('[data-theme-frame]');
  if (!form || !frame) { return; }
  var dark = document.querySelector('[data-theme-dark]');
  var errors = form.querySelector('[data-theme-errors]');
  var last = null;
  var timer = null;
  var seq = 0;

  function apply() {
    var doc = frame.contentDocument;
    if (!doc || !last) { return; }
    var root = doc.documentElement;
    var vars = Object.assign({}, last.light, dark && dark.checked && last.dark ? last.dark : {});
    Object.keys(vars).forEach(function (k) { root.style.setProperty(k, vars[k]); });
    root.style.setProperty('color-scheme', dark && dark.checked && last.dark ? 'dark' : 'light');
  }

  function refresh() {
    var n = ++seq;
    fetch(form.getAttribute('data-variables'), { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (n !== seq) { return; }
        if (data && data.ok) {
          last = data;
          errors.hidden = true;
          apply();
        } else {
          errors.textContent = (data && data.errors ? data.errors : []).join(' ');
          errors.hidden = false;
        }
      })
      .catch(function () { /* sin red: la vista previa se queda como estaba */ });
  }

  function fonts() {
    var body = form.elements['type[font_body]'].value;
    var head = form.elements['type[font_headings]'].value;
    frame.src = frame.getAttribute('data-sample') + '?font_body=' + encodeURIComponent(body) + '&font_headings=' + encodeURIComponent(head);
  }

  form.addEventListener('input', function (ev) {
    var name = ev.target && ev.target.name;
    if (name === 'type[font_body]' || name === 'type[font_headings]') { fonts(); }
    clearTimeout(timer);
    timer = setTimeout(refresh, 200);
  });
  form.addEventListener('change', function (ev) {
    if (ev.target && ev.target.type === 'checkbox') { clearTimeout(timer); timer = setTimeout(refresh, 50); }
  });
  if (dark) { dark.addEventListener('change', apply); }
  frame.addEventListener('load', function () {
    // Los enlaces de la muestra no navegan.
    var doc = frame.contentDocument;
    if (doc) { doc.addEventListener('click', function (ev) { if (ev.target.closest && ev.target.closest('a')) { ev.preventDefault(); } }); }
    apply();
  });
  refresh();
})();
