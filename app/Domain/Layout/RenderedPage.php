<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Resultado del renderizado: HTML del cuerpo, CSS generado (para un <style nonce>)
 * y recursos estáticos que piden los widgets.
 */
final class RenderedPage
{
    /**
     * @param array{css: list<string>, js: list<string>} $assets rutas relativas a public/
     * @param list<array{path: string, message: string}> $warnings nodos omitidos por no ser válidos
     * @param list<string> $frames orígenes https de los incrustados (frame-src de la CSP, ADR-0028)
     * @param bool $personal tiene contenido reservado (C12): el HTML depende de quién lo pide, así que
     *                       no se guarda en cachés compartidas
     * @param bool $reserved la página entera está reservada: fuera de los buscadores
     */
    public function __construct(
        public readonly string $html,
        public readonly string $css,
        public readonly array $assets,
        public readonly array $warnings,
        public readonly array $frames = [],
        public readonly bool $personal = false,
        public readonly bool $reserved = false,
    ) {
    }
}
