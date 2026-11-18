<?php
/** @var \Cosmo\Core\View $this */
/** @var array<string,array> $integrations */
/** @var array<string,array> $sites */
/** @var string $site */
/** @var array<string,array> $open */
use Cosmo\Services\Sync\SyncAlerts;
use Cosmo\Services\Sync\SyncStore;

$alertKeys = array_count_values(array_column($open, 'key'));
?>
<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<div class="cs-card">
  <form class="cs-toolbar" method="get" action="index.php">
    <input type="hidden" name="r" value="sync-integrations">
    <select class="cs-select" name="site" data-autosubmit aria-label="Web">
      <option value="">Todas las webs</option>
      <?php foreach ($sites as $id => $s): ?><option value="<?= $this->e($id) ?>" <?= $site === $id ? 'selected' : '' ?>><?= $this->e($s['name']) ?></option><?php endforeach ?>
    </select>
    <span class="cs-muted cs-small">Las integraciones se dan de alta solas cuando una web informa de una nueva; aquí se configura qué se espera de ellas.</span>
  </form>
  <?php if (!$integrations): ?>
    <div class="cs-empty">Todavía no hay integraciones.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Integración</th><th>Web</th><th>Estado</th><th>Última</th><th>Frecuencia</th><th>Avisos</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($integrations as $key => $i): ?>
            <tr>
              <td>
                <div class="cs-row-name"><a href="<?= $this->url('sync-integration', ['key' => $key]) ?>"><?= $this->e($i['label']) ?></a>
                  <?php if ($i['auto']): ?><span class="cs-badge cs-badge-info" title="Dada de alta sola: revisa su configuración">Nueva</span><?php endif ?></div>
                <div class="cs-row-sub cs-mono"><?= $this->e($i['code']) ?><?= $i['target'] !== '' ? ' → ' . $this->e($i['target']) : '' ?> · <?= $this->e(SyncStore::DIRECTIONS[$i['direction']] ?? $i['direction']) ?></div>
              </td>
              <td><?= $this->e($sites[$i['site']]['name'] ?? $i['site']) ?></td>
              <td><?= $i['active'] ? $this->syncStatus($i['last_status']) : '<span class="cs-badge">Inactiva</span>' ?>
                <?php if (isset($alertKeys[$key])): ?><a class="cs-badge cs-badge-danger" href="<?= $this->url('sync-alerts') ?>"><?= $this->icon('bell', 'cs-icon-sm') ?> <?= $alertKeys[$key] ?></a><?php endif ?></td>
              <td class="cs-nowrap"><?php if ($i['last_run']): ?><a href="<?= $this->url('sync-run', ['uuid' => $i['last_run'], 'd' => $i['last_run_d']]) ?>"><?= $this->time($i['last_run_at']) ?></a><?php else: ?><span class="cs-muted">—</span><?php endif ?></td>
              <td class="cs-small"><?= $i['expected_every_min'] ? 'cada ' . (int) $i['expected_every_min'] . ' min <span class="cs-muted">(+' . (int) $i['grace_min'] . ')</span>' : '<span class="cs-muted">bajo demanda</span>' ?></td>
              <td class="cs-small">
                <?php if (SyncAlerts::silenced($i)): ?><span class="cs-badge cs-badge-warning" title="Hasta <?= $this->e($this->datetime($i['silenced_until'])) ?>"><?= $this->icon('bell-off', 'cs-icon-sm') ?> Silenciada</span>
                <?php else: ?><?= $this->e(implode(', ', array_map(static fn ($c) => SyncStore::CHANNELS[$c] ?? $c, (array) $i['alert_channels'])) ?: '—') ?><?php endif ?>
              </td>
              <td class="cs-right cs-nowrap">
                <a class="cs-btn cs-btn-sm" href="<?= $this->url('sync-runs', ['key' => $key]) ?>"><?= $this->icon('list') ?> Ejecuciones</a>
                <a class="cs-btn cs-btn-sm" href="<?= $this->url('sync-integration', ['key' => $key]) ?>"><?= $this->icon($this->can('manage') ? 'pencil' : 'eye') ?></a>
              </td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>
