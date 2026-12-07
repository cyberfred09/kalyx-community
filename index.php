<?php
/**
 * KALYX CMS - Punto de entrada de compatibilidad.
 * Solo se usa cuando mod_rewrite no está disponible; delega en public/index.php.
 */
declare(strict_types=1);

require __DIR__ . '/public/index.php';
