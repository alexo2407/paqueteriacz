<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../utils/session.php';
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/producto.php';

start_secure_session();
require_login();

// Obtener filtro de usuario (proveedores solo ven sus productos)
$filtroUsuario = getIdUsuarioCreadorFilter();
$esSuperAdmin  = isSuperAdmin();

// Obtener productos con métricas detalladas de inventario (kardex, reservas, en proceso, cache)
$productos = ProductoModel::listarConInventarioDetallado($filtroUsuario);

// Obtener producto preseleccionado si viene de URL
$productoPreseleccionado = $_GET['producto'] ?? '';
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<style>
.stock-header {
    background: linear-gradient(135deg, #093028 0%, #237A57 100%);
    color: white;
    padding: 2rem;
    border-radius: 16px;
    margin-bottom: 2rem;
    box-shadow: 0 4px 20px rgba(17, 153, 142, 0.2);
}
.form-section-title {
    color: #0B4EA2;
    font-weight: 700;
    margin-bottom: 1.5rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.type-card {
    border: 2px solid #e9ecef;
    border-radius: 12px;
    padding: 1.5rem;
    text-align: center;
    cursor: pointer;
    transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
    background: white;
    height: 100%;
    position: relative;
}
.type-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 10px 20px rgba(0,0,0,0.05);
    border-color: #38bdf8;
}
.type-card.selected {
    border-color: #0B4EA2;
    background-color: #f0fdf4;
    box-shadow: 0 0 0 4px rgba(17, 153, 142, 0.1);
}
.type-card.type-card-compensacion.selected {
    border-color: #6f42c1;
    background-color: #f5f0ff;
    box-shadow: 0 0 0 4px rgba(111, 66, 193, 0.14);
}
.type-icon {
    font-size: 2.5rem;
    margin-bottom: 1rem;
    display: block;
    transition: transform 0.3s;
}
.type-card:hover .type-icon {
    transform: scale(1.1);
}
.badge-compensacion {
    background-color: #6f42c1;
    color: #ffffff;
}
.form-card {
    border: none;
    border-radius: 16px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.05);
    overflow: hidden;
}
.stock-info-card {
    background-color: #e8f5e9;
    border-radius: 12px;
    padding: 1.25rem;
    border-left: 5px solid #2e7d32;
    margin-bottom: 0.5rem;
    display: none;
}
.stock-info-card-destino {
    background-color: #eef2ff;
    border-radius: 12px;
    padding: 1.25rem;
    border-left: 5px solid #3b5bdb;
    margin-bottom: 0.5rem;
    display: none;
}
.metric-pill {
    background: rgba(255,255,255,0.78);
    border: 1px solid rgba(0,0,0,0.07);
    border-radius: 8px;
    padding: 0.45rem 0.7rem;
    font-size: 0.8rem;
}
.preview-compensacion-card {
    background: #ffffff;
    border: 1px solid #d8ccf0;
    border-left: 5px solid #6f42c1;
    border-radius: 12px;
    padding: 1.25rem;
    box-shadow: 0 2px 10px rgba(111, 66, 193, 0.08);
}
.preview-box {
    background: #f8f9fa;
    border: 1px solid #e9ecef;
    border-radius: 10px;
    padding: 0.85rem 1rem;
    height: 100%;
}
.submodo-toggle {
    background: #f8f9fa;
    border: 1px solid #dee2e6;
    border-radius: 10px;
    padding: 0.75rem 1rem;
}
.override-negativo-card {
    background: #fff5f5;
    border: 1px solid #f5c2c7;
    border-radius: 10px;
    padding: 1rem;
}
</style>

