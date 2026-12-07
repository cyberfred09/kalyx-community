// KALYX · Editor visual · Texto enriquecido (E6, ADR-0020): contenteditable en el inspector con una
// barra mínima que produce exactamente lo que acepta HtmlSanitizer (ADR-0017).
//
// Seguridad: el HTML guardado nunca se inserta con innerHTML. Se analiza con DOMParser (documento
// inerte: no ejecuta scripts ni carga recursos) y se RECONSTRUYE nodo a nodo con createElement
// sobre una lista blanca. El valor que se guarda se serializa con la misma lista blanca. Aun así,
// el servidor sanea siempre: el editor no es una barrera de seguridad.
import { h } from './dom.js';
import { t } from '../i18n.js';

/** Etiquetas permitidas => etiqueta que se emite (igual que HtmlSanitizer::ALLOWED). */
export const ALLOWED = {
  p: 'p', br: 'br', strong: 'strong', b: 'strong', em: 'em', i: 'em', u: 'u', s: 's', strike: 's',
  a: 'a', ul: 'ul', ol: 'ol', li: 'li', blockquote: 'blockquote', h2: 'h2', h3: 'h3', h4: 'h4', code: 'code',
};
/** Se eliminan con todo su contenido (igual que HtmlSanitizer::DROP). */
export const DROP = new Set(['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math',
  'template', 'noscript', 'noembed', 'noframes', 'textarea', 'select', 'option', 'title', 'head',
  'xmp', 'plaintext', 'listing', 'form', 'button', 'input', 'meta', 'link', 'base', 'img', 'video', 'audio', 'picture']);
const BLOCKS = new Set(['p', 'ul', 'ol', 'blockquote', 'h2', 'h3', 'h4']);
/** Bloques que no pueden contener otros bloques: Chrome crea <p><ul>…</ul></p> al hacer una lista. */
const INLINE_ONLY = new Set(['p', 'h2', 'h3', 'h4']);
/** ¿Tiene un bloque entre sus hijos (directos o dentro de etiquetas que se desenvuelven)? */
function hasBlock(node) {
  return [...(node.childNodes || [])].some((c) => {
    if (c.nodeType !== 1) return false;
    const kind = classify(c, 2, false);
    return kind.unwrap ? hasBlock(c) : BLOCKS.has(kind.tag ?? '');
  });
}
const SAFE_SCHEMES = ['http', 'https', 'mailto', 'tel'];
/** Bloques que admiten alineación y clases permitidas (igual que HtmlSanitizer::ALIGNABLE/ALIGN_CLASSES). */
const ALIGNABLE = new Set(['p', 'h2', 'h3', 'h4', 'blockquote', 'li']);
export const ALIGNS = ['left', 'center', 'right', 'justify'];
const alignOf = (node) => {
  const cls = String(node.getAttribute?.('class') ?? '').split(/\s+/);
  return ALIGNS.find((a) => cls.includes(`k-align-${a}`)) ?? '';
};
const MAX_DEPTH = 32;

/** href aceptable (mismas reglas que HtmlSanitizer::href + Escaper::safeUrl) o '' si no. */
export function safeHref(href) {
  const trimmed = String(href ?? '').trim();
  if (trimmed === '' || trimmed.length > 2048) return '';
  const normalized = trimmed.replace(/[\x00-\x20\x7F]+/g, '');
  const m = normalized.match(/^([a-z][a-z0-9+.-]*):/i);
  if (m && !SAFE_SCHEMES.includes(m[1].toLowerCase())) return '';
  return trimmed;
}

const isExternal = (href) => /^(?:[a-z][a-z0-9+.-]*:|\/\/)/i.test(href) && !/^(?:mailto|tel):/i.test(href);
const escapeHtml = (text) => String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/**
 * Decide qué hacer con un elemento: { drop } · { unwrap } · { tag, href? }.
 * Un <div> de primer nivel (lo que crean algunos navegadores al pulsar Intro) pasa a <p>.
 */
