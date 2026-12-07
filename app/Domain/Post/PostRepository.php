<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Entradas y noticias, y sus revisiones (v5, B2). El cuerpo es un bloque de contenido con la forma
 * de una parte ({version, style?, spaces}); se devuelve decodificado. Las fechas se guardan en UTC.
 */
final class PostRepository
{
    public const STATUSES = ['draft', 'review', 'published'];

    private const SELECT = 'SELECT p.id, p.kind, p.locale, p.translation_of, p.title, p.slug, p.excerpt, p.cover_media_id, p.status,
                                   p.author_id, p.published_at, p.pin_position, p.pinned_until, p.featured, p.featured_until, p.meta_seo,
                                   p.deleted_at, p.draft_revision_id, p.published_revision_id, p.created_at, p.updated_at,
                                   u.email AS author_email, u.first_name AS author_first_name, u.last_name AS author_last_name
                              FROM posts p LEFT JOIN users u ON u.id = p.author_id';

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null también si está en la papelera */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        return self::hydrate($this->db->selectOne(
            self::SELECT . ' WHERE p.id = ?' . ($forUpdate ? ' ' . $this->db->driver()->forUpdateOf('p') : ''),
            [$id]
        ));
    }

    /** El slug es único por tipo e idioma. */
    public function slugTaken(string $kind, string $slug, string $locale, ?int $exceptId = null): bool
    {
        return $this->db->scalar('SELECT 1 FROM posts WHERE kind = ? AND slug = ? AND locale = ? AND id <> ?', [$kind, $slug, $locale, $exceptId ?? 0]) !== null;
    }

    /**
     * Las del grupo de traducciones (ella incluida): idioma => fila.
     *
     * @return array<string, array{id: int, title: string, slug: string, status: string}>
     */
    public function translations(int $groupId): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, title, slug, locale, status FROM posts WHERE (id = ? OR translation_of = ?) AND deleted_at IS NULL ORDER BY id', [$groupId, $groupId]) as $row) {
            $out[(string) $row['locale']] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'slug' => (string) $row['slug'], 'status' => (string) $row['status']];
        }
        return $out;
    }

    /** Al borrar la original, la traducción más antigua pasa a serlo (el grupo sigue unido). */
    public function regroupBefore(int $deletedId): void
    {
        $next = $this->db->scalar('SELECT MIN(id) FROM posts WHERE translation_of = ?', [$deletedId]);
        if ($next === null) {
            return;
        }
        $this->db->execute('UPDATE posts SET translation_of = NULL WHERE id = ?', [(int) $next]);
        $this->db->execute('UPDATE posts SET translation_of = ? WHERE translation_of = ? AND id <> ?', [(int) $next, $deletedId, (int) $next]);
    }

    /**
     * Listado del panel.
     *
     * @param array{q?: string, status?: string, locale?: string, category?: int, trash?: bool} $filters
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(string $kind, array $filters, int $limit, int $offset): array
    {
        $where = ['p.kind = ?', !empty($filters['trash']) ? 'p.deleted_at IS NOT NULL' : 'p.deleted_at IS NULL'];
        $params = [$kind];
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = "(LOWER(p.title) LIKE ? ESCAPE '!' OR p.slug LIKE ? ESCAPE '!')";
            $like = '%' . UserRepository::escapeLike(mb_strtolower($q)) . '%';
            array_push($params, $like, $like);
        }
        if (isset($filters['locale']) && is_string($filters['locale'])) {
            $where[] = 'p.locale = ?';
            $params[] = $filters['locale'];
        }
        if (in_array($filters['status'] ?? '', self::STATUSES, true)) {
            $where[] = 'p.status = ?';
            $params[] = $filters['status'];
        }
        if (($filters['category'] ?? 0) > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM post_category_links l WHERE l.post_id = p.id AND l.category_id = ?)';
            $params[] = (int) $filters['category'];
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);
        return [
            'total' => (int) $this->db->scalar('SELECT COUNT(*) FROM posts p' . $whereSql, $params),
            'rows' => array_map(self::hydrate(...), $this->db->select(
                self::SELECT . $whereSql . ' ORDER BY p.updated_at DESC, p.id DESC LIMIT ? OFFSET ?',
                [...$params, $limit, $offset]
            )),
        ];
    }

    /** @param array<string, mixed> $fields columnas de posts (las JSON ya codificadas) */
    public function create(array $fields): int
    {
        return (int) $this->db->insert('posts', $fields);
    }

    /** @param array<string, mixed> $fields */
    public function update(int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $sets = implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($fields)));
        $this->db->execute('UPDATE posts SET ' . $sets . ' WHERE id = ?', [...array_values($fields), $id]);
    }

    /** Publica la revisión: puntero, estado, fecha y copia del cuerpo. */
    public function publish(int $id, int $revisionId, string $publishedAt): void
    {
        $structure = $this->db->scalar('SELECT structure FROM post_revisions WHERE id = ? AND post_id = ?', [$revisionId, $id]);
        if ($structure === null) {
            return;
        }
        $this->db->execute(
            "UPDATE posts SET published_revision_id = ?, body = ?, status = 'published', published_at = ? WHERE id = ?",
            [$revisionId, is_string($structure) ? $structure : LayoutValidator::encode((array) $structure), $publishedAt, $id]
        );
    }

    public function delete(int $id): void
    {
        // Las revisiones caen en cascada. Primero se sueltan los punteros (FK circulares).
        $this->db->execute('UPDATE posts SET draft_revision_id = NULL, published_revision_id = NULL WHERE id = ?', [$id]);
        $this->db->execute('DELETE FROM posts WHERE id = ?', [$id]);
    }

    /** @return list<int> las que llevan en la papelera desde antes de $before */
    public function trashedBefore(string $kind, string $before): array
    {
        return array_map('intval', array_column($this->db->select('SELECT id FROM posts WHERE kind = ? AND deleted_at IS NOT NULL AND deleted_at < ? ORDER BY id', [$kind, $before]), 'id'));
    }

    // ------------------------------------------------------------ Revisiones

    /** @return array<string, mixed>|null con la estructura decodificada */
    public function revision(int $postId, int $revisionId): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM post_revisions WHERE id = ? AND post_id = ?', [$revisionId, $postId]);
        if ($row !== null) {
            $row['id'] = (int) $row['id'];
            $row['structure'] = self::decode($row['structure']);
        }
        return $row;
    }

    /** @param array<string, mixed> $structure */
    public function addRevision(int $postId, array $structure, string $hash, ?int $authorId, ?string $note): int
    {
        return (int) $this->db->insert('post_revisions', [
            'post_id' => $postId,
            'structure' => LayoutValidator::encode($structure),
            'structure_hash' => $hash,
            'author_id' => $authorId,
            'note' => $note,
        ]);
    }

    /** @return list<array<string, mixed>> sin la estructura, las más recientes primero */
    public function revisions(int $postId, int $limit = 100): array
    {
        return $this->db->select(
            'SELECT r.id, r.structure_hash, r.note, r.created_at, u.email AS author_email
               FROM post_revisions r LEFT JOIN users u ON u.id = r.author_id
              WHERE r.post_id = ? ORDER BY r.id DESC LIMIT ?',
            [$postId, $limit]
        );
    }

    /** Conserva las $keep más recientes además del borrador y la publicada. */
    public function purgeRevisions(int $postId, int $keep): int
    {
        return $this->db->execute(
            'DELETE FROM post_revisions
              WHERE post_id = ?
                AND id NOT IN (SELECT k.id FROM (SELECT id FROM post_revisions WHERE post_id = ? ORDER BY id DESC LIMIT ?) AS k)
                AND id NOT IN (SELECT COALESCE(draft_revision_id, 0) FROM posts WHERE id = ?
                                 UNION SELECT COALESCE(published_revision_id, 0) FROM posts WHERE id = ?)',
            [$postId, $postId, $keep, $postId, $postId]
        );
    }

    /** @param list<int> $mediaIds medios que usa la revisión (para no borrarlos de la biblioteca) */
    public function indexMedia(int $revisionId, array $mediaIds): void
    {
        foreach (array_unique(array_filter(array_map('intval', $mediaIds), static fn (int $id): bool => $id > 0)) as $mediaId) {
            $this->db->execute('INSERT INTO post_media (post_revision_id, media_id) SELECT ?, id FROM media WHERE id = ? '
                . $this->db->driver()->onConflictIgnore(['post_revision_id', 'media_id']), [$revisionId, $mediaId]);
        }
    }

    // ------------------------------------------------------------ Soporte

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    public static function hydrate(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['meta_seo'] = $row['meta_seo'] === null ? [] : self::decode($row['meta_seo']);
        ksort($row['meta_seo']);
        $row['locale'] = (string) ($row['locale'] ?? '');
        $row['featured'] = in_array($row['featured'], [true, 1, '1', 't'], true);
        $row['excerpt'] = (string) ($row['excerpt'] ?? '');
        foreach (['draft_revision_id', 'published_revision_id', 'translation_of', 'cover_media_id', 'author_id', 'pin_position'] as $key) {
            $row[$key] = ($row[$key] ?? null) === null ? null : (int) $row[$key];
        }
        return $row;
    }

    /** @return array<string, mixed> */
    public static function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true, 64) : $json;
        return is_array($data) ? $data : [];
    }
}
