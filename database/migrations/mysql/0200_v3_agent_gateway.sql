-- KALYX CMS - Schema v3 · 0200: pasarela de modelos para los agentes por niveles (V3-a) · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0200_v3_agent_gateway.sql (ADR-0055).
ALTER TABLE ai_connections DROP CONSTRAINT ck_ai_connections_provider;
ALTER TABLE ai_connections ADD CONSTRAINT ck_ai_connections_provider
    CHECK (provider IN ('anthropic', 'openai', 'gemini', 'openrouter', 'ollama'));
