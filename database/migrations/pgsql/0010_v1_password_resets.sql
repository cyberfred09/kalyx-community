-- KALYX CMS - Schema v1 · 0010: recuperación del acceso por correo
-- Diseño: docs/diseno/direccion-del-sitio.md (D12–D16) · ADR-0047.
--
-- Un enlace activo por cuenta (user_id es la clave). Solo se guarda el SHA-256 del token: con
-- una copia de la base de datos no se pueden usar los enlaces pendientes. expires_at en segundos
-- Unix para compararlo igual en los tres motores, sin depender de la zona horaria.
CREATE TABLE password_resets (
    user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    token_hash CHAR(64) NOT NULL UNIQUE CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
