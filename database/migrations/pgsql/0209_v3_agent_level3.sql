-- KALYX CMS - Schema v3 · 0209: agente de desarrollo, nivel 3 (V3-f1). Diseño: docs/diseno/v3-agentes-ia.md
-- (A7, R8, R27–R29). Solo lo declarativo: partes y páginas que pasan LayoutValidator; nada de PHP.

-- 1. Proyectos del taller. Los archivos viven en storage/agent/workspace/{workspace}, fuera de public/.
CREATE TABLE agent_projects (
    id BIGSERIAL PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'applied', 'discarded', 'failed')),
    workspace CHAR(32) NOT NULL UNIQUE CHECK (workspace ~ '^[a-f0-9]{32}$'),
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    input_tokens INTEGER NOT NULL DEFAULT 0,
    output_tokens INTEGER NOT NULL DEFAULT 0,
    -- Lo aplicado (JSON: ruta, tipo, operación e id resultante), la copia previa y el error si falló.
    applied_changes TEXT,
    backup_name VARCHAR(255),
    error VARCHAR(500),
    applied_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    applied_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX agent_projects_status_idx ON agent_projects (status, updated_at);

-- 2. Conversación del propietario con el agente en cada proyecto.
CREATE TABLE agent_project_messages (
    id BIGSERIAL PRIMARY KEY,
    project_id BIGINT NOT NULL REFERENCES agent_projects(id) ON DELETE CASCADE,
    role VARCHAR(6) NOT NULL CHECK (role IN ('owner', 'agent')),
    content TEXT NOT NULL,
    tools TEXT,
    error VARCHAR(500),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX agent_project_messages_project_idx ON agent_project_messages (project_id, id);
