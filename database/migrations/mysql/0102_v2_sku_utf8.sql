-- KALYX CMS - Schema v2 · 0102: SKU con cualquier carácter UTF-8 · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0102_v2_sku_utf8.sql.
ALTER TABLE product_variants DROP CONSTRAINT ck_product_variants_sku;
ALTER TABLE product_variants ADD CONSTRAINT ck_product_variants_sku CHECK (sku <> '' AND sku = TRIM(sku));
