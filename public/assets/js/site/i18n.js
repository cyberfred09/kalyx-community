/* KALYX CMS - Traducción de los scripts del sitio público (ADR-0042, T-c). Misma lógica que
   /assets/js/i18n.js, como script clásico: expone window.KalyxI18n.t. El catálogo va en
   <script type="application/json" id="k-i18n"> con solo los textos de los scripts de la página. */
(function () {
  'use strict';
  var data = {};
  try { var el = document.getElementById('k-i18n'); data = el ? JSON.parse(el.textContent || '{}') : {}; } catch (e) { data = {}; }
  var messages = data.messages || {};
  var plural = data.plural || 'n=1';
  var PLURAL = /\{(\w+), plural, one \{((?:[^{}]|\{\w+\})*)\} other \{((?:[^{}]|\{\w+\})*)\}\}/g;
  function isOne(v) { var n = Number(v) || 0; return plural === 'n<2' ? n < 2 : n === 1; }
  function t(text, params, context) {
    var found = messages[context != null ? context + '\u0004' + text : text];
    var ok = typeof found === 'string' && found !== '';
    var out = ok ? found : text;
    params = params || {};
    out = out.replace(PLURAL, function (m, name, one, other) { return isOne(params[name]) ? one : other; });
    out = out.replace(/\{(\w+)\}/g, function (m, name) { return Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : m; });
    return data.debug === true && !ok ? '\u27e6' + out + '\u27e7' : out; // modo de depuración (T8)
  }
  window.KalyxI18n = { t: t, locale: data.locale || 'es' };
})();
