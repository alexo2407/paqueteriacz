<?php

/**
 * Dashboard Logística (Cliente) - Redesign
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Verificar si el usuario está logueado
if (!isset($_SESSION['registrado'])) {
    header('location:' . RUTA_URL . 'login');
    exit;
}

require_once __DIR__ . '/../../../utils/permissions.php';

// Incluir controlador
require_once "controlador/logistica.php";

$controller = new LogisticaController();
// Obtener datos (filtros se aplican solo al historial)
$data = $controller->dashboard();

$notificaciones     = $data['notificaciones'];
$pedidosActivos     = $data['historial'];        // Tab "En Proceso" (sin estados finales)
$historialCompleto  = $data['historialCompleto']; // Tab "Historial Completo" (todos los estados)
$filtros            = $data['filtros'];           // Filtros tab "En Proceso"
$filtrosHistorial   = $data['filtrosHistorial'];  // Filtros tab "Historial Completo"
$filtrosLiq         = $data['filtrosLiq']   ?? [];      // Filtros tab "Liquidados"
$liquidados         = $data['liquidados']   ?? [];
$liquidadosTotal    = $data['liquidadosTotal'] ?? 0;
$liquidadosSuma     = $data['liquidadosSuma']  ?? 0.0;
$paginationH             = $data['paginationH'];        // Paginación Historial Completo
$estadosDisponibles      = $data['estados']    ?? [];
$clientesLista           = $data['clientes']   ?? [];
$proveedoresMensajeriaBI = $data['proveedoresMensajeriaBI'] ?? [];

// Verificar si el proveedor HL Express está activo Y el usuario actual tiene una regla/pedidos asociados
$tieneHLExpress            = false;
$idsPedidosHLExpress       = [];
$hlResumen                 = ['total' => 0, 'failed' => 0, 'paused' => 0, 'never_sent' => 0, 'scheduled' => 0];
$idsPedidosHLPendientes    = [];
$idsPedidosHLProgramados   = [];
try {
    require_once __DIR__ . '/../../../modelo/conexion.php';
    require_once __DIR__ . '/../../../utils/permissions.php';
    require_once __DIR__ . '/../../../services/HLExpressPendingForwardingService.php';
    $dbTmp  = (new Conexion())->conectar();
    $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);

    // 1. ¿Existe el proveedor HL Express activo Y el usuario actual tiene acceso?
    //    - Super admin: solo checar que el proveedor exista
    //    - Proveedor/Cliente: delegar a tieneAccesoHLExpress() (incluye bloqueo Yall-Ego)
    if (isSuperAdmin()) {
        $stmtHl = $dbTmp->prepare("
            SELECT COUNT(*) FROM forwarding_providers
            WHERE (slug = 'hlexpress' OR slug LIKE '%hlexpress%') AND activo = 1
        ");
        $stmtHl->execute();
        $tieneHLExpress = (bool)$stmtHl->fetchColumn();
    } else {
        $tieneHLExpress = tieneAccesoHLExpress($userId);
    }

    // 2. Resumen de pendientes y mapa de estados para los pedidos visibles en página
    $idsPedidos = array_values(array_unique(array_merge(
        array_column($pedidosActivos ?: [], 'id'),
        array_column($historialCompleto ?: [], 'id')
    )));
    if (!empty($idsPedidos)) {
        $placeholders = implode(',', array_fill(0, count($idsPedidos), '?'));
        $stmt = $dbTmp->prepare("
            SELECT DISTINCT fl.id_pedido 
            FROM forwarding_log fl
            INNER JOIN forwarding_providers p ON p.id = fl.id_provider
            WHERE fl.status = 'success' 
              AND (p.slug = 'hlexpress' OR p.slug LIKE '%hlexpress%')
              AND fl.id_pedido IN ($placeholders)
        ");
        $stmt->execute($idsPedidos);
        $idsPedidosHLExpress = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    if ($tieneHLExpress) {
        $hlResumen = HLExpressPendingForwardingService::contarPendientes($dbTmp, $userId, isSuperAdmin());
        $hlMapa = HLExpressPendingForwardingService::obtenerMapaEstadoPorPedidos($dbTmp, $idsPedidos);
        $idsPedidosHLPendientes  = $hlMapa['pendientes'];
        $idsPedidosHLProgramados = $hlMapa['programados'] ?? [];
        $idsPedidosHLExpress     = array_values(array_unique(array_merge($idsPedidosHLExpress, $hlMapa['exitosos'])));
    }
} catch (Throwable $e) {
    error_log("Error in dashboard HL Express check: " . $e->getMessage());
}

// Verificar si el usuario actual es exclusivamente el proveedor Yall-Ego El Salvador (integración C807)
$tieneC807 = isYallEgoElSalvadorProvider((int)($userId ?? 0));
if ($tieneC807) {
    // Garantizar aislamiento visual: en el perfil de Yall-Ego El Salvador no se muestran pestañas de HL Express
    $tieneHLExpress = false;
}

// Verificar si el usuario actual tiene regla/pedidos asociados a MailAmericas El Salvador
$tieneMailAmericasSV = tieneAccesoMailAmericasSV((int)($userId ?? 0));

// Verificar si el usuario actual trabaja con la integración DovExpress Costa Rica
$tieneDovExpress           = false;
$dovResumen                = ['total' => 0, 'failed' => 0, 'paused' => 0, 'never_sent' => 0, 'scheduled' => 0];
$idsPedidosDovPendientes   = [];
$idsPedidosDovExitosos     = [];
$idsPedidosDovProgramados  = [];
try {
    require_once __DIR__ . '/../../../services/DovExpressPendingForwardingService.php';
    if (!isset($dbTmp)) {
        require_once __DIR__ . '/../../../modelo/conexion.php';
        $dbTmp = (new Conexion())->conectar();
    }
    $uidDash   = (int)($userId ?? 0);
    $isAdmDash = isSuperAdmin();
    if ($isAdmDash) {
        $stDovProv = $dbTmp->query("SELECT COUNT(*) FROM forwarding_providers WHERE (slug = 'dovexpress' OR slug LIKE '%dovexpress%') AND activo = 1");
        $tieneDovExpress = ((int)$stDovProv->fetchColumn()) > 0;
    } else {
        $tieneDovExpress = tieneAccesoDovExpress($uidDash);
    }

    if ($tieneDovExpress) {
        $dovResumen = DovExpressPendingForwardingService::contarPendientes($dbTmp, $uidDash, $isAdmDash);
        $idsPagDash = array_values(array_unique(array_merge(
            array_column($pedidosActivos ?: [], 'id'),
            array_column($historialCompleto ?: [], 'id')
        )));
        $dovMapa = DovExpressPendingForwardingService::obtenerMapaEstadoPorPedidos($dbTmp, $idsPagDash);
        $idsPedidosDovPendientes  = $dovMapa['pendientes'];
        $idsPedidosDovExitosos    = $dovMapa['exitosos'];
        $idsPedidosDovProgramados = $dovMapa['programados'] ?? [];
    }
} catch (Throwable $eDov) {
    error_log("Error in dashboard DovExpress check: " . $eDov->getMessage());
}


// Colores semánticos por categoría funcional (hex + texto)
// ORDEN IMPORTA: claves específicas primero (evita match prematuro)
define('CLR_LOGISTICA',  'background:#3498db;color:#fff');  // Azul      — Logística Interna (1,11,12,13)
define('CLR_TRANSITO',   'background:#2ecc71;color:#212529'); // Verde esm. — En Tránsito (2)
define('CLR_COMPLETADO', 'background:#27ae60;color:#fff');  // Verde osc. — Completado (3,14)
define('CLR_EXCEPCION',  'background:#f39c12;color:#212529'); // Naranja   — Excepción Temporal (4,5,6,8)
define('CLR_FALLO',      'background:#c0392b;color:#fff');  // Rojo       — Fallo/Devolución (7,9,10,15,17)
define('CLR_CRITICO',    'background:#e74c3c;color:#fff');  // Rojo alerta — Crítico (16)
define('CLR_GRIS',       'background:#95a5a6;color:#212529'); // Gris      — Sin estado

$estadoColores = [
    // Devolución ANTES de Entregado ("Devolución – entregado a bodega" contiene "entregado")
    'DEVOLUCION'            => CLR_FALLO,      // #15 Devolución – entregado a bodega
    'DEVUELTO'              => CLR_FALLO,      // #7  Devuelto
    // Recolección específica ANTES de Pendiente genérico
    'PENDIENTE RECOLECCION' => CLR_EXCEPCION,  // #11 Pendiente recolección por mensajería
    'RECOLECTADO'           => CLR_LOGISTICA,  // #12 Recolectado por mensajería
    'TRASLADO'              => CLR_LOGISTICA,  // #13 Traslado a punto de distribución
    // Domicilio específicos ANTES del genérico
    'DOMICILIO CERRADO'     => CLR_EXCEPCION,  // #5  Domicilio cerrado
    'DOMICILIO NO'          => CLR_EXCEPCION,  // #8  Domicilio no encontrado
    'NO HAY QUIEN'          => CLR_EXCEPCION,  // #6  No hay quien reciba en domicilio
    'NO PUEDE PAGAR'        => CLR_FALLO,      // #10 No puede pagar recaudo
    // Estados estándar
    'EN BODEGA'             => CLR_LOGISTICA,  // #1  En bodega
    'EN RUTA'               => CLR_TRANSITO,   // #2  En ruta o proceso
    'REPROGRAMADO'          => CLR_EXCEPCION,  // #4  Reprogramado
    'ENTREGADO'             => CLR_COMPLETADO, // #3 y #14
    'RECHAZADO'             => CLR_FALLO,      // #9  Rechazado
    'LIQUIDADO'             => CLR_COMPLETADO, // #14 cierre contable
    'INCIDENCIA'            => CLR_CRITICO,    // #16 Incidencia
    'CANCELADO'             => CLR_FALLO,      // #17 Cancelado
    // Estado especial de cliente — Correo postal (#18)
    'CORREO'                => CLR_LOGISTICA,  // #18 Correo — despachado por correo postal
    // Fallbacks legacy
    'DOMICILIO'             => CLR_EXCEPCION,
    'PENDIENTE'             => CLR_EXCEPCION,
    'EN_ESPERA'             => CLR_GRIS,
    'TRANSITO'              => CLR_TRANSITO,
    'VENDIDO'               => CLR_COMPLETADO,
];

function getBadgeColor($estado, $map)
{
    if (empty($estado)) return CLR_GRIS;
    $upper = strtoupper($estado);
    $norm = strtr($upper, [
        'á' => 'A',
        'é' => 'E',
        'í' => 'I',
        'ó' => 'O',
        'ú' => 'U',
        'ü' => 'U',
        'ñ' => 'N',
        'Á' => 'A',
        'É' => 'E',
        'Í' => 'I',
        'Ó' => 'O',
        'Ú' => 'U',
        'Ü' => 'U',
        'Ñ' => 'N',
    ]);
    foreach ($map as $key => $val) {
        if (strpos($norm, $key) !== false) return $val;
    }
    return CLR_GRIS;
}

// Función Helper para Renderizar Card de Notificación (estilo CRM)
function renderNotificationCard($notif)
{
    $time = date('d/m H:i', strtotime($notif['created_at']));

    // Determinar cambios
    $cambios = [];
    $datosNuevos = $notif['datos_nuevos'] ?? [];
    $datosViejos = $notif['datos_anteriores'] ?? [];

    if (isset($datosNuevos['id_estado']) && isset($datosViejos['id_estado'])) {
        if ($datosNuevos['id_estado'] != $datosViejos['id_estado']) {
            $cambios[] = "Estado actualizado";
        }
    }

    $accion = $notif['accion'];
    if ($accion === 'crear') {
        $title = "Nuevo Pedido #" . htmlspecialchars($notif['numero_orden']);
        $icon = '<i class="bi bi-box-seam"></i>';
        $iconClass = 'bg-soft-success';
        $typeClass = 'type-lead';
        $subtitle = "Pedido creado para " . htmlspecialchars($notif['destinatario']);
    } elseif (($datosNuevos['tipo'] ?? '') === 'comentario') {
        $title = "Comentario Pedido #" . htmlspecialchars($notif['numero_orden']);
        $icon = '<i class="bi bi-chat-left-text"></i>';
        $iconClass = 'bg-soft-info';
        $typeClass = 'type-update';
        $textoCom = trim((string)($datosNuevos['comentario'] ?? $datosNuevos['observaciones'] ?? 'Nuevo comentario de seguimiento'));
        $subtitle = htmlspecialchars(mb_strimwidth($textoCom, 0, 110, '…')) . ' - ' . htmlspecialchars($notif['destinatario']);
    } else {
        $title = "Actualización Pedido #" . htmlspecialchars($notif['numero_orden']);
        $icon = '<i class="bi bi-arrow-repeat"></i>';
        $iconClass = 'bg-soft-info';
        $typeClass = 'type-update';

        $detalles = empty($cambios) ? "Actualización de datos" : implode(", ", $cambios);
        $subtitle = "$detalles - " . htmlspecialchars($notif['destinatario']);
    }

?>
    <div class="col-12">
        <div class="card notif-card <?= $typeClass ?> p-3 h-100">
            <div class="d-flex align-items-start">
                <div class="notif-icon <?= $iconClass ?> flex-shrink-0 me-3">
                    <?= $icon ?>
                </div>
                <div class="flex-grow-1">
                    <div class="d-flex justify-content-between align-items-start">
                        <h6 class="mb-1 fw-bold text-dark"><?= $title ?></h6>
                        <small class="text-muted ms-2"><?= $time ?></small>
                    </div>
                    <p class="mb-2 text-muted small"><?= $subtitle ?></p>
                    <a href="<?= RUTA_URL ?>logistica/ver/<?= $notif['pedido_id'] ?>" class="btn btn-sm btn-light border">Ver Detalles</a>
                </div>
            </div>
        </div>
    </div>
<?php
}

include "vista/includes/header.php";
?>

<style>
    .crm-inbox-header {
        background: white;
        border-bottom: 1px solid #e9ecef;
        padding: 1.25rem 0;
        margin-bottom: 2rem;
        margin-top: 0;
        border-top: 1px solid #e9ecef;
    }

    #pills-tab {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%) !important;
        padding: 0.5rem !important;
        border-radius: 12px !important;
        border: 1px solid rgba(0, 0, 0, 0.08) !important;
        gap: 0.5rem;
    }

    .nav-pills .nav-link {
        color: #495057;
        padding: 0.75rem 1.25rem;
        font-weight: 500;
        border-radius: 8px;
        transition: all 0.3s;
    }

    .nav-pills .nav-link:hover:not(.active) {
        background: rgba(255, 255, 255, 0.8);
        color: #0B4EA2;
    }

    .nav-pills .nav-link.active {
        background: linear-gradient(135deg, #0B4EA2 0%, #0a58ca 100%);
        color: white;
        font-weight: 600;
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(13, 110, 253, 0.3);
    }

    .notif-card {
        transition: all 0.2s;
        border: 1px solid #e9ecef;
        border-left: 4px solid transparent;
        border-radius: 8px;
        background: white;
        margin-bottom: 0.75rem;
    }

    .notif-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 .5rem 1rem rgba(0, 0, 0, .15) !important;
    }

    .notif-card.type-lead {
        border-left-color: #0B4EA2;
    }

    .notif-card.type-update {
        border-left-color: #0dcaf0;
    }

    .notif-icon {
        width: 40px;
        height: 40px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
    }

    .bg-soft-primary {
        background-color: rgba(13, 110, 253, 0.1);
        color: #0B4EA2;
    }

    .bg-soft-success {
        background-color: rgba(25, 135, 84, 0.1);
        color: #0B4EA2;
    }

    .bg-soft-info {
        background-color: rgba(13, 202, 240, 0.1);
        color: #0dcaf0;
    }

    .btn-detalle {
        border-radius: 50px;
        padding-left: 1.5rem;
        padding-right: 1.5rem;
    }
</style>

<!-- Header de Logística -->
<div class="container-fluid crm-inbox-header">
    <div class="container">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h4 class="fw-bold mb-1 text-dark">
                    <i class="bi bi-truck me-2 text-primary"></i>Portal Logística
                </h4>
                <p class="mb-0 text-muted small">
                    Gestiona tus pedidos y mantente al día con las actualizaciones.
                </p>
            </div>
        </div>
    </div>
</div>

<div class="container mb-5">

    <?php
    $activeTab = $_GET['tab'] ?? 'pedidos';

    $showPedidos    = ($activeTab === 'pedidos')    ? 'active' : '';
    $showUpdates    = ($activeTab === 'updates')    ? 'active' : '';
    $showAll        = ($activeTab === 'all')        ? 'active' : '';
    $showLiq        = ($activeTab === 'liq')        ? 'active' : '';
    $showNovedades  = ($activeTab === 'novedades')  ? 'active' : '';
    $showC807       = ($activeTab === 'c807')       ? 'active' : '';
    $showMlaSv      = ($activeTab === 'mailamericas_sv') ? 'active' : '';
    $showHLExpress  = ($activeTab === 'hlexpress')  ? 'active' : '';
    $showDovExpress = ($activeTab === 'dovexpress') ? 'active' : '';
    $showDovEstados = ($activeTab === 'dovexpress_estados') ? 'active' : '';

    $panePedidos    = ($activeTab === 'pedidos')    ? 'show active' : '';
    $paneUpdates    = ($activeTab === 'updates')    ? 'show active' : '';
    $paneAll        = ($activeTab === 'all')        ? 'show active' : '';
    $paneLiq        = ($activeTab === 'liq')        ? 'show active' : '';
    $paneNovedades  = ($activeTab === 'novedades')  ? 'show active' : '';
    $paneC807       = ($activeTab === 'c807')       ? 'show active' : '';
    $paneMlaSv      = ($activeTab === 'mailamericas_sv') ? 'show active' : '';
    $paneHLExpress  = ($activeTab === 'hlexpress')  ? 'show active' : '';
    $paneDovExpress = ($activeTab === 'dovexpress') ? 'show active' : '';
    $paneDovEstados = ($activeTab === 'dovexpress_estados') ? 'show active' : '';

    // Usar el total de pedidos de la paginación, no solo los de la página actual
    $countActivos = $data['pagination']['total'] ?? count($pedidosActivos);

    // Contar pedidos HL Express activos (para badge de novedades — se actualiza via AJAX)
    $countHLExpressActivos = count($idsPedidosHLExpress);
    ?>

    <?php if ($tieneDovExpress): ?>
        <!-- Alerta de Pedidos No Enviados por Reenvío (DovExpress) -->
        <div id="dovExpressAlertBanner" class="alert alert-danger border-0 shadow-sm mb-4 <?= ((int)($dovResumen['total'] ?? 0) === 0) ? 'd-none' : '' ?>" style="border-left: 5px solid #dc3545 !important; background: linear-gradient(135deg, #fff5f5 0%, #fee2e2 100%);">
            <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="rounded-circle bg-danger text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:44px;height:44px;">
                        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                    </div>
                    <div>
                        <h6 class="fw-bold text-danger mb-1">
                            Alerta de Reenvío DovExpress: Tienes <span id="dovBannerTotal"><?= (int)$dovResumen['total'] ?></span> pedido(s) sin enviar
                        </h6>
                        <div class="small text-dark" id="dovBannerDesglose">
                            <?php
                            $partesDesglose = [];
                            if ((int)$dovResumen['failed'] > 0) $partesDesglose[] = '<strong>' . (int)$dovResumen['failed'] . '</strong> con error de integración';
                            if ((int)$dovResumen['never_sent'] > 0) $partesDesglose[] = '<strong>' . (int)$dovResumen['never_sent'] . '</strong> sin intento de envío';
                            if ((int)$dovResumen['paused'] > 0) $partesDesglose[] = '<strong>' . (int)$dovResumen['paused'] . '</strong> retenido(s) en cola';
                            if ((int)($dovResumen['scheduled'] ?? 0) > 0) $partesDesglose[] = '<strong>' . (int)$dovResumen['scheduled'] . '</strong> programado(s) para corte';
                            echo !empty($partesDesglose) ? implode(' · ', $partesDesglose) : 'Revisa los datos faltantes para completar el reenvío.';
                            ?>
                        </div>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                    <button type="button" class="btn btn-danger btn-sm fw-semibold" onclick="DovExpressReenvio.irATab()">
                        <i class="bi bi-pencil-square me-1"></i>Ver y editar (<span id="dovBannerBtnCount"><?= (int)$dovResumen['total'] ?></span>)
                    </button>
                    <button type="button" class="btn btn-outline-success btn-sm fw-semibold bg-white" onclick="DovExpressReenvio.descargarExcel()">
                        <i class="bi bi-file-earmark-excel me-1"></i>Descargar Excel
                    </button>
                    <button type="button" class="btn btn-primary btn-sm fw-semibold" onclick="DovExpressReenvio.abrirModalBulk()">
                        <i class="bi bi-file-earmark-arrow-up me-1"></i>Importar Excel y Reenviar
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($tieneHLExpress): ?>
        <!-- Alerta de Pedidos No Enviados por Reenvío (HL Express) -->
        <div id="hlExpressAlertBanner" class="alert alert-danger border-0 shadow-sm mb-4 <?= ((int)($hlResumen['total'] ?? 0) === 0) ? 'd-none' : '' ?>" style="border-left: 5px solid #dc3545 !important; background: linear-gradient(135deg, #fff5f5 0%, #fee2e2 100%);">
            <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="rounded-circle bg-danger text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:44px;height:44px;">
                        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                    </div>
                    <div>
                        <h6 class="fw-bold text-danger mb-1">
                            Alerta de Reenvío HL Express: Tienes <span id="hlBannerTotal"><?= (int)$hlResumen['total'] ?></span> pedido(s) sin enviar
                        </h6>
                        <div class="small text-dark" id="hlBannerDesglose">
                            <?php
                            $partesDesgloseHL = [];
                            if ((int)$hlResumen['failed'] > 0) $partesDesgloseHL[] = '<strong>' . (int)$hlResumen['failed'] . '</strong> con error de integración';
                            if ((int)$hlResumen['never_sent'] > 0) $partesDesgloseHL[] = '<strong>' . (int)$hlResumen['never_sent'] . '</strong> sin intento de envío';
                            if ((int)$hlResumen['paused'] > 0) $partesDesgloseHL[] = '<strong>' . (int)$hlResumen['paused'] . '</strong> retenido(s) en cola';
                            if ((int)($hlResumen['scheduled'] ?? 0) > 0) $partesDesgloseHL[] = '<strong>' . (int)$hlResumen['scheduled'] . '</strong> programado(s) para corte';
                            echo !empty($partesDesgloseHL) ? implode(' · ', $partesDesgloseHL) : 'Revisa los datos faltantes (code_city, dirección, teléfono o SKU) para completar el reenvío.';
                            ?>
                        </div>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                    <button type="button" class="btn btn-danger btn-sm fw-semibold" onclick="HLExpressReenvio.irATab()">
                        <i class="bi bi-pencil-square me-1"></i>Ver y editar (<span id="hlBannerBtnCount"><?= (int)$hlResumen['total'] ?></span>)
                    </button>
                    <button type="button" class="btn btn-outline-success btn-sm fw-semibold bg-white" onclick="HLExpressReenvio.descargarExcel()">
                        <i class="bi bi-file-earmark-excel me-1"></i>Descargar Excel
                    </button>
                    <button type="button" class="btn btn-primary btn-sm fw-semibold" onclick="HLExpressReenvio.abrirModalBulk()">
                        <i class="bi bi-file-earmark-arrow-up me-1"></i>Importar Excel y Reenviar
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Tabs -->
    <ul class="nav nav-pills mb-4 bg-light p-2 rounded border" id="pills-tab" role="tablist">
        <!-- Tab: Pedidos Activos -->
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $showPedidos ?> d-flex align-items-center gap-2"
                id="pills-pedidos-tab"
                data-bs-toggle="pill"
                data-bs-target="#pills-pedidos"
                type="button"
                onclick="history.pushState(null, '', '?tab=pedidos')">
                <i class="bi bi-box-seam-fill text-primary"></i>
                <span>En Proceso</span>
                <?php if ($countActivos > 0): ?>
                    <span class="badge bg-primary rounded-pill"><?= $countActivos ?></span>
                <?php endif; ?>
            </button>
        </li>

        <!-- Tab: Actualizaciones -->
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $showUpdates ?> d-flex align-items-center gap-2"
                id="pills-updates-tab"
                data-bs-toggle="pill"
                data-bs-target="#pills-updates"
                type="button"
                onclick="history.pushState(null, '', '?tab=updates')">
                <i class="bi bi-bell-fill text-info"></i>
                <span>Actualizaciones</span>
            </button>
        </li>

        <!-- Tab: Historial -->
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $showAll ?> d-flex align-items-center gap-2"
                id="pills-all-tab"
                data-bs-toggle="pill"
                data-bs-target="#pills-all"
                type="button"
                onclick="history.pushState(null, '', '?tab=all')">
                <i class="bi bi-archive-fill"></i>
                <span>Historial Completo</span>
            </button>
        </li>

        <!-- Tab: Liquidados -->
        <li class="nav-item" role="presentation">
            <button class="nav-link <?= $showLiq ?> d-flex align-items-center gap-2"
                id="pills-liq-tab"
                data-bs-toggle="pill"
                data-bs-target="#pills-liq"
                type="button"
                onclick="history.pushState(null, '', '?tab=liq')">
                <i class="bi bi-cash-coin text-success"></i>
                <span>Liquidados</span>
                <?php if ($liquidadosTotal > 0): ?>
                    <span class="badge bg-success rounded-pill"><?= $liquidadosTotal ?></span>
                <?php endif; ?>
            </button>
        </li>

        <!-- Tab: Novedades HL Express -->
        <?php if ($tieneHLExpress): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $showNovedades ?> d-flex align-items-center gap-2"
                    id="pills-novedades-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-novedades"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=novedades'); cargarNovedadesTab();">
                    <i class="bi bi-exclamation-triangle-fill text-warning"></i>
                    <span>Novedades</span>
                    <span class="badge rounded-pill text-dark" id="badgeNovedadesCount"
                        style="background:#ff8d33;">...</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= ($activeTab === 'envios') ? 'active' : '' ?> d-flex align-items-center gap-2"
                    id="pills-envios-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-envios"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=envios'); cargarEnviosTab();">
                    <i class="bi bi-box-seam text-primary"></i>
                    <span>Envíos HL</span>
                    <span class="badge rounded-pill bg-primary text-white" id="badgeEnviosCount">...</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $showHLExpress ?> d-flex align-items-center gap-2"
                    id="pills-hlexpress-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-hlexpress"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=hlexpress'); if (window.HLExpressReenvio) window.HLExpressReenvio.cargarLista(false);">
                    <i class="bi bi-exclamation-octagon-fill <?= ((int)($hlResumen['total'] ?? 0) > 0) ? 'text-danger' : 'text-success' ?>" id="iconHLExpressTab"></i>
                    <span>Reenvío HL Express</span>
                    <span class="badge rounded-pill <?= ((int)($hlResumen['total'] ?? 0) > 0) ? 'bg-danger' : 'bg-success' ?>" id="badgeHLExpressCount">
                        <?= (int)($hlResumen['total'] ?? 0) ?>
                    </span>
                </button>
            </li>
        <?php endif; ?>

        <!-- Tab: Control de Estados C807 (Exclusivo Proveedor Yall-Ego El Salvador) -->
        <?php if ($tieneC807): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $showC807 ?> d-flex align-items-center gap-2"
                    id="pills-c807-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-c807"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=c807'); cargarEstadosC807Tab();">
                    <i class="bi bi-arrow-left-right text-warning"></i>
                    <span>Estados C807</span>
                    <span class="badge rounded-pill text-dark" id="badgeC807Count"
                        style="background:#f39c12;">...</span>
                </button>
            </li>
        <?php endif; ?>

        <!-- Tab: Control de Estados MailAmericas El Salvador (Proveedor/Usuario con regla asociada) -->
        <?php if ($tieneMailAmericasSV): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $showMlaSv ?> d-flex align-items-center gap-2"
                    id="pills-mla-sv-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-mla-sv"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=mailamericas_sv'); cargarEstadosMlaSvTab(false);">
                    <i class="bi bi-send-check text-primary"></i>
                    <span>Estados MailAmericas</span>
                    <span class="badge rounded-pill text-white" id="badgeMlaSvCount"
                        style="background:#2563eb;">...</span>
                </button>
            </li>
        <?php endif; ?>

        <!-- Tab: Pedidos sin enviar / Reenvío DovExpress & Control de Estados DovExpress -->
        <?php if ($tieneDovExpress): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $showDovExpress ?> d-flex align-items-center gap-2"
                    id="pills-dovexpress-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-dovexpress"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=dovexpress'); if (window.DovExpressReenvio) window.DovExpressReenvio.cargarLista(false);">
                    <i class="bi bi-exclamation-octagon-fill <?= ((int)($dovResumen['total'] ?? 0) > 0) ? 'text-danger' : 'text-success' ?>" id="iconDovExpressTab"></i>
                    <span>Reenvío DovExpress</span>
                    <span class="badge rounded-pill <?= ((int)($dovResumen['total'] ?? 0) > 0) ? 'bg-danger' : 'bg-success' ?>" id="badgeDovExpressCount">
                        <?= (int)($dovResumen['total'] ?? 0) ?>
                    </span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link <?= $showDovEstados ?> d-flex align-items-center gap-2"
                    id="pills-dov-estados-tab"
                    data-bs-toggle="pill"
                    data-bs-target="#pills-dov-estados"
                    type="button"
                    onclick="history.pushState(null, '', '?tab=dovexpress_estados'); if (window.DovExpressEstados) window.DovExpressEstados.cargarLista(false);">
                    <i class="bi bi-cloud-check-fill text-success"></i>
                    <span>Estados DovExpress</span>
                    <span class="badge rounded-pill text-white" id="badgeDovEstadosCount"
                        style="background:#059669;">...</span>
                </button>
            </li>
        <?php endif; ?>
    </ul>

    <div class="tab-content" id="pills-tabContent">

        <!-- TAB: PEDIDOS ACTIVOS (GRID DE CARDS) -->
        <div class="tab-pane fade <?= $panePedidos ?>" id="pills-pedidos" role="tabpanel">

            <!-- Barra de Filtros + Excel (Tab Pedidos Activos) -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom-0 pt-3 pb-0">
                    <span class="fw-semibold text-muted small text-uppercase">
                        <i class="bi bi-funnel me-1"></i> Filtros
                    </span>
                </div>
                <div class="card-body pt-2">
                    <form method="GET" action="<?= RUTA_URL ?>logistica/dashboard" id="formFiltrosPedidos">
                        <input type="hidden" name="tab" value="pedidos">

                        <!-- Fila 1: Campos de filtro (todos en una fila) -->
                        <div class="row g-2 mb-2">
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-calendar-event me-1"></i>Desde
                                </label>
                                <input type="date" name="fecha_desde" class="form-control form-control-sm" value="<?= htmlspecialchars($filtros['fecha_desde']) ?>">
                            </div>
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-calendar-check me-1"></i>Hasta
                                </label>
                                <input type="date" name="fecha_hasta" class="form-control form-control-sm" value="<?= htmlspecialchars($filtros['fecha_hasta']) ?>">
                            </div>
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-person me-1"></i>Cliente
                                </label>
                                <select name="id_cliente" class="form-select form-select-sm">
                                    <option value="0">Todos</option>
                                    <?php foreach ($clientesLista as $cli): ?>
                                        <option value="<?= (int)$cli['id'] ?>" <?= (int)$filtros['id_cliente'] === (int)$cli['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($cli['nombre']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-tag me-1"></i>Estado
                                </label>
                                <select name="id_estado" class="form-select form-select-sm">
                                    <option value="0">Todos</option>
                                    <?php
                                    // Tab "En Proceso": estados activos incluye Reprogramado (4)
                                    $estadosEnProceso = array_filter($estadosDisponibles, fn($e) => in_array((int)$e['id'], [1, 2, 4]));
                                    foreach ($estadosEnProceso as $est): ?>
                                        <option value="<?= (int)$est['id'] ?>" <?= (int)$filtros['id_estado'] === (int)$est['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($est['nombre_estado']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-12 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-search me-1"></i>Buscar
                                </label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-white"><i class="bi bi-hash"></i></span>
                                    <input type="text" name="search" class="form-control" placeholder="Orden / nombre..." value="<?= htmlspecialchars($filtros['search']) ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Fila 2: Botones de acción -->
                        <div class="row g-2">
                            <div class="col-sm-3 col-md-3">
                                <button type="submit" class="btn btn-primary btn-sm w-100">
                                    <i class="bi bi-search me-1"></i> Aplicar filtros
                                </button>
                            </div>
                            <div class="col-sm-3 col-md-3">
                                <a href="<?= RUTA_URL ?>logistica/dashboard?tab=pedidos"
                                    class="btn btn-outline-secondary btn-sm w-100">
                                    <i class="bi bi-x-circle me-1"></i> Limpiar
                                </a>
                            </div>
                            <div class="col-sm-3 col-md-3">
                                <a href="<?= RUTA_URL ?>logistica/export_pedidos_excel?tab=pedidos&fecha_desde=<?= urlencode($filtros['fecha_desde']) ?>&fecha_hasta=<?= urlencode($filtros['fecha_hasta']) ?>&id_cliente=<?= (int)$filtros['id_cliente'] ?>&id_estado=<?= (int)$filtros['id_estado'] ?>&search=<?= urlencode($filtros['search']) ?>"
                                    class="btn btn-success btn-sm w-100">
                                    <i class="bi bi-file-earmark-excel me-1"></i> Descargar Excel
                                </a>
                            </div>
                            <?php if (isCliente() || isProveedor() || isSuperAdmin()): ?>
                                <div class="col-sm-3 col-md-3">
                                    <button type="button" class="btn btn-warning btn-sm w-100" id="btnAbrirBulk" onclick="abrirModalBulk()" title="Actualizar estado, comentario y tracking">
                                        <i class="bi bi-file-earmark-arrow-up me-1"></i> Actualizar masivo
                                    </button>
                                </div>
                                <div class="col-sm-3 col-md-3">
                                    <button type="button" class="btn btn-sm w-100 text-white" id="btnAbrirBulkInfo" onclick="abrirModalBulkInformativo()" title="Actualizar destinatario, teléfono, dirección, depto, municipio, calles, ubicación, CP y courier" style="background:#1B3B6F; border-color:#1B3B6F;">
                                        <i class="bi bi-person-lines-fill me-1"></i> Actualizar Informativo
                                    </button>
                                </div>
                                <?php if ($tieneHLExpress): ?>
                                <div class="col-sm-3 col-md-3">
                                    <button type="button" class="btn btn-outline-warning btn-sm w-100" onclick="abrirModalBulkHL()" title="Cargar códigos de ciudad para HL Express">
                                        <i class="bi bi-file-earmark-spreadsheet me-1"></i> Code City (HL)
                                    </button>
                                </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>

                    </form>
                </div>
            </div>

            <?php if (empty($pedidosActivos)): ?>
                <div class="text-center py-5 border rounded bg-light">
                    <i class="bi bi-box2 display-1 text-muted opacity-25"></i>
                    <h5 class="mt-3 text-muted">Sin pedidos activos</h5>
                    <p class="text-muted">No tienes pedidos en tránsito o pendientes por el momento.</p>
                </div>
            <?php else: ?>
                <div class="row" id="gridActivos">
                    <?php foreach ($pedidosActivos as $p):
                        $color = getBadgeColor($p['estado'], $estadoColores);
                    ?>
                        <div class="col-md-6 col-lg-4 mb-4 card-item">
                            <div class="card h-100 shadow-sm border-0 position-relative" style="transition: transform 0.2s;">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between mb-3">
                                        <div>
                                            <span class="badge bg-light text-dark border">
                                                #<?= htmlspecialchars($p['numero_orden']) ?>
                                            </span>
                                            <?php if ($tieneHLExpress && in_array((int)$p['id'], $idsPedidosHLPendientes, true)): ?>
                                                <button type="button"
                                                    class="btn btn-danger btn-sm py-0 px-2 ms-1 border-0"
                                                    style="font-size:0.72rem;"
                                                    onclick="if (window.HLExpressReenvio) window.HLExpressReenvio.editarPorId(<?= (int)$p['id'] ?>);"
                                                    title="No enviado por reenvío a HL Express — clic para corregir y reenviar">
                                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>Sin enviar (HL Express)
                                                </button>
                                            <?php elseif ($tieneHLExpress && isset($idsPedidosHLProgramados[(int)$p['id']])): ?>
                                                <?php $hlProgInfo = $idsPedidosHLProgramados[(int)$p['id']]; ?>
                                                <a href="<?= RUTA_URL ?>logistica/ver/<?= (int)$p['id'] ?>"
                                                   class="badge text-decoration-none ms-1"
                                                   style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;font-size:0.72rem;"
                                                   title="Envío programado a HL Express<?= !empty($hlProgInfo['is_due']) ? ' (corte vencido, pendiente de corrida)' : '' ?>">
                                                    <i class="bi bi-clock-fill me-1"></i>Corte HL: <?= htmlspecialchars((string)($hlProgInfo['scheduled_local_label'] ?? 'Programado')) ?>
                                                </a>
                                            <?php elseif (in_array((int)$p['id'], $idsPedidosHLExpress, true)): ?>
                                                <span class="badge bg-dark text-white border ms-1" title="Integrado con HL Express">
                                                    <i class="bi bi-truck text-warning"></i>
                                                </span>
                                            <?php endif; ?>
                                            <?php if ($tieneDovExpress && in_array((int)$p['id'], $idsPedidosDovPendientes, true)): ?>
                                                <button type="button"
                                                    class="btn btn-danger btn-sm py-0 px-2 ms-1 border-0"
                                                    style="font-size:0.72rem;"
                                                    onclick="if (window.DovExpressReenvio) window.DovExpressReenvio.editarPorId(<?= (int)$p['id'] ?>);"
                                                    title="No enviado por reenvío a DovExpress — clic para corregir y reenviar">
                                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>Sin enviar (DovExpress)
                                                </button>
                                            <?php elseif ($tieneDovExpress && isset($idsPedidosDovProgramados[(int)$p['id']])): ?>
                                                <?php $dovProgInfo = $idsPedidosDovProgramados[(int)$p['id']]; ?>
                                                <a href="<?= RUTA_URL ?>logistica/ver/<?= (int)$p['id'] ?>"
                                                   class="badge text-decoration-none ms-1"
                                                   style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;font-size:0.72rem;"
                                                   title="Envío programado a DovExpress<?= !empty($dovProgInfo['is_due']) ? ' (corte vencido, pendiente de corrida)' : '' ?>">
                                                    <i class="bi bi-clock-fill me-1"></i>Corte: <?= htmlspecialchars((string)($dovProgInfo['scheduled_local_label'] ?? 'Programado')) ?>
                                                </a>
                                            <?php elseif ($tieneDovExpress && in_array((int)$p['id'], $idsPedidosDovExitosos, true)): ?>
                                                <span class="badge bg-success text-white ms-1" title="Enviado exitosamente a DovExpress">
                                                    <i class="bi bi-check-circle-fill me-1"></i>DovExpress
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <span class="badge" style="<?= $color ?>"><?= htmlspecialchars($p['estado']) ?></span>
                                    </div>

                                    <h5 class="card-title fw-bold text-dark mb-1">
                                        <?= htmlspecialchars($p['destinatario']) ?>
                                    </h5>
                                    <div class="d-flex align-items-center text-muted small mb-3">
                                        <i class="bi bi-telephone me-1"></i> <?= htmlspecialchars($p['telefono']) ?>
                                    </div>

                                    <?php 
                                    $esEconGlobal = (isEconGlobalUser() || isEconGlobalOrder($p) || in_array($p['id'], $idsPedidosHLExpress) || (!empty($p['courier_service']) && stripos($p['courier_service'], 'hl express') !== false));
                                    $showCourier = (canViewCourier() || $esEconGlobal) && !empty($p['courier_service']);
                                    $showTrackingCard = canViewTracking() && !empty($p['numero_traking']);
                                    if ($showCourier || $showTrackingCard): 
                                        $displayCourier = $showCourier ? (getDisplayCourierName($p['courier_service']) ?: $p['courier_service']) : null;
                                    ?>
                                    <div class="d-flex flex-wrap align-items-center gap-1 mb-2">
                                        <?php if ($showCourier): ?>
                                            <span class="badge bg-info text-dark"><i class="bi bi-truck me-1"></i><?= htmlspecialchars($displayCourier) ?></span>
                                        <?php endif; ?>
                                        <?php if ($showTrackingCard): ?>
                                            <span class="badge bg-primary font-monospace" title="Tracking"><i class="bi bi-upc-scan me-1"></i><?= htmlspecialchars($p['numero_traking']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>

                                    <hr class="my-3 opacity-25">

                                    <div class="d-flex justify-content-between align-items-end">
                                        <div>
                                            <small class="text-muted d-block text-uppercase" style="font-size: 0.7rem;">Total</small>
                                            <span class="fw-bold fs-5 text-dark">
                                                <?= htmlspecialchars($p['moneda'] ?? 'GTQ') ?>
                                                <?= number_format($p['precio_total_local'] ?? 0, 2) ?>
                                            </span>
                                        </div>
                                        <a href="<?= RUTA_URL ?>logistica/ver/<?= $p['id'] ?>" class="btn btn-outline-primary rounded-circle" title="Ver Detalles">
                                            <i class="bi bi-arrow-right"></i>
                                        </a>
                                    </div>
                                </div>
                                <div class="card-footer bg-light border-top-0 py-2">
                                    <small class="text-muted">
                                        <i class="bi bi-calendar-event me-1"></i> Ingreso: <?= date('d/m/Y', strtotime($p['fecha_ingreso'])) ?>
                                    </small>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php
            // Mostrar paginación solo si hay más de una página
            if (!empty($data['pagination']) && $data['pagination']['total_pages'] > 1):
                $pagination = $data['pagination'];
                $currentPage = $pagination['current_page'];
                $totalPages = $pagination['total_pages'];
                $total = $pagination['total'];
                $perPage = $pagination['per_page'];

                // Calcular rango de pedidos mostrados
                $start = (($currentPage - 1) * $perPage) + 1;
                $end = min($currentPage * $perPage, $total);

                // Construir URL base con todos los filtros activos
                $baseUrl = RUTA_URL . 'logistica/dashboard?tab=pedidos&';
                $params = [];
                if (!empty($filtros['fecha_desde']))  $params[] = 'fecha_desde='  . urlencode($filtros['fecha_desde']);
                if (!empty($filtros['fecha_hasta']))  $params[] = 'fecha_hasta='  . urlencode($filtros['fecha_hasta']);
                if (!empty($filtros['search']))       $params[] = 'search='       . urlencode($filtros['search']);
                if (!empty($filtros['id_cliente']))   $params[] = 'id_cliente='   . (int)$filtros['id_cliente'];
                if (!empty($filtros['id_estado']))    $params[] = 'id_estado='    . (int)$filtros['id_estado'];
                $baseUrl .= implode('&', $params) . (count($params) > 0 ? '&' : '');
            ?>
                <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
                    <div class="text-muted small">
                        Mostrando <strong><?= $start ?></strong>&ndash;<strong><?= $end ?></strong> de <strong><?= $total ?></strong> pedidos
                        <?php if (!empty($filtros['fecha_desde']) && !empty($filtros['fecha_hasta'])): ?>
                            &nbsp;<span class="badge bg-light text-secondary border">
                                <i class="bi bi-calendar3 me-1"></i>
                                <?= date('d/m/Y', strtotime($filtros['fecha_desde'])) ?> &ndash; <?= date('d/m/Y', strtotime($filtros['fecha_hasta'])) ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!empty($filtros['search'])): ?>
                            <span class="badge bg-light text-secondary border ms-1">
                                <i class="bi bi-search me-1"></i><?= htmlspecialchars($filtros['search']) ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!empty($filtros['id_estado'])): ?>
                            <?php $estNombre = '';
                            foreach ($estadosDisponibles as $e) {
                                if ((int)$e['id'] === (int)$filtros['id_estado']) {
                                    $estNombre = $e['nombre_estado'];
                                    break;
                                }
                            } ?>
                            <?php if ($estNombre): ?>
                                <span class="badge bg-light text-secondary border ms-1">
                                    <i class="bi bi-tag me-1"></i><?= htmlspecialchars($estNombre) ?>
                                </span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <nav aria-label="Paginación de pedidos">
                        <ul class="pagination pagination-sm mb-0">
                            <!-- Primera página -->
                            <li class="page-item <?= $currentPage == 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrl ?>page=1" aria-label="Primera">
                                    <i class="bi bi-chevron-double-left"></i>
                                </a>
                            </li>

                            <!-- Página anterior -->
                            <li class="page-item <?= $currentPage == 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrl ?>page=<?= max(1, $currentPage - 1) ?>" aria-label="Anterior">
                                    <i class="bi bi-chevron-left"></i>
                                </a>
                            </li>

                            <?php
                            // Mostrar números de página (máximo 5)
                            $startPage = max(1, $currentPage - 2);
                            $endPage = min($totalPages, $currentPage + 2);

                            for ($i = $startPage; $i <= $endPage; $i++):
                            ?>
                                <li class="page-item <?= $i == $currentPage ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= $baseUrl ?>page=<?= $i ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>

                            <!-- Página siguiente -->
                            <li class="page-item <?= $currentPage == $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrl ?>page=<?= min($totalPages, $currentPage + 1) ?>" aria-label="Siguiente">
                                    <i class="bi bi-chevron-right"></i>
                                </a>
                            </li>

                            <!-- Última página -->
                            <li class="page-item <?= $currentPage == $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrl ?>page=<?= $totalPages ?>" aria-label="Última">
                                    <i class="bi bi-chevron-double-right"></i>
                                </a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB: ACTUALIZACIONES -->
        <div class="tab-pane fade <?= $paneUpdates ?>" id="pills-updates" role="tabpanel">
            <div class="row">
                <?php if (empty($notificaciones)): ?>
                    <div class="col-12 text-center py-5 text-muted">
                        <i class="bi bi-bell-slash display-4 opacity-25"></i>
                        <p class="mt-3">No hay actualizaciones recientes.</p>
                    </div>
                <?php else: ?>
                    <?php
                    $uniqueNotifs = [];
                    foreach ($notificaciones as $notif) {
                        // Como vienen ordenadas por fecha DESC, la primera que encontremos es la más reciente
                        if (!isset($uniqueNotifs[$notif['pedido_id']])) {
                            $uniqueNotifs[$notif['pedido_id']] = $notif;
                        }
                    }

                    foreach ($uniqueNotifs as $notif):
                        renderNotificationCard($notif);
                    endforeach;
                    ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB: HISTORIAL COMPLETO -->
        <div class="tab-pane fade <?= $paneAll ?>" id="pills-all" role="tabpanel">

            <!-- Barra de Filtros Avanzados + Excel (Tab Historial Completo) -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom-0 pt-3 pb-0">
                    <span class="fw-semibold text-muted small text-uppercase">
                        <i class="bi bi-funnel me-1"></i> Filtros
                    </span>
                </div>
                <div class="card-body pt-2">
                    <form method="GET" action="<?= RUTA_URL ?>logistica/dashboard">
                        <input type="hidden" name="tab" value="all">

                        <!-- Fila 1: Campos de filtro (todos en una fila) -->
                        <div class="row g-2 mb-2">
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-calendar-event me-1"></i>Desde
                                </label>
                                <input type="date" name="fecha_desde" class="form-control form-control-sm" value="<?= htmlspecialchars($filtrosHistorial['fecha_desde']) ?>">
                            </div>
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-calendar-check me-1"></i>Hasta
                                </label>
                                <input type="date" name="fecha_hasta" class="form-control form-control-sm" value="<?= htmlspecialchars($filtrosHistorial['fecha_hasta']) ?>">
                            </div>
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-person me-1"></i>Cliente
                                </label>
                                <select name="id_cliente" class="form-select form-select-sm">
                                    <option value="0">Todos</option>
                                    <?php foreach ($clientesLista as $cli): ?>
                                        <option value="<?= (int)$cli['id'] ?>" <?= (int)$filtrosHistorial['id_cliente'] === (int)$cli['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($cli['nombre']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-6 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-tag me-1"></i>Estado
                                </label>
                                <select name="id_estado" class="form-select form-select-sm">
                                    <option value="0">Todos</option>
                                    <?php foreach ($estadosDisponibles as $est): ?>
                                        <option value="<?= (int)$est['id'] ?>" <?= (int)$filtrosHistorial['id_estado'] === (int)$est['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($est['nombre_estado']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-12 col-md">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-search me-1"></i>Buscar
                                </label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-white"><i class="bi bi-hash"></i></span>
                                    <input type="text" name="search" class="form-control" placeholder="Orden / nombre..." value="<?= htmlspecialchars($filtrosHistorial['search']) ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Fila 2: Botones de acción -->
                        <div class="row g-2">
                            <div class="col-sm-3 col-md-3">
                                <button type="submit" class="btn btn-primary btn-sm w-100">
                                    <i class="bi bi-search me-1"></i> Aplicar filtros
                                </button>
                            </div>
                            <div class="col-sm-3 col-md-3">
                                <a href="<?= RUTA_URL ?>logistica/dashboard?tab=all"
                                    class="btn btn-outline-secondary btn-sm w-100">
                                    <i class="bi bi-x-circle me-1"></i> Limpiar
                                </a>
                            </div>
                            <div class="col-sm-3 col-md-3">
                                <a href="<?= RUTA_URL ?>logistica/export_pedidos_excel?tab=all&fecha_desde=<?= urlencode($filtrosHistorial['fecha_desde']) ?>&fecha_hasta=<?= urlencode($filtrosHistorial['fecha_hasta']) ?>&id_cliente=<?= (int)$filtrosHistorial['id_cliente'] ?>&id_estado=<?= (int)$filtrosHistorial['id_estado'] ?>&search=<?= urlencode($filtrosHistorial['search']) ?>"
                                    class="btn btn-success btn-sm w-100">
                                    <i class="bi bi-file-earmark-excel me-1"></i> Descargar Excel
                                </a>
                            </div>
                            <?php if (isCliente() || isProveedor() || isSuperAdmin()): ?>
                                <div class="col-sm-3 col-md-3">
                                    <button type="button" class="btn btn-warning btn-sm w-100" onclick="abrirModalBulk()" title="Actualizar estado, comentario y tracking">
                                        <i class="bi bi-file-earmark-arrow-up me-1"></i> Actualizar masivo
                                    </button>
                                </div>
                                <div class="col-sm-3 col-md-3">
                                    <button type="button" class="btn btn-sm w-100 text-white" onclick="abrirModalBulkInformativo()" title="Actualizar destinatario, teléfono, dirección, depto, municipio, calles, ubicación, CP y courier" style="background:#1B3B6F; border-color:#1B3B6F;">
                                        <i class="bi bi-person-lines-fill me-1"></i> Actualizar Informativo
                                    </button>
                                </div>
                                <?php if ($tieneHLExpress): ?>
                                <div class="col-sm-3 col-md-3">
                                    <button type="button" class="btn btn-outline-warning btn-sm w-100" onclick="abrirModalBulkHL()" title="Cargar códigos de ciudad para HL Express">
                                        <i class="bi bi-file-earmark-spreadsheet me-1"></i> Code City (HL)
                                    </button>
                                </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>

                    </form>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle border" id="tablaHistorial">
                    <thead class="table-light">
                        <tr>
                            <th>Orden</th>
                            <th>Destinatario</th>
                            <th>Courier</th>
                            <th>Fecha</th>
                            <th>Total</th>
                            <th>Estado</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($historialCompleto)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4">No se encontraron registros.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($historialCompleto as $p):
                                $color = getBadgeColor($p['estado'], $estadoColores);
                            ?>
                                <tr>
                                    <td>
                                        <?= htmlspecialchars($p['numero_orden']) ?>
                                        <?php if ($tieneHLExpress && in_array((int)$p['id'], $idsPedidosHLPendientes, true)): ?>
                                            <button type="button"
                                                class="btn btn-danger btn-sm py-0 px-1 ms-1 border-0"
                                                style="font-size: 0.7rem;"
                                                onclick="if (window.HLExpressReenvio) window.HLExpressReenvio.editarPorId(<?= (int)$p['id'] ?>);"
                                                title="No enviado por reenvío a HL Express — clic para corregir y reenviar">
                                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Sin enviar HL
                                            </button>
                                        <?php elseif ($tieneHLExpress && isset($idsPedidosHLProgramados[(int)$p['id']])): ?>
                                            <?php $hlProgInfoH = $idsPedidosHLProgramados[(int)$p['id']]; ?>
                                            <a href="<?= RUTA_URL ?>logistica/ver/<?= (int)$p['id'] ?>"
                                               class="badge text-decoration-none ms-1"
                                               style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;font-size:0.7rem;"
                                               title="Envío programado a HL Express">
                                                <i class="bi bi-clock-fill me-1"></i>Corte HL: <?= htmlspecialchars((string)($hlProgInfoH['scheduled_local_label'] ?? 'Programado')) ?>
                                            </a>
                                        <?php elseif (in_array((int)$p['id'], $idsPedidosHLExpress, true)): ?>
                                            <span class="badge bg-dark text-white border ms-1" title="Integrado con HL Express" style="font-size: 0.7rem; padding: 0.2rem 0.3rem;">
                                                <i class="bi bi-truck text-warning"></i>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($tieneDovExpress && in_array((int)$p['id'], $idsPedidosDovPendientes, true)): ?>
                                            <button type="button"
                                                class="btn btn-danger btn-sm py-0 px-1 ms-1 border-0"
                                                style="font-size: 0.7rem;"
                                                onclick="if (window.DovExpressReenvio) window.DovExpressReenvio.editarPorId(<?= (int)$p['id'] ?>);"
                                                title="No enviado por reenvío a DovExpress — clic para corregir y reenviar">
                                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Sin enviar
                                            </button>
                                        <?php elseif ($tieneDovExpress && isset($idsPedidosDovProgramados[(int)$p['id']])): ?>
                                            <?php $dovProgInfoH = $idsPedidosDovProgramados[(int)$p['id']]; ?>
                                            <a href="<?= RUTA_URL ?>logistica/ver/<?= (int)$p['id'] ?>"
                                               class="badge text-decoration-none ms-1"
                                               style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;font-size:0.7rem;"
                                               title="Envío programado a DovExpress">
                                                <i class="bi bi-clock-fill me-1"></i>Corte: <?= htmlspecialchars((string)($dovProgInfoH['scheduled_local_label'] ?? 'Programado')) ?>
                                            </a>
                                        <?php elseif ($tieneDovExpress && in_array((int)$p['id'], $idsPedidosDovExitosos, true)): ?>
                                            <span class="badge bg-success text-white ms-1" style="font-size:0.7rem;" title="Enviado a DovExpress">
                                                <i class="bi bi-check-circle-fill"></i> DovExpress
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><?= htmlspecialchars($p['destinatario']) ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($p['direccion']) ?></small>
                                    </td>
                                    <td>
                                        <?php 
                                        $esEconGlobalH = (isEconGlobalUser() || isEconGlobalOrder($p) || in_array($p['id'], $idsPedidosHLExpress) || (!empty($p['courier_service']) && stripos($p['courier_service'], 'hl express') !== false));
                                        $showCourierH = (canViewCourier() || $esEconGlobalH) && !empty($p['courier_service']);
                                        if ($showCourierH): 
                                            $displayCourierH = getDisplayCourierName($p['courier_service']) ?: $p['courier_service'];
                                        ?>
                                            <span class="badge bg-info text-dark"><i class="bi bi-truck me-1"></i><?= htmlspecialchars($displayCourierH) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                        <?php if (canViewTracking() && !empty($p['numero_traking'])): ?>
                                            <span class="badge bg-primary font-monospace d-block mt-1" title="Tracking">
                                                <i class="bi bi-upc-scan"></i> <?= htmlspecialchars($p['numero_traking']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= date('d/m/Y', strtotime($p['fecha_ingreso'])) ?></td>
                                    <td><?= htmlspecialchars($p['moneda']) ?> <?= number_format($p['precio_total_local'], 2) ?></td>
                                    <td><span class="badge" style="<?= $color ?>"><?= htmlspecialchars($p['estado']) ?></span></td>
                                    <td class="text-end">
                                        <div class="dropdown">
                                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                                Acciones
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end">
                                                <li><a class="dropdown-item" href="<?= RUTA_URL ?>logistica/ver/<?= $p['id'] ?>"><i class="bi bi-eye me-2"></i>Ver Detalles</a></li>
                                                <?php
                                                $esEntregadoBloqueadoDash = !isSuperAdmin() && isDeliveredLockedState((int)($p['id_estado'] ?? 0));
                                                $esCerradoDash = in_array(strtoupper(trim((string)($p['estado'] ?? ''))), ['ENTREGADO', 'ENTREGADO - LIQUIDADO', 'ENTREGADO – LIQUIDADO', 'CANCELADO', 'DEVOLUCION COMPLETA', 'LIQUIDADO'], true);
                                                if (!$esEntregadoBloqueadoDash && (isSuperAdmin() || !$esCerradoDash)):
                                                ?>
                                                    <li>
                                                        <hr class="dropdown-divider">
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item text-warning" href="#" onclick="event.preventDefault(); openStatusModal(<?= $p['id'] ?>, '<?= htmlspecialchars($p['numero_orden']) ?>')">
                                                            <i class="bi bi-arrow-repeat me-2"></i>Cambiar Estado
                                                        </a>
                                                    </li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php
            // Paginación Historial Completo
            if (!empty($paginationH) && $paginationH['total_pages'] > 1):
                $curH     = $paginationH['current_page'];
                $totPH    = $paginationH['total_pages'];
                $totalH   = $paginationH['total'];
                $perH     = $paginationH['per_page'];
                $startH   = (($curH - 1) * $perH) + 1;
                $endH     = min($curH * $perH, $totalH);

                // URL base conservando todos los filtros del historial
                $baseUrlH = RUTA_URL . 'logistica/dashboard?tab=all&';
                $paramsH  = [];
                if (!empty($filtrosHistorial['fecha_desde'])) $paramsH[] = 'fecha_desde=' . urlencode($filtrosHistorial['fecha_desde']);
                if (!empty($filtrosHistorial['fecha_hasta'])) $paramsH[] = 'fecha_hasta=' . urlencode($filtrosHistorial['fecha_hasta']);
                if (!empty($filtrosHistorial['search']))      $paramsH[] = 'search='      . urlencode($filtrosHistorial['search']);
                if (!empty($filtrosHistorial['id_cliente']))  $paramsH[] = 'id_cliente='  . (int)$filtrosHistorial['id_cliente'];
                if (!empty($filtrosHistorial['id_estado']))   $paramsH[] = 'id_estado='   . (int)$filtrosHistorial['id_estado'];
                $baseUrlH .= implode('&', $paramsH) . (count($paramsH) > 0 ? '&' : '');
            ?>
                <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
                    <div class="text-muted small">
                        Mostrando <strong><?= $startH ?></strong>&ndash;<strong><?= $endH ?></strong> de <strong><?= $totalH ?></strong> pedidos
                        <?php if (!empty($filtrosHistorial['fecha_desde']) && !empty($filtrosHistorial['fecha_hasta'])): ?>
                            &nbsp;<span class="badge bg-light text-secondary border">
                                <i class="bi bi-calendar3 me-1"></i>
                                <?= date('d/m/Y', strtotime($filtrosHistorial['fecha_desde'])) ?> &ndash; <?= date('d/m/Y', strtotime($filtrosHistorial['fecha_hasta'])) ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!empty($filtrosHistorial['search'])): ?>
                            <span class="badge bg-light text-secondary border ms-1">
                                <i class="bi bi-search me-1"></i><?= htmlspecialchars($filtrosHistorial['search']) ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!empty($filtrosHistorial['id_estado'])): ?>
                            <?php $estNombreH = '';
                            foreach ($estadosDisponibles as $e) {
                                if ((int)$e['id'] === (int)$filtrosHistorial['id_estado']) {
                                    $estNombreH = $e['nombre_estado'];
                                    break;
                                }
                            } ?>
                            <?php if ($estNombreH): ?>
                                <span class="badge bg-light text-secondary border ms-1">
                                    <i class="bi bi-tag me-1"></i><?= htmlspecialchars($estNombreH) ?>
                                </span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <nav aria-label="Paginación historial">
                        <ul class="pagination pagination-sm mb-0">
                            <li class="page-item <?= $curH == 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrlH ?>page_h=1"><i class="bi bi-chevron-double-left"></i></a>
                            </li>
                            <li class="page-item <?= $curH == 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrlH ?>page_h=<?= max(1, $curH - 1) ?>"><i class="bi bi-chevron-left"></i></a>
                            </li>
                            <?php
                            $spH = max(1, $curH - 2);
                            $epH = min($totPH, $curH + 2);
                            for ($i = $spH; $i <= $epH; $i++): ?>
                                <li class="page-item <?= $i == $curH ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= $baseUrlH ?>page_h=<?= $i ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?= $curH == $totPH ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrlH ?>page_h=<?= min($totPH, $curH + 1) ?>"><i class="bi bi-chevron-right"></i></a>
                            </li>
                            <li class="page-item <?= $curH == $totPH ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= $baseUrlH ?>page_h=<?= $totPH ?>"><i class="bi bi-chevron-double-right"></i></a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>

        </div><!-- /pills-all -->

        <!-- TAB: LIQUIDADOS -->
        <div class="tab-pane fade <?= $paneLiq ?>" id="pills-liq" role="tabpanel">

            <!-- Filtros Liquidados -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom-0 pt-3 pb-0">
                    <span class="fw-semibold text-muted small text-uppercase">
                        <i class="bi bi-funnel me-1"></i> Filtros
                    </span>
                </div>
                <div class="card-body pt-2">
                    <form method="GET" action="<?= RUTA_URL ?>logistica/dashboard">
                        <input type="hidden" name="tab" value="liq">

                        <!-- Fila 1: Campos de filtro -->
                        <div class="row g-2 mb-2">
                            <div class="col-sm-6 col-md-4">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-calendar-event me-1"></i>Liq. Desde
                                </label>
                                <input type="date" name="liq_desde"
                                    class="form-control form-control-sm"
                                    value="<?= htmlspecialchars($filtrosLiq['liq_desde'] ?? '') ?>">
                            </div>
                            <div class="col-sm-6 col-md-4">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-calendar-check me-1"></i>Liq. Hasta
                                </label>
                                <input type="date" name="liq_hasta"
                                    class="form-control form-control-sm"
                                    value="<?= htmlspecialchars($filtrosLiq['liq_hasta'] ?? '') ?>">
                            </div>
                            <div class="col-sm-12 col-md-4">
                                <label class="form-label small fw-semibold mb-1 text-muted">
                                    <i class="bi bi-search me-1"></i>Buscar
                                </label>
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-white"><i class="bi bi-hash"></i></span>
                                    <input type="text" name="liq_search"
                                        class="form-control"
                                        placeholder="Orden o destinatario..."
                                        value="<?= htmlspecialchars($filtrosLiq['search'] ?? '') ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Fila 2: Botones de acción -->
                        <div class="row g-2">
                            <div class="col-sm-4 col-md-4">
                                <button type="submit" class="btn btn-primary btn-sm w-100">
                                    <i class="bi bi-search me-1"></i> Aplicar filtros
                                </button>
                            </div>
                            <div class="col-sm-4 col-md-4">
                                <a href="<?= RUTA_URL ?>logistica/dashboard?tab=liq"
                                    class="btn btn-outline-secondary btn-sm w-100">
                                    <i class="bi bi-x-circle me-1"></i> Limpiar
                                </a>
                            </div>
                            <div class="col-sm-4 col-md-4">
                                <a href="<?= RUTA_URL ?>logistica/export_liquidados_excel?liq_desde=<?= urlencode($filtrosLiq['liq_desde'] ?? '') ?>&liq_hasta=<?= urlencode($filtrosLiq['liq_hasta'] ?? '') ?>&liq_search=<?= urlencode($filtrosLiq['search'] ?? '') ?>&id_cliente=<?= (int)($filtrosLiq['id_cliente'] ?? 0) ?>"
                                    class="btn btn-success btn-sm w-100">
                                    <i class="bi bi-file-earmark-excel me-1"></i> Descargar Excel
                                </a>
                            </div>
                        </div>

                    </form>
                </div>
            </div>

            <?php if ($liquidadosTotal > 0): ?>
                <!-- Tarjeta resumen total período -->
                <div class="card border-0 shadow-sm mb-4" style="border-left: 4px solid #0B4EA2 !important;">
                    <div class="card-body d-flex justify-content-between align-items-center py-3">
                        <div>
                            <div class="text-muted small fw-bold text-uppercase"><i class="bi bi-cash-coin me-1 text-success"></i>Total Liquidado en el período</div>
                            <div class="fs-3 fw-bold text-success">GTQ <?= number_format($liquidadosSuma, 2) ?></div>
                        </div>
                        <div class="text-end">
                            <div class="text-muted small"><?= $liquidadosTotal ?> pedido<?= $liquidadosTotal > 1 ? 's' : '' ?></div>
                            <div class="text-muted small">
                                <?= date('d/m/Y', strtotime($filtrosLiq['liq_desde'])) ?>
                                &ndash; <?= date('d/m/Y', strtotime($filtrosLiq['liq_hasta'])) ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Tabla liquidados -->
            <div class="table-responsive">
                <table class="table table-hover align-middle border">
                    <thead class="table-light">
                        <tr>
                            <th>Orden</th>
                            <th>Destinatario</th>
                            <th>Fecha Ingreso</th>
                            <th>Fecha Liquidación</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($liquidados)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-5 text-muted">
                                    <i class="bi bi-cash-coin display-4 opacity-25 d-block mb-2"></i>
                                    No hay pedidos liquidados en este período.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($liquidados as $liq): ?>
                                <tr>
                                    <td><span class="badge bg-light text-dark border">#<?= htmlspecialchars($liq['numero_orden']) ?></span></td>
                                    <td>
                                        <div><?= htmlspecialchars($liq['destinatario']) ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($liq['telefono'] ?? '') ?></small>
                                    </td>
                                    <td><?= date('d/m/Y', strtotime($liq['fecha_ingreso'])) ?></td>
                                    <td>
                                        <span class="badge" style="background:#d1fae5;color:#065f46;">
                                            <i class="bi bi-check-circle-fill me-1"></i>
                                            <?= !empty($liq['fecha_liquidacion']) ? date('d/m/Y', strtotime($liq['fecha_liquidacion'])) : '–' ?>
                                        </span>
                                    </td>
                                    <td class="text-end fw-bold"><?= htmlspecialchars($liq['moneda'] ?? 'GTQ') ?> <?= number_format($liq['precio_total_local'], 2) ?></td>
                                    <td class="text-end">
                                        <a href="<?= RUTA_URL ?>logistica/ver/<?= $liq['id'] ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="bi bi-eye"></i> Ver
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <?php if ($liquidadosTotal > 0): ?>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="4" class="text-end">TOTAL DEL PERÍODO:</td>
                                <td class="text-end text-success">GTQ <?= number_format($liquidadosSuma, 2) ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    <?php endif; ?>
                </table>
            </div>
        </div>

        <?php if ($tieneHLExpress): ?>
            <!-- TAB: PEDIDOS PENDIENTES DE REENVÍO HL EXPRESS -->
            <div class="tab-pane fade <?= $paneHLExpress ?>" id="pills-hlexpress" role="tabpanel">
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom pt-3 pb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <i class="bi bi-exclamation-octagon-fill fs-5 text-danger"></i>
                            <span class="fw-bold text-dark">Pedidos Pendientes de Reenvío — HL Express</span>
                            <span class="badge rounded-pill bg-danger" id="hlHeaderCount"><?= (int)$hlResumen['total'] ?></span>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="button" class="btn btn-sm btn-success fw-semibold" onclick="HLExpressReenvio.descargarExcel()">
                                <i class="bi bi-file-earmark-excel me-1"></i>Descargar Excel para corregir
                            </button>
                            <button type="button" class="btn btn-sm btn-primary fw-semibold" onclick="HLExpressReenvio.abrirModalBulk()">
                                <i class="bi bi-file-earmark-arrow-up me-1"></i>Importar Excel y Reenviar
                            </button>
                            <button type="button" class="btn btn-sm btn-warning fw-semibold d-none" id="btnHlReenviarSel" onclick="HLExpressReenvio.reenviarSeleccionados()">
                                <i class="bi bi-send-check-fill me-1"></i>Reenviar seleccionados (<span id="hlSelCount">0</span>)
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="HLExpressReenvio.cargarLista(true)">
                                <i class="bi bi-arrow-clockwise" id="hlRefreshIcon"></i> Refrescar
                            </button>
                        </div>
                    </div>

                    <div class="card-body">
                        <!-- KPI Cards clicables -->
                        <div class="row g-2 mb-3">
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border hl-kpi-card border-primary shadow" style="cursor:pointer;" data-hl-tipo="todos" onclick="HLExpressReenvio.seleccionarTipo('todos')">
                                    <div class="fs-4 fw-bold text-dark" id="hlKpiTotal"><?= (int)$hlResumen['total'] ?></div>
                                    <div class="small text-muted">Todos sin enviar</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border hl-kpi-card" style="cursor:pointer;" data-hl-tipo="failed" onclick="HLExpressReenvio.seleccionarTipo('failed')">
                                    <div class="fs-4 fw-bold text-danger" id="hlKpiFailed"><?= (int)$hlResumen['failed'] ?></div>
                                    <div class="small text-muted">Con error de integración</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border hl-kpi-card" style="cursor:pointer;" data-hl-tipo="never_sent" onclick="HLExpressReenvio.seleccionarTipo('never_sent')">
                                    <div class="fs-4 fw-bold text-secondary" id="hlKpiNeverSent"><?= (int)$hlResumen['never_sent'] ?></div>
                                    <div class="small text-muted">Sin intento de envío</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border hl-kpi-card" style="cursor:pointer;" data-hl-tipo="paused" onclick="HLExpressReenvio.seleccionarTipo('paused')">
                                    <div class="fs-4 fw-bold text-warning" id="hlKpiPaused"><?= (int)$hlResumen['paused'] ?></div>
                                    <div class="small text-muted">En cola / Pendientes</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border hl-kpi-card" style="cursor:pointer;border-color:#c4b5fd !important;background:#f5f3ff;" data-hl-tipo="scheduled" onclick="HLExpressReenvio.seleccionarTipo('scheduled')">
                                    <div class="fs-4 fw-bold" style="color:#5b21b6;" id="hlKpiScheduled"><?= (int)($hlResumen['scheduled'] ?? 0) ?></div>
                                    <div class="small fw-semibold" style="color:#6d28d9;"><i class="bi bi-clock-fill me-1"></i>Programados (Corte)</div>
                                </div>
                            </div>
                        </div>

                        <!-- Barra de filtros -->
                        <div class="row g-2 align-items-end mb-3">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold mb-1">Buscar orden, destinatario, Code City, cuenta o error</label>
                                <input type="text" class="form-control form-control-sm" id="hlFiltroSearch" placeholder="Ej: 12528360, 100075950, LOGISPRO, SKU..." onkeydown="if(event.key==='Enter'){event.preventDefault();HLExpressReenvio.cargarLista(true);}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">Desde</label>
                                <input type="date" class="form-control form-control-sm" id="hlFiltroDesde">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">Hasta</label>
                                <input type="date" class="form-control form-control-sm" id="hlFiltroHasta">
                            </div>
                            <div class="col-md-3 text-md-end">
                                <button type="button" class="btn btn-sm btn-primary w-100" onclick="HLExpressReenvio.cargarLista(true)">
                                    <i class="bi bi-funnel me-1"></i>Filtrar
                                </button>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:36px;">
                                            <input type="checkbox" class="form-check-input" id="hlChkAll" onchange="HLExpressReenvio.toggleSelectAll(this)">
                                        </th>
                                        <th># Orden / Destinatario / Cuenta</th>
                                        <th>Dirección / Code City</th>
                                        <th>Estado Reenvío</th>
                                        <th>Feedback de Integración</th>
                                        <th class="text-end">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody id="hlTablaBody">
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">
                                            Selecciona esta pestaña o presiona <strong>Refrescar</strong> para ver el detalle de pedidos.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($tieneDovExpress): ?>
            <!-- TAB: PEDIDOS PENDIENTES DE REENVÍO DOVEXPRESS -->
            <div class="tab-pane fade <?= $paneDovExpress ?>" id="pills-dovexpress" role="tabpanel">
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom pt-3 pb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <i class="bi bi-exclamation-octagon-fill fs-5 text-danger"></i>
                            <span class="fw-bold text-dark">Pedidos Pendientes de Reenvío — DovExpress</span>
                            <span class="badge rounded-pill bg-danger" id="dovHeaderCount"><?= (int)$dovResumen['total'] ?></span>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="button" class="btn btn-sm btn-success fw-semibold" onclick="DovExpressReenvio.descargarExcel()">
                                <i class="bi bi-file-earmark-excel me-1"></i>Descargar Excel para corregir
                            </button>
                            <button type="button" class="btn btn-sm btn-primary fw-semibold" onclick="DovExpressReenvio.abrirModalBulk()">
                                <i class="bi bi-file-earmark-arrow-up me-1"></i>Importar Excel y Reenviar
                            </button>
                            <button type="button" class="btn btn-sm btn-warning fw-semibold d-none" id="btnDovReenviarSel" onclick="DovExpressReenvio.reenviarSeleccionados()">
                                <i class="bi bi-send-check-fill me-1"></i>Reenviar seleccionados (<span id="dovSelCount">0</span>)
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="DovExpressReenvio.cargarLista(true)">
                                <i class="bi bi-arrow-clockwise" id="dovRefreshIcon"></i> Refrescar
                            </button>
                        </div>
                    </div>

                    <div class="card-body">
                        <!-- KPI Cards clicables -->
                        <div class="row g-2 mb-3">
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border dov-kpi-card border-primary shadow" style="cursor:pointer;" data-dov-tipo="todos" onclick="DovExpressReenvio.seleccionarTipo('todos')">
                                    <div class="fs-4 fw-bold text-dark" id="dovKpiTotal"><?= (int)$dovResumen['total'] ?></div>
                                    <div class="small text-muted">Todos sin enviar</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border dov-kpi-card" style="cursor:pointer;" data-dov-tipo="failed" onclick="DovExpressReenvio.seleccionarTipo('failed')">
                                    <div class="fs-4 fw-bold text-danger" id="dovKpiFailed"><?= (int)$dovResumen['failed'] ?></div>
                                    <div class="small text-muted">Con error de integración</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border dov-kpi-card" style="cursor:pointer;" data-dov-tipo="never_sent" onclick="DovExpressReenvio.seleccionarTipo('never_sent')">
                                    <div class="fs-4 fw-bold text-secondary" id="dovKpiNeverSent"><?= (int)$dovResumen['never_sent'] ?></div>
                                    <div class="small text-muted">Sin intento de envío</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border dov-kpi-card" style="cursor:pointer;" data-dov-tipo="paused" onclick="DovExpressReenvio.seleccionarTipo('paused')">
                                    <div class="fs-4 fw-bold text-warning" id="dovKpiPaused"><?= (int)$dovResumen['paused'] ?></div>
                                    <div class="small text-muted">En cola / Pendientes</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="card p-2 text-center border dov-kpi-card" style="cursor:pointer;border-color:#c4b5fd !important;background:#f5f3ff;" data-dov-tipo="scheduled" onclick="DovExpressReenvio.seleccionarTipo('scheduled')">
                                    <div class="fs-4 fw-bold" style="color:#5b21b6;" id="dovKpiScheduled"><?= (int)($dovResumen['scheduled'] ?? 0) ?></div>
                                    <div class="small fw-semibold" style="color:#6d28d9;"><i class="bi bi-clock-fill me-1"></i>Programados (Corte)</div>
                                </div>
                            </div>
                        </div>

                        <!-- Barra de filtros -->
                        <div class="row g-2 align-items-end mb-3">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold mb-1">Buscar orden, destinatario, CP o error</label>
                                <input type="text" class="form-control form-control-sm" id="dovFiltroSearch" placeholder="Ej: 1004, Escazú, postalCode..." onkeydown="if(event.key==='Enter'){event.preventDefault();DovExpressReenvio.cargarLista(true);}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">Desde</label>
                                <input type="date" class="form-control form-control-sm" id="dovFiltroDesde">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">Hasta</label>
                                <input type="date" class="form-control form-control-sm" id="dovFiltroHasta">
                            </div>
                            <div class="col-md-3 text-md-end">
                                <button type="button" class="btn btn-sm btn-primary w-100" onclick="DovExpressReenvio.cargarLista(true)">
                                    <i class="bi bi-funnel me-1"></i>Filtrar
                                </button>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:36px;">
                                            <input type="checkbox" class="form-check-input" id="dovChkAll" onchange="DovExpressReenvio.toggleSelectAll(this)">
                                        </th>
                                        <th># Orden / Destinatario</th>
                                        <th>Dirección / Código Postal</th>
                                        <th>Estado Reenvío</th>
                                        <th>Feedback de Integración</th>
                                        <th class="text-end">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody id="dovTablaBody">
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">
                                            Selecciona esta pestaña o presiona <strong>Refrescar</strong> para ver el detalle de pedidos.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB: CONTROL DE ESTADOS DOVEXPRESS COSTA RICA -->
            <div class="tab-pane fade <?= $paneDovEstados ?>" id="pills-dov-estados" role="tabpanel">
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom pt-3 pb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <i class="bi bi-cloud-check-fill fs-5 text-success"></i>
                            <span class="fw-bold text-dark">Control de Estados DovExpress Costa Rica</span>
                            <span class="badge rounded-pill text-white" id="dovEstHeaderCount" style="background:#059669;">0</span>
                            <small class="text-muted ms-2" id="dovEstLastRefreshLabel"></small>
                        </div>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <button type="button" class="btn btn-sm btn-success fw-semibold d-none" id="btnDovEstAplicarMasivo" onclick="DovExpressEstados.aplicarSeleccionados()">
                                <i class="bi bi-check2-all me-1"></i>Aplicar Cambios Seleccionados (<span id="dovEstSelectedCount">0</span>)
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-success fw-semibold d-flex align-items-center gap-1" id="btnDovEstRefreshLive" onclick="DovExpressEstados.refrescarDesdeApi()">
                                <i class="bi bi-arrow-clockwise" id="dovEstRefreshIcon"></i>
                                <span>Refrescar desde DovExpress</span>
                            </button>
                        </div>
                    </div>

                    <div class="card-body pb-3">
                        <!-- Barra de progreso para consulta en vivo por lotes -->
                        <div id="dovEstProgressWrap" class="alert alert-light border py-2 px-3 mb-3 d-none">
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                <small class="fw-semibold text-success" id="dovEstProgressText">Consultando DovExpress...</small>
                                <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2" id="btnDovEstCancelarSync" onclick="DovExpressEstados.cancelarSync()">
                                    Cancelar
                                </button>
                            </div>
                            <div class="progress" style="height: 8px;">
                                <div class="progress-bar progress-bar-striped progress-bar-animated bg-success" id="dovEstProgressBar" role="progressbar" style="width: 0%;"></div>
                            </div>
                        </div>

                        <!-- KPI Cards clicables -->
                        <div class="row g-2 mb-3" id="dovEstKpiRow">
                            <div class="col-6 col-md">
                                <div class="dovest-kpi-card p-2 text-center active" data-etapa="todos" onclick="DovExpressEstados.seleccionarEtapa('todos')">
                                    <div class="fs-4 fw-bold text-dark" id="dovEstKpiTodos">0</div>
                                    <div class="small text-muted">Todos</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="dovest-kpi-card p-2 text-center" data-etapa="pendientes" onclick="DovExpressEstados.seleccionarEtapa('pendientes')">
                                    <div class="fs-4 fw-bold text-success" id="dovEstKpiPendientes">0</div>
                                    <div class="small text-muted">Con cambio pendiente</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="dovest-kpi-card p-2 text-center" data-etapa="en_ruta" onclick="DovExpressEstados.seleccionarEtapa('en_ruta')">
                                    <div class="fs-4 fw-bold text-info" id="dovEstKpiEnRuta">0</div>
                                    <div class="small text-muted">En Ruta / Tránsito</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="dovest-kpi-card p-2 text-center" data-etapa="entregados" onclick="DovExpressEstados.seleccionarEtapa('entregados')">
                                    <div class="fs-4 fw-bold text-primary" id="dovEstKpiEntregados">0</div>
                                    <div class="small text-muted">Entregados (5015)</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="dovest-kpi-card p-2 text-center" data-etapa="incidencias" onclick="DovExpressEstados.seleccionarEtapa('incidencias')">
                                    <div class="fs-4 fw-bold text-danger" id="dovEstKpiIncidencias">0</div>
                                    <div class="small text-muted">Incidencias / Dev.</div>
                                </div>
                            </div>
                        </div>

                        <!-- Filtros -->
                        <div class="row g-2 align-items-end mb-3">
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">Nº Orden / Destinatario</label>
                                <input type="text" class="form-control form-control-sm" id="dovEstFiltroOrden" placeholder="Buscar orden o destinatario..." onkeydown="if(event.key==='Enter'){event.preventDefault();DovExpressEstados.cargarLista(true);}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">Guía DovExpress (DOV_...)</label>
                                <input type="text" class="form-control form-control-sm" id="dovEstFiltroTracking" placeholder="Buscar guía DOV_..." onkeydown="if(event.key==='Enter'){event.preventDefault();DovExpressEstados.cargarLista(true);}">
                            </div>
                            <div class="col-md-3 d-flex align-items-center">
                                <div class="form-check form-switch mt-3">
                                    <input class="form-check-input" type="checkbox" id="dovEstIncluirFinales" onchange="DovExpressEstados.cargarLista(true)">
                                    <label class="form-check-label small" for="dovEstIncluirFinales">Incluir finalizados (Entregado/Devuelto/Cancelado)</label>
                                </div>
                            </div>
                            <div class="col-md-3 text-md-end">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="DovExpressEstados.cargarLista(true)">
                                    <i class="bi bi-funnel me-1"></i>Filtrar
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-success ms-1" onclick="DovExpressEstados.seleccionarTodosPendientes()" title="Marcar todos los pedidos que tienen un estado nuevo en DovExpress">
                                    <i class="bi bi-check-square me-1"></i>Marcar pendientes
                                </button>
                            </div>
                        </div>

                        <div id="dovEstAlerts"></div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:36px;"><input type="checkbox" class="form-check-input" id="dovEstChkAll" onchange="DovExpressEstados.toggleSelectAll(this)"></th>
                                        <th>Orden / Destinatario</th>
                                        <th>Guía DovExpress</th>
                                        <th>Estado Interno Actual</th>
                                        <th>Último Evento DovExpress / POD</th>
                                        <th style="min-width:190px;">Estado a Aplicar</th>
                                        <th class="text-end">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody id="dovEstTableBody">
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-4">
                                            Selecciona esta pestaña o presiona <strong>Refrescar desde DovExpress</strong> para consultar los envíos.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

    </div>
</div>

<!-- Modal Cambiar Estado -->
<div class="modal fade" id="cambiarEstadoModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="" method="POST">
                <div class="modal-header">
                    <h5 class="modal-title">Cambiar Estado</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info py-2 small">
                        <i class="bi bi-info-circle me-1"></i> Cambiando estado de orden seleccionada.
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Nuevo Estado</label>
                        <select name="estado" class="form-select" required>
                            <option value="">Seleccione un estado...</option>
                            <?php foreach ($estadosDisponibles as $est): ?>
                                <option value="<?= htmlspecialchars($est['nombre_estado']) ?>">
                                    <?= htmlspecialchars($est['nombre_estado']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text text-muted">Seleccione el nuevo estado.</div>
                    </div>

                    <!-- Campo de Fecha (Solo para Reprogramado) -->
                    <div id="reprogramarFechaSection" class="mb-3" style="display: none;">
                        <label class="form-label fw-bold"><i class="bi bi-calendar-event me-1"></i>Nueva Fecha de Entrega</label>
                        <input type="date" name="fecha_entrega" class="form-control">
                        <div class="form-text">Indique la nueva fecha estimada para la entrega.</div>
                    </div>

                    <!-- Fecha de Liquidación (Solo para Entregado – liquidado) -->
                    <div id="liquidacionFechaSection" class="mb-3" style="display: none;">
                        <label class="form-label fw-bold text-success"><i class="bi bi-cash-coin me-1"></i>Fecha de Liquidación</label>
                        <input type="date" name="fecha_liquidacion" class="form-control" value="<?= date('Y-m-d') ?>">
                        <div class="form-text">Fecha en que el pedido fue liquidado/cobrado.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Observaciones</label>
                        <textarea name="observaciones" class="form-control" rows="3" placeholder="Razón del cambio..." required></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Guardar Cambios</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if (!empty($proveedoresMensajeriaBI)): ?>
    <!-- BI: Efectividad de Proveedores de Mensajería -->
    <div class="container mb-5">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-bottom d-flex align-items-center gap-2 py-3">
                <i class="bi bi-truck text-primary fs-5"></i>
                <div>
                    <h6 class="mb-0 fw-bold">Proveedor de Mensajería – Efectividad de Entrega</h6>
                    <small class="text-muted">Rendimiento por proveedor en el mes actual</small>
                </div>
            </div>
            <div class="card-body">
                <?php
                // Mejor proveedor
                $mejorBI = $proveedoresMensajeriaBI[0] ?? null;
                if ($mejorBI): ?>
                    <div class="alert border-0 mb-4" style="background:linear-gradient(135deg,#f0fdf4,#dcfce7);border-left:4px solid #16a34a !important;border-radius:10px;">
                        <div class="d-flex align-items-center gap-3">
                            <span style="font-size:2rem;">🏆</span>
                            <div>
                                <strong class="text-success"><?= htmlspecialchars($mejorBI['proveedor_nombre']) ?></strong>
                                <div class="small text-muted"><?= number_format($mejorBI['efectividad'], 1) ?>% de efectividad &middot; <?= $mejorBI['entregados'] ?> de <?= $mejorBI['total_pedidos'] ?> pedidos entregados</div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="row g-3">
                    <?php foreach ($proveedoresMensajeriaBI as $i => $prov):
                        $ef  = (float)$prov['efectividad'];
                        $ef_color = $ef >= 80 ? '#16a34a' : ($ef >= 50 ? '#d97706' : '#dc2626');
                        $bar_color = $ef >= 80 ? '#22c55e' : ($ef >= 50 ? '#f59e0b' : '#ef4444');
                        $stars = $ef >= 80 ? 3 : ($ef >= 50 ? 2 : 1);
                    ?>
                        <div class="col-md-6 col-lg-4">
                            <div class="card h-100 border shadow-sm" style="border-radius:12px; transition:transform .2s;" onmouseenter="this.style.transform='translateY(-3px)'" onmouseleave="this.style.transform=''">
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <div>
                                            <div class="fw-bold text-dark" style="font-size:.95rem;"><?= htmlspecialchars($prov['proveedor_nombre']) ?></div>
                                            <div class="text-warning" style="font-size:.85rem;"><?= str_repeat('★', $stars) . str_repeat('☆', 3 - $stars) ?></div>
                                        </div>
                                        <span class="fw-bold fs-5" style="color:<?= $ef_color ?>"><?= number_format($ef, 1) ?>%</span>
                                    </div>
                                    <!-- Barra de progreso -->
                                    <div class="bg-light rounded mb-3" style="height:6px;">
                                        <div style="height:6px;border-radius:3px;width:<?= min(100, $ef) ?>%;background:<?= $bar_color ?>;transition:width .6s;"></div>
                                    </div>
                                    <!-- Métricas -->
                                    <div class="row text-center g-0">
                                        <div class="col">
                                            <div class="text-muted" style="font-size:.7rem;text-transform:uppercase;">Total</div>
                                            <div class="fw-bold"><?= (int)$prov['total_pedidos'] ?></div>
                                        </div>
                                        <div class="col">
                                            <div class="text-muted" style="font-size:.7rem;text-transform:uppercase;">Entregados</div>
                                            <div class="fw-bold text-success"><?= (int)$prov['entregados'] ?></div>
                                        </div>
                                        <div class="col">
                                            <div class="text-muted" style="font-size:.7rem;text-transform:uppercase;">Devueltos</div>
                                            <div class="fw-bold text-danger"><?= (int)$prov['devueltos'] ?></div>
                                        </div>
                                    </div>
                                    <?php if ((int)$prov['en_proceso'] > 0): ?>
                                        <div class="text-center mt-2">
                                            <span class="badge bg-light text-secondary border">
                                                <i class="bi bi-hourglass-split me-1"></i><?= (int)$prov['en_proceso'] ?> en proceso
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                    <!-- Etiqueta rendimiento -->
                                    <div class="mt-3 text-center">
                                        <?php if ($i === 0): ?>
                                            <span class="badge" style="background:#dcfce7;color:#16a34a;font-size:.75rem;">✓ Mejor rendimiento</span>
                                        <?php elseif ($ef < 50): ?>
                                            <span class="badge" style="background:#fff7ed;color:#d97706;font-size:.75rem;">⚠ Pendiente de mejora</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include "vista/includes/footer.php"; ?>

<script>
    // Búsqueda simple en grid activos (cliente side)
    const searchInput = document.getElementById('searchActivos');
    if (searchInput) {
        searchInput.addEventListener('keyup', function() {
            const searchText = this.value.toLowerCase();
            const cards = document.querySelectorAll('#gridActivos .card-item');

            cards.forEach(card => {
                const text = card.textContent.toLowerCase();
                card.style.display = text.includes(searchText) ? '' : 'none';
            });
        });
    }
</script>

<script>
    function openStatusModal(id, orden) {
        const form = document.querySelector('#cambiarEstadoModal form');
        form.action = '<?= RUTA_URL ?>logistica/cambiarEstado/' + id;

        // Reset form
        form.reset();

        const modalEl = document.getElementById('cambiarEstadoModal');
        const modal = new bootstrap.Modal(modalEl);

        const estadoSelect = form.querySelector('select[name="estado"]');
        const fechaSection = document.getElementById('reprogramarFechaSection');
        const fechaInput = fechaSection.querySelector('input[name="fecha_entrega"]');
        const liquidacionSection = document.getElementById('liquidacionFechaSection');
        const liquidacionInput = liquidacionSection.querySelector('input[name="fecha_liquidacion"]');

        function normalizeEstado(val) {
            return val.toUpperCase()
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/[^A-Z0-9 ]/g, ' ').trim();
        }

        // Reset display on open
        fechaSection.style.display = 'none';
        fechaInput.required = false;
        liquidacionSection.style.display = 'none';
        liquidacionInput.required = false;

        // Lógica para mostrar/ocultar campos condicionales
        estadoSelect.onchange = function() {
            const norm = normalizeEstado(this.value);
            // Reprogramado → fecha de entrega
            if (norm === 'REPROGRAMADO') {
                fechaSection.style.display = 'block';
                fechaInput.required = true;
            } else {
                fechaSection.style.display = 'none';
                fechaInput.required = false;
            }
            // Entregado liquidado → fecha de liquidación
            if (norm.includes('LIQUIDADO')) {
                liquidacionSection.style.display = 'block';
                liquidacionInput.required = true;
            } else {
                liquidacionSection.style.display = 'none';
                liquidacionInput.required = false;
            }
        };

        modal.show();

        // Manejar el submit del formulario con AJAX
        form.onsubmit = function(e) {
            e.preventDefault();

            const submitBtn = form.querySelector('button[type="submit"]');
            const originalBtnText = submitBtn.innerHTML;

            const formData = new FormData(form);
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Guardando...';

            fetch(form.action, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                })
                .then(async response => {
                    const text = await response.text();
                    try {
                        return JSON.parse(text);
                    } catch (err) {
                        console.error('Error parseando JSON. Respuesta del servidor:', text);
                        throw new Error('La respuesta del servidor no es un JSON válido.');
                    }
                })
                .then(data => {
                    if (data.success) {
                        modal.hide();

                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'success',
                                title: '¡Actualizado!',
                                text: data.message || 'El estado ha sido actualizado.',
                                confirmButtonColor: '#0B4EA2'
                            }).then(() => {
                                window.location.reload();
                            });
                        } else {
                            alert(data.message || 'Actualizado correctamente');
                            window.location.reload();
                        }
                    } else {
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'No se pudo actualizar el estado.',
                                confirmButtonColor: '#0B4EA2'
                            });
                        } else {
                            alert(data.message || 'Error al actualizar');
                        }
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = originalBtnText;
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error de Red',
                            text: 'Hubo un error en la comunicación con el servidor.',
                            confirmButtonColor: '#0B4EA2'
                        });
                    } else {
                        alert('Error en la comunicación con el servidor');
                    }
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnText;
                });
        };
    }
</script>

<?php if (isCliente() || isSuperAdmin()): ?>
    <!-- ===== MODAL: ACTUALIZACIÓN MASIVA ===== -->
    <div class="modal fade" id="modalBulkUpdate" tabindex="-1" aria-labelledby="modalBulkLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">

                <div class="modal-header">
                    <h5 class="modal-title" id="modalBulkLabel">
                        <i class="bi bi-file-earmark-arrow-up text-warning me-2"></i>Actualización Masiva de Pedidos
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">

                    <!-- Indicador de pasos -->
                    <div class="d-flex align-items-center mb-4" id="bulkStepsIndicator">
                        <span class="badge rounded-pill bg-warning text-dark me-2" id="bulkStep1Badge">1</span>
                        <span class="fw-semibold me-3" id="bulkStep1Label">Subir archivo</span>
                        <div class="flex-grow-1 border-top mx-2"></div>
                        <span class="badge rounded-pill bg-secondary me-2" id="bulkStep2Badge">2</span>
                        <span class="text-muted me-3" id="bulkStep2Label">Vista previa</span>
                        <div class="flex-grow-1 border-top mx-2"></div>
                        <span class="badge rounded-pill bg-secondary me-2" id="bulkStep3Badge">3</span>
                        <span class="text-muted" id="bulkStep3Label">Confirmado</span>
                    </div>

                    <!-- PASO 1: Subir archivo -->
                    <div id="bulkPaso1">
                        <div class="alert alert-info">
                            <strong>Columnas reconocidas:</strong>
                            <code>id_pedido</code> o <code>numero_orden</code> (al menos uno),
                            <code>comentario</code> y/o <code>estado</code> (al menos uno de los dos),
                            <code>motivo</code> (opcional),
                            <code>fecha_entrega</code> (opcional, requerida si estado = <em>Reprogramado</em>),
                            <code>fecha_liquidacion</code> (opcional, requerida si estado = <em>Entregado &ndash; liquidado</em>),
                            <code>numero_traking</code> (opcional, n&uacute;mero de gu&iacute;a o tracking del operador).
                            Formato de fechas: <code>YYYY-MM-DD</code>.
                        </div>

                        <!-- Plantillas de descarga -->
                        <div class="mb-3">
                            <p class="fw-bold mb-1"><i class="bi bi-download me-1"></i>Descargar plantilla de ejemplo:</p>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="descargarPlantilla('comentario')">
                                    <i class="bi bi-file-earmark-text"></i> Solo comentario
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="descargarPlantilla('estado')">
                                    <i class="bi bi-file-earmark-text"></i> Solo estado
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-sm" onclick="descargarPlantilla('completa')">
                                    <i class="bi bi-file-earmark-text"></i> Completa (todos los campos)
                                </button>
                            </div>
                            <small class="text-muted">Las plantillas se descargan como <code>.csv</code> listas para editar en Excel.</small>
                        </div>

                        <!-- Plantilla pre-rellena con pedidos filtrados -->
                        <div class="mb-3 p-3 border rounded bg-light">
                            <p class="fw-bold mb-1 text-success">
                                <i class="bi bi-table me-1"></i>Descargar mis pedidos filtrados como plantilla:
                            </p>
                            <p class="small text-muted mb-2">
                                Descarga un CSV con los pedidos que tienes filtrados actualmente (<code>numero_orden</code>, <code>estado_actual</code>, <code>numero_traking</code>)
                                y columnas vac&iacute;as para que solo edites los estados/comentarios/tracking que necesites cambiar.
                            </p>
                            <button type="button" class="btn btn-success btn-sm" onclick="descargarPlantillaFiltrada()">
                                <i class="bi bi-cloud-download me-1"></i> Descargar pedidos actuales
                            </button>
                        </div>

                        <!-- Estados válidos del sistema -->
                        <div class="mb-3">
                            <p class="fw-bold mb-1 small"><i class="bi bi-info-circle me-1"></i>Nombres de estado aceptados (columna <code>estado</code>):</p>
                            <div class="d-flex flex-wrap gap-1">
                                <?php foreach ($estadosDisponibles as $est): ?>
                                    <span class="badge bg-light text-dark border"><?= htmlspecialchars($est['nombre_estado']) ?></span>
                                <?php endforeach; ?>
                            </div>
                            <small class="text-muted">Escríbelos exactamente así (sin importar mayúsculas).</small>
                        </div>


                        <div class="mb-3">
                            <label for="bulkFileInput" class="form-label fw-bold">Seleccionar archivo (.csv o .xlsx)</label>
                            <input type="file" class="form-control" id="bulkFileInput" accept=".csv,.xlsx,.xls">
                            <div class="form-text">Máximo 10,000 filas. El estado puede escribirse como nombre (ej. <em>EN RUTA</em>) o como id.</div>
                        </div>
                        <div id="bulkUploadError" class="alert alert-danger d-none"></div>
                    </div>


                    <!-- PASO 2: Vista previa -->
                    <div id="bulkPaso2" class="d-none">
                        <!-- Resumen -->
                        <div class="row g-3 mb-4" id="bulkSummaryCards">
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#f0f0f0">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold text-dark" id="bulkTotalCount">0</div><small class="text-secondary">Total</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#d6f0e0">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold" style="color:#1a6e3c" id="bulkValidCount">0</div><small style="color:#1a6e3c">Válidas</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#fadadd">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold" style="color:#8b1a2a" id="bulkErrorCount">0</div><small style="color:#8b1a2a">Errores</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#fff4cc">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold" style="color:#7a5c00" id="bulkWarnCount">0</div><small style="color:#7a5c00">Advertencias</small>
                                    </div>
                                </div>
                            </div>

                        </div>

                        <!-- Errores / advertencias -->
                        <div id="bulkErrorList" class="mb-3"></div>
                        <div id="bulkWarnList" class="mb-3"></div>

                        <!-- Tabla preview -->
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-hover" id="bulkPreviewTable">
                                <thead class="table-dark">
                                    <tr>
                                        <th>#Línea</th>
                                        <th>ID Pedido</th>
                                        <th># Orden</th>
                                        <th>Nuevo Comentario</th>
                                        <th>Motivo</th>
                                        <th>Nuevo Estado ID</th>
                                        <th>Nº Tracking</th>
                                    </tr>
                                </thead>
                                <tbody id="bulkPreviewBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <!-- PASO 3: Resultado -->
                    <div id="bulkPaso3" class="d-none">
                        <div id="bulkResultContent"></div>
                    </div>

                </div><!-- /modal-body -->

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal" id="bulkBtnCerrar">Cerrar</button>
                    <button type="button" class="btn btn-warning" id="bulkBtnPreview" onclick="enviarPreview()">
                        <i class="bi bi-eye"></i> Vista previa
                    </button>
                    <button type="button" class="btn btn-success d-none" id="bulkBtnConfirmar" onclick="confirmarBulk()" disabled>
                        <i class="bi bi-check-circle"></i> Confirmar y aplicar
                    </button>
                </div>

            </div>
        </div>
    </div>

    <script>
        (function() {
            let _bulkJobId = null;

            // Plantillas descargables — estados tomados de la BD en tiempo real
            <?php
            $__estados = array_column($estadosDisponibles, 'nombre_estado');
            $__e0 = addslashes($__estados[0] ?? 'EN RUTA');
            $__e1 = addslashes($__estados[1] ?? 'ENTREGADO');
            $__e2 = addslashes($__estados[2] ?? $__estados[0] ?? 'CANCELADO');
            ?>
            const _plantillas = {
                comentario: {
                    nombre: 'plantilla_comentario.csv',
                    contenido: [
                        'id_pedido,numero_orden,comentario,motivo,numero_traking',
                        '101,,Paquete entregado al vecino,Ausencia del destinatario,',
                        ',280001234,En camino reprogramado,Dirección incorrecta,',
                        '102,,Devuelto al remitente,No se encontró la dirección,TRK-987654',
                    ].join('\r\n')
                },
                estado: {
                    nombre: 'plantilla_estado.csv',
                    contenido: [
                        'id_pedido,numero_orden,estado,motivo,fecha_entrega,fecha_liquidacion,numero_traking',
                        '101,,<?= $__e0 ?>,Salió a ruta hoy,,,TRK-001',
                        ',280001234,Reprogramado,Reagendado por cliente,2026-03-20,,',
                        '102,,Entregado – liquidado,Cobro confirmado,,2026-03-03,',
                        '103,,<?= $__e2 ?>,Solicitud del cliente,,,',
                    ].join('\r\n')
                },
                completa: {
                    nombre: 'plantilla_completa.csv',
                    contenido: [
                        'id_pedido,numero_orden,comentario,estado,motivo,fecha_entrega,fecha_liquidacion,numero_traking',
                        '101,,Entregado con retraso,<?= $__e1 ?>,Tráfico en zona norte,,,TRK-12345',
                        ',280001234,Cliente ausente al primer intento,Reprogramado,Se reprogramó para mañana,2026-03-20,,',
                        '102,,,Entregado – liquidado,Cobro confirmado en efectivo,,2026-03-03,TRK-67890',
                        '103,,,<?= $__e2 ?>,Solicitud del cliente por teléfono,,,',
                        '104,,Dirección actualizada,,,,,',
                    ].join('\r\n')
                }
            };

            window.descargarPlantilla = function(tipo) {
                const p = _plantillas[tipo];
                if (!p) return;
                const blob = new Blob(['\uFEFF' + p.contenido], {
                    type: 'text/csv;charset=utf-8;'
                });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = p.nombre;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            };

            /**
             * Construye la URL del endpoint plantilla_csv tomando los filtros
             * del formulario del tab activo (En Proceso o Historial Completo).
             */
            window.descargarPlantillaFiltrada = function() {
                // Detectar tab activo
                const pillAll = document.getElementById('pills-all-tab');
                const isHistorial = pillAll && pillAll.classList.contains('active');
                const tab = isHistorial ? 'all' : 'pedidos';

                // Leer filtros del formulario visible
                const formId = isHistorial ? null : 'formFiltrosPedidos';
                let params = {
                    tab
                };

                if (formId) {
                    // Tab "En Proceso" — tiene id en el form
                    const form = document.getElementById(formId);
                    if (form) {
                        new FormData(form).forEach((v, k) => {
                            if (k !== 'tab') params[k] = v;
                        });
                    }
                } else {
                    // Tab "Historial" — leer campos del segundo formulario (no tiene id)
                    const forms = document.querySelectorAll('#pills-all form');
                    if (forms.length) {
                        new FormData(forms[0]).forEach((v, k) => {
                            if (k !== 'tab') params[k] = v;
                        });
                    }
                }

                // Construir query string
                const qs = Object.entries(params)
                    .filter(([, v]) => v !== '' && v !== '0')
                    .map(([k, v]) => encodeURIComponent(k) + '=' + encodeURIComponent(v))
                    .join('&');

                window.location.href = '<?= RUTA_URL ?>logistica/plantilla_csv?' + qs;
            };

            // Exponer funciones al scope global
            window.abrirModalBulk = function() {

                _bulkJobId = null;
                // Reset pasos
                document.getElementById('bulkPaso1').classList.remove('d-none');
                document.getElementById('bulkPaso2').classList.add('d-none');
                document.getElementById('bulkPaso3').classList.add('d-none');
                document.getElementById('bulkBtnPreview').classList.remove('d-none');
                document.getElementById('bulkBtnConfirmar').classList.add('d-none');
                document.getElementById('bulkFileInput').value = '';
                document.getElementById('bulkUploadError').classList.add('d-none');
                actualizarPasoIndicador(1);
                const modal = new bootstrap.Modal(document.getElementById('modalBulkUpdate'));
                modal.show();
            };

            window.enviarPreview = function() {
                const fileInput = document.getElementById('bulkFileInput');
                const errDiv = document.getElementById('bulkUploadError');
                errDiv.classList.add('d-none');

                if (!fileInput.files.length) {
                    errDiv.textContent = 'Selecciona un archivo primero.';
                    errDiv.classList.remove('d-none');
                    return;
                }

                const btn = document.getElementById('bulkBtnPreview');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Procesando...';

                const fd = new FormData();
                fd.append('archivo', fileInput.files[0]);

                fetch('<?= RUTA_URL ?>logistica/bulk/preview', {
                        method: 'POST',
                        body: fd
                    })
                    .then(r => r.json())
                    .then(data => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-eye"></i> Vista previa';

                        if (!data.ok) {
                            errDiv.textContent = data.error || 'Error al procesar el archivo.';
                            errDiv.classList.remove('d-none');
                            return;
                        }

                        _bulkJobId = data.job_id;
                        renderPreview(data);
                    })
                    .catch(() => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-eye"></i> Vista previa';
                        errDiv.textContent = 'Error de red. Intenta de nuevo.';
                        errDiv.classList.remove('d-none');
                    });
            };

            function renderPreview(data) {
                const s = data.summary || {};
                document.getElementById('bulkTotalCount').textContent = s.total || 0;
                document.getElementById('bulkValidCount').textContent = s.validas || 0;
                document.getElementById('bulkErrorCount').textContent = s.errores || 0;
                document.getElementById('bulkWarnCount').textContent = s.advertencias || 0;

                // Lista de errores
                const errList = document.getElementById('bulkErrorList');
                const warnList = document.getElementById('bulkWarnList');
                errList.innerHTML = '';
                warnList.innerHTML = '';

                if (data.errores && data.errores.length) {
                    errList.innerHTML = '<div class="alert alert-danger"><strong>Errores (' + data.errores.length + '):</strong><ul class="mb-0 mt-1">' +
                        data.errores.map(e => '<li>' + escHtml(e) + '</li>').join('') + '</ul></div>';
                }
                if (data.advertencias && data.advertencias.length) {
                    warnList.innerHTML = '<div class="alert alert-warning"><strong>Advertencias (' + data.advertencias.length + '):</strong><ul class="mb-0 mt-1">' +
                        data.advertencias.map(w => '<li>' + escHtml(w) + '</li>').join('') + '</ul></div>';
                }

                // Tabla de muestra
                const tbody = document.getElementById('bulkPreviewBody');
                tbody.innerHTML = '';
                (data.preview_rows || []).forEach(row => {
                    const tr = document.createElement('tr');
                    tr.innerHTML = '<td>' + escHtml(row._line) + '</td>' +
                        '<td>' + escHtml(row.id_pedido) + '</td>' +
                        '<td>' + escHtml(row.numero_orden) + '</td>' +
                        '<td>' + escHtml(row.nuevo_comentario || '—') + '</td>' +
                        '<td>' + escHtml(row.motivo || '—') + '</td>' +
                        '<td>' + escHtml(row.nuevo_id_estado !== null ? row.nuevo_id_estado : '—') + '</td>' +
                        '<td>' + escHtml(row.nuevo_traking || '—') + '</td>';
                    tbody.appendChild(tr);
                });

                // Mostrar paso 2
                document.getElementById('bulkPaso1').classList.add('d-none');
                document.getElementById('bulkPaso2').classList.remove('d-none');
                document.getElementById('bulkBtnPreview').classList.add('d-none');

                const btnConfirmar = document.getElementById('bulkBtnConfirmar');
                btnConfirmar.classList.remove('d-none');
                // Solo habilitar si no hay errores
                btnConfirmar.disabled = (s.errores > 0);
                if (s.errores > 0) {
                    btnConfirmar.title = 'Corrija los errores antes de confirmar.';
                }

                actualizarPasoIndicador(2);
            }

            window.confirmarBulk = function() {
                if (!_bulkJobId) return;
                const btn = document.getElementById('bulkBtnConfirmar');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Aplicando...';

                fetch('<?= RUTA_URL ?>logistica/bulk/commit', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            job_id: _bulkJobId
                        })
                    })
                    .then(r => r.json())
                    .then(data => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-check-circle"></i> Confirmar y aplicar';

                        document.getElementById('bulkPaso2').classList.add('d-none');
                        document.getElementById('bulkBtnConfirmar').classList.add('d-none');
                        document.getElementById('bulkPaso3').classList.remove('d-none');
                        actualizarPasoIndicador(3);

                        if (data.ok && data.summary) {
                            const s = data.summary;
                            document.getElementById('bulkResultContent').innerHTML =
                                '<div class="alert alert-success"><h5><i class="bi bi-check-circle-fill"></i> Operación completada</h5>' +
                                '<ul class="mb-0">' +
                                '<li><strong>Total procesadas:</strong> ' + s.total + '</li>' +
                                '<li><strong>Actualizadas:</strong> <span class="text-success">' + s.actualizados + '</span></li>' +
                                '<li><strong>Sin cambios (omitidas):</strong> ' + s.sin_cambios + '</li>' +
                                (s.fallidos > 0 ? '<li><strong>Fallidas:</strong> <span class="text-danger">' + s.fallidos + '</span></li>' : '') +
                                '</ul></div>' +
                                (s.failed_rows && s.failed_rows.length ? '<div class="alert alert-warning"><strong>Detalle de fallos:</strong><ul class="mb-0">' + s.failed_rows.map(r => '<li>' + escHtml(r) + '</li>').join('') + '</ul></div>' : '');
                        } else {
                            document.getElementById('bulkResultContent').innerHTML =
                                '<div class="alert alert-danger"><strong>Error:</strong> ' + escHtml(data.error || 'Error desconocido') + '</div>';
                        }
                    })
                    .catch(() => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-check-circle"></i> Confirmar y aplicar';
                        document.getElementById('bulkResultContent').innerHTML =
                            '<div class="alert alert-danger">Error de red al aplicar los cambios.</div>';
                        document.getElementById('bulkPaso2').classList.add('d-none');
                        document.getElementById('bulkPaso3').classList.remove('d-none');
                    });
            };

            function actualizarPasoIndicador(paso) {
                [1, 2, 3].forEach(n => {
                    const badge = document.getElementById('bulkStep' + n + 'Badge');
                    const label = document.getElementById('bulkStep' + n + 'Label');
                    if (n < paso) {
                        badge.className = 'badge rounded-pill bg-success me-2';
                        label.className = 'text-muted me-3';
                    }
                    if (n === paso) {
                        badge.className = 'badge rounded-pill bg-warning text-dark me-2';
                        label.className = 'fw-semibold me-3';
                    }
                    if (n > paso) {
                        badge.className = 'badge rounded-pill bg-secondary me-2';
                        label.className = 'text-muted me-3';
                    }
                });
            }

            function escHtml(str) {
                return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }
        })();
    </script>
