-- KALYX CMS - Schema v3 · 0207 (MySQL/MariaDB): módulo opcional «Tickets» (V3-e1). Misma estructura que pgsql/0207.

CREATE TABLE tickets (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    subject VARCHAR(200) NOT NULL,
    category VARCHAR(12) NOT NULL,
    order_id BIGINT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    priority VARCHAR(8) NOT NULL DEFAULT 'normal',
    assigned_to BIGINT NULL,
    source VARCHAR(8) NOT NULL DEFAULT 'site',
    locale VARCHAR(10) NOT NULL DEFAULT '',
    waiting_since TIMESTAMP NULL,
    reminded_at TIMESTAMP NULL,
    closed_at TIMESTAMP NULL,
    last_message_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_tickets_category CHECK (category IN ('account', 'downloads', 'products', 'shipping', 'other')),
    CONSTRAINT ck_tickets_status CHECK (status IN ('open', 'in_progress', 'waiting_customer', 'closed')),
    CONSTRAINT ck_tickets_priority CHECK (priority IN ('low', 'normal', 'high', 'urgent')),
    CONSTRAINT ck_tickets_source CHECK (source IN ('site', 'agent')),
    CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_tickets_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_tickets_assigned FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX tickets_user_idx ON tickets (user_id, last_message_at);
CREATE INDEX tickets_status_idx ON tickets (status, last_message_at);
CREATE INDEX tickets_assigned_idx ON tickets (assigned_to);

CREATE TABLE ticket_messages (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT NOT NULL,
    author_id BIGINT NULL,
    author_type VARCHAR(8) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    is_internal BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_ticket_messages_author CHECK (author_type IN ('customer', 'staff', 'system')),
    CONSTRAINT fk_ticket_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_messages_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX ticket_messages_ticket_idx ON ticket_messages (ticket_id, id);

CREATE TABLE ticket_attachments (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT NOT NULL,
    message_id BIGINT NOT NULL,
    storage_name CHAR(36) NOT NULL,
    original_name VARCHAR(120) NOT NULL,
    mime VARCHAR(40) NOT NULL,
    bytes INT NOT NULL,
    sha256 CHAR(64) NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_ticket_attachments_storage UNIQUE (storage_name),
    CONSTRAINT ck_ticket_attachments_mime CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
    CONSTRAINT ck_ticket_attachments_bytes CHECK (bytes > 0),
    CONSTRAINT fk_ticket_attachments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_attachments_message FOREIGN KEY (message_id) REFERENCES ticket_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE INDEX ticket_attachments_message_idx ON ticket_attachments (message_id);
