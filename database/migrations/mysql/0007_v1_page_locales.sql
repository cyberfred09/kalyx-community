-- KALYX CMS - Schema v1 · 0007: páginas por idioma (sitio multilingüe, ML-a) · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0007_v1_page_locales.sql. locale '' = idioma principal (sin prefijo).
ALTER TABLE pages
    ADD COLUMN locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD COLUMN translation_of BIGINT NULL,
    ADD CONSTRAINT ck_pages_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    ADD CONSTRAINT fk_pages_translation_of FOREIGN KEY (translation_of) REFERENCES pages(id) ON DELETE SET NULL;

ALTER TABLE pages DROP INDEX pages_slug_key;
ALTER TABLE pages ADD CONSTRAINT uq_pages_locale_slug UNIQUE (locale, slug);
ALTER TABLE pages ADD CONSTRAINT uq_pages_translation UNIQUE (translation_of, locale);