function classify(node, depth, inLink) {
  const name = String(node.nodeName).toLowerCase();
  if (DROP.has(name)) return { drop: true };
  if (name === 'div' && depth === 1) return { tag: 'p' };
  const tag = ALLOWED[name];
  if (!tag || depth > MAX_DEPTH) return { unwrap: true };
  if (tag === 'a') {
    const href = inLink ? '' : safeHref(node.getAttribute?.('href'));
    return href ? { tag, href } : { unwrap: true };
  }
  const align = ALIGNABLE.has(tag) ? alignOf(node) : '';
  return align ? { tag, align } : { tag };
}

/**
 * Serializa los hijos de un nodo DOM (o de un objeto con la misma forma: nodeType, nodeName,
 * nodeValue, childNodes, getAttribute) a HTML de la lista blanca. Puro: se prueba con node --test.
 * El contenido suelto de primer nivel (texto y etiquetas en línea) se agrupa en <p>.
 */
export function serialize(root) {
  const inner = (node, depth, inLink) => {
    let out = '';
    for (const child of node.childNodes || []) out += one(child, depth + 1, inLink);
    return out;
  };
  const one = (node, depth, inLink) => {
    if (node.nodeType === 3) return escapeHtml(node.nodeValue ?? '');
    if (node.nodeType !== 1) return '';
    const kind = classify(node, depth, inLink);
    if (kind.drop) return '';
    if (kind.unwrap) return inner(node, depth - 1, inLink); // desenvolver no cuenta como nivel
    if (kind.tag === 'br') return '<br>';
    if (kind.tag === 'a') {
      const rel = isExternal(kind.href) ? ' rel="noopener noreferrer nofollow"' : '';
      return `<a href="${escapeHtml(kind.href)}"${rel}>${inner(node, depth, true)}</a>`;
    }
    const cls = kind.align ? ` class="k-align-${kind.align}"` : '';
    return `<${kind.tag}${cls}>${inner(node, depth, inLink)}</${kind.tag}>`;
  };

  // Primer nivel: los bloques van tal cual; lo demás se agrupa en párrafos.
  let html = '';
  let loose = '';
  const flush = () => {
    if (loose.replace(/<br>/g, '').trim() !== '') html += `<p>${loose.trim().replace(/^(<br>)+|(<br>)+$/g, '')}</p>`;
    loose = '';
  };
  const top = (nodes) => {
    for (const child of nodes || []) {
      const kind = child.nodeType === 1 ? classify(child, 1, false) : null;
      if (kind?.drop) continue;
      if (kind?.unwrap || (kind && INLINE_ONLY.has(kind.tag) && hasBlock(child))) top(child.childNodes); // sus hijos siguen siendo de primer nivel
      else if (kind && BLOCKS.has(kind.tag)) {
        flush();
        html += one(child, 1, false);
      } else loose += one(child, 1, false);
    }
  };
  top(root.childNodes);
  flush();
  // Párrafos vacíos (los que deja el navegador al borrar) fuera.
  return html.replace(/<p>(?:\s|<br>)*<\/p>/g, '').trim();
}

/** Reconstruye en `target` (vaciándolo) el HTML guardado, nodo a nodo y con la lista blanca. */
export function fill(target, html) {
  const doc = target.ownerDocument;
  while (target.firstChild) target.firstChild.remove();
  const parsed = new DOMParser().parseFromString(`<!DOCTYPE html><body>${html ?? ''}`, 'text/html');
  const build = (source, into, depth, inLink) => {
    for (const node of source.childNodes) {
      if (node.nodeType === 3) {
        into.append(doc.createTextNode(node.nodeValue));
        continue;
      }
      if (node.nodeType !== 1) continue;
      const kind = classify(node, depth + 1, inLink);
      if (kind.drop) continue;
      if (kind.unwrap) {
        build(node, into, depth, inLink);
        continue;
      }
      const el = doc.createElement(kind.tag);
      if (kind.href) el.setAttribute('href', kind.href);
      if (kind.align) el.className = `k-align-${kind.align}`;
      into.append(el);
      if (kind.tag !== 'br') build(node, el, depth + 1, inLink || kind.tag === 'a');
    }
  };
  build(parsed.body, target, 0, false);
}

