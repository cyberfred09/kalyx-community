-- KALYX CMS - Schema v2 · 0103: IVA opcional · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0103_v2_tax_options.sql.
ALTER TABLE products ADD COLUMN tax_included BOOLEAN NOT NULL DEFAULT TRUE;

ALTER TABLE order_items
    ADD COLUMN tax_included BOOLEAN NOT NULL DEFAULT TRUE,
    ADD COLUMN tax_minor BIGINT NOT NULL DEFAULT 0,
    ADD CONSTRAINT ck_order_items_tax_minor CHECK (tax_minor >= 0);

-- Pedidos anteriores: todos tenían el IVA incluido; se guarda la cuota de cada línea como la
-- calculaba el carrito (redondeo al céntimo más cercano).
UPDATE order_items SET tax_minor = total_minor - ROUND(total_minor * 10000.0 / (10000 + tax_rate_bp))
 WHERE tax_rate_bp > 0 AND total_minor > 0;
