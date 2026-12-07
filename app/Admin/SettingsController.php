<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Mail\MailException;
use Kalyx\Core\Mail\SmtpHost;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Page\PageException;
use Kalyx\Core\Config;
use Kalyx\Domain\Site\MailSettings;
use Kalyx\Domain\Site\PrivacyService;

defined('KALYX_ENTRY') || exit;

/**
 * Ajustes del sistema (system.settings). De momento: correo saliente (SMTP) con envío de
 * prueba a la dirección de quien lo configura (F11).
 */
final class SettingsController
{
    public function __construct(
        private readonly AdminView $view,
        private readonly MailSettings $mail,
        private readonly RateLimiter $limiter,
        private readonly PrivacyService $privacy,
        private readonly Config $config,
        private readonly \Kalyx\Core\I18n\Translator $translator,
        private readonly \Kalyx\Domain\Site\Locale $locale,
        private readonly \Kalyx\Domain\Site\SiteSettings $settings,
        private readonly \Kalyx\Core\Security\AuditTrail $audit,
        private readonly \Kalyx\Core\Database\Connection $db,
        private readonly \Kalyx\Domain\Site\SiteLanguages $languages,
        private readonly \Kalyx\Core\Modules\ModuleRegistry $modules,
        private readonly \Kalyx\Domain\Site\SiteIdentity $identity,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Core\Mail\Mailer $mailer,
        private readonly \Kalyx\Core\Support\Logger $logger,
        private readonly \Kalyx\Domain\User\TwoFactor $twoFactor,
        private readonly \Kalyx\Domain\User\UserRepository $users,
        private readonly \Kalyx\Core\Modules\ModuleRequirements $requirements,
        private readonly \Kalyx\Core\Security\Rbac $rbac,
    ) {
    }

