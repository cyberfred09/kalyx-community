# Mover un sitio

Cómo llevar una instalación de KALYX de un servidor o dominio a otro: de un entorno de pruebas a producción, de un hosting a otro, o de `http://` a `https://`. Decisión: ADR-0046.

## Por qué es sencillo

El contenido de KALYX **no guarda la dirección del sitio**:
- los enlaces internos son rutas (`/contacto`);
- los medios son `/media/…`;
- la carpeta de instalación (`/kalyx`) se calcula en cada petición.

A diferencia de WordPress, no hay que buscar y reemplazar en la base de datos. Solo cambia una cosa, la **dirección del sitio**, que se usa para:
- las direcciones canónicas;
- los `hreflang`;
- los enlaces de los correos;
- el remitente por defecto.

Se cambia en el panel o por consola.

## El camino corto: una copia de KALYX (v1.3)

1. **En el origen:** Copias → «Crear una copia», con medios y clave de la aplicación. Descarga el `.kxb` y guarda la frase de paso.
2. **En el destino:** sube el paquete de KALYX, crea la base de datos vacía y abre el Wizard. En el paso de la base de datos pulsa **«Probar la conexión y restaurar una copia en lugar de instalar desde cero»**.
3. **Sube el `.kxb`** (o cópialo por FTP a `storage/backups/` si supera el límite de subida del servidor), escribe la frase y confirma.
4. **Entra** con una cuenta de la copia y cambia la dirección del sitio (paso 3 de abajo).

La copia es portable entre motores: se puede hacer en PostgreSQL y restaurar en MySQL o MariaDB, y al revés. Por consola: `php kalyx backup:create` en el origen y `php kalyx backup:restore copia.kxb` en el destino (ADR-0050).

El resto de esta guía es el camino manual, con las herramientas de cada motor.

## Qué hay que llevarse

| Qué | Dónde | Notas |
|---|---|---|
| Base de datos | PostgreSQL, MySQL o MariaDB | Copia completa: páginas, usuarios, ajustes y auditoría |
| Medios | `public/media/` (versiones públicas) y `storage/media/` (originales) | Las dos carpetas |
| Archivos privados | `storage/app/` | Si existe |
| Configuración | `config/app.php` y `config/database.php` | **`app.key` tiene que ser la misma** (ver abajo) |
| Marca de instalado | `storage/installed.lock` | Sin ella, el destino abre el Wizard |

No hace falta llevarse `storage/sessions/`, `storage/cache/` ni `storage/logs/`: se regeneran. Las sesiones abiertas se pierden, así que hay que volver a entrar.

> **`app.key` (en `config/app.php`) no se puede cambiar al mover un sitio.**
> - Con ella se cifran las claves guardadas en el panel: contraseña del SMTP, DeepL, Microsoft Translator y conexiones de IA.
> - Con otra clave, el sitio funciona, pero esas claves dejan de poder leerse y hay que volver a escribirlas.
> - Trátala como una contraseña: no la subas a Git ni la mandes sin cifrar.

## Paso a paso

### 1. En el origen

Pon el sitio en una versión publicada (la misma que instalarás en el destino) y copia la base de datos:

```bash
# PostgreSQL (sin propietarios ni permisos: los pondrá el rol del destino)
pg_dump -h HOST -U USUARIO --no-owner --no-privileges -Fc NOMBRE_BD > kalyx.dump

# MySQL / MariaDB (con los triggers que protegen la auditoría)
mysqldump -h HOST -u USUARIO -p --single-transaction --routines --triggers NOMBRE_BD > kalyx.sql
```

Empaqueta los archivos:

```bash
tar czf kalyx-archivos.tgz public/media storage/media storage/app storage/installed.lock config/app.php config/database.php
```

Si la copia va a salir del servidor, **cífrala**. La base de datos tiene los datos de los usuarios y de los formularios, y `config/` tiene las credenciales:

```bash
openssl enc -aes-256-cbc -pbkdf2 -salt -in kalyx.dump -out kalyx.dump.enc
openssl enc -aes-256-cbc -pbkdf2 -salt -in kalyx-archivos.tgz -out kalyx-archivos.tgz.enc
```

