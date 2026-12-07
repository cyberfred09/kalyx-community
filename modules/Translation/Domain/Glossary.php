<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

defined('KALYX_ENTRY') || exit;

/**
 * Glosario (A8): términos que no se traducen («KALYX») o que se traducen siempre igual
 * («Carrito | en: Cart | pt-BR: Carrinho»). Antes de enviar, cada término se sustituye por su
 * forma final dentro de <span class="notranslate" translate="no">, que DeepL, Microsoft y los
 * modelos de IA respetan, y HtmlText no envía (MyMemory). Después se quita la marca.
 */
final class Glossary
{
    public const MAX_TERMS = 200;
    private const OPEN = '<span class="notranslate" translate="no">';

    /** @param list<array{term: string, fixed: array<string, string>}> $terms */
    public function __construct(private readonly array $terms)
    {
    }

    /**
     * Una línea por término: «término» o «término | en: traducción | pt-BR: tradução».
     *
     * @return array{0: list<array{term: string, fixed: array<string, string>}>, 1: list<string>} términos y errores
     */
    public static function parse(string $text): array
    {
        $terms = [];
        $errors = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $term = array_shift($parts);
            $fixed = [];
            foreach ($parts as $p) {
                if (preg_match('/^([a-z]{2,3}(?:-[A-Z]{2})?)\s*:\s*(.+)$/u', $p, $m)) {
                    $fixed[$m[1]] = mb_substr($m[2], 0, 100);
                } else {
                    $errors[] = t('Línea {n} del glosario: «{texto}» no tiene la forma «en: traducción».', ['n' => $n + 1, 'texto' => mb_substr($p, 0, 40)]);
                }
            }
            if ($term === '' || mb_strlen($term) > 100 || preg_match('/[<>]/', $term . implode('', $fixed))) {
                $errors[] = t('Línea {n} del glosario: término vacío, demasiado largo o con < >.', ['n' => $n + 1]);
                continue;
            }
            $terms[] = ['term' => $term, 'fixed' => $fixed];
        }
        if (count($terms) > self::MAX_TERMS) {
            $errors[] = t('El glosario admite como mucho {n} términos.', ['n' => self::MAX_TERMS]);
        }
        return [array_slice($terms, 0, self::MAX_TERMS), $errors];
    }

    /** @param list<array{term: string, fixed: array<string, string>}> $terms */
    public static function format(array $terms): string
    {
        return implode("\n", array_map(static fn (array $t): string => $t['term'] . implode('', array_map(
            static fn (string $lang, string $text): string => ' | ' . $lang . ': ' . $text, array_keys($t['fixed']), $t['fixed'])), $terms));
    }

    public function isEmpty(): bool
    {
        return $this->terms === [];
    }

    /**
     * Marca los términos. Un texto plano pasa a HTML (escapado) para poder llevar la marca.
     *
     * @param list<array{text: string, html: bool}> $items
     * @return list<array{text: string, html: bool}>
     */
    public function protect(array $items, string $to): array
    {
        if ($this->terms === []) {
            return $items;
        }
        // Los términos más largos primero: «KALYX CMS» antes que «KALYX».
        $terms = $this->terms;
        usort($terms, static fn (array $a, array $b): int => mb_strlen($b['term']) <=> mb_strlen($a['term']));
        $pattern = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(static fn (array $t): string => preg_quote(htmlspecialchars($t['term'], ENT_NOQUOTES | ENT_HTML5, 'UTF-8'), '/'), $terms)) . ')(?![\p{L}\p{N}])/u';
        $final = [];
        foreach ($terms as $t) {
            $final[htmlspecialchars($t['term'], ENT_NOQUOTES | ENT_HTML5, 'UTF-8')] = htmlspecialchars($t['fixed'][$to] ?? $t['term'], ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        }
        return array_map(static function (array $item) use ($pattern, $final): array {
            $html = $item['html'] ? $item['text'] : htmlspecialchars($item['text'], ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
            // Solo en el texto, nunca dentro de una etiqueta (atributos, enlaces).
            $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
            foreach ($parts as $i => $p) {
                if ($p !== '' && $p[0] !== '<') {
                    $parts[$i] = (string) preg_replace_callback($pattern, static fn (array $m): string => self::OPEN . $final[$m[1]] . '</span>', $p);
                }
            }
            $out = implode('', $parts);
            return ['text' => $out, 'html' => $item['html'] || $out !== $html ? true : false, 'plain' => !$item['html'] && $out !== $html];
        }, $items);
    }

    /**
     * Quita las marcas; los que eran texto plano vuelven a texto plano.
     *
     * @param list<array{text: string, html: bool, plain?: bool}> $protected
     * @param list<string> $translated
     * @return list<string>
     */
    public static function restore(array $protected, array $translated): array
    {
        foreach ($translated as $i => $text) {
            $text = (string) preg_replace('/<span\b[^>]*\bnotranslate\b[^>]*>(.*?)<\/span>/su', '$1', $text);
            if ($protected[$i]['plain'] ?? false) {
                $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $translated[$i] = $text;
        }
        return $translated;
    }
}
