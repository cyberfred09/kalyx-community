<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

defined('KALYX_ENTRY') || exit;

/**
 * Puerta del asistente de nivel 2 al módulo opcional «Tickets» (v3, V3-e2; A6). El núcleo no
 * depende del módulo: aquí se enlaza NullTicketDesk y el módulo, si está instalado, la sustituye
 * por la suya. Abrir un ticket solo ocurre cuando el cliente confirma la tarjeta (AgentActions).
 */
interface TicketDesk
{
    /** ¿Está el módulo activo y se pueden abrir tickets ahora? */
    public function available(): bool;

    /** @return array<string, string> categoría → nombre traducido */
    public function categoryLabels(): array;

    /**
     * Abre el ticket a nombre del cliente de la sesión y avisa al equipo.
     *
     * @param array{subject: string, category: string, order: string, body: string} $in
     * @return array{id: int, path: string} path: «Mi cuenta → Mis tickets → el ticket», relativa al sitio
     * @throws AgentException con el motivo para el cliente (correo sin confirmar, pedido ajeno, topes…)
     */
    public function open(int $userId, array $in, string $transcript, string $locale, int $conversationId, string $ip, string $ua): array;

    /** Ruta de «Mis tickets» en ese idioma (relativa al sitio). */
    public function listPath(string $locale): string;
}
