// KALYX · Editor de menús (L4a, docs/diseno/menus.md N4).
// Árbol con arrastrar y soltar (PointerEvents) y teclado; el servidor valida y guarda el árbol
// entero (PUT JSON con bloqueo optimista). Sin estilos en línea (CSP): todo con clases.
import { t } from './i18n.js';

const root = document.getElementById('me-root');
const config = JSON.parse(document.getElementById('me-config').textContent);
const { limits } = config;
const pages = new Map(config.pages.map((p) => [p.id, p]));
const links = Array.isArray(config.links) ? config.links : [];

const state = {
  name: config.menu.name,
  items: config.menu.items,
  revision: config.menu.revision,
  selected: null,
  dirty: false,
  saving: false,
  errors: {},
  // El nombre está bloqueado hasta pulsar «Editar nombre»; al guardar se vuelve a bloquear.
  editingName: false,
  savedName: config.menu.name,
};

// ---------------------------------------------------------------- Árbol (funciones puras)

const uid = () => 'm_' + Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => 'abcdefghijklmnopqrstuvwxyz0123456789'[b % 36]).join('');

/** Ubicación de un elemento: lista que lo contiene, índice, padre y nivel (1 = raíz). */
function locate(id, list = state.items, parent = null, depth = 1) {
  for (let i = 0; i < list.length; i++) {
    if (list[i].id === id) return { list, index: i, parent, depth, item: list[i] };
    const found = locate(id, list[i].children, list[i], depth + 1);
    if (found) return found;
  }
  return null;
}

/** Niveles que ocupa un elemento con sus descendientes. */
const height = (item) => 1 + Math.max(0, ...item.children.map(height));
const count = (list) => list.reduce((n, it) => n + 1 + count(it.children), 0);
const contains = (item, id) => item.id === id || item.children.some((c) => contains(c, id));

/** Lista visible en orden (para mover el foco con las flechas). */
const flat = (list = state.items, out = []) => {
  list.forEach((it) => { out.push(it.id); flat(it.children, out); });
  return out;
};

function changed(message) {
  state.dirty = true;
  render();
  if (message) announce(message);
}

function moveBy(id, delta) {
  const at = locate(id);
  const to = at.index + delta;
  if (!at || to < 0 || to >= at.list.length) return;
  at.list.splice(at.index, 1);
  at.list.splice(to, 0, at.item);
  changed(t('{nombre}: posición {n} de {total}', { nombre: at.item.label || t('Elemento'), n: to + 1, total: at.list.length }));
}

function indent(id) {
  const at = locate(id);
  if (!at || at.index === 0) return announce(t('No hay un elemento anterior en este nivel para anidarlo.'));
  const target = at.list[at.index - 1];
  if (at.depth + height(at.item) > limits.depth) return announce(t('Como máximo {depth} niveles.', { depth: limits.depth }));
  at.list.splice(at.index, 1);
  target.children.push(at.item);
  changed(t('{nombre}: dentro de «{destino}»', { nombre: at.item.label || t('Elemento'), destino: target.label }));
}

function outdent(id) {
  const at = locate(id);
  if (!at || !at.parent) return;
  const parentAt = locate(at.parent.id);
  at.list.splice(at.index, 1);
  parentAt.list.splice(parentAt.index + 1, 0, at.item);
  changed(t('{nombre}: un nivel más arriba', { nombre: at.item.label || t('Elemento') }));
}

function remove(id) {
  const at = locate(id);
  if (!at) return;
  if (at.item.children.length && !confirm(t('¿Quitar «{nombre}» y sus {children} elementos interiores?', { nombre: at.item.label, children: count(at.item.children) }))) return;
  const order = flat();
  const next = order[order.indexOf(id) + 1 + count(at.item.children)] ?? order[order.indexOf(id) - 1] ?? null;
  at.list.splice(at.index, 1);
  state.selected = next;
  changed(`${at.item.label || 'Elemento'} quitado`);
}

