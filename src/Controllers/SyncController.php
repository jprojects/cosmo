<?php
declare(strict_types=1);

namespace Cosmo\Controllers;

use Cosmo\Core\HttpException;
use Cosmo\Core\Session;
use Cosmo\Services\Sync\SyncAlerts;
use Cosmo\Services\Sync\SyncStore;

/**
 * Panel de sincronizaciones: resumen, ejecuciones (y su detalle), integraciones, webs, buscador por referencia y
 * alertas. Ver Services\Sync. Ver: todos; relanzar, reintentar, explicar, silenciar: operate; webs e integraciones: manage.
 */
final class SyncController extends Controller
{
    private const CLIENT_FILES = ['SyncLogger.php', 'SyncPanelResync.php', 'test-sync.php'];

    // ------------------------------------------------------------------ resumen

    public function dashboard(): void
    {
        $store = $this->app->syncStore();
        $runs = $store->runs(date('Y-m-d', time() - 3 * 86400), date('Y-m-d'), [], 100000);
        $since = time() - 86400;
        $last24 = array_filter($runs, static fn ($r) => strtotime((string) $r['started_at']) >= $since);
        $closed = array_filter($last24, static fn ($r) => $r['status'] !== 'running');
        $okRuns = count(array_filter($closed, static fn ($r) => $r['status'] === 'ok'));
        $integrations = $store->integrations();
        $pending = 0;
        foreach ($integrations as $i) {
            $last = end($i['recent']);
            $pending += $i['active'] && is_array($last) ? (int) ($last[2] ?? 0) : 0;
        }

        // Ejecuciones por hora (48 h): correctas, con fallos y con error
        $hours = [];
        $start = (int) (floor(time() / 3600) * 3600) - 47 * 3600;
        for ($h = 0; $h < 48; $h++) {
            $hours[$start + $h * 3600] = ['ok' => 0, 'warning' => 0, 'error' => 0];
        }
        foreach ($runs as $r) {
            $t = (int) (floor((int) strtotime((string) $r['started_at']) / 3600) * 3600);
            if (isset($hours[$t][$r['status']])) {
                $hours[$t][$r['status']]++;
            }
        }

        $this->render('sync/dashboard', [
            'title' => 'Sincronizaciones',
            'icon' => 'arrow-left-right',
            'sites' => $store->sites(),
            'integrations' => $integrations,
            'kpi' => [
                'runs' => count($last24),
                'success' => $closed ? round($okRuns * 100 / count($closed), 1) : null,
                'pending' => $pending,
                'alerts' => count($this->app->syncAlerts()->open()),
            ],
            'hours' => $hours,
            'open' => $this->app->syncAlerts()->open(),
            'tick' => $store->state()['tick_at'] ?? null,
        ]);
    }

    // ------------------------------------------------------------------ ejecuciones

    public function runs(): void
    {
        $store = $this->app->syncStore();
        $from = $this->day('from', date('Y-m-d', time() - 6 * 86400));
        $to = $this->day('to', date('Y-m-d'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
            $from = date('Y-m-d', strtotime($to) - 92 * 86400);
            Session::flash('info', 'Como mucho 93 días de una vez');
        }
        $filter = array_filter([
            'site' => $this->str('site'),
            'key' => $this->str('key'),
            'status' => $this->str('status'),
        ]);
        $this->render('sync/runs', [
            'title' => 'Ejecuciones',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Ejecuciones', null]],
            'runs' => $store->runs($from, $to, $filter, 1000),
            'from' => $from,
            'to' => $to,
            'filter' => $filter,
            'sites' => $store->sites(),
            'integrations' => $store->integrations(),
        ]);
    }

    public function run(): void
    {
        $store = $this->app->syncStore();
        $run = $this->findRun();
        $site = $store->site($run['site']);
        $integration = $store->integration(SyncStore::key($run['site'], $run['code']));
        $events = empty($run['expired']) ? $store->events($run) : [];
        $level = $this->str('level');
        if ($level !== '' && in_array($level, SyncStore::LEVELS, true)) {
            $events = array_values(array_filter($events, static fn ($e) => $e['level'] === $level));
        }
        $this->render('sync/run', [
            'title' => 'Ejecución',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Ejecuciones', $this->app->url('sync-runs', ['key' => SyncStore::key($run['site'], $run['code'])])],
                [date('d/m H:i', (int) strtotime((string) $run['started_at'])), null]],
            'run' => $run,
            'site' => $site,
            'integration' => $integration,
            'events' => $events,
            'level' => $level,
            'retries' => empty($run['expired']) ? $store->retries($run) : [],
            'okRefs' => $this->str('ok') === '1' && empty($run['expired']) ? $store->okRefs($run) : null,
            'canResync' => $site && $site['resync_url'] !== '',
            'aiAvailable' => $this->app->syncExplainer()->available(),
            'eventsDays' => (int) $store->config('events_days', 30),
        ]);
    }

