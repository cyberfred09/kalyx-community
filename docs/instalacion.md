# Instalación

## Requisitos previos

1. Copia el código en el servidor web. Puede ir en la raíz o en una subcarpeta (por ejemplo `/srv/www/html/kalyx`).
2. El usuario del servidor web (`www-data`) debe poder escribir en `config/` y `storage/`. El Wizard crea las subcarpetas que falten y repone los `.htaccess` de protección que un FTP no haya subido (ADR-0037).
3. Una base de datos PostgreSQL vacía y un rol sin privilegios de superusuario (ver base-de-datos.md).
4. Opcional: `CREATE EXTENSION vector;` ejecutado por un superusuario, para que la búsqueda por significado de la base de conocimiento (v3) use un índice. Sin ella funciona igual, calculando la distancia en PHP.
5. Opcional, para los módulos PHP del agente de desarrollo (v3): que PHP permita `proc_open` y haya un php de consola (o su ruta en `ai.php_cli`). Sin ellos, el agente solo hace lo declarativo.

## Wizard web

Al abrir la URL del sitio, cualquier ruta redirige a `/install` (`InstallGuardMiddleware`).

```mermaid
flowchart TD
    A[/install<br/>Requisitos/] -->|sin errores| K[Introducir clave<br/>storage/install.key]
    A -->|algún ERROR| X[Corregir y recargar]
    K -->|correcta| D[/install/database<br/>Conexión PostgreSQL/]
    D -->|validación OK| S[/install/admin<br/>Sitio + superadmin/]
    S --> I{Installer::install}
    I -->|OK| F[Resumen · sesión iniciada]
    I -->|error| S
    F --> L[/install devuelve 404/]
```

### Paso 1: requisitos y clave

Antes de comprobar nada, el Wizard **prepara el servidor** (`ServerPreparer`, ADR-0037). Crea `storage/*` y `public/media` si faltan, y repone los `.htaccess` que no existan con las copias visibles de `installer/protect/`. Nunca sobrescribe un archivo existente y muestra lo que ha hecho.

