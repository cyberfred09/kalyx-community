-- KALYX CMS - Schema v1 · 0002: Layout Engine
-- Diseño: docs/diseno/layout-engine.md · ADR-0013, ADR-0014, ADR-0015

-- ---------------------------------------------------------------------------
-- Partes reutilizables: cabeceras, pies y sidebars (ADR-0014)
-- ---------------------------------------------------------------------------
CREATE TABLE layout_parts (
    id SERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    region VARCHAR(10) NOT NULL CHECK (region IN ('header', 'footer', 'sidebar')),
    structure JSONB NOT NULL,
    structure_hash CHAR(64) NOT NULL,
    is_default BOOLEAN NOT NULL DEFAULT FALSE,
    updated_by BIGINT REFERENCES users(id),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    -- Los sidebars no tienen "por defecto": cada página decide si lleva barras.
    CONSTRAINT ck_layout_parts_default CHECK (NOT (is_default AND region = 'sidebar'))
);

-- Como mucho una cabecera y un pie por defecto.
CREATE UNIQUE INDEX uq_layout_parts_default ON layout_parts(region) WHERE is_default;

CREATE TRIGGER trg_layout_parts_updated_at BEFORE UPDATE ON layout_parts
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- ---------------------------------------------------------------------------
-- Revisiones de la estructura de cada página (ADR-0015)
-- ---------------------------------------------------------------------------
CREATE TABLE page_revisions (
    id BIGSERIAL PRIMARY KEY,
    page_id BIGINT NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    structure JSONB NOT NULL,
    structure_hash CHAR(64) NOT NULL,
    author_id BIGINT REFERENCES users(id),
    note VARCHAR(255),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_page_revisions_page ON page_revisions(page_id, id DESC);

ALTER TABLE pages
    ADD COLUMN draft_revision_id BIGINT REFERENCES page_revisions(id) ON DELETE SET NULL,
    ADD COLUMN published_revision_id BIGINT REFERENCES page_revisions(id) ON DELETE SET NULL,
    ADD COLUMN published_at TIMESTAMP WITH TIME ZONE,
    -- Slug plano en minúsculas con guiones (docs/diseno/layout-engine.md §5).
    ADD CONSTRAINT ck_pages_slug CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$' AND char_length(slug) <= 120);

-- ---------------------------------------------------------------------------
-- Ajustes del sitio editables en tiempo de ejecución
-- ---------------------------------------------------------------------------
CREATE TABLE site_settings (
    key VARCHAR(100) PRIMARY KEY CHECK (key ~ '^[a-z0-9_]+(\.[a-z0-9_]+)*$'),
    value JSONB NOT NULL,
    updated_by BIGINT REFERENCES users(id),
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE TRIGGER trg_site_settings_updated_at BEFORE UPDATE ON site_settings
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();
