<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\HttpsClient;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Core\Security\Crypto;
use Kalyx\Domain\Ai\AiService;
use Kalyx\Domain\Site\SiteSettings;

defined('KALYX_ENTRY') || exit;

/**
 * Configuración de la traducción asistida en site_settings (A9). Las claves de DeepL y Microsoft
 * se guardan cifradas con la clave de la aplicación (Crypto) y no vuelven nunca al navegador ni
 * a la auditoría (A7). Los modelos de IA no se configuran aquí: «ai» usa la conexión del núcleo
 * que tenga el uso Traducción (Ajustes → Inteligencia artificial, ADR-0045).
 */
final class TranslationSettings
{
    public const KEY = 'translation.config';
    public const USE = 'translation';
    public const PROVIDERS = ['mymemory', 'deepl', 'microsoft', 'ai'];
    /** Traductores con tope mensual de caracteres (la IA tiene sus límites en Ajustes → IA). */
    public const CAPPED = ['mymemory', 'deepl', 'microsoft'];

    /**
     * Proveedores de este paquete: en Community (ADR-0059), solo MyMemory (y el traductor del
     * navegador, que no pasa por aquí); los de pago no vienen.
     *
     * @return list<string>
     */
    public static function providers(): array
    {
        return \Kalyx\Core\Edition::has('paid_translation') ? self::PROVIDERS : ['mymemory'];
    }

