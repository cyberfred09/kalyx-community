<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

use DOMDocument;
use DOMElement;
use DOMNode;

defined('KALYX_ENTRY') || exit;

/**
 * HTML → Markdown para la base de conocimiento (v3, V3-b): encabezados, párrafos, listas,
 * tablas, citas, código y enlaces (texto y dirección). Fuera scripts, estilos, formularios y
 * marcos. Analiza con DOMDocument sin red ni entidades externas, como HtmlSanitizer.
 */
final class HtmlToMarkdown
{
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'object', 'embed', 'form', 'button', 'select', 'input', 'textarea', 'head', 'nav', 'canvas', 'video', 'audio'];
    private const BLOCK = ['p', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'figure', 'figcaption', 'address', 'details', 'summary', 'dl', 'dd', 'dt', 'hr'];

    public static function convert(string $html): string
    {
        // Un documento completo: fuera la cabecera (su <title> acabaría como texto del cuerpo).
        $html = (string) preg_replace(['~<head\b.*?</head\s*>~is', '~<title\b.*?</title\s*>~is', '~<!DOCTYPE[^>]*>~i'], '', $html);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $doc->getElementsByTagName('body')->item(0);
        $md = $body === null ? '' : self::children($body, 0);
        $md = (string) preg_replace("/[ \t]+\n/", "\n", $md);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $md)) . "\n";
    }

    /** Título de la página (<title> o primer <h1>), si lo hay. */
    public static function title(string $html): string
    {
        if (preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m) || preg_match('~<h1[^>]*>(.*?)</h1>~is', $html, $m)) {
            return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        return '';
    }

    private static function children(DOMNode $node, int $depth): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child, $depth);
        }
        return $out;
    }

    private static function node(DOMNode $n, int $depth): string
    {
        if ($n->nodeType === XML_TEXT_NODE || $n->nodeType === XML_CDATA_SECTION_NODE) {
            return (string) preg_replace('/\s+/u', ' ', (string) $n->nodeValue);
        }
        if (!$n instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($n->tagName);
        if (in_array($tag, self::SKIP, true)) {
            return '';
        }
        $inner = static fn (): string => trim(self::children($n, $depth));
        return match (true) {
            (bool) preg_match('/^h([1-6])$/', $tag, $m) => "\n\n" . str_repeat('#', (int) $m[1]) . ' ' . self::oneLine($inner()) . "\n\n",
            $tag === 'br' => "\n",
            $tag === 'hr' => "\n\n---\n\n",
            $tag === 'pre' => "\n\n```\n" . rtrim((string) $n->textContent) . "\n```\n\n",
            $tag === 'code' => ($t = trim((string) $n->textContent)) !== '' ? '`' . $t . '`' : '',
            $tag === 'strong' || $tag === 'b' => ($t = $inner()) !== '' ? '**' . $t . '**' : '',
            $tag === 'em' || $tag === 'i' => ($t = $inner()) !== '' ? '*' . $t . '*' : '',
            $tag === 'a' => self::link($n, $inner()),
            $tag === 'img' => ($alt = trim($n->getAttribute('alt'))) !== '' ? '[' . $alt . ']' : '',
            $tag === 'ul' || $tag === 'ol' => "\n\n" . self::listItems($n, $depth, $tag === 'ol') . "\n\n",
            $tag === 'table' => "\n\n" . self::table($n) . "\n\n",
            $tag === 'blockquote' => "\n\n" . implode("\n", array_map(static fn (string $l): string => '> ' . $l, explode("\n", $inner()))) . "\n\n",
            in_array($tag, self::BLOCK, true) => "\n\n" . $inner() . "\n\n",
            default => self::children($n, $depth),
        };
    }

    private static function link(DOMElement $a, string $text): string
    {
        $href = trim($a->getAttribute('href'));
        if ($text === '') {
            return '';
        }
        return preg_match('~^https?://~i', $href) && $href !== $text ? '[' . $text . '](' . str_replace([' ', ')'], ['%20', '%29'], $href) . ')' : $text;
    }

    private static function listItems(DOMElement $list, int $depth, bool $ordered): string
    {
        $lines = [];
        $i = 1;
        foreach ($list->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li') {
                continue;
            }
            $text = trim(self::children($li, $depth + 1));
            $text = (string) preg_replace("/\n{2,}/", "\n", $text);
            $bullet = $ordered ? ($i++) . '. ' : '- ';
            $indent = str_repeat('  ', $depth);
            $parts = explode("\n", $text);
            $first = array_shift($parts);
            $lines[] = $indent . $bullet . $first;
            foreach ($parts as $p) {
                $lines[] = (preg_match('/^\s*([-*]|\d+\.)\s/', $p) ? '' : $indent . '  ') . $p;
            }
        }
        return implode("\n", $lines);
    }

    private static function table(DOMElement $table): string
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $td) {
                if ($td instanceof DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\|', self::oneLine(trim(self::children($td, 0))));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            return '';
        }
        $width = max(array_map('count', $rows));
        $line = static fn (array $c): string => '| ' . implode(' | ', array_pad($c, $width, '')) . ' |';
        $out = [$line($rows[0]), '|' . str_repeat(' --- |', $width)];
        foreach (array_slice($rows, 1) as $r) {
            $out[] = $line($r);
        }
        return implode("\n", $out);
    }

    private static function oneLine(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
