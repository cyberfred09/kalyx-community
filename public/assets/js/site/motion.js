// Animación al aparecer (V4-c1). Los nodos con data-k-motion entran al llegar a la pantalla
// (IntersectionObserver), una sola vez. En los Spaces con data-k-stagger entran sus hijos uno
// tras otro (--k-i). Si el visitante pide menos movimiento, page.php no activa nada.
(() => {
  window.kMotion = true;
  const root = document.documentElement;
  const nodes = document.querySelectorAll('[data-k-motion]');
  if (!root.classList.contains('k-motion-on') || !nodes.length) return;
  nodes.forEach((el) => {
    if (el.hasAttribute('data-k-stagger')) {
      Array.from(el.children).forEach((child, i) => child.style.setProperty('--k-i', String(i)));
    }
  });
  if (!('IntersectionObserver' in window)) {
    nodes.forEach((el) => el.classList.add('is-in'));
    return;
  }
  const io = new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      if (entry.isIntersecting) {
        entry.target.classList.add('is-in');
        io.unobserve(entry.target);
      }
    });
  }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
  nodes.forEach((el) => io.observe(el));
})();
