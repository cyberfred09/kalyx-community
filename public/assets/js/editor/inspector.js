// KALYX · Editor visual · Inspector (ADR-0020): formularios generados a partir de props_schema y style_schema.
import { h, clear, announce } from './dom.js';
import * as ops from './ops.js';
import { REGION_LABELS, valueLabel, nodeLabel } from './labels.js';
import { richTextControl, completeHref, hrefProblem } from './richtext.js';
import { mediaControl } from './media.js';
import { t } from '../i18n.js';

const STEP = { px: 1, '%': 1, rem: 0.25, em: 0.25, vw: 1, vh: 1 };
const SLIDER_MAX = { px: 1200 };
const BP_NAMES = { lg: 'escritorio', md: 'tablet', sm: t('móvil') };
/** Catálogo de fuentes (style_schema.fonts) y tipografía del sitio, para el control "font". */
const FONTS = { catalog: {}, categories: {}, base: '', site: {}, registered: false };

export class Inspector {
  /**
   * @param {HTMLElement} root
   * @param {{ store, widgets: Record<string, {label: string, props_schema: object}>, styleSchema: object,
   *           parts: Record<number, {name: string, region: string}>, partUrl: (id: number) => string }} ctx
   */
  constructor(root, ctx) {
    this.root = root;
    this.ctx = ctx;
    FONTS.catalog = ctx.styleSchema.fonts || {};
    FONTS.categories = ctx.styleSchema.font_categories || {};
    FONTS.base = ctx.fontsBase || '';
    FONTS.site = ctx.typography || {};
  }

  render() {
    const { store } = this.ctx;
    const doc = store.doc;
    const id = store.selected;
    clear(this.root);
    this.root.append(h('div', { class: 'ed-insp-bp' }, t('Editando: {breakpoint}', { breakpoint: BP_NAMES[store.breakpoint] })));

    const part = this.ctx.part;
    if (part && (id === null || (id !== part.rootId && (REGION_LABELS[id] || ops.findSidebar(doc, id))))) return this.partInfo(id);
    if (store.multi) return this.multi(store.selection);
    if (id === null) return this.page(doc);
    if (REGION_LABELS[id]) return this.region(doc, id);
    if (ops.findSidebar(doc, id)) return this.sidebar(doc, id);
    const found = ops.locate(doc, id);
    if (!found) return this.page(doc);
    return found.node.type === 'space' ? this.space(found.node) : this.widget(found.node);
  }

  // ------------------------------------------------------------------ Secciones

  page(doc) {
    const s = this.ctx.styleSchema;
    this.title(t('Página'), t('Ajustes generales. Selecciona un elemento en el lienzo o en la estructura para editarlo.'));
    this.commonNote();
    const set = (prop) => (value) => this.commitSettings(prop, value);
    this.group(t('Página'), [
      this.field(t('Ancho de la página'), pageWidthControl(s.page_width, doc.settings.max_width, set('max_width'))),
      this.field(t('Apilar en una columna por debajo de'), enumControl({ values: ['md', 'sm'] }, doc.settings.stack_below, undefined, set('stack_below'), false)),
      this.field(t('Fondo'), colorControl(doc.settings.background, undefined, set('background'))),
    ]);
    this.accessGroup(doc.settings.access, set('access'), true);
  }

  /**
   * «Visible para» (C12): todos, miembros de cualquier plan, de unos planes o (Spaces y widgets)
   * solo quien no es miembro. Lo filtra el servidor: lo reservado no llega al HTML de quien no lo ve.
   */
  accessGroup(value, set, isPage = false) {
    const m = this.ctx.membership;
    if (!m) {
      if (value) this.group(t('Visible para'), [h('p', { class: 'hint' }, t('Tiene una regla de acceso, pero el módulo Membresías está desactivado: lo reservado a miembros no se muestra a nadie.'))]);
      return;
    }
    this.group(t('Visible para'), [accessControl(value, set, isPage, m, this.ctx.base)], !value);
  }

  nodeAccess(node) {
    this.accessGroup(node.access, (value) => this.ctx.store.commit(ops.update(this.ctx.store.doc, node.id, (n) => {
      if (value === undefined) delete n.access;
      else n.access = value;
    }), { merge: `${node.id}:access`, source: 'inspector' }));
  }

  /** Modo parte (E4): ficha de la parte, o la zona que no pertenece a ella (el centro de la página). */
  partInfo(id) {
    const part = this.ctx.part;
    if (id === 'center_body') {
      this.title(t('Contenido de la página'), t('Aquí irá el contenido propio de cada página. En el editor de una parte no se puede editar.'));
      return;
    }
    const where = part.usage === 1 ? t('1 página') : t('{usage} páginas', { usage: part.usage });
    this.title(part.name, t('Selecciona un elemento en el lienzo o en la estructura para editarlo.'));
    this.root.append(h('p', { class: 'hint' }, part.isDefault
      ? (part.region === 'header'
        ? t('Es la cabecera por defecto: la usan todas las páginas que heredan la región ({where} con borrador o versión publicada).', { where })
        : t('Es el pie por defecto: lo usan todas las páginas que heredan la región ({where} con borrador o versión publicada).', { where }))
      : t('La usan {where}.', { where })));
    this.root.append(h('p', { class: 'hint' }, t('Las partes no tienen borrador: al guardar, el cambio se ve al instante en todas las páginas que la usan.')));
    const select = h('button', { type: 'button', class: 'btn btn-ghost', onclick: () => this.ctx.store.select(part.rootId) }, t('Estilo de la parte'));
    this.root.append(select);
  }

  region(doc, key) {
    const region = doc.regions[key];
    this.title(REGION_LABELS[key]);
    if (region.enabled === false || region.part !== undefined) {
      const part = region.part;
      this.root.append(h('p', { class: 'hint' }, region.enabled === false
        ? t('Esta región está oculta en esta página. Se cambia en la ficha de la página (Regiones).')
        : t('Esta región viene de una parte reutilizable: se edita en su propio editor y el cambio afecta a todas las páginas que la usan.')));
      this.partLink(part === 'default' ? null : part, part === 'default' ? t('Ver partes reutilizables') : t('Editar esta parte'));
      return;
    }
    if (this.ctx.part) this.root.append(h('p', { class: 'hint' }, t('Estilo de la parte entera (fondo, relleno, bordes…). Los elementos se añaden desde la paleta.')));
    else this.commonNote();
    this.styleGroups(region, (prop, value) => this.ctx.store.commit(ops.updateRegion(this.ctx.store.doc, key, (r) => ops.setProp(r, 'lg', 'style', prop, value)),
      { merge: `${key}:style.${prop}`, source: 'inspector' }), 'lg', ['self_align']);
  }

