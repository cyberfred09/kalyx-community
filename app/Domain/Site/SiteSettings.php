<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Layout\Fonts;

defined('KALYX_ENTRY') || exit;

/**
 * Ajustes del sitio editables en tiempo de ejecución (tabla site_settings).
 * Las claves se declaran aquí: nada de claves arbitrarias desde la petición.
 */
final class SiteSettings
{
    public const HOME_PAGE = 'site.home_page_id';
    public const FONT_BODY = 'site.font_body';
    public const FONT_HEADINGS = 'site.font_headings';

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if ($this->cache === null) {
            $this->cache = [];
            $k = $this->db->driver()->quoteIdentifier('key');
            foreach ($this->db->select("SELECT {$k} AS setting_key, value FROM site_settings") as $row) {
                $this->cache[(string) $row['setting_key']] = json_decode((string) $row['value'], true, 32);
            }
        }
        return $this->cache[$key] ?? $default;
    }

    public function set(string $key, mixed $value, ?int $userId): void
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $d = $this->db->driver();
        $this->db->execute(
            'INSERT INTO site_settings (' . $d->quoteIdentifier('key') . ', value, updated_by) VALUES (?, ?, ?) '
            . $d->onConflictUpdate(['key'], ['value', 'updated_by']),
            [$key, $json, $userId]
        );
        $this->cache = null;
    }

    /**
     * Tipografía del sitio para el renderizador (claves de Fonts; null = la de site.css).
     *
     * @return array{body: string|null, headings: string|null}
     */
    public function typography(): array
    {
        $body = $this->get(self::FONT_BODY);
        $headings = $this->get(self::FONT_HEADINGS);
        return [
            'body' => Fonts::exists($body) ? $body : null,
            'headings' => Fonts::exists($headings) ? $headings : null,
        ];
    }

    public function homePageId(): ?int
    {
        $id = $this->get(self::HOME_PAGE);
        return is_int($id) ? $id : null;
    }
}
