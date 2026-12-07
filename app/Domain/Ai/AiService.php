<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\HttpsClient;
use Kalyx\Core\Modules\ModuleRegistry;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Crypto;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Conexiones de IA del núcleo y sus usos (ADR-0045, IA1–IA3, IA6, IA8).
 *
 * - Una conexión: nombre, proveedor y modelo de AiCatalog, clave cifrada con Crypto. La clave no
 *   sale nunca de aquí salvo hacia su proveedor: ni al panel, ni a la auditoría.
 * - Un uso (translation, agent_l1…) lo declara el núcleo o un módulo; tiene como mucho una
 *   conexión. Los usos «Próximamente» no se pueden asignar.
 * - forUse(): el cliente listo para la funcionalidad que lo pide, o null.
 */
final class AiService
{
    /**
     * Usos del núcleo para los agentes por niveles de la v3 (ADR-0055): se muestran como
     * «Próximamente» hasta que llega cada nivel (V3-c, V3-e y V3-f).
     */
    public const CORE_USES = [
        'knowledge_convert' => [/* @t */ 'Conversión de documentos con IA', /* @t */ 'Convierte a Markdown los PDF escaneados o que no se leen bien, solo cuando alguien lo pide en la base de conocimiento. Envía el documento al proveedor y gasta fichas. Necesita una conexión de Claude.', true],
        'ocr' => [/* @t */ 'Lectura de imágenes y documentos (OCR)', /* @t */ 'Lee con el modelo de visión las imágenes y los PDF escaneados: en la base de conocimiento, para sugerir el texto alternativo de las imágenes de la biblioteca y en los adjuntos de los tickets. Solo cuando alguien lo pide, tras ver el coste. Claude, OpenAI, Gemini, OpenRouter u Ollama con un modelo de visión (los PDF, solo Claude, OpenAI u OpenRouter).', true],
        'transcription' => [/* @t */ 'Dictado por voz (audio a texto)', /* @t */ 'Botón de micrófono en el asistente del sitio, en «Mi cuenta → Asistente» y en el agente de desarrollo: el audio (hasta 60 segundos) se pasa a texto y no se guarda. OpenAI, Gemini u OpenRouter (Claude no admite audio).', true],
        'knowledge_embed' => [/* @t */ 'Búsqueda por significado (embeddings)', /* @t */ 'Calcula los vectores de la base de conocimiento y de cada pregunta para encontrar respuestas aunque no compartan palabras. Opcional y muy barato: OpenAI (text-embedding-3-small) u Ollama (bge-m3, gratis en tu servidor).', true],
        'agent_l1' => [/* @t */ 'Asistente de atención (nivel 1)', /* @t */ 'Responde a cualquier visitante con la base de conocimiento. Es público: conviene una clave propia y un tope diario.', true],
        'agent_l2' => [/* @t */ 'Asistente de clientes (nivel 2)', /* @t */ 'Para clientes con sesión: sus pedidos, envíos, descargas y tickets, además de lo del nivel 1.', true],
        'agent_l3' => [/* @t */ 'Agente de desarrollo (nivel 3)', /* @t */ 'Solo para el propietario del sitio: prepara partes y páginas que el propietario revisa y aprueba con su 2FA. Se activa en el archivo de configuración.', true],
    ];
    /** Usos que no trae la edición Community (ADR-0059): uso => parte de Edition. */
    private const USE_FEATURES = ['knowledge_convert' => 'ai_convert', 'ocr' => 'ocr', 'transcription' => 'voice', 'agent_l2' => 'commerce', 'agent_l3' => 'developer'];
    private const LEGACY = 'translation.config';

    /**
     * Usos que solo funcionan con ciertos proveedores: los PDF se convierten con el bloque
     * «document» de Claude y los embeddings solo los dan OpenAI y Ollama en KALYX.
     */
    public const USE_PROVIDERS = ['knowledge_convert' => ['anthropic'], 'knowledge_embed' => ['openai', 'ollama'], 'transcription' => ['openai', 'gemini', 'openrouter']];

