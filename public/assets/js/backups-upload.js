// KALYX · Restaurar · Subida de una copia .kxb por partes de 1,5 MiB (ADR-0050, B6): no depende de
// upload_max_filesize. Cada parte va por POST con CSRF; el servidor comprueba el orden.
import { t } from './i18n.js';

const form = document.getElementById('restore-upload');
const CHUNK = 1536 * 1024; // 1,5 MiB: por debajo incluso de un post_max_size de 2M

if (form) {
  const bar = document.getElementById('r-bar');
  const status = document.getElementById('r-status');
  const csrf = form.querySelector('input[name="_csrf"]')?.value || '';
  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const file = document.getElementById('r-file').files[0];
    if (!file) return;
    if (!/\.kxb$/i.test(file.name)) {
      status.textContent = t('Elige un archivo .kxb.');
      return;
    }
    const button = form.querySelector('button[type=submit]');
    button.disabled = true;
    bar.hidden = false;
    let id = '';
    for (let offset = 0; offset < file.size; offset += CHUNK) {
      const params = new URLSearchParams({ offset: String(offset) });
      if (id) params.set('id', id);
      let res;
      try {
        res = await fetch(form.dataset.upload + '?' + params.toString(), {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/octet-stream', 'X-CSRF-Token': csrf },
          body: file.slice(offset, offset + CHUNK),
          credentials: 'same-origin',
        });
      } catch {
        status.textContent = t('Se ha perdido la conexión. Vuelve a intentarlo.');
        button.disabled = false;
        return;
      }
      const data = await res.json().catch(() => ({}));
      if (!res.ok) {
        status.textContent = data.error || t('No se ha podido subir la copia.');
        button.disabled = false;
        return;
      }
      id = data.id;
      bar.value = Math.round((Math.min(file.size, offset + CHUNK) / file.size) * 100);
      status.textContent = t('Subido el {p} %', { p: bar.value });
    }
    window.location.assign(form.dataset.next + '?upload=' + encodeURIComponent(id));
  });
}
