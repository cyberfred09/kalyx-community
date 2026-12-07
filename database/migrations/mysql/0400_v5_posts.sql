-- KALYX CMS - Schema v5 · 0400 (MySQL/MariaDB): entradas y noticias (V5-a). Misma estructura que pgsql/0400.

CREATE TABLE posts (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    translation_of BIGINT NULL,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    excerpt VARCHAR(500) NULL,
    cover_media_id BIGINT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    author_id BIGINT NULL,
    body JSON NULL,
    published_at DATETIME(6) NULL,
    pin_position SMALLINT NULL,
    pinned_until DATETIME(6) NULL,
    featured BOOLEAN NOT NULL DEFAULT FALSE,
    featured_until DATETIME(6) NULL,
    meta_seo JSON NULL,
    deleted_at DATETIME(6) NULL,
    created_at DATETIME(6) NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT uq_posts_kind_locale_slug UNIQUE (kind, locale, slug),
    CONSTRAINT uq_posts_translation UNIQUE (translation_of, locale),
    CONSTRAINT ck_posts_kind CHECK (kind IN ('post', 'news')),
    CONSTRAINT ck_posts_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_posts_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$'),
    CONSTRAINT ck_posts_status CHECK (status IN ('draft', 'review', 'published')),
    CONSTRAINT ck_posts_pin CHECK (pin_position IS NULL OR pin_position BETWEEN 1 AND 50),
    CONSTRAINT fk_posts_translation_of FOREIGN KEY (translation_of) REFERENCES posts(id) ON DELETE SET NULL,
    CONSTRAINT fk_posts_cover FOREIGN KEY (cover_media_id) REFERENCES media(id) ON DELETE SET NULL,
    CONSTRAINT fk_posts_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_posts_listing ON posts(kind, locale, status, published_at);

CREATE TABLE post_revisions (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    post_id BIGINT NOT NULL,
    structure JSON NOT NULL,
    structure_hash CHAR(64) NOT NULL,
    author_id BIGINT NULL,
    note VARCHAR(255) NULL,
    created_at DATETIME(6) NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_post_revisions_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_revisions_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_post_revisions_post ON post_revisions(post_id, id);

ALTER TABLE posts
    ADD COLUMN draft_revision_id BIGINT NULL,
    ADD COLUMN published_revision_id BIGINT NULL,
    ADD CONSTRAINT fk_posts_draft_revision FOREIGN KEY (draft_revision_id) REFERENCES post_revisions(id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_posts_published_revision FOREIGN KEY (published_revision_id) REFERENCES post_revisions(id) ON DELETE SET NULL;

CREATE TABLE post_media (
    post_revision_id BIGINT NOT NULL,
    media_id BIGINT NOT NULL,
    PRIMARY KEY (post_revision_id, media_id),
    CONSTRAINT fk_post_media_revision FOREIGN KEY (post_revision_id) REFERENCES post_revisions(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_media_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_post_media_media ON post_media(media_id);

CREATE TABLE post_categories (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    description VARCHAR(300) NULL,
    position INT NOT NULL DEFAULT 0,
    created_at DATETIME(6) NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT uq_post_categories_slug UNIQUE (kind, locale, slug),
    CONSTRAINT ck_post_categories_kind CHECK (kind IN ('post', 'news')),
    CONSTRAINT ck_post_categories_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_post_categories_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE post_category_links (
    post_id BIGINT NOT NULL,
    category_id BIGINT NOT NULL,
    PRIMARY KEY (post_id, category_id),
    CONSTRAINT fk_post_category_links_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_category_links_category FOREIGN KEY (category_id) REFERENCES post_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_post_category_links_category ON post_category_links(category_id);

CREATE TABLE post_tags (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL,
    locale VARCHAR(10) NOT NULL DEFAULT '',
    name VARCHAR(60) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    created_at DATETIME(6) NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT uq_post_tags_slug UNIQUE (kind, locale, slug),
    CONSTRAINT ck_post_tags_kind CHECK (kind IN ('post', 'news')),
    CONSTRAINT ck_post_tags_locale CHECK (locale = '' OR locale REGEXP '^[a-z]{2}(-[A-Z]{2})?$'),
    CONSTRAINT ck_post_tags_slug CHECK (slug REGEXP '^[a-z0-9]+(-[a-z0-9]+)*$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE post_tag_links (
    post_id BIGINT NOT NULL,
    tag_id BIGINT NOT NULL,
    PRIMARY KEY (post_id, tag_id),
    CONSTRAINT fk_post_tag_links_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_tag_links_tag FOREIGN KEY (tag_id) REFERENCES post_tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE INDEX idx_post_tag_links_tag ON post_tag_links(tag_id);
