<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Site\LanguageLinks;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Selector de idioma» (ADR-0043, M6). Enlaza la página actual con su versión en cada
 * idioma del sitio; si no tiene traducción, con la portada de ese idioma o lo omite.
 *
 * - Nombre de cada idioma en su propio idioma («English») o su código, sin banderas (una
 *   bandera es un país, no un idioma).
 * - Sin JavaScript ni cookies: la URL es el estado. El desplegable es un <details>.
 * - Accesible: <nav aria-label>, lang y hreflang en cada enlace, aria-current en el actual.
 * - Con un solo idioma no pinta nada en el sitio (en el editor, un aviso).
 */
final class LanguageSwitcherWidget implements WidgetInterface
{
    public function __construct(private readonly LanguageLinks $links)
    {
    }

    public function name(): string
    {
        return 'language_switcher';
    }

    public function label(): string
    {
        return t('Selector de idioma');
    }

    public function schema(): array
    {
        return [
            'display' => ['type' => 'enum', 'label' => t('Presentación'), 'values' => ['inline', 'dropdown'], 'default' => 'inline'],
            'show' => ['type' => 'enum', 'label' => t('Mostrar'), 'values' => ['name', 'code'], 'default' => 'name'],
            'missing' => ['type' => 'enum', 'label' => t('Idiomas sin traducción de la página'), 'values' => ['home', 'hide'], 'default' => 'home'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $links = $this->links->forPage($context->pageId, $context->locale, (string) $props['missing']);
        if (count($links) < 2) {
            return $context->editor
                ? '<div class="k-image-empty">' . Escaper::html(t('El selector aparece cuando el sitio tiene más de un idioma (Ajustes → Idiomas del contenido).')) . '</div>'
                : '';
        }
        $code = $props['show'] === 'code';
        $text = static fn (array $l): string => $code ? strtoupper($l['code']) : $l['name'];
        $items = '';
        $current = null;
        foreach ($links as $link) {
            $lang = Escaper::attr($link['code']);
            $label = Escaper::html($text($link));
            // Con el código visible, el nombre completo para lectores de pantalla y al pasar el ratón.
            $title = $code ? ' title="' . Escaper::attr($link['name']) . '" aria-label="' . Escaper::attr($link['name']) . '"' : '';
            if ($link['current']) {
                $current = $link;
                $items .= '<li><span class="k-lang-link is-current" lang="' . $lang . '" aria-current="true"' . $title . '>' . $label . '</span></li>';
            } elseif ($link['path'] === null) {
                $items .= '<li><span class="k-lang-link is-unavailable" lang="' . $lang . '"' . $title . '>' . $label . '</span></li>';
            } else {
                $items .= '<li><a class="k-lang-link" href="' . Escaper::attr($context->url($link['path'])) . '" lang="' . $lang . '" hreflang="' . $lang . '"' . $title . '>' . $label . '</a></li>';
            }
        }
        $list = '<ul class="k-lang-list">' . $items . '</ul>';
        $nav = '<nav class="k-lang ' . ($props['display'] === 'dropdown' ? 'k-lang-dropdown' : 'k-lang-inline') . '" aria-label="' . Escaper::attr(t('Idioma')) . '">';
        if ($props['display'] !== 'dropdown') {
            return $nav . $list . '</nav>';
        }
        $summary = $current === null ? Escaper::html(t('Idioma')) : Escaper::html($text($current));
        return $nav . '<details class="k-lang-details"><summary class="k-lang-toggle">' . $summary
            . '<span class="k-sr"> · ' . Escaper::html(t('Cambiar idioma')) . '</span></summary>' . $list . '</details></nav>';
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }
}
