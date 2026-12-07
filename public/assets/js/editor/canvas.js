// KALYX · Editor visual · Lienzo (ADR-0018).
// El marco es un <iframe sandbox="allow-same-origin"> SIN scripts: este módulo (en el documento del
// editor) le inyecta el HTML/CSS renderizados por el servidor y gestiona toda la interacción a través
// de una capa transparente superpuesta (#ed-overlay) que localiza los nodos con elementFromPoint().
import { h, clear } from './dom.js';
import { t } from '../i18n.js';

export const WIDTHS = { lg: null, md: 900, sm: 390 };

export class Canvas {
  constructor({ stage, frame, overlay, base, onPick, onActivate, labelFor }) {
    this.base = base; // carpeta de instalación con barra final ('/kalyx/')
    this.stage = stage;
    this.frame = frame;
    this.overlay = overlay;
    this.onPick = onPick;
    this.onActivate = onActivate;
    this.labelFor = labelFor;
    this.selected = null;
    this.selection = [];        // E9: el resto de la selección múltiple, con su propio recuadro sin asas
    this.extraBoxes = [];
    this.hovered = null;
    this.dragging = false;      // durante un arrastre no se dibuja el recuadro de hover
    this.suppressClickUntil = 0; // el clic que sigue a un arrastre o redimensionado no selecciona
    this.handleKinds = [];      // asas visibles en la selección: 'e' | 's' | 'se' | 'w'
    this.handles = Object.fromEntries(['e', 's', 'se', 'w'].map((k) => [k, h('div', {
      class: `ed-handle ed-handle-${k}`, data: { handle: k }, title: k === 's' ? t('Arrastra para cambiar el alto mínimo') : k === 'se' ? t('Arrastra para cambiar ancho y alto mínimo') : t('Arrastra para cambiar el ancho'),
    })]));
    this.boxes = {
      hover: h('div', { class: 'ed-box ed-hover', 'aria-hidden': 'true' }),
      select: h('div', { class: 'ed-box ed-select', 'aria-hidden': 'true' },
        h('span', { class: 'ed-chip', title: t('Arrastra para mover') }), ...Object.values(this.handles)),
      indicator: h('div', { class: 'ed-indicator', 'aria-hidden': 'true', hidden: true }),
      size: h('div', { class: 'ed-size', 'aria-hidden': 'true', hidden: true }),
    };
    overlay.append(this.boxes.hover, this.boxes.select, this.boxes.indicator, this.boxes.size);
    this.bindEvents();
    new ResizeObserver(() => this.draw()).observe(stage);
  }

  /** Espera a que el marco esté cargado. */
  ready() {
    return new Promise((resolve) => {
      const done = () => resolve();
      if (this.frame.contentDocument?.getElementById('k-editor-root')) done();
      else this.frame.addEventListener('load', done, { once: true });
    });
  }

  get doc() {
    return this.frame.contentDocument;
  }

  /** Aplica el resultado de POST …/render: HTML, CSS, hojas de los widgets y errores. */
  apply(result, errorIds = new Set()) {
    const doc = this.doc;
    const root = doc.getElementById('k-editor-root');
    // HTML generado y saneado por el servidor, dentro de un marco que no ejecuta scripts.
    root.innerHTML = result.html;
    // <style> con el nonce del marco: la CSP permite cambiar su contenido.
    doc.getElementById('k-editor-css').textContent = result.css;
    for (const href of result.assets?.css || []) {
      const url = new URL(this.base + href.replace(/^\/+/, ''), location.href).href;
      if (![...doc.querySelectorAll('link[rel=stylesheet]')].some((l) => l.href === url)) {
        doc.head.append(Object.assign(doc.createElement('link'), { rel: 'stylesheet', href: url }));
      }
    }
    for (const id of errorIds) this.element(id)?.classList.add('k-ed-error');
    this.draw();
  }

  element(id) {
    return id ? this.doc?.querySelector(`[data-k-node="${CSS.escape(id)}"]`) : null;
  }

  /** Punto del documento del editor → coordenadas del marco. */
  toFrame(clientX, clientY) {
    const rect = this.frame.getBoundingClientRect();
    return { x: clientX - rect.left, y: clientY - rect.top };
  }

  /** Cadena de nodos bajo el puntero, del más interno al más externo, con sus rectángulos (geometry.resolveDrop). */
  chainAt(clientX, clientY) {
    const { x, y } = this.toFrame(clientX, clientY);
    let el = this.doc?.elementFromPoint(x, y)?.closest('[data-k-node]');
    const hits = [];
    while (el) {
      hits.push({ id: el.dataset.kNode, type: el.dataset.kType, rect: el.getBoundingClientRect(), locked: el.hasAttribute('data-k-locked') });
      el = el.parentElement?.closest('[data-k-node]');
    }
    return { hits, point: { x, y } };
  }

