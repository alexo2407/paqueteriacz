<?php
ob_start(); // Start buffering immediately to catch any spurious output/whitespace

// El ID del pedido se pasa desde el controlador
$id_pedido = $parametros[0] ?? null;

if (!$id_pedido) {
    echo "<div class='alert alert-danger'>No order ID provided.</div>";
    exit;
}

// Instanciar el controlador
$pedidoController = new PedidosController();

// Detectar rol y permisos de edición
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../utils/session.php';
start_secure_session();

$isAdminUser = isSuperAdmin();
$rolesNombres = $_SESSION['roles_nombres'] ?? [];
$sessionRol = (int)($_SESSION['rol'] ?? 0);
$sessionUserId = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
$isClientAccount = !$isAdminUser && !isVendedor() && (
    in_array('Cliente', $rolesNombres, true) ||
    in_array('cliente', $rolesNombres, true) ||
    $sessionRol === 4
);
$esModoClienteEditor = false;

if ($isClientAccount) {
    if (!canClientEditOrders($sessionUserId)) {
        header('Location: ' . RUTA_URL . 'pedidos/ver/' . $id_pedido);
        exit;
    }
    $esModoClienteEditor = true;
} elseif (!$isAdminUser && !isVendedor() && isProveedor()) {
    require __DIR__ . '/editar_proveedor.php';
    exit;
} elseif (!$isAdminUser && !isVendedor() && isCliente()) {
    header('Location: ' . RUTA_URL . 'pedidos/ver/' . $id_pedido);
    exit;
}

// Si el formulario fue enviado, procesa la actualización
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Clean any output generated so far (whitespace, includes, etc.)
    ob_clean();
    // guardarEdicion maneja la respuesta (JSON para AJAX, Redirect para normal) y termina la ejecución
    $pedidoController->guardarEdicion($_POST);
    exit;
}

if ($esModoClienteEditor) {
    $pedidoCheck = $pedidoController->obtenerPedido($id_pedido);
    $esDueno = $pedidoCheck && (
        ((int)($pedidoCheck['id_cliente'] ?? 0) === $sessionUserId) ||
        ((int)($pedidoCheck['id_proveedor'] ?? 0) === $sessionUserId)
    );
    $estaBloqueado = $pedidoCheck && !empty($pedidoCheck['bloqueado_edicion']) && (int)$pedidoCheck['bloqueado_edicion'] === 1;
    $esTerminal = $pedidoCheck && in_array((int)($pedidoCheck['id_estado'] ?? 0), getTerminalOrderStatesForClientEdit(), true);

    if (!$pedidoCheck || !$esDueno || $estaBloqueado || $esTerminal) {
        if (!$pedidoCheck) {
            set_flash('error', 'Pedido no encontrado.');
        } elseif (!$esDueno) {
            set_flash('error', 'Solo puedes editar tus propios pedidos.');
        } elseif ($estaBloqueado) {
            set_flash('error', 'Este pedido está bloqueado para edición.');
        } else {
            set_flash('error', 'No puedes editar un pedido en estado terminal.');
        }
        ob_end_clean();
        header('Location: ' . RUTA_URL . 'pedidos/ver/' . $id_pedido);
        exit;
    }
}

// Flush buffer and continue with normal page rendering
ob_end_flush();

include("vista/includes/header.php");

/*ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);*/

// Obtener listas para selects
try {
    $estados = $pedidoController->obtenerEstados();
} catch (Exception $e) {
    $estados = [];
}

try {
    // Listar usuarios con rol Repartidor para asignación
    $vendedores = $pedidoController->obtenerRepartidores();
} catch (Exception $e) {
    $vendedores = [];
}

try {
    $productos = $pedidoController->obtenerProductos();
} catch (Exception $e) {
    $productos = [];
}

try {
    $monedas = $pedidoController->obtenerMonedas();
} catch (Exception $e) {
    $monedas = [];
}

try {
    $puedeSeleccionarProveedor = canSelectProveedor();
    $proveedores = $puedeSeleccionarProveedor ? getAllowedProveedoresForCurrentUser() : [];
} catch (Exception $e) {
    $puedeSeleccionarProveedor = false;
    $proveedores = [];
}

try {
    $puedeSeleccionarCliente = canSelectAnyCliente();
    $clientes = $puedeSeleccionarCliente ? $pedidoController->obtenerClientes() : [];
} catch (Exception $e) {
    $puedeSeleccionarCliente = false;
    $clientes = [];
}

// Cargar países, departamentos, municipios y barrios para selects de dirección
require_once __DIR__ . '/../../../modelo/pais.php';
require_once __DIR__ . '/../../../modelo/departamento.php';
require_once __DIR__ . '/../../../modelo/municipio.php';
require_once __DIR__ . '/../../../modelo/barrio.php';
require_once __DIR__ . '/../../../modelo/moneda.php';
try { $paises = PaisModel::listar(); } catch (Exception $e) { $paises = []; }
try { $departamentosAll = DepartamentoModel::listarPorPais(null); } catch (Exception $e) { $departamentosAll = []; }
try { $municipiosAll = MunicipioModel::listarPorDepartamento(null); } catch (Exception $e) { $municipiosAll = []; }
try { $barriosAll = BarrioModel::listarPorMunicipio(null); } catch (Exception $e) { $barriosAll = []; }


// Obtener los datos del pedido
$pedido = $pedidoController->obtenerPedido($id_pedido);

if (!$pedido) {
    echo "<div class='alert alert-danger'>Order not found.</div>";
    exit;
}

// Detect user's local currency based on their country
require_once __DIR__ . '/../../../utils/session.php'; start_secure_session();
$monedaLocalUsuario = null;
$id_pais_usuario = $_SESSION['id_pais'] ?? $_SESSION['pais_id'] ?? null;
if (!$id_pais_usuario && isset($_SESSION['usuario_id'])) {
    require_once __DIR__ . '/../../../modelo/usuario.php';
    try {
        $usuarioData = (new UsuarioModel())->obtenerPorId($_SESSION['usuario_id']);
        if ($usuarioData && isset($usuarioData['id_pais'])) {
            $id_pais_usuario = $usuarioData['id_pais'];
        }
    } catch (Exception $e) {
        // Silently fail, will use default currency
    }
}
if ($id_pais_usuario) {
    try {
        $paisData = PaisModel::obtenerPorId($id_pais_usuario);
        if ($paisData && isset($paisData['id_moneda_local'])) {
            $monedaLocalUsuario = $paisData['id_moneda_local'];
        }
    } catch (Exception $e) {
        // Silently fail
    }
}
// Configuración de Códigos Postales por Performance
$idPaisEdicion = $pedido['id_pais'] ?? $id_pais_usuario;
$cpConfig = $pedidoController->obtenerConfiguracionCP($idPaisEdicion);
$useCpMap = $cpConfig['useCpMap'];
$totalCp = $cpConfig['total'];
$cpMapJson = json_encode($cpConfig['map']);

// Autocompletado Universal (Mapa Global)
$cpConfigGlobal = $pedidoController->obtenerConfiguracionCPGlobal();
$useGlobalMap = $cpConfigGlobal['useGlobalMap'];
$totalCpGlobal = $cpConfigGlobal['total'];
$cpGlobalMapJson = json_encode($cpConfigGlobal['globalMap']);
// If the previous non-AJAX edit submit failed, repopulate fields from session
$old_edit = $_SESSION['old_pedido_edit_' . $id_pedido] ?? null;
if (isset($_SESSION['old_pedido_edit_' . $id_pedido])) unset($_SESSION['old_pedido_edit_' . $id_pedido]);
if ($old_edit) {
    // override scalar values present in old edit
    $fieldsToCopy = ['numero_orden','destinatario','telefono','correo','direccion','zona','codigo_postal','code_city','comentario','fecha_entrega','peso','unidad_peso','bultos','latitud','longitud','precio_local','precio_usd','precio_total_local','precio_total_usd','tasa_conversion_usd','id_pais','id_departamento','id_municipio','id_barrio','proveedor','moneda','vendedor','estado'];
    foreach ($fieldsToCopy as $f) {
        if (isset($old_edit[$f])) $pedido[$f] = $old_edit[$f];
    }
    // override products array if provided
    if (isset($old_edit['productos']) && is_array($old_edit['productos'])) {
        $pedido['productos'] = $old_edit['productos'];
    }
    // override recolección from old edit if present
    if (isset($old_edit['recoleccion_presente'])) {
        if (!empty($old_edit['habilitar_recoleccion'])) {
            $pedido['recoleccion'] = [
                'id_pais' => $old_edit['recoleccion_id_pais'] ?? null,
                'id_departamento' => $old_edit['recoleccion_id_departamento'] ?? null,
                'id_municipio' => $old_edit['recoleccion_id_municipio'] ?? null,
                'direccion' => $old_edit['recoleccion_direccion'] ?? '',
                'contacto' => $old_edit['recoleccion_contacto'] ?? '',
                'telefono' => $old_edit['recoleccion_telefono'] ?? '',
                'referencia' => $old_edit['recoleccion_referencia'] ?? '',
            ];
        } else {
            $pedido['recoleccion'] = null;
        }
    }
}

// Si no tiene proveedor, asignar el primero por defecto solo para Admin
if ($isAdminUser && empty($pedido['id_proveedor']) && !empty($proveedores)) {
    $pedido['id_proveedor'] = $proveedores[0]['id'];
}
// Si no tiene moneda, preferir la moneda local del usuario, o el primero por defecto
if (empty($pedido['id_moneda'])) {
    if ($monedaLocalUsuario) {
        $pedido['id_moneda'] = $monedaLocalUsuario;
    } elseif (!empty($monedas)) {
        $pedido['id_moneda'] = $monedas[0]['id'];
    }
}

// CALCULAR PRECIOS TOTALES SI NO ES COMBO
// Si el pedido NO es combo, calcular el total desde los productos
if (empty($pedido['es_combo']) || $pedido['es_combo'] == 0) {
    $totalUsd = 0;
    
    // Sumar precio de cada producto
    if (!empty($pedido['productos']) && is_array($pedido['productos'])) {
        foreach ($pedido['productos'] as $item) {
            if (isset($item['id_producto']) && isset($item['cantidad'])) {
                // Buscar el producto para obtener su precio
                $productoEncontrado = null;
                foreach ($productos as $prod) {
                    if ((int)$prod['id'] === (int)$item['id_producto']) {
                        $productoEncontrado = $prod;
                        break;
                    }
                }
                
                if ($productoEncontrado && isset($productoEncontrado['precio_usd'])) {
                    $precioUnitario = (float)$productoEncontrado['precio_usd'];
                    $cantidad = (int)$item['cantidad'];
                    $totalUsd += $precioUnitario * $cantidad;
                }
            }
        }
    }
    
    // Si calculamos un total, actualizar los campos
    if ($totalUsd > 0) {
        // Obtener la tasa de la moneda seleccionada
        $tasaMoneda = 1;
        if (!empty($pedido['id_moneda'])) {
            foreach ($monedas as $mon) {
                if ((int)$mon['id'] === (int)$pedido['id_moneda']) {
                    $tasaMoneda = (float)($mon['tasa_usd'] ?? 1);
                    break;
                }
            }
        }
        
        // Calcular precio total local
        $totalLocal = $totalUsd * $tasaMoneda;
        
        // Actualizar los campos del pedido para mostrar en el formulario
        if (empty($pedido['precio_total_usd'])) {
            $pedido['precio_total_usd'] = number_format($totalUsd, 2, '.', '');
        }
        if (empty($pedido['precio_total_local'])) {
            $pedido['precio_total_local'] = number_format($totalLocal, 2, '.', '');
        }
        if (empty($pedido['tasa_conversion_usd'])) {
            $pedido['tasa_conversion_usd'] = number_format($tasaMoneda, 6, '.', '');
        }
    }
}

// Variables de apoyo para cabecera y resumen en modo cliente
$estadoNombreActual = $pedido['nombre_estado'] ?? 'Sin estado';
$estadoUpper = mb_strtoupper((string)$estadoNombreActual, 'UTF-8');
if (strpos($estadoUpper, 'ENTREGADO') !== false || strpos($estadoUpper, 'VENDIDO') !== false) {
    $estadoBadgeClass = 'bg-success';
} elseif (strpos($estadoUpper, 'LIQUIDADO') !== false) {
    $estadoBadgeClass = 'bg-dark';
} elseif (strpos($estadoUpper, 'CANCELADO') !== false || strpos($estadoUpper, 'RECHAZADO') !== false || strpos($estadoUpper, 'DEVUELTO') !== false || strpos($estadoUpper, 'DEVOLUCI') !== false) {
    $estadoBadgeClass = 'bg-danger';
} elseif (strpos($estadoUpper, 'RUTA') !== false || strpos($estadoUpper, 'TRANSITO') !== false || strpos($estadoUpper, 'TRÁNSITO') !== false) {
    $estadoBadgeClass = 'bg-info text-dark';
} elseif (strpos($estadoUpper, 'BODEGA') !== false) {
    $estadoBadgeClass = 'bg-primary';
} else {
    $estadoBadgeClass = 'bg-warning text-dark';
}

