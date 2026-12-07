-- KALYX CMS - Schema v3 · 0203: asistente de nivel 1 (V3-c1). Diseño: docs/diseno/v3-agentes-ia.md
-- (A4, A8, A9 y plan de V3-c) · ADR-0055.

-- 1. Configuración por nivel (1 atención, 2 clientes, 3 desarrollo): activo y ajustes en JSON
-- (colecciones, herramientas, instrucciones, bienvenida, contacto y topes). Los niveles 2 y 3
-- llegan en V3-e y V3-f. Sin filas iniciales: la fila de un nivel se crea al guardarlo (así
-- una copia de seguridad se restaura sin choques).
CREATE TABLE agent_levels (
    level SMALLINT PRIMARY KEY CHECK (level BETWEEN 1 AND 3),
    is_active BOOLEAN NOT NULL DEFAULT FALSE,
    settings JSONB NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(settings) = 'object'),
    updated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- 2. Conversaciones (R9, R15): sin cookies; el navegador guarda un identificador aleatorio y aquí
-- solo su huella. IP abreviada (/24 o /48), nunca completa. Retención por last_at.
CREATE TABLE agent_conversations (
    id BIGSERIAL PRIMARY KEY,
    token_hash CHAR(64) NOT NULL UNIQUE CHECK (token_hash ~ '^[a-f0-9]{64}$'),
    level SMALLINT NOT NULL CHECK (level BETWEEN 1 AND 3),
    locale VARCHAR(10) NOT NULL DEFAULT '',
    ip_prefix VARCHAR(45) NOT NULL DEFAULT '',
    page_path VARCHAR(500) NOT NULL DEFAULT '',
    turns INT NOT NULL DEFAULT 0 CHECK (turns >= 0),
    input_tokens BIGINT NOT NULL DEFAULT 0 CHECK (input_tokens >= 0),
    output_tokens BIGINT NOT NULL DEFAULT 0 CHECK (output_tokens >= 0),
    rating SMALLINT CHECK (rating IS NULL OR rating IN (-1, 1)),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    last_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX agent_conversations_last_idx ON agent_conversations (last_at);
CREATE INDEX agent_conversations_level_idx ON agent_conversations (level, last_at);

-- 3. Mensajes: texto, fuentes citadas y herramientas usadas (JSON), fichas y modelo.
CREATE TABLE agent_messages (
    id BIGSERIAL PRIMARY KEY,
    conversation_id BIGINT NOT NULL REFERENCES agent_conversations(id) ON DELETE CASCADE,
    role VARCHAR(10) NOT NULL CHECK (role IN ('user', 'assistant')),
    content TEXT NOT NULL,
    sources JSONB NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(sources) = 'array'),
    tools JSONB NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(tools) = 'array'),
    input_tokens INT NOT NULL DEFAULT 0 CHECK (input_tokens >= 0),
    output_tokens INT NOT NULL DEFAULT 0 CHECK (output_tokens >= 0),
    model VARCHAR(150) NOT NULL DEFAULT '',
    error VARCHAR(300),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX agent_messages_conversation_idx ON agent_messages (conversation_id, id);
