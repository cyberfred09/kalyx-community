<?php
declare(strict_types=1);

namespace Kalyx\Domain\Menu;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;

defined('KALYX_ENTRY') || exit;

/**
 * Gestión de menús (N1–N4): crear, guardar el árbol entero con bloqueo optimista y borrar si no
 * se usa. Todo auditado (menu.created, menu.updated, menu.deleted).
 */
final class MenuService
{
    public const MAX_MENUS = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly MenuRepository $menus,
        private readonly MenuUsage $usage,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @param array<string, mixed> $actor */
    public function create(array $actor, string $name, string $ip, string $ua): int
    {
        $name = self::name($name);
        return $this->db->transaction(function () use ($actor, $name, $ip, $ua): int {
            $this->db->transactionLock('menus');
            if ($this->menus->count() >= self::MAX_MENUS) {
                throw new MenuException(['name' => t('Se admiten como máximo {n} menús.', ['n' => self::MAX_MENUS])]);
            }
            if ($this->menus->nameTaken($name)) {
                throw new MenuException(['name' => t('Ya existe un menú llamado «{nombre}».', ['nombre' => $name])]);
            }
            $id = $this->menus->create($name, (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'menu.created', 'menu', (string) $id, ['name' => $name], $ip, $ua);
            return $id;
        });
    }

    /**
     * «Crear versión en <idioma>» (ADR-0043, M8): copia el menú para traducir sus textos. Los
     * enlaces a páginas apuntan a su traducción en ese idioma si ya existe (al pintarse, además,
     * el widget siempre busca la traducción). $locale ya validado por el controlador.
     *
     * @param array<string, mixed> $actor
     */
    public function copyForLocale(array $actor, int $id, string $locale, string $languageName, string $ip, string $ua): int
    {
        return $this->db->transaction(function () use ($actor, $id, $locale, $languageName, $ip, $ua): int {
            $this->db->transactionLock('menus');
            $menu = $this->menus->find($id) ?? throw new MenuException(['name' => t('El menú no existe.')], 404);
            if ($menu['locale'] === $locale) {
                throw new MenuException(['name' => t('El menú ya está en ese idioma.')]);
            }
            $group = MenuRepository::groupOf($menu);
            if (isset($this->menus->versions($group)[$locale])) {
                throw new MenuException(['name' => t('Ese menú ya tiene una versión en ese idioma.')]);
            }
            if ($this->menus->count() >= self::MAX_MENUS) {
                throw new MenuException(['name' => t('Se admiten como máximo {n} menús.', ['n' => self::MAX_MENUS])]);
            }
            $base = mb_substr($menu['name'] . ' (' . $languageName . ')', 0, 95);
            $name = $base;
            for ($i = 2; $this->menus->nameTaken($name); $i++) {
                $name = $base . ' ' . $i;
            }
            $items = $this->translateLinks($menu['items'], $locale);
            // La versión recuerda su original (el del grupo): el widget «Menú» la elige sola en ese idioma.
            $newId = $this->menus->create($name, (int) $actor['id'], $locale, $items, $group);
            $this->audit->record((int) $actor['id'], 'menu.created', 'menu', (string) $newId, ['name' => $name, 'locale' => $locale, 'from' => $id], $ip, $ua);
            return $newId;
        });
    }

    /**
     * Enlaza a mano un menú de otro idioma como versión de un menú del idioma principal, o lo
     * desenlaza ($original null). Para los menús creados antes de existir el enlace.
     *
     * @param array<string, mixed> $actor
     */
    public function link(array $actor, int $id, ?int $original, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $original, $ip, $ua): void {
            $this->db->transactionLock('menus');
            $menu = $this->menus->find($id) ?? throw new MenuException(['name' => t('El menú no existe.')], 404);
            if ($original !== null) {
                $orig = $this->menus->find($original);
                if ($orig === null || $orig['id'] === $id || $orig['locale'] !== '' || $orig['translation_of'] !== null || $menu['locale'] === '') {
                    throw new MenuException(['name' => t('Elige un menú del idioma principal para un menú de otro idioma.')]);
                }
                $taken = $this->menus->versions($original)[$menu['locale']] ?? null;
                if ($taken !== null && $taken !== $id) {
                    throw new MenuException(['name' => t('Ese menú ya tiene una versión en ese idioma.')]);
                }
            }
            if ($menu['translation_of'] === $original) {
                return;
            }
            $this->menus->setTranslationOf($id, $original);
            $this->audit->record((int) $actor['id'], 'menu.updated', 'menu', (string) $id, ['translation_of' => [$menu['translation_of'], $original]], $ip, $ua);
        });
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function translateLinks(array $items, string $locale): array
    {
        foreach ($items as &$item) {
            if (($item['type'] ?? '') === 'page') {
                $page = $this->db->selectOne('SELECT id, translation_of FROM pages WHERE id = ?', [(int) $item['page_id']]);
                if ($page !== null) {
                    $group = $page['translation_of'] === null ? (int) $page['id'] : (int) $page['translation_of'];
                    $target = $this->db->scalar('SELECT id FROM pages WHERE locale = ? AND (id = ? OR translation_of = ?)', [$locale, $group, $group]);
                    if ($target !== null) {
                        $item['page_id'] = (int) $target;
                    }
                }
            }
            if (isset($item['children']) && is_array($item['children'])) {
                $item['children'] = $this->translateLinks($item['children'], $locale);
            }
        }
        unset($item);
        return $items;
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input name, items, revision
     * @return array{revision: string, items: list<array<string, mixed>>}
     */
    public function save(array $actor, int $id, array $input, string $ip, string $ua): array
    {
        $errors = [];
        try {
            $name = self::name((string) ($input['name'] ?? ''));
        } catch (MenuException $e) {
            $errors += $e->errors();
            $name = '';
        }
        try {
            $items = MenuTree::normalize($input['items'] ?? null, fn (int $pageId): bool => $this->pageExists($pageId));
        } catch (MenuException $e) {
            $errors += $e->errors();
            $items = [];
        }
        if ($errors !== []) {
            throw new MenuException($errors);
        }
        return $this->db->transaction(function () use ($actor, $id, $input, $name, $items, $ip, $ua): array {
            $menu = $this->menus->find($id, true) ?? throw new MenuException(['menu' => t('El menú no existe.')], 404);
            if (!is_string($input['revision'] ?? null) || !hash_equals(self::revision($menu), $input['revision'])) {
                throw new MenuException(['menu' => t('El menú ha cambiado desde que lo abriste (otra persona o pestaña guardó antes). Recarga la página.')], 409);
            }
            if ($name !== $menu['name'] && $this->menus->nameTaken($name, $id)) {
                throw new MenuException(['name' => t('Ya existe un menú llamado «{nombre}».', ['nombre' => $name])]);
            }
            $this->menus->update($id, $name, $items, (int) $actor['id']);
            $diff = ['items' => [MenuTree::count($menu['items']), MenuTree::count($items)]];
            if ($name !== $menu['name']) {
                $diff['name'] = [$menu['name'], $name];
            }
            $this->audit->record((int) $actor['id'], 'menu.updated', 'menu', (string) $id, $diff, $ip, $ua);
            $fresh = ['id' => $id, 'name' => $name, 'items' => $items, 'updated_at' => null];
            return ['revision' => self::revision($fresh), 'items' => $items];
        });
    }

    /**
     * Cambia solo las etiquetas (traducción de un menú): misma estructura, enlaces y orden.
     * No vuelve a validar los enlaces, para que un elemento que apunta a una página ya borrada
     * (el menú lo omite al pintarse) no impida traducir el resto. $labels en el orden del árbol.
     *
     * @param array<string, mixed> $actor
     * @param list<string> $labels
     */
    public function relabel(array $actor, int $id, array $labels, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $labels, $ip, $ua): void {
            $menu = $this->menus->find($id, true) ?? throw new MenuException(['menu' => t('El menú no existe.')], 404);
            $n = 0;
            $changed = 0;
            $apply = static function (array $items) use (&$apply, &$n, &$changed, $labels): array {
                foreach ($items as $k => $item) {
                    $new = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags((string) ($labels[$n++] ?? ''))));
                    if ($new !== '' && mb_strlen($new) <= MenuTree::MAX_LABEL && $new !== $item['label']) {
                        $items[$k]['label'] = $new;
                        $changed++;
                    }
                    $items[$k]['children'] = $apply($item['children'] ?? []);
                }
                return $items;
            };
            $items = $apply($menu['items']);
            if ($changed > 0) {
                $this->menus->update($id, (string) $menu['name'], $items, (int) $actor['id']);
                $this->audit->record((int) $actor['id'], 'menu.updated', 'menu', (string) $id, ['labels' => $changed], $ip, $ua);
            }
        });
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $menu = $this->menus->find($id, true) ?? throw new MenuException(['menu' => t('El menú no existe.')], 404);
            $uses = $this->usage->of($id);
            if ($uses !== []) {
                $where = implode(', ', array_map(static fn (array $u): string => ($u['type'] === 'part' ? t('parte «{nombre}»', ['nombre' => $u['title']]) : t('página «{nombre}»', ['nombre' => $u['title']])), array_slice($uses, 0, 5)));
                throw new MenuException(['menu' => t('No se puede borrar: se usa en {lista}. Quita antes el widget.', ['lista' => $where . (count($uses) > 5 ? '…' : '')])], 409);
            }
            $this->menus->delete($id);
            $this->audit->record((int) $actor['id'], 'menu.deleted', 'menu', (string) $id,
                ['name' => $menu['name'], 'items' => MenuTree::count($menu['items'])], $ip, $ua);
        });
    }

    /**
     * Revisión para el bloqueo optimista: hash del contenido (nombre y árbol), estable entre
     * motores aunque la BD reordene las claves del JSON.
     *
     * @param array{name: string, items: list<array<string, mixed>>} $menu
     */
    public static function revision(array $menu): string
    {
        return hash('sha256', json_encode([$menu['name'], self::canonical($menu['items'])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function pageExists(int $id): bool
    {
        return $this->db->scalar('SELECT 1 FROM pages WHERE id = ?', [$id]) !== null;
    }

    private static function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new MenuException(['name' => t('El nombre es obligatorio (máx. 100 caracteres).')]);
        }
        return $name;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return array_map(self::canonical(...), $value);
    }
}
