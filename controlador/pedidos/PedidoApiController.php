<?php
/**
 * PedidoApiController
 * 
 * Controlador especializado para API REST de pedidos.
 * Responsabilidad: Manejar requests API y devolver respuestas JSON.
 */

require_once __DIR__ . '/../../modelo/usuario.php';
require_once __DIR__ . '/../../modelo/pais.php';
require_once __DIR__ . '/../../modelo/departamento.php';
require_once __DIR__ . '/../../modelo/municipio.php';
require_once __DIR__ . '/../../modelo/moneda.php';
require_once __DIR__ . '/../../modelo/barrio.php';
require_once __DIR__ . '/../../utils/LogisticaNotifHelper.php';

class PedidoApiController
{
    public const ESTADOS_TERMINALES_CLIENTE_EDICION = [3, 7, 14, 15, 17];

    public const CAMPOS_EDITABLES_CLIENTE = [
        'destinatario', 'telefono', 'correo', 'direccion', 'zona',
        'codigo_postal', 'postalCode', 'id_codigo_postal',
        'id_pais', 'id_departamento', 'id_municipio', 'id_barrio',
        'departmentName', 'municipalitiesName', 'Location', 'betweenStreets',
        'code_city', 'latitud', 'longitud', 'comentario', 'fecha_entrega',
        'peso', 'unidad_peso', 'bultos', 'observaciones_combo', 'recoleccion',
    ];
    public function crear(array $jsonData, bool $autoEnqueue = false, int $authUserId = 0, $authUserRole = ''): array
    {
        // Guardar copia del request original del cliente (antes de auto-asignaciones)
        $requestOriginal = $jsonData;

        // Normalización permisiva de entrada (aliases, strings vacíos, tipos, fechas, flags)
        $data = $this->normalizarEntrada($jsonData);

        // Autocompletar ubicación desde código postal antes de validar
        $this->autoCompletarDesdeCP($data);

        // Determinar si el usuario es proveedor
        $isProvider = (is_numeric($authUserRole) && (int)$authUserRole === 4) || 
                      (is_string($authUserRole) && strcasecmp(trim($authUserRole), 'Proveedor') === 0);

        // Auto-detectar moneda del proveedor si no se envió id_moneda y el usuario es proveedor
        if ($isProvider && $authUserId > 0) {
            if (!isset($data['id_moneda']) || $data['id_moneda'] === '' || $data['id_moneda'] === 0) {
                $monedaProveedor = $this->obtenerMonedaDeProveedor($authUserId);
                if ($monedaProveedor) {
                    $data['id_moneda'] = $monedaProveedor;
                }
            }
        }

        // Resolver cobertura y código postal oficial de MailAmericas SV (solo si aplica regla activa)
        $this->resolverCoberturaMailAmericasSV($data);

        // Validar la estructura del pedido
        $validacion = $this->validar($data);
        if (!$validacion["success"]) {
            $response = [
                "success" => false,
                "message" => "VALIDATION_ERROR",
                "fields" => $validacion["fields"] ?? []
            ];
            // Auditoría: request rechazado por validación
            $this->registrarAuditoriaAPI($requestOriginal, $response);
            return $response;
        }

        // Normalización de Código Postal (sin auto-asignar id_codigo_postal)
        if (!empty($data['codigo_postal'])) {
             require_once __DIR__ . '/../../services/AddressService.php';
             $cp_norm = AddressService::normalizarCP($data['codigo_postal'], isset($data['id_pais']) ? (int)$data['id_pais'] : null);
             $data['codigo_postal'] = $cp_norm;
        }

        // El chequeo de existeNumeroOrden ahora está dentro de validar(), 
        // pero por seguridad si por alguna razón fallara allí:
        if (PedidosModel::existeNumeroOrden($data["numero_orden"], $data['id_cliente'])) {
            $response = [
                "success" => false,
                "message" => "VALIDATION_ERROR",
                "fields" => ["numero_orden" => "El número de orden ya existe para este cliente."]
            ];
            $this->registrarAuditoriaAPI($requestOriginal, $response);
            return $response;
        }

        // Procesar productos
        $items = $this->procesarProductos($data);
        
        // Procesar coordenadas
        list($latitud, $longitud) = $this->procesarCoordenadas($data);

        // Validar existencia de FKs (moneda, proveedor, vendedor, municipio, barrio)
        // validarRelaciones() retorna un array de errores por campo, o [] si todo OK.
        $erroresRelaciones = $this->validarRelaciones($data);
        if (!empty($erroresRelaciones)) {
            $response = [
                'success' => false,
                'message' => 'VALIDATION_ERROR',
                'fields'  => $erroresRelaciones,
            ];
            $this->registrarAuditoriaAPI($requestOriginal, $response);
            return $response;
        }

        // Calcular precios
        $precioLocal = $this->extraerPrecioLocal($data);
        $monedaId = isset($data['id_moneda']) && is_numeric($data['id_moneda']) ? (int)$data['id_moneda'] : null;
        if ($monedaId === 0) $monedaId = null;
        
        $precioUsd = $this->calcularPrecioUsd($precioLocal, $monedaId);

        // Construir payload
        $pedidoPayload = $this->construirPayload($data, $latitud, $longitud, $precioLocal, $precioUsd, $monedaId);

        // Crear pedido — capturar errores de negocio del modelo (stock, producto)
        // para devolver mensajes claros al cliente en lugar de un 500 genérico.
        try {
            $nuevoId = PedidosModel::crearPedidoConProductos($pedidoPayload, $items, $requestOriginal);
        } catch (Exception $modelEx) {
            $msg = $modelEx->getMessage();
            error_log('[PedidoApiController::crear] Error modelo: ' . $msg);
            $response = [
                'success' => false,
                'message' => 'STOCK_ERROR',
                'data'    => $msg,
            ];
            $this->registrarAuditoriaAPI($requestOriginal, $response);
            return $response;
        }
        
        // Notificación logística al crear
        if ($nuevoId) {
            LogisticaNotifHelper::notificarPedido($nuevoId, LogisticaNotifHelper::ACCION_CREADO);
        }

        // Forwarding a proveedores externos (best-effort, no bloquea creación)
        $forwardingResult = null;
        if ($nuevoId && defined('FORWARDING_ENABLED') && FORWARDING_ENABLED) {
            try {
                require_once __DIR__ . '/../../services/ForwardingService.php';
                $fwdClienteId = (int)($pedidoPayload['id_cliente'] ?? 0);
                $forwardingResult = ForwardingService::evaluarYReenviar($nuevoId, $fwdClienteId);
            } catch (Exception $fwdEx) {
                error_log("Forwarding error pedido $nuevoId: " . $fwdEx->getMessage());
            }
        }

        // Encolar si se solicita
        if ($autoEnqueue && $nuevoId) {
            try {
                require_once __DIR__ . '/../../services/LogisticsQueueService.php';
                LogisticsQueueService::queue('generar_guia', $nuevoId);
            } catch (Exception $e) {
                error_log("Error auto_enqueue: " . $e->getMessage());
            }
        }

        $response = [
            "success" => true,
            "message" => "Pedido creado correctamente.",
            "data" => [
                "pedido_id" => (int)$nuevoId,
                "numero_orden" => $pedidoPayload['numero_orden']
            ]
        ];

        // Incluir resultado de forwarding solo para Administradores (Marca Blanca para clientes)
        if ($forwardingResult !== null && $authUserRole === ROL_NOMBRE_ADMIN) {
            $response['forwarding'] = $forwardingResult;
        }

        // Auditoría: registrar request original del cliente con el status del response
        $this->registrarAuditoriaAPI($requestOriginal, $response, $nuevoId);

        return $response;
    }

    public function crearMultiple(array $payload, bool $autoEnqueue = false, int $authUserId = 0, $authUserRole = ''): array
    {
        if (!isset($payload['pedidos']) || !is_array($payload['pedidos'])) {
            return ['error' => "JSON inválido o falta la clave 'pedidos' (esperado array)."];
        }

        $results = [];
        $pedidosExitosos = []; // Para notificación de lote al final
        $idClienteLote   = 0;
        $idProveedorLote = 0;
        
        // Determinar si el usuario es proveedor (comparar SOLO por nombre, no por ID numérico
        // porque el ID numérico de rol varía entre sistemas y puede colisionar con otros roles)
        $isProvider = is_string($authUserRole) && strcasecmp(trim($authUserRole), 'Proveedor') === 0;

        foreach ($payload['pedidos'] as $pedido) {
            // Guardar copia del request original de este pedido
            $requestOriginal = $pedido;

            // Normalización permisiva de entrada (aliases, strings vacíos, tipos, fechas, flags)
            $pedido = $this->normalizarEntrada($pedido);

            $itemResult = ['numero_orden' => $pedido['numero_orden'] ?? null, 'success' => false];

            // Autocompletar ubicación desde código postal antes de validar
            $this->autoCompletarDesdeCP($pedido);

            // Si el usuario es Proveedor, forzar su ID (seguridad: un proveedor no puede crear
            // pedidos bajo otro proveedor)
            if ($isProvider && $authUserId > 0) {
                $pedido['id_proveedor'] = $authUserId;
                $pedido['proveedor'] = $authUserId;
            }

            // Auto-detectar moneda del proveedor si no se envió id_moneda
            if (!isset($pedido['id_moneda']) || $pedido['id_moneda'] === '' || (int)($pedido['id_moneda'] ?? 0) === 0) {
                $provId = $pedido['id_proveedor'] ?? $pedido['proveedor'] ?? null;
                if ($provId) {
                    $monedaAuto = $this->obtenerMonedaDeProveedor((int)$provId);
                    if ($monedaAuto) {
                        $pedido['id_moneda'] = $monedaAuto;
                    }
                }
            }

            // Resolver cobertura y código postal oficial de MailAmericas SV (solo si aplica regla activa)
            $this->resolverCoberturaMailAmericasSV($pedido);

            // Validación básica
            $valid = $this->validar($pedido);
            if (!$valid['success']) {
                $itemResult['error'] = "VALIDATION_ERROR";
                $itemResult['fields'] = $valid['fields'] ?? [];
                $this->registrarAuditoriaAPI($requestOriginal, $itemResult);
                $results[] = $itemResult;
                continue;
            }

            // Normalización de Código Postal (sin auto-asignar id_codigo_postal)
            if (!empty($pedido['codigo_postal'])) {
                 require_once __DIR__ . '/../../services/AddressService.php';
                 $cp_norm = AddressService::normalizarCP($pedido['codigo_postal'], isset($pedido['id_pais']) ? (int)$pedido['id_pais'] : null);
                 $pedido['codigo_postal'] = $cp_norm;
            }

            // Unicidad
            if (PedidosModel::existeNumeroOrden($pedido["numero_orden"], $pedido['id_cliente'])) {
                $itemResult['error'] = "VALIDATION_ERROR";
                $itemResult['fields'] = ["numero_orden" => "El número de orden ya existe para este cliente."];
                $this->registrarAuditoriaAPI($requestOriginal, $itemResult);
                $results[] = $itemResult;
                continue;
            }

            // Validar existencia de FKs (moneda, proveedor, vendedor, municipio, barrio)
            $erroresRel = $this->validarRelaciones($pedido);
            if (!empty($erroresRel)) {
                $itemResult['error']  = 'VALIDATION_ERROR';
                $itemResult['fields'] = $erroresRel;
                $this->registrarAuditoriaAPI($requestOriginal, $itemResult);
                $results[] = $itemResult;
                continue;
            }

            // Construir payload
            $modelPayload = $this->construirPayloadMultiple($pedido);
            
            // Construir items
            $items = $this->procesarProductosMultiple($pedido);

            if (count($items) === 0) {
                $itemResult['error'] = 'El pedido debe incluir al menos un producto válido.';
                $this->registrarAuditoriaAPI($requestOriginal, $itemResult);
                $results[] = $itemResult;
                continue;
            }

            try {
                $nuevoId = PedidosModel::crearPedidoConProductos($modelPayload, $items, $requestOriginal);
                $itemResult['success'] = true;
                $itemResult['id_pedido'] = $nuevoId;

                // Auditoría: request original + response exitoso
                $this->registrarAuditoriaAPI($requestOriginal, $itemResult, $nuevoId);

                // Acumular para notificación de lote (una sola al final)
                if ($nuevoId) {
                    $pedidosExitosos[] = [
                        'id'          => $nuevoId,
                        'numero_orden'=> $modelPayload['numero_orden'],
                    ];
                    // Capturar cliente/proveedor del primer pedido exitoso
                    if ($idClienteLote === 0)   $idClienteLote   = (int)($modelPayload['id_cliente']  ?? 0);
                    if ($idProveedorLote === 0) $idProveedorLote = (int)($modelPayload['id_proveedor'] ?? 0);
                }

                // Forwarding a proveedores externos (best-effort)
                if ($nuevoId && defined('FORWARDING_ENABLED') && FORWARDING_ENABLED) {
                    try {
                        require_once __DIR__ . '/../../services/ForwardingService.php';
                        $fwdClienteId = (int)($modelPayload['id_cliente'] ?? 0);
                        $fwdResult = ForwardingService::evaluarYReenviar($nuevoId, $fwdClienteId);
                        if ($fwdResult && $authUserRole === ROL_NOMBRE_ADMIN) {
                            $itemResult['forwarding'] = $fwdResult;
                        }
                    } catch (Exception $fwdEx) {
                        error_log("Forwarding error pedido multiple $nuevoId: " . $fwdEx->getMessage());
                    }
                }

                // Encolar si se solicita
                if ($autoEnqueue && $nuevoId) {
                    try {
                        require_once __DIR__ . '/../../services/LogisticsQueueService.php';
                        LogisticsQueueService::queue('generar_guia', $nuevoId);
                    } catch (Exception $qe) {
                        error_log("Error auto_enqueue multiple: " . $qe->getMessage());
                    }
                }

                $results[] = $itemResult;
            } catch (Exception $e) {
                $itemResult['error'] = 'Error al insertar pedido: ' . $e->getMessage();
                $this->registrarAuditoriaAPI($requestOriginal, $itemResult);
                $results[] = $itemResult;
            }
        }

        // Notificación de lote: UNA SOLA notificación resumen
        if (!empty($pedidosExitosos)) {
            LogisticaNotifHelper::notificarLote($pedidosExitosos, $idClienteLote, $idProveedorLote);
        }

        return ['results' => $results];
    }

