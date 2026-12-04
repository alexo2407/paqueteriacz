<?php
/**
 * GET / PATCH / PUT / POST /api/pedidos/permisos
 *
 * - GET: Consulta el permiso `puede_editar_pedidos`, los campos editables permitidos
 *   y los estados terminales bloqueados para el usuario autenticado (o para otro usuario
 *   si el solicitante es Administrador y envía `?id_usuario=`, `?id_cliente=` o `?email=`).
 * - PATCH / PUT / POST (Solo Admin): Habilita (`true`/`1`) o deshabilita (`false`/`0`)
 *   el permiso `puede_editar_pedidos` de un usuario identificado por `id_usuario`,
 *   `id_cliente`, `id` o `email`, registrando auditoría automática.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH'], true)) {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Método no permitido. Use GET, PATCH, PUT o POST.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Resuelve el ID de un usuario a partir de id_usuario/id_cliente/id o email.
 *
 * @param array $source Parámetros de entrada ($_GET o body JSON).
 * @return array{ok:bool, id?:int, code?:int, message?:string}
 */
function resolveTargetUserId(array $source): array
{
    $idRaw = null;
    foreach (['id_usuario', 'id_cliente', 'id'] as $key) {
        if (array_key_exists($key, $source) && $source[$key] !== '' && $source[$key] !== null) {
            $idRaw = $source[$key];
            break;
        }
    }

    if ($idRaw !== null) {
        if (is_bool($idRaw) || filter_var($idRaw, FILTER_VALIDATE_INT) === false || (int)$idRaw <= 0) {
            return [
                'ok'      => false,
                'code'    => 400,
                'message' => 'El identificador de usuario debe ser un entero positivo.'
            ];
        }
        return ['ok' => true, 'id' => (int)$idRaw];
    }

    if (array_key_exists('email', $source)) {
        $email = trim((string)$source['email']);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [
                'ok'      => false,
                'code'    => 400,
                'message' => 'Debe proporcionar un correo electrónico válido.'
            ];
        }
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare('SELECT id FROM usuarios WHERE LOWER(email) = LOWER(:email) LIMIT 1');
        $stmt->execute([':email' => $email]);
        $foundId = $stmt->fetchColumn();
        if (!$foundId) {
            return [
                'ok'      => false,
                'code'    => 404,
                'message' => 'Usuario no encontrado.'
            ];
        }
        return ['ok' => true, 'id' => (int)$foundId];
    }

    return [
        'ok'      => false,
        'code'    => 400,
        'message' => 'Debe proporcionar id_usuario, id_cliente o email para identificar al usuario.'
    ];
}

/**
 * Obtiene la lista de estados terminales bloqueados con su nombre desde BD o fallback.
 *
 * @return array<int, array{id:int, nombre:string}>
 */
function getTerminalStatesWithNames(): array
{
    $terminalIds = getTerminalOrderStatesForClientEdit();
    $fallbackNames = [
        3  => 'Entregado',
        7  => 'Devuelto',
        14 => 'Entregado-liquidado',
        15 => 'Devuelto a bodega',
        17 => 'Cancelado',
    ];

    $namesById = [];
    try {
        $db = (new Conexion())->conectar();
        $placeholders = implode(',', array_fill(0, count($terminalIds), '?'));
        $stmt = $db->prepare("SELECT id, nombre_estado FROM estados_pedidos WHERE id IN ({$placeholders})");
        $stmt->execute($terminalIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $namesById[(int)$row['id']] = (string)$row['nombre_estado'];
        }
    } catch (Throwable $e) {
        // Usar fallback estático si la consulta falla
    }

    $result = [];
    foreach ($terminalIds as $stateId) {
        $sid = (int)$stateId;
        $result[] = [
            'id'     => $sid,
            'nombre' => $namesById[$sid] ?? ($fallbackNames[$sid] ?? "Estado {$sid}"),
        ];
    }

    return $result;
}

/**
 * Valida estrictamente el flag `puede_editar_pedidos` (true/false, 1/0, '1'/'0', 'true'/'false').
 *
 * @param mixed $rawValue
 * @return int|null Retorna 1 o 0 si es válido; null si es inválido.
 */
function parseStrictEditableFlag($rawValue): ?int
{
    if (is_bool($rawValue)) {
        return $rawValue ? 1 : 0;
    }
    if (is_int($rawValue)) {
        if ($rawValue === 1) {
            return 1;
        }
        if ($rawValue === 0) {
            return 0;
        }
        return null;
    }
    if (is_string($rawValue)) {
        $normalized = strtolower(trim($rawValue));
        if ($normalized === '1' || $normalized === 'true') {
            return 1;
        }
        if ($normalized === '0' || $normalized === 'false') {
            return 0;
        }
    }
    return null;
}

