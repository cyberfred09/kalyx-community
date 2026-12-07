<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, string> $form
 * @var list<string> $errors
 * @var array{errors?: list<string>, warnings?: list<string>, info?: list<string>} $dbReport
 * @var list<string> $timezones
 * @var callable $t
 */
?>
<h1><?= $e($t('Sitio y administrador')) ?></h1>

<?php if (!empty($dbReport['info']) || !empty($dbReport['warnings'])): ?>
  <div class="alert alert-ok">
    <?= $e($t('Conexión verificada.')) ?>
    <ul>
      <?php foreach ($dbReport['info'] ?? [] as $info): ?><li><?= $e($info) ?></li><?php endforeach; ?>
      <?php foreach ($dbReport['warnings'] ?? [] as $warning): ?><li>⚠ <?= $e($warning) ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert">
    <ul><?php foreach ($errors as $error): ?><li><?= $e($error) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form method="post" action="<?= $e($url('/install/admin')) ?>" data-busy="<?= $e($t('Instalando… (no cierres la página)')) ?>">
  <?= $csrfField ?>
  <h2><?= $e($t('Sitio')) ?></h2>
  <div class="grid">
    <div class="full">
      <label for="site_name"><?= $e($t('Nombre del sitio')) ?></label>
      <input id="site_name" name="site_name" required maxlength="120" value="<?= $e($form['site_name']) ?>">
    </div>
    <div>
      <label for="site_url"><?= $e($t('URL pública')) ?></label>
      <input id="site_url" name="site_url" type="url" required value="<?= $e($form['site_url']) ?>">
    </div>
    <div>
      <label for="timezone"><?= $e($t('Zona horaria')) ?></label>
      <select id="timezone" name="timezone">
        <?php foreach ($timezones as $tz): ?>
          <option value="<?= $e($tz) ?>"<?= $tz === $form['timezone'] ? ' selected' : '' ?>><?= $e($tz) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <h2><?= $e($t('Superadministrador')) ?> <small class="muted"><?= $e($t('(rol Full Access)')) ?></small></h2>
  <div class="grid">
    <div>
      <label for="first_name"><?= $e($t('Nombre')) ?></label>
      <input id="first_name" name="first_name" required maxlength="100" value="<?= $e($form['first_name']) ?>" autocomplete="given-name">
    </div>
    <div>
      <label for="last_name"><?= $e($t('Apellidos')) ?> <small><?= $e($t('(opcional)')) ?></small></label>
      <input id="last_name" name="last_name" maxlength="100" value="<?= $e($form['last_name']) ?>" autocomplete="family-name">
    </div>
    <div class="full">
      <label for="email"><?= $e($t('Email')) ?> <small><?= $e($t('(será tu usuario de acceso)')) ?></small></label>
      <input id="email" name="email" type="email" required value="<?= $e($form['email']) ?>" autocomplete="username">
    </div>
    <div>
      <label for="password"><?= $e($t('Contraseña')) ?> <small><?= $e($t('(mín. 12 caracteres)')) ?></small></label>
      <input id="password" name="password" type="password" required minlength="12" autocomplete="new-password">
    </div>
    <div>
      <label for="password_confirm"><?= $e($t('Repite la contraseña')) ?></label>
      <input id="password_confirm" name="password_confirm" type="password" required minlength="12" autocomplete="new-password">
    </div>
  </div>

  <div class="actions">
    <a class="link" href="<?= $e($url('/install/database')) ?>"><?= $e($t('← Base de datos')) ?></a>
    <button class="btn" type="submit"><?= $e($t('Instalar KALYX')) ?></button>
  </div>
</form>
