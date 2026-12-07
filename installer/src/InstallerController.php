<?php
declare(strict_types=1);

namespace Kalyx\Installer;

use DateTimeZone;
use Kalyx\Core\Application;
use Kalyx\Core\Http\Request;
use Kalyx\Core\I18n\Translator;
use Kalyx\Core\Mail\ServerMailer;
use Kalyx\Core\Http\Response;
use Kalyx\Core\Middleware\SecurityHeadersMiddleware;
use Kalyx\Core\Security\Auth;
use Kalyx\Core\Security\Csrf;
use Kalyx\Core\Security\Session;
use Kalyx\Core\View;
use Kalyx\Domain\User\PasswordPolicy;

defined('KALYX_ENTRY') || exit;

/**
 * Wizard web de instalación.
 *
 *   1. /install           Requisitos + clave de instalación (storage/install.key)
 *   2. /install/database  Conexión y validación de PostgreSQL
 *   3. /install/admin     Sitio + superadmin → instalación atómica
 *   4. (respuesta final)  Resumen; /install queda bloqueado
 */
final class InstallerController
{
    private const S_KEY_OK = 'install.key_ok';
    private const S_DB = 'install.db';
    private const S_DB_REPORT = 'install.db_report';
    private const S_KEY_FAILS = 'install.key_fails';
    private const MAX_KEY_ATTEMPTS = 5;

    private const S_LOCALE = 'install.locale';
    private const S_RESTORE = 'install.restore';

    private readonly View $view;
    private ?Translator $tr = null;
    private ?Installer $installer = null;

    public function __construct(
        private readonly Application $app,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Auth $auth,
        private readonly Translator $translator,
    ) {
        $this->view = new View($app->root() . '/installer/templates');
    }

    /**
     * Idioma del Wizard (ADR-0042): el elegido en el primer paso (se guarda en la sesión) o, si
     * aún no se ha elegido, el que mejor encaja con el navegador. Siempre de la lista instalada.
     */
    private function tr(Request $request): Translator
    {
        if ($this->tr === null) {
            $chosen = $this->session->get(self::S_LOCALE);
            $this->tr = $this->translator->withLocale(is_string($chosen) ? $chosen : $this->translator->preferred((string) $request->header('Accept-Language', '')));
            Translator::use($this->tr); // también para la función global t()
        }
        return $this->tr;
    }

    private function installer(Request $request): Installer
    {
        return $this->installer ??= new Installer($this->app->root(), $this->tr($request));
    }

    // ---------------------------------------------------------------- Paso 1

    public function welcome(Request $request): Response
    {
        // Selector de idioma del primer paso: solo códigos de idiomas instalados.
        $lang = $request->query('lang');
        if (is_string($lang) && isset($this->translator->locales()[$lang])) {
            $this->session->set(self::S_LOCALE, $lang);
            return Response::redirect($request->url('/install'));
        }
        return $this->renderWelcome($request);
    }

    public function verifyKey(Request $request): Response
    {
        $checks = (new Requirements($this->app->root(), $this->tr($request)))->check($request);
        if (Requirements::hasFailures($checks)) {
            return $this->renderWelcome($request, null, 422);
        }

        $fails = (int) $this->session->get(self::S_KEY_FAILS, 0);
        if ($fails >= self::MAX_KEY_ATTEMPTS) {
            return $this->renderWelcome($request, $this->tr($request)->t('Demasiados intentos fallidos. Cierra el navegador y vuelve a empezar.'), 429);
        }

        if (!$this->installer($request)->verifyInstallKey((string) $request->input('install_key', ''))) {
            $this->session->set(self::S_KEY_FAILS, $fails + 1);
            usleep(500_000);
            return $this->renderWelcome($request, $this->tr($request)->t('La clave de instalación no es correcta.'), 422);
        }

        $this->session->regenerate();
        $this->session->set(self::S_KEY_OK, true);
        $this->session->remove(self::S_KEY_FAILS);
        return Response::redirect($request->url('/install/database'));
    }

