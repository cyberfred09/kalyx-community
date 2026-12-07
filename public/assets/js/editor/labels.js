// KALYX · Editor visual · Textos visibles de nodos y valores.
import { locate, findSidebar } from './ops.js';
import { t } from '../i18n.js';

export const REGION_LABELS = { header: t('Cabecera'), center_body: t('Contenido'), footer: t('Pie') };

export const VALUE_LABELS = {
  flex: t('Flexible'), grid: t('Rejilla'), block: t('Bloque'), row: t('En fila'), column: t('En columna'),
  start: t('Inicio'), center: t('Centro'), end: t('Final'), stretch: t('Estirar'), between: t('Repartir'), around: t('Espaciar'),
  left: t('Izquierda'), right: t('Derecha'), justify: t('Justificado'), full: t('Ancho completo'),
  before: t('Encima del contenido'), after: t('Debajo del contenido'), hidden: t('Oculto'),
  md: '1024 px (tablet)', sm: t('640 px (móvil)'),
  horizontal: t('Horizontal'), vertical: t('Vertical'), dropdown: t('Desplegables'), open: t('Siempre visibles'),
  inline: t('En línea'), stacked: t('Uno debajo de otro'), chevron: '›', slash: '/', arrow: '→', featured: t('Destacados'), latest: t('Los más recientes'), category: t('De una categoría'), all_plans: t('Todos los que se ofrecen'), chosen_plans: t('Solo los elegidos'), words: t('Texto («Correo:»)'), icons: t('Iconos'), name: t('Nombre del idioma'), code: t('Código (EN, ES…)'), home: t('Enlazar a la portada de ese idioma'), hide: t('No mostrarlos'),
  _self: t('Misma pestaña'), _blank: t('Pestaña nueva'), primary: t('Principal'), secondary: t('Secundario'), link: t('Enlace'),
  disc: t('● Círculo'), circle: t('○ Círculo vacío'), square: '■ ' + t('Cuadrado'), check: '✓ ' + t('Visto'), arrow: '→ ' + t('Flecha'), dash: '– ' + t('Guion'), star: '★ ' + t('Estrella'), none: t('Sin viñeta'),
  decimal: '1, 2, 3', zero: '01, 02, 03', lower_alpha: 'a, b, c', upper_alpha: 'A, B, C', lower_roman: 'i, ii, iii', upper_roman: 'I, II, III',
  fade: t('Fundido'), up: t('Subir'), down: t('Bajar'), zoom: t('Acercar (zoom)'), blur: t('Desenfoque'),
  300: t('Fina (300)'), 400: t('Normal (400)'), 500: t('Media (500)'), 600: t('Seminegrita (600)'), 700: t('Negrita (700)'), 800: t('Extra (800)'),
};

export const valueLabel = (v) => VALUE_LABELS[v] ?? String(v);

function snippet(text, max = 32) {
  const plain = String(text || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
  return plain.length > max ? plain.slice(0, max - 1) + '…' : plain;
}

/** Nombre corto de un nodo para el árbol y la etiqueta del lienzo. */
export function nodeLabel(doc, id, widgets, parts = {}) {
  if (REGION_LABELS[id]) {
    const region = doc.regions[id];
    if (region?.enabled === false) return t('{region} (oculta)', { region: REGION_LABELS[id] });
    if (region?.part !== undefined) return region.part === 'default'
      ? t('{region} · parte por defecto', { region: REGION_LABELS[id] })
      : t('{region} · parte {nombre}', { region: REGION_LABELS[id], nombre: parts[region.part]?.name ?? '#' + region.part });
    return REGION_LABELS[id];
  }
  const sb = findSidebar(doc, id);
  if (sb) return (sb.side === 'left' ? t('Sidebar izquierdo') : t('Sidebar derecho'))
    + (sb.part !== undefined ? ' · ' + t('parte {nombre}', { nombre: parts[sb.part]?.name ?? '#' + sb.part }) : '');
  const node = locate(doc, id)?.node;
  if (!node) return id;
  if (node.type === 'space') {
    const l = node.layout || {};
    const kind = l.display === 'grid' ? `rejilla ${l.columns || 1} col.` : l.display === 'flex' ? (l.direction === 'row' ? t('en fila') : t('en columna')) : 'bloque';
    return t('Space · {kind}', { kind });
  }
  const label = widgets[node.widget]?.label ?? node.widget;
  const text = snippet(node.props.text ?? node.props.label ?? node.props.html ?? '');
  return text ? `${label}: ${text}` : label;
}
