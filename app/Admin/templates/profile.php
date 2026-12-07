<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\User\UserRepository;

/**
 * Mi perfil: datos de la cuenta e idioma del panel (ADR-0042).
 *
 * @var callable $e
 * @var callable $url
 * @var callable $t
 * @var string $csrfField
 * @var array<string, mixed> $user
 * @var array<string, string> $locales código => nombre
 * @var string $current idioma elegido ('' = el del sitio)
 * @var string $siteLocale
 * @var bool $mfaEnabled verificación en dos pasos activa (ADR-0049)
 * @var array{secret: string, uri: string}|null $mfaPending activación empezada y sin confirmar
 * @var int $mfaRemaining códigos de recuperación sin usar
 * @var bool $mfaRequired su rol la exige
 * @var list<string> $mfaCodes códigos recién creados (se muestran una sola vez)
 * @var array{tokens: list<array<string, mixed>>, scopes: array<string, string>, days: list<int>, newToken: string|null}|null $api tokens personales (v4; null en Community)
 * @var string $nonce
 */
?>
<section class="panel narrow">
  <h2><?= $e($t('Cuenta')) ?></h2>
  <dl class="kv kv-left">
    <dt><?= $e($t('Nombre')) ?></dt><dd><?= $e(UserRepository::displayName($user)) ?></dd>
    <dt><?= $e($t('Email')) ?></dt><dd><?= $e($user['email']) ?></dd>
    <dt><?= $e($t('Rol')) ?></dt><dd><?= $e($user['role_name']) ?></dd>
  </dl>
</section>

<section class="panel narrow">
  <h2><?= $e($t('Idioma del panel')) ?></h2>
  <form method="post" action="<?= $e($url('/admin/profile/locale')) ?>">
    <?= $csrfField ?>
    <div class="field">
      <label for="p-locale"><?= $e($t('Idioma')) ?></label>
      <select id="p-locale" name="locale">
        <option value=""<?= $current === '' ? ' selected' : '' ?>><?= $e($t('El del sitio ({idioma})', ['idioma' => $locales[$siteLocale] ?? $siteLocale])) ?></option>
        <?php foreach ($locales as $code => $name): ?>
          <option value="<?= $e($code) ?>" lang="<?= $e($code) ?>"<?= $current === $code ? ' selected' : '' ?>><?= $e($name) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="hint"><?= $e($t('Solo cambia el idioma en el que tú ves el panel. El sitio público usa el idioma elegido en Ajustes.')) ?></p>
    </div>
    <button class="btn" type="submit"><?= $e($t('Guardar')) ?></button>
  </form>
</section>

