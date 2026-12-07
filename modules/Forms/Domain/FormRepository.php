<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/** Acceso a formularios, versiones, categorías y respuestas (consultas parametrizadas). */
final class FormRepository
{
    public const STATUSES = ['draft', 'published', 'closed'];
    public const SUBMISSION_STATUSES = ['new', 'read', 'archived'];

    public function __construct(private readonly Connection $db)
    {
    }

    // ------------------------------------------------------------ Formularios

    /** @return array<string, mixed>|null con fields (de la versión actual) y version */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM forms WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
        if ($row === null) {
            return null;
        }
        $row = self::hydrateForm($row);
        $version = $row['current_version_id'] !== null ? $this->version((int) $row['current_version_id']) : null;
        $row['fields'] = $version['fields'] ?? [];
        $row['version'] = $version['version'] ?? 0;
        $row['fields_hash'] = $version['fields_hash'] ?? '';
        return $row;
    }

    /** @return list<array<string, mixed>> con categoría, respuestas y última respuesta */
    public function all(?int $categoryId = null): array
    {
        $rows = $this->db->select(
            'SELECT f.*, c.name AS category_name, c.color AS category_color,
                    (SELECT COUNT(*) FROM form_submissions s WHERE s.form_id = f.id) AS submissions,
                    (SELECT COUNT(*) FROM form_submissions s WHERE s.form_id = f.id AND s.status = \'new\') AS unread,
                    (SELECT MAX(created_at) FROM form_submissions s WHERE s.form_id = f.id) AS last_submission
               FROM forms f LEFT JOIN form_categories c ON c.id = f.category_id'
            . ($categoryId !== null ? ' WHERE f.category_id = ?' : '') . ' ORDER BY f.name',
            $categoryId !== null ? [$categoryId] : []
        );
        return array_map(static fn (array $r): array => self::hydrateForm($r) + [
            'submissions' => (int) $r['submissions'], 'unread' => (int) $r['unread'],
        ], $rows);
    }

    /** @return list<array{id: int, name: string}> publicados, para el widget */
    public function published(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $this->db->select("SELECT id, name FROM forms WHERE status = 'published' ORDER BY name"));
    }

    /** @param array<string, mixed> $settings */
    public function create(string $name, ?int $categoryId, array $settings, int $userId): int
    {
        return (int) $this->db->insert('forms', [
            'name' => $name, 'category_id' => $categoryId, 'settings' => self::json($settings),
            'created_by' => $userId, 'updated_by' => $userId,
        ]);
    }

    /** @param array<string, mixed> $settings */
    public function updateMeta(int $id, string $name, ?int $categoryId, string $status, array $settings, int $userId): void
    {
        $this->db->execute('UPDATE forms SET name = ?, category_id = ?, status = ?, settings = ?, updated_by = ? WHERE id = ?',
            [$name, $categoryId, $status, self::json($settings), $userId, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('UPDATE forms SET current_version_id = NULL WHERE id = ?', [$id]);
        $this->db->execute('DELETE FROM forms WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------ Versiones

    /** @return array<string, mixed>|null */
    public function version(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT * FROM form_versions WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['form_id'] = (int) $row['form_id'];
        $row['version'] = (int) $row['version'];
        $row['fields'] = json_decode((string) $row['fields'], true) ?: [];
        return $row;
    }

    /** @return list<array<string, mixed>> todas las versiones de un formulario (para exportar) */
    public function versions(int $formId): array
    {
        return array_map(fn (array $r): array => $this->version((int) $r['id']),
            $this->db->select('SELECT id FROM form_versions WHERE form_id = ? ORDER BY version', [$formId]));
    }

    /** @param list<array<string, mixed>> $fields */
    public function addVersion(int $formId, array $fields, string $hash, int $userId): int
    {
        $next = (int) $this->db->scalar('SELECT COALESCE(MAX(version), 0) + 1 FROM form_versions WHERE form_id = ?', [$formId]);
        $id = (int) $this->db->insert('form_versions', [
            'form_id' => $formId, 'version' => $next, 'fields' => self::json($fields), 'fields_hash' => $hash, 'created_by' => $userId,
        ]);
        $this->db->execute('UPDATE forms SET current_version_id = ? WHERE id = ?', [$id, $formId]);
        return $id;
    }

    /** @param list<array<string, mixed>> $fields */
    public function replaceVersion(int $versionId, array $fields, string $hash): void
    {
        $this->db->execute('UPDATE form_versions SET fields = ?, fields_hash = ? WHERE id = ?', [self::json($fields), $hash, $versionId]);
    }

    public function versionHasSubmissions(int $versionId): bool
    {
        return (bool) $this->db->scalar('SELECT EXISTS (SELECT 1 FROM form_submissions WHERE version_id = ?)', [$versionId]);
    }

    // ------------------------------------------------------------ Categorías

    /** @return list<array{id: int, name: string, color: string, forms: int}> */
    public function categories(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'color' => (string) $r['color'], 'forms' => (int) $r['forms']],
            $this->db->select('SELECT c.*, (SELECT COUNT(*) FROM forms f WHERE f.category_id = c.id) AS forms FROM form_categories c ORDER BY c.name'));
    }

    public function categoryExists(int $id): bool
    {
        return (bool) $this->db->scalar('SELECT EXISTS (SELECT 1 FROM form_categories WHERE id = ?)', [$id]);
    }

    public function saveCategory(?int $id, string $name, string $color): int
    {
        if ($id === null) {
            return (int) $this->db->insert('form_categories', ['name' => $name, 'color' => $color]);
        }
        $this->db->execute('UPDATE form_categories SET name = ?, color = ? WHERE id = ?', [$name, $color, $id]);
        return $id;
    }

    public function deleteCategory(int $id): void
    {
        $this->db->execute('DELETE FROM form_categories WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------ Respuestas

    /** @param array<string, mixed> $data */
    public function addSubmission(int $formId, int $versionId, array $data, ?int $pageId): int
    {
        return (int) $this->db->insert('form_submissions', [
            'form_id' => $formId, 'version_id' => $versionId, 'data' => self::json($data), 'page_id' => $pageId,
        ]);
    }

    public function countSubmissions(int $formId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM form_submissions WHERE form_id = ?', [$formId]);
    }

    /**
     * @param array{status?: string, from?: string, to?: string, q?: string} $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function submissions(int $formId, array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->submissionWhere($formId, $filters);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM form_submissions s WHERE {$where}", $params);
        $rows = $this->db->select("SELECT s.*, p.title AS page_title FROM form_submissions s LEFT JOIN pages p ON p.id = s.page_id
            WHERE {$where} ORDER BY s.created_at DESC, s.id DESC" . ($limit > 0 ? ' LIMIT ? OFFSET ?' : ''),
            $limit > 0 ? [...$params, $limit, max(0, $offset)] : $params);
        return ['items' => array_map(self::hydrateSubmission(...), $rows), 'total' => $total];
    }

    /** @return array<string, mixed>|null */
    public function submission(int $formId, int $id): ?array
    {
        $row = $this->db->selectOne('SELECT s.*, p.title AS page_title FROM form_submissions s LEFT JOIN pages p ON p.id = s.page_id
            WHERE s.form_id = ? AND s.id = ?', [$formId, $id]);
        return $row === null ? null : self::hydrateSubmission($row);
    }

    /**
     * Resumen de un campo sobre las respuestas filtradas (F8). La clave del campo (f_xxxxxxxx)
     * la valida el driver antes de incrustarla en la ruta JSON (ADR-0038).
     *
     * @param array<string, mixed> $field
     * @param array{status?: string, from?: string, to?: string, q?: string} $filters
     * @return array<string, mixed>
     */
    public function summary(int $formId, array $field, array $filters): array
    {
        $d = $this->db->driver();
        [$where, $params] = $this->submissionWhere($formId, $filters);
        $v = $d->jsonText('s.data', (string) $field['key']);
        $num = $d->castNumber($v);
        $answered = (int) $this->db->scalar("SELECT COUNT(*) FROM form_submissions s WHERE {$where} AND {$v} IS NOT NULL", $params);
        $out = ['answered' => $answered];
        $counts = function () use ($where, $params, $v): array {
            $rows = $this->db->select("SELECT {$v} AS v, COUNT(*) AS n FROM form_submissions s WHERE {$where} AND {$v} IS NOT NULL GROUP BY v ORDER BY n DESC", $params);
            $res = [];
            foreach ($rows as $r) {
                $res[(string) $r['v']] = (int) $r['n'];
            }
            return $res;
        };
        switch ($field['type']) {
            case 'select':
            case 'radio':
            case 'yesno':
            case 'consent':
                $out['counts'] = $counts();
                break;
            case 'checkboxes':
                $rows = $this->db->select('SELECT o.v, COUNT(*) AS n FROM form_submissions s '
                    . $d->jsonArrayElements('s.data', (string) $field['key'], 'o')
                    . " WHERE {$where} GROUP BY o.v ORDER BY n DESC", $params);
                $out['counts'] = [];
                foreach ($rows as $r) {
                    $out['counts'][(string) $r['v']] = (int) $r['n'];
                }
                break;
            case 'rating':
            case 'scale':
            case 'number':
                $row = $this->db->selectOne("SELECT AVG({$num}) AS avg, MIN({$num}) AS min, MAX({$num}) AS max
                    FROM form_submissions s WHERE {$where} AND {$v} IS NOT NULL", $params);
                $out += ['avg' => $row['avg'] !== null ? (float) $row['avg'] : null, 'min' => $row['min'] !== null ? (float) $row['min'] : null, 'max' => $row['max'] !== null ? (float) $row['max'] : null];
                if ($field['type'] !== 'number') {
                    $out['counts'] = $counts();
                }
                break;
            case 'date':
                $row = $this->db->selectOne("SELECT MIN({$v}) AS min, MAX({$v}) AS max FROM form_submissions s WHERE {$where} AND {$v} IS NOT NULL", $params);
                $out += ['min' => $row['min'], 'max' => $row['max']];
                break;
            case 'text':
            case 'textarea':
                $out['latest'] = array_column($this->db->select("SELECT {$v} AS v FROM form_submissions s WHERE {$where} AND {$v} IS NOT NULL
                    ORDER BY s.created_at DESC, s.id DESC LIMIT 5", $params), 'v');
                break;
        }
        return $out;
    }

    /** @return array<int, int> formulario => días de retención (solo los que tienen) */
    public function retentionPolicies(?int $formId = null): array
    {
        $days = $this->db->driver()->castInteger($this->db->driver()->jsonText('settings', 'retention_days'));
        $rows = $this->db->select("SELECT id, {$days} AS days FROM forms
            WHERE COALESCE({$days}, 0) > 0" . ($formId !== null ? ' AND id = ?' : ''), $formId !== null ? [$formId] : []);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = (int) $row['days'];
        }
        return $out;
    }

    public function deleteOlderThan(int $formId, int $days): int
    {
        return $this->db->execute('DELETE FROM form_submissions WHERE form_id = ? AND created_at < ' . $this->db->driver()->daysAgo(), [$formId, $days]);
    }

    public function setSubmissionStatus(int $id, string $status): void
    {
        $this->db->execute('UPDATE form_submissions SET status = ? WHERE id = ?', [$status, $id]);
    }

    public function deleteSubmission(int $id): void
    {
        $this->db->execute('DELETE FROM form_submissions WHERE id = ?', [$id]);
    }

    /**
     * @param array{status?: string, from?: string, to?: string, q?: string} $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function submissionWhere(int $formId, array $filters): array
    {
        $where = ['s.form_id = ?'];
        $params = [$formId];
        if (in_array($filters['status'] ?? '', self::SUBMISSION_STATUSES, true)) {
            $where[] = 's.status = ?';
            $params[] = $filters['status'];
        }
        foreach (['from' => '>=', 'to' => '<'] as $key => $op) {
            $d = isset($filters[$key]) ? \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $filters[$key]) : false;
            if ($d !== false) {
                $where[] = "s.created_at {$op} ?";
                $params[] = ($key === 'to' ? $d->modify('+1 day') : $d)->format('Y-m-d');
            }
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = 'LOWER(' . $this->db->driver()->jsonAsText('s.data') . ") LIKE ? ESCAPE '!'";
            $params[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(mb_substr($q, 0, 100))) . '%';
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function hydrateForm(array $row): array
    {
        foreach (['id', 'category_id', 'current_version_id', 'created_by', 'updated_by'] as $k) {
            if (array_key_exists($k, $row)) {
                $row[$k] = $row[$k] === null ? null : (int) $row[$k];
            }
        }
        $row['settings'] = is_string($row['settings'] ?? null) ? (json_decode($row['settings'], true) ?: []) : ($row['settings'] ?? []);
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function hydrateSubmission(array $row): array
    {
        foreach (['id', 'form_id', 'version_id', 'page_id'] as $k) {
            $row[$k] = $row[$k] === null ? null : (int) $row[$k];
        }
        $row['data'] = json_decode((string) $row['data'], true) ?: [];
        return $row;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
