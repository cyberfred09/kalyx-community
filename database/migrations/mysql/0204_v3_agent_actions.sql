-- KALYX CMS - Schema v3 · 0204 (MySQL/MariaDB): acciones del asistente de nivel 1 y agenda interna
-- (V3-c2). Misma estructura que pgsql/0204 (ADR-0038).

CREATE TABLE agenda_appointments (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    starts_at TIMESTAMP NOT NULL,
    ends_at TIMESTAMP NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'booked',
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL DEFAULT '',
    phone VARCHAR(40) NOT NULL DEFAULT '',
    topic VARCHAR(500) NOT NULL DEFAULT '',
    locale VARCHAR(10) NOT NULL DEFAULT '',
    source VARCHAR(10) NOT NULL DEFAULT 'agent',
    conversation_id BIGINT NULL,
    external_id VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_agenda_appointments_status CHECK (status IN ('booked', 'done', 'cancelled')),
    CONSTRAINT ck_agenda_appointments_source CHECK (source IN ('agent', 'panel')),
    CONSTRAINT ck_agenda_appointments_range CHECK (ends_at > starts_at),
    CONSTRAINT fk_agenda_appointments_conversation FOREIGN KEY (conversation_id) REFERENCES agent_conversations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX agenda_appointments_start_idx ON agenda_appointments (status, starts_at);

CREATE TABLE agent_actions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT NOT NULL,
    kind VARCHAR(10) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'proposed',
    payload JSON NOT NULL,
    result VARCHAR(300) NULL,
    appointment_id BIGINT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    decided_at TIMESTAMP NULL,
    CONSTRAINT ck_agent_actions_kind CHECK (kind IN ('notify', 'call')),
    CONSTRAINT ck_agent_actions_status CHECK (status IN ('proposed', 'done', 'failed', 'cancelled', 'expired')),
    CONSTRAINT ck_agent_actions_payload CHECK (JSON_TYPE(payload) = 'OBJECT'),
    CONSTRAINT fk_agent_actions_conversation FOREIGN KEY (conversation_id) REFERENCES agent_conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_agent_actions_appointment FOREIGN KEY (appointment_id) REFERENCES agenda_appointments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX agent_actions_conversation_idx ON agent_actions (conversation_id, id);
CREATE INDEX agent_actions_status_idx ON agent_actions (status, decided_at);