/** Mueve un elemento antes, después o dentro de otro (arrastrar y soltar). */
function place(id, targetId, where) {
  if (id === targetId) return false;
  const at = locate(id);
  const target = locate(targetId);
  if (!at || !target || contains(at.item, targetId)) return false;
  const depth = where === 'inside' ? target.depth + 1 : target.depth;
  if (depth + height(at.item) - 1 > limits.depth) { announce(t('Como máximo {depth} niveles.', { depth: limits.depth })); return false; }
  at.list.splice(at.index, 1);
  const dest = locate(targetId);
  if (where === 'inside') dest.item.children.push(at.item);
  else dest.list.splice(dest.index + (where === 'after' ? 1 : 0), 0, at.item);
  state.selected = id;
  changed(`${at.item.label || 'Elemento'} movido`);
  return true;
}

function add(type) {
  if (count(state.items) >= limits.items) return announce(t('Un menú admite como máximo {items} elementos.', { items: limits.items }));
  const item = { id: uid(), type, label: type === 'heading' ? t('Encabezado') : '', children: [] };
  if (type === 'page') item.page_id = null;
  if (type === 'link') Object.assign(item, { url: 'https://', new_tab: false });
  const at = state.selected && locate(state.selected);
  if (at) at.list.splice(at.index + 1, 0, item);
  else state.items.push(item);
  state.selected = item.id;
  changed();
  root.querySelector('#me-label')?.focus();
}

// ---------------------------------------------------------------- Interfaz

const h = (tag, attrs = {}, ...kids) => {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') el.className = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (v === true) el.setAttribute(k, '');
    else if (v !== false && v != null) el.setAttribute(k, v);
  }
  kids.flat().forEach((k) => k != null && el.append(k));
  return el;
};

const live = h('p', { class: 'sr-only', 'aria-live': 'polite' });
function announce(text) { live.textContent = ''; setTimeout(() => { live.textContent = text; }, 30); }

const TYPE = { page: t('Página'), link: t('Enlace'), heading: t('Encabezado') };

function describe(item) {
  if (item.type === 'page') {
    const p = pages.get(item.page_id);
    return p ? '/' + p.slug + (p.published ? '' : t(' · borrador (no se mostrará)')) : t('sin página');
  }
  return item.type === 'link' ? item.url : t('agrupa un submenú');
}

/** Errores del servidor por ruta (items.0.children.1.url) → id del elemento. */
function errorsById() {
  const out = {};
  for (const [path, message] of Object.entries(state.errors)) {
    const m = path.match(/^items((?:\.\d+(?:\.children)?)*)\.?(\w+)?$/);
    if (!m) continue;
    let list = state.items; let item = null;
    for (const part of m[1].split('.').filter(Boolean)) {
      if (part === 'children') { list = item?.children ?? []; continue; }
      item = list[Number(part)];
    }
    if (item) (out[item.id] ??= []).push(message);
  }
  return out;
}

function row(item, depth, errs) {
  const selected = state.selected === item.id;
  const btn = (label, text, fn, disabled = false) => h('button', { type: 'button', class: 'btn btn-xs btn-ghost', 'aria-label': label, title: label, disabled, onclick: (e) => { e.stopPropagation(); state.selected = item.id; fn(); } }, text);
  const at = locate(item.id);
  const li = h('li', { role: 'treeitem', 'aria-level': depth, 'aria-selected': selected ? 'true' : 'false', 'aria-expanded': item.children.length ? 'true' : false,
    'data-id': item.id, tabindex: selected || (!state.selected && depth === 1 && at.index === 0) ? '0' : '-1', class: errs[item.id] ? 'has-error' : '' },
  h('div', { class: 'me-row' + (selected ? ' is-selected' : '') },
    h('span', { class: 'me-handle', 'aria-hidden': 'true', title: t('Arrastrar para mover'), 'data-handle': item.id }, '⠿'),
    h('span', { class: 'me-text' }, h('strong', {}, item.label || t('(sin texto)')), h('small', {}, describe(item))),
    h('span', { class: 'pill pill-info' }, TYPE[item.type]),
    h('span', { class: 'me-actions' },
      btn(t('Subir'), '↑', () => moveBy(item.id, -1), at.index === 0),
      btn(t('Bajar'), '↓', () => moveBy(item.id, 1), at.index === at.list.length - 1),
      btn(t('Sacar un nivel'), '←', () => outdent(item.id), !at.parent),
      btn(t('Meter dentro del anterior'), '→', () => indent(item.id), at.index === 0),
      btn(t('Quitar'), '✕', () => remove(item.id)))),
  errs[item.id] ? h('p', { class: 'me-error' }, errs[item.id].join(' ')) : null,
  item.children.length ? h('ul', { role: 'group' }, item.children.map((c) => row(c, depth + 1, errs))) : null);
  li.addEventListener('click', (e) => { e.stopPropagation(); if (state.selected !== item.id) { state.selected = item.id; render(); } });
  return li;
}

