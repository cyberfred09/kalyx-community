-- KALYX CMS - Schema v1 · 0010: recuperación del acceso por correo · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0010_v1_password_resets.sql (ADR-0047).
CREATE TABLE password_resets (
    user_id BIGINT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_password_resets_token UNIQUE (token_hash),
    CONSTRAINT ck_password_resets_token CHECK (token_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
