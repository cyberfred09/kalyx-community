<?php
defined('KALYX_ENTRY') || exit;
/**
 * Marco del lienzo. Se carga en <iframe sandbox="allow-same-origin"> SIN scripts (ADR-0018):
 * el editor le inyecta el HTML en #k-editor-root y el CSS en el <style> con nonce.
 *
 * @var callable $e
 * @var callable $url
 * @var string $nonce
 */
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e(t('Lienzo')) ?></title>
<link rel="stylesheet" href="<?= $e($url('/assets/css/site.css')) ?>">
<link rel="stylesheet" href="<?= $e($url('/assets/css/editor-frame.css')) ?>">
<?php if (($themeCss ?? '') !== ''): ?><style nonce="<?= $e($nonce) ?>" id="k-theme"><?= $themeCss ?></style>
<?php endif; ?>
<style nonce="<?= $e($nonce) ?>" id="k-editor-css"></style>
</head>
<body>
<div id="k-editor-root"></div>
</body>
</html>
