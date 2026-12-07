<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Quién puede ver el contenido reservado (v2, comercio C12, ADR-0053). Lo decide el servidor al
 * pintar: lo que no se puede ver no llega al HTML.
 *
 * Regla de acceso (página: settings.access; Space o widget: access), ya validada por LayoutValidator:
 * - members: miembros de cualquier plan;
 * - plans: miembros de alguno de los planes de la lista (plans);
 * - non_members: solo quien no es miembro de ningún plan (avisos de «Hazte miembro»).
 * teaser (false para ocultarlo sin aviso) solo se aplica a members y plans.
 */
interface ContentAccess
{
    /** @param array{rule: string, plans?: list<int>, teaser?: bool} $access */
    public function allows(array $access): bool;

    /**
     * HTML (ya escapado) que sustituye a lo reservado: el texto de reclamo y los botones para entrar
     * o hacerse miembro. '' si no hay nada que ofrecer.
     *
     * @param array{rule: string, plans?: list<int>, teaser?: bool} $access
     */
    public function teaser(array $access, RenderContext $context): string;
}
