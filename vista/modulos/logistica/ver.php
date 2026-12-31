<?php
require_once "controlador/logistica.php";
require_once __DIR__ . '/../../../utils/permissions.php';

// Instanciar controlador
$controller = new LogisticaController();

// Obtener ID del URL (proporcionado por EnlacesController en $parametros)
$idPedido = $parametros[0] ?? null;

// Obtener datos
$datos = $controller->obtenerDatosPedido($idPedido);

// Si no hay datos (no existe o no autorizado), redirigir
if (!$idPedido || !$datos) {
    echo "<script>window.location.href='".RUTA_URL."logistica/dashboard';</script>";
    exit;
}

$pedido = $datos['pedido'];
$historialCambios = $datos['historial'] ?? [];
$estadosDisponibles = $datos['estados'] ?? [];

require_once "modelo/forwarding.php";
$forwardingHL = ForwardingModel::obtenerLogForwardingExitoso($pedido['id'], 'hlexpress');
$esHLExpress = ($forwardingHL !== null);
$podsPedido = ForwardingModel::obtenerPodsPorPedido((int)$pedido['id'], $pedido['numero_traking'] ?? null);

// Detectar si el último intento de forwarding a HL Express falló (para respaldo legacy)
$hlUltimoLogFallido = null;
$hlEstadoPedido = null;
$puedeGestionarHLVer = false;
try {
    require_once __DIR__ . '/../../../services/HLExpressPendingForwardingService.php';
    if (!isset($dbVer)) {
        $dbVer = (new Conexion())->conectar();
    }
    $userIdVer = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
    $puedeGestionarHLVer = isSuperAdmin() || tieneAccesoHLExpress($userIdVer);
    $hlEstadoPedido = HLExpressPendingForwardingService::obtenerEstadoPedido($dbVer, (int)$pedido['id']);
} catch (Throwable $eHlVer) {
    error_log('logistica/ver HL Express error: ' . $eHlVer->getMessage());
}

