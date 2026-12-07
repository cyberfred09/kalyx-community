// KALYX · Mi perfil · Verificación en dos pasos (ADR-0049): dibuja el QR en el navegador con
// qrcode-generator (el secreto no viaja en ninguna otra petición) y permite descargar o copiar
// los códigos de recuperación. El SVG se construye con la API del DOM, sin innerHTML.
import { t } from './i18n.js';

const SVG = 'http://www.w3.org/2000/svg';

function drawQr(box) {
  if (!box || typeof window.qrcode !== 'function') return;
  const qr = window.qrcode(0, 'M');
  qr.addData(box.dataset.uri || '');
  qr.make();
  const n = qr.getModuleCount();
  const margin = 2;
  const size = n + margin * 2;
  const svg = document.createElementNS(SVG, 'svg');
  svg.setAttribute('viewBox', `0 0 ${size} ${size}`);
  svg.setAttribute('shape-rendering', 'crispEdges');
  svg.setAttribute('aria-hidden', 'true');
  let d = '';
  for (let r = 0; r < n; r++) {
    for (let c = 0; c < n; c++) {
      if (qr.isDark(r, c)) d += `M${c + margin},${r + margin}h1v1h-1z`;
    }
  }
  const bg = document.createElementNS(SVG, 'rect');
  bg.setAttribute('width', String(size));
  bg.setAttribute('height', String(size));
  bg.setAttribute('fill', '#fff');
  const path = document.createElementNS(SVG, 'path');
  path.setAttribute('d', d);
  path.setAttribute('fill', '#000');
  svg.append(bg, path);
  box.replaceChildren(svg);
}

function codesText() {
  return Array.from(document.querySelectorAll('#mfa-codes code'), (c) => c.textContent).join('\n');
}

drawQr(document.getElementById('mfa-qr'));

const download = document.getElementById('mfa-download');
if (download) {
  download.addEventListener('click', () => {
    const blob = new Blob([codesText() + '\n'], { type: 'text/plain' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = download.dataset.name || 'codes.txt';
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });
}

const copy = document.getElementById('mfa-copy');
if (copy) {
  copy.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(codesText());
      copy.textContent = t('Copiados');
    } catch {
      copy.textContent = t('No se han podido copiar: selecciónalos a mano');
    }
  });
}
