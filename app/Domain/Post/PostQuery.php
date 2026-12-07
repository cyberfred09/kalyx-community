<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

use DateTimeImmutable;
use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/**
 * Lo que ve el público de las entradas y noticias (v5, V5-b, B3–B4). Solo las publicadas, fuera de
 * la papelera y con la fecha de publicación ya pasada (las programadas aparecen solas al llegar).
 *
 * Orden de los listados: cronológico (la más reciente primero), salvo las fijadas, que ocupan su
 * posición (1, 2, 3…) mientras no pase su «fija hasta»; las demás siguen alrededor. Si dos piden la
 * misma posición, la más reciente va delante y la otra en la siguiente. Si hay menos publicaciones
 * que la posición pedida, la fijada va al final.
 */
final class PostQuery
{
    private const CARD = 'SELECT p.id, p.kind, p.locale, p.title, p.slug, p.excerpt, p.cover_media_id, p.published_at, p.pin_position,
                                 p.pinned_until, p.featured, p.featured_until, p.author_id, u.first_name AS author_first_name, u.last_name AS author_last_name
                            FROM posts p LEFT JOIN users u ON u.id = p.author_id';

    private ?string $now = null;

    public function __construct(private readonly Connection $db)
    {
    }

    /** «Ahora» de la petición, en segundos enteros (MySQL redondea las fracciones). */
    public function now(): string
    {
        return $this->now ??= $this->db->timestamp(new DateTimeImmutable('@' . time()));
    }

    /** Solo para los tests: fija el «ahora». */
    public function at(DateTimeImmutable $now): void
    {
        $this->now = $this->db->timestamp($now);
    }

    /**
     * Listado público con las fijadas en su sitio.
     *
     * @param list<string> $kinds 'post', 'news' o las dos
     * @param array{category?: int, tag?: int, featured?: bool, exclude?: int} $filter
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function listing(array $kinds, string $locale, array $filter, int $limit, int $offset = 0): array
    {
        $kinds = array_values(array_filter($kinds, PostKind::valid(...)));
        if ($kinds === [] || $limit < 1) {
            return ['total' => 0, 'rows' => []];
        }
        [$where, $params] = $this->where($kinds, $locale, $filter);
        $pinnedSql = '(p.pin_position IS NOT NULL AND (p.pinned_until IS NULL OR p.pinned_until > ?))';
        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM posts p WHERE ' . $where, $params);
        if ($total === 0 || $offset >= $total) {
            return ['total' => $total, 'rows' => []];
        }
        $pinned = array_map(self::card(...), $this->db->select(
            self::CARD . ' WHERE ' . $where . ' AND ' . $pinnedSql . ' ORDER BY p.pin_position, p.published_at DESC, p.id DESC LIMIT ' . PostService::MAX_PIN,
            [...$params, $this->now()]
        ));
        $slots = self::slots(array_map(static fn (array $r): int => (int) $r['pin_position'], $pinned), $total);
        $end = min($total, $offset + $limit);
        $before = count(array_filter($slots, static fn (int $s): bool => $s < $offset));
        $inWindow = [];
        foreach ($slots as $i => $slot) {
            if ($slot >= $offset && $slot < $end) {
                $inWindow[$slot] = $pinned[$i];
            }
        }
        $restLimit = $end - $offset - count($inWindow);
        $rest = $restLimit <= 0 ? [] : array_map(self::card(...), $this->db->select(
            self::CARD . ' WHERE ' . $where . ' AND NOT ' . $pinnedSql . ' ORDER BY p.published_at DESC, p.id DESC LIMIT ? OFFSET ?',
            [...$params, $this->now(), $restLimit, $offset - $before]
        ));
        $rows = [];
        for ($i = $offset; $i < $end; $i++) {
            if (isset($inWindow[$i])) {
                $rows[] = $inWindow[$i];
            } elseif ($rest !== []) {
                $rows[] = array_shift($rest);
            }
        }
        return ['total' => $total, 'rows' => $this->withCategories($rows)];
    }

    /**
     * Puesto (desde 0) de cada fijada, en el orden en que vienen (por posición pedida).
     *
     * @param list<int> $positions posiciones pedidas (desde 1), ordenadas
     * @return list<int>
     */
    public static function slots(array $positions, int $total): array
    {
        $slots = [];
        $prev = -1;
        foreach ($positions as $pos) {
            $prev = max($pos - 1, $prev + 1);
            $slots[] = $prev;
        }
        // Las que se pasan del total van al final, sin pisarse.
        $max = $total - 1;
        for ($i = count($slots) - 1; $i >= 0; $i--) {
            $slots[$i] = min($slots[$i], $max);
            $max = $slots[$i] - 1;
        }
        return $slots;
    }

