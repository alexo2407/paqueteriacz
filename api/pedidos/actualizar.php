<?php
/**
 * POST / PUT / PATCH /api/pedidos/actualizar
 *
 * Permite actualizar campos de un pedido existente (por `id`, `id_pedido` o `numero_orden`).
 * Requiere autenticación Bearer JWT.
 *
 * Reglas de acceso:
 * - Administrador (rol=1): puede editar cualquier pedido y cualquier campo.
 * - Clientes: únicamente si tienen `usuarios.puede_editar_pedidos = 1` (bloqueado por defecto),
 *   sobre sus propios pedidos, cuando el pedido no está bloqueado ni en estado terminal,
 *   y solo sobre campos permitidos (destinatario/nombre+apellido, teléfono, correo, dirección,
 *   ubicación, coordenadas, comentario, fecha_entrega, peso, unidad_peso, bultos, etc.).
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, PUT, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'PATCH'], true)) {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Use POST, PUT o PATCH.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    require_once __DIR__ . '/../../modelo/pedido.php';
    require_once __DIR__ . '/../../controlador/pedido.php';
    require_once __DIR__ . '/../../controlador/pedidos/PedidoApiController.php';
    require_once __DIR__ . '/../../utils/permissions.php';
    require_once __DIR__ . '/../utils/responder.php';
    require_once __DIR__ . '/../utils/autenticacion.php';

    // ── 1. Autenticación Bearer JWT ────────────────────────────────────────
    $token = AuthMiddleware::obtenerTokenDeHeaders();
    if (!$token) {
        responder(false, 'Token de autorización requerido.', null, 401);
    }

    $auth = new AuthMiddleware();
    $authResult = $auth->validarToken($token);
    if (!$authResult['success']) {
        responder(false, $authResult['message'] ?? 'Token inválido o expirado.', null, 401);
    }

    $userId   = (int)($authResult['data']['id'] ?? 0);
    $userRole = (int)($authResult['data']['rol'] ?? 0);
    $isAdmin  = ($userRole === (defined('ROL_ADMIN') ? ROL_ADMIN : 1));

    // ── 2. Leer JSON Body ──────────────────────────────────────────────────
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        responder(false, 'El body debe ser JSON válido.', null, 400);
    }

    // ── 3. Identificar el pedido (id / id_pedido o numero_orden) ───────────
    $hasId = (isset($input['id_pedido']) && is_numeric($input['id_pedido']) && (int)$input['id_pedido'] > 0)
          || (isset($input['id']) && is_numeric($input['id']) && (int)$input['id'] > 0);

    $rawEditFields = $input;
    $pedidoId = 0;

    if ($hasId) {
        $pedidoId = isset($input['id_pedido']) && is_numeric($input['id_pedido'])
            ? (int)$input['id_pedido']
            : (int)$input['id'];
        unset($rawEditFields['id'], $rawEditFields['id_pedido']);
        // Si además envió numero_orden junto con id, se conserva en $rawEditFields
        // para que el validador de permisos bloquee su modificación en no-admins.
        $pedidoActual = PedidosModel::obtenerPedidoPorId($pedidoId);
    } elseif (!empty($input['numero_orden'])) {
        $numeroOrdenLookup = trim((string)$input['numero_orden']);
        unset($rawEditFields['numero_orden'], $rawEditFields['id'], $rawEditFields['id_pedido']);

        $db = (new Conexion())->conectar();
        if ($isAdmin) {
            $stmtLookup = $db->prepare('SELECT id FROM pedidos WHERE numero_orden = :num LIMIT 1');
            $stmtLookup->execute([':num' => $numeroOrdenLookup]);
        } else {
            $stmtLookup = $db->prepare(
                'SELECT id FROM pedidos WHERE numero_orden = :num AND (id_cliente = :uid OR id_proveedor = :uid2) LIMIT 1'
            );
            $stmtLookup->execute([':num' => $numeroOrdenLookup, ':uid' => $userId, ':uid2' => $userId]);
        }
        $foundId = $stmtLookup->fetchColumn();
        if ($foundId) {
            $pedidoId = (int)$foundId;
            $pedidoActual = PedidosModel::obtenerPedidoPorId($pedidoId);
        } else {
            $pedidoActual = null;
        }
    } else {
        responder(false, 'Debe proporcionar id, id_pedido o numero_orden para identificar el pedido.', null, 400);
    }

    if (!$pedidoActual) {
        responder(false, 'Pedido no encontrado o no pertenece a su cuenta.', null, 404);
    }

    // ── 4. Normalizar alias y verificar campos a actualizar ────────────────
    $apiController = new PedidoApiController();
    $editFields = $apiController->normalizarAliasesEdicion($rawEditFields);

    if (empty($editFields)) {
        responder(false, 'Debe enviar al menos un campo a actualizar.', null, 400);
    }

    // ── 5. Validar permisos de edición por cliente, estado y campos ────────
    $validacion = $apiController->validarPermisosEdicion(
        $pedidoId,
        $userId,
        $userRole,
        array_keys($editFields)
    );

    if (!$validacion['permitido']) {
        responder(false, 'ERROR_PERMISOS', ['detail' => $validacion['mensaje']], (int)($validacion['code'] ?? 403));
    }

    // ── 6. Validar tipos y reglas de los campos enviados ───────────────────
    $valDatos = $apiController->normalizarYValidarEdicion($editFields, $pedidoActual, $isAdmin);
    if (empty($valDatos['success'])) {
        responder(false, 'VALIDATION_ERROR', null, 422, ['fields' => $valDatos['fields'] ?? []]);
    }

    // ── 7. Ejecutar actualización ──────────────────────────────────────────
    $updatePayload = $valDatos['data'];
    $updatePayload['id_pedido'] = $pedidoId;

    $controller = new PedidosController();
    $result = $controller->actualizarPedido($updatePayload);

    if (!empty($result['success'])) {
        $pedidoActualizado = PedidosModel::obtenerPedidoPorId($pedidoId);
        if (!$isAdmin && is_array($pedidoActualizado)) {
            if (!canViewTracking($userId)) {
                unset($pedidoActualizado['numero_traking']);
            }
            if (!canViewCourier()) {
                unset($pedidoActualizado['courier_service']);
            } else {
                $alias = getCourierAlias();
                if (!empty($alias) && !empty($pedidoActualizado['courier_service'])) {
                    $pedidoActualizado['courier_service'] = $alias;
                }
            }
        }

        responder(true, $result['message'], [
            'id_pedido'           => $pedidoId,
            'numero_orden'        => (string)($pedidoActualizado['numero_orden'] ?? $pedidoActual['numero_orden']),
            'campos_actualizados' => array_values(array_keys($valDatos['data'])),
            'pedido'              => $pedidoActualizado,
        ], 200);
    } else {
        $httpCode = (isset($result['fields']) || ($result['message'] ?? '') === 'VALIDATION_ERROR') ? 422 : 400;
        $extra = isset($result['fields']) ? ['fields' => $result['fields']] : [];
        responder(false, $result['message'] ?? 'No fue posible actualizar el pedido.', $result['data'] ?? null, $httpCode, $extra);
    }
} catch (Throwable $e) {
    error_log('[api/pedidos/actualizar] Error: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    responder(false, 'Error interno al actualizar el pedido. Contacta al administrador si el problema persiste.', null, 500);
}
