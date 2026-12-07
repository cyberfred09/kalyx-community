<?php
defined('KALYX_ENTRY') || exit;
/**
 * Editor de un menú (L4a). La interfaz la monta menu-editor.js a partir de la configuración
 * (JSON no ejecutable); sin JavaScript se explica que hace falta.
 *
 * @var callable $e
 * @var callable $url
 * @var string $nonce
 * @var array<string, mixed> $menu
 * @var array<string, mixed> $config
 * @var list<array{type: string, id: int, title: string}> $usage
 */
use Kalyx\Core\Security\Escaper;
?>
<p><a href="<?= $e($url('/admin/menus')) ?>"><?= $e(t('← Menús')) ?></a>
  <?php if ($usage !== []): ?>
    · <span class="muted"><?= $e(t('Se usa en: {lista}', ['lista' => implode(', ', array_map(static fn (array $u): string => ($u['type'] === 'part' ? t('parte {nombre}', ['nombre' => $u['title']]) : t('página {nombre}', ['nombre' => $u['title']])), $usage))])) ?></span>
  <?php endif; ?>
</p>
<div id="me-root" class="me">
  <noscript><div class="alert alert-fail"><?= $e(t('El editor de menús necesita JavaScript.')) ?></div></noscript>
</div>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/menu-editor.js'])) ?></script>
<script type="application/json" id="me-config"><?= Escaper::js($config) ?></script>
<script type="module" src="<?= $e($url('/assets/js/menu-editor.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
