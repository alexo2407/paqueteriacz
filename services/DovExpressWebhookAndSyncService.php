<?php
/**
 * DovExpressWebhookAndSyncService
 *
 * Servicio centralizado para:
 *  1. Autenticar webhooks entrantes de DovExpress validando el header `api-key`
 *     con `hash_equals()` (ignorando el header deprecado `Authorization: Basic`).
 *  2. Procesar el payload canónico `{ "data": Order }` (y defensivamente `{ "data": { orderId, statusId, userId } }`
 *     y `{ "data": null }`) de cambios de estado y POD.
 *  3. Homologar estados estrictamente por código DOV numérico (`currentStatus.code`)
 *     contra `forwarding_status_mapping`.
 *  4. Guardar eventos deduplicados en `forwarding_webhook_events` con horario
 *     `America/Costa_Rica`, soporte multi-POD (`photo` / `signature`) y réplica local opcional de imágenes S3.
 *  5. Actualizar `pedidos.id_estado` con bloqueo `FOR UPDATE` (protegiendo estados finales 3, 7, 14, 15, 17),
 *     registrar historial/auditoría, notificar usuarios y disparar webhooks salientes.
 *  6. Sincronizar catálogo (`GET /api/statuses`) y conciliar órdenes activas por polling
 *     (`GET /api/orders/reference/{reference}`), ya que DovExpress no reintenta webhooks fallidos.
 */

require_once __DIR__ . '/providers/DovExpressProvider.php';
require_once __DIR__ . '/../modelo/forwarding.php';
require_once __DIR__ . '/../modelo/auditoria.php';
require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';

class DovExpressWebhookAndSyncService
{
    public const PROVIDER_SLUG      = 'dovexpress';
    public const POD_RELATIVE_DIR   = 'cache/pods/dovexpress';
    public const FINAL_STATES       = [3, 7, 14, 15, 17]; // 3=Entregado, 7=Devuelto, 14=Entregado-liquidado, 15=Devolución-entregado a bodega, 17=Cancelado

    /**
     * Autentica un webhook entrante de DovExpress validando el header `api-key`
     * en tiempo constante contra las credenciales configuradas del proveedor.
     *
     * El header legacy `Authorization: Basic` se ignora intencionalmente por estar
     * deprecado y ser compartido entre todos los clientes.
     *
     * @param array $headers   Encabezados HTTP entrantes
     * @param array $providers Lista de filas de `forwarding_providers`
     * @return array|null Fila del proveedor autenticado o null si falla
     */
    public static function autenticarProveedorWebhook(array $headers, array $providers): ?array
    {
        $normHeaders = [];
        foreach ($headers as $k => $v) {
            $normHeaders[strtolower(trim((string)$k))] = is_array($v) ? trim((string)reset($v)) : trim((string)$v);
        }

        $incomingKey = trim((string)($normHeaders['api-key'] ?? ''));
        if ($incomingKey === '') {
            return null;
        }

        foreach ($providers as $prov) {
            if (empty($prov['activo'])) {
                continue;
            }
            $creds = is_string($prov['credentials'] ?? null)
                ? (json_decode($prov['credentials'], true) ?: [])
                : (is_array($prov['credentials'] ?? null) ? $prov['credentials'] : []);

            $expectedKey = trim((string)(
                $creds['api_key']
                ?? $creds['apiKey']
                ?? $creds['password']
                ?? ''
            ));
            if ($expectedKey !== '' && hash_equals($expectedKey, $incomingKey)) {
                return $prov;
            }
        }

        return null;
    }

    /**
     * Procesar payload JSON entrante desde POST /api/forwarding/webhook_dovexpress.php.
     */
    public static function procesarPayloadWebhook(
        PDO $db,
        array $providerRow,
        array $payload,
        string $rawPayload,
        ?callable $httpClient = null
    ): array {
        if (!array_key_exists('data', $payload)) {
            return [
                'success'   => false,
                'http_code' => 400,
                'message'   => 'Payload inválido: falta la clave "data".',
            ];
        }

        // Según OpenAPI, `data: null` ocurre si la guía dejó de existir entre el cambio y la entrega
        if ($payload['data'] === null) {
            return [
                'success'   => true,
                'http_code' => 200,
                'no_op'     => true,
                'message'   => 'Webhook recibido con data: null (no-op).',
            ];
        }

        if (!is_array($payload['data'])) {
            return [
                'success'   => false,
                'http_code' => 400,
                'message'   => 'Payload inválido: "data" debe ser un objeto JSON.',
            ];
        }

        $orderData = $payload['data'];

        // Forma mínima legacy defensiva: { "data": { "orderId": "uuid", "statusId": "uuid", "userId": "uuid" } }
        if (isset($orderData['orderId']) && !isset($orderData['currentStatus']) && !isset($orderData['code'])) {
            try {
                $provider = new DovExpressProvider($providerRow);
                if ($httpClient !== null) {
                    $provider->setHttpClient($httpClient);
                }
                $resolved = $provider->getOrderById((string)$orderData['orderId']);
                if (is_array($resolved)) {
                    $orderData = $resolved;
                } else {
                    return [
                        'success'   => true,
                        'http_code' => 200,
                        'found'     => false,
                        'message'   => 'Webhook mínimo recibido; orden no localizada vía GET /api/orders/:id.',
                    ];
                }
            } catch (Throwable $e) {
                error_log('DovExpressWebhook legacy lookup aviso: ' . $e->getMessage());
                return [
                    'success'   => true,
                    'http_code' => 200,
                    'found'     => false,
                    'message'   => 'Webhook mínimo recibido; diferido a conciliación.',
                ];
            }
        }

        return self::aplicarOrdenAPedido($db, $providerRow, $orderData, $rawPayload, 'webhook', $httpClient);
    }

