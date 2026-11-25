<?php
/** @var \Cosmo\Core\View $this */
/** @var array $a cuenta de la API */
if (!$a['active']): ?><span class="cs-badge cs-badge-danger">desactivada</span>
<?php elseif ($a['locked']): ?><span class="cs-badge cs-badge-danger"><?= $this->icon('lock', 'cs-icon-sm') ?> bloqueada</span>
<?php elseif ($a['must_change_password']): ?><span class="cs-badge cs-badge-warning" title="Todavía no ha entrado con la contraseña provisional">sin estrenar</span>
<?php else: ?><span class="cs-badge cs-badge-success">activa</span>
<?php endif;
