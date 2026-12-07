-- KALYX CMS - Schema v1 · 0008: cabecera, pie y menús por idioma (sitio multilingüe, ML-b)
-- Diseño: docs/diseno/sitio-multilingue.md (M7, M8) · ADR-0043.
--
-- locale: '' = idioma principal; si no, el código del idioma (como pages.locale). Las partes y
-- los menús existentes quedan en el principal.
ALTER TABLE layout_parts
    ADD COLUMN locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD CONSTRAINT ck_layout_parts_locale CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$');

-- Como mucho una cabecera y un pie por defecto por idioma.
DROP INDEX uq_layout_parts_default;
CREATE UNIQUE INDEX uq_layout_parts_default ON layout_parts(region, locale) WHERE is_default;

ALTER TABLE navigation_menus
    ADD COLUMN locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD CONSTRAINT ck_navigation_menus_locale CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$');
