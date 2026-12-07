-- KALYX CMS - Schema v1 · 0003: biblioteca de medios (L3) · MySQL 8.0+ / MariaDB 10.6+ (ADR-0038)
-- Equivale a pgsql/0003_v1_media.sql.

CREATE TABLE media (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL,
    mime VARCHAR(40) NOT NULL,
    width INTEGER NOT NULL,
    height INTEGER NOT NULL,
    duration_ms INTEGER,
    bytes BIGINT NOT NULL,
    sha256 CHAR(64) NOT NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    alt VARCHAR(300) NOT NULL DEFAULT '',
    title VARCHAR(200) NOT NULL DEFAULT '',
    variants JSON NOT NULL DEFAULT (JSON_ARRAY()),
    master_path VARCHAR(255) NOT NULL,
    uploaded_by BIGINT,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT media_sha256_key UNIQUE (sha256),
    CONSTRAINT ck_media_kind CHECK (kind IN ('image', 'gif', 'video')),
    CONSTRAINT ck_media_width CHECK (width > 0),
    CONSTRAINT ck_media_height CHECK (height > 0),
    CONSTRAINT ck_media_duration CHECK (duration_ms IS NULL OR duration_ms >= 0),
    CONSTRAINT ck_media_bytes CHECK (bytes >= 0),
    CONSTRAINT ck_media_sha256 CHECK (sha256 REGEXP '^[a-f0-9]{64}$'),
    CONSTRAINT ck_media_variants CHECK (JSON_TYPE(variants) = 'ARRAY'),
    CONSTRAINT fk_media_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_media_created ON media(created_at DESC, id DESC);
CREATE INDEX idx_media_kind ON media(kind);

-- Índice de usos (ADR-0027). En MySQL un UNIQUE admite varios NULL: equivale a los índices
-- únicos parciales de PostgreSQL.
CREATE TABLE media_usages (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    media_id BIGINT NOT NULL,
    page_revision_id BIGINT,
    layout_part_id INTEGER,
    CONSTRAINT uq_media_usages_revision UNIQUE (media_id, page_revision_id),
    CONSTRAINT uq_media_usages_part UNIQUE (media_id, layout_part_id),
    CONSTRAINT fk_media_usages_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE,
    CONSTRAINT fk_media_usages_revision FOREIGN KEY (page_revision_id) REFERENCES page_revisions(id) ON DELETE CASCADE,
    CONSTRAINT fk_media_usages_part FOREIGN KEY (layout_part_id) REFERENCES layout_parts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_media_usages_revision ON media_usages(page_revision_id);
CREATE INDEX idx_media_usages_part ON media_usages(layout_part_id);

-- «Exactamente un propietario»: MySQL no admite CHECK sobre columnas con acciones de clave
-- foránea, así que va en triggers (opcionales, como los de auditoría; la aplicación siempre
-- pone uno solo).
DELIMITER $$
-- kalyx:optional
CREATE TRIGGER trg_media_usages_owner_ins BEFORE INSERT ON media_usages FOR EACH ROW
BEGIN
    IF (NEW.page_revision_id IS NULL) = (NEW.layout_part_id IS NULL) THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'ck_media_usages_owner';
    END IF;
END$$
-- kalyx:optional
CREATE TRIGGER trg_media_usages_owner_upd BEFORE UPDATE ON media_usages FOR EACH ROW
BEGIN
    IF (NEW.page_revision_id IS NULL) = (NEW.layout_part_id IS NULL) THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'ck_media_usages_owner';
    END IF;
END$$
DELIMITER ;

-- Subidas por trozos en curso (vídeo, ADR-0026). Caducan a las 24 h.
CREATE TABLE media_uploads (
    token_hash CHAR(64) NOT NULL PRIMARY KEY,
    user_id BIGINT NOT NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    bytes_expected BIGINT NOT NULL,
    bytes_received BIGINT NOT NULL DEFAULT 0,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    CONSTRAINT ck_media_uploads_token CHECK (token_hash REGEXP '^[a-f0-9]{64}$'),
    CONSTRAINT ck_media_uploads_expected CHECK (bytes_expected > 0),
    CONSTRAINT ck_media_uploads_received CHECK (bytes_received >= 0),
    CONSTRAINT fk_media_uploads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_media_uploads_expires ON media_uploads(expires_at);