function sidePanel() {
  const at = state.selected && locate(state.selected);
  if (!at) return h('section', { class: 'panel me-side' }, h('p', { class: 'muted' }, t('Selecciona un elemento para editarlo, o añade uno nuevo.')));
  const item = at.item;
  const set = (key, value, rerender = true) => { item[key] = value; state.dirty = true; if (rerender) render(); else renderTreeOnly(); };
  const fields = [
    h('div', { class: 'field' }, h('label', { for: 'me-label' }, t('Texto')),
      h('input', { id: 'me-label', value: item.label, maxlength: limits.label, required: true, oninput: (e) => set('label', e.target.value, false) })),
  ];
  if (item.type === 'page') {
    const filter = h('input', { id: 'me-page-q', type: 'search', placeholder: t('Buscar página…'), 'aria-label': t('Buscar página') });
    const select = h('select', { id: 'me-page', size: 8, onchange: (e) => {
      const p = pages.get(Number(e.target.value));
      if (p && !item.label.trim()) item.label = p.title.slice(0, limits.label);
      set('page_id', p ? p.id : null);
    } });
    const fill = () => {
      const q = filter.value.trim().toLowerCase();
      select.replaceChildren(...config.pages.filter((p) => !q || p.title.toLowerCase().includes(q) || p.slug.includes(q))
        .map((p) => h('option', { value: p.id, selected: p.id === item.page_id }, `${p.title} — /${p.slug}` + (p.published ? '' : ' ' + t('(borrador)')))));
    };
    filter.addEventListener('input', fill);
    fill();
    fields.push(h('div', { class: 'field' }, h('label', { for: 'me-page' }, t('Página')), filter, select,
      h('small', { class: 'muted' }, t('Si cambias la dirección de la página, el menú la sigue. Las páginas sin publicar no se muestran.'))));
  } else if (item.type === 'link') {
    fields.push(
      h('div', { class: 'field' }, h('label', { for: 'me-url' }, t('Dirección')),
        h('input', { id: 'me-url', value: item.url, maxlength: limits.url, inputmode: 'url', spellcheck: 'false', list: links.length ? 'me-links' : null, oninput: (e) => {
          const url = e.target.value.trim();
          // Una sugerencia elegida (V5-b) pone también su texto si aún no hay.
          const hit = links.find((l) => l.url === url);
          if (hit && !item.label.trim()) {
            item.label = hit.label.slice(0, limits.label);
            const label = document.getElementById('me-label');
            if (label) label.value = item.label;
          }
          set('url', url, false);
        } }),
        links.length ? h('datalist', { id: 'me-links' }, links.map((l) => h('option', { value: l.url }, l.label))) : null,
        h('small', { class: 'muted' }, links.length
          ? t('https://…, mailto:…, tel:…, una ruta (/contacto) o un ancla (#seccion). Al escribir se sugieren el blog, las noticias y sus categorías.')
          : t('https://…, mailto:…, tel:…, una ruta (/contacto) o un ancla (#seccion).'))),
      h('label', { class: 'check' }, h('input', { type: 'checkbox', checked: item.new_tab, onchange: (e) => set('new_tab', e.target.checked) }), t(' Abrir en una pestaña nueva')));
  } else {
    fields.push(h('p', { class: 'muted small' }, t('Un encabezado no enlaza a ningún sitio: sirve para agrupar un submenú (añade elementos y mételos dentro con →).')));
  }
  return h('section', { class: 'panel me-side', 'aria-label': t('Elemento seleccionado') }, h('h2', {}, TYPE[item.type]), ...fields);
}

