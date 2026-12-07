// KALYX · Editor visual · Operaciones puras sobre el AST v1 (sin DOM, probadas con node --test).
// Cada operación devuelve un documento NUEVO; nunca modifica el recibido (deshacer = guardar el anterior).
import { newId } from './ids.js';
import { t } from '../i18n.js';

export const MAX_DEPTH = 8;
export const MAX_NODES = 500;
export const SHARED = ['header', 'footer'];
export const BREAKPOINTS = ['lg', 'md', 'sm'];

const clone = (value) => structuredClone(value);

// ------------------------------------------------------------------ Recorrido

/** Regiones con contenido propio editable (no las que vienen de una parte ni las ocultas). */
function ownRegions(doc) {
  const out = [];
  const r = doc.regions;
  for (const key of ['header', 'center_body', 'footer']) {
    if (r[key] && Array.isArray(r[key].spaces)) out.push({ ref: { type: 'region', key }, list: r[key].spaces });
  }
  for (const sb of r.sidebars || []) {
    if (Array.isArray(sb.spaces)) out.push({ ref: { type: 'sidebar', id: sb.id }, list: sb.spaces });
  }
  return out;
}

/** Recorre todos los Spaces y widgets: { node, list, index, parentRef, depth }. */
export function* walk(doc) {
  function* visit(list, parentRef, depth) {
    for (let index = 0; index < list.length; index++) {
      const node = list[index];
      yield { node, list, index, parentRef, depth };
      if (node.type === 'space') yield* visit(node.children, { type: 'space', id: node.id }, depth + 1);
    }
  }
  for (const { ref, list } of ownRegions(doc)) yield* visit(list, ref, 1);
}

export function collectIds(doc) {
  const ids = new Set((doc.regions.sidebars || []).map((s) => s.id));
  for (const { node } of walk(doc)) ids.add(node.id);
  return ids;
}

export function countNodes(doc) {
  let n = 0;
  for (const _ of walk(doc)) n++;
  return n;
}

/** Ubicación de un Space o widget, o null. */
export function locate(doc, id) {
  for (const entry of walk(doc)) if (entry.node.id === id) return entry;
  return null;
}

export function findSidebar(doc, id) {
  return (doc.regions.sidebars || []).find((s) => s.id === id) || null;
}

/** Lista de hijos de un contenedor (región propia, sidebar propio o Space). */
export function listOf(doc, ref) {
  if (ref.type === 'region') return Array.isArray(doc.regions[ref.key]?.spaces) ? doc.regions[ref.key].spaces : null;
  if (ref.type === 'sidebar') {
    const sb = findSidebar(doc, ref.id);
    return sb && Array.isArray(sb.spaces) ? sb.spaces : null;
  }
  const found = locate(doc, ref.id);
  return found && found.node.type === 'space' ? found.node.children : null;
}

function depthOf(doc, ref) {
  if (ref.type !== 'space') return 0;
  const found = locate(doc, ref.id);
  return found ? found.depth : 0;
}

function subtreeDepth(node) {
  if (node.type !== 'space' || node.children.length === 0) return node.type === 'space' ? 1 : 0;
  return 1 + Math.max(...node.children.map(subtreeDepth));
}

function subtreeSize(node) {
  return 1 + (node.type === 'space' ? node.children.reduce((n, c) => n + subtreeSize(c), 0) : 0);
}

function contains(node, id) {
  if (node.id === id) return true;
  return node.type === 'space' && node.children.some((c) => contains(c, id));
}

// ------------------------------------------------------------------ Creación

export function createSpace(taken, layout = { display: 'flex', direction: 'column', gap: { value: 1, unit: 'rem' } }) {
  return { id: newId('s', taken), type: 'space', layout: clone(layout), children: [] };
}

/** Widget con valores por defecto a partir de su props_schema (y textos de ejemplo en los obligatorios). */
export function createWidget(name, schema, taken) {
  const props = {};
  for (const [key, def] of Object.entries(schema || {})) {
    if ('default' in def) props[key] = clone(def.default);
    // Un incrustado nace vacío (pide su dirección); no se inventa un enlace de ejemplo.
    else if (def.required) props[key] = def.type === 'embed' ? '' : def.type === 'url' ? '/' : def.type === 'richtext' ? '<p>Texto</p>' : (def.label || t('Texto'));
  }
  if (name === 'text' && !props.html) props.html = '<p>' + t('Escribe aquí tu texto.') + '</p>';
  return { id: newId('w', taken), type: 'widget', widget: name, props };
}

