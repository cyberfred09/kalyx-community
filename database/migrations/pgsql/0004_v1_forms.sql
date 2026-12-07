-- KALYX CMS - Schema v1 · 0004: módulo Formularios
-- Diseño: docs/diseno/formularios.md · ADR-0031, ADR-0032

-- ---------------------------------------------------------------------------
-- Categorías para agrupar y estudiar formularios
-- ---------------------------------------------------------------------------
CREATE TABLE form_categories (
    id SERIAL PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    color CHAR(7) NOT NULL DEFAULT '#64748b' CHECK (color ~ '^#[0-9a-f]{6}$'),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

-- ---------------------------------------------------------------------------
-- Formularios: datos generales y ajustes. Los campos van en form_versions.
-- ---------------------------------------------------------------------------
CREATE TABLE forms (
    id SERIAL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    category_id INTEGER REFERENCES form_categories(id) ON DELETE SET NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'closed')),
    current_version_id BIGINT,
    settings JSONB NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(settings) = 'object'),
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    updated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_forms_category ON forms(category_id);

CREATE TRIGGER trg_forms_updated_at BEFORE UPDATE ON forms
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- ---------------------------------------------------------------------------
-- Versiones de la definición de campos (ADR-0032). Cada respuesta apunta a la suya.
-- ---------------------------------------------------------------------------
CREATE TABLE form_versions (
    id BIGSERIAL PRIMARY KEY,
    form_id INTEGER NOT NULL REFERENCES forms(id) ON DELETE CASCADE,
    version INTEGER NOT NULL CHECK (version > 0),
    fields JSONB NOT NULL CHECK (jsonb_typeof(fields) = 'array'),
    fields_hash CHAR(64) NOT NULL,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_form_versions UNIQUE (form_id, version)
);

ALTER TABLE forms
    ADD CONSTRAINT fk_forms_current_version FOREIGN KEY (current_version_id) REFERENCES form_versions(id) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- Respuestas: una fila por envío, con solo los campos de su versión (JSONB).
-- La IP no se guarda (solo una huella temporal en el limitador de envíos).
-- ---------------------------------------------------------------------------
CREATE TABLE form_submissions (
    id BIGSERIAL PRIMARY KEY,
    form_id INTEGER NOT NULL REFERENCES forms(id) ON DELETE CASCADE,
    version_id BIGINT NOT NULL REFERENCES form_versions(id) ON DELETE CASCADE,
    data JSONB NOT NULL CHECK (jsonb_typeof(data) = 'object'),
    page_id BIGINT REFERENCES pages(id) ON DELETE SET NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'read', 'archived')),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_form_submissions_form ON form_submissions(form_id, created_at DESC, id DESC);
CREATE INDEX idx_form_submissions_status ON form_submissions(form_id, status);
CREATE INDEX idx_form_submissions_data ON form_submissions USING GIN (data);
