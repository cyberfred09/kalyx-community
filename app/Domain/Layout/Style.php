<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Propiedades de estilo y de disposición permitidas en el AST (ADR-0014,
 * docs/diseno/layout-engine.md §3).
 *
 * No existe CSS libre: cada propiedad tiene un tipo cerrado (longitud con unidad
 * y rango, color hexadecimal, entero acotado o enumerado). Lo que sale de aquí
 * solo contiene dígitos, unidades conocidas, '#hex' y palabras de una lista, así
 * que la inyección de CSS es imposible por construcción.
 */
final class Style
{
    /** Rangos [mín, máx] por unidad para cada familia de longitudes. */
    public const LENGTHS = [
        'size'    => ['px' => [0, 4000], '%' => [0, 100], 'rem' => [0, 200], 'em' => [0, 200], 'vw' => [0, 100]],
        'vsize'   => ['px' => [0, 4000], '%' => [0, 100], 'rem' => [0, 200], 'em' => [0, 200], 'vh' => [0, 100]],
        'gap'     => ['px' => [0, 200], 'rem' => [0, 12]],
        'font'    => ['px' => [8, 160], 'rem' => [0.5, 10]],
        'sidebar' => ['px' => [120, 600], '%' => [10, 40]],
        'page'    => ['px' => [320, 4000], '%' => [50, 100]],
    ];

    /**
     * Propiedades de "style": nombre => [tipo, parámetro, propiedad CSS].
     * Tipos: length (familia, admite 'auto'), box (4 enteros px), color, int ([mín, máx]), enum (valor => CSS),
     * font (clave del catálogo de Fonts).
     */
    private const STYLE = [
        'width'         => ['length', 'size', 'width'],
        'min_width'     => ['length', 'size', 'min-width'],
        'max_width'     => ['length', 'size', 'max-width'],
        'height'        => ['length', 'vsize', 'height'],
        'min_height'    => ['length', 'vsize', 'min-height'],
        'padding'       => ['box', [0, 400], 'padding'],
        'margin'        => ['box', [-400, 400], 'margin'],
        // Posición del elemento en su contenedor (después de margin: sus márgenes automáticos mandan).
        // Ver styleDeclarations(): ancho ajustado al contenido (--k-fit, site.css) + márgenes auto.
        'self_align'    => ['enum', ['left' => 'left', 'center' => 'center', 'right' => 'right', 'full' => 'full'], 'margin-inline'],
        'background'    => ['color', null, 'background-color'],
        'color'         => ['color', null, 'color'],
        'border_color'  => ['color', null, 'border-color'],
        'border_width'  => ['int', [0, 64], 'border-width'],
        'border_radius' => ['int', [0, 999], 'border-radius'],
        'font_family'   => ['font', null, 'font-family'],
        'font_size'     => ['length', 'font', 'font-size'],
        'font_weight'   => ['enum', ['300' => '300', '400' => '400', '500' => '500', '600' => '600', '700' => '700', '800' => '800'], 'font-weight'],
        'text_align'    => ['enum', ['left' => 'left', 'center' => 'center', 'right' => 'right', 'justify' => 'justify'], 'text-align'],
        // Listas: variables CSS heredables que site.css aplica a ul/ol/li::marker de lo que haya dentro
        // (los marcadores especiales son @counter-style de site.css: el valor nunca lleva comillas).
        'list_marker'    => ['enum', ['disc' => 'disc', 'circle' => 'circle', 'square' => 'square', 'check' => 'k-check',
            'arrow' => 'k-arrow', 'dash' => 'k-dash', 'star' => 'k-star', 'none' => 'none'], '--k-ul'],
        'list_numbering' => ['enum', ['decimal' => 'decimal', 'zero' => 'decimal-leading-zero', 'lower_alpha' => 'lower-alpha',
            'upper_alpha' => 'upper-alpha', 'lower_roman' => 'lower-roman', 'upper_roman' => 'upper-roman'], '--k-ol'],
        'marker_color'   => ['color', null, '--k-marker'],
        'z_index'       => ['int', [0, 100], 'z-index'],
        // Animación al aparecer (V4-c1): el efecto va también como data-k-motion en el nodo
        // (PageRenderer) y motion.js lo lanza al entrar en pantalla. Tiempos en milisegundos.
        'motion'          => ['enum', ['fade' => 'fade', 'up' => 'up', 'down' => 'down', 'left' => 'left', 'right' => 'right', 'zoom' => 'zoom', 'blur' => 'blur'], '--k-motion'],
        'motion_delay'    => ['int', [0, 3000], '--k-motion-delay'],
        'motion_duration' => ['int', [100, 3000], '--k-motion-dur'],
        'motion_stagger'  => ['int', [0, 1000], '--k-motion-stagger'],
    ];

