<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Fuente de las partes reutilizables (cabeceras, pies y sidebars) para el renderizador.
 * La implementación en BD es LayoutPartRepository. Los tests usan una en memoria.
 */
interface PartProvider
{
    /**
     * Parte por id, o la de por defecto de la región si $id es 'default'.
     *
     * @return array{id: int, structure: array<string, mixed>}|null estructura sin validar (el renderizador la valida)
     */
    public function find(string $region, int|string $id): ?array;
}
