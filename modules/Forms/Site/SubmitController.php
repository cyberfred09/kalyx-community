<?php
declare(strict_types=1);

namespace Modules\Forms\Site;

use Kalyx\Core\Config;
use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Middleware\SecurityHeadersMiddleware;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Escaper;
use Kalyx\Core\Security\Rbac;
use Kalyx\Domain\User\UserRepository;
use Kalyx\Domain\Page\PageRepository;
use Modules\Forms\Domain\FormException;
use Modules\Forms\Domain\SubmissionService;

defined('KALYX_ENTRY') || exit;

/**
 * POST /forms/{id}/enviar (ruta pública con withoutSessionCsrf: el token firmado del formulario
 * sustituye al CSRF de sesión, ADR-0032). Con form.js responde JSON; sin JavaScript, una página
 * sencilla con el resultado y un enlace de vuelta a la página del formulario.
 */
final class SubmitController
{
    public function __construct(
        private readonly SubmissionService $submissions,
        private readonly PageRepository $pages,
        private readonly Config $config,
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly Rbac $rbac,
        private readonly \Kalyx\Domain\Site\SiteLanguages $languages,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
    ) {
    }

    /**
     * ¿Envía alguien que gestiona formularios con la sesión del panel abierta? Puede probar sin el
     * límite de envíos por hora (el resto de comprobaciones se aplican igual). Mismas reglas que
     * AuthenticateMiddleware: usuario activo y sesión no revocada.
     */
    private function isFormManager(): bool
    {
        $id = $this->auth->id();
        $user = $id !== null ? $this->users->findActiveById($id) : null;
        return $user !== null
            && hash_equals(Auth::credentialStamp((string) $user['password_hash']), (string) $this->auth->stamp())
            && $this->rbac->can((int) $user['id'], 'form.manage');
    }

    public function submit(Request $request): Response
    {
        $id = (string) $request->attribute('id', '');
        $formId = ctype_digit($id) && strlen($id) <= 9 ? (int) $id : 0;
        $back = $this->backPage($request);
        try {
            $message = $this->submissions->submit($formId, $this->input($request), $request->ip(), $back['id'] ?? null, null, $this->isFormManager());
            return $request->wantsJson()
                ? self::json(['ok' => true, 'message' => $message])
                : $this->page($request, t('Enviado'), $message, [], $back, 200);
        } catch (FormException $e) {
            $errors = $e->errors();
            $general = $errors['_form'] ?? t('Revisa los campos marcados.');
            unset($errors['_form']);
            return $request->wantsJson()
                ? self::json(['ok' => false, 'message' => $general, 'errors' => (object) $errors], $e->status())
                : $this->page($request, t('No se ha podido enviar'), $general, array_values($errors), $back, $e->status());
        }
    }

    /** @return array<string, mixed> solo los campos del formulario y sus datos internos (_v, _t, trampa) */
    private function input(Request $request): array
    {
        $out = [];
        foreach ($request->allInput() as $key => $value) {
            if (is_string($key) && (preg_match('/^f_[a-z0-9]{8}$/', $key) || in_array($key, ['_v', '_t', SubmissionService::HONEYPOT], true))) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /** Página de origen (Referer del mismo sitio) para guardar de dónde vino y volver. @return array{id: int, url: string}|null */
    private function backPage(Request $request): ?array
    {
        $referer = (string) $request->header('referer', '');
        $parts = parse_url($referer);
        if (!is_array($parts) || ($parts['host'] ?? '') !== parse_url('http://' . $request->header('host', ''), PHP_URL_HOST)) {
            return null;
        }
        $base = $request->basePath();
        $path = (string) ($parts['path'] ?? '');
        if ($base !== '' && !str_starts_with($path, $base . '/') && $path !== $base) {
            return null;
        }
        // /en/contacto → idioma «en», slug «contacto» (ADR-0043). Los mensajes del envío salen
        // en el idioma de esa página (M4).
        [$locale, $slug] = $this->languages->split(substr($path, strlen($base)));
        if ($locale !== '') {
            \Kalyx\Core\I18n\Translator::use($this->languages->translator($locale));
        }
        $page = $slug === null || str_contains($slug, '/') ? null : $this->pages->findPublishedBySlug($slug, $locale);
        return ['id' => $page !== null ? (int) $page['id'] : 0, 'url' => $request->url($this->languages->path($locale, $page !== null ? $slug : null))];
    }

    /** @param list<string> $errors @param array{id: int, url: string}|null $back */
    private function page(Request $request, string $title, string $message, array $errors, ?array $back, int $status): Response
    {
        $e = static fn (string $v): string => Escaper::html($v);
        $list = $errors === [] ? '' : '<ul>' . implode('', array_map(static fn (string $m): string => '<li>' . $e($m) . '</li>', $errors)) . '</ul>';
        $html = '<!DOCTYPE html><html lang="' . $e(\Kalyx\Core\I18n\Translator::current()->locale()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . $e($title) . ' · ' . $e($this->profile->name()) . '</title>'
            . '<link rel="stylesheet" href="' . $e($request->url('/assets/css/site.css')) . '"></head><body><main class="k-form-result">'
            . '<h1>' . $e($title) . '</h1><p>' . $e($message) . '</p>' . $list
            . '<p><a class="k-button k-button-primary" href="' . $e($back['url'] ?? $request->url('/')) . '">' . $e($errors === [] && $status === 200 ? t('Volver') : t('Volver al formulario')) . '</a></p>'
            . '</main></body></html>';
        return Response::html($html, $status)->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex');
    }

    private static function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store');
    }
}
