-- KALYX CMS - Schema v3 · 0206 (MySQL/MariaDB): Drive y Gmail (V3-d2). Misma estructura que pgsql/0206.

ALTER TABLE google_connection ADD COLUMN project_number VARCHAR(20) NOT NULL DEFAULT '';
ALTER TABLE google_connection ADD COLUMN picker_api_key VARCHAR(100) NOT NULL DEFAULT '';
ALTER TABLE google_connection ADD CONSTRAINT ck_google_connection_project CHECK (project_number = '' OR project_number REGEXP '^[0-9]{6,20}$');

ALTER TABLE kb_documents ADD COLUMN source_version VARCHAR(64) NULL;