// ------------------------------------------------------------------ Enlaces

/**
 * Completa lo que se escribe en el campo de enlace: un dominio («www.ejemplo.com», «ejemplo.es/precios»)
 * pasa a https://…, y un correo a mailto:. Lo demás (rutas /…, #anclas, http(s):, mailto:, tel:) no cambia.
 */
export function completeHref(input) {
  const v = String(input ?? '').trim();
  if (v === '' || /^[a-z][a-z0-9+.-]*:/i.test(v) || /^[/#?.]/.test(v)) return v;
  if (/^[^\s@/]+@[^\s@/]+\.[a-z]{2,}$/i.test(v)) return `mailto:${v}`;
  if (/^(?:[a-z0-9-]+\.)+[a-z]{2,}(?::\d+)?(?:[/?#]\S*)?$/i.test(v)) return `https://${v}`;
  return v;
}

/** Explica por qué una dirección no vale, o null si vale (tras completeHref). */
export function hrefProblem(input) {
  const v = String(input ?? '').trim();
  if (v === '') return t('Escribe la dirección en este campo, por ejemplo https://www.ejemplo.com o /contacto.');
  if (v.length > 2048) return t('La dirección es demasiado larga (máximo 2048 caracteres).');
  if (!safeHref(v)) return t('Ese tipo de enlace no está permitido. Usa https://…, /página, #ancla, mailto: o tel:.');
  if (/\s/.test(v) && !/^(?:mailto|tel):/i.test(v)) return t('La dirección no puede tener espacios.');
  return null;
}

// ------------------------------------------------------------------ Barra de formato

const BUTTONS = [
  { cmd: 'bold', label: 'B', title: t('Negrita (Ctrl+B)'), cls: 'ed-rt-b' },
  { cmd: 'italic', label: 'I', title: t('Cursiva (Ctrl+I)'), cls: 'ed-rt-i' },
  { cmd: 'link', label: '🔗', title: t('Enlace (Ctrl+K): selecciona el texto y escribe la dirección') },
  { sep: true },
  { block: 'h2', label: 'H2', title: t('Subtítulo de nivel 2') },
  { block: 'h3', label: 'H3', title: t('Subtítulo de nivel 3') },
  { block: 'h4', label: 'H4', title: t('Subtítulo de nivel 4') },
  { block: 'blockquote', label: '❝', title: t('Cita') },
  { sep: true },
  { cmd: 'insertUnorderedList', label: '• Lista', title: t('Lista con viñetas'), cls: 'ed-rt-wide' },
  { cmd: 'insertOrderedList', label: '1. Lista', title: t('Lista numerada'), cls: 'ed-rt-wide' },
  { cmd: 'removeFormat', label: '⌫', title: t('Quitar negrita y cursiva') },
];
/** Botones adicionales de la barra completa (opción extended): subrayado, tachado y alineación. */
const EXTENDED = [
  { cmd: 'underline', label: 'U', title: t('Subrayado (Ctrl+U)'), cls: 'ed-rt-u', after: 'italic' },
  { cmd: 'strikeThrough', label: 'S', title: t('Tachado'), cls: 'ed-rt-s', after: 'underline' },
];
const ALIGN_BUTTONS = [
  { align: 'left', label: '⇤', title: t('Alinear a la izquierda') },
  { align: 'center', label: '↔', title: t('Centrar') },
  { align: 'right', label: '⇥', title: t('Alinear a la derecha') },
  { align: 'justify', label: '☰', title: t('Justificar') },
];

/**
 * Barra de formato sobre un elemento editable (del inspector o del lienzo: usa el documento del
 * propio elemento, así que funciona dentro del marco sin scripts). `onChange()` se llama tras
 * cada cambio hecho desde la barra. Devuelve { bar, linkRow, refresh, setDisabled, openLink }.
 */
export function formatBar(editable, onChange, opts = {}) {
  const doc = editable.ownerDocument;
  const linkRow = h('div', { class: 'ed-rt-link', hidden: true });
  let savedRange = null;

  const exec = (cmd, arg = null) => {
    editable.focus();
    try {
      doc.execCommand('styleWithCSS', false, false);
      doc.execCommand('defaultParagraphSeparator', false, 'p');
    } catch { /* navegadores que no los soportan */ }
    doc.execCommand(cmd, false, arg);
    onChange();
    refresh();
  };

  const blockOf = () => String(doc.queryCommandValue('formatBlock') || '').toLowerCase().replace(/[<>]/g, '');

  // Alineación: clase k-align-* en los bloques que toca la selección (no style: la CSP y el saneado).
  const blocksInSelection = () => {
    const sel = doc.getSelection();
    if (!sel.rangeCount || !editable.contains(sel.anchorNode)) return [];
    const range = sel.getRangeAt(0);
    const selector = [...ALIGNABLE].join(',');
    const found = [...editable.querySelectorAll(selector)].filter((el) => range.intersectsNode(el) && !el.querySelector('li'));
    if (found.length) return found;
    const node = range.startContainer.nodeType === 1 ? range.startContainer : range.startContainer.parentElement;
    const own = node?.closest(selector);
    return own && editable.contains(own) ? [own] : [];
  };
  const setAlign = (align) => {
    editable.focus();
    let blocks = blocksInSelection();
    if (!blocks.length) {
      // Texto suelto: se envuelve antes en un párrafo.
      try { doc.execCommand('formatBlock', false, '<p>'); } catch { /* sin soporte */ }
      blocks = blocksInSelection();
    }
    const allSame = blocks.length && blocks.every((b) => alignOf(b) === align);
    for (const b of blocks) {
      ALIGNS.forEach((a) => b.classList.remove(`k-align-${a}`));
      if (!allSame && align !== 'left') b.classList.add(`k-align-${align}`);
      if (!b.classList.length) b.removeAttribute('class');
    }
    onChange();
    refresh();
  };

  let spec = BUTTONS;
  if (opts.extended) {
    spec = [...BUTTONS];
    for (const extra of EXTENDED) spec.splice(spec.findIndex((b) => b.cmd === extra.after) + 1, 0, extra);
    spec.push({ sep: true }, ...ALIGN_BUTTONS);
  }
  const buttons = spec.map((b) => {
    if (b.sep) return h('span', { class: 'ed-sep', 'aria-hidden': 'true' });
    const btn = h('button', { type: 'button', class: `ed-rt-btn ${b.cls || ''}`, title: b.title, 'aria-label': b.title, 'aria-pressed': 'false' }, b.label);
    btn.dataset.cmd = b.cmd || '';
    btn.dataset.block = b.block || '';
    if (b.align) btn.dataset.align = b.align;
    // mousedown sin foco: la selección del área editable se conserva al pulsar la barra.
    btn.addEventListener('mousedown', (e) => e.preventDefault());
    btn.addEventListener('click', () => {
      if (b.align) return setAlign(b.align);
      if (b.cmd === 'link') return openLink();
      if (b.block) return exec('formatBlock', blockOf() === b.block ? '<p>' : `<${b.block}>`);
      exec(b.cmd);
    });
    return btn;
  });
  const bar = h('div', { class: 'ed-rt-bar', role: 'toolbar', 'aria-label': t('Formato del texto') }, ...buttons);

  function refresh() {
    const inside = editable.contains(doc.getSelection()?.anchorNode ?? null);
    const block = inside ? blockOf() : '';
    const blocks = inside ? blocksInSelection() : [];
    const current = blocks.length ? (alignOf(blocks[0]) || 'left') : '';
    for (const btn of bar.querySelectorAll('[data-cmd], [data-block], [data-align]')) {
      let on = false;
      if (inside && btn.dataset.align) on = current === btn.dataset.align;
      else if (inside && btn.dataset.block) on = block === btn.dataset.block;
      else if (inside && ['bold', 'italic', 'underline', 'strikeThrough', 'insertUnorderedList', 'insertOrderedList'].includes(btn.dataset.cmd)) {
        try { on = doc.queryCommandState(btn.dataset.cmd); } catch { on = false; }
      }
      btn.setAttribute('aria-pressed', String(on));
    }
  }

  // ---- Enlaces: campo en línea (sin prompt()), con las mismas reglas que el servidor.
  const urlInput = h('input', { type: 'text', inputmode: 'url', placeholder: 'https://www.ejemplo.com o /contacto', maxlength: 2048, spellcheck: 'false', id: `ed-rt-url-${Math.random().toString(36).slice(2, 8)}` });
  const linkMsg = h('span', { class: 'ed-rt-msg', role: 'status' });
  const applyLink = () => {
    const href = completeHref(urlInput.value);
    const problem = hrefProblem(href);
    if (problem) {
      linkMsg.textContent = problem;
      urlInput.focus();
      return;
    }
    const collapsed = savedRange?.collapsed;
    closeLink(true);
    if (collapsed) {
      // Sin texto seleccionado: se inserta la propia dirección como texto del enlace.
      exec('insertHTML', `<a href="${href.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')}">${href.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</a>`);
    } else exec('createLink', href);
  };
  const removeLink = () => {
    closeLink(true);
    exec('unlink');
  };
  linkRow.append(
    h('label', { class: 'ed-rt-link-label', for: urlInput.id }, t('Dirección del enlace')),
    urlInput,
    h('button', { type: 'button', class: 'btn btn-sm', onclick: applyLink }, t('Aplicar')),
    h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: removeLink }, t('Quitar enlace')),
    h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => closeLink(true) }, t('Cancelar')),
    linkMsg);
  urlInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); applyLink(); }
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeLink(true); }
  });

  function openLink() {
    const sel = doc.getSelection();
    if (!sel.rangeCount || !editable.contains(sel.anchorNode)) {
      // Sin cursor en el texto: se coloca al final para que el enlace tenga dónde ir.
      editable.focus();
      const r = doc.createRange();
      r.selectNodeContents(editable);
      r.collapse(false);
      sel.removeAllRanges();
      sel.addRange(r);
    }
    savedRange = sel.getRangeAt(0).cloneRange();
    const node = sel.anchorNode;
    const anchor = (node.nodeType === 1 ? node : node.parentElement)?.closest('a');
    urlInput.value = anchor && editable.contains(anchor) ? anchor.getAttribute('href') : '';
    linkMsg.textContent = savedRange.collapsed && !anchor
      ? t('No hay texto seleccionado: se insertará la dirección como texto del enlace.') : '';
    linkRow.hidden = false;
    urlInput.focus();
    urlInput.select();
  }

  function closeLink(restore) {
    linkRow.hidden = true;
    if (restore && savedRange) {
      editable.focus();
      const sel = doc.getSelection();
      sel.removeAllRanges();
      sel.addRange(savedRange);
    }
    savedRange = null;
  }

  const setDisabled = (off) => { for (const btn of bar.querySelectorAll('button')) btn.disabled = off; };
  return { bar, linkRow, refresh, setDisabled, openLink, isLinkOpen: () => !linkRow.hidden };
}

