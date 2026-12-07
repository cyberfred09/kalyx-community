// KALYX · Constructor de formularios (módulo Formularios, ADR-0032).
// La definición se edita en el navegador y se guarda por JSON (PUT) con bloqueo optimista; la vista
// previa la pinta el servidor con el mismo renderizador que el sitio. Sin innerHTML con datos.
import { h, clear, announce } from './editor/dom.js';
import { t } from './i18n.js';

const config = JSON.parse(document.getElementById('fb-config').textContent);
const root = document.getElementById('fb-root');
const state = structuredClone(config.form);
let dirty = false;
let saving = false;
let open = null; // clave del campo desplegado

const TYPE_NAMES = config.types;
const DATA_TYPES = Object.keys(TYPE_NAMES).filter((t) => !['heading', 'paragraph'].includes(t));
const CHOICE = ['select', 'radio', 'checkboxes'];
const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

const newKey = () => 'f_' + Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => ALPHABET[b % 36]).join('');
const dataCount = () => state.fields.filter((f) => DATA_TYPES.includes(f.type)).length;

function blankField(type) {
  const f = { key: newKey(), type, label: type === 'paragraph' ? t('Texto explicativo.') : t('Nueva pregunta') };
  if (DATA_TYPES.includes(type)) Object.assign(f, { help: '', required: type === 'consent' });
  if (CHOICE.includes(type)) f.options = [t('Opción 1'), t('Opción 2')];
  if (type === 'rating') f.max = 5;
  if (type === 'scale') Object.assign(f, { min: 0, max: 10, min_label: '', max_label: '' });
  if (type === 'consent') Object.assign(f, { label: t('He leído y acepto la política de privacidad.'), link: '' });
  if (type === 'heading') f.label = t('Nueva sección');
  return f;
}

function touch() {
  dirty = true;
  paintStatus();
  schedulePreview();
}

// ------------------------------------------------------------------ Interfaz

const ui = {
  status: h('span', { class: 'fb-status', role: 'status', 'aria-live': 'polite' }),
  errors: h('div', { class: 'alert alert-fail', role: 'alert', hidden: true }),
  fields: h('div', { class: 'fb-fields' }),
  count: h('p', { class: 'small muted' }),
  preview: h('div', { class: 'fb-preview', 'aria-label': t('Vista previa') }),
  save: h('button', { type: 'button', class: 'btn' }, t('Guardar')),
};

function input(attrs, value, onInput) {
  const el = h(attrs.tag || 'input', { ...attrs, tag: undefined, value: value ?? '' });
  el.addEventListener('input', () => onInput(el.value));
  return el;
}
const field = (label, control, hint = null) => {
  const id = 'fb' + Math.random().toString(36).slice(2, 8);
  const target = control.matches('input, select, textarea') ? control : control.querySelector('input, select, textarea');
  if (target && !target.id) target.id = id;
  return h('div', { class: 'field' }, h('label', { for: target?.id }, label), control, hint ? h('p', { class: 'hint' }, hint) : null);
};

