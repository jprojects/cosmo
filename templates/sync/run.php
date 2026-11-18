<?php
/** @var \Cosmo\Core\View $this */
/** @var array $run */
/** @var ?array $site */
/** @var ?array $integration */
/** @var list<array> $events */
/** @var string $level */
/** @var array<int,array> $retries */
/** @var ?list<array> $okRefs */
/** @var bool $canResync */
/** @var bool $aiAvailable */
/** @var int $eventsDays */
use Cosmo\Services\Sync\SyncStore;

$pretty = static function (?string $s): string {
    $d = $s !== null ? json_decode($s, true) : null;
    return is_array($d) ? (string) json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $s;
};
$levelIcon = ['debug' => ['circle-dot', 'cs-muted'], 'info' => ['info', 'cs-c-info'], 'warning' => ['triangle-alert', 'cs-c-warning'], 'error' => ['circle-x', 'cs-c-danger']];
$retryable = array_filter($events, static fn ($e) => $e['retryable'] && $e['local_ref'] !== null);
$canRetry = $canResync && $this->can('operate');
$self = ['uuid' => $run['uuid'], 'd' => $run['d']];
?>
<?php $this->slot('heading') ?>
  <?= $this->e(($integration['label'] ?? $run['code'])) ?> <?= $this->syncStatus($run['status']) ?>
<?php $this->endSlot() ?>
<?php $this->slot('subtitle') ?>
  <?= $this->e($site['name'] ?? $run['site']) ?> · <?= $this->e($this->datetime($run['started_at'])) ?> · <span class="cs-mono cs-small"><?= $this->e($run['uuid']) ?></span>
<?php $this->endSlot() ?>
<?php $this->slot('actions') ?>
  <?php if ($integration): ?><a class="cs-btn" href="<?= $this->url('sync-integration', ['key' => $integration['key']]) ?>"><?= $this->icon('settings') ?> Integración</a><?php endif ?>
  <?php if ($canRetry && $integration): ?>
    <form method="post" action="<?= $this->url('sync-resync') ?>" style="display:inline" data-busy="Relanzando…">
      <?= $this->csrfField() ?><input type="hidden" name="key" value="<?= $this->e($integration['key']) ?>">
      <input type="hidden" name="back" value="<?= $this->e($this->url('sync-run', $self)) ?>">
      <button class="cs-btn" type="submit" data-confirm="¿Relanzar «<?= $this->e($integration['label']) ?>» entera en la web?"><?= $this->icon('play') ?> Relanzar</button>
    </form>
  <?php endif ?>
<?php $this->endSlot() ?>

<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<div class="cs-stats">
  <div class="cs-stat"><div class="cs-stat-label">Duración</div><div class="cs-stat-value"><?= $this->e($this->duration(isset($run['duration_ms']) ? (int) $run['duration_ms'] : null)) ?></div></div>
  <div class="cs-stat"><div class="cs-stat-label">Registros</div><div class="cs-stat-value"><?= (int) $run['items_total'] ?></div></div>
  <div class="cs-stat is-success"><div class="cs-stat-label">Correctos</div><div class="cs-stat-value"><?= (int) $run['items_ok'] ?></div></div>
  <div class="cs-stat <?= $run['items_failed'] ? 'is-danger' : '' ?>"><div class="cs-stat-label">Fallidos</div><div class="cs-stat-value"><?= (int) $run['items_failed'] ?></div></div>
</div>

<div class="cs-card">
  <div class="cs-card-body">
    <dl class="cs-kv">
      <dt>Origen</dt><dd><?= $this->e(SyncStore::TRIGGERS[$run['trigger']] ?? $run['trigger']) ?></dd>
      <dt>Inicio</dt><dd><?= $this->e($this->datetime($run['started_at'])) ?> <span class="cs-muted cs-small"><?= $this->e(substr((string) $run['started_at'], 11, 12)) ?></span></dd>
      <dt>Fin</dt><dd><?= $run['finished_at'] ? $this->e($this->datetime($run['finished_at'])) . ' <span class="cs-muted cs-small">' . $this->e(substr((string) $run['finished_at'], 11, 12)) . '</span>' : '<span class="cs-muted">Sin terminar</span>' ?></dd>
      <?php if (!empty($run['error_message'])): ?><dt>Error</dt><dd class="cs-c-danger"><?= $this->e($run['error_message']) ?></dd><?php endif ?>
      <?php if (!empty($run['meta'])): ?>
        <dt>Meta</dt><dd><details><summary class="cs-small">Ver</summary><pre class="cs-excerpt"><?= $this->e($pretty((string) json_encode($run['meta']))) ?></pre></details></dd>
      <?php endif ?>
    </dl>
  </div>
