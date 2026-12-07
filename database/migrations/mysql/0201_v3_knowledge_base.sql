-- KALYX CMS - Schema v3 · 0201: base de conocimiento (V3-b) · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0201_v3_knowledge_base.sql (ADR-0056). Búsqueda con un índice FULLTEXT sobre
-- search_text (ya normalizado en PHP).
CREATE TABLE kb_collections (
    id INT AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    is_internal BOOLEAN NOT NULL DEFAULT FALSE,
    created_by BIGINT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT kb_collections_slug_key UNIQUE (slug),
    CONSTRAINT ck_kb_collections_slug CHECK (slug REGEXP '^[a-z0-9][a-z0-9-]{0,59}$'),
    CONSTRAINT fk_kb_collections_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE kb_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    collection_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    source_type VARCHAR(20) NOT NULL,
    source_ref VARCHAR(190) NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    format VARCHAR(10) NOT NULL DEFAULT 'md',
    locale VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'ready',
    error VARCHAR(500) NULL,
    markdown MEDIUMTEXT NOT NULL,
    sha256 CHAR(64) NOT NULL DEFAULT '',
    version INT NOT NULL DEFAULT 1,
    chunk_count INT NOT NULL DEFAULT 0,
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT kb_documents_source_idx UNIQUE (source_ref),
    CONSTRAINT ck_kb_documents_source_type CHECK (source_type IN ('upload', 'text', 'page', 'product', 'category', 'plan', 'drive')),
    CONSTRAINT ck_kb_documents_format CHECK (format IN ('md', 'txt', 'html', 'csv', 'pdf', 'docx', 'gdoc')),
    CONSTRAINT ck_kb_documents_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_kb_documents_status CHECK (status IN ('processing', 'ready', 'error', 'retired')),
    CONSTRAINT fk_kb_documents_collection FOREIGN KEY (collection_id) REFERENCES kb_collections(id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_documents_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_kb_documents_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX kb_documents_collection_idx (collection_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE kb_chunks (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    document_id INT NOT NULL,
    collection_id INT NOT NULL,
    position INT NOT NULL,
    heading_path VARCHAR(500) NOT NULL DEFAULT '',
    content MEDIUMTEXT NOT NULL,
    tokens INT NOT NULL DEFAULT 0,
    search_text MEDIUMTEXT NOT NULL,
    CONSTRAINT kb_chunks_document_position_key UNIQUE (document_id, position),
    CONSTRAINT fk_kb_chunks_document FOREIGN KEY (document_id) REFERENCES kb_documents(id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_chunks_collection FOREIGN KEY (collection_id) REFERENCES kb_collections(id) ON DELETE CASCADE,
    INDEX kb_chunks_collection_idx (collection_id),
    FULLTEXT INDEX kb_chunks_search_idx (search_text)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
