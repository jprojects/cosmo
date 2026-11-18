<?php
declare(strict_types=1);

/**
 * Prueba de SyncLogger: simula una sincronización con registros correctos y fallidos (con datos personales, para
 * ver que llegan enmascarados) y la manda a Cosmo.
 *
 *   php test-sync.php --endpoint=https://cosmo.aficat.com/index.php/api/v1 --token=… [opciones]
 *
 *   --integration=demo_pedidos   código de la integración (se da de alta sola en Cosmo)
 *   --items=20                   registros
 *   --fail=3                     de ellos, con fallo (reintentables)
 *   --error                      termina con un error global (fail)
 *   --fatal                      termina con un error fatal sin finish() (lo cierra el shutdown)
 *   --heartbeat                  solo manda un heartbeat
 *   --ping                       solo comprueba la conexión y el token
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/SyncLogger.php';

$o = getopt('', ['endpoint:', 'token:', 'integration:', 'items:', 'fail:', 'error', 'fatal', 'heartbeat', 'ping']);
if (empty($o['endpoint']) || empty($o['token'])) {
    fwrite(STDERR, "Uso: php test-sync.php --endpoint=URL --token=TOKEN [--integration=demo_pedidos] [--items=20] [--fail=3] [--error|--fatal|--heartbeat|--ping]\n");
    exit(2);
}
$cfg = ['endpoint' => $o['endpoint'], 'token' => $o['token'], 'trigger' => 'manual', 'queue_file' => sys_get_temp_dir() . '/synclogger_test.jsonl'];
$code = $o['integration'] ?? 'demo_pedidos';

if (isset($o['ping'])) {
    $r = SyncLogger::ping($cfg);
    echo ($r['ok'] ? 'OK' : 'FALLO') . " ({$r['status']}): {$r['body']}\n";
    exit($r['ok'] ? 0 : 1);
}
if (isset($o['heartbeat'])) {
    echo SyncLogger::heartbeat($code, $cfg) ? "Heartbeat recibido\n" : "Heartbeat no recibido (mira el error_log)\n";
    exit(0);
}

$items = max(1, (int) ($o['items'] ?? 20));
$fail = min($items, max(0, (int) ($o['fail'] ?? 3)));
$failAt = $fail ? array_rand(array_flip(range(1, $items)), $fail) : [];
$failAt = array_flip((array) $failAt);

$log = SyncLogger::start($code, $cfg + ['meta' => ['test' => true]]);
echo 'Ejecución ' . $log->id() . "\n";
$log->info("Leídos $items pedidos pendientes");

for ($i = 1; $i <= $items; $i++) {
    $id = 1000 + $i;
    usleep(20000);
    $payload = ['pedido' => $id, 'cliente' => ['nombre' => 'Joan Garcia', 'email' => "client$id@exemple.cat", 'nif' => '12345678Z',
        'telefono' => '+34 600 000 000'], 'total' => round(mt_rand(1000, 90000) / 100, 2), 'api_key' => 'sk_live_123456789'];
    if (isset($failAt[$i])) {
        $log->item(false, "FactuSOL ha rechazado el pedido $id: cliente sin código de FactuSOL", [
            'local_ref' => $id,
            'http_status' => 422,
            'request' => $payload,
            'response' => '{"error":"CLIENTE_NO_EXISTE","detalle":"No existe el cliente con email client' . $id . '@exemple.cat","token":"abc123"}',
            'retryable' => true,
        ]);
    } else {
        $log->item(true, "Pedido $id sincronizado", ['local_ref' => $id, 'remote_ref' => sprintf('A-%s-%04d', date('Y'), $i)]);
    }
}

if (isset($o['fatal'])) {
    echo "Error fatal simulado: el shutdown cierra la ejecución con error\n";
    undefined_function_for_test();
}
if (isset($o['error'])) {
    $log->fail(new RuntimeException('FactuSOL no responde (timeout de 30 s)'));
    echo "Cerrada con error\n";
    exit(0);
}
$log->finish(['pedidos' => $items]);
echo "Cerrada: " . ($items - $fail) . " correctos y $fail con fallo\n";
