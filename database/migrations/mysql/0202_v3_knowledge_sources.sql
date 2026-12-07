-- KALYX CMS - Schema v3 · 0202: documentos en medios, originales, fuentes automáticas y
-- embeddings (V3-b2) · MySQL 8.0+ / MariaDB 10.6+. Equivale a pgsql/0202_v3_knowledge_sources.sql;
-- sin índice vectorial: la búsqueda por vector se hace en PHP.
ALTER TABLE media DROP CONSTRAINT ck_media_kind;
ALTER TABLE media DROP CONSTRAINT ck_media_width;
ALTER TABLE media DROP CONSTRAINT ck_media_height;
ALTER TABLE media MODIFY width INTEGER NULL, MODIFY height INTEGER NULL, MODIFY mime VARCHAR(100) NOT NULL;
ALTER TABLE media ADD CONSTRAINT ck_media_kind CHECK (kind IN ('image', 'gif', 'video', 'document'));
ALTER TABLE media ADD CONSTRAINT ck_media_dimensions CHECK (
    (kind = 'document' AND width IS NULL AND height IS NULL) OR (kind <> 'document' AND width > 0 AND height > 0));

ALTER TABLE kb_documents ADD COLUMN media_id BIGINT NULL, ADD COLUMN original_path VARCHAR(80) NULL,
    ADD COLUMN original_mime VARCHAR(100) NULL, ADD COLUMN original_bytes BIGINT NULL, ADD COLUMN source_url VARCHAR(500) NULL;
ALTER TABLE kb_documents ADD CONSTRAINT fk_kb_documents_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE SET NULL;
ALTER TABLE kb_documents ADD CONSTRAINT ck_kb_documents_original_path CHECK (original_path IS NULL OR original_path REGEXP '^[a-f0-9-]{36}$');
ALTER TABLE kb_documents ADD CONSTRAINT ck_kb_documents_original_bytes CHECK (original_bytes IS NULL OR original_bytes >= 0);

ALTER TABLE kb_collections ADD COLUMN source VARCHAR(20) NULL;
ALTER TABLE kb_collections ADD CONSTRAINT kb_collections_source_key UNIQUE (source);
ALTER TABLE kb_collections ADD CONSTRAINT ck_kb_collections_source CHECK (source IS NULL OR source IN ('pages', 'catalog'));

CREATE TABLE kb_embeddings (
    chunk_id BIGINT PRIMARY KEY,
    collection_id INT NOT NULL,
    model VARCHAR(100) NOT NULL,
    content_sha CHAR(64) NOT NULL,
    vec MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_kb_embeddings_sha CHECK (content_sha REGEXP '^[a-f0-9]{64}$'),
    CONSTRAINT fk_kb_embeddings_chunk FOREIGN KEY (chunk_id) REFERENCES kb_chunks(id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_embeddings_collection FOREIGN KEY (collection_id) REFERENCES kb_collections(id) ON DELETE CASCADE,
    INDEX kb_embeddings_collection_idx (collection_id, model)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
