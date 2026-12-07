<?php
/**
 * Plantilla de configuración. El Wizard genera config/app.php (permisos 0600).
 */
defined('KALYX_ENTRY') || exit;

return [
    'name' => 'KALYX CMS',
    'url' => 'http://localhost',
    'debug' => false,
    'timezone' => 'UTC',
    'locale' => 'es',
    // Solo desarrollo: marca con ⟦ ⟧ los textos sin traducción (docs/desarrollo.md, «Traducción»).
    'i18n_debug' => false,
    // Clave simétrica de 32 bytes en base64: Kalyx\Core\Security\Crypto::generateKey()
    'key' => '',
    // IA (v3, ADR-0055). Ollama propio (gratis): su dirección solo se escribe aquí, nunca en el
    // panel, p. ej. 'http://ollama:11434' (sin ruta). Puede ser una IP interna.
    // Agente de desarrollo, nivel 3 (V3-f1): solo se enciende aquí, nunca en el panel. El propietario
    // (correo de una cuenta con acceso total y 2FA) es la única persona que puede usarlo.
    // Módulos PHP del agente (V3-f2): se comprueban en un php de consola aparte (proc_open). Si no
    // está en PHP_BINDIR, /usr/local/bin o /usr/bin, indica aquí su ruta con 'php_cli'.
    // Catálogo de paquetes de la comunidad (V4-f2): dirección https del índice JSON (los paquetes
    // tienen que estar en el mismo host), p. ej. 'https://raw.githubusercontent.com/…/main/index.json'.
    // 'ai' => ['ollama_url' => '', 'developer_agent' => false, 'developer_agent_owner' => '', 'php_cli' => '', 'package_catalog' => ''],
    // Webhooks (V4-e2): solo van a direcciones públicas por HTTPS. Para un destino de la red interna
    // (un ERP propio), escribe aquí su origen exacto, p. ej. 'http://erp.local:8080' (sin ruta).
    // 'api' => ['webhook_origins' => []],
];
