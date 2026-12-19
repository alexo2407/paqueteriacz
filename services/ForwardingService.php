<?php
/**
 * ForwardingService
 *
 * Servicio orquestador que evalúa si un pedido debe ser reenviado a
 * proveedores externos y ejecuta el forwarding.
 *
 * Flujo:
 *  1. evaluarYReenviar($idPedido, $idCliente) — punto de entrada principal
 *  2. Busca reglas activas para el cliente
 *  3. Por cada regla, instancia el provider correspondiente
 *  4. Ejecuta authenticate() + createOrder()
 *  5. Registra resultado en forwarding_log
 *  6. Si falla y FORWARDING_SYNC_MODE = true, encola en logistics_queue
 */

require_once __DIR__ . '/../modelo/forwarding.php';

class ForwardingService
{
    /**
     * Mapa de slugs a clases de providers.
     * Para agregar un nuevo proveedor, solo añadir aquí y crear la clase.
     */
    private static $providerMap = [
        'logispro'        => 'LogisProProvider',
        'hlexpress'       => 'HLExpressProvider',
        'caex'            => 'CAEXProvider',
        'c807'            => 'C807Provider',
        'shipedge'        => 'ShipEdgeProvider',
        'mailamericas_sv' => 'MailAmericasSVProvider',
        'dovexpress'      => 'DovExpressProvider',
        'dynamic'         => 'DynamicProvider',  // Motor dinámico configurable por UI
    ];

    /**
     * Evaluar si un pedido debe ser reenviado y ejecutar el forwarding.
     *
     * @param int $idPedido ID del pedido recién creado
     * @param int $idCliente ID del cliente dueño del pedido
     * @param bool $fromQueue Indica si viene de la cola en segundo plano
     * @param bool $forceDispatch Si true, ignora modo_envio='manual' y despacha inmediatamente
     * @return array|null Resultados del forwarding o null si no aplica
     */
    public static function evaluarYReenviar($idPedido, $idCliente, $fromQueue = false, $forceDispatch = false)
    {
        if (!$idCliente || $idCliente <= 0) return null;

        // Obtener reglas activas para este cliente
        $reglas = ForwardingModel::obtenerReglasActivasPorCliente($idCliente);
        if (empty($reglas)) {
            error_log("ForwardingService::evaluarYReenviar: sin reglas activas para id_cliente={$idCliente}, id_pedido={$idPedido}. Forwarding omitido.");
            return null;
        }

        // Obtener datos del pedido
        $pedido = ForwardingModel::obtenerPedidoParaForwarding($idPedido);
        if (!$pedido) {
            error_log("ForwardingService: pedido $idPedido no encontrado para forwarding");
            return null;
        }

        // Aislamiento estricto entre clientes: verificar que el pedido pertenezca al cliente de la regla
        if (!empty($pedido['id_cliente']) && (int)$pedido['id_cliente'] !== (int)$idCliente) {
            error_log("ForwardingService::evaluarYReenviar: bloqueo por aislamiento de cliente (pedido id_cliente={$pedido['id_cliente']} != regla id_cliente={$idCliente}).");
            return null;
        }

        $resultados = [];

        foreach ($reglas as $regla) {
            // Evitar doble envío: si ya existe un log exitoso para este pedido+regla, omitir.
            if (ForwardingModel::yaFueEnviadoExitosamente((int)$idPedido, (int)$regla['id'])) {
                error_log("ForwardingService: pedido {$idPedido} ya fue enviado exitosamente a {$regla['slug']} (regla {$regla['id']}). Omitido.");
                $resultados[] = [
                    'provider' => $regla['slug'],
                    'success'  => true,
                    'skipped'  => true,
                    'message'  => 'Forwarding omitido: el pedido ya fue enviado exitosamente anteriormente.',
                ];
                continue;
            }

            // Si la regla está en modo 'manual' (Retener en Cola) y no es un despacho manual forzado:
            if (!$forceDispatch && ($regla['modo_envio'] ?? 'auto') === 'manual') {
                $motivoPausa = 'Retenido en cola (Regla en Modo Manual) — Listo para despachar o cambiar de courier.';
                $logPausaId = ForwardingModel::registrarOActualizarPausa(
                    (int)$idPedido,
                    (int)$regla['id_provider'],
                    (int)$regla['id'],
                    $motivoPausa
                );
                $resultados[] = [
                    'provider' => $regla['slug'],
                    'success'  => true,
                    'paused'   => true,
                    'skipped'  => true,
                    'log_id'   => $logPausaId,
                    'message'  => $motivoPausa,
                ];
                continue;
            }

            // Si la regla está en modo 'scheduled' (Envíos Programados por Horarios de Corte) y no es un despacho forzado:
            if (!$forceDispatch && ($regla['modo_envio'] ?? 'auto') === 'scheduled') {
                require_once __DIR__ . '/ForwardingScheduleService.php';
                $corte = ForwardingScheduleService::calcularProximoCorte($regla['schedule_config'] ?? null);
                $motivoProg = "Programado para corte {$corte['cutoff_hhmm']} ({$corte['timezone']}) — {$corte['local_label']}";
                $logProgId = ForwardingModel::registrarOActualizarProgramado(
                    (int)$idPedido,
                    (int)$regla['id_provider'],
                    (int)$regla['id'],
                    $corte['utc'],
                    $motivoProg,
                    $corte
                );
                $resultados[] = [
                    'provider'              => $regla['slug'],
                    'success'               => true,
                    'scheduled'             => true,
                    'skipped'               => true,
                    'log_id'                => $logProgId,
                    'scheduled_dispatch_at' => $corte['utc'],
                    'scheduled_local_label' => $corte['local_label'],
                    'message'               => $motivoProg,
                ];
                continue;
            }

            // Skip limpio: HL Express requiere code_city para crear el envío.
            // Si todavía no está asignado, se registra en cola ('paused') para que sea visible y redirigible en caliente.
            if (($regla['slug'] ?? '') === 'hlexpress' && empty($pedido['code_city'])) {
                error_log("ForwardingService: pedido {$idPedido} diferido en cola para hlexpress (sin code_city).");
                $motivoHL = 'En cola (HL Express sin code_city) — Asigna code_city o redirige a otro courier.';
                $logPausaId = ForwardingModel::registrarOActualizarPausa(
                    (int)$idPedido,
                    (int)$regla['id_provider'],
                    (int)$regla['id'],
                    $motivoHL
                );
                $resultados[] = [
                    'provider' => 'hlexpress',
                    'success'  => false,
                    'paused'   => true,
                    'skipped'  => true,
                    'log_id'   => $logPausaId,
                    'message'  => 'Forwarding diferido: se enviará cuando el proveedor asigne el código de ciudad (code_city) o se redirija manualmente.',
                ];
                continue;
            }

            $resultado = self::ejecutarForwarding($pedido, $regla, $fromQueue);
            $resultados[] = $resultado;
        }

        return $resultados;
    }