  sidebar(doc, id) {
    const sb = ops.findSidebar(doc, id);
    const s = this.ctx.styleSchema;
    const set = (prop) => (value) => this.ctx.store.commit(ops.update(this.ctx.store.doc, id, (n) => { n[prop] = value; }), { merge: `${id}:${prop}`, source: 'inspector' });
    if (this.ctx.part) {
      // El lado, el ancho y el comportamiento en móvil los decide cada página al colocar el sidebar.
      this.title(this.ctx.part.name, t('Estilo del sidebar entero. El lado, el ancho y su comportamiento en pantallas pequeñas se eligen en cada página.'));
      this.styleGroups(sb, (prop, value) => this.ctx.store.commit(ops.update(this.ctx.store.doc, id, (n) => ops.setProp(n, 'lg', 'style', prop, value)),
        { merge: `${id}:style.${prop}`, source: 'inspector' }), 'lg', ['self_align']);
      return;
    }
    this.title(nodeLabel(doc, id, this.ctx.widgets, this.ctx.parts));
    this.commonNote();
    this.group(t('Colocación'), [
      this.field(t('Lado'), enumControl({ values: ['left', 'right'] }, sb.side, undefined, set('side'), false)),
      this.field(t('Ancho'), lengthControl({ units: s.sidebar_width, auto: false }, sb.width, undefined, set('width'), false)),
      this.field(t('Fijo al hacer scroll'), boolControl(sb.sticky, set('sticky'))),
      this.field(t('En pantallas pequeñas'), enumControl({ values: ['before', 'after', 'hidden'] }, sb.mobile, undefined, set('mobile'), false)),
    ]);
    if (sb.part !== undefined) {
      this.root.append(h('p', { class: 'hint' }, t('El contenido viene de una parte reutilizable.')));
      this.partLink(sb.part, t('Editar esta parte'));
      return;
    }
    this.styleGroups(sb, (prop, value) => this.ctx.store.commit(ops.update(this.ctx.store.doc, id, (n) => ops.setProp(n, 'lg', 'style', prop, value)),
      { merge: `${id}:style.${prop}`, source: 'inspector' }), 'lg', ['self_align']);
  }

  space(node) {
    this.title(nodeLabel(this.ctx.store.doc, node.id, this.ctx.widgets));
    this.bpReset(node);
    const bp = this.ctx.store.breakpoint;
    const layout = this.ctx.styleSchema.layout;
    const controls = Object.entries(layout)
      .filter(([prop]) => !['columns', 'rows'].includes(prop) || ops.effectiveValue(node, bp, 'layout', 'display') === 'grid')
      .filter(([prop]) => !['direction', 'wrap'].includes(prop) || ops.effectiveValue(node, bp, 'layout', 'display') !== 'grid')
      .map(([prop, def]) => this.nodeField(node, 'layout', prop, def));
    const align = this.ctx.styleSchema.style.text_align;
    if (align) controls.push(this.nodeField(node, 'style', 'text_align', { ...align, label: t('Alineación del texto') }));
    this.group(t('Disposición'), controls);
    this.positionField(node);
    this.gridGroup(node);
    this.cellGroup(node);
    this.spanGroup(node);
    this.styleGroups(node, null, bp, ['text_align', 'self_align']);
    this.containerGroup(node);
    this.nodeAccess(node);
  }

  /** E9: varios elementos (hermanos). Acciones de grupo y el estilo que comparten. */
  multi(ids) {
    const { store } = this.ctx;
    const doc = store.doc;
    const bp = store.breakpoint;
    const nodes = ids.map((id) => ops.locate(doc, id)?.node).filter(Boolean);
    this.title(t('{n} elementos seleccionados', { n: nodes.length }), t('Ctrl+clic añade o quita; Shift+clic amplía; Esc vuelve a uno solo. Arrastra la etiqueta (o cualquiera de ellos) para moverlos juntos.'));
    const act = (label, fn, title) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm', title, onclick: fn }, label);
    const a = this.ctx.actions;
    this.root.append(h('div', { class: 'button-row' },
      act(t('Agrupar en contenedor'), () => a.group(), t('Ctrl+G')),
      act(t('Duplicar'), () => a.duplicate(), t('Ctrl+D')),
      act(t('Eliminar'), () => a.remove(), t('Supr'))));
    // Estilo común: si todos tienen el mismo valor se muestra; si no, «valores distintos». Cambiarlo los iguala.
    // Solo los grupos que tienen sentido para todos los seleccionados (un Space los admite todos).
    const all = Object.values(this.ctx.styleSchema.style).map((d) => d.group_id);
    const allowedFor = (n) => new Set(n.type === 'widget' ? (this.ctx.widgets[n.widget]?.style_groups ?? all) : all);
    const sets = nodes.map(allowedFor);
    const groups = new Map();
    for (const [prop, def] of Object.entries(this.ctx.styleSchema.style)) {
      if (!sets.every((set) => set.has(def.group_id))) continue;
      if (def.group_id === 'motion' && bp !== 'lg') continue;
      const values = nodes.map((n) => ops.ownValue(n, bp, 'style', prop));
      const same = values.every((v) => JSON.stringify(v) === JSON.stringify(values[0]));
      const set = (value) => store.commit(ops.updateMany(store.doc, ids, (n) => ops.setProp(n, bp, 'style', prop, value)),
        { merge: `multi:${ids.join(',')}:style.${prop}:${bp}`, source: 'inspector' });
      const field = this.field(def.label, control(def, same ? values[0] : undefined, undefined, set, prop), same ? null : t('Valores distintos: al cambiarlo se aplica a todos.'));
      if (!groups.has(def.group_id)) groups.set(def.group_id, { name: def.group, fields: [] });
      groups.get(def.group_id).fields.push(field);
    }
    for (const [id, g] of groups) this.group(g.name, g.fields, !['size', 'spacing'].includes(id));
  }