$tieneCoords = is_numeric($pedido['latitud'] ?? null) && is_numeric($pedido['longitud'] ?? null)
    && ((float)$pedido['latitud'] != 0.0 || (float)$pedido['longitud'] != 0.0);
$coordPreview = $tieneCoords
    ? number_format((float)$pedido['latitud'], 5) . ', ' . number_format((float)$pedido['longitud'], 5)
    : 'Sin coordenadas asignadas';

$monedaLabel = trim((string)($pedido['moneda_nombre'] ?? '') . (!empty($pedido['moneda_codigo']) ? ' (' . $pedido['moneda_codigo'] . ')' : ''));
if ($monedaLabel === '' && !empty($pedido['id_moneda']) && !empty($monedas)) {
    foreach ($monedas as $mon) {
        if ((int)$mon['id'] === (int)$pedido['id_moneda']) {
            $monedaLabel = trim((string)($mon['nombre'] ?? '') . (!empty($mon['codigo']) ? ' (' . $mon['codigo'] . ')' : ''));
            break;
        }
    }
}

// Detectar si el pedido/cliente tiene integración con HL Express para mostrar code_city
$codeCityVal = trim((string)($pedido['code_city'] ?? ''));
if ($codeCityVal === '0') {
    $codeCityVal = '';
}
$tieneIntegracionHL = false;
try {
    $courierStrEdit = (string)($pedido['courier_service'] ?? '');
    if (
        (stripos($courierStrEdit, 'hl') !== false && stripos($courierStrEdit, 'express') !== false) ||
        stripos($courierStrEdit, 'hlexpress') !== false
    ) {
        $tieneIntegracionHL = true;
    } else {
        require_once __DIR__ . '/../../../modelo/conexion.php';
        $dbHlEdit = (new Conexion())->conectar();
        $cidHlEdit = (int)($pedido['id_cliente'] ?? 0);
        $pidHlEdit = (int)($pedido['id'] ?? $id_pedido);
        $stHlEdit = $dbHlEdit->prepare("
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
        $stHlEdit->execute([':cid' => $cidHlEdit, ':pid' => $pidHlEdit]);
        $tieneIntegracionHL = (bool)$stHlEdit->fetchColumn();
    }
} catch (Throwable $eHlEdit) {
    // Silently continue
}
$mostrarCodeCity = $tieneIntegracionHL || $isAdminUser || ($codeCityVal !== '');
$aliasCourierEdit = getCourierAlias();
$courierRealEdit  = !empty($pedido['courier_service']) ? $pedido['courier_service'] : 'HL Express';
$courierBadgeEdit = !empty($aliasCourierEdit)
    ? $aliasCourierEdit
    : (getDisplayCourierName($courierRealEdit) ?: 'HL Express');

?>
<style>
.editar-pedido-card {
    border: none;
    border-radius: 16px;
    box-shadow: 0 4px 24px rgba(0,0,0,0.08);
    overflow: visible;
}
.editar-pedido-header {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    color: white;
    padding: 1.5rem 2rem;
    border-radius: 16px 16px 0 0;
}
.editar-pedido-header h3 {
    margin: 0;
    font-weight: 600;
}
.edit-section-card {
    border: 1px solid #e9ecef;
    border-radius: 12px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.03);
}
.btn-submit-order {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    border: none;
    padding: 0.65rem 1.75rem;
    font-weight: 600;
    border-radius: 10px;
    font-size: 0.95rem;
}
.btn-submit-order:hover {
    transform: translateY(-1px);
    box-shadow: 0 6px 20px rgba(11, 78, 162, 0.35);
}
.order-info-badge {
    background: rgba(255,255,255,0.2);
    padding: 0.4rem 0.85rem;
    border-radius: 50px;
    font-size: 0.85rem;
}
@media (min-width: 992px) {
    .edit-sidebar-sticky {
        position: sticky;
        top: calc(var(--navbar-height, 60px) + 1rem);
    }
}
.tracking-scroll-body {
    max-height: 480px;
    overflow-y: auto;
    padding-right: 0.25rem;
}
.sticky-save-bar {
    position: sticky;
    bottom: 0;
    z-index: 1020;
    background: rgba(255, 255, 255, 0.96);
    backdrop-filter: blur(8px);
    border-top: 1px solid #dee2e6;
    border-radius: 0 0 16px 16px;
    padding: 0.9rem 1.5rem;
    margin: 1.5rem -1.5rem -1.5rem -1.5rem;
    box-shadow: 0 -4px 16px rgba(0,0,0,0.06);
}
/* Override global estilos.css border-radius:30px dentro del formulario */
.editar-pedido-card .form-control,
.editar-pedido-card .form-select {
    border-radius: 10px !important;
}
.editar-pedido-card .input-group > .input-group-text:first-child {
    border-radius: 10px 0 0 10px !important;
}
.editar-pedido-card .input-group > .form-control:not(:first-child),
.editar-pedido-card .input-group > .form-select:not(:first-child) {
    border-top-left-radius: 0 !important;
    border-bottom-left-radius: 0 !important;
}
/* Tracking & Comment History */
.tracking-composer {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    padding: 0.75rem;
}
.tracking-composer .tracking-textarea {
    border-radius: 8px !important;
    border: 1px solid #cbd5e1;
    background: #ffffff;
    font-size: 0.875rem;
    line-height: 1.45;
    min-height: 68px;
    resize: vertical;
    padding: 0.5rem 0.75rem;
}
.tracking-composer .tracking-textarea:focus {
    border-color: #0B4EA2;
    box-shadow: 0 0 0 3px rgba(11, 78, 162, 0.12);
}
.tracking-btn-send {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    border: none;
    border-radius: 8px;
    padding: 0.35rem 0.9rem;
    font-size: 0.82rem;
    font-weight: 600;
    color: #ffffff;
    transition: opacity 0.15s ease, transform 0.15s ease;
}
.tracking-btn-send:hover:not(:disabled) {
    color: #ffffff;
    opacity: 0.94;
    transform: translateY(-1px);
}
.tracking-filter-bar {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 4px;
    background: #f1f5f9;
    padding: 4px;
    border-radius: 10px;
}
.tracking-filter-btn {
    border: none;
    background: transparent;
    color: #475569;
    font-size: 0.8rem;
    font-weight: 600;
    border-radius: 7px;
    padding: 0.42rem 0.6rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    transition: all 0.15s ease;
    cursor: pointer;
}
.tracking-filter-btn:hover:not(.active) {
    color: #0B4EA2;
    background: rgba(255, 255, 255, 0.55);
}
.tracking-filter-btn.active {
    background: #ffffff;
    color: #0B4EA2;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12);
}
.tracking-filter-count {
    font-size: 0.72rem;
    font-weight: 700;
    padding: 0.1rem 0.48rem;
    border-radius: 999px;
    background: #e2e8f0;
    color: #334155;
    line-height: 1.25;
}
.tracking-filter-btn.active .tracking-filter-count {
    background: #e0edff;
    color: #0B4EA2;
}
.tracking-timeline {
    position: relative;
    list-style: none;
    margin: 0;
    padding: 0.25rem 0 0.25rem 1.85rem;
}
.tracking-timeline::before {
    content: '';
    position: absolute;
    left: 11px;
    top: 12px;
    bottom: 12px;
    width: 2px;
    background: #e2e8f0;
    border-radius: 2px;
}
.tracking-timeline-item {
    position: relative;
    padding-bottom: 1rem;
}
.tracking-timeline-item:last-child {
    padding-bottom: 0.15rem;
}
.tracking-node {
    position: absolute;
    left: -1.85rem;
    top: 2px;
    width: 24px;
    height: 24px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 2px solid #ffffff;
    box-shadow: 0 0 0 1px #e2e8f0;
}
.tracking-node i {
    font-size: 0.74rem !important;
    line-height: 1;
    color: inherit !important;
}
.tracking-node-comment {
    background: #e0f2fe;
    color: #0284c7;
}
.tracking-node-status {
    background: #e0edff;
    color: #0B4EA2;
}
.tracking-item-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    flex-wrap: wrap;
}
.tracking-item-author {
    font-weight: 600;
    font-size: 0.85rem;
    color: #0f172a;
}
.tracking-item-meta {
    font-size: 0.74rem;
    color: #64748b;
    margin-top: 2px;
}
.tracking-state-pill {
    font-size: 0.69rem;
    font-weight: 600;
    padding: 0.18rem 0.52rem;
    border-radius: 999px;
    letter-spacing: 0.01em;
}
.tracking-comment-box {
    margin-top: 0.45rem;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-left: 3px solid #0284c7;
    border-radius: 8px;
    padding: 0.5rem 0.75rem;
    font-size: 0.855rem;
    color: #1e293b;
    line-height: 1.45;
    word-break: break-word;
}
.tracking-comment-box.is-status {
    border-left-color: #0B4EA2;
}
.tracking-empty {
    text-align: center;
    padding: 1.75rem 1rem;
    color: #64748b;
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: 10px;
    font-size: 0.85rem;
}
.tracking-empty i {
    display: block;
    font-size: 1.5rem !important;
    color: #94a3b8 !important;
    margin-bottom: 0.4rem;
}
</style>