/** Copia profunda con ids nuevos en todo el subárbol. */
export function withNewIds(node, taken) {
  const copy = clone(node);
  (function renew(n) {
    n.id = newId(n.type === 'space' ? 's' : 'w', taken);
    if (n.type === 'space') n.children.forEach(renew);
  })(copy);
  return copy;
}

// ------------------------------------------------------------------ Reglas

/**
 * ¿Se puede colocar `node` dentro de `ref`? Devuelve null si sí o el motivo si no.
 * Los widgets sueltos en una región se envuelven en un Space (insert() lo hace).
 */
export function canPlace(doc, ref, node, movingId = null) {
  if (listOf(doc, ref) === null) return t('Esta zona no se puede editar aquí.');
  if (movingId && ref.type === 'space') {
    const moving = locate(doc, movingId);
    if (moving && contains(moving.node, ref.id)) return t('Un Space no puede ir dentro de sí mismo.');
  }
  const wrap = ref.type !== 'space' && node.type === 'widget' ? 1 : 0;
  if (depthOf(doc, ref) + subtreeDepth(node) + wrap > MAX_DEPTH) return t('Anidamiento máximo: {max} niveles.', { max: MAX_DEPTH });
  if (!movingId && countNodes(doc) + subtreeSize(node) + wrap > MAX_NODES) return t('Máximo {max} elementos por página.', { max: MAX_NODES });
  return null;
}

// ------------------------------------------------------------------ Operaciones

/** Inserta `node` en `ref` en la posición `index` (al final si se omite). */
export function insert(doc, ref, node, index = Infinity) {
  const problem = canPlace(doc, ref, node);
  if (problem) throw new Error(problem);
  const next = clone(doc);
  const list = listOf(next, ref);
  let toInsert = clone(node);
  if (ref.type !== 'space' && toInsert.type === 'widget') {
    const wrapper = createSpace(collectIds(next).add(toInsert.id));
    wrapper.children.push(toInsert);
    toInsert = wrapper;
  }
  list.splice(Math.max(0, Math.min(index, list.length)), 0, toInsert);
  return { doc: next, id: node.id };
}

export function remove(doc, id) {
  const next = clone(doc);
  const found = locate(next, id);
  if (!found) return doc;
  found.list.splice(found.index, 1);
  return next;
}

/** Mueve un nodo a `ref`/`index` (index referido a la lista destino ANTES de quitar el nodo). */
export function move(doc, id, ref, index) {
  const found = locate(doc, id);
  if (!found) return doc;
  const problem = canPlace(doc, ref, found.node, id);
  if (problem) throw new Error(problem);
  const next = clone(doc);
  const from = locate(next, id);
  const [node] = from.list.splice(from.index, 1);
  const target = listOf(next, ref);
  let at = Math.max(0, Math.min(index, target.length + 1));
  if (target === from.list && from.index < at) at--;
  let toInsert = node;
  if (ref.type !== 'space' && node.type === 'widget') {
    toInsert = createSpace(collectIds(next));
    toInsert.children.push(node);
  }
  target.splice(Math.min(at, target.length), 0, toInsert);
  return next;
}

/** Sube (-1) o baja (+1) un nodo entre sus hermanos. */
export function shift(doc, id, delta) {
  const found = locate(doc, id);
  if (!found) return doc;
  const to = found.index + delta;
  if (to < 0 || to >= found.list.length) return doc;
  const next = clone(doc);
  const f = locate(next, id);
  const [node] = f.list.splice(f.index, 1);
  f.list.splice(to, 0, node);
  return next;
}

export function duplicate(doc, id) {
  const found = locate(doc, id);
  if (!found) return { doc, id: null };
  const copy = withNewIds(found.node, collectIds(doc));
  const problem = canPlace(doc, found.parentRef, copy);
  if (problem) throw new Error(problem);
  const next = clone(doc);
  const f = locate(next, id);
  f.list.splice(f.index + 1, 0, copy);
  return { doc: next, id: copy.id };
}

