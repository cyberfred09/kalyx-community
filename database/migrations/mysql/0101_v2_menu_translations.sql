-- KALYX CMS - Schema v2 · 0101: versiones de un menú por idioma · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0101_v2_menu_translations.sql. Sin CHECK translation_of <> id: MySQL no admite
-- CHECK sobre una columna con ON DELETE SET NULL (lo comprueba la aplicación).
ALTER TABLE navigation_menus
    ADD COLUMN translation_of INT NULL,
    ADD CONSTRAINT fk_navigation_menus_translation_of FOREIGN KEY (translation_of) REFERENCES navigation_menus(id) ON DELETE SET NULL;

ALTER TABLE navigation_menus ADD CONSTRAINT uq_navigation_menus_translation UNIQUE (translation_of, locale);

-- Menús ya creados con «Crear versión en <idioma>» («<original> (<idioma>)»). La tabla derivada
-- se materializa: MySQL no deja leer en una subconsulta la tabla que se actualiza.
UPDATE navigation_menus m
  JOIN (SELECT * FROM (
          SELECT MIN(v.id) AS id, o.id AS orig
            FROM navigation_menus v
            JOIN navigation_menus o ON o.locale = '' AND v.locale <> '' AND v.id <> o.id
                                   AND v.name LIKE CONCAT(o.name, ' (%')
           GROUP BY o.id, v.locale) t) x ON x.id = m.id
   SET m.translation_of = x.orig;
