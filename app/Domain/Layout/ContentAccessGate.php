<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

use Kalyx\Core\Modules\ModuleRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Punto de enganche del contenido reservado (C12): el módulo de membresías ofrece su ContentAccess
 * al arrancar y el núcleo lo usa solo si el módulo está activo. Sin él, NoMembersAccess.
 */
final class ContentAccessGate
{
    private ?string $module = null;
    /** @var (\Closure(string|null): ContentAccess)|null */
    private ?\Closure $factory = null;
    /** @var (\Closure(): array<string, string>)|null */
    private ?\Closure $simulations = null;

    public function __construct(private readonly ModuleRegistry $modules)
    {
    }

    /**
     * @param \Closure(string|null): ContentAccess $factory recibe la simulación de la vista previa o null (quien visita)
     * @param \Closure(): array<string, string> $simulations opciones de «Ver como…» (valor => etiqueta)
     */
    public function provide(string $module, \Closure $factory, \Closure $simulations): void
    {
        $this->module = $module;
        $this->factory = $factory;
        $this->simulations = $simulations;
    }

    /** @return array<string, string> opciones de «Ver como…» de la vista previa (vacío sin el módulo) */
    public function simulations(): array
    {
        return $this->active() && $this->simulations !== null ? ($this->simulations)() : [];
    }

    public function active(): bool
    {
        return $this->factory !== null && $this->module !== null && $this->modules->isActive($this->module);
    }

    /**
     * @param string|null $simulate vista previa del panel: 'visitor', 'non_member', 'member' o
     *                    'plan:ID'; null = la persona que visita (su sesión)
     */
    public function access(?string $simulate = null): ContentAccess
    {
        return $this->active() ? ($this->factory)($simulate) : new NoMembersAccess();
    }
}
