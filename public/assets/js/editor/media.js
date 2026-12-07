// KALYX · Editor visual · Medios (L3a, ADR-0027): selector de la biblioteca, subida y miniaturas.
// Los medios se guardan en el AST por id; aquí solo se consultan sus datos públicos
// (miniatura, nombre, dimensiones), nunca rutas de disco.
import { h, clear, announce } from './dom.js';
import { t } from '../i18n.js';

export const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
export const VIDEO_TYPES = ['video/mp4', 'video/webm'];
const KIND_TYPES = { image: IMAGE_TYPES, gif: ['image/gif'], video: VIDEO_TYPES };

export class MediaLibrary {
  /**
   * @param {{ config: {list: string, upload: string, library: string, maxBytes: number}|null, csrf: string,
   *           openDialog: (dlg: HTMLDialogElement) => void, dialog: HTMLDialogElement }} ctx
   *   config null: quien edita no tiene media.upload (no puede elegir ni subir)
   */
  constructor(ctx) {
    this.ctx = ctx;
    this.cache = new Map();
  }

  get enabled() {
    return Boolean(this.ctx.config);
  }

  cached(id) {
    return this.cache.get(id) ?? null;
  }

  /** Datos de medios concretos (los que no estén ya en caché). */
  async info(ids) {
    const missing = [...new Set(ids)].filter((id) => Number.isInteger(id) && !this.cache.has(id));
    if (this.enabled && missing.length) {
      const data = await this.get(`${this.ctx.config.list}?ids=${missing.slice(0, 100).join(',')}`);
      for (const item of data.items) this.cache.set(item.id, item);
      for (const id of missing) if (!this.cache.has(id)) this.cache.set(id, null); // ya no existe
    }
    return new Map(ids.map((id) => [id, this.cache.get(id) ?? null]));
  }

