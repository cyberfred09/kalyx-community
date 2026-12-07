<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/** OpenRouter (v3, V3-a): muchos modelos con una sola clave; modelo «proveedor/modelo». */
final class OpenRouterClient extends OpenAiCompatibleClient
{
    public function label(): string
    {
        return 'OpenRouter';
    }

    protected function url(): string
    {
        return 'https://openrouter.ai/api/v1/chat/completions';
    }

    protected function provider(): string
    {
        return 'openrouter';
    }
}
