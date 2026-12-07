<?php
declare(strict_types=1);

namespace Kalyx\Domain\Page;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * Páginas y sus revisiones (ADR-0015). Las estructuras JSONB se devuelven decodificadas.
 */
final class PageRepository
{
    public const STATUSES = ['draft', 'review', 'published'];

    private const SELECT = 'SELECT p.id, p.title, p.slug, p.locale, p.translation_of, p.status, p.author_id, p.meta_seo, p.draft_revision_id,
                                   p.published_revision_id, p.published_at, p.created_at, p.updated_at, u.email AS author_email
                              FROM pages p LEFT JOIN users u ON u.id = p.author_id';

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id, bool $forUpdate = false): ?array
    {
        return self::hydrate($this->db->selectOne(
            self::SELECT . ' WHERE p.id = ?' . ($forUpdate ? ' ' . $this->db->driver()->forUpdateOf('p') : ''),
            [$id]
        ));
    }

    /**
     * Página publicada por slug en un idioma ('' = principal), con su estructura publicada.
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedBySlug(string $slug, string $locale = ''): ?array
    {
        $page = self::hydrate($this->db->selectOne(
            self::SELECT . " WHERE p.slug = ? AND p.locale = ? AND p.status = 'published' AND p.published_revision_id IS NOT NULL",
            [$slug, $locale]
        ));
        return $page === null ? null : $page + ['structure' => $this->structureOf($page['id'])];
    }

    /** @return array<string, mixed>|null */
    public function findPublishedById(int $id): ?array
    {
        $page = self::hydrate($this->db->selectOne(
            self::SELECT . " WHERE p.id = ? AND p.status = 'published' AND p.published_revision_id IS NOT NULL",
            [$id]
        ));
        return $page === null ? null : $page + ['structure' => $this->structureOf($page['id'])];
    }

    /** @return array<string, mixed> estructura publicada (copia en pages.layout_structure) */
    private function structureOf(int $id): array
    {
        return self::decode($this->db->scalar('SELECT layout_structure FROM pages WHERE id = ?', [$id]));
    }

    /** El slug es único por idioma (ADR-0043). */
    public function slugTaken(string $slug, string $locale = '', ?int $exceptId = null): bool
    {
        return $this->db->scalar('SELECT 1 FROM pages WHERE slug = ? AND locale = ? AND id <> ?', [$slug, $locale, $exceptId ?? 0]) !== null;
    }

    /**
     * Páginas del grupo de traducciones de una página (ella incluida): idioma => fila.
     *
     * @return array<string, array{id: int, title: string, slug: string, locale: string, status: string, published: bool}>
     */
    public function translations(int $groupId): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT id, title, slug, locale, status, published_revision_id FROM pages WHERE id = ? OR translation_of = ? ORDER BY id',
            [$groupId, $groupId]
        ) as $row) {
            $out[(string) $row['locale']] = [
                'id' => (int) $row['id'], 'title' => (string) $row['title'], 'slug' => (string) $row['slug'],
                'locale' => (string) $row['locale'], 'status' => (string) $row['status'],
                'published' => $row['status'] === 'published' && $row['published_revision_id'] !== null,
            ];
        }
        return $out;
    }

    /**
     * Grupos de traducción de varias páginas a la vez (listado del panel).
     *
     * @param list<int> $groupIds
     * @return array<int, array<string, array{id: int, status: string}>> grupo => idioma => página
     */
    public function translationsOf(array $groupIds): array
    {
        $groupIds = array_values(array_unique(array_map('intval', $groupIds)));
        if ($groupIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($groupIds), '?'));
        $out = [];
        foreach ($this->db->select(
            "SELECT id, locale, status, translation_of FROM pages WHERE id IN ({$in}) OR translation_of IN ({$in})",
            [...$groupIds, ...$groupIds]
        ) as $row) {
            $group = $row['translation_of'] === null ? (int) $row['id'] : (int) $row['translation_of'];
            $out[$group][(string) $row['locale']] = ['id' => (int) $row['id'], 'status' => (string) $row['status']];
        }
        return $out;
    }

    /**
     * Al borrar la original de un grupo, la traducción más antigua pasa a ser la referencia
     * y las demás se cuelgan de ella (M9). Llamar en la misma transacción, antes del borrado.
     */
    public function regroupBefore(int $deletedId): void
    {
        $next = $this->db->scalar('SELECT MIN(id) FROM pages WHERE translation_of = ?', [$deletedId]);
        if ($next === null) {
            return;
        }
        $this->db->execute('UPDATE pages SET translation_of = NULL WHERE id = ?', [(int) $next]);
        $this->db->execute('UPDATE pages SET translation_of = ? WHERE translation_of = ?', [(int) $next, $deletedId]);
    }

    /**
     * @param array{q?: string, status?: string, locale?: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $where = [];
        $params = [];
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
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        return [
            'total' => (int) $this->db->scalar('SELECT COUNT(*) FROM pages p' . $whereSql, $params),
            'rows' => array_map(self::hydrate(...), $this->db->select(
                self::SELECT . $whereSql . ' ORDER BY p.updated_at DESC, p.id DESC LIMIT ? OFFSET ?',
                [...$params, $limit, $offset]
            )),
        ];
    }

    /** @param array<string, mixed>|null $metaSeo */
    public function create(string $title, string $slug, int $authorId, array $structure, ?array $metaSeo, string $locale = '', ?int $translationOf = null): int
    {
        return (int) $this->db->insert('pages', [
            'title' => $title,
            'slug' => $slug,
            'locale' => $locale,
            'translation_of' => $translationOf,
            'status' => 'draft',
            'author_id' => $authorId,
            'layout_structure' => LayoutValidator::encode($structure),
            'meta_seo' => $metaSeo === null ? null : json_encode($metaSeo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @param array<string, mixed>|null $metaSeo */
    public function updateMeta(int $id, string $title, string $slug, ?array $metaSeo): void
    {
        $this->db->execute(
            'UPDATE pages SET title = ?, slug = ?, meta_seo = ? WHERE id = ?',
            [$title, $slug, $metaSeo === null ? null : json_encode($metaSeo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]
        );
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->execute('UPDATE pages SET status = ? WHERE id = ?', [$status, $id]);
    }

    public function setDraft(int $id, int $revisionId): void
    {
        $this->db->execute('UPDATE pages SET draft_revision_id = ? WHERE id = ?', [$revisionId, $id]);
    }

    /** Publica la revisión: puntero, estado, fecha y copia de la estructura (lectura sin JOIN, índice GIN). */
    public function publish(int $id, int $revisionId): void
    {
        // Sin UPDATE … FROM (solo PostgreSQL): la estructura se lee antes, en la misma transacción.
        $structure = $this->db->scalar('SELECT structure FROM page_revisions WHERE id = ? AND page_id = ?', [$revisionId, $id]);
        if ($structure === null) {
            return;
        }
        $this->db->execute(
            "UPDATE pages SET published_revision_id = ?, layout_structure = ?, status = 'published', published_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$revisionId, $structure, $id]
        );
    }

    public function unpublish(int $id): void
    {
        $this->db->execute("UPDATE pages SET published_revision_id = NULL, status = 'draft' WHERE id = ?", [$id]);
    }

    public function delete(int $id): void
    {
        // Las revisiones caen en cascada. Primero se sueltan los punteros (FK circulares).
        $this->db->execute('UPDATE pages SET draft_revision_id = NULL, published_revision_id = NULL WHERE id = ?', [$id]);
        $this->db->execute('DELETE FROM pages WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------ Revisiones

    /** @return array<string, mixed>|null con la estructura decodificada */
    public function revision(int $pageId, int $revisionId): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM page_revisions WHERE id = ? AND page_id = ?', [$revisionId, $pageId]);
        if ($row !== null) {
            $row['structure'] = self::decode($row['structure']);
        }
        return $row;
    }

    public function addRevision(int $pageId, array $structure, string $hash, ?int $authorId, ?string $note): int
    {
        return (int) $this->db->insert('page_revisions', [
            'page_id' => $pageId,
            'structure' => LayoutValidator::encode($structure),
            'structure_hash' => $hash,
            'author_id' => $authorId,
            'note' => $note,
        ]);
    }

    /** @return list<array<string, mixed>> sin la estructura, las más recientes primero */
    public function revisions(int $pageId, int $limit = 100): array
    {
        return $this->db->select(
            'SELECT r.id, r.structure_hash, r.note, r.created_at, u.email AS author_email
               FROM page_revisions r LEFT JOIN users u ON u.id = r.author_id
              WHERE r.page_id = ? ORDER BY r.id DESC LIMIT ?',
            [$pageId, $limit]
        );
    }

    /** Conserva las $keep más recientes además del borrador y la publicada. */
    public function purgeRevisions(int $pageId, int $keep): int
    {
        return $this->db->execute(
            // LIMIT dentro de una tabla derivada: MySQL no lo admite en un NOT IN directo ni deja
            // leer en una subconsulta la tabla que se borra (la derivada se materializa antes).
            'DELETE FROM page_revisions
              WHERE page_id = ?
                AND id NOT IN (SELECT k.id FROM (SELECT id FROM page_revisions WHERE page_id = ? ORDER BY id DESC LIMIT ?) AS k)
                AND id NOT IN (SELECT COALESCE(draft_revision_id, 0) FROM pages WHERE id = ?
                                 UNION SELECT COALESCE(published_revision_id, 0) FROM pages WHERE id = ?)',
            [$pageId, $pageId, $keep, $pageId, $pageId]
        );
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private static function hydrate(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['meta_seo'] = $row['meta_seo'] === null ? [] : self::decode($row['meta_seo']);
        ksort($row['meta_seo']); // JSONB no conserva el orden de las claves
        $row['locale'] = (string) ($row['locale'] ?? '');
        foreach (['draft_revision_id', 'published_revision_id', 'translation_of'] as $key) {
            $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true, 64) : $json;
        return is_array($data) ? $data : [];
    }
}
