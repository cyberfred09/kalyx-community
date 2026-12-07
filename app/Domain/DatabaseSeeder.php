<?php
declare(strict_types=1);

namespace Kalyx\Domain;

use Kalyx\Core\Database\Connection;
use Kalyx\Domain\Layout\LayoutSeeder;
use Kalyx\Domain\User\RbacSeeder;

defined('KALYX_ENTRY') || exit;

/**
 * Punto único de los datos iniciales. Lo usan el Wizard (instalación nueva) y
 * `php kalyx migrate` (actualizaciones). Todos los seeders deben ser idempotentes
 * y solo añadir lo que falte.
 */
final class DatabaseSeeder
{
    public static function run(Connection $db, string $siteName = 'Mi sitio'): void
    {
        $db->transaction(static function (Connection $db) use ($siteName): void {
            RbacSeeder::run($db);
            LayoutSeeder::run($db, $siteName);
        });
    }
}
