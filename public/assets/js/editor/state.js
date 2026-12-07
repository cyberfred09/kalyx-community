// KALYX · Editor visual · Estado: documento, selección, punto de corte e historial (deshacer/rehacer).
import { pruneSelection, toggleSelection, rangeSelection } from './ops.js';

const HISTORY = 100;
const MERGE_MS = 1200;

export class Store {
  constructor(doc, { revision, savedDoc = doc } = {}) {
    this.doc = doc;
    this.revision = revision;
    this.selected = null;      // id de nodo, sidebar o región ('header' | 'center_body' | 'footer') o null (página)
    this.selection = [];       // E9: ids seleccionados (hermanos, en orden del documento); `selected` es el principal
    this.anchor = null;        // origen de Shift+clic
    this.breakpoint = 'lg';
    this.errors = [];          // errores estrictos del último render: [{ path, message, id }]
    this.past = [];
    this.future = [];
    this.lastMerge = null;
    this.savedJson = JSON.stringify(savedDoc);
    this.listeners = new Set();
  }

  subscribe(fn) {
    this.listeners.add(fn);
    return () => this.listeners.delete(fn);
  }

  emit(change) {
    for (const fn of this.listeners) fn(change, this);
  }

  /**
   * Nuevo documento. `merge` agrupa en un solo paso de deshacer las ediciones seguidas del mismo
   * campo (p. ej. arrastrar un slider) para no llenar el historial.
   */
  commit(doc, { merge = null, select, source = null } = {}) {
    if (doc === this.doc) return;
    const now = Date.now();
    const merging = merge && this.lastMerge && this.lastMerge.key === merge && now - this.lastMerge.at < MERGE_MS;
    if (!merging) {
      this.past.push(this.doc);
      if (this.past.length > HISTORY) this.past.shift();
    }
    this.lastMerge = merge ? { key: merge, at: now } : null;
    this.future = [];
    this.doc = doc;
    if (select !== undefined) this.assign(Array.isArray(select) ? select : select === null ? [] : [select], Array.isArray(select) ? select[select.length - 1] ?? null : select);
    else this.prune();
    // source: quién originó el cambio (p. ej. 'inspector', para no redibujar el formulario que se está escribiendo).
    this.emit({ type: 'doc', source });
  }

  undo() {
    if (!this.past.length) return false;
    this.future.push(this.doc);
    this.doc = this.past.pop();
    this.lastMerge = null;
    this.prune();
    this.emit({ type: 'doc', history: true });
    return true;
  }

  redo() {
    if (!this.future.length) return false;
    this.past.push(this.doc);
    this.doc = this.future.pop();
    this.lastMerge = null;
    this.prune();
    this.emit({ type: 'doc', history: true });
    return true;
  }

  get multi() {
    return this.selection.length > 1;
  }

  select(id) {
    if (this.selected === id && this.selection.length <= 1) return;
    this.assign(id === null || id === undefined ? [] : [id], id ?? null);
    this.emit({ type: 'select' });
  }

  /** Ctrl+clic: añade o quita un hermano (si no lo es, la selección pasa a ser solo él). */
  toggle(id) {
    const ids = toggleSelection(this.doc, this.selection.length ? this.selection : this.selected ? [this.selected] : [], id);
    this.assign(ids, ids.includes(id) ? id : ids[ids.length - 1] ?? null, ids.includes(id) ? id : this.anchor);
    this.emit({ type: 'select', multi: true });
  }

  /** Shift+clic: rango de hermanos desde el ancla (el último clic sin Shift). */
  extend(id) {
    const anchor = this.anchor ?? this.selected;
    this.assign(rangeSelection(this.doc, anchor, id), id, anchor);
    this.emit({ type: 'select', multi: true });
  }

  /** Selección explícita (fila o columna de una tabla, Ctrl+A…). */
  selectMany(ids, primary = ids[ids.length - 1] ?? null) {
    this.assign(ids, primary, ids[0] ?? null);
    this.emit({ type: 'select' });
  }

  assign(ids, primary, anchor = primary) {
    this.selection = ids;
    this.selected = primary;
    this.anchor = anchor;
  }

  /** Tras cambiar el documento: fuera lo que ya no existe (regiones y sidebars se conservan). */
  prune() {
    if (this.selection.length <= 1) return;
    const ids = pruneSelection(this.doc, this.selection);
    this.assign(ids, ids.includes(this.selected) ? this.selected : ids[ids.length - 1] ?? null, this.anchor);
  }

  setBreakpoint(bp) {
    if (this.breakpoint === bp) return;
    this.breakpoint = bp;
    this.emit({ type: 'breakpoint' });
  }

  setErrors(errors) {
    this.errors = errors;
    this.emit({ type: 'errors' });
  }

  get dirty() {
    return JSON.stringify(this.doc) !== this.savedJson;
  }

  /** Tras guardar (o cargar otra revisión): el documento actual pasa a ser el "guardado". */
  markSaved(revision, doc = this.doc) {
    this.revision = revision;
    this.savedJson = JSON.stringify(doc);
    this.emit({ type: 'saved' });
  }

  /** Sustituye todo (cargar otra revisión): vacía el historial. */
  reset(doc, revision) {
    this.doc = doc;
    this.past = [];
    this.future = [];
    this.assign([], null);
    this.markSaved(revision, doc);
    this.emit({ type: 'doc', history: true });
  }
}
