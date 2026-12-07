-- KALYX CMS - Schema v2 · 0102: SKU con cualquier carácter UTF-8 (petición del usuario, 2026-11-30)
-- Antes solo se admitían letras ASCII, números, punto, guion y guion bajo. Ahora vale cualquier
-- carácter visible, hasta 64. La aplicación (Modules\Catalog\Domain\Sku) normaliza a NFC, quita los
-- espacios de los extremos, rechaza los caracteres de control y de formato (p. ej. los que invierten
-- el texto) y comprueba la unicidad sin distinguir mayúsculas. Aquí queda lo mínimo: no vacío y sin
-- espacios en los extremos.
ALTER TABLE product_variants DROP CONSTRAINT product_variants_sku_check;
ALTER TABLE product_variants ADD CONSTRAINT ck_product_variants_sku CHECK (sku <> '' AND sku = btrim(sku));
