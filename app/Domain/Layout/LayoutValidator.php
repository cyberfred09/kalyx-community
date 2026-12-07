<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Domain\Layout\Widget\PropsValidator;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Valida y normaliza el AST de maquetación v1 (docs/diseno/layout-engine.md §3).
 *
 * El mismo recorrido sirve para dos modos:
 * - estricto (page(), part()): al guardar. Cualquier error lanza LayoutException
 *   con todas las rutas afectadas;
 * - tolerante (pageLenient(), partLenient()): al renderizar. Los nodos y las
 *   propiedades inválidos se omiten y el resto se conserva, así que un dato
 *   manipulado en la BD nunca llega a la salida ni tumba la página.
 *
 * La salida es siempre un AST normalizado: claves conocidas, en orden fijo, con
 * los valores por defecto y sin mapas vacíos. Por eso su JSON es canónico y su
 * hash sirve para detectar revisiones sin cambios.
 */
final class LayoutValidator
{
    public const VERSION = 1;
    public const MAX_BYTES = 262_144;
    public const MAX_NODES = 500;
    public const MAX_DEPTH = 8;
    public const MAX_SIDEBARS_PER_SIDE = 2;
    public const MAX_SIDEBAR_PERCENT = 60;
    public const MAX_SIDEBAR_PX = 720;
    public const BREAKPOINTS = ['md' => 1024, 'sm' => 640];
    public const SHARED_REGIONS = ['header', 'footer'];

    private ValidationErrors $errors;
    /** @var array<string, true> */
    private array $ids = [];
    private int $nodes = 0;
    /** @var (callable(int): ?string)|null devuelve la región de una parte o null si no existe */
    private $partRegion = null;

    /** Validación estricta (al guardar): comprueba además que los medios existen (ADR-0027). */
    private bool $strict = false;
    /** @var array<int, string|false> tipo de cada medio consultado en esta validación */
    private array $mediaKinds = [];

    public function __construct(
        private readonly WidgetRegistry $widgets,
        private readonly PropsValidator $props,
        private readonly ?MediaProvider $media = null,
    ) {
        $this->errors = new ValidationErrors();
    }

