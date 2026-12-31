<?php
$usaDataTables = true;
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../utils/session.php';
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/stock.php';
require_once __DIR__ . '/../../../modelo/producto.php';
require_once __DIR__ . '/../../../modelo/usuario.php';

start_secure_session();
require_login();

// Verificar si es administrador
$esAdmin = isSuperAdmin();

// Obtener filtro de usuario 
// Para admin: puede filtrar por cualquier proveedor via GET, o ver todos
// Para proveedor: solo ve sus propios movimientos
$filtroUsuario = getIdUsuarioCreadorFilter();

// Si es admin y hay un filtro de proveedor en GET, usarlo
$proveedorFiltro = $_GET['proveedor'] ?? '';
if ($esAdmin && $proveedorFiltro !== '') {
    $filtroUsuario = (int)$proveedorFiltro;
}

// Obtener lista de proveedores para el dropdown (solo para admin)
$proveedores = [];
if ($esAdmin) {
    $usuarioModel = new UsuarioModel();
    $proveedores = $usuarioModel->obtenerUsuariosPorRolNombre(ROL_NOMBRE_PROVEEDOR);
}

// Obtener filtros de la URL
$tipoFiltro = $_GET['tipo'] ?? '';

// Por defecto: desde el inicio del año → fecha del último movimiento
$db_temp = (new Conexion())->conectar();
$lastMovRow = $db_temp->query('SELECT DATE(MAX(created_at)) AS ultima, DATE(MIN(created_at)) AS primera FROM stock')->fetch(PDO::FETCH_ASSOC);
$ultimoMovimiento = $lastMovRow['ultima'] ?? date('Y-m-d');
$inicioPorDefecto = date('Y-01-01');   // 1 enero del año actual

$fechaInicio = $_GET['fecha_inicio'] ?? $inicioPorDefecto;
$fechaFin    = $_GET['fecha_fin']    ?? $ultimoMovimiento;

// Construir filtros
$filtros = [];
if ($tipoFiltro) {
    $filtros['tipo_movimiento'] = $tipoFiltro;
}
// Aplicar filtro de usuario
if ($filtroUsuario !== null) {
    $filtros['id_usuario'] = $filtroUsuario;
}

// Obtener movimientos filtrados
$movimientos = StockModel::obtenerMovimientosPorFecha($fechaInicio, $fechaFin, $filtros);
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
.filter-card {
    border: none;
    border-radius: 12px;
    box-shadow: 0 2px 15px rgba(0,0,0,0.05);
    background: white;
}
.table-card {
    border: none;
    border-radius: 12px;
    box-shadow: 0 4px 6px rgba(0,0,0,0.05);
    overflow: hidden;
}
.table thead th {
    background-color: #f8f9fa;
    border-bottom: 2px solid #e9ecef;
    font-weight: 600;
    color: #495057;
    text-transform: uppercase;
    font-size: 0.85rem;
    padding: 1rem;
}
.table tbody td {
    padding: 1rem;
    vertical-align: middle;
}
.badge-movement {
    padding: 0.5em 0.8em;
    border-radius: 6px;
    font-weight: 500;
    font-size: 0.85rem;
}
.btn-action-light {
    background: rgba(255,255,255,0.2);
    color: white;
    border: 1px solid rgba(255,255,255,0.3);
    transition: all 0.3s;
}
.btn-action-light:hover {
    background: rgba(255,255,255,0.3);
    color: white;
}
.legend-item {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.9rem;
    color: #6c757d;
}
</style>

