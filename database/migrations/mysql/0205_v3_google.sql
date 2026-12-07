-- KALYX CMS - Schema v3 · 0205 (MySQL/MariaDB): conexión con Google y sincronización de la agenda
-- con Google Calendar (V3-d1). Misma estructura que pgsql/0205 (ADR-0038).

CREATE TABLE google_connection (
    id SMALLINT PRIMARY KEY,
    client_id VARCHAR(255) NOT NULL DEFAULT '',
    client_secret TEXT NOT NULL,
    features JSON NOT NULL,
    calendar_id VARCHAR(255) NOT NULL DEFAULT 'primary',
    status VARCHAR(12) NOT NULL DEFAULT 'disconnected',
    account_email VARCHAR(190) NOT NULL DEFAULT '',
    scopes TEXT NOT NULL,
    refresh_token TEXT NULL,
    access_token TEXT NULL,
    access_expires_at TIMESTAMP NULL,
    last_error VARCHAR(300) NULL,
    connected_by BIGINT NULL,
    connected_at TIMESTAMP NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_google_connection_id CHECK (id = 1),
    CONSTRAINT ck_google_connection_features CHECK (JSON_TYPE(features) = 'ARRAY'),
    CONSTRAINT ck_google_connection_status CHECK (status IN ('disconnected', 'connected', 'error')),
    CONSTRAINT fk_google_connection_user FOREIGN KEY (connected_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE agenda_appointments ADD COLUMN sync_status VARCHAR(10) NULL;
ALTER TABLE agenda_appointments ADD COLUMN sync_error VARCHAR(300) NULL;
ALTER TABLE agenda_appointments ADD COLUMN sync_attempts SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE agenda_appointments ADD CONSTRAINT ck_agenda_appointments_sync CHECK (sync_status IS NULL OR sync_status IN ('pending', 'ok', 'failed'));
CREATE INDEX agenda_appointments_sync_idx ON agenda_appointments (sync_status);
