<?php
/** @var \Cosmo\Core\View $this */
/** @var array $account */
/** @var string $label */
/** @var string $secret */
/** @var string $help */
/** @var string $loginUrl */
?>
<div class="cs-card">
  <div class="cs-card-body">
    <div class="cs-flash cs-flash-warning" style="margin-bottom:14px"><?= $this->icon('triangle-alert') ?> Cópiala ahora: no se vuelve a enseñar.</div>
    <dl class="cs-kv">
      <dt>Cuenta</dt><dd><?= $this->e($account['name']) ?> · <span class="cs-mono"><?= $this->e($account['email']) ?></span></dd>
      <dt><?= $this->e($label) ?></dt><dd><code class="cs-secret cs-mono" data-copy-text><?= $this->e($secret) ?></code><button class="cs-btn cs-btn-sm" type="button" data-copy><?= $this->icon('copy') ?> Copiar</button></dd>
      <dt>Dónde entra</dt><dd><a href="<?= $this->e($loginUrl) ?>" target="_blank" rel="noopener"><?= $this->e($loginUrl) ?></a></dd>
    </dl>
    <p class="cs-help" style="margin-top:12px"><?= $this->e($help) ?></p>
    <div class="cs-actions" style="margin-top:14px">
      <a class="cs-btn cs-btn-primary" href="<?= $this->url('afi-account', ['sub' => $account['sub']]) ?>"><?= $this->icon('chevron-right') ?> Ir a la cuenta (accesos)</a>
    </div>
  </div>
</div>
