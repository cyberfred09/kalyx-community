-- KALYX CMS - Schema v1 · 0005: menús (L4)
-- Diseño: docs/diseno/menus.md (N1). El árbol de cada menú se guarda entero en items (JSONB),
-- validado por MenuTree; navigation_items (de 0001, nunca usada y vacía) desaparece.

DROP TABLE navigation_items;

ALTER TABLE navigation_menus
    DROP COLUMN slug,
    ADD COLUMN items JSONB NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(items) = 'array'),
    ADD COLUMN updated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    ADD CONSTRAINT navigation_menus_name_key UNIQUE (name);

CREATE TRIGGER trg_navigation_menus_updated_at BEFORE UPDATE ON navigation_menus
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();
