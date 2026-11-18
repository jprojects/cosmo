<?php
/** @var \Cosmo\Core\View $this */
/** @var string $q */
/** @var int $days */
/** @var list<array> $results */
/** @var array<string,array> $sites */
/** @var array<string,array> $integrations */
use Cosmo\Services\Sync\SyncStore;
?>
<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<div class="cs-card">
  <form class="cs-toolbar" method="get" action="index.php">
    <input type="hidden" name="r" value="sync-search">
    <input class="cs-input" type="search" name="q" value="<?= $this->e($q) ?>" placeholder="1234, A-2026-0099…" autofocus minlength="2" style="max-width:340px" aria-label="Referencia">
    <select class="cs-select" name="days" aria-label="Periodo">
      <?php foreach ([1 => 'Último día', 7 => 'Últimos 7 días', 30 => 'Últimos 30 días'] as $d => $label): ?><option value="<?= $d ?>" <?= $days === $d ? 'selected' : '' ?>><?= $label ?></option><?php endforeach ?>
    </select>
    <button class="cs-btn cs-btn-primary" type="submit"><?= $this->icon('search') ?> Buscar</button>
    <span class="cs-muted cs-small">Busca en las referencias locales (pedido, usuario…) y remotas (factura, suscriptor…) de todos los registros, correctos y fallidos.</span>
  </form>
  <?php if ($q === ''): ?>
    <div class="cs-empty"><?= $this->icon('search') ?><br>Escribe una referencia para ver todo su historial entre sistemas.</div>
  <?php elseif (mb_strlen($q) < 2): ?>
    <div class="cs-empty">Escribe al menos 2 caracteres.</div>
  <?php elseif (!$results): ?>
    <div class="cs-empty">Ningún registro con «<?= $this->e($q) ?>» en <?= $days === 1 ? 'el último día' : "los últimos $days días" ?>.</div>
  <?php else: ?>
    <div class="cs-table-wrap">
      <table class="cs-table">
        <thead><tr><th>Cuándo</th><th>Web · integración</th><th></th><th>Local</th><th>Remota</th><th>Mensaje</th></tr></thead>
        <tbody>
          <?php foreach ($results as $r): $i = $integrations[SyncStore::key((string) $r['site'], (string) $r['code'])] ?? null; ?>
            <tr>
              <td class="cs-nowrap"><a href="<?= $this->url('sync-run', ['uuid' => $r['run'], 'd' => $r['d']]) ?>"><?= $this->e($this->datetime($r['t'])) ?></a></td>
              <td><div class="cs-row-name"><?= $this->e($i['label'] ?? $r['code']) ?></div><div class="cs-row-sub"><?= $this->e($sites[$r['site']]['name'] ?? $r['site']) ?></div></td>
              <td><?= $r['ok'] ? $this->icon('circle-check', 'cs-c-success') . '<span class="cs-small"> Correcto</span>' : $this->icon('circle-x', 'cs-c-danger') . '<span class="cs-small"> Fallo</span>' ?></td>
              <td class="cs-mono"><?= $this->e($r['l'] ?? '') ?></td>
              <td class="cs-mono"><?= $this->e($r['r'] ?? '') ?></td>
              <td class="cs-small"><?= $this->e($r['m'] ?? '') ?></td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
</div>