    /** Propiedades de "layout" de un Space. */
    private const LAYOUT = [
        'display'   => ['enum', ['flex' => 'flex', 'grid' => 'grid', 'block' => 'block']],
        'direction' => ['enum', ['row' => 'row', 'column' => 'column']],
        'wrap'      => ['bool', null],
        'gap'       => ['length', 'gap'],
        'align'     => ['enum', ['start' => 'flex-start', 'center' => 'center', 'end' => 'flex-end', 'stretch' => 'stretch']],
        'justify'   => ['enum', ['start' => 'flex-start', 'center' => 'center', 'end' => 'flex-end', 'between' => 'space-between', 'around' => 'space-around']],
        'columns'   => ['int', [1, 12]],
        'rows'      => ['int', [1, 12]],
    ];

    private const SPAN = [
        'col' => ['int', [1, 12]],
        'row' => ['int', [1, 12]],
    ];

    /**
     * Identificadores estables de los grupos del inspector: los widgets declaran con ellos qué
     * grupos de estilo tienen sentido para ellos (WidgetInterface::styleGroups()).
     */
    public const GROUP_IDS = [
        /* @t */ 'Tamaño' => 'size', /* @t */ 'Espaciado' => 'spacing', /* @t */ 'Posición' => 'position', /* @t */ 'Color y borde' => 'color',
        /* @t */ 'Tipografía' => 'typography', /* @t */ 'Listas' => 'lists', /* @t */ 'Capa' => 'layer',
        /* @t */ 'Disposición' => 'layout', /* @t */ 'Rejilla' => 'grid', /* @t */ 'Animación' => 'motion',
    ];

    /** Etiquetas y grupos del inspector del editor visual (ADR-0020). */
    private const LABELS = [
        'width' => [/* @t */ 'Ancho', /* @t */ 'Tamaño'], 'min_width' => [/* @t */ 'Ancho mínimo', /* @t */ 'Tamaño'], 'max_width' => [/* @t */ 'Ancho máximo', /* @t */ 'Tamaño'],
        'height' => [/* @t */ 'Alto', /* @t */ 'Tamaño'], 'min_height' => [/* @t */ 'Alto mínimo', /* @t */ 'Tamaño'],
        'padding' => [/* @t */ 'Relleno', /* @t */ 'Espaciado'], 'margin' => [/* @t */ 'Margen', /* @t */ 'Espaciado'], 'self_align' => [/* @t */ 'Posición en su contenedor', /* @t */ 'Posición'],
        'background' => [/* @t */ 'Fondo', /* @t */ 'Color y borde'], 'color' => [/* @t */ 'Color del texto', /* @t */ 'Color y borde'],
        'border_color' => [/* @t */ 'Color del borde', /* @t */ 'Color y borde'], 'border_width' => [/* @t */ 'Grosor del borde', /* @t */ 'Color y borde'],
        'border_radius' => [/* @t */ 'Radio de las esquinas', /* @t */ 'Color y borde'],
        'font_family' => [/* @t */ 'Fuente', /* @t */ 'Tipografía'], 'font_size' => [/* @t */ 'Tamaño de letra', /* @t */ 'Tipografía'], 'font_weight' => [/* @t */ 'Peso', /* @t */ 'Tipografía'], 'text_align' => [/* @t */ 'Alineación', /* @t */ 'Tipografía'],
        'list_marker' => [/* @t */ 'Viñeta de las listas', /* @t */ 'Listas'], 'list_numbering' => [/* @t */ 'Numeración de las listas', /* @t */ 'Listas'],
        'marker_color' => [/* @t */ 'Color de viñetas y números', /* @t */ 'Listas'],
        'z_index' => [/* @t */ 'Capa (z-index)', /* @t */ 'Capa'],
        'motion' => [/* @t */ 'Al aparecer en pantalla', /* @t */ 'Animación'], 'motion_delay' => [/* @t */ 'Retardo (ms)', /* @t */ 'Animación'],
        'motion_duration' => [/* @t */ 'Duración (ms)', /* @t */ 'Animación'],
        'motion_stagger' => [/* @t */ 'Escalonar el contenido (ms entre elementos; 0 = todo a la vez)', /* @t */ 'Animación'],
        'display' => [/* @t */ 'Disposición', /* @t */ 'Disposición'], 'direction' => [/* @t */ 'Dirección', /* @t */ 'Disposición'], 'wrap' => [/* @t */ 'Saltar de línea', /* @t */ 'Disposición'],
        'gap' => [/* @t */ 'Separación', /* @t */ 'Disposición'], 'align' => [/* @t */ 'Alinear (eje cruzado)', /* @t */ 'Disposición'],
        'justify' => [/* @t */ 'Distribuir (eje principal)', /* @t */ 'Disposición'], 'columns' => [/* @t */ 'Columnas', /* @t */ 'Disposición'], 'rows' => [/* @t */ 'Filas', /* @t */ 'Disposición'],
        'col' => [/* @t */ 'Ocupa columnas', /* @t */ 'Rejilla'], 'row' => [/* @t */ 'Ocupa filas', /* @t */ 'Rejilla'],
    ];