    /**
     * Autocompletar campos de ubicación (país, depto, municipio, CP) desde CP o texto libre
     */
    private function autoCompletarDesdeCP(&$data) {
        $idPaisFueExplicito = !empty($data['id_pais']) && is_numeric($data['id_pais']);

        // 0. Fallback: Si no viene codigo_postal pero sí postalCode, adoptarlo
        if (empty($data['codigo_postal']) && !empty($data['postalCode'])) {
            $data['codigo_postal'] = (string)$data['postalCode'];
        }

        require_once __DIR__ . '/../../services/AddressService.php';

        // Si no viene id_pais, inferirlo por jerarquía geográfica, prefijo postal,
        // país del proveedor/cliente o CP global (y moneda solo como último recurso no-USD).
        if (empty($data['id_pais'])) {
            $paisInferido = AddressService::inferirIdPais([
                'id_municipio'    => !empty($data['id_municipio']) && is_numeric($data['id_municipio']) ? (int)$data['id_municipio'] : null,
                'id_departamento' => !empty($data['id_departamento']) && is_numeric($data['id_departamento']) ? (int)$data['id_departamento'] : null,
                'codigo_postal'   => $data['codigo_postal'] ?? null,
                'id_proveedor'    => !empty($data['id_proveedor']) && is_numeric($data['id_proveedor']) ? (int)$data['id_proveedor'] : (!empty($data['proveedor']) && is_numeric($data['proveedor']) ? (int)$data['proveedor'] : null),
                'id_cliente'      => !empty($data['id_cliente']) && is_numeric($data['id_cliente']) ? (int)$data['id_cliente'] : (!empty($data['cliente']) && is_numeric($data['cliente']) ? (int)$data['cliente'] : null),
                'id_moneda'       => !empty($data['id_moneda']) && is_numeric($data['id_moneda']) ? (int)$data['id_moneda'] : null,
            ]);
            if ($paisInferido) {
                $data['id_pais'] = $paisInferido;
            }
        }

        // 1. Intentar autocompletar vía Código Postal
        if (!empty($data['codigo_postal'])) {
            $cp_norm = AddressService::normalizarCP($data['codigo_postal'], 
                !empty($data['id_pais']) ? (int)$data['id_pais'] : null);
            
            $cp_info = null;

            // 1.1 Si tenemos id_pais, buscar específico
            if (!empty($data['id_pais']) && is_numeric($data['id_pais'])) {
                $cp_info = CodigosPostalesModel::buscar((int)$data['id_pais'], $cp_norm);
            }
            
            // 1.2 Si no encontró con país específico, buscar globalmente SOLO si no tenemos id_pais
            if (!$cp_info && empty($data['id_pais'])) {
                $global_results = CodigosPostalesModel::buscarGlobal($cp_norm);
                if (count($global_results) > 0) {
                    $first = $global_results[0];
                    $all_same_location = true;
                    foreach ($global_results as $res) {
                        if ($res['id_pais'] != $first['id_pais'] || 
                            $res['id_departamento'] != $first['id_departamento'] || 
                            $res['id_municipio'] != $first['id_municipio']) {
                            $all_same_location = false;
                            break;
                        }
                    }
                    if ($all_same_location) {
                        $cp_info = $first;
                    }
                }
            }

            if ($cp_info) {
                if (empty($data['id_pais']) && !empty($cp_info['id_pais'])) {
                    $data['id_pais'] = (int)$cp_info['id_pais'];
                }
                if (empty($data['id_codigo_postal']) && !empty($cp_info['id'])) {
                    $data['id_codigo_postal'] = (int)$cp_info['id'];
                }
                if (empty($data['id_departamento']) && !empty($cp_info['id_departamento'])) {
                    $data['id_departamento'] = (int)$cp_info['id_departamento'];
                }
                if (empty($data['id_municipio']) && !empty($cp_info['id_municipio'])) {
                    $data['id_municipio'] = (int)$cp_info['id_municipio'];
                }
            }
        }

        // 2. Fallback inteligente si no hay CP o no resolvió depto/municipio:
        //    Deducción por texto libre (departmentName, Location, municipalitiesName)
        if (empty($data['id_departamento']) || empty($data['id_municipio'])) {
            try {
                $dbGeo = (new Conexion())->conectar();
                $idPaisActual = !empty($data['id_pais']) ? (int)$data['id_pais'] : null;

                // 2.1 Buscar coincidencia de Departamento por nombre en departmentName o Location
                if (empty($data['id_departamento'])) {
                    $candidatosDepto = [];
                    if (!empty($data['departmentName'])) $candidatosDepto[] = trim($data['departmentName']);
                    if (!empty($data['Location']))       $candidatosDepto[] = trim($data['Location']);

                    foreach ($candidatosDepto as $candDepto) {
                        $sqlD = "SELECT id, id_pais FROM departamentos WHERE LOWER(TRIM(nombre)) = LOWER(TRIM(:nom))";
                        if ($idPaisActual) $sqlD .= " AND id_pais = :id_pais";
                        $sqlD .= " LIMIT 1";
                        $stD = $dbGeo->prepare($sqlD);
                        $paramsD = [':nom' => $candDepto];
                        if ($idPaisActual) $paramsD[':id_pais'] = $idPaisActual;
                        $stD->execute($paramsD);
                        $rowD = $stD->fetch(PDO::FETCH_ASSOC);
                        if ($rowD) {
                            $data['id_departamento'] = (int)$rowD['id'];
                            if (empty($data['id_pais'])) $data['id_pais'] = (int)$rowD['id_pais'];
                            $idPaisActual = (int)$data['id_pais'];
                            break;
                        }
                    }
                }

                // 2.2 Deducción Inversa por Municipio (si enviaron la ciudad en municipalitiesName, departmentName, municipio o Location)
                $candidatosMuni = [];
                if (!empty($data['municipalitiesName'])) $candidatosMuni[] = trim($data['municipalitiesName']);
                if (!empty($data['departmentName']))     $candidatosMuni[] = trim($data['departmentName']);
                if (!empty($data['municipio']))          $candidatosMuni[] = trim($data['municipio']);
                if (!empty($data['Location']))           $candidatosMuni[] = trim($data['Location']);
                $candidatosMuni = array_values(array_unique($candidatosMuni));

                foreach ($candidatosMuni as $candMuni) {
                    $sqlM = "SELECT m.id, m.id_departamento, d.id_pais 
                             FROM municipios m
                             LEFT JOIN departamentos d ON d.id = m.id_departamento
                             WHERE LOWER(TRIM(m.nombre)) = LOWER(TRIM(:nom))";
                    if (!empty($data['id_departamento'])) {
                        $sqlM .= " AND m.id_departamento = :id_depto";
                    } elseif ($idPaisActual) {
                        $sqlM .= " AND d.id_pais = :id_pais";
                    }
                    $sqlM .= " LIMIT 1";
                    $stM = $dbGeo->prepare($sqlM);
                    $paramsM = [':nom' => $candMuni];
                    if (!empty($data['id_departamento'])) {
                        $paramsM[':id_depto'] = (int)$data['id_departamento'];
                    } elseif ($idPaisActual) {
                        $paramsM[':id_pais'] = $idPaisActual;
                    }
                    $stM->execute($paramsM);
                    $rowM = $stM->fetch(PDO::FETCH_ASSOC);
                    if ($rowM) {
                        if (empty($data['id_municipio']))    $data['id_municipio'] = (int)$rowM['id'];
                        if (empty($data['id_departamento'])) $data['id_departamento'] = (int)$rowM['id_departamento'];
                        if (empty($data['id_pais']) && !empty($rowM['id_pais'])) $data['id_pais'] = (int)$rowM['id_pais'];
                        break;
                    }
                }
            } catch (Exception $e) {
                error_log("PedidoApiController::autoCompletarUbicacion error: " . $e->getMessage());
            }
        }

        // 3. Coherencia Canónica de Jerarquía Geográfica:
        //    La fuente de la verdad para el departamento de un municipio es la tabla municipios.
        //    Si tenemos id_municipio, sincronizamos automáticamente su id_departamento e id_pais
        //    para evitar cualquier incoherencia histórica almacenada en la tabla codigos_postales.
        if (!empty($data['id_municipio']) && is_numeric($data['id_municipio'])) {
            try {
                $muni = MunicipioModel::obtenerPorId((int)$data['id_municipio']);
                if ($muni && !empty($muni['id_departamento'])) {
                    $data['id_departamento'] = (int)$muni['id_departamento'];

                    if (empty($data['id_pais']) || !$idPaisFueExplicito) {
                        $depto = DepartamentoModel::obtenerPorId((int)$muni['id_departamento']);
                        if ($depto && !empty($depto['id_pais'])) {
                            $data['id_pais'] = (int)$depto['id_pais'];
                        }
                    }
                }
            } catch (Exception $e) {
                error_log("PedidoApiController::sincronizarJerarquiaMunicipio error: " . $e->getMessage());
            }
        } elseif (!empty($data['id_departamento']) && is_numeric($data['id_departamento']) && (empty($data['id_pais']) || !$idPaisFueExplicito)) {
            try {
                $depto = DepartamentoModel::obtenerPorId((int)$data['id_departamento']);
                if ($depto && !empty($depto['id_pais'])) {
                    $data['id_pais'] = (int)$depto['id_pais'];
                }
            } catch (Exception $e) {
                error_log("PedidoApiController::sincronizarJerarquiaDepartamento error: " . $e->getMessage());
            }
        }
    }