function metaPanel() {
  const cat = h('select', {}, h('option', { value: '' }, t('Sin categoría')),
    ...config.categories.map((c) => h('option', { value: String(c.id), selected: c.id === state.category_id }, c.name)));
  cat.addEventListener('change', () => { state.category_id = cat.value === '' ? null : Number(cat.value); touch(); });
  const status = h('select', {}, ...[['draft', t('Borrador (no se puede enviar)')], ['published', t('Publicado')], ['closed', t('Cerrado (muestra el mensaje de cierre)')]]
    .map(([v, l]) => h('option', { value: v, selected: state.status === v }, l)));
  status.addEventListener('change', () => { state.status = status.value; touch(); });
  const s = state.settings;
  const set = (k, cast = (v) => v) => (v) => { s[k] = cast(v); touch(); };
  return h('section', { class: 'panel' },
    h('h2', {}, t('Datos generales')),
    h('div', { class: 'form-grid' },
      field(t('Nombre'), input({ maxlength: 120, required: true }, state.name, (v) => { state.name = v; touch(); })),
      field(t('Categoría'), cat),
      field(t('Estado'), status)),
    h('details', { class: 'fb-settings' }, h('summary', {}, t('Ajustes del envío')),
      h('div', { class: 'form-grid' },
        field(t('Texto del botón'), input({ maxlength: 60 }, s.submit_label, set('submit_label'))),
        field(t('Máx. envíos por persona y hora'), input({ type: 'number', min: 1, max: 100 }, s.rate_per_hour, set('rate_per_hour', Number)), t('Límite antispam por dispositivo (sin guardar su IP).')),
        field(t('Cerrar el'), input({ type: 'datetime-local' }, s.closes_at, set('closes_at')), t('Opcional: a partir de esa fecha no admite respuestas.')),
        field(t('Máximo de respuestas'), input({ type: 'number', min: 0, max: 1000000 }, s.max_submissions, set('max_submissions', Number)), t('0 = sin límite.'))),
      field(t('Mensaje de agradecimiento'), input({ tag: 'textarea', rows: 2, maxlength: 500 }, s.success_message, set('success_message'))),
      field(t('Mensaje cuando está cerrado'), input({ tag: 'textarea', rows: 2, maxlength: 300 }, s.closed_message, set('closed_message')))),
    h('details', { class: 'fb-settings' }, h('summary', {}, t('Avisos por correo y privacidad')),
      field(t('Avisar de cada respuesta a'), input({ tag: 'textarea', rows: 2, placeholder: 'equipo@ejemplo.es, otra@ejemplo.es' },
        Array.isArray(s.notify_emails) ? s.notify_emails.join(', ') : s.notify_emails, set('notify_emails')),
        t('Hasta 5 direcciones. Necesita el correo saliente configurado en Ajustes. Si el formulario tiene un campo de correo, «responder» contesta a quien escribió.')),
      h('label', { class: 'check' }, (() => {
        const box = h('input', { type: 'checkbox', checked: !!s.copy_to_sender });
        box.addEventListener('change', () => { s.copy_to_sender = box.checked; touch(); });
        return box;
      })(), t(' Enviar una confirmación a quien responde (si hay un campo de correo)')),
      h('p', { class: 'hint' }, t('La confirmación solo dice que se recibió y repite el mensaje de agradecimiento: no reenvía lo que escribió la persona.')),
      field(t('Borrar las respuestas con más de (días)'), input({ type: 'number', min: 0, max: 3650 }, s.retention_days ?? 0, set('retention_days', Number)),
        t('0 = conservarlas siempre. Se aplica a diario (php kalyx forms:purge) y al abrir las respuestas.'))));
}

