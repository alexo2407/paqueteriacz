<?php
/**
 * AJAX endpoint para gestionar proveedores de forwarding.
 *
 * Acciones soportadas (POST):
 *   crear, actualizar, toggle, test
 *
 * GET: listar todos los proveedores
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../utils/session.php';
require_once __DIR__ . '/../utils/csrf.php';
require_once __DIR__ . '/../modelo/forwarding.php';

start_secure_session();
header('Content-Type: application/json');

// Verificar autenticación y rol admin
if (empty($_SESSION['registrado'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'No autenticado']);
    exit;
}
$rolesNombres = $_SESSION['roles_nombres'] ?? [];
$isAdmin = in_array(ROL_NOMBRE_ADMIN, $rolesNombres, true);
if (!$isAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acceso denegado']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

// ─── GET: Listar proveedores ────────────────────────────────────
if ($method === 'GET') {
    $proveedores = ForwardingModel::obtenerProveedores();
    // Ocultar credenciales sensibles en la respuesta
    foreach ($proveedores as &$p) {
        $creds = json_decode($p['credentials'] ?? '{}', true) ?: [];
        if (isset($creds['password']) && $creds['password'] !== '') {
            $creds['password'] = str_repeat('*', min(strlen((string)$creds['password']), 8));
        }
        if (isset($creds['api_key']) && $creds['api_key'] !== '') {
            $creds['api_key'] = str_repeat('*', min(strlen((string)$creds['api_key']), 8));
        }
        if (isset($creds['access_token']) && $creds['access_token'] !== '') {
            $creds['access_token'] = str_repeat('*', min(strlen((string)$creds['access_token']), 8));
        }
        if (isset($creds['account_id']) && $creds['account_id'] !== '') {
            $accStr = (string)$creds['account_id'];
            $creds['account_id_masked'] = strlen($accStr) > 2
                ? substr($accStr, 0, 2) . str_repeat('*', max(2, strlen($accStr) - 2))
                : '****';
            $creds['account_id'] = '';
        }
        if (isset($creds['userName']) && ($p['slug'] ?? '') === 'shipedge' && $creds['userName'] !== '') {
            $creds['userName'] = '';
        }
        if (isset($creds['webhook_secret']) && $creds['webhook_secret'] !== '') {
            $creds['has_webhook_secret'] = true;
            if (($p['slug'] ?? '') === 'shipedge') {
                $creds['webhook_secret'] = '********';
            }
        }
        $p['credentials_masked'] = $creds;
        unset($p['credentials']); // No enviar raw
    }
    unset($p);
    echo json_encode(['success' => true, 'data' => $proveedores]);
    exit;
}

// ─── POST: Acciones ─────────────────────────────────────────────
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $action = $input['action'] ?? '';

    switch ($action) {

        case 'crear':
            $slugNorm = strtolower(preg_replace('/[^a-z0-9_-]/', '', $input['slug'] ?? ''));
            $shipedgeCfg   = is_array($input['shipedge_config'] ?? null) ? $input['shipedge_config'] : [];
            $mlaSvCfg      = is_array($input['mailamericas_sv_config'] ?? null) ? $input['mailamericas_sv_config'] : [];
            $dovExpressCfg = is_array($input['dovexpress_config'] ?? null) ? $input['dovexpress_config'] : [];
            $isDovExpress  = ($slugNorm === 'dovexpress' || str_contains($slugNorm, 'dovexpress'));

            if ($slugNorm === 'shipedge') {
                require_once __DIR__ . '/../services/providers/ShipEdgeProvider.php';
                try {
                    $input['base_url'] = ShipEdgeProvider::normalizeBaseUrl($input['base_url'] ?? '');
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
                $accId  = trim((string)($shipedgeCfg['account_id'] ?? $input['account_id'] ?? $input['userName'] ?? ''));
                $apiKey = trim((string)($shipedgeCfg['api_key'] ?? $input['api_key'] ?? $input['password'] ?? ''));
                if (empty($input['nombre']) || $accId === '' || $apiKey === '') {
                    echo json_encode(['success' => false, 'message' => 'Para ShipEdge se requiere Nombre, AccountID y API Key.']);
                    exit;
                }
                $input['userName']    = $accId;
                $input['password']    = $apiKey;
                $input['auth_method'] = 'api_key';
            } elseif ($slugNorm === 'mailamericas_sv' || str_contains($slugNorm, 'mailamericas')) {
                require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
                $rawBaseUrl = trim((string)($input['base_url'] ?? ''));
                $tokenFromUrl = MailAmericasSVProvider::extractAccessTokenFromUrl($rawBaseUrl);
                $accessToken = trim((string)($mlaSvCfg['access_token'] ?? $input['access_token'] ?? $input['password'] ?? $tokenFromUrl));
                $input['base_url'] = MailAmericasSVProvider::normalizeBaseUrl($rawBaseUrl);
                if (empty($input['nombre']) || $accessToken === '') {
                    echo json_encode(['success' => false, 'message' => 'Para MailAmericas El Salvador se requiere Nombre y access_token.']);
                    exit;
                }
                $input['userName']    = '';
                $input['password']    = $accessToken;
                $input['auth_method'] = 'api_key';
            } elseif ($isDovExpress) {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $rawBaseUrl = trim((string)($input['base_url'] ?? ''));
                $apiKey = trim((string)($dovExpressCfg['api_key'] ?? $input['api_key'] ?? $input['password'] ?? ''));
                $input['base_url'] = DovExpressProvider::normalizeBaseUrl($rawBaseUrl);
                if (empty($input['nombre']) || $apiKey === '') {
                    echo json_encode(['success' => false, 'message' => 'Para DovExpress se requiere Nombre y api-key.']);
                    exit;
                }
                $input['userName']    = '';
                $input['password']    = $apiKey;
                $input['auth_method'] = 'api_key';
            } else {
                $required = ['nombre', 'slug', 'base_url', 'auth_method', 'password'];
                foreach ($required as $f) {
                    if (empty($input[$f])) {
                        echo json_encode(['success' => false, 'message' => "Campo requerido: $f"]);
                        exit;
                    }
                }
            }

            // userName es requerido para JWT y Basic, pero opcional para API Key (excepto ShipEdge que ya lo validó arriba)
            $authMethod = $input['auth_method'] ?? 'bearer_jwt';
            if ($authMethod === 'bearer_jwt' || $authMethod === 'basic') {
                if (empty($input['userName'])) {
                    echo json_encode(['success' => false, 'message' => "Campo requerido: userName"]);
                    exit;
                }
            }

            $credsToSave = [
                'userName'       => $input['userName'] ?? '',
                'password'       => $input['password'] ?? '',
                'webhook_secret' => !empty($input['webhook_secret']) ? $input['webhook_secret'] : bin2hex(random_bytes(16)),
            ];
            if ($slugNorm === 'shipedge') {
                $credsToSave['account_id']        = $input['userName'];
                $credsToSave['api_key']           = $input['password'];
                $credsToSave['shipping_method']   = trim((string)($shipedgeCfg['shipping_method'] ?? ''));
                $credsToSave['carrier_name']      = trim((string)($shipedgeCfg['carrier_name'] ?? ''));
                $credsToSave['store_channel']     = trim((string)($shipedgeCfg['store_channel'] ?? ''));
                $credsToSave['default_country']   = trim((string)($shipedgeCfg['default_country'] ?? ''));
                $credsToSave['currency_code']     = strtoupper(trim((string)($shipedgeCfg['currency_code'] ?? '')));
                $credsToSave['enable_sold_price'] = !empty($shipedgeCfg['enable_sold_price']);
            } elseif ($slugNorm === 'mailamericas_sv' || str_contains($slugNorm, 'mailamericas')) {
                $credsToSave['access_token'] = $input['password'];
            } elseif ($isDovExpress) {
                $credsToSave['api_key'] = $input['password'];
            }

            $defaultAuthEp = '/api/AccountApi';
            $defaultOrderEp = '/api/Orders/OrderAndOrderDetail';
            if ($slugNorm === 'shipedge') {
                $defaultAuthEp = '/ping';
                $defaultOrderEp = '/orders';
            } elseif ($slugNorm === 'mailamericas_sv' || str_contains($slugNorm, 'mailamericas')) {
                $defaultAuthEp = 'https://tracking.mlasalvador.com/api/v2/events';
                $defaultOrderEp = '/api/v1/admission';
            } elseif ($isDovExpress) {
                $defaultAuthEp = '/api/statuses';
                $defaultOrderEp = '/api/orders/create';
            }

            $id = ForwardingModel::crearProveedor([
                'nombre'         => $input['nombre'],
                'slug'           => $slugNorm,
                'base_url'       => $input['base_url'],
                'auth_endpoint'  => !empty($input['auth_endpoint']) ? $input['auth_endpoint'] : $defaultAuthEp,
                'order_endpoint' => !empty($input['order_endpoint']) ? $input['order_endpoint'] : $defaultOrderEp,
                'payload_format' => in_array($input['payload_format'] ?? '', ['json','xml','soap']) ? $input['payload_format'] : 'json',
                'auth_method'    => $authMethod,
                'credentials'    => json_encode($credsToSave, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'default_config' => buildDefaultConfig($input),
            ]);
            echo json_encode([
                'success' => $id !== false,
                'message' => $id ? 'Proveedor creado' : 'Error al crear proveedor',
                'id'      => $id,
            ]);
            break;

        case 'actualizar':
            if (empty($input['id'])) {
                echo json_encode(['success' => false, 'message' => 'ID requerido']);
                exit;
            }
            $existingProv = ForwardingModel::obtenerProveedorPorId((int)$input['id']);
            if (!$existingProv) {
                echo json_encode(['success' => false, 'message' => 'Proveedor no encontrado']);
                exit;
            }
            $slugEffective = strtolower($input['slug'] ?? $existingProv['slug'] ?? '');
            if ($slugEffective === 'shipedge' && !empty($input['base_url'])) {
                require_once __DIR__ . '/../services/providers/ShipEdgeProvider.php';
                try {
                    $input['base_url'] = ShipEdgeProvider::normalizeBaseUrl($input['base_url']);
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
            } elseif (($slugEffective === 'mailamericas_sv' || str_contains($slugEffective, 'mailamericas')) && !empty($input['base_url'])) {
                require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
                $tokFromUrl = MailAmericasSVProvider::extractAccessTokenFromUrl($input['base_url']);
                if ($tokFromUrl !== '' && empty($input['password'])) {
                    $input['password'] = $tokFromUrl;
                }
                $input['base_url'] = MailAmericasSVProvider::normalizeBaseUrl($input['base_url']);
            } elseif (($slugEffective === 'dovexpress' || str_contains($slugEffective, 'dovexpress')) && !empty($input['base_url'])) {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $input['base_url'] = DovExpressProvider::normalizeBaseUrl($input['base_url']);
            }

            $data = [];
            $fields = ['nombre', 'slug', 'base_url', 'auth_endpoint', 'order_endpoint', 'auth_method'];
            foreach ($fields as $f) {
                if (isset($input[$f])) $data[$f] = $input[$f];
            }
            // Actualizar payload_format si viene en el request
            if (!empty($input['payload_format']) && in_array($input['payload_format'], ['json','xml','soap'])) {
                $data['payload_format'] = $input['payload_format'];
            }
            // Actualizar credenciales si se proporcionan o cambian
            $creds = json_decode($existingProv['credentials'] ?? '{}', true) ?: [];
            $updateCreds = false;

            if (!empty($input['userName'])) {
                $creds['userName'] = $input['userName'];
                if ($slugEffective === 'shipedge') {
                    $creds['account_id'] = $input['userName'];
                }
                $updateCreds = true;
            }
            if (!empty($input['password'])) {
                $creds['password'] = $input['password'];
                if ($slugEffective === 'shipedge') {
                    $creds['api_key'] = $input['password'];
                } elseif ($slugEffective === 'mailamericas_sv' || str_contains($slugEffective, 'mailamericas')) {
                    $creds['access_token'] = trim((string)$input['password']);
                } elseif ($slugEffective === 'dovexpress' || str_contains($slugEffective, 'dovexpress')) {
                    $creds['api_key'] = trim((string)$input['password']);
                }
                $updateCreds = true;
            }
            if (!empty($input['webhook_secret']) && $input['webhook_secret'] !== '********' && $input['webhook_secret'] !== ($input['existing_webhook_secret'] ?? '')) {
                $creds['webhook_secret'] = $input['webhook_secret'];
                $updateCreds = true;
            }

            if ($slugEffective === 'shipedge' && !empty($input['shipedge_config']) && is_array($input['shipedge_config'])) {
                $sc = $input['shipedge_config'];
                if (!empty($sc['account_id'])) {
                    $creds['account_id'] = trim((string)$sc['account_id']);
                    $creds['userName']   = $creds['account_id'];
                }
                if (!empty($sc['api_key'])) {
                    $creds['api_key']  = trim((string)$sc['api_key']);
                    $creds['password'] = $creds['api_key'];
                }
                foreach (['shipping_method', 'carrier_name', 'store_channel', 'default_country', 'currency_code'] as $sk) {
                    if (array_key_exists($sk, $sc)) {
                        $creds[$sk] = $sk === 'currency_code'
                            ? strtoupper(trim((string)$sc[$sk]))
                            : trim((string)$sc[$sk]);
                    }
                }
                if (array_key_exists('enable_sold_price', $sc)) {
                    $creds['enable_sold_price'] = !empty($sc['enable_sold_price']);
                }
                $updateCreds = true;
            }

            if ($updateCreds) {
                $data['credentials'] = json_encode($creds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            // Mergear soap_config, c807_config y shipedge_config dentro de default_config
            $data['default_config'] = buildDefaultConfig($input, $existingProv['default_config'] ?? null);

            $ok = ForwardingModel::actualizarProveedor((int)$input['id'], $data);
            if ($ok) {
                ForwardingModel::sembrarPlantillaPorSlug((int)$input['id'], $slugEffective, false);
            }
            echo json_encode(['success' => $ok, 'message' => $ok ? 'Proveedor actualizado' : 'Error al actualizar']);
            break;

        case 'toggle':
            if (empty($input['id']) || !isset($input['activo'])) {
                echo json_encode(['success' => false, 'message' => 'ID y activo requeridos']);
                exit;
            }
            $ok = ForwardingModel::toggleProveedor((int)$input['id'], (int)$input['activo']);
            echo json_encode(['success' => $ok, 'message' => $ok ? 'Estado actualizado' : 'Error']);
            break;

        case 'test':
            $shipedgeCfg = is_array($input['shipedge_config'] ?? null) ? $input['shipedge_config'] : [];
            $testPass = $input['password'] ?? ($shipedgeCfg['api_key'] ?? '');
            $testUser = $input['userName'] ?? ($shipedgeCfg['account_id'] ?? '');
            $authMethod = $input['auth_method'] ?? '';
            $slug = $input['slug'] ?? '';
            
            if (!empty($input['id'])) {
                $existingProv = ForwardingModel::obtenerProveedorPorId((int)$input['id']);
                if ($existingProv) {
                    $creds = json_decode($existingProv['credentials'] ?? '{}', true) ?: [];
                    if (empty($testPass)) $testPass = $creds['access_token'] ?? $creds['api_key'] ?? $creds['password'] ?? '';
                    if (empty($testUser)) $testUser = $creds['account_id'] ?? $creds['userName'] ?? '';
                    if (empty($authMethod)) $authMethod = $existingProv['auth_method'] ?? '';
                    if (empty($slug)) $slug = $existingProv['slug'] ?? '';
                }
            }

            $isMlaSvTest  = ($slug === 'mailamericas_sv' || str_contains(strtolower((string)$slug), 'mailamericas'));
            $isDovExpTest = ($slug === 'dovexpress' || str_contains(strtolower((string)$slug), 'dovexpress'));
            if (empty($authMethod)) {
                $authMethod = (in_array($slug, ['hlexpress', 'shipedge'], true) || $isMlaSvTest || $isDovExpTest) ? 'api_key' : 'bearer_jwt';
            }

            if ($slug === 'shipedge') {
                require_once __DIR__ . '/../services/providers/ShipEdgeProvider.php';
                try {
                    $input['base_url'] = ShipEdgeProvider::normalizeBaseUrl($input['base_url'] ?? '');
                } catch (Exception $e) {
                    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                    exit;
                }
                if (empty($testUser) || empty($testPass)) {
                    echo json_encode(['success' => false, 'message' => 'AccountID y Key son obligatorios para probar la conexión con ShipEdge (POST /ping).']);
                    exit;
                }
            } elseif ($isMlaSvTest) {
                require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
                $rawUrl = trim((string)($input['base_url'] ?? ''));
                if (empty($testPass)) {
                    $testPass = MailAmericasSVProvider::extractAccessTokenFromUrl($rawUrl);
                }
                $input['base_url'] = MailAmericasSVProvider::normalizeBaseUrl($rawUrl);
                if (empty($testPass)) {
                    echo json_encode(['success' => false, 'message' => 'access_token es obligatorio para probar la conexión con MailAmericas El Salvador.']);
                    exit;
                }
            } elseif ($isDovExpTest) {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $input['base_url'] = DovExpressProvider::normalizeBaseUrl((string)($input['base_url'] ?? ''));
                if (empty($testPass)) {
                    echo json_encode(['success' => false, 'message' => 'api-key es obligatorio para probar la conexión con DovExpress.']);
                    exit;
                }
            } else {
                if (empty($input['base_url']) || empty($testPass)) {
                    echo json_encode(['success' => false, 'message' => 'base_url y password/API Key son requeridos']);
                    exit;
                }

                if (($authMethod === 'bearer_jwt' || $authMethod === 'basic') && empty($testUser)) {
                    echo json_encode(['success' => false, 'message' => 'userName es requerido para este método de autenticación']);
                    exit;
                }
            }
            require_once __DIR__ . '/../services/ForwardingService.php';

            // Pasar default_config y payload_format para que DynamicProvider SOAP funcione en el test
            $defaultConfig = null;
            $payloadFormat = $input['payload_format'] ?? 'json';
            $providerId    = (int)($input['id'] ?? 0);
            if (!empty($input['id']) && isset($existingProv)) {
                $defaultConfig = $existingProv['default_config'] ?? null;
                if (empty($payloadFormat) || $payloadFormat === 'json') {
                    $payloadFormat = $existingProv['payload_format'] ?? 'json';
                }
            }

            $defaultOrderEpTest = '/api/Orders/OrderAndOrderDetail';
            $defaultAuthEpTest  = '';
            if ($slug === 'shipedge') {
                $defaultOrderEpTest = '/orders';
            } elseif ($isMlaSvTest) {
                $defaultOrderEpTest = '/api/v1/admission';
            } elseif ($isDovExpTest) {
                $defaultOrderEpTest = '/api/orders/create';
                $defaultAuthEpTest  = '/api/statuses';
            } elseif ($slug === 'hlexpress') {
                $defaultOrderEpTest = '/shipments';
                $defaultAuthEpTest  = '/shipments/return-reasons';
            }
            $orderEpTest = !empty($input['order_endpoint'])
                ? $input['order_endpoint']
                : (!empty($existingProv['order_endpoint']) ? $existingProv['order_endpoint'] : $defaultOrderEpTest);
            $authEpTest = !empty($input['auth_endpoint'])
                ? $input['auth_endpoint']
                : (!empty($existingProv['auth_endpoint']) ? $existingProv['auth_endpoint'] : $defaultAuthEpTest);

            $result = ForwardingService::testConexion([
                'id'             => $providerId,
                'slug'           => $slug ?: ($input['slug'] ?? 'logispro'),
                'base_url'       => $input['base_url'],
                'auth_endpoint'  => $authEpTest,
                'order_endpoint' => $orderEpTest,
                'auth_method'    => $authMethod,
                'payload_format' => $payloadFormat,
                'default_config' => $defaultConfig,
                'credentials'    => [
                    'userName'     => $testUser,
                    'password'     => $testPass,
                    'account_id'   => $testUser,
                    'api_key'      => $testPass,
                    'access_token' => $testPass,
                ],
            ]);
            echo json_encode($result);
            break;

        case 'reconcile_shipedge':
            try {
                require_once __DIR__ . '/../services/ShipEdgeWebhookAndReconcileService.php';
                $db = (new Conexion())->conectar();
                $idProv = !empty($input['id']) ? (int)$input['id'] : null;
                $summary = ShipEdgeWebhookAndReconcileService::conciliarOrdenesPendientes($db, $idProv, 50);
                echo json_encode([
                    'success' => empty($summary['errors']),
                    'message' => sprintf(
                        'Conciliación completada: %d órdenes verificadas, %d actualizadas.',
                        $summary['orders_checked'],
                        $summary['orders_updated']
                    ),
                    'summary' => $summary,
                ]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'sincronizar_eventos_mla_sv':
            try {
                require_once __DIR__ . '/../services/MailAmericasSVSyncService.php';
                $db = (new Conexion())->conectar();
                $idProv = !empty($input['id']) ? (int)$input['id'] : null;
                $summary = MailAmericasSVSyncService::sincronizarOrdenesPendientes($db, $idProv, 100);
                echo json_encode([
                    'success' => empty($summary['errors']),
                    'message' => sprintf(
                        'Sincronización completada: %d órdenes consultadas, %d eventos nuevos, %d estados actualizados, %d notificaciones enviadas.',
                        $summary['orders_checked'],
                        $summary['events_processed'],
                        $summary['orders_updated'],
                        $summary['notifications_sent']
                    ),
                    'summary' => $summary,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'consultar_eventos_mla_sv':
            try {
                require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
                $tracking = trim((string)($input['tracking'] ?? ''));
                if ($tracking === '') {
                    echo json_encode(['success' => false, 'message' => 'Ingresa un número de tracking para consultar eventos.']);
                    exit;
                }
                $provRow = !empty($input['id']) ? ForwardingModel::obtenerProveedorPorId((int)$input['id']) : ForwardingModel::obtenerProveedorPorSlug('mailamericas_sv');
                $creds = $provRow ? (json_decode($provRow['credentials'] ?? '{}', true) ?: []) : [];
                $cfg   = $provRow ? (json_decode($provRow['default_config'] ?? '{}', true) ?: []) : [];
                if (!empty($input['password'])) {
                    $creds['access_token'] = trim((string)$input['password']);
                    $creds['password']     = $creds['access_token'];
                }
                if (!empty($input['events_endpoint'])) {
                    $cfg['events_endpoint'] = trim((string)$input['events_endpoint']);
                } elseif (!empty($provRow['auth_endpoint'])) {
                    $cfg['events_endpoint'] = $cfg['events_endpoint'] ?? $provRow['auth_endpoint'];
                }
                $baseUrl = !empty($input['base_url']) ? $input['base_url'] : ($provRow['base_url'] ?? MailAmericasSVProvider::DEFAULT_QA_BASE_URL);
                $mla = new MailAmericasSVProvider($baseUrl, $creds, $cfg);
                $res = $mla->getEvents($tracking);
                echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'sync_dovexpress_statuses':
            try {
                require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';
                $db = (new Conexion())->conectar();
                $provRow = resolveDovExpressProviderRow($input);
                $res = DovExpressWebhookAndSyncService::sincronizarCatalogoEstadosDesdeApi($db, $provRow);
                echo json_encode([
                    'success'      => true,
                    'message'      => sprintf('Catálogo DovExpress sincronizado: %d estados en API (%d nuevos, %d actualizados).', $res['total_api'], $res['nuevos'], $res['actualizados']),
                    'total_api'    => $res['total_api'],
                    'nuevos'       => $res['nuevos'],
                    'actualizados' => $res['actualizados'],
                ], JSON_UNESCAPED_UNICODE);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'get_dovexpress_webhook':
            try {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $provRow = resolveDovExpressProviderRow($input);
                $dov = new DovExpressProvider($provRow);
                $wh = $dov->getWebhook();
                echo json_encode([
                    'success' => true,
                    'webhook' => $wh,
                    'message' => $wh ? 'Webhook activo en DovExpress.' : 'Sin webhook registrado en DovExpress.',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'set_dovexpress_webhook':
            try {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $whUrl = trim((string)($input['webhook_url'] ?? $input['url'] ?? ''));
                if ($whUrl === '') {
                    echo json_encode(['success' => false, 'message' => 'Ingresa la URL absoluta del webhook.']);
                    exit;
                }
                $provRow = resolveDovExpressProviderRow($input);
                $dov = new DovExpressProvider($provRow);
                $res = $dov->setWebhook($whUrl);
                echo json_encode([
                    'success' => true,
                    'data'    => $res['data'] ?? ['url' => $whUrl],
                    'message' => 'Webhook registrado/actualizado correctamente en DovExpress.',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'delete_dovexpress_webhook':
            try {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $provRow = resolveDovExpressProviderRow($input);
                $dov = new DovExpressProvider($provRow);
                $dov->deleteWebhook();
                echo json_encode([
                    'success' => true,
                    'message' => 'Webhook eliminado en DovExpress.',
                ], JSON_UNESCAPED_UNICODE);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'reconcile_dovexpress':
            try {
                require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';
                $db = (new Conexion())->conectar();
                $idProv = !empty($input['id']) ? (int)$input['id'] : null;
                $summary = DovExpressWebhookAndSyncService::sincronizarOrdenesPendientes($db, $idProv, 100);
                echo json_encode([
                    'success' => empty($summary['errors']),
                    'message' => sprintf(
                        'Conciliación DovExpress completada: %d órdenes consultadas, %d eventos nuevos, %d estados actualizados, %d notificaciones.',
                        $summary['orders_checked'],
                        $summary['events_processed'],
                        $summary['orders_updated'],
                        $summary['notifications_sent']
                    ),
                    'summary' => $summary,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'probe_dovexpress_order':
            try {
                require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
                $ref = trim((string)($input['reference'] ?? ''));
                if ($ref === '') {
                    echo json_encode(['success' => false, 'message' => 'Ingresa un reference_id o código DOV_... para consultar.']);
                    exit;
                }
                $provRow = resolveDovExpressProviderRow($input);
                $dov = new DovExpressProvider($provRow);
                $order = $dov->getOrderByReference($ref);
                if ($order === null) {
                    echo json_encode(['success' => false, 'message' => "Orden '{$ref}' no encontrada en DovExpress (401 Orden no encontrada)."]);
                    exit;
                }
                echo json_encode([
                    'success' => true,
                    'order'   => $order,
                    'message' => 'Orden encontrada en DovExpress.',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        case 'sync_c807_catalogs':
            try {
                require_once __DIR__ . '/../services/providers/C807Provider.php';
                require_once __DIR__ . '/../services/C807CatalogService.php';

                $baseUrl = !empty($input['base_url']) ? rtrim($input['base_url'], '/') : 'https://qaapp.c807.com';
                $authEp  = !empty($input['auth_endpoint']) ? $input['auth_endpoint'] : '/admin.php/sesion/get_token';

                // Si viene ID de proveedor registrado y password vacía, recuperar credenciales guardadas
                $userName = $input['userName'] ?? '';
                $password = $input['password'] ?? '';
                if (!empty($input['id']) && empty($password)) {
                    $prov = ForwardingModel::obtenerProveedorPorId((int)$input['id']);
                    if ($prov) {
                        $c = json_decode($prov['credentials'] ?? '{}', true);
                        if (empty($userName)) $userName = $c['userName'] ?? '';
                        $password = $c['password'] ?? '';
                    }
                }

                $c807 = new C807Provider($baseUrl, ['userName' => $userName, 'password' => $password], ['auth_endpoint' => $authEp]);
                $auth = $c807->authenticate();
                $token = $auth['token'];

                $sync = C807CatalogService::sincronizarDesdeApi($baseUrl, $token);
                echo json_encode([
                    'success'                     => true,
                    'message'                     => 'Catálogos sincronizados correctamente con C807',
                    'departamentos_sincronizados' => $sync['departamentos_sincronizados'],
                    'municipios_sincronizados'    => $sync['municipios_sincronizados'],
                ]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            break;

        default:
            echo json_encode(['success' => false, 'message' => 'Acción no reconocida: ' . $action]);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Método no soportado']);

/**
 * Construir el JSON de default_config mergeando la config existente con el soap_config y c807_config del request.
 *
 * @param array       $input         Input del request
 * @param string|null $existingJson  JSON existente en la BD (para merge en actualizar)
 * @return string|null               JSON resultante o null si no hay nada que guardar
 */