/** Aplica `mutate(copiaDelNodo)` a un Space, widget o sidebar. */
export function update(doc, id, mutate) {
  const next = clone(doc);
  const target = locate(next, id)?.node || findSidebar(next, id);
  if (!target) return doc;
  mutate(target);
  return next;
}

/** Aplica `mutate(copiaDeLaRegión)` a header / center_body / footer. */
export function updateRegion(doc, key, mutate) {
  const next = clone(doc);
  mutate(next.regions[key]);
  return next;
}

/**
 * Convierte un destino de geometry.resolveDrop() en { ref, index } del AST. null si el contenedor
 * no es editable o si soltar ahí no cambiaría nada (el nodo junto a sí mismo).
 */
export function dropPosition(doc, drop, movingId = null) {
  if (!drop) return null;
  const ref = drop.containerType === 'region' ? { type: 'region', key: drop.container }
    : drop.containerType === 'sidebar' ? { type: 'sidebar', id: drop.container }
      : { type: 'space', id: drop.container };
  const list = listOf(doc, ref);
  if (!list) return null;
  let index = 0;
  if (drop.anchor) {
    const at = list.findIndex((n) => n.id === drop.anchor);
    if (at < 0) return null;
    index = at + (drop.after ? 1 : 0);
  }
  if (movingId) {
    const from = list.findIndex((n) => n.id === movingId);
    if (from >= 0 && (index === from || index === from + 1)) return null; // mismo sitio
  }
  return { ref, index };
}

// ------------------------------------------------------------------ Rejillas (tablas)

/** Rejilla editable por filas: Space con display grid (en escritorio) cuyos hijos son todos Spaces. */
export function gridInfo(doc, id) {
  const node = locate(doc, id)?.node;
  if (!node || node.type !== 'space' || node.layout?.display !== 'grid') return null;
  if (!node.children.every((c) => c.type === 'space')) return null;
  const cols = node.layout.columns || 1;
  return { node, cols, rows: Math.ceil(node.children.length / cols) };
}

/** Color por defecto de las líneas internas de una tabla (el mismo que usa presets.makeTable). */
export const GRID_LINE_COLOR = '#d1d5db';

/**
 * Líneas internas de una rejilla de celdas: la separación entre celdas (en px) deja ver el fondo
 * de la rejilla. Grosor = gap en px (undefined si el gap está en otra unidad); color = fondo.
 */
export function gridLines(node, bp) {
  const gap = effectiveValue(node, bp, 'layout', 'gap');
  const width = gap === undefined ? 0 : gap.unit === 'px' ? gap.value : undefined;
  return { width, color: effectiveValue(node, bp, 'style', 'background') };
}

/** Fija el grosor de las líneas internas (0 = sin líneas); con grosor y sin color, pone el gris de tabla. */
export function setGridLineWidth(node, bp, width) {
  setProp(node, bp, 'layout', 'gap', width === undefined ? undefined : { value: width, unit: 'px' });
  if (width > 0 && effectiveValue(node, bp, 'style', 'background') === undefined) setProp(node, bp, 'style', 'background', GRID_LINE_COLOR);
}

/** Copia vacía de una celda: misma estructura y estilo, ids nuevos y los textos con «Celda». */
function blankCell(cell, taken) {
  const copy = withNewIds(cell, taken);
  (function reset(n) {
    if (n.type === 'widget' && n.widget === 'text') n.props.html = '<p>Celda</p>';
    if (n.type === 'space') n.children.forEach(reset);
  })(copy);
  return copy;
}

function checkSize(doc, extra) {
  if (countNodes(doc) + extra > MAX_NODES) throw new Error(t('Máximo {max} elementos por página.', { max: MAX_NODES }));
}

/** Añade una fila al final copiando la estructura de la última (sin su contenido). */
export function addGridRow(doc, id) {
  const info = gridInfo(doc, id);
  if (!info) return doc;
  const last = info.node.children.slice(-info.cols);
  checkSize(doc, last.reduce((n, c) => n + subtreeSize(c), 0));
  return update(doc, id, (n) => {
    const taken = collectIds(doc);
    n.children.push(...last.map((c) => blankCell(c, taken)));
  });
}