<?php endif; ?>

<?php if ($tieneHLExpress): ?>
    <!-- ===== MODAL: CARGA MASIVA CODE_CITY HL EXPRESS ===== -->
    <div class="modal fade" id="modalBulkHL" tabindex="-1" aria-labelledby="modalBulkHLLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">

                <div class="modal-header" style="background: linear-gradient(135deg,#ff8d33,#e65c00); color:#fff;">
                    <h5 class="modal-title" id="modalBulkHLLabel">
                        <i class="bi bi-file-earmark-spreadsheet me-2"></i>Carga Masiva de C&oacute;digo de Ciudad &mdash; HL Express
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">

                    <!-- Indicador de pasos -->
                    <div class="d-flex align-items-center mb-4" id="hlStepsIndicator">
                        <span class="badge rounded-pill bg-warning text-dark me-2" id="hlStep1Badge">1</span>
                        <span class="fw-semibold me-3" id="hlStep1Label">Subir archivo</span>
                        <div class="flex-grow-1 border-top mx-2"></div>
                        <span class="badge rounded-pill bg-secondary me-2" id="hlStep2Badge">2</span>
                        <span class="text-muted me-3" id="hlStep2Label">Vista previa</span>
                        <div class="flex-grow-1 border-top mx-2"></div>
                        <span class="badge rounded-pill bg-secondary me-2" id="hlStep3Badge">3</span>
                        <span class="text-muted" id="hlStep3Label">Confirmado</span>
                    </div>

                    <!-- PASO 1: Subir archivo -->
                    <div id="hlPaso1">
                        <div class="alert alert-warning">
                            <i class="bi bi-info-circle-fill me-2"></i>
                            <strong>&iquest;Para qu&eacute; sirve esto?</strong> Sube un archivo Excel/CSV con los <strong>n&uacute;meros de orden</strong> y el <strong>c&oacute;digo de ciudad</strong> (<code>code_city</code>) de cada pedido. Al confirmar, se actualizar&aacute;n los pedidos y se disparar&aacute; autom&aacute;ticamente el env&iacute;o a HL Express en los que a&uacute;n no hayan sido procesados.
                        </div>

                        <!-- Plantilla descargable -->
                        <div class="mb-3">
                            <p class="fw-bold mb-1"><i class="bi bi-download me-1"></i>Descargar plantilla de ejemplo:</p>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="descargarPlantillaHL()">
                                <i class="bi bi-file-earmark-text"></i> Plantilla code_city.csv
                            </button>
                            <small class="text-muted d-block mt-1">Columnas: <code>numero_orden</code>, <code>code_city</code></small>
                        </div>

                        <!-- Plantilla con pedidos sin code_city -->
                        <div class="mb-3 p-3 border rounded bg-light">
                            <p class="fw-bold mb-1 text-success">
                                <i class="bi bi-table me-1"></i>Descargar mis pedidos <strong>sin code_city</strong> como plantilla:
                            </p>
                            <p class="small text-muted mb-2">
                                Descarga un CSV con los pedidos que a&uacute;n <strong>no tienen</strong> c&oacute;digo de ciudad asignado, listos para completar.
                            </p>
                            <button type="button" class="btn btn-success btn-sm" onclick="descargarPedidosSinCodeCity()">
                                <i class="bi bi-cloud-download me-1"></i> Descargar pedidos sin code_city
                            </button>
                        </div>

                        <div class="mb-3">
                            <label for="hlFileInput" class="form-label fw-bold">Seleccionar archivo (.csv o .xlsx)</label>
                            <input type="file" class="form-control" id="hlFileInput" accept=".csv,.xlsx,.xls">
                            <div class="form-text">M&aacute;ximo 10,000 filas. Columnas requeridas: <code>numero_orden</code> o <code>id_pedido</code>, y <code>code_city</code>.</div>
                        </div>
                        <div id="hlUploadError" class="alert alert-danger d-none"></div>
                    </div>

                    <!-- PASO 2: Vista previa -->
                    <div id="hlPaso2" class="d-none">
                        <div class="row g-3 mb-4">
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#f0f0f0">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold text-dark" id="hlTotalCount">0</div><small class="text-secondary">Total</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#d6f0e0">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold" style="color:#1a6e3c" id="hlValidCount">0</div><small style="color:#1a6e3c">V&aacute;lidas</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#fadadd">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold" style="color:#8b1a2a" id="hlErrorCount">0</div><small style="color:#8b1a2a">Errores</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0" style="background:#fff4cc">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold" style="color:#7a5c00" id="hlWarnCount">0</div><small style="color:#7a5c00">Advertencias</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div id="hlErrorList" class="mb-3"></div>
                        <div id="hlWarnList" class="mb-3"></div>

                        <div class="table-responsive">
                            <table class="table table-sm table-bordered table-hover" id="hlPreviewTable">
                                <thead class="table-dark">
                                    <tr>
                                        <th>#L&iacute;nea</th>
                                        <th># Orden</th>
                                        <th>Destinatario</th>
                                        <th>Code City Actual</th>
                                        <th>Code City Nuevo</th>
                                        <th>&iquest;Ya enviado a HL?</th>
                                    </tr>
                                </thead>
                                <tbody id="hlPreviewBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <!-- PASO 3: Resultado -->
                    <div id="hlPaso3" class="d-none">
                        <div id="hlResultContent"></div>
                    </div>

                </div><!-- /modal-body -->

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                    <button type="button" class="btn btn-warning" id="hlBtnPreview" onclick="enviarPreviewHL()">
                        <i class="bi bi-eye"></i> Vista previa
                    </button>
                    <button type="button" class="btn btn-success d-none" id="hlBtnConfirmar" onclick="confirmarBulkHL()" disabled>
                        <i class="bi bi-check-circle"></i> Confirmar y aplicar
                    </button>
                </div>

            </div>
        </div>
    </div>

    <script>
        (function() {
            let _hlJobId = null;

            // ── Plantilla descargable ──────────────────────────────────────────
            window.descargarPlantillaHL = function() {
                const contenido = [
                    'numero_orden,code_city',
                    '280001234,100075918',
                    '280001235,100075920',
                    '280001236,110016272',
                ].join('\r\n');
                const blob = new Blob(['\uFEFF' + contenido], { type: 'text/csv;charset=utf-8;' });
                const url  = URL.createObjectURL(blob);
                const a    = document.createElement('a');
                a.href = url; a.download = 'plantilla_code_city_hl.csv';
                document.body.appendChild(a); a.click();
                document.body.removeChild(a); URL.revokeObjectURL(url);
            };

            // ── Descargar pedidos sin code_city ───────────────────────────────
            window.descargarPedidosSinCodeCity = function() {
                window.location.href = '<?= RUTA_URL ?>logistica/plantilla_csv_hl_sin_code_city';
            };

            // ── Abrir modal ───────────────────────────────────────────────────
            window.abrirModalBulkHL = function() {
                _hlJobId = null;
                document.getElementById('hlPaso1').classList.remove('d-none');
                document.getElementById('hlPaso2').classList.add('d-none');
                document.getElementById('hlPaso3').classList.add('d-none');
                document.getElementById('hlBtnPreview').classList.remove('d-none');
                document.getElementById('hlBtnConfirmar').classList.add('d-none');
                document.getElementById('hlFileInput').value = '';
                document.getElementById('hlUploadError').classList.add('d-none');
                actualizarPasoHL(1);
                new bootstrap.Modal(document.getElementById('modalBulkHL')).show();
            };

            // ── Enviar archivo para preview ───────────────────────────────────
            window.enviarPreviewHL = function() {
                const fileInput = document.getElementById('hlFileInput');
                const errDiv    = document.getElementById('hlUploadError');
                errDiv.classList.add('d-none');

                if (!fileInput.files.length) {
                    errDiv.textContent = 'Selecciona un archivo primero.';
                    errDiv.classList.remove('d-none');
                    return;
                }

                const btn = document.getElementById('hlBtnPreview');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Procesando...';

                const fd = new FormData();
                fd.append('archivo', fileInput.files[0]);

                fetch('<?= RUTA_URL ?>logistica/bulk/hl-preview', { method: 'POST', body: fd })
                    .then(r => r.json())
                    .then(data => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-eye"></i> Vista previa';
                        if (!data.ok) {
                            errDiv.textContent = data.error || 'Error al procesar el archivo.';
                            errDiv.classList.remove('d-none');
                            return;
                        }
                        _hlJobId = data.job_id;
                        renderPreviewHL(data);
                    })
                    .catch(() => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-eye"></i> Vista previa';
                        errDiv.textContent = 'Error de red. Intenta de nuevo.';
                        errDiv.classList.remove('d-none');
                    });
            };

            // ── Renderizar vista previa ───────────────────────────────────────
            function renderPreviewHL(data) {
                const s = data.summary || {};
                document.getElementById('hlTotalCount').textContent = s.total || 0;
                document.getElementById('hlValidCount').textContent = s.validas || 0;
                document.getElementById('hlErrorCount').textContent = s.errores || 0;
                document.getElementById('hlWarnCount').textContent  = s.advertencias || 0;

                const errList  = document.getElementById('hlErrorList');
                const warnList = document.getElementById('hlWarnList');
                errList.innerHTML  = '';
                warnList.innerHTML = '';

                if (data.errores && data.errores.length) {
                    errList.innerHTML = '<div class="alert alert-danger"><strong>Errores (' + data.errores.length + '):</strong><ul class="mb-0 mt-1">' +
                        data.errores.map(e => '<li>' + escHlHtml(e) + '</li>').join('') + '</ul></div>';
                }
                if (data.advertencias && data.advertencias.length) {
                    warnList.innerHTML = '<div class="alert alert-warning"><strong>Advertencias (' + data.advertencias.length + '):</strong><ul class="mb-0 mt-1">' +
                        data.advertencias.map(w => '<li>' + escHlHtml(w) + '</li>').join('') + '</ul></div>';
                }

                const tbody = document.getElementById('hlPreviewBody');
                tbody.innerHTML = '';
                (data.preview_rows || []).forEach(row => {
                    const cambio = row.code_city_actual !== row.code_city_nuevo;
                    const yaEnv  = row.ya_enviado;
                    const tr = document.createElement('tr');
                    if (!cambio) tr.classList.add('table-secondary');
                    tr.innerHTML =
                        '<td>' + escHlHtml(row._line) + '</td>' +
                        '<td><code>' + escHlHtml(row.numero_orden) + '</code></td>' +
                        '<td>' + escHlHtml(row.destinatario || '—') + '</td>' +
                        '<td><code class="text-muted">' + escHlHtml(row.code_city_actual || '—') + '</code></td>' +
                        '<td><code class="text-success fw-bold">' + escHlHtml(row.code_city_nuevo) + '</code></td>' +
                        '<td>' + (yaEnv
                            ? '<span class="badge bg-success"><i class="bi bi-check-circle-fill me-1"></i>S&iacute;</span>'
                            : '<span class="badge bg-warning text-dark"><i class="bi bi-clock-history me-1"></i>Pendiente</span>') + '</td>';
                    tbody.appendChild(tr);
                });

                document.getElementById('hlPaso1').classList.add('d-none');
                document.getElementById('hlPaso2').classList.remove('d-none');
                document.getElementById('hlBtnPreview').classList.add('d-none');

                const btnConf = document.getElementById('hlBtnConfirmar');
                btnConf.classList.remove('d-none');
                btnConf.disabled = (s.errores > 0);
                if (s.errores > 0) btnConf.title = 'Corrija los errores antes de confirmar.';

                actualizarPasoHL(2);
            }

            // ── Confirmar y aplicar ───────────────────────────────────────────
            window.confirmarBulkHL = function() {
                if (!_hlJobId) return;
                const btn = document.getElementById('hlBtnConfirmar');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Aplicando...';

                fetch('<?= RUTA_URL ?>logistica/bulk/hl-commit', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ job_id: _hlJobId })
                })
                    .then(r => r.json())
                    .then(data => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-check-circle"></i> Confirmar y aplicar';

                        document.getElementById('hlPaso2').classList.add('d-none');
                        document.getElementById('hlBtnConfirmar').classList.add('d-none');
                        document.getElementById('hlPaso3').classList.remove('d-none');
                        actualizarPasoHL(3);

                        if (data.ok && data.summary) {
                            const s = data.summary;
                            document.getElementById('hlResultContent').innerHTML =
                                '<div class="alert alert-success">' +
                                '<h5><i class="bi bi-check-circle-fill me-2"></i>Operaci&oacute;n completada</h5>' +
                                '<ul class="mb-0">' +
                                '<li><strong>Total procesadas:</strong> ' + s.total + '</li>' +
                                '<li><strong>Pedidos actualizados:</strong> <span class="text-success">' + s.actualizados + '</span></li>' +
                                '<li><strong>Forwarding disparado a HL Express:</strong> <span class="text-primary fw-bold">' + s.forwarding_disparado + '</span></li>' +
                                '<li><strong>Sin cambios (omitidas):</strong> ' + s.sin_cambios + '</li>' +
                                (s.fallidos > 0 ? '<li><strong>Fallidas:</strong> <span class="text-danger">' + s.fallidos + '</span></li>' : '') +
                                '</ul></div>' +
                                (s.failed_rows && s.failed_rows.length
                                    ? '<div class="alert alert-warning"><strong>Detalle de fallos:</strong><ul class="mb-0">' +
                                      s.failed_rows.map(r => '<li>' + escHlHtml(r) + '</li>').join('') + '</ul></div>'
                                    : '');
                        } else {
                            document.getElementById('hlResultContent').innerHTML =
                                '<div class="alert alert-danger"><strong>Error:</strong> ' + escHlHtml(data.error || 'Error desconocido') + '</div>';
                        }
                    })
                    .catch(() => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-check-circle"></i> Confirmar y aplicar';
                        document.getElementById('hlResultContent').innerHTML =
                            '<div class="alert alert-danger">Error de red al aplicar los cambios.</div>';
                        document.getElementById('hlPaso2').classList.add('d-none');
                        document.getElementById('hlPaso3').classList.remove('d-none');
                    });
            };

            // ── Indicador de pasos ────────────────────────────────────────────
            function actualizarPasoHL(paso) {
                [1, 2, 3].forEach(n => {
                    const badge = document.getElementById('hlStep' + n + 'Badge');
                    const label = document.getElementById('hlStep' + n + 'Label');
                    if (n < paso)   { badge.className = 'badge rounded-pill bg-success me-2';           label.className = 'text-muted me-3'; }
                    if (n === paso) { badge.className = 'badge rounded-pill bg-warning text-dark me-2'; label.className = 'fw-semibold me-3'; }
                    if (n > paso)   { badge.className = 'badge rounded-pill bg-secondary me-2';         label.className = 'text-muted'; }
                });
            }

            function escHlHtml(str) {
                return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }
        })();
    </script>
