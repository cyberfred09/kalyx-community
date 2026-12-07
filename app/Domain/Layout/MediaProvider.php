<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Fuente de los medios referenciados por id en el AST (ADR-0027). La implementación en BD
 * es MediaRepository; sin ella (tests del motor), los ids se aceptan y no se pinta nada.
 */
interface MediaProvider
{
    /**
     * Tipo de cada medio que existe ('image' | 'gif' | 'video').
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function kinds(array $ids): array;

    /**
     * Datos para renderizar: tipo, dimensiones, texto alternativo y derivados públicos.
     *
     * @param list<int> $ids
     * @return array<int, array{kind: string, width: int, height: int, alt: string, title: string,
     *                          variants: list<array{w: int, h: int, path: string, type?: string}>}>
     */
    public function views(array $ids): array;
}
