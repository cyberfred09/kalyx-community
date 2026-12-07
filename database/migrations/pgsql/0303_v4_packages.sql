-- KALYX CMS - Schema v4 · 0303: paquetes del agente de desarrollo (V4-f). Diseño: docs/diseno/v4-temas-widgets-api.md (B7, B8).
-- Autores de confianza (claves públicas Ed25519) y el origen de un proyecto importado. Sin datos iniciales.

CREATE TABLE package_trust (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    -- Clave pública Ed25519 (32 bytes) en hexadecimal.
    public_key CHAR(64) NOT NULL UNIQUE CHECK (public_key ~ '^[a-f0-9]{64}$'),
    added_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- Proyecto creado al importar un paquete: nombre, versión, firmante y huella (JSON).
ALTER TABLE agent_projects ADD COLUMN package_info TEXT;
