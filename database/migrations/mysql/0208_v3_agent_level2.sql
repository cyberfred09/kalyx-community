-- KALYX CMS - Schema v3 · 0208 (MySQL/MariaDB): asistente de nivel 2 (V3-e2). Misma estructura que pgsql/0208.

ALTER TABLE agent_conversations ADD COLUMN user_id BIGINT NULL;
ALTER TABLE agent_conversations ADD CONSTRAINT fk_agent_conversations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;
CREATE INDEX agent_conversations_user_idx ON agent_conversations (user_id, last_at);

ALTER TABLE agent_actions DROP CONSTRAINT ck_agent_actions_kind;
ALTER TABLE agent_actions ADD CONSTRAINT ck_agent_actions_kind CHECK (kind IN ('notify', 'call', 'ticket'));
ALTER TABLE agent_actions ADD COLUMN ticket_id BIGINT NULL;
ALTER TABLE agent_actions ADD CONSTRAINT fk_agent_actions_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE SET NULL;

ALTER TABLE tickets ADD COLUMN conversation_id BIGINT NULL;
ALTER TABLE tickets ADD CONSTRAINT fk_tickets_conversation FOREIGN KEY (conversation_id) REFERENCES agent_conversations(id) ON DELETE SET NULL;