    /**
     * Esquema de las propiedades para el inspector del editor (style_schema), generado
     * a partir de las mismas constantes que usa la validación: el cliente no duplica reglas.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $export = static function (array $spec): array {
            $out = [];
            foreach ($spec as $name => [$type, $param]) {
                [$label, $group] = self::LABELS[$name];
                $def = ['type' => $type, 'label' => t($label), 'group' => t($group), 'group_id' => self::GROUP_IDS[$group]];
                $def += match ($type) {
                    'length' => ['units' => self::LENGTHS[$param], 'auto' => $param === 'size' || $param === 'vsize'],
                    'box', 'int' => ['min' => $param[0], 'max' => $param[1]],
                    'enum' => ['values' => array_map('strval', array_keys($param))],
                    'font' => ['values' => Fonts::keys()],
                    default => [],
                };
                $out[$name] = $def;
            }
            return $out;
        };
        return [
            'style' => $export(self::STYLE),
            'layout' => $export(self::LAYOUT),
            'span' => $export(self::SPAN),
            'sidebar_width' => self::LENGTHS['sidebar'],
            'page_width' => self::LENGTHS['page'],
            'breakpoints' => LayoutValidator::BREAKPOINTS,
            'fonts' => Fonts::schema(),
            'font_categories' => Fonts::CATEGORIES,
        ];
    }

    // ------------------------------------------------------------ Validación

    /**
     * @return array<string, mixed> propiedades válidas (las inválidas se omiten y se registran en $errors)
     */
    public static function normalizeStyle(mixed $style, string $path, ValidationErrors $errors): array
    {
        return self::normalizeMap($style, self::STYLE, $path, $errors);
    }

    /** @return array<string, mixed> */
    public static function normalizeLayout(mixed $layout, string $path, ValidationErrors $errors): array
    {
        $out = self::normalizeMap($layout, self::LAYOUT, $path, $errors);
        if (isset($out['columns']) || isset($out['rows'])) {
            if (($out['display'] ?? null) !== 'grid') {
                $errors->add($path, t('columns y rows solo se admiten con display "grid".'));
                unset($out['columns'], $out['rows']);
            }
        }
        return $out;
    }

    /** @return array<string, int> */
    public static function normalizeSpan(mixed $span, string $path, ValidationErrors $errors): array
    {
        return self::normalizeMap($span, self::SPAN, $path, $errors);
    }

