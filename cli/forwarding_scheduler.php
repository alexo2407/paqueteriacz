<?php
/**
 * Script CLI para despachar envíos programados por horarios de corte
 * (ej. DovExpress Costa Rica: 07:30 y 15:00 America/Costa_Rica).
 *
 * Uso:
 *   php cli/forwarding_scheduler.php [--limit=150] [--provider=ID] [--rule=ID] [--throttle-ms=150] [--dry-run]
 *
 * Propósito:
 *   Busca registros en `forwarding_log` con `status = 'scheduled'` y
 *   `scheduled_dispatch_at <= UTC_TIMESTAMP()`, valida que el pedido siga activo,
 *   que la regla/proveedor sigan habilitados y que no haya sido enviado antes,
 *   y los despacha respetando el límite de tasa del proveedor.
 *
 * Cron recomendado (cada 5 minutos — o cada minuto si usas cortes fuera de múltiplos de 5):
 *   *\/5 * * * * /usr/bin/php /ruta/paquetemaster/cli/forwarding_scheduler.php --limit=150 >> /ruta/paquetemaster/logs/forwarding_scheduler.log 2>&1
 *   * * * * * /usr/bin/php /ruta/paquetemaster/cli/forwarding_scheduler.php --limit=150 >> /ruta/paquetemaster/logs/forwarding_scheduler.log 2>&1
 *
 * Nota: También se invoca automáticamente desde `cli/logistics_worker.php` (cada ~30 s)
 *       protegido con GET_LOCK de MySQL, por lo que no hay riesgo de doble ejecución.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Este script solo puede ejecutarse desde CLI.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../services/ForwardingScheduleService.php';

$options = getopt('', ['limit::', 'provider::', 'rule::', 'throttle-ms::', 'dry-run']);

$runOpts = [
    'limit'       => isset($options['limit']) ? max(1, min(500, (int)$options['limit'])) : 150,
    'id_provider' => isset($options['provider']) ? (int)$options['provider'] : null,
    'id_rule'     => isset($options['rule']) ? (int)$options['rule'] : null,
    'throttle_ms' => isset($options['throttle-ms']) ? max(0, min(5000, (int)$options['throttle-ms'])) : 150,
    'dry_run'     => array_key_exists('dry-run', $options),
];

echo '[' . date('Y-m-d H:i:s') . '] Iniciando programador de cortes de forwarding'
    . ($runOpts['dry_run'] ? ' (DRY-RUN)' : '') . "...\n";

try {
    $db = (new Conexion())->conectar();
    $summary = ForwardingScheduleService::procesarCortesVencidos($db, $runOpts);

    if (!empty($summary['locked'])) {
        echo '[' . date('Y-m-d H:i:s') . '] ' . ($summary['message'] ?? 'Bloqueado por otra ejecución.') . "\n";
        exit(0);
    }

    if (!empty($runOpts['dry_run'])) {
        echo '[' . date('Y-m-d H:i:s') . '] ' . ($summary['message'] ?? '') . "\n";
        foreach ($summary['preview'] as $item) {
            echo sprintf(
                "  - Log #%d | Pedido #%s (%d) | %s | Corte: %s (UTC: %s)\n",
                $item['log_id'],
                $item['numero_orden'],
                $item['id_pedido'],
                $item['provider'],
                $item['scheduled_local_label'],
                $item['scheduled_dispatch_at']
            );
        }
        exit(0);
    }

    echo '[' . date('Y-m-d H:i:s') . '] ' . ($summary['message'] ?? 'Completado.') . "\n";

    if (!empty($summary['errors'])) {
        foreach ($summary['errors'] as $err) {
            fwrite(STDERR, "  [ERROR] {$err}\n");
        }
    }

    exit(!empty($summary['success']) ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Error fatal en forwarding_scheduler: ' . $e->getMessage() . "\n");
    exit(1);
}
