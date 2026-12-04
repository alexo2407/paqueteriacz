<?php
/**
 * POST /api/pedidos/comentario
 *
 * Agrega un comentario al historial/tracking de un pedido SIN cambiar su estado.
 * Requiere autenticación Bearer JWT y tener habilitado `puede_editar_pedidos = 1`
 * (o ser Administrador).
 *
 * Body JSON:
 *   - numero_orden (string) o id_pedido / id (int)
 *   - comentario   (string, requerido; alias opcionales: observaciones, motivo)
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Use POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    require_once __DIR__ . '/../utils/autenticacion.php';
    require_once __DIR__ . '/../utils/responder.php';
    require_once __DIR__ . '/../../utils/permissions.php';
    require_once __DIR__ . '/../../modelo/pedido.php';

    // ── 1. Autenticación Bearer JWT ────────────────────────────────────────
    $token = AuthMiddleware::obtenerTokenDeHeaders();
    if (!$token) {
        responder(false, 'Token de autorización requerido.', null, 401);
    }

    $auth = new AuthMiddleware();
    $validacion = $auth->validarToken($token);
    if (!$validacion['success']) {
        responder(false, $validacion['message'] ?? 'Token inválido o expirado.', null, 401);
    }

    $authUserId   = (int)($validacion['data']['id'] ?? 0);
    $authUserRole = (int)($validacion['data']['rol'] ?? 0);
    $isAdmin      = ($authUserRole === (defined('ROL_ADMIN') ? ROL_ADMIN : 1));

    // ── 2. Verificar permiso por cliente ───────────────────────────────────
    if (!$isAdmin && !canClientEditOrders($authUserId)) {
        responder(
            false,
            'ERROR_PERMISOS',
            ['detail' => 'Tu cuenta no tiene habilitado el permiso para agregar comentarios en seguimiento.'],
            403
        );
    }

    // ── 3. Leer y validar JSON Body ────────────────────────────────────────
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) {
        responder(false, 'El body debe ser JSON válido.', null, 400);
    }

    $idPedido = null;
    if (isset($body['id_pedido']) && is_numeric($body['id_pedido']) && (int)$body['id_pedido'] > 0) {
        $idPedido = (int)$body['id_pedido'];
    } elseif (isset($body['id']) && is_numeric($body['id']) && (int)$body['id'] > 0) {
        $idPedido = (int)$body['id'];
    }

    $numeroOrden = isset($body['numero_orden']) ? trim((string)$body['numero_orden']) : null;

    if ($idPedido === null && ($numeroOrden === null || $numeroOrden === '')) {
        responder(false, 'Debe proporcionar id_pedido o numero_orden.', null, 400);
    }

    $comentario = trim((string)($body['comentario'] ?? $body['observaciones'] ?? $body['motivo'] ?? ''));
    if ($comentario === '') {
        responder(false, 'El campo comentario es requerido y no puede estar vacío.', null, 400);
    }

    if (mb_strlen($comentario, 'UTF-8') > 1000) {
        responder(false, 'El comentario no debe exceder 1000 caracteres.', null, 422, [
            'fields' => ['comentario' => 'Máximo 1000 caracteres.']
        ]);
    }

    // ── 4. Registrar comentario en tracking sin cambiar estado ─────────────
    $resultado = PedidosModel::agregarComentarioTracking(
        $idPedido,
        $numeroOrden,
        $authUserId,
        $authUserRole,
        $comentario,
        $_SERVER['REMOTE_ADDR'] ?? null
    );

    if (empty($resultado['success'])) {
        $httpCode = (int)($resultado['code'] ?? 400);
        $extra = isset($resultado['detail']) ? ['detail' => $resultado['detail']] : null;
        responder(false, $resultado['message'] ?? 'No fue posible registrar el comentario.', $extra, $httpCode);
    }

    $data = $resultado['data'];
    $fechaLocal = $data['created_at'] ?? date('Y-m-d H:i:s');
    try {
        $dt = new DateTime($fechaLocal, new DateTimeZone(date_default_timezone_get()));
        $dt->setTimezone(new DateTimeZone('America/Managua'));
        $fechaLocal = $dt->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        // Conservar formato original si falla la conversión
    }

    responder(true, "Comentario agregado al seguimiento del pedido {$data['numero_orden']}.", [
        'id_historial'  => (int)$data['id_historial'],
        'id_pedido'     => (int)$data['id_pedido'],
        'numero_orden'  => (string)$data['numero_orden'],
        'id_estado'     => (int)$data['id_estado'],
        'estado'        => $data['estado'],
        'comentario'    => $data['comentario'],
        'realizado_por' => $data['realizado_por'],
        'fecha'         => $fechaLocal,
    ], 200);
} catch (Throwable $e) {
    error_log('[api/pedidos/comentario] Error: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    responder(false, 'Error interno del servidor.', null, 500);
}
