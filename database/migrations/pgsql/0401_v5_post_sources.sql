-- KALYX CMS - Schema v5 · 0401: fuente «Entradas y noticias» de la base de conocimiento (V5-c, B5).
-- Diseño: docs/diseno/v5-entradas-noticias-community.md. Solo amplía dos listas cerradas; sin datos.

ALTER TABLE kb_documents DROP CONSTRAINT kb_documents_source_type_check;
ALTER TABLE kb_documents ADD CONSTRAINT kb_documents_source_type_check CHECK (source_type IN ('upload', 'text', 'page', 'product', 'category', 'plan', 'drive', 'post'));
ALTER TABLE kb_collections DROP CONSTRAINT kb_collections_source_check;
ALTER TABLE kb_collections ADD CONSTRAINT kb_collections_source_check CHECK (source IS NULL OR source IN ('pages', 'catalog', 'posts'));
