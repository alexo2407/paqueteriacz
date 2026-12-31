<?php

// Definición de constantes de Roles (IDs)
if (!defined('ROL_ADMIN')) define('ROL_ADMIN', 1);
if (!defined('ROL_VENDEDOR')) define('ROL_VENDEDOR', 2);
if (!defined('ROL_REPARTIDOR')) define('ROL_REPARTIDOR', 3);
// NOTA: Los IDs 4 y 5 están intercambiados para coincidir con la semántica del negocio
// después de la migración 008 que corrigió las columnas id_cliente/id_proveedor
if (!defined('ROL_CLIENTE')) define('ROL_CLIENTE', 4);      // Logística - quien crea pedidos
if (!defined('ROL_PROVEEDOR')) define('ROL_PROVEEDOR', 5);  // Logística - quien rastrea pedidos
if (!defined('ROL_PROVEEDOR_CRM')) define('ROL_PROVEEDOR_CRM', 6);  // CRM (verificado en BD)
if (!defined('ROL_CLIENTE_CRM')) define('ROL_CLIENTE_CRM', 7);      // CRM (verificado en BD)
if (!defined('ROL_SOPORTE')) define('ROL_SOPORTE', 8);              // Mesa de Ayuda / Helpdesk



// Definición de constantes de Nombres de Roles
if (!defined('ROL_NOMBRE_ADMIN')) define('ROL_NOMBRE_ADMIN', 'Administrador');
if (!defined('ROL_NOMBRE_VENDEDOR')) define('ROL_NOMBRE_VENDEDOR', 'Vendedor');
if (!defined('ROL_NOMBRE_REPARTIDOR')) define('ROL_NOMBRE_REPARTIDOR', 'Repartidor');
// NOTA: Los nombres siguen siendo los originales de la BD, pero ahora las constantes
// ROL_CLIENTE y ROL_PROVEEDOR apuntan a los IDs correctos según la semántica del negocio
if (!defined('ROL_NOMBRE_CLIENTE')) define('ROL_NOMBRE_CLIENTE', 'Cliente');      // ID 4 en BD
if (!defined('ROL_NOMBRE_PROVEEDOR')) define('ROL_NOMBRE_PROVEEDOR', 'Proveedor');  // ID 5 en BD
if (!defined('ROL_NOMBRE_PROVEEDOR_CRM')) define('ROL_NOMBRE_PROVEEDOR_CRM', 'Proveedor CRM');  // CRM
if (!defined('ROL_NOMBRE_CLIENTE_CRM')) define('ROL_NOMBRE_CLIENTE_CRM', 'Cliente CRM');      // CRM
if (!defined('ROL_NOMBRE_SOPORTE')) define('ROL_NOMBRE_SOPORTE', 'Soporte');                  // Helpdesk

/**
 * Permissions Helper
 * 
 * Funciones helper para verificar permisos basados en roles de usuario.
 * Requiere que la sesión esté iniciada y contenga 'rol' y 'user_id'.
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Verifica si el usuario actual puede ver un pedido específico.
 * 
 * @param array $pedido Datos del pedido con al menos 'id_proveedor'
 * @return bool
 */
function canViewOrder($pedido) {
    if (!isset($_SESSION['rol'])) {
        return false;
    }
    
    // Super Admin puede ver todos los pedidos
    if ($_SESSION['rol'] == ROL_ADMIN) {
        return true;
    }
    
    // Proveedor solo puede ver sus propios pedidos
    if ($_SESSION['rol'] == ROL_PROVEEDOR) {
        return isset($pedido['id_proveedor']) && 
               $pedido['id_proveedor'] == $_SESSION['user_id'];
    }

    // Cliente solo puede ver sus propios pedidos
    if ($_SESSION['rol'] == ROL_CLIENTE) {
        return isset($pedido['id_cliente']) && 
               $pedido['id_cliente'] == $_SESSION['user_id'];
    }
    
    // Otros roles (Vendedor, Repartidor) pueden ver todos
    return true;
}

/**
 * Verifica si el usuario actual puede editar un pedido específico.
 * 
 * @param array $pedido Datos del pedido
 * @return bool
 */
function canEditOrder($pedido) {
    // Misma lógica que canViewOrder por ahora
    return canViewOrder($pedido);
}

/**
 * Verifica si el usuario actual puede crear datos de catálogo
 * (productos, stock, monedas, etc.)
 * 
 * @return bool
 */
function canCreateCatalogData() {
    $rol = $_SESSION['rol'] ?? $GLOBALS['API_USER_ROLE'] ?? null;
    if ($rol === null) {
        return false;
    }
    
    $allowedRoles = [ROL_ADMIN, ROL_PROVEEDOR];
    return in_array($rol, $allowedRoles);
}

/**
 * Verifica si el usuario actual es Super Admin.
 * 
 * @return bool
 */
function isSuperAdmin() {
    // Verificar en el rol principal
    if (isset($_SESSION['rol']) && $_SESSION['rol'] == ROL_ADMIN) {
        return true;
    }

    // Verificar en variables globales de API (JWT)
    if (isset($GLOBALS['API_USER_ROLE']) && $GLOBALS['API_USER_ROLE'] == ROL_ADMIN) {
        return true;
    }
    
    // Verificar en el array de roles (multi-rol)
    if (isset($_SESSION['roles']) && is_array($_SESSION['roles'])) {
        return in_array(ROL_ADMIN, $_SESSION['roles']);
    }
    
    return false;
}

/**
 * Verifica si el usuario actual es Proveedor.
 * 
 * @return bool
 */
function isProveedor() {
    // Verificar en el rol principal
    if (isset($_SESSION['rol']) && $_SESSION['rol'] == ROL_PROVEEDOR) {
        return true;
    }

    // Verificar en variables globales de API (JWT)
    if (isset($GLOBALS['API_USER_ROLE']) && $GLOBALS['API_USER_ROLE'] == ROL_PROVEEDOR) {
        return true;
    }
    
    // Verificar en el array de roles (multi-rol)
    if (isset($_SESSION['roles']) && is_array($_SESSION['roles'])) {
        return in_array(ROL_PROVEEDOR, $_SESSION['roles']);
    }

    // Verify by name explicitly
    if (isset($_SESSION['roles_nombres']) && is_array($_SESSION['roles_nombres'])) {
        return in_array(ROL_NOMBRE_PROVEEDOR, $_SESSION['roles_nombres'], true) 
               || in_array('Proveedor', $_SESSION['roles_nombres'], true);
    }
    
    return false;
}

/**
 * Verifica si el usuario actual es Repartidor (sin ser Admin).
 * 
 * @return bool
 */
