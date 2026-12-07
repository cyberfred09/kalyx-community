<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/** Piezas comunes de los widgets de V4-c: texto enriquecido ya saneado y enlaces. */
final class WidgetHtml
{
    /** HTML de una prop richtext (ya saneado por PropsValidator) con los enlaces internos relativos a la instalación. */
    public static function rich(string $html, RenderContext $context): string
    {
        return (string) preg_replace_callback(
            '~<a href="(/(?!/)[^"]*)"~',
            static fn (array $m): string => '<a href="'
                . Escaper::attr($context->url(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) . '"',
            $html
        );
    }

    /** href seguro para una prop url (ya validada). */
    public static function href(string $url, RenderContext $context): string
    {
        return Escaper::attr($context->url(Escaper::safeUrl($url)));
    }

    /** Botón-enlace del tema (k-button), o '' si falta el texto o el enlace. */
    public static function button(string $label, ?string $url, string $variant, RenderContext $context): string
    {
        if ($label === '' || $url === null || $url === '') {
            return '';
        }
        return '<a class="k-button k-button-' . Escaper::attr($variant) . '" href="' . self::href($url, $context) . '">' . Escaper::html($label) . '</a>';
    }
}
