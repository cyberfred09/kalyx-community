<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\HtmlSanitizer;
use Kalyx\Domain\Layout\Widget\PropsValidator;
use Kalyx\Domain\Layout\Widget\MenuWidget;
use Kalyx\Domain\Layout\Widget\WidgetRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Cabecera y pie por defecto. Idempotente: solo crea una región si no existe
 * ninguna parte de ese tipo (no recrea lo que un administrador haya borrado o cambiado).
 */
final class LayoutSeeder
{
    public static function run(Connection $db, string $siteName): void
    {
        $parts = new LayoutPartRepository($db);
        $registry = WidgetRegistry::withDefaults();
        $menus = new \Kalyx\Domain\Menu\MenuRepository($db);
        $registry->register(new MenuWidget($menus, $db, new \Kalyx\Domain\Site\SiteSettings($db)));
        $validator = new LayoutValidator($registry, new PropsValidator(new HtmlSanitizer()));
        foreach (['header' => t('Cabecera principal'), 'footer' => t('Pie principal')] as $region => $name) {
            if ($parts->countByRegion($region) > 0) {
                continue;
            }
            if ($region === 'header') {
                // Instalación nueva (aún sin cabecera): menú «Principal» vacío y la cabecera con él (N9).
                $menu = array_values(array_filter($menus->all(), static fn (array $m): bool => $m['name'] === t('Principal')))[0]['id']
                    ?? $menus->create(t('Principal'), null);
                $structure = LayoutDefaults::header($siteName, $menu);
            } else {
                $structure = LayoutDefaults::footer($siteName);
            }
            $normalized = $validator->part($structure);
            $parts->create($name, $region, $normalized, LayoutValidator::hash($normalized), true, null);
        }
    }
}
