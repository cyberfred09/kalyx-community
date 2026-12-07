-- KALYX CMS - Schema v3 · 0209 (MySQL/MariaDB): agente de desarrollo, nivel 3 (V3-f1). Misma estructura que pgsql/0209.

CREATE TABLE agent_projects (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'open',
    workspace CHAR(32) NOT NULL,
    created_by BIGINT NULL,
    input_tokens INT NOT NULL DEFAULT 0,
    output_tokens INT NOT NULL DEFAULT 0,
    applied_changes TEXT NULL,
    backup_name VARCHAR(255) NULL,
    error VARCHAR(500) NULL,
    applied_by BIGINT NULL,
    applied_at TIMESTAMP NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_agent_projects_workspace UNIQUE (workspace),
    CONSTRAINT ck_agent_projects_status CHECK (status IN ('open', 'applied', 'discarded', 'failed')),
    CONSTRAINT ck_agent_projects_workspace CHECK (workspace REGEXP '^[a-f0-9]{32}$'),
    CONSTRAINT fk_agent_projects_created FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_agent_projects_applied FOREIGN KEY (applied_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX agent_projects_status_idx ON agent_projects (status, updated_at);

CREATE TABLE agent_project_messages (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    project_id BIGINT NOT NULL,
    role VARCHAR(6) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    tools TEXT NULL,
    error VARCHAR(500) NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_agent_project_messages_role CHECK (role IN ('owner', 'agent')),
    CONSTRAINT fk_agent_project_messages_project FOREIGN KEY (project_id) REFERENCES agent_projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX agent_project_messages_project_idx ON agent_project_messages (project_id, id);
