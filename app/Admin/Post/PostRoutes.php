<?php
declare(strict_types=1);

namespace Kalyx\Admin\Post;

use Kalyx\Core\Container;
use Kalyx\Core\Router\Router;
use Kalyx\Domain\Site\PublicRoutes;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostService;

defined('KALYX_ENTRY') || exit;

/**
 * Rutas del panel de un módulo de publicaciones (v5): las mismas para «blog» y «news», cada una con
 * su permiso: edit (borradores y su contenido), publish (lo que ve el público) y manage (categorías,
 * orden y ajustes del archivo). Y las públicas.
 */
final class PostRoutes
{
    /**
     * @param class-string<PostAdminController> $admin
     * @param class-string<PostEditorController> $editor
     */
    public static function admin(Router $r, string $kind, string $admin, string $editor): void
    {
        $m = PostKind::module($kind);
        $edit = $m . '.edit';
        $publish = $m . '.publish';
        $manage = $m . '.manage';
        $p = '/' . $m;
        $id = $p . '/{id:\d+}';
        $r->get($p, [$admin, 'index'], 'admin.' . $m)->can($edit);
        $r->post($p, [$admin, 'store'])->can($edit);
        $r->get($p . '/categories', [$admin, 'categories'])->can($manage);
        $r->post($p . '/categories', [$admin, 'saveCategory'])->can($manage);
        $r->post($p . '/categories/{id:\d+}', [$admin, 'saveCategory'])->can($manage);
        $r->post($p . '/categories/{id:\d+}/delete', [$admin, 'deleteCategory'])->can($manage);
        $r->get($id . '/edit', [$admin, 'edit'])->can($edit);
        $r->post($id . '/meta', [$admin, 'updateMeta'])->can($edit);
        $r->post($id . '/review', [$admin, 'review'])->can($edit);
        $r->post($id . '/withdraw', [$admin, 'withdraw'])->can($edit);
        $r->post($id . '/publish', [$admin, 'publish'])->can($publish);
        $r->post($id . '/unpublish', [$admin, 'unpublish'])->can($publish);
        $r->post($id . '/translate', [$admin, 'translate'])->can($edit);
        $r->post($id . '/trash', [$admin, 'trash'])->can($edit);
        $r->post($id . '/restore', [$admin, 'restore'])->can($edit);
        $r->post($id . '/destroy', [$admin, 'destroy'])->can($publish);
        $r->get($id . '/revisions', [$admin, 'revisions'])->can($edit);
        $r->post($id . '/revisions/{revision:\d+}/restore', [$admin, 'restoreRevision'])->can($edit);
        $r->get($id . '/preview', [$admin, 'preview'])->can($edit);
        $r->get($id . '/editor', [$editor, 'editor'])->can($edit);
        $r->get($id . '/editor/frame', [$editor, 'frame'])->can($edit);
        $r->post($id . '/render', [$editor, 'render'])->can($edit);
        $r->get($id . '/body', [$editor, 'show'])->can($edit);
        $r->put($id . '/body', [$editor, 'update'])->can($edit);
        // Orden de las fijadas y ajustes del archivo (V5-b).
        $r->get($p . '/order', [$admin, 'order'])->can($manage);
        $r->post($p . '/order', [$admin, 'saveOrder'])->can($manage);
        $r->post($p . '/settings', [$admin, 'saveSettings'])->can($manage);
    }

    /**
     * Rutas públicas en cada idioma (V5-b): /blog, /blog/categoria/{slug}, /blog/etiqueta/{slug} y
     * /blog/{slug}, con sus nombres traducidos (/en/blog/category/…). Antes que las páginas del sitio.
     *
     * @param class-string<\Kalyx\Site\Post\PostSiteController> $site
     */
    public static function public(Router $r, ?Container $c, string $kind, string $site): void
    {
        if ($c === null) {
            return;
        }
        try {
            $routes = $c->get(PublicRoutes::class);
            $languages = $c->get(SiteLanguages::class);
            $locales = ['', ...$languages->additional()];
        } catch (\Throwable) {
            return;
        }
        $slug = '{slug:[a-z0-9]+(?:-[a-z0-9]+)*}';
        foreach ($locales as $locale) {
            $prefix = $languages->prefix($locale);
            $base = ($prefix === '' ? '' : '/{lang:' . preg_quote(ltrim($prefix, '/'), '#') . '}') . '/' . $routes->slug(PostKind::module($kind), $locale);
            $r->get($base, [$site, 'archive']);
            // RSS (V5-c), antes que /{slug}: «feed» está reservado (PostService::FEED_SLUG).
            $r->get($base . '/' . PostService::FEED_SLUG, [$site, 'feed']);
            $r->get($base . '/' . $routes->slug('category', $locale) . '/' . $slug . '/' . PostService::FEED_SLUG, [$site, 'categoryFeed']);
            $r->get($base . '/' . $routes->slug('category', $locale) . '/' . $slug, [$site, 'category']);
            $r->get($base . '/' . $routes->slug('tag', $locale) . '/' . $slug, [$site, 'tag']);
            $r->get($base . '/' . $slug, [$site, 'show']);
        }
    }
}