  /** Celda de una tabla: seleccionar su fila o su columna entera (E9). */
  cellGroup(node) {
    const found = ops.locate(this.ctx.store.doc, node.id);
    if (found?.parentRef.type !== 'space' || !ops.gridInfo(this.ctx.store.doc, found.parentRef.id)) return;
    const a = this.ctx.actions;
    this.group(t('Celda'), [
      h('div', { class: 'button-row' },
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => a.selectLine(node.id, 'row') }, t('Seleccionar fila')),
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => a.selectLine(node.id, 'col') }, t('Seleccionar columna'))),
      h('p', { class: 'hint' }, t('Con la fila o columna seleccionada puedes cambiar a la vez el fondo, el relleno, el texto…')),
    ]);
  }

  /** Deshacer un contenedor sacando su contenido a su lugar (E9). */
  containerGroup(node) {
    if (!node.children.length) return;
    this.group(t('Contenedor'), [
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm', title: t('Ctrl+Shift+G'), onclick: () => this.ctx.actions.ungroup(node.id) }, t('Desagrupar')),
      h('p', { class: 'hint' }, t('Saca su contenido a su lugar y quita este contenedor (con su estilo). Para agrupar: selecciona varios con Ctrl+clic y pulsa Ctrl+G.')),
    ], true);
  }

  /** «Traducir este bloque»: De / A y botón (traducción asistida). */
  translateBlockControl(node) {
    const { from, to, names, providers, provider } = this.ctx.translateBlock.languages();
    const select = (id, value) => h('select', { id }, Object.entries(names).map(([code, name]) => h('option', { value: code, selected: code === value }, name)));
    const fromSel = select('ed-tb-from', from);
    const toSel = select('ed-tb-to', to);
    const swap = h('button', { type: 'button', class: 'btn btn-ghost btn-sm', title: t('Intercambiar idiomas'), 'aria-label': t('Intercambiar idiomas'),
      onclick: () => { const v = fromSel.value; fromSel.value = toSel.value; toSel.value = v; } }, '⇄');
    const go = h('button', { type: 'button', class: 'btn btn-sm', id: 'ed-translate-block', onclick: (e) => {
      e.currentTarget.disabled = true;
      this.ctx.translateBlock.run(node, fromSel.value, toSel.value, provSel.value);
    } }, t('Traducir'));
    const provSel = h('select', { id: 'ed-tb-provider' }, Object.entries(providers).map(([code, name]) => h('option', { value: code, selected: code === provider }, name)));
    return h('fieldset', { class: 'ed-insp-translate' }, [
      h('legend', {}, t('Traducir este bloque')),
      h('div', { class: 'ed-tb-row' }, [
        h('label', { for: 'ed-tb-from' }, t('De')), fromSel, swap,
        h('label', { for: 'ed-tb-to' }, t('A')), toSel,
      ]),
      h('div', { class: 'ed-tb-row' }, [h('label', { for: 'ed-tb-provider' }, t('Con')), provSel, go]),
      h('p', { class: 'hint' }, t('Traduce el texto actual del bloque. No se guarda hasta que pulses Guardar.')),
    ]);
  }

  widget(node) {
    const widget = this.ctx.widgets[node.widget];
    this.title(widget?.label ?? node.widget);
    this.bpReset(node);
    const props = Object.entries(widget?.props_schema || {}).map(([prop, def]) => this.field(def.label || prop, propControl(def, node.props[prop], (value) => {
      this.ctx.store.commit(ops.update(this.ctx.store.doc, node.id, (n) => {
        if (value === undefined) delete n.props[prop];
        else n.props[prop] = value;
      }), { merge: `${node.id}:props.${prop}`, source: 'inspector' });
    }, this.ctx), def.type === 'richtext' ? t('Al pegar se inserta texto sin formato. En la vista </> se admiten p, br, strong, em, u, s, a, ul, ol, li, blockquote, h2–h4 y code; el resto se elimina.') : null));
    // Solo los grupos de estilo que tienen sentido para este widget (style_groups del servidor).
    const allowed = new Set(widget?.style_groups ?? Object.values(this.ctx.styleSchema.style).map((d) => d.group_id));
    // Fuente y alineación del texto junto al contenido, en los widgets con tipografía.
    const quick = allowed.has('typography') ? ['font_family', 'text_align'].filter((p) => this.ctx.styleSchema.style[p]) : [];
    for (const prop of quick) props.push(this.nodeField(node, 'style', prop, this.ctx.styleSchema.style[prop]));
    if (this.ctx.translateBlock && widget?.translatable) props.unshift(this.translateBlockControl(node));
    this.group(t('Contenido'), props);
    if (allowed.has('position')) this.positionField(node);
    this.spanGroup(node);
    this.styleGroups(node, null, this.ctx.store.breakpoint, [...quick, 'self_align'], allowed);
    this.nodeAccess(node);
  }

  /** «Posición en su contenedor»: izquierda, centro, derecha o ancho completo (style.self_align). */
  positionField(node) {
    const def = this.ctx.styleSchema.style.self_align;
    if (!def) return;
    this.group(t('Posición'), [this.nodeField(node, 'style', 'self_align', def)]);
  }

  // ------------------------------------------------------------------ Piezas

  /** Filas y columnas de una rejilla de celdas (las tablas): añadir o quitar sin arrastrar. */
  gridGroup(node) {
    const info = ops.gridInfo(this.ctx.store.doc, node.id);
    if (!info) return;
    const run = (fn, message) => () => {
      try {
        const next = fn(this.ctx.store.doc, node.id);
        if (next !== this.ctx.store.doc) {
          this.ctx.store.commit(next, { select: node.id });
          announce(message);
        }
      } catch (e) {
        this.ctx.warn?.(e.message);
      }
    };
    const btn = (label, fn, message, disabled) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm', disabled, onclick: run(fn, message) }, label);
    this.group(t('Filas y columnas'), [
      h('p', { class: 'hint' }, t('{filas, plural, one {1 fila} other {{filas} filas}} × {columnas, plural, one {1 columna} other {{columnas} columnas}}. Las nuevas copian el formato de la última, vacías.', { filas: info.rows, columnas: info.cols })),
      h('div', { class: 'button-row' },
        btn('+ Fila', ops.addGridRow, t('Fila añadida')),
        btn('− Fila', ops.removeGridRow, t('Última fila quitada'), info.rows <= 1),
        btn('+ Columna', ops.addGridColumn, t('Columna añadida'), info.cols >= 12),
        btn('− Columna', ops.removeGridColumn, t('Última columna quitada'), info.cols <= 1)),
    ]);
    this.gridLinesGroup(node);
  }

  /** Líneas internas de una tabla: grosor (0 = sin líneas) y color, en el punto de corte activo. */
  gridLinesGroup(node) {
    const { store } = this.ctx;
    const bp = store.breakpoint;
    const lines = ops.gridLines(node, bp);
    const commit = (key, fn) => store.commit(ops.update(store.doc, node.id, fn), { merge: `${node.id}:gridlines.${key}:${bp}`, source: 'inspector' });
    const width = intControl({ min: 0, max: 20 }, lines.width, undefined, (v) => commit('width', (n) => ops.setGridLineWidth(n, bp, v)));
    const color = colorControl(lines.color, undefined, (v) => commit('color', (n) => ops.setProp(n, bp, 'style', 'background', v)));
    this.group(t('Líneas internas'), [
      this.field(t('Grosor (px)'), width, lines.width === undefined ? t('La separación está en otra unidad; escribe un grosor en px para usarla como líneas.') : t('0 = sin líneas. El borde exterior va aparte, en «Color y borde».')),
      this.field(t('Color de las líneas'), color, t('Es el fondo de la tabla, que se ve entre las celdas (las celdas deben tener fondo propio).')),
    ]);
  }

  /** Enlace al editor de una parte (o al listado), solo si quien edita tiene layout.manage. */
  partLink(partId, label) {
    const href = this.ctx.partUrl(partId);
    if (href) this.root.append(h('a', { class: 'btn btn-ghost', href }, label));
    else this.root.append(h('p', { class: 'hint' }, t('Las partes las edita quien tiene permiso de Diseño.')));
  }

  styleGroups(node, setter, bp, skip = [], allowed = null) {
    const groups = new Map();
    for (const [prop, def] of Object.entries(this.ctx.styleSchema.style)) {
      if (skip.includes(prop) || (allowed && !allowed.has(def.group_id))) continue;
      // La animación al aparecer (V4-c1) es del nodo entero: no por tamaño de pantalla ni en regiones y barras.
      if (def.group_id === 'motion' && (setter || (bp && bp !== 'lg'))) continue;
      if (!groups.has(def.group_id)) groups.set(def.group_id, { name: def.group, fields: [] });
      groups.get(def.group_id).fields.push(setter
        ? this.field(def.label, control(def, node.style?.[prop], undefined, (value) => setter(prop, value), prop))
        : this.nodeField(node, 'style', prop, def));
    }
    for (const [id, g] of groups) this.group(g.name, g.fields, !['size', 'spacing', 'typography'].includes(id));
  }

  spanGroup(node) {
    const found = ops.locate(this.ctx.store.doc, node.id);
    if (found?.parentRef.type !== 'space') return;
    const parent = ops.locate(this.ctx.store.doc, found.parentRef.id)?.node;
    if (ops.effectiveValue(parent, this.ctx.store.breakpoint, 'layout', 'display') !== 'grid') return;
    this.group(t('Rejilla'), Object.entries(this.ctx.styleSchema.span).map(([prop, def]) => this.nodeField(node, 'span', prop, def)));
  }

  /** Campo de un Space o widget que respeta el punto de corte activo (anulación + valor heredado). */
  nodeField(node, section, prop, def) {
    const { store } = this.ctx;
    const bp = store.breakpoint;
    const own = ops.ownValue(node, bp, section, prop);
    const inherited = bp === 'lg' ? undefined : ops.effectiveValue(node, bp === 'sm' ? 'md' : 'lg', section, prop);
    return this.field(def.label, control(def, own, inherited, (value) => {
      store.commit(ops.update(store.doc, node.id, (n) => ops.setProp(n, bp, section, prop, value)), { merge: `${node.id}:${section}.${prop}:${bp}`, source: 'inspector' });
    }, prop), null, own !== undefined && bp !== 'lg');
  }

  /** En tablet o móvil: cuántos ajustes propios tiene el nodo en este tamaño y un botón para quitarlos. */
  bpReset(node) {
    const { store } = this.ctx;
    const bp = store.breakpoint;
    const own = node.responsive?.[bp];
    if (bp === 'lg' || !own) return;
    const count = Object.values(own).reduce((n, map) => n + Object.keys(map || {}).length, 0);
    this.root.append(h('div', { class: 'ed-bp-reset' },
      h('span', {}, t('{n, plural, one {1 ajuste propio} other {{n} ajustes propios}} en {pantalla}', { n: count, pantalla: BP_NAMES[bp] })),
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => {
        store.commit(ops.clearBreakpoint(store.doc, node.id, bp));
      } }, t('Quitar'))));
  }

  commitSettings(prop, value) {
    const { store } = this.ctx;
    const doc = structuredClone(store.doc);
    if (value === undefined) delete doc.settings[prop];
    else doc.settings[prop] = value;
    store.commit(doc, { merge: `settings.${prop}`, source: 'inspector' });
  }

  commonNote() {
    if (this.ctx.store.breakpoint !== 'lg') this.root.append(h('p', { class: 'hint' }, t('Estos ajustes son comunes a todos los tamaños de pantalla.')));
  }

  title(text, hint = null) {
    this.root.append(h('h2', { class: 'ed-insp-title' }, text));
    if (hint) this.root.append(h('p', { class: 'hint' }, hint));
  }

  group(name, fields, collapsed = false) {
    const list = fields.filter(Boolean);
    if (!list.length) return;
    this.root.append(h('details', { class: 'ed-group', open: !collapsed }, h('summary', {}, name), ...list));
  }

  field(label, controlEl, hint = null, overridden = false) {
    const id = 'f' + Math.random().toString(36).slice(2, 9);
    const badge = overridden ? h('span', { class: 'ed-badge', title: t('Anula el valor de tamaños mayores') }, 'anulado') : null;
    const group = controlEl.getAttribute('role') === 'group' ? controlEl : controlEl.querySelector(':scope > [role=group]');
    if (group) {
      group.setAttribute('aria-labelledby', id);
      return h('div', { class: 'ed-field' + (overridden ? ' ed-overridden' : '') },
        h('label', { id }, label, badge), controlEl, hint ? h('p', { class: 'hint' }, hint) : null);
    }
    const input = controlEl.matches('input, select, textarea') ? controlEl : controlEl.querySelector('input, select, textarea');
    if (input && !input.id) input.id = id;
    return h('div', { class: 'ed-field' + (overridden ? ' ed-overridden' : '') },
      h('label', { for: input?.id ?? id }, label, badge),
      controlEl,
      hint ? h('p', { class: 'hint' }, hint) : null);
  }
}

