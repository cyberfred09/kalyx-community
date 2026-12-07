// KALYX · Editor visual (L2) · Punto de entrada. Diseño: docs/diseno/editor-visual.md.
import { h, clear, announce, debounce } from './dom.js';
import { Store } from './state.js';
import { Api, ApiError } from './api.js';
import { Canvas } from './canvas.js';
import { Inspector } from './inspector.js';
import { Tree } from './tree.js';
import { DragDrop } from './dnd.js';
import { InlineEditor } from './inline.js';
import { bindPanels } from './panels.js';
import { MediaLibrary } from './media.js';
import { bindTranslate, translateBlock, blockLanguages } from './translate.js';
import { availablePresets, TABLE_LIMITS } from './presets.js';
import { nodeLabel, REGION_LABELS } from './labels.js';
import * as ops from './ops.js';
import { partToDoc, docToPart, partRootId, docPath } from './part.js';
import { t } from '../i18n.js';

const config = JSON.parse(document.getElementById('k-editor-config').textContent);
const $ = (id) => document.getElementById(id);
const api = new Api(config);

// Modo del editor: una página (borrador con revisiones) o una parte reutilizable (E4: sin borrador,
// bloqueo optimista por structure_hash). El resto del editor trabaja siempre con un documento de página.
const PART = config.mode === 'part';
// Modo artículo (v5): el cuerpo de una entrada o noticia. Tiene la forma de una parte (solo la columna
// central) pero se guarda como las páginas: revisiones del borrador con bloqueo optimista.
const POST = config.mode === 'post';
const mode = PART ? {
  recoveryKey: `kalyx:editor:part:${config.partId}`,
  rootRef: config.region === 'sidebar' ? { type: 'sidebar', id: partRootId('sidebar') } : { type: 'region', key: config.region },
  fromServer: (data) => ({ doc: partToDoc(data.structure, config.region), revision: data.structure_hash }),
  toServer: (doc) => docToPart(doc, config.region),
  errorPath: (path) => docPath(path, config.region),
  savedRevision: (result) => result.structure_hash,
  conflictRevision: (body) => body.current_hash,
  revisionLabel: () => 'guardada',
  savedMessage: (result) => (result.unchanged ? t('Sin cambios que guardar.')
    : (config.isDefault
      ? t('{n, plural, one {Parte guardada: ya se ve en 1 página (y en todas las que heredan la de por defecto).} other {Parte guardada: ya se ve en {n} páginas (y en todas las que heredan la de por defecto).}}', { n: result.usage })
      : t('{n, plural, one {Parte guardada: ya se ve en 1 página.} other {Parte guardada: ya se ve en {n} páginas.}}', { n: result.usage }))),
  saveNote: () => undefined,
} : POST ? {
  recoveryKey: `kalyx:editor:post:${config.postId}`,
  rootRef: { type: 'region', key: 'center_body' },
  fromServer: (data) => ({ doc: partToDoc(data.structure, 'center_body'), revision: data.revision_id }),
  toServer: (doc) => docToPart(doc, 'center_body'),
  errorPath: (path) => docPath(path, 'center_body'),
  savedRevision: (result) => result.revision_id,
  conflictRevision: (body) => body.current_revision_id,
  revisionLabel: (rev) => t('revisión #{rev}', { rev }),
  savedMessage: (result) => (result.unchanged ? t('Sin cambios que guardar.') : t('Guardado en el borrador (revisión #{revision_id}).', { revision_id: result.revision_id })),
  saveNote: (overwrite) => (overwrite ? /* @t */ 'Editor visual (sobrescribe otra versión)' : /* @t */ 'Editor visual'),
} : {
  recoveryKey: `kalyx:editor:page:${config.pageId}`,
  rootRef: { type: 'region', key: 'center_body' },
  fromServer: (data) => ({ doc: data.structure, revision: data.revision_id }),
  toServer: (doc) => doc,
  errorPath: (path) => path,
  savedRevision: (result) => result.revision_id,
  conflictRevision: (body) => body.current_revision_id,
  revisionLabel: (rev) => t('revisión #{rev}', { rev }),
  savedMessage: (result) => (result.unchanged ? t('Sin cambios que guardar.') : t('Guardado en el borrador (revisión #{revision_id}).', { revision_id: result.revision_id })),
  // Se guarda en español (la clave): el historial la traduce al idioma de quien lo mira.
  saveNote: (overwrite) => (overwrite ? /* @t */ 'Editor visual (sobrescribe otra versión)' : /* @t */ 'Editor visual'),
};
const RECOVERY_KEY = mode.recoveryKey;

const state = { widgets: {}, styleSchema: null, store: null, canvas: null, inspector: null, tree: null, dnd: null, saving: false, clipboard: null };
const BP_NOTES = {
  md: t('Editando tablet (≤ 1024 px): los cambios de estilo y tamaño solo se aplican a pantallas de ese ancho o menores.'),
  sm: t('Editando móvil (≤ 640 px): los cambios de estilo y tamaño solo se aplican a pantallas de ese ancho o menores.'),
};

// ------------------------------------------------------------------ Arranque

