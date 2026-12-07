-- KALYX CMS - Schema v1 · 0008: cabecera, pie y menús por idioma (sitio multilingüe, ML-b) · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0008_v1_layout_locales.sql. locale '' = idioma principal.
ALTER TABLE layout_parts
    DROP INDEX uq_layout_parts_default,
    DROP COLUMN default_region;

-- Una parte por defecto por región e idioma: la columna generada vale «región:idioma» solo en la
-- de por defecto (en PostgreSQL, índice único parcial); los NULL no chocan en UNIQUE.
ALTER TABLE layout_parts
    ADD COLUMN locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD COLUMN default_region VARCHAR(24) AS (CASE WHEN is_default THEN CONCAT(region, ':', locale) END) STORED,
    ADD CONSTRAINT ck_layout_parts_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    ADD CONSTRAINT uq_layout_parts_default UNIQUE (default_region);

ALTER TABLE navigation_menus
    ADD COLUMN locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD CONSTRAINT ck_navigation_menus_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$');