if (!$esHLExpress) {
    // Solo mostrar reintento legacy si no entró en estado gestionado por HLExpressPendingForwardingService
    try {
        if (!isset($dbVer)) {
            $dbVer = (new Conexion())->conectar();
        }
        $stmtUlt = $dbVer->prepare("
            SELECT fl.status, fl.error_message, fl.created_at
            FROM forwarding_log fl
            INNER JOIN forwarding_rules fr ON fr.id = fl.id_rule
            INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
            WHERE fl.id_pedido = :pid AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
            ORDER BY fl.created_at DESC
            LIMIT 1
        ");
        $stmtUlt->execute([':pid' => (int)$pedido['id']]);
        $lastLog = $stmtUlt->fetch(PDO::FETCH_ASSOC);
        if ($lastLog && $lastLog['status'] !== 'success') {
            $hlUltimoLogFallido = $lastLog;
        }
    } catch (Exception $eVer) { /* silently */ }
}

// Detectar estado de reenvío DovExpress para este pedido
$dovEstadoPedido = null;
$puedeGestionarDovVer = false;
try {
    require_once __DIR__ . '/../../../services/DovExpressPendingForwardingService.php';
    if (!isset($dbVer)) {
        $dbVer = (new Conexion())->conectar();
    }
    $userIdVer = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
    $puedeGestionarDovVer = isSuperAdmin() || tieneAccesoDovExpress($userIdVer);
    $dovEstadoPedido = DovExpressPendingForwardingService::obtenerEstadoPedido($dbVer, (int)$pedido['id']);
} catch (Throwable $eDovVer) {
    error_log('logistica/ver DovExpress error: ' . $eDovVer->getMessage());
}

// Crear un mapa de ID => Nombre para registros antiguos
$mapaEstados = [];
foreach ($estadosDisponibles as $e) {
    $mapaEstados[$e['id']] = $e['nombre_estado'];
}

// Constantes de color semántico (definidas aquí porque ver.php puede cargarse de forma independiente)
if (!defined('CLR_LOGISTICA'))  define('CLR_LOGISTICA',  'background:#3498db;color:#fff');
if (!defined('CLR_TRANSITO'))   define('CLR_TRANSITO',   'background:#2ecc71;color:#212529');
if (!defined('CLR_COMPLETADO')) define('CLR_COMPLETADO', 'background:#27ae60;color:#fff');
if (!defined('CLR_EXCEPCION'))  define('CLR_EXCEPCION',  'background:#f39c12;color:#212529');
if (!defined('CLR_FALLO'))      define('CLR_FALLO',      'background:#c0392b;color:#fff');
if (!defined('CLR_CRITICO'))    define('CLR_CRITICO',    'background:#e74c3c;color:#fff');
if (!defined('CLR_GRIS'))       define('CLR_GRIS',       'background:#95a5a6;color:#212529');

// Mapa de colores — 17 estados de estados_pedidos
// ORDEN IMPORTA: claves específicas primero
$estadoColores = [
    'DEVOLUCION'            => CLR_FALLO,      // #15 Devolución – entregado a bodega
    'DEVUELTO'              => CLR_FALLO,      // #7  Devuelto
    'PENDIENTE RECOLECCION' => CLR_EXCEPCION,  // #11 Pendiente recolección por mensajería
    'RECOLECTADO'           => CLR_LOGISTICA,  // #12 Recolectado por mensajería
    'TRASLADO'              => CLR_LOGISTICA,  // #13 Traslado a punto de distribución
    'DOMICILIO CERRADO'     => CLR_EXCEPCION,  // #5  Domicilio cerrado
    'DOMICILIO NO'          => CLR_EXCEPCION,  // #8  Domicilio no encontrado
    'NO HAY QUIEN'          => CLR_EXCEPCION,  // #6  No hay quien reciba en domicilio
    'NO PUEDE PAGAR'        => CLR_FALLO,      // #10 No puede pagar recaudo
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
    'DOMICILIO'             => CLR_EXCEPCION,
    'PENDIENTE'             => CLR_EXCEPCION,
    'EN_ESPERA'             => CLR_GRIS,
    'TRANSITO'              => CLR_TRANSITO,
    'VENDIDO'               => CLR_COMPLETADO,
];

function getBadgeColor($estado, $map) {
    if (empty($estado)) return CLR_GRIS;
    $upper = strtoupper($estado);
    // strtoupper() no convierte acentos UTF-8; los normalizamos con strtr
    $norm = strtr($upper, [
        'á'=>'A','é'=>'E','í'=>'I','ó'=>'O','ú'=>'U','ü'=>'U','ñ'=>'N',
        'Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U','Ñ'=>'N',
    ]);
    foreach ($map as $key => $val) {
        if (strpos($norm, $key) !== false) return $val;
    }
    return CLR_GRIS;
}

$badgeColor = getBadgeColor($pedido['nombre_estado'], $estadoColores);

// --- Lógica de Alerta de Fecha de Entrega ---
$fechaAlertaBadge = '';
$fechaAlertaLabel = '';
$fechaBadgeColor = 'secondary';
$fechaEntregaRaw = $pedido['fecha_entrega'] ?? null;

if (!empty($fechaEntregaRaw)) {
    $hoy = new DateTime(date('Y-m-d'));
    $entrega = new DateTime($fechaEntregaRaw);
    $intervalo = $hoy->diff($entrega);
    $dias = (int)$intervalo->format('%r%a');

    if (strtoupper($pedido['nombre_estado']) === 'ENTREGADO') {
       $fechaBadgeColor = 'outline-success';
       $fechaAlertaLabel = 'Entregado';
       $fechaSubLabel = 'Fecha de entrega registrada';
    } elseif ($dias === 0) {
        $fechaBadgeColor = 'danger';
        $fechaAlertaLabel = '¡HOY!';
        $fechaSubLabel = 'Entrega estimada durante el día';
    } elseif ($dias === 1) {
        $fechaBadgeColor = 'warning text-dark';
        $fechaAlertaLabel = '¡MAÑANA!';
        $fechaSubLabel = 'Entrega programada para mañana';
    } elseif ($dias > 1) {
        $fechaBadgeColor = 'success';
        $fechaAlertaLabel = 'PROGRAMADO';
        $fechaSubLabel = 'Entrega programada para esta fecha';
    } elseif ($dias < 0) {
        $fechaBadgeColor = 'danger';
        $fechaAlertaLabel = 'ATRASADO';
        $fechaSubLabel = 'La entrega se encuentra demorada';
    }
} else {
    $fechaAlertaLabel = 'No programada';
    $fechaSubLabel = 'Pendiente de definir fecha';
}

// ¿El pedido tiene coordenadas válidas?
$hasCoords = !empty($pedido['latitud']) && !empty($pedido['longitud'])
             && (float)$pedido['latitud'] != 0 && (float)$pedido['longitud'] != 0;


include("vista/includes/header.php"); 
?>

<div class="container-fluid py-4">
    
    <!-- Header Page -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3 mb-0 text-gray-800">
                <i class="bi bi-file-text me-2"></i>Detalle del Pedido #<?= htmlspecialchars($pedido['numero_orden']) ?>
            </h1>
            <p class="text-muted mb-0">Gestiona y revisa el historial de este pedido.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge fs-6 px-3 py-2 align-self-center" style="<?= $badgeColor ?>"><?= htmlspecialchars($pedido['nombre_estado'] ?? 'Desconocido') ?></span>

            <?php if ($esHLExpress): ?>
                <span class="badge bg-dark text-white fs-6 px-3 py-2 align-self-center">
                    <i class="bi bi-truck me-1 text-warning"></i> HL Express
                </span>
            <?php elseif (($hlEstadoPedido['status'] ?? '') === 'scheduled' && $puedeGestionarHLVer): ?>
                <button type="button" class="btn align-self-center fw-semibold"
                        style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;"
                        onclick="if (window.HLExpressReenvio && window._hlPedidoDetalle) HLExpressReenvio.abrirModalEditar(window._hlPedidoDetalle);"
                        title="Programado para corte automático HL Express">
                    <i class="bi bi-clock-fill me-1"></i> Corte HL: <?= htmlspecialchars((string)($hlEstadoPedido['scheduled_local_label'] ?? 'Programado')) ?>
                </button>
            <?php elseif (($hlEstadoPedido['status'] ?? '') === 'pending' && $puedeGestionarHLVer): ?>
                <button type="button" class="btn btn-danger align-self-center"
                        onclick="if (window.HLExpressReenvio && window._hlPedidoDetalle) HLExpressReenvio.abrirModalEditar(window._hlPedidoDetalle);">
                    <i class="bi bi-pencil-square me-1"></i> Editar y Reenviar (HL Express)
                </button>
                <button type="button" class="btn btn-outline-danger align-self-center"
                        onclick="if (window.HLExpressReenvio) HLExpressReenvio.reenviarUno(<?= (int)$pedido['id'] ?>, '<?= htmlspecialchars((string)$pedido['numero_orden'], ENT_QUOTES) ?>');">
                    <i class="bi bi-arrow-clockwise me-1"></i> Reintentar HL Express
                </button>
            <?php elseif ($hlUltimoLogFallido && (isCliente() || isSuperAdmin())): ?>
                <button type="button" class="btn btn-danger align-self-center" id="btnReintentarHL"
                        onclick="reintentarForwardingHL()"
                        title="Último envío a HL Express falló: <?= htmlspecialchars($hlUltimoLogFallido['error_message'] ?? 'Error desconocido') ?>">
                    <i class="bi bi-arrow-clockwise me-1"></i> Reintentar HL Express
                </button>
            <?php endif; ?>

            <?php if (($dovEstadoPedido['status'] ?? '') === 'sent'): ?>
                <span class="badge bg-dark text-white fs-6 px-3 py-2 align-self-center">
                    <i class="bi bi-check-circle-fill me-1 text-success"></i> DovExpress
                </span>
            <?php elseif (($dovEstadoPedido['status'] ?? '') === 'scheduled' && $puedeGestionarDovVer): ?>
                <button type="button" class="btn align-self-center fw-semibold"
                        style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;"
                        onclick="if (window.DovExpressReenvio && window._dovPedidoDetalle) DovExpressReenvio.abrirModalEditar(window._dovPedidoDetalle);"
                        title="Programado para corte automático">
                    <i class="bi bi-clock-fill me-1"></i> Corte: <?= htmlspecialchars((string)($dovEstadoPedido['scheduled_local_label'] ?? 'Programado')) ?>
                </button>
            <?php elseif (($dovEstadoPedido['status'] ?? '') === 'pending' && $puedeGestionarDovVer): ?>
                <button type="button" class="btn btn-danger align-self-center"
                        onclick="if (window.DovExpressReenvio && window._dovPedidoDetalle) DovExpressReenvio.abrirModalEditar(window._dovPedidoDetalle);">
                    <i class="bi bi-pencil-square me-1"></i> Editar y Reenviar (DovExpress)
                </button>
                <button type="button" class="btn btn-outline-danger align-self-center"
                        onclick="if (window.DovExpressReenvio) DovExpressReenvio.reenviarUno(<?= (int)$pedido['id'] ?>, '<?= htmlspecialchars((string)$pedido['numero_orden'], ENT_QUOTES) ?>');">
                    <i class="bi bi-arrow-clockwise me-1"></i> Reintentar DovExpress
                </button>
            <?php endif; ?>


           <?php if ($hasCoords): ?>
               <button type="button" class="btn btn-success align-self-center" data-bs-toggle="modal" data-bs-target="#mapaModal">
                   <i class="bi bi-geo-alt-fill me-1"></i> Ver Ubicación
               </button>
           <?php endif; ?>

           <?php if (!empty($podsPedido)): ?>
               <a href="#cardPodDetalle" class="btn btn-outline-success align-self-center">
                   <i class="bi bi-camera-fill me-1"></i> Ver POD (<?= count($podsPedido) ?>)
               </a>
           <?php endif; ?>

           <?php
           $esEntregadoBloqueadoVer = !isSuperAdmin() && isDeliveredLockedState((int)($pedido['id_estado'] ?? 0));
           $esCerradoVer = in_array(strtoupper(trim((string)($pedido['nombre_estado'] ?? ''))), ['ENTREGADO', 'ENTREGADO - LIQUIDADO', 'ENTREGADO – LIQUIDADO', 'CANCELADO', 'DEVOLUCION COMPLETA', 'LIQUIDADO'], true);
           if (!$esEntregadoBloqueadoVer && (isSuperAdmin() || !$esCerradoVer)):
           ?>
                <button type="button" class="btn btn-warning text-dark align-self-center" data-bs-toggle="modal" data-bs-target="#cambiarEstadoModal">
                    <i class="bi bi-arrow-repeat"></i> Cambiar Estado
                </button>
           <?php endif; ?>

           <a href="<?= RUTA_URL ?>logistica/dashboard" class="btn btn-outline-secondary">
               <i class="bi bi-arrow-left"></i> Volver
           </a>
        </div>
    </div>

    <?php if (($hlEstadoPedido['status'] ?? '') === 'pending' && $puedeGestionarHLVer): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4" style="border-left: 5px solid #dc3545 !important; background: linear-gradient(135deg, #fff5f5 0%, #fee2e2 100%);">
            <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="rounded-circle bg-danger text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:42px;height:42px;">
                        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h6 class="fw-bold text-danger mb-0">Este pedido no fue enviado por reenvío a HL Express</h6>
                            <?php if (!empty($hlEstadoPedido['provider_nombre'])): ?>
                                <span class="badge bg-dark text-warning"><?= htmlspecialchars((string)$hlEstadoPedido['provider_nombre']) ?></span>
                            <?php endif; ?>
                            <span class="badge bg-danger"><?= htmlspecialchars((string)($hlEstadoPedido['estado_reenvio_label'] ?? 'Pendiente')) ?></span>
                            <?php if (!empty($hlEstadoPedido['http_status'])): ?>
                                <span class="badge bg-dark">HTTP <?= (int)$hlEstadoPedido['http_status'] ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="small text-dark fw-semibold mb-1">
                            <?= htmlspecialchars((string)($hlEstadoPedido['motivo_resumen'] ?? '')) ?>
                        </div>
                        <?php if (!empty($hlEstadoPedido['campos_sugeridos_labels'])): ?>
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                <span class="small text-muted me-1">Campos sugeridos a corregir:</span>
                                <?php foreach ($hlEstadoPedido['campos_sugeridos_labels'] as $lblSug): ?>
                                    <span class="badge bg-warning text-dark"><?= htmlspecialchars((string)$lblSug) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($hlEstadoPedido['alertas_productos'])): ?>
                            <div class="mt-1">
                                <?php foreach ($hlEstadoPedido['alertas_productos'] as $alProd): ?>
                                    <div class="small fw-semibold text-danger"><i class="bi bi-box-seam me-1"></i><?= htmlspecialchars((string)$alProd) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($hlEstadoPedido['respuesta_integracion']) && $hlEstadoPedido['respuesta_integracion'] !== ($hlEstadoPedido['motivo_resumen'] ?? '')): ?>
                            <div class="mt-2">
                                <a class="small text-danger fw-semibold text-decoration-underline" data-bs-toggle="collapse" href="#verHlRespTech">Ver respuesta técnica completa</a>
                                <div class="collapse mt-1" id="verHlRespTech">
                                    <pre class="bg-white border rounded p-2 small mb-0 text-dark" style="white-space:pre-wrap;max-height:130px;overflow:auto;"><?= htmlspecialchars((string)$hlEstadoPedido['respuesta_integracion']) ?></pre>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                    <button type="button" class="btn btn-danger btn-sm fw-semibold"
                            onclick="if (window.HLExpressReenvio && window._hlPedidoDetalle) HLExpressReenvio.abrirModalEditar(window._hlPedidoDetalle);">
                        <i class="bi bi-pencil-square me-1"></i>Corregir datos y Reenviar
                    </button>
                    <button type="button" class="btn btn-outline-success bg-white btn-sm fw-semibold"
                            onclick="if (window.HLExpressReenvio) HLExpressReenvio.reenviarUno(<?= (int)$pedido['id'] ?>, '<?= htmlspecialchars((string)$pedido['numero_orden'], ENT_QUOTES) ?>');">
                        <i class="bi bi-send-fill me-1"></i>Reintentar envío ahora
                    </button>
                </div>
            </div>
        </div>
    <?php elseif (($hlEstadoPedido['status'] ?? '') === 'scheduled' && $puedeGestionarHLVer): ?>
        <div class="alert border-0 shadow-sm mb-4" style="border-left: 5px solid #6d28d9 !important; background: linear-gradient(135deg, #f5f3ff 0%, #ede9fe 100%);">
            <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="rounded-circle text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:42px;height:42px;background:#6d28d9;">
                        <i class="bi bi-clock-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h6 class="fw-bold mb-0" style="color:#4c1d95;">Envío programado para HL Express</h6>
                            <?php if (!empty($hlEstadoPedido['provider_nombre'])): ?>
                                <span class="badge bg-dark text-warning"><?= htmlspecialchars((string)$hlEstadoPedido['provider_nombre']) ?></span>
                            <?php endif; ?>
                            <span class="badge" style="background:#6d28d9;color:#fff;">
                                Corte: <?= htmlspecialchars((string)($hlEstadoPedido['scheduled_local_label'] ?? 'Programado')) ?>
                            </span>
                            <?php if (!empty($hlEstadoPedido['scheduled_is_due'])): ?>
                                <span class="badge bg-warning text-dark">Corte vencido — listo para próxima corrida</span>
                            <?php endif; ?>
                        </div>
                        <div class="small text-dark fw-semibold mb-1">
                            Saldrá automáticamente en el corte: <?= htmlspecialchars((string)($hlEstadoPedido['scheduled_local_label'] ?? '—')) ?>.
                            Puedes corregir los datos antes de esa hora sin crear la guía todavía.
                        </div>
                        <?php if (!empty($hlEstadoPedido['campos_sugeridos_labels'])): ?>
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                <span class="small text-danger fw-semibold me-1">⚠️ Revisa antes del corte:</span>
                                <?php foreach ($hlEstadoPedido['campos_sugeridos_labels'] as $lblSug): ?>
                                    <span class="badge bg-warning text-dark"><?= htmlspecialchars((string)$lblSug) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($hlEstadoPedido['alertas_productos'])): ?>
                            <div class="mt-1">
                                <?php foreach ($hlEstadoPedido['alertas_productos'] as $alProd): ?>
                                    <div class="small fw-semibold text-danger"><i class="bi bi-box-seam me-1"></i><?= htmlspecialchars((string)$alProd) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                    <button type="button" class="btn btn-sm fw-semibold text-white" style="background:#6d28d9;"
                            onclick="if (window.HLExpressReenvio && window._hlPedidoDetalle) HLExpressReenvio.abrirModalEditar(window._hlPedidoDetalle);">
                        <i class="bi bi-pencil-square me-1"></i>Corregir datos
                    </button>
                    <button type="button" class="btn btn-outline-success bg-white btn-sm fw-semibold"
                            onclick="if (window.HLExpressReenvio) HLExpressReenvio.reenviarUno(<?= (int)$pedido['id'] ?>, '<?= htmlspecialchars((string)$pedido['numero_orden'], ENT_QUOTES) ?>');">
                        <i class="bi bi-send-fill me-1"></i>Adelantar envío ahora
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (($dovEstadoPedido['status'] ?? '') === 'pending' && $puedeGestionarDovVer): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4" style="border-left: 5px solid #dc3545 !important; background: linear-gradient(135deg, #fff5f5 0%, #fee2e2 100%);">
            <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="rounded-circle bg-danger text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:42px;height:42px;">
                        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h6 class="fw-bold text-danger mb-0">Este pedido no fue enviado por reenvío a DovExpress</h6>
                            <span class="badge bg-danger"><?= htmlspecialchars((string)($dovEstadoPedido['estado_reenvio_label'] ?? 'Pendiente')) ?></span>
                            <?php if (!empty($dovEstadoPedido['http_status'])): ?>
                                <span class="badge bg-dark">HTTP <?= (int)$dovEstadoPedido['http_status'] ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="small text-dark fw-semibold mb-1">
                            <?= htmlspecialchars((string)($dovEstadoPedido['motivo_resumen'] ?? '')) ?>
                        </div>
                        <?php if (!empty($dovEstadoPedido['campos_sugeridos_labels'])): ?>
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                <span class="small text-muted me-1">Campos sugeridos a corregir:</span>
                                <?php foreach ($dovEstadoPedido['campos_sugeridos_labels'] as $lblSug): ?>
                                    <span class="badge bg-warning text-dark"><?= htmlspecialchars((string)$lblSug) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($dovEstadoPedido['respuesta_integracion']) && $dovEstadoPedido['respuesta_integracion'] !== ($dovEstadoPedido['motivo_resumen'] ?? '')): ?>
                            <div class="mt-2">
                                <a class="small text-danger fw-semibold text-decoration-underline" data-bs-toggle="collapse" href="#verDovRespTech">Ver respuesta técnica completa</a>
                                <div class="collapse mt-1" id="verDovRespTech">
                                    <pre class="bg-white border rounded p-2 small mb-0 text-dark" style="white-space:pre-wrap;max-height:130px;overflow:auto;"><?= htmlspecialchars((string)$dovEstadoPedido['respuesta_integracion']) ?></pre>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                    <button type="button" class="btn btn-danger btn-sm fw-semibold"
                            onclick="if (window.DovExpressReenvio && window._dovPedidoDetalle) DovExpressReenvio.abrirModalEditar(window._dovPedidoDetalle);">
                        <i class="bi bi-pencil-square me-1"></i>Corregir datos y Reenviar
                    </button>
                    <button type="button" class="btn btn-outline-success bg-white btn-sm fw-semibold"
                            onclick="if (window.DovExpressReenvio) DovExpressReenvio.reenviarUno(<?= (int)$pedido['id'] ?>, '<?= htmlspecialchars((string)$pedido['numero_orden'], ENT_QUOTES) ?>');">
                        <i class="bi bi-send-fill me-1"></i>Reintentar envío ahora
                    </button>
                </div>
            </div>
        </div>
    <?php elseif (($dovEstadoPedido['status'] ?? '') === 'scheduled' && $puedeGestionarDovVer): ?>
        <div class="alert border-0 shadow-sm mb-4" style="border-left: 5px solid #6d28d9 !important; background: linear-gradient(135deg, #f5f3ff 0%, #ede9fe 100%);">
            <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3">
                <div class="d-flex align-items-start gap-3">
                    <div class="rounded-circle text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:42px;height:42px;background:#6d28d9;">
                        <i class="bi bi-clock-fill fs-5"></i>
                    </div>
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h6 class="fw-bold mb-0" style="color:#4c1d95;">Envío programado para DovExpress</h6>
                            <span class="badge" style="background:#6d28d9;color:#fff;">
                                Corte: <?= htmlspecialchars((string)($dovEstadoPedido['scheduled_local_label'] ?? 'Programado')) ?>
                            </span>
                            <?php if (!empty($dovEstadoPedido['scheduled_is_due'])): ?>
                                <span class="badge bg-warning text-dark">Corte vencido — listo para próxima corrida</span>
                            <?php endif; ?>
                        </div>
                        <div class="small text-dark fw-semibold mb-1">
                            Saldrá automáticamente en el corte: <?= htmlspecialchars((string)($dovEstadoPedido['scheduled_local_label'] ?? '—')) ?>.
                            Puedes corregir los datos antes de esa hora sin crear la guía todavía.
                        </div>
                        <?php if (!empty($dovEstadoPedido['campos_sugeridos_labels'])): ?>
                            <div class="d-flex flex-wrap gap-1 mt-1">
                                <span class="small text-danger fw-semibold me-1">⚠️ Revisa antes del corte:</span>
                                <?php foreach ($dovEstadoPedido['campos_sugeridos_labels'] as $lblSug): ?>
                                    <span class="badge bg-warning text-dark"><?= htmlspecialchars((string)$lblSug) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 flex-shrink-0">
                    <button type="button" class="btn btn-sm fw-semibold text-white" style="background:#6d28d9;"
                            onclick="if (window.DovExpressReenvio && window._dovPedidoDetalle) DovExpressReenvio.abrirModalEditar(window._dovPedidoDetalle);">
                        <i class="bi bi-pencil-square me-1"></i>Corregir datos
                    </button>
                    <button type="button" class="btn btn-outline-success bg-white btn-sm fw-semibold"
                            onclick="if (window.DovExpressReenvio) DovExpressReenvio.reenviarUno(<?= (int)$pedido['id'] ?>, '<?= htmlspecialchars((string)$pedido['numero_orden'], ENT_QUOTES) ?>');">
                        <i class="bi bi-send-fill me-1"></i>Adelantar envío ahora
                    </button>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="row">
        <!-- Columna Izquierda: Información -->
        <div class="col-lg-8 mb-4">
            <div class="card shadow border-0 h-100">
                <div class="card-header bg-primary text-white py-3">
                    <h6 class="m-0 fw-bold"><i class="bi bi-info-circle me-2"></i>Información del Pedido</h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Número de Orden</label>
                            <div class="fs-5 text-dark"><?= htmlspecialchars($pedido['numero_orden']) ?></div>
                        </div>

                         <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Proveedor</label>
                            <div class="text-dark">
                                <i class="bi bi-shop me-1"></i>
                                <?= htmlspecialchars($pedido['proveedor_nombre'] ?? 'No asignado') ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Cliente</label>
                            <div class="text-dark">
                                <i class="bi bi-person me-1"></i>
                                <?= htmlspecialchars($pedido['cliente_nombre'] ?? 'No asignado') ?>
                            </div>
                        </div>

                        <?php if (!empty($pedido['courier_service']) && stripos((string)$pedido['courier_service'], 'c807') === false): ?>
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Courier Service</label>
                            <div class="text-dark">
                                <i class="bi bi-truck me-1"></i>
                                <span class="badge bg-info text-dark fw-semibold"><?= htmlspecialchars($pedido['courier_service']) ?></span>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($pedido['numero_traking']) && canViewTracking()): ?>
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Número de Tracking</label>
                            <div class="text-dark d-flex align-items-center gap-2">
                                <i class="bi bi-upc-scan me-1 text-primary"></i>
                                <span class="badge bg-primary fs-6 fw-semibold px-3 py-2 font-monospace">
                                    <?= htmlspecialchars($pedido['numero_traking']) ?>
                                </span>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0"
                                    onclick="navigator.clipboard.writeText('<?= htmlspecialchars($pedido['numero_traking'], ENT_QUOTES) ?>').then(()=>this.innerHTML='<i class=\'bi bi-check\' ></i>').catch(()=>{})"
                                    title="Copiar número de tracking">
                                    <i class="bi bi-clipboard"></i>
                                </button>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Fecha Creación</label>
                            <div><?= date('d/m/Y H:i', strtotime($pedido['fecha_ingreso'])) ?></div>
                        </div>

                        <?php if (!empty($pedido['fecha_liquidacion'])): ?>
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Fecha de Liquidación</label>
                            <div class="fw-bold text-success">
                                <i class="bi bi-check-circle-fill me-1"></i>
                                <?= date('d/m/Y', strtotime($pedido['fecha_liquidacion'])) ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Destinatario</label>
                            <div class="fw-bold"><?= htmlspecialchars($pedido['destinatario']) ?></div>
                        </div>
                        <div class="col-md-6">
                            <label class="small text-muted fw-bold text-uppercase">Teléfono</label>
                            <div><?= htmlspecialchars($pedido['telefono']) ?></div>
                        </div>

                        <div class="col-12">
                            <label class="small text-muted fw-bold text-uppercase">Comentario del Pedido</label>
                            <div class="p-3 bg-light rounded border mt-1">
                                <?php if (!empty($pedido['comentario'])): ?>
                                    <i class="bi bi-chat-left-text me-1 text-secondary"></i>
                                    <?= nl2br(htmlspecialchars($pedido['comentario'])) ?>
                                <?php else: ?>
                                    <span class="text-muted fst-italic">Sin comentarios registrados.</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-12">
                            <hr class="my-2">
                        </div>

                        <?php if (!empty($pedido['recoleccion'])): ?>
                        <div class="col-12 mb-3">
                            <?php 
                            $recoleccion = $pedido['recoleccion'];
                            include __DIR__ . '/../pedidos/tarjeta_recoleccion_detalle.php'; 
                            ?>
                        </div>
                        <?php endif; ?>
                        
                        <div class="col-12 mt-1">
                            <label class="small text-muted fw-bold text-uppercase">Dirección de Entrega</label>
                            <div class="p-3 bg-light rounded border">
                                <div class="mb-1">
                                    <?= htmlspecialchars($pedido['direccion'] ?? 'Sin dirección específica') ?>
                                </div>
                                <?php
                                    // Resolver nombres geográficos desde IDs FK
                                    $nomPais = $nomDepto = $nomMuni = $nomBarrio = null;

                                    // ── Prioridad 0: campos libres de dirección especial ──────────────
                                    // Si el pedido viene con texto libre (pedidos internacionales / sin CP
                                    // homologado), usarlos directamente como nombre del depto/muni.
                                    if (!empty($pedido['departmentName']))   $nomDepto  = $pedido['departmentName'];
                                    if (!empty($pedido['municipalitiesName'])) $nomMuni  = $pedido['municipalitiesName'];

                                    try {
                                        $dbTmp = (new Conexion())->conectar();
                                        // 1. Priorizar siempre id_pais del pedido
                                        if (!empty($pedido['id_pais'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM paises WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => (int)$pedido['id_pais']]);
                                            $nomPais = $st->fetchColumn() ?: null;
                                        }
                                        // 2. Fallback por moneda solo si id_pais no viene definido
                                        if (!$nomPais && !empty($pedido['id_moneda'])) {
                                            $st = $dbTmp->prepare("SELECT p.nombre FROM paises p WHERE p.id_moneda_local = :m LIMIT 1");
                                            $st->execute([':m' => (int)$pedido['id_moneda']]);
                                            $nomPais = $st->fetchColumn() ?: null;
                                        }
                                        if (!empty($pedido['id_departamento'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM departamentos WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => $pedido['id_departamento']]);
                                            $nomDepto = $st->fetchColumn();
                                        }
                                        if (!empty($pedido['id_municipio'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM municipios WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => $pedido['id_municipio']]);
                                            $nomMuni = $st->fetchColumn();
                                        }
                                        if (!empty($pedido['id_barrio'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM barrios WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => $pedido['id_barrio']]);
                                            $nomBarrio = $st->fetchColumn();
                                        }

                                        // ── Verificar si el CP existe en el catálogo (siempre, independiente del fallback) ──
                                        // Se hace ANTES del bloque de fallback para que $cpFound sea siempre confiable.
                                        $cpFound = false;
                                        $idPaisEfectivo = null;
                                        if (!empty($pedido['codigo_postal'])) {
                                            $cpBruto = strtoupper(trim($pedido['codigo_postal']));
                                            $cpCheckSql = "
                                                SELECT COUNT(*) FROM codigos_postales
                                                WHERE codigo_postal = :cp AND id_departamento IS NOT NULL
                                            ";
                                            // Nivel 0: exacto
                                            $stChk = $dbTmp->prepare($cpCheckSql);
                                            $stChk->execute([':cp' => $cpBruto]);
                                            if ((int)$stChk->fetchColumn() > 0) { $cpFound = true; }

                                            // Nivel 1: con prefijo de país (priorizar id_pais sobre id_moneda)
                                            if (!$cpFound) {
                                                if (!empty($pedido['id_pais'])) {
                                                    $idPaisEfectivo = (int)$pedido['id_pais'];
                                                } elseif (!empty($pedido['id_moneda'])) {
                                                    $stP = $dbTmp->prepare("SELECT id FROM paises WHERE id_moneda_local = :m LIMIT 1");
                                                    $stP->execute([':m' => (int)$pedido['id_moneda']]);
                                                    $idPaisEfectivo = (int)($stP->fetchColumn() ?: 0) ?: null;
                                                }
                                                if ($idPaisEfectivo) {
                                                    require_once __DIR__ . '/../../../services/AddressService.php';
                                                    $cpConPrefijo = AddressService::normalizarCP($pedido['codigo_postal'], $idPaisEfectivo);
                                                    if ($cpConPrefijo !== $cpBruto) {
                                                        $stChk2 = $dbTmp->prepare($cpCheckSql);
                                                        $stChk2->execute([':cp' => $cpConPrefijo]);
                                                        if ((int)$stChk2->fetchColumn() > 0) { $cpFound = true; }
                                                    }
                                                }
                                            }

                                            // Nivel 2: ceros a la izquierda
                                            if (!$cpFound && ctype_digit($cpBruto)) {
                                                $cpPadded = str_pad($cpBruto, 4, '0', STR_PAD_LEFT);
                                                if ($cpPadded !== $cpBruto) {
                                                    $stChk3 = $dbTmp->prepare($cpCheckSql);
                                                    $stChk3->execute([':cp' => $cpPadded]);
                                                    if ((int)$stChk3->fetchColumn() > 0) { $cpFound = true; }
                                                }
                                            }

                                            // Nivel 3: prefijo + ceros
                                            if (!$cpFound && ctype_digit($cpBruto) && $idPaisEfectivo) {
                                                $cpPad2 = AddressService::normalizarCP(str_pad($cpBruto, 4, '0', STR_PAD_LEFT), $idPaisEfectivo);
                                                if ($cpPad2 !== $cpBruto) {
                                                    $stChk4 = $dbTmp->prepare($cpCheckSql);
                                                    $stChk4->execute([':cp' => $cpPad2]);
                                                    if ((int)$stChk4->fetchColumn() > 0) { $cpFound = true; }
                                                }
                                            }
                                        }

                                        // Marcar CP como "no en catálogo" solo si realmente no existe en ningún nivel
                                        $cp_origen_no_homologado = !empty($pedido['codigo_postal']) && !$cpFound;

                                        // ── FALLBACK: rellenar depto/muni si faltan usando la misma búsqueda ──
                                        // Solo para display, no modifica la BD.
                                        if ((!$nomDepto || !$nomMuni || !$nomBarrio) && !empty($pedido['codigo_postal'])) {
                                            $cpSql = "
                                                SELECT d.nombre AS nom_depto,
                                                       mu.nombre AS nom_muni,
                                                       b.nombre AS nom_barrio
                                                FROM codigos_postales cp
                                                LEFT JOIN departamentos d  ON d.id  = cp.id_departamento
                                                LEFT JOIN municipios    mu ON mu.id = cp.id_municipio
                                                LEFT JOIN barrios       b  ON b.id  = cp.id_barrio
                                                WHERE cp.codigo_postal = :cp
                                                  AND cp.id_departamento IS NOT NULL
                                                LIMIT 1
                                            ";

                                            // Nivel 0: exacto
                                            $st = $dbTmp->prepare($cpSql);
                                            $st->execute([':cp' => $cpBruto ?? strtoupper(trim($pedido['codigo_postal']))]);
                                            $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                                            if ($cpRow) {
                                                if (!$nomDepto  && $cpRow['nom_depto'])  $nomDepto  = $cpRow['nom_depto'];
                                                if (!$nomMuni   && $cpRow['nom_muni'])   $nomMuni   = $cpRow['nom_muni'];
                                                if (!$nomBarrio && $cpRow['nom_barrio']) $nomBarrio = $cpRow['nom_barrio'];
                                            }

                                            // Nivel 1: con prefijo
                                            if ((!$nomDepto || !$nomMuni || !$nomBarrio) && $idPaisEfectivo) {
                                                $cpConPrefijo = $cpConPrefijo ?? AddressService::normalizarCP($pedido['codigo_postal'], $idPaisEfectivo);
                                                if ($cpConPrefijo !== ($cpBruto ?? '')) {
                                                    $st = $dbTmp->prepare($cpSql);
                                                    $st->execute([':cp' => $cpConPrefijo]);
                                                    $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                                                    if ($cpRow) {
                                                        if (!$nomDepto  && $cpRow['nom_depto'])  $nomDepto  = $cpRow['nom_depto'];
                                                        if (!$nomMuni   && $cpRow['nom_muni'])   $nomMuni   = $cpRow['nom_muni'];
                                                        if (!$nomBarrio && $cpRow['nom_barrio']) $nomBarrio = $cpRow['nom_barrio'];
                                                    }
                                                }
                                            }
                                        }

                                        // ────────────────────────────────────────────────────────────────

                                        // ── Nivel 4: Geocoding por coordenadas (Nominatim / OpenStreetMap) ─
                                        // Solo si aún faltan depto/municipio Y el pedido tiene coordenadas
                                        // válidas. Es de solo display: no modifica la BD.
                                        if ((!$nomDepto || !$nomMuni) && $hasCoords) {
                                            try {
                                                $lat = (float)$pedido['latitud'];
                                                $lng = (float)$pedido['longitud'];
                                                $geoUrl = "https://nominatim.openstreetmap.org/reverse?"
                                                        . http_build_query([
                                                            'lat'            => $lat,
                                                            'lon'            => $lng,
                                                            'format'         => 'jsonv2',
                                                            'addressdetails' => 1,
                                                            'accept-language'=> 'es',
                                                            'zoom'           => 18,
                                                            'layer'          => 'address',
                                                        ]);
                                                $ctx = stream_context_create([
                                                    'http' => [
                                                        'timeout' => 4,
                                                        'method'  => 'GET',
                                                        'header'  => 'User-Agent: PaqueteriaCZ/1.0 (logistica)',
                                                    ],
                                                ]);
                                                $geoRaw = @file_get_contents($geoUrl, false, $ctx);
                                                if ($geoRaw) {
                                                    $geoJson = json_decode($geoRaw, true);
                                                    if (!empty($geoJson['address'])) {
                                                        $addr = $geoJson['address'];
                                                        $geoCP     = $addr['postcode'] ?? null;
                                                        $geoDepto  = $addr['state'] ?? null;
                                                        $geoMuni   = $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? $addr['municipality'] ?? $addr['county'] ?? null;
                                                        $geoBarrio = $addr['suburb'] ?? $addr['neighbourhood'] ?? null;

                                                        // Si Nominatim devuelve CP: buscarlo en catálogo
                                                        // Aplica tanto cuando no hay CP (empty) como cuando el CP de origen no está homologado
                                                        $cpEnCatalogo = false;
                                                        if ($geoCP && (empty($pedido['codigo_postal']) || !empty($cp_origen_no_homologado))) {
                                                            $stGeoCP = $dbTmp->prepare("
                                                                SELECT d.nombre AS nom_depto, m.nombre AS nom_muni
                                                                FROM codigos_postales cp
                                                                LEFT JOIN departamentos d ON d.id = cp.id_departamento
                                                                LEFT JOIN municipios    m ON m.id = cp.id_municipio
                                                                WHERE cp.codigo_postal = :cp
                                                                  AND cp.activo = 1
                                                                  AND cp.id_departamento IS NOT NULL
                                                                LIMIT 1
                                                            ");
                                                            $stGeoCP->execute([':cp' => strtoupper(trim($geoCP))]);
                                                            $rowGeoCP = $stGeoCP->fetch(PDO::FETCH_ASSOC);

                                                            if ($rowGeoCP) {
                                                                $cpEnCatalogo = true;
                                                                if (!$nomDepto && $rowGeoCP['nom_depto']) $nomDepto = $rowGeoCP['nom_depto'];
                                                                if (!$nomMuni  && $rowGeoCP['nom_muni'])  $nomMuni  = $rowGeoCP['nom_muni'];
                                                            }

                                                            if (empty($pedido['codigo_postal'])) {
                                                                // Sin CP propio → mostrar geocodificado como principal
                                                                $pedido['_cp_geocodificado'] = $geoCP;
                                                                $pedido['_cp_en_catalogo']   = $cpEnCatalogo;
                                                            } else {
                                                                // CP de origen no homologado → guardar como sugerencia secundaria
                                                                $pedido['_cp_sugerido_por_geocoding'] = $geoCP;
                                                                $pedido['_cp_sugerido_en_catalogo']   = $cpEnCatalogo;
                                                            }
                                                        }

                                                        // Depto/Municipio/Barrio de Nominatim como último recurso (texto libre con ✦)
                                                        if (!$nomDepto  && $geoDepto)  $nomDepto  = $geoDepto  . ' ✦';
                                                        if (!$nomMuni   && $geoMuni)   $nomMuni   = $geoMuni   . ' ✦';
                                                        if (!$nomBarrio && $geoBarrio) $nomBarrio = $geoBarrio . ' ✦';
                                                    }
                                                }
                                            } catch(Exception $geoEx) {
                                                // silently continue — el display de coordenadas ya cubre el caso
                                            }
                                        }
                                        // ─────────────────────────────────────────────────────────────────

                                    } catch(Exception $e) {}
                                    // Fallback: zona es campo texto libre en pedidos
                                    if (!$nomBarrio && !empty($pedido['zona'])) $nomBarrio = $pedido['zona'];
                                ?>

                                <div class="row row-cols-2 row-cols-md-4 g-2 mt-1">
                                    <?php if ($nomPais): ?>
                                    <div class="col">
                                        <span class="small text-muted d-block">País</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($nomPais) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['codigo_postal'])): ?>
                                    <div class="col">
                                        <?php if (!empty($cp_origen_no_homologado)): ?>
                                            <span class="small text-muted d-block">Código Postal <span class="text-warning" title="CP recibido del origen, no existe en el catálogo homologado">✦ no en catálogo</span></span>
                                            <span class="fw-semibold text-warning"><?= htmlspecialchars($pedido['codigo_postal']) ?></span>
                                            <?php if (!empty($pedido['_cp_sugerido_por_geocoding'])): ?>
                                                <span class="small d-block mt-1">
                                                    <i class="bi bi-geo-alt text-info me-1"></i>
                                                    <?php if (!empty($pedido['_cp_sugerido_en_catalogo'])): ?>
                                                        <span class="text-success" title="CP sugerido por GPS, existe en catálogo">Sugerido GPS: <strong><?= htmlspecialchars($pedido['_cp_sugerido_por_geocoding']) ?></strong> ✔</span>
                                                    <?php else: ?>
                                                        <span class="text-info" title="CP sugerido por GPS, tampoco existe en catálogo">Sugerido GPS: <strong><?= htmlspecialchars($pedido['_cp_sugerido_por_geocoding']) ?></strong></span>
                                                    <?php endif; ?>
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="small text-muted d-block">Código Postal</span>
                                            <span class="fw-semibold"><?= htmlspecialchars($pedido['codigo_postal']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php elseif (!empty($pedido['_cp_geocodificado'])): ?>
                                    <div class="col">
                                        <?php if (!empty($pedido['_cp_en_catalogo'])): ?>
                                            <span class="small text-muted d-block">Código Postal <span class="text-success" title="Obtenido por GPS y verificado en catálogo">✔ verificado</span></span>
                                            <span class="fw-semibold text-success"><?= htmlspecialchars($pedido['_cp_geocodificado']) ?></span>
                                        <?php else: ?>
                                            <span class="small text-muted d-block">Código Postal <span class="text-warning" title="Obtenido por coordenadas GPS · no existe en el catálogo homologado">✦ no en catálogo</span></span>
                                            <span class="fw-semibold text-warning"><?= htmlspecialchars($pedido['_cp_geocodificado']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($nomDepto): ?>
                                    <div class="col">
                                        <span class="small text-muted d-block">Departamento</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($nomDepto) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($nomMuni): ?>
                                    <div class="col">
                                        <span class="small text-muted d-block">Municipio</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($nomMuni) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($nomBarrio): ?>
                                    <div class="col">
                                        <span class="small text-muted d-block">Barrio / Zona</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($nomBarrio) ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>

                                <?php
                                // Mostrar campos de referencia extra SIEMPRE que tengan dato
                                // (Location y betweenStreets son complementarios a cualquier dirección)
                                $tieneExtras = !empty($pedido['postalCode'])
                                            || !empty($pedido['Location'])
                                            || !empty($pedido['betweenStreets']);
                                ?>
                                <?php if ($tieneExtras): ?>
                                <div class="row row-cols-2 row-cols-md-4 g-2 mt-2 pt-2 border-top">
                                    <?php if (!empty($pedido['postalCode'])): ?>
                                    <div class="col">
                                        <span class="small text-muted d-block">Código Postal (ref.)</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($pedido['postalCode']) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['Location'])): ?>
                                    <div class="col">
                                        <span class="small text-muted d-block">Referencia / Ubicación</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($pedido['Location']) ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['betweenStreets'])): ?>
                                    <div class="col-12">
                                        <span class="small text-muted d-block">Entre Calles</span>
                                        <span class="fw-semibold"><?= htmlspecialchars($pedido['betweenStreets']) ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                            </div>
                        </div>

                        <?php if ($hasCoords): ?>
                        <div class="col-12 mt-2">
                            <label class="small text-muted fw-bold text-uppercase">
                                <i class="bi bi-geo-alt-fill text-danger me-1"></i>Coordenadas GPS
                            </label>
                            <div class="p-0 mt-1 rounded border overflow-hidden position-relative" style="cursor:pointer;" data-bs-toggle="modal" data-bs-target="#mapaModal">
                                <iframe
                                    id="mapaPreview"
                                    src="https://www.openstreetmap.org/export/embed.html?bbox=<?= ((float)$pedido['longitud'] - 0.005) ?>,<?= ((float)$pedido['latitud'] - 0.005) ?>,<?= ((float)$pedido['longitud'] + 0.005) ?>,<?= ((float)$pedido['latitud'] + 0.005) ?>&layer=mapnik&marker=<?= (float)$pedido['latitud'] ?>,<?= (float)$pedido['longitud'] ?>"
                                    width="100%" height="200" frameborder="0"
                                    style="pointer-events:none;display:block;"
                                    title="Mapa de ubicación"
                                    loading="lazy">
                                </iframe>
                                <div class="position-absolute top-0 end-0 m-2">
                                    <span class="badge bg-dark bg-opacity-75">
                                        <i class="bi bi-arrows-fullscreen me-1"></i>Expandir mapa
                                    </span>
                                </div>
                                <div class="position-absolute bottom-0 start-0 m-2">
                                    <span class="badge bg-dark bg-opacity-75">
                                        <i class="bi bi-crosshair me-1"></i>
                                        <?= number_format((float)$pedido['latitud'], 6) ?>, <?= number_format((float)$pedido['longitud'], 6) ?>
                                    </span>
                                </div>
                            </div>
                            <div class="mt-1 d-flex gap-2">
                                <a href="https://www.google.com/maps?q=<?= (float)$pedido['latitud'] ?>,<?= (float)$pedido['longitud'] ?>" target="_blank" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-map me-1"></i>Google Maps
                                </a>
                                <a href="https://waze.com/ul?ll=<?= (float)$pedido['latitud'] ?>,<?= (float)$pedido['longitud'] ?>&navigate=yes" target="_blank" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-signpost-2 me-1"></i>Waze
                                </a>
                                <span class="text-muted small align-self-center ms-auto"><?= number_format((float)$pedido['latitud'], 6) ?>, <?= number_format((float)$pedido['longitud'], 6) ?></span>
                            </div>
                        </div>
                        <?php endif; ?>

                    </div>
                </div>
            </div>
        </div>

        <!-- Columna Derecha: Entrega y Productos -->
        <div class="col-lg-4 mb-4">
            
            <!-- TARJETA DEDICADA: FECHA DE ENTREGA -->
            <div class="card shadow border-0 mb-4 overflow-hidden">
                <div class="card-header bg-<?= explode(' ', $fechaBadgeColor)[0] ?> text-white py-3">
                    <h6 class="m-0 fw-bold"><i class="bi bi-calendar-check me-2"></i>Fecha de Entrega</h6>
                </div>
                <div class="card-body text-center py-4">
                    <?php if (empty($fechaEntregaRaw)): ?>
                        <div class="text-muted">
                            <i class="bi bi-calendar-x fs-1 mb-2 d-block"></i>
                            <span class="fw-bold fs-5">Pendiente de programación</span>
                        </div>
                    <?php else: ?>
                        <div class="mb-2">
                            <span class="badge bg-<?= $fechaBadgeColor ?> rounded-pill px-3 py-2 fs-6 mb-3">
                                <?= $fechaAlertaLabel ?>
                            </span>
                        </div>
                        <div class="display-5 fw-bold text-dark border-bottom pb-2 mb-2 mx-auto" style="max-width: fit-content;">
                            <?= date('d', strtotime($fechaEntregaRaw)) ?>
                        </div>
                        <div class="fs-4 text-uppercase text-muted fw-light">
                            <?= date('M Y', strtotime($fechaEntregaRaw)) ?>
                        </div>
                        <div class="mt-3 small text-secondary">
                             <i class="bi bi-clock me-1"></i> <?= $fechaSubLabel ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card shadow border-0 mb-4 ">
                <div class="card-header bg-success text-white py-3">
                    <h6 class="m-0 fw-bold"><i class="bi bi-box-seam me-2"></i>Productos</h6>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($pedido['productos'])): ?>
                        <div class="p-4 text-center text-muted">No hay productos registrados.</div>
                    <?php else: ?>
                        <ul class="list-group list-group-flush">
                        <?php foreach ($pedido['productos'] as $prod): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <div>
                                    <div class="fw-bold"><?= htmlspecialchars($prod['nombre']) ?></div>
                                    <small class="text-muted">Cant: <?= $prod['cantidad'] ?></small>
                                </div>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                        <div class="card-footer bg-light border-top-0 d-flex justify-content-between align-items-center py-3">
                            <span class="small text-muted fw-bold text-uppercase">Total a Pagar:</span>
                            <span class="fs-4 fw-bold text-primary">
                                <?= htmlspecialchars($pedido['moneda_codigo'] ?? 'GTQ') ?> 
                                <?= number_format($pedido['precio_total_local'] ?? 0, 2) ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($podsPedido)):
                $podGridColClass = count($podsPedido) === 1 ? 'col-12' : 'col-6';
                $podNumeroOrden  = (string)($pedido['numero_orden'] ?? '');
                include __DIR__ . '/../pedidos/tarjeta_pod_detalle.php';
            endif; ?>

            <?php if ($esHLExpress): ?>
            <!-- TARJETA DEDICADA: NOVEDADES HL EXPRESS -->
            <div class="card shadow border-0 mb-4" id="cardNovedadesHLExpress">
                <div class="card-header bg-dark text-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="m-0 fw-bold">
                        <i class="bi bi-truck me-2 text-warning"></i>HL Express
                    </h6>
                    <button type="button" class="btn btn-sm btn-outline-light rounded-circle" id="btnRefreshNovedades" title="Actualizar novedades" onclick="cargarNovedadesHLExpress()">
                        <i class="bi bi-arrow-clockwise" id="iconRefreshNovedades"></i>
                    </button>
                </div>
                <div class="card-body p-0">
                    <div id="loadingNovedades" class="p-4 text-center">
                        <div class="spinner-border spinner-border-sm text-primary" role="status">
                            <span class="visually-hidden">Cargando...</span>
                        </div>
                        <span class="ms-2 small text-muted">Consultando novedades...</span>
                    </div>
                    
                    <div id="errorNovedades" class="p-4 text-center text-danger d-none">
                        <i class="bi bi-exclamation-triangle-fill fs-2 mb-2 d-block"></i>
                        <span id="errorNovedadesMsg" class="small d-block">Error al obtener novedades.</span>
                    </div>

                    <div id="sinNovedades" class="p-4 text-center text-muted d-none">
                        <i class="bi bi-shield-check fs-1 mb-2 d-block text-success"></i>
                        <span class="fw-bold fs-6">Sin novedades activas</span>
                        <p class="small mb-0 text-muted">El envío no reporta incidentes actualmente.</p>
                    </div>

                    <div id="listaNovedades" class="d-none">
                        <ul class="list-group list-group-flush" id="containerNovedades" style="max-height: 450px; overflow-y: auto;">
                            <!-- Se llena dinámicamente con JS -->
                        </ul>
                        <div class="p-3 bg-light border-top text-center">
                            <button type="button" class="btn btn-primary fw-bold w-100 py-2" data-bs-toggle="modal" data-bs-target="#resolverNovedadModal">
                                <i class="bi bi-chat-right-text me-1"></i> Resolver Novedad
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Fila Inferior: Historial de Estados -->
        <div class="col-12 mb-4">
            <div class="card shadow border-0">
                <div class="card-header bg-info text-white py-3">
                    <h6 class="m-0 fw-bold"><i class="bi bi-clock-history me-2"></i>Historial de Estados y Cambios</h6>
                </div>
                <div class="card-body">
                    <?php if (empty($historialCambios)): ?>
                        <p class="text-muted text-center my-3">No hay historial de cambios registrado.</p>
                    <?php else: ?>
                        <div class="timeline">
                            <?php foreach ($historialCambios as $cambio): 
                                $datosNuevos = $cambio['datos_nuevos'] ?? [];
                                $datosAnt = $cambio['datos_anteriores'] ?? [];
                                
                                $titulo = "Actualización de Pedido";
                                $detalle = "";
                                $comentarioBulk = null; // se llena solo en cambios de estado con comentario
                                $badgeColor = CLR_LOGISTICA; // azul por defecto

                                if ($cambio['accion'] == 'crear') {
                                    $titulo = "Pedido Creado";
                                    $detalle = "El pedido fue ingresado al sistema.";
                                    $badgeColor = CLR_COMPLETADO; // verde
                                } elseif ($cambio['accion'] === 'comentario' || ($datosNuevos['tipo'] ?? '') === 'comentario') {
                                    $titulo = "Comentario del Cliente";
                                    $detalle = $datosNuevos['comentario'] ?? $datosNuevos['observaciones'] ?? '';
                                    $badgeColor = CLR_LOGISTICA;
                                } else {
                                    // 1. Si hay cambio de estado (Formato Nuevo)
                                    if (isset($datosNuevos['estado'])) {
                                        $titulo = "Cambio de Estado: " . htmlspecialchars($datosNuevos['estado']);
                                        $detalle = $datosNuevos['observaciones'] ?? null;
                                        $comentarioBulk = $datosNuevos['comentario'] ?? null;
                                        $badgeColor = getBadgeColor($datosNuevos['estado'], $estadoColores);
                                    } 
                                    // 2. Si es formato antiguo pero cambió el ID del estado (ej: bulk update)
                                    elseif (isset($datosNuevos['id_estado'])) {
                                        $nombreEs = $mapaEstados[$datosNuevos['id_estado']] ?? "Estado #" . $datosNuevos['id_estado'];
                                        $titulo = "Cambio de Estado: " . htmlspecialchars($nombreEs);
                                        // Prioridad: motivo del bulk → observaciones → texto genérico
                                        $detalle = $datosNuevos['motivo']
                                            ?? $datosNuevos['observaciones']
                                            ?? null;
                                        $comentarioBulk = $datosNuevos['comentario'] ?? null;
                                        $badgeColor = getBadgeColor($nombreEs, $estadoColores);
                                    }
                                    // 3. Otros cambios — mostrar etiquetas amigables
                                    else {
                                        $etiquetas = [
                                            'coordenadas'       => 'Ubicación GPS',
                                            'id_pais'           => 'País',
                                            'id_departamento'   => 'Departamento',
                                            'id_municipio'      => 'Municipio',
                                            'id_barrio'         => 'Barrio / Zona',
                                            'id_codigo_postal'  => 'Código Postal',
                                            'codigo_postal'     => 'Código Postal',
                                            'direccion'         => 'Dirección',
                                            'zona'              => 'Zona',
                                            'municipio'         => 'Municipio',
                                            'barrio'            => 'Barrio',
                                            'destinatario'      => 'Destinatario',
                                            'telefono'          => 'Teléfono',
                                            'comentario'        => 'Comentario',
                                            'courier_service'   => 'Courier Service',
                                            'fecha_entrega'     => 'Fecha de Entrega',
                                            'precio_local'      => 'Precio Local',
                                            'precio_usd'        => 'Precio USD',
                                            'precio_total_local'=> 'Total Local',
                                            'precio_total_usd'  => 'Total USD',
                                            'id_proveedor'      => 'Proveedor',
                                            'id_cliente'        => 'Cliente',
                                            'id_vendedor'       => 'Vendedor',
                                            'id_estado'         => 'Estado',
                                            'activo'            => 'Estado activo',
                                        ];
                                        $keys = array_keys(array_diff_assoc($datosNuevos, $datosAnt));
                                        $labels = array_map(fn($k) => $etiquetas[$k] ?? ucfirst(str_replace('_', ' ', $k)), $keys);
                                        $detalle = "Cambios: " . implode(', ', array_unique($labels));
                                    }
                                }
                                // Limpiar cualquier referencia interna a C807 Xpress / C807 en el detalle o comentario
                                if (!empty($detalle)) {
                                    $detalle = trim((string)preg_replace('/\bC807(\s*Xpress)?\b\s*[:\-]?\s*/iu', '', (string)$detalle));
                                }
                                if (!empty($comentarioBulk)) {
                                    $comentarioBulk = trim((string)preg_replace('/\bC807(\s*Xpress)?\b\s*[:\-]?\s*/iu', '', (string)$comentarioBulk));
                                }

                                // Si no hay ningún detalle útil, mostrar texto genérico
                                if (empty($detalle) && empty($comentarioBulk) && $cambio['accion'] !== 'crear') {
                                    $detalle = "Actualización de estado procesada por el sistema.";
                                }
                            ?>
                            <div class="d-flex mb-3 pb-3 border-bottom position-relative">
                                <div class="flex-shrink-0 me-3">
                                    <div class="badge p-2 rounded-circle" style="<?= $badgeColor ?>; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center;">
                                        <i class="bi bi-clock"></i>
                                    </div>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="d-flex justify-content-between">
                                        <h6 class="mb-1 fw-bold"><?= $titulo ?></h6>
                                        <small class="text-muted text-end" style="font-size: 0.8rem;"><?= htmlspecialchars(humanizeDate($cambio['created_at'] ?? null)) ?></small>
                                    </div>
                                    <?php if (!empty($detalle)): ?>
                                    <p class="mb-1 text-muted small">
                                        <i class="bi bi-chat-right-text me-1"></i>
                                        <strong>Motivo:</strong> <?= htmlspecialchars($detalle) ?>
                                    </p>
                                    <?php endif; ?>
                                    <?php if (!empty($comentarioBulk ?? null)): ?>
                                    <p class="mb-0 text-muted small">
                                        <i class="bi bi-pencil me-1"></i>
                                        <strong>Comentario:</strong> <?= htmlspecialchars($comentarioBulk) ?>
                                    </p>
                                    <?php endif; ?>
                                    <div class="small mt-1 text-secondary fst-italic">
                                        Por: <?= htmlspecialchars($cambio['usuario_nombre'] ?? 'Sistema') ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

