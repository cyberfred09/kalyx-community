<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Domain\Layout\RenderContext;

defined('KALYX_ENTRY') || exit;

/**
 * Widget del Layout Engine. Sus props se validan con schema() mediante PropsValidator
 * antes de llegar a render(), así que render() recibe siempre props normalizadas.
 * render() debe devolver HTML ya escapado.
 */
interface WidgetInterface
{
    /** Identificador en el AST ("heading"). */
    public function name(): string;

    /** Nombre visible en el panel ("Título"). */
    public function label(): string;

    /**
     * Esquema de props: nombre => definición. Ver PropsValidator para los tipos.
     * También se envía al editor visual para generar el inspector.
     *
     * @return array<string, array<string, mixed>>
     */
    public function schema(): array;

    /** @param array<string, mixed> $props props ya validadas */
    public function render(array $props, RenderContext $context): string;

    /**
     * Declaraciones CSS que el widget aplica a su contenedor, calculadas a partir de
     * sus props (la CSP prohíbe style=""). Solo valores de props ya validadas: enteros,
     * colores, enumerados.
     *
     * @param array<string, mixed> $props
     * @return array<string, string>
     */
    public function declarations(array $props): array;

    /**
     * Grupos de estilo que tienen sentido para este widget (ids de Style::GROUP_IDS). El
     * inspector solo muestra esos: una imagen no tiene tipografía ni viñetas.
     *
     * @return list<string>
     */
    public function styleGroups(): array;

    /**
     * Recursos estáticos de public/assets que necesita el widget en la página.
     *
     * @return array{css?: list<string>, js?: list<string>}
     */
    public function assets(): array;
}
