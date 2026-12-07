<?php
defined('KALYX_ENTRY') || exit;
/**
 * Ajustes del sistema: correo saliente (SMTP).
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array{host: string, port: int, encryption: string, username: string, has_password: bool, from_email: string, from_name: string} $smtp
 * @var string $mailMethod gmail | smtp | server | none
 * @var callable $t
 * @var array<string, string> $locales idiomas instalados
 * @var string $siteLocale
 * @var list<string> $additional idiomas adicionales del contenido (ADR-0043)
 * @var array<string, mixed> $user
 * @var array{page_id: int|null, banner: bool, banner_text: string} $privacy
 * @var array<string, mixed>|null $policy
 * @var list<array<string, mixed>> $optionalModules módulos incluidos que se activan aquí
 * @var list<string> $activeModules
 * @var array{name: string, contact_email: string, contact_phone: string, publish_contact: bool, legal: array<string, string>} $profile datos del sitio (D10, ADR-0048; legales, v2 C13)
 * @var array<string, array{missing: list<string>, requires: list<string>}> $moduleStatus requisitos de cada módulo opcional (v2, C1–C2)
 * @var bool $shopActive la tienda está activa: contacto y datos legales obligatorios
 * @var list<array<string, mixed>> $roles
 * @var list<int> $mfaRoles roles con 2FA obligatorio (ADR-0049, F4)
 * @var bool $mfaSelf quien configura tiene 2FA activo
 * @var string|null $siteUrl dirección efectiva del sitio (ADR-0046)
 * @var string $siteUrlSource setting | config | none
 * @var string|null $observedUrl dirección por la que se ha entrado (solo informativa)
 * @var string $basePath carpeta de la instalación
 * @var bool $forceHttps «Forzar HTTPS» activo
 * @var bool $canForceHttps se puede activar desde esta petición (D5)
 */
