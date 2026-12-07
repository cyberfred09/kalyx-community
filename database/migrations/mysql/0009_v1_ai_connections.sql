-- KALYX CMS - Schema v1 · 0009: conexiones de IA en el núcleo, usos y consumo diario · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0009_v1_ai_connections.sql (ADR-0045).
CREATE TABLE ai_connections (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    provider VARCHAR(30) NOT NULL,
    model VARCHAR(100) NOT NULL,
    api_key_encrypted TEXT NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by BIGINT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_ai_connections_provider CHECK (provider IN ('anthropic', 'openai')),
    CONSTRAINT fk_ai_connections_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE ai_uses (
    use_key VARCHAR(50) PRIMARY KEY,
    connection_id INT NOT NULL,
    hourly_limit INT NULL,
    daily_limit INT NULL,
    CONSTRAINT ck_ai_uses_key CHECK (use_key REGEXP '^[a-z][a-z0-9_]{1,49}$'),
    CONSTRAINT ck_ai_uses_hourly CHECK (hourly_limit IS NULL OR hourly_limit > 0),
    CONSTRAINT ck_ai_uses_daily CHECK (daily_limit IS NULL OR daily_limit > 0),
    CONSTRAINT fk_ai_uses_connection FOREIGN KEY (connection_id) REFERENCES ai_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE ai_usage_daily (
    day DATE NOT NULL,
    use_key VARCHAR(50) NOT NULL,
    connection_id INT NOT NULL,
    requests INT NOT NULL DEFAULT 0,
    input_tokens BIGINT NOT NULL DEFAULT 0,
    output_tokens BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (day, use_key, connection_id),
    CONSTRAINT fk_ai_usage_connection FOREIGN KEY (connection_id) REFERENCES ai_connections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
