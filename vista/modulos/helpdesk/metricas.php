<?php
include("vista/includes/header.php");

require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/helpdesk.php';

if (!canManageHelpdesk()) {
    set_flash('error', 'Solo el equipo de Soporte o Administración puede ver las métricas.');
    echo '<script>window.location.href = ' . json_encode(RUTA_URL . 'helpdesk') . ';</script>';
    include("vista/includes/footer.php");
    return;
}

$dias = isset($_GET['dias']) ? (int)$_GET['dias'] : 30;
if (!in_array($dias, [7, 30, 90, 0], true)) {
    $dias = 30;
}

$data = HelpdeskModel::obtenerMetricasPorInterfaz($dias);
$resumen = $data['resumen'];
$porInterfaz = $data['por_interfaz'];
$porTipo = $data['por_tipo'];
$porRol = $data['por_rol'];
$porAgente = $data['por_agente'];
$tendencia = $data['tendencia_diaria'];
$tiposCfg = HelpdeskModel::getTiposProblemaConfig();

$maxIntTotal = 1;
foreach ($porInterfaz as $row) {
    if ((int)$row['total'] > $maxIntTotal) $maxIntTotal = (int)$row['total'];
}
$maxTend = 1;
foreach ($tendencia as $row) {
    if ((int)$row['creados'] > $maxTend) $maxTend = (int)$row['creados'];
}
?>