    /** POST uuid, d, n[]: pide a la web que reintente esos registros (sus referencias locales). */
    public function retry(): void
    {
        $this->requirePost();
        $store = $this->app->syncStore();
        $run = $this->findRun();
        $site = $store->site($run['site']) ?? throw new HttpException(404, 'Esa web ya no existe');
        $ns = array_map('intval', (array) ($_POST['n'] ?? []));
        $refs = [];
        $done = [];
        foreach ($store->events($run) as $e) {
            if (in_array((int) $e['n'], $ns, true) && $e['retryable'] && $e['local_ref'] !== null) {
                $refs[] = $e['local_ref'];
                $done[] = (int) $e['n'];
            }
        }
        $back = $this->app->url('sync-run', ['uuid' => $run['uuid'], 'd' => $run['d']]);
        if (!$refs) {
            Session::flash('error', 'Ninguno de esos eventos se puede reintentar (hace falta retryable y referencia local)');
            $this->app->redirect($back);
        }
        $refs = array_values(array_unique($refs));
        $result = $this->app->syncResync()->send($site, $run['code'], $refs);
        $store->markRetried($run, $done, $this->user()->username, $result['ok']);
        $this->app->activity()->log($this->user()->username, 'sync.retry', null, $result['ok'],
            $site['name'] . ' · ' . $run['code'] . ': ' . implode(', ', array_slice($refs, 0, 20)) . ' — ' . $result['message']);
        Session::flash($result['ok'] ? 'success' : 'error', ($result['ok'] ? 'Reintento pedido' : 'No se ha podido pedir el reintento') . ' (' . count($refs) . ' registros): ' . $result['message']);
        $this->app->redirect($back);
    }

    /** POST uuid, d, n, refresh?: explicación de la IA de un evento (JSON con el HTML). */
    public function explain(): void
    {
        $this->requirePost();
        $store = $this->app->syncStore();
        $run = $this->findRun();
        $n = (int) $this->str('n');
        $event = $store->event($run, $n) ?? throw new HttpException(404, 'Ese evento no existe');
        $cached = $this->str('refresh') === '1' ? null : $store->explanation($run, $n);
        if ($cached === null) {
            $this->longTask();
            $site = $store->site($run['site']) ?? ['name' => $run['site'], 'platform' => 'otro'];
            $integration = $store->integration(SyncStore::key($run['site'], $run['code']))
                ?? ['label' => $run['code'], 'code' => $run['code'], 'target' => '', 'direction' => 'push'];
            try {
                $result = $this->app->syncExplainer()->explain($site, $integration, $run, $event);
            } catch (\RuntimeException $e) {
                throw new HttpException(502, $e->getMessage());
            }
            $cached = $result + ['at' => SyncStore::now(), 'user' => $this->user()->username];
            $store->saveExplanation($run, $n, $cached);
            $this->app->activity()->log($this->user()->username, 'sync.explain', null, true, $run['site'] . ' · ' . $run['code'] . ' · evento ' . $n);
        }
        $this->app->json(['ok' => true, 'html' => $this->app->view->markdown($cached['text']), 'model' => $cached['model'], 'at' => $cached['at']]);
    }

    // ------------------------------------------------------------------ integraciones

    public function integrations(): void
    {
        $store = $this->app->syncStore();
        $this->render('sync/integrations', [
            'title' => 'Integraciones',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Integraciones', null]],
            'integrations' => $store->integrations($this->str('site') ?: null),
            'sites' => $store->sites(),
            'site' => $this->str('site'),
            'open' => $this->app->syncAlerts()->open(),
        ]);
    }

