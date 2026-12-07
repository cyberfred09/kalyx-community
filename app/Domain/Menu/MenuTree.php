<?php
declare(strict_types=1);

namespace Kalyx\Domain\Menu;

use Kalyx\Core\Security\Escaper;

defined('KALYX_ENTRY') || exit;

/**
 * Árbol de un menú (docs/diseno/menus.md, N1–N3). Valida y normaliza lo que envía el gestor:
 *
 *   [{id: "m_ab12cd34", type: "page"|"link"|"heading", label, page_id?, url?, new_tab?, children: [...]}]
 *
 * - Como mucho MAX_DEPTH niveles y MAX_ITEMS elementos en total.
 * - Página: por id (la URL se calcula al pintar). Enlace: http(s), mailto:, tel:, ruta o #ancla,
 *   nunca javascript:/data: (Escaper::safeUrl). Encabezado: solo texto.
 * - Ids estables «m_» + 8 caracteres; los que faltan, no son válidos o se repiten se regeneran.
 * - Claves en orden fijo: el mismo árbol produce siempre el mismo JSON (revisión estable).
 */
final class MenuTree
{
    public const MAX_DEPTH = 3;
    public const MAX_ITEMS = 100;
    public const MAX_LABEL = 80;
    public const MAX_URL = 500;
    public const TYPES = ['page', 'link', 'heading'];

    private int $count = 0;
    /** @var array<string, true> */
    private array $ids = [];
    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param callable(int): bool $pageExists
     * @return list<array<string, mixed>>
     * @throws MenuException
     */
    public static function normalize(mixed $items, callable $pageExists): array
    {
        $tree = new self();
        $out = $tree->level($items, 1, 'items', $pageExists);
        if ($tree->count > self::MAX_ITEMS) {
            $tree->errors['items'] = t('Un menú admite como máximo {n} elementos.', ['n' => self::MAX_ITEMS]);
        }
        if ($tree->errors !== []) {
            throw new MenuException($tree->errors);
        }
        return $out;
    }

    /** Ids de las páginas que enlaza el árbol. @param list<array<string, mixed>> $items @return list<int> */
    public static function pageIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (($item['type'] ?? '') === 'page') {
                $ids[] = (int) $item['page_id'];
            }
            array_push($ids, ...self::pageIds($item['children'] ?? []));
        }
        return array_values(array_unique($ids));
    }

    /** Número de elementos (todos los niveles). @param list<array<string, mixed>> $items */
    public static function count(array $items): int
    {
        $n = 0;
        foreach ($items as $item) {
            $n += 1 + self::count($item['children'] ?? []);
        }
        return $n;
    }

    /** @return list<array<string, mixed>> */
    private function level(mixed $items, int $depth, string $path, callable $pageExists): array
    {
        if (!is_array($items) || !array_is_list($items)) {
            $this->errors[$path] = t('Se esperaba una lista de elementos.');
            return [];
        }
        $out = [];
        foreach ($items as $i => $raw) {
            $p = "{$path}.{$i}";
            if (++$this->count > self::MAX_ITEMS) {
                return $out;
            }
            if (!is_array($raw)) {
                $this->errors[$p] = t('Elemento no válido.');
                continue;
            }
            $type = (string) ($raw['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                $this->errors[$p . '.type'] = t('Tipo de elemento no válido.');
                continue;
            }
            $label = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($raw['label'] ?? '')));
            if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {
                $this->errors[$p . '.label'] = t('El texto es obligatorio (máx. {n} caracteres).', ['n' => self::MAX_LABEL]);
            }
            $item = ['id' => $this->id($raw['id'] ?? null), 'type' => $type, 'label' => $label];
            if ($type === 'page') {
                $pageId = filter_var($raw['page_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($pageId === false || !$pageExists($pageId)) {
                    $this->errors[$p . '.page_id'] = t('Elige una página que exista.');
                }
                $item['page_id'] = $pageId === false ? 0 : $pageId;
            } elseif ($type === 'link') {
                $url = trim((string) ($raw['url'] ?? ''));
                if (!self::validUrl($url)) {
                    $this->errors[$p . '.url'] = t('Dirección no válida: usa https://…, mailto:, tel:, una ruta (/contacto) o un ancla (#seccion).');
                }
                $item['url'] = $url;
                $item['new_tab'] = ($raw['new_tab'] ?? false) === true;
            }
            $children = $raw['children'] ?? [];
            if ($children !== [] && $depth >= self::MAX_DEPTH) {
                $this->errors[$p . '.children'] = t('Como máximo {n} niveles.', ['n' => self::MAX_DEPTH]);
                $children = [];
            }
            $item['children'] = $this->level($children, $depth + 1, $p . '.children', $pageExists);
            $out[] = $item;
        }
        return $out;
    }

    public static function validUrl(string $url): bool
    {
        // Sin barras invertidas: los navegadores las convierten en «/» y «/\otro.dominio» parecería
        // una ruta del sitio pero llevaría fuera (revisión de seguridad de L4, B1).
        if ($url === '' || mb_strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7F\\\\]/', $url) || Escaper::safeUrl($url) === '#' && $url !== '#') {
            return false;
        }
        return (bool) preg_match('~^(https?://[^/?#]+|mailto:[^@\s]+@[^@\s]+|tel:\+?[0-9().\- ]{3,}|/(?!/)|#)~i', $url);
    }

    private function id(mixed $id): string
    {
        $id = is_string($id) && preg_match('/^m_[a-z0-9]{8}$/', $id) && !isset($this->ids[$id]) ? $id : null;
        while ($id === null || isset($this->ids[$id])) {
            $id = 'm_' . substr(bin2hex(random_bytes(5)), 0, 8);
        }
        $this->ids[$id] = true;
        return $id;
    }
}