</div>

<?php if (!empty($run['expired'])): ?>
  <div class="cs-card"><div class="cs-empty">Los eventos de esta ejecución ya se han borrado (se guardan <?= (int) $eventsDays ?> días).</div></div>
<?php else: ?>
  <div class="cs-card">
    <div class="cs-card-head">
      <h2>Eventos</h2>
      <form method="get" action="index.php" class="cs-actions">
        <input type="hidden" name="r" value="sync-run"><input type="hidden" name="uuid" value="<?= $this->e($run['uuid']) ?>"><input type="hidden" name="d" value="<?= $this->e($run['d']) ?>">
        <select class="cs-select" name="level" data-autosubmit aria-label="Nivel">
          <option value="">Todos los niveles</option>
          <?php foreach (SyncStore::LEVELS as $l): ?><option value="<?= $l ?>" <?= $level === $l ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?>
        </select>
      </form>
      <?php if ($canRetry && count($retryable) > 1): ?>
        <form method="post" action="<?= $this->url('sync-retry') ?>" data-busy="Pidiendo…">
          <?= $this->csrfField() ?><input type="hidden" name="uuid" value="<?= $this->e($run['uuid']) ?>"><input type="hidden" name="d" value="<?= $this->e($run['d']) ?>">
          <?php foreach ($retryable as $e): ?><input type="hidden" name="n[]" value="<?= (int) $e['n'] ?>"><?php endforeach ?>
          <button class="cs-btn cs-btn-sm" type="submit" data-confirm="¿Pedir a la web que reintente los <?= count($retryable) ?> registros fallidos reintentables?"><?= $this->icon('rotate-ccw') ?> Reintentar todos (<?= count($retryable) ?>)</button>
        </form>
      <?php endif ?>
    </div>
    <?php if (!$events): ?>
      <div class="cs-empty"><?= $level !== '' ? 'Ningún evento de este nivel.' : 'Sin eventos guardados: los registros correctos solo van al índice de referencias.' ?></div>
    <?php else: ?>
      <ul class="cs-events">
        <?php foreach ($events as $e): [$ic, $cl] = $levelIcon[$e['level']] ?? $levelIcon['info']; $n = (int) $e['n']; $retry = $retries[$n] ?? null; ?>
          <li>
            <div class="cs-event-head">
              <?= $this->icon($ic, $cl) ?>
              <span class="cs-muted cs-small cs-nowrap"><?= $this->e(substr((string) $e['created_at'], 11, 8)) ?></span>
              <span class="cs-event-msg"><?= $this->e($e['message']) ?>
                <?php if ($e['local_ref'] !== null): ?><a class="cs-badge" href="<?= $this->url('sync-search', ['q' => $e['local_ref']]) ?>" title="Historial de esta referencia">local: <?= $this->e($e['local_ref']) ?></a><?php endif ?>
                <?php if ($e['remote_ref'] !== null): ?><a class="cs-badge" href="<?= $this->url('sync-search', ['q' => $e['remote_ref']]) ?>" title="Historial de esta referencia">remota: <?= $this->e($e['remote_ref']) ?></a><?php endif ?>
                <?php if ($e['http_status'] !== null): ?><span class="cs-badge <?= $e['http_status'] >= 400 ? 'cs-badge-danger' : '' ?>">HTTP <?= (int) $e['http_status'] ?></span><?php endif ?>
                <?php if ($retry): ?><span class="cs-badge <?= $retry['ok'] ? 'cs-badge-info' : 'cs-badge-danger' ?>" title="<?= $this->e($retry['user'] . ' · ' . $this->datetime($retry['at'])) ?>"><?= $retry['ok'] ? 'Reintento pedido' : 'Reintento fallido' ?> <?= $this->e($this->ago($retry['at'])) ?></span><?php endif ?>
              </span>
              <span class="cs-actions">
                <?php if ($canRetry && $e['retryable'] && $e['local_ref'] !== null): ?>
                  <button class="cs-btn cs-btn-sm" type="submit" form="retry-<?= $n ?>"><?= $this->icon('rotate-ccw') ?> Reintentar</button>
                <?php endif ?>
                <?php if ($aiAvailable && $this->can('operate') && in_array($e['level'], ['warning', 'error'], true)): ?>
                  <button class="cs-btn cs-btn-sm" type="button" data-explain="<?= $n ?>" data-url="<?= $this->e($this->url('sync-explain')) ?>" data-uuid="<?= $this->e($run['uuid']) ?>" data-d="<?= $this->e($run['d']) ?>"><?= $this->icon('sparkles') ?> Explicar error</button>
                <?php endif ?>
              </span>
            </div>
            <div class="cs-explain" data-explain-out="<?= $n ?>" hidden></div>
            <?php if ($e['request_excerpt'] !== null || $e['response_excerpt'] !== null): ?>
              <details class="cs-event-detail">
                <summary class="cs-small">Petición y respuesta</summary>
                <div class="cs-excerpts">
                  <?php foreach (['request_excerpt' => 'Petición', 'response_excerpt' => 'Respuesta'] as $f => $label): if ($e[$f] !== null): ?>
                    <div><div class="cs-small cs-muted"><?= $label ?></div><pre class="cs-excerpt"><?= $this->e($pretty($e[$f])) ?></pre></div>
                  <?php endif; endforeach ?>
                </div>
              </details>
            <?php endif ?>
          </li>
        <?php endforeach ?>
      </ul>
      <?php if ($canRetry): foreach ($retryable as $e): ?>
        <form id="retry-<?= (int) $e['n'] ?>" method="post" action="<?= $this->url('sync-retry') ?>" hidden>
          <?= $this->csrfField() ?><input type="hidden" name="uuid" value="<?= $this->e($run['uuid']) ?>"><input type="hidden" name="d" value="<?= $this->e($run['d']) ?>"><input type="hidden" name="n[]" value="<?= (int) $e['n'] ?>">
        </form>
      <?php endforeach; endif ?>
    <?php endif ?>
  </div>

  <div class="cs-card">
    <div class="cs-card-head"><h2>Registros correctos</h2>
      <?php if ($okRefs === null && $run['items_ok'] > 0): ?><a class="cs-btn cs-btn-sm" href="<?= $this->url('sync-run', $self + ['ok' => 1]) ?>">Ver sus referencias</a><?php endif ?>
    </div>
    <?php if ($okRefs === null): ?>
      <div class="cs-card-body cs-muted cs-small"><?= (int) $run['items_ok'] ?> correctos. De los correctos solo se guardan las referencias (para el buscador), no el detalle.</div>
    <?php elseif (!$okRefs): ?>
      <div class="cs-card-body cs-muted cs-small">Ninguno con referencia.</div>
    <?php else: ?>
      <div class="cs-table-wrap" style="max-height:420px;overflow:auto">
        <table class="cs-table"><thead><tr><th>Hora</th><th>Local</th><th>Remota</th><th>Mensaje</th></tr></thead><tbody>
          <?php foreach ($okRefs as $r): ?>
            <tr><td class="cs-small cs-nowrap"><?= $this->e(substr((string) $r['t'], 11, 8)) ?></td><td class="cs-mono"><?= $this->e($r['l'] ?? '') ?></td><td class="cs-mono"><?= $this->e($r['r'] ?? '') ?></td><td class="cs-small"><?= $this->e($r['m'] ?? '') ?></td></tr>
          <?php endforeach ?>
        </tbody></table>
      </div>
    <?php endif ?>
  </div>
<?php endif ?>
