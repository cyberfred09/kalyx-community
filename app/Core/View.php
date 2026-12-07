<?php
declare(strict_types=1);

namespace Kalyx\Core;

use Kalyx\Core\Security\Escaper;
use Throwable;

defined('KALYX_ENTRY') || exit;

/**
 * Motor de plantillas PHP nativo y mínimo.
 * Cada plantilla recibe $e (escape HTML) además de sus datos; nada se imprime sin escapar
 * salvo variables que ya contienen HTML generado (p. ej. $content del layout).
 */
final class View
{
    public function __construct(private readonly string $directory)
    {
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        if (!preg_match('~^[a-z0-9_\-]+(?:/[a-z0-9_\-]+)*$~', $template)) {
            throw new \InvalidArgumentException("Nombre de plantilla inválido: {$template}");
        }
        $file = $this->directory . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Plantilla no encontrada: {$template}");
        }

        $data['e'] ??= static fn (mixed $value): string => Escaper::html($value);

        $render = static function (string $__file, array $__data): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
                return (string) ob_get_clean();
            } catch (Throwable $exception) {
                ob_end_clean();
                throw $exception;
            }
        };
        return $render($file, $data);
    }
}