    /** Roles con la verificación en dos pasos obligatoria (ADR-0049, F4). */
    public function saveSecurity(Request $request): Response
    {
        $roles = $request->input('mfa_roles', []);
        try {
            $this->twoFactor->setRequiredRoles($this->actor($request), is_array($roles) ? array_map('intval', array_filter($roles, 'is_string')) : [], $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Seguridad guardada.'));
        } catch (\Kalyx\Domain\User\UserManagementException $e) {
            $this->view->flash('fail', implode(' ', $e->errors()));
        }
        return Response::redirect($request->url('/admin/settings#seguridad'));
    }

    /** Datos del sitio (ADR-0046, D10): nombre, contacto y datos legales (v2, C13). */
    public function saveProfile(Request $request): Response
    {
        $legal = [];
        foreach (array_keys(\Kalyx\Domain\Site\SiteProfile::LEGAL_FIELDS) as $field) {
            $legal[$field] = (string) $request->input('legal_' . $field, '');
        }
        try {
            $changed = $this->profile->save((int) $this->actor($request)['id'], [
                'name' => (string) $request->input('site_name', ''),
                'contact_email' => (string) $request->input('contact_email', ''),
                'contact_phone' => (string) $request->input('contact_phone', ''),
                'publish_contact' => $request->input('publish_contact') === '1',
                'legal' => $legal,
            ], $request->ip(), $request->userAgent(), $this->modules->isActive('shop'));
        } catch (PageException $e) {
            foreach ($e->messages() as $m) {
                $this->view->flash('fail', $m);
            }
            return Response::redirect($request->url('/admin/settings#datos'));
        }
        $this->view->flash('ok', $changed === [] ? t('No había cambios.') : t('Datos del sitio guardados.'));
        // La política ya creada es contenido editable: no se reescribe, se avisa (D10).
        if (in_array('name', $changed, true) && $this->privacy->page() !== null) {
            $this->view->flash('warn', t('La política de privacidad ya creada no cambia sola: revisa en ella el nombre del sitio.'));
        }
        return Response::redirect($request->url('/admin/settings#datos'));
    }

    /** Dirección del sitio (ADR-0046, D2): la escrita en el formulario. */
    public function saveAddress(Request $request): Response
    {
        return $this->changeAddress($request, (string) $request->input('url', ''));
    }

    /**
     * «Usar esta dirección» (D3): la de la petición actual, que solo se acepta porque la confirma
     * un administrador con CSRF (la cabecera Host la controla el cliente).
     */
    public function useObservedAddress(Request $request): Response
    {
        $observed = \Kalyx\Domain\Site\SiteIdentity::observed($request);
        if ($observed === null) {
            $this->view->flash('fail', t('No se puede saber por qué dirección has entrado: escríbela a mano.'));
            return Response::redirect($request->url('/admin/settings#direccion'));
        }
        return $this->changeAddress($request, $observed);
    }

    /** «Forzar HTTPS» (D5): activarlo exige estar entrando ya por la dirección https:// del sitio. */
    public function saveHttps(Request $request): Response
    {
        $on = $request->input('force_https') === '1';
        try {
            $this->identity->setForceHttps((int) $this->actor($request)['id'], $on, $request, 'panel', $request->ip(), $request->userAgent());
            $this->view->flash('ok', $on ? t('HTTPS forzado: las visitas por http:// se redirigen a {url}.', ['url' => (string) $this->identity->url()]) : t('HTTPS ya no se fuerza.'));
        } catch (\InvalidArgumentException $e) {
            $this->view->flash('fail', $e->getMessage());
        }
        return Response::redirect($request->url('/admin/settings#direccion'));
    }

    private function changeAddress(Request $request, string $url): Response
    {
        try {
            $r = $this->identity->change((int) $this->actor($request)['id'], $url, 'panel', $request->ip(), $request->userAgent());
        } catch (\InvalidArgumentException $e) {
            $this->view->flash('fail', $e->getMessage());
            return Response::redirect($request->url('/admin/settings#direccion'));
        }
        $this->view->flash('ok', t('Dirección del sitio guardada: {url}', ['url' => $r['new']]));
        $path = (string) parse_url($r['new'], PHP_URL_PATH);
        if ($path !== $request->basePath()) {
            $this->view->flash('warn', t('La carpeta de la dirección ({ruta}) no es la de esta instalación ({carpeta}). Es correcto solo si hay un proxy delante que la cambia.',
                ['ruta' => $path === '' ? '/' : $path, 'carpeta' => $request->basePath() === '' ? '/' : $request->basePath()]));
        }
        if ($r['references'] !== []) {
            $labels = ['page' => t('Página'), 'part' => t('Parte'), 'menu' => t('Menú')];
            $names = array_map(static fn (array $ref): string => $labels[$ref['type']] . ' «' . $ref['name'] . '»', array_slice($r['references'], 0, 10));
            $this->view->flash('warn', t('Estos contenidos tienen enlaces escritos con la dirección anterior ({anterior}); revísalos: {lista}.',
                ['anterior' => (string) $r['old'], 'lista' => implode(', ', $names) . (count($r['references']) > 10 ? ' …' : '')]));
        }
        return Response::redirect($request->url('/admin/settings#direccion'));
    }

    /** Idioma del sitio (ADR-0042): textos del sistema en el sitio público, login y correos. */
    public function saveLocale(Request $request): Response
    {
        $actor = $this->actor($request);
        $chosen = (string) $request->input('locale', '');
        $old = $this->locale->site()->locale();
        if (!isset($this->translator->locales()[$chosen])) {
            $this->view->flash('fail', $this->locale->forUser($actor)->t('Idioma no disponible.'));
        } elseif ($chosen !== $old && (int) $this->db->scalar('SELECT COUNT(*) FROM pages WHERE locale = ?', [$chosen]) > 0) {
            // Sus páginas tienen prefijo (/en/…): hacerlo principal las dejaría sin dirección (ADR-0043).
            $this->view->flash('fail', $this->locale->forUser($actor)->t('Este ajuste cambia el idioma principal del sitio público, no el del panel. Hay páginas en ese idioma como idioma adicional, así que no puede pasar a ser el principal. Para cambiar el idioma del panel, ve a «Mi perfil».'));
        } else {
            if ($chosen !== $old) {
                $this->db->transaction(function () use ($actor, $chosen, $old, $request): void {
                    $this->settings->set(\Kalyx\Domain\Site\Locale::KEY, $chosen, (int) $actor['id']);
                    // El nuevo principal deja de ser adicional.
                    $extra = array_values(array_diff($this->languages->additional(), [$chosen]));
                    if ($extra !== $this->languages->additional()) {
                        $this->settings->set(\Kalyx\Domain\Site\SiteLanguages::KEY, $extra, (int) $actor['id']);
                    }
                    $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', \Kalyx\Domain\Site\Locale::KEY, ['locale' => [$old, $chosen]], $request->ip(), $request->userAgent());
                });
            }
            $this->view->flash('ok', $this->locale->forUser($actor)->t('Idioma del sitio guardado.'));
        }
        return Response::redirect($request->url('/admin/settings#idioma'));
    }

    /**
     * Idiomas adicionales del contenido (ADR-0043, M2). Solo de la lista de instalados; quitar
     * un idioma no borra sus páginas: dejan de servirse hasta que se vuelva a activar.
     */
    public function saveLanguages(Request $request): Response
    {
        $actor = $this->actor($request);
        $chosen = $request->input('languages', []);
        $installed = $this->translator->locales();
        $primary = $this->languages->primary();
        $new = [];
        foreach ($installed as $code => $name) {
            if ($code !== $primary && is_array($chosen) && in_array($code, $chosen, true)) {
                $new[] = $code;
            }
        }
        $old = $this->languages->additional();
        if ($new !== $old) {
            $this->db->transaction(function () use ($actor, $old, $new, $request): void {
                $this->settings->set(\Kalyx\Domain\Site\SiteLanguages::KEY, $new, (int) $actor['id']);
                $this->audit->record((int) $actor['id'], 'site.languages_changed', 'setting', \Kalyx\Domain\Site\SiteLanguages::KEY, ['languages' => [$old, $new]], $request->ip(), $request->userAgent());
            });
        }
        $this->view->flash('ok', $this->locale->forUser($actor)->t('Idiomas del sitio guardados.'));
        return Response::redirect($request->url('/admin/settings#idiomas'));
    }

    /** Activa o desactiva los módulos opcionales (A1): lista cerrada, auditado. */
    public function saveModules(Request $request): Response
    {
        $actor = $this->actor($request);
        $chosen = $request->input('modules', []);
        $chosen = is_array($chosen) ? $chosen : [];
        $old = $this->settings->get(\Kalyx\Core\Modules\ModuleRegistry::SETTING, []);
        $old = is_array($old) ? array_values(array_filter($old, 'is_string')) : [];
        $new = [];
        foreach ($this->modules->all() as $m) {
            $name = (string) $m['name'];
            if (($m['optional'] ?? false) && in_array($name, $chosen, true)) {
                $new[] = $name;
            }
        }
        // Dependencias y requisitos (v2, C1–C2): si falta algo, no se guarda nada.
        $errors = $new !== $old ? $this->requirements->validate($old, $new) : [];
        if ($errors !== []) {
            $t = $this->locale->forUser($actor);
            foreach ($errors as $label => $missing) {
                $this->view->flash('fail', $t->t('Para activar «{modulo}» falta: {lista}.', ['modulo' => $label, 'lista' => implode('; ', $missing)]));
            }
            return Response::redirect($request->url('/admin/settings#modulos'));
        }
        // Franja de la cuenta en todas las páginas (solo si el formulario trae el interruptor).
        $bar = \Kalyx\Domain\Customer\AccountMenu::BAR_SETTING;
        $barOld = $this->settings->get($bar, true) !== false;
        $barNew = $request->input('account_bar_shown') === '1' ? $request->input('account_bar') === '1' : $barOld;
        if ($barNew !== $barOld) {
            $this->db->transaction(function () use ($actor, $bar, $barOld, $barNew, $request): void {
                $this->settings->set($bar, $barNew, (int) $actor['id']);
                $this->audit->record((int) $actor['id'], 'settings.updated', 'setting', $bar, ['account_bar' => [$barOld, $barNew]], $request->ip(), $request->userAgent());
            });
        }
        if ($new !== $old) {
            $this->db->transaction(function () use ($actor, $old, $new, $request): void {
                $this->settings->set(\Kalyx\Core\Modules\ModuleRegistry::SETTING, $new, (int) $actor['id']);
                foreach (array_diff($new, $old) as $name) {
                    $this->audit->record((int) $actor['id'], 'module.enabled', 'module', $name, [], $request->ip(), $request->userAgent());
                }
                foreach (array_diff($old, $new) as $name) {
                    $this->audit->record((int) $actor['id'], 'module.disabled', 'module', $name, [], $request->ip(), $request->userAgent());
                }
            });
        }
        $this->view->flash('ok', $this->locale->forUser($actor)->t('Módulos guardados.'));
        return Response::redirect($request->url('/admin/settings#modulos'));
    }

    /** Permiso del usuario de la sesión (para enseñar enlaces a pantallas con otro permiso). */
    private function rbacCan(Request $request, string $permission): bool
    {
        return $this->rbac->can((int) $this->actor($request)['id'], $permission);
    }

    public function index(Request $request): Response
    {
        $smtp = $this->mail->load();
        $smtp['has_password'] = $smtp['password'] !== '';
        unset($smtp['password']); // nunca vuelve al navegador
        return $this->view->page($request, 'settings/index', t('Ajustes'), ['profile' => $this->profile->all(), 'roles' => $this->users->roles(), 'mfaRoles' => $this->twoFactor->requiredRoles(), 'mfaSelf' => $this->twoFactor->enabled((int) $this->actor($request)['id']), 'siteUrl' => $this->identity->url(), 'siteUrlSource' => $this->identity->source(),
            'observedUrl' => \Kalyx\Domain\Site\SiteIdentity::observed($request),
            'accountBar' => $this->settings->get(\Kalyx\Domain\Customer\AccountMenu::BAR_SETTING, true) !== false, 'basePath' => $request->basePath(),
            'forceHttps' => $this->identity->forceHttps(), 'canForceHttps' => $this->identity->canForceHttps($request), 'smtp' => $smtp, 'locales' => $this->translator->locales(), 'siteLocale' => $this->locale->site()->locale(), 'additional' => $this->languages->additional(), 'mailMethod' => $this->mail->method(), 'user' => $this->actor($request),
            'privacy' => $this->privacy->get(), 'policy' => $this->privacy->page(),
            'optionalModules' => array_values(array_filter($this->modules->all(), static fn (array $m): bool => (bool) ($m['optional'] ?? false))),
            'moduleFailures' => $this->modules->failures(),
            'canApi' => \Kalyx\Core\Edition::has('api') && $this->rbacCan($request, 'api.manage'),
            'activeModules' => array_map(static fn (array $m): string => (string) $m['name'], $this->modules->active()),
            'moduleStatus' => $this->requirements->overview(), 'shopActive' => $this->modules->isActive('shop')]);
    }

    /** Crea la página de la política con el texto estándar (borrador) y abre el editor visual. */
    public function createPolicy(Request $request): Response
    {
        try {
            $id = $this->privacy->createPolicy($this->actor($request), $this->profile->name(), $request->ip(), $request->userAgent(), $this->profile->contactEmail(), $this->profile->legal());
        } catch (PageException $e) {
            foreach ($e->messages() as $m) {
                $this->view->flash('fail', $m);
            }
            return Response::redirect($request->url('/admin/settings#privacidad'));
        }
        $this->view->flash('ok', t('Política creada en borrador: completa los datos entre corchetes, guarda y publícala desde la ficha de la página.'));
        return Response::redirect($request->url("/admin/pages/{$id}/editor"));
    }

    public function savePrivacy(Request $request): Response
    {
        try {
            $this->privacy->save($this->actor($request), $request->input('banner') === '1', (string) $request->input('banner_text', ''), $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Privacidad guardada.'));
        } catch (PageException $e) {
            foreach ($e->messages() as $m) {
                $this->view->flash('fail', $m);
            }
        }
        return Response::redirect($request->url('/admin/settings#privacidad'));
    }

    public function saveMail(Request $request): Response
    {
        try {
            $this->mail->save($this->actor($request), [
                'host' => $request->input('host', ''), 'port' => $request->input('port', ''), 'encryption' => $request->input('encryption', 'tls'),
                'username' => $request->input('username', ''), 'password' => $request->input('password', ''),
                'clear_password' => $request->input('clear_password') === '1',
                'from_email' => $request->input('from_email', ''), 'from_name' => $request->input('from_name', ''),
            ], $request->ip(), $request->userAgent());
            $this->view->flash('ok', t('Correo saliente guardado. Puedes enviar un correo de prueba.'));
            if (SmtpHost::isInternal((string) $request->input('host', ''))) {
                $this->view->flash('info', t('El servidor es una dirección interna: es correcto si es un relé de correo de tu propia red.'));
            }
        } catch (PageException $e) {
            foreach ($e->messages() as $m) {
                $this->view->flash('fail', $m);
            }
        }
        return Response::redirect($request->url('/admin/settings#correo'));
    }

    /** Correo de prueba a la dirección que se escriba (por defecto vacía): limitado a 5 cada 10 min. */
    public function testMail(Request $request): Response
    {
        $actor = $this->actor($request);
        $to = strtolower(trim((string) $request->input('test_to', '')));
        if ($to === '' || strlen($to) > 254 || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->view->flash('fail', t('Escribe una dirección de correo válida para la prueba.'));
            return Response::redirect($request->url('/admin/settings#correo'));
        }
        $key = 'mail-test:' . (int) $actor['id'];
        if ($this->limiter->tooManyAttempts($key, 5)) {
            $this->view->flash('fail', t('Demasiadas pruebas seguidas. Espera unos minutos.'));
            return Response::redirect($request->url('/admin/settings#correo'));
        }
        $this->limiter->hit($key, 600);
        // Queda constancia de a quién se envía cada prueba (puede ser una dirección ajena).
        $this->logger->info('Correo de prueba', ['to' => $to, 'user_id' => (int) $actor['id'], 'ip' => $request->ip()]);
        try {
            $this->mailer->send([$to], t('Prueba de correo de KALYX'),
                t('Si lees esto, el correo saliente de tu sitio funciona.') . "\n\n" . t('Enviado desde Ajustes → Correo saliente.'));
            $method = $this->mail->method();
            $this->view->flash('ok', $method === 'gmail' ? t('Correo de prueba enviado por Gmail a {email}.', ['email' => $to]) : ($method === 'smtp'
                ? t('Correo de prueba enviado por SMTP a {email}. Si no llega, revisa la carpeta de spam.', ['email' => $to])
                : t('Correo de prueba enviado con el correo del servidor a {email}. Si no llega, revisa la carpeta de spam.', ['email' => $to])));
        } catch (MailException $e) {
            $this->view->flash('fail', $e->getMessage());
        }
        return Response::redirect($request->url('/admin/settings#correo'));
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
