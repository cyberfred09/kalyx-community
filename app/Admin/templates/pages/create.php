<?php
defined('KALYX_ENTRY') || exit;
/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array{title: string, slug: string, template: string, locale: string} $values
 * @var array<string, string> $templates
 * @var array{multi: bool, names: array<string, string>, codes: array<string, string>} $langs
 * @var list<string> $errors
 */
?>
<p><a href="<?= $e($url('/admin/pages')) ?>"><?= $e(t('← Volver a páginas')) ?></a></p>
<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert"><?php foreach ($errors as $error): ?><div><?= $e($error) ?></div><?php endforeach; ?></div>
<?php endif; ?>
<section class="panel narrow">
  <h2><?= $e(t('Nueva página')) ?></h2>
  <form method="post" action="<?= $e($url('/admin/pages')) ?>" data-busy="<?= $e(t('Creando…')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="title"><?= $e(t('Título')) ?></label>
      <input id="title" name="title" required maxlength="255" value="<?= $e($values['title']) ?>" autofocus>
    </div>
    <?php if ($langs['multi']): ?>
      <div class="field">
        <label for="locale"><?= $e(t('Idioma')) ?></label>
        <select id="locale" name="locale">
          <?php foreach ($langs['names'] as $pageLocale => $name): ?>
            <option value="<?= $e($pageLocale) ?>" lang="<?= $e($langs['codes'][$pageLocale]) ?>"<?= $values['locale'] === (string) $pageLocale ? ' selected' : '' ?>><?= $e($name) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="hint"><?= $e(t('Para traducir una página que ya existe, usa «Traducir a…» en su ficha: así quedan enlazadas.')) ?></p>
      </div>
    <?php endif; ?>
    <div class="field">
      <label for="slug"><?= $e(t('Dirección')) ?> <span class="muted"><?= $e(t('(opcional: se genera a partir del título)')) ?></span></label>
      <div class="prefix"><span class="mono">/</span><input id="slug" name="slug" maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= $e($values['slug']) ?>" placeholder="<?= $e(t('quienes-somos')) ?>"></div>
      <p class="hint"><?= $e(t('Minúsculas sin acentos, números y guiones.')) ?></p>
    </div>
    <fieldset class="fieldset">
      <legend><?= $e(t('Plantilla inicial')) ?></legend>
      <?php foreach ($templates as $key => $label): ?>
        <label class="radio"><input type="radio" name="template" value="<?= $e($key) ?>"<?= $values['template'] === $key ? ' checked' : '' ?>> <?= $e($label) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <button class="btn" type="submit"><?= $e(t('Crear borrador')) ?></button>
  </form>
</section>
