<?php
declare(strict_types=1);

namespace Kalyx\Domain\Page;

defined('KALYX_ENTRY') || exit;

/**
 * Slugs de página: planos, en minúsculas, con guiones (docs/diseno/layout-engine.md §5).
 */
final class Slug
{
    public const MAX = 120;
    public const PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** No se pueden usar: chocarían con rutas o directorios del sistema. */
    public const RESERVED = ['admin', 'install', 'assets', 'api', 'uploads', 'storage', 'login', 'logout', 'index', 'public',
        'config', 'app', 'database', 'docs', 'modules', 'tests', 'installer', 'vendor', 'kalyx', 'media', 'forms'];

    /** Propuesta de slug a partir de un título: "Quiénes Somos" → "quienes-somos". */
    public static function fromTitle(string $title): string
    {
        $ascii = function_exists('transliterator_transliterate')
            ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $title)
            : strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        return rtrim(substr($slug, 0, self::MAX), '-');
    }

    /** Mensaje de error, o null si es válido (la unicidad la comprueba el servicio). */
    public static function problem(string $slug): ?string
    {
        if ($slug === '' || strlen($slug) > self::MAX || !preg_match(self::PATTERN, $slug)) {
            return t('Slug no válido: solo minúsculas sin acentos, números y guiones (máx. {n}).', ['n' => self::MAX]);
        }
        if (in_array($slug, self::RESERVED, true) || self::isLanguageCode($slug)) {
            return t('El slug «{slug}» está reservado por el sistema.', ['slug' => $slug]);
        }
        return null;
    }

    /** Los códigos de los idiomas instalados (en, pt-br) son prefijos de URL (ADR-0043, M3). */
    private static function isLanguageCode(string $slug): bool
    {
        if (!preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $slug)) {
            return false;
        }
        $codes = array_map('strtolower', array_keys(\Kalyx\Core\I18n\Translator::current()->locales()));
        return in_array($slug, $codes, true);
    }
}
