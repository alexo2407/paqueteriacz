<?php
/**
 * AJAX endpoint para gestionar reglas de forwarding.
 *
 * GET: listar todas las reglas
 * POST action=crear: crear nueva regla
 * POST action=toggle: activar/desactivar regla
 * POST action=eliminar: eliminar regla
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../utils/session.php';
require_once __DIR__ . '/../modelo/forwarding.php';
require_once __DIR__ . '/../services/ForwardingScheduleService.php';

start_secure_session();
header('Content-Type: application/json');

// Auth + Admin check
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

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (($_GET['action'] ?? '') === 'scheduler_status') {
        $db = (new Conexion())->conectar();
        echo json_encode([
            'success' => true,
            'status'  => ForwardingScheduleService::obtenerResumenEstado($db),
        ]);
        exit;
    }
    $reglas = ForwardingModel::obtenerTodasLasReglas();
    echo json_encode(['success' => true, 'data' => $reglas]);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $action = $input['action'] ?? '';

    switch ($action) {
        case 'crear':
            if (empty($input['id_cliente']) || empty($input['id_provider'])) {
                echo json_encode(['success' => false, 'message' => 'id_cliente y id_provider requeridos']);
                exit;
            }
            $modoEnvio = in_array($input['modo_envio'] ?? 'auto', ['auto', 'manual', 'scheduled'], true)
                ? $input['modo_envio']
                : 'auto';
            $scheduleConfig = null;
            if ($modoEnvio === 'scheduled' || array_key_exists('schedule_config', $input)) {
                if (!empty($input['schedule_config']) || $modoEnvio === 'scheduled') {
                    $scheduleConfig = ForwardingScheduleService::normalizeConfig($input['schedule_config'] ?? null);
                }
            }
            $id = ForwardingModel::crearRegla(
                (int)$input['id_cliente'],
                (int)$input['id_provider'],
                $input['config_override'] ?? null,
                $modoEnvio,
                $scheduleConfig
            );
            echo json_encode([
                'success' => $id !== false,
                'message' => $id ? 'Regla creada' : 'Error al crear regla (¿ya existe?)',
                'id'      => $id,
            ]);
            break;

        case 'actualizar':
            if (empty($input['id']) || (empty($input['id_cliente']) && empty($input['id_provider']) && empty($input['modo_envio']) && !array_key_exists('schedule_config', $input))) {
                echo json_encode(['success' => false, 'message' => 'ID y al menos un campo a actualizar son requeridos']);
                exit;
            }
            $data = [];
            if (!empty($input['id_cliente']))  $data['id_cliente']  = (int)$input['id_cliente'];
            if (!empty($input['id_provider'])) $data['id_provider'] = (int)$input['id_provider'];
            if (!empty($input['modo_envio']))  $data['modo_envio']  = $input['modo_envio'];
            if (array_key_exists('config_override', $input)) $data['config_override'] = $input['config_override'] ?: null;

            $normSchedule = null;
            if (array_key_exists('schedule_config', $input)) {
                if ($input['schedule_config'] === null || $input['schedule_config'] === '') {
                    $data['schedule_config'] = null;
                } else {
                    $normSchedule = ForwardingScheduleService::normalizeConfig($input['schedule_config']);
                    $data['schedule_config'] = $normSchedule;
                }
            }

            $ok = ForwardingModel::actualizarRegla((int)$input['id'], $data);
            $recalculados = 0;
            if ($ok && !empty($input['recalcular_pendientes']) && ($data['modo_envio'] ?? '') === 'scheduled') {
                if ($normSchedule === null) {
                    $reglaAct = ForwardingModel::obtenerReglaPorId((int)$input['id']);
                    $normSchedule = ForwardingScheduleService::normalizeConfig($reglaAct['schedule_config'] ?? null);
                }
                $dbRec = (new Conexion())->conectar();
                $recalculados = ForwardingScheduleService::recalcularLogsProgramadosDeRegla($dbRec, (int)$input['id'], $normSchedule);
            }

            $msg = $ok ? 'Regla actualizada' : 'Error al actualizar';
            if ($ok && $recalculados > 0) {
                $msg .= " ({$recalculados} pedido(s) programado(s) recalculado(s)).";
            }
            echo json_encode([
                'success'      => $ok,
                'message'      => $msg,
                'recalculados' => $recalculados,
            ]);
            break;

        case 'cambiar_modo':
            if (empty($input['id']) || empty($input['modo_envio'])) {
                echo json_encode(['success' => false, 'message' => 'ID y modo_envio requeridos']);
                exit;
            }
            $modo = in_array($input['modo_envio'], ['auto', 'manual', 'scheduled'], true) ? $input['modo_envio'] : 'auto';
            $scheduleInput = $input['schedule_config'] ?? null;
            $ok = ForwardingModel::cambiarModoRegla((int)$input['id'], $modo, $scheduleInput);
            $resp = [
                'success' => $ok,
                'message' => $ok ? 'Modo de regla actualizado' : 'Error al cambiar modo',
            ];
            if ($ok && $modo === 'scheduled') {
                $reglaAct = ForwardingModel::obtenerReglaPorId((int)$input['id']);
                $effCfg = ForwardingScheduleService::normalizeConfig($reglaAct['schedule_config'] ?? null);
                $nextCorte = ForwardingScheduleService::calcularProximoCorte($effCfg);
                $resp['schedule_config']   = $effCfg;
                $resp['schedule_summary']  = ForwardingScheduleService::resumirConfigTexto($effCfg);
                $resp['next_cutoff_label'] = $nextCorte['local_label'];
            }
            echo json_encode($resp);
            break;

        case 'preview_schedule':
            $norm = ForwardingScheduleService::normalizeConfig($input['schedule_config'] ?? null);
            $utcNow = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $nowFmt = ForwardingScheduleService::formatearDesdeUtc($utcNow->format('Y-m-d H:i:s'), $norm['timezone'], $utcNow);
            $nextCutoffs = ForwardingScheduleService::calcularProximosCortes($norm, 4, $utcNow);
            echo json_encode([
                'success'         => true,
                'config'          => $norm,
                'timezone'        => $norm['timezone'],
                'summary'         => ForwardingScheduleService::resumirConfigTexto($norm),
                'now_local_label' => $nowFmt['local_label'],
                'next_cutoffs'    => $nextCutoffs,
            ]);
            break;

        case 'scheduler_status':
            $db = (new Conexion())->conectar();
            echo json_encode([
                'success' => true,
                'status'  => ForwardingScheduleService::obtenerResumenEstado($db),
            ]);
            break;

        case 'toggle':
            if (empty($input['id']) || !isset($input['activo'])) {
                echo json_encode(['success' => false, 'message' => 'ID y activo requeridos']);
                exit;
            }
            $ok = ForwardingModel::toggleRegla((int)$input['id'], (int)$input['activo']);
            echo json_encode(['success' => $ok]);
            break;

        case 'eliminar':
            if (empty($input['id'])) {
                echo json_encode(['success' => false, 'message' => 'ID requerido']);
                exit;
            }
            $ok = ForwardingModel::eliminarRegla((int)$input['id']);
            echo json_encode(['success' => $ok, 'message' => $ok ? 'Regla eliminada' : 'Error']);
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Acción no reconocida']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Método no soportado']);
