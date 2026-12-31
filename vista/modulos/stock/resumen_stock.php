<?php
/**
 * Vista Standalone: Resumen de Stock
 * Accedida via: /stock/resumen_stock
 *
 * Lógica:
 *   Stock Inicial  = Entradas hasta fecha_hasta + Comp./Ajustes previos a fecha_desde − Entregas previas a fecha_desde
 *   Comp./Ajustes  = Movimientos compensacion_sku y ajuste (no-pedido) en el período
 *   Salidas        = Unidades en pedidos entregados (estado 3 o 14) en el período
 *   En Proceso     = Unidades en pedidos con otros estados activos en el período
 *   Stock Final    = Stock Inicial + Comp./Ajustes − Salidas − En Proceso
 */
$usaDataTables = false;

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../utils/session.php';
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/conexion.php';
require_once __DIR__ . '/../../../modelo/stock.php';

start_secure_session();
require_login();
require_role(['Administrador', 'Proveedor', 'Cliente']);

$isAdmin = isSuperAdmin() || in_array('Administrador', $_SESSION['roles_nombres'] ?? [], true);

// ── Filtros ──────────────────────────────────────────────────────────────────
$fechaDesde = $_GET['fecha_desde'] ?? date('Y-m-01');
$fechaHasta = $_GET['fecha_hasta'] ?? date('Y-m-d');
$clienteId  = (int)($_GET['id_cliente'] ?? 0);
$export     = isset($_GET['export']) && $_GET['export'] === '1';

// ── Condición de fecha ────────────────────────────────────────────────────────
$db = (new Conexion())->conectar();

// Seguridad: Si no es admin, forzar SIEMPRE su propio id_cliente de sesión
if (!$isAdmin) {
    $clienteId = (int)($_SESSION['user_id'] ?? 0);
    $idClienteParam = $clienteId;
} else {
    $idClienteParam = $clienteId;
}

// ── Query principal (delegada a StockModel) ──────────────────────────────────
$resumenData = StockModel::obtenerResumenStockPeriodo($fechaDesde, $fechaHasta, $idClienteParam, $db);
$filas       = $resumenData['filas'];
$totales     = $resumenData['totales'];

$totalStockInicial = (int)($totales['stock_inicial'] ?? 0);
$totalAjustes      = (int)($totales['ajustes_compensaciones'] ?? 0);
$totalSalidas      = (int)($totales['salidas'] ?? 0);
$totalEnProceso    = (int)($totales['en_proceso'] ?? 0);
$totalStockFinal   = (int)($totales['stock_final'] ?? 0);

$fmtSigno = static function (int $v): string {
    if ($v > 0) {
        return '+' . number_format($v);
    }
    if ($v < 0) {
        return '−' . number_format(abs($v));
    }
    return '0';
};


