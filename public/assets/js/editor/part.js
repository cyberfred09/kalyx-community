// KALYX · Editor visual · Modo parte (E4): el editor trabaja siempre sobre un documento con forma de
// página. Una parte ({version, style?, spaces}) se carga como el contenido propio de su región, y
// el resto de regiones quedan ocultas (sin "spaces", así que ops.js no las considera editables).
// Puro (sin DOM), probado con node --test.

import { t } from '../i18n.js';

/** Id del sidebar sintético. Coincide con LayoutDefaults::PREVIEW_SIDEBAR_ID del servidor. */
export const PART_SIDEBAR_ID = 'b_partedit';
// center_body: el cuerpo de una entrada o noticia (v5, modo artículo).
export const PART_REGIONS = ['header', 'footer', 'sidebar', 'center_body'];

function content(part) {
  const out = {};
  if (part && part.style && typeof part.style === 'object') out.style = structuredClone(part.style);
  out.spaces = Array.isArray(part?.spaces) ? structuredClone(part.spaces) : [];
  return out;
}

/** Parte → documento con forma de página para el editor. */
export function partToDoc(part, region) {
  if (!PART_REGIONS.includes(region)) throw new Error(t('Región de parte no válida: {region}', { region }));
  const doc = {
    version: part?.version ?? 1,
    settings: {},
    regions: { header: { enabled: false }, center_body: { enabled: false }, sidebars: [], footer: { enabled: false } },
  };
  if (region === 'sidebar') {
    doc.regions.sidebars.push({ id: PART_SIDEBAR_ID, side: 'left', width: { value: 300, unit: 'px' }, sticky: false, mobile: 'after', ...content(part) });
  } else {
    doc.regions[region] = content(part);
  }
  return doc;
}

/** Documento del editor → parte, para guardar o renderizar. */
export function docToPart(doc, region) {
  const source = region === 'sidebar' ? (doc.regions.sidebars || []).find((s) => s.id === PART_SIDEBAR_ID) : doc.regions[region];
  const part = { version: doc.version ?? 1 };
  if (source?.style && Object.keys(source.style).length) part.style = structuredClone(source.style);
  part.spaces = structuredClone(source?.spaces || []);
  return part;
}

/** Id del nodo del editor que representa la región de la parte (para seleccionarla). */
export function partRootId(region) {
  return region === 'sidebar' ? PART_SIDEBAR_ID : region;
}

/** Ruta de error del validador de partes ("spaces[0].props.x") → ruta en el documento del editor. */
export function docPath(path, region) {
  const prefix = region === 'sidebar' ? 'regions.sidebars[0]' : `regions.${region}`;
  const p = String(path || '');
  if (p === '' || p === 'version') return prefix;
  return `${prefix}.${p}`;
}
