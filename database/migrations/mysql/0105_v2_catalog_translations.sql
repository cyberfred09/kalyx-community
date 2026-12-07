-- KALYX CMS - Schema v2 · 0105: catálogo por idioma (v2.1, V21-b, R4 y R9) · MySQL 8.0+ / MariaDB 10.6+
-- Procedencia de cada texto: el original que escribe el equipo (source), una traducción
-- automática (auto) o una corregida a mano (reviewed). source_hash: en el original, la huella de
-- sus textos; en una automática, la del original del que salió (NULL o distinta = pendiente).
ALTER TABLE product_translations ADD COLUMN origin VARCHAR(10) NOT NULL DEFAULT 'source',
    ADD COLUMN source_hash CHAR(64) NULL,
    ADD CONSTRAINT ck_product_translations_origin CHECK (origin IN ('source', 'auto', 'reviewed'));
ALTER TABLE category_translations ADD COLUMN origin VARCHAR(10) NOT NULL DEFAULT 'source',
    ADD COLUMN source_hash CHAR(64) NULL,
    ADD CONSTRAINT ck_category_translations_origin CHECK (origin IN ('source', 'auto', 'reviewed'));

-- Nombre de cada variante por idioma (siguen la procedencia del texto del producto en ese idioma).
CREATE TABLE product_variant_translations (
    variant_id BIGINT NOT NULL,
    locale VARCHAR(10) NOT NULL,
    name VARCHAR(120) NOT NULL DEFAULT '',
    PRIMARY KEY (variant_id, locale),
    CONSTRAINT ck_product_variant_translations_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT fk_product_variant_translations_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Textos de los planes en los demás idiomas (el original sigue en membership_plans).
CREATE TABLE membership_plan_translations (
    plan_id INT NOT NULL,
    locale VARCHAR(10) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description TEXT NOT NULL DEFAULT (''),
    origin VARCHAR(10) NOT NULL DEFAULT 'auto',
    source_hash CHAR(64) NULL,
    PRIMARY KEY (plan_id, locale),
    CONSTRAINT ck_membership_plan_translations_origin CHECK (origin IN ('auto', 'reviewed')),
    CONSTRAINT ck_membership_plan_translations_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT fk_membership_plan_translations_plan FOREIGN KEY (plan_id) REFERENCES membership_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Idioma del original de cada plan ('' = principal del sitio).
ALTER TABLE membership_plans ADD COLUMN source_locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD CONSTRAINT ck_membership_plans_source_locale CHECK (source_locale = '' OR source_locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$');
