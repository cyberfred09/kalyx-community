-- KALYX CMS - Schema v4 · 0301 (MySQL/MariaDB): OCR (V4-d). Equivale a pgsql/0301_v4_ocr.sql.
-- La base de conocimiento admite imágenes leídas con IA (formato «image»).

ALTER TABLE kb_documents DROP CONSTRAINT ck_kb_documents_format;
ALTER TABLE kb_documents ADD CONSTRAINT ck_kb_documents_format CHECK (format IN ('md', 'txt', 'html', 'csv', 'pdf', 'docx', 'gdoc', 'image'));
