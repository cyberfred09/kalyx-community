<?php
declare(strict_types=1);

namespace Modules\Translation\Admin;

use Kalyx\Admin\AdminView;
use Kalyx\Admin\AuthenticateMiddleware;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\RateLimiter;
use Modules\Translation\Domain\TranslationException;
use Modules\Translation\Domain\TranslationSettings;

defined('KALYX_ENTRY') || exit;

/** Configuración de la traducción asistida (translation.configure). */
final class TranslationController
{
    private const TEMPLATES = KALYX_ROOT . '/modules/Translation/templates';

    public function __construct(
        private readonly AdminView $view,
        private readonly TranslationSettings $settings,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->view->page($request, 'index', t('Traducción asistida'), ['config' => $this->settings->view()], 200, self::TEMPLATES);
    }

    public function save(Request $request): Response
    {
        $input = [];
        foreach (['provider', 'mymemory_email', 'deepl_key', 'microsoft_key', 'microsoft_region', 'clear_deepl', 'clear_microsoft', 'glossary', 'cap_mymemory', 'cap_deepl', 'cap_microsoft'] as $k) {
            $input[$k] = (string) $request->input($k, '');
        }
        $errors = $this->settings->save($this->actor($request), $input, $request->ip(), $request->userAgent());
        foreach ($errors as $m) {
            $this->view->flash('fail', $m);
        }
        if ($errors === []) {
            $this->view->flash('ok', t('Configuración guardada.'));
        }
        return Response::redirect($request->url('/admin/translation'));
    }

    /** «Probar conexión» del proveedor elegido (máx. 10 por hora y usuario). */
    public function test(Request $request): Response
    {
        $name = (string) $request->input('provider', '');
        if (!in_array($name, TranslationSettings::providers(), true)) {
            $this->view->flash('fail', t('Proveedor no válido.'));
            return Response::redirect($request->url('/admin/translation'));
        }
        $key = 'translation:test:' . (int) $this->actor($request)['id'];
        if ($this->limiter->tooManyAttempts($key, 10)) {
            $this->view->flash('fail', t('Demasiadas pruebas: espera un rato.'));
            return Response::redirect($request->url('/admin/translation'));
        }
        $this->limiter->hit($key, 3600);
        $provider = $this->settings->provider($name);
        try {
            $provider->test();
            $this->view->flash('ok', t('Conexión correcta con {proveedor}.', ['proveedor' => $provider->label()]));
        } catch (TranslationException $e) {
            $this->view->flash('fail', $e->getMessage());
        }
        return Response::redirect($request->url('/admin/translation'));
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
