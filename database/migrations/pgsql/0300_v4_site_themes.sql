-- KALYX CMS - Schema v4 · 0300: temas del sitio (V4-b). Diseño: docs/diseno/v4-temas-widgets-api.md (B2, R3).
-- Los temas incluidos son código (ThemeCatalog); aquí solo los personalizados. El activo se guarda en
-- site_settings ('site.theme'). Sin datos iniciales.

CREATE TABLE site_themes (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    -- Tema incluido del que partió (para «Restablecer»).
    base VARCHAR(30) NOT NULL CHECK (base ~ '^[a-z_]{1,30}$'),
    -- Fichas completas en JSON, validadas por ThemeTokens.
    tokens TEXT NOT NULL,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    updated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
