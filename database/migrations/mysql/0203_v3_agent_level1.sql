-- KALYX CMS - Schema v3 · 0203: asistente de nivel 1 (V3-c1), MySQL 8.0.16+ / MariaDB 10.6+.
-- Igual que pgsql/0203 (ver allí los comentarios). JSON con CHECK de JSON_TYPE, como en 0100.

CREATE TABLE agent_levels (
    level SMALLINT PRIMARY KEY,
    is_active BOOLEAN NOT NULL DEFAULT FALSE,
    settings JSON NOT NULL DEFAULT (JSON_OBJECT()),
    updated_by BIGINT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_agent_levels_level CHECK (level BETWEEN 1 AND 3),
    CONSTRAINT ck_agent_levels_settings CHECK (JSON_TYPE(settings) = 'OBJECT'),
    CONSTRAINT fk_agent_levels_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE agent_conversations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL,
    level SMALLINT NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    ip_prefix VARCHAR(45) NOT NULL DEFAULT '',
    page_path VARCHAR(500) NOT NULL DEFAULT '',
    turns INT NOT NULL DEFAULT 0,
    input_tokens BIGINT NOT NULL DEFAULT 0,
    output_tokens BIGINT NOT NULL DEFAULT 0,
    rating SMALLINT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT agent_conversations_token_key UNIQUE (token_hash),
    CONSTRAINT ck_agent_conversations_token CHECK (token_hash REGEXP '^[a-f0-9]{64}$'),
    CONSTRAINT ck_agent_conversations_level CHECK (level BETWEEN 1 AND 3),
    CONSTRAINT ck_agent_conversations_counts CHECK (turns >= 0 AND input_tokens >= 0 AND output_tokens >= 0),
    CONSTRAINT ck_agent_conversations_rating CHECK (rating IS NULL OR rating IN (-1, 1)),
    INDEX agent_conversations_last_idx (last_at),
    INDEX agent_conversations_level_idx (level, last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE agent_messages (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT NOT NULL,
    role VARCHAR(10) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    sources JSON NOT NULL DEFAULT (JSON_ARRAY()),
    tools JSON NOT NULL DEFAULT (JSON_ARRAY()),
    input_tokens INT NOT NULL DEFAULT 0,
    output_tokens INT NOT NULL DEFAULT 0,
    model VARCHAR(150) NOT NULL DEFAULT '',
    error VARCHAR(300) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_agent_messages_role CHECK (role IN ('user', 'assistant')),
    CONSTRAINT ck_agent_messages_json CHECK (JSON_TYPE(sources) = 'ARRAY' AND JSON_TYPE(tools) = 'ARRAY'),
    CONSTRAINT ck_agent_messages_tokens CHECK (input_tokens >= 0 AND output_tokens >= 0),
    CONSTRAINT fk_agent_messages_conversation FOREIGN KEY (conversation_id) REFERENCES agent_conversations(id) ON DELETE CASCADE,
    INDEX agent_messages_conversation_idx (conversation_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