// ------------------------------------------------------------------ Controles por tipo (style_schema)

function control(def, value, inherited, set, prop = null) {
  if (prop === 'text_align' && def.type === 'enum') return alignControl(def, value, inherited, set);
  if (prop === 'self_align' && def.type === 'enum') return alignControl(def, value, inherited, set, positionIcon);
  switch (def.type) {
    case 'length': return lengthControl(def, value, inherited, set);
    case 'box': return boxControl(def, value, inherited, set);
    case 'color': return colorControl(value, inherited, set);
    case 'int': return intControl(def, value, inherited, set);
    case 'enum': return enumControl(def, value, inherited, set);
    case 'font': return fontControl(value, inherited, set);
    case 'bool': return triBoolControl(value, inherited, set);
    default: return h('span', { class: 'hint' }, t('Tipo no soportado: {type}', { type: def.type }));
  }
}

function clearButton(value, set) {
  return h('button', { type: 'button', class: 'ed-clear', title: t('Quitar este ajuste'), aria: { label: t('Quitar este ajuste') }, disabled: value === undefined, onclick: () => set(undefined) }, '×');
}

function describe(v) {
  if (v === undefined) return '';
  if (v === 'auto') return 'auto';
  if (Array.isArray(v)) return v.join(' ');
  if (typeof v === 'object') return `${v.value}${v.unit}`;
  return valueLabel(v);
}

function inheritedNote(inherited) {
  return inherited !== undefined ? h('span', { class: 'ed-inherited' }, `hereda: ${describe(inherited)}`) : null;
}

export function lengthControl(def, value, inherited, set, removable = true) {
  const units = Object.keys(def.units);
  const shown = value ?? inherited;
  let unit = shown === 'auto' ? 'auto' : shown?.unit ?? units[0];
  const number = h('input', { type: 'number', class: 'ed-num', inputmode: 'decimal', value: value && value !== 'auto' ? value.value : '', placeholder: shown && shown !== 'auto' ? shown.value : '' });
  const unitSel = h('select', { class: 'ed-unit', aria: { label: t('Unidad') } }, ...units.map((u) => h('option', { value: u, selected: u === unit }, u)), def.auto ? h('option', { value: 'auto', selected: unit === 'auto' }, 'auto') : null);
  const slider = h('input', { type: 'range', class: 'ed-slider', aria: { label: t('Ajuste deslizante') } });
  // Indicador del valor del deslizador («1200 px», «85 %»).
  const out = h('output', { class: 'ed-out' });
  const read = () => { out.textContent = unit === 'auto' ? 'auto' : `${slider.value} ${unit}`; };
  const sync = () => {
    const [min, max] = def.units[unit] || [0, 100];
    Object.assign(slider, { min, max: Math.min(max, SLIDER_MAX[unit] ?? max), step: STEP[unit] ?? 1, disabled: unit === 'auto' });
    number.disabled = unit === 'auto';
    number.min = min;
    number.max = max;
    number.step = STEP[unit] ?? 1;
    slider.value = number.value || number.placeholder || min;
    read();
  };
  const emit = (raw) => {
    if (unit === 'auto') return set('auto');
    if (raw === '' || raw === null) return set(undefined);
    const [min, max] = def.units[unit];
    const n = Math.min(max, Math.max(min, Number(raw)));
    if (!Number.isFinite(n)) return;
    set({ value: Math.round(n * 1000) / 1000, unit });
  };
  number.addEventListener('input', () => { slider.value = number.value; read(); emit(number.value); });
  slider.addEventListener('input', () => { number.value = slider.value; read(); emit(slider.value); });
  unitSel.addEventListener('change', () => { unit = unitSel.value; sync(); emit(unit === 'auto' ? 'auto' : number.value || number.placeholder || ''); });
  sync();
  return h('div', { class: 'ed-length' }, h('div', { class: 'ed-row' }, number, unitSel, removable ? clearButton(value, set) : null),
    h('div', { class: 'ed-row ed-slider-row' }, slider, out), inheritedNote(value === undefined ? inherited : undefined));
}

