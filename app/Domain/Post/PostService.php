<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

use DateTimeImmutable;
use DateTimeZone;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutException;
use Kalyx\Domain\Layout\LayoutValidator;
use Kalyx\Domain\Layout\MediaRefs;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Page\Slug;
use Kalyx\Domain\Site\SiteLanguages;

defined('KALYX_ENTRY') || exit;

/**
 * Casos de uso de las entradas y noticias (v5, V5-a; docs/diseno/v5-entradas-noticias-community.md).
 *
 * - Como las páginas: editar el cuerpo crea una revisión del borrador (bloqueo optimista) y solo
 *   publish() cambia lo que ven los visitantes.
 * - Lo que ve el público (datos de una publicada, fecha, posición fija y destacada) exige el permiso
 *   «publish» del módulo; los borradores, «edit».
 * - Publicada con fecha futura = programada: no se ve hasta esa fecha (lo filtran las consultas
 *   públicas; no hace falta ninguna tarea).
 * - Borrar = a la papelera; pasados TRASH_DAYS días se borra sola (purgeTrash, tarea del módulo).
 * - Todo se audita en la misma transacción.
 */
final class PostService
{
    /** Dirección del RSS del módulo (/blog/feed): ninguna publicación puede usarla (V5-c). */
    public const FEED_SLUG = 'feed';

