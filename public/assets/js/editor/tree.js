// KALYX · Editor visual · Árbol de estructura (ADR-0020, E8): alternativa completa al arrastre.
// Teclado: ↑/↓ recorrer · Inicio/Fin · Intro abrir en el inspector · Alt+↑/↓ mover · Supr borrar · Ctrl+D duplicar.
// Multiselección (E9): Ctrl+clic o Ctrl+Espacio añade/quita · Shift+clic o Shift+↑/↓ amplía entre hermanos.
import { h, clear } from './dom.js';
import { REGION_LABELS } from './labels.js';
import { t } from '../i18n.js';

export class Tree {
  /** @param {{ store, labelFor: (id: string) => string, partRoot?: string|null, actions: { activate, remove, duplicate, shift } }} ctx */
  constructor(root, ctx) {
    this.root = root;
    this.ctx = ctx;
    root.setAttribute('role', 'tree');
    root.setAttribute('aria-label', ctx.partRoot ? t('Estructura de la parte') : t('Estructura de la página'));
    root.setAttribute('aria-multiselectable', 'true');
    root.addEventListener('keydown', (e) => this.onKey(e));
  }

  render() {
    const { store } = this.ctx;
    const doc = store.doc;
    const hadFocus = this.root.contains(document.activeElement);
    clear(this.root);
    const regions = doc.regions;
    let top;
    if (this.ctx.partRoot) {
      // Modo parte (E4): solo la región de la parte.
      const sb = (regions.sidebars || []).find((s) => s.id === this.ctx.partRoot);
      top = [sb ? this.item(sb.id, 1, sb.spaces) : this.region(this.ctx.partRoot, regions[this.ctx.partRoot])];
    } else {
      top = [this.region('header', regions.header), this.region('center_body', regions.center_body)];
      for (const sb of regions.sidebars || []) top.push(this.item(sb.id, 1, sb.part === undefined ? sb.spaces : null, sb.part !== undefined));
      top.push(this.region('footer', regions.footer));
    }
    this.root.append(...top);
    const items = this.items();
    const current = items.find((i) => i.dataset.id === String(store.selected)) || items[0];
    if (current) current.tabIndex = 0;
    if (hadFocus) current?.focus();
  }

  region(key, region) {
    const own = region && Array.isArray(region.spaces);
    return this.item(key, 1, own ? region.spaces : null, !own);
  }

  item(id, level, children, locked = false) {
    const { store, labelFor } = this.ctx;
    const error = store.errors.some((e) => e.id === id);
    const selected = store.selected === id || store.selection.includes(id);
    const li = h('li', {
      role: 'treeitem',
      tabindex: -1,
      data: { id },
      aria: { level, selected: String(selected) },
      class: ['ed-ti', selected ? 'is-selected' : '', locked ? 'is-locked' : '', error ? 'has-error' : '', REGION_LABELS[id] ? 'is-region' : ''].join(' '),
    }, h('span', { class: 'ed-ti-label', title: labelFor(id) }, locked ? '🔒 ' : '', labelFor(id), error ? ' ⚠' : ''));
    li.addEventListener('click', (e) => {
      e.stopPropagation();
      li.focus(); // antes de seleccionar: el redibujado conserva el foco en el árbol (teclado tras el clic)
      if (e.ctrlKey || e.metaKey) store.toggle(id);
      else if (e.shiftKey) store.extend(id);
      else store.select(id);
    });
    if (children && children.length) {
      li.setAttribute('aria-expanded', 'true');
      li.append(h('ul', { role: 'group' }, ...children.map((c) => this.item(c.id, level + 1, c.type === 'space' ? c.children : null))));
    }
    return li;
  }

  items() {
    return [...this.root.querySelectorAll('[role=treeitem]')];
  }

  onKey(e) {
    const items = this.items();
    const current = e.target.closest('[role=treeitem]');
    if (!current) return;
    const i = items.indexOf(current);
    const id = current.dataset.id;
    const { store, actions } = this.ctx;
    const go = (target) => {
      if (!target) return;
      e.preventDefault();
      items.forEach((it) => { it.tabIndex = -1; });
      target.tabIndex = 0;
      target.focus();
      if (e.shiftKey) store.extend(target.dataset.id);
      else store.select(target.dataset.id);
    };
    if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
      e.preventDefault();
      e.stopPropagation();
      actions.shift(id, e.key === 'ArrowUp' ? -1 : 1);
    } else if (e.shiftKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
      // Ampliar solo entre hermanos: salta al anterior/siguiente del mismo nivel.
      e.preventDefault();
      go(e.key === 'ArrowUp' ? current.previousElementSibling : current.nextElementSibling);
    } else if (e.key === 'ArrowDown') go(items[i + 1]);
    else if (e.key === 'ArrowUp') go(items[i - 1]);
    else if (e.key === 'Home') go(items[0]);
    else if (e.key === 'End') go(items[items.length - 1]);
    else if (e.key === ' ' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); store.toggle(id); }
    else if (e.key === 'Enter') { e.preventDefault(); actions.activate(id); }
    // stopPropagation: el árbol se redibuja y el atajo global vería un elemento ya fuera del árbol (y borraría el padre).
    else if (e.key === 'Delete') { e.preventDefault(); e.stopPropagation(); actions.remove(id); }
    else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'd') { e.preventDefault(); e.stopPropagation(); actions.duplicate(id); }
  }
}
