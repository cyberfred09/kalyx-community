<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

defined('KALYX_ENTRY') || exit;

/**
 * Vectores de la base de conocimiento (v3, V3-b2) en texto «[0.1,-0.2,…]»: el formato de entrada
 * de pgvector y portable en las copias de seguridad entre motores. Siempre normalizados
 * (longitud 1): la similitud coseno es el producto escalar.
 */
final class Vectors
{
    /** @param list<float> $v */
    public static function encode(array $v): string
    {
        return '[' . implode(',', array_map(static fn (float $x): string => rtrim(rtrim(sprintf('%.6F', $x), '0'), '.') ?: '0', $v)) . ']';
    }

    /** @return list<float> */
    public static function decode(string $text): array
    {
        $inner = trim($text, "[] \n");
        return $inner === '' ? [] : array_map('floatval', explode(',', $inner));
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    public static function dot(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        $sum = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sum += $a[$i] * $b[$i];
        }
        return $sum;
    }
}
