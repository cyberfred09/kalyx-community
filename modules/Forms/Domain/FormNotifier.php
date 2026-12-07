<?php
declare(strict_types=1);

namespace Modules\Forms\Domain;

use Kalyx\Core\Config;
use Kalyx\Core\Mail\MailException;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Core\Support\Logger;
use Kalyx\Domain\Site\SiteIdentity;

defined('KALYX_ENTRY') || exit;

/**
 * Avisos por correo de una respuesta nueva (F11). Texto plano. El enlace al panel se construye
 * con la dirección del sitio (SiteIdentity, ADR-0046), nunca con la cabecera Host de la petición (se podría
 * falsear para que el enlace del correo apunte a otro sitio). Un fallo de correo no afecta al
 * visitante: la respuesta ya está guardada y el error queda en el registro.
 *
 * La copia al remitente solo confirma la recepción (nombre del formulario y mensaje de
 * agradecimiento, ambos escritos por quien administra): no reenvía lo escrito por el visitante,
 * para que el formulario no sirva para mandar texto arbitrario a cualquier dirección.
 */
final class FormNotifier
{
    /**
     * Tope global de confirmaciones al remitente por formulario y hora (revisión de seguridad
     * L3, B4): aunque alguien cambie de IP, el formulario no puede usarse para mandar avisos
     * en masa a direcciones ajenas. La respuesta se guarda igual; solo se omite la copia.
     */
    public const COPIES_PER_HOUR = 50;

    public function __construct(
        private readonly Mailer $mailer,
        private readonly Logger $logger,
        private readonly Config $config,
        private readonly RateLimiter $limiter,
        private readonly ?SiteIdentity $identity = null,
    ) {
    }

    /**
     * @param array<string, mixed> $form
     * @param list<array<string, mixed>> $fields definición de la versión de la respuesta
     * @param array<string, mixed> $data
     */
    public function submitted(array $form, array $fields, array $data, int $submissionId): void
    {
        $settings = $form['settings'];
        $notify = $settings['notify_emails'] ?? [];
        $sender = null;
        foreach ($fields as $f) {
            if ($f['type'] === 'email' && is_string($data[$f['key']] ?? null) && filter_var($data[$f['key']], FILTER_VALIDATE_EMAIL)) {
                $sender = $data[$f['key']];
                break;
            }
        }
        if (($notify === [] && !($settings['copy_to_sender'] ?? false)) || !$this->mailer->isConfigured()) {
            return;
        }
        $name = self::line((string) $form['name']);
        try {
            if ($notify !== []) {
                $lines = [t('Nueva respuesta al formulario «{nombre}» (#{id})', ['nombre' => $name, 'id' => $submissionId]), tdate('now'), ''];
                foreach ($fields as $f) {
                    if (FormFields::storesData($f['type'])) {
                        $value = FormFields::display($f, $data[$f['key']] ?? null);
                        $lines[] = self::line((string) $f['label']) . ':';
                        $lines[] = $value === '' ? '  —' : '  ' . str_replace("\n", "\n  ", $value);
                    }
                }
                $link = $this->identity?->absolute('/admin/forms/' . (int) $form['id'] . '/responses/' . $submissionId);
                if ($link !== null) {
                    $lines[] = '';
                    $lines[] = t('Ver en el panel:') . ' ' . $link;
                }
                $this->mailer->send($notify, t('Nueva respuesta: {nombre}', ['nombre' => $name]), implode("\n", $lines), $sender);
            }
            $copyKey = 'form-copy:' . (int) $form['id'];
            if (($settings['copy_to_sender'] ?? false) && $sender !== null && $this->limiter->tooManyAttempts($copyKey, self::COPIES_PER_HOUR)) {
                $this->logger->warning('Tope de confirmaciones por hora alcanzado: se omite la copia al remitente', ['form_id' => (int) $form['id']]);
            } elseif (($settings['copy_to_sender'] ?? false) && $sender !== null) {
                $this->limiter->hit($copyKey, 3600);
                $this->mailer->send([$sender], t('Hemos recibido tu respuesta: {nombre}', ['nombre' => $name]),
                    t('Hemos recibido tu respuesta al formulario «{nombre}».', ['nombre' => $name]) . "\n\n" . self::line((string) $settings['success_message']) . "\n\n" . t('No respondas a este correo: es un aviso automático.'));
            }
        } catch (MailException $e) {
            $this->logger->warning('No se pudo enviar el aviso de un formulario', ['form_id' => (int) $form['id'], 'submission_id' => $submissionId, 'error' => $e->getMessage()]);
        }
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\r\n\t]+/', ' ', $text));
    }
}
