<?php
/**
 * MailAmericasSVSyncService
 *
 * Servicio de sincronización y conciliación de eventos de rastreo (API v2) para
 * MailAmericas El Salvador (`mailamericas_sv`).
 *
 * Responsabilidades:
 *  1. Consultar eventos en lote vía GET https://tracking.mlasalvador.com/api/v2/events?tracking=T1,T2,...&access_token=...
 *  2. Homologar los 44 códigos oficiales de MailAmericas (OC-1, WH-*, TD-*, AR-*, AD-*, RC-*, LM-*, PF-*, PD-1, AV-*)
 *     contra `forwarding_status_mapping` (`provider_slug = 'mailamericas_sv'`).
 *  3. Registrar auditoría de eventos (incluyendo `delivery_proof` / POD) en `forwarding_webhook_events` sin duplicar.
 *  4. Actualizar `pedidos.id_estado` con bloqueo transaccional (`FOR UPDATE`), registrar `pedidos_historial_estados`
 *     con prefijo `MailAmericasSV [sync] → ...` y registrar `AuditoriaModel`.
 *  5. Disparar `LogisticaNotifHelper::notificarPedido($idPedido, ACCION_ESTADO_CAMBIADO, $estadoNombre)`
 *     para notificar al usuario/cliente dueño de la regla, al proveedor y a los administradores.
 */

require_once __DIR__ . '/providers/MailAmericasSVProvider.php';
require_once __DIR__ . '/../modelo/forwarding.php';
require_once __DIR__ . '/../modelo/auditoria.php';
require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';

class MailAmericasSVSyncService
{
    /** Estados internos finales que no se vuelven a consultar salvo sincronización manual puntual */
    private const FINAL_INTERNAL_STATES = [3, 6, 7];

    /** Tamaño de lote de tracking numbers por petición GET /api/v2/events */
    private const BATCH_SIZE = 50;

