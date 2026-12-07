<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var callable $t traduce un texto (ADR-0042)
 * @var string $csrfField
 * @var array<string, list<array{label: string, status: string, detail: string}>> $groups
 * @var bool $blocked
 * @var string|null $error
 * @var bool $keyOk
 * @var string $keyPath
 * @var list<string> $prepared lo que el Wizard ha creado o repuesto (ADR-0037)
 * @var list<string> $unprepared lo que no pudo crear o reponer
 * @var array<string, string> $locales idiomas disponibles (código => nombre)
 * @var string $lang idioma actual del Wizard
 */
$labels = ['ok' => $t('OK'), 'warn' => $t('AVISO'), 'fail' => $t('ERROR')];
?>
<?php if (count($locales) > 1): ?>
  <nav class="langs" aria-label="<?= $e($t('Idioma')) ?>">
    <?php foreach ($locales as $code => $name): ?>
      <?php if ($code === $lang): ?>
        <span aria-current="true" lang="<?= $e($code) ?>"><?= $e($name) ?></span>
      <?php else: ?>
        <a href="<?= $e($url('/install?lang=' . $code)) ?>" lang="<?= $e($code) ?>" hreflang="<?= $e($code) ?>"><?= $e($name) ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
<?php endif; ?>
<h1><?= $e($t('Bienvenido a KALYX CMS')) ?></h1>
<p class="muted"><?= $e($t('Comprobamos que el servidor cumple los requisitos y que ningún archivo interno es accesible desde Internet.')) ?></p>

<?php if ($prepared !== []): ?>
  <div class="alert alert-ok" role="status">
    <?= $e($t('Hemos preparado el servidor:')) ?>
    <ul><?php foreach ($prepared as $line): ?><li><?= $e($line) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<?php if ($unprepared !== []): ?>
  <div class="alert alert-warn" role="status">
    <?= $e($t('No hemos podido completar la preparación (las pruebas de aislamiento de abajo dicen si es un problema):')) ?>
    <ul><?php foreach ($unprepared as $line): ?><li><?= $e($line) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<?php if ($error !== null): ?>
  <div class="alert alert-fail" role="alert"><?= $e($error) ?></div>
<?php endif; ?>

<?php if ($blocked): ?>
  <div class="alert alert-fail" role="alert"><?= $e($t('Hay requisitos sin cumplir (marcados como ERROR). Corrígelos y recarga esta página.')) ?></div>
<?php endif; ?>

<?php foreach ($groups as $group => $items): ?>
  <h2><?= $e($group) ?></h2>
  <table>
    <?php foreach ($items as $item): ?>
      <tr>
        <td><?= $e($item['label']) ?></td>
        <td><span class="badge b-<?= $e($item['status']) ?>"><?= $e($labels[$item['status']]) ?></span><?= $e($item['detail']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
<?php endforeach; ?>

<?php if ($keyOk): ?>
  <div class="actions">
    <span class="muted"><?= $e($t('Clave verificada.')) ?></span>
    <a class="btn" href="<?= $e($url('/install/database')) ?>"><?= $e($t('Continuar →')) ?></a>
  </div>
<?php elseif (!$blocked): ?>
  <h2><?= $e($t('Clave de instalación')) ?></h2>
  <p><?= $e($t('Para demostrar que tienes acceso al servidor, se ha generado una clave en este archivo. Consúltala por SSH, SFTP o el gestor de archivos de tu hosting:')) ?></p>
  <p><span class="path"><?= $e($keyPath) ?></span></p>
  <form method="post" action="<?= $e($url('/install')) ?>" data-busy="<?= $e($t('Verificando…')) ?>" autocomplete="off">
    <?= $csrfField ?>
    <label for="install_key"><?= $e($t('Clave')) ?></label>
    <input class="key" id="install_key" name="install_key" required placeholder="xxxxxx-xxxxxx-xxxxxx-xxxxxx" spellcheck="false" autofocus>
    <div class="actions">
      <span class="muted"><?= $e($t('Se elimina automáticamente al terminar la instalación.')) ?></span>
      <button class="btn" type="submit"><?= $e($t('Verificar y continuar')) ?></button>
    </div>
  </form>
<?php endif; ?>
