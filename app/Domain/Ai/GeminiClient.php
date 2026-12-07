<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/** Gemini (Google), por su capa compatible con OpenAI (v3, V3-a). Clave de Google AI Studio. */
final class GeminiClient extends OpenAiCompatibleClient
{
    public function label(): string
    {
        return 'Gemini';
    }

    protected function url(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
    }

    protected function provider(): string
    {
        return 'gemini';
    }

    protected function streamUsage(): bool
    {
        return false; // no se pide: el consumo llega igual en el último trozo cuando lo da
    }
}
