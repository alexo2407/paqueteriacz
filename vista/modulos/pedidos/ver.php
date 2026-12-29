<?php 
include("vista/includes/header.php"); 

 

// Llamamos al controlador para obtener los datos del pedido
// Si el controlador ya nos pasó los detalles, no hacemos nada.
// Si no, intentamos buscarlos por GET (comportamiento legacy o acceso directo).
// Si el controlador ya nos pasó los detalles, no hacemos nada.
// Si no, intentamos buscarlos por GET o parsing de URL
if (!isset($detallesPedido)) {
    $idPedido = 0;
    
    // 1. Intentar obtener ID de $_GET
    if (isset($_GET['idPedido'])) {
        $idPedido = intval($_GET['idPedido']);
    } 
    // 2. Intentar obtener ID de la URL amigable (pedidos/ver/123)
    else if (isset($_GET['enlace'])) {
        $partes = explode('/', $_GET['enlace']);
        // Esperamos: pedidos/ver/123 -> indices 0/1/2
        if (isset($partes[2]) && is_numeric($partes[2])) {
            $idPedido = intval($partes[2]);
        }
    }

    if ($idPedido > 0) {
        $pedidoExtendido = new PedidosController();
        $detallesPedido = $pedidoExtendido->verPedido($idPedido);
    } else {
        $detallesPedido = [];
    }
}

$pedido = !empty($detallesPedido) ? $detallesPedido[0] : null;

// ==========================================
// SEGURIDAD: Verificar acceso estricto
// ==========================================
require_once "utils/authorization.php"; // Asegurar helpers disponibles
$roles = $_SESSION['roles_nombres'] ?? [];

// Verificar si es Cliente
$isCliente = in_array(ROL_NOMBRE_CLIENTE, $roles, true) || in_array('Cliente', $roles, true);
$isAdmin = in_array(ROL_NOMBRE_ADMIN, $roles, true); // Admin siempre entra
$isRepartidor = in_array(ROL_NOMBRE_REPARTIDOR, $roles, true);

