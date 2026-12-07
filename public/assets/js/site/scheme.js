// Widget «Claro / oscuro» (V4-b2). La elección va en <html data-scheme> y en la cookie
// kalyx_scheme, que el servidor lee para pintar la página ya en ese modo. «Sistema» la borra.
(() => {
  const boxes = document.querySelectorAll('[data-k-scheme]');
  if (!boxes.length) return;
  const root = document.documentElement;
  const KEY = 'kalyx_scheme';
  const ORDER = ['light', 'dark', 'system'];
  const current = () => (root.dataset.scheme === 'light' || root.dataset.scheme === 'dark' ? root.dataset.scheme : 'system');

  const sync = () => {
    const mode = current();
    boxes.forEach((box) => {
      box.dataset.current = mode;
      box.querySelectorAll('[data-scheme]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.scheme === mode)));
      const cycle = box.querySelector('[data-scheme-cycle]');
      if (cycle) {
        const label = box.getAttribute('data-label-' + mode) || '';
        cycle.setAttribute('aria-label', label);
        cycle.title = label;
      }
    });
  };

  const set = (mode, path) => {
    const secure = location.protocol === 'https:' ? '; Secure' : '';
    if (mode === 'system') {
      delete root.dataset.scheme;
      document.cookie = KEY + '=; Path=' + path + '; Max-Age=0; SameSite=Lax' + secure;
    } else {
      root.dataset.scheme = mode;
      document.cookie = KEY + '=' + mode + '; Path=' + path + '; Max-Age=31536000; SameSite=Lax' + secure;
    }
    sync();
  };

  boxes.forEach((box) => {
    const path = box.dataset.path || '/';
    box.addEventListener('click', (ev) => {
      const btn = ev.target.closest('button');
      if (!btn || !box.contains(btn)) return;
      if (btn.hasAttribute('data-scheme-cycle')) {
        set(ORDER[(ORDER.indexOf(current()) + 1) % ORDER.length], path);
      } else if (ORDER.includes(btn.dataset.scheme)) {
        set(btn.dataset.scheme, path);
      }
    });
    box.hidden = false;
  });
  sync();
})();
