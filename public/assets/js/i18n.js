/* KALYX CMS - Traducción en el panel (ADR-0042, T-c).
   Mismo comportamiento que Kalyx\Core\I18n\Translator: el texto en español es la clave; si no
   hay traducción sale el español; marcadores {nombre}; plurales {n, plural, one {…} other {…}};
   contexto opcional. El catálogo de la pantalla lo pone el servidor en
   <script type="application/json" id="k-i18n"> (solo los textos que usan sus scripts). */

const CONTEXT = '\u0004';
const PLURAL = /\{(\w+), plural, one \{((?:[^{}]|\{\w+\})*)\} other \{((?:[^{}]|\{\w+\})*)\}\}/gu;

/** Aplica plurales y marcadores (una sola pasada: los valores no se reinterpretan). */
export function format(text, params = {}, plural = 'n=1') {
  const isOne = (v) => { const n = Number(v) || 0; return plural === 'n<2' ? n < 2 : n === 1; };
  const out = text.replace(PLURAL, (m, name, one, other) => (isOne(params[name]) ? one : other));
  return out.replace(/\{(\w+)\}/g, (m, name) => (Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : m));
}

/** Traductor sobre un catálogo { locale, plural, messages }. */
export function translator(catalog = {}) {
  const messages = catalog.messages || {};
  const plural = catalog.plural || 'n=1';
  const debug = catalog.debug === true; // modo de depuración (T8): ⟦texto sin traducir⟧
  return (text, params = null, context = null) => {
    const found = messages[context != null ? context + CONTEXT + text : text];
    const ok = typeof found === 'string' && found !== '';
    const out = ok ? found : text;
    const done = params || out.includes('{') ? format(out, params || {}, plural) : out;
    return debug && !ok ? '\u27e6' + done + '\u27e7' : done;
  };
}

let current = null;
function load() {
  let data = {};
  try {
    const el = typeof document !== 'undefined' ? document.getElementById('k-i18n') : null;
    data = el ? JSON.parse(el.textContent || '{}') : {};
  } catch (e) { data = {}; }
  return translator(data);
}

/** t('Guardar'), t('Hola, {nombre}', { nombre }), t('Borrador', null, 'estado'). */
export function t(text, params = null, context = null) {
  current = current || load();
  return current(text, params, context);
}

/** Idioma de la pantalla (para Intl y lang). */
export function locale() {
  try { return JSON.parse(document.getElementById('k-i18n')?.textContent || '{}').locale || 'es'; } catch (e) { return 'es'; }
}
