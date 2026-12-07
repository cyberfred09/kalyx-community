-- KALYX CMS - Schema v3 · 0204: acciones del asistente de nivel 1 y agenda interna (V3-c2).
-- Diseño: docs/diseno/v3-agentes-ia.md (A4, R4, R6 y plan de V3-c) · ADR-0055.

-- 1. Agenda interna (R4): citas con el departamento. La disponibilidad (horario semanal, duración,
-- festivos) va en site_settings («agenda.settings»). external_id: el evento de Google Calendar
-- cuando llegue la sincronización (V3-d). Las citas pasadas se borran solas tras su retención.
CREATE TABLE agenda_appointments (
    id BIGSERIAL PRIMARY KEY,
    starts_at TIMESTAMP WITH TIME ZONE NOT NULL,
    ends_at TIMESTAMP WITH TIME ZONE NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'booked' CHECK (status IN ('booked', 'done', 'cancelled')),
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL DEFAULT '',
    phone VARCHAR(40) NOT NULL DEFAULT '',
    topic VARCHAR(500) NOT NULL DEFAULT '',
    locale VARCHAR(10) NOT NULL DEFAULT '',
    source VARCHAR(10) NOT NULL DEFAULT 'agent' CHECK (source IN ('agent', 'panel')),
    conversation_id BIGINT REFERENCES agent_conversations(id) ON DELETE SET NULL,
    external_id VARCHAR(255),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CHECK (ends_at > starts_at)
);
CREATE INDEX agenda_appointments_start_idx ON agenda_appointments (status, starts_at);

-- 2. Acciones que propone el asistente (R6): avisar al departamento (correo/Telegram) o pedir una
-- llamada. El modelo solo las propone; se ejecutan cuando el visitante pulsa el botón. Los
-- destinos salen siempre de la configuración, nunca de aquí.
CREATE TABLE agent_actions (
    id BIGSERIAL PRIMARY KEY,
    conversation_id BIGINT NOT NULL REFERENCES agent_conversations(id) ON DELETE CASCADE,
    kind VARCHAR(10) NOT NULL CHECK (kind IN ('notify', 'call')),
    status VARCHAR(12) NOT NULL DEFAULT 'proposed' CHECK (status IN ('proposed', 'done', 'failed', 'cancelled', 'expired')),
    payload JSONB NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(payload) = 'object'),
    result VARCHAR(300),
    appointment_id BIGINT REFERENCES agenda_appointments(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    decided_at TIMESTAMP WITH TIME ZONE
);
CREATE INDEX agent_actions_conversation_idx ON agent_actions (conversation_id, id);
CREATE INDEX agent_actions_status_idx ON agent_actions (status, decided_at);