    /**
     * Si el cliente o proveedor tiene una regla activa de MailAmericas El Salvador,
     * resuelve y refleja `codigo_postal`, `postalCode`, `departmentName`, `municipalitiesName`
     * e `id_pais` desde `mailamericas_sv_cobertura` antes de guardar y disparar el forwarding.
     */
    private function resolverCoberturaMailAmericasSV(array &$data): void
    {
        $idCliente = !empty($data['id_cliente'])
            ? (int)$data['id_cliente']
            : (!empty($data['cliente']) ? (int)$data['cliente'] : null);
        $idProveedor = !empty($data['id_proveedor'])
            ? (int)$data['id_proveedor']
            : (!empty($data['proveedor']) ? (int)$data['proveedor'] : null);

        if (!$idCliente && !$idProveedor) {
            return;
        }

        require_once __DIR__ . '/../../services/MailAmericasSVCatalogService.php';
        if (!MailAmericasSVCatalogService::tieneReglaActiva($idCliente, $idProveedor)) {
            return;
        }

        $depText = '';
        foreach (['departmentName', 'departamento_nombre', 'departamento'] as $k) {
            if (!empty($data[$k]) && !is_numeric($data[$k])) {
                $depText = trim((string)$data[$k]);
                break;
            }
        }
        if ($depText === '' && !empty($data['id_departamento']) && is_numeric($data['id_departamento'])) {
            $depRow = DepartamentoModel::obtenerPorId((int)$data['id_departamento']);
            if ($depRow && !empty($depRow['nombre'])) {
                $depText = trim((string)$depRow['nombre']);
            }
        }

        $munText = '';
        foreach (['municipalitiesName', 'municipalityName', 'municipio_nombre', 'municipio'] as $k) {
            if (!empty($data[$k]) && !is_numeric($data[$k])) {
                $munText = trim((string)$data[$k]);
                break;
            }
        }
        if ($munText === '' && !empty($data['id_municipio']) && is_numeric($data['id_municipio'])) {
            $munRow = MunicipioModel::obtenerPorId((int)$data['id_municipio']);
            if ($munRow && !empty($munRow['nombre'])) {
                $munText = trim((string)$munRow['nombre']);
            }
        }

        $cpRaw = trim((string)($data['codigo_postal'] ?? $data['postalCode'] ?? ''));

        if ($munText === '' && $cpRaw === '') {
            return;
        }

        $geo = MailAmericasSVCatalogService::resolverDesdeCampos($depText, $munText, $cpRaw);
        if (empty($geo['found'])) {
            return;
        }

        $data['codigo_postal']      = $geo['codigo_postal'];
        $data['postalCode']         = $geo['codigo_postal'];
        $data['departmentName']     = $geo['departamento'];
        $data['municipalitiesName'] = $geo['ciudad'];

        if (empty($data['id_pais'])) {
            $paisSv = MailAmericasSVCatalogService::obtenerIdPaisElSalvador();
            if ($paisSv) {
                $data['id_pais'] = $paisSv;
            }
        }
    }

    /**
     * Normaliza el payload de creación de pedido de forma idempotente para tolerar
     * variaciones comunes de tipo/formato sin relajar validaciones de negocio.
     *
     * @param array $data
     * @return array
     */
    public function normalizarEntrada(array $data): array
    {
        // 1. Alias de dirección canónicos (solo si la clave destino no viene informada)
        $aliasMap = [
            'municipalityName' => 'municipalitiesName',
            'location'         => 'Location',
            'entre_calles'     => 'betweenStreets',
        ];
        foreach ($aliasMap as $src => $dst) {
            if (array_key_exists($src, $data)) {
                $srcVal = is_string($data[$src]) ? trim($data[$src]) : $data[$src];
                $dstMissing = !array_key_exists($dst, $data)
                    || $data[$dst] === null
                    || (is_string($data[$dst]) && trim($data[$dst]) === '');
                if ($dstMissing && $srcVal !== null && $srcVal !== '') {
                    $data[$dst] = $srcVal;
                }
            }
        }

        // 2. Strings vacíos / solo espacios -> null en campos de texto opcionales
        $optionalTextFields = [
            'betweenStreets', 'entre_calles', 'Location', 'location',
            'departmentName', 'municipalitiesName', 'municipalityName',
            'postalCode', 'codigo_postal', 'zona', 'code_city', 'courier_service',
            'municipio_nombre', 'barrio_nombre', 'fecha_entrega',
            'correo', 'email', 'observaciones_combo', 'unidad_peso', 'coordenadas',
        ];
        foreach ($optionalTextFields as $key) {
            if (array_key_exists($key, $data) && is_string($data[$key])) {
                $t = trim($data[$key]);
                $data[$key] = ($t === '') ? null : $t;
            }
        }

        // 3. IDs numéricos obligatorios: conservar '' o inválidos para que validar() los reporte
        foreach (['numero_orden', 'id_cliente', 'id_proveedor'] as $reqIntField) {
            if (array_key_exists($reqIntField, $data) && is_string($data[$reqIntField])) {
                $t = trim($data[$reqIntField]);
                if (filter_var($t, FILTER_VALIDATE_INT) !== false) {
                    $data[$reqIntField] = (int)$t;
                } else {
                    $data[$reqIntField] = $t;
                }
            }
        }

        // 4. IDs numéricos opcionales: '' -> null, entero válido -> int
        $optIntFields = [
            'id_pais', 'id_departamento', 'id_municipio', 'id_barrio',
            'id_moneda', 'id_vendedor', 'id_codigo_postal',
            'producto_id', 'id_producto', 'cantidad', 'cantidad_devuelta',
        ];
        foreach ($optIntFields as $optIntField) {
            if (array_key_exists($optIntField, $data) && is_string($data[$optIntField])) {
                $t = trim($data[$optIntField]);
                if ($t === '') {
                    $data[$optIntField] = null;
                } elseif (filter_var($t, FILTER_VALIDATE_INT) !== false) {
                    $data[$optIntField] = (int)$t;
                } else {
                    $data[$optIntField] = $t;
                }
            }
        }

        // Alias top-level de producto (id_producto -> producto_id)
        if ((!isset($data['producto_id']) || $data['producto_id'] === '' || $data['producto_id'] === null)
            && isset($data['id_producto']) && $data['id_producto'] !== '' && $data['id_producto'] !== null) {
            $data['producto_id'] = $data['id_producto'];
        }

        // 5. Campos decimales obligatorios
        foreach (['precio_total_local'] as $reqDecField) {
            if (array_key_exists($reqDecField, $data) && is_string($data[$reqDecField])) {
                $t = trim($data[$reqDecField]);
                if ($t !== '' && is_numeric($t)) {
                    $data[$reqDecField] = (float)$t;
                } else {
                    $data[$reqDecField] = $t;
                }
            }
        }

        // 6. Campos decimales opcionales
        $optDecFields = [
            'precio_total_usd', 'tasa_conversion_usd', 'precio_local', 'precio_usd',
            'precio', 'precio_unitario', 'descuento_porcentaje', 'descuento',
            'peso', 'latitud', 'longitud',
        ];
        foreach ($optDecFields as $optDecField) {
            if (array_key_exists($optDecField, $data) && is_string($data[$optDecField])) {
                $t = trim($data[$optDecField]);
                if ($t === '') {
                    $data[$optDecField] = null;
                } elseif (is_numeric($t)) {
                    $data[$optDecField] = (float)$t;
                } else {
                    $data[$optDecField] = $t;
                }
            }
        }

        // 7. Arreglo productos: normalizar aliases y tipos numéricos por línea
        if (isset($data['productos']) && is_array($data['productos'])) {
            foreach ($data['productos'] as $i => &$pi) {
                if (!is_array($pi)) {
                    continue;
                }
                if (!isset($pi['producto_id']) || $pi['producto_id'] === '' || $pi['producto_id'] === null) {
                    if (isset($pi['id_producto']) && $pi['id_producto'] !== '' && $pi['id_producto'] !== null) {
                        $pi['producto_id'] = $pi['id_producto'];
                    } elseif (isset($pi['id']) && $pi['id'] !== '' && $pi['id'] !== null) {
                        $pi['producto_id'] = $pi['id'];
                    }
                }
                if (!isset($pi['cantidad']) || $pi['cantidad'] === '' || $pi['cantidad'] === null) {
                    if (isset($pi['qty']) && $pi['qty'] !== '' && $pi['qty'] !== null) {
                        $pi['cantidad'] = $pi['qty'];
                    } elseif (isset($pi['cantidad_producto']) && $pi['cantidad_producto'] !== '' && $pi['cantidad_producto'] !== null) {
                        $pi['cantidad'] = $pi['cantidad_producto'];
                    }
                }
                foreach (['producto_id', 'cantidad', 'cantidad_devuelta'] as $intKey) {
                    if (array_key_exists($intKey, $pi) && is_string($pi[$intKey])) {
                        $t = trim($pi[$intKey]);
                        if ($t === '') {
                            $pi[$intKey] = ($intKey === 'cantidad_devuelta') ? 0 : '';
                        } elseif (filter_var($t, FILTER_VALIDATE_INT) !== false) {
                            $pi[$intKey] = (int)$t;
                        } else {
                            $pi[$intKey] = $t;
                        }
                    }
                }
                foreach (['precio_unitario', 'precio_usd', 'precio', 'descuento_porcentaje', 'descuento'] as $decKey) {
                    if (array_key_exists($decKey, $pi) && is_string($pi[$decKey])) {
                        $t = trim($pi[$decKey]);
                        if ($t === '') {
                            unset($pi[$decKey]);
                        } elseif (is_numeric($t)) {
                            $pi[$decKey] = (float)$t;
                        } else {
                            $pi[$decKey] = $t;
                        }
                    }
                }
            }
            unset($pi);
        }

        // 8. Flags binarios
        foreach (['es_combo', 'cortesia', 'permitir_precio_cero', 'precio_cero', 'requiere_productos'] as $flag) {
            if (array_key_exists($flag, $data) && $data[$flag] !== null) {
                $data[$flag] = $this->normalizarFlagBinario($data[$flag]);
            }
        }

        // 9. Fecha de entrega
        if (array_key_exists('fecha_entrega', $data) && $data['fecha_entrega'] !== null) {
            $data['fecha_entrega'] = $this->normalizarFechaEntrega($data['fecha_entrega']);
        }

        return $data;
    }

    /**
     * Normaliza flags binarios (bool, int o texto sí/no/true/false) a 0 o 1 cuando es posible.
     *
     * @param mixed $val
     * @return mixed
     */
    private function normalizarFlagBinario($val)
    {
        if (is_bool($val)) {
            return $val ? 1 : 0;
        }
        if (is_int($val)) {
            return $val;
        }
        if (is_string($val)) {
            $v = strtolower(trim($val));
            if ($v === '') {
                return '';
            }
            if (in_array($v, ['1', 'true', 'yes', 'si', 'sí'], true)) {
                return 1;
            }
            if (in_array($v, ['0', 'false', 'no'], true)) {
                return 0;
            }
            return $val;
        }
        return $val;
    }

    /**
     * Normaliza formatos comunes de fecha de entrega hacia YYYY-MM-DD sin alterar la fecha calendario.
     *
     * @param mixed $val
     * @return mixed
     */
    public function normalizarFechaEntrega($val)
    {
        if (!is_string($val)) {
            return $val;
        }
        $raw = trim($val);
        if ($raw === '') {
            return null;
        }

        // YYYY-MM-DD
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return $raw;
        }