/**
 * Ancho de la página: accesos rápidos («Contenido» y «Ancho completo») y el control de longitud
 * con su deslizador. En % el deslizador va del mínimo al 100 % del ancho de la ventana.
 */
function pageWidthControl(units, value, set) {
  // El inspector no se redibuja al cambiar ajustes de página: el control lleva su propio estado.
  let current = value;
  const box = h('div', { class: 'ed-page-width' });
  const PRESETS = [
    [t('Contenido · 1200 px'), 1200, 'px', t('Ancho habitual de lectura, centrado')],
    [t('Ancho completo · 100 %'), 100, '%', t('La página ocupa todo el ancho de la pantalla')],
  ];
  const is = (v, u) => current?.value === v && current?.unit === u;
  const buttons = PRESETS.map(([label, v, u, title]) => h('button', { type: 'button', title, onclick: () => { current = { value: v, unit: u }; set(current); draw(); } }, label));
  const mark = () => buttons.forEach((btn, i) => {
    const on = is(PRESETS[i][1], PRESETS[i][2]);
    btn.className = 'btn btn-sm' + (on ? '' : ' btn-ghost');
    btn.setAttribute('aria-pressed', on ? 'true' : 'false');
  });
  // Al arrastrar el deslizador solo se actualizan los botones (redibujar lo interrumpiría).
  const draw = () => {
    clear(box).append(
      h('div', { class: 'ed-row ed-presets' }, ...buttons),
      lengthControl({ units, auto: false }, current, undefined, (v) => { current = v; set(v); mark(); }, false),
      h('p', { class: 'hint' }, t('En % la página se adapta al ancho de la pantalla; en px tiene un tope fijo y se centra.')));
    mark();
  };
  draw();
  return box;
}

function boxControl(def, value, inherited, set) {
  const sides = [t('Arriba'), t('Derecha'), t('Abajo'), t('Izquierda')];
  const shown = value ?? inherited;
  const inputs = sides.map((name, i) => h('input', { type: 'number', class: 'ed-num', min: def.min, max: def.max, step: 1, title: name, aria: { label: name + ' (px)' }, value: value ? value[i] : '', placeholder: shown ? shown[i] : '0' }));
  const link = h('input', { type: 'checkbox', checked: !value || value.every((v) => v === value[0]), title: t('Mismo valor en los cuatro lados') });
  const emit = (source) => {
    if (link.checked) inputs.forEach((i) => { i.value = source.value; });
    if (inputs.every((i) => i.value === '')) return set(undefined);
    set(inputs.map((i) => Math.min(def.max, Math.max(def.min, Math.round(Number(i.value || 0))))));
  };
  inputs.forEach((i) => i.addEventListener('input', () => emit(i)));
  return h('div', { class: 'ed-box4' }, h('div', { class: 'ed-row' }, ...inputs, clearButton(value, set)),
    h('label', { class: 'ed-check' }, link, t('Enlazar los 4 lados (px)')), inheritedNote(value === undefined ? inherited : undefined));
}

function expandHex(hex) {
  if (!hex) return '#000000';
  if (hex.length === 4) return '#' + [...hex.slice(1)].map((c) => c + c).join('');
  return hex.slice(0, 7);
}

export function colorControl(value, inherited, set) {
  const picker = h('input', { type: 'color', value: expandHex(value ?? inherited), aria: { label: t('Selector de color') } });
  const text = h('input', { type: 'text', class: 'ed-hex', value: value ?? '', placeholder: inherited ?? '#rrggbb', maxlength: 9, spellcheck: 'false' });
  picker.addEventListener('input', () => { text.value = picker.value; set(picker.value); });
  text.addEventListener('change', () => {
    const v = text.value.trim();
    if (v === '') return set(undefined);
    if (/^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(v)) { picker.value = expandHex(v); set(v.toLowerCase()); }
    else text.setCustomValidity(t('Usa #rgb, #rrggbb o #rrggbbaa'));
    text.reportValidity();
  });
  text.addEventListener('input', () => text.setCustomValidity(''));
  return h('div', { class: 'ed-row' }, picker, text, clearButton(value, set));
}

function intControl(def, value, inherited, set) {
  const number = h('input', { type: 'number', class: 'ed-num', min: def.min, max: def.max, step: 1, value: value ?? '', placeholder: inherited ?? '' });
  const slider = h('input', { type: 'range', class: 'ed-slider', min: def.min, max: def.max, step: 1, value: value ?? inherited ?? def.min, aria: { label: t('Ajuste deslizante') } });
  const emit = (raw) => (raw === '' ? set(undefined) : set(Math.min(def.max, Math.max(def.min, Math.round(Number(raw))))));
  number.addEventListener('input', () => { slider.value = number.value; emit(number.value); });
  slider.addEventListener('input', () => { number.value = slider.value; emit(slider.value); });
  return h('div', { class: 'ed-length' }, h('div', { class: 'ed-row' }, number, clearButton(value, set)), slider);
}

export function enumControl(def, value, inherited, set, removable = true) {
  const select = h('select', {},
    removable ? h('option', { value: '' }, inherited !== undefined ? `— (hereda: ${describe(inherited)})` : '—') : null,
    ...def.values.map((v) => h('option', { value: v, selected: String(value) === String(v) }, def.labels?.[v] ?? valueLabel(v))));
  select.addEventListener('change', () => set(select.value === '' ? undefined : select.value));
  return select;
}

// Iconos de alineación: 4 líneas (x1, x2) en un lienzo de 16×16, dibujadas con DOM (sin innerHTML).
const ALIGN_LINES = {
  left: [[1, 15], [1, 10], [1, 15], [1, 8]],
  center: [[1, 15], [3.5, 12.5], [1, 15], [4.5, 11.5]],
  right: [[1, 15], [6, 15], [1, 15], [8, 15]],
  justify: [[1, 15], [1, 15], [1, 15], [1, 15]],
};

function alignIcon(kind) {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 16 16');
  svg.setAttribute('aria-hidden', 'true');
  (ALIGN_LINES[kind] || ALIGN_LINES.justify).forEach(([x1, x2], i) => {
    const line = document.createElementNS(NS, 'line');
    const y = String(2.5 + i * 3.7);
    for (const [k, v] of Object.entries({ x1: String(x1), x2: String(x2), y1: y, y2: y })) line.setAttribute(k, v);
    svg.append(line);
  });
  return svg;
}

