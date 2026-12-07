<?php
declare(strict_types=1);

namespace Kalyx\Domain\Menu;

use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/**
 * Dónde se usa cada menú (N4): partes y páginas (versión publicada o borrador) que contienen un
 * widget «menu» que lo apunta. Recorre los AST en PHP: mismo resultado en los tres motores y,
 * a la escala de un sitio (decenas o cientos de páginas), una sola pasada por petición.
 */
final class MenuUsage
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array{type: string, id: int, title: string}> */
    public function of(int $menuId): array
    {
        return $this->all()[$menuId] ?? [];
    }

    /**
     * Sin caché: borrar un menú debe comprobar el uso en el momento, dentro de su transacción.
     *
     * @return array<int, list<array{type: string, id: int, title: string}>> menú => usos
     */
    public function all(): array
    {
        $map = [];
        $add = static function (array $ids, string $type, int $id, string $title) use (&$map): void {
            foreach ($ids as $menuId) {
                $entry = ['type' => $type, 'id' => $id, 'title' => $title];
                if (!in_array($entry, $map[$menuId] ?? [], true)) {
                    $map[$menuId][] = $entry;
                }
            }
        };
        foreach ($this->db->select('SELECT id, name, structure FROM layout_parts ORDER BY name') as $row) {
            $add(self::menuIds($row['structure']), 'part', (int) $row['id'], (string) $row['name']);
        }
        foreach ($this->db->select('SELECT p.id, p.title, p.layout_structure AS published, r.structure AS draft
                                      FROM pages p LEFT JOIN page_revisions r ON r.id = p.draft_revision_id ORDER BY p.title') as $row) {
            $ids = array_unique([...self::menuIds($row['published']), ...self::menuIds($row['draft'])]);
            $add($ids, 'page', (int) $row['id'], (string) $row['title']);
        }
        return $map;
    }

    /** @return list<int> menús que referencian los widgets «menu» de una estructura */
    public static function menuIds(mixed $structure): array
    {
        $data = is_string($structure) ? json_decode($structure, true, 128) : $structure;
        $ids = [];
        $walk = static function (mixed $node) use (&$walk, &$ids): void {
            if (!is_array($node)) {
                return;
            }
            if (($node['widget'] ?? null) === 'menu' && is_int($node['props']['menu'] ?? null)) {
                $ids[] = $node['props']['menu'];
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($data);
        return array_values(array_unique($ids));
    }
}
