-- KALYX CMS - Schema v1 · 0009: conexiones de IA en el núcleo, usos y consumo diario
-- Diseño: docs/diseno/inteligencia-artificial.md (IA2, IA3, IA5, IA7) · ADR-0045.
--
-- Una conexión = proveedor + clave cifrada (Crypto, formato kx1:) + modelo. Puede haber varias
-- del mismo proveedor. Cada uso («translation», «admin_agent»…) apunta como mucho a una.
CREATE TABLE ai_connections (
    id SERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    provider VARCHAR(30) NOT NULL CHECK (provider IN ('anthropic', 'openai')),
    model VARCHAR(100) NOT NULL,
    api_key_encrypted TEXT NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE ai_uses (
    use_key VARCHAR(50) PRIMARY KEY CHECK (use_key ~ '^[a-z][a-z0-9_]{1,49}$'),
    connection_id INTEGER NOT NULL REFERENCES ai_connections(id) ON DELETE CASCADE,
    hourly_limit INTEGER CHECK (hourly_limit IS NULL OR hourly_limit > 0),
    daily_limit INTEGER CHECK (daily_limit IS NULL OR daily_limit > 0)
);

-- Consumo agregado por día, uso y conexión: sin contenido (IA5).
CREATE TABLE ai_usage_daily (
    day DATE NOT NULL,
    use_key VARCHAR(50) NOT NULL,
    connection_id INTEGER NOT NULL REFERENCES ai_connections(id) ON DELETE CASCADE,
    requests INTEGER NOT NULL DEFAULT 0,
    input_tokens BIGINT NOT NULL DEFAULT 0,
    output_tokens BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (day, use_key, connection_id)
);