</div>

<?php if ($hasCoords): ?>
<!-- Modal Ver Mapa -->
<div class="modal fade" id="mapaModal" tabindex="-1" aria-labelledby="mapaModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="mapaModalLabel">
                    <i class="bi bi-geo-alt-fill me-2"></i>Ubicación del Pedido #<?= htmlspecialchars($pedido['numero_orden']) ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <iframe
                    src="https://www.openstreetmap.org/export/embed.html?bbox=<?= ((float)$pedido['longitud'] - 0.01) ?>,<?= ((float)$pedido['latitud'] - 0.01) ?>,<?= ((float)$pedido['longitud'] + 0.01) ?>,<?= ((float)$pedido['latitud'] + 0.01) ?>&layer=mapnik&marker=<?= (float)$pedido['latitud'] ?>,<?= (float)$pedido['longitud'] ?>"
                    width="100%" height="540" frameborder="0"
                    style="display:block;"
                    title="Mapa de ubicación completo"
                    loading="lazy">
                </iframe>
            </div>
            <div class="modal-footer bg-light justify-content-between">
                <div class="d-flex gap-2">
                    <a href="https://www.google.com/maps?q=<?= (float)$pedido['latitud'] ?>,<?= (float)$pedido['longitud'] ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-map me-1"></i>Abrir en Google Maps
                    </a>
                    <a href="https://waze.com/ul?ll=<?= (float)$pedido['latitud'] ?>,<?= (float)$pedido['longitud'] ?>&navigate=yes" target="_blank" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-signpost-2 me-1"></i>Abrir en Waze
                    </a>
                    <a href="https://www.openstreetmap.org/?mlat=<?= (float)$pedido['latitud'] ?>&mlon=<?= (float)$pedido['longitud'] ?>#map=17/<?= (float)$pedido['latitud'] ?>/<?= (float)$pedido['longitud'] ?>" target="_blank" class="btn btn-outline-dark btn-sm">
                        <i class="bi bi-globe me-1"></i>OpenStreetMap
                    </a>
                </div>
                <span class="text-muted small">
                    <i class="bi bi-crosshair me-1"></i>
                    <?= number_format((float)$pedido['latitud'], 6) ?>, <?= number_format((float)$pedido['longitud'], 6) ?>
                </span>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal Cambiar Estado -->
