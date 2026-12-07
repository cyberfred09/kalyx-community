<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

use Kalyx\Core\Security\Escaper;

defined('KALYX_ENTRY') || exit;

/**
 * Tipos de campo de los formularios (ADR-0032): normaliza la definición que guarda el panel y
 * valida cada respuesta contra ella. La respuesta solo contiene los campos con datos de su
 * versión, por su clave estable; lo demás se descarta.
 */
final class FormFields
{
    public const MAX_DATA_FIELDS = 40;
    public const MAX_FIELDS = 60;
    public const MAX_OPTIONS = 50;
    public const MAX_SUBMISSION_BYTES = 65536;
    public const KEY = '/^f_[a-z0-9]{8}$/';

    /** tipo => [etiqueta, guarda datos] */
    public const TYPES = [
        'text' => [/* @t */ 'Texto corto', true], 'textarea' => [/* @t */ 'Texto largo', true], 'email' => [/* @t */ 'Correo electrónico', true],
        'phone' => [/* @t */ 'Teléfono', true], 'url' => [/* @t */ 'Dirección web', true], 'number' => [/* @t */ 'Número', true], 'date' => [/* @t */ 'Fecha', true],
        'select' => [/* @t */ 'Lista desplegable', true], 'radio' => [/* @t */ 'Opción única', true], 'checkboxes' => [/* @t */ 'Varias opciones', true],
        'yesno' => [/* @t */ 'Sí / No', true], 'rating' => [/* @t */ 'Estrellas', true], 'scale' => [/* @t */ 'Escala', true], 'consent' => [/* @t */ 'Consentimiento', true],
        'heading' => [/* @t */ 'Título de sección', false], 'paragraph' => [/* @t */ 'Párrafo de texto', false],
    ];
    private const CHOICE = ['select', 'radio', 'checkboxes'];

    public static function storesData(string $type): bool
    {
        return self::TYPES[$type][1] ?? false;
    }

    /**
     * Definición de campos del constructor → lista normalizada.
     *
     * @return list<array<string, mixed>>
     * @throws FormException 422 con los errores por ruta
     */
    public static function normalize(mixed $fields): array
    {
        $errors = [];
        if (!is_array($fields) || ($fields !== [] && !array_is_list($fields))) {
            throw new FormException(['fields' => t('Se esperaba una lista de campos.')]);
        }
        if (count($fields) > self::MAX_FIELDS) {
            throw new FormException(['fields' => t('Demasiados elementos (máximo {n}).', ['n' => self::MAX_FIELDS])]);
        }
        $out = [];
        $keys = [];
        $data = 0;
        foreach ($fields as $i => $f) {
            $path = "fields[{$i}]";
            if (!is_array($f) || !is_string($f['type'] ?? null) || !isset(self::TYPES[$f['type']])) {
                $errors[$path] = t('Tipo de campo no válido.');
                continue;
            }
            $type = $f['type'];
            $key = $f['key'] ?? null;
            if (!is_string($key) || !preg_match(self::KEY, $key)) {
                $errors["{$path}.key"] = t('Clave de campo no válida.');
                continue;
            }
            if (isset($keys[$key])) {
                $errors["{$path}.key"] = t('Clave de campo repetida.');
                continue;
            }
            $keys[$key] = true;
            $data += self::storesData($type) ? 1 : 0;

            $field = ['key' => $key, 'type' => $type, 'label' => self::text($f['label'] ?? '', $type === 'paragraph' ? 1000 : ($type === 'consent' ? 500 : 200), $type === 'paragraph')];
            if ($field['label'] === '') {
                $errors["{$path}.label"] = $type === 'paragraph' ? t('El párrafo está vacío.') : t('Cada campo necesita una etiqueta.');
            }
            if (self::storesData($type)) {
                $field['help'] = self::text($f['help'] ?? '', 300);
                $field['required'] = $type === 'consent' ? true : (bool) ($f['required'] ?? false);
            }
            if (in_array($type, ['text', 'textarea', 'email', 'phone', 'url', 'number'], true)) {
                $field['placeholder'] = self::text($f['placeholder'] ?? '', 120);
            }
            if (in_array($type, self::CHOICE, true)) {
                $options = [];
                foreach (is_array($f['options'] ?? null) ? $f['options'] : [] as $option) {
                    $option = self::text($option, 150);
                    if ($option !== '' && !in_array($option, $options, true)) {
                        $options[] = $option;
                    }
                }
                if ($options === []) {
                    $errors["{$path}.options"] = t('Añade al menos una opción.');
                } elseif (count($options) > self::MAX_OPTIONS) {
                    $errors["{$path}.options"] = t('Máximo {n} opciones.', ['n' => self::MAX_OPTIONS]);
                }
                $field['options'] = array_slice($options, 0, self::MAX_OPTIONS);
            }
            match ($type) {
                'text' => $field['max'] = self::int($f['max'] ?? 200, 1, 500),
                'textarea' => $field['max'] = self::int($f['max'] ?? 5000, 1, 5000),
                'number' => $field += ['min' => self::num($f['min'] ?? null), 'max' => self::num($f['max'] ?? null), 'decimals' => self::int($f['decimals'] ?? 0, 0, 6)],
                'rating' => $field['max'] = self::int($f['max'] ?? 5, 3, 10),
                'scale' => $field += ['min' => self::int($f['min'] ?? 0, 0, 1), 'max' => self::int($f['max'] ?? 10, 2, 10),
                    'min_label' => self::text($f['min_label'] ?? '', 60), 'max_label' => self::text($f['max_label'] ?? '', 60)],
                'consent' => $field['link'] = self::link($f['link'] ?? ''),
                default => null,
            };
            if ($type === 'number' && $field['min'] !== null && $field['max'] !== null && $field['min'] > $field['max']) {
                $errors["{$path}.min"] = t('El mínimo no puede ser mayor que el máximo.');
            }
            $out[] = $field;
        }
        if ($data > self::MAX_DATA_FIELDS) {
            $errors['fields'] = t('Máximo {n} campos con datos por formulario.', ['n' => self::MAX_DATA_FIELDS]);
        }
        if ($errors !== []) {
            throw new FormException($errors);
        }
        return $out;
    }

