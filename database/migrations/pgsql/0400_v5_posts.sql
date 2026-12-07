-- KALYX CMS - Schema v5 · 0400: entradas y noticias (V5-a). Diseño: docs/diseno/v5-entradas-noticias-community.md (B1–B3, B8).
-- Un motor común para los módulos «blog» (kind = 'post') y «news» (kind = 'news'). Sin datos iniciales.

CREATE TABLE posts (
    id BIGSERIAL PRIMARY KEY,
    kind VARCHAR(10) NOT NULL CHECK (kind IN ('post', 'news')),
    -- '' = idioma principal del sitio; translation_of = original del grupo de traducciones (ADR-0043).
    locale VARCHAR(10) NOT NULL DEFAULT '' CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    translation_of BIGINT REFERENCES posts(id) ON DELETE SET NULL,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(120) NOT NULL CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
    excerpt VARCHAR(500),
    cover_media_id BIGINT REFERENCES media(id) ON DELETE SET NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'review', 'published')),
    author_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    -- Copia del cuerpo publicado ({version, style?, spaces}), para leerlo sin JOIN.
    body JSONB,
    -- Fecha de publicación: con estado 'published' y fecha futura, la entrada está programada.
    published_at TIMESTAMP WITH TIME ZONE,
    -- Posición fija en los listados (1 = la primera); NULL = orden cronológico.
    pin_position SMALLINT CHECK (pin_position IS NULL OR pin_position BETWEEN 1 AND 50),
    pinned_until TIMESTAMP WITH TIME ZONE,
    featured BOOLEAN NOT NULL DEFAULT FALSE,
    featured_until TIMESTAMP WITH TIME ZONE,
    meta_seo JSONB,
    -- Papelera: se borra sola pasados 30 días.
    deleted_at TIMESTAMP WITH TIME ZONE,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_posts_kind_locale_slug UNIQUE (kind, locale, slug),
    CONSTRAINT uq_posts_translation UNIQUE (translation_of, locale),
    CONSTRAINT ck_posts_translation_self CHECK (translation_of IS NULL OR translation_of <> id)
);

CREATE TRIGGER trg_posts_updated_at BEFORE UPDATE ON posts
    FOR EACH ROW EXECUTE FUNCTION kalyx_touch_updated_at();

CREATE INDEX idx_posts_listing ON posts(kind, locale, status, published_at DESC);

CREATE TABLE post_revisions (
    id BIGSERIAL PRIMARY KEY,
    post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
    structure JSONB NOT NULL,
    structure_hash CHAR(64) NOT NULL,
    author_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
    note VARCHAR(255),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_post_revisions_post ON post_revisions(post_id, id DESC);

ALTER TABLE posts
    ADD COLUMN draft_revision_id BIGINT REFERENCES post_revisions(id) ON DELETE SET NULL,
    ADD COLUMN published_revision_id BIGINT REFERENCES post_revisions(id) ON DELETE SET NULL;

-- Medios que usa cada revisión (para no borrar uno que se ve o se va a publicar).
CREATE TABLE post_media (
    post_revision_id BIGINT NOT NULL REFERENCES post_revisions(id) ON DELETE CASCADE,
    media_id BIGINT NOT NULL REFERENCES media(id) ON DELETE CASCADE,
    PRIMARY KEY (post_revision_id, media_id)
);

CREATE INDEX idx_post_media_media ON post_media(media_id);

-- Categorías y etiquetas: propias de cada módulo (kind) y de cada idioma.
CREATE TABLE post_categories (
    id BIGSERIAL PRIMARY KEY,
    kind VARCHAR(10) NOT NULL CHECK (kind IN ('post', 'news')),
    locale VARCHAR(10) NOT NULL DEFAULT '' CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(120) NOT NULL CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
    description VARCHAR(300),
    position INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_post_categories_slug UNIQUE (kind, locale, slug)
);

CREATE TABLE post_category_links (
    post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
    category_id BIGINT NOT NULL REFERENCES post_categories(id) ON DELETE CASCADE,
    PRIMARY KEY (post_id, category_id)
);

CREATE INDEX idx_post_category_links_category ON post_category_links(category_id);

CREATE TABLE post_tags (
    id BIGSERIAL PRIMARY KEY,
    kind VARCHAR(10) NOT NULL CHECK (kind IN ('post', 'news')),
    locale VARCHAR(10) NOT NULL DEFAULT '' CHECK (locale = '' OR locale ~ '^[a-z]{2}(-[A-Z]{2})?$'),
    name VARCHAR(60) NOT NULL,
    slug VARCHAR(120) NOT NULL CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
    created_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_post_tags_slug UNIQUE (kind, locale, slug)
);

CREATE TABLE post_tag_links (
    post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
    tag_id BIGINT NOT NULL REFERENCES post_tags(id) ON DELETE CASCADE,
    PRIMARY KEY (post_id, tag_id)
);

CREATE INDEX idx_post_tag_links_tag ON post_tag_links(tag_id);