| Comprobación | Si falla |
|---|---|
| PHP ≥ 8.2 | ERROR |
| Extensiones `pdo`, `pdo_pgsql`, `sodium`, `fileinfo`, `gd`, `mbstring`, `json`, `ctype` | ERROR |
| OPcache, `apcu`, `intl`, `curl` | AVISO |
| Escritura en `config/`, `storage/`, `storage/logs`, `storage/sessions`, `storage/cache` y `storage/app/receipts` | ERROR |
| **Aislamiento HTTP**: `config/app.example.php`, `storage/logs/.gitkeep`, `app/bootstrap.php` y `database/migrations/pgsql/0001_v1_core_schema.sql` no deben responder 200 | ERROR si responden 200. AVISO si no se pudo comprobar. La sonda prueba primero el puerto de `SERVER_PORT` y después el estándar, así que funciona tras Docker o proxy |
| HTTPS | AVISO |
| GD con WebP (sin él no se pueden subir imágenes) | AVISO |
| `upload_max_filesize` ≥ 5M y `post_max_size` ≥ 6M (imágenes de hasta 5 MB); `memory_limit` ≥ 128M | AVISO |
| PHP-FPM (`fastcgi_finish_request`), para que las tareas automáticas no retrasen ninguna visita | AVISO |
| Correo del servidor (`mail()` con sendmail disponible) | AVISO: habrá que configurar SMTP |
| Nginx detectado | AVISO: aplica la [configuración de Nginx](#nginx) |

Si no hay errores, se genera la **clave de instalación** en `storage/install.key` (24 caracteres hexadecimales en grupos de 6, permisos 0640). Demuestra que quien instala tiene acceso al servidor:

```bash
cat storage/install.key        # desde la carpeta de KALYX
```

Se admiten 5 intentos por sesión.

### Paso 2: base de datos

Primero se elige el **motor** con una opción simple (ADR-0038):

- **MySQL / MariaDB**, por defecto y lo habitual en hosting;
- **PostgreSQL**.

Basta con que PHP tenga la extensión del motor elegido. Después se piden el servidor (casi siempre `localhost`; en Docker, el nombre del contenedor), la base de datos, el usuario, la contraseña y el puerto. Si el puerto se deja vacío se usa 3306 o 5432.

`Installer::inspectDatabase()` comprueba:

- **Conexión.** Si falla, muestra el mensaje del servidor sin el prefijo SQLSTATE.
- **Motor y versión:** PostgreSQL 14+, MySQL 8.0.16+ o MariaDB 10.6+ (detecta MariaDB aunque se conecte como MySQL).
- **PostgreSQL:**
  - permiso `CREATE` en `public`;
  - superusuario (solo avisa);
  - pgvector (instalada, disponible o no disponible).
- **MySQL/MariaDB:**
  - crea y borra una tabla de prueba (si no puede, error);
  - intenta crear un trigger (si no puede, aviso: la auditoría queda protegida solo por la cadena de hashes);
  - avisa si el usuario tiene privilegios globales `ON *.*`.
- **Instalación previa:** si ya existe la tabla `users` con filas, se **rechaza** la instalación.

### Paso 3: sitio y superadministrador

| Campo | Regla |
|---|---|
| Nombre del sitio | Obligatorio, máx. 120 caracteres |
| URL pública | `http://` o `https://` válida |
| Zona horaria | Identificador IANA |
| Nombre / apellidos | Nombre obligatorio, máx. 100 caracteres |
| Email | Válido. Es el usuario de acceso |
| Contraseña | ≥ 12 caracteres, coincide con la confirmación y no contiene la parte local del email (si tiene ≥ 4 caracteres) |

### Qué hace `Installer::install()`

1. Escribe `config/database.php` y `config/app.php` de forma **atómica** (archivo temporal y `rename`), con `umask 0077` y `chmod 0600`. `app.php` incluye una **APP_KEY** nueva.
2. Ejecuta `MigrationRunner::migrate(Application::SCHEMA_VERSION)`.
3. En **una sola transacción**:
   - comprueba que no haya usuarios;
   - carga los roles y permisos (`RbacSeeder`);
   - crea el superadmin con el rol `full-access` y la contraseña en ARGON2ID;
   - registra `system.installed` en `audit_logs`.
4. Crea `storage/installed.lock` (JSON con la fecha, la versión, el esquema y el id del admin; permisos 0640) y borra `storage/install.key`.
5. El controlador limpia los datos del Wizard de la sesión e inicia sesión como el admin.

**Repetible:**
- Si algo falla antes del paso 4, se puede volver a ejecutar. Las migraciones ya aplicadas se saltan, los datos iniciales son idempotentes y la configuración se sobrescribe.
- Si falla durante el paso 3, la transacción se revierte entera.

### Después de instalar

- `/install` devuelve **404** mientras exista `storage/installed.lock`.
- El panel está en **`/admin`**. El acceso se hace en `/admin/login` con el email y la contraseña del superadmin. Ver seguridad.md §11.
- **Haz una copia de `config/app.php`:** sin la APP_KEY no se pueden descifrar los secretos guardados.

## Funcionamiento sin cron ni consola

### Tareas automáticas (ADR-0034)

Las tareas periódicas las ejecuta un **planificador interno**:

| Tarea | Frecuencia |
|---|---|
| Retención de respuestas de formularios (`forms.purge`) | diaria |
| Subidas de vídeo abandonadas (`media.uploads`) | diaria |
| Sesiones caducadas (`system.sessions`) | diaria |
| Contadores del limitador de intentos (`system.ratelimit`) | diaria |

- Se disparan **al final de las visitas normales, después de enviar la respuesta**. Comprueban como mucho una vez cada 15 minutos, con bloqueo de archivo y un presupuesto de 5 s; lo que no cabe queda para la siguiente vez.
- Con PHP-FPM el visitante no espera nada. Con otros SAPI, una visita cada 15 minutos puede tardar algo más.
- **Cron opcional:** `php kalyx schedule:run` cada 15–60 minutos. Si el cron se ha ejecutado en las últimas 2 horas, el disparo por visitas se desactiva solo.
- El estado se guarda en `storage/cache/scheduler.json` y se ve en el **Escritorio** (tabla «Tareas automáticas») o con `php kalyx schedule:status`.
- Los módulos aportan sus tareas en el manifiesto (`tasks`).

### Actualizar de versión (ADR-0035)

1. Haz una copia de seguridad de la base de datos y sube los archivos de la versión nueva encima de los actuales. Con OPcache, espera unos segundos (o reinicia PHP-FPM) antes de entrar: mientras revalida, una petición puede mezclar archivos viejos y nuevos y fallar (por ejemplo, un 403 en el primer login).
2. Si la versión trae migraciones, el **sitio público** muestra «Estamos actualizando el sitio» (503 con `Retry-After`). El **panel** solo permite entrar, salir y la pantalla de actualización.
3. Un usuario con `system.update` (solo el rol Full Access) pulsa **«Actualizar la base de datos»**. Se aplican las migraciones y los datos iniciales, la operación queda auditada (`system.updated` o `system.update_failed`) y el sitio vuelve.

La comprobación no consulta la base de datos en cada petición: cuando el esquema está al día se recuerda en `storage/cache/schema.version`. `php kalyx migrate` sigue disponible y olvida ese recuerdo.

### Correo (ADR-0036)

Si no hay servidor SMTP configurado, los avisos salen con el **correo del propio servidor** (`mail()` vía PHPMailer). El remitente es el configurado o, si no hay ninguno, `no-reply@<dominio de app.url>`. Con una IP o `localhost` no hay remitente creíble y no se envía nada. Ajustes → Correo indica qué método está activo y recomienda SMTP.

## Nginx

Nginx no lee los `.htaccess`. Apunta el `root` a `public/`, de modo que el resto del código queda fuera del alcance web, y reproduce las protecciones:

```nginx
server {
    listen 443 ssl;
    server_name ejemplo.es;
    root /var/www/kalyx/public;          # nunca la carpeta raíz de KALYX
    index index.php;
    client_max_body_size 6m;             # igual que LimitRequestBody

    location ~ /\. { deny all; }          # archivos ocultos

    # Medios (ADR-0025): solo los archivos generados por KALYX, sin ejecutar nada.
    location ^~ /media/ {
        location ~ ^/media/\d{4}/\d{2}/[a-f0-9]{20}(-\d{1,4})?\.(webp|gif|mp4|webm)$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox" always;
            add_header Cross-Origin-Resource-Policy "same-origin" always;
            add_header Cache-Control "public, max-age=31536000, immutable" always;
            try_files $uri =404;
        }
        # Documentos (V3-b2): los PDF se ven en el navegador (sin «sandbox», que impide a Chrome
        # mostrarlos); el resto se descarga. Comprueba que mime.types incluye docx, xlsx, odt…
        location ~ ^/media/\d{4}/\d{2}/[a-f0-9]{20}\.pdf$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Disposition "inline" always;
            add_header Cross-Origin-Resource-Policy "same-origin" always;
            add_header Cache-Control "public, max-age=31536000, immutable" always;
            try_files $uri =404;
        }
        location ~ ^/media/\d{4}/\d{2}/[a-f0-9]{20}\.(docx|xlsx|pptx|odt|ods|odp|csv|txt)$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "default-src 'none'; sandbox" always;
            add_header Content-Disposition "attachment" always;
            add_header Cross-Origin-Resource-Policy "same-origin" always;
            add_header Cache-Control "public, max-age=31536000, immutable" always;
            try_files $uri =404;
        }
        return 403;
    }

    location ~* \.(css|js|mjs)$ {
        add_header X-Content-Type-Options "nosniff" always;
        add_header Cache-Control "no-cache" always;
        try_files $uri =404;
    }

    location / { try_files $uri /index.php?$query_string; }

    # Solo el front controller ejecuta PHP.
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
    location ~ \.php$ { return 403; }
}
```

Las pruebas de aislamiento del paso 1 confirman que la configuración es correcta (deben dar 403 o 404).

## Consola `kalyx`

Se ejecuta desde la carpeta de KALYX y requiere que el sitio esté instalado. En el stack Docker de referencia:

```bash
docker exec -w /var/www/html/kalyx web_app php kalyx <comando>
```

| Comando | Descripción |
|---|---|
| `migrate` | Aplica migraciones pendientes hasta `Application::SCHEMA_VERSION`. Se detiene si detecta drift |
| `migrate --target=0100_v2_shop` | Aplica hasta la versión indicada |
| `migrate --all` | Aplica todas las migraciones pendientes |
| `migrate:status` | Estado de cada migración: `aplicada`, `pendiente` o `MODIFICADA` |
| `audit:verify` | Verifica la cadena de hashes de `audit_logs` |
| `lang:scan [--lang=en] [--strict]` | Textos sin traducir o sobrantes en cada idioma (no necesita instalación) |
| `schedule:run` | Ejecuta las tareas periódicas que tocan (opcional, por cron) |
| `schedule:status` | Estado de las tareas periódicas |
| `media:purge-uploads`, `forms:purge` | Ejecutan ya una tarea concreta |
| `site:url [URL]` | Muestra o cambia la dirección del sitio ([Mover un sitio](mover-un-sitio.md)) |
| `site:https on\|off` | Activa o desactiva «Forzar HTTPS» |
| `backup:create [--no-media] [--no-key] [--out=RUTA]` | Crea una copia cifrada en `storage/backups/` (la frase se pide sin mostrarla o se lee de `KALYX_BACKUP_PASSPHRASE`, para cron) (ADR-0050) |
| `backup:list` | Copias guardadas |
| `backup:restore ARCHIVO [--keep-key]` | Restaura una copia (antes guarda otra del estado actual); `--keep-key` conserva la clave de la aplicación del servidor |
| `user:2fa-off CORREO` | Desactiva la verificación en dos pasos de una cuenta (si se pierde el móvil y no quedan códigos de recuperación) |
| `user:reset-password CORREO` | Pone otra contraseña a una cuenta: la pide dos veces sin mostrarla y cierra sus sesiones (ADR-0047) |

> `migrate:rollback` no existe: las migraciones solo avanzan. Para revertir, se escribe una migración nueva.

## Reinstalar desde cero (solo desarrollo)

```sql
-- conectado como kalyx_app a kalyx_db
DROP TABLE IF EXISTS audit_logs, navigation_items, navigation_menus, pages, users,
    role_permissions, permissions, roles, schema_migrations CASCADE;
DROP FUNCTION IF EXISTS kalyx_touch_updated_at(), kalyx_audit_immutable();
```

```bash
rm -f config/app.php config/database.php storage/installed.lock storage/sessions/sess_*
```
