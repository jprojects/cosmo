<?php
declare(strict_types=1);

/**
 * SyncLogger — informa a Cosmo (panel de sincronizaciones de AFI) de cada ejecución de una sincronización y de cada
 * registro que falla. PHP 8.1+, cURL y nada más (un solo fichero, sin Composer).
 *
 * NUNCA rompe la sincronización real: no lanza excepciones, los envíos tienen un tiempo límite corto y, si Cosmo no
 * responde, lo guarda en una cola local (JSONL) que se reenvía al empezar la siguiente ejecución.
 *
 *   require_once __DIR__ . '/SyncLogger.php';
 *
 *   $log = SyncLogger::start('factusol_pedidos', [
 *       'endpoint' => 'https://cosmo.aficat.com/index.php/api/v1',
 *       'token'    => 'TOKEN_DE_ESTA_WEB',
 *       'trigger'  => 'cron',            // cron | manual | webhook | panel
 *   ]);
 *   foreach ($pedidos as $p) {
 *       try {
 *           $res = $factusol->crearFactura($p);
 *           $log->item(true, "Pedido {$p->id} sincronizado", ['local_ref' => $p->id, 'remote_ref' => $res->codigo]);
 *       } catch (Throwable $e) {
 *           $log->item(false, $e->getMessage(), ['local_ref' => $p->id, 'http_status' => $e->getCode() ?: null,
 *               'request' => $payload ?? null, 'response' => $respuesta ?? null, 'retryable' => true]);
 *       }
 *   }
 *   $log->finish();                  // estado: ok / warning (algún registro con fallo)
 *   // $log->fail($e);                // error global que aborta la sincronización
 *
 * Contexto de item() y event(): local_ref, remote_ref, http_status, request, response (texto, array u objeto: se
 * enmascaran y recortan), retryable (se puede reintentar desde el panel).
 *
 * Opciones: endpoint, token, trigger, timeout (3 s), connect_timeout (2 s), batch (100 eventos por envío),
 * queue_file (cola local), queue_max_bytes (5 MB), verify_ssl (true), enabled (true), meta (array para la ejecución).
 */
final class SyncLogger
{
    public const VERSION = '1.0.0';

    private const MASK_KEYS = ['email', 'mail', 'correo', 'telefono', 'teléfono', 'phone', 'movil', 'móvil', 'mobile', 'tel',
        'nif', 'dni', 'cif', 'nie', 'vat', 'iban', 'bic', 'swift', 'ccc', 'card', 'tarjeta', 'cvv', 'pan',
        'password', 'pass', 'passwd', 'pwd', 'contrasena', 'contraseña', 'token', 'api_key', 'apikey', 'authorization',
        'cookie', 'secret', 'client_secret', 'access_token', 'refresh_token'];
    private const MASK_KEY_PARTS = ['password', 'passwd', 'secret', 'token', 'apikey', 'api_key', 'api-key', 'email', 'iban', 'telefono', 'phone'];
    private const MASK = '***';
    private const MAX_EXCERPT = 4000;
    private const MAX_EVENTS_PER_REQUEST = 500;
    private const MAX_BODY = 900_000;
    private const QUEUE_MAX_AGE = 7 * 86400;
    private const QUEUE_FLUSH_SECONDS = 10;

    private array $cfg;
    private bool $enabled;
    private string $runUuid;
    private float $t0;
    /** @var list<array> */
    private array $buffer = [];
    private int $ok = 0;
    private int $failed = 0;
    private bool $finished = false;
    /** Cosmo no ha respondido en esta ejecución: lo siguiente va directo a la cola, sin esperar otro timeout */
    private bool $panelDown = false;

    public static function start(string $integration, array $cfg): self
    {
        return new self($integration, $cfg);
    }

    /** «Estoy vivo» de un proceso largo o un daemon, sin ejecución. @return bool si Cosmo lo ha recibido */
    public static function heartbeat(string $integration, array $cfg): bool
    {
        try {
            $self = new self($integration, ['enabled' => false] + $cfg);
            $self->enabled = self::canRun($integration, $cfg);
            return $self->enabled && $self->post('heartbeat', ['integration' => $integration]) === 'ok';
        } catch (\Throwable) {
            return false;
        }
    }

    /** Comprueba la conexión y el token. @return array{ok:bool,status:int,body:string} */
    public static function ping(array $cfg): array
    {
        try {
            $self = new self('ping', ['enabled' => false] + $cfg);
            [$status, $body] = $self->request('GET', 'ping', null);
            return ['ok' => $status === 200, 'status' => $status, 'body' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => $e->getMessage()];
        }
    }