/** Quita la última fila (nunca la única). */
export function removeGridRow(doc, id) {
  const info = gridInfo(doc, id);
  if (!info || info.rows <= 1) return doc;
  return update(doc, id, (n) => { n.children.splice((info.rows - 1) * info.cols); });
}

/** Añade una columna al final de cada fila (máximo 12, como `columns`). */
export function addGridColumn(doc, id) {
  const info = gridInfo(doc, id);
  if (!info || info.cols >= 12 || info.node.children.length % info.cols !== 0) return doc;
  const lastOfRows = Array.from({ length: info.rows }, (_, r) => info.node.children[r * info.cols + info.cols - 1]);
  checkSize(doc, lastOfRows.reduce((n, c) => n + subtreeSize(c), 0));
  return update(doc, id, (n) => {
    const taken = collectIds(doc);
    const out = [];
    for (let r = 0; r < info.rows; r++) {
      const row = n.children.slice(r * info.cols, (r + 1) * info.cols);
      out.push(...row, blankCell(row[row.length - 1], taken));
    }
    n.children = out;
    n.layout.columns = info.cols + 1;
  });
}

/** Quita la última columna de cada fila (nunca la única). */
export function removeGridColumn(doc, id) {
  const info = gridInfo(doc, id);
  if (!info || info.cols <= 1 || info.node.children.length % info.cols !== 0) return doc;
  return update(doc, id, (n) => {
    n.children = n.children.filter((_, i) => i % info.cols !== info.cols - 1);
    n.layout.columns = info.cols - 1;
  });
}

/** Quita todas las anulaciones de un punto de corte (md o sm) de un nodo. */
export function clearBreakpoint(doc, id, bp) {
  if (bp === 'lg') return doc;
  const found = locate(doc, id);
  if (!found?.node.responsive?.[bp]) return doc;
  return update(doc, id, (n) => {
    delete n.responsive[bp];
    if (Object.keys(n.responsive).length === 0) delete n.responsive;
  });
}

// ------------------------------------------------------------------ Estilos por punto de corte

/** Mapa (style | layout | span) del nodo para el punto de corte; lo crea si `create`. */
function mapFor(node, bp, section, create) {
  if (bp === 'lg') {
    if (!node[section] && create) node[section] = {};
    return node[section] || null;
  }
  if (create) {
    node.responsive ??= {};
    node.responsive[bp] ??= {};
    node.responsive[bp][section] ??= {};
  }
  return node.responsive?.[bp]?.[section] || null;
}

/** Fija (o quita, con value === undefined) una propiedad y limpia los mapas vacíos. */
export function setProp(node, bp, section, prop, value) {
  const map = mapFor(node, bp, section, value !== undefined);
  if (!map) return;
  if (value === undefined) delete map[prop];
  else map[prop] = value;
  if (bp === 'lg') {
    if (node[section] && Object.keys(node[section]).length === 0) delete node[section];
  } else if (node.responsive) {
    const o = node.responsive[bp];
    if (o && o[section] && Object.keys(o[section]).length === 0) delete o[section];
    if (o && Object.keys(o).length === 0) delete node.responsive[bp];
    if (Object.keys(node.responsive).length === 0) delete node.responsive;
  }
}

/** Valor propio en ese punto de corte (undefined si no lo anula). */
export function ownValue(node, bp, section, prop) {
  return mapFor(node, bp, section, false)?.[prop];
}

/** Valor que se aplica en ese punto de corte por la cascada CSS: sm → md → base. */
export function effectiveValue(node, bp, section, prop) {
  const order = bp === 'sm' ? ['sm', 'md', 'lg'] : bp === 'md' ? ['md', 'lg'] : ['lg'];
  for (const b of order) {
    const v = ownValue(node, b, section, prop);
    if (v !== undefined) return v;
  }
  return undefined;
}

// ------------------------------------------------------------------ Errores del servidor

/**
 * Id del nodo más profundo al que se refiere una ruta de error del validador
 * ("regions.center_body.spaces[0].children[2].props.text" → id del widget).
 */
export function nodeIdAtPath(doc, path) {
  const tokens = [...String(path).matchAll(/([a-z_]+)|\[(\d+)\]/g)].map((m) => (m[2] !== undefined ? Number(m[2]) : m[1]));
  let cursor = doc;
  let last = null;
  for (const t of tokens) {
    if (cursor == null) break;
    cursor = cursor[t];
    if (cursor && typeof cursor === 'object' && typeof cursor.id === 'string') last = cursor.id;
  }
  if (last) return last;
  const m = String(path).match(/^regions\.(header|center_body|footer)/);
  return m ? m[1] : null;
}

