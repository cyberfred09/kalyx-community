// «Nueva parte» (V4-b2): solo se ve el selector de diseño de partida del tipo elegido
// (cabecera o pie); las barras laterales empiezan vacías.
(() => {
  const region = document.querySelector('[data-part-region]');
  if (!region) return;
  const sync = () => {
    document.querySelectorAll('[data-part-variant]').forEach((box) => {
      box.hidden = box.dataset.partVariant !== region.value;
    });
  };
  region.addEventListener('change', sync);
  sync();
})();
