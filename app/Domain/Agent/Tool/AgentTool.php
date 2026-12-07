<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent\Tool;

use Kalyx\Domain\Agent\AgentContext;
use Kalyx\Domain\Ai\ToolSpec;

defined('KALYX_ENTRY') || exit;

/**
 * Herramienta de un asistente (v3, V3-c; ADR-0055): código de KALYX que el modelo puede pedir.
 * Recibe la entrada ya validada con su esquema y el contexto del servidor (nivel, idioma,
 * colecciones): nunca identificadores ni destinos elegidos por el modelo.
 */
interface AgentTool
{
    public function spec(): ToolSpec;

    /**
     * @param array<string, mixed> $input
     * @return array{content: string, sources: list<array{title: string, url: string}>, action?: array<string, mixed>}
     *     action: tarjeta que el visitante confirma con un botón (V3-c2, AgentActions::card())
     */
    public function run(array $input, AgentContext $context): array;
}
