<?php
defined('KALYX_ENTRY') || exit;
/**
 * Recuperar el acceso (ADR-0047): pedir el enlace, aviso de envío, elegir contraseña o enlace no válido.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $siteName
 * @var string $version
 * @var string $mode forgot | sent | open | reset | invalid
 * @var list<string> $errors
 * @var callable $t
 * @var string $lang
 */
$titles = ['forgot' => $t('¿Has olvidado tu contraseña?'), 'sent' => $t('Revisa tu correo'), 'open' => $t('Comprobando el enlace…'), 'reset' => $t('Elige una contraseña nueva'), 'invalid' => $t('Enlace no válido')];
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>"<?= ($theme ?? null) !== null ? ' data-theme="' . $e($theme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?= $e($titles[$mode]) ?> · <?= $e($siteName) ?></title>
<link rel="stylesheet" href="<?= $e($url('/assets/css/admin.css')) ?>">
</head>
<body>
<main class="auth">
  <div class="auth-card">
    <a class="brand" href="<?= $e($url('/')) ?>">KALYX<span>CMS</span></a>
    <h1><?= $e($titles[$mode]) ?></h1>

    <?php if ($mode === 'forgot'): ?>
      <p class="muted"><?= $e($t('Escribe el correo de tu cuenta y te enviaremos un enlace para elegir una contraseña nueva.')) ?></p>
      <form method="post" action="<?= $e($url('/admin/password/forgot')) ?>" data-busy="<?= $e($t('Enviando…')) ?>">
        <?= $csrfField ?>
        <div class="field">
          <label for="email"><?= $e($t('Email')) ?></label>
          <input id="email" name="email" type="email" required maxlength="255" autocomplete="username" autofocus>
        </div>
        <button class="btn btn-block" type="submit"><?= $e($t('Enviar el enlace')) ?></button>
      </form>

    <?php elseif ($mode === 'sent'): ?>
      <div class="alert alert-ok" role="status"><?= $e($t('Si hay una cuenta activa con ese correo, recibirás un enlace en unos minutos. Caduca en 30 minutos.')) ?></div>
      <p class="muted small"><?= $e($t('Si no llega, revisa la carpeta de correo no deseado o pide ayuda a quien administra el sitio.')) ?></p>

    <?php elseif ($mode === 'open'): ?>
      <form method="post" action="<?= $e($url('/admin/password/reset/open')) ?>" id="k-open" hidden>
        <?= $csrfField ?>
        <input type="hidden" name="token" value="">
      </form>
      <div class="alert alert-fail" role="alert" id="k-open-bad" hidden><?= $e($t('El enlace no es válido o ha caducado. Pide otro.')) ?></div>
      <noscript><div class="alert alert-fail" role="alert"><?= $e($t('Activa JavaScript para usar el enlace de recuperación.')) ?></div></noscript>

    <?php elseif ($mode === 'reset'): ?>
      <?php foreach ($errors as $error): ?>
        <div class="alert alert-fail" role="alert"><?= $e($error) ?></div>
      <?php endforeach; ?>
      <p class="muted small"><?= $e($t('Al menos 12 caracteres. Se cerrarán las sesiones abiertas de tu cuenta en todos los dispositivos.')) ?></p>
      <form method="post" action="<?= $e($url('/admin/password/reset')) ?>" data-busy="<?= $e($t('Guardando…')) ?>">
        <?= $csrfField ?>
        <div class="field">
          <label for="password"><?= $e($t('Contraseña nueva')) ?></label>
          <input id="password" name="password" type="password" required minlength="12" autocomplete="new-password" autofocus>
        </div>
        <div class="field">
          <label for="password_confirm"><?= $e($t('Repite la contraseña')) ?></label>
          <input id="password_confirm" name="password_confirm" type="password" required minlength="12" autocomplete="new-password">
        </div>
        <button class="btn btn-block" type="submit"><?= $e($t('Guardar la contraseña')) ?></button>
      </form>

    <?php else: ?>
      <div class="alert alert-fail" role="alert"><?= $e($t('El enlace no es válido o ha caducado. Pide otro.')) ?></div>
    <?php endif; ?>

    <p class="auth-foot muted">
      <?php if ($mode === 'invalid' || $mode === 'open'): ?><a href="<?= $e($url('/admin/password/forgot')) ?>"><?= $e($t('Pedir otro enlace')) ?></a> · <?php endif; ?>
      <a href="<?= $e($url('/admin/login')) ?>"><?= $e($t('Volver al acceso')) ?></a>
    </p>
  </div>
</main>
<script nonce="<?= $e($nonce) ?>">
<?php if ($mode === 'open'): ?>
(function () {
  var m = /^#token=([A-Za-z0-9_-]{43})$/.exec(location.hash);
  history.replaceState(null, '', location.pathname); // fuera de la barra y del historial
  var f = document.getElementById('k-open');
  if (m && f) { f.elements.token.value = m[1]; f.submit(); }
  else { document.getElementById('k-open-bad').hidden = false; }
})();
<?php endif; ?>
document.querySelectorAll('form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.textContent = f.getAttribute('data-busy'); }
  });
});
</script>
</body>
</html>
