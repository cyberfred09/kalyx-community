<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Core\Security\HtmlSanitizer;
use Kalyx\Domain\Layout\Embed;
use Kalyx\Domain\Layout\Style;
use Kalyx\Domain\Layout\ValidationErrors;

defined('KALYX_ENTRY') || exit;

/**
 * Valida y normaliza las props de un widget según su esquema declarativo.
 *
 * Tipos admitidos (clave "type"):
 * - string:   max (caracteres), required, multiline
 * - int:      min, max
 * - bool
 * - enum:     values (lista)
 * - color:    #rgb / #rrggbb / #rrggbbaa
 * - url:      http(s), mailto, tel o relativa (Escaper::safeUrl); max 2048
 * - richtext: HTML saneado con HtmlSanitizer; max (bytes de la entrada)
 * - media:    id de la biblioteca de medios (entero > 0); kinds (tipos admitidos, p. ej. ['image', 'gif']).
 *             Que exista y sea de ese tipo lo comprueba LayoutValidator al guardar (ADR-0027)
 * - number:   número (entero o decimal) con min, max y decimals (redondeo)
 * - embed:    dirección de un proveedor de la lista cerrada de Embed (ADR-0028); providers (opcional)
 * - list:     lista de objetos con su propio esquema: item (esquema), max, min
 * - timezone: zona horaria IANA ("Europe/Madrid")
 * - datetime: fecha y hora local "AAAA-MM-DDTHH:MM" (sin zona: la da otra prop)
 * - grid:     tabla de textos (filas × columnas): max_rows, max_cols, max (caracteres por celda)
 * - ref:      id de una entidad de un módulo (p. ej. un formulario); source: ruta JSON con las opciones
 *             [{id, name}] para el inspector (ADR-0031). Que exista lo resuelve el widget al pintar
 * Todas admiten "default" y "label" (para el inspector del editor).
 */
final class PropsValidator
{
    public function __construct(private readonly HtmlSanitizer $sanitizer)
    {
    }

    /**
     * @param array<string, array<string, mixed>> $schema
     * @return array<string, mixed>|null props normalizadas, o null si hay errores
     */
    public function validate(mixed $props, array $schema, string $path, ValidationErrors $errors): ?array
    {
        $props ??= [];
        if (!is_array($props) || ($props !== [] && array_is_list($props))) {
            $errors->add($path, t('Se esperaba un objeto.'));
            return null;
        }
        $before = $errors->count();
        foreach (array_keys($props) as $key) {
            if (!isset($schema[$key])) {
                $errors->add(ValidationErrors::join($path, (string) $key), t('Propiedad desconocida para este widget.'));
            }
        }

        $out = [];
        foreach ($schema as $key => $def) {
            $keyPath = ValidationErrors::join($path, $key);
            // Un enlace opcional vacío equivale a no tenerlo (el inspector lo envía así al borrar el campo).
            if (in_array($def['type'], ['url', 'media', 'embed', 'ref'], true) && empty($def['required']) && ($props[$key] ?? null) === '') {
                $props[$key] = null;
            }
            if (!array_key_exists($key, $props) || $props[$key] === null) {
                if (!empty($def['required'])) {
                    $errors->add($keyPath, t('Campo obligatorio.'));
                } elseif (array_key_exists('default', $def)) {
                    $out[$key] = $def['default'];
                }
                continue;
            }
            $value = $this->value($props[$key], $def, $keyPath, $errors);
            if ($value !== null) {
                $out[$key] = $value;
            }
        }
        return $errors->count() === $before ? $out : null;
    }