<?php endif; ?>

<?php if (isCliente() || isProveedor() || isSuperAdmin()): ?>
    <!-- ===== MODAL: ACTUALIZACIÓN MASIVA DE CAMPOS INFORMATIVOS ===== -->
    <div class="modal fade" id="modalBulkInformativo" tabindex="-1" aria-labelledby="modalBulkInfoLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content shadow-lg border-0">

                <div class="modal-header bg-light">
                    <h5 class="modal-title fw-bold text-dark" id="modalBulkInfoLabel">
                        <i class="bi bi-person-lines-fill text-primary me-2"></i>Actualización Masiva de Datos Informativos
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>

                <div class="modal-body p-4">

                    <!-- Indicador de pasos -->
                    <div class="d-flex align-items-center mb-4" id="bulkInfoStepsIndicator">
                        <span class="badge rounded-pill bg-primary text-white me-2" id="bulkInfoStep1Badge">1</span>
                        <span class="fw-bold me-3" id="bulkInfoStep1Label">Subir archivo</span>
                        <div class="flex-grow-1 border-top mx-2"></div>
                        <span class="badge rounded-pill bg-secondary text-white me-2" id="bulkInfoStep2Badge">2</span>
                        <span class="text-muted me-3" id="bulkInfoStep2Label">Vista previa</span>
                        <div class="flex-grow-1 border-top mx-2"></div>
                        <span class="badge rounded-pill bg-secondary text-white me-2" id="bulkInfoStep3Badge">3</span>
                        <span class="text-muted" id="bulkInfoStep3Label">Confirmado</span>
                    </div>

                    <!-- PASO 1: Descarga de plantilla y subida -->
                    <div id="bulkInfoPaso1">
                        <div class="alert alert-info border-0 shadow-sm mb-4">
                            <div class="d-flex">
                                <i class="bi bi-info-circle-fill fs-5 me-2 flex-shrink-0"></i>
                                <div>
                                    <strong>Campos informativos soportados:</strong>
                                    <div class="d-flex flex-wrap gap-1 mt-2">
                                        <span class="badge bg-dark">numero_orden <small class="text-warning">(obligatorio)</small></span>
                                        <span class="badge bg-secondary">destinatario</span>
                                        <span class="badge bg-secondary">telefono</span>
                                        <span class="badge bg-secondary">direccion</span>
                                        <span class="badge bg-secondary">departamento</span>
                                        <span class="badge bg-secondary">municipio</span>
                                        <span class="badge bg-secondary">entre_calles</span>
                                        <span class="badge bg-secondary">ubicacion</span>
                                        <span class="badge bg-secondary">codigo_postal</span>
                                        <span class="badge bg-secondary">courier</span>
                                    </div>
                                    <div class="small text-muted mt-2">
                                        Solo se modificarán las columnas que incluyas con valores actualizados. Si dejas una celda o columna sin tocar, su valor actual se conservará.
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Opciones de descarga de plantillas -->
                        <div class="card bg-light border mb-4">
                            <div class="card-body">
                                <h6 class="fw-bold text-dark mb-3"><i class="bi bi-download me-2 text-primary"></i>Descargar Plantillas</h6>
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <div class="p-3 bg-white border rounded h-100 d-flex flex-column justify-content-between">
                                            <div>
                                                <p class="fw-semibold text-dark mb-1"><i class="bi bi-file-earmark-text me-1 text-secondary"></i> Plantilla Vacía de Ejemplo</p>
                                                <p class="small text-muted mb-3">Incluye los 10 encabezados y 2 filas de ejemplo listas para rellenar desde cero.</p>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <button type="button" class="btn btn-outline-success btn-sm flex-grow-1" onclick="descargarPlantillaInfo('vacia', 'excel')">
                                                    <i class="bi bi-file-earmark-excel me-1"></i> Excel (.xlsx)
                                                </button>
                                                <button type="button" class="btn btn-outline-secondary btn-sm flex-grow-1" onclick="descargarPlantillaInfo('vacia', 'csv')">
                                                    <i class="bi bi-file-earmark-text me-1"></i> CSV (.csv)
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="p-3 bg-white border rounded h-100 d-flex flex-column justify-content-between">
                                            <div>
                                                <p class="fw-semibold text-primary mb-1"><i class="bi bi-table me-1"></i> Plantilla con Pedidos Filtrados</p>
                                                <p class="small text-muted mb-3">Exporta los pedidos actuales en pantalla con sus datos informativos para editar solo lo que necesitas.</p>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <button type="button" class="btn btn-success btn-sm flex-grow-1" onclick="descargarPlantillaInfo('filtrada', 'excel')">
                                                    <i class="bi bi-cloud-arrow-down-fill me-1"></i> Excel (.xlsx)
                                                </button>
                                                <button type="button" class="btn btn-outline-success btn-sm flex-grow-1" onclick="descargarPlantillaInfo('filtrada', 'csv')">
                                                    <i class="bi bi-cloud-download me-1"></i> CSV (.csv)
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Selector de archivo -->
                        <div class="mb-3">
                            <label for="bulkInfoFileInput" class="form-label fw-bold text-dark">
                                <i class="bi bi-file-earmark-arrow-up me-1"></i> Seleccionar archivo modificado (.xlsx, .xls o .csv)
                            </label>
                            <input type="file" class="form-control form-control-lg" id="bulkInfoFileInput" accept=".csv,.xlsx,.xls">
                            <div class="form-text text-muted">
                                Máximo 10,000 pedidos por archivo. Compatible con Excel y LibreOffice.
                            </div>
                        </div>

                        <div id="bulkInfoUploadError" class="alert alert-danger d-none mt-3"></div>
                    </div>

                    <!-- PASO 2: Vista previa -->
                    <div id="bulkInfoPaso2" class="d-none">
                        <div class="row g-3 mb-4" id="bulkInfoSummaryCards">
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0 bg-light shadow-sm">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold text-dark" id="bulkInfoTotalCount">0</div>
                                        <small class="text-secondary">Total Filas</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0 shadow-sm" style="background:#d6f0e0">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold text-success" id="bulkInfoValidCount">0</div>
                                        <small class="text-success fw-semibold">Válidas / Con Cambios</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0 shadow-sm" style="background:#fadadd">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold text-danger" id="bulkInfoErrorCount">0</div>
                                        <small class="text-danger fw-semibold">Errores</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="card text-center border-0 shadow-sm" style="background:#fff4cc">
                                    <div class="card-body py-2">
                                        <div class="fs-4 fw-bold text-warning" id="bulkInfoWarnCount">0</div>
                                        <small class="text-muted fw-semibold">Advertencias</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Lista de Errores y Advertencias -->
                        <div id="bulkInfoErrorList" class="mb-3"></div>
                        <div id="bulkInfoWarnList" class="mb-3"></div>

                        <!-- Tabla de Vista Previa -->
                        <h6 class="fw-bold text-dark mb-2">
                            <i class="bi bi-table me-1 text-primary"></i> Cambios Detectados (primeros 50 pedidos)
                        </h6>
                        <div class="table-responsive border rounded bg-white" style="max-height: 380px;">
                            <table class="table table-sm table-hover align-middle mb-0" id="bulkInfoPreviewTable">
                                <thead class="table-light sticky-top">
                                    <tr>
                                        <th style="width: 50px;">Fila</th>
                                        <th># Orden</th>
                                        <th>Destinatario</th>
                                        <th>Teléfono</th>
                                        <th>Dirección</th>
                                        <th>Depto / Muni</th>
                                        <th>Calles / Ubicación</th>
                                        <th>CP / Courier</th>
                                        <th>Cambios a Aplicar</th>
                                    </tr>
                                </thead>
                                <tbody id="bulkInfoPreviewBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <!-- PASO 3: Confirmación y Resultados -->
                    <div id="bulkInfoPaso3" class="d-none">
                        <div id="bulkInfoResultContent"></div>
                    </div>

                </div>

                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal" id="bulkInfoBtnCancelar">Cerrar</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="bulkInfoBtnAtras" onclick="volverPaso1Informativo()">
                        <i class="bi bi-arrow-left me-1"></i> Volver a cargar
                    </button>
                    <button type="button" class="btn btn-primary btn-sm" id="bulkInfoBtnPreview" onclick="enviarPreviewInformativo()">
                        <i class="bi bi-eye me-1"></i> Vista previa
                    </button>
                    <button type="button" class="btn btn-success btn-sm d-none" id="bulkInfoBtnConfirmar" onclick="confirmarBulkInformativo()">
                        <i class="bi bi-check-circle-fill me-1"></i> Confirmar y Aplicar Cambios
                    </button>
                </div>

            </div>
        </div>
    </div>

    <!-- SCRIPTS: ACTUALIZACIÓN MASIVA INFORMATIVA -->
    <script>
        (function() {
            let _bulkInfoJobId = null;

            window.abrirModalBulkInformativo = function() {
                _bulkInfoJobId = null;
                document.getElementById('bulkInfoPaso1').classList.remove('d-none');
                document.getElementById('bulkInfoPaso2').classList.add('d-none');
                document.getElementById('bulkInfoPaso3').classList.remove('d-none');
                document.getElementById('bulkInfoPaso3').classList.add('d-none');
                document.getElementById('bulkInfoBtnPreview').classList.remove('d-none');
                document.getElementById('bulkInfoBtnConfirmar').classList.add('d-none');
                document.getElementById('bulkInfoBtnAtras').classList.add('d-none');
                document.getElementById('bulkInfoFileInput').value = '';
                document.getElementById('bulkInfoUploadError').classList.add('d-none');
                actualizarPasoInfoIndicador(1);

                const modal = new bootstrap.Modal(document.getElementById('modalBulkInformativo'));
                modal.show();
            };

            window.volverPaso1Informativo = function() {
                _bulkInfoJobId = null;
                document.getElementById('bulkInfoPaso1').classList.remove('d-none');
                document.getElementById('bulkInfoPaso2').classList.add('d-none');
                document.getElementById('bulkInfoPaso3').classList.add('d-none');
                document.getElementById('bulkInfoBtnPreview').classList.remove('d-none');
                document.getElementById('bulkInfoBtnConfirmar').classList.add('d-none');
                document.getElementById('bulkInfoBtnAtras').classList.add('d-none');
                document.getElementById('bulkInfoUploadError').classList.add('d-none');
                actualizarPasoInfoIndicador(1);
            };

            window.descargarPlantillaInfo = function(tipo, formato) {
                const params = new URLSearchParams(window.location.search);
                const query = {
                    vacia: (tipo === 'vacia') ? '1' : '0',
                    tab: params.get('tab') || 'pedidos',
                    fecha_desde: params.get('fecha_desde') || '',
                    fecha_hasta: params.get('fecha_hasta') || '',
                    id_cliente: params.get('id_cliente') || '0',
                    id_estado: params.get('id_estado') || '0',
                    search: params.get('search') || '',
                };

                const qs = Object.entries(query)
                    .map(([k, v]) => encodeURIComponent(k) + '=' + encodeURIComponent(v))
                    .join('&');

                const endpoint = (formato === 'excel') ? 'plantilla_informativa_excel' : 'plantilla_informativa_csv';
                window.location.href = '<?= RUTA_URL ?>logistica/' + endpoint + '?' + qs;
            };

            window.enviarPreviewInformativo = function() {
                const fileInput = document.getElementById('bulkInfoFileInput');
                const errDiv = document.getElementById('bulkInfoUploadError');
                errDiv.classList.add('d-none');

                if (!fileInput.files.length) {
                    errDiv.textContent = 'Por favor selecciona un archivo (.xlsx o .csv) primero.';
                    errDiv.classList.remove('d-none');
                    return;
                }

                const btn = document.getElementById('bulkInfoBtnPreview');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Analizando...';

                const fd = new FormData();
                fd.append('archivo', fileInput.files[0]);

                fetch('<?= RUTA_URL ?>logistica/bulk/info-preview', {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json())
                .then(data => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-eye me-1"></i> Vista previa';

                    if (!data.ok) {
                        errDiv.textContent = data.error || 'Error al procesar el archivo.';
                        errDiv.classList.remove('d-none');
                        return;
                    }

                    _bulkInfoJobId = data.job_id;
                    renderPreviewInformativo(data);
                })
                .catch(() => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-eye me-1"></i> Vista previa';
                    errDiv.textContent = 'Error de red al subir el archivo. Intenta de nuevo.';
                    errDiv.classList.remove('d-none');
                });
            };

            function renderPreviewInformativo(data) {
                const s = data.summary || {};
                document.getElementById('bulkInfoTotalCount').textContent = s.total || 0;
                document.getElementById('bulkInfoValidCount').textContent = (s.con_cambios !== undefined ? s.con_cambios : s.validas) || 0;
                document.getElementById('bulkInfoErrorCount').textContent = s.errores || 0;
                document.getElementById('bulkInfoWarnCount').textContent = s.advertencias || 0;

                const errList = document.getElementById('bulkInfoErrorList');
                const warnList = document.getElementById('bulkInfoWarnList');
                errList.innerHTML = '';
                warnList.innerHTML = '';

                if (data.errores && data.errores.length) {
                    let html = '<div class="alert alert-danger mb-3"><strong><i class="bi bi-exclamation-octagon-fill me-1"></i> Errores encontrados:</strong><ul class="mb-0 mt-1">';
                    data.errores.forEach(e => html += '<li>' + escInfoHtml(e) + '</li>');
                    html += '</ul></div>';
                    errList.innerHTML = html;
                }

                if (data.advertencias && data.advertencias.length) {
                    let html = '<div class="alert alert-warning mb-3"><strong><i class="bi bi-exclamation-triangle-fill me-1"></i> Avisos / Sin cambios:</strong><ul class="mb-0 mt-1">';
                    data.advertencias.slice(0, 10).forEach(w => html += '<li>' + escInfoHtml(w) + '</li>');
                    if (data.advertencias.length > 10) {
                        html += '<li>...y ' + (data.advertencias.length - 10) + ' avisos más.</li>';
                    }
                    html += '</ul></div>';
                    warnList.innerHTML = html;
                }

                const tbody = document.getElementById('bulkInfoPreviewBody');
                tbody.innerHTML = '';

                if (data.preview_rows && data.preview_rows.length) {
                    data.preview_rows.forEach(r => {
                        const tr = document.createElement('tr');
                        const cambios = r.cambios || {};
                        const cantCambios = Object.keys(cambios).length;

                        let badgesCambios = '';
                        if (cantCambios === 0) {
                            badgesCambios = '<span class="badge bg-secondary">Sin cambios</span>';
                        } else {
                            badgesCambios = Object.values(cambios).map(c => 
                                '<span class="badge bg-success mb-1 me-1 text-wrap d-inline-block text-start">' +
                                escInfoHtml(c.label) + ': <s>' + escInfoHtml(c.antes || '(vacío)') + '</s> &rarr; <b>' + escInfoHtml(c.nuevo) + '</b>' +
                                '</span>'
                            ).join('<br>');
                        }

                        tr.innerHTML = 
                            '<td class="text-muted">' + escInfoHtml(r._line) + '</td>' +
                            '<td><strong class="text-primary">#' + escInfoHtml(r.numero_orden) + '</strong></td>' +
                            '<td>' + (cambios.destinatario ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.destinatario.nuevo) + '</span>' : escInfoHtml(r.destinatario || '-')) + '</td>' +
                            '<td>' + (cambios.telefono ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.telefono.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.telefono || '-')) + '</td>' +
                            '<td class="small" style="max-width:200px;">' + (cambios.direccion ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.direccion.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.direccion || '-')) + '</td>' +
                            '<td class="small">' + 
                                (cambios.departmentName ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.departmentName.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.departmentName || '-')) + ' / ' +
                                (cambios.municipalitiesName ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.municipalitiesName.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.municipalitiesName || '-')) +
                            '</td>' +
                            '<td class="small">' +
                                (cambios.betweenStreets ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.betweenStreets.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.betweenStreets || '-')) + ' / ' +
                                (cambios.Location ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.Location.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.Location || '-')) +
                            '</td>' +
                            '<td class="small">' +
                                (cambios.postalCode ? '<span class="text-success fw-bold">' + escInfoHtml(cambios.postalCode.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.postalCode || '-')) + ' / ' +
                                (cambios.courier_service ? '<span class="badge bg-info text-dark">' + escInfoHtml(cambios.courier_service.nuevo) + '</span>' : escInfoHtml(r.datos_nuevos?.courier_service || '-')) +
                            '</td>' +
                            '<td>' + badgesCambios + '</td>';

                        tbody.appendChild(tr);
                    });
                } else {
                    tbody.innerHTML = '<tr><td colspan="9" class="text-center py-3 text-muted">No hay pedidos con cambios para mostrar.</td></tr>';
                }

                // Cambiar a Paso 2
                document.getElementById('bulkInfoPaso1').classList.add('d-none');
                document.getElementById('bulkInfoPaso2').classList.remove('d-none');
                document.getElementById('bulkInfoBtnPreview').classList.add('d-none');
                document.getElementById('bulkInfoBtnAtras').classList.remove('d-none');

                const btnConfirmar = document.getElementById('bulkInfoBtnConfirmar');
                btnConfirmar.classList.remove('d-none');
                btnConfirmar.disabled = (s.validas === 0 || (s.con_cambios !== undefined && s.con_cambios === 0));

                actualizarPasoInfoIndicador(2);
            }

            window.confirmarBulkInformativo = function() {
                if (!_bulkInfoJobId) return;

                const btn = document.getElementById('bulkInfoBtnConfirmar');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Aplicando cambios...';

                fetch('<?= RUTA_URL ?>logistica/bulk/info-commit', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ job_id: _bulkInfoJobId })
                })
                .then(r => r.json())
                .then(data => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Confirmar y Aplicar Cambios';

                    document.getElementById('bulkInfoPaso2').classList.add('d-none');
                    document.getElementById('bulkInfoBtnConfirmar').classList.add('d-none');
                    document.getElementById('bulkInfoBtnAtras').classList.add('d-none');
                    document.getElementById('bulkInfoBtnCancelar').textContent = 'Finalizar y Actualizar Vista';
                    document.getElementById('bulkInfoBtnCancelar').onclick = function() { window.location.reload(); };
                    document.getElementById('bulkInfoPaso3').classList.remove('d-none');
                    actualizarPasoInfoIndicador(3);

                    if (data.ok && data.summary) {
                        const s = data.summary;
                        let html = 
                            '<div class="text-center py-4">' +
                                '<i class="bi bi-check-circle-fill text-success display-3 mb-3"></i>' +
                                '<h4 class="fw-bold text-dark">¡Actualización Informativa Completada!</h4>' +
                                '<p class="text-muted">Los datos de los pedidos han sido actualizados y registrados en la auditoría del sistema.</p>' +
                                '<div class="row justify-content-center g-3 my-3">' +
                                    '<div class="col-md-3"><div class="p-3 bg-light rounded border"><div class="fs-4 fw-bold text-dark">' + s.total + '</div><small class="text-muted">Procesadas</small></div></div>' +
                                    '<div class="col-md-3"><div class="p-3 bg-light rounded border"><div class="fs-4 fw-bold text-success">' + s.actualizados + '</div><small class="text-success fw-bold">Actualizados</small></div></div>' +
                                    '<div class="col-md-3"><div class="p-3 bg-light rounded border"><div class="fs-4 fw-bold text-muted">' + s.sin_cambios + '</div><small class="text-muted">Sin cambios</small></div></div>' +
                                    (s.fallidos > 0 ? '<div class="col-md-3"><div class="p-3 bg-light rounded border"><div class="fs-4 fw-bold text-danger">' + s.fallidos + '</div><small class="text-danger fw-bold">Fallidos</small></div></div>' : '') +
                                '</div>' +
                                '<button type="button" class="btn btn-primary btn-lg mt-3" onclick="window.location.reload()">' +
                                    '<i class="bi bi-arrow-clockwise me-2"></i> Recargar y ver pedidos actualizados' +
                                '</button>' +
                            '</div>';
                        document.getElementById('bulkInfoResultContent').innerHTML = html;
                    } else {
                        document.getElementById('bulkInfoResultContent').innerHTML = 
                            '<div class="alert alert-danger"><strong>Error:</strong> ' + escInfoHtml(data.error || 'No se pudo completar la actualización.') + '</div>';
                    }
                })
                .catch(() => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Confirmar y Aplicar Cambios';
                    document.getElementById('bulkInfoResultContent').innerHTML = 
                        '<div class="alert alert-danger">Error de red al aplicar la actualización masiva.</div>';
                    document.getElementById('bulkInfoPaso2').classList.add('d-none');
                    document.getElementById('bulkInfoPaso3').classList.remove('d-none');
                });
            };

            function actualizarPasoInfoIndicador(paso) {
                [1, 2, 3].forEach(n => {
                    const badge = document.getElementById('bulkInfoStep' + n + 'Badge');
                    const label = document.getElementById('bulkInfoStep' + n + 'Label');
                    if (!badge || !label) return;
                    if (n < paso) {
                        badge.className = 'badge rounded-pill bg-success text-white me-2';
                        label.className = 'text-muted me-3';
                    } else if (n === paso) {
                        badge.className = 'badge rounded-pill bg-primary text-white me-2';
                        label.className = 'fw-bold text-dark me-3';
                    } else {
                        badge.className = 'badge rounded-pill bg-secondary text-white me-2';
                        label.className = 'text-muted';
                    }
                });
            }

            function escInfoHtml(str) {
                return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }
        })();
    </script>