<div class="modal fade" id="cambiarEstadoModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="<?= RUTA_URL ?>logistica/cambiarEstado/<?= $pedido['id'] ?>" method="POST">
                <div class="modal-header">
                    <h5 class="modal-title">Cambiar Estado</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Nuevo Estado</label>
                        <select name="estado" class="form-select" required>
                            <option value="">Seleccione un estado...</option>
                            <?php foreach ($estadosDisponibles as $est): ?>
                                <option value="<?= htmlspecialchars($est['nombre_estado']) ?>" <?= ($est['nombre_estado'] == $pedido['nombre_estado']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($est['nombre_estado']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text text-muted">Seleccione el nuevo estado para esta orden.</div>
                    </div>
                    
                    <!-- Campo de Fecha (Solo para Reprogramado) -->
                    <div id="reprogramarFechaSection" class="mb-3" style="display: none;">
                        <label class="form-label fw-bold"><i class="bi bi-calendar-event me-1"></i>Nueva Fecha de Entrega</label>
                        <input type="date" name="fecha_entrega" class="form-control" value="<?= $pedido['fecha_entrega'] ? date('Y-m-d', strtotime($pedido['fecha_entrega'])) : '' ?>">
                        <div class="form-text">Indique la nueva fecha estimada para la entrega.</div>
                    </div>

                    <!-- Campo Fecha de Liquidación (Solo para Entregado – liquidado) -->
                    <div id="liquidacionFechaSection" class="mb-3" style="display: none;">
                        <label class="form-label fw-bold text-success"><i class="bi bi-cash-coin me-1"></i>Fecha de Liquidación</label>
                        <input type="date" name="fecha_liquidacion" class="form-control"
                               value="<?= !empty($pedido['fecha_liquidacion']) ? date('Y-m-d', strtotime($pedido['fecha_liquidacion'])) : date('Y-m-d') ?>"
                               disabled>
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

<?php if ($esHLExpress): ?>
<!-- Modal Resolver Novedad HL Express -->
<!-- Modal Resolver Novedad HL Express -->
<div class="modal fade" id="resolverNovedadModal" tabindex="-1" aria-labelledby="resolverNovedadLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-0 shadow position-relative">
            <form id="formResolverNovedad" action="<?= RUTA_URL ?>logistica/resolverNovedad/<?= $pedido['id'] ?>" method="POST">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title" id="resolverNovedadLabel">
                        <i class="bi bi-patch-exclamation-fill text-warning me-2"></i>Resolver Novedad (HL Express)
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                
                <div class="modal-body position-relative" style="min-height: 250px;">
                    <!-- Alerta informativa -->
                    <div class="alert alert-info py-2 px-3 small mb-3">
                        <i class="bi bi-info-circle-fill me-1 text-primary"></i>
                        Esta acción enviará la resolución directamente a la API de HL Express y actualizará el estado local del pedido.
                    </div>

                    <!-- Pregunta principal y botones de opción grandes -->
                    <div class="card bg-light border-0 mb-4 text-center">
                        <div class="card-body p-3">
                            <p class="fw-bold mb-3 text-dark fs-6" style="line-height: 1.4;">
                                Si ya validó la información con el cliente, ¿quiere que volvamos a ofrecer el pedido? de lo contrario, será devuelto al remitente
                            </p>
                            <div class="d-flex justify-content-center gap-3">
                                <button type="button" id="btnHLExpressYes" class="btn btn-success px-4 py-2 fw-bold d-flex align-items-center gap-2 shadow-sm">
                                    <i class="bi bi-check2"></i> Sí, reintentar
                                </button>
                                <button type="button" id="btnHLExpressNo" class="btn btn-danger px-4 py-2 fw-bold d-flex align-items-center gap-2 shadow-sm">
                                    <i class="bi bi-exclamation-triangle"></i> No, devolver
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Hidden input for is_return -->
                    <input type="hidden" name="is_return" id="inputIsReturn" value="false">
                    <button type="submit" id="hiddenSubmitBtn" style="display: none;"></button>

                    <!-- Sección de Corrección (Visible al dar CLICK en Yes) -->
                    <div id="seccionCamposCorreccion" style="display: none;">
                        <div class="mb-3">
                            <label class="form-label fw-bold text-secondary mb-1 small text-uppercase">Solución</label>
                            <input type="text" name="solve_description" class="form-control form-control-sm" placeholder="Escriba la solución/comentario para el reintento" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold text-secondary mb-1 small text-uppercase">Nombre</label>
                            <input type="text" name="contact_name" class="form-control form-control-sm" value="<?= htmlspecialchars($pedido['destinatario']) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold text-secondary mb-1 small text-uppercase">Celular</label>
                            <input type="text" name="contact_phone" class="form-control form-control-sm" value="<?= htmlspecialchars($pedido['telefono']) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold text-primary mb-1 small text-uppercase">Direccion</label>
                            <div class="p-2 bg-light rounded text-muted border mb-2 fs-7" style="font-size: 0.85rem; line-height: 1.3;">
                                <?= htmlspecialchars($pedido['direccion']) ?>
                            </div>
                            <label class="form-label fw-bold text-secondary mb-1 small text-uppercase">Nueva Dirección</label>
                            <input type="text" name="contact_address" class="form-control form-control-sm" placeholder="Ingrese la dirección de entrega corregida" required>
                        </div>

                        <div class="mt-4 text-end">
                            <button type="button" class="btn btn-sm btn-secondary me-2" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-sm btn-dark" id="btnSubmitResolverNovedad">
                                <i class="bi bi-check-circle me-1 text-success"></i>Enviar Solución
                            </button>
                        </div>
                    </div>

                    <!-- Sección Emergente de Alerta de Confirmación de Retorno (Visible al dar CLICK en NO) -->
                    <div id="confirmacionRetornoOverlay" class="position-absolute top-0 start-0 w-100 h-100 bg-white align-items-center justify-content-center" style="display: none; z-index: 1050; border-radius: 0.3rem;">
                        <div class="w-100 px-3">
                            <div class="card bg-light border-0 mb-0 text-center">
                                <div class="card-body p-3">
                                    <p class="fw-bold mb-3 text-dark fs-6" style="line-height: 1.4;">
                                        ¿Desea volver a intentar la entrega o confirmar la devolución al remitente?
                                    </p>
                                    <div class="d-flex justify-content-center gap-3">
                                        <button type="button" id="btnConfirmReturnYes"
                                            class="btn fw-bold d-flex align-items-center justify-content-center gap-2 shadow-sm"
                                            style="background-color:#0B4EA2;color:#fff;min-width:120px;min-height:64px;font-size:1.1rem;border-radius:0.4rem;">
                                            <i class="bi bi-check2 fs-4"></i> Sí
                                        </button>
                                        <button type="button" id="btnConfirmReturnNo"
                                            class="btn fw-bold d-flex align-items-center justify-content-center gap-2 shadow-sm"
                                            style="background-color:#dc3545;color:#fff;min-width:120px;min-height:64px;font-size:1.1rem;border-radius:0.4rem;">
                                            <i class="bi bi-exclamation-triangle fs-4"></i> NO
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>



<script>
document.addEventListener('DOMContentLoaded', function() {
    const form = document.querySelector('#cambiarEstadoModal form');
    const submitBtn = form.querySelector('button[type="submit"]');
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

    // Lógica para mostrar/ocultar campos condicionales
    estadoSelect.addEventListener('change', function() {
        const norm = normalizeEstado(this.value);
        // Reprogramado → mostrar fecha de entrega
        if (norm === 'REPROGRAMADO') {
            fechaSection.style.display = 'block';
            fechaInput.required = true;
            fechaInput.disabled = false;
        } else {
            fechaSection.style.display = 'none';
            fechaInput.required = false;
            fechaInput.disabled = true;
        }
        // Entregado liquidado → mostrar fecha de liquidación
        if (norm.includes('LIQUIDADO')) {
            liquidacionSection.style.display = 'block';
            liquidacionInput.required = true;
            liquidacionInput.disabled = false;
        } else {
            liquidacionSection.style.display = 'none';
            liquidacionInput.required = false;
            liquidacionInput.disabled = true;
        }
    });

    form.addEventListener('submit', function(e) {
        e.preventDefault();
        
        const formData = new FormData(form);
        const originalBtnText = submitBtn.innerHTML;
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
                // Cerrar modal
                const modalEl = document.getElementById('cambiarEstadoModal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'success',
                        title: '¡Éxito!',
                        text: data.message || 'Estado actualizado correctamente',
                        confirmButtonColor: '#0B4EA2'
                    }).then(() => {
                        window.location.reload();
                    });
                } else {
                    alert(data.message || 'Estado actualizado correctamente');
                    window.location.reload();
                }
            } else {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: data.message || 'Error al actualizar el estado',
                        confirmButtonColor: '#0B4EA2'
                    });
                } else {
                    alert(data.message || 'Error al actualizar el estado');
                }
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnText;
            }
        })
        .catch(error => {
            console.error('Error en fetch:', error);
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'error',
                    title: 'Error de Conexión',
                    text: error.message || 'Error en la comunicación con el servidor',
                    confirmButtonColor: '#0B4EA2'
                });
            } else {
                alert(error.message || 'Error en la comunicación con el servidor');
            }
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalBtnText;
        });
    });

    <?php if ($esHLExpress): ?>
    // Elementos de la UI de HL Express
    const btnHLExpressYes = document.getElementById('btnHLExpressYes');
    const btnHLExpressNo = document.getElementById('btnHLExpressNo');
    const seccionCorreccion = document.getElementById('seccionCamposCorreccion');
    const confirmacionRetorno = document.getElementById('confirmacionRetornoOverlay');
    const inputIsReturn = document.getElementById('inputIsReturn');
    const hiddenSubmitBtn = document.getElementById('hiddenSubmitBtn');

    // Botones de la alerta de confirmación
    const btnConfirmReturnYes = document.getElementById('btnConfirmReturnYes');
    const btnConfirmReturnNo = document.getElementById('btnConfirmReturnNo');

    if (btnHLExpressYes && seccionCorreccion && confirmacionRetorno) {
        const inputs = seccionCorreccion.querySelectorAll('input, textarea');

        // Mostrar formulario de reprogramación (Yes)
        btnHLExpressYes.addEventListener('click', function() {
            inputIsReturn.value = 'false';
            confirmacionRetorno.style.display = 'none';
            seccionCorreccion.style.display = 'block';

            // Activar validaciones y habilitar campos
            inputs.forEach(input => {
                input.required = true;
                input.disabled = false;
            });
            
            // Foco en el primer campo
            const solveInput = seccionCorreccion.querySelector('input[name="solve_description"]');
            if (solveInput) solveInput.focus();
        });

        // Mostrar alerta de confirmación de retorno (No)
        btnHLExpressNo.addEventListener('click', function() {
            confirmacionRetorno.style.display = 'flex';
            
            // Desactivar campos de corrección para que no afecten validación
            inputs.forEach(input => {
                input.required = false;
                input.disabled = true;
            });
        });

        // Sí en el overlay → exactamente igual que el botón principal "Sí, reintentar"
        if (btnConfirmReturnYes) {
            btnConfirmReturnYes.addEventListener('click', function() {
                // Ocultar el overlay primero
                confirmacionRetorno.style.display = 'none';
                // Reutilizar la misma lógica del botón principal
                btnHLExpressYes.click();
            });
        }

        // NO en el overlay → confirmar devolución y enviar
        if (btnConfirmReturnNo) {
            btnConfirmReturnNo.addEventListener('click', function() {
                inputIsReturn.value = 'true';

                // Desactivar campos de corrección
                inputs.forEach(input => {
                    input.required = false;
                    input.disabled = true;
                });

                // Spinner en el botón NO
                btnConfirmReturnNo.disabled = true;
                btnConfirmReturnNo.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Procesando devolución...';

                // Enviar formulario
                if (hiddenSubmitBtn) {
                    hiddenSubmitBtn.click();
                }
            });
        }

    }

    // Submit Resolver Novedad
    const formResolver = document.getElementById('formResolverNovedad');
    if (formResolver) {
        formResolver.addEventListener('submit', function(e) {
            e.preventDefault();
            
            // Encontrar botón de submit activo para deshabilitarlo e indicar carga
            const submitBtn = document.getElementById('btnSubmitResolverNovedad');
            const originalBtnText = submitBtn ? submitBtn.innerHTML : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Enviando...';
            }

            const formData = new FormData(formResolver);

            fetch(formResolver.action, {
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
                    // Cerrar modal
                    const modalEl = document.getElementById('resolverNovedadModal');
                    const modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();
                    
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'success',
                            title: '¡Resolución Procesada!',
                            text: data.message || 'Novedad resuelta y estado del pedido actualizado.',
                            confirmButtonColor: '#0B4EA2'
                        }).then(() => {
                            window.location.reload();
                        });
                    } else {
                        alert(data.message || 'Novedad resuelta y estado del pedido actualizado.');
                        window.location.reload();
                    }

                } else if (data.hl_no_novedad) {
                    // HL Express no tiene novedad activa → ofrecer actualizar solo localmente
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = originalBtnText;
                    }
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'warning',
                            title: '⚠️ HL Express no tiene novedad activa',
                            html: `<p class="mb-2">${data.message}</p>
                                   <p class="text-muted small mb-0">El cambio de estado quedará registrado en el historial con la nota <strong>"Solo local"</strong>.</p>`,
                            showCancelButton: true,
                            confirmButtonText: 'Sí, actualizar solo localmente',
                            cancelButtonText: 'Cancelar',
                            confirmButtonColor: '#f0ad4e',
                            cancelButtonColor: '#6c757d',
                            reverseButtons: true,
                        }).then(result => {
                            if (!result.isConfirmed) return;

                            // Reenviar al endpoint local con los mismos datos
                            const localUrl = formResolver.action.replace('/resolverNovedad/', '/resolverNovedadLocal/');
                            const formData2 = new FormData(formResolver);

                            fetch(localUrl, {
                                method: 'POST',
                                body: formData2,
                                headers: { 'X-Requested-With': 'XMLHttpRequest' }
                            })
                            .then(r => r.json())
                            .then(d2 => {
                                if (d2.success) {
                                    const modalEl = document.getElementById('resolverNovedadModal');
                                    const modal = bootstrap.Modal.getInstance(modalEl);
                                    if (modal) modal.hide();
                                    Swal.fire({
                                        icon: 'success',
                                        title: 'Estado actualizado',
                                        text: d2.message,
                                        confirmButtonColor: '#0B4EA2'
                                    }).then(() => window.location.reload());
                                } else {
                                    Swal.fire({ icon: 'error', title: 'Error', text: d2.message, confirmButtonColor: '#0B4EA2' });
                                }
                            })
                            .catch(err => {
                                Swal.fire({ icon: 'error', title: 'Error de Red', text: err.message, confirmButtonColor: '#0B4EA2' });
                            });
                        });
                    } else {
                        if (confirm('HL Express no tiene novedad activa.\n\n' + data.message + '\n\n¿Deseas actualizar el estado solo localmente?')) {
                            const localUrl = formResolver.action.replace('/resolverNovedad/', '/resolverNovedadLocal/');
                            fetch(localUrl, { method: 'POST', body: new FormData(formResolver), headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                                .then(r => r.json()).then(d2 => { alert(d2.message); if (d2.success) window.location.reload(); });
                        }
                    }

                } else {
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: 'Error al Resolver',
                            text: data.message || 'No se pudo registrar la solución del incidente.',
                            confirmButtonColor: '#0B4EA2'
                        });
                    } else {
                        alert(data.message || 'No se pudo registrar la solución del incidente.');
                    }
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = originalBtnText;
                    }
                    // Restaurar botón de confirmación de retorno por si fue el canal
                    if (btnConfirmReturnYes) {
                        btnConfirmReturnYes.disabled = false;
                        btnConfirmReturnYes.innerHTML = '<i class="bi bi-check2 fs-4"></i> Sí';
                    }
                }
            })
            .catch(error => {
                console.error('Error en fetch:', error);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error de Red',
                        text: error.message || 'Ocurrió un error al intentar enviar la resolución.',
                        confirmButtonColor: '#0B4EA2'
                    });
                } else {
                    alert(error.message || 'Ocurrió un error al intentar enviar la resolución.');
                }
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnText;
                }
                if (btnConfirmReturnYes) {
                    btnConfirmReturnYes.disabled = false;
                    btnConfirmReturnYes.innerHTML = 'Sí, devolver al remitente';
                }
            });
        });
    }

    cargarNovedadesHLExpress();
    <?php endif; ?>
});
</script>