/** Iconos de posición: un bloque dentro del contenedor (líneas verticales a los lados). */
function positionIcon(kind) {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 16 16');
  svg.setAttribute('aria-hidden', 'true');
  const [x, w] = { left: [3, 6], center: [5, 6], right: [7, 6], full: [3, 10] }[kind] || [3, 10];
  for (const lx of ['1', '15']) {
    const line = document.createElementNS(NS, 'line');
    for (const [k, v] of Object.entries({ x1: lx, x2: lx, y1: '2', y2: '14' })) line.setAttribute(k, v);
    svg.append(line);
  }
  const rect = document.createElementNS(NS, 'rect');
  for (const [k, v] of Object.entries({ x: String(x), y: '5', width: String(w), height: '6', rx: '1' })) rect.setAttribute(k, v);
  svg.append(rect);
  return svg;
}

/**
 * Botonera de alineación del texto. Pulsar el botón activo quita el ajuste (vuelve a heredar);
 * el valor heredado de un tamaño mayor se marca con un trazo discontinuo.
 */
function alignControl(def, value, inherited, set, icon = alignIcon) {
  // El inspector no se repinta con sus propios cambios: la botonera lleva su estado.
  let current = value === undefined ? undefined : String(value);
  const note = h('span', { class: 'ed-inherited' });
  const buttons = def.values.map((v) => h('button', {
    type: 'button', class: 'ed-seg-btn', aria: { label: valueLabel(v) }, data: { value: v },
    onclick: () => { current = current === v ? undefined : v; paint(); set(current); },
  }, icon(v)));
  const paint = () => {
    for (const b of buttons) {
      const v = b.dataset.value;
      b.setAttribute('aria-pressed', String(current === v));
      b.classList.toggle('ed-seg-inherited', current === undefined && inherited !== undefined && String(inherited) === v);
      b.title = valueLabel(v) + (current === v ? t(' (pulsa otra vez para quitarlo)') : '');
    }
    note.textContent = current === undefined && inherited !== undefined ? `hereda: ${describe(inherited)}` : '';
  };
  paint();
  const group = h('div', { class: 'ed-seg', role: 'group' }, ...buttons);
  group.addEventListener('keydown', (e) => {
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
    const i = buttons.indexOf(document.activeElement);
    if (i < 0) return;
    e.preventDefault();
    buttons[(i + (e.key === 'ArrowRight' ? 1 : buttons.length - 1)) % buttons.length].focus();
  });
  return h('div', {}, group, note);
}

/**
 * Registra las fuentes alojadas en el documento del editor con la API FontFace (CSSOM:
 * permitido por la CSP, font-src 'self'). Solo se descargan cuando algo las muestra.
 */
function registerFonts() {
  if (FONTS.registered || typeof FontFace === 'undefined') return;
  FONTS.registered = true;
  for (const font of Object.values(FONTS.catalog)) {
    for (const face of font.faces || []) {
      try {
        document.fonts.add(new FontFace(font.family, `url(${FONTS.base}${face.file})`, { weight: face.weight, style: face.style, display: 'swap' }));
      } catch { /* una fuente que no carga deja la de respaldo de la pila */ }
    }
  }
}

const fontLabel = (key) => FONTS.catalog[key]?.label ?? key;

/** Selector de fuente agrupado por categoría; cada opción y la muestra se ven en su fuente. */
function fontControl(value, inherited, set) {
  registerFonts();
  const site = FONTS.site.body ? fontLabel(FONTS.site.body) : t('Sistema');
  const emptyLabel = inherited !== undefined ? `— (hereda: ${fontLabel(inherited)})` : `— (heredada; sitio: ${site})`;
  const option = (key) => {
    const opt = h('option', { value: key, selected: value === key }, FONTS.catalog[key].label);
    opt.style.fontFamily = FONTS.catalog[key].stack;
    return opt;
  };
  const groups = Object.entries(FONTS.categories).map(([cat, label]) => {
    const keys = Object.keys(FONTS.catalog).filter((k) => FONTS.catalog[k].category === cat);
    return keys.length ? h('optgroup', { label }, ...keys.map(option)) : null;
  });
  const select = h('select', {}, h('option', { value: '' }, emptyLabel), ...groups);
  const sample = h('span', { class: 'ed-font-sample' }, t('Aa Bb Cc · ¿Qué tal? ñ 123'));
  const paint = () => {
    const key = select.value || inherited;
    sample.style.fontFamily = key && FONTS.catalog[key] ? FONTS.catalog[key].stack : '';
    select.style.fontFamily = select.value ? FONTS.catalog[select.value].stack : '';
  };
  select.addEventListener('change', () => { paint(); set(select.value === '' ? undefined : select.value); });
  paint();
  return h('div', {}, select, sample);
}

function triBoolControl(value, inherited, set) {
  const select = h('select', {},
    h('option', { value: '' }, inherited !== undefined ? `— (hereda: ${inherited ? 'sí' : 'no'})` : '—'),
    h('option', { value: '1', selected: value === true }, t('Sí')),
    h('option', { value: '0', selected: value === false }, 'No'));
  select.addEventListener('change', () => set(select.value === '' ? undefined : select.value === '1'));
  return select;
}

function boolControl(value, set) {
  const input = h('input', { type: 'checkbox', checked: value });
  input.addEventListener('change', () => set(input.checked));
  return input;
}

// ------------------------------------------------------------------ Listas (galería, banner)

/**
 * Lista de elementos con su propio esquema (def.item): cada uno con sus campos, subir/bajar y
 * quitar; «Añadir» y, si los elementos llevan un medio, «Añadir desde la biblioteca…» con
 * selección múltiple. El control lleva su propio estado (el inspector no se repinta con sus cambios).
 */
