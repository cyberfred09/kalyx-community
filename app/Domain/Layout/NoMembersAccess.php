<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Acceso sin el módulo de membresías activo: nadie es miembro. Lo reservado a miembros no se
 * pinta (seguro por defecto) y lo de «solo quien no es miembro» se ve siempre.
 */
final class NoMembersAccess implements ContentAccess
{
    public function allows(array $access): bool
    {
        return $access['rule'] === 'non_members';
    }

    public function teaser(array $access, RenderContext $context): string
    {
        return '';
    }
}
