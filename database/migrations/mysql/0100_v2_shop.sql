-- KALYX CMS - Schema v2 · 0100: comercio · MySQL 8.0+ / MariaDB 10.6+
-- Equivale a pgsql/0100_v2_shop.sql (diseño docs/diseno/comercio.md, C14; ADR-0051 a ADR-0054).
-- Diferencias con PostgreSQL:
--   * JSON con CHECK de JSON_TYPE y TEXT con DEFAULT ('') (expresión), como en 0004;
--   * sin CHECK parent_id <> id (MySQL no admite CHECK sobre una columna AUTO_INCREMENT): lo
--     comprueba la aplicación;
--   * ck_order_items_kind va en triggers: MySQL no admite CHECK sobre columnas con ON DELETE SET NULL.

-- ---------------------------------------------------------------------------
-- Clientes (C3)
-- ---------------------------------------------------------------------------
ALTER TABLE users ADD COLUMN email_verified_at DATETIME(6) NULL;
UPDATE users SET email_verified_at = CURRENT_TIMESTAMP(6);

CREATE TABLE email_verifications (
    user_id BIGINT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT uq_email_verifications_token UNIQUE (token_hash),
    CONSTRAINT ck_email_verifications_token CHECK (token_hash REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT fk_email_verifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE customer_addresses (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    label VARCHAR(60) NOT NULL DEFAULT '',
    full_name VARCHAR(160) NOT NULL,
    company VARCHAR(160) NOT NULL DEFAULT '',
    tax_id VARCHAR(32) NOT NULL DEFAULT '',
    line1 VARCHAR(200) NOT NULL,
    line2 VARCHAR(200) NOT NULL DEFAULT '',
    city VARCHAR(100) NOT NULL,
    postal_code VARCHAR(16) NOT NULL,
    region VARCHAR(100) NOT NULL DEFAULT '',
    country CHAR(2) NOT NULL,
    phone VARCHAR(32) NOT NULL DEFAULT '',
    is_default_shipping BOOLEAN NOT NULL DEFAULT FALSE,
    is_default_billing BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT ck_customer_addresses_country CHECK (country REGEXP '^[A-Z]{2}$'),
    CONSTRAINT fk_customer_addresses_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Catálogo (C7)
-- ---------------------------------------------------------------------------
CREATE TABLE product_categories (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    parent_id INT NULL,
    position INT NOT NULL DEFAULT 0,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_product_categories_parent FOREIGN KEY (parent_id) REFERENCES product_categories(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE category_translations (
    category_id INT NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    description TEXT NOT NULL DEFAULT (''),
    PRIMARY KEY (category_id, locale),
    CONSTRAINT uq_category_translations_slug UNIQUE (locale, slug),
    CONSTRAINT ck_category_translations_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_category_translations_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
    CONSTRAINT fk_category_translations_category FOREIGN KEY (category_id) REFERENCES product_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE products (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL DEFAULT 'physical',
    tax_rate_bp INT NOT NULL DEFAULT 2100,
    is_published BOOLEAN NOT NULL DEFAULT FALSE,
    is_featured BOOLEAN NOT NULL DEFAULT FALSE,
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT ck_products_kind CHECK (kind IN ('physical', 'digital')),
    CONSTRAINT ck_products_tax CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    CONSTRAINT fk_products_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_products_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_products_published ON products(is_published, is_featured);

CREATE TABLE product_translations (
    product_id BIGINT NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    title VARCHAR(200) NOT NULL,
    slug VARCHAR(160) NOT NULL,
    description TEXT NOT NULL DEFAULT (''),
    meta_seo JSON NOT NULL DEFAULT (JSON_OBJECT()),
    PRIMARY KEY (product_id, locale),
    CONSTRAINT uq_product_translations_slug UNIQUE (locale, slug),
    CONSTRAINT ck_product_translations_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_product_translations_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
    CONSTRAINT ck_product_translations_meta CHECK (JSON_TYPE(meta_seo) = 'OBJECT'),
    CONSTRAINT fk_product_translations_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE product_variants (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id BIGINT NOT NULL,
    sku VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL DEFAULT '',
    attributes JSON NOT NULL DEFAULT (JSON_OBJECT()),
    price_minor BIGINT NOT NULL,
    compare_at_minor BIGINT NULL,
    stock INT NULL,
    weight_g INT NULL,
    length_mm INT NULL,
    width_mm INT NULL,
    height_mm INT NULL,
    position INT NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT product_variants_sku_key UNIQUE (sku),
    CONSTRAINT ck_product_variants_sku CHECK (sku REGEXP '^[A-Za-z0-9][A-Za-z0-9._-]*$'),
    CONSTRAINT ck_product_variants_attributes CHECK (JSON_TYPE(attributes) = 'OBJECT'),
    CONSTRAINT ck_product_variants_price CHECK (price_minor >= 0),
    CONSTRAINT ck_product_variants_compare CHECK (compare_at_minor IS NULL OR compare_at_minor > price_minor),
    CONSTRAINT ck_product_variants_stock CHECK (stock IS NULL OR stock >= 0),
    CONSTRAINT ck_product_variants_weight CHECK (weight_g IS NULL OR weight_g > 0),
    CONSTRAINT ck_product_variants_dims CHECK ((length_mm IS NULL OR length_mm > 0) AND (width_mm IS NULL OR width_mm > 0) AND (height_mm IS NULL OR height_mm > 0)),
    CONSTRAINT fk_product_variants_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_product_variants_product ON product_variants(product_id, position);

CREATE TABLE product_category (
    product_id BIGINT NOT NULL,
    category_id INT NOT NULL,
    PRIMARY KEY (product_id, category_id),
    CONSTRAINT fk_product_category_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_product_category_category FOREIGN KEY (category_id) REFERENCES product_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_product_category_category ON product_category(category_id);

CREATE TABLE product_media (
    product_id BIGINT NOT NULL,
    media_id BIGINT NOT NULL,
    position INT NOT NULL DEFAULT 0,
    PRIMARY KEY (product_id, media_id),
    CONSTRAINT fk_product_media_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT fk_product_media_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_product_media_media ON product_media(media_id);

CREATE TABLE product_downloads (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    variant_id BIGINT NOT NULL,
    storage_name CHAR(36) NOT NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    mime VARCHAR(100) NOT NULL,
    bytes BIGINT NOT NULL,
    sha256 CHAR(64) NOT NULL,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT product_downloads_storage_name_key UNIQUE (storage_name),
    CONSTRAINT ck_product_downloads_storage CHECK (storage_name REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
    CONSTRAINT ck_product_downloads_bytes CHECK (bytes >= 0),
    CONSTRAINT ck_product_downloads_sha CHECK (sha256 REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT fk_product_downloads_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Envíos (C10, C10b)
-- ---------------------------------------------------------------------------
CREATE TABLE shipping_boxes (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    inner_length_mm INT NOT NULL,
    inner_width_mm INT NOT NULL,
    inner_height_mm INT NOT NULL,
    empty_weight_g INT NOT NULL DEFAULT 0,
    max_weight_g INT NOT NULL,
    position INT NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    CONSTRAINT ck_shipping_boxes_dims CHECK (inner_length_mm > 0 AND inner_width_mm > 0 AND inner_height_mm > 0),
    CONSTRAINT ck_shipping_boxes_weight CHECK (empty_weight_g >= 0 AND max_weight_g > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE shipping_methods (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    provider VARCHAR(40) NOT NULL DEFAULT 'flat',
    service_code VARCHAR(60) NOT NULL DEFAULT '',
    name VARCHAR(120) NOT NULL,
    description TEXT NOT NULL DEFAULT (''),
    price_minor BIGINT NOT NULL DEFAULT 0,
    free_from_minor BIGINT NULL,
    max_weight_g INT NULL,
    countries JSON NOT NULL DEFAULT (JSON_ARRAY()),
    is_pickup BOOLEAN NOT NULL DEFAULT FALSE,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    position INT NOT NULL DEFAULT 0,
    CONSTRAINT ck_shipping_methods_provider CHECK (provider REGEXP '^[a-z][a-z0-9-]{0,39}$'),
    CONSTRAINT ck_shipping_methods_price CHECK (price_minor >= 0 AND (free_from_minor IS NULL OR free_from_minor >= 0)),
    CONSTRAINT ck_shipping_methods_weight CHECK (max_weight_g IS NULL OR max_weight_g > 0),
    CONSTRAINT ck_shipping_methods_countries CHECK (JSON_TYPE(countries) = 'ARRAY')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Membresías (C12)
-- ---------------------------------------------------------------------------
CREATE TABLE membership_plans (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    description TEXT NOT NULL DEFAULT (''),
    price_minor BIGINT NOT NULL DEFAULT 0,
    tax_rate_bp INT NOT NULL DEFAULT 2100,
    duration_days INT NULL,
    is_free BOOLEAN NOT NULL DEFAULT FALSE,
    is_on_sale BOOLEAN NOT NULL DEFAULT FALSE,
    position INT NOT NULL DEFAULT 0,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT membership_plans_slug_key UNIQUE (slug),
    CONSTRAINT ck_membership_plans_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
    CONSTRAINT ck_membership_plans_price CHECK (price_minor >= 0),
    CONSTRAINT ck_membership_plans_tax CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    CONSTRAINT ck_membership_plans_duration CHECK (duration_days IS NULL OR duration_days > 0),
    CONSTRAINT ck_membership_plans_free CHECK (NOT is_free OR price_minor = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Pedidos (C9, C11)
-- ---------------------------------------------------------------------------
CREATE TABLE orders (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reference VARCHAR(20) NOT NULL,
    user_id BIGINT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL DEFAULT 'pending_payment',
    currency CHAR(3) NOT NULL,
    subtotal_minor BIGINT NOT NULL,
    shipping_minor BIGINT NOT NULL DEFAULT 0,
    tax_minor BIGINT NOT NULL,
    total_minor BIGINT NOT NULL,
    payment_method VARCHAR(20) NOT NULL,
    customer_email VARCHAR(255) NOT NULL,
    billing_address JSON NOT NULL,
    shipping_address JSON NULL,
    shipping JSON NULL,
    customer_note TEXT NOT NULL DEFAULT (''),
    internal_note TEXT NOT NULL DEFAULT (''),
    tracking VARCHAR(120) NOT NULL DEFAULT '',
    expires_at BIGINT NULL,
    terms_accepted_at DATETIME(6) NOT NULL,
    terms_version VARCHAR(40) NOT NULL,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT orders_reference_key UNIQUE (reference),
    CONSTRAINT ck_orders_reference CHECK (reference REGEXP '^REF-[0-9]{8}-[A-Z0-9]{4}$'),
    CONSTRAINT ck_orders_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_orders_status CHECK (status IN ('pending_payment', 'receipt_submitted', 'payment_verified', 'completed', 'cancelled', 'refunded')),
    CONSTRAINT ck_orders_currency CHECK (currency REGEXP '^[A-Z]{3}$'),
    CONSTRAINT ck_orders_amounts CHECK (subtotal_minor >= 0 AND shipping_minor >= 0 AND tax_minor >= 0 AND total_minor >= 0),
    CONSTRAINT ck_orders_payment CHECK (payment_method IN ('transfer', 'bizum')),
    CONSTRAINT ck_orders_billing CHECK (JSON_TYPE(billing_address) = 'OBJECT'),
    CONSTRAINT ck_orders_shipping_address CHECK (shipping_address IS NULL OR JSON_TYPE(shipping_address) = 'OBJECT'),
    CONSTRAINT ck_orders_shipping CHECK (shipping IS NULL OR JSON_TYPE(shipping) = 'OBJECT'),
    CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_orders_user ON orders(user_id, created_at);
CREATE INDEX idx_orders_status ON orders(status, expires_at);

CREATE TABLE order_items (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    kind VARCHAR(10) NOT NULL,
    variant_id BIGINT NULL,
    plan_id INT NULL,
    sku VARCHAR(64) NOT NULL DEFAULT '',
    title VARCHAR(200) NOT NULL,
    variant_name VARCHAR(120) NOT NULL DEFAULT '',
    is_digital BOOLEAN NOT NULL DEFAULT FALSE,
    unit_price_minor BIGINT NOT NULL,
    tax_rate_bp INT NOT NULL,
    quantity INT NOT NULL,
    total_minor BIGINT NOT NULL,
    CONSTRAINT ck_order_items_kind_value CHECK (kind IN ('product', 'plan')),
    CONSTRAINT ck_order_items_amounts CHECK (unit_price_minor >= 0 AND total_minor >= 0 AND quantity > 0),
    CONSTRAINT ck_order_items_tax CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_items_variant FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE SET NULL,
    CONSTRAINT fk_order_items_plan FOREIGN KEY (plan_id) REFERENCES membership_plans(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_order_items_order ON order_items(order_id);

-- Una línea de producto no lleva plan y una de plan no lleva variante (ck_order_items_kind en
-- PostgreSQL). Triggers opcionales, como los de media_usages; la aplicación siempre lo cumple.
DELIMITER $$
-- kalyx:optional
CREATE TRIGGER trg_order_items_kind_ins BEFORE INSERT ON order_items FOR EACH ROW
BEGIN
    IF (NEW.kind = 'product' AND NEW.plan_id IS NOT NULL) OR (NEW.kind = 'plan' AND NEW.variant_id IS NOT NULL) THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'ck_order_items_kind';
    END IF;
END$$
-- kalyx:optional
CREATE TRIGGER trg_order_items_kind_upd BEFORE UPDATE ON order_items FOR EACH ROW
BEGIN
    IF (NEW.kind = 'product' AND NEW.plan_id IS NOT NULL) OR (NEW.kind = 'plan' AND NEW.variant_id IS NOT NULL) THEN
        SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'ck_order_items_kind';
    END IF;
END$$
DELIMITER ;

CREATE TABLE order_events (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    from_status VARCHAR(20) NULL,
    to_status VARCHAR(20) NOT NULL,
    actor_id BIGINT NULL,
    note TEXT NOT NULL DEFAULT (''),
    visible_to_customer BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_order_events_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_events_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_order_events_order ON order_events(order_id, id);

CREATE TABLE order_receipts (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    storage_name CHAR(36) NOT NULL,
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    mime VARCHAR(40) NOT NULL,
    bytes BIGINT NOT NULL,
    sha256 CHAR(64) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    uploaded_by BIGINT NULL,
    reviewed_by BIGINT NULL,
    reviewed_at DATETIME(6) NULL,
    reason TEXT NOT NULL DEFAULT (''),
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT order_receipts_storage_name_key UNIQUE (storage_name),
    CONSTRAINT ck_order_receipts_storage CHECK (storage_name REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
    CONSTRAINT ck_order_receipts_mime CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
    CONSTRAINT ck_order_receipts_bytes CHECK (bytes > 0),
    CONSTRAINT ck_order_receipts_sha CHECK (sha256 REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_order_receipts_status CHECK (status IN ('pending', 'accepted', 'rejected')),
    CONSTRAINT fk_order_receipts_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_receipts_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_order_receipts_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_order_receipts_order ON order_receipts(order_id);

CREATE TABLE order_downloads (
    order_item_id BIGINT PRIMARY KEY,
    downloads INT NOT NULL DEFAULT 0,
    last_download_at DATETIME(6) NULL,
    CONSTRAINT ck_order_downloads_count CHECK (downloads >= 0),
    CONSTRAINT fk_order_downloads_item FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Membresías de cada cuenta (C12)
-- ---------------------------------------------------------------------------
CREATE TABLE user_memberships (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    plan_id INT NOT NULL,
    order_id BIGINT NULL,
    starts_at BIGINT NOT NULL,
    expires_at BIGINT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'active',
    source VARCHAR(10) NOT NULL,
    created_by BIGINT NULL,
    created_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT ck_user_memberships_status CHECK (status IN ('active', 'expired', 'revoked')),
    CONSTRAINT ck_user_memberships_source CHECK (source IN ('purchase', 'manual', 'free')),
    CONSTRAINT ck_user_memberships_dates CHECK (expires_at IS NULL OR expires_at > starts_at),
    CONSTRAINT fk_user_memberships_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_memberships_plan FOREIGN KEY (plan_id) REFERENCES membership_plans(id) ON DELETE RESTRICT,
    CONSTRAINT fk_user_memberships_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_user_memberships_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_user_memberships_user ON user_memberships(user_id, status);
CREATE INDEX idx_user_memberships_expiry ON user_memberships(status, expires_at);
