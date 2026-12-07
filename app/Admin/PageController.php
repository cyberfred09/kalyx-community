<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Layout\LayoutPartRepository;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Page\PageService;
use Kalyx\Core\Config;
use Kalyx\Core\I18n\Translator;
use Kalyx\Domain\Site\PrivacyPolicy;
use Kalyx\Domain\Site\PrivacySettings;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;
use Kalyx\Site\SiteView;

defined('KALYX_ENTRY') || exit;

/**
 * Gestión de páginas en el panel. Los permisos se aplican por ruta (app/routes.php)
 * y las reglas de negocio en PageService; aquí solo HTTP y formularios.
 */
final class PageController
{
    public const PER_PAGE = 25;

    public function __construct(
        private readonly PageRepository $pages,
        private readonly PageService $service,
        private readonly LayoutPartRepository $parts,
        private readonly LayoutValidator $validator,
        private readonly WidgetRegistry $widgets,
        private readonly SiteSettings $settings,
        private readonly SiteView $site,
        private readonly AdminView $view,
        private readonly Rbac $rbac,
        private readonly SiteLanguages $languages,
        private readonly PrivacySettings $privacy,
        private readonly Config $config,
        private readonly \Kalyx\Domain\Page\AutoTranslation $auto,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
    ) {
    }