async function boot() {
  let data;
  try {
    data = await api.load();
  } catch (e) {
    const info = { estado: e.status ?? t('red'), error: e.message };
    return fatal(PART ? t('No se pudo cargar la parte ({estado}). {error}', info)
      : (POST ? t('No se pudo cargar el contenido ({estado}). {error}', info) : t('No se pudo cargar la página ({estado}). {error}', info)));
  }
  for (const w of data.widgets) state.widgets[w.name] = w;
  state.styleSchema = data.style_schema;
  if (PART) {
    config.usage = data.usage;
    config.isDefault = data.is_default;
  }

  const loaded = mode.fromServer(data);
  const store = (state.store = new Store(loaded.doc, { revision: loaded.revision }));
  const rootId = PART ? partRootId(config.region) : null;
  const labelFor = (id) => (PART && id === rootId ? config.title : nodeLabel(store.doc, id, state.widgets, config.parts));
  // Enlaces a las partes desde el editor de páginas: a su editor visual, solo con layout.manage (si no, null).
  const partUrl = (id) => (id ? (config.partEditor ? `${config.partEditor}${id}/editor` : null) : config.partsIndex);

  state.canvas = new Canvas({
    stage: $('ed-stage'), frame: $('ed-frame'), overlay: $('ed-overlay'), base: config.base, labelFor,
    // E9: Ctrl+clic añade/quita y Shift+clic amplía entre hermanos.
    onPick: (hit, mods = {}) => {
      if (hit && mods.toggle) store.toggle(hit.id);
      else if (hit && mods.range) store.extend(hit.id);
      else store.select(hit ? hit.id : null);
    },
    // Doble clic: edición directa del texto en el lienzo si el widget la admite (ADR-0023); si no, el inspector.
    onActivate: (hit) => {
      store.select(hit.id);
      if (hit.locked === null && state.inline.start(hit.id, hit.point)) return;
      focusInspector();
    },
  });
  state.inline = new InlineEditor({
    canvas: state.canvas, store, widgets: state.widgets,
    onCommit: (id, prop, value) => store.commit(ops.update(store.doc, id, (n) => { n.props[prop] = value; }), { merge: `${id}:props.${prop}`, source: 'inline' }),
    onEnd: () => { state.inspector.render(); updateHandles(); renderNow(); },
    onSave: () => save(),
    warn: (message) => toast(message, 'warn'),
  });
  // Biblioteca de medios (L3a): sin media.upload, config.media es null y no se puede elegir ni subir.
  state.media = new MediaLibrary({ config: config.media || null, csrf: config.csrf, openDialog, dialog: $('ed-dialog') });
  state.inspector = new Inspector($('ed-inspector-body'), {
    media: state.media,
    base: config.base,
    store, widgets: state.widgets, styleSchema: state.styleSchema, parts: config.parts, partUrl, fontsBase: config.fonts, typography: config.typography || {},
    part: PART ? { region: config.region, rootId, name: config.title, usage: config.usage, isDefault: config.isDefault } : null,
    warn: (message) => toast(message, 'warn'),
    // «Traducir este bloque» (traducción asistida): solo en una traducción con el módulo activo.
    translateBlock: config.translate?.block ? { languages: () => blockLanguages(config.translate), run: (node, from, to, provider) => translateBlock(config, store, node, from, to, provider, toast) } : null,
    // Contenido reservado (C12): solo con el módulo de membresías activo.
    membership: config.membership || null,
    actions: { group: groupSelection, ungroup: ungroupNode, duplicate: () => duplicateNode(), remove: () => removeNode(), selectLine },
  });
  state.tree = new Tree($('ed-tree'), {
    store, labelFor, partRoot: rootId,
    actions: { activate: focusInspector, remove: removeNode, duplicate: duplicateNode, shift: shiftNode },
  });

  state.dnd = new DragDrop({
    canvas: state.canvas, store, stage: $('ed-stage'), styleSchema: state.styleSchema, labelFor,
    onInsert: (node, pos) => insertAt(node, pos.ref, pos.index),
    onMove: moveNode,
    onMoveMany: moveNodes,
    onResize: resizeNode,
    onResizeSidebar: (id, width) => {
      store.commit(ops.update(store.doc, id, (n) => { n.width = width; }), { select: id });
      announce(t('Ancho del sidebar: {value} {unit}', { value: width.value, unit: width.unit }));
    },
    warn: (message) => toast(message, 'warn'),
  });

  buildPalette();
  bindToolbar();
  bindKeyboard();
  bindFileDrop();

  store.subscribe((change) => {
    if (change.type === 'doc') {
      scheduleRender();
      saveRecovery();
      // Lo escrito en el inspector o en el lienzo no redibuja el formulario que se está usando.
      if (change.source !== 'inspector' && change.source !== 'inline') state.inspector.render();
    }
    if (change.type === 'select' || change.type === 'breakpoint') state.inspector.render();
    if (change.type === 'breakpoint') {
      state.canvas.setBreakpoint(store.breakpoint);
      const note = $('ed-bp-note');
      note.hidden = !BP_NOTES[store.breakpoint];
      note.textContent = BP_NOTES[store.breakpoint] || '';
    }
    if (change.type === 'select' || change.type === 'doc') state.canvas.select(store.selected, store.selection);
    // Ctrl/Shift+clic: cuántos quedan seleccionados (o cuál, si vuelve a ser uno), para lectores de pantalla.
    if (change.multi) announce(store.multi ? t('{n} elementos seleccionados', { n: store.selection.length }) : t('Seleccionado: {selected}', { selected: labelFor(store.selected) }));
    if (['select', 'breakpoint', 'doc'].includes(change.type)) updateHandles();
    state.tree.render();
    updateToolbar();
  });

  await state.canvas.ready();
  if (PART) {
    // El marco no ejecuta scripts: el editor solo marca el modo para que su CSS rotule el centro.
    state.canvas.doc.body.dataset.kMode = 'part';
    store.select(rootId);
  }
  state.tree.render();
  state.inspector.render();
  updateToolbar();
  await renderNow();
  offerRecovery(loaded.revision);
  document.body.classList.remove('is-loading');
}

function fatal(message) {
  document.body.classList.remove('is-loading');
  clear($('ed-status')).append(h('span', { class: 'ed-status-fail' }, message));
}

// ------------------------------------------------------------------ Renderizado del lienzo (servidor, ADR-0018)

