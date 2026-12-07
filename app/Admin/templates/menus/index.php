<?php
defined('KALYX_ENTRY') || exit;
/**
 * Menús: listado (con dónde se usa cada uno), crear y borrar (L4a).
 *
 * @var callable $e
 * @var string|null $autoTranslate proveedor de la traducción asistida (null: módulo inactivo)
 * @var callable $url
 * @var string $csrfField
 * @var list<array<string, mixed>> $menus
 * @var int $max
 * @var array<string, string> $langs pages.locale => nombre del idioma (vacío con un solo idioma)
 * @var list<array<string, mixed>> $originals menús del idioma principal que no son versión de otro
 */
?>
<p class="muted"><?= $e(t('Los menús se colocan en la cabecera, el pie o cualquier página con el widget «Menú» del editor visual. Pueden enlazar páginas (si cambia su dirección, el menú se actualiza solo), direcciones externas o agrupar submenús con un encabezado.')) ?></p>
<?php if ($langs !== []): ?><p class="muted small"><?= $e(t('Con varios idiomas, basta con elegir el menú original en la cabecera: en las páginas de otro idioma se muestra solo su versión en ese idioma, si la tiene («Crear versión»).')) ?></p><?php endif; ?>

<section class="panel">
  <?php if ($menus === []): ?>
    <p class="muted"><?= $e(t('Todavía no hay menús.')) ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead><tr><th><?= $e(t('Menú')) ?></th><?php if ($langs !== []): ?><th><?= $e(t('Idioma')) ?></th><?php endif; ?><th><?= $e(t('Elementos')) ?></th><th><?= $e(t('Se usa en')) ?></th><th><span class="sr-only"><?= $e(t('Acciones')) ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($menus as $m): ?>
            <tr>
              <td><a href="<?= $e($url('/admin/menus/' . $m['id'] . '/edit')) ?>"><?= $e($m['name']) ?></a></td>
              <?php if ($langs !== []): ?><td><?= $e($langs[$m['locale']] ?? $m['locale']) ?>
                <?php if ($m['original_name'] !== null): ?><br><span class="muted small"><?= $e(t('Versión de «{nombre}»', ['nombre' => $m['original_name']])) ?></span>
                <?php elseif ($m['locale'] !== '' && $originals !== []): ?><br><span class="muted small"><?= $e(t('Sin enlazar a un original')) ?></span><?php endif; ?>
              </td><?php endif; ?>
              <td><?= $e($m['count']) ?></td>
              <td>
                <?php if ($m['usage'] === []): ?>
                  <span class="muted"><?= $e(t('sin usar')) ?></span>
                <?php else: ?>
                  <?= $e(implode(', ', array_map(static fn (array $u): string => ($u['type'] === 'part' ? t('Parte: {nombre}', ['nombre' => $u['title']]) : t('Página: {nombre}', ['nombre' => $u['title']])), $m['usage']))) ?>
                <?php endif; ?>
              </td>
              <td class="actions-cell">
                <a class="btn btn-sm btn-ghost" href="<?= $e($url('/admin/menus/' . $m['id'] . '/edit')) ?>"><?= $e(t('Editar')) ?></a>
                <?php $missing = array_diff_key($langs, $m['group_locales'] + [$m['locale'] => true]); ?>
                <?php if ($missing !== [] && count($menus) < $max): ?>
                  <form method="post" action="<?= $e($url('/admin/menus/' . $m['id'] . '/copy')) ?>" class="inline">
                    <?= $csrfField ?>
                    <select name="locale" aria-label="<?= $e(t('Idioma de la nueva versión')) ?>">
                      <?php foreach ($missing as $loc => $name): ?><option value="<?= $e((string) $loc) ?>"><?= $e($name) ?></option><?php endforeach; ?>
                    </select>
                    <?php if (($autoTranslate ?? null) !== null): ?><label class="check small" title="<?= $e(t('Los textos se envían a {proveedor}', ['proveedor' => $autoTranslate])) ?>"><input type="checkbox" name="auto" value="1"> <?= $e(t('y traducir')) ?></label><?php endif; ?>
                    <button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Crear versión')) ?></button>
                  </form>
                <?php endif; ?>
                <?php if ($langs !== [] && $m['locale'] !== '' && $originals !== []): ?>
                  <form method="post" action="<?= $e($url('/admin/menus/' . $m['id'] . '/link')) ?>" class="inline">
                    <?= $csrfField ?>
                    <select name="original" aria-label="<?= $e(t('Es la versión de')) ?>">
                      <option value="0"><?= $e(t('— No es versión de otro menú —')) ?></option>
                      <?php foreach ($originals as $o): ?><option value="<?= (int) $o['id'] ?>"<?= $m['translation_of'] === $o['id'] ? ' selected' : '' ?>><?= $e(t('Versión de «{nombre}»', ['nombre' => $o['name']])) ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Enlazar')) ?></button>
                  </form>
                <?php endif; ?>
                <?php if ($m['usage'] === []): ?>
                  <form method="post" action="<?= $e($url('/admin/menus/' . $m['id'] . '/delete')) ?>" class="inline" data-confirm="<?= $e(t('¿Borrar el menú «{nombre}»? No se puede deshacer.', ['nombre' => $m['name']])) ?>">
                    <?= $csrfField ?><button class="btn btn-sm btn-ghost" type="submit"><?= $e(t('Borrar')) ?></button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php if (count($menus) < $max): ?>
  <section class="panel narrow">
    <h2><?= $e(t('Nuevo menú')) ?></h2>
    <form method="post" action="<?= $e($url('/admin/menus')) ?>" class="row-form">
      <?= $csrfField ?>
      <div class="field"><label for="m-name"><?= $e(t('Nombre')) ?></label><input id="m-name" name="name" required maxlength="100" placeholder="<?= $e(t('Principal, Pie, Legal…')) ?>"></div>
      <button class="btn" type="submit"><?= $e(t('Crear menú')) ?></button>
    </form>
  </section>
<?php else: ?>
  <p class="muted"><?= $e(t('Has llegado al máximo de {n} menús.', ['n' => $max])) ?></p>
<?php endif; ?>
