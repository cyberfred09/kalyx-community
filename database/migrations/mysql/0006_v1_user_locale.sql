-- KALYX CMS - Schema v1 · 0006: idioma del panel por usuario (i18n, T5) · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0006_v1_user_locale.sql. NULL = el idioma del sitio.
ALTER TABLE users
    ADD COLUMN locale VARCHAR(10),
    ADD CONSTRAINT ck_users_locale CHECK (locale IS NULL OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$');