if ($pedido && $isCliente && !$isAdmin && !$isRepartidor) {
    if ((int)$pedido['id_cliente'] !== (int)$_SESSION['user_id']) {
        // Bloquear acceso si no es dueño
        echo "<script>window.location.href = '" . RUTA_URL . "pedidos/listar';</script>";
        exit;
    }
}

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

    if (strtoupper($pedido['nombre_estado'] ?? '') === 'ENTREGADO') {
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
?>

<style>
.pedido-view-card {
    border: none;
    border-radius: 16px;
    box-shadow: 0 4px 24px rgba(0,0,0,0.08);
    overflow: hidden;
}
.pedido-view-header {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    color: white;
    padding: 1.75rem 2rem;
}
.pedido-view-header h3 {
    margin: 0;
    font-weight: 600;
}
.info-section {
    background: #f8f9fa;
    border-radius: 12px;
    padding: 1.25rem;
    margin-bottom: 1rem;
}
.info-section-title {
    font-weight: 600;
    color: #061C4C;
    margin-bottom: 1rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.info-section-title i {
    color: #0B4EA2;
}
.info-item {
    margin-bottom: 0.75rem;
}
.info-item label {
    font-weight: 600;
    color: #6c757d;
    font-size: 0.85rem;
    margin-bottom: 0.25rem;
    display: block;
}
.info-item span {
    color: #061C4C;
    font-size: 1rem;
}
.order-badge {
    background: rgba(255,255,255,0.2);
    padding: 0.5rem 1rem;
    border-radius: 50px;
    font-size: 0.9rem;
}
.products-table {
    border-radius: 12px;
    overflow: hidden;
    border: 1px solid #e2e8f0;
}
.products-table thead th {
    background: #0B4EA2 !important;
    color: white !important;
    font-weight: 700;
    border: none;
    text-transform: uppercase;
    font-size: 0.75rem;
    letter-spacing: 0.05em;
    padding: 1rem 1.25rem;
}
.products-table tbody td {
    vertical-align: middle;
    padding: 1rem 1.25rem;
    color: #2d3748;
    border-bottom: 1px solid #edf2f7;
}
.products-table tfoot th {
    padding: 1rem 1.25rem;
    border: none;
}
.col-money { width: 160px; }
.col-qty { width: 100px; }

/* Grid de Ubicación */
.location-grid dt {
    font-weight: 600;
    color: #718096;
    font-size: 0.8rem;
    text-transform: uppercase;
    margin-bottom: 0.1rem;
}
.location-grid dd {
    color: #2d3748;
    font-size: 0.95rem;
    margin-bottom: 1rem;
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
    background: #e2e8f0;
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
    padding: 0.42rem 0.7rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    transition: all 0.15s ease;
    cursor: pointer;
    white-space: nowrap;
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
    background: #cbd5e1;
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
    <div class="card pedido-view-card">
        <?php if ($pedido): ?>
            <div class="pedido-view-header">
                <div class="row align-items-center">
                    <div class="col-md-5">
                        <div class="d-flex align-items-center gap-3">
                            <div class="bg-white bg-opacity-25 rounded-circle p-3">
                                <i class="bi bi-box-seam fs-3"></i>
                            </div>
                            <div>
                                <h3>Pedido #<?= htmlspecialchars($pedido['numero_orden'] ?? 'N/A') ?></h3>
                                <p class="mb-0 opacity-75">
                                    <i class="bi bi-calendar-event me-1"></i>
                                    <?= date('d/m/Y H:i', strtotime($pedido['fecha_ingreso'] ?? 'now')) ?>
                                </p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-7 text-md-end mt-3 mt-md-0 d-flex align-items-center justify-content-md-end gap-2 flex-wrap">
                        <?php if (isset($pedido['id_estado']) && (int)$pedido['id_estado'] === 1 && ($isAdmin || $isCliente || $isProveedor)): ?>
                        <a href="<?= RUTA_URL ?>pedidos/etiqueta/<?= (int)$pedido['id'] ?>" target="_blank" class="btn btn-warning btn-sm text-dark fw-bold px-3 shadow-sm">
                            <i class="bi bi-printer-fill me-1"></i> Imprimir Etiqueta 80mm
                        </a>
                        <?php endif; ?>
                        <span class="order-badge">
                            Estado: <?= htmlspecialchars($pedido['nombre_estado'] ?? $pedido['estado'] ?? 'Desconocido') ?>
                        </span>
                    </div>
                </div> <!-- .row -->
            </div> <!-- .pedido-view-header -->
            
            <div class="card-body p-4">
                <div class="row">
                    <!-- Columna Izquierda: Detalles del Pedido -->
                    <div class="col-md-6">
                        <div class="info-section h-100">
                            <div class="info-section-title">
                                <i class="bi bi-info-circle"></i>
                                Información del Pedido
                            </div>
                            
                            <div class="info-item">
                                <label>ID Pedido</label>
                                <span><?= htmlspecialchars($pedido['id']) ?></span>
                            </div>

                            <div class="info-item">
                                <label>Número de Orden</label>
                                <span><?= htmlspecialchars($pedido['numero_orden'] ?? '') ?></span>
                            </div>

                            <div class="info-item">
                                <label>Comentario</label>
                                <span><?= htmlspecialchars($pedido['comentario'] ?? 'Sin comentarios') ?></span>
                            </div>

                            <div class="info-item">
                                <label>Precio Total Local</label>
                                <span class="fw-bold text-primary">
                                    <?= htmlspecialchars($pedido['moneda_codigo'] ?? 'GTQ') ?> 
                                    <?= number_format($pedido['precio_total_local'] ?? 0, 2) ?>
                                </span>
                            </div>

                            <?php if (!empty($pedido['fecha_ultima_entrega'])): ?>
                            <div class="info-item">
                                <label>Última Entrega Registrada</label>
                                <span><?= htmlspecialchars($pedido['fecha_ultima_entrega']) ?></span>
                            </div>
                            <?php endif; ?>

                            <div class="mt-4 pt-3 border-top">
                                <div class="info-section-title mb-2">
                                    <i class="bi bi-person"></i> Cliente
                                </div>
                                <div class="info-item">
                                    <label>Nombre</label>
                                    <span><?= htmlspecialchars($pedido['cliente_nombre'] ?? 'N/A') ?></span>
                                </div>
                            </div>
                            
                            <?php if (!empty($pedido['vendedor_nombre'])): ?>
                            <div class="mt-3">
                                <div class="info-section-title mb-2">
                                    <i class="bi bi-person-badge"></i> Usuario Responsable
                                </div>
                                <div class="info-item">
                                    <label>Nombre</label>
                                    <span><?= htmlspecialchars($pedido['vendedor_nombre']) ?></span>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                     <!-- Columna Derecha: Entrega y Ubicación -->
                    <div class="col-md-6">
                        
                        <!-- TARJETA DEDICADA: FECHA DE ENTREGA (High Visibility) -->
                        <div class="card shadow-sm border-0 mb-4 overflow-hidden" style="border-radius: 12px;">
                            <div class="card-header bg-<?= explode(' ', $fechaBadgeColor)[0] ?> text-white py-2">
                                <h6 class="m-0 fw-bold small text-uppercase"><i class="bi bi-calendar-check me-2"></i>Fecha de Entrega</h6>
                            </div>
                            <div class="card-body text-center py-4 bg-light bg-opacity-50">
                                <?php if (empty($fechaEntregaRaw)): ?>
                                    <div class="text-muted py-2">
                                        <i class="bi bi-calendar-x fs-2 mb-2 d-block opacity-50"></i>
                                        <span class="fw-bold">Pendiente de programación</span>
                                    </div>
                                <?php else: ?>
                                    <div class="mb-2">
                                        <span class="badge bg-<?= $fechaBadgeColor ?> rounded-pill px-3 py-1 small mb-3">
                                            <?= $fechaAlertaLabel ?>
                                        </span>
                                    </div>
                                    <div class="display-6 fw-bold text-dark border-bottom border-2 pb-1 mb-1 mx-auto" style="max-width: fit-content; line-height: 1;">
                                        <?= date('d', strtotime($fechaEntregaRaw)) ?>
                                    </div>
                                    <div class="fs-5 text-uppercase text-muted fw-bold">
                                        <?= date('M Y', strtotime($fechaEntregaRaw)) ?>
                                    </div>
                                    <div class="mt-3 small text-secondary">
                                         <i class="bi bi-clock me-1"></i> <?= $fechaSubLabel ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php 
                        $recoleccion = $pedido['recoleccion'] ?? null;
                        include __DIR__ . '/tarjeta_recoleccion_detalle.php';
                        ?>

                        <div class="info-section">
                            <div class="info-section-title mb-3">
                                    <i class="bi bi-geo-alt-fill"></i>
                                    Ubicación de Entrega
                                </div>
                                
                                <?php
                                    require_once __DIR__ . '/../../../helpers/order_zona_helper.php';

                                    // Resolver nombres geográficos desde IDs FK y reusar helpers compartidos
                                    $nomDepto = $pedido['departamento'] ?? null;
                                    $nomMuni = $pedido['municipio'] ?? null;
                                    $nomBarrio = $pedido['barrio'] ?? null;
                                    $postalGeoVer = [];
                                    try {
                                        $dbTmp = (new Conexion())->conectar();
                                        if (!$nomDepto && !empty($pedido['id_departamento'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM departamentos WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => $pedido['id_departamento']]);
                                            $nomDepto = $st->fetchColumn() ?: null;
                                        }
                                        if (!$nomMuni && !empty($pedido['id_municipio'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM municipios WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => $pedido['id_municipio']]);
                                            $nomMuni = $st->fetchColumn() ?: null;
                                        }
                                        if (!$nomBarrio && !empty($pedido['id_barrio'])) {
                                            $st = $dbTmp->prepare("SELECT nombre FROM barrios WHERE id = :id LIMIT 1");
                                            $st->execute([':id' => $pedido['id_barrio']]);
                                            $nomBarrio = $st->fetchColumn() ?: null;
                                        }

                                        // ── FALLBACK: auto-prefijo por país ──────────────────────────────
                                        // Si aún faltan depto/municipio y hay codigo_postal + id_pais,
                                        // intentar encontrar el CP en codigos_postales agregando el prefijo
                                        // del país (ej: 20101 → CR20101). Solo para display, no modifica BD.
                                        if ((!$nomDepto || !$nomMuni) && !empty($pedido['codigo_postal']) && !empty($pedido['id_pais'])) {
                                            require_once 'services/AddressService.php';
                                            $cpDisplay = AddressService::normalizarCP($pedido['codigo_postal'], (int)$pedido['id_pais']);

                                            if ($cpDisplay !== strtoupper(trim($pedido['codigo_postal']))) {
                                                // El prefijo fue agregado — buscar en codigos_postales
                                                $st = $dbTmp->prepare("
                                                    SELECT cp.id_departamento, cp.id_municipio, cp.id_barrio,
                                                           d.nombre AS nom_depto,
                                                           m.nombre AS nom_muni,
                                                           b.nombre AS nom_barrio
                                                    FROM codigos_postales cp
                                                    LEFT JOIN departamentos d ON d.id = cp.id_departamento
                                                    LEFT JOIN municipios    m ON m.id = cp.id_municipio
                                                    LEFT JOIN barrios       b ON b.id = cp.id_barrio
                                                    WHERE cp.id_pais = :id_pais AND cp.codigo_postal = :cp
                                                    LIMIT 1
                                                ");
                                                $st->execute([':id_pais' => (int)$pedido['id_pais'], ':cp' => $cpDisplay]);
                                                $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                                                if ($cpRow) {
                                                    if (!$nomDepto && $cpRow['nom_depto']) $nomDepto = $cpRow['nom_depto'];
                                                    if (!$nomMuni  && $cpRow['nom_muni'])  $nomMuni  = $cpRow['nom_muni'];
                                                    if (!$nomBarrio && $cpRow['nom_barrio']) $nomBarrio = $cpRow['nom_barrio'];
                                                }
                                            }
                                        }
                                        // ────────────────────────────────────────────────────────────────

                                        $pedidoParaGeo = array_merge($pedido, [
                                            'departamento_db' => $nomDepto,
                                            'municipio_db'    => $nomMuni,
                                            'barrio_db'       => $nomBarrio,
                                        ]);
                                        $postalGeoVer = loadPostalGeoCatalogForOrders($dbTmp, [$pedidoParaGeo]);
                                    } catch (Exception $e) {
                                        $pedidoParaGeo = array_merge($pedido, [
                                            'departamento_db' => $nomDepto,
                                            'municipio_db'    => $nomMuni,
                                            'barrio_db'       => $nomBarrio,
                                        ]);
                                    }

                                    $zonaInfoVer = resolveOrderZonaDetailed($pedido);
                                    $ubicacionVer = resolveOrderUbicacion($pedidoParaGeo, $postalGeoVer);
                                    if (!$nomDepto && $ubicacionVer['departamento'] !== '') {
                                        $nomDepto = $ubicacionVer['departamento'];
                                    }
                                    if (!$nomMuni && $ubicacionVer['municipio'] !== '') {
                                        $nomMuni = $ubicacionVer['municipio'];
                                    }
                                    if (!$nomBarrio && $ubicacionVer['barrio'] !== '') {
                                        $nomBarrio = $ubicacionVer['barrio'];
                                    }
                                ?>

                                <dl class="row location-grid mb-0">
                                    <?php if ($zonaInfoVer['zona'] !== ''): ?>
                                    <div class="col-6">
                                        <dt>Zona</dt>
                                        <dd>
                                            <?php if ($zonaInfoVer['zona'] === ORDER_ZONA_GAM): ?>
                                                <span class="badge rounded-pill" style="background:#e0e7ff;color:#1e3a8a;" title="Zona GAM">GAM</span>
                                            <?php elseif ($zonaInfoVer['zona'] === ORDER_ZONA_RURAL): ?>
                                                <span class="badge rounded-pill" style="background:#ccfbf1;color:#115e59;" title="Zona Rural">Rural</span>
                                            <?php elseif ($zonaInfoVer['zona'] === ORDER_ZONA_CONFLICT): ?>
                                                <span class="badge rounded-pill" style="background:#fef3c7;color:#92400e;border:1px solid #f59e0b;" title="Revisar (GAM/Rural) — Conflicto detectado entre GAM y Rural">
                                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>Revisar
                                                </span>
                                            <?php else: ?>
                                                <?= htmlspecialchars($zonaInfoVer['zona'], ENT_QUOTES, 'UTF-8') ?>
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($nomDepto): ?>
                                    <div class="col-6">
                                        <dt>Departamento</dt>
                                        <dd><?= htmlspecialchars($nomDepto) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($nomMuni): ?>
                                    <div class="col-6">
                                        <dt>Municipio</dt>
                                        <dd><?= htmlspecialchars($nomMuni) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($nomBarrio): ?>
                                    <div class="col-6">
                                        <dt>Barrio</dt>
                                        <dd><?= htmlspecialchars($nomBarrio) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['codigo_postal'])): ?>
                                    <div class="col-12">
                                        <dt>Código Postal</dt>
                                        <dd><?= htmlspecialchars($pedido['codigo_postal']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['code_city'])): ?>
                                    <div class="col-12">
                                        <?php 
                                        require_once __DIR__ . '/../../../utils/permissions.php';
                                        $aliasCourier = getCourierAlias();
                                        $courierReal = !empty($pedido['courier_service']) ? $pedido['courier_service'] : 'HL Express';
                                        $courierBadgeText = !empty($aliasCourier) ? $aliasCourier : (getDisplayCourierName($courierReal) ?: $courierReal);
                                        ?>
                                        <dt>Código Ciudad <span class="badge bg-info text-dark" style="font-size:0.7em;" title="Usado por <?= htmlspecialchars($courierBadgeText) ?> como city_dane_code"><?= htmlspecialchars($courierBadgeText) ?></span></dt>
                                        <dd><?= htmlspecialchars($pedido['code_city']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <div class="col-12">
                                        <dt>Dirección Completa</dt>
                                        <dd class="p-2 bg-white rounded border border-light"><?= htmlspecialchars($pedido['direccion'] ?? '—') ?></dd>
                                    </div>
                                    <!-- Campos de dirección especial (sin duplicar los ya resueltos arriba) -->
                                    <?php if (!empty($pedido['departmentName']) && (!$nomDepto || strcasecmp(trim((string)$nomDepto), trim((string)$pedido['departmentName'])) !== 0)): ?>
                                    <div class="col-6">
                                        <dt>Departamento</dt>
                                        <dd><?= htmlspecialchars($pedido['departmentName']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['municipalitiesName']) && (!$nomMuni || strcasecmp(trim((string)$nomMuni), trim((string)$pedido['municipalitiesName'])) !== 0)): ?>
                                    <div class="col-6">
                                        <dt>Municipio</dt>
                                        <dd><?= htmlspecialchars($pedido['municipalitiesName']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (empty($pedido['codigo_postal']) && !empty($pedido['postalCode'])): ?>
                                    <div class="col-6">
                                        <dt>Código Postal</dt>
                                        <dd><?= htmlspecialchars($pedido['postalCode']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['Location']) && (!$nomBarrio || strcasecmp(trim((string)$nomBarrio), trim((string)$pedido['Location'])) !== 0)): ?>
                                    <div class="col-6">
                                        <dt>Ubicación</dt>
                                        <dd><?= htmlspecialchars($pedido['Location']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($pedido['betweenStreets'])): ?>
                                    <div class="col-12">
                                        <dt>Entre Calles</dt>
                                        <dd><?= htmlspecialchars($pedido['betweenStreets']) ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php 
                                    require_once __DIR__ . '/../../../utils/permissions.php';
                                    if (canViewCourier() && !empty($pedido['courier_service'])): 
                                    ?>
                                    <div class="col-12">
                                        <dt>Courier Service</dt>
                                        <dd><?= htmlspecialchars(getDisplayCourierName($pedido['courier_service']) ?? '') ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <div class="col-12 mb-0">
                                        <dt>Coordenadas</dt>
                                        <dd class="mb-0">
                                            <?php if (!empty($pedido['latitud']) && !empty($pedido['longitud'])): ?>
                                                <a href="https://maps.google.com/?q=<?= $pedido['latitud'] ?>,<?= $pedido['longitud'] ?>" target="_blank" class="text-decoration-none fw-bold">
                                                    <i class="bi bi-map me-1"></i>Ver en Mapa
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted italic">— No disponibles —</span>
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                    </div>
                </div>
                
                <!-- Productos -->
                <div class="info-section mt-3">
                    <div class="info-section-title">
                        <i class="bi bi-box"></i>
                        Productos del Pedido
                    </div>
                    <div class="table-responsive">
                        <table class="table products-table mb-0">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th class="text-center col-qty">Cantidad</th>
                                    <th class="text-end col-money">Unitario (USD)</th>
                                    <th class="text-end col-money">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $totalPedido = 0;
                                $productosList = $pedido['productos'] ?? [];
                                foreach ($productosList as $producto): 
                                    $precio = $producto["precio_usd"] ?? 0;
                                    $cantidad = $producto["cantidad"] ?? 0;
                                    $subtotal = $precio * $cantidad;
                                    $totalPedido += $subtotal;
                                ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($producto["nombre"] ?? 'Producto sin nombre') ?></td>
                                    <td class="text-center"><?= htmlspecialchars($cantidad) ?></td>
                                    <td class="text-end">$<?= number_format($precio, 2) ?></td>
                                    <td class="text-end fw-bold">$<?= number_format($subtotal, 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                             <tfoot class="bg-light">
                                <tr>
                                    <th colspan="3" class="text-end text-muted small py-2">Subtotal Pedido (USD):</th>
                                    <th class="text-end text-muted small py-2">$<?= number_format($totalPedido, 2) ?></th>
                                </tr>
                                <tr class="table-primary bg-opacity-10 border-top">
                                    <th colspan="3" class="text-end fs-5 py-3">Total (<?= htmlspecialchars($pedido['moneda_codigo'] ?? 'Local') ?>):</th>
                                    <th class="text-end fs-5 text-primary py-3">
                                        <?= htmlspecialchars($pedido['moneda_codigo'] ?? 'GTQ') ?> 
                                        <?= number_format($pedido['precio_total_local'] ?? 0, 2) ?>
                                    </th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>

                <?php
                require_once __DIR__ . '/../../../modelo/forwarding.php';
                $podsPedido = ForwardingModel::obtenerPodsPorPedido((int)$pedido['id'], $pedido['numero_traking'] ?? null);
                if (!empty($podsPedido)):
                    $podGridColClass = 'col-6 col-md-3';
                    $podNumeroOrden  = (string)($pedido['numero_orden'] ?? '');
                    echo '<div class="mt-3">';
                    include __DIR__ . '/tarjeta_pod_detalle.php';
                    echo '</div>';
                endif;
                ?>

                <!-- Histórico de Seguimiento y Comentarios -->
                <?php
                require_once __DIR__ . '/../../../utils/permissions.php';
                $currentUidVer = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
                $sessionRolVer = (int)($_SESSION['rol'] ?? 0);
                $rolesVer = $_SESSION['roles_nombres'] ?? [];
                $isAdminVer = isSuperAdmin() || isAdmin() || in_array(ROL_NOMBRE_ADMIN, $rolesVer, true) || in_array('Administrador', $rolesVer, true);
                $esDuenoVer = ((int)($pedido['id_cliente'] ?? 0) === $currentUidVer) || ((int)($pedido['id_proveedor'] ?? 0) === $currentUidVer);
                $puedeAgregarComentarioVer = $isAdminVer || ($esDuenoVer && canClientEditOrders($currentUidVer));
                $csrfCommentVer = '';
                if ($puedeAgregarComentarioVer) {
                    require_once __DIR__ . '/../../../utils/csrf.php';
                    $csrfCommentVer = csrf_token();
                }
                ?>
                <div class="info-section mt-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div class="info-section-title mb-0">
                            <i class="bi bi-clock-history"></i>
                            Histórico de Seguimiento y Comentarios
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <div class="tracking-filter-bar" role="group" id="filtroHistorialGroup">
                                <button type="button" class="tracking-filter-btn active" data-filter="all">
                                    <span>Todos</span>
                                    <span id="badgeCountTodos" class="tracking-filter-count">0</span>
                                </button>
                                <button type="button" class="tracking-filter-btn" data-filter="comentarios">
                                    <span>Solo comentarios</span>
                                    <span id="badgeCountComentarios" class="tracking-filter-count">0</span>
                                </button>
                            </div>
                            <button type="button" id="btnRefreshHistorial" class="btn btn-sm btn-outline-secondary" title="Actualizar seguimiento">
                                <i class="bi bi-arrow-clockwise"></i>
                            </button>
                        </div>
                    </div>

                    <?php if ($puedeAgregarComentarioVer): ?>
                    <div id="composerComentarioTracking" class="tracking-composer mb-3" data-csrf="<?= htmlspecialchars($csrfCommentVer, ENT_QUOTES, 'UTF-8') ?>">
                        <label for="nuevoComentarioTracking" class="form-label small fw-bold text-dark mb-1">Agregar comentario al historial</label>
                        <textarea id="nuevoComentarioTracking" class="form-control tracking-textarea" rows="2" maxlength="1000" placeholder="Escribe un comentario (se guarda sin cambiar el estado)..."></textarea>
                        <div class="d-flex justify-content-between align-items-center mt-2">
                            <small id="contadorComentarioTracking" class="text-muted" style="font-size: 0.75rem;">0 / 1000</small>
                            <button type="button" id="btnAgregarComentarioTracking" class="btn tracking-btn-send" title="Enviar (Ctrl + Enter)">
                                <i class="bi bi-send me-1"></i>Agregar comentario
                            </button>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div id="historial-container" class="bg-white border rounded p-3" style="max-height: 440px; overflow-y: auto;">
                        <div class="tracking-empty">
                            <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                            Cargando historial...
                        </div>
                    </div>
                </div>

                <!-- Botones -->
                <div class="d-flex justify-content-between mt-4">
                    <a href="<?= RUTA_URL ?>pedidos/listar" class="btn btn-outline-secondary px-4">
                        <i class="bi bi-arrow-left me-1"></i>Volver al listado
                    </a>
                    <?php 
                    $canEdit = false;
                    $isTerminalVer = in_array((int)($pedido['id_estado'] ?? 0), getTerminalOrderStatesForClientEdit(), true);
                    $isBloqueadoVer = !empty($pedido['bloqueado_edicion']) && (int)$pedido['bloqueado_edicion'] === 1;

                    if ($isAdminVer || in_array(ROL_NOMBRE_REPARTIDOR, $rolesVer, true) || in_array('Repartidor', $rolesVer, true)) {
                        $canEdit = true;
                    } elseif (in_array('Cliente', $rolesVer, true) || in_array('cliente', $rolesVer, true) || $sessionRolVer === 4) {
                        if ($esDuenoVer && canClientEditOrders($currentUidVer) && !$isTerminalVer && !$isBloqueadoVer) {
                            $canEdit = true;
                        }
                    } elseif (in_array(ROL_NOMBRE_PROVEEDOR, $rolesVer, true) || in_array('Proveedor', $rolesVer, true)) {
                        if (isset($pedido['id_proveedor']) && (int)$pedido['id_proveedor'] === $currentUidVer && canClientEditOrders($currentUidVer) && !$isTerminalVer && !$isBloqueadoVer) {
                            $canEdit = true;
                        }
                    }
                    ?>
                    <?php if ($canEdit): ?>
                    <a href="<?= RUTA_URL ?>pedidos/editar/<?= $pedido['id'] ?>" class="btn btn-warning px-4">
                        <i class="bi bi-pencil me-1"></i>Editar Pedido
                    </a>
                    <?php endif; ?>
                </div>
            </div>
            <?php else: ?>
        <div class="card-body p-4">
            <div class="alert alert-danger mb-3">
                <i class="bi bi-exclamation-triangle me-2"></i>
                No se encontraron detalles para este pedido.
            </div>
            <a href="<?= RUTA_URL ?>pedidos" class="btn btn-primary">
                <i class="bi bi-arrow-left me-1"></i>Volver
            </a>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($pedido): ?>
<script>
(function() {
    const ordenId = <?= json_encode((int)$pedido['id']) ?>;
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

    function cargarHistorialPedido() {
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
    }

    document.addEventListener('DOMContentLoaded', function() {
        cargarHistorialPedido();

        const btnRefresh = document.getElementById('btnRefreshHistorial');
        if (btnRefresh) {
            btnRefresh.addEventListener('click', cargarHistorialPedido);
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

        const composer = document.getElementById('composerComentarioTracking');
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

                const csrfToken = composer ? (composer.getAttribute('data-csrf') || '') : '';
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
                        cargarHistorialPedido();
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
<?php endif; ?>

<?php include("vista/includes/footer.php"); ?>
