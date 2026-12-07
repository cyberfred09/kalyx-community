<?php
defined('KALYX_ENTRY') || exit;
/**
 * Contenido de la página de muestra del editor de temas (V4-b): texto, botones, tarjetas, un
 * formulario y una caja con las clases del sitio, para ver de un vistazo las fichas del tema.
 * Sin datos del sitio ni del usuario. El formulario no envía nada (botón type="button").
 *
 * @var callable $e
 */
?>
<div class="k-text">
  <p><?= $e(t('Este es un texto de ejemplo con')) ?> <a href="#"><?= $e(t('un enlace')) ?></a>. <?= $e(t('Los colores, las esquinas, las sombras y las fuentes cambian con el tema; el contenido de tus páginas, no.')) ?></p>
  <h2><?= $e(t('Un título de sección')) ?></h2>
  <p><?= $e(t('Un párrafo más para ver el texto secundario, las listas y las citas:')) ?></p>
  <ul><li><?= $e(t('Primer punto de una lista')) ?></li><li><?= $e(t('Segundo punto')) ?></li></ul>
  <blockquote><?= $e(t('Una cita destacada en el texto.')) ?></blockquote>
  <h3><?= $e(t('Un subtítulo')) ?></h3>
</div>
<p>
  <a class="k-button k-button-primary" href="#"><?= $e(t('Botón principal')) ?></a>
  <a class="k-button k-button-secondary" href="#"><?= $e(t('Botón secundario')) ?></a>
  <a class="k-button k-button-link" href="#"><?= $e(t('Enlace')) ?></a>
</p>
<ul class="k-plans k-plans-cols-3">
  <?php foreach ([[t('Básico'), '9 €'], [t('Profesional'), '29 €'], [t('Empresa'), '99 €']] as $i => [$name, $price]): ?>
    <li class="k-plan<?= $i === 1 ? ' is-member' : '' ?>">
      <h3 class="k-plan-name"><?= $e($name) ?></h3>
      <p class="k-plan-price"><strong><?= $e($price) ?></strong> <span class="k-plan-duration"><?= $e(t('al mes')) ?></span></p>
      <p class="k-plan-text"><?= $e(t('Una tarjeta con borde, esquinas y sombra del tema.')) ?></p>
      <p><a class="k-button k-button-primary" href="#"><?= $e(t('Elegir')) ?></a></p>
    </li>
  <?php endforeach; ?>
</ul>
<div class="k-account-box">
  <h2><?= $e(t('Una caja de contenido')) ?></h2>
  <form class="k-form" action="#" aria-label="<?= $e(t('Formulario de ejemplo')) ?>">
    <div class="k-form-field"><label for="ks-name"><?= $e(t('Nombre')) ?></label><input id="ks-name" name="n" placeholder="<?= $e(t('Tu nombre')) ?>"></div>
    <div class="k-form-field"><label for="ks-msg"><?= $e(t('Mensaje')) ?></label><textarea id="ks-msg" name="m" rows="3"></textarea></div>
    <p><button class="k-button k-button-primary" type="button"><?= $e(t('Enviar')) ?></button></p>
  </form>
</div>
