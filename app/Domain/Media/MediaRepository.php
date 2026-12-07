<?php
declare(strict_types=1);

namespace Kalyx\Domain\Media;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Layout\MediaProvider;

defined('KALYX_ENTRY') || exit;

/** Acceso a la tabla media y a su índice de usos (consultas parametrizadas). */
final class MediaRepository implements MediaProvider
{
    public const KINDS = ['image', 'gif', 'video', 'document'];
    private const COLUMNS = 'id, kind, mime, width, height, duration_ms, bytes, sha256, original_name, alt, title, variants, master_path, uploaded_by, created_at, updated_at';

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->selectOne('SELECT ' . self::COLUMNS . ' FROM media WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    /** @return array<string, mixed>|null */
    public function findBySha(string $sha256): ?array
    {
        $row = $this->db->selectOne('SELECT ' . self::COLUMNS . ' FROM media WHERE sha256 = ?', [$sha256]);
        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Varios medios por id (miniaturas del inspector), en el orden recibido.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function byIds(array $ids): array
    {
        $ids = array_slice(self::ids($ids), 0, 100);
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->select('SELECT ' . self::COLUMNS . ' FROM media WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $byId = [];
        foreach ($rows as $row) {
            $row = self::hydrate($row);
            $byId[$row['id']] = $row;
        }
        return array_values(array_filter(array_map(static fn (int $id): ?array => $byId[$id] ?? null, $ids)));
    }

    /**
     * @param array{q?: string, kind?: string} $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $where = [];
        $params = [];
        if (($filters['kind'] ?? '') !== '' && in_array($filters['kind'], self::KINDS, true)) {
            $where[] = 'kind = ?';
            $params[] = $filters['kind'];
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(mb_substr($q, 0, 100))) . '%';
            $where[] = "(LOWER(original_name) LIKE ? ESCAPE '!' OR LOWER(alt) LIKE ? ESCAPE '!' OR LOWER(title) LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like);
        }
        $sqlWhere = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM media' . $sqlWhere, $params);
        $rows = $this->db->select('SELECT ' . self::COLUMNS . ' FROM media' . $sqlWhere . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?',
            [...$params, max(1, min(100, $limit)), max(0, $offset)]);
        return ['items' => array_map(self::hydrate(...), $rows), 'total' => $total];
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        $data['variants'] = json_encode($data['variants'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return (int) $this->db->insert('media', $data);
    }

    public function updateMeta(int $id, string $alt, string $title): void
    {
        $this->db->execute('UPDATE media SET alt = ?, title = ? WHERE id = ?', [$alt, $title, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM media WHERE id = ?', [$id]);
    }

    public function kinds(array $ids): array
    {
        $out = [];
        // En bloques de 1.000: una estructura enorme no supera el límite de parámetros de la BD.
        foreach (array_chunk(self::ids($ids), 1000) as $chunk) {
            $rows = $this->db->select('SELECT id, kind FROM media WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk);
            foreach ($rows as $row) {
                $out[(int) $row['id']] = (string) $row['kind'];
            }
        }
        return $out;
    }

    public function views(array $ids): array
    {
        $rows = [];
        foreach (array_chunk(self::ids($ids), 1000) as $chunk) {
            array_push($rows, ...$this->db->select('SELECT id, kind, width, height, alt, title, variants FROM media WHERE id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk));
        }
        $out = [];
        foreach ($rows as $row) {
            $row = self::hydrate($row);
            $out[$row['id']] = ['kind' => $row['kind'], 'width' => $row['width'], 'height' => $row['height'],
                'alt' => $row['alt'], 'title' => $row['title'], 'variants' => $row['variants']];
        }
        return $out;
    }

    // ------------------------------------------------------------ Índice de usos (ADR-0027)

    /** @param list<int> $mediaIds medios que usa la revisión (inmutable: solo se inserta) */
    public function indexRevision(int $revisionId, array $mediaIds): void
    {
        foreach (self::ids($mediaIds) as $mediaId) {
            $this->db->execute('INSERT INTO media_usages (media_id, page_revision_id) SELECT id, ? FROM media WHERE id = ? '
                . $this->db->driver()->onConflictIgnore(['media_id', 'page_revision_id']), [$revisionId, $mediaId]);
        }
    }

    /** @param list<int> $mediaIds medios que usa ahora la parte (sustituye a los anteriores) */
    public function indexPart(int $partId, array $mediaIds): void
    {
        $this->db->execute('DELETE FROM media_usages WHERE layout_part_id = ?', [$partId]);
        foreach (self::ids($mediaIds) as $mediaId) {
            $this->db->execute('INSERT INTO media_usages (media_id, layout_part_id) SELECT id, ? FROM media WHERE id = ? '
                . $this->db->driver()->onConflictIgnore(['media_id', 'layout_part_id']), [$partId, $mediaId]);
        }
    }

    /**
     * Dónde se usa un medio. "blocking": borrador o versión publicada de una página, o una parte
     * (borrarlo rompería lo que se ve o se va a publicar). Las revisiones antiguas no bloquean.
     *
     * @return list<array{type: string, id: int, title: string, state: string, blocking: bool}>
     */
    public function usages(int $mediaId): array
    {
        // Estados que se traducen al mostrarlos: /* @t */ 'publicada y borrador', /* @t */ 'publicada', /* @t */ 'borrador', /* @t */ 'revisión antigua', /* @t */ 'portada'
        $rows = $this->db->select(
            "SELECT 'page' AS type, p.id, p.title,
                    CASE WHEN p.published_revision_id = r.id AND p.draft_revision_id = r.id THEN 'publicada y borrador'
                         WHEN p.published_revision_id = r.id THEN 'publicada'
                         WHEN p.draft_revision_id = r.id THEN 'borrador'
                         ELSE 'revisión antigua' END AS state,
                    (p.published_revision_id = r.id OR p.draft_revision_id = r.id) AS blocking
               FROM media_usages u
               JOIN page_revisions r ON r.id = u.page_revision_id
               JOIN pages p ON p.id = r.page_id
              WHERE u.media_id = ?
             UNION ALL
             SELECT 'part' AS type, l.id, l.name AS title, l.region AS state, TRUE AS blocking
               FROM media_usages u
               JOIN layout_parts l ON l.id = u.layout_part_id
              WHERE u.media_id = ?
             UNION ALL
             SELECT 'product' AS type, pr.id, t.title, '' AS state, TRUE AS blocking
               FROM product_media pm
               JOIN products pr ON pr.id = pm.product_id
               JOIN product_translations t ON t.product_id = pr.id AND t.locale = ''
              WHERE pm.media_id = ?
             UNION ALL
             SELECT 'knowledge' AS type, d.id, d.title, '' AS state, FALSE AS blocking
               FROM kb_documents d
              WHERE d.media_id = ?
             UNION ALL
             SELECT CASE WHEN p.kind = 'news' THEN 'news' ELSE 'blog' END AS type, p.id, p.title,
                    CASE WHEN p.published_revision_id = r.id AND p.draft_revision_id = r.id THEN 'publicada y borrador'
                         WHEN p.published_revision_id = r.id THEN 'publicada'
                         WHEN p.draft_revision_id = r.id THEN 'borrador'
                         ELSE 'revisión antigua' END AS state,
                    (p.published_revision_id = r.id OR p.draft_revision_id = r.id) AS blocking
               FROM post_media u
               JOIN post_revisions r ON r.id = u.post_revision_id
               JOIN posts p ON p.id = r.post_id
              WHERE u.media_id = ?
             UNION ALL
             SELECT CASE WHEN p.kind = 'news' THEN 'news' ELSE 'blog' END AS type, p.id, p.title, 'portada' AS state, TRUE AS blocking
               FROM posts p
              WHERE p.cover_media_id = ?
              ORDER BY blocking DESC, title",
            [$mediaId, $mediaId, $mediaId, $mediaId, $mediaId, $mediaId]
        );
        // Una página con varias revisiones antiguas aparece una vez por estado: se agrupa.
        $out = [];
        foreach ($rows as $row) {
            $key = $row['type'] . ':' . $row['id'] . ':' . $row['state'];
            $out[$key] ??= ['type' => (string) $row['type'], 'id' => (int) $row['id'], 'title' => (string) $row['title'],
                'state' => (string) $row['state'], 'blocking' => in_array($row['blocking'], [true, 1, '1', 't'], true)];
        }
        return array_values($out);
    }

    /**
     * Número de usos que bloquean el borrado, para varios medios (listado de la biblioteca).
     *
     * @param list<int> $mediaIds
     * @return array<int, int>
     */
    public function usageCounts(array $mediaIds): array
    {
        $ids = self::ids($mediaIds);
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->select(
            "SELECT u.media_id, COUNT(DISTINCT COALESCE('r' || p.id, 'l' || u.layout_part_id)) AS n
               FROM media_usages u
               LEFT JOIN page_revisions r ON r.id = u.page_revision_id
               LEFT JOIN pages p ON p.id = r.page_id AND (p.published_revision_id = r.id OR p.draft_revision_id = r.id)
              WHERE u.media_id IN ({$in}) AND (u.layout_part_id IS NOT NULL OR p.id IS NOT NULL)
              GROUP BY u.media_id",
            $ids
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['media_id']] = (int) $row['n'];
        }
        // Galerías de productos del catálogo (v2): también son usos que bloquean el borrado.
        foreach ($this->db->select("SELECT media_id, COUNT(*) AS n FROM product_media WHERE media_id IN ({$in}) GROUP BY media_id", $ids) as $row) {
            $out[(int) $row['media_id']] = ($out[(int) $row['media_id']] ?? 0) + (int) $row['n'];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array
    {
        foreach (['id', 'width', 'height', 'bytes'] as $k) {
            if (isset($row[$k])) {
                $row[$k] = (int) $row[$k];
            }
        }
        if (array_key_exists('duration_ms', $row)) {
            $row['duration_ms'] = $row['duration_ms'] === null ? null : (int) $row['duration_ms'];
        }
        if (array_key_exists('uploaded_by', $row)) {
            $row['uploaded_by'] = $row['uploaded_by'] === null ? null : (int) $row['uploaded_by'];
        }
        $variants = is_string($row['variants'] ?? null) ? json_decode($row['variants'], true) : ($row['variants'] ?? []);
        $row['variants'] = is_array($variants) ? $variants : [];
        return $row;
    }

    /** @param list<mixed> $ids @return list<int> */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }
}
