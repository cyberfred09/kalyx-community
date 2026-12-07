<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\I18n\Translator;
use Kalyx\Domain\Layout\LayoutDefaults;
use Kalyx\Domain\Layout\LayoutValidator;

defined('KALYX_ENTRY') || exit;

/**
 * Texto estándar de la política de privacidad, cookies y protección de datos (ADR-0033),
 * como estructura de página del Layout Engine: un título y una sección (título + texto) por
 * apartado, editables con el editor visual. Los datos del responsable van entre corchetes
 * para completarlos. Orientativo (RGPD, LOPDGDD y LSSI-CE): conviene que lo revise un
 * profesional para cada caso.
 *
 * Otros idiomas (ADR-0042): lang/<idioma>/content/privacy-policy.php devuelve
 * ['title', 'slug', 'intro', 'sections' => [[título, html], …]] con los marcadores {site}
 * (nombre del sitio, ya escapado) y {preferences} (enlace a las preferencias). Si no existe,
 * se usa este texto en español.
 */
final class PrivacyPolicy
{
    public const TITLE = 'Política de privacidad y cookies';
    public const SLUG = 'politica-de-privacidad';
    /** Enlace que, en cualquier página, vuelve a mostrar el aviso de privacidad (consent.js). */
    public const PREFERENCES_ANCHOR = '#preferencias-privacidad';

