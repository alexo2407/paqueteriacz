<?php
/**
 * AJAX endpoint para consultar logs de forwarding.
 *
 * GET:  listar logs con filtros opcionales
 *   - id_provider, status, fecha_desde, fecha_hasta
 *
 * POST action=retry: reintentar manualmente un forwarding fallido
 *   - id: ID del log en forwarding_log
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../utils/session.php';
require_once __DIR__ . '/../modelo/forwarding.php';
require_once __DIR__ . '/../services/ForwardingScheduleService.php';

start_secure_session();
header('Content-Type: application/json');

if (empty($_SESSION['registrado'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'No autenticado']);
    exit;
}
$rolesNombres = $_SESSION['roles_nombres'] ?? [];
if (!in_array(ROL_NOMBRE_ADMIN, $rolesNombres, true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acceso denegado']);
    exit;
}

// ── GET: estado del scheduler, descargar etiqueta o listar logs ────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['action'] ?? '') === 'scheduler_status') {
        $db = (new Conexion())->conectar();
        echo json_encode([
            'success' => true,
            'status'  => ForwardingScheduleService::obtenerResumenEstado($db),
        ]);
        exit;
    }

    if (($_GET['action'] ?? '') === 'descargar_etiqueta') {
        $logId = (int)($_GET['log_id'] ?? 0);
        if ($logId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'log_id requerido']);
            exit;
        }
        try {
            $db = (new Conexion())->conectar();
            $st = $db->prepare("SELECT response_payload, external_order_id FROM forwarding_log WHERE id = :id LIMIT 1");
            $st->execute([':id' => $logId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Log no encontrado']);
                exit;
            }
            $resp = json_decode($row['response_payload'] ?? '{}', true) ?: [];
            $meta = is_array($resp['_paquetemaster_meta'] ?? null) ? $resp['_paquetemaster_meta'] : [];
            $labelFile = (string)($meta['label_file'] ?? '');
            $labelUrl  = (string)($meta['label_url'] ?? '');

            if ($labelFile !== '') {
                require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
                $absPath = MailAmericasSVProvider::resolveLabelAbsolutePath($labelFile);
                if ($absPath !== null) {
                    $ext = strtolower(pathinfo($absPath, PATHINFO_EXTENSION));
                    $mime = match ($ext) {
                        'png'  => 'image/png',
                        'zpl'  => 'text/plain; charset=utf-8',
                        default => 'application/pdf',
                    };
                    $downloadName = basename($absPath);
                    header('Content-Type: ' . $mime);
                    header('Content-Disposition: inline; filename="' . $downloadName . '"');
                    header('Content-Length: ' . filesize($absPath));
                    readfile($absPath);
                    exit;
                }
            }
            if ($labelUrl !== '' && preg_match('#^https?://#i', $labelUrl)) {
                header('Location: ' . $labelUrl);
                exit;
            }
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Este envío no tiene una etiqueta guardada disponible para descarga.']);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    $filtros = [];
    if (!empty($_GET['numero_orden'])) $filtros['numero_orden'] = trim($_GET['numero_orden']);
    if (!empty($_GET['id_provider']))  $filtros['id_provider']  = $_GET['id_provider'];
    if (!empty($_GET['id_cliente']))   $filtros['id_cliente']   = $_GET['id_cliente'];
    if (!empty($_GET['ubicacion']))    $filtros['ubicacion']    = trim($_GET['ubicacion']);
    if (!empty($_GET['status']))       $filtros['status']       = $_GET['status'];
    if (!empty($_GET['fecha_desde']))  $filtros['fecha_desde']  = $_GET['fecha_desde'];
    if (!empty($_GET['fecha_hasta']))  $filtros['fecha_hasta']  = $_GET['fecha_hasta'];

    $limit  = isset($_GET['limit'])  ? min((int)$_GET['limit'], 200) : 50;
    $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;

    $logs  = ForwardingModel::obtenerLogs($filtros, $limit, $offset);
    $total = ForwardingModel::contarLogs($filtros);

    $responsePayload = [
        'success' => true,
        'data'    => $logs,
        'total'   => $total,
        'limit'   => $limit,
        'offset'  => $offset,
    ];
    if (($_GET['include_status'] ?? '') === '1') {
        $db = (new Conexion())->conectar();
        $responsePayload['scheduler_status'] = ForwardingScheduleService::obtenerResumenEstado($db);
    }

    echo json_encode($responsePayload);
    exit;
}

// ── POST: acciones sobre un log ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? $_POST['action'] ?? '';

    // ── Estado del programador de cortes ───────────────────────────────────
    if ($action === 'scheduler_status') {
        $db = (new Conexion())->conectar();
        echo json_encode([
            'success' => true,
            'status'  => ForwardingScheduleService::obtenerResumenEstado($db),
        ]);
        exit;
    }

    // ── Ejecutar cortes vencidos manualmente ahora ─────────────────────────
    if ($action === 'run_scheduler_now') {
        $db = (new Conexion())->conectar();
        $idProvider = isset($body['id_provider']) && (int)$body['id_provider'] > 0 ? (int)$body['id_provider'] : null;
        $summary = ForwardingScheduleService::procesarCortesVencidos($db, [
            'limit'       => 100,
            'id_provider' => $idProvider,
        ]);
        $summary['status'] = ForwardingScheduleService::obtenerResumenEstado($db);
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ── Programar o reprogramar envíos a un corte específico ───────────────
    if ($action === 'reschedule') {
        $logIds = isset($body['ids']) ? (array)$body['ids'] : [];
        if (empty($logIds) && !empty($body['id'])) {
            $logIds = [(int)$body['id']];
        }
        $logIds = array_values(array_unique(array_filter(array_map('intval', $logIds), fn($v) => $v > 0)));
        if (empty($logIds)) {
            echo json_encode(['success' => false, 'message' => 'Selecciona al menos un envío válido.']);
            exit;
        }

        $mode = ($body['mode'] ?? 'next_cutoff') === 'custom' ? 'custom' : 'next_cutoff';
        $customLocal = trim((string)($body['scheduled_local'] ?? ''));
        $customTz = trim((string)($body['timezone'] ?? ForwardingScheduleService::DEFAULT_TIMEZONE));

        $customUtc = null;
        if ($mode === 'custom') {
            $customUtc = ForwardingScheduleService::parsearLocalAUtc($customLocal, $customTz);
            if ($customUtc === null) {
                echo json_encode(['success' => false, 'message' => 'Fecha/hora personalizada inválida.']);
                exit;
            }
        }

        try {
            $db = (new Conexion())->conectar();
            $placeholders = implode(',', array_fill(0, count($logIds), '?'));
            $stmt = $db->prepare("
                SELECT fl.id, fl.id_pedido, fl.id_rule, fl.status, fr.schedule_config
                FROM forwarding_log fl
                LEFT JOIN forwarding_rules fr ON fr.id = fl.id_rule
                WHERE fl.id IN ($placeholders)
                  AND fl.status IN ('scheduled', 'paused', 'failed', 'pending')
            ");
            $stmt->execute($logIds);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            if (empty($rows)) {
                echo json_encode(['success' => false, 'message' => 'Ninguno de los registros seleccionados puede reprogramarse (ya fueron enviados o cancelados).']);
                exit;
            }

            require_once __DIR__ . '/../services/LogisticsQueueService.php';
            $updated = 0;
            $lastLabel = '';
            $stUpd = $db->prepare("
                UPDATE forwarding_log
                SET status = 'scheduled',
                    scheduled_dispatch_at = :utc,
                    error_message = :motivo
                WHERE id = :id
            ");
            $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            foreach ($rows as $r) {
                LogisticsQueueService::cancelarTrabajosForwarding((int)$r['id_pedido']);
                if ($mode === 'custom') {
                    $utcTarget = $customUtc;
                    $fmt = ForwardingScheduleService::formatearDesdeUtc($utcTarget, $customTz, $nowUtc);
                    $lastLabel = $fmt['local_label'];
                    $motivo = "Reprogramado manualmente para {$fmt['local_label']}";
                } else {
                    $corte = ForwardingScheduleService::calcularProximoCorte($r['schedule_config'] ?? null, $nowUtc);
                    $utcTarget = $corte['utc'];
                    $lastLabel = $corte['local_label'];
                    $motivo = "Programado para próximo corte {$corte['cutoff_hhmm']} ({$corte['timezone']}) — {$corte['local_label']}";
                }

                $stUpd->execute([
                    ':utc'    => $utcTarget,
                    ':motivo' => $motivo,
                    ':id'     => (int)$r['id'],
                ]);
                $updated += $stUpd->rowCount() >= 0 ? 1 : 0;
            }

            echo json_encode([
                'success' => true,
                'updated' => $updated,
                'label'   => $lastLabel,
                'message' => "{$updated} envío(s) programado(s)/reprogramado(s) para: {$lastLabel}",
                'status'  => ForwardingScheduleService::obtenerResumenEstado($db),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => 'Error al reprogramar: ' . $e->getMessage()]);
            exit;
        }
    }

    // ── Despachar o Redirigir Courier en Caliente (Individual o Lote) ───────
    if ($action === 'redirect_or_dispatch') {
        $logIds = isset($body['ids']) ? (array)$body['ids'] : [];
        if (empty($logIds) && !empty($body['id'])) {
            $logIds = [(int)$body['id']];
        }
        $logIds = array_values(array_filter(array_map('intval', $logIds), fn($v) => $v > 0));
        if (empty($logIds)) {
            echo json_encode(['success' => false, 'message' => 'Selecciona al menos un pedido en la cola.']);
            exit;
        }

        $targetProviderId = null;
        if (isset($body['target_provider_id']) && $body['target_provider_id'] !== '' && $body['target_provider_id'] !== null) {
            $targetProviderId = (int)$body['target_provider_id'];
        }

        $options = [
            'default_code_city' => trim((string)($body['default_code_city'] ?? '')),
            'aplicar_a_regla'   => !empty($body['aplicar_a_regla']),
            'modo_regla_futuro' => $body['modo_regla_futuro'] ?? 'auto',
        ];

        require_once __DIR__ . '/../services/ForwardingService.php';
        $res = ForwardingService::despacharORedirigirLogs($logIds, $targetProviderId, $options);
        echo json_encode($res);
        exit;
    }

    // ── Reintento / Despacho manual individual ────────────────────────────
    if ($action === 'retry') {
        $logId = (int)($body['id'] ?? 0);
        if ($logId <= 0) {
            echo json_encode(['success' => false, 'message' => 'ID de log inválido']);
            exit;
        }

        require_once __DIR__ . '/../services/ForwardingService.php';
        $res = ForwardingService::despacharORedirigirLogs([$logId], null);
        $ok  = !empty($res['successful']) && (int)$res['successful'] > 0;
        $errDetail = !empty($res['errors'][0]) ? $res['errors'][0] : ($res['message'] ?? 'El envío falló.');

        echo json_encode([
            'success'   => $ok,
            'message'   => $ok ? ($res['message'] ?? 'Envío exitoso') : $errDetail,
            'resultado' => $res,
        ]);
        exit;
    }

    // ── Reintento / Despacho masivo ───────────────────────────────────────
    if ($action === 'retry_bulk') {
        $logIds = isset($body['ids']) ? (array)$body['ids'] : [];
        $logIds = array_values(array_filter(array_map('intval', $logIds), fn($v) => $v > 0));

        if (empty($logIds)) {
            echo json_encode(['success' => false, 'message' => 'No se proporcionaron IDs de log válidos']);
            exit;
        }

        require_once __DIR__ . '/../services/ForwardingService.php';
        $res = ForwardingService::despacharORedirigirLogs($logIds, null);
        echo json_encode($res);
        exit;
    }

    // ── Cancelar envío y detener reintentos ────────────────────────────────
    if ($action === 'cancel') {
        $logIds = isset($body['ids']) ? (array)$body['ids'] : [];
        if (empty($logIds) && !empty($body['id'])) {
            $logIds = [(int)$body['id']];
        }

        if (empty($logIds)) {
            echo json_encode(['success' => false, 'message' => 'No se proporcionaron IDs de log válidos']);
            exit;
        }

        $logIds = array_filter(array_map('intval', $logIds));
        if (empty($logIds)) {
            echo json_encode(['success' => false, 'message' => 'IDs de log inválidos']);
            exit;
        }

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // 1. Obtener los IDs de pedido de estos logs
            $placeholders = implode(',', array_fill(0, count($logIds), '?'));
            $stmt = $db->prepare("SELECT DISTINCT id_pedido FROM forwarding_log WHERE id IN ($placeholders)");
            $stmt->execute($logIds);
            $pedidos = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if (empty($pedidos)) {
                $db->rollBack();
                echo json_encode(['success' => false, 'message' => 'No se encontraron los pedidos asociados']);
                exit;
            }

            // 2. Marcar los logs como cancelados
            $stmt = $db->prepare("
                UPDATE forwarding_log 
                SET status = 'cancelled', 
                    error_message = 'Cancelado manualmente por el usuario. Reintentos automáticos detenidos.' 
                WHERE id IN ($placeholders)
            ");
            $stmt->execute($logIds);

            // 3. Cancelar trabajos de forwarding en cola para cada pedido
            require_once __DIR__ . '/../services/LogisticsQueueService.php';
            foreach ($pedidos as $pedidoId) {
                LogisticsQueueService::cancelarTrabajosForwarding((int)$pedidoId);
            }

            $db->commit();
            
            echo json_encode([
                'success' => true,
                'message' => 'Envíos marcados como cancelados e intentos en segundo plano detenidos.'
            ]);
            exit;

        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            echo json_encode(['success' => false, 'message' => 'Error al cancelar envíos: ' . $e->getMessage()]);
            exit;
        }
    }

    // ── Cancelar TODOS los envíos fallidos/pendientes ────────────────────────
    if ($action === 'cancel_all') {
        $idProvider = isset($body['id_provider']) && (int)$body['id_provider'] > 0 ? (int)$body['id_provider'] : null;

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // 1. Obtener los IDs de pedido de logs fallidos o pendientes
            $sql = "SELECT DISTINCT id_pedido FROM forwarding_log WHERE status IN ('failed', 'pending')";
            $params = [];
            if ($idProvider !== null) {
                $sql .= " AND id_provider = ?";
                $params[] = $idProvider;
            }

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $pedidos = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if (empty($pedidos)) {
                $db->rollBack();
                echo json_encode(['success' => true, 'message' => 'No hay envíos fallidos o pendientes para cancelar.']);
                exit;
            }

            // 2. Marcar los logs como cancelados
            $updateSql = "UPDATE forwarding_log SET status = 'cancelled', error_message = 'Cancelado de forma masiva por el usuario. Reintentos automáticos detenidos.' WHERE status IN ('failed', 'pending')";
            $updateParams = [];
            if ($idProvider !== null) {
                $updateSql .= " AND id_provider = ?";
                $updateParams[] = $idProvider;
            }
            $stmt = $db->prepare($updateSql);
            $stmt->execute($updateParams);

            // 3. Eliminar de la cola de reintentos
            require_once __DIR__ . '/../services/LogisticsQueueService.php';
            $chunks = array_chunk($pedidos, 200);
            foreach ($chunks as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $db->prepare("
                    DELETE FROM logistics_queue 
                    WHERE pedido_id IN ($placeholders)
                      AND job_type IN ('forwarding_retry', 'forwarding_eval')
                      AND status IN ('pending', 'failed')
                ");
                $stmt->execute($chunk);
            }

            $db->commit();

            echo json_encode([
                'success' => true,
                'message' => 'Todos los envíos fallidos/pendientes (' . count($pedidos) . ') fueron cancelados e intentos detenidos.'
            ]);
            exit;

        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            echo json_encode(['success' => false, 'message' => 'Error al cancelar todos los envíos: ' . $e->getMessage()]);
            exit;
        }
    }

    // ── Eliminar logs fallidos/cancelados ────────────────────────────────────
    if ($action === 'delete_logs') {
        $logIds = isset($body['ids']) ? (array)$body['ids'] : [];
        if (isset($body['id']) && (int)$body['id'] > 0) {
            $logIds[] = (int)$body['id'];
        }
        $logIds = array_values(array_unique(array_filter(array_map('intval', $logIds))));

        $targetStatus = isset($body['status']) && in_array($body['status'], ['cancelled', 'failed']) ? $body['status'] : null;
        $idProvider = isset($body['id_provider']) && (int)$body['id_provider'] > 0 ? (int)$body['id_provider'] : null;

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            $statusClause = $targetStatus !== null ? "status = '$targetStatus'" : "status IN ('failed', 'cancelled')";

            if (!empty($logIds)) {
                // Deleting specific logs
                $placeholders = implode(',', array_fill(0, count($logIds), '?'));
                
                // 1. Obtener los IDs de pedido de estos logs que estén en status 'failed' o 'cancelled'
                $sql = "SELECT DISTINCT id_pedido FROM forwarding_log WHERE id IN ($placeholders) AND $statusClause";
                $stmt = $db->prepare($sql);
                $stmt->execute($logIds);
                $pedidos = $stmt->fetchAll(PDO::FETCH_COLUMN);

                // 2. Eliminar los logs específicos
                $deleteSql = "DELETE FROM forwarding_log WHERE id IN ($placeholders) AND $statusClause";
                $stmt = $db->prepare($deleteSql);
                $stmt->execute($logIds);
                $deletedLogsCount = $stmt->rowCount();
            } else {
                // Deleting all logs matching status and optional provider
                $sql = "SELECT DISTINCT id_pedido FROM forwarding_log WHERE $statusClause";
                $params = [];
                if ($idProvider !== null) {
                    $sql .= " AND id_provider = ?";
                    $params[] = $idProvider;
                }

                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                $pedidos = $stmt->fetchAll(PDO::FETCH_COLUMN);

                // 2. Eliminar los logs
                $deleteSql = "DELETE FROM forwarding_log WHERE $statusClause";
                $deleteParams = [];
                if ($idProvider !== null) {
                    $deleteSql .= " AND id_provider = ?";
                    $deleteParams[] = $idProvider;
                }
                $stmt = $db->prepare($deleteSql);
                $stmt->execute($deleteParams);
                $deletedLogsCount = $stmt->rowCount();
            }

            // 3. Eliminar de la cola de reintentos
            if (!empty($pedidos)) {
                $chunks = array_chunk($pedidos, 200);
                foreach ($chunks as $chunk) {
                    $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                    $stmt = $db->prepare("
                        DELETE FROM logistics_queue 
                        WHERE pedido_id IN ($placeholders)
                          AND job_type IN ('forwarding_retry', 'forwarding_eval')
                          AND status IN ('pending', 'failed')
                    ");
                    $stmt->execute($chunk);
                }
            }

            $db->commit();

            $statusLabel = $targetStatus === 'cancelled' ? 'cancelados' : ($targetStatus === 'failed' ? 'fallidos' : 'fallidos/cancelados');
            echo json_encode([
                'success' => true,
                'message' => 'Se eliminaron correctamente ' . $deletedLogsCount . ' registros de log ' . $statusLabel . '.'
            ]);
            exit;

        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            echo json_encode(['success' => false, 'message' => 'Error al eliminar logs: ' . $e->getMessage()]);
            exit;
        }
    }

    // ── Consultar eventos de rastreo (MailAmericas El Salvador) ──────────
    if ($action === 'consultar_eventos') {
        $logId = (int)($body['id'] ?? 0);
        if ($logId <= 0) {
            echo json_encode(['success' => false, 'message' => 'ID de log inválido']);
            exit;
        }
        try {
            $db = (new Conexion())->conectar();
            $st = $db->prepare("
                SELECT fl.id, fl.id_pedido, fl.id_provider, fl.external_order_id, fl.response_payload,
                       fp.slug, fp.base_url, fp.auth_endpoint, fp.credentials, fp.default_config
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                WHERE fl.id = :id
                LIMIT 1
            ");
            $st->execute([':id' => $logId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                echo json_encode(['success' => false, 'message' => 'Log de forwarding no encontrado']);
                exit;
            }
            if (!str_contains(strtolower((string)($row['slug'] ?? '')), 'mailamericas')) {
                echo json_encode(['success' => false, 'message' => 'La consulta directa de eventos solo aplica a MailAmericas El Salvador en esta acción.']);
                exit;
            }
            $resp = json_decode($row['response_payload'] ?? '{}', true) ?: [];
            $tracking = trim((string)($body['tracking'] ?? $resp['_paquetemaster_meta']['tracking_number'] ?? $row['external_order_id'] ?? ''));
            if ($tracking === '') {
                echo json_encode(['success' => false, 'message' => 'Este envío no tiene número de tracking registrado todavía.']);
                exit;
            }
            require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
            $creds = json_decode($row['credentials'] ?? '{}', true) ?: [];
            $cfg   = json_decode($row['default_config'] ?? '{}', true) ?: [];
            if (empty($cfg['events_endpoint']) && !empty($row['auth_endpoint'])) {
                $cfg['events_endpoint'] = $row['auth_endpoint'];
            }
            $provider = new MailAmericasSVProvider($row['base_url'], $creds, $cfg);
            $eventsRes = $provider->getEvents($tracking);

            // Si el usuario solicitó sincronizar el estado al pedido (o aplicar eventos nuevos)
            if (!empty($body['sync_status']) && !empty($eventsRes['success']) && !empty($eventsRes['events'])) {
                require_once __DIR__ . '/../services/MailAmericasSVSyncService.php';
                $eventsRes['sync_result'] = MailAmericasSVSyncService::sincronizarPedidoIndividual(
                    $db,
                    (int)$row['id_pedido'],
                    (int)$row['id_provider'],
                    $tracking,
                    $eventsRes['events']
                );
            }

            echo json_encode($eventsRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // ── Anular etiqueta en MailAmericas El Salvador (PUT /api/v1/package/cancel) ──
    if ($action === 'anular_etiqueta_mla_sv') {
        $logId   = (int)($body['id'] ?? 0);
        $details = trim((string)($body['details'] ?? 'Anulado desde PaqueteMaster'));
        if ($logId <= 0) {
            echo json_encode(['success' => false, 'message' => 'ID de log inválido']);
            exit;
        }
        try {
            $db = (new Conexion())->conectar();
            $st = $db->prepare("
                SELECT fl.id, fl.id_pedido, fl.id_provider, fl.external_order_id, fl.response_payload,
                       fp.slug, fp.base_url, fp.credentials, fp.default_config,
                       p.id_estado, p.numero_orden
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                LEFT JOIN pedidos p ON p.id = fl.id_pedido
                WHERE fl.id = :id
                LIMIT 1
            ");
            $st->execute([':id' => $logId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || !str_contains(strtolower((string)($row['slug'] ?? '')), 'mailamericas')) {
                echo json_encode(['success' => false, 'message' => 'Log de MailAmericas El Salvador no encontrado.']);
                exit;
            }
            $resp = json_decode($row['response_payload'] ?? '{}', true) ?: [];
            $code = trim((string)($resp['_paquetemaster_meta']['tracking_number'] ?? $row['external_order_id'] ?? $row['numero_orden'] ?? ''));
            if ($code === '') {
                echo json_encode(['success' => false, 'message' => 'No se encontró tracking number ni número de orden para anular.']);
                exit;
            }

            require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
            $creds = json_decode($row['credentials'] ?? '{}', true) ?: [];
            $cfg   = json_decode($row['default_config'] ?? '{}', true) ?: [];
            $provider = new MailAmericasSVProvider($row['base_url'], $creds, $cfg);
            $cancelRes = $provider->cancelLabel($code, $details);

            // Marcar log como cancelado
            ForwardingModel::actualizarLog($logId, [
                'status'        => 'cancelled',
                'error_message' => 'Etiqueta anulada en MailAmericas (' . $code . '): ' . mb_substr($details, 0, 200, 'UTF-8'),
            ]);

            // Actualizar pedido a Cancelado (ID 6) si aún no estaba entregado ni cancelado y notificar
            $idPedido = (int)($row['id_pedido'] ?? 0);
            $estadoAnt = (int)($row['id_estado'] ?? 0);
            if ($idPedido > 0 && !in_array($estadoAnt, [3, 6], true)) {
                $obsCancel = mb_substr("MailAmericasSV [cancel] → [PF-5] Etiqueta {$code} anulada vía API: {$details}", 0, 500, 'UTF-8');
                $uidCancel = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 1);

                try {
                    $stVars = $db->prepare("SET @current_user_id = :uid, @current_observaciones = :obs");
                    $stVars->execute([':uid' => $uidCancel, ':obs' => $obsCancel]);
                } catch (Throwable $eVar) {}

                $db->prepare("UPDATE pedidos SET id_estado = 6 WHERE id = :id")->execute([':id' => $idPedido]);

                try {
                    $db->exec("SET @current_user_id = NULL, @current_observaciones = NULL");
                } catch (Throwable $eVar) {}

                // Deduplicar respecto al trigger SQL `after_pedido_update_estado`
                try {
                    $stChk = $db->prepare("
                        SELECT id FROM pedidos_historial_estados
                        WHERE id_pedido = :id_pedido AND id_estado_nuevo = 6
                          AND created_at >= (NOW() - INTERVAL 3 SECOND)
                        ORDER BY id DESC LIMIT 1
                    ");
                    $stChk->execute([':id_pedido' => $idPedido]);
                    $histId = $stChk->fetchColumn();
                    if ($histId) {
                        $db->prepare("UPDATE pedidos_historial_estados SET observaciones = :obs, id_usuario = :usr WHERE id = :id")
                           ->execute([':obs' => $obsCancel, ':usr' => $uidCancel, ':id' => (int)$histId]);
                    } else {
                        $db->prepare("
                            INSERT INTO pedidos_historial_estados (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, created_at)
                            VALUES (:id_pedido, :ant, 6, :usr, :obs, NOW())
                        ")->execute([
                            ':id_pedido' => $idPedido,
                            ':ant'       => $estadoAnt,
                            ':usr'       => $uidCancel,
                            ':obs'       => $obsCancel,
                        ]);
                    }
                } catch (Exception $exH) {}

                require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';
                LogisticaNotifHelper::notificarPedido($idPedido, LogisticaNotifHelper::ACCION_ESTADO_CAMBIADO, 'Cancelado');
            }

            echo json_encode([
                'success' => true,
                'message' => $cancelRes['message'] ?? 'Etiqueta anulada correctamente en MailAmericas.',
                'code'    => $code,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    echo json_encode(['success' => false, 'message' => 'Acción no reconocida']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Método no soportado']);

// ── Helper ────────────────────────────────────────────────────────────────
function collect_success(array $resultados): bool {
    foreach ($resultados as $r) {
        if (!empty($r['success'])) return true;
    }
    return false;
}
