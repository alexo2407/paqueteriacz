<?php
/**
 * Script CLI de conciliación y sincronización periódica de órdenes DovExpress Costa Rica
 *
 * Uso:
 *   php cli/dovexpress_sync.php [--provider=ID] [--limit=100]
 *
 * Propósito:
 *   Consultar vía GET /api/orders/reference/{reference} las órdenes activas enviadas
 *   a DovExpress que aún no están en estado final (3=Entregado, 7=Devuelto),
 *   homologar el código DOV, guardar eventos y PODs, y disparar notificaciones.
 *   Sirve de respaldo oficial porque DovExpress no reintenta webhooks fallidos.
 *
 * Cron recomendado (cada 15 minutos):
 *   0,15,30,45 * * * * php /ruta/paquetemaster/cli/dovexpress_sync.php >> /ruta/paquetemaster/logs/dovexpress_sync.log 2>&1
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Este script solo puede ejecutarse desde CLI.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';

$options    = getopt('', ['provider::', 'limit::']);
$idProvider = isset($options['provider']) ? (int)$options['provider'] : null;
$limit      = isset($options['limit']) ? max(1, min(500, (int)$options['limit'])) : 100;

echo '[' . date('Y-m-d H:i:s') . "] Iniciando conciliación de órdenes DovExpress Costa Rica...\n";

try {
    $db = (new Conexion())->conectar();
    $summary = DovExpressWebhookAndSyncService::sincronizarOrdenesPendientes($db, $idProvider, $limit);

    echo sprintf(
        "[%s] Conciliación completada: proveedores=%d, órdenes=%d, eventos_nuevos=%d, estados_actualizados=%d, notificaciones=%d, rate_limited=%s, errores=%d\n",
        date('Y-m-d H:i:s'),
        $summary['providers_checked'],
        $summary['orders_checked'],
        $summary['events_processed'],
        $summary['orders_updated'],
        $summary['notifications_sent'],
        !empty($summary['rate_limited']) ? 'SI' : 'NO',
        count($summary['errors'])
    );

    if (!empty($summary['errors'])) {
        foreach ($summary['errors'] as $err) {
            fwrite(STDERR, "  [ERROR] {$err}\n");
        }
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Error fatal en conciliación DovExpress: ' . $e->getMessage() . "\n");
    exit(1);
}