function isRepartidor() {
    // 1. Verificar en variables globales de API (Prioridad)
    if (isset($GLOBALS['API_USER_ROLE']) && $GLOBALS['API_USER_ROLE'] == ROL_REPARTIDOR) {
        return true; // Un repartidor vía API suele ser solo repartidor
    }

    // 2. Verificar en sesión clásica
    if (isset($_SESSION['rol']) && $_SESSION['rol'] == ROL_REPARTIDOR) {
        if (isSuperAdmin()) return false;
        return true;
    }
    
    // 3. Verificar en array de roles (multi-rol sesión)
    if (isset($_SESSION['roles_nombres']) && is_array($_SESSION['roles_nombres'])) {
        $hasRepartidor = in_array(ROL_NOMBRE_REPARTIDOR, $_SESSION['roles_nombres'], true);
        $hasAdmin = in_array(ROL_NOMBRE_ADMIN, $_SESSION['roles_nombres'], true);
        
        return $hasRepartidor && !$hasAdmin;
    }
    
    return false;
}

/**
 * Verifica si el usuario actual es Vendedor.
 * 
 * @return bool
 */
function isVendedor() {
    $rol = $_SESSION['rol'] ?? $GLOBALS['API_USER_ROLE'] ?? null;
    return $rol == ROL_VENDEDOR;
}

/**
 * Verifica si el usuario actual es Cliente de Logística.
 * 
 * @return bool
 */
function isCliente() {
    // Verificar en el rol principal
    if (isset($_SESSION['rol']) && $_SESSION['rol'] == ROL_CLIENTE) {
        return true;
    }

    // Verificar en variables globales de API (JWT)
    if (isset($GLOBALS['API_USER_ROLE']) && $GLOBALS['API_USER_ROLE'] == ROL_CLIENTE) {
        return true;
    }
    
    // Verificar en el array de roles (multi-rol)
    if (isset($_SESSION['roles']) && is_array($_SESSION['roles'])) {
        return in_array(ROL_CLIENTE, $_SESSION['roles']);
    }

    if (isset($_SESSION['roles_nombres']) && is_array($_SESSION['roles_nombres'])) {
        // Fix: Check for literal 'Cliente' or 'cliente' in addition to the constant
        return in_array(ROL_NOMBRE_CLIENTE, $_SESSION['roles_nombres'], true) 
            || in_array('Cliente', $_SESSION['roles_nombres'], true)
            || in_array('cliente', $_SESSION['roles_nombres'], true);
    }
    
    return false;
}

/**
 * Obtiene el ID del proveedor para el usuario actual.
 * Si es proveedor, retorna su user_id. Si es admin, retorna null (puede elegir).
 * 
 * @return int|null
 */
function getProveedorIdForCurrentUser() {
    if (isProveedor()) {
        return $_SESSION['user_id'] ?? null;
    }
    return null; // Admin puede elegir cualquier proveedor
}

/**
 * Verifica si el usuario actual puede ver todos los proveedores
 * (para el select de proveedores en formularios).
 * 
 * @return bool
 */
function canSelectAnyProveedor() {
    return isSuperAdmin();
}

/**
 * Verifica si el usuario actual puede ver el listado completo de clientes
 * y seleccionar a qué cliente asignar un pedido.
 * Solo Administrador / SuperAdmin y Vendedor.
 *
 * @return bool
 */
function canSelectAnyCliente(): bool {
    return isAdmin() || isSuperAdmin() || isVendedor();
}

/**
 * Verifica si el usuario actual puede ver un producto específico.
 * Admin ve todos, Proveedor solo los suyos.
 * 
 * @param array $producto Datos del producto con 'id_usuario_creador'
 * @return bool
 */
function canViewProduct($producto) {
    // Admin puede ver todos
    if (isSuperAdmin()) {
        return true;
    }
    
    // Si no hay creador asignado (producto legacy), todos pueden verlo
    if (!isset($producto['id_usuario_creador']) || $producto['id_usuario_creador'] === null) {
        return true;
    }
    
    // Proveedor y Cliente solo pueden ver sus propios productos o los asignados
    $filtro = getIdUsuarioCreadorFilter();
    $cId = (int)$producto['id_usuario_creador'];

    if (is_array($filtro)) {
        return in_array($cId, $filtro, true);
    }
    
    if ($filtro !== null) {
        return $cId === $filtro;
    }
    
    return false;
}

/**
 * Verifica si el usuario actual puede editar un producto específico.
 * Admin puede editar todos, Proveedor solo los suyos.
 * 
 * @param array $producto Datos del producto con 'id_usuario_creador'
 * @return bool
 */
function canEditProduct($producto) {
    if (isSuperAdmin()) {
        return true;
    }
    
    // Si no hay creador asignado, solo admin puede editar (productos legacy)
    if (!isset($producto['id_usuario_creador']) || $producto['id_usuario_creador'] === null) {
        return isSuperAdmin();
    }
    
    $userId = getCurrentUserId();
    if ($userId === null) {
        return false;
    }
    
    $cId = (int)$producto['id_usuario_creador'];

    // Si el usuario es el propio creador/dueño
    if ($cId === (int)$userId) {
        return true;
    }

    // Proveedor/Cliente: verificar si el creador está dentro de sus usuarios permitidos
    $filtro = getIdUsuarioCreadorFilter();
    if (is_array($filtro)) {
        return in_array($cId, $filtro, true);
    }
    if ($filtro !== null) {
        return $cId === $filtro;
    }

    return false;
}

/**
 * Obtiene el ID de usuario para usar como filtro de productos.
 * Admin: null (sin filtro, ve todos)
 * Proveedor/Dueño tienda: su user_id (solo ve los suyos)
 * Cliente/Repartidor Logística: array de user_ids incluyendo los suyos y los de sus clientes asignados
 * 
 * @return int|array|null ID(s) de usuario para filtrar, o null para ver todos
 */
function getIdUsuarioCreadorFilter() {
    // Admin ve todos los productos
    if (isSuperAdmin()) {
        return null;
    }
    
    $userId = $_SESSION['user_id'] ?? $_SESSION['ID_Usuario'] ?? $GLOBALS['API_USER_ID'] ?? null;
    if (!$userId) return null;

    // Cliente de Logística (es el verdadero "Proveedor/Mensajería" en el negocio)
    // Ven los productos de los clientes a los que les manejan envíos.
    if (isCliente()) {
        try {
            require_once __DIR__ . '/../modelo/conexion.php';
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT DISTINCT id_cliente FROM pedidos WHERE id_proveedor = :id");
            $stmt->execute([':id' => $userId]);
            $clientesAsignados = $stmt->fetchAll(PDO::FETCH_COLUMN);
            
            $listaIds = array_map('intval', $clientesAsignados);
            $listaIds[] = (int)$userId;
            return array_unique($listaIds);
            
        } catch (Exception $e) {
            return (int)$userId;
        }
    }
    
    // Proveedor (es el verdadero "Dueño del Ecommerce/Cliente" en el negocio)
    // Solo ve sus propios productos.
    if (isProveedor()) {
        return (int)$userId;
    }
    
    return null;
}

/**
 * Obtiene el ID del usuario actual para auditoría y creación de registros.
 * Busca en sesión web y en variable global de API.
 * 
 * @return int|null
 */
