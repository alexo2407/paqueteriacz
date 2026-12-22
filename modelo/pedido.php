<?php
include_once "conexion.php";
include_once __DIR__ . '/producto.php';
include_once __DIR__ . '/moneda.php';
include_once __DIR__ . '/usuario.php';
include_once __DIR__ . '/pais.php';
include_once __DIR__ . '/departamento.php';
include_once __DIR__ . '/auditoria.php';
include_once __DIR__ . '/../services/AddressService.php';
include_once __DIR__ . '/codigos_postales.php';
require_once __DIR__ . '/../utils/permissions.php';

class PedidosModel
{
    private static $columnsCache = [];
    private static $paisesCache = null;
    private static $departamentosCache = [];

    /**
     * Comprueba si una tabla contiene una columna dada en la base de datos actual.
     * Cachea las columnas de la tabla en memoria para evitar consultas repetitivas a information_schema.
     *
     * @param PDO $db
     * @param string $table
     * @param string $column
     * @return bool
     */
    private static function tableHasColumn($db, $table, $column)
    {
        if (!isset(self::$columnsCache[$table])) {
            try {
                $stmt = $db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table");
                $stmt->execute([':table' => $table]);
                self::$columnsCache[$table] = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
            } catch (Exception $e) {
                return true;
            }
        }
        return in_array($column, self::$columnsCache[$table], true);
    }

    /**
     * Resolver un valor de país (id o nombre/codigo) a su id numérico con caché en memoria.
     * Devuelve null si no se puede resolver.
     * @param mixed $value
     * @return int|null
     */
    private static function resolvePaisId($value)
    {
        if ($value === null || $value === '') return null;
        if (is_numeric($value)) return (int)$value;
        if (self::$paisesCache === null) {
            self::$paisesCache = PaisModel::listar();
        }
        $needle = mb_strtolower(trim((string)$value), 'UTF-8');
        foreach (self::$paisesCache as $p) {
            if (mb_strtolower(trim($p['nombre']), 'UTF-8') === $needle) return (int)$p['id'];
            if (isset($p['codigo_iso']) && mb_strtolower(trim($p['codigo_iso']), 'UTF-8') === $needle) return (int)$p['id'];
        }
        return null;
    }

    /**
     * Resolver departamento a id con caché en memoria. Si se proporciona $paisHint puede filtrar la búsqueda.
     * @param mixed $value
     * @param mixed $paisHint (id or name)
     * @return int|null
     */
    private static function resolveDepartamentoId($value, $paisHint = null)
    {
        if ($value === null || $value === '') return null;
        if (is_numeric($value)) return (int)$value;
        // intentar resolver id_pais desde hint
        $paisId = null;
        if ($paisHint !== null) {
            if (is_numeric($paisHint)) $paisId = (int)$paisHint;
            else $paisId = self::resolvePaisId($paisHint);
        }
        $cacheKey = $paisId !== null ? (string)$paisId : 'all';
        if (!isset(self::$departamentosCache[$cacheKey])) {
            self::$departamentosCache[$cacheKey] = DepartamentoModel::listarPorPais($paisId);
        }
        $needle = mb_strtolower(trim((string)$value));
        foreach (self::$departamentosCache[$cacheKey] as $d) {
            if (mb_strtolower($d['nombre']) === $needle) return (int)$d['id'];
        }
        // si no encontró y no filtramos por país, intentar buscar en todos
        if ($paisId !== null) {
            if (!isset(self::$departamentosCache['all'])) {
                self::$departamentosCache['all'] = DepartamentoModel::listarPorPais(null);
            }
            foreach (self::$departamentosCache['all'] as $d) {
                if (mb_strtolower($d['nombre']) === $needle) return (int)$d['id'];
            }
        }
        return null;
    }

