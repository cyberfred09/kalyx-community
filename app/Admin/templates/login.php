<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $siteName
 * @var string $version
 * @var string $email
 * @var string|null $error
 * @var string $next
 * @var bool $bye
 * @var bool $resetDone se acaba de cambiar la contraseña con un enlace (ADR-0047)
 * @var bool $canReset se ofrece «¿Has olvidado tu contraseña?» (hay SMTP y dirección del sitio)
 * @var callable $t traduce un texto (ADR-0042)
 * @var string $lang
 */
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>"<?= ($theme ?? null) !== null ? ' data-theme="' . $e($theme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($t('Acceso')) ?> · <?= $e($siteName) ?></title>
<link rel="stylesheet" href="<?= $e($url('/assets/css/admin.css')) ?>">
</head>
<body>
<main class="auth">
  <div class="auth-card">
    <a class="brand" href="<?= $e($url('/')) ?>">KALYX<span>CMS</span></a>
    <h1><?= $e($t('Acceso al panel de {sitio}', ['sitio' => $siteName])) ?></h1>

    <?php if ($error !== null): ?>
      <div class="alert alert-fail" role="alert"><?= $e($error) ?></div>
    <?php elseif ($bye): ?>
      <div class="alert alert-ok" role="status"><?= $e($t('Has cerrado la sesión.')) ?></div>
    <?php elseif ($restored ?? false): ?>
      <div class="alert alert-ok" role="status"><?= $e($t('Copia restaurada. Entra con una cuenta de la copia.')) ?></div>
    <?php elseif ($resetDone): ?>
      <div class="alert alert-ok" role="status"><?= $e($t('Contraseña cambiada. Entra con la nueva.')) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= $e($url('/admin/login')) ?>" data-busy="<?= $e($t('Comprobando…')) ?>">
      <?= $csrfField ?>
      <input type="hidden" name="next" value="<?= $e($next) ?>">
      <div class="field">
        <label for="email"><?= $e($t('Email')) ?></label>
        <input id="email" name="email" type="email" required autocomplete="username" value="<?= $e($email) ?>"<?= $email === '' ? ' autofocus' : '' ?>>
      </div>
      <div class="field">
        <label for="password"><?= $e($t('Contraseña')) ?></label>
        <input id="password" name="password" type="password" required autocomplete="current-password"<?= $email !== '' ? ' autofocus' : '' ?>>
      </div>
      <button class="btn btn-block" type="submit"><?= $e($t('Entrar')) ?></button>
    </form>
    <?php if ($canReset): ?>
      <p class="auth-foot"><a href="<?= $e($url('/admin/password/forgot')) ?>"><?= $e($t('¿Has olvidado tu contraseña?')) ?></a></p>
    <?php endif; ?>
    <p class="auth-foot muted">KALYX CMS <?= $e($version) ?></p>
  </div>
</main>
<script nonce="<?= $e($nonce) ?>">
document.querySelectorAll('form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button[type=submit]');
    if (b) { b.disabled = true; b.textContent = f.getAttribute('data-busy'); }
  });
});
</script>
</body>
</html>