    public const KEEP_REVISIONS = 50;
    public const TRASH_DAYS = 30;
    public const EXCERPT_MAX = 500;
    public const MAX_PIN = 50;
    public const MAX_TAGS = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly PostRepository $posts,
        private readonly PostTaxonomy $taxonomy,
        private readonly LayoutValidator $validator,
        private readonly AuditTrail $audit,
        private readonly Rbac $rbac,
        private readonly ?WidgetRegistry $widgets = null,
        private readonly ?SiteLanguages $languages = null,
    ) {
    }

    /** Cuerpo de partida de una entrada nueva (plantilla «Artículo»). @return array<string, mixed> */
    public static function articleTemplate(): array
    {
        return ['version' => LayoutValidator::VERSION, 'spaces' => [
            LayoutDefaults::space([
                LayoutDefaults::widget('text', ['html' => '<p>' . htmlspecialchars(t('Escribe aquí el contenido.'), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>']),
            ], ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => 1, 'unit' => 'rem']]),
        ]];
    }

    /**
     * Crea un borrador.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input title, slug (opcional), locale
     */
    public function create(array $actor, string $kind, array $input, string $ip, string $ua): int
    {
        self::guardKind($kind);
        $title = self::text($input['title'] ?? '');
        $slug = trim((string) ($input['slug'] ?? '')) === '' ? Slug::fromTitle($title) : trim((string) $input['slug']);
        $locale = (string) ($input['locale'] ?? '');
        $errors = [];
        if (!$this->isSiteLocale($locale)) {
            $errors[] = t('Idioma no disponible.');
        }
        if ($title === '' || mb_strlen($title) > 255) {
            $errors[] = t('El título es obligatorio (máx. 255 caracteres).');
        }
        if (($problem = Slug::problem($slug)) !== null) {
            $errors[] = $problem;
        } elseif ($slug === self::FEED_SLUG) {
            $errors[] = t('La dirección «{slug}» está reservada para el RSS.', ['slug' => $slug]);
        }
        if ($errors !== []) {
            throw new PostException($errors);
        }
        return $this->slugGuard($slug, fn (): int => $this->db->transaction(function () use ($actor, $kind, $title, $slug, $locale, $ip, $ua): int {
            if ($this->posts->slugTaken($kind, $slug, $locale)) {
                throw new PostException([t('Ya hay otra con la dirección «{slug}».', ['slug' => $slug])]);
            }
            $body = $this->validate(self::articleTemplate());
            $id = $this->posts->create(['kind' => $kind, 'locale' => $locale, 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'author_id' => (int) $actor['id']]);
            $revision = $this->addRevision($id, $body, (int) $actor['id'], t('Creación'));
            $this->posts->update($id, ['draft_revision_id' => $revision]);
            $this->audit->record((int) $actor['id'], 'post.created', 'post', (string) $id,
                ['kind' => $kind, 'title' => $title, 'slug' => $slug] + ($locale !== '' ? ['locale' => $locale] : []), $ip, $ua);
            return $id;
        }));
    }

    /**
     * Datos de la ficha: título, dirección, resumen, portada, SEO, categorías y etiquetas; con el
     * permiso de publicar, además fecha, posición fija y destacada.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input
     */
    public function updateMeta(array $actor, int $id, array $input, string $ip, string $ua): void
    {
        $post = $this->mustFind($id);
        $kind = (string) $post['kind'];
        $canPublish = $this->rbac->can((int) $actor['id'], PostKind::permission($kind, 'publish'));
        $title = self::text($input['title'] ?? '');
        $slug = trim((string) ($input['slug'] ?? ''));
        $excerpt = self::text($input['excerpt'] ?? '');
        $cover = (int) ($input['cover_media_id'] ?? 0);
        $seo = array_filter([
            'title' => self::text($input['seo_title'] ?? ''),
            'description' => self::text($input['seo_description'] ?? ''),
            'noindex' => filter_var($input['noindex'] ?? false, FILTER_VALIDATE_BOOL),
        ], static fn (mixed $v): bool => $v !== '' && $v !== false);
        $categories = array_values(array_unique(array_filter(array_map('intval', (array) ($input['categories'] ?? [])), static fn (int $v): bool => $v > 0)));
        $tags = self::tagNames((string) ($input['tags'] ?? ''));

        $errors = [];
        if ($title === '' || mb_strlen($title) > 255) {
            $errors[] = t('El título es obligatorio (máx. 255 caracteres).');
        }
        if (($problem = Slug::problem($slug)) !== null) {
            $errors[] = $problem;
        } elseif ($slug === self::FEED_SLUG) {
            $errors[] = t('La dirección «{slug}» está reservada para el RSS.', ['slug' => $slug]);
        }
        if (mb_strlen($excerpt) > self::EXCERPT_MAX) {
            $errors[] = t('El resumen admite como máximo {n} caracteres.', ['n' => self::EXCERPT_MAX]);
        }
        if (mb_strlen($seo['title'] ?? '') > 120) {
            $errors[] = t('El título SEO admite como máximo 120 caracteres.');
        }
        if (mb_strlen($seo['description'] ?? '') > 300) {
            $errors[] = t('La descripción SEO admite como máximo 300 caracteres.');
        }
        if (count($tags) > self::MAX_TAGS) {
            $errors[] = t('Como máximo {n} etiquetas.', ['n' => self::MAX_TAGS]);
        }
        foreach ($tags as $tag) {
            if (mb_strlen($tag) > 60 || Slug::fromTitle($tag) === '') {
                $errors[] = t('Etiqueta no válida: «{etiqueta}».', ['etiqueta' => mb_substr($tag, 0, 80)]);
            }
        }
        $public = [];
        if ($canPublish) {
            $public = $this->publicFields($input, $errors);
        }
        if ($errors !== []) {
            throw new PostException($errors);
        }

        $this->slugGuard($slug, fn () => $this->db->transaction(function () use ($actor, $id, $kind, $canPublish, $title, $slug, $excerpt, $cover, $seo, $categories, $tags, $public, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['status'] === 'published' && !$canPublish) {
                throw new PostException([t('Está publicada: para cambiar sus datos hace falta el permiso de publicar.')], 403);
            }
            if ($slug !== $post['slug'] && $this->posts->slugTaken($kind, $slug, (string) $post['locale'], $id)) {
                throw new PostException([t('Ya hay otra con la dirección «{slug}».', ['slug' => $slug])]);
            }
            if ($cover > 0 && $this->db->scalar("SELECT 1 FROM media WHERE id = ? AND kind IN ('image', 'gif')", [$cover]) === null) {
                throw new PostException([t('La imagen de portada no existe en la biblioteca.')]);
            }
            $fields = ['title' => $title, 'slug' => $slug, 'excerpt' => $excerpt === '' ? null : $excerpt, 'cover_media_id' => $cover > 0 ? $cover : null,
                'meta_seo' => $seo === [] ? null : json_encode($seo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)] + $public;
            $diff = [];
            foreach ($fields as $field => $value) {
                $before = $field === 'meta_seo' ? $post['meta_seo'] : $post[$field];
                $after = $field === 'meta_seo' ? $seo : ($field === 'featured' ? (bool) $value : $value);
                if ($field === 'excerpt') {
                    $after = (string) $value;
                }
                if (in_array($field, ['published_at', 'pinned_until', 'featured_until'], true)) {
                    $before = self::unix($before);
                    $after = self::unix($value);
                }
                if ($before != $after) {
                    $diff[$field] = [$before, $after];
                }
            }
            $catDiff = $this->taxonomy->setCategories($id, $kind, (string) $post['locale'], $categories);
            $tagDiff = $this->taxonomy->setTags($id, $kind, (string) $post['locale'], $tags);
            if ($catDiff !== null) {
                $diff['categories'] = $catDiff;
            }
            if ($tagDiff !== null) {
                $diff['tags'] = $tagDiff;
            }
            if ($diff === []) {
                return;
            }
            if ($canPublish && array_key_exists('featured', $fields)) {
                $fields['featured'] = (bool) $fields['featured'];
            }
            $this->posts->update($id, $fields);
            $this->audit->record((int) $actor['id'], 'post.updated', 'post', (string) $id, $diff, $ip, $ua);
        }));
    }

    /**
     * Fecha de publicación, posición fija y destacada (solo con el permiso de publicar).
     *
     * @param array<string, mixed> $input
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private function publicFields(array $input, array &$errors): array
    {
        $out = [];
        $date = self::parseLocal((string) ($input['published_at'] ?? ''), $errors, t('Fecha de publicación'));
        if ($date !== false) {
            $out['published_at'] = $date;
        }
        $pin = trim((string) ($input['pin_position'] ?? ''));
        if ($pin !== '' && (!ctype_digit($pin) || (int) $pin < 1 || (int) $pin > self::MAX_PIN)) {
            $errors[] = t('La posición fija va de 1 a {n}.', ['n' => self::MAX_PIN]);
        }
        $out['pin_position'] = $pin === '' ? null : (int) $pin;
        $pinnedUntil = self::parseLocal((string) ($input['pinned_until'] ?? ''), $errors, t('Fija hasta'));
        $out['pinned_until'] = $out['pin_position'] === null || $pinnedUntil === false ? null : $pinnedUntil;
        $out['featured'] = filter_var($input['featured'] ?? false, FILTER_VALIDATE_BOOL);
        $featuredUntil = self::parseLocal((string) ($input['featured_until'] ?? ''), $errors, t('Destacada hasta'));
        $out['featured_until'] = !$out['featured'] || $featuredUntil === false ? null : $featuredUntil;
        return $out;
    }

    /**
     * Borrador actual para el editor.
     *
     * @return array{revision_id: int, structure: array<string, mixed>}
     */
    public function draft(int $id): array
    {
        $post = $this->mustFind($id);
        $revision = $post['draft_revision_id'] !== null ? $this->posts->revision($id, $post['draft_revision_id']) : null;
        if ($revision === null) {
            throw new PostException([t('No tiene borrador.')], 404);
        }
        return ['revision_id' => (int) $revision['id'], 'structure' => $this->validator->tidy($revision['structure'], true)];
    }

    /**
     * Guarda el cuerpo como nueva revisión del borrador.
     *
     * @param array<string, mixed> $actor
     * @return array{revision_id: int, unchanged: bool}
     * @throws PostException 409 si el borrador ya no es $baseRevision; 422 con errores de ruta JSON
     */
    public function saveBody(array $actor, int $id, mixed $structure, int $baseRevision, ?string $note, string $ip, string $ua): array
    {
        $normalized = $this->validate($structure);
        $note = $note === null ? null : mb_substr(self::text($note), 0, 255);
        $hash = LayoutValidator::hash($normalized);
        return $this->db->transaction(function () use ($actor, $id, $normalized, $hash, $baseRevision, $note, $ip, $ua): array {
            $post = $this->mustFind($id, true);
            if ($post['deleted_at'] !== null) {
                throw new PostException([t('Está en la papelera: restáurala antes de editarla.')], 409);
            }
            if ($post['draft_revision_id'] !== $baseRevision) {
                throw new PostException([t('Ha cambiado desde que la abriste (otra persona o pestaña guardó antes).')], 409, $post['draft_revision_id']);
            }
            $current = $this->posts->revision($id, $baseRevision);
            if ($current !== null && hash_equals((string) $current['structure_hash'], $hash)) {
                return ['revision_id' => $baseRevision, 'unchanged' => true];
            }
            $revision = $this->addRevision($id, $normalized, (int) $actor['id'], $note !== '' ? $note : null);
            $this->posts->update($id, ['draft_revision_id' => $revision]);
            $this->posts->purgeRevisions($id, self::KEEP_REVISIONS);
            $this->audit->record((int) $actor['id'], 'post.body_saved', 'post', (string) $id, ['revision_id' => $revision, 'structure_hash' => $hash], $ip, $ua);
            return ['revision_id' => $revision, 'unchanged' => false];
        });
    }

    /**
     * Publica el borrador. Sin fecha (o con una pasada), queda la que tenía o ahora; con una futura,
     * queda programada.
     *
     * @param array<string, mixed> $actor
     */
    public function publish(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['deleted_at'] !== null) {
                throw new PostException([t('Está en la papelera: restáurala antes de publicarla.')]);
            }
            $draft = $post['draft_revision_id'] !== null ? $this->posts->revision($id, $post['draft_revision_id']) : null;
            if ($draft === null) {
                throw new PostException([t('No tiene borrador que publicar.')]);
            }
            $this->validate($draft['structure']);
            if ($post['status'] === 'published' && $post['published_revision_id'] === (int) $draft['id']) {
                return;
            }
            $at = $post['published_at'] !== null ? (string) $this->db->timestamp(new DateTimeImmutable('@' . (int) self::unix($post['published_at']))) : $this->now();
            $this->posts->publish($id, (int) $draft['id'], $at);
            $this->audit->record((int) $actor['id'], 'post.published', 'post', (string) $id,
                ['revision_id' => (int) $draft['id'], 'slug' => $post['slug'], 'published_at' => self::unix($at)], $ip, $ua);
        });
    }

    /** @param array<string, mixed> $actor */
    public function unpublish(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['status'] !== 'published') {
                return;
            }
            $this->posts->update($id, ['status' => 'draft', 'published_revision_id' => null, 'body' => null]);
            $this->audit->record((int) $actor['id'], 'post.unpublished', 'post', (string) $id, ['revision_id' => $post['published_revision_id']], $ip, $ua);
        });
    }

    /** Borrador → en revisión (lo pide quien edita sin permiso de publicar). */
    public function requestReview(array $actor, int $id, string $ip, string $ua): void
    {
        $this->transition($actor, $id, 'draft', 'review', 'post.review_requested', $ip, $ua);
    }

    /** En revisión → borrador. */
    public function withdrawReview(array $actor, int $id, string $ip, string $ua): void
    {
        $this->transition($actor, $id, 'review', 'draft', 'post.review_withdrawn', $ip, $ua);
    }

    /**
     * Restaura una revisión antigua creando otra con su contenido.
     *
     * @param array<string, mixed> $actor
     */
    public function restoreRevision(array $actor, int $id, int $revisionId, string $ip, string $ua): int
    {
        return $this->db->transaction(function () use ($actor, $id, $revisionId, $ip, $ua): int {
            $post = $this->mustFind($id, true);
            $old = $this->posts->revision($id, $revisionId);
            if ($old === null) {
                throw new PostException([t('La revisión no existe.')], 404);
            }
            $result = $this->saveBody($actor, $id, $old['structure'], (int) $post['draft_revision_id'], t('Restaurada la revisión #{id}', ['id' => $revisionId]), $ip, $ua);
            if (!$result['unchanged']) {
                $this->audit->record((int) $actor['id'], 'post.restored', 'post', (string) $id, ['from_revision_id' => $revisionId, 'revision_id' => $result['revision_id']], $ip, $ua);
            }
            return $result['revision_id'];
        });
    }

    /**
     * Traducción a otro idioma: borrador con el cuerpo y los datos copiados (textos aún en el
     * idioma de origen), en el mismo grupo. Las categorías y etiquetas son de cada idioma: no se copian.
     *
     * @param array<string, mixed> $actor
     */
    public function translate(array $actor, int $id, string $locale, string $ip, string $ua): int
    {
        if (!$this->isSiteLocale($locale)) {
            throw new PostException([t('Idioma no disponible.')]);
        }
        return $this->db->transaction(function () use ($actor, $id, $locale, $ip, $ua): int {
            $post = $this->mustFind($id);
            $group = $post['translation_of'] ?? $post['id'];
            $this->mustFind($group, true); // serializa las traducciones del mismo grupo
            if (isset($this->posts->translations($group)[$locale])) {
                throw new PostException([t('Ya tiene versión en ese idioma.')], 409);
            }
            $body = $this->validate($this->draft($id)['structure']);
            $slug = (string) $post['slug'];
            for ($i = 2; $this->posts->slugTaken((string) $post['kind'], $slug, $locale); $i++) {
                $slug = mb_substr((string) $post['slug'], 0, Slug::MAX - 4) . '-' . $i;
            }
            $newId = $this->posts->create(['kind' => $post['kind'], 'locale' => $locale, 'translation_of' => $group, 'title' => $post['title'], 'slug' => $slug,
                'excerpt' => $post['excerpt'] === '' ? null : $post['excerpt'], 'cover_media_id' => $post['cover_media_id'], 'status' => 'draft', 'author_id' => (int) $actor['id'],
                'meta_seo' => $post['meta_seo'] === [] ? null : json_encode($post['meta_seo'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $revision = $this->addRevision($newId, $body, (int) $actor['id'], /* @t */ 'Traducción creada');
            $this->posts->update($newId, ['draft_revision_id' => $revision]);
            $this->audit->record((int) $actor['id'], 'post.translation_created', 'post', (string) $newId, ['from' => $id, 'locale' => $locale, 'slug' => $slug], $ip, $ua);
            return $newId;
        });
    }

    /**
     * A la papelera: deja de verse y se borra sola a los TRASH_DAYS días.
     *
     * @param array<string, mixed> $actor
     */
    public function trash(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['deleted_at'] !== null) {
                return;
            }
            if ($post['status'] === 'published' && !$this->rbac->can((int) $actor['id'], PostKind::permission((string) $post['kind'], 'publish'))) {
                throw new PostException([t('Está publicada: para quitarla hace falta el permiso de publicar.')], 403);
            }
            $this->posts->update($id, ['deleted_at' => $this->now()]);
            $this->audit->record((int) $actor['id'], 'post.trashed', 'post', (string) $id, ['title' => $post['title'], 'status' => $post['status']], $ip, $ua);
        });
    }

    /** @param array<string, mixed> $actor */
    public function restore(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['deleted_at'] === null) {
                return;
            }
            $this->posts->update($id, ['deleted_at' => null]);
            $this->audit->record((int) $actor['id'], 'post.untrashed', 'post', (string) $id, ['title' => $post['title']], $ip, $ua);
        });
    }

    /**
     * Borra del todo una de la papelera (o, con $actor null, la tarea del módulo).
     *
     * @param array<string, mixed>|null $actor
     */
    public function destroy(?array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['deleted_at'] === null) {
                throw new PostException([t('Solo se borra del todo lo que está en la papelera.')]);
            }
            $this->taxonomy->setTags($id, (string) $post['kind'], (string) $post['locale'], []); // borra las etiquetas que se quedan sin uso
            $this->posts->regroupBefore($id);
            $this->posts->delete($id);
            $this->audit->record($actor === null ? null : (int) $actor['id'], 'post.deleted', 'post', (string) $id,
                ['kind' => $post['kind'], 'title' => $post['title'], 'slug' => $post['slug']], $ip, $ua);
        });
    }

    /** Tarea del módulo: borra lo que lleva más de TRASH_DAYS días en la papelera. @return int borradas */
    public function purgeTrash(string $kind, ?DateTimeImmutable $now = null): int
    {
        self::guardKind($kind);
        $cut = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . self::TRASH_DAYS . ' days');
        $n = 0;
        foreach ($this->posts->trashedBefore($kind, $this->db->timestamp($cut)) as $id) {
            $this->destroy(null, $id, '127.0.0.1', 'KALYX scheduler');
            $n++;
        }
        return $n;
    }

    // ------------------------------------------------------------ Soporte

    /** @param array<string, mixed> $structure */
    private function addRevision(int $id, array $structure, int $authorId, ?string $note): int
    {
        $revision = $this->posts->addRevision($id, $structure, LayoutValidator::hash($structure), $authorId, $note);
        if ($this->widgets !== null) {
            $this->posts->indexMedia($revision, MediaRefs::collect($structure, $this->widgets));
        }
        return $revision;
    }

    /** @param array<string, mixed> $actor */
    private function transition(array $actor, int $id, string $from, string $to, string $action, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $from, $to, $action, $ip, $ua): void {
            $post = $this->mustFind($id, true);
            if ($post['status'] !== $from) {
                throw new PostException([t('No está en el estado esperado ({estado}).', ['estado' => $from])]);
            }
            $this->posts->update($id, ['status' => $to]);
            $this->audit->record((int) $actor['id'], $action, 'post', (string) $id, ['status' => [$from, $to]], $ip, $ua);
        });
    }

    /** @return array<string, mixed> */
    private function validate(mixed $structure): array
    {
        try {
            return $this->validator->part($structure);
        } catch (LayoutException $e) {
            throw new PostException($e->errors(), $e->status());
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function slugGuard(string $slug, callable $work): mixed
    {
        try {
            return $work();
        } catch (\PDOException $e) {
            if ($this->db->driver()->isUniqueViolation($e) && str_contains($e->getMessage(), 'uq_posts_kind_locale_slug')) {
                throw new PostException([t('Ya hay otra con la dirección «{slug}».', ['slug' => $slug])]);
            }
            throw $e;
        }
    }

    private function isSiteLocale(string $locale): bool
    {
        return $locale === '' || ($this->languages !== null && in_array($locale, $this->languages->additional(), true));
    }

    /** @return array<string, mixed> */
    private function mustFind(int $id, bool $forUpdate = false): array
    {
        return $this->posts->find($id, $forUpdate) ?? throw PostException::notFound();
    }

    /** «Ahora» en segundos enteros (MySQL redondea las fracciones: ver CLAUDE.md, trampas). */
    private function now(): string
    {
        return $this->db->timestamp(new DateTimeImmutable('@' . time()));
    }

    private static function guardKind(string $kind): void
    {
        if (!PostKind::valid($kind)) {
            throw new PostException([t('Tipo de publicación no válido.')]);
        }
    }

    /**
     * Fecha y hora local del formulario (Y-m-d\TH:i, zona del sitio) → UTC para la BD. '' = sin fecha
     * (null); false = no válida (con el error añadido).
     *
     * @param list<string> $errors
     */
    private function parseLocal(string $value, array &$errors, string $label): string|null|false
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $zone = new DateTimeZone(date_default_timezone_get());
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $zone) ?: DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, $zone);
        if ($d === false || $d->format('Y') < 1970 || $d->format('Y') > 2200) {
            $errors[] = t('{campo}: fecha no válida.', ['campo' => $label]);
            return false;
        }
        return $this->db->timestamp($d->setTimezone(new DateTimeZone('UTC')));
    }

    /** Segundos Unix de una fecha de la BD (UTC si no lleva zona), o null. */
    public static function unix(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = (string) $value;
        $t = strtotime($v . (preg_match('/(Z|[+-]\d\d(:?\d\d)?)$/', $v) === 1 ? '' : ' UTC'));
        return $t === false ? null : $t;
    }

    /** @return list<string> etiquetas escritas separadas por comas, sin repetir */
    private static function tagNames(string $raw): array
    {
        $out = [];
        foreach (explode(',', $raw) as $name) {
            $name = self::text($name);
            if ($name !== '' && !isset($out[mb_strtolower($name)])) {
                $out[mb_strtolower($name)] = $name;
            }
        }
        return array_values($out);
    }

    private static function text(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', (string) $value), 'UTF-8')));
    }
}
