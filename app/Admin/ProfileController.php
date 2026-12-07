<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Database\Connection;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Security\AuditTrail;
use Kalyx\Domain\Site\Locale;
use Kalyx\Domain\User\UserRepository;

defined('KALYX_ENTRY') || exit;

/**
 * «Mi perfil»: el idioma del panel de cada usuario (ADR-0042, T5) y la verificación en dos pasos
 * de la propia cuenta (ADR-0049, F2). Cada uno solo cambia lo suyo y todo queda auditado.
 */
final class ProfileController
{
    public function __construct(
        private readonly AdminView $view,
        private readonly UserRepository $users,
        private readonly Translator $translator,
        private readonly Locale $locale,
        private readonly Connection $db,
        private readonly AuditTrail $audit,
        private readonly \Kalyx\Domain\User\TwoFactor $twoFactor,
        private readonly \Kalyx\Core\Security\Session $session,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly ?ApiController $api, // sin API en Community (ADR-0059)
    ) {
    }

    private const CODES_KEY = '_mfa_new_codes';

    public function show(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        return $this->view->page($request, 'profile', t('Mi perfil'), [
            'locales' => $this->translator->locales(),
            'current' => is_string($user['locale'] ?? null) ? $user['locale'] : '',
            'siteLocale' => $this->locale->site()->locale(),
            'mfaEnabled' => $enabled = $this->twoFactor->enabled((int) $user['id']),
            'mfaPending' => $enabled ? null : $this->twoFactor->pending($user, $this->profile->name()),
            'mfaRemaining' => $enabled ? $this->twoFactor->remainingCodes((int) $user['id']) : 0,
            'mfaRequired' => $this->twoFactor->requiredFor($user),
            // Los códigos de recuperación se muestran una sola vez, justo después de crearlos.
            'mfaCodes' => $this->takeCodes(),
            // Tokens personales de la API (v4, V4-e1).
            'api' => \Kalyx\Core\Edition::has('api') ? $this->api?->tokenData((int) $user['id'], (int) $user['id'], 'personal') : null,
        ]);
    }

    public function beginMfa(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        try {
            $this->twoFactor->begin($user, $this->profile->name());
        } catch (\Kalyx\Domain\User\UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url('/admin/profile#seguridad'));
    }

    public function confirmMfa(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        try {
            $codes = $this->twoFactor->confirm($user, (string) $request->input('code', ''), $request->ip(), $request->userAgent());
            $this->session->set(self::CODES_KEY, $codes);
            $this->view->flash('ok', t('Verificación en dos pasos activada. Guarda ahora tus códigos de recuperación.'));
        } catch (\Kalyx\Domain\User\UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url('/admin/profile#seguridad'));
    }

    public function disableMfa(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        if ($this->twoFactor->requiredFor($user)) {
            $this->view->flash('fail', t('Tu rol exige la verificación en dos pasos: no puedes desactivarla. Si has perdido el móvil, genera códigos nuevos o pide a un administrador que la restablezca.'));
            return Response::redirect($request->url('/admin/profile#seguridad'));
        }
        try {
            $this->twoFactor->disable($user, (string) $request->input('password', ''), (string) $request->input('code', ''), $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Verificación en dos pasos desactivada.'));
        } catch (\Kalyx\Domain\User\UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url('/admin/profile#seguridad'));
    }

    public function regenerateCodes(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        try {
            $codes = $this->twoFactor->regenerateCodes($user, (string) $request->input('password', ''), (string) $request->input('code', ''), $request->ip(), $request->userAgent());
            $this->session->set(self::CODES_KEY, $codes);
            $this->view->flash('ok', t('Códigos de recuperación nuevos: los anteriores ya no sirven.'));
        } catch (\Kalyx\Domain\User\UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url('/admin/profile#seguridad'));
    }

    /** @return list<string> */
    private function takeCodes(): array
    {
        $codes = $this->session->get(self::CODES_KEY);
        $this->session->remove(self::CODES_KEY);
        return is_array($codes) ? array_values(array_filter($codes, 'is_string')) : [];
    }

    public function saveLocale(Request $request): Response
    {
        $user = (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
        $chosen = (string) $request->input('locale', '');
        $locales = $this->translator->locales();
        $new = $chosen === '' ? null : (isset($locales[$chosen]) ? $chosen : false);
        // El aviso sale ya en el idioma recién elegido.
        $t = $this->translator->withLocale($new === null || $new === false ? $this->locale->site()->locale() : $new);
        if ($new === false) {
            $this->view->flash('fail', $t->t('Idioma no disponible.'));
            return Response::redirect($request->url('/admin/profile'));
        }
        $old = is_string($user['locale'] ?? null) ? $user['locale'] : null;
        if ($new !== $old) {
            $this->db->transaction(function () use ($user, $old, $new, $request): void {
                $this->users->setLocale((int) $user['id'], $new);
                $this->audit->record((int) $user['id'], 'user.locale_changed', 'user', (string) $user['id'], ['locale' => [$old, $new]], $request->ip(), $request->userAgent());
            });
        }
        $this->view->flash('ok', $t->t('Idioma del panel guardado.'));
        return Response::redirect($request->url('/admin/profile'));
    }
}
