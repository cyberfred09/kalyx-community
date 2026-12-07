<?php
declare(strict_types=1);

namespace Kalyx\Domain\Page;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Layout\LayoutPartRepository;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\MediaRefs;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Media\MediaRepository;
use Kalyx\Domain\Site\SiteLanguages;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Casos de uso de las páginas (ADR-0015).
 *
 * - Editar la estructura nunca toca la web: crea una revisión y mueve el borrador.
 *   Solo publish() cambia lo que ven los visitantes.
 * - Guardado con bloqueo optimista: se parte de una revisión ($baseRevision) y, si el
 *   borrador ha cambiado entretanto, 409 con la revisión actual.
 * - Los metadatos de una página publicada (título, slug, SEO) son visibles al instante,
 *   así que cambiarlos exige page.publish.
 * - Cada operación se audita en la misma transacción.
 *
 * $actor es el usuario autenticado (array de UserRepository).
 */
final class PageService
{
    public const KEEP_REVISIONS = 50;

    public function __construct(
        private readonly Connection $db,
        private readonly PageRepository $pages,
        private readonly LayoutPartRepository $parts,
        private readonly LayoutValidator $validator,
        private readonly SiteSettings $settings,
        private readonly AuditTrail $audit,
        private readonly Rbac $rbac,
        // Índice de usos de medios (ADR-0027); sin ellos (tests del motor) no se indexa.
        private readonly ?MediaRepository $media = null,
        private readonly ?WidgetRegistry $widgets = null,
        // Idiomas del sitio (ADR-0043); sin ellos solo existe el principal ('').
        private readonly ?SiteLanguages $languages = null,
        // Rutas del comercio por idioma (v2, C8b): sus nombres activos no pueden ser slugs.
        private readonly ?\Kalyx\Domain\Site\PublicRoutes $routes = null,
    ) {
    }

    /** El slug lo usa una ruta del comercio activa en ese idioma (/cuenta, /en/shop…). */
    private function routeProblem(string $slug, string $locale): ?string
    {
        try {
            $reserved = $this->routes?->reserved($locale) ?? [];
        } catch (\Throwable) {
            return null;
        }
        return in_array($slug, $reserved, true) ? t('El slug «{slug}» está reservado por el sistema.', ['slug' => $slug]) : null;
    }

