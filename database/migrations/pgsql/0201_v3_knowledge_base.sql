-- KALYX CMS - Schema v3 · 0201: base de conocimiento (V3-b)
-- Diseño: docs/diseno/v3-agentes-ia.md (A2, A3, A10) · ADR-0056.
--
-- Todo lo que entra se guarda normalizado a Markdown (kb_documents.markdown) y se parte en
-- fragmentos por encabezados (kb_chunks). search_text es el texto ya normalizado en PHP
-- (minúsculas, sin acentos) para que la búsqueda de texto completo se comporte igual en los
-- tres motores. Índice por expresión, sin columna generada: las copias de seguridad siguen
-- siendo portables entre PostgreSQL y MySQL.
CREATE TABLE kb_collections (
    id SERIAL PRIMARY KEY,
    slug VARCHAR(60) NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9][a-z0-9-]{0,59}$'),
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    is_internal BOOLEAN NOT NULL DEFAULT FALSE,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE kb_documents (
    id SERIAL PRIMARY KEY,
    collection_id INTEGER NOT NULL REFERENCES kb_collections(id) ON DELETE CASCADE,
    title VARCHAR(200) NOT NULL,
    source_type VARCHAR(20) NOT NULL CHECK (source_type IN ('upload', 'text', 'page', 'product', 'category', 'plan', 'drive')),
    source_ref VARCHAR(190) NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    format VARCHAR(10) NOT NULL DEFAULT 'md' CHECK (format IN ('md', 'txt', 'html', 'csv', 'pdf', 'docx', 'gdoc')),
    locale VARCHAR(10) NOT NULL DEFAULT '' CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    status VARCHAR(12) NOT NULL DEFAULT 'ready' CHECK (status IN ('processing', 'ready', 'error', 'retired')),
    error VARCHAR(500) NULL,
    markdown TEXT NOT NULL DEFAULT '',
    sha256 CHAR(64) NOT NULL DEFAULT '',
    version INTEGER NOT NULL DEFAULT 1,
    chunk_count INTEGER NOT NULL DEFAULT 0,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    updated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX kb_documents_collection_idx ON kb_documents (collection_id, status);
CREATE UNIQUE INDEX kb_documents_source_idx ON kb_documents (source_ref);

CREATE TABLE kb_chunks (
    id BIGSERIAL PRIMARY KEY,
    document_id INTEGER NOT NULL REFERENCES kb_documents(id) ON DELETE CASCADE,
    collection_id INTEGER NOT NULL REFERENCES kb_collections(id) ON DELETE CASCADE,
    position INTEGER NOT NULL,
    heading_path VARCHAR(500) NOT NULL DEFAULT '',
    content TEXT NOT NULL,
    tokens INTEGER NOT NULL DEFAULT 0,
    search_text TEXT NOT NULL,
    UNIQUE (document_id, position)
);
CREATE INDEX kb_chunks_collection_idx ON kb_chunks (collection_id);
CREATE INDEX kb_chunks_search_idx ON kb_chunks USING GIN (to_tsvector('simple', search_text));
