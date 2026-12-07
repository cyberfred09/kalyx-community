-- KALYX CMS - Schema v4 · 0302: API REST y webhooks (V4-e). Diseño: docs/diseno/v4-temas-widgets-api.md (B6, B8).
-- Tokens de la API (solo su SHA-256), webhooks salientes y sus entregas. Sin datos iniciales.

CREATE TABLE api_tokens (
    id BIGSERIAL PRIMARY KEY,
    -- Dueño del token: la API actúa con sus permisos (y solo con los elegidos en scopes).
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    -- personal: «Mi perfil»; integration: Ajustes → API (lo ven todos los que gestionan la API).
    kind VARCHAR(12) NOT NULL DEFAULT 'personal' CHECK (kind IN ('personal', 'integration')),
    name VARCHAR(80) NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    -- Últimos caracteres del token, para reconocerlo en el panel.
    hint VARCHAR(8) NOT NULL,
    -- Permisos del token (JSON, lista de nombres RBAC): subconjunto de los del dueño.
    scopes TEXT NOT NULL,
    expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
    last_used_at TIMESTAMP WITH TIME ZONE,
    last_used_ip VARCHAR(45),
    revoked_at TIMESTAMP WITH TIME ZONE,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_api_tokens_user ON api_tokens (user_id);

CREATE TABLE webhooks (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    url VARCHAR(500) NOT NULL,
    -- Secreto de la firma HMAC, cifrado con app.key.
    secret_encrypted TEXT NOT NULL,
    -- Eventos suscritos (JSON, lista).
    events TEXT NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE webhook_deliveries (
    id BIGSERIAL PRIMARY KEY,
    webhook_id BIGINT NOT NULL REFERENCES webhooks(id) ON DELETE CASCADE,
    event VARCHAR(60) NOT NULL,
    -- Identificador del evento (el mismo en los reintentos) para que el destino descarte duplicados.
    event_id CHAR(32) NOT NULL,
    payload TEXT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'delivered', 'failed')),
    attempts INTEGER NOT NULL DEFAULT 0,
    next_attempt_at TIMESTAMP WITH TIME ZONE,
    response_status INTEGER,
    error VARCHAR(500),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    delivered_at TIMESTAMP WITH TIME ZONE
);
CREATE INDEX idx_webhook_deliveries_due ON webhook_deliveries (status, next_attempt_at);
CREATE INDEX idx_webhook_deliveries_hook ON webhook_deliveries (webhook_id, id);
