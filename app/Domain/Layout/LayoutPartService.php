<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;
use Kalyx\Domain\Media\MediaRepository;
use Kalyx\Domain\Page\PageException;

defined('KALYX_ENTRY') || exit;

/**
 * Casos de uso de las partes reutilizables (ADR-0014). Permiso de ruta: layout.manage.
 *
 * - Una parte en uso (en la versión publicada o en el borrador de alguna página) no se borra.
 * - La cabecera y el pie por defecto no se borran: primero hay que elegir otra por defecto.
 * - Guardado con bloqueo optimista por structure_hash.
 * - Los cambios de una parte afectan a la web al instante (las partes no tienen borrador).
 */
final class LayoutPartService
{
    public function __construct(
        private readonly Connection $db,
        private readonly LayoutPartRepository $parts,
        private readonly LayoutValidator $validator,
        private readonly AuditTrail $audit,
        // Índice de usos de medios (ADR-0027); sin ellos (tests del motor) no se indexa.
        private readonly ?MediaRepository $media = null,
        private readonly ?WidgetRegistry $widgets = null,
    ) {
    }

    /**
     * @param array<string, mixed> $actor
     * @param string $variant de LayoutTemplates::variants() (V4-b2); vacío = parte vacía
     */
    public function create(array $actor, string $name, string $region, string $ip, string $ua, string $variant = '', string $siteName = ''): int
    {
        $name = self::name($name);
        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = t('El nombre es obligatorio (máx. 100 caracteres).');
        }
        if (!in_array($region, LayoutPartRepository::REGIONS, true)) {
            $errors[] = t('Tipo de parte no válido.');
        }
        if ($errors !== []) {
            throw new PageException($errors);
        }
        if ($variant !== '' && !isset(LayoutTemplates::variants($region)[$variant])) {
            throw new PageException([t('Diseño de partida no válido.')]);
        }
        return $this->db->transaction(function () use ($actor, $name, $region, $ip, $ua, $variant, $siteName): int {
            $menuId = $this->db->scalar('SELECT MIN(id) FROM navigation_menus');
            $structure = $this->validator->part($variant === '' ? LayoutDefaults::emptyPart()
                : LayoutTemplates::part($region, $variant, $siteName !== '' ? $siteName : $name, $menuId === null ? null : (int) $menuId));
            $hash = LayoutValidator::hash($structure);
            // La primera cabecera o pie que se crea pasa a ser la de por defecto.
            $isDefault = $region !== 'sidebar' && $this->parts->find($region, 'default') === null;
            $id = $this->parts->create($name, $region, $structure, $hash, $isDefault, (int) $actor['id']);
            $this->audit->record((int) $actor['id'], 'layout_part.created', 'layout_part', (string) $id,
                ['name' => $name, 'region' => $region, 'is_default' => $isDefault] + ($variant !== '' ? ['variant' => $variant] : []), $ip, $ua);
            return $id;
        });
    }

    /**
     * @param array<string, mixed> $actor
     * @return array{structure_hash: string, unchanged: bool}
     * @throws PageException 409 si la parte cambió desde $baseHash; 422 con errores de ruta JSON
     */
    public function update(array $actor, int $id, string $name, mixed $structure, string $baseHash, string $ip, string $ua): array
    {
        $name = self::name($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new PageException([t('El nombre es obligatorio (máx. 100 caracteres).')]);
        }
        try {
            $normalized = $this->validator->part($structure);
        } catch (LayoutException $e) {
            throw new PageException($e->errors(), $e->status());
        }
        $hash = LayoutValidator::hash($normalized);

        return $this->db->transaction(function () use ($actor, $id, $name, $normalized, $hash, $baseHash, $ip, $ua): array {
            $part = $this->mustFind($id, true);
            if (!hash_equals((string) $part['structure_hash'], $baseHash)) {
                throw new PageException([t('La parte ha cambiado desde que la abriste (otra persona o pestaña guardó antes).')],
                    409, (string) $part['structure_hash']);
            }
            if ($part['name'] === $name && hash_equals((string) $part['structure_hash'], $hash)) {
                return ['structure_hash' => $hash, 'unchanged' => true];
            }
            $this->parts->update($id, $name, $normalized, $hash, (int) $actor['id']);
            if ($this->media !== null && $this->widgets !== null) {
                $this->media->indexPart($id, MediaRefs::collect($normalized, $this->widgets));
            }
            $diff = ['region' => $part['region'], 'structure_hash' => $hash];
            if ($part['name'] !== $name) {
                $diff['name'] = [$part['name'], $name];
            }
            $this->audit->record((int) $actor['id'], 'layout_part.updated', 'layout_part', (string) $id, $diff, $ip, $ua);
            return ['structure_hash' => $hash, 'unchanged' => false];
        });
    }

    /** @param array<string, mixed> $actor */
    public function makeDefault(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $part = $this->mustFind($id, true);
            if ($part['region'] === 'sidebar') {
                throw new PageException([t('Los sidebars no tienen versión por defecto: cada página decide si los lleva.')]);
            }
            if ($part['is_default'] === true) {
                return;
            }
            $locale = (string) ($part['locale'] ?? '');
            $previous = $this->parts->find($part['region'], self::defaultKey($locale));
            $this->parts->makeDefault($id, $part['region'], $locale);
            $this->audit->record((int) $actor['id'], 'layout_part.default_changed', 'layout_part', (string) $id,
                ['region' => $part['region'], 'part_id' => [$previous['id'] ?? null, $id]] + ($locale !== '' ? ['locale' => $locale] : []), $ip, $ua);
        });
    }

    /**
     * Deja de usar una parte por defecto en su idioma adicional (ADR-0043, M7): ese idioma vuelve a
     * heredar la del idioma principal y la parte se puede eliminar. La del idioma principal no se
     * puede quitar (el sitio siempre tiene una): se cambia eligiendo otra.
     *
     * @param array<string, mixed> $actor
     */
    public function unsetDefault(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $part = $this->mustFind($id, true);
            $locale = (string) ($part['locale'] ?? '');
            if ($part['is_default'] !== true) {
                return;
            }
            if ($locale === '') {
                throw new PageException([t('La del idioma principal no se puede quitar: elige otra como predeterminada.')], 403);
            }
            $this->parts->unsetDefault($id);
            $this->audit->record((int) $actor['id'], 'layout_part.default_changed', 'layout_part', (string) $id,
                ['region' => $part['region'], 'locale' => $locale, 'part_id' => [$id, null]], $ip, $ua);
        });
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $this->db->transaction(function () use ($actor, $id, $ip, $ua): void {
            $part = $this->mustFind($id, true);
            if ($part['is_default'] === true) {
                throw new PageException([$part['region'] === 'header' ? t('Es la cabecera por defecto: elige otra por defecto antes de eliminarla.') : t('Es el pie por defecto: elige otro por defecto antes de eliminarlo.')], 403);
            }
            $usage = $this->usage($part);
            if ($usage !== []) {
                $titles = implode(', ', array_map(static fn (array $p): string => '«' . $p['title'] . '»', array_slice($usage, 0, 5)));
                throw new PageException([t('{n, plural, one {La parte está en uso en 1 página: {lista}. Quítala de esa página antes de eliminarla.} other {La parte está en uso en {n} páginas: {lista}. Quítala de esas páginas antes de eliminarla.}}', ['n' => count($usage), 'lista' => $titles . (count($usage) > 5 ? '…' : '')])], 403);
            }
            $this->parts->delete($id);
            $this->audit->record((int) $actor['id'], 'layout_part.deleted', 'layout_part', (string) $id,
                ['name' => $part['name'], 'region' => $part['region'], 'structure_hash' => $part['structure_hash']], $ip, $ua);
        });
    }

    /**
     * «Crear versión en <idioma>» (ADR-0043, M7): copia la parte para traducirla. Si la original
     * es la de por defecto y ese idioma aún no tiene una, la copia pasa a ser su por defecto.
     * $locale ya validado contra la lista de idiomas del sitio (lo hace el controlador).
     *
     * @param array<string, mixed> $actor
     */
    public function copyForLocale(array $actor, int $id, string $locale, string $languageName, string $ip, string $ua): int
    {
        return $this->db->transaction(function () use ($actor, $id, $locale, $languageName, $ip, $ua): int {
            $part = $this->mustFind($id, true);
            if ((string) ($part['locale'] ?? '') === $locale) {
                throw new PageException([t('La parte ya está en ese idioma.')]);
            }
            $isDefault = $part['is_default'] === true && $this->parts->find($part['region'], self::defaultKey($locale)) === null;
            $name = mb_substr($part['name'] . ' (' . $languageName . ')', 0, 100);
            $structure = $this->validator->part($part['structure']);
            $newId = $this->parts->create($name, (string) $part['region'], $structure, LayoutValidator::hash($structure), $isDefault, (int) $actor['id'], $locale);
            if ($this->media !== null && $this->widgets !== null) {
                $this->media->indexPart($newId, MediaRefs::collect($structure, $this->widgets));
            }
            $this->audit->record((int) $actor['id'], 'layout_part.created', 'layout_part', (string) $newId,
                ['name' => $name, 'region' => $part['region'], 'is_default' => $isDefault, 'locale' => $locale, 'from' => $id], $ip, $ua);
            return $newId;
        });
    }

    /** Clave de PartProvider::find() para la parte por defecto de un idioma. */
    public static function defaultKey(string $locale): string
    {
        return $locale === '' ? 'default' : 'default:' . $locale;
    }

    /**
     * @param array<string, mixed> $part
     * @return list<array{id: int, title: string, slug: string}>
     */
    public function usage(array $part): array
    {
        return $this->parts->usage((int) $part['id'], (string) $part['region'], $part['is_default'] === true);
    }

    /** @return array<string, mixed> */
    private function mustFind(int $id, bool $forUpdate = false): array
    {
        if ($forUpdate) {
            $this->db->scalar('SELECT id FROM layout_parts WHERE id = ? FOR UPDATE', [$id]);
        }
        return $this->parts->findById($id) ?? throw new PageException([t('La parte no existe.')], 404);
    }

    private static function name(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_scrub(str_replace("\0", '', $name), 'UTF-8')));
    }
}