?>
<section class="panel narrow" id="datos">
  <h2><?= $e(t('Datos del sitio')) ?></h2>
  <p class="muted small"><?= $e(t('El nombre aparece en el título de las páginas, en el panel y en los correos. El correo y el teléfono son los datos de contacto públicos del sitio: se muestran con el widget «Datos de contacto» y rellenan el contacto de la política de privacidad nueva.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/settings/profile')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="s-site-name"><?= $e(t('Nombre del sitio')) ?></label>
      <input id="s-site-name" name="site_name" required maxlength="120" value="<?= $e($profile['name']) ?>">
    </div>
    <div class="field">
      <label for="s-contact-email"><?= $e(t('Correo de contacto')) ?> <span class="muted small"><?= $e(t('(opcional)')) ?></span></label>
      <input id="s-contact-email" name="contact_email" type="email" maxlength="190" value="<?= $e($profile['contact_email']) ?>" placeholder="<?= $e(t('hola@ejemplo.es')) ?>">
      <p class="muted small"><?= $e(t('No es el remitente de los correos: ese se configura en «Correo saliente (SMTP)».')) ?></p>
    </div>
    <div class="field">
      <label for="s-contact-phone"><?= $e(t('Teléfono de contacto')) ?> <span class="muted small"><?= $e(t('(opcional)')) ?></span></label>
      <input id="s-contact-phone" name="contact_phone" type="tel" maxlength="32" value="<?= $e($profile['contact_phone']) ?>" placeholder="<?= $e(t('+34 600 000 000')) ?>">
    </div>
    <fieldset class="fieldset">
      <legend><?= $e(t('Datos legales')) ?> <span class="muted small"><?= $e($shopActive ? t('(obligatorios con la tienda activa)') : t('(opcionales; obligatorios para activar la tienda)')) ?></span></legend>
      <p class="muted small"><?= $e(t('Los datos del titular del sitio: aparecen en las condiciones de venta, en los pedidos y en el aviso legal.')) ?></p>
      <?php $lg = $profile['legal']; $req = $shopActive ? ' required' : ''; ?>
      <div class="form-grid">
        <div class="field"><label for="s-legal-name"><?= $e(t('Razón social o nombre del titular')) ?></label><input id="s-legal-name" name="legal_legal_name" maxlength="160" value="<?= $e($lg['legal_name']) ?>"<?= $req ?>></div>
        <div class="field"><label for="s-legal-tax"><?= $e(t('NIF/CIF')) ?></label><input id="s-legal-tax" name="legal_tax_id" maxlength="20" value="<?= $e($lg['tax_id']) ?>" autocapitalize="characters" spellcheck="false"<?= $req ?>></div>
      </div>
      <div class="field"><label for="s-legal-line1"><?= $e(t('Dirección')) ?></label><input id="s-legal-line1" name="legal_line1" maxlength="200" value="<?= $e($lg['line1']) ?>" autocomplete="address-line1"<?= $req ?>></div>
      <div class="field"><label for="s-legal-line2"><?= $e(t('Dirección (línea 2)')) ?> <span class="muted small"><?= $e(t('(opcional)')) ?></span></label><input id="s-legal-line2" name="legal_line2" maxlength="200" value="<?= $e($lg['line2']) ?>" autocomplete="address-line2"></div>
      <div class="form-grid">
        <div class="field"><label for="s-legal-pc"><?= $e(t('Código postal')) ?></label><input id="s-legal-pc" name="legal_postal_code" maxlength="16" value="<?= $e($lg['postal_code']) ?>" autocomplete="postal-code"<?= $req ?>></div>
        <div class="field"><label for="s-legal-city"><?= $e(t('Ciudad')) ?></label><input id="s-legal-city" name="legal_city" maxlength="100" value="<?= $e($lg['city']) ?>" autocomplete="address-level2"<?= $req ?>></div>
        <div class="field"><label for="s-legal-region"><?= $e(t('Provincia')) ?> <span class="muted small"><?= $e(t('(opcional)')) ?></span></label><input id="s-legal-region" name="legal_region" maxlength="100" value="<?= $e($lg['region']) ?>" autocomplete="address-level1"></div>
        <div class="field"><label for="s-legal-country"><?= $e(t('País (código)')) ?></label><input id="s-legal-country" name="legal_country" maxlength="2" pattern="[A-Za-z]{2}" value="<?= $e($lg['country']) ?>" placeholder="ES" autocapitalize="characters" autocomplete="country"<?= $req ?>></div>
      </div>
    </fieldset>
    <label class="check"><input type="checkbox" name="publish_contact" value="1"<?= $profile['publish_contact'] ? ' checked' : '' ?>> <?= $e(t('Publicar los datos de contacto para los buscadores')) ?></label>
    <p class="muted small"><?= $e(t('Añade a las páginas públicas el nombre, la dirección, el correo y el teléfono del sitio en el formato que entienden los buscadores (schema.org). Para mostrarlos a los visitantes, usa el widget «Datos de contacto» en el editor.')) ?></p>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
</section>

<section class="panel narrow" id="seguridad">
  <h2><?= $e(t('Seguridad')) ?></h2>
  <p class="muted small"><?= $e(t('Exigir la verificación en dos pasos a estos roles. Quien no la tenga activa solo podrá entrar en «Mi perfil» hasta activarla.')) ?></p>
  <?php if (!$mfaSelf): ?>
    <div class="alert alert-info" role="status"><?= $e(t('Para exigirla a otros, activa primero tu propia verificación en dos pasos en «Mi perfil».')) ?></div>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/settings/security')) ?>">
    <?= $csrfField ?>
    <fieldset class="bare checks">
      <legend><?= $e(t('Verificación en dos pasos obligatoria')) ?></legend>
      <?php foreach ($roles as $role): ?>
        <label class="check"><input type="checkbox" name="mfa_roles[]" value="<?= $e($role['id']) ?>"<?= in_array((int) $role['id'], $mfaRoles, true) ? ' checked' : '' ?><?= $mfaSelf ? '' : ' disabled' ?>> <?= $e($role['name']) ?><?= $role['is_full_access'] ? ' <span class="muted small">(' . $e(t('recomendado')) . ')</span>' : '' ?></label>
      <?php endforeach; ?>
    </fieldset>
    <button class="btn" type="submit"<?= $mfaSelf ? '' : ' disabled' ?>><?= $e(t('Guardar')) ?></button>
  </form>
</section>

<section class="panel narrow" id="direccion">
  <h2><?= $e(t('Dirección del sitio')) ?></h2>
  <p class="muted small"><?= $e(t('La dirección pública del sitio: con ella se forman las direcciones canónicas, los enlaces entre idiomas y los enlaces de los correos. El contenido usa rutas relativas, así que al mover el sitio a otro servidor o dominio basta con cambiarla aquí.')) ?></p>
  <?php if ($siteUrl !== null && $observedUrl !== null && $observedUrl !== $siteUrl): ?>
    <div class="alert alert-warn" role="status">
      <?= $e(t('La dirección del sitio es {url}, pero estás entrando por {actual}.', ['url' => $siteUrl, 'actual' => $observedUrl])) ?>
      <form method="post" action="<?= $e($url('/admin/settings/address/use')) ?>" data-confirm="<?= $e(t('¿Usar {actual} como dirección del sitio?', ['actual' => $observedUrl])) ?>">
        <?= $csrfField ?><button class="btn btn-sm" type="submit"><?= $e(t('Usar esta dirección')) ?></button>
      </form>
    </div>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/settings/address')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="s-url"><?= $e(t('Dirección del sitio')) ?></label>
      <input id="s-url" name="url" type="url" required maxlength="255" value="<?= $e($siteUrl ?? $observedUrl ?? '') ?>" placeholder="<?= $e(t('https://www.ejemplo.com') . $basePath) ?>" spellcheck="false" autocomplete="off">
      <p class="hint"><?php if ($siteUrlSource === 'config'): ?><?= $e(t('Ahora sale de la instalación (config/app.php). Al guardarla aquí, esta pasa a mandar.')) ?> <?php elseif ($siteUrlSource === 'none'): ?><?= $e(t('No hay ninguna configurada: el sitio no genera direcciones absolutas.')) ?> <?php endif; ?><?= $e(t('Con http:// o https://, y con la carpeta de esta instalación ({carpeta}) si la tiene. Sin ? ni #.', ['carpeta' => $basePath === '' ? '/' : $basePath])) ?></p>
    </div>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
  <form method="post" action="<?= $e($url('/admin/settings/https')) ?>" data-busy="<?= $e(t('Guardando…')) ?>"<?= $forceHttps ? '' : ' data-confirm="' . $e(t('Las visitas por http:// se redirigirán a {url}. ¿Activar?', ['url' => (string) $siteUrl])) . '"' ?>>
    <?= $csrfField ?>
    <h3><?= $e(t('Forzar HTTPS')) ?></h3>
    <label class="check"><input type="checkbox" name="force_https" value="1"<?= $forceHttps ? ' checked' : '' ?><?= $forceHttps || $canForceHttps ? '' : ' disabled' ?>>
      <?= $e(t('Redirigir a la dirección del sitio con https:// a quien entre por http://')) ?></label>
    <?php if (!$forceHttps && !$canForceHttps): ?>
      <p class="hint"><?= $e(str_starts_with((string) $siteUrl, 'https://')
          ? t('Para activarlo, entra al panel por {url}: así se comprueba antes que el certificado funciona.', ['url' => (string) $siteUrl])
          : t('Necesita una dirección del sitio que empiece por https:// y un certificado instalado en el servidor.')) ?></p>
    <?php else: ?>
      <p class="hint"><?= $e(t('Los formularios enviados por http:// se rechazan en lugar de reenviarse sin cifrar. Los navegadores que ya entraron por HTTPS recuerdan usarlo durante un año (HSTS).')) ?></p>
    <?php endif; ?>
    <?php if ($forceHttps || $canForceHttps): ?><button class="btn" type="submit"><?= $e(t('Guardar')) ?></button><?php endif; ?>
  </form>
  <p class="hint"><?= $e(t('Si no puedes entrar al panel por la dirección nueva, cámbiala desde la consola del servidor: php kalyx site:url (y php kalyx site:https off para dejar de forzar HTTPS).')) ?></p>
</section>

<section class="panel narrow" id="privacidad">
  <h2><?= $e(t('Privacidad y cookies')) ?></h2>
  <p class="muted small"><?= $e(t('La política es una página normal del sitio: se edita con el editor visual y se publica desde su ficha. El «Leer» de las casillas de consentimiento de los formularios abre esta misma página.')) ?></p>
  <?php if ($policy === null): ?>
    <p><?= $e(t('Todavía no hay página de política.')) ?></p>
    <form method="post" action="<?= $e($url('/admin/settings/privacy/page')) ?>" data-busy="<?= $e(t('Creando…')) ?>">
      <?= $csrfField ?><button class="btn" type="submit"><?= $e(t('Crear la política con un texto estándar')) ?></button>
    </form>
    <p class="hint"><?= $e(t('Se crea en borrador con un modelo de política de privacidad, cookies y protección de datos (RGPD, LOPDGDD y LSSI-CE) para que completes tus datos. No sustituye el asesoramiento legal.')) ?></p>
  <?php else: ?>
    <p><?= $e(t('Página:')) ?> <strong><?= $e($policy['title']) ?></strong> (<code>/<?= $e($policy['slug']) ?></code>) ·
      <span class="pill <?= $policy['status'] === 'published' ? 'pill-ok' : 'pill-warn' ?>"><?= $e($policy['status'] === 'published' ? t('publicada') : t('sin publicar')) ?></span></p>
    <p class="button-row">
      <a class="btn btn-sm" href="<?= $e($url('/admin/pages/' . $policy['id'] . '/editor')) ?>"><?= $e(t('Editar con el editor visual')) ?></a>
      <a class="btn btn-sm btn-ghost" href="<?= $e($url('/admin/pages/' . $policy['id'] . '/edit')) ?>"><?= $e(t('Ficha (publicar)')) ?></a>
      <?php if ($policy['status'] === 'published'): ?><a class="btn btn-sm btn-ghost" href="<?= $e($url('/' . $policy['slug'])) ?>" target="_blank" rel="noopener"><?= $e(t('Ver ↗')) ?></a><?php endif; ?>
    </p>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/settings/privacy')) ?>" data-busy="<?= $e(t('Guardando…')) ?>">
    <?= $csrfField ?>
    <label class="check"><input type="checkbox" name="banner" value="1"<?= $privacy['banner'] ? ' checked' : '' ?><?= $policy === null || $policy['status'] !== 'published' ? ' disabled' : '' ?>>
      <?= $e(t('Mostrar a los visitantes un aviso de privacidad para aceptar o rechazar, con enlace a la política')) ?></label>
    <?php if ($policy === null || $policy['status'] !== 'published'): ?><p class="hint"><?= $e(t('Se puede activar cuando la política esté publicada.')) ?></p><?php endif; ?>
    <div class="field"><label for="p-text"><?= $e(t('Texto del aviso')) ?></label>
      <textarea id="p-text" name="banner_text" rows="3" maxlength="400"><?= $e($privacy['banner_text']) ?></textarea>
      <p class="hint"><?= $e(t('Si el visitante acepta, los vídeos y mapas de terceros se cargan sin pedir el clic; si rechaza, cada uno pide «Cargar». La elección se guarda en su navegador, sin cookies, y puede cambiarla desde la política.')) ?></p></div>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
</section>

<section class="panel narrow" id="idioma">
  <h2><?= $e($t('Idioma principal del sitio')) ?></h2>
  <p class="muted small"><?= $e($t('El idioma de las páginas con direcciones sin prefijo (/quienes-somos), de los textos del sistema en esas páginas (botones de formularios, avisos), del acceso al panel y de los correos. Cada usuario puede elegir otro para su panel en «Mi perfil».')) ?></p>
  <form method="post" action="<?= $e($url('/admin/settings/locale')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="s-locale"><?= $e($t('Idioma principal')) ?></label>
      <select id="s-locale" name="locale">
        <?php foreach ($locales as $code => $name): ?>
          <option value="<?= $e($code) ?>" lang="<?= $e($code) ?>"<?= $siteLocale === $code ? ' selected' : '' ?>><?= $e($name) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button class="btn" type="submit"><?= $e($t('Guardar')) ?></button>
  </form>
</section>

<section class="panel narrow" id="idiomas">
  <h2><?= $e($t('Idiomas del contenido')) ?></h2>
  <p class="muted small"><?= $e($t('Para publicar las páginas en más de un idioma. Cada idioma adicional tiene sus direcciones con prefijo, como /en/about. Con un solo idioma no cambia nada.')) ?></p>
  <p class="small"><?= $e($t('Cómo se monta:')) ?></p>
  <ol class="small">
    <li><?= $e($t('Marca aquí los idiomas adicionales.')) ?></li>
    <li><?= $e($t('En la ficha de cada página, «Traducir a…» y publica la traducción (empieza por la página de inicio: será la portada de ese idioma).')) ?></li>
    <li><?= $e($t('En Diseño, «Crear versión» de la cabecera y el pie, y en Menús, del menú; tradúcelos.')) ?></li>
    <li><?= $e($t('Añade el widget «Selector de idioma» a la cabecera de cada idioma.')) ?></li>
  </ol>
  <?php $others = array_diff_key($locales, [$siteLocale => true]); ?>
  <?php if ($others === []): ?>
    <p class="muted"><?= $e($t('No hay otros idiomas instalados.')) ?></p>
  <?php else: ?>
    <form method="post" action="<?= $e($url('/admin/settings/languages')) ?>">
      <?= $csrfField ?>
      <fieldset class="fieldset">
        <legend><?= $e($t('Idiomas adicionales')) ?></legend>
        <?php foreach ($others as $code => $name): ?>
          <label class="check"><input type="checkbox" name="languages[]" value="<?= $e($code) ?>"<?= in_array($code, $additional, true) ? ' checked' : '' ?>> <span lang="<?= $e($code) ?>"><?= $e($name) ?></span> <span class="mono muted">/<?= $e(strtolower($code)) ?>/</span></label>
        <?php endforeach; ?>
      </fieldset>
      <p class="hint"><?= $e($t('Quitar un idioma no borra sus páginas: dejan de verse en la web hasta que lo vuelvas a activar. Las traducciones se crean desde la ficha de cada página («Traducir a…»).')) ?></p>
      <button class="btn" type="submit"><?= $e($t('Guardar')) ?></button>
    </form>
  <?php endif; ?>
</section>

<section class="panel narrow" id="ia">
  <h2><?= $e($t('Inteligencia artificial')) ?></h2>
  <p class="muted small"><?= $e($t('Las claves y modelos de IA y para qué se usa cada conexión: traducción, base de conocimiento y el asistente del sitio.')) ?></p>
  <p><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/ai')) ?>"><?= $e($t('Configurar la inteligencia artificial')) ?> →</a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/assistants/knowledge')) ?>"><?= $e($t('Base de conocimiento')) ?> →</a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/assistants')) ?>"><?= $e($t('Asistentes de IA')) ?> →</a>
    <?php if (\Kalyx\Core\Edition::has('google')): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/google')) ?>"><?= $e($t('Google')) ?> →</a><?php endif; ?></p>