    public function integration(): void
    {
        $integration = $this->findIntegration();
        $this->integrationForm($integration, $integration, []);
    }

    public function integrationSave(): void
    {
        $this->requirePost();
        $integration = $this->findIntegration();
        [$saved, $errors] = $this->app->syncStore()->saveIntegration($integration['key'], $_POST);
        if ($errors) {
            $values = array_merge($integration, array_map(static fn ($v) => is_string($v) ? $v : '', $_POST));
            $values['alert_channels'] = array_map('strval', (array) ($_POST['alert_channels'] ?? []));
            $values['active'] = !empty($_POST['active']);
            $this->integrationForm($integration, $values, $errors, 422);
            return;
        }
        $this->app->activity()->log($this->user()->username, 'sync.integration.update', null, true, $saved['key']);
        Session::flash('success', 'Integración «' . $saved['label'] . '» guardada');
        $this->app->redirect($this->app->url('sync-integrations'));
    }

    public function integrationDelete(): void
    {
        $this->requirePost();
        $integration = $this->findIntegration();
        $this->app->syncStore()->deleteIntegration($integration['key']);
        $this->app->activity()->log($this->user()->username, 'sync.integration.delete', null, true, $integration['key']);
        Session::flash('success', 'Integración «' . $integration['label'] . '» eliminada. Si la web vuelve a informar, se dará de alta otra vez.');
        $this->app->redirect($this->app->url('sync-integrations'));
    }

    /** POST key, hours (0 = quitar): silencia los avisos de una integración. */
    public function silence(): void
    {
        $this->requirePost();
        $integration = $this->findIntegration();
        $hours = max(0, min(24 * 30, (int) $this->str('hours')));
        $until = $hours > 0 ? date(DATE_ATOM, time() + $hours * 3600) : null;
        $this->app->syncStore()->touchIntegration($integration['site'], $integration['code'], static fn (array $i) => ['silenced_until' => $until] + $i);
        $this->app->activity()->log($this->user()->username, 'sync.silence', null, true, $integration['key'] . ($hours ? " · $hours h" : ' · quitado'));
        Session::flash('success', $hours ? "Avisos de «{$integration['label']}» silenciados $hours h" : "Avisos de «{$integration['label']}» activados");
        $this->back('sync-integrations');
    }

    /** POST key: relanza la sincronización entera en la web. */
    public function resync(): void
    {
        $this->requirePost();
        $integration = $this->findIntegration();
        $site = $this->app->syncStore()->site($integration['site']) ?? throw new HttpException(404, 'Esa web ya no existe');
        $result = $this->app->syncResync()->send($site, $integration['code']);
        $this->app->activity()->log($this->user()->username, 'sync.resync', null, $result['ok'], $integration['key'] . ' — ' . $result['message']);
        Session::flash($result['ok'] ? 'success' : 'error', ($result['ok'] ? 'Relanzada' : 'No se ha podido relanzar') . ' «' . $integration['label'] . '»: ' . $result['message']);
        $this->back('sync-integrations');
    }

    // ------------------------------------------------------------------ webs

    public function sites(): void
    {
        $store = $this->app->syncStore();
        $counts = [];
        foreach ($store->integrations() as $i) {
            $counts[$i['site']] = ($counts[$i['site']] ?? 0) + 1;
        }
        $this->render('sync/sites', [
            'title' => 'Webs',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Webs', null]],
            'sites' => $store->sites(),
            'counts' => $counts,
        ]);
    }

    public function siteEdit(): void
    {
        $site = isset($_GET['id']) ? $this->findSite() : null;
        $this->siteForm($site, $site ?? ['platform' => 'php', 'active' => true], []);
    }

    public function siteSave(): void
    {
        $this->requirePost();
        $current = $this->str('id') !== '' ? $this->findSite() : null;
        [$saved, $errors, $secrets] = $this->app->syncStore()->saveSite($current['id'] ?? null, $_POST);
        if ($errors) {
            $values = array_merge($current ?? [], array_map(static fn ($v) => is_string($v) ? $v : '', $_POST));
            $values['active'] = !empty($_POST['active']);
            $this->siteForm($current, $values, $errors, 422);
            return;
        }
        $this->app->activity()->log($this->user()->username, $current ? 'sync.site.update' : 'sync.site.create', null, true, $saved['name']);
        if ($secrets) {
            Session::set('sync_secrets', ['site' => $saved['id']] + $secrets);
            Session::flash('success', 'Web «' . $saved['name'] . '» dada de alta. Copia ahora el token y el secreto: no se vuelven a enseñar.');
        } else {
            Session::flash('success', 'Web «' . $saved['name'] . '» guardada');
        }
        $this->app->redirect($this->app->url('sync-site-edit', ['id' => $saved['id']]));
    }

