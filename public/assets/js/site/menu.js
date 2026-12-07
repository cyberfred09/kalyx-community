// KALYX · Menú (L4b, ADR-0029): mejora progresiva. Sin este archivo los submenús y el botón
// «Menú» funcionan igual (<details>); aquí solo se añade:
//  - Esc cierra el desplegable abierto y devuelve el foco a su botón;
//  - pulsar fuera cierra los desplegables;
//  - abrir uno cierra sus hermanos;
//  - en escritorio con ratón, el menú horizontal se abre al pasar por encima.
(() => {
  const menus = document.querySelectorAll('nav.k-menu');
  if (!menus.length) return;
  const openIn = (root) => root.querySelectorAll('details[open]');
  const close = (d) => { d.open = false; };

  menus.forEach((nav) => {
    nav.addEventListener('toggle', (e) => {
      const d = e.target;
      if (!(d instanceof HTMLDetailsElement) || !d.open) return;
      // Cierra los hermanos del mismo nivel.
      d.closest('ul')?.querySelectorAll(':scope > li > details[open]').forEach((o) => o !== d && close(o));
    }, true);

    nav.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      const d = e.target.closest('details[open]');
      if (!d) return;
      close(d);
      d.querySelector(':scope > summary')?.focus();
      e.stopPropagation();
    });

    // Al pasar el ratón (solo dispositivos que lo tienen y menú horizontal desplegable).
    if (nav.matches('.k-menu-h.k-menu-dropdown') && matchMedia('(hover: hover) and (pointer: fine)').matches) {
      nav.querySelectorAll(':scope > .k-menu-list > .has-children').forEach((li) => {
        const d = li.querySelector(':scope > details');
        let timer;
        let hoveredAt = 0;
        li.addEventListener('pointerenter', () => { clearTimeout(timer); if (!d.open) { d.open = true; hoveredAt = Date.now(); } });
        li.addEventListener('pointerleave', () => { timer = setTimeout(() => close(d), 250); });
        // Quien pasa el ratón y hace clic enseguida quiere abrirlo, no cerrar lo que acaba de abrirse.
        d.querySelector(':scope > summary')?.addEventListener('click', (e) => {
          if (d.open && Date.now() - hoveredAt < 700) e.preventDefault();
        });
      });
    }
  });

  document.addEventListener('click', (e) => {
    menus.forEach((nav) => {
      if (!nav.contains(e.target)) openIn(nav).forEach(close);
    });
  });
  // El foco sale del menú con el tabulador: se cierran sus desplegables.
  document.addEventListener('focusin', (e) => {
    menus.forEach((nav) => {
      if (!nav.contains(e.target)) openIn(nav).forEach(close);
    });
  });
})();
