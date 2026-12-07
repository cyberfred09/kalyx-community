# KALYX Community

CMS modular escrito en **PHP 8.2+ sin frameworks**, que funciona con **MySQL, MariaDB o PostgreSQL** y está diseñado con la seguridad como base (OWASP Top 10). Se instala con un asistente web en cualquier hosting estándar, también en una subcarpeta y sin consola ni cron, y se gestiona entero desde el panel.

KALYX Community es la edición libre de KALYX CMS, con licencia **AGPL-3.0**.

> *kalyx* (gr.): el cáliz botánico, la envoltura que sostiene y protege la flor sin depender de agentes externos. El núcleo es autocontenido y no depende de plugins de terceros.

## Qué incluye

- **Páginas** con un editor visual de arrastrar y soltar (regiones, Spaces, revisiones), temas y widgets: textos, imágenes, galerías, banners, vídeo, mapas, contadores, acordeones, testimonios, precios, logos, cronologías y más.
- **Entradas y noticias** con categorías, etiquetas, fijadas y destacadas, RSS, `sitemap.xml` y datos estructurados.
- **Menús**, **medios**, **formularios** y **sitio multilingüe** con `hreflang`.
- **Traducción**: con MyMemory (gratis) o el traductor del navegador; el resultado siempre es un borrador para revisar.
- **Chatbot** (asistente de nivel 1) que responde con tu **base de conocimiento**: documentos convertidos a Markdown, búsqueda de texto completo y, opcional, búsqueda por significado (OpenAI u Ollama). Puede avisar a tu equipo por correo o Telegram.
- **Seguridad**: CSP con nonce, CSRF, Argon2id, verificación en dos pasos, roles y permisos, y auditoría encadenada con hash.
- **Copias de seguridad** cifradas y portables entre motores, actualizaciones desde el panel y tareas periódicas sin cron.

La edición completa de KALYX añade comercio (catálogo, tienda y membresías), área de clientes, API REST y webhooks, agentes de IA avanzados, Google Workspace, agenda, tickets, OCR, dictado por voz y traducción con IA, DeepL o Microsoft. Las dos ediciones comparten la misma base de datos: se puede pasar de Community a la completa subiendo el paquete completo encima.

## Requisitos

- PHP ≥ 8.2 con `pdo`, `pdo_pgsql` o `pdo_mysql`, `sodium`, `fileinfo`, `gd`, `mbstring`, `json` y `ctype`. Recomendadas: OPcache, `apcu`, `intl` y `curl`.
- PostgreSQL ≥ 13, MySQL ≥ 8.0.16 o MariaDB ≥ 10.6, con un usuario sin privilegios de administrador.
- Apache con `mod_rewrite` y `AllowOverride All`, o un DocumentRoot que apunte a `public/`.

## Instalación

1. Descarga el zip de la última versión y súbelo al servidor web (puede ser una subcarpeta, por ejemplo `htdocs/kalyx`).
2. El usuario del servidor web debe poder escribir en `config/` y `storage/`.
3. Abre `https://tu-dominio/kalyx/`: se redirige al asistente de instalación.
4. Sigue el asistente. La clave de instalación está en `storage/install.key`.
5. Entra al panel en `/admin/login` con el administrador que creaste.

Guía completa en [docs/instalacion.md](docs/instalacion.md).

## Licencia

Copyright (C) 2026 Freddy Puerta.

[GNU Affero General Public License v3.0](LICENSE). Si modificas KALYX Community y lo ofreces como servicio a través de una red, tienes que poner tu código modificado a disposición de sus usuarios.
