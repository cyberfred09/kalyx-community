// KALYX · Base de conocimiento → subir documentos (v3, V3-b). Varios archivos a la vez (selector
// o arrastrar), uno detrás de otro y por trozos (cada petición ≤ 4 MB, como los vídeos). Cada
// archivo se convierte a Markdown en el servidor; al terminar todos, se recarga la lista.
// «Convertir con IA»: si un PDF queda en espera (escaneado o pedido), se muestra el coste
// estimado y solo se envía al proveedor tras confirmarlo; luego se sigue su estado.
// Sin innerHTML: solo textos.
import { t } from './i18n.js';

const box = document.querySelector('[data-kb-upload]');
if (box) {
  const csrf = document.querySelector('input[name="_csrf"]')?.value || '';
  const max = Number(box.dataset.max) || 0;
  const input = box.querySelector('[data-kb-files]');
  const drop = box.querySelector('[data-kb-drop]');
  const queue = box.querySelector('[data-kb-queue]');
  const locale = box.querySelector('select[name="locale"]');
  const aiAll = box.querySelector('[data-kb-ai]');
  const keep = box.querySelector('[data-kb-keep]');
  const publicExt = (keep?.dataset.publicExt || '').split(',');
  const money = (n) => `$${Number(n).toFixed(n < 1 ? 3 : 2)}`;
  const sleep = (ms) => new Promise((r) => { setTimeout(r, ms); });
  let busy = false;
  const pending = [];

  const call = async (url, opts) => {
    const r = await fetch(url, { ...opts, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, Accept: 'application/json', ...(opts.headers || {}) } });
    const data = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(data.error || t('Error {estado}', { estado: r.status }));
    return data;
  };

  const row = (file) => {
    const li = document.createElement('li');
    const name = document.createElement('span');
    name.className = 'mono';
    name.textContent = file.name;
    const bar = document.createElement('progress');
    bar.max = 100;
    bar.value = 0;
    const status = document.createElement('span');
    status.className = 'muted small';
    status.textContent = t('En cola');
    li.append(name, bar, status);
    queue.append(li);
    return { li, bar, status };
  };

  const upload = async (file, ui) => {
    if (max && file.size > max) throw new Error(t('El archivo supera el máximo de {n} MB.', { n: Math.round(max / 1048576) }));
    ui.status.textContent = t('Subiendo…');
    // Markdown o HTML no van a la biblioteca de medios: su original, como mucho, privado.
    let mode = keep?.value || 'none';
    if (mode === 'public' && !publicExt.includes(file.name.split('.').pop().toLowerCase())) mode = 'private';
    const s = await call(box.dataset.start, {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: file.name, bytes: file.size, locale: locale?.value || '', ai: Boolean(aiAll?.checked), keep: mode }),
    });
    let offset = 0;
    for (;;) {
      const end = Math.min(offset + s.chunk_bytes, file.size);
      if (end >= file.size) ui.status.textContent = t('Convirtiendo…');
      const d = await call(`${box.dataset.chunkBase}/${s.token}`, {
        method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Upload-Offset': String(offset) }, body: file.slice(offset, end),
      });
      if (d.document) return d.document; // con .warning si el original no se pudo guardar
      if (d.staged) return { staged: d };
      offset = d.received;
      ui.bar.value = Math.round((offset * 100) / file.size);
    }
  };

  const run = async () => {
    if (busy) return;
    busy = true;
    let ok = 0;
    while (pending.length) {
      const { file, ui } = pending.shift();
      try {
        const doc = await upload(file, ui);
        if (doc.staged) {
          ui.bar.hidden = true;
          offer(file, ui, doc.staged);
          continue;
        }
        ui.bar.value = 100;
        ui.status.textContent = t('Listo: {n} fragmentos', { n: doc.chunks });
        const a = document.createElement('a');
        a.href = doc.url;
        a.textContent = doc.title;
        ui.li.append(a);
        if (doc.warning) {
          const w = document.createElement('span');
          w.className = 'warn-text small';
          w.textContent = doc.warning;
          ui.li.append(w);
        }
        ok++;
      } catch (e) {
        ui.bar.hidden = true;
        ui.status.textContent = e.message;
        ui.status.classList.remove('muted');
        ui.status.classList.add('pill', 'pill-fail');
      }
    }
    busy = false;
    if (ok > 0) {
      const again = document.createElement('li');
      const a = document.createElement('a');
      a.href = window.location.pathname;
      a.textContent = t('Actualizar la lista de documentos');
      again.append(a);
      queue.append(again);
    }
  };

  const button = (label, onClick) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn btn-sm';
    b.textContent = label;
    b.addEventListener('click', onClick);
    return b;
  };

  // PDF o imagen en espera: coste estimado y confirmación antes de enviarlo a la IA.
  const offer = (file, ui, d) => {
    const o = d.offer;
    ui.status.textContent = d.staged.message;
    const info = document.createElement('span');
    info.className = 'small';
    const cost = o.cost ? t('coste estimado {min}–{max}', { min: money(o.cost[0]), max: money(o.cost[1]) }) : t('coste desconocido');
    info.textContent = o.available
      ? (String(o.type).startsWith('image/')
        ? t('Imagen · {coste} · se envía a {proveedor} («{conexion}»)', { coste: cost, proveedor: o.provider, conexion: o.connection })
        : t('{n} páginas · {coste} · se envía a {proveedor} («{conexion}»)', { n: o.pages, coste: cost, proveedor: o.provider, conexion: o.connection }))
      : o.problem;
    ui.li.append(info);
    const actions = document.createElement('span');
    const discard = button(t('Descartar'), async () => {
      actions.remove();
      try { await call(d.discard_url, { method: 'POST' }); } catch { /* ya caducada */ }
      ui.status.textContent = t('Descartado: no se ha guardado nada.');
    });
    discard.classList.add('btn-ghost');
    if (o.available) {
      actions.append(button(t('Convertir con IA'), async () => {
        const ok = window.confirm(t('Se enviará «{archivo}» a {proveedor} para convertirlo a Markdown. {coste}; lo cobra el proveedor a tu cuenta y el consumo real queda en Ajustes → Inteligencia artificial. ¿Continuar?',
          { archivo: file.name, proveedor: o.provider, coste: cost }));
        if (!ok) return;
        actions.remove();
        convert(ui, d);
      }));
    } else {
      const a = document.createElement('a');
      a.href = d.settings_url;
      a.textContent = t('Configurar la inteligencia artificial');
      actions.append(a);
    }
    actions.append(' ', discard);
    ui.li.append(actions);
  };

  const fail = (ui, message) => {
    ui.status.textContent = message;
    ui.status.classList.remove('muted');
    ui.status.classList.add('pill', 'pill-fail');
  };

  const convert = async (ui, d) => {
    try {
      ui.status.textContent = t('Convirtiendo con IA… puede tardar unos minutos.');
      const s = await call(d.ai_url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ confirm: true }) });
      // La conversión sigue en el servidor aunque esta petición se corte: se consulta el estado.
      call(s.run_url, { method: 'POST' }).catch(() => {});
      for (;;) {
        await sleep(4000);
        let st;
        try { st = (await call(s.status_url, { method: 'GET' })).status; } catch { continue; }
        if (st.status === 'processing') continue;
        const a = document.createElement('a');
        a.href = s.url;
        a.textContent = st.title;
        if (st.status === 'ready') ui.status.textContent = t('Listo: {n} fragmentos', { n: st.chunks });
        else fail(ui, st.error);
        ui.li.append(a);
        return;
      }
    } catch (e) {
      fail(ui, e.message);
    }
  };

  const add = (files) => {
    for (const file of files) pending.push({ file, ui: row(file) });
    run();
  };

  input?.addEventListener('change', () => {
    add([...input.files]);
    input.value = '';
  });
  for (const type of ['dragenter', 'dragover']) {
    drop?.addEventListener(type, (ev) => { ev.preventDefault(); drop.classList.add('is-over'); });
  }
  for (const type of ['dragleave', 'drop']) {
    drop?.addEventListener(type, () => drop.classList.remove('is-over'));
  }
  drop?.addEventListener('drop', (ev) => {
    ev.preventDefault();
    add([...(ev.dataTransfer?.files || [])]);
  });
}
