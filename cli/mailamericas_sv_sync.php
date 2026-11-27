<?php
/**
 * Script CLI de sincronización periódica de eventos MailAmericas El Salvador (API v2)
 *
 * Uso:
 *   php cli/mailamericas_sv_sync.php [--provider=ID] [--limit=100]
 *
 * Propósito:
 *   Consultar en lote los eventos de rastreo de todos los pedidos activos enviados a
 *   MailAmericas El Salvador (vía GET https://tracking.mlasalvador.com/api/v2/events?tracking=...),
 *   homologar los 44 códigos oficiales (OC-1..AV-2), actualizar `pedidos.id_estado`,
 *   registrar historial + POD y disparar notificaciones al cliente/proveedor/administradores.
 *
 * Cron recomendado (cada 15 minutos):
 *   0,15,30,45 * * * * php /ruta/paquetemaster/cli/mailamericas_sv_sync.php >> /ruta/paquetemaster/logs/mailamericas_sv_sync.log 2>&1
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Este script solo puede ejecutarse desde CLI.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../services/MailAmericasSVSyncService.php';

$options    = getopt('', ['provider::', 'limit::']);
$idProvider = isset($options['provider']) ? (int)$options['provider'] : null;
$limit      = isset($options['limit']) ? max(1, min(500, (int)$options['limit'])) : 100;

echo '[' . date('Y-m-d H:i:s') . "] Iniciando sincronización de eventos MailAmericas El Salvador (API v2)...\n";

try {
    $db = (new Conexion())->conectar();
    $summary = MailAmericasSVSyncService::sincronizarOrdenesPendientes($db, $idProvider, $limit);

    echo sprintf(
        "[%s] Sincronización completada: proveedores=%d, órdenes=%d, eventos_nuevos=%d, estados_actualizados=%d, notificaciones=%d, errores=%d\n",
        date('Y-m-d H:i:s'),
        $summary['providers_checked'],
        $summary['orders_checked'],
        $summary['events_processed'],
        $summary['orders_updated'],
        $summary['notifications_sent'],
        count($summary['errors'])
    );

    if (!empty($summary['errors'])) {
        foreach ($summary['errors'] as $err) {
            fwrite(STDERR, "  [ERROR] {$err}\n");
        }
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Error fatal en sincronización MailAmericas SV: ' . $e->getMessage() . "\n");
    exit(1);
}