    public function __construct(
        private readonly Connection $db,
        private readonly Crypto $crypto,
        private readonly AuditTrail $audit,
        private readonly SiteSettings $settings,
        private readonly ModuleRegistry $modules,
        private readonly ?HttpsClient $http = null,
        private readonly ?RateLimiter $limiter = null,
        private readonly ?string $ollamaOrigin = null,
    ) {
    }

    /**
     * Proveedores que se pueden elegir para una conexión nueva: Ollama solo si su dirección está
     * en config/app.php.
     *
     * @return array<string, array<string, mixed>>
     */
    public function providers(): array
    {
        return array_filter(AiCatalog::PROVIDERS, fn (array $p, string $k): bool => $k !== 'ollama' || $this->ollamaOrigin !== null, ARRAY_FILTER_USE_BOTH);
    }

    /** ¿Funciona el uso con este proveedor? */
    public static function supports(string $useKey, string $provider): bool
    {
        return !isset(self::USE_PROVIDERS[$useKey]) || in_array($provider, self::USE_PROVIDERS[$useKey], true);
    }

    /**
     * Conexión asignada a un uso aunque no lo admita su proveedor (asignada antes de existir la
     * restricción): para explicarlo en el panel.
     *
     * @return array{name: string, provider: string}|null
     */
    public function assigned(string $useKey): ?array
    {
        $row = $this->db->selectOne('SELECT c.name, c.provider FROM ai_uses u JOIN ai_connections c ON c.id = u.connection_id WHERE u.use_key = ?', [$useKey]);
        return $row === null ? null : ['name' => (string) $row['name'], 'provider' => (string) $row['provider']];
    }

    /** @return array<string, array{label: string, description: string, available: bool}> */
    public function uses(): array
    {
        $out = [];
        foreach ($this->modules->aiUses() as $key => [$label, $description]) {
            $out[$key] = ['label' => $label, 'description' => $description, 'available' => true];
        }
        foreach (self::CORE_USES as $key => [$label, $description, $available]) {
            if (!\Kalyx\Core\Edition::has(self::USE_FEATURES[$key] ?? '')) {
                continue;
            }
            $out[$key] ??= ['label' => $label, 'description' => $description, 'available' => $available];
        }
        return $out;
    }