    /**
     * Evaluar y reenviar un lote de pedidos recién importados masivamente (CSV/Excel).
     * Si el proveedor soporta despacho en lote (como C807), se agrupan en una única
     * solicitud con un solo código de recolección para todo el lote.
     * Si la regla está en modo 'manual', todos los pedidos del lote se retienen en cola ('paused').
     *
     * @param array $todosPedidosCreados Array de pedidos creados [['id' => int, 'numero_orden' => string, 'id_cliente' => int, ...]]
     * @return array Resumen de resultados de forwarding por lote
     */
    public static function evaluarYReenviarLote(array $todosPedidosCreados): array
    {
        if (empty($todosPedidosCreados) || !defined('FORWARDING_ENABLED') || !FORWARDING_ENABLED) {
            return [];
        }

        // Agrupar pedidos por id_cliente
        $pedidosPorCliente = [];
        foreach ($todosPedidosCreados as $ped) {
            $idCliente = (int)($ped['id_cliente'] ?? 0);
            if ($idCliente > 0) {
                $pedidosPorCliente[$idCliente][] = $ped;
            }
        }

        $resumenLote = [];

        foreach ($pedidosPorCliente as $idCliente => $pedidosCliente) {
            $reglas = ForwardingModel::obtenerReglasActivasPorCliente($idCliente);
            if (empty($reglas)) {
                error_log("ForwardingService::evaluarYReenviarLote: sin reglas activas para cliente {$idCliente}. Forwarding omitido.");
                continue;
            }

            foreach ($reglas as $regla) {
                $slug = $regla['slug'] ?? '';

                // Si la regla está en modo 'manual', registrar todo el lote en cola ('paused') sin llamar a la API
                if (($regla['modo_envio'] ?? 'auto') === 'manual') {
                    $retenidos = 0;
                    foreach ($pedidosCliente as $ped) {
                        $idPed = (int)($ped['id'] ?? 0);
                        if ($idPed > 0 && !ForwardingModel::yaFueEnviadoExitosamente($idPed, (int)$regla['id'])) {
                            ForwardingModel::registrarOActualizarPausa(
                                $idPed,
                                (int)$regla['id_provider'],
                                (int)$regla['id'],
                                'Retenido en cola (Regla en Modo Manual) — Listo para despachar o cambiar de courier.'
                            );
                            $retenidos++;
                        }
                    }
                    $resumenLote[] = [
                        'provider' => $slug,
                        'mode'     => 'manual_paused',
                        'success'  => true,
                        'paused'   => true,
                        'count'    => $retenidos,
                        'message'  => "{$retenidos} pedidos retenidos en cola de Forwarding (Modo Manual).",
                    ];
                    continue;
                }

                // Si la regla está en modo 'scheduled', retener todo el lote para el próximo corte programado
                if (($regla['modo_envio'] ?? 'auto') === 'scheduled') {
                    require_once __DIR__ . '/ForwardingScheduleService.php';
                    $corte = ForwardingScheduleService::calcularProximoCorte($regla['schedule_config'] ?? null);
                    $motivoProg = "Programado para corte {$corte['cutoff_hhmm']} ({$corte['timezone']}) — {$corte['local_label']}";
                    $programados = 0;
                    foreach ($pedidosCliente as $ped) {
                        $idPed = (int)($ped['id'] ?? 0);
                        if ($idPed > 0 && !ForwardingModel::yaFueEnviadoExitosamente($idPed, (int)$regla['id'])) {
                            ForwardingModel::registrarOActualizarProgramado(
                                $idPed,
                                (int)$regla['id_provider'],
                                (int)$regla['id'],
                                $corte['utc'],
                                $motivoProg,
                                $corte
                            );
                            $programados++;
                        }
                    }
                    $resumenLote[] = [
                        'provider'              => $slug,
                        'mode'                  => 'scheduled',
                        'success'               => true,
                        'scheduled'             => true,
                        'count'                 => $programados,
                        'scheduled_dispatch_at' => $corte['utc'],
                        'scheduled_local_label' => $corte['local_label'],
                        'message'               => "{$programados} pedidos programados para corte {$corte['local_label']}.",
                    ];
                    continue;
                }

                $provider = self::crearProvider($regla);

                // Si el proveedor tiene soporte para despacho en lote (ej. C807Provider)
                if (method_exists($provider, 'createOrdersBatch')) {
                    $res = self::ejecutarForwardingLote($pedidosCliente, $regla, $provider);
                    $resumenLote[] = $res;
                } else {
                    // Proveedores tradicionales individuales (LogisPro, CAEX, HL Express)
                    $syncMode = defined('FORWARDING_SYNC_MODE') && FORWARDING_SYNC_MODE && count($pedidosCliente) <= 50;
                    foreach ($pedidosCliente as $ped) {
                        if ($syncMode) {
                            self::evaluarYReenviar((int)$ped['id'], $idCliente);
                        } else {
                            if (file_exists(__DIR__ . '/LogisticsQueueService.php')) {
                                require_once __DIR__ . '/LogisticsQueueService.php';
                                LogisticsQueueService::queue('forwarding_eval', $ped['id'], [
                                    'id_cliente' => $idCliente
                                ]);
                            }
                        }
                    }
                    $resumenLote[] = [
                        'provider' => $slug,
                        'mode'     => 'individual',
                        'count'    => count($pedidosCliente),
                    ];
                }
            }
        }

        return $resumenLote;
    }

