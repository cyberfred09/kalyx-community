// KALYX · Editor visual · Edición directa sobre el lienzo con doble clic (ADR-0023).
//
// El marco sigue sin ejecutar scripts (sandbox sin allow-scripts, ADR-0018): es este módulo, desde
// el documento del editor, quien hace editable el elemento marcado por el servidor con
// data-k-prop, registra sus eventos y lee el resultado. El texto enriquecido se reconstruye y se
// serializa con la lista blanca de richtext.js (nunca innerHTML) y el servidor sanea siempre.
import { h } from './dom.js';
import { fill, serialize, formatBar, bindEditable } from './richtext.js';
import { locate } from './ops.js';
import { t } from '../i18n.js';

export class InlineEditor {
  /**
   * @param {{ canvas, store, widgets, onCommit: (id: string, prop: string, value: string) => void,
   *           onEnd: () => void, onSave: () => void, warn: (message: string) => void }} ctx
   */
  constructor(ctx) {
    this.ctx = ctx;
    this.session = null;
  }

  get active() {
    return this.session !== null;
  }

  /** Propiedad editable en línea de un widget (la marcada "inline" en su props_schema), o null. */
  inlineProp(node) {
    const schema = this.ctx.widgets[node.widget]?.props_schema || {};
    const entry = Object.entries(schema).find(([, def]) => def.inline && (def.type === 'string' || def.type === 'richtext'));
    return entry ? { prop: entry[0], def: entry[1] } : null;
  }

  /** ¿Se puede editar este nodo en el lienzo? */
  canEdit(id) {
    const node = locate(this.ctx.store.doc, id)?.node;
    if (!node || node.type !== 'widget' || !this.inlineProp(node)) return false;
    return Boolean(this.target(id, this.inlineProp(node).prop));
  }

  target(id, prop) {
    const box = this.ctx.canvas.element(id);
    return box ? [...box.querySelectorAll(`[data-k-prop="${prop}"]`)].find((el) => el.closest('[data-k-node]') === box) : null;
  }

  /** Empieza a editar el widget `id`; `point` (coordenadas del documento del editor) coloca el cursor. */
  start(id, point = null) {
    if (this.session) this.end();
    const node = locate(this.ctx.store.doc, id)?.node;
    const found = node && node.type === 'widget' ? this.inlineProp(node) : null;
    const el = found ? this.target(id, found.prop) : null;
    if (!el) return false;

    const { canvas } = this.ctx;
    const doc = el.ownerDocument;
    const abort = new AbortController();
    const signal = abort.signal;
    const rich = found.def.type === 'richtext';
    const session = (this.session = { id, prop: found.prop, def: found.def, el, abort, rich, value: node.props[found.prop] ?? '', bar: null });

    canvas.overlay.classList.add('is-inline'); // la capa deja pasar el ratón al marco
    canvas.setHandles([]);
    el.classList.add('k-ed-inline');
    el.setAttribute('contenteditable', 'true');
    el.setAttribute('spellcheck', 'true');

    if (rich) {
      // Se edita el HTML guardado (enlaces sin la carpeta de instalación), no el renderizado.
      fill(el, session.value);
      const emit = () => this.commit(serialize(el));
      const format = formatBar(el, emit);
      bindEditable(el, { emit, format });
      session.format = format;
      session.bar = h('div', { class: 'ed-inline-bar' }, format.bar, format.linkRow,
        h('button', { type: 'button', class: 'ed-rt-btn ed-inline-done', title: t('Terminar (Esc)'), onclick: () => this.end() }, t('Listo')));
      // Junto a la capa, no dentro: sus manejadores (selección, arrastre con captura del puntero) se quedarían los clics.
      canvas.stage.append(session.bar);
      for (const type of ['pointerdown', 'click', 'dblclick']) session.bar.addEventListener(type, (e) => e.stopPropagation());
    } else {
      el.addEventListener('input', () => this.commit(this.plain(el)), { signal });
      el.addEventListener('paste', (e) => {
        e.preventDefault();
        const text = (e.clipboardData?.getData('text/plain') ?? '').replace(/\s+/g, ' ');
        if (text) doc.execCommand('insertText', false, text);
      }, { signal });
      el.addEventListener('drop', (e) => e.preventDefault(), { signal });
    }

    el.addEventListener('keydown', (e) => {
      const mod = e.ctrlKey || e.metaKey;
      const key = e.key.toLowerCase();
      if (key === 'escape') { e.preventDefault(); this.end(); }
      else if (mod && key === 's') { e.preventDefault(); this.end(); this.ctx.onSave(); }
      else if (!rich && key === 'enter') { e.preventDefault(); this.end(); }
      else if (!rich && mod && ['b', 'i', 'u'].includes(key)) e.preventDefault(); // un título o botón no lleva formato
    }, { signal });

    // Clic fuera del texto (en el marco o en el editor): se termina. Los enlaces del marco no navegan.
    doc.addEventListener('pointerdown', (e) => { if (!el.contains(e.target)) this.end(); }, { capture: true, signal });
    doc.addEventListener('click', (e) => { if (e.target.closest?.('a')) e.preventDefault(); }, { capture: true, signal });
    document.addEventListener('pointerdown', (e) => {
      if (session.bar?.contains(e.target)) return;
      this.end();
    }, { capture: true, signal });
    const follow = () => { canvas.draw(); this.place(); };
    doc.defaultView.addEventListener('scroll', follow, { signal });
    window.addEventListener('resize', follow, { signal });

    el.focus({ preventScroll: true });
    this.caret(doc, el, point);
    this.place();
    session.format?.refresh();
    return true;
  }

