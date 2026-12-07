<?php
declare(strict_types=1);

namespace Kalyx\Core;

defined('KALYX_ENTRY') || exit;

/**
 * Edición del paquete instalado (v5, V5-d, ADR-0059): «full» (la completa) o «community»
 * (AGPL-3.0, sin comercio, API, agentes avanzados, Google, agenda, tickets, OCR, voz, «Convertir
 * con IA» ni traducción de pago). La decide el archivo EDITION que escribe build-release.sh en la
 * raíz; sin él, completa. El paquete Community no lleva el código de lo que excluye: el núcleo
 * pregunta a has() antes de registrar rutas, menús, servicios, usos de IA, herramientas o tareas.
 */
final class Edition
{
    public const FULL = 'full';
    public const COMMUNITY = 'community';

    /**
     * Partes que solo trae la edición completa. Cada una corresponde a código que el paquete
     * Community no incluye (scripts/community-exclude.txt).
     */
    public const FULL_ONLY = [
        'commerce',          // módulos catalog, shop y membership; «Mi cuenta» y asistente de nivel 2
        'tickets',           // módulo tickets
        'api',               // API REST y webhooks
        'developer',         // agente de desarrollo (nivel 3), módulos de la IA y paquetes .kxpkg
        'agenda',            // agenda interna y herramientas de agenda del chatbot
        'google',            // Calendar, Drive y Gmail
        'ocr',               // leer imágenes y PDF escaneados con IA
        'ai_convert',        // «Convertir con IA» en la base de conocimiento
        'voice',             // dictado por voz
        'paid_translation',  // traducción con IA, DeepL y Microsoft
    ];

    private static ?string $current = null;

    public static function current(): string
    {
        if (self::$current === null) {
            $file = (defined('KALYX_ROOT') ? KALYX_ROOT : dirname(__DIR__, 2)) . '/EDITION';
            $value = is_file($file) ? trim((string) file_get_contents($file, false, null, 0, 32)) : '';
            self::$current = $value === self::COMMUNITY ? self::COMMUNITY : self::FULL;
        }
        return self::$current;
    }

    public static function isCommunity(): bool
    {
        return self::current() === self::COMMUNITY;
    }

    /** ¿Trae este paquete la parte $feature? (una de FULL_ONLY; cualquier otra, siempre). */
    public static function has(string $feature): bool
    {
        return !self::isCommunity() || !in_array($feature, self::FULL_ONLY, true);
    }

    /** Nombre para el panel: «KALYX» o «KALYX Community». */
    public static function productName(): string
    {
        return self::isCommunity() ? 'KALYX Community' : 'KALYX';
    }

    /** Solo para los tests: fija la edición (null = volver a leer el archivo). */
    public static function force(?string $edition): void
    {
        self::$current = $edition === null ? null : ($edition === self::COMMUNITY ? self::COMMUNITY : self::FULL);
    }
}