    // ---------------------------------------------------------------- Paso 2

    public function databaseForm(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 2)) {
            return $redirect;
        }
        $saved = (array) $this->session->get(self::S_DB, []);
        unset($saved['password']);
        return $this->renderDatabase($request, $saved + $this->databaseDefaults());
    }

    public function databaseSubmit(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 2)) {
            return $redirect;
        }

        // Motor (ADR-0038): MySQL/MariaDB por defecto (lo habitual en hosting) o PostgreSQL.
        $driver = $request->input('driver', 'mysql') === 'pgsql' ? 'pgsql' : 'mysql';
        $port = trim((string) $request->input('port', ''));
        $form = [
            'driver' => $driver,
            'host' => trim((string) $request->input('host', '')),
            'port' => $port === '' ? ($driver === 'pgsql' ? 5432 : 3306) : (int) $port,
            'database' => trim((string) $request->input('database', '')),
            'username' => trim((string) $request->input('username', '')),
            'password' => (string) $request->input('password', ''),
        ];

        $errors = [];
        if (!preg_match('/^[A-Za-z0-9._\-]{1,253}$/', $form['host'])) {
            $errors[] = $this->tr($request)->t('Servidor no válido (solo letras, números, puntos y guiones).');
        }
        if ($form['port'] < 1 || $form['port'] > 65535) {
            $errors[] = $this->tr($request)->t('Puerto no válido.');
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{1,63}$/', $form['database'])) {
            $errors[] = $this->tr($request)->t('Nombre de base de datos no válido.');
        }
        if ($form['username'] === '' || strlen($form['username']) > 63) {
            $errors[] = $this->tr($request)->t('Indica el usuario de la base de datos.');
        }

        if (!extension_loaded($driver === 'pgsql' ? 'pdo_pgsql' : 'pdo_mysql')) {
            $errors[] = $this->tr($request)->t('Este servidor no tiene la extensión {extension} de PHP: elige el otro motor o pide al hosting que la active.', ['extension' => $driver === 'pgsql' ? 'pdo_pgsql' : 'pdo_mysql']);
        }

        $report = ['errors' => [], 'warnings' => [], 'info' => []];
        if ($errors === []) {
            $report = $this->installer($request)->inspectDatabase($form);
            $errors = $report['errors'];
        }

        if ($errors !== []) {
            $display = $form;
            unset($display['password']);
            return $this->renderDatabase($request, $display, $errors, $report, 422);
        }

        $this->session->set(self::S_DB, $form);
        $this->session->set(self::S_DB_REPORT, $report);
        // «Restaurar una copia» en lugar de una instalación nueva (ADR-0050, B8).
        return Response::redirect($request->url($request->input('mode') === 'restore' ? '/install/restore' : '/install/admin'));
    }

    // ---------------------------------------------------------------- Paso 3

    public function adminForm(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 3)) {
            return $redirect;
        }
        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = (string) $request->header('host', 'localhost');
        return $this->renderAdmin($request, [
            'site_name' => 'Mi sitio KALYX',
            'site_url' => $scheme . '://' . $host . $request->basePath(),
            'timezone' => date_default_timezone_get(),
            'email' => '',
            'first_name' => '',
            'last_name' => '',
        ]);
    }

    public function adminSubmit(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 3)) {
            return $redirect;
        }

        $form = [
            'site_name' => trim((string) $request->input('site_name', '')),
            'site_url' => trim((string) $request->input('site_url', '')),
            'timezone' => (string) $request->input('timezone', 'UTC'),
            'email' => strtolower(trim((string) $request->input('email', ''))),
            'first_name' => trim((string) $request->input('first_name', '')),
            'last_name' => trim((string) $request->input('last_name', '')),
        ];
        $password = (string) $request->input('password', '');
        $confirm = (string) $request->input('password_confirm', '');

        $errors = [];
        if ($form['site_name'] === '' || mb_strlen($form['site_name']) > 120) {
            $errors[] = $this->tr($request)->t('El nombre del sitio es obligatorio (máx. 120 caracteres).');
        }
        $scheme = strtolower((string) parse_url($form['site_url'], PHP_URL_SCHEME));
        if (filter_var($form['site_url'], FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
            $errors[] = $this->tr($request)->t('La URL del sitio debe ser una dirección http:// o https:// válida.');
        }
        if (!in_array($form['timezone'], DateTimeZone::listIdentifiers(), true)) {
            $errors[] = $this->tr($request)->t('Zona horaria no válida.');
        }
        if (filter_var($form['email'], FILTER_VALIDATE_EMAIL) === false || strlen($form['email']) > 255) {
            $errors[] = $this->tr($request)->t('Email no válido.');
        }
        if ($form['first_name'] === '' || mb_strlen($form['first_name']) > 100 || mb_strlen($form['last_name']) > 100) {
            $errors[] = $this->tr($request)->t('Indica el nombre (máx. 100 caracteres) y, opcionalmente, los apellidos.');
        }
        array_push($errors, ...PasswordPolicy::validate($password, $confirm, $form['email'], $this->tr($request)));

        if ($errors !== []) {
            return $this->renderAdmin($request, $form, $errors, 422);
        }

        try {
            $admin = $this->installer($request)->install(
                (array) $this->session->get(self::S_DB),
                ['name' => $form['site_name'], 'url' => $form['site_url'], 'timezone' => $form['timezone']],
                ['email' => $form['email'], 'first_name' => $form['first_name'], 'last_name' => $form['last_name'], 'password' => $password],
                $request->ip(),
                $request->userAgent()
            );
        } catch (InstallerException $e) {
            return $this->renderAdmin($request, $form, [$e->getMessage()], 500);
        }

        foreach ([self::S_KEY_OK, self::S_DB, self::S_DB_REPORT] as $key) {
            $this->session->remove($key);
        }
        $this->auth->login($admin['id'], $admin['stamp']);

        return $this->page($request, 'done', 4, /* @t */ 'Instalación completada', [
            'siteName' => $form['site_name'],
            'siteUrl' => rtrim($form['site_url'], '/') . '/',
            'email' => $form['email'],
            'secure' => $request->isSecure(),
            'mailMethod' => ServerMailer::available() && ServerMailer::defaultFrom($form['site_url']) !== '' ? 'server' : 'none',
            'fpm' => function_exists('fastcgi_finish_request'),
        ]);
    }

    // ---------------------------------------------------------------- Restaurar una copia (B8)

    public function restoreForm(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 3)) {
            return $redirect;
        }
        return $this->renderRestore($request);
    }

    /** Comprueba la copia elegida o subida con su frase y muestra el resumen. */
    public function restoreInspect(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 3)) {
            return $redirect;
        }
        $tr = $this->tr($request);
        $path = null;
        $chosen = (string) $request->input('file', '');
        $upload = $request->files()['backup'] ?? null;
        if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $upload['tmp_name'])) {
            $dir = $this->app->root() . '/storage/backups';
            @mkdir($dir, 0770, true);
            $path = $dir . '/.upload-' . bin2hex(random_bytes(8)) . '.kxb';
            if (!@move_uploaded_file((string) $upload['tmp_name'], $path)) {
                return $this->renderRestore($request, [$tr->t('No se ha podido guardar la copia subida.')], 422);
            }
            @chmod($path, 0600);
        } elseif (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            return $this->renderRestore($request, [$tr->t('La subida ha fallado (puede que el archivo supere el límite del servidor, {limite}). Cópialo por FTP a storage/backups/.', ['limite' => (string) ini_get('upload_max_filesize')])], 422);
        } elseif (in_array($chosen, $this->serverBackups(), true)) {
            $path = $this->app->root() . '/storage/backups/' . $chosen;
        }
        if ($path === null) {
            return $this->renderRestore($request, [$tr->t('Elige una copia del servidor o sube un archivo .kxb.')], 422);
        }
        try {
            $info = (new \Kalyx\Domain\Backup\BackupRestorer($this->app->root(), new \Kalyx\Core\Database\Connection((array) $this->session->get(self::S_DB))))->inspect($path, (string) $request->input('passphrase', ''));
        } catch (\Kalyx\Domain\Backup\BackupException $e) {
            $this->discardUpload($path);
            return $this->renderRestore($request, [$e->getMessage()], 422);
        } catch (Throwable $e) {
            $this->discardUpload($path);
            return $this->renderRestore($request, [$tr->t('Error inesperado durante la instalación: {detalle}', ['detalle' => $e->getMessage()])], 500);
        }
        $this->session->set(self::S_RESTORE, ['path' => $path, 'at' => time()]);
        return $this->renderRestore($request, [], 200, $info['manifest'] + ['has_key' => $info['has_key']]);
    }

    public function restoreConfirm(Request $request): Response
    {
        if ($redirect = $this->requireStep($request, 3)) {
            return $redirect;
        }
        $pending = $this->session->get(self::S_RESTORE);
        if (!is_array($pending) || !is_file((string) ($pending['path'] ?? '')) || (int) ($pending['at'] ?? 0) < time() - 1800) {
            return $this->renderRestore($request, [$this->tr($request)->t('Vuelve a elegir la copia y a comprobarla.')], 422);
        }
        $timezone = (string) $request->input('timezone', date_default_timezone_get());
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $timezone = 'UTC';
        }
        try {
            $r = $this->installer($request)->restore((array) $this->session->get(self::S_DB), (string) $pending['path'], (string) $request->input('passphrase', ''), $timezone, $request->ip(), $request->userAgent());
        } catch (InstallerException $e) {
            return $this->renderRestore($request, [$e->getMessage()], 500);
        }
        if (str_contains(basename((string) $pending['path']), '.upload-')) {
            @unlink((string) $pending['path']);
        }
        foreach ([self::S_KEY_OK, self::S_DB, self::S_DB_REPORT, self::S_RESTORE] as $key) {
            $this->session->remove($key);
        }
        return Response::redirect($request->url('/admin/login') . '?restored=1');
    }

    /**
     * Una copia subida en el Wizard que no pasa la comprobación se borra en el momento: antes de
     * instalar no hay tarea diaria que la limpie. Las copias puestas por FTP no se tocan.
     */
    private function discardUpload(string $path): void
    {
        if (str_starts_with(basename($path), '.upload-')) {
            @unlink($path);
        }
    }

    /** @return list<string> copias .kxb que hay en storage/backups (subidas por FTP) */
    private function serverBackups(): array
    {
        $out = [];
        foreach (glob($this->app->root() . '/storage/backups/kalyx-*.kxb') ?: [] as $file) {
            if (preg_match(\Kalyx\Domain\Backup\BackupService::FILE_PATTERN, basename($file))) {
                $out[] = basename($file);
            }
        }
        rsort($out);
        return $out;
    }

    /**
     * @param list<string> $errors
     * @param array<string, mixed>|null $summary manifiesto de la copia comprobada
     */
    private function renderRestore(Request $request, array $errors = [], int $status = 200, ?array $summary = null): Response
    {
        return $this->page($request, 'restore', 3, /* @t */ 'Restaurar una copia', [
            'errors' => $errors,
            'files' => $this->serverBackups(),
            'summary' => $summary,
            'limit' => (string) ini_get('upload_max_filesize'),
            'timezone' => date_default_timezone_get(),
        ], $status);
    }

    // ---------------------------------------------------------------- Soporte

    private function requireStep(Request $request, int $step): ?Response
    {
        if ($this->session->get(self::S_KEY_OK) !== true) {
            return Response::redirect($request->url('/install'));
        }
        if ($step >= 3 && !is_array($this->session->get(self::S_DB))) {
            return Response::redirect($request->url('/install/database'));
        }
        return null;
    }

    private function renderWelcome(Request $request, ?string $error = null, int $status = 200): Response
    {
        // Antes de comprobar: crear carpetas y reponer los .htaccess que falten (ADR-0037).
        $preparer = new ServerPreparer($this->app->root(), $this->tr($request));
        $prepared = $preparer->prepare();
        $checks = (new Requirements($this->app->root(), $this->tr($request)))->check($request);
        $blocked = Requirements::hasFailures($checks);
        $keyError = null;
        if (!$blocked) {
            try {
                $this->installer($request)->ensureInstallKey();
            } catch (InstallerException $e) {
                $keyError = $e->getMessage();
            }
        }

        $groups = [];
        foreach ($checks as $check) {
            $groups[$check['group']][] = $check;
        }

        return $this->page($request, 'welcome', 1, /* @t */ 'Requisitos del servidor', [
            'groups' => $groups,
            'blocked' => $blocked || $keyError !== null,
            'error' => $error ?? $keyError,
            'keyOk' => $this->session->get(self::S_KEY_OK) === true,
            'keyPath' => $this->installer($request)->keyPath(),
            'prepared' => $prepared,
            'unprepared' => $preparer->failed(),
        ], $status);
    }

    /**
     * @param array<string, mixed> $form
     * @param list<string> $errors
     * @param array{errors: list<string>, warnings: list<string>, info: list<string>}|null $report
     */
    private function renderDatabase(Request $request, array $form, array $errors = [], ?array $report = null, int $status = 200): Response
    {
        return $this->page($request, 'database', 2, /* @t */ 'Base de datos', [
            'form' => $form,
            'errors' => $errors,
            'report' => $report,
        ], $status);
    }

    /**
     * @param array<string, string> $form
     * @param list<string> $errors
     */
    private function renderAdmin(Request $request, array $form, array $errors = [], int $status = 200): Response
    {
        return $this->page($request, 'admin', 3, /* @t */ 'Sitio y administrador', [
            'form' => $form,
            'errors' => $errors,
            'dbReport' => (array) $this->session->get(self::S_DB_REPORT, []),
            'timezones' => DateTimeZone::listIdentifiers(),
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function page(Request $request, string $template, int $step, string $title, array $data, int $status = 200): Response
    {
        $tr = $this->tr($request);
        $common = [
            't' => static fn (string $text, array $params = [], ?string $context = null): string => $tr->t($text, $params, $context),
            'lang' => $tr->locale(),
            'locales' => $this->translator->locales(),
            'csrfField' => $this->csrf->field(),
            'nonce' => (string) $request->attribute(SecurityHeadersMiddleware::NONCE_ATTRIBUTE, ''),
            'url' => static fn (string $path): string => $request->url($path),
        ];
        $content = $this->view->render($template, $data + $common);

        $response = Response::html($this->view->render('layout', $common + [
            'content' => $content,
            'step' => $step,
            'title' => $tr->t($title),
            'version' => Application::VERSION,
        ]), $status);

        // Las páginas del instalador contienen datos sensibles: nunca en caché.
        return $response
            ->withHeader('Cache-Control', 'no-store, max-age=0')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** @return array<string, mixed> */
    private function databaseDefaults(): array
    {
        // MySQL/MariaDB por defecto si PHP puede usarlo; si no, PostgreSQL.
        $driver = extension_loaded('pdo_mysql') || !extension_loaded('pdo_pgsql') ? 'mysql' : 'pgsql';
        return [
            'driver' => $driver,
            'host' => 'localhost',
            'port' => '',
            'database' => '',
            'username' => '',
        ];
    }
}
