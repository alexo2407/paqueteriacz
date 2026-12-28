<?php

// Atención: la configuración de visualización de errores fue removida del
// archivo. Controla la salida de logs con la constante DEBUG en
// `config/config.php` o mediante la configuración de PHP en el entorno.

ob_start();
require_once __DIR__ . '/../modelo/producto.php';
require_once __DIR__ . '/../modelo/usuario.php';
require_once __DIR__ . '/../modelo/moneda.php';
require_once __DIR__ . '/../modelo/municipio.php';
require_once __DIR__ . '/../modelo/barrio.php';
require_once __DIR__ . '/../modelo/pedido.php';
require_once __DIR__ . '/../services/AddressService.php';
require_once __DIR__ . '/../modelo/codigos_postales.php';
require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';

class PedidosController
{

    // Specialized controllers for separation of concerns
    private $queryService;
    private $apiController;

    public function __construct()
    {
        // Load specialized classes
        require_once __DIR__ . '/pedidos/PedidoQueryService.php';
        require_once __DIR__ . '/pedidos/PedidoApiController.php';

        // Initialize services
        $this->queryService = new PedidoQueryService();
        $this->apiController = new PedidoApiController();
    }


    /* ZONA API */

    /**
     * Crear un pedido desde la API.
     *
     * Entrada: $jsonData - arreglo/objeto con la estructura del pedido tal como
     * viene del cliente (numero_orden, destinatario, telefono, producto, cantidad,
     * coordenadas/datos de dirección, etc.).
     *
     * Salida: arreglo con la forma estándar: ['success' => bool, 'message' => string, 'data' => mixed]
     * - success: true si se creó el pedido.
     * - data: numero_orden del pedido en caso de éxito.
     *
     * Errores: devuelve ['success'=>false,'message'=>...] con detalles de validación
     * o errores de creación. El método atrapa excepciones y las convierte en mensaje
     * legible para la API.
     *
     * Notas: valida existencia de producto y crea uno rápido si hace falta. Calcula
     * precio USD cuando se proporciona moneda con tasa.
     *
     * @param array|object $jsonData
     * @return array
     */
    public function crearPedidoAPI($jsonData, $autoEnqueue = false, $authUserId = 0, $authUserRole = '')
    {
        // Delegate to specialized API controller
        return $this->apiController->crear($jsonData, $autoEnqueue, $authUserId, $authUserRole);
    }