    /**
     * Longitud {"value": n, "unit": "px"} dentro de la familia indicada.
     *
     * @return array{value: int|float, unit: string}|'auto'|null null si no es válida (error registrado)
     */
    public static function length(mixed $value, string $family, string $path, ValidationErrors $errors, bool $allowAuto = false): array|string|null
    {
        if ($allowAuto && $value === 'auto') {
            return 'auto';
        }
        if (!is_array($value) || array_keys($value) !== ['value', 'unit'] && array_keys($value) !== ['unit', 'value']) {
            $errors->add($path, ($allowAuto ? t('Se esperaba una longitud {"value": número, "unit": unidad} o "auto".') : t('Se esperaba una longitud {"value": número, "unit": unidad}.')));
            return null;
        }
        $ranges = self::LENGTHS[$family];
        $unit = $value['unit'];
        if (!is_string($unit) || !isset($ranges[$unit])) {
            $errors->add(ValidationErrors::join($path, 'unit'), t('Unidad no permitida. Válidas: {lista}.', ['lista' => implode(', ', array_keys($ranges))]));
            return null;
        }
        $number = $value['value'];
        if (!is_int($number) && !is_float($number) || !is_finite((float) $number)) {
            $errors->add(ValidationErrors::join($path, 'value'), t('Se esperaba un número.'));
            return null;
        }
        [$min, $max] = $ranges[$unit];
        if ($number < $min || $number > $max) {
            $errors->add(ValidationErrors::join($path, 'value'), t('Fuera de rango para {unidad}: {min}–{max}.', ['unidad' => $unit, 'min' => $min, 'max' => $max]));
            return null;
        }
        $number = round((float) $number, 3);
        return ['value' => floor($number) === $number ? (int) $number : $number, 'unit' => $unit];
    }

