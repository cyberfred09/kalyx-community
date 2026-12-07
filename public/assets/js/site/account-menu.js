/*
 * KALYX · «Regístrate / Inicia sesión» o «Nombre · Salir» (área de cliente, v2). El servidor pinta lo primero para todos
 * (páginas cacheables); aquí se pregunta por la sesión a /cuenta/estado (mismo origen, sin caché).
 * Con la sesión iniciada: el nombre enlaza a «Mi cuenta» y «Salir» envía un POST con el token CSRF.
 * Todo con la API del DOM (sin innerHTML con datos).
 */
(function () {
  'use strict';
  var menus = document.querySelectorAll('[data-k-account]');
  if (!menus.length) return;
  // «Inicia sesión» vuelve a esta página: next = la ruta sin la carpeta de instalación (el servidor
  // solo admite rutas locales sencillas; las demás las ignora y lleva a «Mi cuenta»).
  menus.forEach(function (m) {
    var base = m.getAttribute('data-base') || '';
    var path = location.pathname;
    if (base && path.indexOf(base) === 0) path = path.slice(base.length) || '/';
    var login = m.querySelector('.k-account-login');
    if (login && /^\/(?:[a-z0-9-]+(?:\/[a-z0-9-]+)*)?$/.test(path) && !/^\/admin(?:\/|$)/.test(path) && path !== '/') {
      var u = new URL(login.href, location.href);
      if (u.pathname !== location.pathname) { u.searchParams.set('next', path); login.href = u.toString(); }
    }
  });
  if (!window.fetch) return;
  fetch(menus[0].getAttribute('data-k-account'), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (s) {
      if (!s || s.logged !== true || typeof s.name !== 'string') return;
      menus.forEach(function (m) {
        var guest = m.querySelector('.k-account-guest');
        if (guest) guest.remove();
        var link = document.createElement('a');
        link.className = 'k-account-name';
        link.href = s.account;
        link.textContent = s.name;
        link.setAttribute('aria-label', (m.getAttribute('data-label-account') || '{nombre}').replace('{nombre}', s.name));
        var form = document.createElement('form');
        form.method = 'post';
        form.action = s.logout;
        form.className = 'k-account-logout';
        var token = document.createElement('input');
        token.type = 'hidden';
        token.name = '_csrf';
        token.value = s.csrf;
        var button = document.createElement('button');
        button.type = 'submit';
        button.className = 'k-button k-button-link';
        button.textContent = m.getAttribute('data-label-logout') || 'Salir';
        form.append(token, button);
        m.append(link, form);
        m.classList.add('k-account-in');
      });
    })
    .catch(function () { /* sin red: se queda «Entrar» */ });
})();
