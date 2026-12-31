<?php
include("vista/includes/header.php");

require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../utils/csrf.php';
require_once __DIR__ . '/../../../modelo/helpdesk.php';

$hdUserId   = (int)(getCurrentUserId() ?? 0);
$esSoporte  = canManageHelpdesk();
$instalado  = HelpdeskModel::isInstalled();
$csrfToken  = csrf_token();

$estadosCfg = HelpdeskModel::getEstadosConfig();
$priorCfg   = HelpdeskModel::getPrioridadesConfig();
$tiposCfg   = HelpdeskModel::getTiposProblemaConfig();

// Filtros desde query string
$filtros = [
    'buscar'             => trim((string)($_GET['buscar'] ?? '')),
    'estado'             => trim((string)($_GET['estado'] ?? '')),
    'prioridad'          => trim((string)($_GET['prioridad'] ?? '')),
    'modulo'             => trim((string)($_GET['modulo'] ?? '')),
    'interfaz'           => trim((string)($_GET['interfaz'] ?? '')),
    'tipo_problema'      => trim((string)($_GET['tipo_problema'] ?? '')),
    'id_agente_asignado' => trim((string)($_GET['agente'] ?? '')),
    'sin_asignar'        => !empty($_GET['sin_asignar']) ? 1 : 0,
    'rol_filtro'         => trim((string)($_GET['rol_filtro'] ?? '')),
];
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 25;
$offset = ($page - 1) * $limit;

$kpis = $instalado ? HelpdeskModel::obtenerResumenKpis($esSoporte, $hdUserId) : [];
$listado = $instalado ? HelpdeskModel::listarTickets($filtros, $esSoporte, $hdUserId, $limit, $offset) : ['items' => [], 'total' => 0];
$tickets = $listado['items'];
$totalTickets = $listado['total'];
$totalPages = max(1, (int)ceil($totalTickets / $limit));

$modulosDisp = $instalado ? HelpdeskModel::obtenerModulosConTickets($esSoporte, $hdUserId) : [];
$agentesDisp = ($instalado && $esSoporte) ? HelpdeskModel::obtenerAgentesSoporte() : [];

