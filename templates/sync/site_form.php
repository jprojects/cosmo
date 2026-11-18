<?php
/** @var \Cosmo\Core\View $this */
/** @var ?array $site */
/** @var array $values */
/** @var array<string,string> $errors */
/** @var ?array{site:string,token?:string,secret?:string} $secrets se enseñan una sola vez */
/** @var array<string,array> $integrations */
/** @var string $endpoint */
use Cosmo\Services\Sync\SyncStore;

$v = static fn (string $k, mixed $default = '') => $values[$k] ?? $default;
$err = fn (string $k) => isset($errors[$k]) ? '<span class="cs-error">' . $this->e($errors[$k]) . '</span>' : '';
$cls = static fn (string $k, string $extra = '') => 'cs-field' . ($extra !== '' ? ' ' . $extra : '') . (isset($errors[$k]) ? ' has-error' : '');
$token = $secrets['token'] ?? 'EL_TOKEN_DE_ESTA_WEB';
$code = <<<PHP
    require_once __DIR__ . '/SyncLogger.php';

    \$log = SyncLogger::start('factusol_pedidos', [
        'endpoint' => '$endpoint',
        'token'    => '$token',
        'trigger'  => 'cron',
    ]);
    // … \$log->item(true, 'Pedido 1234 sincronizado', ['local_ref' => 1234, 'remote_ref' => 'A-2026-0099']);
    \$log->finish();
    PHP;
?>
<?= $this->partial('sync/_tabs', ['openAlerts' => $openAlerts ?? 0]) ?>

<?php if ($secrets): ?>
  <div class="cs-card cs-provision-done">
    <div class="cs-card-head"><h2><?= $this->icon('key-round', 'cs-c-success') ?> Cópialo ahora: no se vuelve a enseñar</h2></div>
    <div class="cs-card-body">
      <dl class="cs-kv">
        <?php if (isset($secrets['token'])): ?>
          <dt>Token de ingesta</dt><dd><span><code class="cs-secret" data-copy-text><?= $this->e($secrets['token']) ?></code><button class="cs-btn cs-btn-sm" type="button" data-copy><?= $this->icon('copy') ?> Copiar</button></span>
            <div class="cs-help cs-muted cs-small">Para <code>SyncLogger</code> (<code>'token'</code>). Cosmo solo guarda su sha256.</div></dd>
        <?php endif ?>
        <?php if (isset($secrets['secret'])): ?>
          <dt>Secreto HMAC</dt><dd><span><code class="cs-secret" data-copy-text><?= $this->e($secrets['secret']) ?></code><button class="cs-btn cs-btn-sm" type="button" data-copy><?= $this->icon('copy') ?> Copiar</button></span>
            <div class="cs-help cs-muted cs-small">Para <code>SyncPanelResync::handle()</code> en el endpoint <code>/sync-panel/resync</code> de la web.</div></dd>
        <?php endif ?>
      </dl>
    </div>
  </div>
<?php endif ?>

