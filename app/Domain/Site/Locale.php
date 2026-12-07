<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Application;
use Kalyx\Core\Config;
use Kalyx\Core\I18n\Translator;

defined('KALYX_ENTRY') || exit;

/**
 * Qué idioma se usa en cada petición (ADR-0042, T5):
 *
 * - sitio público, login y correos: el idioma del sitio (Ajustes → `site.locale`; si no se ha
 *   cambiado, el `app.locale` que eligió el Wizard);
 * - panel: el que el usuario eligió en su perfil (`users.locale`) o, si no, el del sitio.
 */
final class Locale
{
    public const KEY = 'site.locale';

    private ?Translator $site = null;

    public function __construct(
        private readonly Translator $base,
        private readonly Config $config,
        private readonly SiteSettings $settings,
        private readonly Application $app,
    ) {
    }

    public function site(): Translator
    {
        if ($this->site === null) {
            $locale = (string) $this->config->get('app.locale', Translator::SOURCE);
            if ($this->app->isInstalled()) {
                $saved = $this->settings->get(self::KEY);
                $locale = is_string($saved) ? $saved : $locale;
            }
            $this->site = $this->base->withLocale($locale);
        }
        return $this->site;
    }

    /** @param array<string, mixed>|null $user fila del usuario con sesión, o null */
    public function forUser(?array $user): Translator
    {
        $locale = $user['locale'] ?? null;
        return is_string($locale) && $locale !== '' ? $this->base->withLocale($locale) : $this->site();
    }
}
