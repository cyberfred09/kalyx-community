-- KALYX CMS - Schema v3 · 0205: conexión con Google y sincronización de la agenda con Google
-- Calendar (V3-d1). Diseño: docs/diseno/v3-agentes-ia.md (A5, R4, R5, R16–R20).

-- 1. Una sola conexión por sitio (R20): la fila 1, que se crea al guardar los datos del cliente
-- OAuth (sin filas iniciales, para restaurar copias sin choques). Secretos y tokens cifrados con
-- la clave de la aplicación (Crypto); nunca vuelven al panel.
CREATE TABLE google_connection (
    id SMALLINT PRIMARY KEY CHECK (id = 1),
    client_id VARCHAR(255) NOT NULL DEFAULT '',
    client_secret TEXT NOT NULL DEFAULT '',
    features JSONB NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(features) = 'array'),
    calendar_id VARCHAR(255) NOT NULL DEFAULT 'primary',
    status VARCHAR(12) NOT NULL DEFAULT 'disconnected' CHECK (status IN ('disconnected', 'connected', 'error')),
    account_email VARCHAR(190) NOT NULL DEFAULT '',
    scopes TEXT NOT NULL DEFAULT '',
    refresh_token TEXT,
    access_token TEXT,
    access_expires_at TIMESTAMP WITH TIME ZONE,
    last_error VARCHAR(300),
    connected_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    connected_at TIMESTAMP WITH TIME ZONE,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- 2. Estado de la sincronización de cada cita con Google Calendar (R4). NULL = sin Google.
ALTER TABLE agenda_appointments ADD COLUMN sync_status VARCHAR(10) CHECK (sync_status IS NULL OR sync_status IN ('pending', 'ok', 'failed'));
ALTER TABLE agenda_appointments ADD COLUMN sync_error VARCHAR(300);
ALTER TABLE agenda_appointments ADD COLUMN sync_attempts SMALLINT NOT NULL DEFAULT 0;
CREATE INDEX agenda_appointments_sync_idx ON agenda_appointments (sync_status);
