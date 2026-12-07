<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/**
 * Partes reutilizables: cabeceras, pies y sidebars (ADR-0014).
 * También es el PartProvider del renderizador (con caché por petición).
 */
final class LayoutPartRepository implements PartProvider
{
    public const REGIONS = ['header', 'footer', 'sidebar'];

    /** @var array<string, array{id: int, structure: array<string, mixed>}|null> */
    private array $cache = [];

    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * $id: un id, 'default' (la por defecto del idioma principal) o 'default:<idioma>' (la por
     * defecto de ese idioma; ADR-0043, M7). El renderizador cae a 'default' si no hay.
     */
    public function find(string $region, int|string $id): ?array
    {
        $key = $region . ':' . $id;
        if (!array_key_exists($key, $this->cache)) {
            $locale = is_string($id) && preg_match('/^default:([a-z]{2}(?:-[A-Z]{2})?)$/', $id, $m) ? $m[1] : ($id === 'default' ? '' : null);
            $row = $locale !== null
                ? $this->db->selectOne('SELECT id, structure FROM layout_parts WHERE region = ? AND locale = ? AND is_default = TRUE', [$region, $locale])
                : (is_int($id) ? $this->db->selectOne('SELECT id, structure FROM layout_parts WHERE id = ? AND region = ?', [$id, $region]) : null);
            $this->cache[$key] = $row === null ? null : ['id' => (int) $row['id'], 'structure' => self::decode($row['structure'])];
        }
        return $this->cache[$key];
    }

    /** Región de una parte (para validar referencias), o null si no existe. */
    public function regionOf(int $id): ?string
    {
        $region = $this->db->scalar('SELECT region FROM layout_parts WHERE id = ?', [$id]);
        return is_string($region) ? $region : null;
    }

    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $row = $this->db->selectOne(
            'SELECT p.*, u.email AS updated_by_email FROM layout_parts p LEFT JOIN users u ON u.id = p.updated_by WHERE p.id = ?',
            [$id]
        );
        if ($row !== null) {
            $row['structure'] = self::decode($row['structure']);
        }
        return $row;
    }

    /** @return list<array<string, mixed>> sin la estructura */
    public function all(?string $region = null): array
    {
        return $this->db->select(
            'SELECT id, name, region, locale, is_default, structure_hash, updated_at FROM layout_parts'
            . ($region !== null ? ' WHERE region = ?' : '') . ' ORDER BY region, locale, is_default DESC, LOWER(name)',
            $region !== null ? [$region] : []
        );
    }

    public function create(string $name, string $region, array $structure, string $hash, bool $isDefault, ?int $userId, string $locale = ''): int
    {
        $this->cache = [];
        return (int) $this->db->insert('layout_parts', [
            'name' => $name,
            'region' => $region,
            'locale' => $locale,
            'structure' => LayoutValidator::encode($structure),
            'structure_hash' => $hash,
            'is_default' => $isDefault,
            'updated_by' => $userId,
        ]);
    }

    public function update(int $id, string $name, array $structure, string $hash, ?int $userId): void
    {
        $this->cache = [];
        $this->db->execute(
            'UPDATE layout_parts SET name = ?, structure = ?, structure_hash = ?, updated_by = ? WHERE id = ?',
            [$name, LayoutValidator::encode($structure), $hash, $userId, $id]
        );
    }

    /** Marca la parte como la de por defecto de su región e idioma (y desmarca la anterior). */
    public function makeDefault(int $id, string $region, string $locale = ''): void
    {
        $this->cache = [];
        $this->db->execute('UPDATE layout_parts SET is_default = FALSE WHERE region = ? AND locale = ? AND is_default = TRUE AND id <> ?', [$region, $locale, $id]);
        $this->db->execute('UPDATE layout_parts SET is_default = TRUE WHERE id = ?', [$id]);
    }

    public function unsetDefault(int $id): void
    {
        $this->cache = [];
        $this->db->execute('UPDATE layout_parts SET is_default = FALSE WHERE id = ?', [$id]);
    }

    public function delete(int $id): void
    {
        $this->cache = [];
        $this->db->execute('DELETE FROM layout_parts WHERE id = ?', [$id]);
    }

    public function countByRegion(string $region): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM layout_parts WHERE region = ?', [$region]);
    }

    /**
     * Páginas cuya versión publicada o cuyo borrador usan la parte.
     * Si es la de por defecto, también las que heredan la región ("part": "default").
     *
     * @return list<array{id: int, title: string, slug: string}>
     */
    public function usage(int $id, string $region, bool $isDefault): array
    {
        if (!in_array($region, self::REGIONS, true)) {
            throw new \InvalidArgumentException('Región no válida.');
        }
        // $region está validada contra REGIONS: no viene del usuario. Mismo SQL en los dos motores
        // (ADR-0038): la condición se aplica a la versión publicada y al borrador de cada página.
        $d = $this->db->driver();
        if ($region === 'sidebar') {
            $path = ['regions', 'sidebars'];
            $values = [json_encode([['part' => $id]], JSON_THROW_ON_ERROR)];
        } else {
            $path = ['regions', $region, 'part'];
            $values = $isDefault ? [(string) $id, '"default"'] : [(string) $id];
        }
        $match = static function (string $column) use ($d, $path, $values): string {
            return '(' . implode(' OR ', array_fill(0, count($values), $d->jsonContains($column, $path))) . ')';
        };
        return $this->db->select(
            "SELECT DISTINCT p.id, p.title, p.slug
               FROM pages p
               LEFT JOIN page_revisions d ON d.id = p.draft_revision_id
              WHERE {$match('p.layout_structure')} OR (d.structure IS NOT NULL AND {$match('d.structure')})
              ORDER BY p.title",
            [...$values, ...$values]
        );
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true, 64) : $json;
        return is_array($data) ? $data : [];
    }
}
