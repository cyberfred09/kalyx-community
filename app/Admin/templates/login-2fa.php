<?php
defined('KALYX_ENTRY') || exit;
/**
 * Segundo paso del inicio de sesión (ADR-0049, F3): código de la app o de recuperación.
 *
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $siteName
 * @var string $version
 * @var string|null $error
 * @var callable $t
 * @var string $lang
 */
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>"<?= ($theme ?? null) !== null ? ' data-theme="' . $e($theme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($t('Verificación en dos pasos')) ?> · <?= $e($siteName) ?></title>
<link rel="stylesheet" href="<?= $e($url('/assets/css/admin.css')) ?>">
</head>
<body>
<main class="auth">
  <div class="auth-card">
    <a class="brand" href="<?= $e($url('/')) ?>">KALYX<span>CMS</span></a>
    <h1><?= $e($t('Verificación en dos pasos')) ?></h1>
    <?php if ($error !== null): ?>
      <div class="alert alert-fail" role="alert"><?= $e($error) ?></div>
    <?php endif; ?>
    <p class="muted"><?= $e($t('Escribe el código de 6 cifras de tu app de autenticación.')) ?></p>
    <form method="post" action="<?= $e($url('/admin/login/2fa')) ?>" data-busy="<?= $e($t('Comprobando…')) ?>">
      <?= $csrfField ?>
      <div class="field">
        <label for="code"><?= $e($t('Código')) ?></label>
        <input id="code" name="code" required maxlength="16" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" autofocus>
        <p class="hint"><?= $e($t('¿No tienes el móvil? Escribe uno de tus códigos de recuperación (por ejemplo, ABCDE-23456).')) ?></p>
      </div>
      <button class="btn btn-block" type="submit"><?= $e($t('Entrar')) ?></button>
    </form>
    <p class="auth-foot muted"><a href="<?= $e($url('/admin/login')) ?>"><?= $e($t('Volver al acceso')) ?></a></p>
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