</section>

<?php if ($canApi): ?>
<section class="panel narrow" id="api">
  <h2><?= $e($t('API REST')) ?></h2>
  <p class="muted small"><?= $e($t('Tokens para conectar otros programas con el sitio, orígenes permitidos y la documentación de la API.')) ?></p>
  <p><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/api')) ?>"><?= $e($t('Configurar la API')) ?> →</a></p>
</section>
<?php endif; ?>

<?php if ($optionalModules !== []): ?>
<section class="panel narrow" id="modulos">
  <h2><?= $e($t('Módulos')) ?></h2>
  <p class="muted small"><?= $e($t('Funciones incluidas en KALYX que vienen desactivadas. Activarlas no instala nada en el servidor.')) ?></p>
  <?php foreach (($moduleFailures ?? []) as $fName => $fWhy): ?>
    <div class="alert alert-warn small" role="note"><?= $e($t('El módulo creado con IA «{modulo}» no se ha cargado: {motivo}', ['modulo' => $fName, 'motivo' => $fWhy])) ?></div>
  <?php endforeach; ?>
  <form method="post" action="<?= $e($url('/admin/settings/modules')) ?>">
    <?= $csrfField ?>
    <?php
    // Grupos de módulos (v2): cada uno en su bloque, en orden; dentro, por 'position'.
    $groups = [
        'content' => [$t('Contenido'), $t('Entradas de blog y noticias, cada una con su menú, sus permisos y sus categorías.')],
        'languages' => [$t('Idiomas y traducción'), $t('Herramientas para publicar el sitio en varios idiomas.')],
        'commerce' => [$t('Comercio'), $t('Venta de productos y membresías. Se activan en este orden: Catálogo, después Tienda y, si quieres, Membresías.')],
        'other' => [$t('Otros'), ''],
        'custom' => [$t('Creados con IA (privados)'), $t('Módulos que escribió el agente de desarrollo y aprobó el propietario. Solo existen en este sitio.')],
    ];
    $byGroup = [];
    foreach ($optionalModules as $m) {
        $g = isset($groups[$m['group'] ?? '']) ? (string) $m['group'] : 'other';
        $byGroup[$g][] = $m;
    }
    ?>
    <?php foreach ($groups as $g => [$gLabel, $gHint]): ?>
      <?php if (!isset($byGroup[$g])) { continue; } usort($byGroup[$g], static fn (array $x, array $y): int => ((int) ($x['position'] ?? 99)) <=> ((int) ($y['position'] ?? 99))); ?>
      <fieldset class="fieldset module-group" id="modulos-<?= $e($g) ?>">
        <legend><?= $e($gLabel) ?></legend>
        <?php if ($gHint !== ''): ?><p class="hint"><?= $e($gHint) ?></p><?php endif; ?>
        <div class="module-cards">
        <?php foreach ($byGroup[$g] as $m): ?>
          <?php $on = in_array($m['name'], $activeModules, true); $st = $moduleStatus[(string) $m['name']] ?? ['missing' => [], 'requires' => []]; ?>
          <div class="module-card<?= $on ? ' is-on' : '' ?>">
            <label class="check"><input type="checkbox" name="modules[]" value="<?= $e((string) $m['name']) ?>"<?= $on ? ' checked' : '' ?>> <strong><?= $e($t((string) $m['label'])) ?></strong>
              <span class="pill <?= $on ? 'pill-ok' : 'pill-info' ?>"><?= $e($on ? $t('Activo') : $t('Inactivo')) ?></span></label>
            <?php if (isset($m['description'])): ?><p class="hint"><?= $e($t((string) $m['description'])) ?></p><?php endif; ?>
            <?php if ($st['requires'] !== []): ?><p class="hint"><?= $e($t('Necesita: {lista}.', ['lista' => implode(', ', $st['requires'])])) ?></p><?php endif; ?>
            <?php if (!$on && $st['missing'] !== []): ?>
              <div class="alert alert-warn small" role="note"><?= $e($t('Para activarlo falta:')) ?>
                <ul><?php foreach ($st['missing'] as $gap): ?><li><?= $e($gap) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?php if ($on && isset($m['settings'])): ?><p class="small"><a href="<?= $e($url((string) $m['settings'])) ?>"><?= $e($t('Configurar')) ?> →</a></p><?php endif; ?>
          </div>
        <?php endforeach; ?>
        </div>
        <?php if ($g === 'commerce'): ?>
          <input type="hidden" name="account_bar_shown" value="1">
          <label class="check"><input type="checkbox" name="account_bar" value="1"<?= ($accountBar ?? true) ? ' checked' : '' ?>> <?= $e($t('Mostrar en todas las páginas «Regístrate / Inicia sesión» o el nombre de la cuenta con «Salir»')) ?></label>
          <p class="hint"><?= $e($t('Una franja fina sobre la cabecera, con la Tienda o las Membresías activas. Si la quitas, puedes poner el widget «Mi cuenta (entrar y salir)» donde prefieras, por ejemplo en la cabecera.')) ?></p>
        <?php endif; ?>
      </fieldset>
    <?php endforeach; ?>
    <button class="btn" type="submit"><?= $e($t('Guardar')) ?></button>
  </form>