async function renderNow() {
  const { store } = state;
  if (state.inline?.active) return; // mientras se escribe en el lienzo no se sustituye su HTML (al terminar, sí)
  const doc = store.doc;
  setStatus(t('Actualizando…'), 'busy');
  try {
    const result = await api.render(mode.toServer(doc), store.breakpoint);
    if (doc !== store.doc) return; // llegó tarde: ya hay otro render en camino
    const errors = mapErrors(result.errors, doc);
    store.errors = errors;
    state.canvas.apply(result, new Set(errors.map((e) => e.id).filter(Boolean)));
    state.canvas.select(store.selected, store.selection);
    updateHandles();
    state.tree.render();
    showErrors(errors);
    updateToolbar();
  } catch (e) {
    if (e.name === 'AbortError') return;
    if (e instanceof ApiError && e.status === 429) {
      setStatus(t('Demasiadas actualizaciones seguidas: reintentando…'), 'warn');
      setTimeout(scheduleRender, 3000);
      return;
    }
    setStatus(t('No se pudo actualizar el lienzo: {error}', { error: e.message }), 'fail');
  }
}
const scheduleRender = debounce(renderNow, 150);

/** Errores del servidor con su ruta en el documento del editor y el id del nodo afectado. */
function mapErrors(list, doc) {
  return (list || []).map((e) => {
    const path = mode.errorPath(e.path);
    return { ...e, path, id: ops.nodeIdAtPath(doc, path) };
  });
}

function showErrors(errors) {
  const box = clear($('ed-errors'));
  box.hidden = errors.length === 0;
  if (!errors.length) return;
  box.append(h('strong', {}, t('{n, plural, one {1 problema} other {{n} problemas}} (no se puede guardar hasta corregirlos):', { n: errors.length })));
  box.append(h('ul', {}, ...errors.slice(0, 20).map((e) => h('li', {},
    h('button', { type: 'button', class: 'ed-link', onclick: () => e.id && state.store.select(e.id) }, e.id ? nodeLabel(state.store.doc, e.id, state.widgets, config.parts) : e.path),
    ' — ', e.message))));
}

// ------------------------------------------------------------------ Paleta (arrastrar o pulsar, E8)

// Plantillas que piden opciones antes de insertarse (p. ej. la tabla): mientras se arrastran se usa
// un Space vacío de muestra; al soltar o pulsar se abre su cuadro y se inserta el resultado.
const pendingAsk = new WeakMap();

function buildPalette() {
  const root = clear($('ed-palette'));
  const item = (label, make, ask = null) => {
    const button = h('button', { type: 'button', class: 'ed-pal', title: t('Arrástralo al lienzo o pulsa para insertarlo junto a la selección') }, label);
    const dragMake = ask ? (taken) => {
      const placeholder = ops.createSpace(taken);
      pendingAsk.set(placeholder, { ask, make });
      return placeholder;
    } : make;
    button.addEventListener('click', () => {
      if (state.dnd.consumeDrag()) return;
      const { ref, index } = insertionPoint(state.store.doc, state.store.selected);
      if (ask) askOptions(ask, (options) => insertAt(make(ops.collectIds(state.store.doc), options), ref, index));
      else insertAt(make(ops.collectIds(state.store.doc)), ref, index);
    });
    state.dnd.bindPaletteItem(button, dragMake, label);
    return button;
  };
  const presets = availablePresets(state.widgets);
  const presetItem = (p) => item(p.label, (taken, options) => p.make({ taken, widgets: state.widgets, options }), p.ask);
  const lists = presets.filter((p) => p.group === 'lists');
  root.append(
    h('p', { class: 'ed-pal-title' }, t('Contenedores y plantillas')),
    ...presets.filter((p) => !p.group).map(presetItem),
    lists.length ? h('p', { class: 'ed-pal-title' }, t('Listas')) : null,
    ...lists.map(presetItem),
    h('p', { class: 'ed-pal-title' }, t('Widgets')),
    ...Object.values(state.widgets).map((w) => item(w.label, (taken) => ops.createWidget(w.name, w.props_schema, taken))),
  );
}

/** Dónde insertar sin arrastrar: dentro de un Space, después de un widget o al final de una región. */
function insertionPoint(doc, sel) {
  const found = sel ? ops.locate(doc, sel) : null;
  if (found && found.node.type === 'space') return { ref: { type: 'space', id: sel }, index: Infinity };
  if (found) return { ref: found.parentRef, index: found.index + 1 };
  if (sel && ops.findSidebar(doc, sel) && ops.listOf(doc, { type: 'sidebar', id: sel })) return { ref: { type: 'sidebar', id: sel }, index: Infinity };
  if (sel && REGION_LABELS[sel] && ops.listOf(doc, { type: 'region', key: sel })) return { ref: { type: 'region', key: sel }, index: Infinity };
  return { ref: mode.rootRef, index: Infinity };
}

function insertNode(node) {
  const { ref, index } = insertionPoint(state.store.doc, state.store.selected);
  insertAt(node, ref, index);
}

function insertAt(node, ref, index) {
  const { store } = state;
  const pending = pendingAsk.get(node);
  if (pending) {
    // Soltado desde la paleta: primero sus opciones, luego el nodo de verdad en ese mismo sitio.
    pendingAsk.delete(node);
    return askOptions(pending.ask, (options) => insertAt(pending.make(ops.collectIds(store.doc), options), ref, index));
  }
  try {
    const result = ops.insert(store.doc, ref, node, index);
    store.commit(result.doc, { select: result.id });
    announce(t('{widgets} añadido', { widgets: nodeLabel(store.doc, result.id, state.widgets) }));
    askMedia(node);
  } catch (e) {
    toast(e.message, 'warn');
  }
}

/**
 * Un widget de medios recién insertado sin archivo abre directamente la biblioteca: un medio
 * (imagen, vídeo) o varios a la vez (galería, banner).
 */
