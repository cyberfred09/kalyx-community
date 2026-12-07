-- KALYX CMS - Schema v3 · 0207: módulo opcional «Tickets» (V3-e1). Diseño: docs/diseno/v3-agentes-ia.md
-- (A6, R21–R26). Como las tablas del comercio, están en el núcleo aunque el módulo esté apagado.

-- 1. Tickets: siempre de una cuenta de cliente (R22). conversation_id llega con el nivel 2 (V3-e2).
CREATE TABLE tickets (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    subject VARCHAR(200) NOT NULL,
    category VARCHAR(12) NOT NULL CHECK (category IN ('account', 'downloads', 'products', 'shipping', 'other')),
    order_id BIGINT REFERENCES orders(id) ON DELETE SET NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'in_progress', 'waiting_customer', 'closed')),
    priority VARCHAR(8) NOT NULL DEFAULT 'normal' CHECK (priority IN ('low', 'normal', 'high', 'urgent')),
    assigned_to BIGINT REFERENCES users(id) ON DELETE SET NULL,
    source VARCHAR(8) NOT NULL DEFAULT 'site' CHECK (source IN ('site', 'agent')),
    locale VARCHAR(10) NOT NULL DEFAULT '',
    waiting_since TIMESTAMP WITH TIME ZONE,
    reminded_at TIMESTAMP WITH TIME ZONE,
    closed_at TIMESTAMP WITH TIME ZONE,
    last_message_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX tickets_user_idx ON tickets (user_id, last_message_at);
CREATE INDEX tickets_status_idx ON tickets (status, last_message_at);
CREATE INDEX tickets_assigned_idx ON tickets (assigned_to);

-- 2. Mensajes del cliente, del equipo (con notas internas que el cliente no ve) y del sistema.
CREATE TABLE ticket_messages (
    id BIGSERIAL PRIMARY KEY,
    ticket_id BIGINT NOT NULL REFERENCES tickets(id) ON DELETE CASCADE,
    author_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    author_type VARCHAR(8) NOT NULL CHECK (author_type IN ('customer', 'staff', 'system')),
    body TEXT NOT NULL,
    is_internal BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX ticket_messages_ticket_idx ON ticket_messages (ticket_id, id);

-- 3. Adjuntos (R23): validados con SafeAttachment y guardados en storage/app/tickets/{uuid} (0600).
CREATE TABLE ticket_attachments (
    id BIGSERIAL PRIMARY KEY,
    ticket_id BIGINT NOT NULL REFERENCES tickets(id) ON DELETE CASCADE,
    message_id BIGINT NOT NULL REFERENCES ticket_messages(id) ON DELETE CASCADE,
    storage_name CHAR(36) NOT NULL UNIQUE CHECK (storage_name ~ '^[0-9a-f-]{36}$'),
    original_name VARCHAR(120) NOT NULL,
    mime VARCHAR(40) NOT NULL CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
    bytes INTEGER NOT NULL CHECK (bytes > 0),
    sha256 CHAR(64) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX ticket_attachments_message_idx ON ticket_attachments (message_id);