<?php if ($esHLExpress): ?>
<script>
function cargarNovedadesHLExpress() {
    const btn = document.getElementById('btnRefreshNovedades');
    const icon = document.getElementById('iconRefreshNovedades');
    const loading = document.getElementById('loadingNovedades');
    const error = document.getElementById('errorNovedades');
    const sinNovedades = document.getElementById('sinNovedades');
    const listaNovedades = document.getElementById('listaNovedades');
    const container = document.getElementById('containerNovedades');

    // Animación de rotación al botón
    if (icon) icon.classList.add('bi-spin');
    if (btn) btn.disabled = true;

    // Mostrar spinner, ocultar el resto
    loading.classList.remove('d-none');
    error.classList.add('d-none');
    sinNovedades.classList.add('d-none');
    listaNovedades.classList.add('d-none');
    container.innerHTML = '';

    fetch('<?= RUTA_URL ?>logistica/consultarIncidenciasHLExpress/<?= $pedido['id'] ?>', {
        headers: {
            'X-Requested-With': 'XMLHttpRequest'
        }
    })
    .then(response => {
        if (!response.ok) {
            return response.json().then(err => { throw new Error(err.message || 'Error del servidor') });
        }
        return response.json();
    })
    .then(res => {
        const incidents = (res.success && res.data) ? res.data : [];
        const history   = (res.success && res.history) ? res.history : [];

        if (incidents.length > 0 || history.length > 0) {
            container.innerHTML = '';

            // 1. Renderizar Novedades Activas
            if (incidents.length > 0) {
                incidents.forEach(inc => {
                    const li = document.createElement('li');
                    li.className = 'list-group-item p-3 border-bottom';
                    
                    const dateStr = inc.created_at ? new Date(inc.created_at).toLocaleDateString('es-ES', {
                        day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit'
                    }) : 'Fecha no disponible';

                    const reasonName = inc.shipment_return_reason?.name 
                                    || inc.shipment_return_reason_name 
                                    || inc.reason_name 
                                    || inc.reason 
                                    || inc.novedad 
                                    || '';

                    const desc = inc.description && inc.description !== 'Sin descripción' ? inc.description : '';

                    li.innerHTML = `
                        <div class="d-flex justify-content-between mb-1 align-items-center">
                            <span class="badge bg-warning text-dark small fw-bold"><i class="bi bi-exclamation-triangle-fill me-1"></i>${inc.incident_type ? inc.incident_type.name : 'Novedad'}</span>
                            <small class="text-muted"><i class="bi bi-clock me-1"></i>${dateStr}</small>
                        </div>
                        ${reasonName ? `<div class="text-danger small fw-bold mt-2 mb-1" style="font-size:0.92rem;"><i class="bi bi-tag-fill me-1"></i><strong>Motivo:</strong> ${reasonName}</div>` : ''}
                        ${desc ? `<p class="mb-1 text-dark small fw-semibold">${desc}</p>` : (!reasonName ? `<p class="mb-1 text-muted small fst-italic">Sin descripción adicional</p>` : '')}
                        <div class="small text-muted mt-1">
                            <strong>Estatus:</strong> <span class="badge bg-secondary">${inc.status || 'Pendiente'}</span>
                        </div>
                    `;
                    container.appendChild(li);
                });
            }

            // 2. Renderizar Histórico de Estados (Timeline HL Express)
            if (history.length > 0) {
                const histHeader = document.createElement('li');
                histHeader.className = 'list-group-item bg-dark text-white py-2 px-3 fw-bold small d-flex align-items-center justify-content-between';
                histHeader.innerHTML = `
                    <span><i class="bi bi-clock-history me-1 text-info"></i> Histórico de Eventos (HL Express)</span>
                    <span class="badge bg-info text-dark">${history.length} evento(s)</span>
                `;
                container.appendChild(histHeader);

                const histItem = document.createElement('li');
                histItem.className = 'list-group-item p-3 bg-white';
                
                let timelineHtml = '<div class="timeline-hl position-relative ps-3 border-start border-2 border-primary ms-2 my-2">';
                history.slice().reverse().forEach((h, idx) => {
                    const hDate = h.created_at ? new Date(h.created_at).toLocaleDateString('es-ES', {
                        day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit'
                    }) : '';
                    const stName = h.shipment_status?.name || ('Estado #' + (h.shipment_status_id || ''));
                    const obs = h.observations || '';
                    const retReason = h.shipment_return_reason?.name || '';

                    timelineHtml += `
                        <div class="mb-3 position-relative">
                            <div class="position-absolute bg-primary rounded-circle" style="width: 10px; height: 10px; left: -21px; top: 4px;"></div>
                            <div class="d-flex justify-content-between align-items-center">
                                <strong class="text-dark small">${stName}</strong>
                                <span class="text-muted fs-7" style="font-size: 0.75rem;">${hDate}</span>
                            </div>
                            ${retReason ? `<div class="text-danger small fw-bold mt-1"><i class="bi bi-tag-fill me-1"></i>Motivo: ${retReason}</div>` : ''}
                            ${obs ? `<div class="text-muted small mt-1 bg-light p-2 rounded border"><i class="bi bi-chat-left-text me-1"></i>${obs}</div>` : ''}
                        </div>
                    `;
                });
                timelineHtml += '</div>';
                histItem.innerHTML = timelineHtml;
                container.appendChild(histItem);
            }

            listaNovedades.classList.remove('d-none');
        } else {
            sinNovedades.classList.remove('d-none');
        }
    })
    .catch(err => {
        console.error('Error cargando novedades:', err);
        const errorMsg = document.getElementById('errorNovedadesMsg');
        if (errorMsg) errorMsg.textContent = err.message || 'Error al obtener novedades de la transportadora.';
        error.classList.remove('d-none');
    })
    .finally(() => {
        loading.classList.add('d-none');
        if (icon) icon.classList.remove('bi-spin');
        if (btn) btn.disabled = false;
    });
}
</script>

