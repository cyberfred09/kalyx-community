<?php
declare(strict_types=1);

namespace Kalyx\Domain\Layout\Widget;

defined('KALYX_ENTRY') || exit;

/**
 * Widget con textos traducibles (traducción asistida, docs/diseno/traduccion-asistida.md, A3).
 * Declara qué props son texto para el visitante; el resto (enlaces, medios, estilos) no se
 * envía nunca a un traductor. Las rutas usan «*» para recorrer listas: 'slides.*.heading',
 * 'cells.*.*'.
 */
interface TranslatableWidget
{
    /** @return array<string, 'text'|'html'> ruta de la prop => formato */
    public function translatable(): array;
}
