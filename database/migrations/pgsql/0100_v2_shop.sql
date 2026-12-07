-- KALYX CMS - Schema v2 · 0100: comercio (catálogo, tienda, pedidos con pago manual y membresías)
-- Diseño: docs/diseno/comercio.md (C14) · ADR-0051 a ADR-0054.
--
-- Sustituye al borrador 0100_v2_commercial_schema (nunca aplicado). Las tablas existen aunque los
-- módulos catalog, shop y membership estén desactivados: activar un módulo no exige migrar.
--
-- Convenciones:
--   * importes: enteros en la unidad menor (céntimos), sufijo _minor; nunca NUMERIC ni float (C4);
--   * IVA: puntos básicos, sufijo _bp (2100 = 21 %) (C5);
--   * plazos que se comparan con «ahora» (caducidades): segundos Unix en BIGINT, como
--     password_resets, para compararlos igual en los tres motores sin depender de la zona horaria;
--   * locale: '' = idioma principal del sitio, como pages (ADR-0043). Los textos del catálogo van
--     en tablas *_translations desde la v2.0 (Q3): la v2.1 solo añade la edición por idioma.

-- ---------------------------------------------------------------------------
-- Clientes (C3)
-- ---------------------------------------------------------------------------
-- Correo verificado: los clientes no pueden comprar hasta verificarlo. Las cuentas que ya existen
-- (el equipo) se dan por verificadas.
ALTER TABLE users ADD COLUMN email_verified_at TIMESTAMP WITH TIME ZONE;
UPDATE users SET email_verified_at = CURRENT_TIMESTAMP;

