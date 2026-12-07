// KALYX · Asistentes de IA → «Probar como visitante» (v3, V3-c). Un turno cada vez con la
// configuración guardada; el historial vive solo en esta página (no se guarda). Muestra las
// fuentes, las herramientas usadas y las fichas. El texto del modelo se pinta con el mismo
// Markdown seguro que el widget del sitio (assets/js/site/assistant.js: solo nodos de texto).
import { t } from './i18n.js';

const box = document.querySelector('[data-agent-test]');
if (box) {
  const csrf = document.querySelector('input[name="_csrf"]')?.value || '';
  const log = box.querySelector('[data-log]');
  const form = box.querySelector('[data-form]');
  const input = form.querySelector('textarea');
  const send = form.querySelector('button[type=submit]');
  let history = [];

  const line = (cls, text) => {
    const el = document.createElement('div');
    el.className = `agent-test-msg ${cls}`;
    if (cls === 'is-bot' && window.KalyxMarkdown) {
      window.KalyxMarkdown(el, text);
    } else {
      el.textContent = text;
    }
    log.appendChild(el);
    log.scrollTop = log.scrollHeight;
    return el;
  };
  const meta = (el, d) => {
    const p = document.createElement('p');
    p.className = 'muted small';
    const tools = (d.tools || []).map((x) => x.name + (x.ok ? '' : ' ✗')).join(', ');
    p.textContent = [
      d.sources?.length ? t('Fuentes: {lista}', { lista: d.sources.map((s) => s.url).join(' · ') }) : t('Sin fuentes'),
      tools ? t('Herramientas: {lista}', { lista: tools }) : '',
      t('Fichas: {entrada} de entrada, {salida} de salida', { entrada: d.tokens.input, salida: d.tokens.output }),
      d.model,
    ].filter(Boolean).join(' · ');
    el.appendChild(p);
    // Acciones propuestas (V3-c2): en la prueba solo se muestran, sin botones.
    (d.actions || []).forEach((card) => {
      if (window.KalyxAssistantCard) { el.appendChild(window.KalyxAssistantCard(card, null)); }
    });
  };

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
  });
  box.querySelector('[data-reset]').addEventListener('click', () => {
    history = [];
    log.replaceChildren();
    input.focus();
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const message = input.value.trim();
    if (!message || send.disabled) return;
    line('is-user', message);
    input.value = '';
    send.disabled = true;
    const label = send.textContent;
    send.textContent = send.dataset.busy || label;
    const fd = new FormData();
    fd.append('message', message);
    fd.append('history', JSON.stringify(history));
    try {
      const r = await fetch(box.dataset.endpoint, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, Accept: 'application/json' } });
      const d = await r.json();
      if (d.ok) {
        meta(line('is-bot', d.text), d);
        history.push({ role: 'user', content: message }, { role: 'assistant', content: d.text });
      } else {
        line('is-error', d.message || t('Error'));
      }
    } catch {
      line('is-error', t('No hay conexión. Inténtalo de nuevo.'));
    }
    send.disabled = false;
    send.textContent = label;
    input.focus();
  });
}
