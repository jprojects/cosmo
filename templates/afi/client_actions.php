<?php
/** @var \Cosmo\Core\View $this */
/** @var array $c cliente de la API */
/** @var string $back afi | install */
/** @var ?string $install id de la instalación (si $back = install) */
$hidden = $this->csrfField() . '<input type="hidden" name="client_id" value="' . $this->e($c['client_id']) . '"><input type="hidden" name="back" value="' . $this->e($back) . '">'
    . (!empty($install) ? '<input type="hidden" name="install" value="' . $this->e($install) . '">' : '');
?>
<form method="post" action="<?= $this->url('afi-client-action') ?>" style="display:inline" data-confirm="¿Generar un secreto nuevo para «<?= $this->e($c['name']) ?>»? El actual deja de valer: hasta que pongas el nuevo en la aplicación, «Entrar con AFI» fallará allí.">
  <?= $hidden ?><input type="hidden" name="action" value="rotate">
  <button class="cs-btn cs-btn-sm" type="submit"><?= $this->icon('refresh-cw') ?> Secreto nuevo</button>
</form>
<form method="post" action="<?= $this->url('afi-client-action') ?>" style="display:inline"<?= $c['active'] ? ' data-confirm="¿Desactivar «' . $this->e($c['name']) . '» en AFI Login? «Entrar con AFI» dejará de funcionar allí (el login propio de la aplicación sigue)."' : '' ?>>
  <?= $hidden ?><input type="hidden" name="action" value="<?= $c['active'] ? 'disable' : 'enable' ?>">
  <button class="cs-btn cs-btn-sm" type="submit"><?= $this->icon($c['active'] ? 'power' : 'play') ?> <?= $c['active'] ? 'Desactivar' : 'Activar' ?></button>
</form>
<form method="post" action="<?= $this->url('afi-client-action') ?>" style="display:inline" data-confirm="¿Quitar «<?= $this->e($c['name']) ?>» de AFI Login? Se borran también los accesos de las cuentas a esta instalación.">
  <?= $hidden ?><input type="hidden" name="action" value="delete">
  <button class="cs-btn cs-btn-sm cs-btn-danger" type="submit" aria-label="Quitar"><?= $this->icon('trash-2') ?></button>
</form>