// ── Lista de clientes (solo admin) ───────────────────────────────────────────
$clientes = [];
if ($isAdmin) {
    $stmtC = $db->query("
        SELECT DISTINCT u.id, u.nombre
        FROM usuarios u
        INNER JOIN pedidos p ON p.id_cliente = u.id
        WHERE u.activo = 1
        ORDER BY u.nombre ASC
    ");
    $clientes = $stmtC->fetchAll(PDO::FETCH_ASSOC);
}

// ── Export Excel ─────────────────────────────────────────────────────────────
if ($export) {
    require_once __DIR__ . '/../../../vendor/autoload.php';

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Resumen Stock');

    // Estilos de cabecera
    $headers = ['Producto', 'SKU', 'Stock Inicial (En bodega)', 'Comp. / Ajustes', 'Salidas (Entregado)', 'En Proceso (Demás estados)', 'Stock Final'];
    foreach ($headers as $col => $h) {
        $sheet->setCellValueByColumnAndRow($col + 1, 1, $h);
    }
    $headerStyle = [
        'font' => ['bold' => true, 'color' => ['argb' => 'FF000000']],
        'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF8BBD9']],
    ];
    $sheet->getStyle('A1:G1')->applyFromArray($headerStyle);

    foreach ($filas as $row => $f) {
        $data = [
            $f['producto'],
            $f['sku'] ?? '-',
            (int)$f['stock_inicial'],
            (int)$f['ajustes_compensaciones'],
            (int)$f['salidas'],
            (int)$f['en_proceso'],
            (int)$f['stock_final'],
        ];
        foreach ($data as $col => $val) {
            $sheet->setCellValueByColumnAndRow($col + 1, $row + 2, $val);
        }
    }

    // Fila de totales
    $lastRow = count($filas) + 2;
    $sheet->setCellValueByColumnAndRow(1, $lastRow, 'TOTAL');
    $sheet->setCellValueByColumnAndRow(3, $lastRow, $totalStockInicial);
    $sheet->setCellValueByColumnAndRow(4, $lastRow, $totalAjustes);
    $sheet->setCellValueByColumnAndRow(5, $lastRow, $totalSalidas);
    $sheet->setCellValueByColumnAndRow(6, $lastRow, $totalEnProceso);
    $sheet->setCellValueByColumnAndRow(7, $lastRow, $totalStockFinal);
    $totalStyle = ['font' => ['bold' => true]];
    $sheet->getStyle("A{$lastRow}:G{$lastRow}")->applyFromArray($totalStyle);

    foreach (range(1, count($headers)) as $i) $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="resumen_stock_' . date('Ymd') . '.xlsx"');
    header('Cache-Control: max-age=0');
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}
?>
<?php include __DIR__ . '/../../includes/header.php'; ?>