    /**
     * Sincroniza en lote todas las órdenes activas enviadas a MailAmericas El Salvador.
     *
     * @param PDO           $db
     * @param int|null      $idProviderFilter ID de proveedor específico (opcional)
     * @param int           $maxOrders        Máximo de órdenes a consultar en esta ejecución
     * @param callable|null $httpClientFactory Factory opcional para inyectar cliente HTTP en pruebas
     * @return array Resumen detallado de la sincronización
     */
    public static function sincronizarOrdenesPendientes(
        PDO $db,
        ?int $idProviderFilter = null,
        int $maxOrders = 100,
        ?callable $httpClientFactory = null
    ): array {
        $summary = [
            'providers_checked' => 0,
            'orders_checked'    => 0,
            'events_processed'  => 0,
            'orders_updated'    => 0,
            'notifications_sent'=> 0,
            'errors'            => [],
            'details'           => [],
        ];

        $sqlProv = "SELECT * FROM forwarding_providers WHERE (slug = 'mailamericas_sv' OR slug LIKE '%mailamericas%') AND activo = 1";
        $paramsProv = [];
        if ($idProviderFilter !== null && $idProviderFilter > 0) {
            $sqlProv .= " AND id = :id_prov";
            $paramsProv[':id_prov'] = $idProviderFilter;
        }
        $stProv = $db->prepare($sqlProv);
        $stProv->execute($paramsProv);
        $providers = $stProv->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (empty($providers)) {
            return $summary;
        }

        // Asegurar que la homologación oficial de 44 códigos exista
        $statusMap = self::cargarMapaEstados($db, 'mailamericas_sv');
        if (empty($statusMap)) {
            ForwardingModel::sembrarEstadosMailAmericasSV('mailamericas_sv');
            $statusMap = self::cargarMapaEstados($db, 'mailamericas_sv');
        }

        $finalPlaceholders = implode(',', self::FINAL_INTERNAL_STATES);

        foreach ($providers as $provRow) {
            $summary['providers_checked']++;
            $idProvider = (int)$provRow['id'];

            try {
                $provider = new MailAmericasSVProvider($provRow);
                if ($httpClientFactory !== null) {
                    $provider->setHttpClient($httpClientFactory($provRow));
                }
            } catch (Exception $e) {
                $summary['errors'][] = "Proveedor #{$idProvider}: " . $e->getMessage();
                continue;
            }

            // Buscar pedidos enviados exitosamente a este proveedor cuyo estado interno no sea final
            // Nota: se consultan p.numero_traking y fl.external_order_id por separado para evitar
            // errores de mezcla de collations (SQLSTATE 1267) entre tablas pedidos y forwarding_log.
            $limitSql = max(1, min(500, $maxOrders));
            $stOrd = $db->prepare("
                SELECT p.id AS id_pedido,
                       p.numero_orden,
                       p.id_estado,
                       p.numero_traking,
                       SUBSTRING_INDEX(GROUP_CONCAT(fl.external_order_id ORDER BY fl.id DESC SEPARATOR '||'), '||', 1) AS external_order_id
                FROM forwarding_log fl
                INNER JOIN pedidos p ON p.id = fl.id_pedido
                WHERE fl.id_provider = :id_provider
                  AND fl.status = 'success'
                  AND (
                      (p.numero_traking IS NOT NULL AND TRIM(p.numero_traking) <> '')
                      OR (fl.external_order_id IS NOT NULL AND TRIM(fl.external_order_id) <> '')
                  )
                  AND p.id_estado NOT IN ({$finalPlaceholders})
                GROUP BY p.id
                ORDER BY MAX(fl.id) DESC
                LIMIT {$limitSql}
            ");
            $stOrd->execute([':id_provider' => $idProvider]);
            $orders = $stOrd->fetchAll(PDO::FETCH_ASSOC) ?: [];

            if (empty($orders)) {
                continue;
            }

            // Mapear tracking -> pedido
            $byTracking = [];
            foreach ($orders as $ord) {
                $trk = trim((string)($ord['numero_traking'] ?? ''));
                if ($trk === '') {
                    $trk = trim((string)($ord['external_order_id'] ?? ''));
                }
                if ($trk !== '') {
                    $ord['tracking_number'] = $trk;
                    $byTracking[$trk] = $ord;
                }
            }

            $chunks = array_chunk(array_keys($byTracking), self::BATCH_SIZE);
            foreach ($chunks as $chunkTrackings) {
                try {
                    $batchRes = $provider->getEventsBatch($chunkTrackings, false);
                } catch (Exception $e) {
                    $summary['errors'][] = "Proveedor #{$idProvider} lote eventos: " . $e->getMessage();
                    continue;
                }

                $packages = $batchRes['packages'] ?? [];
                foreach ($chunkTrackings as $trk) {
                    $summary['orders_checked']++;
                    if (empty($packages[$trk]) || empty($packages[$trk]['events'])) {
                        continue;
                    }
                    $ord = $byTracking[$trk];
                    $applyRes = self::aplicarEventosAPedido(
                        $db,
                        (int)$ord['id_pedido'],
                        $idProvider,
                        $trk,
                        $packages[$trk]['events'],
                        $statusMap
                    );
                    $summary['events_processed']   += $applyRes['events_recorded'];
                    $summary['orders_updated']     += $applyRes['status_updated'] ? 1 : 0;
                    $summary['notifications_sent'] += $applyRes['notified'] ? 1 : 0;
                    $summary['details'][] = [
                        'id_pedido'      => (int)$ord['id_pedido'],
                        'numero_orden'   => $ord['numero_orden'],
                        'tracking'       => $trk,
                        'latest_code'    => $applyRes['latest_code'],
                        'status_updated' => $applyRes['status_updated'],
                        'new_state_name' => $applyRes['new_state_name'],
                    ];
                }
            }
        }

        return $summary;
    }

    /**
     * Sincroniza manualmente un único pedido a partir de los eventos ya obtenidos (o consultando la API).
     */
    public static function sincronizarPedidoIndividual(
        PDO $db,
        int $idPedido,
        int $idProvider,
        string $trackingNumber,
        array $events
    ): array {
        $statusMap = self::cargarMapaEstados($db, 'mailamericas_sv');
        if (empty($statusMap)) {
            ForwardingModel::sembrarEstadosMailAmericasSV('mailamericas_sv');
            $statusMap = self::cargarMapaEstados($db, 'mailamericas_sv');
        }
        return self::aplicarEventosAPedido($db, $idPedido, $idProvider, $trackingNumber, $events, $statusMap);
    }

    /**
     * Aplica la lista de eventos normalizados de MailAmericas a un pedido específico:
     *  - Guarda eventos nuevos en `forwarding_webhook_events` (con info de POD si existe).
     *  - Evalúa el evento más reciente contra `forwarding_status_mapping`.
     *  - Si cambia `pedidos.id_estado`, actualiza en transacción, guarda historial, auditoría y dispara notificación.
     */
    public static function aplicarEventosAPedido(
        PDO $db,
        int $idPedido,
        int $idProvider,
        string $trackingNumber,
        array $events,
        array $statusMap
    ): array {
        $result = [
            'events_recorded' => 0,
            'status_updated'  => false,
            'notified'        => false,
            'latest_code'     => null,
            'new_state_id'    => null,
            'new_state_name'  => null,
            'unmapped_code'   => null,
        ];

        if (empty($events) || $idPedido <= 0) {
            return $result;
        }

        // $events viene ordenado del más reciente al más antiguo
        $latest = $events[0];
        $latestCode = strtoupper(trim((string)($latest['code'] ?? '')));
        $result['latest_code'] = $latestCode ?: null;

        // 1. Registrar eventos en forwarding_webhook_events (sin duplicar)
        foreach (array_reverse($events) as $ev) {
            $code = strtoupper(trim((string)($ev['code'] ?? '')));
            if ($code === '') {
                continue;
            }
            $mappedId = isset($statusMap[$code]) ? (int)$statusMap[$code]['id_estado_interno'] : null;
            if (self::registrarEventoSiNuevo($db, $idProvider, $idPedido, $trackingNumber, $ev, $mappedId)) {
                $result['events_recorded']++;
            }
        }

        // 2. Resolver homologación del evento más reciente
        if ($latestCode === '' || !isset($statusMap[$latestCode])) {
            $result['unmapped_code'] = $latestCode ?: null;
            return $result;
        }

        $mapping = $statusMap[$latestCode];
        $nuevoEstadoId = (int)$mapping['id_estado_interno'];
        if ($nuevoEstadoId <= 0) {
            return $result;
        }

        // 3. Actualizar pedido con bloqueo transaccional FOR UPDATE
        $obsText = self::formatearObservacionEvento($latest);
        $estadoAnteriorId = null;
        $numeroOrden = '';
        $changed = false;

        try {
            $startedTx = !$db->inTransaction();
            if ($startedTx) {
                $db->beginTransaction();
            }

            $stLock = $db->prepare("SELECT id, numero_orden, id_estado FROM pedidos WHERE id = :id FOR UPDATE");
            $stLock->execute([':id' => $idPedido]);
            $pedRow = $stLock->fetch(PDO::FETCH_ASSOC);

            if (!$pedRow) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return $result;
            }

            $estadoAnteriorId = (int)$pedRow['id_estado'];
            $numeroOrden = (string)($pedRow['numero_orden'] ?? $idPedido);

            // Evitar revertir un pedido ya Entregado (3) a un estado intermedio anterior
            if ($estadoAnteriorId === 3 && !in_array($nuevoEstadoId, [3, 7], true)) {
                if ($startedTx) {
                    $db->commit();
                }
                return $result;
            }

            if ($estadoAnteriorId !== $nuevoEstadoId) {
                // Propagar variables de sesión para el trigger SQL `after_pedido_update_estado`
                // evitando filas duplicadas y asegurando la observación exacta de MailAmericas SV.
                try {
                    $stVars = $db->prepare("SET @current_user_id = :uid, @current_observaciones = :obs");
                    $stVars->execute([':uid' => 1, ':obs' => $obsText]);
                } catch (Throwable $eVar) {}

                $stUpd = $db->prepare("UPDATE pedidos SET id_estado = :estado WHERE id = :id");
                $stUpd->execute([
                    ':estado' => $nuevoEstadoId,
                    ':id'     => $idPedido,
                ]);

                try {
                    $db->exec("SET @current_user_id = NULL, @current_observaciones = NULL");
                } catch (Throwable $eVar) {}

                self::registrarHistorialEstado($db, $idPedido, $estadoAnteriorId, $nuevoEstadoId, $obsText);
                $changed = true;
            }

            if ($startedTx) {
                $db->commit();
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log("MailAmericasSVSyncService::aplicarEventosAPedido error pedido #{$idPedido}: " . $e->getMessage());
            return $result;
        }

        if ($changed) {
            $nombreEstadoNuevo = self::obtenerNombreEstado($db, $nuevoEstadoId);
            $result['status_updated'] = true;
            $result['new_state_id']   = $nuevoEstadoId;
            $result['new_state_name'] = $nombreEstadoNuevo;

            // Auditoría
            try {
                AuditoriaModel::registrar(
                    'pedidos',
                    $idPedido,
                    'actualizar',
                    null,
                    ['id_estado' => $estadoAnteriorId],
                    ['id_estado' => $nuevoEstadoId, 'mailamericas_code' => $latestCode, 'tracking' => $trackingNumber]
                );
            } catch (Throwable $auditEx) {
                error_log('MailAmericasSVSyncService auditoría aviso: ' . $auditEx->getMessage());
            }

            // Notificación en tiempo real (in-app + WebPush) al cliente dueño de la regla, proveedor y admins
            try {
                LogisticaNotifHelper::notificarPedido(
                    $idPedido,
                    LogisticaNotifHelper::ACCION_ESTADO_CAMBIADO,
                    $nombreEstadoNuevo
                );
                $result['notified'] = true;
            } catch (Throwable $notifEx) {
                error_log("MailAmericasSVSyncService notificación aviso pedido #{$idPedido}: " . $notifEx->getMessage());
            }
        }

        return $result;
    }

    /**
     * Construye el texto legible de observación con prefijo estándar `MailAmericasSV [sync] → ...`
     */
    public static function formatearObservacionEvento(array $ev): string
    {
        $code = strtoupper(trim((string)($ev['code'] ?? 'EVENTO')));
        $cat  = trim((string)($ev['category_es'] ?? $ev['category'] ?? ''));
        $desc = trim((string)($ev['description_es'] ?? $ev['description'] ?? ''));

        $parts = ["MailAmericasSV [sync] → [{$code}]"];
        if ($cat !== '' && $desc !== '') {
            $parts[] = "{$cat}: {$desc}";
        } elseif ($desc !== '') {
            $parts[] = $desc;
        } elseif ($cat !== '') {
            $parts[] = $cat;
        }

        $meta = [];
        if (!empty($ev['received_by'])) {
            $meta[] = 'Recibido por: ' . $ev['received_by'];
        }
        if (!empty($ev['location'])) {
            $meta[] = 'Ubicación: ' . $ev['location'];
        }
        if (!empty($ev['delivery_proof_link'])) {
            $meta[] = 'POD: ' . $ev['delivery_proof_link'];
        }

        $obs = implode(' ', $parts);
        if (!empty($meta)) {
            $obs .= ' (' . implode(' | ', $meta) . ')';
        }
        return mb_substr($obs, 0, 500, 'UTF-8');
    }

    // =========================================================================
    // MÉTODOS PRIVADOS
    // =========================================================================

    private static function cargarMapaEstados(PDO $db, string $slug): array
    {
        $st = $db->prepare("
            SELECT codigo_externo, id_estado_interno, descripcion_externa, es_confirmado
            FROM forwarding_status_mapping
            WHERE provider_slug = :slug AND activo = 1
        ");
        $st->execute([':slug' => $slug]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $map = [];
        foreach ($rows as $r) {
            $key = strtoupper(trim((string)$r['codigo_externo']));
            if ($key !== '') {
                $map[$key] = $r;
            }
        }
        return $map;
    }

    private static function registrarEventoSiNuevo(
        PDO $db,
        int $idProvider,
        int $idPedido,
        string $tracking,
        array $ev,
        ?int $idEstadoInterno
    ): bool {
        try {
            $code = strtoupper(trim((string)($ev['code'] ?? '')));
            $rawDate = trim((string)($ev['date'] ?? ''));
            $ts = $rawDate !== '' ? strtotime($rawDate) : false;
            $fechaMysql = $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');

            $stDup = $db->prepare("
                SELECT id FROM forwarding_webhook_events
                WHERE id_provider = :id_prov
                  AND numero_guia = :guia
                  AND codigo_evento = :code
                  AND fecha_evento = :fecha
                LIMIT 1
            ");
            $stDup->execute([
                ':id_prov' => $idProvider,
                ':guia'    => $tracking,
                ':code'    => $code,
                ':fecha'   => $fechaMysql,
            ]);
            if ($stDup->fetchColumn()) {
                return false;
            }

            $tienePod = !empty($ev['delivery_proof_link']) ? 1 : 0;
            $podInfo = null;
            if ($tienePod) {
                $podInfo = json_encode([
                    'link'        => $ev['delivery_proof_link'],
                    'details'     => $ev['delivery_proof_details'] ?? null,
                    'received_by' => $ev['received_by'] ?? null,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            $nombreEstatus = mb_substr(
                trim((string)($ev['description_es'] ?? $ev['description'] ?? $code)),
                0,
                150,
                'UTF-8'
            );

            $stIns = $db->prepare("
                INSERT INTO forwarding_webhook_events
                    (id_provider, id_pedido, numero_guia, codigo_evento, nombre_estatus, fecha_evento,
                     observaciones, tiene_pod, pod_info, payload_raw, procesado, id_estado_interno, created_at)
                VALUES
                    (:id_prov, :id_pedido, :guia, :code, :nombre, :fecha,
                     :obs, :tiene_pod, :pod_info, :raw, :procesado, :id_estado, NOW())
            ");
            $stIns->execute([
                ':id_prov'   => $idProvider,
                ':id_pedido' => $idPedido,
                ':guia'      => $tracking,
                ':code'      => $code,
                ':nombre'    => $nombreEstatus,
                ':fecha'     => $fechaMysql,
                ':obs'       => self::formatearObservacionEvento($ev),
                ':tiene_pod' => $tienePod,
                ':pod_info'  => $podInfo,
                ':raw'       => json_encode($ev['raw'] ?? $ev, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':procesado' => $idEstadoInterno ? 1 : 0,
                ':id_estado' => $idEstadoInterno,
            ]);
            return true;
        } catch (Exception $e) {
            error_log('MailAmericasSVSyncService::registrarEventoSiNuevo aviso: ' . $e->getMessage());
            return false;
        }
    }

    private static function registrarHistorialEstado(
        PDO $db,
        int $idPedido,
        int $idEstadoAnterior,
        int $idEstadoNuevo,
        string $observaciones
    ): void {
        try {
            $histId = false;
            try {
                // Evitar duplicado si el trigger de pedidos ya insertó el registro en los últimos 3 segundos
                $stCheck = $db->prepare("
                    SELECT id FROM pedidos_historial_estados
                    WHERE id_pedido = :id_pedido
                      AND (id_estado_nuevo = :id_estado1 OR id_estado = :id_estado2)
                      AND created_at >= (NOW() - INTERVAL 3 SECOND)
                    ORDER BY id DESC LIMIT 1
                ");
                $stCheck->execute([
                    ':id_pedido'  => $idPedido,
                    ':id_estado1' => $idEstadoNuevo,
                    ':id_estado2' => $idEstadoNuevo,
                ]);
                $histId = $stCheck->fetchColumn();
            } catch (Exception $innerEx) {
                $histId = false;
            }

            if ($histId) {
                $stUpd = $db->prepare("UPDATE pedidos_historial_estados SET observaciones = :obs WHERE id = :id");
                $stUpd->execute([':obs' => $observaciones, ':id' => (int)$histId]);
            } else {
                try {
                    $stIns = $db->prepare("
                        INSERT INTO pedidos_historial_estados
                            (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, created_at)
                        VALUES
                            (:id_pedido, :id_estado_anterior, :id_estado_nuevo, NULL, :obs, NOW())
                    ");
                    $stIns->execute([
                        ':id_pedido'          => $idPedido,
                        ':id_estado_anterior' => $idEstadoAnterior,
                        ':id_estado_nuevo'    => $idEstadoNuevo,
                        ':obs'                => $observaciones,
                    ]);
                } catch (Exception $colEx) {
                    $stIns = $db->prepare("
                        INSERT INTO pedidos_historial_estados (id_pedido, id_estado, id_usuario, observaciones, created_at)
                        VALUES (:id_pedido, :id_estado, NULL, :obs, NOW())
                    ");
                    $stIns->execute([
                        ':id_pedido' => $idPedido,
                        ':id_estado' => $idEstadoNuevo,
                        ':obs'       => $observaciones,
                    ]);
                }
            }
        } catch (Exception $e) {
            error_log('MailAmericasSVSyncService::registrarHistorialEstado aviso: ' . $e->getMessage());
        }
    }

    private static function obtenerNombreEstado(PDO $db, int $idEstado): string
    {
        try {
            $st = $db->prepare("SELECT nombre_estado FROM estados_pedidos WHERE id = :id LIMIT 1");
            $st->execute([':id' => $idEstado]);
            $nombre = $st->fetchColumn();
            if ($nombre) {
                return (string)$nombre;
            }
        } catch (Exception $e) {}

        $fallback = [
            1  => 'En bodega',
            2  => 'En ruta o proceso',
            3  => 'Entregado',
            4  => 'Con incidencia',
            6  => 'Cancelado',
            7  => 'Rechazado por cliente',
            12 => 'Recolectado por mensajería',
        ];
        return $fallback[$idEstado] ?? ('Estado #' . $idEstado);
    }
}