try {
    require_once __DIR__ . '/../utils/autenticacion.php';
    require_once __DIR__ . '/../utils/responder.php';
    require_once __DIR__ . '/../../utils/permissions.php';
    require_once __DIR__ . '/../../modelo/usuario.php';
    require_once __DIR__ . '/../../modelo/conexion.php';
    require_once __DIR__ . '/../../controlador/pedidos/PedidoApiController.php';

    // ── 1. Autenticación Bearer JWT ────────────────────────────────────────
    $token = AuthMiddleware::obtenerTokenDeHeaders();
    if (!$token) {
        responder(false, 'Token de autorización requerido.', null, 401);
    }

    $auth = new AuthMiddleware();
    $authResult = $auth->validarToken($token);
    if (empty($authResult['success'])) {
        responder(false, $authResult['message'] ?? 'Token inválido o expirado.', null, 401);
    }

    $authUserId   = (int)($authResult['data']['id'] ?? 0);
    $authUserRole = (int)($authResult['data']['rol'] ?? 0);
    $adminRoleId  = defined('ROL_ADMIN') ? ROL_ADMIN : 1;

    $usuarioModel = new UsuarioModel();
    $authRoles    = $usuarioModel->obtenerRolesDeUsuario($authUserId);
    $isAdmin      = ($authUserRole === $adminRoleId) || in_array($adminRoleId, $authRoles['ids'] ?? [], true);

    // ── 2. GET: Consultar permisos de edición ──────────────────────────────
    if ($method === 'GET') {
        $hasFilter = isset($_GET['id_usuario']) || isset($_GET['id_cliente']) || isset($_GET['id']) || isset($_GET['email']);

        if ($hasFilter) {
            $resolved = resolveTargetUserId($_GET);
            if (empty($resolved['ok'])) {
                responder(false, $resolved['message'], null, (int)$resolved['code']);
            }
            $targetId = (int)$resolved['id'];
            if ($targetId !== $authUserId && !$isAdmin) {
                responder(
                    false,
                    'ERROR_PERMISOS',
                    ['detail' => 'Solo un Administrador puede consultar los permisos de otro usuario.'],
                    403
                );
            }
        } else {
            $targetId = $authUserId;
        }

        $targetUser = $usuarioModel->obtenerPorId($targetId);
        if (!$targetUser) {
            responder(false, 'Usuario no encontrado.', null, 404);
        }

        $targetRoles   = $usuarioModel->obtenerRolesDeUsuario($targetId);
        $targetIsAdmin = in_array($adminRoleId, $targetRoles['ids'] ?? [], true);
        $flagDb        = (int)($targetUser['puede_editar_pedidos'] ?? 0);
        $puedeEditar   = $targetIsAdmin || ($flagDb === 1);

        responder(true, 'Permisos de edición consultados correctamente.', [
            'id_usuario'                    => (int)$targetUser['id'],
            'nombre'                        => (string)($targetUser['nombre'] ?? ''),
            'email'                         => (string)($targetUser['email'] ?? ''),
            'es_admin'                      => $targetIsAdmin,
            'puede_editar_pedidos'          => $puedeEditar,
            'puede_editar_pedidos_flag'     => $flagDb,
            'puede_agregar_comentarios'     => $puedeEditar,
            'todos_los_campos'              => $targetIsAdmin,
            'campos_editables'              => $targetIsAdmin ? ['*'] : PedidoApiController::CAMPOS_EDITABLES_CLIENTE,
            'estados_terminales_bloqueados' => getTerminalStatesWithNames(),
        ], 200);
    }

    // ── 3. PATCH / PUT / POST: Activar o desactivar permiso (Solo Admin) ───
    if (!$isAdmin) {
        responder(
            false,
            'ERROR_PERMISOS',
            ['detail' => 'Solo un Administrador puede modificar el permiso puede_editar_pedidos.'],
            403
        );
    }

    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) {
        responder(false, 'El body debe ser JSON válido.', null, 400);
    }

    $resolved = resolveTargetUserId($body);
    if (empty($resolved['ok'])) {
        responder(false, $resolved['message'], null, (int)$resolved['code']);
    }
    $targetId = (int)$resolved['id'];

    $targetUser = $usuarioModel->obtenerPorId($targetId);
    if (!$targetUser) {
        responder(false, 'Usuario no encontrado.', null, 404);
    }

    if (!array_key_exists('puede_editar_pedidos', $body)) {
        responder(false, 'VALIDATION_ERROR', null, 422, [
            'fields' => [
                'puede_editar_pedidos' => 'El campo puede_editar_pedidos es requerido y debe ser booleano (true/false) o 1/0.'
            ]
        ]);
    }

    $nuevoValor = parseStrictEditableFlag($body['puede_editar_pedidos']);
    if ($nuevoValor === null) {
        responder(false, 'VALIDATION_ERROR', null, 422, [
            'fields' => [
                'puede_editar_pedidos' => 'El campo puede_editar_pedidos es requerido y debe ser booleano (true/false) o 1/0.'
            ]
        ]);
    }

    $valorAnterior = (int)($targetUser['puede_editar_pedidos'] ?? 0);
    $res = $usuarioModel->actualizarUsuario($targetId, ['puede_editar_pedidos' => $nuevoValor]);

    if (empty($res['success'])) {
        responder(false, $res['message'] ?? 'No fue posible actualizar el permiso del usuario.', null, 500);
    }

    $targetActualizado = $usuarioModel->obtenerPorId($targetId) ?: $targetUser;
    $flagActual = (int)($targetActualizado['puede_editar_pedidos'] ?? $nuevoValor);
    $accionTexto = $flagActual === 1 ? 'habilitado' : 'deshabilitado';

    responder(true, "Permiso puede_editar_pedidos {$accionTexto} correctamente para {$targetActualizado['nombre']}.", [
        'id_usuario'                => (int)$targetActualizado['id'],
        'nombre'                    => (string)($targetActualizado['nombre'] ?? ''),
        'email'                     => (string)($targetActualizado['email'] ?? ''),
        'puede_editar_pedidos'      => ($flagActual === 1),
        'puede_editar_pedidos_flag' => $flagActual,
        'valor_anterior'            => $valorAnterior,
        'actualizado'               => !empty($res['changed']),
    ], 200);
} catch (Throwable $e) {
    error_log('[api/pedidos/permisos] Error: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    responder(false, 'Error interno del servidor.', null, 500);
}
