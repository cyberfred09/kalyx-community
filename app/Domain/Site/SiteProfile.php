<?php
declare(strict_types=1);

namespace Kalyx\Domain\Site;

use Kalyx\Core\Config;
use Kalyx\Core\Database\Connection;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Page\PageException;

defined('KALYX_ENTRY') || exit;

/**
 * Datos del sitio (ADR-0046, D10–D11): nombre, correo y teléfono de contacto, editables en
 * Ajustes. El nombre sale de `site.name` con `app.name` del Wizard como respaldo.
 *
 * Datos legales (v2, comercio C13): razón social, NIF/CIF y dirección postal, en `site.legal`. El
 * correo, el teléfono y los datos legales son opcionales salvo con la tienda activa (C2): entonces
 * commerceGaps() dice qué falta y save() no deja vaciarlos.
 */
final class SiteProfile
{
    public const NAME = 'site.name';
    public const CONTACT_EMAIL = 'site.contact_email';
    public const CONTACT_PHONE = 'site.contact_phone';
    /** Publicar los datos para los buscadores (JSON-LD Organization, ADR-0048 C2); por defecto, sí. */
    public const PUBLISH = 'site.publish_contact';
    public const LEGAL = 'site.legal';
    /** Campos de los datos legales => longitud máxima. */
    public const LEGAL_FIELDS = ['legal_name' => 160, 'tax_id' => 20, 'line1' => 200, 'line2' => 200, 'city' => 100, 'postal_code' => 16, 'region' => 100, 'country' => 2];
    public const NAME_MAX = 120;
    public const EMAIL_MAX = 190;
    public const PHONE_MAX = 32;

    public function __construct(
        private readonly SiteSettings $settings,
        private readonly Config $config,
        private readonly Connection $db,
        private readonly AuditTrail $audit,
    ) {
    }

    /** Nombre del sitio. Si no se pueden leer los ajustes (p. ej. BD caída), el del Wizard. */
    public function name(): string
    {
        try {
            $name = $this->settings->get(self::NAME);
        } catch (\Throwable) {
            $name = null;
        }
        if (is_string($name) && trim($name) !== '') {
            return $name;
        }
        $fallback = trim((string) $this->config->get('app.name', ''));
        return $fallback !== '' ? $fallback : 'KALYX CMS';
    }

    public function contactEmail(): string
    {
        $v = $this->settings->get(self::CONTACT_EMAIL);
        return is_string($v) ? $v : '';
    }

    public function contactPhone(): string
    {
        $v = $this->settings->get(self::CONTACT_PHONE);
        return is_string($v) ? $v : '';
    }

    public function publishContact(): bool
    {
        return $this->settings->get(self::PUBLISH) !== false;
    }

    /** @return array<string, string> datos legales (C13); cadenas vacías si faltan */
    public function legal(): array
    {
        $v = $this->settings->get(self::LEGAL);
        $out = [];
        foreach (array_keys(self::LEGAL_FIELDS) as $field) {
            $out[$field] = is_array($v) && is_string($v[$field] ?? null) ? $v[$field] : '';
        }
        return $out;
    }

    /** @return array{name: string, contact_email: string, contact_phone: string, publish_contact: bool, legal: array<string, string>} */
    public function all(): array
    {
        return ['name' => $this->name(), 'contact_email' => $this->contactEmail(), 'contact_phone' => $this->contactPhone(), 'publish_contact' => $this->publishContact(), 'legal' => $this->legal()];
    }

    /**
     * Lo que falta para vender (C2, C13): correo y teléfono de contacto, razón social, NIF y
     * dirección postal. Lista vacía = completo.
     *
     * @param array<string, mixed>|null $data datos a comprobar (por defecto, los guardados)
     * @return list<string>
     */
    public function commerceGaps(?array $data = null): array
    {
        $data ??= $this->all();
        $legal = is_array($data['legal'] ?? null) ? $data['legal'] : [];
        $gaps = [];
        foreach ([
            [(string) ($data['contact_email'] ?? ''), t('el correo de contacto')],
            [(string) ($data['contact_phone'] ?? ''), t('el teléfono de contacto')],
            [(string) ($legal['legal_name'] ?? ''), t('la razón social')],
            [(string) ($legal['tax_id'] ?? ''), t('el NIF/CIF')],
        ] as [$value, $label]) {
            if ($value === '') {
                $gaps[] = $label;
            }
        }
        if (($legal['line1'] ?? '') === '' || ($legal['city'] ?? '') === '' || ($legal['postal_code'] ?? '') === '' || ($legal['country'] ?? '') === '') {
            $gaps[] = t('la dirección postal (dirección, ciudad, código postal y país)');
        }
        return $gaps;
    }