  /** Hijos directos (con data-k-node) de un contenedor, en orden. */
  childRects(id) {
    const container = this.element(id);
    if (!container) return [];
    return [...container.querySelectorAll('[data-k-node]')]
      .filter((el) => el.parentElement.closest('[data-k-node]') === container)
      .map((el) => ({ id: el.dataset.kNode, rect: el.getBoundingClientRect() }));
  }

  showIndicator(geom) {
    const box = this.boxes.indicator;
    box.hidden = !geom;
    if (!geom) return;
    box.classList.toggle('ed-indicator-box', geom.kind === 'box');
    Object.assign(box.style, { left: geom.left + 'px', top: geom.top + 'px', width: geom.width + 'px', height: geom.height + 'px' });
  }

  /** Medida en vivo junto al puntero mientras se redimensiona. */
  showSize(text, x, y) {
    const box = this.boxes.size;
    box.hidden = !text;
    if (!text) return;
    box.textContent = text;
    Object.assign(box.style, { left: x + 14 + 'px', top: y + 14 + 'px' });
  }

  setHandles(kinds) {
    this.handleKinds = kinds;
    for (const [k, el] of Object.entries(this.handles)) el.hidden = !kinds.includes(k);
  }

  /** Nodo bajo el puntero: { id, type, locked } o null. Dentro de una parte bloqueada, la región entera. */
  pick(clientX, clientY) {
    const rect = this.frame.getBoundingClientRect();
    const el = this.doc?.elementFromPoint(clientX - rect.left, clientY - rect.top);
    if (!el) return null;
    const locked = el.closest('[data-k-locked]');
    const target = locked || el.closest('[data-k-node]');
    if (!target) return null;
    return { id: target.dataset.kNode, type: target.dataset.kType, locked: locked ? Number(locked.dataset.kLocked) : null };
  }

  setBreakpoint(bp) {
    this.stage.style.width = WIDTHS[bp] ? WIDTHS[bp] + 'px' : '';
    this.stage.dataset.bp = bp;
  }

  select(id, selection = id ? [id] : []) {
    this.selected = id;
    this.selection = selection;
    this.draw();
    const el = this.element(id);
    if (el) {
      const r = el.getBoundingClientRect();
      const view = this.frame.contentWindow;
      if (r.bottom < 0 || r.top > view.innerHeight) view.scrollBy(0, r.top - 40);
      this.draw();
    }
  }

  draw() {
    const others = this.selection.filter((id) => id !== this.selected);
    this.place(this.boxes.hover, !this.dragging && this.hovered !== this.selected && !others.includes(this.hovered) ? this.hovered : null);
    this.place(this.boxes.select, this.selected);
    while (this.extraBoxes.length < others.length) {
      const box = h('div', { class: 'ed-box ed-select ed-select-extra', 'aria-hidden': 'true' });
      this.overlay.append(box);
      this.extraBoxes.push(box);
    }
    this.extraBoxes.forEach((box, i) => this.place(box, others[i] ?? null));
    this.boxes.select.classList.toggle('is-multi', others.length > 0);
    const chip = this.boxes.select.firstChild;
    chip.textContent = this.selection.length > 1 ? `${this.selection.length} seleccionados` : this.selected ? this.labelFor(this.selected) : '';
  }

  place(box, id) {
    const el = this.element(id);
    if (!el) {
      box.hidden = true;
      return;
    }
    const r = el.getBoundingClientRect();
    box.hidden = false;
    box.classList.toggle('ed-locked', el.hasAttribute('data-k-locked'));
    Object.assign(box.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
  }

  bindEvents() {
    const o = this.overlay;
    o.addEventListener('pointermove', (e) => {
      const hit = this.pick(e.clientX, e.clientY);
      const id = hit?.id ?? null;
      if (id !== this.hovered) {
        this.hovered = id;
        this.draw();
      }
    });
    o.addEventListener('pointerleave', () => {
      this.hovered = null;
      this.draw();
    });
    o.addEventListener('click', (e) => {
      if (performance.now() < this.suppressClickUntil || e.target.closest('.ed-chip, .ed-handle')) return;
      const hit = this.pick(e.clientX, e.clientY);
      this.onPick(hit, { toggle: e.ctrlKey || e.metaKey, range: e.shiftKey });
    });
    o.addEventListener('dblclick', (e) => {
      if (e.target.closest('.ed-chip, .ed-handle')) return;
      const hit = this.pick(e.clientX, e.clientY);
      if (hit) this.onActivate({ ...hit, point: { x: e.clientX, y: e.clientY } });
    });
    // El marco no recibe eventos (la capa los intercepta): se le reenvía el desplazamiento.
    o.addEventListener('wheel', (e) => {
      e.preventDefault();
      this.frame.contentWindow.scrollBy(e.deltaX, e.deltaY);
      requestAnimationFrame(() => this.draw());
    }, { passive: false });
  }

  /** Vacía el lienzo (p. ej. mientras se recarga). */
  blank() {
    const root = this.doc?.getElementById('k-editor-root');
    if (root) clear(root);
  }
}
