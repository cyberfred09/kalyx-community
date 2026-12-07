<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var callable $t
 * @var string $csrfField
 * @var array<string, mixed> $form
 * @var list<string> $errors
 * @var array{errors: list<string>, warnings: list<string>, info: list<string>}|null $report
 */
?>
<h1><?= $e($t('Base de datos')) ?></h1>
<p class="muted"><?= $e($t('Elige el motor que te ofrece tu servidor. En la mayoría de hostings es MySQL o MariaDB. Usa una base de datos vacía y un usuario con permisos solo sobre ella.')) ?></p>

<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert">
    <?= $e($t('No se puede continuar:')) ?>
    <ul><?php foreach ($errors as $error): ?><li><?= $e($error) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>
<?php if (!empty($report['warnings'])): ?>
  <div class="alert alert-warn">
    <ul><?php foreach ($report['warnings'] as $warning): ?><li><?= $e($warning) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form method="post" action="<?= $e($url('/install/database')) ?>" data-busy="<?= $e($t('Comprobando conexión…')) ?>" autocomplete="off">
  <?= $csrfField ?>
  <fieldset class="engines">
    <legend><?= $e($t('Motor')) ?></legend>
    <?php foreach (['mysql' => ['MySQL / MariaDB', $t('Lo habitual en hosting (cPanel, Plesk). MySQL 8.0.16+ o MariaDB 10.6+.')],
                    'pgsql' => ['PostgreSQL', $t('Motor de referencia del desarrollo. PostgreSQL 14+.')]] as $value => [$label, $hint]): ?>
      <label class="engine">
        <input type="radio" name="driver" value="<?= $e($value) ?>"<?= ($form['driver'] ?? 'mysql') === $value ? ' checked' : '' ?>>
        <span><strong><?= $e($label) ?></strong><small><?= $e($hint) ?></small></span>
      </label>
    <?php endforeach; ?>
  </fieldset>
  <div class="grid">
    <div class="full">
      <label for="host"><?= $e($t('Servidor')) ?> <small><?= $e($t('(casi siempre localhost; en Docker, el nombre del contenedor)')) ?></small></label>
      <input id="host" name="host" required value="<?= $e($form['host'] ?? '') ?>" spellcheck="false">
    </div>
    <div>
      <label for="database"><?= $e($t('Base de datos')) ?></label>
      <input id="database" name="database" required value="<?= $e($form['database'] ?? '') ?>" spellcheck="false">
    </div>
    <div>
      <label for="username"><?= $e($t('Usuario')) ?></label>
      <input id="username" name="username" required value="<?= $e($form['username'] ?? '') ?>" spellcheck="false">
    </div>
    <div>
      <label for="password"><?= $e($t('Contraseña')) ?></label>
      <input id="password" name="password" type="password" autocomplete="new-password">
    </div>
    <div>
      <label for="port"><?= $e($t('Puerto')) ?> <small><?= $e($t('(vacío: 3306 o 5432)')) ?></small></label>
      <input id="port" name="port" type="number" min="1" max="65535" value="<?= $e($form['port'] ?? '') ?>" placeholder="<?= $e($t('automático')) ?>">
    </div>
  </div>
  <div class="actions">
    <a class="link" href="<?= $e($url('/install')) ?>"><?= $e($t('← Requisitos')) ?></a>
    <button class="btn" type="submit"><?= $e($t('Probar conexión y continuar')) ?></button>
  </div>
  <p class="muted small"><?= $e($t('¿Mueves un sitio desde otro servidor?')) ?>
    <button class="link" type="submit" name="mode" value="restore"><?= $e($t('Probar la conexión y restaurar una copia en lugar de instalar desde cero')) ?></button></p>
</form>
