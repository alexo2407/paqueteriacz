<?php

include_once __DIR__ . '/conexion.php';
include_once __DIR__ . '/auditoria.php';

/**
 * Class StockModel
 *
 * Acceso a datos para la entidad `stock`.
 * Contiene métodos CRUD básicos. La lógica de movimientos/ajustes de stock
 * debería manejarse por triggers en la base de datos; algunos métodos de
 * manipulación fina están deshabilitados para evitar inconsistencias.
 */
class StockModel
{
    /** @var array|null Cache de capacidades del esquema de la tabla `stock` */
    private static ?array $schemaCapsCache = null;

    /**
     * Limpiar la caché de capacidades de esquema (útil en tests al cambiar de BD).
     */
    public static function resetSchemaCache(): void
    {
        self::$schemaCapsCache = null;
    }

    /**
     * Detectar capacidades del esquema real de la tabla `stock` (compatible con MySQL/MariaDB y SQLite).
     *
     * @param PDO|null $pdo
     * @return array
     */
    public static function obtenerCapacidadesEsquema(?PDO $pdo = null): array
    {
        if (self::$schemaCapsCache !== null) {
            return self::$schemaCapsCache;
        }

        $caps = [
            'has_transfer_group_uuid'            => false,
            'has_referencia_documento'           => false,
            'has_alcance_compensacion'           => false,
            'supports_tipo_compensacion_sku'     => false,
            'supports_ref_tipo_compensacion_sku' => false,
        ];

        try {
            $db = $pdo ?: (new Conexion())->conectar();
            $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);

            if ($driver === 'sqlite') {
                $stmt = $db->query('PRAGMA table_info(stock)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                $colNames = [];
                foreach ($cols as $c) {
                    $colNames[strtolower((string)($c['name'] ?? ''))] = strtolower((string)($c['type'] ?? ''));
                }
                $caps['has_transfer_group_uuid']  = isset($colNames['transfer_group_uuid']);
                $caps['has_referencia_documento'] = isset($colNames['referencia_documento']);
                $caps['has_alcance_compensacion'] = isset($colNames['alcance_compensacion']);
                if (isset($colNames['tipo_movimiento'])) {
                    $t = $colNames['tipo_movimiento'];
                    $caps['supports_tipo_compensacion_sku'] = (strpos($t, 'enum(') === false) || (strpos($t, "'compensacion_sku'") !== false);
                }
                if (isset($colNames['referencia_tipo'])) {
                    $t = $colNames['referencia_tipo'];
                    $caps['supports_ref_tipo_compensacion_sku'] = (strpos($t, 'enum(') === false) || (strpos($t, "'compensacion_sku'") !== false);
                }
            } else {
                $stmt = $db->query("
                    SELECT COLUMN_NAME, COLUMN_TYPE
                    FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME = 'stock'
                      AND COLUMN_NAME IN ('transfer_group_uuid', 'referencia_documento', 'alcance_compensacion', 'tipo_movimiento', 'referencia_tipo')
                ");
                $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($rows as $r) {
                    $name = strtolower((string)($r['COLUMN_NAME'] ?? ''));
                    $type = strtolower((string)($r['COLUMN_TYPE'] ?? ''));
                    if ($name === 'transfer_group_uuid') {
                        $caps['has_transfer_group_uuid'] = true;
                    } elseif ($name === 'referencia_documento') {
                        $caps['has_referencia_documento'] = true;
                    } elseif ($name === 'alcance_compensacion') {
                        $caps['has_alcance_compensacion'] = true;
                    } elseif ($name === 'tipo_movimiento') {
                        $caps['supports_tipo_compensacion_sku'] = (strpos($type, 'enum(') === false) || (strpos($type, "'compensacion_sku'") !== false);
                    } elseif ($name === 'referencia_tipo') {
                        $caps['supports_ref_tipo_compensacion_sku'] = (strpos($type, 'enum(') === false) || (strpos($type, "'compensacion_sku'") !== false);
                    }
                }
            }

            self::$schemaCapsCache = $caps;
        } catch (\Throwable $e) {
            error_log('Error al detectar esquema de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
        }

        return $caps;
    }

    /**
     * Generar UUID v4 seguro usando random_bytes(16).
     */
    public static function generarUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Extraer el UUID de grupo de compensación desde la columna o el marcador [COMP-SKU:...] del motivo.
     */
    public static function extraerGrupoUuid(?string $transferGroupUuid, ?string $motivo): ?string
    {
        $tgu = trim((string)($transferGroupUuid ?? ''));
        if ($tgu !== '') {
            return $tgu;
        }
        if ($motivo !== null && preg_match('/\[COMP-SKU:([A-Za-z0-9_-]{1,64})\]/', $motivo, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * NOTA: La gestión de stock está centralizada mediante triggers en la base
     * de datos. Evitar que PHP inserte/actualice movimientos directamente
     * desde los controladores/servicios para no duplicar la lógica.
     *
     * Si es necesario un método PHP para registros ad-hoc, crear uno nuevo
     * con nombre claro y documentarlo. El método registrarSalida está
     * deshabilitado por defecto en este repositorio para proteger la
     * integridad cuando los esquemas de `stock` varían entre despliegues.
     */
    /**
     * Listar todos los registros de stock.
     *
     * @return array Lista de registros (array asociativo). En caso de error devuelve [].
     */
    public static function listar()
    {
        try {
            $db = (new Conexion())->conectar();
            $caps = self::obtenerCapacidadesEsquema($db);
            $colTgu     = $caps['has_transfer_group_uuid']  ? 's.transfer_group_uuid'  : 'NULL AS transfer_group_uuid';
            $colRefDoc  = $caps['has_referencia_documento'] ? 's.referencia_documento' : 'NULL AS referencia_documento';
            $colAlcance = $caps['has_alcance_compensacion'] ? 's.alcance_compensacion' : 'NULL AS alcance_compensacion';

            // Devolver información completa para la UI de movimientos
            $stmt = $db->prepare("
                SELECT 
                    s.id, 
                    s.id_usuario, 
                    s.id_producto, 
                    s.cantidad, 
                    s.tipo_movimiento,
                    s.motivo,
                    s.ubicacion_origen,
                    s.ubicacion_destino,
                    s.referencia_tipo,
                    s.referencia_id,
                    s.costo_unitario,
                    {$colTgu},
                    {$colRefDoc},
                    {$colAlcance},
                    s.created_at,
                    s.updated_at,
                    p.nombre AS producto,
                    u.nombre AS usuario_nombre,
                    p_ref.nombre AS contraparte_nombre,
                    p_ref.sku AS contraparte_sku
                FROM stock s 
                LEFT JOIN productos p ON p.id = s.id_producto 
                LEFT JOIN usuarios u ON u.id = s.id_usuario
                LEFT JOIN productos p_ref
                       ON p_ref.id = s.referencia_id
                      AND (s.tipo_movimiento = 'compensacion_sku' OR s.referencia_tipo = 'compensacion_sku' OR s.motivo LIKE '[COMP-SKU:%')
                ORDER BY s.id DESC
            ");
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Error al listar stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }
    public static function obtenerPorId($id)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('SELECT s.id, s.id_usuario, s.id_producto, s.cantidad, p.nombre AS producto FROM stock s LEFT JOIN productos p ON p.id = s.id_producto WHERE s.id = :id');
            $stmt->bindParam(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (PDOException $e) {
            error_log('Error al obtener registro de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return null;
        }
    }

    /**
     * Obtener un registro de stock por id.
     *
     * @param int $id
     * @return array|null Registro o null si no existe o en error.
     */

    /**
     * Crear un nuevo registro de stock.
     *
     * @param array $data Asociativo con claves: id_vendedor, producto, cantidad.
     * @return int|false Nuevo id insertado o false en caso de fallo.
     */
    public static function crear(array $data)
    {
        try {
            $db = (new Conexion())->conectar();
            // Ahora asumimos columnas: id_usuario, id_producto, cantidad
            $stmt = $db->prepare('INSERT INTO stock (id_usuario, id_producto, cantidad, tipo_movimiento) VALUES (:id_usuario, :id_producto, :cantidad, "entrada")');
            $stmt->bindValue(':id_usuario', $data['id_usuario'], PDO::PARAM_INT);
            $stmt->bindValue(':id_producto', $data['id_producto'], PDO::PARAM_INT);
            $stmt->bindValue(':cantidad', $data['cantidad'], PDO::PARAM_INT);
            $ok = $stmt->execute();
            return $ok ? (int) $db->lastInsertId() : false;
        } catch (PDOException $e) {
            error_log('Error al crear registro de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return false;
        }
    }

    /**
     * Actualizar un registro existente.
     *
     * @param int $id Identificador del registro a actualizar.
     * @param array $data Claves: id_vendedor, producto, cantidad.
     * @return bool True si la ejecución fue exitosa, false en caso contrario.
     */
    public static function actualizar($id, array $data)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('UPDATE stock SET id_usuario = :id_usuario, id_producto = :id_producto, cantidad = :cantidad WHERE id = :id');
            $stmt->bindValue(':id_usuario', $data['id_usuario'], PDO::PARAM_INT);
            $stmt->bindValue(':id_producto', $data['id_producto'], PDO::PARAM_INT);
            $stmt->bindValue(':cantidad', $data['cantidad'], PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            return $stmt->execute();
        } catch (PDOException $e) {
            error_log('Error al actualizar stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return false;
        }
    }

    /**
     * Eliminar un registro por id.
     *
     * @param int $id Identificador del registro.
     * @return bool True si eliminado, false si ocurrió un error.
     */
    public static function eliminar($id)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('DELETE FROM stock WHERE id = :id');
            $stmt->bindParam(':id', $id, PDO::PARAM_INT);
            return $stmt->execute();
        } catch (PDOException $e) {
            error_log('Error al eliminar stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return false;
        }
    }

    /**
     * Ajustar la cantidad del registro por una diferencia (positiva o negativa).
     *
     * @param int $id Identificador del registro.
     * @param int $diferencia Valor a sumar (puede ser negativo).
     * @return bool True si se afectó alguna fila, false en caso contrario.
     */
    public static function ajustarCantidad($id, $diferencia)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('UPDATE stock SET cantidad = cantidad + :diferencia WHERE id = :id');
            $stmt->bindValue(':diferencia', $diferencia, PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            error_log('Error al ajustar cantidad de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return false;
        }
    }

    /**
     * Registrar un movimiento de salida (cantidad negativa) intentando varias
     * estrategias de INSERT para adaptarse a distintos esquemas de la tabla
     * `stock` en diferentes despliegues.
     *
     * @param int $idProducto
     * @param int $cantidad
     * @param int|null $idVendedor
     * @return bool
     * @throws Exception si ninguna estrategia funciona
     */
    public static function registrarSalida($idProducto, $cantidad, $idVendedor = null, $pdo = null, $referenciaTipo = null, $referenciaId = null)
    {
        try {
            $db = $pdo ? $pdo : (new Conexion())->conectar();
            
            // Validar que el usuario exista, si no, usar 1 (Admin/Sistema)
            $idUsuarioFinal = 1;
            if ($idVendedor && $idVendedor != 1) {
                $stmtCheck = $db->prepare("SELECT id FROM usuarios WHERE id = :id");
                $stmtCheck->execute([':id' => $idVendedor]);
                if ($stmtCheck->fetchColumn()) {
                    $idUsuarioFinal = $idVendedor;
                }
            }

            // Insertar movimiento negativo con referencia
            // Asumimos que la cantidad recibida es positiva (cantidad a descontar),
            // por lo que la guardamos como negativa en la tabla.
            $cantidadNegativa = -abs($cantidad);
            
            $stmt = $db->prepare('INSERT INTO stock (id_producto, id_usuario, cantidad, tipo_movimiento, referencia_tipo, referencia_id, updated_at) VALUES (:id_producto, :id_usuario, :cantidad, :tipo_movimiento, :referencia_tipo, :referencia_id, NOW())');
            $stmt->bindValue(':id_producto', $idProducto, PDO::PARAM_INT);
            $stmt->bindValue(':id_usuario', $idUsuarioFinal, PDO::PARAM_INT);
            $stmt->bindValue(':cantidad', $cantidadNegativa, PDO::PARAM_INT);
            $stmt->bindValue(':tipo_movimiento', 'salida', PDO::PARAM_STR);
            $stmt->bindValue(':referencia_tipo', $referenciaTipo, PDO::PARAM_STR);
            $stmt->bindValue(':referencia_id', $referenciaId, PDO::PARAM_INT);
            
            return $stmt->execute();
        } catch (PDOException $e) {
            error_log('Error al registrar salida de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            // Lanzar excepción para que la transacción superior pueda hacer rollback
            throw new Exception("No se pudo registrar la salida de stock: " . $e->getMessage());
        }
    }

    /**
     * Registrar un movimiento de entrada (cantidad positiva).
     * Útil para devoluciones o correcciones de inventario.
     *
     * @param int $idProducto
     * @param int $cantidad (debe ser positiva)
     * @param int|null $idVendedor
     * @param PDO|null $pdo
     * @return bool
     * @throws Exception
     */
    public static function registrarEntrada($idProducto, $cantidad, $idVendedor = null, $pdo = null)
    {
        try {
            $db = $pdo ? $pdo : (new Conexion())->conectar();
            
            // Validar que el usuario exista, si no, usar 1 (Admin/Sistema)
            $idUsuarioFinal = 1;
            if ($idVendedor && $idVendedor != 1) {
                $stmtCheck = $db->prepare("SELECT id FROM usuarios WHERE id = :id");
                $stmtCheck->execute([':id' => $idVendedor]);
                if ($stmtCheck->fetchColumn()) {
                    $idUsuarioFinal = $idVendedor;
                }
            }

            $cantidadPositiva = abs($cantidad);
            
            $stmt = $db->prepare('INSERT INTO stock (id_producto, id_usuario, cantidad, tipo_movimiento, updated_at) VALUES (:id_producto, :id_usuario, :cantidad, "entrada", NOW())');
            $stmt->bindValue(':id_producto', $idProducto, PDO::PARAM_INT);
            $stmt->bindValue(':id_usuario', $idUsuarioFinal, PDO::PARAM_INT);
            $stmt->bindValue(':cantidad', $cantidadPositiva, PDO::PARAM_INT);
            
            return $stmt->execute();
        } catch (PDOException $e) {
            error_log('Error al registrar entrada de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            throw new Exception("No se pudo registrar la entrada de stock: " . $e->getMessage());
        }
    }

    /**
     * Registrar un movimiento completo con tipo y referencia
     * 
     * @param array $datos Array con: id_producto, id_usuario, cantidad, tipo_movimiento, referencia_tipo, referencia_id, motivo, ubicacion_destino, costo_unitario
     * @param PDO|null $pdo Conexión existente (para transacciones)
     * @return int|null ID del movimiento creado o null en error
     */
    public static function registrarMovimiento($datos, $pdo = null)
    {
        try {
            $db = $pdo ? $pdo : (new Conexion())->conectar();
            
            // Validar campos requeridos
            if (empty($datos['id_producto']) || empty($datos['cantidad']) || empty($datos['tipo_movimiento'])) {
                throw new Exception('Faltan campos requeridos: id_producto, cantidad, tipo_movimiento');
            }
            
            $caps = self::obtenerCapacidadesEsquema($db);
            $cols = [
                'id_producto', 'id_usuario', 'cantidad', 'tipo_movimiento',
                'referencia_tipo', 'referencia_id', 'motivo',
                'ubicacion_origen', 'ubicacion_destino', 'costo_unitario',
            ];
            $vals = [
                ':id_producto', ':id_usuario', ':cantidad', ':tipo_movimiento',
                ':referencia_tipo', ':referencia_id', ':motivo',
                ':ubicacion_origen', ':ubicacion_destino', ':costo_unitario',
            ];
            if ($caps['has_transfer_group_uuid'] && array_key_exists('transfer_group_uuid', $datos)) {
                $cols[] = 'transfer_group_uuid';
                $vals[] = ':transfer_group_uuid';
            }
            if ($caps['has_referencia_documento'] && array_key_exists('referencia_documento', $datos)) {
                $cols[] = 'referencia_documento';
                $vals[] = ':referencia_documento';
            }
            if ($caps['has_alcance_compensacion'] && array_key_exists('alcance_compensacion', $datos)) {
                $cols[] = 'alcance_compensacion';
                $vals[] = ':alcance_compensacion';
            }

            $sql = 'INSERT INTO stock (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
            
            $stmt = $db->prepare($sql);
            $stmt->bindValue(':id_producto', $datos['id_producto'], PDO::PARAM_INT);
            $stmt->bindValue(':id_usuario', $datos['id_usuario'] ?? 1, PDO::PARAM_INT);
            $stmt->bindValue(':cantidad', $datos['cantidad'], PDO::PARAM_INT);
            $stmt->bindValue(':tipo_movimiento', $datos['tipo_movimiento'], PDO::PARAM_STR);
            $stmt->bindValue(':referencia_tipo', $datos['referencia_tipo'] ?? null, PDO::PARAM_STR);
            $stmt->bindValue(':referencia_id', $datos['referencia_id'] ?? null, PDO::PARAM_INT);
            $stmt->bindValue(':motivo', $datos['motivo'] ?? null, PDO::PARAM_STR);
            $stmt->bindValue(':ubicacion_origen', $datos['ubicacion_origen'] ?? null, PDO::PARAM_STR);
            $stmt->bindValue(':ubicacion_destino', $datos['ubicacion_destino'] ?? 'Principal', PDO::PARAM_STR);
            $stmt->bindValue(':costo_unitario', $datos['costo_unitario'] ?? null);
            if ($caps['has_transfer_group_uuid'] && array_key_exists('transfer_group_uuid', $datos)) {
                $stmt->bindValue(':transfer_group_uuid', $datos['transfer_group_uuid'] !== '' ? $datos['transfer_group_uuid'] : null);
            }
            if ($caps['has_referencia_documento'] && array_key_exists('referencia_documento', $datos)) {
                $stmt->bindValue(':referencia_documento', $datos['referencia_documento'] !== '' ? $datos['referencia_documento'] : null);
            }
            if ($caps['has_alcance_compensacion'] && array_key_exists('alcance_compensacion', $datos)) {
                $stmt->bindValue(':alcance_compensacion', $datos['alcance_compensacion'] !== '' ? $datos['alcance_compensacion'] : null);
            }
            
            $stmt->execute();
            $nuevoId = (int)$db->lastInsertId();
            
            // Registrar auditoría
            AuditoriaModel::registrar(
                'stock',
                $nuevoId,
                'crear',
                AuditoriaModel::getIdUsuarioActual(),
                null,
                $datos
            );
            
            return $nuevoId;
        } catch (Exception $e) {
            error_log('Error al registrar movimiento de stock: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            if (!$pdo) throw $e; // Re-lanzar si no estamos en transacción externa
            return null;
        }
    }

    /**
     * Registrar una Compensación / Traspaso entre SKUs (Homologación) de forma atómica,
     * idempotente y auditable, sin eliminar ni desactivar el SKU origen.
     *
     * Inserta dos movimientos pareados vinculados por `transfer_group_uuid` (+N en origen,
     * -N en destino) y verifica el comportamiento de `after_stock_insert` para evitar
     * doble conteo o desincronización de `inventario.cantidad_disponible`.
     *
     * @param array    $datos
     * @param PDO|null $pdo
     * @return array
     */
    public static function registrarCompensacionSku(array $datos, ?PDO $pdo = null): array
    {
        $idOrigen          = (int)($datos['id_producto_origen'] ?? 0);
        $idDestino         = (int)($datos['id_producto_destino'] ?? 0);
        $cantidad          = (int)($datos['cantidad'] ?? 0);
        $motivo            = trim((string)($datos['motivo'] ?? ''));
        $alcance           = trim((string)($datos['alcance'] ?? 'stock_directo'));
        $ubicacion         = trim((string)($datos['ubicacion'] ?? 'Principal'));
        if ($ubicacion === '') {
            $ubicacion = 'Principal';
        }

        $uuid = trim((string)($datos['transfer_group_uuid'] ?? ''));
        if ($uuid === '') {
            $uuid = self::generarUuidV4();
        } elseif (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uuid)) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'UUID_INVALIDO',
                'message'     => 'El identificador de grupo de compensación no es válido.',
            ];
        }

        $permitirNegativo  = !empty($datos['permitir_stock_negativo']);
        $esAdmin           = !empty($datos['es_admin']);
        $overrideMotivo    = trim((string)($datos['autorizacion_negativo_motivo'] ?? ''));
        $reasignarReservas = ($alcance === 'reasignacion_proceso') && !empty($datos['reasignar_reservas_cruzadas']);
        $docRefTipo        = trim((string)($datos['referencia_tipo'] ?? '')) ?: 'compensacion_sku';
        $docRefNum         = trim((string)($datos['referencia_documento'] ?? ''));
        $costoUnitario     = (isset($datos['costo_unitario']) && $datos['costo_unitario'] !== '' && is_numeric($datos['costo_unitario']))
            ? (float)$datos['costo_unitario']
            : null;
        $idUsuarioReq      = (isset($datos['id_usuario']) && (int)$datos['id_usuario'] > 0)
            ? (int)$datos['id_usuario']
            : (AuditoriaModel::getIdUsuarioActual() ?? 1);

        // Validaciones previas a la transacción
        if ($idOrigen <= 0 || $idDestino <= 0) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'PRODUCTOS_REQUERIDOS',
                'message'     => 'Debes seleccionar tanto el Producto Origen como el Producto Destino.',
            ];
        }

        if ($idOrigen === $idDestino) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'MISMO_PRODUCTO',
                'message'     => 'El Producto Origen y el Producto Destino no pueden ser el mismo SKU.',
            ];
        }

        if ($cantidad <= 0) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'CANTIDAD_INVALIDA',
                'message'     => 'La cantidad a compensar debe ser un número entero mayor a cero.',
            ];
        }

        if ($motivo === '') {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'MOTIVO_REQUERIDO',
                'message'     => 'El motivo / observaciones es obligatorio para registrar la compensación.',
            ];
        }

        if (!in_array($alcance, ['stock_directo', 'reasignacion_proceso'], true)) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'ALCANCE_INVALIDO',
                'message'     => 'El alcance de la compensación debe ser "stock_directo" o "reasignacion_proceso".',
            ];
        }

