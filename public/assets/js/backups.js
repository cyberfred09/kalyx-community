// KALYX · Copias de seguridad (ADR-0050, B3): va pidiendo pasos de como mucho 10 s hasta que la
// copia termina, sin consola ni cron. Sin JavaScript, la página muestra un botón «Continuar».
import { t } from './i18n.js';

const box = document.getElementById('backup-job');
const progress = document.getElementById('backup-progress');
const bar = document.getElementById('backup-bar');
const csrf = document.querySelector('#backup-continue input[name="_csrf"]')?.value || '';

async function run() {
  for (;;) {
    let res;
    try {
      res = await fetch(box.dataset.step, {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf },
        body: new URLSearchParams({ _csrf: csrf }),
        credentials: 'same-origin',
      });
    } catch {
      progress.textContent = t('Se ha perdido la conexión. Recarga la página para continuar.');
      return;
    }
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      progress.textContent = data.error || t('No se ha podido crear la copia.');
      return;
    }
    if (data.finished) {
      progress.textContent = t('Copia terminada.');
      bar.value = 100;
      window.location.assign(window.location.pathname);
      return;
    }
    const total = data.files_total || 0;
    const done = data.files_done || 0;
    bar.value = total ? Math.round((done / total) * 100) : 5;
    progress.textContent = data.phase === 'db'
      ? t('Copiando la base de datos…')
      : t('Copiando los medios: {n} de {total}', { n: done, total });
  }
}

if (box && box.dataset.step) run();
