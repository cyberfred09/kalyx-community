<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Parte un documento Markdown en fragmentos (v3, V3-b, ADR-0056): por encabezados, con la ruta
 * de encabezados de cada uno («Garantía > Plazos > Devoluciones»), y las secciones largas en
 * trozos de unas 400–800 fichas por párrafos, con un párrafo de solape. Los «#» dentro de un
 * bloque de código no son encabezados.
 */
final class MarkdownChunker
{
    public const TARGET_CHARS = 2400;   // ≈ 600 fichas
    public const OVERLAP_CHARS = 400;
    public const MAX_CHUNKS = 3000;

    /** @return list<array{heading_path: string, content: string, tokens: int}> */
    public static function chunk(string $markdown): array
    {
        $lines = explode("\n", self::clean($markdown));
        $sections = [];
        $path = [];
        $body = [];
        $fence = null;
        $flush = static function () use (&$sections, &$path, &$body): void {
            $text = trim(implode("\n", $body));
            if ($text !== '') {
                $sections[] = [implode(' > ', array_values(array_filter($path, static fn (string $h): bool => $h !== ''))), $text];
            }
            $body = [];
        };
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $m)) {
                $fence = $fence === null ? $m[1][0] : ($m[1][0] === $fence ? null : $fence);
                $body[] = $line;
                continue;
            }
            $level = 0;
            $title = '';
            if ($fence === null && preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/u', $line, $m)) {
                [$level, $title] = [strlen($m[1]), $m[2]];
            } elseif ($fence === null && trim($line) !== '' && $i + 1 < $count && preg_match('/^\s{0,3}(=+|-+)\s*$/', $lines[$i + 1], $m)
                && ($body === [] || trim((string) end($body)) === '') && !preg_match('/^\s*([-*+]|\d+[.)])\s/', $line)) {
                [$level, $title] = [$m[1][0] === '=' ? 1 : 2, trim($line)]; // encabezado subrayado (setext)
                $i++;
            }
            if ($level > 0) {
                $flush();
                $path = array_slice(array_pad($path, $level - 1, ''), 0, $level - 1);
                $path[] = self::inline($title);
                continue;
            }
            $body[] = $line;
        }
        $flush();
        $out = [];
        foreach ($sections as [$heading, $text]) {
            foreach (self::split($text) as $piece) {
                $out[] = ['heading_path' => mb_substr($heading, 0, 500), 'content' => $piece, 'tokens' => (int) ceil(mb_strlen($piece) / 4)];
                if (count($out) > self::MAX_CHUNKS) {
                    throw new KnowledgeException([t('El documento es demasiado largo (más de {n} fragmentos): divídelo en varios.', ['n' => self::MAX_CHUNKS])]);
                }
            }
        }
        return $out;
    }

    /** Primer título de nivel 1 (o el primero que haya), para dar nombre al documento. */
    public static function title(string $markdown): string
    {
        $fence = false;
        $first = '';
        foreach (explode("\n", self::clean($markdown)) as $line) {
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line)) {
                $fence = !$fence;
            } elseif (!$fence && preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/u', $line, $m)) {
                if ($m[1] === '#') {
                    return self::inline($m[2]);
                }
                $first = $first !== '' ? $first : self::inline($m[2]);
            }
        }
        return $first;
    }

    public static function clean(string $markdown): string
    {
        $markdown = str_starts_with($markdown, "\xEF\xBB\xBF") ? substr($markdown, 3) : $markdown;
        return str_replace(["\r\n", "\r"], "\n", $markdown);
    }

    /** Texto de un encabezado sin el formato en línea más común. */
    private static function inline(string $s): string
    {
        $s = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $s);
        return trim(str_replace(['**', '__', '`'], '', $s));
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        if (mb_strlen($text) <= self::TARGET_CHARS) {
            return [$text];
        }
        $paras = [];
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $p) {
            $p = trim($p);
            while (mb_strlen($p) > self::TARGET_CHARS) { // un párrafo enorme: por frases o, si no, a cuchillo
                $cut = self::cutAt($p, self::TARGET_CHARS);
                $paras[] = trim(mb_substr($p, 0, $cut));
                $p = trim(mb_substr($p, $cut));
            }
            if ($p !== '') {
                $paras[] = $p;
            }
        }
        $out = [];
        $current = '';
        $last = '';
        foreach ($paras as $p) {
            if ($current !== '' && mb_strlen($current) + mb_strlen($p) + 2 > self::TARGET_CHARS) {
                $out[] = $current;
                $current = mb_strlen($last) <= self::OVERLAP_CHARS && $last !== $current ? $last : '';
            }
            $current = $current === '' ? $p : $current . "\n\n" . $p;
            $last = $p;
        }
        if ($current !== '') {
            $out[] = $current; // siempre trae al menos un párrafo nuevo: el solape solo se pone delante de uno
        }
        return $out;
    }

    private static function cutAt(string $p, int $max): int
    {
        $head = mb_substr($p, 0, $max);
        foreach (["\n", '. ', '; ', ', ', ' '] as $sep) {
            $pos = mb_strrpos($head, $sep);
            if ($pos !== false && $pos > $max / 2) {
                return $pos + mb_strlen($sep);
            }
        }
        return $max;
    }
}
