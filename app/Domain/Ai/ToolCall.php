<?php
declare(strict_types=1);

namespace Kalyx\Domain\Ai;

defined('KALYX_ENTRY') || exit;

/**
 * Petición del modelo para usar una herramienta (v3, V3-a). Si la entrada no era JSON válido
 * (en streaming puede llegar cortada), $input queda vacío y $error dice por qué: quien ejecuta
 * las herramientas no la usa y devuelve el error al modelo.
 */
final class ToolCall
{
    /** @param array<string, mixed> $input */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $input,
        public readonly ?string $error = null,
    ) {
    }

    /** Desde el texto JSON de la entrada (vacío = sin argumentos). */
    public static function fromJson(string $id, string $name, string $json): self
    {
        if (trim($json) === '') {
            return new self($id, $name, []);
        }
        try {
            $input = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new self($id, $name, [], 'INVALID_JSON');
        }
        return is_array($input) && ($input === [] || !array_is_list($input)) ? new self($id, $name, $input) : new self($id, $name, [], 'INVALID_JSON');
    }
}
