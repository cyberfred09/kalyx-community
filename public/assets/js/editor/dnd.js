// KALYX · Editor visual · Arrastrar y soltar y redimensionar con PointerEvents (L2b).
// Toda la interacción pasa por la capa del lienzo (ADR-0018): el marco no ejecuta scripts.
// Mientras se redimensiona, el cambio se ve al momento con CSSOM (element.style, permitido por la CSP)
// y al soltar se guarda en el AST, lo que pide el renderizado real al servidor.
import { h } from './dom.js';
import * as ops from './ops.js';
import { resolveDrop, indicatorFor, lengthFromPx } from './geometry.js';
import { t } from '../i18n.js';

const THRESHOLD = 5;   // px que hay que mover el puntero para que empiece el arrastre
const SCROLL_ZONE = 48; // px junto al borde del lienzo que desplazan el marco
const SCROLL_MAX = 18;  // px por fotograma

const fmt = (len) => (len ? `${len.value} ${len.unit}` : '');

export class DragDrop {
  /**
   * @param {{ canvas, store, stage: HTMLElement, styleSchema: object,
   *           onInsert: (node: object, pos: {ref, index}) => void,
   *           onMove: (id: string, pos: {ref, index}) => void,
   *           onMoveMany: (ids: string[], pos: {ref, index}) => void,
   *           onResize: (id: string, values: object) => void,
   *           onResizeSidebar: (id: string, width: object) => void,
   *           labelFor: (id: string) => string, warn: (msg: string) => void }} ctx
   */
  constructor(ctx) {
    this.ctx = ctx;
    this.session = null;
    this.dragEndedAt = -Infinity; // la paleta ignora el clic que sigue a un arrastre
    this.scrollSpeed = 0;
    this.scrollLoop = null;
    const { canvas } = ctx;
    canvas.overlay.addEventListener('pointerdown', (e) => this.onCanvasDown(e));
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && this.session) {
        e.preventDefault();
        e.stopPropagation();
        this.cancel();
      }
    }, true);
  }

  /** La paleta llama a esto en su clic: true si el gesto fue un arrastre (y no hay que insertar). */
  consumeDrag() {
    return performance.now() - this.dragEndedAt < 400;
  }

  /** Marca el final de un gesto para que el clic que lo sigue no seleccione ni inserte. */
  swallowClick() {
    this.dragEndedAt = performance.now();
    this.ctx.canvas.suppressClickUntil = this.dragEndedAt + 400;
  }

  // ------------------------------------------------------------------ Orígenes

  /** Botón de la paleta: arrastrar inserta; un clic sin mover lo gestiona la propia paleta. */
  bindPaletteItem(button, make, label) {
    button.addEventListener('pointerdown', (e) => {
      if (e.button !== 0) return;
      this.pending(e, button, { kind: 'new', make, label });
    });
  }

  onCanvasDown(e) {
    if (e.button !== 0 || this.session) return;
    const { canvas, store } = this.ctx;
    const handle = e.target.closest('.ed-handle');
    if (handle) {
      e.preventDefault();
      return this.startResize(e, handle.dataset.handle);
    }
    let id = null;
    if (e.target.closest('.ed-chip')) id = store.selected;
    else {
      const hit = canvas.pick(e.clientX, e.clientY);
      if (hit && !hit.locked) id = hit.id;
    }
    if (!id || !ops.locate(store.doc, id)) return; // solo Spaces y widgets propios se mueven
    if (e.ctrlKey || e.metaKey || e.shiftKey) return; // clic de multiselección (E9), no arrastre
    // E9: arrastrar un elemento de la selección múltiple mueve toda la selección.
    if (store.multi && store.selection.includes(id)) {
      return this.pending(e, canvas.overlay, { kind: 'move', id, ids: store.selection.slice(), label: `${store.selection.length} elementos` });
    }
    this.pending(e, canvas.overlay, { kind: 'move', id, label: this.ctx.labelFor(id) });
  }

  // ------------------------------------------------------------------ Arrastre

  pending(e, el, source) {
    const start = { x: e.clientX, y: e.clientY };
    const s = (this.session = { type: 'drag', source, el, pointerId: e.pointerId, active: false, start, last: start, pos: null, node: null });
    try { el.setPointerCapture(e.pointerId); } catch { /* sin captura: sigue funcionando con el ratón */ }
    s.move = (ev) => this.onDragMove(ev);
    s.up = (ev) => this.onDragEnd(ev);
    el.addEventListener('pointermove', s.move);
    el.addEventListener('pointerup', s.up);
    el.addEventListener('pointercancel', s.up);
  }

  begin(s) {
    const { canvas, store } = this.ctx;
    s.active = true;
    s.node = s.source.kind === 'new' ? s.source.make(ops.collectIds(store.doc)) : ops.locate(store.doc, s.source.id)?.node;
    s.ghost = h('div', { class: 'ed-ghost', 'aria-hidden': 'true' }, s.source.label);
    document.body.append(s.ghost);
    document.body.classList.add('ed-dragging');
    canvas.dragging = true;
    canvas.draw();
  }

  onDragMove(e) {
    const s = this.session;
    if (!s || e.pointerId !== s.pointerId) return;
    s.last = { x: e.clientX, y: e.clientY };
    if (!s.active) {
      if (Math.hypot(e.clientX - s.start.x, e.clientY - s.start.y) < THRESHOLD) return;
      this.begin(s);
    }
    Object.assign(s.ghost.style, { left: e.clientX + 12 + 'px', top: e.clientY + 12 + 'px' });
    this.autoscroll(e.clientY, e.clientX);
    this.target();
  }

  /** Recalcula el destino con la última posición del puntero. */
  target() {
    const s = this.session;
    const { canvas, store } = this.ctx;
    const stage = this.ctx.stage.getBoundingClientRect();
    const { x, y } = s.last;
    s.pos = null;
    s.problem = null;
    if (x < stage.left || x > stage.right || y < stage.top || y > stage.bottom || !s.node) {
      canvas.showIndicator(null);
      return;
    }
    const doc = store.doc;
    const movingId = s.source.kind === 'move' ? s.source.id : null;
    const { hits, point } = canvas.chainAt(x, y);
    const drop = resolveDrop({ hits, point, movingId, childRects: (id) => canvas.childRects(id), axisOf: (id) => this.axisOf(id) });
    const many = s.source.ids;
    const pos = ops.dropPosition(doc, drop, many ? null : movingId);
    const problem = !pos ? null : many
      ? many.map((id) => ops.canPlace(doc, pos.ref, ops.locate(doc, id).node, id)).find(Boolean) ?? null
      : ops.canPlace(doc, pos.ref, s.node, movingId);
    if (!pos || problem) {
      s.problem = problem;
      canvas.showIndicator(null);
      s.ghost.classList.toggle('ed-ghost-no', Boolean(problem));
      return;
    }
    s.ghost.classList.remove('ed-ghost-no');
    s.pos = pos;
    const anchorRect = drop.anchor ? canvas.element(drop.anchor)?.getBoundingClientRect() : null;
    const containerRect = canvas.element(drop.container)?.getBoundingClientRect();
    canvas.showIndicator(containerRect ? indicatorFor(drop, anchorRect, containerRect) : null);
  }

  /**
   * Destino para soltar archivos desde el escritorio (L3a): el mismo cálculo que el arrastre,
   * con un nodo de muestra para las reglas (profundidad, regiones). Dibuja el indicador.
   * @returns {{ref, index}|null}
   */
  externalTarget(x, y, node) {
    const { canvas, store } = this.ctx;
    const stage = this.ctx.stage.getBoundingClientRect();
    if (x < stage.left || x > stage.right || y < stage.top || y > stage.bottom) {
      canvas.showIndicator(null);
      return null;
    }
    const { hits, point } = canvas.chainAt(x, y);
    const drop = resolveDrop({ hits, point, childRects: (id) => canvas.childRects(id), axisOf: (id) => this.axisOf(id) });
    const pos = ops.dropPosition(store.doc, drop, null);
    if (!pos || ops.canPlace(store.doc, pos.ref, node)) {
      canvas.showIndicator(null);
      return null;
    }
    const anchorRect = drop.anchor ? canvas.element(drop.anchor)?.getBoundingClientRect() : null;
    const containerRect = canvas.element(drop.container)?.getBoundingClientRect();
    canvas.showIndicator(containerRect ? indicatorFor(drop, anchorRect, containerRect) : null);
    return pos;
  }

  /** Eje en el que se colocan los hijos de un contenedor, según el punto de corte activo. */
  axisOf(id) {
    const { store } = this.ctx;
    const node = ops.locate(store.doc, id)?.node;
    if (!node || node.type !== 'space') return 'column';
    const display = ops.effectiveValue(node, store.breakpoint, 'layout', 'display');
    if (display === 'grid') return 'grid';
    if (display === 'flex' && ops.effectiveValue(node, store.breakpoint, 'layout', 'direction') === 'row') return 'row';
    return 'column';
  }

  autoscroll(clientY) {
    const r = this.ctx.stage.getBoundingClientRect();
    let speed = 0;
    if (clientY < r.top + SCROLL_ZONE) speed = -SCROLL_MAX * Math.min(1, (r.top + SCROLL_ZONE - clientY) / SCROLL_ZONE);
    else if (clientY > r.bottom - SCROLL_ZONE) speed = SCROLL_MAX * Math.min(1, (clientY - (r.bottom - SCROLL_ZONE)) / SCROLL_ZONE);
    this.scrollSpeed = Math.round(speed);
    if (this.scrollSpeed && !this.scrollLoop) {
      const step = () => {
        if (!this.scrollSpeed || !this.session) {
          this.scrollLoop = null;
          return;
        }
        this.ctx.canvas.frame.contentWindow.scrollBy(0, this.scrollSpeed);
        this.ctx.canvas.draw();
        if (this.session.type === 'drag' && this.session.active) this.target();
        this.scrollLoop = requestAnimationFrame(step);
      };
      this.scrollLoop = requestAnimationFrame(step);
    }
  }

  onDragEnd(e) {
    const s = this.session;
    if (!s || e.pointerId !== s.pointerId) return;
    const { canvas } = this.ctx;
    const done = s.active && e.type === 'pointerup';
    if (s.active) this.swallowClick();
    if (done && s.pos) {
      if (s.source.kind === 'new') this.ctx.onInsert(s.node, s.pos);
      else if (s.source.ids) this.ctx.onMoveMany(s.source.ids, s.pos);
      else this.ctx.onMove(s.source.id, s.pos);
    } else if (done && s.problem) this.ctx.warn(s.problem);
    this.cleanup();
  }

  cancel() {
    if (!this.session) return;
    if (this.session.type === 'resize') this.session.restore?.();
    if (this.session.active) this.swallowClick();
    this.cleanup();
  }

  cleanup() {
    const s = this.session;
    if (!s) return;
    const { canvas } = this.ctx;
    s.el.removeEventListener('pointermove', s.move);
    s.el.removeEventListener('pointerup', s.up);
    s.el.removeEventListener('pointercancel', s.up);
    try { s.el.releasePointerCapture(s.pointerId); } catch { /* ya liberada */ }
    s.ghost?.remove();
    document.body.classList.remove('ed-dragging', 'ed-resizing');
    canvas.dragging = false;
    canvas.showIndicator(null);
    canvas.showSize(null);
    this.scrollSpeed = 0;
    this.session = null;
    canvas.draw();
  }

  // ------------------------------------------------------------------ Redimensionado

  startResize(e, kind) {
    const { canvas, store, styleSchema } = this.ctx;
    const id = store.selected;
    const el = canvas.element(id);
    if (!el) return;
    const sidebar = ops.findSidebar(store.doc, id);
    const node = sidebar ? null : ops.locate(store.doc, id)?.node;
    if (!sidebar && !node) return;

    const view = canvas.frame.contentWindow;
    const fontOf = (x) => parseFloat(view.getComputedStyle(x).fontSize) || 16;
    const contentWidth = (x) => {
      const cs = view.getComputedStyle(x);
      return x.getBoundingClientRect().width - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
    };
    const ctxFor = (dimension) => ({
      parent: dimension === 'width' ? contentWidth(el.parentElement) : el.parentElement.getBoundingClientRect().height,
      root: fontOf(canvas.doc.documentElement), font: fontOf(el), vw: view.innerWidth, vh: view.innerHeight,
    });
    const rect = el.getBoundingClientRect();
    const bp = store.breakpoint;
    const s = (this.session = { type: 'resize', el: canvas.overlay, pointerId: e.pointerId, active: true, values: {} });
    document.body.classList.add('ed-resizing');
    try { canvas.overlay.setPointerCapture(e.pointerId); } catch { /* sin captura */ }

    if (sidebar) {
      const page = el.closest('.k-page');
      const columns = [...page.children].filter((c) => c.matches('.k-sidebar, .k-center'));
      const tracks = view.getComputedStyle(page).gridTemplateColumns.split(' ');
      const index = columns.indexOf(el);
      const center = columns.findIndex((c) => c.matches('.k-center'));
      const unit = sidebar.width?.unit || 'px';
      const ctx = { parent: page.getBoundingClientRect().width, vw: view.innerWidth };
      s.restore = () => { page.style.gridTemplateColumns = ''; };
      s.apply = (x, snap) => {
        const px = sidebar.side === 'left' ? x - rect.left : rect.right - x;
        const len = lengthFromPx(Math.max(1, px), unit, styleSchema.sidebar_width, ctx, snap);
        if (!len) return null;
        const next = tracks.slice();
        next[index] = `${len.value}${len.unit}`;
        if (center >= 0) next[center] = 'minmax(0, 1fr)';
        page.style.gridTemplateColumns = next.join(' ');
        s.values = { width: len };
        return fmt(len);
      };
      s.commit = () => this.ctx.onResizeSidebar(id, s.values.width);
    } else {
      const unitOf = (prop) => {
        const v = ops.effectiveValue(node, bp, 'style', prop);
        return v && typeof v === 'object' ? v.unit : 'px';
      };
      const units = { width: unitOf('width'), min_height: unitOf('min_height') };
      const ranges = { width: styleSchema.style.width.units, min_height: styleSchema.style.min_height.units };
      const ctx = { width: ctxFor('width'), min_height: ctxFor('height') };
      const before = { width: el.style.width, minHeight: el.style.minHeight };
      s.restore = () => Object.assign(el.style, before);
      s.apply = (x, snap, y) => {
        const out = [];
        if (kind === 'e' || kind === 'se') {
          const len = lengthFromPx(Math.max(1, x - rect.left), units.width, ranges.width, ctx.width, snap);
          if (len) { el.style.width = `${len.value}${len.unit}`; s.values.width = len; out.push(`ancho ${fmt(len)}`); }
        }
        if (kind === 's' || kind === 'se') {
          const len = lengthFromPx(Math.max(0, y - rect.top), units.min_height, ranges.min_height, ctx.min_height, snap);
          if (len) { el.style.minHeight = `${len.value}${len.unit}`; s.values.min_height = len; out.push(t('alto mín. {len}', { len: fmt(len) })); }
        }
        return out.join(' · ');
      };
      s.commit = () => this.ctx.onResize(id, s.values);
    }

    s.move = (ev) => {
      if (ev.pointerId !== s.pointerId) return;
      const p = canvas.toFrame(ev.clientX, ev.clientY);
      const text = s.apply(p.x, ev.shiftKey, p.y);
      s.moved = true;
      canvas.draw();
      const stage = this.ctx.stage.getBoundingClientRect();
      canvas.showSize(text, ev.clientX - stage.left, ev.clientY - stage.top);
    };
    s.up = (ev) => {
      if (ev.pointerId !== s.pointerId) return;
      this.swallowClick();
      if (ev.type === 'pointerup' && s.moved && Object.keys(s.values).length) s.commit();
      else s.restore();
      this.cleanup();
    };
    canvas.overlay.addEventListener('pointermove', s.move);
    canvas.overlay.addEventListener('pointerup', s.up);
    canvas.overlay.addEventListener('pointercancel', s.up);
  }
}
