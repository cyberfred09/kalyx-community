// KALYX · Editor visual · Plantillas de Spaces (L2b). Puras: devuelven un nodo nuevo con ids únicos.
import { createSpace, createWidget } from './ops.js';
import { t } from '../i18n.js';

const gap = (value, unit = 'rem') => ({ value, unit });
const column = { display: 'flex', direction: 'column', gap: gap(1) };

/** Rejilla de n columnas con un Space por columna; en tablet 2 (si n > 2) y en móvil 1. */
function columns(n) {
  return ({ taken }) => {
    const grid = createSpace(taken, { display: 'grid', columns: n, gap: gap(1.5) });
    const responsive = { sm: { layout: { display: 'grid', columns: 1 } } };
    if (n > 2) responsive.md = { layout: { display: 'grid', columns: 2 } };
    grid.responsive = responsive;
    for (let i = 0; i < n; i++) grid.children.push(createSpace(taken, column));
    return grid;
  };
}

function widget(name, widgets, taken, props) {
  const w = createWidget(name, widgets[name]?.props_schema, taken);
  Object.assign(w.props, props);
  return w;
}

/** Límites del cuadro «Tabla»: columnas como las de una rejilla (Style::LAYOUT columns 1–12). */
export const TABLE_LIMITS = { rows: [1, 40], cols: [1, 12] };
const LINE = '#d1d5db';

/**
 * Tabla como contenedor (rejilla de Spaces, una celda por Space): `rows` × `cols`, con fila de
 * encabezado y bordes opcionales. Con `fill`, cada celda lleva un widget de texto listo para
 * escribir; sin él, las celdas quedan vacías para soltar cualquier widget.
 * Los bordes se dibujan con el truco de la rejilla: separación de 1 px sobre el color de línea.
 */
export function makeTable({ rows, cols, header = true, borders = true, fill = true }, { taken, widgets }) {
  const r = Math.max(TABLE_LIMITS.rows[0], Math.min(TABLE_LIMITS.rows[1], Math.trunc(rows)));
  const c = Math.max(TABLE_LIMITS.cols[0], Math.min(TABLE_LIMITS.cols[1], Math.trunc(cols)));
  const grid = createSpace(taken, { display: 'grid', columns: c, gap: gap(borders ? 1 : 0, 'px') });
  if (borders) grid.style = { background: LINE, border_color: LINE, border_width: 1 };
  for (let i = 0; i < r; i++) {
    for (let j = 0; j < c; j++) grid.children.push(tableCell({ head: header && i === 0, col: j, fill }, { taken, widgets }));
  }
  return grid;
}

/** Una celda de tabla (también la usan las operaciones de añadir fila o columna). */
export function tableCell({ head = false, col = 0, fill = true }, { taken, widgets }) {
  const cell = createSpace(taken, { display: 'flex', direction: 'column', gap: gap(0.5) });
  cell.style = { padding: [10, 12, 10, 12], background: head ? '#f1f5f9' : '#ffffff' };
  if (fill && widgets.text) {
    cell.children.push(widget('text', widgets, taken, { html: head ? `<p><strong>Columna ${col + 1}</strong></p>` : '<p>Celda</p>' }));
  }
  return cell;
}

const LIST_ITEMS = '<li>Primer elemento</li><li>Segundo elemento</li><li>Tercer elemento</li>';

export const PRESETS = [
  { key: 'column', label: t('Space en columna'), make: ({ taken }) => createSpace(taken) },
  { key: 'row', label: t('Space en fila'), make: ({ taken }) => createSpace(taken, { display: 'flex', direction: 'row', wrap: true, gap: gap(1) }) },
  { key: 'cols2', label: t('2 columnas'), make: columns(2) },
  { key: 'cols3', label: t('3 columnas'), make: columns(3) },
  { key: 'cols4', label: t('4 columnas'), make: columns(4) },
  // Pide filas y columnas en un cuadro antes de insertarse (main.js): `make` recibe además las opciones.
  { key: 'table', label: t('Tabla…'), ask: 'table', make: ({ taken, widgets, options }) => makeTable(options, { taken, widgets }) },
  {
    key: 'hero', label: t('Portada (hero)'), needs: ['heading', 'text', 'button'],
    make: ({ taken, widgets }) => {
      const s = createSpace(taken, { display: 'flex', direction: 'column', align: 'center', gap: gap(1.25) });
      s.style = { padding: [72, 24, 72, 24], background: '#f1f5f9', text_align: 'center' };
      s.responsive = { sm: { style: { padding: [40, 16, 40, 16] } } };
      s.children.push(
        widget('heading', widgets, taken, { text: t('Un título que llame la atención'), level: 1 }),
        widget('text', widgets, taken, { html: '<p>' + t('Una frase breve que explique qué ofreces y a quién.') + '</p>' }),
        widget('button', widgets, taken, { label: t('Empieza ahora'), url: '/' }),
      );
      return s;
    },
  },
  {
    key: 'card', label: t('Tarjeta'), needs: ['heading', 'text'],
    make: ({ taken, widgets }) => {
      const s = createSpace(taken, { display: 'flex', direction: 'column', gap: gap(0.75) });
      s.style = { padding: [24, 24, 24, 24], border_color: '#e5e7eb', border_width: 1, border_radius: 12 };
      s.children.push(
        widget('heading', widgets, taken, { text: t('Título de la tarjeta'), level: 3 }),
        widget('text', widgets, taken, { html: '<p>' + t('Un párrafo corto con el contenido de la tarjeta.') + '</p>' }),
      );
      return s;
    },
  },
  {
    key: 'cta', label: t('Llamada a la acción'), needs: ['heading', 'button'],
    make: ({ taken, widgets }) => {
      const s = createSpace(taken, { display: 'flex', direction: 'row', wrap: true, align: 'center', justify: 'between', gap: gap(1) });
      s.style = { padding: [32, 32, 32, 32], background: '#eff6ff', border_radius: 12 };
      s.children.push(
        widget('heading', widgets, taken, { text: t('¿Hablamos?'), level: 2 }),
        widget('button', widgets, taken, { label: t('Contactar'), url: '/contacto' }),
      );
      return s;
    },
  },
  { key: 'ul', group: 'lists', label: t('Lista con viñetas'), needs: ['text'],
    make: ({ taken, widgets }) => widget('text', widgets, taken, { html: `<ul>${LIST_ITEMS}</ul>` }) },
  { key: 'ol', group: 'lists', label: t('Lista numerada'), needs: ['text'],
    make: ({ taken, widgets }) => widget('text', widgets, taken, { html: `<ol>${LIST_ITEMS}</ol>` }) },
  { key: 'checklist', group: 'lists', label: t('Lista de ventajas (✓)'), needs: ['text'],
    make: ({ taken, widgets }) => {
      const w = widget('text', widgets, taken, { html: `<ul>${LIST_ITEMS}</ul>` });
      w.style = { list_marker: 'check', marker_color: '#16a34a' };
      return w;
    } },
];

/** Plantillas utilizables con los widgets disponibles. */
export function availablePresets(widgets) {
  return PRESETS.filter((p) => (p.needs || []).every((name) => widgets[name]));
}
