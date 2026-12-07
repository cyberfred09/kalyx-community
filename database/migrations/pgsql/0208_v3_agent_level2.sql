-- KALYX CMS - Schema v3 · 0208: asistente de nivel 2 para clientes con sesión (V3-e2).
-- Diseño: docs/diseno/v3-agentes-ia.md (A6, R25 y plan de V3-e) · ADR-0055.

-- 1. Conversaciones del nivel 2: ligadas a la cuenta del cliente (el servidor decide quién es,
-- nunca el modelo). Se borran con la cuenta. En el nivel 1 sigue a NULL.
ALTER TABLE agent_conversations ADD COLUMN user_id BIGINT NULL REFERENCES users(id) ON DELETE CASCADE;
CREATE INDEX agent_conversations_user_idx ON agent_conversations (user_id, last_at);

-- 2. Acción nueva: abrir un ticket con la confirmación del cliente, y el ticket que creó.
ALTER TABLE agent_actions DROP CONSTRAINT agent_actions_kind_check;
ALTER TABLE agent_actions ADD CONSTRAINT agent_actions_kind_check CHECK (kind IN ('notify', 'call', 'ticket'));
ALTER TABLE agent_actions ADD COLUMN ticket_id BIGINT NULL REFERENCES tickets(id) ON DELETE SET NULL;

-- 3. Ticket abierto desde el asistente: enlace con la conversación (su transcripción va en el
-- primer mensaje del ticket).
ALTER TABLE tickets ADD COLUMN conversation_id BIGINT NULL REFERENCES agent_conversations(id) ON DELETE SET NULL;