let treeHost;
function renderTreeOnly() {
  const errs = errorsById();
  const tree = state.items.length
    ? h('ul', { class: 'me-tree', role: 'tree', 'aria-label': t('Elementos del menú') }, state.items.map((it) => row(it, 1, errs)))
    : h('p', { class: 'muted' }, t('El menú está vacío: añade una página, un enlace o un encabezado.'));
  treeHost.replaceChildren(tree);
  status();
}

const statusEl = h('span', { class: 'muted small', 'aria-live': 'polite' });
const saveBtn = h('button', { type: 'button', id: 'me-save-btn', class: 'btn', onclick: save }, t('Guardar'));

function editName() {
  state.editingName = true;
  render();
  const input = root.querySelector('#me-name');
  input?.focus();
  input?.select();
}

function cancelName() {
  state.name = state.savedName;
  state.editingName = false;
  render();
  root.querySelector('#me-edit-name')?.focus();
}
function status() {
  saveBtn.disabled = state.saving;
  saveBtn.classList.toggle('is-busy', state.saving);
  statusEl.textContent = state.saving ? t('Guardando…') : state.dirty ? t('Cambios sin guardar') : t('Guardado');
}

function render() {
  const focusInside = document.activeElement?.closest?.('[role="treeitem"]');
  const keepField = document.activeElement?.id;
  const general = Object.entries(state.errors).filter(([k]) => !k.startsWith('items.')).map(([, m]) => m);
  treeHost = h('div', { class: 'me-tree-host' });
  root.replaceChildren(...[
    live,
    h('div', { class: 'me-head panel' },
      h('div', { class: 'field' }, h('label', { for: 'me-name' }, t('Nombre del menú')),
        h('input', { id: 'me-name', value: state.name, maxlength: 100, readonly: !state.editingName, class: state.editingName ? '' : 'is-locked',
          'aria-describedby': state.editingName ? 'me-name-hint' : false,
          oninput: (e) => { state.name = e.target.value; state.dirty = true; status(); },
          onkeydown: (e) => {
            if (!state.editingName) return;
            if (e.key === 'Enter') { e.preventDefault(); save(); }
            if (e.key === 'Escape') { e.preventDefault(); cancelName(); }
          } }),
        state.editingName ? h('small', { id: 'me-name-hint', class: 'muted' }, t('Intro o «Guardar» para guardarlo; Esc para cancelar.')) : null),
      h('div', { class: 'me-save' }, statusEl,
        state.editingName
          ? h('button', { type: 'button', class: 'btn btn-ghost', onclick: cancelName }, t('Cancelar'))
          : h('button', { type: 'button', id: 'me-edit-name', class: 'btn btn-ghost', onclick: editName }, t('Editar nombre')),
        saveBtn)),
    general.length ? h('div', { class: 'alert alert-fail', role: 'alert' }, general.join(' ')) : null,
    h('div', { class: 'me-grid' },
      h('section', { class: 'panel me-tree-panel', 'aria-label': t('Estructura') },
        h('div', { class: 'me-toolbar' }, h('span', { class: 'muted small' }, t('Añadir:')),
          h('button', { type: 'button', class: 'btn btn-sm', onclick: () => add('page') }, t('+ Página')),
          h('button', { type: 'button', class: 'btn btn-sm btn-ghost', onclick: () => add('link') }, '+ Enlace'),
          h('button', { type: 'button', class: 'btn btn-sm btn-ghost', onclick: () => add('heading') }, '+ Encabezado')),
        treeHost,
        h('p', { class: 'muted small' }, t('Arrastra con ⠿ o usa el teclado: flechas para moverte, Alt+↑/↓ para reordenar, Alt+→/← para anidar o sacar, Supr para quitar y Ctrl+S para guardar. Máximo {depth} niveles y {items} elementos.', { depth: limits.depth, items: limits.items }))),
      sidePanel()),
  ].filter(Boolean));
  renderTreeOnly();
  if (focusInside && state.selected) root.querySelector(`[data-id="${state.selected}"]`)?.focus();
  else if (keepField && keepField !== 'me-label') root.querySelector('#' + keepField)?.focus();
}

// ---------------------------------------------------------------- Teclado

