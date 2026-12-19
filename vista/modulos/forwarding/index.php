<?php include("vista/includes/header.php") ?>

<?php
require_once __DIR__ . '/../../../modelo/forwarding.php';
$stats = ForwardingModel::obtenerEstadisticas();
$proveedores = ForwardingModel::obtenerProveedores(true);
$reglasRecientes = ForwardingModel::obtenerTodasLasReglas();
$logsRecientes = ForwardingModel::obtenerLogs([], 5, 0);

// Webhooks y eventos sincronizados de proveedores externos (DovExpress, ShipEdge, MailAmericasSV, LogisPro, RutaEx, C807)
try {
    $dbIdx  = (new Conexion())->conectar();
    $whereWh = "(h.observaciones LIKE 'LogisPro [%]%' OR h.observaciones LIKE 'RutaEx [%]%' OR h.observaciones LIKE 'ShipEdge [%]%' OR h.observaciones LIKE 'MailAmericasSV [%]%' OR h.observaciones LIKE 'DovExpress [%]%' OR h.observaciones LIKE 'C807%')";
    $stmtWh  = $dbIdx->query("
        SELECT h.id, h.id_pedido, h.id_estado_anterior, h.id_estado_nuevo,
               h.observaciones, h.created_at,
               p.numero_orden,
               ea.nombre_estado AS estado_anterior_nombre,
               en.nombre_estado AS estado_nuevo_nombre
        FROM pedidos_historial_estados h
        LEFT JOIN pedidos p           ON p.id  = h.id_pedido
        LEFT JOIN estados_pedidos ea  ON ea.id = h.id_estado_anterior
        LEFT JOIN estados_pedidos en  ON en.id = h.id_estado_nuevo
        WHERE $whereWh
        ORDER BY h.created_at DESC
        LIMIT 6
    ");
    $webhooksRecibidos = $stmtWh->fetchAll(PDO::FETCH_ASSOC);

    $webhooksHoy = (int)$dbIdx->query("
        SELECT COUNT(*) FROM pedidos_historial_estados
        WHERE (observaciones LIKE 'LogisPro [%]%' OR observaciones LIKE 'RutaEx [%]%' OR observaciones LIKE 'ShipEdge [%]%' OR observaciones LIKE 'MailAmericasSV [%]%' OR observaciones LIKE 'DovExpress [%]%' OR observaciones LIKE 'C807%')
          AND DATE(created_at) = CURDATE()
    ")->fetchColumn();
} catch (Exception $e) {
    $webhooksRecibidos = [];
    $webhooksHoy = 0;
}
?>

<style>
.fwd-card { border: none; border-radius: 16px; box-shadow: 0 4px 24px rgba(0,0,0,0.08); overflow: hidden; }
.fwd-header { background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%); color: white; padding: 1.75rem 2rem; }
.fwd-header h3 { margin: 0; font-weight: 600; }
.kpi-card { background: #fff; border-radius: 14px; padding: 1.25rem; box-shadow: 0 2px 12px rgba(0,0,0,0.06); border: 1px solid #f0f0f5; transition: transform 0.2s, box-shadow 0.2s; }
.kpi-card:hover { transform: translateY(-3px); box-shadow: 0 6px 20px rgba(0,0,0,0.1); }
.kpi-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; }
.kpi-value { font-size: 1.75rem; font-weight: 700; line-height: 1; }
.kpi-label { font-size: 0.8rem; color: #6b7280; font-weight: 500; margin-top: 2px; }
.quick-link { display: flex; align-items: center; gap: 12px; padding: 1rem 1.25rem; border-radius: 12px; text-decoration: none; color: #061C4C; transition: all 0.2s; border: 1px solid #e5e7eb; background: #fff; }
.quick-link:hover { background: #f8f9ff; border-color: #0B4EA2; transform: translateX(4px); color: #0B4EA2; }
.quick-link i { font-size: 1.3rem; }
.log-status { font-size: 0.75rem; padding: 0.25em 0.6em; border-radius: 6px; font-weight: 600; }
.log-status.success { background: #d1fae5; color: #065f46; }
.log-status.failed { background: #fee2e2; color: #991b1b; }
.log-status.pending { background: #fef3c7; color: #92400e; }
.log-status.paused { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
.log-status.scheduled { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
.log-status.cancelled { background: #e5e7eb; color: #4b5563; }
</style>

<div class="container-fluid py-3">
    <!-- Header Card -->
    <div class="card fwd-card mb-4">
        <div class="fwd-header">
            <div class="row align-items-center">
                <div class="col-md-7 mb-3 mb-md-0">
                    <div class="d-flex align-items-center gap-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-3">
                            <i class="bi bi-arrow-left-right fs-3"></i>
                        </div>
                        <div>
                            <h3>Forwarding de Pedidos</h3>
                            <p class="mb-0 opacity-75">Gestión de reenvío de pedidos a proveedores externos</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="d-flex justify-content-md-end justify-content-center gap-2">
                        <span class="badge bg-white bg-opacity-25 p-2 px-3 fs-6">
                            <i class="bi bi-activity me-1"></i>
                            <?= defined('FORWARDING_ENABLED') && FORWARDING_ENABLED ? 'Sistema Activo' : 'Sistema Inactivo' ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- KPIs -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background: #ede9fe; color: #7c3aed;">
                        <i class="bi bi-building"></i>
                    </div>
                    <div>
                        <div class="kpi-value"><?= $stats['proveedores_activos'] ?></div>
                        <div class="kpi-label">Proveedores Activos</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background: #dbeafe; color: #2563eb;">
                        <i class="bi bi-diagram-3"></i>
                    </div>
                    <div>
                        <div class="kpi-value"><?= $stats['reglas_activas'] ?></div>
                        <div class="kpi-label">Reglas Activas</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background: #d1fae5; color: #059669;">
                        <i class="bi bi-check-circle"></i>
                    </div>
                    <div>
                        <div class="kpi-value"><?= $stats['exitos_hoy'] ?></div>
                        <div class="kpi-label">Exitosos Hoy</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background: #fee2e2; color: #dc2626;">
                        <i class="bi bi-exclamation-triangle"></i>
                    </div>
                    <div>
                        <div class="kpi-value"><?= $stats['fallos_hoy'] ?></div>
                        <div class="kpi-label">Fallos Hoy</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <a href="<?= RUTA_URL ?>forwarding/logs?status=paused" class="text-decoration-none text-dark">
                <div class="kpi-card">
                    <div class="d-flex align-items-center gap-3">
                        <div class="kpi-icon" style="background: #fef3c7; color: #b45309;">
                            <i class="bi bi-pause-circle-fill"></i>
                        </div>
                        <div>
                            <div class="kpi-value"><?= (int)($stats['en_cola'] ?? 0) ?></div>
                            <div class="kpi-label">En Pausa / Cola Manual</div>
                        </div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="<?= RUTA_URL ?>forwarding/logs?status=scheduled" class="text-decoration-none text-dark">
                <div class="kpi-card">
                    <div class="d-flex align-items-center gap-3">
                        <div class="kpi-icon" style="background: #ede9fe; color: #5b21b6;">
                            <i class="bi bi-clock-fill"></i>
                        </div>
                        <div>
                            <div class="kpi-value" style="color:#5b21b6;"><?= (int)($stats['programados'] ?? 0) ?></div>
                            <div class="kpi-label">
                                Programados (Corte)
                                <?php if ((int)($stats['programados_vencidos'] ?? 0) > 0): ?>
                                    <span class="badge bg-warning text-dark ms-1"><?= (int)$stats['programados_vencidos'] ?> venc.</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background: #fff3e0; color: #e65100;">
                        <i class="bi bi-arrow-down-circle"></i>
                    </div>
                    <div>
                        <div class="kpi-value"><?= $webhooksHoy ?></div>
                        <div class="kpi-label">Webhooks Recibidos Hoy</div>
                    </div>
                </div>
            </div>
        </div>
    </div><!-- /.row KPIs -->

    <div class="row g-4">
        <!-- Quick Links -->
        <div class="col-md-4">
            <div class="card fwd-card h-100">
                <div class="card-body p-4">
                    <h5 class="fw-bold mb-3"><i class="bi bi-lightning me-2"></i>Acceso Rápido</h5>
                    <div class="d-flex flex-column gap-2">
                        <a href="<?= RUTA_URL ?>forwarding/proveedores" class="quick-link">
                            <i class="bi bi-building text-purple"></i>
                            <div>
                                <div class="fw-semibold">Proveedores</div>
                                <small class="text-muted">Gestionar proveedores externos</small>
                            </div>
                        </a>
                        <a href="<?= RUTA_URL ?>forwarding/reglas" class="quick-link">
                            <i class="bi bi-diagram-3 text-primary"></i>
                            <div>
                                <div class="fw-semibold">Reglas de Clientes</div>
                                <small class="text-muted">Asignar clientes a proveedores</small>
                            </div>
                        </a>
                        <a href="<?= RUTA_URL ?>forwarding/logs" class="quick-link">
                            <i class="bi bi-journal-text text-success"></i>
                            <div>
                                <div class="fw-semibold">Historial de Envíos</div>
                                <small class="text-muted">Ver logs de forwarding</small>
                            </div>
                        </a>
                        <a href="<?= RUTA_URL ?>forwarding/webhooks" class="quick-link">
                            <i class="bi bi-arrow-down-circle" style="color:#e65100;"></i>
                            <div>
                                <div class="fw-semibold">Webhooks Recibidos</div>
                                <small class="text-muted">Actualizaciones de LogisPro · RutaEx</small>
                            </div>
                        </a>
                        <a href="<?= RUTA_URL ?>forwarding/mapeos" class="quick-link">
                            <i class="bi bi-diagram-3" style="color:#10b981;"></i>
                            <div>
                                <div class="fw-semibold">Mapeos de Campos</div>
                                <small class="text-muted">Configurar integraciones dinámicas</small>
                            </div>
                        </a>
                    </div><!-- /.d-flex quick links -->
                </div><!-- /.card-body -->
            </div><!-- /.card -->
        </div><!-- /.col-md-4 -->
        <!-- Recent Outbound Logs -->
        <div class="col-md-8">
            <div class="card fwd-card mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0"><i class="bi bi-clock-history me-2"></i>Últimos Envíos</h5>
                        <a href="<?= RUTA_URL ?>forwarding/logs" class="btn btn-sm btn-outline-primary">Ver todos</a>
                    </div>
                    <?php if (empty($logsRecientes)): ?>
                        <div class="text-center py-4 text-muted">
                            <i class="bi bi-inbox display-4 opacity-25 d-block mb-2"></i>
                            <p>No hay envíos registrados aún</p>
                        </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Nº Orden</th>
                                    <th>Proveedor</th>
                                    <th>Estado</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($logsRecientes as $log): ?>
                                <tr>
                                    <td><small><?= date('d/m H:i', strtotime($log['created_at'])) ?></small></td>
                                    <td><span class="badge bg-light text-dark border">#<?= htmlspecialchars($log['numero_orden'] ?? '-') ?></span></td>
                                    <td><?= htmlspecialchars($log['provider_nombre'] ?? '-') ?></td>
                                    <?php
                                    $stLblMap = [
                                        'success'   => 'Exitoso',
                                        'failed'    => 'Fallido',
                                        'pending'   => 'Pendiente',
                                        'paused'    => 'En Pausa',
                                        'scheduled' => 'Programado',
                                        'cancelled' => 'Cancelado',
                                    ];
                                    $stLbl = $stLblMap[$log['status']] ?? ucfirst($log['status']);
                                    ?>
                                    <td><span class="log-status <?= htmlspecialchars($log['status']) ?>"><?= htmlspecialchars($stLbl) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Webhooks Recibidos de LogisPro -->
            <div class="card fwd-card">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0">
                            <i class="bi bi-arrow-down-circle me-2" style="color:#e65100;"></i>Actualizaciones de Estado (Webhooks)
                        </h5>
                        <a href="<?= RUTA_URL ?>forwarding/webhooks" class="btn btn-sm btn-outline-warning">Ver todas</a>
                    </div>
                    <?php if (empty($webhooksRecibidos)): ?>
                        <div class="text-center py-3 text-muted">
                            <i class="bi bi-inbox display-4 opacity-25 d-block mb-2"></i>
                            <p class="mb-0">Sin actualizaciones recibidas aún</p>
                        </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0" style="font-size:0.88rem;">
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Nº Orden</th>
                                    <th>Estado anterior</th>
                                    <th>Estado nuevo</th>
                                    <th>Notas</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($webhooksRecibidos as $wh): ?>
                                <tr>
                                    <td><small><?= date('d/m H:i', strtotime($wh['created_at'])) ?></small></td>
                                    <td><span class="badge bg-light text-dark border">#<?= htmlspecialchars($wh['numero_orden'] ?? '-') ?></span></td>
                                    <td><small class="text-muted"><?= htmlspecialchars($wh['estado_anterior_nombre'] ?? '-') ?></small></td>
                                    <td>
                                        <span class="badge" style="background:#fff3e0;color:#e65100;font-weight:600;">
                                            <?= htmlspecialchars($wh['estado_nuevo_nombre'] ?? '-') ?>
                                        </span>
                                    </td>
                                    <td><small class="text-muted" title="<?= htmlspecialchars($wh['observaciones'] ?? '') ?>">
                                        <?= htmlspecialchars(mb_substr($wh['observaciones'] ?? '', 0, 50)) ?><?= strlen($wh['observaciones'] ?? '') > 50 ? '...' : '' ?>
                                    </small></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php") ?>