-- Enlace de verificación: uno activo por cuenta y solo el SHA-256 del token (como password_resets).
CREATE TABLE email_verifications (
    user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    token_hash CHAR(64) NOT NULL UNIQUE CHECK (token_hash ~ '^[0-9a-f]{64}$'),
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE customer_addresses (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    label VARCHAR(60) NOT NULL DEFAULT '',
    full_name VARCHAR(160) NOT NULL,
    company VARCHAR(160) NOT NULL DEFAULT '',
    tax_id VARCHAR(32) NOT NULL DEFAULT '',
    line1 VARCHAR(200) NOT NULL,
    line2 VARCHAR(200) NOT NULL DEFAULT '',
    city VARCHAR(100) NOT NULL,
    postal_code VARCHAR(16) NOT NULL,
    region VARCHAR(100) NOT NULL DEFAULT '',
    country CHAR(2) NOT NULL CHECK (country ~ '^[A-Z]{2}$'),
    phone VARCHAR(32) NOT NULL DEFAULT '',
    is_default_shipping BOOLEAN NOT NULL DEFAULT FALSE,
    is_default_billing BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_customer_addresses_user ON customer_addresses(user_id);
CREATE TRIGGER trg_customer_addresses_updated_at BEFORE UPDATE ON customer_addresses
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- ---------------------------------------------------------------------------
-- Catálogo (C7)
-- ---------------------------------------------------------------------------
-- Árbol de categorías. Una categoría con hijas no se puede borrar (RESTRICT): primero se mueven.
CREATE TABLE product_categories (
    id SERIAL PRIMARY KEY,
    parent_id INTEGER REFERENCES product_categories(id) ON DELETE RESTRICT,
    position INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_product_categories_parent CHECK (parent_id IS NULL OR parent_id <> id)
);

CREATE INDEX idx_product_categories_parent ON product_categories(parent_id);

CREATE TABLE category_translations (
    category_id INTEGER NOT NULL REFERENCES product_categories(id) ON DELETE CASCADE,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (category_id, locale),
    CONSTRAINT uq_category_translations_slug UNIQUE (locale, slug),
    CONSTRAINT ck_category_translations_locale CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_category_translations_slug CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$')
);

CREATE TABLE products (
    id BIGSERIAL PRIMARY KEY,
    kind VARCHAR(10) NOT NULL DEFAULT 'physical' CHECK (kind IN ('physical', 'digital')),
    tax_rate_bp INTEGER NOT NULL DEFAULT 2100 CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    is_published BOOLEAN NOT NULL DEFAULT FALSE,
    is_featured BOOLEAN NOT NULL DEFAULT FALSE,
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    updated_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_products_published ON products(is_published, is_featured);
CREATE TRIGGER trg_products_updated_at BEFORE UPDATE ON products
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- Textos del producto por idioma. description es HTML ya saneado; meta_seo como en pages.
CREATE TABLE product_translations (
    product_id BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    title VARCHAR(200) NOT NULL,
    slug VARCHAR(160) NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    meta_seo JSONB NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(meta_seo) = 'object'),
    PRIMARY KEY (product_id, locale),
    CONSTRAINT uq_product_translations_slug UNIQUE (locale, slug),
    CONSTRAINT ck_product_translations_locale CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_product_translations_slug CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$')
);

-- Todo producto tiene al menos una variante (el caso sencillo: una sola, sin nombre).
-- stock NULL = sin límite. Peso y medidas del paquete para los transportistas (C10b, ADR-0054).
CREATE TABLE product_variants (
    id BIGSERIAL PRIMARY KEY,
    product_id BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    sku VARCHAR(64) NOT NULL UNIQUE CHECK (sku ~ '^[A-Za-z0-9][A-Za-z0-9._-]*$'),
    name VARCHAR(120) NOT NULL DEFAULT '',
    attributes JSONB NOT NULL DEFAULT '{}'::jsonb CHECK (jsonb_typeof(attributes) = 'object'),
    price_minor BIGINT NOT NULL CHECK (price_minor >= 0),
    compare_at_minor BIGINT,
    stock INTEGER CHECK (stock IS NULL OR stock >= 0),
    weight_g INTEGER CHECK (weight_g IS NULL OR weight_g > 0),
    length_mm INTEGER CHECK (length_mm IS NULL OR length_mm > 0),
    width_mm INTEGER CHECK (width_mm IS NULL OR width_mm > 0),
    height_mm INTEGER CHECK (height_mm IS NULL OR height_mm > 0),
    position INTEGER NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_product_variants_compare CHECK (compare_at_minor IS NULL OR compare_at_minor > price_minor)
);

CREATE INDEX idx_product_variants_product ON product_variants(product_id, position);
CREATE TRIGGER trg_product_variants_updated_at BEFORE UPDATE ON product_variants
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

CREATE TABLE product_category (
    product_id BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    category_id INTEGER NOT NULL REFERENCES product_categories(id) ON DELETE CASCADE,
    PRIMARY KEY (product_id, category_id)
);

CREATE INDEX idx_product_category_category ON product_category(category_id);

CREATE TABLE product_media (
    product_id BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    media_id BIGINT NOT NULL REFERENCES media(id) ON DELETE CASCADE,
    position INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (product_id, media_id)
);

CREATE INDEX idx_product_media_media ON product_media(media_id);

-- Archivo de un producto digital, en storage/app/downloads/ con un nombre UUID (C11b).
CREATE TABLE product_downloads (
    id BIGSERIAL PRIMARY KEY,
    variant_id BIGINT NOT NULL REFERENCES product_variants(id) ON DELETE CASCADE,
    storage_name CHAR(36) NOT NULL UNIQUE CHECK (storage_name ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    mime VARCHAR(100) NOT NULL,
    bytes BIGINT NOT NULL CHECK (bytes >= 0),
    sha256 CHAR(64) NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_product_downloads_variant ON product_downloads(variant_id);

-- ---------------------------------------------------------------------------
-- Envíos (C10, C10b)
-- ---------------------------------------------------------------------------
CREATE TABLE shipping_boxes (
    id SERIAL PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    inner_length_mm INTEGER NOT NULL CHECK (inner_length_mm > 0),
    inner_width_mm INTEGER NOT NULL CHECK (inner_width_mm > 0),
    inner_height_mm INTEGER NOT NULL CHECK (inner_height_mm > 0),
    empty_weight_g INTEGER NOT NULL DEFAULT 0 CHECK (empty_weight_g >= 0),
    max_weight_g INTEGER NOT NULL CHECK (max_weight_g > 0),
    position INTEGER NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE
);

-- provider: 'flat' en la v2.0; los transportistas (v2.x) registran el suyo. countries: lista de
-- códigos ISO; vacía = todos.
CREATE TABLE shipping_methods (
    id SERIAL PRIMARY KEY,
    provider VARCHAR(40) NOT NULL DEFAULT 'flat' CHECK (provider ~ '^[a-z][a-z0-9-]{0,39}$'),
    service_code VARCHAR(60) NOT NULL DEFAULT '',
    name VARCHAR(120) NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    price_minor BIGINT NOT NULL DEFAULT 0 CHECK (price_minor >= 0),
    free_from_minor BIGINT CHECK (free_from_minor IS NULL OR free_from_minor >= 0),
    max_weight_g INTEGER CHECK (max_weight_g IS NULL OR max_weight_g > 0),
    countries JSONB NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(countries) = 'array'),
    is_pickup BOOLEAN NOT NULL DEFAULT FALSE,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    position INTEGER NOT NULL DEFAULT 0
);

-- ---------------------------------------------------------------------------
-- Membresías (C12) · antes que los pedidos: una línea puede ser un plan
-- ---------------------------------------------------------------------------
CREATE TABLE membership_plans (
    id SERIAL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
    description TEXT NOT NULL DEFAULT '',
    price_minor BIGINT NOT NULL DEFAULT 0 CHECK (price_minor >= 0),
    tax_rate_bp INTEGER NOT NULL DEFAULT 2100 CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    duration_days INTEGER CHECK (duration_days IS NULL OR duration_days > 0),
    is_free BOOLEAN NOT NULL DEFAULT FALSE,
    is_on_sale BOOLEAN NOT NULL DEFAULT FALSE,
    position INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_membership_plans_free CHECK (NOT is_free OR price_minor = 0)
);

CREATE TRIGGER trg_membership_plans_updated_at BEFORE UPDATE ON membership_plans
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- ---------------------------------------------------------------------------
-- Pedidos (C9, C11)
-- ---------------------------------------------------------------------------
-- Direcciones y envío son una «foto» JSON del momento de la compra (no cambian si el cliente edita
-- sus direcciones). customer_email también: el pedido sobrevive a la anonimización de la cuenta.
CREATE TABLE orders (
    id BIGSERIAL PRIMARY KEY,
    reference VARCHAR(20) NOT NULL UNIQUE CHECK (reference ~ '^REF-[0-9]{8}-[A-Z0-9]{4}$'),
    user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '' CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    status VARCHAR(20) NOT NULL DEFAULT 'pending_payment'
        CHECK (status IN ('pending_payment', 'receipt_submitted', 'payment_verified', 'completed', 'cancelled', 'refunded')),
    currency CHAR(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    subtotal_minor BIGINT NOT NULL CHECK (subtotal_minor >= 0),
    shipping_minor BIGINT NOT NULL DEFAULT 0 CHECK (shipping_minor >= 0),
    tax_minor BIGINT NOT NULL CHECK (tax_minor >= 0),
    total_minor BIGINT NOT NULL CHECK (total_minor >= 0),
    payment_method VARCHAR(20) NOT NULL CHECK (payment_method IN ('transfer', 'bizum')),
    customer_email VARCHAR(255) NOT NULL,
    billing_address JSONB NOT NULL CHECK (jsonb_typeof(billing_address) = 'object'),
    shipping_address JSONB CHECK (shipping_address IS NULL OR jsonb_typeof(shipping_address) = 'object'),
    shipping JSONB CHECK (shipping IS NULL OR jsonb_typeof(shipping) = 'object'),
    customer_note TEXT NOT NULL DEFAULT '',
    internal_note TEXT NOT NULL DEFAULT '',
    tracking VARCHAR(120) NOT NULL DEFAULT '',
    expires_at BIGINT,
    terms_accepted_at TIMESTAMP WITH TIME ZONE NOT NULL,
    terms_version VARCHAR(40) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_orders_user ON orders(user_id, created_at);
CREATE INDEX idx_orders_status ON orders(status, expires_at);
CREATE TRIGGER trg_orders_updated_at BEFORE UPDATE ON orders
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

-- «Foto» de cada línea: la variante o el plan pueden cambiar o borrarse después (SET NULL).
CREATE TABLE order_items (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    kind VARCHAR(10) NOT NULL CHECK (kind IN ('product', 'plan')),
    variant_id BIGINT REFERENCES product_variants(id) ON DELETE SET NULL,
    plan_id INTEGER REFERENCES membership_plans(id) ON DELETE SET NULL,
    sku VARCHAR(64) NOT NULL DEFAULT '',
    title VARCHAR(200) NOT NULL,
    variant_name VARCHAR(120) NOT NULL DEFAULT '',
    is_digital BOOLEAN NOT NULL DEFAULT FALSE,
    unit_price_minor BIGINT NOT NULL CHECK (unit_price_minor >= 0),
    tax_rate_bp INTEGER NOT NULL CHECK (tax_rate_bp BETWEEN 0 AND 10000),
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    total_minor BIGINT NOT NULL CHECK (total_minor >= 0),
    CONSTRAINT ck_order_items_kind CHECK ((kind = 'product' AND plan_id IS NULL) OR (kind = 'plan' AND variant_id IS NULL))
);

CREATE INDEX idx_order_items_order ON order_items(order_id);

CREATE TABLE order_events (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    from_status VARCHAR(20),
    to_status VARCHAR(20) NOT NULL,
    actor_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    note TEXT NOT NULL DEFAULT '',
    visible_to_customer BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_order_events_order ON order_events(order_id, id);

-- Comprobantes: en storage/app/receipts/ con un nombre UUID; nunca en public/ (ADR-0052).
CREATE TABLE order_receipts (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    storage_name CHAR(36) NOT NULL UNIQUE CHECK (storage_name ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'),
    original_name VARCHAR(255) NOT NULL DEFAULT '',
    mime VARCHAR(40) NOT NULL CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
    bytes BIGINT NOT NULL CHECK (bytes > 0),
    sha256 CHAR(64) NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    status VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'accepted', 'rejected')),
    uploaded_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    reviewed_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    reviewed_at TIMESTAMP WITH TIME ZONE,
    reason TEXT NOT NULL DEFAULT '',
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_order_receipts_order ON order_receipts(order_id);

-- Descargas de los productos digitales de una línea pagada (límite en los ajustes).
CREATE TABLE order_downloads (
    order_item_id BIGINT PRIMARY KEY REFERENCES order_items(id) ON DELETE CASCADE,
    downloads INTEGER NOT NULL DEFAULT 0 CHECK (downloads >= 0),
    last_download_at TIMESTAMP WITH TIME ZONE
);

-- ---------------------------------------------------------------------------
-- Membresías de cada cuenta (C12)
-- ---------------------------------------------------------------------------
-- starts_at / expires_at en segundos Unix (expires_at NULL = sin caducidad). Un plan con
-- membresías no se puede borrar (RESTRICT): se retira de la venta.
CREATE TABLE user_memberships (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    plan_id INTEGER NOT NULL REFERENCES membership_plans(id) ON DELETE RESTRICT,
    order_id BIGINT REFERENCES orders(id) ON DELETE SET NULL,
    starts_at BIGINT NOT NULL,
    expires_at BIGINT,
    status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'expired', 'revoked')),
    source VARCHAR(10) NOT NULL CHECK (source IN ('purchase', 'manual', 'free')),
    created_by BIGINT REFERENCES users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ck_user_memberships_dates CHECK (expires_at IS NULL OR expires_at > starts_at)
);

CREATE INDEX idx_user_memberships_user ON user_memberships(user_id, status);
CREATE INDEX idx_user_memberships_expiry ON user_memberships(status, expires_at);
CREATE TRIGGER trg_user_memberships_updated_at BEFORE UPDATE ON user_memberships
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();