    public static function color(mixed $value, string $path, ValidationErrors $errors): ?string
    {
        if (!is_string($value) || !preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value)) {
            $errors->add($path, t('Color no válido: usa #rgb, #rrggbb o #rrggbbaa.'));
            return null;
        }
        return strtolower($value);
    }

    public static function int(mixed $value, int $min, int $max, string $path, ValidationErrors $errors): ?int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            $errors->add($path, t('Se esperaba un entero entre {min} y {max}.', ['min' => $min, 'max' => $max]));
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, array{0: string, 1: mixed, 2?: string}> $spec
     * @return array<string, mixed>
     */
    private static function normalizeMap(mixed $map, array $spec, string $path, ValidationErrors $errors): array
    {
        if ($map === null) {
            return [];
        }
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            $errors->add($path, t('Se esperaba un objeto.'));
            return [];
        }
        foreach (array_keys($map) as $key) {
            if (!isset($spec[$key])) {
                $errors->add(ValidationErrors::join($path, (string) $key), t('Propiedad desconocida.'));
            }
        }
        // Salida en el orden de la especificación, sea cual sea el de la entrada (JSONB reordena).
        $out = [];
        foreach ($spec as $key => [$type, $param]) {
            if (!array_key_exists($key, $map)) {
                continue;
            }
            $value = $map[$key];
            $keyPath = ValidationErrors::join($path, $key);
            $normalized = match ($type) {
                'length' => self::length($value, $param, $keyPath, $errors, $param === 'size' || $param === 'vsize'),
                'box' => self::box($value, $param, $keyPath, $errors),
                'color' => self::color($value, $keyPath, $errors),
                'int' => self::int($value, $param[0], $param[1], $keyPath, $errors),
                'bool' => is_bool($value) ? $value : self::invalid($keyPath, t('Se esperaba true o false.'), $errors),
                'font' => Fonts::exists($value)
                    ? $value
                    : self::invalid($keyPath, t('Fuente no disponible. Válidas: {lista}.', ['lista' => implode(', ', Fonts::keys())]), $errors),
                'enum' => is_scalar($value) && isset($param[(string) $value])
                    ? (string) $value
                    : self::invalid($keyPath, t('Valor no permitido. Válidos: {lista}.', ['lista' => implode(', ', array_keys($param))]), $errors),
            };
            if ($normalized !== null) {
                $out[$key] = $normalized;
            }
        }
        return $out;
    }

    /**
     * @param array{0: int, 1: int} $range
     * @return list<int>|null
     */
    private static function box(mixed $value, array $range, string $path, ValidationErrors $errors): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== 4) {
            $errors->add($path, t('Se esperaban 4 enteros en px: [arriba, derecha, abajo, izquierda].'));
            return null;
        }
        foreach ($value as $i => $side) {
            if (!is_int($side) || $side < $range[0] || $side > $range[1]) {
                $errors->add(ValidationErrors::join($path, $i), t('Se esperaba un entero entre {min} y {max}.', ['min' => $range[0], 'max' => $range[1]]));
                return null;
            }
        }
        return $value;
    }

    private static function invalid(string $path, string $message, ValidationErrors $errors): null
    {
        $errors->add($path, $message);
        return null;
    }

    // ------------------------------------------------------------ Salida CSS

    /**
     * Declaraciones CSS de un mapa de estilo ya normalizado.
     *
     * @param array<string, mixed> $style
     * @return array<string, string> propiedad CSS => valor
     */
    public static function styleDeclarations(array $style): array
    {
        $out = [];
        foreach ($style as $key => $value) {
            [$type, $param, $css] = self::STYLE[$key];
            if ($key === 'self_align') {
                $out += self::selfAlign((string) $value, isset($style['max_width']));
                continue;
            }
            $out[$css] = match ($type) {
                'length' => self::cssLength($value),
                'box' => implode(' ', array_map(static fn (int $n): string => $n === 0 ? '0' : $n . 'px', $value)),
                'color' => $value,
                'int' => match (true) {
                    $key === 'z_index' => (string) $value,
                    str_starts_with($key, 'motion_') => $value . 'ms',
                    default => $value === 0 ? '0' : $value . 'px',
                },
                'enum' => $param[$value],
                'font' => Fonts::stack($value),
            };
            if ($type === 'font') {
                // Los títulos usan var(--k-font-head) (site.css): una fuente puesta en un nodo
                // se aplica también a los títulos que contiene.
                $out['--k-font-head'] = $out[$css];
            }
            if ($key === 'border_width') {
                $out['border-style'] = 'solid';
            }
        }
        return $out;
    }

    /**
     * Posición en el contenedor: ancho ajustado al contenido mediante --k-fit (site.css lo usa
     * como width por defecto, así que un ancho explícito en cualquier tamaño sigue mandando) y
     * márgenes automáticos, que funcionan igual en bloque, en flex (columna o fila) y en rejilla.
     *
     * @return array<string, string>
     */
    private static function selfAlign(string $value, bool $hasMaxWidth): array
    {
        if ($value === 'full') {
            return ['--k-fit' => 'auto', 'align-self' => 'stretch', 'justify-self' => 'stretch'];
        }
        // Solo márgenes: en una fila mueven a lo largo de la fila y en una columna, de lado a lado
        // (align-self movería en vertical dentro de una fila).
        $out = ['--k-fit' => 'fit-content'] + match ($value) {
            'left' => ['margin-right' => 'auto'],
            'center' => ['margin-left' => 'auto', 'margin-right' => 'auto'],
            default => ['margin-left' => 'auto'],
        };
        if (!$hasMaxWidth) {
            $out['max-width'] = '100%';
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $layout
     * @return array<string, string>
     */
    public static function layoutDeclarations(array $layout): array
    {
        $out = [];
        $display = $layout['display'] ?? null;
        if ($display !== null) {
            $out['display'] = $display;
        }
        if ($display === 'grid') {
            $out['grid-template-columns'] = 'repeat(' . ($layout['columns'] ?? 1) . ', minmax(0, 1fr))';
            if (isset($layout['rows'])) {
                $out['grid-template-rows'] = 'repeat(' . $layout['rows'] . ', auto)';
            }
        }
        if (isset($layout['direction'])) {
            $out['flex-direction'] = $layout['direction'];
        }
        if (isset($layout['wrap'])) {
            $out['flex-wrap'] = $layout['wrap'] ? 'wrap' : 'nowrap';
        }
        if (isset($layout['gap'])) {
            $out['gap'] = self::cssLength($layout['gap']);
        }
        if (isset($layout['align'])) {
            $out['align-items'] = self::LAYOUT['align'][1][$layout['align']];
        }
        if (isset($layout['justify'])) {
            $out['justify-content'] = self::LAYOUT['justify'][1][$layout['justify']];
        }
        return $out;
    }

    /**
     * @param array<string, int> $span
     * @return array<string, string>
     */
    public static function spanDeclarations(array $span): array
    {
        $out = [];
        if (isset($span['col'])) {
            $out['grid-column'] = 'span ' . $span['col'];
        }
        if (isset($span['row'])) {
            $out['grid-row'] = 'span ' . $span['row'];
        }
        return $out;
    }

    /** @param array{value: int|float, unit: string}|string $length */
    public static function cssLength(array|string $length): string
    {
        if ($length === 'auto') {
            return 'auto';
        }
        $value = $length['value'];
        if ($value == 0) {
            return '0';
        }
        $number = is_int($value) ? (string) $value : rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');
        return $number . $length['unit'];
    }
}