    /**
     * Valida una respuesta contra la definición. Solo se aceptan los campos con datos de la
     * versión, por su clave; lo vacío y no obligatorio se omite.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $input
     * @return array<string, mixed> datos para guardar
     * @throws FormException 422 con los errores por clave de campo
     */
    public static function validate(array $fields, array $input): array
    {
        $data = [];
        $errors = [];
        foreach ($fields as $f) {
            if (!self::storesData($f['type'])) {
                continue;
            }
            $key = $f['key'];
            $raw = $input[$key] ?? null;
            $empty = $raw === null || $raw === '' || $raw === [] || (is_string($raw) && trim($raw) === '');
            if ($empty) {
                if ($f['required']) {
                    $errors[$key] = $f['type'] === 'consent' ? t('Debes aceptar para continuar.') : t('Este campo es obligatorio.');
                }
                continue;
            }
            try {
                $data[$key] = self::value($f, $raw);
            } catch (\InvalidArgumentException $e) {
                $errors[$key] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            throw new FormException($errors);
        }
        if (strlen((string) json_encode($data, JSON_UNESCAPED_UNICODE)) > self::MAX_SUBMISSION_BYTES) {
            throw new FormException(['_form' => t('La respuesta es demasiado larga.')], 413);
        }
        return $data;
    }

    /** @param array<string, mixed> $f */
    private static function value(array $f, mixed $raw): mixed
    {
        $bad = static fn (string $msg) => throw new \InvalidArgumentException($msg);
        $str = static function (mixed $v, int $max, bool $multi = false) use ($bad): string {
            if (!is_string($v)) {
                $bad(t('Valor no válido.'));
            }
            $v = trim(mb_scrub(str_replace("\0", '', $v), 'UTF-8'));
            $v = $multi ? (string) preg_replace("/\r\n?/", "\n", $v) : (string) preg_replace('/\s+/u', ' ', $v);
            if (mb_strlen($v) > $max) {
                $bad(t('Máximo {n} caracteres.', ['n' => $max]));
            }
            return $v;
        };
        switch ($f['type']) {
            case 'text':
                return $str($raw, $f['max']);
            case 'textarea':
                return $str($raw, $f['max'], true);
            case 'email':
                $v = $str($raw, 254);
                return filter_var($v, FILTER_VALIDATE_EMAIL) ? mb_strtolower($v) : $bad(t('Escribe un correo válido (nombre@dominio.es).'));
            case 'phone':
                $v = $str($raw, 25);
                return preg_match('/^\+?[0-9 ().-]{6,25}$/', $v) && preg_match_all('/\d/', $v) >= 6 ? $v : $bad(t('Escribe un teléfono válido.'));
            case 'url':
                $v = $str($raw, 2048);
                return filter_var($v, FILTER_VALIDATE_URL) && preg_match('~^https?://~i', $v) ? $v : $bad(t('Escribe una dirección que empiece por https://'));
            case 'number':
                $v = is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw;
                if (!is_numeric($v)) {
                    $bad(t('Escribe un número.'));
                }
                $n = round((float) $v, $f['decimals']);
                if (($f['min'] !== null && $n < $f['min']) || ($f['max'] !== null && $n > $f['max'])) {
                    $bad(t('El número está fuera del rango permitido.'));
                }
                return $f['decimals'] === 0 ? (int) $n : $n;
            case 'date':
                $v = $str($raw, 10);
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
                return $d !== false && $d->format('Y-m-d') === $v ? $v : $bad(t('Escribe una fecha válida.'));
            case 'select':
            case 'radio':
                return is_string($raw) && in_array($raw, $f['options'], true) ? $raw : $bad(t('Elige una de las opciones.'));
            case 'checkboxes':
                $list = is_array($raw) ? array_values(array_unique(array_filter($raw, 'is_string'))) : [$raw];
                foreach ($list as $v) {
                    if (!is_string($v) || !in_array($v, $f['options'], true)) {
                        $bad(t('Elige entre las opciones disponibles.'));
                    }
                }
                // En el orden de la definición.
                return array_values(array_filter($f['options'], static fn (string $o): bool => in_array($o, $list, true)));
            case 'yesno':
                return in_array($raw, ['yes', 'no'], true) ? $raw === 'yes' : $bad(t('Elige sí o no.'));
            case 'rating':
            case 'scale':
                $min = $f['type'] === 'rating' ? 1 : $f['min'];
                if (!is_string($raw) && !is_int($raw) || !preg_match('/^\d{1,2}$/', (string) $raw) || (int) $raw < $min || (int) $raw > $f['max']) {
                    $bad(t('Elige un valor.'));
                }
                return (int) $raw;
            case 'consent':
                return in_array($raw, ['1', 'on', 'yes', true], true) ? true : $bad(t('Debes aceptar para continuar.'));
        }
        return $bad(t('Tipo de campo no válido.'));
    }

    /** Valor de una respuesta como texto (listado, CSV). */
    public static function display(array $field, mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $field['type'] === 'consent' ? ($value ? t('Aceptado') : '') : ($value ? 'Sí' : 'No'),
            is_array($value) => implode(', ', array_map('strval', $value)),
            default => (string) $value,
        };
    }

    private static function text(mixed $v, int $max, bool $multiline = false): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim(mb_scrub(str_replace("\0", '', $v), 'UTF-8'));
        $v = $multiline ? (string) preg_replace("/\r\n?/", "\n", $v) : (string) preg_replace('/\s+/u', ' ', $v);
        return mb_substr($v, 0, $max);
    }

    private static function int(mixed $v, int $min, int $max): int
    {
        return is_numeric($v) ? max($min, min($max, (int) $v)) : $min;
    }

    private static function num(mixed $v): int|float|null
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        return max(-1e12, min(1e12, $v + 0));
    }

    private static function link(mixed $v): string
    {
        if (!is_string($v) || ($v = trim($v)) === '' || strlen($v) > 2048) {
            return '';
        }
        return Escaper::safeUrl($v) === '#' ? '' : $v;
    }
}