    /**
     * Ejecutar el forwarding en lote para un conjunto de pedidos y una regla batch (como C807).
     *
     * @param array $pedidosBasicos Array de pedidos recién creados (con 'id', 'numero_orden', etc.)
     * @param array $regla Datos de la regla de forwarding
     * @param BaseProvider $provider Instancia del proveedor (ej. C807Provider)
     * @return array Resumen de la ejecución en lote
     */
    public static function ejecutarForwardingLote(array $pedidosBasicos, array $regla, $provider): array
    {
        $slug = $regla['slug'] ?? 'unknown';

        // 1. Filtrar los que ya fueron enviados previamente
        $pedidosPendientes = [];
        foreach ($pedidosBasicos as $pb) {
            $idPed = (int)($pb['id'] ?? 0);
            if ($idPed > 0 && !ForwardingModel::yaFueEnviadoExitosamente($idPed, (int)$regla['id'])) {
                $pedidosPendientes[] = $pb;
            } else {
                error_log("ForwardingService::ejecutarForwardingLote: Pedido {$idPed} ya enviado previamente a {$slug}. Omitido.");
            }
        }

        if (empty($pedidosPendientes)) {
            return [
                'provider' => $slug,
                'success'  => true,
                'skipped'  => true,
                'message'  => 'Todos los pedidos del lote ya fueron enviados exitosamente con anterioridad.',
            ];
        }

        // 2. Cargar información completa de cada pedido para forwarding
        $pedidosCompletos = [];
        $preLogIdsPorPedido = [];
        foreach ($pedidosPendientes as $pb) {
            $idP = (int)$pb['id'];
            if (!empty($pb['_log_id'])) {
                $preLogIdsPorPedido[$idP] = (int)$pb['_log_id'];
            }
            $pComp = ForwardingModel::obtenerPedidoParaForwarding($idP);
            if ($pComp) {
                $pedidosCompletos[] = $pComp;
            }
        }

        if (empty($pedidosCompletos)) {
            return [
                'provider' => $slug,
                'success'  => false,
                'message'  => 'No se pudieron cargar los datos completos de los pedidos para forwarding.',
            ];
        }

        try {
            // 3. Autenticación con el proveedor
            $authData = $provider->authenticate();

            // 4. Dividir en chunks si el lote es muy grande (máximo 100 pedidos por solicitud)
            $chunks = array_chunk($pedidosCompletos, 100);
            $totalExitosos = 0;
            $totalFallidos = 0;
            $recolectas = [];

            foreach ($chunks as $chunk) {
                // Registrar o reutilizar log en estado 'pending' para cada pedido del chunk
                $logIdsPorOrden = [];
                foreach ($chunk as $p) {
                    $idPedChunk = (int)$p['id'];
                    $existingLogId = $preLogIdsPorPedido[$idPedChunk] ?? null;
                    if (!$existingLogId) {
                        try {
                            $dbChk = (new Conexion())->conectar();
                            $stChk = $dbChk->prepare("SELECT id FROM forwarding_log WHERE id_pedido = :pid AND status IN ('paused', 'scheduled') ORDER BY id DESC LIMIT 1");
                            $stChk->execute([':pid' => $idPedChunk]);
                            $existingLogId = (int)($stChk->fetchColumn() ?: 0) ?: null;
                        } catch (Exception $ignored) {}
                    }

                    if ($existingLogId) {
                        ForwardingModel::actualizarLog($existingLogId, [
                            'id_provider'     => (int)$regla['id_provider'],
                            'id_rule'         => (int)($regla['id'] ?? 0),
                            'status'          => 'pending',
                            'request_payload' => 'Preparando despacho en lote (' . $slug . ')...',
                            'error_message'   => null,
                        ]);
                        $logId = $existingLogId;
                    } else {
                        $logId = ForwardingModel::registrarLog([
                            'id_pedido'       => $idPedChunk,
                            'id_provider'     => (int)$regla['id_provider'],
                            'id_rule'         => (int)($regla['id'] ?? 0),
                            'status'          => 'pending',
                            'request_payload' => 'Preparando despacho en lote (' . $slug . ')...',
                        ]);
                    }
                    $logIdsPorOrden[(string)$p['numero_orden']] = $logId;
                }

                try {
                    $batchResult = $provider->createOrdersBatch($chunk, $authData);
                    $recolecta = $batchResult['recolecta'] ?? null;
                    if ($recolecta) {
                        $recolectas[] = $recolecta;
                    }
                    $porOrden      = $batchResult['por_orden'] ?? [];
                    $erroresMapeo  = $batchResult['errores_mapeo'] ?? [];
                    $jsonPayload   = $batchResult['request_payload'] ?? null;

                    foreach ($chunk as $p) {
                        $numOrden = (string)$p['numero_orden'];
                        $logId    = $logIdsPorOrden[$numOrden] ?? null;
                        if (!$logId) continue;

                        if (isset($porOrden[$numOrden]) && !empty($porOrden[$numOrden])) {
                            $guiasEstaOrden = $porOrden[$numOrden];
                            $guiasNums = array_filter(array_map(fn($g) => $g['guia'] ?? null, $guiasEstaOrden));
                            $extId = implode(', ', $guiasNums);

                            ForwardingModel::actualizarLog($logId, [
                                'status'            => 'success',
                                'http_status'       => $batchResult['http_status'] ?? 200,
                                'external_order_id' => $extId,
                                'response_payload'  => json_encode([
                                    'recolecta' => $recolecta,
                                    'guias'     => $guiasEstaOrden,
                                ], JSON_UNESCAPED_UNICODE),
                                'request_payload'   => $jsonPayload,
                                'error_message'     => null,
                            ]);
                            ForwardingModel::marcarLogsPreviosResueltos((int)$p['id'], (int)$regla['id'], (int)$logId);

                            // Sincronizar tracking y courier en la tabla pedidos
                            if ($extId !== '') {
                                try {
                                    $dbPed = (new Conexion())->conectar();
                                    $stUpd = $dbPed->prepare("
                                        UPDATE pedidos 
                                        SET numero_traking = :traking
                                        WHERE id = :id AND (numero_traking IS NULL OR numero_traking = '')
                                    ");
                                    $stUpd->execute([
                                        ':traking' => $extId,
                                        ':id'      => (int)$p['id'],
                                    ]);
                                } catch (Exception $exUpd) {
                                    error_log("ForwardingService::ejecutarForwardingLote error al actualizar tracking en pedidos: " . $exUpd->getMessage());
                                }
                            }

                            $totalExitosos++;
                        } elseif (isset($erroresMapeo[$numOrden])) {
                            ForwardingModel::actualizarLog($logId, [
                                'status'          => 'failed',
                                'http_status'     => 422,
                                'error_message'   => substr($erroresMapeo[$numOrden], 0, 1000),
                                'request_payload' => $jsonPayload,
                            ]);
                            $totalFallidos++;
                        } else {
                            ForwardingModel::actualizarLog($logId, [
                                'status'           => 'failed',
                                'http_status'      => 200,
                                'error_message'    => 'El proveedor no incluyó la guía para esta orden en la respuesta del lote.',
                                'response_payload' => json_encode($batchResult['response'] ?? [], JSON_UNESCAPED_UNICODE),
                                'request_payload'  => $jsonPayload,
                            ]);
                            $totalFallidos++;
                        }
                    }

                } catch (Throwable $chunkEx) {
                    error_log("ForwardingService::ejecutarForwardingLote error en chunk de {$slug}: " . $chunkEx->getMessage());
                    $httpStatus = $chunkEx->getCode() ?: 500;
                    $rawResp = method_exists($provider, 'getLastResponse') ? ($provider->getLastResponse()['body'] ?? null) : null;

                    foreach ($chunk as $p) {
                        $numOrden = (string)$p['numero_orden'];
                        $logId    = $logIdsPorOrden[$numOrden] ?? null;
                        if ($logId) {
                            ForwardingModel::actualizarLog($logId, [
                                'status'           => 'failed',
                                'http_status'      => $httpStatus,
                                'error_message'    => substr($chunkEx->getMessage(), 0, 1000),
                                'response_payload' => $rawResp,
                            ]);
                        }
                        $totalFallidos++;
                        // Si es modo sync y falla el batch por red/servidor, encolar reintento
                        if ($httpStatus < 400 || $httpStatus >= 500 || $httpStatus === 429) {
                            self::encolarReintento((int)$p['id'], $regla, $chunkEx->getMessage());
                        }
                    }
                }
            }

            return [
                'provider'       => $slug,
                'success'        => $totalFallidos === 0,
                'total_orders'   => count($pedidosCompletos),
                'successful'     => $totalExitosos,
                'failed'         => $totalFallidos,
                'recolectas'     => array_values(array_unique($recolectas)),
                'message'        => "Lote procesado para {$slug}: {$totalExitosos} guías generadas exitosamente" . (!empty($recolectas) ? " bajo recolección: " . implode(', ', array_unique($recolectas)) : "") . ($totalFallidos > 0 ? " ({$totalFallidos} fallidas)" : ""),
            ];

        } catch (Throwable $e) {
            error_log("ForwardingService::ejecutarForwardingLote fallo general [{$slug}]: " . $e->getMessage());
            return [
                'provider' => $slug,
                'success'  => false,
                'message'  => 'Error al inicializar lote: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Ejecutar el forwarding de un pedido a un proveedor según una regla.
     *
     * @param array $pedido Datos del pedido
     * @param array $regla Regla con datos del proveedor (JOIN)
     * @param bool $fromQueue Indica si se está ejecutando desde la cola de reintentos
     * @return array Resultado: ['provider' => slug, 'success' => bool, 'message' => string, ...]
     */
    private static function ejecutarForwarding(array $pedido, array $regla, $fromQueue = false, $logIdToUpdate = null)
    {
        $slug     = $regla['slug'];
        $logData = [
            'id_pedido'   => $pedido['id'],
            'id_provider' => $regla['id_provider'],
            'id_rule'     => $regla['id'] ?? 0,
            'status'      => 'pending',
        ];

        $logId = null;
        $currentAttempts = 1;

        try {
            $dbChk = (new Conexion())->conectar();
            if ($logIdToUpdate) {
                $stAtt = $dbChk->prepare("SELECT attempts, status FROM forwarding_log WHERE id = :id");
                $stAtt->execute([':id' => $logIdToUpdate]);
                $rowAtt = $stAtt->fetch(PDO::FETCH_ASSOC);
                if ($rowAtt) {
                    $prevAtt = (int)($rowAtt['attempts'] ?? 0);
                    $currentAttempts = (in_array($rowAtt['status'], ['paused', 'scheduled'], true) && $prevAtt === 0) ? 1 : max(1, $prevAtt) + 1;
                    $logId = (int)$logIdToUpdate;
                }
            } else {
                // Si existe un log en estado 'paused' o 'scheduled' para este pedido, reutilizarlo en lugar de duplicar fila
                $stPaused = $dbChk->prepare("SELECT id FROM forwarding_log WHERE id_pedido = :pid AND status IN ('paused', 'scheduled') ORDER BY id DESC LIMIT 1");
                $stPaused->execute([':pid' => (int)$pedido['id']]);
                $pausedId = (int)($stPaused->fetchColumn() ?: 0);
                if ($pausedId > 0) {
                    $logId = $pausedId;
                    $currentAttempts = 1;
                }
            }
        } catch (Exception $ignored) {}

        try {
            // Instanciar provider
            $provider = self::crearProvider($regla);

            // Merge config: provider_config + rule config_override
            $providerConfig = json_decode($regla['provider_config'] ?? '{}', true) ?: [];
            $ruleOverride   = json_decode($regla['config_override'] ?? '{}', true) ?: [];
            $config = array_merge($providerConfig, $ruleOverride);

            // Autenticarse
            $authData = $provider->authenticate();

            // Preparar payload y registrar request
            $payload = $provider->mapearCampos($pedido, $pedido['productos'] ?? [], $authData);
            $logData['request_payload'] = is_string($payload)
                ? $payload
                : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($logId) {
                ForwardingModel::actualizarLog($logId, [
                    'id_provider'     => (int)$regla['id_provider'],
                    'id_rule'         => (int)($regla['id'] ?? 0),
                    'request_payload' => $logData['request_payload'],
                    'status'          => 'pending',
                    'error_message'   => null,
                    'attempts'        => $currentAttempts,
                ]);
            } else {
                $logId = ForwardingModel::registrarLog($logData);
            }

            // Crear la orden
            $resultado = $provider->createOrder($pedido, $pedido['productos'] ?? [], $authData);

            // Actualizar log con resultado exitoso
            ForwardingModel::actualizarLog($logId, [
                'status'            => 'success',
                'http_status'       => $resultado['http_status'] ?? 200,
                'response_payload'  => json_encode($resultado['response'] ?? [], JSON_UNESCAPED_UNICODE),
                'external_order_id' => $resultado['external_order_id'] ?? null,
                'error_message'     => null,
                'attempts'          => $currentAttempts,
            ]);

            // Marcar cualquier otro log previo fallido/pendiente de este pedido y regla como resuelto
            ForwardingModel::marcarLogsPreviosResueltos((int)$pedido['id'], (int)$regla['id'], (int)$logId);

            // Sincronizar tracking y courier en la tabla pedidos
            // Para ShipEdge distinguimos entre orden creada (external_order_id), guía generada y tracking_number:
            // POST /orders no garantiza que los tres aparezcan al mismo tiempo.
            if ($slug === 'shipedge') {
                $shipEdgeTracking = (string)($resultado['tracking_number'] ?? $resultado['numero_guia'] ?? '');
                $shipEdgeCourier  = (string)($resultado['carrier_name'] ?? $regla['provider_nombre'] ?? '');
                try {
                    $dbPed = (new Conexion())->conectar();
                    if ($shipEdgeTracking !== '') {
                        $stUpd = $dbPed->prepare("
                            UPDATE pedidos 
                            SET numero_traking = :traking,
                                courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                            WHERE id = :id AND (numero_traking IS NULL OR numero_traking = '')
                        ");
                        $stUpd->execute([
                            ':traking' => $shipEdgeTracking,
                            ':courier' => $shipEdgeCourier,
                            ':id'      => (int)$pedido['id'],
                        ]);
                    } elseif ($shipEdgeCourier !== '') {
                        $stUpd = $dbPed->prepare("
                            UPDATE pedidos 
                            SET courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                            WHERE id = :id
                        ");
                        $stUpd->execute([
                            ':courier' => $shipEdgeCourier,
                            ':id'      => (int)$pedido['id'],
                        ]);
                    }
                } catch (Exception $exUpd) {
                    error_log("ForwardingService::ejecutarForwarding error al actualizar pedido ShipEdge: " . $exUpd->getMessage());
                }
            } elseif (str_contains(strtolower((string)$slug), 'mailamericas')) {
                $mlaTracking = (string)($resultado['tracking_number'] ?? $resultado['numero_guia'] ?? '');
                $mlaCourier  = (string)($regla['provider_nombre'] ?? 'MailAmericas El Salvador');
                try {
                    $dbPed = (new Conexion())->conectar();
                    if ($mlaTracking !== '') {
                        $stUpd = $dbPed->prepare("
                            UPDATE pedidos 
                            SET numero_traking = :traking,
                                courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                            WHERE id = :id AND (numero_traking IS NULL OR numero_traking = '')
                        ");
                        $stUpd->execute([
                            ':traking' => $mlaTracking,
                            ':courier' => $mlaCourier,
                            ':id'      => (int)$pedido['id'],
                        ]);
                    } elseif ($mlaCourier !== '') {
                        $stUpd = $dbPed->prepare("
                            UPDATE pedidos 
                            SET courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                            WHERE id = :id
                        ");
                        $stUpd->execute([
                            ':courier' => $mlaCourier,
                            ':id'      => (int)$pedido['id'],
                        ]);
                    }
                } catch (Exception $exUpd) {
                    error_log("ForwardingService::ejecutarForwarding error al actualizar pedido MailAmericas SV: " . $exUpd->getMessage());
                }
            } elseif (str_contains(strtolower((string)$slug), 'dovexpress')) {
                $dovTracking = (string)($resultado['tracking_number'] ?? $resultado['numero_guia'] ?? $resultado['external_order_id'] ?? '');
                $dovCourier  = (string)($regla['provider_nombre'] ?? 'DovExpress');
                try {
                    $dbPed = (new Conexion())->conectar();
                    if ($dovTracking !== '') {
                        $stUpd = $dbPed->prepare("
                            UPDATE pedidos 
                            SET numero_traking = :traking,
                                courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                            WHERE id = :id AND (numero_traking IS NULL OR numero_traking = '')
                        ");
                        $stUpd->execute([
                            ':traking' => $dovTracking,
                            ':courier' => $dovCourier,
                            ':id'      => (int)$pedido['id'],
                        ]);
                    } elseif ($dovCourier !== '') {
                        $stUpd = $dbPed->prepare("
                            UPDATE pedidos 
                            SET courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                            WHERE id = :id
                        ");
                        $stUpd->execute([
                            ':courier' => $dovCourier,
                            ':id'      => (int)$pedido['id'],
                        ]);
                    }
                } catch (Exception $exUpd) {
                    error_log("ForwardingService::ejecutarForwarding error al actualizar pedido DovExpress: " . $exUpd->getMessage());
                }
            } else {
                $extId = (string)($resultado['external_order_id'] ?? $resultado['numero_guia'] ?? '');
                if ($extId !== '') {
                    try {
                        $dbPed = (new Conexion())->conectar();
                        if ($slug === 'c807') {
                            $stUpd = $dbPed->prepare("
                                UPDATE pedidos 
                                SET numero_traking = :traking
                                WHERE id = :id AND (numero_traking IS NULL OR numero_traking = '')
                            ");
                            $stUpd->execute([
                                ':traking' => $extId,
                                ':id'      => (int)$pedido['id'],
                            ]);
                        } else {
                            $stUpd = $dbPed->prepare("
                                UPDATE pedidos 
                                SET numero_traking = :traking,
                                    courier_service = COALESCE(NULLIF(courier_service, ''), :courier)
                                WHERE id = :id AND (numero_traking IS NULL OR numero_traking = '')
                            ");
                            $stUpd->execute([
                                ':traking' => $extId,
                                ':courier' => $regla['provider_nombre'] ?? '',
                                ':id'      => (int)$pedido['id'],
                            ]);
                        }
                    } catch (Exception $exUpd) {
                        error_log("ForwardingService::ejecutarForwarding error al actualizar tracking en pedidos: " . $exUpd->getMessage());
                    }
                }
            }

            return [
                'provider'           => $slug,
                'success'            => true,
                'message'            => 'Pedido reenviado exitosamente a ' . ($regla['provider_nombre'] ?? $slug),
                'external_order_id'  => $resultado['external_order_id'] ?? null,
                'numero_guia'        => $resultado['numero_guia'] ?? null,
                'tracking_number'    => $resultado['tracking_number'] ?? null,
                'label_file'         => $resultado['label_file'] ?? null,
                'label_url'          => $resultado['label_url'] ?? null,
                'order_created'      => $resultado['order_created'] ?? true,
                'guide_generated'    => $resultado['guide_generated'] ?? false,
                'tracking_generated' => $resultado['tracking_generated'] ?? false,
                'reconciled'         => $resultado['reconciled'] ?? false,
            ];

        } catch (Exception $e) {
            error_log("ForwardingService error [{$slug}] pedido {$pedido['id']}: " . $e->getMessage());

            // Capturar HTTP status desde el código de la excepción (si fue lanzada con él)
            $httpStatus = $e->getCode() ?: 0;

            // Intentar recuperar el body raw de la respuesta del proveedor para guardarlo en el log
            $rawResponse = null;
            if (isset($provider) && method_exists($provider, 'getLastResponse')) {
                $lastResp = $provider->getLastResponse();
                if ($lastResp) {
                    // Preferimos el body legible; si tiene decoded lo formateamos, si no, el body crudo
                    $rawResponse = $lastResp['body'] ?: null;
                    // Si el http_status no fue capturado vía código de excepción, usarlo del response
                    if (!$httpStatus && !empty($lastResp['http_status'])) {
                        $httpStatus = (int)$lastResp['http_status'];
                    }
                }
            }

            // Actualizar log con error
            $logData['status']        = 'failed';
            $logData['error_message'] = substr($e->getMessage(), 0, 1000);
            $logData['http_status']   = $httpStatus;

            if (isset($logId) && $logId) {
                $updateData = [
                    'id_provider'      => (int)$regla['id_provider'],
                    'id_rule'          => (int)($regla['id'] ?? 0),
                    'status'           => 'failed',
                    'error_message'    => substr($e->getMessage(), 0, 1000),
                    'http_status'      => $httpStatus,
                    'attempts'         => $currentAttempts,
                ];
                if ($rawResponse !== null) {
                    $updateData['response_payload'] = $rawResponse;
                }
                ForwardingModel::actualizarLog($logId, $updateData);
            } else {
                if ($rawResponse !== null) {
                    $logData['response_payload'] = $rawResponse;
                }
                $logId = ForwardingModel::registrarLog($logData);
            }

            // Fallback a cola si está habilitado y no venimos ya de la cola
            // Para DovExpress, no reencolar errores de payload/auth/tarifa (400, 401, 404, 422)
            $retryQueued = false;
            if (!$fromQueue) {
                $esDov = str_contains(strtolower((string)$slug), 'dovexpress');
                $debeReencolar = !$esDov || ($httpStatus === 0 || $httpStatus === 429 || $httpStatus >= 500);
                if ($debeReencolar) {
                    $retryQueued = self::encolarReintento($pedido['id'], $regla, $e->getMessage());
                }
            }

            return [
                'provider'     => $slug,
                'success'      => false,
                'message'      => 'Error al reenviar: ' . $e->getMessage(),
                'http_status'  => $httpStatus ?: null,
                'retry_queued' => $retryQueued,
                'log_id'       => $logId ?: null,
            ];
        }
    }

    /**
     * Crear una instancia del provider según el slug.
     *
     * @param array $regla Datos de la regla con info del proveedor
     * @return BaseProvider
     * @throws Exception si el provider no está soportado
     */
    private static function crearProvider(array $regla)
    {
        $slug = $regla['slug'];

        // Si el slug tiene una clase dedicada, usarla.
        // Soportar también múltiples instancias de MailAmericas SV (ej. mailamericas_sv_qa, mailamericas_sv_prod).
        $slugNorm = strtolower(trim((string)$slug));
        if (isset(self::$providerMap[$slugNorm])) {
            $className = self::$providerMap[$slugNorm];
            $filePath  = __DIR__ . '/providers/' . $className . '.php';
            if (!file_exists($filePath)) {
                throw new Exception("Archivo de provider no encontrado: $filePath");
            }
            require_once $filePath;
        } elseif (str_contains($slugNorm, 'mailamericas')) {
            $className = 'MailAmericasSVProvider';
            require_once __DIR__ . '/providers/MailAmericasSVProvider.php';
        } elseif (str_contains($slugNorm, 'dovexpress')) {
            $className = 'DovExpressProvider';
            require_once __DIR__ . '/providers/DovExpressProvider.php';
        } else {
            // Fallback a DynamicProvider para cualquier slug creado desde la UI
            $className = 'DynamicProvider';
            require_once __DIR__ . '/providers/DynamicProvider.php';
        }

        $credentials = json_decode($regla['credentials'] ?? '{}', true) ?: [];
        // Usar provider_config (alias del query JOIN) con fallback a default_config (columna directa de r.*)
        // Ambas rutas son seguras: si la columna no existe, el ?? '{}' retorna array vacío.
        $defaultConfig = json_decode($regla['provider_config'] ?? $regla['default_config'] ?? '{}', true) ?: [];
        $ruleOverride  = json_decode($regla['config_override'] ?? '{}', true) ?: [];
        $config = array_merge($defaultConfig, $ruleOverride, [
            'auth_endpoint'   => $regla['auth_endpoint']  ?? '/api/AccountApi',
            'order_endpoint'  => $regla['order_endpoint'] ?? '/api/Orders/OrderAndOrderDetail',
            'auth_method'     => $regla['auth_method']    ?? 'bearer_jwt',
            // Para DynamicProvider: ID del proveedor y formato de payload
            'id_provider'     => (int)($regla['id_provider'] ?? 0),
            'payload_format'  => $regla['payload_format'] ?? 'json',
        ]);

        return new $className($regla['base_url'], $credentials, $config);
    }

    /**
     * Encolar un reintento de forwarding en logistics_queue.
     *
     * @param int $idPedido
     * @param array $regla
     * @param string $error
     * @return bool True si se encoó correctamente, false si no
     */
    private static function encolarReintento($idPedido, array $regla, $error): bool
    {
        try {
            $queueFile = __DIR__ . '/LogisticsQueueService.php';
            if (file_exists($queueFile)) {
                require_once $queueFile;
                LogisticsQueueService::queue('forwarding_retry', $idPedido, [
                    'id_rule'       => $regla['id'],
                    'id_provider'   => $regla['id_provider'],
                    'slug'          => $regla['slug'],
                    'error_message' => substr($error, 0, 500),
                ]);
                return true;
            }
            return false;
        } catch (Exception $e) {
            error_log("ForwardingService: error al encolar reintento: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Probar conexión con un proveedor (test de login).
     * Usado desde la GUI admin para validar credenciales.
     *
     * @param array $providerData Datos del proveedor (base_url, credentials, auth_endpoint, etc.)
     * @return array ['success' => bool, 'message' => string, 'customersId' => int|null]
     */
    public static function testConexion(array $providerData)
    {
        try {
            $slug = strtolower(trim((string)($providerData['slug'] ?? 'logispro')));

            // Si el slug tiene clase dedicada, usarla; si no, DynamicProvider.
            if (isset(self::$providerMap[$slug])) {
                $className = self::$providerMap[$slug];
                require_once __DIR__ . '/providers/' . $className . '.php';
            } elseif (str_contains($slug, 'mailamericas')) {
                $className = 'MailAmericasSVProvider';
                require_once __DIR__ . '/providers/MailAmericasSVProvider.php';
            } elseif (str_contains($slug, 'dovexpress')) {
                $className = 'DovExpressProvider';
                require_once __DIR__ . '/providers/DovExpressProvider.php';
            } else {
                $className = 'DynamicProvider';
                require_once __DIR__ . '/providers/DynamicProvider.php';
            }

            $credentials = is_string($providerData['credentials'] ?? '')
                ? (json_decode($providerData['credentials'], true) ?: [])
                : ($providerData['credentials'] ?? []);

            $defaultConfig = json_decode($providerData['default_config'] ?? '{}', true) ?: [];
            $config = array_merge($defaultConfig, [
                'auth_endpoint'  => $providerData['auth_endpoint'] ?? '/api/AccountApi',
                'order_endpoint' => $providerData['order_endpoint'] ?? '/api/Orders/OrderAndOrderDetail',
                'auth_method'    => $providerData['auth_method']    ?? 'bearer_jwt',
                'payload_format' => $providerData['payload_format'] ?? 'json',
                'id_provider'    => (int)($providerData['id'] ?? 0),
            ]);

            $provider = new $className($providerData['base_url'], $credentials, $config);

            // Limpiar cache para forzar re-autenticación
            if (method_exists($className, 'clearAuthCache')) {
                $className::clearAuthCache();
            }

            if (($slug === 'hlexpress' || $slug === 'mailamericas_sv' || str_contains($slug, 'mailamericas') || $slug === 'dovexpress' || str_contains($slug, 'dovexpress')) && method_exists($provider, 'testConnection')) {
                return $provider->testConnection();
            }

            $authData = $provider->authenticate();

            $msg = 'Conexión exitosa';
            if ($slug === 'c807') {
                $msg = 'Autenticación con C807 Xpress exitosa (Basic Auth a ' . ($config['auth_endpoint'] ?? '/admin.php/sesion/get_token') . '). Se validaron las credenciales y se obtuvo el Bearer Token correctamente (no se creó ninguna guía).';
            } elseif ($slug === 'shipedge') {
                $msg = 'Conexión con ShipEdge OMS v41 exitosa (POST /ping validado correctamente sin exponer credenciales).';
                return [
                    'success'       => true,
                    'message'       => $msg,
                    'api_version'   => $authData['api_version'] ?? 'v41',
                    'endpoint'      => $authData['endpoint'] ?? null,
                    'ping_response' => $authData['ping_response'] ?? null,
                ];
            }

            return [
                'success'       => true,
                'message'       => $msg,
                'customersId'   => $authData['customersId'] ?? null,
                'token_preview' => substr($authData['token'] ?? $authData['userName'] ?? '', 0, 20) . '...',
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Reintentar el forwarding para una regla específica de un pedido.
     *
     * @param int $idPedido
     * @param int $idRegla
     * @param bool $fromQueue
     * @param int|null $logIdToUpdate ID del log específico a actualizar
     * @return array Resultado
     */
    public static function reintentarRegla($idPedido, $idRegla, $fromQueue = false, $logIdToUpdate = null)
    {
        // 1. Candado anti-duplicados: verificar si ya fue enviado exitosamente
        $logExitoso = ForwardingModel::obtenerLogExitoso((int)$idPedido, (int)$idRegla);
        if ($logExitoso) {
            $extId = $logExitoso['external_order_id'] ?? '';
            // Si se intentó reintentar desde un log fallido que había quedado previo, marcarlo para limpiar la vista
            if ($logIdToUpdate && (int)$logIdToUpdate !== (int)$logExitoso['id']) {
                ForwardingModel::actualizarLog($logIdToUpdate, [
                    'status'        => 'cancelled',
                    'error_message' => 'Superado: este pedido ya fue enviado exitosamente (ID: ' . $extId . ')',
                ]);
            }
            return [
                'success'           => true,
                'skipped'           => true,
                'message'           => 'Este pedido ya fue enviado exitosamente anteriormente' . ($extId ? " (ID Externo: #$extId)" : "") . '. Reintento omitido para evitar duplicados.',
                'external_order_id' => $extId,
            ];
        }

        try {
            $db = (new Conexion())->conectar();

            // Intento 1: query completa con default_config
            try {
                $stmt = $db->prepare("
                    SELECT r.*, p.nombre AS provider_nombre, p.slug, p.base_url,
                           p.auth_endpoint, p.order_endpoint, p.auth_method,
                           p.credentials, p.default_config AS provider_config
                    FROM forwarding_rules r
                    INNER JOIN forwarding_providers p ON p.id = r.id_provider
                    WHERE r.id = :id_rule
                      AND p.activo = 1
                ");
                $stmt->execute([':id_rule' => $idRegla]);
                $regla = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $pdoEx) {
                // Fallback sin default_config
                error_log("ForwardingService::reintentarRegla: query principal falló ("
                    . $pdoEx->getMessage() . "). Usando fallback para id_rule={$idRegla}.");
                $stmt = $db->prepare("
                    SELECT r.*, p.nombre AS provider_nombre, p.slug, p.base_url,
                           p.auth_endpoint, p.order_endpoint, p.auth_method,
                           p.credentials, NULL AS provider_config
                    FROM forwarding_rules r
                    INNER JOIN forwarding_providers p ON p.id = r.id_provider
                    WHERE r.id = :id_rule
                      AND p.activo = 1
                ");
                $stmt->execute([':id_rule' => $idRegla]);
                $regla = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Error al obtener regla para reintento: ' . $e->getMessage()
            ];
        }

        if (!$regla && $logIdToUpdate) {
            try {
                $db = (new Conexion())->conectar();
                $stProv = $db->prepare("SELECT id_provider FROM forwarding_log WHERE id = :id LIMIT 1");
                $stProv->execute([':id' => (int)$logIdToUpdate]);
                $provIdFromLog = (int)($stProv->fetchColumn() ?: 0);
                if ($provIdFromLog > 0) {
                    $regla = self::construirContextoReglaProveedor(0, $provIdFromLog);
                }
            } catch (Exception $ignored) {}
        }

        if (!$regla) {
            return [
                'success' => false,
                'message' => "Regla #{$idRegla} no encontrada o proveedor inactivo"
            ];
        }

        $pedido = ForwardingModel::obtenerPedidoParaForwarding($idPedido);
        if (!$pedido) {
            return [
                'success' => false,
                'message' => "Pedido #{$idPedido} no encontrado para forwarding"
            ];
        }

        return self::ejecutarForwarding($pedido, $regla, $fromQueue, $logIdToUpdate);
    }

    /**
     * Construye el arreglo de contexto de regla + proveedor para cualquier proveedor activo,
     * incluso si el cliente aún no tenía una fila en forwarding_rules con ese proveedor.
     *
     * @param int $idCliente
     * @param int $idProvider
     * @return array|null
     */
    public static function construirContextoReglaProveedor(int $idCliente, int $idProvider): ?array
    {
        try {
            $db = (new Conexion())->conectar();
            $prov = ForwardingModel::obtenerProveedorPorId($idProvider);
            if (!$prov || empty($prov['activo'])) {
                return null;
            }

            $ruleRow = null;
            if ($idCliente > 0) {
                $stRule = $db->prepare("
                    SELECT * FROM forwarding_rules
                    WHERE id_cliente = :id_cliente AND id_provider = :id_provider
                    LIMIT 1
                ");
                $stRule->execute([
                    ':id_cliente'  => $idCliente,
                    ':id_provider' => $idProvider,
                ]);
                $ruleRow = $stRule->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            return [
                'id'              => $ruleRow ? (int)$ruleRow['id'] : 0,
                'id_cliente'      => $idCliente,
                'id_provider'     => (int)$prov['id'],
                'activo'          => $ruleRow ? (int)$ruleRow['activo'] : 1,
                'modo_envio'      => $ruleRow['modo_envio'] ?? 'auto',
                'schedule_config' => $ruleRow['schedule_config'] ?? null,
                'config_override' => $ruleRow['config_override'] ?? null,
                'provider_nombre' => $prov['nombre'],
                'slug'            => $prov['slug'],
                'base_url'        => $prov['base_url'],
                'auth_endpoint'   => $prov['auth_endpoint'] ?? '/api/AccountApi',
                'order_endpoint'  => $prov['order_endpoint'] ?? '/api/Orders/OrderAndOrderDetail',
                'auth_method'     => $prov['auth_method'] ?? 'bearer_jwt',
                'credentials'     => $prov['credentials'] ?? '{}',
                'provider_config' => $prov['default_config'] ?? null,
            ];
        } catch (Exception $e) {
            error_log("ForwardingService::construirContextoReglaProveedor error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Despacha o redirige en caliente una lista de logs (en estado paused, failed, pending o cancelled).
     *
     * - Si $targetProviderId === null: despacha cada pedido al proveedor que ya tiene asignado en su log.
     * - Si $targetProviderId > 0: cambia de courier en caliente al proveedor indicado y despacha.
     *   (Si el proveedor soporta lote como C807, los agrupa en una sola recolección batch).
     * - Si $targetProviderId === 0: desvía a flota interna (cancela el envío API externo y detiene cola).
     *
     * Opciones soportadas en $options:
     *   - 'default_code_city' (string): code_city a aplicar en pedidos que no lo tengan (para HL Express)
     *   - 'aplicar_a_regla'   (bool):   si true, actualiza/crea la regla de los clientes involucrados
     *   - 'modo_regla_futuro' (string): 'auto' | 'manual' al actualizar la regla
     *
     * @param array $logIds
     * @param int|null $targetProviderId
     * @param array $options
     * @return array Resumen de la operación
     */
    public static function despacharORedirigirLogs(array $logIds, ?int $targetProviderId = null, array $options = []): array
    {
        $logIds = array_values(array_unique(array_filter(array_map('intval', $logIds), fn($v) => $v > 0)));
        if (empty($logIds)) {
            return ['success' => false, 'message' => 'No se seleccionaron registros válidos.'];
        }

        try {
            $db = (new Conexion())->conectar();
            $placeholders = implode(',', array_fill(0, count($logIds), '?'));
            $stmt = $db->prepare("
                SELECT fl.id, fl.id_pedido, fl.id_provider, fl.id_rule, fl.status,
                       pe.id_cliente, pe.numero_orden, pe.code_city
                FROM forwarding_log fl
                LEFT JOIN pedidos pe ON pe.id = fl.id_pedido
                WHERE fl.id IN ($placeholders)
                ORDER BY fl.id ASC
            ");
            $stmt->execute($logIds);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Error al consultar registros: ' . $e->getMessage()];
        }

        if (empty($rows)) {
            return ['success' => false, 'message' => 'No se encontraron los registros seleccionados.'];
        }

        // Cancelar trabajos previos en logistics_queue para evitar colisiones
        if (file_exists(__DIR__ . '/LogisticsQueueService.php')) {
            require_once __DIR__ . '/LogisticsQueueService.php';
            foreach ($rows as $r) {
                LogisticsQueueService::cancelarTrabajosForwarding((int)$r['id_pedido']);
            }
        }

        $clientesInvolucrados = [];
        foreach ($rows as $r) {
            $cid = (int)($r['id_cliente'] ?? 0);
            if ($cid > 0) $clientesInvolucrados[$cid] = $cid;
        }

        // Caso 1: Desviar a Flota Interna (sin API externa, $targetProviderId === 0)
        if ($targetProviderId === 0) {
            foreach ($rows as $r) {
                ForwardingModel::actualizarLog((int)$r['id'], [
                    'status'        => 'cancelled',
                    'error_message' => 'Desviado manualmente a flota interna (sin envío a API externa).',
                ]);
            }

            $reglasActualizadas = 0;
            if (!empty($options['aplicar_a_regla']) && !empty($clientesInvolucrados)) {
                foreach ($clientesInvolucrados as $cid) {
                    $stUpdR = $db->prepare("UPDATE forwarding_rules SET activo = 0 WHERE id_cliente = :cid");
                    $stUpdR->execute([':cid' => $cid]);
                    $reglasActualizadas += $stUpdR->rowCount();
                }
            }

            $msg = count($rows) . ' pedido(s) desviados a flota interna (envío API cancelado).';
            if ($reglasActualizadas > 0) {
                $msg .= " Se desactivaron {$reglasActualizadas} regla(s) para futuros pedidos.";
            }
            return [
                'success' => true,
                'message' => $msg,
            ];
        }

        // Si se proporcionó default_code_city, aplicarlo a los pedidos que tengan code_city vacío
        $defaultCodeCity = trim((string)($options['default_code_city'] ?? ''));
        if ($defaultCodeCity !== '') {
            $stUpdCity = $db->prepare("
                UPDATE pedidos
                SET code_city = :code_city
                WHERE id = :id AND (code_city IS NULL OR TRIM(code_city) = '' OR code_city = '0')
            ");
            foreach ($rows as &$rRef) {
                if (empty(trim((string)($rRef['code_city'] ?? ''))) || $rRef['code_city'] === '0') {
                    $stUpdCity->execute([
                        ':code_city' => $defaultCodeCity,
                        ':id'        => (int)$rRef['id_pedido'],
                    ]);
                    $rRef['code_city'] = $defaultCodeCity;
                }
            }
            unset($rRef);
        }

        // Si se solicitó aplicar el cambio de courier a la regla del cliente para futuros pedidos
        $reglaMsgExtra = '';
        if (!empty($options['aplicar_a_regla']) && $targetProviderId !== null && $targetProviderId > 0 && !empty($clientesInvolucrados)) {
            $modoFuturo = in_array($options['modo_regla_futuro'] ?? 'auto', ['auto', 'manual', 'scheduled'], true)
                ? $options['modo_regla_futuro']
                : 'auto';

            foreach ($clientesInvolucrados as $cid) {
                // Buscar si ya tiene una regla para este cliente
                $stExist = $db->prepare("SELECT id FROM forwarding_rules WHERE id_cliente = :cid ORDER BY activo DESC, id DESC LIMIT 1");
                $stExist->execute([':cid' => $cid]);
                $existRuleId = (int)($stExist->fetchColumn() ?: 0);

                if ($existRuleId > 0) {
                    // Desactivar otras posibles reglas del mismo cliente y actualizar la principal al nuevo proveedor
                    $db->prepare("UPDATE forwarding_rules SET activo = 0 WHERE id_cliente = :cid AND id != :rid")
                       ->execute([':cid' => $cid, ':rid' => $existRuleId]);
                    ForwardingModel::actualizarRegla($existRuleId, [
                        'id_provider' => $targetProviderId,
                        'activo'      => 1,
                        'modo_envio'  => $modoFuturo,
                    ]);
                } else {
                    ForwardingModel::crearRegla($cid, $targetProviderId, null, $modoFuturo);
                }
            }
            $modoLabel = match ($modoFuturo) {
                'manual'    => 'En Pausa / Cola Manual',
                'scheduled' => 'Programado (Cortes)',
                default     => 'Automático',
            };
            $reglaMsgExtra = " Regla del cliente actualizada en caliente (Modo: {$modoLabel}).";
        }

        // Agrupar por id_provider destino para despachar (en lote si es C807, o individual para los demás)
        $gruposPorProvider = [];
        foreach ($rows as $r) {
            $provId = ($targetProviderId !== null && $targetProviderId > 0)
                ? $targetProviderId
                : (int)$r['id_provider'];
            $gruposPorProvider[$provId][] = $r;
        }

        $totalExitosos = 0;
        $totalFallidos = 0;
        $detallesError = [];
        $recolectas    = [];

        foreach ($gruposPorProvider as $provId => $itemsGrupo) {
            $primerCliente = (int)($itemsGrupo[0]['id_cliente'] ?? 0);
            $reglaCtx = self::construirContextoReglaProveedor($primerCliente, (int)$provId);
            if (!$reglaCtx) {
                $totalFallidos += count($itemsGrupo);
                $detallesError[] = "Proveedor ID #{$provId} no encontrado o inactivo.";
                continue;
            }

            $providerInstance = self::crearProvider($reglaCtx);

            // Si el proveedor soporta lote (ej. C807Provider)
            if (method_exists($providerInstance, 'createOrdersBatch')) {
                $pedidosBatch = [];
                foreach ($itemsGrupo as $it) {
                    $pedidosBatch[] = [
                        'id'           => (int)$it['id_pedido'],
                        'numero_orden' => $it['numero_orden'],
                        'id_cliente'   => (int)$it['id_cliente'],
                        '_log_id'      => (int)$it['id'],
                    ];
                }
                $resBatch = self::ejecutarForwardingLote($pedidosBatch, $reglaCtx, $providerInstance);
                $totalExitosos += (int)($resBatch['successful'] ?? (!empty($resBatch['success']) ? count($pedidosBatch) : 0));
                $totalFallidos += (int)($resBatch['failed'] ?? (empty($resBatch['success']) ? count($pedidosBatch) : 0));
                if (!empty($resBatch['recolectas'])) {
                    $recolectas = array_merge($recolectas, (array)$resBatch['recolectas']);
                }
                if (empty($resBatch['success']) && !empty($resBatch['message'])) {
                    $detallesError[] = $resBatch['message'];
                }
            } else {
                // Despacho individual (HL Express, LogisPro, ShipEdge, CAEX, Dynamic)
                // Deduplicar por id_pedido dentro del grupo
                $vistos = [];
                foreach ($itemsGrupo as $it) {
                    $idPed = (int)$it['id_pedido'];
                    if (isset($vistos[$idPed])) continue;
                    $vistos[$idPed] = true;

                    $reglaItem = self::construirContextoReglaProveedor((int)($it['id_cliente'] ?? 0), (int)$provId) ?: $reglaCtx;
                    $pedidoObj = ForwardingModel::obtenerPedidoParaForwarding($idPed);
                    if (!$pedidoObj) {
                        $totalFallidos++;
                        $detallesError[] = "Pedido #{$idPed} no encontrado.";
                        continue;
                    }

                    $resInd = self::ejecutarForwarding($pedidoObj, $reglaItem, false, (int)$it['id']);
                    if (!empty($resInd['success'])) {
                        $totalExitosos++;
                    } else {
                        $totalFallidos++;
                        if (!empty($resInd['message'])) {
                            $detallesError[] = "Orden #{$it['numero_orden']}: " . $resInd['message'];
                        }
                    }
                }
            }
        }

        $msgResumen = "Despacho finalizado: {$totalExitosos} exitoso(s), {$totalFallidos} fallido(s).";
        if (!empty($recolectas)) {
            $msgResumen .= " Recolección: " . implode(', ', array_unique($recolectas)) . ".";
        }
        $msgResumen .= $reglaMsgExtra;

        return [
            'success'    => $totalExitosos > 0 || $totalFallidos === 0,
            'successful' => $totalExitosos,
            'failed'     => $totalFallidos,
            'errors'     => array_slice($detallesError, 0, 10),
            'message'    => $msgResumen,
        ];
    }
}
