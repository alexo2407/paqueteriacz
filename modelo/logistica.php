<?php
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/pedido.php';
require_once __DIR__ . '/auditoria.php';

class LogisticaModel {

    /**
     * Producto que debe ubicarse siempre al final (última columna de producto) en reportes Excel.
     */
    public const PRODUCTO_ID_SIEMPRE_ULTIMO = 152;

    /**
     * Obtener notificaciones (cambios recientes) de los pedidos del usuario.
     * Se basa en la tabla auditoria_cambios unida con pedidos.
     * 
     * @param int $userId ID del usuario
     * @param int $limit Límite de resultados
     * @param bool $filterByProveedor Si true, filtra por id_proveedor; si false, por id_cliente
     */
    public static function obtenerNotificacionesCliente($userId, $limit = 20, $filterByProveedor = false) {
        try {
            $db = (new Conexion())->conectar();
            
            $filterField = $filterByProveedor ? 'p.id_proveedor' : 'p.id_cliente';
            
            $sql = "SELECT 
                        a.id AS auditoria_id,
                        a.accion,
                        a.datos_anteriores,
                        a.datos_nuevos,
                        a.created_at,
                        p.id AS pedido_id,
                        p.numero_orden,
                        p.destinatario
                    FROM auditoria_cambios a
                    INNER JOIN pedidos p ON a.id_registro = p.id
                    WHERE a.tabla = 'pedidos' 
                    AND {$filterField} = :user_id
                    AND (a.accion = 'actualizar' OR a.accion = 'crear')
                    ORDER BY a.created_at DESC
                    LIMIT :limit";

            $stmt = $db->prepare($sql);
            $stmt->bindParam(':user_id', $userId, PDO::PARAM_INT);
            $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            
            $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($resultados as &$row) {
                if (!empty($row['datos_anteriores'])) {
                    $row['datos_anteriores'] = json_decode($row['datos_anteriores'], true);
                }
                if (!empty($row['datos_nuevos'])) {
                    $row['datos_nuevos'] = json_decode($row['datos_nuevos'], true);
                }
            }
            return $resultados;

        } catch (Exception $e) {
            error_log("Error al obtener notificaciones logistica: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener historial de pedidos con filtros
     * 
     * @param int $userId ID del usuario
     * @param array $filtros Filtros: fecha_desde, fecha_hasta, search, id_cliente, id_estado
     * @param bool $filterByProveedor Si true, filtra por id_proveedor; si false, por id_cliente
     * @param int|null $limit Límite (null = sin límite)
     * @param int $offset Offset para paginación
     * @param bool $excluirEstadosFinales Si true, excluye estados finales
     */
    public static function obtenerHistorialCliente($userId, $filtros = [], $filterByProveedor = false, $limit = null, $offset = 0, $excluirEstadosFinales = false) {
        try {
            $db = (new Conexion())->conectar();
            
            $filterField = $filterByProveedor ? 'p.id_proveedor' : 'p.id_cliente';
            
            $sql = "SELECT 
                        p.id,
                        p.numero_orden,
                        p.id_estado,
                        p.fecha_ingreso,
                        p.fecha_entrega,
                        p.fecha_liquidacion,
                        p.destinatario,
                        p.telefono,
                        p.direccion,
                        p.zona,
                        p.codigo_postal,
                        p.precio_total_local,
                        p.comentario,
                        p.id_cliente,
                        p.id_proveedor,
                        p.id_pais,
                        p.id_moneda,
                        p.Location,
                        p.betweenStreets,
                        p.departmentName,
                        p.municipalitiesName,
                        p.postalCode,
                        p.courier_service,
                        p.numero_traking,
                        ep.nombre_estado AS estado,
                        m.codigo AS moneda,
                        pa.nombre AS nombre_pais,
                        d.nombre AS nombre_departamento,
                        mu.nombre AS nombre_municipio,
                        b.nombre AS nombre_barrio,
                        uc.nombre AS nombre_cliente,
                        up.nombre AS nombre_proveedor
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                    LEFT JOIN monedas m ON p.id_moneda = m.id
                    LEFT JOIN paises pa ON p.id_pais = pa.id
                    -- Homologación via codigo_postal: resuelve depto/muni cuando las FKs del pedido son NULL
                    LEFT JOIN (
                        SELECT MIN(id) AS id,
                               codigo_postal,
                               MIN(id_departamento) AS id_departamento,
                               MIN(id_municipio)    AS id_municipio
                        FROM codigos_postales
                        WHERE id_departamento IS NOT NULL
                        GROUP BY codigo_postal
                    ) cp_hom ON cp_hom.codigo_postal = p.codigo_postal
                    LEFT JOIN departamentos d  ON d.id  = COALESCE(p.id_departamento, cp_hom.id_departamento)
                    LEFT JOIN municipios    mu ON mu.id = COALESCE(p.id_municipio,    cp_hom.id_municipio)
                    LEFT JOIN barrios       b  ON b.id  = p.id_barrio
                    LEFT JOIN usuarios uc ON p.id_cliente  = uc.id
                    LEFT JOIN usuarios up ON p.id_proveedor = up.id
                    WHERE {$filterField} = :user_id";
            
            $params = [':user_id' => $userId];

            if (!empty($filtros['fecha_desde'])) {
                $sql .= " AND p.fecha_ingreso >= :fecha_desde";
                $params[':fecha_desde'] = $filtros['fecha_desde'] . ' 00:00:00';
            }
            if (!empty($filtros['fecha_hasta'])) {
                $sql .= " AND p.fecha_ingreso <= :fecha_hasta";
                $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
            }
            if (!empty($filtros['search'])) {
                $sql .= " AND (CAST(p.numero_orden AS CHAR) LIKE :search1 OR p.destinatario LIKE :search2 OR p.telefono LIKE :search3)";
                $searchVal = '%' . $filtros['search'] . '%';
                $params[':search1'] = $searchVal;
                $params[':search2'] = $searchVal;
                $params[':search3'] = $searchVal;
            }
            if (!empty($filtros['id_cliente']) && (int)$filtros['id_cliente'] > 0) {
                $sql .= " AND p.id_cliente = :id_cliente";
                $params[':id_cliente'] = (int)$filtros['id_cliente'];
            }
            if (!empty($filtros['id_estado']) && (int)$filtros['id_estado'] > 0) {
                $sql .= " AND p.id_estado = :id_estado";
                $params[':id_estado'] = (int)$filtros['id_estado'];
            }
            
            if ($excluirEstadosFinales) {
                // Tab "En Proceso": mostrar pedidos activos reales
                // Incluir: En bodega (1), En ruta o proceso (2) y Reprogramado (4)
                $sql .= " AND p.id_estado IN (1, 2, 4)";
            }

            $sql .= " ORDER BY p.fecha_ingreso DESC";
            
            if ($limit !== null) {
                $sql .= " LIMIT :limit OFFSET :offset";
                $params[':limit'] = (int)$limit;
                $params[':offset'] = (int)$offset;
            }

            $stmt = $db->prepare($sql);

            // Bind enteros por separado para evitar problemas con LIMIT/OFFSET en PDO
            foreach ($params as $key => $val) {
                if ($key === ':limit' || $key === ':offset' || $key === ':id_cliente' || $key === ':id_estado' || $key === ':user_id') {
                    $stmt->bindValue($key, (int)$val, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($key, $val);
                }
            }
            $stmt->execute();
            
            return $stmt->fetchAll(PDO::FETCH_ASSOC);

        } catch (Exception $e) {
            error_log("Error al obtener historial logistica: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Contar total de pedidos para paginación
     */
    public static function contarPedidos($userId, $filtros = [], $filterByProveedor = false, $excluirEstadosFinales = false) {
        try {
            $db = (new Conexion())->conectar();
            
            $filterField = $filterByProveedor ? 'p.id_proveedor' : 'p.id_cliente';
            
            $sql = "SELECT COUNT(*) as total
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                    WHERE {$filterField} = :user_id";
            
            $params = [':user_id' => $userId];

            if (!empty($filtros['fecha_desde'])) {
                $sql .= " AND p.fecha_ingreso >= :fecha_desde";
                $params[':fecha_desde'] = $filtros['fecha_desde'] . ' 00:00:00';
            }
            if (!empty($filtros['fecha_hasta'])) {
                $sql .= " AND p.fecha_ingreso <= :fecha_hasta";
                $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
            }
            if (!empty($filtros['search'])) {
                $sql .= " AND (CAST(p.numero_orden AS CHAR) LIKE :search1 OR p.destinatario LIKE :search2 OR p.telefono LIKE :search3)";
                $searchVal = '%' . $filtros['search'] . '%';
                $params[':search1'] = $searchVal;
                $params[':search2'] = $searchVal;
                $params[':search3'] = $searchVal;
            }
            if (!empty($filtros['id_cliente']) && (int)$filtros['id_cliente'] > 0) {
                $sql .= " AND p.id_cliente = :id_cliente";
                $params[':id_cliente'] = (int)$filtros['id_cliente'];
            }
            if (!empty($filtros['id_estado']) && (int)$filtros['id_estado'] > 0) {
                $sql .= " AND p.id_estado = :id_estado";
                $params[':id_estado'] = (int)$filtros['id_estado'];
            }
            
            if ($excluirEstadosFinales) {
                // Tab "En Proceso": mostrar pedidos activos reales
                // Incluir: En bodega (1), En ruta o proceso (2) y Reprogramado (4)
                $sql .= " AND p.id_estado IN (1, 2, 4)";
            }

            $stmt = $db->prepare($sql);
            foreach ($params as $key => $val) {
                if ($key === ':id_cliente' || $key === ':id_estado' || $key === ':user_id') {
                    $stmt->bindValue($key, (int)$val, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($key, $val);
                }
            }
            $stmt->execute();
            
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return (int)($result['total'] ?? 0);

        } catch (Exception $e) {
            error_log("Error al contar pedidos logistica: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Obtener clientes únicos que tienen pedidos con este proveedor / asignados al usuario
     */
    public static function obtenerClientesDelProveedor($userId, $filterByProveedor = false) {
        try {
            $db = (new Conexion())->conectar();
            $filterField = $filterByProveedor ? 'p.id_proveedor' : 'p.id_cliente';
            $sql = "SELECT DISTINCT uc.id, uc.nombre
                    FROM pedidos p
                    INNER JOIN usuarios uc ON p.id_cliente = uc.id
                    WHERE {$filterField} = :user_id
                    ORDER BY uc.nombre ASC";
            $stmt = $db->prepare($sql);
            $stmt->bindParam(':user_id', $userId, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("Error al obtener clientes logistica: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener historial de cambios de una orden específica con nombres de usuario
     */
    public static function obtenerHistorialCambiosPedido($pedidoId) {
        return AuditoriaModel::listarPorRegistro('pedidos', $pedidoId);
    }

    /**
     * Obtener pedidos liquidados (estado ID 14 = "Entregado – liquidado")
     * filtrados por rango de fecha_liquidacion y opcionalmente por id_cliente.
     *
     * @param int   $userId           ID del usuario actual
     * @param bool  $filterByProveedor Si true, filtra por id_proveedor; si false, por id_cliente
     * @param array $filtros           Claves soportadas: liq_desde, liq_hasta, search, id_cliente
     * @param int   $limit
     * @param int   $offset
     * @return array ['rows' => [...], 'total' => int, 'suma' => float]
     */
    public static function obtenerLiquidados(int $userId, bool $filterByProveedor, array $filtros = [], int $limit = 50, int $offset = 0): array
    {
        try {
            $db = (new Conexion())->conectar();
            $filterField = $filterByProveedor ? 'p.id_proveedor' : 'p.id_cliente';

            $where  = ["{$filterField} = :user_id", "p.id_estado = 14"];
            $params = [':user_id' => $userId];

            if (!empty($filtros['liq_desde'])) {
                $where[]            = 'p.fecha_liquidacion >= :liq_desde';
                $params[':liq_desde'] = $filtros['liq_desde'];
            }
            if (!empty($filtros['liq_hasta'])) {
                $where[]            = 'p.fecha_liquidacion <= :liq_hasta';
                $params[':liq_hasta'] = $filtros['liq_hasta'];
            }
            if (!empty($filtros['search'])) {
                $where[] = '(CAST(p.numero_orden AS CHAR) LIKE :search OR p.destinatario LIKE :search2)';
                $params[':search']  = '%' . $filtros['search'] . '%';
                $params[':search2'] = '%' . $filtros['search'] . '%';
            }
            if (!empty($filtros['id_cliente']) && (int)$filtros['id_cliente'] > 0) {
                $where[]              = 'p.id_cliente = :id_cliente';
                $params[':id_cliente'] = (int)$filtros['id_cliente'];
            }

            $whereStr = 'WHERE ' . implode(' AND ', $where);

            // Total count + suma
            $stmtAgg = $db->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(p.precio_total_local),0) AS suma
                FROM pedidos p $whereStr");
            foreach ($params as $k => $v) $stmtAgg->bindValue($k, $v);
            $stmtAgg->execute();
            $agg = $stmtAgg->fetch(PDO::FETCH_ASSOC);

            // Rows
            $sql = "SELECT p.id, p.numero_orden, p.destinatario, p.telefono, p.fecha_ingreso,
                           p.fecha_liquidacion, p.precio_total_local,
                           ep.nombre_estado AS estado,
                           m.codigo AS moneda,
                           uc.nombre AS nombre_cliente,
                           up.nombre AS nombre_proveedor
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON p.id_estado = ep.id
                    LEFT JOIN monedas m ON p.id_moneda = m.id
                    LEFT JOIN usuarios uc ON p.id_cliente = uc.id
                    LEFT JOIN usuarios up ON p.id_proveedor = up.id
                    $whereStr
                    ORDER BY p.fecha_liquidacion DESC, p.id DESC
                    LIMIT :limit OFFSET :offset";

            $stmt = $db->prepare($sql);
            foreach ($params as $k => $v) $stmt->bindValue($k, $v);
            $stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();

            return [
                'rows'  => $stmt->fetchAll(PDO::FETCH_ASSOC),
                'total' => (int)($agg['total'] ?? 0),
                'suma'  => (float)($agg['suma']  ?? 0),
            ];

        } catch (Exception $e) {
            error_log('Error obtenerLiquidados: ' . $e->getMessage());
            return ['rows' => [], 'total' => 0, 'suma' => 0.0];
        }
    }

    /**
     * Obtener todos los estados disponibles de la tabla estados_pedidos
     */
    public static function obtenerEstados() {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->query("SELECT id, nombre_estado FROM estados_pedidos ORDER BY nombre_estado ASC");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("Error al obtener estados: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener ID de estado por nombre
     */
    public static function obtenerIdEstadoPorNombre($nombre) {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT id FROM estados_pedidos WHERE nombre_estado = :nombre LIMIT 1");
            $stmt->execute([':nombre' => $nombre]);
            $id = $stmt->fetchColumn();
            
            if ($id) return $id;
            
            $stmt = $db->prepare("SELECT id FROM estados_pedidos WHERE nombre_estado LIKE :nombre LIMIT 1");
            $stmt->execute([':nombre' => $nombre]);
            return $stmt->fetchColumn();
            
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Actualizar estado de un pedido con auditoría y movimientos de stock.
     */
    public static function actualizarEstado($pedidoId, $nuevoEstado, $observaciones, $usuarioId, $fechaEntrega = null, $fechaLiquidacion = null, $fecha_registro = null) {
        require_once __DIR__ . '/../services/PedidoService.php';
        require_once __DIR__ . '/../utils/permissions.php';
        try {
            $db = (new Conexion())->conectar();
            
            $idEstadoNuevo = self::obtenerIdEstadoPorNombre($nuevoEstado);
            if (!$idEstadoNuevo) {
                throw new Exception("Estado inválido: $nuevoEstado");
            }
 
            $pedidoActual = PedidosModel::obtenerPedidoPorId($pedidoId);
            if (!$pedidoActual) {
                throw new Exception("Pedido no encontrado");
            }
 
            // Completar con hora actual si las fechas manuales solo contienen "YYYY-MM-DD" (10 caracteres)
            // Esto evita que por defecto queden grabadas a las 00:00:00, generando desconexión con los clientes.
            if (!empty($fechaEntrega) && strlen(trim($fechaEntrega)) === 10) {
                $fechaEntrega = trim($fechaEntrega) . ' ' . date('H:i:s');
            }
            if (!empty($fechaLiquidacion) && strlen(trim($fechaLiquidacion)) === 10) {
                $fechaLiquidacion = trim($fechaLiquidacion) . ' ' . date('H:i:s');
            }

            $db->beginTransaction();

            // Bloquear fila para evitar condiciones de carrera y validar estado vivo
            $stmtLock = $db->prepare('SELECT id, id_estado FROM pedidos WHERE id = :id FOR UPDATE');
            $stmtLock->execute([':id' => $pedidoId]);
            $lockedRow = $stmtLock->fetch(PDO::FETCH_ASSOC);

            $estadoActualLocked = (int)($lockedRow['id_estado'] ?? $pedidoActual['id_estado'] ?? 0);
            if (!canTransitionFromDeliveredState($estadoActualLocked, (int)$idEstadoNuevo, null, (int)$usuarioId)) {
                $db->rollBack();
                error_log("LogisticaModel::actualizarEstado bloqueado: usuario {$usuarioId} intentó cambiar pedido {$pedidoId} de estado {$estadoActualLocked} a {$idEstadoNuevo}.");
                return false;
            }

            // Aplicar movimientos de stock según nuevo estado
            PedidoService::aplicarStockPorEstado($pedidoId, (int)$idEstadoNuevo, (int)$usuarioId, $db);
 
            // 1. Actualizar estado (+ fechas si aplican)
            $sql = "UPDATE pedidos SET id_estado = :id_estado";
            $params = [':id_estado' => $idEstadoNuevo, ':id' => $pedidoId];
            
            if (!empty($fechaEntrega)) {
                $sql .= ", fecha_entrega = :fecha_entrega";
                $params[':fecha_entrega'] = $fechaEntrega;
            }

            if (!empty($fechaLiquidacion)) {
                $sql .= ", fecha_liquidacion = :fecha_liquidacion";
                $params[':fecha_liquidacion'] = $fechaLiquidacion;
            }
            
            $sql .= " WHERE id = :id";
            // Comunicar usuario y observaciones al trigger after_pedido_update_estado
            $db->prepare("SET @current_user_id = :uid, @current_observaciones = :obs, @current_created_at = :cat")
               ->execute([':uid' => (int)$usuarioId, ':obs' => $observaciones ?: null, ':cat' => $fecha_registro ?: null]);

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
 
            $datosAnteriores = [
                'id_estado'         => $pedidoActual['id_estado'],
                'estado'            => $pedidoActual['nombre_estado'],
                'fecha_entrega'     => $pedidoActual['fecha_entrega'],
                'fecha_liquidacion' => $pedidoActual['fecha_liquidacion'] ?? null,
            ];
            
            $datosNuevos = [
                'id_estado'     => $idEstadoNuevo,
                'estado'        => $nuevoEstado,
                'observaciones' => $observaciones
            ];
            
            if (!empty($fechaEntrega)) {
                $datosNuevos['fecha_entrega'] = $fechaEntrega;
            }

            if (!empty($fechaLiquidacion)) {
                $datosNuevos['fecha_liquidacion'] = $fechaLiquidacion;
            }
 
            AuditoriaModel::registrar(
                'pedidos',
                $pedidoId,
                'actualizar',
                $usuarioId,
                $datosAnteriores,
                $datosNuevos
            );

            $db->commit();

            // [Webhook] Notificar cambio de estado a API externo
            try {
                require_once __DIR__ . '/webhook.php';
                WebhookModel::dispararPorPedidoId((int)$pedidoId, (int)$idEstadoNuevo, $observaciones ?? null);
            } catch (Exception $webEx) {
                error_log("[Webhook] Error en actualizarEstado pedido $pedidoId: " . $webEx->getMessage());
            }

            // ── Crear notificación logística ──────────────────────────────────
            try {
                require_once __DIR__ . '/logistica_notification.php';

                $estadoAnteriorNombre = $pedidoActual['nombre_estado'] ?? ($datosAnteriores['estado'] ?? '');
                $titulo  = "Pedido #{$pedidoActual['numero_orden']} → {$nuevoEstado}";
                $mensaje = $observaciones ?: '';
                $payload = [
                    'estado_anterior' => $estadoAnteriorNombre,
                    'estado_nuevo'    => $nuevoEstado,
                    'numero_orden'    => $pedidoActual['numero_orden'] ?? '',
                ];

                // Recopilar destinatarios únicos (cliente + proveedor + admins)
                $destinatarios = [];

                $idClientePedido   = (int)($pedidoActual['id_cliente']   ?? 0);
                $idProveedorPedido = (int)($pedidoActual['id_proveedor'] ?? 0);

                if ($idClientePedido > 0) {
                    $destinatarios[$idClientePedido] = true;
                }
                if ($idProveedorPedido > 0) {
                    $destinatarios[$idProveedorPedido] = true;
                }

                // Obtener IDs de todos los usuarios con rol admin
                try {
                    $dbNotif = (new Conexion())->conectar();
                    // Busca admins por la tabla usuarios_roles o por el campo rol
                    $stmtAdmins = $dbNotif->prepare("
                        SELECT DISTINCT u.id
                        FROM usuarios u
                        INNER JOIN usuarios_roles ur ON ur.id_usuario = u.id
                        INNER JOIN roles r ON r.id = ur.id_rol
                        WHERE r.nombre = :rolAdmin
                    ");
                    $stmtAdmins->execute([':rolAdmin' => defined('ROL_NOMBRE_ADMIN') ? ROL_NOMBRE_ADMIN : 'Administrador']);
                    foreach ($stmtAdmins->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
                        $destinatarios[(int)$adminId] = true;
                    }
                } catch (Exception $eAdmins) {
                    error_log("[LogisticaNotification] No se pudieron obtener admins: " . $eAdmins->getMessage());
                }

                // Crear una notificación por cada destinatario único
                foreach (array_keys($destinatarios) as $uid) {
                    LogisticaNotificationModel::agregar(
                        $uid, 'estado_cambiado',
                        $titulo, $mensaje, $pedidoId, $payload
                    );
                }

            } catch (Exception $notifEx) {
                // No bloquear el flujo principal por errores de notificación
                error_log("[LogisticaNotification] Error al crear notif: " . $notifEx->getMessage());
            }


            return true;

        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) $db->rollBack();
            error_log("Error actualizarEstado logistica: " . $e->getMessage());
            return false;
        }
    }


    // ─────────────────────────────────────────────────────────────────────────
    // Bulk update — comentario y/o estado
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Valida un conjunto de filas sin modificar la BD.
     *
     * @param  array $rows          Filas parseadas por BulkParser::parseFile()
     * @param  int   $userId        ID del usuario actual
     * @param  bool  $isProveedor   true si el usuario es Cliente (Proveedor logístico)
     * @return array {rows_validadas, errores, advertencias, summary}
     */
    public static function bulkPreview(array $rows, int $userId, bool $isProveedor, bool $isAdmin = false): array
    {
        require_once __DIR__ . '/../utils/permissions.php';
        $db = (new Conexion())->conectar();

        // ── 1. Recopilar identificadores de las filas ──────────────────────
        $idPedidos    = [];
        $numOrden     = [];

        foreach ($rows as $row) {
            $ip = isset($row['id_pedido'])    && $row['id_pedido']    !== null ? (int)$row['id_pedido']    : null;
            $no = isset($row['numero_orden']) && $row['numero_orden'] !== null ? (string)$row['numero_orden'] : null;
            if ($ip) $idPedidos[] = $ip;
            if ($no) $numOrden[]  = $no;
        }

        // ── 2. Consulta batch a pedidos ────────────────────────────────────
        $pedidosById    = [];
        $pedidosByOrden = [];

        if (!empty($idPedidos)) {
            $ph   = implode(',', array_fill(0, count($idPedidos), '?'));
            $stmt = $db->prepare("SELECT id, numero_orden, id_proveedor, id_cliente, id_estado, comentario, numero_traking FROM pedidos WHERE id IN ($ph)");
            $stmt->execute($idPedidos);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $pedidosById[(int)$p['id']] = $p;
            }
        }

        if (!empty($numOrden)) {
            $ph   = implode(',', array_fill(0, count($numOrden), '?'));
            $sql  = "SELECT id, numero_orden, id_proveedor, id_cliente, id_estado, comentario, numero_traking FROM pedidos WHERE CAST(numero_orden AS CHAR) IN ($ph)";
            if ($isProveedor) {
                $sql .= ' AND id_proveedor = ?';
                $params = array_merge($numOrden, [$userId]);
            } else {
                $params = $numOrden;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $key = (string)$p['numero_orden'];
                if (isset($pedidosByOrden[$key])) {
                    $pedidosByOrden[$key] = 'AMBIGUO'; // más de un pedido con ese número
                } else {
                    $pedidosByOrden[$key] = $p;
                }
            }
        }

        // ── 3. Cargar todos los estados en memoria ─────────────────────────
        // normalizeEstado: unifica guión largo Unicode (–, U+2013) con guión normal (-)
        // para que Excel no rompa el match al editar el CSV/XLSX.
        $normalizeEstado = fn(string $s): string =>
            strtolower(str_replace("\xE2\x80\x93", '-', trim($s)));  // E2 80 93 = –

        $estadosByNombre = [];
        $estadosById     = [];
        $stmtE = $db->query("SELECT id, nombre_estado FROM estados_pedidos");
        foreach ($stmtE->fetchAll(PDO::FETCH_ASSOC) as $e) {
            // Indexar con la clave normalizada (guión largo → guión normal)
            $estadosByNombre[$normalizeEstado($e['nombre_estado'])] = (int)$e['id'];
            $estadosById[(int)$e['id']] = trim($e['nombre_estado']);
        }

        // ── 4. Validar cada fila ───────────────────────────────────────────
        $rowsValidadas = [];
        $errores       = [];
        $advertencias  = [];

        foreach ($rows as $row) {
            $line = $row['_line'] ?? '?';
            $ip   = isset($row['id_pedido'])    && $row['id_pedido']    !== null ? (int)$row['id_pedido'] : null;
            $no   = isset($row['numero_orden']) && $row['numero_orden'] !== null ? (string)$row['numero_orden'] : null;
            $comentario    = $row['comentario']    ?? null;
            // Normalizar nombre de estado del Excel (guión largo → guión normal)
            $estadoNombre  = isset($row['estado']) ? $normalizeEstado((string)$row['estado']) : null;
            $idEstadoRaw   = isset($row['id_estado']) && $row['id_estado'] !== null ? (int)$row['id_estado'] : null;
            $motivo        = $row['motivo']          ?? null;
            $fechaEntrega     = isset($row['fecha_entrega'])     && $row['fecha_entrega']     !== null ? trim((string)$row['fecha_entrega'])     : null;
            $fechaLiquidacion = isset($row['fecha_liquidacion']) && $row['fecha_liquidacion'] !== null ? trim((string)$row['fecha_liquidacion']) : null;
            $numeroTraking    = isset($row['numero_traking'])    && $row['numero_traking']    !== null ? trim((string)$row['numero_traking'])    : null;
            if ($numeroTraking === '') $numeroTraking = null;

            // Validar formato de fechas (acepta YYYY-MM-DD)
            if ($fechaEntrega !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaEntrega)) {
                $errores[] = "Línea {$line}: fecha_entrega '{$fechaEntrega}' no es válida. Use YYYY-MM-DD (ej: 2026-03-15).";
                continue;
            }
            if ($fechaLiquidacion !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaLiquidacion)) {
                $errores[] = "Línea {$line}: fecha_liquidacion '{$fechaLiquidacion}' no es válida. Use YYYY-MM-DD (ej: 2026-03-15).";
                continue;
            }

            // Sin identificador
            if ($ip === null && $no === null) {
                $errores[] = "Línea {$line}: Falta id_pedido y numero_orden.";
                continue;
            }

            // Sin campo a actualizar
            if ($comentario === null && $estadoNombre === null && $idEstadoRaw === null && $numeroTraking === null) {
                $errores[] = "Línea {$line}: Debe incluir al menos comentario, estado, id_estado o numero_traking.";
                continue;
            }

            // Resolver pedido
            $pedido = null;
            if ($ip !== null) {
                $pedido = $pedidosById[$ip] ?? null;
                if ($pedido === null) {
                    $errores[] = "Línea {$line}: id_pedido {$ip} no existe.";
                    continue;
                }
            } else {
                $match = $pedidosByOrden[$no] ?? null;
                if ($match === null) {
                    $errores[] = "Línea {$line}: numero_orden {$no} no existe.";
                    continue;
                }
                if ($match === 'AMBIGUO') {
                    $errores[] = "Línea {$line}: numero_orden {$no} pertenece a más de un pedido — use id_pedido.";
                    continue;
                }
                $pedido = $match;
            }

            // Verificar propiedad si es proveedor
            if ($isProveedor && (int)$pedido['id_proveedor'] !== $userId) {
                $errores[] = "Línea {$line}: El pedido {$pedido['id']} no pertenece a su cuenta.";
                continue;
            }

            // Validar comentario
            $nuevoComentario = null;
            if ($comentario !== null) {
                if (strlen($comentario) > 500) {
                    $errores[] = "Línea {$line}: Comentario excede 500 caracteres (" . strlen($comentario) . ").";
                    continue;
                }
                $nuevoComentario = $comentario;
                if ($nuevoComentario === (string)($pedido['comentario'] ?? '')) {
                    $advertencias[] = "Línea {$line}: Comentario idéntico al actual (sin cambio).";
                }
            }

            // Validar estado
            $nuevoIdEstado = null;
            if ($idEstadoRaw !== null) {
                if (!isset($estadosById[$idEstadoRaw])) {
                    $validos = implode(', ', array_values($estadosById));
                    $errores[] = "Línea {$line}: id_estado {$idEstadoRaw} no existe. IDs válidos: {$validos}";
                    continue;
                }
                $nuevoIdEstado = $idEstadoRaw;
            } elseif ($estadoNombre !== null && $estadoNombre !== '') {
                if (!isset($estadosByNombre[$estadoNombre])) {
                    $validos = implode(', ', array_keys($estadosByNombre));
                    $errores[] = "Línea {$line}: Estado \"{$row['estado']}\" no reconocido. Válidos: {$validos}";
                    continue;
                }
                $nuevoIdEstado = $estadosByNombre[$estadoNombre];
            }

            if ($nuevoIdEstado !== null && !$isAdmin && !canTransitionFromDeliveredState((int)$pedido['id_estado'], (int)$nuevoIdEstado, 0)) {
                $errores[] = "Línea {$line}: Pedido #{$pedido['numero_orden']} ya está entregado; solo un Administrador puede cambiarlo a otro estado.";
                continue;
            }

            if ($nuevoIdEstado !== null && $nuevoIdEstado === (int)$pedido['id_estado']) {
                $advertencias[] = "Línea {$line}: Estado idéntico al actual (sin cambio).";
            }

            $rowsValidadas[] = [
                '_line'             => $line,
                'id_pedido'         => (int)$pedido['id'],
                'numero_orden'      => $pedido['numero_orden'],
                'comentario_anterior' => $pedido['comentario'],
                'estado_anterior_id'  => $pedido['id_estado'],
                'traking_anterior'    => $pedido['numero_traking'] ?? null,
                'nuevo_comentario'    => $nuevoComentario,
                'nuevo_id_estado'     => $nuevoIdEstado,
                'nuevo_traking'       => $numeroTraking,
                'motivo'              => $motivo,
                'fecha_entrega'       => $fechaEntrega,
                'fecha_liquidacion'   => $fechaLiquidacion,
            ];
        }

        $totalFilas = count($rows);
        $totalErr   = count($errores);
        $totalWarn  = count($advertencias);
        $totalOk    = count($rowsValidadas);

        return [
            'rows_validadas' => $rowsValidadas,
            'errores'        => $errores,
            'advertencias'   => $advertencias,
            'summary'        => [
                'total'        => $totalFilas,
                'validas'      => $totalOk,
                'errores'      => $totalErr,
                'advertencias' => $totalWarn,
            ],
        ];
    }

    /**
     * Aplica las actualizaciones validadas en una transacción atómica.
     *
     * @param  array  $rowsValidadas  Salida de bulkPreview()['rows_validadas']
     * @param  int    $userId
     * @param  string $archivoNombre  Nombre original del archivo (para log)
     * @return array  {total, actualizados, sin_cambios, fallidos, failed_rows}
     */
    public static function bulkCommit(array $rowsValidadas, int $userId, string $archivoNombre = 'bulk', bool $isAdmin = false): array
    {
        require_once __DIR__ . '/auditoria.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $db = (new Conexion())->conectar();
        $db->beginTransaction();

        $actualizados = 0;
        $sinCambios   = 0;
        $fallidos     = 0;
        $failedRows   = [];
        $webhooksPendientes = [];

        try {
            $stmtTrigger = $db->prepare("SET @current_user_id = :uid, @current_observaciones = :obs, @current_created_at = :cat");
            $stmtLockEstado = $db->prepare('SELECT id_estado FROM pedidos WHERE id = :id FOR UPDATE');

            foreach ($rowsValidadas as $row) {
                $idPedido         = (int)$row['id_pedido'];
                $nuevoComentario  = $row['nuevo_comentario'];
                $nuevoIdEstado    = $row['nuevo_id_estado'];
                $nuevoTraking     = $row['nuevo_traking'] ?? null;   // null = no se toca el campo
                $fechaEntrega     = $row['fecha_entrega']     ?? null;
                $fechaLiquidacion = $row['fecha_liquidacion'] ?? null;

                // Determinar si hay cambios reales
                $hayCambio = ($nuevoComentario !== null && $nuevoComentario !== (string)($row['comentario_anterior'] ?? ''))
                          || ($nuevoIdEstado  !== null && $nuevoIdEstado  !== (int)($row['estado_anterior_id'] ?? 0))
                          || ($nuevoTraking   !== null && $nuevoTraking   !== (string)($row['traking_anterior'] ?? ''))
                          || $fechaEntrega     !== null
                          || $fechaLiquidacion !== null;

                if (!$hayCambio) {
                    $sinCambios++;
                    continue;
                }

                // Revalidar contra estado vivo en BD: solo Admin puede sacar un pedido de Entregado (3) o Entregado – liquidado (14)
                if ($nuevoIdEstado !== null && !$isAdmin) {
                    $stmtLockEstado->execute([':id' => $idPedido]);
                    $estadoVivo = $stmtLockEstado->fetchColumn();
                    if ($estadoVivo !== false && !canTransitionFromDeliveredState((int)$estadoVivo, (int)$nuevoIdEstado, 0)) {
                        $fallidos++;
                        $failedRows[] = "Fila {$row['_line']}: pedido #{$row['numero_orden']} — " . getDeliveredStateAdminOnlyMessage();
                        continue;
                    }
                }

                // Construir SET dinámico
                $sets   = [];
                $params = [];

                if ($nuevoComentario !== null) {
                    $sets[]                = 'comentario = :comentario';
                    $params[':comentario'] = $nuevoComentario;
                }
                if ($nuevoIdEstado !== null) {
                    $sets[]              = 'id_estado = :id_estado';
                    $params[':id_estado'] = $nuevoIdEstado;
                }
                if ($nuevoTraking !== null) {
                    $sets[]                   = 'numero_traking = :numero_traking';
                    $params[':numero_traking'] = $nuevoTraking;
                }
                if ($fechaEntrega !== null) {
                    $sets[]                 = 'fecha_entrega = :fecha_entrega';
                    $params[':fecha_entrega'] = $fechaEntrega;
                }
                if ($fechaLiquidacion !== null) {
                    $sets[]                      = 'fecha_liquidacion = :fecha_liquidacion';
                    $params[':fecha_liquidacion']  = $fechaLiquidacion;
                }

                $params[':id'] = $idPedido;
                $sql = 'UPDATE pedidos SET ' . implode(', ', $sets) . ' WHERE id = :id';

                $stmt = $db->prepare($sql);
                // Comunicar usuario y observaciones al trigger after_pedido_update_estado
                if ($nuevoIdEstado !== null) {
                    $stmtTrigger->execute([
                        ':uid' => (int)$userId, 
                        ':obs' => $row['motivo'] ?? null,
                        ':cat' => $row['fecha_registro'] ?? $row['created_at'] ?? null
                    ]);
                }
                $ok = $stmt->execute($params);

                if ($ok && $stmt->rowCount() > 0) {
                    $actualizados++;
                    
                    // Acumular webhook para disparar fuera de la transacción en lote
                    if ($nuevoIdEstado !== null) {
                        $webhooksPendientes[] = [
                            'id_pedido'       => $idPedido,
                            'numero_orden'    => $row['numero_orden'] ?? null,
                            'id_estado_nuevo' => $nuevoIdEstado,
                            'notes'           => $row['motivo'] ?? null,
                        ];
                    }

                    // Auditoría
                    $antes  = [];
                    $nuevos = [];
                    if ($nuevoComentario !== null) {
                        $antes['comentario']  = $row['comentario_anterior'];
                        $nuevos['comentario'] = $nuevoComentario;
                    }
                    if ($nuevoIdEstado !== null) {
                        $antes['id_estado']  = $row['estado_anterior_id'];
                        $nuevos['id_estado'] = $nuevoIdEstado;
                    }
                    if ($nuevoTraking !== null) {
                        $antes['numero_traking']  = $row['traking_anterior'];
                        $nuevos['numero_traking'] = $nuevoTraking;
                    }
                    if ($fechaEntrega !== null) {
                        $nuevos['fecha_entrega'] = $fechaEntrega;
                    }
                    if ($fechaLiquidacion !== null) {
                        $nuevos['fecha_liquidacion'] = $fechaLiquidacion;
                    }
                    if (!empty($row['motivo'])) {
                        $nuevos['motivo'] = $row['motivo'];
                    }
                    AuditoriaModel::registrar('pedidos', $idPedido, 'actualizar', $userId, $antes, $nuevos, $db);
                } else {
                    $fallidos++;
                    $failedRows[] = "Fila {$row['_line']}: pedido {$idPedido} — sin filas afectadas.";
                }
            }

            $db->commit();

            // Registrar en importaciones_csv
            try {
                $ins = $db->prepare("INSERT INTO importaciones_csv
                    (id_usuario, archivo_nombre, filas_totales, filas_exitosas, filas_error, estado)
                    VALUES (:uid, :arch, :total, :ok, :err, 'completado')");
                $total = count($rowsValidadas);
                $ins->execute([
                    ':uid'   => $userId,
                    ':arch'  => 'bulk_pedidos_' . $archivoNombre,
                    ':total' => $total,
                    ':ok'    => $actualizados,
                    ':err'   => $fallidos,
                ]);
            } catch (Exception $e) {
                error_log('BulkCommit log error: ' . $e->getMessage());
            }

            // [Webhook] Notificar cambios de estado en lote fuera de la transacción
            if (!empty($webhooksPendientes)) {
                try {
                    require_once __DIR__ . '/webhook.php';
                    WebhookModel::dispararLote($webhooksPendientes);
                } catch (\Throwable $webEx) {
                    error_log("[Webhook] Error en bulkCommit dispararLote: " . $webEx->getMessage());
                }
            }

        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('BulkCommit error: ' . $e->getMessage());
            return [
                'total'        => count($rowsValidadas),
                'actualizados' => 0,
                'sin_cambios'  => 0,
                'fallidos'     => count($rowsValidadas),
                'failed_rows'  => ['Error interno: ' . $e->getMessage()],
            ];
        }

        return [
            'total'        => count($rowsValidadas),
            'actualizados' => $actualizados,
            'sin_cambios'  => $sinCambios,
            'fallidos'     => $fallidos,
            'failed_rows'  => $failedRows,
        ];
    }

    /**
     * Ordena los productos de un pedido para que el producto configurado en
     * PRODUCTO_ID_SIEMPRE_ULTIMO quede siempre al final (última columna de producto).
     *
     * @param  array $productos  Lista de productos con clave 'id_producto'
     * @return array
     */
    public static function ordenarProductosParaExcel(array $productos): array
    {
        $otros      = [];
        $especiales = [];

        foreach ($productos as $prod) {
            if ((int)($prod['id_producto'] ?? 0) === self::PRODUCTO_ID_SIEMPRE_ULTIMO) {
                $especiales[] = $prod;
            } else {
                $otros[] = $prod;
            }
        }

        return array_merge($otros, $especiales);
    }

    /**
     * Obtener productos de un conjunto de pedidos en una sola query (sin N+1).
     *
     * @param  int[] $pedidoIds  Array con los IDs de pedidos a consultar
     * @return array             Mapa [pedido_id => "Producto A (x2), Producto B (x1)"]
     */
    public static function obtenerProductosPorPedidos(array $pedidoIds): array
    {
        if (empty($pedidoIds)) return [];

        try {
            $db  = (new Conexion())->conectar();
            $ph  = implode(',', array_fill(0, count($pedidoIds), '?'));
            $sql = "SELECT pp.id_pedido, pp.id_producto, pr.nombre, pp.cantidad
                    FROM pedidos_productos pp
                    INNER JOIN productos pr ON pr.id = pp.id_producto
                    WHERE pp.id_pedido IN ($ph)
                    ORDER BY pp.id_pedido, pr.nombre";

            $stmt = $db->prepare($sql);
            $stmt->execute(array_values($pedidoIds));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Agrupar por pedido y respetar orden especial para Excel
            $mapa = [];
            foreach ($rows as $r) {
                $pid = (int)$r['id_pedido'];
                $mapa[$pid][] = [
                    'id_producto' => (int)$r['id_producto'],
                    'nombre'      => $r['nombre'],
                    'cantidad'    => (int)$r['cantidad'],
                ];
            }

            // Ordenar y convertir arrays a string "Nombre (xCant)"
            return array_map(function ($items) {
                $ordenados = self::ordenarProductosParaExcel($items);
                $textos = array_map(
                    fn($item) => $item['nombre'] . ' (x' . $item['cantidad'] . ')',
                    $ordenados
                );
                return implode(', ', $textos);
            }, $mapa);

        } catch (Exception $e) {
            error_log('Error obtenerProductosPorPedidos: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener productos de un conjunto de pedidos como array estructurado.
     * Útil para generar columnas dinámicas en Excel.
     *
     * @param  int[] $pedidoIds
     * @return array  Mapa [pedido_id => [['id_producto' => int, 'nombre' => string, 'cantidad' => int], ...]]
     */
    public static function obtenerProductosPorPedidosDetallado(array $pedidoIds): array
    {
        if (empty($pedidoIds)) return [];

        try {
            $db  = (new Conexion())->conectar();
            $ph  = implode(',', array_fill(0, count($pedidoIds), '?'));
            $sql = "SELECT pp.id_pedido, pp.id_producto, pr.nombre, pp.cantidad
                    FROM pedidos_productos pp
                    INNER JOIN productos pr ON pr.id = pp.id_producto
                    WHERE pp.id_pedido IN ($ph)
                    ORDER BY pp.id_pedido, pr.nombre";

            $stmt = $db->prepare($sql);
            $stmt->execute(array_values($pedidoIds));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $mapa = [];
            foreach ($rows as $r) {
                $pid = (int)$r['id_pedido'];
                $mapa[$pid][] = [
                    'id_producto' => (int)$r['id_producto'],
                    'nombre'      => $r['nombre'],
                    'cantidad'    => (int)$r['cantidad'],
                ];
            }

            foreach ($mapa as $pid => $items) {
                $mapa[$pid] = self::ordenarProductosParaExcel($items);
            }

            return $mapa;

        } catch (Exception $e) {
            error_log('Error obtenerProductosPorPedidosDetallado: ' . $e->getMessage());
            return [];
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk informativo: Preview y Commit
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Valida filas de actualización masiva de campos informativos.
     *
     * @param array $rows
     * @param int   $userId
     * @param bool  $isProveedor
     * @return array
     */
    public static function bulkInformativoPreview(array $rows, int $userId, bool $isProveedor): array
    {
        $db = (new Conexion())->conectar();

        // 1. Recopilar identificadores
        $idPedidos = [];
        $numOrden  = [];

        foreach ($rows as $row) {
            $ip = isset($row['id_pedido']) && $row['id_pedido'] !== null && $row['id_pedido'] !== '' ? (int)$row['id_pedido'] : null;
            $no = isset($row['numero_orden']) && $row['numero_orden'] !== null && $row['numero_orden'] !== '' ? trim((string)$row['numero_orden']) : null;
            if ($ip) $idPedidos[] = $ip;
            if ($no) $numOrden[]  = $no;
        }

        // 2. Consulta batch a pedidos
        $pedidosById    = [];
        $pedidosByOrden = [];

        $selectCols = "id, numero_orden, id_proveedor, id_cliente, destinatario, telefono, direccion, departmentName, municipalitiesName, betweenStreets, Location, postalCode, courier_service";

        if (!empty($idPedidos)) {
            $ph   = implode(',', array_fill(0, count($idPedidos), '?'));
            $stmt = $db->prepare("SELECT $selectCols FROM pedidos WHERE id IN ($ph)");
            $stmt->execute($idPedidos);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $pedidosById[(int)$p['id']] = $p;
            }
        }

        if (!empty($numOrden)) {
            $ph   = implode(',', array_fill(0, count($numOrden), '?'));
            $sql  = "SELECT $selectCols FROM pedidos WHERE CAST(numero_orden AS CHAR) IN ($ph)";
            if ($isProveedor) {
                $sql .= ' AND (id_proveedor = ? OR id_cliente = ?)';
                $params = array_merge($numOrden, [$userId, $userId]);
            } else {
                $params = $numOrden;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $key = trim((string)$p['numero_orden']);
                if (isset($pedidosByOrden[$key])) {
                    $pedidosByOrden[$key] = 'AMBIGUO';
                } else {
                    $pedidosByOrden[$key] = $p;
                }
            }
        }

        // Mapeo canónico a columnas de BD
        $infoFields = [
            'destinatario'  => ['col' => 'destinatario',       'max' => 255, 'label' => 'Destinatario'],
            'telefono'      => ['col' => 'telefono',           'max' => 50,  'label' => 'Teléfono'],
            'direccion'     => ['col' => 'direccion',          'max' => 500, 'label' => 'Dirección'],
            'departamento'  => ['col' => 'departmentName',     'max' => 100, 'label' => 'Departamento'],
            'municipio'     => ['col' => 'municipalitiesName', 'max' => 100, 'label' => 'Municipio'],
            'entre_calles'  => ['col' => 'betweenStreets',     'max' => 255, 'label' => 'Entre Calles'],
            'ubicacion'     => ['col' => 'Location',           'max' => 255, 'label' => 'Ubicación / Barrio'],
            'codigo_postal' => ['col' => 'postalCode',         'max' => 20,  'label' => 'Código Postal'],
            'courier'       => ['col' => 'courier_service',    'max' => 100, 'label' => 'Courier'],
        ];

        // 3. Validar cada fila
        $rowsValidadas = [];
        $errores       = [];
        $advertencias  = [];

        foreach ($rows as $row) {
            $line = $row['_line'] ?? '?';
            $ip   = isset($row['id_pedido']) && $row['id_pedido'] !== null && $row['id_pedido'] !== '' ? (int)$row['id_pedido'] : null;
            $no   = isset($row['numero_orden']) && $row['numero_orden'] !== null && $row['numero_orden'] !== '' ? trim((string)$row['numero_orden']) : null;

            if ($ip === null && $no === null) {
                $errores[] = "Línea {$line}: Falta numero_orden o id_pedido.";
                continue;
            }

            // Resolver pedido
            $pedido = null;
            if ($ip !== null) {
                $pedido = $pedidosById[$ip] ?? null;
                if ($pedido === null) {
                    $errores[] = "Línea {$line}: id_pedido {$ip} no existe.";
                    continue;
                }
            } else {
                $match = $pedidosByOrden[$no] ?? null;
                if ($match === null) {
                    $errores[] = "Línea {$line}: numero_orden '{$no}' no existe.";
                    continue;
                }
                if ($match === 'AMBIGUO') {
                    $errores[] = "Línea {$line}: numero_orden '{$no}' pertenece a más de un pedido — use id_pedido.";
                    continue;
                }
                $pedido = $match;
            }

            // Verificar propiedad
            if ($isProveedor && (int)$pedido['id_proveedor'] !== $userId && (int)$pedido['id_cliente'] !== $userId) {
                $errores[] = "Línea {$line}: El pedido #{$pedido['numero_orden']} no pertenece a su cuenta.";
                continue;
            }

            // Extraer y comparar campos informativos
            $cambios      = [];
            $datosNuevos  = [];
            $datosAntes   = [];
            $hayErrorFila = false;

            foreach ($infoFields as $key => $meta) {
                if (!array_key_exists($key, $row) || $row[$key] === null) {
                    continue; // Columna no enviada en el archivo, no se toca
                }

                $nuevoValor   = trim((string)$row[$key]);
                $colBD        = $meta['col'];
                $valorActual  = trim((string)($pedido[$colBD] ?? ''));

                if (strlen($nuevoValor) > $meta['max']) {
                    $errores[] = "Línea {$line}: {$meta['label']} excede {$meta['max']} caracteres.";
                    $hayErrorFila = true;
                    break;
                }

                if ($nuevoValor !== $valorActual) {
                    $cambios[$colBD]     = ['antes' => $valorActual, 'nuevo' => $nuevoValor, 'label' => $meta['label']];
                    $datosNuevos[$colBD] = $nuevoValor;
                    $datosAntes[$colBD]  = $valorActual;
                }
            }

            if ($hayErrorFila) {
                continue;
            }

            if (empty($cambios)) {
                $advertencias[] = "Línea {$line}: Pedido #{$pedido['numero_orden']} sin cambios en los datos informativos.";
            }

            $rowsValidadas[] = [
                '_line'        => $line,
                'id_pedido'    => (int)$pedido['id'],
                'numero_orden' => $pedido['numero_orden'],
                'destinatario' => $pedido['destinatario'],
                'cambios'      => $cambios,
                'datos_nuevos' => $datosNuevos,
                'datos_antes'  => $datosAntes,
            ];
        }

        return [
            'rows_validadas' => $rowsValidadas,
            'errores'        => $errores,
            'advertencias'   => $advertencias,
            'summary'        => [
                'total'        => count($rows),
                'validas'      => count($rowsValidadas),
                'con_cambios'  => count(array_filter($rowsValidadas, fn($r) => !empty($r['cambios']))),
                'errores'      => count($errores),
                'advertencias' => count($advertencias),
            ],
        ];
    }

    /**
     * Aplica la actualización masiva de campos informativos en una transacción atómica.
     *
     * @param  array  $rowsValidadas
     * @param  int    $userId
     * @param  string $archivoNombre
     * @return array
     */
    public static function bulkInformativoCommit(array $rowsValidadas, int $userId, string $archivoNombre = 'bulk_info'): array
    {
        require_once __DIR__ . '/auditoria.php';

        $db = (new Conexion())->conectar();
        $db->beginTransaction();

        $actualizados = 0;
        $sinCambios   = 0;
        $fallidos     = 0;
        $failedRows   = [];

        try {
            foreach ($rowsValidadas as $row) {
                $idPedido    = (int)$row['id_pedido'];
                $datosNuevos = $row['datos_nuevos'] ?? [];
                $datosAntes  = $row['datos_antes'] ?? [];

                if (empty($datosNuevos)) {
                    $sinCambios++;
                    continue;
                }

                $sets   = [];
                $params = [':id' => $idPedido];

                foreach ($datosNuevos as $col => $val) {
                    $sets[] = "{$col} = :{$col}";
                    $params[":{$col}"] = ($val === '' ? null : $val);
                }

                $sql  = 'UPDATE pedidos SET ' . implode(', ', $sets) . ' WHERE id = :id';
                $stmt = $db->prepare($sql);
                $ok   = $stmt->execute($params);

                if ($ok) {
                    $actualizados++;
                    // Registrar en auditoría
                    try {
                        AuditoriaModel::registrar(
                            'pedidos',
                            $idPedido,
                            'actualizar_informativo_masivo',
                            $userId,
                            $datosAntes,
                            $datosNuevos
                        );
                    } catch (Exception $eAudit) {
                        error_log('Audit bulkInformativo error: ' . $eAudit->getMessage());
                    }
                } else {
                    $fallidos++;
                    $failedRows[] = "Fila {$row['_line']}: pedido #{$row['numero_orden']} no se pudo actualizar.";
                }
            }

            $db->commit();

            // Registrar en historial importaciones_csv
            try {
                $ins = $db->prepare("INSERT INTO importaciones_csv
                    (id_usuario, archivo_nombre, filas_totales, filas_exitosas, filas_error, estado)
                    VALUES (:uid, :arch, :total, :ok, :err, 'completado')");
                $total = count($rowsValidadas);
                $ins->execute([
                    ':uid'   => $userId,
                    ':arch'  => 'bulk_info_' . $archivoNombre,
                    ':total' => $total,
                    ':ok'    => $actualizados,
                    ':err'   => $fallidos,
                ]);
            } catch (Exception $e) {
                error_log('bulkInformativoCommit log error: ' . $e->getMessage());
            }

        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('bulkInformativoCommit error: ' . $e->getMessage());
            return [
                'total'        => count($rowsValidadas),
                'actualizados' => 0,
                'sin_cambios'  => 0,
                'fallidos'     => count($rowsValidadas),
                'error'        => 'Error en base de datos: ' . $e->getMessage(),
                'failed_rows'  => [$e->getMessage()],
            ];
        }

        return [
            'total'        => count($rowsValidadas),
            'actualizados' => $actualizados,
            'sin_cambios'  => $sinCambios,
            'fallidos'     => $fallidos,
            'failed_rows'  => $failedRows,
        ];
    }
}