// ------------------------------------------------------------------ Multiselección (ADR-0024, E9)
// Una selección múltiple son siempre hermanos (Spaces o widgets del mismo contenedor), en el orden
// del documento: así mover, agrupar o duplicar tienen un resultado sin ambigüedades.

const sameRef = (a, b) => a.type === b.type && (a.type === 'region' ? a.key === b.key : a.id === b.id);

/** Hermanos de `ids` con su contenedor y en orden del documento, o null si no lo son todos. */
export function siblingsOf(doc, ids) {
  const entries = [...new Set(ids)].map((id) => locate(doc, id));
  if (!entries.length || entries.some((e) => !e)) return null;
  const { parentRef, list } = entries[0];
  if (entries.some((e) => !sameRef(e.parentRef, parentRef))) return null;
  entries.sort((a, b) => a.index - b.index);
  return { parentRef, list, indices: entries.map((e) => e.index), ids: entries.map((e) => e.node.id) };
}

/** Quita de la selección lo que ya no existe (tras deshacer, borrar…) y la deja en orden. */
export function pruneSelection(doc, ids) {
  const alive = ids.filter((id) => locate(doc, id));
  return siblingsOf(doc, alive)?.ids ?? alive.slice(-1);
}

/**
 * Ctrl+clic: añade o quita `id`. Si no es hermano de lo seleccionado (o no es un Space o widget,
 * p. ej. una región), la selección pasa a ser solo él.
 */
export function toggleSelection(doc, ids, id) {
  if (ids.includes(id)) return ids.filter((x) => x !== id);
  return siblingsOf(doc, [...ids, id])?.ids ?? [id];
}

/** Shift+clic: del ancla a `id`, ambos incluidos, si son hermanos; si no, solo `id`. */
export function rangeSelection(doc, anchor, id) {
  const info = anchor ? siblingsOf(doc, [anchor, id]) : null;
  if (!info) return [id];
  const [from, to] = info.indices;
  return info.list.slice(from, to + 1).map((n) => n.id);
}

/** Todos los hermanos de `id` (Ctrl+A). */
export function allSiblings(doc, id) {
  const found = locate(doc, id);
  return found ? found.list.map((n) => n.id) : [];
}

/** Celdas de la misma fila o columna que `cellId` dentro de su rejilla (tablas), o []. */
export function gridLine(doc, cellId, axis) {
  const found = locate(doc, cellId);
  if (found?.parentRef.type !== 'space') return [];
  const info = gridInfo(doc, found.parentRef.id);
  if (!info) return [];
  const { cols } = info;
  const row = Math.floor(found.index / cols);
  const col = found.index % cols;
  return info.node.children.filter((_, i) => (axis === 'row' ? Math.floor(i / cols) === row : i % cols === col)).map((n) => n.id);
}

/** Aplica `mutate` a varios nodos en un solo documento nuevo (un paso de deshacer). */
export function updateMany(doc, ids, mutate) {
  const next = clone(doc);
  let touched = false;
  for (const id of ids) {
    const target = locate(next, id)?.node;
    if (target) { mutate(target); touched = true; }
  }
  return touched ? next : doc;
}

export function removeMany(doc, ids) {
  const next = clone(doc);
  let touched = false;
  for (const id of ids) {
    const found = locate(next, id);
    if (found) { found.list.splice(found.index, 1); touched = true; }
  }
  return touched ? next : doc;
}

/** Inserta varios nodos seguidos (pegar varios): devuelve sus ids en orden. */
export function insertMany(doc, ref, nodes, index = Infinity) {
  const list = listOf(doc, ref);
  if (list === null) throw new Error(t('Esta zona no se puede editar aquí.'));
  let at = Math.max(0, Math.min(index, list.length));
  let next = doc;
  const ids = [];
  for (const node of nodes) {
    const result = insert(next, ref, node, at++);
    next = result.doc;
    ids.push(result.id);
  }
  return { doc: next, ids };
}