function listControl(def, value, set, ctx) {
  let items = Array.isArray(value) ? structuredClone(value) : [];
  const box = h('div', { class: 'ed-list' });
  const mediaKey = Object.entries(def.item).find(([, d]) => d.type === 'media')?.[0] ?? null;
  const blank = () => Object.fromEntries(Object.entries(def.item).filter(([, d]) => 'default' in d).map(([k, d]) => [k, structuredClone(d.default)]));
  const commit = () => set(structuredClone(items));
  const label = (item, i) => {
    const m = mediaKey && Number.isInteger(item[mediaKey]) ? ctx.media?.cached(item[mediaKey]) : null;
    const text = Object.values(item).find((v) => typeof v === 'string' && v.trim() !== '');
    return `${i + 1}. ${text || m?.name || (mediaKey && !Number.isInteger(item[mediaKey]) ? 'sin imagen' : 'elemento')}`;
  };
  const draw = (focusIndex = null) => {
    clear(box);
    if (mediaKey && ctx.media?.enabled) {
      const ids = items.map((it) => it[mediaKey]).filter(Number.isInteger);
      if (ids.some((id) => !ctx.media.cache.has(id))) ctx.media.info(ids).then(() => draw(focusIndex)).catch(() => {});
    }
    items.forEach((item, i) => {
      const fields = Object.entries(def.item).map(([k, d]) => {
        const field = h('div', { class: 'ed-field' }, h('label', {}, d.label || k), propControl(d, item[k], (v) => {
          if (v === undefined) delete item[k];
          else item[k] = v;
          commit();
          summary.textContent = label(item, i);
        }, ctx));
        return field;
      });
      const move = (delta) => {
        const to = i + delta;
        if (to < 0 || to >= items.length) return;
        [items[i], items[to]] = [items[to], items[i]];
        commit();
        draw(to);
        announce(delta < 0 ? t('Movido hacia arriba') : t('Movido hacia abajo'));
      };
      const summary = h('span', {}, label(item, i));
      const card = h('details', { class: 'ed-list-item', open: focusIndex === i },
        h('summary', {}, summary),
        ...fields,
        h('div', { class: 'button-row' },
          h('button', { type: 'button', class: 'btn btn-ghost btn-sm', disabled: i === 0, onclick: () => move(-1), aria: { label: t('Subir {n}', { n: i + 1 }) } }, '↑'),
          h('button', { type: 'button', class: 'btn btn-ghost btn-sm', disabled: i === items.length - 1, onclick: () => move(1), aria: { label: t('Bajar {n}', { n: i + 1 }) } }, '↓'),
          h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => {
            items.splice(i, 1);
            commit();
            draw();
            announce(t('Elemento quitado'));
          } }, t('Quitar'))));
      box.append(card);
    });
    const max = def.max ?? 50;
    const row = h('div', { class: 'button-row' });
    if (mediaKey && ctx.media?.enabled) {
      row.append(h('button', { type: 'button', class: 'btn btn-sm', disabled: items.length >= max, onclick: async () => {
        const ids = await ctx.media.pick({ kinds: def.item[mediaKey].kinds, multiple: true });
        const room = max - items.length;
        for (const id of ids.slice(0, room)) items.push({ ...blank(), [mediaKey]: id });
        if (ids.length) { commit(); draw(); announce(t('{n} añadido(s)', { n: Math.min(ids.length, room) })); }
      } }, t('Añadir desde la biblioteca…')));
    }
    row.append(h('button', { type: 'button', class: 'btn btn-ghost btn-sm', disabled: items.length >= max, onclick: () => {
      items.push(blank());
      commit();
      draw(items.length - 1);
    } }, mediaKey ? t('Añadir vacío') : t('Añadir')));
    box.append(h('p', { class: 'hint' }, items.length ? t('{n} de {max} como máximo.', { n: items.length, max }) : t('Todavía no hay elementos.')), row);
    if (focusIndex !== null) box.querySelectorAll('.ed-list-item')[focusIndex]?.querySelector('summary')?.focus();
  };
  draw();
  return box;
}

// ------------------------------------------------------------------ Referencias a entidades de módulos (p. ej. formularios)

