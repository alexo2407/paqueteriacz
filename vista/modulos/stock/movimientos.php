<?php
/**
 * Vista Standalone: Reporte Movimientos de Stock
 * Accedida via: /stock/movimientos
 * Patrón: autocontenida, igual que stock/listar.php
 */
$usaDataTables = true;  // footer.php cargará jQuery, Bootstrap JS y DataTables

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../utils/session.php';
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/conexion.php';
require_once __DIR__ . '/../../../modelo/stock.php';

start_secure_session();
require_login();
require_role(['Administrador', 'Proveedor']);

$isAdmin = isSuperAdmin();

// ── Filtros ──────────────────────────────────────────────────────────────────
$grupoFiltro   = trim((string)($_GET['grupo'] ?? ''));
$hayFechaDesde = isset($_GET['fecha_desde']) && $_GET['fecha_desde'] !== '';
$hayFechaHasta = isset($_GET['fecha_hasta']) && $_GET['fecha_hasta'] !== '';
$fechaDesde    = $_GET['fecha_desde'] ?? date('Y-m-01');
$fechaHasta    = $_GET['fecha_hasta'] ?? date('Y-m-d');
$tipoFiltro    = $_GET['tipo']        ?? '';
$clienteId     = (int)($_GET['id_cliente'] ?? 0);
$export        = isset($_GET['export']) && $_GET['export'] === '1';

// ── Query ────────────────────────────────────────────────────────────────────
$db   = (new Conexion())->conectar();
$caps = StockModel::obtenerCapacidadesEsquema($db);
$colTgu     = $caps['has_transfer_group_uuid']  ? 's.transfer_group_uuid'  : 'NULL AS transfer_group_uuid';
$colRefDoc  = $caps['has_referencia_documento'] ? 's.referencia_documento' : 'NULL AS referencia_documento';
$colAlcance = $caps['has_alcance_compensacion'] ? 's.alcance_compensacion' : 'NULL AS alcance_compensacion';

$where  = [];
$params = [];

// Cuando se filtra por grupo de compensación sin fechas explícitas, mostrar siempre ambas piernas
$aplicarFechas = ($grupoFiltro === '') || $hayFechaDesde || $hayFechaHasta;
if ($aplicarFechas) {
    $where[]          = 's.created_at BETWEEN :desde AND :hasta';
    $params[':desde'] = $fechaDesde . ' 00:00:00';
    $params[':hasta'] = $fechaHasta . ' 23:59:59';
}

if ($grupoFiltro !== '') {
    if ($caps['has_transfer_group_uuid']) {
        $where[]             = '(s.transfer_group_uuid = :grupo_uuid OR s.motivo LIKE :grupo_tag)';
        $params[':grupo_uuid'] = $grupoFiltro;
        $params[':grupo_tag']  = '%[COMP-SKU:' . $grupoFiltro . ']%';
    } else {
        $where[]              = 's.motivo LIKE :grupo_tag';
        $params[':grupo_tag'] = '%[COMP-SKU:' . $grupoFiltro . ']%';
    }
}

if ($tipoFiltro !== '') {
    $where[]         = 's.tipo_movimiento = :tipo';
    $params[':tipo'] = $tipoFiltro;
}

if ($clienteId > 0) {
    $where[]              = 'p.id_cliente = :id_cliente';
    $params[':id_cliente'] = $clienteId;
}

$whereStr = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "
    SELECT
        s.id,
        s.created_at       AS fecha,
        pr.nombre          AS producto,
        pr.sku             AS producto_sku,
        s.cantidad,
        s.tipo_movimiento,
        s.referencia_tipo,
        s.referencia_id,
        {$colTgu},
        {$colRefDoc},
        {$colAlcance},
        p_ref.nombre       AS contraparte_nombre,
        p_ref.sku          AS contraparte_sku,
        s.motivo,
        s.ubicacion_origen,
        s.ubicacion_destino,
        u.nombre           AS usuario,
        p.numero_orden     AS orden_referencia,
        uc.nombre          AS cliente
    FROM stock s
    LEFT JOIN productos  pr    ON pr.id = s.id_producto
    LEFT JOIN usuarios    u    ON  u.id = s.id_usuario
    LEFT JOIN pedidos     p    ON  p.id = s.referencia_id AND s.referencia_tipo = 'pedido'
    LEFT JOIN usuarios   uc    ON uc.id = p.id_cliente
    LEFT JOIN productos  p_ref ON p_ref.id = s.referencia_id
                              AND (s.tipo_movimiento = 'compensacion_sku' OR s.referencia_tipo = 'compensacion_sku' OR s.motivo LIKE '[COMP-SKU:%')
    $whereStr
    ORDER BY s.created_at DESC, s.id DESC
    LIMIT 2000