    /**
     * Una publicada por su dirección, con el cuerpo publicado.
     *
     * @return array<string, mixed>|null
     */
    public function bySlug(string $kind, string $locale, string $slug): ?array
    {
        if (!PostKind::valid($kind)) {
            return null;
        }
        [$where, $params] = $this->where([$kind], $locale, []);
        $row = $this->db->selectOne(str_replace('SELECT p.id,', 'SELECT p.body, p.meta_seo, p.translation_of, p.updated_at, p.id,', self::CARD)
            . ' WHERE ' . $where . ' AND p.slug = ?', [...$params, $slug]);
        if ($row === null) {
            return null;
        }
        $post = self::card($row);
        $post['body'] = PostRepository::decode($row['body']);
        $post['meta_seo'] = $row['meta_seo'] === null ? [] : PostRepository::decode($row['meta_seo']);
        $post['translation_of'] = $row['translation_of'] === null ? null : (int) $row['translation_of'];
        $post['updated_at'] = $row['updated_at'];
        return $this->withCategories([$post])[0] + ['tags' => $this->tags($post['id'])];
    }

    /**
     * Relacionadas: las más recientes que comparten alguna categoría (si no tiene, las más recientes
     * del mismo módulo).
     *
     * @param array<string, mixed> $post de bySlug()
     * @return list<array<string, mixed>>
     */
    public function related(array $post, int $limit = 3): array
    {
        [$where, $params] = $this->where([(string) $post['kind']], (string) $post['locale'], ['exclude' => (int) $post['id']]);
        $ids = array_column($post['categories'], 'id');
        if ($ids !== []) {
            $where .= ' AND EXISTS (SELECT 1 FROM post_category_links l WHERE l.post_id = p.id AND l.category_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . '))';
            array_push($params, ...$ids);
        }
        $rows = array_map(self::card(...), $this->db->select(self::CARD . ' WHERE ' . $where . ' ORDER BY p.published_at DESC, p.id DESC LIMIT ?', [...$params, $limit]));
        return $this->withCategories($rows);
    }

    /** @return array{id: int, name: string, slug: string, description: string}|null */
    public function category(string $kind, string $locale, string $slug): ?array
    {
        $r = $this->db->selectOne('SELECT id, name, slug, description FROM post_categories WHERE kind = ? AND locale = ? AND slug = ?', [$kind, $locale, $slug]);
        return $r === null ? null : ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug'], 'description' => (string) ($r['description'] ?? '')];
    }

    /** @return array{id: int, name: string, slug: string}|null */
    public function tag(string $kind, string $locale, string $slug): ?array
    {
        $r = $this->db->selectOne('SELECT id, name, slug FROM post_tags WHERE kind = ? AND locale = ? AND slug = ?', [$kind, $locale, $slug]);
        return $r === null ? null : ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug']];
    }

    /**
     * Versiones publicadas del grupo de traducción: idioma => slug.
     *
     * @return array<string, string>
     */
    public function publishedTranslations(int $groupId): array
    {
        $out = [];
        foreach ($this->db->select("SELECT locale, slug FROM posts WHERE (id = ? OR translation_of = ?) AND status = 'published' AND deleted_at IS NULL
                                      AND published_at IS NOT NULL AND published_at <= ? ORDER BY id", [$groupId, $groupId, $this->now()]) as $r) {
            $out[(string) $r['locale']] = (string) $r['slug'];
        }
        return $out;
    }

    /** Publicadas recientes de un módulo, para sugerirlas en los menús. @return list<array{locale: string, title: string, slug: string}> */
    public function recent(string $kind, int $limit = 30): array
    {
        return array_map(static fn (array $r): array => ['locale' => (string) $r['locale'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug']], $this->db->select(
            "SELECT locale, title, slug FROM posts WHERE kind = ? AND status = 'published' AND deleted_at IS NULL AND published_at IS NOT NULL AND published_at <= ?
              ORDER BY published_at DESC, id DESC LIMIT ?",
            [$kind, $this->now(), $limit]
        ));
    }

    /**
     * Para el RSS (V5-c): las más recientes en orden cronológico puro (sin fijadas), de un idioma
     * y, si se indica, de una categoría.
     *
     * @return list<array<string, mixed>> como listing(), con sus categorías
     */
    public function feed(string $kind, string $locale, int $categoryId = 0, int $limit = 20): array
    {
        [$where, $params] = $this->where([$kind], $locale, $categoryId > 0 ? ['category' => $categoryId] : []);
        return $this->withCategories(array_map(self::card(...), $this->db->select(
            self::CARD . ' WHERE ' . $where . ' ORDER BY p.published_at DESC, p.id DESC LIMIT ?', [...$params, $limit])));
    }

    /**
     * Todas las publicadas visibles de unos módulos, en todos los idiomas (sitemap y base de
     * conocimiento, V5-c), con el cuerpo y el SEO; las más recientes primero.
     *
     * @param list<string> $kinds
     * @return list<array{id: int, kind: string, locale: string, title: string, slug: string, excerpt: string, body: array<string, mixed>,
     *     meta_seo: array<string, mixed>, translation_of: int|null, published_at: mixed, updated_at: mixed}>
     */
    public function everything(array $kinds, int $limit = 5000): array
    {
        $kinds = array_values(array_filter($kinds, PostKind::valid(...)));
        if ($kinds === []) {
            return [];
        }
        $rows = $this->db->select('SELECT id, kind, locale, title, slug, excerpt, body, meta_seo, translation_of, published_at, updated_at FROM posts
            WHERE kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ") AND status = 'published' AND deleted_at IS NULL
              AND published_at IS NOT NULL AND published_at <= ? ORDER BY published_at DESC, id DESC LIMIT ?", [...$kinds, $this->now(), $limit]);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'locale' => (string) $r['locale'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug'],
            'excerpt' => (string) ($r['excerpt'] ?? ''), 'body' => PostRepository::decode($r['body']),
            'meta_seo' => $r['meta_seo'] === null ? [] : PostRepository::decode($r['meta_seo']),
            'translation_of' => $r['translation_of'] === null ? null : (int) $r['translation_of'], 'published_at' => $r['published_at'], 'updated_at' => $r['updated_at'],
        ], $rows);
    }

    /**
     * Categorías con alguna publicación visible (sitemap, V5-c).
     *
     * @return list<array{kind: string, locale: string, slug: string}>
     */
    public function usedCategories(string $kind): array
    {
        return array_map(static fn (array $r): array => ['kind' => (string) $r['kind'], 'locale' => (string) $r['locale'], 'slug' => (string) $r['slug']], $this->db->select(
            "SELECT c.kind, c.locale, c.slug FROM post_categories c WHERE c.kind = ? AND EXISTS (SELECT 1 FROM post_category_links l JOIN posts p ON p.id = l.post_id
              WHERE l.category_id = c.id AND p.status = 'published' AND p.deleted_at IS NULL AND p.published_at IS NOT NULL AND p.published_at <= ?) ORDER BY c.locale, c.position, c.id",
            [$kind, $this->now()]
        ));
    }

    /** ¿Destacada ahora? @param array<string, mixed> $row */
    public function isFeatured(array $row): bool
    {
        return $row['featured'] && ($row['featured_until'] === null || PostService::unix($row['featured_until']) > PostService::unix($this->now()));
    }

    // ------------------------------------------------------------ Apoyo

    /**
     * @param list<string> $kinds
     * @param array{category?: int, tag?: int, featured?: bool, exclude?: int} $filter
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(array $kinds, string $locale, array $filter): array
    {
        $where = ['p.kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')', 'p.locale = ?', "p.status = 'published'", 'p.deleted_at IS NULL',
            'p.published_at IS NOT NULL', 'p.published_at <= ?'];
        $params = [...$kinds, $locale, $this->now()];
        if (($filter['category'] ?? 0) > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM post_category_links l WHERE l.post_id = p.id AND l.category_id = ?)';
            $params[] = (int) $filter['category'];
        }
        if (($filter['tag'] ?? 0) > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM post_tag_links l WHERE l.post_id = p.id AND l.tag_id = ?)';
            $params[] = (int) $filter['tag'];
        }
        if (($filter['featured'] ?? false) === true) {
            $where[] = 'p.featured = TRUE AND (p.featured_until IS NULL OR p.featured_until > ?)';
            $params[] = $this->now();
        }
        if (($filter['exclude'] ?? 0) > 0) {
            $where[] = 'p.id <> ?';
            $params[] = (int) $filter['exclude'];
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function card(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'locale' => (string) ($r['locale'] ?? ''), 'title' => (string) $r['title'], 'slug' => (string) $r['slug'],
            'excerpt' => (string) ($r['excerpt'] ?? ''), 'cover_media_id' => $r['cover_media_id'] === null ? null : (int) $r['cover_media_id'],
            'published_at' => $r['published_at'], 'pin_position' => $r['pin_position'] === null ? null : (int) $r['pin_position'], 'pinned_until' => $r['pinned_until'],
            'featured' => in_array($r['featured'], [true, 1, '1', 't'], true), 'featured_until' => $r['featured_until'],
            'author' => trim((string) ($r['author_first_name'] ?? '') . ' ' . (string) ($r['author_last_name'] ?? '')),
            'categories' => [],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withCategories(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $by = [];
        foreach ($this->db->select('SELECT l.post_id, c.id, c.name, c.slug FROM post_category_links l JOIN post_categories c ON c.id = l.category_id
                                     WHERE l.post_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY c.position, c.name, c.id', $ids) as $c) {
            $by[(int) $c['post_id']][] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'slug' => (string) $c['slug']];
        }
        foreach ($rows as &$row) {
            $row['categories'] = $by[$row['id']] ?? [];
        }
        return $rows;
    }

    /** @return list<array{name: string, slug: string}> */
    private function tags(int $postId): array
    {
        return array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'slug' => (string) $r['slug']], $this->db->select(
            'SELECT t.name, t.slug FROM post_tag_links l JOIN post_tags t ON t.id = l.tag_id WHERE l.post_id = ? ORDER BY t.name', [$postId]
        ));
    }
}