  async get(url) {
    const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || t('Error {estado}', { estado: res.status }));
    return data;
  }

  /** Problema de un archivo antes de subirlo (tipo o tamaño), o null. */
  problem(file, kinds = ['image', 'gif', 'video']) {
    const types = [...new Set(kinds.flatMap((k) => KIND_TYPES[k] || []))];
    if (!types.includes(file.type)) return t('«{nombre}»: tipo no admitido ({tipos}).', { nombre: file.name, tipos: kinds.includes('video') && kinds.length === 1 ? t('MP4 o WebM') : kinds.includes('video') ? t('JPEG, PNG, WebP, GIF, MP4 o WebM') : t('JPEG, PNG, WebP o GIF') });
    const max = VIDEO_TYPES.includes(file.type) ? this.ctx.config.videoMaxBytes : this.ctx.config.maxBytes;
    if (file.size > max) return t('«{nombre}»: supera los {n} MB.', { nombre: file.name, n: Math.round(max / 1048576) });
    return null;
  }

  /** Sube un archivo a la biblioteca y devuelve sus datos públicos (vídeos por trozos). */
  async upload(file, { kinds, onProgress } = {}) {
    const problem = this.problem(file, kinds);
    if (problem) throw new Error(problem);
    if (VIDEO_TYPES.includes(file.type)) return this.uploadVideo(file, onProgress);
    const body = new FormData();
    body.append('file', file);
    const res = await fetch(this.ctx.config.upload, {
      method: 'POST', body, credentials: 'same-origin', headers: { 'X-CSRF-Token': this.ctx.csrf, Accept: 'application/json' },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(t('«{nombre}»: {error}', { nombre: file.name, error: data.error || t('error {estado}', { estado: res.status }) }));
    this.cache.set(data.media.id, data.media);
    return data.media;
  }

  /** Vídeo por trozos (ADR-0026): cada petición ≤ 4 MB, con el desplazamiento exacto. */
  async uploadVideo(file, onProgress = () => {}) {
    const headers = { 'X-CSRF-Token': this.ctx.csrf, Accept: 'application/json' };
    const call = async (url, init) => {
      const res = await fetch(url, { credentials: 'same-origin', ...init, headers: { ...headers, ...init.headers } });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(t('«{nombre}»: {error}', { nombre: file.name, error: data.error || t('error {estado}', { estado: res.status }) }));
      return data;
    };
    const start = await call(this.ctx.config.videoUpload, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: file.name, bytes: file.size }),
    });
    let offset = 0;
    while (offset < file.size) {
      const piece = file.slice(offset, offset + start.chunk_bytes);
      const data = await call(`${this.ctx.config.videoUpload}/${start.token}`, {
        method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Upload-Offset': String(offset) }, body: piece,
      });
      if (data.media) {
        onProgress(1);
        this.cache.set(data.media.id, data.media);
        return data.media;
      }
      offset = data.received;
      onProgress(offset / file.size);
    }
    throw new Error(t('«{nombre}»: la subida no se completó.', { nombre: file.name }));
  }

  /**
   * Cuadro de selección: biblioteca con búsqueda, «Cargar más» y subida desde el ordenador.
   * Resuelve con el id elegido o null si se cancela.
   */
  pick({ kinds = ['image', 'gif'], title = null, multiple = false } = {}) {
    if (!this.enabled) return Promise.resolve(multiple ? [] : null);
    const video = kinds.length === 1 && kinds[0] === 'video';
    title ??= video ? t('Elegir vídeo') : multiple ? t('Elegir imágenes') : t('Elegir imagen');
    const dlg = this.ctx.dialog;
    return new Promise((resolve) => {
      let chosen = null;
      const picked = []; // selección múltiple, en el orden en que se marcan
      let page = 1;
      let query = '';
      const grid = h('ul', { class: 'ed-media-grid', role: 'list' });
      const status = h('p', { class: 'hint', 'aria-live': 'polite' });
      const more = h('button', { type: 'button', class: 'btn btn-ghost btn-sm', hidden: true }, t('Cargar más'));
      const search = h('input', { type: 'search', placeholder: t('Buscar por nombre o texto alternativo'), maxlength: 100, 'aria-label': t('Buscar en la biblioteca') });
      const file = h('input', { type: 'file', multiple: true, accept: [...new Set(kinds.flatMap((k) => KIND_TYPES[k] || []))].join(','), class: 'sr-only', id: 'ed-media-file' });
      const confirm = h('button', { type: 'button', class: 'btn', hidden: !multiple, disabled: true, onclick: () => { chosen = picked.slice(); dlg.close(); } }, t('Añadir'));
      const paintConfirm = () => { confirm.disabled = picked.length === 0; confirm.textContent = picked.length ? t('Añadir {n}', { n: picked.length }) : t('Añadir'); };
      const uploadBtn = h('label', { class: 'btn btn-sm', for: 'ed-media-file' }, t('Subir desde el ordenador…'));

      const item = (m) => h('li', {}, h('button', {
        type: 'button', class: 'ed-media-item', title: `${m.name || `Archivo #${m.id}`} · ${m.width}×${m.height}`,
        aria: multiple ? { pressed: 'false' } : {},
        onclick: (e) => {
          if (!multiple) { chosen = m.id; dlg.close(); return; }
          const at = picked.indexOf(m.id);
          if (at >= 0) picked.splice(at, 1); else picked.push(m.id);
          e.currentTarget.setAttribute('aria-pressed', String(at < 0));
          paintConfirm();
        },
      }, h('span', { class: 'ed-media-thumb' }, m.thumb ? h('img', { src: m.thumb, alt: '', loading: 'lazy' }) : (m.kind === 'video' ? h('span', { class: 'ed-media-video' }, '▶') : null),
        m.kind === 'gif' ? h('span', { class: 'ed-media-badge' }, 'GIF') : m.kind === 'video' ? h('span', { class: 'ed-media-badge' }, t('Vídeo')) : null),
      h('span', { class: 'ed-media-name' }, m.name || t('Archivo #{id}', { id: m.id }))));

      const load = async (reset = false) => {
        if (reset) { page = 1; clear(grid); }
        status.textContent = t('Cargando…');
        try {
          const params = new URLSearchParams({ page: String(page) });
          if (query) params.set('q', query);
          if (kinds.length === 1) params.set('kind', kinds[0]);
          const data = await this.get(`${this.ctx.config.list}?${params}`);
          const items = data.items.filter((m) => kinds.includes(m.kind));
          for (const m of items) this.cache.set(m.id, m);
          grid.append(...items.map(item));
          more.hidden = data.page >= data.pages;
          status.textContent = grid.children.length ? t('{n, plural, one {{n} archivo} other {{n} archivos}} en la biblioteca.', { n: data.total }) : (query ? t('Nada coincide con la búsqueda.') : t('La biblioteca está vacía: sube el primer archivo.'));
        } catch (e) {
          status.textContent = t('No se pudo cargar la biblioteca: {error}', { error: e.message });
        }
      };
      const uploadFiles = async (files) => {
        let last = null;
        for (const f of files) {
          status.textContent = t('Subiendo «{nombre}»…', { nombre: f.name });
          try {
            last = await this.upload(f, { kinds, onProgress: (p) => { status.textContent = t('Subiendo «{nombre}»… {n} %', { nombre: f.name, n: Math.round(p * 100) }); } });
            grid.prepend(item(last));
          } catch (e) {
            status.textContent = e.message;
            return;
          }
        }
        if (last) {
          status.textContent = multiple ? t('Subido. Márcalo y pulsa «Añadir».') : files.length === 1 ? t('Subido. Púlsalo para usarlo.') : t('{n} archivos subidos. Pulsa el que quieras usar.', { n: files.length });
          announce(status.textContent);
          grid.querySelector('button')?.focus();
        }
      };

      let timer = null;
      const ac = new AbortController(); // los oyentes del cuadro (reutilizado) se quitan al cerrar
      const signal = ac.signal;
      search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => { query = search.value.trim(); load(true); }, 300); });
      more.addEventListener('click', () => { page++; load(); });
      file.addEventListener('change', () => { if (file.files.length) uploadFiles([...file.files]); file.value = ''; });
      dlg.addEventListener('dragover', (e) => { if (e.dataTransfer?.types?.includes('Files')) { e.preventDefault(); dlg.classList.add('is-over'); } }, { signal });
      dlg.addEventListener('dragleave', () => dlg.classList.remove('is-over'), { signal });
      dlg.addEventListener('drop', (e) => {
        dlg.classList.remove('is-over');
        const files = [...(e.dataTransfer?.files || [])];
        if (files.length) { e.preventDefault(); uploadFiles(files); }
      }, { signal });

      clear(dlg).append(
        h('h2', { id: 'ed-media-title' }, title),
        h('div', { class: 'ed-media-bar' }, search, uploadBtn, file),
        h('p', { class: 'hint' }, multiple ? t('Marca las que quieras (en ese orden) y pulsa «Añadir». También puedes arrastrar archivos aquí.')
          : video ? t('Pulsa un vídeo para usarlo. También puedes arrastrar aquí un MP4 o WebM (hasta 100 MB).') : t('Pulsa una imagen para usarla. También puedes arrastrar archivos aquí.')),
        grid, status,
        h('div', { class: 'button-row' }, confirm, more,
          h('a', { class: 'btn btn-ghost btn-sm', href: this.ctx.config.library, target: '_blank', rel: 'noopener' }, t('Abrir la biblioteca ↗')),
          h('button', { type: 'button', class: 'btn btn-ghost', onclick: () => dlg.close() }, t('Cancelar'))),
      );
      dlg.setAttribute('aria-labelledby', 'ed-media-title');
      dlg.classList.add('ed-dialog-wide', 'ed-dialog-media');
      dlg.addEventListener('close', () => {
        ac.abort();
        clearTimeout(timer);
        dlg.classList.remove('ed-dialog-wide', 'ed-dialog-media', 'is-over');
        dlg.removeAttribute('aria-labelledby');
        resolve(multiple ? (chosen ?? []) : chosen);
      }, { once: true });
      this.ctx.openDialog(dlg);
      search.focus();
      load(true);
    });
  }
}

