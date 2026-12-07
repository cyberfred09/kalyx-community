<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Texto de búsqueda normalizado igual al indexar y al buscar (v3, V3-b, ADR-0056): minúsculas,
 * sin acentos y solo letras y números, para que «Envíos» y «envios» coincidan en los tres
 * motores. Los términos de una consulta pierden las palabras vacías y el plural sencillo, y se
 * buscan por prefijo («devoluciones» → «devolucion*»).
 */
final class SearchText
{
    /** Palabras vacías frecuentes (es, en) que no ayudan a encontrar nada. */
    private const STOP = [
        'que', 'qué', 'los', 'las', 'del', 'por', 'para', 'con', 'una', 'uno', 'unos', 'unas', 'como', 'cómo', 'pero', 'mas', 'más', 'sus', 'este', 'esta',
        'esto', 'estos', 'estas', 'ese', 'esa', 'eso', 'hay', 'son', 'ser', 'fue', 'era', 'muy', 'sin', 'sobre', 'entre', 'cual', 'cuál', 'cuando',
        'cuándo', 'donde', 'dónde', 'quien', 'quién', 'tengo', 'tiene', 'tienen', 'puedo', 'puede', 'pueden', 'hacer', 'algo', 'todo', 'todos',
        'the', 'and', 'for', 'are', 'was', 'with', 'what', 'how', 'can', 'you', 'your', 'have', 'has', 'does', 'this', 'that', 'from', 'about',
        'which', 'when', 'where', 'who', 'will', 'would', 'there', 'their', 'they', 'them', 'not', 'but', 'any', 'all', 'our', 'out', 'com', 'www',
    ];
    public const MAX_TERMS = 12;

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($text, \Normalizer::FORM_D);
            $text = is_string($d) ? (string) preg_replace('/\p{Mn}+/u', '', $d) : $text;
        } else {
            $text = strtr($text, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
                'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ú' => 'u', 'ù' => 'u',
                'û' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c', 'ý' => 'y', 'ÿ' => 'y']);
        }
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        return trim($text);
    }

    /** @return list<string> términos de una consulta (sin repetir, como mucho MAX_TERMS) */
    public static function terms(string $query): array
    {
        $stop = array_flip(array_map(static fn (string $w): string => self::normalize($w), self::STOP));
        $out = [];
        foreach (explode(' ', self::normalize($query)) as $w) {
            if (mb_strlen($w) < 3 || isset($stop[$w])) {
                continue;
            }
            $w = self::stem($w);
            $out[$w] = true;
            if (count($out) >= self::MAX_TERMS) {
                break;
            }
        }
        return array_map('strval', array_keys($out)); // «100» como clave pasa a ser entero
    }

    /** Plural sencillo (es/en): «devoluciones» → «devolucion», «productos» → «producto», «boxes» → «box». */
    public static function stem(string $w): string
    {
        $len = mb_strlen($w);
        if ($len > 4 && preg_match('/[^aeiou]es$/u', $w)) {
            return mb_substr($w, 0, $len - 2);
        }
        if ($len > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss')) {
            return mb_substr($w, 0, $len - 1);
        }
        return $w;
    }

    /**
     * Cobertura de los términos en un texto normalizado (0–1): cuántos aparecen como inicio de una
     * palabra, pesados por su longitud (las palabras largas dicen más).
     *
     * @param list<string> $terms
     */
    public static function coverage(array $terms, string $normalized): float
    {
        if ($terms === []) {
            return 0.0;
        }
        $hay = ' ' . $normalized;
        $total = 0.0;
        $found = 0.0;
        foreach ($terms as $t) {
            $w = (float) min(mb_strlen($t), 8);
            $total += $w;
            if (str_contains($hay, ' ' . $t)) {
                $found += $w;
            }
        }
        return $total > 0 ? $found / $total : 0.0;
    }
}
