# Arquitectura

## Principios

- **Monolito modular** al estilo hexagonal. El dominio y los módulos no conocen a HTTP ni a PDO directamente.
- **ADR (Action-Domain-Responder):** cada ruta apunta a una acción invocable que recibe una `Request` y devuelve una `Response`.
- **Sin dependencias externas:** autoloader PSR-4 propio, DI propio y tests propios. Solo PHP y sus extensiones.
- **Seguridad desde el diseño:** todo pasa por una cadena de middlewares fija. Ver seguridad.md.

## Capas y carpetas

```
kalyx/
├── index.php              Entrada de respaldo sin mod_rewrite (incluye public/index.php)
├── .htaccess              Reescribe a public/ y bloquea lo interno (instalación en subcarpeta)
├── kalyx                  Consola de mantenimiento (php kalyx ...)
├── app/
│   ├── bootstrap.php      Constantes y autoloader
│   ├── routes.php         Tabla de rutas del Core
│   ├── Core/              Kernel: no depende del dominio
│   │   ├── Application.php     Kernel HTTP, VERSION, SCHEMA_VERSION
│   │   ├── Container.php       DI con auto-wiring
│   │   ├── Config.php          config/*.php con notación de puntos
│   │   ├── View.php            Plantillas PHP con $e()
│   │   ├── Http/               Request, Response, Pipeline, HttpException, MiddlewareInterface
│   │   ├── Router/             Router compilado + Route
│   │   ├── Middleware/         SecurityHeaders, ErrorHandler, InstallGuard, StartSession, Csrf, Rbac
│   │   ├── Security/           Crypto, Session, Csrf, Auth, Rbac, Escaper, AuditTrail, RateLimiter
│   │   ├── Database/           Connection, drivers pgsql/mysql, MigrationRunner
│   │   └── Support/            Logger, ContainerException
│   ├── Admin/             Panel: Auth, Dashboard, User, Audit, Page, LayoutPart y PageLayoutApi
│   │                      controllers, AuthenticateMiddleware, AdminView (layout, menú, flash) y templates/
│   ├── Site/              Sitio público: SiteController (/, /{slug}, 404), SiteView y templates/
│   ├── Domain/            Lógica del CMS, sin HTTP:
│   │   ├── User/          LoginService, UserManager, UserRepository, PasswordPolicy, RbacSeeder
│   │   ├── Audit/         AuditLogRepository (lectura para el visor)
│   │   ├── Layout/        Layout Engine: validador del AST, estilos, renderizador, widgets, partes
│   │   ├── Page/          PageService, PageRepository (revisiones), Slug
│   │   ├── Site/          SiteSettings
│   │   └── DatabaseSeeder.php   seeders idempotentes (Wizard y kalyx migrate)
│   ├── routes.php         Tabla de rutas
│   └── services.php       Enlaces del contenedor del dominio (interfaces y objetos configurados)
├── modules/               Catalog, Ecommerce, Membership, ArtificialIntelligence (v2/v3)
├── installer/
│   ├── src/               Kalyx\Installer: Requirements, Installer, InstallerController
│   └── templates/         Vistas del Wizard
├── config/                *.example.php (repo) · app.php y database.php (generados, 0600, ignorados por git)
├── database/
│   ├── migrations/        0001_v1_core_schema.sql · 0002_v1_… · 0100_v2_… · 0200_v3_… (ADR-0013)
│   └── seeds/             (reservado)
├── public/                Front controller y assets estáticos (assets/css/admin.css, assets/css/site.css)
├── storage/               logs/, sessions/, cache/ (incl. ratelimit/), app/receipts/, installed.lock
└── tests/                 run.php, TestCase.php, LayoutFixtures.php, Unit/, Security/, Integration/
```

Espacios de nombres que resuelve el autoloader (`app/Core/Autoloader.php`). Gana el prefijo más largo:

| Namespace | Directorio |
|---|---|
| `Kalyx\Installer\` | `installer/src/` |
| `Kalyx\` | `app/` |
| `Modules\` | `modules/` |

## Flujo de una petición

```mermaid
flowchart LR
    A[Apache] -->|.htaccess| B[public/index.php]
    B --> C[Application::handle]
    subgraph Global["Middlewares globales"]
      direction LR
      M1[SecurityHeaders<br/>CSP nonce + cabeceras] --> M2[ErrorHandler<br/>excepción → respuesta]
      M2 --> M3[InstallGuard<br/>/install ↔ installed.lock]
      M3 --> M4[StartSession<br/>configura sesión perezosa]
      M4 --> M5[Csrf<br/>POST/PUT/PATCH/DELETE]
    end
    C --> M1
    M5 --> R[Router::match<br/>404 / 405]
    subgraph Ruta["Middlewares de ruta"]
      direction LR
      R1[middlewares de la ruta<br/>p. ej. Authenticate] --> R2[Rbac<br/>->can permiso]
    end
    R --> R1
    R2 --> H[Action / Controller]
    H --> Resp[Response::send]