    /**
     * Conexiones para el panel: sin la clave (solo si hay una).
     *
     * @return list<array{id: int, name: string, provider: string, model: string, is_active: bool, has_key: bool, uses: list<string>}>
     */
    public function connections(): array
    {
        $uses = [];
        foreach ($this->db->select('SELECT use_key, connection_id FROM ai_uses') as $u) {
            $uses[(int) $u['connection_id']][] = (string) $u['use_key'];
        }
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'provider' => (string) $r['provider'], 'model' => (string) $r['model'],
            'is_active' => (bool) $r['is_active'], 'has_key' => (string) $r['api_key_encrypted'] !== '', 'uses' => $uses[(int) $r['id']] ?? [],
        ], $this->db->select('SELECT id, name, provider, model, is_active, api_key_encrypted FROM ai_connections ORDER BY id'));
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input name, provider, model, api_key, uses
     * @return list<string> errores
     */
    public function create(array $actor, array $input, string $ip, string $ua): array
    {
        $provider = (string) ($input['provider'] ?? '');
        $errors = $this->validate($input, $provider, true);
        if ($errors !== []) {
            return $errors;
        }
        $this->db->transaction(function () use ($actor, $input, $provider, $ip, $ua): void {
            $id = (int) $this->db->insert('ai_connections', [
                'name' => trim((string) $input['name']), 'provider' => $provider, 'model' => (string) $input['model'],
                'api_key_encrypted' => trim((string) ($input['api_key'] ?? '')) === '' ? '' : $this->crypto->encrypt(trim((string) $input['api_key'])), 'created_by' => isset($actor['id']) ? (int) $actor['id'] : null,
            ]);
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'ai.connection_created', 'ai_connection', (string) $id,
                ['name' => trim((string) $input['name']), 'provider' => $provider, 'model' => (string) $input['model']], $ip, $ua);
            $this->assignUses($actor, $id, $input['uses'] ?? [], $ip, $ua);
        });
        return [];
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input name, model, api_key (vacía = no cambia), is_active, uses
     * @return list<string> errores
     */
    public function update(array $actor, int $id, array $input, string $ip, string $ua): array
    {
        $row = $this->db->selectOne('SELECT id, name, provider, model, is_active FROM ai_connections WHERE id = ?', [$id]);
        if ($row === null) {
            return [t('La conexión no existe.')];
        }
        $errors = $this->validate($input, (string) $row['provider'], false);
        if ($errors !== []) {
            return $errors;
        }
        $this->db->transaction(function () use ($actor, $id, $row, $input, $ip, $ua): void {
            $name = trim((string) $input['name']);
            $active = ($input['is_active'] ?? '') === '1';
            $key = trim((string) ($input['api_key'] ?? ''));
            $this->db->execute('UPDATE ai_connections SET name = ?, model = ?, is_active = ' . ($active ? 'TRUE' : 'FALSE') . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                [$name, (string) $input['model'], $id]);
            if ($key !== '') {
                $this->db->execute('UPDATE ai_connections SET api_key_encrypted = ? WHERE id = ?', [$this->crypto->encrypt($key), $id]);
            }
            $diff = [];
            foreach (['name' => $name, 'model' => (string) $input['model']] as $k => $v) {
                if ((string) $row[$k] !== $v) {
                    $diff[$k] = [(string) $row[$k], $v];
                }
            }
            if ((bool) $row['is_active'] !== $active) {
                $diff['is_active'] = [(bool) $row['is_active'], $active];
            }
            if ($key !== '') {
                $diff['api_key'] = 'changed'; // nunca la clave
            }
            if ($diff !== []) {
                $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'ai.connection_updated', 'ai_connection', (string) $id, $diff, $ip, $ua);
            }
            $this->assignUses($actor, $id, $input['uses'] ?? [], $ip, $ua);
        });
        return [];
    }

    /** @param array<string, mixed> $actor */
    public function delete(array $actor, int $id, string $ip, string $ua): void
    {
        $row = $this->db->selectOne('SELECT name FROM ai_connections WHERE id = ?', [$id]);
        if ($row === null) {
            return;
        }
        $this->db->transaction(function () use ($actor, $id, $row, $ip, $ua): void {
            $uses = array_map(static fn (array $u): string => (string) $u['use_key'], $this->db->select('SELECT use_key FROM ai_uses WHERE connection_id = ?', [$id]));
            $this->db->execute('DELETE FROM ai_uses WHERE connection_id = ?', [$id]);
            $this->db->execute('DELETE FROM ai_connections WHERE id = ?', [$id]);
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'ai.connection_deleted', 'ai_connection', (string) $id, ['name' => (string) $row['name'], 'uses' => $uses], $ip, $ua);
        });
    }

    /** Comprueba la clave y la conexión con una petición mínima. @throws AiException */
    public function test(int $id): void
    {
        $client = $this->client($id) ?? throw new AiException(t('La conexión no existe.'));
        $result = $client->complete('Reply with the single word OK.', 'OK');
        if (trim($result->text) === '') {
            throw new AiException(t('Respuesta inesperada de {proveedor}.', ['proveedor' => $client->label()]));
        }
    }

    /**
     * La conexión asignada a un uso, si está activa y el uso existe. El cliente aplica los
     * límites del uso y registra el consumo (IA5); $userId, para el límite por hora y usuario.
     *
     * @return array{id: int, name: string, provider: string, model: string, client: UseClient}|null
     */
    public function forUse(string $useKey, ?int $userId = null): ?array
    {
        $this->importLegacy();
        $use = $this->uses()[$useKey] ?? null;
        if (!($use['available'] ?? false)) {
            return null;
        }
        $row = $this->db->selectOne('SELECT c.id, c.name, c.provider, c.model, u.hourly_limit, u.daily_limit FROM ai_uses u JOIN ai_connections c ON c.id = u.connection_id WHERE u.use_key = ? AND c.is_active = TRUE', [$useKey]);
        $client = $row !== null ? $this->client((int) $row['id']) : null;
        if ($row === null || $client === null) {
            return null;
        }
        $limit = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'provider' => (string) $row['provider'], 'model' => (string) $row['model'],
            'client' => new UseClient($client, $this->db, $this->limiter ?? new RateLimiter(KALYX_ROOT . '/storage/cache/ratelimit'), $useKey, (int) $row['id'],
                $limit($row['hourly_limit']), $limit($row['daily_limit']), $use['label'], $userId)];
    }

    /**
     * Límites de un uso (null = sin límite). Solo usos disponibles con conexión.
     *
     * @param array<string, mixed> $actor
     * @return list<string> errores
     */
    public function setLimits(array $actor, string $useKey, mixed $hourly, mixed $daily, string $ip, string $ua): array
    {
        $parse = static function (mixed $v): int|false|null {
            $v = trim((string) $v);
            return $v === '' ? null : (ctype_digit($v) && (int) $v > 0 && (int) $v <= 1_000_000 ? (int) $v : false);
        };
        [$h, $d] = [$parse($hourly), $parse($daily)];
        if ($h === false || $d === false) {
            return [t('Los límites deben ser números enteros positivos (o vacíos, sin límite).')];
        }
        $row = $this->db->selectOne('SELECT hourly_limit, daily_limit FROM ai_uses WHERE use_key = ?', [$useKey]);
        if ($row === null || !($this->uses()[$useKey]['available'] ?? false)) {
            return [t('Ese uso no tiene conexión.')];
        }
        $old = [$row['hourly_limit'] === null ? null : (int) $row['hourly_limit'], $row['daily_limit'] === null ? null : (int) $row['daily_limit']];
        if ($old !== [$h, $d]) {
            $this->db->transaction(function () use ($actor, $useKey, $h, $d, $old, $ip, $ua): void {
                $this->db->execute('UPDATE ai_uses SET hourly_limit = ?, daily_limit = ? WHERE use_key = ?', [$h, $d, $useKey]);
                $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'ai.limits_changed', 'ai_uses', $useKey,
                    ['hourly_limit' => [$old[0], $h], 'daily_limit' => [$old[1], $d]], $ip, $ua);
            });
        }
        return [];
    }

    /**
     * Consumo para el panel (IA5): por día de los últimos $days días y por uso y conexión, con
     * coste orientativo según el modelo actual de la conexión (null si no se conoce su precio).
     *
     * @return array{rows: list<array{use_key: string, connection: string, requests: int, input_tokens: int, output_tokens: int, cost: float|null}>, today: int, month: int, cost: float|null, days: int}
     */
    public function usage(int $days = 30): array
    {
        $since = gmdate('Y-m-d', time() - ($days - 1) * 86400);
        $rows = [];
        $total = 0.0;
        $known = true;
        foreach ($this->db->select('SELECT d.use_key, d.connection_id, c.name, c.provider, c.model, SUM(d.requests) AS requests, SUM(d.input_tokens) AS input_tokens, SUM(d.output_tokens) AS output_tokens
            FROM ai_usage_daily d JOIN ai_connections c ON c.id = d.connection_id WHERE d.day >= ? GROUP BY d.use_key, d.connection_id, c.name, c.provider, c.model ORDER BY d.use_key, c.name', [$since]) as $r) {
            $price = AiCatalog::PROVIDERS[(string) $r['provider']]['models'][(string) $r['model']] ?? null;
            $cost = $price !== null && $price[1] !== null && $price[2] !== null ? ((int) $r['input_tokens'] * $price[1] + (int) $r['output_tokens'] * $price[2]) / 1_000_000 : null;
            $known = $known && $cost !== null;
            $total += $cost ?? 0.0;
            $rows[] = ['use_key' => (string) $r['use_key'], 'connection' => (string) $r['name'], 'requests' => (int) $r['requests'],
                'input_tokens' => (int) $r['input_tokens'], 'output_tokens' => (int) $r['output_tokens'], 'cost' => $cost];
        }
        $sum = fn (string $from): int => (int) $this->db->scalar('SELECT COALESCE(SUM(requests), 0) FROM ai_usage_daily WHERE day >= ?', [$from]);
        return ['rows' => $rows, 'today' => $sum(gmdate('Y-m-d')), 'month' => $sum(gmdate('Y-m-01')), 'cost' => $rows === [] ? 0.0 : ($known ? $total : null), 'days' => $days];
    }

    /** @return array<string, array{hourly_limit: int|null, daily_limit: int|null}> uso => límites (solo los que tienen conexión) */
    public function limits(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT use_key, hourly_limit, daily_limit FROM ai_uses') as $r) {
            $out[(string) $r['use_key']] = ['hourly_limit' => $r['hourly_limit'] === null ? null : (int) $r['hourly_limit'], 'daily_limit' => $r['daily_limit'] === null ? null : (int) $r['daily_limit']];
        }
        return $out;
    }

    private function client(int $id): ?ChatClient
    {
        $row = $this->db->selectOne('SELECT provider, model, api_key_encrypted FROM ai_connections WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        try {
            $key = (string) $row['api_key_encrypted'] === '' ? '' : $this->crypto->decrypt((string) $row['api_key_encrypted']);
        } catch (\Throwable) {
            throw new AiException(t('No se puede leer la clave de esta conexión (¿cambió la clave de la aplicación?): vuelve a escribirla.'));
        }
        $http = $this->http ?? new HttpsClient(AiCatalog::hosts(), $this->ollamaOrigin !== null ? [$this->ollamaOrigin] : []);
        return ChatClient::for((string) $row['provider'], $http, $key, (string) $row['model'], (string) $this->ollamaOrigin);
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private function validate(array $input, string $provider, bool $new): array
    {
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = t('El nombre es obligatorio (máx. 100 caracteres).');
        }
        if (!isset(($new ? $this->providers() : AiCatalog::PROVIDERS)[$provider])) {
            $errors[] = t('Proveedor no válido.');
        } elseif (!AiCatalog::validModel($provider, (string) ($input['model'] ?? ''))) {
            $errors[] = t('Modelo no válido.');
        }
        $key = trim((string) ($input['api_key'] ?? ''));
        if ($new && $key === '' && !AiCatalog::keyless($provider)) {
            $errors[] = t('Falta la clave de API.');
        } elseif ($key !== '' && (strlen($key) > 300 || !preg_match('/^[\x21-\x7e]+$/', $key))) {
            $errors[] = t('La clave no tiene un formato válido.');
        }
        $uses = $this->uses();
        foreach (is_array($input['uses'] ?? null) ? $input['uses'] : [] as $use) {
            if (is_string($use) && isset($uses[$use]) && !self::supports($use, $provider)) {
                $errors[] = t('«{uso}» no funciona con {proveedor}: necesita {admitidos}.', ['uso' => t($uses[$use]['label']), 'proveedor' => AiCatalog::PROVIDERS[$provider]['label'] ?? $provider,
                    'admitidos' => implode(' / ', array_map(static fn (string $p): string => AiCatalog::PROVIDERS[$p]['label'] ?? $p, self::USE_PROVIDERS[$use]))]);
            }
        }
        return $errors;
    }

    /**
     * Usos de una conexión: los marcados pasan a ella (se quitan de otra); los desmarcados que
     * tenía se liberan. Solo usos disponibles.
     *
     * @param array<string, mixed> $actor
     */
    private function assignUses(array $actor, int $id, mixed $chosen, string $ip, string $ua): void
    {
        $available = array_keys(array_filter($this->uses(), static fn (array $u): bool => $u['available']));
        $chosen = array_values(array_intersect($available, is_array($chosen) ? $chosen : []));
        $before = [];
        foreach ($this->db->select('SELECT use_key, connection_id FROM ai_uses') as $u) {
            $before[(string) $u['use_key']] = (int) $u['connection_id'];
        }
        $changed = [];
        foreach ($before as $use => $conn) {
            if ($conn === $id && !in_array($use, $chosen, true)) {
                $this->db->execute('DELETE FROM ai_uses WHERE use_key = ?', [$use]);
                $changed[$use] = [$id, null];
            }
        }
        foreach ($chosen as $use) {
            if (($before[$use] ?? null) !== $id) {
                $this->db->execute('DELETE FROM ai_uses WHERE use_key = ?', [$use]);
                $this->db->insert('ai_uses', ['use_key' => $use, 'connection_id' => $id], 'use_key');
                $changed[$use] = [$before[$use] ?? null, $id];
            }
        }
        if ($changed !== []) {
            $this->audit->record(isset($actor['id']) ? (int) $actor['id'] : null, 'ai.uses_changed', 'ai_uses', (string) $id, $changed, $ip, $ua);
        }
    }

    /**
     * Paso de la configuración de la traducción asistida (IA8): sus claves de Claude y OpenAI
     * pasan a conexiones (la misma clave cifrada, sin volver a escribirla) y, si era el proveedor
     * elegido, con el uso Traducción. Idempotente: si ya no quedan claves, no hace nada.
     */
    public function importLegacy(): void
    {
        $config = $this->settings->get(self::LEGACY, []);
        if (!is_array($config) || (($config['anthropic_key'] ?? '') === '' && ($config['openai_key'] ?? '') === '')) {
            return;
        }
        if (!$this->db->tableExists('ai_connections')) {
            return; // falta la migración 0009: se hará al actualizar
        }
        $this->db->transaction(function (): void {
            // Dos peticiones a la vez no deben importar dos veces: se bloquea y se relee.
            $this->db->transactionLock('ai_import');
            $k = $this->db->driver()->quoteIdentifier('key');
            $raw = $this->db->scalar("SELECT value FROM site_settings WHERE {$k} = ?", [self::LEGACY]);
            $config = $raw === null ? [] : json_decode((string) $raw, true, 32);
            if (!is_array($config) || (($config['anthropic_key'] ?? '') === '' && ($config['openai_key'] ?? '') === '')) {
                return;
            }
            $chosen = (string) ($config['provider'] ?? '');
            foreach (['anthropic' => 'Claude', 'openai' => 'OpenAI'] as $provider => $name) {
                $encrypted = (string) ($config[$provider . '_key'] ?? '');
                if ($encrypted === '') {
                    continue;
                }
                $model = (string) ($config[$provider . '_model'] ?? '');
                $model = AiCatalog::isModel($provider, $model) ? $model : AiCatalog::PROVIDERS[$provider]['default'];
                $id = (int) $this->db->insert('ai_connections', ['name' => $name, 'provider' => $provider, 'model' => $model, 'api_key_encrypted' => $encrypted]);
                $this->audit->record(null, 'ai.connection_created', 'ai_connection', (string) $id,
                    ['name' => $name, 'provider' => $provider, 'model' => $model, 'imported_from' => self::LEGACY], 'system', 'kalyx');
                if ($chosen === $provider && $this->db->scalar("SELECT COUNT(*) FROM ai_uses WHERE use_key = 'translation'") == 0) {
                    $this->db->insert('ai_uses', ['use_key' => 'translation', 'connection_id' => $id], 'use_key');
                }
                unset($config[$provider . '_key'], $config[$provider . '_model']);
            }
            if (in_array($chosen, ['anthropic', 'openai'], true)) {
                $config['provider'] = 'ai';
            }
            $this->settings->set(self::LEGACY, $config, null);
        });
    }
}