<div class="container-fluid py-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <!-- Header -->
            <div class="stock-header d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h2 class="mb-1 fw-bold"><i class="bi bi-arrow-down-up me-2"></i> Registrar Movimiento</h2>
                    <p class="mb-0 opacity-75">Control de entradas, salidas, ajustes y compensaciones entre SKUs</p>
                </div>
                <a href="<?php echo RUTA_URL; ?>stock/listar" class="btn btn-outline-light border-2 text-white fw-bold">
                    <i class="bi bi-arrow-left me-1"></i> Volver al Listado
                </a>
            </div>

            <form id="formStock" method="POST" action="<?php echo RUTA_URL; ?>stock/guardar" class="needs-validation" novalidate>
                <?php
                    require_once __DIR__ . '/../../../utils/csrf.php';
                    echo csrf_field();
                ?>
                <input type="hidden" id="tipo_movimiento" name="tipo_movimiento" required>
                <input type="hidden" id="transfer_group_uuid" name="transfer_group_uuid" value="">

                <div class="card form-card mb-4">
                    <div class="card-body p-4 p-md-5">

                        <!-- Paso 1: Tipo de Movimiento -->
                        <h4 class="form-section-title"><i class="bi bi-1-circle-fill"></i> Selecciona el Tipo de Movimiento</h4>

                        <div class="row g-3 mb-4">
                            <div class="col-md-4 col-sm-6">
                                <div class="type-card" data-tipo="entrada" onclick="seleccionarTipo('entrada', this)">
                                    <i class="bi bi-box-arrow-in-down type-icon text-success"></i>
                                    <h5 class="fw-bold mb-1">Entrada</h5>
                                    <p class="text-muted small mb-0">Recepción de mercancía, compras</p>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="type-card" data-tipo="salida" onclick="seleccionarTipo('salida', this)">
                                    <i class="bi bi-box-arrow-up type-icon text-danger"></i>
                                    <h5 class="fw-bold mb-1">Salida</h5>
                                    <p class="text-muted small mb-0">Ventas, despachos, mermas</p>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="type-card" data-tipo="ajuste" onclick="seleccionarTipo('ajuste', this)">
                                    <i class="bi bi-sliders type-icon text-warning"></i>
                                    <h5 class="fw-bold mb-1">Ajuste</h5>
                                    <p class="text-muted small mb-0">Corrección de inventario manual</p>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="type-card" data-tipo="devolucion" onclick="seleccionarTipo('devolucion', this)">
                                    <i class="bi bi-arrow-counterclockwise type-icon text-info"></i>
                                    <h5 class="fw-bold mb-1">Devolución</h5>
                                    <p class="text-muted small mb-0">Retorno de productos</p>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="type-card" data-tipo="transferencia" onclick="seleccionarTipo('transferencia', this)">
                                    <i class="bi bi-geo-alt type-icon text-primary"></i>
                                    <h5 class="fw-bold mb-1">Transferencia</h5>
                                    <p class="text-muted small mb-0">Mover entre ubicaciones</p>
                                </div>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <div class="type-card type-card-compensacion" data-tipo="compensacion_sku" onclick="seleccionarTipo('compensacion_sku', this)">
                                    <span class="badge badge-compensacion position-absolute top-0 end-0 m-2" style="font-size:0.68rem;">Homologación</span>
                                    <i class="bi bi-arrow-left-right type-icon" style="color:#6f42c1;"></i>
                                    <h5 class="fw-bold mb-1">Compensación SKU</h5>
                                    <p class="text-muted small mb-0">Traspaso entre SKUs sin eliminar origen</p>
                                </div>
                            </div>
                        </div>

                        <!-- Submodo rápido al elegir Transferencia -->
                        <div id="transferencia-submodo" class="submodo-toggle mb-4 d-none">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                                <span class="small fw-semibold text-muted">
                                    <i class="bi bi-signpost-split me-1 text-primary"></i>Modalidad de transferencia:
                                </span>
                                <div class="btn-group btn-group-sm" role="group" aria-label="Modalidad de transferencia">
                                    <button type="button" class="btn btn-primary active" id="btnSubmodoUbicaciones" onclick="cambiarSubmodoTransferencia('transferencia')">
                                        <i class="bi bi-geo-alt me-1"></i>Entre ubicaciones
                                    </button>
                                    <button type="button" class="btn btn-outline-secondary" id="btnSubmodoSkus" onclick="cambiarSubmodoTransferencia('compensacion_sku')">
                                        <i class="bi bi-arrow-left-right me-1"></i>Entre SKUs / Homologación
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Paso 2: Detalles del Producto -->
                        <h4 class="form-section-title mt-2"><i class="bi bi-2-circle-fill"></i> <span id="titulo-paso-2">Detalles del Producto</span></h4>

                        <div class="row g-4 mb-4">
                            <!-- Producto Principal / Origen -->
                            <div class="col-md-12">
                                <label for="id_producto" class="form-label fw-bold" id="label-producto-principal">
                                    Producto <span class="text-danger">*</span>
                                </label>
                                <div id="helper-producto-origen" class="form-text mt-0 mb-2 d-none text-success">
                                    <i class="bi bi-shield-check me-1"></i>El SKU origen recuperará/liberará las unidades y permanecerá activo (no se elimina ni desactiva).
                                </div>
                                <select class="form-select select2-searchable p-3" id="id_producto" name="id_producto" required data-placeholder="Buscar producto por nombre, SKU o cliente...">
                                    <option value="">Selecciona un producto</option>
                                    <?php foreach ($productos as $p):
                                        $skuTxt = !empty($p['sku']) ? $p['sku'] : 'Sin SKU';
                                        $cliTxt = !empty($p['creador_nombre']) ? $p['creador_nombre'] : 'Sistema';
                                    ?>
                                        <option value="<?php echo (int)$p['id']; ?>"
                                                data-stock="<?php echo (int)($p['stock_total'] ?? 0); ?>"
                                                data-kardex="<?php echo (int)($p['stock_kardex_bruto'] ?? 0); ?>"
                                                data-reservado="<?php echo (int)($p['reservas_activas'] ?? 0); ?>"
                                                data-en-proceso="<?php echo (int)($p['en_proceso_pedidos'] ?? 0); ?>"
                                                data-cache-disp="<?php echo (int)($p['cache_inv_disponible'] ?? 0); ?>"
                                                data-cache-res="<?php echo (int)($p['cache_inv_reservada'] ?? 0); ?>"
                                                data-desfase="<?php echo (int)($p['desfase_cache_vs_kardex'] ?? 0); ?>"
                                                data-minimo="<?php echo (int)($p['stock_minimo'] ?? 10); ?>"
                                                data-cliente="<?php echo htmlspecialchars($cliTxt); ?>"
                                                data-nombre="<?php echo htmlspecialchars($p['nombre']); ?>"
                                                data-sku="<?php echo htmlspecialchars($p['sku'] ?? ''); ?>"
                                                <?php echo ($productoPreseleccionado == $p['id']) ? 'selected' : ''; ?>>
                                            #<?php echo (int)$p['id']; ?> · <?php echo htmlspecialchars($p['nombre']); ?> (SKU: <?php echo htmlspecialchars($skuTxt); ?>) — <?php echo htmlspecialchars($cliTxt); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <!-- Info de Stock Origen -->
                            <div class="col-12">
                                <div id="stock-info" class="stock-info-card">
                                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                                        <div>
                                            <span class="badge bg-success mb-1 d-none" id="badge-rol-origen">ORIGEN · Liberación (+)</span>
                                            <h5 class="mb-0 fw-bold text-success" id="nombre-producto-display">Nombre Producto</h5>
                                            <small class="text-muted">
                                                SKU: <strong id="sku-display">--</strong> · Cliente: <span id="cliente-display">--</span>
                                            </small>
                                        </div>
                                        <div class="text-end">
                                            <span class="d-block text-muted small text-uppercase">Stock Disponible</span>
                                            <span class="h2 fw-bold text-dark mb-0" id="stock-actual">0</span> <span class="small text-muted">unidades</span>
                                        </div>
                                    </div>
                                    <div class="row g-2 mt-2">
                                        <div class="col-md-4 col-6">
                                            <div class="metric-pill">
                                                <span class="text-muted d-block" style="font-size:0.72rem;">Kardex Bruto</span>
                                                <strong id="kardex-origen-display">0</strong> u.
                                            </div>
                                        </div>
                                        <div class="col-md-4 col-6">
                                            <div class="metric-pill">
                                                <span class="text-muted d-block" style="font-size:0.72rem;">En Proceso / Reservado</span>
                                                <strong id="reservado-origen-display">0</strong> res. · <span id="en-proceso-origen-display">0</span> en ped.
                                            </div>
                                        </div>
                                        <div class="col-md-4 col-12">
                                            <div class="metric-pill">
                                                <span class="text-muted d-block" style="font-size:0.72rem;">Cache Inventario</span>
                                                <strong id="cache-origen-display">0</strong> disp.
                                                <span id="desfase-origen-badge" class="badge bg-success ms-1">Cuadrado</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div id="origen-alertas" class="alert alert-warning py-2 px-3 small mt-2 mb-0 d-none"></div>
                                </div>
                            </div>

                            <!-- Producto Destino (solo Compensación SKU) -->
                            <div class="col-md-12 d-none" id="producto-destino-container">
                                <label for="id_producto_destino" class="form-label fw-bold" style="color:#3b5bdb;">
                                    Producto Destino (a absorber el descuento / salida) <span class="text-danger">*</span>
                                </label>
                                <select class="form-select select2-searchable p-3" id="id_producto_destino" name="id_producto_destino" data-placeholder="Buscar SKU destino por nombre, SKU o cliente...">
                                    <option value="">Selecciona el producto destino</option>
                                    <?php foreach ($productos as $p):
                                        $skuTxt = !empty($p['sku']) ? $p['sku'] : 'Sin SKU';
                                        $cliTxt = !empty($p['creador_nombre']) ? $p['creador_nombre'] : 'Sistema';
                                    ?>
                                        <option value="<?php echo (int)$p['id']; ?>"
                                                data-stock="<?php echo (int)($p['stock_total'] ?? 0); ?>"
                                                data-kardex="<?php echo (int)($p['stock_kardex_bruto'] ?? 0); ?>"
                                                data-reservado="<?php echo (int)($p['reservas_activas'] ?? 0); ?>"
                                                data-en-proceso="<?php echo (int)($p['en_proceso_pedidos'] ?? 0); ?>"
                                                data-cache-disp="<?php echo (int)($p['cache_inv_disponible'] ?? 0); ?>"
                                                data-cache-res="<?php echo (int)($p['cache_inv_reservada'] ?? 0); ?>"
                                                data-desfase="<?php echo (int)($p['desfase_cache_vs_kardex'] ?? 0); ?>"
                                                data-minimo="<?php echo (int)($p['stock_minimo'] ?? 10); ?>"
                                                data-cliente="<?php echo htmlspecialchars($cliTxt); ?>"
                                                data-nombre="<?php echo htmlspecialchars($p['nombre']); ?>"
                                                data-sku="<?php echo htmlspecialchars($p['sku'] ?? ''); ?>">
                                            #<?php echo (int)$p['id']; ?> · <?php echo htmlspecialchars($p['nombre']); ?> (SKU: <?php echo htmlspecialchars($skuTxt); ?>) — <?php echo htmlspecialchars($cliTxt); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">No se permite seleccionar el mismo producto que el origen.</div>

                                <!-- Info de Stock Destino -->
                                <div id="stock-info-destino" class="stock-info-card-destino mt-3">
                                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                                        <div>
                                            <span class="badge bg-primary mb-1">DESTINO · Absorción (−)</span>
                                            <h5 class="mb-0 fw-bold" style="color:#3b5bdb;" id="nombre-destino-display">Nombre Destino</h5>
                                            <small class="text-muted">
                                                SKU: <strong id="sku-destino-display">--</strong> · Cliente: <span id="cliente-destino-display">--</span>
                                            </small>
                                        </div>
                                        <div class="text-end">
                                            <span class="d-block text-muted small text-uppercase">Stock Disponible</span>
                                            <span class="h2 fw-bold text-dark mb-0" id="stock-destino-actual">0</span> <span class="small text-muted">unidades</span>
                                        </div>
                                    </div>
                                    <div class="row g-2 mt-2">
                                        <div class="col-md-4 col-6">
                                            <div class="metric-pill">
                                                <span class="text-muted d-block" style="font-size:0.72rem;">Kardex Bruto</span>
                                                <strong id="kardex-destino-display">0</strong> u.
                                            </div>
                                        </div>
                                        <div class="col-md-4 col-6">
                                            <div class="metric-pill">
                                                <span class="text-muted d-block" style="font-size:0.72rem;">En Proceso / Reservado</span>
                                                <strong id="reservado-destino-display">0</strong> res. · <span id="en-proceso-destino-display">0</span> en ped.
                                            </div>
                                        </div>
                                        <div class="col-md-4 col-12">
                                            <div class="metric-pill">
                                                <span class="text-muted d-block" style="font-size:0.72rem;">Cache Inventario</span>
                                                <strong id="cache-destino-display">0</strong> disp.
                                                <span id="desfase-destino-badge" class="badge bg-success ms-1">Cuadrado</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div id="destino-alertas" class="alert alert-warning py-2 px-3 small mt-2 mb-0 d-none"></div>
                                </div>
                            </div>

                            <!-- Alcance de la Compensación (solo Compensación SKU) -->
                            <div class="col-12 d-none" id="compensacion-alcance-container">
                                <label for="alcance" class="form-label fw-bold">Alcance de la compensación <span class="text-danger">*</span></label>
                                <select class="form-select" id="alcance" name="alcance">
                                    <option value="stock_directo" selected>Ajuste de stock directo (cuadre en Kardex +N / −N)</option>
                                    <option value="reasignacion_proceso">Reasignación de unidades en proceso / salida</option>
                                </select>
                                <div class="form-text" id="alcance-helper">
                                    Registra dos asientos compensatorios vinculados por UUID sin alterar pedidos históricos.
                                </div>

                                <div id="reasignar-reservas-box" class="alert alert-info py-2 px-3 mt-2 mb-0 d-none">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="chk-reasignar-reservas" name="reasignar_reservas_cruzadas" value="1">
                                        <label class="form-check-label small fw-semibold" for="chk-reasignar-reservas">
                                            Reasignar también reservas activas <em>En bodega</em> cruzadas del cliente destino
                                            (<span id="reservas-cruzadas-detalle">0 u. en 0 pedidos</span>)
                                        </label>
                                    </div>
                                    <small class="text-muted d-block ms-4">El remanente hasta completar la cantidad indicada se ajustará en Kardex.</small>
                                </div>
                            </div>

                            <!-- Cantidad y Costo -->
                            <div class="col-md-6">
                                <label for="cantidad" class="form-label fw-bold">Cantidad <span class="text-danger">*</span></label>
                                <div class="input-group input-group-lg">
                                    <span class="input-group-text bg-light"><i class="bi bi-123"></i></span>
                                    <input type="number" class="form-control fw-bold" id="cantidad" name="cantidad" min="1" step="1" required placeholder="0">
                                </div>
                                <div id="cantidad-error" class="text-danger small mt-1 d-none fw-bold"></div>
                            </div>

                            <div class="col-md-6">
                                <label for="costo_unitario" class="form-label fw-bold">Costo Unitario (Opcional)</label>
                                <div class="input-group input-group-lg">
                                    <span class="input-group-text bg-light">$</span>
                                    <input type="number" class="form-control" id="costo_unitario" name="costo_unitario" step="0.01" min="0" placeholder="0.00">
                                </div>
                                <div class="form-text">Si se deja vacío, se usará el costo actual del producto.</div>
                            </div>

                            <!-- Preview en tiempo real (solo Compensación SKU) -->
                            <div class="col-12 d-none" id="compensacion-preview">
                                <div class="preview-compensacion-card">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                        <h6 class="fw-bold mb-0" style="color:#6f42c1;">
                                            <i class="bi bi-calculator me-1"></i>Preview de Impacto en Tiempo Real
                                        </h6>
                                        <div class="d-flex gap-2 align-items-center flex-wrap">
                                            <span class="badge bg-success" id="preview-cuadre-badge">
                                                <i class="bi bi-check2-all me-1"></i>Cuadre neto: 0
                                            </span>
                                            <span class="badge bg-light text-dark border">
                                                <i class="bi bi-lock me-1"></i>SKU origen no se elimina
                                            </span>
                                        </div>
                                    </div>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <div class="preview-box">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <span class="small fw-bold text-success">ORIGEN (<span id="prev-ori-sku">--</span>)</span>
                                                    <span class="badge bg-secondary" id="prev-ori-estado">--</span>
                                                </div>
                                                <div class="fs-5 fw-bold text-dark">
                                                    <span id="prev-ori-antes">0</span>
                                                    <i class="bi bi-arrow-right mx-1 text-muted"></i>
                                                    <span id="prev-ori-despues" class="text-success">0</span>
                                                    <small class="text-success ms-1" id="prev-ori-delta">(+0)</small>
                                                </div>
                                                <small class="text-muted" id="prev-ori-nombre">Selecciona producto origen</small>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="preview-box">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <span class="small fw-bold" style="color:#3b5bdb;">DESTINO (<span id="prev-dest-sku">--</span>)</span>
                                                    <span class="badge bg-secondary" id="prev-dest-estado">--</span>
                                                </div>
                                                <div class="fs-5 fw-bold text-dark">
                                                    <span id="prev-dest-antes">0</span>
                                                    <i class="bi bi-arrow-right mx-1 text-muted"></i>
                                                    <span id="prev-dest-despues" class="text-primary">0</span>
                                                    <small class="text-danger ms-1" id="prev-dest-delta">(−0)</small>
                                                </div>
                                                <small class="text-muted" id="prev-dest-nombre">Selecciona producto destino</small>
                                            </div>
                                        </div>
                                    </div>
                                    <div id="preview-warning-banner" class="alert alert-warning py-2 px-3 small mt-3 mb-0 d-none"></div>

                                    <!-- Override explícito solo para SuperAdmin cuando destino queda negativo -->
                                    <?php if ($esSuperAdmin): ?>
                                    <div id="override-negativo-box" class="override-negativo-card mt-3 d-none">
                                        <div class="form-check mb-2">
                                            <input class="form-check-input" type="checkbox" id="permitir_stock_negativo" name="permitir_stock_negativo" value="1">
                                            <label class="form-check-label small fw-bold text-danger" for="permitir_stock_negativo">
                                                Autorizar explícitamente saldo negativo en el SKU destino (Override Administrador auditado)
                                            </label>
                                        </div>
                                        <div id="override-motivo-container" class="d-none">
                                            <label for="autorizacion_negativo_motivo" class="form-label small fw-semibold mb-1">
                                                Justificación obligatoria de autorización <span class="text-danger">*</span>
                                            </label>
                                            <input type="text" class="form-control form-control-sm" id="autorizacion_negativo_motivo" name="autorizacion_negativo_motivo" placeholder="Ej: Autorizado por acta de auditoría LogisPro mientras ingresa lote de reposición">
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Paso 3: Ubicación y Referencias -->
                        <h4 class="form-section-title"><i class="bi bi-3-circle-fill"></i> Ubicación y Motivo</h4>

                        <div class="row g-4 mb-4">
                            <div class="col-md-6" id="ubicacion-origen-container">
                                <label for="ubicacion_origen" class="form-label fw-bold" id="label-ubicacion-origen">Ubicación <span class="origen-label">Principal</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light"><i class="bi bi-geo-alt"></i></span>
                                    <input type="text" class="form-control" id="ubicacion_origen" name="ubicacion_origen" placeholder="Ej: Almacén Central, Estante 4B">
                                </div>
                            </div>

                            <div class="col-md-6" id="ubicacion-destino-container" style="display:none;">
                                <label for="ubicacion_destino" class="form-label fw-bold">Ubicación Destino <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light"><i class="bi bi-geo-alt-fill"></i></span>
                                    <input type="text" class="form-control" id="ubicacion_destino" name="ubicacion_destino" placeholder="Ej: Tienda Sucursal 1">
                                </div>
                            </div>

                            <div class="col-12">
                                <label for="motivo" class="form-label fw-bold">Motivo / Observaciones <span class="text-danger">*</span></label>
                                <textarea class="form-control" id="motivo" name="motivo" rows="3" required placeholder="Explique brevemente la razón de este movimiento..."></textarea>
                            </div>

                            <div class="col-md-4">
                                <label for="referencia_tipo" class="form-label fw-bold">Documento Ref.</label>
                                <select class="form-select" id="referencia_tipo" name="referencia_tipo">
                                    <option value="">-- Seleccionar --</option>
                                    <option value="compensacion_sku">Compensación SKU / Acta</option>
                                    <option value="pedido">Pedido</option>
                                    <option value="compra">Factura de Compra</option>
                                    <option value="devolucion">Nota de Crédito/Devolución</option>
                                    <option value="transferencia">Guía de Remisión</option>
                                    <option value="ajuste_manual">Ajuste de Inventario</option>
                                </select>
                            </div>
                            <div class="col-md-8">
                                <label for="referencia_documento" class="form-label fw-bold">Número/ID Ref.</label>
                                <input type="text" class="form-control" id="referencia_documento" name="referencia_documento" placeholder="Ej: ACTA-LOGISPRO-058 o 001-23456">
                                <input type="hidden" id="referencia_id" name="referencia_id" value="">
                            </div>
                        </div>

                        <!-- Botones -->
                        <div class="d-flex justify-content-end gap-3 mt-5 pt-3 border-top">
                            <a href="<?php echo RUTA_URL; ?>stock/listar" class="btn btn-light btn-lg px-4 border">Cancelar</a>
                            <button type="submit" class="btn btn-success btn-lg px-5 shadow fw-bold" id="btnGuardar">
                                <i class="bi bi-check-lg me-2"></i> Registrar Movimiento
                            </button>
                        </div>

                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>

