<?php
/**
 * ForwardingModel
 *
 * Modelo para operaciones CRUD sobre las tablas de forwarding:
 * - forwarding_providers: catálogo de proveedores externos
 * - forwarding_rules: reglas cliente → proveedor
 * - forwarding_log: historial de envíos
 */

include_once __DIR__ . '/conexion.php';

class ForwardingModel
{
    // =========================================================================
    // PROVIDERS
    // =========================================================================

    /**
     * Obtener todos los proveedores.
     * @param bool $soloActivos Si true, filtra solo activos
     * @return array
     */
    public static function obtenerProveedores($soloActivos = false)
    {
        try {
            $db = (new Conexion())->conectar();
            $sql = "SELECT * FROM forwarding_providers";
            if ($soloActivos) $sql .= " WHERE activo = 1";
            $sql .= " ORDER BY nombre ASC";
            $stmt = $db->query($sql);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerProveedores error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener un proveedor por ID.
     * @param int $id
     * @return array|null
     */
    public static function obtenerProveedorPorId($id)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT * FROM forwarding_providers WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerProveedorPorId error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Obtener un proveedor por slug (retorna el primero activo o encontrado).
     * @param string $slug
     * @return array|null
     */
    public static function obtenerProveedorPorSlug($slug)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT * FROM forwarding_providers WHERE slug = :slug ORDER BY activo DESC, id ASC LIMIT 1");
            $stmt->execute([':slug' => $slug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerProveedorPorSlug error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Obtener todos los proveedores asociados a un slug determinado.
     * @param string $slug
     * @return array
     */
    public static function obtenerProveedoresPorSlug($slug)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT * FROM forwarding_providers WHERE slug = :slug ORDER BY id ASC");
            $stmt->execute([':slug' => $slug]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerProveedoresPorSlug error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Crear un proveedor.
     * @param array $data
     * @return int|false ID del proveedor creado o false
     */
    public static function crearProveedor($data)
    {
        try {
            $db = (new Conexion())->conectar();
            try {
                $stmt = $db->prepare("
                    INSERT INTO forwarding_providers 
                        (nombre, slug, base_url, auth_endpoint, order_endpoint, auth_method, credentials, default_config, activo)
                    VALUES 
                        (:nombre, :slug, :base_url, :auth_endpoint, :order_endpoint, :auth_method, :credentials, :default_config, :activo)
                ");
                $stmt->execute([
                    ':nombre'         => $data['nombre'],
                    ':slug'           => $data['slug'],
                    ':base_url'       => rtrim($data['base_url'], '/'),
                    ':auth_endpoint'  => $data['auth_endpoint'] ?? '/api/AccountApi',
                    ':order_endpoint' => $data['order_endpoint'] ?? '/api/Orders/OrderAndOrderDetail',
                    ':auth_method'    => $data['auth_method'] ?? 'bearer_jwt',
                    ':credentials'    => is_string($data['credentials']) ? $data['credentials'] : json_encode($data['credentials']),
                    ':default_config' => isset($data['default_config']) ? (is_string($data['default_config']) ? $data['default_config'] : json_encode($data['default_config'])) : null,
                    ':activo'         => $data['activo'] ?? 1,
                ]);
            } catch (PDOException $pdoEx) {
                $stmt = $db->prepare("
                    INSERT INTO forwarding_providers 
                        (nombre, slug, base_url, auth_method, credentials, activo)
                    VALUES 
                        (:nombre, :slug, :base_url, :auth_method, :credentials, :activo)
                ");
                $stmt->execute([
                    ':nombre'      => $data['nombre'],
                    ':slug'        => $data['slug'],
                    ':base_url'    => rtrim($data['base_url'], '/'),
                    ':auth_method' => $data['auth_method'] ?? 'bearer_jwt',
                    ':credentials' => is_string($data['credentials']) ? $data['credentials'] : json_encode($data['credentials']),
                    ':activo'      => $data['activo'] ?? 1,
                ]);
            }
            $nuevoId = (int) $db->lastInsertId();
            if ($nuevoId > 0) {
                $slugCreado = strtolower(trim($data['slug'] ?? ''));
                if ($slugCreado === 'shipedge') {
                    self::sembrarPlantillaShipEdge($nuevoId, false);
                    self::sembrarEstadosShipEdge();
                } elseif ($slugCreado === 'mailamericas_sv' || str_contains($slugCreado, 'mailamericas')) {
                    self::sembrarPlantillaMailAmericasSV($nuevoId, false);
                    self::sembrarEstadosMailAmericasSV($slugCreado ?: 'mailamericas_sv');
                } elseif ($slugCreado === 'dovexpress' || str_contains($slugCreado, 'dovexpress')) {
                    self::sembrarPlantillaDovExpress($nuevoId, false);
                    self::sembrarEstadosDovExpress($slugCreado ?: 'dovexpress');
                } elseif ($slugCreado === 'hlexpress' || str_contains($slugCreado, 'hlexpress') || str_contains($slugCreado, 'hl')) {
                    self::sembrarPlantillaHLExpress($nuevoId, false);
                    self::sembrarEstadosHLExpress($slugCreado ?: 'hlexpress');
                } elseif (!self::clonarMapeosDesdeSlug($nuevoId, $slugCreado, false)) {
                    self::sembrarPlantillaPorSlug($nuevoId, $slugCreado, false);
                }
            }
            return $nuevoId;
        } catch (Exception $e) {
            error_log("ForwardingModel::crearProveedor error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Actualizar un proveedor.
     * @param int $id
     * @param array $data
     * @return bool
     */
    public static function actualizarProveedor($id, $data)
    {
        try {
            $db = (new Conexion())->conectar();
            $sets = [];
            $params = [':id' => $id];

            $fields = ['nombre', 'slug', 'base_url', 'auth_endpoint', 'order_endpoint', 'auth_method', 'activo'];
            foreach ($fields as $f) {
                if (array_key_exists($f, $data)) {
                    $sets[] = "$f = :$f";
                    $params[":$f"] = $data[$f];
                }
            }
            // Campos JSON
            if (array_key_exists('credentials', $data)) {
                $sets[] = "credentials = :credentials";
                $params[':credentials'] = is_string($data['credentials']) ? $data['credentials'] : json_encode($data['credentials']);
            }
            if (array_key_exists('default_config', $data)) {
                $sets[] = "default_config = :default_config";
                $params[':default_config'] = is_string($data['default_config']) ? $data['default_config'] : json_encode($data['default_config']);
            }

            if (empty($sets)) return false;

            $sql = "UPDATE forwarding_providers SET " . implode(', ', $sets) . " WHERE id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount() >= 0;
        } catch (Exception $e) {
            error_log("ForwardingModel::actualizarProveedor error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Toggle activo de un proveedor.
     * @param int $id
     * @param int $activo 0 o 1
     * @return bool
     */
    public static function toggleProveedor($id, $activo)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("UPDATE forwarding_providers SET activo = :activo WHERE id = :id");
            $stmt->execute([':id' => $id, ':activo' => (int)$activo]);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::toggleProveedor error: " . $e->getMessage());
            return false;
        }
    }

    // =========================================================================
    // RULES
    // =========================================================================

    /**
     * Obtener reglas activas para un cliente.
     * @param int $idCliente
     * @return array
     */
    public static function obtenerReglasActivasPorCliente($idCliente)
    {
        try {
            $db = (new Conexion())->conectar();

            // Intento 1: query completa con default_config
            // (puede fallar si la columna no existe aún en el schema del servidor)
            try {
                $stmt = $db->prepare("
                    SELECT r.*, p.nombre AS provider_nombre, p.slug, p.base_url,
                           p.auth_endpoint, p.order_endpoint, p.auth_method,
                           p.credentials, p.default_config AS provider_config
                    FROM forwarding_rules r
                    INNER JOIN forwarding_providers p ON p.id = r.id_provider
                    WHERE r.id_cliente = :id_cliente
                      AND r.activo = 1
                      AND p.activo = 1
                ");
                $stmt->execute([':id_cliente' => $idCliente]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $pdoEx) {
                // Fallback: la columna default_config puede no existir en todos los entornos.
                // Se loguea el error real y se reintenta sin esa columna.
                error_log("ForwardingModel::obtenerReglasActivasPorCliente: query principal falló ("
                    . $pdoEx->getMessage() . "). Usando fallback sin default_config para id_cliente={$idCliente}.");
                $stmt = $db->prepare("
                    SELECT r.*, p.nombre AS provider_nombre, p.slug, p.base_url,
                           p.auth_endpoint, p.order_endpoint, p.auth_method,
                           p.credentials, NULL AS provider_config
                    FROM forwarding_rules r
                    INNER JOIN forwarding_providers p ON p.id = r.id_provider
                    WHERE r.id_cliente = :id_cliente
                      AND r.activo = 1
                      AND p.activo = 1
                ");
                $stmt->execute([':id_cliente' => $idCliente]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerReglasActivasPorCliente error fatal para id_cliente={$idCliente}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener todas las reglas con nombres de cliente y proveedor.
     * @return array
     */
    public static function obtenerTodasLasReglas()
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->query("
                SELECT r.*, 
                       u.nombre AS cliente_nombre,
                       p.nombre AS provider_nombre, p.slug AS provider_slug
                FROM forwarding_rules r
                LEFT JOIN usuarios u ON u.id = r.id_cliente
                LEFT JOIN forwarding_providers p ON p.id = r.id_provider
                ORDER BY r.created_at DESC
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerTodasLasReglas error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener una regla por ID.
     * @param int $id
     * @return array|null
     */
    public static function obtenerReglaPorId(int $id): ?array
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT * FROM forwarding_rules WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerReglaPorId error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Crear una regla.
     * @param int $idCliente
     * @param int $idProvider
     * @param string|array|null $configOverride JSON
     * @param string $modoEnvio 'auto' | 'manual' | 'scheduled'
     * @param string|array|null $scheduleConfig JSON de horarios de corte
     * @return int|false
     */
    public static function crearRegla($idCliente, $idProvider, $configOverride = null, $modoEnvio = 'auto', $scheduleConfig = null)
    {
        try {
            $db = (new Conexion())->conectar();
            if (is_array($configOverride)) {
                $configOverride = json_encode($configOverride, JSON_UNESCAPED_UNICODE);
            }
            $modoEnvio = in_array($modoEnvio, ['auto', 'manual', 'scheduled'], true) ? $modoEnvio : 'auto';
            if ($scheduleConfig !== null || $modoEnvio === 'scheduled') {
                require_once __DIR__ . '/../services/ForwardingScheduleService.php';
                $normSchedule = ForwardingScheduleService::normalizeConfig($scheduleConfig);
                $scheduleConfigJson = json_encode($normSchedule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $scheduleConfigJson = null;
            }
            try {
                $stmt = $db->prepare("
                    INSERT INTO forwarding_rules (id_cliente, id_provider, activo, modo_envio, schedule_config, config_override)
                    VALUES (:id_cliente, :id_provider, 1, :modo_envio, :schedule_config, :config_override)
                ");
                $stmt->execute([
                    ':id_cliente'      => $idCliente,
                    ':id_provider'     => $idProvider,
                    ':modo_envio'      => $modoEnvio,
                    ':schedule_config' => $scheduleConfigJson,
                    ':config_override' => $configOverride,
                ]);
            } catch (PDOException $pdoEx) {
                try {
                    $stmt = $db->prepare("
                        INSERT INTO forwarding_rules (id_cliente, id_provider, activo, modo_envio, config_override)
                        VALUES (:id_cliente, :id_provider, 1, :modo_envio, :config_override)
                    ");
                    $stmt->execute([
                        ':id_cliente'      => $idCliente,
                        ':id_provider'     => $idProvider,
                        ':modo_envio'      => $modoEnvio === 'scheduled' ? 'manual' : $modoEnvio,
                        ':config_override' => $configOverride,
                    ]);
                } catch (PDOException $pdoEx2) {
                    $stmt = $db->prepare("
                        INSERT INTO forwarding_rules (id_cliente, id_provider, activo, config_override)
                        VALUES (:id_cliente, :id_provider, 1, :config_override)
                    ");
                    $stmt->execute([
                        ':id_cliente'      => $idCliente,
                        ':id_provider'     => $idProvider,
                        ':config_override' => $configOverride,
                    ]);
                }
            }
            return (int) $db->lastInsertId();
        } catch (Exception $e) {
            error_log("ForwardingModel::crearRegla error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Toggle activo de una regla.
     * @param int $id
     * @param int $activo
     * @return bool
     */
    public static function toggleRegla($id, $activo)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("UPDATE forwarding_rules SET activo = :activo WHERE id = :id");
            $stmt->execute([':id' => $id, ':activo' => (int)$activo]);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::toggleRegla error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Cambiar el modo de envío ('auto' | 'manual' | 'scheduled') de una regla.
     * @param int $id
     * @param string $modoEnvio
     * @param string|array|null $scheduleConfig
     * @return bool
     */
    public static function cambiarModoRegla($id, $modoEnvio, $scheduleConfig = null)
    {
        try {
            $modo = in_array($modoEnvio, ['auto', 'manual', 'scheduled'], true) ? $modoEnvio : 'auto';
            $db = (new Conexion())->conectar();

            if ($modo === 'scheduled') {
                require_once __DIR__ . '/../services/ForwardingScheduleService.php';
                $scheduleToSave = null;
                if ($scheduleConfig !== null) {
                    $scheduleToSave = json_encode(
                        ForwardingScheduleService::normalizeConfig($scheduleConfig),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    );
                } else {
                    $stCur = $db->prepare("SELECT schedule_config FROM forwarding_rules WHERE id = :id LIMIT 1");
                    $stCur->execute([':id' => (int)$id]);
                    $curCfg = $stCur->fetchColumn();
                    if (empty(trim((string)($curCfg ?? '')))) {
                        $scheduleToSave = json_encode(
                            ForwardingScheduleService::getDefaultConfig(),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        );
                    }
                }

                if ($scheduleToSave !== null) {
                    $stmt = $db->prepare("UPDATE forwarding_rules SET modo_envio = :modo, schedule_config = :sc WHERE id = :id");
                    $stmt->execute([':id' => (int)$id, ':modo' => $modo, ':sc' => $scheduleToSave]);
                    return true;
                }
            }

            $stmt = $db->prepare("UPDATE forwarding_rules SET modo_envio = :modo WHERE id = :id");
            $stmt->execute([':id' => (int)$id, ':modo' => $modo]);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::cambiarModoRegla error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Eliminar una regla.
     * @param int $id
     * @return bool
     */
    public static function eliminarRegla($id)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("DELETE FROM forwarding_rules WHERE id = :id");
            $stmt->execute([':id' => $id]);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::eliminarRegla error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Actualizar una regla (cliente, proveedor, modo_envio, schedule_config y/o config_override).
     * @param int $id
     * @param array $data  Claves permitidas: id_cliente, id_provider, modo_envio, schedule_config, activo, config_override
     * @return bool
     */
    public static function actualizarRegla($id, array $data)
    {
        try {
            $db = (new Conexion())->conectar();
            $sets   = [];
            $params = [':id' => $id];

            if (isset($data['id_cliente'])) {
                $sets[]                = 'id_cliente = :id_cliente';
                $params[':id_cliente'] = (int)$data['id_cliente'];
            }
            if (isset($data['id_provider'])) {
                $sets[]                 = 'id_provider = :id_provider';
                $params[':id_provider'] = (int)$data['id_provider'];
            }
            if (isset($data['modo_envio']) && in_array($data['modo_envio'], ['auto', 'manual', 'scheduled'], true)) {
                $sets[]                = 'modo_envio = :modo_envio';
                $params[':modo_envio'] = $data['modo_envio'];
            }
            if (array_key_exists('schedule_config', $data)) {
                $sets[] = 'schedule_config = :schedule_config';
                if ($data['schedule_config'] === null || $data['schedule_config'] === '') {
                    $params[':schedule_config'] = null;
                } else {
                    require_once __DIR__ . '/../services/ForwardingScheduleService.php';
                    $norm = ForwardingScheduleService::normalizeConfig($data['schedule_config']);
                    $params[':schedule_config'] = json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            } elseif (($data['modo_envio'] ?? '') === 'scheduled') {
                // Si se cambia a scheduled sin enviar schedule_config y la fila no tiene uno, inicializar default
                try {
                    $stCur = $db->prepare("SELECT schedule_config FROM forwarding_rules WHERE id = :id LIMIT 1");
                    $stCur->execute([':id' => (int)$id]);
                    $curCfg = $stCur->fetchColumn();
                    if (empty(trim((string)($curCfg ?? '')))) {
                        require_once __DIR__ . '/../services/ForwardingScheduleService.php';
                        $sets[] = 'schedule_config = :schedule_config';
                        $params[':schedule_config'] = json_encode(
                            ForwardingScheduleService::getDefaultConfig(),
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        );
                    }
                } catch (PDOException $ignored) {}
            }
            if (isset($data['activo'])) {
                $sets[]            = 'activo = :activo';
                $params[':activo'] = (int)$data['activo'];
            }
            if (array_key_exists('config_override', $data)) {
                $sets[]                    = 'config_override = :config_override';
                $valOverride               = $data['config_override'];
                $params[':config_override'] = is_array($valOverride) ? json_encode($valOverride, JSON_UNESCAPED_UNICODE) : $valOverride;
            }

            if (empty($sets)) return false;

            $sql = "UPDATE forwarding_rules SET " . implode(', ', $sets) . " WHERE id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::actualizarRegla error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Verificar si un pedido ya fue enviado exitosamente a un proveedor para una regla específica.
     * Usado para evitar reenvíos duplicados al disparar el forwarding diferido.
     *
     * @param int $idPedido
     * @param int $idRule
     * @return bool True si ya existe un registro status='success' para este pedido+regla
     */
    public static function yaFueEnviadoExitosamente(int $idPedido, int $idRule): bool
    {
        try {
            $db   = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT (
                    (SELECT COUNT(*) FROM forwarding_log
                     WHERE id_pedido = :id_pedido
                       AND id_rule   = :id_rule
                       AND status    = 'success')
                    +
                    (SELECT COUNT(*) FROM forwarding_guias fg
                     INNER JOIN forwarding_rules fr ON fr.id_provider = fg.id_provider
                     WHERE fg.id_pedido = :id_pedido2
                       AND fr.id        = :id_rule2)
                ) AS total
            ");
            $stmt->execute([
                ':id_pedido'  => $idPedido,
                ':id_rule'    => $idRule,
                ':id_pedido2' => $idPedido,
                ':id_rule2'   => $idRule,
            ]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (Exception $e) {
            error_log("ForwardingModel::yaFueEnviadoExitosamente error: " . $e->getMessage());
            return false; // En caso de error, no bloquear el reenvío
        }
    }

    /**
     * Obtener el registro exitoso de un pedido y regla si ya existe.
     * @param int $idPedido
     * @param int $idRule
     * @return array|null
     */
    public static function obtenerLogExitoso(int $idPedido, int $idRule)
    {
        try {
            $db   = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT id, external_order_id, created_at
                FROM forwarding_log
                WHERE id_pedido = :id_pedido
                  AND id_rule   = :id_rule
                  AND status    = 'success'
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmt->execute([
                ':id_pedido' => $idPedido,
                ':id_rule'   => $idRule,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return $row;

            // Fallback: verificar si ya existe en forwarding_guias
            $stmt2 = $db->prepare("
                SELECT fg.id, fg.numero_guia AS external_order_id, fg.created_at
                FROM forwarding_guias fg
                INNER JOIN forwarding_rules fr ON fr.id_provider = fg.id_provider
                WHERE fg.id_pedido = :id_pedido
                  AND fr.id        = :id_rule
                ORDER BY fg.id DESC
                LIMIT 1
            ");
            $stmt2->execute([
                ':id_pedido' => $idPedido,
                ':id_rule'   => $idRule,
            ]);
            $row2 = $stmt2->fetch(PDO::FETCH_ASSOC);
            return $row2 ?: null;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerLogExitoso error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Marcar otros logs previos en estado failed/pending/paused como resueltos/cancelados
     * cuando un envío tiene éxito, evitando reintentos o despachos redundantes.
     * @param int $idPedido
     * @param int $idRule
     * @param int $logExitosoId
     * @return bool
     */
    public static function marcarLogsPreviosResueltos(int $idPedido, int $idRule, int $logExitosoId): bool
    {
        try {
            $db   = (new Conexion())->conectar();
            $stmt = $db->prepare("
                UPDATE forwarding_log
                SET status = 'cancelled',
                    error_message = CONCAT('Superado por envío exitoso (Log #', :exitoso, ')')
                WHERE id_pedido = :id_pedido
                  AND status IN ('failed', 'pending', 'paused', 'scheduled')
                  AND id != :exitoso_id
            ");
            $stmt->execute([
                ':exitoso'    => $logExitosoId,
                ':id_pedido'  => $idPedido,
                ':exitoso_id' => $logExitosoId,
            ]);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::marcarLogsPreviosResueltos error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Registrar o mantener un pedido en estado 'paused' (En Pausa / Cola de Pre-Despacho)
     * sin duplicar filas si ya existe un registro 'paused' para el mismo pedido y proveedor.
     *
     * @param int $idPedido
     * @param int $idProvider
     * @param int $idRule
     * @param string $motivo
     * @return int|false ID del log en forwarding_log
     */
    public static function registrarOActualizarPausa(int $idPedido, int $idProvider, int $idRule, string $motivo)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmtChk = $db->prepare("
                SELECT id FROM forwarding_log
                WHERE id_pedido = :id_pedido
                  AND status IN ('paused', 'pending', 'scheduled')
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmtChk->execute([':id_pedido' => $idPedido]);
            $existingId = $stmtChk->fetchColumn();

            if ($existingId) {
                self::actualizarLog((int)$existingId, [
                    'id_provider'           => $idProvider,
                    'id_rule'               => $idRule,
                    'status'                => 'paused',
                    'scheduled_dispatch_at' => null,
                    'error_message'         => $motivo,
                ]);
                return (int)$existingId;
            }

            return self::registrarLog([
                'id_pedido'             => $idPedido,
                'id_provider'           => $idProvider,
                'id_rule'               => $idRule,
                'status'                => 'paused',
                'scheduled_dispatch_at' => null,
                'request_payload'       => json_encode(['estado_cola' => 'En espera de decisión manual / despacho', 'motivo' => $motivo], JSON_UNESCAPED_UNICODE),
                'error_message'         => $motivo,
                'attempts'              => 0,
            ]);
        } catch (Exception $e) {
            error_log("ForwardingModel::registrarOActualizarPausa error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Registrar o actualizar un pedido en estado 'scheduled' (Envíos Programados por Corte)
     * sin duplicar filas si ya existe un registro 'scheduled', 'paused' o 'pending'.
     *
     * @param int $idPedido
     * @param int $idProvider
     * @param int $idRule
     * @param string $scheduledUtc Fecha/hora exacta de despacho en UTC ('Y-m-d H:i:s')
     * @param string $motivo
     * @param array|null $metaPayload
     * @return int|false ID del log en forwarding_log
     */
    public static function registrarOActualizarProgramado(int $idPedido, int $idProvider, int $idRule, string $scheduledUtc, string $motivo, ?array $metaPayload = null)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmtChk = $db->prepare("
                SELECT id FROM forwarding_log
                WHERE id_pedido = :id_pedido
                  AND status IN ('scheduled', 'paused', 'pending')
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmtChk->execute([':id_pedido' => $idPedido]);
            $existingId = $stmtChk->fetchColumn();

            $payloadJson = json_encode([
                'estado_cola' => 'Programado para corte automático',
                'motivo'      => $motivo,
                'corte'       => $metaPayload,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($existingId) {
                self::actualizarLog((int)$existingId, [
                    'id_provider'           => $idProvider,
                    'id_rule'               => $idRule,
                    'status'                => 'scheduled',
                    'scheduled_dispatch_at' => $scheduledUtc,
                    'request_payload'       => $payloadJson,
                    'error_message'         => $motivo,
                    'attempts'              => 0,
                ]);
                return (int)$existingId;
            }

            return self::registrarLog([
                'id_pedido'             => $idPedido,
                'id_provider'           => $idProvider,
                'id_rule'               => $idRule,
                'status'                => 'scheduled',
                'scheduled_dispatch_at' => $scheduledUtc,
                'request_payload'       => $payloadJson,
                'error_message'         => $motivo,
                'attempts'              => 0,
            ]);
        } catch (Exception $e) {
            error_log("ForwardingModel::registrarOActualizarProgramado error: " . $e->getMessage());
            return false;
        }
    }

    // =========================================================================
    // LOGS
    // =========================================================================


    /**
     * Registrar un intento de forwarding.
     * @param array $data
     * @return int|false
     */
    public static function registrarLog($data)
    {
        try {
            $db = (new Conexion())->conectar();
            try {
                $stmt = $db->prepare("
                    INSERT INTO forwarding_log 
                        (id_pedido, id_provider, id_rule, request_payload, response_payload, 
                         http_status, status, error_message, external_order_id, attempts, scheduled_dispatch_at)
                    VALUES 
                        (:id_pedido, :id_provider, :id_rule, :request_payload, :response_payload,
                         :http_status, :status, :error_message, :external_order_id, :attempts, :scheduled_dispatch_at)
                ");
                $stmt->execute([
                    ':id_pedido'             => $data['id_pedido'],
                    ':id_provider'           => $data['id_provider'],
                    ':id_rule'               => $data['id_rule'] ?? 0,
                    ':request_payload'       => $data['request_payload'] ?? null,
                    ':response_payload'      => $data['response_payload'] ?? null,
                    ':http_status'           => $data['http_status'] ?? null,
                    ':status'                => $data['status'] ?? 'pending',
                    ':error_message'         => $data['error_message'] ?? null,
                    ':external_order_id'     => $data['external_order_id'] ?? null,
                    ':attempts'              => $data['attempts'] ?? 1,
                    ':scheduled_dispatch_at' => $data['scheduled_dispatch_at'] ?? null,
                ]);
            } catch (PDOException $pdoEx) {
                $stmt = $db->prepare("
                    INSERT INTO forwarding_log 
                        (id_pedido, id_provider, id_rule, request_payload, response_payload, 
                         http_status, status, error_message, external_order_id, attempts)
                    VALUES 
                        (:id_pedido, :id_provider, :id_rule, :request_payload, :response_payload,
                         :http_status, :status, :error_message, :external_order_id, :attempts)
                ");
                $stmt->execute([
                    ':id_pedido'         => $data['id_pedido'],
                    ':id_provider'       => $data['id_provider'],
                    ':id_rule'           => $data['id_rule'] ?? 0,
                    ':request_payload'   => $data['request_payload'] ?? null,
                    ':response_payload'  => $data['response_payload'] ?? null,
                    ':http_status'       => $data['http_status'] ?? null,
                    ':status'            => $data['status'] ?? 'pending',
                    ':error_message'     => $data['error_message'] ?? null,
                    ':external_order_id' => $data['external_order_id'] ?? null,
                    ':attempts'          => $data['attempts'] ?? 1,
                ]);
            }
            return (int) $db->lastInsertId();
        } catch (Exception $e) {
            error_log("ForwardingModel::registrarLog error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Actualizar un log existente.
     * @param int $id
     * @param array $data
     * @return bool
     */
    public static function actualizarLog($id, $data)
    {
        try {
            $db = (new Conexion())->conectar();
            $sets = [];
            $params = [':id' => $id];

            $fields = ['id_provider', 'id_rule', 'request_payload', 'response_payload', 'http_status', 'status', 'error_message', 'external_order_id', 'attempts', 'scheduled_dispatch_at'];
            foreach ($fields as $f) {
                if (array_key_exists($f, $data)) {
                    $sets[] = "$f = :$f";
                    $params[":$f"] = $data[$f];
                }
            }
            if (empty($sets)) return false;

            $sql = "UPDATE forwarding_log SET " . implode(', ', $sets) . " WHERE id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::actualizarLog error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Construye cláusula WHERE y parámetros para obtenerLogs y contarLogs.
     * Soporta múltiples números de orden separados por coma, espacio o salto de línea,
     * además de filtros por cliente y ubicación.
     */
    private static function buildLogsFilterClause(array $filtros): array
    {
        $where = [];
        $params = [];

        if (!empty($filtros['numero_orden'])) {
            $rawOrden = trim((string)$filtros['numero_orden']);
            $parts = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $rawOrden)), fn($v) => $v !== ''));
            if (count($parts) > 1) {
                $inKeys = [];
                foreach (array_slice($parts, 0, 500) as $idx => $ord) {
                    $k = ":ord_{$idx}";
                    $inKeys[] = $k;
                    $params[$k] = $ord;
                }
                $where[] = "pe.numero_orden IN (" . implode(',', $inKeys) . ")";
            } else {
                $where[] = "pe.numero_orden LIKE :numero_orden";
                $params[':numero_orden'] = '%' . $rawOrden . '%';
            }
        }
        if (!empty($filtros['id_provider'])) {
            $where[] = "fl.id_provider = :id_provider";
            $params[':id_provider'] = (int)$filtros['id_provider'];
        }
        if (!empty($filtros['id_cliente'])) {
            $where[] = "pe.id_cliente = :id_cliente";
            $params[':id_cliente'] = (int)$filtros['id_cliente'];
        }
        if (!empty($filtros['ubicacion'])) {
            $where[] = "(dep.nombre LIKE :ubic OR mun.nombre LIKE :ubic OR pe.departmentName LIKE :ubic OR pe.municipalitiesName LIKE :ubic OR pe.code_city LIKE :ubic OR pe.codigo_postal LIKE :ubic)";
            $params[':ubic'] = '%' . trim((string)$filtros['ubicacion']) . '%';
        }
        if (!empty($filtros['status'])) {
            $where[] = "fl.status = :status";
            $params[':status'] = $filtros['status'];
        }
        if (!empty($filtros['fecha_desde'])) {
            $where[] = "fl.created_at >= :fecha_desde";
            $params[':fecha_desde'] = $filtros['fecha_desde'] . ' 00:00:00';
        }
        if (!empty($filtros['fecha_hasta'])) {
            $where[] = "fl.created_at <= :fecha_hasta";
            $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        return [$whereClause, $params];
    }

    /**
     * Obtener logs con filtros y paginación.
     * @param array $filtros  Claves opcionales: numero_orden, id_provider, id_cliente, ubicacion, status, fecha_desde, fecha_hasta
     * @param int $limit
     * @param int $offset
     * @return array
     */
    public static function obtenerLogs($filtros = [], $limit = 50, $offset = 0)
    {
        try {
            $db = (new Conexion())->conectar();
            [$whereClause, $params] = self::buildLogsFilterClause($filtros);

            $sql = "
                SELECT fl.*, 
                       p.nombre AS provider_nombre,
                       p.slug AS provider_slug,
                       pe.numero_orden,
                       pe.destinatario,
                       pe.direccion,
                       pe.id_cliente,
                       pe.code_city,
                       pe.codigo_postal,
                       u_cli.nombre AS cliente_nombre,
                       COALESCE(NULLIF(dep.nombre, ''), pe.departmentName, '') AS departamento_nombre,
                       COALESCE(NULLIF(mun.nombre, ''), pe.municipalitiesName, '') AS municipio_nombre,
                       fr.schedule_config AS rule_schedule_config
                FROM forwarding_log fl
                LEFT JOIN forwarding_providers p ON p.id = fl.id_provider
                LEFT JOIN forwarding_rules fr ON fr.id = fl.id_rule
                LEFT JOIN pedidos pe ON pe.id = fl.id_pedido
                LEFT JOIN usuarios u_cli ON u_cli.id = pe.id_cliente
                LEFT JOIN departamentos dep ON dep.id = pe.id_departamento
                LEFT JOIN municipios mun ON mun.id = pe.id_municipio
                $whereClause
                ORDER BY fl.created_at DESC, fl.id DESC
                LIMIT $limit OFFSET $offset
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($rows)) {
                require_once __DIR__ . '/../services/ForwardingScheduleService.php';
                $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                foreach ($rows as &$r) {
                    if (!empty($r['scheduled_dispatch_at'])) {
                        $tz = ForwardingScheduleService::DEFAULT_TIMEZONE;
                        if (!empty($r['rule_schedule_config'])) {
                            $cfgS = ForwardingScheduleService::normalizeConfig($r['rule_schedule_config']);
                            $tz = $cfgS['timezone'];
                        }
                        $fmt = ForwardingScheduleService::formatearDesdeUtc((string)$r['scheduled_dispatch_at'], $tz, $nowUtc);
                        $r['scheduled_timezone']    = $fmt['timezone'];
                        $r['scheduled_local_label'] = $fmt['local_label'];
                        $r['scheduled_local_iso']   = $fmt['local_iso'];
                        $r['scheduled_is_due']      = $fmt['is_due'];
                    } else {
                        $r['scheduled_timezone']    = null;
                        $r['scheduled_local_label'] = null;
                        $r['scheduled_local_iso']   = null;
                        $r['scheduled_is_due']      = false;
                    }
                }
                unset($r);
            }

            return $rows;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerLogs error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Contar logs con filtros (para paginación).
     * @param array $filtros
     * @return int
     */
    public static function contarLogs($filtros = [])
    {
        try {
            $db = (new Conexion())->conectar();
            [$whereClause, $params] = self::buildLogsFilterClause($filtros);
            $sql = "
                SELECT COUNT(*)
                FROM forwarding_log fl
                LEFT JOIN pedidos pe ON pe.id = fl.id_pedido
                LEFT JOIN departamentos dep ON dep.id = pe.id_departamento
                LEFT JOIN municipios mun ON mun.id = pe.id_municipio
                $whereClause
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        } catch (Exception $e) {
            error_log("ForwardingModel::contarLogs error: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Obtener estadísticas para el dashboard.
     * @return array
     */
    public static function obtenerEstadisticas()
    {
        try {
            $db = (new Conexion())->conectar();

            // Proveedores activos
            $stmt = $db->query("SELECT COUNT(*) FROM forwarding_providers WHERE activo = 1");
            $proveedoresActivos = (int)$stmt->fetchColumn();

            // Reglas activas
            $stmt = $db->query("SELECT COUNT(*) FROM forwarding_rules WHERE activo = 1");
            $reglasActivas = (int)$stmt->fetchColumn();

            // Envíos de hoy
            $stmt = $db->query("SELECT COUNT(*) FROM forwarding_log WHERE DATE(created_at) = CURDATE()");
            $enviosHoy = (int)$stmt->fetchColumn();

            // Fallos de hoy
            $stmt = $db->query("SELECT COUNT(*) FROM forwarding_log WHERE DATE(created_at) = CURDATE() AND status = 'failed'");
            $fallosHoy = (int)$stmt->fetchColumn();

            // Éxitos de hoy
            $stmt = $db->query("SELECT COUNT(*) FROM forwarding_log WHERE DATE(created_at) = CURDATE() AND status = 'success'");
            $exitosHoy = (int)$stmt->fetchColumn();

            // Retenidos en cola (paused)
            $stmt = $db->query("SELECT COUNT(*) FROM forwarding_log WHERE status = 'paused'");
            $enCola = (int)$stmt->fetchColumn();

            // Programados para corte (scheduled) y vencidos
            $programados = 0;
            $programadosVencidos = 0;
            try {
                $stmt = $db->query("SELECT COUNT(*) FROM forwarding_log WHERE status = 'scheduled'");
                $programados = (int)$stmt->fetchColumn();
                $stmt = $db->query("SELECT COUNT(*) FROM forwarding_log WHERE status = 'scheduled' AND scheduled_dispatch_at IS NOT NULL AND scheduled_dispatch_at <= UTC_TIMESTAMP()");
                $programadosVencidos = (int)$stmt->fetchColumn();
            } catch (PDOException $ignored) {}

            return [
                'proveedores_activos'  => $proveedoresActivos,
                'reglas_activas'       => $reglasActivas,
                'envios_hoy'           => $enviosHoy,
                'fallos_hoy'           => $fallosHoy,
                'exitos_hoy'           => $exitosHoy,
                'en_cola'              => $enCola,
                'programados'          => $programados,
                'programados_vencidos' => $programadosVencidos,
            ];
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerEstadisticas error: " . $e->getMessage());
            return [
                'proveedores_activos'  => 0,
                'reglas_activas'       => 0,
                'envios_hoy'           => 0,
                'fallos_hoy'           => 0,
                'exitos_hoy'           => 0,
                'en_cola'              => 0,
                'programados'          => 0,
                'programados_vencidos' => 0,
            ];
        }
    }

    /**
     * Obtener los productos de un pedido con sus nombres.
     * @param int $idPedido
     * @return array
     */
    public static function obtenerProductosPedido($idPedido)
    {
        try {
            $db = (new Conexion())->conectar();
            try {
                $stmt = $db->prepare("
                    SELECT pp.id_producto, pp.cantidad, pp.cantidad_devuelta, pp.precio_unitario_usd,
                           pp.precio_unitario_usd AS precio_unitario,
                           pr.nombre AS producto_nombre, pr.sku
                    FROM pedidos_productos pp
                    INNER JOIN productos pr ON pr.id = pp.id_producto
                    WHERE pp.id_pedido = :id_pedido
                ");
                $stmt->execute([':id_pedido' => $idPedido]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $pdoEx) {
                $stmt = $db->prepare("
                    SELECT pp.id_producto, pp.cantidad, pp.cantidad_devuelta,
                           NULL AS precio_unitario_usd,
                           NULL AS precio_unitario,
                           pr.nombre AS producto_nombre, pr.sku
                    FROM pedidos_productos pp
                    INNER JOIN productos pr ON pr.id = pp.id_producto
                    WHERE pp.id_pedido = :id_pedido
                ");
                $stmt->execute([':id_pedido' => $idPedido]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerProductosPedido error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener datos completos de un pedido para forwarding.
     * @param int $idPedido
     * @return array|null
     */
    public static function obtenerPedidoParaForwarding($idPedido)
    {
        try {
            $db = (new Conexion())->conectar();

            // Intento 1: query completa con JOIN a municipios, barrios, departamentos, países, monedas y columnas extendidas
            try {
                $stmt = $db->prepare("
                    SELECT p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                           p.comentario, p.correo, p.peso, p.unidad_peso, p.bultos,
                           p.postalCode, p.codigo_postal, p.precio_total_local,
                           p.precio_total_usd, p.fecha_ingreso,
                           p.fecha_entrega, p.id_cliente, p.id_pais, p.id_moneda,
                           p.municipalitiesName, p.departmentName, p.Location, p.betweenStreets,
                           p.zona, p.code_city,
                           ST_Y(p.coordenadas) AS lat,
                           ST_X(p.coordenadas) AS lng,
                           p.id_municipio    AS _raw_id_municipio,
                           p.id_barrio       AS _raw_id_barrio,
                           p.id_departamento AS _raw_id_departamento,
                           IFNULL(dep.nombre, '')    AS departamento,
                           IFNULL(mun.nombre, '')    AS municipio_nombre,
                           IFNULL(bar.nombre, '')    AS barrio_nombre,
                           IFNULL(pa.nombre, '')     AS pais_nombre,
                           IFNULL(pa.codigo_iso, '') AS pais_codigo_iso,
                           IFNULL(mo.codigo, '')     AS moneda_codigo
                    FROM pedidos p
                    LEFT JOIN departamentos dep ON dep.id = p.id_departamento
                    LEFT JOIN municipios mun ON mun.id = p.id_municipio
                    LEFT JOIN barrios bar ON bar.id = p.id_barrio
                    LEFT JOIN paises pa ON pa.id = p.id_pais
                    LEFT JOIN monedas mo ON mo.id = p.id_moneda
                    WHERE p.id = :id
                ");
                $stmt->execute([':id' => $idPedido]);
                $pedido = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $pdoEx) {
                // Fallback: alguna columna o tabla puede no existir en el schema actual.
                error_log("ForwardingModel::obtenerPedidoParaForwarding: query completa falló ("
                    . $pdoEx->getMessage() . "). Usando fallback simplificado para id={$idPedido}.");
                $stmt = $db->prepare("
                    SELECT p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                           p.comentario, p.codigo_postal, p.precio_total_local,
                           p.fecha_entrega, p.id_cliente, p.id_pais, p.id_moneda,
                           p.zona, p.code_city,
                           NULL AS correo,
                           NULL AS peso,
                           NULL AS unidad_peso,
                           1    AS bultos,
                           NULL AS postalCode,
                           NULL AS municipalitiesName,
                           NULL AS departmentName,
                           NULL AS Location,
                           NULL AS betweenStreets,
                           NULL AS _raw_id_municipio,
                           NULL AS _raw_id_barrio,
                           NULL AS _raw_id_departamento,
                           ''   AS departamento,
                           ''   AS municipio_nombre,
                           ''   AS barrio_nombre,
                           IFNULL(pa.nombre, '')     AS pais_nombre,
                           IFNULL(pa.codigo_iso, '') AS pais_codigo_iso,
                           IFNULL(mo.codigo, '')     AS moneda_codigo
                    FROM pedidos p
                    LEFT JOIN paises pa ON pa.id = p.id_pais
                    LEFT JOIN monedas mo ON mo.id = p.id_moneda
                    WHERE p.id = :id
                ");
                $stmt->execute([':id' => $idPedido]);
                $pedido = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$pedido) return null;

            $pedido['productos'] = self::obtenerProductosPedido($idPedido);
            require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
            $pedido['recoleccion'] = PedidoRecoleccionService::obtenerPorPedidoId($idPedido, $db);
            return $pedido;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerPedidoParaForwarding error fatal para id={$idPedido}: " . $e->getMessage());
            return null;
        }
    }

    // =========================================================================
    // API FIELDS (forwarding_api_fields)
    // =========================================================================

    /**
     * Obtener todos los campos definidos para un proveedor.
     * @param int $idProvider
     * @return array
     */
    public static function obtenerApiFields($idProvider)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT f.*, m.internal_key, m.transform_rule, m.id AS mapping_id
                FROM forwarding_api_fields f
                LEFT JOIN forwarding_api_mappings m ON m.id_api_field = f.id
                WHERE f.id_provider = :id_provider
                ORDER BY f.sort_order ASC, f.id ASC
            ");
            $stmt->execute([':id_provider' => (int)$idProvider]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerApiFields error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Crear un campo de API.
     * @param array $data
     * @return int|false
     */
    public static function crearApiField($data)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                INSERT INTO forwarding_api_fields
                    (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
                VALUES
                    (:id_provider, :field_path, :label, :field_type, :is_required, :default_value, :sort_order)
            ");
            $stmt->execute([
                ':id_provider'   => (int)$data['id_provider'],
                ':field_path'    => trim($data['field_path']),
                ':label'         => trim($data['label']),
                ':field_type'    => $data['field_type'] ?? 'string',
                ':is_required'   => (int)($data['is_required'] ?? 0),
                ':default_value' => $data['default_value'] ?? null,
                ':sort_order'    => (int)($data['sort_order'] ?? 0),
            ]);
            return (int)$db->lastInsertId();
        } catch (Exception $e) {
            error_log("ForwardingModel::crearApiField error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Eliminar un campo de API (en cascada también borra su mapeo).
     * @param int $id
     * @return bool
     */
    public static function eliminarApiField($id)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("DELETE FROM forwarding_api_fields WHERE id = :id");
            $stmt->execute([':id' => (int)$id]);
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::eliminarApiField error: " . $e->getMessage());
            return false;
        }
    }

    // =========================================================================
    // API MAPPINGS (forwarding_api_mappings)
    // =========================================================================

    /**
     * Guardar (crear o actualizar) el mapeo de un campo de API.
     * @param int $idApiField
     * @param string $internalKey
     * @param string|null $transformRule
     * @return bool
     */
    public static function guardarApiMapping($idApiField, $internalKey, $transformRule = null)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmtCheck = $db->prepare("SELECT id FROM forwarding_api_mappings WHERE id_api_field = :id_api_field LIMIT 1");
            $stmtCheck->execute([':id_api_field' => (int)$idApiField]);
            $existingId = $stmtCheck->fetchColumn();

            if ($existingId) {
                $stmt = $db->prepare("
                    UPDATE forwarding_api_mappings
                    SET internal_key   = :internal_key,
                        transform_rule = :transform_rule,
                        updated_at     = CURRENT_TIMESTAMP
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':internal_key'   => trim($internalKey),
                    ':transform_rule' => $transformRule,
                    ':id'             => (int)$existingId,
                ]);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
                    VALUES (:id_api_field, :internal_key, :transform_rule)
                ");
                $stmt->execute([
                    ':id_api_field'   => (int)$idApiField,
                    ':internal_key'   => trim($internalKey),
                    ':transform_rule' => $transformRule,
                ]);
            }
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::guardarApiMapping error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Obtener todos los mapeos activos de un proveedor (para el PayloadBuilder).
     * @param int $idProvider
     * @return array
     */
    public static function obtenerMapeosDeProveedor($idProvider)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT f.field_path, f.field_type, f.is_required, f.default_value,
                       m.internal_key, m.transform_rule
                FROM forwarding_api_fields f
                INNER JOIN forwarding_api_mappings m ON m.id_api_field = f.id
                WHERE f.id_provider = :id_provider
                ORDER BY f.sort_order ASC, f.id ASC
            ");
            $stmt->execute([':id_provider' => (int)$idProvider]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerMapeosDeProveedor error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtener el último log de forwarding exitoso para un pedido y un proveedor específico.
     * @param int $idPedido
     * @param string $slugProvider
     * @return array|null
     */
    public static function obtenerLogForwardingExitoso($idPedido, $slugProvider)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT fl.*, p.slug, p.nombre AS provider_nombre
                FROM forwarding_log fl
                INNER JOIN forwarding_providers p ON p.id = fl.id_provider
                WHERE fl.id_pedido = :id_pedido 
                  AND fl.status = 'success' 
                  AND p.slug = :slug
                ORDER BY fl.created_at DESC
                LIMIT 1
            ");
            $stmt->execute([
                ':id_pedido' => $idPedido,
                ':slug'      => $slugProvider
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerLogForwardingExitoso error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Actualizar metadatos de un campo de API (obligatoriedad, tipo, valor por defecto, etiqueta).
     * @param int $id
     * @param array $data
     * @return bool
     */
    public static function actualizarApiField($id, $data)
    {
        try {
            $db = (new Conexion())->conectar();
            $sets = [];
            $params = [':id' => (int)$id];
            $allowed = ['field_path', 'label', 'field_type', 'is_required', 'default_value', 'sort_order'];
            foreach ($allowed as $col) {
                if (array_key_exists($col, $data)) {
                    $sets[] = "$col = :$col";
                    $params[":$col"] = $data[$col];
                }
            }
            if (empty($sets)) {
                return false;
            }
            $sql = "UPDATE forwarding_api_fields SET " . implode(', ', $sets) . " WHERE id = :id";
            $stmt = $db->prepare($sql);
            return $stmt->execute($params);
        } catch (Exception $e) {
            error_log("ForwardingModel::actualizarApiField error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para ShipEdge OMS v41.
     * @return array
     */
    public static function getPlantillaInicialShipEdge()
    {
        return [
            [
                'field_path'     => 'order_number',
                'label'          => 'Número único de orden (order_number)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 10,
                'internal_key'   => 'numero_orden',
                'transform_rule' => 'preserve_string',
            ],
            [
                'field_path'     => 'shipping_method',
                'label'          => 'Método de envío configurado (shipping_method)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 20,
                'internal_key'   => '_config_shipping_method',
                'transform_rule' => 'Desde configuración de cuenta o regla',
            ],
            [
                'field_path'     => 'customer.firstname',
                'label'          => 'Nombre completo del destinatario (customer.firstname)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 30,
                'internal_key'   => 'destinatario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'customer.address1',
                'label'          => 'Dirección principal (customer.address1)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 40,
                'internal_key'   => 'direccion',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'customer.address2',
                'label'          => 'Dirección secundaria / Entre calles (customer.address2)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 50,
                'internal_key'   => 'betweenStreets',
                'transform_rule' => 'Opcional si existe',
            ],
            [
                'field_path'     => 'customer.city',
                'label'          => 'Municipio / Ciudad (customer.city)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 60,
                'internal_key'   => 'municipio_nombre|municipalitiesName',
                'transform_rule' => 'Prioridad: municipio_nombre -> municipalitiesName',
            ],
            [
                'field_path'     => 'customer.state',
                'label'          => 'Departamento / Provincia / Estado (customer.state)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 70,
                'internal_key'   => 'departamento|departmentName',
                'transform_rule' => 'Prioridad: departamento -> departmentName',
            ],
            [
                'field_path'     => 'customer.zip',
                'label'          => 'Código Postal como texto (customer.zip)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 80,
                'internal_key'   => 'codigo_postal|postalCode',
                'transform_rule' => 'preserve_leading_zeros',
            ],
            [
                'field_path'     => 'customer.country',
                'label'          => 'País de destino (customer.country)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 90,
                'internal_key'   => 'pais_codigo_iso|pais_nombre|_config_default_country',
                'transform_rule' => 'Prioridad: ISO país -> Nombre país -> País config',
            ],
            [
                'field_path'     => 'customer.email',
                'label'          => 'Correo electrónico (customer.email)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 100,
                'internal_key'   => 'correo',
                'transform_rule' => 'Opcional si existe',
            ],
            [
                'field_path'     => 'customer.phone',
                'label'          => 'Teléfono del destinatario (customer.phone)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 110,
                'internal_key'   => 'telefono',
                'transform_rule' => 'Opcional si existe',
            ],
            [
                'field_path'     => 'items[].sku',
                'label'          => 'SKU del Producto (items[].sku)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 120,
                'internal_key'   => 'productos.sku',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'items[].quantity',
                'label'          => 'Cantidad del Producto (items[].quantity)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 130,
                'internal_key'   => 'productos.cantidad',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'items[].sold_price',
                'label'          => 'Precio unitario validado (items[].sold_price)',
                'field_type'     => 'float',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 140,
                'internal_key'   => 'productos.precio_unitario',
                'transform_rule' => 'validate_currency',
            ],
        ];
    }

    /**
     * Sembrar la plantilla inicial de campos y mapeos de ShipEdge v41 para un proveedor.
     * @param int $idProvider
     * @param bool $sobrescribir Si es true, actualiza también mapeos existentes.
     * @return bool
     */
    public static function sembrarPlantillaShipEdge($idProvider, $sobrescribir = false)
    {
        return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialShipEdge(), $sobrescribir);
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para MailAmericas El Salvador (API v1 /admission).
     * @return array
     */
    public static function getPlantillaInicialMailAmericasSV()
    {
        return [
            ['field_path' => 'order_id',             'label' => 'ID único de orden (order_id)',                 'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 10,  'internal_key' => 'numero_orden',                 'transform_rule' => 'Único por cada envío'],
            ['field_path' => 'sale_date',            'label' => 'Fecha de venta ISO-8601 (sale_date)',          'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 20,  'internal_key' => '_sale_date_iso_sv',            'transform_rule' => 'ISO-8601 (-06:00)'],
            ['field_path' => 'service',              'label' => 'Código de servicio (service)',                 'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SALNDW00', 'sort_order' => 30,  'internal_key' => '_config_service',              'transform_rule' => 'SALNDW00 por defecto'],
            ['field_path' => 'label_format',         'label' => 'Formato de etiqueta (label_format)',           'field_type' => 'string', 'is_required' => 1, 'default_value' => 'pdf',      'sort_order' => 40,  'internal_key' => '_config_label_format',         'transform_rule' => 'pdf'],
            ['field_path' => 'returns_allowed',      'label' => 'Devoluciones permitidas (returns_allowed)',    'field_type' => 'string', 'is_required' => 1, 'default_value' => 'N',        'sort_order' => 50,  'internal_key' => '_config_returns_allowed',      'transform_rule' => 'Y / N'],
            ['field_path' => 'delivery_duties_paid', 'label' => 'Impuestos pagados DDP (delivery_duties_paid)', 'field_type' => 'string', 'is_required' => 1, 'default_value' => 'Y',        'sort_order' => 60,  'internal_key' => '_config_delivery_duties_paid', 'transform_rule' => 'Y / N'],
            // Shipper
            ['field_path' => 'shipper.name',         'label' => 'Remitente → Nombre (shipper.name)',            'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 70,  'internal_key' => '_shipper_name',                'transform_rule' => 'Recolección o config'],
            ['field_path' => 'shipper.phone',        'label' => 'Remitente → Teléfono (shipper.phone)',         'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 80,  'internal_key' => '_shipper_phone',               'transform_rule' => 'Recolección o config'],
            ['field_path' => 'shipper.address1',     'label' => 'Remitente → Dirección (shipper.address1)',     'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 90,  'internal_key' => '_shipper_address1',            'transform_rule' => 'Recolección o config'],
            ['field_path' => 'shipper.city',         'label' => 'Remitente → Ciudad (shipper.city)',            'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SAN SALVADOR', 'sort_order' => 100, 'internal_key' => '_shipper_city',             'transform_rule' => 'Recolección o config'],
            ['field_path' => 'shipper.state',        'label' => 'Remitente → Depto ISO-2 (shipper.state)',      'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SS',       'sort_order' => 110, 'internal_key' => '_shipper_state',               'transform_rule' => 'ISO-2 SV (ej: SS)'],
            ['field_path' => 'shipper.postal_code',  'label' => 'Remitente → Código Postal (shipper.postal_code)', 'field_type' => 'string', 'is_required' => 1, 'default_value' => '1101',  'sort_order' => 120, 'internal_key' => '_shipper_postal_code',         'transform_rule' => null],
            ['field_path' => 'shipper.country',      'label' => 'Remitente → País ISO-2 (shipper.country)',     'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SV',       'sort_order' => 130, 'internal_key' => '_shipper_country',             'transform_rule' => 'SV'],
            // Buyer
            ['field_path' => 'buyer.name',           'label' => 'Destinatario → Nombre (buyer.name)',           'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 140, 'internal_key' => 'destinatario',                 'transform_rule' => null],
            ['field_path' => 'buyer.buyer_id',       'label' => 'Destinatario → ID / DUI / NIT (buyer.buyer_id)', 'field_type' => 'string', 'is_required' => 1, 'default_value' => null,     'sort_order' => 150, 'internal_key' => 'nit',                          'transform_rule' => 'Fallback: config o teléfono'],
            ['field_path' => 'buyer.address1',       'label' => 'Destinatario → Dirección (buyer.address1)',    'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 160, 'internal_key' => 'direccion',                    'transform_rule' => null],
            ['field_path' => 'buyer.city',           'label' => 'Destinatario → Ciudad (buyer.city)',           'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SAN SALVADOR', 'sort_order' => 170, 'internal_key' => 'municipio_nombre|municipalitiesName', 'transform_rule' => 'Prioridad: municipio_nombre -> municipalitiesName'],
            ['field_path' => 'buyer.state',          'label' => 'Destinatario → Depto ISO-2 (buyer.state)',     'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SS',       'sort_order' => 180, 'internal_key' => '_buyer_state_sv',              'transform_rule' => 'Mapeo automático 14 deptos SV (SS, LI, etc.)'],
            ['field_path' => 'buyer.postal_code',    'label' => 'Destinatario → Código Postal (buyer.postal_code)', 'field_type' => 'string', 'is_required' => 1, 'default_value' => '1101', 'sort_order' => 190, 'internal_key' => 'codigo_postal|postalCode',    'transform_rule' => 'preserve_leading_zeros'],
            ['field_path' => 'buyer.country',        'label' => 'Destinatario → País ISO-2 (buyer.country)',    'field_type' => 'string', 'is_required' => 1, 'default_value' => 'SV',       'sort_order' => 200, 'internal_key' => 'pais_codigo_iso|pais_nombre|_config_default_country', 'transform_rule' => 'SV'],
            ['field_path' => 'buyer.email',          'label' => 'Destinatario → Correo (buyer.email)',          'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 210, 'internal_key' => 'correo',                       'transform_rule' => 'Fallback email config'],
            ['field_path' => 'buyer.phone',          'label' => 'Destinatario → Teléfono (buyer.phone)',        'field_type' => 'string', 'is_required' => 1, 'default_value' => null,       'sort_order' => 220, 'internal_key' => 'telefono',                     'transform_rule' => null],
            // Package
            ['field_path' => 'package.measurement_unit', 'label' => 'Paquete → Unidad Dimensión',               'field_type' => 'string', 'is_required' => 1, 'default_value' => 'cm',       'sort_order' => 230, 'internal_key' => '_config_measurement_unit',     'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.height',       'label' => 'Paquete → Alto (package.height)',              'field_type' => 'float',  'is_required' => 1, 'default_value' => '10',       'sort_order' => 240, 'internal_key' => '_config_default_height',       'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.width',        'label' => 'Paquete → Ancho (package.width)',              'field_type' => 'float',  'is_required' => 1, 'default_value' => '10',       'sort_order' => 250, 'internal_key' => '_config_default_width',        'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.length',       'label' => 'Paquete → Largo (package.length)',             'field_type' => 'float',  'is_required' => 1, 'default_value' => '10',       'sort_order' => 260, 'internal_key' => '_config_default_length',       'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.weight',       'label' => 'Paquete → Peso bruto kg (package.weight)',     'field_type' => 'float',  'is_required' => 1, 'default_value' => '0.5',      'sort_order' => 270, 'internal_key' => 'peso',                         'transform_rule' => 'Conversión automática a kg'],
            ['field_path' => 'package.net_weight',   'label' => 'Paquete → Peso neto kg (package.net_weight)',  'field_type' => 'float',  'is_required' => 1, 'default_value' => '0.5',      'sort_order' => 280, 'internal_key' => 'peso',                         'transform_rule' => 'Igual a peso neto en kg'],
            ['field_path' => 'package.weight_unit',  'label' => 'Paquete → Unidad Peso (package.weight_unit)',  'field_type' => 'string', 'is_required' => 1, 'default_value' => 'kg',       'sort_order' => 290, 'internal_key' => '_config_weight_unit',          'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.declared_value', 'label' => 'Paquete → Valor declarado (declared_value)', 'field_type' => 'float',  'is_required' => 1, 'default_value' => '10',       'sort_order' => 300, 'internal_key' => 'precio_total_local',           'transform_rule' => 'USD'],
            ['field_path' => 'package.freight',      'label' => 'Paquete → Flete (package.freight)',            'field_type' => 'float',  'is_required' => 1, 'default_value' => '0',        'sort_order' => 310, 'internal_key' => '_config_default_freight',      'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.insurance',    'label' => 'Paquete → Seguro (package.insurance)',         'field_type' => 'float',  'is_required' => 1, 'default_value' => '0',        'sort_order' => 320, 'internal_key' => '_config_default_insurance',    'transform_rule' => 'Configurable en proveedor'],
            ['field_path' => 'package.CIF',          'label' => 'Paquete → Valor CIF (package.CIF)',            'field_type' => 'float',  'is_required' => 1, 'default_value' => '10',       'sort_order' => 330, 'internal_key' => 'precio_total_local',           'transform_rule' => 'declared_value + freight + insurance'],
            // Items
            ['field_path' => 'items[].sku',            'label' => 'Ítems → SKU (items[].sku)',                      'field_type' => 'string', 'is_required' => 0, 'default_value' => null,       'sort_order' => 335, 'internal_key' => 'productos[].sku',                 'transform_rule' => 'Opcional si existe'],
            ['field_path' => 'items[].description',    'label' => 'Ítems → Descripción (items[].description)',      'field_type' => 'string', 'is_required' => 1, 'default_value' => 'Producto', 'sort_order' => 340, 'internal_key' => 'productos[].producto_nombre',     'transform_rule' => null],
            ['field_path' => 'items[].quantity',       'label' => 'Ítems → Cantidad (items[].quantity)',            'field_type' => 'int',    'is_required' => 1, 'default_value' => '1',        'sort_order' => 350, 'internal_key' => 'productos[].cantidad_neta',       'transform_rule' => 'to_int'],
            ['field_path' => 'items[].declared_value', 'label' => 'Ítems → Valor declarado (items[].declared_value)', 'field_type' => 'float', 'is_required' => 1, 'default_value' => '1',       'sort_order' => 360, 'internal_key' => 'productos[].precio_unitario_usd', 'transform_rule' => 'to_float'],
            ['field_path' => 'items[].net_weight',     'label' => 'Ítems → Peso neto kg (items[].net_weight)',      'field_type' => 'float',  'is_required' => 1, 'default_value' => '0.1',      'sort_order' => 370, 'internal_key' => '_config_default_weight',          'transform_rule' => 'Distribuido proporcionalmente'],
            ['field_path' => 'items[].hs_code',        'label' => 'Ítems → Código arancelario (items[].hs_code)',   'field_type' => 'string', 'is_required' => 1, 'default_value' => '999999',   'sort_order' => 380, 'internal_key' => '_config_default_hs_code',         'transform_rule' => 'HS Code configurable'],
        ];
    }

    /**
     * Sembrar la plantilla inicial de campos y mapeos de MailAmericas El Salvador.
     * @param int $idProvider
     * @param bool $sobrescribir
     * @return bool
     */
    public static function sembrarPlantillaMailAmericasSV($idProvider, $sobrescribir = false)
    {
        return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialMailAmericasSV(), $sobrescribir);
    }

    /**
     * Sembrar los 44 códigos oficiales de eventos y subeventos de MailAmericas
     * (Sección 3 de la Guía Oficial MailAmericas API Integration Guide) en forwarding_status_mapping.
     * @param string $providerSlug
     * @return bool
     */
    public static function sembrarEstadosMailAmericasSV($providerSlug = 'mailamericas_sv')
    {
        try {
            $db = (new Conexion())->conectar();
            $slug = strtolower(trim($providerSlug)) ?: 'mailamericas_sv';
            $stmtDev = $db->query("SELECT id FROM estados_pedidos WHERE nombre_estado = 'Devolución' LIMIT 1");
            $idDevolucion = (int)($stmtDev ? $stmtDev->fetchColumn() : 0) ?: 7;

            // Catálogo oficial completo de 44 códigos únicos de MailAmericas
            $estados = [
                // Orden creada
                ['OC-1', null, 'Orden creada — Etiqueta impresa',                                  1,  1, 1],
                // Almacén de origen
                ['WH-1', null, 'Almacén de origen — Recibido',                                     12, 1, 1],
                ['WH-2', null, 'Almacén de origen — Despachado',                                   2,  1, 1],
                ['WH-3', null, 'Almacén de origen — Procesado',                                    1,  1, 1],
                ['WH-4', null, 'Almacén de origen — En Espera',                                    4,  1, 1],
                // Tránsito a país destino
                ['TD-1', null, 'Tránsito a país destino — Camino al aeropuerto',                   2,  1, 1],
                ['TD-2', null, 'Tránsito a país destino — Aduana en origen',                       2,  1, 1],
                ['TD-3', null, 'Tránsito a país destino — Trasbordo / Escala',                     2,  1, 1],
                ['TD-4', null, 'Tránsito a país destino — Vuelo',                                  2,  1, 1],
                ['TD-5', null, 'Tránsito a país destino — Camino al freight forwarder',            2,  1, 1],
                ['TD-6', null, 'Tránsito a país destino — En tránsito marítimo',                   2,  1, 1],
                // Arribado a país destino
                ['AR-1', null, 'Arribado a país destino — Entregado por Aerolínea',                2,  1, 1],
                ['AR-2', null, 'Arribado a país destino — Recepción y presentación aduanal',       2,  1, 1],
                ['AR-3', null, 'Arribado a país destino — Entregado por freight forwarder',        2,  1, 1],
                // Aduana de destino
                ['AD-1', null, 'Aduana de destino — Recibido',                                     2,  1, 1],
                ['AD-2', null, 'Aduana de destino — Demorado por revisión aduanal',                4,  1, 1],
                ['AD-3', null, 'Aduana de destino — Liberado',                                     2,  1, 1],
                ['AD-4', null, 'Aduana de destino — Pago de impuestos acreditado',                 2,  1, 1],
                ['AD-5', null, 'Aduana de destino — Se requiere prepago de impuestos aduaneros',   4,  1, 1],
                ['AD-6', null, 'Aduana de destino — Demorado en aduana por falta de documentación',4,  1, 1],
                // Recepción Correo de destino
                ['RC-1', null, 'Recepción Correo de destino — Recibido',                           2,  1, 1],
                ['RC-2', null, 'Recepción Correo de destino — Centro de clasificación',            2,  1, 1],
                ['RC-3', null, 'Recepción Correo de destino — Tránsito a sucursal de destino',     2,  1, 1],
                ['RC-4', null, 'Recepción Correo de destino — Rectificación de ruta',              2,  1, 1],
                // Sucursal de entrega (Last Mile)
                ['LM-1', null, 'Sucursal de entrega — Recibido',                                   2,  1, 1],
                ['LM-2', null, 'Sucursal de entrega — En manos del cartero',                       2,  1, 1],
                ['LM-3', null, 'Sucursal de entrega — Visita a domicilio (intento de entrega)',    4,  1, 1],
                ['LM-4', null, 'Sucursal de entrega — Disponible para retiro en sucursal',         2,  1, 1],
                ['LM-5', null, 'Sucursal de entrega — Retornado por entrega fallida',    $idDevolucion, 1, 1],
                ['LM-6', null, 'Sucursal de entrega — Zona de entrega intransitable',              4,  1, 1],
                ['LM-7', null, 'Sucursal de entrega — Destinatario ausente',                       4,  1, 1],
                ['LM-8', null, 'Sucursal de entrega — Llegó a domicilio y se rechazó el paquete',  7,  1, 1],
                ['LM-9', null, 'Sucursal de entrega — Domicilio de entrega incorrecto',            4,  1, 1],
                ['LM10', null, 'Sucursal de entrega — Persona no autorizada para recepción',       4,  1, 1],
                // Proceso finalizado
                ['PF-1', null, 'Proceso finalizado — Entregado',                                   3,  1, 1],
                ['PF-2', null, 'Proceso finalizado — Entregado en dirección de retorno', $idDevolucion, 1, 1],
                ['PF-3', null, 'Proceso finalizado — Siniestrado',                                 4,  1, 1],
                ['PF-4', null, 'Proceso finalizado — Intervenido por aduanas',                     4,  1, 1],
                ['PF-5', null, 'Proceso finalizado — Orden cancelada',                             6,  1, 1],
                ['PF6',  null, 'Proceso finalizado — Retenido en origen',                          4,  1, 1],
                ['PF7',  null, 'Proceso finalizado — Pago de impuestos no realizado',              4,  1, 1],
                // Proceso demorado y Aviso
                ['PD-1', null, 'Proceso demorado — Retenido hasta pago de impuestos',              4,  1, 1],
                ['AV-1', null, 'Aviso — Información adicional',                                    2,  1, 1],
                ['AV-2', null, 'Aviso — En investigación',                                         4,  1, 1],
            ];

            // Limpiar códigos provisionales antiguos si existieran
            $legacyCodes = ['CREATED','ADMITTED','PICKED_UP','IN_TRANSIT','OUT_FOR_DELIVERY','DELIVERED','DELIVERY_ATTEMPT','INCIDENT','CANCELLED','RETURNED'];
            $ph = implode(',', array_fill(0, count($legacyCodes), '?'));
            $stmtClean = $db->prepare("DELETE FROM forwarding_status_mapping WHERE provider_slug = ? AND codigo_externo IN ($ph)");
            $stmtClean->execute(array_merge([$slug], $legacyCodes));

            $stmtCheck = $db->prepare("
                SELECT id FROM forwarding_status_mapping
                WHERE provider_slug = :slug AND codigo_externo = :codigo_externo
                LIMIT 1
            ");
            $stmtInsert = $db->prepare("
                INSERT INTO forwarding_status_mapping
                    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
                VALUES
                    (:slug, :codigo_externo, :razon_codigo, :descripcion_externa, :id_estado_interno, :es_confirmado, :activo)
            ");
            $stmtUpdate = $db->prepare("
                UPDATE forwarding_status_mapping
                SET descripcion_externa = :descripcion_externa, es_confirmado = :es_confirmado
                WHERE id = :id
            ");

            foreach ($estados as $est) {
                $stmtCheck->execute([':slug' => $slug, ':codigo_externo' => $est[0]]);
                $existId = $stmtCheck->fetchColumn();
                if ($existId) {
                    $stmtUpdate->execute([
                        ':descripcion_externa' => $est[2],
                        ':es_confirmado'       => $est[4],
                        ':id'                  => (int)$existId,
                    ]);
                } else {
                    $stmtInsert->execute([
                        ':slug'                => $slug,
                        ':codigo_externo'      => $est[0],
                        ':razon_codigo'        => $est[1],
                        ':descripcion_externa' => $est[2],
                        ':id_estado_interno'   => $est[3],
                        ':es_confirmado'       => $est[4],
                        ':activo'              => $est[5],
                    ]);
                }
            }
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::sembrarEstadosMailAmericasSV error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para DovExpress Costa Rica (POST /api/orders/create).
     * Modalidad por defecto: Legacy (menos restrictiva).
     * @return array
     */
    public static function getPlantillaInicialDovExpress()
    {
        return [
            ['field_path' => 'reference_id',                      'label' => 'Referencia única del pedido (reference_id)',              'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 10,  'internal_key' => 'numero_orden',                                   'transform_rule' => 'preserve_string'],
            ['field_path' => 'contactDetails.contactName',        'label' => 'Destinatario → Nombre (contactName)',                   'field_type' => 'string', 'is_required' => 1, 'default_value' => null, 'sort_order' => 20,  'internal_key' => 'destinatario',                                   'transform_rule' => null],
            ['field_path' => 'contactDetails.contactPhone',       'label' => 'Destinatario → Teléfono (contactPhone)',                'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 30,  'internal_key' => 'telefono',                                       'transform_rule' => 'Opcional si existe'],
            ['field_path' => 'addressDetails.address',            'label' => 'Dirección de entrega (addressDetails.address)',         'field_type' => 'string', 'is_required' => 1, 'default_value' => null, 'sort_order' => 40,  'internal_key' => 'direccion',                                      'transform_rule' => 'limit:2000'],
            ['field_path' => 'addressDetails.postalCode',         'label' => 'Código Postal Costa Rica (addressDetails.postalCode)',  'field_type' => 'string', 'is_required' => 1, 'default_value' => null, 'sort_order' => 50,  'internal_key' => 'codigo_postal|postalCode',                       'transform_rule' => 'preserve_leading_zeros'],
            ['field_path' => 'addressDetails.state',              'label' => 'Provincia CR (addressDetails.state)',                   'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 60,  'internal_key' => 'departamento|departmentName',                    'transform_rule' => 'Prioridad: departamento -> departmentName'],
            ['field_path' => 'addressDetails.region',             'label' => 'Cantón CR (addressDetails.region)',                     'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 70,  'internal_key' => 'municipio_nombre|municipalitiesName',            'transform_rule' => 'Prioridad: municipio_nombre -> municipalitiesName'],
            ['field_path' => 'addressDetails.city',               'label' => 'Distrito / Barrio (addressDetails.city)',               'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 80,  'internal_key' => 'barrio_nombre|Location',                         'transform_rule' => 'Opcional si existe'],
            ['field_path' => 'addressDetails.country',            'label' => 'País destino ISO-2 (addressDetails.country)',           'field_type' => 'string', 'is_required' => 0, 'default_value' => 'CR', 'sort_order' => 90,  'internal_key' => 'pais_codigo_iso|pais_nombre|_config_default_country', 'transform_rule' => 'Prioridad: ISO país -> Nombre país -> País config'],
            ['field_path' => 'addressDetails.lat',                'label' => 'Latitud GPS (addressDetails.lat)',                      'field_type' => 'float',  'is_required' => 0, 'default_value' => null, 'sort_order' => 100, 'internal_key' => 'lat',                                            'transform_rule' => 'Opcional si existe'],
            ['field_path' => 'addressDetails.lng',                'label' => 'Longitud GPS (addressDetails.lng)',                     'field_type' => 'float',  'is_required' => 0, 'default_value' => null, 'sort_order' => 110, 'internal_key' => 'lng',                                            'transform_rule' => 'Opcional si existe'],
            ['field_path' => 'addressDetails.notes',              'label' => 'Notas de entrega (addressDetails.notes)',               'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 120, 'internal_key' => 'comentario',                                     'transform_rule' => 'Opcional si existe'],
            ['field_path' => 'packageDetails.products[].product', 'label' => 'Productos → Nombre/SKU (products[].product)',           'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 130, 'internal_key' => 'productos[].producto_nombre',                    'transform_rule' => null],
            ['field_path' => 'packageDetails.products[].name',    'label' => 'Productos → Nombre alt. (products[].name)',             'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 140, 'internal_key' => 'productos[].producto_nombre',                    'transform_rule' => null],
            ['field_path' => 'packageDetails.products[].quantity','label' => 'Productos → Cantidad neta (products[].quantity)',       'field_type' => 'int',    'is_required' => 0, 'default_value' => null, 'sort_order' => 150, 'internal_key' => 'productos[].cantidad_neta',                      'transform_rule' => 'to_int'],
            ['field_path' => 'cod',                               'label' => 'Monto contra entrega COD (cod)',                        'field_type' => 'float',  'is_required' => 0, 'default_value' => null, 'sort_order' => 160, 'internal_key' => 'precio_total_local',                             'transform_rule' => 'to_float'],
            ['field_path' => 'notes',                             'label' => 'Notas de orden (notes)',                                'field_type' => 'string', 'is_required' => 0, 'default_value' => null, 'sort_order' => 170, 'internal_key' => '_referencia_extendida',                          'transform_rule' => 'Location + betweenStreets + zona'],
        ];
    }

    /**
     * Sembrar la plantilla inicial de campos y mapeos de DovExpress Costa Rica.
     * @param int $idProvider
     * @param bool $sobrescribir
     * @return bool
     */
    public static function sembrarPlantillaDovExpress($idProvider, $sobrescribir = false)
    {
        return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialDovExpress(), $sobrescribir);
    }

    /**
     * Sembrar el catálogo oficial de 45 estados DOV de DovExpress (5001..5047, excl. 5034 y 5039)
     * en `forwarding_status_mapping`.
     * @param string $providerSlug
     * @return bool
     */
    public static function sembrarEstadosDovExpress($providerSlug = 'dovexpress')
    {
        try {
            $db   = (new Conexion())->conectar();
            $slug = strtolower(trim($providerSlug)) ?: 'dovexpress';

            // Catálogo oficial de 45 códigos DOV activos (mapeados siempre por code numérico)
            $estados = [
                ['5001', null, '2nd Attempt Consignee Not Available — 2do Intento Destinatario No Disponible', 6,  1, 1],
                ['5002', null, '2nd attempt Incorrect Adress — 2do Intento Dirección Incorrecta',              8,  1, 1],
                ['5003', null, '2nd Attempt Refused by Consignee — 2do Intento Rehusado por Destinatario',     9,  1, 1],
                ['5004', null, '2nd Attempt Unknown Consignee — 2do Intento Destinatario Desconocido',         8,  1, 1],
                ['5005', null, 'Absent — Ausente',                                                             6,  1, 1],
                ['5006', null, 'Accepted — Aceptado',                                                          2,  1, 1],
                ['5007', null, 'Already Received the Package — Ya Recibió el Paquete',                         16, 1, 1],
                ['5008', null, 'Assigned to Distributor — Asignado a Distribuidor',                            13, 1, 1],
                ['5009', null, 'Assigned to Driver — Asignado a Conductor',                                    2,  1, 1],
                ['5010', null, 'Bought Other Product — Compró Otro Producto',                                  9,  1, 1],
                ['5011', null, 'Call Center Time — Tiempo Call Center',                                        16, 1, 1],
                ['5012', null, 'Cannot Locate — No se Localiza',                                               8,  1, 1],
                ['5013', null, 'Cargo Received — Carga Recibida',                                              12, 1, 1],
                ['5014', null, 'Created — Creado',                                                             11, 1, 1],
                ['5015', null, 'Delivered — Entregado (Final + Foto POD)',                                     3,  1, 1],
                ['5016', null, 'Did Not Request Anything — No Ha Solicitado Nada',                             9,  1, 1],
                ['5017', null, 'Does Not Want It — No lo Quiere',                                              9,  1, 1],
                ['5018', null, 'Duplicate Package — Paquete Repetido (Foto POD)',                              16, 1, 1],
                ['5019', null, 'First Attempt — Primer Intento',                                               4,  1, 1],
                ['5020', null, 'First attempt Consignee Moved — 1er Intento Cambió Domicilio',                 8,  1, 1],
                ['5021', null, 'First attempt Consignee Not Available — 1er Intento Destinatario No Disponible', 6, 1, 1],
                ['5022', null, 'First attempt Inaccessible Delivery Zone — 1er Intento Fuera de Cobertura',    16, 1, 1],
                ['5023', null, 'First attempt Incorrect Adress — 1er Intento Dirección Errónea',               8,  1, 1],
                ['5024', null, 'First attempt Refused by Consignee — 1er Intento Rehusado por Destinatario',   9,  1, 1],
                ['5025', null, 'First attempt Unknown Consignee — 1er Intento Destinatario Desconocido',       8,  1, 1],
                ['5026', null, 'Hospitalized — Hospitalizado',                                                 16, 1, 1],
                ['5027', null, 'Incorrect Phone — Teléfono Incorrecto',                                        16, 1, 1],
                ['5028', null, 'In Transit — En Tránsito',                                                     2,  1, 1],
                ['5029', null, 'No Money — Sin Dinero',                                                        10, 1, 1],
                ['5030', null, 'Other Promotion — Otra Promoción',                                             9,  1, 1],
                ['5031', null, 'Out of Coverage — Fuera de Cobertura',                                         16, 1, 1],
                ['5032', null, 'Out of the country — Fuera del País',                                          6,  1, 1],
                ['5033', null, 'Package in Warehouse — Paquete en Bodega',                                     1,  1, 1],
                ['5035', null, 'Received by Distributor — Recibido por Distribuidor',                          13, 1, 1],
                ['5036', null, 'Rejected — Rechazado',                                                         9,  1, 1],
                ['5037', null, 'Rescheduled — Reprogramado (Foto POD)',                                        4,  1, 1],
                ['5038', null, 'Returned to Sender — Devuelto a Remitente (Final)',                            7,  1, 1],
                ['5040', null, 'Returned to Warehouse (DOV) — Devuelto a Bodega (DOV)',                        1,  1, 1],
                ['5041', null, 'Second Attempt — Segundo Intento',                                             4,  1, 1],
                ['5042', null, 'To Rescue — Para Rescatar',                                                    16, 1, 1],
                ['5043', null, 'Will Buy Later — Comprará Más Adelante',                                       9,  1, 1],
                ['5044', null, 'Wrong Address — Dirección Errónea',                                            8,  1, 1],
                ['5045', null, 'Wrong Price — Precio Incorrecto',                                              16, 1, 1],
                ['5046', null, 'Wrong Product — Producto Incorrecto',                                          16, 1, 1],
                ['5047', null, 'At Pickup Point — En Punto de Recogida',                                       13, 1, 1],
            ];

            $stmtCheck = $db->prepare("
                SELECT id FROM forwarding_status_mapping
                WHERE provider_slug = :slug AND codigo_externo = :codigo_externo
                LIMIT 1
            ");
            $stmtInsert = $db->prepare("
                INSERT INTO forwarding_status_mapping
                    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
                VALUES
                    (:slug, :codigo_externo, :razon_codigo, :descripcion_externa, :id_estado_interno, :es_confirmado, :activo)
            ");
            $stmtUpdate = $db->prepare("
                UPDATE forwarding_status_mapping
                SET descripcion_externa = :descripcion_externa
                WHERE id = :id
            ");

            foreach ($estados as $est) {
                $stmtCheck->execute([':slug' => $slug, ':codigo_externo' => $est[0]]);
                $existId = $stmtCheck->fetchColumn();
                if ($existId) {
                    $stmtUpdate->execute([
                        ':descripcion_externa' => $est[2],
                        ':id'                  => (int)$existId,
                    ]);
                } else {
                    $stmtInsert->execute([
                        ':slug'                => $slug,
                        ':codigo_externo'      => $est[0],
                        ':razon_codigo'        => $est[1],
                        ':descripcion_externa' => $est[2],
                        ':id_estado_interno'   => $est[3],
                        ':es_confirmado'       => $est[4],
                        ':activo'              => $est[5],
                    ]);
                }
            }
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::sembrarEstadosDovExpress error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para HL Express (Panamá, Costa Rica, etc.).
     * Incluye tanto el contrato oficial de shipments como la capacidad de clonación desde una instancia existente.
     * @return array
     */
    public static function getPlantillaInicialHLExpress()
    {
        return [
            [
                'field_path'     => 'order_number',
                'label'          => 'Número de Orden (order_number)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 10,
                'internal_key'   => 'numero_orden',
                'transform_rule' => 'preserve_string',
            ],
            [
                'field_path'     => 'declared_value',
                'label'          => 'Valor Declarado (declared_value)',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '0',
                'sort_order'     => 20,
                'internal_key'   => 'precio_total_local',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'is_cod',
                'label'          => '¿Es Cobro Contra Entrega? (is_cod)',
                'field_type'     => 'boolean',
                'is_required'    => 1,
                'default_value'  => 'true',
                'sort_order'     => 30,
                'internal_key'   => 'constante:true',
                'transform_rule' => 'to_bool',
            ],
            [
                'field_path'     => 'number_of_packages',
                'label'          => 'Número de Paquetes / Bultos (number_of_packages)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '1',
                'sort_order'     => 40,
                'internal_key'   => 'constante:1',
                'transform_rule' => 'to_int',
            ],
            [
                'field_path'     => 'shipment_payment_method_id',
                'label'          => 'ID Método de Pago (34=Efectivo COD, 32=Pagado)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '34',
                'sort_order'     => 50,
                'internal_key'   => 'constante:34',
                'transform_rule' => 'to_int',
            ],
            [
                'field_path'     => 'total',
                'label'          => 'Monto Total (total)',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '0',
                'sort_order'     => 60,
                'internal_key'   => 'precio_total_local',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'total_cod',
                'label'          => 'Monto Total Contra Entrega (total_cod)',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '0',
                'sort_order'     => 70,
                'internal_key'   => 'precio_total_local',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'shipment_destination.full_name',
                'label'          => 'Nombre Completo del Destinatario (full_name)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 80,
                'internal_key'   => 'destinatario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'shipment_destination.phone_number',
                'label'          => 'Teléfono del Destinatario (phone_number)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 90,
                'internal_key'   => 'telefono',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'shipment_destination.address',
                'label'          => 'Dirección de Entrega (address)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 100,
                'internal_key'   => 'direccion',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'shipment_destination.address_line',
                'label'          => 'Referencia / Comentario de Dirección (address_line)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 110,
                'internal_key'   => 'comentario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'shipment_destination.city_dane_code',
                'label'          => 'Código de Ciudad / Postal (city_dane_code)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 120,
                'internal_key'   => 'code_city|codigo_postal|postalCode',
                'transform_rule' => 'preserve_leading_zeros',
            ],
            [
                'field_path'     => 'shipment_destination.lat',
                'label'          => 'Latitud de Destino (lat)',
                'field_type'     => 'float',
                'is_required'    => 0,
                'default_value'  => '9.101254',
                'sort_order'     => 130,
                'internal_key'   => 'lat',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'shipment_destination.lng',
                'label'          => 'Longitud de Destino (lng)',
                'field_type'     => 'float',
                'is_required'    => 0,
                'default_value'  => '-79.397980',
                'sort_order'     => 140,
                'internal_key'   => 'lng',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'items[].sku',
                'label'          => 'SKU del Producto (items[].sku)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 150,
                'internal_key'   => 'productos[].sku',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'items[].nombre',
                'label'          => 'Nombre del Producto (items[].nombre)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'Producto',
                'sort_order'     => 160,
                'internal_key'   => 'productos[].producto_nombre',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'items[].cantidad',
                'label'          => 'Cantidad Neta del Producto (items[].cantidad)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '1',
                'sort_order'     => 170,
                'internal_key'   => 'productos[].cantidad_neta',
                'transform_rule' => 'to_int',
            ],
        ];
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para LogisPro.
     * @return array
     */
    public static function getPlantillaInicialLogisPro()
    {
        return [
            [
                'field_path'     => 'order.orderNumber',
                'label'          => 'Número de Orden (order.orderNumber)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 10,
                'internal_key'   => 'numero_orden',
                'transform_rule' => 'preserve_string',
            ],
            [
                'field_path'     => 'order.clientName',
                'label'          => 'Nombre del Destinatario (order.clientName)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 20,
                'internal_key'   => 'destinatario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'order.phone',
                'label'          => 'Teléfono del Destinatario (order.phone)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 30,
                'internal_key'   => 'telefono',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'order.address',
                'label'          => 'Dirección de Entrega (order.address)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 40,
                'internal_key'   => 'direccion',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'order.Location',
                'label'          => 'Ubicación / Barrio / Colonia (order.Location)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 50,
                'internal_key'   => 'Location',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'order.betweenStreets',
                'label'          => 'Entre Calles / Referencia (order.betweenStreets)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 60,
                'internal_key'   => 'betweenStreets',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'order.departmentName',
                'label'          => 'Departamento / Provincia (order.departmentName)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 70,
                'internal_key'   => 'departamento|departmentName',
                'transform_rule' => 'Prioridad: departamento -> departmentName',
            ],
            [
                'field_path'     => 'order.municipalitiesName',
                'label'          => 'Municipio / Ciudad (order.municipalitiesName)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 80,
                'internal_key'   => 'municipio_nombre|municipalitiesName',
                'transform_rule' => 'Prioridad: municipio_nombre -> municipalitiesName',
            ],
            [
                'field_path'     => 'order.postalCode',
                'label'          => 'Código Postal (order.postalCode)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => '0',
                'sort_order'     => 90,
                'internal_key'   => 'codigo_postal|postalCode',
                'transform_rule' => 'preserve_leading_zeros',
            ],
            [
                'field_path'     => 'order.notes',
                'label'          => 'Comentario / Observaciones (order.notes)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 100,
                'internal_key'   => 'comentario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'order.totalPrice',
                'label'          => 'Precio Total (order.totalPrice)',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '0',
                'sort_order'     => 110,
                'internal_key'   => 'precio_total_local',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'order.dateToReceive',
                'label'          => 'Fecha de Recepción (order.dateToReceive)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 120,
                'internal_key'   => 'fecha_entrega|_now_datetime',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'orderDetail[].productName',
                'label'          => 'Producto / SKU (orderDetail[].productName)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'Producto',
                'sort_order'     => 130,
                'internal_key'   => 'productos[].sku|productos[].producto_nombre',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'orderDetail[].quantity',
                'label'          => 'Cantidad Neta (orderDetail[].quantity)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '1',
                'sort_order'     => 140,
                'internal_key'   => 'productos[].cantidad_neta',
                'transform_rule' => 'to_int',
            ],
            [
                'field_path'     => 'orderDetail[].price',
                'label'          => 'Precio en Detalle (orderDetail[].price)',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '0',
                'sort_order'     => 150,
                'internal_key'   => 'constante:0',
                'transform_rule' => 'to_float',
            ],
        ];
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para C807 Xpress.
     * @return array
     */
    public static function getPlantillaInicialC807()
    {
        return [
            [
                'field_path'     => 'recolecta_fecha',
                'label'          => 'Fecha Programada de Recolecta (Y-m-d H:i)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 10,
                'internal_key'   => '_now_datetime',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'tipo_entrega',
                'label'          => 'Tipo de Entrega (NRML / PLUS)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'NRML',
                'sort_order'     => 20,
                'internal_key'   => 'constante:NRML',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'sede',
                'label'          => 'Código de Sede Remitente',
                'field_type'     => 'int',
                'is_required'    => 0,
                'default_value'  => '1',
                'sort_order'     => 30,
                'internal_key'   => 'constante:1',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].orden',
                'label'          => 'Número de Orden / Pedido',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 40,
                'internal_key'   => 'numero_orden',
                'transform_rule' => 'preserve_string',
            ],
            [
                'field_path'     => 'guias[].nombre',
                'label'          => 'Nombre Completo del Destinatario',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 50,
                'internal_key'   => 'destinatario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].direccion',
                'label'          => 'Dirección de Entrega',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 60,
                'internal_key'   => 'direccion',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].telefono',
                'label'          => 'Teléfono del Destinatario',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 70,
                'internal_key'   => 'telefono',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].correo',
                'label'          => 'Correo Electrónico del Destinatario',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'edona@rutaexlatam.com',
                'sort_order'     => 80,
                'internal_key'   => 'correo',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].tipo_servicio',
                'label'          => 'Tipo de Servicio (SER, CCE, SEC)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'CCE',
                'sort_order'     => 90,
                'internal_key'   => '_tipo_servicio',
                'transform_rule' => 'SER / CCE',
            ],
            [
                'field_path'     => 'guias[].monto_cce',
                'label'          => 'Monto Contra Entrega (COD)',
                'field_type'     => 'float',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 100,
                'internal_key'   => 'precio_total_local',
                'transform_rule' => 'Condición: tipo_servicio == CCE',
            ],
            [
                'field_path'     => 'guias[].departamento_id',
                'label'          => 'ID Departamento (Catálogo C807)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '11',
                'sort_order'     => 110,
                'internal_key'   => 'departmentName',
                'transform_rule' => 'Homologación C807',
            ],
            [
                'field_path'     => 'guias[].municipio_id',
                'label'          => 'ID Municipio (Catálogo C807)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '194',
                'sort_order'     => 120,
                'internal_key'   => 'municipalitiesName',
                'transform_rule' => 'Homologación C807',
            ],
            [
                'field_path'     => 'guias[].referencia',
                'label'          => 'Referencia / Entre Calles',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 130,
                'internal_key'   => '_referencia_extendida',
                'transform_rule' => 'Location + betweenStreets + zona',
            ],
            [
                'field_path'     => 'guias[].indicaciones',
                'label'          => 'Indicaciones Especiales de Entrega',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 140,
                'internal_key'   => 'comentario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].liquidacion_documentos',
                'label'          => 'Liquidación de Documentos',
                'field_type'     => 'boolean',
                'is_required'    => 0,
                'default_value'  => 'false',
                'sort_order'     => 150,
                'internal_key'   => 'constante:false',
                'transform_rule' => 'to_bool',
            ],
            [
                'field_path'     => 'guias[].seguro',
                'label'          => 'Aplica Seguro de Envío',
                'field_type'     => 'boolean',
                'is_required'    => 0,
                'default_value'  => 'false',
                'sort_order'     => 160,
                'internal_key'   => 'constante:false',
                'transform_rule' => 'to_bool',
            ],
            [
                'field_path'     => 'guias[].detalle[].peso',
                'label'          => 'Peso Físico del Paquete',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '1.0',
                'sort_order'     => 170,
                'internal_key'   => 'peso',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'guias[].detalle[].contenido',
                'label'          => 'Descripción / Contenido del Paquete',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'Paquete de mercadería',
                'sort_order'     => 180,
                'internal_key'   => 'productos[].nombre_con_cantidad',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].detalle[].unidad_medida',
                'label'          => 'Unidad de Medida del Peso (LB / KG)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'LB',
                'sort_order'     => 190,
                'internal_key'   => 'constante:LB',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'guias[].detalle[].codigo',
                'label'          => 'Código / SKU del Paquete (Opcional)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => null,
                'sort_order'     => 200,
                'internal_key'   => 'productos[].sku',
                'transform_rule' => null,
            ],
        ];
    }

    /**
     * Retorna la definición de la plantilla inicial de campos y mapeos para CAEX (SOAP).
     * @return array
     */
    public static function getPlantillaInicialCAEX()
    {
        return [
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.RecoleccionID',
                'label'          => 'ID de Recolección / Orden (RecoleccionID)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 10,
                'internal_key'   => 'numero_orden',
                'transform_rule' => 'preserve_string',
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.RemitenteNombre',
                'label'          => 'Nombre del Remitente (RemitenteNombre)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'RutaEx Latam',
                'sort_order'     => 20,
                'internal_key'   => 'constante:RutaEx Latam',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.RemitenteDireccion',
                'label'          => 'Dirección del Remitente (RemitenteDireccion)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'Oficina Central',
                'sort_order'     => 30,
                'internal_key'   => 'constante:Oficina Central',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.RemitenteTelefono',
                'label'          => 'Teléfono del Remitente (RemitenteTelefono)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => '22000000',
                'sort_order'     => 40,
                'internal_key'   => 'constante:22000000',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.DestinatarioNombre',
                'label'          => 'Nombre del Destinatario (DestinatarioNombre)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 50,
                'internal_key'   => 'destinatario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.DestinatarioDireccion',
                'label'          => 'Dirección del Destinatario (DestinatarioDireccion)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 60,
                'internal_key'   => 'direccion',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.DestinatarioTelefono',
                'label'          => 'Teléfono del Destinatario (DestinatarioTelefono)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 70,
                'internal_key'   => 'telefono',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.DestinatarioContacto',
                'label'          => 'Contacto del Destinatario (DestinatarioContacto)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 80,
                'internal_key'   => 'destinatario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.DestinatarioNIT',
                'label'          => 'NIT del Destinatario (DestinatarioNIT)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => 'CF',
                'sort_order'     => 90,
                'internal_key'   => 'nit',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.ReferenciaCliente1',
                'label'          => 'Referencia Cliente 1 (ReferenciaCliente1)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 100,
                'internal_key'   => 'numero_orden',
                'transform_rule' => 'preserve_string',
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.CodigoPobladoDestino',
                'label'          => 'Código Poblado Destino CAEX (CodigoPobladoDestino)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 110,
                'internal_key'   => '_caex_poblado|codigo_postal|postalCode',
                'transform_rule' => 'preserve_leading_zeros',
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.CodigoPobladoOrigen',
                'label'          => 'Código Poblado Origen CAEX (CodigoPobladoOrigen)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => '0101',
                'sort_order'     => 120,
                'internal_key'   => 'constante:0101',
                'transform_rule' => 'preserve_leading_zeros',
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.TipoServicio',
                'label'          => 'Tipo de Servicio CAEX (TipoServicio)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'Estandard',
                'sort_order'     => 130,
                'internal_key'   => 'constante:Estandard',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.MontoCOD',
                'label'          => 'Monto Cobro Contra Entrega (MontoCOD)',
                'field_type'     => 'float',
                'is_required'    => 1,
                'default_value'  => '0.00',
                'sort_order'     => 140,
                'internal_key'   => 'precio_total_local',
                'transform_rule' => 'to_float',
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.FormatoImpresion',
                'label'          => 'Formato de Impresión (FormatoImpresion)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => 'PDF',
                'sort_order'     => 150,
                'internal_key'   => 'constante:PDF',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.Observaciones',
                'label'          => 'Observaciones de Entrega (Observaciones)',
                'field_type'     => 'string',
                'is_required'    => 0,
                'default_value'  => '',
                'sort_order'     => 160,
                'internal_key'   => 'comentario',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.FechaRecoleccion',
                'label'          => 'Fecha de Recolección (FechaRecoleccion)',
                'field_type'     => 'string',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 170,
                'internal_key'   => '_now_datetime',
                'transform_rule' => null,
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.TipoEntrega',
                'label'          => 'Tipo de Entrega (TipoEntrega)',
                'field_type'     => 'int',
                'is_required'    => 1,
                'default_value'  => '1',
                'sort_order'     => 180,
                'internal_key'   => 'constante:1',
                'transform_rule' => 'to_int',
            ],
            [
                'field_path'     => 'ListaRecolecciones.DatosRecoleccion.Piezas[]',
                'label'          => 'Piezas / Bultos (Piezas[])',
                'field_type'     => 'array',
                'is_required'    => 1,
                'default_value'  => null,
                'sort_order'     => 190,
                'internal_key'   => '_total_units',
                'transform_rule' => null,
            ],
        ];
    }

    /**
     * Método genérico para sembrar una lista de campos y mapeos en un proveedor.
     * @param int $idProvider
     * @param array $plantilla
     * @param bool $sobrescribir
     * @return bool
     */
    public static function sembrarCamposDesdePlantilla($idProvider, array $plantilla, $sobrescribir = false)
    {
        if (empty($plantilla)) {
            return false;
        }
        try {
            $db = (new Conexion())->conectar();
            foreach ($plantilla as $item) {
                $stmtCheck = $db->prepare("
                    SELECT id FROM forwarding_api_fields
                    WHERE id_provider = :id_provider AND field_path = :field_path
                    LIMIT 1
                ");
                $stmtCheck->execute([
                    ':id_provider' => (int)$idProvider,
                    ':field_path'  => $item['field_path'],
                ]);
                $existingFieldId = $stmtCheck->fetchColumn();

                if (!$existingFieldId) {
                    $fieldId = self::crearApiField([
                        'id_provider'   => (int)$idProvider,
                        'field_path'    => $item['field_path'],
                        'label'         => $item['label'],
                        'field_type'    => $item['field_type'] ?? 'string',
                        'is_required'   => (int)($item['is_required'] ?? 0),
                        'default_value' => $item['default_value'] ?? null,
                        'sort_order'    => (int)($item['sort_order'] ?? 0),
                    ]);
                    if ($fieldId && !empty($item['internal_key'])) {
                        self::guardarApiMapping($fieldId, $item['internal_key'], $item['transform_rule'] ?? null);
                    }
                } elseif ($sobrescribir) {
                    self::actualizarApiField((int)$existingFieldId, [
                        'label'         => $item['label'],
                        'field_type'    => $item['field_type'] ?? 'string',
                        'is_required'   => (int)($item['is_required'] ?? 0),
                        'default_value' => $item['default_value'] ?? null,
                        'sort_order'    => (int)($item['sort_order'] ?? 0),
                    ]);
                    if (!empty($item['internal_key'])) {
                        self::guardarApiMapping((int)$existingFieldId, $item['internal_key'], $item['transform_rule'] ?? null);
                    }
                }
            }
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::sembrarCamposDesdePlantilla error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Clonar todos los campos y mapeos desde un proveedor origen hacia un proveedor destino.
     * @param int $idProviderTarget
     * @param int $idProviderSource
     * @param bool $sobrescribir
     * @return bool
     */
    public static function clonarMapeosDesdeProveedor($idProviderTarget, $idProviderSource, $sobrescribir = false)
    {
        $idTarget = (int)$idProviderTarget;
        $idSource = (int)$idProviderSource;
        if ($idTarget <= 0 || $idSource <= 0 || $idTarget === $idSource) {
            return false;
        }
        $camposOrigen = self::obtenerApiFields($idSource);
        if (empty($camposOrigen)) {
            return false;
        }
        $plantilla = [];
        foreach ($camposOrigen as $c) {
            $plantilla[] = [
                'field_path'     => $c['field_path'],
                'label'          => $c['label'],
                'field_type'     => $c['field_type'] ?? 'string',
                'is_required'    => (int)($c['is_required'] ?? 0),
                'default_value'  => $c['default_value'] ?? null,
                'sort_order'     => (int)($c['sort_order'] ?? 0),
                'internal_key'   => $c['internal_key'] ?? null,
                'transform_rule' => $c['transform_rule'] ?? null,
            ];
        }
        return self::sembrarCamposDesdePlantilla($idTarget, $plantilla, $sobrescribir);
    }

    /**
     * Busca otra instancia con el mismo slug (o prefijo de familia) que ya tenga campos configurados
     * y los clona hacia el proveedor indicado.
     * @param int $idProviderTarget
     * @param string $slug
     * @param bool $sobrescribir
     * @return bool True si encontró una instancia previa con campos y los clonó
     */
    public static function clonarMapeosDesdeSlug($idProviderTarget, $slug, $sobrescribir = false)
    {
        $idTarget = (int)$idProviderTarget;
        $slugNorm = strtolower(trim((string)$slug));
        if ($idTarget <= 0 || $slugNorm === '') {
            return false;
        }
        try {
            $db = (new Conexion())->conectar();
            // Buscar otro proveedor con el mismo slug que tenga campos en forwarding_api_fields
            $stmt = $db->prepare("
                SELECT p.id
                FROM forwarding_providers p
                INNER JOIN forwarding_api_fields f ON f.id_provider = p.id
                WHERE p.id != :id_target
                  AND LOWER(p.slug) = :slug
                GROUP BY p.id
                ORDER BY COUNT(f.id) DESC, p.activo DESC, p.id ASC
                LIMIT 1
            ");
            $stmt->execute([
                ':id_target' => $idTarget,
                ':slug'      => $slugNorm,
            ]);
            $sourceId = (int)($stmt->fetchColumn() ?: 0);
            if ($sourceId > 0) {
                return self::clonarMapeosDesdeProveedor($idTarget, $sourceId, $sobrescribir);
            }
            return false;
        } catch (Exception $e) {
            error_log("ForwardingModel::clonarMapeosDesdeSlug error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Sembrar la plantilla de HL Express para un proveedor:
     * Si ya existe otra instancia de HL Express con mapeos personalizados en BD, los clona;
     * además garantiza que estén todos los campos de la plantilla oficial de HL Express.
     * @param int $idProvider
     * @param bool $sobrescribir
     * @return bool
     */
    public static function sembrarPlantillaHLExpress($idProvider, $sobrescribir = false)
    {
        $prov = self::obtenerProveedorPorId((int)$idProvider);
        $slug = strtolower(trim($prov['slug'] ?? 'hlexpress'));
        // Primero intentar clonar si hay otra instancia con el mismo slug o slug 'hlexpress'
        $clonado = self::clonarMapeosDesdeSlug((int)$idProvider, $slug, $sobrescribir);
        if (!$clonado && $slug !== 'hlexpress') {
            $clonado = self::clonarMapeosDesdeSlug((int)$idProvider, 'hlexpress', $sobrescribir);
        }
        if ($clonado) {
            return true;
        }
        return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialHLExpress(), $sobrescribir);
    }

    /**
     * Sembrar los estados iniciales de HL Express en forwarding_status_mapping.
     * @param string $providerSlug Por defecto 'hlexpress'
     * @return bool
     */
    public static function sembrarEstadosHLExpress($providerSlug = 'hlexpress')
    {
        try {
            $slug = strtolower(trim($providerSlug)) ?: 'hlexpress';
            $db = (new Conexion())->conectar();
            $estados = [
                ['1',  null, 'En bodega (HL Express)',                      1,  1, 1],
                ['2',  null, 'En ruta (HL Express)',                        2,  1, 1],
                ['3',  null, 'Entregado (HL Express)',                      3,  1, 1],
                ['4',  null, 'No entregado / Reprogramado (HL Express)',    4,  1, 1],
                ['5',  null, 'Novedad en entrega (HL Express)',            16,  1, 1],
                ['6',  null, 'Cancelado (HL Express)',                     17,  1, 1],
                ['7',  null, 'Devuelto (HL Express)',                       7,  1, 1],
                ['8',  null, 'En tránsito (HL Express)',                    2,  1, 1],
                ['9',  null, 'Recolectado por mensajería (HL Express)',    12,  1, 1],
                ['10', null, 'Pendiente recolección (HL Express)',         11,  1, 1],
                ['17', null, 'Novedad – En bodega (HL Express)',           16,  1, 1],
            ];

            $stmtCheck = $db->prepare("
                SELECT id FROM forwarding_status_mapping
                WHERE provider_slug = :slug AND codigo_externo = :codigo_externo
                LIMIT 1
            ");
            $stmtInsert = $db->prepare("
                INSERT INTO forwarding_status_mapping
                    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
                VALUES
                    (:slug, :codigo_externo, :razon_codigo, :descripcion_externa, :id_estado_interno, :es_confirmado, :activo)
            ");

            foreach ($estados as $est) {
                $stmtCheck->execute([':slug' => $slug, ':codigo_externo' => $est[0]]);
                $existId = $stmtCheck->fetchColumn();
                if (!$existId) {
                    $stmtInsert->execute([
                        ':slug'                => $slug,
                        ':codigo_externo'      => $est[0],
                        ':razon_codigo'        => $est[1],
                        ':descripcion_externa' => $est[2],
                        ':id_estado_interno'   => $est[3],
                        ':es_confirmado'       => $est[4],
                        ':activo'              => $est[5],
                    ]);
                }
            }
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::sembrarEstadosHLExpress error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Sembrar o precargar automáticamente la plantilla correspondiente según el slug del proveedor,
     * o clonando de una instancia existente del mismo tipo si existe.
     *
     * @param int $idProvider
     * @param string|null $slugOverride
     * @param bool $sobrescribir
     * @return bool
     */
    public static function sembrarPlantillaPorSlug($idProvider, $slugOverride = null, $sobrescribir = false)
    {
        $idProvider = (int)$idProvider;
        if ($idProvider <= 0) {
            return false;
        }
        $prov = self::obtenerProveedorPorId($idProvider);
        $slug = strtolower(trim($slugOverride ?? ($prov['slug'] ?? '')));
        $nombre = strtolower(trim($prov['nombre'] ?? ''));

        if ($slug === 'shipedge' || str_contains($slug, 'shipedge')) {
            $ok = self::sembrarPlantillaShipEdge($idProvider, $sobrescribir);
            self::sembrarEstadosShipEdge();
            return $ok;
        }

        if ($slug === 'mailamericas_sv' || str_contains($slug, 'mailamericas')) {
            $ok = self::sembrarPlantillaMailAmericasSV($idProvider, $sobrescribir);
            self::sembrarEstadosMailAmericasSV($slug ?: 'mailamericas_sv');
            return $ok;
        }

        if ($slug === 'dovexpress' || str_contains($slug, 'dovexpress')) {
            $ok = self::sembrarPlantillaDovExpress($idProvider, $sobrescribir);
            self::sembrarEstadosDovExpress($slug ?: 'dovexpress');
            return $ok;
        }

        if ($slug === 'hlexpress' || str_contains($slug, 'hlexpress') || str_starts_with($slug, 'hl') || str_contains($nombre, 'hl express') || str_contains($nombre, 'hlexpress')) {
            $ok = self::sembrarPlantillaHLExpress($idProvider, $sobrescribir);
            self::sembrarEstadosHLExpress($slug ?: 'hlexpress');
            return $ok;
        }

        if ($slug === 'c807' || str_contains($slug, 'c807')) {
            if (self::clonarMapeosDesdeSlug($idProvider, $slug, $sobrescribir) || self::clonarMapeosDesdeSlug($idProvider, 'c807', $sobrescribir)) {
                return true;
            }
            return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialC807(), $sobrescribir);
        }

        if ($slug === 'logispro' || str_contains($slug, 'logispro')) {
            if (self::clonarMapeosDesdeSlug($idProvider, $slug, $sobrescribir) || self::clonarMapeosDesdeSlug($idProvider, 'logispro', $sobrescribir)) {
                return true;
            }
            return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialLogisPro(), $sobrescribir);
        }

        if ($slug === 'caex' || str_contains($slug, 'caex')) {
            if (self::clonarMapeosDesdeSlug($idProvider, $slug, $sobrescribir) || self::clonarMapeosDesdeSlug($idProvider, 'caex', $sobrescribir)) {
                return true;
            }
            return self::sembrarCamposDesdePlantilla($idProvider, self::getPlantillaInicialCAEX(), $sobrescribir);
        }

        // Para cualquier otro slug personalizado, intentar clonar desde otra instancia con el mismo slug
        if (self::clonarMapeosDesdeSlug($idProvider, $slug, $sobrescribir)) {
            return true;
        }

        return false;
    }

    /**
     * Sembrar los estados iniciales de ShipEdge en forwarding_status_mapping.
     * IMPORTANTE: 'shipped' -> 2 (En ruta o proceso), NUNCA 3 (Entregado).
     * @return bool
     */
    public static function sembrarEstadosShipEdge()
    {
        try {
            $db = (new Conexion())->conectar();
            $stmtDev = $db->query("SELECT id FROM estados_pedidos WHERE nombre_estado = 'Devolución' LIMIT 1");
            $idDevolucion = (int)($stmtDev ? $stmtDev->fetchColumn() : 0) ?: 7;

            $estados = [
                ['pending',       null, 'Orden recibida / Pendiente en OMS',                    1,  0, 1],
                ['processing',    null, 'En proceso de preparación / Picking en almacén',       1,  0, 1],
                ['in_process',    null, 'En proceso en almacén (ShipEdge OMS)',                 1,  0, 1],
                ['ready_to_ship', null, 'Empacado / Listo para despacho',                      12,  0, 1],
                ['packed',        null, 'Empacado en almacén',                                 12,  0, 1],
                ['shipped',       null, 'Despachado de almacén (En ruta — NO es Entregado)',    2,  1, 1],
                ['in_transit',    null, 'En tránsito con transportista',                        2,  0, 1],
                ['delivered',     null, 'Entregado confirmado por transportista (por validar)', 3,  0, 1],
                ['on_hold',       null, 'Orden retenida / En espera (On Hold)',                 4,  0, 1],
                ['backorder',     null, 'Sin stock / Backorder en almacén',                     4,  0, 1],
                ['cancelled',     null, 'Orden cancelada en ShipEdge',                          6,  0, 1],
                ['canceled',      null, 'Orden cancelada en ShipEdge (US spelling)',            6,  0, 1],
                ['returned',      null, 'Devolución reportada en ShipEdge',          $idDevolucion, 0, 1],
            ];

            $stmtCheck = $db->prepare("
                SELECT id FROM forwarding_status_mapping
                WHERE provider_slug = 'shipedge' AND codigo_externo = :codigo_externo
                LIMIT 1
            ");
            $stmtInsert = $db->prepare("
                INSERT INTO forwarding_status_mapping
                    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
                VALUES
                    ('shipedge', :codigo_externo, :razon_codigo, :descripcion_externa, :id_estado_interno, :es_confirmado, :activo)
            ");
            $stmtUpdate = $db->prepare("
                UPDATE forwarding_status_mapping
                SET descripcion_externa = :descripcion_externa
                WHERE id = :id
            ");

            foreach ($estados as $est) {
                $stmtCheck->execute([':codigo_externo' => $est[0]]);
                $existId = $stmtCheck->fetchColumn();
                if ($existId) {
                    $stmtUpdate->execute([
                        ':descripcion_externa' => $est[2],
                        ':id'                  => (int)$existId,
                    ]);
                } else {
                    $stmtInsert->execute([
                        ':codigo_externo'      => $est[0],
                        ':razon_codigo'        => $est[1],
                        ':descripcion_externa' => $est[2],
                        ':id_estado_interno'   => $est[3],
                        ':es_confirmado'       => $est[4],
                        ':activo'              => $est[5],
                    ]);
                }
            }
            return true;
        } catch (Exception $e) {
            error_log("ForwardingModel::sembrarEstadosShipEdge error: " . $e->getMessage());
            return false;
        }
    }

    // =========================================================================
    // HOMOLOGACIÓN DE ESTADOS EXTERNOS (forwarding_status_mapping)
    // =========================================================================

    /**
     * Listar mapeos de estados externos a internos.
     * @param string|null $providerSlug
     * @return array
     */
    public static function obtenerMapeosEstados($providerSlug = null)
    {
        try {
            $db = (new Conexion())->conectar();
            $where = '';
            $params = [];
            if (!empty($providerSlug)) {
                $where = 'WHERE fsm.provider_slug = :slug';
                $params[':slug'] = $providerSlug;
            }
            $stmt = $db->prepare("
                SELECT fsm.*, ep.nombre_estado AS estado_interno_nombre
                FROM forwarding_status_mapping fsm
                LEFT JOIN estados_pedidos ep ON ep.id = fsm.id_estado_interno
                $where
                ORDER BY fsm.provider_slug ASC, fsm.id ASC
            ");
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerMapeosEstados error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Guardar (crear o actualizar) un mapeo de estado externo -> interno.
     * Protege la regla de negocio: en 'shipedge', 'shipped' nunca puede mapearse a Entregado (ID 3).
     * @param array $data
     * @return int|bool
     * @throws InvalidArgumentException
     */
    public static function guardarMapeoEstado($data)
    {
        $slug = strtolower(trim($data['provider_slug'] ?? ''));
        $codigoExterno = trim($data['codigo_externo'] ?? '');
        $idEstadoInterno = (int)($data['id_estado_interno'] ?? 0);

        if ($slug === 'shipedge' && strtolower($codigoExterno) === 'shipped' && $idEstadoInterno === 3) {
            throw new InvalidArgumentException(
                "Regla de negocio ShipEdge: el estado externo 'shipped' indica despacho de almacén (En ruta), no puede homologarse como 'Entregado' (ID 3)."
            );
        }

        try {
            $db = (new Conexion())->conectar();
            $id = !empty($data['id']) ? (int)$data['id'] : 0;

            if ($id <= 0) {
                $stmtFind = $db->prepare("
                    SELECT id FROM forwarding_status_mapping
                    WHERE provider_slug = :provider_slug AND codigo_externo = :codigo_externo
                    LIMIT 1
                ");
                $stmtFind->execute([
                    ':provider_slug'  => $slug,
                    ':codigo_externo' => $codigoExterno,
                ]);
                $id = (int)($stmtFind->fetchColumn() ?: 0);
            }

            if ($id > 0) {
                $stmt = $db->prepare("
                    UPDATE forwarding_status_mapping
                    SET provider_slug       = :provider_slug,
                        codigo_externo      = :codigo_externo,
                        razon_codigo        = :razon_codigo,
                        descripcion_externa = :descripcion_externa,
                        id_estado_interno   = :id_estado_interno,
                        es_confirmado       = :es_confirmado,
                        activo              = :activo
                    WHERE id = :id
                ");
                return $stmt->execute([
                    ':provider_slug'       => $slug,
                    ':codigo_externo'      => $codigoExterno,
                    ':razon_codigo'        => !empty($data['razon_codigo']) ? trim($data['razon_codigo']) : null,
                    ':descripcion_externa' => !empty($data['descripcion_externa']) ? trim($data['descripcion_externa']) : null,
                    ':id_estado_interno'   => $idEstadoInterno,
                    ':es_confirmado'       => isset($data['es_confirmado']) ? (int)$data['es_confirmado'] : 0,
                    ':activo'              => isset($data['activo']) ? (int)$data['activo'] : 1,
                    ':id'                  => $id,
                ]);
            }

            $stmt = $db->prepare("
                INSERT INTO forwarding_status_mapping
                    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
                VALUES
                    (:provider_slug, :codigo_externo, :razon_codigo, :descripcion_externa, :id_estado_interno, :es_confirmado, :activo)
            ");
            $stmt->execute([
                ':provider_slug'       => $slug,
                ':codigo_externo'      => $codigoExterno,
                ':razon_codigo'        => !empty($data['razon_codigo']) ? trim($data['razon_codigo']) : null,
                ':descripcion_externa' => !empty($data['descripcion_externa']) ? trim($data['descripcion_externa']) : null,
                ':id_estado_interno'   => $idEstadoInterno,
                ':es_confirmado'       => isset($data['es_confirmado']) ? (int)$data['es_confirmado'] : 0,
                ':activo'              => isset($data['activo']) ? (int)$data['activo'] : 1,
            ]);
            return (int)$db->lastInsertId() ?: true;
        } catch (Exception $e) {
            error_log("ForwardingModel::guardarMapeoEstado error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Eliminar un mapeo de estado externo.
     * @param int $id
     * @return bool
     */
    public static function eliminarMapeoEstado($id)
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("DELETE FROM forwarding_status_mapping WHERE id = :id");
            return $stmt->execute([':id' => (int)$id]);
        } catch (Exception $e) {
            error_log("ForwardingModel::eliminarMapeoEstado error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Listar catálogo de estados internos de pedidos.
     * @return array
     */
    public static function obtenerEstadosInternos()
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->query("SELECT id, nombre_estado, descripcion FROM estados_pedidos ORDER BY id ASC");
            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Exception $e) {
            error_log("ForwardingModel::obtenerEstadosInternos error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Extrae candidatos crudos desde un nodo POD en cualquiera de sus formatos soportados.
     *
     * @param mixed       $node
     * @param string|null $hintType
     * @return array
     */
    private static function extraerCrudosDesdePodNode($node, ?string $hintType = null): array
    {
        $items = [];
        if (is_string($node)) {
            $url = trim($node);
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                $items[] = [
                    'type'         => $hintType ?: 'pod',
                    'url'          => $url,
                    'local_path'   => null,
                    'content_type' => null,
                ];
            }
            return $items;
        }

        if (!is_array($node) || empty($node)) {
            return $items;
        }

        // Objeto individual con url o link
        if (array_key_exists('url', $node) || array_key_exists('link', $node)) {
            $url = trim((string)($node['url'] ?? $node['link'] ?? ''));
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                $rawType = isset($node['type']) ? (string)$node['type']
                    : ($hintType ?: (array_key_exists('link', $node) ? 'link' : 'pod'));
                $items[] = [
                    'type'         => $rawType,
                    'url'          => $url,
                    'local_path'   => isset($node['local_path']) ? (string)$node['local_path'] : null,
                    'content_type' => isset($node['content_type']) ? (string)$node['content_type'] : null,
                ];
            }
            return $items;
        }

        // Lista numérica o mapa asociativo ({photo: ..., signature: ...})
        foreach ($node as $key => $val) {
            $childHint = is_string($key) ? $key : $hintType;
            foreach (self::extraerCrudosDesdePodNode($val, $childHint) as $sub) {
                $items[] = $sub;
            }
        }

        return $items;
    }

    /**
     * Normaliza entradas POD (foto/firma/link) desde `pod_info` y/o `payload_raw`.
     * Prioriza la réplica local en `cache/pods/...` si existe en disco y usa la URL remota como fallback.
     *
     * @param mixed       $podInfo
     * @param string|null $payloadRaw
     * @param string|null $rutaUrl
     * @return array
     */
    public static function normalizarEntradasPod($podInfo, ?string $payloadRaw = null, ?string $rutaUrl = null): array
    {
        $rawCandidates = [];

        if (is_string($podInfo)) {
            $trimPod = trim($podInfo);
            if ($trimPod !== '') {
                if (preg_match('#^https?://#i', $trimPod)) {
                    $rawCandidates = self::extraerCrudosDesdePodNode($trimPod);
                } else {
                    $decoded = json_decode($trimPod, true);
                    if (is_array($decoded)) {
                        $rawCandidates = self::extraerCrudosDesdePodNode($decoded);
                    }
                }
            }
        } elseif (is_array($podInfo)) {
            $rawCandidates = self::extraerCrudosDesdePodNode($podInfo);
        }

        // Fallback desde payload_raw si pod_info venía vacío o con forma no estándar
        if (empty($rawCandidates) && is_string($payloadRaw) && trim($payloadRaw) !== '') {
            $raw = json_decode($payloadRaw, true);
            if (is_array($raw)) {
                $podNodes = [
                    $raw['data']['currentStatus']['pod'] ?? null,
                    $raw['data']['pod'] ?? null,
                    $raw['currentStatus']['pod'] ?? null,
                    $raw['pod'] ?? null,
                ];

                $hist = $raw['data']['trackingHistory'] ?? $raw['trackingHistory'] ?? null;
                if (is_array($hist) && !empty($hist)) {
                    foreach (array_reverse($hist) as $histEv) {
                        if (is_array($histEv) && !empty($histEv['pod'])) {
                            $podNodes[] = $histEv['pod'];
                            break;
                        }
                    }
                }

                foreach ($podNodes as $candidateNode) {
                    if ($candidateNode === null || $candidateNode === [] || $candidateNode === '') {
                        continue;
                    }
                    $extracted = self::extraerCrudosDesdePodNode($candidateNode);
                    if (!empty($extracted)) {
                        $rawCandidates = $extracted;
                        break;
                    }
                }
            }
        }

        if (empty($rawCandidates)) {
            return [];
        }

        $rootDir = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
        $base = $rutaUrl !== null
            ? rtrim($rutaUrl, '/') . '/'
            : (defined('RUTA_URL') ? rtrim((string)RUTA_URL, '/') . '/' : '');

        $normalized = [];
        $seenKeys   = [];

        foreach ($rawCandidates as $cand) {
            $url = trim((string)($cand['url'] ?? ''));
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                continue;
            }

            $localPath = trim((string)($cand['local_path'] ?? ''));
            if (
                $localPath !== ''
                && strpos($localPath, '..') === false
                && preg_match('#^cache/pods/[A-Za-z0-9/_.-]+$#', $localPath)
            ) {
                $absLocal = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $localPath);
                if (!is_file($absLocal)) {
                    $localPath = null;
                }
            } else {
                $localPath = null;
            }

            $rawType = strtolower(trim((string)($cand['type'] ?? 'pod')));
            if (strpos($rawType, 'sign') !== false || strpos($rawType, 'firma') !== false) {
                $type  = 'signature';
                $label = 'Firma de Recepción';
            } elseif (
                strpos($rawType, 'photo') !== false
                || strpos($rawType, 'foto') !== false
                || strpos($rawType, 'img') !== false
                || strpos($rawType, 'image') !== false
                || strpos($rawType, 'pic') !== false
            ) {
                $type  = 'photo';
                $label = 'Foto de Entrega';
            } elseif ($rawType === 'link') {
                $type  = 'link';
                $label = 'Comprobante de Entrega';
            } else {
                $type  = 'pod';
                $label = 'Comprobante POD';
            }

            $hasLocal = ($localPath !== null);
            $src      = $hasLocal ? ($base . ltrim($localPath, '/')) : $url;
            $isImage  = in_array($type, ['photo', 'signature', 'pod'], true)
                || $hasLocal
                || (bool)preg_match('/\.(jpe?g|png|webp|gif)(\?.*)?$/i', $url);

            $dedupKey = $url !== '' ? $url : (string)$localPath;
            if (isset($seenKeys[$dedupKey])) {
                continue;
            }
            $seenKeys[$dedupKey] = true;

            $normalized[] = [
                'type'         => $type,
                'label'        => $label,
                'url'          => $url,
                'local_path'   => $localPath,
                'src'          => $src,
                'fallback_url' => $url,
                'has_local'    => $hasLocal,
                'is_image'     => $isImage,
                'content_type' => $cand['content_type'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * Obtiene las evidencias POD registradas en `forwarding_webhook_events` para un pedido.
     *
     * @param int         $idPedido
     * @param string|null $numeroGuia
     * @return array
     */
    public static function obtenerPodsPorPedido(int $idPedido, ?string $numeroGuia = null): array
    {
        $guia = trim((string)($numeroGuia ?? ''));
        if ($idPedido <= 0 && $guia === '') {
            return [];
        }

        try {
            $db = (new Conexion())->conectar();

            $whereParts = [];
            $params     = [];
            if ($idPedido > 0) {
                $whereParts[]      = 'fwe.id_pedido = :pid';
                $params[':pid']    = $idPedido;
            }
            if ($guia !== '') {
                $whereParts[]      = 'fwe.numero_guia = :guia';
                $params[':guia']   = $guia;
            }

            $sql = "
                SELECT fwe.id AS event_id,
                       fwe.id_provider,
                       fwe.id_pedido,
                       fwe.numero_guia,
                       fwe.codigo_evento,
                       fwe.nombre_estatus,
                       fwe.fecha_evento,
                       fwe.tiene_pod,
                       fwe.pod_info,
                       fwe.payload_raw,
                       fp.nombre AS provider_name,
                       fp.slug AS provider_slug
                FROM forwarding_webhook_events fwe
                LEFT JOIN forwarding_providers fp ON fp.id = fwe.id_provider
                WHERE (" . implode(' OR ', $whereParts) . ")
                  AND (fwe.tiene_pod = 1 OR fwe.pod_info IS NOT NULL OR fwe.payload_raw LIKE '%\"pod\"%')
                ORDER BY fwe.fecha_evento DESC, fwe.id DESC
                LIMIT 25
            ";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $results  = [];
            $seenKeys = [];

            foreach ($rows as $row) {
                $entries = self::normalizarEntradasPod($row['pod_info'] ?? null, $row['payload_raw'] ?? null);
                foreach ($entries as $item) {
                    $dedupKey = ($item['url'] ?? '') !== '' ? $item['url'] : (string)($item['local_path'] ?? '');
                    if ($dedupKey !== '' && isset($seenKeys[$dedupKey])) {
                        continue;
                    }
                    if ($dedupKey !== '') {
                        $seenKeys[$dedupKey] = true;
                    }

                    $results[] = array_merge($item, [
                        'event_id'       => (int)($row['event_id'] ?? 0),
                        'provider_name'  => $row['provider_name'] ?? 'Courier Externo',
                        'provider_slug'  => $row['provider_slug'] ?? '',
                        'numero_guia'    => $row['numero_guia'] ?? '',
                        'codigo_evento'  => $row['codigo_evento'] ?? '',
                        'nombre_estatus' => $row['nombre_estatus'] ?? '',
                        'fecha_evento'   => $row['fecha_evento'] ?? null,
                    ]);
                }
            }

            return $results;
        } catch (Throwable $e) {
            error_log("ForwardingModel::obtenerPodsPorPedido error: " . $e->getMessage());
            return [];
        }
    }
}