<section class="panel narrow" id="seguridad">
  <h2><?= $e($t('Verificación en dos pasos')) ?></h2>
  <?php if ($mfaRequired && !$mfaEnabled): ?>
    <div class="alert alert-warn" role="alert"><?= $e($t('Tu rol exige la verificación en dos pasos. Actívala para poder usar el resto del panel.')) ?></div>
  <?php endif; ?>

  <?php if ($mfaCodes !== []): ?>
    <div class="alert alert-warn" role="status"><?= $e($t('Guarda estos códigos de recuperación en un lugar seguro: cada uno sirve una vez para entrar sin el móvil. No se volverán a mostrar.')) ?></div>
    <ol class="mfa-codes" id="mfa-codes"><?php foreach ($mfaCodes as $code): ?><li><code><?= $e($code) ?></code></li><?php endforeach; ?></ol>
    <p class="actions">
      <button type="button" class="btn btn-ghost" id="mfa-download" data-name="<?= $e($t('codigos-recuperacion')) ?>.txt"><?= $e($t('Descargar')) ?></button>
      <button type="button" class="btn btn-ghost" id="mfa-copy"><?= $e($t('Copiar')) ?></button>
    </p>
  <?php endif; ?>

  <?php if ($mfaEnabled): ?>
    <p><strong class="pill pill-ok"><?= $e($t('Activa')) ?></strong> <?= $e($t('Al entrar se te pedirá un código de tu app de autenticación.')) ?></p>
    <p class="muted small"><?= $e($t('Códigos de recuperación sin usar: {n}', ['n' => $mfaRemaining])) ?></p>
    <details class="mfa-manage">
      <summary><?= $e($t('Generar códigos de recuperación nuevos')) ?></summary>
      <form method="post" action="<?= $e($url('/admin/profile/2fa/codes')) ?>">
        <?= $csrfField ?>
        <div class="field"><label for="mc-pass"><?= $e($t('Contraseña')) ?></label><input id="mc-pass" name="password" type="password" required autocomplete="current-password"></div>
        <div class="field"><label for="mc-code"><?= $e($t('Código de la app')) ?></label><input id="mc-code" name="code" required maxlength="16" autocomplete="one-time-code"></div>
        <button class="btn" type="submit"><?= $e($t('Generar códigos nuevos')) ?></button>
      </form>
    </details>
    <?php if (!$mfaRequired): ?>
      <details class="mfa-manage">
        <summary><?= $e($t('Desactivar la verificación en dos pasos')) ?></summary>
        <form method="post" action="<?= $e($url('/admin/profile/2fa/disable')) ?>">
          <?= $csrfField ?>
          <div class="field"><label for="md-pass"><?= $e($t('Contraseña')) ?></label><input id="md-pass" name="password" type="password" required autocomplete="current-password"></div>
          <div class="field"><label for="md-code"><?= $e($t('Código de la app o de recuperación')) ?></label><input id="md-code" name="code" required maxlength="16" autocomplete="one-time-code"></div>
          <button class="btn btn-danger" type="submit"><?= $e($t('Desactivar')) ?></button>
        </form>
      </details>
    <?php endif; ?>

  <?php elseif ($mfaPending !== null): ?>
    <ol class="mfa-steps">
      <li><?= $e($t('Abre tu app de autenticación (Google Authenticator, Microsoft Authenticator, Aegis, 1Password, Bitwarden…) y escanea este código:')) ?>
        <div class="mfa-qr" id="mfa-qr" data-uri="<?= $e($mfaPending['uri']) ?>" role="img" aria-label="<?= $e($t('Código QR para la app de autenticación')) ?>"></div>
        <details>
          <summary><?= $e($t('¿No puedes escanearlo? Escribe la clave a mano')) ?></summary>
          <p><code class="mfa-secret"><?= $e(trim(chunk_split($mfaPending['secret'], 4, ' '))) ?></code></p>
          <p class="muted small"><?= $e($t('Tipo: basada en el tiempo · 6 cifras · cada 30 segundos.')) ?></p>
        </details>
      </li>
      <li><?= $e($t('Escribe el código de 6 cifras que muestra la app:')) ?>
        <form method="post" action="<?= $e($url('/admin/profile/2fa/confirm')) ?>" class="mfa-confirm">
          <?= $csrfField ?>
          <div class="field"><label for="mf-code"><?= $e($t('Código')) ?></label><input id="mf-code" name="code" required inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code"></div>
          <button class="btn" type="submit"><?= $e($t('Activar')) ?></button>
        </form>
      </li>
    </ol>
    <script src="<?= $e($url('/assets/vendor/qrcode-generator/qrcode.js')) ?>" nonce="<?= $e($nonce) ?>"></script>

  <?php else: ?>
    <p><?= $e($t('Además de la contraseña, al entrar se te pedirá un código que cambia cada 30 segundos en una app del móvil. Así, aunque alguien averigüe tu contraseña, no podrá entrar.')) ?></p>
    <form method="post" action="<?= $e($url('/admin/profile/2fa/begin')) ?>">
      <?= $csrfField ?>
      <button class="btn" type="submit"><?= $e($t('Activar la verificación en dos pasos')) ?></button>
    </form>
  <?php endif; ?>
</section>
<?php if ($mfaPending !== null || $mfaCodes !== []): ?>
<script type="application/json" id="k-i18n"><?= \Kalyx\Core\Security\Escaper::js(\Kalyx\Core\I18n\Translator::current()->scriptCatalog(['public/assets/js/profile-2fa.js'])) ?></script>
<script type="module" src="<?= $e($url('/assets/js/profile-2fa.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>

<?php if ($api !== null): ?>
<section class="panel" id="api">
  <h2><?= $e($t('Tokens de la API')) ?></h2>
  <p class="muted small"><?= $e($t('Para que otro programa use la API REST del sitio en tu nombre, con los permisos que elijas.')) ?></p>
  <?php ['tokens' => $tokens, 'scopes' => $scopes, 'days' => $days, 'newToken' => $newToken] = $api;
    $createPath = '/admin/profile/tokens'; $revokeBase = '/admin/profile/tokens'; $showOwner = false;
    require __DIR__ . '/api/_tokens.php'; ?>
</section>
<?php if ($api['newToken'] !== null): ?>
<script type="module" src="<?= $e($url('/assets/js/api-token.js')) ?>" nonce="<?= $e($nonce) ?>"></script>
<?php endif; ?>
<?php endif; ?>