function getCurrentUserId() {
    // Primero verificar variable global de API (desde JWT)
    if (isset($GLOBALS['API_USER_ID']) && is_numeric($GLOBALS['API_USER_ID'])) {
        return (int)$GLOBALS['API_USER_ID'];
    }
    
    // Luego verificar sesión web - Intentar varias claves comunes
    if (isset($_SESSION['user_id'])) {
        return (int)$_SESSION['user_id'];
    }
    if (isset($_SESSION['idUsuario'])) {
        return (int)$_SESSION['idUsuario'];
    }
    if (isset($_SESSION['ID_Usuario'])) {
        return (int)$_SESSION['ID_Usuario'];
    }
    
    return null;
}

/**
 * Alias para isSuperAdmin() - verificar si el usuario es administrador.
 * 
 * @return bool
 */
function isAdmin() {
    return isSuperAdmin();
}

/**
 * Verifica si un usuario (o el usuario actual en sesión) pertenece a cuentas EconGlobal.
 * Cubre Panamá, Uruguay, Guatemala y cualquier cuenta con 'econglobal' en nombre o email.
 *
 * @param int|null $userId
 * @return bool
 */
function isEconGlobalUser($userId = null): bool {
    $uid = (int)($userId ?: getCurrentUserId());
    $knownEconIds = [10, 21, 26, 39, 52, 53];
    if ($uid > 0 && in_array($uid, $knownEconIds, true)) {
        return true;
    }

    if (!$userId || $uid === getCurrentUserId()) {
        $sessNombre = $_SESSION['nombre'] ?? '';
        $sessEmail  = $_SESSION['email'] ?? '';
        if (stripos($sessNombre, 'econglobal') !== false || stripos($sessNombre, 'enconglobal') !== false || stripos($sessEmail, 'econglobal') !== false) {
            return true;
        }
    }

    if ($uid > 0) {
        static $cacheEcon = [];
        if (isset($cacheEcon[$uid])) {
            return $cacheEcon[$uid];
        }
        try {
            require_once __DIR__ . '/../modelo/conexion.php';
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT COUNT(*) FROM usuarios WHERE id = :id AND (nombre LIKE '%econglobal%' OR nombre LIKE '%enconglobal%' OR email LIKE '%econglobal%')");
            $stmt->execute([':id' => $uid]);
            $cacheEcon[$uid] = ((int)$stmt->fetchColumn() > 0);
            return $cacheEcon[$uid];
        } catch (\Throwable $t) {
            return false;
        }
    }

    return false;
}

/**
 * Verifica si un pedido pertenece a EconGlobal (por cliente o proveedor).
 *
 * @param array $pedido
 * @return bool
 */
function isEconGlobalOrder(array $pedido): bool {
    $idCliente = (int)($pedido['id_cliente'] ?? 0);
    $idProv = (int)($pedido['id_proveedor'] ?? 0);
    $knownEconIds = [10, 21, 26, 39, 52, 53];
    if (in_array($idCliente, $knownEconIds, true) || in_array($idProv, $knownEconIds, true)) {
        return true;
    }
    if (isEconGlobalUser($idCliente) || isEconGlobalUser($idProv)) {
        return true;
    }
    return false;
}

/**
 * Verifica si el usuario actual tiene permiso para ver el nombre del courier/transportista externo.
 * - Administrador: SIEMPRE puede ver el courier.
 * - Cuentas EconGlobal: SIEMPRE pueden ver el courier asignado.
 * - Otros roles (Cliente, Proveedor): Solo si tienen mostrar_courier = 1 en la tabla usuarios.
 *
 * @return bool
 */
