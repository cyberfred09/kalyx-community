<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout;

defined('KALYX_ENTRY') || exit;

/**
 * Contexto de renderizado que reciben los widgets.
 */
final class RenderContext
{
    /**
     * @param string $basePath carpeta de instalación sin barra final ('' o '/kalyx')
     * @param bool $editor lienzo del editor visual: el renderizador añade data-k-node, data-k-type
     *                     y data-k-locked para que el editor localice cada nodo (ADR-0018)
     * @param array{body?: string|null, headings?: string|null} $typography tipografía del sitio
     *                     (claves de Fonts; lo desconocido se ignora al renderizar)
     * @param array<int, array<string, mixed>> $media medios referenciados por la página, por id
     *                     (los rellena PageRenderer con MediaProvider::views(), ADR-0027)
     * @param int|null $pageId página que se está pintando (el widget «menu» marca la actual, L4b)
     * @param string $path ruta pedida sin la carpeta de instalación («/contacto»)
     * @param string $locale idioma de la página (pages.locale: '' = principal; ADR-0043): elige la
     *                     cabecera y el pie por defecto de ese idioma y lo usan el menú y el selector
     * @param ContentAccess|null $access contenido reservado (C12): quién ve qué. null = sin filtrar
     *                     (lienzo del editor, que marca lo reservado en lugar de quitarlo)
     */
    public function __construct(
        public readonly string $basePath = '',
        public readonly bool $preview = false,
        public readonly bool $editor = false,
        public readonly array $typography = [],
        public readonly array $media = [],
        public readonly FrameSources $frames = new FrameSources(),
        public readonly ?int $pageId = null,
        public readonly string $path = '',
        public readonly string $locale = '',
        public readonly ?ContentAccess $access = null,
    ) {
    }

    /** Mismo contexto sabiendo qué página se pinta (L4b) y en qué idioma (ADR-0043). */
    public function forPage(?int $pageId, string $path, string $locale = ''): self
    {
        return new self($this->basePath, $this->preview, $this->editor, $this->typography, $this->media, $this->frames, $pageId, $path, $locale, $this->access);
    }

    /** Mismo contexto filtrando el contenido reservado con $access (C12). */
    public function withAccess(?ContentAccess $access): self
    {
        return new self($this->basePath, $this->preview, $this->editor, $this->typography, $this->media, $this->frames, $this->pageId, $this->path, $this->locale, $access);
    }

    /** @param array<int, array<string, mixed>> $media */
    public function withMedia(array $media): self
    {
        return new self($this->basePath, $this->preview, $this->editor, $this->typography, $media, $this->frames, $this->pageId, $this->path, $this->locale, $this->access);
    }

    /** Mismo contexto con un registro de marcos nuevo (uno por renderizado). */
    public function withFrames(FrameSources $frames): self
    {
        return new self($this->basePath, $this->preview, $this->editor, $this->typography, $this->media, $frames, $this->pageId, $this->path, $this->locale, $this->access);
    }

    /** URL pública de un derivado de medio (ruta relativa a public/media). */
    public function mediaUrl(string $path): string
    {
        return $this->basePath . '/media/' . $path;
    }

    /**
     * Resuelve los enlaces internos del sitio respecto a la carpeta de instalación:
     * "/contacto" → "/kalyx/contacto". Las URL absolutas, "//…", "#…", mailto: y tel:
     * no se tocan.
     */
    public function url(string $url): string
    {
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $this->basePath . $url;
        }
        return $url;
    }
}
