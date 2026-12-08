<?php
/**
 * Endpoint receptor de Webhooks de DovExpress Costa Rica
 *
 * Ruta: POST /api/forwarding/webhook_dovexpress.php
 *
 * Contrato oficial DovExpress:
 *  - Header de autenticación: `api-key` con la propia API key del cliente
 *    (se ignora el header deprecado `Authorization: Basic`).
 *  - Responder siempre exactamente HTTP `200` al recibir/procesar/deduplicar
 *    (incluso 201 o 204 se consideran fallo del lado de DovExpress y no hay reintentos).
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../modelo/conexion.php';
require_once __DIR__ . '/../../modelo/forwarding.php';
require_once __DIR__ . '/../../services/DovExpressWebhookAndSyncService.php';

// 1. Validar método HTTP POST
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Método no permitido. Use POST JSON.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. Validar HTTPS en entorno de producción
$appEnv = defined('APP_ENV') ? APP_ENV : (getenv('APP_ENV') ?: 'development');
$isHttps = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
);
if ($appEnv === 'production' && !$isHttps) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Se requiere conexión segura HTTPS para el webhook de DovExpress.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3. Extraer encabezados HTTP
$headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
foreach ($_SERVER as $sKey => $sVal) {
    if (strpos($sKey, 'HTTP_') === 0) {
        $hName = str_replace('_', '-', substr($sKey, 5));
        if (!isset($headers[$hName])) {
            $headers[$hName] = $sVal;
        }
    }
}

try {
    $db = (new Conexion())->conectar();

    // 4. Obtener proveedores DovExpress configurados y autenticar header `api-key`
    $stProv = $db->query("SELECT * FROM forwarding_providers WHERE (slug = 'dovexpress' OR slug LIKE '%dovexpress%') AND activo = 1");
    $providers = $stProv ? $stProv->fetchAll(PDO::FETCH_ASSOC) : [];

    if (empty($providers)) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'message' => 'No hay proveedores DovExpress activos configurados.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $authenticatedProvider = DovExpressWebhookAndSyncService::autenticarProveedorWebhook($headers, $providers);
    if ($authenticatedProvider === null) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'No autorizado: header api-key inválido o ausente.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5. Leer y validar cuerpo JSON
    $rawPayload = file_get_contents('php://input');
    if ($rawPayload === false || trim($rawPayload) === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Cuerpo de solicitud vacío.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $payload = json_decode($rawPayload, true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Formato JSON inválido.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 6. Procesar evento y responder estrictamente HTTP 200 al confirmarlo
    $result = DovExpressWebhookAndSyncService::procesarPayloadWebhook(
        $db,
        $authenticatedProvider,
        $payload,
        $rawPayload
    );

    http_response_code((int)($result['http_code'] ?? 200));
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    error_log('webhook_dovexpress.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error interno al procesar webhook de DovExpress.',
    ], JSON_UNESCAPED_UNICODE);
}
