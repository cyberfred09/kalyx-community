// KALYX · Editor visual · «Volver a traducir toda la página» (traducción asistida, A5–A6).
// Con el proveedor configurado, el servidor hace todo. Con el traductor del navegador, el
// servidor da los textos (sin enlaces ni atributos), se traducen aquí y se devuelven para que
// el servidor los valide y guarde. Tras guardar se recarga el editor con el borrador nuevo.
import { t } from '../i18n.js';
import { announce } from './dom.js';
import * as ops from './ops.js';

const supported = () => 'Translator' in self && typeof self.Translator?.create === 'function';
const DONE_KEY = 'kalyx:translated';

async function post(config, url, body) {
  const res = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    cache: 'no-store',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': config.csrf },
    body: JSON.stringify(body),
  });
  let data = null;
  try { data = await res.json(); } catch { data = null; }
  if (!res.ok) throw new Error(data?.error || t('Error {estado}', { estado: res.status }));
  return data;
}

async function viaBrowser(config, tr, revision, status) {
  const job = await post(config, tr.job, { revision });
  const availability = await self.Translator.availability({ sourceLanguage: job.from, targetLanguage: job.to });
  if (availability === 'unavailable') throw new Error(t('El traductor del navegador no admite esta pareja de idiomas.'));
  const translator = await self.Translator.create({
    sourceLanguage: job.from,
    targetLanguage: job.to,
    monitor(m) {
      m.addEventListener('downloadprogress', (e) => { status(t('Descargando el idioma en el navegador: {n} %', { n: Math.round(e.loaded * 100) })); });
    },
  });
  const keys = Object.keys(job.texts);
  const texts = {};
  for (const [i, key] of keys.entries()) {
    status(t('Traduciendo {n} de {total}…', { n: i + 1, total: keys.length }));
    const original = job.texts[key];
    // Se conservan los espacios de los extremos: separan el texto de las etiquetas vecinas.
    const [, lead, core, tail] = /^(\s*)([\s\S]*?)(\s*)$/.exec(original);
    texts[key] = core === '' ? original : lead + (await translator.translate(core)) + tail;
  }
  translator.destroy?.();
  await post(config, tr.apply, { revision, texts });
}

export function bindTranslate(config, store, toast = () => {}) {
  const tr = config.translate;
  const button = document.getElementById('ed-translate');
  const dialog = document.getElementById('ed-translate-dialog');
  if (!tr?.retranslate || !button || !dialog) return;
  const go = document.getElementById('ed-translate-go');
  const statusEl = document.getElementById('ed-translate-status');
  const browserRadio = document.getElementById('ed-translate-browser');
  const status = (msg) => { statusEl.textContent = msg; };
  // Tras la recarga: avisar de que el borrador ya es la traducción nueva.
  try {
    const done = sessionStorage.getItem(DONE_KEY);
    if (done) {
      sessionStorage.removeItem(DONE_KEY);
      toast(done, 'ok');
      announce(done);
    }
  } catch { /* almacenamiento desactivado: sin aviso */ }
  if (!supported()) {
    browserRadio.disabled = true;
    const note = document.getElementById('ed-translate-browser-note');
    // Chrome y Edge solo lo ofrecen en conexiones seguras (HTTPS o localhost).
    if (!window.isSecureContext) note.textContent = t('El traductor del navegador solo funciona si el panel se abre con HTTPS (o desde localhost). Esta conexión no es segura.');
    note.hidden = false;
  }
  document.getElementById('ed-translate-cancel').addEventListener('click', () => dialog.close());
  button.addEventListener('click', () => {
    if (store.dirty) {
      announce(t('Guarda los cambios antes de traducir.'));
      window.alert(t('Guarda los cambios antes de traducir.'));
      return;
    }
    status('');
    go.disabled = false;
    dialog.showModal();
  });
  // Desde «Copiar y traducir con el navegador» en la ficha: el diálogo se abre preparado.
  if (new URLSearchParams(location.search).get('traducir') === 'navegador' && supported()) {
    history.replaceState(null, '', location.pathname);
    browserRadio.checked = true;
    status('');
    dialog.showModal();
  }
  go.addEventListener('click', async () => {
    const via = dialog.querySelector('input[name="via"]:checked')?.value;
    go.disabled = true;
    status(t('Traduciendo…'));
    try {
      if (via === 'browser') {
        await viaBrowser(config, tr, store.revision, status);
      } else {
        await post(config, tr.retranslate, { revision: store.revision });
      }
      status(t('Traducción guardada en el borrador. Recargando…'));
      const label = via === 'browser' ? t('Traductor del navegador') : tr.provider;
      try { sessionStorage.setItem(DONE_KEY, t('Textos traducidos con {proveedor} y guardados en el borrador. La versión anterior está en las revisiones.', { proveedor: label })); } catch { /* sin aviso */ }
      window.location.reload();
    } catch (err) {
      status(err.message || String(err));
      go.disabled = false;
    }
  });
}

/** Pone un valor en una ruta de props («text», «slides.0.heading», «cells.1.0»). */
function setPath(obj, path, value) {
  const keys = path.split('.');
  let cur = obj;
  for (const k of keys.slice(0, -1)) {
    if (cur == null || typeof cur !== 'object' || !(k in cur)) return false;
    cur = cur[k];
  }
  const last = keys.at(-1);
  if (cur == null || typeof cur !== 'object' || typeof cur[last] !== 'string') return false;
  cur[last] = value;
  return true;
}

/** Última pareja de idiomas elegida en esta sesión del editor. */
const blockLangs = { from: null, to: null, provider: null };

export function blockLanguages(tr) {
  const codes = Object.keys(tr.languages || {});
  const from = blockLangs.from && codes.includes(blockLangs.from) ? blockLangs.from : tr.pageLang;
  const to = blockLangs.to && codes.includes(blockLangs.to) && blockLangs.to !== from ? blockLangs.to : codes.find((c) => c !== from) || from;
  const providers = tr.providers || {};
  const provider = blockLangs.provider && blockLangs.provider in providers ? blockLangs.provider : Object.keys(providers)[0] || '';
  return { from, to, names: tr.languages || {}, providers, provider };
}

/**
 * «Traducir este bloque»: traduce el texto que tiene ahora el bloque (aunque no esté guardado)
 * entre los dos idiomas elegidos. El resultado se pone en el editor sin guardar (Deshacer lo
 * revierte). Sirve en cualquier página, sea del idioma que sea.
 */
export async function translateBlock(config, store, node, from, to, provider, toast) {
  const tr = config.translate;
  blockLangs.from = from;
  blockLangs.to = to;
  blockLangs.provider = provider;
  if (from === to) {
    toast(t('Elige dos idiomas distintos.'), 'warn');
    return;
  }
  toast(t('Traduciendo el bloque…'), 'ok');
  try {
    const data = await post(config, tr.block, { node: { type: 'widget', widget: node.widget, props: node.props }, from, to, provider });
    let changed = 0;
    store.commit(ops.update(store.doc, node.id, (n) => {
      for (const [path, value] of Object.entries(data.props || {})) {
        if (typeof value === 'string' && setPath(n.props, path, value)) changed++;
      }
    }), { source: 'translate' });
    toast(changed > 0
      ? t('Bloque traducido con {proveedor}. Revísalo y guarda (Deshacer lo revierte).', { proveedor: tr.providers?.[provider] || provider })
      : t('Este bloque no tiene textos que traducir.'), changed > 0 ? 'ok' : 'warn');
  } catch (err) {
    toast(err.message || String(err), 'fail');
  }
}
