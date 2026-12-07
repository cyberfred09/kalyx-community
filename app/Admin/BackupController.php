<?php
declare(strict_types=1);

namespace Kalyx\Admin;

use Kalyx\Core\Http\Request;
use Kalyx\Core\Http\Response;
use Kalyx\Domain\Backup\BackupException;
use Kalyx\Domain\Backup\BackupService;

defined('KALYX_ENTRY') || exit;

/**
 * Copias de seguridad en el panel (ADR-0050, B3–B4), con el permiso system.backup.
 *
 * Crear: el formulario empieza el trabajo y la página va pidiendo pasos (POST con CSRF, JSON)
 * de como mucho 10 s cada uno, sin consola ni cron. Sin JavaScript, un botón «Continuar».
 * Descargar: sale de PHP (no hay URL directa a storage/) y queda auditado.
 */
final class BackupController
{
    private const RESTORE_KEY = '_backup_restore';
    private const UPLOAD_CHUNK = 8 * 1048576;

    public function __construct(
        private readonly BackupService $backups,
        private readonly AdminView $view,
        private readonly \Kalyx\Core\Application $app,
        private readonly \Kalyx\Core\Database\Connection $db,
        private readonly \Kalyx\Core\Config $config,
        private readonly \Kalyx\Core\Security\Session $session,
        private readonly \Kalyx\Core\Security\Auth $auth,
        private readonly \Kalyx\Domain\User\TwoFactor $twoFactor,
        private readonly \Kalyx\Domain\User\UserRepository $users,
        private readonly \Kalyx\Domain\Site\SiteProfile $profile,
        private readonly \Kalyx\Core\Security\RateLimiter $limiter,
    ) {
    }

    // ------------------------------------------------------------ Restaurar (B6–B7)

    /** Elegir la copia: una guardada (?name=) o una subida (?upload=). */
    public function restoreForm(Request $request): Response
    {
        if ($denied = $this->requireFullAccess($request)) {
            return $denied;
        }
        $name = (string) $request->query('name', '');
        $upload = (string) $request->query('upload', '');
        $source = $name !== '' && $this->backups->path($name) !== null ? 'name:' . $name
            : ($upload !== '' && $this->backups->uploadPath($upload) !== null ? 'upload:' . $upload : null);
        return $this->view->page($request, 'backups/restore', t('Restaurar una copia'), ['step' => $source === null ? 'choose' : 'passphrase',
            'source' => $source, 'label' => $source === null ? '' : ($name !== '' ? $name : t('Copia subida')), 'summary' => null]);
    }

    /** Subida por trozos (POST con el cuerpo en crudo): ?offset=N; el primer trozo crea el id. */
    public function upload(Request $request): Response
    {
        if (!($this->actor($request)['is_full_access'] ?? false)) {
            return Response::json(['error' => t('Solo un usuario con acceso total puede restaurar copias.')], 403);
        }
        $id = (string) $request->query('id', '');
        $offset = (int) $request->query('offset', 0);
        $chunk = $request->body();
        if (strlen($chunk) > self::UPLOAD_CHUNK) {
            return Response::json(['error' => t('Trozo demasiado grande.')], 413);
        }
        try {
            $id = $this->backups->appendUpload($id === '' ? null : $id, $offset, $chunk);
        } catch (BackupException $e) {
            return Response::json(['error' => $e->getMessage()], 422);
        }
        return Response::json(['id' => $id, 'size' => $offset + strlen($chunk)]);
    }

