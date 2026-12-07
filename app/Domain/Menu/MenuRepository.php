<?php
declare(strict_types=1);

namespace Kalyx\Domain\Menu;

use Kalyx\Core\Database\Connection;

defined('KALYX_ENTRY') || exit;

/** Acceso a navigation_menus (SQL portable, ADR-0038). */
final class MenuRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<array{id: int, name: string, locale: string, translation_of: ?int, items: list<array<string, mixed>>, updated_at: ?string}> */
    public function all(): array
    {
        return array_map(self::hydrate(...), $this->db->select('SELECT id, name, locale, translation_of, items, updated_at FROM navigation_menus ORDER BY name, id'));
    }

    /** @return array{id: int, name: string, locale: string, translation_of: ?int, items: list<array<string, mixed>>, updated_at: ?string}|null */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->selectOne('SELECT id, name, locale, translation_of, items, updated_at FROM navigation_menus WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    public function count(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM navigation_menus');
    }

    public function nameTaken(string $name, int $exceptId = 0): bool
    {
        return $this->db->scalar('SELECT 1 FROM navigation_menus WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $exceptId]) !== null;
    }

    /** @param list<array<string, mixed>> $items */
    public function create(string $name, ?int $userId, string $locale = '', array $items = [], ?int $translationOf = null): int
    {
        return (int) $this->db->insert('navigation_menus', ['name' => $name, 'locale' => $locale, 'items' => self::json($items), 'updated_by' => $userId, 'translation_of' => $translationOf]);
    }

    /** Menú original del grupo de versiones de un menú (él mismo si es el original). */
    public static function groupOf(array $menu): int
    {
        return $menu['translation_of'] ?? $menu['id'];
    }

    /**
     * Versión de un menú en un idioma (ADR-0043, M8): el propio menú si ya es de ese idioma, la
     * versión del mismo grupo en ese idioma o null si no la hay.
     *
     * @param array<string, mixed> $menu
     * @return array<string, mixed>|null
     */
    public function versionIn(array $menu, string $locale): ?array
    {
        if ($menu['locale'] === $locale) {
            return $menu;
        }
        $group = self::groupOf($menu);
        $id = $this->db->scalar('SELECT id FROM navigation_menus WHERE locale = ? AND (id = ? OR translation_of = ?) ORDER BY id LIMIT 1', [$locale, $group, $group]);
        return $id === null ? null : $this->find((int) $id);
    }

    /** @return array<string, int> idioma => id de cada versión del grupo (incluido el original) */
    public function versions(int $group): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, locale FROM navigation_menus WHERE id = ? OR translation_of = ? ORDER BY id', [$group, $group]) as $r) {
            $out[(string) $r['locale']] ??= (int) $r['id'];
        }
        return $out;
    }

    public function setTranslationOf(int $id, ?int $original): void
    {
        $this->db->execute('UPDATE navigation_menus SET translation_of = ? WHERE id = ?', [$original, $id]);
    }

    /** @param list<array<string, mixed>> $items */
    public function update(int $id, string $name, array $items, int $userId): void
    {
        $this->db->execute('UPDATE navigation_menus SET name = ?, items = ?, updated_by = ? WHERE id = ?',
            [$name, self::json($items), $userId, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM navigation_menus WHERE id = ?', [$id]);
    }

    /** @param list<array<string, mixed>> $items */
    public static function json(array $items): string
    {
        return json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $row @return array{id: int, name: string, locale: string, translation_of: ?int, items: list<array<string, mixed>>, updated_at: ?string} */
    private static function hydrate(array $row): array
    {
        $items = is_string($row['items']) ? json_decode($row['items'], true, 64) : $row['items'];
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'locale' => (string) ($row['locale'] ?? ''),
            'translation_of' => isset($row['translation_of']) ? (int) $row['translation_of'] : null,
            'items' => is_array($items) ? array_values($items) : [],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }
}
