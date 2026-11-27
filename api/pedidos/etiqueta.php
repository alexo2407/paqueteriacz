<?php
/**
 * GET /api/pedidos/etiqueta
 *
 * Endpoint protegido (Bearer JWT) para obtener la guía / etiqueta térmica en PDF
 * de uno o varios pedidos.
 *
 * Headers:
 *  - Authorization: Bearer <JWT>
 *
 * Query Params (enviar al menos uno de identificación):
 *  - id            int     ID interno del pedido (ej. ?id=100)
 *  - numero_orden  string  Número de orden del cliente (ej. ?numero_orden=ORD-1001)
 *  - ids           string  Lista separada por comas de IDs (máx. 50)
 *  - numeros_orden string  Lista separada por comas de números de orden (máx. 50)
 *
 * Opciones opcionales de formato y tamaño:
 *  - format        string  'pdf' (default, binario application/pdf) | 'base64' (JSON con pdf_base64)
 *  - download      int     1 para Content-Disposition: attachment (solo cuando format=pdf)
 *  - width / w     float   Ancho de etiqueta (default: 80)
 *  - height / h    float   Alto de etiqueta (default: 145)
 *  - unit          string  Unidad: mm | cm | in | px (default: mm; ej. width=4&height=6&unit=in)
 *  - fit           string  Ajuste: contain | fill | adapt (default: contain)
 *
 * Respuestas de error (JSON):
 *  - 400: Faltan parámetros de identificación o superan el límite
 *  - 401: Token faltante, inválido o expirado
 *  - 403: Rol sin permiso para descargar etiquetas
 *  - 404: Pedido no encontrado o no pertenece a la cuenta
 *  - 405: Método HTTP distinto a GET
 *  - 409: El pedido está en estado Cancelado (17)
 *  - 500: Error interno al generar el PDF
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../utils/autenticacion.php';
require_once __DIR__ . '/../utils/responder.php';
require_once __DIR__ . '/../../modelo/pedido.php';
require_once __DIR__ . '/../../services/ThermalLabelService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    responder(false, 'Método no permitido. Use GET.', null, 405);
}

try {
    // 1. Autenticación Bearer JWT
    $token = AuthMiddleware::obtenerTokenDeHeaders();
    if (!$token) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, 'Token de autorización requerido.', null, 401);
    }

    $auth = new AuthMiddleware();
    $validacion = $auth->validarToken($token);
    if (!$validacion['success']) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, $validacion['message'] ?? 'Token inválido o expirado.', null, 401);
    }

    $userData = $validacion['data'] ?? [];
    $userId   = (int)($userData['id'] ?? 0);
    $userRole = (int)($userData['rol'] ?? 0);

    $isAdmin = ($userRole === (defined('ROL_ADMIN') ? ROL_ADMIN : 1));
    $rolesPermitidos = [
        defined('ROL_ADMIN') ? ROL_ADMIN : 1,
        defined('ROL_VENDEDOR') ? ROL_VENDEDOR : 2,
        defined('ROL_PROVEEDOR') ? ROL_PROVEEDOR : 4, // Cliente externo (ecommerce)
        defined('ROL_CLIENTE') ? ROL_CLIENTE : 5,     // Proveedor / mensajería
    ];

    if ($userId <= 0 || !in_array($userRole, $rolesPermitidos, true)) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, 'ERROR_PERMISOS', ['detail' => 'Tu rol no tiene permiso para descargar etiquetas.'], 403);
    }

    // 2. Leer identificadores solicitados
    $ids = [];
    $numerosOrden = [];

    if (isset($_GET['id']) && $_GET['id'] !== '') {
        if (!is_numeric($_GET['id']) || (int)$_GET['id'] <= 0) {
            header('Content-Type: application/json; charset=utf-8');
            responder(false, 'El parámetro id debe ser un entero positivo.', null, 400);
        }
        $ids[] = (int)$_GET['id'];
    }

    if (isset($_GET['ids']) && trim((string)$_GET['ids']) !== '') {
        foreach (explode(',', (string)$_GET['ids']) as $rawId) {
            $val = (int)trim($rawId);
            if ($val > 0) {
                $ids[] = $val;
            }
        }
    }

    if (isset($_GET['numero_orden']) && trim((string)$_GET['numero_orden']) !== '') {
        $numerosOrden[] = trim((string)$_GET['numero_orden']);
    }

    if (isset($_GET['numeros_orden']) && trim((string)$_GET['numeros_orden']) !== '') {
        foreach (explode(',', (string)$_GET['numeros_orden']) as $rawNum) {
            $val = trim($rawNum);
            if ($val !== '') {
                $numerosOrden[] = $val;
            }
        }
    }

    $ids = array_values(array_unique($ids));
    $numerosOrden = array_values(array_unique($numerosOrden));

    if (empty($ids) && empty($numerosOrden)) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, 'Debe especificar id, numero_orden, ids o numeros_orden.', null, 400);
    }

    $maxBatch = 50;
    if (count($ids) > $maxBatch || count($numerosOrden) > $maxBatch) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, "Máximo {$maxBatch} pedidos por solicitud.", null, 400);
    }

    // 3. Consultar pedidos con control estricto de pertenencia (sin restringir a estado=1)
    $filtros = [];
    if (!empty($numerosOrden)) {
        $filtros['numeros_orden'] = $numerosOrden;
    }
    if ($isAdmin && !empty($_GET['id_cliente']) && is_numeric($_GET['id_cliente'])) {
        $filtros['id_cliente'] = (int)$_GET['id_cliente'];
    }

    $pedidos = PedidosModel::obtenerPedidosParaEtiquetas($ids, $filtros, $userId, $isAdmin, false);

    if (empty($pedidos)) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, 'Pedido no encontrado o no pertenece a su cuenta.', null, 404);
    }

    // 4. Excluir / rechazar pedidos en estado Cancelado (ID 17)
    $ID_CANCELADO = 17;
    $pedidosActivos = array_values(array_filter($pedidos, fn($p) => (int)($p['id_estado'] ?? 0) !== $ID_CANCELADO));

    if (empty($pedidosActivos)) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, 'No se puede generar etiqueta para un pedido en estado Cancelado.', null, 409);
    }

    // 5. Opciones de tamaño y formato
    $format = strtolower(trim((string)($_GET['format'] ?? 'pdf')));
    if (!in_array($format, ['pdf', 'base64'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, "Formato inválido '{$format}'. Valores permitidos: pdf, base64.", null, 400);
    }

    $labelOptions = [
        'width'  => $_GET['width']  ?? $_GET['w'] ?? null,
        'height' => $_GET['height'] ?? $_GET['h'] ?? null,
        'unit'   => $_GET['unit']   ?? 'mm',
        'fit'    => $_GET['fit']    ?? 'contain',
    ];

    // 6. Generar PDF en memoria (string binario) para capturar errores antes de emitir headers PDF
    $pdfBytes = ThermalLabelService::generarPDF($pedidosActivos, 'S', $labelOptions);

    if (!is_string($pdfBytes) || strlen($pdfBytes) === 0) {
        header('Content-Type: application/json; charset=utf-8');
        responder(false, 'No se pudo generar el documento PDF de la etiqueta.', null, 500);
    }

    $esIndividual = (count($pedidosActivos) === 1);
    $safeOrder = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)($pedidosActivos[0]['numero_orden'] ?? $pedidosActivos[0]['id']));
    $filename = $esIndividual
        ? 'Etiqueta_Orden_' . $safeOrder . '.pdf'
        : 'Etiquetas_Lote_' . date('Ymd_His') . '.pdf';

    // 7a. Salida en JSON base64
    if ($format === 'base64') {
        header('Content-Type: application/json; charset=utf-8');
        $resumenPedidos = array_map(fn($p) => [
            'id'             => (int)$p['id'],
            'numero_orden'   => (string)$p['numero_orden'],
            'numero_traking' => $p['numero_traking'] ?? null,
            'estado'         => $p['nombre_estado'] ?? null,
        ], $pedidosActivos);

        responder(true, 'Etiqueta PDF generada correctamente.', [
            'filename'        => $filename,
            'mime_type'       => 'application/pdf',
            'size_bytes'      => strlen($pdfBytes),
            'total_etiquetas' => count($pedidosActivos),
            'pedidos'         => $resumenPedidos,
            'pdf_base64'      => base64_encode($pdfBytes),
        ], 200);
    }

    // 7b. Salida binaria application/pdf
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $isDownload = isset($_GET['download']) && in_array(strtolower((string)$_GET['download']), ['1', 'true', 'yes'], true);
    $disposition = $isDownload ? 'attachment' : 'inline';

    http_response_code(200);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    header('Cache-Control: private, max-age=60');
    echo $pdfBytes;
    exit;
} catch (Throwable $e) {
    error_log('[api/pedidos/etiqueta] Error: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    header('Content-Type: application/json; charset=utf-8');
    responder(
        false,
        'Error interno al generar la etiqueta PDF.',
        (defined('DEBUG') && DEBUG) ? $e->getMessage() : null,
        500
    );
}
