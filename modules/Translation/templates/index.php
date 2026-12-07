<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, string|bool|null> $config (sin claves: solo has_*_key; ai_connection = nombre de la conexión de IA o null)
 */
$providers = [
    'mymemory' => ['MyMemory', t('Sin clave. Unos 5.000 caracteres al día (50.000 con un correo de contacto). Calidad variable.')],
    'deepl' => ['DeepL', t('Con tu clave de DeepL (la gratuita da 500.000 caracteres al mes). La mejor calidad en idiomas europeos.')],
    'microsoft' => ['Microsoft Translator', t('Con la clave y la región de un recurso Translator de Azure (el plan F0 da 2 millones de caracteres al mes). Unos 130 idiomas.')],
    'ai' => [t('Modelo de IA'), $config['ai_connection'] !== null
        ? t('Usa la conexión «{conexion}» de Ajustes → Inteligencia artificial. Traducción más natural y atenta al contexto; se paga por uso.', ['conexion' => $config['ai_connection']])
        : t('Necesita una conexión de IA (Claude u OpenAI) con el uso «Traducción» en Ajustes → Inteligencia artificial.')],
];
// Community (ADR-0059): solo MyMemory; DeepL, Microsoft y la IA son de la edición completa.
$providers = array_intersect_key($providers, array_flip(\Modules\Translation\Domain\TranslationSettings::providers()));
$paid = isset($providers['deepl']);
?>
<p class="muted"><?= $e(t('Al traducir una página, sus textos se envían al proveedor elegido y el resultado se guarda como borrador para revisarlo. Nunca se publica solo.')) ?></p>

