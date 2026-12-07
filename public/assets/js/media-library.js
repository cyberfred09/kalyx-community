// KALYX · Biblioteca de medios (L3a/L3b): arrastrar archivos y subirlos uno a uno con progreso.
// Las imágenes van en una petición; los vídeos y los documentos (V3-b2), por trozos de 4 MB (ADR-0026).
// Sin JavaScript el formulario funciona igual para imágenes (subida múltiple normal).
import { t } from './i18n.js';
const form = document.getElementById('media-upload');
if (form) {
  const input = document.getElementById('media-file');
  const list = document.getElementById('media-progress');
  const token = form.querySelector('input[name="_csrf"]')?.value ?? '';
  const IMAGE_MAX = Number(form.dataset.imageMax || 5242880);
  const VIDEO_MAX = Number(form.dataset.videoMax || 104857600);
  const IMAGES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
  const VIDEOS = ['video/mp4', 'video/webm'];
  const DOCUMENT_MAX = Number(form.dataset.documentMax || 52428800);
  // Por extensión: el tipo que da el navegador para Office u OpenDocument varía. El servidor comprueba el contenido.
  const DOCUMENTS = /\.(pdf|docx|xlsx|pptx|odt|ods|odp|csv|txt)$/i;
  const headers = { 'X-CSRF-Token': token, Accept: 'application/json' };

  const line = (text, kind = '') => {
    const li = document.createElement('li');
    li.textContent = text;
    if (kind) li.className = kind;
    list.append(li);
    return li;
  };
  const call = async (url, init) => {
    const res = await fetch(url, { credentials: 'same-origin', ...init, headers: { ...headers, ...(init.headers || {}) } });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || t('error {estado}', { estado: res.status }));
    return data;
  };

  async function uploadImage(file) {
    const body = new FormData();
    body.append('file', file);
    return call(form.action, { method: 'POST', body });
  }

  async function uploadVideo(file, progress) {
    const start = await call(form.dataset.video, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: file.name, bytes: file.size }) });
    let offset = 0;
    while (offset < file.size) {
      const data = await call(`${form.dataset.video}/${start.token}`, {
        method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Upload-Offset': String(offset) }, body: file.slice(offset, offset + start.chunk_bytes),
      });
      if (data.media) return data;
      offset = data.received;
      progress(offset / file.size);
    }
    throw new Error(t('la subida no se completó'));
  }

  async function upload(files) {
    list.replaceChildren();
    let ok = 0;
    for (const file of files) {
      const li = line(`${file.name}: subiendo…`);
      const doc = DOCUMENTS.test(file.name);
      const video = !doc && VIDEOS.includes(file.type);
      if (!doc && !video && !IMAGES.includes(file.type)) { li.textContent = t('{nombre}: tipo no admitido.', { nombre: file.name }); li.className = 'fail'; continue; }
      const max = doc ? DOCUMENT_MAX : video ? VIDEO_MAX : IMAGE_MAX;
      if (file.size > max) { li.textContent = t('{nombre}: supera los {n} MB.', { nombre: file.name, n: Math.round(max / 1048576) }); li.className = 'fail'; continue; }
      try {
        const data = video || doc ? await uploadVideo(file, (p) => { li.textContent = `${file.name}: subiendo… ${Math.round(p * 100)} %`; }) : await uploadImage(file);
        li.textContent = `${file.name}: ${data.duplicate ? 'ya estaba en la biblioteca' : 'subido'}.`;
        li.className = 'ok';
        ok++;
      } catch (e) {
        li.textContent = `${file.name}: ${e.message}`;
        li.className = 'fail';
      }
    }
    if (ok > 0) {
      line(t('Actualizando la biblioteca…'));
      setTimeout(() => location.reload(), 900);
    }
  }

  form.addEventListener('submit', (e) => {
    if (!input.files.length) return;
    e.preventDefault();
    upload([...input.files]);
  });
  for (const type of ['dragenter', 'dragover']) {
    form.addEventListener(type, (e) => { e.preventDefault(); form.classList.add('is-over'); });
  }
  for (const type of ['dragleave', 'drop']) {
    form.addEventListener(type, (e) => { e.preventDefault(); form.classList.remove('is-over'); });
  }
  form.addEventListener('drop', (e) => {
    const files = [...(e.dataTransfer?.files || [])];
    if (files.length) upload(files);
  });
}
