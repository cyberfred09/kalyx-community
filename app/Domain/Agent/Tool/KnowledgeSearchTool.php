<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent\Tool;

use Kalyx\Domain\Agent\AgentContext;
use Kalyx\Domain\Ai\ToolSpec;
use Kalyx\Domain\Knowledge\KnowledgeEmbeddings;

defined('KALYX_ENTRY') || exit;

/**
 * knowledge_search: vuelve a buscar en la base de conocimiento con otras palabras. Solo en las
 * colecciones del nivel (nunca en las internas) y solo fragmentos relevantes.
 */
final class KnowledgeSearchTool implements AgentTool
{
    public const LIMIT = 5;

    public function __construct(private readonly KnowledgeEmbeddings $search)
    {
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec('knowledge_search', 'Search the site knowledge base again with different words (synonyms, product names, the visitor\'s language). Returns the relevant excerpts with their link.', [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string', 'maxLength' => 200, 'description' => 'What to look for']],
            'required' => ['query'],
            'additionalProperties' => false,
        ]);
    }

    public function run(array $input, AgentContext $context): array
    {
        return self::excerpts($this->search->search((string) $input['query'], $context->collections(), self::LIMIT)['results'], $context);
    }

    /**
     * Fragmentos relevantes como bloque de datos para el modelo, con su fuente.
     *
     * @param list<array<string, mixed>> $results KnowledgeBase::search()
     * @return array{content: string, sources: list<array{title: string, url: string}>}
     */
    public static function excerpts(array $results, AgentContext $context): array
    {
        $parts = [];
        $sources = [];
        foreach ($results as $r) {
            if (!($r['relevant'] ?? false)) {
                continue;
            }
            $url = ($r['source_url'] ?? null) !== null ? $context->link((string) $r['source_url']) : '';
            $title = (string) $r['title'] . ((string) $r['heading_path'] !== '' ? ' > ' . $r['heading_path'] : '');
            $parts[] = '<excerpt title="' . self::attr($title) . '"' . ($url !== '' ? ' url="' . self::attr($url) . '"' : '') . ">\n" . trim(\Kalyx\Domain\Agent\PromptData::strip((string) $r['content'])) . "\n</excerpt>";
            if ($url !== '' && !in_array($url, array_column($sources, 'url'), true)) {
                $sources[] = ['title' => (string) $r['title'], 'url' => $url];
            }
        }
        return ['content' => $parts === [] ? 'NO_RELEVANT_RESULTS' : implode("\n", $parts), 'sources' => $sources];
    }

    private static function attr(string $v): string
    {
        return str_replace(['"', '<', '>', "\n"], ["'", '‹', '›', ' '], $v);
    }
}
