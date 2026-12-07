<?php
/**
 * KALYX CMS - Función global de traducción (ADR-0042).
 *
 *   t('Guardar')                                   → texto en el idioma de la petición en curso
 *   t('Hola, {nombre}', ['nombre' => $n])          → con marcadores
 *   t('Borrador', [], 'estado')                    → con contexto
 *
 * Usa el traductor «en curso» (Translator::current()), que fija el núcleo en cada petición: el
 * idioma del sitio y, en el panel, el del usuario con sesión. Es contexto ambiental, como la
 * zona horaria: evita pasar el traductor por el constructor de cada servicio y validador.
 */
declare(strict_types=1);

use Kalyx\Core\I18n\Translator;

defined('KALYX_ENTRY') || exit;

if (!function_exists('t')) {
    /** @param array<string, scalar|\Stringable|null> $params */
    function t(string $text, array $params = [], ?string $context = null): string
    {
        return Translator::current()->t($text, $params, $context);
    }
}

if (!function_exists('tdate')) {
    /** Fecha u hora en el formato del idioma en curso. $format: datetime | date | short. */
    function tdate(\DateTimeInterface|string|null $value, string $format = 'datetime'): string
    {
        return Translator::current()->date($value, $format);
    }
}
