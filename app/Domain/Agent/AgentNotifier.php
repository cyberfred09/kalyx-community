<?php
declare(strict_types=1);

namespace Kalyx\Domain\Agent;

use Kalyx\Core\Http\HttpsClient;
use Kalyx\Core\Http\HttpsException;
use Kalyx\Core\Mail\MailException;
use Kalyx\Core\Mail\Mailer;
use Kalyx\Core\Security\Crypto;

defined('KALYX_ENTRY') || exit;

/**
 * Avisos al departamento (v3, V3-c2; A4, R6): correo a la dirección fija del nivel y mensaje de
 * Telegram al chat fijo del nivel con su bot. El destino sale siempre de la configuración: ni el
 * modelo ni el visitante lo eligen. El token del bot se guarda cifrado y nunca vuelve al panel.
 *
 * Telegram Bot API: POST https://api.telegram.org/bot<token>/sendMessage con JSON (chat_id, text
 * de 1–4096 caracteres, sin parse_mode: texto plano) → {"ok": true, "result": …} o
 * {"ok": false, "error_code": …, "description": …}.
 */
final class AgentNotifier
{
    public const TELEGRAM_HOST = 'api.telegram.org';
    private const TEXT_MAX = 4000;

    private readonly HttpsClient $http;

    public function __construct(
        private readonly Mailer $mailer,
        private readonly Crypto $crypto,
        ?HttpsClient $http = null,
    ) {
        $this->http = $http ?? new HttpsClient([self::TELEGRAM_HOST]);
    }

    public static function validTelegramToken(string $token): bool
    {
        return preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,64}$/', $token) === 1;
    }

    public static function validTelegramChat(string $chat): bool
    {
        return preg_match('/^(-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/', $chat) === 1;
    }

    public function encryptToken(string $token): string
    {
        return $this->crypto->encrypt($token);
    }

    public function mailReady(): bool
    {
        return $this->mailer->isConfigured();
    }

    /**
     * Canales configurados y activados en el nivel.
     *
     * @param array<string, mixed> $config AgentLevels::get()
     * @return list<'email'|'telegram'>
     */
    public static function channels(array $config): array
    {
        $out = [];
        if (in_array('notify_email', $config['tools'], true) && $config['notify']['email'] !== '') {
            $out[] = 'email';
        }
        if (in_array('notify_telegram', $config['tools'], true) && $config['notify']['telegram_chat'] !== '' && $config['notify']['telegram_token'] !== '') {
            $out[] = 'telegram';
        }
        return $out;
    }

    /**
     * Envía por los canales activos. Devuelve, por canal, null si fue bien o el motivo del fallo.
     *
     * @param array<string, mixed> $config
     * @param list<'email'|'telegram'>|null $only
     * @return array<string, string|null>
     */
    public function send(array $config, string $subject, string $text, ?array $only = null): array
    {
        $out = [];
        foreach ($only ?? self::channels($config) as $channel) {
            try {
                $channel === 'email' ? $this->email($config, $subject, $text) : $this->telegram($config, $subject . "\n\n" . $text);
                $out[$channel] = null;
            } catch (\Throwable $e) {
                $out[$channel] = mb_substr($e->getMessage(), 0, 200);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $config */
    private function email(array $config, string $subject, string $text): void
    {
        $to = (string) $config['notify']['email'];
        if ($to === '' || !$this->mailer->isConfigured()) {
            throw new MailException('mail not configured');
        }
        $this->mailer->send([$to], mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 150), $text);
    }

    /** @param array<string, mixed> $config */
    private function telegram(array $config, string $text): void
    {
        $chat = (string) $config['notify']['telegram_chat'];
        $token = $config['notify']['telegram_token'] !== '' ? $this->crypto->decrypt((string) $config['notify']['telegram_token']) : '';
        if (!self::validTelegramToken($token) || !self::validTelegramChat($chat)) {
            throw new \RuntimeException('telegram not configured');
        }
        $body = json_encode(['chat_id' => preg_match('/^-?\d+$/', $chat) ? (int) $chat : $chat, 'text' => mb_substr($text, 0, self::TEXT_MAX),
            'link_preview_options' => ['is_disabled' => true]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try {
            $res = $this->http->request('POST', 'https://' . self::TELEGRAM_HOST . '/bot' . $token . '/sendMessage', ['Content-Type' => 'application/json'], $body);
        } catch (HttpsException) {
            throw new \RuntimeException('telegram unreachable'); // sin el mensaje original: podría llevar la URL con el token
        }
        $json = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($json) || ($json['ok'] ?? false) !== true) {
            $desc = is_array($json) && is_string($json['description'] ?? null) ? $json['description'] : '';
            throw new \RuntimeException('telegram ' . $res['status'] . ($desc !== '' ? ': ' . str_replace($token, '***', $desc) : ''));
        }
    }
}
