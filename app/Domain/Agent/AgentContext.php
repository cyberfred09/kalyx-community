<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

defined('KALYX_ENTRY') || exit;

/**
 * Lo que el servidor sabe de un turno y nunca decide el modelo (ADR-0055): nivel, idioma,
 * colecciones permitidas, configuración del nivel y cómo convertir una ruta del sitio en enlace.
 */
final class AgentContext
{
    /** @var \Closure(string): string */
    private readonly \Closure $link;

    /**
     * @param string $locale idioma de la página ('' = el principal del sitio)
     * @param string $language código del idioma para el modelo («es», «en»…)
     * @param array<string, mixed> $config AgentLevels::get()
     * @param callable(string): string $link ruta relativa al sitio («/garantia») → URL
     * @param int|null $conversationId conversación del visitante (null en «Probar como visitante»:
     *     las acciones se muestran, pero no se guardan ni se pueden confirmar)
     * @param int|null $userId cliente de la sesión (nivel 2, V3-e2): lo pone el servidor y las
     *     herramientas customer_* solo leen sus datos; null en el nivel 1 y en la prueba del panel
     */
    public function __construct(
        public readonly int $level,
        public readonly string $locale,
        public readonly string $language,
        public readonly array $config,
        callable $link,
        public readonly ?int $conversationId = null,
        public readonly ?int $userId = null,
    ) {
        $this->link = \Closure::fromCallable($link);
    }

    /** @return list<int> */
    public function collections(): array
    {
        return $this->config['collections'];
    }

    public function link(string $path): string
    {
        return ($this->link)($path);
    }
}