// Ctrl+S en toda la página (tras arrastrar, el foco puede no estar en el editor).
document.addEventListener('keydown', (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); save(); }
});

root.addEventListener('keydown', (e) => {
  const li = e.target.closest?.('[role="treeitem"]');
  if (!li || e.target !== li) return;
  const id = li.dataset.id;
  const order = flat();
  const go = (to) => { if (to) { state.selected = to; render(); root.querySelector(`[data-id="${to}"]`)?.focus(); } };
  const keys = {
    ArrowUp: () => (e.altKey ? moveBy(id, -1) : go(order[order.indexOf(id) - 1])),
    ArrowDown: () => (e.altKey ? moveBy(id, 1) : go(order[order.indexOf(id) + 1])),
    ArrowRight: () => e.altKey && indent(id),
    ArrowLeft: () => e.altKey && outdent(id),
    Home: () => go(order[0]),
    End: () => go(order[order.length - 1]),
    Delete: () => remove(id),
    Enter: () => root.querySelector('#me-label')?.focus(),
  };
  if (keys[e.key]) { e.preventDefault(); state.selected = id; keys[e.key](); root.querySelector(`[data-id="${state.selected}"]`)?.focus(); }
});

// ---------------------------------------------------------------- Arrastrar y soltar

let drag = null;
root.addEventListener('pointerdown', (e) => {
  const handle = e.target.closest?.('[data-handle]');
  if (!handle || e.button !== 0) return;
  e.preventDefault();
  drag = { id: handle.dataset.handle, pointer: e.pointerId, target: null, where: null };
  handle.setPointerCapture(e.pointerId);
  root.classList.add('is-dragging');
  root.querySelector(`[data-id="${drag.id}"]`)?.classList.add('is-dragged');
});
root.addEventListener('pointermove', (e) => {
  if (!drag || e.pointerId !== drag.pointer) return;
  clearMarks();
  const el = document.elementFromPoint(e.clientX, e.clientY)?.closest('.me-row');
  const li = el?.closest('[role="treeitem"]');
  if (!li || li.dataset.id === drag.id || li.closest(`[data-id="${drag.id}"]`)) { drag.target = null; return; }
  const r = el.getBoundingClientRect();
  const y = (e.clientY - r.top) / r.height;
  drag.target = li.dataset.id;
  drag.where = y < 0.3 ? 'before' : y > 0.7 ? 'after' : 'inside';
  el.classList.add('drop-' + drag.where);
});
const endDrag = (apply) => {
  if (!drag) return;
  const { id, target, where } = drag;
  drag = null;
  root.classList.remove('is-dragging');
  clearMarks();
  root.querySelectorAll('.is-dragged').forEach((n) => n.classList.remove('is-dragged'));
  if (apply && target) place(id, target, where);
};
root.addEventListener('pointerup', () => endDrag(true));
root.addEventListener('pointercancel', () => endDrag(false));
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && drag) endDrag(false); });
function clearMarks() { root.querySelectorAll('.drop-before, .drop-after, .drop-inside').forEach((n) => n.classList.remove('drop-before', 'drop-after', 'drop-inside')); }

// ---------------------------------------------------------------- Guardar

async function save() {
  if (state.saving) return;
  state.saving = true;
  status();
  try {
    const res = await fetch(config.save, {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': config.csrf },
      body: JSON.stringify({ name: state.name, items: state.items, revision: state.revision }),
    });
    const data = await res.json().catch(() => ({}));
    if (res.ok) {
      Object.assign(state, { items: data.items, revision: data.revision, dirty: false, errors: {}, editingName: false, savedName: state.name });
      announce(t('Menú guardado'));
    } else {
      state.errors = res.status === 422 ? data.errors ?? { menu: data.error } : { menu: data.error ?? t('No se pudo guardar.') };
      announce(Object.values(state.errors)[0] ?? t('No se pudo guardar.'));
    }
  } catch {
    state.errors = { menu: t('Sin conexión con el servidor: los cambios siguen aquí, vuelve a intentarlo.') };
  } finally {
    state.saving = false;
    render();
  }
}

window.addEventListener('beforeunload', (e) => { if (state.dirty) { e.preventDefault(); e.returnValue = ''; } });

render();
