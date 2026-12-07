-- KALYX CMS - Schema v1 · 0005: menús (L4) · MySQL 8.0+ / MariaDB 10.6+ (ADR-0038)
-- Equivale a pgsql/0005_v1_menus.sql.

DROP TABLE navigation_items;

ALTER TABLE navigation_menus
    DROP COLUMN slug,
    ADD COLUMN items JSON NOT NULL DEFAULT (JSON_ARRAY()),
    ADD COLUMN updated_by BIGINT,
    ADD COLUMN created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    ADD COLUMN updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    ADD CONSTRAINT navigation_menus_name_key UNIQUE (name),
    ADD CONSTRAINT ck_navigation_menus_items CHECK (JSON_TYPE(items) = 'ARRAY'),
    ADD CONSTRAINT fk_navigation_menus_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL;
