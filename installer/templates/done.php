<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var string $siteName
 * @var string $siteUrl
 * @var string $email
 * @var bool $secure
 * @var string $mailMethod smtp | server | none
 * @var bool $fpm
 * @var callable $t
 */
?>
<h1>✓ <?= $e($t('KALYX CMS está instalado')) ?></h1>
<p><?= $e($t('{sitio} ya está listo. Has iniciado sesión como {email} (Full Access).', ['sitio' => $siteName, 'email' => $email])) ?></p>

<div class="alert alert-ok">
  <ul>
    <li><?= $e($t('Base de datos creada y roles iniciales cargados (Reader, Content Editor, Publisher, Full Access).')) ?></li>
    <li><?= $e($t('Configuración guardada en config/app.php y config/database.php con permisos 0600.')) ?></li>
    <li><?= $e($t('Clave de cifrado APP_KEY generada.')) ?></li>
    <li><?= $e($t('Instalador bloqueado mediante storage/installed.lock y clave de instalación eliminada.')) ?></li>
    <li><?= $e($t('Instalación registrada en el log de auditoría.')) ?></li>
  </ul>
</div>

<h2><?= $e($t('Funciona solo')) ?></h2>
<ul>
  <li><?= $e($t('Las tareas de mantenimiento (retención de formularios, limpieza de sesiones y de subidas abandonadas) se ejecutan solas tras las visitas, sin cron.')) ?>
    <?php if (!$fpm): ?><?= $e($t('Si tu hosting permite cron, puedes añadir «php kalyx schedule:run» cada 15–60 minutos.')) ?><?php endif; ?></li>
  <li><?= $e($t('Al subir una versión nueva, el panel te mostrará el botón «Actualizar la base de datos».')) ?></li>
  <?php if ($mailMethod === 'server'): ?>
    <li><?= $e($t('Los correos saldrán con el correo del servidor. Para que lleguen mejor, configura SMTP en Ajustes → Correo.')) ?></li>
  <?php else: ?>
    <li><?= $e($t('Este servidor no envía correo por sí mismo: configura un servidor SMTP en Ajustes → Correo para recibir los avisos de los formularios.')) ?></li>
  <?php endif; ?>
</ul>

<?php if (!$secure): ?>
  <div class="alert alert-warn"><?= $e($t('El sitio funciona sin HTTPS. Es aceptable en una red local, pero en producción configura un certificado TLS antes de publicar: las cookies de sesión solo se marcan como Secure bajo HTTPS.')) ?></div>
<?php endif; ?>

<h2><?= $e($t('Copia de seguridad')) ?></h2>
<p><?= $e($t('Guarda una copia de config/app.php en un lugar seguro: si se pierde la APP_KEY, los secretos cifrados (claves API, etc.) no podrán recuperarse.')) ?></p>

<div class="actions">
  <a class="btn btn-ghost" href="<?= $e($siteUrl) ?>"><?= $e($t('Ver el sitio')) ?></a>
  <a class="btn" href="<?= $e($siteUrl . 'admin') ?>"><?= $e($t('Ir al panel →')) ?></a>
</div>
