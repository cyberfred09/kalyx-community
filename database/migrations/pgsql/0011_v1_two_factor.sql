-- KALYX CMS - Schema v1 · 0011: verificación en dos pasos (TOTP) y códigos de recuperación
-- Diseño: docs/diseno/copias-contacto-2fa.md (F1–F7) · ADR-0049.
--
-- El secreto va cifrado con la clave de la aplicación (Crypto, formato kx1:). confirmed_at es
-- nulo mientras la persona no confirma con un código (no se activa hasta entonces). last_step
-- guarda el último paso TOTP usado: un código no vale dos veces.
CREATE TABLE user_mfa (
    user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    secret_encrypted TEXT NOT NULL,
    confirmed_at TIMESTAMP WITH TIME ZONE,
    last_step BIGINT,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Códigos de recuperación de un solo uso: solo su SHA-256 (50 bits aleatorios cada uno).
CREATE TABLE user_recovery_codes (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    code_hash CHAR(64) NOT NULL CHECK (code_hash ~ '^[0-9a-f]{64}$'),
    used_at TIMESTAMP WITH TIME ZONE,
    UNIQUE (user_id, code_hash)
);