<div class="container-fluid py-4">
    <!-- Header -->
    <div class="stock-header d-flex justify-content-between align-items-center">
        <div>
            <h2 class="mb-1 fw-bold"><i class="bi bi-arrow-down-up me-2"></i> Movimientos de Stock</h2>
            <p class="mb-0 opacity-75">Historial completo de entradas, salidas y ajustes de inventario</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?php echo RUTA_URL; ?>stock/kardex" class="btn btn-action-light">
                <i class="bi bi-file-earmark-text me-1"></i> Reporte Kardex
            </a>
            <a href="<?php echo RUTA_URL; ?>stock/crear" class="btn btn-light text-success fw-bold shadow-sm">
                <i class="bi bi-plus-circle me-1"></i> Nuevo Movimiento
            </a>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card filter-card mb-4">
        <div class="card-body p-4">
            <form method="GET">
                <div class="row g-3 align-items-end">
                    <?php if ($esAdmin && !empty($proveedores)): ?>
                    <!-- Filtro por Cliente (solo Admin) -->
                    <div class="col-md-3">
                        <label class="form-label fw-bold small text-muted">
                            <i class="bi bi-person-badge"></i> Cliente
                        </label>
                        <select name="proveedor" class="form-select select2-searchable" data-placeholder="Filtrar por cliente...">
                            <option value="">Todos los clientes</option>
                            <?php foreach ($proveedores as $prov): ?>
                                <option value="<?php echo $prov['id']; ?>" <?php echo $proveedorFiltro == $prov['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($prov['nombre']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>

                    <div class="col-md-<?php echo $esAdmin ? '2' : '3'; ?>">
                        <label class="form-label fw-bold small text-muted"><i class="bi bi-filter"></i> Tipo</label>
                        <select name="tipo" class="form-select select2-searchable" data-placeholder="Tipo de movimiento...">
                            <option value="">Todos los tipos</option>
                            <option value="entrada" <?php echo $tipoFiltro === 'entrada' ? 'selected' : ''; ?>>Entradas</option>
                            <option value="salida" <?php echo $tipoFiltro === 'salida' ? 'selected' : ''; ?>>Salidas</option>
                            <option value="ajuste" <?php echo $tipoFiltro === 'ajuste' ? 'selected' : ''; ?>>Ajustes</option>
                            <option value="devolucion" <?php echo $tipoFiltro === 'devolucion' ? 'selected' : ''; ?>>Devoluciones</option>
                            <option value="transferencia" <?php echo $tipoFiltro === 'transferencia' ? 'selected' : ''; ?>>Transferencias</option>
                            <option value="compensacion_sku" <?php echo $tipoFiltro === 'compensacion_sku' ? 'selected' : ''; ?>>Compensación SKU</option>
                        </select>
                    </div>

                    <div class="col-md-<?php echo $esAdmin ? '2' : '3'; ?>">
                        <label class="form-label fw-bold small text-muted"><i class="bi bi-calendar-event"></i> Desde</label>
                        <input type="date" name="fecha_inicio" class="form-control" value="<?php echo htmlspecialchars($fechaInicio); ?>">
                    </div>

                    <div class="col-md-<?php echo $esAdmin ? '2' : '3'; ?>">
                        <label class="form-label fw-bold small text-muted"><i class="bi bi-calendar-event"></i> Hasta</label>
                        <input type="date" name="fecha_fin" class="form-control" value="<?php echo htmlspecialchars($fechaFin); ?>">
                    </div>

                    <div class="col-md-<?php echo $esAdmin ? '3' : '3'; ?>">
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary flex-fill fw-bold">
                                <i class="bi bi-funnel me-1"></i> Filtrar
                            </button>
                            <a href="<?php echo RUTA_URL; ?>stock/listar" class="btn btn-outline-secondary" title="Limpiar Filtros">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        </div>
                    </div>
                </div>
                
                <?php if ($esAdmin && $proveedorFiltro): ?>
                <div class="alert alert-primary mt-3 mb-0 py-2 border-0 bg-primary text-white d-flex align-items-center">
                    <i class="bi bi-info-circle-fill me-2"></i> 
                    <span>Mostrando movimientos del proveedor: <strong><?php 
                        foreach ($proveedores as $p) {
                            if ($p['id'] == $proveedorFiltro) {
                                echo htmlspecialchars($p['nombre']);
                                break;
                            }
                        }
                    ?></strong></span>
                </div>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- Leyenda Rápida -->
    <div class="d-flex flex-wrap gap-4 mb-3 px-2">
        <div class="legend-item"><span class="badge bg-success rounded-circle p-1"> </span> Entrada</div>
        <div class="legend-item"><span class="badge bg-danger rounded-circle p-1"> </span> Salida</div>
        <div class="legend-item"><span class="badge bg-warning rounded-circle p-1"> </span> Ajuste</div>
        <div class="legend-item"><span class="badge bg-info rounded-circle p-1"> </span> Devolución</div>
        <div class="legend-item"><span class="badge bg-primary rounded-circle p-1"> </span> Transferencia</div>
        <div class="legend-item"><span class="badge rounded-circle p-1" style="background-color:#6f42c1;"> </span> Compensación SKU</div>
    </div>

    <!-- Tabla de Movimientos -->
    <div class="card table-card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table id="tablaStock" class="table table-hover align-middle mb-0" style="width:100%">
                    <thead>
                        <tr>
                            <th class="ps-4">Fecha/Hora</th>
                            <th>Tipo</th>
                            <th>Producto</th>
                            <th class="text-end">Cantidad</th>
                            <th>Ubicación</th>
                            <th>Motivo</th>
                            <th>Usuario</th>
                            <th>Referencia</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($movimientos)): ?>
                            <?php foreach ($movimientos as $mov): 
                                $nombreProducto = !empty($mov['producto']) ? htmlspecialchars($mov['producto']) : 'Producto N/A';
                                
                                $tipoMov = $mov['tipo_movimiento'] ?? null;
                                if (!$tipoMov) $tipoMov = ($mov['cantidad'] >= 0) ? 'entrada' : 'salida';
                                
                                $badges = [
                                    'entrada' => '<span class="badge bg-success text-white badge-movement"><i class="bi bi-arrow-down-circle me-1"></i> Entrada</span>',
                                    'salida' => '<span class="badge bg-danger text-white badge-movement"><i class="bi bi-arrow-up-circle me-1"></i> Salida</span>',
                                    'ajuste' => '<span class="badge bg-warning text-dark badge-movement"><i class="bi bi-wrench me-1"></i> Ajuste</span>',
                                    'devolucion' => '<span class="badge bg-info text-white badge-movement"><i class="bi bi-arrow-counterclockwise me-1"></i> Devolución</span>',
                                    'transferencia' => '<span class="badge bg-primary text-white badge-movement"><i class="bi bi-arrow-left-right me-1"></i> Transf.</span>',
                                    'compensacion_sku' => '<span class="badge text-white badge-movement" style="background-color:#6f42c1;"><i class="bi bi-arrow-left-right me-1"></i> Comp. SKU</span>'
                                ];
                                $tipoBadge = $badges[$tipoMov] ?? '<span class="badge bg-secondary badge-movement">Otro</span>';
                                $grupoUuid = StockModel::extraerGrupoUuid($mov['transfer_group_uuid'] ?? null, $mov['motivo'] ?? null);
                                $refDocTxt = trim((string)($mov['referencia_documento'] ?? ''));
                                
                                $ubicacion = '';
                                if ($tipoMov === 'transferencia') {
                                    $ubicacion = htmlspecialchars($mov['ubicacion_origen'] ?? '') . ' → ' . htmlspecialchars($mov['ubicacion_destino'] ?? '');
                                } else {
                                    $ubicacion = htmlspecialchars($mov['ubicacion_origen'] ?? $mov['ubicacion_destino'] ?? 'Principal');
                                }
                                
                                $cantidadReal = (int)$mov['cantidad'];
                                $cantidadClass = $cantidadReal >= 0 ? 'text-success' : 'text-danger';
                                $cantidadSigno = $cantidadReal >= 0 ? '+' : '';
                                
                                $fechaRaw = $mov['created_at'] ?? $mov['updated_at'] ?? null;
                                $fechaTs  = ($fechaRaw && strtotime($fechaRaw) > 86400) ? strtotime($fechaRaw) : 0;
                                $fechaFormateada = $fechaTs > 0 ? date('d/m/Y H:i', $fechaTs) : '<span class="text-muted">-</span>';
                            ?>
                                <tr>
                                    <td class="ps-4 text-nowrap" data-order="<?php echo $fechaTs; ?>"><?php echo $fechaFormateada; ?></td>
                                    <td><?php echo $tipoBadge; ?></td>
                                    <td>
                                        <div class="fw-bold text-dark"><?php echo $nombreProducto; ?></div>
                                    </td>
                                    <td class="text-end <?php echo $cantidadClass; ?> fw-bold fs-6">
                                        <?php echo $cantidadSigno . $cantidadReal; ?>
                                    </td>
                                    <td><small class="text-muted"><i class="bi bi-geo-alt me-1"></i><?php echo $ubicacion; ?></small></td>
                                    <td class="text-muted small">
                                        <?php echo htmlspecialchars(mb_strimwidth($mov['motivo'] ?? '', 0, 40, "...")); ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="avatar-circle-sm bg-light text-secondary me-2 rounded-circle d-flex align-items-center justify-content-center" style="width:24px;height:24px;font-size:10px;">
                                                <?php echo strtoupper(substr($mov['usuario_nombre'] ?? 'U', 0, 1)); ?>
                                            </div>
                                            <span class="small"><?php echo htmlspecialchars($mov['usuario_nombre'] ?? 'N/A'); ?></span>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!empty($grupoUuid)): ?>
                                            <a href="<?php echo RUTA_URL; ?>stock/movimientos?grupo=<?php echo urlencode($grupoUuid); ?>"
                                               class="badge text-white text-decoration-none d-inline-flex align-items-center gap-1"
                                               style="background-color:#6f42c1;"
                                               title="Ver ambas piernas de compensación (UUID: <?php echo htmlspecialchars($grupoUuid); ?>)">
                                                <i class="bi bi-link-45deg"></i>
                                                <?php echo htmlspecialchars(substr($grupoUuid, 0, 8)); ?>…
                                            </a>
                                            <?php if (!empty($mov['contraparte_sku']) || !empty($mov['contraparte_nombre'])): ?>
                                                <div class="small text-muted mt-1">
                                                    vs. <?php echo htmlspecialchars($mov['contraparte_sku'] ?: $mov['contraparte_nombre']); ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($refDocTxt !== ''): ?>
                                                <div class="small text-secondary"><i class="bi bi-file-earmark-text"></i> <?php echo htmlspecialchars($refDocTxt); ?></div>
                                            <?php endif; ?>
                                        <?php elseif (!empty($mov['referencia_tipo']) && !empty($mov['referencia_id'])): ?>
                                            <span class="badge bg-light text-secondary border">
                                                ID: <?php echo $mov['referencia_id']; ?>
                                            </span>
                                            <?php if ($refDocTxt !== ''): ?>
                                                <div class="small text-muted mt-1"><?php echo htmlspecialchars($refDocTxt); ?></div>
                                            <?php endif; ?>
                                        <?php elseif ($refDocTxt !== ''): ?>
                                            <span class="badge bg-light text-secondary border"><?php echo htmlspecialchars($refDocTxt); ?></span>
                                        <?php else: ?>
                                            <span class="text-muted small">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>

<script>
    $(document).ready(function() {
        // Inicializar Select2
        $('.select2-searchable').select2({
            theme: "bootstrap-5",
            width: '100%',
            selectionCssClass: "select2--small",
            dropdownCssClass: "select2--small"
        });

        // Inicializar DataTables
        $('#tablaStock').DataTable({
            language: {
                url: '<?= RUTA_URL ?>vista/js/datatables-es-ES.json'
            },
            order: [[0, 'desc']], // Ordenar por fecha descendente
            pageLength: 25,
            responsive: true,
            dom: '<"d-flex justify-content-between align-items-center mb-3"lf>rt<"d-flex justify-content-between align-items-center mt-3"ip>',
        });
    });
</script>