<div class="container-fluid py-4">
    <div class="card editar-pedido-card">
        <div class="editar-pedido-header">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="bg-white bg-opacity-25 rounded-circle p-3">
                        <i class="bi bi-pencil-square fs-3"></i>
                    </div>
                    <div>
                        <h3>Editar Pedido</h3>
                        <p class="mb-0 opacity-75">Modifica los datos del pedido #<?= htmlspecialchars($pedido['numero_orden'] ?? $id_pedido) ?></p>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="badge <?= $estadoBadgeClass ?> rounded-pill px-3 py-2"><?= htmlspecialchars($estadoNombreActual) ?></span>
                    <span class="order-info-badge">
                        <i class="bi bi-hash me-1"></i>ID: <?= (int)$id_pedido ?>
                    </span>
                    <a href="<?= RUTA_URL ?>pedidos/listar" class="btn btn-sm btn-light bg-white bg-opacity-25 text-white border-0">
                        <i class="bi bi-arrow-left me-1"></i>Volver
                    </a>
                </div>
            </div>
        </div>
        
        <div class="card-body p-4">

            <?= $mensaje ?? '' ?>

            <?php if ($esModoClienteEditor): ?>
            <div class="alert alert-info d-flex align-items-center mb-4">
                <i class="bi bi-info-circle-fill fs-5 me-2"></i>
                <div>
                    <strong>Modo edición de cliente habilitado:</strong> Puedes modificar datos de contacto, entrega, ubicación, fecha de entrega, peso, bultos, comentarios y recolección. Los productos, precios, número de orden y estado están protegidos.
                </div>
            </div>
            <?php endif; ?>

            <div id="formErrors" class="alert alert-danger d-none" role="alert" tabindex="-1">
                <ul id="formErrorsList" class="mb-0"></ul>
            </div>

            <!-- FORM START (Single-page 2-column layout) -->
            <form id="formEditarPedido" method="POST" action="" data-client-mode="<?= $esModoClienteEditor ? '1' : '0' ?>">
                <?php 
                require_once __DIR__ . '/../../../utils/csrf.php';
                echo csrf_field(); 
                ?>
                <input type="hidden" name="id_pedido" value="<?= htmlspecialchars($pedido['id']) ?>">

                <div class="row g-4 align-items-start">
                    <!-- COLUMNA IZQUIERDA: SECCIONES EDITABLES -->
                    <div class="col-lg-8">

                        <!-- CARD 1: DESTINATARIO Y ENTREGA -->
                        <div class="card mb-4 edit-section-card">
                            <div class="card-body p-4">
                                <h5 class="mb-4 text-primary"><i class="bi bi-geo-alt me-2"></i>Destinatario y Entrega</h5>
                                <div class="row">
                                    <!-- Fila 1: Contacto -->
                                    <div class="col-md-4 mb-3">
                                        <label for="destinatario" class="form-label fw-bold">Nombre del Destinatario <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light"><i class="bi bi-person"></i></span>
                                            <input type="text" class="form-control" id="destinatario" name="destinatario" value="<?= htmlspecialchars($pedido['destinatario'] ?? '') ?>" required>
                                        </div>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label for="telefono" class="form-label fw-bold">Teléfono de Contacto <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light"><i class="bi bi-telephone"></i></span>
                                            <input type="tel" class="form-control" id="telefono" name="telefono" value="<?= htmlspecialchars($pedido['telefono'] ?? '') ?>" required>
                                        </div>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label for="correo" class="form-label fw-bold">Correo Electrónico</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light"><i class="bi bi-envelope"></i></span>
                                            <input type="email" class="form-control" id="correo" name="correo" maxlength="150" placeholder="correo@ejemplo.com" value="<?= htmlspecialchars($pedido['correo'] ?? '') ?>">
                                        </div>
                                    </div>

                                    <!-- Fila 2: Dirección exacta -->
                                    <div class="col-12 mb-3">
                                        <label for="direccion" class="form-label fw-bold">Dirección Exacta / Referencias <span class="text-danger">*</span></label>
                                        <textarea class="form-control" id="direccion" name="direccion" rows="2" required><?= htmlspecialchars($pedido['direccion'] ?? '') ?></textarea>
                                    </div>

                                    <!-- Fila 3: Código Postal, Código Ciudad (HL Express) y País -->
                                    <?php $colUbicacionClass = $mostrarCodeCity ? 'col-md-4' : 'col-md-6'; ?>
                                    <div class="<?= $colUbicacionClass ?> mb-3">
                                        <label for="codigo_postal" class="form-label fw-bold">Código Postal</label>
                                        <input type="text" class="form-control border-primary border-opacity-25" id="codigo_postal" name="codigo_postal" placeholder="Ej: 10101, 17008..." value="<?= htmlspecialchars($pedido['codigo_postal'] ?? '') ?>">
                                        <input type="hidden" name="id_codigo_postal" id="id_codigo_postal" value="<?= htmlspecialchars($pedido['id_codigo_postal'] ?? '') ?>">
                                        <div id="cp_status_container" class="mt-1">
                                            <span id="cp_badge" class="badge bg-secondary">Sin validar</span>
                                            <div id="cp_conflict_selector" class="mt-2" style="display:none;">
                                                <small class="text-info d-block mb-1">Este CP existe en varios países. Elige uno:</small>
                                                <div id="cp_conflict_options" class="d-flex flex-wrap gap-1"></div>
                                            </div>
                                            <small id="cp_helper" class="text-muted d-block mt-1" style="font-size: 0.75rem;">Se normalizará automáticamente (Mayúsculas, sin espacios/guiones).</small>
                                            <?php if (!$useGlobalMap && $totalCpGlobal > 2000): ?>
                                                <small class="text-warning d-block mt-1" style="font-size: 0.75rem;"><i class="bi bi-exclamation-triangle"></i> Autocompletado universal desactivado (alto volumen); se validará al guardar.</small>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php if ($mostrarCodeCity): ?>
                                    <div class="col-md-4 mb-3">
                                        <label for="code_city" class="form-label fw-bold">
                                            Código Ciudad
                                            <span class="badge bg-info text-dark ms-1" title="Usado por <?= htmlspecialchars($courierBadgeEdit) ?> como city_dane_code"><?= htmlspecialchars($courierBadgeEdit) ?></span>
                                        </label>
                                        <input type="text" class="form-control border-info border-opacity-50" id="code_city" name="code_city" maxlength="30" placeholder="Ej: 100075966" value="<?= htmlspecialchars($codeCityVal) ?>">
                                        <small class="text-muted d-block mt-1" style="font-size: 0.75rem;">Código numérico HL Express (<code>city_dane_code</code>, sin prefijo de país).</small>
                                        <?php if ($tieneIntegracionHL && $codeCityVal === ''): ?>
                                            <small class="text-warning d-block mt-1" style="font-size: 0.75rem;"><i class="bi bi-exclamation-triangle me-1"></i>Falta asignar el código de ciudad para generar la guía en HL Express.</small>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                    <div class="<?= $colUbicacionClass ?> mb-3">
                                        <label for="id_pais" class="form-label fw-bold">País</label>
                                        <select class="form-select select2-searchable" id="id_pais" name="id_pais">
                                            <option value="">Selecciona</option>
                                            <?php foreach ($paises as $p): ?>
                                                <option value="<?= (int)$p['id'] ?>" <?= (!empty($pedido['id_pais']) && (int)$pedido['id_pais'] === (int)$p['id']) ? 'selected' : '' ?>><?= htmlspecialchars($p['nombre']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <!-- Fila 4: Estructura geográfica -->
                                    <div class="col-md-4 mb-3">
                                        <label for="id_departamento" class="form-label fw-bold">Departamento</label>
                                        <select class="form-select select2-searchable" id="id_departamento" name="id_departamento">
                                            <option value="">Selecciona</option>
                                            <?php foreach ($departamentosAll as $d): ?>
                                                <option value="<?= (int)$d['id'] ?>" data-id-pais="<?= (int)($d['id_pais'] ?? 0) ?>" <?= (!empty($pedido['id_departamento']) && (int)$pedido['id_departamento'] === (int)$d['id']) ? 'selected' : '' ?>><?= htmlspecialchars($d['nombre']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label for="id_municipio" class="form-label fw-bold">Municipio</label>
                                        <select class="form-select select2-searchable" id="id_municipio" name="id_municipio">
                                            <option value="">Selecciona</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label for="id_barrio" class="form-label fw-bold">Barrio</label>
                                        <select class="form-select select2-searchable" id="id_barrio" name="id_barrio">
                                            <option value="">Selecciona</option>
                                        </select>
                                    </div>

                                    <!-- Fila 5: Zona y Disparador de Mapa Colapsable -->
                                    <div class="col-md-6 mb-3">
                                        <label for="zona" class="form-label fw-bold">Zona / Sector</label>
                                        <input type="text" class="form-control" id="zona" name="zona" placeholder="Ej: Zona 1 / Residencial / Sector..." maxlength="100" value="<?= htmlspecialchars($pedido['zona'] ?? '') ?>">
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label fw-bold">Ubicación GPS</label>
                                        <div class="bg-light border rounded p-2 d-flex justify-content-between align-items-center gap-2">
                                            <small id="coordPreviewText" class="text-muted font-monospace text-truncate"><?= htmlspecialchars($coordPreview) ?></small>
                                            <button type="button" class="btn btn-sm btn-outline-primary flex-shrink-0" id="btnToggleMapa" data-bs-toggle="collapse" data-bs-target="#collapseMapa" aria-expanded="false" aria-controls="collapseMapa">
                                                <i class="bi bi-map me-1"></i>Ver / ajustar en mapa
                                            </button>
                                        </div>
                                    </div>

                                    <!-- Fila 6: Contenedor colapsable de Coordenadas + Google Maps -->
                                    <div class="col-12">
                                        <div class="collapse mt-2" id="collapseMapa">
                                            <div class="border rounded p-3 bg-light">
                                                <div class="row g-2">
                                                    <div class="col-md-6">
                                                        <label for="latitud" class="form-label small text-muted mb-1">Latitud</label>
                                                        <input type="text" class="form-control form-control-sm" id="latitud" name="latitud" placeholder="Lat" value="<?= htmlspecialchars($pedido['latitud'] ?? '') ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label for="longitud" class="form-label small text-muted mb-1">Longitud</label>
                                                        <input type="text" class="form-control form-control-sm" id="longitud" name="longitud" placeholder="Lng" value="<?= htmlspecialchars($pedido['longitud'] ?? '') ?>">
                                                    </div>
                                                </div>
                                                <div id="map" style="width: 100%; height: 320px; border-radius: 8px;" class="border shadow-sm mt-2 bg-white"></div>
                                                <small class="text-muted mt-2 d-block"><i class="bi bi-info-circle me-1"></i> Puedes arrastrar el marcador en el mapa para ajustar la ubicación exacta.</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- CARD 2: DETALLES DEL PEDIDO Y ENVÍO -->
                        <div class="card mb-4 edit-section-card">
                            <div class="card-body p-4">
                                <h5 class="mb-4 text-primary"><i class="bi bi-clipboard-data me-2"></i>Detalles del Pedido y Envío</h5>

                                <?php if (!$esModoClienteEditor): ?>
                                <div class="row">
                                    <div class="col-md-4 mb-3">
                                        <label for="numero_orden" class="form-label fw-bold">Número de Orden</label>
                                        <input type="number" class="form-control" id="numero_orden" name="numero_orden" value="<?= htmlspecialchars($pedido['numero_orden']) ?>" required>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label for="moneda" class="form-label fw-bold">Moneda del Pedido</label>
                                        <select class="form-control select2-searchable" id="moneda" name="moneda" required data-placeholder="Seleccionar moneda...">
                                            <option value="">Selecciona una moneda</option>
                                            <?php foreach ($monedas as $moneda): 
                                                $isSelected = ((int)$pedido['id_moneda'] === (int)$moneda['id']);
                                            ?>
                                                <option value="<?= $moneda['id'] ?>" data-tasa="<?= htmlspecialchars($moneda['tasa_usd']) ?>" <?= $isSelected ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($moneda['nombre']) ?> (<?= htmlspecialchars($moneda['codigo']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if ($monedaLocalUsuario && (int)$pedido['id_moneda'] === (int)$monedaLocalUsuario): ?>
                                            <small class="form-text text-success"><i class="bi bi-check-circle"></i> Moneda local</small>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($isAdminUser || canViewCourier()): ?>
                                    <div class="col-md-4 mb-3">
                                        <label for="courier_service" class="form-label fw-bold">Courier Service</label>
                                        <input type="text" class="form-control" id="courier_service" name="courier_service"
                                               maxlength="100"
                                               placeholder="Ej: DHL, FedEx, UPS, Correos..."
                                               value="<?= htmlspecialchars($pedido['courier_service'] ?? '') ?>">
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                                <div class="mb-3">
                                    <label for="comentario" class="form-label fw-bold">Comentarios / Notas Internas</label>
                                    <textarea class="form-control" id="comentario" name="comentario" maxlength="500" rows="3"><?= htmlspecialchars($pedido['comentario'] ?? '') ?></textarea>
                                    <small class="form-text text-muted">Nota fija del pedido (se sobrescribe al guardar). Para agregar múltiples comentarios con fecha y usuario, usa el panel <strong>Seguimiento y Comentarios</strong> a la derecha.</small>
                                </div>

                                <div class="row">
                                    <div class="col-sm-6 col-md-3 mb-3 mb-md-0">
                                        <label for="fecha_entrega" class="form-label fw-bold">Fecha de Entrega</label>
                                        <input type="date" class="form-control" id="fecha_entrega" name="fecha_entrega" value="<?= htmlspecialchars(!empty($pedido['fecha_entrega']) ? date('Y-m-d', strtotime($pedido['fecha_entrega'])) : '') ?>">
                                    </div>
                                    <div class="col-sm-6 col-md-3 mb-3 mb-md-0">
                                        <label for="peso" class="form-label fw-bold">Peso</label>
                                        <input type="number" class="form-control" id="peso" name="peso" step="0.01" min="0" placeholder="Ej: 1.50" value="<?= htmlspecialchars($pedido['peso'] ?? '') ?>">
                                    </div>
                                    <div class="col-sm-6 col-md-3 mb-3 mb-sm-0">
                                        <label for="unidad_peso" class="form-label fw-bold">Unidad de Peso</label>
                                        <input type="text" class="form-control" id="unidad_peso" name="unidad_peso" maxlength="10" placeholder="Ej: kg, lb" value="<?= htmlspecialchars($pedido['unidad_peso'] ?? '') ?>">
                                    </div>
                                    <div class="col-sm-6 col-md-3">
                                        <label for="bultos" class="form-label fw-bold">Bultos</label>
                                        <input type="number" class="form-control" id="bultos" name="bultos" min="1" step="1" value="<?= htmlspecialchars($pedido['bultos'] ?? '1') ?>">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- CARD 3: DATOS DE RECOLECCIÓN (ORIGEN) -->
                        <?php 
                        $rec = $pedido['recoleccion'] ?? null; 
                        $tieneRecoleccion = !empty($rec);
                        ?>
                        <div class="card mb-4 edit-section-card">
                            <div class="card-body p-4">
                                <input type="hidden" name="recoleccion_presente" value="1">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h5 class="mb-0 text-primary">
                                        <i class="bi bi-box-arrow-up me-2"></i>Datos de Recolección (Origen)
                                    </h5>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="habilitar_recoleccion" name="habilitar_recoleccion" value="1" <?= $tieneRecoleccion ? 'checked' : '' ?>>
                                        <label class="form-check-label fw-bold user-select-none" for="habilitar_recoleccion">Habilitar Recolección</label>
                                    </div>
                                </div>
                                <p class="text-muted small mb-0">Activa esta opción si el paquete se recolecta en una dirección de origen específica (remitente/sucursal). Desmarca para retirar la recolección.</p>

                                <div id="seccion_recoleccion" class="mt-3" style="display: <?= $tieneRecoleccion ? 'block' : 'none' ?>;">
                                    <div class="row">
                                        <div class="col-md-4 mb-3">
                                            <label for="recoleccion_id_pais" class="form-label fw-bold">País de Recolección <span class="text-danger">*</span></label>
                                            <select class="form-select select2-recoleccion" id="recoleccion_id_pais" name="recoleccion_id_pais" data-placeholder="Selecciona país...">
                                                <option value="">Selecciona un país</option>
                                                <?php foreach ($paises as $p): ?>
                                                    <option value="<?= (int)$p['id'] ?>" <?= ($tieneRecoleccion && (int)($rec['id_pais'] ?? 0) === (int)$p['id']) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($p['nombre']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4 mb-3">
                                            <label for="recoleccion_id_departamento" class="form-label fw-bold">Departamento de Recolección <span class="text-danger">*</span></label>
                                            <select class="form-select select2-recoleccion" id="recoleccion_id_departamento" name="recoleccion_id_departamento" data-placeholder="Selecciona departamento...">
                                                <option value="">Selecciona un departamento</option>
                                            </select>
                                        </div>
                                        <div class="col-md-4 mb-3">
                                            <label for="recoleccion_id_municipio" class="form-label fw-bold">Municipio de Recolección <span class="text-danger">*</span></label>
                                            <select class="form-select select2-recoleccion" id="recoleccion_id_municipio" name="recoleccion_id_municipio" data-placeholder="Selecciona municipio...">
                                                <option value="">Selecciona un municipio</option>
                                            </select>
                                        </div>

                                        <div class="col-12 mb-3">
                                            <label for="recoleccion_direccion" class="form-label fw-bold">Dirección de Recolección <span class="text-danger">*</span></label>
                                            <textarea class="form-control" id="recoleccion_direccion" name="recoleccion_direccion" rows="2" placeholder="Dirección completa donde se recogerá el paquete"><?= htmlspecialchars($rec['direccion'] ?? '') ?></textarea>
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label for="recoleccion_contacto" class="form-label fw-bold">Persona o Negocio de Contacto</label>
                                            <input type="text" class="form-control" id="recoleccion_contacto" name="recoleccion_contacto" placeholder="Nombre de quien entrega el paquete" maxlength="150" value="<?= htmlspecialchars($rec['contacto'] ?? '') ?>">
                                        </div>

                                        <div class="col-md-6 mb-3">
                                            <label for="recoleccion_telefono" class="form-label fw-bold">Teléfono de Contacto</label>
                                            <input type="tel" class="form-control" id="recoleccion_telefono" name="recoleccion_telefono" placeholder="+50588888888" maxlength="30" value="<?= htmlspecialchars($rec['telefono'] ?? '') ?>">
                                        </div>

                                        <div class="col-12">
                                            <label for="recoleccion_referencia" class="form-label fw-bold">Punto de Referencia</label>
                                            <input type="text" class="form-control" id="recoleccion_referencia" name="recoleccion_referencia" placeholder="Ej: Portón azul, frente a gasolinera..." maxlength="255" value="<?= htmlspecialchars($rec['referencia'] ?? '') ?>">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <?php if (!$esModoClienteEditor): ?>
                        <!-- CARD 4 (SOLO ADMIN/VENDEDOR): PRODUCTOS Y PRECIOS -->
                        <div class="card mb-4 edit-section-card">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between align-items-center mb-4">
                                    <h5 class="mb-0 text-success"><i class="bi bi-bag me-2"></i>Detalle de Productos</h5>
                                    <button type="button" id="btnAddProducto" class="btn btn-success btn-sm"><i class="bi bi-plus-lg"></i> Agregar Item</button>
                                </div>

                                <div id="productosContainer" class="mb-4"></div>

                                <hr class="my-4">

                                <h5 class="mb-3 text-success"><i class="bi bi-cash-coin me-2"></i>Resumen Financiero</h5>

                                <div class="alert alert-light border mb-3">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="es_combo" name="es_combo" value="1" <?= (!empty($pedido['es_combo']) && $pedido['es_combo'] == 1) ? 'checked' : '' ?>>
                                        <label class="form-check-label user-select-none" for="es_combo">
                                            <strong>Modo Combo / Precio Cerrado</strong>
                                            <div class="text-muted small">Activar si se cobra un precio total único en lugar de por producto.</div>
                                        </label>
                                    </div>
                                </div>

                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="form-label fw-bold">Total (Moneda Local)</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-white"><i class="bi bi-cash"></i></span>
                                            <input type="number" class="form-control fw-bold" id="precio_total_local" name="precio_total_local" step="0.01" min="0" value="<?= htmlspecialchars($pedido['precio_total_local'] ?? $pedido['precio_local'] ?? '') ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Total (USD)</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-light"><i class="bi bi-currency-dollar"></i></span>
                                            <input type="number" class="form-control bg-light" id="precio_total_usd" name="precio_total_usd" step="0.01" readonly value="<?= htmlspecialchars($pedido['precio_total_usd'] ?? $pedido['precio_usd'] ?? '') ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Tasa Cambio</label>
                                        <input type="number" class="form-control bg-light text-muted" id="tasa_conversion_usd" name="tasa_conversion_usd" step="0.000001" readonly value="<?= htmlspecialchars($pedido['tasa_conversion_usd'] ?? '') ?>">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- CARD 5 (SOLO ADMIN/VENDEDOR): ASIGNACIÓN Y ESTADO -->
                        <div class="card mb-4 edit-section-card">
                            <div class="card-body p-4">
                                <h5 class="mb-4 text-warning"><i class="bi bi-gear me-2"></i>Asignación y Estado</h5>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label for="estado" class="form-label fw-bold">Estado Actual</label>
                                        <select class="form-control select2-searchable" id="estado" name="estado">
                                            <option value="">Selecciona un estado</option>
                                            <?php foreach ($estados as $estado): ?>
                                                <option value="<?= $estado['id'] ?>" <?= $pedido['id_estado'] == $estado['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($estado['nombre_estado']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="col-md-6 mb-3">
                                        <label for="proveedor" class="form-label fw-bold">Proveedor de Servicio</label>
                                        <?php if ($puedeSeleccionarProveedor): ?>
                                            <select class="form-control select2-searchable" id="proveedor" name="proveedor" required>
                                                <option value="">Selecciona un proveedor</option>
                                                <?php
                                                $provActualEnLista = false;
                                                foreach ($proveedores as $prov):
                                                    $isSelProv = ((int)$pedido['id_proveedor'] === (int)$prov['id']);
                                                    if ($isSelProv) $provActualEnLista = true;
                                                ?>
                                                    <option value="<?= (int)$prov['id'] ?>" <?= $isSelProv ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($prov['nombre']) ?><?= isset($prov['email']) && $prov['email'] ? ' — ' . htmlspecialchars($prov['email']) : '' ?>
                                                    </option>
                                                <?php endforeach; ?>
                                                <?php if (!$provActualEnLista && !empty($pedido['id_proveedor'])): ?>
                                                    <option value="<?= (int)$pedido['id_proveedor'] ?>" selected>
                                                        <?= ($isAdminUser || canViewCourier()) ? htmlspecialchars($pedido['proveedor_nombre'] ?? ('Proveedor #' . $pedido['id_proveedor'])) : 'Proveedor actual (mantener)' ?>
                                                    </option>
                                                <?php endif; ?>
                                            </select>
                                        <?php else: ?>
                                            <?php
                                            $provDisplayTxt = '';
                                            if (empty($pedido['id_proveedor'])) {
                                                $provDisplayTxt = 'Sin proveedor asignado';
                                            } elseif (canViewCourier()) {
                                                $provDisplayTxt = $pedido['proveedor_nombre'] ?? 'Asignado por administración';
                                            } else {
                                                $provDisplayTxt = 'Asignado por administración';
                                            }
                                            ?>
                                            <input type="hidden" id="proveedor" name="proveedor" value="<?= htmlspecialchars((string)($pedido['id_proveedor'] ?? '')) ?>">
                                            <input type="text" class="form-control" value="<?= htmlspecialchars($provDisplayTxt) ?>" disabled>
                                        <?php endif; ?>
                                    </div>

                                    <div class="col-md-6 mb-3 mb-md-0">
                                        <label for="cliente" class="form-label fw-bold">Cliente (Opcional)</label>
                                        <?php if ($puedeSeleccionarCliente): ?>
                                            <select class="form-control select2-searchable" id="cliente" name="id_cliente">
                                                <option value="">Sin Cliente asignado</option>
                                                <?php 
                                                $clienteExistenteEnLista = false;
                                                foreach ($clientes as $cli): 
                                                    $selected = ((int)($pedido['id_cliente'] ?? 0) === (int)$cli['id']);
                                                    if ($selected) $clienteExistenteEnLista = true;
                                                ?>
                                                    <option value="<?= (int)$cli['id'] ?>" <?= $selected ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars($cli['nombre']) ?><?= isset($cli['email']) && $cli['email'] ? ' — ' . htmlspecialchars($cli['email']) : '' ?>
                                                    </option>
                                                <?php endforeach; ?>
                                                
                                                <?php if (!$clienteExistenteEnLista && !empty($pedido['id_cliente'])): ?>
                                                    <option value="<?= (int)$pedido['id_cliente'] ?>" selected>
                                                        <?= htmlspecialchars($pedido['cliente_nombre'] ?? 'Cliente #' . $pedido['id_cliente']) ?> (Asignado)
                                                    </option>
                                                <?php endif; ?>
                                            </select>
                                        <?php else: ?>
                                            <?php
                                            $cliDisplayTxt = !empty($pedido['id_cliente'])
                                                ? ($pedido['cliente_nombre'] ?? ('Cliente #' . $pedido['id_cliente']))
                                                : 'Sin Cliente asignado';
                                            ?>
                                            <input type="hidden" id="cliente" name="id_cliente" value="<?= htmlspecialchars((string)($pedido['id_cliente'] ?? '')) ?>">
                                            <input type="text" class="form-control bg-light" value="<?= htmlspecialchars($cliDisplayTxt) ?>" disabled>
                                        <?php endif; ?>
                                    </div>

                                    <div class="col-md-6">
                                        <label for="vendedor" class="form-label fw-bold">Repartidor / Operador Asignado</label>
                                        <select class="form-control select2-searchable" id="vendedor" name="vendedor">
                                            <option value="">Sin Asignar</option>
                                            <?php foreach ($vendedores as $vendedor): ?>
                                                <option value="<?= $vendedor['id'] ?>" <?= $pedido['id_vendedor'] == $vendedor['id'] ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($vendedor['nombre']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if ($esModoClienteEditor && $puedeSeleccionarProveedor): ?>
                        <!-- CARD PROVEEDOR (MODO CLIENTE CON PERMISO) -->
                        <div class="card mb-4 edit-section-card">
                            <div class="card-header bg-white border-bottom py-3">
                                <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-building-check me-2"></i>Proveedor de Mensajería</h6>
                            </div>
                            <div class="card-body p-4">
                                <div class="row">
                                    <div class="col-md-8">
                                        <label for="proveedor" class="form-label fw-bold">Proveedor asignado</label>
                                        <select class="form-control select2-searchable" id="proveedor" name="proveedor" data-placeholder="Mantener proveedor actual...">
                                            <option value="">-- Mantener actual --</option>
                                            <?php
                                            $provActualClienteEnLista = false;
                                            foreach ($proveedores as $prov):
                                                $isSelProvCli = ((int)($pedido['id_proveedor'] ?? 0) === (int)$prov['id']);
                                                if ($isSelProvCli) $provActualClienteEnLista = true;
                                            ?>
                                                <option value="<?= (int)$prov['id'] ?>" <?= $isSelProvCli ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($prov['nombre']) ?><?= !empty($prov['email']) ? ' — ' . htmlspecialchars($prov['email']) : '' ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <?php if (!$provActualClienteEnLista && !empty($pedido['id_proveedor'])): ?>
                                                <option value="" selected>
                                                    <?= canViewCourier() ? htmlspecialchars(($pedido['proveedor_nombre'] ?? ('Proveedor #' . $pedido['id_proveedor'])) . ' (actual)') : 'Proveedor actual (mantener)' ?>
                                                </option>
                                            <?php endif; ?>
                                        </select>
                                        <div class="form-text">Solo puedes seleccionar proveedores autorizados para tu cuenta.</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                    </div>

                    <!-- COLUMNA DERECHA: RESUMEN (MODO CLIENTE) + TRACKING -->
                    <div class="col-lg-4">
                        <div class="edit-sidebar-sticky">

                            <?php if ($esModoClienteEditor): ?>
                            <!-- TARJETA A: RESUMEN SOLO LECTURA (MODO CLIENTE) -->
                            <div class="card mb-4 edit-section-card">
                                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-receipt me-2"></i>Resumen del Pedido</h6>
                                    <span class="badge bg-light text-dark border"><i class="bi bi-shield-lock me-1"></i>Protegido</span>
                                </div>
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="text-muted small">Número de Orden</span>
                                        <strong class="font-monospace">#<?= htmlspecialchars($pedido['numero_orden'] ?? $id_pedido) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="text-muted small">Estado Actual</span>
                                        <span class="badge <?= $estadoBadgeClass ?>"><?= htmlspecialchars($estadoNombreActual) ?></span>
                                    </div>
                                    <?php if ($monedaLabel !== ''): ?>
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="text-muted small">Moneda</span>
                                        <span class="small fw-semibold"><?= htmlspecialchars($monedaLabel) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (canViewCourier() && !empty($pedido['courier_service'])): ?>
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="text-muted small">Mensajería</span>
                                        <span class="small fw-semibold"><?= htmlspecialchars(getDisplayCourierName($pedido['courier_service']) ?? '') ?></span>
                                    </div>
                                    <?php endif; ?>

                                    <hr class="my-2">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="text-muted small fw-semibold">Productos</span>
                                        <?php if (!empty($pedido['es_combo']) && (int)$pedido['es_combo'] === 1): ?>
                                            <span class="badge bg-info text-dark">Combo / Precio Cerrado</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($pedido['productos']) && is_array($pedido['productos'])): ?>
                                    <ul class="list-group list-group-flush small mb-2">
                                        <?php foreach ($pedido['productos'] as $item):
                                            $qtyItem = (int)($item['cantidad'] ?? 1);
                                            $nomItem = trim((string)($item['nombre'] ?? ('Producto #' . ($item['id_producto'] ?? ''))));
                                        ?>
                                        <li class="list-group-item px-0 py-1 d-flex justify-content-between align-items-start border-0">
                                            <span><?= htmlspecialchars($nomItem) ?></span>
                                            <span class="badge bg-light text-dark border ms-2">×<?= $qtyItem ?></span>
                                        </li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php else: ?>
                                    <p class="text-muted small mb-2">Sin productos detallados.</p>
                                    <?php endif; ?>

                                    <hr class="my-2">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="text-muted small">Total (Moneda Local)</span>
                                        <strong class="text-dark"><?= htmlspecialchars(!empty($pedido['moneda_codigo']) ? $pedido['moneda_codigo'] . ' ' : '') ?><?= number_format((float)($pedido['precio_total_local'] ?? $pedido['precio_local'] ?? 0), 2) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="text-muted small">Total (USD)</span>
                                        <span class="small fw-semibold">$<?= number_format((float)($pedido['precio_total_usd'] ?? $pedido['precio_usd'] ?? 0), 2) ?></span>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- TARJETA B: SEGUIMIENTO Y COMENTARIOS -->
                            <?php
                            $puedeAgregarComentario = $isAdminUser || canClientEditOrders($sessionUserId);
                            ?>
                            <div class="card edit-section-card">
                                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                                    <h6 class="mb-0 fw-bold text-primary"><i class="bi bi-clock-history me-2"></i>Seguimiento y Comentarios</h6>
                                    <button type="button" id="btnRefreshHistorial" class="btn btn-sm btn-outline-secondary" title="Actualizar seguimiento">
                                        <i class="bi bi-arrow-clockwise"></i>
                                    </button>
                                </div>
                                <div class="card-body p-3">
                                    <?php if ($puedeAgregarComentario): ?>
                                    <div id="composerComentarioTracking" class="tracking-composer mb-3">
                                        <label for="nuevoComentarioTracking" class="form-label small fw-bold text-dark mb-1">Agregar comentario al historial</label>
                                        <textarea id="nuevoComentarioTracking" class="form-control tracking-textarea" rows="2" maxlength="1000" placeholder="Escribe un comentario (se guarda sin cambiar el estado)..."></textarea>
                                        <div class="d-flex justify-content-between align-items-center mt-2">
                                            <small id="contadorComentarioTracking" class="text-muted" style="font-size: 0.75rem;">0 / 1000</small>
                                            <button type="button" id="btnAgregarComentarioTracking" class="btn tracking-btn-send" title="Enviar (Ctrl + Enter)">
                                                <i class="bi bi-send me-1"></i>Agregar
                                            </button>
                                        </div>
                                    </div>
                                    <?php endif; ?>

                                    <div class="tracking-filter-bar mb-3" role="group" id="filtroHistorialGroup">
                                        <button type="button" class="tracking-filter-btn active" data-filter="all">
                                            <span>Todos</span>
                                            <span id="badgeCountTodos" class="tracking-filter-count">0</span>
                                        </button>
                                        <button type="button" class="tracking-filter-btn" data-filter="comentarios">
                                            <span>Solo comentarios</span>
                                            <span id="badgeCountComentarios" class="tracking-filter-count">0</span>
                                        </button>
                                    </div>

                                    <div id="historial-container" class="tracking-scroll-body">
                                        <div class="tracking-empty">
                                            <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                                            Cargando historial...
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>
                </div>

                <!-- BARRA INFERIOR FIJA DE GUARDADO -->
                <div class="sticky-save-bar d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="text-muted small">
                        <i class="bi bi-pencil me-1"></i>Editando pedido <strong>#<?= htmlspecialchars($pedido['numero_orden'] ?? $id_pedido) ?></strong>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <a href="<?= RUTA_URL ?>pedidos/ver/<?= (int)$id_pedido ?>" class="btn btn-outline-secondary btn-sm px-3">
                            <i class="bi bi-eye me-1"></i>Ver Detalle
                        </a>
                        <a href="<?= RUTA_URL ?>pedidos/listar" class="btn btn-outline-secondary px-3">Cancelar</a>
                        <button type="submit" id="btnGuardarPedido" class="btn btn-submit-order text-white px-4 shadow-sm">
                            <i class="bi bi-check-lg me-1"></i>Guardar Cambios
                        </button>
                    </div>
                </div>
            </form>
        </div><!-- /.card-body -->
    </div><!-- /.editar-pedido-card -->
</div><!-- /.container-fluid -->

<script>
// Carga, filtrado y publicación de comentarios en el Timeline de Seguimiento
(function() {
    const ordenId = <?= json_encode($id_pedido) ?>;
    let historialItemsCache = [];
    let historialFilter = 'all';

    function escapeHtmlText(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function isCommentItem(item) {
        return item && item.id_estado_anterior !== null && item.id_estado_anterior !== undefined
            && parseInt(item.id_estado_anterior, 10) === parseInt(item.id_estado_nuevo, 10);
    }

    function getBadgeColor(estado) {
        if (!estado) return 'secondary';
        const s = String(estado).toUpperCase();
        if (s.includes('ENTREGADO') || s.includes('VENDIDO')) return 'success';
        if (s.includes('CANCELADO') || s.includes('RECHAZADO') || s.includes('DEVUELTO')) return 'danger';
        if (s.includes('RUTA') || s.includes('TRANSITO')) return 'info text-dark';
        if (s.includes('BODEGA')) return 'primary';
        if (s.includes('AGENCIA') || s.includes('RETIRAR')) return 'warning text-dark';
        if (s.includes('DEVOLUCION') || s.includes('PENDIENTE') || s.includes('DOMICILIO')) return 'warning text-dark';
        if (s.includes('LIQUIDADO')) return 'dark';
        return 'secondary';
    }

    function getFriendlyDate(dateStr) {
        if (!dateStr) return '';
        let dtStr = String(dateStr);
        if (!dtStr.includes('Z')) {
            dtStr = dtStr.replace(' ', 'T') + 'Z';
        }
        const d = new Date(dtStr);
        if (isNaN(d.getTime())) return String(dateStr);
        const now = new Date();
        const diffSec = Math.floor((now - d) / 1000);

        const tz = 'America/Managua';
        const mesStr = d.toLocaleDateString('es-ES', { timeZone: tz, month: 'short' }).replace('.', '');
        const dDia = d.toLocaleDateString('es-ES', { timeZone: tz, day: 'numeric' });
        const dYear = d.toLocaleDateString('es-ES', { timeZone: tz, year: 'numeric' });
        const nowYear = now.toLocaleDateString('es-ES', { timeZone: tz, year: 'numeric' });

        const yearAppend = dYear !== nowYear ? ' ' + dYear : '';
        const dateFormatted = `${dDia} de ${mesStr}${yearAppend}, ` + d.toLocaleTimeString('en-US', { timeZone: tz, hour: 'numeric', minute: '2-digit', hour12: true }).toLowerCase();

        if (diffSec < 0) return dateFormatted;
        if (diffSec < 60) return `hace unos segundos (${dateFormatted})`;

        const diffMin = Math.floor(diffSec / 60);
        if (diffMin < 60) return `hace ${diffMin} minuto${diffMin === 1 ? '' : 's'} (${dateFormatted})`;

        const diffHour = Math.floor(diffMin / 60);
        if (diffHour < 24) return `hace ${diffHour} hora${diffHour === 1 ? '' : 's'} (${dateFormatted})`;

        const diffDay = Math.floor(diffHour / 24);
        if (diffDay === 1) return `ayer (${dateFormatted})`;
        if (diffDay < 7) return `hace ${diffDay} días (${dateFormatted})`;

        return dateFormatted;
    }

    function renderHistorialPedido() {
        const container = document.getElementById('historial-container');
        if (!container) return;

        const items = historialFilter === 'comentarios'
            ? historialItemsCache.filter(isCommentItem)
            : historialItemsCache;

        if (!items || items.length === 0) {
            const emptyMsg = historialFilter === 'comentarios'
                ? 'No hay comentarios registrados en el historial todavía.'
                : 'No hay cambios de estado registrados en el historial detallado.';
            const emptyIcon = historialFilter === 'comentarios' ? 'bi-chat-left-text' : 'bi-clock-history';
            container.innerHTML = `<div class="tracking-empty"><i class="bi ${emptyIcon}"></i>${escapeHtmlText(emptyMsg)}</div>`;
            return;
        }

        let html = '<ul class="tracking-timeline">';
        items.forEach(item => {
            const fecha = escapeHtmlText(getFriendlyDate(item.created_at));
            const usuario = escapeHtmlText(item.usuario_nombre || 'Sistema');
            const nombreAntRaw = item.estado_anterior_nombre || '';
            const nombreNuevoRaw = item.estado_nombre || '';
            const colorAnt = getBadgeColor(nombreAntRaw);
            const colorNuevo = getBadgeColor(nombreNuevoRaw);
            const esSoloComentario = isCommentItem(item);

            const nodeClass = esSoloComentario ? 'tracking-node-comment' : 'tracking-node-status';
            const nodeIcon = esSoloComentario ? 'bi-chat-left-text-fill' : 'bi-arrow-repeat';
            const estadoNuevo = `<span class="badge tracking-state-pill bg-${colorNuevo}">${escapeHtmlText(nombreNuevoRaw)}</span>`;
            const obsSafe = item.observaciones ? escapeHtmlText(item.observaciones).replace(/\r?\n/g, '<br>') : '';

            let headerHtml = '';
            let metaLine = '';
            let obsHtml = '';

            if (esSoloComentario) {
                headerHtml = `<div class="tracking-item-header"><span class="tracking-item-author">${usuario}</span>${estadoNuevo}</div>`;
                metaLine = fecha;
                obsHtml = obsSafe ? `<div class="tracking-comment-box">${obsSafe}</div>` : '';
            } else {
                const estadoAnt = nombreAntRaw
                    ? `<span class="badge tracking-state-pill bg-${colorAnt}">${escapeHtmlText(nombreAntRaw)}</span> <i class="bi bi-arrow-right text-muted mx-1"></i> `
                    : '';
                headerHtml = `<div class="tracking-item-header"><div class="d-flex align-items-center flex-wrap gap-1">${estadoAnt}${estadoNuevo}</div></div>`;
                metaLine = `${usuario} &middot; ${fecha}`;
                obsHtml = obsSafe ? `<div class="tracking-comment-box is-status">${obsSafe}</div>` : '';
            }

            html += `
                <li class="tracking-timeline-item">
                    <span class="tracking-node ${nodeClass}"><i class="bi ${nodeIcon}"></i></span>
                    ${headerHtml}
                    <div class="tracking-item-meta">${metaLine}</div>
                    ${obsHtml}
                </li>
            `;
        });
        html += '</ul>';
        container.innerHTML = html;
    }

    window.cargarHistorialPedido = function() {
        const container = document.getElementById('historial-container');
        if (!container) return;

        fetch('<?= RUTA_URL ?>pedidos/historial/' + ordenId, { credentials: 'same-origin' })
            .then(response => response.json())
            .then(res => {
                historialItemsCache = (res && res.success && Array.isArray(res.data)) ? res.data : [];
                const badgeTodos = document.getElementById('badgeCountTodos');
                const badgeCom = document.getElementById('badgeCountComentarios');
                if (badgeTodos) badgeTodos.textContent = String(historialItemsCache.length);
                if (badgeCom) badgeCom.textContent = String(historialItemsCache.filter(isCommentItem).length);
                renderHistorialPedido();
            })
            .catch(err => {
                console.error(err);
                container.innerHTML = '<div class="tracking-empty text-danger"><i class="bi bi-exclamation-triangle"></i>No se pudo cargar el historial.</div>';
            });
    };

    document.addEventListener('DOMContentLoaded', function() {
        window.cargarHistorialPedido();

        const btnRefresh = document.getElementById('btnRefreshHistorial');
        if (btnRefresh) {
            btnRefresh.addEventListener('click', function() {
                window.cargarHistorialPedido();
            });
        }

        const filterGroup = document.getElementById('filtroHistorialGroup');
        if (filterGroup) {
            filterGroup.querySelectorAll('button[data-filter]').forEach(btn => {
                btn.addEventListener('click', function() {
                    historialFilter = this.getAttribute('data-filter') || 'all';
                    filterGroup.querySelectorAll('button[data-filter]').forEach(b => b.classList.remove('active'));
                    this.classList.add('active');
                    renderHistorialPedido();
                });
            });
        }

        const textarea = document.getElementById('nuevoComentarioTracking');
        const counter = document.getElementById('contadorComentarioTracking');
        const btnAgregar = document.getElementById('btnAgregarComentarioTracking');

        if (textarea && counter) {
            textarea.addEventListener('input', function() {
                counter.textContent = textarea.value.length + ' / 1000';
            });
            textarea.addEventListener('keydown', function(e) {
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && btnAgregar) {
                    e.preventDefault();
                    btnAgregar.click();
                }
            });
        }

        if (btnAgregar && textarea) {
            btnAgregar.addEventListener('click', function() {
                const texto = textarea.value.trim();
                if (!texto) {
                    if (window.Swal && typeof window.Swal.fire === 'function') {
                        window.Swal.fire({ icon: 'warning', title: 'Comentario vacío', text: 'Escribe un comentario antes de enviar.' });
                    } else {
                        alert('Escribe un comentario antes de enviar.');
                    }
                    textarea.focus();
                    return;
                }

                const csrfInput = document.querySelector('#formEditarPedido input[name="csrf_token"]');
                const csrfToken = csrfInput ? csrfInput.value : '';

                const fd = new FormData();
                fd.append('id_pedido', String(ordenId));
                fd.append('comentario', texto);
                if (csrfToken) fd.append('csrf_token', csrfToken);

                const origHtml = btnAgregar.innerHTML;
                btnAgregar.disabled = true;
                btnAgregar.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Enviando...';

                fetch('<?= RUTA_URL ?>pedidos/agregarComentario', {
                    method: 'POST',
                    body: fd,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    credentials: 'same-origin'
                })
                .then(resp => resp.json().catch(() => ({ success: false, message: 'Respuesta inválida del servidor.' })))
                .then(data => {
                    btnAgregar.disabled = false;
                    btnAgregar.innerHTML = origHtml;

                    if (data && data.success) {
                        textarea.value = '';
                        if (counter) counter.textContent = '0 / 1000';
                        if (window.Swal && typeof window.Swal.fire === 'function') {
                            window.Swal.fire({
                                icon: 'success',
                                title: 'Comentario agregado al historial',
                                toast: true,
                                position: 'top-end',
                                showConfirmButton: false,
                                timer: 2000
                            });
                        }
                        window.cargarHistorialPedido();
                    } else {
                        const errMsg = (data && data.message) ? data.message : 'No fue posible agregar el comentario.';
                        if (window.Swal && typeof window.Swal.fire === 'function') {
                            window.Swal.fire({ icon: 'error', title: 'Error', text: errMsg });
                        } else {
                            alert(errMsg);
                        }
                    }
                })
                .catch(err => {
                    btnAgregar.disabled = false;
                    btnAgregar.innerHTML = origHtml;
                    console.error('Error agregando comentario:', err);
                    if (window.Swal && typeof window.Swal.fire === 'function') {
                        window.Swal.fire({ icon: 'error', title: 'Error de red', text: 'No se pudo conectar con el servidor.' });
                    } else {
                        alert('Error de conexión al guardar el comentario.');
                    }
                });
            });
        }
    });
})();
</script>

<script>
// Sync first product row into legacy hidden inputs for compatibility (editar - Admin/Vendedor)
(function(){
    const form = document.getElementById('formEditarPedido');
    if (!form || form.dataset.clientMode === '1') return;
    // create hidden legacy inputs if not present
    if (!document.getElementById('producto_id')) {
        const hidProd = document.createElement('input'); hidProd.type = 'hidden'; hidProd.id = 'producto_id'; hidProd.name = 'producto_id'; form.appendChild(hidProd);
    }
    if (!document.getElementById('cantidad_producto')) {
        const hidQty = document.createElement('input'); hidQty.type = 'hidden'; hidQty.id = 'cantidad_producto'; hidQty.name = 'cantidad_producto'; form.appendChild(hidQty);
    }
    form.addEventListener('submit', function(){
        const firstRow = document.querySelector('#productosContainer .producto-row');
        const hidProd = document.getElementById('producto_id');
        const hidQty = document.getElementById('cantidad_producto');
        if (!hidProd || !hidQty) return;
        if (!firstRow) { hidProd.value = ''; hidQty.value = ''; return; }
        const sel = firstRow.querySelector('.producto-select');
        const qty = firstRow.querySelector('.producto-cantidad');
        hidProd.value = sel ? sel.value : '';
        hidQty.value = qty ? qty.value : '';
    });
})();
</script>
<script src="https://maps.googleapis.com/maps/api/js?key=<?= API_MAP ?>&callback=initMap" async defer></script>
<script>
// Google Maps con inicialización diferida dentro del collapse #collapseMapa
(function() {
    let map = null;
    let marker = null;
    let googleMapsReady = false;

    function refreshCoordPreview() {
        const preview = document.getElementById('coordPreviewText');
        const latInput = document.getElementById('latitud');
        const lngInput = document.getElementById('longitud');
        if (!preview || !latInput || !lngInput) return;

        const lat = parseFloat(latInput.value);
        const lng = parseFloat(lngInput.value);
        if (!isNaN(lat) && !isNaN(lng) && (lat !== 0 || lng !== 0)) {
            preview.textContent = lat.toFixed(5) + ', ' + lng.toFixed(5);
        } else {
            preview.textContent = 'Sin coordenadas asignadas';
        }
    }

    function updateMapPosition() {
        refreshCoordPreview();
        if (!map || !marker) return;
        const lat = parseFloat(document.getElementById('latitud').value);
        const lng = parseFloat(document.getElementById('longitud').value);
        if (!isNaN(lat) && !isNaN(lng)) {
            const newPosition = { lat: lat, lng: lng };
            marker.setPosition(newPosition);
            map.setCenter(newPosition);
        }
    }

    function ensureMapInitialized() {
        if (!googleMapsReady || typeof google === 'undefined' || !google.maps) return;
        const mapEl = document.getElementById('map');
        const latEl = document.getElementById('latitud');
        const lngEl = document.getElementById('longitud');
        if (!mapEl || !latEl || !lngEl) return;

        if (!map) {
            const initialPosition = {
                lat: parseFloat(latEl.value) || 12.13282,
                lng: parseFloat(lngEl.value) || -86.2504
            };
            map = new google.maps.Map(mapEl, {
                center: initialPosition,
                zoom: 15
            });
            marker = new google.maps.Marker({
                position: initialPosition,
                map: map,
                draggable: true
            });
            marker.addListener('dragend', function(event) {
                const position = event.latLng;
                latEl.value = position.lat();
                lngEl.value = position.lng();
                refreshCoordPreview();
            });
        } else {
            google.maps.event.trigger(map, 'resize');
            if (marker) {
                map.setCenter(marker.getPosition());
            }
        }
    }

    window.initMap = function() {
        googleMapsReady = true;
        const col = document.getElementById('collapseMapa');
        if (col && col.classList.contains('show')) {
            ensureMapInitialized();
        }
    };

    document.addEventListener('DOMContentLoaded', function() {
        const latEl = document.getElementById('latitud');
        const lngEl = document.getElementById('longitud');
        if (latEl) latEl.addEventListener('input', updateMapPosition);
        if (lngEl) lngEl.addEventListener('input', updateMapPosition);

        const col = document.getElementById('collapseMapa');
        const btn = document.getElementById('btnToggleMapa');
        if (col) {
            col.addEventListener('shown.bs.collapse', function() {
                if (btn) btn.innerHTML = '<i class="bi bi-chevron-up me-1"></i>Ocultar mapa';
                ensureMapInitialized();
            });
            col.addEventListener('hidden.bs.collapse', function() {
                if (btn) btn.innerHTML = '<i class="bi bi-map me-1"></i>Ver / ajustar en mapa';
            });
        }
    });
})();
</script>

<script>
// Validación para el formulario de edición (tiempo real y submit)
function setInvalidEd(el, msg) {
    if (!el) return;
    el.classList.remove('is-valid');
    el.classList.add('is-invalid');
    const fb = el.parentElement.querySelector('.invalid-feedback');
    if (fb && msg) fb.textContent = msg;
}
function clearInvalidEd(el) {
    if (!el) return;
    el.classList.remove('is-invalid');
    el.classList.add('is-valid');
}

function validarTelefonoEd(value) {
    return /^\d{8,15}$/.test(value);
}

function validarDecimalEd(value) {
    return !isNaN(parseFloat(value)) && isFinite(value);
}

function validarFormularioEditar() {
    let valid = true;
    const fields = [
        {id:'destinatario', fn: v => v.trim().length >= 2, msg: 'Por favor, ingresa un nombre válido.'},
        {id:'telefono', fn: v => validarTelefonoEd(v), msg: 'Teléfono inválido (8-15 dígitos).'},
        {id:'producto_id', fn: v => v.trim().length > 0, msg: 'Por favor, selecciona un producto.'},
        {id:'cantidad_producto', fn: v => v === '' || (Number.isInteger(Number(v)) && Number(v) >= 1), msg: 'La cantidad debe ser al menos 1 si se proporciona.'},
        {id:'precio_local', fn: v => v === '' || validarDecimalEd(v), msg: 'Precio local inválido.'},
        {id:'direccion', fn: v => v.trim().length > 5, msg: 'Dirección demasiado corta.'},
        {id:'latitud', fn: v => validarDecimalEd(v), msg: 'Latitud inválida.'},
        {id:'longitud', fn: v => validarDecimalEd(v), msg: 'Longitud inválida.'}
    ];

    for (const f of fields) {
        const el = document.getElementById(f.id);
        const val = el ? el.value : '';
        if (!f.fn(val)) {
            setInvalidEd(el, f.msg);
            if (valid) el.focus();
            valid = false;
        } else {
            clearInvalidEd(el);
        }
    }

    return valid;
}
</script>

<script>
// Real-time listeners - simplified version for editar
document.addEventListener('DOMContentLoaded', function() {
    // La lógica de cálculo de precios ahora se maneja en el script de productos dinámicos
    // Este código se mantiene para compatibilidad con validaciones
});

</script>

<script src="<?= RUTA_URL ?>js/pedidos-validation.js?v=<?= time() ?>"></script>

<script>
// Dynamic products rows for editar.php
(function(){
    const productos = <?php echo json_encode(array_map(function($p){
        return [ 
            'id' => (int)$p['id'], 
            'nombre' => $p['nombre'], 
            'marca' => $p['marca'] ?? '', 
            'stock' => isset($p['stock_total']) ? (int)$p['stock_total'] : 0, 
            'precio_usd' => isset($p['precio_usd']) ? $p['precio_usd'] : null,
            'id_usuario_creador' => $p['id_usuario_creador'] ?? null 
        ];
    }, $productos)); ?>;

    const existingItems = <?php echo json_encode($pedido['productos'] ?? []); ?>;
    
    // Detectar si el usuario actual es Admin
    const esAdmin = <?php 
        require_once __DIR__ . '/../../../utils/permissions.php';
        echo isSuperAdmin() ? 'true' : 'false'; 
    ?>;
    const esModoClienteEditor = <?= $esModoClienteEditor ? 'true' : 'false' ?>;

    const productosContainer = document.getElementById('productosContainer');
    if (esModoClienteEditor || !productosContainer) return;

    const btnAdd = document.getElementById('btnAddProducto');
    const precioTotalLocalInput = document.getElementById('precio_total_local');
    const precioTotalUsdInput = document.getElementById('precio_total_usd');
    const tasaConversionInput = document.getElementById('tasa_conversion_usd');
    const monedaSelect = document.getElementById('moneda');
    const proveedorSelect = document.getElementById('proveedor');

    function escapeHtml(s) { if (!s) return ''; return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

    function makeProductOptions(selectedId) {
        let opts = '<option value="">Selecciona un producto</option>';
        const idProveedorSeleccionado = proveedorSelect ? parseInt(proveedorSelect.value) : null;

        // Solo requerir proveedor para usuarios no-admin
        if (!esAdmin && !idProveedorSeleccionado) {
            opts += '<option value="" disabled>Selecciona un proveedor primero</option>';
            return opts;
        }

        // ADMIN ve TODOS los productos, Proveedor solo los suyos
        let productosFiltrados;
        if (esAdmin) {
            // Admin: mostrar todos los productos siempre
            productosFiltrados = productos;
        } else {
            // Proveedor: Aplicar filtro - solo productos del proveedor y legacy sin creador
            productosFiltrados = productos.filter(p => {
                const idCreador = p.id_usuario_creador;
                // Permitir el producto si:
                // 1. Pertenece al proveedor seleccionado, O
                // 2. No tiene creador (legacy), O
                // 3. Es el producto que está siendo pre-seleccionado (para edición de pedidos antiguos)
                return (idCreador !== null && parseInt(idCreador) === idProveedorSeleccionado) ||
                       (idCreador === null) ||
                       (selectedId && parseInt(p.id) === parseInt(selectedId));
            });
        }

        // Solo mostrar mensaje de error para usuarios no-admin
        if (!esAdmin && productosFiltrados.length === 0) {
            opts += '<option value="" disabled>No hay productos disponibles para este proveedor</option>';
            return opts;
        }

        productosFiltrados.forEach(p => {
            const sel = (selectedId && parseInt(selectedId) === parseInt(p.id)) ? ' selected' : '';
            const marcaText = p.marca ? ` (${escapeHtml(p.marca)})` : '';
            opts += `<option value="${p.id}" data-stock="${p.stock}"${sel}>${escapeHtml(p.nombre)}${marcaText} — Stock: ${p.stock}</option>`;
        });
        return opts;
    }

    // Función para actualizar la tasa de conversión
    function actualizarTasaConversion() {
        if (!monedaSelect || !tasaConversionInput) return;
        const selectedOption = monedaSelect.options[monedaSelect.selectedIndex];
        if (!selectedOption) return;
        const tasa = parseFloat(selectedOption.getAttribute('data-tasa'));
        if (!isNaN(tasa) && tasa > 0) {
            tasaConversionInput.value = tasa.toFixed(6);
        }
    }

    // Función para calcular precio USD basado en el precio total local
    function calcularPrecioUSD() {
        if (!precioTotalLocalInput || !precioTotalUsdInput || !tasaConversionInput) return;
        
        const precioLocal = parseFloat(precioTotalLocalInput.value) || 0;
        const tasa = parseFloat(tasaConversionInput.value) || 1;
        
        if (tasa > 0) {
            const precioUsd = precioLocal / tasa;
            precioTotalUsdInput.value = precioUsd.toFixed(2);
        }
    }

    // Función para recalcular totales automáticamente cuando NO es combo
    function recalcularTotalesNoCombo() {
        if (esModoClienteEditor) {
            return;
        }
        // Solo recalcular si NO es combo
        const esComboCheckbox = document.getElementById('es_combo');
        if (esComboCheckbox && esComboCheckbox.checked) {
            return; // Es combo, no recalcular
        }
        
        console.log("Recalculando totales...");
        let totalUsd = 0;
        let itemsFound = 0;
        
        // Sumar precio de cada fila de producto
        const allRows = productosContainer.querySelectorAll('.producto-row');
        allRows.forEach(row => {
            const select = row.querySelector('.producto-select');
            const cantidadInput = row.querySelector('.producto-cantidad');
            
            if (select && cantidadInput && select.value) {
                const productoId = parseInt(select.value);
                const cantidad = parseFloat(cantidadInput.value) || 0; // Usar parseFloat para cantidad
                
                // Buscar el producto en el array para obtener su precio
                const producto = productos.find(p => parseInt(p.id) === productoId);
                
                if (producto) {
                    // Asegurar que el precio sea número 
                    const precioUnitario = parseFloat(producto.precio_usd);
                    
                    if (!isNaN(precioUnitario)) {
                        const subtotal = precioUnitario * cantidad;
                        totalUsd += subtotal;
                        itemsFound++;
                        console.log(`Producto: ${producto.nombre}, Precio: ${precioUnitario}, Cantidad: ${cantidad}, Subtotal: ${subtotal}`);
                    } else {
                        console.warn(`Producto ${producto.nombre} tiene precio inválido:`, producto.precio_usd);
                    }
                } else {
                    console.warn(`Producto ID ${productoId} no encontrado en array de productos`);
                }
            }
        });
        
        console.log(`Total calculado: ${totalUsd} (${itemsFound} items)`);

        // Actualizar los campos
        if (totalUsd > 0) {
            const tasa = parseFloat(tasaConversionInput.value) || 1;
            const totalLocal = totalUsd * tasa;
            
            precioTotalUsdInput.value = totalUsd.toFixed(2);
            precioTotalLocalInput.value = totalLocal.toFixed(2);
        } else if (itemsFound === 0) {
            // Si no hay productos válidos seleccionados
            precioTotalUsdInput.value = '0.00';
            precioTotalLocalInput.value = '0.00';
        }
    }

    // Función para actualizar la disponibilidad de opciones en los selects
    function updateProductOptionsAvailability() {
        const allSelects = Array.from(productosContainer.querySelectorAll('.producto-select'));
        const selectedValues = allSelects.map(s => s.value).filter(v => v !== "");

        allSelects.forEach(select => {
            const currentVal = select.value;
            Array.from(select.options).forEach(option => {
                if (option.value === "") return; // Skip placeholder
                
                // Si la opción está seleccionada en OTRO select, ocultarla
                // Pero si es la opción actualmente seleccionada en ESTE select, mostrarla
                if (selectedValues.includes(option.value) && option.value !== currentVal) {
                    option.style.display = 'none';
                    // También deshabilitarla para navegadores que no soportan display: none en options
                    option.disabled = true; 
                } else {
                    option.style.display = '';
                    option.disabled = false;
                }
            });
        });
    }

    function addProductRow(selectedId, qty) {
        const row = document.createElement('div');
        row.className = 'row mb-2 producto-row align-items-center';
        const index = Date.now() + Math.floor(Math.random() * 1000); // Unique index
        const disabledAttr = esModoClienteEditor ? 'disabled' : '';
        const removeBtnHtml = esModoClienteEditor
            ? ''
            : `<button type="button" class="btn btn-outline-danger btnRemove w-100">
                    <i class="bi bi-trash"></i> Eliminar
                </button>`;
        row.innerHTML = `
            <div class="col-md-7">
                <select name="productos[${index}][producto_id]" class="form-select producto-select" ${disabledAttr} required>
                    ${makeProductOptions(selectedId)}
                </select>
            </div>
            <div class="col-md-2">
                <input type="number" name="productos[${index}][cantidad]" class="form-control producto-cantidad" min="1" value="${qty ? qty : 1}" placeholder="Cantidad" ${disabledAttr} required>
            </div>
            <div class="col-md-3">
                ${removeBtnHtml}
            </div>
        `;
        productosContainer.appendChild(row);
        
        // Event listeners - Calcular precios automáticamente cuando NO es combo
        const select = row.querySelector('.producto-select');
        const cantidad = row.querySelector('.producto-cantidad');
        
        // Inicializar Select2 para este dropdown
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(select).select2({
                theme: 'bootstrap-5',
                placeholder: 'Escribe para buscar un producto...',
                allowClear: true,
                width: '100%',
                language: {
                    noResults: function() {
                        return 'No se encontraron productos';
                    },
                    searching: function() {
                        return 'Buscando...';
                    }
                }
            });

            // Evento change de Select2
            $(select).on('change.select2', function() {
                updateProductOptionsAvailability();
                recalcularTotalesNoCombo(); // Recalcular cuando cambia el producto
            });
        } else {
            // Fallback si Select2 no está disponible
            select.addEventListener('change', () => {
                updateProductOptionsAvailability();
                recalcularTotalesNoCombo(); // Recalcular cuando cambia el producto
            });
        }
        
        // Recalcular cuando cambia la cantidad
        cantidad.addEventListener('input', () => {
            recalcularTotalesNoCombo();
        });
        
        const btnRemoveRow = row.querySelector('.btnRemove');
        if (btnRemoveRow) {
            btnRemoveRow.addEventListener('click', () => {
                // Destruir Select2 antes de eliminar el elemento
                if (typeof $ !== 'undefined' && $.fn.select2) {
                    $(select).select2('destroy');
                }
                row.remove();
                updateProductOptionsAvailability();
                recalcularTotalesNoCombo(); // Recalcular después de eliminar
            });
        }
        
        // Actualizar opciones al agregar nueva fila
        updateProductOptionsAvailability();
        recalcularTotalesNoCombo(); // Recalcular al agregar nueva fila
    }

    // initialize rows from existingItems, or create one if empty
    document.addEventListener('DOMContentLoaded', function(){
        // Inicializar tasa de conversión al cargar
        actualizarTasaConversion();

        if (existingItems && existingItems.length > 0) {
            existingItems.forEach(it => {
                // Handle both DB key (id_producto) and Session key (producto_id)
                // Also handle if keys are missing but values are in the object (e.g. from interleaved array)
                let pId = it.id_producto || it.producto_id;
                let qVal = it.cantidad;
                
                // Asegurar que id_producto sea un entero
                const productoId = pId ? parseInt(pId) : '';
                const cantidad = qVal ? parseInt(qVal) : 1;
                
                addProductRow(productoId, cantidad);
            });
        } else {
            addProductRow('', 1);
        }
        
        // NO calculamos precios iniciales - el usuario debe ingresar el precio total manualmente
        updateProductOptionsAvailability();
    });
    
    if (btnAdd) {
        btnAdd.addEventListener('click', function(){ 
            addProductRow('', 1); 
        });
    }

    // Actualizar tasa cuando cambie la moneda y recalcular precio USD
    if (monedaSelect) {
        monedaSelect.addEventListener('change', function() {
            actualizarTasaConversion();
            calcularPrecioUSD();
            recalcularTotalesNoCombo(); // Recalcular con la nueva tasa
        });
    }

    // Recalcular precio USD cuando cambie el precio total local
    if (precioTotalLocalInput) {
        precioTotalLocalInput.addEventListener('input', calcularPrecioUSD);
    }

    // Actualizar opciones de productos cuando cambie el proveedor
    if (proveedorSelect) {
        proveedorSelect.addEventListener('change', function() {
            // Recargar opciones en todos los selects de productos existentes
            const allSelects = productosContainer.querySelectorAll('.producto-select');
            allSelects.forEach(select => {
                const currentVal = select.value;
                select.innerHTML = makeProductOptions(currentVal);
                
                // Reinicializar Select2 si está disponible
                if (typeof $ !== 'undefined' && $.fn.select2) {
                    $(select).select2('destroy');
                    $(select).select2({
                        theme: 'bootstrap-5',
                        placeholder: 'Escribe para buscar un producto...',
                        allowClear: true,
                        width: '100%'
                    });
                }
            });
            updateProductOptionsAvailability();
        });
    }
})();


// Dependent selects for editar: departamento -> municipio -> barrio
(function(){
    const deptSelect = document.getElementById('id_departamento');
    const paisSelect = document.getElementById('id_pais');
    const munSelect = document.getElementById('id_municipio');
    const barrioSelect = document.getElementById('id_barrio');
    const cpInput = document.getElementById('codigo_postal');
    
    // data from PHP
    const departamentos = <?php echo json_encode($departamentosAll); ?>;
    const municipios = <?php echo json_encode($municipiosAll); ?>;
    const barrios = <?php echo json_encode($barriosAll); ?>;

    const initialDep = <?= json_encode($pedido['id_departamento'] ?? '') ?>;
    const initialMun = <?= json_encode($pedido['id_municipio'] ?? '') ?>;
    const initialBarrio = <?= json_encode($pedido['id_barrio'] ?? '') ?>;

    function initSelect2ForLocationEdit() {
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $('.select2-searchable').each(function() {
                if (this.disabled) return;
                if (!$(this).hasClass('select2-hidden-accessible')) {
                    $(this).select2({
                        theme: 'bootstrap-5',
                        placeholder: $(this).data('placeholder') || 'Seleccionar...',
                        allowClear: !this.required,
                        width: '100%'
                    });
                }
            });
        }
    }

    function populateDepartamentos(paisId, selectedDepId) {
        if (typeof $ !== 'undefined' && $.fn.select2 && $(deptSelect).hasClass('select2-hidden-accessible')) {
            $(deptSelect).select2('destroy');
        }
        deptSelect.innerHTML = '<option value="" selected>Selecciona un departamento</option>';
        departamentos.forEach(d => {
            if (!paisId || parseInt(d.id_pais) === parseInt(paisId)) {
                const opt = document.createElement('option');
                opt.value = d.id;
                opt.textContent = d.nombre;
                deptSelect.appendChild(opt);
            }
        });
        if (selectedDepId) deptSelect.value = selectedDepId;
        initSelect2ForLocationEdit();
        populateMunicipios(deptSelect.value, initialMun);
    }

    function populateMunicipios(depId, selectedMunId) {
        if (typeof $ !== 'undefined' && $.fn.select2 && $(munSelect).hasClass('select2-hidden-accessible')) {
            $(munSelect).select2('destroy');
        }
        munSelect.innerHTML = '<option value="" selected>Selecciona un municipio</option>';
        municipios.forEach(m => {
            if (!depId || parseInt(m.id_departamento) === parseInt(depId)) {
                const opt = document.createElement('option');
                opt.value = m.id;
                opt.textContent = m.nombre;
                opt.setAttribute('data-cp', m.codigo_postal || '');
                munSelect.appendChild(opt);
            }
        });
        if (selectedMunId) munSelect.value = selectedMunId;
        initSelect2ForLocationEdit();
        populateBarrios(munSelect.value, initialBarrio);
        updatePostalCode();
    }

    function populateBarrios(munId, selectedBarrioId) {
        // Destruir Select2 temporalmente para repoblar
        if (typeof $ !== 'undefined' && $.fn.select2 && $(barrioSelect).hasClass('select2-hidden-accessible')) {
            $(barrioSelect).select2('destroy');
        }
        
        barrioSelect.innerHTML = '<option value="" selected>Selecciona un barrio</option>';
        barrios.forEach(b => {
            if (!munId || munId === '' || parseInt(b.id_municipio) === parseInt(munId)) {
                const opt = document.createElement('option'); 
                opt.value = b.id; 
                opt.textContent = b.nombre; 
                opt.setAttribute('data-id-municipio', b.id_municipio); 
                opt.setAttribute('data-cp', b.codigo_postal || '');
                if (selectedBarrioId && parseInt(selectedBarrioId) === parseInt(b.id)) opt.selected = true; 
                barrioSelect.appendChild(opt);
            }
        });
        
        // Reinicializar Select2
        initSelect2ForLocationEdit();
    }

    function updatePostalCode() {
        if (!cpInput) return;
        let detectedCP = '';

        // 1. Intentar obtener de Barrio
        const selectedBarrio = barrioSelect.options[barrioSelect.selectedIndex];
        if (selectedBarrio && selectedBarrio.getAttribute('data-cp')) {
            detectedCP = selectedBarrio.getAttribute('data-cp');
        }

        // 2. Si no hay en Barrio, intentar obtener de Municipio
        if (!detectedCP) {
            const selectedMun = munSelect.options[munSelect.selectedIndex];
            if (selectedMun && selectedMun.getAttribute('data-cp')) {
                detectedCP = selectedMun.getAttribute('data-cp');
            }
        }

        if (detectedCP) {
            cpInput.value = detectedCP;
            cpInput.classList.add('is-valid');
            setTimeout(() => cpInput.classList.remove('is-valid'), 2000);
        }
    }

    // Eventos
    if (typeof $ !== 'undefined' && $.fn.select2) {
        $(paisSelect).on('change.select2', function(){
            populateDepartamentos(paisSelect.value);
        });
        $(deptSelect).on('change.select2', function(){
            populateMunicipios(deptSelect.value);
        });
        $(munSelect).on('change.select2', function(){ 
            populateBarrios(munSelect.value); 
            updatePostalCode();
        });
        $(barrioSelect).on('change.select2', function(){ 
            updatePostalCode();
        });
    } else {
        paisSelect.addEventListener('change', function(){
            populateDepartamentos(paisSelect.value);
        });
        deptSelect.addEventListener('change', function(){
            populateMunicipios(deptSelect.value);
        });
        munSelect.addEventListener('change', function(){ 
            populateBarrios(munSelect.value); 
            updatePostalCode();
        });
        barrioSelect.addEventListener('change', function(){ 
            updatePostalCode();
        });
    }

    document.addEventListener('DOMContentLoaded', function(){
        populateDepartamentos(paisSelect.value, initialDep);
    });
})();
</script>

<script>
// Toggle combo pricing behavior (solo cuando #es_combo está renderizado en modo Admin/Vendedor)
(function() {
    const esComboEl = document.getElementById('es_combo');
    if (!esComboEl) return;

    esComboEl.addEventListener('change', function() {
        const precioTotalLocalInput = document.getElementById('precio_total_local');
        const precioInfoTexto = document.getElementById('precio-info-texto');
        const precioDescripcion = document.getElementById('precio-descripcion');
        if (!precioTotalLocalInput) return;

        if (this.checked) {
            precioTotalLocalInput.removeAttribute('readonly');
            precioTotalLocalInput.classList.remove('bg-light');
            if (precioInfoTexto) {
                precioInfoTexto.textContent = 'Precio del Combo:';
            }
            if (precioDescripcion) {
                precioDescripcion.textContent = 'Ingresa el precio total que te cobró el proveedor en su moneda local. El precio en USD se calculará automáticamente.';
            }
        } else {
            precioTotalLocalInput.setAttribute('readonly', 'readonly');
            precioTotalLocalInput.classList.add('bg-light');
            if (precioInfoTexto) {
                precioInfoTexto.textContent = 'Total del Pedido:';
            }
            if (precioDescripcion) {
                precioDescripcion.textContent = 'El precio total se calcula automáticamente sumando el precio de cada producto multiplicado por su cantidad.';
            }
        }
    });
})();
</script>

<script>
// Recolección (Origen) cascading and toggle logic for edit
document.addEventListener('DOMContentLoaded', function() {
    const habilitarCheck = document.getElementById('habilitar_recoleccion');
    const seccionRec = document.getElementById('seccion_recoleccion');
    const recPaisSelect = document.getElementById('recoleccion_id_pais');
    const recDeptSelect = document.getElementById('recoleccion_id_departamento');
    const recMunSelect = document.getElementById('recoleccion_id_municipio');

    if (!habilitarCheck || !seccionRec || !recPaisSelect || !recDeptSelect || !recMunSelect) return;

    const departamentos = <?php echo json_encode($departamentosAll); ?>;
    const municipios = <?php echo json_encode($municipiosAll); ?>;

    const initialRecDep = <?= json_encode($rec['id_departamento'] ?? '') ?>;
    const initialRecMun = <?= json_encode($rec['id_municipio'] ?? '') ?>;

    function initSelect2Element(el) {
        if (!el) return;
        if (typeof $ !== 'undefined' && $.fn.select2) {
            const $el = $(el);
            if (!$el.hasClass('select2-hidden-accessible')) {
                const placeholder = $el.data('placeholder') || 'Seleccionar...';
                $el.select2({
                    theme: 'bootstrap-5',
                    placeholder: placeholder,
                    allowClear: true,
                    width: '100%'
                });
            }
        }
    }

    function initSelect2Recoleccion() {
        initSelect2Element(recPaisSelect);
        initSelect2Element(recDeptSelect);
        initSelect2Element(recMunSelect);
    }

    function populateRecDepartamentos(paisId, selectedDepId) {
        recDeptSelect.innerHTML = '<option value="">Selecciona un departamento</option>';

        if (paisId) {
            departamentos.forEach(d => {
                if (parseInt(d.id_pais) === parseInt(paisId)) {
                    const opt = document.createElement('option');
                    opt.value = d.id;
                    opt.textContent = d.nombre;
                    if (selectedDepId && parseInt(selectedDepId) === parseInt(d.id)) {
                        opt.selected = true;
                    }
                    recDeptSelect.appendChild(opt);
                }
            });
        }

        if (selectedDepId) {
            recDeptSelect.value = selectedDepId;
        } else {
            recDeptSelect.value = '';
        }

        initSelect2Element(recDeptSelect);
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(recDeptSelect).val(recDeptSelect.value).trigger('change.select2');
        }

        populateRecMunicipios(recDeptSelect.value, selectedDepId ? initialRecMun : null);
    }

    function populateRecMunicipios(depId, selectedMunId) {
        recMunSelect.innerHTML = '<option value="">Selecciona un municipio</option>';

        if (depId) {
            municipios.forEach(m => {
                if (parseInt(m.id_departamento) === parseInt(depId)) {
                    const opt = document.createElement('option');
                    opt.value = m.id;
                    opt.textContent = m.nombre;
                    if (selectedMunId && parseInt(selectedMunId) === parseInt(m.id)) {
                        opt.selected = true;
                    }
                    recMunSelect.appendChild(opt);
                }
            });
        }

        if (selectedMunId) {
            recMunSelect.value = selectedMunId;
        } else {
            recMunSelect.value = '';
        }

        initSelect2Element(recMunSelect);
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(recMunSelect).val(recMunSelect.value).trigger('change.select2');
        }
    }

    function onPaisChange() {
        populateRecDepartamentos(recPaisSelect.value, null);
    }

    function onDeptChange() {
        populateRecMunicipios(recDeptSelect.value, null);
    }

    recPaisSelect.addEventListener('change', onPaisChange);
    recDeptSelect.addEventListener('change', onDeptChange);

    if (typeof $ !== 'undefined') {
        $(recPaisSelect).on('change change.select2 select2:select select2:clear', onPaisChange);
        $(recDeptSelect).on('change change.select2 select2:select select2:clear', onDeptChange);
    }

    habilitarCheck.addEventListener('change', function() {
        if (this.checked) {
            seccionRec.style.display = 'block';
            initSelect2Recoleccion();

            if (!recPaisSelect.value) {
                const delivPais = document.getElementById('id_pais');
                if (delivPais && delivPais.value) {
                    recPaisSelect.value = delivPais.value;
                    if (typeof $ !== 'undefined' && $.fn.select2) {
                        $(recPaisSelect).val(delivPais.value).trigger('change');
                    } else {
                        populateRecDepartamentos(delivPais.value, null);
                    }
                }
            } else {
                populateRecDepartamentos(recPaisSelect.value, recDeptSelect.value || initialRecDep);
            }
        } else {
            seccionRec.style.display = 'none';
        }
    });

    // Inicializar valores precargados si está activo
    if (habilitarCheck.checked && recPaisSelect.value) {
        seccionRec.style.display = 'block';
        initSelect2Recoleccion();
        populateRecDepartamentos(recPaisSelect.value, initialRecDep);
        if (initialRecDep) {
            populateRecMunicipios(initialRecDep, initialRecMun);
        }
    }
});
</script>



<script src="<?= RUTA_URL ?>vista/js/codigos_postales_autocomplete.js?v=<?= time() ?>"></script>
<?php include("vista/includes/footer.php"); ?>