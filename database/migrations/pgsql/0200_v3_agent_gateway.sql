-- KALYX CMS - Schema v3 · 0200: pasarela de modelos para los agentes por niveles (V3-a)
-- Diseño: docs/diseno/v3-agentes-ia.md (A1, A10) · ADR-0055. Sustituye al borrador
-- 0200_v3_ai_api_schema (nunca aplicado en ninguna instalación).
--
-- Proveedores nuevos en las conexiones de IA: Gemini, OpenRouter y Ollama. Ollama no necesita
-- clave: api_key_encrypted puede quedar vacía. Los usos agent_l1/l2/l3 no necesitan cambio de
-- esquema (ai_uses admite cualquier clave con formato válido).
ALTER TABLE ai_connections DROP CONSTRAINT ai_connections_provider_check;
ALTER TABLE ai_connections ADD CONSTRAINT ai_connections_provider_check
    CHECK (provider IN ('anthropic', 'openai', 'gemini', 'openrouter', 'ollama'));