        // ISO-8601 o datetime (YYYY-MM-DDTHH:MM... o YYYY-MM-DD HH:MM...) sin conversión de zona horaria
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $raw, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }

        // YYYY/MM/DD
        if (preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $raw, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
        }

        // DD/MM/YYYY o DD-MM-YYYY
        if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $raw, $m) === 1
            && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
        }

        return $raw;
    }

    /**
     * Parsea una cadena de coordenadas "lat,lng" o "lat;lng" en [float $lat, float $lng].
     *
     * @param mixed $raw
     * @return array|null
     */
    private function parsearCoordenadasString($raw): ?array
    {
        if ($raw === null || !is_scalar($raw)) {
            return null;
        }
        $str = trim((string)$raw);
        if ($str === '') {
            return null;
        }

        foreach ([',', ';'] as $sep) {
            $parts = array_map('trim', explode($sep, $str));
            if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                return [(float)$parts[0], (float)$parts[1]];
            }
        }

        return null;
    }

    /**
     * Validar datos de pedido
     * 
     * @param array $data
     * @return array
     */
    public function validar(array $data): array
    {
        $data = $this->normalizarEntrada($data);
        $errores = [];

        // 1. Reglas con mensajes descriptivos por campo
        $rules = [
            'numero_orden' => [
                'required' => true, 'numeric' => true, 'min' => 1,
                'messages' => [
                    'required' => 'El numero_orden es obligatorio. Debe ser un entero positivo, ej: "numero_orden": 8741.',
                    'numeric'  => 'El numero_orden debe ser un número entero positivo (sin letras ni guiones). Valor recibido: "%s".',
                    'min'      => 'El numero_orden debe ser mayor a 0.',
                ],
            ],
            'destinatario' => [
                'required' => true, 'min_len' => 2,
                'messages' => [
                    'required' => 'El campo destinatario es obligatorio. Indica el nombre completo del destinatario.',
                    'min_len'  => 'El destinatario debe tener al menos 2 caracteres. Valor recibido: "%s".',
                ],
            ],
            'id_cliente' => [
                'required' => true, 'numeric' => true,
                'messages' => [
                    'required' => 'El id_cliente es obligatorio. Indica el ID numérico del cliente al que pertenece el pedido.',
                    'numeric'  => 'El id_cliente debe ser un número entero. Valor recibido: "%s".',
                ],
            ],
            'id_proveedor' => [
                'required' => true, 'numeric' => true,
                'messages' => [
                    'required' => 'El id_proveedor es obligatorio. Indica el ID numérico del proveedor (empresa de mensajería).',
                    'numeric'  => 'El id_proveedor debe ser un número entero. Valor recibido: "%s".',
                ],
            ],
            'telefono' => [
                'required' => true, 'min_len' => 7,
                'messages' => [
                    'required' => 'El teléfono del destinatario es obligatorio.',
                    'min_len'  => 'El telefono debe tener al menos 7 dígitos. Valor recibido: "%s".',
                ],
            ],
            'direccion' => [
                'required' => true, 'min_len' => 5,
                'messages' => [
                    'required' => 'La dirección de entrega es obligatoria.',
                    'min_len'  => 'La direccion debe tener al menos 5 caracteres. Valor recibido: "%s".',
                ],
            ],
            'comentario' => [
                'required' => true, 'min_len' => 1,
                'messages' => [
                    'required' => 'El campo comentario es obligatorio. Si no hay comentario, envía el valor "-".',
                    'min_len'  => 'El comentario no puede estar vacío. Si no hay comentario, envía el valor "-".',
                ],
            ],
            'id_pais'         => ['required' => false, 'numeric' => true,
                'messages' => ['numeric' => 'El id_pais debe ser un número entero (ID del país). Valor recibido: "%s".']],
            'id_departamento' => ['required' => false, 'numeric' => true,
                'messages' => ['numeric' => 'El id_departamento debe ser un número entero. Valor recibido: "%s".']],
            'id_municipio'    => ['required' => false, 'numeric' => true,
                'messages' => ['numeric' => 'El id_municipio debe ser un número entero. Valor recibido: "%s".']],
            'zona'            => ['required' => false, 'max_len' => 100,
                'messages' => ['max_len' => 'La zona no debe exceder 100 caracteres.']],
            'codigo_postal'   => ['required' => false],
            'code_city'       => ['required' => false],   // Código de ciudad para HLExpress (city_dane_code)
            'fecha_entrega'   => [
                'required' => false, 'date' => true,
                'messages' => ['date' => 'La fecha_entrega debe estar en formato YYYY-MM-DD, ej: "2026-03-15". Valor recibido: "%s".'],
            ],
            'precio_total_local' => [
                'required' => true, 'numeric' => true,
                // min_val se valida manualmente después del foreach según el flag 'cortesia'
                'messages' => [
                    'required' => 'El precio_total_local es obligatorio. Indica el precio total en moneda local, ej: 673.',
                    'numeric'  => 'El precio_total_local debe ser un número. Valor recibido: "%s".',
                ],
            ],
            'es_combo' => [
                'required' => true, 'in' => [0, 1],
                'messages' => [
                    'required' => 'El campo es_combo es obligatorio. Envía 1 si es combo de productos, 0 si es producto simple.',
                    'in'       => 'El campo es_combo solo acepta 0 (producto simple) o 1 (combo). Valor recibido: "%s".',
                ],
            ],
            'cortesia' => [
                'required' => false, 'in' => [0, 1],
                'messages' => [
                    'in' => 'El campo cortesia solo acepta 0 (pedido normal), 1 o true (pedido de cortesía sin costo). Valor recibido: "%s".',
                ],
            ],
            'permitir_precio_cero' => [
                'required' => false, 'in' => [0, 1],
                'messages' => [
                    'in' => 'El campo permitir_precio_cero solo acepta 0 (normal) o 1 / true (permitir precio en 0). Valor recibido: "%s".',
                ],
            ],
            'precio_cero' => [
                'required' => false, 'in' => [0, 1],
                'messages' => [
                    'in' => 'El campo precio_cero solo acepta 0 (normal) o 1 / true. Valor recibido: "%s".',
                ],
            ],
            'requiere_productos' => [
                'required' => false, 'in' => [0, 1],
                'messages' => [
                    'in' => 'El campo requiere_productos solo acepta 0 (sin productos) o 1 (con productos). Valor recibido: "%s".',
                ],
            ],
        ];

        foreach ($rules as $field => $config) {
            $val  = $data[$field] ?? null;
            $msgs = $config['messages'] ?? [];

            if ($config['required'] && ($val === null || $val === '')) {
                $errores[$field] = $msgs['required'] ?? "El campo '$field' es obligatorio.";
                continue;
            }

            if (!$config['required'] && ($val === null || $val === '')) {
                continue;
            }

            $valStr = is_scalar($val) ? (string)$val : (string)json_encode($val);

            if (isset($config['numeric']) && !is_numeric($val)) {
                $errores[$field] = isset($msgs['numeric']) ? sprintf($msgs['numeric'], $valStr) : "El campo '$field' debe ser numérico.";
                continue;
            }

            if (isset($config['min']) && (int)$val < $config['min']) {
                $errores[$field] = $msgs['min'] ?? "El campo '$field' debe ser al menos {$config['min']}.";
            }

            if (isset($config['min_val']) && (float)$val < $config['min_val']) {
                $errores[$field] = $msgs['min_val'] ?? "El campo '$field' debe ser mayor a 0.";
            }

            if (isset($config['min_len']) && (!is_scalar($val) || strlen(trim((string)$val)) < $config['min_len'])) {
                $errores[$field] = isset($msgs['min_len']) ? sprintf($msgs['min_len'], $valStr) : "El campo '$field' debe tener al menos {$config['min_len']} caracteres.";
            }

            if (isset($config['max_len']) && (!is_scalar($val) || strlen((string)$val) > $config['max_len'])) {
                $errores[$field] = $msgs['max_len'] ?? "El campo '$field' no debe exceder los {$config['max_len']} caracteres.";
            }

            if (isset($config['in'])) {
                $isValidIntLike = is_int($val)
                    || is_bool($val)
                    || (is_string($val) && preg_match('/^-?\d+$/', trim($val)) === 1);
                if (!$isValidIntLike || !in_array((int)$val, $config['in'], true)) {
                    $errores[$field] = isset($msgs['in']) ? sprintf($msgs['in'], $valStr) : "El campo '$field' solo acepta: " . implode(', ', $config['in']) . ".";
                }
            }

            if (isset($config['date']) && !empty($val)) {
                $d = is_scalar($val) ? DateTime::createFromFormat('Y-m-d', (string)$val) : false;
                if (!$d || $d->format('Y-m-d') !== (string)$val) {
                    $errores[$field] = isset($msgs['date']) ? sprintf($msgs['date'], $valStr) : "El campo '$field' debe estar en formato YYYY-MM-DD.";
                }
            }
        }

        // 1b. Validar precio_total_local según flag cortesia / permitir_precio_cero
        // cortesia / permitir_precio_cero = 1 o true → se permite precio 0 (pedido gratuito/muestra)
        // si no se envía o es 0/false → precio debe ser > 0
        if (!isset($errores['precio_total_local'])) {
            $esCortesia = (isset($data['cortesia']) && ($data['cortesia'] === 1 || $data['cortesia'] === true || $data['cortesia'] === '1'))
                       || (isset($data['permitir_precio_cero']) && ($data['permitir_precio_cero'] === 1 || $data['permitir_precio_cero'] === true || $data['permitir_precio_cero'] === '1'))
                       || (isset($data['precio_cero']) && ($data['precio_cero'] === 1 || $data['precio_cero'] === true || $data['precio_cero'] === '1'));
            $precioVal  = (float)($data['precio_total_local'] ?? 0);
            if (!$esCortesia && $precioVal <= 0) {
                $errores['precio_total_local'] = 'El precio_total_local debe ser mayor a 0. Si el pedido es de cortesía (sin costo), envía "cortesia": 1 o "permitir_precio_cero": 1.';
            }
        }

        // 2. Validar productos
        // El flag requiere_productos viene en el body (como es_combo):
        //   - Omitido o 1 → productos obligatorios
        //   - 0           → productos opcionales, el pedido se crea sin items
        $hasProductsArray   = isset($data['productos']) && is_array($data['productos']) && count($data['productos']) > 0;
        $hasSingleProductId = isset($data['producto_id']) && is_numeric($data['producto_id']);

        // Leer del body; si no viene, default 1 (requerido)
        $requiereProductos = true;
        if (isset($data['requiere_productos']) && is_numeric($data['requiere_productos'])) {
            $requiereProductos = (int)$data['requiere_productos'] !== 0;
        }

        if ($requiereProductos && !$hasSingleProductId && !$hasProductsArray) {
            $errores['productos'] = 'Debes enviar al menos un producto ("productos" o "producto_id"). Si no deseas enviar productos, añade "requiere_productos": 0 en el body.';
        }

        if ($hasProductsArray) {
            foreach ($data['productos'] as $i => $pi) {
                if (!isset($pi['producto_id']) || !is_numeric($pi['producto_id'])) {
                    $errores["productos[$i].producto_id"] = "El producto en posición $i requiere 'producto_id' numérico. Recibido: " . json_encode($pi['producto_id'] ?? null) . ".";
                }
                if (!isset($pi['cantidad']) || !is_numeric($pi['cantidad']) || (int)$pi['cantidad'] <= 0) {
                    $errores["productos[$i].cantidad"] = "El producto en posición $i requiere 'cantidad' mayor a 0. Recibido: " . json_encode($pi['cantidad'] ?? null) . ".";
                }
                if (isset($pi['precio_unitario']) && (!is_numeric($pi['precio_unitario']) || (float)$pi['precio_unitario'] < 0)) {
                    $errores["productos[$i].precio_unitario"] = "El precio_unitario del producto en posición $i debe ser numérico >= 0. Recibido: " . json_encode($pi['precio_unitario']) . ".";
                }
                if (isset($pi['precio_usd']) && (!is_numeric($pi['precio_usd']) || (float)$pi['precio_usd'] < 0)) {
                    $errores["productos[$i].precio_usd"] = "El precio_usd del producto en posición $i debe ser numérico >= 0. Recibido: " . json_encode($pi['precio_usd']) . ".";
                }
            }
        }

        // 3. Validar existencia de cliente
        if (!isset($errores['id_cliente'])) {
            $cliente = (new UsuarioModel())->obtenerPorId((int)$data['id_cliente']);
            if (!$cliente) {
                $errores['id_cliente'] = "El cliente con id_cliente={$data['id_cliente']} no existe en el sistema. Verifica el ID.";
            }
        }

        // 4. Validar unicidad de numero_orden por cliente
        if (!isset($errores['numero_orden']) && !isset($errores['id_cliente'])) {
            if (PedidosModel::existeNumeroOrden($data['numero_orden'], $data['id_cliente'])) {
                $errores['numero_orden'] = "El numero_orden {$data['numero_orden']} ya existe para el cliente id={$data['id_cliente']}. Debes usar un número diferente.";
            }
        }

        // 5. Validar jerarquía geográfica
        if (!isset($errores['id_departamento']) && !empty($data['id_departamento']) && !empty($data['id_pais'])) {
            $depto = DepartamentoModel::obtenerPorId((int)$data['id_departamento']);
            if (!$depto) {
                $errores['id_departamento'] = "El departamento con id={$data['id_departamento']} no existe en el sistema.";
            } elseif ((int)$depto['id_pais'] !== (int)$data['id_pais']) {
                $errores['id_departamento'] = "El departamento id={$data['id_departamento']} no pertenece al país id={$data['id_pais']}.";
            }
        }

        if (!isset($errores['id_municipio']) && !empty($data['id_municipio']) && !empty($data['id_departamento'])) {
            $muni = MunicipioModel::obtenerPorId((int)$data['id_municipio']);
            if (!$muni) {
                $errores['id_municipio'] = "El municipio con id={$data['id_municipio']} no existe en el sistema.";
            } elseif ((int)$muni['id_departamento'] !== (int)$data['id_departamento']) {
                $errores['id_municipio'] = "El municipio id={$data['id_municipio']} no pertenece al departamento id={$data['id_departamento']}.";
            }
        }

        // 6. Validar datos de recolección (origen) si se incluyen
        if (array_key_exists('recoleccion', $data)) {
            $rec = $data['recoleccion'];
            if ($rec !== null) {
                if (!is_array($rec)) {
                    $errores['recoleccion'] = "El campo recoleccion debe ser un objeto con los datos de recolección o null.";
                } elseif (empty($rec)) {
                    $errores['recoleccion'] = "El objeto recoleccion no puede estar vacío si se incluye.";
                } else {
                    require_once __DIR__ . '/../../services/PedidoRecoleccionService.php';
                    $valRec = PedidoRecoleccionService::validarYNormalizar($rec);
                    if (!$valRec['success']) {
                        foreach ($valRec['errors'] as $fieldKey => $msg) {
                            $errores[$fieldKey] = $msg;
                        }
                    }
                }
            }
        }

        if (!empty($errores)) {
            return ["success" => false, "message" => "VALIDATION_ERROR", "fields" => $errores];
        }

        return ["success" => true];
    }

    // ========== Métodos privados de ayuda ==========

    private function procesarProductos(array $data): array
    {
        $items = [];

        if (!empty($data['productos']) && is_array($data['productos'])) {
            foreach ($data['productos'] as $pi) {
                if (empty($pi['producto_id']) || !is_numeric($pi['producto_id'])) {
                    throw new Exception("Cada item en 'productos' debe incluir 'producto_id' numérico.");
                }
                $prodId = (int)$pi['producto_id'];
                $cantidadItem = isset($pi['cantidad']) ? (int)$pi['cantidad'] : 0;
                if ($cantidadItem <= 0) {
                    throw new Exception("Cada item en 'productos' debe incluir 'cantidad' mayor a cero.");
                }

                $precioUnitario = null;
                if (isset($pi['precio_unitario']) && is_numeric($pi['precio_unitario'])) {
                    $precioUnitario = (float)$pi['precio_unitario'];
                } elseif (isset($pi['precio_usd']) && is_numeric($pi['precio_usd'])) {
                    $precioUnitario = (float)$pi['precio_usd'];
                } elseif (isset($pi['precio']) && is_numeric($pi['precio'])) {
                    $precioUnitario = (float)$pi['precio'];
                }

                $descuento = isset($pi['descuento_porcentaje']) && is_numeric($pi['descuento_porcentaje'])
                    ? (float)$pi['descuento_porcentaje']
                    : (isset($pi['descuento']) && is_numeric($pi['descuento']) ? (float)$pi['descuento'] : 0.0);

                $items[] = [
                    'id_producto'          => $prodId,
                    'cantidad'             => $cantidadItem,
                    'precio_unitario_usd'  => $precioUnitario,
                    'descuento_porcentaje' => $descuento,
                    'cantidad_devuelta'    => isset($pi['cantidad_devuelta']) ? (int)$pi['cantidad_devuelta'] : 0,
                ];
            }
        } elseif (!empty($data['producto_id']) && is_numeric($data['producto_id'])) {
            // Campo simple producto_id
            $precioUnitario = null;
            if (isset($data['precio_unitario']) && is_numeric($data['precio_unitario'])) {
                $precioUnitario = (float)$data['precio_unitario'];
            } elseif (isset($data['precio_usd']) && is_numeric($data['precio_usd'])) {
                $precioUnitario = (float)$data['precio_usd'];
            } elseif (isset($data['precio']) && is_numeric($data['precio'])) {
                $precioUnitario = (float)$data['precio'];
            }

            $descuento = isset($data['descuento_porcentaje']) && is_numeric($data['descuento_porcentaje'])
                ? (float)$data['descuento_porcentaje']
                : (isset($data['descuento']) && is_numeric($data['descuento']) ? (float)$data['descuento'] : 0.0);

            $items[] = [
                'id_producto'          => (int)$data['producto_id'],
                'cantidad'             => isset($data['cantidad']) ? (int)$data['cantidad'] : 1,
                'precio_unitario_usd'  => $precioUnitario,
                'descuento_porcentaje' => $descuento,
                'cantidad_devuelta'    => isset($data['cantidad_devuelta']) ? (int)$data['cantidad_devuelta'] : 0,
            ];
        }
        // Si no viene ninguno y la validación lo permitió (requiere_productos = 0),
        // retornamos [] y el pedido se crea sin productos.

        return $items;
    }

    private function procesarCoordenadas(array $data): array
    {
        // 1. Campos explícitos latitud/longitud — máxima prioridad
        $latitud  = isset($data['latitud'])  && is_numeric($data['latitud'])  ? (float)$data['latitud']  : null;
        $longitud = isset($data['longitud']) && is_numeric($data['longitud']) ? (float)$data['longitud'] : null;

        // Si ambos son 0.0, tratar como no provistos (inválidos)
        if ($latitud === 0.0 && $longitud === 0.0) {
            $latitud  = null;
            $longitud = null;
        }

        // 2. Campo coordenadas "lat,lng" o "lat;lng" — segunda prioridad
        if (($latitud === null || $longitud === null) && !empty($data['coordenadas'])) {
            $coords = $this->parsearCoordenadasString($data['coordenadas']);
            if ($coords !== null) {
                $latitud  = $coords[0];
                $longitud = $coords[1];
            }
        }

        // Si coordenadas resultó en 0,0 también se descarta
        if ($latitud === 0.0 && $longitud === 0.0) {
            $latitud  = null;
            $longitud = null;
        }

        // 3. Fallback: extraer del comentario — si lat/lng están vacíos o eran 0,0
        if ($latitud === null || $longitud === null) {
            [$latitud, $longitud] = $this->extraerCoordenadasDeTexto($data['comentario'] ?? null);
        }

        // Si no se proporcionan coordenadas válidas, usar valores por defecto (0.0, 0.0)
        if (!is_numeric($latitud) || !is_numeric($longitud)) {
            return [0.0, 0.0];
        }

        return [(float)$latitud, (float)$longitud];
    }

    /**
     * Extrae un par de coordenadas (lat, lng) de un texto libre.
     * Busca el patrón: número decimal con al menos 4 decimales, coma, número decimal con al menos 4 decimales.
     * La alta precisión decimal evita capturar precios u otros números cortos en el comentario.
     *
     * @param string|null $texto
     * @return array [float|null $lat, float|null $lng]
     */
    private function extraerCoordenadasDeTexto(?string $texto): array
    {
        if (empty($texto)) return [null, null];

        // Patrón: decimal con signo opcional y >=4 dígitos tras el punto
        $pattern = '/(-?\d{1,3}\.\d{4,})\s*,\s*(-?\d{1,3}\.\d{4,})/';
        if (preg_match($pattern, $texto, $m)) {
            return [(float)$m[1], (float)$m[2]];
        }

        return [null, null];
    }

    /**
     * Validar existencia de FKs en BD: moneda, vendedor, proveedor, municipio, barrio.
     *
     * Retorna un array asociativo de errores por campo (field => mensaje), o [] si todo OK.
     * No lanza excepciones: los errores se devuelven para que el llamador decida cómo responder.
     *
     * @param array $data
     * @return array  ['id_moneda' => 'mensaje', ...] | []
     */
    private function validarRelaciones(array $data): array
    {
        $errores = [];

        // Validar moneda
        $monedaId = isset($data['id_moneda']) ? (int)$data['id_moneda'] : null;
        if ($monedaId !== null && $monedaId !== 0) {
            $m = MonedaModel::obtenerPorId($monedaId);
            if (!$m) {
                $errores['id_moneda'] = "La moneda con id_moneda={$monedaId} no existe en el sistema. Verifica el ID o contacta al administrador.";
            }
        }

        // Validar vendedor
        $vendedorId = isset($data['id_vendedor']) && is_numeric($data['id_vendedor']) ? (int)$data['id_vendedor'] : null;
        if ($vendedorId !== null) {
            $uv = (new UsuarioModel())->obtenerPorId($vendedorId);
            if (!$uv) {
                $errores['id_vendedor'] = "El vendedor con id_vendedor={$vendedorId} no existe en el sistema.";
            }
        }

        // Validar proveedor
        $proveedorId = isset($data['id_proveedor']) && is_numeric($data['id_proveedor']) ? (int)$data['id_proveedor'] : null;
        if ($proveedorId !== null) {
            $up = (new UsuarioModel())->obtenerPorId($proveedorId);
            if (!$up) {
                $errores['id_proveedor'] = "El proveedor con id_proveedor={$proveedorId} no existe en el sistema. Verifica el ID o contacta al administrador.";
            }
        }

        // Validar municipio
        $municipioId = isset($data['id_municipio']) && is_numeric($data['id_municipio']) ? (int)$data['id_municipio'] : null;
        if ($municipioId !== null) {
            $mm = MunicipioModel::obtenerPorId($municipioId);
            if (!$mm) {
                $errores['id_municipio'] = "El municipio con id_municipio={$municipioId} no existe en el sistema.";
            }
        }

        // Validar barrio
        $barrioId = isset($data['id_barrio']) && is_numeric($data['id_barrio']) ? (int)$data['id_barrio'] : null;
        if ($barrioId !== null) {
            $bb = BarrioModel::obtenerPorId($barrioId);
            if (!$bb) {
                $errores['id_barrio'] = "El barrio con id_barrio={$barrioId} no existe en el sistema.";
            }
        }

        return $errores;
    }

    private function extraerPrecioLocal(array $data): ?float
    {
        if (array_key_exists('precio_local', $data) && is_numeric($data['precio_local'])) {
            return (float)$data['precio_local'];
        }
        if (array_key_exists('precio', $data) && is_numeric($data['precio'])) {
            return (float)$data['precio'];
        }
        return null;
    }

    private function calcularPrecioUsd(?float $precioLocal, ?int $monedaId): ?float
    {
        if ($precioLocal !== null && $monedaId !== null) {
            $moneda = PedidosModel::obtenerMonedaPorId($monedaId);
            if ($moneda && isset($moneda['tasa_usd'])) {
                $tasa = (float)$moneda['tasa_usd'];
                if ($tasa > 0) {
                    return round($precioLocal * $tasa, 2);
                }
            }
        }
        return null;
    }

    /**
     * Resolver el nombre del barrio desde id_barrio si Location no viene explícito.
     * LogisPro necesita el nombre en texto, no el ID numérico.
     */
    private function resolverLocation(array $data): ?string
    {
        // 1. Si viene Location explícito en el request, usarlo
        $location = $data['Location'] ?? $data['location'] ?? null;
        if (!empty($location)) return $location;

        // 2. Fallback: campo 'barrio' como texto libre (no un ID numérico)
        if (!empty($data['barrio']) && !is_numeric($data['barrio'])) return $data['barrio'];

        // 3. Fallback: resolver nombre del barrio desde id_barrio en la BD
        //    Es el caso más común: la interfaz envía id_barrio (int) pero no el nombre.
        $barrioId = $data['id_barrio'] ?? null;
        if ($barrioId && is_numeric($barrioId) && (int)$barrioId > 0) {
            try {
                $barrio = BarrioModel::obtenerPorId((int)$barrioId);
                if ($barrio && !empty($barrio['nombre'])) return $barrio['nombre'];
            } catch (Exception $e) {
                error_log('PedidoApiController::resolverLocation error: ' . $e->getMessage());
            }
        }

        return null;
    }

    private function construirPayload(array $data, float $latitud, float $longitud, ?float $precioLocal, ?float $precioUsd, ?int $monedaId): array
    {
        $vendedorId = isset($data['id_vendedor']) && is_numeric($data['id_vendedor']) ? (int)$data['id_vendedor'] : null;
        $proveedorId = isset($data['id_proveedor']) && is_numeric($data['id_proveedor']) ? (int)$data['id_proveedor'] : null;
        $municipioId = isset($data['id_municipio']) && is_numeric($data['id_municipio']) ? (int)$data['id_municipio'] : null;
        $barrioId = isset($data['id_barrio']) && is_numeric($data['id_barrio']) ? (int)$data['id_barrio'] : null;
        $idCliente = isset($data['id_cliente']) && is_numeric($data['id_cliente']) ? (int)$data['id_cliente'] : null;

        // Combo pricing fields
        $precioTotalLocal = (array_key_exists('precio_total_local', $data) && is_numeric($data['precio_total_local'])) ? (float)$data['precio_total_local'] : null;
        $precioTotalUsd = (array_key_exists('precio_total_usd', $data) && is_numeric($data['precio_total_usd'])) ? (float)$data['precio_total_usd'] : null;
        $tasaConversionUsd = (array_key_exists('tasa_conversion_usd', $data) && is_numeric($data['tasa_conversion_usd'])) ? (float)$data['tasa_conversion_usd'] : null;
        
        // Auto-calculate precio_total_usd if only local price is provided
        if ($precioTotalLocal !== null && $precioTotalUsd === null && $monedaId !== null) {
            $moneda = PedidosModel::obtenerMonedaPorId($monedaId);
            if ($moneda && isset($moneda['tasa_usd'])) {
                $tasa = (float)$moneda['tasa_usd'];
                if ($tasa > 0) {
                    $precioTotalUsd = round($precioTotalLocal / $tasa, 2);
                    $tasaConversionUsd = $tasa;
                }
            }
        }

        // Logic to auto-detect combo if not provided
        $esCombo = isset($data['es_combo']) ? (int)$data['es_combo'] : 0;
        
        // If not explicitly set to 1, check the product definition
        // This handles both "single product" (top-level id) and "product list" (first item)
        if ($esCombo === 0) {
            $prodId = $data['producto_id'] ?? $data['id_producto'] ?? null;
            
            // If top-level id missing, check first item in productos array
            if (!$prodId && !empty($data['productos']) && is_array($data['productos'])) {
                $firstItem = reset($data['productos']);
                $prodId = $firstItem['producto_id'] ?? $firstItem['id_producto'] ?? $firstItem['id'] ?? null;
            }

            if ($prodId) {
                 require_once __DIR__ . '/../../modelo/producto.php';
                 $prodData = ProductoModel::obtenerPorId($prodId);
                 if ($prodData && isset($prodData['es_combo']) && $prodData['es_combo'] == 1) {
                     $esCombo = 1;
                 }
            }
        }

        $payload = [
            'numero_orden' => $data['numero_orden'],
            'destinatario' => $data['destinatario'],
            'telefono' => $data['telefono'] ?? '',
            'direccion' => $data['direccion'] ?? '',
            'comentario' => $data['comentario'] ?? null,
            // IMPORTANTE: Al crear un pedido siempre se fuerza estado=1 (En Bodega).
            // Esto garantiza que PedidoService::aplicarStockPorEstado() ejecute siempre
            // la reserva de stock. Si un pedido se crea con estado 2 o superior,
            // la salida física nunca se registra y el stock queda incorrecto.
            // El cambio de estado debe realizarse DESPUÉS de crear el pedido.
            'estado' => 1,
            'vendedor' => $vendedorId,
            'proveedor' => $proveedorId,
            'id_moneda' => $monedaId ?? 0,
            'moneda' => $monedaId ?? 0,
            'id_vendedor' => $vendedorId,
            'vendedor' => $vendedorId,
            'id_proveedor' => $proveedorId,
            'proveedor' => $proveedorId,
            'id_cliente' => $idCliente,
            'latitud' => $latitud,
            'longitud' => $longitud,
            'id_pais' => $data['id_pais'] ?? $data['pais'] ?? null,
            'id_departamento' => $data['id_departamento'] ?? $data['departamento'] ?? null,
            'id_municipio' => $data['id_municipio'] ?? $data['municipio'] ?? null,
            'id_barrio' => $data['id_barrio'] ?? $data['barrio'] ?? null,
            'municipio' => $data['municipio_nombre'] ?? null,
            'barrio' => $data['barrio_nombre'] ?? null,
            'zona' => $data['zona'] ?? null,
            'codigo_postal' => !empty($data['codigo_postal']) ? $data['codigo_postal'] : ($data['postalCode'] ?? null),
            'precio_local' => $precioLocal,
            'precio_usd' => $precioUsd,
            // Combo pricing fields
            'precio_total_local' => $precioTotalLocal,
            'precio_total_usd' => $precioTotalUsd,
            'tasa_conversion_usd' => $tasaConversionUsd,
            'es_combo' => $esCombo,
            'fecha_entrega' => $data['fecha_entrega'] ?? null,
            'fecha_ingreso' => $data['fecha_registro'] ?? $data['created_at'] ?? $data['fecha_ingreso'] ?? null,
            'id_codigo_postal' => $data['id_codigo_postal'] ?? null,
            // Campos especiales de dirección (tolerante a variaciones de nombre)
            'municipalitiesName' => $data['municipalitiesName'] ?? $data['municipalityName'] ?? null,
            'postalCode'         => !empty($data['postalCode']) ? $data['postalCode'] : ($data['codigo_postal'] ?? null),
            'departmentName'     => $data['departmentName']     ?? null,
            // Location = barrio/colonia para LogisPro. Se resuelve automáticamente
            // desde id_barrio si no viene explícito en el request.
            'Location'           => $this->resolverLocation($data),
            'betweenStreets'     => $data['betweenStreets']     ?? $data['entre_calles'] ?? null,
            // Courier Service
            'courier_service'    => !empty($data['courier_service']) ? trim($data['courier_service']) : null,
            // Código de ciudad para HLExpress (city_dane_code). Se usa como prioridad en HLExpressProvider.
            'code_city'          => !empty($data['code_city']) ? trim($data['code_city']) : '',
            // Flag de control de productos — se pasa al modelo para que respete la regla
            'requiere_productos' => isset($data['requiere_productos']) ? (int)$data['requiere_productos'] : 1,
            // Flag de cortesía / permitir precio cero
            'cortesia'           => ((isset($data['cortesia']) && ($data['cortesia'] === 1 || $data['cortesia'] === true || $data['cortesia'] === '1'))
                                  || (isset($data['permitir_precio_cero']) && ($data['permitir_precio_cero'] === 1 || $data['permitir_precio_cero'] === true || $data['permitir_precio_cero'] === '1'))
                                  || (isset($data['precio_cero']) && ($data['precio_cero'] === 1 || $data['precio_cero'] === true || $data['precio_cero'] === '1'))) ? 1 : 0,
        ];

        if (!empty($data['recoleccion']) && is_array($data['recoleccion'])) {
            $payload['recoleccion'] = $data['recoleccion'];
        }

        // Normalizar valores 0 a null
        if ($payload['vendedor'] === 0) $payload['vendedor'] = null;
        if ($payload['proveedor'] === 0) $payload['proveedor'] = null;
        if ($payload['moneda'] === 0) $payload['moneda'] = null;

        return $payload;
    }

    private function construirPayloadMultiple(array $pedido): array
    {
        // Logic to auto-detect combo if not provided
        $esCombo = isset($pedido['es_combo']) ? (int)$pedido['es_combo'] : 0;
        
        if ($esCombo === 0) {
            $prodId = $pedido['producto_id'] ?? $pedido['id_producto'] ?? null;
            
            // If top-level id missing, check first item in productos array
            if (!$prodId && !empty($pedido['productos']) && is_array($pedido['productos'])) {
                $firstItem = reset($pedido['productos']);
                $prodId = $firstItem['producto_id'] ?? $firstItem['id_producto'] ?? $firstItem['id'] ?? null;
            }

            if ($prodId) {
                 require_once __DIR__ . '/../../modelo/producto.php';
                 $prodData = ProductoModel::obtenerPorId($prodId);
                 if ($prodData && isset($prodData['es_combo']) && $prodData['es_combo'] == 1) {
                     $esCombo = 1;
                 }
            }
        }

        // 1. Campos explícitos latitud/longitud — máxima prioridad
        $lat = isset($pedido['latitud'])  && is_numeric($pedido['latitud'])  ? (float)$pedido['latitud']  : null;
        $lng = isset($pedido['longitud']) && is_numeric($pedido['longitud']) ? (float)$pedido['longitud'] : null;

        // Si ambos son 0.0, tratar como no provistos (inválidos)
        if ($lat === 0.0 && $lng === 0.0) {
            $lat = null;
            $lng = null;
        }

        // 2. Campo coordenadas "lat,lng" o "lat;lng" — segunda prioridad
        if (($lat === null || $lng === null) && !empty($pedido['coordenadas'])) {
            $coords = $this->parsearCoordenadasString($pedido['coordenadas']);
            if ($coords !== null) {
                $lat = $coords[0];
                $lng = $coords[1];
            }
        }

        // Si coordenadas resultó en 0,0 también se descarta
        if ($lat === 0.0 && $lng === 0.0) {
            $lat = null;
            $lng = null;
        }

        // 3. Fallback: extraer del comentario — si lat/lng están vacíos o eran 0,0
        if ($lat === null || $lng === null) {
            [$lat, $lng] = $this->extraerCoordenadasDeTexto($pedido['comentario'] ?? null);
        }

        return [
            'numero_orden' => isset($pedido['numero_orden']) ? (int)$pedido['numero_orden'] : null,
            'destinatario' => $pedido['destinatario'] ?? null,
            'telefono' => $pedido['telefono'] ?? null,
            'direccion' => $pedido['direccion'] ?? null,
            'comentario' => $pedido['comentario'] ?? null,
            // IMPORTANTE: Al crear un pedido siempre se fuerza estado=1 (En Bodega).
            // Esto garantiza que PedidoService::aplicarStockPorEstado() ejecute siempre
            // la reserva de stock. Ver corrección 2026-07-04.
            'estado' => 1,
            'id_moneda' => isset($pedido['id_moneda']) ? (int)$pedido['id_moneda'] : (isset($pedido['moneda']) ? (int)$pedido['moneda'] : null),
            'moneda' => isset($pedido['id_moneda']) ? (int)$pedido['id_moneda'] : (isset($pedido['moneda']) ? (int)$pedido['moneda'] : null),
            'id_vendedor' => isset($pedido['id_vendedor']) ? (int)$pedido['id_vendedor'] : (isset($pedido['vendedor']) ? (int)$pedido['vendedor'] : null),
            'vendedor' => isset($pedido['id_vendedor']) ? (int)$pedido['id_vendedor'] : (isset($pedido['vendedor']) ? (int)$pedido['vendedor'] : null),
            'id_proveedor' => isset($pedido['id_proveedor']) ? (int)$pedido['id_proveedor'] : (isset($pedido['proveedor']) ? (int)$pedido['proveedor'] : null),
            'proveedor' => isset($pedido['id_proveedor']) ? (int)$pedido['id_proveedor'] : (isset($pedido['proveedor']) ? (int)$pedido['proveedor'] : null),
            'id_cliente' => isset($pedido['id_cliente']) ? (int)$pedido['id_cliente'] : (isset($pedido['cliente']) ? (int)$pedido['cliente'] : null),
            'latitud' => $lat,
            'longitud' => $lng,
            'id_pais' => $pedido['id_pais'] ?? $pedido['pais'] ?? null,
            'id_departamento' => $pedido['id_departamento'] ?? $pedido['departamento'] ?? null,
            'id_municipio' => $pedido['id_municipio'] ?? $pedido['municipio'] ?? null,
            'id_barrio' => $pedido['id_barrio'] ?? $pedido['barrio'] ?? null,
            'municipio' => $pedido['municipio_nombre'] ?? null,
            'barrio' => $pedido['barrio_nombre'] ?? null,
            'zona' => $pedido['zona'] ?? null,
            'codigo_postal' => !empty($pedido['codigo_postal']) ? $pedido['codigo_postal'] : ($pedido['postalCode'] ?? null),
            'precio_local' => $pedido['precio_local'] ?? $pedido['precio'] ?? null,
            'precio_usd' => $pedido['precio_usd'] ?? null,
            // Combo pricing fields
            'precio_total_local' => $pedido['precio_total_local'] ?? null,
            'precio_total_usd' => (isset($pedido['precio_total_usd']) && is_numeric($pedido['precio_total_usd']))
                ? (float)$pedido['precio_total_usd']
                : ((isset($pedido['precio_total_local']) && is_numeric($pedido['precio_total_local']) && isset($pedido['tasa_conversion_usd']) && is_numeric($pedido['tasa_conversion_usd']) && (float)$pedido['tasa_conversion_usd'] > 0)
                    ? round((float)$pedido['precio_total_local'] / (float)$pedido['tasa_conversion_usd'], 2)
                    : null),
            'tasa_conversion_usd' => (isset($pedido['tasa_conversion_usd']) && is_numeric($pedido['tasa_conversion_usd'])) ? (float)$pedido['tasa_conversion_usd'] : null,
            'es_combo' => $esCombo,
            'fecha_entrega' => $pedido['fecha_entrega'] ?? null,
            'fecha_ingreso' => $pedido['fecha_registro'] ?? $pedido['created_at'] ?? $pedido['fecha_ingreso'] ?? null,
            'id_codigo_postal' => $pedido['id_codigo_postal'] ?? null,
            // Campos especiales de dirección (tolerante a variaciones de nombre)
            'municipalitiesName' => $pedido['municipalitiesName'] ?? $pedido['municipalityName'] ?? null,
            'postalCode'         => !empty($pedido['postalCode']) ? $pedido['postalCode'] : ($pedido['codigo_postal'] ?? null),
            'departmentName'     => $pedido['departmentName']     ?? null,
            // Location = barrio/colonia para LogisPro. Se resuelve automáticamente
            // desde id_barrio si no viene explícito en el request.
            'Location'           => $this->resolverLocation($pedido),
            'betweenStreets'     => $pedido['betweenStreets']     ?? $pedido['entre_calles'] ?? null,
            // Courier Service
            'courier_service'    => !empty($pedido['courier_service']) ? trim($pedido['courier_service']) : null,
            // Código de ciudad para HLExpress (city_dane_code). Se usa como prioridad en HLExpressProvider.
            'code_city'          => !empty($pedido['code_city']) ? trim($pedido['code_city']) : '',
            // Flag de control de productos
            'requiere_productos' => isset($pedido['requiere_productos']) ? (int)$pedido['requiere_productos'] : 1,
            // Flag de cortesía / permitir precio cero
            'cortesia'           => ((isset($pedido['cortesia']) && ($pedido['cortesia'] === 1 || $pedido['cortesia'] === true || $pedido['cortesia'] === '1'))
                                  || (isset($pedido['permitir_precio_cero']) && ($pedido['permitir_precio_cero'] === 1 || $pedido['permitir_precio_cero'] === true || $pedido['permitir_precio_cero'] === '1'))
                                  || (isset($pedido['precio_cero']) && ($pedido['precio_cero'] === 1 || $pedido['precio_cero'] === true || $pedido['precio_cero'] === '1'))) ? 1 : 0,
        ];

        if (!empty($pedido['recoleccion']) && is_array($pedido['recoleccion'])) {
            $payload['recoleccion'] = $pedido['recoleccion'];
        }

        return $payload;
    }

    private function procesarProductosMultiple(array $pedido): array
    {
        $items = [];
        
        if (isset($pedido['productos']) && is_array($pedido['productos']) && count($pedido['productos']) > 0) {
            foreach ($pedido['productos'] as $pi) {
                $pid = $pi['producto_id'] ?? $pi['id_producto'] ?? $pi['id'] ?? null;
                $qty = $pi['cantidad'] ?? $pi['qty'] ?? $pi['cantidad_producto'] ?? null;
                if (!is_numeric($pid) || !is_numeric($qty) || (int)$qty <= 0) continue;

                $precioUnitario = null;
                if (isset($pi['precio_unitario']) && is_numeric($pi['precio_unitario'])) {
                    $precioUnitario = (float)$pi['precio_unitario'];
                } elseif (isset($pi['precio_usd']) && is_numeric($pi['precio_usd'])) {
                    $precioUnitario = (float)$pi['precio_usd'];
                } elseif (isset($pi['precio']) && is_numeric($pi['precio'])) {
                    $precioUnitario = (float)$pi['precio'];
                }

                $descuento = isset($pi['descuento_porcentaje']) && is_numeric($pi['descuento_porcentaje'])
                    ? (float)$pi['descuento_porcentaje']
                    : (isset($pi['descuento']) && is_numeric($pi['descuento']) ? (float)$pi['descuento'] : 0.0);

                $items[] = [
                    'id_producto'          => (int)$pid,
                    'cantidad'             => (int)$qty,
                    'precio_unitario_usd'  => $precioUnitario,
                    'descuento_porcentaje' => $descuento,
                    'cantidad_devuelta'    => 0
                ];
            }
        } else {
            $pid = $pedido['producto_id'] ?? $pedido['id_producto'] ?? null;
            $qty = $pedido['cantidad'] ?? $pedido['cantidad_producto'] ?? null;
            if (is_numeric($pid) && is_numeric($qty) && (int)$qty > 0) {
                $precioUnitario = null;
                if (isset($pedido['precio_unitario']) && is_numeric($pedido['precio_unitario'])) {
                    $precioUnitario = (float)$pedido['precio_unitario'];
                } elseif (isset($pedido['precio_usd']) && is_numeric($pedido['precio_usd'])) {
                    $precioUnitario = (float)$pedido['precio_usd'];
                } elseif (isset($pedido['precio']) && is_numeric($pedido['precio'])) {
                    $precioUnitario = (float)$pedido['precio'];
                }

                $descuento = isset($pedido['descuento_porcentaje']) && is_numeric($pedido['descuento_porcentaje'])
                    ? (float)$pedido['descuento_porcentaje']
                    : (isset($pedido['descuento']) && is_numeric($pedido['descuento']) ? (float)$pedido['descuento'] : 0.0);

                $items[] = [
                    'id_producto'          => (int)$pid,
                    'cantidad'             => (int)$qty,
                    'precio_unitario_usd'  => $precioUnitario,
                    'descuento_porcentaje' => $descuento,
                    'cantidad_devuelta'    => 0
                ];
            }
        }

        return $items;
    }

    /**
     * Obtener la moneda local del proveedor basada en su país
     * 
     * @param int $proveedorId
     * @return int|null ID de la moneda o null si no se encuentra
     */
    private function obtenerMonedaDeProveedor(int $proveedorId): ?int
    {
        try {
            $conexion = new Conexion();
            $db = $conexion->conectar();
            
            // Obtener el id_pais del proveedor
            $stmt = $db->prepare("
                SELECT u.id_pais 
                FROM usuarios u 
                WHERE u.id = :proveedor_id
            ");
            $stmt->bindValue(':proveedor_id', $proveedorId, PDO::PARAM_INT);
            $stmt->execute();
            $usuario = $stmt->fetch(PDO::FETCH_ASSOC);
            
            error_log("DEBUG - Proveedor ID: $proveedorId, id_pais: " . ($usuario['id_pais'] ?? 'NULL'));
            
            if (!$usuario || !$usuario['id_pais']) {
                error_log("DEBUG - Proveedor sin id_pais configurado");
                return null;
            }
            
            // Obtener la moneda local del país
            $stmt = $db->prepare("
                SELECT id_moneda_local 
                FROM paises 
                WHERE id = :id_pais
            ");
            $stmt->bindValue(':id_pais', $usuario['id_pais'], PDO::PARAM_INT);
            $stmt->execute();
            $pais = $stmt->fetch(PDO::FETCH_ASSOC);
            
            error_log("DEBUG - País ID: " . $usuario['id_pais'] . ", id_moneda_local: " . ($pais['id_moneda_local'] ?? 'NULL'));
            
            if ($pais && $pais['id_moneda_local']) {
                error_log("DEBUG - Moneda detectada: " . $pais['id_moneda_local']);
                return (int)$pais['id_moneda_local'];
            }
            
            error_log("DEBUG - País sin id_moneda_local configurado");
            return null;
        } catch (Exception $e) {
            error_log("Error obteniendo moneda del proveedor: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Registrar auditoría del request API: guarda el request original del cliente
     * y el status del response para trazabilidad fiel.
     *
     * - datos_anteriores = request original del cliente (antes de auto-asignaciones)
     * - datos_nuevos = response status (success, message, error, fields)
     *
     * @param array $requestOriginal Request JSON tal como lo envió el cliente
     * @param array $response Respuesta generada por la API (success, message, etc.)
     * @param int|null $pedidoId ID del pedido creado (null si falló)
     */
    private function registrarAuditoriaAPI(array $requestOriginal, array $response, ?int $pedidoId = null): void
    {
        try {
            require_once __DIR__ . '/../../modelo/auditoria.php';

            $datosResponse = [
                'api_status'  => !empty($response['success']) ? 'OK' : 'ERROR',
                'message'     => $response['message'] ?? $response['error'] ?? null,
            ];
            if (!empty($response['fields'])) {
                $datosResponse['validation_errors'] = $response['fields'];
            }

            AuditoriaModel::registrar(
                'api_requests',
                $pedidoId ?? 0,
                !empty($response['success']) ? 'crear' : 'rechazar',
                AuditoriaModel::getIdUsuarioActual(),
                $requestOriginal,   // datos_anteriores = lo que envió el cliente
                $datosResponse      // datos_nuevos = status del response
            );
        } catch (Exception $e) {
            error_log("Error auditoria API request: " . $e->getMessage());
        }
    }

    /**
     * Normaliza alias de entrada en edición parcial de pedidos antes de validar permisos y campos.
     *
     * @param array $rawInput
     * @return array
     */
    public function normalizarAliasesEdicion(array $rawInput): array
    {
        $data = $rawInput;

        // Alias nombre + apellido -> destinatario (solo si no se envió destinatario explícito)
        if (array_key_exists('nombre', $data) || array_key_exists('apellido', $data)) {
            $destActual = trim((string)($data['destinatario'] ?? ''));
            if ($destActual === '') {
                $nom = trim((string)($data['nombre'] ?? ''));
                $ape = trim((string)($data['apellido'] ?? ''));
                $data['destinatario'] = trim($nom . ' ' . $ape);
            }
            unset($data['nombre'], $data['apellido']);
        }

        if (array_key_exists('email', $data)) {
            if (!array_key_exists('correo', $data)) {
                $data['correo'] = $data['email'];
            }
            unset($data['email']);
        }

        if (array_key_exists('entre_calles', $data)) {
            if (!array_key_exists('betweenStreets', $data)) {
                $data['betweenStreets'] = $data['entre_calles'];
            }
            unset($data['entre_calles']);
        }

        if (array_key_exists('municipalityName', $data)) {
            if (!array_key_exists('municipalitiesName', $data)) {
                $data['municipalitiesName'] = $data['municipalityName'];
            }
            unset($data['municipalityName']);
        }

        if (array_key_exists('location', $data)) {
            if (!array_key_exists('Location', $data)) {
                $data['Location'] = $data['location'];
            }
            unset($data['location']);
        }

        if (array_key_exists('coordenadas', $data)) {
            $rawCoord = $data['coordenadas'];
            unset($data['coordenadas']);
            if ($rawCoord !== null && (!is_scalar($rawCoord) || trim((string)$rawCoord) !== '')) {
                $coords = $this->parsearCoordenadasString($rawCoord);
                if ($coords !== null) {
                    if (!array_key_exists('latitud', $data)) {
                        $data['latitud'] = $coords[0];
                    }
                    if (!array_key_exists('longitud', $data)) {
                        $data['longitud'] = $coords[1];
                    }
                } else {
                    $data['latitud'] = $rawCoord;
                    $data['longitud'] = '__INVALID_COORD__';
                }
            }
        }

        return $data;
    }

    /**
     * Normaliza y valida los campos de una actualización parcial de pedido.
     *
     * @param array $rawInput
     * @param array $pedidoActual
     * @param bool  $isAdmin
     * @return array ['success' => bool, 'data' => array, 'fields' => array]
     */
    public function normalizarYValidarEdicion(array $rawInput, array $pedidoActual, bool $isAdmin = false): array
    {
        $data = $this->normalizarAliasesEdicion($rawInput);
        $errores = [];

        foreach (['betweenStreets', 'Location', 'departmentName', 'municipalitiesName', 'postalCode', 'codigo_postal', 'code_city', 'observaciones_combo'] as $optTextField) {
            if (array_key_exists($optTextField, $data) && is_string($data[$optTextField])) {
                $t = trim($data[$optTextField]);
                $data[$optTextField] = ($t === '') ? null : $t;
            }
        }

        if (array_key_exists('destinatario', $data)) {
            $dest = trim((string)($data['destinatario'] ?? ''));
            $len = mb_strlen($dest, 'UTF-8');
            if ($len < 2 || $len > 255) {
                $errores['destinatario'] = 'El destinatario debe tener entre 2 y 255 caracteres.';
            } else {
                $data['destinatario'] = $dest;
            }
        }

        if (array_key_exists('telefono', $data)) {
            $tel = trim((string)($data['telefono'] ?? ''));
            $len = strlen($tel);
            if ($len < 7 || $len > 20) {
                $errores['telefono'] = 'El teléfono debe tener entre 7 y 20 caracteres.';
            } else {
                $data['telefono'] = $tel;
            }
        }

        if (array_key_exists('correo', $data)) {
            $correo = $data['correo'] !== null ? trim((string)$data['correo']) : '';
            if ($correo !== '') {
                if (!filter_var($correo, FILTER_VALIDATE_EMAIL) || strlen($correo) > 150) {
                    $errores['correo'] = 'El correo electrónico no es válido o excede 150 caracteres.';
                } else {
                    $data['correo'] = $correo;
                }
            } else {
                $data['correo'] = null;
            }
        }

        if (array_key_exists('direccion', $data)) {
            $dir = trim((string)($data['direccion'] ?? ''));
            if (mb_strlen($dir, 'UTF-8') < 3) {
                $errores['direccion'] = 'La dirección debe tener al menos 3 caracteres.';
            } else {
                $data['direccion'] = $dir;
            }
        }

        if (array_key_exists('zona', $data)) {
            $zona = $data['zona'] !== null ? trim((string)$data['zona']) : '';
            if ($zona !== '' && mb_strlen($zona, 'UTF-8') > 100) {
                $errores['zona'] = 'La zona no debe exceder 100 caracteres.';
            } else {
                $data['zona'] = $zona !== '' ? $zona : null;
            }
        }

        if (array_key_exists('fecha_entrega', $data)) {
            $fe = $data['fecha_entrega'] !== null ? trim((string)$data['fecha_entrega']) : '';
            if ($fe !== '') {
                $feNorm = $this->normalizarFechaEntrega($fe);
                $fe = is_string($feNorm) ? $feNorm : $fe;
                $d = DateTime::createFromFormat('Y-m-d', $fe);
                if (!$d || $d->format('Y-m-d') !== $fe) {
                    $errores['fecha_entrega'] = 'La fecha_entrega debe estar en formato YYYY-MM-DD.';
                } else {
                    $data['fecha_entrega'] = $fe;
                }
            } else {
                $data['fecha_entrega'] = null;
            }
        }

        if (array_key_exists('peso', $data)) {
            if ($data['peso'] !== null && $data['peso'] !== '') {
                if (!is_numeric($data['peso']) || (float)$data['peso'] < 0) {
                    $errores['peso'] = 'El peso debe ser un número mayor o igual a 0.';
                } else {
                    $data['peso'] = (float)$data['peso'];
                }
            } else {
                $data['peso'] = null;
            }
        }

        if (array_key_exists('unidad_peso', $data)) {
            $up = $data['unidad_peso'] !== null ? trim((string)$data['unidad_peso']) : '';
            if ($up !== '' && mb_strlen($up, 'UTF-8') > 10) {
                $errores['unidad_peso'] = 'La unidad_peso no debe exceder 10 caracteres.';
            } else {
                $data['unidad_peso'] = $up !== '' ? $up : null;
            }
        }

        if (array_key_exists('bultos', $data)) {
            if ($data['bultos'] !== null && $data['bultos'] !== '') {
                if (!is_numeric($data['bultos']) || (int)$data['bultos'] < 1 || (float)$data['bultos'] != (int)$data['bultos']) {
                    $errores['bultos'] = 'El campo bultos debe ser un entero mayor o igual a 1.';
                } else {
                    $data['bultos'] = (int)$data['bultos'];
                }
            } else {
                $data['bultos'] = null;
            }
        }

        if (array_key_exists('latitud', $data) || array_key_exists('longitud', $data)) {
            $lat = $data['latitud'] ?? null;
            $lng = $data['longitud'] ?? null;
            if ($lng === '__INVALID_COORD__') {
                $errores['coordenadas'] = 'Formato de coordenadas inválido. Use "latitud,longitud" numéricos, ej: "12.1328,-86.2504".';
            } elseif (($lat !== null && $lat !== '') || ($lng !== null && $lng !== '')) {
                if (!is_numeric($lat) || !is_numeric($lng)) {
                    $errores['latitud'] = 'Tanto latitud como longitud deben ser numéricas.';
                } elseif ((float)$lat < -90 || (float)$lat > 90) {
                    $errores['latitud'] = 'La latitud debe estar entre -90 y 90.';
                } elseif ((float)$lng < -180 || (float)$lng > 180) {
                    $errores['longitud'] = 'La longitud debe estar entre -180 y 180.';
                } else {
                    $data['latitud'] = (float)$lat;
                    $data['longitud'] = (float)$lng;
                }
            } else {
                unset($data['latitud'], $data['longitud']);
            }
        }

        // Validación geográfica opcional
        $idPaisEff = array_key_exists('id_pais', $data)
            ? ($data['id_pais'] !== '' && $data['id_pais'] !== null ? (int)$data['id_pais'] : null)
            : (!empty($pedidoActual['id_pais']) ? (int)$pedidoActual['id_pais'] : null);

        if (array_key_exists('id_pais', $data) && $data['id_pais'] !== '' && $data['id_pais'] !== null) {
            if (!is_numeric($data['id_pais']) || (int)$data['id_pais'] <= 0) {
                $errores['id_pais'] = 'El id_pais debe ser un entero positivo.';
            } elseif (!PaisModel::obtenerPorId((int)$data['id_pais'])) {
                $errores['id_pais'] = "El país con id_pais={$data['id_pais']} no existe.";
            } else {
                $data['id_pais'] = (int)$data['id_pais'];
            }
        }

        if (array_key_exists('id_departamento', $data) && $data['id_departamento'] !== '' && $data['id_departamento'] !== null) {
            if (!is_numeric($data['id_departamento']) || (int)$data['id_departamento'] <= 0) {
                $errores['id_departamento'] = 'El id_departamento debe ser un entero positivo.';
            } else {
                $depto = DepartamentoModel::obtenerPorId((int)$data['id_departamento']);
                if (!$depto) {
                    $errores['id_departamento'] = "El departamento con id_departamento={$data['id_departamento']} no existe.";
                } elseif ($idPaisEff && (int)$depto['id_pais'] !== $idPaisEff) {
                    $errores['id_departamento'] = "El departamento id={$data['id_departamento']} no pertenece al país id={$idPaisEff}.";
                } else {
                    $data['id_departamento'] = (int)$data['id_departamento'];
                }
            }
        }

        $idDeptoEff = array_key_exists('id_departamento', $data)
            ? ($data['id_departamento'] !== '' && $data['id_departamento'] !== null ? (int)$data['id_departamento'] : null)
            : (!empty($pedidoActual['id_departamento']) ? (int)$pedidoActual['id_departamento'] : null);

        if (array_key_exists('id_municipio', $data) && $data['id_municipio'] !== '' && $data['id_municipio'] !== null) {
            if (!is_numeric($data['id_municipio']) || (int)$data['id_municipio'] <= 0) {
                $errores['id_municipio'] = 'El id_municipio debe ser un entero positivo.';
            } else {
                $muni = MunicipioModel::obtenerPorId((int)$data['id_municipio']);
                if (!$muni) {
                    $errores['id_municipio'] = "El municipio con id_municipio={$data['id_municipio']} no existe.";
                } elseif ($idDeptoEff && (int)$muni['id_departamento'] !== $idDeptoEff) {
                    $errores['id_municipio'] = "El municipio id={$data['id_municipio']} no pertenece al departamento id={$idDeptoEff}.";
                } else {
                    $data['id_municipio'] = (int)$data['id_municipio'];
                }
            }
        }

        $idMuniEff = array_key_exists('id_municipio', $data)
            ? ($data['id_municipio'] !== '' && $data['id_municipio'] !== null ? (int)$data['id_municipio'] : null)
            : (!empty($pedidoActual['id_municipio']) ? (int)$pedidoActual['id_municipio'] : null);

        if (array_key_exists('id_barrio', $data) && $data['id_barrio'] !== '' && $data['id_barrio'] !== null) {
            if (!is_numeric($data['id_barrio']) || (int)$data['id_barrio'] <= 0) {
                $errores['id_barrio'] = 'El id_barrio debe ser un entero positivo.';
            } else {
                $barrio = BarrioModel::obtenerPorId((int)$data['id_barrio']);
                if (!$barrio) {
                    $errores['id_barrio'] = "El barrio con id_barrio={$data['id_barrio']} no existe.";
                } elseif ($idMuniEff && !empty($barrio['id_municipio']) && (int)$barrio['id_municipio'] !== $idMuniEff) {
                    $errores['id_barrio'] = "El barrio id={$data['id_barrio']} no pertenece al municipio id={$idMuniEff}.";
                } else {
                    $data['id_barrio'] = (int)$data['id_barrio'];
                }
            }
        }

        if (array_key_exists('codigo_postal', $data) && $data['codigo_postal'] !== null && $data['codigo_postal'] !== '') {
            require_once __DIR__ . '/../../services/AddressService.php';
            $data['codigo_postal'] = AddressService::normalizarCP((string)$data['codigo_postal'], $idPaisEff);
        }

        if (array_key_exists('recoleccion', $data) && $data['recoleccion'] !== null) {
            if (!is_array($data['recoleccion']) || empty($data['recoleccion'])) {
                $errores['recoleccion'] = "El campo 'recoleccion' debe ser un objeto no vacío o null.";
            } else {
                require_once __DIR__ . '/../../services/PedidoRecoleccionService.php';
                $dbRec = (new Conexion())->conectar();
                $existente = PedidoRecoleccionService::obtenerPorPedidoId((int)$pedidoActual['id'], $dbRec);
                $valRec = PedidoRecoleccionService::validarYNormalizar($data['recoleccion'], $dbRec, true, $existente);
                if (empty($valRec['success'])) {
                    foreach (($valRec['errors'] ?? []) as $k => $msg) {
                        $errores[$k] = $msg;
                    }
                }
            }
        }

        if (!empty($errores)) {
            return ['success' => false, 'fields' => $errores];
        }

        return ['success' => true, 'data' => $data];
    }

    /**
     * Validar permisos de edición de pedido
     * 
     * @param int $pedidoId ID del pedido a editar
     * @param int $userId ID del usuario que intenta editar
     * @param mixed $userRole Rol del usuario (1 o 'Admin'/'Administrador' para admin)
     * @param array $camposAEditar Lista de campos que se intentan editar
     * @return array ['permitido' => bool, 'code' => int, 'mensaje' => string (si no permitido)]
     */
    public function validarPermisosEdicion(int $pedidoId, int $userId, $userRole, array $camposAEditar): array
    {
        require_once __DIR__ . '/../../utils/permissions.php';

        // Admin puede editar todo siempre
        $isAdmin = (is_numeric($userRole) && (int)$userRole === 1) ||
                   (is_string($userRole) && (strcasecmp(trim($userRole), 'Admin') === 0 || strcasecmp(trim($userRole), 'Administrador') === 0)) ||
                   ($userId > 0 && $userId === (int)getCurrentUserId() && isSuperAdmin());

        if ($isAdmin) {
            return ['permitido' => true];
        }

        // Permiso escalable por usuario controlado desde Admin (0 = bloqueado por defecto)
        if (!canClientEditOrders($userId)) {
            return [
                'permitido' => false,
                'code'      => 403,
                'mensaje'   => 'Tu cuenta no tiene habilitada la edición de pedidos. Contacta al administrador.'
            ];
        }

        // Obtener datos del pedido
        $pedido = PedidosModel::obtenerPedidoPorId($pedidoId);

        if (!$pedido) {
            return [
                'permitido' => false,
                'code'      => 404,
                'mensaje'   => 'Pedido no encontrado.'
            ];
        }

        // Verificar que sea el cliente o proveedor propietario del pedido
        $isOwner = ((int)($pedido['id_cliente'] ?? 0) === $userId) || ((int)($pedido['id_proveedor'] ?? 0) === $userId);
        if (!$isOwner) {
            return [
                'permitido' => false,
                'code'      => 403,
                'mensaje'   => 'Solo puedes editar tus propios pedidos.'
            ];
        }

        // Verificar bloqueo manual
        if (!empty($pedido['bloqueado_edicion']) && (int)$pedido['bloqueado_edicion'] === 1) {
            return [
                'permitido' => false,
                'code'      => 403,
                'mensaje'   => 'Este pedido está bloqueado para edición. Contacta al administrador.'
            ];
        }

        // Verificar que no esté en estado terminal (Entregado, Devuelto, Liquidado, Devuelto a bodega, Cancelado)
        if (in_array((int)($pedido['id_estado'] ?? 0), self::ESTADOS_TERMINALES_CLIENTE_EDICION, true)) {
            return [
                'permitido' => false,
                'code'      => 403,
                'mensaje'   => 'No puedes editar un pedido en estado terminal (Entregado, Liquidado, Devuelto o Cancelado).'
            ];
        }

        // Lista blanca estricta de campos permitidos para clientes
        if (!empty($camposAEditar)) {
            $camposInvalidos = array_diff($camposAEditar, self::CAMPOS_EDITABLES_CLIENTE);
            if (!empty($camposInvalidos)) {
                return [
                    'permitido' => false,
                    'code'      => 403,
                    'mensaje'   => 'No tienes permiso para editar estos campos: ' . implode(', ', $camposInvalidos)
                ];
            }
        }

        return ['permitido' => true];
    }
}