    /**
     * @param string $contactEmail correo de contacto del sitio (ADR-0048, C3): sustituye los
     *                             marcadores de correo entre corchetes ([correo@ejemplo.es]) de cualquier idioma
     * @param array<string, string> $legal datos legales del sitio (SiteProfile::legal(), v2 C13):
     *                                    sustituyen los marcadores de titular, NIF y dirección
     * @return array<string, mixed> AST de la página
     */
    public static function structure(string $siteName, string $contactEmail = '', array $legal = []): array
    {
        $content = self::content();
        $doc = LayoutDefaults::page('blank', $content['title']);
        $site = htmlspecialchars($siteName, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $marks = ['{site}' => $site, '{preferences}' => self::PREFERENCES_ANCHOR];
        $email = filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false ? htmlspecialchars($contactEmail, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $address = trim(implode(', ', array_filter([$legal['line1'] ?? '', $legal['line2'] ?? '', trim(($legal['postal_code'] ?? '') . ' ' . ($legal['city'] ?? '')), $legal['region'] ?? '', $legal['country'] ?? ''])));
        $known = array_filter([
            '[Nombre o razón social]' => $esc($legal['legal_name'] ?? ''), '[Name or company name]' => $esc($legal['legal_name'] ?? ''),
            '[NIF]' => $esc($legal['tax_id'] ?? ''), '[Tax ID]' => $esc($legal['tax_id'] ?? ''),
            '[Dirección postal]' => $esc($address), '[Postal address]' => $esc($address),
        ], static fn (string $v): bool => $v !== '');
        $fill = static fn (string $html): string => strtr($email === null ? $html : (string) preg_replace('/\[[^\]\s<>]+@[^\]\s<>]+\]/u', $email, $html), $known);
        $sections = array_map(static fn (array $sec): array => [$sec[0], $fill(strtr($sec[1], $marks))], $content['sections']);
        $children = [
            ['id' => LayoutValidator::newId('w'), 'type' => 'widget', 'widget' => 'heading', 'props' => ['text' => $content['title'], 'level' => 1]],
            ['id' => LayoutValidator::newId('w'), 'type' => 'widget', 'widget' => 'text', 'props' => ['html' => $content['intro']]],
        ];
        foreach ($sections as [$title, $html]) {
            $children[] = ['id' => LayoutValidator::newId('w'), 'type' => 'widget', 'widget' => 'heading', 'props' => ['text' => $title, 'level' => 2]];
            $children[] = ['id' => LayoutValidator::newId('w'), 'type' => 'widget', 'widget' => 'text', 'props' => ['html' => $html]];
        }
        $doc['regions']['center_body']['spaces'] = [[
            'id' => LayoutValidator::newId('s'), 'type' => 'space',
            'layout' => ['display' => 'flex', 'direction' => 'column', 'gap' => ['value' => 1, 'unit' => 'rem']],
            'style' => ['max_width' => ['value' => 820, 'unit' => 'px'], 'self_align' => 'center'],
            'children' => $children,
        ]];
        return $doc;
    }

    /**
     * Texto de la política en el idioma actual.
     * @return array{title: string, slug: string, intro: string, sections: list<array{0: string, 1: string}>}
     */
    public static function content(): array
    {
        $locale = Translator::current()->locale();
        if (preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/D', $locale) && defined('KALYX_ROOT')) {
            $file = KALYX_ROOT . '/lang/' . $locale . '/content/privacy-policy.php';
            if (is_file($file)) {
                $c = require $file;
                if (is_array($c) && is_string($c['title'] ?? null) && is_string($c['slug'] ?? null) && is_string($c['intro'] ?? null) && is_array($c['sections'] ?? null)) {
                    return $c;
                }
            }
        }
        return [
            'title' => self::TITLE,
            'slug' => self::SLUG,
            'intro' => '<p><em>Completa los datos entre corchetes y revisa el texto antes de publicar esta página.</em> Este texto es un modelo general y no sustituye el asesoramiento legal.</p>',
            'sections' => self::SECTIONS,
        ];
    }

    private const SECTIONS = [
            ['Quién es el responsable', '<p>El responsable del tratamiento de los datos personales que se recogen en <strong>{site}</strong> es:</p>'
                . '<ul><li><strong>Titular:</strong> [Nombre o razón social]</li><li><strong>NIF/CIF:</strong> [NIF]</li>'
                . '<li><strong>Dirección:</strong> [Dirección postal]</li><li><strong>Correo de contacto:</strong> [correo@ejemplo.es]</li></ul>'
                . '<p>Puedes escribirnos a esa dirección para cualquier cuestión sobre tus datos.</p>'],
            ['Qué datos recogemos y para qué', '<p>Solo tratamos los datos que nos facilitas de forma voluntaria a través de los formularios de este sitio (por ejemplo, de contacto, encuestas, sugerencias o inscripciones). Cada formulario indica qué datos son obligatorios.</p>'
                . '<ul><li><strong>Responder a tus consultas</strong> y gestionar tus solicitudes.</li><li><strong>Conocer tu opinión</strong> mediante encuestas, para mejorar nuestros servicios.</li>'
                . '<li><strong>Gestionar inscripciones</strong> o reservas, cuando las haya.</li></ul>'
                . '<p>No tomamos decisiones automatizadas ni elaboramos perfiles con tus datos.</p>'],
            ['Base legal', '<p>Tratamos tus datos con tu <strong>consentimiento</strong>, que das al marcar la casilla de aceptación antes de enviar un formulario (art. 6.1.a del RGPD), y, cuando corresponde, para atender una relación que tú solicitas (art. 6.1.b). Puedes retirar tu consentimiento en cualquier momento, sin que ello afecte a lo tratado antes.</p>'],
            ['Cuánto tiempo los conservamos', '<p>Conservamos los datos el tiempo necesario para la finalidad para la que se recogieron y, después, durante los plazos legales que correspondan. Algunos formularios tienen un plazo de borrado automático: pasado ese plazo, las respuestas se eliminan.</p>'],
            ['A quién se comunican', '<p>No cedemos tus datos a terceros, salvo obligación legal. Pueden acceder a ellos, solo para prestarnos sus servicios y con las garantías del RGPD, nuestros proveedores de alojamiento web y de correo electrónico ([nombre de los proveedores]).</p>'],
            ['Tus derechos', '<p>Puedes ejercer en cualquier momento tus derechos de <strong>acceso, rectificación, supresión, oposición, limitación del tratamiento y portabilidad</strong> escribiendo a [correo@ejemplo.es] e indicando qué derecho quieres ejercer.</p>'
                . '<p>Si consideras que no hemos atendido correctamente tu solicitud, puedes presentar una reclamación ante la <a href="https://www.aepd.es">Agencia Española de Protección de Datos</a>.</p>'],
            ['Seguridad', '<p>Aplicamos medidas técnicas y organizativas para proteger tus datos: comunicaciones cifradas, acceso restringido al panel de administración, contraseñas cifradas y registro de las acciones sobre los datos. No guardamos tu dirección IP con las respuestas de los formularios.</p>'],
            ['Cookies y almacenamiento en tu navegador', '<p>Este sitio <strong>no usa cookies de analítica ni de publicidad</strong>.</p>'
                . '<ul><li><strong>Técnicas:</strong> solo el panel de administración usa una cookie de sesión, imprescindible para iniciar sesión. Los visitantes no reciben ninguna cookie de este sitio.</li>'
                . '<li><strong>Tu elección de privacidad:</strong> si aceptas o rechazas el aviso de privacidad, guardamos esa elección en el almacenamiento local de tu navegador (no es una cookie y no sale de tu dispositivo) para no volver a preguntarte.</li>'
                . '<li><strong>Contenidos de terceros:</strong> algunas páginas incluyen vídeos o mapas de otros servicios (YouTube, Vimeo, Google Maps u OpenStreetMap). Esos servicios pueden instalar sus propias cookies, por eso solo se cargan si lo aceptas en el aviso de privacidad o si pulsas «Cargar» en cada contenido. Puedes consultar sus políticas en sus sitios web.</li></ul>'
                . '<p>Puedes cambiar tu elección en cualquier momento: <a href="{preferences}">preferencias de privacidad</a>. También puedes borrar los datos de este sitio desde la configuración de tu navegador.</p>'],
            ['Cambios en esta política', '<p>Podemos actualizar esta política para adaptarla a cambios legales o del sitio. La versión vigente es siempre la publicada en esta página.</p><p><em>Última actualización: [fecha]</em></p>'],
    ];
}