    /**
     * API endpoint: Crear múltiples pedidos desde JSON.
     * Lee php://input, decodifica JSON y espera la clave 'pedidos' como array.
     * Para cada pedido inserta una fila en `pedidos` y sus productos en `pedidos_productos`.
     * Continúa en errores por pedido y devuelve un resumen por pedido.
     *
     * Uso: POST /api/pedidos/multiple (o la ruta que corresponda) con body JSON.
     */
    public function createMultiple($authUserId = 0, $authUserRole = '', $autoEnqueue = false)
    {
        // DEBUG LOGGING
        error_log("createMultiple called with UserID: " . json_encode($authUserId) . " Role: " . json_encode($authUserRole) . " AutoEnqueue: " . json_encode($autoEnqueue));

        // Read and decode JSON payload
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        header('Content-Type: application/json');

        if (!is_array($payload) || !isset($payload['pedidos']) || !is_array($payload['pedidos'])) {
            http_response_code(400);
            echo json_encode(['error' => "JSON inválido o falta la clave 'pedidos' (esperado array)."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            return;
        }

        // Delegar al controlador especializado
        $results = $this->apiController->crearMultiple($payload, $autoEnqueue, $authUserId, $authUserRole);

        // Generar resumen
        $summary = [
            'total' => count($payload['pedidos']),
            'processed' => count($results['results'] ?? []),
            'success' => count(array_filter($results['results'] ?? [], function ($r) {
                return $r['success'];
            })),
            'failed' => count(array_filter($results['results'] ?? [], function ($r) {
                return !$r['success'];
            }))
        ];

        echo json_encode(['summary' => $summary, 'results' => $results['results'] ?? []], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        return;
    }



    /**
     * Buscar un pedido por su número de orden.
     * Devuelve un arreglo con la estructura: { success, message, data }
     * donde data es el resultado de PedidosModel::obtenerPedidoPorNumero o null.
     */
    /**
     * Buscar un pedido por su número de orden.
     *
     * @param int|string $numeroOrden Número de orden a buscar (se acepta string o int).
     * @param int|null $idCliente ID de cliente o proveedor opcional para acotar búsqueda.
     * @return array Envelope: ['success' => bool, 'message' => string, 'data' => array|null]
     */
    public function buscarPedidoPorNumero($numeroOrden, $idCliente = null)
    {
        try {
            $model = new PedidosModel();
            $res = $model->obtenerPedidoPorNumero($numeroOrden, $idCliente);
            if ($res) {
                return [
                    'success' => true,
                    'message' => 'Pedido encontrado',
                    'data' => $res
                ];
            } else {
                return [
                    'success' => false,
                    'message' => 'Pedido no encontrado',
                    'data' => null
                ];
            }
        } catch (Exception $e) {
            return [
                'success' => false,
                'message' => 'Error al buscar pedido: ' . $e->getMessage(),
                'data' => null
            ];
        }
    }


    /**
     * Ver detalles del pedido (Read-Only).
     * Accessible by: Admin, Repartidor, Proveedor (assigned), Cliente (owner).
     */
    public function ver($id = null)
    {
        // 1. Validate ID
        if (!$id || !is_numeric($id)) {
            $this->redirect('pedidos', 'ID de pedido inválido', 'error');
            return;
        }

        // 2. Auth & Roles
        require_once __DIR__ . '/../utils/authorization.php';
        require_once __DIR__ . '/../utils/session.php';
        // start_secure_session(); // Already called in authorization?

        $roles = $_SESSION['roles_nombres'] ?? [];
        $userId = $_SESSION['user_id'] ?? 0;

        $isAdmin = in_array(ROL_NOMBRE_ADMIN, $roles);
        $isRepartidor = in_array(ROL_NOMBRE_REPARTIDOR, $roles);
        // Fix: Use literal string too
        $isCliente = in_array(ROL_NOMBRE_CLIENTE, $roles) || in_array('Cliente', $roles);
        $isProveedor = in_array(ROL_NOMBRE_PROVEEDOR, $roles);

        // 3. Fetch Data
        // Use verPedido helper which returns array of orders (compat with view)
        $detallesPedido = $this->verPedido($id);

        if (empty($detallesPedido)) {
            $this->redirect('pedidos', 'Pedido no encontrado', 'error');
            return;
        }

        $pedido = $detallesPedido[0];

        // 4. Strict Ownership Check
        if ($isCliente && !$isAdmin && !$isRepartidor) {
            // Must match ID Cliente
            if ((int)$pedido['id_cliente'] !== (int)$userId) {
                // Log unauthorized access attempt
                error_log("Unauthorized access attempt to pedido $id by client user $userId");
                http_response_code(403);
                include "vista/modulos/errores/403.php"; // Assuming you have a 403 view, or just die
                if (!file_exists("vista/modulos/errores/403.php")) die("403 Forbidden - No tienes permiso para ver este pedido.");
                exit;
            }
        }

        if ($isProveedor && !$isAdmin && !$isRepartidor && !$isCliente) {
            // Must match ID Proveedor
            if ((int)$pedido['id_proveedor'] !== (int)$userId) {
                http_response_code(403);
                die("403 Forbidden - No tienes permiso para ver este pedido.");
            }
        }

        // 5. Load View
        // The view expects $detallesPedido variable



        include "vista/modulos/pedidos/ver.php";
    }

    /**
     * Validar la estructura mínima de un pedido recibido vía API o formulario.
     *
     * Comprueba la presencia de campos obligatorios y el formato de coordenadas.
     * Devuelve ['success'=>true] cuando todo está bien o
     * ['success'=>false,'message'=>..., 'data'=>[errores]] cuando hay problemas.
     *
     * @param array $data Datos del pedido
     * @return array
     */
    private function validarDatosPedido($data)
    {
        $errores = [];

        // Minimal required fields for provider API: número de orden and destinatario.
        // Productos must be provided by id (array 'productos' or top-level 'producto_id').
        $camposObligatorios = ["numero_orden", "destinatario"];
        foreach ($camposObligatorios as $campo) {
            if (!isset($data[$campo]) || $data[$campo] === '') {
                $errores[] = "El campo '$campo' es obligatorio.";
            }
        }

        // If no products array is provided, the top-level cantidad is not required here
        // because products may be sent as an array. Quantity is validated per-item below.

        // Producto: require producto_id (either top-level or inside 'productos'). No longer accept product names.
        $hasProductsArray = isset($data['productos']) && is_array($data['productos']) && count($data['productos']) > 0;
        $hasSingleProductId = isset($data['producto_id']) && is_numeric($data['producto_id']);
        if (!$hasSingleProductId && !$hasProductsArray) {
            $errores[] = "El campo 'producto_id' o 'productos' es obligatorio.";
        }

        // Si se envía 'productos' validar su estructura mínima: cada item debe incluir producto_id numérico y cantidad>0
        if ($hasProductsArray) {
            foreach ($data['productos'] as $i => $pi) {
                if (!isset($pi['producto_id']) || !is_numeric($pi['producto_id'])) $errores[] = "El elemento productos[$i] debe incluir 'producto_id' numérico.";
                if (!isset($pi['cantidad']) || !is_numeric($pi['cantidad']) || (int)$pi['cantidad'] <= 0) $errores[] = "El elemento productos[$i] debe incluir 'cantidad' mayor a cero.";
            }
        }


        // Validar formato de las coordenadas si se proporcionan
        if (isset($data["coordenadas"]) && $data["coordenadas"] !== '') {
            $coords = explode(',', $data["coordenadas"]);
            if (count($coords) !== 2 || !is_numeric($coords[0]) || !is_numeric($coords[1])) {
                $errores[] = "El campo 'coordenadas' debe estar en el formato 'latitud,longitud'.";
            }
        }

        // Devolver errores si los hay
        if (!empty($errores)) {
            $msj = count($errores) === 1 ? $errores[0] : "Se encontraron " . count($errores) . " errores de validación.";
            return ["success" => false, "message" => $msj, "details" => $errores];
        }

        return ["success" => true];
    }



    /* ZONA DEL FRONT END */

    /**
     * Obtener listado de pedidos con información extendida para la vista.
     *
     * Retorna un array listo para renderizar en el frontend.
     * Si el usuario es Proveedor, solo retorna sus propios pedidos.
     * @return array
     */
    public function listarPedidosExtendidos()
    {
        // Delegate to query service
        return $this->queryService->listarExtendidos();
    }

    /**
     * Listar pedidos paginados (para API).
     * @param int $page Página actual (1-indexed)
     * @param int $limit Registros por página
     * @return array Estructura de paginación
     */
    public function listarPedidosPaginados($page = 1, $limit = 20)
    {
        $page = max(1, (int)$page);
        $limit = max(1, min(100, (int)$limit));
        $offset = ($page - 1) * $limit;

        $filtros = [
            'limit' => $limit,
            'offset' => $offset
        ];

        // Ownership Security Filters
        require_once __DIR__ . '/../utils/permissions.php';
        if (!isAdmin()) {
            $filtros['id_usuario_propietario'] = getCurrentUserId();
        }

        // Add support for filters from GET if needed
        if (isset($_GET['estado'])) $filtros['id_estado'] = (int)$_GET['estado'];
        if (isset($_GET['destinatario'])) $filtros['destinatario'] = $_GET['destinatario'];

        // Nuevos filtros
        if (isset($_GET['numero_orden'])) $filtros['numero_orden'] = $_GET['numero_orden'];
        if (isset($_GET['numero_cliente'])) $filtros['id_cliente'] = (int)$_GET['numero_cliente'];

        // Filtros adicionales soportados por el modelo
        if (isset($_GET['fecha_desde'])) $filtros['fecha_desde'] = $_GET['fecha_desde'];
        if (isset($_GET['fecha_hasta'])) $filtros['fecha_hasta'] = $_GET['fecha_hasta'];
        if (isset($_GET['id_proveedor'])) $filtros['id_proveedor'] = (int)$_GET['id_proveedor'];
        if (isset($_GET['id_vendedor'])) $filtros['id_vendedor'] = (int)$_GET['id_vendedor'];
        $data = PedidosModel::obtenerConFiltros($filtros);
        $total = PedidosModel::contarConFiltros($filtros);
        $totalPages = ceil($total / $limit);

        return [
            'data' => $data,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'total_pages' => (int)$totalPages
            ]
        ];
    }

    /**
     * Obtener un pedido por su id (uso en vistas y controladores internos).
     *
     * @param int $id_pedido
     * @return array|null
     */
    public function obtenerPedido($id_pedido)
    {
        // Delegate to query service
        return $this->queryService->obtenerPorId($id_pedido);
    }


    /**
     * Actualizar un pedido con datos proporcionados.
     *
     * @param array $data Campos a actualizar (debe incluir id y campos editables).
     * @return array Envelope con success/message
     */
    public function actualizarPedido($data)
    {
        try {
            $resultado = PedidosModel::actualizarPedido($data);
            if ($resultado) {
                // Notificación logística al actualizar datos del pedido
                $idPedido = (int)($data['id_pedido'] ?? 0);
                if ($idPedido > 0) {
                    LogisticaNotifHelper::notificarPedido($idPedido, LogisticaNotifHelper::ACCION_ACTUALIZADO);
                }
                return [
                    "success" => true,
                    "message" => "Pedido actualizado correctamente."
                ];
            } else {
                return [
                    "success" => false,
                    "message" => "No se realizaron cambios en el pedido."
                ];
            }
        } catch (InvalidArgumentException $e) {
            $decoded = json_decode($e->getMessage(), true);
            if (is_array($decoded)) {
                return [
                    "success" => false,
                    "message" => "VALIDATION_ERROR",
                    "fields"  => $decoded
                ];
            }
            return [
                "success" => false,
                "message" => $e->getMessage()
            ];
        } catch (Exception $e) {
            return [
                "success" => false,
                "message" => $e->getMessage()
            ];
        }
    }

    /**
     * Obtener lista de estados posibles de pedidos.
     * @return array
     */
    public function obtenerEstados()
    {
        return PedidosModel::obtenerEstados();
    }

    /**
     * Obtener la lista de vendedores/repartidores disponibles.
     * @return array
     */
    public function obtenerVendedores()
    {
        // "Usuario asignado" corresponde a Repartidor
        return PedidosModel::obtenerVendedores();
    }

    // Exponer explícitamente repartidores para mayor claridad en vistas
    /**
     * Alias explícito para obtener repartidores (útil en vistas).
     * @return array
     */
    public function obtenerRepartidores()
    {
        return PedidosModel::obtenerRepartidores();
    }

    /**
     * Obtener productos disponibles.
     * @return array
     */
    public function obtenerProductos()
    {
        return PedidosModel::obtenerProductos();
    }

    /**
     * Obtener proveedores registrados.
     * @return array
     */
    public function obtenerProveedores()
    {
        return PedidosModel::obtenerProveedores();
    }

    /**
     * Obtener clientes registrados.
     * @return array
     */
    public function obtenerClientes()
    {
        return PedidosModel::obtenerClientes();
    }

    /**
     * Obtener monedas existentes (incluye tasa_usd si aplica).
     * @return array
     */
    public function obtenerMonedas()
    {
        return PedidosModel::obtenerMonedas();
    }

    // Listado de pedidos asignados al usuario (seguimiento para repartidor)
    /**
     * Listar pedidos asignados a un usuario (repartidor).
     * @param int $userId
     * @return array
     */
    public function listarPedidosAsignados($userId)
    {
        if (!$userId || !is_numeric($userId)) return [];
        // Nota: por ahora usamos id_vendedor como asignación. Si se agrega id_repartidor,
        // actualizar a ese campo.
        return PedidosModel::listarPorUsuarioAsignado((int)$userId);
    }

    /**
     * Obtener configuración de CP para la vista (Performance Map)
     */
    public function obtenerConfiguracionCP($idPais)
    {
        if (!$idPais) return ['useCpMap' => false, 'total' => 0, 'map' => []];

        $total = CodigosPostalesModel::contarActivosPorPais($idPais);
        $useCpMap = ($total <= 800);
        $map = $useCpMap ? CodigosPostalesModel::obtenerMapaPorPais($idPais) : [];

        return [
            'useCpMap' => $useCpMap,
            'total' => $total,
            'map' => $map
        ];
    }

    /**
     * Obtener configuración global de CP para autocompletado universal (País -> Ubicación)
     */
    public function obtenerConfiguracionCPGlobal()
    {
        $total = CodigosPostalesModel::contarActivosGlobal();
        // Regla: <= 2000 para cargar mapa en vivo
        $useGlobalMap = ($total <= 2000);
        $map = $useGlobalMap ? CodigosPostalesModel::obtenerMapaGlobal() : [];

        return [
            'useGlobalMap' => $useGlobalMap,
            'total' => $total,
            'globalMap' => $map
        ];
    }

    /**
     * Obtener detalles de un pedido para la vista ver.php
     * Retorna un array con un solo elemento para compatibilidad con la vista
     * @param int $id_pedido
     * @return array
     */
    public function verPedido($id_pedido)
    {
        $pedido = $this->obtenerPedido($id_pedido);
        if (!$pedido) {
            return [];
        }
        // Retornar como array para compatibilidad con la vista que espera $detallesPedido[0]
        return [$pedido];
    }


    /**
     * Guardar pedido proveniente desde el formulario del frontend.
     *
     * Realiza validaciones server-side, logging en DEBUG y llama al modelo para
     * persistir. Devuelve envelope con success/message o hace redirect según contexto.
     *
     * @param array $data
     * @return array|void
     */
    /**
     * Si el cliente o proveedor tiene regla activa de MailAmericas El Salvador y `codigo_postal`
     * viene vacío, resuelve automáticamente `codigo_postal`, `postalCode`, `departmentName`,
     * `municipalitiesName` e `id_pais` desde `mailamericas_sv_cobertura`.
     */
    private function aplicarCoberturaMailAmericasSVFormulario(
        array &$target,
        ?int $idCliente,
        ?int $idProveedor,
        ?int $idDepartamento = null,
        ?int $idMunicipio = null,
        array $fallback = []
    ): void {
        if (!$idCliente && !$idProveedor) {
            return;
        }

        $cpActual = trim((string)($target['codigo_postal'] ?? $target['postalCode'] ?? ''));
        if ($cpActual !== '') {
            return;
        }

        require_once __DIR__ . '/../services/MailAmericasSVCatalogService.php';
        if (!MailAmericasSVCatalogService::tieneReglaActiva($idCliente, $idProveedor)) {
            return;
        }

        $depText = '';
        foreach (['departmentName', 'departamento'] as $k) {
            if (!empty($target[$k]) && !is_numeric($target[$k])) {
                $depText = trim((string)$target[$k]);
                break;
            }
        }
        if ($depText === '' && $idDepartamento) {
            require_once __DIR__ . '/../modelo/departamento.php';
            $depRow = DepartamentoModel::obtenerPorId($idDepartamento);
            if ($depRow && !empty($depRow['nombre'])) {
                $depText = trim((string)$depRow['nombre']);
            }
        }
        if ($depText === '' && !empty($fallback)) {
            $depText = trim((string)($fallback['departmentName'] ?? $fallback['departamento_nombre'] ?? ''));
        }

        $munText = '';
        foreach (['municipalitiesName', 'municipio'] as $k) {
            if (!empty($target[$k]) && !is_numeric($target[$k])) {
                $munText = trim((string)$target[$k]);
                break;
            }
        }
        if ($munText === '' && $idMunicipio) {
            require_once __DIR__ . '/../modelo/municipio.php';
            $munRow = MunicipioModel::obtenerPorId($idMunicipio);
            if ($munRow && !empty($munRow['nombre'])) {
                $munText = trim((string)$munRow['nombre']);
            }
        }
        if ($munText === '' && !empty($fallback)) {
            $munText = trim((string)($fallback['municipalitiesName'] ?? $fallback['municipio_nombre'] ?? $fallback['municipio'] ?? ''));
        }

        if ($munText === '') {
            return;
        }

        $geo = MailAmericasSVCatalogService::resolverUbicacion($depText, $munText);
        if (empty($geo['found'])) {
            return;
        }

        $target['codigo_postal'] = $geo['codigo_postal'];
        if (empty($target['postalCode'])) {
            $target['postalCode'] = $geo['codigo_postal'];
        }
        if (empty($target['departmentName'])) {
            $target['departmentName'] = $geo['departamento'];
        }
        if (empty($target['municipalitiesName'])) {
            $target['municipalitiesName'] = $geo['ciudad'];
        }
        if (empty($target['id_pais'])) {
            $paisSv = MailAmericasSVCatalogService::obtenerIdPaisElSalvador();
            if ($paisSv) {
                $target['id_pais'] = $paisSv;
            }
        }
    }

    public function guardarPedidoFormulario(array $data)
    {
        // CSRF Protection
        require_once __DIR__ . '/../utils/csrf.php';
        require_csrf_token($data['csrf_token'] ?? null);

        $errores = [];

        // Logging condicional (solo en modo DEBUG). Guardamos información
        // sanitizada para depuración local. DEBUG debe configurarse en
        // `config/config.php` y mantenerse en false en producción.
        if (defined('DEBUG') && DEBUG) {
            try {
                $logDir = __DIR__ . '/../logs';
                if (!is_dir($logDir)) @mkdir($logDir, 0755, true);

                // Sanitizar datos sensibles antes de escribir en disco
                $sanitized = $data;
                if (isset($sanitized['telefono'])) {
                    $tel = preg_replace('/\D+/', '', (string)$sanitized['telefono']);
                    $len = strlen($tel);
                    if ($len > 4) {
                        $sanitized['telefono'] = substr($tel, 0, 4) . str_repeat('*', $len - 4);
                    } else {
                        $sanitized['telefono'] = str_repeat('*', $len);
                    }
                }
                if (isset($sanitized['direccion'])) $sanitized['direccion'] = '[SANITIZED]';
                if (isset($sanitized['comentario'])) $sanitized['comentario'] = '[SANITIZED]';

                $dbg = '[' . date('c') . '] guardarPedidoFormulario DEBUG: ' . php_sapi_name() . "\n";
                $dbg .= json_encode($sanitized, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) . "\n";
                file_put_contents($logDir . '/pedido_debug.log', $dbg . "\n", FILE_APPEND | LOCK_EX);
            } catch (Exception $e) {
                // no interrumpir la ejecución por errores de logging
            }
        }


        $numeroOrden = trim($data['numero_orden'] ?? '');
        $destinatario = trim($data['destinatario'] ?? '');
        $telefono = preg_replace('/\s+/', '', (string)($data['telefono'] ?? ''));

        // Helper: parsear enteros positivos enviados como string o int.
        $parse_positive_int = function ($arr, $key) {
            if (!isset($arr[$key])) return null;
            $v = $arr[$key];
            if ($v === null || $v === '') return null;
            // Allow numeric strings like "3"
            if (is_numeric($v) && (int)$v >= 1) return (int)$v;
            return false;
        };


        $productoId = $parse_positive_int($data, 'producto_id');
        $cantidadProducto = $parse_positive_int($data, 'cantidad_producto');

        // FORZAR ESTADO INICIAL "EN BODEGA" (ID 1)
        // Regla de negocio estricta: todo pedido nuevo nace en bodega.
        $estado = 1;

        $vendedor = $parse_positive_int($data, 'vendedor');

        // Leer valores de los campos del formulario
        // NOTA: Los nombres en BD están invertidos históricamente:
        // - Rol ID 4 en BD se llama "Cliente" pero son PROVEEDORES de mensajería
        // - Rol ID 5 en BD se llama "Proveedor" pero son CLIENTES que solicitan envíos
        // Las etiquetas de la vista son correctas semánticamente, así que mapeamos directo
        $proveedor = $parse_positive_int($data, 'proveedor');
        $idCliente = $parse_positive_int($data, 'id_cliente');
        if (!$idCliente) $idCliente = $parse_positive_int($data, 'cliente');

        // Aplicar auto-asignación por defecto si no viene valor, pero permitir override
        require_once __DIR__ . '/../utils/permissions.php';

        $currentUserId = $_SESSION['user_id'];

        // 1. Validar ID Cliente (no-admin/no-vendedor siempre queda forzado a su propia cuenta)
        if (!canSelectAnyCliente()) {
            $idCliente = (int)getCurrentUserId();
            if ($idCliente <= 0 || !PedidosModel::esCliente($idCliente)) {
                $errores[] = "Tu cuenta no está habilitada para asignarse como Cliente en un pedido.";
            }
        } elseif ($idCliente) {
            if (!PedidosModel::esCliente($idCliente)) {
                $errores[] = "El usuario seleccionado como Cliente no tiene el rol adecuado.";
            }
        }

        // 2. Validar / resolver ID Proveedor según control de permisos
        $esAdminCreate          = isAdmin();
        $puedeSelProvCreate     = canSelectProveedor();
        $requireProveedorCreate = true;

        if ($esAdminCreate) {
            if ($proveedor) {
                if (!PedidosModel::esProveedor($proveedor)) {
                    $errores[] = "El usuario seleccionado como Proveedor no tiene el rol adecuado.";
                }
            }
        } elseif ($puedeSelProvCreate) {
            if ($proveedor) {
                if (!PedidosModel::esProveedor($proveedor)) {
                    $errores[] = "El usuario seleccionado como Proveedor no tiene el rol adecuado.";
                } elseif (!isProveedorAllowedForUser($proveedor)) {
                    $errores[] = "No tienes autorización para seleccionar ese proveedor.";
                }
            }
        } else {
            // Switch desactivado: ignorar cualquier valor enviado desde el cliente
            $fixedProvCreate = getFixedProveedorIdForUser();
            if ($fixedProvCreate !== null && $fixedProvCreate > 0 && PedidosModel::esProveedor($fixedProvCreate)) {
                $proveedor = $fixedProvCreate;
                $requireProveedorCreate = true;
            } else {
                $proveedor = null;
                $requireProveedorCreate = false;
            }
        }

        // Regla de Negocio: Cliente no puede ser Proveedor de su propio pedido (generalmente)
        // (Mantenemos esta validación lógica)
        if ($idCliente && $proveedor && $idCliente == $proveedor) {
            $errores[] = "El Cliente y el Proveedor no pueden ser el mismo usuario.";
        }

        $moneda = $parse_positive_int($data, 'moneda');

        $comentario = trim($data['comentario'] ?? '');
        $direccion = trim($data['direccion'] ?? '');

        // Coordenadas (opcionales ahora)
        $latitud = isset($data['latitud']) && $data['latitud'] !== '' ? (float)$data['latitud'] : null;
        $longitud = isset($data['longitud']) && $data['longitud'] !== '' ? (float)$data['longitud'] : null;

        // Geo IDs (opcionales)
        $idPais = $parse_positive_int($data, 'id_pais');
        $idDepartamento = $parse_positive_int($data, 'id_departamento');
        $idMunicipio = $parse_positive_int($data, 'id_municipio');
        $idBarrio = $parse_positive_int($data, 'id_barrio');

        $precioLocal = null;
        $precioUsdEntrada = null;

        // Nuevos campos de pricing de combo
        $precioTotalLocal = null;
        $precioTotalUsd = null;
        $tasaConversionUsd = null;
        $esCombo = false;

        // Precios legacy (opcionales, para compatibilidad)
        if (array_key_exists('precio_local', $data) && is_numeric($data['precio_local'])) {
            $precioLocal = (float)str_replace(',', '.', (string)$data['precio_local']);
        }
        if (array_key_exists('precio_usd', $data) && is_numeric($data['precio_usd'])) {
            $precioUsdEntrada = (float)str_replace(',', '.', (string)$data['precio_usd']);
        }

        // Nuevos campos de combo pricing
        if (array_key_exists('precio_total_local', $data) && is_numeric($data['precio_total_local'])) {
            $precioTotalLocal = (float)str_replace(',', '.', (string)$data['precio_total_local']);
        }
        if (array_key_exists('precio_total_usd', $data) && is_numeric($data['precio_total_usd'])) {
            $precioTotalUsd = (float)str_replace(',', '.', (string)$data['precio_total_usd']);
        }
        if (isset($data['tasa_conversion_usd']) && $data['tasa_conversion_usd'] !== '') {
            $tasaConversionUsd = (float)str_replace(',', '.', (string)$data['tasa_conversion_usd']);
        }
        if (isset($data['es_combo'])) {
            $esCombo = (bool)$data['es_combo'];
        }

        // Support multiple products from the form: productos is an array of { producto_id, cantidad }
        $items = [];
        if (isset($data['productos']) && is_array($data['productos']) && count($data['productos']) > 0) {
            foreach ($data['productos'] as $i => $it) {
                $pid = $it['producto_id'] ?? null;
                $qty = $it['cantidad'] ?? null;
                if (!is_numeric($pid) || !is_numeric($qty) || (int)$qty <= 0) continue;
                $items[] = [
                    'id_producto' => (int)$pid,
                    'cantidad' => (int)$qty,
                    'cantidad_devuelta' => 0,
                ];
            }
        }

        // Fallback or Legacy: if no items found in 'productos', try single fields
        if (empty($items)) {
            $productoId = $parse_positive_int($data, 'producto_id');
            $cantidadProducto = $parse_positive_int($data, 'cantidad_producto');
            if ($productoId && $cantidadProducto) {
                $items = [[
                    'id_producto' => (int)$productoId,
                    'cantidad' => (int)$cantidadProducto,
                    'cantidad_devuelta' => 0,
                ]];
            }
        }

        // Validaciones de campos REQUERIDOS
        if ($numeroOrden === '') {
            $errores[] = 'El número de orden es obligatorio.';
        } else {
            // Asegurar que sea un entero positivo (la columna en BD espera un entero)
            if (!preg_match('/^\d+$/', (string)$numeroOrden) || (int)$numeroOrden < 1) {
                $errores[] = 'El número de orden debe ser un entero positivo.';
            }
        }

        if (empty($items)) {
            $errores[] = 'El pedido debe incluir al menos un producto válido (ya sea por lista o campos individuales).';
        }

        // Estado y vendedor ahora son opcionales
        if ($requireProveedorCreate && ($proveedor === null || $proveedor === false)) {
            $errores[] = 'Selecciona un proveedor válido.';
        }
        if ($moneda === null || $moneda === false) {
            $errores[] = 'Selecciona una moneda válida.';
        }

        if (empty($errores) && PedidosModel::existeNumeroOrden((int)$numeroOrden)) {
            $errores[] = 'El número de orden ya existe en la base de datos.';
        }

        // Validación server-side de stock: iterar sobre $items ya procesados
        foreach ($items as $item) {
            $pid = (int)$item['id_producto'];
            $qty = (int)$item['cantidad'];
            try {
                $stockDisponible = ProductoModel::obtenerStockTotal($pid);
                if ($stockDisponible !== null && $stockDisponible >= 0) {
                    if ($stockDisponible > 0 && $qty > $stockDisponible) {
                        $errores[] = 'La cantidad solicitada para el producto ID ' . $pid . ' supera el stock disponible (' . $stockDisponible . ').';
                    }
                }
            } catch (Exception $e) {
                // no interrumpir el flujo, pero loguear
                error_log('Error comprobando stock del producto: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            }
        }



        $monedaSeleccionada = null;
        if (is_int($moneda)) {
            $monedaSeleccionada = PedidosModel::obtenerMonedaPorId($moneda);
            if (!$monedaSeleccionada) {
                $errores[] = 'No fue posible encontrar la moneda seleccionada.';
            }
        }

        if (!empty($errores)) {
            error_log("guardarPedidoFormulario ERRORES VALIDACION: " . implode(' ', $errores));
            return [
                'success' => false,
                'message' => implode(' ', $errores)
            ];
        }

        $precioUsd = null;
        if ($monedaSeleccionada) {
            $tasa = (float)($monedaSeleccionada['tasa_usd'] ?? 0.0);
            if (($precioLocal !== null || $precioUsdEntrada !== null) && $tasa <= 0) {
                $errores[] = 'La tasa de cambio para la moneda seleccionada no es válida.';
            } else {
                if ($precioLocal !== null && $tasa > 0) {
                    $precioUsd = round($precioLocal * $tasa, 2);
                } elseif ($precioUsdEntrada !== null && $tasa > 0) {
                    $precioUsd = round($precioUsdEntrada, 2);
                    $precioLocal = round($precioUsdEntrada / $tasa, 2);
                }
            }
        } elseif ($precioUsdEntrada !== null) {
            $precioUsd = round($precioUsdEntrada, 2);
        }

        if (!empty($errores)) {
            error_log("guardarPedidoFormulario ERRORES VALIDACION: " . implode(' ', $errores));
            return [
                'success' => false,
                'message' => implode(' ', $errores)
            ];
        }

        $payload = [
            'numero_orden' => (int)$numeroOrden,
            'destinatario' => $destinatario,
            'telefono' => $telefono,
            'direccion' => $direccion,
            'comentario' => $comentario !== '' ? $comentario : null,
            // IMPORTANTE: Al crear siempre se fuerza estado=1 (En Bodega) para que
            // PedidoService::aplicarStockPorEstado() ejecute la reserva de stock.
            // Si se crea con estado 2+, la salida física nunca se registra. Ver fix 2026-07-04.
            'estado' => 1,
            'vendedor' => is_int($vendedor) ? (int)$vendedor : null,
            'proveedor' => is_int($proveedor) ? (int)$proveedor : null,
            'id_cliente' => is_int($idCliente) ? (int)$idCliente : null,
            'moneda' => is_int($moneda) ? (int)$moneda : null,
            'latitud' => (float)$latitud,
            'longitud' => (float)$longitud,
            'id_pais' => isset($data['id_pais']) ? $data['id_pais'] : ($data['pais'] ?? null),
            'id_departamento' => isset($data['id_departamento']) ? $data['id_departamento'] : ($data['departamento'] ?? null),
            'id_municipio' => isset($data['id_municipio']) ? $data['id_municipio'] : ($data['municipio'] ?? null),
            'id_barrio' => isset($data['id_barrio']) ? $data['id_barrio'] : ($data['barrio'] ?? null),
            'codigo_postal' => $data['codigo_postal'] ?? null,
            'fecha_entrega' => !empty($data['fecha_entrega']) ? $data['fecha_entrega'] : null,
            'municipio' => $data['municipio'] ?? null,
            'barrio' => $data['barrio'] ?? null,
            'zona' => $data['zona'] ?? null,
            'precio_local' => $precioLocal,
            'precio_usd' => $precioUsd,
            // Nuevos campos de combo pricing
            'precio_total_local' => $precioTotalLocal,
            'precio_total_usd' => $precioTotalUsd,
            'tasa_conversion_usd' => $tasaConversionUsd,
            'es_combo' => $esCombo ? 1 : 0,
            'id_codigo_postal' => null, // Se resolverá abajo
            // Campos de forwarding LogisPro / dirección enriquecida
            'municipalitiesName' => $data['municipalitiesName'] ?? null,
            'departmentName'     => $data['departmentName'] ?? null,
            'Location'           => $data['Location'] ?? null,
            'betweenStreets'     => $data['betweenStreets'] ?? null,
            'postalCode'         => isset($data['postalCode']) && trim((string)$data['postalCode']) !== '' ? trim((string)$data['postalCode']) : null,
            // Courier Service
            'courier_service'    => !empty($data['courier_service']) ? trim($data['courier_service']) : null,
        ];

        // 2b. Si aplica regla activa de MailAmericas El Salvador y viene vacío codigo_postal,
        //     resolverlo automáticamente desde mailamericas_sv_cobertura.
        $this->aplicarCoberturaMailAmericasSVFormulario(
            $payload,
            is_int($idCliente) ? $idCliente : null,
            is_int($proveedor) ? $proveedor : null,
            is_int($idDepartamento) ? $idDepartamento : null,
            is_int($idMunicipio) ? $idMunicipio : null
        );
        if (!empty($payload['id_pais']) && empty($idPais)) {
            $idPais = (int)$payload['id_pais'];
        }

        // 3. Resolver Homologación de Código Postal
        $cpVal = $payload['codigo_postal'] ?? null;
        // Si no hay id_pais, inferirlo de forma segura (sin asumir El Salvador para USD)
        if (!$idPais) {
            $paisDerivado = AddressService::inferirIdPais([
                'id_municipio'    => is_numeric($idMunicipio) ? (int)$idMunicipio : null,
                'id_departamento' => is_numeric($idDepartamento) ? (int)$idDepartamento : null,
                'codigo_postal'   => $cpVal,
                'id_proveedor'    => is_numeric($proveedor) ? (int)$proveedor : null,
                'id_cliente'      => is_numeric($idCliente) ? (int)$idCliente : null,
                'id_moneda'       => is_numeric($moneda) ? (int)$moneda : null,
            ]);
            if ($paisDerivado) {
                $idPais = $paisDerivado;
                $payload['id_pais'] = $paisDerivado;
            }
        }
        if ($idPais && $cpVal) {
            $cp_norm = AddressService::normalizarCP($cpVal, $idPais);
            $payload['codigo_postal'] = $cp_norm; // Guardar normalizado

            $homologacion = AddressService::resolverHomologacion($idPais, $cp_norm, [
                'id_departamento' => $idDepartamento,
                'id_municipio' => $idMunicipio,
                'id_barrio' => $idBarrio,
                'nombre_localidad' => $data['municipio'] ?? null
            ]);

            if ($homologacion) {
                $payload['id_codigo_postal'] = $homologacion['id'];

                // Si la homologación tiene ubicación completa, SOBRESCRIBIR para integridad
                if (!empty($homologacion['id_departamento']) && !empty($homologacion['id_municipio'])) {
                    $payload['id_departamento'] = (int)$homologacion['id_departamento'];
                    $payload['id_municipio'] = (int)$homologacion['id_municipio'];
                    if (!empty($homologacion['id_barrio'])) {
                        $payload['id_barrio'] = (int)$homologacion['id_barrio'];
                    }
                }
            }
        }


        // 4. Resolver Recolección (Origen) si fue habilitada o enviada
        if (!empty($data['habilitar_recoleccion']) || !empty($data['recoleccion_direccion']) || !empty($data['recoleccion_id_pais'])) {
            $recData = [
                'id_pais' => !empty($data['recoleccion_id_pais']) ? (int)$data['recoleccion_id_pais'] : null,
                'id_departamento' => !empty($data['recoleccion_id_departamento']) ? (int)$data['recoleccion_id_departamento'] : null,
                'id_municipio' => !empty($data['recoleccion_id_municipio']) ? (int)$data['recoleccion_id_municipio'] : null,
                'direccion' => isset($data['recoleccion_direccion']) ? trim((string)$data['recoleccion_direccion']) : '',
                'contacto' => isset($data['recoleccion_contacto']) ? trim((string)$data['recoleccion_contacto']) : '',
                'telefono' => isset($data['recoleccion_telefono']) ? trim((string)$data['recoleccion_telefono']) : '',
                'referencia' => isset($data['recoleccion_referencia']) ? trim((string)$data['recoleccion_referencia']) : '',
            ];

            require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
            $recoleccionService = new PedidoRecoleccionService();
            $erroresRec = $recoleccionService->validar($recData, false);
            if (!empty($erroresRec)) {
                return [
                    'success' => false,
                    'message' => 'Error en datos de recolección: ' . implode(', ', array_values($erroresRec))
                ];
            }
            $payload['recoleccion'] = $recData;
        }

        try {
            $nuevoId = PedidosModel::crearPedidoConProductos($payload, $items);
            error_log("guardarPedidoFormulario EXITO. Nuevo ID: " . $nuevoId);

            // Notificación logística
            if ($nuevoId) {
                LogisticaNotifHelper::notificarPedido($nuevoId, LogisticaNotifHelper::ACCION_CREADO);
            }

            // Forwarding a proveedores externos (best-effort, no bloquea la respuesta).
            // Se dispara si FORWARDING_ENABLED = true y el cliente tiene una regla activa.
            if ($nuevoId && defined('FORWARDING_ENABLED') && FORWARDING_ENABLED) {
                try {
                    require_once __DIR__ . '/../services/ForwardingService.php';
                    $fwdClienteId = (int)($payload['id_cliente'] ?? 0);
                    ForwardingService::evaluarYReenviar($nuevoId, $fwdClienteId);
                } catch (Exception $fwdEx) {
                    // Solo loguear — el pedido ya fue creado correctamente
                    error_log("Forwarding error (formulario) pedido $nuevoId: " . $fwdEx->getMessage());
                }
            }

            return [
                'success' => true,
                'message' => 'Pedido guardado correctamente.',
                'id' => $nuevoId
            ];
        } catch (Exception $e) {
            error_log("guardarPedidoFormulario EXCEPTION: " . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Error al guardar el pedido: ' . $e->getMessage()
            ];
        }
    }


    /**
     * Guardar edición de un pedido (uso desde formularios/AJAX).
     *
     * Si la petición es AJAX devuelve JSON. Si no, redirige a la lista con flash.
     * @param array $data
     * @return void
     */
    public function guardarEdicion($data)
    {
        // CSRF Protection
        require_once __DIR__ . '/../utils/csrf.php';
        require_csrf_token($data['csrf_token'] ?? null);

        // Soporte para peticiones AJAX: si el header X-Requested-With == XMLHttpRequest
        // o el cliente solicita JSON por Accept, devolvemos JSON en lugar de hacer
        // redirect + set_flash. Esto facilita que el frontend maneje la respuesta
        // y muestre SweetAlert
        // DEBUG: Log controller entry
        file_put_contents(__DIR__ . '/../debug_dump.txt', date('Y-m-d H:i:s') . " - guardarEdicion POST: " . print_r($data, true) . "\n", FILE_APPEND);


        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

        // Helper to persist the submitted edit data in session for non-AJAX redirects
        $persistOldEdit = function ($d) {
            try {
                require_once __DIR__ . '/../utils/session.php';
                start_secure_session();
                $id = isset($d['id_pedido']) ? (int)$d['id_pedido'] : 'new';
                $_SESSION['old_pedido_edit_' . $id] = $d;
            } catch (Exception $e) {
                // ignore session persistence errors
            }
        };

        // Start output buffering to catch any spurious output (warnings, notices)
        ob_start();

        // Helper to send JSON response cleanly
        $sendJson = function ($data, $code = 200) {
            // Discard any previous output
            $buffered = ob_get_clean();
            if (!empty($buffered) && defined('DEBUG') && DEBUG) {
                // Log the spurious output for debugging
                error_log("Spurious output in guardarEdicion: " . $buffered);
            }
            header('Content-Type: application/json', true, $code);
            echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        };

        try {
            // Validaciones mínimas
            if (!isset($data['id_pedido']) || !is_numeric($data['id_pedido'])) {
                $resp = ['success' => false, 'message' => 'ID de pedido inválido.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/listar');
                exit;
            }

            // [SECURITY] Validar permisos de edición
            require_once __DIR__ . '/../utils/session.php';
            require_once __DIR__ . '/../utils/permissions.php';
            start_secure_session();

            $sessionUserId = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
            $isAdminUser = isSuperAdmin();
            $rolesNombres = $_SESSION['roles_nombres'] ?? [];
            $sessionRol = (int)($_SESSION['rol'] ?? 0);
            $isClientAccount = !$isAdminUser && !isVendedor() && (
                in_array('Cliente', $rolesNombres, true) ||
                in_array('cliente', $rolesNombres, true) ||
                $sessionRol === 4
            );

            $checkPerms = $this->apiController->validarPermisosEdicion(
                (int)$data['id_pedido'],
                $sessionUserId,
                $isAdminUser ? 1 : $sessionRol,
                [] // Para clientes se aplica whitelist estricta abajo
            );

            if (!$checkPerms['permitido']) {
                $resp = ['success' => false, 'message' => $checkPerms['mensaje']];
                if ($isAjax) {
                    $sendJson($resp, (int)($checkPerms['code'] ?? 403));
                }
                $persistOldEdit($data);
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido']);
                exit;
            }

            if ($isClientAccount) {
                $allowedWebKeys = [
                    'id_pedido', 'csrf_token', 'destinatario', 'telefono', 'correo',
                    'direccion', 'comentario', 'zona', 'codigo_postal', 'postalCode',
                    'id_codigo_postal', 'id_pais', 'id_departamento', 'id_municipio',
                    'id_barrio', 'departmentName', 'municipalitiesName', 'Location',
                    'betweenStreets', 'code_city', 'latitud', 'longitud', 'fecha_entrega',
                    'peso', 'unidad_peso', 'bultos', 'observaciones_combo',
                    'recoleccion_presente', 'habilitar_recoleccion', 'recoleccion_id_pais',
                    'recoleccion_id_departamento', 'recoleccion_id_municipio',
                    'recoleccion_direccion', 'recoleccion_contacto',
                    'recoleccion_telefono', 'recoleccion_referencia',
                ];
                if (canSelectProveedor($sessionUserId)) {
                    $allowedWebKeys[] = 'proveedor';
                    $allowedWebKeys[] = 'id_proveedor';
                }
                $data = array_intersect_key($data, array_flip($allowedWebKeys));
            }

            // DEBUG: Log POST data specifically for persistence debugging
            if (defined('DEBUG') && DEBUG) {
                file_put_contents(__DIR__ . '/../logs/debug_pedido.log', date('Y-m-d H:i:s') . " - ID: {$data['id_pedido']} - DATA: " . json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
            }

            if ($isClientAccount) {
                $latVal = $data['latitud'] ?? '';
                $lngVal = $data['longitud'] ?? '';
                if (($latVal === '' || $latVal === null) && ($lngVal === '' || $lngVal === null)) {
                    unset($data['latitud'], $data['longitud']);
                } elseif (!is_numeric($latVal) || !is_numeric($lngVal)) {
                    $resp = ['success' => false, 'message' => 'Las coordenadas no tienen un formato válido.'];
                    if ($isAjax) {
                        $sendJson($resp, 422);
                    }
                    $persistOldEdit($data);
                    set_flash('error', $resp['message']);
                    header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorLatLong');
                    exit;
                }
            } else {
                if (!is_numeric($data['latitud']) || !is_numeric($data['longitud'])) {
                    $resp = ['success' => false, 'message' => 'Las coordenadas no tienen un formato válido.'];
                    if ($isAjax) {
                        $sendJson($resp);
                    }
                    $persistOldEdit($data);
                    require_once __DIR__ . '/../utils/session.php';
                    set_flash('error', $resp['message']);
                    header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorLatLong');
                    exit;
                }
            }

            // Validación básica para cantidad y precio (si vienen)
            if (isset($data['cantidad_producto']) && $data['cantidad_producto'] !== '' && !is_numeric($data['cantidad_producto'])) {
                $resp = ['success' => false, 'message' => 'La cantidad debe ser un número.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorCantidad');
                exit;
            }

            // Validaciones de precios legacy
            if (isset($data['precio_local']) && $data['precio_local'] !== '' && !is_numeric($data['precio_local'])) {
                $resp = ['success' => false, 'message' => 'El precio local debe ser un valor numérico.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorPrecio');
                exit;
            }

            // Validaciones de nuevos campos de combo pricing
            if (isset($data['precio_total_local']) && $data['precio_total_local'] !== '' && !is_numeric($data['precio_total_local'])) {
                $resp = ['success' => false, 'message' => 'El precio total local debe ser un valor numérico.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorPrecioTotalLocal');
                exit;
            }
            if (isset($data['precio_total_usd']) && $data['precio_total_usd'] !== '' && !is_numeric($data['precio_total_usd'])) {
                $resp = ['success' => false, 'message' => 'El precio total USD debe ser un valor numérico.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorPrecioTotalUsd');
                exit;
            }
            if (isset($data['tasa_conversion_usd']) && $data['tasa_conversion_usd'] !== '' && !is_numeric($data['tasa_conversion_usd'])) {
                $resp = ['success' => false, 'message' => 'La tasa de conversión debe ser un valor numérico.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/errorTasaConversion');
                exit;
            }

            // Asegurar que es_combo se actualice correctamente (si no está en POST es 0)
            // Esto es necesario para permitir desmarcar el checkbox (nunca sobreescribir en modo cliente)
            if (!$isClientAccount) {
                $data['es_combo'] = isset($data['es_combo']) ? 1 : 0;
            }

            // Leer estado previo del pedido (para MailAmericas SV y detección diferida de code_city)
            $pedidoAntes   = null;
            $codeCityAntes = '';
            try {
                require_once __DIR__ . '/../modelo/pedido.php';
                $pedidoAntes   = PedidosModel::obtenerPedidoPorId((int)$data['id_pedido']);
                $codeCityAntes = trim((string)($pedidoAntes['code_city'] ?? ''));
                if ($codeCityAntes === '0') {
                    $codeCityAntes = '';
                }
            } catch (Throwable $e) {
                // Silently continue — no bloquear la edición por esto
            }

            // Control de selección y autorización de proveedor en edición
            if (!canSelectAnyCliente()) {
                unset($data['id_cliente'], $data['cliente']);
            }
            if (!$isAdminUser) {
                $hasProvSubmitted = (isset($data['id_proveedor']) && $data['id_proveedor'] !== '') ||
                                    (isset($data['proveedor']) && $data['proveedor'] !== '');
                $submittedProv = !empty($data['id_proveedor'])
                    ? (int)$data['id_proveedor']
                    : (!empty($data['proveedor']) ? (int)$data['proveedor'] : 0);
                $prevProv = (int)($pedidoAntes['id_proveedor'] ?? 0);

                if (!canSelectProveedor($sessionUserId)) {
                    unset($data['proveedor'], $data['id_proveedor']);
                } elseif ($hasProvSubmitted && $submittedProv > 0 && $submittedProv !== $prevProv) {
                    if (!isProveedorAllowedForUser($submittedProv, $sessionUserId) || !PedidosModel::esProveedor($submittedProv)) {
                        $resp = ['success' => false, 'message' => 'No tienes autorización para asignar el proveedor seleccionado.'];
                        if ($isAjax) {
                            $sendJson($resp, 403);
                        }
                        $persistOldEdit($data);
                        set_flash('error', $resp['message']);
                        header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido']);
                        exit;
                    }
                } elseif (!$hasProvSubmitted) {
                    unset($data['proveedor'], $data['id_proveedor']);
                }
            }

            // Si aplica regla activa de MailAmericas SV y codigo_postal viene vacío, resolverlo automáticamente
            $idClienteEdit = !empty($data['id_cliente'])
                ? (int)$data['id_cliente']
                : (!empty($data['cliente']) ? (int)$data['cliente'] : (int)($pedidoAntes['id_cliente'] ?? 0));
            $idProveedorEdit = !empty($data['id_proveedor'])
                ? (int)$data['id_proveedor']
                : (!empty($data['proveedor']) ? (int)$data['proveedor'] : (int)($pedidoAntes['id_proveedor'] ?? 0));
            $idDeptoEdit = !empty($data['id_departamento']) && is_numeric($data['id_departamento'])
                ? (int)$data['id_departamento']
                : (!empty($pedidoAntes['id_departamento']) ? (int)$pedidoAntes['id_departamento'] : null);
            $idMuniEdit = !empty($data['id_municipio']) && is_numeric($data['id_municipio'])
                ? (int)$data['id_municipio']
                : (!empty($pedidoAntes['id_municipio']) ? (int)$pedidoAntes['id_municipio'] : null);

            $this->aplicarCoberturaMailAmericasSVFormulario(
                $data,
                $idClienteEdit > 0 ? $idClienteEdit : null,
                $idProveedorEdit > 0 ? $idProveedorEdit : null,
                $idDeptoEdit,
                $idMuniEdit,
                is_array($pedidoAntes) ? $pedidoAntes : []
            );

            // Normalizar code_city (sin prefijo de país; '0' equivale a vacío)
            if (isset($data['code_city'])) {
                $data['code_city'] = trim((string)$data['code_city']);
                if ($data['code_city'] === '0') {
                    $data['code_city'] = '';
                }
            }

            // Respaldo seguro para HL Express: si code_city está vacío y se ingresó un código numérico
            // de ciudad (7-10 dígitos, ej. 100075966) en codigo_postal, copiarlo crudo ANTES de
            // AddressService::normalizarCP() para que no reciba prefijo de país.
            $cpRawAntesNorm = trim((string)($data['codigo_postal'] ?? ''));
            if (
                ($data['code_city'] ?? '') === '' &&
                $codeCityAntes === '' &&
                preg_match('/^\d{7,10}$/', $cpRawAntesNorm)
            ) {
                $aplicaHLEdit = false;
                $courierEditCheck = (string)($data['courier_service'] ?? ($pedidoAntes['courier_service'] ?? ''));
                if (
                    (stripos($courierEditCheck, 'hl') !== false && stripos($courierEditCheck, 'express') !== false) ||
                    stripos($courierEditCheck, 'hlexpress') !== false
                ) {
                    $aplicaHLEdit = true;
                } else {
                    try {
                        $dbHlCheck = (new Conexion())->conectar();
                        $stHlCheck = $dbHlCheck->prepare("
                            SELECT 1 FROM (
                                SELECT 1
                                FROM forwarding_rules r
                                INNER JOIN forwarding_providers p ON p.id = r.id_provider
                                WHERE p.slug = 'hlexpress'
                                  AND p.activo = 1
                                  AND r.activo = 1
                                  AND r.id_cliente = :cid

                                UNION

                                SELECT 1
                                FROM forwarding_log fl
                                INNER JOIN forwarding_providers p2 ON p2.id = fl.id_provider
                                WHERE p2.slug = 'hlexpress'
                                  AND fl.id_pedido = :pid
                                LIMIT 1
                            ) sub
                            LIMIT 1
                        ");
                        $stHlCheck->execute([
                            ':cid' => $idClienteEdit,
                            ':pid' => (int)$data['id_pedido'],
                        ]);
                        $aplicaHLEdit = (bool)$stHlCheck->fetchColumn();
                    } catch (Throwable $eHlCheck) {
                        // Silently continue
                    }
                }
                if ($aplicaHLEdit) {
                    $data['code_city'] = $cpRawAntesNorm;
                }
            }

            // Integrar Homologación de Código Postal
            $cpVal = $data['codigo_postal'] ?? null;
            $idPais = $data['id_pais'] ?? null;
            // Si no hay id_pais, inferirlo de forma segura (sin asumir El Salvador para USD)
            if (!$idPais) {
                $paisDerivado = AddressService::inferirIdPais([
                    'id_municipio'    => $idMuniEdit,
                    'id_departamento' => $idDeptoEdit,
                    'codigo_postal'   => $cpVal,
                    'id_proveedor'    => $idProveedorEdit > 0 ? $idProveedorEdit : null,
                    'id_cliente'      => $idClienteEdit > 0 ? $idClienteEdit : null,
                    'id_moneda'       => !empty($data['moneda']) ? (int)$data['moneda'] : (!empty($pedidoAntes['id_moneda']) ? (int)$pedidoAntes['id_moneda'] : null),
                ]);
                if ($paisDerivado) {
                    $idPais = $paisDerivado;
                    $data['id_pais'] = $paisDerivado;
                }
            }
            if ($idPais && $cpVal) {
                $cp_norm = AddressService::normalizarCP($cpVal, $idPais);
                $data['codigo_postal'] = $cp_norm;

                $homologacion = AddressService::resolverHomologacion($idPais, $cp_norm, [
                    'id_departamento' => $data['id_departamento'] ?? null,
                    'id_municipio' => $data['id_municipio'] ?? null,
                    'id_barrio' => $data['id_barrio'] ?? null,
                    'nombre_localidad' => $data['municipio'] ?? null
                ]);

                if ($homologacion) {
                    $data['id_codigo_postal'] = $homologacion['id'];

                    // Si tiene ubicación completa, sobrescribir para integridad
                    if (!empty($homologacion['id_departamento']) && !empty($homologacion['id_municipio'])) {
                        $data['id_departamento'] = (int)$homologacion['id_departamento'];
                        $data['id_municipio'] = (int)$homologacion['id_municipio'];
                        if (!empty($homologacion['id_barrio'])) {
                            $data['id_barrio'] = (int)$homologacion['id_barrio'];
                        }
                    }
                }
            }

            // Manejo de recolección en edición
            if (isset($data['recoleccion_presente'])) {
                if (!empty($data['habilitar_recoleccion'])) {
                    $recData = [
                        'id_pais' => !empty($data['recoleccion_id_pais']) ? (int)$data['recoleccion_id_pais'] : null,
                        'id_departamento' => !empty($data['recoleccion_id_departamento']) ? (int)$data['recoleccion_id_departamento'] : null,
                        'id_municipio' => !empty($data['recoleccion_id_municipio']) ? (int)$data['recoleccion_id_municipio'] : null,
                        'direccion' => isset($data['recoleccion_direccion']) ? trim((string)$data['recoleccion_direccion']) : '',
                        'contacto' => isset($data['recoleccion_contacto']) ? trim((string)$data['recoleccion_contacto']) : '',
                        'telefono' => isset($data['recoleccion_telefono']) ? trim((string)$data['recoleccion_telefono']) : '',
                        'referencia' => isset($data['recoleccion_referencia']) ? trim((string)$data['recoleccion_referencia']) : '',
                    ];

                    require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
                    $recoleccionService = new PedidoRecoleccionService();
                    $erroresRec = $recoleccionService->validar($recData, false);
                    if (!empty($erroresRec)) {
                        $msgRec = 'Error en recolección: ' . implode(', ', array_values($erroresRec));
                        if ($isAjax) {
                            $sendJson(['success' => false, 'message' => $msgRec, 'errors' => $erroresRec], 422);
                        }
                        $persistOldEdit($data);
                        require_once __DIR__ . '/../utils/session.php';
                        set_flash('error', $msgRec);
                        header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido']);
                        exit;
                    }
                    $data['recoleccion'] = $recData;
                } else {
                    // Desmarcado explícitamente: retirar la recolección
                    $data['recoleccion'] = null;
                }
            }

            // Llama al modelo para actualizar el pedido
            $resultado = PedidosModel::actualizarPedido($data);

            // TRIGGER FORWARDING DIFERIDO: si code_city tiene valor válido y cambió, disparar evaluación de envío a HL Express
            if ($resultado && defined('FORWARDING_ENABLED') && FORWARDING_ENABLED) {
                $codeCityNuevo = trim((string)($data['code_city'] ?? ''));
                if ($codeCityNuevo === '0') {
                    $codeCityNuevo = '';
                }
                if ($codeCityNuevo !== '' && $codeCityNuevo !== $codeCityAntes) {
                    try {
                        require_once __DIR__ . '/../services/ForwardingService.php';
                        require_once __DIR__ . '/../modelo/forwarding.php';
                        $fwdClienteId = $idClienteEdit > 0 ? $idClienteEdit : (int)($pedidoAntes['id_cliente'] ?? 0);
                        if ($fwdClienteId > 0) {
                            error_log("guardarEdicion: disparando forwarding diferido (code_city asignado/actualizado) para pedido {$data['id_pedido']}.");
                            ForwardingService::evaluarYReenviar((int)$data['id_pedido'], $fwdClienteId);
                        }
                    } catch (Exception $fwdEx) {
                        // Solo loguear — la edición ya fue guardada correctamente
                        error_log("Forwarding diferido (code_city) pedido {$data['id_pedido']}: " . $fwdEx->getMessage());
                    }
                }
            }

            if ($resultado) {
                $resp = ['success' => true, 'message' => 'Pedido actualizado correctamente.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                require_once __DIR__ . '/../utils/session.php';
                set_flash('success', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido']);
                exit;
            } else {
                $resp = ['success' => false, 'message' => 'No se realizaron cambios en el pedido.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                // persist submitted edit payload so the edit page can repopulate fields
                $persistOldEdit($data);
                require_once __DIR__ . '/../utils/session.php';
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/editar/' . $data['id_pedido'] . '/error');
                exit;
            }
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            if ($isAjax) {
                $sendJson(['success' => false, 'message' => $msg], 422);
            }
            $persistOldEdit($data);
            require_once __DIR__ . '/../utils/session.php';
            set_flash('error', $msg);
            header('Location: ' . RUTA_URL . 'pedidos/editar/' . ($data['id_pedido'] ?? ''));
            exit;
        } catch (Throwable $e) {
            $msg = 'Error interno: ' . $e->getMessage();
            if ($isAjax) {
                $sendJson(['success' => false, 'message' => $msg], 500);
            }
            // persist submitted edit payload before redirecting back
            $persistOldEdit($data);
            header('Location: ' . RUTA_URL . 'pedidos/editar/' . ($data['id_pedido'] ?? '') . '/error' . urlencode($e->getMessage()));
        }
        exit;
    }
    
    /* cambiar estados en los datatable */
    /**
     * Actualizar el estado de un pedido vía AJAX.
     *
     * Seguridad: sólo usuarios autenticados con permisos pueden modificar.
     * Responde siempre JSON con ['success'=>bool,'message'=>string].
     *
     * @param array $datos Contiene id_pedido y estado
     * @return void (imprime JSON y hace exit)
     */
    public static function actualizarEstadoAjax($datos)
    {
        // Seguridad: sólo usuarios autenticados pueden cambiar estados
        require_once __DIR__ . '/../utils/session.php';
        start_secure_session();

        // Detectar si la petición viene por AJAX (fetch/XHR)
        $isAjaxRequest = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

        // Si no hay sesión activa, devolver JSON 401 para AJAX en lugar de redirigir.
        if (empty($_SESSION['registrado'])) {
            if ($isAjaxRequest) {
                header('Content-Type: application/json', true, 401);
                echo json_encode(["success" => false, "message" => "No autenticado. Inicia sesión e intenta de nuevo."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }
            // Para peticiones normales, mantener el comportamiento histórico
            require_login();
        }

        $id_pedido = intval($datos["id_pedido"] ?? 0);
        $nuevo_estado = intval($datos["estado"] ?? 0);
        $observaciones = $datos["observaciones"] ?? null;
        // fecha_entrega solo aplica cuando el estado es Reprogramado (4)
        $fecha_entrega_raw = trim($datos["fecha_entrega"] ?? '');
        $fecha_entrega = null;
        if ($nuevo_estado === 4 && $fecha_entrega_raw !== '') {
            // Aceptar formato Y-m-d o d/m/Y y normalizar a Y-m-d
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_entrega_raw)) {
                $fecha_entrega = $fecha_entrega_raw;
            } elseif (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $fecha_entrega_raw)) {
                $fecha_entrega = implode('-', array_reverse(explode('/', $fecha_entrega_raw)));
            }
        }

        header('Content-Type: application/json');

        if ($id_pedido <= 0 || $nuevo_estado <= 0) {
            echo json_encode(["success" => false, "message" => "Datos inválidos. ID o Estado vacío."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit();
        }

        // Detectar roles usando funciones definidas en utils/permissions.php
        require_once __DIR__ . '/../utils/permissions.php';
        $isAdmin       = isSuperAdmin();
        $isRepartidor  = isRepartidor(); // ya excluye Admin internamente
        // Identificar cliente externo por nombre de rol en BD ("Cliente" = ID 4).
        // NO usar isCliente() aquí: retorna true también para mensajería (ROL_CLIENTE=5 en config)
        // lo que bloquearía incorrectamente a mensajería en la interfaz web.
        $rolesNombres  = $_SESSION['roles_nombres'] ?? [];
        $isClienteRole = (
            in_array('Cliente', $rolesNombres, true) ||
            in_array('cliente', $rolesNombres, true) ||
            in_array(ROL_NOMBRE_PROVEEDOR, $rolesNombres, true) ||
            ((int)($_SESSION['rol'] ?? 0) === 4 && empty($rolesNombres))
        ) && !$isAdmin;

        $pedido = null;
        if (!$isAdmin) {
            try {
                $pedido = PedidosModel::obtenerPedidoPorId($id_pedido);
            } catch (Exception $e) {
                echo json_encode(["success" => false, "message" => "Error al obtener el pedido."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }

            if (empty($pedido)) {
                echo json_encode(["success" => false, "message" => "Pedido no encontrado."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }

            // Regla global: una vez entregado (3 o 14), solo Admin puede cambiarlo a otro estado.
            $estadoActual = (int)($pedido['id_estado'] ?? 0);
            if (!canTransitionFromDeliveredState($estadoActual, $nuevo_estado)) {
                http_response_code(403);
                echo json_encode([
                    "success" => false,
                    "message" => getDeliveredStateAdminOnlyMessage()
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        if ($isRepartidor) {
            $userId = $_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? null;
            $asignado = isset($pedido['id_vendedor']) ? (int)$pedido['id_vendedor'] : null;

            if ($asignado === null || $asignado === 0) {
                // No está asignado a nadie: no permitir que un repartidor no asignado lo modifique
                echo json_encode(["success" => false, "message" => "No tienes permiso para cambiar el estado de este pedido."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }

            if ($userId === null || (int)$userId !== (int)$asignado) {
                echo json_encode(["success" => false, "message" => "No tienes permiso para cambiar el estado de este pedido."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        // Si el usuario es Cliente y no es Admin, sólo permitir cambiar el estado
        // para pedidos que le pertenezcan (id_cliente).
        if ($isClienteRole) {
            $userId = $_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? null;
            $idCliente = isset($pedido['id_cliente']) ? (int)$pedido['id_cliente'] : null;

            if ($idCliente === null || $idCliente === 0 || $userId === null || (int)$userId !== (int)$idCliente) {
                http_response_code(403);
                echo json_encode(["success" => false, "message" => "No tienes permiso para cambiar este pedido."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }

            // [SEGURIDAD] Bloquear cambios sobre pedidos ya finalizados (Entregado=3, Devuelto=7, Entregado-liquidado=14).
            // Un cliente no puede reabrir ni modificar pedidos en estado terminal.
            $ESTADOS_TERMINALES = [3, 7, 14];
            $estadoActual = (int)($pedido['id_estado'] ?? 0);
            if (in_array($estadoActual, $ESTADOS_TERMINALES, true)) {
                http_response_code(403);
                echo json_encode([
                    "success" => false,
                    "message" => "No tienes permiso para cambiar este pedido."
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }
        } elseif (!$isAdmin && !$isRepartidor && !isVendedor() && (
            isCliente() ||
            in_array('Proveedor', $rolesNombres, true) ||
            in_array('proveedor', $rolesNombres, true)
        )) {
            // Proveedor (mensajería): solo puede cambiar pedidos asignados a su cuenta (id_proveedor).
            $userId = $_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? null;
            $idProveedor = isset($pedido['id_proveedor']) ? (int)$pedido['id_proveedor'] : null;
            if ($idProveedor === null || $idProveedor === 0 || $userId === null || (int)$userId !== (int)$idProveedor) {
                http_response_code(403);
                echo json_encode(["success" => false, "message" => "No tienes permiso para cambiar este pedido."], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        // [CLIENTE] Lista BLANCA de estados que el cliente puede usar como destino.
        // Más seguro que lista negra: estados nuevos nunca quedan expuestos accidentalmente.
        // 4=Reprogramado, 9=Rechazado, 17=Cancelado
        if ($isClienteRole) {
            $estadosPermitidosCliente = [4, 9, 17];
            if (!in_array($nuevo_estado, $estadosPermitidosCliente, true)) {
                http_response_code(403);
                echo json_encode([
                    "success" => false,
                    "message" => "No tienes permiso para usar este estado."
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        // Ejecutar la actualización (admins y otros roles pasan sin restricciones adicionales)
        $resultado = PedidosModel::actualizarEstado($id_pedido, $nuevo_estado, $observaciones, false, null, $fecha_entrega);

        // Normalizar respuesta: el modelo puede devolver true/false o un array con error
        if (is_array($resultado)) {
            // Modelo devolvió un array con error
            $success = !empty($resultado['success']);
            $message = $resultado['message'] ?? ($success ? 'Estado actualizado.' : 'Error al actualizar el estado.');
        } else {
            $success = (bool)$resultado;
            $message = $success ? 'Estado actualizado correctamente.' : 'No se realizó ningún cambio en el estado.';
        }

        echo json_encode(["success" => $success, "message" => $message], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        exit();
    }

    /**
     * Importar pedidos desde un CSV subido por formulario.
     *
     * MEJORAS v2.0:
     * - Modo vista previa (preview=1)
     * - Procesamiento por chunks (CHUNK_SIZE = 100)
     * - Validación robusta con CSVPedidoValidator
     * - Valores por defecto configurables
     * - Exportación de errores como CSV
     * - Auditoría completa en tabla importaciones_csv
     *
     * @return void
     */
    public function importarPedidosCSV()
    {
        require_once __DIR__ . '/../utils/session.php';
        require_once __DIR__ . '/../utils/CSVPedidoValidator.php';
        require_once __DIR__ . '/../utils/CSVHelper.php';
        require_once __DIR__ . '/../modelo/importacion.php';

        ob_start();

        $tiempoInicio = microtime(true);
        $isPreview = isset($_POST['preview']) && $_POST['preview'] === '1';
        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

        $sendJson = function($data, $statusCode = 200) {
            if (ob_get_level()) {
                ob_clean();
            }
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        };

        // Constante para tamaño de chunk
        if (!defined('CHUNK_SIZE')) define('CHUNK_SIZE', 100);

        try {
            // Validar archivo subido
            if (!isset($_FILES['csv_file'])) {
                $resp = ['success' => false, 'message' => 'No se recibió el archivo CSV.'];
                if ($isAjax) {
                    $sendJson($resp);
                }
                if (ob_get_level()) ob_end_clean();
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/listar');
                exit;
            }

            $validacion = CSVHelper::validateUploadedFile($_FILES['csv_file']);
            if (!$validacion['valido']) {
                $resp = ['success' => false, 'message' => $validacion['error']];
                if ($isAjax) {
                    $sendJson($resp);
                }
                if (ob_get_level()) ob_end_clean();
                set_flash('error', $resp['message']);
                header('Location: ' . RUTA_URL . 'pedidos/listar');
                exit;
            }

            $tmp      = $_FILES['csv_file']['tmp_name'];
            $filename = $_FILES['csv_file']['name'];
            $filesize = $_FILES['csv_file']['size'];
            $esXlsx   = $validacion['es_xlsx'] ?? false;

            // ── LECTURA DEL ARCHIVO ─────────────────────────────────────────
            if ($esXlsx) {
                // Leer XLSX via PhpSpreadsheet
                $xlsxData = CSVHelper::readXlsx($tmp);
                $cols     = $xlsxData['headers'];
                $allRows  = $xlsxData['rows'];
                $delimiter = ',';
            } else {
                // Leer CSV clásico
                $handle = fopen($tmp, 'r');
                if ($handle === false) throw new Exception('No se pudo abrir el archivo');

                $firstLine = fgets($handle);
                if ($firstLine === false) {
                    fclose($handle);
                    throw new Exception('El archivo parece estar vacío');
                }

                $delimiter = CSVHelper::detectDelimiter($firstLine);
                rewind($handle);

                $header = fgetcsv($handle, 0, $delimiter);
                if ($header === false) {
                    fclose($handle);
                    throw new Exception('No se pudo leer la cabecera del archivo');
                }

                $cols = CSVHelper::normalizeHeaders($header);

                $allRows = [];
                $line    = 1;
                while (!feof($handle)) {
                    $raw = fgets($handle);
                    if ($raw === false) break;
                    $line++;
                    if ($line === 2) $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);

                    $row = str_getcsv(rtrim($raw, "\r\n"), $delimiter, '"');
                    if (count($row) !== count($cols)) {
                        $alt    = $delimiter === ',' ? ';' : ',';
                        $altRow = str_getcsv(rtrim($raw, "\r\n"), $alt, '"');
                        if (count($altRow) === count($cols)) $row = $altRow;
                    }

                    $dataRow = [];
                    foreach ($cols as $i => $colName) {
                        $dataRow[$colName] = isset($row[$i]) ? trim($row[$i]) : '';
                    }

                    $allEmpty = true;
                    foreach ($dataRow as $v) {
                        if ($v !== null && $v !== '') {
                            $allEmpty = false;
                            break;
                        }
                    }
                    if ($allEmpty) continue;

                    $allRows[] = $dataRow;
                }
                fclose($handle);
            }

            // Validar columnas mínimas requeridas
            $required = ['numero_orden'];
            $missing = [];
            foreach ($required as $r) {
                if (!in_array($r, $cols)) $missing[] = $r;
            }

            if (!empty($missing)) {
                $msg = 'Faltan columnas requeridas: ' . implode(', ', $missing);
                if ($isAjax) {
                    $sendJson(['success' => false, 'message' => $msg]);
                }
                if (ob_get_level()) ob_end_clean();
                set_flash('error', $msg);
                header('Location: ' . RUTA_URL . 'pedidos/listar');
                exit;
            }

            // ── NORMALIZACIÓN MULTI-PRODUCTO ────────────────────────────────
            // Convierte columnas "producto_N" / "cantidad_N" en arrays internos
            // para que el validador y el modelo los procesen correctamente.
            foreach ($allRows as &$fila) {
                $productos = [];
                for ($p = 1; $p <= 10; $p++) {
                    $nombreKey   = 'producto_' . $p;
                    $cantidadKey = 'cantidad_' . $p;
                    $nombre      = trim($fila[$nombreKey] ?? '');
                    $cantidad    = trim($fila[$cantidadKey] ?? '1');
                    // Siempre limpiar las claves indexadas del row (vacías o no)
                    unset($fila[$nombreKey], $fila[$cantidadKey]);
                    if ($nombre === '') continue;
                    $productos[] = [
                        'nombre'   => $nombre,
                        'cantidad' => ($cantidad !== '' ? (int)$cantidad : 1),
                    ];
                }
                // Si solo hay 1 producto y no venía id_producto, asignarlo al campo estándar
                if (!empty($productos)) {
                    if (count($productos) === 1) {
                        // Formato estándar: un solo producto
                        if (empty($fila['id_producto']) && empty($fila['producto_nombre'])) {
                            $fila['producto_nombre'] = $productos[0]['nombre'];
                        }
                        if (empty($fila['cantidad'])) {
                            $fila['cantidad'] = $productos[0]['cantidad'];
                        }
                    } else {
                        // Multi-producto: guardar array para que el modelo lo use
                        $fila['_productos'] = $productos;
                        // Para validación: el primer producto se trata como el principal
                        if (empty($fila['producto_nombre'])) {
                            $fila['producto_nombre'] = $productos[0]['nombre'];
                        }
                        if (empty($fila['cantidad'])) {
                            $fila['cantidad'] = $productos[0]['cantidad'];
                        }
                        $fila['es_combo'] = 1;
                    }
                }

                // Alias de columnas del XLSX → campos internos del sistema
                if (empty($fila['departmentName']) && !empty($fila['departamento'])) {
                    $fila['departmentName'] = $fila['departamento'];
                }
                if (empty($fila['municipalitiesName']) && !empty($fila['municipio'])) {
                    $fila['municipalitiesName'] = $fila['municipio'];
                }
            }
            unset($fila);

            // Control de selección y visibilidad de proveedores
            require_once __DIR__ . '/../utils/permissions.php';
            $esAdminImport        = isAdmin();
            $puedeSelProvImport   = canSelectProveedor();
            $allowedProvIdsImport = getAllowedProveedorIds();
            $fixedProvIdImport    = (!$esAdminImport && !$puedeSelProvImport) ? getFixedProveedorIdForUser() : null;

            // Obtener valores por defecto desde POST
            $defaultValues = [];
            if (!empty($_POST['default_estado']))       $defaultValues['estado']       = (int)$_POST['default_estado'];
            if (!empty($_POST['default_moneda']))       $defaultValues['moneda']       = (int)$_POST['default_moneda'];
            if (!empty($_POST['default_vendedor']))     $defaultValues['vendedor']     = (int)$_POST['default_vendedor'];
            if (!empty($_POST['default_departamento'])) $defaultValues['departamento'] = trim($_POST['default_departamento']);
            if (!empty($_POST['default_municipio']))    $defaultValues['municipio']    = trim($_POST['default_municipio']);

            // Proveedor por defecto según permisos del usuario
            if ($esAdminImport) {
                if (!empty($_POST['default_proveedor'])) {
                    $defaultValues['proveedor'] = (int)$_POST['default_proveedor'];
                }
            } elseif ($puedeSelProvImport) {
                if (!empty($_POST['default_proveedor'])) {
                    $reqProv = (int)$_POST['default_proveedor'];
                    if (!isProveedorAllowedForUser($reqProv)) {
                        $msgProvErr = 'No tienes autorización para asignar el proveedor seleccionado.';
                        if ($isAjax) {
                            http_response_code(403);
                            $sendJson(['success' => false, 'message' => $msgProvErr]);
                        }
                        if (ob_get_level()) ob_end_clean();
                        set_flash('error', $msgProvErr);
                        header('Location: ' . RUTA_URL . 'pedidos/listar');
                        exit;
                    }
                    $defaultValues['proveedor'] = $reqProv;
                }
            } else {
                // Switch desactivado: ignorar siempre $_POST['default_proveedor']
                if ($fixedProvIdImport !== null && $fixedProvIdImport > 0) {
                    $defaultValues['proveedor'] = $fixedProvIdImport;
                }
            }

            // Checkbox es_combo: solo viene en POST cuando está marcado (value="1").
            // Guardamos null = no forzar (respetar CSV o 0 por defecto del modelo).
            $defaultValues['es_combo'] = isset($_POST['default_es_combo']) ? 1 : null;

            // Cliente creador: asociar por defecto al usuario actual en sesión
            $defaultValues['id_cliente'] = (int)($_SESSION['user_id'] ?? ($_SESSION['idUsuario'] ?? 0));

            // Productos inexistentes SIEMPRE rechazan la fila
            $autoCreateProducts = false;

            $forzarUbicacion = !empty($_POST['forzar_default_ubicacion']);
            $puedeSelClienteImport = canSelectAnyCliente();
            $forzarProveedorFijo = (!$esAdminImport && !$puedeSelProvImport && $fixedProvIdImport !== null && $fixedProvIdImport > 0);

            // Pre-aplicar valores por defecto a TODAS las filas ANTES de validar.
            // Así el validador ve el dato completo (ej: si el usuario eligió un
            // "Proveedor por defecto" en Opciones Avanzadas, esa intención se respeta).
            if (!empty($defaultValues)) {
                foreach ($allRows as &$filaPreDefault) {
                    // Cliente: si no es Admin/Vendedor, forzar siempre el usuario en sesión
                    if (!$puedeSelClienteImport) {
                        $filaPreDefault['id_cliente'] = $defaultValues['id_cliente'];
                        unset($filaPreDefault['cliente']);
                    } elseif (!empty($defaultValues['id_cliente']) && 
                        empty($filaPreDefault['id_cliente']) && 
                        empty($filaPreDefault['cliente'])) {
                        $filaPreDefault['id_cliente'] = $defaultValues['id_cliente'];
                    }

                    // Estado: default si no hay id_estado, estado ni estado_nombre
                    if (!empty($defaultValues['estado']) && 
                        empty($filaPreDefault['id_estado']) && 
                        empty($filaPreDefault['estado']) && 
                        empty($filaPreDefault['estado_nombre'])) {
                        $filaPreDefault['id_estado'] = $defaultValues['estado'];
                    }

                    // Proveedor: si el usuario tiene proveedor fijo oculto, se fuerza en todas las filas
                    // para impedir que la columna S del CSV lo evada.
                    if ($forzarProveedorFijo) {
                        $filaPreDefault['id_proveedor'] = $fixedProvIdImport;
                        unset($filaPreDefault['proveedor_nombre']);
                    } elseif (!empty($defaultValues['proveedor']) && 
                        empty($filaPreDefault['id_proveedor']) && 
                        empty($filaPreDefault['proveedor_nombre'])) {
                        $filaPreDefault['id_proveedor'] = $defaultValues['proveedor'];
                    }

                    // Moneda: default si no hay id_moneda, moneda ni moneda_codigo
                    if (!empty($defaultValues['moneda']) && 
                        (empty($filaPreDefault['id_moneda']) || (int)$filaPreDefault['id_moneda'] === 0) && 
                        empty($filaPreDefault['moneda']) && 
                        empty($filaPreDefault['moneda_codigo'])) {
                        $filaPreDefault['id_moneda'] = $defaultValues['moneda'];
                    }

                    // Vendedor/repartidor: default si no hay id_vendedor ni vendedor_nombre
                    if (!empty($defaultValues['vendedor']) && 
                        empty($filaPreDefault['id_vendedor']) && 
                        empty($filaPreDefault['vendedor_nombre'])) {
                        $filaPreDefault['id_vendedor'] = $defaultValues['vendedor'];
                    }

                    // Departamento: default si viene vacío en la fila o si se forzó sobrescritura
                    if (!empty($defaultValues['departamento'])) {
                        if ($forzarUbicacion || (empty($filaPreDefault['departamento']) && empty($filaPreDefault['depto']))) {
                            $filaPreDefault['departamento'] = $defaultValues['departamento'];
                            $filaPreDefault['departmentName'] = $defaultValues['departamento'];
                        }
                    }

                    // Municipio: default si viene vacío en la fila o si se forzó sobrescritura
                    if (!empty($defaultValues['municipio'])) {
                        if ($forzarUbicacion || empty($filaPreDefault['municipio'])) {
                            $filaPreDefault['municipio'] = $defaultValues['municipio'];
                            $filaPreDefault['municipalitiesName'] = $defaultValues['municipio'];
                        }
                    }

                    // Es Combo: normalizar SIEMPRE a entero 0 o 1.
                    // Si el CSV no trae el campo o viene como string vacío,
                    // usar el valor del toggle (1) o 0 por defecto.
                    if (!isset($filaPreDefault['es_combo']) || $filaPreDefault['es_combo'] === '') {
                        $filaPreDefault['es_combo'] = ($defaultValues['es_combo'] === 1) ? 1 : 0;
                    } else {
                        $filaPreDefault['es_combo'] = (int)$filaPreDefault['es_combo'] ? 1 : 0;
                    }
                }
                unset($filaPreDefault);
            }

            // VALIDACIÓN COMPLETA (con control de proveedores según permisos del usuario)
            if ($esAdminImport) {
                $validator = new CSVPedidoValidator();
            } elseif ($puedeSelProvImport) {
                $validator = new CSVPedidoValidator([
                    'allowedProveedorIds' => $allowedProvIdsImport,
                    'allowEmptyProveedor' => false,
                    'hideProviderCatalog' => true,
                ]);
            } elseif ($forzarProveedorFijo) {
                $validator = new CSVPedidoValidator([
                    'allowedProveedorIds' => [$fixedProvIdImport],
                    'allowEmptyProveedor' => false,
                    'hideProviderCatalog' => true,
                ]);
            } else {
                $validator = new CSVPedidoValidator([
                    'allowedProveedorIds' => null,
                    'allowEmptyProveedor' => true,
                    'hideProviderCatalog' => true,
                ]);
            }
            $resumenValidacion = $validator->validarLote($allRows);

            // Enriquecer filas con cobertura oficial MailAmericas SV (solo si el cliente/proveedor
            // tiene regla activa) después de validar para reflejar codigo_postal/postalCode en preview e inserción.
            foreach ($allRows as &$filaEnr) {
                $validator->enriquecerFilaMailAmericasSV($filaEnr);
            }
            unset($filaEnr);

            // MODO PREVIEW: Retornar resumen sin insertar
            if ($isPreview) {
                $previewDefaults = $defaultValues;
                $primerasFilasPreview = array_slice($allRows, 0, 20);
                if ($forzarProveedorFijo) {
                    unset($previewDefaults['proveedor']);
                    foreach ($primerasFilasPreview as &$fPrev) {
                        unset($fPrev['id_proveedor'], $fPrev['proveedor_nombre']);
                    }
                    unset($fPrev);
                }

                $previewData = [
                    'success' => true,
                    'preview' => true,
                    'resumen' => $resumenValidacion,
                    'primeras_filas' => $primerasFilasPreview,
                    'puede_importar' => $resumenValidacion['puede_importar'],
                    'default_values' => $previewDefaults,
                    'auto_create_products' => $autoCreateProducts
                ];

                $sendJson($previewData);
            }

            // Si NO puede importar (todos con errores), detener
            if (!$resumenValidacion['puede_importar']) {
                $msg = 'No hay filas válidas para importar. Total de errores: ' . count($resumenValidacion['errores']);
                if ($isAjax) {
                    $sendJson([
                        'success' => false,
                        'message' => $msg,
                        'errores' => $resumenValidacion['errores']
                    ]);
                }
                if (ob_get_level()) ob_end_clean();
                $_SESSION['import_errors'] = $resumenValidacion['errores'];
                set_flash('error', $msg);
                header('Location: ' . RUTA_URL . 'pedidos/listar');
                exit;
            }

            // PROCESAMIENTO POR CHUNKS
            $totalFilas           = count($allRows);
            $totalExitosas        = 0;
            $todosErrores         = [];
            $filasErrorneas       = [];
            $erroresFilasErrorneas = [];
            $todosProductosCreados = [];
            $todosPedidosCreados   = []; // acumula [{id, numero_orden, id_proveedor, id_cliente}]

            // Reiniciar registro de pedidos vistos para la pasada de inserción
            $validator->reiniciarVistos();

            for ($i = 0; $i < $totalFilas; $i += CHUNK_SIZE) {
                $chunk = array_slice($allRows, $i, CHUNK_SIZE);

                // Filtrar solo filas válidas del chunk
                $chunkValido = [];
                foreach ($chunk as $index => $fila) {
                    $lineNumber = $i + $index + 2; // +2 porque header es 1 y arrays empiezan en 0
                    $validacion = $validator->validarFila($fila, $lineNumber);

                    if ($validacion['valido']) {
                        // Completar IDs si se usaron nombres
                        $validator->completarIDs($fila);
                        $validator->enriquecerFilaMailAmericasSV($fila);

                        // Aplicar valores por defecto a la fila
                        if (!empty($defaultValues['estado']) && empty($fila['id_estado'])) {
                            $fila['id_estado'] = $defaultValues['estado'];
                        }
                        if (!empty($defaultValues['moneda']) && empty($fila['id_moneda'])) {
                            $fila['id_moneda'] = $defaultValues['moneda'];
                        }
                        if (!empty($defaultValues['vendedor']) && empty($fila['id_vendedor'])) {
                            $fila['id_vendedor'] = $defaultValues['vendedor'];
                        }
                        if (!empty($defaultValues['id_cliente']) && empty($fila['id_cliente'])) {
                            $fila['id_cliente'] = $defaultValues['id_cliente'];
                        }
                        // Es Combo: solo aplicar si el toggle está activo Y la fila no trae el campo
                        // Es Combo: normalizar SIEMPRE a entero 0 o 1 en el chunk.
                        if (!isset($fila['es_combo']) || $fila['es_combo'] === '') {
                            $fila['es_combo'] = ($defaultValues['es_combo'] === 1) ? 1 : 0;
                        } else {
                            $fila['es_combo'] = (int)$fila['es_combo'] ? 1 : 0;
                        }

                        $chunkValido[] = $fila;
                    } else {
                        // Guardar fila errónea para exportar
                        $filasErrorneas[] = $fila;
                        $errorMsg = "Línea {$lineNumber}: " . implode('; ', $validacion['errores']);
                        $erroresFilasErrorneas[] = $errorMsg;
                        $todosErrores[] = $errorMsg;
                    }
                }

                // Insertar chunk válido
                if (!empty($chunkValido)) {
                    $resultado = PedidosModel::insertarPedidosLote($chunkValido, $autoCreateProducts, $defaultValues);
                    $totalExitosas += $resultado['inserted'];

                    if (!empty($resultado['errors'])) {
                        $todosErrores = array_merge($todosErrores, $resultado['errors']);
                    }

                    if (!empty($resultado['productos_creados'])) {
                        $todosProductosCreados = array_merge($todosProductosCreados, $resultado['productos_creados']);
                    }

                    // Acumular pedidos creados para notificación final
                    if (!empty($resultado['pedidos_creados'])) {
                        $todosPedidosCreados = array_merge($todosPedidosCreados, $resultado['pedidos_creados']);
                    }
                }
            }

            $tiempoFin           = microtime(true);
            $tiempoProcesamiento = round($tiempoFin - $tiempoInicio, 3);

            // ── NOTIFICACIONES AL PROVEEDOR Y ADMINS ──────────────────────────
            // Se dispara un resumen por lote (no una notificación por pedido)
            // para evitar spam de notificaciones cuando se importan muchos pedidos.
            if (!empty($todosPedidosCreados)) {
                try {
                    // Determinar proveedor predominante:
                    // 1) El proveedor por defecto de Opciones Avanzadas (si se configuró)
                    // 2) O el primero encontrado en los pedidos creados
                    $idProveedorNotif = !empty($defaultValues['proveedor'])
                        ? (int)$defaultValues['proveedor']
                        : (int)($todosPedidosCreados[0]['id_proveedor'] ?? 0);

                    $idClienteNotif = !empty($defaultValues['id_cliente'])
                        ? (int)$defaultValues['id_cliente']
                        : (int)($todosPedidosCreados[0]['id_cliente'] ?? 0);

                    LogisticaNotifHelper::notificarLote(
                        $todosPedidosCreados,
                        $idClienteNotif,
                        $idProveedorNotif
                    );
                } catch (Throwable $notifEx) {
                    // Fallo silencioso: la importación ya fue exitosa
                    error_log('[CSV Import] Error al notificar lote: ' . $notifEx->getMessage());
                }
            }

            // ── FORWARDING PARA PEDIDOS CREADOS (En lote consolidado para C807 y políticas de importación) ──
            $fwdLoteResultados = [];
            if (!empty($todosPedidosCreados) && defined('FORWARDING_ENABLED') && FORWARDING_ENABLED) {
                try {
                    require_once __DIR__ . '/../services/ForwardingService.php';
                    $fwdLoteResultados = ForwardingService::evaluarYReenviarLote($todosPedidosCreados);
                } catch (Throwable $queueEx) {
                    error_log('[CSV Import] Error en forwarding por lote: ' . $queueEx->getMessage());
                }
            }

            // Exportar filas erróneas como CSV si existen
            $archivoErrores = null;
            if (!empty($filasErrorneas)) {
                try {
                    $archivoErrores = CSVHelper::exportErrorsToCSV($filasErrorneas, $cols, $erroresFilasErrorneas, $delimiter);
                } catch (Exception $e) {
                    error_log('Error al exportar CSV de errores: ' . $e->getMessage());
                }
            }

            // REGISTRAR AUDITORÍA
            try {
                $auditData = [
                    'id_usuario' => $_SESSION['user_id'] ?? 1,
                    'archivo_nombre' => $filename,
                    'archivo_size_bytes' => $filesize,
                    'tipo_plantilla' => 'custom', // Determinar según header si coincide con templates
                    'filas_totales' => $totalFilas,
                    'filas_exitosas' => $totalExitosas,
                    'filas_error' => count($todosErrores),
                    'filas_advertencias' => count($resumenValidacion['advertencias'] ?? []),
                    'tiempo_procesamiento_segundos' => $tiempoProcesamiento,
                    'valores_defecto' => $defaultValues,
                    'productos_creados' => array_unique($todosProductosCreados),
                    'errores_detallados' => array_slice($todosErrores, 0, 50), // Solo primeros 50 errores
                    'archivo_errores' => $archivoErrores
                ];

                ImportacionModel::registrar($auditData);
            } catch (Exception $e) {
                error_log('Error al registrar auditoría de importación: ' . $e->getMessage());
            }

            // RESPUESTA
            $msg = "{$totalExitosas} pedidos importados correctamente de {$totalFilas} filas.";
            $estadoFinal = 'completado';

            if (count($todosErrores) > 0) {
                $msg .= " " . count($todosErrores) . " filas con error.";
                $estadoFinal = $totalExitosas > 0 ? 'parcial' : 'fallido';
            }

            $responseData = [
                'success' => $totalExitosas > 0,
                'message' => $msg,
                'stats' => [
                    'total' => $totalFilas,
                    'inserted' => $totalExitosas,
                    'errors' => count($todosErrores),
                    'warnings' => count($resumenValidacion['advertencias'] ?? []),
                    'tiempo_segundos' => $tiempoProcesamiento
                ],
                'productos_creados' => array_unique($todosProductosCreados),
                'estado' => $estadoFinal,
                'errors_list' => array_slice($todosErrores, 0, 10) // Enviar primeros 10 errores para debug
            ];

            if ($archivoErrores) {
                $responseData['error_file_url'] = 'logs/' . $archivoErrores;
            }

            if (!empty($fwdLoteResultados) && function_exists('isSuperAdmin') && isSuperAdmin()) {
                $responseData['forwarding'] = $fwdLoteResultados;
            }

            if ($isAjax) {
                $sendJson($responseData);
            }

            if (ob_get_level()) ob_end_clean();

            // Para peticiones normales
            if (!empty($todosErrores)) {
                $_SESSION['import_errors'] = array_slice($todosErrores, 0, 100); // Máximo 100 errores en sesión
                set_flash('warning', $msg);
            } else {
                set_flash('success', $msg);
            }

            header('Location: ' . RUTA_URL . 'pedidos/listar');
            exit;
        } catch (Exception $e) {
            // Logging detallado del error
            $logDir = __DIR__ . '/../logs';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }
            $errorId = date('YmdHis') . '-' . bin2hex(random_bytes(4));
            $dump = "[{$errorId}] " . date('c') . "\n";
            $dump .= "Message: " . $e->getMessage() . "\n";
            $dump .= "Trace: \n" . $e->getTraceAsString() . "\n";
            @file_put_contents($logDir . '/import_errors.log', $dump . "\n\n", FILE_APPEND | LOCK_EX);

            if ($isAjax) {
                $sendJson([
                    'success' => false,
                    'message' => 'Error interno durante la importación. ID: ' . $errorId,
                    'error_id' => $errorId
                ], 500);
            }

            if (ob_get_level()) ob_end_clean();
            set_flash('error', 'Ocurrió un error interno durante la importación. Contacta al administrador con el ID: ' . $errorId);
            header('Location: ' . RUTA_URL . 'pedidos/listar');
            exit;
        }
    }



    /**
     * Endpoint API para obtener el historial de estados de un pedido
     * GET /pedidos/historial/<id> o ?id=<id>
     */
    public function historial($id = null)
    {
        // Soporte para llamar historial($id) desde router o historial() con $_GET
        if ($id === null && isset($_GET['id'])) {
            $id = $_GET['id'];
        }

        require_once __DIR__ . '/../utils/session.php';
        // start_secure_session(); 

        header('Content-Type: application/json');

        if (!$id || !is_numeric($id)) {
            echo json_encode(['success' => false, 'message' => 'ID de pedido inválido'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $historial = PedidosModel::obtenerHistorialEstados((int)$id);

            echo json_encode([
                'success' => true,
                'data' => $historial
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            echo json_encode([
                'success' => false,
                'message' => 'Error al obtener historial: ' . $e->getMessage()
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /**
     * Endpoint AJAX web para agregar un comentario al historial/tracking sin cambiar estado.
     * POST /pedidos/agregarComentario
     *
     * @param array $data
     * @return void
     */
    public function agregarComentarioAjax(array $data = []): void
    {
        ob_start();
        $sendJson = function (array $payload, int $status = 200): void {
            if (ob_get_level()) {
                ob_clean();
            }
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        };

        try {
            if (empty($data)) {
                $rawBody = file_get_contents('php://input');
                $decoded = json_decode((string)$rawBody, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }

            require_once __DIR__ . '/../utils/session.php';
            require_once __DIR__ . '/../utils/csrf.php';
            require_once __DIR__ . '/../utils/permissions.php';
            require_once __DIR__ . '/../modelo/pedido.php';

            start_secure_session();

            $actorUserId = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
            if ($actorUserId <= 0) {
                $sendJson(['success' => false, 'message' => 'Sesión no autenticada.'], 401);
            }

            $csrfToken = $data['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
            if (!verify_csrf_token(is_string($csrfToken) ? $csrfToken : null)) {
                $sendJson([
                    'success' => false,
                    'message' => 'Token CSRF inválido o expirado. Recarga la página e intenta nuevamente.',
                ], 403);
            }

            $isAdmin = isSuperAdmin() || isAdmin();
            if (!$isAdmin && !canClientEditOrders($actorUserId)) {
                $sendJson([
                    'success' => false,
                    'message' => 'Tu cuenta no tiene habilitado el permiso para agregar comentarios al historial.',
                ], 403);
            }

            $idPedido = isset($data['id_pedido']) && is_numeric($data['id_pedido']) ? (int)$data['id_pedido'] : 0;
            if ($idPedido <= 0) {
                $sendJson(['success' => false, 'message' => 'ID de pedido inválido.'], 400);
            }

            $comentario = trim((string)($data['comentario'] ?? ''));
            if ($comentario === '') {
                $sendJson(['success' => false, 'message' => 'Escribe un comentario antes de enviar.'], 400);
            }

            if (mb_strlen($comentario, 'UTF-8') > 1000) {
                $sendJson(['success' => false, 'message' => 'El comentario no debe exceder 1000 caracteres.'], 422);
            }

            $actorRole = $isAdmin ? (defined('ROL_ADMIN') ? ROL_ADMIN : 1) : (int)($_SESSION['rol'] ?? 0);

            $res = PedidosModel::agregarComentarioTracking(
                $idPedido,
                null,
                $actorUserId,
                $actorRole,
                $comentario,
                $_SERVER['REMOTE_ADDR'] ?? null
            );

            if (empty($res['success'])) {
                $sendJson([
                    'success' => false,
                    'message' => $res['detail'] ?? $res['message'] ?? 'No fue posible agregar el comentario.',
                ], (int)($res['code'] ?? 400));
            }

            $sendJson([
                'success' => true,
                'message' => 'Comentario agregado al historial.',
                'data'    => $res['data'],
            ], 200);
        } catch (Throwable $e) {
            error_log('[agregarComentarioAjax] ' . $e->getMessage());
            $sendJson(['success' => false, 'message' => 'Error interno al guardar el comentario.'], 500);
        }
    }

    /**
     * Buscar historial de estados con filtros avanzados para el panel administrativo.
     * Soporta: numero_orden, fecha_desde, fecha_hasta, id_cliente (vendedor), id_proveedor (logística).
     */
    public function adminTrackingSearch()
    {
        require_once __DIR__ . '/../utils/session.php';
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        header('Content-Type: application/json');

        // ── Autenticación dual: sesión normal O token público ──────────────────
        $isPublicAccess = isset($_GET['u']) && isset($_GET['t']);

        if ($isPublicAccess) {
            $pubU = (int)$_GET['u'];
            $pubT = (string)$_GET['t'];

            $dbPub   = (new Conexion())->conectar();
            // Validar token Y obtener rol en la misma query
            $stmtPub = $dbPub->prepare(
                "SELECT u.token_enlace_publico, ur.id_rol
                 FROM usuarios u
                 LEFT JOIN usuarios_roles ur ON ur.id_usuario = u.id
                 WHERE u.id = :id
                 LIMIT 1"
            );
            $stmtPub->execute([':id' => $pubU]);
            $pubRow  = $stmtPub->fetch(PDO::FETCH_ASSOC);
            $dbToken = $pubRow['token_enlace_publico'] ?? '';
            $pubRol  = (int)($pubRow['id_rol'] ?? 0);

            if (empty($dbToken) || !hash_equals($dbToken, $pubT)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Enlace público inválido o revocado.'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit;
            }

            // Determinar permisos reales del usuario del token
            // NOTA: Las constantes están invertidas en permissions.php:
            //   ROL_CLIENTE  = 4 → "Cliente" en UI = NutraTrade (crea pedidos, va en id_proveedor)
            //   ROL_PROVEEDOR = 5 → "Proveedor" en UI = Mensajería (va en id_cliente)
            $currentUserId = $pubU;
            $isAdmin      = ($pubRol == ROL_ADMIN);
            $isNutraTrade = ($pubRol == ROL_CLIENTE);   // ID 4 = "Cliente" UI = NutraTrade
            $isMensajeria = ($pubRol == ROL_PROVEEDOR); // ID 5 = "Proveedor" UI = Mensajería
        } else {
            // Acceso normal por sesión
            $rolesNames    = $_SESSION['roles_nombres'] ?? [];
            $sessionRol    = $_SESSION['rol'] ?? 0;
            $currentUserId = getCurrentUserId();

            // Nota sobre inversión:
            // ID 4 (ROL_PROVEEDOR en código) = NutraTrade (Nombre "Cliente" en UI) -> Almacenado en id_proveedor
            // ID 5 (ROL_CLIENTE en código)   = Mensajería (Nombre "Proveedor" en UI) -> Almacenado en id_cliente
            $isNutraTrade = isProveedor() || $sessionRol == 4 || in_array('Cliente', $rolesNames) || in_array('cliente', $rolesNames);
            $isMensajeria = isCliente()   || $sessionRol == 5 || in_array('Proveedor', $rolesNames) || in_array('proveedor', $rolesNames);
            $isAdmin      = isAdmin();

            if (!$isAdmin && !$isNutraTrade && !$isMensajeria) {
                echo json_encode(['success' => false, 'message' => 'Acceso denegado.'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        $filtros = [];
        if (!empty($_GET['numero_orden'])) $filtros['numero_orden'] = trim($_GET['numero_orden']);
        if (!empty($_GET['fecha_desde']))  $filtros['fecha_desde']  = $_GET['fecha_desde'];
        if (!empty($_GET['fecha_hasta']))  $filtros['fecha_hasta']  = $_GET['fecha_hasta'];

        // Seguridad: Filtrado dinámico según el rol
        if (!$isAdmin) {
            if ($isNutraTrade) {
                // NutraTrade puede ser cliente o proveedor dependiendo del pedido (Inconsistencia DB)
                // Usamos un filtro especial que busque en ambas columnas
                $filtros['id_usuario_pertenencia'] = $currentUserId;
            } else if ($isMensajeria) {
                // Mensajería/RutaEX se guarda usualmente como id_cliente
                $filtros['id_cliente'] = $currentUserId;
            }
            // Si ningún rol coincide (caso raro), restringir por pertenencia para evitar fuga de datos
            if (!$isNutraTrade && !$isMensajeria) {
                $filtros['id_usuario_pertenencia'] = $currentUserId;
            }
        } else {
            // Admin puede filtrar por cualquier campo pasado en la URL
            if (!empty($_GET['id_cliente']))   $filtros['id_cliente']   = (int)$_GET['id_cliente'];
            if (!empty($_GET['id_proveedor'])) $filtros['id_proveedor'] = (int)$_GET['id_proveedor'];
        }

        $page  = isset($_GET['page'])  ? (int)$_GET['page']  : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;

        try {
            $resultado = PedidosModel::obtenerHistorialEstadosFiltrado($filtros, $page, $limit);
            $rows = $resultado['data'] ?? [];
            if (!$isAdmin && !canViewTracking((int)$currentUserId)) {
                foreach ($rows as &$r) {
                    $r['numero_traking'] = null;
                }
                unset($r);
            }
            echo json_encode([
                'success' => true,
                'data' => $rows,
                'pagination' => $resultado['pagination'] ?? null
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            echo json_encode([
                'success' => false,
                'message' => 'Error al buscar seguimiento: ' . $e->getMessage()
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /**
     * Reasignar proveedor en pedidos existentes mediante CSV/XLSX.
     *
     * Modo A: Excel con columna numero_orden + proveedor único seleccionado en el modal.
     * Modo B: Excel con columnas numero_orden + id_proveedor (uno por fila).
     *
     * Reutiliza actualizarPedido() que ya registra auditoría y historial automáticamente.
     *
     * @return void (JSON response)
     */
    public function reasignarProveedorCSV()
    {
        require_once __DIR__ . '/../utils/session.php';
        require_once __DIR__ . '/../utils/CSVHelper.php';
        require_once __DIR__ . '/../utils/permissions.php';
        start_secure_session();

        header('Content-Type: application/json');

        if (empty($_SESSION['registrado'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'No autenticado.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Solo Admin o usuarios autorizados a seleccionar proveedores pueden reasignar
        if (!isAdmin() && !canSelectProveedor()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'No tienes permiso para seleccionar o reasignar proveedores.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $modo               = $_POST['modo'] ?? 'A';
        $proveedorGlobal    = !empty($_POST['id_proveedor_global']) ? (int)$_POST['id_proveedor_global'] : null;
        $dispararForwarding = !empty($_POST['disparar_forwarding']);
        $tiempoInicio       = microtime(true);

        if ($dispararForwarding) {
            require_once __DIR__ . '/../services/ForwardingService.php';
            require_once __DIR__ . '/../modelo/forwarding.php';
        }

        // Validar archivo recibido
        if (!isset($_FILES['reasignar_file'])) {
            echo json_encode(['success' => false, 'message' => 'No se recibió el archivo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $validacion = CSVHelper::validateUploadedFile($_FILES['reasignar_file']);
        if (!$validacion['valido']) {
            echo json_encode(['success' => false, 'message' => $validacion['error']], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($modo === 'A' && !$proveedorGlobal) {
            echo json_encode(['success' => false, 'message' => 'Debe seleccionar un proveedor en Modo A.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $tmp    = $_FILES['reasignar_file']['tmp_name'];
        $esXlsx = $validacion['es_xlsx'] ?? false;

        try {
            // ── Leer archivo ──────────────────────────────────────────────────
            if ($esXlsx) {
                $xlsxData = CSVHelper::readXlsx($tmp);
                $cols     = $xlsxData['headers'];
                $allRows  = $xlsxData['rows'];
            } else {
                $handle = fopen($tmp, 'r');
                if (!$handle) throw new Exception('No se pudo abrir el archivo.');
                $firstLine = fgets($handle);
                $delimiter = CSVHelper::detectDelimiter($firstLine);
                rewind($handle);
                $header  = fgetcsv($handle, 0, $delimiter);
                $cols    = CSVHelper::normalizeHeaders($header);
                $allRows = [];
                while (!feof($handle)) {
                    $raw = fgets($handle);
                    if ($raw === false) break;
                    $row     = str_getcsv(rtrim($raw, "\r\n"), $delimiter, '"');
                    $dataRow = [];
                    foreach ($cols as $i => $colName) {
                        $dataRow[$colName] = isset($row[$i]) ? trim($row[$i]) : '';
                    }
                    $allEmpty = true;
                    foreach ($dataRow as $v) {
                        if ($v !== '') {
                            $allEmpty = false;
                            break;
                        }
                    }
                    if (!$allEmpty) $allRows[] = $dataRow;
                }
                fclose($handle);
            }

            if (empty($allRows)) {
                echo json_encode(['success' => false, 'message' => 'El archivo está vacío o no tiene filas de datos.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // ── Validar columnas obligatorias ─────────────────────────────────
            if (!in_array('numero_orden', $cols)) {
                echo json_encode(['success' => false, 'message' => 'El archivo debe tener la columna numero_orden (columna A).'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            if ($modo === 'B' && !in_array('id_proveedor', $cols)) {
                echo json_encode(['success' => false, 'message' => 'En Modo B el archivo debe tener la columna id_proveedor (columna B).'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $db = (new Conexion())->conectar();

            // ── Validar proveedor global (Modo A) ─────────────────────────────
            if ($modo === 'A') {
                $stmtV = $db->prepare("SELECT id FROM usuarios WHERE id = :id LIMIT 1");
                $stmtV->execute([':id' => $proveedorGlobal]);
                if (!$stmtV->fetchColumn()) {
                    echo json_encode(['success' => false, 'message' => 'El proveedor seleccionado no existe en el sistema.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (!isAdmin() && !isProveedorAllowedForUser((int)$proveedorGlobal)) {
                    http_response_code(403);
                    echo json_encode(['success' => false, 'message' => 'No tienes autorización para asignar el proveedor seleccionado.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            $stmtPed      = $db->prepare("SELECT id, id_cliente FROM pedidos WHERE numero_orden = :n LIMIT 1");
            $total         = count($allRows);
            $actualizados  = 0;
            $fwdExitosos   = 0;
            $fwdOmitidos   = 0;
            $fwdErrores    = [];
            $noEncontrados = [];
            $errores       = [];

            foreach ($allRows as $idx => $fila) {
                $numeroOrden = trim($fila['numero_orden'] ?? '');
                if ($numeroOrden === '') continue;

                // Determinar proveedor para esta fila
                if ($modo === 'A') {
                    $idProveedor = $proveedorGlobal;
                } else {
                    $idProveedor = !empty($fila['id_proveedor']) ? (int)$fila['id_proveedor'] : null;
                    if (!$idProveedor) {
                        $errores[] = 'Fila ' . ($idx + 2) . ": id_proveedor vacío o inválido (numero_orden: $numeroOrden)";
                        continue;
                    }
                    if (!isAdmin() && !isProveedorAllowedForUser((int)$idProveedor)) {
                        $errores[] = 'Fila ' . ($idx + 2) . ": no tienes autorización para asignar el proveedor ID {$idProveedor} (numero_orden: $numeroOrden)";
                        continue;
                    }
                }

                // Buscar pedido por numero_orden
                $stmtPed->execute([':n' => $numeroOrden]);
                $rowPed = $stmtPed->fetch(PDO::FETCH_ASSOC);

                if (!$rowPed || empty($rowPed['id'])) {
                    $noEncontrados[] = "numero_orden: $numeroOrden";
                    continue;
                }

                $pedidoId  = (int)$rowPed['id'];
                $idCliente = (int)($rowPed['id_cliente'] ?? 0);

                // Validar pertenencia del pedido para usuarios no-Admin
                if (!isAdmin()) {
                    $currentUidReas = (int)getCurrentUserId();
                    if ($idCliente !== $currentUidReas) {
                        $errores[] = 'Fila ' . ($idx + 2) . ": el pedido {$numeroOrden} no pertenece a tu cuenta";
                        continue;
                    }
                }

                // Actualizar — el modelo registra auditoría + historial automáticamente
                try {
                    PedidosModel::actualizarPedido([
                        'id_pedido'    => $pedidoId,
                        'id_proveedor' => $idProveedor,
                    ]);
                    $actualizados++;

                    // Disparar Forwarding a proveedor externo si se activó la opción
                    if ($dispararForwarding && $idCliente > 0) {
                        try {
                            $fwdResults = ForwardingService::evaluarYReenviar($pedidoId, $idCliente);
                            if ($fwdResults === null) {
                                $fwdOmitidos++;
                            } else {
                                foreach ($fwdResults as $fwdR) {
                                    if (!empty($fwdR['success']) && empty($fwdR['skipped'])) {
                                        $fwdExitosos++;
                                    } elseif (!empty($fwdR['skipped'])) {
                                        $fwdOmitidos++;
                                    } else {
                                        $provName = $fwdR['provider'] ?? 'Forwarding';
                                        $msgError = $fwdR['message'] ?? 'Error desconocido';
                                        $fwdErrores[] = "Orden $numeroOrden ($provName): $msgError";
                                    }
                                }
                            }
                        } catch (Exception $fEx) {
                            $fwdErrores[] = "Orden $numeroOrden (Forwarding): " . $fEx->getMessage();
                        }
                    }
                } catch (Exception $e) {
                    $errores[] = "numero_orden $numeroOrden: " . $e->getMessage();
                }
            }

            $tiempo = round(microtime(true) - $tiempoInicio, 3);

            echo json_encode([
                'success' => $actualizados > 0,
                'message' => "$actualizados pedidos reasignados de $total filas procesadas.",
                'stats'   => [
                    'total'                  => $total,
                    'actualizados'           => $actualizados,
                    'no_encontrados'         => count($noEncontrados),
                    'errores'                => count($errores),
                    'disparar_forwarding'    => $dispararForwarding,
                    'fwd_exitosos'           => $fwdExitosos,
                    'fwd_omitidos'           => $fwdOmitidos,
                    'fwd_errores'            => count($fwdErrores),
                    'tiempo_segundos'        => $tiempo,
                ],
                'detalle_no_encontrados' => array_slice($noEncontrados, 0, 30),
                'detalle_errores'        => array_slice($errores, 0, 30),
                'detalle_fwd_errores'    => array_slice($fwdErrores, 0, 30),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            echo json_encode([
                'success' => false,
                'message' => 'Error interno: ' . $e->getMessage()
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /**
     * Imprime la etiqueta térmica 80mm para un pedido individual en estado 'En bodega'.
     *
     * @param int $idPedido ID del pedido
     */
    public function imprimirEtiquetaIndividual(int $idPedido)
    {
        if (session_status() === PHP_SESSION_NONE) {
            if (function_exists('start_secure_session')) start_secure_session();
        }

        $userId = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
        $rolesNombres = $_SESSION['roles_nombres'] ?? [];
        $sessionRol = $_SESSION['rol'] ?? null;
        $sessionRoles = $_SESSION['roles'] ?? [];

        $isAdmin = in_array(ROL_NOMBRE_ADMIN, $rolesNombres, true)
            || in_array('Administrador', $rolesNombres, true)
            || in_array('admin', $rolesNombres, true)
            || (function_exists('isAdmin') && isAdmin())
            || ($sessionRol == 1)
            || (is_array($sessionRoles) && in_array(1, $sessionRoles));

        $isCliente = in_array(ROL_NOMBRE_CLIENTE, $rolesNombres, true)
            || in_array('Cliente', $rolesNombres, true)
            || in_array(ROL_NOMBRE_PROVEEDOR, $rolesNombres, true)
            || in_array('Proveedor', $rolesNombres, true)
            || in_array($sessionRol, [4, 5])
            || (function_exists('isCliente') && isCliente())
            || (function_exists('isProveedor') && isProveedor());

        if (!$isAdmin && !$isCliente) {
            http_response_code(403);
            die('<div style="font-family:sans-serif;padding:20px;color:#721c24;background:#f8d7da;border:1px solid #f5c6cb;border-radius:6px;"><strong>Acceso denegado:</strong> Solo administradores y clientes dueños del pedido pueden imprimir etiquetas.</div>');
        }

        require_once __DIR__ . '/../services/ThermalLabelService.php';
        require_once __DIR__ . '/../modelo/pedido.php';

        $pedidos = PedidosModel::obtenerPedidosParaEtiquetas([$idPedido], [], $userId, $isAdmin);

        if (empty($pedidos)) {
            http_response_code(404);
            die('<div style="font-family:sans-serif;padding:20px;color:#856404;background:#fff3cd;border:1px solid #ffeeba;border-radius:6px;"><strong>Etiqueta no disponible:</strong> El pedido solicitado no existe, no pertenece a su cuenta o no se encuentra en estado <em>En bodega</em>.</div>');
        }

        // Limpiar cualquier buffer previo para enviar el binario PDF limpio
        if (ob_get_level()) {
            ob_end_clean();
        }

        $labelOptions = [
            'width'  => $_REQUEST['width']  ?? $_REQUEST['w'] ?? null,
            'height' => $_REQUEST['height'] ?? $_REQUEST['h'] ?? null,
            'unit'   => $_REQUEST['unit']   ?? 'mm',
            'fit'    => $_REQUEST['fit']    ?? 'contain',
        ];

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="Etiqueta_Orden_' . ($pedidos[0]['numero_orden'] ?? $idPedido) . '.pdf"');
        ThermalLabelService::generarPDF($pedidos, 'I', $labelOptions);
        exit;
    }

    /**
     * Imprime etiquetas térmicas 80mm de forma masiva (por selección de IDs o por filtros).
     *
     * @param array $ids Lista de IDs seleccionados
     * @param array $filtros Filtros de fecha / búsqueda
     */
    public function imprimirEtiquetasMasivas(array $ids = [], array $filtros = [])
    {
        if (session_status() === PHP_SESSION_NONE) {
            if (function_exists('start_secure_session')) start_secure_session();
        }

        $userId = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
        $rolesNombres = $_SESSION['roles_nombres'] ?? [];
        $sessionRol = $_SESSION['rol'] ?? null;
        $sessionRoles = $_SESSION['roles'] ?? [];

        $isAdmin = in_array(ROL_NOMBRE_ADMIN, $rolesNombres, true)
            || in_array('Administrador', $rolesNombres, true)
            || in_array('admin', $rolesNombres, true)
            || (function_exists('isAdmin') && isAdmin())
            || ($sessionRol == 1)
            || (is_array($sessionRoles) && in_array(1, $sessionRoles));

        $isCliente = in_array(ROL_NOMBRE_CLIENTE, $rolesNombres, true)
            || in_array('Cliente', $rolesNombres, true)
            || in_array(ROL_NOMBRE_PROVEEDOR, $rolesNombres, true)
            || in_array('Proveedor', $rolesNombres, true)
            || in_array($sessionRol, [4, 5])
            || (function_exists('isCliente') && isCliente())
            || (function_exists('isProveedor') && isProveedor());

        if (!$isAdmin && !$isCliente) {
            http_response_code(403);
            die('Acceso denegado.');
        }

        require_once __DIR__ . '/../services/ThermalLabelService.php';
        require_once __DIR__ . '/../modelo/pedido.php';

        $pedidos = PedidosModel::obtenerPedidosParaEtiquetas($ids, $filtros, $userId, $isAdmin);

        if (empty($pedidos)) {
            http_response_code(404);
            die('<div style="font-family:sans-serif;padding:20px;color:#856404;background:#fff3cd;border:1px solid #ffeeba;border-radius:6px;"><strong>No se encontraron pedidos elegibles:</strong> Ninguno de los pedidos seleccionados se encuentra en estado <em>En bodega</em> o autorizado para su usuario.</div>');
        }

        if (ob_get_level()) {
            ob_end_clean();
        }

        $labelOptions = [
            'width'  => $_REQUEST['width']  ?? $_REQUEST['w'] ?? null,
            'height' => $_REQUEST['height'] ?? $_REQUEST['h'] ?? null,
            'unit'   => $_REQUEST['unit']   ?? 'mm',
            'fit'    => $_REQUEST['fit']    ?? 'contain',
        ];

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="Etiquetas_Lote_' . date('Ymd_His') . '.pdf"');
        ThermalLabelService::generarPDF($pedidos, 'I', $labelOptions);
        exit;
    }
}