function askMedia(node) {
  if (node.type !== 'widget' || !state.media.enabled) return;
  const schema = Object.entries(state.widgets[node.widget]?.props_schema || {});
  const single = schema.find(([k, d]) => d.type === 'media' && node.props[k] === undefined);
  const list = schema.find(([k, d]) => d.type === 'list' && (node.props[k] ?? []).length === 0 && Object.values(d.item).some((i) => i.type === 'media'));
  const done = (mutate) => {
    if (!ops.locate(state.store.doc, node.id)) return;
    state.store.commit(ops.update(state.store.doc, node.id, mutate), { select: node.id });
  };
  if (list) {
    const [prop, def] = list;
    const [mediaKey, mediaDef] = Object.entries(def.item).find(([, d]) => d.type === 'media');
    const blank = Object.fromEntries(Object.entries(def.item).filter(([, d]) => 'default' in d).map(([k, d]) => [k, structuredClone(d.default)]));
    state.media.pick({ kinds: mediaDef.kinds, multiple: true }).then((ids) => {
      if (ids.length) done((n) => { n.props[prop] = ids.slice(0, def.max ?? 50).map((id) => ({ ...blank, [mediaKey]: id })); });
    });
  } else if (single && single[0] === 'media') {
    const [prop, def] = single;
    state.media.pick({ kinds: def.kinds }).then((id) => { if (id !== null) done((n) => { n.props[prop] = id; }); });
  }
}

// ------------------------------------------------------------------ Soltar archivos del escritorio (L3a)

function bindFileDrop() {
  const overlay = $('ed-overlay');
  const isFiles = (e) => Array.from(e.dataTransfer?.types || []).includes('Files');
  const canDrop = () => state.media.enabled && state.widgets.image;
  let sample = null;
  // Fuera del lienzo, soltar un archivo no debe abrirlo en la pestaña (se perderían los cambios).
  for (const type of ['dragover', 'drop']) {
    window.addEventListener(type, (e) => { if (isFiles(e) && !e.defaultPrevented) e.preventDefault(); });
  }
  overlay.addEventListener('dragover', (e) => {
    if (!isFiles(e)) return;
    e.preventDefault();
    if (!canDrop()) { e.dataTransfer.dropEffect = 'none'; return; }
    e.dataTransfer.dropEffect = 'copy';
    sample ??= ops.createWidget('image', state.widgets.image.props_schema, new Set());
    state.dnd.externalTarget(e.clientX, e.clientY, sample);
  });
  overlay.addEventListener('dragleave', () => state.canvas.showIndicator(null));
  overlay.addEventListener('drop', async (e) => {
    if (!isFiles(e)) return;
    e.preventDefault();
    const files = Array.from(e.dataTransfer.files || []);
    const pos = canDrop() ? (state.dnd.externalTarget(e.clientX, e.clientY, sample) ?? insertionPoint(state.store.doc, state.store.selected)) : null;
    state.canvas.showIndicator(null);
    if (!pos) return toast(t('Para subir archivos necesitas el permiso de Medios.'), 'warn');
    const uploaded = [];
    for (const file of files) {
      setStatus(t('Subiendo «{nombre}»…', { nombre: file.name }), 'busy');
      try {
        uploaded.push(await state.media.upload(file));
      } catch (err) {
        toast(err.message, 'warn');
      }
    }
    updateToolbar();
    if (!uploaded.length) return;
    const { store } = state;
    const taken = ops.collectIds(store.doc);
    const nodes = uploaded.map((m) => {
      const w = ops.createWidget('image', state.widgets.image.props_schema, taken);
      w.props.media = m.id;
      return w;
    });
    try {
      const result = ops.insertMany(store.doc, pos.ref, nodes, pos.index);
      store.commit(result.doc, { select: result.ids });
      announce(nodes.length === 1 ? t('Imagen añadida') : t('{n} imágenes añadidas', { n: nodes.length }));
    } catch (err) {
      toast(err.message, 'warn');
    }
  });
}

function moveNode(id, pos) {
  const { store } = state;
  try {
    store.commit(ops.move(store.doc, id, pos.ref, pos.index), { select: id });
    announce(t('Elemento movido'));
  } catch (e) {
    toast(e.message, 'warn');
  }
}

function moveNodes(ids, pos) {
  const { store } = state;
  try {
    store.commit(ops.moveMany(store.doc, ids, pos.ref, pos.index), { select: ids });
    announce(t('{n} elementos movidos', { n: ids.length }));
  } catch (e) {
    toast(e.message, 'warn');
  }
}

/** Asas de redimensionado: ancho y alto mínimo del punto de corte activo (E5), o ancho de un sidebar. */
function resizeNode(id, values) {
  const { store } = state;
  const bp = store.breakpoint;
  let doc = ops.update(store.doc, id, (n) => {
    for (const [prop, value] of Object.entries(values)) ops.setProp(n, bp, 'style', prop, value);
  });
  // Alto en una rejilla o fila que estira a sus hijos: la fila entera crecería con él. Para que cada
  // columna tenga su propio alto, el contenedor pasa a alinear arriba (en el mismo paso de deshacer).
  const parentId = values.min_height ? stretchingParent(doc, id, bp) : null;
  if (parentId) doc = ops.update(doc, parentId, (n) => ops.setProp(n, bp, 'layout', 'align', 'start'));
  store.commit(doc, { select: id });
  announce(Object.entries(values).map(([p, v]) => `${p === 'width' ? 'Ancho' : 'Alto mínimo'}: ${v.value} ${v.unit}`).join(', '));
  if (parentId) {
    toast(t('Para que cada columna tenga su propio alto, su contenedor ahora alinea arriba. Para volver a igualar alturas: selecciona el contenedor → Disposición → Alinear → Estirar.'), 'ok');
  }
}

/** Id del Space padre si coloca a sus hijos en fila o rejilla y los estira en el punto de corte activo. */
function stretchingParent(doc, id, bp) {
  const parentRef = ops.locate(doc, id)?.parentRef;
  if (parentRef?.type !== 'space') return null;
  const parent = ops.locate(doc, parentRef.id).node;
  const display = ops.effectiveValue(parent, bp, 'layout', 'display');
  const inRow = display === 'grid' || (display === 'flex' && ops.effectiveValue(parent, bp, 'layout', 'direction') === 'row');
  const align = ops.effectiveValue(parent, bp, 'layout', 'align');
  return inRow && (align === undefined || align === 'stretch') ? parent.id : null;
}