    private function __construct(private readonly string $integration, array $cfg)
    {
        $this->cfg = $cfg + [
            'endpoint' => '',
            'token' => '',
            'trigger' => 'cron',
            'timeout' => 3,
            'connect_timeout' => 2,
            'batch' => 100,
            'queue_file' => null,
            'queue_max_bytes' => 5 * 1024 * 1024,
            'verify_ssl' => true,
            'enabled' => true,
            'meta' => [],
        ];
        $this->cfg['queue_file'] ??= sys_get_temp_dir() . '/synclogger_' . substr(sha1($this->cfg['endpoint'] . '|' . $this->cfg['token']), 0, 12) . '.jsonl';
        $this->runUuid = self::uuid();
        $this->t0 = microtime(true);
        $this->enabled = !empty($this->cfg['enabled']) && self::canRun($integration, $this->cfg);
        if (!$this->enabled) {
            // Desactivado o mal configurado: todo lo demás no hace nada
            $this->finished = true;
            return;
        }
        try {
            $this->flushQueue();
            $this->post('runs/start', [
                'run_uuid' => $this->runUuid,
                'integration' => $integration,
                'trigger' => (string) $this->cfg['trigger'],
                'started_at' => self::now(),
                'meta' => array_merge(['host' => gethostname() ?: null, 'php' => PHP_VERSION, 'logger' => self::VERSION], (array) $this->cfg['meta']),
            ]);
        } catch (\Throwable $e) {
            self::warn('no se pudo abrir la ejecución: ' . $e->getMessage());
        }
        register_shutdown_function([$this, 'onShutdown']);
    }

    public function id(): string
    {
        return $this->runUuid;
    }

    /** Un registro sincronizado (true) o fallido (false). */
    public function item(bool $success, string $message, array $ctx = []): void
    {
        if ($this->finished) {
            return;
        }
        $success ? $this->ok++ : $this->failed++;
        // Los correctos sin referencia solo cuentan: Cosmo no guarda su detalle
        if ($success && !isset($ctx['local_ref']) && !isset($ctx['remote_ref'])) {
            return;
        }
        $this->push($success ? 'info' : 'error', $message, $ctx, $success);
    }

    /** Evento libre (no cuenta como registro): debug, info, warning o error. */
    public function event(string $level, string $message, array $ctx = []): void
    {
        if (!$this->finished) {
            $this->push(in_array($level, ['debug', 'info', 'warning', 'error'], true) ? $level : 'info', $message, $ctx, null);
        }
    }

    public function info(string $message, array $ctx = []): void
    {
        $this->event('info', $message, $ctx);
    }

    public function warning(string $message, array $ctx = []): void
    {
        $this->event('warning', $message, $ctx);
    }

    /** Cierra la ejecución: ok, o warning si algún registro ha fallado. */
    public function finish(array $meta = []): void
    {
        $this->close(null, $meta);
    }

    /** Cierra la ejecución con error (un fallo global que la aborta). */
    public function fail(\Throwable|string $error, array $meta = []): void
    {
        $this->close($error instanceof \Throwable
            ? $error->getMessage() . ' (' . $error::class . ', ' . basename($error->getFile()) . ':' . $error->getLine() . ')'
            : $error, $meta);
    }

    /** @internal si el script acaba sin finish() (exit, error fatal…), la ejecución se cierra con error */
    public function onShutdown(): void
    {
        if ($this->finished) {
            return;
        }
        $err = error_get_last();
        $fatal = $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
        // Solo la primera línea, sin la ruta del servidor ni la traza
        $message = $fatal ? (string) preg_replace('~ in /\S+:\d+$~', '', strtok((string) $err['message'], "\n")) : '';
        $this->close($fatal
            ? 'Error fatal: ' . $message . ' (' . basename((string) $err['file']) . ':' . $err['line'] . ')'
            : 'El script ha terminado sin finish()', []);
    }

    // ------------------------------------------------------------------ interno

    private function push(string $level, string $message, array $ctx, ?bool $item): void
    {
        try {
            $this->buffer[] = [
                'level' => $level,
                'item' => $item,
                'message' => self::cut(self::maskText($message), 500),
                'local_ref' => self::ref($ctx['local_ref'] ?? null),
                'remote_ref' => self::ref($ctx['remote_ref'] ?? null),
                'http_status' => isset($ctx['http_status']) && is_numeric($ctx['http_status']) ? (int) $ctx['http_status'] : null,
                'request_excerpt' => self::excerpt($ctx['request'] ?? null),
                'response_excerpt' => self::excerpt($ctx['response'] ?? null),
                'retryable' => !empty($ctx['retryable']),
                'created_at' => self::now(),
            ];
            if (count($this->buffer) >= max(1, min(self::MAX_EVENTS_PER_REQUEST, (int) $this->cfg['batch']))) {
                $this->flushEvents();
            }
        } catch (\Throwable $e) {
            self::warn('evento descartado: ' . $e->getMessage());
        }
    }

