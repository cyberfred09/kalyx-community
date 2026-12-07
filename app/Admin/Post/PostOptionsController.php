<?php
declare(strict_types=1);

namespace Kalyx\Admin\Post;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostTaxonomy;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Opciones del widget «Entradas y noticias» en el editor (v5, V5-b): las categorías de los módulos
 * activos, para quien edita páginas (page.edit). «Blog · Huerto», con el idioma si hay varios.
 */
final class PostOptionsController
{
    public function __construct(
        private readonly PostTaxonomy $taxonomy,
        private readonly ModuleRegistry $modules,
        private readonly SiteLanguages $languages,
    ) {
    }

    public function categories(Request $request): Response
    {
        $items = [];
        $multi = $this->languages->isMultilingual();
        foreach (PostKind::ALL as $kind) {
            if (!$this->modules->isActive(PostKind::module($kind))) {
                continue;
            }
            foreach ($this->languages->all() as $locale => $code) {
                foreach ($this->taxonomy->categories($kind, (string) $locale) as $c) {
                    $items[] = ['id' => $c['id'], 'name' => PostKind::publicLabel($kind) . ' · ' . $c['name'] . ($multi ? ' · ' . strtoupper((string) $code) : '')];
                }
                if (!$multi) {
                    break;
                }
            }
        }
        return Response::json(['items' => $items])->withHeader('Cache-Control', 'no-store, max-age=0');
    }
}
