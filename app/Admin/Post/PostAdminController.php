<?php
declare(strict_types=1);

namespace Kalyx\Admin\Post;

use Kalyx\Admin\AdminView;
use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Media\MediaRepository;
use Kalyx\Domain\Post\PostException;
use Kalyx\Domain\Post\PostKind;
use Kalyx\Domain\Post\PostLayout;
use Kalyx\Domain\Post\PostRepository;
use Kalyx\Domain\Post\PostService;
use Kalyx\Domain\Post\PostTaxonomy;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Site\SiteView;

defined('KALYX_ENTRY') || exit;

/**
 * Entradas y noticias en el panel (v5, V5-a). Un solo controlador para los dos módulos: cada módulo
 * lo extiende indicando su tipo (kind()), y sus rutas declaran los permisos «{módulo}.edit|publish|manage».
 * Las reglas de negocio están en PostService y PostTaxonomy; aquí solo HTTP y formularios.
 */
abstract class PostAdminController
{
    public const PER_PAGE = 25;

    public function __construct(
        protected readonly PostRepository $posts,
        protected readonly PostService $service,
        protected readonly PostTaxonomy $taxonomy,
        protected readonly AdminView $view,
        protected readonly Rbac $rbac,
        protected readonly SiteLanguages $languages,
        protected readonly SiteView $site,
        protected readonly MediaRepository $media,
        protected readonly \Kalyx\Domain\Post\PostSettings $postSettings,
        protected readonly \Kalyx\Site\Post\PostCards $cards,
    ) {
    }

    /** 'post' o 'news' */
    abstract protected function kind(): string;

    protected function base(): string
    {
        return '/admin/' . PostKind::module($this->kind());
    }

    // ------------------------------------------------------------ Listado y alta

