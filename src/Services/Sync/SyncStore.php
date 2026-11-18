<?php
declare(strict_types=1);

namespace Cosmo\Services\Sync;

use Cosmo\Core\Crypto;
use Cosmo\Core\Store;

/**
 * Datos de las sincronizaciones, en ficheros (storage/data/sync/). Es la única clase que los toca: si un día el
 * volumen pide una base de datos, se cambia esta clase y el resto (API, panel, cron) sigue igual.
 *
 *   sites.json                     webs: token de ingesta (solo su sha256) y secreto HMAC (cifrado)
 *   integrations.json              integraciones por web ("web/código"): configuración y último estado
 *   open.json                      ejecuciones abiertas (uuid → día), para el aviso de colgadas
 *   days/{día}/runs.jsonl          ejecuciones cerradas del día (por la fecha de inicio); la última línea de un uuid manda
 *   days/{día}/{uuid}.json         ejecución completa (con meta)
 *   days/{día}/{uuid}-events.jsonl eventos (los registros correctos solo van al índice de referencias)
 *   days/{día}/{uuid}-retries.json reintentos pedidos desde el panel
 *   days/{día}/{uuid}-ai.json      explicaciones de la IA ya pedidas
 *   refs/{día}.jsonl               índice de referencias (local y remota) de todos los registros, para el buscador
 *   alerts.json                    alertas abiertas y resueltas
 *   stats.json                     totales diarios de los días cuyas ejecuciones ya se han borrado
 *   rate/{web}.json                peticiones del minuto en curso
 *
 * Retención (prune): eventos, ejecuciones completas y referencias 'events_days'; runs.jsonl 'runs_days' (antes de
 * borrarlo pasa a stats.json).
 */
final class SyncStore
{
    public const RUN_STATUSES = ['running' => 'En curso', 'ok' => 'Correcta', 'warning' => 'Con fallos', 'error' => 'Error'];
    public const STATUSES = self::RUN_STATUSES + ['stale' => 'Caída'];
    public const TRIGGERS = ['cron' => 'Cron', 'manual' => 'Manual', 'webhook' => 'Webhook', 'panel' => 'Panel'];
    public const PLATFORMS = ['joomla' => 'Joomla', 'afi' => 'Afi framework', 'php' => 'PHP', 'otro' => 'Otro'];
    public const DIRECTIONS = ['push' => 'Envía', 'pull' => 'Recibe', 'both' => 'En los dos sentidos'];
    public const CHANNELS = ['webhook' => 'Webhook', 'email' => 'Email', 'telegram' => 'Telegram', 'helpdesk' => 'Incidencia en SAT'];
    public const LEVELS = ['debug', 'info', 'warning', 'error'];

    public const CODE_RE = '/^[a-z0-9][a-z0-9_.-]{0,79}$/';
    public const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    public const DAY_RE = '/^\d{4}-\d{2}-\d{2}$/';
    public const SITE_RE = '/^[a-z0-9-]{1,48}$/';

    private const SITE_DEFAULTS = ['name' => '', 'url' => '', 'platform' => 'php', 'resync_url' => '', 'helpdesk_project' => null,
        'active' => true, 'token_hash' => null, 'token_hint' => null, 'hmac_secret' => null, 'notes' => ''];
    private const INTEGRATION_DEFAULTS = ['label' => '', 'target' => '', 'direction' => 'push', 'expected_every_min' => null,
        'grace_min' => 15, 'alert_channels' => [], 'active' => true, 'auto' => false, 'last_run_at' => null, 'last_status' => null,
        'last_run' => null, 'last_run_d' => null, 'last_ok_at' => null, 'heartbeat_at' => null, 'silenced_until' => null, 'recent' => []];

    private readonly Store $store;
    private ?array $sites = null;

    public function __construct(private readonly string $dir, private readonly Crypto $crypto, private readonly array $config)
    {
        Store::ensureDir($dir);
        $this->store = new Store($dir);
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    // ------------------------------------------------------------------ fechas

    /** Ahora, en la zona de Cosmo, con milisegundos: 2026-11-18T10:15:02.123+01:00 */
    public static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.vP');
    }