    /**
     * Obtener todos los números de orden existentes (para validación de duplicados)
     * @return array Lista de números de orden
     */
    public static function obtenerNumerosOrdenExistentes()
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->query('SELECT numero_orden FROM pedidos');
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Exception $e) {
            error_log('Error al obtener números de orden: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Inserta múltiples pedidos reutilizando una sola conexión y statement preparado.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param bool $autoCreateProducts Si crear productos automáticamente si no existen
     * @param array $defaultValues Valores por defecto (estado, proveedor, moneda, vendedor)
     * @return array{inserted:int,errors:array<int,string>,productos_creados:array<string>}
     */
    public static function insertarPedidosLote(array $rows, $autoCreateProducts = true, $defaultValues = [])
    {
        $resultado = [
            'inserted'         => 0,
            'errors'           => [],
            'productos_creados' => [],
            'pedidos_creados'  => [], // [{id, numero_orden, id_proveedor, id_cliente}]
        ];

        if (empty($rows)) {
            return $resultado;
        }

        try {
            $db = (new Conexion())->conectar();

            // Construir INSERT dinámico según columnas disponibles (compatibilidad con esquemas)
            $columns = ['fecha_ingreso', 'numero_orden', 'destinatario', 'telefono'];
            // Lista de columnas candidatas que algunas bases pueden no tener
            // Note: DB schema uses foreign keys id_pais and id_departamento now
            $candidates = ['precio_local', 'precio_usd', 'precio_total_local', 'precio_total_usd', 'tasa_conversion_usd', 'es_combo', 'id_pais', 'id_departamento', 'id_municipio', 'id_barrio', 'municipio', 'barrio', 'direccion', 'municipalitiesName', 'postalCode', 'departmentName', 'Location', 'betweenStreets', 'codigo_postal', 'zona', 'comentario', 'coordenadas', 'id_estado', 'id_moneda', 'id_vendedor', 'id_proveedor', 'id_cliente', 'fecha_entrega', 'courier_service', 'code_city'];
            foreach ($candidates as $c) {
                if (self::tableHasColumn($db, 'pedidos', $c)) {
                    $columns[] = $c;
                }
            }

            $placeholders = [];
            foreach ($columns as $col) {
                if ($col === 'fecha_ingreso') {
                    $placeholders[] = 'NOW()';
                    continue;
                }
                if ($col === 'coordenadas') {
                    $placeholders[] = 'ST_GeomFromText(:coordenadas)';
                    continue;
                }
                $placeholders[] = ':' . $col;
            }

            $sql = 'INSERT INTO pedidos (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $stmt = $db->prepare($sql);
            $detalleStmt = $db->prepare('
                INSERT INTO pedidos_productos (id_pedido, id_producto, cantidad, cantidad_devuelta)
                VALUES (:id_pedido, :id_producto, :cantidad, 0)
                ON DUPLICATE KEY UPDATE cantidad = cantidad + VALUES(cantidad)
            ');

            // Procesar fila por fila: cada pedido se inserta en su propia transacción
            // para minimizar el impacto de errores en filas individuales.
            foreach ($rows as $idx => $row) {
                try {
                    $db->beginTransaction();

                    // Normalizar campos básicos
                    $numeroOrden = $row['numero_orden'] ?? null;
                    $destinatario = $row['destinatario'] ?? null;
                    $telefono = $row['telefono'] ?? null;
                    $direccion = $row['direccion'] ?? null;
                    $comentario = $row['comentario'] ?? null;
                    $pais = $row['pais'] ?? null;
                    $departamento = $row['departamento'] ?? null;
                    $municipio = $row['municipio'] ?? null;
                    $barrio = $row['barrio'] ?? null;
                    $zona = $row['zona'] ?? null;

                    // Enriquecimiento geográfico exclusivo para clientes/proveedores con regla activa MailAmericas SV
                    $rowClienteId = isset($row['id_cliente']) && $row['id_cliente'] !== ''
                        ? (int)$row['id_cliente']
                        : (int)($defaultValues['id_cliente'] ?? 0);
                    $rowProveedorId = isset($row['id_proveedor']) && $row['id_proveedor'] !== ''
                        ? (int)$row['id_proveedor']
                        : (int)($defaultValues['proveedor'] ?? 0);

                    if ($rowClienteId > 0 || $rowProveedorId > 0) {
                        require_once __DIR__ . '/../services/MailAmericasSVCatalogService.php';
                        if (MailAmericasSVCatalogService::tieneReglaActiva($rowClienteId, $rowProveedorId, $db)) {
                            $cpActualRow = trim((string)($row['codigo_postal'] ?? $row['postalCode'] ?? ''));
                            $depRowTxt   = trim((string)($row['departmentName'] ?? $departamento ?? ''));
                            $munRowTxt   = trim((string)($row['municipalitiesName'] ?? $municipio ?? ''));

                            if ($cpActualRow === '' && ($munRowTxt !== '' || $depRowTxt !== '')) {
                                $geoRow = MailAmericasSVCatalogService::resolverDesdeCampos($depRowTxt, $munRowTxt, '');
                            } elseif ($cpActualRow !== '' || $munRowTxt !== '') {
                                $geoRow = MailAmericasSVCatalogService::resolverDesdeCampos($depRowTxt, $munRowTxt, $cpActualRow);
                            } else {
                                $geoRow = ['found' => false];
                            }

                            if (!empty($geoRow['found'])) {
                                if ($cpActualRow === '') {
                                    $row['codigo_postal'] = $geoRow['codigo_postal'];
                                    $row['postalCode']    = $geoRow['codigo_postal'];
                                } else {
                                    $cpNormSv = MailAmericasSVCatalogService::normalizarCodigoPostal($cpActualRow);
                                    $row['codigo_postal'] = $cpNormSv;
                                    $row['postalCode']    = $cpNormSv;
                                }
                                $departamento               = $geoRow['departamento'];
                                $municipio                  = $geoRow['ciudad'];
                                $row['departamento']        = $geoRow['departamento'];
                                $row['departmentName']      = $geoRow['departamento'];
                                $row['municipio']           = $geoRow['ciudad'];
                                $row['municipalitiesName']  = $geoRow['ciudad'];
                                if (empty($pais)) {
                                    $pais = 'El Salvador';
                                }
                            }
                        }
                    }

                    // Coordenadas: aceptar lat/long o campo 'coordenadas' (lat,long)
                    $lat = $row['latitud'] ?? null;
                    $lng = $row['longitud'] ?? null;
                    if (($lat === null || $lng === null) && !empty($row['coordenadas'])) {
                        $parts = array_map('trim', explode(',', $row['coordenadas']));
                        if (count($parts) === 2) {
                            $lat = $parts[0];
                            $lng = $parts[1];
                        }
                    }

                    // Si no se proporcionan, usar 0.0 (por defecto ahora son opcionales)
                    if ($lat === null || $lat === '' || !is_numeric($lat)) $lat = 0.0;
                    if ($lng === null || $lng === '' || !is_numeric($lng)) $lng = 0.0;

                    $precio_local = $row['precio'] ?? $row['precio_local'] ?? null;
                    if ($precio_local === '') $precio_local = null;

                    $precio_usd = $row['precio_usd'] ?? null;
                    if ($precio_usd === '') $precio_usd = null;

                    // Ejecutar inserción del pedido: preparar array de parámetros acorde a las columnas construidas
                    $params = [];
                    foreach ($columns as $col) {
                        switch ($col) {
                            case 'coordenadas':
                                $params[':coordenadas'] = 'POINT(' . (float)$lng . ' ' . (float)$lat . ')';
                                break;
                            case 'numero_orden':
                                $params[':numero_orden'] = $numeroOrden;
                                break;
                            case 'destinatario':
                                $params[':destinatario'] = $destinatario;
                                break;
                            case 'telefono':
                                $params[':telefono'] = $telefono;
                                break;
                            case 'precio_local':
                                $params[':precio_local'] = $precio_local;
                                break;
                            case 'precio_usd':
                                $params[':precio_usd'] = $precio_usd;
                                break;
                            case 'precio_total_local':
                                $val = $row['precio_total_local'] ?? null;
                                $params[':precio_total_local'] = ($val === '') ? null : $val;
                                break;
                            case 'precio_total_usd':
                                $val = $row['precio_total_usd'] ?? null;
                                $params[':precio_total_usd'] = ($val === '') ? null : $val;
                                break;
                            case 'tasa_conversion_usd':
                                $val = $row['tasa_conversion_usd'] ?? null;
                                $params[':tasa_conversion_usd'] = ($val === '') ? null : $val;
                                break;
                            case 'id_pais':
                                // accept numeric id or try to resolve by name/code
                                $params[':id_pais'] = self::resolvePaisId($pais);
                                break;
                            case 'id_departamento':
                                $params[':id_departamento'] = self::resolveDepartamentoId($departamento, $pais);
                                break;
                            case 'municipio':
                                $params[':municipio'] = $municipio;
                                break;
                            case 'barrio':
                                $params[':barrio'] = $barrio;
                                break;
                            case 'direccion':
                                $params[':direccion'] = $direccion;
                                break;
                            case 'zona':
                                $params[':zona'] = $zona;
                                break;
                            case 'codigo_postal':
                                $cpRow = isset($row['codigo_postal']) && trim((string)$row['codigo_postal']) !== ''
                                    ? trim((string)$row['codigo_postal'])
                                    : (isset($row['postalCode']) && trim((string)$row['postalCode']) !== '' ? trim((string)$row['postalCode']) : null);
                                $params[':codigo_postal'] = $cpRow;
                                break;
                            case 'comentario':
                                $params[':comentario'] = $comentario;
                                break;
                            case 'id_estado':
                                $val = $row['id_estado'] ?? ($defaultValues['estado'] ?? 1);
                                $params[':id_estado'] = ($val === '') ? 1 : $val;
                                break;
                            case 'id_moneda':
                                $val = $row['id_moneda'] ?? ($defaultValues['moneda'] ?? null);
                                $params[':id_moneda'] = ($val === '') ? null : $val;
                                break;
                            case 'id_vendedor':
                                $val = $row['id_vendedor'] ?? ($defaultValues['vendedor'] ?? null);
                                $params[':id_vendedor'] = ($val === '') ? null : $val;
                                break;
                            case 'id_proveedor':
                                $val = $row['id_proveedor'] ?? ($defaultValues['proveedor'] ?? null);
                                $params[':id_proveedor'] = ($val === '' || $val === 0 || $val === '0') ? null : $val;
                                break;
                            case 'id_cliente':
                                $val = $row['id_cliente'] ?? ($defaultValues['id_cliente'] ?? null);
                                $params[':id_cliente'] = ($val === '') ? null : $val;
                                break;
                            case 'es_combo':
                                $val = $row['es_combo'] ?? 0;
                                $params[':es_combo'] = !empty($val) ? 1 : 0;
                                break;
                            case 'fecha_entrega':
                                $val = $row['fecha_entrega'] ?? null;
                                // Normalizar: string vacío → null, validar formato YYYY-MM-DD
                                if ($val === '' || $val === null) {
                                    $params[':fecha_entrega'] = null;
                                } else {
                                    // Intentar parsear la fecha para asegurar formato válido
                                    $fecha = date_create($val);
                                    $params[':fecha_entrega'] = $fecha ? date_format($fecha, 'Y-m-d') : null;
                                }
                                break;
                            case 'id_municipio':
                                $params[':id_municipio'] = $row['id_municipio'] ?? null;
                                break;
                            case 'id_barrio':
                                $params[':id_barrio'] = $row['id_barrio'] ?? null;
                                break;
                            case 'municipalitiesName':
                                $params[':municipalitiesName'] = !empty($row['municipalitiesName']) ? $row['municipalitiesName'] : (!empty($row['municipio']) ? $row['municipio'] : (!empty($municipio) ? $municipio : null));
                                break;
                            case 'postalCode':
                                $pcRow = isset($row['postalCode']) && trim((string)$row['postalCode']) !== ''
                                    ? trim((string)$row['postalCode'])
                                    : (isset($row['codigo_postal']) && trim((string)$row['codigo_postal']) !== '' ? trim((string)$row['codigo_postal']) : null);
                                $params[':postalCode'] = $pcRow;
                                break;
                            case 'departmentName':
                                $params[':departmentName'] = !empty($row['departmentName']) ? $row['departmentName'] : (!empty($row['departamento']) ? $row['departamento'] : (!empty($departamento) ? $departamento : null));
                                break;
                            case 'Location':
                                // Location = barrio/colonia para LogisPro.
                                // Si viene explícito en el row úsalo; si no, usar el campo 'barrio' del CSV.
                                $params[':Location'] = $row['Location'] ?? $barrio ?? null;
                                break;
                            case 'betweenStreets':
                                // Fallback: 'entre_calles' es el nombre en la plantilla XLSX
                                $params[':betweenStreets'] = $row['betweenStreets'] ?? $row['entre_calles'] ?? null;
                                break;
                            case 'courier_service':
                                $params[':courier_service'] = $row['courier_service'] ?? null;
                                break;
                            case 'code_city':
                                // Código de ciudad para HLExpress (city_dane_code).
                                // Fallback '' para evitar NOT NULL en producción.
                                $params[':code_city'] = $row['code_city'] ?? '';
                                break;
                        }
                    }

                    $stmt->execute($params);

                    $pedidoId = (int)$db->lastInsertId();

                    // ── Insertar productos del pedido ────────────────────────────────
                    // Si viene _productos[] (multi-producto del XLSX) → iterar todos.
                    // Si no, usar lógica estándar de un solo producto.
                    $productosAInsertar = [];

                    if (!empty($row['_productos']) && is_array($row['_productos'])) {
                        // Modo multi-producto: resolver cada nombre → id
                        foreach ($row['_productos'] as $prod) {
                            $pNombre   = trim($prod['nombre'] ?? '');
                            $pCantidad = (int)($prod['cantidad'] ?? 1);
                            if ($pNombre === '' || $pCantidad < 1) continue;

                            // Obtener id_cliente del pedido actual para aislar el catálogo
                            $pIdCliente = isset($params[':id_cliente']) && $params[':id_cliente'] !== ''
                                ? (int)$params[':id_cliente'] : null;

                            $p = ProductoModel::buscarPorNombre($pNombre, $pIdCliente);
                            if ($p && isset($p['id'])) {
                                $pId = (int)$p['id'];
                                if (isset($productosAInsertar[$pId])) {
                                    $productosAInsertar[$pId]['cantidad'] += $pCantidad;
                                } else {
                                    $productosAInsertar[$pId] = ['id' => $pId, 'cantidad' => $pCantidad];
                                }
                            } else {
                                // Producto no encontrado en el catálogo del cliente → rechazar fila completa.
                                // No se crea automáticamente para evitar mezcla de catálogos entre clientes.
                                throw new Exception(
                                    "Producto '" . $pNombre . "' no existe en el catálogo del cliente."
                                    . " Agréguelo primero desde el módulo de productos."
                                );
                            }
                        }
                    } else {
                        // Modo estándar: un solo producto
                        $productoId     = null;
                        $productoNombre = $row['producto_nombre'] ?? $row['producto'] ?? null;

                        // Obtener id_cliente del pedido actual para aislar el catálogo
                        $idClientePedido = isset($params[':id_cliente']) && $params[':id_cliente'] !== ''
                            ? (int)$params[':id_cliente'] : null;

                        if (isset($row['id_producto']) && is_numeric($row['id_producto']) && (int)$row['id_producto'] > 0) {
                            $productoId = (int)$row['id_producto'];
                        } elseif (isset($row['producto_id']) && is_numeric($row['producto_id']) && (int)$row['producto_id'] > 0) {
                            $productoId = (int)$row['producto_id'];
                        } elseif (!empty($productoNombre)) {
                            $p = ProductoModel::buscarPorNombre($productoNombre, $idClientePedido);
                            if ($p && isset($p['id'])) {
                                $productoId = (int)$p['id'];
                            } else {
                                // Producto no encontrado en el catálogo del cliente → rechazar fila.
                                // No se crea automáticamente para evitar mezcla entre clientes.
                                throw new Exception(
                                    "Producto '" . $productoNombre . "' no existe en el catálogo del cliente."
                                    . " Aggéguelo primero desde el módulo de productos."
                                );
                            }
                        }

                        $cantidad = isset($row['cantidad']) ? (int)$row['cantidad'] : 1;
                        if ($productoId !== null && $cantidad > 0) {
                            if (isset($productosAInsertar[$productoId])) {
                                $productosAInsertar[$productoId]['cantidad'] += $cantidad;
                            } else {
                                $productosAInsertar[$productoId] = ['id' => $productoId, 'cantidad' => $cantidad];
                            }
                        }
                    }

                    // Insertar en pedidos_productos
                    foreach ($productosAInsertar as $prod) {
                        $detalleStmt->execute([
                            ':id_pedido'  => $pedidoId,
                            ':id_producto' => $prod['id'],
                            ':cantidad'   => $prod['cantidad'],
                        ]);
                    }

                    // Guardar datos de recolección si se proporcionaron en la fila
                    require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
                    $datosRec = $row['_recoleccion'] ?? null;
                    if (!$datosRec) {
                        $inputRec = [
                            'id_pais'         => $row['id_pais_recoleccion'] ?? null,
                            'pais'            => $row['pais_recoleccion'] ?? null,
                            'id_departamento' => $row['id_departamento_recoleccion'] ?? null,
                            'departamento'    => $row['departamento_recoleccion'] ?? null,
                            'id_municipio'    => $row['id_municipio_recoleccion'] ?? null,
                            'municipio'       => $row['municipio_recoleccion'] ?? null,
                            'direccion'       => $row['direccion_recoleccion'] ?? null,
                            'contacto'        => $row['contacto_recoleccion'] ?? null,
                            'telefono'        => $row['telefono_recoleccion'] ?? null,
                            'referencia'      => $row['referencia_recoleccion'] ?? null,
                        ];
                        $hayRec = false;
                        foreach ($inputRec as $v) {
                            if ($v !== null && trim((string)$v) !== '') {
                                $hayRec = true;
                                break;
                            }
                        }
                        if ($hayRec) {
                            $resRec = PedidoRecoleccionService::validarYNormalizar($inputRec, $db);
                            if (!$resRec['success']) {
                                throw new Exception("Error en datos de recolección: " . implode('; ', $resRec['errors']));
                            }
                            $datosRec = $resRec['data'];
                        }
                    }
                    if (!empty($datosRec)) {
                        PedidoRecoleccionService::guardar($pedidoId, $datosRec, $db);
                    }

                    $db->commit();
                    $resultado['inserted']++;
                    $resultado['pedidos_creados'][] = [
                        'id'           => $pedidoId,
                        'numero_orden' => $numeroOrden,
                        'id_proveedor' => (int)($params[':id_proveedor'] ?? 0),
                        'id_cliente'   => (int)($params[':id_cliente']   ?? 0),
                    ];

                    // Registrar auditoría para esta fila importada
                    try {
                        $datosAuditoria = $row;
                        $datosAuditoria['id'] = $pedidoId;
                        // Agregar resumen de productos insertados a la auditoría
                        if (!empty($productosAInsertar)) {
                            $datosAuditoria['productos_insertados'] = $productosAInsertar;
                            // Compat: primer producto para sistemas que lo usen
                            $primerProd = reset($productosAInsertar);
                            $datosAuditoria['producto_id'] = $primerProd['id'] ?? null;
                            $datosAuditoria['cantidad']    = $primerProd['cantidad'] ?? 1;
                        }

                        AuditoriaModel::registrar(
                            'pedidos',
                            $pedidoId,
                            'crear',
                            AuditoriaModel::getIdUsuarioActual(),
                            null,
                            $datosAuditoria,
                            $db
                        );
                    } catch (Exception $e) {
                        error_log("Error auditoria insertarPedidosLote fila $idx: " . $e->getMessage());
                    }
                } catch (Exception $eRow) {
                    // Rollback de esta fila y registrar error
                    if ($db->inTransaction()) $db->rollBack();
                    $resultado['errors'][] = 'Fila ' . ($idx + 1) . ' error: ' . $eRow->getMessage();
                    // continuar con la siguiente fila
                }
            }

            // Las operaciones de stock ahora se manejan mediante triggers en la base
            // de datos. No intentamos modificar la tabla `stock` desde PHP para evitar
            // inconsistencias entre esquemas en distintos despliegues.

        } catch (Exception $e) {
            $resultado['errors'][] = 'Error general al insertar pedidos: ' . $e->getMessage();
        }

        return $resultado;
    }

    /* ZONA API */

    /* VERFICAR SI EXISTE UN NUMERO DE ORDEN ANTES DE INSERTARLA */
    /**
     * Comprobar existencia de un número de orden en la tabla `pedidos`.
     *
     * @param int|string $numeroOrden Número de orden a comprobar.
     * @return bool True si existe al menos un pedido con ese número, false en caso contrario.
     * @throws Exception En caso de error de consulta.
     */
    /**
     * Comprobar existencia de un número de orden para un cliente específico.
     *
     * @param int|string $numeroOrden Número de orden a comprobar.
     * @param int|null $idCliente ID del cliente.
     * @return bool True si existe, false en caso contrario.
     */
    public static function existeNumeroOrden($numeroOrden, $idCliente = null)
    {
        try {
            $db = (new Conexion())->conectar();
            $query = "SELECT COUNT(*) FROM pedidos WHERE numero_orden = :numero_orden";
            if ($idCliente !== null) {
                $query .= " AND id_cliente = :id_cliente";
            }
            $stmt = $db->prepare($query);
            $stmt->bindParam(":numero_orden", $numeroOrden, PDO::PARAM_INT);
            if ($idCliente !== null) {
                $stmt->bindParam(":id_cliente", $idCliente, PDO::PARAM_INT);
            }
            $stmt->execute();
            return $stmt->fetchColumn() > 0;
        } catch (Exception $e) {
            throw new Exception("Error al verificar el número de orden: " . $e->getMessage());
        }
    }


    /**
     * Crear un pedido simple (API legacy).
     *
     * Inserta una fila en `pedidos` y, opcionalmente, una fila en
     * `pedidos_productos` si se proporcionan `producto_id`/`cantidad`.
     * Este método construye el INSERT dinámicamente según columnas presentes
     * en la base de datos (compatibilidad entre despliegues).
     *
     * @param array $data Datos del pedido (numero_orden, destinatario, telefono, coordenadas, precio, producto, cantidad, etc.)
     * @return array Retorna ['numero_orden' => ..., 'pedido_id' => int]
     * @throws Exception Si falla la validación o la inserción.
     */
    public static function crearPedido($data)
    {
        try {
            $db = (new Conexion())->conectar();

            // Preparar los datos
            // Validar coordenadas (se espera "lat,long")
            $latitud = null;
            $longitud = null;
            if (!empty($data["coordenadas"]) && strpos($data["coordenadas"], ',') !== false) {
                $coordenadas = array_map('trim', explode(',', $data["coordenadas"]));
                if (count($coordenadas) === 2) {
                    $latitud = $coordenadas[0];
                    $longitud = $coordenadas[1];
                }
            }

            if ($latitud === null || $longitud === null) {
                throw new Exception('Coordenadas inválidas');
            }


            // var_dump($coordenadas);
            // Insertar el pedido en la base de datos (sin columnas producto/cantidad)
            // Construir INSERT dinámico según columnas disponibles para compatibilidad
            $columns = ['fecha_ingreso', 'numero_orden', 'destinatario', 'telefono'];
            // Use id_pais / id_departamento (FKs) in schema-aware inserts
            $candidates = ['precio_local', 'precio_usd', 'precio_total_local', 'precio_total_usd', 'tasa_conversion_usd', 'id_pais', 'id_departamento', 'id_municipio', 'id_barrio', 'municipio', 'barrio', 'direccion', 'municipalitiesName', 'postalCode', 'departmentName', 'Location', 'betweenStreets', 'codigo_postal', 'id_codigo_postal', 'zona', 'comentario', 'coordenadas', 'id_estado', 'id_proveedor', 'id_cliente', 'id_vendedor', 'fecha_entrega', 'courier_service', 'code_city'];
            foreach ($candidates as $c) {
                if (self::tableHasColumn($db, 'pedidos', $c)) {
                    $columns[] = $c;
                }
            }

            $placeholders = [];
            foreach ($columns as $col) {
                if ($col === 'fecha_ingreso') {
                    $placeholders[] = 'NOW()';
                    continue;
                }
                if ($col === 'coordenadas') {
                    $placeholders[] = 'ST_GeomFromText(:coordenadas)';
                    continue;
                }
                $placeholders[] = ':' . $col;
            }

            $sql = 'INSERT INTO pedidos (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $stmt = $db->prepare($sql);

            $precio_local = $data['precio'] ?? $data['precio_local'] ?? null;
            $precio_usd = $data['precio_usd'] ?? null;
            $precio_total_local = $data['precio_total_local'] ?? null;
            $precio_total_usd = $data['precio_total_usd'] ?? null;
            $tasa_conversion = $data['tasa_conversion_usd'] ?? null;

            // Preparar parámetros según columnas, inicializando todos con null
            $params = [];
            foreach ($columns as $col) {
                if ($col !== 'fecha_ingreso' && $col !== 'coordenadas') {
                    $params[':' . $col] = null;
                }
            }

            foreach ($columns as $col) {
                switch ($col) {
                    case 'coordenadas':
                        $params[':coordenadas'] = "POINT($longitud $latitud)";
                        break;
                    case 'numero_orden':
                        $params[':numero_orden'] = $data['numero_orden'];
                        break;
                    case 'destinatario':
                        $params[':destinatario'] = $data['destinatario'];
                        break;
                    case 'telefono':
                        $params[':telefono'] = $data['telefono'];
                        break;
                    case 'precio_local':
                        $params[':precio_local'] = $precio_local;
                        break;
                    case 'precio_usd':
                        $params[':precio_usd'] = $precio_usd;
                        break;
                    case 'precio_total_local':
                        $params[':precio_total_local'] = $precio_total_local;
                        break;
                    case 'precio_total_usd':
                        $params[':precio_total_usd'] = $precio_total_usd;
                        break;
                    case 'tasa_conversion_usd':
                        $params[':tasa_conversion_usd'] = $tasa_conversion;
                        break;
                    case 'id_pais':
                        // accept numeric id or try to resolve by name/code
                        $idPaisRes = self::resolvePaisId($data['pais'] ?? $data['id_pais'] ?? null);
                        if (!$idPaisRes) {
                            $idUserRef = !empty($data['id_cliente']) ? (int)$data['id_cliente'] : (!empty($data['id_proveedor']) ? (int)$data['id_proveedor'] : null);
                            if ($idUserRef) {
                                $stmtUser = $db->prepare('SELECT id_pais FROM usuarios WHERE id = :id LIMIT 1');
                                $stmtUser->execute([':id' => $idUserRef]);
                                $uPais = $stmtUser->fetchColumn();
                                if (!empty($uPais)) {
                                    $idPaisRes = (int)$uPais;
                                }
                            }
                        }
                        $params[':id_pais'] = $idPaisRes;
                        break;
                    case 'id_departamento':
                        // try to resolve departamento, optionally using provided pais hint
                        $idPaisHint = self::resolvePaisId($data['pais'] ?? $data['id_pais'] ?? null);
                        $params[':id_departamento'] = self::resolveDepartamentoId($data['departamento'] ?? $data['id_departamento'] ?? null, $idPaisHint);
                        break;
                    case 'id_municipio':
                        $params[':id_municipio'] = $data['id_municipio'] ?? null;
                        break;
                    case 'id_barrio':
                        $params[':id_barrio'] = $data['id_barrio'] ?? null;
                        break;
                    case 'id_proveedor':
                        $params[':id_proveedor'] = !empty($data['id_proveedor']) ? $data['id_proveedor'] : null;
                        break;
                    case 'id_cliente':
                        $idCliente = !empty($data['id_cliente']) ? $data['id_cliente'] : null;
                        $params[':id_cliente'] = $idCliente;
                        break;
                    case 'id_vendedor':
                        $params[':id_vendedor'] = !empty($data['id_vendedor']) ? $data['id_vendedor'] : null;
                        break;
                    case 'municipio':
                        $params[':municipio'] = $data['municipio'] ?? null;
                        break;
                    case 'barrio':
                        $params[':barrio'] = $data['barrio'] ?? null;
                        break;
                    case 'direccion':
                        $params[':direccion'] = $data['direccion'] ?? null;
                        break;
                    case 'zona':
                        $params[':zona'] = $data['zona'] ?? null;
                        break;
                    case 'codigo_postal':
                        $params[':codigo_postal'] = $data['codigo_postal'] ?? null;
                        break;
                    case 'id_codigo_postal':
                        // Lógica de homologación
                        $idPais = $params[':id_pais'] ?? self::resolvePaisId($data['pais'] ?? $data['id_pais'] ?? null);
                        $cp = $data['codigo_postal'] ?? $data['postalCode'] ?? null;
                        $idCP = $data['id_codigo_postal'] ?? null;
                        if (!$idCP && $idPais && $cp) {
                            $homologacion = AddressService::resolverHomologacion($idPais, $cp, [
                                'id_departamento' => $params[':id_departamento'] ?? self::resolveDepartamentoId($data['departamento'] ?? null, $idPais),
                                'id_municipio' => $data['id_municipio'] ?? null,
                                'id_barrio' => $data['id_barrio'] ?? null,
                                'nombre_localidad' => $data['municipio'] ?? $data['Location'] ?? null
                            ]);
                            $idCP = $homologacion['id'] ?? null;
                            if (empty($params[':id_departamento']) && !empty($homologacion['id_departamento'])) {
                                $params[':id_departamento'] = (int)$homologacion['id_departamento'];
                            }
                            if (empty($params[':id_municipio']) && !empty($homologacion['id_municipio'])) {
                                $params[':id_municipio'] = (int)$homologacion['id_municipio'];
                            }
                        }
                        $params[':id_codigo_postal'] = $idCP;
                        break;
                    case 'comentario':
                        $params[':comentario'] = $data['comentario'] ?? null;
                        break;
                    case 'id_estado':
                        $params[':id_estado'] = 1;
                        break;
                    case 'municipalitiesName':
                        $params[':municipalitiesName'] = !empty($data['municipalitiesName']) ? $data['municipalitiesName'] : (!empty($data['municipio']) ? $data['municipio'] : null);
                        break;
                    case 'postalCode':
                        $params[':postalCode'] = $data['postalCode'] ?? $data['codigo_postal'] ?? null;
                        break;
                    case 'departmentName':
                        $params[':departmentName'] = !empty($data['departmentName']) ? $data['departmentName'] : (!empty($data['departamento']) ? $data['departamento'] : null);
                        break;
                    case 'Location':
                        // Location = barrio/colonia para LogisPro.
                        // Si viene explícito úsalo; si no, usar el campo 'barrio'.
                        $params[':Location'] = $data['Location'] ?? $data['barrio'] ?? null;
                        break;
                    case 'betweenStreets':
                        $params[':betweenStreets'] = $data['betweenStreets'] ?? $data['entre_calles'] ?? null;
                        break;
                    case 'courier_service':
                        $params[':courier_service'] = $data['courier_service'] ?? null;
                        break;
                    case 'code_city':
                        // Código de ciudad para HLExpress (city_dane_code).
                        // Fallback '' para evitar NOT NULL en producción.
                        $params[':code_city'] = $data['code_city'] ?? '';
                        break;
                    case 'fecha_entrega':
                        $val = $data['fecha_entrega'] ?? null;
                        if ($val === '' || $val === null) {
                            $params[':fecha_entrega'] = null;
                        } else {
                            $fecha = date_create($val);
                            $params[':fecha_entrega'] = $fecha ? date_format($fecha, 'Y-m-d') : null;
                        }
                        break;
                }
            }

            // Ejecutar con los parámetros preparados
            $stmt->execute($params);

            $pedidoId = (int)$db->lastInsertId();

            // Insertar producto(s) en la tabla pivot cuando se provean.
            // Aceptamos dos formatos en $data: (1) 'producto_id' + 'cantidad'
            // o (2) 'producto' (nombre) + 'cantidad' — en este caso intentamos resolver el id
            // buscando SOLO en el catálogo del cliente del pedido para evitar mezcla entre clientes.
            $productoId  = null;
            $cantidad    = isset($data['cantidad']) ? (int)$data['cantidad'] : null;
            $idCliData   = isset($params[':id_cliente']) && $params[':id_cliente'] !== ''
                           ? (int)$params[':id_cliente']
                           : (!empty($data['id_cliente']) ? (int)$data['id_cliente'] : null);

            if (isset($data['producto_id'])) {
                $productoId = (int)$data['producto_id'];
            } elseif (!empty($data['producto'])) {
                // Buscar solo en el catálogo propio del cliente (pasa $idCliData)
                $p = ProductoModel::buscarPorNombre($data['producto'], $idCliData);
                $productoId = $p['id'] ?? null;
            }

            if ($productoId !== null && $cantidad !== null) {
                $stmtPrecio = $db->prepare('SELECT precio_usd FROM productos WHERE id = :id LIMIT 1');
                $stmtPrecio->execute([':id' => $productoId]);
                $pRow = $stmtPrecio->fetch(PDO::FETCH_ASSOC);
                $pUnitario = ($pRow && isset($pRow['precio_usd']) && is_numeric($pRow['precio_usd'])) ? (float)$pRow['precio_usd'] : 0.00;

                $detalle = $db->prepare('INSERT INTO pedidos_productos (id_pedido, id_producto, cantidad, precio_unitario_usd, descuento_porcentaje, cantidad_devuelta) VALUES (:id_pedido, :id_producto, :cantidad, :precio_unitario_usd, 0.00, 0)');
                $detalle->execute([
                    ':id_pedido'           => $pedidoId,
                    ':id_producto'         => $productoId,
                    ':cantidad'            => $cantidad,
                    ':precio_unitario_usd' => $pUnitario
                ]);
            }

            $resultado = [
                "numero_orden" => $data["numero_orden"],
                "pedido_id" => $pedidoId
            ];

            // Registrar auditoría de creación
            try {
                AuditoriaModel::registrar(
                    'pedidos',
                    $pedidoId,
                    'crear',
                    AuditoriaModel::getIdUsuarioActual(),
                    null,
                    $data
                );
            } catch (Exception $e) {
                // Silenciar errores de auditoría para no interrumpir el flujo principal
                error_log("Error auditoria crearPedido: " . $e->getMessage());
            }

            return $resultado;
        } catch (Exception $e) {
            throw new Exception("Error al insertar el pedido: " . $e->getMessage());
        }

        $stmt = null;
    }

    /**
     * Obtener un pedido por su número de orden.
     *
     * @param int|string $numeroOrden
     * @param int|null $idCliente ID de cliente o proveedor para restringir la búsqueda a su cuenta.
     * @return array|null Array asociativo con los campos seleccionados o null si no existe.
     * @throws Exception En caso de error en la consulta.
     */
    public function obtenerPedidoPorNumero($numeroOrden, $idCliente = null)
    {
        try {

            $db = (new Conexion())->conectar();
            // Consulta para obtener los datos del pedido y su estado (adaptada al esquema actual)
            $sql = "SELECT 
                        p.id,
                        p.fecha_ingreso,
                        p.created_at,
                        p.numero_orden,
                        p.numero_traking,
                        p.destinatario,
                        p.telefono,
                        p.precio_local,
                        p.precio_usd,
                        p.id_pais,
                        p.id_departamento,
                        p.id_municipio,
                        p.id_barrio,
                        p.codigo_postal,
                        p.code_city,
                        p.direccion,
                        p.comentario,
                        p.id_cliente,
                        p.id_proveedor,
                        p.municipalitiesName,
                        p.postalCode,
                        p.departmentName,
                        p.Location,
                        p.betweenStreets,
                        p.courier_service,
                        ST_Y(p.coordenadas) AS latitud,
                        ST_X(p.coordenadas) AS longitud,
                        ep.nombre_estado AS nombre_estado
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                    WHERE p.numero_orden = :numero_orden";

            if ($idCliente !== null) {
                $sql .= " AND (p.id_cliente = :id_cliente OR p.id_proveedor = :id_proveedor)";
            }

            $sql .= " ORDER BY p.id DESC LIMIT 1";

            // Preparar la consulta
            $stmt = $db->prepare($sql);

            // Asignar el parámetro
            $stmt->bindParam(':numero_orden', $numeroOrden, PDO::PARAM_STR);
            if ($idCliente !== null) {
                $stmt->bindParam(':id_cliente', $idCliente, PDO::PARAM_INT);
                $stmt->bindParam(':id_proveedor', $idCliente, PDO::PARAM_INT);
            }

            // Ejecutar la consulta
            $stmt->execute();

            // Verificar si se encontró un resultado
            if ($stmt->rowCount() > 0) {
                $pedido = $stmt->fetch(PDO::FETCH_ASSOC);
                require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
                $pedido['recoleccion'] = PedidoRecoleccionService::obtenerPorPedidoId((int)$pedido['id'], $db);
                return $pedido;
            } else {
                return null; // No se encontró el pedido
            }
        } catch (PDOException $e) {
            // Manejar errores de conexión o consulta
            throw new Exception("Error while fetching the order: " . $e->getMessage());
        }
    }

    /**
     * Obtener un pedido por su número de tracking o número de guía.
     *
     * @param string $tracking
     * @return array|null
     */
    public function obtenerPedidoPorTracking($tracking)
    {
        try {
            $db = (new Conexion())->conectar();
            $sql = "SELECT 
                        p.id,
                        p.fecha_ingreso,
                        p.created_at,
                        p.numero_orden,
                        p.numero_traking,
                        p.destinatario,
                        p.telefono,
                        p.precio_local,
                        p.precio_usd,
                        p.id_pais,
                        p.id_departamento,
                        p.id_municipio,
                        p.id_barrio,
                        p.codigo_postal,
                        p.code_city,
                        p.direccion,
                        p.comentario,
                        p.id_cliente,
                        p.id_proveedor,
                        p.municipalitiesName,
                        p.postalCode,
                        p.departmentName,
                        p.Location,
                        p.betweenStreets,
                        p.courier_service,
                        ST_Y(p.coordenadas) AS latitud,
                        ST_X(p.coordenadas) AS longitud,
                        ep.nombre_estado AS nombre_estado
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                    WHERE p.numero_traking = :tracking OR p.numero_orden = :tracking_ord
                    LIMIT 1";

            $stmt = $db->prepare($sql);
            $stmt->bindValue(':tracking', $tracking, PDO::PARAM_STR);
            $stmt->bindValue(':tracking_ord', $tracking, PDO::PARAM_STR);
            $stmt->execute();

            if ($stmt->rowCount() > 0) {
                return $stmt->fetch(PDO::FETCH_ASSOC);
            }
            return null;
        } catch (PDOException $e) {
            throw new Exception("Error while fetching the order by tracking: " . $e->getMessage());
        }
    }

    /*  ZONA DEL FRONT END */

    /*  OBTENER PEDIDOS LISTA DE PEDIDOS COMPLETA  */

    public static function obtenerPedidosExtendidos()
    {
        try {
            $db = (new Conexion())->conectar();

            // Consulta SQL para obtener los datos necesarios
            $query = "
                SELECT 
                    p.id AS ID_Pedido,
                    p.numero_orden AS Numero_Orden,
                    p.destinatario AS Cliente,
                    p.comentario AS Comentario,
                    ST_Y(p.coordenadas) AS latitud, 
                    ST_X(p.coordenadas) AS longitud,
                    ep.nombre_estado AS Estado,
                p.precio_usd AS PrecioUSD,
                p.precio_total_local,
                p.precio_total_usd,
                p.tasa_conversion_usd,
                m.codigo AS Moneda,
                    p.id_proveedor,
                    p.id_cliente,
                    p.courier_service
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                LEFT JOIN monedas m ON p.id_moneda = m.id
                ORDER BY p.fecha_ingreso DESC
            ";

            $stmt = $db->prepare($query);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            throw new Exception("Error al obtener los pedidos: " . $e->getMessage());
        }
    }

    /**
     * Listar pedidos para exportación CSV con todos los campos
     * 
     * @param array $filtros Filtros opcionales
     * @param int $limite Límite de resultados
     * @return array Pedidos con productos incluidos
     */
    public static function listarParaExportar($filtros = [], $limite = 1000)
    {
        try {
            $db = (new Conexion())->conectar();

            $where = [];
            $params = [];

            // Construir WHERE clause según filtros
            if (!empty($filtros['id_estado'])) {
                $where[] = 'p.id_estado = :id_estado';
                $params[':id_estado'] = (int)$filtros['id_estado'];
            }

            if (!empty($filtros['id_proveedor'])) {
                $where[] = 'p.id_proveedor = :id_proveedor';
                $params[':id_proveedor'] = (int)$filtros['id_proveedor'];
            }

            if (!empty($filtros['fecha_desde'])) {
                $where[] = 'p.fecha_ingreso >= :fecha_desde';
                $params[':fecha_desde'] = $filtros['fecha_desde'];
            }

            if (!empty($filtros['fecha_hasta'])) {
                $where[] = 'p.fecha_ingreso <= :fecha_hasta';
                $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                    p.id_estado, p.id_vendedor, p.id_proveedor, p.id_cliente,
                    p.precio_local, p.precio_total_local, p.precio_usd, p.precio_total_usd,
                    p.fecha_ingreso, p.fecha_entrega,
                    ST_Y(p.coordenadas) AS latitud, 
                    ST_X(p.coordenadas) AS longitud,
                    p.id_pais,
                    p.id_departamento,
                    p.municipio,
                    p.barrio,
                    p.codigo_postal,
                    p.zona,
                    p.comentario,
                    p.municipalitiesName,
                    p.postalCode,
                    p.departmentName,
                    p.Location,
                    p.betweenStreets,
                    p.courier_service
                FROM pedidos p
                {$whereClause}
                ORDER BY p.fecha_ingreso DESC
                LIMIT :limite
            ";

            $stmt = $db->prepare($query);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
            $stmt->execute();

            $pedidos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Para cada pedido, obtener sus productos
            $stmtProductos = $db->prepare('
                SELECT 
                    pp.id_producto,
                    pp.cantidad,
                    pp.cantidad_devuelta,
                    pr.nombre
                FROM pedidos_productos pp
                INNER JOIN productos pr ON pr.id = pp.id_producto
                WHERE pp.id_pedido = :id_pedido
            ');

            foreach ($pedidos as &$pedido) {
                $stmtProductos->execute([':id_pedido' => $pedido['id']]);
                $pedido['productos'] = $stmtProductos->fetchAll(PDO::FETCH_ASSOC);
            }

            return $pedidos;
        } catch (Exception $e) {
            throw new Exception("Error al listar pedidos para exportar: " . $e->getMessage());
        }
    }

    /*  OBTENER PEDIDOS POR ID  */

    /**
     * Obtener un pedido completo por su identificador.
     *
     * Incluye la lista de productos asociados en la clave 'productos'.
     * Retorna null si no existe.
     *
     * @param int $id_pedido
     * @return array|null
     * @throws Exception En caso de fallo en la consulta.
     */
    public static function obtenerPedidoPorId($id_pedido)
    {
        try {
            $db = (new Conexion())->conectar();
            // Consulta para obtener los datos del pedido incluyendo las coordenadas descompuestas
            $query = "
                SELECT 
                    p.*, 
                    ST_Y(p.coordenadas) AS latitud, 
                    ST_X(p.coordenadas) AS longitud,
                    ep.nombre_estado,
                    m.codigo AS moneda_codigo,
                    m.nombre AS moneda_nombre,
                    uV.nombre AS vendedor_nombre,
                uP.nombre AS proveedor_nombre,
                uC.nombre AS cliente_nombre,
                (SELECT fecha_asignacion FROM entregas WHERE id_pedido = p.id ORDER BY id DESC LIMIT 1) as fecha_asignacion,
                    (SELECT fecha_entrega FROM entregas WHERE id_pedido = p.id ORDER BY id DESC LIMIT 1) as fecha_ultima_entrega,
                    (SELECT observaciones FROM entregas WHERE id_pedido = p.id ORDER BY id DESC LIMIT 1) as entrega_observaciones
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                LEFT JOIN monedas m ON m.id = p.id_moneda
                LEFT JOIN usuarios uV ON uV.id = p.id_vendedor
            LEFT JOIN usuarios uP ON uP.id = p.id_proveedor
            LEFT JOIN usuarios uC ON uC.id = p.id_cliente
            WHERE p.id = :id_pedido
            ";

            $stmt = $db->prepare($query);
            $stmt->bindParam(':id_pedido', $id_pedido, PDO::PARAM_INT);
            $stmt->execute();

            $pedido = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$pedido) {
                return null;
            }

            $detalle = $db->prepare('
                SELECT 
                    pp.id_producto,
                    pp.cantidad,
                    pp.cantidad_devuelta,
                    pp.precio_unitario_usd,
                    pp.descuento_porcentaje,
                    pp.subtotal_usd,
                    pr.nombre,
                    COALESCE(NULLIF(pp.precio_unitario_usd, 0), pr.precio_usd, 0.00) AS precio_usd,
                    COALESCE(NULLIF(pp.precio_unitario_usd, 0), pr.precio_usd, 0.00) AS precio_unitario
                FROM pedidos_productos pp
                INNER JOIN productos pr ON pr.id = pp.id_producto
                WHERE pp.id_pedido = :id_pedido
            ');
            $detalle->bindParam(':id_pedido', $id_pedido, PDO::PARAM_INT);
            $detalle->execute();
            $pedido['productos'] = $detalle->fetchAll(PDO::FETCH_ASSOC);

            // Cargar datos de recolección (origen) si existen
            require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
            $pedido['recoleccion'] = PedidoRecoleccionService::obtenerPorPedidoId((int)$id_pedido, $db);

            return $pedido;
        } catch (Exception $e) {
            throw new Exception("Error al obtener el pedido: " . $e->getMessage());
        }
    }

    /* ACTUALIZAR  */

    /**
     * Actualizar los datos de un pedido existente.
     *
     * Acepta coordenadas (latitud/longitud) y campos opcionales. También
     * puede actualizar la relación pedidos_productos cuando se proveen
     * `producto_id` y `cantidad_producto`.
     *
     * @param array $data Debe contener 'id_pedido' y los campos a modificar.
     * @return bool True si se aplicaron cambios, False si no o en caso de error.
     * @throws Exception En caso de error de base de datos.
     */
    public static function actualizarPedido($data)
    {
        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // [Historial y Auditoría] Obtener datos completos ANTES de la actualización
            $stmtAnt = $db->prepare("SELECT * FROM pedidos WHERE id = :id");
            $stmtAnt->execute([':id' => (int)$data['id_pedido']]);
            $datosAnteriores = $stmtAnt->fetch(PDO::FETCH_ASSOC);

            if (!$datosAnteriores) {
                $db->rollBack();
                return false; // El pedido no existe
            }

            $estadoAnterior = $datosAnteriores['id_estado'] ?? null;
            $proveedorAnterior = $datosAnteriores['id_proveedor'] ?? null;

            // Build UPDATE query dynamically based on provided fields
            $fields = [];
            $params = [':id' => (int)$data['id_pedido']];

            // Basic fields
            if (isset($data['numero_orden'])) {
                $fields[] = 'numero_orden = :numero_orden';
                $params[':numero_orden'] = (int)$data['numero_orden'];
            }
            if (isset($data['destinatario'])) {
                $fields[] = 'destinatario = :destinatario';
                $params[':destinatario'] = $data['destinatario'];
            }
            if (isset($data['telefono'])) {
                $fields[] = 'telefono = :telefono';
                $params[':telefono'] = $data['telefono'];
            }
            if (isset($data['direccion'])) {
                $fields[] = 'direccion = :direccion';
                $params[':direccion'] = $data['direccion'];
            }
            // COMUNICAR FECHA DE CREACIÓN SI SE PROPORCIONA (Para historial de estados)
            // Esto permite que el cliente asigne el tiempo exacto del evento,
            // sobreescribiendo el NOW() por defecto en el trigger y en el insert manual.
            $fechaRegistro = $data['fecha_registro'] ?? $data['created_at'] ?? null;
            if ($fechaRegistro) {
                try {
                    $db->prepare("SET @current_created_at = :cat")->execute([':cat' => $fechaRegistro]);
                } catch (Exception $e) {
                    error_log('Error seteando @current_created_at: ' . $e->getMessage());
                }
            }

            if (isset($data['comentario'])) {
                $fields[] = 'comentario = :comentario';
                $params[':comentario'] = $data['comentario'] !== '' ? $data['comentario'] : null;
            }

            // Coordinates
            if (isset($data['latitud']) && isset($data['longitud']) && is_numeric($data['latitud']) && is_numeric($data['longitud'])) {
                $fields[] = 'coordenadas = ST_GeomFromText(:coordenadas)';
                $params[':coordenadas'] = sprintf(
                    'POINT(%s %s)',
                    number_format((float)$data['longitud'], 8, '.', ''),
                    number_format((float)$data['latitud'], 8, '.', '')
                );
            }

            // Prices (legacy fields)
            if (isset($data['precio_local'])) {
                $fields[] = 'precio_local = :precio_local';
                $params[':precio_local'] = is_numeric($data['precio_local']) ? (float)$data['precio_local'] : null;
            }
            if (isset($data['precio_usd'])) {
                $fields[] = 'precio_usd = :precio_usd';
                $params[':precio_usd'] = is_numeric($data['precio_usd']) ? (float)$data['precio_usd'] : null;
            }

            // New combo pricing fields
            if (isset($data['precio_total_local'])) {
                $fields[] = 'precio_total_local = :precio_total_local';
                $params[':precio_total_local'] = is_numeric($data['precio_total_local']) ? (float)$data['precio_total_local'] : null;
            }
            if (isset($data['precio_total_usd'])) {
                $fields[] = 'precio_total_usd = :precio_total_usd';
                $params[':precio_total_usd'] = is_numeric($data['precio_total_usd']) ? (float)$data['precio_total_usd'] : null;
            }
            if (isset($data['tasa_conversion_usd'])) {
                $fields[] = 'tasa_conversion_usd = :tasa_conversion_usd';
                $params[':tasa_conversion_usd'] = $data['tasa_conversion_usd'] !== '' ? (float)$data['tasa_conversion_usd'] : null;
            }
            if (isset($data['es_combo'])) {
                $fields[] = 'es_combo = :es_combo';
                $params[':es_combo'] = !empty($data['es_combo']) ? 1 : 0;
            }

            // Foreign keys - only update if value is provided and not empty
            $nuevoEstadoReq = null;
            if (isset($data['id_estado']) && $data['id_estado'] !== '' && $data['id_estado'] !== '0') {
                $nuevoEstadoReq = (int)$data['id_estado'];
                $fields[] = 'id_estado = :id_estado';
                $params[':id_estado'] = $nuevoEstadoReq;
            } elseif (isset($data['estado']) && $data['estado'] !== '' && $data['estado'] !== '0') {
                $nuevoEstadoReq = (int)$data['estado'];
                $fields[] = 'id_estado = :id_estado';
                $params[':id_estado'] = $nuevoEstadoReq;
            }

            if (
                $nuevoEstadoReq !== null &&
                $estadoAnterior !== null &&
                !canTransitionFromDeliveredState((int)$estadoAnterior, $nuevoEstadoReq)
            ) {
                $db->rollBack();
                throw new InvalidArgumentException(getDeliveredStateAdminOnlyMessage());
            }

            if (isset($data['id_moneda']) && $data['id_moneda'] !== '' && $data['id_moneda'] !== '0') {
                $fields[] = 'id_moneda = :id_moneda';
                $params[':id_moneda'] = (int)$data['id_moneda'];
            } elseif (isset($data['moneda']) && $data['moneda'] !== '' && $data['moneda'] !== '0') {
                $fields[] = 'id_moneda = :id_moneda';
                $params[':id_moneda'] = (int)$data['moneda'];
            }

            if (isset($data['id_vendedor']) && $data['id_vendedor'] !== '' && $data['id_vendedor'] !== '0') {
                $fields[] = 'id_vendedor = :id_vendedor';
                $params[':id_vendedor'] = (int)$data['id_vendedor'];
            } elseif (isset($data['vendedor']) && $data['vendedor'] !== '' && $data['vendedor'] !== '0') {
                $fields[] = 'id_vendedor = :id_vendedor';
                $params[':id_vendedor'] = (int)$data['vendedor'];
            }

            if (isset($data['id_proveedor']) && $data['id_proveedor'] !== '' && $data['id_proveedor'] !== '0') {
                $fields[] = 'id_proveedor = :id_proveedor';
                $params[':id_proveedor'] = (int)$data['id_proveedor'];
            } elseif (isset($data['proveedor']) && $data['proveedor'] !== '' && $data['proveedor'] !== '0') {
                $fields[] = 'id_proveedor = :id_proveedor';
                $params[':id_proveedor'] = (int)$data['proveedor'];
            }
            if (isset($data['id_cliente'])) {
                $fields[] = 'id_cliente = :id_cliente';
                $params[':id_cliente'] = $data['id_cliente'] !== '' ? (int)$data['id_cliente'] : null;
            }
            // For older forms that might use 'cliente' instead of 'id_cliente'
            elseif (isset($data['cliente'])) {
                $fields[] = 'id_cliente = :id_cliente';
                $params[':id_cliente'] = $data['cliente'] !== '' ? (int)$data['cliente'] : null;
            }
            if (isset($data['id_pais'])) {
                $fields[] = 'id_pais = :id_pais';
                $params[':id_pais'] = $data['id_pais'] !== '' ? (int)$data['id_pais'] : null;
            }
            if (isset($data['id_departamento'])) {
                $fields[] = 'id_departamento = :id_departamento';
                $params[':id_departamento'] = $data['id_departamento'] !== '' ? (int)$data['id_departamento'] : null;
            }
            if (isset($data['id_municipio'])) {
                $fields[] = 'id_municipio = :id_municipio';
                $params[':id_municipio'] = $data['id_municipio'] !== '' ? (int)$data['id_municipio'] : null;
            }
            if (isset($data['id_barrio'])) {
                $fields[] = 'id_barrio = :id_barrio';
                $params[':id_barrio'] = $data['id_barrio'] !== '' ? (int)$data['id_barrio'] : null;
            }
            if (isset($data['codigo_postal'])) {
                $fields[] = 'codigo_postal = :codigo_postal';
                $params[':codigo_postal'] = $data['codigo_postal'] !== '' ? $data['codigo_postal'] : null;
            }
            if (isset($data['id_codigo_postal'])) {
                $fields[] = 'id_codigo_postal = :id_codigo_postal';
                $params[':id_codigo_postal'] = $data['id_codigo_postal'] !== '' ? (int)$data['id_codigo_postal'] : null;
            }
            if (array_key_exists('fecha_entrega', $data)) {
                $val = $data['fecha_entrega'];
                $fields[] = 'fecha_entrega = :fecha_entrega';
                if ($val === '' || $val === null) {
                    $params[':fecha_entrega'] = null;
                } else {
                    $fecha = date_create($val);
                    $params[':fecha_entrega'] = $fecha ? date_format($fecha, 'Y-m-d') : null;
                }
            }

            // Campos especiales de dirección
            if (isset($data['municipalitiesName'])) {
                $fields[] = 'municipalitiesName = :municipalitiesName';
                $params[':municipalitiesName'] = $data['municipalitiesName'] !== '' ? $data['municipalitiesName'] : null;
            }
            if (isset($data['postalCode'])) {
                $fields[] = 'postalCode = :postalCode';
                $params[':postalCode'] = $data['postalCode'] !== '' ? $data['postalCode'] : null;
            }
            if (isset($data['departmentName'])) {
                $fields[] = 'departmentName = :departmentName';
                $params[':departmentName'] = $data['departmentName'] !== '' ? $data['departmentName'] : null;
            }
            if (isset($data['Location'])) {
                $fields[] = 'Location = :Location';
                $params[':Location'] = $data['Location'] !== '' ? $data['Location'] : null;
            }
            if (isset($data['betweenStreets'])) {
                $fields[] = 'betweenStreets = :betweenStreets';
                $params[':betweenStreets'] = $data['betweenStreets'] !== '' ? $data['betweenStreets'] : null;
            }
            if (isset($data['courier_service'])) {
                $fields[] = 'courier_service = :courier_service';
                $params[':courier_service'] = $data['courier_service'] !== '' ? $data['courier_service'] : null;
            }
            if (isset($data['numero_traking'])) {
                $fields[] = 'numero_traking = :numero_traking';
                $params[':numero_traking'] = $data['numero_traking'] !== '' ? trim($data['numero_traking']) : null;
            }
            if (isset($data['code_city'])) {
                $fields[] = 'code_city = :code_city';
                // Código de ciudad para HLExpress (city_dane_code).
                // Fallback '' para evitar NOT NULL en producción.
                $params[':code_city'] = ($data['code_city'] !== '' && $data['code_city'] !== null) ? $data['code_city'] : '';
            }
            if (array_key_exists('zona', $data)) {
                $fields[] = 'zona = :zona';
                $params[':zona'] = ($data['zona'] !== '' && $data['zona'] !== null) ? trim((string)$data['zona']) : null;
            }
            if (array_key_exists('correo', $data)) {
                $fields[] = 'correo = :correo';
                $params[':correo'] = ($data['correo'] !== '' && $data['correo'] !== null) ? trim((string)$data['correo']) : null;
            }
            if (array_key_exists('peso', $data)) {
                $fields[] = 'peso = :peso';
                $params[':peso'] = ($data['peso'] !== '' && $data['peso'] !== null && is_numeric($data['peso'])) ? (float)$data['peso'] : null;
            }
            if (array_key_exists('unidad_peso', $data)) {
                $fields[] = 'unidad_peso = :unidad_peso';
                $params[':unidad_peso'] = ($data['unidad_peso'] !== '' && $data['unidad_peso'] !== null) ? trim((string)$data['unidad_peso']) : null;
            }
            if (array_key_exists('bultos', $data)) {
                $fields[] = 'bultos = :bultos';
                $params[':bultos'] = ($data['bultos'] !== '' && $data['bultos'] !== null && is_numeric($data['bultos']) && (int)$data['bultos'] >= 1) ? (int)$data['bultos'] : null;
            }
            if (array_key_exists('observaciones_combo', $data)) {
                $fields[] = 'observaciones_combo = :observaciones_combo';
                $params[':observaciones_combo'] = ($data['observaciones_combo'] !== '' && $data['observaciones_combo'] !== null) ? (string)$data['observaciones_combo'] : null;
            }

            // Execute UPDATE if there are fields to update
            if (!empty($fields)) {
                $sql = 'UPDATE pedidos SET ' . implode(', ', $fields) . ' WHERE id = :id';
                $stmt = $db->prepare($sql);
                $stmt->execute($params);

                // [Auditoría General] Detectar cambios en CUALQUIER campo
                // Construimos el array de datos nuevos basándonos en los fields que se actualizaron
                // Nota: $fields contiene strings como "campo = :campo". 
                // $params contiene los valores nuevos.

                $cambiosDetectados = [];
                // Columnas que se excluyen del diff de auditoría:
                // - coordenadas: columna geometry; el SELECT * la devuelve en formato binario
                //   que siempre difiere del string "POINT(x y)" usado en el UPDATE, generando
                //   falsos positivos. El cambio real queda reflejado en latitud/longitud.
                $columnsExcluidasAudit = ['coordenadas'];

                foreach ($params as $key => $val) {
                    if ($key === ':id') continue;
                    $colName = substr($key, 1); // :precio_local -> precio_local
                    if (in_array($colName, $columnsExcluidasAudit, true)) continue;

                    $valAnterior = $datosAnteriores[$colName] ?? null;

                    // Normalizar para comparación numérica vs string
                    if (is_numeric($val) && is_numeric($valAnterior)) {
                        if ((float)$val != (float)$valAnterior) {
                            $cambiosDetectados[$colName] = $val;
                        }
                    } elseif ($val !== $valAnterior) {
                        $cambiosDetectados[$colName] = $val;
                    }
                }

                // UN SOLO registro de auditoría por acción, con TODOS los campos cambiados
                if (!empty($cambiosDetectados)) {
                    $datosAntesLog = [];
                    foreach ($cambiosDetectados as $col => $nuevoVal) {
                        $datosAntesLog[$col] = $datosAnteriores[$col] ?? null;
                    }
                    try {
                        AuditoriaModel::registrar(
                            'pedidos',
                            (int)$data['id_pedido'],
                            'actualizar',
                            self::resolveCurrentUserId(),
                            $datosAntesLog,
                            $cambiosDetectados
                        );
                    } catch (Exception $e) {
                        error_log('Error auditoria actualizarPedido: ' . $e->getMessage());
                    }
                }

                // [Historial Estados/Proveedor - Legacy logic kept for specific UI logs]
                $nuevoEstado = isset($data['id_estado']) && $data['id_estado'] !== '' && $data['id_estado'] !== '0' ? (int)$data['id_estado'] : (isset($data['estado']) && $data['estado'] !== '' && $data['estado'] !== '0' ? (int)$data['estado'] : ($estadoAnterior ?? 1));
                $nuevoProveedor = isset($data['id_proveedor']) && $data['id_proveedor'] !== '' ? (int)$data['id_proveedor'] : (isset($data['proveedor']) && $data['proveedor'] !== '' ? (int)$data['proveedor'] : $proveedorAnterior);

                $huboCambioEstado = ($estadoAnterior && $nuevoEstado != $estadoAnterior);
                $huboCambioProveedor = ($proveedorAnterior !== null && $nuevoProveedor != $proveedorAnterior);

                if ($huboCambioEstado || $huboCambioProveedor) {
                    try {
                        $userId = self::resolveCurrentUserId();
                        $observaciones = null;

                        // Si cambia proveedor, agregar nota
                        if ($huboCambioProveedor) {
                            $stmtNombres = $db->prepare("SELECT nombre FROM usuarios WHERE id = :id");

                            $stmtNombres->execute([':id' => $proveedorAnterior]);
                            $nomAnt = $stmtNombres->fetchColumn() ?: 'Sin asignar';

                            $stmtNombres->execute([':id' => $nuevoProveedor]);
                            $nomNuevo = $stmtNombres->fetchColumn() ?: 'Sin asignar';

                            $obs = "Asignación cambiada: $nomAnt ➝ $nomNuevo";
                            $observaciones = $observaciones ? $observaciones . ". " . $obs : $obs;
                        }

                        // Reutilizamos el estado actual si no cambió, para cumplir FK
                        $histQuery = "INSERT INTO pedidos_historial_estados 
                                    (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, created_at) 
                                    VALUES (:id_pedido, :ant, :nuevo, :user, :obs, COALESCE(:created_at, NOW()))";
                        $histStmt = $db->prepare($histQuery);
                        $histStmt->execute([
                            ':id_pedido' => (int)$data['id_pedido'],
                            ':ant' => $estadoAnterior,
                            ':nuevo' => $nuevoEstado,
                            ':user' => $userId,
                            ':obs' => $observaciones,
                            ':created_at' => $fechaRegistro
                        ]);

                        // Nota: La auditoría ya se registró arriba en el bloque general de cambios
                    } catch (Exception $e) {
                        error_log("Error logs historial: " . $e->getMessage());
                    }
                }

                // [Webhook] Notificar cambio de estado a API externo (si el cliente tiene webhook)
                if ($huboCambioEstado) {
                    try {
                        require_once __DIR__ . '/webhook.php';
                        WebhookModel::dispararPorPedidoId((int)$data['id_pedido'], (int)$nuevoEstado);
                    } catch (Exception $e) {
                        error_log("[Webhook] Error disparando webhook pedido {$data['id_pedido']}: " . $e->getMessage());
                    }
                }

                // Si es repartidor actualizando estado, marcar timestamp para bloquear futuras actualizaciones
                if (isset($data['estado']) && !empty($data['is_repartidor'])) {
                    $stmtTimestamp = $db->prepare('UPDATE pedidos SET repartidor_updated_at = NOW() WHERE id = :id');
                    $stmtTimestamp->execute([':id' => (int)$data['id_pedido']]);
                }
            }

            // Update products if provided
            if (isset($data['productos']) && is_array($data['productos'])) {
                // Delete existing products
                $stmtDel = $db->prepare('DELETE FROM pedidos_productos WHERE id_pedido = :id_pedido');
                $stmtDel->execute([':id_pedido' => (int)$data['id_pedido']]);

                // Insert new products
                $stmtIns = $db->prepare('INSERT INTO pedidos_productos (id_pedido, id_producto, cantidad, precio_unitario_usd, descuento_porcentaje, cantidad_devuelta) VALUES (:id_pedido, :id_producto, :cantidad, :precio_unitario_usd, :descuento_porcentaje, :cantidad_devuelta)');
                $stmtPrecioBase = $db->prepare('SELECT precio_usd FROM productos WHERE id = :id_producto LIMIT 1');

                foreach ($data['productos'] as $prod) {
                    $pid = $prod['producto_id'] ?? $prod['id_producto'] ?? null;
                    $cant = $prod['cantidad'] ?? $prod['cantidad_producto'] ?? null;
                    if ($pid && $cant) {
                        $precio = null;
                        if (isset($prod['precio_unitario_usd']) && is_numeric($prod['precio_unitario_usd'])) {
                            $precio = (float)$prod['precio_unitario_usd'];
                        } elseif (isset($prod['precio_unitario']) && is_numeric($prod['precio_unitario'])) {
                            $precio = (float)$prod['precio_unitario'];
                        } elseif (isset($prod['precio_usd']) && is_numeric($prod['precio_usd'])) {
                            $precio = (float)$prod['precio_usd'];
                        } elseif (isset($prod['precio']) && is_numeric($prod['precio'])) {
                            $precio = (float)$prod['precio'];
                        }

                        if ($precio === null) {
                            $stmtPrecioBase->execute([':id_producto' => (int)$pid]);
                            $pRow = $stmtPrecioBase->fetch(PDO::FETCH_ASSOC);
                            $precio = ($pRow && isset($pRow['precio_usd']) && is_numeric($pRow['precio_usd'])) ? (float)$pRow['precio_usd'] : 0.00;
                        }

                        $descuento = isset($prod['descuento_porcentaje']) && is_numeric($prod['descuento_porcentaje'])
                            ? (float)$prod['descuento_porcentaje']
                            : 0.0;

                        $stmtIns->execute([
                            ':id_pedido'            => (int)$data['id_pedido'],
                            ':id_producto'          => (int)$pid,
                            ':cantidad'             => (int)$cant,
                            ':precio_unitario_usd'  => $precio,
                            ':descuento_porcentaje' => $descuento,
                            ':cantidad_devuelta'    => isset($prod['cantidad_devuelta']) ? (int)$prod['cantidad_devuelta'] : 0
                        ]);
                    }
                }
            } elseif (isset($data['producto_id']) && isset($data['cantidad_producto'])) {
                // Legacy single product update
                $stmtDel = $db->prepare('DELETE FROM pedidos_productos WHERE id_pedido = :id_pedido');
                $stmtDel->execute([':id_pedido' => (int)$data['id_pedido']]);

                $precio = null;
                if (isset($data['precio_unitario_usd']) && is_numeric($data['precio_unitario_usd'])) {
                    $precio = (float)$data['precio_unitario_usd'];
                } elseif (isset($data['precio_unitario']) && is_numeric($data['precio_unitario'])) {
                    $precio = (float)$data['precio_unitario'];
                } elseif (isset($data['precio_usd']) && is_numeric($data['precio_usd'])) {
                    $precio = (float)$data['precio_usd'];
                }

                if ($precio === null) {
                    $stmtPrecioBase = $db->prepare('SELECT precio_usd FROM productos WHERE id = :id_producto LIMIT 1');
                    $stmtPrecioBase->execute([':id_producto' => (int)$data['producto_id']]);
                    $pRow = $stmtPrecioBase->fetch(PDO::FETCH_ASSOC);
                    $precio = ($pRow && isset($pRow['precio_usd']) && is_numeric($pRow['precio_usd'])) ? (float)$pRow['precio_usd'] : 0.00;
                }

                $stmtIns = $db->prepare('INSERT INTO pedidos_productos (id_pedido, id_producto, cantidad, precio_unitario_usd, descuento_porcentaje, cantidad_devuelta) VALUES (:id_pedido, :id_producto, :cantidad, :precio_unitario_usd, 0.00, 0)');
                $stmtIns->execute([
                    ':id_pedido'           => (int)$data['id_pedido'],
                    ':id_producto'         => (int)$data['producto_id'],
                    ':cantidad'            => (int)$data['cantidad_producto'],
                    ':precio_unitario_usd' => $precio
                ]);
            }

            // Actualizar o eliminar datos de recolección si viene la clave en $data
            if (array_key_exists('recoleccion', $data)) {
                require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
                $recInput = $data['recoleccion'];
                if ($recInput === null) {
                    PedidoRecoleccionService::eliminar((int)$data['id_pedido'], $db);
                } elseif (is_array($recInput)) {
                    if (empty($recInput)) {
                        throw new InvalidArgumentException("El objeto 'recoleccion' no puede estar vacío si se proporciona.");
                    }
                    $existente = PedidoRecoleccionService::obtenerPorPedidoId((int)$data['id_pedido'], $db);
                    $valRec = PedidoRecoleccionService::validarYNormalizar($recInput, $db, true, $existente);
                    if (!$valRec['success']) {
                        throw new InvalidArgumentException(json_encode($valRec['errors'], JSON_UNESCAPED_UNICODE));
                    }
                    PedidoRecoleccionService::guardar((int)$data['id_pedido'], $valRec['data'], $db);
                } else {
                    throw new InvalidArgumentException("El campo 'recoleccion' debe ser un objeto o null.");
                }
            }

            $db->commit();
            return true;
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Eliminar un pedido y restaurar el stock de sus productos.
     *
     * @param int $idPedido
     * @return bool
     * @throws Exception
     */
    public static function eliminarPedido($idPedido)
    {
        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            require_once __DIR__ . '/stock.php';

            // Obtener datos del pedido antes de eliminar (para auditoría)
            $datosAnteriores = self::obtenerPedidoPorId($idPedido);

            // 1. Obtener items del pedido para restaurar stock
            $stmtItems = $db->prepare("SELECT id_producto, cantidad FROM pedidos_productos WHERE id_pedido = :id_pedido");
            $stmtItems->execute([':id_pedido' => $idPedido]);
            $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

            // 2. Obtener vendedor del pedido (para el registro de stock)
            $stmtPedido = $db->prepare("SELECT id_vendedor FROM pedidos WHERE id = :id");
            $stmtPedido->execute([':id' => $idPedido]);
            $pedido = $stmtPedido->fetch(PDO::FETCH_ASSOC);
            $vendedorId = $pedido ? ($pedido['id_vendedor'] ?: null) : null;

            // 3. Restaurar stock
            foreach ($items as $item) {
                StockModel::registrarEntrada($item['id_producto'], $item['cantidad'], $vendedorId, $db);
            }

            // 4. Eliminar items
            $stmtDelItems = $db->prepare("DELETE FROM pedidos_productos WHERE id_pedido = :id_pedido");
            $stmtDelItems->execute([':id_pedido' => $idPedido]);

            // 5. Eliminar entregas asociadas (si existen)
            $stmtDelEntregas = $db->prepare("DELETE FROM entregas WHERE id_pedido = :id_pedido");
            $stmtDelEntregas->execute([':id_pedido' => $idPedido]);

            // 6. Eliminar pedido
            $stmtDelPedido = $db->prepare("DELETE FROM pedidos WHERE id = :id");
            $stmtDelPedido->execute([':id' => $idPedido]);

            // Registrar auditoría
            AuditoriaModel::registrar(
                'pedidos',
                $idPedido,
                'eliminar',
                AuditoriaModel::getIdUsuarioActual(),
                $datosAnteriores,
                null
            );

            $db->commit();
            return true;
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            throw new Exception("Error al eliminar el pedido: " . $e->getMessage());
        }
    }


    /**
     * Crear un pedido y sus productos en una transacción.
     *
     * - Valida stock disponible (SELECT ... FOR UPDATE) antes de insertar.
     * - Inserta en `pedidos` y en `pedidos_productos`.
     * - Devuelve el id del pedido creado.
     *
     * @param array $pedido Datos del pedido (numero_orden, destinatario, telefono, latitud, longitud, etc.)
     * @param array<int,array{ id_producto:int, cantidad:int, cantidad_devuelta?:int }> $items Lista de items
     * @return int ID del pedido creado
     * @throws Exception Si no hay items, stock insuficiente o error en la transacción.
     */
    public static function crearPedidoConProductos(array $pedido, array $items, ?array $requestOriginal = null)
    {
        // DEBUG: Log method entry
        if (defined('DEBUG') && DEBUG) {
            error_log("[DEBUG] crearPedidoConProductos - ENTRY");
            error_log("[DEBUG] Pedido data: " . json_encode($pedido, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
            error_log("[DEBUG] Items count: " . count($items));
            error_log("[DEBUG] Items data: " . json_encode($items, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
        }

        // NOTA: La gestión de inventario (tabla `stock`) se realiza mediante
        // triggers en la base de datos. No se deben insertar/actualizar filas
        // en `stock` desde PHP en este flujo para evitar discrepancias entre
        // entornos con esquemas distintos. Ver migrations/README_STOCK_TRIGGER.md
        // para detalles y para desplegar los triggers en staging/producción.

        // Permitir items vacíos solo si el payload indicó explícitamente requiere_productos = 0
        if (empty($items) && (int)($pedido['requiere_productos'] ?? 1) !== 0) {
            error_log("[DEBUG] ERROR: No items provided");
            throw new Exception('El pedido debe incluir al menos un producto.');
        }

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // Determine a safe user id to satisfy stock-related DB triggers
            // which may attempt to insert rows into `stock` with a non-null
            // `id_usuario`. Priority:
            // 1) If the caller provided vendedor/proveedor keep them.
            // 2) If FALLBACK_USER_FOR_STOCK is configured, use it.
            // 3) Try to pick the current session user (if session available).
            // 4) Query the DB for any active user id and use that.
            // 5) If none found, throw an informative exception to prompt config.
            $resolvedFallbackUser = null;
            if (!empty($pedido['vendedor'])) {
                $resolvedFallbackUser = (int)$pedido['vendedor'];
            } elseif (!empty($pedido['proveedor'])) {
                $resolvedFallbackUser = (int)$pedido['proveedor'];
            }

            if ($resolvedFallbackUser === null) {
                if (defined('FALLBACK_USER_FOR_STOCK') && FALLBACK_USER_FOR_STOCK !== null) {
                    $resolvedFallbackUser = (int)FALLBACK_USER_FOR_STOCK;
                }
            }

            // Try to obtain a session user id if available
            if ($resolvedFallbackUser === null) {
                try {
                    if (session_status() === PHP_SESSION_NONE) {
                        @session_start();
                    }
                    if (!empty($_SESSION['user_id'])) {
                        $resolvedFallbackUser = (int)$_SESSION['user_id'];
                    }
                } catch (Exception $e) {
                    // ignore session problems
                }
            }

            // As a last resort, query the usuarios table for any user id
            if ($resolvedFallbackUser === null) {
                try {
                    $q = $db->query('SELECT id FROM usuarios WHERE activo = 1 LIMIT 1');
                    $row = $q->fetch(PDO::FETCH_ASSOC);
                    if ($row && isset($row['id'])) {
                        $resolvedFallbackUser = (int)$row['id'];
                    }
                } catch (Exception $e) {
                    // ignore DB read issues here; we'll throw below if still null
                }
            }

            if ($resolvedFallbackUser === null) {
                throw new Exception('No se pudo determinar un id de usuario válido para operaciones de stock. Define FALLBACK_USER_FOR_STOCK en la configuración o asegúrate de que la tabla usuarios contenga al menos un usuario activo.');
            }

            // Apply resolved fallback where missing so DB triggers get a valid id
            if (empty($pedido['vendedor']) || $pedido['vendedor'] === null) {
                $pedido['vendedor'] = $resolvedFallbackUser;
                $pedido['id_vendedor'] = $resolvedFallbackUser;
            }
            if (empty($pedido['proveedor']) || $pedido['proveedor'] === null) {
                $pedido['proveedor'] = $resolvedFallbackUser;
                $pedido['id_proveedor'] = $resolvedFallbackUser;
            }

            // Ensure id_vendedor/id_proveedor are set if they were passed as vendedor/proveedor
            if (isset($pedido['vendedor']) && !isset($pedido['id_vendedor'])) {
                $pedido['id_vendedor'] = $pedido['vendedor'];
            }
            if (isset($pedido['proveedor']) && !isset($pedido['id_proveedor'])) {
                $pedido['id_proveedor'] = $pedido['proveedor'];
            }

            $coordenadas = sprintf(
                'POINT(%s %s)',
                number_format((float)$pedido['longitud'], 8, '.', ''),
                number_format((float)$pedido['latitud'], 8, '.', '')
            );

            // 1. Validar stock neto disponible para todos los items antes de insertar nada.
            // obtenerStockTotal() descuenta reservas activas (pedidos En Bodega nuevos) además
            // de los movimientos físicos, garantizando que ambos flujos convivan correctamente.
            // Se bloquean las filas en stock con FOR UPDATE para evitar condiciones de carrera.
            $calculatedTotalUSD = 0;
            foreach ($items as $item) {
                $prodId           = (int)$item['id_producto'];
                $cantidadSolicitada = (int)$item['cantidad'];

                // Obtener datos del producto (nombre, precio) — solo para metadatos
                $productoData = ProductoModel::obtenerPorId($prodId);
                if (!$productoData) {
                    throw new Exception("Producto ID $prodId no encontrado.");
                }

                // Bloquear filas de stock del producto dentro de la transacción
                $lockStmt = $db->prepare('SELECT id FROM stock WHERE id_producto = :id FOR UPDATE');
                $lockStmt->execute([':id' => $prodId]);

                // Validar stock neto: SUM(stock) - reservas activas (ambos flujos)
                $stockActual = ProductoModel::obtenerStockTotal($prodId) ?? 0;

                if ($stockActual < $cantidadSolicitada) {
                    throw new Exception(
                        "Stock insuficiente para el producto '{$productoData['nombre']}'. " .
                            "Disponible: $stockActual, Solicitado: $cantidadSolicitada."
                    );
                }

                // Calcular Precio USD
                $precioUnitarioUSD = (float)($productoData['precio_usd'] ?? 0);
                $calculatedTotalUSD += ($precioUnitarioUSD * $cantidadSolicitada);
            }

            // Lógica de precios:
            // Si es CORTESÍA (pedido sin costo / muestra), forzar precios a 0.00
            // Si es COMBO, usar los precios totales proporcionados en el payload
            // Si NO es combo (o es null), usar el cálculo automático basado en productos
            $esCombo = !empty($pedido['es_combo']);
            $esCortesia = !empty($pedido['cortesia']);

            if ($esCortesia) {
                $pedido['precio_usd'] = 0.00;
                $pedido['precio_total_usd'] = 0.00;
                $pedido['precio_total_local'] = 0.00;
                $pedido['precio_local'] = 0.00;
            } elseif (!$esCombo) {
                // Si NO es combo, forzamos el precio calculado
                $pedido['precio_usd'] = $calculatedTotalUSD; // legacy
                $pedido['precio_total_usd'] = $calculatedTotalUSD; // new field

                // Si tenemos tasa y no tenemos precio local total, calcularlo
                if ((!isset($pedido['precio_total_local']) || $pedido['precio_total_local'] === '' || $pedido['precio_total_local'] === null) && !empty($pedido['tasa_conversion_usd'])) {
                    $pedido['precio_total_local'] = $calculatedTotalUSD * (float)$pedido['tasa_conversion_usd'];
                }
                // Legacy support
                if ((!isset($pedido['precio_local']) || $pedido['precio_local'] === '' || $pedido['precio_local'] === null) && !empty($pedido['tasa_conversion_usd'])) {
                    $pedido['precio_local'] = $calculatedTotalUSD * (float)$pedido['tasa_conversion_usd'];
                }
            } else {
                // Si ES COMBO, respetamos lo que viene en el payload, pero aseguramos legacy fields
                if (empty($pedido['precio_usd']) && !empty($pedido['precio_total_usd'])) {
                    $pedido['precio_usd'] = $pedido['precio_total_usd'];
                }
                if (empty($pedido['precio_local']) && !empty($pedido['precio_total_local'])) {
                    $pedido['precio_local'] = $pedido['precio_total_local'];
                }
            }

            // Normalizar fecha de entrega para evitar 00:00:00 al crear
            if (!empty($pedido['fecha_entrega']) && strlen(trim($pedido['fecha_entrega'])) === 10) {
                $pedido['fecha_entrega'] = trim($pedido['fecha_entrega']) . ' ' . date('H:i:s');
            }

            // Si id_pais no viene especificado, intentar resolver desde cliente o proveedor
            if (empty($pedido['id_pais']) && empty($pedido['pais'])) {
                $userRefId = !empty($pedido['id_cliente']) ? (int)$pedido['id_cliente'] : (!empty($pedido['id_proveedor']) ? (int)$pedido['id_proveedor'] : null);
                if ($userRefId) {
                    $stmtUser = $db->prepare('SELECT id_pais FROM usuarios WHERE id = :id LIMIT 1');
                    $stmtUser->execute([':id' => $userRefId]);
                    $uPais = $stmtUser->fetchColumn();
                    if (!empty($uPais)) {
                        $pedido['id_pais'] = (int)$uPais;
                    }
                }
            } elseif (!empty($pedido['pais']) && empty($pedido['id_pais'])) {
                $pedido['id_pais'] = self::resolvePaisId($pedido['pais']);
            }

            // Homologación y resolución de código postal si id_codigo_postal no viene
            if (!empty($pedido['id_pais']) && (!empty($pedido['codigo_postal']) || !empty($pedido['postalCode'])) && empty($pedido['id_codigo_postal'])) {
                $cpToResolve = !empty($pedido['codigo_postal']) ? $pedido['codigo_postal'] : $pedido['postalCode'];
                $homologacion = AddressService::resolverHomologacion($pedido['id_pais'], $cpToResolve, [
                    'id_departamento' => $pedido['id_departamento'] ?? (!empty($pedido['departmentName']) ? self::resolveDepartamentoId($pedido['departmentName'], $pedido['id_pais']) : null),
                    'id_municipio'    => $pedido['id_municipio'] ?? null,
                    'id_barrio'       => $pedido['id_barrio'] ?? null,
                    'nombre_localidad'=> $pedido['municipio'] ?? $pedido['Location'] ?? $pedido['municipalitiesName'] ?? null,
                ]);
                if ($homologacion && !empty($homologacion['id'])) {
                    $pedido['id_codigo_postal'] = (int)$homologacion['id'];
                    if (empty($pedido['id_departamento']) && !empty($homologacion['id_departamento'])) {
                        $pedido['id_departamento'] = (int)$homologacion['id_departamento'];
                    }
                    if (empty($pedido['id_municipio']) && !empty($homologacion['id_municipio'])) {
                        $pedido['id_municipio'] = (int)$homologacion['id_municipio'];
                    }
                }
            }

            // 2. Insertar el pedido
            // Construir INSERT dinámico según columnas disponibles
            $columns = ['fecha_ingreso', 'numero_orden', 'destinatario', 'telefono'];
            $candidates = ['precio_local', 'precio_usd', 'precio_total_local', 'precio_total_usd', 'tasa_conversion_usd', 'es_combo', 'cortesia', 'id_pais', 'id_departamento', 'id_municipio', 'id_barrio', 'municipio', 'barrio', 'direccion', 'municipalitiesName', 'postalCode', 'departmentName', 'Location', 'betweenStreets', 'codigo_postal', 'id_codigo_postal', 'zona', 'comentario', 'coordenadas', 'id_estado', 'id_moneda', 'id_vendedor', 'id_proveedor', 'id_cliente', 'fecha_entrega', 'courier_service', 'code_city'];

            foreach ($candidates as $c) {
                if (self::tableHasColumn($db, 'pedidos', $c)) {
                    $columns[] = $c;
                }
            }

            $placeholders = [];
            foreach ($columns as $col) {
                if ($col === 'fecha_ingreso') {
                    if (!empty($pedido['fecha_ingreso'])) {
                        $placeholders[] = ':fecha_ingreso';
                    } else {
                        $placeholders[] = 'NOW()';
                    }
                    continue;
                }
                if ($col === 'coordenadas') {
                    $placeholders[] = 'ST_GeomFromText(:coordenadas)';
                    continue;
                }
                $placeholders[] = ':' . $col;
            }

            $sql = 'INSERT INTO pedidos (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $stmt = $db->prepare($sql);
            // Bind params
            if (in_array('numero_orden', $columns)) $stmt->bindValue(':numero_orden', $pedido['numero_orden']);
            if (in_array('destinatario', $columns)) $stmt->bindValue(':destinatario', $pedido['destinatario']);
            if (in_array('telefono', $columns)) $stmt->bindValue(':telefono', $pedido['telefono']);
            if (in_array('fecha_ingreso', $columns) && !empty($pedido['fecha_ingreso'])) {
                $stmt->bindValue(':fecha_ingreso', $pedido['fecha_ingreso']);
            }

            if (in_array('coordenadas', $columns)) {
                $stmt->bindValue(':coordenadas', $coordenadas);
            }

            // Bind optional params
            $map = [
                'precio_local' => 'precio_local',
                'precio_usd' => 'precio_usd',
                'precio_total_local' => 'precio_total_local',
                'precio_total_usd' => 'precio_total_usd',
                'tasa_conversion_usd' => 'tasa_conversion_usd',
                'es_combo' => 'es_combo',
                'id_pais' => 'id_pais',
                'id_departamento' => 'id_departamento',
                'id_municipio' => 'id_municipio',
                'id_barrio' => 'id_barrio',
                'municipio' => 'municipio',
                'barrio' => 'barrio',
                'direccion' => 'direccion',
                'codigo_postal' => 'codigo_postal',
                'zona' => 'zona',
                'comentario' => 'comentario',
                'id_estado' => 'estado',
                'id_moneda' => 'moneda',
                'id_vendedor' => 'vendedor',
                'id_proveedor' => 'proveedor',
                'id_cliente' => 'id_cliente',
                'id_codigo_postal' => 'id_codigo_postal',
                'fecha_entrega' => 'fecha_entrega',
                'municipalitiesName' => 'municipalitiesName',
                'postalCode' => 'postalCode',
                'departmentName' => 'departmentName',
                'Location' => 'Location',
                'betweenStreets' => 'betweenStreets',
                'courier_service' => 'courier_service',
                'code_city' => 'code_city',     // Código de ciudad para HLExpress (city_dane_code)
            ];

            foreach ($map as $col => $key) {
                if (in_array($col, $columns)) {
                    $val = isset($pedido[$key]) ? $pedido[$key] : null;
                    // Ensure integers for IDs, but treat 0 or empty as NULL for FKs
                    if (strpos($col, 'id_') === 0) {
                        if ($val !== null && $val !== '' && $val != 0) {
                            $val = (int)$val;
                        } else {
                            $val = null;
                        }
                    }
                    // code_city es opcional pero en producción puede estar como NOT NULL;
                    // se usa '' como fallback seguro cuando no se envía en el payload.
                    if ($col === 'code_city' && $val === null) {
                        $val = '';
                    }
                    $stmt->bindValue(':' . $col, $val);
                }
            }

            if (defined('DEBUG') && DEBUG) {
                error_log("[DEBUG] Executing INSERT pedido statement");
                error_log("[DEBUG] SQL: " . $sql);
            }

            $stmt->execute();
            $pedidoId = (int)$db->lastInsertId();

            if (defined('DEBUG') && DEBUG) {
                error_log("[DEBUG] Pedido INSERT SUCCESS - ID: " . $pedidoId);
            }

            // 3. Insertar items en pedidos_productos (agrupando por producto para evitar duplicados en la clave primaria)
            $detalleStmt = $db->prepare('
                INSERT INTO pedidos_productos (id_pedido, id_producto, cantidad, precio_unitario_usd, descuento_porcentaje, cantidad_devuelta)
                VALUES (:id_pedido, :id_producto, :cantidad, :precio_unitario_usd, :descuento_porcentaje, 0)
                ON DUPLICATE KEY UPDATE 
                    cantidad = cantidad + VALUES(cantidad),
                    precio_unitario_usd = VALUES(precio_unitario_usd),
                    descuento_porcentaje = VALUES(descuento_porcentaje)
            ');

            $stmtPrecioBase = $db->prepare('SELECT precio_usd FROM productos WHERE id = :id_producto LIMIT 1');

            $itemsAgrupados = [];
            foreach ($items as $item) {
                $prodId = (int)($item['id_producto'] ?? $item['producto_id'] ?? 0);
                $cant   = (int)($item['cantidad'] ?? 1);
                if ($prodId <= 0 || $cant <= 0) continue;

                $precio = isset($item['precio_unitario_usd']) && is_numeric($item['precio_unitario_usd'])
                    ? (float)$item['precio_unitario_usd']
                    : (isset($item['precio_unitario']) && is_numeric($item['precio_unitario'])
                        ? (float)$item['precio_unitario']
                        : (isset($item['precio_usd']) && is_numeric($item['precio_usd']) ? (float)$item['precio_usd'] : null));

                $descuento = isset($item['descuento_porcentaje']) && is_numeric($item['descuento_porcentaje'])
                    ? (float)$item['descuento_porcentaje']
                    : 0.0;

                if (!isset($itemsAgrupados[$prodId])) {
                    $itemsAgrupados[$prodId] = [
                        'cantidad'             => $cant,
                        'precio_unitario_usd'  => $precio,
                        'descuento_porcentaje' => $descuento
                    ];
                } else {
                    $itemsAgrupados[$prodId]['cantidad'] += $cant;
                    if ($precio !== null) {
                        $itemsAgrupados[$prodId]['precio_unitario_usd'] = $precio;
                    }
                }
            }

            foreach ($itemsAgrupados as $prodId => $itemData) {
                $cant = $itemData['cantidad'];
                $precio = $itemData['precio_unitario_usd'];
                if ($precio === null) {
                    $stmtPrecioBase->execute([':id_producto' => $prodId]);
                    $pRow = $stmtPrecioBase->fetch(PDO::FETCH_ASSOC);
                    $precio = ($pRow && isset($pRow['precio_usd']) && is_numeric($pRow['precio_usd'])) ? (float)$pRow['precio_usd'] : 0.00;
                }
                $descuento = $itemData['descuento_porcentaje'] ?? 0.0;

                $detalleStmt->bindValue(':id_pedido',            $pedidoId, PDO::PARAM_INT);
                $detalleStmt->bindValue(':id_producto',          $prodId,   PDO::PARAM_INT);
                $detalleStmt->bindValue(':cantidad',             $cant,     PDO::PARAM_INT);
                $detalleStmt->bindValue(':precio_unitario_usd',  $precio);
                $detalleStmt->bindValue(':descuento_porcentaje', $descuento);
                $detalleStmt->execute();
            }

            // 4. Aplicar movimiento de stock según el estado inicial del pedido.
            // SALVAGUARDA: Al crear un pedido SIEMPRE se usa estado 1 (En Bodega)
            // para garantizar que se ejecute la reserva de stock. Si el caller
            // envió un estado distinto (ej. 2=En ruta), se ignora aquí — el cambio
            // de estado debe realizarse DESPUÉS mediante cambiarEstadoPedido().
            // Esto previene que la salida física se pierda si el pedido nace en estado 2+.
            // Ver corrección 2026-07-04.
            require_once __DIR__ . '/../services/PedidoService.php';
            $estadoInicial = 1; // Siempre En Bodega al crear
            PedidoService::aplicarStockPorEstado($pedidoId, $estadoInicial, $resolvedFallbackUser, $db);

            // 5. Guardar datos de recolección (origen) si se proporcionaron
            if (!empty($pedido['recoleccion']) && is_array($pedido['recoleccion'])) {
                require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
                $valRec = PedidoRecoleccionService::validarYNormalizar($pedido['recoleccion'], $db);
                if (!$valRec['success']) {
                    throw new Exception("Error en datos de recolección: " . implode(', ', $valRec['errors']));
                }
                PedidoRecoleccionService::guardar($pedidoId, $valRec['data'], $db);
            }

            if (defined('DEBUG') && DEBUG) {
                error_log("[DEBUG] Committing transaction for pedido ID: " . $pedidoId);
            }

            $db->commit();

            if (defined('DEBUG') && DEBUG) {
                error_log("[DEBUG] Transaction COMMITTED successfully for pedido ID: " . $pedidoId);
            }

            // Registrar auditoría de creación compleja
            try {
                $datosAuditoria = $pedido;
                $datosAuditoria['items'] = $items;
                AuditoriaModel::registrar(
                    'pedidos',
                    $pedidoId,
                    'crear',
                    AuditoriaModel::getIdUsuarioActual(),
                    $requestOriginal,
                    $datosAuditoria
                );
            } catch (Exception $e) {
                error_log("Error auditoria crearPedidoConProductos: " . $e->getMessage());
            }

            return $pedidoId;
        } catch (Exception $e) {
            if (defined('DEBUG') && DEBUG) {
                error_log("[DEBUG] EXCEPTION in crearPedidoConProductos: " . $e->getMessage());
                error_log("[DEBUG] Exception trace: " . $e->getTraceAsString());
            }

            if (isset($db) && $db->inTransaction()) {
                if (defined('DEBUG') && DEBUG) {
                    error_log("[DEBUG] Rolling back transaction");
                }
                $db->rollBack();
            }
            throw $e;
        }
    }



    public static function obtenerEstados()
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT id, nombre_estado FROM estados_pedidos ORDER BY nombre_estado ASC");
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            throw new Exception("Error al obtener los estados: " . $e->getMessage());
        }
    }


    public static function obtenerVendedores()
    {
        try {
            // Ahora usamos el rol Repartidor como "usuario asignado" para pedidos
            $usuarioModel = new UsuarioModel();
            return $usuarioModel->obtenerUsuariosPorRolNombre(ROL_NOMBRE_REPARTIDOR);
        } catch (Exception $e) {
            throw new Exception("Error al obtener los vendedores: " . $e->getMessage());
        }
    }

    /**
     * Alias explícito por claridad semántica: usuarios con rol Repartidor
     */
    public static function obtenerRepartidores()
    {
        try {
            $usuarioModel = new UsuarioModel();
            return $usuarioModel->obtenerUsuariosPorRolNombre(ROL_NOMBRE_REPARTIDOR);
        } catch (Exception $e) {
            throw new Exception("Error al obtener los repartidores: " . $e->getMessage());
        }
    }

    public static function obtenerProductos()
    {
        try {
            // Obtener filtro de usuario según permisos
            require_once __DIR__ . '/../utils/permissions.php';
            $filtroUsuario = getIdUsuarioCreadorFilter();

            // Admin (filtro = null) ve todos los productos
            // Proveedor (filtro = su ID) ve solo sus productos
            return ProductoModel::listarConInventario($filtroUsuario, false); // false = incluir inactivos también
        } catch (Exception $e) {
            throw new Exception("Error al obtener los productos: " . $e->getMessage());
        }
    }

    public static function obtenerProveedores()
    {
        try {
            $db = (new Conexion())->conectar();

            // Obtener usuarios con rol de Proveedor (Mensajería)
            // Lógica ESTRICTA por nombres de roles autorizados
            $sql = "SELECT DISTINCT u.id, u.nombre, u.email, u.telefono
                    FROM usuarios u
                    JOIN usuarios_roles ur ON ur.id_usuario = u.id
                    JOIN roles r ON r.id = ur.id_rol
                    WHERE r.nombre_rol IN ('Proveedor', 'Proveedor CRM', 'Proveedor Mensajeria', 'Proveedor Mensajería')
                    AND u.activo = 1
                    ORDER BY u.nombre";

            $stmt = $db->prepare($sql);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            throw new Exception("Error al obtener los proveedores: " . $e->getMessage());
        }
    }

    public static function obtenerProveedoresPorCliente($idCliente)
    {
        try {
            $db = (new Conexion())->conectar();
            $sql = "SELECT DISTINCT u.id, u.nombre, u.email, u.telefono
                    FROM usuarios u
                    INNER JOIN pedidos p ON p.id_proveedor = u.id 
                    WHERE p.id_cliente = :idCliente 
                    AND u.activo = 1
                    ORDER BY u.nombre ASC";
            $stmt = $db->prepare($sql);
            $stmt->execute([':idCliente' => $idCliente]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error obtenerProveedoresPorCliente: ' . $e->getMessage());
            return [];
        }
    }

    public static function obtenerClientes()
    {
        try {
            $db = (new Conexion())->conectar();

            // Obtener usuarios con rol de Cliente (Comercios)
            // Lógica ESTRICTA por nombres de roles autorizados
            $sql = "SELECT DISTINCT u.id, u.nombre, u.email, u.telefono
                    FROM usuarios u
                    JOIN usuarios_roles ur ON ur.id_usuario = u.id
                    JOIN roles r ON r.id = ur.id_rol
                    WHERE r.nombre_rol IN ('Cliente', 'Cliente CRM')
                    AND u.activo = 1
                    ORDER BY u.nombre";

            $stmt = $db->prepare($sql);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            throw new Exception("Error al obtener los clientes: " . $e->getMessage());
        }
    }

    /**
     * Valida si un ID de usuario tiene rol de Proveedor.
     * @param int $idUsuario
     * @return bool
     */
    public static function esProveedor($idUsuario)
    {
        if (!$idUsuario || !is_numeric($idUsuario)) return false;
        try {
            $db = (new Conexion())->conectar();
            $sql = "SELECT COUNT(*) FROM usuarios_roles ur 
                    JOIN roles r ON ur.id_rol = r.id 
                    WHERE ur.id_usuario = :id 
                    AND r.nombre_rol IN ('Proveedor', 'Proveedor CRM', 'Proveedor Mensajeria', 'Proveedor Mensajería')";
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $idUsuario]);
            return $stmt->fetchColumn() > 0;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Valida si un ID de usuario tiene rol de Cliente.
     * @param int $idUsuario
     * @return bool
     */
    public static function esCliente($idUsuario)
    {
        if (!$idUsuario || !is_numeric($idUsuario)) return false;
        try {
            $db = (new Conexion())->conectar();
            $sql = "SELECT COUNT(*) FROM usuarios_roles ur 
                    JOIN roles r ON ur.id_rol = r.id 
                    WHERE ur.id_usuario = :id 
                    AND r.nombre_rol IN ('Cliente', 'Cliente CRM')";
            $stmt = $db->prepare($sql);
            $stmt->execute([':id' => $idUsuario]);
            return $stmt->fetchColumn() > 0;
        } catch (Exception $e) {
            return false;
        }
    }
    public static function obtenerMonedas()
    {
        return MonedaModel::listar();
    }

    public static function obtenerMonedaPorId($id)
    {
        return MonedaModel::obtenerPorId($id);
    }

    /**
     * Listar pedidos asignados a un usuario (seguimiento repartidor)
     * Por ahora usa id_vendedor como campo de asignación.
     */
    public static function listarPorUsuarioAsignado(int $userId)
    {
        try {
            $db = (new Conexion())->conectar();
            $sql = "SELECT 
                        p.id,
                        p.numero_orden,
                        p.destinatario,
                        p.telefono,
                        p.direccion,
                        ST_Y(p.coordenadas) AS latitud,
                        ST_X(p.coordenadas) AS longitud,
                        p.fecha_ingreso,
                        ep.nombre_estado
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                    WHERE p.id_vendedor = :uid
                    ORDER BY p.fecha_ingreso DESC";
            $stmt = $db->prepare($sql);
            $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Error al listar pedidos asignados: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }



    /* cambiar  estados en los datatable */

    /**
     * @param bool $skipAudit  Si true, omite el registro en auditoria_cambios.
     *                         Usar cuando el caller (ej: actualizarPedido) ya generó
     *                         un registro unificado para la misma acción.
     */
    public static function actualizarEstado($id_pedido, $estado, $observaciones = null, bool $skipAudit = false, $fecha_registro = null, $fecha_entrega = null)
    {
        try {
            $db = (new Conexion())->conectar();

            // Obtener estado anterior
            $stmtAnterior = $db->prepare("SELECT id_estado FROM pedidos WHERE id = :id");
            $stmtAnterior->execute([':id' => $id_pedido]);
            $estadoAnterior = $stmtAnterior->fetchColumn();

            if ($estadoAnterior !== false && !canTransitionFromDeliveredState((int)$estadoAnterior, (int)$estado)) {
                return ["success" => false, "message" => getDeliveredStateAdminOnlyMessage()];
            }

            // Construir UPDATE: agregar fecha_entrega si el estado es Reprogramado (4) y se proporcionó
            $ESTADO_REPROGRAMADO = 4;
            $actualizarFecha = ($estado == $ESTADO_REPROGRAMADO && !empty($fecha_entrega));

            $query = $actualizarFecha
                ? "UPDATE pedidos SET id_estado = :estado, fecha_entrega = :fecha_entrega WHERE id = :id_pedido"
                : "UPDATE pedidos SET id_estado = :estado WHERE id = :id_pedido";
            $stmt = $db->prepare($query);

            $stmt->bindParam(":estado", $estado, PDO::PARAM_INT);
            $stmt->bindParam(":id_pedido", $id_pedido, PDO::PARAM_INT);
            if ($actualizarFecha) {
                $stmt->bindParam(":fecha_entrega", $fecha_entrega);
            }

            try {
                $userId = self::resolveCurrentUserId();

                // Establecer variables de sesión MySQL ANTES del UPDATE
                // para que el trigger after_pedido_update_estado las use.
                // Esto evita la doble inserción en pedidos_historial_estados.
                $db->prepare("SET @current_user_id = :uid")->execute([':uid' => $userId]);
                $db->prepare("SET @current_observaciones = :obs")->execute([':obs' => $observaciones]);
                if ($fecha_registro) {
                    $db->prepare("SET @current_created_at = :cat")->execute([':cat' => $fecha_registro]);
                }

                $stmt->execute();
                $resultado = $stmt->rowCount() > 0;

                // El trigger after_pedido_update_estado ya insertó el historial de estados.
                // Solo registramos auditoría de cambios si fue solicitado.
                if ($resultado && !$skipAudit) {
                    AuditoriaModel::registrar(
                        'pedidos',
                        $id_pedido,
                        'actualizar',
                        $userId,
                        ['id_estado' => $estadoAnterior],
                        ['id_estado' => $estado]
                    );
                }

                return $resultado;
            } catch (PDOException $e) {
                return ["success" => false, "message" => "Error SQL: " . $e->getMessage()];
            }
        } catch (PDOException $e) {
            return ["success" => false, "message" => "Error SQL: " . $e->getMessage()];
        }
    }

    /**
     * Actualizar estado de pedido con restricciones según rol autenticado.
     *
     * Reglas por rol (ver config.php — IDs 4 y 5 intercambiados semánticamente):
     * - Admin (ROL_ADMIN=1): puede usar cualquier estado válido, incluso modificar pedidos entregados.
     * - Mensajería (ROL_CLIENTE=5): puede usar cualquier estado válido excepto modificar pedidos
     *   que ya estén en Entregado (3) o Entregado – liquidado (14).
     * - Cliente externo / ecommerce (ROL_PROVEEDOR=4): solo puede cambiar a
     *   Reprogramado (4), Rechazado (9) o Cancelado (17), y nunca modificar pedidos
     *   ya en estado terminal (Entregado=3, Entregado-liquidado=14 o Devuelto=7).
     *
     * @param int|null $id_pedido ID interno (opcional si se provee numero_orden)
     * @param int $id_cliente_auth ID del usuario autenticado
     * @param int $nuevo_estado ID del estado destino
     * @param string|null $motivo Observación / motivo del cambio
     * @param string|null $numero_orden Número de orden externo (opcional si se provee id_pedido)
     * @return array
     */
    public static function actualizarEstadoCliente($id_pedido, $id_cliente_auth, $nuevo_estado, $motivo = null, $numero_orden = null)
    {
        $ID_ENTREGADO    = 3;
        $ID_REPROGRAMADO = 4;
        $ID_DEVUELTO     = 7;
        $ID_RECHAZADO    = 9;
        $ID_CANCELADO    = 17;

        $userRole          = (int)($GLOBALS['API_USER_ROLE'] ?? 0);
        $isAdmin           = ($userRole === ROL_ADMIN);
        $isMensajeria      = ($userRole === ROL_CLIENTE);   // JWT rol=5 = mensajería/logística
        $isExternalCliente = ($userRole === ROL_PROVEEDOR); // JWT rol=4 = cliente externo (dueño del ecommerce)

        // 1. Validar estados permitidos según rol
        if (!$isAdmin && !$isMensajeria) {
            if ($isExternalCliente) {
                // Bloqueo explícito de estados exclusivos de mensajería
                if (in_array($nuevo_estado, [$ID_ENTREGADO, $ID_DEVUELTO], true)) {
                    return ["success" => false, "message" => "No puedes usar este estado.", "code" => 403];
                }
                // Lista blanca alineada con el portal web (controlador/pedido.php):
                // 4=Reprogramado, 9=Rechazado, 17=Cancelado
                $estadosPermitidosCliente = [$ID_REPROGRAMADO, $ID_RECHAZADO, $ID_CANCELADO];
                if (!in_array($nuevo_estado, $estadosPermitidosCliente, true)) {
                    return [
                        "success" => false,
                        "message" => "ERROR_PERMISOS",
                        "detail"  => "Tu rol solo puede cambiar pedidos a Reprogramado (4), Rechazado (9) o Cancelado (17).",
                        "code"    => 403
                    ];
                }
            } else {
                if (!in_array($nuevo_estado, [$ID_REPROGRAMADO, $ID_DEVUELTO], true)) {
                    return ["success" => false, "message" => "ERROR_PERMISOS", "detail" => "Tu rol solo puede reprogramar o devolver pedidos.", "code" => 403];
                }
            }
        }

        // 2. Validar motivo obligatorio para Devuelto
        if ($nuevo_estado == $ID_DEVUELTO && empty(trim((string)$motivo))) {
            return ["success" => false, "message" => "Es obligatorio indicar el motivo para una devolución.", "code" => 400];
        }

        if (!$id_pedido && !$numero_orden) {
            return ["success" => false, "message" => "Debe proporcionar id_pedido o numero_orden.", "code" => 400];
        }

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // 2b. Validar que el estado destino exista en estados_pedidos y obtener su nombre real
            $stmtEst = $db->prepare("SELECT nombre_estado FROM estados_pedidos WHERE id = :id LIMIT 1");
            $stmtEst->execute([':id' => $nuevo_estado]);
            $rowEst = $stmtEst->fetch(PDO::FETCH_ASSOC);
            if (!$rowEst) {
                $db->rollBack();
                return ["success" => false, "message" => "El estado con ID {$nuevo_estado} no existe.", "code" => 400];
            }
            $nombreEstado = $rowEst['nombre_estado'];

            // 3. Bloquear fila y cargar datos para validación
            if ($id_pedido) {
                $stmt = $db->prepare("SELECT id, numero_orden, id_estado, id_cliente, id_proveedor FROM pedidos WHERE id = :id FOR UPDATE");
                $stmt->execute([':id' => $id_pedido]);
            } else {
                // Si buscamos por numero_orden, filtramos por usuario para evitar colisiones entre clientes (salvo admin)
                if ($isAdmin) {
                    $stmt = $db->prepare("SELECT id, numero_orden, id_estado, id_cliente, id_proveedor FROM pedidos WHERE numero_orden = :num LIMIT 1 FOR UPDATE");
                    $stmt->execute([':num' => $numero_orden]);
                } else {
                    $stmt = $db->prepare("SELECT id, numero_orden, id_estado, id_cliente, id_proveedor FROM pedidos WHERE numero_orden = :num AND (id_cliente = :cli OR id_proveedor = :cli2) LIMIT 1 FOR UPDATE");
                    $stmt->execute([':num' => $numero_orden, ':cli' => $id_cliente_auth, ':cli2' => $id_cliente_auth]);
                }
            }

            $pedido = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$pedido) {
                $db->rollBack();
                return ["success" => false, "message" => "Pedido no encontrado o no pertenece a su cuenta.", "code" => 404];
            }

            $realPedidoId = (int)$pedido['id'];

            // 4. Validar pertenencia según Rol / Asignación
            $hasAccess = $isAdmin
                || ((int)$pedido['id_cliente'] === (int)$id_cliente_auth)
                || ((int)$pedido['id_proveedor'] === (int)$id_cliente_auth);

            if (!$hasAccess) {
                $db->rollBack();
                return ["success" => false, "message" => "ERROR_PERMISOS", "detail" => "No tienes permiso sobre este pedido.", "code" => 403];
            }

            // 5. Validar estado actual (bloquear cambios sobre pedidos entregados para todo no-Admin y devueltos para clientes)
            $estadoAnterior = (int)$pedido['id_estado'];

            if (!canTransitionFromDeliveredState($estadoAnterior, (int)$nuevo_estado, $userRole)) {
                $db->rollBack();
                return ["success" => false, "message" => getDeliveredStateAdminOnlyMessage(), "code" => 403];
            }

            if (!$isAdmin && $isExternalCliente && $estadoAnterior === $ID_DEVUELTO) {
                $db->rollBack();
                return ["success" => false, "message" => "No tienes permiso para cambiar este pedido.", "code" => 403];
            }

            // 6. Inyectar contexto para el trigger after_pedido_update_estado y ejecutar actualización.
            // El trigger escribe automáticamente en pedidos_historial_estados (evita doble inserción).
            $obsTexto = ($motivo !== null && trim($motivo) !== '')
                ? trim($motivo)
                : ($nuevo_estado === $ID_CANCELADO ? 'Cancelado vía API' : "Cambio a {$nombreEstado} vía API");

            $db->prepare("SET @current_user_id = :uid")->execute([':uid' => (int)$id_cliente_auth]);
            $db->prepare("SET @current_observaciones = :obs")->execute([':obs' => $obsTexto]);

            $upd = $db->prepare("UPDATE pedidos SET id_estado = :nuevo, updated_at = NOW() WHERE id = :id");
            $upd->execute([':nuevo' => $nuevo_estado, ':id' => $realPedidoId]);

            // 7. Registrar auditoría
            AuditoriaModel::registrar(
                'pedidos',
                $realPedidoId,
                'actualizar_estado_cliente',
                $id_cliente_auth,
                ['id_estado' => $estadoAnterior],
                ['id_estado' => $nuevo_estado, 'motivo' => $obsTexto]
            );

            $db->commit();
            return [
                "success" => true,
                "message" => "Estado actualizado a {$nombreEstado} correctamente.",
                "data"    => [
                    "id_pedido"    => $realPedidoId,
                    "numero_orden" => $pedido['numero_orden'] ?? $numero_orden,
                    "id_estado"    => $nuevo_estado,
                    "estado"       => $nombreEstado,
                    "motivo"       => $obsTexto
                ]
            ];
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            return ["success" => false, "message" => "Error en servidor: " . $e->getMessage(), "code" => 500];
        }
    }

    // =========================================================================
    // REPROGRAMAR PEDIDO — POST /api/pedidos/reprogramar
    // =========================================================================

    /**
     * Reprograma un pedido: cambia su estado al indicado (por defecto ID 4 = Reprogramado),
     * actualiza la fecha de entrega y registra el historial.
     *
     * @param string   $numeroOrden   Número de orden externo
     * @param int      $actorUserId   ID del usuario autenticado
     * @param int      $actorUserRole Rol del usuario autenticado
     * @param string   $fechaEntrega  Nueva fecha de entrega (YYYY-MM-DD)
     * @param int      $idEstado      Estado destino (default: 4 = Reprogramado)
     * @param string|null $motivo     Razón de la reprogramación (opcional)
     * @param int|null $idCliente     ID del cliente a asignar al pedido (opcional)
     * @return array   ['success' => bool, 'message' => string, 'code' => int]
     */
    public static function reprogramarPedido(
        string  $numeroOrden,
        int     $actorUserId,
        int     $actorUserRole,
        ?string $fechaEntrega,
        int     $idEstado = 4,
        ?string $motivo = null,
        ?int    $idCliente = null
    ): array {
        $ID_ENTREGADO = 3;

        $isAdmin = ($actorUserRole === (defined('ROL_ADMIN') ? ROL_ADMIN : 1));

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // 0. Validar que el id_estado exista en la tabla estados_pedidos y obtener su nombre
            $stmtEstado = $db->prepare('SELECT nombre_estado FROM estados_pedidos WHERE id = :id LIMIT 1');
            $stmtEstado->execute([':id' => $idEstado]);
            $rowEstado = $stmtEstado->fetch(PDO::FETCH_ASSOC);
            if (!$rowEstado) {
                $db->rollBack();
                return ['success' => false, 'message' => "El estado con ID {$idEstado} no existe.", 'code' => 400];
            }
            $nombreEstado = $rowEstado['nombre_estado'];

            // 1. Bloquear y cargar el pedido
            if ($isAdmin) {
                $stmt = $db->prepare(
                    'SELECT id, id_estado, id_cliente, id_proveedor
                     FROM pedidos
                     WHERE numero_orden = :num
                     LIMIT 1
                     FOR UPDATE'
                );
                $stmt->execute([':num' => $numeroOrden]);
            } else {
                // Usuarios no-admin solo acceden a pedidos donde son cliente o proveedor
                $stmt = $db->prepare(
                    'SELECT id, id_estado, id_cliente, id_proveedor
                     FROM pedidos
                     WHERE numero_orden = :num
                       AND (id_cliente = :uid OR id_proveedor = :uid2)
                     LIMIT 1
                     FOR UPDATE'
                );
                $stmt->execute([':num' => $numeroOrden, ':uid' => $actorUserId, ':uid2' => $actorUserId]);
            }

            $pedido = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$pedido) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Pedido no encontrado o no pertenece a su cuenta.', 'code' => 404];
            }

            $pedidoId      = (int)$pedido['id'];
            $estadoActual  = (int)$pedido['id_estado'];

            // 2. Validar estado actual y destino según rol
            // NOTA: En config.php los nombres están intercambiados:
            //   ROL_PROVEEDOR=4 → cliente externo (dueño del ecommerce) → RESTRINGIDO
            //   ROL_CLIENTE=5   → mensajería/logística                   → solo restringido si ya está entregado
            $ID_DEVUELTO  = 7;
            $isExternalCliente = ($actorUserRole === ROL_PROVEEDOR); // JWT rol=4 = cliente externo
            $isMensajeria      = ($actorUserRole === ROL_CLIENTE);   // JWT rol=5 = mensajería

            // Regla global: una vez entregado (3 o 14), solo Admin puede cambiar a otro estado.
            if (!canTransitionFromDeliveredState($estadoActual, $idEstado, $actorUserRole)) {
                $db->rollBack();
                return ['success' => false, 'message' => getDeliveredStateAdminOnlyMessage(), 'code' => 403];
            }

            // Bloquear si el pedido ya está en estado Devuelto (7) para roles no-admin y no-mensajería.
            if (!$isAdmin && !$isMensajeria && $estadoActual === $ID_DEVUELTO) {
                $db->rollBack();
                return ['success' => false, 'message' => 'No tienes permiso para cambiar este pedido.', 'code' => 403];
            }

            // Cliente externo NO puede usar Entregado (3) ni Devuelto (7) como estado destino.
            if ($isExternalCliente && in_array($idEstado, [$ID_ENTREGADO, $ID_DEVUELTO], true)) {
                $db->rollBack();
                return ['success' => false, 'message' => 'No puedes usar este estado.', 'code' => 403];
            }

            // 3. Inyectar contexto para el trigger after_pedido_update_estado.
            // El trigger usa @current_user_id y @current_observaciones para generar
            // el registro en pedidos_historial_estados. Al setearlo aquí evitamos
            // un INSERT manual duplicado (el trigger es la única fuente de verdad).
            $obsTexto = $motivo ?? 'Reprogramado vía API';
            $db->exec("SET @current_user_id = {$actorUserId}, @current_observaciones = " .
                $db->quote($obsTexto));

            // 4. Actualizar estado (y opcionalmente fecha_entrega e id_cliente) en una sola query.
            // El trigger se dispara aquí y escribe el historial automáticamente.
            $setClauses = ['id_estado = :nuevo_estado', 'updated_at = NOW()'];
            $updParams  = [':nuevo_estado' => $idEstado, ':id' => $pedidoId];

            if ($fechaEntrega !== null) {
                $setClauses[]               = 'fecha_entrega = :fecha_entrega';
                $updParams[':fecha_entrega'] = $fechaEntrega;
            }
            if ($idCliente !== null) {
                $setClauses[]             = 'id_cliente = :id_cliente';
                $updParams[':id_cliente'] = $idCliente;
            }

            $upd = $db->prepare('UPDATE pedidos SET ' . implode(', ', $setClauses) . ' WHERE id = :id');
            $upd->execute($updParams);
            // (sin INSERT manual — el trigger ya insertó en pedidos_historial_estados)

            // 5. Auditoría
            try {
                $nuevosDatos = ['id_estado' => $idEstado, 'fecha_entrega' => $fechaEntrega, 'motivo' => $motivo];
                if ($idCliente !== null) {
                    $nuevosDatos['id_cliente'] = $idCliente;
                }
                AuditoriaModel::registrar(
                    'pedidos',
                    $pedidoId,
                    'reprogramar',
                    $actorUserId,
                    ['id_estado' => $estadoActual, 'fecha_entrega' => null],
                    $nuevosDatos
                );
            } catch (Exception $eAudit) {
                error_log('[reprogramarPedido] Error auditoría: ' . $eAudit->getMessage());
            }

            $db->commit();
            return ['success' => true, 'message' => 'OK', 'nombre_estado' => $nombreEstado, 'code' => 200];
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[reprogramarPedido] ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error interno al reprogramar el pedido.', 'code' => 500];
        }
    }

    /**
     * Agrega un comentario al seguimiento (pedidos_historial_estados) SIN modificar
     * el estado actual del pedido ni disparar el trigger de cambio de estado.
     *
     * @param int|null    $idPedido
     * @param string|null $numeroOrden
     * @param int         $actorUserId
     * @param int         $actorUserRole
     * @param string      $comentario
     * @param string|null $ipAddress
     * @return array
     */
    public static function agregarComentarioTracking(
        ?int $idPedido,
        ?string $numeroOrden,
        int $actorUserId,
        int $actorUserRole,
        string $comentario,
        ?string $ipAddress = null
    ): array {
        $isAdmin = ($actorUserRole === (defined('ROL_ADMIN') ? ROL_ADMIN : 1));

        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // 1. Bloquear fila y cargar el pedido
            if ($idPedido !== null && $idPedido > 0) {
                $stmt = $db->prepare(
                    'SELECT id, numero_orden, id_estado, id_cliente, id_proveedor
                     FROM pedidos
                     WHERE id = :id
                     LIMIT 1
                     FOR UPDATE'
                );
                $stmt->execute([':id' => $idPedido]);
                $pedido = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$pedido) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Pedido no encontrado.', 'code' => 404];
                }

                if (!$isAdmin && (int)$pedido['id_cliente'] !== $actorUserId && (int)$pedido['id_proveedor'] !== $actorUserId) {
                    $db->rollBack();
                    return [
                        'success' => false,
                        'message' => 'ERROR_PERMISOS',
                        'detail'  => 'No tienes permiso sobre este pedido.',
                        'code'    => 403,
                    ];
                }
            } else {
                $numTrim = trim((string)$numeroOrden);
                if ($numTrim === '') {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Debe proporcionar id_pedido o numero_orden.', 'code' => 400];
                }

                if ($isAdmin) {
                    $stmt = $db->prepare(
                        'SELECT id, numero_orden, id_estado, id_cliente, id_proveedor
                         FROM pedidos
                         WHERE numero_orden = :num
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $stmt->execute([':num' => $numTrim]);
                } else {
                    $stmt = $db->prepare(
                        'SELECT id, numero_orden, id_estado, id_cliente, id_proveedor
                         FROM pedidos
                         WHERE numero_orden = :num
                           AND (id_cliente = :uid OR id_proveedor = :uid2)
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $stmt->execute([':num' => $numTrim, ':uid' => $actorUserId, ':uid2' => $actorUserId]);
                }

                $pedido = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$pedido) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Pedido no encontrado o no pertenece a su cuenta.', 'code' => 404];
                }
            }

            $realPedidoId = (int)$pedido['id'];
            $estadoActual = (int)$pedido['id_estado'];
            if ($estadoActual <= 0) {
                $db->rollBack();
                return ['success' => false, 'message' => 'El pedido no tiene un estado válido asignado.', 'code' => 400];
            }

            // 2. Obtener nombre del estado actual
            $stmtEst = $db->prepare('SELECT nombre_estado FROM estados_pedidos WHERE id = :id LIMIT 1');
            $stmtEst->execute([':id' => $estadoActual]);
            $nombreEstado = $stmtEst->fetchColumn() ?: 'Sin estado';

            // 3. Insertar en pedidos_historial_estados manteniendo el mismo estado (sin cambio de estado)
            $insHist = $db->prepare(
                'INSERT INTO pedidos_historial_estados
                 (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, ip_address, created_at)
                 VALUES (:id_pedido, :ant, :nuevo, :user, :obs, :ip, NOW())'
            );
            $insHist->execute([
                ':id_pedido' => $realPedidoId,
                ':ant'       => $estadoActual,
                ':nuevo'     => $estadoActual,
                ':user'      => $actorUserId,
                ':obs'       => $comentario,
                ':ip'        => $ipAddress,
            ]);
            $historialId = (int)$db->lastInsertId();

            $stmtFecha = $db->prepare('SELECT created_at FROM pedidos_historial_estados WHERE id = :hid LIMIT 1');
            $stmtFecha->execute([':hid' => $historialId]);
            $createdAt = $stmtFecha->fetchColumn() ?: date('Y-m-d H:i:s');

            // 4. Actualizar únicamente updated_at para consultas delta (NO modifica id_estado -> no dispara trigger)
            $updPedido = $db->prepare('UPDATE pedidos SET updated_at = NOW() WHERE id = :id');
            $updPedido->execute([':id' => $realPedidoId]);

            // 5. Obtener nombre del usuario actor
            $stmtUser = $db->prepare('SELECT nombre FROM usuarios WHERE id = :id LIMIT 1');
            $stmtUser->execute([':id' => $actorUserId]);
            $actorNombre = $stmtUser->fetchColumn() ?: ('Usuario #' . $actorUserId);

            // 6. Registrar auditoría
            try {
                AuditoriaModel::registrar(
                    'pedidos',
                    $realPedidoId,
                    'actualizar',
                    $actorUserId,
                    null,
                    [
                        'tipo'             => 'comentario',
                        'comentario'       => $comentario,
                        'observaciones'    => $comentario,
                        'id_estado_actual' => $estadoActual,
                        'estado_actual'    => $nombreEstado,
                    ],
                    $db
                );
            } catch (Exception $eAudit) {
                error_log('[agregarComentarioTracking] Error auditoría: ' . $eAudit->getMessage());
            }

            $db->commit();

            // 7. Notificación logística (best-effort)
            try {
                require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';
                LogisticaNotifHelper::notificarPedido($realPedidoId, LogisticaNotifHelper::ACCION_COMENTARIO, $comentario);
            } catch (Throwable $eNotif) {
                error_log('[agregarComentarioTracking] Error notificación: ' . $eNotif->getMessage());
            }

            return [
                'success' => true,
                'code'    => 200,
                'data'    => [
                    'id_historial'  => $historialId,
                    'id_pedido'     => $realPedidoId,
                    'numero_orden'  => (string)$pedido['numero_orden'],
                    'id_estado'     => $estadoActual,
                    'estado'        => $nombreEstado,
                    'comentario'    => $comentario,
                    'realizado_por' => $actorNombre,
                    'created_at'    => $createdAt,
                ],
            ];
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[agregarComentarioTracking] ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error interno al registrar el comentario.', 'code' => 500];
        }
    }

    /**
     * Obtener el historial de cambios de estado de un pedido
     * @param int $id_pedido
     * @return array
     */
    public static function obtenerHistorialEstados($id_pedido)
    {
        $db = (new Conexion())->conectar();
        $query = "SELECT h.*, 
                         u.nombre as usuario_nombre, 
                         e.nombre_estado as estado_nombre,
                         e_ant.nombre_estado as estado_anterior_nombre
                  FROM pedidos_historial_estados h
                  LEFT JOIN usuarios u ON h.id_usuario = u.id
                  LEFT JOIN estados_pedidos e ON h.id_estado_nuevo = e.id
                  LEFT JOIN estados_pedidos e_ant ON h.id_estado_anterior = e_ant.id
                  WHERE h.id_pedido = :id_pedido
                  ORDER BY h.created_at DESC";

        $stmt = $db->prepare($query);
        $stmt->execute([':id_pedido' => $id_pedido]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Obtener el estado actual de los pedidos con filtros y paginación.
     *
     * @param array $filtros {
     *   numero_orden?: string,   Número de orden exacto
     *   id_estado?: int,         Filtrar por estado actual
     *   id_usuario_pertenencia?: int, Restringe a pedidos donde el usuario es cliente O proveedor
     *   id_cliente?: int,        (Admin) Filtrar por cliente exacto
     *   id_proveedor?: int,      (Admin) Filtrar por proveedor exacto
     *   fecha_desde?: string,    Fecha ingreso desde (Y-m-d)
     *   fecha_hasta?: string,    Fecha ingreso hasta (Y-m-d)
     * }
     * @param int $page  Página actual (1-indexed)
     * @param int $limit Registros por página (máx 100)
     * @return array { data: array, pagination: array }
     */
    public static function obtenerEstadoActualPedidos(array $filtros = [], int $page = 1, int $limit = 20): array
    {
        $db = (new Conexion())->conectar();

        $where  = [];
        $params = [];

        if (!empty($filtros['numero_orden'])) {
            $where[]  = 'p.numero_orden = :numero_orden';
            $params[':numero_orden'] = trim($filtros['numero_orden']);
        }

        if (!empty($filtros['id_estado']) && is_numeric($filtros['id_estado'])) {
            $where[]  = 'p.id_estado = :id_estado';
            $params[':id_estado'] = (int)$filtros['id_estado'];
        }

        // Restricción de pertenencia: el usuario es cliente O proveedor del pedido
        if (!empty($filtros['id_usuario_pertenencia'])) {
            $where[]  = '(p.id_cliente = :pertenencia_1 OR p.id_proveedor = :pertenencia_2)';
            $params[':pertenencia_1'] = (int)$filtros['id_usuario_pertenencia'];
            $params[':pertenencia_2'] = (int)$filtros['id_usuario_pertenencia'];
        }

        if (!empty($filtros['id_cliente']) && is_numeric($filtros['id_cliente'])) {
            $where[]  = 'p.id_cliente = :id_cliente';
            $params[':id_cliente'] = (int)$filtros['id_cliente'];
        }

        if (!empty($filtros['id_proveedor']) && is_numeric($filtros['id_proveedor'])) {
            $where[]  = 'p.id_proveedor = :id_proveedor';
            $params[':id_proveedor'] = (int)$filtros['id_proveedor'];
        }

        if (!empty($filtros['fecha_desde'])) {
            $where[]  = 'DATE(p.fecha_ingreso) >= :fecha_desde';
            $params[':fecha_desde'] = $filtros['fecha_desde'];
        }

        if (!empty($filtros['fecha_hasta'])) {
            $where[]  = 'DATE(p.fecha_ingreso) <= :fecha_hasta';
            $params[':fecha_hasta'] = $filtros['fecha_hasta'];
        }

        if (!empty($filtros['fecha_actualizacion_desde'])) {
            $where[]  = 'p.updated_at >= :fecha_actualizacion_desde';
            $params[':fecha_actualizacion_desde'] = $filtros['fecha_actualizacion_desde'];
        }

        if (!empty($filtros['fecha_actualizacion_hasta'])) {
            $where[]  = 'p.updated_at <= :fecha_actualizacion_hasta';
            $params[':fecha_actualizacion_hasta'] = $filtros['fecha_actualizacion_hasta'];
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        // Contar total
        $countStmt = $db->prepare("SELECT COUNT(*) FROM pedidos p $whereClause");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $limit      = max(1, min(100, $limit));
        $page       = max(1, $page);
        $totalPages = $total > 0 ? (int)ceil($total / $limit) : 1;
        $offset     = ($page - 1) * $limit;

        $sql = "SELECT
                    p.id,
                    p.numero_orden,
                    p.destinatario,
                    p.id_estado,
                    ep.nombre_estado  AS estado_actual,
                    h_last.observaciones AS observacion_estado,
                    h_last.created_at AS fecha_observacion_estado,
                    u_last.nombre AS observacion_por,
                    p.fecha_ingreso,
                    p.numero_traking,
                    p.updated_at      AS fecha_actualizacion
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                LEFT JOIN (
                    SELECT h1.id_pedido, h1.observaciones, h1.created_at, h1.id_usuario
                    FROM pedidos_historial_estados h1
                    INNER JOIN (
                        SELECT id_pedido, MAX(id) AS max_id
                        FROM pedidos_historial_estados
                        GROUP BY id_pedido
                    ) hm ON hm.id_pedido = h1.id_pedido AND hm.max_id = h1.id
                ) h_last ON h_last.id_pedido = p.id
                LEFT JOIN usuarios u_last ON u_last.id = h_last.id_usuario
                $whereClause
                ORDER BY p.fecha_ingreso DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $db->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'pagination' => [
                'total'        => $total,
                'per_page'     => $limit,
                'current_page' => $page,
                'total_pages'  => $totalPages,
                'has_next'     => $page < $totalPages,
                'has_prev'     => $page > 1,
            ]
        ];
    }

    /**
     * Obtener pedidos en estado Reprogramado con la nueva fecha de entrega.
     *
     * Diseñado para el endpoint estándar /api/pedidos/reprogramaciones.
     * Incluye: numero_orden, destinatario, dirección, fecha_entrega,
     * motivo del cambio y quién lo reprogramó.
     *
     * @param array $filtros {
     *   numero_orden?:           string  Filtrar por número de orden exacto
     *   id_usuario_pertenencia?: int     Solo pedidos del cliente o proveedor con este ID
     *   fecha_desde?:            string  Fecha del cambio a Reprogramado desde (Y-m-d)
     *   fecha_hasta?:            string  Fecha del cambio a Reprogramado hasta (Y-m-d)
     * }
     * @param int $page  Página actual (1-indexed)
     * @param int $limit Registros por página (máx 100)
     * @return array { data: array, pagination: array }
     */
    public static function obtenerReprogramaciones(array $filtros = [], int $page = 1, int $limit = 20): array
    {
        $db = (new Conexion())->conectar();

        $where  = ['p.id_estado = 4'];   // 4 = Reprogramado (fijo)
        $params = [];

        // Restricción de pertenencia (cliente autenticado no-admin)
        if (!empty($filtros['id_usuario_pertenencia'])) {
            $where[] = '(p.id_cliente = :pertenencia_1 OR p.id_proveedor = :pertenencia_2)';
            $params[':pertenencia_1'] = (int)$filtros['id_usuario_pertenencia'];
            $params[':pertenencia_2'] = (int)$filtros['id_usuario_pertenencia'];
        }

        if (!empty($filtros['numero_orden'])) {
            $where[] = 'p.numero_orden = :numero_orden';
            $params[':numero_orden'] = trim($filtros['numero_orden']);
        }

        // Filtro por fecha en que ocurrió el cambio a Reprogramado (historial)
        if (!empty($filtros['fecha_desde'])) {
            $where[] = 'h_rep.created_at >= :fecha_desde';
            $params[':fecha_desde'] = $filtros['fecha_desde'] . ' 00:00:00';
        }

        if (!empty($filtros['fecha_hasta'])) {
            $where[] = 'h_rep.created_at <= :fecha_hasta';
            $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        // ── Subconsulta: último registro de historial donde el estado nuevo = 4 (Reprogramado)
        $subHistorial = "
            SELECT h1.id_pedido,
                   h1.observaciones  AS motivo,
                   h1.created_at     AS fecha_reprogramacion,
                   h1.id_usuario     AS id_usuario_reprogramacion
            FROM pedidos_historial_estados h1
            INNER JOIN (
                SELECT id_pedido, MAX(id) AS max_id
                FROM pedidos_historial_estados
                WHERE id_estado_nuevo = 4
                GROUP BY id_pedido
            ) hm ON hm.id_pedido = h1.id_pedido AND hm.max_id = h1.id
        ";

        // ── Conteo total
        $countSql = "
            SELECT COUNT(*)
            FROM pedidos p
            LEFT JOIN ($subHistorial) h_rep ON h_rep.id_pedido = p.id
            $whereClause
        ";
        $countStmt = $db->prepare($countSql);
        foreach ($params as $key => $val) {
            $countStmt->bindValue($key, $val);
        }
        $countStmt->execute();
        $total = (int)$countStmt->fetchColumn();

        $limit      = max(1, min(100, $limit));
        $page       = max(1, $page);
        $totalPages = $total > 0 ? (int)ceil($total / $limit) : 1;
        $offset     = ($page - 1) * $limit;

        // ── Consulta de datos
        $sql = "
            SELECT
                p.numero_orden,
                p.destinatario,
                p.direccion,
                ep.nombre_estado           AS estado_actual,
                p.fecha_entrega,
                h_rep.motivo,
                u_rep.nombre               AS reprogramado_por,
                h_rep.fecha_reprogramacion
            FROM pedidos p
            LEFT JOIN estados_pedidos ep       ON ep.id = p.id_estado
            LEFT JOIN ($subHistorial) h_rep    ON h_rep.id_pedido = p.id
            LEFT JOIN usuarios u_rep           ON u_rep.id = h_rep.id_usuario_reprogramacion
            $whereClause
            ORDER BY h_rep.fecha_reprogramacion DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $db->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'pagination' => [
                'total'        => $total,
                'per_page'     => $limit,
                'current_page' => $page,
                'total_pages'  => $totalPages,
                'has_next'     => $page < $totalPages,
                'has_prev'     => $page > 1,
            ],
        ];
    }

    /**
     * Obtener historial de cambios de estado con filtros avanzados y paginación.
     *
     * @param array $filtros {
     *   numero_orden?: string,      Número de orden del pedido
     *   id_pedido?: int,            ID interno del pedido
     *   id_estado_anterior?: int,   Filtrar por estado anterior específico
     *   id_estado_nuevo?: int,      Filtrar por estado nuevo específico
     *   id_estados?: int[],         Filtrar por cualquiera de estos estados (anterior o nuevo)
     *   fecha_desde?: string,       Rango inicio del cambio (Y-m-d)
     *   fecha_hasta?: string,       Rango fin del cambio (Y-m-d)
     *   id_usuario?: int,           Filtrar por quien realizó el cambio
     * }
     * @param int $page  Página actual (1-indexed)
     * @param int $limit Registros por página (máx 100)
     * @return array { data: array, pagination: array }
     */
    public static function obtenerHistorialEstadosFiltrado(array $filtros = [], int $page = 1, int $limit = 20): array
    {
        $db = (new Conexion())->conectar();

        $where  = [];
        $params = [];
        $joins  = "";

        // --- Filtro por Pedido (Número, ID, Cliente, Proveedor o Pertenencia) requiere JOIN con tabla pedidos ---
        if (!empty($filtros['numero_orden']) || !empty($filtros['id_cliente']) || !empty($filtros['id_proveedor']) || !empty($filtros['id_pedido']) || !empty($filtros['id_usuario_pertenencia'])) {
            $joins .= " INNER JOIN pedidos p ON p.id = h.id_pedido ";

            if (!empty($filtros['numero_orden'])) {
                $where[] = "p.numero_orden = :numero_orden";
                $params[':numero_orden'] = trim($filtros['numero_orden']);
            }
            if (!empty($filtros['id_pedido'])) {
                $where[] = "h.id_pedido = :id_pedido";
                $params[':id_pedido'] = (int)$filtros['id_pedido'];
            }
            if (!empty($filtros['id_cliente'])) {
                $where[] = "p.id_cliente = :id_cliente";
                $params[':id_cliente'] = (int)$filtros['id_cliente'];
            }
            if (!empty($filtros['id_proveedor'])) {
                $where[] = "p.id_proveedor = :id_proveedor";
                $params[':id_proveedor'] = (int)$filtros['id_proveedor'];
            }
            if (!empty($filtros['id_usuario_pertenencia'])) {
                $where[] = "(p.id_cliente = :id_pertenencia_1 OR p.id_proveedor = :id_pertenencia_2)";
                $params[':id_pertenencia_1'] = (int)$filtros['id_usuario_pertenencia'];
                $params[':id_pertenencia_2'] = (int)$filtros['id_usuario_pertenencia'];
            }
        }

        // --- Filtros Directos en Historial ---
        if (!empty($filtros['fecha_desde'])) {
            $where[] = "h.created_at >= :fecha_desde";
            $params[':fecha_desde'] = $filtros['fecha_desde'] . " 00:00:00";
        }
        if (!empty($filtros['fecha_hasta'])) {
            $where[] = "h.created_at <= :fecha_hasta";
            $params[':fecha_hasta'] = $filtros['fecha_hasta'] . " 23:59:59";
        }
        if (!empty($filtros['fecha_actualizacion_desde'])) {
            $where[] = "h.created_at >= :fecha_act_desde";
            $params[':fecha_act_desde'] = $filtros['fecha_actualizacion_desde'];
        }
        if (!empty($filtros['fecha_actualizacion_hasta'])) {
            $where[] = "h.created_at <= :fecha_act_hasta";
            $params[':fecha_act_hasta'] = $filtros['fecha_actualizacion_hasta'];
        }
        if (!empty($filtros['id_usuario'])) {
            $where[] = "h.id_usuario = :id_usuario";
            $params[':id_usuario'] = (int)$filtros['id_usuario'];
        }

        $whereSql = !empty($where) ? " WHERE " . implode(" AND ", $where) : "";

        // --- 1. Conteo Total (Paginación) ---
        // Usar los mismos joins y where para el conteo que para la consulta
        $countSql = "SELECT COUNT(*) FROM pedidos_historial_estados h $joins $whereSql";
        $stmtCount = $db->prepare($countSql);
        foreach ($params as $key => $val) {
            $stmtCount->bindValue($key, $val);
        }
        $stmtCount->execute();
        $total = (int)$stmtCount->fetchColumn();

        // --- 2. Cálculo de Paginación ---
        $limit = max(1, min(100, $limit));
        $page = max(1, $page);
        $totalPages = $total > 0 ? (int)ceil($total / $limit) : 1;
        $offset = ($page - 1) * $limit;

        // --- 3. Consulta de Datos ---
        // Aseguramos que $joins esté presente si se usa en $whereSql
        $sql = "SELECT 
                    h.id, h.id_pedido, p.numero_orden, p.numero_traking,
                    h.id_estado_anterior, e_ant.nombre_estado AS estado_anterior,
                    h.id_estado_nuevo,    e_nvo.nombre_estado AS estado_nuevo,
                    h.observaciones AS comentario,
                    h.id_usuario, u.nombre AS realizado_por,
                    h.created_at AS fecha_cambio
                FROM pedidos_historial_estados h
                INNER JOIN pedidos p ON p.id = h.id_pedido
                LEFT JOIN estados_pedidos e_ant ON e_ant.id = h.id_estado_anterior
                LEFT JOIN estados_pedidos e_nvo ON e_nvo.id = h.id_estado_nuevo
                LEFT JOIN usuarios u ON u.id = h.id_usuario
                $whereSql
                ORDER BY h.created_at DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $db->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // ── Fallback: si no hay historial pero sí hay filtro de pedido concreto,
        //    devolver el estado actual del pedido como entrada sintética "Estado inicial"
        if ($total === 0 && (!empty($filtros['numero_orden']) || !empty($filtros['id_pedido']))) {
            try {
                // Re-usar filtros de seguridad en el fallback
                $fallbackWhere = [];
                $fallbackParams = [];

                if (!empty($filtros['numero_orden'])) {
                    $fallbackWhere[] = "p.numero_orden = :f_numero_orden";
                    $fallbackParams[':f_numero_orden'] = $filtros['numero_orden'];
                }
                if (!empty($filtros['id_pedido'])) {
                    $fallbackWhere[] = "p.id = :f_id_pedido";
                    $fallbackParams[':f_id_pedido'] = (int)$filtros['id_pedido'];
                }
                if (!empty($filtros['id_cliente'])) {
                    $fallbackWhere[] = "p.id_cliente = :f_id_cliente";
                    $fallbackParams[':f_id_cliente'] = (int)$filtros['id_cliente'];
                }
                if (!empty($filtros['id_proveedor'])) {
                    $fallbackWhere[] = "p.id_proveedor = :f_id_proveedor";
                    $fallbackParams[':f_id_proveedor'] = (int)$filtros['id_proveedor'];
                }
                if (!empty($filtros['id_usuario_pertenencia'])) {
                    $fallbackWhere[] = "(p.id_cliente = :f_id_pertenencia_1 OR p.id_proveedor = :f_id_pertenencia_2)";
                    $fallbackParams[':f_id_pertenencia_1'] = (int)$filtros['id_usuario_pertenencia'];
                    $fallbackParams[':f_id_pertenencia_2'] = (int)$filtros['id_usuario_pertenencia'];
                }

                $fallbackWhereSql = " WHERE " . implode(" AND ", $fallbackWhere);
                $fallbackStmt = $db->prepare(
                    "SELECT p.id, p.numero_orden, p.id_estado, p.fecha_ingreso,
                            ep.nombre_estado
                     FROM pedidos p
                     LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                     $fallbackWhereSql
                     LIMIT 1"
                );
                $fallbackStmt->execute($fallbackParams);

                $pedido = $fallbackStmt->fetch(PDO::FETCH_ASSOC);

                if ($pedido) {
                    $data = [[
                        'id'                 => null,
                        'id_pedido'          => (int)$pedido['id'],
                        'numero_orden'       => $pedido['numero_orden'],
                        'id_estado_anterior' => null,
                        'estado_anterior'    => null,
                        'id_estado_nuevo'    => $pedido['id_estado'] ? (int)$pedido['id_estado'] : null,
                        'estado_nuevo'       => $pedido['nombre_estado'] ?? 'Sin estado',
                        'comentario'         => 'Estado inicial del pedido',
                        'id_usuario'         => null,
                        'realizado_por'      => 'Sistema',
                        'fecha_cambio'       => $pedido['fecha_ingreso'],
                    ]];
                    $total      = 1;
                    $totalPages = 1;
                }
            } catch (\Throwable $e) {
                error_log('[obtenerHistorialEstadosFiltrado] Fallback error: ' . $e->getMessage());
            }
        }

        return [
            'success'   => true,
            'data'      => $data,
            'pagination' => [
                'total'        => $total,
                'per_page'     => $limit,
                'current_page' => $page,
                'total_pages'  => $totalPages
            ]
        ];
    }

    /**
     * Helper para resolver el ID de usuario actual desde sesión o API global
     */
    public static function resolveCurrentUserId()
    {
        if (isset($GLOBALS['API_USER_ID']) && is_numeric($GLOBALS['API_USER_ID'])) {
            return (int)$GLOBALS['API_USER_ID'];
        }

        if (session_status() === PHP_SESSION_NONE) {
            // Intentar iniciar sesión si no está iniciada, pero con cuidado de no romper headers
            // @ es para silenciar warning si ya se enviaron headers
            @session_start();
        }

        if (isset($_SESSION['user_id'])) return (int)$_SESSION['user_id'];
        if (isset($_SESSION['ID_Usuario'])) return (int)$_SESSION['ID_Usuario'];

        // Fallback: si no hay usuario, retornar 1 (Admin) o 0 (Sistema)
        // Retornar 1 es arriesgado si no es Admin. Mejor intentar obtener de global
        return 1;
    }

    /**
     * Obtener ventas diarias del mes actual.
     *
     * @return array Array de objetos con fecha y total.
     */
    public static function obtenerVentasMesActual()
    {
        try {
            $db = (new Conexion())->conectar();
            // Verificar si existe la columna precio_local, si no usar 0
            if (!self::tableHasColumn($db, 'pedidos', 'precio_local')) {
                return [];
            }

            $query = "
                SELECT 
                    DATE(fecha_ingreso) as fecha, 
                    SUM(precio_local) as total 
                FROM pedidos 
                WHERE MONTH(fecha_ingreso) = MONTH(CURRENT_DATE()) 
                  AND YEAR(fecha_ingreso) = YEAR(CURRENT_DATE()) 
                GROUP BY DATE(fecha_ingreso) 
                ORDER BY fecha ASC
            ";
            $stmt = $db->prepare($query);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * Obtener ID de estado por nombre.
     * @param string $nombre
     * @return int|null
     */
    public static function obtenerIdEstadoPorNombre($nombre)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT id FROM estados_pedidos WHERE nombre_estado = :nombre");
            $stmt->bindValue(':nombre', $nombre, PDO::PARAM_STR);
            $stmt->execute();
            $res = $stmt->fetch(PDO::FETCH_ASSOC);
            return $res ? (int)$res['id'] : null;
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Obtener ventas comparativas (Período Actual vs Período Anterior de igual duración).
     * Filtra por estado 'Entregado' si existe, sino cuenta todo.
     * @param int|null $proveedorId Si se proporciona, filtra por proveedor
     * @param string|null $fechaDesde Fecha inicio (YYYY-MM-DD). Si es null, usa primer día del mes actual
     * @param string|null $fechaHasta Fecha fin (YYYY-MM-DD). Si es null, usa último día del mes actual
     */
    public static function obtenerVentasComparativa($proveedorId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();
            if (!self::tableHasColumn($db, 'pedidos', 'precio_local')) return [];

            // Establecer fechas por defecto si no se proporcionan
            if ($fechaDesde === null) {
                $fechaDesde = date('Y-m-01');
            }
            if ($fechaHasta === null) {
                $fechaHasta = date('Y-m-t');
            }

            // Calcular período anterior de igual duración
            $desde = new DateTime($fechaDesde);
            $hasta = new DateTime($fechaHasta);
            $dias = $desde->diff($hasta)->days + 1; // +1 para incluir ambos días

            $fechaDesdeAnterior = (clone $desde)->modify("-{$dias} days")->format('Y-m-d');
            $fechaHastaAnterior = (clone $desde)->modify('-1 day')->format('Y-m-d');

            $idEntregado = self::obtenerIdEstadoPorNombre('Entregado');
            $condicionEstado = "";
            if ($idEntregado) {
                $condicionEstado = " AND id_estado = $idEntregado ";
            }

            // Filtro por proveedor si se proporciona
            $condicionProveedor = "";
            if ($proveedorId !== null) {
                $condicionProveedor = " AND id_proveedor = " . (int)$proveedorId;
            }

            // Período Actual
            $queryActual = "
                SELECT DATE(fecha_ingreso) as fecha, SUM(precio_local) as total 
                FROM pedidos 
                WHERE DATE(fecha_ingreso) >= :fecha_desde
                  AND DATE(fecha_ingreso) <= :fecha_hasta
                  $condicionEstado
                  $condicionProveedor
                GROUP BY DATE(fecha_ingreso) ORDER BY fecha ASC";

            // Período Anterior
            $queryAnterior = "
                SELECT DATE(fecha_ingreso) as fecha, SUM(precio_local) as total 
                FROM pedidos 
                WHERE DATE(fecha_ingreso) >= :fecha_desde_anterior
                  AND DATE(fecha_ingreso) <= :fecha_hasta_anterior
                  $condicionEstado
                  $condicionProveedor
                GROUP BY DATE(fecha_ingreso) ORDER BY fecha ASC";

            $stmtActual = $db->prepare($queryActual);
            $stmtActual->bindParam(':fecha_desde', $fechaDesde);
            $stmtActual->bindParam(':fecha_hasta', $fechaHasta);
            $stmtActual->execute();

            $stmtAnterior = $db->prepare($queryAnterior);
            $stmtAnterior->bindParam(':fecha_desde_anterior', $fechaDesdeAnterior);
            $stmtAnterior->bindParam(':fecha_hasta_anterior', $fechaHastaAnterior);
            $stmtAnterior->execute();

            return [
                'actual' => $stmtActual->fetchAll(PDO::FETCH_ASSOC),
                'anterior' => $stmtAnterior->fetchAll(PDO::FETCH_ASSOC)
            ];
        } catch (Exception $e) {
            return ['actual' => [], 'anterior' => []];
        }
    }

    /**
     * Obtener KPIs del período especificado (Total Vendido, Ticket Promedio, Total Pedidos).
     * @param int|null $proveedorId Si se proporciona, filtra por proveedor
     * @param string|null $fechaDesde Fecha inicio (YYYY-MM-DD). Si es null, usa primer día del mes actual
     * @param string|null $fechaHasta Fecha fin (YYYY-MM-DD). Si es null, usa último día del mes actual
     */
    public static function obtenerKPIsMesActual($proveedorId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();
            if (!self::tableHasColumn($db, 'pedidos', 'precio_local')) return null;

            // Establecer fechas por defecto si no se proporcionan
            if ($fechaDesde === null) {
                $fechaDesde = date('Y-m-01'); // Primer día del mes actual
            }
            if ($fechaHasta === null) {
                $fechaHasta = date('Y-m-t'); // Último día del mes actual
            }

            $idEntregado = self::obtenerIdEstadoPorNombre('Entregado');
            $condicionEstado = "";
            if ($idEntregado) {
                $condicionEstado = " AND id_estado = $idEntregado ";
            }

            // Filtro por proveedor si se proporciona
            $condicionProveedor = "";
            if ($proveedorId !== null) {
                $condicionProveedor = " AND id_proveedor = " . (int)$proveedorId;
            }

            $query = "
                SELECT 
                    COUNT(*) as total_pedidos,
                    COALESCE(SUM(precio_local), 0) as total_vendido,
                    COALESCE(AVG(precio_local), 0) as ticket_promedio
                FROM pedidos
                WHERE DATE(fecha_ingreso) >= :fecha_desde
                  AND DATE(fecha_ingreso) <= :fecha_hasta
                  $condicionEstado
                  $condicionProveedor
            ";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':fecha_desde', $fechaDesde);
            $stmt->bindParam(':fecha_hasta', $fechaHasta);
            $stmt->execute();
            return $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Obtener ventas acumuladas del período especificado.
     * @param int|null $proveedorId Si se proporciona, filtra por proveedor
     * @param string|null $fechaDesde Fecha inicio (YYYY-MM-DD)
     * @param string|null $fechaHasta Fecha fin (YYYY-MM-DD)
     */
    public static function obtenerVentasAcumuladasMesActual($proveedorId = null, $fechaDesde = null, $fechaHasta = null)
    {
        // Reutilizamos la lógica de comparativa para obtener los datos diarios y los acumulamos en PHP
        $datos = self::obtenerVentasComparativa($proveedorId, $fechaDesde, $fechaHasta);
        $diario = $datos['actual'];

        $acumulado = [];
        $suma = 0;
        foreach ($diario as $dia) {
            $suma += (float)$dia['total'];
            $acumulado[] = [
                'fecha' => $dia['fecha'],
                'total_acumulado' => $suma
            ];
        }
        return $acumulado;
    }

    /**
     * Obtener top 5 productos más vendidos del período especificado (Filtrado por Entregado).
     * @param int|null $proveedorId Si se proporciona, filtra por proveedor
     * @param string|null $fechaDesde Fecha inicio (YYYY-MM-DD). Si es null, usa primer día del mes actual
     * @param string|null $fechaHasta Fecha fin (YYYY-MM-DD). Si es null, usa último día del mes actual
     */
    public static function obtenerTopProductosMesActual($proveedorId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            // Establecer fechas por defecto si no se proporcionan
            if ($fechaDesde === null) {
                $fechaDesde = date('Y-m-01');
            }
            if ($fechaHasta === null) {
                $fechaHasta = date('Y-m-t');
            }

            $idEntregado = self::obtenerIdEstadoPorNombre('Entregado');
            $condicionEstado = "";
            if ($idEntregado) {
                $condicionEstado = " AND ped.id_estado = $idEntregado ";
            }

            // Filtro por proveedor si se proporciona
            $condicionProveedor = "";
            if ($proveedorId !== null) {
                $condicionProveedor = " AND ped.id_proveedor = " . (int)$proveedorId;
            }

            $query = "
                SELECT 
                    p.nombre, 
                    SUM(pp.cantidad) as total 
                FROM pedidos_productos pp
                JOIN pedidos ped ON pp.id_pedido = ped.id
                JOIN productos p ON pp.id_producto = p.id
                WHERE DATE(ped.fecha_ingreso) >= :fecha_desde
                  AND DATE(ped.fecha_ingreso) <= :fecha_hasta
                  $condicionEstado
                  $condicionProveedor
                GROUP BY pp.id_producto 
                ORDER BY total DESC 
                LIMIT 5
            ";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':fecha_desde', $fechaDesde);
            $stmt->bindParam(':fecha_hasta', $fechaHasta);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * Obtener pedidos con filtros avanzados
     * 
     * @param array $filtros Array con: id_estado, id_proveedor, id_vendedor, fecha_desde, fecha_hasta, prioridad, numero_orden
     * @return array Lista de pedidos filtrados
     */
    public static function obtenerConFiltros($filtros = [])
    {
        try {
            $db = (new Conexion())->conectar();
            $where = [];
            $params = [];

            if (!empty($filtros['id_estado'])) {
                $where[] = 'p.id_estado = :id_estado';
                $params[':id_estado'] = $filtros['id_estado'];
            }

            if (!empty($filtros['id_proveedor'])) {
                $where[] = 'p.id_proveedor = :id_proveedor';
                $params[':id_proveedor'] = $filtros['id_proveedor'];
            }

            if (!empty($filtros['id_vendedor'])) {
                $where[] = 'p.id_vendedor = :id_vendedor';
                $params[':id_vendedor'] = $filtros['id_vendedor'];
            }

            if (!empty($filtros['prioridad'])) {
                // p.prioridad was dropped in migration 004
                // $where[] = 'p.prioridad = :prioridad';
                // $params[':prioridad'] = $filtros['prioridad'];
            }

            if (!empty($filtros['id_cliente'])) {
                $where[] = 'p.id_cliente = :id_cliente';
                $params[':id_cliente'] = $filtros['id_cliente'];
            }

            if (!empty($filtros['id_usuario_propietario'])) {
                $where[] = '(p.id_proveedor = :id_prop_prov OR p.id_cliente = :id_prop_cli)';
                $params[':id_prop_prov'] = $filtros['id_usuario_propietario'];
                $params[':id_prop_cli'] = $filtros['id_usuario_propietario'];
            }

            if (!empty($filtros['fecha_desde'])) {
                $where[] = 'p.fecha_ingreso >= :fecha_desde';
                $params[':fecha_desde'] = $filtros['fecha_desde'];
            }

            if (!empty($filtros['fecha_hasta'])) {
                $where[] = 'p.fecha_ingreso <= :fecha_hasta';
                $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
            }

            if (!empty($filtros['numero_orden'])) {
                $where[] = 'p.numero_orden = :numero_orden';
                $params[':numero_orden'] = trim($filtros['numero_orden']);
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $limitClause = '';
            if (isset($filtros['limit']) && isset($filtros['offset'])) {
                $limitClause = ' LIMIT :offset, :limit';
                $params[':offset'] = (int)$filtros['offset'];
                $params[':limit'] = (int)$filtros['limit'];
            } elseif (isset($filtros['limit'])) {
                $limitClause = ' LIMIT :limit';
                $params[':limit'] = (int)$filtros['limit'];
            }

            $sql = "SELECT 
                        p.id AS ID_Pedido,
                        p.numero_orden AS Numero_Orden,
                        p.destinatario AS Cliente,
                        p.telefono AS Telefono,
                        p.comentario AS Comentario,
                        ST_Y(p.coordenadas) AS latitud, 
                        ST_X(p.coordenadas) AS longitud,
                    p.precio_usd AS PrecioUSD,
                    p.precio_total_local,
                    p.precio_total_usd,
                    p.tasa_conversion_usd,
                        p.fecha_ingreso,
                        ep.nombre_estado AS Estado,
                        m.codigo AS Moneda,
                        uP.nombre AS proveedor,
                        uV.nombre AS vendedor,
                        p.id_proveedor,
                        p.id_cliente,
                        p.courier_service
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                    LEFT JOIN monedas m ON p.id_moneda = m.id
                    LEFT JOIN usuarios uP ON uP.id = p.id_proveedor
                    LEFT JOIN usuarios uV ON uV.id = p.id_vendedor
                    {$whereClause}
                    ORDER BY p.fecha_ingreso DESC
                    {$limitClause}";

            $stmt = $db->prepare($sql);
            foreach ($params as $key => $value) {
                // Bind int for limit/offset strictly
                if ($key === ':limit' || $key === ':offset') {
                    $stmt->bindValue($key, $value, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($key, $value);
                }
            }
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error al obtener pedidos con filtros: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }

    /**
     * Contar pedidos con filtros (para paginación)
     * 
     * @param array $filtros
     * @return int Total de registros
     */
    public static function contarConFiltros($filtros = [])
    {
        try {
            $db = (new Conexion())->conectar();
            $where = [];
            $params = [];

            if (!empty($filtros['id_estado'])) {
                $where[] = 'p.id_estado = :id_estado';
                $params[':id_estado'] = $filtros['id_estado'];
            }
            if (!empty($filtros['id_proveedor'])) {
                $where[] = 'p.id_proveedor = :id_proveedor';
                $params[':id_proveedor'] = $filtros['id_proveedor'];
            }
            if (!empty($filtros['id_vendedor'])) {
                $where[] = 'p.id_vendedor = :id_vendedor';
                $params[':id_vendedor'] = $filtros['id_vendedor'];
            }
            if (!empty($filtros['id_cliente'])) {
                $where[] = 'p.id_cliente = :id_cliente';
                $params[':id_cliente'] = $filtros['id_cliente'];
            }

            if (!empty($filtros['id_usuario_propietario'])) {
                $where[] = '(p.id_proveedor = :id_prop_prov OR p.id_cliente = :id_prop_cli)';
                $params[':id_prop_prov'] = $filtros['id_usuario_propietario'];
                $params[':id_prop_cli'] = $filtros['id_usuario_propietario'];
            }
            if (!empty($filtros['fecha_desde'])) {
                $where[] = 'p.fecha_ingreso >= :fecha_desde';
                $params[':fecha_desde'] = $filtros['fecha_desde'];
            }
            if (!empty($filtros['fecha_hasta'])) {
                $where[] = 'p.fecha_ingreso <= :fecha_hasta';
                $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
            }
            if (!empty($filtros['numero_orden'])) {
                $where[] = 'p.numero_orden = :numero_orden';
                $params[':numero_orden'] = trim($filtros['numero_orden']);
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $sql = "SELECT COUNT(*) FROM pedidos p {$whereClause}";

            $stmt = $db->prepare($sql);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            return (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * Calcular totales de un pedido basado en sus productos
     * 
     * @param int $idPedido ID del pedido
     * @return array Array con subtotal_usd, descuento_usd, impuestos_usd, total_usd
     */
    public static function calcularTotales($idPedido)
    {
        try {
            $db = (new Conexion())->conectar();

            // Obtener subtotal de productos
            $stmt = $db->prepare('
                SELECT COALESCE(SUM(subtotal_usd), 0) as subtotal
                FROM pedidos_productos
                WHERE id_pedido = :id_pedido
            ');
            $stmt->execute([':id_pedido' => $idPedido]);
            $subtotal = (float)$stmt->fetchColumn();

            // Descuento e impuestos fueron eliminados en limpieza de columnas (migración 004)
            $descuento = 0;
            $impuestos = 0;
            $total = $subtotal - $descuento + $impuestos;

            return [
                'subtotal_usd' => $subtotal,
                'descuento_usd' => $descuento,
                'impuestos_usd' => $impuestos,
                'total_usd' => $total
            ];
        } catch (Exception $e) {
            error_log('Error al calcular totales: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return ['subtotal_usd' => 0, 'descuento_usd' => 0, 'impuestos_usd' => 0, 'total_usd' => 0];
        }
    }



    /**
     * Cambiar estado de un pedido con registro en historial y movimientos de stock.
     *
     * @param int $idPedido ID del pedido
     * @param int $nuevoEstado ID del nuevo estado
     * @param string|null $observaciones Observaciones del cambio
     * @param int $idUsuario ID del usuario que realiza el cambio
     * @return bool True si se cambió correctamente
     */
    public static function cambiarEstado($idPedido, $nuevoEstado, $observaciones, $idUsuario)
    {
        require_once __DIR__ . '/../services/PedidoService.php';
        try {
            $db = (new Conexion())->conectar();
            $db->beginTransaction();

            // Bloquear fila para evitar condiciones de carrera
            $stmt = $db->prepare('SELECT id_estado FROM pedidos WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $idPedido]);
            $estadoAnterior = $stmt->fetchColumn();

            if ($estadoAnterior !== false && !canTransitionFromDeliveredState((int)$estadoAnterior, (int)$nuevoEstado, null, (int)$idUsuario)) {
                $db->rollBack();
                return false;
            }

            // Aplicar movimientos de stock según nuevo estado
            PedidoService::aplicarStockPorEstado($idPedido, (int)$nuevoEstado, (int)$idUsuario, $db);

            // Actualizar estado del pedido
            $stmt = $db->prepare('UPDATE pedidos SET id_estado = :estado WHERE id = :id');
            $stmt->execute([':estado' => $nuevoEstado, ':id' => $idPedido]);

            // Registrar en historial
            if ($observaciones) {
                $stmt = $db->prepare('
                    UPDATE pedidos_historial_estados
                    SET observaciones = :observaciones
                    WHERE id_pedido = :id_pedido
                    AND id_estado_nuevo = :estado_nuevo
                    ORDER BY created_at DESC
                    LIMIT 1
                ');
                $stmt->execute([
                    ':observaciones' => $observaciones,
                    ':id_pedido'     => $idPedido,
                    ':estado_nuevo'  => $nuevoEstado
                ]);
            }

            $db->commit();
            return true;
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Error al cambiar estado de pedido: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return false;
        }
    }

    /**
     * Obtener métricas de pedidos por período
     * 
     * @param string $fechaInicio Fecha inicio (YYYY-MM-DD)
     * @param string $fechaFin Fecha fin (YYYY-MM-DD)
     * @return array Métricas del período
     */
    public static function obtenerMetricas($fechaInicio, $fechaFin)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('
                SELECT 
                    COUNT(*) as total_pedidos,
                    SUM(CASE WHEN id_estado = 1 THEN 1 ELSE 0 END) as pendientes,
                    SUM(CASE WHEN id_estado IN (2,3) THEN 1 ELSE 0 END) as en_proceso,
                    SUM(CASE WHEN id_estado = 4 THEN 1 ELSE 0 END) as entregados,
                    SUM(CASE WHEN id_estado = 5 THEN 1 ELSE 0 END) as cancelados,
                    SUM(CASE WHEN prioridad = "urgente" THEN 1 ELSE 0 END) as urgentes,
                    SUM(CASE WHEN prioridad = "alta" THEN 1 ELSE 0 END) as prioridad_alta,
                    COALESCE(SUM(total_usd), 0) as ventas_totales,
                    COALESCE(AVG(total_usd), 0) as ticket_promedio
                FROM pedidos
                WHERE fecha_ingreso >= :fecha_inicio
                AND fecha_ingreso <= :fecha_fin
            ');
            $stmt->execute([
                ':fecha_inicio' => $fechaInicio . ' 00:00:00',
                ':fecha_fin' => $fechaFin . ' 23:59:59'
            ]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('Error al obtener métricas de pedidos: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }

    /**
     * Obtener pedidos con prioridad alta o urgente
     * 
     * @param int $limite Límite de resultados
     * @return array Lista de pedidos prioritarios
     */
    public static function obtenerPrioritarios($limite = 20)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('
                SELECT 
                    p.id,
                    p.numero_orden,
                    p.destinatario,
                    p.prioridad,
                    p.total_usd,
                    p.fecha_ingreso,
                    ep.nombre_estado as estado
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                WHERE p.prioridad IN ("alta", "urgente")
                AND p.id_estado NOT IN (4, 5)
                ORDER BY 
                    FIELD(p.prioridad, "urgente", "alta"),
                    p.fecha_ingreso ASC
                LIMIT :limite
            ');
            $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error al obtener pedidos prioritarios: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }

    /**
     * Obtener métricas de efectividad agrupadas por país
     * 
     * @param int|null $clienteId Filtrar por cliente específico
     * @param string|null $fechaDesde Fecha inicio (Y-m-d)
     * @param string|null $fechaHasta Fecha fin (Y-m-d)
     * @return array Array con estadísticas por país
     */
    public static function obtenerEfectividadPorPais($clienteId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            // Definir estados considerados como "entregados" y "devueltos"
            // Ajustar según los estados reales en la base de datos
            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $estadosDevueltos = ['Devuelto', 'No entregado', 'Rechazado'];

            // Construir placeholders para IN clauses
            $entregadosPlaceholders = implode(',', array_fill(0, count($estadosEntregados), '?'));
            $devueltosPlaceholders = implode(',', array_fill(0, count($estadosDevueltos), '?'));

            // Construir WHERE clause
            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'p.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }

            if ($fechaHasta !== null) {
                $where[] = 'p.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    pa.id AS pais_id,
                    pa.nombre AS pais_nombre,
                    COUNT(*) AS total_pedidos,
                    SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) AS entregados,
                    SUM(CASE WHEN ep.nombre_estado IN ($devueltosPlaceholders) THEN 1 ELSE 0 END) AS devueltos,
                    SUM(CASE 
                        WHEN ep.nombre_estado NOT IN ($entregadosPlaceholders) 
                        AND ep.nombre_estado NOT IN ($devueltosPlaceholders) 
                        THEN 1 ELSE 0 END) AS en_proceso,
                    ROUND(
                        SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) * 100.0 / COUNT(*), 
                        2
                    ) AS efectividad
                FROM pedidos p
                LEFT JOIN paises pa ON p.id_pais = pa.id
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                $whereClause
                GROUP BY pa.id, pa.nombre
                HAVING total_pedidos > 0
                ORDER BY total_pedidos DESC
            ";

            $stmt = $db->prepare($query);

            // Bind parameters: estados + filtros
            $bindParams = array_merge($estadosEntregados, $estadosDevueltos, $estadosEntregados, $estadosDevueltos, $params);
            $stmt->execute($bindParams);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error al obtener efectividad por país: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener efectividad en el tiempo (para gráficos lineales)
     * 
     * @param int|null $clienteId Filtrar por cliente específico
     * @param int|null $paisId Filtrar por país
     * @param string|null $fechaDesde Fecha inicio
     * @param string|null $fechaHasta Fecha fin
     * @return array Array con datos diarios/mensuales
     */
    public static function obtenerEfectividadTemporal($clienteId = null, $paisId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            // Definir estados considerados como "entregados"
            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $entregadosPlaceholders = implode(',', array_fill(0, count($estadosEntregados), '?'));

            // Construir WHERE clause
            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($paisId !== null) {
                $where[] = 'p.id_pais = ?';
                $params[] = $paisId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'p.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }

            if ($fechaHasta !== null) {
                $where[] = 'p.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    DATE(p.fecha_ingreso) AS fecha,
                    COUNT(*) AS total_pedidos,
                    SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) AS entregados,
                    ROUND(
                        SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) * 100.0 / COUNT(*), 
                        2
                    ) AS efectividad
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                $whereClause
                GROUP BY DATE(p.fecha_ingreso)
                ORDER BY fecha ASC
            ";

            $stmt = $db->prepare($query);

            // Bind parameters: estados + filtros
            $bindParams = array_merge($estadosEntregados, $estadosEntregados, $params);
            $stmt->execute($bindParams);

            $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Formatear fechas para mejor visualización
            foreach ($resultados as &$row) {
                $row['fecha'] = date('d/m', strtotime($row['fecha']));
            }

            return $resultados;
        } catch (Exception $e) {
            error_log('Error al obtener efectividad temporal: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener KPIs de efectividad para el dashboard
     * 
     * @param int|null $clienteId Filtrar por cliente
     * @param string $fechaDesde Fecha inicio
     * @param string $fechaHasta Fecha fin
     * @return array KPIs de efectividad
     */
    public static function obtenerKPIsEfectividad($clienteId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $estadosDevueltos = ['Devuelto', 'No entregado', 'Rechazado'];

            $entregadosPlaceholders = implode(',', array_fill(0, count($estadosEntregados), '?'));
            $devueltosPlaceholders = implode(',', array_fill(0, count($estadosDevueltos), '?'));

            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'p.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }

            if ($fechaHasta !== null) {
                $where[] = 'p.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    COUNT(*) AS total_pedidos,
                    SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) AS total_entregados,
                    SUM(CASE WHEN ep.nombre_estado IN ($devueltosPlaceholders) THEN 1 ELSE 0 END) AS total_devueltos,
                    SUM(CASE 
                        WHEN ep.nombre_estado NOT IN ($entregadosPlaceholders) 
                        AND ep.nombre_estado NOT IN ($devueltosPlaceholders) 
                        THEN 1 ELSE 0 END) AS en_proceso
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                $whereClause
            ";

            $stmt = $db->prepare($query);
            $bindParams = array_merge($estadosEntregados, $estadosDevueltos, $estadosEntregados, $estadosDevueltos, $params);
            $stmt->execute($bindParams);

            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            $total = (int)$result['total_pedidos'];
            $entregados = (int)$result['total_entregados'];
            $devueltos = (int)$result['total_devueltos'];
            $enProceso = (int)$result['en_proceso'];

            return [
                'efectividad_global' => $total > 0 ? round(($entregados / $total) * 100, 2) : 0,
                'total_entregados' => $entregados,
                'en_proceso' => $enProceso,
                'tasa_devolucion' => $total > 0 ? round(($devueltos / $total) * 100, 2) : 0,
                'total_pedidos' => $total
            ];
        } catch (Exception $e) {
            error_log('Error al obtener KPIs de efectividad: ' . $e->getMessage());
            return [
                'efectividad_global' => 0,
                'total_entregados' => 0,
                'en_proceso' => 0,
                'tasa_devolucion' => 0,
                'total_pedidos' => 0
            ];
        }
    }

    /**
     * Comparativa de efectividad: período actual vs período anterior
     * 
     * @param int|null $clienteId Filtrar por cliente
     * @param string $fechaDesde Fecha inicio período actual
     * @param string $fechaHasta Fecha fin período actual
     * @return array Datos para gráfico comparativo
     */
    public static function obtenerComparativaEfectividad($clienteId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            // Calcular período anterior
            $inicio = new DateTime($fechaDesde);
            $fin = new DateTime($fechaHasta);
            $dias = $inicio->diff($fin)->days + 1;

            $fechaDesdeAnterior = (clone $inicio)->modify("-$dias days")->format('Y-m-d');
            $fechaHastaAnterior = (clone $inicio)->modify('-1 day')->format('Y-m-d');

            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $entregadosPlaceholders = implode(',', array_fill(0, count($estadosEntregados), '?'));

            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            $whereClause = !empty($where) ? 'AND ' . implode(' AND ', $where) : '';

            // Generar labels de días
            $labels = [];
            $period = new DatePeriod($inicio, new DateInterval('P1D'), (clone $fin)->modify('+1 day'));
            foreach ($period as $date) {
                $labels[] = $date->format('d');
            }

            // Datos período actual
            $query = "
                SELECT 
                    DAY(p.fecha_ingreso) AS dia,
                    COUNT(*) AS total,
                    SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) AS entregados
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                WHERE p.fecha_ingreso >= ? AND p.fecha_ingreso <= ? $whereClause
                GROUP BY DAY(p.fecha_ingreso)
                ORDER BY dia
            ";

            $stmt = $db->prepare($query);
            $bindParams = array_merge($estadosEntregados, [$fechaDesde . ' 00:00:00', $fechaHasta . ' 23:59:59'], $params);
            $stmt->execute($bindParams);
            $resultadosActual = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Datos período anterior
            $stmt->execute(array_merge($estadosEntregados, [$fechaDesdeAnterior . ' 00:00:00', $fechaHastaAnterior . ' 23:59:59'], $params));
            $resultadosAnterior = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Procesar datos
            $dataActual = [];
            $dataAnterior = [];

            foreach ($labels as $dia) {
                $diaNum = (int)$dia;

                // Período actual
                $encontrado = false;
                foreach ($resultadosActual as $row) {
                    if ((int)$row['dia'] === $diaNum) {
                        $total = (int)$row['total'];
                        $dataActual[] = $total > 0 ? round(((int)$row['entregados'] / $total) * 100, 2) : 0;
                        $encontrado = true;
                        break;
                    }
                }
                if (!$encontrado) $dataActual[] = 0;

                // Período anterior
                $encontrado = false;
                foreach ($resultadosAnterior as $row) {
                    if ((int)$row['dia'] === $diaNum) {
                        $total = (int)$row['total'];
                        $dataAnterior[] = $total > 0 ? round(((int)$row['entregados'] / $total) * 100, 2) : 0;
                        $encontrado = true;
                        break;
                    }
                }
                if (!$encontrado) $dataAnterior[] = 0;
            }

            return [
                'labels' => $labels,
                'efectividad_actual' => $dataActual,
                'efectividad_anterior' => $dataAnterior
            ];
        } catch (Exception $e) {
            error_log('Error al obtener comparativa de efectividad: ' . $e->getMessage());
            return [
                'labels' => [],
                'efectividad_actual' => [],
                'efectividad_anterior' => []
            ];
        }
    }

    /**
     * Entregas acumuladas por día
     * 
     * @param int|null $clienteId Filtrar por cliente
     * @param string $fechaDesde Fecha inicio
     * @param string $fechaHasta Fecha fin
     * @return array Datos para gráfico de entregas acumuladas
     */
    public static function obtenerEntregasAcumuladas($clienteId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $entregadosPlaceholders = implode(',', array_fill(0, count($estadosEntregados), '?'));

            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'p.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }

            if ($fechaHasta !== null) {
                $where[] = 'p.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    DATE(p.fecha_ingreso) AS fecha,
                    SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) AS entregas
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                $whereClause
                GROUP BY DATE(p.fecha_ingreso)
                ORDER BY fecha ASC
            ";

            $stmt = $db->prepare($query);
            $bindParams = array_merge($estadosEntregados, $params);
            $stmt->execute($bindParams);

            $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $labels = [];
            $data = [];
            $acumulado = 0;

            foreach ($resultados as $row) {
                $labels[] = date('d/m', strtotime($row['fecha']));
                $acumulado += (int)$row['entregas'];
                $data[] = $acumulado;
            }

            return [
                'labels' => $labels,
                'data' => $data
            ];
        } catch (Exception $e) {
            error_log('Error al obtener entregas acumuladas: ' . $e->getMessage());
            return [
                'labels' => [],
                'data' => []
            ];
        }
    }

    /**
     * Top productos con métricas de efectividad
     * 
     * @param int|null $clienteId Filtrar por cliente
     * @param string $fechaDesde Fecha inicio
     * @param string $fechaHasta Fecha fin
     * @param int $limit Número de productos a retornar
     * @return array Top productos con efectividad
     */
    public static function obtenerTopProductosConEfectividad($clienteId = null, $fechaDesde = null, $fechaHasta = null, $limit = 5)
    {
        try {
            $db = (new Conexion())->conectar();

            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $entregadosPlaceholders = implode(',', array_fill(0, count($estadosEntregados), '?'));

            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'p.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }

            if ($fechaHasta !== null) {
                $where[] = 'p.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    p.producto AS nombre,
                    COUNT(*) AS total_pedidos,
                    SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) AS entregados,
                    ROUND(
                        SUM(CASE WHEN ep.nombre_estado IN ($entregadosPlaceholders) THEN 1 ELSE 0 END) * 100.0 / COUNT(*), 
                        2
                    ) AS efectividad
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                $whereClause
                GROUP BY p.producto
                ORDER BY total_pedidos DESC
                LIMIT ?
            ";

            $stmt = $db->prepare($query);
            $bindParams = array_merge($estadosEntregados, $params, [$limit]);
            $stmt->execute($bindParams);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error al obtener top productos con efectividad: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Distribución de estados de pedidos
     * 
     * @param int|null $clienteId Filtrar por cliente
     * @param string $fechaDesde Fecha inicio
     * @param string $fechaHasta Fecha fin
     * @return array Distribución de estados
     */
    public static function obtenerDistribucionEstados($clienteId = null, $fechaDesde = null, $fechaHasta = null)
    {
        try {
            $db = (new Conexion())->conectar();

            $where = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'p.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'p.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }

            if ($fechaHasta !== null) {
                $where[] = 'p.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT 
                    COALESCE(ep.nombre_estado, 'Sin estado') AS estado,
                    COUNT(*) AS cantidad
                FROM pedidos p
                LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                $whereClause
                GROUP BY ep.nombre_estado
                ORDER BY cantidad DESC
            ";

            $stmt = $db->prepare($query);
            $stmt->execute($params);

            $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Calcular total para porcentajes
            $total = array_sum(array_column($resultados, 'cantidad'));

            // Agregar porcentajes
            foreach ($resultados as &$row) {
                $row['porcentaje'] = $total > 0 ? round(((int)$row['cantidad'] / $total) * 100, 2) : 0;
            }

            return $resultados;
        } catch (Exception $e) {
            error_log('Error al obtener distribución de estados: ' . $e->getMessage());
            return [];
        }
    }

    // =========================================================================
    // BI: Proveedor de Mensajería por Efectividad de Entrega
    // =========================================================================

    /**
     * Ranking de proveedores de mensajería por efectividad de entrega en un rango de fechas.
     *
     * @param string|null $fechaDesde Fecha inicio (Y-m-d)
     * @param string|null $fechaHasta Fecha fin (Y-m-d)
     * @return array
     */
    public static function obtenerProveedoresMensajeriaBI($fechaDesde = null, $fechaHasta = null, $clienteId = null)
    {
        try {
            $db = (new Conexion())->conectar();

            $estadosEntregados = ['Entregado', 'Completado', 'Finalizado'];
            $estadosDevueltos  = [
                'Devuelto',
                'No entregado',
                'Domicilio cerrado',
                'No hay quien reciba en domicilio',
                'Domicilio no encontrado',
                'Rechazado',
                'No puede pagar recaudo'
            ];

            $plEnt = implode(',', array_fill(0, count($estadosEntregados), '?'));
            $plDev = implode(',', array_fill(0, count($estadosDevueltos),  '?'));

            $where  = ['ped.id_proveedor IS NOT NULL'];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'ped.id_cliente = ?';
                $params[] = $clienteId;
            }

            if ($fechaDesde !== null) {
                $where[] = 'ped.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }
            if ($fechaHasta !== null) {
                $where[] = 'ped.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = 'WHERE ' . implode(' AND ', $where);

            $query = "
                SELECT
                    u.id    AS proveedor_id,
                    u.nombre AS proveedor_nombre,
                    COUNT(*)  AS total_pedidos,
                    SUM(CASE WHEN ep.nombre_estado IN ($plEnt) THEN 1 ELSE 0 END) AS entregados,
                    SUM(CASE WHEN ep.nombre_estado IN ($plDev) THEN 1 ELSE 0 END) AS devueltos,
                    SUM(CASE
                        WHEN ep.nombre_estado NOT IN ($plEnt)
                        AND  ep.nombre_estado NOT IN ($plDev)
                        THEN 1 ELSE 0 END) AS en_proceso,
                    ROUND(
                        SUM(CASE WHEN ep.nombre_estado IN ($plEnt) THEN 1 ELSE 0 END)
                        * 100.0 / COUNT(*), 1
                    ) AS efectividad
                FROM pedidos ped
                JOIN  usuarios u          ON ped.id_proveedor = u.id
                LEFT JOIN estados_pedidos ep ON ped.id_estado = ep.id
                $whereClause
                GROUP BY ped.id_proveedor, u.nombre
                HAVING total_pedidos > 0
                ORDER BY efectividad DESC, total_pedidos DESC
            ";

            $stmt = $db->prepare($query);
            $bindAll = array_merge(
                $estadosEntregados,
                $estadosDevueltos,    // 1st SUM
                $estadosEntregados,
                $estadosDevueltos,    // NOT IN
                $estadosEntregados,                       // ROUND
                $params
            );
            $stmt->execute($bindAll);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error obtenerProveedoresMensajeriaBI: ' . $e->getMessage());
            return [];
        }
    }

    // =========================================================================
    // BI: Top productos con detalle (tabla) 
    // =========================================================================

    /**
     * Top productos con unidades, pedidos y efectividad de entrega.
     *
     * @param int|null $clienteId
     * @param string|null $fechaDesde
     * @param string|null $fechaHasta
     * @param int $limit
     * @return array [{nombre, total_unidades, total_pedidos, efectividad}]
     */
    public static function obtenerTopProductosDetalle($clienteId = null, $fechaDesde = null, $fechaHasta = null, $limit = 5)
    {
        try {
            $db = (new Conexion())->conectar();

            $estadosEntregados      = ['Entregado', 'Completado', 'Finalizado'];
            $plEnt                  = implode(',', array_fill(0, count($estadosEntregados), '?'));

            $where  = [];
            $params = [];

            if ($clienteId !== null) {
                $where[] = 'ped.id_cliente = ?';
                $params[] = $clienteId;
            }
            if ($fechaDesde !== null) {
                $where[] = 'ped.fecha_ingreso >= ?';
                $params[] = $fechaDesde . ' 00:00:00';
            }
            if ($fechaHasta !== null) {
                $where[] = 'ped.fecha_ingreso <= ?';
                $params[] = $fechaHasta . ' 23:59:59';
            }

            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

            $query = "
                SELECT
                    pr.nombre                               AS nombre,
                    SUM(pp.cantidad)                        AS total_unidades,
                    COUNT(DISTINCT ped.id)                  AS total_pedidos,
                    ROUND(
                        SUM(CASE WHEN ep.nombre_estado IN ($plEnt) THEN pp.cantidad ELSE 0 END)
                        * 100.0 / NULLIF(SUM(pp.cantidad), 0), 1
                    ) AS efectividad
                FROM pedidos_productos pp
                JOIN pedidos       ped ON pp.id_pedido   = ped.id
                JOIN productos     pr  ON pp.id_producto = pr.id AND pr.activo = 1
                LEFT JOIN estados_pedidos ep ON ped.id_estado = ep.id
                $whereClause
                GROUP BY pp.id_producto, pr.nombre
                ORDER BY total_unidades DESC
                LIMIT ?
            ";

            $stmt = $db->prepare($query);
            $bindAll = array_merge(
                $estadosEntregados,  // IN entregados (ROUND)
                $params,
                [(int)$limit]
            );
            $stmt->execute($bindAll);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Error obtenerTopProductosDetalle: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtiene los datos detallados para etiquetas térmicas 80mm.
     * Aplica validaciones estrictas de rol: Admin puede consultar cualquier pedido; Cliente solo sus propios pedidos.
     *
     * @param array $ids Lista opcional de IDs de pedidos específicos
     * @param array $filtros Filtros adicionales (fecha_desde, fecha_hasta, tipo_fecha, search, id_cliente, numeros_orden)
     * @param int|null $userId ID del usuario autenticado
     * @param bool $isAdmin Si el usuario es Administrador
     * @param bool $soloEnBodega Si true (default web), restringe a estado 'En bodega' (ID 1)
     * @return array
     */
    public static function obtenerPedidosParaEtiquetas(array $ids = [], array $filtros = [], ?int $userId = null, bool $isAdmin = false, bool $soloEnBodega = true): array
    {
        try {
            $db = (new Conexion())->conectar();

            $whereClauses = $soloEnBodega ? ['p.id_estado = 1'] : ['1=1'];
            $params = [];

            // 1. Control de acceso por Rol
            if (!$isAdmin) {
                if (empty($userId)) {
                    return []; // Sin autenticación no hay acceso
                }
                $whereClauses[] = '(p.id_cliente = :user_id_cli OR p.id_proveedor = :user_id_prov OR p.id_vendedor = :user_id_vend)';
                $params[':user_id_cli'] = $userId;
                $params[':user_id_prov'] = $userId;
                $params[':user_id_vend'] = $userId;
            } else {
                // Admin puede filtrar por cliente específico si lo desea
                if (!empty($filtros['id_cliente'])) {
                    $whereClauses[] = '(p.id_cliente = :cli_id_c OR p.id_proveedor = :cli_id_p)';
                    $params[':cli_id_c'] = (int)$filtros['id_cliente'];
                    $params[':cli_id_p'] = (int)$filtros['id_cliente'];
                }
            }

            // 2. Filtro por lista explícita de IDs
            if (!empty($ids)) {
                $sanitizedIds = array_filter(array_map('intval', $ids), fn($id) => $id > 0);
                if (empty($sanitizedIds)) {
                    return [];
                }
                $placeholders = [];
                foreach ($sanitizedIds as $k => $idVal) {
                    $ph = ':id_elem_' . $k;
                    $placeholders[] = $ph;
                    $params[$ph] = $idVal;
                }
                $whereClauses[] = 'p.id IN (' . implode(',', $placeholders) . ')';
            }

            // 2b. Filtro por lista explícita de números de orden exactos
            if (!empty($filtros['numeros_orden']) && is_array($filtros['numeros_orden'])) {
                $sanitizedNums = array_values(array_unique(array_filter(
                    array_map(fn($n) => trim((string)$n), $filtros['numeros_orden']),
                    fn($n) => $n !== ''
                )));
                if (empty($sanitizedNums)) {
                    return [];
                }
                $placeholders = [];
                foreach ($sanitizedNums as $k => $numVal) {
                    $ph = ':num_ord_' . $k;
                    $placeholders[] = $ph;
                    $params[$ph] = $numVal;
                }
                $whereClauses[] = 'p.numero_orden IN (' . implode(',', $placeholders) . ')';
            }

            // 3. Filtros por Rango de Fecha
            $tipoFecha = !empty($filtros['tipo_fecha']) && $filtros['tipo_fecha'] === 'fecha_ingreso' 
                ? 'p.fecha_ingreso' 
                : 'p.fecha_entrega';

            if (!empty($filtros['fecha_desde'])) {
                $whereClauses[] = "DATE($tipoFecha) >= :fecha_desde";
                $params[':fecha_desde'] = $filtros['fecha_desde'];
            }
            if (!empty($filtros['fecha_hasta'])) {
                $whereClauses[] = "DATE($tipoFecha) <= :fecha_hasta";
                $params[':fecha_hasta'] = $filtros['fecha_hasta'];
            }

            // 4. Filtro por búsqueda textual (orden, destinatario, teléfono)
            if (!empty($filtros['search'])) {
                $whereClauses[] = "(p.numero_orden LIKE :search1 OR p.destinatario LIKE :search2 OR p.telefono LIKE :search3)";
                $searchVal = '%' . trim($filtros['search']) . '%';
                $params[':search1'] = $searchVal;
                $params[':search2'] = $searchVal;
                $params[':search3'] = $searchVal;
            }

            $whereSql = implode(' AND ', $whereClauses);

            $sql = "
                SELECT 
                    p.id,
                    p.numero_orden,
                    p.numero_traking,
                    p.destinatario,
                    p.telefono,
                    p.direccion,
                    p.betweenStreets,
                    p.Location,
                    p.comentario,
                    p.codigo_postal,
                    p.postalCode,
                    p.fecha_entrega,
                    p.fecha_ingreso,
                    p.precio_total_local,
                    p.precio_total_usd,
                    p.precio_local,
                    p.id_cliente,
                    p.id_proveedor,
                    p.id_estado,
                    p.id_pais,
                    p.id_moneda,
                    p.peso,
                    p.unidad_peso,
                    p.bultos,
                    p.courier_service,
                    p.zona,
                    p.id_departamento,
                    p.id_municipio,
                    ep.nombre_estado,
                    COALESCE(m.codigo, mp.codigo, pais.codigo_iso) AS moneda_codigo,
                    COALESCE(m.nombre, mp.nombre) AS moneda_nombre,
                    pais.nombre AS pais_nombre,
                    pais.codigo_iso AS pais_iso,
                    uP.nombre AS proveedor_nombre,
                    uC.nombre AS cliente_nombre,
                    COALESCE(uP.nombre, uC.nombre, 'RutaEx') AS remitente_nombre,
                    COALESCE(uP.telefono, uC.telefono, '') AS remitente_telefono,
                    d.nombre AS departamento_nombre_db,
                    mu.nombre AS municipio_nombre_db,
                    b.nombre AS barrio_nombre_db,
                    p.departmentName,
                    p.municipalitiesName,
                    COALESCE(
                        (SELECT fg.numero_guia
                         FROM forwarding_guias fg
                         INNER JOIN forwarding_providers fp ON fp.id = fg.id_provider
                         WHERE fg.id_pedido = p.id AND fp.slug = 'c807'
                         ORDER BY fg.id DESC LIMIT 1),
                        (SELECT fl.external_order_id
                         FROM forwarding_log fl
                         INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                         WHERE fl.id_pedido = p.id AND fl.status = 'success' AND fp.slug = 'c807'
                         ORDER BY fl.id DESC LIMIT 1)
                    ) AS c807_guia,
                    (SELECT fl.external_order_id
                     FROM forwarding_log fl
                     INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                     WHERE fl.id_pedido = p.id AND fl.status = 'success'
                       AND (fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%')
                     ORDER BY fl.id DESC LIMIT 1) AS mailamericas_tracking,
                    (SELECT fp.slug
                     FROM forwarding_log fl
                     INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                     WHERE fl.id_pedido = p.id AND fl.status = 'success'
                     ORDER BY fl.id DESC LIMIT 1) AS forwarding_provider_slug
                FROM pedidos p
                INNER JOIN estados_pedidos ep ON ep.id = p.id_estado
                LEFT JOIN monedas m ON m.id = p.id_moneda
                LEFT JOIN paises pais ON pais.id = p.id_pais
                LEFT JOIN monedas mp ON mp.id = pais.id_moneda_local
                LEFT JOIN usuarios uP ON uP.id = p.id_proveedor
                LEFT JOIN usuarios uC ON uC.id = p.id_cliente
                LEFT JOIN departamentos d ON d.id = p.id_departamento
                LEFT JOIN municipios mu ON mu.id = p.id_municipio
                LEFT JOIN barrios b ON b.id = p.id_barrio
                WHERE $whereSql
                ORDER BY p.fecha_entrega ASC, p.id DESC
            ";

            $stmt = $db->prepare($sql);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v);
            }
            $stmt->execute();
            $pedidos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Cargar productos asignados a cada pedido en una sola consulta
            if (!empty($pedidos)) {
                $pedidoIds = array_map(fn($ped) => (int)$ped['id'], $pedidos);
                $inQuery = implode(',', $pedidoIds);
                try {
                    $stmtProd = $db->query("
                        SELECT 
                            pp.id_pedido,
                            pp.id_producto,
                            pp.cantidad,
                            pr.nombre
                        FROM pedidos_productos pp
                        INNER JOIN productos pr ON pr.id = pp.id_producto
                        WHERE pp.id_pedido IN ($inQuery)
                        ORDER BY pp.id_pedido ASC, pp.id_producto ASC
                    ");
                    $prodsByPedido = [];
                    if ($stmtProd) {
                        while ($row = $stmtProd->fetch(PDO::FETCH_ASSOC)) {
                            $prodsByPedido[$row['id_pedido']][] = $row;
                        }
                    }
                } catch (Exception $e) {
                    $prodsByPedido = [];
                }
            } else {
                $prodsByPedido = [];
            }

            // Pre-cargar reglas y catálogo MailAmericas SV en lote para identificar y enriquecer pedidos sin N+1
            $mlaActiveIds = [];
            $mlaCatalogAvailable = false;
            try {
                $catPath = __DIR__ . '/../services/MailAmericasSVCatalogService.php';
                if (file_exists($catPath)) {
                    require_once $catPath;
                    $mlaCatalogAvailable = true;
                    $mlaActiveIds = MailAmericasSVCatalogService::obtenerIdsConReglaActiva($db);
                }
            } catch (Throwable $e) {
                $mlaActiveIds = [];
            }

            $mlaPedidoIds = [];
            foreach ($pedidos as &$p) {
                if (empty($p['codigo_postal']) && !empty($p['postalCode'])) {
                    $p['codigo_postal'] = $p['postalCode'];
                }

                $esMla = !empty($p['mailamericas_tracking'])
                    || stripos((string)($p['forwarding_provider_slug'] ?? ''), 'mailamericas') !== false
                    || stripos((string)($p['courier_service'] ?? ''), 'mailamericas') !== false
                    || preg_match('/^MLSV/i', trim((string)($p['numero_traking'] ?? ''))) === 1
                    || in_array((int)($p['id_cliente'] ?? 0), $mlaActiveIds, true)
                    || in_array((int)($p['id_proveedor'] ?? 0), $mlaActiveIds, true);

                $p['es_mailamericas'] = $esMla;
                if ($esMla) {
                    $mlaPedidoIds[] = (int)$p['id'];
                }
            }
            unset($p);

            // Cargar recolección y configuración de remitente (shipper) por lote para pedidos MailAmericas SV
            $recoleccionesByPedido = [];
            $mlaDefaultCfg = [];
            $mlaRuleCfgByCliente = [];
            if (!empty($mlaPedidoIds)) {
                try {
                    $recPath = __DIR__ . '/../services/PedidoRecoleccionService.php';
                    if (file_exists($recPath)) {
                        require_once $recPath;
                        $recoleccionesByPedido = PedidoRecoleccionService::obtenerPorPedidosIds($mlaPedidoIds, $db);
                    }
                } catch (Throwable $e) {
                    $recoleccionesByPedido = [];
                }

                try {
                    $stProv = $db->query("
                        SELECT id, default_config
                        FROM forwarding_providers
                        WHERE (slug = 'mailamericas_sv' OR slug LIKE '%mailamericas%') AND activo = 1
                        ORDER BY (slug = 'mailamericas_sv') DESC, id ASC
                        LIMIT 1
                    ");
                    $provRow = $stProv ? $stProv->fetch(PDO::FETCH_ASSOC) : null;
                    if ($provRow) {
                        $mlaDefaultCfg = json_decode((string)($provRow['default_config'] ?? '{}'), true) ?: [];
                        $stRules = $db->prepare("
                            SELECT id_cliente, config_override
                            FROM forwarding_rules
                            WHERE id_provider = :id_prov AND activo = 1
                        ");
                        $stRules->execute([':id_prov' => (int)$provRow['id']]);
                        while ($rr = $stRules->fetch(PDO::FETCH_ASSOC)) {
                            $ov = json_decode((string)($rr['config_override'] ?? '{}'), true);
                            if (is_array($ov) && !empty($rr['id_cliente'])) {
                                $mlaRuleCfgByCliente[(int)$rr['id_cliente']] = $ov;
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $mlaDefaultCfg = [];
                    $mlaRuleCfgByCliente = [];
                }
            }

            // Normalizar nombres geográficos, productos y código de moneda ISO por país
            foreach ($pedidos as &$p) {
                $p['departamento_nombre'] = $p['departamento_nombre_db'] ?: $p['departmentName'];
                $p['municipio_nombre']    = $p['municipio_nombre_db'] ?: $p['municipalitiesName'];
                $p['barrio_nombre']       = $p['barrio_nombre_db'] ?: $p['Location'];
                $p['productos']           = $prodsByPedido[$p['id']] ?? [];

                if (!empty($p['es_mailamericas'])) {
                    $idCli = (int)($p['id_cliente'] ?? 0);
                    $idProv = (int)($p['id_proveedor'] ?? 0);
                    $cfgEff = array_merge(
                        $mlaDefaultCfg,
                        $mlaRuleCfgByCliente[$idCli] ?? ($mlaRuleCfgByCliente[$idProv] ?? [])
                    );
                    $rec = $recoleccionesByPedido[(int)$p['id']] ?? [];

                    $recDir = trim((string)($rec['direccion'] ?? ''));
                    $recRef = trim((string)($rec['referencia'] ?? ''));
                    if ($recDir !== '' && $recRef !== '' && stripos($recDir, $recRef) === false) {
                        $recDir .= ', ' . $recRef;
                    }

                    $pickFirst = static function (array $candidates): string {
                        foreach ($candidates as $val) {
                            $s = trim((string)$val);
                            if ($s !== '') {
                                return $s;
                            }
                        }
                        return '';
                    };

                    $shipperName = $pickFirst([
                        $rec['contacto'] ?? '',
                        $cfgEff['shipper_name'] ?? '',
                        $cfgEff['store_channel'] ?? '',
                        $p['remitente_nombre'] ?? '',
                        'RUTA EX LATAM SV',
                    ]);
                    // Marca blanca estricta: nunca exponer nombres de proveedores externos en la etiqueta
                    if (stripos($shipperName, 'mailamericas') !== false || preg_match('/\bwyn\b/i', $shipperName)) {
                        $shipperName = 'RUTA EX LATAM SV';
                    }

                    $shipperAddress = $pickFirst([
                        $recDir,
                        $cfgEff['shipper_address1'] ?? '',
                    ]);
                    $shipperCity = $pickFirst([
                        $rec['municipio_nombre'] ?? '',
                        $cfgEff['shipper_city'] ?? '',
                        'SAN SALVADOR',
                    ]);
                    $shipperStateRaw = $pickFirst([
                        $rec['departamento_nombre'] ?? '',
                        $cfgEff['shipper_state'] ?? '',
                        'SS',
                    ]);

                    $shipperStateIso = $mlaCatalogAvailable
                        ? (MailAmericasSVCatalogService::resolverDepartamentoIso($shipperStateRaw) ?: 'SS')
                        : 'SS';
                    if (preg_match('/^[A-Za-z]{2}$/', $shipperStateRaw)) {
                        $shipperStateIso = strtoupper($shipperStateRaw);
                    }

                    $p['shipper_name']    = $shipperName;
                    $p['shipper_address'] = $shipperAddress;
                    $p['shipper_city']    = $shipperCity;
                    $p['shipper_state']   = $shipperStateIso;

                    // Geografía oficial SV para Consignatario / Destinatario
                    $depDest = trim((string)($p['departamento_nombre'] ?? ''));
                    $munDest = trim((string)($p['municipio_nombre'] ?? ''));
                    $cpDest  = trim((string)($p['codigo_postal'] ?? $p['postalCode'] ?? ''));

                    if ($mlaCatalogAvailable) {
                        $geo = MailAmericasSVCatalogService::resolverDesdeCampos($depDest, $munDest, $cpDest, $db);
                        if (!empty($geo['found'])) {
                            $p['sv_ciudad']        = $geo['ciudad'];
                            $p['sv_depto_iso']     = $geo['departamento_iso'];
                            $p['sv_codigo_postal'] = $geo['codigo_postal'];
                        } else {
                            $p['sv_ciudad']        = $munDest !== '' ? $munDest : ($depDest !== '' ? $depDest : 'SAN SALVADOR');
                            $p['sv_depto_iso']     = MailAmericasSVCatalogService::resolverDepartamentoIso($depDest) ?: 'SS';
                            $p['sv_codigo_postal'] = $cpDest !== '' ? MailAmericasSVCatalogService::normalizarCodigoPostal($cpDest) : '1101';
                        }
                    } else {
                        $p['sv_ciudad']        = $munDest !== '' ? $munDest : 'SAN SALVADOR';
                        $p['sv_depto_iso']     = 'SS';
                        $p['sv_codigo_postal'] = $cpDest !== '' ? $cpDest : '1101';
                    }
                }

                // Determinar código de moneda normalizado (CRC, USD, NIO, GTQ, COP, MXN, HNL, UYU, ARS)
                $mCod = strtoupper(trim($p['moneda_codigo'] ?? ''));
                $idPais = (int)($p['id_pais'] ?? 0);
                if (empty($mCod) || in_array($mCod, ['NI', 'NIC'])) {
                    $mCod = ($idPais === 1) ? 'NIO' : (($idPais === 2) ? 'CRC' : (($idPais === 6 || $idPais === 10) ? 'GTQ' : (($idPais === 3) ? 'COP' : 'CRC')));
                } elseif (in_array($mCod, ['CR', 'CRI'])) {
                    $mCod = 'CRC';
                } elseif (in_array($mCod, ['GUAT', 'GUATL', 'GT'])) {
                    $mCod = 'GTQ';
                } elseif (in_array($mCod, ['CO', 'COL'])) {
                    $mCod = 'COP';
                } elseif (in_array($mCod, ['SLV', 'SV', 'PAN', 'PA', 'EC'])) {
                    $mCod = 'USD';
                } elseif (in_array($mCod, ['MX', 'MEX'])) {
                    $mCod = 'MXN';
                } elseif (in_array($mCod, ['HND', 'HN'])) {
                    $mCod = 'HNL';
                } elseif (in_array($mCod, ['URY', 'UY'])) {
                    $mCod = 'UYU';
                } elseif (in_array($mCod, ['ARS', 'AR'])) {
                    $mCod = 'ARS';
                }
                $p['moneda_codigo'] = $mCod ?: 'CRC';
            }
            unset($p);

            return $pedidos;
        } catch (Exception $e) {
            error_log('Error en PedidosModel::obtenerPedidosParaEtiquetas: ' . $e->getMessage());
            return [];
        }
    }
}

if (!class_exists('PedidoModel', false)) {
    class_alias('PedidosModel', 'PedidoModel');
}