### 2. En el destino

1. **Sube el paquete** de la misma versión (`kalyx-X.Y.Z.zip`), sin pasar por el Wizard.
2. **Crea la base de datos y el rol sin privilegios**, como en la [instalación](instalacion.md#paso-2-base-de-datos), y restaura:

   ```bash
   pg_restore -h HOST -U ROL_KALYX --no-owner -d NOMBRE_BD kalyx.dump
   # o
   mysql -h HOST -u ROL_KALYX -p NOMBRE_BD < kalyx.sql
   ```

   En MySQL o MariaDB, los triggers necesitan el privilegio `TRIGGER` (o `log_bin_trust_function_creators`). Si no los hay, el panel lo avisa, y la cadena de hashes de la auditoría sigue detectando cualquier cambio (ADR-0038).
3. **Restaura los archivos** (`tar xzf …`) y ajusta los permisos:
   - `config/*.php` con `0600`, propiedad del usuario del servidor web;
   - `storage/` y `public/media/` con escritura para él.
4. **Cambia las credenciales** de `config/database.php` por las del destino. **No toques `app.key`.**
5. **Comprueba:**

   ```bash
   php kalyx migrate          # solo si el destino tiene una versión más nueva
   php kalyx audit:verify     # la cadena de auditoría tiene que salir íntegra
   ```

### 3. Cambia la dirección

Elige una de las dos formas:

- **Desde el panel:**
  - entra por la dirección nueva;
  - Ajustes avisa: «La dirección del sitio es … pero estás entrando por …»;
  - pulsa **«Usar esta dirección»**.
- **Desde la consola:**

  ```bash
  php kalyx site:url https://www.nuevo-dominio.com
  ```

Las dos formas listan las **páginas, partes y menús que todavía tienen enlaces escritos con la dirección anterior**. Son enlaces absolutos que alguien pegó a mano en un botón, un texto o un menú. Revísalos en el editor; KALYX no los cambia solo.

### 4. HTTPS

Con el certificado instalado en el servidor (lo da el hosting, Let's Encrypt, Tailscale…):
1. pon la dirección con `https://`;
2. entra por ella;
3. activa **Ajustes → Dirección del sitio → «Forzar HTTPS»**.

Solo se puede activar si ya estás entrando por esa dirección `https://`. Así está probado que el certificado funciona y no te quedas fuera del panel.

## Si te quedas fuera

Por ejemplo, con «Forzar HTTPS» activo y el certificado caducado, o con una dirección equivocada:

```bash
php kalyx site:https off                 # deja de redirigir a HTTPS
php kalyx site:url http://IP-o-nombre    # pone otra dirección
php kalyx site:url                       # muestra la dirección actual y de dónde sale
php kalyx user:reset-password CORREO     # otra contraseña para una cuenta (si no llega el correo)
php kalyx user:2fa-off CORREO            # desactiva la verificación en dos pasos (móvil perdido)
```

En el stack Docker de referencia, antepón `docker exec -w /var/www/html/kalyx web_app`.

**Si una restauración se interrumpe** (el hosting corta la ejecución o se cae el servidor), el sitio queda en mantenimiento (503) hasta una hora. Para salir antes, borra `storage/restoring.lock` (por FTP o consola) y, si el contenido ha quedado a medias, restaura la copia automática «antes de restaurar» de la lista de copias, o con `php kalyx backup:restore storage/backups/<copia>.kxb`.

## Entorno de pruebas a partir de producción

Es el mismo procedimiento al revés. Además, en el entorno de pruebas:
- **Cambia la dirección** a la de pruebas nada más restaurar: así los correos de formularios no enlazan a producción.
- **Revisa el correo saliente** (Ajustes → Correo saliente). Con el SMTP de producción, los avisos de formularios de las pruebas llegarían a las direcciones reales. Pon un SMTP de pruebas o déjalo vacío.
- **No actives «Forzar HTTPS»** si el entorno no tiene certificado.