        $db = null;
        $ownTx = false;

        try {
            $db = $pdo ?: (new Conexion())->conectar();
            $ownTx = !$db->inTransaction();
            if ($ownTx) {
                $db->beginTransaction();
            }

            $safeRollback = static function () use ($db, $ownTx): void {
                if ($ownTx && $db && $db->inTransaction()) {
                    $db->rollBack();
                }
            };

            $driver    = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $isMysql   = ($driver === 'mysql');
            $forUpdate = $isMysql ? ' FOR UPDATE' : '';

            // 1. Bloquear filas de productos en orden ascendente de PK (previene deadlocks)
            $minId = min($idOrigen, $idDestino);
            $maxId = max($idOrigen, $idDestino);
            $stmtProds = $db->prepare("
                SELECT id, sku, nombre, activo, stock_minimo, stock_maximo, id_usuario_creador
                FROM productos
                WHERE id IN (:p1, :p2)
                ORDER BY id ASC{$forUpdate}
            ");
            $stmtProds->execute([':p1' => $minId, ':p2' => $maxId]);
            $prodsMap = [];
            foreach ($stmtProds->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                $prodsMap[(int)$pr['id']] = $pr;
            }

            if (!isset($prodsMap[$idOrigen]) || !isset($prodsMap[$idDestino])) {
                $safeRollback();
                return [
                    'success'     => false,
                    'http_status' => 404,
                    'code'        => 'PRODUCTO_NO_ENCONTRADO',
                    'message'     => 'Uno o ambos productos seleccionados no existen en el catálogo.',
                ];
            }

            $prodOrigen  = $prodsMap[$idOrigen];
            $prodDestino = $prodsMap[$idDestino];

            // Verificar usuario operador válido (fallback 1 si no existe)
            $idUsuarioFinal = $idUsuarioReq;
            try {
                $stmtU = $db->prepare('SELECT id FROM usuarios WHERE id = :id LIMIT 1');
                $stmtU->execute([':id' => $idUsuarioFinal]);
                if (!$stmtU->fetchColumn()) {
                    $idUsuarioFinal = 1;
                }
            } catch (\Throwable $eUser) {
                $idUsuarioFinal = $idUsuarioReq > 0 ? $idUsuarioReq : 1;
            }

            // 2. Bloquear filas de inventario en orden ascendente de id_producto
            $stmtLockInv = $db->prepare("
                SELECT id, id_producto, ubicacion, cantidad_disponible, cantidad_reservada
                FROM inventario
                WHERE id_producto IN (:p1, :p2)
                  AND ubicacion = :ubi
                ORDER BY id_producto ASC{$forUpdate}
            ");
            $stmtLockInv->execute([
                ':p1'  => $minId,
                ':p2'  => $maxId,
                ':ubi' => $ubicacion,
            ]);
            $stmtLockInv->fetchAll(PDO::FETCH_ASSOC);

            // 3. Control de idempotencia por transfer_group_uuid / marcador en motivo
            $caps     = self::obtenerCapacidadesEsquema($db);
            $groupTag = "[COMP-SKU:{$uuid}]";
            if ($caps['has_transfer_group_uuid']) {
                $stmtDup = $db->prepare('SELECT COUNT(*) FROM stock WHERE transfer_group_uuid = :uuid OR motivo LIKE :tag');
                $stmtDup->execute([
                    ':uuid' => $uuid,
                    ':tag'  => '%' . $groupTag . '%',
                ]);
            } else {
                $stmtDup = $db->prepare('SELECT COUNT(*) FROM stock WHERE motivo LIKE :tag');
                $stmtDup->execute([':tag' => '%' . $groupTag . '%']);
            }
            if ((int)$stmtDup->fetchColumn() > 0) {
                $safeRollback();
                return [
                    'success'             => false,
                    'http_status'         => 409,
                    'code'                => 'DUPLICATE_OPERATION',
                    'already_processed'   => true,
                    'transfer_group_uuid' => $uuid,
                    'message'             => 'Esta compensación ya fue registrada anteriormente (operación idempotente).',
                ];
            }

            // Helpers internos para leer saldos dentro de la transacción
            $leerKardexYReservas = static function (int $idProd) use ($db): array {
                $stmtK = $db->prepare('SELECT COALESCE(SUM(cantidad), 0) FROM stock WHERE id_producto = :id');
                $stmtK->execute([':id' => $idProd]);
                $kardex = (int)$stmtK->fetchColumn();

                $stmtR = $db->prepare('
                    SELECT COALESCE(SUM(prs.cantidad), 0)
                    FROM pedido_reservas_stock prs
                    INNER JOIN pedidos ped ON ped.id = prs.id_pedido
                    WHERE prs.id_producto = :id
                      AND prs.liberada = 0
                      AND ped.id_estado = 1
                ');
                $stmtR->execute([':id' => $idProd]);
                $reservas = (int)$stmtR->fetchColumn();

                return [
                    'kardex'     => $kardex,
                    'reservas'   => $reservas,
                    'disponible' => $kardex - $reservas,
                ];
            };

            $leerInvRow = static function (int $idProd) use ($db, $ubicacion): array {
                $stmtI = $db->prepare('
                    SELECT id, cantidad_disponible, cantidad_reservada
                    FROM inventario
                    WHERE id_producto = :id AND ubicacion = :ubi
                    LIMIT 1
                ');
                $stmtI->execute([':id' => $idProd, ':ubi' => $ubicacion]);
                $row = $stmtI->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return ['exists' => false, 'id' => null, 'disp' => 0, 'res' => 0];
                }
                return [
                    'exists' => true,
                    'id'     => (int)$row['id'],
                    'disp'   => (int)$row['cantidad_disponible'],
                    'res'    => (int)$row['cantidad_reservada'],
                ];
            };

            $estadoPorStock = static function (int $stockDisp, array $prod): string {
                $minimo = isset($prod['stock_minimo']) ? (int)$prod['stock_minimo'] : 10;
                if ($stockDisp <= 0) {
                    return 'Agotado';
                }
                if ($stockDisp < $minimo) {
                    return 'Bajo';
                }
                return 'Normal';
            };

            // 4. Saldos reales previos bloqueados
            $saldosOrigenAntes  = $leerKardexYReservas($idOrigen);
            $saldosDestinoAntes = $leerKardexYReservas($idDestino);
            $invOrigenAntes     = $leerInvRow($idOrigen);
            $invDestinoAntes    = $leerInvRow($idDestino);

            $origenDispAntes  = $saldosOrigenAntes['disponible'];
            $destinoDispAntes = $saldosDestinoAntes['disponible'];
            $destinoProyectado = $destinoDispAntes - $cantidad;

            // 5. Guarda de saldo destino y override explícito de SuperAdmin
            if ($destinoProyectado < 0) {
                if (!$permitirNegativo) {
                    $safeRollback();
                    return [
                        'success'                  => false,
                        'http_status'              => 422,
                        'code'                     => 'STOCK_INSUFICIENTE_DESTINO',
                        'message'                  => "Saldo insuficiente en el Producto Destino ({$prodDestino['nombre']}): disponible {$destinoDispAntes} u., solicitado {$cantidad} u. (quedaría en {$destinoProyectado} u.).",
                        'disponible_destino'       => $destinoDispAntes,
                        'cantidad_solicitada'      => $cantidad,
                        'saldo_proyectado'         => $destinoProyectado,
                        'puede_autorizar_override' => $esAdmin,
                    ];
                }
                if (!$esAdmin) {
                    $safeRollback();
                    return [
                        'success'     => false,
                        'http_status' => 403,
                        'code'        => 'OVERRIDE_NO_AUTORIZADO',
                        'message'     => 'Solo un Administrador puede autorizar una compensación que deje saldo negativo en el SKU destino.',
                    ];
                }
                if ($overrideMotivo === '') {
                    $safeRollback();
                    return [
                        'success'     => false,
                        'http_status' => 422,
                        'code'        => 'OVERRIDE_MOTIVO_REQUERIDO',
                        'message'     => 'Debes ingresar la justificación de autorización para permitir saldo negativo en el destino.',
                    ];
                }
            }

            // 6. Reasignación opcional de reservas activas cruzadas (alcance = reasignacion_proceso)
            $unidReservasMovidas = 0;
            $pedidosReasignados  = [];

            if ($alcance === 'reasignacion_proceso' && $reasignarReservas) {
                $cliDest = ($prodDestino['id_usuario_creador'] !== null && (int)$prodDestino['id_usuario_creador'] > 0)
                    ? (int)$prodDestino['id_usuario_creador']
                    : null;

                $sqlElig = "
                    SELECT prs.id AS id_reserva, prs.id_pedido, prs.cantidad
                    FROM pedido_reservas_stock prs
                    INNER JOIN pedidos ped ON ped.id = prs.id_pedido
                    WHERE prs.id_producto = :id_origen
                      AND prs.liberada = 0
                      AND ped.id_estado = 1
                ";
                $paramsElig = [
                    ':id_origen'   => $idOrigen,
                    ':id_destino1' => $idDestino,
                    ':id_destino2' => $idDestino,
                ];
                if ($cliDest !== null) {
                    $sqlElig .= ' AND ped.id_cliente = :cli_dest';
                    $paramsElig[':cli_dest'] = $cliDest;
                }
                $sqlElig .= "
                      AND NOT EXISTS (
                          SELECT 1 FROM pedido_reservas_stock d1
                          WHERE d1.id_pedido = prs.id_pedido AND d1.id_producto = :id_destino1
                      )
                      AND NOT EXISTS (
                          SELECT 1 FROM pedidos_productos d2
                          WHERE d2.id_pedido = prs.id_pedido AND d2.id_producto = :id_destino2
                      )
                    ORDER BY prs.id ASC{$forUpdate}
                ";

                $stmtElig = $db->prepare($sqlElig);
                $stmtElig->execute($paramsElig);
                $elegibles = $stmtElig->fetchAll(PDO::FETCH_ASSOC);

                $stmtUpdPrs = $db->prepare('
                    UPDATE pedido_reservas_stock
                    SET id_producto = :dest, updated_at = CURRENT_TIMESTAMP
                    WHERE id = :id_res AND id_producto = :orig
                ');
                $stmtUpdPp = $db->prepare('
                    UPDATE pedidos_productos
                    SET id_producto = :dest
                    WHERE id_pedido = :id_ped AND id_producto = :orig
                ');

                foreach ($elegibles as $resRow) {
                    $cantFila = (int)$resRow['cantidad'];
                    if ($cantFila <= 0) {
                        continue;
                    }
                    if (($unidReservasMovidas + $cantFila) > $cantidad) {
                        continue;
                    }
                    $idRes = (int)$resRow['id_reserva'];
                    $idPed = (int)$resRow['id_pedido'];

                    $stmtUpdPrs->execute([
                        ':dest'   => $idDestino,
                        ':id_res' => $idRes,
                        ':orig'   => $idOrigen,
                    ]);
                    if ($stmtUpdPrs->rowCount() > 0) {
                        $stmtUpdPp->execute([
                            ':dest'   => $idDestino,
                            ':id_ped' => $idPed,
                            ':orig'   => $idOrigen,
                        ]);
                        $pedidosReasignados[] = $idPed;
                        $unidReservasMovidas += $cantFila;
                    }
                }

                if ($unidReservasMovidas > 0) {
                    if ($invOrigenAntes['exists']) {
                        $stmtResOri = $db->prepare('
                            UPDATE inventario
                            SET cantidad_reservada = CASE
                                    WHEN cantidad_reservada >= :c1 THEN cantidad_reservada - :c2
                                    ELSE 0
                                END,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE id = :id
                        ');
                        $stmtResOri->execute([
                            ':c1' => $unidReservasMovidas,
                            ':c2' => $unidReservasMovidas,
                            ':id' => $invOrigenAntes['id'],
                        ]);
                    }

                    if ($invDestinoAntes['exists']) {
                        $stmtResDest = $db->prepare('
                            UPDATE inventario
                            SET cantidad_reservada = cantidad_reservada + :c,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE id = :id
                        ');
                        $stmtResDest->execute([
                            ':c'  => $unidReservasMovidas,
                            ':id' => $invDestinoAntes['id'],
                        ]);
                    } else {
                        $stmtInsResDest = $db->prepare('
                            INSERT INTO inventario (id_producto, ubicacion, cantidad_disponible, cantidad_reservada)
                            VALUES (:id_prod, :ubi, 0, :c)
                        ');
                        $stmtInsResDest->execute([
                            ':id_prod' => $idDestino,
                            ':ubi'     => $ubicacion,
                            ':c'       => $unidReservasMovidas,
                        ]);
                    }
                }
            }

            $cantKardex = $cantidad - $unidReservasMovidas;

            // 7. Inserción de piernas pareadas en `stock` (si hay porción de kardex > 0)
            $idMovOrigen      = null;
            $idMovDestino     = null;
            $triggerDetectado = null;
            $tipoMovGuardar   = $caps['supports_tipo_compensacion_sku'] ? 'compensacion_sku' : 'ajuste';
            $refTipoGuardar   = ($docRefTipo === 'compensacion_sku' && !$caps['supports_ref_tipo_compensacion_sku'])
                ? 'ajuste_manual'
                : $docRefTipo;

            if ($cantKardex > 0) {
                $invOrigenPreInsert  = $leerInvRow($idOrigen);
                $invDestinoPreInsert = $leerInvRow($idDestino);

                $skuOrigen    = ($prodOrigen['sku'] ?? '') !== '' ? $prodOrigen['sku'] : ('ID-' . $idOrigen);
                $skuDestino   = ($prodDestino['sku'] ?? '') !== '' ? $prodDestino['sku'] : ('ID-' . $idDestino);
                $alcanceLabel = $alcance === 'reasignacion_proceso' ? 'REASIGNACION_PROCESO' : 'STOCK_DIRECTO';
                $refTxt       = $docRefNum !== '' ? " | Ref: {$docRefNum}" : '';
                $overrideTxt  = ($destinoProyectado < 0 && $permitirNegativo)
                    ? " | [OVERRIDE-NEGATIVO: {$overrideMotivo}]"
                    : '';

                $motivoOrigen  = "{$groupTag} [{$alcanceLabel}] Liberación (+{$cantKardex}) en #{$idOrigen} ({$skuOrigen}) -> #{$idDestino} ({$skuDestino}){$refTxt}{$overrideTxt} | {$motivo}";
                $motivoDestino = "{$groupTag} [{$alcanceLabel}] Absorción (-{$cantKardex}) en #{$idDestino} ({$skuDestino}) <- #{$idOrigen} ({$skuOrigen}){$refTxt}{$overrideTxt} | {$motivo}";

                $cols = [
                    'id_producto', 'id_usuario', 'cantidad', 'tipo_movimiento',
                    'referencia_tipo', 'referencia_id', 'motivo',
                    'ubicacion_origen', 'ubicacion_destino', 'costo_unitario',
                ];
                $placeholders = [
                    ':id_producto', ':id_usuario', ':cantidad', ':tipo_movimiento',
                    ':referencia_tipo', ':referencia_id', ':motivo',
                    ':ubicacion_origen', ':ubicacion_destino', ':costo_unitario',
                ];
                if ($caps['has_transfer_group_uuid']) {
                    $cols[] = 'transfer_group_uuid';
                    $placeholders[] = ':transfer_group_uuid';
                }
                if ($caps['has_referencia_documento']) {
                    $cols[] = 'referencia_documento';
                    $placeholders[] = ':referencia_documento';
                }
                if ($caps['has_alcance_compensacion']) {
                    $cols[] = 'alcance_compensacion';
                    $placeholders[] = ':alcance_compensacion';
                }

                $sqlIns = 'INSERT INTO stock (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
                $stmtIns = $db->prepare($sqlIns);

                // Pierna 1: Origen (+cantKardex — liberación)
                $paramsOri = [
                    ':id_producto'       => $idOrigen,
                    ':id_usuario'        => $idUsuarioFinal,
                    ':cantidad'          => $cantKardex,
                    ':tipo_movimiento'   => $tipoMovGuardar,
                    ':referencia_tipo'   => $refTipoGuardar,
                    ':referencia_id'     => $idDestino,
                    ':motivo'            => $motivoOrigen,
                    ':ubicacion_origen'  => $ubicacion,
                    ':ubicacion_destino' => $ubicacion,
                    ':costo_unitario'    => $costoUnitario,
                ];
                if ($caps['has_transfer_group_uuid']) {
                    $paramsOri[':transfer_group_uuid'] = $uuid;
                }
                if ($caps['has_referencia_documento']) {
                    $paramsOri[':referencia_documento'] = $docRefNum !== '' ? $docRefNum : null;
                }
                if ($caps['has_alcance_compensacion']) {
                    $paramsOri[':alcance_compensacion'] = $alcance;
                }
                $stmtIns->execute($paramsOri);
                $idMovOrigen = (int)$db->lastInsertId();

                // Pierna 2: Destino (-cantKardex — absorción)
                $paramsDest = [
                    ':id_producto'       => $idDestino,
                    ':id_usuario'        => $idUsuarioFinal,
                    ':cantidad'          => -$cantKardex,
                    ':tipo_movimiento'   => $tipoMovGuardar,
                    ':referencia_tipo'   => $refTipoGuardar,
                    ':referencia_id'     => $idOrigen,
                    ':motivo'            => $motivoDestino,
                    ':ubicacion_origen'  => $ubicacion,
                    ':ubicacion_destino' => $ubicacion,
                    ':costo_unitario'    => $costoUnitario,
                ];
                if ($caps['has_transfer_group_uuid']) {
                    $paramsDest[':transfer_group_uuid'] = $uuid;
                }
                if ($caps['has_referencia_documento']) {
                    $paramsDest[':referencia_documento'] = $docRefNum !== '' ? $docRefNum : null;
                }
                if ($caps['has_alcance_compensacion']) {
                    $paramsDest[':alcance_compensacion'] = $alcance;
                }
                $stmtIns->execute($paramsDest);
                $idMovDestino = (int)$db->lastInsertId();

                // 8. Auto-verificación anti-doble-conteo frente al trigger `after_stock_insert`
                $piernasSync = [
                    ['id_prod' => $idOrigen,  'pre' => $invOrigenPreInsert,  'delta' => $cantKardex],
                    ['id_prod' => $idDestino, 'pre' => $invDestinoPreInsert, 'delta' => -$cantKardex],
                ];
                $huboTrigger = false;
                $huboManual  = false;

                foreach ($piernasSync as $leg) {
                    $post       = $leerInvRow($leg['id_prod']);
                    $cambioReal = $post['disp'] - $leg['pre']['disp'];

                    if ($post['exists'] && $cambioReal === $leg['delta']) {
                        $huboTrigger = true;
                        continue;
                    }
                    if ($cambioReal === 0) {
                        $huboManual = true;
                        if ($post['exists']) {
                            $stmtUpdInv = $db->prepare('
                                UPDATE inventario
                                SET cantidad_disponible = cantidad_disponible + :delta,
                                    updated_at = CURRENT_TIMESTAMP
                                WHERE id = :id
                            ');
                            $stmtUpdInv->execute([
                                ':delta' => $leg['delta'],
                                ':id'    => $post['id'],
                            ]);
                        } else {
                            $stmtInsInv = $db->prepare('
                                INSERT INTO inventario (id_producto, ubicacion, cantidad_disponible, cantidad_reservada)
                                VALUES (:id_prod, :ubi, :delta, 0)
                            ');
                            $stmtInsInv->execute([
                                ':id_prod' => $leg['id_prod'],
                                ':ubi'     => $ubicacion,
                                ':delta'   => $leg['delta'],
                            ]);
                        }
                        continue;
                    }

                    throw new \RuntimeException(
                        "Efecto inesperado de trigger en inventario para producto #{$leg['id_prod']}: esperado {$leg['delta']}, observado {$cambioReal}."
                    );
                }

                $triggerDetectado = $huboTrigger && !$huboManual;
            }

            // 9. Verificación matemática de cuadre neto = 0 antes del COMMIT
            $saldosOrigenDespues  = $leerKardexYReservas($idOrigen);
            $saldosDestinoDespues = $leerKardexYReservas($idDestino);

            $deltaOrigenNeto  = $saldosOrigenDespues['disponible'] - $origenDispAntes;
            $deltaDestinoNeto = $saldosDestinoDespues['disponible'] - $destinoDispAntes;
            $cuadreNeto       = $deltaOrigenNeto + $deltaDestinoNeto;

            if ($cuadreNeto !== 0) {
                throw new \RuntimeException("Descuadre neto detectado ({$cuadreNeto}); transacción revertida.");
            }

            $estadoOrigenDespues  = $estadoPorStock($saldosOrigenDespues['disponible'], $prodOrigen);
            $estadoDestinoDespues = $estadoPorStock($saldosDestinoDespues['disponible'], $prodDestino);
            $overrideAplicado     = ($destinoProyectado < 0 && $permitirNegativo);

            // 10. Registro de auditoría no fatal dentro de la misma transacción
            try {
                AuditoriaModel::registrar(
                    'stock',
                    $idMovDestino ?: $idDestino,
                    'crear',
                    $idUsuarioFinal,
                    [
                        'transfer_group_uuid'   => $uuid,
                        'id_producto_origen'    => $idOrigen,
                        'origen_disponible'     => $origenDispAntes,
                        'origen_kardex'         => $saldosOrigenAntes['kardex'],
                        'origen_reservas'       => $saldosOrigenAntes['reservas'],
                        'id_producto_destino'   => $idDestino,
                        'destino_disponible'    => $destinoDispAntes,
                        'destino_kardex'        => $saldosDestinoAntes['kardex'],
                        'destino_reservas'      => $saldosDestinoAntes['reservas'],
                    ],
                    [
                        'transfer_group_uuid'          => $uuid,
                        'tipo_movimiento'              => $tipoMovGuardar,
                        'alcance'                      => $alcance,
                        'cantidad_solicitada'          => $cantidad,
                        'cantidad_kardex'              => $cantKardex,
                        'reservas_movidas'             => $unidReservasMovidas,
                        'pedidos_reasignados'          => $pedidosReasignados,
                        'movimiento_origen_id'         => $idMovOrigen,
                        'movimiento_destino_id'        => $idMovDestino,
                        'referencia_tipo'              => $refTipoGuardar,
                        'referencia_documento'         => $docRefNum !== '' ? $docRefNum : null,
                        'ubicacion'                    => $ubicacion,
                        'origen_disponible_despues'    => $saldosOrigenDespues['disponible'],
                        'destino_disponible_despues'   => $saldosDestinoDespues['disponible'],
                        'cuadre_neto'                  => $cuadreNeto,
                        'override_negativo'            => $overrideAplicado,
                        'autorizacion_negativo_motivo' => $overrideAplicado ? $overrideMotivo : null,
                        'motivo'                       => $motivo,
                    ],
                    $db
                );
            } catch (\Throwable $eAudit) {
                error_log('Advertencia auditoría compensación SKU: ' . $eAudit->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            }

            if ($ownTx) {
                $db->commit();
            }

            return [
                'success'                  => true,
                'http_status'              => 200,
                'code'                     => 'OK',
                'message'                  => "Compensación registrada correctamente ({$cantidad} u. de {$prodOrigen['nombre']} → {$prodDestino['nombre']}). Cuadre neto: 0.",
                'transfer_group_uuid'      => $uuid,
                'tipo_movimiento_guardado' => $tipoMovGuardar,
                'movimiento_origen_id'     => $idMovOrigen,
                'movimiento_destino_id'    => $idMovDestino,
                'cantidad_solicitada'      => $cantidad,
                'cantidad_kardex'          => $cantKardex,
                'reservas_movidas'         => $unidReservasMovidas,
                'pedidos_reasignados'      => $pedidosReasignados,
                'alcance'                  => $alcance,
                'referencia_tipo'          => $refTipoGuardar,
                'referencia_documento'     => $docRefNum !== '' ? $docRefNum : null,
                'ubicacion'                => $ubicacion,
                'cuadre_neto'              => $cuadreNeto,
                'override_aplicado'        => $overrideAplicado,
                'trigger_detectado'        => $triggerDetectado,
                'origen'                   => [
                    'id'              => $idOrigen,
                    'sku'             => $prodOrigen['sku'] ?? '',
                    'nombre'          => $prodOrigen['nombre'] ?? '',
                    'activo'          => (int)($prodOrigen['activo'] ?? 1),
                    'antes'           => $origenDispAntes,
                    'despues'         => $saldosOrigenDespues['disponible'],
                    'kardex_despues'  => $saldosOrigenDespues['kardex'],
                    'reservas_despues'=> $saldosOrigenDespues['reservas'],
                    'estado'          => $estadoOrigenDespues,
                ],
                'destino'                  => [
                    'id'              => $idDestino,
                    'sku'             => $prodDestino['sku'] ?? '',
                    'nombre'          => $prodDestino['nombre'] ?? '',
                    'activo'          => (int)($prodDestino['activo'] ?? 1),
                    'antes'           => $destinoDispAntes,
                    'despues'         => $saldosDestinoDespues['disponible'],
                    'kardex_despues'  => $saldosDestinoDespues['kardex'],
                    'reservas_despues'=> $saldosDestinoDespues['reservas'],
                    'estado'          => $estadoDestinoDespues,
                ],
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $db && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Error en registrarCompensacionSku: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [
                'success'     => false,
                'http_status' => 500,
                'code'        => 'TX_ERROR',
                'message'     => 'Error transaccional al registrar la compensación: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Obtener movimientos por rango de fechas
     * 
     * @param string $fechaInicio Fecha inicio (YYYY-MM-DD)
     * @param string $fechaFin Fecha fin (YYYY-MM-DD)
     * @param array $filtros Filtros adicionales: tipo_movimiento, id_producto, id_usuario
     * @return array Lista de movimientos
     */
    public static function obtenerMovimientosPorFecha($fechaInicio, $fechaFin, $filtros = [])
    {
        try {
            $db = (new Conexion())->conectar();
            $caps = self::obtenerCapacidadesEsquema($db);
            $colTgu     = $caps['has_transfer_group_uuid']  ? 's.transfer_group_uuid'  : 'NULL AS transfer_group_uuid';
            $colRefDoc  = $caps['has_referencia_documento'] ? 's.referencia_documento' : 'NULL AS referencia_documento';
            $colAlcance = $caps['has_alcance_compensacion'] ? 's.alcance_compensacion' : 'NULL AS alcance_compensacion';

            $where = [];
            $params = [];

            $ignorarFechas = !empty($filtros['ignorar_fechas']) || $fechaInicio === null || $fechaFin === null || $fechaInicio === '' || $fechaFin === '';
            if (!$ignorarFechas) {
                $where[] = 's.created_at >= :fecha_inicio';
                $where[] = 's.created_at <= :fecha_fin';
                $params[':fecha_inicio'] = $fechaInicio . ' 00:00:00';
                $params[':fecha_fin'] = $fechaFin . ' 23:59:59';
            }
            
            if (!empty($filtros['tipo_movimiento'])) {
                $where[] = 's.tipo_movimiento = :tipo_movimiento';
                $params[':tipo_movimiento'] = $filtros['tipo_movimiento'];
            }
            
            if (!empty($filtros['id_producto'])) {
                $where[] = 's.id_producto = :id_producto';
                $params[':id_producto'] = $filtros['id_producto'];
            }

            if (!empty($filtros['transfer_group_uuid'])) {
                $grupo = trim((string)$filtros['transfer_group_uuid']);
                if ($caps['has_transfer_group_uuid']) {
                    $where[] = '(s.transfer_group_uuid = :tgu_exact OR s.motivo LIKE :tgu_tag)';
                    $params[':tgu_exact'] = $grupo;
                    $params[':tgu_tag'] = '%[COMP-SKU:' . $grupo . ']%';
                } else {
                    $where[] = 's.motivo LIKE :tgu_tag';
                    $params[':tgu_tag'] = '%[COMP-SKU:' . $grupo . ']%';
                }
            }
            
            if (!empty($filtros['id_usuario'])) {
                if (is_array($filtros['id_usuario'])) {
                    if (empty($filtros['id_usuario'])) {
                         $where[] = '1 = 0';
                    } else {
                         $inIds = implode(',', array_map('intval', $filtros['id_usuario']));
                         $where[] = "(s.id_usuario IN ($inIds) OR p.id_usuario_creador IN ($inIds))";
                    }
                } else {
                    $where[] = '(s.id_usuario = :id_usuario OR p.id_usuario_creador = :id_usuario_prod)';
                    $params[':id_usuario'] = $filtros['id_usuario'];
                    $params[':id_usuario_prod'] = $filtros['id_usuario'];
                }
            }
            
            $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
            
            $sql = "SELECT 
                        s.id,
                        s.id_producto,
                        p.nombre AS producto,
                        p.sku AS producto_sku,
                        s.id_usuario,
                        u.nombre AS usuario,
                        s.cantidad,
                        s.tipo_movimiento,
                        s.referencia_tipo,
                        s.referencia_id,
                        {$colTgu},
                        {$colRefDoc},
                        {$colAlcance},
                        p_ref.nombre AS contraparte_nombre,
                        p_ref.sku AS contraparte_sku,
                        s.motivo,
                        s.ubicacion_origen,
                        s.ubicacion_destino,
                        s.costo_unitario,
                        s.created_at
                    FROM stock s
                    LEFT JOIN productos p ON p.id = s.id_producto
                    LEFT JOIN usuarios u ON u.id = s.id_usuario
                    LEFT JOIN productos p_ref
                           ON p_ref.id = s.referencia_id
                          AND (s.tipo_movimiento = 'compensacion_sku' OR s.referencia_tipo = 'compensacion_sku' OR s.motivo LIKE '[COMP-SKU:%')
                    {$whereClause}
                    ORDER BY s.created_at DESC, s.id DESC";
            
            $stmt = $db->prepare($sql);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Error al obtener movimientos por fecha: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }

    /**
     * Obtener resumen de movimientos por período
     * 
     * @param string $periodo 'dia', 'semana', 'mes', 'año'
     * @return array Resumen con entradas, salidas, ajustes
     */
    public static function obtenerResumenMovimientos($periodo = 'mes')
    {
        try {
            $db = (new Conexion())->conectar();
            
            $dateCondition = match($periodo) {
                'dia' => 'DATE(s.created_at) = CURDATE()',
                'semana' => 'YEARWEEK(s.created_at) = YEARWEEK(NOW())',
                'mes' => 'YEAR(s.created_at) = YEAR(NOW()) AND MONTH(s.created_at) = MONTH(NOW())',
                'año' => 'YEAR(s.created_at) = YEAR(NOW())',
                default => 'YEAR(s.created_at) = YEAR(NOW()) AND MONTH(s.created_at) = MONTH(NOW())'
            };
            
            $sql = "SELECT 
                        COUNT(*) as total_movimientos,
                        SUM(CASE WHEN tipo_movimiento = 'entrada' THEN cantidad ELSE 0 END) as total_entradas,
                        SUM(CASE WHEN tipo_movimiento = 'salida' THEN ABS(cantidad) ELSE 0 END) as total_salidas,
                        SUM(CASE WHEN tipo_movimiento = 'ajuste' THEN cantidad ELSE 0 END) as total_ajustes,
                        SUM(CASE WHEN tipo_movimiento = 'devolucion' THEN cantidad ELSE 0 END) as total_devoluciones,
                        SUM(CASE WHEN tipo_movimiento = 'transferencia' THEN cantidad ELSE 0 END) as total_transferencias,
                        SUM(CASE WHEN tipo_movimiento = 'compensacion_sku' THEN ABS(cantidad) ELSE 0 END) as total_compensaciones
                    FROM stock s
                    WHERE {$dateCondition}";
            
            $stmt = $db->query($sql);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (PDOException $e) {
            error_log('Error al obtener resumen de movimientos: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }

    /**
     * Generar reporte Kardex para un producto
     * Muestra el historial de movimientos con saldo acumulado
     * 
     * @param int $idProducto ID del producto
     * @param string $fechaInicio Fecha inicio
     * @param string $fechaFin Fecha fin
     * @return array Kardex con movimientos y saldos
     */
    public static function generarReporteKardex($idProducto = null, $fechaInicio, $fechaFin, $numeroOrden = null)
    {
        try {
            $db = (new Conexion())->conectar();
            
            // Si hay número de orden, primero obtener IDs asociados para stats si es necesario, 
            // o simplemente adaptar la query principal.
            
            // 1. Saldo inicial (solo tiene sentido si filtramos por PRODUCTO único)
            $saldoInicial = 0;
            if ($idProducto) {
                $stmtInicial = $db->prepare('
                    SELECT COALESCE(SUM(cantidad), 0) as saldo_inicial
                    FROM stock
                    WHERE id_producto = :id_producto
                    AND created_at < :fecha_inicio
                ');
                $stmtInicial->execute([
                    ':id_producto' => $idProducto,
                    ':fecha_inicio' => $fechaInicio . ' 00:00:00'
                ]);
                $saldoInicial = (int)$stmtInicial->fetchColumn();
            }
            
            // 2. Query Principal
            // Construcción dinámica de condiciones
            $conditions = ['s.created_at >= :fecha_inicio', 's.created_at <= :fecha_fin'];
            $params = [
                ':fecha_inicio' => $fechaInicio . ' 00:00:00',
                ':fecha_fin' => $fechaFin . ' 23:59:59'
            ];

            if ($idProducto) {
                $conditions[] = 's.id_producto = :id_producto';
                $params[':id_producto'] = $idProducto;
            }

            if ($numeroOrden) {
                // Buscamos por número de orden en la tabla pedidos
                // OJO: La relación es stock -> pedido
                $conditions[] = 'p.numero_orden = :numero_orden';
                $params[':numero_orden'] = $numeroOrden;
            }

            $caps = self::obtenerCapacidadesEsquema($db);
            $colTgu     = $caps['has_transfer_group_uuid']  ? 's.transfer_group_uuid'  : 'NULL AS transfer_group_uuid';
            $colRefDoc  = $caps['has_referencia_documento'] ? 's.referencia_documento' : 'NULL AS referencia_documento';
            $colAlcance = $caps['has_alcance_compensacion'] ? 's.alcance_compensacion' : 'NULL AS alcance_compensacion';

            $sql = "
                SELECT 
                    s.id,
                    s.created_at as fecha,
                    s.tipo_movimiento,
                    s.referencia_tipo,
                    s.referencia_id,
                    {$colTgu},
                    {$colRefDoc},
                    {$colAlcance},
                    p_ref.nombre as contraparte_nombre,
                    p_ref.sku as contraparte_sku,
                    s.motivo,
                    s.cantidad,
                    s.costo_unitario,
                    u.nombre as usuario,
                    p.es_combo,
                    p.numero_orden,
                    p.id as pedido_id,
                    u_prod.nombre as producto_nombre,
                    u_prod.sku as producto_sku
                FROM stock s
                LEFT JOIN usuarios u ON u.id = s.id_usuario
                LEFT JOIN pedidos p ON s.referencia_tipo = 'pedido' AND p.id = s.referencia_id
                LEFT JOIN productos u_prod ON s.id_producto = u_prod.id
                LEFT JOIN productos p_ref
                       ON p_ref.id = s.referencia_id
                      AND (s.tipo_movimiento = 'compensacion_sku' OR s.referencia_tipo = 'compensacion_sku' OR s.motivo LIKE '[COMP-SKU:%')
                WHERE " . implode(' AND ', $conditions) . "
                ORDER BY s.created_at ASC, s.id ASC
            ";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);

            $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Para each movimiento que es de un combo, obtener los productos del combo
            foreach ($movimientos as &$mov) {
                if ($mov['es_combo'] == 1 && $mov['pedido_id']) {
                    // Obtener todos los productos de este pedido combo
                    $stmtComboProds = $db->prepare('
                        SELECT 
                            pp.id_producto,
                            pp.cantidad,
                            prod.nombre as producto_nombre,
                            prod.sku
                        FROM pedidos_productos pp
                        LEFT JOIN productos prod ON prod.id = pp.id_producto
                        WHERE pp.id_pedido = :pedido_id
                    ');
                    $stmtComboProds->execute([':pedido_id' => $mov['pedido_id']]);
                    $mov['productos_combo'] = $stmtComboProds->fetchAll(PDO::FETCH_ASSOC);
                }
            }
            
            // Calcular saldo acumulado
            $saldo = $saldoInicial;
            foreach ($movimientos as &$mov) {
                $saldo += (int)$mov['cantidad'];
                $mov['saldo'] = $saldo;
            }
            
            return [
                'saldo_inicial' => $saldoInicial,
                'movimientos' => $movimientos,
                'saldo_final' => $saldo
            ];
        } catch (PDOException $e) {
            error_log('Error al generar kardex: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return ['saldo_inicial' => 0, 'movimientos' => [], 'saldo_final' => 0];
        }
    }

    /**
     * Obtener movimientos por tipo
     * 
     * @param string $tipoMovimiento Tipo de movimiento (entrada, salida, ajuste, devolucion, transferencia)
     * @param int $limite Límite de resultados
     * @return array Lista de movimientos
     */
    public static function obtenerPorTipo($tipoMovimiento, $limite = 50)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare('
                SELECT 
                    s.id,
                    s.id_producto,
                    p.nombre AS producto,
                    s.cantidad,
                    s.motivo,
                    s.ubicacion_destino,
                    s.created_at,
                    u.nombre AS usuario
                FROM stock s
                LEFT JOIN productos p ON p.id = s.id_producto
                LEFT JOIN usuarios u ON u.id = s.id_usuario
                WHERE s.tipo_movimiento = :tipo
                ORDER BY s.created_at DESC
                LIMIT :limite
            ');
            $stmt->bindValue(':tipo', $tipoMovimiento, PDO::PARAM_STR);
            $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('Error al obtener movimientos por tipo: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [];
        }
    }

    /**
     * Obtener Resumen de Stock por período integrando compensaciones SKU y ajustes manuales
     * tanto en el período consultado (`ajustes_compensaciones`) como en el saldo inicial
     * histórico arrastrado (`stock_inicial`), sin duplicar descuentos con `pedidos_productos`.
     *
     * Fórmula:
     *   stock_final = stock_inicial + ajustes_compensaciones - salidas - en_proceso
     *
     * @param string   $fechaDesde YYYY-MM-DD
     * @param string   $fechaHasta YYYY-MM-DD
     * @param int      $idCliente  0 para todos los clientes (admin)
     * @param PDO|null $pdo
     * @return array{filas: array, totales: array}
     */
    public static function obtenerResumenStockPeriodo(string $fechaDesde, string $fechaHasta, int $idCliente = 0, ?PDO $pdo = null): array
    {
        $totalesVacios = [
            'stock_inicial'          => 0,
            'ajustes_compensaciones' => 0,
            'salidas'                => 0,
            'en_proceso'             => 0,
            'stock_final'            => 0,
        ];

        try {
            $db = $pdo ?: (new Conexion())->conectar();

            $params = [
                ':hasta1'        => $fechaHasta . ' 23:59:59',
                ':desde_adj_ini' => $fechaDesde . ' 00:00:00',
                ':desde2'        => $fechaDesde,
                ':desde_adj_per' => $fechaDesde . ' 00:00:00',
                ':hasta_adj_per' => $fechaHasta . ' 23:59:59',
                ':desde3'        => $fechaDesde,
                ':hasta3'        => $fechaHasta,
                ':desde4'        => $fechaDesde . ' 00:00:00',
                ':hasta4'        => $fechaHasta . ' 23:59:59',
            ];

            $whereClienteSalidasIni = '';
            $whereClienteSalidas    = '';
            $whereClienteProceso    = '';
            $whereProductoCliente   = '';

            if ($idCliente > 0) {
                $whereClienteSalidasIni = 'AND pe.id_cliente = :cli_ini';
                $whereClienteSalidas    = 'AND pe.id_cliente = :cli_sal';
                $whereClienteProceso    = 'AND pe.id_cliente = :cli_proc';
                $whereProductoCliente   = "AND (
                    pr.id_usuario_creador = :cli_prod_creator
                    OR pr.id IN (
                        SELECT DISTINCT pp_c.id_producto
                        FROM pedidos_productos pp_c
                        INNER JOIN pedidos p_c ON p_c.id = pp_c.id_pedido
                        WHERE p_c.id_cliente = :cli_prod
                    )
                )";
                $params[':cli_ini']          = $idCliente;
                $params[':cli_sal']          = $idCliente;
                $params[':cli_proc']         = $idCliente;
                $params[':cli_prod_creator'] = $idCliente;
                $params[':cli_prod']         = $idCliente;
            }

            // Subconsulta externa con WHERE (compatible con MySQL 5.7/8.x, MariaDB y SQLite)
            $sql = "
                SELECT *
                FROM (
                    SELECT
                        pr.id     AS id_producto,
                        pr.nombre AS producto,
                        pr.sku,

                        -- STOCK INICIAL: Entradas hasta fecha_hasta + Comp./Ajustes previos a fecha_desde - Entregas previas a fecha_desde
                        (
                            COALESCE((
                                SELECT SUM(s.cantidad)
                                FROM stock s
                                WHERE s.id_producto = pr.id
                                  AND s.tipo_movimiento = 'entrada'
                                  AND s.created_at <= :hasta1
                            ), 0)
                            +
                            COALESCE((
                                SELECT SUM(s.cantidad)
                                FROM stock s
                                WHERE s.id_producto = pr.id
                                  AND s.tipo_movimiento IN ('compensacion_sku', 'ajuste')
                                  AND (s.referencia_tipo IS NULL OR s.referencia_tipo <> 'pedido')
                                  AND s.created_at < :desde_adj_ini
                            ), 0)
                            -
                            COALESCE((
                                SELECT SUM(pp.cantidad)
                                FROM pedidos_productos pp
                                INNER JOIN pedidos pe ON pe.id = pp.id_pedido
                                WHERE pp.id_producto = pr.id
                                  AND pe.id_estado IN (3, 14)
                                  AND COALESCE(pe.fecha_entrega, DATE(pe.fecha_ingreso)) < :desde2
                                  {$whereClienteSalidasIni}
                            ), 0)
                        ) AS stock_inicial,

                        -- COMP. / AJUSTES DEL PERÍODO: solo movimientos no-pedido para evitar doble conteo con pedidos_productos
                        COALESCE((
                            SELECT SUM(s.cantidad)
                            FROM stock s
                            WHERE s.id_producto = pr.id
                              AND s.tipo_movimiento IN ('compensacion_sku', 'ajuste')
                              AND (s.referencia_tipo IS NULL OR s.referencia_tipo <> 'pedido')
                              AND s.created_at BETWEEN :desde_adj_per AND :hasta_adj_per
                        ), 0) AS ajustes_compensaciones,

                        -- SALIDAS: unidades en pedidos entregados (estado 3 o 14) en el período
                        COALESCE((
                            SELECT SUM(pp.cantidad)
                            FROM pedidos_productos pp
                            INNER JOIN pedidos pe ON pe.id = pp.id_pedido
                            WHERE pp.id_producto = pr.id
                              AND pe.id_estado IN (3, 14)
                              AND COALESCE(pe.fecha_entrega, DATE(pe.fecha_ingreso)) BETWEEN :desde3 AND :hasta3
                              {$whereClienteSalidas}
                        ), 0) AS salidas,

                        -- EN PROCESO: unidades en pedidos con otros estados activos en el período
                        COALESCE((
                            SELECT SUM(pp.cantidad)
                            FROM pedidos_productos pp
                            INNER JOIN pedidos pe ON pe.id = pp.id_pedido
                            WHERE pp.id_producto = pr.id
                              AND pe.id_estado NOT IN (3, 14)
                              AND pe.fecha_ingreso BETWEEN :desde4 AND :hasta4
                              {$whereClienteProceso}
                        ), 0) AS en_proceso

                    FROM productos pr
                    WHERE pr.activo = 1
                    {$whereProductoCliente}
                ) resumen
                WHERE (
                    resumen.stock_inicial <> 0
                    OR resumen.ajustes_compensaciones <> 0
                    OR resumen.salidas <> 0
                    OR resumen.en_proceso <> 0
                )
                ORDER BY resumen.producto ASC, resumen.id_producto ASC
            ";

            $stmt = $db->prepare($sql);
            foreach ($params as $k => $v) {
                if (is_int($v)) {
                    $stmt->bindValue($k, $v, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($k, $v, PDO::PARAM_STR);
                }
            }
            $stmt->execute();
            $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($filas as &$f) {
                $f['id_producto']            = (int)$f['id_producto'];
                $f['stock_inicial']          = (int)$f['stock_inicial'];
                $f['ajustes_compensaciones'] = (int)$f['ajustes_compensaciones'];
                $f['salidas']                = (int)$f['salidas'];
                $f['en_proceso']             = (int)$f['en_proceso'];
                $f['stock_final']            = $f['stock_inicial'] + $f['ajustes_compensaciones'] - $f['salidas'] - $f['en_proceso'];
            }
            unset($f);

            $totales = [
                'stock_inicial'          => array_sum(array_column($filas, 'stock_inicial')),
                'ajustes_compensaciones' => array_sum(array_column($filas, 'ajustes_compensaciones')),
                'salidas'                => array_sum(array_column($filas, 'salidas')),
                'en_proceso'             => array_sum(array_column($filas, 'en_proceso')),
                'stock_final'            => array_sum(array_column($filas, 'stock_final')),
            ];

            return [
                'filas'   => $filas,
                'totales' => $totales,
            ];
        } catch (PDOException $e) {
            error_log('Error al obtener resumen de stock por período: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            return [
                'filas'   => [],
                'totales' => $totalesVacios,
            ];
        }
    }
}
