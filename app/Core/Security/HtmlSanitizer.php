<?php
declare(strict_types=1);

namespace Kalyx\Core\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

defined('KALYX_ENTRY') || exit;

/**
 * Saneador de HTML por lista blanca (ADR-0017).
 *
 * No filtra la entrada: la analiza con DOMDocument, la recorre y **reconstruye**
 * un HTML nuevo con solo lo permitido. Todo el texto se re-escapa y las etiquetas
 * se emiten sin más atributos que un href validado. Aunque libxml (HTML4) y el
 * navegador (HTML5) analicen la entrada de forma distinta, la salida es HTML
 * trivial que ambos interpretan igual: no hay mutation XSS posible.
 */
final class HtmlSanitizer
{
    /** Etiquetas permitidas => nombre con el que se emiten (b → strong, i → em). */
    private const ALLOWED = [
        'p' => 'p', 'br' => 'br', 'strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em',
        'u' => 'u', 's' => 's', 'a' => 'a', 'ul' => 'ul', 'ol' => 'ol', 'li' => 'li',
        'blockquote' => 'blockquote', 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h4', 'code' => 'code',
    ];

    /** Se eliminan con todo su contenido. */
    private const DROP = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math',
        'template', 'noscript', 'noembed', 'noframes', 'textarea', 'select', 'option', 'title', 'head',
        'xmp', 'plaintext', 'listing', 'form', 'button', 'input', 'meta', 'link', 'base',
    ];

    private const MAX_DEPTH = 32;

    /** Bloques que admiten alineación (clase k-align-*). */
    private const ALIGNABLE = ['p', 'h2', 'h3', 'h4', 'blockquote', 'li'];
    private const ALIGN_CLASSES = ['k-align-left', 'k-align-center', 'k-align-right', 'k-align-justify'];

    /** La primera clase de alineación válida del atributo class, o ''. */
    private static function alignClass(string $class): string
    {
        foreach (preg_split('/\s+/', trim($class)) ?: [] as $c) {
            if (in_array($c, self::ALIGN_CLASSES, true)) {
                return $c;
            }
        }
        return '';
    }

    public function sanitize(string $html): string
    {
        // UTF-8 válido y sin NUL (libxml corta en el primer \0).
        $html = str_replace("\0", '', mb_scrub($html, 'UTF-8'));
        if (trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML(
                '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
                . '<body><div id="kalyx-sanitizer-root">' . $html . '</div></body></html>',
                LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $doc->getElementById('kalyx-sanitizer-root');
        if ($root === null) {
            return '';
        }
        return trim($this->children($root, 0, false));
    }

    private function children(DOMNode $node, int $depth, bool $inLink): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->node($child, $depth + 1, $inLink);
        }
        return $out;
    }

    private function node(DOMNode $node, int $depth, bool $inLink): string
    {
        if ($node instanceof DOMText) {
            // Incluye CDATA. Se re-escapa siempre.
            return Escaper::html($node->data);
        }
        if (!$node instanceof DOMElement) {
            return ''; // comentarios, instrucciones de proceso...
        }

        $name = strtolower($node->localName ?? $node->nodeName);
        if (in_array($name, self::DROP, true)) {
            return '';
        }
        if ($depth > self::MAX_DEPTH || !isset(self::ALLOWED[$name])) {
            return $this->children($node, $depth, $inLink); // se desenvuelve: queda el texto
        }

        $tag = self::ALLOWED[$name];
        if ($tag === 'br') {
            return '<br>';
        }
        if ($tag === 'a') {
            $href = $inLink ? '' : self::href($node->getAttribute('href'));
            if ($href === '') {
                return $this->children($node, $depth, $inLink); // enlace inválido o anidado: solo el texto
            }
            $rel = self::isExternal($href) ? ' rel="noopener noreferrer nofollow"' : '';
            return '<a href="' . Escaper::attr($href) . '"' . $rel . '>' . $this->children($node, $depth, true) . '</a>';
        }

        $inner = $this->children($node, $depth, $inLink);
        // Alineación de un bloque (v2): solo una clase de la lista cerrada; nunca style ni otras clases.
        $align = in_array($tag, self::ALIGNABLE, true) ? self::alignClass($node->getAttribute('class')) : '';
        return "<{$tag}" . ($align !== '' ? ' class="' . $align . '"' : '') . ">{$inner}</{$tag}>";
    }

    /** href aceptado o '' si no es seguro. */
    private static function href(string $href): string
    {
        $href = trim($href);
        if ($href === '' || strlen($href) > 2048) {
            return '';
        }
        $safe = Escaper::safeUrl($href);
        return $safe === '#' && $href !== '#' ? '' : $safe;
    }

    private static function isExternal(string $href): bool
    {
        return (bool) preg_match('~^(?:[a-z][a-z0-9+.\-]*:|//)~i', $href) && !preg_match('~^(?:mailto|tel):~i', $href);
    }
}
