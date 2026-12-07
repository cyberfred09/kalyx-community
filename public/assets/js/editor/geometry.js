// KALYX · Editor visual · Geometría pura del arrastre y del redimensionado (sin DOM, probada con node --test).
// Los rectángulos son { left, top, right, bottom, width, height } en coordenadas del marco.

/** Distancia de un punto a un rectángulo (0 si está dentro). */
export function distance(rect, x, y) {
  const dx = Math.max(rect.left - x, 0, x - rect.right);
  const dy = Math.max(rect.top - y, 0, y - rect.bottom);
  return Math.hypot(dx, dy);
}

const isAfter = (rect, x, y, axis) => (axis === 'column' ? y > rect.top + rect.height / 2 : x > rect.left + rect.width / 2);

/** ¿Está el punto en la franja del borde del rectángulo, en el eje del contenedor padre? */
export function nearEdge(rect, x, y, axis, edge) {
  const size = axis === 'column' ? rect.height : rect.width;
  const zone = Math.min(edge, size / 4);
  return axis === 'column'
    ? y - rect.top < zone || rect.bottom - y < zone
    : x - rect.left < zone || rect.right - x < zone;
}

/**
 * Destino al soltar (docs/diseno/editor-visual.md §3).
 *
 * @param {object} p
 * @param {Array<{id: string, type: 'widget'|'space'|'region'|'sidebar', rect: object, locked?: boolean}>} p.hits
 *        nodos bajo el puntero, del más interno al más externo
 * @param {{x: number, y: number}} p.point
 * @param {(id: string) => Array<{id: string, rect: object}>} p.childRects hijos directos de un contenedor, en orden
 * @param {(id: string) => 'column'|'row'|'grid'} p.axisOf
 * @param {string|null} [p.movingId] nodo que se está moviendo: no se puede soltar dentro de él
 * @param {number} [p.edge] franja del borde de un Space para soltar junto a él en vez de dentro
 * @returns {{container: string, containerType: string, anchor: string|null, after: boolean, axis: string}|null}
 *          anchor = hijo de referencia (null: contenedor vacío, al principio)
 */
export function resolveDrop({ hits, point, childRects, axisOf, movingId = null, edge = 12 }) {
  if (!hits.length || hits.some((h) => h.locked)) return null; // dentro de una parte reutilizable: bloqueado
  let chain = hits;
  const m = movingId ? hits.findIndex((h) => h.id === movingId) : -1;
  if (m >= 0) chain = [{ ...hits[m], type: 'widget' }, ...hits.slice(m + 1)]; // nunca dentro de sí mismo
  const { x, y } = point;

  const sibling = (child, parent) => {
    const axis = axisOf(parent.id);
    return { container: parent.id, containerType: parent.type, anchor: child.id, after: isAfter(child.rect, x, y, axis), axis };
  };
  const inside = (container) => {
    const axis = axisOf(container.id);
    const kids = childRects(container.id);
    if (!kids.length) return { container: container.id, containerType: container.type, anchor: null, after: false, axis };
    let best = kids[0];
    let bestD = Infinity;
    for (const k of kids) {
      const d = distance(k.rect, x, y);
      if (d < bestD) { best = k; bestD = d; }
    }
    return { container: container.id, containerType: container.type, anchor: best.id, after: isAfter(best.rect, x, y, axis), axis };
  };

  for (let i = 0; i < chain.length; i++) {
    const hit = chain[i];
    const parent = chain[i + 1];
    if (hit.type === 'widget') return parent ? sibling(hit, parent) : null;
    if (hit.type === 'space') {
      if (parent && nearEdge(hit.rect, x, y, axisOf(parent.id), edge)) return sibling(hit, parent);
      return inside(hit);
    }
    if (hit.type === 'region' || hit.type === 'sidebar') return inside(hit);
  }
  return null;
}

/**
 * Indicador de inserción: una línea entre hijos (horizontal en columnas, vertical en filas y
 * rejillas) o el recuadro del contenedor si está vacío.
 */
export function indicatorFor(drop, anchorRect, containerRect, thickness = 3) {
  if (!drop) return null;
  if (!drop.anchor || !anchorRect) {
    const r = containerRect;
    return { kind: 'box', left: r.left + 4, top: r.top + 4, width: Math.max(0, r.width - 8), height: Math.max(0, r.height - 8) };
  }
  const r = anchorRect;
  const half = thickness / 2;
  if (drop.axis === 'column') {
    return { kind: 'line', left: r.left, top: (drop.after ? r.bottom : r.top) - half, width: r.width, height: thickness };
  }
  return { kind: 'line', left: (drop.after ? r.right : r.left) - half, top: r.top, width: thickness, height: r.height };
}

// ------------------------------------------------------------------ Unidades (redimensionado)

const DECIMALS = { px: 0, '%': 1, rem: 2, em: 2, vw: 1, vh: 1 };
const SNAP = { px: 10, '%': 5, rem: 0.5, em: 0.5, vw: 5, vh: 5 };
const STEP = { px: 1, '%': 1, rem: 0.25, em: 0.25, vw: 1, vh: 1 };

/**
 * Convierte una medida en px a la unidad indicada.
 * @param {{parent?: number, root?: number, font?: number, vw?: number, vh?: number}} ctx tamaños de referencia en px
 */
export function fromPx(px, unit, ctx) {
  const ref = { px: 1, '%': (ctx.parent || 0) / 100, rem: ctx.root || 16, em: ctx.font || ctx.root || 16, vw: (ctx.vw || 0) / 100, vh: (ctx.vh || 0) / 100 }[unit];
  if (!ref) return null;
  return px / ref;
}

/** Redondea al paso de la unidad (o al de imán con `snap`) y lo limita al rango permitido. */
export function quantize(value, unit, range, snap = false) {
  const step = (snap ? SNAP : STEP)[unit] ?? 1;
  let v = Math.round(value / step) * step;
  if (range) v = Math.min(range[1], Math.max(range[0], v));
  const d = DECIMALS[unit] ?? 2;
  return Number(v.toFixed(d));
}

/** Longitud del AST a partir de una medida en px: { value, unit } dentro del rango, o null si la unidad no sirve. */
export function lengthFromPx(px, unit, ranges, ctx, snap = false) {
  if (!ranges[unit]) unit = 'px';
  const raw = fromPx(px, unit, ctx);
  if (raw === null || !Number.isFinite(raw)) return null;
  return { value: quantize(raw, unit, ranges[unit], snap), unit };
}