/**
 * Comportamiento común de un elemento editable de texto enriquecido: pegar y soltar como texto
 * plano (E6), Ctrl+K para el enlace y estado de la barra. Los eventos se registran desde el editor
 * aunque el elemento esté en el marco (que no ejecuta scripts propios).
 */
export function bindEditable(editable, { emit, format, extended = false }) {
  const doc = editable.ownerDocument;
  editable.addEventListener('input', emit);
  editable.addEventListener('keyup', format.refresh);
  editable.addEventListener('mouseup', format.refresh);
  editable.addEventListener('focus', format.refresh);
  editable.addEventListener('keydown', (e) => {
    const mod = e.ctrlKey || e.metaKey;
    if (mod && e.key.toLowerCase() === 'k') { e.preventDefault(); format.openLink(); }
    if (mod && e.key.toLowerCase() === 'u' && !extended) e.preventDefault(); // sin subrayado en la barra: se evita por coherencia
  });
  editable.addEventListener('paste', (e) => {
    e.preventDefault();
    const text = e.clipboardData?.getData('text/plain') ?? '';
    if (text) doc.execCommand('insertText', false, text);
  });
  editable.addEventListener('drop', (e) => {
    if (!e.dataTransfer?.types?.includes('text/html')) return;
    e.preventDefault();
    const text = e.dataTransfer.getData('text/plain');
    if (!text) return;
    const pos = doc.caretPositionFromPoint?.(e.clientX, e.clientY);
    const range = pos ? doc.createRange() : doc.caretRangeFromPoint?.(e.clientX, e.clientY);
    if (pos) { range.setStart(pos.offsetNode, pos.offset); range.collapse(true); }
    if (range) { const sel = doc.getSelection(); sel.removeAllRanges(); sel.addRange(range); }
    doc.execCommand('insertText', false, text);
  });
}