function canViewCourier(): bool {
    if (isAdmin() || isEconGlobalUser()) {
        return true;
    }

    if (isset($_SESSION['mostrar_courier'])) {
        return (bool)$_SESSION['mostrar_courier'];
    }

    $userId = getCurrentUserId();
    if (!$userId) {
        return false;
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("SELECT mostrar_courier FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $val = (int)$stmt->fetchColumn();
        $_SESSION['mostrar_courier'] = $val;
        return (bool)$val;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Obtiene el alias personalizado del courier configurado para el usuario actual (si existe).
 *
 * @return string|null
 */
function getCourierAlias(): ?string {
    if (isset($_SESSION['alias_courier'])) {
        $a = trim((string)$_SESSION['alias_courier']);
        return $a !== '' ? $a : null;
    }

    $userId = getCurrentUserId();
    if (!$userId) {
        return null;
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("SELECT alias_courier FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $val = $stmt->fetchColumn();
        $_SESSION['alias_courier'] = $val ?: null;
        $a = trim((string)$val);
        return $a !== '' ? $a : null;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * Obtiene el nombre del courier que debe mostrarse según permisos y alias:
 * - Si no tiene permiso para ver courier o está vacío: retorna null.
 * - Si es Administrador: SIEMPRE retorna el nombre técnico real (ej. C807 Xpress).
 * - Si es Cliente con alias configurado: retorna el alias (ej. RutaEx Express).
 * - Si es Cliente sin alias: retorna el nombre técnico original.
 *
 * @param string|null $realCourier
 * @return string|null
 */
function getDisplayCourierName(?string $realCourier): ?string {
    if (!canViewCourier() || empty($realCourier)) {
        return null;
    }
    if (isAdmin()) {
        return $realCourier;
    }
    $alias = getCourierAlias();
    return !empty($alias) ? $alias : $realCourier;
}

/**
 * Asegura que la columna `mostrar_tracking` exista en la tabla `usuarios`
 * e inicializa los valores por defecto (0 = oculto por defecto igual que mostrar_courier,
 * 1 = visible para Uruguay IDs 52 y 53).
 *
 * @param \PDO $db
 * @return void
 */
function ensureMostrarTrackingColumn(\PDO $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $stmt = $db->query("SHOW COLUMNS FROM usuarios LIKE 'mostrar_tracking'");
        if (!$stmt || !$stmt->fetch()) {
            $db->exec("ALTER TABLE usuarios ADD COLUMN mostrar_tracking TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = puede ver numero de tracking; 0 = oculto'");
            $db->exec("UPDATE usuarios SET mostrar_tracking = 1, mostrar_courier = 1 WHERE email = 'proveedorrutaexteconglobaluyu@rutaexlatam.com' OR nombre LIKE '%Uruguay%' OR email LIKE '%econglobaluyu%'");
        }
    } catch (\Throwable $e) {
        // Silencioso en caso de permisos restringidos de DDL
    }
}

/**
 * Verifica si el usuario actual (o el indicado por $userId) tiene permiso para ver
 * el número/etiqueta de tracking (`numero_traking`).
 * - Administrador / SuperAdmin: SIEMPRE puede ver el tracking.
 * - Clientes / Proveedores: Controlado desde Admin en `usuarios.mostrar_tracking` (1 = visible, 0 = oculto).
 *
 * @param int|null $userId
 * @return bool
 */
function canViewTracking(?int $userId = null): bool {
    $currentUid = (int)getCurrentUserId();
    $uid = (int)($userId ?: $currentUid);

    if ($userId === null || $uid === $currentUid) {
        if (isAdmin() || isSuperAdmin()) {
            return true;
        }
    }

    if ($uid <= 0) {
        return false;
    }

    static $cacheTracking = [];
    if (isset($cacheTracking[$uid])) {
        return $cacheTracking[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        ensureMostrarTrackingColumn($db);

        $stmt = $db->prepare("SELECT mostrar_tracking, email, nombre FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row && array_key_exists('mostrar_tracking', $row) && $row['mostrar_tracking'] !== null) {
            $val = ((int)$row['mostrar_tracking']) === 1;
            $cacheTracking[$uid] = $val;
            if ($uid === $currentUid) {
                $_SESSION['mostrar_tracking'] = $val ? 1 : 0;
            }
            return $val;
        }
    } catch (\Throwable $e) {
        // Fallback seguro si aún no existe la columna
    }

    // Fallback en caso de que la consulta falle: permitir solo a Uruguay (52, 53)
    $defaultVal = in_array($uid, [52, 53], true);
    $cacheTracking[$uid] = $defaultVal;
    return $defaultVal;
}

/**
 * Verifica si el usuario actual (o el indicado por $userId) corresponde
 * exclusivamente al perfil del proveedor de Ya Llegó El Salvador ("Proovedor Yall-Ego El Salvador")
 * al que le pertenece la integración con C807 Xpress.
 *
 * @param int|null $userId
 * @return bool
 */
function isYallEgoElSalvadorProvider($userId = null): bool {
    $uid = (int)($userId ?: getCurrentUserId());
    if ($uid <= 0) {
        return false;
    }

    // Excluir explícitamente cuentas EconGlobal o administradores/clientes ecommerce
    if (isEconGlobalUser($uid)) {
        return false;
    }

    // Si estamos evaluando la sesión activa, asegurar que sea perfil de proveedor logístico (isCliente)
    if ($userId === null || $uid === (int)getCurrentUserId()) {
        if (!isCliente() || isSuperAdmin()) {
            return false;
        }
        $sessNombre = $_SESSION['nombre'] ?? '';
        $sessEmail  = $_SESSION['email'] ?? '';
        $normSess = strtolower(strtr($sessNombre . ' ' . $sessEmail, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u',
        ]));
        if (
            strpos($normSess, 'yall-ego') !== false ||
            strpos($normSess, 'yallego') !== false ||
            strpos($normSess, 'ya llego') !== false
        ) {
            return true;
        }
    }

    static $cacheYallEgo = [];
    if (isset($cacheYallEgo[$uid])) {
        return $cacheYallEgo[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("SELECT nombre, email FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $uid]);
        $uRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $normDb = strtolower(strtr(($uRow['nombre'] ?? '') . ' ' . ($uRow['email'] ?? ''), [
                'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
                'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u',
            ]));
            if (
                strpos($normDb, 'yall-ego') !== false ||
                strpos($normDb, 'yallego') !== false ||
                strpos($normDb, 'ya llego') !== false
            ) {
                $cacheYallEgo[$uid] = true;
                return true;
            }
        }
    } catch (\Throwable $t) {
        // continuar
    }

    $cacheYallEgo[$uid] = false;
    return false;
}

/**
 * Determina si el usuario actual (proveedor de mensajería o cliente con regla asociada)
 * tiene acceso a la pestaña de consulta y sincronización de estados de MailAmericas El Salvador.
 *
 * Aplica cuando:
 *  - El usuario tiene una regla activa hacia `mailamericas_sv`, OR
 *  - Es proveedor de mensajería que atiende pedidos de un cliente con regla `mailamericas_sv` activa, OR
 *  - Tiene pedidos despachados exitosamente hacia `mailamericas_sv` en `forwarding_log`.
 *
 * @param int|null $userId
 * @return bool
 */
function tieneAccesoMailAmericasSV($userId = null): bool {
    $uid = (int)($userId ?: getCurrentUserId());
    if ($uid <= 0) {
        return false;
    }

    static $cacheMlaSv = [];
    if (isset($cacheMlaSv[$uid])) {
        return $cacheMlaSv[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("
            SELECT 1 FROM (
                SELECT 1
                FROM forwarding_rules r
                INNER JOIN forwarding_providers p ON p.id = r.id_provider
                WHERE (p.slug = 'mailamericas_sv' OR p.slug LIKE '%mailamericas%')
                  AND p.activo = 1
                  AND r.activo = 1
                  AND r.id_cliente = :u1

                UNION

                SELECT 1
                FROM pedidos ped
                INNER JOIN forwarding_rules r2 ON r2.id_cliente = ped.id_cliente
                INNER JOIN forwarding_providers p2 ON p2.id = r2.id_provider
                WHERE (p2.slug = 'mailamericas_sv' OR p2.slug LIKE '%mailamericas%')
                  AND p2.activo = 1
                  AND r2.activo = 1
                  AND ped.id_proveedor = :u2

                UNION

                SELECT 1
                FROM pedidos ped3
                INNER JOIN forwarding_log fl3 ON fl3.id_pedido = ped3.id
                INNER JOIN forwarding_providers p3 ON p3.id = fl3.id_provider
                WHERE (p3.slug = 'mailamericas_sv' OR p3.slug LIKE '%mailamericas%')
                  AND fl3.status = 'success'
                  AND (ped3.id_proveedor = :u3 OR ped3.id_cliente = :u4)
                LIMIT 1
            ) sub
            LIMIT 1
        ");
        $stmt->execute([
            ':u1' => $uid,
            ':u2' => $uid,
            ':u3' => $uid,
            ':u4' => $uid,
        ]);
        $cacheMlaSv[$uid] = (bool)$stmt->fetchColumn();
        return $cacheMlaSv[$uid];
    } catch (\Throwable $t) {
        error_log("tieneAccesoMailAmericasSV error: " . $t->getMessage());
        $cacheMlaSv[$uid] = false;
        return false;
    }
}

/**
 * Asegura que la columna `puede_editar_pedidos` exista en la tabla `usuarios`
 * e inicializa los valores por defecto (0 = bloqueado por defecto para todos,
 * 1 = habilitado para Nuvo Nicaragua).
 *
 * @param \PDO $db
 * @return void
 */
function ensurePuedeEditarPedidosColumn(\PDO $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $stmt = $db->query("SHOW COLUMNS FROM usuarios LIKE 'puede_editar_pedidos'");
        if (!$stmt || !$stmt->fetch()) {
            $db->exec("ALTER TABLE usuarios ADD COLUMN puede_editar_pedidos TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = el cliente puede editar pedidos (API/Web) y agregar comentarios de seguimiento; 0 = bloqueado por defecto'");
            $db->exec("UPDATE usuarios SET puede_editar_pedidos = 1 WHERE email = 'nuvonicaragua@rutaexlatam.com'");
        }
    } catch (\Throwable $e) {
        // Silencioso en caso de permisos restringidos de DDL
    }
}

/**
 * Lista canónica de estados terminales en los que un cliente no puede editar pedidos.
 * (3=Entregado, 7=Devuelto, 14=Entregado-liquidado, 15=Devolución-entregado a bodega, 17=Cancelado)
 *
 * @return int[]
 */
function getTerminalOrderStatesForClientEdit(): array {
    return [3, 7, 14, 15, 17];
}

/**
 * Verifica si el usuario actual (o el indicado por $userId) tiene habilitado
 * el permiso para editar sus propios pedidos (API/Web) y agregar comentarios de seguimiento.
 * - Administrador / SuperAdmin: SIEMPRE permitido.
 * - Otros usuarios: Controlado en BD por `usuarios.puede_editar_pedidos` (1 = permitido, 0 = bloqueado por defecto).
 *
 * @param int|null $userId
 * @return bool
 */
function canClientEditOrders(?int $userId = null): bool {
    $currentUid = (int)getCurrentUserId();
    $uid = (int)($userId ?: $currentUid);

    if ($userId === null || $uid === $currentUid) {
        if (isAdmin() || isSuperAdmin()) {
            return true;
        }
    }

    if ($uid <= 0) {
        return false;
    }

    static $cacheEditPerm = [];
    if (isset($cacheEditPerm[$uid])) {
        return $cacheEditPerm[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        ensurePuedeEditarPedidosColumn($db);

        $stmt = $db->prepare("SELECT puede_editar_pedidos FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $uid]);
        $val = $stmt->fetchColumn();

        if ($val !== false && $val !== null) {
            $allowed = ((int)$val) === 1;
            $cacheEditPerm[$uid] = $allowed;
            if ($uid === $currentUid && isset($_SESSION)) {
                $_SESSION['puede_editar_pedidos'] = $allowed ? 1 : 0;
            }
            return $allowed;
        }
    } catch (\Throwable $e) {
        // Fallback seguro: bloqueado por defecto
    }

    $cacheEditPerm[$uid] = false;
    return false;
}

/**
 * IDs de estados de entrega protegidos contra cambios posteriores por usuarios no-Admin.
 * (3 = Entregado, 14 = Entregado – liquidado)
 *
 * @return int[]
 */
function getDeliveredLockedStates(): array {
    return [3, 14];
}

/**
 * Indica si un estado corresponde a un estado entregado protegido.
 *
 * @param int $estadoId
 * @return bool
 */
function isDeliveredLockedState(int $estadoId): bool {
    return in_array($estadoId, getDeliveredLockedStates(), true);
}

/**
 * Mensaje estándar cuando un usuario sin permisos intenta cambiar un pedido ya entregado.
 *
 * @return string
 */
function getDeliveredStateAdminOnlyMessage(): string {
    return 'Solo un Administrador puede cambiar el estado de un pedido que ya fue entregado.';
}

/**
 * Verifica si el actor actual puede cambiar un pedido desde su estado actual hacia un estado nuevo
 * cuando el estado actual es Entregado (3) o Entregado – liquidado (14).
 *
 * Regla:
 * - Si el estado actual NO es 3 ni 14, permite evaluar otras reglas de negocio.
 * - Si el estado nuevo es igual al estado actual, no hay transición de estado y se permite.
 * - Si el estado actual es 3 o 14 y el nuevo estado es distinto, SOLO el Administrador (ROL_ADMIN = 1)
 *   está autorizado a realizar la transición.
 *
 * @param int      $estadoActual
 * @param int      $estadoNuevo
 * @param int|null $actorUserRole Rol explícito (si el caller ya lo resolvió, p. ej. desde JWT)
 * @param int|null $actorUserId   ID del usuario (fallback cuando no existe sesión web ni rol API)
 * @return bool
 */
function canTransitionFromDeliveredState(
    int $estadoActual,
    int $estadoNuevo,
    ?int $actorUserRole = null,
    ?int $actorUserId = null
): bool {
    if (!isDeliveredLockedState($estadoActual)) {
        return true;
    }

    if ($estadoActual === $estadoNuevo) {
        return true;
    }

    $adminRoleId = defined('ROL_ADMIN') ? (int)ROL_ADMIN : 1;

    if ($actorUserRole !== null) {
        return ((int)$actorUserRole === $adminRoleId);
    }

    if (isSuperAdmin()) {
        return true;
    }

    if (
        isset($_SESSION['roles_nombres']) &&
        is_array($_SESSION['roles_nombres']) &&
        in_array(ROL_NOMBRE_ADMIN, $_SESSION['roles_nombres'], true)
    ) {
        return true;
    }

    $hasRoleContext = !empty($_SESSION['registrado'])
        || isset($_SESSION['rol'])
        || isset($_SESSION['roles'])
        || isset($_SESSION['roles_nombres'])
        || isset($GLOBALS['API_USER_ROLE']);

    if (!$hasRoleContext && $actorUserId !== null && $actorUserId > 0) {
        try {
            require_once __DIR__ . '/crm_roles.php';
            return isUserAdmin($actorUserId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    return false;
}

/**
 * Determina si el usuario actual (proveedor de mensajería o cliente con regla asociada)
 * tiene acceso a la gestión de pedidos pendientes/fallidos de reenvío hacia DovExpress.
 *
 * Aplica cuando:
 *  - El usuario tiene una regla activa hacia `dovexpress`, OR
 *  - Es proveedor de mensajería que atiende pedidos de un cliente con regla `dovexpress` activa, OR
 *  - Tiene pedidos con intentos previos en `forwarding_log` hacia un proveedor `dovexpress`.
 *
 * @param int|null $userId
 * @return bool
 */
function tieneAccesoDovExpress($userId = null): bool {
    $uid = (int)($userId ?: getCurrentUserId());
    if ($uid <= 0) {
        return false;
    }

    static $cacheDov = [];
    if (isset($cacheDov[$uid])) {
        return $cacheDov[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("
            SELECT 1 FROM (
                SELECT 1
                FROM forwarding_rules r
                INNER JOIN forwarding_providers p ON p.id = r.id_provider
                WHERE (p.slug = 'dovexpress' OR p.slug LIKE '%dovexpress%')
                  AND p.activo = 1
                  AND r.activo = 1
                  AND r.id_cliente = :u1

                UNION

                SELECT 1
                FROM pedidos ped
                INNER JOIN forwarding_rules r2 ON r2.id_cliente = ped.id_cliente
                INNER JOIN forwarding_providers p2 ON p2.id = r2.id_provider
                WHERE (p2.slug = 'dovexpress' OR p2.slug LIKE '%dovexpress%')
                  AND p2.activo = 1
                  AND r2.activo = 1
                  AND ped.id_proveedor = :u2

                UNION

                SELECT 1
                FROM pedidos ped3
                INNER JOIN forwarding_log fl3 ON fl3.id_pedido = ped3.id
                INNER JOIN forwarding_providers p3 ON p3.id = fl3.id_provider
                WHERE (p3.slug = 'dovexpress' OR p3.slug LIKE '%dovexpress%')
                  AND (ped3.id_proveedor = :u3 OR ped3.id_cliente = :u4)
                LIMIT 1
            ) sub
            LIMIT 1
        ");
        $stmt->execute([
            ':u1' => $uid,
            ':u2' => $uid,
            ':u3' => $uid,
            ':u4' => $uid,
        ]);
        $cacheDov[$uid] = (bool)$stmt->fetchColumn();
        return $cacheDov[$uid];
    } catch (\Throwable $t) {
        error_log("tieneAccesoDovExpress error: " . $t->getMessage());
        $cacheDov[$uid] = false;
        return false;
    }
}

/**
 * Verifica si el usuario actual tiene acceso a la integración HL Express:
 *  - No es exclusivamente el proveedor Yall-Ego El Salvador (C807).
 *  - Tiene regla activa con un proveedor `hlexpress`.
 *  - Es proveedor de mensajería de pedidos cuyo cliente tiene regla activa `hlexpress`.
 *  - Tiene pedidos con intentos previos en `forwarding_log` hacia un proveedor `hlexpress`.
 *
 * @param int|null $userId
 * @return bool
 */
function tieneAccesoHLExpress($userId = null): bool {
    $uid = (int)($userId ?: getCurrentUserId());
    if ($uid <= 0) {
        return false;
    }

    if (function_exists('isYallEgoElSalvadorProvider') && isYallEgoElSalvadorProvider($uid)) {
        return false;
    }

    static $cacheHl = [];
    if (isset($cacheHl[$uid])) {
        return $cacheHl[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("
            SELECT 1 FROM (
                SELECT 1
                FROM forwarding_rules r
                INNER JOIN forwarding_providers p ON p.id = r.id_provider
                WHERE (p.slug = 'hlexpress' OR p.slug LIKE '%hlexpress%')
                  AND p.activo = 1
                  AND r.activo = 1
                  AND r.id_cliente = :u1

                UNION

                SELECT 1
                FROM pedidos ped
                INNER JOIN forwarding_rules r2 ON r2.id_cliente = ped.id_cliente
                INNER JOIN forwarding_providers p2 ON p2.id = r2.id_provider
                WHERE (p2.slug = 'hlexpress' OR p2.slug LIKE '%hlexpress%')
                  AND p2.activo = 1
                  AND r2.activo = 1
                  AND ped.id_proveedor = :u2

                UNION

                SELECT 1
                FROM pedidos ped3
                INNER JOIN forwarding_log fl3 ON fl3.id_pedido = ped3.id
                INNER JOIN forwarding_providers p3 ON p3.id = fl3.id_provider
                WHERE (p3.slug = 'hlexpress' OR p3.slug LIKE '%hlexpress%')
                  AND (ped3.id_proveedor = :u3 OR ped3.id_cliente = :u4)
                LIMIT 1
            ) sub
            LIMIT 1
        ");
        $stmt->execute([
            ':u1' => $uid,
            ':u2' => $uid,
            ':u3' => $uid,
            ':u4' => $uid,
        ]);
        $cacheHl[$uid] = (bool)$stmt->fetchColumn();
        return $cacheHl[$uid];
    } catch (\Throwable $t) {
        error_log("tieneAccesoHLExpress error: " . $t->getMessage());
        $cacheHl[$uid] = false;
        return false;
    }
}

/**
 * Asegura que la columna `mostrar_informes` exista en la tabla `usuarios`
 * con valor por defecto 0 (desactivado para usuarios tipo Cliente).
 *
 * @param \PDO $db
 * @return void
 */
function ensureMostrarInformesColumn(\PDO $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $stmt = $db->query("SHOW COLUMNS FROM usuarios LIKE 'mostrar_informes'");
        if (!$stmt || !$stmt->fetch()) {
            $db->exec("ALTER TABLE usuarios ADD COLUMN mostrar_informes TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = usuario tipo Cliente puede ver el menú y los informes analíticos; 0 = oculto por defecto'");
        }
    } catch (\Throwable $e) {
        // Silencioso en caso de permisos restringidos de DDL
    }
}

/**
 * Verifica si el usuario actual (o el indicado por $userId) puede ver el menú
 * y acceder a los informes analíticos (/pedidos/informes/{estatus,region,producto,semana}).
 *
 * Nota sobre constantes históricas de roles (ver config/config.php):
 * - ROL_ADMIN (1)     = 'Administrador' → siempre permitido.
 * - ROL_PROVEEDOR (4) = 'Cliente' en BD → permitido solo si usuarios.mostrar_informes = 1.
 * - ROL_CLIENTE (5)   = 'Proveedor' en BD → mantiene acceso actual (sin cambios).
 * - Otros roles       → denegado.
 *
 * @param int|null $userId
 * @param bool     $bypassCache
 * @return bool
 */
function canViewInformes(?int $userId = null, bool $bypassCache = false): bool {
    $currentUid = (int)getCurrentUserId();
    $uid = (int)($userId ?: $currentUid);

    if ($userId === null || $uid === $currentUid) {
        if (isAdmin() || isSuperAdmin()) {
            return true;
        }
    }

    if ($uid <= 0) {
        return false;
    }

    static $cacheInformes = [];
    if (!$bypassCache && isset($cacheInformes[$uid])) {
        return $cacheInformes[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        ensureMostrarInformesColumn($db);

        $stmtRoles = $db->prepare("SELECT id_rol FROM usuarios_roles WHERE id_usuario = :id");
        $stmtRoles->execute([':id' => $uid]);
        $roleIds = array_map('intval', $stmtRoles->fetchAll(PDO::FETCH_COLUMN) ?: []);

        if (empty($roleIds) && $uid === $currentUid) {
            if (!empty($_SESSION['roles']) && is_array($_SESSION['roles'])) {
                $roleIds = array_map('intval', $_SESSION['roles']);
            } elseif (!empty($_SESSION['rol'])) {
                $roleIds = [(int)$_SESSION['rol']];
            }
        }

        $adminRoleId     = defined('ROL_ADMIN') ? (int)ROL_ADMIN : 1;
        $clienteDbRoleId = defined('ROL_PROVEEDOR') ? (int)ROL_PROVEEDOR : 4; // 'Cliente' en BD
        $provDbRoleId    = defined('ROL_CLIENTE') ? (int)ROL_CLIENTE : 5;     // 'Proveedor' en BD

        $allowed = false;
        if (in_array($adminRoleId, $roleIds, true)) {
            $allowed = true;
        } elseif (in_array($clienteDbRoleId, $roleIds, true)) {
            $stmt = $db->prepare("SELECT mostrar_informes FROM usuarios WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $uid]);
            $val = $stmt->fetchColumn();
            $allowed = ($val !== false && $val !== null && ((int)$val) === 1);
            if ($uid === $currentUid && isset($_SESSION)) {
                $_SESSION['mostrar_informes'] = $allowed ? 1 : 0;
            }
        } elseif (in_array($provDbRoleId, $roleIds, true)) {
            $allowed = true;
        }

        $cacheInformes[$uid] = $allowed;
        return $allowed;
    } catch (\Throwable $e) {
        error_log("canViewInformes error: " . $e->getMessage());
        $cacheInformes[$uid] = false;
        return false;
    }
}

/**
 * Aplica el filtro de propiedad (id_proveedor / id_cliente) en las consultas SQL
 * de los informes analíticos de pedidos según el rol numérico en BD.
 *
 * @param \PDO  $db
 * @param bool  $isAdmin
 * @param bool  $isProveedorExt  true si tiene rol 5 ('Proveedor' en BD / ROL_CLIENTE) → p.id_proveedor
 * @param bool  $isClienteExt    true si tiene rol 4 ('Cliente' en BD / ROL_PROVEEDOR) → p.id_cliente
 * @param int   $currUserId
 * @param int   $filterUserId    ID seleccionado por Admin en el filtro desplegable
 * @param array $where
 * @param array $params
 * @return void
 */
function applyInformesOwnershipFilter(
    \PDO $db,
    bool $isAdmin,
    bool $isProveedorExt,
    bool $isClienteExt,
    int $currUserId,
    int $filterUserId,
    array &$where,
    array &$params
): void {
    $clienteDbRoleId = defined('ROL_PROVEEDOR') ? (int)ROL_PROVEEDOR : 4; // 'Cliente' en BD
    $provDbRoleId    = defined('ROL_CLIENTE') ? (int)ROL_CLIENTE : 5;     // 'Proveedor' en BD

    if ($isAdmin && $filterUserId > 0) {
        $stmtRoles = $db->prepare("SELECT id_rol FROM usuarios_roles WHERE id_usuario = :id");
        $stmtRoles->execute([':id' => $filterUserId]);
        $targetRoles = array_map('intval', $stmtRoles->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $hasProv = in_array($provDbRoleId, $targetRoles, true);
        $hasCli  = in_array($clienteDbRoleId, $targetRoles, true);

        if ($hasProv && !$hasCli) {
            $where[]                 = 'p.id_proveedor = :id_proveedor';
            $params[':id_proveedor'] = $filterUserId;
        } elseif ($hasCli && !$hasProv) {
            $where[]               = 'p.id_cliente = :id_cliente';
            $params[':id_cliente'] = $filterUserId;
        } else {
            $where[]                        = '(p.id_proveedor = :id_proveedor OR p.id_cliente = :id_cliente_filtro)';
            $params[':id_proveedor']        = $filterUserId;
            $params[':id_cliente_filtro']   = $filterUserId;
        }
    } elseif (!$isAdmin && $isProveedorExt && $isClienteExt) {
        $where[]                 = '(p.id_proveedor = :id_proveedor OR p.id_cliente = :id_cliente)';
        $params[':id_proveedor'] = $currUserId;
        $params[':id_cliente']   = $currUserId;
    } elseif (!$isAdmin && $isProveedorExt) {
        $where[]                 = 'p.id_proveedor = :id_proveedor';
        $params[':id_proveedor'] = $currUserId;
    } elseif (!$isAdmin && $isClienteExt) {
        $where[]               = 'p.id_cliente = :id_cliente';
        $params[':id_cliente'] = $currUserId;
    } elseif (!$isAdmin) {
        $where[] = '1 = 0';
    }
}

/**
 * Asegura que el esquema para el control de selección y visibilidad de proveedores
 * exista en la base de datos:
 * - usuarios.puede_seleccionar_proveedor (TINYINT(1), default 0)
 * - usuarios.id_proveedor_fijo (INT(11), nullable)
 * - tabla usuario_proveedores_permitidos (id_usuario, id_proveedor)
 *
 * @param \PDO $db
 * @return void
 */
function ensureProveedorSelectionSchema(\PDO $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $stmtSel = $db->query("SHOW COLUMNS FROM usuarios LIKE 'puede_seleccionar_proveedor'");
        if (!$stmtSel || !$stmtSel->fetch()) {
            $db->exec("ALTER TABLE usuarios ADD COLUMN puede_seleccionar_proveedor TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = puede ver y seleccionar proveedores autorizados; 0 = desactivado por defecto'");
        }
        $stmtFijo = $db->query("SHOW COLUMNS FROM usuarios LIKE 'id_proveedor_fijo'");
        if (!$stmtFijo || !$stmtFijo->fetch()) {
            $db->exec("ALTER TABLE usuarios ADD COLUMN id_proveedor_fijo INT(11) NULL DEFAULT NULL COMMENT 'Proveedor fijo oculto aplicado automaticamente cuando puede_seleccionar_proveedor = 0 (opcional)'");
        }
        $db->exec("
            CREATE TABLE IF NOT EXISTS usuario_proveedores_permitidos (
                id_usuario INT(11) NOT NULL,
                id_proveedor INT(11) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id_usuario, id_proveedor),
                KEY idx_upp_proveedor (id_proveedor)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (\Throwable $e) {
        // Silencioso en caso de permisos restringidos de DDL
    }
}

/**
 * Helper interno: determina si un usuario es Administrador por ID.
 *
 * @param \PDO $db
 * @param int  $uid
 * @param int  $currentUid
 * @return bool
 */
function _isUserAdminById(\PDO $db, int $uid, int $currentUid): bool {
    if ($uid === $currentUid && (isAdmin() || isSuperAdmin())) {
        return true;
    }
    if ($uid <= 0) {
        return false;
    }
    $adminRoleId = defined('ROL_ADMIN') ? (int)ROL_ADMIN : 1;
    $stmt = $db->prepare("SELECT 1 FROM usuarios_roles WHERE id_usuario = :id AND id_rol = :adminRol LIMIT 1");
    $stmt->execute([':id' => $uid, ':adminRol' => $adminRoleId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Obtiene la lista de IDs de proveedores autorizados para un usuario.
 *
 * Valores de retorno:
 * - null   => Administrador: puede ver y seleccionar TODOS los proveedores.
 * - int[]  => Usuario con puede_seleccionar_proveedor = 1: lista estricta de IDs permitidos.
 * - []     => Desactivado (default) o sin proveedores asignados en la tabla pivote.
 *
 * @param int|null $userId
 * @param bool     $bypassCache
 * @return int[]|null
 */
function getAllowedProveedorIds(?int $userId = null, bool $bypassCache = false): ?array {
    $currentUid = (int)getCurrentUserId();
    $uid = (int)($userId ?: $currentUid);

    if ($userId === null || $uid === $currentUid) {
        if (isAdmin() || isSuperAdmin()) {
            return null;
        }
    }

    if ($uid <= 0) {
        return [];
    }

    static $cacheAllowedProv = [];
    if (!$bypassCache && array_key_exists($uid, $cacheAllowedProv)) {
        return $cacheAllowedProv[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        ensureProveedorSelectionSchema($db);

        if (_isUserAdminById($db, $uid, $currentUid)) {
            $cacheAllowedProv[$uid] = null;
            return null;
        }

        $stmt = $db->prepare("SELECT puede_seleccionar_proveedor FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $uid]);
        $flag = $stmt->fetchColumn();

        if ($flag === false || $flag === null || ((int)$flag) !== 1) {
            if ($uid === $currentUid && isset($_SESSION)) {
                $_SESSION['puede_seleccionar_proveedor'] = 0;
            }
            $cacheAllowedProv[$uid] = [];
            return [];
        }

        $stmtProv = $db->prepare("SELECT id_proveedor FROM usuario_proveedores_permitidos WHERE id_usuario = :id ORDER BY id_proveedor ASC");
        $stmtProv->execute([':id' => $uid]);
        $rawIds = $stmtProv->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static function ($v) {
            return $v > 0;
        })));

        if ($uid === $currentUid && isset($_SESSION)) {
            $_SESSION['puede_seleccionar_proveedor'] = 1;
        }

        $cacheAllowedProv[$uid] = $ids;
        return $ids;
    } catch (\Throwable $e) {
        error_log("getAllowedProveedorIds error: " . $e->getMessage());
        $cacheAllowedProv[$uid] = [];
        return [];
    }
}

/**
 * Indica si el usuario puede ver y seleccionar proveedores logísticos.
 * - Admin: SIEMPRE true.
 * - Otros: true únicamente si puede_seleccionar_proveedor = 1 Y tiene al menos 1 proveedor autorizado.
 *
 * @param int|null $userId
 * @param bool     $bypassCache
 * @return bool
 */
function canSelectProveedor(?int $userId = null, bool $bypassCache = false): bool {
    $allowed = getAllowedProveedorIds($userId, $bypassCache);
    return $allowed === null || count($allowed) > 0;
}

/**
 * Obtiene el proveedor fijo oculto configurado para un usuario cuando
 * puede_seleccionar_proveedor = 0.
 *
 * @param int|null $userId
 * @param bool     $bypassCache
 * @return int|null
 */
function getFixedProveedorIdForUser(?int $userId = null, bool $bypassCache = false): ?int {
    $currentUid = (int)getCurrentUserId();
    $uid = (int)($userId ?: $currentUid);

    if ($uid <= 0) {
        return null;
    }

    if (($userId === null || $uid === $currentUid) && (isAdmin() || isSuperAdmin())) {
        return null;
    }

    static $cacheFixedProv = [];
    if (!$bypassCache && array_key_exists($uid, $cacheFixedProv)) {
        return $cacheFixedProv[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        ensureProveedorSelectionSchema($db);

        if (_isUserAdminById($db, $uid, $currentUid)) {
            $cacheFixedProv[$uid] = null;
            return null;
        }

        $stmt = $db->prepare("SELECT puede_seleccionar_proveedor, id_proveedor_fijo FROM usuarios WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || ((int)($row['puede_seleccionar_proveedor'] ?? 0)) === 1) {
            $cacheFixedProv[$uid] = null;
            return null;
        }

        $fixedId = !empty($row['id_proveedor_fijo']) ? (int)$row['id_proveedor_fijo'] : null;
        if ($fixedId !== null && $fixedId > 0) {
            require_once __DIR__ . '/../modelo/pedido.php';
            if (!PedidosModel::esProveedor($fixedId)) {
                $fixedId = null;
            }
        } else {
            $fixedId = null;
        }

        if ($uid === $currentUid && isset($_SESSION)) {
            $_SESSION['id_proveedor_fijo'] = $fixedId;
        }

        $cacheFixedProv[$uid] = $fixedId;
        return $fixedId;
    } catch (\Throwable $e) {
        error_log("getFixedProveedorIdForUser error: " . $e->getMessage());
        $cacheFixedProv[$uid] = null;
        return null;
    }
}

/**
 * Retorna la lista de proveedores (filas completas) que el usuario actual (o $userId)
 * tiene permitido ver y seleccionar.
 *
 * @param int|null $userId
 * @param bool     $bypassCache
 * @return array
 */
function getAllowedProveedoresForCurrentUser(?int $userId = null, bool $bypassCache = false): array {
    require_once __DIR__ . '/../modelo/pedido.php';
    $allowedIds = getAllowedProveedorIds($userId, $bypassCache);
    if ($allowedIds === null) {
        return PedidosModel::obtenerProveedores();
    }
    if (empty($allowedIds)) {
        return [];
    }
    $todos = PedidosModel::obtenerProveedores();
    return array_values(array_filter($todos, static function ($p) use ($allowedIds) {
        return isset($p['id']) && in_array((int)$p['id'], $allowedIds, true);
    }));
}

/**
 * Verifica si un usuario tiene permitido asignar un ID de proveedor específico.
 *
 * @param int      $idProveedor
 * @param int|null $userId
 * @param bool     $bypassCache
 * @return bool
 */
function isProveedorAllowedForUser(int $idProveedor, ?int $userId = null, bool $bypassCache = false): bool {
    if ($idProveedor <= 0) {
        return false;
    }
    $allowedIds = getAllowedProveedorIds($userId, $bypassCache);
    if ($allowedIds === null) {
        return true;
    }
    return in_array($idProveedor, $allowedIds, true);
}

/**
 * Verifica si el usuario actual (o el indicado por $userId) tiene el rol 'Soporte'.
 *
 * @param int|null $userId
 * @return bool
 */
function isSoporte(?int $userId = null): bool {
    $currentUid = getCurrentUserId();
    $uid = $userId !== null ? (int)$userId : (int)$currentUid;

    if ($userId === null || ($currentUid !== null && $uid === (int)$currentUid)) {
        if (isset($_SESSION['roles_nombres']) && is_array($_SESSION['roles_nombres'])) {
            if (in_array(ROL_NOMBRE_SOPORTE, $_SESSION['roles_nombres'], true)) {
                return true;
            }
        }
        if (isset($_SESSION['rol_nombre']) && $_SESSION['rol_nombre'] === ROL_NOMBRE_SOPORTE) {
            return true;
        }
        if (isset($_SESSION['roles']) && is_array($_SESSION['roles'])) {
            if (in_array(ROL_SOPORTE, array_map('intval', $_SESSION['roles']), true)) {
                return true;
            }
        }
        if (isset($_SESSION['rol']) && (int)$_SESSION['rol'] === ROL_SOPORTE) {
            return true;
        }
    }

    if ($uid <= 0) {
        return false;
    }

    static $cacheSoporte = [];
    if (isset($cacheSoporte[$uid])) {
        return $cacheSoporte[$uid];
    }

    try {
        require_once __DIR__ . '/../modelo/conexion.php';
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("
            SELECT 1
            FROM usuarios_roles ur
            INNER JOIN roles r ON r.id = ur.id_rol
            WHERE ur.id_usuario = :uid
              AND (r.nombre_rol = :nombre OR r.id = :id_rol)
            LIMIT 1
        ");
        $stmt->execute([
            ':uid'    => $uid,
            ':nombre' => ROL_NOMBRE_SOPORTE,
            ':id_rol' => ROL_SOPORTE,
        ]);
        $cacheSoporte[$uid] = (bool)$stmt->fetchColumn();
        return $cacheSoporte[$uid];
    } catch (\Throwable $e) {
        $cacheSoporte[$uid] = false;
        return false;
    }
}

/**
 * Verifica si el usuario actual puede gestionar la mesa de ayuda (Soporte o Admin).
 *
 * @return bool
 */
function canManageHelpdesk(): bool {
    return isAdmin() || isSuperAdmin() || isSoporte();
}

/**
 * Verifica si el usuario actual puede ver un ticket de Helpdesk.
 * - Soporte / Admin: ven todos los tickets.
 * - Cualquier otro usuario: solo sus propios tickets.
 *
 * @param array $ticket
 * @return bool
 */
function canViewHelpdeskTicket(array $ticket): bool {
    if (canManageHelpdesk()) {
        return true;
    }
    $uid = getCurrentUserId();
    if (!$uid) {
        return false;
    }
    return isset($ticket['id_usuario_creador']) && (int)$ticket['id_usuario_creador'] === (int)$uid;
}