    /** @param array<string, mixed> $structure */
    private function indexMedia(int $revisionId, array $structure): void
    {
        if ($this->media !== null && $this->widgets !== null) {
            $this->media->indexRevision($revisionId, MediaRefs::collect($structure, $this->widgets));
        }
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input title, slug (opcional), template
     */
    public function create(array $actor, array $input, string $ip, string $ua): int
    {
        $title = self::title($input['title'] ?? '');
        $slug = trim((string) ($input['slug'] ?? '')) === '' ? Slug::fromTitle($title) : trim((string) $input['slug']);
        $template = (string) ($input['template'] ?? 'one_column');
        $locale = (string) ($input['locale'] ?? '');

        $errors = [];
        if (!$this->isSiteLocale($locale)) {
            $errors[] = t('Idioma no disponible.');
        }
        if ($title === '' || mb_strlen($title) > 255) {
            $errors[] = t('El título es obligatorio (máx. 255 caracteres).');
        }
        if (($problem = Slug::problem($slug) ?? $this->routeProblem($slug, $locale)) !== null) {
            $errors[] = $problem;
        }
        if (!isset(LayoutDefaults::TEMPLATES[$template])) {
            $errors[] = t('Plantilla no válida.');
        }
        if ($errors !== []) {
            throw new PageException($errors);
        }

        return $this->slugGuard($slug, fn (): int => $this->db->transaction(function () use ($actor, $title, $slug, $template, $locale, $ip, $ua): int {
            if ($this->pages->slugTaken($slug, $locale)) {
                throw new PageException([t('Ya existe una página con el slug «{slug}».', ['slug' => $slug])]);
            }
            $structure = $this->validate(LayoutDefaults::page($template, $title));
            $id = $this->pages->create($title, $slug, (int) $actor['id'], $structure, null, $locale);
            $revision = $this->pages->addRevision($id, $structure, LayoutValidator::hash($structure), (int) $actor['id'], t('Creación'));
            $this->indexMedia($revision, $structure);
            $this->pages->setDraft($id, $revision);
            $this->audit->record((int) $actor['id'], 'page.created', 'page', (string) $id,
                ['title' => $title, 'slug' => $slug, 'template' => $template] + ($locale !== '' ? ['locale' => $locale] : []), $ip, $ua);
            return $id;
        }));
    }

    /**
     * «Traducir a <idioma>» (M9): crea la traducción como borrador, copiando el borrador de
     * la página (estructura, título y SEO; textos aún en el idioma de origen) y la une al
     * grupo de traducciones. Slug: el mismo, o con sufijo si ya está ocupado en ese idioma.
     *
     * @param array<string, mixed> $actor
     */
    /**
     * @param array{title: string, slug: string, structure: array<string, mixed>}|null $content
     *        contenido propio de la traducción (p. ej. la política estándar en ese idioma) en
     *        lugar de copiar el de la original
     */
    public function translate(array $actor, int $id, string $locale, string $ip, string $ua, ?array $content = null): int
    {
        if (!$this->isSiteLocale($locale)) {
            throw new PageException([t('Idioma no disponible.')]);
        }
        return $this->db->transaction(function () use ($actor, $id, $locale, $ip, $ua, $content): int {
            $page = $this->mustFind($id);
            $group = $page['translation_of'] ?? $page['id'];
            $this->mustFind($group, true); // serializa las traducciones del mismo grupo
            $existing = $this->pages->translations($group);
            if (isset($existing[$locale])) {
                throw new PageException([t('Esta página ya tiene versión en ese idioma.')], 409);
            }
            $structure = $this->validate($content['structure'] ?? $this->draft($id)['structure']);
            $base = $content !== null && Slug::problem($content['slug']) === null ? $content['slug'] : $page['slug'];
            $slug = $base;
            for ($i = 2; $this->pages->slugTaken($slug, $locale); $i++) {
                $slug = mb_substr($base, 0, Slug::MAX - 4) . '-' . $i;
            }
            $newId = $this->pages->create($content['title'] ?? $page['title'], $slug, (int) $actor['id'], $structure, $page['meta_seo'] === [] ? null : $page['meta_seo'], $locale, $group);
            $revision = $this->pages->addRevision($newId, $structure, LayoutValidator::hash($structure), (int) $actor['id'], /* @t */ 'Traducción creada');
            $this->indexMedia($revision, $structure);
            $this->pages->setDraft($newId, $revision);
            $this->audit->record((int) $actor['id'], 'page.translation_created', 'page', (string) $newId,
                ['from' => $id, 'locale' => $locale, 'slug' => $slug], $ip, $ua);
            return $newId;
        });
    }

    /** ¿Es un idioma del sitio ('' = principal)? */
    private function isSiteLocale(string $locale): bool
    {
        return $locale === '' || ($this->languages !== null && in_array($locale, $this->languages->additional(), true));
    }

    /**
     * Título, slug y SEO.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input title, slug, seo_title, seo_description, noindex
     */
    public function updateMeta(array $actor, int $id, array $input, string $ip, string $ua): void
    {
        $title = self::title($input['title'] ?? '');
        $slug = trim((string) ($input['slug'] ?? ''));
        $seo = array_filter([
            'title' => self::title($input['seo_title'] ?? ''),
            'description' => trim((string) preg_replace('/\s+/u', ' ', mb_scrub((string) ($input['seo_description'] ?? ''), 'UTF-8'))),
            'noindex' => filter_var($input['noindex'] ?? false, FILTER_VALIDATE_BOOL),
        ], static fn (mixed $v): bool => $v !== '' && $v !== false);

        $errors = [];
        if ($title === '' || mb_strlen($title) > 255) {
            $errors[] = t('El título es obligatorio (máx. 255 caracteres).');
        }
        if (($problem = Slug::problem($slug)) !== null) {
            $errors[] = $problem;
        }
        if (mb_strlen($seo['title'] ?? '') > 120) {
            $errors[] = t('El título SEO admite como máximo 120 caracteres.');
        }
        if (mb_strlen($seo['description'] ?? '') > 300) {
            $errors[] = t('La descripción SEO admite como máximo 300 caracteres.');
        }
        if ($errors !== []) {
            throw new PageException($errors);
        }

        $this->slugGuard($slug, fn () => $this->db->transaction(function () use ($actor, $id, $title, $slug, $seo, $ip, $ua): void {
            $page = $this->mustFind($id, true);
            if ($page['status'] === 'published' && !$this->rbac->can((int) $actor['id'], 'page.publish')) {
                throw new PageException([t('La página está publicada: cambiar su título, slug o SEO requiere permiso de publicación.')], 403);
            }
            if ($slug !== $page['slug'] && $this->pages->slugTaken($slug, $page['locale'], $id)) {
                throw new PageException([t('Ya existe una página con el slug «{slug}».', ['slug' => $slug])]);
            }
            if ($slug !== $page['slug'] && ($problem = $this->routeProblem($slug, (string) $page['locale'])) !== null) {
                throw new PageException([$problem]);
            }
            $diff = [];
            foreach (['title' => $title, 'slug' => $slug] as $field => $value) {
                if ($page[$field] !== $value) {
                    $diff[$field] = [$page[$field], $value];
                }
            }
            // JSONB reordena las claves: se compara sin tener en cuenta el orden.
            if ($page['meta_seo'] != $seo) {
                $diff['meta_seo'] = [$page['meta_seo'], $seo];
            }
            if ($diff === []) {
                return;
            }
            $this->pages->updateMeta($id, $title, $slug, $seo === [] ? null : $seo);
            $this->audit->record((int) $actor['id'], 'page.updated', 'page', (string) $id, $diff, $ip, $ua);
        }));
    }

    /**
     * Borrador actual para el editor.
     *
     * @return array{revision_id: int, structure: array<string, mixed>}
     */
    public function draft(int $id): array
    {
        $page = $this->mustFind($id);
        $revision = $page['draft_revision_id'] !== null ? $this->pages->revision($id, $page['draft_revision_id']) : null;
        if ($revision === null) {
            throw new PageException([t('La página no tiene borrador.')], 404);
        }
        return ['revision_id' => (int) $revision['id'], 'structure' => $this->validator->tidy($revision['structure'])];
    }

    /**
     * Guarda la estructura como nueva revisión del borrador.
     *
     * @param array<string, mixed> $actor
     * @return array{revision_id: int, unchanged: bool}
     * @throws PageException 409 si el borrador ya no es $baseRevision; 422 con errores de ruta JSON
     */
    public function saveLayout(array $actor, int $id, mixed $structure, int $baseRevision, ?string $note, string $ip, string $ua): array
    {
        $normalized = $this->validate($structure);
        $note = $note === null ? null : mb_substr(trim((string) preg_replace('/\s+/u', ' ', $note)), 0, 255);
        $hash = LayoutValidator::hash($normalized);

        return $this->db->transaction(function () use ($actor, $id, $normalized, $hash, $baseRevision, $note, $ip, $ua): array {
            $page = $this->mustFind($id, true); // FOR UPDATE: serializa los guardados de la misma página
            if ($page['draft_revision_id'] !== $baseRevision) {
                throw new PageException([t('La página ha cambiado desde que la abriste (otra persona o pestaña guardó antes).')],
                    409, $page['draft_revision_id']);
            }
            $current = $this->pages->revision($id, $baseRevision);
            if ($current !== null && hash_equals((string) $current['structure_hash'], $hash)) {
                return ['revision_id' => $baseRevision, 'unchanged' => true];
            }
            $revision = $this->pages->addRevision($id, $normalized, $hash, (int) $actor['id'], $note !== '' ? $note : null);
            $this->indexMedia($revision, $normalized);
            $this->pages->setDraft($id, $revision);
            $this->pages->purgeRevisions($id, self::KEEP_REVISIONS);
            $this->audit->record((int) $actor['id'], 'page.layout_saved', 'page', (string) $id,
                ['revision_id' => $revision, 'structure_hash' => $hash], $ip, $ua);
            return ['revision_id' => $revision, 'unchanged' => false];
        });
    }

    /** @param array<string, mixed> $actor */
    public function publish(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $page = $this->mustFind($id, true);
            $draft = $page['draft_revision_id'] !== null ? $this->pages->revision($id, $page['draft_revision_id']) : null;
            if ($draft === null) {
                throw new PageException([t('La página no tiene borrador que publicar.')]);
            }
            // Las partes referenciadas pueden haber desaparecido desde que se guardó el borrador.
            $this->validate($draft['structure']);
            if ($page['status'] === 'published' && $page['published_revision_id'] === (int) $draft['id']) {
                return;
            }
            $this->pages->publish($id, (int) $draft['id']);
            $this->audit->record((int) $actor['id'], 'page.published', 'page', (string) $id,
                ['revision_id' => (int) $draft['id'], 'slug' => $page['slug']], $ip, $ua);
        });
    }

    /** @param array<string, mixed> $actor */
    public function unpublish(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $page = $this->mustFind($id, true);
            if ($page['status'] !== 'published') {
                return;
            }
            $this->guardNotHome($id, 'despublicar');
            $this->pages->unpublish($id);
            $this->audit->record((int) $actor['id'], 'page.unpublished', 'page', (string) $id,
                ['revision_id' => $page['published_revision_id']], $ip, $ua);
        });
    }

    /** Borrador → en revisión (lo pide quien edita sin permiso de publicación). */
    public function requestReview(array $actor, int $id, string $ip, string $ua): void
    {
        $this->transition($actor, $id, 'draft', 'review', 'page.review_requested', $ip, $ua);
    }

    /** En revisión → borrador (retirar la petición o rechazarla). */
    public function withdrawReview(array $actor, int $id, string $ip, string $ua): void
    {
        $this->transition($actor, $id, 'review', 'draft', 'page.review_withdrawn', $ip, $ua);
    }

    /**
     * Restaura una revisión antigua creando una nueva con su contenido (el historial no se reescribe).
     *
     * @param array<string, mixed> $actor
     */
    public function restore(array $actor, int $id, int $revisionId, string $ip, string $ua): int
    {
        return $this->db->transaction(function () use ($actor, $id, $revisionId, $ip, $ua): int {
            $page = $this->mustFind($id, true);
            $old = $this->pages->revision($id, $revisionId);
            if ($old === null) {
                throw new PageException([t('La revisión no existe.')], 404);
            }
            $result = $this->saveLayout($actor, $id, $old['structure'], (int) $page['draft_revision_id'], t('Restaurada la revisión #{id}', ['id' => $revisionId]), $ip, $ua);
            if (!$result['unchanged']) {
                $this->audit->record((int) $actor['id'], 'page.restored', 'page', (string) $id,
                    ['from_revision_id' => $revisionId, 'revision_id' => $result['revision_id']], $ip, $ua);
            }
            return $result['revision_id'];
        });
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $page = $this->mustFind($id, true);
            $this->guardNotHome($id, 'eliminar');
            $published = $page['published_revision_id'] !== null ? $this->pages->revision($id, $page['published_revision_id']) : null;
            $this->pages->regroupBefore($id); // sus traducciones siguen enlazadas entre sí (M9)
            $this->pages->delete($id);
            $this->audit->record((int) $actor['id'], 'page.deleted', 'page', (string) $id, [
                'title' => $page['title'],
                'slug' => $page['slug'],
                'status' => $page['status'],
                'published_hash' => $published['structure_hash'] ?? null,
            ], $ip, $ua);
        });
    }

    /**
     * Página de inicio del sitio (null = la página de bienvenida por defecto).
     *
     * @param array<string, mixed> $actor
     */
    public function setHome(array $actor, ?int $pageId, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $pageId, $ip, $ua): void {
            if ($pageId !== null) {
                $page = $this->mustFind($pageId);
                if ($page['status'] !== 'published') {
                    throw new PageException([t('Solo una página publicada puede ser la página de inicio.')]);
                }
                if ($page['locale'] !== '') {
                    // La portada de cada idioma es la traducción de la página de inicio (ADR-0043).
                    throw new PageException([t('La página de inicio debe estar en el idioma principal; sus traducciones son la portada de cada idioma.')]);
                }
            }
            $before = $this->settings->homePageId();
            if ($before === $pageId) {
                return;
            }
            $this->settings->set(SiteSettings::HOME_PAGE, $pageId, (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', SiteSettings::HOME_PAGE, [
                'value' => [$before, $pageId],
            ], $ip, $ua);
        });
    }

    // ------------------------------------------------------------ Soporte

    /**
     * slugTaken() da el mensaje claro en el caso normal, pero entre la comprobación y la
     * escritura otra petición puede ocupar el mismo slug. La restricción UNIQUE de la BD
     * lo impide; aquí se traduce esa violación (clave única uq_pages_locale_slug) al
     * mismo error 422 en lugar de un 500. Cualquier otro error de BD se propaga.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function slugGuard(string $slug, callable $work): mixed
    {
        try {
            return $work();
        } catch (\PDOException $e) {
            if ($this->isSlugConflict($e)) {
                throw new PageException([t('Ya existe una página con el slug «{slug}».', ['slug' => $slug])]);
            }
            throw $e;
        }
    }

    /** La clave única se llama uq_pages_locale_slug en los dos motores (ADR-0038, ADR-0043). */
    private function isSlugConflict(\PDOException $e): bool
    {
        return $this->db->driver()->isUniqueViolation($e) && str_contains($e->getMessage(), 'uq_pages_locale_slug');
    }

    /** @param array<string, mixed> $actor */
    private function transition(array $actor, int $id, string $from, string $to, string $action, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $from, $to, $action, $ip, $ua): void {
            $page = $this->mustFind($id, true);
            if ($page['status'] !== $from) {
                throw new PageException([t('La página no está en el estado esperado ({estado}).', ['estado' => $from])]);
            }
            $this->pages->setStatus($id, $to);
            $this->audit->record((int) $actor['id'], $action, 'page', (string) $id, ['status' => [$from, $to]], $ip, $ua);
        });
    }

    /**
     * Validación estricta con comprobación de las partes referenciadas.
     *
     * @return array<string, mixed>
     */
    private function validate(mixed $structure): array
    {
        try {
            return $this->validator->page($structure, $this->parts->regionOf(...));
        } catch (LayoutException $e) {
            throw new PageException($e->errors(), $e->status());
        }
    }

    private function guardNotHome(int $id, string $verb): void
    {
        if ($this->settings->homePageId() === $id) {
            throw new PageException([$verb === 'despublicar' ? t('Es la página de inicio: elige otra antes de despublicarla.') : t('Es la página de inicio: elige otra antes de eliminarla.')], 403);
        }
    }

    /** @return array<string, mixed> */
    private function mustFind(int $id, bool $forUpdate = false): array
    {
        return $this->pages->findById($id, $forUpdate) ?? throw PageException::notFound();
    }

    private static function title(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', (string) $value), 'UTF-8')));
    }
}