```

- `SecurityHeadersMiddleware` va primero, así que **también las páginas de error** llevan CSP y cabeceras de seguridad.
- `ErrorHandlerMiddleware` convierte una `HttpException` en una respuesta con su código. Cualquier otro `Throwable` se registra en `storage/logs/kalyx-YYYY-MM-DD.log` con un id de incidente y se responde con un 500 genérico. El detalle solo aparece si `app.debug = true`.
- Si algo falla antes del `ErrorHandler`, `Application::handle()` responde `text/plain` 500 y lo registra con `error_log()`.
- El router añade la ruta resuelta a la `Request` como atributo `_route`, y cada parámetro como un atributo con su nombre.
- **Orden en la ruta:** primero los middlewares propios de la ruta (por ejemplo `AuthenticateMiddleware`, que redirige al login) y después `RbacMiddleware`. Así un visitante sin sesión va al login en lugar de recibir un 401 seco.

### Handlers admitidos

```php
$router->get('/x', MiAccion::class);                 // invocable: __invoke(Request): Response
$router->get('/y', [MiController::class, 'show']);   // método
$router->get('/z', static fn (Request $r) => ...);   // Closure
```

Las clases se construyen con `Container::make()`, que crea siempre una instancia nueva con sus dependencias resueltas. Si un handler devuelve un `string`, se envuelve en `Response::html()`.

## Contenedor DI (`Kalyx\Core\Container`)

| Método | Comportamiento |
|---|---|
| `get($id)` | Resuelve y **comparte** la instancia (singleton por contenedor) |
| `make($class)` | Siempre crea una instancia nueva |
| `set($id, $factory, $shared = true)` | Registra una factoría para interfaces o servicios con parámetros escalares |
| `instance($id, $value)` | Registra un objeto ya construido |

- **Auto-wiring:** resuelve por reflexión los parámetros del constructor tipados con clases. Los escalares toman su valor por defecto, o `null` si son anulables. Si no puede resolverlos, lanza `ContainerException`.
- **Dependencias circulares:** se detectan y se informa de la cadena completa (`A -> B -> A`).
- **Servicios que registra `Application`:** `Config`, `Logger`, `Connection` (perezosa), `RateLimiter` (en `storage/cache/ratelimit`), `Crypto` (a partir de `app.key`) y `Router` (que carga `app/routes.php`).

## Router compilado (`Kalyx\Core\Router\Router`)

- **Sintaxis de parámetros:** `/pages/{id:\d+}` y `/blog/{slug}` (por defecto `[^/]+`). Admite cuantificadores con llaves, como `{year:\d{4}}`.
- **Compilación:** las rutas de cada método se combinan en una sola expresión regular con `(?|…)` y `(*MARK:n)`, en bloques de 40. Resolver una petición cuesta un `preg_match` por bloque, no uno por ruta. Se ha probado con 250 rutas.
- **Restricción:** las expresiones de parámetro no pueden tener grupos de captura (`LogicException`); usa `(?:…)`.
- **Respuestas de error:**
  - `HEAD` cae en `GET`.
  - Si la ruta existe con otro método: **405** con la cabecera `Allow`.
  - Si no existe: **404**.
- **Utilidades:**
  - `group($prefix, $callback, $middleware)` admite anidamiento.
  - `path($name, $params)` genera rutas con nombre y codifica los parámetros.

## Resolución de rutas según el despliegue

`Request::resolvePaths()` calcula `basePath` (prefijo público) y `path` (ruta interna) a partir de `REQUEST_URI` y `SCRIPT_NAME`:

| Despliegue | URL | `basePath` | `path` |
|---|---|---|---|
| DocumentRoot = `public/` | `/install` | `""` | `/install` |
| Subcarpeta con reescritura | `/kalyx/install` | `/kalyx` | `/install` |
| Acceso directo a `/public` | `/kalyx/public/install` | `/kalyx` | `/install` |
| Sin `mod_rewrite` (PATH_INFO) | `/kalyx/index.php/install` | `/kalyx` | `/install` |

`$request->url('/ruta')` genera siempre URLs correctas para la carpeta de instalación. Los casos están cubiertos en `tests/Unit/HttpTest.php`.

## Configuración

`Config::load('config/')` carga cada `config/<nombre>.php` (salvo `*.example.php`) como la clave `<nombre>`. Ejemplo: `$config->get('database.host')`.

| Archivo | Claves |
|---|---|
| `app.php` | `name`, `url`, `debug`, `timezone`, `locale`, `key` (APP_KEY en base64) |
| `database.php` | `driver`, `host`, `port`, `database`, `username`, `password` |

Los dos los genera el Wizard con permisos `0600` y están en `.gitignore`.

## Panel de administración (`app/Admin`)

| Ruta | Handler | Protección |
|---|---|---|
| `GET /admin/login` | `AuthController::showLogin` | Pública. Si ya hay sesión, redirige a `/admin` |
| `POST /admin/login` | `AuthController::login` | CSRF + `LoginService` (límite de intentos y auditoría) |
| `POST /admin/logout` | `AuthController::logout` | CSRF. Solo POST |
| `GET /admin` | `DashboardController::index` | `AuthenticateMiddleware` + `admin.access` |
| `/admin/users…` | `UserController` | `user.manage` |
| `/admin/audit` | `AuditController::index` | `audit.view` |
| `/admin/pages…` | `PageController` | `page.view` para ver; `page.create`, `page.edit`, `page.publish`, `page.delete` por acción; `system.settings` para la página de inicio |
| `/admin/pages/{id}/json` | `PageController::json`/`saveJson` | Solo acceso total (`*`, ADR-0016) |
| `GET/PUT /admin/pages/{id}/layout` | `PageLayoutApiController` | `page.edit` (API del editor visual) |
| `/admin/layout…` | `LayoutPartController` | `layout.manage` (el JSON de una parte, solo `*`) |
| `GET/PUT /admin/layout/parts/{id}/structure`, `POST …/render`, `GET …/editor(/frame)` | `LayoutPartEditorController` | `layout.manage` (editor visual de partes, E4) |

- **`AuthenticateMiddleware`** recarga el usuario activo en **cada** petición y lo deja en el atributo `user`. Si el usuario se desactiva o se borra, su sesión deja de valer al instante.
  - Sin sesión y petición `GET` → redirección a `/admin/login?next=…`.
  - Sin sesión y petición JSON o no-GET → **401**.
- **`AdminView`**:
  - `page()` renderiza dentro de `templates/layout.php`, con un menú (`AdminView::NAV`) filtrado por los permisos del usuario. Las secciones con `ready => false` se muestran como "pronto".
  - `standalone()` renderiza páginas sin layout (el login).
  - `flash()` deja un mensaje para la página siguiente (Post/Redirect/Get).
- **Escritorio:**
  - estadísticas;
  - alertas de seguridad (sin HTTPS, debug activo, `install.key` presente, migraciones pendientes o modificadas, cadena de auditoría rota);
  - información del sistema (requiere `system.settings`);
  - actividad reciente (requiere `audit.view`).
- **Estilos** en `public/assets/css/admin.css`, una hoja externa compatible con la CSP (sin estilos en línea).

## Sitio público y Layout Engine

Diseño completo y decisiones: diseno/layout-engine.md (ADR-0013 a 0017).

| Ruta | Handler | Comportamiento |
|---|---|---|
| `GET /` | `SiteController::home` | Página de inicio (`site_settings`) o portada de bienvenida |
| `GET /{slug}` | `SiteController::show` | Solo la versión publicada. Borrador, revisión o inexistente → 404 con la plantilla del sitio. La página de inicio redirige a `/` (301) |

Las rutas públicas se registran **al final** de `app/routes.php`, así que nunca tapan `/admin` ni `/install`.

```mermaid
flowchart LR
    A[pages.layout_structure<br>AST publicado] --> V[LayoutValidator<br>modo tolerante]
    P[layout_parts<br>cabecera, pie, sidebars] --> V
    V --> R[PageRenderer]
    R -->|HTML| T[SiteView + templates/page.php]
    R -->|CSS por ámbito| C[CssCollector] --> T
    W[WidgetRegistry] --> R
    T --> H[Respuesta: site.css + &lt;style nonce&gt;]
```

- **Página = regiones.** `header`, `center_body` y `footer` son únicas; los sidebars son un array (≤ 2 por lado). Cada región contiene Spaces anidables (flex o grid) con widgets.
- **Borrador y publicado separados.** Cada guardado crea una revisión (`page_revisions`); publicar copia el puntero del borrador y la estructura a `pages.layout_structure`.
- **Validación doble.** Estricta al guardar (errores con ruta JSON) y tolerante al renderizar (omite lo inválido y lo registra en el log).
- **Estilos sin CSS libre.** Propiedades tipadas (`Style`) → `CssCollector` → un único `<style nonce>`. Cada documento (página o parte) tiene su ámbito: `.k-doc-page` o `.k-doc-part-N`.
- **Widgets** (`WidgetInterface`): `heading`, `text` (HTML saneado), `button`, `spacer` y `divider`. Sus props se declaran en un esquema que valida `PropsValidator` y que se envía al editor.