    /**
     * Bloque JSON-LD «Organization» para las páginas públicas (C2), o null si está desactivado.
     * Escapa <, >, & y comillas para que el contenido no pueda cerrar la etiqueta <script>.
     */
    public function organizationJsonLd(?string $siteUrl): ?string
    {
        try {
            if (!$this->publishContact()) {
                return null;
            }
            $data = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $this->name()];
            if ($siteUrl !== null) {
                $data['url'] = $siteUrl . '/';
            }
            if (($email = $this->contactEmail()) !== '') {
                $data['email'] = $email;
            }
            if (($phone = $this->contactPhone()) !== '') {
                $data['telephone'] = $phone;
            }
            // Datos legales (v2, C13): razón social, NIF y dirección postal, si están.
            $legal = $this->legal();
            if ($legal['legal_name'] !== '') {
                $data['legalName'] = $legal['legal_name'];
            }
            if ($legal['tax_id'] !== '') {
                $data['taxID'] = $legal['tax_id'];
            }
            if ($legal['line1'] !== '' && $legal['city'] !== '') {
                $data['address'] = array_filter([
                    '@type' => 'PostalAddress',
                    'streetAddress' => trim($legal['line1'] . ' ' . $legal['line2']),
                    'postalCode' => $legal['postal_code'],
                    'addressLocality' => $legal['city'],
                    'addressRegion' => $legal['region'],
                    'addressCountry' => $legal['country'],
                ], static fn (string $v): bool => $v !== '');
            }
        } catch (\Throwable) {
            return null;
        }
        return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
    }

    /**
     * Valida y guarda los datos; audita solo los campos que cambian (no son secretos).
     *
     * @param array<string, mixed> $in name, contact_email, contact_phone y, opcionales, publish_contact
     *                                  y legal (array con LEGAL_FIELDS; si no viene, no cambia)
     * @param bool $commerce la tienda está activa: el contacto y los datos legales son obligatorios
     * @return list<string> campos cambiados
     * @throws PageException con la lista de errores
     */
    public function save(?int $actorId, array $in, string $ip, string $ua, bool $commerce = false): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        $email = strtolower(trim((string) ($in['contact_email'] ?? '')));
        $phone = trim((string) preg_replace('/ {2,}/', ' ', (string) ($in['contact_phone'] ?? '')));
        $errors = [];
        if ($name === '' || mb_strlen($name) > self::NAME_MAX || preg_match('/[\x00-\x1f\x7f]/u', $name) || !mb_check_encoding($name, 'UTF-8')) {
            $errors[] = t('El nombre del sitio es obligatorio: hasta {n} caracteres, en una sola línea.', ['n' => self::NAME_MAX]);
        }
        if ($email !== '' && (strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[] = t('El correo de contacto no es válido.');
        }
        if ($phone !== '' && (strlen($phone) > self::PHONE_MAX || !preg_match('/^\+?[0-9 ().-]*[0-9][0-9 ().-]*$/', $phone))) {
            $errors[] = t('El teléfono solo puede tener números, espacios y los signos + - ( ) . (hasta {n} caracteres).', ['n' => self::PHONE_MAX]);
        }
        $current = $this->all();
        $legal = is_array($in['legal'] ?? null) ? $this->cleanLegal($in['legal'], $errors) : $current['legal'];
        $new = ['name' => $name, 'contact_email' => $email, 'contact_phone' => $phone,
            'publish_contact' => array_key_exists('publish_contact', $in) ? (bool) $in['publish_contact'] : $current['publish_contact'],
            'legal' => $legal];
        if ($errors === [] && $commerce && ($gaps = $this->commerceGaps($new)) !== []) {
            $errors[] = t('Con la tienda activa hacen falta: {lista}.', ['lista' => implode(', ', $gaps)]);
        }
        if ($errors !== []) {
            throw new PageException(array_values(array_unique($errors)));
        }
        $keys = ['name' => self::NAME, 'contact_email' => self::CONTACT_EMAIL, 'contact_phone' => self::CONTACT_PHONE, 'publish_contact' => self::PUBLISH, 'legal' => self::LEGAL];
        $diff = [];
        foreach ($new as $field => $value) {
            if ($current[$field] !== $value) {
                $diff[$field] = [$current[$field], $value];
            }
        }
        if ($diff !== []) {
            $this->db->transaction(function () use ($diff, $new, $keys, $actorId, $ip, $ua): void {
                foreach (array_keys($diff) as $field) {
                    $this->settings->set($keys[$field], $new[$field], $actorId);
                }
                $this->audit->record($actorId, 'site.profile_changed', 'setting', 'site.profile', $diff, $ip, $ua);
            });
        }
        return array_keys($diff);
    }

    /**
     * Normaliza y valida los datos legales: una línea cada uno, sin caracteres de control; NIF en
     * mayúsculas sin espacios; país ISO 3166-1 alfa-2.
     *
     * @param array<mixed> $in
     * @param list<string> $errors
     * @return array<string, string>
     */
    private function cleanLegal(array $in, array &$errors): array
    {
        $out = [];
        foreach (self::LEGAL_FIELDS as $field => $max) {
            $v = trim((string) preg_replace('/\s+/u', ' ', is_scalar($in[$field] ?? null) ? (string) $in[$field] : ''));
            if (!mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/u', $v) || mb_strlen($v) > $max) {
                $errors[] = t('Los datos legales tienen un campo demasiado largo o con caracteres no válidos.');
                $v = '';
            }
            $out[$field] = $v;
        }
        $out['tax_id'] = strtoupper(str_replace([' ', '-', '.'], '', $out['tax_id']));
        $out['country'] = strtoupper($out['country']);
        if ($out['tax_id'] !== '' && !preg_match('/^[A-Z0-9]{5,20}$/', $out['tax_id'])) {
            $errors[] = t('El NIF/CIF solo puede tener letras y números.');
        }
        if ($out['country'] !== '' && !preg_match('/^[A-Z]{2}$/', $out['country'])) {
            $errors[] = t('El país tiene que ser un código de dos letras (ES, PT, FR…).');
        }
        if ($out['postal_code'] !== '' && !preg_match('/^[A-Za-z0-9 -]{3,16}$/', $out['postal_code'])) {
            $errors[] = t('El código postal no es válido.');
        }
        return $out;
    }
}