    /** Comprueba la copia con la frase (sin tocar nada) y muestra el resumen. */
    public function inspect(Request $request): Response
    {
        if ($denied = $this->requireFullAccess($request)) {
            return $denied;
        }
        $source = (string) $request->input('source', '');
        $path = $this->sourcePath($source);
        if ($path === null) {
            return $this->redirectWith($request, 'fail', t('Esa copia no existe.'));
        }
        $key = 'backup-pass:' . $request->ip();
        if ($this->limiter->tooManyAttempts($key, 10)) {
            return $this->redirectWith($request, 'fail', t('Demasiados intentos con una frase de paso incorrecta. Vuelve a intentarlo dentro de una hora.'));
        }
        try {
            $r = (new \Kalyx\Domain\Backup\BackupRestorer($this->app->root(), $this->db))->inspect($path, (string) $request->input('passphrase', ''));
        } catch (BackupException $e) {
            $this->limiter->hit($key, 3600);
            $this->view->flash('fail', $e->getMessage());
            return Response::redirect($request->url('/admin/backups/restore') . '?' . http_build_query(str_starts_with($source, 'name:') ? ['name' => substr($source, 5)] : ['upload' => substr($source, 7)]));
        }
        $m = $r['manifest'];
        $summary = [
            'site_name' => (string) ($m['site_name'] ?? ''), 'site_url' => (string) ($m['site_url'] ?? ''), 'created_at' => (string) ($m['created_at'] ?? ''),
            'kalyx_version' => (string) ($m['kalyx_version'] ?? ''), 'engine' => (string) ($m['engine'] ?? ''), 'media' => !empty($m['media']),
            'pages' => (int) ($m['tables']['pages'] ?? 0), 'users' => (int) ($m['tables']['users'] ?? 0), 'files' => (int) ($m['files'] ?? 0),
            'has_key' => $r['has_key'], 'key_differs' => $r['has_key'] && !hash_equals((string) $r['key'], (string) $this->config->get('app.key', '')),
        ];
        $this->session->set(self::RESTORE_KEY, ['source' => $source, 'summary' => $summary, 'at' => time()]);
        return $this->view->page($request, 'backups/restore', t('Restaurar una copia'), ['step' => 'confirm', 'source' => $source,
            'label' => str_starts_with($source, 'name:') ? substr($source, 5) : t('Copia subida'), 'summary' => $summary,
            'siteName' => $this->profile->name(), 'mfa' => $this->twoFactor->enabled((int) $this->actor($request)['id'])]);
    }

