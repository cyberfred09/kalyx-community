-- KALYX CMS - Schema v1 · 0002: Layout Engine · MySQL 8.0+ / MariaDB 10.6+ (ADR-0038)
-- Equivale a pgsql/0002_v1_layout_engine.sql.

-- ---------------------------------------------------------------------------
-- Partes reutilizables: cabeceras, pies y sidebars (ADR-0014)
-- ---------------------------------------------------------------------------
CREATE TABLE layout_parts (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    region VARCHAR(10) NOT NULL,
    structure JSON NOT NULL,
    structure_hash CHAR(64) NOT NULL,
    is_default BOOLEAN NOT NULL DEFAULT FALSE,
    updated_by BIGINT,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    -- Como mucho una cabecera y un pie por defecto (en PostgreSQL, índice único parcial):
    -- la columna vale la región solo si es la de por defecto, y los NULL no chocan en UNIQUE.
    default_region VARCHAR(10) AS (CASE WHEN is_default THEN region END) STORED,
    CONSTRAINT ck_layout_parts_region CHECK (region IN ('header', 'footer', 'sidebar')),
    -- Los sidebars no tienen "por defecto": cada página decide si lleva barras.
    CONSTRAINT ck_layout_parts_default CHECK (NOT (is_default AND region = 'sidebar')),
    CONSTRAINT uq_layout_parts_default UNIQUE (default_region),
    CONSTRAINT fk_layout_parts_updated_by FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Revisiones de la estructura de cada página (ADR-0015)
-- ---------------------------------------------------------------------------
CREATE TABLE page_revisions (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    page_id BIGINT NOT NULL,
    structure JSON NOT NULL,
    structure_hash CHAR(64) NOT NULL,
    author_id BIGINT,
    note VARCHAR(255),
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_page_revisions_page FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE CASCADE,
    CONSTRAINT fk_page_revisions_author FOREIGN KEY (author_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_page_revisions_page ON page_revisions(page_id, id DESC);

ALTER TABLE pages
    ADD COLUMN draft_revision_id BIGINT,
    ADD COLUMN published_revision_id BIGINT,
    ADD COLUMN published_at DATETIME(6),
    ADD CONSTRAINT fk_pages_draft_revision FOREIGN KEY (draft_revision_id) REFERENCES page_revisions(id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_pages_published_revision FOREIGN KEY (published_revision_id) REFERENCES page_revisions(id) ON DELETE SET NULL,
    -- Slug plano en minúsculas con guiones (docs/diseno/layout-engine.md §5).
    ADD CONSTRAINT ck_pages_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$' AND CHAR_LENGTH(slug) <= 120);

-- ---------------------------------------------------------------------------
-- Ajustes del sitio editables en tiempo de ejecución («key» es palabra reservada en MySQL)
-- ---------------------------------------------------------------------------
CREATE TABLE site_settings (
    `key` VARCHAR(100) NOT NULL PRIMARY KEY,
    value JSON NOT NULL,
    updated_by BIGINT,
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT ck_site_settings_key CHECK (`key` REGEXP '^[a-z0-9_]+(\\.[a-z0-9_]+)*$'),
    CONSTRAINT fk_site_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
