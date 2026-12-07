<?php
declare(strict_types=1);

namespace Kalyx\Domain\Post;

defined('KALYX_ENTRY') || exit;

/**
 * Operación sobre una entrada o noticia rechazada, con el código HTTP sugerido: 403 (permisos),
 * 404, 409 (conflicto de revisión, con la revisión actual) o 422 (datos).
 */
final class PostException extends \DomainException
{
    /**
     * @param list<string|array{path: string, message: string}> $errors
     */
    public function __construct(
        private readonly array $errors,
        private readonly int $status = 422,
        private readonly ?int $current = null,
    ) {
        $first = $errors[0] ?? t('Operación no válida.');
        parent::__construct(is_array($first) ? $first['message'] : $first);
    }

    /** @return list<string|array{path: string, message: string}> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return list<string> */
    public function messages(): array
    {
        return array_map(static fn (string|array $e): string => is_array($e) ? ($e['path'] !== '' ? "{$e['path']}: " : '') . $e['message'] : $e, $this->errors);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function current(): ?int
    {
        return $this->current;
    }

    public static function notFound(): self
    {
        return new self([t('No existe.')], 404);
    }
}
