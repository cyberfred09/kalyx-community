# Auditoría de cierre de la v5.0.0 (entradas y noticias)

**Fecha:** 2026-12-07 · **Alcance:** diff de `v4.0.0` a `v5.0.0` (V5-a a V5-c: motor de entradas y noticias, módulos `blog` y `news`, lado público, orden con fijadas y destacadas, widget «Entradas y noticias», RSS, `sitemap.xml`, `robots.txt`, Open Graph y JSON-LD, fuente de la base de conocimiento y recursos `/posts` y `/news` de la API), 78 archivos. La edición Community (V5-d, rama `community`) tiene su propia verificación: su suite sobre el paquete en los tres motores en cada push (ADR-0059).

## 1. Comprobaciones automáticas
- **Secretos:** ninguno en el diff. Sin `.env`, claves privadas ni credenciales versionadas.
- **Dependencias:** sin cambios en `composer.lock`; `composer audit --locked` sin avisos.
- **SQL:** todo parametrizado. Las partes dinámicas son listas de `?` (`PostQuery`, `PostTaxonomy`), condiciones fijas del código (`PostQuery::where()`) y nombres de columna escritos en el servicio (`PostRepository::update()` solo recibe claves fijas de `PostService`).
- **Ejecución y deserialización:** ni `eval`, ni `exec`/`shell_exec`, ni `unserialize` nuevos.
- **Rutas:** las 27 rutas nuevas del panel declaran su permiso (`{módulo}.edit`, `.publish` o `.manage`). Las públicas (archivo, RSS, categoría, etiqueta, publicación, `sitemap.xml`, `robots.txt`) son de solo lectura.
- **Salida:** las plantillas nuevas escapan con `$e()` y las tarjetas con `Escaper`; el diseño, el número de columnas y el nivel de título salen de listas cerradas o se acotan.

## 2. Revisión manual

| Superficie | Resultado |
|---|---|
| RSS y `sitemap.xml` | XML escapado con `ENT_XML1 \| ENT_QUOTES \| ENT_SUBSTITUTE`. Solo lo publicado, sin papelera, sin `noindex` ni acceso reservado. |
| Programadas | Toda la parte pública (archivo, publicación, RSS, sitemap, widget y base de conocimiento) pasa por `PostQuery`, que exige `status = 'published'` y `published_at <= ahora`: una programada no aparece antes de su fecha. |
| Open Graph y JSON-LD | Las etiquetas `meta` se escapan; la imagen solo si es `http(s)`. JSON-LD con `JSON_HEX_TAG` (no puede cerrar el `<script>`) y con el nonce de la CSP. Sin Open Graph en la vista previa ni en el contenido reservado. |
| Panel | Publicar, fijar y destacar solo con `{módulo}.publish`; la vista previa de borradores y revisiones exige `{módulo}.edit`. Cambios auditados en la misma transacción y protegidos ante ediciones de otra pestaña (`If-Match` con la revisión). |
| API `/posts` y `/news` | Permisos `blog.edit` y `news.edit` recomprobados en cada petición; solo lectura. |
| Base de conocimiento | La fuente «Entradas y noticias» solo indexa lo publicado y visible. |

## 3. Hallazgos

Sin hallazgos críticos, altos, medios ni bajos.

**Riesgos aceptados y documentados:** `robots.txt` nombra las rutas que no deben indexarse (`/admin`, `/install`, `/api`), que ya eran conocidas; si el sitio está en una subcarpeta, `robots.txt` solo cuenta en la raíz del dominio (documentado en `SitemapController`).

## 4. Instalación desechable y actualización

- **Instalación limpia** de `5.0.0` con el Wizard en PostgreSQL 16: migraciones hasta `0401_v5_post_sources`, `audit:verify` íntegra, inicio de sesión correcto. `/config/`, `/storage/`, `/.env`, `/.git/HEAD`, `/database/` y `/docs/` → 403; `/install` → 404 tras instalar. Cabeceras: CSP con nonce, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` y `Cross-Origin-Opener-Policy`.
- **Actualización desde `4.0.0`:** instalación limpia de la 4.0.0, archivos de la 5.0.0 encima y `php kalyx migrate`: aplica `0400_v5_posts` y `0401_v5_post_sources`, auditoría íntegra e inicio de sesión correcto.
- Suites: 257/257 en PostgreSQL, MySQL y MariaDB; JavaScript 53/53; traducciones al inglés completas.
- El entorno desechable se destruyó después.