<script>
(function() {
    'use strict';

    const RUTA_BASE    = <?php echo json_encode(RUTA_URL); ?>;
    const ES_ADMIN     = <?php echo json_encode($esSuperAdmin); ?>;
    let tipoSeleccionado = '';
    let stockActual      = 0;
    let origenData       = null;
    let destinoData      = null;
    let reqCounterOrigen  = 0;
    let reqCounterDestino = 0;
    let enviandoCompensacion = false;

    function generarUuidV4() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
            const r = Math.random() * 16 | 0;
            const v = c === 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    function regenerarGrupoUuid() {
        document.getElementById('transfer_group_uuid').value = generarUuidV4();
    }

    function escaparHtml(txt) {
        const div = document.createElement('div');
        div.textContent = txt == null ? '' : String(txt);
        return div.innerHTML;
    }

    function estadoPorStock(stock, minimo) {
        if (stock < 0) return { label: 'Saldo Negativo', cls: 'bg-danger text-white' };
        if (stock === 0) return { label: 'Agotado', cls: 'bg-danger text-white' };
        if (stock < minimo) return { label: 'Bajo', cls: 'bg-warning text-dark' };
        return { label: 'Normal', cls: 'bg-success text-white' };
    }

    function extraerDataDesdeOption(selectEl) {
        if (!selectEl || !selectEl.value) return null;
        const opt = selectEl.options[selectEl.selectedIndex];
        if (!opt || !opt.value) return null;
        return {
            id: parseInt(opt.value, 10) || 0,
            nombre: opt.dataset.nombre || opt.textContent.trim(),
            sku: opt.dataset.sku || '',
            creador_nombre: opt.dataset.cliente || 'Sistema',
            stock_disponible: parseInt(opt.dataset.stock, 10) || 0,
            stock_kardex_bruto: parseInt(opt.dataset.kardex, 10) || 0,
            reservas_activas: parseInt(opt.dataset.reservado, 10) || 0,
            en_proceso_pedidos: parseInt(opt.dataset.enProceso, 10) || 0,
            cache_inv_disponible: parseInt(opt.dataset.cacheDisp, 10) || 0,
            desfase_cache_vs_kardex: parseInt(opt.dataset.desfase, 10) || 0,
            stock_minimo: parseInt(opt.dataset.minimo, 10) || 10,
            reservas_cruzadas_elegibles: 0,
            reservas_cruzadas_num: 0,
            alertas: []
        };
    }

    function sincronizarOpcionesBloqueadas() {
        const selOri  = document.getElementById('id_producto');
        const selDest = document.getElementById('id_producto_destino');
        const idOri   = selOri.value || '';
        const idDest  = selDest.value || '';

        Array.from(selDest.options).forEach(opt => {
            if (!opt.value) return;
            opt.disabled = (idOri !== '' && opt.value === idOri);
        });
        if (idOri !== '' && idDest === idOri) {
            $(selDest).val('').trigger('change.select2');
            destinoData = null;
            document.getElementById('stock-info-destino').style.display = 'none';
        } else {
            $(selDest).trigger('change.select2');
        }
    }

    function renderAlertas(containerId, alertas, desfase) {
        const box = document.getElementById(containerId);
        if (!box) return;
        const msgs = Array.isArray(alertas) ? [...alertas] : [];
        if (msgs.length === 0 && desfase !== 0) {
            const signo = desfase > 0 ? '+' : '';
            msgs.push('Descuadre cache vs. kardex detectado: ' + signo + desfase + ' u.');
        }
        if (msgs.length === 0) {
            box.classList.add('d-none');
            box.innerHTML = '';
            return;
        }
        box.innerHTML = '<div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Alertas de Auditoría / Descuadre:</div>'
            + '<ul class="mb-0 ps-3">' + msgs.map(m => '<li>' + escaparHtml(m) + '</li>').join('') + '</ul>';
        box.classList.remove('d-none');
    }

    function renderTarjetaOrigen(data) {
        const card = document.getElementById('stock-info');
        if (!data) {
            card.style.display = 'none';
            stockActual = 0;
            return;
        }
        stockActual = parseInt(data.stock_disponible, 10) || 0;
        document.getElementById('nombre-producto-display').textContent = data.nombre || '';
        document.getElementById('sku-display').textContent = data.sku || '--';
        document.getElementById('cliente-display').textContent = data.creador_nombre || 'Sistema';
        document.getElementById('stock-actual').textContent = stockActual;
        document.getElementById('kardex-origen-display').textContent = data.stock_kardex_bruto ?? 0;
        document.getElementById('reservado-origen-display').textContent = data.reservas_activas ?? 0;
        document.getElementById('en-proceso-origen-display').textContent = data.en_proceso_pedidos ?? 0;
        document.getElementById('cache-origen-display').textContent = data.cache_inv_disponible ?? 0;

        const desfase = parseInt(data.desfase_cache_vs_kardex, 10) || 0;
        const badge   = document.getElementById('desfase-origen-badge');
        if (desfase === 0) {
            badge.className = 'badge bg-success ms-1';
            badge.textContent = 'Cuadrado';
        } else {
            badge.className = 'badge bg-danger ms-1';
            badge.textContent = 'Desfase ' + (desfase > 0 ? '+' : '') + desfase;
        }

        renderAlertas('origen-alertas', data.alertas, desfase);
        card.style.display = 'block';
        actualizarBoxReservasCruzadas();
    }

    function renderTarjetaDestino(data) {
        const card = document.getElementById('stock-info-destino');
        if (!data) {
            card.style.display = 'none';
            return;
        }
        document.getElementById('nombre-destino-display').textContent = data.nombre || '';
        document.getElementById('sku-destino-display').textContent = data.sku || '--';
        document.getElementById('cliente-destino-display').textContent = data.creador_nombre || 'Sistema';
        document.getElementById('stock-destino-actual').textContent = data.stock_disponible ?? 0;
        document.getElementById('kardex-destino-display').textContent = data.stock_kardex_bruto ?? 0;
        document.getElementById('reservado-destino-display').textContent = data.reservas_activas ?? 0;
        document.getElementById('en-proceso-destino-display').textContent = data.en_proceso_pedidos ?? 0;
        document.getElementById('cache-destino-display').textContent = data.cache_inv_disponible ?? 0;

        const desfase = parseInt(data.desfase_cache_vs_kardex, 10) || 0;
        const badge   = document.getElementById('desfase-destino-badge');
        if (desfase === 0) {
            badge.className = 'badge bg-success ms-1';
            badge.textContent = 'Cuadrado';
        } else {
            badge.className = 'badge bg-danger ms-1';
            badge.textContent = 'Desfase ' + (desfase > 0 ? '+' : '') + desfase;
        }

        renderAlertas('destino-alertas', data.alertas, desfase);
        card.style.display = 'block';
    }

    function actualizarBoxReservasCruzadas() {
        const box     = document.getElementById('reasignar-reservas-box');
        const chk     = document.getElementById('chk-reasignar-reservas');
        const alcance = document.getElementById('alcance').value;
        const helper  = document.getElementById('alcance-helper');

        if (alcance === 'reasignacion_proceso') {
            helper.textContent = 'Identifica y permite reasignar reservas activas En bodega del cliente destino sobre el SKU origen; el resto se ajusta en Kardex.';
        } else {
            helper.textContent = 'Registra dos asientos compensatorios vinculados por UUID sin alterar pedidos históricos.';
        }

        const unidEleg = origenData ? (parseInt(origenData.reservas_cruzadas_elegibles, 10) || 0) : 0;
        const numEleg  = origenData ? (parseInt(origenData.reservas_cruzadas_num, 10) || 0) : 0;

        if (tipoSeleccionado === 'compensacion_sku' && alcance === 'reasignacion_proceso' && unidEleg > 0) {
            document.getElementById('reservas-cruzadas-detalle').textContent = unidEleg + ' u. en ' + numEleg + ' pedido(s)';
            box.classList.remove('d-none');
        } else {
            chk.checked = false;
            box.classList.add('d-none');
        }
    }

    function consultarDiagnostico(idProd, contraparteId, esOrigen) {
        if (!idProd) return;
        const reqId = esOrigen ? ++reqCounterOrigen : ++reqCounterDestino;
        const url = RUTA_BASE + 'stock/diagnostico_producto?id=' + encodeURIComponent(idProd)
            + (contraparteId ? '&contraparte_id=' + encodeURIComponent(contraparteId) : '');

        fetch(url, {
            method: 'GET',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(r => r.json().catch(() => null))
        .then(resp => {
            if (!resp || !resp.success || !resp.data) return;
            if (esOrigen && reqId !== reqCounterOrigen) return;
            if (!esOrigen && reqId !== reqCounterDestino) return;

            if (esOrigen) {
                origenData = resp.data;
                renderTarjetaOrigen(origenData);
            } else {
                destinoData = resp.data;
                renderTarjetaDestino(destinoData);
            }
            validarYActualizarPreview();
        })
        .catch(() => {
            // Silencioso: se mantienen los datos iniciales de los atributos data-*
        });
    }

    function aplicarModoUI(tipo) {
        const esComp  = (tipo === 'compensacion_sku');
        const esTrans = (tipo === 'transferencia');

        const submodoBox   = document.getElementById('transferencia-submodo');
        const destProdBox  = document.getElementById('producto-destino-container');
        const alcanceBox   = document.getElementById('compensacion-alcance-container');
        const previewBox   = document.getElementById('compensacion-preview');
        const destUbiBox   = document.getElementById('ubicacion-destino-container');
        const origenLabel  = document.querySelector('.origen-label');
        const lblProdPrin  = document.getElementById('label-producto-principal');
        const helperOri    = document.getElementById('helper-producto-origen');
        const badgeRolOri  = document.getElementById('badge-rol-origen');
        const selDestProd  = document.getElementById('id_producto_destino');
        const inpUbiOri    = document.getElementById('ubicacion_origen');
        const inpUbiDest   = document.getElementById('ubicacion_destino');
        const selRefTipo   = document.getElementById('referencia_tipo');
        const formEl       = document.getElementById('formStock');

        if (esTrans || esComp) {
            submodoBox.classList.remove('d-none');
            const btnUbi = document.getElementById('btnSubmodoUbicaciones');
            const btnSku = document.getElementById('btnSubmodoSkus');
            if (esComp) {
                btnUbi.className = 'btn btn-outline-secondary';
                btnSku.className = 'btn btn-primary active';
                btnSku.style.backgroundColor = '#6f42c1';
                btnSku.style.borderColor = '#6f42c1';
                btnUbi.style.backgroundColor = '';
                btnUbi.style.borderColor = '';
            } else {
                btnUbi.className = 'btn btn-primary active';
                btnSku.className = 'btn btn-outline-secondary';
                btnSku.style.backgroundColor = '';
                btnSku.style.borderColor = '';
            }
        } else {
            submodoBox.classList.add('d-none');
        }

        if (esComp) {
            formEl.action = RUTA_BASE + 'stock/compensar_sku';
            document.getElementById('titulo-paso-2').textContent = 'Productos y Alcance de la Compensación';
            lblProdPrin.innerHTML = 'Producto Origen (a liberar / mantener homologado) <span class="text-danger">*</span>';
            helperOri.classList.remove('d-none');
            badgeRolOri.classList.remove('d-none');
            destProdBox.classList.remove('d-none');
            alcanceBox.classList.remove('d-none');
            previewBox.classList.remove('d-none');
            destUbiBox.style.display = 'none';
            inpUbiDest.required = false;
            selDestProd.required = true;
            origenLabel.textContent = '/ Bodega';
            if (!inpUbiOri.value.trim()) {
                inpUbiOri.value = 'Principal';
            }
            if (!selRefTipo.value) {
                selRefTipo.value = 'compensacion_sku';
            }
            if (!document.getElementById('transfer_group_uuid').value) {
                regenerarGrupoUuid();
            }
            document.getElementById('btnGuardar').innerHTML = '<i class="bi bi-arrow-left-right me-2"></i> Ejecutar Compensación SKU';
        } else {
            formEl.action = RUTA_BASE + 'stock/guardar';
            document.getElementById('titulo-paso-2').textContent = 'Detalles del Producto';
            lblProdPrin.innerHTML = 'Producto <span class="text-danger">*</span>';
            helperOri.classList.add('d-none');
            badgeRolOri.classList.add('d-none');
            destProdBox.classList.add('d-none');
            alcanceBox.classList.add('d-none');
            previewBox.classList.add('d-none');
            selDestProd.required = false;
            if (esTrans) {
                destUbiBox.style.display = 'block';
                inpUbiDest.required = true;
                origenLabel.textContent = 'Origen';
            } else {
                destUbiBox.style.display = 'none';
                inpUbiDest.required = false;
                origenLabel.textContent = 'Principal';
            }
            document.getElementById('btnGuardar').innerHTML = '<i class="bi bi-check-lg me-2"></i> Registrar Movimiento';
        }
    }

    window.seleccionarTipo = function(tipo, element) {
        document.querySelectorAll('.type-card').forEach(el => el.classList.remove('selected'));
        if (element) {
            element.classList.add('selected');
        } else {
            const target = document.querySelector('.type-card[data-tipo="' + tipo + '"]');
            if (target) target.classList.add('selected');
        }

        tipoSeleccionado = tipo;
        document.getElementById('tipo_movimiento').value = tipo;
        aplicarModoUI(tipo);
        sincronizarOpcionesBloqueadas();
        actualizarBoxReservasCruzadas();

        if (tipo === 'compensacion_sku') {
            if (origenData && origenData.id) {
                consultarDiagnostico(origenData.id, destinoData ? destinoData.id : null, true);
            }
            if (destinoData && destinoData.id) {
                consultarDiagnostico(destinoData.id, origenData ? origenData.id : null, false);
            }
        }
        validarYActualizarPreview();
    };

    window.cambiarSubmodoTransferencia = function(subtipo) {
        window.seleccionarTipo(subtipo, null);
    };

    function validarYActualizarPreview() {
        const inputCantidad = document.getElementById('cantidad');
        const cantidad      = parseInt(inputCantidad.value, 10) || 0;
        const errorDiv      = document.getElementById('cantidad-error');
        const btnGuardar    = document.getElementById('btnGuardar');

        let errorMsg = '';
        let bloquear = false;

        if (tipoSeleccionado === 'salida' && cantidad > stockActual) {
            errorMsg = '⚠️ Stock insuficiente. Máximo disponible: ' + stockActual;
            bloquear = true;
        }

        if (tipoSeleccionado === 'compensacion_sku') {
            const oriAntes = origenData ? (parseInt(origenData.stock_disponible, 10) || 0) : 0;
            const oriMin   = origenData ? (parseInt(origenData.stock_minimo, 10) || 10) : 10;
            const oriDesp  = oriAntes + cantidad;

            const destAntes = destinoData ? (parseInt(destinoData.stock_disponible, 10) || 0) : 0;
            const destMin   = destinoData ? (parseInt(destinoData.stock_minimo, 10) || 10) : 10;
            const destDesp  = destAntes - cantidad;

            document.getElementById('prev-ori-sku').textContent = origenData ? (origenData.sku || ('#' + origenData.id)) : '--';
            document.getElementById('prev-ori-nombre').textContent = origenData ? origenData.nombre : 'Selecciona producto origen';
            document.getElementById('prev-ori-antes').textContent = oriAntes;
            document.getElementById('prev-ori-despues').textContent = oriDesp;
            document.getElementById('prev-ori-delta').textContent = '(+' + cantidad + ')';
            const stOri = estadoPorStock(oriDesp, oriMin);
            const bOri  = document.getElementById('prev-ori-estado');
            bOri.className = 'badge ' + stOri.cls;
            bOri.textContent = origenData ? stOri.label : '--';

            document.getElementById('prev-dest-sku').textContent = destinoData ? (destinoData.sku || ('#' + destinoData.id)) : '--';
            document.getElementById('prev-dest-nombre').textContent = destinoData ? destinoData.nombre : 'Selecciona producto destino';
            document.getElementById('prev-dest-antes').textContent = destAntes;
            document.getElementById('prev-dest-despues').textContent = destDesp;
            document.getElementById('prev-dest-delta').textContent = '(−' + cantidad + ')';
            const stDest = estadoPorStock(destDesp, destMin);
            const bDest  = document.getElementById('prev-dest-estado');
            bDest.className = 'badge ' + stDest.cls;
            bDest.textContent = destinoData ? stDest.label : '--';

            const destDespEl = document.getElementById('prev-dest-despues');
            destDespEl.className = destDesp < 0 ? 'text-danger' : (destDesp === 0 ? 'text-warning' : 'text-primary');

            const warnBanner = document.getElementById('preview-warning-banner');
            const overrideBox = document.getElementById('override-negativo-box');
            const chkOverride = document.getElementById('permitir_stock_negativo');
            const txtOverride = document.getElementById('autorizacion_negativo_motivo');
            const motOverrideBox = document.getElementById('override-motivo-container');

            if (origenData && destinoData && origenData.id === destinoData.id) {
                errorMsg = 'El Producto Origen y el Producto Destino no pueden ser el mismo SKU.';
                bloquear = true;
            }

            if (destinoData && cantidad > 0 && destDesp < 0) {
                warnBanner.className = 'alert alert-danger py-2 px-3 small mt-3 mb-0';
                warnBanner.innerHTML = '<i class="bi bi-x-octagon-fill me-1"></i><strong>Saldo insuficiente en destino:</strong> '
                    + escaparHtml(destinoData.nombre) + ' tiene <strong>' + destAntes + ' u.</strong> disponibles y quedaría en <strong>'
                    + destDesp + ' u.</strong>'
                    + (ES_ADMIN ? ' Marca el override auditado abajo solo si cuentas con autorización.' : ' Contacta a un Administrador si requieres override auditado.');

                if (overrideBox && ES_ADMIN) {
                    overrideBox.classList.remove('d-none');
                    if (chkOverride.checked) {
                        motOverrideBox.classList.remove('d-none');
                        if (!txtOverride.value.trim()) {
                            bloquear = true;
                            errorMsg = 'Ingresa la justificación de autorización para permitir saldo negativo.';
                        }
                    } else {
                        motOverrideBox.classList.add('d-none');
                        bloquear = true;
                    }
                } else {
                    bloquear = true;
                }
            } else if (destinoData && cantidad > 0 && destDesp === 0) {
                warnBanner.className = 'alert alert-warning py-2 px-3 small mt-3 mb-0';
                warnBanner.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>Advertencia:</strong> '
                    + 'El Producto Destino (' + escaparHtml(destinoData.nombre) + ') quedará <strong>Agotado (0 u.)</strong> tras la compensación.';
                if (overrideBox) {
                    overrideBox.classList.add('d-none');
                    if (chkOverride) chkOverride.checked = false;
                    if (motOverrideBox) motOverrideBox.classList.add('d-none');
                }
            } else {
                warnBanner.className = 'alert alert-warning py-2 px-3 small mt-3 mb-0 d-none';
                warnBanner.innerHTML = '';
                if (overrideBox) {
                    overrideBox.classList.add('d-none');
                    if (chkOverride) chkOverride.checked = false;
                    if (motOverrideBox) motOverrideBox.classList.add('d-none');
                }
            }
        }

        if (errorMsg) {
            errorDiv.textContent = errorMsg;
            errorDiv.classList.remove('d-none');
            inputCantidad.classList.add('is-invalid');
        } else {
            errorDiv.classList.add('d-none');
            inputCantidad.classList.remove('is-invalid');
        }
        btnGuardar.disabled = bloquear;
    }

    function initSelect2Seguro(selector) {
        const el = document.querySelector(selector);
        if (!el || typeof $ === 'undefined' || !$.fn.select2) return;
        if ($(el).hasClass('select2-hidden-accessible')) return;
        if (window.Select2Utils && typeof window.Select2Utils.init === 'function') {
            window.Select2Utils.init(el);
        } else {
            $(el).select2({
                theme: 'bootstrap-5',
                width: '100%',
                allowClear: true,
                placeholder: $(el).data('placeholder') || 'Buscar...'
            });
        }
    }

    function inicializarEventos() {
        initSelect2Seguro('#id_producto');
        initSelect2Seguro('#id_producto_destino');
        regenerarGrupoUuid();

        const selOrigen  = document.getElementById('id_producto');
        const selDestino = document.getElementById('id_producto_destino');

        function onCambioOrigen() {
            origenData = extraerDataDesdeOption(selOrigen);
            sincronizarOpcionesBloqueadas();
            renderTarjetaOrigen(origenData);
            if (origenData) {
                consultarDiagnostico(origenData.id, destinoData ? destinoData.id : null, true);
                if (destinoData) {
                    consultarDiagnostico(destinoData.id, origenData.id, false);
                }
            }
            validarYActualizarPreview();
        }

        function onCambioDestino() {
            destinoData = extraerDataDesdeOption(selDestino);
            renderTarjetaDestino(destinoData);
            if (destinoData) {
                consultarDiagnostico(destinoData.id, origenData ? origenData.id : null, false);
                if (origenData) {
                    consultarDiagnostico(origenData.id, destinoData.id, true);
                }
            } else {
                if (origenData) {
                    origenData.reservas_cruzadas_elegibles = 0;
                    origenData.reservas_cruzadas_num = 0;
                    actualizarBoxReservasCruzadas();
                }
            }
            validarYActualizarPreview();
        }

        $('#id_producto').on('change select2:select select2:clear', onCambioOrigen);
        $('#id_producto_destino').on('change select2:select select2:clear', onCambioDestino);

        document.getElementById('cantidad').addEventListener('input', validarYActualizarPreview);
        document.getElementById('alcance').addEventListener('change', function() {
            actualizarBoxReservasCruzadas();
            validarYActualizarPreview();
        });

        const chkOverride = document.getElementById('permitir_stock_negativo');
        const txtOverride = document.getElementById('autorizacion_negativo_motivo');
        if (chkOverride) {
            chkOverride.addEventListener('change', validarYActualizarPreview);
        }
        if (txtOverride) {
            txtOverride.addEventListener('input', validarYActualizarPreview);
        }

        // Si viene producto preseleccionado por URL
        if (selOrigen.value) {
            onCambioOrigen();
        }

        // Submit handler
        document.getElementById('formStock').addEventListener('submit', function(e) {
            if (!tipoSeleccionado) {
                e.preventDefault();
                Swal.fire({
                    icon: 'warning',
                    title: 'Falta información',
                    text: 'Por favor selecciona un Tipo de Movimiento.'
                });
                window.scrollTo({ top: 0, behavior: 'smooth' });
                return false;
            }

            if (tipoSeleccionado === 'compensacion_sku') {
                e.preventDefault();
                enviarCompensacionSku(this);
                return false;
            }

            if (!this.checkValidity()) {
                e.preventDefault();
                e.stopPropagation();
            }

            const cantidad = parseInt(document.getElementById('cantidad').value, 10) || 0;
            if (tipoSeleccionado === 'salida' && cantidad > stockActual) {
                e.preventDefault();
                Swal.fire({
                    icon: 'error',
                    title: 'Error de Stock',
                    text: 'No tienes suficiente stock para realizar esta salida.'
                });
                return false;
            }

            // Sincronizar referencia_id numérico si aplica en flujo estándar
            const refDoc = document.getElementById('referencia_documento').value.trim();
            document.getElementById('referencia_id').value = /^\d+$/.test(refDoc) ? refDoc : '';

            this.classList.add('was-validated');
        });
    }

    function enviarCompensacionSku(formEl) {
        if (enviandoCompensacion) return;

        const idOri    = parseInt(document.getElementById('id_producto').value, 10) || 0;
        const idDest   = parseInt(document.getElementById('id_producto_destino').value, 10) || 0;
        const cantidad = parseInt(document.getElementById('cantidad').value, 10) || 0;
        const motivo   = document.getElementById('motivo').value.trim();
        const chkOv    = document.getElementById('permitir_stock_negativo');
        const txtOv    = document.getElementById('autorizacion_negativo_motivo');

        if (!idOri || !idDest) {
            Swal.fire({ icon: 'warning', title: 'Faltan productos', text: 'Selecciona tanto Producto Origen como Producto Destino.' });
            return;
        }
        if (idOri === idDest) {
            Swal.fire({ icon: 'error', title: 'SKUs idénticos', text: 'El Producto Origen y el Producto Destino deben ser distintos.' });
            return;
        }
        if (cantidad <= 0) {
            Swal.fire({ icon: 'warning', title: 'Cantidad inválida', text: 'Ingresa una cantidad entera mayor a cero.' });
            return;
        }
        if (!motivo) {
            Swal.fire({ icon: 'warning', title: 'Motivo obligatorio', text: 'Describe el motivo u observaciones de la compensación.' });
            document.getElementById('motivo').focus();
            return;
        }

        const oriAntes  = origenData ? (parseInt(origenData.stock_disponible, 10) || 0) : 0;
        const destAntes = destinoData ? (parseInt(destinoData.stock_disponible, 10) || 0) : 0;
        const oriDesp   = oriAntes + cantidad;
        const destDesp  = destAntes - cantidad;

        if (destDesp < 0 && !(ES_ADMIN && chkOv && chkOv.checked && txtOv && txtOv.value.trim())) {
            Swal.fire({
                icon: 'error',
                title: 'Saldo insuficiente en destino',
                text: 'El SKU destino quedaría en ' + destDesp + ' u. Se requiere autorización explícita de Administrador.'
            });
            return;
        }

        const oriLabel  = origenData ? (origenData.nombre + ' (' + (origenData.sku || '#' + idOri) + ')') : ('#' + idOri);
        const destLabel = destinoData ? (destinoData.nombre + ' (' + (destinoData.sku || '#' + idDest) + ')') : ('#' + idDest);

        Swal.fire({
            icon: destDesp < 0 ? 'warning' : 'question',
            title: 'Confirmar Compensación SKU',
            html: '<div class="text-start small">'
                + '<p class="mb-2"><strong>Origen:</strong> ' + escaparHtml(oriLabel) + '<br>'
                + 'Impacto: <strong>' + oriAntes + ' → ' + oriDesp + '</strong> <span class="text-success">(+' + cantidad + ')</span></p>'
                + '<p class="mb-2"><strong>Destino:</strong> ' + escaparHtml(destLabel) + '<br>'
                + 'Impacto: <strong>' + destAntes + ' → ' + destDesp + '</strong> <span class="text-danger">(−' + cantidad + ')</span></p>'
                + '<div class="alert alert-light border py-2 px-3 mb-0">'
                + '<strong>Cuadre neto: 0</strong> · El SKU origen permanecerá activo y no será eliminado.'
                + '</div></div>',
            showCancelButton: true,
            confirmButtonColor: '#6f42c1',
            confirmButtonText: 'Confirmar y registrar',
            cancelButtonText: 'Cancelar'
        }).then(result => {
            if (!result.isConfirmed) return;

            enviandoCompensacion = true;
            const btnGuardar = document.getElementById('btnGuardar');
            const textoOrigBtn = btnGuardar.innerHTML;
            btnGuardar.disabled = true;
            btnGuardar.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Procesando...';

            const formData = new FormData(formEl);
            formData.set('id_producto_origen', String(idOri));
            formData.set('id_producto_destino', String(idDest));
            formData.set('tipo_movimiento', 'compensacion_sku');

            fetch(RUTA_BASE + 'stock/compensar_sku', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: formData
            })
            .then(async response => {
                const json = await response.json().catch(() => ({
                    success: false,
                    message: 'Respuesta inesperada del servidor (HTTP ' + response.status + ').'
                }));
                return { status: response.status, body: json };
            })
            .then(({ body }) => {
                if (body.success) {
                    const uuid = body.transfer_group_uuid || '';
                    const urlMovs = RUTA_BASE + 'stock/movimientos?grupo=' + encodeURIComponent(uuid);
                    const urlKardex = RUTA_BASE + 'stock/kardex?producto=' + encodeURIComponent(idDest);
                    const resMov = body.reservas_movidas ? ('<br>Reservas reasignadas: <strong>' + body.reservas_movidas + ' u.</strong>') : '';
                    const movIds = (body.movimiento_origen_id || body.movimiento_destino_id)
                        ? ('<br>Movimientos Kardex: <strong>#' + (body.movimiento_origen_id || '—') + '</strong> / <strong>#' + (body.movimiento_destino_id || '—') + '</strong>')
                        : '';

                    Swal.fire({
                        icon: 'success',
                        title: 'Compensación registrada',
                        html: '<div class="text-start small">'
                            + '<p class="mb-2">' + escaparHtml(body.message || '') + '</p>'
                            + '<div class="p-2 rounded bg-light border mb-3">'
                            + 'Grupo UUID: <code>' + escaparHtml(uuid) + '</code>'
                            + movIds + resMov
                            + '<br>Cuadre neto: <strong class="text-success">0</strong>'
                            + '</div>'
                            + '<div class="d-flex flex-wrap gap-2 justify-content-center">'
                            + '<a href="' + urlMovs + '" class="btn btn-sm btn-primary"><i class="bi bi-journal-text me-1"></i>Ver en Reporte Movimientos</a>'
                            + '<a href="' + urlKardex + '" class="btn btn-sm btn-outline-success"><i class="bi bi-file-earmark-text me-1"></i>Ver Kardex Destino</a>'
                            + '</div></div>',
                        confirmButtonText: 'Registrar otra operación'
                    }).then(() => {
                        regenerarGrupoUuid();
                        document.getElementById('cantidad').value = '';
                        document.getElementById('motivo').value = '';
                        document.getElementById('referencia_documento').value = '';
                        if (chkOv) chkOv.checked = false;
                        if (txtOv) txtOv.value = '';
                        consultarDiagnostico(idOri, idDest, true);
                        consultarDiagnostico(idDest, idOri, false);
                        validarYActualizarPreview();
                    });
                } else if (body.code === 'DUPLICATE_OPERATION') {
                    const uuid = body.transfer_group_uuid || document.getElementById('transfer_group_uuid').value;
                    Swal.fire({
                        icon: 'info',
                        title: 'Operación ya registrada',
                        html: '<p class="small mb-2">' + escaparHtml(body.message) + '</p>'
                            + '<a href="' + RUTA_BASE + 'stock/movimientos?grupo=' + encodeURIComponent(uuid) + '" class="btn btn-sm btn-primary">Ver par de movimientos existente</a>',
                        showCancelButton: true,
                        confirmButtonText: 'Generar nuevo UUID',
                        cancelButtonText: 'Cerrar'
                    }).then(r => {
                        if (r.isConfirmed) regenerarGrupoUuid();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'No se pudo completar',
                        text: body.message || 'Error al procesar la compensación.'
                    });
                }
            })
            .catch(err => {
                Swal.fire({
                    icon: 'error',
                    title: 'Error de conexión',
                    text: 'No se pudo comunicar con el servidor: ' + (err.message || err)
                });
            })
            .finally(() => {
                enviandoCompensacion = false;
                btnGuardar.disabled = false;
                btnGuardar.innerHTML = textoOrigBtn;
                validarYActualizarPreview();
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', inicializarEventos);
    } else {
        inicializarEventos();
    }
})();
</script>
