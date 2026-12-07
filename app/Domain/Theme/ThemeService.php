<?php
declare(strict_types=1);

namespace Kalyx\Domain\Theme;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Page\PageException;
use Kalyx\Domain\Site\SiteSettings;
use Kalyx\Domain\Site\TypographyService;

defined('KALYX_ENTRY') || exit;

/**
 * Tema activo del sitio y temas personalizados (v4, V4-b; diseño B2).
 *
 * - El activo se guarda en site_settings ('site.theme'): la clave de un tema incluido o
 *   'custom:{id}'. Sin ajuste, no se pinta nada y el sitio se ve como siempre (site.css).
 * - Elegir o guardar un tema pone sus fuentes en la tipografía del sitio (TypographyService):
 *   así el renderizador descarga solo las que se usan, como hasta ahora.
 * - Cambiar de tema no toca páginas ni partes: solo las variables CSS.
 * Todo queda auditado.
 */
final class ThemeService
{
    public const SETTING = 'site.theme';
    public const EXPORT_FORMAT = 'kalyx-theme';
    private const MAX_CUSTOM = 30;

    /** @var array{key: string, name: string, base: string, custom: int|null, tokens: array<string, mixed>}|null */
    private ?array $active = null;

    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly TypographyService $typography,
        private readonly AuditTrail $audit,
    ) {
    }

    /** ¿Hay un tema elegido? Sin él, el sitio usa site.css tal cual. */
    public function chosen(): bool
    {
        return is_string($this->settings->get(self::SETTING));
    }

    /** @return array{key: string, name: string, base: string, custom: int|null, tokens: array<string, mixed>} */
    public function active(): array
    {
        if ($this->active !== null) {
            return $this->active;
        }
        $key = $this->settings->get(self::SETTING);
        $key = is_string($key) ? $key : ThemeCatalog::DEFAULT;
        if (preg_match('/^custom:(\d{1,18})$/D', $key, $m)) {
            $row = $this->custom((int) $m[1]);
            if ($row !== null) {
                return $this->active = ['key' => $key, 'name' => $row['name'], 'base' => $row['base'], 'custom' => (int) $row['id'], 'tokens' => $row['tokens']];
            }
            $key = ThemeCatalog::DEFAULT; // borrado a mano en la BD: el clásico
        }
        $t = ThemeCatalog::get($key);
        return $this->active = ['key' => $t['key'], 'name' => $t['name'], 'base' => $t['key'], 'custom' => null, 'tokens' => $t['tokens']];
    }

    /** CSS del tema activo para el <style nonce> del sitio ('' sin tema elegido). */
    /** Cookie del modo que elige el visitante con el widget «Claro / oscuro» (V4-b2). */
    public const SCHEME_COOKIE = 'kalyx_scheme';

    /** El tema activo tiene modo oscuro (sin tema elegido, no). */
    public function hasDark(): bool
    {
        return $this->chosen() && ($this->active()['tokens']['dark']['enabled'] ?? false) === true;
    }

    /** Modo fijado por el visitante ('light' o 'dark'), o null si sigue al sistema o el tema no tiene oscuro. */
    public function scheme(?string $cookie): ?string
    {
        return $this->hasDark() && in_array($cookie, ['light', 'dark'], true) ? $cookie : null;
    }

    public function css(): string
    {
        return $this->chosen() ? ThemeCss::css($this->active()['tokens']) : '';
    }

    /** @return list<array{id: int, name: string, base: string, tokens: array<string, mixed>, updated_at: string}> */
    public function customs(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT id, name, base, tokens, updated_at FROM site_themes ORDER BY name, id') as $row) {
            $tokens = self::decode((string) $row['tokens']);
            if ($tokens !== null) {
                $out[] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'base' => (string) $row['base'], 'tokens' => $tokens, 'updated_at' => (string) $row['updated_at']];
            }
        }
        return $out;
    }

    /** @return array{id: int, name: string, base: string, tokens: array<string, mixed>}|null */
    public function custom(int $id): ?array
    {
        $row = $this->db->selectOne('SELECT id, name, base, tokens FROM site_themes WHERE id = ?', [$id]);
        $tokens = $row !== null ? self::decode((string) $row['tokens']) : null;
        return $tokens === null ? null : ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'base' => (string) $row['base'], 'tokens' => $tokens];
    }

    /**
     * Elige un tema incluido ('minimal'…) o personalizado ('custom:{id}').
     *
     * @param array<string, mixed> $actor
     * @throws ThemeException
     */
    public function activate(array $actor, string $key, string $ip, string $ua): void
    {
        if (preg_match('/^custom:(\d{1,18})$/D', $key, $m)) {
            $theme = $this->custom((int) $m[1]) ?? throw new ThemeException([t('Ese tema ya no existe.')]);
            $tokens = $theme['tokens'];
            $name = $theme['name'];
        } elseif (ThemeCatalog::exists($key)) {
            $t = ThemeCatalog::get($key);
            $tokens = $t['tokens'];
            $name = $t['name'];
        } else {
            throw new ThemeException([t('Tema desconocido.')]);
        }
        $this->db->transaction(function () use ($actor, $key, $tokens, $name, $ip, $ua): void {
            $before = $this->settings->get(self::SETTING);
            $this->settings->set(self::SETTING, $key, (int) $actor['id']);
            $this->fonts($actor, $tokens, $ip, $ua);
            $this->audit->record((int) $actor['id'], 'theme.activated', 'setting', self::SETTING, ['theme' => [$before, $key], 'name' => $name], $ip, $ua);
        });
        $this->active = null;
    }

    /**
     * Guarda un tema personalizado (nuevo si $id es null) y lo deja activo.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $tokens fichas ya validadas
     * @throws ThemeException
     */
    public function save(array $actor, ?int $id, string $name, string $base, array $tokens, string $ip, string $ua, string $event = 'theme.saved'): int
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $errors = [];
        if ($name === '' || mb_strlen($name) > 80) {
            $errors[] = t('El nombre es obligatorio (80 caracteres como máximo).');
        }
        if (!ThemeCatalog::exists($base)) {
            $errors[] = t('Tema de partida desconocido.');
        }
        if ($id !== null && $this->custom($id) === null) {
            $errors[] = t('Ese tema ya no existe.');
        }
        if ($id === null && (int) $this->db->scalar('SELECT COUNT(*) FROM site_themes') >= self::MAX_CUSTOM) {
            $errors[] = t('Como máximo {n} temas personalizados: borra alguno.', ['n' => self::MAX_CUSTOM]);
        }
        if ($errors !== []) {
            throw new ThemeException($errors);
        }
        $tokens = ThemeTokens::validate($tokens);
        $json = (string) json_encode($tokens, JSON_UNESCAPED_SLASHES);
        $id = $this->db->transaction(function () use ($actor, $id, $name, $base, $json, $tokens, $ip, $ua, $event): int {
            if ($id === null) {
                $id = (int) $this->db->insert('site_themes', ['name' => $name, 'base' => $base, 'tokens' => $json, 'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id']]);
            } else {
                $this->db->execute('UPDATE site_themes SET name = ?, tokens = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$name, $json, (int) $actor['id'], $id]);
            }
            $this->settings->set(self::SETTING, 'custom:' . $id, (int) $actor['id']);
            $this->fonts($actor, $tokens, $ip, $ua);
            $this->audit->record((int) $actor['id'], $event, 'site_theme', (string) $id, ['name' => $name, 'base' => $base], $ip, $ua);
            return $id;
        });
        $this->active = null;
        return $id;
    }

    /**
     * Borra un tema personalizado. Si era el activo, vuelve el tema del que partió.
     *
     * @param array<string, mixed> $actor
     * @throws ThemeException
     */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $theme = $this->custom($id) ?? throw new ThemeException([t('Ese tema ya no existe.')]);
        $wasActive = $this->settings->get(self::SETTING) === 'custom:' . $id;
        $this->db->transaction(function () use ($actor, $theme, $id, $ip, $ua): void {
            $this->db->execute('DELETE FROM site_themes WHERE id = ?', [$id]);
            $this->audit->record((int) $actor['id'], 'theme.deleted', 'site_theme', (string) $id, ['name' => $theme['name']], $ip, $ua);
        });
        if ($wasActive) {
            $this->activate($actor, $theme['base'], $ip, $ua);
        }
        $this->active = null;
    }

    /** @return array{format: string, version: int, name: string, base: string, tokens: array<string, mixed>} */
    public function export(): array
    {
        $a = $this->active();
        return ['format' => self::EXPORT_FORMAT, 'version' => 1, 'name' => $a['name'], 'base' => $a['base'], 'tokens' => $a['tokens']];
    }

    /**
     * Importa un tema exportado (JSON) como tema personalizado nuevo y lo deja activo.
     *
     * @param array<string, mixed> $actor
     * @throws ThemeException
     */
    public function import(array $actor, string $json, string $ip, string $ua): int
    {
        try {
            $data = strlen($json) <= 20000 ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::EXPORT_FORMAT || ($data['version'] ?? null) !== 1 || !is_array($data['tokens'] ?? null)) {
            throw new ThemeException([t('El archivo no es un tema de KALYX.')]);
        }
        $base = is_string($data['base'] ?? null) && ThemeCatalog::exists($data['base']) ? $data['base'] : ThemeCatalog::DEFAULT;
        $name = is_string($data['name'] ?? null) ? mb_substr($data['name'], 0, 70) : t('Tema importado');
        return $this->save($actor, null, $name, $base, ThemeTokens::validate($data['tokens']), $ip, $ua, 'theme.imported');
    }

    /**
     * Las fuentes del tema pasan a la tipografía del sitio ('' = la del sistema).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $tokens
     */
    private function fonts(array $actor, array $tokens, string $ip, string $ua): void
    {
        try {
            $this->typography->update($actor, $tokens['type']['font_body'], $tokens['type']['font_headings'], $ip, $ua);
        } catch (PageException $e) {
            throw new ThemeException($e->messages());
        }
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $json): ?array
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            return is_array($data) ? ThemeTokens::validate($data) : null;
        } catch (\JsonException | ThemeException) {
            return null;
        }
    }
}