<style>
.hm-hero {
    background: linear-gradient(135deg, #061C4C 0%, #0B4EA2 100%);
    border-radius: 16px;
    color: #fff;
    padding: 1.4rem 1.65rem;
}
.hm-kpi {
    background: #fff;
    border-radius: 14px;
    padding: 1rem 1.2rem;
    border: 1px solid #e2e8f0;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    height: 100%;
}
.hm-kpi-val { font-size: 1.65rem; font-weight: 800; color: #061C4C; line-height: 1.1; }
.hm-kpi-lbl { font-size: .78rem; color: #64748b; font-weight: 600; margin-top: 3px; }
.hm-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    box-shadow: 0 3px 14px rgba(15, 23, 42, 0.05);
    overflow: hidden;
}
.hm-bar-bg { height: 8px; border-radius: 999px; background: #e2e8f0; overflow: hidden; }
.hm-bar-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #0B4EA2, #FF8A00); }
.hm-trend {
    display: flex;
    align-items: flex-end;
    gap: 6px;
    height: 120px;
    padding: 8px 4px 0;
    overflow-x: auto;
}
.hm-trend-col {
    flex: 1;
    min-width: 18px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    height: 100%;
}
.hm-trend-bar {
    width: 100%;
    max-width: 24px;
    background: linear-gradient(180deg, #0B4EA2, #061C4C);
    border-radius: 4px 4px 0 0;
    min-height: 3px;
}
.hm-trend-lbl { font-size: .62rem; color: #64748b; margin-top: 4px; white-space: nowrap; }
</style>

<div class="container-fluid py-3">
    <div class="hm-hero mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h3 class="fw-bold mb-1"><i class="bi bi-bug-fill text-warning me-2"></i>Errores por Interfaz y Métricas</h3>
                <p class="mb-0 small opacity-75">Identifica qué pantallas de RutaEx-Latam generan más incidentes y prioriza correcciones.</p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <div class="btn-group btn-group-sm" role="group">
                    <?php foreach ([7 => '7 días', 30 => '30 días', 90 => '90 días', 0 => 'Todo'] as $d => $lbl): ?>
                    <a href="<?= RUTA_URL ?>helpdesk/metricas?dias=<?= $d ?>"
                       class="btn <?= $dias === $d ? 'btn-warning fw-bold' : 'btn-outline-light' ?>">
                        <?= $lbl ?>
                    </a>
                    <?php endforeach; ?>
                </div>
                <a href="<?= RUTA_URL ?>helpdesk" class="btn btn-light btn-sm fw-semibold">
                    &larr; Mesa de Ayuda
                </a>
            </div>
        </div>
    </div>

    <!-- KPIs Gerenciales -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-4 col-xl">
            <div class="hm-kpi">
                <div class="hm-kpi-val"><?= $resumen['total'] ?></div>
                <div class="hm-kpi-lbl">Total tickets (<?= $resumen['abiertos'] ?> abiertos)</div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="hm-kpi">
                <div class="hm-kpi-val text-success"><?= $resumen['tasa_resolucion'] ?>%</div>
                <div class="hm-kpi-lbl">Tasa de resolución (<?= $resumen['resueltos'] ?>)</div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="hm-kpi">
                <div class="hm-kpi-val" style="color:#0B4EA2;">
                    <?= $resumen['avg_min_respuesta'] !== null ? ($resumen['avg_min_respuesta'] . ' min') : '—' ?>
                </div>
                <div class="hm-kpi-lbl">1ª respuesta promedio</div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="hm-kpi">
                <div class="hm-kpi-val" style="color:#FF8A00;">
                    <?= $resumen['sla_cumplido_pct'] !== null ? ($resumen['sla_cumplido_pct'] . '%') : '—' ?>
                </div>
                <div class="hm-kpi-lbl">Cumplimiento SLA</div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="hm-kpi">
                <div class="hm-kpi-val text-warning">
                    <?= $resumen['csat_promedio'] !== null ? ($resumen['csat_promedio'] . ' ★') : '—' ?>
                </div>
                <div class="hm-kpi-lbl">Satisfacción (<?= $resumen['csat_total'] ?> votos)</div>
            </div>
        </div>
    </div>

    <!-- Ranking principal de errores por interfaz -->
    <div class="hm-card mb-3">
        <div class="px-3 py-2 border-bottom bg-light d-flex justify-content-between align-items-center">
            <span class="fw-bold small" style="color:#061C4C;"><i class="bi bi-window-stack me-1 text-primary"></i> Ranking de Interfaces con más Reportes</span>
            <span class="small text-muted">Haz clic en "Ver tickets" para investigar cada pantalla</span>
        </div>
        <?php if (empty($porInterfaz)): ?>
        <div class="p-4 text-center text-muted small">Aún no hay tickets en este período para mostrar ranking.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr class="small text-uppercase text-muted">
                        <th class="ps-3">Interfaz / Pantalla</th>
                        <th style="min-width:160px;">Volumen</th>
                        <th class="text-center">Total</th>
                        <th class="text-center">Bugs / API</th>
                        <th class="text-center">Abiertos</th>
                        <th class="text-center">Res. prom.</th>
                        <th class="text-end pe-3">Acción</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($porInterfaz as $row):
                        $pct = round(((int)$row['total'] / $maxIntTotal) * 100);
                        $link = RUTA_URL . 'helpdesk?interfaz=' . urlencode($row['interfaz']);
                    ?>
                    <tr>
                        <td class="ps-3">
                            <div class="fw-bold" style="color:#061C4C;"><?= htmlspecialchars($row['interfaz_nombre']) ?></div>
                            <code class="small text-muted"><?= htmlspecialchars($row['interfaz']) ?></code>
                        </td>
                        <td>
                            <div class="hm-bar-bg"><div class="hm-bar-fill" style="width:<?= $pct ?>%;"></div></div>
                        </td>
                        <td class="text-center fw-bold"><?= (int)$row['total'] ?></td>
                        <td class="text-center">
                            <span class="badge <?= (int)$row['bugs'] > 0 ? 'bg-danger' : 'bg-light text-muted border' ?>"><?= (int)$row['bugs'] ?></span>
                        </td>
                        <td class="text-center">
                            <span class="badge <?= (int)$row['abiertos'] > 0 ? 'bg-warning text-dark' : 'bg-success-subtle text-success' ?>"><?= (int)$row['abiertos'] ?></span>
                        </td>
                        <td class="text-center small text-muted">
                            <?= $row['avg_horas_resolucion'] !== null ? round((float)$row['avg_horas_resolucion'], 1) . ' h' : '—' ?>
                        </td>
                        <td class="text-end pe-3">
                            <a href="<?= $link ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Ver tickets</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- Tendencia + Distribuciones -->
    <div class="row g-3 mb-3">
        <div class="col-12 col-lg-7">
            <div class="hm-card h-100">
                <div class="px-3 py-2 border-bottom bg-light fw-bold small" style="color:#061C4C;">
                    <i class="bi bi-bar-chart-line me-1 text-primary"></i> Tendencia diaria de reportes
                </div>
                <div class="p-3">
                    <?php if (empty($tendencia)): ?>
                    <div class="text-muted small text-center py-4">Sin datos diarios en este rango.</div>
                    <?php else: ?>
                    <div class="hm-trend">
                        <?php foreach ($tendencia as $t):
                            $h = max(4, (int)round(((int)$t['creados'] / $maxTend) * 92));
                        ?>
                        <div class="hm-trend-col" title="<?= htmlspecialchars($t['fecha']) ?>: <?= (int)$t['creados'] ?> creados, <?= (int)$t['resueltos'] ?> resueltos">
                            <div class="small fw-bold" style="font-size:.65rem;color:#061C4C"><?= (int)$t['creados'] ?></div>
                            <div class="hm-trend-bar" style="height:<?= $h ?>px;"></div>
                            <div class="hm-trend-lbl"><?= date('d/m', strtotime($t['fecha'])) ?></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-5">
            <div class="hm-card h-100">
                <div class="px-3 py-2 border-bottom bg-light fw-bold small" style="color:#061C4C;">
                    <i class="bi bi-pie-chart me-1 text-warning"></i> Por tipo de problema
                </div>
                <div class="p-3">
                    <?php if (empty($porTipo)): ?>
                    <div class="text-muted small text-center py-4">Sin datos.</div>
                    <?php else:
                        $totTipo = max(1, array_sum(array_column($porTipo, 'total')));
                        foreach ($porTipo as $tp):
                            $info = $tiposCfg[$tp['tipo_problema']] ?? ['label' => $tp['tipo_problema'], 'icon' => 'bi-circle', 'color' => '#64748b'];
                            $pct = round(((int)$tp['total'] / $totTipo) * 100);
                    ?>
                    <div class="mb-2">
                        <div class="d-flex justify-content-between small mb-1">
                            <span><i class="bi <?= $info['icon'] ?> me-1" style="color:<?= $info['color'] ?>"></i><?= htmlspecialchars($info['label']) ?></span>
                            <strong><?= (int)$tp['total'] ?> (<?= $pct ?>%)</strong>
                        </div>
                        <div class="hm-bar-bg"><div style="height:100%;width:<?= $pct ?>%;background:<?= $info['color'] ?>;"></div></div>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="hm-card">
                <div class="px-3 py-2 border-bottom bg-light fw-bold small" style="color:#061C4C;">
                    <i class="bi bi-people me-1 text-primary"></i> Quién reporta más (por rol)
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr class="small text-muted"><th class="ps-3">Rol</th><th class="text-end pe-3">Tickets</th></tr></thead>
                        <tbody>
                            <?php if (empty($porRol)): ?>
                            <tr><td colspan="2" class="text-center text-muted small py-3">Sin datos.</td></tr>
                            <?php else: foreach ($porRol as $rr): ?>
                            <tr><td class="ps-3"><?= htmlspecialchars($rr['rol']) ?></td><td class="text-end pe-3 fw-bold"><?= (int)$rr['total'] ?></td></tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="hm-card">
                <div class="px-3 py-2 border-bottom bg-light fw-bold small" style="color:#061C4C;">
                    <i class="bi bi-headset me-1 text-success"></i> Carga y desempeño por agente
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr class="small text-muted"><th class="ps-3">Agente</th><th class="text-center">Activos</th><th class="text-center">Resueltos</th><th class="text-end pe-3">CSAT</th></tr></thead>
                        <tbody>
                            <?php if (empty($porAgente)): ?>
                            <tr><td colspan="4" class="text-center text-muted small py-3">Sin datos.</td></tr>
                            <?php else: foreach ($porAgente as $ag): ?>
                            <tr>
                                <td class="ps-3 fw-semibold"><?= htmlspecialchars($ag['agente']) ?></td>
                                <td class="text-center"><?= (int)$ag['activos'] ?></td>
                                <td class="text-center text-success fw-bold"><?= (int)$ag['resueltos'] ?></td>
                                <td class="text-end pe-3"><?= $ag['csat'] !== null ? round((float)$ag['csat'], 2) . ' ★' : '—' ?></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php"); ?>