// ------------------------------------------------------------------ Control del inspector

/**
 * Control de una prop "richtext": vista Visual (barra + área editable) o vista HTML (código
 * editable). `set(html)` recibe HTML serializado con la lista blanca (en la vista HTML, el
 * código tal cual: el servidor lo sanea y al volver a Visual se normaliza).
 * `opts.extended`: barra completa (subrayado, tachado y alineación), p. ej. en el catálogo.
 */
export function richTextControl(value, set, opts = {}) {
  const editable = h('div', {
    class: 'ed-rt-area', contenteditable: 'true', role: 'textbox', 'aria-multiline': 'true',
    'aria-label': t('Texto'), spellcheck: 'true',
  });
  const code = h('textarea', { rows: 10, class: 'ed-code ed-rt-code', spellcheck: 'false', hidden: true, 'aria-label': t('Código HTML del texto') });
  let current = value ?? '';
  fill(editable, current);

  const emit = () => {
    const html = serialize(editable);
    if (html === current) return;
    current = html;
    set(html);
  };
  const format = formatBar(editable, emit, opts);
  bindEditable(editable, { emit, format, extended: Boolean(opts.extended) });

  // ---- Visual | HTML: las dos vistas son editables.
  const tab = (label, title) => h('button', { type: 'button', class: 'ed-rt-tab', role: 'tab', title }, label);
  const visualTab = tab(t('Visual'), t('Editar el texto con formato'));
  const codeTab = tab('HTML', t('Ver y editar el código HTML'));
  const tabs = h('div', { class: 'ed-rt-tabs', role: 'tablist', 'aria-label': t('Vista del texto') }, visualTab, codeTab);
  const show = (asCode) => {
    if (asCode === !code.hidden) return;
    if (asCode) {
      code.value = current;
    } else {
      fill(editable, code.value);
      emit();
    }
    code.hidden = !asCode;
    editable.hidden = asCode;
    format.bar.hidden = asCode;
    visualTab.setAttribute('aria-selected', String(!asCode));
    codeTab.setAttribute('aria-selected', String(asCode));
    (asCode ? code : editable).focus();
  };
  visualTab.setAttribute('aria-selected', 'true');
  codeTab.setAttribute('aria-selected', 'false');
  visualTab.addEventListener('click', () => show(false));
  codeTab.addEventListener('click', () => show(true));
  code.addEventListener('input', () => {
    current = code.value;
    set(code.value);
  });

  return h('div', { class: 'ed-rt' }, tabs, format.bar, format.linkRow, editable, code);
}
