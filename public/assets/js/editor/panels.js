// KALYX · Editor visual · Ancho de los paneles laterales (separadores arrastrables y por teclado).
// Es una preferencia de quien edita: se guarda en localStorage de su navegador (si está disponible).
import { announce } from './dom.js';
import { t } from '../i18n.js';

const KEY = 'kalyx:editor:panels';
const LIMITS = { left: [160, 480], insp: [240, 640] };
const CENTER_MIN = 320; // el lienzo nunca se queda más estrecho que esto
const STEP = 16;

function load() {
  try { return JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch { return {}; }
}
function store(prefs) {
  try { localStorage.setItem(KEY, JSON.stringify(prefs)); } catch { /* sin almacenamiento: dura hasta recargar */ }
}

/**
 * @param {{ main: HTMLElement, onChange: () => void }} ctx
 *   main: la rejilla .ed-main · onChange: tras cambiar un ancho (redibujar el lienzo)
 */
export function bindPanels({ main, onChange }) {
  const prefs = load();
  const panels = {
    left: { split: document.getElementById('ed-split-left'), el: document.getElementById('ed-left'), prop: '--ed-left-w', sign: 1, name: t('Panel izquierdo') },
    insp: { split: document.getElementById('ed-split-insp'), el: document.getElementById('ed-inspector'), prop: '--ed-insp-w', sign: -1, name: t('Inspector') },
  };

  const width = (key) => panels[key].el.getBoundingClientRect().width;
  const clamp = (key, px) => {
    const other = key === 'left' ? 'insp' : 'left';
    const otherWidth = panels[other].el.offsetParent ? width(other) : 0;
    const max = Math.min(LIMITS[key][1], main.getBoundingClientRect().width - otherWidth - CENTER_MIN);
    return Math.round(Math.max(LIMITS[key][0], Math.min(max, px)));
  };
  const sync = (key) => {
    const p = panels[key];
    const [min, max] = LIMITS[key];
    p.split.setAttribute('aria-valuemin', String(min));
    p.split.setAttribute('aria-valuemax', String(max));
    p.split.setAttribute('aria-valuenow', String(Math.round(width(key))));
    p.split.setAttribute('aria-valuetext', t('{n} píxeles', { n: Math.round(width(key)) }));
  };
  const apply = (key, px, save = true) => {
    const p = panels[key];
    if (px === null) {
      main.style.removeProperty(p.prop);
      delete prefs[key];
    } else {
      const value = clamp(key, px);
      main.style.setProperty(p.prop, value + 'px');
      prefs[key] = value;
    }
    if (save) store(prefs);
    sync(key);
    onChange();
  };

  for (const [key, p] of Object.entries(panels)) {
    if (typeof prefs[key] === 'number') main.style.setProperty(p.prop, prefs[key] + 'px');
    sync(key);

    p.split.addEventListener('pointerdown', (e) => {
      if (e.button !== 0) return;
      e.preventDefault();
      const startX = e.clientX;
      const startW = width(key);
      p.split.setPointerCapture(e.pointerId);
      p.split.classList.add('is-active');
      document.body.classList.add('ed-splitting');
      const move = (ev) => apply(key, startW + (ev.clientX - startX) * p.sign, false);
      const up = () => {
        p.split.removeEventListener('pointermove', move);
        p.split.removeEventListener('pointerup', up);
        p.split.removeEventListener('pointercancel', up);
        p.split.classList.remove('is-active');
        document.body.classList.remove('ed-splitting');
        store(prefs);
      };
      p.split.addEventListener('pointermove', move);
      p.split.addEventListener('pointerup', up);
      p.split.addEventListener('pointercancel', up);
    });
    p.split.addEventListener('dblclick', () => {
      apply(key, null);
      announce(t('{nombre}: ancho por defecto', { nombre: p.name }));
    });
    // Teclado: ←/→ (Mayús, a saltos grandes), Inicio/Fin (mínimo/máximo), Intro (por defecto).
    p.split.addEventListener('keydown', (e) => {
      const step = e.shiftKey ? STEP * 4 : STEP;
      let next = null;
      if (e.key === 'ArrowLeft') next = width(key) - step * p.sign;
      else if (e.key === 'ArrowRight') next = width(key) + step * p.sign;
      else if (e.key === 'Home') next = LIMITS[key][0];
      else if (e.key === 'End') next = LIMITS[key][1];
      else if (e.key === 'Enter') { e.preventDefault(); apply(key, null); return announce(t('{nombre}: ancho por defecto', { nombre: p.name })); }
      else return;
      e.preventDefault();
      apply(key, next);
      announce(t('{nombre}: {n} píxeles', { nombre: p.name, n: Math.round(width(key)) }));
    });
  }

  // Al cambiar el tamaño de la ventana, que ningún panel deje el lienzo por debajo del mínimo.
  window.addEventListener('resize', () => {
    for (const key of Object.keys(panels)) if (typeof prefs[key] === 'number') apply(key, prefs[key], false);
  });
  return { sync: () => Object.keys(panels).forEach(sync) };
}