<?php endif; ?>



<?php if ($tieneHLExpress): ?>
    <!-- ════════════════════════════════════════════════════════════════════
     TAB PANE: NOVEDADES HL EXPRESS
════════════════════════════════════════════════════════════════════ -->
    <style>
        .novedad-row:hover {
            background: #fff8f0 !important;
        }

        .badge-no-resuelto {
            background: #ff8d33;
            color: #fff;
        }

        .badge-resuelto {
            background: #0B4EA2;
            color: #fff;
        }

        #tabNovedadesBody td {
            vertical-align: middle;
        }

        /* Timeline de historial HL Express */
        .timeline-hl {
            position: relative;
            padding-left: 20px;
            border-left: 2px solid #dee2e6;
            margin-left: 10px;
        }
        .timeline-hl-item {
            position: relative;
            margin-bottom: 18px;
        }
        .timeline-hl-item:last-child {
            margin-bottom: 0;
        }
        .timeline-hl-dot {
            position: absolute;
            left: -26px;
            top: 3px;
            width: 14px;
            height: 14px;
            border-radius: 50%;
            background: #6c757d;
            border: 2px solid #fff;
        }
        .timeline-hl-dot.novedad {
            background: #dc3545;
            box-shadow: 0 0 0 3px rgba(220, 53, 69, 0.2);
        }
        .timeline-hl-dot.entregado {
            background: #198754;
            box-shadow: 0 0 0 3px rgba(25, 135, 84, 0.2);
        }
    </style>

    <script>
        // ── Tab Novedades HL Express ──────────────────────────────────────────
        (function() {

            let _novedadesLoaded = false;
            let _novedadesPage = 1;

            // Helper: primer día del mes actual (YYYY-MM-01)
            function _primerDiaMes() {
                const hoy = new Date();
                return hoy.getFullYear() + '-' + String(hoy.getMonth() + 1).padStart(2, '0') + '-01';
            }
            // Helper: hoy (YYYY-MM-DD)
            function _hoy() {
                const hoy = new Date();
                return hoy.getFullYear() + '-' + String(hoy.getMonth() + 1).padStart(2, '0') + '-' + String(hoy.getDate()).padStart(2, '0');
            }

            let _novedadesFilters = {
                is_solved:  'No',
                start_date: _primerDiaMes() + ' 00:00:00',
                end_date:   _hoy()          + ' 23:59:59',
            };
            window._isDemoMode = false;
            const _baseUrl = '<?= RUTA_URL ?>';

            // Exponer para onclick en el botón de la tab
            window.cargarNovedadesTab = function(resetPage) {
                if (resetPage) {
                    _novedadesPage = 1;
                    _novedadesLoaded = false;
                }
                if (_novedadesLoaded && !resetPage) return;
                _fetchNovedades();
            };

            // Exponer para los botones del pane (que se insertan dinámicamente fuera del IIFE)
            window.aplicarFiltrosNovedades = function() {
                _novedadesFilters = {
                    is_solved:       document.getElementById('filtNovIsSolved')?.value ?? 'No',
                    order_number:    (document.getElementById('filtNovOrden')?.value ?? '').trim(),
                    tracking_number: (document.getElementById('filtNovTracking')?.value ?? '').trim(),
                    start_date:      document.getElementById('filtNovDesde')?.value
                                        ? document.getElementById('filtNovDesde').value + ' 00:00:00' : '',
                    end_date:        document.getElementById('filtNovHasta')?.value
                                        ? document.getElementById('filtNovHasta').value  + ' 23:59:59' : '',
                    status_id:       document.getElementById('filtNovStatusId')?.value ?? '',
                };
                _novedadesPage = 1;
                _fetchNovedades();
            };

            window.limpiarFiltrosNovedades = function() {
                // Resetear al mes en curso
                const desde = document.getElementById('filtNovDesde');
                const hasta = document.getElementById('filtNovHasta');
                if (desde) desde.value = _primerDiaMes();
                if (hasta) hasta.value = _hoy();
                ['filtNovIsSolved', 'filtNovStatusId', 'filtNovOrden', 'filtNovTracking'].forEach(id => {
                    const el = document.getElementById(id);
                    if (el) el.value = (id === 'filtNovIsSolved') ? 'No' : '';
                });
                _novedadesFilters = {
                    is_solved:  'No',
                    start_date: _primerDiaMes() + ' 00:00:00',
                    end_date:   _hoy()          + ' 23:59:59',
                };
                _novedadesPage = 1;
                _fetchNovedades();
            };

            // Si la tab ya está activa al cargar (URL ?tab=novedades)
            document.addEventListener('DOMContentLoaded', function() {
                const tab = new URLSearchParams(window.location.search).get('tab');
                if (tab === 'novedades') _fetchNovedades();
            });

            function _fetchNovedades() {
                const tbody = document.getElementById('tabNovedadesBody');
                const loader = document.getElementById('novedadesLoader');
                const pager = document.getElementById('novedadesPager');
                if (!tbody) return;

                tbody.innerHTML = '';
                if (loader) loader.classList.remove('d-none');
                if (pager) pager.innerHTML = '';

                const params = new URLSearchParams();
                params.set('page', _novedadesPage);
                params.set('limit', 20);
                Object.entries(_novedadesFilters).forEach(([k, v]) => {
                    if (v) params.set(k, v);
                });

                fetch(_baseUrl + 'logistica/listarNovedadesHLExpress?' + params.toString(), {
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    })
                    .then(r => r.json())
                    .then(res => {
                        if (loader) loader.classList.add('d-none');
                        _novedadesLoaded = true;

                        // Actualizar badges (tab button + pane header)
                        const badge  = document.getElementById('badgeNovedadesCount');
                        const badge2 = document.getElementById('badgeNovedadesPaneCount');
                        if (badge)  badge.textContent  = res.total ?? 0;
                        if (badge2) badge2.textContent = res.total ?? 0;

                        if (!res.success) {
                            tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle me-2"></i>${escH(res.message || 'Error al cargar novedades')}</td></tr>`;
                            return;
                        }

                        // Banner de modo demo
                        const demoBanner = document.getElementById('novedadesDemoBanner');
                        if (demoBanner) {
                            if (res._demo) {
                                window._isDemoMode = true;
                                const reason = res._demo_reason ? ` (${escH(res._demo_reason)})` : '';
                                demoBanner.innerHTML = `<i class="bi bi-flask me-1"></i><strong>Modo demostración:</strong> La API de HL Express no retornó datos reales. Se muestran <strong>2 novedades simuladas</strong> con los pedidos actuales${reason} para que pueda probar el flujo completo.`;
                                demoBanner.classList.remove('d-none');
                            } else {
                                window._isDemoMode = false;
                                demoBanner.classList.add('d-none');
                            }
                        }

                        const data = res.data ?? [];
                        if (data.length === 0) {
                            tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-5"><i class="bi bi-shield-check fs-2 d-block mb-2 text-success"></i>Sin novedades activas en este momento.</td></tr>';
                            return;
                        }

                        data.forEach(inc => {
                            const ship = inc.shipment || inc || {};
                            const dest = ship.shipment_destination || inc.shipment_destination || {};
                            const shipId = ship.id || inc.id || inc.shipment_id || '';
                            const orderNum = ship.order_number || inc.order_number || '';
                            const trackingNum = ship.tracking_number || inc.tracking_number || '';
                            const novName = inc.incident_type?.name || inc.shipment_status?.name || trackingNum || 'Novedad';

                            const fecha = inc.created_at ? new Date(inc.created_at).toLocaleDateString('es-PA', {
                                day: '2-digit',
                                month: '2-digit',
                                year: 'numeric'
                            }) : '-';
                            const isSolved = (inc.is_solved === 'Yes' || inc.is_solved === 'Yes_Applied');
                            const badgeCls = isSolved ? 'badge-resuelto' : 'badge-no-resuelto';
                            const badgeTxt = isSolved ? 'Resuelta' : 'Pendiente';

                            const tr = document.createElement('tr');
                            tr.className = 'novedad-row';
                            tr.innerHTML = `
                    <td class="small fw-semibold">${escH(orderNum || '-')}</td>
                    <td class="small">${escH(dest.full_name ?? '-')}<br><span class="text-muted">${escH(dest.phone_number ?? '')}</span></td>
                    <td class="small">${escH(dest.address ?? '-')}</td>
                    <td class="small">${escH(novName)}</td>
                    <td><span class="badge ${badgeCls} small">${badgeTxt}</span></td>
                    <td class="small text-muted">${fecha}</td>
                    <td class="text-nowrap">
                        <button type="button" class="btn btn-outline-info btn-sm px-2 py-1 me-1 btn-ver-detalle-novedad"
                            data-order="${escH(orderNum)}"
                            data-shipment-id="${escH(shipId)}"
                            title="Ver detalle e historial de la novedad">
                            <i class="bi bi-eye me-1"></i>Detalle
                        </button>
                        <button type="button" class="btn btn-warning btn-sm px-2 py-1 btn-resolver-novedad"
                            data-order="${escH(orderNum)}"
                            data-shipment-id="${escH(shipId)}"
                            title="Resolver esta novedad">
                            <i class="bi bi-tools me-1"></i>Resolver
                        </button>
                    </td>
                `;
                            // Botón detalle de la novedad
                            const btnDetalle = tr.querySelector('.btn-ver-detalle-novedad');
                            btnDetalle._destData = dest;
                            btnDetalle._shipId = shipId;
                            btnDetalle._providerId = inc._provider_id || '';
                            btnDetalle.addEventListener('click', function(e) {
                                e.preventDefault();
                                const sid = this._shipId || this.getAttribute('data-shipment-id');
                                const ord = this.getAttribute('data-order');
                                abrirModalDetalleNovedad(sid, ord, this._destData, this._providerId);
                            });

                            // Botón resolver novedad
                            const btnResolver = tr.querySelector('.btn-resolver-novedad');
                            btnResolver._destData = dest;
                            btnResolver._shipId = shipId;
                            btnResolver.addEventListener('click', function(e) {
                                e.preventDefault();
                                const sid = this._shipId || this.getAttribute('data-shipment-id');
                                const ord = this.getAttribute('data-order');
                                abrirModalResolverNovedad(sid, this._destData, ord);
                            });
                            tbody.appendChild(tr);
                        });

                        // Paginador
                        _renderPager(res.current_page, res.last_page, res.total);
                    })
                    .catch(err => {
                        if (loader) loader.classList.add('d-none');
                        if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">Error de red: ${escH(err.message)}</td></tr>`;
                    });
            }

            function _renderPager(current, last, total) {
                const pager = document.getElementById('novedadesPager');
                if (!pager) return;

                // Siempre mostrar contador de total
                let html = `<small class="text-muted me-3"><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i><strong>${total}</strong> novedad(es) encontrada(s)</small>`;

                if (last > 1) {
                    html += `<nav aria-label="Paginación novedades"><ul class="pagination pagination-sm mb-0">`;
                    // Primera
                    html += `<li class="page-item ${current === 1 ? 'disabled' : ''}"><a class="page-link" href="#" onclick="_novPagina(1); return false;"><i class="bi bi-chevron-double-left"></i></a></li>`;
                    // Anterior
                    html += `<li class="page-item ${current === 1 ? 'disabled' : ''}"><a class="page-link" href="#" onclick="_novPagina(${current - 1}); return false;"><i class="bi bi-chevron-left"></i></a></li>`;
                    // Páginas numeradas
                    for (let p = Math.max(1, current - 2); p <= Math.min(last, current + 2); p++) {
                        html += `<li class="page-item ${p === current ? 'active' : ''}"><a class="page-link" href="#" onclick="_novPagina(${p}); return false;">${p}</a></li>`;
                    }
                    // Siguiente
                    html += `<li class="page-item ${current === last ? 'disabled' : ''}"><a class="page-link" href="#" onclick="_novPagina(${current + 1}); return false;"><i class="bi bi-chevron-right"></i></a></li>`;
                    // Última
                    html += `<li class="page-item ${current === last ? 'disabled' : ''}"><a class="page-link" href="#" onclick="_novPagina(${last}); return false;"><i class="bi bi-chevron-double-right"></i></a></li>`;
                    html += `</ul></nav>`;
                }

                pager.innerHTML = html;
            }

            window._novPagina = function(p) {
                _novedadesPage = p;
                _fetchNovedades();
                document.getElementById('pills-novedades')?.scrollIntoView({
                    behavior: 'smooth'
                });
            };

            // Abrir modal de resolución individual desde la tabla
            window.abrirModalResolverNovedad = function(shipmentId, dest, orderNumber) {
                const modalEl = document.getElementById('modalResolverNovedad_dashboard');
                if (!modalEl) return;
                document.getElementById('rnov_order_number').textContent = orderNumber || '';
                document.getElementById('rnov_contact_name').value = dest.full_name ?? '';
                document.getElementById('rnov_contact_phone').value = dest.phone_number ?? '';
                document.getElementById('rnov_contact_address').value = '';
                document.getElementById('rnov_solve_description').value = '';
                const inputCity = document.getElementById('rnov_customer_destination_city_code');
                if (inputCity) inputCity.value = dest.city_dane_code ?? dest.code_city ?? dest.zip_code ?? '';
                document.getElementById('rnov_direccion_actual').textContent = dest.address ?? '';
                document.getElementById('rnov_shipment_id').value = shipmentId ?? '';
                document.getElementById('rnov_is_return').value = 'false';
                // Resetear UI
                document.getElementById('secRnovCorreccion').style.display = 'none';
                document.getElementById('secRnovConfirmacion').style.display = 'none';
                
                try {
                    const modalInst = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
                    modalInst.show();
                } catch (e) {
                    if (window.jQuery) $(modalEl).modal('show');
                }
            };

            // Abrir modal de detalle completo de novedad e historial desde la API HL Express
            window.abrirModalDetalleNovedad = function(shipmentId, orderNumber, fallbackDest, providerId) {
                const modalEl = document.getElementById('modalDetalleNovedadHL');
                if (!modalEl) {
                    console.error('Modal #modalDetalleNovedadHL no encontrado en el DOM');
                    return;
                }

                try {
                    const modalInst = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
                    modalInst.show();
                } catch (e) {
                    if (window.jQuery) $(modalEl).modal('show');
                }

                // Resetear UI
                document.getElementById('detNov_order_number').textContent = orderNumber || '-';
                document.getElementById('detNov_loader').classList.remove('d-none');
                document.getElementById('detNov_error').classList.add('d-none');
                document.getElementById('detNov_content').classList.add('d-none');

                const btnResolverDirecto = document.getElementById('detNov_btnResolverDirecto');
                if (btnResolverDirecto) {
                    btnResolverDirecto.onclick = function() {
                        try {
                            const modalInst = bootstrap.Modal.getInstance(modalEl);
                            if (modalInst) modalInst.hide();
                            else if (window.jQuery) $(modalEl).modal('hide');
                        } catch (e) {}
                        window.abrirModalResolverNovedad(shipmentId, window._currentDetalleDest || fallbackDest || {}, orderNumber);
                    };
                }

                if (!shipmentId) {
                    document.getElementById('detNov_loader').classList.add('d-none');
                    document.getElementById('detNov_error_msg').textContent = 'No se encontró el identificador del envío en HL Express.';
                    document.getElementById('detNov_error').classList.remove('d-none');
                    return;
                }

                const provQuery = providerId ? ('?provider_id=' + encodeURIComponent(providerId)) : '';
                fetch(_baseUrl + 'logistica/consultarDetalleEnvioHLExpress/' + encodeURIComponent(shipmentId) + provQuery, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(r => r.json())
                .then(res => {
                    document.getElementById('detNov_loader').classList.add('d-none');
                    if (!res.success) {
                        document.getElementById('detNov_error_msg').textContent = res.message || 'Error al obtener detalle del envío.';
                        document.getElementById('detNov_error').classList.remove('d-none');
                        return;
                    }

                    const data = res.shipment ?? {};
                    const dest = data.shipment_destination ?? fallbackDest ?? {};
                    window._currentDetalleDest = dest;

                    const nov = res.novedad_detalle ?? {};
                    const history = res.history ?? [];

                    // Motivo y Observaciones del último estado
                    document.getElementById('detNov_motivo').textContent = nov.motivo_retorno || 'Sin motivo de devolución especificado';
                    document.getElementById('detNov_observaciones').textContent = nov.observaciones || 'Sin observaciones registradas por el repartidor/operador.';
                    document.getElementById('detNov_fecha').textContent = nov.fecha ? new Date(nov.fecha).toLocaleString('es-PA', { dateStyle: 'medium', timeStyle: 'short' }) : '-';
                    document.getElementById('detNov_estado_badge').textContent = nov.estado_nombre || (res.ultimo_estado?.shipment_status?.name ?? 'Novedad');

                    // Datos del Envío
                    document.getElementById('detNov_tracking').textContent = data.tracking_number || '-';
                    document.getElementById('detNov_destinatario').textContent = dest.full_name || '-';
                    document.getElementById('detNov_telefono').textContent = dest.phone_number || '-';
                    document.getElementById('detNov_direccion').textContent = dest.address || '-';

                    // Historial (shipment_status_history)
                    const timelineEl = document.getElementById('detNov_timeline');
                    document.getElementById('detNov_history_count').textContent = history.length + ' evento(s)';

                    if (history.length === 0) {
                        timelineEl.innerHTML = '<p class="text-muted small text-center my-3"><i class="bi bi-clock me-1"></i>No hay historial de estados registrado.</p>';
                    } else {
                        let tHtml = '<div class="timeline-hl">';
                        history.forEach((h, index) => {
                            const isLast = (index === history.length - 1);
                            const stName = h.shipment_status?.name ?? ('Estado #' + (h.shipment_status_id ?? '-'));
                            const hFecha = h.created_at ? new Date(h.created_at).toLocaleString('es-PA', { dateStyle: 'short', timeStyle: 'short' }) : '-';
                            const dotCls = isLast ? 'novedad' : ([4].includes(h.shipment_status_id) ? 'entregado' : '');
                            const reasonHtml = h.shipment_return_reason?.name ? `<div class="text-danger small fw-bold mt-1"><i class="bi bi-tag-fill me-1"></i>Motivo: ${escH(h.shipment_return_reason.name)}</div>` : '';
                            const obsHtml = h.observations ? `<div class="small text-muted bg-white p-2 rounded mt-1 border"><i class="bi bi-chat-left-text me-1"></i>${escH(h.observations)}</div>` : '';

                            tHtml += `
                                <div class="timeline-hl-item">
                                    <div class="timeline-hl-dot ${dotCls}"></div>
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                                        <strong class="${isLast ? 'text-danger' : 'text-dark'}">${escH(stName)}</strong>
                                        <small class="text-muted">${hFecha}</small>
                                    </div>
                                    ${reasonHtml}
                                    ${obsHtml}
                                </div>
                            `;
                        });
                        tHtml += '</div>';
                        timelineEl.innerHTML = tHtml;
                    }

                    document.getElementById('detNov_content').classList.remove('d-none');
                })
                .catch(err => {
                    document.getElementById('detNov_loader').classList.add('d-none');
                    document.getElementById('detNov_error_msg').textContent = 'Error de red: ' + err.message;
                    document.getElementById('detNov_error').classList.remove('d-none');
                });
            };

            function escH(str) {
                return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }

        })();
    </script>

    <!-- Tab pane novedades (insertado fuera del main tab-content para evitar romper layout) -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Insertar el tab pane dentro del contenedor correcto
            const tabContent = document.getElementById('pills-tabContent');
            if (!tabContent) return;
            const pane = document.createElement('div');
            pane.className = 'tab-pane fade <?= $paneNovedades ?>';
            pane.id = 'pills-novedades';
            pane.setAttribute('role', 'tabpanel');
            pane.innerHTML = `
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white border-bottom py-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill text-warning fs-5"></i>
                    <span class="fw-bold text-dark">Novedades HL Express</span>
                    <span class="badge rounded-pill text-dark" id="badgeNovedadesPaneCount" style="background:#ff8d33;">...</span>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="<?= RUTA_URL ?>logistica/exportarNovedadesExcel"
                       class="btn btn-success btn-sm"
                       title="Descargar Excel con todas las novedades pendientes">
                        <i class="bi bi-file-earmark-excel me-1"></i>Descargar Excel
                    </a>
                    <button type="button" class="btn btn-outline-primary btn-sm"
                            data-bs-toggle="modal" data-bs-target="#modalResolverMasivoNovedades"
                            title="Subir Excel completado para resolver masivamente">
                        <i class="bi bi-upload me-1"></i>Resolver Masivo (Excel)
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm"
                            onclick="cargarNovedadesTab(true)" title="Refrescar">
                        <i class="bi bi-arrow-clockwise"></i>
                    </button>
                </div>
            </div>
            <!-- Filtros -->
            <div class="card-body border-bottom bg-light py-2">
                <div class="row g-2 align-items-end">
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Estado resolución</label>
                        <select id="filtNovIsSolved" class="form-select form-select-sm">
                            <option value="No" selected>Pendientes</option>
                            <option value="Yes">Resueltas</option>
                            <option value="Yes_Applied">Aplicadas</option>
                            <option value="">Todas</option>
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Tipo de Novedad</label>
                        <select id="filtNovStatusId" class="form-select form-select-sm">
                            <option value="">Todos los tipos</option>
                            <option value="5">Novedad</option>
                            <option value="17">Novedad – En bodega</option>
                            <option value="4">No entregado</option>
                            <option value="7">Devuelto</option>
                            <option value="6">Cancelado</option>
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Número de Orden</label>
                        <input type="text" id="filtNovOrden" class="form-control form-control-sm" placeholder="Ej. ORD-001">
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Guía (Tracking)</label>
                        <input type="text" id="filtNovTracking" class="form-control form-control-sm" placeholder="WPA...">
                    </div>
                    <div class="col-sm-4 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Desde</label>
                        <input type="date" id="filtNovDesde" class="form-control form-control-sm">
                    </div>
                    <div class="col-sm-4 col-md-1">
                        <label class="form-label small fw-semibold mb-1">Hasta</label>
                        <input type="date" id="filtNovHasta" class="form-control form-control-sm">
                    </div>
                    <div class="col-sm-4 col-md-auto">
                        <button id="btnFiltrarNovedades" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-search me-1"></i>Filtrar
                        </button>
                    </div>
                    <div class="col-sm-4 col-md-auto">
                        <button type="button" class="btn btn-outline-secondary btn-sm w-100" id="btnLimpiarNovedades">
                            <i class="bi bi-x-circle me-1"></i>Limpiar
                        </button>
                    </div>
                </div>
            </div>
            <!-- Banner demo (oculto por defecto) -->
            <div id="novedadesDemoBanner" class="d-none alert alert-warning border-0 py-2 px-3 m-3 rounded-2 small">
            </div>
            <!-- Loader -->
            <div id="novedadesLoader" class="text-center py-4">
                <div class="spinner-border text-warning" style="width:2rem;height:2rem;"></div>
                <p class="mt-2 text-muted small">Consultando novedades en HL Express...</p>
            </div>
            <!-- Tabla -->
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" style="min-width:700px;">
                    <thead class="table-dark">
                        <tr>
                            <th class="small">Orden</th>
                            <th class="small">Destinatario</th>
                            <th class="small">Dirección</th>
                            <th class="small">Tipo Novedad</th>
                            <th class="small">Estado</th>
                            <th class="small">Fecha</th>
                            <th class="small">Acción</th>
                        </tr>
                    </thead>
                    <tbody id="tabNovedadesBody"></tbody>
                </table>
            </div>
            <!-- Paginador -->
            <div class="card-footer bg-white d-flex align-items-center justify-content-end gap-3 flex-wrap" id="novedadesPager"></div>
        </div>
    `;
            tabContent.appendChild(pane);

            // Pre-rellenar inputs: Desde = 1° del mes, Hasta = hoy
            const _todayStr = (function() {
                const d = new Date();
                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            })();
            const _firstDayStr = (function() {
                const d = new Date();
                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-01';
            })();
            const _elDesde = document.getElementById('filtNovDesde');
            const _elHasta = document.getElementById('filtNovHasta');
            if (_elDesde) _elDesde.value = _firstDayStr;
            if (_elHasta) _elHasta.value = _todayStr;

            // Adjuntar listeners AHORA que el pane ya existe en el DOM
            // (Las funciones llamadas están expuestas globalmente desde el IIFE)
            document.getElementById('btnFiltrarNovedades')
                ?.addEventListener('click', () => window.aplicarFiltrosNovedades());

            document.getElementById('btnLimpiarNovedades')
                ?.addEventListener('click', () => window.limpiarFiltrosNovedades());

            // Si ya estaba activa la tab, cargar los datos
            <?php if ($activeTab === 'novedades'): ?>
                cargarNovedadesTab();
            <?php endif; ?>
        });
    </script>

    <!-- ════════════════════════════════════════════════════════════════════
     TAB: ENVÍOS HL EXPRESS (/shipments/filtered)
    ════════════════════════════════════════════════════════════════════ -->
    <style>
        .envio-row:hover { background: #f0f4ff !important; }
        #tabEnviosBody td { vertical-align: middle; }
        .badge-envio-entregado   { background:#0B4EA2; color:#fff; }
        .badge-envio-en-ruta     { background:#0B4EA2; color:#fff; }
        .badge-envio-bodega      { background:#6c757d; color:#fff; }
        .badge-envio-novedad     { background:#ff8d33; color:#fff; }
        .badge-envio-cancelado   { background:#dc3545; color:#fff; }
        .badge-envio-devolucion  { background:#061C4C; color:#fff; }
        .badge-envio-default     { background:#adb5bd; color:#000; }
    </style>

    <script>
        // ── Tab Envíos HL Express ──────────────────────────────────────────────
        (function() {

            let _enviosLoaded = false;
            let _enviosPage   = 1;

            function _primerDiaMesE() {
                const d = new Date();
                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2,'0') + '-01';
            }
            function _hoyE() {
                const d = new Date();
                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
            }

            let _enviosFilters = {
                start_date: _primerDiaMesE() + ' 00:00:00',
                end_date:   _hoyE()          + ' 23:59:59',
            };

            const _baseUrl = '<?= RUTA_URL ?>';

            // Mapa de estados HL Express
            const _hlStatusMap = {
                1:'Guía Generada', 2:'Bodega Origen', 3:'En Ruta', 4:'Entregado',
                5:'Novedad', 6:'Cancelado', 8:'En Camino', 9:'Devolución Proveedor',
                10:'Recolección', 11:'Recogido Transportadora', 12:'En Tránsito',
                13:'Bodega Destino', 14:'Siniestro', 15:'Incautado',
                16:'En Proceso Devolución', 17:'Novedad (En bodega)',
                18:'Recibido Punto Venta', 19:'Tránsito Dev. Proveedor',
                20:'Novedad Devolución', 21:'Devolución en Bodega',
                22:'Devolución en Ruta', 23:'Guía Indemnizada', 25:'Abandono',
            };

            function _statusBadge(id) {
                const name = _hlStatusMap[id] ?? ('Estado #' + id);
                let cls = 'badge-envio-default';
                if ([4].includes(id))           cls = 'badge-envio-entregado';
                else if ([3,8,12].includes(id)) cls = 'badge-envio-en-ruta';
                else if ([2,13,18].includes(id))cls = 'badge-envio-bodega';
                else if ([5,17,19,20].includes(id)) cls = 'badge-envio-novedad';
                else if ([6,14,15,25].includes(id)) cls = 'badge-envio-cancelado';
                else if ([9,16,21,22,23].includes(id)) cls = 'badge-envio-devolucion';
                return `<span class="badge ${cls} small">${escE(name)}</span>`;
            }

            window.cargarEnviosTab = function(resetPage) {
                if (resetPage) { _enviosPage = 1; _enviosLoaded = false; }
                if (_enviosLoaded && !resetPage) return;
                _fetchEnvios();
            };

            window.aplicarFiltrosEnvios = function() {
                _enviosFilters = {
                    status_id:       document.getElementById('filtEnvStatusId')?.value ?? '',
                    tracking_number: (document.getElementById('filtEnvTracking')?.value ?? '').trim(),
                    order_number:    (document.getElementById('filtEnvOrden')?.value ?? '').trim(),
                    start_date:      document.getElementById('filtEnvDesde')?.value
                                        ? document.getElementById('filtEnvDesde').value + ' 00:00:00' : '',
                    end_date:        document.getElementById('filtEnvHasta')?.value
                                        ? document.getElementById('filtEnvHasta').value + ' 23:59:59' : '',
                };
                _enviosPage = 1;
                _fetchEnvios();
            };

            window.limpiarFiltrosEnvios = function() {
                const desde = document.getElementById('filtEnvDesde');
                const hasta = document.getElementById('filtEnvHasta');
                if (desde) desde.value = _primerDiaMesE();
                if (hasta) hasta.value = _hoyE();
                ['filtEnvStatusId','filtEnvTracking','filtEnvOrden'].forEach(id => {
                    const el = document.getElementById(id); if (el) el.value = '';
                });
                _enviosFilters = {
                    start_date: _primerDiaMesE() + ' 00:00:00',
                    end_date:   _hoyE()          + ' 23:59:59',
                };
                _enviosPage = 1;
                _fetchEnvios();
            };

            document.addEventListener('DOMContentLoaded', function() {
                if (new URLSearchParams(window.location.search).get('tab') === 'envios') _fetchEnvios();
            });

            function _fetchEnvios() {
                const tbody  = document.getElementById('tabEnviosBody');
                const loader = document.getElementById('enviosLoader');
                const pager  = document.getElementById('enviosPager');
                if (!tbody) return;

                tbody.innerHTML = '';
                if (loader) loader.classList.remove('d-none');
                if (pager)  pager.innerHTML  = '';

                const params = new URLSearchParams();
                params.set('page',  _enviosPage);
                params.set('limit', 20);
                Object.entries(_enviosFilters).forEach(([k,v]) => { if (v) params.set(k, v); });

                fetch(_baseUrl + 'logistica/listarEnviosHLExpress?' + params.toString(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(r => r.json())
                .then(res => {
                    if (loader) loader.classList.add('d-none');
                    _enviosLoaded = true;

                    // Actualizar badge
                    const b1 = document.getElementById('badgeEnviosCount');
                    const b2 = document.getElementById('badgeEnviosPaneCount');
                    if (b1) b1.textContent = res.total ?? 0;
                    if (b2) b2.textContent = res.total ?? 0;

                    if (!res.success) {
                        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle me-2"></i>${escE(res.message || 'Error al cargar envíos')}</td></tr>`;
                        return;
                    }

                    const data = res.data ?? [];
                    if (data.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-5"><i class="bi bi-box-seam fs-2 d-block mb-2 text-primary"></i>Sin envíos en este rango de fechas.</td></tr>';
                        return;
                    }

                    const hlBaseUrl = 'https://shippmentapi.hlexpresspanama.com/';

                    data.forEach(s => {
                        const dest  = s.shipment_destination ?? {};
                        const fecha = s.created_at ? new Date(s.created_at).toLocaleDateString('es-PA',{day:'2-digit',month:'2-digit',year:'numeric'}) : '-';
                        const pdfUrl = s.guide_link ? (s.guide_link.startsWith('http') ? s.guide_link : hlBaseUrl + s.guide_link.replace(/^\//, '')) : null;
                        const tracking = s.tracking_number ?? s.order_number ?? '-';
                        const providerId = s._provider_id ?? '';
                        const trackingHtml = pdfUrl
                            ? `<button type="button" class="btn btn-link p-0 fw-semibold text-primary text-decoration-none" onclick="window.abrirGuiaPDF('${escE(pdfUrl)}','${escE(tracking)}','${escE(providerId)}')"><i class="bi bi-file-earmark-pdf-fill text-danger me-1"></i>${escE(tracking)}</button>`
                            : `<span class="fw-semibold">${escE(tracking)}</span>`;

                        const cod = s.is_cod ? `<span class="badge bg-success-subtle text-success small">$${Number(s.total_cod||0).toLocaleString()}</span>` : '<span class="text-muted small">—</span>';
                        const precio = `<small>$${Number(s.shipment_price||0).toLocaleString()}</small>`;

                        const tr = document.createElement('tr');
                        tr.className = 'envio-row';
                        tr.innerHTML = `
                            <td class="small">${trackingHtml}</td>
                            <td class="small fw-semibold">${escE(s.order_number ?? '-')}</td>
                            <td class="small">${escE(dest.full_name ?? '-')}<br><span class="text-muted">${escE(dest.phone_number ?? '')}</span></td>
                            <td class="small">${escE(dest.address ?? '-')}</td>
                            <td>${_statusBadge(s.shipment_status_id ?? 0)}</td>
                            <td>${cod}</td>
                            <td>${precio}</td>
                            <td class="small text-muted">${fecha}</td>
                        `;
                        tbody.appendChild(tr);
                    });

                    _renderEnviosPager(res.current_page, res.last_page, res.total);
                })
                .catch(err => {
                    if (loader) loader.classList.add('d-none');
                    if (tbody) tbody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">Error de red: ${escE(err.message)}</td></tr>`;
                });
            }

            function _renderEnviosPager(current, last, total) {
                const pager = document.getElementById('enviosPager');
                if (!pager) return;
                let html = `<small class="text-muted me-3"><i class="bi bi-box-seam text-primary me-1"></i><strong>${total}</strong> envío(s) encontrado(s)</small>`;
                if (last > 1) {
                    html += `<nav><ul class="pagination pagination-sm mb-0">`;
                    html += `<li class="page-item ${current===1?'disabled':''}"><a class="page-link" href="#" onclick="_envPagina(1);return false;"><i class="bi bi-chevron-double-left"></i></a></li>`;
                    html += `<li class="page-item ${current===1?'disabled':''}"><a class="page-link" href="#" onclick="_envPagina(${current-1});return false;"><i class="bi bi-chevron-left"></i></a></li>`;
                    for (let p=Math.max(1,current-2); p<=Math.min(last,current+2); p++) {
                        html += `<li class="page-item ${p===current?'active':''}"><a class="page-link" href="#" onclick="_envPagina(${p});return false;">${p}</a></li>`;
                    }
                    html += `<li class="page-item ${current===last?'disabled':''}"><a class="page-link" href="#" onclick="_envPagina(${current+1});return false;"><i class="bi bi-chevron-right"></i></a></li>`;
                    html += `<li class="page-item ${current===last?'disabled':''}"><a class="page-link" href="#" onclick="_envPagina(${last});return false;"><i class="bi bi-chevron-double-right"></i></a></li>`;
                    html += `</ul></nav>`;
                }
                pager.innerHTML = html;
            }

            window._envPagina = function(p) {
                _enviosPage = p;
                _fetchEnvios();
                document.getElementById('pills-envios')?.scrollIntoView({behavior:'smooth'});
            };

            window.descargarEnviosExcel = function() {
                const params = new URLSearchParams();
                Object.entries(_enviosFilters).forEach(([k, v]) => { if (v) params.set(k, v); });
                window.location.href = _baseUrl + 'logistica/exportarEnviosExcel?' + params.toString();
            };

            function escE(str) {
                return String(str ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            }

        })();
    </script>

    <script>
        // ── Insertar pane #pills-envios en el DOM ─────────────────────────────
        document.addEventListener('DOMContentLoaded', function() {
            const tabContent = document.getElementById('pills-tabContent');
            if (!tabContent) return;

            const pane = document.createElement('div');
            pane.className = 'tab-pane fade <?= ($activeTab === "envios") ? "show active" : "" ?>';
            pane.id = 'pills-envios';
            pane.setAttribute('role', 'tabpanel');
            pane.innerHTML = `
        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white border-bottom py-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-box-seam text-primary fs-5"></i>
                    <span class="fw-bold text-dark">Envíos HL Express</span>
                    <span class="badge rounded-pill bg-primary text-white" id="badgeEnviosPaneCount">...</span>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-success btn-sm" onclick="window.descargarEnviosExcel()" title="Descargar Excel con los filtros actuales">
                        <i class="bi bi-file-earmark-excel-fill me-1"></i>Excel
                    </button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="cargarEnviosTab(true)" title="Refrescar">
                        <i class="bi bi-arrow-clockwise"></i>
                    </button>
                </div>
            </div>
            <!-- Filtros -->
            <div class="card-body border-bottom bg-light py-2">
                <div class="row g-2 align-items-end">
                    <div class="col-sm-6 col-md-3">
                        <label class="form-label small fw-semibold mb-1">Estado</label>
                        <select id="filtEnvStatusId" class="form-select form-select-sm">
                            <option value="">Todos los estados</option>
                            <option value="1">Guía Generada</option>
                            <option value="2">Bodega Origen</option>
                            <option value="3">En Ruta</option>
                            <option value="4">Entregado</option>
                            <option value="5">Novedad</option>
                            <option value="6">Cancelado</option>
                            <option value="8">En Camino</option>
                            <option value="9">Devolución Proveedor</option>
                            <option value="10">Recolección</option>
                            <option value="11">Recogido Transportadora</option>
                            <option value="12">En Tránsito</option>
                            <option value="13">Bodega Destino</option>
                            <option value="14">Siniestro</option>
                            <option value="15">Incautado</option>
                            <option value="16">En Proceso de Devolución</option>
                            <option value="17">Novedad (En bodega)</option>
                            <option value="18">Recibido Punto de Venta</option>
                            <option value="19">Tránsito a Dev. Proveedor</option>
                            <option value="20">Novedad Devolución</option>
                            <option value="21">Devolución en Bodega</option>
                            <option value="22">Devolución en Ruta</option>
                            <option value="23">Guía Indemnizada</option>
                            <option value="25">Abandono</option>
                        </select>
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Tracking</label>
                        <input type="text" id="filtEnvTracking" class="form-control form-control-sm" placeholder="WPA... / WCO...">
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Número de Orden</label>
                        <input type="text" id="filtEnvOrden" class="form-control form-control-sm" placeholder="Ej. ORD-001">
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Desde</label>
                        <input type="date" id="filtEnvDesde" class="form-control form-control-sm">
                    </div>
                    <div class="col-sm-6 col-md-2">
                        <label class="form-label small fw-semibold mb-1">Hasta</label>
                        <input type="date" id="filtEnvHasta" class="form-control form-control-sm">
                    </div>
                    <div class="col-sm-6 col-md-auto">
                        <button id="btnFiltrarEnvios" class="btn btn-primary btn-sm w-100">
                            <i class="bi bi-search me-1"></i>Filtrar
                        </button>
                    </div>
                    <div class="col-sm-6 col-md-auto">
                        <button type="button" id="btnLimpiarEnvios" class="btn btn-outline-secondary btn-sm w-100">
                            <i class="bi bi-x-circle me-1"></i>Limpiar
                        </button>
                    </div>
                </div>
            </div>
            <!-- Loader -->
            <div id="enviosLoader" class="text-center py-4">
                <div class="spinner-border text-primary" style="width:2rem;height:2rem;"></div>
                <p class="mt-2 text-muted small">Consultando envíos en HL Express...</p>
            </div>
            <!-- Tabla -->
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" style="min-width:800px;">
                    <thead class="table-dark">
                        <tr>
                            <th class="small">Tracking / Guía</th>
                            <th class="small">Orden</th>
                            <th class="small">Destinatario</th>
                            <th class="small">Dirección</th>
                            <th class="small">Estado</th>
                            <th class="small">COD</th>
                            <th class="small">Precio</th>
                            <th class="small">Fecha</th>
                        </tr>
                    </thead>
                    <tbody id="tabEnviosBody"></tbody>
                </table>
            </div>
            <!-- Paginador -->
            <div class="card-footer bg-white d-flex align-items-center justify-content-end gap-3 flex-wrap" id="enviosPager"></div>
        </div>

        <!-- Modal Guía PDF -->
        <div class="modal fade" id="modalGuiaPDF" tabindex="-1" aria-labelledby="modalGuiaPDFLabel" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-centered">
                <div class="modal-content border-0 shadow">
                    <div class="modal-header bg-dark text-white py-2">
                        <h6 class="modal-title mb-0" id="modalGuiaPDFLabel">
                            <i class="bi bi-file-earmark-pdf-fill text-danger me-2"></i>
                            <span id="modalGuiaPDFTracking">Guía</span>
                        </h6>
                        <div class="d-flex gap-2 ms-auto">
                            <a id="modalGuiaPDFLink" href="#" target="_blank" class="btn btn-outline-light btn-sm">
                                <i class="bi bi-box-arrow-up-right me-1"></i>Abrir en nueva pestaña
                            </a>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                    </div>
                    <div class="modal-body p-0" style="height:82vh;">
                        <iframe id="modalGuiaPDFFrame" src="" style="width:100%;height:100%;border:none;" allowfullscreen></iframe>
                    </div>
                </div>
            </div>
        </div>
    `;
            tabContent.appendChild(pane);

            // Función global para abrir el modal del PDF
            window.abrirGuiaPDF = function(url, tracking, providerId) {
                document.getElementById('modalGuiaPDFTracking').textContent = tracking || 'Guía';
                // Usamos el proxy seguro de nuestro backend para evitar bloqueo de X-Frame-Options y CORS
                let proxyUrl = '<?= RUTA_URL ?>logistica/proxyGuiaPDF?url=' + encodeURIComponent(url);
                if (tracking) proxyUrl += '&tracking=' + encodeURIComponent(tracking);
                if (providerId) proxyUrl += '&provider_id=' + encodeURIComponent(providerId);
                document.getElementById('modalGuiaPDFLink').href = proxyUrl;
                document.getElementById('modalGuiaPDFFrame').src = proxyUrl;
                const modal = new bootstrap.Modal(document.getElementById('modalGuiaPDF'));
                modal.show();
                // Limpiar iframe al cerrar para no dejar carga activa
                document.getElementById('modalGuiaPDF').addEventListener('hidden.bs.modal', function onHide() {
                    document.getElementById('modalGuiaPDFFrame').src = '';
                    this.removeEventListener('hidden.bs.modal', onHide);
                });
            };

            // Pre-rellenar fechas inline (sin depender del IIFE)
            const _todayE = (function() {
                const d = new Date();
                return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
            })();
            const _firstE = (function() {
                const d = new Date();
                return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-01';
            })();
            const eDesde = document.getElementById('filtEnvDesde');
            const eHasta = document.getElementById('filtEnvHasta');
            if (eDesde) eDesde.value = _firstE;
            if (eHasta) eHasta.value = _todayE;

            // Listeners (funciones expuestas por el IIFE)
            document.getElementById('btnFiltrarEnvios')
                ?.addEventListener('click', () => window.aplicarFiltrosEnvios());
            document.getElementById('btnLimpiarEnvios')
                ?.addEventListener('click', () => window.limpiarFiltrosEnvios());

            // Auto-carga si el tab ya está activo
            <?php if ($activeTab === 'envios'): ?>
                cargarEnviosTab();
            <?php endif; ?>
        });
    </script>

    <!-- ───────────────────────────────────────────────────────────────────
     MODAL: Resolver Novedad Individual (desde dashboard)
─────────────────────────────────────────────────────────────────── -->
    <div class="modal fade" id="modalResolverNovedad_dashboard" tabindex="-1" aria-labelledby="rnovLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content border-0 shadow position-relative">
                <form id="formRnovDashboard" method="POST">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title" id="rnovLabel">
                            <i class="bi bi-patch-exclamation-fill text-warning me-2"></i>
                            Resolver Novedad — Orden <span id="rnov_order_number"></span>
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body position-relative" style="min-height:220px;">
                        <input type="hidden" id="rnov_shipment_id" name="shipment_id">
                        <input type="hidden" id="rnov_is_return" name="is_return" value="false">

                        <div class="card bg-light border-0 mb-3 text-center">
                            <div class="card-body p-3">
                                <p class="fw-bold mb-3 text-dark" style="line-height:1.4;">
                                    Si ya validó la información con el cliente, ¿quiere que volvamos a ofrecer el pedido? de lo contrario, será devuelto al remitente
                                </p>
                                <div class="d-flex justify-content-center gap-3">
                                    <button type="button" class="btn btn-success px-4 fw-bold" id="btnRnovYes">
                                        <i class="bi bi-check2"></i> Yes
                                    </button>
                                    <button type="button" class="btn btn-danger px-4 fw-bold" id="btnRnovNo">
                                        <i class="bi bi-exclamation-triangle"></i> NO
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Formulario corrección -->
                        <div id="secRnovCorreccion" style="display:none;">
                            <div class="mb-2">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1">Solución</label>
                                <input type="text" id="rnov_solve_description" name="solve_description" class="form-control form-control-sm" placeholder="Descripción de la solución" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1">Nombre</label>
                                <input type="text" id="rnov_contact_name" name="contact_name" class="form-control form-control-sm" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1">Celular</label>
                                <input type="text" id="rnov_contact_phone" name="contact_phone" class="form-control form-control-sm" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold text-primary text-uppercase mb-1">Direccion</label>
                                <div class="p-2 bg-light border rounded text-muted small mb-1" id="rnov_direccion_actual"></div>
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1">Specify Address</label>
                                <input type="text" id="rnov_contact_address" name="contact_address" class="form-control form-control-sm" placeholder="Nueva dirección de entrega" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small fw-bold text-secondary text-uppercase mb-1">Código de Ciudad / City Code <span class="text-muted fw-normal font-monospace" style="font-size:0.75rem;">(Opcional)</span></label>
                                <input type="text" id="rnov_customer_destination_city_code" name="customer_destination_city_code" class="form-control form-control-sm" placeholder="Ej: 100075918 (dejar vacío si no cambia)">
                            </div>
                            <div class="text-end mt-3">
                                <button type="button" class="btn btn-sm btn-secondary me-2" data-bs-dismiss="modal">Cancelar</button>
                                <button type="submit" class="btn btn-sm btn-dark" id="btnRnovSubmit">
                                    <i class="bi bi-check-circle me-1 text-success"></i>Enviar Solución
                                </button>
                            </div>
                        </div>

                        <!-- Confirmación retorno — réplica del flujo HL Express -->
                        <div id="secRnovConfirmacion"
                             class="position-absolute top-0 start-0 w-100 h-100 bg-white align-items-center justify-content-center"
                             style="display:none; z-index:1050; border-radius:.3rem;">
                            <div class="w-100 px-3">
                                <!-- Título idéntico a HL Express -->
                                <div class="text-center fw-bold mb-3" style="font-size:1.05rem; color:#333;">
                                    Reprogramar entrega
                                </div>
                                <!-- Figura de pregunta -->
                                <div class="text-center mb-3">
                                    <span style="font-size:4rem; line-height:1;">🤔</span>
                                </div>
                                <!-- Texto de confirmación (igual a HL Express, traducido) -->
                                <p class="text-center text-secondary mb-4" style="line-height:1.5; font-size:.93rem;">
                                    El pedido será devuelto al remitente, ¿está seguro de que desea devolverlo al remitente?
                                </p>
                                <!-- Botones: Yes (naranja lleno) | No (naranja contorno) — mismo estilo HL Express -->
                                <div class="d-flex gap-2">
                                    <button type="button" id="btnRnovConfirmSi"
                                            class="btn fw-bold py-2 flex-fill text-white"
                                            style="background:#ff8d33; border-color:#ff8d33;">
                                        Yes
                                    </button>
                                    <button type="button" id="btnRnovConfirmNo"
                                            class="btn fw-bold py-2 flex-fill"
                                            style="color:#ff8d33; border-color:#ff8d33; background:transparent; border:2px solid #ff8d33;">
                                        No
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ───────────────────────────────────────────────────────────────────
     MODAL: Resolver Novedades Masivo (Excel)
─────────────────────────────────────────────────────────────────── -->
    <div class="modal fade" id="modalResolverMasivoNovedades" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="bi bi-upload me-2"></i>Resolver Novedades Masivo</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info small py-2 mb-3">
                        <i class="bi bi-info-circle-fill me-1"></i>
                        <strong>Instrucciones:</strong> Descargue el Excel de novedades, complete las columnas
                        <code>accion</code> (<code>reintentar</code> o <code>devolver</code>),
                        <code>nueva_solucion</code>, <code>nuevo_nombre</code>, <code>nuevo_telefono</code>,
                        <code>nueva_direccion</code> y <code>nuevo_code_city</code>, luego súbalo aquí.
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Archivo Excel</label>
                        <input type="file" class="form-control" id="inputNovedadesMasivoFile"
                            accept=".xlsx,.xls,.csv">
                    </div>
                    <div id="rnovMasivoResultado" class="d-none"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                    <button type="button" class="btn btn-primary" id="btnProcesarNovedadesMasivo">
                        <i class="bi bi-gear-fill me-1"></i>Procesar
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ───────────────────────────────────────────────────────────────────
     MODAL: Detalle de Novedad e Historial HL Express
─────────────────────────────────────────────────────────────────── -->
    <div class="modal fade" id="modalDetalleNovedadHL" tabindex="-1" aria-labelledby="detNovLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title" id="detNovLabel">
                        <i class="bi bi-info-circle-fill text-info me-2"></i>
                        Detalle de Novedad — Orden <span id="detNov_order_number" class="text-warning"></span>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <!-- Loader -->
                    <div id="detNov_loader" class="text-center py-5">
                        <div class="spinner-border text-primary" role="status"></div>
                        <p class="mt-2 text-muted small">Consultando historial en HL Express...</p>
                    </div>

                    <!-- Error -->
                    <div id="detNov_error" class="alert alert-danger d-none py-3 text-center">
                        <i class="bi bi-exclamation-octagon-fill me-2"></i>
                        <span id="detNov_error_msg">Error al cargar la novedad.</span>
                    </div>

                    <!-- Contenido -->
                    <div id="detNov_content" class="d-none">
                        <!-- Alerta principal del estado actual / motivo -->
                        <div class="card border-warning border-2 bg-light mb-3">
                            <div class="card-body p-3">
                                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                    <span class="badge bg-danger fs-6 px-3 py-1" id="detNov_estado_badge">Novedad</span>
                                    <small class="text-muted"><i class="bi bi-clock me-1"></i><span id="detNov_fecha">-</span></small>
                                </div>
                                <h6 class="text-dark fw-bold mb-1">
                                    <i class="bi bi-tag-fill text-danger me-1"></i>
                                    Motivo: <span id="detNov_motivo" class="text-danger"></span>
                                </h6>
                                <div class="bg-white border rounded p-2 mt-2">
                                    <strong class="text-secondary small d-block mb-1"><i class="bi bi-chat-left-quote me-1"></i>Observaciones del Repartidor:</strong>
                                    <p class="mb-0 small text-dark" id="detNov_observaciones" style="white-space: pre-wrap;"></p>
                                </div>
                            </div>
                        </div>

                        <!-- Resumen del Envío y Destinatario -->
                        <div class="card border-0 bg-white shadow-sm mb-3">
                            <div class="card-body p-3">
                                <h6 class="text-uppercase text-secondary fw-bold small mb-2"><i class="bi bi-person-lines-fill me-1"></i>Datos de Entrega</h6>
                                <div class="row g-2 small">
                                    <div class="col-sm-6">
                                        <span class="text-muted d-block">Guía / Tracking:</span>
                                        <strong id="detNov_tracking" class="text-dark"></strong>
                                    </div>
                                    <div class="col-sm-6">
                                        <span class="text-muted d-block">Destinatario:</span>
                                        <strong id="detNov_destinatario" class="text-dark"></strong>
                                    </div>
                                    <div class="col-sm-6">
                                        <span class="text-muted d-block">Teléfono:</span>
                                        <span id="detNov_telefono" class="text-dark"></span>
                                    </div>
                                    <div class="col-sm-6">
                                        <span class="text-muted d-block">Dirección de Entrega:</span>
                                        <span id="detNov_direccion" class="text-dark"></span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Historial de Estados (Timeline) -->
                        <div class="card border-0 bg-light shadow-sm">
                            <div class="card-body p-3">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="text-uppercase text-secondary fw-bold small mb-0"><i class="bi bi-clock-history me-1"></i>Historial de Eventos</h6>
                                    <span class="badge bg-secondary" id="detNov_history_count">0 eventos</span>
                                </div>
                                <div id="detNov_timeline" class="py-2" style="max-height: 280px; overflow-y: auto;"></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                    <button type="button" class="btn btn-warning btn-sm fw-bold" id="detNov_btnResolverDirecto">
                        <i class="bi bi-tools me-1"></i>Resolver esta Novedad
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function() {
            // ── Modal Resolver Individual (dashboard) ──────────────────────────
            const modalRnov = document.getElementById('modalResolverNovedad_dashboard');
            const formRnov = document.getElementById('formRnovDashboard');
            const btnYes = document.getElementById('btnRnovYes');
            const btnNo = document.getElementById('btnRnovNo');
            const secCorreccion = document.getElementById('secRnovCorreccion');
            const secConfirmacion = document.getElementById('secRnovConfirmacion');
            const inputIsReturn = document.getElementById('rnov_is_return');
            const btnConfirmSi = document.getElementById('btnRnovConfirmSi');
            const btnConfirmNo = document.getElementById('btnRnovConfirmNo');
            const btnSubmit = document.getElementById('btnRnovSubmit');
            const _baseUrl = '<?= RUTA_URL ?>';

            function resetRnovUI() {
                if (secCorreccion) secCorreccion.style.display = 'none';
                if (secConfirmacion) secConfirmacion.style.display = 'none';
                const inputs = secCorreccion?.querySelectorAll('input, textarea') ?? [];
                inputs.forEach(i => {
                    i.required = false;
                    i.disabled = true;
                });
            }

            if (btnYes) {
                btnYes.addEventListener('click', function() {
                    inputIsReturn.value = 'false';
                    secCorreccion.style.display = 'block';
                    secConfirmacion.style.display = 'none';
                    const inputs = secCorreccion.querySelectorAll('input[required], textarea[required], input, textarea');
                    inputs.forEach(i => {
                        i.required = true;
                        i.disabled = false;
                    });
                    secCorreccion.querySelector('input')?.focus();
                });
            }

            if (btnNo) {
                btnNo.addEventListener('click', function() {
                    secConfirmacion.style.display = 'flex';
                    const inputs = secCorreccion?.querySelectorAll('input, textarea') ?? [];
                    inputs.forEach(i => {
                        i.required = false;
                        i.disabled = true;
                    });
                });
            }

            if (btnConfirmSi) {
                btnConfirmSi.addEventListener('click', function() {
                    inputIsReturn.value = 'true';
                    btnConfirmSi.disabled = true;
                    btnConfirmSi.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Procesando...';
                    _submitRnovForm();
                });
            }

            if (btnConfirmNo) {
                btnConfirmNo.addEventListener('click', function() {
                    secConfirmacion.style.display = 'none';
                });
            }

            if (formRnov) {
                formRnov.addEventListener('submit', function(e) {
                    e.preventDefault();
                    if (btnSubmit) {
                        btnSubmit.disabled = true;
                        btnSubmit.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Enviando...';
                    }
                    _submitRnovForm();
                });
            }

            function _submitRnovForm() {
                // Buscar el pedido por order_number para construir la URL del endpoint
                const orderNumber = document.getElementById('rnov_order_number')?.textContent.trim();
                const formData = new FormData(formRnov);
                const isReturn = document.getElementById('rnov_is_return')?.value === 'true';

                // ── MODO DEMO: no llamar a la API real ──────────────────────
                if (window._isDemoMode) {
                    const bsMod = bootstrap.Modal.getInstance(modalRnov);
                    if (bsMod) bsMod.hide();
                    const accion = isReturn ? 'devolución' : 'reintento de entrega';
                    Swal?.fire({
                        icon: 'success',
                        title: '✅ Demo: Novedad Resuelta',
                        html: `<p class="mb-1">La novedad del pedido <strong>${escH(orderNumber)}</strong> fue marcada como resuelta.</p>
                               <p class="text-muted small mb-0">Acción: <strong>${accion}</strong> (simulación — no se llamó a la API real de HL Express).</p>`,
                        confirmButtonColor: '#0B4EA2',
                        confirmButtonText: 'Entendido'
                    }).then(() => cargarNovedadesTab(true));
                    _restoreRnovBtns();
                    return;
                }
                // ────────────────────────────────────────────────────────────

                // Necesitamos el ID del pedido — lo buscamos por número de orden / shipment_id via fetch local
                const shipmentId = document.getElementById('rnov_shipment_id')?.value.trim() || '';
                let lookupUrl = _baseUrl + 'logistica/buscarPedidoPorOrden?numero_orden=' + encodeURIComponent(orderNumber);
                if (shipmentId) lookupUrl += '&shipment_id=' + encodeURIComponent(shipmentId);
                fetch(lookupUrl, {

                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        }
                    })
                    .then(r => r.json())
                    .then(pedRes => {
                        if (!pedRes.success || !pedRes.id) throw new Error('Pedido no encontrado localmente: ' + orderNumber);
                        return fetch(_baseUrl + 'logistica/resolverNovedad/' + pedRes.id, {
                            method: 'POST',
                            body: formData,
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        });
                    })
                    .then(r => r.json())
                    .then(data => {
                        const bsMod = bootstrap.Modal.getInstance(modalRnov);
                        if (bsMod) bsMod.hide();
                        if (data.success) {
                            Swal?.fire({
                                    icon: 'success',
                                    title: '¡Resuelta!',
                                    text: data.message,
                                    confirmButtonColor: '#0B4EA2'
                                })
                                .then(() => cargarNovedadesTab(true));
                        } else {
                            Swal?.fire({
                                icon: 'error',
                                title: 'Error',
                                text: data.message || 'No se pudo resolver.',
                                confirmButtonColor: '#0B4EA2'
                            });
                        }
                        _restoreRnovBtns();
                    })
                    .catch(err => {
                        Swal?.fire({
                            icon: 'error',
                            title: 'Error',
                            text: err.message
                        });
                        _restoreRnovBtns();
                    });
            }

            function _restoreRnovBtns() {
                if (btnSubmit) {
                    btnSubmit.disabled = false;
                    btnSubmit.innerHTML = '<i class="bi bi-check-circle me-1 text-success"></i>Enviar Solución';
                }
                if (btnConfirmSi) {
                    btnConfirmSi.disabled = false;
                    btnConfirmSi.innerHTML = 'Yes';
                }
            }

            // ── Modal Resolver Masivo (Excel) ────────────────────────────────────
            const btnProcesar = document.getElementById('btnProcesarNovedadesMasivo');
            if (btnProcesar) {
                btnProcesar.addEventListener('click', function() {
                    const fileInput = document.getElementById('inputNovedadesMasivoFile');
                    const resultado = document.getElementById('rnovMasivoResultado');

                    if (!fileInput?.files?.length) {
                        resultado.className = 'alert alert-warning small';
                        resultado.textContent = 'Por favor seleccione un archivo Excel.';
                        return;
                    }

                    btnProcesar.disabled = true;
                    btnProcesar.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Procesando...';
                    resultado.className = 'd-none';

                    const fd = new FormData();
                    fd.append('archivo', fileInput.files[0]);

                    fetch(_baseUrl + 'logistica/resolverNovedadesMasivo', {
                            method: 'POST',
                            body: fd,
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            }
                        })
                        .then(r => r.json())
                        .then(data => {
                            btnProcesar.disabled = false;
                            btnProcesar.innerHTML = '<i class="bi bi-gear-fill me-1"></i>Procesar';

                            if (!data.success) {
                                resultado.className = 'alert alert-danger small mt-2';
                                resultado.innerHTML = '<i class="bi bi-x-circle me-1"></i><strong>Error:</strong> ' + escH(data.message);
                                return;
                            }

                            const ok   = data.exitosos ?? 0;
                            const errs = (data.errores ?? []).length;
                            const rows = data.resultados ?? [];

                            let html = `<div class="d-flex gap-2 flex-wrap mb-2">`;
                            if (ok > 0)   html += `<span class="badge bg-success px-2 py-1 small"><i class="bi bi-check-circle me-1"></i>${ok} resuelta(s)</span>`;
                            if (errs > 0) html += `<span class="badge bg-danger px-2 py-1 small"><i class="bi bi-x-circle me-1"></i>${errs} con error</span>`;
                            if (ok === 0 && errs === 0) html += `<span class="badge bg-secondary px-2 py-1 small">Sin filas procesables (complete la columna "accion")</span>`;
                            html += `</div>`;

                            if (rows.length > 0) {
                                html += `<div class="table-responsive border rounded" style="max-height:200px;overflow-y:auto;">
                                    <table class="table table-sm table-bordered mb-0" style="font-size:.78rem;">
                                        <thead class="table-dark sticky-top">
                                            <tr>
                                                <th class="text-center" style="width:40px">Fila</th>
                                                <th>Orden</th>
                                                <th style="width:80px">Acción</th>
                                                <th>Resultado</th>
                                            </tr>
                                        </thead>
                                        <tbody>`;
                                rows.forEach(r => {
                                    const icon = r.estado === 'ok'
                                        ? '<i class="bi bi-check-circle-fill text-success"></i>'
                                        : r.estado === 'warning'
                                            ? '<i class="bi bi-exclamation-triangle-fill text-warning"></i>'
                                            : '<i class="bi bi-x-circle-fill text-danger"></i>';
                                    const rowClass = r.estado === 'ok' ? '' : r.estado === 'warning' ? 'table-warning' : 'table-danger';
                                    const badgeCls = r.accion === 'devolver' ? 'bg-danger' : 'bg-primary';
                                    html += `<tr class="${rowClass}">
                                        <td class="text-center fw-bold">${r.fila}</td>
                                        <td class="fw-semibold small">${escH(r.orden)}</td>
                                        <td><span class="badge ${badgeCls} small">${escH(r.accion || '—')}</span></td>
                                        <td class="small">${icon} ${escH(r.msg)}</td>
                                    </tr>`;
                                });
                                html += `</tbody></table></div>`;
                            }

                            resultado.className = 'mt-2';
                            resultado.innerHTML = html;


                            // Refrescar la tab de novedades
                            cargarNovedadesTab(true);
                        })
                        .catch(err => {
                            btnProcesar.disabled = false;
                            btnProcesar.innerHTML = '<i class="bi bi-gear-fill me-1"></i>Procesar';
                            resultado.className = 'alert alert-danger small';
                            resultado.textContent = 'Error de red: ' + err.message;
                        });
                });
            }

            function escH(str) {
                return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }
        })();
    </script>
<?php endif; ?>

<?php if ($tieneC807): ?>
    <style>
        /* Estilos del Control de Estados C807 con la paleta semántica del sistema */
        .c807-kpi-card {
            cursor: pointer;
            border-radius: 10px;
            border: 1.5px solid #e9ecef;
            background: #fff;
            transition: all 0.2s ease;
            user-select: none;
        }
        .c807-kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        }
        .c807-kpi-card.active {
            border-color: #0B4EA2;
            background: rgba(11, 78, 162, 0.05);
            box-shadow: 0 3px 10px rgba(11, 78, 162, 0.14);
        }
        .c807-step-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.25rem 0.55rem;
            border-radius: 6px;
            font-size: 0.75rem;
            font-weight: 600;
            line-height: 1.25;
            white-space: nowrap;
        }
        .c807-step-16 {
            background: #f39c12;
            color: #212529;
        }
        .c807-step-17 {
            background: #c0392b;
            color: #ffffff;
        }
        .c807-step-14 {
            background: #2ecc71;
            color: #212529;
        }
        .c807-step-15 {
            background: #27ae60;
            color: #ffffff;
        }
        .c807-step-normal {
            background: #3498db;
            color: #ffffff;
        }
        .c807-step-empty {
            background: #95a5a6;
            color: #212529;
        }
        .c807-bulk-bar {
            position: sticky;
            top: 10px;
            z-index: 1020;
            background: linear-gradient(135deg, #1B3B6F 0%, #0B4EA2 100%);
            color: #fff;
            border-radius: 10px;
            box-shadow: 0 6px 20px rgba(11, 78, 162, 0.28);
        }
        .c807-row-selected {
            background-color: rgba(11, 78, 162, 0.06) !important;
        }
        .c807-quick-chip {
            font-size: 0.72rem;
            font-weight: 600;
            padding: 0.22rem 0.55rem;
            border-radius: 5px;
            cursor: pointer;
            border: 1px solid rgba(0,0,0,0.12);
            transition: all 0.15s;
            display: inline-flex;
            align-items: center;
            gap: 0.2rem;
        }
        .c807-quick-chip:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 5px rgba(0,0,0,0.12);
        }
        /* Tabla espaciosa y 100% visible sin cortar botones */
        .c807-table {
            border-collapse: separate;
            border-spacing: 0 10px;
            width: 100%;
        }
        .c807-table thead th {
            background: #1B3B6F;
            color: #ffffff;
            font-weight: 600;
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            padding: 0.75rem 0.85rem;
            border: none;
        }
        .c807-table thead th:first-child {
            border-top-left-radius: 8px;
            border-bottom-left-radius: 8px;
        }
        .c807-table thead th:last-child {
            border-top-right-radius: 8px;
            border-bottom-right-radius: 8px;
        }
        .c807-table tbody tr {
            background: #ffffff;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.05);
            transition: box-shadow 0.2s ease, background-color 0.2s ease;
        }
        .c807-table tbody tr:hover {
            box-shadow: 0 4px 12px rgba(11, 78, 162, 0.12);
        }
        .c807-table tbody td {
            padding: 1rem 0.85rem;
            border-top: 1px solid #e9ecef;
            border-bottom: 1px solid #e9ecef;
            vertical-align: top;
        }
        .c807-table tbody td:first-child {
            border-left: 1px solid #e9ecef;
            border-top-left-radius: 10px;
            border-bottom-left-radius: 10px;
            vertical-align: middle;
        }
        .c807-table tbody td:last-child {
            border-right: 1px solid #e9ecef;
            border-top-right-radius: 10px;
            border-bottom-right-radius: 10px;
            vertical-align: middle;
        }
        .c807-obs-box {
            background: #f8f9fa;
            border-left: 3px solid #f39c12;
            border-radius: 6px;
            padding: 0.5rem 0.65rem;
            margin-top: 0.5rem;
        }
        .c807-mobile-label {
            display: none;
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #6c757d;
            margin-bottom: 0.3rem;
        }
        /* Modo tarjetas apiladas en pantallas medianas y móviles */
        @media (max-width: 991.98px) {
            .c807-table thead {
                display: none;
            }
            .c807-table, .c807-table tbody, .c807-table tr, .c807-table td {
                display: block;
                width: 100% !important;
            }
            .c807-table tbody tr {
                margin-bottom: 1rem;
                border: 1px solid #dee2e6;
                border-radius: 12px;
                padding: 0.5rem;
            }
            .c807-table tbody td {
                border: none !important;
                border-bottom: 1px dashed #e9ecef !important;
                padding: 0.75rem 0.65rem !important;
                border-radius: 0 !important;
            }
            .c807-table tbody td:last-child {
                border-bottom: none !important;
            }
            .c807-mobile-label {
                display: block;
            }
        }
    </style>

    <!-- Modal: Historial Completo C807 vs Nuestro Tracking Interno -->
    <div class="modal fade" id="modalHistoriaC807" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content border-0 shadow">
                <div class="modal-header text-white" style="background: linear-gradient(135deg, #1B3B6F 0%, #0B4EA2 100%);">
                    <div>
                        <h5 class="modal-title fw-bold mb-0">
                            <i class="bi bi-clock-history me-2"></i>Detalle de Tracking C807 vs Sistema Interno
                        </h5>
                        <small class="opacity-75" id="modalHistoriaC807Subtitulo">Consultando guía...</small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body bg-light" id="modalHistoriaC807Body">
                    <div class="text-center py-5">
                        <div class="spinner-border text-primary" role="status"></div>
                    </div>
                </div>
                <div class="modal-footer bg-white">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function() {
            const tabContent = document.getElementById('pills-tabContent');
            if (!tabContent) return;

            const c807Pane = document.createElement('div');
            c807Pane.className = 'tab-pane fade <?= $paneC807 ?>';
            c807Pane.id = 'pills-c807';
            c807Pane.setAttribute('role', 'tabpanel');
            c807Pane.innerHTML = `
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom pt-3 pb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <i class="bi bi-arrow-left-right fs-5" style="color:#0B4EA2;"></i>
                            <span class="fw-bold text-dark">Control de Estados C807 Xpress (El Salvador)</span>
                            <span class="badge rounded-pill text-dark" id="c807HeaderCount" style="background:#f39c12;">0</span>
                            <small class="text-muted ms-2" id="c807LastRefreshLabel"></small>
                        </div>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <button class="btn btn-sm text-white fw-semibold d-flex align-items-center gap-1"
                                    style="background:#0B4EA2;"
                                    onclick="cargarEstadosC807Tab(true, 1)"
                                    title="Consultar estados en vivo desde la API de C807">
                                <i class="bi bi-arrow-clockwise" id="c807RefreshIcon"></i>
                                <span>Refrescar Estados C807</span>
                            </button>
                        </div>
                    </div>

                    <div class="card-body pb-3">
                        <!-- Tarjetas KPI de las 3 Etapas Clave -->
                        <div class="row g-2 mb-3" id="c807KpiRow">
                            <div class="col-6 col-md-2">
                                <div class="c807-kpi-card p-2 text-center active" data-etapa="relevantes" onclick="seleccionarEtapaC807('relevantes')">
                                    <div class="small fw-semibold" style="color:#0B4EA2;">Con Hitos Clave</div>
                                    <div class="fs-5 fw-bold" style="color:#0B4EA2;" id="kpiC807Relevantes">0</div>
                                </div>
                            </div>
                            <div class="col-12 col-md-3">
                                <div class="c807-kpi-card p-2 text-center" data-etapa="16" onclick="seleccionarEtapaC807('16')">
                                    <div class="small fw-semibold" style="color:#d68910;">1️⃣ Problemas en la gestión (16)</div>
                                    <div class="fs-5 fw-bold" style="color:#d68910;" id="kpiC807Prob16">0</div>
                                </div>
                            </div>
                            <div class="col-6 col-md-2">
                                <div class="c807-kpi-card p-2 text-center" data-etapa="17" onclick="seleccionarEtapaC807('17')">
                                    <div class="small fw-semibold" style="color:#c0392b;">2️⃣ Devolución (17)</div>
                                    <div class="fs-5 fw-bold" style="color:#c0392b;" id="kpiC807Dev17">0</div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="c807-kpi-card p-2 text-center" data-etapa="post_ruta" onclick="seleccionarEtapaC807('post_ruta')">
                                    <div class="small fw-semibold" style="color:#27ae60;">3️⃣ En Ruta / Destino Post-Dev.</div>
                                    <div class="fs-5 fw-bold" style="color:#27ae60;" id="kpiC807PostRuta">0</div>
                                </div>
                            </div>
                            <div class="col-6 col-md-2">
                                <div class="c807-kpi-card p-2 text-center" data-etapa="todos" onclick="seleccionarEtapaC807('todos')">
                                    <div class="small text-muted fw-semibold">Todos (En Proceso)</div>
                                    <div class="fs-5 fw-bold text-dark" id="kpiC807Todos">0</div>
                                </div>
                            </div>
                        </div>

                        <!-- Filtros de búsqueda -->
                        <div class="row g-2 align-items-end bg-light p-2 rounded border mb-3">
                            <div class="col-sm-6 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Etapa C807</label>
                                <select id="c807FilterEtapa" class="form-select form-select-sm" onchange="sincronizarKpiEtapaC807(); cargarEstadosC807Tab(false, 1);">
                                    <option value="relevantes" selected>Solo Hitos Clave (16 / 17 / Post)</option>
                                    <option value="16">1️⃣ Problemas en la gestión (16)</option>
                                    <option value="17">2️⃣ Devolución (17)</option>
                                    <option value="post_ruta">3️⃣ En ruta / Destino posterior (14/15)</option>
                                    <option value="todos">Todos los envíos activos</option>
                                </select>
                            </div>
                            <div class="col-sm-6 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Nuestro Estado</label>
                                <select id="c807FilterEstadoInterno" class="form-select form-select-sm">
                                    <option value="0">Todos los estados</option>
                                </select>
                            </div>
                            <div class="col-sm-6 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Orden / Destinatario</label>
                                <input type="text" id="c807FilterOrder" class="form-control form-control-sm" placeholder="Ej. 1615130...">
                            </div>
                            <div class="col-sm-6 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Guía C807 (Tracking)</label>
                                <input type="text" id="c807FilterGuia" class="form-control form-control-sm" placeholder="EXLATA-...">
                            </div>
                            <div class="col-sm-6 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Desde</label>
                                <input type="date" id="c807FilterStart" class="form-control form-control-sm">
                            </div>
                            <div class="col-sm-6 col-md-2">
                                <label class="form-label small fw-semibold mb-1">Hasta</label>
                                <input type="date" id="c807FilterEnd" class="form-control form-control-sm">
                            </div>
                            <div class="col-12 d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 pt-1 border-top">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="c807FilterIncluirFinales" onchange="cargarEstadosC807Tab(false, 1)">
                                    <label class="form-check-label small text-muted" for="c807FilterIncluirFinales">
                                        Incluir histórico ya cerrado (Entregado / Devuelto / Liquidado)
                                    </label>
                                </div>
                                <div class="d-flex gap-2">
                                    <button class="btn btn-primary btn-sm px-3" onclick="cargarEstadosC807Tab(false, 1)">
                                        <i class="bi bi-search me-1"></i>Filtrar
                                    </button>
                                    <button class="btn btn-outline-secondary btn-sm" onclick="limpiarFiltrosC807()">
                                        <i class="bi bi-x-circle me-1"></i>Limpiar
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Barra Flotante de Acción Masiva (visible al seleccionar 1+ pedidos) -->
                        <div id="c807BulkBar" class="c807-bulk-bar p-3 mb-3 d-none">
                            <div class="row g-2 align-items-center">
                                <div class="col-12 col-lg-3 d-flex align-items-center gap-2">
                                    <span class="badge bg-warning text-dark fs-6 px-2 py-1" id="c807BulkCount">0</span>
                                    <div>
                                        <div class="fw-bold small">Pedido(s) seleccionado(s)</div>
                                        <div class="small opacity-75">Actualización masiva a nuestro tracking</div>
                                    </div>
                                </div>
                                <div class="col-sm-6 col-lg-3">
                                    <label class="form-label small mb-1 text-white-50">Cambiar a nuestro estado:</label>
                                    <select id="c807BulkEstadoSelect" class="form-select form-select-sm" onchange="onC807BulkEstadoChange()">
                                        <option value="">-- Seleccionar estado --</option>
                                    </select>
                                    <div id="c807BulkExtraDateWrap" class="mt-1 d-none">
                                        <input type="date" id="c807BulkExtraDate" class="form-control form-control-sm" title="Fecha requerida por el estado">
                                    </div>
                                </div>
                                <div class="col-sm-6 col-lg-4">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <label class="form-label small mb-0 text-white-50">Observación para el tracking:</label>
                                        <div class="form-check form-check-inline mb-0">
                                            <input class="form-check-input" type="checkbox" id="c807BulkUsarObsFila" checked onchange="toggleC807BulkObsInput()">
                                            <label class="form-check-label small text-warning fw-semibold" for="c807BulkUsarObsFila">
                                                Usar observación de cada fila
                                            </label>
                                        </div>
                                    </div>
                                    <input type="text" id="c807BulkObsInput" class="form-control form-control-sm"
                                           placeholder="Se usará la observación capturada/editada en cada fila..." disabled>
                                </div>
                                <div class="col-12 col-lg-2 d-flex gap-1 justify-content-end">
                                    <button type="button" class="btn btn-warning btn-sm fw-bold text-dark w-100" id="btnC807AplicarMasivo" onclick="aplicarSeleccionadosC807()">
                                        <i class="bi bi-check2-all me-1"></i>Aplicar Masivo
                                    </button>
                                    <button type="button" class="btn btn-outline-light btn-sm" onclick="deseleccionarTodosC807()" title="Deseleccionar todos">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Contenedor de la tabla -->
                        <div id="c807TableContainer">
                            <div class="text-center py-5 text-muted">
                                <div class="spinner-border text-primary mb-2" role="status"></div>
                                <p class="small mb-0">Consultando estados en C807 Xpress...</p>
                            </div>
                        </div>

                        <!-- Paginación -->
                        <div id="c807Pager" class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-3 border-top d-none"></div>
                    </div>
                </div>
            `;
            tabContent.appendChild(c807Pane);

            // Estado en memoria del módulo C807
            let c807RowsMap = {};
            let c807EstadosDisponibles = [];
            let c807SelectedIds = new Set();
            let c807CurrentPage = 1;
            let c807LoadedOnce = false;

            function escC807(str) {
                return String(str ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            /**
             * Devuelve el estilo inline de badge usando exactamente la paleta semántica de dashboard.php
             */
            function obtenerEstiloEstadoInterno(nombreEstado) {
                const norm = String(nombreEstado ?? '')
                    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                    .toUpperCase().trim();

                if (norm.includes('DEVOLUCION') || norm.includes('DEVUELTO')) {
                    return 'background:#c0392b;color:#fff'; // CLR_FALLO
                }
                if (norm.includes('PENDIENTE RECOLECCION')) {
                    return 'background:#f39c12;color:#212529'; // CLR_EXCEPCION
                }
                if (norm.includes('RECOLECTADO') || norm.includes('BODEGA') || norm.includes(' LISTO')) {
                    return 'background:#3498db;color:#fff'; // CLR_LOGISTICA
                }
                if (norm.includes('TRANSITO') || norm.includes('RUTA')) {
                    return 'background:#2ecc71;color:#212529'; // CLR_TRANSITO
                }
                if (norm.includes('ENTREGADO') || norm.includes('LIQUIDADO') || norm.includes('COMPLETADO')) {
                    return 'background:#27ae60;color:#fff'; // CLR_COMPLETADO
                }
                if (norm.includes('INCIDENCIA') || norm.includes('REPROGRAMADO') || norm.includes('PENDIENTE') || norm.includes('DOMICILIO') || norm.includes('PROBLEMA')) {
                    return 'background:#f39c12;color:#212529'; // CLR_EXCEPCION
                }
                if (norm.includes('ROBO') || norm.includes('EXTRAVIO')) {
                    return 'background:#e74c3c;color:#fff'; // CLR_CRITICO
                }
                if (norm.includes('RECHAZADO') || norm.includes('CANCELADO') || norm.includes('NO RECOLECTADO') || norm.includes('SIN COBERTURA')) {
                    return 'background:#c0392b;color:#fff'; // CLR_FALLO
                }
                return 'background:#95a5a6;color:#212529'; // CLR_GRIS
            }

            function poblarSelectoresEstadosInternos(estados) {
                if (!Array.isArray(estados) || estados.length === 0) return;
                c807EstadosDisponibles = estados;

                const filterSel = document.getElementById('c807FilterEstadoInterno');
                if (filterSel && filterSel.options.length <= 1) {
                    estados.forEach(e => {
                        const opt = document.createElement('option');
                        opt.value = e.id;
                        opt.textContent = e.nombre_estado;
                        filterSel.appendChild(opt);
                    });
                }

                const bulkSel = document.getElementById('c807BulkEstadoSelect');
                if (bulkSel && bulkSel.options.length <= 1) {
                    estados.forEach(e => {
                        const opt = document.createElement('option');
                        opt.value = e.nombre_estado;
                        opt.textContent = e.nombre_estado;
                        bulkSel.appendChild(opt);
                    });
                }
            }

            window.seleccionarEtapaC807 = function(etapa) {
                const sel = document.getElementById('c807FilterEtapa');
                if (sel) sel.value = etapa;
                sincronizarKpiEtapaC807();
                cargarEstadosC807Tab(false, 1);
            };

            window.sincronizarKpiEtapaC807 = function() {
                const sel = document.getElementById('c807FilterEtapa');
                const val = sel ? sel.value : 'relevantes';
                document.querySelectorAll('#c807KpiRow .c807-kpi-card').forEach(card => {
                    card.classList.toggle('active', card.getAttribute('data-etapa') === val);
                });
            };

            window.limpiarFiltrosC807 = function() {
                document.getElementById('c807FilterEtapa').value = 'relevantes';
                document.getElementById('c807FilterEstadoInterno').value = '0';
                document.getElementById('c807FilterOrder').value = '';
                document.getElementById('c807FilterGuia').value = '';
                document.getElementById('c807FilterStart').value = '';
                document.getElementById('c807FilterEnd').value = '';
                document.getElementById('c807FilterIncluirFinales').checked = false;
                sincronizarKpiEtapaC807();
                cargarEstadosC807Tab(false, 1);
            };

            window.cargarEstadosC807Tab = function(forceRefresh = false, page = 1) {
                c807CurrentPage = page;
                const container = document.getElementById('c807TableContainer');
                const pager = document.getElementById('c807Pager');
                const refreshIcon = document.getElementById('c807RefreshIcon');

                if (refreshIcon && forceRefresh) {
                    refreshIcon.classList.add('spinner-border', 'spinner-border-sm');
                    refreshIcon.classList.remove('bi', 'bi-arrow-clockwise');
                }

                container.innerHTML = `
                    <div class="text-center py-5 text-muted">
                        <div class="spinner-border text-primary mb-2" role="status"></div>
                        <p class="small mb-0">${forceRefresh ? 'Refrescando historias en tiempo real desde C807 Xpress...' : 'Cargando envíos C807...'}</p>
                    </div>`;
                if (pager) pager.classList.add('d-none');

                const params = new URLSearchParams({
                    page: page,
                    limit: 20,
                    etapa_c807: document.getElementById('c807FilterEtapa')?.value || 'relevantes',
                    id_estado_interno: document.getElementById('c807FilterEstadoInterno')?.value || '0',
                    order_number: document.getElementById('c807FilterOrder')?.value.trim() || '',
                    tracking_number: document.getElementById('c807FilterGuia')?.value.trim() || '',
                    start_date: document.getElementById('c807FilterStart')?.value || '',
                    end_date: document.getElementById('c807FilterEnd')?.value || '',
                    incluir_finales: document.getElementById('c807FilterIncluirFinales')?.checked ? '1' : '0'
                });
                if (forceRefresh) {
                    params.set('refresh', '1');
                }

                fetch('<?= RUTA_URL ?>logistica/listarEstadosC807?' + params.toString(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(r => r.json())
                .then(res => {
                    c807LoadedOnce = true;
                    if (refreshIcon) {
                        refreshIcon.className = 'bi bi-arrow-clockwise';
                    }

                    if (!res.success) {
                        container.innerHTML = `<div class="alert alert-danger m-3"><i class="bi bi-exclamation-octagon me-2"></i>${escC807(res.message || 'Error al consultar C807.')}</div>`;
                        return;
                    }

                    poblarSelectoresEstadosInternos(res.estados_disponibles || []);

                    // Actualizar KPIs
                    const kpis = res.kpis || {};
                    const elTodos = document.getElementById('kpiC807Todos');
                    const elRel   = document.getElementById('kpiC807Relevantes');
                    const elP16   = document.getElementById('kpiC807Prob16');
                    const elD17   = document.getElementById('kpiC807Dev17');
                    const elPost  = document.getElementById('kpiC807PostRuta');
                    if (elTodos) elTodos.textContent = kpis.todos ?? 0;
                    if (elRel)   elRel.textContent   = kpis.relevantes ?? 0;
                    if (elP16)   elP16.textContent   = kpis.problemas_16 ?? 0;
                    if (elD17)   elD17.textContent   = kpis.devolucion_17 ?? 0;
                    if (elPost)  elPost.textContent  = kpis.post_ruta ?? 0;

                    const badgeTab = document.getElementById('badgeC807Count');
                    const badgeHdr = document.getElementById('c807HeaderCount');
                    const badgeVal = (kpis.relevantes > 0) ? kpis.relevantes : (kpis.todos ?? 0);
                    if (badgeTab) badgeTab.textContent = badgeVal;
                    if (badgeHdr) badgeHdr.textContent = (res.pagination?.total ?? 0);

                    const lblRefresh = document.getElementById('c807LastRefreshLabel');
                    if (lblRefresh && res.refreshed_at) {
                        lblRefresh.innerHTML = `<i class="bi bi-clock me-1"></i>Actualizado: ${escC807(res.refreshed_at)}`;
                    }

                    const rows = res.data || [];
                    c807RowsMap = {};
                    rows.forEach(r => { c807RowsMap[r.id_pedido] = r; });

                    renderizarTablaC807(rows, res.api_warning);
                    renderizarPaginacionC807(res.pagination || {});
                    actualizarBarraMasivaC807();
                })
                .catch(err => {
                    if (refreshIcon) refreshIcon.className = 'bi bi-arrow-clockwise';
                    container.innerHTML = `<div class="alert alert-danger m-3"><i class="bi bi-wifi-off me-2"></i>Error de conexión: ${escC807(err.message)}</div>`;
                });
            };

            function renderizarSecuenciaC807(analisis) {
                if (!analisis || !analisis.tiene_historia) {
                    return `<span class="c807-step-pill c807-step-empty"><i class="bi bi-hourglass-split"></i> Sin eventos en C807</span>`;
                }

                const hitos = analisis.secuencia_hitos || [];
                let html = `<div class="d-flex flex-column gap-1">`;

                if (hitos.length > 0) {
                    hitos.forEach(h => {
                        let cls = 'c807-step-normal';
                        let icon = 'bi-info-circle-fill';
                        let numPrefix = '';
                        if (String(h.codigo) === '16') {
                            cls = 'c807-step-16';
                            icon = 'bi-exclamation-triangle-fill';
                            numPrefix = '1️⃣ ';
                        } else if (String(h.codigo) === '17') {
                            cls = 'c807-step-17';
                            icon = 'bi-arrow-return-left';
                            numPrefix = '2️⃣ ';
                        } else if (String(h.codigo) === '14') {
                            cls = 'c807-step-14';
                            icon = 'bi-truck';
                            numPrefix = '3️⃣ ';
                        } else if (String(h.codigo) === '15') {
                            cls = 'c807-step-15';
                            icon = 'bi-check-circle-fill';
                            numPrefix = '3️⃣ ';
                        }

                        const intentosBadge = (h.intentos && h.intentos > 1)
                            ? `<span class="badge bg-dark text-white ms-1" style="font-size:0.65rem;">x${h.intentos}</span>`
                            : '';
                        const labelTexto = h.etiqueta || h.estatus;

                        html += `
                            <div class="d-flex align-items-center gap-1 flex-wrap">
                                <span class="c807-step-pill ${cls}" title="Código C807: ${escC807(h.codigo)} | Fecha: ${escC807(h.fecha)}">
                                    <i class="bi ${icon}"></i>
                                    <span>${numPrefix}${escC807(labelTexto)}</span>
                                    ${intentosBadge}
                                </span>
                                <small class="text-muted" style="font-size:0.7rem;">${escC807(h.fecha)}</small>
                            </div>`;
                    });
                } else if (analisis.ultimo_evento) {
                    const u = analisis.ultimo_evento;
                    const uCls = (String(u.codigo) === '15') ? 'c807-step-15' : (String(u.codigo) === '14' ? 'c807-step-14' : 'c807-step-normal');
                    html += `
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <span class="c807-step-pill ${uCls}" title="Código C807: ${escC807(u.codigo)}">
                                <i class="bi bi-box-seam"></i>
                                <span>${escC807(u.estatus || 'En tránsito')}</span>
                            </span>
                            <small class="text-muted" style="font-size:0.7rem;">${escC807(u.fecha || '')}</small>
                        </div>`;
                }

                html += `</div>`;
                return html;
            }

            function construirOpcionesEstadosFila(idPedido) {
                let opts = `<option value="">-- Seleccionar nuestro estado --</option>`;
                c807EstadosDisponibles.forEach(est => {
                    opts += `<option value="${escC807(est.nombre_estado)}">${escC807(est.nombre_estado)}</option>`;
                });
                return opts;
            }

            function renderizarTablaC807(rows, apiWarning) {
                const container = document.getElementById('c807TableContainer');
                let warningBanner = '';
                if (apiWarning) {
                    warningBanner = `
                        <div class="alert alert-warning py-2 small mb-2">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Aviso al consultar API C807: ${escC807(apiWarning)}
                        </div>`;
                }

                if (!rows || rows.length === 0) {
                    container.innerHTML = warningBanner + `
                        <div class="text-center py-5 text-muted">
                            <i class="bi bi-inbox fs-1 d-block mb-2 opacity-50"></i>
                            <p class="mb-1 fw-semibold">No se encontraron envíos de C807 con los filtros seleccionados.</p>
                            <small>Puedes cambiar el filtro "Etapa C807" a "Todos los envíos C807" o pulsar Refrescar.</small>
                        </div>`;
                    return;
                }

                let html = warningBanner + `
                    <div class="d-lg-none mb-2 d-flex align-items-center gap-2 bg-light p-2 rounded border">
                        <input type="checkbox" class="form-check-input m-0" onchange="toggleSelectAllC807(this.checked)" id="c807CheckAllMobile">
                        <label class="form-check-label small fw-semibold" for="c807CheckAllMobile">Seleccionar todos los pedidos de esta página</label>
                    </div>
                    <div>
                        <table class="c807-table align-middle mb-0" style="font-size: 0.84rem;">
                            <thead>
                                <tr>
                                    <th style="width: 42px;" class="text-center">
                                        <input type="checkbox" class="form-check-input" id="c807CheckAll" onchange="toggleSelectAllC807(this.checked)" title="Seleccionar todos los de esta página">
                                    </th>
                                    <th style="width: 24%;">Orden / Destinatario</th>
                                    <th style="width: 31%;">Estatus y Observación Capturada (C807)</th>
                                    <th style="width: 31%;">Cambiar Nuestro Estado y Observación</th>
                                    <th style="width: 14%; min-width: 130px;" class="text-center">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>`;

                rows.forEach(r => {
                    const idPed = r.id_pedido;
                    const checked = c807SelectedIds.has(idPed) ? 'checked' : '';
                    const rowSelectedCls = c807SelectedIds.has(idPed) ? 'c807-row-selected' : '';
                    const estiloInterno = obtenerEstiloEstadoInterno(r.estado_interno);
                    const analisis = r.analisis_c807 || {};
                    const cap = analisis.estatus_capturado || {};
                    const obsCorta = cap.observacion_corta || '';
                    const obsCompleta = cap.observacion_completa || obsCorta;
                    const motivoPrevio = cap.motivo_problema_previo || '';

                    // Observación sugerida por defecto para insertar en nuestro tracking
                    let obsSugerida = obsCorta;
                    if (motivoPrevio && !obsSugerida.includes(motivoPrevio)) {
                        obsSugerida = `Motivo: ${motivoPrevio} | ${obsSugerida}`;
                    }

                    html += `
                        <tr id="c807Row_${idPed}" class="${rowSelectedCls}">
                            <td class="text-center">
                                <div class="d-flex align-items-center justify-content-lg-center gap-2">
                                    <input type="checkbox" class="form-check-input c807-row-check fs-6 m-0"
                                           data-id="${idPed}" ${checked}
                                           onchange="onToggleRowC807(${idPed}, this.checked)">
                                    <span class="d-lg-none fw-bold text-dark">Seleccionar orden #${escC807(r.numero_orden)}</span>
                                </div>
                            </td>
                            <td>
                                <span class="c807-mobile-label">Orden, Guía y Destinatario</span>
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-1 mb-1">
                                    <span class="fw-bold text-dark fs-6">#${escC807(r.numero_orden)}</span>
                                    <span class="badge rounded-pill px-2 py-1" id="c807BadgeInterno_${idPed}" style="${estiloInterno};font-size:0.73rem;" title="Nuestro estado actual">
                                        ${escC807(r.estado_interno)}
                                    </span>
                                </div>
                                <div class="d-flex align-items-center gap-1 mb-2">
                                    <span class="badge bg-light text-dark border font-monospace" style="font-size:0.73rem;">
                                        ${escC807(r.c807_guia)}
                                    </span>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-secondary"
                                            onclick="copiarTextoC807('${escC807(r.c807_guia)}')" title="Copiar guía C807">
                                        <i class="bi bi-clipboard"></i>
                                    </button>
                                </div>
                                <div class="fw-semibold text-dark" style="line-height:1.3;">${escC807(r.destinatario || 'Sin nombre')}</div>
                                ${r.telefono ? `<div class="text-muted small mt-1"><i class="bi bi-telephone me-1"></i>${escC807(r.telefono)}</div>` : ''}
                                <div class="text-muted small mt-1" style="line-height:1.3;">
                                    ${escC807(r.direccion_completa || '—')}
                                </div>
                                <div class="text-muted mt-1" style="font-size:0.7rem;">
                                    <i class="bi bi-building me-1"></i>${escC807(r.nombre_cliente)}
                                </div>
                            </td>
                            <td>
                                <span class="c807-mobile-label">Estatus y Observación Capturada en C807</span>
                                ${renderizarSecuenciaC807(analisis)}
                                <div class="c807-obs-box">
                                    ${obsCorta ? `
                                        <div class="small text-dark fw-semibold" style="line-height:1.35;">
                                            <i class="bi bi-chat-quote-fill text-warning me-1"></i>${escC807(obsCorta)}
                                        </div>
                                        ${motivoPrevio ? `<div class="small text-danger fw-semibold mt-1" style="font-size:0.74rem;"><i class="bi bi-exclamation-circle me-1"></i>1️⃣ Motivo: ${escC807(motivoPrevio)}</div>` : ''}
                                        <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:0.72rem;"
                                                    onclick="usarObservacionC807EnFila(${idPed})">
                                                <i class="bi bi-arrow-right-circle me-1"></i>Usar motivo
                                            </button>
                                            ${obsCompleta.length > obsCorta.length ? `
                                                <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" style="font-size:0.72rem;"
                                                        onclick="verHistoriaCompletaC807(${idPed})">
                                                    Ver completa
                                                </button>` : ''}
                                        </div>
                                    ` : `<span class="text-muted small fst-italic">Sin observación reportada en C807</span>`}
                                </div>
                            </td>
                            <td>
                                <span class="c807-mobile-label">Cambiar a Nuestro Estado y Observación</span>
                                <select class="form-select form-select-sm mb-2 fw-semibold" id="c807SelectEstado_${idPed}" onchange="onFilaEstadoC807Change(${idPed})">
                                    ${construirOpcionesEstadosFila(idPed)}
                                </select>
                                <div id="c807ExtraDateWrap_${idPed}" class="d-none mb-2">
                                    <input type="date" class="form-control form-control-sm" id="c807ExtraDate_${idPed}" title="Fecha requerida">
                                </div>
                                <!-- Atajos rápidos con los colores del sistema -->
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    <span class="c807-quick-chip" style="background:#f39c12;color:#212529;" onclick="seleccionarRapidoFilaC807(${idPed}, 'Incidencia')" title="Seleccionar Incidencia">
                                        <i class="bi bi-exclamation-triangle-fill"></i>Incidencia
                                    </span>
                                    <span class="c807-quick-chip" style="background:#c0392b;color:#fff;" onclick="seleccionarRapidoFilaC807(${idPed}, 'Devolución')" title="Seleccionar Devolución">
                                        <i class="bi bi-arrow-return-left"></i>Devolución
                                    </span>
                                    <span class="c807-quick-chip" style="background:#2ecc71;color:#212529;" onclick="seleccionarRapidoFilaC807(${idPed}, 'En ruta o proceso de entrega')" title="Seleccionar En ruta">
                                        <i class="bi bi-truck"></i>En ruta
                                    </span>
                                </div>
                                <textarea class="form-control form-control-sm" id="c807InputObs_${idPed}" rows="2"
                                          placeholder="Observación para nuestro tracking...">${escC807(obsSugerida)}</textarea>
                            </td>
                            <td class="text-center">
                                <span class="c807-mobile-label">Acciones</span>
                                <div class="d-grid gap-2">
                                    <button type="button" class="btn btn-sm text-white fw-semibold py-2 shadow-sm"
                                            style="background:#0B4EA2;"
                                            id="btnC807ApplyRow_${idPed}"
                                            onclick="aplicarFilaIndividualC807(${idPed})">
                                        <i class="bi bi-check2-circle me-1"></i>Aplicar
                                    </button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm py-1"
                                            onclick="verHistoriaCompletaC807(${idPed})">
                                        <i class="bi bi-clock-history me-1"></i>Historia
                                    </button>
                                </div>
                            </td>
                        </tr>`;
                });

                html += `</tbody></table></div>`;
                container.innerHTML = html;
            }

            function renderizarPaginacionC807(pagination) {
                const pager = document.getElementById('c807Pager');
                if (!pager) return;

                const total = pagination.total ?? 0;
                const current = pagination.current_page ?? 1;
                const last = pagination.last_page ?? 1;

                if (total <= 0) {
                    pager.classList.add('d-none');
                    return;
                }

                pager.classList.remove('d-none');
                let pagesHtml = '';
                const startPage = Math.max(1, current - 2);
                const endPage = Math.min(last, current + 2);

                pagesHtml += `
                    <button class="btn btn-outline-secondary btn-sm" ${current <= 1 ? 'disabled' : ''}
                            onclick="cargarEstadosC807Tab(false, ${current - 1})">
                        <i class="bi bi-chevron-left"></i>
                    </button>`;

                for (let p = startPage; p <= endPage; p++) {
                    const activeCls = (p === current) ? 'btn-primary' : 'btn-outline-secondary';
                    pagesHtml += `
                        <button class="btn ${activeCls} btn-sm" onclick="cargarEstadosC807Tab(false, ${p})">
                            ${p}
                        </button>`;
                }

                pagesHtml += `
                    <button class="btn btn-outline-secondary btn-sm" ${current >= last ? 'disabled' : ''}
                            onclick="cargarEstadosC807Tab(false, ${current + 1})">
                        <i class="bi bi-chevron-right"></i>
                    </button>`;

                pager.innerHTML = `
                    <div class="small text-muted">
                        Mostrando página <strong>${current}</strong> de <strong>${last}</strong> (${total} envío${total === 1 ? '' : 's'} C807)
                    </div>
                    <div class="btn-group btn-group-sm">${pagesHtml}</div>`;
            }

            window.copiarTextoC807 = function(texto) {
                if (!navigator.clipboard) return;
                navigator.clipboard.writeText(texto);
            };

            window.usarObservacionC807EnFila = function(idPedido) {
                const r = c807RowsMap[idPedido];
                if (!r) return;
                const cap = r.analisis_c807?.estatus_capturado || {};
                const input = document.getElementById('c807InputObs_' + idPedido);
                if (input) {
                    input.value = cap.observacion_completa || cap.observacion_corta || '';
                    input.focus();
                }
            };

            window.seleccionarRapidoFilaC807 = function(idPedido, nombreBuscado) {
                const sel = document.getElementById('c807SelectEstado_' + idPedido);
                if (!sel) return;
                const targetNorm = nombreBuscado.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
                for (let i = 0; i < sel.options.length; i++) {
                    const optNorm = sel.options[i].value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
                    if (optNorm === targetNorm || optNorm.includes(targetNorm)) {
                        sel.selectedIndex = i;
                        onFilaEstadoC807Change(idPedido);
                        break;
                    }
                }
            };

            window.onFilaEstadoC807Change = function(idPedido) {
                const sel = document.getElementById('c807SelectEstado_' + idPedido);
                const wrap = document.getElementById('c807ExtraDateWrap_' + idPedido);
                if (!sel || !wrap) return;
                const val = sel.value.toLowerCase();
                if (val.includes('reprogramado') || val.includes('liquidado')) {
                    wrap.classList.remove('d-none');
                } else {
                    wrap.classList.add('d-none');
                }
            };

            window.onC807BulkEstadoChange = function() {
                const sel = document.getElementById('c807BulkEstadoSelect');
                const wrap = document.getElementById('c807BulkExtraDateWrap');
                if (!sel || !wrap) return;
                const val = sel.value.toLowerCase();
                if (val.includes('reprogramado') || val.includes('liquidado')) {
                    wrap.classList.remove('d-none');
                } else {
                    wrap.classList.add('d-none');
                }
            };

            window.toggleC807BulkObsInput = function() {
                const chk = document.getElementById('c807BulkUsarObsFila');
                const inp = document.getElementById('c807BulkObsInput');
                if (!chk || !inp) return;
                inp.disabled = chk.checked;
                if (!chk.checked) {
                    inp.placeholder = 'Escribe la observación general para todos los seleccionados...';
                    inp.focus();
                } else {
                    inp.value = '';
                    inp.placeholder = 'Se usará la observación capturada/editada en cada fila...';
                }
            };

            window.onToggleRowC807 = function(idPedido, isChecked) {
                if (isChecked) {
                    c807SelectedIds.add(idPedido);
                } else {
                    c807SelectedIds.delete(idPedido);
                }
                const rowEl = document.getElementById('c807Row_' + idPedido);
                if (rowEl) {
                    rowEl.classList.toggle('c807-row-selected', isChecked);
                }
                actualizarBarraMasivaC807();
            };

            window.toggleSelectAllC807 = function(isChecked) {
                document.querySelectorAll('.c807-row-check').forEach(chk => {
                    chk.checked = isChecked;
                    const id = parseInt(chk.getAttribute('data-id'), 10);
                    if (id > 0) {
                        if (isChecked) c807SelectedIds.add(id);
                        else c807SelectedIds.delete(id);
                        const rowEl = document.getElementById('c807Row_' + id);
                        if (rowEl) rowEl.classList.toggle('c807-row-selected', isChecked);
                    }
                });
                actualizarBarraMasivaC807();
            };

            window.deseleccionarTodosC807 = function() {
                c807SelectedIds.clear();
                const chkAll = document.getElementById('c807CheckAll');
                if (chkAll) chkAll.checked = false;
                document.querySelectorAll('.c807-row-check').forEach(chk => {
                    chk.checked = false;
                });
                document.querySelectorAll('[id^="c807Row_"]').forEach(rowEl => {
                    rowEl.classList.remove('c807-row-selected');
                });
                actualizarBarraMasivaC807();
            };

            function actualizarBarraMasivaC807() {
                const bar = document.getElementById('c807BulkBar');
                const cnt = document.getElementById('c807BulkCount');
                if (!bar || !cnt) return;
                const totalSel = c807SelectedIds.size;
                cnt.textContent = totalSel;
                bar.classList.toggle('d-none', totalSel === 0);
            }

            window.aplicarFilaIndividualC807 = function(idPedido) {
                const sel = document.getElementById('c807SelectEstado_' + idPedido);
                const obsInput = document.getElementById('c807InputObs_' + idPedido);
                const dateInput = document.getElementById('c807ExtraDate_' + idPedido);
                const btn = document.getElementById('btnC807ApplyRow_' + idPedido);
                const r = c807RowsMap[idPedido] || {};

                const estadoElegido = sel ? sel.value.trim() : '';
                const observacion = obsInput ? obsInput.value.trim() : '';
                const extraDate = dateInput ? dateInput.value : '';

                if (!estadoElegido) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'warning', title: 'Selecciona un estado', text: 'Elige a cuál de nuestros estados deseas cambiar este pedido.' });
                    } else {
                        alert('Selecciona el estado a aplicar.');
                    }
                    return;
                }

                if (estadoElegido.toLowerCase().includes('reprogramado') && !extraDate) {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'warning', title: 'Fecha requerida', text: 'Indica la fecha de reprogramación para este pedido.' });
                    } else {
                        alert('Indica la fecha de reprogramación.');
                    }
                    return;
                }

                const item = {
                    id_pedido: idPedido,
                    estado: estadoElegido,
                    observaciones: observacion,
                    numero_guia: r.c807_guia || '',
                    fecha_entrega: estadoElegido.toLowerCase().includes('reprogramado') ? extraDate : null,
                    fecha_liquidacion: estadoElegido.toLowerCase().includes('liquidado') ? extraDate : null
                };

                enviarActualizacionEstadosC807([item], btn);
            };

            window.aplicarSeleccionadosC807 = function() {
                if (c807SelectedIds.size === 0) return;

                const bulkSel = document.getElementById('c807BulkEstadoSelect');
                const bulkEstado = bulkSel ? bulkSel.value.trim() : '';
                const usarObsFila = document.getElementById('c807BulkUsarObsFila')?.checked ?? true;
                const bulkObsGeneral = document.getElementById('c807BulkObsInput')?.value.trim() || '';
                const bulkDate = document.getElementById('c807BulkExtraDate')?.value || '';
                const btnBulk = document.getElementById('btnC807AplicarMasivo');

                const items = [];
                for (const idPed of c807SelectedIds) {
                    const r = c807RowsMap[idPed] || {};
                    const filaEstadoSel = document.getElementById('c807SelectEstado_' + idPed)?.value.trim() || '';
                    const filaObs = document.getElementById('c807InputObs_' + idPed)?.value.trim() || '';
                    const filaDate = document.getElementById('c807ExtraDate_' + idPed)?.value || '';

                    const estadoFinal = bulkEstado || filaEstadoSel;
                    if (!estadoFinal) {
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({
                                icon: 'warning',
                                title: 'Falta seleccionar estado',
                                text: `Selecciona un estado en la barra masiva (o en cada fila seleccionada) antes de aplicar.`
                            });
                        } else {
                            alert('Selecciona un estado en la barra masiva antes de aplicar.');
                        }
                        return;
                    }

                    const fechaUso = bulkDate || filaDate;
                    if (estadoFinal.toLowerCase().includes('reprogramado') && !fechaUso) {
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({ icon: 'warning', title: 'Fecha requerida', text: 'Indica la fecha de reprogramación para aplicar el estado Reprogramado.' });
                        } else {
                            alert('Indica la fecha de reprogramación.');
                        }
                        return;
                    }

                    const obsFinal = usarObsFila
                        ? (filaObs || (r.analisis_c807?.estatus_capturado?.observacion_corta ?? ''))
                        : (bulkObsGeneral || filaObs);

                    items.push({
                        id_pedido: idPed,
                        estado: estadoFinal,
                        observaciones: obsFinal,
                        numero_guia: r.c807_guia || '',
                        fecha_entrega: estadoFinal.toLowerCase().includes('reprogramado') ? fechaUso : null,
                        fecha_liquidacion: estadoFinal.toLowerCase().includes('liquidado') ? fechaUso : null
                    });
                }

                enviarActualizacionEstadosC807(items, btnBulk, true);
            };

            function enviarActualizacionEstadosC807(items, btnElement, esMasivo = false) {
                const originalHtml = btnElement ? btnElement.innerHTML : '';
                if (btnElement) {
                    btnElement.disabled = true;
                    btnElement.innerHTML = `<span class="spinner-border spinner-border-sm me-1"></span>Guardando...`;
                }

                fetch('<?= RUTA_URL ?>logistica/aplicarEstadosC807', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({ items })
                })
                .then(r => r.json())
                .then(res => {
                    if (btnElement) {
                        btnElement.disabled = false;
                        btnElement.innerHTML = originalHtml;
                    }

                    if (!res.success) {
                        const msg = (res.errores && res.errores.length) ? res.errores.join('\n') : (res.message || 'No se pudo actualizar.');
                        if (typeof Swal !== 'undefined') {
                            Swal.fire({ icon: 'error', title: 'Error al actualizar', text: msg });
                        } else {
                            alert(msg);
                        }
                        return;
                    }

                    // Actualizar en vivo el badge de cada fila procesada
                    (res.resultados || []).forEach(itemRes => {
                        if (!itemRes.success) return;
                        const badge = document.getElementById('c807BadgeInterno_' + itemRes.id_pedido);
                        if (badge) {
                            badge.textContent = itemRes.estado_interno;
                            badge.setAttribute('style', obtenerEstiloEstadoInterno(itemRes.estado_interno) + ';font-size:0.75rem;');
                        }
                        if (c807RowsMap[itemRes.id_pedido]) {
                            c807RowsMap[itemRes.id_pedido].estado_interno = itemRes.estado_interno;
                            c807RowsMap[itemRes.id_pedido].id_estado_interno = itemRes.id_estado_interno;
                            c807RowsMap[itemRes.id_pedido].ultima_obs_interna = itemRes.observaciones;
                        }
                    });

                    if (esMasivo) {
                        deseleccionarTodosC807();
                    }

                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Tracking Interno Actualizado',
                            text: res.message || `Se actualizaron ${res.actualizados} pedido(s).`,
                            timer: 2200,
                            showConfirmButton: false
                        });
                    }
                })
                .catch(err => {
                    if (btnElement) {
                        btnElement.disabled = false;
                        btnElement.innerHTML = originalHtml;
                    }
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
                    } else {
                        alert('Error de red: ' + err.message);
                    }
                });
            }

            window.verHistoriaCompletaC807 = function(idPedido) {
                const modalEl = document.getElementById('modalHistoriaC807');
                const bodyEl = document.getElementById('modalHistoriaC807Body');
                const subEl = document.getElementById('modalHistoriaC807Subtitulo');
                if (!modalEl || !bodyEl) return;

                const rowInfo = c807RowsMap[idPedido] || {};
                if (subEl) {
                    subEl.textContent = `Orden #${rowInfo.numero_orden || idPedido} — Guía C807: ${rowInfo.c807_guia || ''}`;
                }
                bodyEl.innerHTML = `
                    <div class="text-center py-5">
                        <div class="spinner-border text-primary mb-2" role="status"></div>
                        <p class="small text-muted mb-0">Consultando historial completo de la guía en C807...</p>
                    </div>`;

                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();

                const q = rowInfo.c807_guia ? ('?guia=' + encodeURIComponent(rowInfo.c807_guia)) : '';
                fetch('<?= RUTA_URL ?>logistica/consultarHistoriaC807/' + idPedido + q, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(r => r.json())
                .then(res => {
                    if (!res.success) {
                        bodyEl.innerHTML = `<div class="alert alert-danger">${escC807(res.message || 'Error al obtener historia.')}</div>`;
                        return;
                    }

                    const evC807 = res.historia_c807 || [];
                    const evInt  = res.historial_interno || [];
                    const hitos  = res.analisis_c807?.secuencia_hitos || [];

                    let resumenHitosHtml = '';
                    if (hitos.length > 0) {
                        resumenHitosHtml = `
                            <div class="alert alert-light border shadow-sm mb-3">
                                <div class="fw-bold small text-uppercase text-muted mb-2">
                                    <i class="bi bi-stars text-warning me-1"></i>Secuencia de 3 Etapas Clave Detectada en C807
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    ${hitos.map(h => `
                                        <div class="p-2 rounded border bg-white" style="min-width:220px;flex:1;">
                                            <div class="fw-bold small">${escC807(h.etiqueta || h.estatus)} <span class="badge bg-secondary ms-1">Cód. ${escC807(h.codigo)}</span></div>
                                            <div class="text-muted" style="font-size:0.72rem;">${escC807(h.fecha)}</div>
                                            <div class="small mt-1">${escC807(h.observacion_completa || h.observacion_corta || '—')}</div>
                                        </div>
                                    `).join('')}
                                </div>
                            </div>`;
                    }

                    let htmlC807 = evC807.length === 0
                        ? `<p class="text-muted small">Sin eventos reportados por C807.</p>`
                        : `<div class="list-group list-group-flush">`;

                    evC807.slice().reverse().forEach(ev => {
                        const cod = String(ev.codigo || '');
                        let badgeStyle = 'background:#3498db;color:#fff';
                        if (cod === '16') badgeStyle = 'background:#f39c12;color:#212529';
                        else if (cod === '17') badgeStyle = 'background:#c0392b;color:#fff';
                        else if (cod === '14') badgeStyle = 'background:#2ecc71;color:#212529';
                        else if (cod === '15') badgeStyle = 'background:#27ae60;color:#fff';

                        htmlC807 += `
                            <div class="list-group-item px-3 py-2">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="badge rounded-pill" style="${badgeStyle}">${escC807(ev.estatus)} (Cód. ${escC807(cod)})</span>
                                    <small class="text-muted">${escC807(ev.fecha)}</small>
                                </div>
                                ${ev.observacion_completa ? `<div class="small text-dark mt-1">${escC807(ev.observacion_completa)}</div>` : ''}
                            </div>`;
                    });
                    if (evC807.length > 0) htmlC807 += `</div>`;

                    let htmlInt = evInt.length === 0
                        ? `<p class="text-muted small p-3 mb-0">Sin historial interno registrado.</p>`
                        : `<div class="list-group list-group-flush">`;

                    evInt.forEach(hi => {
                        const estStyle = obtenerEstiloEstadoInterno(hi.nombre_estado);
                        htmlInt += `
                            <div class="list-group-item px-3 py-2">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="badge rounded-pill" style="${estStyle}">${escC807(hi.nombre_estado)}</span>
                                    <small class="text-muted">${escC807(hi.created_at || '')}</small>
                                </div>
                                ${hi.observaciones ? `<div class="small text-dark mt-1">${escC807(hi.observaciones)}</div>` : ''}
                                ${hi.usuario_nombre ? `<div class="text-muted" style="font-size:0.7rem;">Por: ${escC807(hi.usuario_nombre)}</div>` : ''}
                            </div>`;
                    });
                    if (evInt.length > 0) htmlInt += `</div>`;

                    bodyEl.innerHTML = `
                        ${resumenHitosHtml}
                        <div class="row g-3">
                            <div class="col-md-7">
                                <div class="card border-0 shadow-sm h-100">
                                    <div class="card-header bg-white fw-bold small">
                                        <i class="bi bi-cloud-download text-primary me-1"></i>Eventos Capturados en C807 (${evC807.length})
                                    </div>
                                    <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">
                                        ${htmlC807}
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-5">
                                <div class="card border-0 shadow-sm h-100">
                                    <div class="card-header bg-white fw-bold small">
                                        <i class="bi bi-hdd-stack text-success me-1"></i>Nuestro Tracking Interno (${evInt.length})
                                    </div>
                                    <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">
                                        ${htmlInt}
                                    </div>
                                </div>
                            </div>
                        </div>`;
                })
                .catch(err => {
                    bodyEl.innerHTML = `<div class="alert alert-danger">Error de red: ${escC807(err.message)}</div>`;
                });
            };

            // Cargar contador inicial en segundo plano o cargar la pestaña si está activa en ?tab=c807
            document.addEventListener('DOMContentLoaded', function() {
                const urlParams = new URLSearchParams(window.location.search);
                if (urlParams.get('tab') === 'c807') {
                    cargarEstadosC807Tab(false, 1);
                } else {
                    // Pre-cargar conteo del badge sin bloquear la vista
                    setTimeout(() => {
                        if (!c807LoadedOnce) {
                            cargarEstadosC807Tab(false, 1);
                        }
                    }, 600);
                }
            });
        })();
    </script>
