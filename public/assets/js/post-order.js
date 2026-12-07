// KALYX · Orden de las fijadas (v5, V5-b): arrastrar las filas cambia su orden y renumera las
// posiciones: las mismas que había (ordenadas) se reparten en el orden nuevo, así se respetan los
// huecos (fijadas en 3 y 7 siguen en 3 y 7). Sin JavaScript se escriben a mano. Solo la API del DOM.

const body = document.querySelector('[data-k-order]');
if (body) {
  let dragged = null;
  const inputs = () => [...body.querySelectorAll('[data-k-order-row] input[type="number"]')];
  const renumber = () => {
    const used = inputs().map((i) => Number(i.value)).filter((n) => n > 0).sort((a, b) => a - b);
    let next = 0;
    inputs().forEach((input) => {
      if (input.value === '') return; // la que se suelta sigue suelta
      const n = used.shift() ?? next + 1;
      next = Math.max(next + 1, n);
      input.value = String(next);
    });
  };
  body.querySelectorAll('[data-k-order-row]').forEach((row) => {
    row.querySelector('.drag-handle')?.removeAttribute('hidden');
    row.addEventListener('dragstart', (e) => {
      dragged = row;
      row.classList.add('is-dragging');
      e.dataTransfer.effectAllowed = 'move';
    });
    row.addEventListener('dragend', () => {
      row.classList.remove('is-dragging');
      dragged = null;
      renumber();
    });
    row.addEventListener('dragover', (e) => {
      if (!dragged || dragged === row) return;
      e.preventDefault();
      const box = row.getBoundingClientRect();
      body.insertBefore(dragged, e.clientY < box.top + box.height / 2 ? row : row.nextSibling);
    });
  });
}