    /** @param array<string, mixed> $def */
    private function value(mixed $value, array $def, string $path, ValidationErrors $errors): mixed
    {
        switch ($def['type']) {
            case 'string':
                if (!is_string($value)) {
                    $errors->add($path, t('Se esperaba texto.'));
                    return null;
                }
                $value = trim(mb_scrub(str_replace("\0", '', $value), 'UTF-8'));
                if (empty($def['multiline'])) {
                    $value = (string) preg_replace('/\s+/u', ' ', $value);
                }
                if (!empty($def['required']) && $value === '') {
                    $errors->add($path, t('Campo obligatorio.'));
                    return null;
                }
                if (mb_strlen($value) > ($def['max'] ?? 255)) {
                    $errors->add($path, t('Máximo {n} caracteres.', ['n' => $def['max'] ?? 255]));
                    return null;
                }
                return $value;

            case 'int':
                return Style::int($value, (int) $def['min'], (int) $def['max'], $path, $errors);

            case 'bool':
                if (!is_bool($value)) {
                    $errors->add($path, t('Se esperaba true o false.'));
                    return null;
                }
                return $value;

            case 'enum':
                if (!is_scalar($value) || !in_array($value, $def['values'], true)) {
                    $errors->add($path, t('Valor no permitido. Válidos: {lista}.', ['lista' => implode(', ', array_map('strval', $def['values']))]));
                    return null;
                }
                return $value;

            case 'color':
                return Style::color($value, $path, $errors);

            case 'url':
                if (!is_string($value) || ($value = trim($value)) === '' || strlen($value) > 2048) {
                    $errors->add($path, t('URL no válida.'));
                    return null;
                }
                if (Escaper::safeUrl($value) === '#' && $value !== '#') {
                    $errors->add($path, t('Esquema de URL no permitido (usa http, https, mailto, tel o una ruta relativa).'));
                    return null;
                }
                // «/\\otro.dominio» parecería una ruta del sitio, pero el navegador lo trata como «//otro.dominio».
                if (str_contains($value, '\\')) {
                    $errors->add($path, t('La URL no puede contener barras invertidas (\\).'));
                    return null;
                }
                return $value;

            case 'ref':
                if (!is_int($value) || $value < 1 || $value > 2_147_483_647) {
                    $errors->add($path, t('Elige una opción de la lista.'));
                    return null;
                }
                return $value;

            case 'media':
                if (!is_int($value) || $value < 1 || $value > 9_007_199_254_740_991) {
                    $errors->add($path, t('Elige un archivo de la biblioteca de medios.'));
                    return null;
                }
                return $value;

            case 'number':
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
                    || $value < $def['min'] || $value > $def['max']) {
                    $errors->add($path, t('Se esperaba un número entre {min} y {max}.', ['min' => $def['min'], 'max' => $def['max']]));
                    return null;
                }
                return round((float) $value, (int) ($def['decimals'] ?? 6));

            case 'embed':
                $embed = is_string($value) ? Embed::parse($value) : null;
                $allowed = $def['providers'] ?? array_keys(Embed::PROVIDERS);
                if ($embed === null || !in_array($embed['provider'], $allowed, true)) {
                    $names = implode(', ', array_map(static fn (string $p): string => Embed::PROVIDERS[$p][0], $allowed));
                    $errors->add($path, t('Dirección no reconocida. Pega el enlace normal de: {lista}.', ['lista' => $names]));
                    return null;
                }
                return trim($value);

            case 'list':
                if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
                    $errors->add($path, t('Se esperaba una lista.'));
                    return null;
                }
                if (count($value) > ($def['max'] ?? 50) || count($value) < ($def['min'] ?? 0)) {
                    $errors->add($path, t('La lista admite entre {min} y {max} elementos.', ['min' => $def['min'] ?? 0, 'max' => $def['max'] ?? 50]));
                    return null;
                }
                $out = [];
                $ok = true;
                foreach ($value as $i => $item) {
                    $normalized = $this->validate($item, $def['item'], "{$path}[{$i}]", $errors);
                    if ($normalized === null) {
                        $ok = false;
                    } else {
                        $out[] = $normalized;
                    }
                }
                return $ok ? $out : null;

            case 'timezone':
                if (!is_string($value) || !in_array($value, \DateTimeZone::listIdentifiers(), true)) {
                    $errors->add($path, t('Zona horaria no válida.'));
                    return null;
                }
                return $value;

            case 'datetime':
                $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)
                    ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value) : false;
                if ($date === false || $date->format('Y-m-d\TH:i') !== $value) {
                    $errors->add($path, t('Fecha y hora no válidas (AAAA-MM-DDTHH:MM).'));
                    return null;
                }
                return $value;

            case 'grid':
                $maxRows = (int) ($def['max_rows'] ?? 50);
                $maxCols = (int) ($def['max_cols'] ?? 12);
                if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > $maxRows) {
                    $errors->add($path, t('La tabla debe tener entre 1 y {n} filas.', ['n' => $maxRows]));
                    return null;
                }
                $cols = 0;
                foreach ($value as $row) {
                    if (!is_array($row) || !array_is_list($row) || $row === [] || count($row) > $maxCols) {
                        $errors->add($path, t('Cada fila debe tener entre 1 y {n} columnas.', ['n' => $maxCols]));
                        return null;
                    }
                    $cols = max($cols, count($row));
                }
                $out = [];
                foreach ($value as $r => $row) {
                    $cells = [];
                    foreach (array_pad($row, $cols, '') as $c => $cell) {
                        if (!is_string($cell) && !is_int($cell) && !is_float($cell)) {
                            $errors->add("{$path}[{$r}][{$c}]", t('Se esperaba texto.'));
                            return null;
                        }
                        $cell = trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', (string) $cell), 'UTF-8')));
                        if (mb_strlen($cell) > ($def['max'] ?? 500)) {
                            $errors->add("{$path}[{$r}][{$c}]", t('Máximo {n} caracteres por celda.', ['n' => $def['max'] ?? 500]));
                            return null;
                        }
                        $cells[] = $cell;
                    }
                    $out[] = $cells;
                }
                return $out;

            case 'richtext':
                if (!is_string($value)) {
                    $errors->add($path, t('Se esperaba texto.'));
                    return null;
                }
                if (strlen($value) > ($def['max'] ?? 20000)) {
                    $errors->add($path, t('El texto supera el tamaño máximo ({n} bytes).', ['n' => $def['max'] ?? 20000]));
                    return null;
                }
                return $this->sanitizer->sanitize($value);
        }
        throw new \LogicException("Tipo de prop desconocido: {$def['type']}");
    }
}
