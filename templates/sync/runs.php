<?php
/** @var \Cosmo\Core\View $this */
/** @var list<array> $runs */
/** @var string $from */
/** @var string $to */
/** @var array $filter */
/** @var array<string,array> $sites */
/** @var array<string,array> $integrations */
use Cosmo\Services\Sync\SyncStore;
?>
<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<div class="cs-card">
  <form class="cs-toolbar" method="get" action="index.php">
    <input type="hidden" name="r" value="sync-runs">
    <select class="cs-select" name="site" aria-label="Web">
      <option value="">Todas las webs</option>
      <?php foreach ($sites as $id => $s): ?><option value="<?= $this->e($id) ?>" <?= ($filter['site'] ?? '') === $id ? 'selected' : '' ?>><?= $this->e($s['name']) ?></option><?php endforeach ?>
    </select>
    <select class="cs-select" name="key" aria-label="Integración">
      <option value="">Todas las integraciones</option>
      <?php foreach ($integrations as $key => $i): ?><option value="<?= $this->e($key) ?>" <?= ($filter['key'] ?? '') === $key ? 'selected' : '' ?>><?= $this->e(($sites[$i['site']]['name'] ?? $i['site']) . ' · ' . $i['label']) ?></option><?php endforeach ?>
    </select>
    <select class="cs-select" name="status" aria-label="Estado">
      <option value="">Todos los estados</option>
      <?php foreach (SyncStore::RUN_STATUSES as $k => $label): ?><option value="<?= $k ?>" <?= ($filter['status'] ?? '') === $k ? 'selected' : '' ?>><?= $this->e($label) ?></option><?php endforeach ?>
    </select>
    <label class="cs-small cs-muted">Del <input class="cs-input" style="width:auto" type="date" name="from" value="<?= $this->e($from) ?>"></label>
    <label class="cs-small cs-muted">al <input class="cs-input" style="width:auto" type="date" name="to" value="<?= $this->e($to) ?>"></label>
    <button class="cs-btn" type="submit"><?= $this->icon('filter') ?> Filtrar</button>
    <span class="cs-muted cs-small" style="margin-left:auto"><?= count($runs) ?><?= count($runs) >= 1000 ? '+ (las 1000 más recientes)' : '' ?> ejecuciones</span>
  </form>
  <?php if (!$runs): ?>
    <div class="cs-empty">Ninguna ejecución con estos filtros.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Inicio</th><th>Web · integración</th><th>Estado</th><th>Origen</th><th class="cs-right">Duración</th><th class="cs-right">Correctos</th><th class="cs-right">Fallidos</th><th>Error</th></tr></thead>
        <tbody>
          <?php foreach ($runs as $r): $i = $integrations[SyncStore::key($r['site'], $r['code'])] ?? null; ?>
            <tr>
              <td class="cs-nowrap"><a href="<?= $this->url('sync-run', ['uuid' => $r['uuid'], 'd' => $r['d']]) ?>"><?= $this->e($this->datetime($r['started_at'])) ?></a></td>
              <td><div class="cs-row-name"><?= $this->e($i['label'] ?? $r['code']) ?></div><div class="cs-row-sub"><?= $this->e($sites[$r['site']]['name'] ?? $r['site']) ?></div></td>
              <td><?= $this->syncStatus($r['status']) ?></td>
              <td class="cs-small"><?= $this->e(SyncStore::TRIGGERS[$r['trigger']] ?? $r['trigger']) ?></td>
              <td class="cs-right cs-nowrap"><?= $this->e($this->duration(isset($r['duration_ms']) ? (int) $r['duration_ms'] : null)) ?></td>
              <td class="cs-right"><?= (int) $r['items_ok'] ?></td>
              <td class="cs-right <?= $r['items_failed'] ? 'cs-c-danger' : '' ?>"><?= (int) $r['items_failed'] ?></td>
              <td class="cs-small cs-muted" style="max-width:340px"><?= $this->e(mb_strimwidth((string) ($r['error_message'] ?? ''), 0, 120, '…')) ?></td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>
