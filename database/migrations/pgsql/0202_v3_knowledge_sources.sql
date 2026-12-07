-- KALYX CMS - Schema v3 · 0202: documentos en medios, originales, fuentes automáticas y
-- embeddings (V3-b2). Diseño: docs/diseno/v3-agentes-ia.md (plan de V3-b2) · ADR-0056.

-- 1. Documentos en la biblioteca de medios: sin dimensiones (solo ellos).
ALTER TABLE media DROP CONSTRAINT media_kind_check;
ALTER TABLE media ADD CONSTRAINT media_kind_check CHECK (kind IN ('image', 'gif', 'video', 'document'));
ALTER TABLE media DROP CONSTRAINT media_width_check;
ALTER TABLE media DROP CONSTRAINT media_height_check;
ALTER TABLE media ALTER COLUMN width DROP NOT NULL;
ALTER TABLE media ALTER COLUMN height DROP NOT NULL;
ALTER TABLE media ALTER COLUMN mime TYPE VARCHAR(100);
ALTER TABLE media ADD CONSTRAINT media_dimensions_check CHECK (
    (kind = 'document' AND width IS NULL AND height IS NULL) OR (kind <> 'document' AND width > 0 AND height > 0));

-- 2. Original de un documento de conocimiento: en medios (público) o en storage (privado).
ALTER TABLE kb_documents ADD COLUMN media_id BIGINT REFERENCES media(id) ON DELETE SET NULL;
ALTER TABLE kb_documents ADD COLUMN original_path VARCHAR(80) CHECK (original_path IS NULL OR original_path ~ '^[a-f0-9-]{36}$');
ALTER TABLE kb_documents ADD COLUMN original_mime VARCHAR(100);
ALTER TABLE kb_documents ADD COLUMN original_bytes BIGINT CHECK (original_bytes IS NULL OR original_bytes >= 0);
CREATE INDEX kb_documents_media_idx ON kb_documents (media_id);

-- Ruta pública de una fuente automática (página, ficha de producto), relativa al sitio.
ALTER TABLE kb_documents ADD COLUMN source_url VARCHAR(500);

-- 3. Colecciones del sistema que se llenan solas (páginas, catálogo).
ALTER TABLE kb_collections ADD COLUMN source VARCHAR(20) UNIQUE CHECK (source IS NULL OR source IN ('pages', 'catalog'));

-- 4. Embeddings (opcionales): vector normalizado en texto «[…]» (portable en las copias). Con
-- pgvector, índice HNSW sobre la expresión; sin él, la búsqueda por vector se hace en PHP.
CREATE TABLE kb_embeddings (
    chunk_id BIGINT PRIMARY KEY REFERENCES kb_chunks(id) ON DELETE CASCADE,
    collection_id INTEGER NOT NULL REFERENCES kb_collections(id) ON DELETE CASCADE,
    model VARCHAR(100) NOT NULL,
    content_sha CHAR(64) NOT NULL CHECK (content_sha ~ '^[a-f0-9]{64}$'),
    vec TEXT NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX kb_embeddings_collection_idx ON kb_embeddings (collection_id, model);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'vector') THEN
        EXECUTE 'CREATE INDEX kb_embeddings_hnsw_idx ON kb_embeddings USING hnsw ((vec::vector(1024)) vector_cosine_ops)';
    END IF;
END
$$;
