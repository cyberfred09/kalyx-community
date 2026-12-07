<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Layout\Fonts;
use Kalyx\Domain\Page\PageException;

defined('KALYX_ENTRY') || exit;

/**
 * Tipografía global del sitio: fuente del texto y de los títulos (ADR-0022).
 * Cada página, región o elemento puede cambiarla con la propiedad de estilo font_family.
 */
final class TypographyService
{
    public function __construct(
        private readonly Connection $db,
        private readonly SiteSettings $settings,
        private readonly AuditTrail $audit,
    ) {
    }

    /**
     * @param string|null $body clave de Fonts, o ''/null para volver a la de site.css
     * @param string|null $headings ídem; null = la misma que el texto
     * @return bool true si cambió algo
     */
    public function update(array $actor, ?string $body, ?string $headings, string $ip, string $ua): bool
    {
        $body = $body === '' ? null : $body;
        $headings = $headings === '' ? null : $headings;
        $errors = [];
        foreach (['body' => $body, 'headings' => $headings] as $label => $key) {
            if ($key !== null && !Fonts::exists($key)) {
                $errors[] = $label === 'body' ? t('La fuente elegida para el texto no está disponible.') : t('La fuente elegida para los títulos no está disponible.');
            }
        }
        if ($errors !== []) {
            throw new PageException($errors);
        }

        return $this->db->transaction(function () use ($actor, $body, $headings, $ip, $ua): bool {
            $before = $this->settings->typography();
            if ($before === ['body' => $body, 'headings' => $headings]) {
                return false;
            }
            $this->settings->set(SiteSettings::FONT_BODY, $body, (int) $actor['id']);
            $this->settings->set(SiteSettings::FONT_HEADINGS, $headings, (int) $actor['id']);
            $diff = [];
            foreach (['body' => $body, 'headings' => $headings] as $k => $v) {
                if ($before[$k] !== $v) {
                    $diff[$k] = [$before[$k], $v];
                }
            }
            $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', 'site.typography', $diff, $ip, $ua);
            return true;
        });
    }
}
