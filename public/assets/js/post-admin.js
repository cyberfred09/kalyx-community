// KALYX · Entradas y noticias (v5): elegir la imagen de portada de la biblioteca (/admin/media/list)
// en un <dialog>. Sin JavaScript queda el campo con el número de la imagen. Solo la API del DOM.

const box = document.querySelector('[data-cover]');
const input = box?.querySelector('[data-cover-plain] input');
const plain = box?.querySelector('[data-cover-plain]');
const preview = box?.querySelector('[data-cover-preview]');
const openBtn = box?.querySelector('[data-cover-open]');
const clearBtn = box?.querySelector('[data-cover-clear]');
const dialog = box?.querySelector('[data-cover-dialog]');
const grid = dialog?.querySelector('[data-cover-grid]');
const more = dialog?.querySelector('[data-cover-more]');

if (box && input && preview && openBtn && clearBtn && dialog && grid && typeof dialog.showModal === 'function' && !input.disabled) {
  plain.hidden = true;
  openBtn.hidden = false;
  const refresh = () => { clearBtn.hidden = input.value === ''; };
  const choose = (item) => {
    input.value = String(item.id);
    preview.replaceChildren();
    if (item.thumb) {
      const img = document.createElement('img');
      img.src = item.thumb;
      img.alt = item.alt || '';
      img.width = 96;
      img.height = 96;
      preview.appendChild(img);
    }
    refresh();
    dialog.close();
  };
  let page = 1;
  let pages = 1;
  const load = async () => {
    const res = await fetch(`${dialog.dataset.source}?kind=image&page=${page}`, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    if (!res.ok) return;
    const data = await res.json();
    pages = data.pages || 1;
    (data.items || []).forEach((item) => {
      if (!item.thumb) return;
      const li = document.createElement('li');
      const b = document.createElement('button');
      b.type = 'button';
      b.title = item.name || '';
      const img = document.createElement('img');
      img.src = item.thumb;
      img.alt = item.alt || item.name || '';
      img.loading = 'lazy';
      b.appendChild(img);
      b.addEventListener('click', () => choose(item));
      li.appendChild(b);
      grid.appendChild(li);
    });
    more.hidden = page >= pages;
  };
  openBtn.addEventListener('click', () => {
    dialog.showModal();
    if (!grid.children.length) load();
  });
  clearBtn.addEventListener('click', () => { input.value = ''; preview.replaceChildren(); refresh(); });
  more?.addEventListener('click', () => { page += 1; load(); });
  dialog.querySelector('[data-cover-close]')?.addEventListener('click', () => dialog.close());
  refresh();
}
