-- KALYX CMS - Schema v4 · 0301: OCR (V4-d). Diseño: docs/diseno/v4-temas-widgets-api.md [B4].
-- La base de conocimiento admite imágenes leídas con IA (formato «image»).

ALTER TABLE kb_documents DROP CONSTRAINT kb_documents_format_check;
ALTER TABLE kb_documents ADD CONSTRAINT kb_documents_format_check CHECK (format IN ('md', 'txt', 'html', 'csv', 'pdf', 'docx', 'gdoc', 'image'));
