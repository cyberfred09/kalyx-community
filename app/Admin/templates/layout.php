<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\User\UserRepository;

/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var string $nonce
 * @var string $siteName
 * @var string $version
 * @var string $title
 * @var list<array{label: string, path: string|null}> $crumbs migas de pan (vacías en el Escritorio)
 * @var string $content HTML ya renderizado
 * @var array<string, mixed> $user
 * @var list<array{label: string, path: string, ready: bool, icon: string, active: bool}> $nav
 * @var list<array{0: string, 1: string}> $flash
 * @var string|null $theme light | dark | null (el del sistema)
 * @var bool $navCollapsed
 * @var bool $oneColumn una columna en pantallas anchas (V4-a)
 * @var string $here ruta actual, para volver tras cambiar una preferencia
 * @var callable $t traduce un texto (ADR-0042)
 * @var string $lang idioma del panel para esta petición
 */
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>"<?= ($theme ?? null) !== null ? ' data-theme="' . $e($theme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($t($title)) ?> · <?= $e($siteName) ?></title>
<link rel="stylesheet" href="<?= $e($url('/assets/css/admin.css')) ?>">
</head>
<?php $bodyClass = trim(($navCollapsed ? 'nav-collapsed' : '') . (($oneColumn ?? false) ? ' cols-one' : '')); ?>
<body<?= $bodyClass !== '' ? ' class="' . $e($bodyClass) . '"' : '' ?>>
<a class="skip" href="#contenido"><?= $e($t('Saltar al contenido')) ?></a>
<header class="adminbar">
  <form method="post" action="<?= $e($url('/admin/ui')) ?>" class="bar-form">
    <?= $csrfField ?><input type="hidden" name="back" value="<?= $e($here) ?>">
    <button class="bar-btn nav-toggle" type="submit" name="nav" value="<?= $navCollapsed ? 'open' : 'collapsed' ?>"
      aria-label="<?= $e($navCollapsed ? $t('Desplegar el menú del panel') : $t('Plegar el menú del panel')) ?>" aria-pressed="<?= $navCollapsed ? 'true' : 'false' ?>"><span aria-hidden="true">☰</span></button>
  </form>
  <a class="brand" href="<?= $e($url('/admin')) ?>">KALYX<span><?= \Kalyx\Core\Edition::isCommunity() ? 'Community' : 'CMS' ?></span></a>
  <a class="bar-link site-link" href="<?= $e($url('/')) ?>"><?= $e($siteName) ?> <span aria-hidden="true">↗</span></a>
  <span class="bar-space"></span>
  <form method="post" action="<?= $e($url('/admin/ui')) ?>" class="bar-form">
    <?= $csrfField ?><input type="hidden" name="back" value="<?= $e($here) ?>">
    <button class="bar-btn cols-toggle" type="submit" name="cols" value="<?= ($oneColumn ?? false) ? 'two' : 'one' ?>"
      aria-label="<?= $e(($oneColumn ?? false) ? $t('Ver el contenido en dos columnas') : $t('Ver el contenido en una columna')) ?>" aria-pressed="<?= ($oneColumn ?? false) ? 'false' : 'true' ?>"
      title="<?= $e(($oneColumn ?? false) ? $t('Ver el contenido en dos columnas') : $t('Ver el contenido en una columna')) ?>"><span aria-hidden="true"><?= ($oneColumn ?? false) ? '▥' : '▤' ?></span></button>
  </form>
  <form method="post" action="<?= $e($url('/admin/ui')) ?>" class="bar-form theme" role="group" aria-label="<?= $e($t('Tema del panel')) ?>">
    <?= $csrfField ?><input type="hidden" name="back" value="<?= $e($here) ?>">
    <?php foreach (['light' => $t('Claro'), 'dark' => $t('Oscuro'), 'system' => $t('Sistema')] as $value => $label): ?>
      <button type="submit" name="theme" value="<?= $e($value) ?>" aria-pressed="<?= ($theme ?? 'system') === $value ? 'true' : 'false' ?>"
        <?= $value === 'system' ? 'title="' . $e($t('Usa el tema claro u oscuro de tu sistema operativo')) . '"' : '' ?>><?= $e($label) ?></button>
    <?php endforeach; ?>
  </form>
  <a class="who" href="<?= $e($url('/admin/profile')) ?>" title="<?= $e($t('Mi perfil')) ?>"><strong><?= $e(UserRepository::displayName($user)) ?></strong><span class="role"><?= $e($user['role_name']) ?></span></a>
  <form method="post" action="<?= $e($url('/admin/logout')) ?>" class="bar-form">
    <?= $csrfField ?>
    <button class="bar-btn" type="submit"><?= $e($t('Salir')) ?></button>
  </form>
</header>
<div class="shell">
  <aside class="sidebar">
    <nav aria-label="<?= $e($t('Panel')) ?>">
      <ul>
        <?php foreach ($nav as $item): ?>
          <li>
            <?php if ($item['ready']): ?>
              <a href="<?= $e($url($item['path'])) ?>"<?= $item['active'] ? ' aria-current="page"' : '' ?> title="<?= $e($t($item['label'])) ?>">
                <span class="ico" aria-hidden="true"><?= $e($item['icon']) ?></span><span class="lbl"><?= $e($t($item['label'])) ?></span>
              </a>
            <?php else: ?>
              <span class="soon" title="<?= $e($t('Disponible próximamente')) ?>">
                <span class="ico" aria-hidden="true"><?= $e($item['icon']) ?></span><span class="lbl"><?= $e($t($item['label'])) ?></span><small><?= $e($t('pronto')) ?></small>
              </span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <div class="sidebar-foot"><?= $e($product ?? 'KALYX') ?> <?= $e($version) ?></div>
  </aside>

  <div class="main">
    <main class="content" id="contenido">
      <?php if ($crumbs !== []): ?>
        <nav class="crumbs" aria-label="<?= $e($t('Estás en')) ?>"><ol>
          <?php foreach ($crumbs as $crumb): ?>
            <li><?php if ($crumb['path'] !== null): ?><a href="<?= $e($url($crumb['path'])) ?>"><?= $e($crumb['label']) ?></a><?php else: ?><span aria-current="page"><?= $e($crumb['label']) ?></span><?php endif; ?></li>
          <?php endforeach; ?>
        </ol></nav>
      <?php endif; ?>
      <div class="pagehead"><h1><?= $e($t($title)) ?></h1></div>
      <?php foreach ($flash as [$level, $message]): ?>
        <div class="alert alert-<?= $e($level) ?>" role="<?= $level === 'fail' ? 'alert' : 'status' ?>"><?= $e($message) ?></div>
      <?php endforeach; ?>
      <?= $content ?>
    </main>
  </div>
</div>
<script src="<?= $e($url('/assets/js/panels.js')) ?>" nonce="<?= $e($nonce) ?>" defer></script>
<script nonce="<?= $e($nonce) ?>">
document.querySelectorAll('form[data-confirm], form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function (ev) {
    var msg = f.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) { ev.preventDefault(); return; }
    var b = f.querySelector('button[type=submit]');
    if (b && f.hasAttribute('data-busy')) { b.disabled = true; b.classList.add('is-busy'); b.textContent = f.getAttribute('data-busy'); }
  });
});
</script>
</body>
</html>