function fieldCard(f, i) {
  const update = (k, cast = (v) => v) => (v) => { f[k] = cast(v); touch(); summary.textContent = title(); };
  const title = () => `${i + 1}. ${f.label || t('(sin etiqueta)')} · ${TYPE_NAMES[f.type]}${f.required ? ' · ' + t('obligatorio') : ''}`;
  const summary = h('span', {}, title());
  const body = [];
  const isData = DATA_TYPES.includes(f.type);
  body.push(field(f.type === 'paragraph' ? t('Texto') : f.type === 'consent' ? t('Texto que se acepta') : f.type === 'heading' ? t('Título') : t('Etiqueta (la pregunta)'),
    input(f.type === 'paragraph' || f.type === 'consent' ? { tag: 'textarea', rows: 2, maxlength: f.type === 'paragraph' ? 1000 : 500 } : { maxlength: 200 }, f.label, update('label'))));
  if (isData && f.type !== 'consent') {
    const req = h('input', { type: 'checkbox', checked: f.required });
    req.addEventListener('change', () => { f.required = req.checked; touch(); summary.textContent = title(); });
    body.push(h('label', { class: 'check' }, req, ' Obligatorio'));
  }
  if (isData) body.push(field(t('Ayuda (opcional)'), input({ maxlength: 300 }, f.help, update('help'))));
  if (['text', 'textarea', 'email', 'phone', 'url', 'number'].includes(f.type)) body.push(field(t('Texto de ejemplo (opcional)'), input({ maxlength: 120 }, f.placeholder, update('placeholder'))));
  if (CHOICE.includes(f.type)) {
    body.push(field(t('Opciones (una por línea)'), input({ tag: 'textarea', rows: Math.min(10, Math.max(3, f.options.length + 1)) }, f.options.join('\n'),
      (v) => { f.options = v.split('\n').map((o) => o.trim()).filter(Boolean); touch(); }), t('Máximo 50. Las respuestas guardan el texto de la opción.')));
  }
  if (f.type === 'text' || f.type === 'textarea') body.push(field(t('Máximo de caracteres'), input({ type: 'number', min: 1, max: f.type === 'text' ? 500 : 5000 }, f.max ?? (f.type === 'text' ? 200 : 5000), update('max', Number))));
  if (f.type === 'number') {
    body.push(h('div', { class: 'form-grid' },
      field(t('Mínimo'), input({ type: 'number', step: 'any' }, f.min, update('min', (v) => (v === '' ? null : Number(v))))),
      field(t('Máximo'), input({ type: 'number', step: 'any' }, f.max, update('max', (v) => (v === '' ? null : Number(v))))),
      field(t('Decimales'), input({ type: 'number', min: 0, max: 6 }, f.decimals ?? 0, update('decimals', Number)))));
  }
  if (f.type === 'rating') body.push(field(t('Número de estrellas'), input({ type: 'number', min: 3, max: 10 }, f.max, update('max', Number))));
  if (f.type === 'scale') {
    body.push(h('div', { class: 'form-grid' },
      field(t('Desde'), input({ type: 'number', min: 0, max: 1 }, f.min, update('min', Number))),
      field(t('Hasta'), input({ type: 'number', min: 2, max: 10 }, f.max, update('max', Number))),
      field(t('Texto del extremo inferior'), input({ maxlength: 60 }, f.min_label, update('min_label'))),
      field(t('Texto del extremo superior'), input({ maxlength: 60 }, f.max_label, update('max_label')))));
  }
  if (f.type === 'consent') body.push(field(t('Enlace del «Leer» (opcional)'), input({ maxlength: 2048, placeholder: t('Vacío = la política de privacidad del sitio') }, f.link === '/privacidad' ? '' : f.link, update('link')),
    t('Si lo dejas vacío, abre la política de Ajustes → Privacidad y cookies (cuando esté publicada).')));
  const move = (d) => {
    const to = i + d;
    if (to < 0 || to >= state.fields.length) return;
    [state.fields[i], state.fields[to]] = [state.fields[to], state.fields[i]];
    open = f.key;
    touch();
    paintFields();
    announce(d < 0 ? t('Campo subido') : t('Campo bajado'));
  };
  const btn = (label, fn, attrs = {}) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onclick: fn, ...attrs }, label);
  body.push(h('div', { class: 'button-row' },
    btn('↑', () => move(-1), { disabled: i === 0, 'aria-label': t('Subir {nombre}', { nombre: f.label || t('campo') }) }),
    btn('↓', () => move(1), { disabled: i === state.fields.length - 1, 'aria-label': t('Bajar {nombre}', { nombre: f.label || t('campo') }) }),
    btn(t('Duplicar'), () => {
      if (isData && dataCount() >= config.maxDataFields) return announce(t('Máximo {max_data_fields} campos con datos.', { max_data_fields: config.maxDataFields }));
      const copy = { ...structuredClone(f), key: newKey() };
      state.fields.splice(i + 1, 0, copy);
      open = copy.key;
      touch();
      paintFields();
    }),
    btn(t('Quitar'), () => {
      if (config.submissions > 0 && isData && !confirm(t('Este formulario ya tiene respuestas: los datos recogidos de este campo se conservan, pero dejará de preguntarse. ¿Quitarlo?'))) return;
      state.fields.splice(i, 1);
      touch();
      paintFields();
      announce(t('Campo quitado'));
    })));
  const card = h('details', { class: 'fb-field', open: open === f.key, data: { key: f.key } }, h('summary', {}, summary), ...body);
  card.addEventListener('toggle', () => { if (card.open) open = f.key; });
  return card;
}

function paintFields() {
  clear(ui.fields);
  state.fields.forEach((f, i) => ui.fields.append(fieldCard(f, i)));
  if (!state.fields.length) ui.fields.append(h('p', { class: 'muted' }, t('Sin campos todavía: añade el primero.')));
  ui.count.textContent = t('{n} de {max} campos con datos.', { n: dataCount(), max: config.maxDataFields });
  ui.fields.querySelector(`[data-key="${open}"] summary`)?.focus();
}

function addPanel() {
  const type = h('select', { 'aria-label': t('Tipo de campo') }, ...Object.entries(TYPE_NAMES).map(([k, v]) => h('option', { value: k }, v)));
  const add = (f) => {
    if (DATA_TYPES.includes(f.type) && dataCount() >= config.maxDataFields) return announce(t('Máximo {max_data_fields} campos con datos.', { max_data_fields: config.maxDataFields }));
    state.fields.push(f);
    open = f.key;
    touch();
    paintFields();
  };
  return h('section', { class: 'panel' },
    h('h2', {}, t('Añadir')),
    h('div', { class: 'cat-row' }, type, h('button', { type: 'button', class: 'btn btn-sm', onclick: () => add(blankField(type.value)) }, t('Añadir campo'))),
    h('p', { class: 'small muted' }, t('Campos estándar:')),
    h('div', { class: 'button-row' }, ...Object.values(config.standard).map((std) => h('button', {
      type: 'button', class: 'btn btn-ghost btn-sm', onclick: () => add({ ...blankField(std.type), ...structuredClone(std), key: newKey() }),
    }, std.type === 'consent' ? t('Consentimiento') : std.label))));
}

