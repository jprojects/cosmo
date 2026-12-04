<?php
declare(strict_types=1);

/**
 * SyncPanelResync — endpoint de la web para que Cosmo relance una sincronización (o reintente unos registros).
 * PHP 8.1+, sin dependencias. Cosmo firma cada petición con el secreto HMAC de la web:
 *
 *   POST /sync-panel/resync
 *   X-SP-Timestamp: 1763460000                         (±5 minutos)
 *   X-SP-Signature: hex(HMAC_SHA256(timestamp + body, secreto))
 *   {"integration": "factusol_pedidos", "local_refs": ["1234", "1240"] | null, "dry": false}
 *
 * Con la firma correcta responde 202, cierra la conexión y entonces llama a $run (que tiene que lanzar la
 * sincronización con trigger 'panel'). Con dry = true solo comprueba la firma («Probar conexión» del panel).
 *
 *   // sync-panel/resync.php (o una tarea de un componente de Joomla, o una vista del framework de AFI)
 *   require_once __DIR__ . '/SyncPanelResync.php';
 *   SyncPanelResync::handle('SECRETO_HMAC_DE_LA_WEB', function (string $integration, ?array $refs): void {
 *       match ($integration) {
 *           'factusol_pedidos' => (new SincronizacionFactusol())->run(trigger: 'panel', soloPedidos: $refs),
 *           'cm_usuarios'      => (new SincronizacionCampaignMonitor())->run(trigger: 'panel', soloUsuarios: $refs),
 *       };
 *   }, ['factusol_pedidos', 'cm_usuarios']);
 *
 * Guarda el secreto fuera del repositorio (p. ej. en la configuración local de la web).
 */
final class SyncPanelResync
{
    public const TOLERANCE = 300;

    /**
     * @param callable(string $integration, ?list<string> $localRefs): void $run
     * @param list<string>|null $allowed integraciones que se pueden relanzar (null: cualquiera; mejor ponerlas)
     */
    public static function handle(string $secret, callable $run, ?array $allowed = null): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::respond(405, ['ok' => false, 'error' => 'Solo POST']);
            return;
        }
        if (strlen($secret) < 32) {
            self::respond(500, ['ok' => false, 'error' => 'Secreto HMAC no configurado']);
            return;
        }
        $body = (string) file_get_contents('php://input', false, null, 0, 65536);
        $ts = (string) ($_SERVER['HTTP_X_SP_TIMESTAMP'] ?? '');
        $sig = strtolower((string) ($_SERVER['HTTP_X_SP_SIGNATURE'] ?? ''));
        if (!self::verify($secret, $ts, $sig, $body)) {
            self::respond(401, ['ok' => false, 'error' => 'Firma no válida o caducada (revisa el secreto y la hora del servidor)']);
            return;
        }
        $data = json_decode($body, true);
        $integration = is_array($data) ? (string) ($data['integration'] ?? '') : '';
        if (!preg_match('/^[a-z0-9_][a-z0-9_.-]{0,79}$/', $integration)) {
            self::respond(422, ['ok' => false, 'error' => 'integration no válida']);
            return;
        }
        if (!empty($data['dry'])) {
            self::respond(200, ['ok' => true, 'dry' => true, 'message' => 'La web responde y la firma es correcta']);
            return;
        }
        if ($allowed !== null && !in_array($integration, $allowed, true)) {
            self::respond(404, ['ok' => false, 'error' => "Esta web no relanza «{$integration}»"]);
            return;
        }
        $refs = null;
        if (isset($data['local_refs']) && is_array($data['local_refs'])) {
            $refs = array_values(array_unique(array_filter(array_map(
                static fn ($r) => is_scalar($r) ? mb_substr(trim((string) $r), 0, 120) : '',
                array_slice($data['local_refs'], 0, 1000)
            ), static fn ($r) => $r !== '')));
        }

        // Responder ya y seguir trabajando: Cosmo no espera a que acabe
        ignore_user_abort(true);
        @set_time_limit(0);
        self::respond(202, ['ok' => true, 'message' => $refs ? 'Reintentando ' . count($refs) . ' registros' : 'Sincronización relanzada'], true);
        try {
            $run($integration, $refs);
        } catch (\Throwable $e) {
            error_log('SyncPanelResync: ' . $integration . ': ' . $e->getMessage());
        }
    }

    public static function verify(string $secret, string $timestamp, string $signature, string $body): bool
    {
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::TOLERANCE || !preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $timestamp . $body, $secret), $signature);
    }

    private static function respond(int $status, array $data, bool $close = false): void
    {
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if ($close) {
            header('Connection: close');
            header('Content-Length: ' . strlen($json));
        }
        echo $json;
        if ($close) {
            flush();
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
        }
    }
}
