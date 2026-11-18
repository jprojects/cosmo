<?php
/** @var \Cosmo\Core\View $this */
$tabs = [
    'sync' => ['Resumen', ['sync']],
    'sync-runs' => ['Ejecuciones', ['sync-runs', 'sync-run']],
    'sync-integrations' => ['Integraciones', ['sync-integrations', 'sync-integration', 'sync-integration-save']],
    'sync-sites' => ['Webs', ['sync-sites', 'sync-site-edit', 'sync-site-save']],
    'sync-search' => ['Buscar', ['sync-search']],
    'sync-alerts' => ['Alertas', ['sync-alerts']],
];
?>
<nav class="cs-tabs" aria-label="Sincronizaciones">
  <?php foreach ($tabs as $route => [$label, $routes]): ?>
    <a href="<?= $this->url($route) ?>" class="<?= in_array($this->route(), $routes, true) ? 'is-active' : '' ?>"><?= $this->e($label) ?><?php if ($route === 'sync-alerts' && !empty($openAlerts)): ?> <span class="cs-badge cs-badge-danger"><?= (int) $openAlerts ?></span><?php endif ?></a>
  <?php endforeach ?>
</nav>
