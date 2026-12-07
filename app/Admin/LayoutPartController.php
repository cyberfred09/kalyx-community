<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\HttpException;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Layout\Fonts;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Layout\LayoutPartRepository;
use Kalyx\Domain\Layout\LayoutPartService;
use Kalyx\Domain\Layout\LayoutTemplates;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Site\SiteSettings;
use Kalyx\Domain\Site\TypographyService;

defined('KALYX_ENTRY') || exit;

/**
 * Partes reutilizables: cabeceras, pies y sidebars (permiso de ruta: layout.manage).
 * En L1 el contenido de una parte solo se edita como JSON y solo con acceso total (ADR-0016);
 * con layout.manage se crean, renombran, marcan por defecto y eliminan.
 * También la tipografía global del sitio (ADR-0022).
 */
final class LayoutPartController
{
    private const REGION_LABELS = ['header' => /* @t */ 'Cabecera', 'footer' => /* @t */ 'Pie', 'sidebar' => /* @t */ 'Sidebar'];

    public function __construct(
        private readonly LayoutPartRepository $parts,
        private readonly LayoutPartService $service,
        private readonly WidgetRegistry $widgets,
        private readonly LayoutValidator $validator,
        private readonly AdminView $view,
        private readonly Rbac $rbac,
        private readonly SiteSettings $settings,
        private readonly TypographyService $typography,
        private readonly \Kalyx\Domain\Site\SiteLanguages $languages,
        private readonly \Kalyx\Domain\Page\AutoTranslation $auto,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
    ) {
    }

    public function index(Request $request): Response
    {
        $rows = $this->parts->all();
        foreach ($rows as &$row) {
            $row['usage'] = count($this->service->usage($row));
        }
        unset($row);
        return $this->view->page($request, 'parts/index', t('Diseño · Partes reutilizables'), [
            'rows' => $rows,
            'labels' => array_map('t', self::REGION_LABELS),
            'variants' => ['header' => array_map('t', LayoutTemplates::HEADERS), 'footer' => array_map('t', LayoutTemplates::FOOTERS)],
            'langs' => $this->languageNames(),
            'autoTranslate' => $this->auto->get()?->providerLabel(),
            'typography' => $this->settings->typography(),
            'fonts' => Fonts::schema(),
            'categories' => array_map('t', Fonts::CATEGORIES),
        ]);
    }

    public function typography(Request $request): Response
    {
        $body = $request->input('font_body');
        $headings = $request->input('font_headings');
        try {
            if (!self::stringOrNull($body) || !self::stringOrNull($headings)) {
                throw new PageException([t('Fuente no válida.')]);
            }
            $changed = $this->typography->update($this->actor($request), $body, $headings, $request->ip(), $request->userAgent());
            $this->view->flash('ok', $changed ? t('Tipografía guardada: ya se aplica en todo el sitio.') : t('Sin cambios.'));
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url('/admin/layout#tipografia'));
    }

    private static function stringOrNull(mixed $value): bool
    {
        return $value === null || is_string($value);
    }

    public function store(Request $request): Response
    {
        try {
            $region = (string) $request->input('region', '');
            // Diseño de partida (V4-b2): el selector de su tipo; sin él (formularios antiguos), vacía.
            $variant = in_array($region, ['header', 'footer'], true) ? $request->input('variant_' . $region, '') : '';
            $variant = is_string($variant) && $variant !== 'empty' ? $variant : '';
            $id = $this->service->create($this->actor($request), (string) $request->input('name', ''), $region,
                $request->ip(), $request->userAgent(), $variant, $this->profile->name());
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return Response::redirect($request->url('/admin/layout'));
        }
        $this->view->flash('ok', t('Parte creada.'));
        return Response::redirect($request->url("/admin/layout/parts/{$id}/edit"));
    }

    public function edit(Request $request): Response
    {
        $part = $this->target($request);
        return $this->form($request, $part, (string) $part['name'], self::pretty($this->validator->tidy($part['structure'], true)));
    }

    public function update(Request $request): Response
    {
        $part = $this->target($request);
        $name = (string) $request->input('name', '');
        $canJson = $this->rbac->can((int) $this->actor($request)['id'], Rbac::WILDCARD);
        $source = (string) $request->input('structure', '');
        try {
            // Sin acceso total solo se cambia el nombre: la estructura se conserva tal cual.
            $structure = $canJson ? LayoutValidator::decode($source) : $part['structure'];
            $result = $this->service->update($this->actor($request), (int) $part['id'], $name, $structure,
                (string) $request->input('base_hash', ''), $request->ip(), $request->userAgent());
        } catch (LayoutException $e) {
            return $this->form($request, $part, $name, $source, $e->errors(), $e->status());
        } catch (PageException $e) {
            $errors = array_map(static fn (string|array $err): array => is_array($err) ? $err : ['path' => '', 'message' => $err], $e->errors());
            return $this->form($request, $part, $name, $canJson ? $source : self::pretty($part['structure']), $errors, $e->status());
        }
        $this->view->flash('ok', $result['unchanged'] ? t('Sin cambios.') : t('Parte guardada: el cambio ya se ve en todas las páginas que la usan.'));
        return Response::redirect($request->url("/admin/layout/parts/{$part['id']}/edit"));
    }

