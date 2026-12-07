-- KALYX CMS - Schema v1 · 0003: biblioteca de medios (L3)
-- Diseño: docs/diseno/medios-widgets.md · ADR-0025, ADR-0026, ADR-0027

-- ---------------------------------------------------------------------------
-- Medios: imágenes, GIF y vídeos ya procesados (nunca el archivo subido tal cual)
-- ---------------------------------------------------------------------------
CREATE TABLE media (
    id BIGSERIAL PRIMARY KEY,
    kind VARCHAR(10) NOT NULL CHECK (kind IN ('image', 'gif', 'video')),
    mime VARCHAR(40) NOT NULL,
    width INTEGER NOT NULL CHECK (width > 0),
    height INTEGER NOT NULL CHECK (height > 0),
    duration_ms INTEGER CHECK (duration_ms IS NULL OR duration_ms >= 0),
    bytes BIGINT NOT NULL CHECK (bytes >= 0),
    -- sha256 del archivo subido: la misma subida se reutiliza en vez de duplicarse.
    sha256 CHAR(64) NOT NULL UNIQUE CHECK (sha256 ~ '^[a-f0-9]{64}$'),
    -- Solo para mostrarlo en el panel (saneado); nunca se usa para rutas.
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    alt VARCHAR(300) NOT NULL DEFAULT '',
    title VARCHAR(200) NOT NULL DEFAULT '',
    -- Derivados públicos: [{"w": 640, "h": 360, "path": "2026/11/…-640.webp", "bytes": 12345}]
    variants JSONB NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(variants) = 'array'),
    -- Maestro re-codificado en storage/media (para regenerar derivados), relativo a esa carpeta.
    master_path VARCHAR(255) NOT NULL,
    uploaded_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_media_created ON media(created_at DESC, id DESC);
CREATE INDEX idx_media_kind ON media(kind);

CREATE TRIGGER trg_media_updated_at BEFORE UPDATE ON media
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- ---------------------------------------------------------------------------
-- Índice de usos (ADR-0027): qué revisiones de página y qué partes usan cada medio.
-- Las revisiones son inmutables; las partes se recalculan al guardarlas. Al purgar
-- revisiones o borrar páginas y partes, los usos desaparecen en cascada.
-- ---------------------------------------------------------------------------
CREATE TABLE media_usages (
    id BIGSERIAL PRIMARY KEY,
    media_id BIGINT NOT NULL REFERENCES media(id) ON DELETE CASCADE,
    page_revision_id BIGINT REFERENCES page_revisions(id) ON DELETE CASCADE,
    layout_part_id INTEGER REFERENCES layout_parts(id) ON DELETE CASCADE,
    CONSTRAINT ck_media_usages_owner CHECK ((page_revision_id IS NULL) <> (layout_part_id IS NULL))
);

CREATE UNIQUE INDEX uq_media_usages_revision ON media_usages(media_id, page_revision_id) WHERE page_revision_id IS NOT NULL;
CREATE UNIQUE INDEX uq_media_usages_part ON media_usages(media_id, layout_part_id) WHERE layout_part_id IS NOT NULL;
CREATE INDEX idx_media_usages_revision ON media_usages(page_revision_id);
CREATE INDEX idx_media_usages_part ON media_usages(layout_part_id);

-- ---------------------------------------------------------------------------
-- Subidas por trozos en curso (vídeo, ADR-0026). Caducan a las 24 h.
-- ---------------------------------------------------------------------------
CREATE TABLE media_uploads (
    -- sha256 del token que recibe el cliente (el token en claro no se guarda).
    token_hash CHAR(64) PRIMARY KEY CHECK (token_hash ~ '^[a-f0-9]{64}$'),
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    bytes_expected BIGINT NOT NULL CHECK (bytes_expected > 0),
    bytes_received BIGINT NOT NULL DEFAULT 0 CHECK (bytes_received >= 0),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL
);

CREATE INDEX idx_media_uploads_expires ON media_uploads(expires_at);
