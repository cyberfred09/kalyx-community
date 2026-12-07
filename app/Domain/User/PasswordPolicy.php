<?php
declare(strict_types=1);

namespace Kalyx\Domain\User;

use Kalyx\Core\I18n\Translator;

defined('KALYX_ENTRY') || exit;

/**
 * Política de contraseñas común al Wizard y a la gestión de usuarios.
 * Prima la longitud sobre las reglas de composición (NIST SP 800-63B).
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;
    /** Tope en bytes: evita DoS con entradas enormes al hashear. */
    public const MAX_BYTES = 1024;

    /**
     * @param Translator|null $tr idioma de los mensajes (ADR-0042); por defecto, español
     * @return list<string> errores (vacío si es válida)
     */
    public static function validate(string $password, string $confirm, string $email, ?Translator $tr = null): array
    {
        $tr ??= new Translator(KALYX_ROOT);
        $errors = [];
        if (mb_strlen($password) < self::MIN_LENGTH || strlen($password) > self::MAX_BYTES) {
            $errors[] = $tr->t('La contraseña debe tener al menos {n} caracteres.', ['n' => self::MIN_LENGTH]);
        } elseif (strlen($local = (string) strstr($email, '@', true)) >= 4 && stripos($password, $local) !== false) {
            $errors[] = $tr->t('La contraseña no puede contener el email.');
        }
        if (!hash_equals($password, $confirm)) {
            $errors[] = $tr->t('Las contraseñas no coinciden.');
        }
        return $errors;
    }
}
