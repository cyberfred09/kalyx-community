<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Page\PageRepository;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Ajustes del lado público de cada módulo (v5, V5-b, B4) en `{módulo}.config`:
 *   - archive_page: página del sitio que sustituye a la primera página del archivo (como la portada
 *     de la tienda), para maquetar alrededor del listado con el widget «Entradas y noticias»;
 *   - per_page: publicaciones por página del archivo;
 *   - layout: diseño del archivo automático (lista o rejilla).
 * Y el orden de las fijadas (pantalla «Orden»).
 */
final class PostSettings
{
    public const PER_PAGE = [6, 9, 10, 12, 18, 24];
    public const LAYOUTS = ['list', 'grid'];
    private const DEFAULTS = ['archive_page' => 0, 'per_page' => 10, 'layout' => 'grid'];

    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly PageRepository $pages,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @return array{archive_page: int, per_page: int, layout: string} */
    public function get(string $kind): array
    {
        $saved = $this->settings->get(self::key($kind));
        $saved = is_array($saved) ? $saved : [];
        return [
            'archive_page' => is_int($saved['archive_page'] ?? null) && $saved['archive_page'] > 0 ? $saved['archive_page'] : 0,
            'per_page' => in_array($saved['per_page'] ?? null, self::PER_PAGE, true) ? $saved['per_page'] : self::DEFAULTS['per_page'],
            'layout' => in_array($saved['layout'] ?? null, self::LAYOUTS, true) ? $saved['layout'] : self::DEFAULTS['layout'],
        ];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input archive_page, per_page, layout
     * @throws PostException
     */
    public function save(array $actor, string $kind, array $input, string $ip, string $ua): void
    {
        if (!PostKind::valid($kind)) {
            throw new PostException([t('Tipo de publicación no válido.')]);
        }
        $page = (int) ($input['archive_page'] ?? 0);
        $perPage = (int) ($input['per_page'] ?? 0);
        $layout = (string) ($input['layout'] ?? '');
        $errors = [];
        if ($page > 0 && $this->pages->findById($page) === null) {
            $errors[] = t('Esa página no existe.');
        }
        if (!in_array($perPage, self::PER_PAGE, true)) {
            $errors[] = t('Número por página no válido.');
        }
        if (!in_array($layout, self::LAYOUTS, true)) {
            $errors[] = t('Diseño no válido.');
        }
        if ($errors !== []) {
            throw new PostException($errors);
        }
        $value = ['archive_page' => max(0, $page), 'per_page' => $perPage, 'layout' => $layout];
        $before = $this->get($kind);
        if ($value === $before) {
            return;
        }
        $this->db->transaction(function () use ($actor, $kind, $value, $before, $ip, $ua): void {
            $this->settings->set(self::key($kind), $value, (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', self::key($kind), ['before' => $before, 'after' => $value], $ip, $ua);
        });
    }

    /**
     * Posiciones fijas de las publicadas de un módulo e idioma (pantalla «Orden»): id => posición
     * (1–50) o null para soltarla. Solo cambia las que vienen.
     *
     * @param array<string, mixed> $actor
     * @param array<int|string, mixed> $pins
     * @return int cuántas cambiaron
     * @throws PostException
     */
    public function savePins(array $actor, string $kind, string $locale, array $pins, string $ip, string $ua): int
    {
        if (!PostKind::valid($kind)) {
            throw new PostException([t('Tipo de publicación no válido.')]);
        }
        $clean = [];
        foreach ($pins as $id => $pos) {
            $pos = trim((string) $pos);
            if (!ctype_digit((string) $id) || ($pos !== '' && (!ctype_digit($pos) || (int) $pos < 1 || (int) $pos > PostService::MAX_PIN))) {
                throw new PostException([t('La posición fija va de 1 a {n}.', ['n' => PostService::MAX_PIN])]);
            }
            $clean[(int) $id] = $pos === '' ? null : (int) $pos;
        }
        if (count($clean) > 200) {
            throw new PostException([t('Demasiadas publicaciones a la vez.')]);
        }
        return $this->db->transaction(function () use ($actor, $kind, $locale, $clean, $ip, $ua): int {
            $changes = [];
            foreach ($clean as $id => $pos) {
                $row = $this->db->selectOne("SELECT pin_position FROM posts WHERE id = ? AND kind = ? AND locale = ? AND status = 'published' AND deleted_at IS NULL", [$id, $kind, $locale]);
                if ($row === null) {
                    throw new PostException([t('No existe.')], 404);
                }
                $old = $row['pin_position'] === null ? null : (int) $row['pin_position'];
                if ($old === $pos) {
                    continue;
                }
                // Al soltarla también se olvida su «fija hasta»; al cambiar de puesto, se conserva.
                $this->db->execute('UPDATE posts SET pin_position = ?' . ($pos === null ? ', pinned_until = NULL' : '') . ' WHERE id = ?', [$pos, $id]);
                $changes[$id] = [$old, $pos];
            }
            if ($changes !== []) {
                $this->audit->record((int) $actor['id'], 'post.order_changed', 'post', PostKind::module($kind), ['locale' => $locale, 'pins' => $changes], $ip, $ua);
            }
            return count($changes);
        });
    }

    /** Páginas del idioma principal para elegir el archivo. @return list<array{id: int, title: string, slug: string, published: bool}> */
    public function pageOptions(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug'], 'published' => $r['status'] === 'published'],
            $this->db->select("SELECT id, title, slug, status FROM pages WHERE locale = '' ORDER BY title, id LIMIT 500"));
    }

    /**
     * Publicadas de un módulo e idioma para la pantalla «Orden»: las fijadas (por posición) y las
     * últimas sin fijar. Incluye las programadas, marcadas.
     *
     * @return array{pinned: list<array<string, mixed>>, recent: list<array<string, mixed>>}
     */
    public function orderList(string $kind, string $locale, int $recent = 30): array
    {
        $now = PostService::unix($this->db->timestamp());
        $map = static fn (array $r): array => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'slug' => (string) $r['slug'], 'published_at' => $r['published_at'],
            'pin_position' => $r['pin_position'] === null ? null : (int) $r['pin_position'], 'pinned_until' => $r['pinned_until'],
            'expired' => $r['pinned_until'] !== null && PostService::unix($r['pinned_until']) <= $now,
            'scheduled' => PostService::unix($r['published_at']) > $now,
            'featured' => in_array($r['featured'], [true, 1, '1', 't'], true),
        ];
        $base = "SELECT id, title, slug, published_at, pin_position, pinned_until, featured FROM posts WHERE kind = ? AND locale = ? AND status = 'published' AND deleted_at IS NULL";
        return [
            'pinned' => array_map($map, $this->db->select($base . ' AND pin_position IS NOT NULL ORDER BY pin_position, published_at DESC, id DESC', [$kind, $locale])),
            'recent' => array_map($map, $this->db->select($base . ' AND pin_position IS NULL ORDER BY published_at DESC, id DESC LIMIT ?', [$kind, $locale, $recent])),
        ];
    }

    public static function key(string $kind): string
    {
        return PostKind::module($kind) . '.config';
    }
}
