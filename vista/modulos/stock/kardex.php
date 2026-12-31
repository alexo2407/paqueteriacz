<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../utils/session.php';
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/producto.php';

start_secure_session();
require_login();

// Obtener filtro de usuario (proveedores solo ven sus productos)
$filtroUsuario = getIdUsuarioCreadorFilter();

$productoId = $_GET['producto'] ?? '';
$producto = null;

// Obtener productos con filtro de usuario
$productos = ProductoModel::listarConInventario($filtroUsuario);

// Si hay producto seleccionado, verificar que tenga permiso
if ($productoId) {
    $producto = ProductoModel::obtenerPorId($productoId);
    // Verificar permiso de acceso
    if ($producto && !canViewProduct($producto)) {
        $producto = null; // No tiene permiso
    }
}

// Obtener fechas del filtro o usar valores por defecto (mes actual)
$fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
$fechaFin = $_GET['fecha_fin'] ?? date('Y-m-d');

$kardexData = [
    'saldo_inicial' => 0,
    'movimientos' => [],
    'saldo_final' => 0
];

// Obtener ID de orden si existe
$numeroOrden = $_GET['numero_orden'] ?? null;

if ($producto || $numeroOrden) {
    // Si hay producto o número de orden, obtener reporte kardex
    require_once __DIR__ . '/../../../modelo/stock.php';
    $prodId = $producto ? $producto['id'] : null;
    $kardexData = StockModel::generarReporteKardex($prodId, $fechaInicio, $fechaFin, $numeroOrden);

    // Si buscamos por orden y no hay producto seleccionado, no mostramos info específica de un solo producto
    if (!$producto && $numeroOrden) {
        $producto = [
            'nombre' => 'Resultados para Orden #' . htmlspecialchars($numeroOrden),
            'sku' => 'Varios',
            'stock_total' => '-',
            'precio_usd' => '-' 
        ];
    }
}
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<style>
.kardex-header {
    background: linear-gradient(135deg, #093028 0%, #237A57 100%);
    color: white;
    padding: 2rem;
    border-radius: 16px;
    margin-bottom: 2rem;
    box-shadow: 0 4px 20px rgba(17, 153, 142, 0.2);
}
.product-card {
    border: none;
    border-radius: 12px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.05);
    background: white;
    overflow: hidden;
}
.info-box {
    background: #f8f9fa;
    border-radius: 10px;
    padding: 1.5rem;
    height: 100%;
    transition: transform 0.2s;
    border-left: 4px solid #0B4EA2;
}
.info-box:hover {
    transform: translateY(-2px);
    background: white;
    box-shadow: 0 5px 15px rgba(0,0,0,0.05);
}
.info-label {
    text-transform: uppercase;
    font-size: 0.75rem;
    font-weight: 700;
    color: #6c757d;
    margin-bottom: 0.5rem;
    letter-spacing: 0.5px;
}
.info-value {
    font-size: 1.25rem;
    font-weight: 600;
    color: #212529;
}
.search-card {
    background: white; 
    border-radius: 12px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.05);
    border: none;
}
.table-kardex th {
    background-color: #f8f9fa;
    font-weight: 600;
    color: #495057;
    border-bottom: 2px solid #e9ecef;
}
.badge-mov {
    font-weight: 500;
    font-size: 0.8em;
    padding: 0.4em 0.8em;
    border-radius: 4px;
}
.badge-entrada { background-color: #0B4EA2; color: white; }
.badge-salida { background-color: #dc3545; color: white; }
.badge-ajuste { background-color: #ffc107; color: #212529; }
.badge-compensacion { background-color: #6f42c1; color: white; }

@media print {
    .no-print { display: none !important; }
    .kardex-header { background: white; color: black; padding: 0; box-shadow: none; margin-bottom: 1rem; }
    .kardex-header h2 { color: black; }
    .card { border: 1px solid #ddd; box-shadow: none; }
    .info-box { border: 1px solid #eee; }
    .table-responsive { overflow: visible; }
}
</style>

<div class="container-fluid py-4">
    <!-- Header -->
    <div class="kardex-header d-flex justify-content-between align-items-center">
        <div>
            <h2 class="mb-1 fw-bold"><i class="bi bi-file-earmark-text me-2"></i> Reporte Kardex</h2>
            <p class="mb-0 opacity-75">Historial detallado de movimientos por producto</p>
        </div>
        <div class="no-print">
            <a href="<?php echo RUTA_URL; ?>stock/listar" class="btn btn-outline-light border-2 text-white fw-bold">
                <i class="bi bi-arrow-left me-1"></i> Volver lista
            </a>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card search-card mb-4 no-print">
        <div class="card-body p-4">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label fw-bold text-muted small"><i class="bi bi-search me-1"></i> PRODUCTO (Opcional si usas Orden)</label>
                    <select class="form-select select2-searchable" name="producto" data-placeholder="Selecciona un producto...">
                        <option value="">Selecciona un producto...</option>
                        <?php foreach ($productos as $p): ?>
                            <option value="<?php echo $p['id']; ?>" <?php echo ($productoId == $p['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($p['nombre']); ?>
                                - Stock: <?php echo (int)($p['stock_total'] ?? 0); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <!-- Nuevo filtro por Orden -->
                <div class="col-md-2">
                     <label class="form-label fw-bold text-muted small"><i class="bi bi-hash me-1"></i> No. ORDEN</label>
                     <input type="text" class="form-control" name="numero_orden" value="<?php echo htmlspecialchars($numeroOrden ?? ''); ?>" placeholder="Ej: 79989888">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold text-muted small"><i class="bi bi-calendar-event me-1"></i> DESDE</label>
                    <input type="date" class="form-control" name="fecha_inicio" value="<?php echo $fechaInicio; ?>" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-bold text-muted small"><i class="bi bi-calendar-event me-1"></i> HASTA</label>
                    <input type="date" class="form-control" name="fecha_fin" value="<?php echo $fechaFin; ?>" required>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-success w-100 fw-bold shadow-sm" style="background: #0B4EA2; border-color: #0B4EA2;">
                        <i class="bi bi-search"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($producto): ?>
        <!-- Información del Producto -->
        <div class="card product-card mb-4">
            <div class="card-header bg-white border-bottom p-4 d-flex justify-content-between align-items-center">
                <h4 class="mb-0 fw-bold text-dark">
                    <i class="bi bi-box-seam me-2 text-success"></i> <?php echo htmlspecialchars($producto['nombre']); ?>
                </h4>
                <div class="d-flex align-items-center gap-3 no-print">
                     <a href="<?php echo RUTA_URL; ?>stock/crear?producto=<?php echo $productoId; ?>" class="btn btn-primary btn-sm">
                        <i class="bi bi-plus-circle me-1"></i> Nuevo Movimiento
                    </a>
                    <button class="btn btn-light btn-sm border" onclick="window.print()">
                        <i class="bi bi-printer me-1"></i> Imprimir
                    </button>
                </div>
            </div>
            <div class="card-body p-4">
                <div class="row g-4">
                    <?php if ($producto && (!isset($numeroOrden) || !$numeroOrden || isset($_GET['producto']) && $_GET['producto'])): ?>
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box">
                            <div class="info-label">Código SKU</div>
                            <div class="info-value text-break"><?php echo htmlspecialchars($producto['sku'] ?? 'N/A'); ?></div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box" style="border-left-color: #38bdf8;">
                            <div class="info-label">Precio Unitario</div>
                            <div class="info-value text-success">$<?php echo number_format($producto['precio_usd'] ?? 0, 2); ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box" style="border-left-color: #ffc107;">
                            <div class="info-label">Saldo Inicial Período</div>
                            <div class="info-value">
                                <?php echo number_format($kardexData['saldo_inicial']); ?>
                            </div>
                        </div>
                    </div>
                    
                    <?php if ($producto && (!isset($numeroOrden) || !$numeroOrden || isset($_GET['producto']) && $_GET['producto'])): ?>
                    <div class="col-md-3 col-sm-6">
                        <div class="info-box" style="border-left-color: #0dcaf0;">
                            <div class="info-label">Stock Actual</div>
                            <div class="info-value">
                                <span class="badge bg-primary text-white fs-5 px-3 rounded-pill"><?php echo (int)($producto['stock_total'] ?? 0); ?></span>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Tabla Historial -->
        <div class="card product-card">
            <div class="card-header bg-light p-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold text-muted text-uppercase"><i class="bi bi-clock-history me-1"></i> Historial de Movimientos</h6>
                <small class="text-muted">Del <?php echo date('d/m/Y', strtotime($fechaInicio)); ?> al <?php echo date('d/m/Y', strtotime($fechaFin)); ?></small>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-kardex mb-0 align-middle">
                        <thead>
                            <tr>
                                <th class="ps-4">Fecha</th>
                                <th>Tipo</th>
                                <th>Producto</th> <!-- Nueva Columna -->
                                <th>Origen</th>
                                <th>Referencia</th>
                                <th>Motivo / Descripción</th>
                                <th class="text-center">Entrada</th>
                                <th class="text-center">Salida</th>
                                <th class="text-end pe-4">Saldo</th>
                                <th>Usuario</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Saldo Inicial Row -->
                            <tr class="table-light">
                                <td colspan="8" class="ps-4 text-end fw-bold text-muted fst-italic">Saldo al iniciar el período:</td>
                                <td class="text-end pe-4 fw-bold"><?php echo number_format($kardexData['saldo_inicial']); ?></td>
                                <td></td>
                            </tr>

                            <?php if (empty($kardexData['movimientos'])): ?>
                                <tr>
                                    <td colspan="10" class="text-center py-5 text-muted">
                                        <i class="bi bi-calendar-x fs-1 d-block mb-2 text-secondary opacity-25"></i>
                                        No hay movimientos registrados en este rango de fechas.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($kardexData['movimientos'] as $index => $mov): 
                                    $cantidad = (int)$mov['cantidad'];
                                    $isEntrada = $cantidad > 0;
                                    $tipoClass = $isEntrada ? 'badge-entrada' : 'badge-salida';
                                    if ($mov['tipo_movimiento'] === 'ajuste') $tipoClass = 'badge-ajuste';
                                    
                                    $grupoUuid = StockModel::extraerGrupoUuid($mov['transfer_group_uuid'] ?? null, $mov['motivo'] ?? null);
                                    $refDocTxt = trim((string)($mov['referencia_documento'] ?? ''));

                                    // Corregir etiqueta visual si la base de datos dice ENTRADA pero es negativo
                                    $textoMostrar = $mov['tipo_movimiento'];
                                    if ($mov['tipo_movimiento'] === 'compensacion_sku' || !empty($grupoUuid)) {
                                        $tipoClass = 'badge-compensacion';
                                        $textoMostrar = 'COMPENSACIÓN SKU';
                                    } elseif (!$isEntrada && strtoupper($textoMostrar) === 'ENTRADA') {
                                        $textoMostrar = 'SALIDA';
                                    }
                                    
                                    // Determinar si es combo
                                    $esCombo = isset($mov['es_combo']) && $mov['es_combo'] == 1;
                                    // Restaurado: Mostrar siempre el desglose si es combo, sin importar el filtro
                                    $tieneProductosCombo = $esCombo && isset($mov['productos_combo']) && count($mov['productos_combo']) > 0;
                                    $rowId = 'mov-' . $mov['id'];
                                    $detailRowId = 'detail-' . $mov['id'];
                                ?>
                                <tr id="<?php echo $rowId; ?>" <?php echo $tieneProductosCombo ? 'style="cursor: pointer;"' : ''; ?>>
                                    <td class="ps-4 text-nowrap"><?php echo date('d/m/Y H:i', strtotime($mov['fecha'])); ?></td>
                                    <td>
                                        <span class="badge-mov <?php echo $tipoClass; ?> text-uppercase">
                                            <?php echo htmlspecialchars($textoMostrar); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark"><?php echo htmlspecialchars($mov['producto_nombre'] ?? $producto['nombre']); ?></div>
                                        <small class="text-muted"><?php echo htmlspecialchars($mov['producto_sku'] ?? ($producto['sku'] ?? '')); ?></small>
                                    </td>
                                    <td>
                                        <?php if ($esCombo): ?>
                                            <span class="badge bg-info text-white" title="Este producto fue parte de un combo">
                                                <i class="bi bi-boxes"></i> COMBO
                                            </span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary text-white">
                                                <i class="bi bi-box"></i> INDIVIDUAL
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($tieneProductosCombo): ?>
                                            <i class="bi bi-chevron-down ms-1 expand-icon" id="icon-<?php echo $mov['id']; ?>"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($grupoUuid)): ?>
                                            <a href="<?php echo RUTA_URL; ?>stock/movimientos?grupo=<?php echo urlencode($grupoUuid); ?>"
                                               class="badge badge-compensacion text-decoration-none d-inline-flex align-items-center gap-1 mb-1"
                                               title="Ver ambas piernas (UUID: <?php echo htmlspecialchars($grupoUuid); ?>)">
                                                <i class="bi bi-link-45deg"></i>
                                                <?php echo htmlspecialchars(substr($grupoUuid, 0, 8)); ?>…
                                            </a>
                                            <?php if (!empty($mov['referencia_id'])): ?>
                                                <small class="d-block">
                                                    <a href="<?php echo RUTA_URL; ?>stock/kardex?producto=<?php echo (int)$mov['referencia_id']; ?>"
                                                       class="text-decoration-none" style="color:#6f42c1;"
                                                       title="Abrir Kardex del producto contraparte">
                                                        vs. <?php echo htmlspecialchars($mov['contraparte_sku'] ?: ($mov['contraparte_nombre'] ?: ('#' . (int)$mov['referencia_id']))); ?>
                                                    </a>
                                                </small>
                                            <?php endif; ?>
                                            <?php if ($refDocTxt !== ''): ?>
                                                <small class="d-block text-muted"><i class="bi bi-file-earmark-text"></i> <?php echo htmlspecialchars($refDocTxt); ?></small>
                                            <?php endif; ?>
                                        <?php elseif (!empty($mov['referencia_tipo'])): ?>
                                            <small class="d-block fw-bold text-secondary"><?php echo htmlspecialchars(ucfirst($mov['referencia_tipo'])); ?></small>
                                            <?php if ($mov['numero_orden']): ?>
                                                <a href="<?php echo RUTA_URL; ?>pedidos/ver/<?php echo $mov['referencia_id']; ?>" class="text-decoration-none">
                                                    <small class="text-primary">#<?php echo htmlspecialchars($mov['numero_orden']); ?></small>
                                                </a>
                                            <?php elseif ($refDocTxt !== ''): ?>
                                                <small class="text-muted"><?php echo htmlspecialchars($refDocTxt); ?></small>
                                            <?php else: ?>
                                                <small class="text-muted">#<?php echo htmlspecialchars($mov['referencia_id'] ?? '-'); ?></small>
                                            <?php endif; ?>
                                        <?php elseif ($refDocTxt !== ''): ?>
                                            <small class="text-muted"><?php echo htmlspecialchars($refDocTxt); ?></small>
                                        <?php else: ?>
                                            <span class="text-muted small">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($mov['motivo'] ?? '-'); ?></td>
                                    
                                    <!-- Entrada -->
                                    <td class="text-center text-success fw-bold bg-light bg-opacity-10">
                                        <?php echo $isEntrada ? '+' . number_format($cantidad) : ''; ?>
                                    </td>
                                    
                                    <!-- Salida -->
                                    <td class="text-center text-danger fw-bold bg-light bg-opacity-10">
                                        <?php echo !$isEntrada ? number_format(abs($cantidad)) : ''; ?>
                                    </td>
                                    
                                    <td class="text-end pe-4 fw-bold text-dark">
                                        <?php echo number_format($mov['saldo']); ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="bg-light rounded-circle text-center me-2" style="width:25px; height:25px; line-height:25px;">
                                                <i class="bi bi-person-fill text-secondary small"></i>
                                            </div>
                                            <small class="text-muted"><?php echo htmlspecialchars($mov['usuario'] ?? 'Sistema'); ?></small>
                                        </div>
                                    </td>
                                </tr>
                                
                                <!-- Fila expandible con productos del combo -->
                                <?php if ($tieneProductosCombo): ?>
                                <tr id="<?php echo $detailRowId; ?>" class="combo-detail-row" style="display: none;">
                                    <td colspan="9" class="bg-light">
                                        <div class="p-3">
                                            <h6 class="mb-2 text-muted">
                                                <i class="bi bi-boxes me-1"></i> 
                                                Productos incluidos en el combo <strong>#<?php echo htmlspecialchars($mov['numero_orden']); ?></strong>:
                                            </h6>
                                            <table class="table table-sm table-borderless mb-0">
                                                <thead>
                                                    <tr>
                                                        <th>Producto</th>
                                                        <th>SKU</th>
                                                        <th class="text-center">Cantidad</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($mov['productos_combo'] as $prod): ?>
                                                    <tr>
                                                        <td>
                                                            <i class="bi bi-box-seam text-muted me-1"></i>
                                                            <?php echo htmlspecialchars($prod['producto_nombre']); ?>
                                                        </td>
                                                        <td>
                                                            <code class="text-secondary"><?php echo htmlspecialchars($prod['sku'] ?? 'N/A'); ?></code>
                                                        </td>
                                                        <td class="text-center">
                                                            <span class="badge bg-secondary"><?php echo (int)$prod['cantidad']; ?></span>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                                <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($kardexData['movimientos'])): ?>
                        <tfoot>
                            <tr class="table-light border-top">
                                <td colspan="7" class="ps-4 text-end fw-bold text-dark">Saldo Final del período:</td>
                                <td class="text-end pe-4 fw-bold fs-6 text-primary"><?php echo number_format($kardexData['saldo_final']); ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

    <?php else: ?>
        <!-- Estado Vacío -->
        <div class="card border-0 shadow-sm rounded-4 py-5 text-center mt-5">
            <div class="card-body">
                <div class="mb-4 text-muted opacity-25">
                    <i class="bi bi-clipboard-data" style="font-size: 5rem;"></i>
                </div>
                <h3 class="fw-bold text-dark">Consulta de Kardex</h3>
                <p class="text-muted col-md-6 mx-auto">
                    Selecciona un producto y un rango de fechas para visualizar su historial detallado de movimientos.
                </p>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>

<script>
    $(document).ready(function() {
        $('.select2-searchable').select2({
            theme: "bootstrap-5",
            width: '100%',
            allowClear: true,
            placeholder: "Selecciona un producto...",
            language: {
                noResults: function() {
                    return "No se encontraron resultados";
                },
                searching: function() {
                    return "Buscando...";
                }
            }
        });
        
        // Expand/Collapse combo products
        $('tr[id^="mov-"]').on('click', function() {
            const movId = $(this).attr('id').replace('mov-', '');
            const detailRow = $('#detail-' + movId);
            const icon = $('#icon-' + movId);
            
            // Solo expandir si tiene productos combo
            if (detailRow.length > 0) {
                detailRow.slideToggle(200);
                
                // Rotar icono
                if (icon.hasClass('bi-chevron-down')) {
                    icon.removeClass('bi-chevron-down').addClass('bi-chevron-up');
                } else {
                    icon.removeClass('bi-chevron-up').addClass('bi-chevron-down');
                }
            }
        });
    });
</script>
