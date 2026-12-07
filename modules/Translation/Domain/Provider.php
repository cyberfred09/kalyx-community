<?php
declare(strict_types=1);

namespace Modules\Translation\Domain;

defined('KALYX_ENTRY') || exit;

/** Proveedor de traducción (A4). Los idiomas son códigos de KALYX (es, en, pt-BR). */
interface Provider
{
    public function name(): string;

    public function label(): string;

    /** ¿Envía el texto fuera del sitio? (aviso de privacidad) */
    public function external(): bool;

    /**
     * @param list<array{text: string, html: bool}> $items
     * @return list<string> mismo orden y número que $items
     * @throws TranslationException
     */
    public function translate(array $items, string $from, string $to): array;

    /** Comprueba la conexión y la clave. @throws TranslationException */
    public function test(): void;
}