<section class="panel narrow">
  <h2><?= $e(t('Proveedor')) ?></h2>
  <form method="post" action="<?= $e($url('/admin/translation')) ?>" autocomplete="off">
    <?= $csrfField ?>
    <fieldset class="fieldset">
      <legend><?= $e(t('Proveedor que se usa al traducir')) ?></legend>
      <?php foreach ($providers as $name => [$label, $hint]): ?>
        <label class="check"><input type="radio" name="provider" value="<?= $e($name) ?>"<?= $config['provider'] === $name ? ' checked' : '' ?>> <strong><?= $e($label) ?></strong></label>
        <p class="hint"><?= $e($hint) ?></p>
      <?php endforeach; ?>
    </fieldset>

    <fieldset class="fieldset">
      <legend>MyMemory</legend>
      <div class="field">
        <label for="t-email"><?= $e(t('Correo de contacto (opcional)')) ?></label>
        <input id="t-email" type="email" name="mymemory_email" value="<?= $e($config['mymemory_email']) ?>" maxlength="190">
        <p class="hint"><?= $e(t('MyMemory lo pide para subir el cupo diario; se envía con cada petición.')) ?></p>
      </div>
    </fieldset>

    <?php if ($paid): ?>
    <fieldset class="fieldset">
      <legend>DeepL</legend>
      <div class="field">
        <label for="t-deepl"><?= $e(t('Clave de API')) ?></label>
        <input id="t-deepl" type="password" name="deepl_key" value="" maxlength="200" placeholder="<?= $e($config['has_deepl_key'] ? t('•••• configurada (escribe otra para cambiarla)') : '') ?>">
        <?php if ($config['has_deepl_key']): ?><label class="check"><input type="checkbox" name="clear_deepl" value="1"> <?= $e(t('Borrar la clave')) ?></label><?php endif; ?>
      </div>
    </fieldset>

    <fieldset class="fieldset">
      <legend>Microsoft Translator</legend>
      <div class="field">
        <label for="t-ms"><?= $e(t('Clave de API')) ?></label>
        <input id="t-ms" type="password" name="microsoft_key" value="" maxlength="200" placeholder="<?= $e($config['has_microsoft_key'] ? t('•••• configurada (escribe otra para cambiarla)') : '') ?>">
        <?php if ($config['has_microsoft_key']): ?><label class="check"><input type="checkbox" name="clear_microsoft" value="1"> <?= $e(t('Borrar la clave')) ?></label><?php endif; ?>
      </div>
      <div class="field">
        <label for="t-region"><?= $e(t('Región del recurso')) ?></label>
        <input id="t-region" name="microsoft_region" value="<?= $e($config['microsoft_region']) ?>" maxlength="32" placeholder="westeurope">
      </div>
    </fieldset>
    <p class="small"><a href="<?= $e($url('/admin/ai')) ?>"><?= $e(t('Las claves de los modelos de IA están en Ajustes → Inteligencia artificial')) ?> →</a></p>
    <p class="hint"><?= $e(t('Las claves se guardan cifradas y no se vuelven a mostrar.')) ?></p>
    <?php endif; ?>

    <fieldset class="fieldset" id="glosario">
      <legend><?= $e(t('Glosario')) ?></legend>
      <div class="field">
        <label for="t-glossary"><?= $e(t('Términos (uno por línea)')) ?></label>
        <textarea id="t-glossary" name="glossary" rows="6" spellcheck="false"><?= $e((string) $config['glossary']) ?></textarea>
        <p class="hint"><?= $e(t('«KALYX» no se traduce nunca. «Carrito | en: Cart | pt-BR: Carrinho» se traduce siempre así a esos idiomas (y no se toca en los demás). Lo respetan DeepL, Microsoft, MyMemory y los modelos de IA; el traductor del navegador no.')) ?></p>
      </div>
    </fieldset>

    <fieldset class="fieldset" id="tope">
      <legend><?= $e(t('Tope mensual de caracteres')) ?></legend>
      <p class="hint"><?= $e(t('Al llegar al tope, ese traductor deja de usarse hasta el mes siguiente. Vacío = sin tope. Los modelos de IA tienen sus límites en Ajustes → Inteligencia artificial.')) ?></p>
      <div class="form-grid">
        <?php foreach (array_intersect_key(['mymemory' => 'MyMemory', 'deepl' => 'DeepL', 'microsoft' => 'Microsoft Translator'], $providers) as $name => $label): ?>
          <div class="field">
            <label for="t-cap-<?= $e($name) ?>"><?= $e($label) ?></label>
            <input id="t-cap-<?= $e($name) ?>" name="cap_<?= $e($name) ?>" inputmode="numeric" pattern="[0-9]*" value="<?= $e((string) ($config['caps'][$name] ?? '')) ?>" placeholder="<?= $e($name === 'deepl' ? '500000' : '') ?>">
            <p class="hint"><?= $e(t('Este mes: {n} caracteres', ['n' => number_format((int) ($config['usage'][$name] ?? 0), 0, ',', '.')])) ?></p>
          </div>
        <?php endforeach; ?>
      </div>
    </fieldset>
    <button class="btn" type="submit"><?= $e(t('Guardar')) ?></button>
  </form>
</section>

<section class="panel narrow">
  <h2><?= $e(t('Probar conexión')) ?></h2>
  <p class="muted small"><?= $e(t('Traduce una palabra de prueba para comprobar la clave y que el hosting permite conexiones salientes. Guarda antes los cambios.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/translation/test')) ?>" data-busy="<?= $e(t('Probando…')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="t-test"><?= $e(t('Proveedor')) ?></label>
      <select id="t-test" name="provider">
        <?php foreach ($providers as $name => [$label]): ?><option value="<?= $e($name) ?>"<?= $config['provider'] === $name ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
      </select>
    </div>
    <button class="btn btn-ghost" type="submit"><?= $e(t('Probar conexión')) ?></button>
  </form>
</section>

<section class="panel narrow">
  <h2><?= $e(t('Traductor del navegador')) ?></h2>
  <p class="muted small"><?= $e(t('No necesita configuración ni envía nada fuera: traduce en el ordenador de quien edita. Está en Chrome y Edge de escritorio recientes, solo con el panel abierto por HTTPS, y se ofrece en el editor visual («Volver a traducir toda la página») cuando el navegador lo admite.')) ?></p>
</section>