function updateHandles() {
  const { store, canvas } = state;
  if (state.inline?.active || store.multi) return canvas.setHandles([]);
  const id = store.selected;
  let kinds = [];
  if (id && ops.locate(store.doc, id)) kinds = ['e', 's', 'se'];
  else if (id && store.breakpoint === 'lg' && !PART) { // en una parte, el ancho del sidebar lo decide cada página
    const sb = ops.findSidebar(store.doc, id);
    if (sb) kinds = [sb.side === 'left' ? 'e' : 'w'];
  }
  canvas.setHandles(kinds);
}

/** Cuadros de opciones de las plantillas que las piden. */
function askOptions(kind, done) {
  if (kind === 'table') tableDialog(done);
}

/** Cuadro «Tabla»: filas, columnas, encabezado, bordes y celdas con texto. */
function tableDialog(done) {
  const dlg = $('ed-dialog');
  const [rMin, rMax] = TABLE_LIMITS.rows;
  const [cMin, cMax] = TABLE_LIMITS.cols;
  const num = (id, label, value, min, max) => h('div', { class: 'field' },
    h('label', { for: id }, label), h('input', { id, type: 'number', min, max, step: 1, value, required: true, class: 'ed-num' }));
  const check = (id, label, on) => h('label', { class: 'ed-check' }, h('input', { id, type: 'checkbox', checked: on }), label);
  const summary = h('p', { class: 'hint', 'aria-live': 'polite' });
  const form = h('form', { method: 'dialog', class: 'ed-table-form' },
    h('h2', {}, t('Insertar tabla')),
    h('p', { class: 'hint' }, t('Cada celda es un contenedor: puedes escribir en ella o soltar dentro cualquier widget. Luego podrás añadir o quitar filas y columnas desde el inspector.')),
    h('div', { class: 'ed-row' }, num('ed-t-rows', t('Filas'), 3, rMin, rMax), num('ed-t-cols', t('Columnas'), 3, cMin, cMax)),
    check('ed-t-head', t('Primera fila como encabezado'), true),
    check('ed-t-borders', t('Bordes entre celdas'), true),
    check('ed-t-fill', t('Celdas con texto listo para escribir'), true),
    summary,
    h('div', { class: 'button-row' },
      h('button', { type: 'submit', class: 'btn', value: 'ok' }, t('Insertar')),
      h('button', { type: 'button', class: 'btn btn-ghost', onclick: () => dlg.close() }, t('Cancelar'))));
  const read = () => {
    const clamp = (v, a, b) => Math.max(a, Math.min(b, Math.trunc(Number(v) || a)));
    return {
      rows: clamp(form.querySelector('#ed-t-rows').value, rMin, rMax),
      cols: clamp(form.querySelector('#ed-t-cols').value, cMin, cMax),
      header: form.querySelector('#ed-t-head').checked,
      borders: form.querySelector('#ed-t-borders').checked,
      fill: form.querySelector('#ed-t-fill').checked,
    };
  };
  const update = () => {
    const o = read();
    const added = 1 + o.rows * o.cols * (o.fill ? 2 : 1);
    const free = ops.MAX_NODES - ops.countNodes(state.store.doc);
    summary.textContent = t('{n} celdas · {added} elementos (quedan {free} de {max} en esta página).', { n: o.rows * o.cols, added, free, max: ops.MAX_NODES });
    summary.classList.toggle('ed-warn', added > free);
  };
  form.addEventListener('input', update);
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    dlg.close();
    done(read());
  });
  clear(dlg).append(form);
  update();
  openDialog(dlg);
  form.querySelector('#ed-t-rows').select();
}

// ------------------------------------------------------------------ Portapapeles interno (mover sin ratón, E8)

function copyNode(cut = false) {
  const ids = selectedNodes();
  if (!ids.length) return;
  state.clipboard = ids.map((id) => structuredClone(ops.locate(state.store.doc, id).node));
  const what = ids.length === 1 ? '' : ` (${ids.length} elementos)`;
  if (cut) {
    removeNode();
    announce(t('Cortado{what}. Selecciona el destino y pulsa Ctrl+V.', { what }));
  } else announce(t('Copiado{what}. Selecciona el destino y pulsa Ctrl+V.', { what }));
}

function pasteNode() {
  if (!state.clipboard?.length) return;
  const { store } = state;
  const taken = ops.collectIds(store.doc);
  const nodes = state.clipboard.map((n) => ops.withNewIds(n, taken));
  if (nodes.length === 1) return insertNode(nodes[0]);
  // Varios: detrás del último seleccionado (o dentro del Space seleccionado), en su orden.
  const last = store.multi ? store.selection[store.selection.length - 1] : store.selected;
  const { ref, index } = insertionPoint(store.doc, last);
  try {
    const result = ops.insertMany(store.doc, ref, nodes, index);
    store.commit(result.doc, { select: result.ids });
    announce(t('{n} elementos pegados', { n: nodes.length }));
  } catch (e) {
    toast(e.message, 'warn');
  }
}

// ------------------------------------------------------------------ Acciones

const isNode = (id) => id && ops.locate(state.store.doc, id);

/** Spaces y widgets seleccionados (E9): la selección múltiple, o el principal si es un nodo. */
function selectedNodes() {
  const { store } = state;
  if (store.multi) return store.selection.slice();
  return isNode(store.selected) ? [store.selected] : [];
}

/** Las acciones sobre `id` actúan sobre toda la selección si `id` forma parte de ella. */
const manyFor = (id) => (state.store.multi && state.store.selection.includes(id) ? state.store.selection.slice() : null);

/** Contenedor de un nodo como valor seleccionable (Space, sidebar o región). */
const refId = (ref) => (ref.type === 'region' ? ref.key : ref.id);

