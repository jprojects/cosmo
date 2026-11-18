<?php
declare(strict_types=1);

namespace Cosmo\Controllers;

use Cosmo\Core\App;
use Cosmo\Core\HttpException;
use Cosmo\Core\Log;

/**
 * API de ingesta de las sincronizaciones, para client/SyncLogger.php. Sin sesión ni CSRF: token de la web en
 * «Authorization: Bearer …». Rutas (cualquiera de las tres formas):
 *
 *   index.php/api/v1/{ruta}   ·   /api/v1/{ruta} (con el .htaccess de public/)   ·   index.php?r=sync-api&p={ruta}
 *
 *   GET  ping           comprobar la conexión y el token
 *   POST runs/start     abre una ejecución (idempotente por run_uuid)
 *   POST runs/events    lote de eventos (máx. 500)
 *   POST runs/finish    cierra la ejecución (la crea si se perdió el start)
 *   POST heartbeat      «estoy vivo» sin ejecución
 *
 * Respuestas: {"ok": true, …} o {"ok": false, "error": "…"} con el código HTTP. 401 token, 413 tamaño, 422 datos,
 * 429 límite por minuto (con Retry-After). SyncLogger guarda en su cola y reenvía lo que falla con 429 o 5xx.
 */
final class SyncApiController
{
    private const ROUTES = [
        'ping' => ['GET', null],
        'runs/start' => ['POST', 'start'],
        'runs/events' => ['POST', 'events'],
        'runs/finish' => ['POST', 'finish'],
        'heartbeat' => ['POST', 'heartbeat'],
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function handle(string $path): void
    {
        try {
            $path = trim($path, '/');
            [$method, $action] = self::ROUTES[$path] ?? throw new HttpException(404, 'Ruta desconocida');
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
                throw new HttpException(405, "Esta ruta va por $method");
            }
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            if (!$https && !$this->local() && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
                throw new HttpException(403, 'Solo por HTTPS');
            }
            $store = $this->app->syncStore();
            $site = $store->siteByToken(self::token());
            if ($site === null || !$site['active']) {
                Log::warning('Sync API: token no válido', ['ip' => $this->app->clientIp(), 'path' => $path]);
                throw new HttpException(401, $site === null ? 'Token no válido' : 'Web desactivada en Cosmo');
            }
            if (!$store->hit($site['id'], (int) ($this->app->config['sync']['rate_limit'] ?? 120))) {
                header('Retry-After: 60');
                throw new HttpException(429, 'Demasiadas peticiones; prueba dentro de un minuto');
            }
            if ($action === null) {
                $this->app->json(['ok' => true, 'site' => $site['name'], 'time' => date(DATE_ATOM)]);
                return;
            }
            $this->app->json($this->app->syncIngest()->$action($site, $this->body()));
        } catch (HttpException $e) {
            $this->app->json(['ok' => false, 'error' => $e->getMessage() ?: 'Error ' . $e->status], $e->status);
        } catch (\Throwable $e) {
            Log::error('Sync API: ' . $e->getMessage(), ['path' => $path, 'exception' => $e]);
            $this->app->json(['ok' => false, 'error' => !empty($this->app->config['debug']) ? $e->getMessage() : 'Error interno de Cosmo'], 500);
        }
    }

    private function body(): array
    {
        $max = (int) ($this->app->config['sync']['max_payload'] ?? 1048576);
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) {
            throw new HttpException(413, 'Como mucho ' . intdiv($max, 1024) . ' KB por petición');
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, $max + 1);
        if (strlen($raw) > $max) {
            throw new HttpException(413, 'Como mucho ' . intdiv($max, 1024) . ' KB por petición');
        }
        $data = json_decode($raw, true, 32);
        if (!is_array($data)) {
            throw new HttpException(400, 'El cuerpo tiene que ser JSON');
        }
        return $data;
    }

    private static function token(): string
    {
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m)) {
            return $m[1];
        }
        return trim((string) ($_SERVER['HTTP_X_SP_TOKEN'] ?? ''));
    }

    /** http solo para pruebas en local */
    private function local(): bool
    {
        return in_array($this->app->clientIp(), ['127.0.0.1', '::1'], true);
    }
}