<style>
/* ══ Resumen Stock ══════════════════════════════════════════════════════════ */
.rs-page { background: #f5f6fa; min-height: 100vh; padding: 1.5rem; }

.rs-header-card {
    background: linear-gradient(135deg, #1a3a6b 0%, #0b2340 100%);
    border-radius: 16px;
    padding: 1.5rem 2rem;
    color: #fff;
    margin-bottom: 1.5rem;
    box-shadow: 0 4px 20px rgba(0,0,0,0.15);
}
.rs-header-card h4 { font-weight: 700; margin: 0; }
.rs-header-card small { opacity: .75; }

.rs-filter-card {
    background: #fff;
    border-radius: 12px;
    padding: 1rem 1.25rem;
    margin-bottom: 1.25rem;
    box-shadow: 0 2px 10px rgba(0,0,0,0.06);
    border: 1px solid #e8ecf1;
}

/* Tabla */
.rs-table-wrap {
    background: #fff;
    border-radius: 14px;
    box-shadow: 0 2px 16px rgba(0,0,0,0.07);
    overflow: hidden;
}

.rs-table { width: 100%; border-collapse: collapse; }

/* Cabeceras */
.rs-table thead tr th {
    padding: .75rem 1rem;
    font-size: .78rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    border-bottom: 2px solid rgba(0,0,0,0.06);
}
.th-product  { background: #f8d7e8; color: #6b1e44; text-align: left; }
.th-inicial  { background: #c8e6c9; color: #1b5e20; text-align: right; }
.th-ajustes  { background: #ede7f6; color: #4a148c; text-align: right; }
.th-salidas  { background: #ffccbc; color: #8b2500; text-align: right; }
.th-procesar { background: #fff9c4; color: #6d5500; text-align: right; }
.th-final    { background: #b2ebf2; color: #00606d; text-align: right; }

/* Filas */
.rs-table tbody tr {
    border-bottom: 1px solid #f0f2f5;
    transition: background .15s;
}
.rs-table tbody tr:hover { background: #f8f9fc; }
.rs-table tbody td { padding: .65rem 1rem; font-size: .88rem; }
.td-product { font-weight: 500; color: #222; }

/* Celdas de valor con color de fondo suave */
.td-inicial  { background: rgba(200,230,201,.28); color: #2e7d32; font-weight: 600; text-align: right; }
.td-ajustes  { background: rgba(237,231,246,.38); color: #4a148c; font-weight: 600; text-align: right; }
.td-salidas  { background: rgba(255,204,188,.28); color: #bf360c; font-weight: 600; text-align: right; }
.td-procesar { background: rgba(255,249,196,.28); color: #f57f17; font-weight: 600; text-align: right; }
.td-final    { background: rgba(178,235,242,.28); color: #00838f; font-weight: 700; text-align: right; }
.link-ajuste-pos { color: #2e7d32; text-decoration: none; font-weight: 700; }
.link-ajuste-neg { color: #c62828; text-decoration: none; font-weight: 700; }
.link-ajuste-pos:hover, .link-ajuste-neg:hover { text-decoration: underline; }

/* Fila de totales */
.rs-table tfoot tr td {
    padding: .75rem 1rem;
    font-size: .85rem;
    font-weight: 700;
    border-top: 2px solid #dee2e6;
    background: #f8f9fc;
    text-align: right;
}
.tfoot-label { text-align: left !important; color: #555; }

/* Badges de totales en el header */
.stat-badge {
    display: inline-flex; flex-direction: column; align-items: center;
    background: rgba(255,255,255,0.12); border-radius: 10px; padding: .5rem .9rem;
    min-width: 90px;
}
.stat-badge .stat-val  { font-size: 1.4rem; font-weight: 700; line-height: 1; }
.stat-badge .stat-lbl  { font-size: .65rem; opacity: .8; margin-top: 2px; text-transform: uppercase; letter-spacing: .04em; }
.stat-inicial  { border: 1px solid rgba(200,230,201,.5); }
.stat-ajustes  { border: 1px solid rgba(209,196,233,.7); background: rgba(111,66,193,.2); }
.stat-salidas  { border: 1px solid rgba(255,204,188,.5); }
.stat-procesar { border: 1px solid rgba(255,249,196,.5); }
.stat-final    { border: 1px solid rgba(178,235,242,.6); background: rgba(178,235,242,.15); }

/* Botón Excel */
.btn-excel {
    background: #1d6f42; color: #fff; border: none;
    border-radius: 8px; padding: .4rem .9rem; font-size: .82rem; font-weight: 600;
    display: inline-flex; align-items: center; gap: 5px; text-decoration: none;
    transition: background .2s;
}
.btn-excel:hover { background: #155234; color: #fff; }

/* Empty state */
.rs-empty { text-align: center; padding: 3rem 1rem; color: #aaa; }
.rs-empty i { font-size: 3rem; display: block; margin-bottom: .5rem; opacity: .4; }
</style>

<div class="rs-page">

    <!-- ── Header card ─────────────────────────────────────────────────── -->
    <div class="rs-header-card">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div>
                <h4>
                    <i class="bi bi-bar-chart-line-fill me-2"></i>Resumen de Stock
                    <?php if (!$isAdmin): ?>
                        <span class="badge bg-white text-primary ms-2 fs-6 fw-semibold">
                            <i class="bi bi-person-fill me-1"></i><?= htmlspecialchars($_SESSION['nombre'] ?? 'Mi Cuenta') ?>
                        </span>
                    <?php endif; ?>
                </h4>
                <small>Fórmula: Stock Final = Stock Inicial (en bodega) + Comp./Ajustes − Salidas (entregado) − En Proceso</small>
            </div>
            <!-- Stats rápidos -->
            <div class="d-flex gap-2 flex-wrap">
                <div class="stat-badge stat-inicial">
                    <span class="stat-val"><?= number_format($totalStockInicial) ?></span>
                    <span class="stat-lbl">Stock Inicial</span>
                </div>
                <div class="stat-badge stat-ajustes">
                    <span class="stat-val"><?= $fmtSigno($totalAjustes) ?></span>
                    <span class="stat-lbl">Comp. / Ajustes</span>
                </div>
                <div class="stat-badge stat-salidas">
                    <span class="stat-val"><?= number_format($totalSalidas) ?></span>
                    <span class="stat-lbl">Salidas</span>
                </div>
                <div class="stat-badge stat-procesar">
                    <span class="stat-val"><?= number_format($totalEnProceso) ?></span>
                    <span class="stat-lbl">En Proceso</span>
                </div>
                <div class="stat-badge stat-final">
                    <span class="stat-val"><?= number_format($totalStockFinal) ?></span>
                    <span class="stat-lbl">Stock Final</span>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Filtros ─────────────────────────────────────────────────────── -->
    <div class="rs-filter-card">
        <form method="GET" action="<?= RUTA_URL ?>stock/resumen_stock" class="row g-2 align-items-end">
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
            <?php if ($isAdmin): ?>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1">Cliente</label>
                <select name="id_cliente" class="form-select form-select-sm">
                    <option value="">Todos los clientes</option>
                    <?php foreach ($clientes as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $clienteId == $c['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['nombre']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-primary px-3">
                    <i class="bi bi-funnel me-1"></i>Filtrar
                </button>
                <a href="<?= RUTA_URL ?>stock/resumen_stock" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-x-lg me-1"></i>Limpiar
                </a>
                <a href="<?= RUTA_URL ?>stock/resumen_stock?<?= http_build_query(array_merge($_GET, ['export' => '1'])) ?>"
                   class="btn-excel">
                    <i class="bi bi-file-earmark-excel"></i>Excel
                </a>
            </div>
        </form>
    </div>

    <!-- ── Tabla ───────────────────────────────────────────────────────── -->
    <div class="rs-table-wrap">
        <?php if (empty($filas)): ?>
        <div class="rs-empty">
            <i class="bi bi-inbox"></i>
            No hay datos de stock para el período seleccionado.
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="rs-table">
                <thead>
                    <tr>
                        <th class="th-product">Producto</th>
                        <th class="th-inicial">Stock Inicial <small class="fw-normal opacity-75">(En bodega)</small></th>
                        <th class="th-ajustes">Comp. / Ajustes <small class="fw-normal opacity-75">(Período)</small></th>
                        <th class="th-salidas">Salidas <small class="fw-normal opacity-75">(Entregado)</small></th>
                        <th class="th-procesar">En Proceso <small class="fw-normal opacity-75">(Demás estados)</small></th>
                        <th class="th-final">Stock Final</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($filas as $f):
                        $aj = (int)$f['ajustes_compensaciones'];
                        $kardexUrl = RUTA_URL . 'stock/kardex?' . http_build_query([
                            'producto'     => (int)$f['id_producto'],
                            'fecha_inicio' => $fechaDesde,
                            'fecha_fin'    => $fechaHasta,
                        ]);
                    ?>
                    <tr>
                        <td class="td-product">
                            <?= htmlspecialchars($f['producto']) ?>
                            <?php if (!empty($f['sku'])): ?>
                            <small class="text-muted ms-1">(<?= htmlspecialchars($f['sku']) ?>)</small>
                            <?php endif; ?>
                        </td>
                        <td class="td-inicial"><?= number_format((int)$f['stock_inicial']) ?></td>
                        <td class="td-ajustes">
                            <?php if ($aj !== 0): ?>
                            <a href="<?= htmlspecialchars($kardexUrl) ?>"
                               class="<?= $aj > 0 ? 'link-ajuste-pos' : 'link-ajuste-neg' ?>"
                               title="Ver detalle de compensaciones y ajustes en Kardex">
                                <?= $fmtSigno($aj) ?>
                            </a>
                            <?php else: ?>
                            <span class="text-muted fw-normal">0</span>
                            <?php endif; ?>
                        </td>
                        <td class="td-salidas"><?= number_format((int)$f['salidas']) ?></td>
                        <td class="td-procesar"><?= number_format((int)$f['en_proceso']) ?></td>
                        <td class="td-final"><?= number_format((int)$f['stock_final']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="tfoot-label">Total: <?= count($filas) ?> productos</td>
                        <td>Total: <?= number_format($totalStockInicial) ?></td>
                        <td>Total: <?= $fmtSigno($totalAjustes) ?></td>
                        <td>Total: <?= number_format($totalSalidas) ?></td>
                        <td>Total: <?= number_format($totalEnProceso) ?></td>
                        <td>Total: <?= number_format($totalStockFinal) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endif; ?>
    </div>

</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
