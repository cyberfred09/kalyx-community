<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent\Tool;

use Kalyx\Domain\Agent\AgentActions;
use Kalyx\Domain\Agent\AgentContext;
use Kalyx\Domain\Ai\ToolSpec;

defined('KALYX_ENTRY') || exit;

/**
 * notify_department (V3-c2; A4, R6): prepara un aviso al departamento con el mensaje y el contacto
 * del visitante. No envía nada: crea una acción que el visitante confirma con un botón. El
 * destino (correo y/o Telegram) es el de la configuración; el modelo no puede elegirlo.
 */
final class NotifyDepartmentTool implements AgentTool
{
    public function __construct(private readonly AgentActions $actions)
    {
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec('notify_department', 'Prepare a message to the customer service department when the visitor wants a person to contact them '
            . '(the answer is not in the knowledge base, a complaint, a quote request...). Ask the visitor first for their name and an email or phone. '
            . 'Nothing is sent by this tool: the visitor sees a summary and must press a button to send it.', [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Visitor name, as they wrote it', 'maxLength' => 120],
                    'contact' => ['type' => 'string', 'description' => 'Email or phone number given by the visitor', 'maxLength' => 190],
                    'message' => ['type' => 'string', 'description' => 'Short summary of what the visitor needs, in their language', 'maxLength' => 1000],
                ],
                'required' => ['name', 'contact', 'message'],
                'additionalProperties' => false,
            ]);
    }

    public function run(array $input, AgentContext $context): array
    {
        $name = trim((string) $input['name']);
        $contact = trim((string) $input['contact']);
        $message = trim((string) $input['message']);
        if ($name === '' || $message === '') {
            return ['content' => 'MISSING_DATA: ask the visitor for their name and what they need.', 'sources' => []];
        }
        if (!self::validContact($contact)) {
            return ['content' => 'INVALID_CONTACT: ask the visitor for a valid email address or phone number.', 'sources' => []];
        }
        $payload = ['name' => $name, 'contact' => $contact, 'message' => $message];
        return self::proposed($this->actions, $context, 'notify', $payload, 'Send');
    }

    public static function validContact(string $v): bool
    {
        return filter_var($v, FILTER_VALIDATE_EMAIL) !== false || preg_match('/^\+?[0-9][0-9 ().-]{5,24}$/', $v) === 1;
    }

    /**
     * Crea la acción (o, en la prueba del panel, solo la tarjeta) y le dice al modelo que no se ha
     * enviado nada.
     *
     * @param 'notify'|'call'|'ticket' $kind
     * @param array<string, string> $payload
     * @return array{content: string, sources: list<array{title: string, url: string}>, action: array<string, mixed>}|array{content: string, sources: list<array{title: string, url: string}>}
     */
    public static function proposed(AgentActions $actions, AgentContext $context, string $kind, array $payload, string $button): array
    {
        if ($context->conversationId !== null && !$actions->canPropose($context->conversationId)) {
            return ['content' => 'TOO_MANY_ACTIONS: do not propose more; give the department contact instead.', 'sources' => []];
        }
        $card = $context->conversationId !== null
            ? $actions->propose($context->conversationId, $kind, $payload)
            : AgentActions::card(['id' => null, 'kind' => $kind, 'status' => 'proposed', 'payload' => $payload]);
        return ['content' => 'ACTION_PROPOSED: the visitor now sees a summary with a "' . $button . '" button. Nothing has been done yet. '
            . 'Tell them briefly to check the details and press the button (or correct you if something is wrong). Do not claim it was done.',
            'sources' => [], 'action' => $card];
    }
}