function buildDefaultConfig(array $input, ?string $existingJson = null): ?string
{
    // Partir de config existente
    $config = !empty($existingJson) ? (json_decode($existingJson, true) ?: []) : [];

    // Mergear soap_config si viene en el request
    if (!empty($input['soap_config']) && is_array($input['soap_config'])) {
        $soapFields = [
            'soap_action', 'soap_namespace', 'soap_envelope_tag', 'soap_item_tag',
            'soap_response_id_tags', 'soap_auth_tag', 'soap_auth_login_tag',
            'soap_auth_pass_tag', 'soap_auth_in_body',
        ];
        foreach ($soapFields as $k) {
            if (array_key_exists($k, $input['soap_config'])) {
                $v = $input['soap_config'][$k];
                // Si es el booleano, guardarlo como 1/0
                if ($k === 'soap_auth_in_body') {
                    $config[$k] = $v ? 1 : 0;
                } elseif ($v !== '' && $v !== null) {
                    $config[$k] = $v;
                } else {
                    unset($config[$k]); // Limpiar campo vacío
                }
            }
        }
    }

    // Mergear c807_config si viene en el request
    if (!empty($input['c807_config']) && is_array($input['c807_config'])) {
        $c807Fields = [
            'tipo_entrega', 'tipo_servicio', 'unidad_medida', 'sede',
            'politica_recolecta_fecha', 'recolecta_comentario',
        ];
        foreach ($c807Fields as $k) {
            if (array_key_exists($k, $input['c807_config'])) {
                $v = $input['c807_config'][$k];
                if ($v !== '' && $v !== null) {
                    $config[$k] = $v;
                } else {
                    unset($config[$k]);
                }
            }
        }
    }

    // Mergear shipedge_config si viene en el request
    if (!empty($input['shipedge_config']) && is_array($input['shipedge_config'])) {
        $shipedgeFields = [
            'shipping_method', 'carrier_name', 'store_channel',
            'default_country', 'currency_code', 'enable_sold_price',
        ];
        foreach ($shipedgeFields as $k) {
            if (array_key_exists($k, $input['shipedge_config'])) {
                $v = $input['shipedge_config'][$k];
                if ($k === 'enable_sold_price') {
                    $config[$k] = !empty($v);
                } elseif ($v !== '' && $v !== null) {
                    $config[$k] = $k === 'currency_code' ? strtoupper(trim((string)$v)) : trim((string)$v);
                } else {
                    unset($config[$k]);
                }
            }
        }
    }

    // Mergear mailamericas_sv_config si viene en el request
    if (!empty($input['mailamericas_sv_config']) && is_array($input['mailamericas_sv_config'])) {
        $mlaStringFields = [
            'service', 'label_format', 'returns_allowed', 'delivery_duties_paid',
            'events_endpoint', 'cancel_endpoint', 'cod_currency',
            'shipper_name', 'shipper_contact_name', 'shipper_email',
            'shipper_phone', 'shipper_address1', 'shipper_city', 'shipper_state',
            'shipper_postal_code', 'shipper_country',
            'default_buyer_id', 'default_buyer_email', 'default_city', 'default_state',
            'default_postal_code', 'default_country',
            'measurement_unit', 'weight_unit', 'default_hs_code',
        ];
        if (array_key_exists('enable_cod', $input['mailamericas_sv_config'])) {
            $config['enable_cod'] = !empty($input['mailamericas_sv_config']['enable_cod']) ? 1 : 0;
        }
        $mlaFloatFields = [
            'default_height', 'default_width', 'default_length',
            'default_weight', 'default_declared_value', 'default_freight', 'default_insurance',
        ];
        foreach ($mlaStringFields as $k) {
            if (array_key_exists($k, $input['mailamericas_sv_config'])) {
                $v = trim((string)($input['mailamericas_sv_config'][$k] ?? ''));
                if ($v !== '') {
                    $config[$k] = $v;
                } else {
                    unset($config[$k]);
                }
            }
        }
        foreach ($mlaFloatFields as $k) {
            if (array_key_exists($k, $input['mailamericas_sv_config'])) {
                $v = $input['mailamericas_sv_config'][$k];
                if ($v !== '' && $v !== null && is_numeric($v)) {
                    $config[$k] = (float)$v;
                } else {
                    unset($config[$k]);
                }
            }
        }
    }

    // Mergear dovexpress_config si viene en el request
    if (!empty($input['dovexpress_config']) && is_array($input['dovexpress_config'])) {
        $dc = $input['dovexpress_config'];
        foreach (['enable_cod', 'use_pricing_matrix', 'send_expected_pickup_date', 'replicate_pod_locally'] as $boolKey) {
            if (array_key_exists($boolKey, $dc)) {
                $config[$boolKey] = !empty($dc[$boolKey]) ? 1 : 0;
            }
        }
        foreach (['payer', 'default_country', 'default_postal_code', 'district_id'] as $strKey) {
            if (array_key_exists($strKey, $dc)) {
                $v = trim((string)$dc[$strKey]);
                if ($v !== '') {
                    $config[$strKey] = ($strKey === 'payer' || $strKey === 'default_country') ? strtoupper($v) : $v;
                } else {
                    unset($config[$strKey]);
                }
            }
        }
        foreach (['default_weight_kg', 'default_length_cm', 'default_width_cm', 'default_height_cm'] as $fltKey) {
            if (array_key_exists($fltKey, $dc)) {
                $v = $dc[$fltKey];
                if ($v !== '' && $v !== null && is_numeric($v)) {
                    $config[$fltKey] = (float)$v;
                } else {
                    unset($config[$fltKey]);
                }
            }
        }
    }

    // Si el request trae un default_config JSON raw (legacy), también mergearlo
    if (!empty($input['default_config']) && is_string($input['default_config'])) {
        $rawConfig = json_decode($input['default_config'], true);
        if (is_array($rawConfig)) {
            $config = array_merge($config, $rawConfig);
        }
    }

    return !empty($config) ? json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
}

