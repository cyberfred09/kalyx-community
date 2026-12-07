<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Site\SiteProfile;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Datos de contacto» (ADR-0048, C1). Muestra el nombre, el correo y el teléfono de
 * Ajustes → Datos del sitio: no guarda una copia, así que cambiarlos allí los cambia en todas
 * las páginas, cabeceras y pies.
 *
 * - El correo se escribe con entidades HTML (texto y mailto:), sin JavaScript: frena a los
 *   recolectores más simples y nada más.
 * - El enlace tel: lleva solo dígitos y «+»; el texto, el teléfono tal como se escribió.
 * - Sin datos no pinta nada en el sitio (en el editor, un aviso).
 */
final class ContactInfoWidget implements WidgetInterface
{
    private const ICONS = [
        'name' => '<path d="M4 21V9l8-6 8 6v12h-6v-7h-4v7z"/>',
        'email' => '<path d="M3 5h18v14H3z" fill="none" stroke="currentColor" stroke-width="2"/><path d="m3 6 9 7 9-7" fill="none" stroke="currentColor" stroke-width="2"/>',
        'phone' => '<path d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2c.3-.3.7-.4 1-.2 1.1.4 2.3.6 3.6.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1A17 17 0 0 1 3 4c0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.5.6 3.6.1.3 0 .7-.2 1z"/>',
    ];

    public function __construct(private readonly SiteProfile $profile)
    {
    }

    public function name(): string
    {
        return 'contact_info';
    }

    public function label(): string
    {
        return t('Datos de contacto');
    }

    public function schema(): array
    {
        return [
            'show_name' => ['type' => 'bool', 'label' => t('Mostrar el nombre del sitio'), 'default' => false],
            'show_email' => ['type' => 'bool', 'label' => t('Mostrar el correo'), 'default' => true],
            'show_phone' => ['type' => 'bool', 'label' => t('Mostrar el teléfono'), 'default' => true],
            'links' => ['type' => 'bool', 'label' => t('Como enlaces (escribir y llamar)'), 'default' => true],
            'layout' => ['type' => 'enum', 'label' => t('Disposición'), 'values' => ['stacked', 'inline'], 'default' => 'stacked'],
            'labels' => ['type' => 'enum', 'label' => t('Etiquetas'), 'values' => ['words', 'icons', 'hidden'], 'default' => 'words'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $data = $this->profile->all();
        $items = [];
        if ($props['show_name'] && $data['name'] !== '') {
            $items[] = ['name', t('Nombre'), Escaper::html($data['name']), null];
        }
        if ($props['show_email'] && $data['contact_email'] !== '') {
            $email = self::entities($data['contact_email']);
            $items[] = ['email', t('Correo'), $email, self::entities('mailto:') . $email];
        }
        if ($props['show_phone'] && $data['contact_phone'] !== '') {
            $dial = (string) preg_replace('/[^0-9+]/', '', $data['contact_phone']);
            $items[] = ['phone', t('Teléfono'), Escaper::html($data['contact_phone']), $dial !== '' ? 'tel:' . $dial : null];
        }
        if ($items === []) {
            return $context->editor
                ? '<div class="k-image-empty">' . Escaper::html(t('Rellena el correo y el teléfono en Ajustes → Datos del sitio.')) . '</div>'
                : '';
        }
        $html = '';
        foreach ($items as [$kind, $label, $text, $href]) {
            $lead = match ($props['labels']) {
                'words' => '<span class="k-contact-label">' . Escaper::html($label) . ':</span> ',
                'icons' => '<svg class="k-contact-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . self::ICONS[$kind] . '</svg>'
                    . '<span class="k-sr">' . Escaper::html($label) . ': </span>',
                default => '<span class="k-sr">' . Escaper::html($label) . ': </span>',
            };
            $value = $href !== null && $props['links'] ? '<a href="' . $href . '">' . $text . '</a>' : $text;
            $html .= '<li class="k-contact-item k-contact-' . $kind . '">' . $lead . $value . '</li>';
        }
        return '<address class="k-contact k-contact-' . ($props['layout'] === 'inline' ? 'inline' : 'list') . '"><ul>' . $html . '</ul></address>';
    }

    /** Cada carácter como entidad numérica (el correo ya está validado: ASCII). */
    private static function entities(string $value): string
    {
        $out = '';
        foreach (mb_str_split($value) as $char) {
            $out .= '&#' . mb_ord($char) . ';';
        }
        return $out;
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['size', 'spacing', 'position', 'color', 'typography', 'layer'];
    }

    public function assets(): array
    {
        return [];
    }
}
