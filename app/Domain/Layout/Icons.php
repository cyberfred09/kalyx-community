<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Core\Security\Escaper;

defined('KALYX_ENTRY') || exit;

/**
 * Iconos SVG propios (v4, V4-c1): trazos de 24×24 con currentColor, sin fuentes ni archivos
 * externos. Lista cerrada: los widgets guardan solo la clave y el SVG sale de aquí.
 */
final class Icons
{
    /** clave => [etiqueta, contenido del <svg>] */
    private const ICONS = [
        'check' => [/* @t */ 'Visto', '<path d="M20 6 9 17l-5-5"/>'],
        'check_circle' => [/* @t */ 'Visto en un círculo', '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>'],
        'star' => [/* @t */ 'Estrella', '<path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z"/>'],
        'heart' => [/* @t */ 'Corazón', '<path d="M12 20s-7-4.4-9-9a4.8 4.8 0 0 1 9-3 4.8 4.8 0 0 1 9 3c-2 4.6-9 9-9 9z"/>'],
        'bolt' => [/* @t */ 'Rayo', '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>'],
        'shield' => [/* @t */ 'Escudo', '<path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="m9 12 2 2 4-4"/>'],
        'clock' => [/* @t */ 'Reloj', '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'],
        'calendar' => [/* @t */ 'Calendario', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>'],
        'phone' => [/* @t */ 'Teléfono', '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>'],
        'mail' => [/* @t */ 'Correo', '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>'],
        'chat' => [/* @t */ 'Conversación', '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/>'],
        'pin' => [/* @t */ 'Ubicación', '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>'],
        'globe' => [/* @t */ 'Mundo', '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.5 3.5 5.5 3.5 9s-1 6.5-3.5 9c-2.5-2.5-3.5-5.5-3.5-9s1-6.5 3.5-9z"/>'],
        'home' => [/* @t */ 'Casa', '<path d="m3 11 9-7 9 7"/><path d="M5 10v10h5v-6h4v6h5V10"/>'],
        'user' => [/* @t */ 'Persona', '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'],
        'users' => [/* @t */ 'Equipo', '<circle cx="9" cy="8" r="3.5"/><path d="M2 20a7 7 0 0 1 14 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 13.5a7 7 0 0 1 4 6.5"/>'],
        'cart' => [/* @t */ 'Carrito', '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.6 12.4a1 1 0 0 0 1 .8h9.6a1 1 0 0 0 1-.8L21 7H6"/>'],
        'truck' => [/* @t */ 'Envío', '<path d="M2 6h12v10H2zM14 10h4l3 3v3h-7"/><circle cx="6" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>'],
        'gift' => [/* @t */ 'Regalo', '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M5 12v9h14v-9M12 8v13M12 8C10 4 6 4 6 6.5S9 8 12 8c3 0 6-.5 6-2.5S14 4 12 8"/>'],
        'tag' => [/* @t */ 'Etiqueta', '<path d="M3 12V4a1 1 0 0 1 1-1h8l9 9-9 9z"/><circle cx="8" cy="8" r="1.5"/>'],
        'leaf' => [/* @t */ 'Hoja', '<path d="M5 19C5 10 11 4 20 4c0 9-6 15-15 15z"/><path d="M5 19 13 11"/>'],
        'sun' => [/* @t */ 'Sol', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>'],
        'moon' => [/* @t */ 'Luna', '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>'],
        'camera' => [/* @t */ 'Cámara', '<path d="M3 8a2 2 0 0 1 2-2h2l2-2h6l2 2h2a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><circle cx="12" cy="13" r="3.5"/>'],
        'chart' => [/* @t */ 'Gráfico', '<path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/>'],
        'target' => [/* @t */ 'Diana', '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>'],
        'lock' => [/* @t */ 'Candado', '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>'],
        'card' => [/* @t */ 'Tarjeta de pago', '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>'],
        'idea' => [/* @t */ 'Idea', '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z"/>'],
        'tools' => [/* @t */ 'Herramientas', '<path d="M14.5 6.5a4 4 0 0 0 5 5L21 13l-8 8-3-3 1.5-1.5L4 9l2-2 7.5 7.5L15 13l-1.5-1.5a4 4 0 0 0 1-5z"/>'],
        'award' => [/* @t */ 'Premio', '<circle cx="12" cy="9" r="6"/><path d="m8.5 14-1.5 7 5-3 5 3-1.5-7"/>'],
        'rocket' => [/* @t */ 'Cohete', '<path d="M12 15 9 12c1-5 4.5-8.5 11-9-.5 6.5-4 10-9 11z"/><path d="M9 12H5l2-4h4M12 15v4l4-2v-4"/><path d="M6 16c-1.5 1-2 3-2 4 1 0 3-.5 4-2"/>'],
        'arrow_right' => [/* @t */ 'Flecha', '<path d="M5 12h14M13 6l6 6-6 6"/>'],
        'plus' => [/* @t */ 'Más', '<path d="M12 5v14M5 12h14"/>'],
        'x' => [/* @t */ 'Aspa', '<path d="M6 6l12 12M18 6 6 18"/>'],
        'quote' => [/* @t */ 'Cita', '<path d="M10 7H6a1 1 0 0 0-1 1v4a1 1 0 0 0 1 1h3v1a3 3 0 0 1-3 3M19 7h-4a1 1 0 0 0-1 1v4a1 1 0 0 0 1 1h3v1a3 3 0 0 1-3 3"/>'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ICONS);
    }

    public static function exists(mixed $key): bool
    {
        return is_string($key) && isset(self::ICONS[$key]);
    }

    /** @return array<string, string> clave => etiqueta traducida (para el editor) */
    public static function labels(): array
    {
        return array_map(static fn (array $i): string => t($i[0]), self::ICONS);
    }

    /**
     * El <svg> del icono. Sin $label es decorativo (aria-hidden); con él, role="img" y su nombre.
     */
    public static function svg(string $key, string $label = '', string $class = 'k-icon'): string
    {
        if (!isset(self::ICONS[$key])) {
            return '';
        }
        $a11y = $label === '' ? ' aria-hidden="true" focusable="false"' : ' role="img" aria-label="' . Escaper::attr($label) . '"';
        return '<svg class="' . Escaper::attr($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
            . ' stroke-linecap="round" stroke-linejoin="round"' . $a11y . '>' . self::ICONS[$key][1] . '</svg>';
    }
}