// ------------------------------------------------------------------ Guardar y vista previa

function payload() {
  return { name: state.name, category_id: state.category_id, status: state.status, settings: state.settings, fields: state.fields, revision: state.revision };
}

function paintStatus(text = null) {
  ui.status.textContent = text ?? (saving ? t('Guardando…') : dirty ? t('Cambios sin guardar') : t('Guardado · versión {version}', { version: state.version }));
  ui.save.disabled = saving || !dirty;
  ui.save.classList.toggle('is-busy', saving);
  ui.save.title = !saving && !dirty ? t('No hay cambios que guardar') : '';
}

function showErrors(errors) {
  for (const card of ui.fields.querySelectorAll('.fb-field')) card.classList.remove('has-error');
  const list = Object.entries(errors || {});
  ui.errors.hidden = list.length === 0;
  clear(ui.errors);
  if (!list.length) return;
  ui.errors.append(h('strong', {}, t('Revisa estos puntos:')), h('ul', {}, ...list.map(([path, msg]) => {
    const m = /^fields\[(\d+)\]/.exec(path);
    const f = m ? state.fields[Number(m[1])] : null;
    if (f) ui.fields.querySelector(`[data-key="${f.key}"]`)?.classList.add('has-error');
    return h('li', {}, f ? t('«{campo}»: {error}', { campo: f.label || TYPE_NAMES[f.type], error: msg }) : msg);
  })));
}

async function save() {
  if (saving || !dirty) return;
  saving = true;
  paintStatus();
  try {
    const res = await fetch(config.save, {
      method: 'PUT', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': config.csrf },
      body: JSON.stringify(payload()),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      showErrors(data.errors && Object.keys(data.errors).length ? data.errors : { _: data.error || t('Error {estado}', { estado: res.status }) });
      saving = false;
      return paintStatus(res.status === 409 ? t('Otra persona guardó antes: recarga la página.') : t('No se pudo guardar.'));
    }
    state.revision = data.revision;
    state.version = data.version;
    dirty = false;
    showErrors({});
    announce(data.new_version ? t('Guardado como versión {version} (las respuestas anteriores conservan la suya).', { version: data.version }) : t('Guardado'));
  } catch (e) {
    showErrors({ _: t('No se pudo guardar: {error}', { error: e.message }) });
  }
  saving = false;
  paintStatus();
}

let timer = null;
function schedulePreview() {
  clearTimeout(timer);
  timer = setTimeout(preview, 400);
}
async function preview() {
  try {
    const res = await fetch(config.preview, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': config.csrf },
      body: JSON.stringify(payload()),
    });
    const data = await res.json();
    clear(ui.preview);
    if (data.html) {
      // HTML generado y escapado por el servidor (FormRenderer); DOMParser no ejecuta scripts.
      const doc = new DOMParser().parseFromString(data.html, 'text/html');
      ui.preview.append(...[...doc.body.childNodes].map((n) => document.importNode(n, true)));
    } else {
      ui.preview.append(h('p', { class: 'muted' }, t('Completa los campos marcados para ver la vista previa.')));
    }
  } catch {
    clear(ui.preview).append(h('p', { class: 'muted' }, t('No se pudo cargar la vista previa.')));
  }
}

// ------------------------------------------------------------------ Arranque

ui.save.addEventListener('click', save);
document.addEventListener('keydown', (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); save(); }
});
window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

clear(root).append(
  h('div', { class: 'fb-bar' }, ui.save, ui.status,
    config.submissions > 0 ? h('span', { class: 'small muted' }, t('Tiene {submissions} respuesta(s): si cambias los campos se guardará una versión nueva y las anteriores conservan la suya.', { submissions: config.submissions })) : null),
  ui.errors,
  h('div', { class: 'fb-grid' },
    h('div', {}, metaPanel(), h('section', { class: 'panel' }, h('h2', {}, t('Campos')), ui.count, ui.fields), addPanel()),
    h('section', { class: 'panel fb-preview-panel' }, h('h2', {}, t('Vista previa')), ui.preview)),
);
paintFields();
paintStatus();
preview();