    /**
     * Restaura (B6): contraseña (y código si tiene 2FA) en el momento, el nombre del sitio escrito,
     * copia automática del estado actual con la misma frase y, después, todas las sesiones cerradas.
     */
    public function restore(Request $request): Response
    {
        if ($denied = $this->requireFullAccess($request)) {
            return $denied;
        }
        $actor = $this->actor($request);
        $pending = $this->session->get(self::RESTORE_KEY);
        $source = (string) $request->input('source', '');
        if (!is_array($pending) || ($pending['source'] ?? null) !== $source || (int) ($pending['at'] ?? 0) < time() - 1800 || ($path = $this->sourcePath($source)) === null) {
            return $this->redirectWith($request, 'fail', t('Vuelve a elegir la copia y a comprobarla.'));
        }
        $errors = [];
        $fresh = $this->users->findById((int) $actor['id']);
        if ($fresh === null || !\Kalyx\Core\Security\Auth::verifyPassword((string) $request->input('password', ''), (string) $fresh['password_hash'])) {
            $errors[] = t('La contraseña no es correcta.');
        }
        if ($this->twoFactor->enabled((int) $actor['id']) && $this->twoFactor->verify((int) $actor['id'], (string) $request->input('code', '')) === null) {
            $errors[] = t('El código no es correcto.');
        }
        if (trim((string) $request->input('confirm_name', '')) !== $this->profile->name()) {
            $errors[] = t('Escribe el nombre del sitio exactamente como aparece para confirmar.');
        }
        $passphrase = (string) $request->input('passphrase', '');
        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->view->flash('fail', $error);
            }
            return $this->redirectWith($request, 'fail', t('No se ha restaurado nada.'));
        }
        @set_time_limit(0);
        $restorer = new \Kalyx\Domain\Backup\BackupRestorer($this->app->root(), $this->db);
        $limitKey = 'backup-pass:' . $request->ip();
        if ($this->limiter->tooManyAttempts($limitKey, 10)) {
            return $this->redirectWith($request, 'fail', t('Demasiados intentos con una frase de paso incorrecta. Vuelve a intentarlo dentro de una hora.'));
        }
        try {
            // Primero la frase: la copia automática previa se cifra con ella y tiene que ser la buena.
            $restorer->inspect($path, $passphrase);
        } catch (BackupException $e) {
            $this->limiter->hit($limitKey, 3600);
            return $this->redirectWith($request, 'fail', $e->getMessage() . ' ' . t('No se ha restaurado nada.'));
        }
        try {
            // Copia del estado actual, con la misma frase, para poder volver atrás.
            $safety = $this->backups->step($this->backups->start($actor, $passphrase, $passphrase, true, true, true), null, $request->ip(), $request->userAgent())['name'];
            $result = $restorer->restore($path, $passphrase, (string) $this->config->get('app.key', ''),
                $request->input('use_key', '1') === '1', (string) $actor['email'], 'panel', $request->ip(), $request->userAgent());
        } catch (BackupException $e) {
            return $this->redirectWith($request, 'fail', $e->getMessage() . (isset($safety) ? ' ' . t('Si el sitio ha quedado mal, restaura la copia automática {nombre}.', ['nombre' => (string) $safety]) : ''));
        }
        if ($result['app_key'] !== null) {
            \Kalyx\Core\ConfigFile::update($this->app->root(), 'app', ['key' => $result['app_key']]);
        }
        $this->backups->rememberRestore($result, (string) $safety);
        if (str_starts_with($source, 'upload:')) {
            @unlink($path);
        }
        $this->auth->logout();
        return Response::redirect($request->url('/admin/login') . '?restored=1');
    }

    private function sourcePath(string $source): ?string
    {
        return match (true) {
            str_starts_with($source, 'name:') => $this->backups->path(substr($source, 5)),
            str_starts_with($source, 'upload:') => $this->backups->uploadPath(substr($source, 7)),
            default => null,
        };
    }

    private function requireFullAccess(Request $request): ?Response
    {
        if (($this->actor($request)['is_full_access'] ?? false) !== true) {
            return $this->redirectWith($request, 'fail', t('Solo un usuario con acceso total puede restaurar copias.'));
        }
        return null;
    }

    public function index(Request $request): Response
    {
        return $this->view->page($request, 'backups/index', t('Copias de seguridad'), [
            'backups' => $this->backups->list(),
            'running' => $this->backups->running(),
            'mediaSize' => $this->backups->mediaSize(),
            'keep' => $this->backups->keep(),
            'free' => ($free = @disk_free_space($this->backups->directory())) === false ? null : (int) $free,
        ]);
    }

    public function start(Request $request): Response
    {
        if ($this->backups->running() !== null) {
            $this->view->flash('fail', t('Ya hay una copia en curso.'));
            return Response::redirect($request->url('/admin/backups'));
        }
        try {
            $id = $this->backups->start($this->actor($request), (string) $request->input('passphrase', ''), (string) $request->input('passphrase_confirm', ''),
                $request->input('media') === '1', $request->input('app_key') === '1');
        } catch (BackupException $e) {
            $this->view->flash('fail', $e->getMessage());
            return Response::redirect($request->url('/admin/backups'));
        }
        return Response::redirect($request->url('/admin/backups') . '?job=' . $id);
    }

    /** Un paso del trabajo: JSON para el script de la página; sin JavaScript, vuelve a la lista. */
    public function step(Request $request): Response
    {
        $id = (string) $request->attribute('id', '');
        try {
            $r = $this->backups->step($id, BackupService::STEP_SECONDS, $request->ip(), $request->userAgent());
        } catch (BackupException $e) {
            $this->backups->cancel($id);
            return $request->wantsJson()
                ? Response::json(['error' => $e->getMessage()], 422)
                : $this->redirectWith($request, 'fail', $e->getMessage());
        }
        if ($r['finished']) {
            $this->view->flash('ok', t('Copia creada: {nombre}. Descárgala y guárdala fuera del servidor.', ['nombre' => (string) $r['name']]));
        }
        if ($request->wantsJson()) {
            return Response::json($r);
        }
        return Response::redirect($request->url('/admin/backups') . ($r['finished'] ? '' : '?job=' . $id));
    }

    public function cancel(Request $request): Response
    {
        $this->backups->cancel((string) $request->attribute('id', ''));
        return $this->redirectWith($request, 'ok', t('Copia cancelada.'));
    }

    public function download(Request $request): Response
    {
        $name = (string) $request->attribute('name', '');
        $path = $this->backups->path($name);
        if ($path === null) {
            return $this->redirectWith($request, 'fail', t('Esa copia no existe.'));
        }
        $this->backups->recordDownload((int) $this->actor($request)['id'], $name, $request->ip(), $request->userAgent());
        return Response::file($path, $name, 'application/octet-stream');
    }

    public function delete(Request $request): Response
    {
        $name = (string) $request->attribute('name', '');
        return $this->backups->delete((int) $this->actor($request)['id'], $name, $request->ip(), $request->userAgent())
            ? $this->redirectWith($request, 'ok', t('Copia borrada.'))
            : $this->redirectWith($request, 'fail', t('Esa copia no existe.'));
    }

    public function saveKeep(Request $request): Response
    {
        try {
            $this->backups->setKeep((int) $this->actor($request)['id'], (int) $request->input('keep', 0), $request->ip(), $request->userAgent());
            return $this->redirectWith($request, 'ok', t('Guardado.'));
        } catch (BackupException $e) {
            return $this->redirectWith($request, 'fail', $e->getMessage());
        }
    }

    private function redirectWith(Request $request, string $level, string $message): Response
    {
        $this->view->flash($level, $message);
        return Response::redirect($request->url('/admin/backups'));
    }

    /** @return array<string, mixed> */
    private function actor(Request $request): array
    {
        return (array) $request->attribute(AuthenticateMiddleware::USER_ATTRIBUTE);
    }
}
