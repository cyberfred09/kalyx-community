-- KALYX CMS - Schema v1 · 0011: verificación en dos pasos (TOTP) y códigos de recuperación · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0011_v1_two_factor.sql (ADR-0049).
CREATE TABLE user_mfa (
    user_id BIGINT PRIMARY KEY,
    secret_encrypted TEXT NOT NULL,
    confirmed_at DATETIME(6) NULL,
    last_step BIGINT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_mfa_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE user_recovery_codes (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    code_hash CHAR(64) NOT NULL,
    used_at DATETIME(6) NULL,
    CONSTRAINT uq_user_recovery_codes UNIQUE (user_id, code_hash),
    CONSTRAINT ck_user_recovery_codes_hash CHECK (code_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT fk_user_recovery_codes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
