// Contador animado (V4-c1): cuenta desde 0 hasta la cifra al entrar en pantalla, una vez.
// El servidor ya pinta la cifra final: sin IntersectionObserver o con «menos movimiento», se queda así.
(() => {
  const boxes = document.querySelectorAll('[data-k-counter]');
  if (!boxes.length || !('IntersectionObserver' in window) || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const lang = document.documentElement.lang || undefined;
  const run = (box) => {
    const dur = Math.max(300, Number(box.dataset.kDur) || 1800);
    box.querySelectorAll('[data-k-count]').forEach((el) => {
      const target = Number(el.dataset.kCount) || 0;
      const dec = Number(el.dataset.kDec) || 0;
      const fmt = new Intl.NumberFormat(lang, { minimumFractionDigits: dec, maximumFractionDigits: dec });
      const final = el.textContent;
      const start = performance.now();
      const step = (now) => {
        const p = Math.min(1, (now - start) / dur);
        const eased = 1 - Math.pow(1 - p, 3);
        el.textContent = p < 1 ? fmt.format(target * eased) : final;
        if (p < 1) requestAnimationFrame(step);
      };
      el.textContent = fmt.format(0);
      requestAnimationFrame(step);
    });
  };
  const io = new IntersectionObserver((entries) => {
    entries.forEach((e) => {
      if (e.isIntersecting) { run(e.target); io.unobserve(e.target); }
    });
  }, { threshold: 0.3 });
  boxes.forEach((b) => io.observe(b));
})();
