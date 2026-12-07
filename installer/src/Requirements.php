<?php
declare(strict_types=1);

namespace Kalyx\Installer;

use Kalyx\Core\Http\Request;
use Kalyx\Core\I18n\Translator;
use Kalyx\Domain\Media\MediaService;

defined('KALYX_ENTRY') || exit;

/**
 * Comprobaciones previas a la instalación (pre-flight).
 *
 * Incluye una prueba HTTP real contra el propio servidor: si /config, /storage,
 * /app o /database responden 200, el servidor está exponiendo código o secretos
 * y la instalación se bloquea.
 */
final class Requirements
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    private const PHP_MIN = '8.2.0';
    private const REQUIRED_EXTENSIONS = ['pdo', 'sodium', 'fileinfo', 'gd', 'mbstring', 'json', 'ctype'];
    /** Basta una (ADR-0038): MySQL/MariaDB o PostgreSQL. */
    private const DATABASE_EXTENSIONS = ['pdo_mysql' => 'MySQL / MariaDB', 'pdo_pgsql' => 'PostgreSQL'];
    private const RECOMMENDED_EXTENSIONS = [
        'Zend OPcache' => /* @t */ 'caché de código PHP (rendimiento)',
        'apcu' => /* @t */ 'caché en memoria L1',
        'intl' => /* @t */ 'formatos de fecha, moneda e idioma',
        'curl' => /* @t */ 'conectores de IA y webhooks (v3)',
    ];
    private const WRITABLE_DIRS = ['config', 'storage', 'storage/logs', 'storage/sessions', 'storage/cache', 'storage/app/receipts', 'storage/media', 'public/media'];
    /** Archivos internos que existen y NUNCA deben servirse por HTTP. */
    private const MUST_BE_BLOCKED = [
        'config/app.example.php',
        'storage/logs/.gitkeep',
        'app/bootstrap.php',
        'database/migrations/pgsql/0001_v1_core_schema.sql',
        'composer.json',
        'vendor/autoload.php',
    ];

    private readonly Translator $tr;

    /** @param Translator|null $translator idioma del Wizard (ADR-0042); por defecto, español */
    public function __construct(private readonly string $root, ?Translator $translator = null)
    {
        $this->tr = $translator ?? new Translator($root);
    }

    /** @param array<string, scalar> $params */
    private function t(string $text, array $params = []): string
    {
        return $this->tr->t($text, $params);
    }

    /** @return list<array{group: string, label: string, status: string, detail: string}> */
    public function check(Request $request): array
    {
        $results = [];

        $results[] = $this->item($this->t('Servidor'), 'PHP ' . PHP_VERSION,
            version_compare(PHP_VERSION, self::PHP_MIN, '>=') ? self::OK : self::FAIL,
            $this->t('Se requiere PHP {version} o superior', ['version' => self::PHP_MIN]));

        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $results[] = $this->item($this->t('Extensiones obligatorias'), $ext,
                extension_loaded($ext) ? self::OK : self::FAIL,
                extension_loaded($ext) ? $this->t('cargada') : $this->t('falta: instálala en PHP'));
        }
        $anyDatabase = false;
        foreach (self::DATABASE_EXTENSIONS as $ext => $engine) {
            $anyDatabase = $anyDatabase || extension_loaded($ext);
        }
        foreach (self::DATABASE_EXTENSIONS as $ext => $engine) {
            $results[] = $this->item($this->t('Extensiones obligatorias'), $ext,
                extension_loaded($ext) ? self::OK : ($anyDatabase ? self::WARN : self::FAIL),
                extension_loaded($ext) ? $this->t('cargada: se puede usar {motor}', ['motor' => $engine])
                    : ($anyDatabase ? $this->t('no cargada: no se podrá elegir {motor}', ['motor' => $engine]) : $this->t('falta: hace falta pdo_mysql o pdo_pgsql')));
        }
        foreach (self::RECOMMENDED_EXTENSIONS as $ext => $purpose) {
            $results[] = $this->item($this->t('Extensiones recomendadas'), $ext,
                extension_loaded($ext) ? self::OK : self::WARN, $this->t($purpose));
        }

        foreach (self::WRITABLE_DIRS as $dir) {
            $path = $this->root . '/' . $dir;
            $writable = is_dir($path) && is_writable($path);
            $results[] = $this->item($this->t('Permisos de escritura'), $dir . '/',
                $writable ? self::OK : self::FAIL,
                $writable ? $this->t('escribible por el servidor web') : $this->t('el usuario del servidor web debe poder escribir aquí'));
        }

        foreach (self::MUST_BE_BLOCKED as $relative) {
            $status = $this->probe($request, $relative);
            $results[] = $this->item($this->t('Aislamiento HTTP'), '/' . $relative, match (true) {
                $status === null => self::WARN,
                $status === 200 => self::FAIL,
                default => self::OK,
            }, match (true) {
                $status === null => $this->t('no se pudo comprobar automáticamente: verifica que devuelve 403'),
                $status === 200 => $this->t('EXPUESTO (HTTP 200): activa AllowOverride All o apunta el DocumentRoot a /public'),
                default => $this->t('bloqueado (HTTP {codigo})', ['codigo' => $status]),
            });
        }

        $results[] = $this->mediaExecution($request);

        array_push($results, ...$this->serverChecks($request));

        $results[] = $this->item($this->t('Conexión'), 'HTTPS',
            $request->isSecure() ? self::OK : self::WARN,
            $request->isSecure() ? $this->t('conexión cifrada') : $this->t('sin HTTPS: válido en red local, obligatorio en producción'));

        return $results;
    }

    /**
     * Medios públicos (ADR-0025): escribe en public/media un .php inofensivo, lo pide por HTTP y
     * lo borra. Si el servidor lo ejecuta, la instalación no es segura para subir archivos.
     *
     * @return array{group: string, label: string, status: string, detail: string}
     */
    private function mediaExecution(Request $request): array
    {
        $label = $this->t('/media/ no ejecuta scripts');
        $group = $this->t('Aislamiento HTTP');
        $dir = $this->root . '/public/media';
        if (!is_dir($dir) || !is_writable($dir)) {
            return $this->item($group, $label, self::FAIL, $this->t('public/media debe existir y ser escribible'));
        }
        $name = 'kalyx-probe-' . bin2hex(random_bytes(8)) . '.php';
        $marker = 'KALYX-EXEC-' . bin2hex(random_bytes(4));
        // El marcador solo aparece en la respuesta si PHP ejecuta el archivo (en el código fuente está partido).
        if (@file_put_contents("{$dir}/{$name}", "<?php echo '" . substr($marker, 0, 6) . "' . '" . substr($marker, 6) . "';") === false) {
            return $this->item($group, $label, self::FAIL, $this->t('no se pudo escribir en public/media'));
        }
        try {
            $response = $this->fetch($request, 'media/' . $name);
        } finally {
            @unlink("{$dir}/{$name}");
        }
        return match (true) {
            $response === null => $this->item($group, $label, self::WARN, $this->t('no se pudo comprobar automáticamente: verifica que un .php en /media da 403')),
            str_contains($response['body'], $marker) => $this->item($group, $label, self::FAIL, $this->t('PELIGRO: el servidor EJECUTA PHP en /media. Activa AllowOverride All para que se aplique public/media/.htaccess')),
            $response['status'] === 200 => $this->item($group, $label, self::WARN, $this->t('no se ejecuta, pero se sirve (HTTP 200): public/media/.htaccess no se está aplicando')),
            default => $this->item($group, $label, self::OK, $this->t('bloqueado (HTTP {codigo})', ['codigo' => $response['status']])),
        };
    }

    /**
     * Avisos que no bloquean la instalación (ADR-0037): funciones que quedarían limitadas.
     *
     * @return list<array{group: string, label: string, status: string, detail: string}>
     */
    private function serverChecks(Request $request): array
    {
        $out = [];
        $group = $this->t('Funciones del servidor');
        $webp = function_exists('imagewebp') && (bool) (gd_info()['WebP Support'] ?? false);
        $out[] = $this->item($group, $this->t('GD con WebP'), $webp ? self::OK : self::WARN,
            $webp ? $this->t('las imágenes se optimizan en WebP') : $this->t('GD no tiene WebP: no se podrán subir imágenes hasta que el hosting lo active'));

        // Imágenes de hasta MAX_IMAGE_BYTES en un archivo, y el cuerpo con 1 MB de margen (los trozos de vídeo son de 4 MB).
        $file = self::iniBytes('upload_max_filesize');
        $post = self::iniBytes('post_max_size');
        $needFile = MediaService::MAX_IMAGE_BYTES;
        $needPost = MediaService::MAX_IMAGE_BYTES + 1024 ** 2;
        $uploadOk = ($file === 0 || $file >= $needFile) && ($post === 0 || $post >= $needPost);
        $limits = 'upload_max_filesize ' . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size');
        $out[] = $this->item($group, $this->t('Tamaño máximo de subida'), $uploadOk ? self::OK : self::WARN,
            $uploadOk ? $this->t('{limites} (suficiente)', ['limites' => $limits])
                : $this->t('{limites}: para imágenes de hasta {mb} MB hacen falta {archivo}M y {cuerpo}M', ['limites' => $limits, 'mb' => $needFile >> 20, 'archivo' => $needFile >> 20, 'cuerpo' => $needPost >> 20]));

        $memory = self::iniBytes('memory_limit');
        $memoryOk = $memory === 0 || $memory >= 128 * 1024 ** 2;
        $out[] = $this->item($group, 'memory_limit', $memoryOk ? self::OK : self::WARN,
            $memoryOk ? $this->t('{limites} (suficiente)', ['limites' => (string) ini_get('memory_limit')])
                : $this->t('{valor}: con menos de 128M las fotos muy grandes pueden no procesarse', ['valor' => (string) ini_get('memory_limit')]));

        $fpm = function_exists('fastcgi_finish_request');
        $out[] = $this->item($group, $this->t('Tareas automáticas sin cron'), $fpm ? self::OK : self::WARN,
            $fpm ? $this->t('se ejecutan tras enviar la página (PHP-FPM): el visitante no espera')
                : $this->t('sin PHP-FPM, una visita cada 15 minutos puede tardar unos segundos más; si puedes, añade un cron con php kalyx schedule:run'));

        $mail = \Kalyx\Core\Mail\ServerMailer::available();
        $out[] = $this->item($group, $this->t('Correo del servidor'), $mail ? self::OK : self::WARN,
            $mail ? $this->t('disponible; en Ajustes podrás configurar SMTP para una mejor entrega') : $this->t('no disponible: configura un servidor SMTP en Ajustes para los avisos de los formularios'));

        $software = strtolower((string) $request->server('SERVER_SOFTWARE', ''));
        if (str_contains($software, 'nginx')) {
            $out[] = $this->item($group, 'Nginx', self::WARN,
                $this->t('Nginx no lee los .htaccess: aplica la configuración de la sección Nginx de docs/instalacion.md; las pruebas de aislamiento de arriba confirman si está bien'));
        }
        return $out;
    }

    /** Valor de php.ini en bytes (0 = sin límite). */
    public static function iniBytes(string $key): int
    {
        $raw = trim((string) ini_get($key));
        if ($raw === '' || $raw === '-1' || $raw === '0') {
            return 0;
        }
        $value = (int) $raw;
        return match (strtolower(substr($raw, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /** @param list<array{status: string}> $results */
    public static function hasFailures(array $results): bool
    {
        foreach ($results as $result) {
            if ($result['status'] === self::FAIL) {
                return true;
            }
        }
        return false;
    }

    /** @return array{group: string, label: string, status: string, detail: string} */
    private function item(string $group, string $label, string $status, string $detail): array
    {
        return compact('group', 'label', 'status', 'detail');
    }

    /**
     * Pide un archivo interno al propio servidor (siempre 127.0.0.1, nunca a hosts externos).
     * Devuelve el código HTTP o null si no fue posible comprobarlo.
     */
    private function probe(Request $request, string $relative): ?int
    {
        return $this->fetch($request, $relative)['status'] ?? null;
    }

    /** @return array{status: int, body: string}|null */
    private function fetch(Request $request, string $relative): ?array
    {
        if (!ini_get('allow_url_fopen')) {
            return null;
        }
        $secure = $request->isSecure();
        $host = (string) $request->header('host', '127.0.0.1');
        if (!preg_match('/^[A-Za-z0-9.\-]+(?::\d{1,5})?$|^\[[0-9A-Fa-f:]+\](?::\d{1,5})?$/', $host)) {
            $host = '127.0.0.1';
        }
        // SERVER_PORT puede ser el puerto público (Host) y no el que escucha el servidor
        // (Docker 8000→80, proxies): si falla, se reintenta con el puerto estándar.
        $ports = array_values(array_unique([(int) $request->server('SERVER_PORT', $secure ? 443 : 80), $secure ? 443 : 80]));
        foreach ($ports as $port) {
            $response = $this->fetchUrl(($secure ? 'https' : 'http') . '://127.0.0.1:' . $port . $request->basePath() . '/' . $relative, $host);
            if ($response !== null) {
                return $response;
            }
        }
        return null;
    }

    /** @return array{status: int, body: string}|null */
    private function fetchUrl(string $url, string $host): ?array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 3,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => "Host: {$host}\r\nUser-Agent: KALYX-Installer/1.0\r\nConnection: close\r\n",
            ],
            // Petición a nosotros mismos por IP: el certificado nunca coincidirá con 127.0.0.1.
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);

        $http_response_header = [];
        $body = @file_get_contents($url, false, $context, 0, 512);
        if ($body === false && $http_response_header === []) {
            return null;
        }
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : $http_response_header;

        return isset($headers[0]) && preg_match('~^HTTP/\S+\s+(\d{3})~', $headers[0], $m) ? ['status' => (int) $m[1], 'body' => (string) $body] : null;
    }
}
