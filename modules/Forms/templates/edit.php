<?php
defined('KALYX_ENTRY') || exit;
/**
 * Constructor de un formulario. La interfaz la monta forms-builder.js a partir de la
 * configuración (JSON no ejecutable); sin JavaScript se explica que hace falta.
 *
 * @var callable $e
 * @var callable $url
 * @var string $nonce
 * @var array<string, mixed> $form
 * @var array<string, mixed> $config
 */
use Kalyx\Core\Security\Escaper;
?>
<p><a href="<?= $e($url('/admin/forms')) ?>"><?= $e(t('← Formularios')) ?></a> · <a href="<?= $e($url('/admin/forms/' . $form['id'] . '/responses')) ?>"><?= $e(t('Respuestas ({n})', ['n' => $config['submissions']])) ?></a></p>
<div id="fb-root" class="fb">
  <noscript><div class="alert alert-fail"><?= $e(t('El constructor de formularios necesita JavaScript.')) ?></div></noscript>
</div>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/forms-builder.js'])) ?></script>
<script type="application/json" id="fb-config"><?= Escaper::js($config) ?></script>
<script type="module" src="<?= $e($url('/assets/js/forms-builder.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