/**
 * Control del inspector para una prop "media": miniatura, nombre y «Elegir… / Quitar».
 * @param {{kinds?: string[], label?: string}} def
 */
export function mediaControl(def, value, set, media) {
  const box = h('div', { class: 'ed-media-field' });
  const draw = () => {
    clear(box);
    const m = Number.isInteger(value) ? media.cached(value) : null;
    if (Number.isInteger(value) && m === null && media.enabled && !media.cache.has(value)) {
      box.append(h('p', { class: 'hint' }, t('Cargando…')));
      media.info([value]).then(draw).catch(() => { clear(box).append(h('p', { class: 'hint' }, t('No se pudo cargar la imagen.'))); });
      return;
    }
    if (m) {
      box.append(h('div', { class: 'ed-media-current' },
        m.thumb ? h('img', { src: m.thumb, alt: '' }) : h('span', { class: 'ed-media-video' }, '▶'),
        h('span', {}, h('strong', {}, m.name || t('Archivo #{id}', { id: m.id })), h('br'), `${m.width}×${m.height}`,
          m.kind !== 'video' && !m.alt ? h('span', { class: 'ed-warn' }, t(' · sin texto alternativo')) : '')));
    } else if (Number.isInteger(value)) {
      box.append(h('p', { class: 'ed-warn' }, media.enabled ? t('El archivo ya no existe en la biblioteca: elige otro.') : t('Archivo #{value}', { value })));
    }
    if (!media.enabled) {
      box.append(h('p', { class: 'hint' }, t('Para elegir o subir archivos necesitas el permiso de Medios.')));
      return;
    }
    box.append(h('div', { class: 'button-row' },
      h('button', { type: 'button', class: 'btn btn-sm', onclick: async () => {
        const id = await media.pick({ kinds: def.kinds || ['image', 'gif'] });
        if (id !== null) { value = id; set(id); draw(); announce(t('Archivo elegido')); }
      } }, Number.isInteger(value) ? t('Cambiar…') : t('Elegir…')),
      // Si el archivo es obligatorio (p. ej. cada imagen de una galería) solo se puede cambiar, no quitar.
      Number.isInteger(value) && !def.required ? h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => { value = undefined; set(undefined); draw(); } }, t('Quitar')) : null));
  };
  draw();
  return box;
}
