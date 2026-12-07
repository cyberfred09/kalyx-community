<?php
defined('KALYX_ENTRY') || exit;

use Kalyx\Domain\User\PasswordPolicy;

/**
 * @var callable $e
 * @var callable $url
 * @var string $csrfField
 * @var array<string, mixed>|null $target null al crear
 * @var array{email: string, first_name: string, last_name: string, role_id: int} $values
 * @var list<string> $errors
 * @var list<array<string, mixed>> $roles
 * @var bool $isSelf
 * @var bool $locked el usuario tiene acceso total y el actor no
 * @var bool $canAudit
 * @var bool $mfaEnabled la cuenta tiene verificación en dos pasos (ADR-0049)
 */
$creating = $target === null;
$action = $creating ? '/admin/users' : '/admin/users/' . $target['id'];
$disabled = $locked ? ' disabled' : '';
?>
<p><a href="<?= $e($url('/admin/users')) ?>"><?= $e(t('← Volver a usuarios')) ?></a></p>

<?php if ($errors !== []): ?>
  <div class="alert alert-fail" role="alert">
    <?php foreach ($errors as $error): ?><div><?= $e($error) ?></div><?php endforeach; ?>
  </div>
<?php endif; ?>
<?php if ($locked): ?>
  <div class="alert alert-info" role="status"><?= $e(t('Este usuario tiene acceso total: solo otro usuario con acceso total puede modificarlo.')) ?></div>
<?php endif; ?>

<div class="cols">
  <section class="panel">
    <h2><?= $e($creating ? t('Datos del usuario') : t('Perfil y acceso')) ?></h2>
    <form method="post" action="<?= $e($url($action)) ?>" data-busy="<?= $e(t('Guardando…')) ?>" autocomplete="off">
      <?= $csrfField ?>
      <div class="form-grid">
        <div class="field">
          <label for="first_name"><?= $e(t('Nombre')) ?></label>
          <input id="first_name" name="first_name" required maxlength="100" value="<?= $e($values['first_name']) ?>"<?= $disabled ?>>
        </div>
        <div class="field">
          <label for="last_name"><?= $e(t('Apellidos')) ?> <span class="muted"><?= $e(t('(opcional)')) ?></span></label>
          <input id="last_name" name="last_name" maxlength="100" value="<?= $e($values['last_name']) ?>"<?= $disabled ?>>
        </div>
      </div>
      <div class="field">
        <label for="email"><?= $e(t('Email')) ?></label>
        <input id="email" name="email" type="email" required maxlength="255" autocomplete="off" value="<?= $e($values['email']) ?>"<?= $disabled ?>>
      </div>
      <div class="field">
        <label for="role_id"><?= $e(t('Rol')) ?></label>
        <?php if ($isSelf || $locked): ?>
          <input type="hidden" name="role_id" value="<?= $e($values['role_id']) ?>">
          <input id="role_id" value="<?= $e($target['role_name']) ?>" disabled>
          <?php if ($isSelf): ?><p class="hint"><?= $e(t('No puedes cambiar tu propio rol.')) ?></p><?php endif; ?>
        <?php else: ?>
          <select id="role_id" name="role_id" required>
            <option value=""><?= $e(t('Selecciona un rol…')) ?></option>
            <?php foreach ($roles as $role): ?>
              <option value="<?= $e($role['id']) ?>"<?= $values['role_id'] === (int) $role['id'] ? ' selected' : '' ?>>
                <?= $e($role['name']) ?><?= $role['description'] ? ' — ' . $e(t($role['description'])) : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>

      <fieldset class="fieldset"<?= $disabled ?>>
        <legend><?= $e($creating ? t('Contraseña inicial') : t('Cambiar contraseña')) ?></legend>
        <?php if (!$creating): ?>
          <p class="hint"><?= $e(t('Déjalo en blanco para mantener la actual. Si la cambias, se cerrarán las sesiones abiertas de este usuario.')) ?></p>
        <?php endif; ?>
        <div class="form-grid">
          <div class="field">
            <label for="password"><?= $e(t('Contraseña')) ?></label>
            <input id="password" name="password" type="password" minlength="<?= PasswordPolicy::MIN_LENGTH ?>" autocomplete="new-password"<?= $creating ? ' required' : '' ?>>
          </div>
          <div class="field">
            <label for="password_confirm"><?= $e(t('Repite la contraseña')) ?></label>
            <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password"<?= $creating ? ' required' : '' ?>>
          </div>
        </div>
        <p class="hint"><?= $e(t('Mínimo {n} caracteres. Mejor una frase larga que una palabra con símbolos.', ['n' => PasswordPolicy::MIN_LENGTH])) ?></p>
      </fieldset>

      <?php if (!$locked): ?>
        <button class="btn" type="submit"><?= $e($creating ? t('Crear usuario') : t('Guardar cambios')) ?></button>
      <?php endif; ?>
    </form>
  </section>

  <?php if (!$creating): ?>
    <section class="panel">
      <h2><?= $e(t('Estado')) ?></h2>
      <dl class="kv">
        <dt><?= $e(t('Estado')) ?></dt><dd><span class="pill <?= $target['is_active'] ? 'pill-ok' : 'pill-fail' ?>"><?= $e($target['is_active'] ? t('activo') : t('inactivo')) ?></span></dd>
        <dt><?= $e(t('Alta')) ?></dt><dd><?= $e(tdate((string) $target['created_at'])) ?></dd>
        <dt><?= $e(t('Última modificación')) ?></dt><dd><?= $e(tdate((string) $target['updated_at'])) ?></dd>
        <dt>ID</dt><dd><?= $e($target['id']) ?></dd>
        <dt><?= $e(t('Verificación en dos pasos')) ?></dt><dd><?= $mfaEnabled ? '<span class="pill pill-ok">' . $e(t('activa')) . '</span>' : '<span class="muted">' . $e(t('no activa')) . '</span>' ?></dd>
      </dl>
      <?php if ($mfaEnabled && !$isSelf && !$locked): ?>
        <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/2fa/reset')) ?>" class="stack"
              data-confirm="<?= $e(t('¿Desactivar la verificación en dos pasos de esta cuenta? Hazlo solo si la persona ha perdido el móvil y lo has comprobado con ella.')) ?>">
          <?= $csrfField ?>
          <button class="btn btn-ghost" type="submit"><?= $e(t('Desactivar su verificación en dos pasos')) ?></button>
        </form>
      <?php endif; ?>
      <?php if ($isSelf): ?>
        <p class="hint"><?= $e(t('No puedes desactivar tu propia cuenta.')) ?></p>
      <?php elseif (!$locked): ?>
        <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/status')) ?>" class="stack"
              data-confirm="<?= $e($target['is_active'] ? t('¿Desactivar este usuario? Su sesión se cerrará inmediatamente.') : '') ?>">
          <?= $csrfField ?>
          <input type="hidden" name="active" value="<?= $target['is_active'] ? '0' : '1' ?>">
          <button class="btn <?= $target['is_active'] ? 'btn-danger' : '' ?>" type="submit"><?= $e($target['is_active'] ? t('Desactivar usuario') : t('Activar usuario')) ?></button>
        </form>
      <?php endif; ?>
      <?php if ($canAudit): ?>
      <p class="stack"><a href="<?= $e($url('/admin/audit') . '?' . http_build_query(['entity_type' => 'user', 'entity_id' => (string) $target['id']])) ?>"><?= $e(t('Ver su historial en la auditoría →')) ?></a></p>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