/** Duplica varios hermanos: las copias van juntas, en el mismo orden, detrás del último. */
export function duplicateMany(doc, ids) {
  const info = siblingsOf(doc, ids);
  if (!info) return { doc, ids: [] };
  const taken = collectIds(doc);
  const copies = info.ids.map((id) => withNewIds(locate(doc, id).node, taken));
  const size = copies.reduce((n, c) => n + subtreeSize(c), 0);
  if (countNodes(doc) + size > MAX_NODES) throw new Error(t('Máximo {max} elementos por página.', { max: MAX_NODES }));
  const next = clone(doc);
  listOf(next, info.parentRef).splice(info.indices[info.indices.length - 1] + 1, 0, ...copies);
  return { doc: next, ids: copies.map((c) => c.id) };
}

/**
 * Mueve varios nodos a `ref`/`index` (index referido a la lista destino ANTES de quitarlos).
 * Quedan seguidos y en el orden del documento, vengan de donde vengan.
 */
export function moveMany(doc, ids, ref, index) {
  const info = siblingsOf(doc, ids);
  if (!info) throw new Error(t('Solo se pueden mover juntos elementos del mismo contenedor.'));
  for (const id of info.ids) {
    const problem = canPlace(doc, ref, locate(doc, id).node, id);
    if (problem) throw new Error(problem);
  }
  const next = clone(doc);
  const target = listOf(next, ref);
  let at = Math.max(0, Math.min(index, target.length));
  const nodes = [];
  for (const id of info.ids) {
    const from = locate(next, id);
    if (from.list === target && from.index < at) at--;
    nodes.push(...from.list.splice(from.index, 1));
  }
  const taken = collectIds(next);
  const toInsert = nodes.map((node) => {
    if (ref.type === 'space' || node.type !== 'widget') return node;
    const wrapper = createSpace(taken);
    wrapper.children.push(node);
    return wrapper;
  });
  target.splice(Math.min(at, target.length), 0, ...toInsert);
  return next;
}

/** Sube (-1) o baja (+1) varios hermanos un puesto, conservando su orden. */
export function shiftMany(doc, ids, delta) {
  const info = siblingsOf(doc, ids);
  if (!info) return doc;
  const first = info.indices[0];
  const last = info.indices[info.indices.length - 1];
  if ((delta < 0 && first === 0) || (delta > 0 && last === info.list.length - 1)) return doc;
  let next = doc;
  for (const id of delta < 0 ? info.ids : [...info.ids].reverse()) next = shift(next, id, delta);
  return next;
}

/** Agrupa varios hermanos en un Space nuevo, en el sitio del primero. */
export function group(doc, ids) {
  const info = siblingsOf(doc, ids);
  if (!info) throw new Error(t('Solo se pueden agrupar elementos del mismo contenedor.'));
  const nodes = info.ids.map((id) => locate(doc, id).node);
  const depth = depthOf(doc, info.parentRef) + 1 + Math.max(...nodes.map(subtreeDepth));
  if (depth > MAX_DEPTH) throw new Error(t('Anidamiento máximo: {max} niveles.', { max: MAX_DEPTH }));
  if (countNodes(doc) + 1 > MAX_NODES) throw new Error(t('Máximo {max} elementos por página.', { max: MAX_NODES }));
  const next = clone(doc);
  const wrapper = createSpace(collectIds(next));
  const list = listOf(next, info.parentRef);
  for (const index of [...info.indices].reverse()) wrapper.children.unshift(...list.splice(index, 1));
  list.splice(info.indices[0], 0, wrapper);
  return { doc: next, id: wrapper.id };
}

/** Saca los hijos de un Space a su sitio y quita el Space (pierde su estilo y disposición). */
export function ungroup(doc, id) {
  const found = locate(doc, id);
  if (!found || found.node.type !== 'space') throw new Error(t('Solo se puede desagrupar un contenedor.'));
  if (found.parentRef.type !== 'space' && found.node.children.some((c) => c.type === 'widget')) {
    throw new Error(t('Directamente en una región solo puede haber contenedores: este tiene widgets sueltos.'));
  }
  const next = clone(doc);
  const f = locate(next, id);
  const children = f.node.children;
  f.list.splice(f.index, 1, ...children);
  return { doc: next, ids: children.map((c) => c.id) };
}
