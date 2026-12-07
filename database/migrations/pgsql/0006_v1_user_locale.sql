-- KALYX CMS - Schema v1 · 0006: idioma del panel por usuario (i18n, T5)
-- Diseño: docs/diseno/internacionalizacion.md. NULL = el idioma del sitio.
ALTER TABLE users
    ADD COLUMN locale VARCHAR(10) CHECK (locale IS NULL OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$');