";

$stmt = $db->prepare($sql);
foreach ($params as $k => $v) $stmt->bindValue($k, $v);
$stmt->execute();
$movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

$grupoSumaNeta = 0;
if ($grupoFiltro !== '') {
    foreach ($movimientos as $gm) {
        $grupoSumaNeta += (int)$gm['cantidad'];
    }
}

// ── Clientes para filtro (solo admin) ────────────────────────────────────────
$clientes = [];
if ($isAdmin) {
    $stmtC = $db->query("SELECT id, nombre FROM usuarios WHERE activo = 1 ORDER BY nombre ASC");
    $clientes = $stmtC->fetchAll(PDO::FETCH_ASSOC);
}

// ── Export Excel ─────────────────────────────────────────────────────────────
if ($export) {
    require_once __DIR__ . '/../../../vendor/autoload.php';

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Movimientos de Stock');

    $headers = ['ID','Fecha','Producto','Cantidad','Tipo','Ref. Tipo','Ref. ID','Grupo Comp.','Doc. Ref.','Motivo','Origen','Destino','Usuario','# Orden','Cliente'];
    foreach ($headers as $col => $h) {
        $sheet->setCellValueByColumnAndRow($col + 1, 1, $h);
    }
    foreach ($movimientos as $row => $m) {
        $grupoExp = StockModel::extraerGrupoUuid($m['transfer_group_uuid'] ?? null, $m['motivo'] ?? null);
        $data = [
            $m['id'], $m['fecha'], $m['producto'], $m['cantidad'],
            $m['tipo_movimiento'], $m['referencia_tipo'], $m['referencia_id'],
            $grupoExp, $m['referencia_documento'] ?? '',
            $m['motivo'], $m['ubicacion_origen'], $m['ubicacion_destino'],
            $m['usuario'], $m['orden_referencia'], $m['cliente'],
        ];
        foreach ($data as $col => $val) {
            $sheet->setCellValueByColumnAndRow($col + 1, $row + 2, $val);
        }
    }
    $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
    $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
    foreach (range(1, count($headers)) as $i) $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="movimientos_stock_' . date('Ymd') . '.xlsx"');
    header('Cache-Control: max-age=0');
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<div class="container-fluid py-4">

    <!-- Cabecera -->
    <div class="mov-header d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h4 class="fw-bold mb-1"><i class="bi bi-journal-arrow-down me-2"></i>Reporte Movimientos de Stock</h4>
            <small class="opacity-75">Historial de entradas, salidas y devoluciones</small>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="<?= RUTA_URL ?>stock/saldo" class="btn btn-outline-light btn-sm">
                <i class="bi bi-bar-chart-steps me-1"></i>Saldo por Producto
            </a>
            <a href="<?= RUTA_URL ?>stock/movimientos?<?= http_build_query(array_merge($_GET, ['export'=>'1'])) ?>"
               class="btn btn-success btn-sm">
                <i class="bi bi-file-earmark-excel me-1"></i>Exportar Excel
            </a>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card filter-card mb-4">
        <div class="card-body p-3">
            <form method="GET" action="<?= RUTA_URL ?>stock/movimientos" class="row g-2 align-items-end">
                <div class="col-md-2 col-6">
                    <label class="form-label small fw-semibold mb-1">Desde</label>
                    <input type="date" name="fecha_desde" class="form-control form-control-sm"
                           value="<?= htmlspecialchars($fechaDesde) ?>">
                </div>
                <div class="col-md-2 col-6">
                    <label class="form-label small fw-semibold mb-1">Hasta</label>
                    <input type="date" name="fecha_hasta" class="form-control form-control-sm"
                           value="<?= htmlspecialchars($fechaHasta) ?>">
                </div>
                <div class="col-md-2 col-6">
                    <label class="form-label small fw-semibold mb-1">Tipo</label>
                    <select name="tipo" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <?php foreach(['entrada','salida','ajuste','devolucion','transferencia','compensacion_sku'] as $t): ?>
                        <option value="<?= $t ?>" <?= $tipoFiltro === $t ? 'selected' : '' ?>>
                            <?= $t === 'compensacion_sku' ? 'Compensación SKU' : ucfirst($t) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 col-6">
                    <label class="form-label small fw-semibold mb-1">Grupo Comp.</label>
                    <input type="text" name="grupo" class="form-control form-control-sm"
                           placeholder="UUID grupo..." value="<?= htmlspecialchars($grupoFiltro) ?>">
                </div>
                <?php if ($isAdmin && !empty($clientes)): ?>
                <div class="col-md-3 col-6">
                    <label class="form-label small fw-semibold mb-1">Cliente</label>
                    <select name="id_cliente" class="form-select form-select-sm">
                        <option value="0">Todos</option>
                        <?php foreach($clientes as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $clienteId == $c['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['nombre']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-2 col-12 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm flex-fill">
                        <i class="bi bi-funnel me-1"></i>Filtrar
                    </button>
                    <a href="<?= RUTA_URL ?>stock/movimientos" class="btn btn-outline-secondary btn-sm" title="Limpiar">
                        <i class="bi bi-x-lg"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <?php if ($grupoFiltro !== ''): ?>
    <div class="alert <?= $grupoSumaNeta === 0 ? 'alert-success' : 'alert-warning' ?> d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <i class="bi bi-arrow-left-right me-2"></i>
            <strong>Grupo de Compensación:</strong> <code><?= htmlspecialchars($grupoFiltro) ?></code>
            · <strong><?= count($movimientos) ?></strong> movimiento(s)
            · <strong>Cuadre neto:</strong> <?= ($grupoSumaNeta > 0 ? '+' : '') . $grupoSumaNeta ?>
            <?php if ($grupoSumaNeta === 0 && count($movimientos) >= 2): ?>
                <span class="badge bg-success ms-1">Cuadrado</span>
            <?php endif; ?>
        </div>
        <a href="<?= RUTA_URL ?>stock/movimientos" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-x-lg me-1"></i>Quitar filtro de grupo
        </a>
    </div>
    <?php endif; ?>

    <!-- Tabla -->
    <div class="card table-card">
        <div class="card-header bg-white border-bottom d-flex justify-content-between align-items-center py-2">
            <span class="fw-semibold small">
                <?= count($movimientos) ?> movimiento<?= count($movimientos) !== 1 ? 's' : '' ?>
                <?php if ($aplicarFechas): ?>
                &mdash; <?= date('d/m/Y', strtotime($fechaDesde)) ?> al <?= date('d/m/Y', strtotime($fechaHasta)) ?>
                <?php else: ?>
                &mdash; Todas las fechas (filtro por grupo)
                <?php endif; ?>
            </span>
        </div>
        <div class="card-body p-0">
            <?php if (empty($movimientos)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-inbox fs-1 d-block mb-2 opacity-50"></i>
                No hay movimientos para los filtros seleccionados.
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table id="tablaMovimientosStock" class="table table-hover table-sm mb-0 align-middle small" style="width:100%">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Fecha</th>
                            <th>Producto</th>
                            <th class="text-center">Cantidad</th>
                            <th>Tipo</th>
                            <th>Motivo</th>
                            <th>Referencia</th>
                            <th>Cliente</th>
                            <th>Usuario</th>
                            <th>Origen → Destino</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($movimientos as $m):
                        $pos = $m['cantidad'] > 0;
                        $grupoUuidRow = StockModel::extraerGrupoUuid($m['transfer_group_uuid'] ?? null, $m['motivo'] ?? null);
                        $refDocRow    = trim((string)($m['referencia_documento'] ?? ''));
                        $esCompSku    = ($m['tipo_movimiento'] === 'compensacion_sku') || ($grupoUuidRow !== null);
                        $badgeClass = match($m['tipo_movimiento']) {
                            'entrada'          => 'success',
                            'salida'           => 'danger',
                            'devolucion'       => 'warning',
                            'ajuste'           => 'info',
                            'transferencia'    => 'primary',
                            'compensacion_sku' => 'purple',
                            default            => 'secondary',
                        };
                        $badgeStyle = ($m['tipo_movimiento'] === 'compensacion_sku' || $esCompSku)
                            ? 'background-color:#6f42c1;color:#fff;'
                            : '';
                        $badgeLabel = $m['tipo_movimiento'] === 'compensacion_sku'
                            ? 'Comp. SKU'
                            : ($esCompSku ? ucfirst($m['tipo_movimiento']) . ' · Comp.' : ucfirst($m['tipo_movimiento']));
                    ?>
                    <tr>
                        <td class="ps-3 text-nowrap"><?= date('d/m/Y H:i', strtotime($m['fecha'])) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars($m['producto'] ?? '—') ?></td>
                        <td class="text-center fw-bold <?= $pos ? 'text-success' : 'text-danger' ?>">
                            <?= $pos ? '+' : '' ?><?= $m['cantidad'] ?>
                        </td>
                        <td>
                            <span class="badge <?= $badgeStyle === '' ? 'bg-' . $badgeClass : '' ?> badge-type" <?= $badgeStyle !== '' ? 'style="' . $badgeStyle . '"' : '' ?>>
                                <?= htmlspecialchars($badgeLabel) ?>
                            </span>
                        </td>
                        <td class="text-muted"><?= htmlspecialchars($m['motivo'] ?? '—') ?></td>
                        <td class="text-nowrap">
                            <?php if ($grupoUuidRow !== null): ?>
                                <a href="<?= RUTA_URL ?>stock/movimientos?grupo=<?= urlencode($grupoUuidRow) ?>"
                                   class="badge text-white text-decoration-none d-inline-flex align-items-center gap-1"
                                   style="background-color:#6f42c1;"
                                   title="Filtrar grupo <?= htmlspecialchars($grupoUuidRow) ?>">
                                    <i class="bi bi-link-45deg"></i><?= htmlspecialchars(substr($grupoUuidRow, 0, 8)) ?>…
                                </a>
                                <?php if (!empty($m['contraparte_sku']) || !empty($m['contraparte_nombre'])): ?>
                                    <small class="d-block text-muted">vs. <?= htmlspecialchars($m['contraparte_sku'] ?: $m['contraparte_nombre']) ?></small>
                                <?php endif; ?>
                                <?php if ($refDocRow !== ''): ?>
                                    <small class="d-block text-secondary"><?= htmlspecialchars($refDocRow) ?></small>
                                <?php endif; ?>
                            <?php elseif ($m['referencia_tipo'] === 'pedido' && $m['orden_referencia']): ?>
                                <a href="<?= RUTA_URL ?>pedidos/ver/<?= $m['referencia_id'] ?>" class="text-decoration-none">
                                    #<?= $m['orden_referencia'] ?>
                                </a>
                            <?php elseif ($refDocRow !== ''): ?>
                                <span class="text-muted"><?= htmlspecialchars($refDocRow) ?></span>
                            <?php else: ?>
                                <span class="text-muted"><?= htmlspecialchars($m['referencia_tipo'] ?? '—') ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($m['cliente'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($m['usuario'] ?? '—') ?></td>
                        <td class="text-muted">
                            <?= htmlspecialchars($m['ubicacion_origen'] ?? '—') ?> → <?= htmlspecialchars($m['ubicacion_destino'] ?? '—') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>

<script>
$(document).ready(function() {
    if ($.fn.DataTable) {
        $('#tablaMovimientosStock').DataTable({
            language: { url: '<?= RUTA_URL ?>vista/js/datatables-es-ES.json' },
            order: [[0, 'desc']],
            pageLength: 25,
            responsive: true,
            dom: '<"d-flex justify-content-between align-items-center mb-2"lf>rt<"d-flex justify-content-between align-items-center mt-2"ip>',
        });
    }
});
</script>
