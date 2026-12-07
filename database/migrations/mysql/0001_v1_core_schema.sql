-- KALYX CMS - Schema v1.0.0 (Core) · MySQL 8.0+ / MariaDB 10.6+ (ADR-0038)
-- Equivale a pgsql/0001_v1_core_schema.sql. El DDL de MySQL no es transaccional: el
-- MigrationRunner ejecuta cada sentencia por separado. Fechas en DATETIME(6) en UTC,
-- utf8mb4 con intercalación binaria (igualdad como en PostgreSQL).

-- ---------------------------------------------------------------------------
-- Bloqueos con nombre hasta el final de la transacción (equivale a
-- pg_advisory_xact_lock): auditoría y gestión de usuarios.
-- ---------------------------------------------------------------------------
CREATE TABLE kalyx_locks (
    name VARCHAR(50) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- RBAC
-- ---------------------------------------------------------------------------
CREATE TABLE roles (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL,
    slug VARCHAR(50) NOT NULL,
    description TEXT,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT roles_name_key UNIQUE (name),
    CONSTRAINT roles_slug_key UNIQUE (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE permissions (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    module VARCHAR(50) NOT NULL,
    description TEXT,
    CONSTRAINT permissions_name_key UNIQUE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE role_permissions (
    role_id INT NOT NULL,
    permission_id INT NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE users (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    role_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100),
    last_name VARCHAR(100),
    is_active BOOLEAN DEFAULT TRUE,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT users_email_key UNIQUE (email),
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Contenido
-- ---------------------------------------------------------------------------
CREATE TABLE pages (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(255) NOT NULL,
    status VARCHAR(20) DEFAULT 'draft',
    author_id BIGINT NOT NULL,
    layout_structure JSON NOT NULL,
    meta_seo JSON,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT pages_slug_key UNIQUE (slug),
    CONSTRAINT pages_status_check CHECK (status IN ('draft', 'review', 'published')),
    CONSTRAINT fk_pages_author FOREIGN KEY (author_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE navigation_menus (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(100) NOT NULL,
    CONSTRAINT navigation_menus_slug_key UNIQUE (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE navigation_items (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    menu_id INT NOT NULL,
    parent_id INT,
    title VARCHAR(150) NOT NULL,
    url VARCHAR(255) NOT NULL,
    order_index INT DEFAULT 0,
    target VARCHAR(20) DEFAULT '_self',
    CONSTRAINT fk_nav_items_menu FOREIGN KEY (menu_id) REFERENCES navigation_menus(id) ON DELETE CASCADE,
    CONSTRAINT fk_nav_items_parent FOREIGN KEY (parent_id) REFERENCES navigation_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Audit Trail criptográfico (append-only, hash encadenado SHA-256)
-- actor_id sin FK a propósito: borrar un usuario no debe alterar el log.
-- ---------------------------------------------------------------------------
CREATE TABLE audit_logs (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(100) NOT NULL,
    entity_id VARCHAR(100) NOT NULL,
    diff_payload JSON,
    ip_address VARCHAR(45) NOT NULL,
    user_agent TEXT,
    previous_hash VARCHAR(64),
    current_hash VARCHAR(64) NOT NULL,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT audit_logs_current_hash_key UNIQUE (current_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Append-only en la propia BD. Opcional: con binlog activo y sin SUPER (habitual en MySQL 8)
-- el servidor no deja crear triggers; la cadena de hashes sigue detectando cualquier cambio
-- y el Escritorio avisa de que falta esta protección.
DELIMITER $$
-- kalyx:optional
CREATE TRIGGER trg_audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs es append-only: UPDATE no permitido';
END$$
-- kalyx:optional
CREATE TRIGGER trg_audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs es append-only: DELETE no permitido';
END$$
DELIMITER ;

-- ---------------------------------------------------------------------------
-- Índices (los UNIQUE ya crean su propio índice). Sin equivalente al GIN de JSONB.
-- ---------------------------------------------------------------------------
CREATE INDEX idx_pages_status ON pages(status);
CREATE INDEX idx_nav_items_tree ON navigation_items(menu_id, parent_id, order_index);
CREATE INDEX idx_audit_entity ON audit_logs(entity_type, entity_id);
CREATE INDEX idx_audit_actor ON audit_logs(actor_id, created_at);
