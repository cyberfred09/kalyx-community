-- KALYX CMS - Schema v3 · 0206: Drive y Gmail (V3-d2). Diseño: docs/diseno/v3-agentes-ia.md (R16–R18).

-- 1. Selector de Google (Picker): número del proyecto de Google Cloud (setAppId, necesario con
-- drive.file) y la clave de API de navegador (se entrega al navegador del panel; no es secreta,
-- se restringe por sitio web en Google Cloud).
ALTER TABLE google_connection ADD COLUMN project_number VARCHAR(20) NOT NULL DEFAULT '' CHECK (project_number = '' OR project_number ~ '^[0-9]{6,20}$');
ALTER TABLE google_connection ADD COLUMN picker_api_key VARCHAR(100) NOT NULL DEFAULT '';

-- 2. Versión del archivo de Drive importado (files.version): la actualización diaria solo
-- descarga lo que cambió.
ALTER TABLE kb_documents ADD COLUMN source_version VARCHAR(64);