    /** «Dejar de usar en <idioma>»: el idioma vuelve a la parte del idioma principal. */
    public function unsetDefault(Request $request): Response
    {
        $part = $this->target($request);
        try {
            $this->service->unsetDefault($this->actor($request), (int) $part['id'], $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Ese idioma usa ahora la del idioma principal. Si ya no la necesitas, puedes eliminar esta parte.'));
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url('/admin/layout'));
    }

    public function makeDefault(Request $request): Response
    {
        $part = $this->target($request);
        try {
            $this->service->makeDefault($this->actor($request), (int) $part['id'], $request->ip(), $request->userAgent());
            $this->view->flash('ok', match ($part['region']) {
                'header' => t('Ahora es la cabecera por defecto.'),
                'footer' => t('Ahora es el pie por defecto.'),
                default => t('Ahora es la sidebar por defecto.'),
            });
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url('/admin/layout'));
    }

    /** «Crear versión en <idioma>» (ADR-0043, M7): copia para traducir; idioma de la lista cerrada. */
    public function copyForLocale(Request $request): Response
    {
        $part = $this->target($request);
        $code = (string) $request->input('locale', '');
        $locale = null;
        foreach (array_keys($this->languages->all()) as $pageLocale) {
            if ($code === (string) $pageLocale && $this->languages->isMultilingual()) {
                $locale = (string) $pageLocale; // el de la lista, no el recibido
            }
        }
        try {
            if ($locale === null) {
                throw new PageException([t('Idioma no disponible.')]);
            }
            $id = $this->service->copyForLocale($this->actor($request), (int) $part['id'], $locale, $this->languages->name($locale), $request->ip(), $request->userAgent());
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
            return Response::redirect($request->url('/admin/layout'));
        }
        // «Crear y traducir» (traducción asistida): si falla, la copia queda con el texto original.
        $translator = $request->input('auto') === '1' ? $this->auto->get() : null;
        if ($translator !== null) {
            try {
                $copy = $this->parts->findById($id) ?? throw new PageException([t('La parte no existe.')], 404);
                $structure = $translator->translateStructure($this->actor($request), $copy['structure'], $this->languages->languageOf((string) ($part['locale'] ?? '')),
                    $this->languages->languageOf($locale), 'layout_part', $id, $request->ip(), $request->userAgent());
                if ($structure === $copy['structure']) {
                    // Sin textos propios (p. ej. logo, selector de idioma y menú: el menú se traduce en Menús).
                    $this->view->flash('ok', t('Versión creada. Esta parte no tiene textos propios que traducir; si lleva un menú, crea su versión traducida en Menús y ponla en esta parte.'));
                } else {
                    $this->service->update($this->actor($request), $id, (string) $copy['name'], $structure, (string) $copy['structure_hash'], $request->ip(), $request->userAgent());
                    $this->view->flash('ok', t('Versión creada y traducida con {proveedor}: revísala con «Editor visual».', ['proveedor' => $translator->providerLabel()]));
                }
            } catch (PageException $e) {
                $this->view->flash('fail', t('La traducción automática no se pudo hacer: {motivo} La versión tiene el texto original.', ['motivo' => implode(' ', $e->messages())]));
            }
            // Al listado: el editor visual no muestra avisos y la nueva versión se ve en la lista.
            return Response::redirect($request->url('/admin/layout'));
        }
        $this->view->flash('ok', t('Versión creada: tradúcela en el editor visual. Las páginas de ese idioma la usan si es la de por defecto.'));
        return Response::redirect($request->url("/admin/layout/parts/{$id}/editor"));
    }

    /** @return array<string, string> pages.locale => nombre, solo con más de un idioma */
    private function languageNames(): array
    {
        if (!$this->languages->isMultilingual()) {
            return [];
        }
        $out = [];
        foreach (array_keys($this->languages->all()) as $locale) {
            $out[(string) $locale] = $this->languages->name((string) $locale);
        }
        return $out;
    }

    public function delete(Request $request): Response
    {
        $part = $this->target($request);
        try {
            $this->service->delete($this->actor($request), (int) $part['id'], $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Parte «{nombre}» eliminada.', ['nombre' => $part['name']]));
        } catch (PageException $e) {
            $this->view->flash('fail', implode(' ', $e->messages()));
        }
        return Response::redirect($request->url('/admin/layout'));
    }

    /**
     * @param array<string, mixed> $part
     * @param list<array{path: string, message: string}> $errors
     */
    private function form(Request $request, array $part, string $name, string $source, array $errors = [], int $status = 200): Response
    {
        return $this->view->page($request, 'parts/edit', t('Diseño · {nombre}', ['nombre' => $part['name']]), [
            'part' => $part,
            'name' => $name,
            'source' => $source,
            'errors' => $errors,
            'label' => t(self::REGION_LABELS[$part['region']]),
            'usage' => $this->service->usage($part),
            'canJson' => $this->rbac->can((int) $this->actor($request)['id'], Rbac::WILDCARD),
            'catalog' => $this->widgets->catalog(),
        ], $status);
    }

    /** @return array<string, mixed> */
    private function target(Request $request): array
    {
        $id = (string) $request->attribute('id', '');
        $part = ctype_digit($id) && strlen($id) <= 9 ? $this->parts->findById((int) $id) : null;
        return $part ?? throw new HttpException(404);
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }

    /** @param array<string, mixed> $structure */
    private static function pretty(array $structure): string
    {
        return (string) json_encode($structure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