</section>
<?php endif; ?>

<section class="panel narrow" id="correo">
  <h2><?= $e(t('Correo saliente (SMTP)')) ?></h2>
  <p class="muted small"><?= $e(t('Se usa para los avisos de los formularios. Lo da tu proveedor de correo o de hosting. La contraseña se guarda cifrada y no se vuelve a mostrar.')) ?></p>
  <?php if ($mailMethod === 'gmail'): ?>
    <div class="alert alert-info" role="status"><?= $e(t('Los correos salen ahora por Gmail con la cuenta de Google conectada (Ajustes → Google). El servidor SMTP de abajo se usa si desactivas Gmail.')) ?></div>
  <?php elseif ($mailMethod === 'server'): ?>
    <div class="alert alert-info" role="status"><?= $e($smtp['from_email'] === '' ? t('Sin servidor SMTP, los correos salen con el correo del propio servidor (remitente no-reply@ el dominio del sitio). Funciona, pero con SMTP llegan mejor y no acaban en spam.') : t('Sin servidor SMTP, los correos salen con el correo del propio servidor. Funciona, pero con SMTP llegan mejor y no acaban en spam.')) ?></div>
  <?php elseif ($mailMethod === 'none'): ?>
    <div class="alert alert-warn" role="status"><?= $e($smtp['from_email'] === '' ? t('Ahora no sale ningún correo: este servidor no puede enviarlo por sí mismo o el sitio no tiene un dominio para el remitente. Configura un servidor SMTP.') : t('Ahora no sale ningún correo: este servidor no puede enviarlo por sí mismo. Configura un servidor SMTP.')) ?></div>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/settings/mail')) ?>" data-busy="<?= $e(t('Guardando…')) ?>" autocomplete="off">
    <?= $csrfField ?>
    <div class="form-grid">
      <div class="field"><label for="s-host"><?= $e(t('Servidor')) ?></label><input id="s-host" name="host" value="<?= $e($smtp['host']) ?>" placeholder="<?= $e(t('smtp.ejemplo.es')) ?>" maxlength="253"></div>
      <div class="field"><label for="s-port"><?= $e(t('Puerto')) ?></label><input id="s-port" name="port" type="number" min="1" max="65535" value="<?= $e($smtp['port']) ?>"></div>
      <div class="field"><label for="s-enc"><?= $e(t('Cifrado')) ?></label>
        <select id="s-enc" name="encryption">
          <?php foreach (['tls' => t('STARTTLS (puerto 587, recomendado)'), 'ssl' => t('SSL/TLS (puerto 465)'), 'none' => t('Sin cifrar (solo en red local)')] as $v => $l): ?>
            <option value="<?= $e($v) ?>"<?= $smtp['encryption'] === $v ? ' selected' : '' ?>><?= $e($l) ?></option>
          <?php endforeach; ?></select></div>
      <div class="field"><label for="s-user"><?= $e(t('Usuario')) ?></label><input id="s-user" name="username" value="<?= $e($smtp['username']) ?>" maxlength="200" autocomplete="off"></div>
      <div class="field"><label for="s-pass"><?= $e(t('Contraseña')) ?></label>
        <input id="s-pass" name="password" type="password" maxlength="500" autocomplete="new-password" placeholder="<?= $e($smtp['has_password'] ? t('Guardada (escribe otra para cambiarla)') : '') ?>">
        <?php if ($smtp['has_password']): ?><label class="check small"><input type="checkbox" name="clear_password" value="1"> <?= $e(t('Borrar la contraseña guardada')) ?></label><?php endif; ?></div>
      <div class="field"><label for="s-from"><?= $e(t('Remitente')) ?></label><input id="s-from" name="from_email" type="email" value="<?= $e($smtp['from_email']) ?>" placeholder="<?= $e(t('web@ejemplo.es')) ?>"></div>
      <div class="field"><label for="s-name"><?= $e(t('Nombre del remitente')) ?></label><input id="s-name" name="from_name" value="<?= $e($smtp['from_name']) ?>" maxlength="100" placeholder="<?= $e(t('Mi sitio')) ?>"></div>
    </div>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
  <form method="post" action="<?= $e($url('/admin/settings/mail/test')) ?>" class="mail-test" data-busy="<?= $e(t('Enviando…')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="s-test-to"><?= $e(t('Enviar un correo de prueba a')) ?></label>
      <input id="s-test-to" name="test_to" type="email" required maxlength="254" value="" placeholder="<?= $e(t('correo@ejemplo.es')) ?>" autocomplete="off"<?= $mailMethod === 'none' ? ' disabled' : '' ?>>
    </div>
    <button class="btn btn-ghost" type="submit"<?= $mailMethod === 'none' ? ' disabled' : '' ?>><?= $e(t('Enviar la prueba')) ?></button>
  </form>
</section>