/**
 * Resolver fila de proveedor DovExpress combinando registro guardado en BD + valores temporales del modal.
 */
function resolveDovExpressProviderRow(array $input): array
{
    $provRow = !empty($input['id'])
        ? ForwardingModel::obtenerProveedorPorId((int)$input['id'])
        : ForwardingModel::obtenerProveedorPorSlug('dovexpress');

    $creds = $provRow ? (json_decode($provRow['credentials'] ?? '{}', true) ?: []) : [];
    $cfg   = $provRow ? (json_decode($provRow['default_config'] ?? '{}', true) ?: []) : [];

    if (!empty($input['password'])) {
        $creds['api_key']  = trim((string)$input['password']);
        $creds['password'] = $creds['api_key'];
    }
    if (!empty($input['api_key'])) {
        $creds['api_key']  = trim((string)$input['api_key']);
        $creds['password'] = $creds['api_key'];
    }

    return [
        'id'             => (int)($provRow['id'] ?? ($input['id'] ?? 0)),
        'nombre'         => $provRow['nombre'] ?? ($input['nombre'] ?? 'DovExpress Costa Rica'),
        'slug'           => $provRow['slug'] ?? ($input['slug'] ?? 'dovexpress'),
        'base_url'       => !empty($input['base_url']) ? $input['base_url'] : ($provRow['base_url'] ?? 'https://api.dovexpresscr.com'),
        'credentials'    => $creds,
        'default_config' => $cfg,
    ];
}