    public function index(Request $request): Response
    {
        $kind = $this->kind();
        $status = (string) $request->query('status', '');
        $trash = (string) $request->query('trash', '') === '1';
        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'status' => in_array($status, PostRepository::STATUSES, true) ? $status : '',
            'lang' => '',
            'category' => max(0, (int) $request->query('category', 0)),
            'trash' => $trash ? '1' : '',
        ];
        $search = ['q' => $filters['q'], 'status' => $filters['status'], 'category' => $filters['category'], 'trash' => $trash];
        $lang = (string) $request->query('lang', '');
        $locale = '';
        foreach ($this->languages->all() as $pageLocale => $code) {
            if ($lang === $code && $this->languages->isMultilingual()) {
                $filters['lang'] = $code;
                $search['locale'] = $locale = (string) $pageLocale;
            }
        }
        $page = max(1, min(10_000, (int) $request->query('page', 1)));
        $result = $this->posts->search($kind, $search, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $now = time();
        foreach ($result['rows'] as &$row) {
            $row['scheduled'] = $row['status'] === 'published' && (int) PostService::unix($row['published_at']) > $now;
        }
        unset($row);
        return $this->view->page($request, 'posts/index', PostKind::label($kind), [
            'kind' => $kind,
            'base' => $this->base(),
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'filters' => $filters,
            'categories' => $this->taxonomy->categories($kind, $locale),
            'langs' => $this->languageInfo(),
            'can' => $this->permissions($request),
            'trashDays' => PostService::TRASH_DAYS,
        ]);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->create($this->actor($request), $this->kind(), $request->allInput(), $request->ip(), $request->userAgent());
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return Response::redirect($request->url($this->base()));
        }
        $this->view->flash('ok', t('Creada como borrador. Escribe el contenido en el editor visual.'));
        return Response::redirect($request->url($this->base() . "/{$id}/edit"));
    }

    // ------------------------------------------------------------ Ficha

    public function edit(Request $request): Response
    {
        return $this->editForm($request, $this->target($request));
    }

    public function updateMeta(Request $request): Response
    {
        $post = $this->target($request);
        try {
            $this->service->updateMeta($this->actor($request), $post['id'], $request->allInput(), $request->ip(), $request->userAgent());
        } catch (PostException $e) {
            return $this->editForm($request, $post, $e->messages(), $request->allInput(), $e->status());
        }
        $this->view->flash('ok', t('Datos guardados.'));
        return $this->back($request, $post);
    }

    public function publish(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->publish($a, $p['id'], $request->ip(), $request->userAgent()), static function (array $p): string {
            $at = PostService::unix($p['published_at']);
            return $at !== null && $at > time() ? t('Programada: se publicará el {fecha}.', ['fecha' => tdate((string) $p['published_at'])]) : t('Publicada.');
        });
    }

    public function unpublish(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->unpublish($a, $p['id'], $request->ip(), $request->userAgent()), t('Retirada: vuelve a ser un borrador.'));
    }

    public function review(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->requestReview($a, $p['id'], $request->ip(), $request->userAgent()), t('Enviada a revisión.'));
    }

    public function withdraw(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->withdrawReview($a, $p['id'], $request->ip(), $request->userAgent()), t('Vuelve a ser un borrador.'));
    }

    public function translate(Request $request): Response
    {
        $post = $this->target($request);
        $code = (string) $request->input('lang', '');
        $locale = null;
        foreach ($this->languages->all() as $pageLocale => $c) {
            if ($c === $code) {
                $locale = (string) $pageLocale;
            }
        }
        try {
            if ($locale === null) {
                throw new PostException([t('Idioma no disponible.')]);
            }
            $id = $this->service->translate($this->actor($request), $post['id'], $locale, $request->ip(), $request->userAgent());
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return $this->back($request, $post);
        }
        $this->view->flash('ok', t('Traducción creada como borrador, con los textos aún en el idioma original: tradúcelos en el editor.'));
        return Response::redirect($request->url($this->base() . "/{$id}/edit"));
    }

    public function trash(Request $request): Response
    {
        $post = $this->target($request);
        try {
            $this->service->trash($this->actor($request), $post['id'], $request->ip(), $request->userAgent());
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return $this->back($request, $post);
        }
        $this->view->flash('ok', t('«{titulo}» está en la papelera: se borrará del todo en {n} días.', ['titulo' => $post['title'], 'n' => PostService::TRASH_DAYS]));
        return Response::redirect($request->url($this->base()));
    }

    public function restore(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->restore($a, $p['id'], $request->ip(), $request->userAgent()), t('Recuperada de la papelera.'));
    }

    public function destroy(Request $request): Response
    {
        $post = $this->target($request);
        try {
            $this->service->destroy($this->actor($request), $post['id'], $request->ip(), $request->userAgent());
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return $this->back($request, $post);
        }
        $this->view->flash('ok', t('«{titulo}» borrada del todo.', ['titulo' => $post['title']]));
        return Response::redirect($request->url($this->base() . '?trash=1'));
    }

    // ------------------------------------------------------------ Revisiones y vista previa

    public function revisions(Request $request): Response
    {
        $post = $this->target($request);
        return $this->view->page($request, 'posts/revisions', t('Historial · {titulo}', ['titulo' => $post['title']]), [
            'crumbs' => [[(string) $post['title'], $this->base() . '/' . $post['id'] . '/edit']],
            'base' => $this->base(),
            'post' => $post,
            'revisions' => $this->posts->revisions($post['id']),
        ]);
    }

    public function restoreRevision(Request $request): Response
    {
        $revision = (int) $request->attribute('revision', 0);
        return $this->action($request, fn (array $p, array $a) => $this->service->restoreRevision($a, $p['id'], $revision, $request->ip(), $request->userAgent()),
            t('Revisión #{id} restaurada en el borrador.', ['id' => $revision]));
    }

    public function preview(Request $request): Response
    {
        $post = $this->target($request);
        $revisionId = (int) $request->query('revision', $post['draft_revision_id'] ?? 0);
        $revision = $revisionId > 0 ? $this->posts->revision($post['id'], $revisionId) : null;
        if ($revision === null) {
            throw new HttpException(404);
        }
        \Kalyx\Core\I18n\Translator::use($this->languages->translator((string) $post['locale']));
        return $this->site->page($request, PostLayout::page($post, $revision['structure']), ['title' => $post['title'], 'locale' => (string) $post['locale']], 200, true);
    }

    // ------------------------------------------------------------ Categorías

    public function categories(Request $request): Response
    {
        $locale = $this->localeFromQuery($request);
        return $this->view->page($request, 'posts/categories', t('Categorías · {modulo}', ['modulo' => PostKind::label($this->kind())]), [
            'base' => $this->base(),
            'locale' => $locale,
            'langs' => $this->languageInfo(),
            'categories' => $this->taxonomy->categories($this->kind(), $locale),
            'tags' => $this->taxonomy->tags($this->kind(), $locale),
        ]);
    }

    // ------------------------------------------------------------ Orden y archivo (V5-b)

    public function order(Request $request): Response
    {
        $locale = $this->localeFromQuery($request);
        return $this->view->page($request, 'posts/order', t('Orden y archivo · {modulo}', ['modulo' => PostKind::label($this->kind())]), [
            'kind' => $this->kind(),
            'base' => $this->base(),
            'locale' => $locale,
            'langs' => $this->languageInfo(),
            'list' => $this->postSettings->orderList($this->kind(), $locale),
            'config' => $this->postSettings->get($this->kind()),
            'pages' => $this->postSettings->pageOptions(),
            'maxPin' => PostService::MAX_PIN,
        ]);
    }

    public function saveOrder(Request $request): Response
    {
        $locale = $this->localeFromInput($request);
        $pins = $request->input('pins');
        try {
            $n = $this->postSettings->savePins($this->actor($request), $this->kind(), $locale, is_array($pins) ? $pins : [], $request->ip(), $request->userAgent());
            $this->view->flash('ok', $n === 0 ? t('No había cambios.') : t('Orden guardado.'));
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url($this->base() . '/order' . $this->langQuery($locale)));
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->postSettings->save($this->actor($request), $this->kind(), $request->allInput(), $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Ajustes guardados.'));
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url($this->base() . '/order'));
    }

    public function saveCategory(Request $request): Response
    {
        $locale = $this->localeFromInput($request);
        $id = $request->attribute('id');
        try {
            $this->taxonomy->saveCategory($this->actor($request), $this->kind(), $locale, $id === null ? null : (int) $id, $request->allInput(), $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Categoría guardada.'));
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url($this->base() . '/categories' . $this->langQuery($locale)));
    }

    public function deleteCategory(Request $request): Response
    {
        $category = $this->taxonomy->category((int) $request->attribute('id', 0));
        if ($category === null || $category['kind'] !== $this->kind()) {
            throw new HttpException(404);
        }
        try {
            $this->taxonomy->deleteCategory($this->actor($request), $this->kind(), $category['id'], $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Categoría «{nombre}» borrada. Las entradas que la tenían siguen publicadas.', ['nombre' => $category['name']]));
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url($this->base() . '/categories' . $this->langQuery($category['locale'])));
    }

    // ------------------------------------------------------------ Soporte

    /**
     * @param array<string, mixed> $post
     * @param list<string> $errors
     * @param array<string, mixed>|null $input lo enviado, si hubo errores
     */
    protected function editForm(Request $request, array $post, array $errors = [], ?array $input = null, int $status = 200): Response
    {
        $kind = $this->kind();
        $local = static fn (mixed $v): string => ($t = PostService::unix($v)) === null ? '' : (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i');
        $meta = $input !== null ? [
            'title' => (string) ($input['title'] ?? ''), 'slug' => (string) ($input['slug'] ?? ''), 'excerpt' => (string) ($input['excerpt'] ?? ''),
            'cover_media_id' => (int) ($input['cover_media_id'] ?? 0), 'seo_title' => (string) ($input['seo_title'] ?? ''), 'seo_description' => (string) ($input['seo_description'] ?? ''),
            'noindex' => !empty($input['noindex']), 'categories' => array_map('intval', (array) ($input['categories'] ?? [])), 'tags' => (string) ($input['tags'] ?? ''),
            'published_at' => (string) ($input['published_at'] ?? ''), 'pin_position' => (string) ($input['pin_position'] ?? ''), 'pinned_until' => (string) ($input['pinned_until'] ?? ''),
            'featured' => !empty($input['featured']), 'featured_until' => (string) ($input['featured_until'] ?? ''),
        ] : [
            'title' => (string) $post['title'], 'slug' => (string) $post['slug'], 'excerpt' => (string) $post['excerpt'], 'cover_media_id' => (int) ($post['cover_media_id'] ?? 0),
            'seo_title' => (string) ($post['meta_seo']['title'] ?? ''), 'seo_description' => (string) ($post['meta_seo']['description'] ?? ''), 'noindex' => !empty($post['meta_seo']['noindex']),
            'categories' => $this->taxonomy->categoryIds($post['id']), 'tags' => implode(', ', $this->taxonomy->tagNames($post['id'])),
            'published_at' => $local($post['published_at']), 'pin_position' => $post['pin_position'] === null ? '' : (string) $post['pin_position'],
            'pinned_until' => $local($post['pinned_until']), 'featured' => $post['featured'], 'featured_until' => $local($post['featured_until']),
        ];
        $group = $post['translation_of'] ?? $post['id'];
        $cover = $meta['cover_media_id'] > 0 ? ($this->thumbs([$meta['cover_media_id']])[$meta['cover_media_id']] ?? null) : null;
        $at = PostService::unix($post['published_at']);
        return $this->view->page($request, 'posts/edit', (string) $post['title'], [
            'kind' => $kind,
            'base' => $this->base(),
            'post' => $post,
            'meta' => $meta,
            'errors' => $errors,
            'cover' => $cover,
            'categories' => $this->taxonomy->categories($kind, (string) $post['locale']),
            'tagSuggestions' => array_column($this->taxonomy->tags($kind, (string) $post['locale'], 100), 'name'),
            'langs' => $this->languageInfo(),
            'translations' => $this->languages->isMultilingual() ? $this->posts->translations($group) : [],
            'dirty' => $post['draft_revision_id'] !== $post['published_revision_id'],
            'scheduled' => $post['status'] === 'published' && $at !== null && $at > time(),
            // En el sitio (V5-b): la publicada que ya se ve (con el módulo activo, que es el caso si se llega aquí).
            'publicPath' => $post['status'] === 'published' && $post['deleted_at'] === null && $at !== null && $at <= time()
                ? $this->cards->path((string) $post['kind'], (string) $post['locale'], (string) $post['slug']) : null,
            'can' => $this->permissions($request),
            'timezone' => date_default_timezone_get(),
            'maxPin' => PostService::MAX_PIN,
        ], $status);
    }

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): mixed $work
     * @param string|callable(array<string, mixed>): string $success
     */
    protected function action(Request $request, callable $work, string|callable $success): Response
    {
        $post = $this->target($request);
        try {
            $work($post, $this->actor($request));
            $this->view->flash('ok', is_string($success) ? $success : $success($this->posts->find($post['id']) ?? $post));
        } catch (PostException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return $this->back($request, $post);
    }

    /** @return array{edit: bool, publish: bool, manage: bool} */
    protected function permissions(Request $request): array
    {
        $id = (int) ($this->actor($request)['id'] ?? 0);
        $kind = $this->kind();
        return [
            'edit' => $this->rbac->can($id, PostKind::permission($kind, 'edit')),
            'publish' => $this->rbac->can($id, PostKind::permission($kind, 'publish')),
            'manage' => $this->rbac->can($id, PostKind::permission($kind, 'manage')),
        ];
    }

    /** @return array{multi: bool, names: array<string, string>, codes: array<string, string>} */
    protected function languageInfo(): array
    {
        $all = $this->languages->all();
        $names = [];
        foreach (array_keys($all) as $pageLocale) {
            $names[(string) $pageLocale] = $this->languages->name((string) $pageLocale);
        }
        return ['multi' => count($all) > 1, 'names' => $names, 'codes' => array_map('strval', $all)];
    }

    private function localeFromQuery(Request $request): string
    {
        return $this->localeOf((string) $request->query('lang', ''));
    }

    private function localeFromInput(Request $request): string
    {
        return $this->localeOf((string) $request->input('lang', ''));
    }

    private function localeOf(string $code): string
    {
        foreach ($this->languages->all() as $pageLocale => $c) {
            if ($code !== '' && $c === $code) {
                return (string) $pageLocale;
            }
        }
        return '';
    }

    private function langQuery(string $locale): string
    {
        return $locale === '' ? '' : '?lang=' . rawurlencode((string) ($this->languages->all()[$locale] ?? ''));
    }

    /**
     * Miniaturas de la biblioteca para el panel.
     *
     * @param list<int> $ids
     * @return array<int, array{thumb: string|null, alt: string}>
     */
    protected function thumbs(array $ids): array
    {
        $out = [];
        foreach ($this->media->views($ids) as $id => $m) {
            $variants = array_values(array_filter($m['variants'] ?? [], static fn (array $v): bool => ($v['type'] ?? 'webp') === 'webp' || ($v['type'] ?? '') === 'gif'));
            usort($variants, static fn (array $a, array $b): int => ($a['w'] ?? 0) <=> ($b['w'] ?? 0));
            $out[(int) $id] = ['thumb' => $variants !== [] ? '/media/' . $variants[0]['path'] : null, 'alt' => (string) ($m['alt'] ?? '')];
        }
        return $out;
    }

    /** @param array<string, mixed> $post */
    protected function back(Request $request, array $post): Response
    {
        return Response::redirect($request->url($this->base() . "/{$post['id']}/edit"));
    }

    /** @return array<string, mixed> la del módulo (otra, 404) */
    protected function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $post = ctype_digit($id) && strlen($id) <= 18 ? $this->posts->find((int) $id) : null;
        if ($post === null || $post['kind'] !== $this->kind()) {
            throw new HttpException(404);
        }
        return $post;
    }

    /** @return array<string, mixed> */
    protected function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