    /**
     * Aplica un objeto Order canónico de DovExpress (proveniente de webhook o polling GET)
     * al pedido local correspondiente.
     */
    public static function aplicarOrdenAPedido(
        PDO $db,
        array $providerRow,
        array $orderData,
        string $rawPayload,
        string $origen = 'webhook',
        ?callable $httpClient = null
    ): array {
        $idProvider = (int)($providerRow['id'] ?? 0);
        $slug       = strtolower(trim((string)($providerRow['slug'] ?? self::PROVIDER_SLUG))) ?: self::PROVIDER_SLUG;
        $defCfg     = is_string($providerRow['default_config'] ?? null)
            ? (json_decode($providerRow['default_config'], true) ?: [])
            : (is_array($providerRow['default_config'] ?? null) ? $providerRow['default_config'] : []);
        $replicatePod = array_key_exists('replicate_pod_locally', $defCfg)
            ? filter_var($defCfg['replicate_pod_locally'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $dovCode = trim((string)($orderData['code'] ?? ''));
        $dovUuid = trim((string)($orderData['id'] ?? ''));
        $refId   = trim((string)($orderData['reference_id'] ?? ''));
        $guiaKey = $dovCode !== '' ? $dovCode : ($refId !== '' ? $refId : $dovUuid);

        $idPedido = self::localizarPedidoLocal($db, $idProvider, $dovCode, $dovUuid, $refId);

        // Si el pedido no existe localmente, registrar evento crudo para auditoría y responder 200
        $currentStatus = is_array($orderData['currentStatus'] ?? null) ? $orderData['currentStatus'] : null;
        if (!$idPedido) {
            if ($guiaKey !== '' && $currentStatus !== null) {
                $currCode = isset($currentStatus['code']) && $currentStatus['code'] !== null ? (string)(int)$currentStatus['code'] : '';
                if ($currCode !== '') {
                    self::registrarEventoSiNuevo(
                        $db,
                        $idProvider,
                        null,
                        $guiaKey,
                        $currentStatus,
                        null,
                        $rawPayload,
                        $origen,
                        $dovCode,
                        false,
                        $httpClient,
                        $orderData
                    );
                }
            }
            return [
                'success'   => true,
                'http_code' => 200,
                'found'     => false,
                'code'      => $dovCode,
                'message'   => "Evento registrado, sin pedido interno vinculado para {$guiaKey}.",
            ];
        }

        // Sincronizar guía y número de tracking si aún no estaba guardado
        self::sincronizarGuiaYTracking($db, $idPedido, $idProvider, $dovCode, $dovUuid, $refId, (string)($providerRow['nombre'] ?? 'DovExpress'));

        // Cargar mapa de estados homologados
        $statusMap = self::cargarMapaEstadosConSiembra($db, $slug);

        // Construir lista cronológica de eventos (trackingHistory + currentStatus)
        $parsedEvents  = self::construirListaEventosOrden($orderData);
        $events        = $parsedEvents['events'];
        $currSigForPod = $parsedEvents['currSigForPod'];

        $eventsRecorded = self::registrarListaEventosOrden(
            $db,
            $idProvider,
            $idPedido,
            $guiaKey,
            $events,
            $currSigForPod,
            $statusMap,
            $rawPayload,
            $origen,
            $dovCode,
            $replicatePod,
            $httpClient,
            $orderData,
            true
        );

        $result = [
            'success'         => true,
            'http_code'       => 200,
            'found'           => true,
            'id_pedido'       => $idPedido,
            'code'            => $dovCode,
            'events_recorded' => $eventsRecorded,
            'status_updated'  => false,
            'notified'        => false,
            'latest_code'     => null,
            'new_state_id'    => null,
            'new_state_name'  => null,
            'unmapped_code'   => null,
        ];

        // Evaluar transición según currentStatus.code
        $latestEv = $currentStatus;
        if ($latestEv === null && !empty($events)) {
            $last = end($events);
            $latestEv = is_array($last) ? $last : null;
        }
        if ($latestEv === null) {
            return $result;
        }

        $latestCode = isset($latestEv['code']) && $latestEv['code'] !== null ? (string)(int)$latestEv['code'] : '';
        $result['latest_code'] = $latestCode !== '' ? $latestCode : null;

        if ($latestCode === '' || !isset($statusMap[$latestCode])) {
            $result['unmapped_code'] = $latestCode !== '' ? $latestCode : null;
            return $result;
        }

        $nuevoEstadoId = (int)$statusMap[$latestCode]['id_estado_interno'];
        if ($nuevoEstadoId <= 0) {
            return $result;
        }

        $obsText = self::formatearObservacionEvento($latestEv, $origen, $dovCode, $orderData);
        $estadoAnteriorId = null;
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

            // Proteger estados finales (3=Entregado, 7=Devuelto) contra regresiones
            if (in_array($estadoAnteriorId, self::FINAL_STATES, true) && $estadoAnteriorId !== $nuevoEstadoId) {
                if ($startedTx) {
                    $db->commit();
                }
                return $result;
            }

            if ($estadoAnteriorId !== $nuevoEstadoId) {
                try {
                    $stVars = $db->prepare("SET @current_user_id = NULL, @current_observaciones = :obs");
                    $stVars->execute([':obs' => $obsText]);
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
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log("DovExpressWebhookAndSyncService::aplicarOrdenAPedido error pedido #{$idPedido}: " . $e->getMessage());
            return $result;
        }

        if ($changed) {
            $nombreEstadoNuevo = self::obtenerNombreEstado($db, $nuevoEstadoId);
            $result['status_updated'] = true;
            $result['new_state_id']   = $nuevoEstadoId;
            $result['new_state_name'] = $nombreEstadoNuevo;

            try {
                AuditoriaModel::registrar(
                    'pedidos',
                    $idPedido,
                    'actualizar',
                    null,
                    ['id_estado' => $estadoAnteriorId],
                    ['id_estado' => $nuevoEstadoId, 'dov_code' => $latestCode, 'tracking' => $dovCode, 'origen' => $origen]
                );
            } catch (Throwable $auditEx) {
                error_log('DovExpress auditoría aviso: ' . $auditEx->getMessage());
            }

            try {
                LogisticaNotifHelper::notificarPedido(
                    $idPedido,
                    LogisticaNotifHelper::ACCION_ESTADO_CAMBIADO,
                    $nombreEstadoNuevo
                );
                $result['notified'] = true;
            } catch (Throwable $notifEx) {
                error_log("DovExpress notificación aviso pedido #{$idPedido}: " . $notifEx->getMessage());
            }

            try {
                require_once __DIR__ . '/../modelo/webhook.php';
                if (class_exists('WebhookModel')) {
                    WebhookModel::dispararPorPedidoId($idPedido, $nuevoEstadoId, $obsText);
                }
            } catch (Throwable $whEx) {
                error_log("DovExpress webhook saliente aviso pedido #{$idPedido}: " . $whEx->getMessage());
            }
        }

        return $result;
    }

    /**
     * Sincroniza el catálogo de estados en vivo desde GET /api/statuses hacia forwarding_status_mapping.
     */
    public static function sincronizarCatalogoEstadosDesdeApi(PDO $db, array $providerRow, ?callable $httpClient = null): array
    {
        $provider = new DovExpressProvider($providerRow);
        if ($httpClient !== null) {
            $provider->setHttpClient($httpClient);
        }

        $statuses = $provider->getStatuses();
        $slug     = strtolower(trim((string)($providerRow['slug'] ?? self::PROVIDER_SLUG))) ?: self::PROVIDER_SLUG;

        // Asegurar base de 45 estados conocidos primero
        ForwardingModel::sembrarEstadosDovExpress($slug);

        $stChk = $db->prepare("
            SELECT id FROM forwarding_status_mapping
            WHERE provider_slug = :slug AND codigo_externo = :codigo
            LIMIT 1
        ");
        $stUpd = $db->prepare("
            UPDATE forwarding_status_mapping
            SET descripcion_externa = :desc
            WHERE id = :id
        ");
        $stIns = $db->prepare("
            INSERT INTO forwarding_status_mapping
                (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
            VALUES
                (:slug, :codigo, NULL, :desc, :id_interno, :confirmado, 1)
        ");

        $total = 0;
        $nuevos = 0;
        $actualizados = 0;

        foreach ($statuses as $st) {
            if (!is_array($st) || !isset($st['code']) || $st['code'] === null) {
                continue;
            }
            $total++;
            $codeStr = (string)(int)$st['code'];
            $nameEn  = trim((string)($st['name'] ?? ''));
            $nameEs  = trim((string)($st['name_es'] ?? ''));
            $isFinal = !empty($st['is_final']);
            $hasPhoto = !empty($st['requires_photo']);

            $desc = $nameEn !== '' && $nameEs !== '' ? "{$nameEn} — {$nameEs}" : ($nameEs ?: $nameEn);
            if ($hasPhoto) {
                $desc .= ' (Foto POD)';
            }
            $desc = mb_substr($desc, 0, 150, 'UTF-8');

            $stChk->execute([':slug' => $slug, ':codigo' => $codeStr]);
            $existId = $stChk->fetchColumn();
            if ($existId) {
                $stUpd->execute([':desc' => $desc, ':id' => (int)$existId]);
                $actualizados++;
            } else {
                // Nuevo código DOV agregado en producción: se siembra con es_confirmado=0 para revisión
                $defaultInt = $isFinal ? 7 : 2;
                $stIns->execute([
                    ':slug'       => $slug,
                    ':codigo'     => $codeStr,
                    ':desc'       => $desc,
                    ':id_interno' => $defaultInt,
                    ':confirmado' => 0,
                ]);
                $nuevos++;
            }
        }

        return [
            'success'      => true,
            'total_api'    => $total,
            'nuevos'       => $nuevos,
            'actualizados' => $actualizados,
        ];
    }

    /**
     * Concilia por polling órdenes activas enviadas a DovExpress cuyos estados no son finales.
     * Importante: DovExpress no reintenta entregas de webhook fallidas, por lo que este polling
     * garantiza consistencia de estados y PODs.
     */
    public static function sincronizarOrdenesPendientes(
        PDO $db,
        ?int $idProviderFilter = null,
        int $maxOrders = 100,
        ?callable $httpClientFactory = null
    ): array {
        $summary = [
            'providers_checked'  => 0,
            'orders_checked'     => 0,
            'events_processed'   => 0,
            'orders_updated'     => 0,
            'notifications_sent' => 0,
            'rate_limited'       => false,
            'errors'             => [],
            'details'            => [],
        ];

        $sqlProv = "SELECT * FROM forwarding_providers WHERE (slug = 'dovexpress' OR slug LIKE '%dovexpress%') AND activo = 1";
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

        $finalPlaceholders = implode(',', self::FINAL_STATES);
        $limitSql = max(1, min(500, $maxOrders));

        foreach ($providers as $provRow) {
            $summary['providers_checked']++;
            $idProvider = (int)$provRow['id'];
            $httpClient = $httpClientFactory !== null ? $httpClientFactory($provRow) : null;

            try {
                $provider = new DovExpressProvider($provRow);
                if ($httpClient !== null) {
                    $provider->setHttpClient($httpClient);
                }
            } catch (Throwable $e) {
                $summary['errors'][] = "Proveedor #{$idProvider}: " . $e->getMessage();
                continue;
            }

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
                  AND p.id_estado NOT IN ({$finalPlaceholders})
                GROUP BY p.id
                ORDER BY MAX(fl.id) DESC
                LIMIT {$limitSql}
            ");
            $stOrd->execute([':id_provider' => $idProvider]);
            $orders = $stOrd->fetchAll(PDO::FETCH_ASSOC) ?: [];

            foreach ($orders as $ord) {
                $ref = trim((string)($ord['numero_orden'] ?? ''));
                if ($ref === '') {
                    $ref = trim((string)($ord['numero_traking'] ?? ''));
                }
                if ($ref === '') {
                    $ref = trim((string)($ord['external_order_id'] ?? ''));
                }
                if ($ref === '') {
                    continue;
                }

                $summary['orders_checked']++;

                try {
                    $orderData = $provider->getOrderByReference($ref);
                } catch (Exception $e) {
                    if ((int)$e->getCode() === 429) {
                        $summary['rate_limited'] = true;
                        $summary['errors'][] = "Proveedor #{$idProvider}: Rate limit (429) alcanzado; lote pausado.";
                        break;
                    }
                    $summary['errors'][] = "Orden {$ref}: " . $e->getMessage();
                    continue;
                }

                if (!is_array($orderData)) {
                    // 401 "Orden no encontrada": se omite limpiamente sin marcar error de auth
                    continue;
                }

                $applyRes = self::aplicarOrdenAPedido(
                    $db,
                    $provRow,
                    $orderData,
                    json_encode(['data' => $orderData], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'sync',
                    $httpClient
                );

                $summary['events_processed']   += (int)($applyRes['events_recorded'] ?? 0);
                $summary['orders_updated']     += !empty($applyRes['status_updated']) ? 1 : 0;
                $summary['notifications_sent'] += !empty($applyRes['notified']) ? 1 : 0;
                $summary['details'][] = [
                    'id_pedido'      => (int)$ord['id_pedido'],
                    'numero_orden'   => $ord['numero_orden'],
                    'tracking'       => $applyRes['code'] ?? $ref,
                    'latest_code'    => $applyRes['latest_code'] ?? null,
                    'status_updated' => !empty($applyRes['status_updated']),
                    'new_state_name' => $applyRes['new_state_name'] ?? null,
                ];
            }
        }

        return $summary;
    }

    /**
     * Registra en BD los eventos y PODs recibidos desde la API de DovExpress para un pedido
     * sin alterar `pedidos.id_estado`, para que el usuario revise y aplique cambios desde el panel.
     */
    public static function registrarEventosDeOrdenSinCambiarEstado(
        PDO $db,
        array $providerRow,
        int $idPedido,
        array $orderData,
        string $origen = 'panel_sync',
        ?callable $httpClient = null
    ): array {
        $idProvider = (int)($providerRow['id'] ?? 0);
        $slug       = strtolower(trim((string)($providerRow['slug'] ?? self::PROVIDER_SLUG))) ?: self::PROVIDER_SLUG;
        $defCfg     = is_string($providerRow['default_config'] ?? null)
            ? (json_decode($providerRow['default_config'], true) ?: [])
            : (is_array($providerRow['default_config'] ?? null) ? $providerRow['default_config'] : []);
        $replicatePod = array_key_exists('replicate_pod_locally', $defCfg)
            ? filter_var($defCfg['replicate_pod_locally'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $dovCode = trim((string)($orderData['code'] ?? ''));
        $dovUuid = trim((string)($orderData['id'] ?? ''));
        $refId   = trim((string)($orderData['reference_id'] ?? ''));
        $guiaKey = $dovCode !== '' ? $dovCode : ($refId !== '' ? $refId : $dovUuid);

        self::sincronizarGuiaYTracking(
            $db,
            $idPedido,
            $idProvider,
            $dovCode,
            $dovUuid,
            $refId,
            (string)($providerRow['nombre'] ?? 'DovExpress')
        );

        $statusMap = self::cargarMapaEstadosConSiembra($db, $slug);

        $stEst = $db->prepare("SELECT id_estado FROM pedidos WHERE id = :id LIMIT 1");
        $stEst->execute([':id' => $idPedido]);
        $estadoActualId = (int)($stEst->fetchColumn() ?: 0);

        $parsedEvents  = self::construirListaEventosOrden($orderData);
        $events        = $parsedEvents['events'];
        $currentStatus = $parsedEvents['currentStatus'];
        $currSigForPod = $parsedEvents['currSigForPod'];

        $latestEv = $currentStatus;
        if ($latestEv === null && !empty($events)) {
            $last = end($events);
            $latestEv = is_array($last) ? $last : null;
        }

        $latestCode = ($latestEv !== null && isset($latestEv['code']) && $latestEv['code'] !== null)
            ? (string)(int)$latestEv['code']
            : '';
        $suggestedStateId = ($latestCode !== '' && isset($statusMap[$latestCode]))
            ? (int)$statusMap[$latestCode]['id_estado_interno']
            : null;
        if ($suggestedStateId !== null && $suggestedStateId <= 0) {
            $suggestedStateId = null;
        }

        $yaCoincide = ($suggestedStateId !== null && $suggestedStateId === $estadoActualId);
        $rawPayload = json_encode(['data' => $orderData], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $eventsRecorded = self::registrarListaEventosOrden(
            $db,
            $idProvider,
            $idPedido,
            $guiaKey,
            $events,
            $currSigForPod,
            $statusMap,
            $rawPayload,
            $origen,
            $dovCode,
            $replicatePod,
            $httpClient,
            $orderData,
            $yaCoincide
        );

        $pods = $latestEv !== null
            ? self::extraerPodEntries($latestEv, $orderData)
            : self::extraerPodEntries([], $orderData);

        return [
            'dov_code'           => $dovCode,
            'latest_code'        => $latestCode !== '' ? $latestCode : null,
            'latest_status_name' => $latestEv ? (trim((string)($latestEv['statusNameEs'] ?? $latestEv['statusName'] ?? '')) ?: null) : null,
            'latest_status_date' => $latestEv ? self::convertirFechaCostaRica($latestEv['createdAt'] ?? null) : null,
            'suggested_state_id' => $suggestedStateId,
            'events_recorded'    => $eventsRecorded,
            'total_events'       => count($events),
            'pods'               => $pods,
        ];
    }

    /**
     * Extrae entradas POD normalizadas (`type`, `url`) desde un evento de estado
     * o desde el objeto Order padre (`orderData.pod`) como respaldo.
     */
    public static function extraerPodEntries(array $ev, ?array $orderData = null): array
    {
        $rawSource = null;
        if (array_key_exists('pod', $ev) && $ev['pod'] !== null && $ev['pod'] !== [] && $ev['pod'] !== '') {
            $rawSource = $ev['pod'];
        } elseif ($orderData !== null && array_key_exists('pod', $orderData) && $orderData['pod'] !== null && $orderData['pod'] !== [] && $orderData['pod'] !== '') {
            $rawSource = $orderData['pod'];
        }

        if ($rawSource === null) {
            return [];
        }

        $entries  = [];
        $seenUrls = [];

        $collect = function ($node, ?string $hintType = null) use (&$collect, &$entries, &$seenUrls): void {
            if (is_string($node)) {
                $url = trim($node);
                if ($url !== '' && preg_match('#^https?://#i', $url) && !isset($seenUrls[$url])) {
                    $seenUrls[$url] = true;
                    $entries[] = [
                        'type' => $hintType ?: 'photo',
                        'url'  => $url,
                    ];
                }
                return;
            }
            if (!is_array($node) || empty($node)) {
                return;
            }
            if (array_key_exists('url', $node) || array_key_exists('link', $node)) {
                $url = trim((string)($node['url'] ?? $node['link'] ?? ''));
                if ($url !== '' && preg_match('#^https?://#i', $url) && !isset($seenUrls[$url])) {
                    $seenUrls[$url] = true;
                    $entries[] = [
                        'type' => (string)($node['type'] ?? $hintType ?? 'photo'),
                        'url'  => $url,
                    ];
                }
                return;
            }
            foreach ($node as $k => $v) {
                $childHint = is_string($k) ? $k : $hintType;
                $collect($v, $childHint);
            }
        };

        $collect($rawSource);
        return $entries;
    }

    /**
     * Construye observación legible para `pedidos_historial_estados`.
     */
    public static function formatearObservacionEvento(array $ev, string $origen = 'webhook', string $dovCode = '', ?array $orderData = null): string
    {
        $code   = isset($ev['code']) && $ev['code'] !== null ? (string)(int)$ev['code'] : 'EVENTO';
        $nameEs = trim((string)($ev['statusNameEs'] ?? $ev['statusName'] ?? ''));

        $header = "DovExpress [{$origen}] → [{$code}]";
        if ($nameEs !== '') {
            $header .= " {$nameEs}";
        }

        $meta = [];
        if ($dovCode !== '') {
            $meta[] = $dovCode;
        }
        $podList = self::extraerPodEntries($ev, $orderData);
        $podUrls = [];
        foreach ($podList as $p) {
            if (!empty($p['url'])) {
                $podUrls[] = (string)$p['url'];
            }
        }
        if (!empty($podUrls)) {
            $meta[] = 'POD: ' . implode(', ', $podUrls);
        }

        $obs = $header;
        if (!empty($meta)) {
            $obs .= ' (' . implode(' | ', $meta) . ')';
        }

        return mb_substr($obs, 0, 500, 'UTF-8');
    }

    /**
     * Convierte marca temporal ISO-8601 UTC de DovExpress a formato MySQL en hora de Costa Rica (UTC-6).
     */
    public static function convertirFechaCostaRica(?string $isoDate): string
    {
        $raw = trim((string)($isoDate ?? ''));
        $tzCr = new DateTimeZone(DovExpressProvider::TIMEZONE_CR);
        if ($raw !== '') {
            try {
                $dt = new DateTime($raw);
                $dt->setTimezone($tzCr);
                return $dt->format('Y-m-d H:i:s');
            } catch (Throwable $e) {}
        }
        return (new DateTime('now', $tzCr))->format('Y-m-d H:i:s');
    }

    // =========================================================================
    // MÉTODOS PRIVADOS
    // =========================================================================

    private static function localizarPedidoLocal(PDO $db, int $idProvider, string $dovCode, string $dovUuid, string $refId): ?int
    {
        // 1. Buscar en forwarding_guias del proveedor
        $conds = [];
        $params = [':id_prov' => $idProvider];
        if ($dovCode !== '') {
            $conds[] = 'numero_guia = :code';
            $params[':code'] = $dovCode;
        }
        if ($dovUuid !== '') {
            $conds[] = 'codigo_paquete = :uuid';
            $params[':uuid'] = $dovUuid;
        }
        if ($refId !== '') {
            $conds[] = 'numero_orden = :ref';
            $params[':ref'] = $refId;
        }
        if (!empty($conds)) {
            $sqlG = 'SELECT id_pedido FROM forwarding_guias WHERE id_provider = :id_prov AND (' . implode(' OR ', $conds) . ') ORDER BY id DESC LIMIT 1';
            $stG = $db->prepare($sqlG);
            $stG->execute($params);
            $pid = (int)($stG->fetchColumn() ?: 0);
            if ($pid > 0) {
                return $pid;
            }
        }

        // 2. Buscar en forwarding_log por external_order_id
        $extCands = array_values(array_filter(array_unique([$dovCode, $dovUuid])));
        if (!empty($extCands)) {
            $ph = implode(',', array_fill(0, count($extCands), '?'));
            $stL = $db->prepare("
                SELECT id_pedido FROM forwarding_log
                WHERE id_provider = ? AND external_order_id IN ({$ph})
                ORDER BY id DESC LIMIT 1
            ");
            $stL->execute(array_merge([$idProvider], $extCands));
            $pid = (int)($stL->fetchColumn() ?: 0);
            if ($pid > 0) {
                return $pid;
            }
        }

        // 3. Buscar en pedidos por numero_traking o numero_orden vinculado al proveedor/regla
        if ($dovCode !== '') {
            $stT = $db->prepare("SELECT id FROM pedidos WHERE numero_traking = :trk ORDER BY id DESC LIMIT 1");
            $stT->execute([':trk' => $dovCode]);
            $pid = (int)($stT->fetchColumn() ?: 0);
            if ($pid > 0) {
                return $pid;
            }
        }

        if ($refId !== '') {
            $stP = $db->prepare("
                SELECT p.id FROM pedidos p
                WHERE p.numero_orden = :orden
                  AND (
                      EXISTS (SELECT 1 FROM forwarding_log fl WHERE fl.id_pedido = p.id AND fl.id_provider = :id_prov1)
                      OR EXISTS (SELECT 1 FROM forwarding_rules fr WHERE fr.id_cliente = p.id_cliente AND fr.id_provider = :id_prov2 AND fr.activo = 1)
                  )
                ORDER BY p.id DESC LIMIT 1
            ");
            $stP->execute([':orden' => $refId, ':id_prov1' => $idProvider, ':id_prov2' => $idProvider]);
            $pid = (int)($stP->fetchColumn() ?: 0);
            if ($pid > 0) {
                return $pid;
            }
        }

        return null;
    }

    private static function sincronizarGuiaYTracking(
        PDO $db,
        int $idPedido,
        int $idProvider,
        string $dovCode,
        string $dovUuid,
        string $refId,
        string $providerName
    ): void {
        if ($dovCode !== '') {
            try {
                $stG = $db->prepare("
                    INSERT INTO forwarding_guias
                        (id_pedido, id_provider, numero_orden, numero_guia, codigo_paquete)
                    VALUES
                        (:id_pedido, :id_provider, :numero_orden, :numero_guia, :codigo_paquete)
                    ON DUPLICATE KEY UPDATE
                        codigo_paquete = COALESCE(VALUES(codigo_paquete), codigo_paquete),
                        updated_at     = CURRENT_TIMESTAMP
                ");
                $stG->execute([
                    ':id_pedido'      => $idPedido,
                    ':id_provider'    => $idProvider,
                    ':numero_orden'   => $refId !== '' ? $refId : (string)$idPedido,
                    ':numero_guia'    => mb_substr($dovCode, 0, 100, 'UTF-8'),
                    ':codigo_paquete' => $dovUuid !== '' ? mb_substr($dovUuid, 0, 50, 'UTF-8') : null,
                ]);
            } catch (Throwable $e) {
                error_log('DovExpress sincronizarGuiaYTracking guia aviso: ' . $e->getMessage());
            }

            try {
                $stP = $db->prepare("
                    UPDATE pedidos
                    SET numero_traking  = COALESCE(NULLIF(numero_traking, ''), :trk),
                        courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                    WHERE id = :id
                ");
                $stP->execute([
                    ':trk'     => $dovCode,
                    ':courier' => $providerName ?: 'DovExpress',
                    ':id'      => $idPedido,
                ]);
            } catch (Throwable $e) {
                error_log('DovExpress sincronizarGuiaYTracking pedido aviso: ' . $e->getMessage());
            }
        }
    }

    private static function cargarMapaEstadosConSiembra(PDO $db, string $slug): array
    {
        $statusMap = self::cargarMapaEstados($db, $slug);
        if (empty($statusMap)) {
            ForwardingModel::sembrarEstadosDovExpress($slug);
            $statusMap = self::cargarMapaEstados($db, $slug);
            if (empty($statusMap) && $slug !== self::PROVIDER_SLUG) {
                $statusMap = self::cargarMapaEstados($db, self::PROVIDER_SLUG);
            }
        }
        return $statusMap;
    }

    /**
     * Combina `trackingHistory` + `currentStatus` evitando duplicar la firma del evento actual.
     */
    public static function construirListaEventosOrden(array $orderData): array
    {
        $currentStatus = is_array($orderData['currentStatus'] ?? null) ? $orderData['currentStatus'] : null;
        $events = is_array($orderData['trackingHistory'] ?? null) ? $orderData['trackingHistory'] : [];

        if ($currentStatus !== null) {
            $currSig = ($currentStatus['code'] ?? '') . '|' . ($currentStatus['createdAt'] ?? '');
            $foundCurr = false;
            foreach ($events as $evItem) {
                if (is_array($evItem) && (($evItem['code'] ?? '') . '|' . ($evItem['createdAt'] ?? '')) === $currSig) {
                    $foundCurr = true;
                    break;
                }
            }
            if (!$foundCurr) {
                $events[] = $currentStatus;
            }
        }

        $currSigForPod = $currentStatus !== null
            ? (($currentStatus['code'] ?? '') . '|' . ($currentStatus['createdAt'] ?? ''))
            : null;

        return [
            'events'        => $events,
            'currentStatus' => $currentStatus,
            'currSigForPod' => $currSigForPod,
        ];
    }

    private static function registrarListaEventosOrden(
        PDO $db,
        int $idProvider,
        int $idPedido,
        string $guiaKey,
        array $events,
        ?string $currSigForPod,
        array $statusMap,
        string $rawPayload,
        string $origen,
        string $dovCode,
        bool $replicatePod,
        ?callable $httpClient,
        array $orderData,
        bool $marcarProcesado = true
    ): int {
        $eventsRecorded = 0;
        $totalEvents    = count($events);
        foreach ($events as $evIdx => $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $code = isset($ev['code']) && $ev['code'] !== null ? (string)(int)$ev['code'] : '';
            if ($code === '') {
                continue;
            }
            $isCurrentEv = $currSigForPod !== null
                ? ((($ev['code'] ?? '') . '|' . ($ev['createdAt'] ?? '')) === $currSigForPod)
                : ($evIdx === $totalEvents - 1);
            $mappedId = isset($statusMap[$code]) ? (int)$statusMap[$code]['id_estado_interno'] : null;
            if (self::registrarEventoSiNuevo(
                $db,
                $idProvider,
                $idPedido,
                $guiaKey,
                $ev,
                $mappedId,
                $rawPayload,
                $origen,
                $dovCode,
                $replicatePod,
                $httpClient,
                $isCurrentEv ? $orderData : null,
                $marcarProcesado
            )) {
                $eventsRecorded++;
            }
        }
        return $eventsRecorded;
    }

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
            $key = trim((string)$r['codigo_externo']);
            if ($key !== '') {
                $map[$key] = $r;
            }
        }
        return $map;
    }

    private static function registrarEventoSiNuevo(
        PDO $db,
        int $idProvider,
        ?int $idPedido,
        string $guia,
        array $ev,
        ?int $idEstadoInterno,
        string $rawPayload,
        string $origen,
        string $dovCode,
        bool $replicatePod,
        ?callable $httpClient = null,
        ?array $orderData = null,
        bool $marcarProcesado = true
    ): bool {
        try {
            $code       = isset($ev['code']) && $ev['code'] !== null ? (string)(int)$ev['code'] : '';
            $fechaMysql = self::convertirFechaCostaRica($ev['createdAt'] ?? null);

            $stDup = $db->prepare("
                SELECT id, tiene_pod, pod_info FROM forwarding_webhook_events
                WHERE id_provider = :id_prov
                  AND numero_guia = :guia
                  AND codigo_evento = :code
                  AND fecha_evento = :fecha
                LIMIT 1
            ");
            $stDup->execute([
                ':id_prov' => $idProvider,
                ':guia'    => $guia,
                ':code'    => $code,
                ':fecha'   => $fechaMysql,
            ]);
            $existing = $stDup->fetch(PDO::FETCH_ASSOC);

            // Procesar múltiples archivos POD si vienen adjuntos en el evento o en el nivel raíz del Order
            $podEntries = self::extraerPodEntries($ev, $orderData);

            if ($existing) {
                $sinPodPrevio = ((int)($existing['tiene_pod'] ?? 0) === 0 || trim((string)($existing['pod_info'] ?? '')) === '');
                if ($sinPodPrevio && !empty($podEntries)) {
                    if ($replicatePod) {
                        $podEntries = self::replicarPodLocalmente($podEntries, $dovCode ?: $guia, $code, $httpClient);
                    }
                    $podInfoUpd = json_encode($podEntries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $stUpdPod   = $db->prepare("
                        UPDATE forwarding_webhook_events
                        SET tiene_pod = 1,
                            pod_info = :pod_info,
                            observaciones = :obs
                        WHERE id = :id
                    ");
                    $stUpdPod->execute([
                        ':pod_info' => $podInfoUpd,
                        ':obs'      => self::formatearObservacionEvento($ev, $origen, $dovCode, $orderData),
                        ':id'       => (int)$existing['id'],
                    ]);
                    return true;
                }
                return false;
            }

            if ($replicatePod && !empty($podEntries)) {
                $podEntries = self::replicarPodLocalmente($podEntries, $dovCode ?: $guia, $code, $httpClient);
            }

            $tienePod = !empty($podEntries) ? 1 : 0;
            $podInfo  = $tienePod ? json_encode($podEntries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

            $nombreEstatus = mb_substr(
                trim((string)($ev['statusNameEs'] ?? $ev['statusName'] ?? $code)),
                0,
                150,
                'UTF-8'
            );

            $sanitizedRaw = DovExpressProvider::sanitizeSensitiveData($rawPayload);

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
                ':guia'      => mb_substr($guia, 0, 100, 'UTF-8'),
                ':code'      => mb_substr($code, 0, 50, 'UTF-8'),
                ':nombre'    => $nombreEstatus,
                ':fecha'     => $fechaMysql,
                ':obs'       => self::formatearObservacionEvento($ev, $origen, $dovCode, $orderData),
                ':tiene_pod' => $tienePod,
                ':pod_info'  => $podInfo,
                ':raw'       => is_string($sanitizedRaw) ? $sanitizedRaw : json_encode($sanitizedRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':procesado' => ($marcarProcesado && $idEstadoInterno) ? 1 : 0,
                ':id_estado' => $idEstadoInterno,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('DovExpressWebhookAndSyncService::registrarEventoSiNuevo aviso: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Replica localmente las fotos/firmas POD de S3 (que no llevan extensión en la URL),
     * detectando el formato desde el header Content-Type. Nunca falla ni interrumpe el flujo si hay error.
     */
    private static function replicarPodLocalmente(array $podEntries, string $guia, string $code, ?callable $httpClient = null): array
    {
        $rootDir   = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
        $targetDir = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::POD_RELATIVE_DIR);
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        $safeGuia = preg_replace('/[^A-Za-z0-9_-]/', '', $guia) ?: 'dov';
        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', $code) ?: 'ev';

        foreach ($podEntries as $idx => &$entry) {
            $url = trim((string)($entry['url'] ?? ''));
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                continue;
            }
            try {
                $body = null;
                $contentType = 'image/jpeg';

                if ($httpClient !== null) {
                    $res = call_user_func($httpClient, 'GET', $url, [], null, 5);
                    if ((int)($res['http_status'] ?? 0) === 200 && !empty($res['body'])) {
                        $body = (string)$res['body'];
                        if (!empty($res['content_type'])) {
                            $contentType = (string)$res['content_type'];
                        }
                    }
                } else {
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL            => $url,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT        => 5,
                        CURLOPT_CONNECTTIMEOUT => 3,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                    ]);
                    $resp = curl_exec($ch);
                    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $ct = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '');
                    curl_close($ch);

                    if ($httpCode === 200 && is_string($resp) && strlen($resp) >= 64) {
                        $body = $resp;
                        if ($ct !== '') {
                            $contentType = $ct;
                        }
                    }
                }

                if ($body !== null && is_dir($targetDir)) {
                    $ext = 'jpg';
                    if (stripos($contentType, 'png') !== false) {
                        $ext = 'png';
                    } elseif (stripos($contentType, 'webp') !== false) {
                        $ext = 'webp';
                    } elseif (stripos($contentType, 'gif') !== false) {
                        $ext = 'gif';
                    } elseif (strncmp($body, "\x89PNG", 4) === 0) {
                        $ext = 'png';
                    } elseif (strncmp($body, "\xFF\xD8\xFF", 3) === 0) {
                        $ext = 'jpg';
                    } elseif (strncmp($body, 'GIF8', 4) === 0) {
                        $ext = 'gif';
                    } elseif (strlen($body) >= 12 && substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') {
                        $ext = 'webp';
                    }
                    $typeTag  = preg_replace('/[^a-z0-9]/', '', strtolower((string)($entry['type'] ?? 'photo'))) ?: 'photo';
                    $fileName = "{$safeGuia}_{$safeCode}_{$typeTag}_{$idx}." . $ext;
                    $absPath  = $targetDir . DIRECTORY_SEPARATOR . $fileName;
                    if (@file_put_contents($absPath, $body) !== false) {
                        $entry['local_path']   = self::POD_RELATIVE_DIR . '/' . $fileName;
                        $entry['content_type'] = $contentType;
                    }
                }
            } catch (Throwable $e) {
                error_log('DovExpress replicarPodLocalmente aviso: ' . $e->getMessage());
            }
        }
        unset($entry);

        return $podEntries;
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
                $stCheck = $db->prepare("
                    SELECT id FROM pedidos_historial_estados
                    WHERE id_pedido = :id_pedido
                      AND id_estado_nuevo = :id_estado
                      AND created_at >= (NOW() - INTERVAL 3 SECOND)
                    ORDER BY id DESC LIMIT 1
                ");
                $stCheck->execute([
                    ':id_pedido' => $idPedido,
                    ':id_estado' => $idEstadoNuevo,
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
        } catch (Throwable $e) {
            error_log('DovExpress registrarHistorialEstado aviso: ' . $e->getMessage());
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
        } catch (Throwable $e) {}

        $fallback = [
            1  => 'En bodega',
            2  => 'En ruta o proceso',
            3  => 'Entregado',
            4  => 'Reprogramado',
            6  => 'No hay quien reciba en domicilio',
            7  => 'Devuelto',
            8  => 'Domicilio no encontrado',
            9  => 'Rechazado',
            10 => 'No puede pagar recaudo',
            11 => 'Pendiente recolección por mensajería',
            12 => 'Recolectado por mensajería',
            13 => 'Traslado a punto de distribución',
            16 => 'Incidencia',
        ];
        return $fallback[$idEstado] ?? ('Estado #' . $idEstado);
    }
}