    /**
     * JSON → array con límites de tamaño y profundidad.
     *
     * @return array<mixed>
     * @throws LayoutException 413 si es demasiado grande, 422 si no es JSON válido
     */
    public static function decode(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new LayoutException([['path' => '', 'message' => t('La estructura supera {n} KB.', ['n' => self::MAX_BYTES / 1024])]], 413);
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new LayoutException([['path' => '', 'message' => t('JSON no válido: {error}', ['error' => $e->getMessage()])]]);
        }
        if (!is_array($data)) {
            throw new LayoutException([['path' => '', 'message' => t('Se esperaba un objeto JSON.')]]);
        }
        return $data;
    }

    /** JSON canónico de un AST ya normalizado. */
    public static function encode(array $structure): string
    {
        return json_encode($structure, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Hash del contenido, independiente del orden de las claves: JSONB las reordena al
     * guardar, así que una estructura leída de la BD y reenviada tal cual tiene el mismo hash.
     */
    public static function hash(array $structure): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return array_map($sort, $value);
        };
        return hash('sha256', self::encode($sort($structure)));
    }

    /**
     * Devuelve la estructura con el orden de claves del validador (legible en los editores).
     * Si ya no es válida (p. ej. una parte borrada), la devuelve tal cual para no perder nada.
     *
     * @param array<mixed> $structure
     * @return array<mixed>
     */
    public function tidy(array $structure, bool $isPart = false): array
    {
        try {
            return $isPart ? $this->part($structure) : $this->page($structure);
        } catch (LayoutException) {
            return $structure;
        }
    }

    // ------------------------------------------------------------ API pública

    /**
     * @param (callable(int): ?string)|null $partRegion para comprobar las partes referenciadas
     * @return array<string, mixed> AST de página normalizado
     * @throws LayoutException
     */
    public function page(mixed $structure, ?callable $partRegion = null): array
    {
        $result = $this->run(function () use ($structure): array {
            $this->prefetchMedia($structure);
            return $this->normalizePage($structure);
        }, $partRegion, true);
        if (!$this->errors->isEmpty()) {
            throw new LayoutException($this->errors->all());
        }
        return $result;
    }

    /**
     * Revisión de seguridad L3, B1: los tipos de todos los medios referenciados se consultan de
     * una vez (MediaProvider::kinds() trocea en bloques) en vez de una consulta por id.
     */
    private function prefetchMedia(mixed $structure): void
    {
        if ($this->media === null || !is_array($structure)) {
            return;
        }
        $ids = MediaRefs::collect($structure, $this->widgets);
        if ($ids === []) {
            return;
        }
        $kinds = $this->media->kinds($ids);
        foreach ($ids as $id) {
            $this->mediaKinds[$id] = $kinds[$id] ?? false;
        }
    }

    /**
     * @return array{structure: array<string, mixed>, errors: list<array{path: string, message: string}>}
     */
    public function pageLenient(mixed $structure, ?callable $partRegion = null): array
    {
        $result = $this->run(fn (): array => $this->normalizePage($structure), $partRegion);
        return ['structure' => $result, 'errors' => $this->errors->all()];
    }

    /**
     * Parte reutilizable: {"version": 1, "style": {…}, "spaces": […]}.
     *
     * @return array<string, mixed>
     * @throws LayoutException
     */
    public function part(mixed $structure): array
    {
        $result = $this->run(function () use ($structure): array {
            $this->prefetchMedia($structure);
            return $this->normalizePart($structure);
        }, null, true);
        if (!$this->errors->isEmpty()) {
            throw new LayoutException($this->errors->all());
        }
        return $result;
    }

    /** @return array{structure: array<string, mixed>, errors: list<array{path: string, message: string}>} */
    public function partLenient(mixed $structure): array
    {
        $result = $this->run(fn (): array => $this->normalizePart($structure));
        return ['structure' => $result, 'errors' => $this->errors->all()];
    }

    /**
     * @param callable(): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private function run(callable $work, ?callable $partRegion = null, bool $strict = false): array
    {
        $this->errors = new ValidationErrors();
        $this->ids = [];
        $this->nodes = 0;
        $this->partRegion = $partRegion;
        $this->strict = $strict;
        $this->mediaKinds = [];
        try {
            return $work();
        } finally {
            $this->partRegion = null;
            $this->strict = false;
        }
    }

    // ------------------------------------------------------------ Documento

    /** @return array<string, mixed> */
    private function normalizePage(mixed $doc): array
    {
        $out = ['version' => self::VERSION, 'settings' => self::defaultSettings(), 'regions' => [
            'header' => ['part' => 'default'],
            'center_body' => ['spaces' => []],
            'sidebars' => [],
            'footer' => ['part' => 'default'],
        ]];
        if (!$this->isObject($doc, '')) {
            return $out;
        }
        $this->allowKeys($doc, ['version', 'settings', 'regions'], '');
        if (($doc['version'] ?? null) !== self::VERSION) {
            $this->errors->add('version', t('Versión de estructura no soportada (se esperaba {v}).', ['v' => self::VERSION]));
            return $out;
        }
        $out['settings'] = $this->settings($doc['settings'] ?? [], 'settings');

        $regions = $doc['regions'] ?? [];
        if (!$this->isObject($regions, 'regions')) {
            return $out;
        }
        $this->allowKeys($regions, ['header', 'center_body', 'sidebars', 'footer'], 'regions');
        foreach (self::SHARED_REGIONS as $region) {
            $out['regions'][$region] = $this->sharedRegion($regions[$region] ?? ['part' => 'default'], "regions.{$region}", $region);
        }
        $out['regions']['center_body'] = $this->content($regions['center_body'] ?? [], 'regions.center_body');
        $out['regions']['sidebars'] = $this->sidebars($regions['sidebars'] ?? [], 'regions.sidebars');
        return $out;
    }

    /** @return array<string, mixed> */
    private function normalizePart(mixed $doc): array
    {
        $out = ['version' => self::VERSION, 'spaces' => []];
        if (!$this->isObject($doc, '')) {
            return $out;
        }
        if (($doc['version'] ?? null) !== self::VERSION) {
            $this->errors->add('version', t('Versión de estructura no soportada (se esperaba {v}).', ['v' => self::VERSION]));
            return $out;
        }
        return ['version' => self::VERSION] + $this->content($doc, '', ['version']);
    }

    /** @return array{max_width: array{value: int|float, unit: string}|string, stack_below: string, background?: string} */
    public static function defaultSettings(): array
    {
        return ['max_width' => ['value' => 1200, 'unit' => 'px'], 'stack_below' => 'md'];
    }

    /** @return array<string, mixed> */
    private function settings(mixed $settings, string $path): array
    {
        $out = self::defaultSettings();
        if (!$this->isObject($settings, $path)) {
            return $out;
        }
        $this->allowKeys($settings, ['max_width', 'stack_below', 'background', 'access'], $path);
        if (array_key_exists('max_width', $settings)) {
            $width = Style::length($settings['max_width'], 'page', "{$path}.max_width", $this->errors, false);
            if ($width !== null) {
                $out['max_width'] = $width;
            }
        }
        if (array_key_exists('stack_below', $settings)) {
            if (in_array($settings['stack_below'], ['md', 'sm'], true)) {
                $out['stack_below'] = $settings['stack_below'];
            } else {
                $this->errors->add("{$path}.stack_below", t('Valor no permitido. Válidos: md, sm.'));
            }
        }
        if (array_key_exists('background', $settings) && ($color = Style::color($settings['background'], "{$path}.background", $this->errors)) !== null) {
            $out['background'] = $color;
        }
        if (array_key_exists('access', $settings) && ($access = $this->access($settings['access'], "{$path}.access", true)) !== null) {
            $out['access'] = $access;
        }
        return $out;
    }

    /**
     * Contenido reservado (C12): {"rule": "members"|"plans"|"non_members", "plans": [ids], "teaser": false}.
     * La página entera no admite non_members (sería una página que los miembros no pueden ver).
     * Sin regla, no se guarda nada: visible para todos.
     *
     * @return array{rule: string, plans?: list<int>, teaser?: false}|null
     */
    private function access(mixed $access, string $path, bool $page): ?array
    {
        if (!$this->isObject($access, $path)) {
            return null;
        }
        $this->allowKeys($access, ['rule', 'plans', 'teaser'], $path);
        $rules = $page ? ['members', 'plans'] : ['members', 'plans', 'non_members'];
        $rule = $access['rule'] ?? null;
        if (!in_array($rule, $rules, true)) {
            $this->errors->add("{$path}.rule", t('Valor no permitido. Válidos: {lista}.', ['lista' => implode(', ', $rules)]));
            return null;
        }
        $out = ['rule' => $rule];
        if ($rule === 'plans') {
            $plans = $access['plans'] ?? null;
            if (!is_array($plans) || !array_is_list($plans) || $plans === [] || count($plans) > 50
                || array_filter($plans, static fn (mixed $id): bool => !is_int($id) || $id < 1) !== []) {
                $this->errors->add("{$path}.plans", t('Elige al menos un plan (máximo 50).'));
                return null;
            }
            $out['plans'] = array_values(array_unique($plans));
        }
        if (array_key_exists('teaser', $access)) {
            if (!is_bool($access['teaser'])) {
                $this->errors->add("{$path}.teaser", t('Se esperaba true o false.'));
            } elseif ($access['teaser'] === false && $rule !== 'non_members') {
                $out['teaser'] = false;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ Regiones

    /**
     * header / footer: {"part": "default"|id} · {"enabled": false} · {"style": …, "spaces": […]}.
     *
     * @return array<string, mixed>
     */
    private function sharedRegion(mixed $region, string $path, string $name): array
    {
        $fallback = ['part' => 'default'];
        if (!$this->isObject($region, $path)) {
            return $fallback;
        }
        if (array_key_exists('part', $region)) {
            $this->allowKeys($region, ['part'], $path);
            $part = $region['part'];
            if ($part === 'default') {
                return ['part' => 'default'];
            }
            return $this->partReference($part, $name, "{$path}.part") ? ['part' => $part] : $fallback;
        }
        if (array_key_exists('enabled', $region)) {
            $this->allowKeys($region, ['enabled'], $path);
            if ($region['enabled'] !== false) {
                $this->errors->add("{$path}.enabled", t('Solo se admite "enabled": false (para ocultar la región).'));
                return $fallback;
            }
            return ['enabled' => false];
        }
        return $this->content($region, $path);
    }

    /**
     * Contenido propio de una región: {"style": …, "spaces": […]}.
     *
     * @param list<string> $extraKeys claves que el llamador ya ha validado
     * @return array<string, mixed>
     */
    private function content(mixed $region, string $path, array $extraKeys = []): array
    {
        if (!$this->isObject($region, $path)) {
            return ['spaces' => []];
        }
        $this->allowKeys($region, ['style', 'spaces', ...$extraKeys], $path);
        $out = [];
        $style = Style::normalizeStyle($region['style'] ?? null, ValidationErrors::join($path, 'style'), $this->errors);
        if ($style !== []) {
            $out['style'] = $style;
        }
        $out['spaces'] = $this->children($region['spaces'] ?? [], ValidationErrors::join($path, 'spaces'), 1, true);
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function sidebars(mixed $list, string $path): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            $this->errors->add($path, t('Se esperaba una lista.'));
            return [];
        }
        $out = [];
        $perSide = ['left' => 0, 'right' => 0];
        $percent = 0.0;
        $pixels = 0.0;
        foreach ($list as $i => $sidebar) {
            $itemPath = ValidationErrors::join($path, $i);
            $normalized = $this->sidebar($sidebar, $itemPath);
            if ($normalized === null) {
                continue;
            }
            $side = $normalized['side'];
            $width = $normalized['width'];
            if ($perSide[$side] >= self::MAX_SIDEBARS_PER_SIDE) {
                $this->errors->add($itemPath, t('Máximo {n} sidebars por lado.', ['n' => self::MAX_SIDEBARS_PER_SIDE]));
                continue;
            }
            if ($width['unit'] === '%' && $percent + $width['value'] > self::MAX_SIDEBAR_PERCENT
                || $width['unit'] === 'px' && $pixels + $width['value'] > self::MAX_SIDEBAR_PX) {
                $this->errors->add("{$itemPath}.width", t('La suma de anchos de los sidebars no puede superar {pct} % ni {px} px: el centro necesita espacio.', ['pct' => self::MAX_SIDEBAR_PERCENT, 'px' => self::MAX_SIDEBAR_PX]));
                continue;
            }
            $perSide[$side]++;
            if ($width['unit'] === '%') {
                $percent += $width['value'];
            } else {
                $pixels += $width['value'];
            }
            $out[] = $normalized;
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function sidebar(mixed $sidebar, string $path): ?array
    {
        if (!$this->isObject($sidebar, $path)) {
            return null;
        }
        $this->allowKeys($sidebar, ['id', 'side', 'width', 'sticky', 'mobile', 'style', 'spaces', 'part'], $path);
        if (!$this->registerId($sidebar['id'] ?? null, 'b', "{$path}.id")) {
            return null;
        }
        if (!in_array($sidebar['side'] ?? null, ['left', 'right'], true)) {
            $this->errors->add("{$path}.side", t('Se esperaba "left" o "right".'));
            return null;
        }
        $width = array_key_exists('width', $sidebar)
            ? Style::length($sidebar['width'], 'sidebar', "{$path}.width", $this->errors)
            : ['value' => 260, 'unit' => 'px'];
        if ($width === null) {
            return null;
        }
        $sticky = $sidebar['sticky'] ?? false;
        if (!is_bool($sticky)) {
            $this->errors->add("{$path}.sticky", t('Se esperaba true o false.'));
            $sticky = false;
        }
        $mobile = $sidebar['mobile'] ?? 'after';
        if (!in_array($mobile, ['before', 'after', 'hidden'], true)) {
            $this->errors->add("{$path}.mobile", t('Valor no permitido. Válidos: before, after, hidden.'));
            $mobile = 'after';
        }

        $out = ['id' => $sidebar['id'], 'side' => $sidebar['side'], 'width' => $width, 'sticky' => $sticky, 'mobile' => $mobile];
        if (array_key_exists('part', $sidebar)) {
            if (array_key_exists('spaces', $sidebar) || array_key_exists('style', $sidebar)) {
                $this->errors->add($path, t('"part" y "spaces"/"style" son excluyentes: el contenido lo aporta la parte.'));
                return null;
            }
            if (!$this->partReference($sidebar['part'], 'sidebar', "{$path}.part")) {
                return null;
            }
            $out['part'] = $sidebar['part'];
        } else {
            $out += $this->content(array_intersect_key($sidebar, ['style' => 1, 'spaces' => 1]), $path);
        }
        return $out;
    }

    private function partReference(mixed $part, string $region, string $path): bool
    {
        if (!is_int($part) || $part < 1) {
            $this->errors->add($path, ($region !== 'sidebar' ? t('Se esperaba el id de una parte o "default".') : t('Se esperaba el id de una parte.')));
            return false;
        }
        if ($this->partRegion !== null && ($this->partRegion)($part) !== $region) {
            $this->errors->add($path, t('La parte {id} no existe o no es de tipo {region}.', ['id' => $part, 'region' => $region]));
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------ Nodos

    /** @return list<array<string, mixed>> */
    private function children(mixed $list, string $path, int $depth, bool $spacesOnly): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            $this->errors->add($path, t('Se esperaba una lista.'));
            return [];
        }
        $out = [];
        foreach ($list as $i => $node) {
            $normalized = $this->node($node, ValidationErrors::join($path, $i), $depth, $spacesOnly);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function node(mixed $node, string $path, int $depth, bool $spaceOnly): ?array
    {
        if (!$this->isObject($node, $path)) {
            return null;
        }
        if (++$this->nodes > self::MAX_NODES) {
            if ($this->nodes === self::MAX_NODES + 1) {
                $this->errors->add($path, t('Demasiados elementos: máximo {n} por estructura.', ['n' => self::MAX_NODES]));
            }
            return null;
        }
        $type = $node['type'] ?? null;
        if ($type === 'space') {
            return $this->space($node, $path, $depth);
        }
        if ($type === 'widget' && !$spaceOnly) {
            return $this->widget($node, $path);
        }
        $this->errors->add("{$path}.type", $spaceOnly
            ? t('Las regiones solo pueden contener Spaces (los widgets van dentro de un Space).')
            : t('Tipo de nodo desconocido (se esperaba "space" o "widget").'));
        return null;
    }

    /** @return array<string, mixed>|null */
    private function space(array $node, string $path, int $depth): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            $this->errors->add($path, t('Anidamiento excesivo: máximo {n} niveles de Spaces.', ['n' => self::MAX_DEPTH]));
            return null;
        }
        $this->allowKeys($node, ['id', 'type', 'layout', 'style', 'span', 'responsive', 'children', 'access'], $path);
        if (!$this->registerId($node['id'] ?? null, 's', "{$path}.id")) {
            return null;
        }
        $out = ['id' => $node['id'], 'type' => 'space'];
        $out += $this->presentation($node, $path, true);
        if (array_key_exists('access', $node) && ($access = $this->access($node['access'], "{$path}.access", false)) !== null) {
            $out['access'] = $access;
        }
        $out['children'] = $this->children($node['children'] ?? [], "{$path}.children", $depth + 1, false);
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function widget(array $node, string $path): ?array
    {
        $this->allowKeys($node, ['id', 'type', 'widget', 'props', 'style', 'span', 'responsive', 'access'], $path);
        if (!$this->registerId($node['id'] ?? null, 'w', "{$path}.id")) {
            return null;
        }
        $name = $node['widget'] ?? null;
        $widget = is_string($name) ? $this->widgets->get($name) : null;
        if ($widget === null) {
            $this->errors->add("{$path}.widget", t('Widget desconocido.'));
            return null;
        }
        $props = $this->props->validate($node['props'] ?? [], $widget->schema(), "{$path}.props", $this->errors);
        if ($props === null || !$this->mediaExists($widget->schema(), $props, "{$path}.props")) {
            return null;
        }
        $out = ['id' => $node['id'], 'type' => 'widget', 'widget' => $name, 'props' => $props] + $this->presentation($node, $path, false);
        if (array_key_exists('access', $node) && ($access = $this->access($node['access'], "{$path}.access", false)) !== null) {
            $out['access'] = $access;
        }
        return $out;
    }

    /**
     * Al guardar, cada prop "media" debe apuntar a un medio que exista y sea de un tipo admitido.
     *
     * @param array<string, array<string, mixed>> $schema
     * @param array<string, mixed> $props
     */
    private function mediaExists(array $schema, array $props, string $path): bool
    {
        if (!$this->strict || $this->media === null) {
            return true;
        }
        // (también recorre las listas: los medios de cada elemento de una galería o un banner)
        $ok = true;
        foreach ($schema as $key => $def) {
            if ($def['type'] === 'list' && is_array($props[$key] ?? null)) {
                foreach ($props[$key] as $i => $item) {
                    $ok = $this->mediaExists($def['item'], $item, ValidationErrors::join($path, $key) . "[{$i}]") && $ok;
                }
                continue;
            }
            if ($def['type'] !== 'media' || !isset($props[$key])) {
                continue;
            }
            $id = (int) $props[$key];
            if (!array_key_exists($id, $this->mediaKinds)) {
                $this->mediaKinds[$id] = $this->media->kinds([$id])[$id] ?? false;
            }
            $kind = $this->mediaKinds[$id];
            if ($kind === false) {
                $this->errors->add(ValidationErrors::join($path, $key), t('El archivo ya no existe en la biblioteca de medios: elige otro.'));
                $ok = false;
            } elseif (!in_array($kind, $def['kinds'] ?? ['image', 'gif'], true)) {
                $this->errors->add(ValidationErrors::join($path, $key), t('Este widget no admite ese tipo de archivo.'));
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * layout (solo Spaces), style, span y responsive. Los mapas vacíos se omiten.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function presentation(array $node, string $path, bool $isSpace): array
    {
        $out = [];
        if ($isSpace) {
            $layout = Style::normalizeLayout($node['layout'] ?? null, "{$path}.layout", $this->errors);
            if ($layout !== []) {
                $out['layout'] = $layout;
            }
        }
        $style = Style::normalizeStyle($node['style'] ?? null, "{$path}.style", $this->errors);
        if ($style !== []) {
            $out['style'] = $style;
        }
        $span = Style::normalizeSpan($node['span'] ?? null, "{$path}.span", $this->errors);
        if ($span !== []) {
            $out['span'] = $span;
        }

        $responsive = $node['responsive'] ?? null;
        if ($responsive !== null && $this->isObject($responsive, "{$path}.responsive")) {
            $this->allowKeys($responsive, array_keys(self::BREAKPOINTS), "{$path}.responsive");
            $normalized = [];
            foreach (array_keys(self::BREAKPOINTS) as $bp) {
                $bpPath = "{$path}.responsive.{$bp}";
                if (!isset($responsive[$bp]) || !$this->isObject($responsive[$bp], $bpPath)) {
                    continue;
                }
                $this->allowKeys($responsive[$bp], $isSpace ? ['layout', 'style', 'span'] : ['style', 'span'], $bpPath);
                $override = [];
                if ($isSpace && ($l = Style::normalizeLayout($responsive[$bp]['layout'] ?? null, "{$bpPath}.layout", $this->errors)) !== []) {
                    $override['layout'] = $l;
                }
                if (($s = Style::normalizeStyle($responsive[$bp]['style'] ?? null, "{$bpPath}.style", $this->errors)) !== []) {
                    $override['style'] = $s;
                }
                if (($sp = Style::normalizeSpan($responsive[$bp]['span'] ?? null, "{$bpPath}.span", $this->errors)) !== []) {
                    $override['span'] = $sp;
                }
                if ($override !== []) {
                    $normalized[$bp] = $override;
                }
            }
            if ($normalized !== []) {
                $out['responsive'] = $normalized;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ Utilidades

    private function registerId(mixed $id, string $prefix, string $path): bool
    {
        if (!is_string($id) || !preg_match('/^' . $prefix . '_[a-z0-9]{8}$/', $id)) {
            $this->errors->add($path, t('Identificador no válido (formato {prefijo}_xxxxxxxx, minúsculas y dígitos).', ['prefijo' => $prefix]));
            return false;
        }
        if (isset($this->ids[$id])) {
            $this->errors->add($path, t('Identificador duplicado: {id}.', ['id' => $id]));
            return false;
        }
        $this->ids[$id] = true;
        return true;
    }

    private function isObject(mixed $value, string $path): bool
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->errors->add($path === '' ? '(raíz)' : $path, t('Se esperaba un objeto.'));
            return false;
        }
        return true;
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $allowed
     */
    private function allowKeys(array $value, array $allowed, string $path): void
    {
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->errors->add(ValidationErrors::join($path, (string) $key), t('Propiedad desconocida.'));
            }
        }
    }

    /** Identificador aleatorio para nodos nuevos (plantillas iniciales, editor). */
    public static function newId(string $prefix): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $id = $prefix . '_';
        for ($i = 0; $i < 8; $i++) {
            $id .= $alphabet[random_int(0, 35)];
        }
        return $id;
    }
}
