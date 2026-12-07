<?php
declare(strict_types=1);

namespace Kalyx\Domain\Knowledge;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Ai\AiCatalog;
use Kalyx\Domain\Ai\AiException;
use Kalyx\Domain\Ai\AiService;
use Kalyx\Domain\Ai\UseClient;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Búsqueda por significado (v3, V3-b2, ADR-0056 R3), opcional: con el uso «knowledge_embed»
 * asignado a una conexión de OpenAI u Ollama, cada fragmento tiene su vector (kb_embeddings) y
 * cada pregunta el suyo. Se calculan en segundo plano (tarea knowledge.embeddings, «Calcular
 * ahora» o php kalyx knowledge:embed). Sin el uso, la búsqueda sigue siendo de texto completo.
 */
final class KnowledgeEmbeddings
{
    public const USE = 'knowledge_embed';
    public const BATCH = 32;
    public const DEFAULT_MIN_SIMILARITY = 0.5;
    private const SETTING = 'knowledge.min_similarity';
    /** Texto de cada fragmento que se envía (≈ 8000 fichas como mucho en OpenAI). */
    private const MAX_CHARS = 12000;

    public function __construct(
        private readonly Connection $db,
        private readonly KnowledgeBase $kb,
        private readonly AiService $ai,
        private readonly SiteSettings $settings,
        private readonly AuditTrail $audit,
    ) {
    }

    /** @return array{client: UseClient, connection: string, model: string}|null */
    private function client(?int $userId = null): ?array
    {
        try {
            $use = $this->ai->forUse(self::USE, $userId);
        } catch (AiException) {
            return null;
        }
        $model = $use !== null ? $use['client']->embedModel() : null;
        return $use === null || $model === null ? null : ['client' => $use['client'], 'connection' => $use['name'], 'model' => $model];
    }

    /** @return array{available: bool, connection: string, model: string, chunks: int, done: int, pending: int, min_similarity: float, sql: bool, unsupported: array{name: string, provider: string}|null} */
    public function status(): array
    {
        $c = $this->client();
        $chunks = (int) $this->db->scalar('SELECT COUNT(*) FROM kb_chunks');
        $done = $c === null ? 0 : (int) $this->db->scalar('SELECT COUNT(*) FROM kb_embeddings WHERE model = ?', [$c['model']]);
        return ['available' => $c !== null, 'connection' => $c['connection'] ?? '', 'model' => $c['model'] ?? '', 'chunks' => $chunks, 'done' => $done,
            'pending' => max(0, $chunks - $done), 'min_similarity' => $this->minSimilarity(), 'sql' => $this->db->driver()->vectorIndex($this->db),
            // Asignado a una conexión que no da embeddings (p. ej. Claude): se explica en el panel.
            'unsupported' => $c === null && ($a = $this->ai->assigned(self::USE)) !== null && !AiService::supports(self::USE, $a['provider'])
                ? ['name' => $a['name'], 'provider' => AiCatalog::PROVIDERS[$a['provider']]['label'] ?? $a['provider']] : null];
    }

    public function minSimilarity(): float
    {
        $v = $this->settings->get(self::SETTING);
        return is_numeric($v) ? max(0.0, min(1.0, (float) $v)) : self::DEFAULT_MIN_SIMILARITY;
    }

    /** @param array<string, mixed> $actor */
    public function setMinSimilarity(array $actor, mixed $value, string $ip, string $ua): void
    {
        $v = is_string($value) ? str_replace(',', '.', trim($value)) : $value;
        if (!is_numeric($v) || (float) $v < 0.1 || (float) $v > 0.95) {
            throw new KnowledgeException([t('La similitud mínima debe estar entre 0,10 y 0,95.')]);
        }
        $actorId = isset($actor['id']) ? (int) $actor['id'] : null;
        $this->db->transaction(function () use ($v, $actorId, $ip, $ua): void {
            $this->settings->set(self::SETTING, round((float) $v, 2), $actorId);
            $this->audit->record($actorId, 'knowledge.similarity_changed', 'site_settings', self::SETTING, ['value' => round((float) $v, 2)], $ip, $ua);
        });
    }