function removeNode(id = state.store.selected) {
  const { store } = state;
  const many = manyFor(id);
  if (many) {
    const parent = ops.locate(store.doc, many[0]).parentRef;
    store.commit(ops.removeMany(store.doc, many), { select: refId(parent) });
    return announce(t('{n} elementos eliminados. Ctrl+Z para deshacer.', { n: many.length }));
  }
  if (!isNode(id)) return;
  const parent = ops.locate(store.doc, id).parentRef;
  store.commit(ops.remove(store.doc, id), { select: parent.type === 'space' ? parent.id : parent.type === 'sidebar' ? parent.id : parent.key });
  announce(t('Elemento eliminado. Ctrl+Z para deshacer.'));
}

function duplicateNode(id = state.store.selected) {
  const many = manyFor(id);
  if (many) {
    try {
      const result = ops.duplicateMany(state.store.doc, many);
      state.store.commit(result.doc, { select: result.ids });
      announce(t('{n} elementos duplicados', { n: many.length }));
    } catch (e) {
      toast(e.message, 'warn');
    }
    return;
  }
  if (!isNode(id)) return;
  try {
    const result = ops.duplicate(state.store.doc, id);
    state.store.commit(result.doc, { select: result.id });
    announce(t('Elemento duplicado'));
  } catch (e) {
    toast(e.message, 'warn');
  }
}

function shiftNode(id = state.store.selected, delta) {
  const many = manyFor(id);
  if (!many && !isNode(id)) return;
  const next = many ? ops.shiftMany(state.store.doc, many, delta) : ops.shift(state.store.doc, id, delta);
  if (next !== state.store.doc) {
    state.store.commit(next);
    announce(delta < 0 ? t('Movido hacia arriba') : t('Movido hacia abajo'));
  }
}

/** Agrupa la selección en un contenedor nuevo (Ctrl+G). */
function groupSelection() {
  const ids = selectedNodes();
  if (!ids.length) return;
  try {
    const result = ops.group(state.store.doc, ids);
    state.store.commit(result.doc, { select: result.id });
    announce(t('{n, plural, one {Elemento agrupado} other {{n} elementos agrupados}} en un contenedor nuevo', { n: ids.length }));
  } catch (e) {
    toast(e.message, 'warn');
  }
}

/** Saca el contenido de un contenedor y lo quita (Ctrl+Shift+G). */
function ungroupNode(id = state.store.selected) {
  const found = isNode(id);
  if (state.store.multi || found?.node.type !== 'space') return;
  try {
    const result = ops.ungroup(state.store.doc, id);
    state.store.commit(result.doc, { select: result.ids.length ? result.ids : refId(found.parentRef) });
    announce(t('Contenedor deshecho: su contenido queda en su lugar'));
  } catch (e) {
    toast(e.message, 'warn');
  }
}

/** Selecciona la fila o la columna de una celda de tabla. */
function selectLine(id, axis) {
  const ids = ops.gridLine(state.store.doc, id, axis);
  if (!ids.length) return;
  state.store.selectMany(ids, id);
  announce(`${axis === 'row' ? 'Fila' : 'Columna'} seleccionada: ${ids.length} celdas`);
}

function focusInspector() {
  requestAnimationFrame(() => $('ed-inspector-body').querySelector('input, select, textarea, button')?.focus());
}

// ------------------------------------------------------------------ Guardado (ADR-0019)

async function save({ overwrite = null } = {}) {
  const { store } = state;
  if (state.saving) return;
  if (store.errors.length) {
    toast(t('Hay problemas pendientes: corrígelos antes de guardar.'), 'fail');
    $('ed-errors').scrollIntoView({ block: 'nearest' });
    return;
  }
  state.saving = true;
  updateToolbar();
  setStatus(t('Guardando…'), 'busy');
  const doc = store.doc;
  try {
    const result = await api.save(mode.toServer(doc), overwrite ?? store.revision, mode.saveNote(Boolean(overwrite)));
    store.markSaved(mode.savedRevision(result), doc);
    clearRecovery();
    if (PART && typeof result.usage === 'number') config.usage = result.usage;
    toast(mode.savedMessage(result), 'ok');
    announce(t('Guardado'));
  } catch (e) {
    if (e instanceof ApiError && e.status === 409) conflict(mode.conflictRevision(e.body));
    else if (e instanceof ApiError && e.status === 422) {
      const errors = mapErrors(e.body.errors, doc);
      store.setErrors(errors);
      showErrors(errors);
      toast(t('El servidor ha rechazado la estructura: revisa los problemas.'), 'fail');
    } else toast(t('No se pudo guardar: {error}', { error: e.message }), 'fail');
  } finally {
    state.saving = false;
    updateToolbar();
  }
}

function conflict(currentRevision) {
  saveRecovery.flush();
  dialog(t('Otra persona ha guardado una versión nueva'),
    PART ? t('Mientras editabas se guardó otra versión de esta parte. Tus cambios siguen a salvo en este navegador.')
      : t('Mientras editabas se guardó la revisión #{id}. Tus cambios siguen a salvo en este navegador.', { id: currentRevision }),
    [
      { label: t('Cargar la suya'), action: async () => {
        const loaded = mode.fromServer(await api.load());
        state.store.reset(loaded.doc, loaded.revision);
        toast(t('Cargada la versión más reciente. Tus cambios están en la recuperación local.'), 'warn');
      } },
      { label: t('Sobrescribir con la mía'), danger: true, action: () => save({ overwrite: currentRevision }) },
      { label: t('Cancelar') },
    ]);
}

// Recuperación local: copia del borrador sin guardar en localStorage (nunca tokens).
const saveRecovery = debounce(() => {
  try {
    if (state.store.dirty) localStorage.setItem(RECOVERY_KEY, JSON.stringify({ revision: state.store.revision, at: Date.now(), doc: state.store.doc }));
    else clearRecovery();
  } catch { /* almacenamiento lleno o desactivado: se ignora */ }
}, 1500);

function clearRecovery() {
  try { localStorage.removeItem(RECOVERY_KEY); } catch { /* ignorado */ }
}

