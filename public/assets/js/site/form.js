/* KALYX · Envío de formularios sin recargar (módulo Formularios). Sin JavaScript el formulario
   se envía de forma normal y el servidor responde con una página de resultado. */
(function () {
  'use strict';
  // Sin catálogo (sitio en español) i18n.js no se carga: se sustituyen aquí los {parámetros}.
  var t = function (s, p) {
    if (window.KalyxI18n) return window.KalyxI18n.t(s, p);
    return s.replace(/\{(\w+)\}/g, function (m, k) { return p && Object.prototype.hasOwnProperty.call(p, k) ? String(p[k]) : m; });
  };
  document.querySelectorAll('form[data-k-form]').forEach(function (form) {
    var status = form.querySelector('.k-form-status');
    var button = form.querySelector('button[type=submit]');
    // Consentimiento: el botón se activa al marcar la casilla de la política (y se explica por qué).
    var consents = Array.prototype.slice.call(form.querySelectorAll('.k-form-consent input[type=checkbox]'));
    var hint = null;
    if (consents.length) {
      hint = document.createElement('span');
      hint.className = 'k-form-consent-hint';
      hint.id = 'kfh-' + Math.random().toString(36).slice(2, 8);
      hint.textContent = t('Para enviar, marca la casilla de la política de privacidad.');
      button.parentNode.insertBefore(hint, button.nextSibling);
      button.setAttribute('aria-describedby', hint.id);
    }
    var sending = false;
    function syncButton() {
      var accepted = consents.every(function (c) { return c.checked; });
      button.disabled = sending || !accepted;
      if (hint) hint.hidden = accepted;
    }
    consents.forEach(function (c) { c.addEventListener('change', syncButton); });
    syncButton();
    function clearErrors() {
      form.querySelectorAll('.k-form-field.has-error').forEach(function (f) { f.classList.remove('has-error'); });
      form.querySelectorAll('.k-form-error').forEach(function (p) { p.hidden = true; p.textContent = ''; });
      form.querySelectorAll('[aria-invalid]').forEach(function (el) { el.removeAttribute('aria-invalid'); });
    }
    function say(text, error) {
      status.textContent = text;
      status.classList.toggle('is-error', !!error);
    }
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      clearErrors();
      sending = true;
      syncButton();
      say(t('Enviando…'), false);
      fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (res) { return res.json().then(function (data) { return { ok: res.ok, data: data }; }); })
        .then(function (r) {
          sending = false;
          if (r.ok && r.data.ok) {
            // Enviado: se borra lo escrito (los campos ocultos _v y _t se conservan) y queda el agradecimiento.
            form.reset();
            syncButton();
            say(r.data.message, false);
            status.setAttribute('tabindex', '-1');
            status.focus();
            return;
          }
          var errors = r.data.errors || {};
          var first = null;
          Object.keys(errors).forEach(function (key) {
            var box = form.querySelector('[data-key="' + key.replace(/[^a-z0-9_]/g, '') + '"]');
            if (!box) return;
            box.classList.add('has-error');
            var p = box.querySelector('.k-form-error');
            if (p) { p.textContent = errors[key]; p.hidden = false; }
            var control = box.querySelector('input, select, textarea');
            if (control) { control.setAttribute('aria-invalid', 'true'); first = first || control; }
          });
          say(r.data.message || t('No se ha podido enviar.'), true);
          syncButton();
          if (first) first.focus();
        })
        .catch(function () {
          sending = false;
          say(t('No se ha podido enviar. Comprueba tu conexión e inténtalo de nuevo.'), true);
          syncButton();
        });
    });
  });
})();
