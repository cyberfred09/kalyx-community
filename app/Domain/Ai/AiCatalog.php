<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Proveedores y modelos de IA admitidos (ADR-0045, IA2): lista cerrada que se actualiza con
 * KALYX. Precio orientativo en dólares por millón de fichas (entrada, salida); null si no se
 * conoce. Destinos fijos: nunca una URL escrita por el usuario.
 *
 * v3 (V3-a, ADR-0055): Gemini, OpenRouter y Ollama. En ellos los modelos de la lista son
 * sugerencias ('custom': se admite otro nombre con formato válido), porque cambian a menudo o
 * dependen de lo que tenga instalado el servidor. Ollama no tiene destino fijo: su dirección
 * solo se escribe en el archivo de configuración (`ai.ollama_url`), nunca en el panel, y no
 * necesita clave ('keyless').
 */
final class AiCatalog
{
    public const PROVIDERS = [
        'anthropic' => [
            'label' => 'Claude (Anthropic)',
            'host' => 'api.anthropic.com',
            'default' => 'claude-opus-5-5',
            'models' => [
                'claude-opus-5-5' => ['Claude Opus 5.5', 4.00, 20.00],
                'claude-sonnet-5-5' => ['Claude Sonnet 5.5', 2.00, 10.00],
                'claude-haiku-5-5' => ['Claude Haiku 5.5', 0.10, 0.50],
            ],
        ],
        'openai' => [
            'label' => 'OpenAI',
            'host' => 'api.openai.com',
            'default' => 'gpt-5-mini',
            'models' => [
                'gpt-5' => ['GPT-5', null, null],
                'gpt-5-mini' => ['GPT-5 mini', null, null],
            ],
        ],
        'gemini' => [
            'label' => 'Gemini (Google)',
            'host' => 'generativelanguage.googleapis.com',
            'default' => 'gemini-2.5-flash',
            'custom' => true,
            'models' => [
                'gemini-2.5-pro' => ['Gemini 2.5 Pro', null, null],
                'gemini-2.5-flash' => ['Gemini 2.5 Flash', null, null],
                'gemini-2.5-flash-lite' => ['Gemini 2.5 Flash-Lite', null, null],
            ],
        ],
        'openrouter' => [
            'label' => 'OpenRouter',
            'host' => 'openrouter.ai',
            'default' => 'openrouter/auto',
            'custom' => true,
            'models' => [
                'openrouter/auto' => ['OpenRouter · elección automática', null, null],
            ],
        ],
        'ollama' => [
            'label' => 'Ollama (servidor propio)',
            'host' => null,
            'default' => 'llama3.2',
            'custom' => true,
            'keyless' => true,
            'models' => [
                'llama3.2' => ['Llama 3.2', 0.0, 0.0],
                'qwen2.5' => ['Qwen 2.5', 0.0, 0.0],
                'mistral' => ['Mistral', 0.0, 0.0],
            ],
        ],
    ];

    /** Nombre de modelo libre (OpenRouter «proveedor/modelo», Ollama «modelo:etiqueta»…). */
    private const CUSTOM_MODEL = '/^[A-Za-z0-9][A-Za-z0-9._:\/@+-]{0,99}$/';

    /** @return list<string> */
    /**
     * Proveedores a los que KALYX sabe enviar un PDF (v3, V3-b): solo Claude por ahora, con el
     * bloque «document» documentado (hasta 100 páginas por petición, sin PDF cifrados).
     */
    public static function readsPdf(string $provider): bool
    {
        return $provider === 'anthropic';
    }

    /** Imágenes que KALYX envía a los modelos de visión (v4, V4-d). */
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /**
     * Proveedores con dictado (v4, V4-d2): OpenAI (API de transcripción), Gemini y OpenRouter
     * («input_audio» en Chat Completions). Claude y Ollama no admiten audio.
     */
    public static function transcribes(string $provider): bool
    {
        return in_array($provider, ['openai', 'gemini', 'openrouter'], true);
    }

    /**
     * Proveedores a los que el OCR (v4, V4-d) envía un PDF: Claude (bloque «document»), OpenAI y
     * OpenRouter (parte «file» de Chat Completions). La capa compatible de Gemini no documenta
     * los PDF y Ollama no los admite: con ellos solo se leen imágenes.
     */
    public static function ocrPdf(string $provider): bool
    {
        return in_array($provider, ['anthropic', 'openai', 'openrouter'], true);
    }

    /** Precio orientativo (dólares por millón de fichas: entrada, salida) o null. @return array{0: float, 1: float}|null */
    public static function price(string $provider, string $model): ?array
    {
        $m = self::PROVIDERS[$provider]['models'][$model] ?? null;
        return $m !== null && $m[1] !== null && $m[2] !== null ? [(float) $m[1], (float) $m[2]] : null;
    }

    public static function hosts(): array
    {
        return array_values(array_filter(array_map(static fn (array $p): ?string => $p['host'], self::PROVIDERS)));
    }

    /** Proveedor de un modelo del catálogo, o null. */
    public static function providerOf(string $model): ?string
    {
        foreach (self::PROVIDERS as $provider => $p) {
            if (isset($p['models'][$model])) {
                return $provider;
            }
        }
        return null;
    }

    public static function isModel(string $provider, string $model): bool
    {
        return isset(self::PROVIDERS[$provider]['models'][$model]);
    }

    /** Modelo admitido: de la lista o, en los proveedores con nombre libre, con formato válido. */
    public static function validModel(string $provider, string $model): bool
    {
        return self::isModel($provider, $model)
            || (isset(self::PROVIDERS[$provider]) && (self::PROVIDERS[$provider]['custom'] ?? false) && preg_match(self::CUSTOM_MODEL, $model) === 1);
    }

    public static function custom(string $provider): bool
    {
        return (bool) (self::PROVIDERS[$provider]['custom'] ?? false);
    }

    public static function keyless(string $provider): bool
    {
        return (bool) (self::PROVIDERS[$provider]['keyless'] ?? false);
    }

    /**
     * Origen normalizado «esquema://host:puerto» de la dirección de Ollama del archivo de
     * configuración, o null si no hay o no es válida (solo http/https, sin usuario, ruta,
     * consulta ni fragmento). Puede ser una IP interna: la escribe a propósito quien
     * administra el servidor.
     */
    public static function ollamaOrigin(mixed $url): ?string
    {
        if (!is_string($url) || trim($url) === '') {
            return null;
        }
        $p = parse_url(trim($url));
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || !in_array(strtolower($p['scheme']), ['http', 'https'], true)
            || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || !in_array($p['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        return $scheme . '://' . strtolower($p['host']) . ':' . (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    public static function modelLabel(string $provider, string $model): string
    {
        return self::PROVIDERS[$provider]['models'][$model][0] ?? $model;
    }
}