function offerRecovery(revision) {
  let saved = null;
  try { saved = JSON.parse(localStorage.getItem(RECOVERY_KEY) || 'null'); } catch { saved = null; }
  if (!saved?.doc || JSON.stringify(saved.doc) === JSON.stringify(state.store.doc)) return clearRecovery();
  const when = new Date(saved.at).toLocaleString();
  const stale = saved.revision !== revision;
  dialog(t('Hay cambios sin guardar'), t('Se encontraron cambios de {when} que no llegaron a guardarse.', { when })
    + (stale ? t(' Ojo: desde entonces se guardó otra versión; si los recuperas y guardas, la sustituirás.') : ''), [
    { label: t('Recuperarlos'), action: () => { state.store.commit(saved.doc); toast(t('Cambios recuperados. Recuerda guardar.'), 'ok'); } },
    { label: t('Descartarlos'), danger: true, action: clearRecovery },
  ]);
}

// ------------------------------------------------------------------ Barra de herramientas y teclado

function bindToolbar() {
  const { store } = state;
  $('ed-undo').addEventListener('click', () => store.undo());
  $('ed-redo').addEventListener('click', () => store.redo());
  $('ed-dup').addEventListener('click', () => duplicateNode());
  $('ed-del').addEventListener('click', () => removeNode());
  $('ed-up').addEventListener('click', () => shiftNode(undefined, -1));
  $('ed-down').addEventListener('click', () => shiftNode(undefined, 1));
  $('ed-save').addEventListener('click', () => save());
  $('ed-help').addEventListener('click', shortcutsDialog);
  bindTranslate(config, store, toast);
  const panels = bindPanels({ main: document.querySelector('.ed-main'), onChange: () => requestAnimationFrame(() => state.canvas.draw()) });
  const toggle = (button, cls) => button.addEventListener('click', () => {
    const collapsed = document.body.classList.toggle(cls);
    button.setAttribute('aria-expanded', String(!collapsed));
    requestAnimationFrame(() => { panels.sync(); state.canvas.draw(); });
  });
  toggle($('ed-toggle-insp'), 'insp-collapsed');
  toggle($('ed-toggle-left'), 'left-collapsed');
  for (const btn of document.querySelectorAll('[data-bp]')) {
    btn.addEventListener('click', () => store.setBreakpoint(btn.dataset.bp));
  }
  window.addEventListener('beforeunload', (e) => {
    if (store.dirty) {
      saveRecovery.flush();
      e.preventDefault();
      e.returnValue = '';
    }
  });
}

function updateToolbar() {
  const { store } = state;
  const node = store.multi || isNode(store.selected);
  $('ed-undo').disabled = !store.past.length;
  $('ed-redo').disabled = !store.future.length;
  for (const id of ['ed-dup', 'ed-del', 'ed-up', 'ed-down']) $(id).disabled = !node;
  $('ed-save').disabled = state.saving || !store.dirty;
  for (const btn of document.querySelectorAll('[data-bp]')) btn.setAttribute('aria-pressed', String(btn.dataset.bp === store.breakpoint));
  if (!state.saving) {
    if (store.errors.length) setStatus(`${store.errors.length} problema(s)`, 'fail');
    else setStatus(store.dirty ? t('Cambios sin guardar') : t('Guardado · {revision}', { revision: mode.revisionLabel(store.revision) }), store.dirty ? 'warn' : 'ok');
  }
}

function bindKeyboard() {
  document.addEventListener('keydown', (e) => {
    const mod = e.ctrlKey || e.metaKey;
    const typing = e.target.closest('input, textarea, select, [contenteditable]');
    const key = e.key.toLowerCase();
    if (e.key === 'F6') { e.preventDefault(); cyclePanels(e.shiftKey ? -1 : 1); }
    else if (mod && key === 's') { e.preventDefault(); save(); }
    else if (mod && key === 'z' && !typing) { e.preventDefault(); e.shiftKey ? state.store.redo() : state.store.undo(); }
    else if (mod && key === 'y' && !typing) { e.preventDefault(); state.store.redo(); }
    else if (typing) return;
    // Copiar/cortar/pegar nodos (también desde el árbol): la alternativa por teclado a arrastrar entre contenedores.
    else if (mod && ['c', 'x', 'v'].includes(key) && !e.altKey) {
      if (key !== 'v' && !document.getSelection()?.isCollapsed) return; // hay texto seleccionado: copia normal
      e.preventDefault();
      if (key === 'v') pasteNode();
      else copyNode(key === 'x');
    }
    else if ((e.key === '?' || e.key === 'F1') && !mod) { e.preventDefault(); shortcutsDialog(); }
    // E9: agrupar / desagrupar y seleccionar todos los hermanos (también desde el árbol).
    else if (mod && key === 'g') { e.preventDefault(); e.shiftKey ? ungroupNode() : groupSelection(); }
    else if (mod && key === 'a' && isNode(state.store.selected)) { e.preventDefault(); state.store.selectMany(ops.allSiblings(state.store.doc, state.store.selected), state.store.selected); }
    else if (e.target.closest('[role=tree]')) return;
    else if (key === 'delete' || key === 'backspace') { e.preventDefault(); removeNode(); }
    else if (mod && key === 'd') { e.preventDefault(); duplicateNode(); }
    else if (key === 'escape' && state.store.multi) state.store.select(state.store.selected); // primero, deshacer la multiselección
    else if (key === 'escape') {
      const found = isNode(state.store.selected);
      const p = found?.parentRef;
      state.store.select(p ? (p.type === 'space' ? p.id : p.type === 'sidebar' ? p.id : p.key) : null);
    }
  });
}

// ------------------------------------------------------------------ Avisos

function setStatus(text, kind) {
  clear($('ed-status')).append(h('span', { class: `ed-status-${kind}` }, text));
}

function toast(message, kind = 'ok') {
  const el = h('div', { class: `ed-toast ed-toast-${kind}`, role: kind === 'fail' ? 'alert' : 'status' }, message);
  $('ed-toasts').append(el);
  setTimeout(() => el.remove(), 5000);
}