<style>
@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}
.bi-spin {
    display: inline-block;
    animation: spin 1s linear infinite;
}
</style>
<?php endif; ?>

<?php if ($hlUltimoLogFallido && (isCliente() || isSuperAdmin())): ?>
<script>
function reintentarForwardingHL() {
    const btn = document.getElementById('btnReintentarHL');
    if (!btn) return;

    if (!confirm('¿Deseas reintentar el envío de este pedido a HL Express?\n\nEsto volverá a intentar crear la guía con los datos actuales del pedido.')) {
        return;
    }

    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Reintentando...';

    fetch('<?= RUTA_URL ?>logistica/reintentarHL', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id_pedido: <?= (int)$pedido['id'] ?> })
    })
    .then(r => r.json())
    .then(data => {
        if (data.ok) {
            btn.innerHTML = '<i class="bi bi-check-circle me-1"></i> ¡Enviado!';
            btn.classList.remove('btn-danger');
            btn.classList.add('btn-success');
            setTimeout(() => window.location.reload(), 1200);
        } else {
            const msg = data.error || 'Error al reintentar.';
            alert('❌ ' + msg);
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Reintentar HL Express';
        }
    })
    .catch(() => {
        alert('Error de red al reintentar.');
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i> Reintentar HL Express';
    });
}
</script>
<?php endif; ?>

<?php include("vista/includes/footer.php"); ?>

<?php if ($puedeGestionarDovVer && in_array(($dovEstadoPedido['status'] ?? ''), ['pending', 'scheduled'], true)): ?>
    <script>
        window._dovPedidoDetalle = <?= json_encode($dovEstadoPedido, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <?php
    $dovPanelMode = 'detail';
    include __DIR__ . '/partials/dovexpress_reenvio_panel.php';
    ?>
<?php endif; ?>

<?php if ($puedeGestionarHLVer && in_array(($hlEstadoPedido['status'] ?? ''), ['pending', 'scheduled'], true)): ?>
    <script>
        window._hlPedidoDetalle = <?= json_encode($hlEstadoPedido, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <?php
    $hlPanelMode = 'detail';
    include __DIR__ . '/partials/hlexpress_reenvio_panel.php';
    ?>
<?php endif; ?>
