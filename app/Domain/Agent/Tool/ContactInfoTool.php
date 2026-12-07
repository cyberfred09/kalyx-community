<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent\Tool;

use Kalyx\Domain\Agent\AgentContext;
use Kalyx\Domain\Ai\ToolSpec;
use Kalyx\Domain\Site\SiteProfile;

defined('KALYX_ENTRY') || exit;

/**
 * contact_info: el contacto del departamento de servicio configurado en el nivel o, si no hay,
 * el del sitio (solo si el propietario lo publica). Sin entrada: el modelo no elige nada.
 */
final class ContactInfoTool implements AgentTool
{
    public function __construct(private readonly SiteProfile $profile)
    {
    }

    public function spec(): ToolSpec
    {
        return new ToolSpec('contact_info', 'Get how to contact the customer service department (email, phone, opening hours). Use it when the answer is not in the knowledge base or the visitor wants to talk to a person.', [
            'type' => 'object', 'properties' => (object) [], 'additionalProperties' => false,
        ]);
    }

    public function run(array $input, AgentContext $context): array
    {
        $c = $context->config['contact'];
        $public = $this->profile->publishContact();
        $lines = array_filter([
            'email' => $c['email'] !== '' ? $c['email'] : ($public ? $this->profile->contactEmail() : ''),
            'phone' => $c['phone'] !== '' ? $c['phone'] : ($public ? $this->profile->contactPhone() : ''),
            'hours' => $c['hours'],
            'note' => $c['note'],
        ], static fn (string $v): bool => $v !== '');
        if ($lines === []) {
            return ['content' => 'NO_CONTACT_CONFIGURED', 'sources' => []];
        }
        $out = [];
        foreach ($lines as $k => $v) {
            $out[] = $k . ': ' . $v;
        }
        return ['content' => implode("\n", $out), 'sources' => []];
    }
}