    /**
     * Fecha que manda una web: la pasa a la zona de Cosmo. Sin zona, se entiende en la de Cosmo. Si no se entiende o
     * se va más de un día al futuro (reloj mal), se usa la de ahora.
     */
    public static function clientTime(mixed $value): string
    {
        if (is_string($value) && $value !== '' && strlen($value) <= 40) {
            try {
                $d = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                if ($d->getTimestamp() < time() + 86400 && $d->getTimestamp() > time() - 86400 * 400) {
                    return $d->format('Y-m-d\TH:i:s.vP');
                }
            } catch (\Exception) {
            }
        }
        return self::now();
    }

    public static function day(string $ts): string
    {
        return substr($ts, 0, 10);
    }

    // ------------------------------------------------------------------ webs

    /** @return array<string,array> */
    public function sites(): array
    {
        if ($this->sites === null) {
            $this->sites = [];
            foreach ((array) $this->store->read('sites.json') as $id => $s) {
                $this->sites[$id] = array_merge(self::SITE_DEFAULTS, (array) $s, ['id' => $id]);
            }
            uasort($this->sites, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        }
        return $this->sites;
    }

    public function site(string $id): ?array
    {
        return $this->sites()[$id] ?? null;
    }

    /** Web de un token de ingesta (activa o no: quien llama decide). */
    public function siteByToken(string $token): ?array
    {
        if (strlen($token) < 32 || strlen($token) > 200) {
            return null;
        }
        $hash = hash('sha256', $token);
        foreach ($this->sites() as $site) {
            if (is_string($site['token_hash']) && hash_equals($site['token_hash'], $hash)) {
                return $site;
            }
        }
        return null;
    }

    /**
     * Alta o edición de una web.
     * @return array{0:?array,1:array<string,string>,2:?array{token:string,secret:string}} web, errores y, en un alta, sus credenciales
     */
    public function saveSite(?string $id, array $in): array
    {
        $data = [
            'name' => mb_substr(trim((string) ($in['name'] ?? '')), 0, 120),
            'url' => rtrim(trim((string) ($in['url'] ?? '')), '/'),
            'platform' => (string) ($in['platform'] ?? 'php'),
            'resync_url' => trim((string) ($in['resync_url'] ?? '')),
            'helpdesk_project' => trim((string) ($in['helpdesk_project'] ?? '')),
            'active' => !empty($in['active']),
            'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 1000),
        ];
        $errors = [];
        if ($data['name'] === '') {
            $errors['name'] = 'Pon un nombre';
        }
        if (!self::validUrl($data['url'])) {
            $errors['url'] = 'Dirección no válida (https://…)';
        }
        if (!isset(self::PLATFORMS[$data['platform']])) {
            $errors['platform'] = 'Plataforma no válida';
        }
        if ($data['resync_url'] !== '' && !self::validUrl($data['resync_url'])) {
            $errors['resync_url'] = 'Dirección no válida (https://…/sync-panel/resync)';
        }
        if ($data['helpdesk_project'] !== '' && !ctype_digit($data['helpdesk_project'])) {
            $errors['helpdesk_project'] = 'El número del proyecto en SAT';
        }
        $data['helpdesk_project'] = $data['helpdesk_project'] === '' ? null : (int) $data['helpdesk_project'];
        if ($errors) {
            return [null, $errors, null];
        }

        $secrets = null;
        $this->update('sites.json', function (array $all) use (&$id, $data, &$secrets): array {
            if ($id === null) {
                $id = self::slug($data['name'], array_keys($all));
                $token = bin2hex(random_bytes(32));
                $secret = bin2hex(random_bytes(32));
                $secrets = ['token' => $token, 'secret' => $secret];
                $all[$id] = ['created_at' => self::now(), 'token_hash' => hash('sha256', $token), 'token_hint' => substr($token, -4),
                    'hmac_secret' => $this->crypto->encrypt($secret)];
            }
            $all[$id] = array_merge((array) ($all[$id] ?? []), $data, ['updated_at' => self::now()]);
            return $all;
        });
        $this->sites = null;
        return [$this->site((string) $id), [], $secrets];
    }

    /** Nuevo token de ingesta (el anterior deja de valer al momento). @return string el token, que solo se enseña ahora */
    public function rotateToken(string $id): string
    {
        $token = bin2hex(random_bytes(32));
        $this->patchSite($id, ['token_hash' => hash('sha256', $token), 'token_hint' => substr($token, -4), 'token_rotated_at' => self::now()]);
        return $token;
    }

    /** Nuevo secreto HMAC para /resync. @return string el secreto */
    public function rotateSecret(string $id): string
    {
        $secret = bin2hex(random_bytes(32));
        $this->patchSite($id, ['hmac_secret' => $this->crypto->encrypt($secret), 'secret_rotated_at' => self::now()]);
        return $secret;
    }

    public function hmacSecret(array $site): string
    {
        return is_string($site['hmac_secret']) ? $this->crypto->decrypt($site['hmac_secret']) : '';
    }

    public function deleteSite(string $id): void
    {
        $this->update('sites.json', static function (array $all) use ($id): array {
            unset($all[$id]);
            return $all;
        });
        $this->update('integrations.json', static function (array $all) use ($id): array {
            return array_filter($all, static fn ($i) => ($i['site'] ?? null) !== $id);
        });
        $this->sites = null;
    }

    private function patchSite(string $id, array $data): void
    {
        $this->update('sites.json', static function (array $all) use ($id, $data): array {
            if (isset($all[$id])) {
                $all[$id] = array_merge($all[$id], $data);
            }
            return $all;
        });
        $this->sites = null;
    }

    // ------------------------------------------------------------------ integraciones

    public static function key(string $site, string $code): string
    {
        return $site . '/' . $code;
    }

    /** @return array<string,array> "web/código" => integración, por web y nombre */
    public function integrations(?string $site = null): array
    {
        $out = [];
        foreach ((array) $this->store->read('integrations.json') as $key => $i) {
            $i = self::normalizeIntegration((string) $key, (array) $i);
            if ($site === null || $i['site'] === $site) {
                $out[$key] = $i;
            }
        }
        uasort($out, static fn ($a, $b) => [$a['site'], $a['label']] <=> [$b['site'], $b['label']]);
        return $out;
    }

    public function integration(string $key): ?array
    {
        $all = (array) $this->store->read('integrations.json');
        return isset($all[$key]) ? self::normalizeIntegration($key, (array) $all[$key]) : null;
    }

    /**
     * Cambia una integración con bloqueo; si no existe, la crea (auto-registro: sin frecuencia esperada, se configura
     * después en el panel). @param \Closure(array):array $fn
     */
    public function touchIntegration(string $site, string $code, ?\Closure $fn = null): array
    {
        $key = self::key($site, $code);
        $result = null;
        $this->update('integrations.json', function (array $all) use ($key, $site, $code, $fn, &$result): array {
            $i = isset($all[$key]) ? self::normalizeIntegration($key, (array) $all[$key]) : self::normalizeIntegration($key, [
                'site' => $site, 'code' => $code, 'label' => $code, 'auto' => true, 'created_at' => self::now(),
                'grace_min' => (int) ($this->config['default_grace'] ?? 15),
                'alert_channels' => array_values(array_intersect((array) ($this->config['default_channels'] ?? ['webhook']), array_keys(self::CHANNELS))),
            ]);
            $result = $fn ? $fn($i) : $i;
            $all[$key] = $result;
            return $all;
        });
        return $result;
    }

    /** @return array{0:?array,1:array<string,string>} */
    public function saveIntegration(string $key, array $in): array
    {
        $current = $this->integration($key);
        if ($current === null) {
            return [null, ['label' => 'Esa integración no existe']];
        }
        $every = trim((string) ($in['expected_every_min'] ?? ''));
        $grace = trim((string) ($in['grace_min'] ?? ''));
        $data = [
            'label' => mb_substr(trim((string) ($in['label'] ?? '')), 0, 120),
            'target' => mb_substr(trim((string) ($in['target'] ?? '')), 0, 60),
            'direction' => (string) ($in['direction'] ?? 'push'),
            'expected_every_min' => $every === '' ? null : (int) $every,
            'grace_min' => $grace === '' ? 15 : (int) $grace,
            'alert_channels' => array_values(array_intersect(array_map('strval', (array) ($in['alert_channels'] ?? [])), array_keys(self::CHANNELS))),
            'active' => !empty($in['active']),
        ];
        $errors = [];
        if ($data['label'] === '') {
            $errors['label'] = 'Pon un nombre';
        }
        if (!isset(self::DIRECTIONS[$data['direction']])) {
            $errors['direction'] = 'Sentido no válido';
        }
        if ($every !== '' && (!ctype_digit($every) || $data['expected_every_min'] < 1 || $data['expected_every_min'] > 525600)) {
            $errors['expected_every_min'] = 'Minutos (vacío: bajo demanda, sin aviso de caída)';
        }
        if ($grace !== '' && (!ctype_digit($grace) || $data['grace_min'] > 10080)) {
            $errors['grace_min'] = 'Minutos';
        }
        if ($errors) {
            return [null, $errors];
        }
        $saved = $this->touchIntegration($current['site'], $current['code'], static fn (array $i) => array_merge($i, $data, ['auto' => false]));
        return [$saved, []];
    }

    public function deleteIntegration(string $key): void
    {
        $this->update('integrations.json', static function (array $all) use ($key): array {
            unset($all[$key]);
            return $all;
        });
    }

    private static function normalizeIntegration(string $key, array $i): array
    {
        [$site, $code] = array_pad(explode('/', $key, 2), 2, '');
        return array_merge(self::INTEGRATION_DEFAULTS, $i, ['key' => $key, 'site' => $site, 'code' => $code]);
    }

    // ------------------------------------------------------------------ ejecuciones

    private static function runFile(string $day, string $uuid, string $suffix = ''): string
    {
        return 'days/' . $day . '/' . $uuid . $suffix . '.json';
    }

    private static function eventsFile(string $day, string $uuid): string
    {
        return 'days/' . $day . '/' . $uuid . '-events.jsonl';
    }

    /** Día de una ejecución: abierta (open.json) o buscándola en los días de alrededor de $hint. */
    public function runDay(string $uuid, ?string $hint = null): ?string
    {
        $open = (array) $this->store->read('open.json');
        if (isset($open[$uuid]['d'])) {
            return $open[$uuid]['d'];
        }
        $base = $hint !== null && preg_match(self::DAY_RE, $hint) ? strtotime($hint) : time();
        foreach ([0, -1, 1, -2] as $offset) {
            $d = date('Y-m-d', $base + $offset * 86400);
            if (is_file($this->store->path(self::runFile($d, $uuid)))) {
                return $d;
            }
        }
        return null;
    }

    /** Ejecución completa, o el resumen de runs.jsonl si sus detalles ya se han borrado (lleva 'expired' => true). */
    public function run(string $uuid, ?string $day = null): ?array
    {
        if (!preg_match(self::UUID_RE, $uuid)) {
            return null;
        }
        $day ??= $this->runDay($uuid);
        if ($day === null || !preg_match(self::DAY_RE, $day)) {
            return null;
        }
        $run = $this->store->read(self::runFile($day, $uuid), null);
        if (is_array($run)) {
            return $run;
        }
        foreach (array_reverse($this->readJsonl('days/' . $day . '/runs.jsonl')) as $r) {
            if (($r['uuid'] ?? null) === $uuid) {
                return array_merge(['trigger' => 'cron', 'status' => 'ok', 'd' => $day, 'started_at' => $day . 'T00:00:00', 'finished_at' => null,
                    'duration_ms' => null, 'items_total' => 0, 'items_ok' => 0, 'items_failed' => 0, 'events' => 0, 'error_message' => null], $r, ['expired' => true]);
            }
        }
        return null;
    }

    /**
     * Crea la ejecución si no existe (idempotente por uuid). Devuelve [ejecución, creada].
     * @return array{0:array,1:bool}
     */
    public function openRun(string $site, string $code, string $uuid, string $trigger, string $startedAt, array $meta = []): array
    {
        $day = $this->runDay($uuid, self::day($startedAt)) ?? self::day($startedAt);
        $created = false;
        $run = $this->update(self::runFile($day, $uuid), function (mixed $run) use ($site, $code, $uuid, $trigger, $startedAt, $day, $meta, &$created): array {
            if (is_array($run) && $run) {
                return $run;
            }
            $created = true;
            return ['uuid' => $uuid, 'site' => $site, 'code' => $code, 'trigger' => $trigger, 'status' => 'running',
                'd' => $day, 'started_at' => $startedAt, 'finished_at' => null, 'duration_ms' => null,
                'items_total' => 0, 'items_ok' => 0, 'items_failed' => 0, 'events' => 0, 'seen_ok' => 0, 'seen_failed' => 0,
                'error_message' => null, 'meta' => $meta ?: null, 'received_at' => self::now()];
        }, null);
        if ($created) {
            $this->update('open.json', static function (array $open) use ($uuid, $day, $site, $code, $startedAt): array {
                $open[$uuid] = ['d' => $day, 'site' => $site, 'code' => $code, 'started_at' => $startedAt];
                return $open;
            });
        }
        return [$run, $created];
    }

    /**
     * Añade eventos ya validados a una ejecución. Los registros correctos (item = true) solo van al índice de
     * referencias. @return array la ejecución
     */
    public function addEvents(array $run, array $events): array
    {
        $day = $run['d'];
        $refs = [];
        $run = $this->update(self::runFile($day, $run['uuid']), function (array $r) use ($events, $day, &$refs): array {
            $lines = '';
            foreach ($events as $e) {
                $item = $e['item'];
                if ($item === true) {
                    $r['seen_ok']++;
                } elseif ($item === false) {
                    $r['seen_failed']++;
                }
                if ($e['local_ref'] !== null || $e['remote_ref'] !== null) {
                    $refs[] = ['t' => $e['created_at'], 'run' => $r['uuid'], 'd' => $day, 'site' => $r['site'], 'code' => $r['code'],
                        'l' => $e['local_ref'], 'r' => $e['remote_ref'], 'ok' => $item === true || ($item === null && in_array($e['level'], ['debug', 'info'], true)),
                        'm' => mb_substr($e['message'], 0, 160)];
                }
                if ($item === true) {
                    continue;
                }
                $e['n'] = ++$r['events'];
                $lines .= json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            }
            if ($lines !== '') {
                file_put_contents($this->store->path(self::eventsFile($day, $r['uuid'])), $lines, FILE_APPEND | LOCK_EX);
            }
            return $r;
        }, null);
        if ($refs) {
            $lines = '';
            foreach ($refs as $ref) {
                $lines .= json_encode($ref, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            }
            $file = $this->store->path('refs/' . date('Y-m-d') . '.jsonl');
            Store::ensureDir(dirname($file));
            file_put_contents($file, $lines, FILE_APPEND | LOCK_EX);
        }
        return $run;
    }

    /** Cierra una ejecución (también una ya cerrada: la última línea de runs.jsonl manda). @return array la ejecución */
    public function closeRun(array $run, array $data): array
    {
        $run = $this->update(self::runFile($run['d'], $run['uuid']), static function (array $r) use ($data): array {
            $r = array_merge($r, $data);
            // Sin contadores del cliente, los de los eventos recibidos
            if (!isset($data['items_ok'])) {
                $r['items_ok'] = $r['seen_ok'];
                $r['items_failed'] = $r['seen_failed'];
                $r['items_total'] = $r['seen_ok'] + $r['seen_failed'];
            }
            return $r;
        }, null);
        $summary = $run;
        unset($summary['meta']);
        $summary['error_message'] = $summary['error_message'] !== null ? mb_substr((string) $summary['error_message'], 0, 300) : null;
        $this->store->append('days/' . $run['d'] . '/runs.jsonl', $summary);
        $this->update('open.json', static function (array $open) use ($run): array {
            unset($open[$run['uuid']]);
            return $open;
        });
        return $run;
    }

    /** @return array<string,array{d:string,site:string,code:string,started_at:string}> */
    public function openRuns(): array
    {
        return (array) $this->store->read('open.json');
    }

    /**
     * Ejecuciones entre dos días (incluidos), la más reciente primero, con las abiertas.
     * @param array{site?:string,code?:string,status?:string,key?:string} $filter
     * @return list<array>
     */
    public function runs(string $from, string $to, array $filter = [], int $limit = 500): array
    {
        $byUuid = [];
        for ($t = strtotime($from); $t !== false && $t <= strtotime($to); $t += 86400) {
            foreach ($this->readJsonl('days/' . date('Y-m-d', $t) . '/runs.jsonl') as $r) {
                if (isset($r['uuid'])) {
                    $byUuid[$r['uuid']] = $r;
                }
            }
        }
        foreach ($this->openRuns() as $uuid => $o) {
            if ($o['d'] >= $from && $o['d'] <= $to && !isset($byUuid[$uuid])) {
                $run = $this->store->read(self::runFile($o['d'], $uuid), null);
                if (is_array($run)) {
                    unset($run['meta']);
                    $byUuid[$uuid] = $run;
                }
            }
        }
        $runs = array_filter($byUuid, static fn ($r) => (empty($filter['site']) || $r['site'] === $filter['site'])
            && (empty($filter['code']) || $r['code'] === $filter['code'])
            && (empty($filter['key']) || self::key($r['site'], $r['code']) === $filter['key'])
            && (empty($filter['status']) || $r['status'] === $filter['status']));
        usort($runs, static fn ($a, $b) => strcmp((string) $b['started_at'], (string) $a['started_at']));
        return array_slice($runs, 0, $limit);
    }

    /** @return list<array> eventos guardados de una ejecución, en orden */
    public function events(array $run): array
    {
        return $this->readJsonl(self::eventsFile($run['d'], $run['uuid']));
    }

    public function event(array $run, int $n): ?array
    {
        foreach ($this->events($run) as $e) {
            if ((int) ($e['n'] ?? 0) === $n) {
                return $e;
            }
        }
        return null;
    }

    /** Registros correctos de una ejecución (del índice de referencias). @return list<array> */
    public function okRefs(array $run): array
    {
        $out = [];
        $from = strtotime((string) $run['d']);
        $to = min(time(), $from + 3 * 86400);
        for ($t = $from; $t <= $to; $t += 86400) {
            foreach ($this->readJsonl('refs/' . date('Y-m-d', $t) . '.jsonl') as $ref) {
                if (($ref['run'] ?? null) === $run['uuid'] && !empty($ref['ok'])) {
                    $out[] = $ref;
                }
            }
        }
        return $out;
    }

    /** @return array<int,array{at:string,user:string,ok:bool}> n => último reintento */
    public function retries(array $run): array
    {
        return (array) $this->store->read(self::runFile($run['d'], $run['uuid'], '-retries'));
    }

    /** @param list<int> $ns */
    public function markRetried(array $run, array $ns, string $user, bool $ok): void
    {
        $this->update(self::runFile($run['d'], $run['uuid'], '-retries'), static function (array $all) use ($ns, $user, $ok): array {
            foreach ($ns as $n) {
                $all[$n] = ['at' => self::now(), 'user' => $user, 'ok' => $ok];
            }
            return $all;
        });
    }

    public function explanation(array $run, int $n): ?array
    {
        $all = (array) $this->store->read(self::runFile($run['d'], $run['uuid'], '-ai'));
        return $all[$n] ?? null;
    }

    public function saveExplanation(array $run, int $n, array $data): void
    {
        $this->update(self::runFile($run['d'], $run['uuid'], '-ai'), static function (array $all) use ($n, $data): array {
            $all[$n] = $data;
            return $all;
        });
    }

    // ------------------------------------------------------------------ buscador

    /**
     * Registros con una referencia (local o remota) que contiene $q, de los últimos $days días, el más reciente primero.
     * @return list<array>
     */
    public function search(string $q, int $days = 7, int $limit = 500): array
    {
        $q = mb_strtolower(trim($q));
        if ($q === '') {
            return [];
        }
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $file = $this->store->path('refs/' . date('Y-m-d', time() - $i * 86400) . '.jsonl');
            if (!is_file($file) || !($fh = fopen($file, 'rb'))) {
                continue;
            }
            $day = [];
            while (($line = fgets($fh)) !== false) {
                // Filtro rápido sobre la línea antes de descodificarla
                if (!str_contains(mb_strtolower($line), $q)) {
                    continue;
                }
                $r = json_decode($line, true);
                if (is_array($r) && (str_contains(mb_strtolower((string) ($r['l'] ?? '')), $q) || str_contains(mb_strtolower((string) ($r['r'] ?? '')), $q))) {
                    $day[] = $r;
                }
            }
            fclose($fh);
            $out = array_merge($out, array_reverse($day));
            if (count($out) >= $limit) {
                break;
            }
        }
        return array_slice($out, 0, $limit);
    }

    // ------------------------------------------------------------------ alertas

    /** @return array<string,array> id => alerta, la más reciente primero */
    public function alerts(): array
    {
        $all = (array) $this->store->read('alerts.json');
        uasort($all, static fn ($a, $b) => strcmp((string) ($b['last_at'] ?? $b['sent_at']), (string) ($a['last_at'] ?? $a['sent_at'])));
        return $all;
    }

    /** @param \Closure(array):array $fn recibe y devuelve todas las alertas */
    public function updateAlerts(\Closure $fn): array
    {
        return $this->update('alerts.json', $fn);
    }

    // ------------------------------------------------------------------ estado del cron

    public function state(): array
    {
        return (array) $this->store->read('state.json');
    }

    public function setState(array $data): void
    {
        $this->update('state.json', static fn (array $s) => array_merge($s, $data));
    }

    // ------------------------------------------------------------------ límite de peticiones

    /** Cuenta una petición de la web; false si pasa del límite del minuto. */
    public function hit(string $site, int $perMinute): bool
    {
        if ($perMinute <= 0) {
            return true;
        }
        $minute = (int) floor(time() / 60);
        $allowed = true;
        $this->update('rate/' . $site . '.json', static function (array $s) use ($minute, $perMinute, &$allowed): array {
            if (($s['m'] ?? 0) !== $minute) {
                $s = ['m' => $minute, 'n' => 0];
            }
            $s['n']++;
            $allowed = $s['n'] <= $perMinute;
            return $s;
        });
        return $allowed;
    }

    // ------------------------------------------------------------------ totales y retención

    /** @return array<string,array<string,array>> día => "web/código" => totales (de los días ya borrados) */
    public function dailyStats(): array
    {
        return (array) $this->store->read('stats.json');
    }

    /** Borra lo que ha pasado su retención. @return array{events:int,runs:int,refs:int,alerts:int} días/alertas borrados */
    public function prune(): array
    {
        $eventsCut = date('Y-m-d', time() - max(1, (int) ($this->config['events_days'] ?? 30)) * 86400);
        $runsCut = date('Y-m-d', time() - max(1, (int) ($this->config['runs_days'] ?? 180)) * 86400);
        $done = ['events' => 0, 'runs' => 0, 'refs' => 0, 'alerts' => 0];

        foreach (glob($this->dir . '/days/*', GLOB_ONLYDIR) ?: [] as $dayDir) {
            $day = basename($dayDir);
            if (!preg_match(self::DAY_RE, $day) || $day >= $eventsCut) {
                continue;
            }
            $open = $this->openRuns();
            // Detalle de las ejecuciones (salvo runs.jsonl y las que sigan abiertas)
            $removed = false;
            foreach (glob($dayDir . '/*') ?: [] as $file) {
                $name = basename($file);
                if ($name === 'runs.jsonl' || $name === 'runs.jsonl.lock' || isset($open[substr($name, 0, 36)])) {
                    continue;
                }
                @unlink($file);
                $removed = true;
            }
            $done['events'] += $removed ? 1 : 0;
            if ($day < $runsCut) {
                $this->aggregate($day);
                @unlink($dayDir . '/runs.jsonl');
                @unlink($dayDir . '/runs.jsonl.lock');
                @rmdir($dayDir);
                $done['runs']++;
            }
        }
        foreach (glob($this->dir . '/refs/*.jsonl') ?: [] as $file) {
            if (basename($file, '.jsonl') < $eventsCut) {
                @unlink($file);
                $done['refs']++;
            }
        }
        $alertsCut = date(DATE_ATOM, time() - max(1, (int) ($this->config['alerts_days'] ?? 90)) * 86400);
        $this->updateAlerts(static function (array $all) use ($alertsCut, &$done): array {
            foreach ($all as $id => $a) {
                if (!empty($a['resolved_at']) && $a['resolved_at'] < $alertsCut) {
                    unset($all[$id]);
                    $done['alerts']++;
                }
            }
            return $all;
        });
        return $done;
    }

    /** Totales de un día a stats.json (antes de borrar su runs.jsonl). */
    private function aggregate(string $day): void
    {
        $runs = [];
        foreach ($this->readJsonl('days/' . $day . '/runs.jsonl') as $r) {
            if (isset($r['uuid'])) {
                $runs[$r['uuid']] = $r;
            }
        }
        $totals = [];
        foreach ($runs as $r) {
            $k = self::key((string) $r['site'], (string) $r['code']);
            $t = $totals[$k] ?? ['runs' => 0, 'ok' => 0, 'warning' => 0, 'error' => 0, 'items_ok' => 0, 'items_failed' => 0, 'duration_ms' => 0];
            $t['runs']++;
            if (isset($t[$r['status']])) {
                $t[$r['status']]++;
            }
            $t['items_ok'] += (int) $r['items_ok'];
            $t['items_failed'] += (int) $r['items_failed'];
            $t['duration_ms'] += (int) $r['duration_ms'];
            $totals[$k] = $t;
        }
        if ($totals) {
            $this->update('stats.json', static function (array $s) use ($day, $totals): array {
                $s[$day] = $totals;
                return $s;
            });
        }
    }

    // ------------------------------------------------------------------ utilidades

    /** Store::update creando antes la carpeta (la del día puede no existir aún). */
    private function update(string $name, \Closure $fn, mixed $default = []): mixed
    {
        Store::ensureDir(dirname($this->store->path($name)));
        return $this->store->update($name, $fn, $default);
    }

    /** @return list<array> */
    private function readJsonl(string $name): array
    {
        $file = $this->store->path($name);
        if (!is_file($file) || !($fh = fopen($file, 'rb'))) {
            return [];
        }
        $rows = [];
        while (($line = fgets($fh)) !== false) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        fclose($fh);
        return $rows;
    }

    private static function validUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 255) {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = (string) parse_url($url, PHP_URL_HOST);
        // http solo para pruebas en local
        return $scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true));
    }

    private static function slug(string $name, array $taken): string
    {
        $base = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name), '-'));
        $base = substr($base !== '' ? $base : 'web', 0, 40);
        $slug = $base;
        for ($i = 2; in_array($slug, $taken, true); $i++) {
            $slug = $base . '-' . $i;
        }
        return $slug;
    }
}
