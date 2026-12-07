<?php
declare(strict_types=1);

namespace Kalyx\Domain\Page;

defined('KALYX_ENTRY') || exit;

/**
 * Traducción automática de un borrador (docs/diseno/traduccion-asistida.md, A5). La aporta un
 * módulo opcional (Translation); el núcleo solo conoce esta interfaz.
 */
interface AutoTranslator
{
    /** Nombre del proveedor activo, para el panel («DeepL»). */
    public function providerLabel(): string;

    /**
     * Traduce los textos del borrador de la página al idioma de la página y guarda una revisión
     * nueva marcada como pendiente de revisar. Nunca publica.
     *
     * @param array<string, mixed> $actor
     * @param string $from pages.locale de la original
     * @throws PageException con un mensaje para el usuario si no se pudo (el borrador no cambia)
     */
    public function translatePage(array $actor, int $pageId, string $from, string $ip, string $ua): void;

    /**
     * Configuración del botón «Volver a traducir toda la página» del editor para esta página, o null si no
     * aplica (no es una traducción, o un solo idioma).
     *
     * @param array<string, mixed> $page
     * @param \Closure(string): string $url ruta → URL
     * @return array<string, string>|null
     */
    public function editorConfig(array $page, \Closure $url): ?array;

    /**
     * Configuración de «Traducir este bloque» en el editor de una parte.
     *
     * @param array<string, mixed> $part
     * @param \Closure(string): string $url
     * @return array<string, mixed>
     */
    public function partEditorConfig(array $part, \Closure $url): array;

    /**
     * Textos de una estructura (una parte) traducidos; quien guarda la valida como el editor.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $structure
     * @return array<string, mixed>
     * @throws PageException
     */
    public function translateStructure(array $actor, array $structure, string $from, string $to, string $entity, int $id, string $ip, string $ua): array;

    /**
     * Textos sueltos traducidos (etiquetas de un menú), mismo orden y número.
     *
     * @param array<string, mixed> $actor
     * @param list<string> $texts
     * @return list<string>
     * @throws PageException
     */
    public function translateTexts(array $actor, array $texts, string $from, string $to, string $entity, int $id, string $ip, string $ua): array;

    /**
     * Textos del catálogo (v2.1, V21-b) con un proveedor concreto, que no tiene por qué ser el de
     * las páginas: el catálogo usa el gratuito (MyMemory) salvo que se elija otro. Mismo tope,
     * glosario y auditoría. $actor null: la tarea periódica (sin límite por usuario).
     *
     * @param array<string, mixed>|null $actor
     * @param list<array{text: string, html: bool}> $segments
     * @return list<string> en el mismo orden (el HTML, tal como lo devuelve el proveedor: hay que sanearlo)
     * @throws PageException
     */
    public function translateWithProvider(?array $actor, array $segments, string $from, string $to, string $provider, string $entity, int $id, string $ip, string $ua): array;

    /** @return array<string, string> proveedores listos para usar: nombre => etiqueta */
    public function providers(): array;
}
