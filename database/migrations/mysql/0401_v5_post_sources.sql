-- KALYX CMS - Schema v5 · 0401 (MySQL/MariaDB): fuente «Entradas y noticias» de la base de conocimiento (V5-c, B5).
-- Equivale a pgsql/0401_v5_post_sources.sql. Solo amplía dos listas cerradas; sin datos.

ALTER TABLE kb_documents DROP CONSTRAINT ck_kb_documents_source_type;
ALTER TABLE kb_documents ADD CONSTRAINT ck_kb_documents_source_type CHECK (source_type IN ('upload', 'text', 'page', 'product', 'category', 'plan', 'drive', 'post'));
ALTER TABLE kb_collections DROP CONSTRAINT ck_kb_collections_source;
ALTER TABLE kb_collections ADD CONSTRAINT ck_kb_collections_source CHECK (source IS NULL OR source IN ('pages', 'catalog', 'posts'));
