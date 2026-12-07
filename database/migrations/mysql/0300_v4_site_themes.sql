-- KALYX CMS - Schema v4 · 0300 (MySQL/MariaDB): temas del sitio (V4-b). Misma estructura que pgsql/0300.

CREATE TABLE site_themes (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    base VARCHAR(30) NOT NULL,
    tokens TEXT NOT NULL,
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_site_themes_base CHECK (base REGEXP '^[a-z_]{1,30}$'),
    CONSTRAINT fk_site_themes_created FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_site_themes_updated FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
