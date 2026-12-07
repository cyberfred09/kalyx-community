-- KALYX CMS - Schema v2 · 0103: IVA opcional (petición del usuario, 2026-12-01; amplía C5)
-- Cada producto dice si su precio incluye el IVA (por defecto, sí, como hasta ahora). Si no lo
-- incluye, el IVA se suma en el carrito y en el pedido. Cada línea del pedido guarda cómo se
-- calculó: si el precio lo incluía y la cuota de IVA de la línea.
ALTER TABLE products ADD COLUMN tax_included BOOLEAN NOT NULL DEFAULT TRUE;

ALTER TABLE order_items
    ADD COLUMN tax_included BOOLEAN NOT NULL DEFAULT TRUE,
    ADD COLUMN tax_minor BIGINT NOT NULL DEFAULT 0 CHECK (tax_minor >= 0);

-- Pedidos anteriores: todos tenían el IVA incluido; se guarda la cuota de cada línea como la
-- calculaba el carrito (redondeo al céntimo más cercano).
UPDATE order_items SET tax_minor = total_minor - ROUND(total_minor * 10000.0 / (10000 + tax_rate_bp))
 WHERE tax_rate_bp > 0 AND total_minor > 0;