  /** Texto plano de un título o botón: una sola línea y como mucho `max` caracteres. */
  plain(el) {
    let text = el.textContent.replace(/\s+/g, ' ');
    const max = this.session.def.max ?? 255;
    if (text.length > max) {
      text = text.slice(0, max);
      this.ctx.warn(t('Máximo {max} caracteres.', { max }));
    }
    return text;
  }

  commit(value) {
    const s = this.session;
    if (!s || value === s.value) return;
    s.value = value;
    this.ctx.onCommit(s.id, s.prop, value);
  }

  /** Termina la edición: el lienzo se vuelve a renderizar desde el documento (main.js). */
  end() {
    const s = this.session;
    if (!s) return;
    if (!s.rich) this.commit(this.plain(s.el).trim() || s.value); // un título vacío no se guarda vacío
    this.session = null;
    s.abort.abort();
    s.el.removeAttribute('contenteditable');
    s.el.classList.remove('k-ed-inline');
    s.bar?.remove();
    this.ctx.canvas.overlay.classList.remove('is-inline');
    this.ctx.onEnd();
  }

  /** Cursor donde se hizo doble clic (o al final del texto). */
  caret(doc, el, point) {
    const sel = doc.getSelection();
    let range = null;
    if (point) {
      const { x, y } = this.ctx.canvas.toFrame(point.x, point.y);
      const pos = doc.caretPositionFromPoint?.(x, y);
      if (pos) {
        range = doc.createRange();
        range.setStart(pos.offsetNode, pos.offset);
      } else range = doc.caretRangeFromPoint?.(x, y) ?? null;
      if (range && !el.contains(range.startContainer)) range = null;
    }
    if (!range) {
      range = doc.createRange();
      range.selectNodeContents(el);
      range.collapse(false);
    }
    sel.removeAllRanges();
    sel.addRange(range);
  }

  /** Coloca la barra flotante encima del texto (o debajo si no cabe). */
  place() {
    const s = this.session;
    if (!s?.bar) return;
    const r = s.el.getBoundingClientRect();
    const height = s.bar.offsetHeight || 40;
    const width = this.ctx.canvas.overlay.clientWidth;
    const top = r.top - height - 8 >= 0 ? r.top - height - 8 : r.bottom + 8;
    s.bar.style.top = `${Math.max(0, top)}px`;
    s.bar.style.left = `${Math.max(4, Math.min(r.left, width - s.bar.offsetWidth - 4))}px`;
  }
}
