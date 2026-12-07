-- KALYX CMS - Schema v1 · 0007: páginas por idioma (sitio multilingüe, ML-a)
-- Diseño: docs/diseno/sitio-multilingue.md (M1, M3, M12) · ADR-0043.
--
-- locale: '' = idioma principal del sitio (sin prefijo en la URL); si no, el código del idioma
--         (en, pt-BR), que es también su prefijo (/en/…). Las páginas existentes quedan en el
--         principal: un sitio de un solo idioma no cambia.
-- translation_of: página original del grupo de traducciones (NULL en la original).
ALTER TABLE pages
    ADD COLUMN locale VARCHAR(10) NOT NULL DEFAULT '',
    ADD COLUMN translation_of BIGINT REFERENCES pages(id) ON DELETE SET NULL,
    ADD CONSTRAINT ck_pages_locale CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    ADD CONSTRAINT ck_pages_translation_self CHECK (translation_of IS NULL OR translation_of <> id);

-- El slug es único por idioma (/about y /en/about pueden convivir).
ALTER TABLE pages DROP CONSTRAINT pages_slug_key;
ALTER TABLE pages ADD CONSTRAINT uq_pages_locale_slug UNIQUE (locale, slug);

-- Como mucho una traducción de cada idioma por grupo (los NULL no chocan).
ALTER TABLE pages ADD CONSTRAINT uq_pages_translation UNIQUE (translation_of, locale);
