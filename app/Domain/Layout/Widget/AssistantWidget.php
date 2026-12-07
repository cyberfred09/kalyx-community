<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

use Kalyx\Core\Security\Escaper;
use Kalyx\Core\Security\GuestFormToken;
use Kalyx\Domain\Agent\AgentConversations;
use Kalyx\Domain\Agent\AgentLevels;
use Kalyx\Domain\Ai\Transcriber;
use Kalyx\Domain\Layout\RenderContext;
use Kalyx\Domain\Site\PrivacySettings;

defined('KALYX_ENTRY') || exit;

/**
 * Widget «Asistente» (v3, V3-c; A8): burbuja de chat con el asistente de nivel 1. Puesto en el
 * pie del sitio sale en todas las páginas. Si el asistente no está activo no muestra nada (en el
 * editor, un aviso). Sin JavaScript, el contacto del departamento.
 */
final class AssistantWidget implements WidgetInterface, TranslatableWidget
{
    public function __construct(
        private readonly AgentLevels $levels,
        private readonly GuestFormToken $tokens,
        private readonly PrivacySettings $privacy,
        private readonly AgentConversations $conversations,
        private readonly ?Transcriber $voice, // sin dictado en Community (ADR-0059)
    ) {
    }

    public function name(): string
    {
        return 'assistant';
    }

    public function label(): string
    {
        return t('Asistente');
    }

    public function schema(): array
    {
        return [
            'button' => ['type' => 'string', 'label' => t('Texto del botón'), 'max' => 40, 'default' => t('¿Te ayudo?')],
            'title' => ['type' => 'string', 'label' => t('Título de la ventana (si se deja vacío, el nombre del asistente)'), 'max' => 60, 'default' => ''],
            'position' => ['type' => 'enum', 'label' => t('Posición'), 'values' => ['right', 'left', 'inline'], 'default' => 'right'],
        ];
    }

    public function render(array $props, RenderContext $context): string
    {
        $config = $this->levels->get(1);
        $available = $this->levels->isAvailable(1);
        $title = (string) $props['title'] !== '' ? (string) $props['title'] : ($config['name'] !== '' ? $config['name'] : t('Asistente'));
        if ($context->editor) {
            return '<div class="k-assistant k-assistant-preview" data-position="inline"><span class="k-assistant-toggle">' . Escaper::html((string) $props['button']) . '</span>'
                . ($available ? '' : ' <span class="k-assistant-note">' . Escaper::html(t('El asistente no está activo: se configura en Ajustes → Asistentes de IA. Mientras tanto, no se verá en el sitio.')) . '</span>') . '</div>';
        }
        if (!$available) {
            return '';
        }
        $id = 'ka-' . bin2hex(random_bytes(4));
        $policy = $this->privacy->policyPath($context->locale);
        $welcome = $config['welcome'] !== '' ? $config['welcome'] : t('¡Hola! Soy el asistente del sitio. Respondo con la información publicada aquí. ¿En qué te puedo ayudar?');
        $contact = array_filter([$config['contact']['email'], $config['contact']['phone']]);
        $a = static fn (string $v): string => Escaper::attr($v);
        $voice = $this->voice?->available();
        return '<div class="k-assistant" data-k-assistant data-position="' . $a((string) $props['position']) . '"'
            . ' data-endpoint="' . $a($context->url('/assistant/message')) . '" data-rate="' . $a($context->url('/assistant/rate')) . '" data-action="' . $a($context->url('/assistant/action')) . '"'
            . ' data-token="' . $a($this->tokens->issue('agent')) . '" data-locale="' . $a($context->locale) . '" data-max="' . (int) $config['message_max'] . '"'
            . ' data-page="' . $a($context->path !== '' ? $context->path : '/') . '"'
            . ($voice !== null ? ' data-voice="' . $a($context->url('/assistant/transcribe')) . '"' : '') . '>'
            . '<button type="button" class="k-assistant-toggle" aria-expanded="false" aria-controls="' . $id . '" hidden>' . Escaper::html((string) $props['button']) . '</button>'
            . '<section class="k-assistant-panel" id="' . $id . '" aria-label="' . $a($title) . '" hidden>'
            . '<header class="k-assistant-head"><strong>' . Escaper::html($title) . '</strong>'
            . '<button type="button" class="k-assistant-close" aria-label="' . $a(t('Cerrar')) . '">×</button></header>'
            . '<div class="k-assistant-log" role="log" aria-live="polite"><p class="k-assistant-msg k-assistant-bot">' . Escaper::html($welcome) . '</p></div>'
            . '<p class="k-assistant-privacy">' . Escaper::html(t('Responde una IA con la información del sitio y puede equivocarse. La conversación se guarda {n, plural, one {1 día} other {{n} días}} para mejorar el servicio.', ['n' => $this->conversations->retentionDays()]))
            . ($voice !== null ? ' ' . Escaper::html(self::voiceNote($voice['provider'])) : '')
            . ($policy !== null ? ' <a href="' . $a($context->url($policy)) . '">' . Escaper::html(t('Política de privacidad')) . '</a>' : '') . '</p>'
            . '<form class="k-assistant-form"><label class="k-sr" for="' . $id . '-m">' . Escaper::html(t('Tu mensaje')) . '</label>'
            . '<textarea id="' . $id . '-m" rows="2" maxlength="' . (int) $config['message_max'] . '" required placeholder="' . $a(t('Escribe tu pregunta')) . '"></textarea>'
            . ($voice !== null ? self::micButton() : '')
            . '<button type="submit" class="k-assistant-send">' . Escaper::html(t('Enviar')) . '</button></form>'
            . ($voice !== null ? self::voiceStatus() : '')
            . '</section>'
            . ($contact !== [] ? '<noscript><p class="k-assistant-noscript">' . Escaper::html(t('Contacto: {datos}', ['datos' => implode(' · ', $contact)])) . '</p></noscript>' : '')
            . '</div>';
    }

    /** Aviso del dictado (v4, V4-d2) junto al de privacidad. */
    public static function voiceNote(string $provider): string
    {
        return t('Si usas el micrófono, el audio se envía a {proveedor} solo para pasarlo a texto y no se guarda.', ['proveedor' => $provider]);
    }

    /** Botón del micrófono: oculto hasta que voice.js comprueba que el navegador puede grabar. */
    public static function micButton(): string
    {
        return '<button type="button" class="k-assistant-mic" aria-pressed="false" aria-label="' . Escaper::attr(t('Dictar con el micrófono')) . '" hidden>'
            . '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 15a3 3 0 0 0 3-3V6a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3Zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.9V21h2v-2.1A7 7 0 0 0 19 12h-2Z"/></svg></button>';
    }

    /** Estado del dictado (grabando, pasando a texto, errores del micrófono), bajo el formulario. */
    public static function voiceStatus(): string
    {
        return '<p class="k-assistant-voice-status" aria-live="polite"></p>';
    }

    public function declarations(array $props): array
    {
        return [];
    }

    public function styleGroups(): array
    {
        return ['spacing', 'color', 'typography'];
    }

    public function assets(): array
    {
        return ['js' => ['assets/js/site/voice.js', 'assets/js/site/assistant.js']];
    }

    public function translatable(): array
    {
        return ['button' => 'text', 'title' => 'text'];
    }
}
