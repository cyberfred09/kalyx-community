<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

use DOMDocument;
use DOMElement;
use DOMXPath;

defined('KALYX_ENTRY') || exit;

/**
 * DOCX → Markdown (v3, V3-b): párrafos de word/document.xml, encabezados por su estilo
 * (styles.xml da el nombre interno «heading N» aunque Word esté en otro idioma) o por su nivel
 * de esquema, listas y tablas. Sin la extensión zip (ZipReader) y sin entidades externas.
 */
final class DocxReader
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public static function convert(string $bytes): string
    {
        $zip = new ZipReader($bytes);
        $xml = $zip->read('word/document.xml');
        if ($xml === null) {
            throw new KnowledgeException([t('No es un documento de Word (DOCX).')], 415);
        }
        $levels = self::headingStyles($zip->read('word/styles.xml') ?? '');
        $doc = self::load($xml);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);
        $body = $xp->query('/w:document/w:body')->item(0);
        if (!$body instanceof DOMElement) {
            return '';
        }
        $out = [];
        foreach ($body->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->localName === 'p') {
                $out[] = self::paragraph($node, $xp, $levels);
            } elseif ($node->localName === 'tbl') {
                $out[] = self::table($node, $xp);
            }
        }
        $md = implode("\n\n", array_filter($out, static fn (string $s): bool => trim($s) !== ''));
        return (string) preg_replace("/\n{3,}/", "\n\n", $md) . "\n";
    }

    /** @return array<string, int> id de estilo → nivel de encabezado */
    private static function headingStyles(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        $xp = new DOMXPath(self::load($xml));
        $xp->registerNamespace('w', self::W);
        $out = [];
        foreach ($xp->query('//w:style[@w:type="paragraph"]') ?: [] as $s) {
            $id = $s instanceof DOMElement ? $s->getAttributeNS(self::W, 'styleId') : '';
            $name = strtolower((string) ($xp->query('w:name/@w:val', $s)->item(0)?->nodeValue ?? ''));
            if ($id !== '' && preg_match('/^heading ([1-6])$/', $name, $m)) {
                $out[$id] = (int) $m[1];
            } elseif ($id !== '' && $name === 'title') {
                $out[$id] = 1;
            }
        }
        return $out;
    }

    /** @param array<string, int> $levels */
    private static function paragraph(DOMElement $p, DOMXPath $xp, array $levels): string
    {
        $text = self::text($p, $xp);
        if (trim($text) === '') {
            return '';
        }
        $style = (string) ($xp->query('w:pPr/w:pStyle/@w:val', $p)->item(0)?->nodeValue ?? '');
        $outline = $xp->query('w:pPr/w:outlineLvl/@w:val', $p)->item(0)?->nodeValue;
        $level = $levels[$style] ?? (is_numeric($outline) && (int) $outline < 6 ? (int) $outline + 1 : 0);
        if ($level > 0) {
            return str_repeat('#', $level) . ' ' . trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        if ($xp->query('w:pPr/w:numPr', $p)->length > 0) {
            $ilvl = (int) ($xp->query('w:pPr/w:numPr/w:ilvl/@w:val', $p)->item(0)?->nodeValue ?? 0);
            return str_repeat('  ', min($ilvl, 5)) . '- ' . trim($text);
        }
        return trim($text);
    }

    private static function text(DOMElement $p, DOMXPath $xp): string
    {
        $out = '';
        foreach ($xp->query('.//w:t | .//w:tab | .//w:br | .//w:cr', $p) ?: [] as $n) {
            $out .= match ($n->localName) {
                't' => (string) $n->textContent,
                'tab' => "\t",
                default => "\n",
            };
        }
        return $out;
    }

    private static function table(DOMElement $tbl, DOMXPath $xp): string
    {
        $rows = [];
        foreach ($xp->query('w:tr', $tbl) ?: [] as $tr) {
            $cells = [];
            foreach ($xp->query('w:tc', $tr) ?: [] as $tc) {
                $parts = [];
                foreach ($xp->query('w:p', $tc) ?: [] as $p) {
                    $parts[] = trim(self::text($p, $xp));
                }
                $cells[] = str_replace('|', '\|', trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts))));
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

    private static function load(string $xml): DOMDocument
    {
        if (stripos($xml, '<!DOCTYPE') !== false) { // Word nunca lo usa: fuera entidades (billion laughs)
            throw new KnowledgeException([t('No es un documento de Word (DOCX).')], 415);
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new KnowledgeException([t('No es un documento de Word (DOCX).')], 415);
        }
        return $doc;
    }
}
