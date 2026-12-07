// Pestañas (V4-c1). Sin JavaScript se ven todas las secciones con su título; aquí se monta la
// lista de pestañas accesible (WAI-ARIA: tablist/tab/tabpanel, flechas, Inicio y Fin).
(() => {
  document.querySelectorAll('[data-k-tabs]').forEach((box, n) => {
    const panels = Array.from(box.querySelectorAll(':scope > .k-tab-panel'));
    if (!panels.length) return;
    const list = document.createElement('div');
    list.className = 'k-tab-list';
    list.setAttribute('role', 'tablist');
    const tabs = panels.map((panel, i) => {
      const tab = document.createElement('button');
      tab.type = 'button';
      tab.className = 'k-tab';
      tab.id = (box.dataset.kTabs || 'k-tabs-' + n) + '-t' + i;
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', panel.id);
      tab.textContent = panel.dataset.kTabTitle || String(i + 1);
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', tab.id);
      panel.tabIndex = 0;
      list.append(tab);
      return tab;
    });
    const select = (i, focus) => {
      tabs.forEach((t, j) => {
        const on = i === j;
        t.setAttribute('aria-selected', String(on));
        t.tabIndex = on ? 0 : -1;
        panels[j].hidden = !on;
      });
      if (focus) tabs[i].focus();
    };
    list.addEventListener('click', (e) => {
      const i = tabs.indexOf(e.target.closest('[role=tab]'));
      if (i >= 0) select(i, false);
    });
    list.addEventListener('keydown', (e) => {
      const i = tabs.indexOf(document.activeElement);
      if (i < 0) return;
      const to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (to === undefined) return;
      e.preventDefault();
      select((to + tabs.length) % tabs.length, true);
    });
    box.prepend(list);
    box.classList.add('is-ready');
    select(0, false);
  });
})();
