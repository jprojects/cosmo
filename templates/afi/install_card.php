<?php
/** @var \Cosmo\Core\View $this */
/** @var array $inst */
/** @var array{client: ?array, accounts: list<array>, error: ?string} $afi */
$c = $afi['client'];
?>
<section class="cs-card">
  <div class="cs-card-head"><h2><?= $this->icon('key-round') ?> AFI Login</h2>
    <?php if ($c): ?><span class="cs-badge <?= $c['active'] ? 'cs-badge-success' : 'cs-badge-danger' ?>"><?= $c['active'] ? 'activado' : 'desactivado' ?></span><?php endif ?></div>
  <div class="cs-card-body">
    <?php if ($afi['error']): ?>
      <p class="cs-c-warning cs-small"><?= $this->e($afi['error']) ?></p>
    <?php elseif (!$c): ?>
      <p class="cs-muted cs-small" style="margin-top:0">Sin «Entrar con AFI»: solo el login propio de la aplicación.</p>
      <?php if ($this->can('manage')): ?>
        <a class="cs-btn cs-btn-sm cs-btn-primary" href="<?= $this->url('afi-client-edit', ['install' => $inst['id']]) ?>"><?= $this->icon('plus') ?> Activar AFI Login</a>
      <?php endif ?>
    <?php else: ?>
      <dl class="cs-kv">
        <dt>client_id</dt><dd class="cs-mono cs-small"><?= $this->e($c['client_id']) ?></dd>
        <dt>Vuelta</dt><dd class="cs-mono cs-small"><?= $this->e($c['redirect_uris'][0] ?? '') ?></dd>
        <dt>Pueden entrar</dt><dd>
          <?php if (!$afi['accounts']): ?><span class="cs-muted">nadie</span>
          <?php else: foreach ($afi['accounts'] as $i => $a): ?><?= $i ? ', ' : '' ?><a href="<?= $this->url('afi-account', ['sub' => $a['sub']]) ?>"><?= $this->e($a['name']) ?></a> <span class="cs-muted cs-small">(<?= $this->e($a['role']) ?>)</span><?php endforeach; endif ?>
        </dd>
      </dl>
      <?php if ($this->can('manage')): ?>
        <div class="cs-actions" style="margin-top:10px"><?= $this->partial('afi/client_actions', ['c' => $c, 'back' => 'install', 'install' => $inst['id']]) ?></div>
      <?php endif ?>
    <?php endif ?>
  </div>
</section>
