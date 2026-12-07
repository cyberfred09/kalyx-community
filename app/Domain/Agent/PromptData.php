<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

defined('KALYX_ENTRY') || exit;

/**
 * Datos que van al modelo dentro de etiquetas (v3; V3-g, revisión de seguridad M1/B1). Todo lo que
 * llega de fuera (lo que escribe el visitante o el propietario, los documentos de la base de
 * conocimiento, las fichas, los datos del cliente, las páginas que lee el agente de desarrollo…)
 * pasa por strip() antes de meterlo en una etiqueta: así no puede cerrar la suya ni abrir otra y
 * hacerse pasar por un mensaje del visitante, unas instrucciones del propietario o un resultado.
 */
final class PromptData
{
    /** Etiquetas con las que los agentes delimitan los datos. */
    public const TAGS = ['visitor_message', 'knowledge_base_results', 'tool_result', 'owner_instructions', 'excerpt', 'datasheet',
        'owner_message', 'workspace_files'];

    /** @param list<string> $keep etiquetas que el propio código ha puesto dentro (p. ej. excerpt) */
    public static function strip(string $v, array $keep = []): string
    {
        $tags = array_diff(self::TAGS, $keep);
        return preg_replace('#<\s*/?\s*(' . implode('|', $tags) . ')(?=[\s/>])[^>]*>#i', '', $v) ?? '';
    }
}