/**
 * Abre el cuadro modal y, al cerrarlo, devuelve el foco a donde estaba. Si ese elemento ya no
 * existe (el árbol o el inspector se redibujaron), al elemento seleccionado en el árbol.
 */
function openDialog(dlg) {
  const back = document.activeElement;
  dlg.addEventListener('close', () => {
    const target = back?.isConnected && back !== document.body ? back : $('ed-tree').querySelector('[tabindex="0"]');
    target?.focus();
  }, { once: true });
  dlg.showModal();
}

function dialog(title, text, buttons) {
  const dlg = $('ed-dialog');
  clear(dlg).append(
    h('h2', {}, title),
    h('p', {}, text),
    h('div', { class: 'button-row' }, ...buttons.map((b) => h('button', {
      type: 'button', class: 'btn' + (b.danger ? ' btn-danger' : b.action ? '' : ' btn-ghost'),
      onclick: async () => { dlg.close(); if (b.action) await b.action(); },
    }, b.label))),
  );
  openDialog(dlg);
}

// ------------------------------------------------------------------ Accesibilidad: atajos y paneles

const SHORTCUTS = [
  [t('General'), [
    [t('Ctrl+S'), t('Guardar')],
    [t('Ctrl+Z · Ctrl+Shift+Z (o Ctrl+Y)'), t('Deshacer · rehacer')],
    [t('F6 · Shift+F6'), t('Saltar entre barra, paleta, estructura e inspector')],
    [t('← → en un separador de panel'), t('Cambiar su ancho (Mayús: más rápido; Intro o doble clic: por defecto)')],
    ['? o F1', t('Esta lista de atajos')],
  ]],
  [t('Seleccionar'), [
    [t('Clic'), t('Seleccionar un elemento')],
    [t('Ctrl+clic'), t('Añadir o quitar de la selección (mismo contenedor)')],
    [t('Shift+clic'), t('Seleccionar un rango')],
    [t('Ctrl+A'), t('Todos los del mismo contenedor')],
    [t('Esc'), t('Volver a uno solo; otra vez, seleccionar el contenedor')],
  ]],
  [t('Elementos'), [
    [t('Supr'), t('Eliminar')],
    [t('Ctrl+D'), t('Duplicar')],
    [t('Ctrl+C · Ctrl+X · Ctrl+V'), t('Copiar · cortar · pegar (detrás del seleccionado o dentro del contenedor)')],
    [t('Ctrl+G · Ctrl+Shift+G'), t('Agrupar en un contenedor · desagrupar')],
    [t('Arrastrar la etiqueta'), t('Mover (con varios seleccionados, los mueve juntos)')],
    [t('Shift al redimensionar'), t('Ajustar a saltos')],
    [t('Doble clic'), t('Editar el texto en el lienzo')],
    [t('Arrastrar imágenes del escritorio'), t('Subirlas y añadirlas en ese punto del lienzo')],
  ]],
  [t('Estructura (árbol)'), [
    ['↑ ↓ · Inicio · Fin', t('Recorrer')],
    [t('Shift+↑ ↓ · Ctrl+Espacio'), t('Ampliar la selección · añadir o quitar')],
    [t('Alt+↑ ↓'), t('Subir o bajar')],
    [t('Intro'), t('Ir al inspector')],
  ]],
  [t('Texto'), [
    [t('Ctrl+B · Ctrl+I · Ctrl+K'), t('Negrita · cursiva · enlace')],
    [t('Intro (títulos y botones) · Esc'), t('Terminar de editar en el lienzo')],
  ]],
];

function shortcutsDialog() {
  const dlg = $('ed-dialog');
  if (dlg.open) return;
  clear(dlg).append(
    h('h2', { id: 'ed-keys-title' }, t('Atajos de teclado')),
    h('p', { class: 'hint' }, t('En Mac, ⌘ en lugar de Ctrl.')),
    ...SHORTCUTS.map(([title, rows]) => h('section', { class: 'ed-keys' },
      h('h3', {}, title),
      h('dl', {}, ...rows.flatMap(([keys, what]) => [h('dt', {}, ...keys.split(' · ').flatMap((k, i) => [i ? ' · ' : null, h('kbd', {}, k)])), h('dd', {}, what)])))),
    h('div', { class: 'button-row' }, h('button', { type: 'button', class: 'btn', onclick: () => dlg.close() }, t('Cerrar'))),
  );
  dlg.setAttribute('aria-labelledby', 'ed-keys-title');
  dlg.addEventListener('close', () => dlg.removeAttribute('aria-labelledby'), { once: true });
  dlg.classList.add('ed-dialog-wide');
  dlg.addEventListener('close', () => dlg.classList.remove('ed-dialog-wide'), { once: true });
  openDialog(dlg);
}

/** F6: barra → paleta → estructura → inspector (y vuelta), al primer control útil de cada panel. */
function cyclePanels(delta) {
  const panels = [
    () => document.querySelector('.ed-tools button:not(:disabled)'),
    () => $('ed-palette').querySelector('button'),
    () => $('ed-tree').querySelector('[tabindex="0"]'),
    () => $('ed-inspector-body').querySelector('input, select, textarea, button, summary'),
  ];
  const zones = ['.ed-bar', '#ed-palette', '#ed-tree', '#ed-inspector'];
  const now = zones.findIndex((z) => document.activeElement?.closest(z));
  for (let step = 1; step <= panels.length; step++) {
    const i = ((now < 0 ? (delta > 0 ? -1 : 0) : now) + delta * step + panels.length * 2) % panels.length;
    const hidden = (i === 3 && document.body.classList.contains('insp-collapsed')) || ((i === 1 || i === 2) && document.body.classList.contains('left-collapsed'));
    const el = hidden ? null : panels[i]();
    if (el) {
      el.focus();
      return announce([t('Barra de herramientas'), t('Paleta'), t('Estructura'), t('Inspector')][i]);
    }
  }
}

boot();
