-- KALYX CMS - Schema v4 · 0303 (MySQL/MariaDB): paquetes del agente de desarrollo (V4-f). Misma estructura que pgsql/0303.

CREATE TABLE package_trust (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    public_key CHAR(64) NOT NULL,
    added_by BIGINT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_package_trust_key UNIQUE (public_key),
    CONSTRAINT ck_package_trust_key CHECK (public_key REGEXP '^[a-f0-9]{64}$'),
    CONSTRAINT fk_package_trust_user FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE agent_projects ADD COLUMN package_info TEXT NULL;