    public function siteDelete(): void
    {
        $this->requirePost();
        $site = $this->findSite();
        $this->app->syncStore()->deleteSite($site['id']);
        $this->app->activity()->log($this->user()->username, 'sync.site.delete', null, true, $site['name']);
        Session::flash('success', 'Web «' . $site['name'] . '» eliminada: su token ya no vale. Sus ejecuciones se borran con la retención.');
        $this->app->redirect($this->app->url('sync-sites'));
    }

    /** POST id, what (token | secret): genera uno nuevo y lo enseña una vez. */
    public function siteRotate(): void
    {
        $this->requirePost();
        $site = $this->findSite();
        $what = $this->str('what');
        $store = $this->app->syncStore();
        $secrets = match ($what) {
            'token' => ['token' => $store->rotateToken($site['id'])],
            'secret' => ['secret' => $store->rotateSecret($site['id'])],
            default => throw new HttpException(422, 'what: token o secret'),
        };
        Session::set('sync_secrets', ['site' => $site['id']] + $secrets);
        $this->app->activity()->log($this->user()->username, 'sync.' . $what . '.rotate', null, true, $site['name']);
        Session::flash('success', ($what === 'token' ? 'Token de ingesta nuevo: el anterior ya no vale' : 'Secreto HMAC nuevo: cámbialo también en la web') . '. Cópialo ahora.');
        $this->app->redirect($this->app->url('sync-site-edit', ['id' => $site['id']]));
    }

    /** POST id: «Probar conexión» → /resync con dry=1. */
    public function siteTest(): void
    {
        $this->requirePost();
        $site = $this->findSite();
        $result = $this->app->syncResync()->send($site, '_test', null, true);
        $this->app->activity()->log($this->user()->username, 'sync.test', null, $result['ok'], $site['name'] . ' — ' . $result['message']);
        Session::flash($result['ok'] ? 'success' : 'error', 'Prueba de ' . $site['name'] . ': ' . $result['message']);
        $this->app->redirect($this->app->url('sync-site-edit', ['id' => $site['id']]));
    }