    /**
     * Calcula los vectores que faltan (los fragmentos nuevos o reescritos tienen otro id). Si
     * cambió el modelo, primero se borran los del anterior.
     *
     * @return array{done: int, pending: int, error: string|null}
     */
    public function run(int $max = 2000, ?int $userId = null): array
    {
        $c = $this->client($userId);
        if ($c === null) {
            return ['done' => 0, 'pending' => 0, 'error' => null];
        }
        $this->db->execute('DELETE FROM kb_embeddings WHERE model <> ?', [$c['model']]);
        $done = 0;
        $error = null;
        while ($done < $max) {
            $rows = $this->db->select('SELECT c.id, c.collection_id, c.heading_path, c.content, d.title FROM kb_chunks c
                JOIN kb_documents d ON d.id = c.document_id LEFT JOIN kb_embeddings e ON e.chunk_id = c.id
                WHERE e.chunk_id IS NULL ORDER BY c.id LIMIT ' . min(self::BATCH, $max - $done));
            if ($rows === []) {
                break;
            }
            $texts = array_map(static fn (array $r): string => mb_substr(trim($r['title'] . ($r['heading_path'] !== '' ? ' > ' . $r['heading_path'] : '') . "\n\n" . $r['content']), 0, self::MAX_CHARS), $rows);
            try {
                $vectors = $c['client']->embed($texts)['vectors'];
            } catch (AiException $e) {
                $error = $e->getMessage();
                break;
            }
            foreach ($rows as $i => $r) {
                // El fragmento puede haberse borrado mientras tanto (reindexado): se ignora.
                if ($this->db->selectOne('SELECT id FROM kb_chunks WHERE id = ?', [(int) $r['id']]) === null) {
                    continue;
                }
                $this->db->execute('DELETE FROM kb_embeddings WHERE chunk_id = ?', [(int) $r['id']]);
                $this->db->insert('kb_embeddings', ['chunk_id' => (int) $r['id'], 'collection_id' => (int) $r['collection_id'], 'model' => $c['model'],
                    'content_sha' => hash('sha256', $texts[$i]), 'vec' => Vectors::encode($vectors[$i])], 'chunk_id');
            }
            $done += count($rows);
        }
        $pending = (int) $this->db->scalar('SELECT COUNT(*) FROM kb_chunks c LEFT JOIN kb_embeddings e ON e.chunk_id = c.id WHERE e.chunk_id IS NULL');
        return ['done' => $done, 'pending' => $pending, 'error' => $error];
    }

    /**
     * Búsqueda híbrida: texto completo y, si hay embeddings, vecinos por significado. Si el
     * proveedor falla, se responde solo con el texto completo (y se dice por qué).
     *
     * @param list<int>|null $collectionIds
     * @return array{terms: list<string>, results: list<array<string, mixed>>, semantic: bool, error: string|null}
     */
    public function search(string $query, ?array $collectionIds = null, int $limit = 5, ?int $userId = null): array
    {
        $c = $this->client($userId);
        $vector = null;
        $error = null;
        if ($c !== null && trim($query) !== '' && (int) $this->db->scalar('SELECT COUNT(*) FROM kb_embeddings WHERE model = ?', [$c['model']]) > 0) {
            try {
                $vector = $c['client']->embed([mb_substr($query, 0, 2000)])['vectors'][0];
            } catch (AiException $e) {
                $error = $e->getMessage();
            }
        }
        $result = $this->kb->search($query, $collectionIds, $limit, $vector, $c['model'] ?? null, $this->minSimilarity());
        return $result + ['semantic' => $vector !== null, 'error' => $error];
    }
}
