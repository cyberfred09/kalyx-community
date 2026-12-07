-- KALYX CMS - Schema v1 · 0004: módulo Formularios · MySQL 8.0+ / MariaDB 10.6+ (ADR-0038)
-- Equivale a pgsql/0004_v1_forms.sql.

CREATE TABLE form_categories (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    color CHAR(7) NOT NULL DEFAULT '#64748b',
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT form_categories_name_key UNIQUE (name),
    CONSTRAINT ck_form_categories_color CHECK (color REGEXP '^#[0-9a-f]{6}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE forms (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    category_id INTEGER,
    status VARCHAR(10) NOT NULL DEFAULT 'draft',
    current_version_id BIGINT,
    settings JSON NOT NULL DEFAULT (JSON_OBJECT()),
    created_by BIGINT,
    updated_by BIGINT,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT ck_forms_status CHECK (status IN ('draft', 'published', 'closed')),
    CONSTRAINT ck_forms_settings CHECK (JSON_TYPE(settings) = 'OBJECT'),
    CONSTRAINT fk_forms_category FOREIGN KEY (category_id) REFERENCES form_categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_forms_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_forms_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_forms_category ON forms(category_id);

CREATE TABLE form_versions (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    form_id INTEGER NOT NULL,
    version INTEGER NOT NULL,
    fields JSON NOT NULL,
    fields_hash CHAR(64) NOT NULL,
    created_by BIGINT,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT uq_form_versions UNIQUE (form_id, version),
    CONSTRAINT ck_form_versions_version CHECK (version > 0),
    CONSTRAINT ck_form_versions_fields CHECK (JSON_TYPE(fields) = 'ARRAY'),
    CONSTRAINT fk_form_versions_form FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE,
    CONSTRAINT fk_form_versions_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE forms
    ADD CONSTRAINT fk_forms_current_version FOREIGN KEY (current_version_id) REFERENCES form_versions(id) ON DELETE SET NULL;

-- Respuestas: una fila por envío. La IP no se guarda.
CREATE TABLE form_submissions (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    form_id INTEGER NOT NULL,
    version_id BIGINT NOT NULL,
    data JSON NOT NULL,
    page_id BIGINT,
    status VARCHAR(10) NOT NULL DEFAULT 'new',
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT ck_form_submissions_data CHECK (JSON_TYPE(data) = 'OBJECT'),
    CONSTRAINT ck_form_submissions_status CHECK (status IN ('new', 'read', 'archived')),
    CONSTRAINT fk_form_submissions_form FOREIGN KEY (form_id) REFERENCES forms(id) ON DELETE CASCADE,
    CONSTRAINT fk_form_submissions_version FOREIGN KEY (version_id) REFERENCES form_versions(id) ON DELETE CASCADE,
    CONSTRAINT fk_form_submissions_page FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_form_submissions_form ON form_submissions(form_id, created_at DESC, id DESC);
CREATE INDEX idx_form_submissions_status ON form_submissions(form_id, status);
