<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Security\RateLimiter;
use Kalyx\Domain\Ai\AiCatalog;
use Kalyx\Domain\Ai\AiException;
use Kalyx\Domain\Ai\AiService;

defined('KALYX_ENTRY') || exit;

/** Ajustes → Inteligencia artificial (ai.configure, ADR-0045): conexiones y sus usos. */
final class AiController
{
    public function __construct(
        private readonly AdminView $view,
        private readonly AiService $ai,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->ai->importLegacy(); // IA8: la clave de la traducción pasa sola a una conexión
        return $this->view->page($request, 'ai/index', t('Inteligencia artificial'), [
            'connections' => $this->ai->connections(),
            'uses' => $this->ai->uses(),
            'catalog' => AiCatalog::PROVIDERS,
            'providers' => $this->ai->providers(),
            'usage' => $this->ai->usage(30),
            'limits' => $this->ai->limits(),
        ]);
    }

    public function store(Request $request): Response
    {
        $errors = $this->ai->create($this->actor($request), $this->input($request, true), $request->ip(), $request->userAgent());
        return $this->done($request, $errors, t('Conexión creada.'));
    }

    public function update(Request $request): Response
    {
        $errors = $this->ai->update($this->actor($request), $this->id($request), $this->input($request, false), $request->ip(), $request->userAgent());
        return $this->done($request, $errors, t('Conexión guardada.'));
    }

    public function delete(Request $request): Response
    {
        $this->ai->delete($this->actor($request), $this->id($request), $request->ip(), $request->userAgent());
        return $this->done($request, [], t('Conexión eliminada.'));
    }

    public function limits(Request $request): Response
    {
        $use = (string) $request->attribute('use', '');
        $errors = $this->ai->setLimits($this->actor($request), $use, $request->input('hourly_limit', ''), $request->input('daily_limit', ''), $request->ip(), $request->userAgent());
        return $this->done($request, $errors, t('Límites guardados.'));
    }

    /** «Probar conexión»: como mucho 10 por hora y usuario (cada prueba gasta una petición). */
    public function test(Request $request): Response
    {
        $key = 'ai:test:' . (int) $this->actor($request)['id'];
        if ($this->limiter->tooManyAttempts($key, 10)) {
            return $this->done($request, [t('Demasiadas pruebas: espera un rato.')], '');
        }
        $this->limiter->hit($key, 3600);
        try {
            $this->ai->test($this->id($request));
            return $this->done($request, [], t('La conexión funciona.'));
        } catch (AiException $e) {
            return $this->done($request, [$e->getMessage()], '');
        }
    }

    /** @return array<string, mixed> */
    private function input(Request $request, bool $new): array
    {
        $in = [];
        foreach (['name', 'model', 'api_key', 'is_active'] as $k) {
            $in[$k] = (string) $request->input($k, '');
        }
        if ($new && preg_match('/^([a-z]{2,30}):\*$/', $in['model'], $m)) {
            $in['provider'] = $m[1]; // «Otro modelo…» de un proveedor con nombre libre (V3-a)
            $in['model'] = trim((string) $request->input('model_custom', ''));
        } elseif ($new) {
            $in['provider'] = AiCatalog::providerOf($in['model']) ?? ''; // el modelo de la lista dice el proveedor
        }
        $uses = $request->input('uses', []);
        $in['uses'] = is_array($uses) ? array_values(array_filter($uses, 'is_string')) : [];
        return $in;
    }

    /** @param list<string> $errors */
    private function done(Request $request, array $errors, string $ok): Response
    {
        foreach ($errors as $m) {
            $this->view->flash('fail', $m);
        }
        if ($errors === [] && $ok !== '') {
            $this->view->flash('ok', $ok);
        }
        return Response::redirect($request->url('/admin/ai'));
    }

    private function id(Request $request): int
    {
        $id = (string) $request->attribute('id', '');
        return ctype_digit($id) && strlen($id) <= 9 ? (int) $id : 0;
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
