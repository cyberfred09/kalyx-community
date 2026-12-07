<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Texto de un PDF, sin dependencias (v3, V3-b, ADR-0056): objetos y flujos (FlateDecode),
 * flujos de objetos (PDF 1.5), tablas ToUnicode de las fuentes y operadores de texto (Tj, TJ,
 * ', ") página a página, en el orden del árbol de páginas. Las imágenes en línea se saltan.
 *
 * Es un lector «de mejor esfuerzo»: un PDF escaneado (sin texto), protegido o con fuentes sin
 * tabla de caracteres da KnowledgeException con el consejo de convertirlo a Markdown (no hay OCR).
 */
final class PdfText
{
    public const MAX_STREAM = 30 * 1024 * 1024;
    public const MAX_OBJECTS = 200000;

    /** @var array<int, array{dict: string, stream: ?string}> */
    private array $objects = [];
    /** @var array<int, array{map: array<int, string>, width: int}> objeto de fuente → tabla */
    private array $cmaps = [];
    /** @var array<string, int> nombre de fuente → objeto (todo el documento, de respaldo) */
    private array $globalFonts = [];

    private function __construct(private readonly string $pdf)
    {
    }

    /** @return list<string> el texto de cada página */
    public static function pages(string $pdf): array
    {
        if (!str_starts_with($pdf, '%PDF-')) {
            throw new KnowledgeException([t('No es un PDF.')], 415);
        }
        if (self::isEncrypted($pdf)) {
            throw new KnowledgeException([t('El PDF está protegido: quita la protección o conviértelo a Markdown.')], 422);
        }
        $r = new self($pdf);
        $r->readObjects();
        $r->readFonts();
        $out = [];
        foreach ($r->pageOrder() as $page) {
            $out[] = $r->pageText($page);
        }
        $text = implode("\n", $out);
        $letters = (int) preg_match_all('/\p{L}/u', $text);
        $bad = (int) preg_match_all('/[\x{FFFD}\x{0000}-\x{0008}\x{000E}-\x{001F}\x{E000}-\x{F8FF}]/u', $text);
        if ($out === [] || $letters < 20 * max(1, min(count($out), 5)) || $bad > $letters / 10) {
            throw new KnowledgeException([t('No se ha podido sacar el texto de este PDF (¿es un escaneo o usa fuentes sin tabla de caracteres?). Conviértelo a Markdown o a DOCX y súbelo así.')], 422, KnowledgeException::PDF_NO_TEXT);
        }
        return $out;
    }

    /** Número de páginas (aproximado, para estimar el coste de convertirlo con IA). */
    public static function pageCount(string $pdf): int
    {
        if (!str_starts_with($pdf, '%PDF-')) {
            return 0;
        }
        try {
            $r = new self($pdf);
            $r->readObjects();
            $n = count($r->pageOrder());
        } catch (\Throwable) {
            $n = 0;
        }
        if ($n === 0 && preg_match_all('~/Count\s+(\d+)~', $pdf, $m)) {
            $n = max(array_map('intval', $m[1]));
        }
        return max(1, $n);
    }

    public static function isEncrypted(string $pdf): bool
    {
        return (bool) preg_match('~/Encrypt\s+\d+\s+\d+\s+R~', $pdf);
    }

    private function readObjects(): void
    {
        $pdf = $this->pdf;
        $pos = 0;
        $n = 0;
        while ($n++ < self::MAX_OBJECTS && preg_match('/(\d+)\s+(\d+)\s+obj\b/', $pdf, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $num = (int) $m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            $endobj = strpos($pdf, 'endobj', $start);
            if ($endobj === false) {
                break;
            }
            $kw = strpos($pdf, 'stream', $start);
            $stream = null;
            if ($kw !== false && $kw < $endobj && substr($pdf, $kw - 3, 3) !== 'end') {
                $dict = substr($pdf, $start, $kw - $start);
                $dataStart = $kw + 6 + (substr($pdf, $kw + 6, 2) === "\r\n" ? 2 : (in_array($pdf[$kw + 6] ?? '', ["\n", "\r"], true) ? 1 : 0));
                $len = preg_match('~/Length\s+(\d+)(?!\s+\d+\s+R)~', $dict, $lm) ? (int) $lm[1] : -1;
                if ($len >= 0 && preg_match('/^\s*endstream/', substr($pdf, $dataStart + $len, 20))) {
                    $data = substr($pdf, $dataStart, $len);
                } else {
                    $end = strpos($pdf, 'endstream', $dataStart);
                    $data = $end === false ? '' : rtrim(substr($pdf, $dataStart, $end - $dataStart), "\r\n");
                }
                $stream = $data;
                $endobj = strpos($pdf, 'endobj', $dataStart + strlen($data)) ?: $endobj;
            } else {
                $dict = substr($pdf, $start, $endobj - $start);
            }
            $this->objects[$num] = ['dict' => trim($dict), 'stream' => $stream];
            $pos = $endobj + 6;
        }
        // Flujos de objetos (PDF 1.5): objetos comprimidos dentro de otro.
        foreach ($this->objects as $o) {
            if ($o['stream'] === null || !preg_match('~/Type\s*/ObjStm\b~', $o['dict'])) {
                continue;
            }
            $data = $this->decode($o);
            if ($data === null || !preg_match('~/N\s+(\d+)~', $o['dict'], $nm) || !preg_match('~/First\s+(\d+)~', $o['dict'], $fm)) {
                continue;
            }
            $nums = preg_split('/\s+/', trim(substr($data, 0, (int) $fm[1]))) ?: [];
            $pairs = [];
            for ($i = 0; $i + 1 < count($nums) && $i < 2 * (int) $nm[1]; $i += 2) {
                $pairs[] = [(int) $nums[$i], (int) $nums[$i + 1]];
            }
            foreach ($pairs as $k => [$num, $off]) {
                $next = isset($pairs[$k + 1]) ? $pairs[$k + 1][1] : strlen($data) - (int) $fm[1];
                $this->objects[$num] ??= ['dict' => trim(substr($data, (int) $fm[1] + $off, $next - $off)), 'stream' => null];
            }
        }
    }

    /** @param array{dict: string, stream: ?string} $o */
    private function decode(array $o): ?string
    {
        $data = $o['stream'];
        if ($data === null) {
            return null;
        }
        if (!preg_match('~/Filter\s*(\[[^\]]*\]|/\w+)~', $o['dict'], $m)) {
            return $data;
        }
        $filters = preg_match_all('~/(\w+)~', $m[1], $fm) ? $fm[1] : [];
        foreach ($filters as $f) {
            if ($f !== 'FlateDecode' && $f !== 'Fl') {
                return null; // imágenes y filtros raros: no llevan texto
            }
            $out = @gzuncompress($data, self::MAX_STREAM);
            if ($out === false) {
                $out = @gzinflate(substr($data, 2), self::MAX_STREAM);
            }
            if ($out === false) {
                return null;
            }
            $data = $out;
        }
        return $data;
    }

    private function readFonts(): void
    {
        foreach ($this->objects as $num => $o) {
            if (preg_match('~/Type\s*/Font\b~', $o['dict']) && preg_match('~/ToUnicode\s+(\d+)\s+\d+\s+R~', $o['dict'], $m)) {
                $cmap = $this->objects[(int) $m[1]] ?? null;
                $data = $cmap !== null ? $this->decode($cmap) : null;
                if ($data !== null) {
                    $this->cmaps[$num] = self::parseCmap($data);
                }
            }
        }
        foreach ($this->objects as $o) {
            $this->globalFonts = $this->fontNames($o['dict']) + $this->globalFonts;
        }
    }

    /** @return array<string, int> nombres de fuente de un diccionario de recursos (en línea o por referencia) */
    private function fontNames(string $dict): array
    {
        $out = [];
        if (preg_match_all('~/Font\s*<<(.*?)>>~s', $dict, $mm)) {
            foreach ($mm[1] as $inner) {
                if (preg_match_all('~/([^\s/<>\[\]()]+)\s+(\d+)\s+\d+\s+R~', $inner, $pm, PREG_SET_ORDER)) {
                    foreach ($pm as $p) {
                        $out[$p[1]] = (int) $p[2];
                    }
                }
            }
        }
        if (preg_match_all('~/Font\s+(\d+)\s+\d+\s+R~', $dict, $rm)) {
            foreach ($rm[1] as $ref) {
                $inner = $this->objects[(int) $ref]['dict'] ?? '';
                if (preg_match_all('~/([^\s/<>\[\]()]+)\s+(\d+)\s+\d+\s+R~', $inner, $pm, PREG_SET_ORDER)) {
                    foreach ($pm as $p) {
                        $out[$p[1]] = (int) $p[2];
                    }
                }
            }
        }
        return $out;
    }

    /** @return array{map: array<int, string>, width: int} */
    private static function parseCmap(string $data): array
    {
        $map = [];
        $width = preg_match('/begincodespacerange\s*<([0-9A-Fa-f]+)>/', $data, $cm) ? max(1, intdiv(strlen($cm[1]), 2)) : 0;
        $utf = static fn (string $hex): string => (string) mb_convert_encoding((string) hex2bin(strlen($hex) % 2 ? '0' . $hex : $hex), 'UTF-8', 'UTF-16BE');
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $data, $blocks)) {
            foreach ($blocks[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/', $b, $pm, PREG_SET_ORDER);
                foreach ($pm as $p) {
                    $width = $width ?: max(1, intdiv(strlen($p[1]), 2));
                    $map[(int) hexdec($p[1])] = $utf($p[2]);
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $data, $blocks)) {
            foreach ($blocks[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]+>|\[[^\]]*\])/', $b, $pm, PREG_SET_ORDER);
                foreach ($pm as $p) {
                    $width = $width ?: max(1, intdiv(strlen($p[1]), 2));
                    [$lo, $hi] = [(int) hexdec($p[1]), (int) hexdec($p[2])];
                    if ($hi < $lo || $hi - $lo > 65535) {
                        continue;
                    }
                    if ($p[3][0] === '[') {
                        preg_match_all('/<([0-9A-Fa-f]*)>/', $p[3], $dm);
                        foreach ($dm[1] as $i => $d) {
                            $map[$lo + $i] = $utf($d);
                        }
                        continue;
                    }
                    $dst = substr($p[3], 1, -1);
                    $base = (int) hexdec($dst);
                    for ($c = $lo; $c <= $hi; $c++) {
                        $map[$c] = $utf(str_pad(dechex($base + $c - $lo), strlen($dst), '0', STR_PAD_LEFT));
                    }
                }
            }
        }
        return ['map' => $map, 'width' => $width ?: 1];
    }

    /** @return list<int> objetos de las páginas, en orden */
    private function pageOrder(): array
    {
        $root = null;
        foreach ($this->objects as $o) {
            if (preg_match('~/Type\s*/Catalog\b~', $o['dict']) && preg_match('~/Pages\s+(\d+)\s+\d+\s+R~', $o['dict'], $m)) {
                $root = (int) $m[1];
                break;
            }
        }
        $pages = [];
        $seen = [];
        $walk = function (int $num, int $depth) use (&$walk, &$pages, &$seen): void {
            if ($depth > 50 || isset($seen[$num]) || !isset($this->objects[$num])) {
                return;
            }
            $seen[$num] = true;
            $dict = $this->objects[$num]['dict'];
            if (preg_match('~/Kids\s*\[([^\]]*)\]~', $dict, $m)) {
                preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $km);
                foreach ($km[1] as $kid) {
                    $walk((int) $kid, $depth + 1);
                }
            } elseif (preg_match('~/Type\s*/Page\b~', $dict)) {
                $pages[] = $num;
            }
        };
        if ($root !== null) {
            $walk($root, 0);
        }
        if ($pages === []) {
            foreach ($this->objects as $num => $o) {
                if (preg_match('~/Type\s*/Page\b~', $o['dict'])) {
                    $pages[] = $num;
                }
            }
            sort($pages);
        }
        return $pages;
    }

    private function pageText(int $page): string
    {
        $dict = $this->objects[$page]['dict'];
        $fonts = $this->pageFonts($page) + $this->globalFonts;
        $refs = [];
        if (preg_match('~/Contents\s*\[([^\]]*)\]~', $dict, $m) || preg_match('~/Contents\s+(\d+\s+\d+\s+R)~', $dict, $m)) {
            preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $rm);
            foreach ($rm[1] as $r) {
                $o = $this->objects[(int) $r] ?? null;
                if ($o !== null && $o['stream'] === null && preg_match('/^\[(.*)\]$/s', $o['dict'], $am)) { // matriz de flujos por referencia
                    preg_match_all('/(\d+)\s+\d+\s+R/', $am[1], $inner);
                    array_push($refs, ...array_map('intval', $inner[1]));
                } else {
                    $refs[] = (int) $r;
                }
            }
        }
        $content = '';
        foreach ($refs as $r) {
            $o = $this->objects[$r] ?? null;
            $content .= $o !== null ? ($this->decode($o) ?? '') . "\n" : '';
        }
        return $this->contentText($content, $fonts);
    }

    /** @return array<string, int> */
    private function pageFonts(int $num): array
    {
        for ($depth = 0; $depth < 30 && isset($this->objects[$num]); $depth++) {
            $dict = $this->objects[$num]['dict'];
            if (preg_match('~/Resources\s+(\d+)\s+\d+\s+R~', $dict, $m)) {
                return $this->fontNames($this->objects[(int) $m[1]]['dict'] ?? '');
            }
            if (($p = strpos($dict, '/Resources')) !== false) {
                return $this->fontNames(substr($dict, $p));
            }
            if (!preg_match('~/Parent\s+(\d+)\s+\d+\s+R~', $dict, $m)) {
                break;
            }
            $num = (int) $m[1];
        }
        return [];
    }

    /** @param array<string, int> $fonts */
    private function contentText(string $s, array $fonts): string
    {
        $out = '';
        $stack = [];
        $font = '';
        $len = strlen($s);
        $i = 0;
        $emit = function (string $bytes) use (&$out, &$font, $fonts): void {
            $out .= $this->decodeText($bytes, $this->cmaps[$fonts[$font] ?? -1] ?? null);
        };
        $newline = static function () use (&$out): void {
            if ($out !== '' && !str_ends_with($out, "\n")) {
                $out .= "\n";
            }
        };
        while ($i < $len) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;
                continue;
            }
            if ($c === '%') {
                $e = strcspn($s, "\r\n", $i);
                $i += $e;
                continue;
            }
            if ($c === '(') {
                $stack[] = ['s', self::literal($s, $i)];
                continue;
            }
            if ($c === '<' && ($s[$i + 1] ?? '') !== '<') {
                $e = strpos($s, '>', $i);
                $e = $e === false ? $len : $e;
                $hex = (string) preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $i + 1, $e - $i - 1));
                $stack[] = ['s', (string) hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex)];
                $i = $e + 1;
                continue;
            }
            if ($c === '[') {
                $stack[] = ['['];
                $i++;
                continue;
            }
            if ($c === ']') {
                $arr = [];
                while ($stack !== [] && end($stack)[0] !== '[') {
                    array_unshift($arr, array_pop($stack));
                }
                array_pop($stack);
                $stack[] = ['a', $arr];
                $i++;
                continue;
            }
            if ($c === '<' || $c === '>' || $c === '{' || $c === '}') {
                $i += ($c === '<' || $c === '>') && ($s[$i + 1] ?? '') === $c ? 2 : 1;
                continue;
            }
            if ($c === '/') {
                $e = strcspn($s, " \t\r\n\f/[]()<>{}%", $i + 1);
                $stack[] = ['n', substr($s, $i + 1, $e)];
                $i += 1 + $e;
                continue;
            }
            if (preg_match('/\G[+-]?(\d+\.?\d*|\.\d+)/', $s, $m, 0, $i)) {
                $stack[] = ['d', (float) $m[0]];
                $i += strlen($m[0]);
                continue;
            }
            $e = strcspn($s, " \t\r\n\f/[]()<>{}%", $i);
            $op = substr($s, $i, max(1, $e));
            $i += max(1, $e);
            switch ($op) {
                case 'BI': // imagen en línea: hasta «EI»
                    $ei = preg_match('/\sEI(\s|$)/', $s, $em, PREG_OFFSET_CAPTURE, $i) ? $em[0][1] + 3 : $len;
                    $i = $ei;
                    break;
                case 'Tf':
                    foreach ($stack as $t) {
                        if ($t[0] === 'n') {
                            $font = $t[1];
                        }
                    }
                    break;
                case 'Tj':
                    $last = end($stack);
                    if (is_array($last) && $last[0] === 's') {
                        $emit($last[1]);
                    }
                    break;
                case "'":
                case '"':
                    $newline();
                    $last = end($stack);
                    if (is_array($last) && $last[0] === 's') {
                        $emit($last[1]);
                    }
                    break;
                case 'TJ':
                    $last = end($stack);
                    foreach (is_array($last) && $last[0] === 'a' ? $last[1] : [] as $t) {
                        if ($t[0] === 's') {
                            $emit($t[1]);
                        } elseif ($t[0] === 'd' && $t[1] < -180 && !str_ends_with($out, ' ') && !str_ends_with($out, "\n")) {
                            $out .= ' ';
                        }
                    }
                    break;
                case 'Td':
                case 'TD':
                    $nums = array_values(array_filter($stack, static fn (array $t): bool => $t[0] === 'd'));
                    $ty = (float) ($nums[1][1] ?? 0);
                    if (abs($ty) > 0.01) {
                        $newline();
                    } elseif ((float) ($nums[0][1] ?? 0) > 0 && !str_ends_with($out, ' ')) {
                        $out .= ' ';
                    }
                    break;
                case 'T*':
                case 'Tm':
                case 'ET':
                    $newline();
                    break;
            }
            $stack = [];
        }
        $out = (string) preg_replace('/[ \t]+/u', ' ', $out);
        $out = (string) preg_replace('/ *\n */u', "\n", $out);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $out));
    }

    /** Cadena literal «( … )» con escapes y paréntesis anidados; deja $i tras el cierre. */
    private static function literal(string $s, int &$i): string
    {
        $out = '';
        $depth = 0;
        $len = strlen($s);
        for ($i++; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $n = $s[++$i] ?? '';
                if (ctype_digit($n) && $n < '8') {
                    $oct = $n;
                    while (strlen($oct) < 3 && ctype_digit($s[$i + 1] ?? 'x') && ($s[$i + 1]) < '8') {
                        $oct .= $s[++$i];
                    }
                    $out .= chr(octdec($oct) & 0xFF);
                    continue;
                }
                $out .= match ($n) {
                    'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C", "\r", "\n" => '', default => $n,
                };
                if ($n === "\r" && ($s[$i + 1] ?? '') === "\n") {
                    $i++;
                }
                continue;
            }
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                if ($depth-- === 0) {
                    $i++;
                    return $out;
                }
            }
            $out .= $c;
        }
        return $out;
    }

    /** @param array{map: array<int, string>, width: int}|null $cmap */
    private function decodeText(string $bytes, ?array $cmap): string
    {
        if ($cmap === null) {
            return (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $out = '';
        $w = $cmap['width'];
        for ($i = 0, $n = strlen($bytes); $i + $w <= $n; $i += $w) {
            $code = $w === 1 ? ord($bytes[$i]) : (int) hexdec(bin2hex(substr($bytes, $i, $w)));
            $out .= $cmap['map'][$code] ?? '';
        }
        return $out;
    }
}