<div class="cs-grid">
  <div>
    <form class="cs-card" method="post" action="<?= $this->url('sync-site-save') ?>">
      <div class="cs-card-head"><h2>Web</h2></div>
      <?= $this->csrfField() ?>
      <?php if ($site): ?><input type="hidden" name="id" value="<?= $this->e($site['id']) ?>"><?php endif ?>
      <div class="cs-card-body">
        <?php if ($errors): ?><div class="cs-flash cs-flash-error" style="margin-bottom:14px">Revisa los campos marcados</div><?php endif ?>
        <div class="cs-form">
          <div class="<?= $cls('name', 'is-half') ?>">
            <label for="s-name">Nombre</label>
            <input class="cs-input" id="s-name" name="name" value="<?= $this->e($v('name')) ?>" maxlength="120" required autofocus placeholder="Botiga Exemple">
            <?= $err('name') ?>
          </div>
          <div class="<?= $cls('platform', 'is-half') ?>">
            <label for="s-platform">Plataforma</label>
            <select class="cs-select" id="s-platform" name="platform">
              <?php foreach (SyncStore::PLATFORMS as $k => $label): ?><option value="<?= $k ?>" <?= $v('platform') === $k ? 'selected' : '' ?>><?= $this->e($label) ?></option><?php endforeach ?>
            </select>
          </div>
          <div class="<?= $cls('url') ?>">
            <label for="s-url">Dirección</label>
            <input class="cs-input cs-mono" id="s-url" name="url" value="<?= $this->e($v('url')) ?>" maxlength="255" required placeholder="https://www.exemple.cat">
            <?= $err('url') ?>
          </div>
          <div class="<?= $cls('resync_url') ?>">
            <label for="s-resync">Endpoint de resync (opcional)</label>
            <input class="cs-input cs-mono" id="s-resync" name="resync_url" value="<?= $this->e($v('resync_url')) ?>" maxlength="255" placeholder="https://www.exemple.cat/sync-panel/resync">
            <span class="cs-help">Para relanzar y reintentar desde el panel (firmado con el secreto HMAC). Sin él, solo se ve.</span>
            <?= $err('resync_url') ?>
          </div>
          <div class="<?= $cls('helpdesk_project', 'is-third') ?>">
            <label for="s-project">Proyecto en SAT</label>
            <input class="cs-input" id="s-project" name="helpdesk_project" inputmode="numeric" value="<?= $this->e((string) $v('helpdesk_project')) ?>" placeholder="Por defecto">
            <span class="cs-help">Número; para las incidencias automáticas.</span>
            <?= $err('helpdesk_project') ?>
          </div>
          <div class="cs-field">
            <label for="s-notes">Notas</label>
            <textarea class="cs-input cs-textarea" id="s-notes" name="notes" maxlength="1000" rows="2"><?= $this->e($v('notes')) ?></textarea>
          </div>
          <div class="cs-field">
            <label class="cs-check"><input type="checkbox" name="active" value="1" <?= $v('active', true) ? 'checked' : '' ?>> Activa (desactivada, su token no vale y no avisa)</label>
          </div>
          <div class="cs-form-actions">
            <?php if ($site): ?>
              <button class="cs-btn cs-btn-danger" type="submit" form="site-delete" data-confirm="¿Eliminar la web «<?= $this->e($site['name']) ?>» y sus integraciones? Su token dejará de valer."><?= $this->icon('trash-2') ?> Eliminar</button>
            <?php endif ?>
            <span style="flex:1"></span>
            <a class="cs-btn" href="<?= $this->url('sync-sites') ?>">Cancelar</a>
            <button class="cs-btn cs-btn-primary" type="submit"><?= $this->icon('save') ?> <?= $site ? 'Guardar' : 'Dar de alta' ?></button>
          </div>
        </div>
      </div>
    </form>
    <?php if ($site): ?>
      <form id="site-delete" method="post" action="<?= $this->url('sync-site-delete') ?>" hidden><?= $this->csrfField() ?><input type="hidden" name="id" value="<?= $this->e($site['id']) ?>"></form>
    <?php endif ?>
  </div>

  <div>
    <?php if ($site): ?>
      <div class="cs-card">
        <div class="cs-card-head"><h2><?= $this->icon('key-round') ?> Credenciales</h2></div>
        <div class="cs-card-body">
          <dl class="cs-kv">
            <dt>Token</dt><dd><span class="cs-mono">…<?= $this->e((string) $site['token_hint']) ?></span>
              <?php if (!empty($site['token_rotated_at'])): ?><span class="cs-muted cs-small"> · nuevo <?= $this->time($site['token_rotated_at']) ?></span><?php endif ?></dd>
            <dt>Secreto HMAC</dt><dd><?= $site['hmac_secret'] ? 'Guardado (cifrado)' : '—' ?>
              <?php if (!empty($site['secret_rotated_at'])): ?><span class="cs-muted cs-small"> · nuevo <?= $this->time($site['secret_rotated_at']) ?></span><?php endif ?></dd>
          </dl>
          <div class="cs-actions" style="margin-top:12px">
            <?php foreach (['token' => ['Token nuevo', 'El token actual dejará de valer al momento: la web no podrá informar hasta que pongas el nuevo. ¿Seguir?'],
                            'secret' => ['Secreto HMAC nuevo', 'Habrá que poner el secreto nuevo en el endpoint de resync de la web. ¿Seguir?']] as $what => [$label, $confirm]): ?>
              <form method="post" action="<?= $this->url('sync-site-rotate') ?>">
                <?= $this->csrfField() ?><input type="hidden" name="id" value="<?= $this->e($site['id']) ?>"><input type="hidden" name="what" value="<?= $what ?>">
                <button class="cs-btn cs-btn-sm" type="submit" data-confirm="<?= $this->e($confirm) ?>"><?= $this->icon('refresh-cw') ?> <?= $label ?></button>
              </form>
            <?php endforeach ?>
            <?php if ($site['resync_url'] !== ''): ?>
              <form method="post" action="<?= $this->url('sync-site-test') ?>" data-busy="Probando…">
                <?= $this->csrfField() ?><input type="hidden" name="id" value="<?= $this->e($site['id']) ?>">
                <button class="cs-btn cs-btn-sm" type="submit" title="Llama a /resync con dry=1"><?= $this->icon('send') ?> Probar conexión</button>
              </form>
            <?php endif ?>
          </div>
        </div>
      </div>
    <?php endif ?>

    <div class="cs-card">
      <div class="cs-card-head"><h2><?= $this->icon('file-text') ?> Instalar en la web</h2></div>
      <div class="cs-card-body">
        <p style="margin-top:0">Copia <a href="<?= $this->url('sync-client', ['f' => 'SyncLogger.php']) ?>">SyncLogger.php</a> (PHP 8.1+, un solo fichero, sin Composer) junto al script de la sincronización:</p>
        <div class="cs-snippet"><pre data-copy-text><?= $this->e($code) ?></pre><button class="cs-btn cs-btn-sm" type="button" data-copy style="position:absolute;top:6px;right:6px"><?= $this->icon('copy') ?></button></div>
        <p class="cs-small cs-muted">Para relanzar desde el panel: <a href="<?= $this->url('sync-client', ['f' => 'SyncPanelResync.php']) ?>">SyncPanelResync.php</a> en el endpoint de resync. Para probarlo: <a href="<?= $this->url('sync-client', ['f' => 'test-sync.php']) ?>">test-sync.php</a>. Las integraciones aparecen solas la primera vez que la web informa.</p>
      </div>
    </div>

    <?php if ($integrations): ?>
      <div class="cs-card">
        <div class="cs-card-head"><h2>Integraciones</h2></div>
        <table class="cs-table"><tbody>
          <?php foreach ($integrations as $key => $i): ?>
            <tr><td><a href="<?= $this->url('sync-integration', ['key' => $key]) ?>"><?= $this->e($i['label']) ?></a><?php if ($i['label'] !== $i['code']): ?> <span class="cs-muted cs-mono cs-small"><?= $this->e($i['code']) ?></span><?php endif ?></td>
              <td class="cs-right"><?= $this->syncStatus($i['last_status']) ?></td></tr>
          <?php endforeach ?>
        </tbody></table>
      </div>
    <?php endif ?>
  </div>
</div>