/** Lista desplegable con las opciones que da el módulo en def.source ([{id, name}]) y enlace para gestionarlas. */
function refControl(def, value, set, ctx) {
  const base = (ctx.base || '/').replace(/\/+$/, '');
  const select = h('select', { disabled: true }, h('option', { value: '' }, t('Cargando…')));
  const note = h('p', { class: 'hint' });
  fetch(base + def.source, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
    .then((r) => (r.ok ? r.json() : Promise.reject(new Error(t('Error {estado}', { estado: r.status })))))
    .then((data) => {
      clear(select).append(h('option', { value: '' }, '— Elige —'), ...data.items.map((o) => h('option', { value: String(o.id), selected: o.id === value }, o.name)));
      if (Number.isInteger(value) && !data.items.some((o) => o.id === value)) select.append(h('option', { value: String(value), selected: true }, t('#{value} (ya no existe)', { value })));
      select.disabled = false;
      note.textContent = data.items.length ? '' : t('Todavía no hay ninguno.');
    })
    .catch((e) => { clear(select).append(h('option', { value: '' }, t('No se pudo cargar'))); note.textContent = e.message; });
  select.addEventListener('change', () => set(select.value === '' ? undefined : Number(select.value)));
  return h('div', {}, select, note, def.manage ? h('a', { class: 'small', href: base + def.manage, target: '_blank', rel: 'noopener' }, t('Gestionar ↗')) : null);
}

// ------------------------------------------------------------------ Contenido reservado (C12)

/** Regla de acceso: {rule, plans?, teaser?}, o undefined (todos). */
function accessControl(value, set, isPage, membership, base) {
  const rules = isPage ? ['', 'members', 'plans'] : ['', 'members', 'plans', 'non_members'];
  const labels = { '': t('Todos'), members: t('Miembros de cualquier plan'), plans: t('Miembros de unos planes'), non_members: t('Solo quien no es miembro') };
  const box = h('div', { class: 'ed-access' });
  let current = value ? structuredClone(value) : null;
  let plans = null; // [{id, name}] cuando llegan
  const emit = () => {
    if (!current) return set(undefined);
    const out = { rule: current.rule };
    if (current.rule === 'plans') {
      if (!current.plans?.length) return; // hasta que se elija un plan no se guarda (el servidor lo rechazaría)
      out.plans = current.plans;
    }
    if (current.teaser === false && current.rule !== 'non_members') out.teaser = false;
    set(out);
  };
  const draw = () => {
    clear(box);
    const select = h('select', {}, ...rules.map((r) => h('option', { value: r, selected: (current?.rule ?? '') === r }, labels[r])));
    select.addEventListener('change', () => {
      current = select.value === '' ? null : { ...(current || {}), rule: select.value };
      emit();
      draw();
    });
    box.append(select);
    if (current?.rule === 'plans') {
      if (plans === null) box.append(h('p', { class: 'hint' }, t('Cargando…')));
      else if (!plans.length) box.append(h('p', { class: 'hint' }, t('Todavía no hay ninguno.')));
      else {
        const chosen = new Set(current.plans || []);
        box.append(h('div', { role: 'group' }, ...plans.map((p) => {
          const cb = h('input', { type: 'checkbox', checked: chosen.has(p.id) });
          cb.addEventListener('change', () => {
            if (cb.checked) chosen.add(p.id); else chosen.delete(p.id);
            current.plans = plans.map((x) => x.id).filter((id) => chosen.has(id));
            emit();
          });
          return h('label', { class: 'ed-check' }, cb, ' ', p.name);
        })));
        if (!chosen.size) box.append(h('p', { class: 'hint' }, t('Elige al menos un plan.')));
      }
    }
    if (current && current.rule !== 'non_members' && !isPage) {
      const cb = h('input', { type: 'checkbox', checked: current.teaser !== false });
      cb.addEventListener('change', () => { current.teaser = cb.checked ? undefined : false; emit(); });
      box.append(h('label', { class: 'ed-check' }, cb, ' ', t('Mostrar en su lugar el aviso «Hazte miembro»')));
    }
    box.append(h('p', { class: 'hint' }, !current ? t('Lo ve cualquiera.')
      : current.rule === 'non_members' ? t('Lo ven los visitantes y las cuentas sin membresía (útil para «Hazte miembro»).')
        : isPage ? t('Quien no tenga acceso ve solo el aviso «Hazte miembro». La página sale de los buscadores.')
          : t('Se quita en el servidor: no llega al navegador de quien no tiene acceso. Revísalo con «Vista previa» → «Ver como».')));
  };
  if (rules.includes(current?.rule ?? '') === false) current = null;
  fetch((base || '/').replace(/\/+$/, '') + membership.plans, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
    .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
    .then((data) => {
      plans = data.items;
      // Planes que ya no existen: se muestran para poder quitarlos.
      for (const id of current?.plans || []) if (!plans.some((p) => p.id === id)) plans.push({ id, name: t('#{value} (ya no existe)', { value: id }) });
      draw();
    })
    .catch(() => { plans = []; draw(); });
  draw();
  return box;
}

// ------------------------------------------------------------------ Cuadrícula (tabla de datos)

/**
 * Hoja de celdas editable: una entrada por celda, + / − fila y columna, y pegar desde una hoja de
 * cálculo (texto separado por tabuladores) a partir de la celda donde se pega.
 */
function gridControl(def, value, set) {
  const maxRows = def.max_rows ?? 50;
  const maxCols = def.max_cols ?? 12;
  let rows = Array.isArray(value) && value.length ? structuredClone(value) : [['']];
  const box = h('div', { class: 'ed-grid' });
  const commit = () => set(structuredClone(rows));
  const width = () => Math.max(...rows.map((r) => r.length));
  const draw = (focus = null) => {
    clear(box);
    const cols = width();
    rows = rows.map((r) => [...r, ...Array(cols - r.length).fill('')]);
    const table = h('table', { class: 'ed-grid-table' }, h('tbody', {}, ...rows.map((row, r) => h('tr', {}, ...row.map((cell, c) => {
      const input = h('input', { type: 'text', value: cell, maxlength: def.max ?? 500, aria: { label: t('Fila {fila}, columna {columna}', { fila: r + 1, columna: c + 1 }) }, data: { r: String(r), c: String(c) } });
      input.addEventListener('input', () => { rows[r][c] = input.value; commit(); });
      input.addEventListener('paste', (e) => {
        const text = e.clipboardData?.getData('text/plain') ?? '';
        if (!/[\t\n]/.test(text)) return;
        e.preventDefault();
        const pasted = text.replace(/\r/g, '').replace(/\n$/, '').split('\n').map((line) => line.split('\t'));
        pasted.slice(0, maxRows - r).forEach((line, i) => {
          rows[r + i] ??= Array(width()).fill('');
          line.slice(0, maxCols - c).forEach((v, j) => { rows[r + i][c + j] = v.slice(0, def.max ?? 500); });
        });
        commit();
        draw([r, c]);
        announce(t('Pegadas {n} filas', { n: pasted.length }));
      });
      return h('td', {}, input);
    })))));
    const btn = (label, fn, disabled) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm', disabled, onclick: () => { fn(); commit(); draw(); } }, label);
    box.append(h('div', { class: 'ed-grid-scroll' }, table),
      h('div', { class: 'button-row' },
        btn('+ Fila', () => rows.push(Array(cols).fill('')), rows.length >= maxRows),
        btn('− Fila', () => rows.pop(), rows.length <= 1),
        btn('+ Columna', () => rows.forEach((row) => row.push('')), cols >= maxCols),
        btn('− Columna', () => rows.forEach((row) => row.pop()), cols <= 1)),
      h('p', { class: 'hint' }, t('{n} × {cols}. Puedes pegar celdas copiadas de Excel, LibreOffice o Google Sheets.', { n: rows.length, cols })));
    if (focus) box.querySelector(`input[data-r="${focus[0]}"][data-c="${focus[1]}"]`)?.focus();
  };
  draw();
  return box;
}

// ------------------------------------------------------------------ Controles de props (props_schema)

function propControl(def, value, set, ctx = {}) {
  switch (def.type) {
    case 'string': {
      const input = def.multiline
        ? h('textarea', { rows: 4, maxlength: def.max ?? 255, value: value ?? '' })
        : h('input', { type: 'text', maxlength: def.max ?? 255, value: value ?? '', required: def.required });
      input.addEventListener('input', () => set(input.value));
      return input;
    }
    case 'url': {
      const input = h('input', { type: 'text', inputmode: 'url', maxlength: 2048, value: value ?? '', placeholder: 'https://www.ejemplo.com o /contacto', spellcheck: 'false' });
      const note = h('span', { class: 'ed-inherited' });
      const check = () => { note.textContent = input.value.trim() === '' ? '' : hrefProblem(completeHref(input.value)) ?? ''; };
      // Un enlace opcional vacío se quita de las props (si no, el servidor lo rechazaría).
      const emit = (v) => set(v.trim() === '' && !def.required ? undefined : v);
      input.addEventListener('input', () => { emit(input.value); check(); });
      // Al salir del campo: «www.ejemplo.com» → «https://www.ejemplo.com», «a@b.es» → «mailto:a@b.es».
      input.addEventListener('change', () => {
        const done = completeHref(input.value);
        if (done !== input.value) { input.value = done; emit(done); }
        check();
      });
      check();
      return h('div', {}, input, note);
    }
    case 'richtext': return richTextControl(value, set);
    case 'media': return ctx.media ? mediaControl(def, value, set, ctx.media) : h('span', { class: 'hint' }, t('Biblioteca de medios no disponible.'));
    case 'list': return listControl(def, value, set, ctx);
    case 'grid': return gridControl(def, value, set);
    case 'ref': return refControl(def, value, set, ctx);
    case 'timezone': {
      // Las del navegador (Intl); la guardada aparece aunque no esté en la lista.
      const zones = (typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : []).slice();
      if (value && !zones.includes(value)) zones.unshift(value);
      const select = h('select', {}, ...zones.map((z) => h('option', { value: z, selected: z === value }, z.replace(/_/g, ' '))));
      select.addEventListener('change', () => set(select.value));
      return select;
    }
    case 'datetime': {
      const input = h('input', { type: 'datetime-local', value: value ?? '', step: 60 });
      input.addEventListener('change', () => { if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(input.value)) set(input.value); });
      return input;
    }
    case 'number': {
      const input = h('input', { type: 'number', class: 'ed-num', step: 'any', min: def.min, max: def.max, value: value ?? '' });
      input.addEventListener('input', () => {
        const n = Number(input.value);
        if (input.value !== '' && Number.isFinite(n) && n >= def.min && n <= def.max) set(n);
      });
      return input;
    }
    case 'embed': {
      const input = h('input', { type: 'text', inputmode: 'url', maxlength: 2048, value: value ?? '', spellcheck: 'false', placeholder: 'https://www.youtube.com/watch?v=…' });
      input.addEventListener('input', () => set(input.value.trim() === '' && !def.required ? undefined : input.value));
      return h('div', {}, input, h('p', { class: 'hint' }, t('Pega el enlace normal (el de la barra del navegador o «Compartir»). Nunca código <iframe>.')));
    }
    case 'int': return intControl(def, value, undefined, (v) => set(v ?? def.default ?? def.min));
    case 'bool': return boolControl(Boolean(value), set);
    case 'enum': return enumControl(def, value, undefined, set, false);
    case 'color': return colorControl(value, undefined, (v) => set(v ?? def.default));
    default: return h('span', { class: 'hint' }, t('Tipo no soportado: {type}', { type: def.type }));
  }
}
