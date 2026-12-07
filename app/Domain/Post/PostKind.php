<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

defined('KALYX_ENTRY') || exit;

/**
 * Los dos tipos de publicación del motor común (v5, B1): «post» (entradas, módulo «blog») y «news»
 * (noticias, módulo «news»). Cada tipo tiene su módulo, sus permisos y su ruta del panel.
 */
final class PostKind
{
    public const POST = 'post';
    public const NEWS = 'news';
    public const ALL = [self::POST, self::NEWS];

    /** tipo => módulo (y prefijo de los permisos y de la ruta del panel) */
    public const MODULES = [self::POST => 'blog', self::NEWS => 'news'];

    public static function valid(string $kind): bool
    {
        return in_array($kind, self::ALL, true);
    }

    public static function module(string $kind): string
    {
        return self::MODULES[$kind] ?? throw new \InvalidArgumentException('Tipo de publicación no válido.');
    }

    /** Permiso del módulo: edit (borradores), publish (lo que ve el público) o manage (categorías, etiquetas, orden). */
    public static function permission(string $kind, string $action): string
    {
        return self::module($kind) . '.' . $action;
    }

    /** Nombre en plural, para títulos y menús. */
    public static function label(string $kind): string
    {
        return $kind === self::NEWS ? t('Noticias') : t('Entradas');
    }

    /** Nombre en el sitio público (título del archivo y migas). */
    public static function publicLabel(string $kind): string
    {
        return $kind === self::NEWS ? t('Noticias') : t('Blog');
    }

    /** Nombre de una, en singular. */
    public static function singular(string $kind): string
    {
        return $kind === self::NEWS ? t('Noticia') : t('Entrada');
    }
}
