<?php
defined('KALYX_ENTRY') || exit;
/**
 * Documento HTML público. Todo el CSS de la página va en un único <style nonce>
 * (la CSP no admite style="" ni estilos sin nonce).
 *
 * @var callable $e
 * @var callable $url
 * @var string $lang
 * @var string $title
 * @var string $description
 * @var bool $noindex
 * @var string|null $canonical
 * @var string|null $jsonLd JSON-LD Organization ya escapado para <script> (ADR-0048)
 * @var list<string> $jsonLdExtra JSON-LD de la propia página (Product…), ya escapado para <script>
 * @var list<array{hreflang: string, href: string}> $alternates traducciones publicadas (hreflang)
 * @var array<string, string>|null $og Open Graph (V5-c), propiedad => valor
 * @var list<array{0: string, 1: string}> $feeds canales RSS (V5-c): título y URL
 * @var bool $preview
 * @var string $accountBar franja «Regístrate / Inicia sesión» o «Nombre · Salir» ('' sin área de cliente)
 * @var string $accountScript su script
 * @var array{current: string, options: array<string, string>, keep: array<string, string>}|null $simulation «Ver como…» (C12)
 * @var string $nonce
 * @var string|null $scheme 'light' o 'dark' si el visitante lo fijó (V4-b2)
 * @var \Kalyx\Domain\Layout\RenderedPage $rendered
 * @var array{text: string, policy: string}|null $consent aviso de privacidad (ADR-0033)
 */
?>
<!DOCTYPE html>
<html lang="<?= $e($lang) ?>"<?= ($scheme ?? null) !== null ? ' data-scheme="' . $e($scheme) . '"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title) ?></title>
<?php if ($description !== ''): ?><meta name="description" content="<?= $e($description) ?>">
<?php endif; ?>
<?php if ($noindex): ?><meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<?php if ($canonical !== null): ?><link rel="canonical" href="<?= $e($canonical) ?>">
<?php endif; ?>
<?php foreach ($alternates as $alt): ?><link rel="alternate" hreflang="<?= $e($alt['hreflang']) ?>" href="<?= $e($alt['href']) ?>">
<?php endforeach; ?>
<?php foreach ($feeds ?? [] as [$feedTitle, $feedUrl]): ?><link rel="alternate" type="application/rss+xml" title="<?= $e($feedTitle) ?>" href="<?= $e($feedUrl) ?>">
<?php endforeach; ?>
<?php foreach ($og ?? [] as $prop => $value): ?><meta <?= str_starts_with($prop, 'twitter:') ? 'name' : 'property' ?>="<?= $e($prop) ?>" content="<?= $e($value) ?>">
<?php endforeach; ?>
<?php if (($jsonLd ?? null) !== null): ?><script type="application/ld+json" nonce="<?= $e($nonce) ?>"><?= $jsonLd ?></script>
<?php endif; ?>
<?php foreach ($jsonLdExtra ?? [] as $ld): ?><script type="application/ld+json" nonce="<?= $e($nonce) ?>"><?= $ld ?></script>
<?php endforeach; ?>
<link rel="stylesheet" href="<?= $e($url('/assets/css/site.css')) ?>">
<?php foreach ($rendered->assets['css'] as $file): ?><link rel="stylesheet" href="<?= $e($url('/' . ltrim($file, '/'))) ?>">
<?php endforeach; ?>
<?php if (($themeCss ?? '') !== ''): ?><style nonce="<?= $e($nonce) ?>" id="k-theme"><?= $themeCss ?></style>
<?php endif; ?>
<?php if ($rendered->css !== ''): ?><style nonce="<?= $e($nonce) ?>"><?= $rendered->css ?></style>
<?php endif; ?>
<?php if (in_array(\Kalyx\Domain\Layout\PageRenderer::MOTION_JS, $rendered->assets['js'] ?? [], true)): ?>
<?php /* Animaciones al aparecer (V4-c1): se activan antes de pintar (sin parpadeo) y solo si el visitante no pide menos movimiento; si motion.js no llega, se desactivan a los 3 s. */ ?>
<script nonce="<?= $e($nonce) ?>">(function(d){if(!matchMedia('(prefers-reduced-motion: reduce)').matches){d.classList.add('k-motion-on');setTimeout(function(){if(!window.kMotion)d.classList.remove('k-motion-on')},3000)}})(document.documentElement)</script>
<?php endif; ?>
</head>
<body>
<a class="k-skip" href="#contenido"><?= $e(t('Saltar al contenido')) ?></a>
<?php if ($preview): ?><div class="k-preview-bar" role="status"><?= $e(t('Vista previa · Borrador sin publicar')) ?>
<?php if (($simulation ?? null) !== null): ?>
  <form class="k-preview-as" method="get">
    <?php foreach ($simulation['keep'] as $k => $v): ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?>
    <label for="k-preview-as"><?= $e(t('Ver como')) ?></label>
    <select id="k-preview-as" name="as">
      <?php foreach ($simulation['options'] as $value => $label): ?><option value="<?= $e($value) ?>"<?= $value === $simulation['current'] ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
    </select>
    <button type="submit"><?= $e(t('Ver')) ?></button>
  </form>
<?php endif; ?>
</div>
<?php endif; ?>
<?php if (($accountBar ?? '') !== ''): ?><div class="k-accountbar"><?= $accountBar ?></div>
<?php endif; ?>
<?= $rendered->html ?>
<?php
// Traducciones de los scripts de la página (T-c): solo si el sitio no está en español y algún script las usa.
$siteScripts = array_merge($consent !== null ? ['public/assets/js/site/consent.js'] : [], array_map(static fn (string $f): string => 'public/' . ltrim($f, '/'), $rendered->assets['js']));
$scriptI18n = \Kalyx\Core\I18n\Translator::current()->scriptCatalog(array_values(array_filter($siteScripts, static fn (string $f): bool => (bool) preg_match('~^public/assets/js/site/[a-z]+\.js$~', $f))));
?>
<?php if ($scriptI18n['messages'] !== []): ?><script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js($scriptI18n) ?></script>
<script src="<?= $e($url('/assets/js/site/i18n.js')) ?>" defer nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>
<?php if ($consent !== null): ?>
<div class="k-consent" data-k-consent role="region" aria-label="<?= $e(t('Aviso de privacidad')) ?>" hidden>
  <p class="k-consent-text"><?= $e($consent['text']) ?></p>
  <p class="k-consent-actions">
    <button type="button" class="k-button k-button-primary" data-choice="accepted"><?= $e(t('Aceptar')) ?></button>
    <button type="button" class="k-button k-button-secondary" data-choice="rejected"><?= $e(t('Rechazar')) ?></button>
    <a href="<?= $e($url($consent['policy'])) ?>"><?= $e(t('Leer la política de privacidad')) ?></a>
  </p>
</div>
<script src="<?= $e($url('/assets/js/site/consent.js')) ?>" defer nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>
<?php if (($accountBar ?? '') !== '' && !in_array($accountScript, $rendered->assets['js'], true)): ?><script src="<?= $e($url('/' . $accountScript)) ?>" defer nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>
<?php foreach ($rendered->assets['js'] as $file): ?><script src="<?= $e($url('/' . ltrim($file, '/'))) ?>" defer nonce="<?= $e($nonce) ?>"></script>
<?php endforeach; ?>
</body>
</html>