    private function close(?string $error, array $meta): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        try {
            $this->flushEvents();
            $this->post('runs/finish', [
                'run_uuid' => $this->runUuid,
                'integration' => $this->integration,
                'trigger' => (string) $this->cfg['trigger'],
                'status' => $error !== null ? 'error' : ($this->failed > 0 ? 'warning' : 'ok'),
                'finished_at' => self::now(),
                'duration_ms' => (int) round((microtime(true) - $this->t0) * 1000),
                'items_ok' => $this->ok,
                'items_failed' => $this->failed,
                'items_total' => $this->ok + $this->failed,
                'error_message' => $error !== null ? self::cut(self::maskText($error), 2000) : null,
                'meta' => $meta ? self::mask($meta) : null,
            ]);
        } catch (\Throwable $e) {
            self::warn('no se pudo cerrar la ejecución: ' . $e->getMessage());
        }
    }

    /** Envía el buffer en lotes que quepan en una petición. */
    private function flushEvents(): void
    {
        while ($this->buffer) {
            $n = min(count($this->buffer), self::MAX_EVENTS_PER_REQUEST);
            do {
                $batch = array_slice($this->buffer, 0, $n);
                $body = ['run_uuid' => $this->runUuid, 'integration' => $this->integration, 'trigger' => (string) $this->cfg['trigger'], 'events' => $batch];
                $size = strlen((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                if ($size <= self::MAX_BODY || $n === 1) {
                    break;
                }
                $n = intdiv($n, 2);
            } while (true);
            $this->buffer = array_slice($this->buffer, $n);
            $this->post('runs/events', $body);
        }
    }

    /**
     * Envía (o encola si Cosmo no responde). @return 'ok'|'queued'|'dropped'
     */
    private function post(string $path, array $body): string
    {
        if (!$this->enabled) {
            return 'dropped';
        }
        if ($this->panelDown) {
            $this->enqueue($path, $body);
            return 'queued';
        }
        $result = $this->deliver($path, $body);
        if ($result === 'retry') {
            $this->panelDown = true;
            $this->enqueue($path, $body);
            return 'queued';
        }
        return $result;
    }

    /** @return 'ok'|'retry'|'dropped' retry: sin conexión, 429 o 5xx; dropped: Cosmo lo rechaza (4xx), no tiene sentido repetirlo */
    private function deliver(string $path, array $body): string
    {
        try {
            [$status, $response] = $this->request('POST', $path, $body);
        } catch (\Throwable $e) {
            return 'retry';
        }
        if ($status >= 200 && $status < 300) {
            return 'ok';
        }
        if ($status === 0 || $status === 429 || $status >= 500) {
            return 'retry';
        }
        self::warn("Cosmo ha rechazado $path ($status): " . self::cut($response, 300));
        return 'dropped';
    }

    /** @return array{0:int,1:string} */
    private function request(string $method, string $path, ?array $body): array
    {
        $endpoint = (string) $this->cfg['endpoint'];
        // index.php?r=sync-api&p=  o  …/api/v1
        $url = str_contains($endpoint, '?') ? $endpoint . rawurlencode($path) : rtrim($endpoint, '/') . '/' . $path;
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(1, (int) $this->cfg['timeout']),
            CURLOPT_CONNECTTIMEOUT => max(1, (int) $this->cfg['connect_timeout']),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => (bool) $this->cfg['verify_ssl'],
            CURLOPT_SSL_VERIFYHOST => $this->cfg['verify_ssl'] ? 2 : 0,
            CURLOPT_USERAGENT => 'SyncLogger/' . self::VERSION,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $this->cfg['token'],
                'X-SP-Token: ' . $this->cfg['token'],
            ],
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $status = $response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, is_string($response) ? $response : ''];
    }

    private function enqueue(string $path, array $body): void
    {
        $file = (string) $this->cfg['queue_file'];
        clearstatcache(true, $file);
        if (is_file($file) && filesize($file) > (int) $this->cfg['queue_max_bytes']) {
            self::warn('cola llena (' . $file . '): se descarta un envío');
            return;
        }
        $line = json_encode(['path' => $path, 'body' => $body, 'at' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false || @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            self::warn('no se puede escribir la cola ' . $file);
        }
    }

    /**
     * Reenvía la cola de ejecuciones anteriores, en orden. Se para al primer fallo de conexión (Cosmo sigue caído) y
     * reescribe solo lo que queda; lo que Cosmo rechaza (4xx) y lo de más de 7 días se descarta.
     */
    private function flushQueue(): void
    {
        $file = (string) $this->cfg['queue_file'];
        if (!is_file($file) || filesize($file) === 0) {
            return;
        }
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return;
        }
        // Otro proceso la está vaciando: no esperar
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return;
        }
        try {
            $lines = [];
            while (($line = fgets($fh)) !== false) {
                if (trim($line) !== '') {
                    $lines[] = $line;
                }
            }
            $keep = [];
            $deadline = microtime(true) + self::QUEUE_FLUSH_SECONDS;
            $stopped = false;
            foreach ($lines as $line) {
                if ($stopped || microtime(true) > $deadline) {
                    $keep[] = $line;
                    continue;
                }
                $item = json_decode($line, true);
                if (!is_array($item) || !isset($item['path'], $item['body']) || (int) ($item['at'] ?? 0) < time() - self::QUEUE_MAX_AGE) {
                    continue;
                }
                if ($this->deliver((string) $item['path'], (array) $item['body']) === 'retry') {
                    $keep[] = $line;
                    $stopped = true;
                    $this->panelDown = true;
                }
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, implode('', $keep));
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    // ------------------------------------------------------------------ enmascarado y formato

    private static function excerpt(mixed $data): ?string
    {
        if ($data === null || $data === '') {
            return null;
        }
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : $data;
        } elseif (is_object($data)) {
            $data = json_decode((string) json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR), true) ?? (array) $data;
        }
        if (is_array($data)) {
            $data = (string) json_encode(self::mask($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } elseif (is_scalar($data)) {
            $data = self::maskText((string) $data);
        } else {
            return null;
        }
        return self::cut($data, self::MAX_EXCERPT);
    }

    private static function mask(array $a, int $depth = 0): array
    {
        foreach ($a as $k => $v) {
            if (is_string($k) && self::sensitiveKey($k)) {
                $a[$k] = self::MASK;
            } elseif (is_array($v) || is_object($v)) {
                $a[$k] = $depth > 20 ? self::MASK : self::mask((array) $v, $depth + 1);
            } elseif (is_string($v)) {
                $a[$k] = self::maskText($v);
            }
        }
        return $a;
    }

    private static function sensitiveKey(string $key): bool
    {
        $k = function_exists('mb_strtolower') ? mb_strtolower($key) : strtolower($key);
        if (in_array($k, self::MASK_KEYS, true)) {
            return true;
        }
        foreach (self::MASK_KEY_PARTS as $part) {
            if (str_contains($k, $part)) {
                return true;
            }
        }
        return false;
    }

    /** Correos, IBAN, «Bearer …», password=…, <password>…</password> y tarjetas (Luhn) dentro de texto libre. */
    private static function maskText(string $s): string
    {
        $s = (string) preg_replace([
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
            '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}(?:[ ]?[A-Z0-9]{1,4})?\b/',
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i',
            '/\b((?:[a-z_-]*)(?:password|passwd|pwd|secret|token|api_?key)[a-z_-]*)(\s*[=:]\s*"?)[^"&\s,<}]+/i',
            '/<((?:[a-z_:-]*)(?:password|passwd|secret|token|apikey|api_key|email|nif|dni|iban|telefono|phone)[a-z_-]*)>[^<]*<\/\1>/i',
        ], [self::MASK . '@' . self::MASK, self::MASK, '$1 ' . self::MASK, '$1$2' . self::MASK, '<$1>' . self::MASK . '</$1>'], $s);
        return (string) preg_replace_callback('/\b\d(?:[ -]?\d){12,18}\b/', static function (array $m): string {
            $digits = (string) preg_replace('/\D/', '', $m[0]);
            $sum = 0;
            for ($i = strlen($digits) - 1, $alt = false; $i >= 0; $i--, $alt = !$alt) {
                $n = (int) $digits[$i];
                $sum += $alt ? ($n * 2 > 9 ? $n * 2 - 9 : $n * 2) : $n;
            }
            return $sum % 10 === 0 ? self::MASK : $m[0];
        }, $s);
    }

    private static function ref(mixed $v): ?string
    {
        if ($v === null || $v === '' || !is_scalar($v)) {
            return null;
        }
        return self::cut(trim((string) $v), 120);
    }

    private static function cut(string $s, int $max): string
    {
        if (strlen($s) <= $max) {
            return $s;
        }
        return function_exists('mb_strcut') ? mb_strcut($s, 0, $max, 'UTF-8') . '…' : substr($s, 0, $max) . '…';
    }

    private static function canRun(string $integration, array $cfg): bool
    {
        if (!extension_loaded('curl')) {
            self::warn('falta la extensión curl: no se informa a Cosmo');
            return false;
        }
        if (empty($cfg['endpoint']) || empty($cfg['token'])) {
            self::warn('faltan endpoint o token: no se informa a Cosmo');
            return false;
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,79}$/', $integration)) {
            self::warn("código de integración no válido ($integration): a-z, 0-9, _ . - (máx. 80)");
            return false;
        }
        return true;
    }

    private static function warn(string $message): void
    {
        error_log('SyncLogger: ' . $message);
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.vP');
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
