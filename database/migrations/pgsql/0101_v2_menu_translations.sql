-- KALYX CMS - Schema v2 · 0101: versiones de un menú por idioma
-- Petición del usuario (2026-11-30), sobre ADR-0043 (M8): como las páginas, cada menú traducido
-- recuerda de qué menú es la versión (translation_of). El widget «Menú» pinta así la versión del
-- idioma de la página aunque la cabecera tenga elegido el menú original.
ALTER TABLE navigation_menus
    ADD COLUMN translation_of INTEGER REFERENCES navigation_menus(id) ON DELETE SET NULL,
    ADD CONSTRAINT ck_navigation_menus_translation_self CHECK (translation_of IS NULL OR translation_of <> id);

-- Como mucho una versión de cada idioma por grupo (los NULL no chocan).
ALTER TABLE navigation_menus ADD CONSTRAINT uq_navigation_menus_translation UNIQUE (translation_of, locale);

-- Menús ya creados con «Crear versión en <idioma>»: se llaman «<original> (<idioma>)». Se enlazan
-- con su original del idioma principal (la primera versión de cada idioma, si hubiera varias).
UPDATE navigation_menus m
   SET translation_of = x.orig
  FROM (SELECT MIN(v.id) AS id, o.id AS orig
          FROM navigation_menus v
          JOIN navigation_menus o ON o.locale = '' AND v.locale <> '' AND v.id <> o.id
                                 AND v.name LIKE o.name || ' (%'
         GROUP BY o.id, v.locale) x
 WHERE m.id = x.id
   AND NOT EXISTS (SELECT 1 FROM navigation_menus d WHERE d.translation_of = x.orig AND d.locale = m.locale);
