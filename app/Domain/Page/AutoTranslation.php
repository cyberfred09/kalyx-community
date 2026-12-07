<?php
declare(strict_types=1);

namespace Kalyx\Domain\Page;

use Kalyx\Core\Modules\ModuleRegistry;

defined('KALYX_ENTRY') || exit;

/**
 * Punto de enganche de la traducción automática: el módulo la ofrece al arrancar y el núcleo la
 * usa solo si ese módulo está activo.
 */
final class AutoTranslation
{
    private ?string $module = null;
    /** @var (\Closure(): AutoTranslator)|null */
    private ?\Closure $factory = null;

    public function __construct(private readonly ModuleRegistry $modules)
    {
    }

    /** @param \Closure(): AutoTranslator $factory */
    public function provide(string $module, \Closure $factory): void
    {
        $this->module = $module;
        $this->factory = $factory;
    }

    public function get(): ?AutoTranslator
    {
        return $this->factory !== null && $this->module !== null && $this->modules->isActive($this->module) ? ($this->factory)() : null;
    }
}