function hdBuildFilterUrl(array $overrides = []): string {
    $q = $_GET;
    unset($q['enlace'], $q['page']);
    foreach ($overrides as $k => $v) {
        if ($v === '' || $v === null || $v === 0) {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    $qs = http_build_query($q);
    return RUTA_URL . 'helpdesk' . ($qs !== '' ? '?' . $qs : '');
}
?>

<style>
.hd-hero {
    background: linear-gradient(135deg, #061C4C 0%, #0B4EA2 100%);
    border-radius: 16px;
    color: #fff;
    padding: 1.4rem 1.65rem;
    box-shadow: 0 6px 24px rgba(6, 28, 76, 0.16);
}
.hd-kpi {
    background: #fff;
    border-radius: 13px;
    padding: .95rem 1.1rem;
    border: 1.5px solid #e2e8f0;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    text-decoration: none;
    color: #0f172a;
    display: flex;
    align-items: center;
    gap: .8rem;
    transition: all .18s ease;
    height: 100%;
}
.hd-kpi:hover {
    transform: translateY(-2px);
    border-color: #0B4EA2;
    box-shadow: 0 8px 18px rgba(11, 78, 162, 0.12);
    color: #0f172a;
}
.hd-kpi.active {
    border-color: #FF8A00;
    box-shadow: 0 0 0 3px rgba(255, 138, 0, 0.18);
}
.hd-kpi-icon {
    width: 42px;
    height: 42px;
    border-radius: 11px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.2rem;
    flex-shrink: 0;
}
.hd-kpi-val { font-size: 1.45rem; font-weight: 800; line-height: 1.05; }
.hd-kpi-lbl { font-size: .74rem; font-weight: 600; color: #64748b; margin-top: 2px; }
.hd-card {
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    box-shadow: 0 3px 16px rgba(15, 23, 42, 0.05);
    overflow: hidden;
    background: #fff;
}
.hd-interfaz-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: #eef2ff;
    color: #1e40af;
    border: 1px solid #c7d2fe;
    border-radius: 7px;
    padding: 2px 8px;
    font-size: .73rem;
    font-weight: 600;
    max-width: 240px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.hd-unread-dot {
    display: inline-block;
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: #FF8A00;
    box-shadow: 0 0 0 3px rgba(255, 138, 0, 0.22);
    margin-right: 6px;
}
.hd-row-link { color: #061C4C; text-decoration: none; font-weight: 600; }
.hd-row-link:hover { color: #0B4EA2; text-decoration: underline; }
.hd-table th {
    font-size: .72rem;
    text-transform: uppercase;
    letter-spacing: .45px;
    color: #475569;
    background: #f8fafc;
    border-bottom: 1.5px solid #e2e8f0;
    white-space: nowrap;
}
.hd-table td { vertical-align: middle; font-size: .86rem; }
</style>

<div class="container-fluid py-3">
    <!-- Hero -->
    <div class="hd-hero mb-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-3 d-flex align-items-center justify-content-center" style="width:50px;height:50px;background:rgba(255,255,255,0.16);">
                    <i class="bi bi-headset fs-3"></i>
                </div>
                <div>
                    <h3 class="mb-0 fw-bold"><?= $esSoporte ? 'Mesa de Ayuda (Helpdesk)' : 'Soporte y Mis Tickets' ?></h3>
                    <p class="mb-0 opacity-75 small">
                        <?= $esSoporte
                            ? 'Gestiona reportes de clientes, proveedores y equipo interno organizados por interfaz.'
                            : 'Da seguimiento a tus reportes y recibe soluciones del equipo de soporte de RutaEx-Latam.' ?>
                    </p>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($esSoporte): ?>
                <a href="<?= RUTA_URL ?>helpdesk/metricas" class="btn btn-light btn-sm fw-semibold px-3 py-2">
                    <i class="bi bi-bug-fill text-danger me-1"></i> Errores por Interfaz
                </a>
                <?php endif; ?>
                <button type="button" class="btn btn-sm fw-bold px-3 py-2 text-white"
                        style="background:linear-gradient(135deg,#FF8A00,#E07900);border:none;"
                        onclick="if(window.rxHelpdeskOpen){ window.rxHelpdeskOpen(); }">
                    <i class="bi bi-plus-circle-fill me-1"></i> Reportar problema
                </button>
            </div>
        </div>
    </div>

    <?php if (!$instalado): ?>
    <div class="alert alert-warning border-0 shadow-sm">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        Las tablas del Helpdesk aún no han sido migradas en esta base de datos. Ejecuta <code>migrations/2026_12_30_create_helpdesk.sql</code>.
    </div>
    <?php else: ?>

    <!-- KPIs clicables -->
    <?php if ($esSoporte): ?>
    <div class="row g-2 g-md-3 mb-3">
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= hdBuildFilterUrl(['estado' => 'abierto', 'sin_asignar' => 0, 'prioridad' => '']) ?>"
               class="hd-kpi <?= $filtros['estado'] === 'abierto' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#e0edff;color:#0B4EA2"><i class="bi bi-envelope-open"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['abiertos'] ?></div><div class="hd-kpi-lbl">Abiertos</div></div>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= hdBuildFilterUrl(['sin_asignar' => 1, 'estado' => '', 'prioridad' => '']) ?>"
               class="hd-kpi <?= !empty($filtros['sin_asignar']) ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#fff3e0;color:#FF8A00"><i class="bi bi-person-plus"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['sin_asignar'] ?></div><div class="hd-kpi-lbl">Sin asignar</div></div>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= hdBuildFilterUrl(['estado' => 'en_progreso', 'sin_asignar' => 0, 'prioridad' => '']) ?>"
               class="hd-kpi <?= $filtros['estado'] === 'en_progreso' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#e0f2fe;color:#0284c7"><i class="bi bi-gear-wide-connected"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['en_progreso'] ?></div><div class="hd-kpi-lbl">En progreso</div></div>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= hdBuildFilterUrl(['estado' => 'escalado', 'sin_asignar' => 0, 'prioridad' => '']) ?>"
               class="hd-kpi <?= $filtros['estado'] === 'escalado' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#fee2e2;color:#dc2626"><i class="bi bi-arrow-up-right-circle"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['escalados'] ?></div><div class="hd-kpi-lbl">Escalados TI</div></div>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= hdBuildFilterUrl(['prioridad' => 'critica', 'estado' => 'activos', 'sin_asignar' => 0]) ?>"
               class="hd-kpi <?= $filtros['prioridad'] === 'critica' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#fce7f3;color:#be123c"><i class="bi bi-fire"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['criticos'] ?></div><div class="hd-kpi-lbl">Críticos activos</div></div>
            </a>
        </div>
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= hdBuildFilterUrl(['estado' => 'resuelto', 'sin_asignar' => 0, 'prioridad' => '']) ?>"
               class="hd-kpi <?= $filtros['estado'] === 'resuelto' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#dcfce7;color:#16a34a"><i class="bi bi-check-circle"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['resueltos_hoy'] ?></div><div class="hd-kpi-lbl">Resueltos hoy</div></div>
            </a>
        </div>
    </div>
    <?php else: ?>
    <div class="row g-2 g-md-3 mb-3">
        <div class="col-6 col-md-3">
            <a href="<?= hdBuildFilterUrl(['estado' => 'abierto']) ?>" class="hd-kpi <?= $filtros['estado'] === 'abierto' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#e0edff;color:#0B4EA2"><i class="bi bi-envelope-open"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['abiertos'] ?></div><div class="hd-kpi-lbl">Abiertos</div></div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="<?= hdBuildFilterUrl(['estado' => 'en_progreso']) ?>" class="hd-kpi <?= $filtros['estado'] === 'en_progreso' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#e0f2fe;color:#0284c7"><i class="bi bi-gear-wide-connected"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['en_progreso'] + $kpis['escalados'] ?></div><div class="hd-kpi-lbl">En revisión</div></div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="<?= hdBuildFilterUrl(['estado' => 'esperando_usuario']) ?>" class="hd-kpi <?= $filtros['estado'] === 'esperando_usuario' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#fef3c7;color:#d97706"><i class="bi bi-hourglass-split"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['esperando_usuario'] ?></div><div class="hd-kpi-lbl">Esperando mi respuesta</div></div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="<?= hdBuildFilterUrl(['estado' => 'resuelto']) ?>" class="hd-kpi <?= $filtros['estado'] === 'resuelto' ? 'active' : '' ?>">
                <div class="hd-kpi-icon" style="background:#dcfce7;color:#16a34a"><i class="bi bi-check-circle"></i></div>
                <div><div class="hd-kpi-val"><?= $kpis['resueltos'] ?></div><div class="hd-kpi-lbl">Por confirmar</div></div>
            </a>
        </div>
    </div>
    <?php endif; ?>

    <!-- Barra de filtros -->
    <div class="hd-card mb-3">
        <div class="p-3">
            <form method="GET" action="<?= RUTA_URL ?>helpdesk" class="row g-2 align-items-end">
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-semibold text-muted mb-1">Buscar</label>
                    <input type="text" name="buscar" class="form-control form-control-sm"
                           value="<?= htmlspecialchars($filtros['buscar'], ENT_QUOTES, 'UTF-8') ?>"
                           placeholder="Código, asunto, #orden, interfaz...">
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold text-muted mb-1">Estado</label>
                    <select name="estado" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option value="activos" <?= $filtros['estado'] === 'activos' ? 'selected' : '' ?>>Solo activos</option>
                        <?php foreach ($estadosCfg as $k => $st): ?>
                        <option value="<?= $k ?>" <?= $filtros['estado'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($st['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold text-muted mb-1">Prioridad</label>
                    <select name="prioridad" class="form-select form-select-sm">
                        <option value="">Todas</option>
                        <?php foreach ($priorCfg as $k => $pr): ?>
                        <option value="<?= $k ?>" <?= $filtros['prioridad'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($pr['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold text-muted mb-1">Módulo / Interfaz</label>
                    <select name="modulo" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <?php foreach ($modulosDisp as $mod): ?>
                        <option value="<?= htmlspecialchars($mod) ?>" <?= $filtros['modulo'] === $mod ? 'selected' : '' ?>>
                            <?= htmlspecialchars(HelpdeskModel::resolverNombreModulo($mod)) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($esSoporte): ?>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold text-muted mb-1">Origen usuario</label>
                    <select name="rol_filtro" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option value="cliente" <?= $filtros['rol_filtro'] === 'cliente' ? 'selected' : '' ?>>Clientes</option>
                        <option value="proveedor" <?= $filtros['rol_filtro'] === 'proveedor' ? 'selected' : '' ?>>Proveedores</option>
                        <option value="crm" <?= $filtros['rol_filtro'] === 'crm' ? 'selected' : '' ?>>CRM</option>
                        <option value="interno" <?= $filtros['rol_filtro'] === 'interno' ? 'selected' : '' ?>>Internos</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <label class="form-label small fw-semibold text-muted mb-1">Agente</label>
                    <select name="agente" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option value="mio" <?= $filtros['id_agente_asignado'] === 'mio' ? 'selected' : '' ?>>Asignados a mí</option>
                        <?php foreach ($agentesDisp as $ag): ?>
                        <option value="<?= (int)$ag['id'] ?>" <?= $filtros['id_agente_asignado'] == $ag['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ag['nombre']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <?php if ($filtros['interfaz'] !== ''): ?>
                <input type="hidden" name="interfaz" value="<?= htmlspecialchars($filtros['interfaz'], ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>
                <div class="col-auto d-flex gap-1">
                    <button type="submit" class="btn btn-primary btn-sm px-3" style="background:#0B4EA2;border-color:#0B4EA2">
                        <i class="bi bi-funnel-fill me-1"></i> Filtrar
                    </button>
                    <a href="<?= RUTA_URL ?>helpdesk" class="btn btn-outline-secondary btn-sm" title="Limpiar filtros">
                        <i class="bi bi-x-lg"></i>
                    </a>
                </div>
            </form>

            <?php if ($filtros['interfaz'] !== ''): ?>
            <div class="mt-2 small">
                Filtrando por interfaz:
                <span class="hd-interfaz-chip"><i class="bi bi-window"></i> <?= htmlspecialchars(HelpdeskModel::resolverNombreInterfaz($filtros['interfaz'])) ?> (<?= htmlspecialchars($filtros['interfaz']) ?>)</span>
                <a href="<?= hdBuildFilterUrl(['interfaz' => '']) ?>" class="ms-1 text-danger text-decoration-none">Quitar</a>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Listado de Tickets -->
    <div class="hd-card">
        <div class="px-3 py-2 border-bottom d-flex justify-content-between align-items-center bg-light">
            <span class="small fw-semibold text-muted">
                <?= $totalTickets ?> <?= $totalTickets === 1 ? 'ticket encontrado' : 'tickets encontrados' ?>
            </span>
            <span class="small text-muted">Ordenado por prioridad y actualización reciente</span>
        </div>

        <?php if (empty($tickets)): ?>
        <div class="text-center py-5 px-3">
            <i class="bi bi-inbox display-4 text-muted opacity-25 d-block mb-2"></i>
            <h5 class="fw-bold text-secondary mb-1">No hay tickets para mostrar</h5>
            <p class="text-muted small mb-3">
                <?= array_filter($filtros) ? 'Prueba limpiando los filtros para ver otros reportes.' : 'Cuando encuentres un error en cualquier pantalla, pulsa el botón "¿Error o ayuda?" o crea un ticket aquí.' ?>
            </p>
            <button type="button" class="btn btn-sm fw-bold text-white px-4 py-2"
                    style="background:#FF8A00;border:none;"
                    onclick="if(window.rxHelpdeskOpen){ window.rxHelpdeskOpen(); }">
                <i class="bi bi-plus-circle me-1"></i> Reportar mi primer problema
            </button>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0 hd-table">
                <thead>
                    <tr>
                        <th class="ps-3">Ticket</th>
                        <th>Dónde ocurrió</th>
                        <?php if ($esSoporte): ?>
                        <th>Reportado por</th>
                        <?php endif; ?>
                        <th>Estado</th>
                        <th>Prioridad</th>
                        <?php if ($esSoporte): ?>
                        <th>Agente</th>
                        <?php endif; ?>
                        <th class="text-end pe-3">Actualizado</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tickets as $t):
                        $stCfg = $estadosCfg[$t['estado']] ?? ['label' => $t['estado'], 'badge' => 'bg-secondary', 'icon' => 'bi-circle'];
                        $prCfg = $priorCfg[$t['prioridad']] ?? ['label' => $t['prioridad'], 'badge' => 'bg-light text-dark'];
                        $noLeido = $esSoporte
                            ? (!(bool)$t['leido_por_soporte'] && !in_array($t['estado'], ['resuelto', 'cerrado'], true))
                            : !(bool)$t['leido_por_usuario'];
                        $linkVer = RUTA_URL . 'helpdesk/ver/' . (int)$t['id'];
                    ?>
                    <tr class="<?= $noLeido ? 'table-warning bg-opacity-25' : '' ?>">
                        <td class="ps-3" style="min-width:250px;">
                            <div class="d-flex align-items-center mb-1">
                                <?php if ($noLeido): ?>
                                <span class="hd-unread-dot" title="Actualización sin leer"></span>
                                <?php endif; ?>
                                <a href="<?= $linkVer ?>" class="fw-bold text-primary text-decoration-none small me-2">
                                    <?= htmlspecialchars($t['codigo']) ?>
                                </a>
                                <?php if (!empty($t['numero_orden_ref'])): ?>
                                <span class="badge bg-light text-dark border" style="font-size:.68rem">
                                    #<?= htmlspecialchars(ltrim($t['numero_orden_ref'], '#')) ?>
                                </span>
                                <?php endif; ?>
                                <?php if ((int)$t['total_adjuntos'] > 0): ?>
                                <span class="text-muted ms-1 small" title="<?= (int)$t['total_adjuntos'] ?> adjunto(s)">
                                    <i class="bi bi-paperclip"></i>
                                </span>
                                <?php endif; ?>
                            </div>
                            <a href="<?= $linkVer ?>" class="hd-row-link d-block text-truncate" style="max-width:340px;">
                                <?= htmlspecialchars($t['asunto']) ?>
                            </a>
                            <div class="small text-muted">
                                <?= htmlspecialchars($t['categoria_nombre'] ?? ($tiposCfg[$t['tipo_problema']]['label'] ?? '')) ?>
                                <?php if ((int)$t['total_mensajes'] > 0): ?>
                                · <i class="bi bi-chat-dots"></i> <?= (int)$t['total_mensajes'] ?>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <span class="hd-interfaz-chip" title="<?= htmlspecialchars($t['interfaz']) ?>">
                                <i class="bi bi-window"></i>
                                <?= htmlspecialchars($t['interfaz_nombre'] ?: $t['interfaz']) ?>
                            </span>
                        </td>
                        <?php if ($esSoporte): ?>
                        <td>
                            <div class="fw-semibold text-dark small"><?= htmlspecialchars($t['creador_nombre'] ?? ('Usuario #' . $t['id_usuario_creador'])) ?></div>
                            <div class="text-muted" style="font-size:.72rem"><?= htmlspecialchars($t['rol_creador'] ?? '—') ?></div>
                        </td>
                        <?php endif; ?>
                        <td>
                            <span class="badge <?= $stCfg['badge'] ?>">
                                <i class="bi <?= $stCfg['icon'] ?> me-1"></i><?= htmlspecialchars($stCfg['label']) ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge <?= $prCfg['badge'] ?>"><?= htmlspecialchars($prCfg['label']) ?></span>
                        </td>
                        <?php if ($esSoporte): ?>
                        <td>
                            <?php if (!empty($t['agente_nombre'])): ?>
                            <span class="small fw-medium"><?= htmlspecialchars($t['agente_nombre']) ?></span>
                            <?php else: ?>
                            <button type="button"
                                    class="btn btn-outline-primary btn-sm py-0 px-2 btn-hd-tomar"
                                    data-id="<?= (int)$t['id'] ?>"
                                    style="font-size:.74rem">
                                <i class="bi bi-hand-index-thumb me-1"></i>Tomar
                            </button>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <td class="text-end pe-3 text-muted small" style="white-space:nowrap;">
                            <?= function_exists('humanizeDate') ? htmlspecialchars(humanizeDate($t['updated_at'])) : htmlspecialchars($t['updated_at']) ?>
                            <div class="mt-1">
                                <a href="<?= $linkVer ?>" class="btn btn-sm btn-light border py-0 px-2" style="font-size:.73rem">Abrir &rarr;</a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="p-3 border-top d-flex justify-content-between align-items-center flex-wrap gap-2">
            <small class="text-muted">Página <?= $page ?> de <?= $totalPages ?></small>
            <nav>
                <ul class="pagination pagination-sm mb-0">
                    <?php
                    $baseParams = $_GET;
                    unset($baseParams['enlace']);
                    for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++):
                        $baseParams['page'] = $p;
                        $pUrl = RUTA_URL . 'helpdesk?' . http_build_query($baseParams);
                    ?>
                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                        <a class="page-link" href="<?= $pUrl ?>"><?= $p ?></a>
                    </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($esSoporte): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const csrf = <?= json_encode($csrfToken) ?>;
    document.querySelectorAll('.btn-hd-tomar').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const id = this.dataset.id;
            this.disabled = true;
            this.textContent = '...';
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id_ticket', id);
            fetch(RUTA_URL + 'helpdesk/tomar', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf },
                body: fd
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    if (window.Swal) {
                        Swal.fire({
                            icon: 'success',
                            title: '¡Ticket asignado!',
                            text: 'El ticket fue asignado a tu nombre.',
                            confirmButtonText: 'Aceptar',
                            confirmButtonColor: '#0B4EA2',
                            timer: 2200,
                            timerProgressBar: true
                        }).then(() => window.location.reload());
                    } else {
                        window.location.reload();
                    }
                } else {
                    if (window.Swal) {
                        Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo asignar el ticket.', confirmButtonColor: '#0B4EA2' });
                    } else {
                        alert(data.message || 'No se pudo asignar el ticket.');
                    }
                    this.disabled = false;
                    this.textContent = 'Tomar';
                }
            })
            .catch(() => {
                if (window.Swal) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión al asignar el ticket.', confirmButtonColor: '#0B4EA2' });
                }
                this.disabled = false;
                this.textContent = 'Tomar';
            });
        });
    });
});
</script>
<?php endif; ?>

<?php include("vista/includes/footer.php"); ?>