    // ------------------------------------------------------------ Listado y alta

    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', '');
        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'status' => in_array($status, PageRepository::STATUSES, true) ? $status : '',
            'lang' => '',
        ];
        // Filtro por idioma (ADR-0043): el valor es un código de la lista, nunca el recibido.
        $search = $filters;
        $lang = (string) $request->query('lang', '');
        foreach ($this->languages->all() as $pageLocale => $code) {
            if ($lang === $code && $this->languages->isMultilingual()) {
                $filters['lang'] = $code;
                $search['locale'] = $pageLocale;
            }
        }
        $page = max(1, min(10_000, (int) $request->query('page', 1)));
        $result = $this->pages->search($search, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $homeGroup = $this->homeGroup();
        foreach ($result['rows'] as &$row) {
            $row['public_path'] = $this->publicPath($row, $homeGroup);
        }
        unset($row);

        return $this->view->page($request, 'pages/index', t('Páginas'), [
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'filters' => $filters,
            'homeId' => $this->settings->homePageId(),
            'canCreate' => $this->can($request, 'page.create'),
            'langs' => $this->languageInfo(),
            'groups' => $this->languages->isMultilingual()
                ? $this->pages->translationsOf(array_map(static fn (array $r): int => $r['translation_of'] ?? $r['id'], $result['rows']))
                : [],
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->createForm($request, ['title' => '', 'slug' => '', 'template' => 'one_column', 'locale' => '']);
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->create($this->actor($request), $request->allInput(), $request->ip(), $request->userAgent());
        } catch (PageException $e) {
            return $this->createForm($request, $request->allInput(), $e->messages(), $e->status());
        }
        $this->view->flash('ok', t('Página creada como borrador.'));
        return Response::redirect($request->url("/admin/pages/{$id}/edit"));
    }

    // ------------------------------------------------------------ Edición

    public function edit(Request $request): Response
    {
        $page = $this->target($request);
        return $this->editForm($request, $page);
    }

    public function updateMeta(Request $request): Response
    {
        $page = $this->target($request);
        try {
            $this->service->updateMeta($this->actor($request), $page['id'], $request->allInput(), $request->ip(), $request->userAgent());
        } catch (PageException $e) {
            return $this->editForm($request, $page, ['meta' => $e->messages()], $request->allInput(), $e->status());
        }
        $this->view->flash('ok', t('Datos de la página guardados.'));
        return $this->back($request, $page);
    }

    /**
     * Formulario de regiones: cabecera, pie, ancho de página y sidebars (D7).
     * Se aplica sobre el borrador como una revisión nueva, con bloqueo optimista.
     */
    public function updateRegions(Request $request): Response
    {
        $page = $this->target($request);
        $draft = $this->service->draft($page['id']);
        $structure = $this->regionsFromForm($draft['structure'], $request);
        try {
            $result = $this->service->saveLayout($this->actor($request), $page['id'], $structure,
                (int) $request->input('base_revision', 0), t('Regiones'), $request->ip(), $request->userAgent());
        } catch (PageException $e) {
            if ($e->status() === 409) {
                $this->view->flash('warn', $e->getMessage() . ' ' . t('Se muestran los datos actuales: repite el cambio.'));
                return $this->back($request, $page);
            }
            return $this->editForm($request, $page, ['regions' => $e->messages()], [], $e->status());
        }
        $this->view->flash('ok', $result['unchanged'] ? t('Sin cambios en las regiones.') : t('Regiones guardadas en el borrador. Publica para que se vean en la web.'));
        return $this->back($request, $page);
    }

    // ------------------------------------------------------------ Estados

    public function publish(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->publish($a, $p['id'], $request->ip(), $request->userAgent()), t('Página publicada.'));
    }

    public function unpublish(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->unpublish($a, $p['id'], $request->ip(), $request->userAgent()), t('Página despublicada: ya no es visible en la web.'));
    }

    public function review(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->requestReview($a, $p['id'], $request->ip(), $request->userAgent()), t('Página enviada a revisión.'));
    }

    public function withdraw(Request $request): Response
    {
        return $this->action($request, fn (array $p, array $a) => $this->service->withdrawReview($a, $p['id'], $request->ip(), $request->userAgent()), t('La página vuelve a borrador.'));
    }

    public function makeHome(Request $request): Response
    {
        $clear = $request->input('clear') === '1';
        return $this->action($request, fn (array $p, array $a) => $this->service->setHome($a, $clear ? null : $p['id'], $request->ip(), $request->userAgent()),
            $clear ? t('La portada vuelve a ser la de bienvenida.') : t('Es la nueva página de inicio del sitio.'));
    }

    /** «Traducir a <idioma>» (ADR-0043, M9): crea la traducción en borrador y abre el editor visual. */
    public function translate(Request $request): Response
    {
        $page = $this->target($request);
        $code = (string) $request->input('locale', '');
        $locale = null;
        foreach ($this->languages->all() as $pageLocale => $language) {
            if ($code === $language) {
                $locale = $pageLocale;
            }
        }
        try {
            if ($locale === null) {
                throw new PageException([t('Idioma no disponible.')]);
            }
            $prefill = $this->privacyContent($page, $locale);
            $id = $this->service->translate($this->actor($request), $page['id'], $locale, $request->ip(), $request->userAgent(), $prefill);
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return $this->back($request, $page);
        }
        // «Copiar y traducir» (traducción asistida, A5): si falla, el borrador queda con el original.
        $translator = $request->input('auto') === '1' && $prefill === null ? $this->auto->get() : null;
        if ($translator !== null) {
            try {
                $translator->translatePage($this->actor($request), $id, (string) $page['locale'], $request->ip(), $request->userAgent());
                $this->view->flash('ok', t('Traducción automática ({proveedor}) creada como borrador: revísala en el editor antes de publicarla.', ['proveedor' => $translator->providerLabel()]));
            } catch (PageException $e) {
                $this->view->flash('fail', t('La traducción automática no se pudo hacer: {motivo} El borrador tiene el texto original.', ['motivo' => implode(' ', $e->messages())]));
            }
            return Response::redirect($request->url("/admin/pages/{$id}/editor"));
        }
        if ($request->input('auto') === 'browser' && $prefill === null && $this->auto->get() !== null) {
            // El navegador traduce en el editor: se abre con el diálogo preparado.
            return Response::redirect($request->url("/admin/pages/{$id}/editor?traducir=navegador"));
        }
        $this->view->flash('ok', $prefill !== null
            ? t('Traducción creada como borrador con el modelo de política de ese idioma: completa los datos entre corchetes y publícala.')
            : t('Traducción creada como borrador con el contenido original: tradúcela en el editor y publícala.'));
        return Response::redirect($request->url("/admin/pages/{$id}/editor"));
    }

    /**
     * Si la página es la política de privacidad estándar, su traducción se rellena con el modelo
     * de lang/<idioma>/content/privacy-policy.php en lugar de copiar el texto original (M9).
     *
     * @param array<string, mixed> $page
     * @return array{title: string, slug: string, structure: array<string, mixed>}|null
     */
    private function privacyContent(array $page, string $locale): ?array
    {
        $policy = $this->privacy->page();
        if ($policy === null || ($policy['translation_of'] ?? $policy['id']) !== ($page['translation_of'] ?? $page['id'])) {
            return null;
        }
        $previous = Translator::current();
        Translator::use($this->languages->translator($locale));
        try {
            $content = PrivacyPolicy::content();
            return ['title' => $content['title'], 'slug' => $content['slug'],
                'structure' => PrivacyPolicy::structure($this->profile->name(), $this->profile->contactEmail())];
        } finally {
            Translator::use($previous);
        }
    }

    public function delete(Request $request): Response
    {
        $page = $this->target($request);
        try {
            $this->service->delete($this->actor($request), $page['id'], $request->ip(), $request->userAgent());
        } catch (PageException $e) {
            $this->view->flash('fail', $e->getMessage());
            return $this->back($request, $page);
        }
        $this->view->flash('ok', t('Página «{titulo}» eliminada.', ['titulo' => $page['title']]));
        return Response::redirect($request->url('/admin/pages'));
    }

    // ------------------------------------------------------------ Revisiones y vista previa

    public function revisions(Request $request): Response
    {
        $page = $this->target($request);
        return $this->view->page($request, 'pages/revisions', t('Historial · {titulo}', ['titulo' => $page['title']]), [
            'crumbs' => [[(string) $page['title'], '/admin/pages/' . (int) $page['id'] . '/edit']],
            'pageRow' => $page,
            'revisions' => $this->pages->revisions($page['id']),
            'canEdit' => $this->can($request, 'page.edit'),
        ]);
    }

    public function restore(Request $request): Response
    {
        $revision = (string) $request->attribute('revision', '');
        return $this->action($request, fn (array $p, array $a) => $this->service->restore($a, $p['id'], (int) $revision, $request->ip(), $request->userAgent()),
            t('Revisión #{id} restaurada en el borrador.', ['id' => $revision]));
    }

    public function preview(Request $request): Response
    {
        $page = $this->target($request);
        $revisionId = (int) $request->query('revision', $page['draft_revision_id'] ?? 0);
        $revision = $revisionId > 0 ? $this->pages->revision($page['id'], $revisionId) : null;
        if ($revision === null) {
            throw new HttpException(404);
        }
        // Como la verá el visitante: textos del sistema en el idioma de la página (ADR-0043, M4).
        \Kalyx\Core\I18n\Translator::use($this->languages->translator((string) $page['locale']));
        // «Ver como…» (C12): visitante, miembro de un plan o no miembro.
        return $this->site->page($request, $revision['structure'], ['title' => $page['title'], 'page_id' => $page['id'], 'locale' => (string) $page['locale'],
            'simulate' => (string) $request->query('as', 'visitor')], 200, true);
    }

    // ------------------------------------------------------------ Editor JSON avanzado (ADR-0016, solo Full Access)

    public function json(Request $request): Response
    {
        $page = $this->target($request);
        $draft = $this->service->draft($page['id']);
        return $this->jsonForm($request, $page, self::pretty($draft['structure']), $draft['revision_id']);
    }

    public function saveJson(Request $request): Response
    {
        $page = $this->target($request);
        $source = (string) $request->input('structure', '');
        $base = (int) $request->input('base_revision', 0);
        try {
            $structure = LayoutValidator::decode($source);
            if ($request->input('action') === 'validate') {
                $this->validator->page($structure, $this->parts->regionOf(...));
                return $this->jsonForm($request, $page, $source, $base, [], t('La estructura es válida. Todavía no se ha guardado.'));
            }
            $result = $this->service->saveLayout($this->actor($request), $page['id'], $structure, $base,
                (string) $request->input('note', '') ?: t('Editor JSON'), $request->ip(), $request->userAgent());
        } catch (LayoutException $e) {
            return $this->jsonForm($request, $page, $source, $base, $e->errors(), null, $e->status());
        } catch (PageException $e) {
            if ($e->status() === 409) {
                return $this->jsonForm($request, $page, $source, $base, [['path' => '', 'message' => $e->getMessage()
                    . ' ' . t('Copia tus cambios, recarga el editor y vuelve a aplicarlos.')]], null, 409);
            }
            return $this->jsonForm($request, $page, $source, $base, array_map(
                static fn (string|array $err): array => is_array($err) ? $err : ['path' => '', 'message' => $err], $e->errors()
            ), null, $e->status());
        }
        $this->view->flash('ok', $result['unchanged'] ? t('Sin cambios: la estructura es idéntica al borrador.') : t('Guardado como revisión #{id} del borrador.', ['id' => $result['revision_id']]));
        return Response::redirect($request->url("/admin/pages/{$page['id']}/json"));
    }

    // ------------------------------------------------------------ Soporte

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): mixed $operation
     */
    /**
     * Idiomas para las plantillas: multi (hay más de uno), names (pages.locale => nombre) y
     * codes (pages.locale => código de idioma).
     *
     * @return array{multi: bool, names: array<string, string>, codes: array<string, string>}
     */
    private function languageInfo(): array
    {
        $all = $this->languages->all();
        $names = [];
        foreach (array_keys($all) as $pageLocale) {
            $names[(string) $pageLocale] = $this->languages->name((string) $pageLocale);
        }
        return ['multi' => count($all) > 1, 'names' => $names, 'codes' => $all];
    }

    /** Grupo de traducciones de la página de inicio (su portada en cada idioma). */
    private function homeGroup(): ?int
    {
        $homeId = $this->settings->homePageId();
        $home = $homeId === null ? null : $this->pages->findById($homeId);
        return $home === null ? null : ($home['translation_of'] ?? $home['id']);
    }

    /** @param array<string, mixed> $page URL pública relativa: /slug, /en/slug, / o /en */
    private function publicPath(array $page, ?int $homeGroup): string
    {
        $isHome = $homeGroup !== null && ($page['translation_of'] ?? $page['id']) === $homeGroup;
        return $this->languages->path((string) $page['locale'], $isHome ? null : (string) $page['slug']);
    }

    private function action(Request $request, callable $operation, string $success): Response
    {
        $page = $this->target($request);
        try {
            $operation($page, $this->actor($request));
            $this->view->flash('ok', $success);
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return $this->back($request, $page);
    }

    /**
     * Aplica el formulario de regiones a una copia del borrador. No valida: lo hace saveLayout()
     * (con rutas JSON en los errores).
     *
     * @param array<string, mixed> $structure
     * @return array<string, mixed>
     */
    private function regionsFromForm(array $structure, Request $request): array
    {
        foreach (['header', 'footer'] as $region) {
            $mode = (string) $request->input("{$region}_mode", 'default');
            $structure['regions'][$region] = match (true) {
                $mode === 'default' => ['part' => 'default'],
                $mode === 'hidden' => ['enabled' => false],
                $mode === 'custom' => isset($structure['regions'][$region]['spaces']) ? $structure['regions'][$region] : ['spaces' => []],
                (bool) preg_match('/^part:(\d{1,9})$/', $mode, $m) => ['part' => (int) $m[1]],
                default => ['part' => 'default'],
            };
        }

        $structure['settings']['max_width'] = ['value' => self::number($request->input('max_width_value')), 'unit' => (string) $request->input('max_width_unit', 'px')];
        $structure['settings']['stack_below'] = (string) $request->input('stack_below', 'md');

        $existing = [];
        foreach ($structure['regions']['sidebars'] ?? [] as $sidebar) {
            $existing[$sidebar['id']] = $sidebar;
        }
        $rows = $request->input('sidebars', []);
        $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        usort($rows, static fn (array $a, array $b): int => (int) ($a['order'] ?? 0) <=> (int) ($b['order'] ?? 0));

        $sidebars = [];
        foreach (array_slice($rows, 0, 8) as $row) {
            if (($row['remove'] ?? '') === '1') {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            $sidebar = $existing[$id] ?? ['id' => LayoutValidator::newId('b'), 'spaces' => []];
            $sidebar['side'] = (string) ($row['side'] ?? 'left');
            $sidebar['width'] = ['value' => self::number($row['width_value'] ?? null), 'unit' => (string) ($row['width_unit'] ?? 'px')];
            $sidebar['sticky'] = ($row['sticky'] ?? '') === '1';
            $sidebar['mobile'] = (string) ($row['mobile'] ?? 'after');
            $source = (string) ($row['source'] ?? 'own');
            if (preg_match('/^\d{1,9}$/', $source)) {
                $sidebar['part'] = (int) $source;
                unset($sidebar['spaces'], $sidebar['style']);
            } else {
                unset($sidebar['part']);
                $sidebar['spaces'] ??= [];
            }
            $sidebars[] = $sidebar;
        }
        $add = (string) $request->input('add_sidebar', '');
        if ($add === 'left' || $add === 'right') {
            $sidebars[] = ['id' => LayoutValidator::newId('b'), 'side' => $add, 'width' => ['value' => 260, 'unit' => 'px'],
                'sticky' => false, 'mobile' => 'after', 'spaces' => []];
        }
        $structure['regions']['sidebars'] = $sidebars;
        return $structure;
    }

    /** Número del formulario: entero, decimal o el texto tal cual (para que el validador lo rechace). */
    private static function number(mixed $value): int|float|string
    {
        $value = trim((string) $value);
        if (preg_match('/^-?\d{1,6}$/', $value)) {
            return (int) $value;
        }
        if (preg_match('/^-?\d{1,6}[.,]\d{1,3}$/', $value)) {
            return (float) str_replace(',', '.', $value);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $errors
     */
    private function createForm(Request $request, array $values, array $errors = [], int $status = 200): Response
    {
        return $this->view->page($request, 'pages/create', t('Nueva página'), [
            'values' => ['title' => (string) ($values['title'] ?? ''), 'slug' => (string) ($values['slug'] ?? ''), 'template' => (string) ($values['template'] ?? 'one_column'), 'locale' => (string) ($values['locale'] ?? '')],
            'templates' => array_map('t', LayoutDefaults::TEMPLATES),
            'langs' => $this->languageInfo(),
            'errors' => $errors,
        ], $status);
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, list<string>> $errors por formulario: meta, regions
     * @param array<string, mixed> $values valores reenviados del formulario de metadatos
     */
    /** ¿El borrador es una traducción automática aún sin publicar? (A5) */
    private function autoPending(array $page, int $draftRevision): bool
    {
        if ($page['published_revision_id'] === $draftRevision) {
            return false;
        }
        $note = (string) ($this->pages->revision((int) $page['id'], $draftRevision)['note'] ?? '');
        // La nota se guarda en el idioma de quien tradujo: se reconoce en el de origen y en el actual.
        return $note !== '' && (str_starts_with($note, 'Traducción automática (')
            || str_starts_with($note, explode(' (', t('Traducción automática ({proveedor}): pendiente de revisar'))[0] . ' ('));
    }

    private function editForm(Request $request, array $page, array $errors = [], array $values = [], int $status = 200): Response
    {
        $draft = $this->service->draft($page['id']);
        $seo = $page['meta_seo'];
        return $this->view->page($request, 'pages/edit', $page['title'], [
            'pageRow' => $page,
            'draft' => $draft,
            'meta' => [
                'title' => (string) ($values['title'] ?? $page['title']),
                'slug' => (string) ($values['slug'] ?? $page['slug']),
                'seo_title' => (string) ($values['seo_title'] ?? $seo['title'] ?? ''),
                'seo_description' => (string) ($values['seo_description'] ?? $seo['description'] ?? ''),
                'noindex' => $values !== [] ? ($values['noindex'] ?? '') === '1' : ($seo['noindex'] ?? false) === true,
            ],
            'errors' => $errors,
            'parts' => $this->parts->all(),
            'isHome' => $this->settings->homePageId() === $page['id'],
            'publicPath' => $this->publicPath($page, $this->homeGroup()),
            'langs' => $this->languageInfo(),
            'translations' => $this->languages->isMultilingual() ? $this->pages->translations($page['translation_of'] ?? $page['id']) : [],
            'autoTranslate' => $this->languages->isMultilingual() ? $this->auto->get()?->providerLabel() : null,
            'autoPending' => $this->autoPending($page, $draft['revision_id']),
            'dirty' => $page['published_revision_id'] !== null && $page['published_revision_id'] !== $draft['revision_id'],
            'can' => [
                'edit' => $this->can($request, 'page.edit'),
                'publish' => $this->can($request, 'page.publish'),
                'delete' => $this->can($request, 'page.delete'),
                'settings' => $this->can($request, 'system.settings'),
                'json' => $this->can($request, Rbac::WILDCARD),
                'create' => $this->can($request, 'page.create'),
            ],
        ], $status);
    }

    /**
     * @param array<string, mixed> $page
     * @param list<array{path: string, message: string}> $errors
     */
    private function jsonForm(Request $request, array $page, string $source, int $base, array $errors = [], ?string $notice = null, int $status = 200): Response
    {
        return $this->view->page($request, 'pages/json', t('Editor JSON · {titulo}', ['titulo' => $page['title']]), [
            'crumbs' => [[(string) $page['title'], '/admin/pages/' . (int) $page['id'] . '/edit']],
            'pageRow' => $page,
            'source' => $source,
            'base' => $base,
            'errors' => $errors,
            'notice' => $notice,
            'catalog' => $this->widgets->catalog(),
            'parts' => $this->parts->all(),
        ], $status);
    }

    /** @param array<string, mixed> $page */
    private function back(Request $request, array $page): Response
    {
        return Response::redirect($request->url("/admin/pages/{$page['id']}/edit"));
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $page = ctype_digit($id) && strlen($id) <= 18 ? $this->pages->findById((int) $id) : null;
        return $page ?? throw new HttpException(404);
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    private function can(Request $request, string $permission): bool
    {
        return $this->rbac->can((int) $this->actor($request)['id'], $permission);
    }

    /** @param array<string, mixed> $structure */
    private static function pretty(array $structure): string
    {
        return (string) json_encode($structure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