<?php endif; ?>

<?php if ($tieneMailAmericasSV): ?>
    <style>
        .mlasv-kpi-card {
            cursor: pointer;
            border-radius: 10px;
            border: 1.5px solid #e9ecef;
            background: #fff;
            transition: all 0.2s ease;
            user-select: none;
        }
        .mlasv-kpi-card:hover {
            border-color: #2563eb;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.12);
        }
        .mlasv-kpi-card.active {
            border-color: #2563eb;
            background: #eff6ff;
            box-shadow: 0 2px 8px rgba(37, 99, 235, 0.16);
        }
    </style>

    <!-- Modal: Historial Completo MailAmericas SV vs Tracking Interno -->
    <div class="modal fade" id="modalHistoriaMlaSv" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content border-0 shadow">
                <div class="modal-header text-white" style="background: linear-gradient(135deg, #1e3a8a 0%, #2563eb 100%);">
                    <div>
                        <h5 class="modal-title fw-bold mb-0">
                            <i class="bi bi-clock-history me-2"></i>Tracking MailAmericas El Salvador vs Sistema Interno
                        </h5>
                        <small class="opacity-75" id="modalHistoriaMlaSvSubtitulo">Consultando tracking...</small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body bg-light" id="modalHistoriaMlaSvBody">
                    <div class="text-center py-5">
                        <div class="spinner-border text-primary" role="status"></div>
                    </div>
                </div>
                <div class="modal-footer bg-white">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function() {
            const tabContent = document.getElementById('pills-tabContent');
            if (!tabContent) return;

            const BASE_MLA = '<?= RUTA_URL ?>';
            let mlaSvLoadedOnce = false;
            let mlaSvEtapa = 'todos';
            let mlaSvItems = [];
            let mlaSvEstadosDisponibles = [];

            function escMla(s) {
                const d = document.createElement('div');
                d.textContent = s == null ? '' : String(s);
                return d.innerHTML;
            }

            const mlaPane = document.createElement('div');
            mlaPane.className = 'tab-pane fade <?= $paneMlaSv ?>';
            mlaPane.id = 'pills-mla-sv';
            mlaPane.setAttribute('role', 'tabpanel');
            mlaPane.innerHTML = `
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom pt-3 pb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <i class="bi bi-send-check fs-5 text-primary"></i>
                            <span class="fw-bold text-dark">Control de Estados MailAmericas El Salvador (API v2)</span>
                            <span class="badge rounded-pill bg-primary text-white" id="mlaSvHeaderCount">0</span>
                            <small class="text-muted ms-2" id="mlaSvLastRefreshLabel"></small>
                        </div>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <button class="btn btn-sm btn-success fw-semibold d-none" id="btnMlaSvAplicarMasivo" onclick="aplicarEstadosMlaSvSeleccionados()">
                                <i class="bi bi-check2-all me-1"></i>Aplicar Cambios Seleccionados (<span id="mlaSvSelectedCount">0</span>)
                            </button>
                            <button class="btn btn-sm btn-primary fw-semibold d-flex align-items-center gap-1" onclick="cargarEstadosMlaSvTab(true)">
                                <i class="bi bi-arrow-clockwise" id="mlaSvRefreshIcon"></i>
                                <span>Refrescar Estados</span>
                            </button>
                        </div>
                    </div>

                    <div class="card-body pb-3">
                        <div class="row g-2 mb-3" id="mlaSvKpiRow">
                            <div class="col-6 col-md">
                                <div class="mlasv-kpi-card p-2 text-center active" data-etapa="todos" onclick="seleccionarEtapaMlaSv('todos')">
                                    <div class="fs-4 fw-bold text-dark" id="mlaKpiTodos">0</div>
                                    <div class="small text-muted">Todos</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="mlasv-kpi-card p-2 text-center" data-etapa="pendientes" onclick="seleccionarEtapaMlaSv('pendientes')">
                                    <div class="fs-4 fw-bold text-primary" id="mlaKpiPendientes">0</div>
                                    <div class="small text-muted">Con cambio pendiente</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="mlasv-kpi-card p-2 text-center" data-etapa="en_ruta" onclick="seleccionarEtapaMlaSv('en_ruta')">
                                    <div class="fs-4 fw-bold text-info" id="mlaKpiEnRuta">0</div>
                                    <div class="small text-muted">En Ruta / Tránsito</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="mlasv-kpi-card p-2 text-center" data-etapa="entregados" onclick="seleccionarEtapaMlaSv('entregados')">
                                    <div class="fs-4 fw-bold text-success" id="mlaKpiEntregados">0</div>
                                    <div class="small text-muted">Entregados (PF-1)</div>
                                </div>
                            </div>
                            <div class="col-6 col-md">
                                <div class="mlasv-kpi-card p-2 text-center" data-etapa="incidencias" onclick="seleccionarEtapaMlaSv('incidencias')">
                                    <div class="fs-4 fw-bold text-danger" id="mlaKpiIncidencias">0</div>
                                    <div class="small text-muted">Incidencias / Dev.</div>
                                </div>
                            </div>
                        </div>

                        <div class="row g-2 align-items-end mb-3">
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">Nº Orden / Destinatario</label>
                                <input type="text" class="form-control form-control-sm" id="mlaFiltroOrden" placeholder="Buscar orden o cliente..." onkeydown="if(event.key==='Enter') cargarEstadosMlaSvTab(true)">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">Tracking MailAmericas</label>
                                <input type="text" class="form-control form-control-sm" id="mlaFiltroTracking" placeholder="Buscar tracking..." onkeydown="if(event.key==='Enter') cargarEstadosMlaSvTab(true)">
                            </div>
                            <div class="col-md-3 d-flex align-items-center">
                                <div class="form-check form-switch mt-3">
                                    <input class="form-check-input" type="checkbox" id="mlaIncluirFinales" onchange="cargarEstadosMlaSvTab(true)">
                                    <label class="form-check-label small" for="mlaIncluirFinales">Incluir finalizados (Entregado/Cancelado)</label>
                                </div>
                            </div>
                            <div class="col-md-3 text-md-end">
                                <button class="btn btn-sm btn-outline-primary" onclick="cargarEstadosMlaSvTab(true)">
                                    <i class="bi bi-funnel me-1"></i>Consultar API
                                </button>
                                <button class="btn btn-sm btn-outline-success ms-1" onclick="seleccionarTodosPendientesMlaSv()" title="Marcar todos los pedidos que tienen un estado nuevo en MailAmericas">
                                    <i class="bi bi-check-square me-1"></i>Marcar pendientes
                                </button>
                            </div>
                        </div>

                        <div id="mlaSvAlerts"></div>

                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:36px;"><input type="checkbox" class="form-check-input" id="mlaChkAll" onchange="toggleSelectAllMlaSv(this)"></th>
                                        <th>Orden / Destinatario</th>
                                        <th>Tracking / Etiqueta</th>
                                        <th>Estado Interno Actual</th>
                                        <th>Último Evento MailAmericas (v2)</th>
                                        <th style="min-width:190px;">Estado a Aplicar</th>
                                        <th class="text-end">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody id="mlaSvTableBody">
                                    <tr><td colspan="7" class="text-center text-muted py-4">Presiona <strong>Refrescar Estados</strong> o entra a esta pestaña para consultar la API de MailAmericas.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            `;
            tabContent.appendChild(mlaPane);

            window.seleccionarEtapaMlaSv = function(etapa) {
                mlaSvEtapa = etapa;
                document.querySelectorAll('#mlaSvKpiRow .mlasv-kpi-card').forEach(c => {
                    c.classList.toggle('active', c.dataset.etapa === etapa);
                });
                cargarEstadosMlaSvTab(true);
            };

            window.cargarEstadosMlaSvTab = function(forceRefresh) {
                if (mlaSvLoadedOnce && !forceRefresh) return;
                const tbody = document.getElementById('mlaSvTableBody');
                const icon  = document.getElementById('mlaSvRefreshIcon');
                const alerts = document.getElementById('mlaSvAlerts');
                if (icon) icon.classList.add('spin-icon');
                if (tbody) tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>Consultando eventos en vivo en MailAmericas El Salvador...</td></tr>';

                const params = new URLSearchParams();
                params.set('etapa', mlaSvEtapa);
                const ord = document.getElementById('mlaFiltroOrden')?.value.trim() || '';
                const trk = document.getElementById('mlaFiltroTracking')?.value.trim() || '';
                const inc = document.getElementById('mlaIncluirFinales')?.checked ? '1' : '0';
                if (ord) params.set('order_number', ord);
                if (trk) params.set('tracking_number', trk);
                params.set('incluir_finales', inc);

                fetch(BASE_MLA + 'logistica/listarEstadosMailAmericasSV?' + params.toString(), { credentials: 'same-origin' })
                    .then(r => r.json())
                    .then(data => {
                        mlaSvLoadedOnce = true;
                        if (!data.success) {
                            tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">${escMla(data.message || 'Error al consultar')}</td></tr>`;
                            return;
                        }
                        mlaSvItems = data.items || [];
                        mlaSvEstadosDisponibles = data.estados_disponibles || [];
                        const k = data.kpis || {};
                        document.getElementById('mlaKpiTodos').textContent = k.todos ?? 0;
                        document.getElementById('mlaKpiPendientes').textContent = k.pendientes ?? 0;
                        document.getElementById('mlaKpiEnRuta').textContent = k.en_ruta ?? 0;
                        document.getElementById('mlaKpiEntregados').textContent = k.entregados ?? 0;
                        document.getElementById('mlaKpiIncidencias').textContent = k.incidencias ?? 0;
                        document.getElementById('mlaSvHeaderCount').textContent = mlaSvItems.length;
                        const badgeTab = document.getElementById('badgeMlaSvCount');
                        if (badgeTab) badgeTab.textContent = (k.pendientes > 0) ? k.pendientes : (k.todos ?? 0);
                        document.getElementById('mlaSvLastRefreshLabel').textContent = data.last_refresh ? ('Actualizado: ' + data.last_refresh) : '';

                        if (alerts) {
                            alerts.innerHTML = (data.api_warnings && data.api_warnings.length > 0)
                                ? `<div class="alert alert-warning py-2 small"><i class="bi bi-exclamation-triangle me-1"></i>${escMla(data.api_warnings.join(' | '))}</div>`
                                : '';
                        }
                        renderMlaSvTable();
                    })
                    .catch(err => {
                        tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">Error de red: ${escMla(err.message)}</td></tr>`;
                    })
                    .finally(() => {
                        if (icon) icon.classList.remove('spin-icon');
                    });
            };

            function renderMlaSvTable() {
                const tbody = document.getElementById('mlaSvTableBody');
                document.getElementById('mlaChkAll').checked = false;
                actualizarContadorSeleccionMlaSv();

                if (!mlaSvItems.length) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No hay pedidos de MailAmericas El Salvador que coincidan con este filtro.</td></tr>';
                    return;
                }

                const estOptions = (selectedId) => {
                    let html = '<option value="">— Mantener actual —</option>';
                    mlaSvEstadosDisponibles.forEach(e => {
                        const sel = (selectedId && Number(selectedId) === Number(e.id)) ? 'selected' : '';
                        html += `<option value="${e.id}" ${sel}>${escMla(e.nombre_estado)}</option>`;
                    });
                    return html;
                };

                tbody.innerHTML = mlaSvItems.map(it => {
                    const rowClass = it.tiene_cambio_pendiente ? 'table-primary bg-opacity-10' : '';
                    const eventoHtml = it.ultimo_evento_codigo
                        ? `<div>
                               <span class="badge bg-dark me-1">${escMla(it.ultimo_evento_codigo)}</span>
                               ${it.ultimo_evento_categoria ? `<span class="badge bg-light text-dark border">${escMla(it.ultimo_evento_categoria)}</span>` : ''}
                           </div>
                           <div class="small mt-1">${escMla(it.ultimo_evento_desc || '')}</div>
                           <div class="text-muted" style="font-size:0.74rem;">${escMla(it.ultimo_evento_fecha || '')}${it.ultimo_evento_location ? ' · ' + escMla(it.ultimo_evento_location) : ''}</div>
                           ${it.received_by ? `<div class="small text-success"><i class="bi bi-person-check me-1"></i>${escMla(it.received_by)}</div>` : ''}
                           ${it.delivery_proof_link ? `<div class="mt-1"><a href="${escMla(it.delivery_proof_link)}" target="_blank" rel="noopener" class="badge bg-success text-decoration-none"><i class="bi bi-image me-1"></i>Ver POD</a></div>` : ''}`
                        : '<span class="text-muted small">Sin eventos reportados aún</span>';

                    return `
                    <tr class="${rowClass}">
                        <td>
                            <input type="checkbox" class="form-check-input mla-sv-chk"
                                   data-id="${it.id}"
                                   data-pendiente="${it.tiene_cambio_pendiente ? '1' : '0'}"
                                   onchange="actualizarContadorSeleccionMlaSv()">
                        </td>
                        <td>
                            <div class="fw-bold">#${escMla(it.numero_orden)}</div>
                            <div class="small">${escMla(it.destinatario)}</div>
                            ${it.ubicacion ? `<div class="text-muted" style="font-size:0.74rem;">${escMla(it.ubicacion)}</div>` : ''}
                        </td>
                        <td>
                            <div><code class="small">${escMla(it.tracking_number)}</code></div>
                            ${it.has_label ? `<a href="${BASE_MLA}logistica/descargarEtiquetaMailAmericasSV/${it.id}" target="_blank" class="btn btn-xs btn-outline-danger py-0 px-2 mt-1" style="font-size:0.72rem;"><i class="bi bi-file-earmark-pdf me-1"></i>Etiqueta PDF</a>` : ''}
                        </td>
                        <td><span class="badge bg-secondary">${escMla(it.estado_actual)}</span></td>
                        <td>${eventoHtml}</td>
                        <td>
                            <select class="form-select form-select-sm mla-sv-sel-estado" id="mlaSelEst_${it.id}">
                                ${estOptions(it.tiene_cambio_pendiente ? it.estado_sugerido_id : '')}
                            </select>
                            ${it.tiene_cambio_pendiente ? `<div class="text-primary mt-1" style="font-size:0.72rem;"><i class="bi bi-stars me-1"></i>Sugerido: <strong>${escMla(it.estado_sugerido_nombre || '')}</strong></div>` : ''}
                        </td>
                        <td class="text-end">
                            <div class="btn-group btn-group-sm">
                                <button class="btn btn-outline-primary" onclick="verHistoriaMlaSv(${it.id})" title="Ver historial completo MailAmericas vs Interno">
                                    <i class="bi bi-clock-history"></i>
                                </button>
                                <button class="btn btn-outline-success" onclick="aplicarEstadoSingleMlaSv(${it.id})" title="Aplicar estado al pedido y notificar">
                                    <i class="bi bi-check-lg"></i>
                                </button>
                            </div>
                        </td>
                    </tr>`;
                }).join('');
            }

            window.toggleSelectAllMlaSv = function(master) {
                document.querySelectorAll('.mla-sv-chk').forEach(c => c.checked = master.checked);
                actualizarContadorSeleccionMlaSv();
            };

            window.seleccionarTodosPendientesMlaSv = function() {
                document.querySelectorAll('.mla-sv-chk').forEach(c => {
                    c.checked = (c.dataset.pendiente === '1');
                });
                actualizarContadorSeleccionMlaSv();
            };

            window.actualizarContadorSeleccionMlaSv = function() {
                const count = document.querySelectorAll('.mla-sv-chk:checked').length;
                const btn = document.getElementById('btnMlaSvAplicarMasivo');
                const sp  = document.getElementById('mlaSvSelectedCount');
                if (sp) sp.textContent = count;
                if (btn) btn.classList.toggle('d-none', count === 0);
            };

            function buildCambioPayload(idPedido) {
                const item = mlaSvItems.find(x => Number(x.id) === Number(idPedido));
                const selVal = document.getElementById('mlaSelEst_' + idPedido)?.value || '';
                const obs = item && item.ultimo_evento_codigo
                    ? `[${item.ultimo_evento_codigo}] ${item.ultimo_evento_desc || ''}${item.delivery_proof_link ? ' (POD: ' + item.delivery_proof_link + ')' : ''}`
                    : '';
                return {
                    id_pedido: Number(idPedido),
                    tracking_number: item ? item.tracking_number : '',
                    id_estado_nuevo: selVal ? Number(selVal) : 0,
                    observaciones: obs
                };
            }

            window.aplicarEstadoSingleMlaSv = function(idPedido) {
                enviarCambiosMlaSv([buildCambioPayload(idPedido)]);
            };

            window.aplicarEstadosMlaSvSeleccionados = function() {
                const checked = Array.from(document.querySelectorAll('.mla-sv-chk:checked'));
                if (!checked.length) return;
                const cambios = checked.map(c => buildCambioPayload(c.dataset.id));
                enviarCambiosMlaSv(cambios);
            };

            function enviarCambiosMlaSv(cambios) {
                Swal.fire({
                    title: 'Sincronizando estados...',
                    text: `Actualizando ${cambios.length} pedido(s) y enviando notificaciones...`,
                    allowOutsideClick: false,
                    didOpen: () => Swal.showLoading()
                });
                fetch(BASE_MLA + 'logistica/aplicarEstadosMailAmericasSV', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ cambios })
                })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        Swal.fire({ icon: 'success', title: '¡Sincronizado!', text: data.message, timer: 2200, showConfirmButton: false })
                            .then(() => cargarEstadosMlaSvTab(true));
                    } else {
                        Swal.fire({ icon: 'error', title: 'Aviso', text: data.message || 'No se pudieron aplicar los cambios.' });
                    }
                })
                .catch(err => Swal.fire({ icon: 'error', title: 'Error de red', text: err.message }));
            }

            window.verHistoriaMlaSv = function(idPedido) {
                const modalEl = document.getElementById('modalHistoriaMlaSv');
                const subEl   = document.getElementById('modalHistoriaMlaSvSubtitulo');
                const bodyEl  = document.getElementById('modalHistoriaMlaSvBody');
                subEl.textContent = 'Consultando API v2 de MailAmericas...';
                bodyEl.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-primary"></div></div>';
                new bootstrap.Modal(modalEl).show();

                fetch(BASE_MLA + 'logistica/consultarEventosMailAmericasSV/' + idPedido, { credentials: 'same-origin' })
                    .then(r => r.json())
                    .then(data => {
                        if (!data.success) {
                            bodyEl.innerHTML = `<div class="alert alert-danger">${escMla(data.message || 'Error')}</div>`;
                            return;
                        }
                        subEl.textContent = `Orden #${data.numero_orden} · ${data.destinatario} · Tracking: ${data.tracking_number}`;
                        const evMla = data.eventos_mla || [];
                        const evInt = data.historial_interno || [];

                        const htmlMla = evMla.length === 0
                            ? '<p class="text-muted small p-3 mb-0">Sin eventos reportados aún en MailAmericas.</p>'
                            : '<div class="list-group list-group-flush">' + evMla.map(ev => `
                                <div class="list-group-item px-3 py-2">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <span class="badge bg-dark me-1">${escMla(ev.code || '')}</span>
                                            <span class="badge bg-light text-dark border">${escMla(ev.category_es || ev.category || '')}</span>
                                        </div>
                                        <small class="text-muted">${escMla(ev.date || '')}</small>
                                    </div>
                                    <div class="small mt-1">${escMla(ev.description_es || ev.description || '')}</div>
                                    ${ev.location ? `<div class="text-muted small"><i class="bi bi-geo-alt me-1"></i>${escMla(ev.location)}</div>` : ''}
                                    ${ev.received_by ? `<div class="text-success small"><i class="bi bi-person-check me-1"></i>Recibido por: ${escMla(ev.received_by)}</div>` : ''}
                                    ${ev.delivery_proof_link ? `<div class="mt-1"><a href="${escMla(ev.delivery_proof_link)}" target="_blank" rel="noopener" class="btn btn-xs btn-outline-success py-0 px-2"><i class="bi bi-image me-1"></i>Ver Prueba de Entrega (POD)</a></div>` : ''}
                                </div>`).join('') + '</div>';

                        const htmlInt = evInt.length === 0
                            ? '<p class="text-muted small p-3 mb-0">Sin historial interno registrado.</p>'
                            : '<div class="list-group list-group-flush">' + evInt.map(hi => `
                                <div class="list-group-item px-3 py-2">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="badge bg-primary">${escMla(hi.nombre_estado || '')}</span>
                                        <small class="text-muted">${escMla(hi.created_at || '')}</small>
                                    </div>
                                    ${hi.observaciones ? `<div class="small mt-1">${escMla(hi.observaciones)}</div>` : ''}
                                    ${hi.usuario_nombre ? `<div class="text-muted" style="font-size:0.72rem;">Por: ${escMla(hi.usuario_nombre)}</div>` : ''}
                                </div>`).join('') + '</div>';

                        bodyEl.innerHTML = `
                            <div class="row g-3">
                                <div class="col-md-7">
                                    <div class="card border-0 shadow-sm h-100">
                                        <div class="card-header bg-white fw-bold small"><i class="bi bi-cloud-download text-primary me-1"></i>Eventos en MailAmericas (${evMla.length})</div>
                                        <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">${htmlMla}</div>
                                    </div>
                                </div>
                                <div class="col-md-5">
                                    <div class="card border-0 shadow-sm h-100">
                                        <div class="card-header bg-white fw-bold small"><i class="bi bi-hdd-stack text-success me-1"></i>Nuestro Tracking Interno (${evInt.length})</div>
                                        <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">${htmlInt}</div>
                                    </div>
                                </div>
                            </div>`;
                    })
                    .catch(err => {
                        bodyEl.innerHTML = `<div class="alert alert-danger">Error de red: ${escMla(err.message)}</div>`;
                    });
            };

            document.addEventListener('DOMContentLoaded', function() {
                const urlParams = new URLSearchParams(window.location.search);
                if (urlParams.get('tab') === 'mailamericas_sv') {
                    cargarEstadosMlaSvTab(true);
                } else {
                    setTimeout(() => {
                        if (!mlaSvLoadedOnce) {
                            cargarEstadosMlaSvTab(true);
                        }
                    }, 800);
                }
            });
        })();
    </script>
<?php endif; ?>

<?php if ($tieneHLExpress): ?>
    <?php
    $hlPanelMode = 'dashboard';
    include __DIR__ . '/partials/hlexpress_reenvio_panel.php';
    ?>
<?php endif; ?>

<?php if ($tieneDovExpress): ?>
    <?php
    $dovPanelMode = 'dashboard';
    include __DIR__ . '/partials/dovexpress_reenvio_panel.php';
    include __DIR__ . '/partials/dovexpress_estados_panel.php';
    ?>
<?php endif; ?>