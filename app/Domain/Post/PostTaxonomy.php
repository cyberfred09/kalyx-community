<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Page\Slug;

defined('KALYX_ENTRY') || exit;

/**
 * Categorías y etiquetas de las entradas y noticias (v5, B2, R3). Son de cada módulo (kind) y de
 * cada idioma. Las categorías se gestionan en su pantalla (permiso «manage»); las etiquetas se
 * escriben en la ficha y se crean solas, y las que se quedan sin uso se borran.
 */
final class PostTaxonomy
{
    public const MAX_CATEGORIES = 200;

    public function __construct(
        private readonly Connection $db,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @return list<array{id: int, name: string, slug: string, description: string, position: int, posts: int}> */
    public function categories(string $kind, string $locale): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug'],
            'description' => (string) ($r['description'] ?? ''), 'position' => (int) $r['position'], 'posts' => (int) $r['posts'],
        ], $this->db->select(
            'SELECT c.id, c.name, c.slug, c.description, c.position,
                    (SELECT COUNT(*) FROM post_category_links l JOIN posts p ON p.id = l.post_id WHERE l.category_id = c.id AND p.deleted_at IS NULL) AS posts
               FROM post_categories c WHERE c.kind = ? AND c.locale = ? ORDER BY c.position, c.name, c.id',
            [$kind, $locale]
        ));
    }

    /** @return array{id: int, kind: string, locale: string, name: string, slug: string}|null */
    public function category(int $id): ?array
    {
        $r = $this->db->selectOne('SELECT id, kind, locale, name, slug FROM post_categories WHERE id = ?', [$id]);
        return $r === null ? null : ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'locale' => (string) $r['locale'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug']];
    }

    /**
     * Crea (id null) o cambia una categoría.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input name, slug, description, position
     */
    public function saveCategory(array $actor, string $kind, string $locale, ?int $id, array $input, string $ip, string $ua): int
    {
        if (!PostKind::valid($kind)) {
            throw new PostException([t('Tipo de publicación no válido.')]);
        }
        $name = self::text($input['name'] ?? '');
        $slug = trim((string) ($input['slug'] ?? '')) === '' ? Slug::fromTitle($name) : trim((string) $input['slug']);
        $description = self::text($input['description'] ?? '');
        $position = (int) ($input['position'] ?? 0);
        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = t('El nombre es obligatorio (máx. 100 caracteres).');
        }
        if ($slug === '' || strlen($slug) > Slug::MAX || preg_match(Slug::PATTERN, $slug) !== 1) {
            $errors[] = t('Slug no válido: solo minúsculas sin acentos, números y guiones (máx. {n}).', ['n' => Slug::MAX]);
        }
        if (mb_strlen($description) > 300) {
            $errors[] = t('La descripción admite como máximo 300 caracteres.');
        }
        if ($position < 0 || $position > 9999) {
            $errors[] = t('La posición va de 0 a 9999.');
        }
        if ($errors !== []) {
            throw new PostException($errors);
        }
        return $this->db->transaction(function () use ($actor, $kind, $locale, $id, $name, $slug, $description, $position, $ip, $ua): int {
            $taken = $this->db->scalar('SELECT id FROM post_categories WHERE kind = ? AND locale = ? AND slug = ? AND id <> ?', [$kind, $locale, $slug, $id ?? 0]);
            if ($taken !== null) {
                throw new PostException([t('Ya hay una categoría con la dirección «{slug}».', ['slug' => $slug])]);
            }
            $fields = ['name' => $name, 'slug' => $slug, 'description' => $description === '' ? null : $description, 'position' => $position];
            if ($id === null) {
                if ((int) $this->db->scalar('SELECT COUNT(*) FROM post_categories WHERE kind = ? AND locale = ?', [$kind, $locale]) >= self::MAX_CATEGORIES) {
                    throw new PostException([t('Como máximo {n} categorías por idioma.', ['n' => self::MAX_CATEGORIES])]);
                }
                $id = (int) $this->db->insert('post_categories', ['kind' => $kind, 'locale' => $locale] + $fields);
                $this->audit->record((int) $actor['id'], 'post.category_created', 'post_category', (string) $id, ['kind' => $kind, 'name' => $name, 'slug' => $slug], $ip, $ua);
                return $id;
            }
            $before = $this->db->selectOne('SELECT name, slug FROM post_categories WHERE id = ? AND kind = ? AND locale = ?', [$id, $kind, $locale]);
            if ($before === null) {
                throw new PostException([t('La categoría no existe.')], 404);
            }
            $this->db->execute('UPDATE post_categories SET name = ?, slug = ?, description = ?, position = ? WHERE id = ?', [...array_values($fields), $id]);
            $this->audit->record((int) $actor['id'], 'post.category_updated', 'post_category', (string) $id,
                ['name' => [(string) $before['name'], $name], 'slug' => [(string) $before['slug'], $slug]], $ip, $ua);
            return $id;
        });
    }

    /** @param array<string, mixed> $actor */
    public function deleteCategory(array $actor, string $kind, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $kind, $id, $ip, $ua): void {
            $row = $this->db->selectOne('SELECT name FROM post_categories WHERE id = ? AND kind = ?', [$id, $kind]);
            if ($row === null) {
                throw new PostException([t('La categoría no existe.')], 404);
            }
            $this->db->execute('DELETE FROM post_categories WHERE id = ?', [$id]);
            $this->audit->record((int) $actor['id'], 'post.category_deleted', 'post_category', (string) $id, ['name' => (string) $row['name']], $ip, $ua);
        });
    }

    /** @return list<int> ids de las categorías de una entrada */
    public function categoryIds(int $postId): array
    {
        return array_map('intval', array_column($this->db->select('SELECT category_id FROM post_category_links WHERE post_id = ? ORDER BY category_id', [$postId]), 'category_id'));
    }

    /** @return list<string> nombres de las etiquetas de una entrada */
    public function tagNames(int $postId): array
    {
        return array_map('strval', array_column($this->db->select('SELECT t.name FROM post_tag_links l JOIN post_tags t ON t.id = l.tag_id WHERE l.post_id = ? ORDER BY t.name', [$postId]), 'name'));
    }

    /**
     * Fija las categorías (solo las de su módulo e idioma). Dentro de la transacción del llamador.
     *
     * @param list<int> $ids
     * @return array{0: list<int>, 1: list<int>}|null [antes, después] si cambian
     */
    public function setCategories(int $postId, string $kind, string $locale, array $ids): ?array
    {
        $valid = [];
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $valid = array_map('intval', array_column($this->db->select("SELECT id FROM post_categories WHERE kind = ? AND locale = ? AND id IN ({$in}) ORDER BY id", [$kind, $locale, ...$ids]), 'id'));
            if (count($valid) !== count($ids)) {
                throw new PostException([t('Alguna categoría no existe o es de otro idioma.')]);
            }
        }
        $before = $this->categoryIds($postId);
        if ($before === $valid) {
            return null;
        }
        $this->db->execute('DELETE FROM post_category_links WHERE post_id = ?', [$postId]);
        foreach ($valid as $id) {
            $this->db->execute('INSERT INTO post_category_links (post_id, category_id) VALUES (?, ?)', [$postId, $id]);
        }
        return [$before, $valid];
    }

    /**
     * Fija las etiquetas por nombre: crea las nuevas y borra las que se quedan sin uso.
     *
     * @param list<string> $names
     * @return array{0: list<string>, 1: list<string>}|null
     */
    public function setTags(int $postId, string $kind, string $locale, array $names): ?array
    {
        $before = $this->tagNames($postId);
        $after = $names;
        sort($after);
        $sortedBefore = $before;
        sort($sortedBefore);
        if (array_map('mb_strtolower', $sortedBefore) === array_map('mb_strtolower', $after)) {
            return null;
        }
        $ids = [];
        foreach ($names as $name) {
            $slug = Slug::fromTitle($name);
            $id = $this->db->scalar('SELECT id FROM post_tags WHERE kind = ? AND locale = ? AND slug = ?', [$kind, $locale, $slug]);
            if ($id === null) {
                $this->db->execute('INSERT INTO post_tags (kind, locale, name, slug) VALUES (?, ?, ?, ?) ' . $this->db->driver()->onConflictIgnore(['kind', 'locale', 'slug']), [$kind, $locale, $name, $slug]);
                $id = $this->db->scalar('SELECT id FROM post_tags WHERE kind = ? AND locale = ? AND slug = ?', [$kind, $locale, $slug]);
            }
            $ids[(int) $id] = true;
        }
        $old = array_map('intval', array_column($this->db->select('SELECT tag_id FROM post_tag_links WHERE post_id = ?', [$postId]), 'tag_id'));
        $this->db->execute('DELETE FROM post_tag_links WHERE post_id = ?', [$postId]);
        foreach (array_keys($ids) as $id) {
            $this->db->execute('INSERT INTO post_tag_links (post_id, tag_id) VALUES (?, ?)', [$postId, $id]);
        }
        $this->purgeUnused($old);
        return [$before, $this->tagNames($postId)];
    }

    /** @return list<array{name: string, slug: string, posts: int}> etiquetas de un módulo e idioma, para sugerirlas */
    public function tags(string $kind, string $locale, int $limit = 200): array
    {
        return array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'slug' => (string) $r['slug'], 'posts' => (int) $r['posts']], $this->db->select(
            'SELECT t.name, t.slug, (SELECT COUNT(*) FROM post_tag_links l WHERE l.tag_id = t.id) AS posts
               FROM post_tags t WHERE t.kind = ? AND t.locale = ? ORDER BY t.name LIMIT ?',
            [$kind, $locale, $limit]
        ));
    }

    /** @param list<int> $tagIds */
    private function purgeUnused(array $tagIds): void
    {
        foreach ($tagIds as $id) {
            $this->db->execute('DELETE FROM post_tags WHERE id = ? AND NOT EXISTS (SELECT 1 FROM post_tag_links l WHERE l.tag_id = ?)', [$id, $id]);
        }
    }

    private static function text(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', (string) $value), 'UTF-8')));
    }
}
