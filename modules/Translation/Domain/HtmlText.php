<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

defined('KALYX_ENTRY') || exit;

/**
 * Traduce un fragmento HTML nodo de texto a nodo de texto, para proveedores que solo aceptan
 * texto plano. Las etiquetas y atributos (enlaces) no salen hacia el proveedor.
 */
final class HtmlText
{
    /**
     * Textos de un fragmento HTML, en orden (los que tienen letras).
     *
     * @return list<string>
     */
    public static function nodes(string $html): array
    {
        $out = [];
        self::map($html, static function (string $t) use (&$out): string {
            $out[] = $t;
            return $t;
        });
        return $out;
    }

    /**
     * Sustituye los textos en el mismo orden que nodes(). Si el número no cuadra, se devuelve
     * el original.
     *
     * @param list<string> $texts
     */
    public static function replace(string $html, array $texts): string
    {
        if (count($texts) !== count(self::nodes($html))) {
            return $html;
        }
        $i = 0;
        return self::map($html, static function () use (&$i, $texts): string {
            return $texts[$i++];
        });
    }

    /** @param callable(string): string $translate */
    public static function map(string $html, callable $translate): string
    {
        if (trim($html) === '') {
            return $html;
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="kx-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('kx-root');
        if ($root === null) {
            return $html;
        }
        $xpath = new \DOMXPath($doc);
        // Los términos del glosario (class="notranslate") no se envían.
        foreach (iterator_to_array($xpath->query('.//text()[not(ancestor::*[contains(concat(" ", normalize-space(@class), " "), " notranslate ")])]', $root) ?: []) as $node) {
            if ($node instanceof \DOMText && preg_match('/\p{L}/u', $node->data) === 1) {
                $node->data = $translate($node->data);
            }
        }
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }
}
