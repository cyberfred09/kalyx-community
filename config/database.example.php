<?php
/**
 * Plantilla de conexión. El Wizard genera config/database.php (permisos 0600).
 */
defined('KALYX_ENTRY') || exit;

return [
    'driver' => 'pgsql', // 'pgsql' | 'mysql'
    'host' => 'postgres_db',
    'port' => 5432,
    'database' => 'kalyx_db',
    'username' => 'kalyx_app',
    'password' => '',
];