    /** @return list<string> */
    public static function capped(): array
    {
        return array_values(array_intersect(self::CAPPED, self::providers()));
    }
    public const USAGE_KEY = 'translation.usage';
    private const KEYS = ['deepl_key', 'microsoft_key'];

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly Crypto $crypto,
        private readonly Connection $db,
        private readonly AuditTrail $audit,
        private readonly ?HttpsClient $client = null,
        private readonly ?AiService $ai = null,
    ) {
    }

    /** @return array{provider: string, mymemory_email: string, deepl_key: string, microsoft_key: string, microsoft_region: string, glossary: list<array{term: string, fixed: array<string, string>}>, caps: array<string, int|null>} claves cifradas */
    private function raw(): array
    {
        $v = $this->settings->get(self::KEY, []);
        $v = is_array($v) ? $v : [];
        $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
        $provider = (string) ($v['provider'] ?? '');
        $provider = in_array($provider, ['anthropic', 'openai'], true) ? 'ai' : $provider; // configuración anterior a ADR-0045
        return [
            'provider' => in_array($provider, self::providers(), true) ? $provider : 'mymemory',
            'mymemory_email' => $s('mymemory_email'), 'deepl_key' => $s('deepl_key'),
            'microsoft_key' => $s('microsoft_key'), 'microsoft_region' => $s('microsoft_region'),
            'glossary' => self::terms($v['glossary'] ?? []),
            'caps' => array_map(static fn (mixed $c): ?int => is_int($c) && $c > 0 ? $c : null, array_intersect_key(is_array($v['caps'] ?? null) ? $v['caps'] : [], array_flip(self::CAPPED))) + array_fill_keys(self::CAPPED, null),
        ];
    }

    /** @return list<array{term: string, fixed: array<string, string>}> */
    private static function terms(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $t) {
            if (is_array($t) && is_string($t['term'] ?? null) && is_array($t['fixed'] ?? null)) {
                $out[] = ['term' => $t['term'], 'fixed' => array_filter($t['fixed'], 'is_string')];
            }
        }
        return $out;
    }

    public function glossary(): Glossary
    {
        return new Glossary($this->raw()['glossary']);
    }

    /** @return array{month: string, chars: array<string, int>} caracteres enviados este mes (UTC) por traductor */
    public function usage(): array
    {
        $u = $this->settings->get(self::USAGE_KEY, []);
        $month = gmdate('Y-m');
        return is_array($u) && ($u['month'] ?? '') === $month && is_array($u['chars'] ?? null)
            ? ['month' => $month, 'chars' => array_map('intval', $u['chars'])] : ['month' => $month, 'chars' => []];
    }

    /**
     * Tope mensual (A10, ML-d3): lanza si $chars más lo ya enviado este mes lo supera.
     *
     * @throws TranslationException
     */
    public function checkCap(string $provider, int $chars): void
    {
        $cap = $this->raw()['caps'][$provider] ?? null;
        $used = $this->usage()['chars'][$provider] ?? 0;
        if ($cap !== null && $used + $chars > $cap) {
            throw new TranslationException(t('Tope mensual de {proveedor} alcanzado: {usado} de {tope} caracteres este mes. Se cambia en la configuración de la traducción asistida.',
                ['proveedor' => $this->provider($provider)->label(), 'usado' => number_format($used, 0, ',', '.'), 'tope' => number_format($cap, 0, ',', '.')]));
        }
    }

    public function addUsage(string $provider, int $chars): void
    {
        if (!in_array($provider, self::CAPPED, true) || $chars <= 0) {
            return;
        }
        $this->db->transaction(function () use ($provider, $chars): void {
            $this->db->transactionLock('translation_usage');
            $u = $this->usage();
            $u['chars'][$provider] = ($u['chars'][$provider] ?? 0) + $chars;
            $this->settings->set(self::USAGE_KEY, $u, null);
        });
    }

    /** @return array<string, string|bool|null> para el panel: nunca las claves, solo si hay */
    public function view(): array
    {
        $r = $this->raw();
        $out = $r;
        foreach (self::KEYS as $k) {
            unset($out[$k]);
            $out['has_' . $k] = $r[$k] !== '';
        }
        $out['ai_connection'] = $this->ai?->forUse(self::USE)['name'] ?? null;
        $out['glossary'] = Glossary::format($r['glossary']);
        $out['usage'] = $this->usage()['chars'];
        return $out;
    }

    private function secret(string $encrypted): string
    {
        if ($encrypted === '') {
            return '';
        }
        try {
            return $this->crypto->decrypt($encrypted);
        } catch (\Throwable) {
            return ''; // clave de la aplicación cambiada: hay que volver a escribirla
        }
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $input provider, mymemory_email, deepl_key, microsoft_key, microsoft_region, clear_deepl, clear_microsoft
     * @return list<string> errores
     */
    public function save(array $actor, array $input, string $ip, string $ua): array
    {
        $old = $this->raw();
        $new = $old;
        $errors = [];
        $provider = (string) ($input['provider'] ?? '');
        if (!in_array($provider, self::providers(), true)) {
            $errors[] = t('Proveedor no válido.');
        }
        $new['provider'] = $provider;
        $email = trim((string) ($input['mymemory_email'] ?? ''));
        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190)) {
            $errors[] = t('El correo de contacto no es válido.');
        }
        $new['mymemory_email'] = $email;
        $region = strtolower(trim((string) ($input['microsoft_region'] ?? '')));
        if (!preg_match('/^[a-z0-9]{0,32}$/', $region)) {
            $errors[] = t('La región no es válida (p. ej. westeurope).');
        }
        $new['microsoft_region'] = $region;
        foreach (self::KEYS as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            if (($input['clear_' . explode('_', $field)[0]] ?? '') === '1') {
                $new[$field] = '';
            } elseif ($value !== '') {
                if (strlen($value) > 200 || !preg_match('/^[\x21-\x7e]+$/', $value)) {
                    $errors[] = t('La clave no tiene un formato válido.');
                    continue;
                }
                $new[$field] = $this->crypto->encrypt($value);
            }
        }
        [$terms, $glossaryErrors] = Glossary::parse((string) ($input['glossary'] ?? ''));
        $errors = array_merge($errors, $glossaryErrors);
        $new['glossary'] = $terms;
        $caps = [];
        foreach (self::CAPPED as $p) {
            $v = trim((string) ($input['cap_' . $p] ?? ''));
            if ($v !== '' && (!ctype_digit($v) || (int) $v < 1 || (int) $v > 1_000_000_000)) {
                $errors[] = t('El tope mensual debe ser un número entero positivo (o vacío, sin tope).');
            }
            $caps[$p] = $v === '' ? null : (int) $v;
        }
        $new['caps'] = $caps;
        if ($errors !== []) {
            return $errors;
        }
        // Diff para la auditoría: nunca las claves, solo si cambiaron.
        $diff = [];
        foreach ($new as $k => $v) {
            if ($v !== $old[$k]) {
                $diff[$k] = match (true) {
                    str_ends_with($k, '_key') => $v === '' ? 'removed' : 'changed',
                    $k === 'glossary' => ['terms' => [count($old[$k]), count($v)]], // el número, no la lista entera
                    default => [$old[$k], $v],
                };
            }
        }
        if ($diff !== []) {
            $this->db->transaction(function () use ($actor, $new, $diff, $ip, $ua): void {
                $this->settings->set(self::KEY, $new, (int) $actor['id']);
                $this->audit->record((int) $actor['id'], 'translation.configured', 'setting', self::KEY, $diff, $ip, $ua);
            });
        }
        return [];
    }

    /**
     * Proveedores listos para usar (DeepL y Microsoft con su clave; MyMemory siempre; la IA si
     * hay conexión con el uso Traducción), el configurado primero: nombre => etiqueta.
     *
     * @return array<string, string>
     */
    public function available(): array
    {
        $r = $this->raw();
        $out = [];
        foreach (self::providers() as $name) {
            $ready = match ($name) {
                'mymemory' => true,
                'ai' => $this->ai?->forUse(self::USE) !== null,
                default => $r[$name . '_key'] !== '',
            };
            if ($ready) {
                $out[$name] = $this->provider($name)->label();
            }
        }
        return isset($out[$r['provider']]) ? [$r['provider'] => $out[$r['provider']]] + $out : $out;
    }

    /**
     * Proveedor configurado (o el indicado, para «Probar conexión» de uno concreto). $userId, para
     * el límite por hora y usuario del uso de IA.
     */
    public function provider(?string $name = null, ?int $userId = null): Provider
    {
        $r = $this->raw();
        $http = new Http($this->client ?? new HttpsClient(Http::HOSTS));
        $name ??= $r['provider'];
        if (!in_array($name, self::providers(), true)) {
            $name = 'mymemory';
        }
        return match ($name) {
            'deepl' => new DeepLProvider($http, $this->secret($r['deepl_key'])),
            'microsoft' => new MicrosoftProvider($http, $this->secret($r['microsoft_key']), $r['microsoft_region']),
            'ai' => new AiProvider($this->ai?->forUse(self::USE, $userId)),
            default => new MyMemoryProvider($http, $r['mymemory_email']),
        };
    }
}