    /** Ficheros de client/ para instalar en las webs. */
    public function client(): void
    {
        $file = $this->str('f');
        if (!in_array($file, self::CLIENT_FILES, true)) {
            throw new HttpException(404);
        }
        $path = CS_ROOT . '/client/' . $file;
        header('Content-Type: application/x-httpd-php; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
    }

    // ------------------------------------------------------------------ buscador y alertas

    public function search(): void
    {
        $q = mb_substr($this->str('q'), 0, 120);
        $days = in_array((int) $this->str('days'), [1, 7, 30], true) ? (int) $this->str('days') : 7;
        $store = $this->app->syncStore();
        $this->render('sync/search', [
            'title' => 'Buscar por referencia',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Buscar', null]],
            'q' => $q,
            'days' => $days,
            'results' => mb_strlen($q) >= 2 ? $store->search($q, min($days, (int) $store->config('events_days', 30))) : [],
            'sites' => $store->sites(),
            'integrations' => $store->integrations(),
        ]);
    }

    public function alerts(): void
    {
        $store = $this->app->syncStore();
        $all = $store->alerts();
        $this->render('sync/alerts', [
            'title' => 'Alertas',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Alertas', null]],
            'open' => array_filter($all, static fn ($a) => empty($a['resolved_at'])),
            'resolved' => array_slice(array_filter($all, static fn ($a) => !empty($a['resolved_at'])), 0, 200, true),
            'sites' => $store->sites(),
            'integrations' => $store->integrations(),
            'channels' => $this->app->syncChannels()->available(),
        ]);
    }

    public function alertResolve(): void
    {
        $this->requirePost();
        $alert = $this->app->syncAlerts()->resolve($this->str('id'), $this->user()->username);
        if ($alert) {
            $this->app->activity()->log($this->user()->username, 'sync.alert.resolve', null, true, $alert['key'] . ' · ' . (SyncAlerts::TYPES[$alert['type']] ?? $alert['type']));
            Session::flash('success', 'Alerta resuelta');
        }
        $this->app->redirect($this->app->url('sync-alerts'));
    }

    // ------------------------------------------------------------------ utilidades

    /** Todas las páginas llevan las pestañas, con el número de alertas abiertas. */
    protected function render(string $template, array $vars = [], ?string $layout = 'layout', int $status = 200): void
    {
        parent::render($template, $vars + ['openAlerts' => count($this->app->syncAlerts()->open())], $layout, $status);
    }

    private function integrationForm(array $integration, array $values, array $errors, int $status = 200): void
    {
        $store = $this->app->syncStore();
        $site = $store->site($integration['site']);
        $this->render('sync/integration_form', [
            'title' => $integration['label'],
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Integraciones', $this->app->url('sync-integrations')], [$integration['label'], null]],
            'integration' => $integration,
            'site' => $site,
            'values' => $values,
            'errors' => $errors,
            'channels' => $this->app->syncChannels()->available(),
            'open' => $this->app->syncAlerts()->open($integration['key']),
            'recent' => $store->runs(date('Y-m-d', time() - 13 * 86400), date('Y-m-d'), ['key' => $integration['key']], 15),
        ], 'layout', $status);
    }

    private function siteForm(?array $site, array $values, array $errors, int $status = 200): void
    {
        $secrets = Session::get('sync_secrets');
        if (is_array($secrets) && $site && ($secrets['site'] ?? null) === $site['id']) {
            Session::remove('sync_secrets');
        } else {
            $secrets = null;
        }
        $this->render('sync/site_form', [
            'title' => $site ? $site['name'] : 'Nueva web',
            'icon' => 'arrow-left-right',
            'breadcrumbs' => [['Sincronizaciones', $this->app->url('sync')], ['Webs', $this->app->url('sync-sites')], [$site ? $site['name'] : 'Nueva web', null]],
            'site' => $site,
            'values' => $values,
            'errors' => $errors,
            'secrets' => $secrets,
            'integrations' => $site ? $this->app->syncStore()->integrations($site['id']) : [],
            'endpoint' => $this->endpoint(),
        ], 'layout', $status);
    }

    /** URL de la API de ingesta para SyncLogger (con la de config o la de esta petición). */
    private function endpoint(): string
    {
        $base = (string) ($this->app->config['sync']['public_url'] ?? '');
        if ($base === '') {
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
            $base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
        }
        return rtrim($base, '/') . '/index.php/api/v1';
    }

    private function findRun(): array
    {
        $uuid = strtolower($this->str('uuid'));
        $day = $this->str('d');
        $run = preg_match(SyncStore::UUID_RE, $uuid) ? $this->app->syncStore()->run($uuid, preg_match(SyncStore::DAY_RE, $day) ? $day : null) : null;
        return $run ?? throw new HttpException(404, 'Esa ejecución no existe (o ya se ha borrado)');
    }

    private function findIntegration(): array
    {
        $key = $this->str('key');
        $integration = preg_match('~^[a-z0-9-]{1,48}/[a-z0-9][a-z0-9_.-]{0,79}$~', $key) ? $this->app->syncStore()->integration($key) : null;
        return $integration ?? throw new HttpException(404, 'Esa integración no existe');
    }

    private function findSite(): array
    {
        $id = $this->str('id');
        $site = preg_match(SyncStore::SITE_RE, $id) ? $this->app->syncStore()->site($id) : null;
        return $site ?? throw new HttpException(404, 'Esa web no existe');
    }

    private function day(string $key, string $default): string
    {
        $v = $this->str($key);
        return preg_match(SyncStore::DAY_RE, $v) && strtotime($v) !== false ? $v : $default;
    }

    /** Vuelve a la página de la que venía (solo rutas de Cosmo) o a $route. */
    private function back(string $route): never
    {
        $back = $this->str('back');
        $this->app->redirect(preg_match('~^index\.php\?r=sync[a-z-]*(&[A-Za-z0-9_.%=/&-]*)?$~', $back) ? $back : $this->app->url($route));
    }
}
