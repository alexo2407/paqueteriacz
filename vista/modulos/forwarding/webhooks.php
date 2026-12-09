<?php include("vista/includes/header.php") ?>

<?php
$usaDataTables = true;
require_once __DIR__ . '/../../../modelo/conexion.php';
require_once __DIR__ . '/../../../modelo/forwarding.php';

// Filtros
$filtroOrden  = trim($_GET['orden']  ?? '');
$filtroEstado = (int)($_GET['estado'] ?? 0);
$filtroDesde  = trim($_GET['desde']  ?? '');
$filtroHasta  = trim($_GET['hasta']  ?? '');

// Construir WHERE
// Capturar webhooks y sincronizaciones de cualquier proveedor externo (DovExpress, LogisPro, RutaEx, ShipEdge, MailAmericasSV, C807, etc.)
$where  = ["(h.observaciones LIKE 'LogisPro [%]%' OR h.observaciones LIKE 'RutaEx [%]%' OR h.observaciones LIKE 'ShipEdge [%]%' OR h.observaciones LIKE 'MailAmericasSV [%]%' OR h.observaciones LIKE 'DovExpress [%]%' OR h.observaciones LIKE 'C807%')"];
$params = [];

if ($filtroOrden) {
    $where[]            = "p.numero_orden LIKE :orden";
    $params[':orden']   = "%$filtroOrden%";
}
if ($filtroEstado) {
    $where[]             = "h.id_estado_nuevo = :estado";
    $params[':estado']   = $filtroEstado;
}
if ($filtroDesde) {
    $where[]             = "DATE(h.created_at) >= :desde";
    $params[':desde']    = $filtroDesde;
}
if ($filtroHasta) {
    $where[]             = "DATE(h.created_at) <= :hasta";
    $params[':hasta']    = $filtroHasta;
}

$whereSQL = implode(' AND ', $where);

try {
    $db   = (new Conexion())->conectar();
    $sql  = "
        SELECT h.id, h.id_pedido, h.id_estado_anterior, h.id_estado_nuevo,
               h.observaciones, h.created_at,
               p.numero_orden,
               ea.nombre_estado AS estado_anterior_nombre,
               en.nombre_estado AS estado_nuevo_nombre
        FROM pedidos_historial_estados h
        LEFT JOIN pedidos p           ON p.id  = h.id_pedido
        LEFT JOIN estados_pedidos ea  ON ea.id = h.id_estado_anterior
        LEFT JOIN estados_pedidos en  ON en.id = h.id_estado_nuevo
        WHERE $whereSQL
        ORDER BY h.created_at DESC
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $registros = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Para el filtro de estado
    $estados = $db->query("SELECT id, nombre_estado AS nombre FROM estados_pedidos ORDER BY nombre_estado")->fetchAll(PDO::FETCH_ASSOC);

    // KPIs rápidos
    $whereKpi  = "(observaciones LIKE 'LogisPro [%]%' OR observaciones LIKE 'RutaEx [%]%' OR observaciones LIKE 'ShipEdge [%]%' OR observaciones LIKE 'MailAmericasSV [%]%' OR observaciones LIKE 'DovExpress [%]%' OR observaciones LIKE 'C807%')";
    $totalHoy  = $db->query("SELECT COUNT(*) FROM pedidos_historial_estados WHERE $whereKpi AND DATE(created_at) = CURDATE()")->fetchColumn();
    $totalSem  = $db->query("SELECT COUNT(*) FROM pedidos_historial_estados WHERE $whereKpi AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
    $totalAll  = $db->query("SELECT COUNT(*) FROM pedidos_historial_estados WHERE $whereKpi")->fetchColumn();

    // Eventos crudos recibidos en forwarding_webhook_events (DovExpress, MailAmericas SV, ShipEdge, C807, etc.)
    $eventosCrudos = [];
    $podsPorPedido = [];
    try {
        $eventosCrudos = $db->query("
            SELECT fwe.id, fwe.id_provider, fwe.id_pedido, fwe.numero_guia,
                   fwe.codigo_evento, fwe.nombre_estatus, fwe.fecha_evento,
                   fwe.observaciones, fwe.tiene_pod, fwe.pod_info, fwe.payload_raw,
                   fwe.procesado, fwe.id_estado_interno, fwe.created_at,
                   fp.nombre AS provider_nombre, fp.slug AS provider_slug,
                   p.numero_orden,
                   ep.nombre_estado AS estado_interno_nombre
            FROM forwarding_webhook_events fwe
            LEFT JOIN forwarding_providers fp ON fp.id = fwe.id_provider
            LEFT JOIN pedidos p ON p.id = fwe.id_pedido
            LEFT JOIN estados_pedidos ep ON ep.id = fwe.id_estado_interno
            ORDER BY fwe.created_at DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($eventosCrudos as &$evItem) {
            $podItems = ForwardingModel::normalizarEntradasPod($evItem['pod_info'] ?? null, $evItem['payload_raw'] ?? null);
            $evItem['pod_items'] = $podItems;
            unset($evItem['payload_raw']);

            $pidEv = (int)($evItem['id_pedido'] ?? 0);
            if ($pidEv > 0 && !empty($podItems)) {
                if (!isset($podsPorPedido[$pidEv])) {
                    $podsPorPedido[$pidEv] = [];
                }
                foreach ($podItems as $pi) {
                    $k = ($pi['url'] ?? '') !== '' ? $pi['url'] : (string)($pi['local_path'] ?? '');
                    if ($k !== '' && !isset($podsPorPedido[$pidEv][$k])) {
                        $podsPorPedido[$pidEv][$k] = array_merge($pi, [
                            'numero_guia'    => $evItem['numero_guia'] ?? '',
                            'nombre_estatus' => $evItem['nombre_estatus'] ?? '',
                            'fecha_evento'   => $evItem['fecha_evento'] ?? null,
                            'provider_name'  => $evItem['provider_nombre'] ?? '',
                        ]);
                    }
                }
            }
        }
        unset($evItem);

        // Completar PODs para pedidos visibles en la tabla principal que no estuvieran en los últimos 100 eventos
        $idsFaltantes = [];
        foreach ($registros as $reg) {
            $pidReg = (int)($reg['id_pedido'] ?? 0);
            if ($pidReg > 0 && !isset($podsPorPedido[$pidReg])) {
                $idsFaltantes[$pidReg] = $pidReg;
            }
        }
        if (!empty($idsFaltantes)) {
            $phIds = implode(',', array_fill(0, count($idsFaltantes), '?'));
            $stExtraPod = $db->prepare("
                SELECT fwe.id_pedido, fwe.numero_guia, fwe.nombre_estatus, fwe.fecha_evento,
                       fwe.pod_info, fwe.payload_raw, fp.nombre AS provider_nombre
                FROM forwarding_webhook_events fwe
                LEFT JOIN forwarding_providers fp ON fp.id = fwe.id_provider
                WHERE fwe.id_pedido IN ({$phIds})
                  AND (fwe.tiene_pod = 1 OR fwe.pod_info IS NOT NULL OR fwe.payload_raw LIKE '%\"pod\"%')
                ORDER BY fwe.fecha_evento DESC, fwe.id DESC
            ");
            $stExtraPod->execute(array_values($idsFaltantes));
            foreach ($stExtraPod->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rowExtra) {
                $pidEx = (int)($rowExtra['id_pedido'] ?? 0);
                if ($pidEx <= 0) continue;
                $normEx = ForwardingModel::normalizarEntradasPod($rowExtra['pod_info'] ?? null, $rowExtra['payload_raw'] ?? null);
                foreach ($normEx as $pi) {
                    $k = ($pi['url'] ?? '') !== '' ? $pi['url'] : (string)($pi['local_path'] ?? '');
                    if ($k !== '' && !isset($podsPorPedido[$pidEx][$k])) {
                        $podsPorPedido[$pidEx][$k] = array_merge($pi, [
                            'numero_guia'    => $rowExtra['numero_guia'] ?? '',
                            'nombre_estatus' => $rowExtra['nombre_estatus'] ?? '',
                            'fecha_evento'   => $rowExtra['fecha_evento'] ?? null,
                            'provider_name'  => $rowExtra['provider_nombre'] ?? '',
                        ]);
                    }
                }
            }
        }

        foreach ($podsPorPedido as $pidKey => $mapItems) {
            $podsPorPedido[$pidKey] = array_values($mapItems);
        }
    } catch (Exception $eEv) {
        $eventosCrudos = [];
        $podsPorPedido = [];
    }
} catch (Exception $e) {
    $registros = [];
    $eventosCrudos = [];
    $podsPorPedido = [];
    $estados   = [];
    $totalHoy = $totalSem = $totalAll = 0;
}
?>

<style>
.fwd-card   { border:none; border-radius:16px; box-shadow:0 4px 24px rgba(0,0,0,0.08); overflow:hidden; }
.fwd-header { background:linear-gradient(135deg,#f97316 0%,#ea580c 100%); color:white; padding:1.75rem 2rem; }
.fwd-header h3 { margin:0; font-weight:600; }
.kpi-card   { background:#fff; border-radius:14px; padding:1.25rem; box-shadow:0 2px 12px rgba(0,0,0,0.06); border:1px solid #f0f0f5; }
.kpi-icon   { width:48px; height:48px; border-radius:12px; display:flex; align-items:center; justify-content:center; font-size:1.4rem; }
.kpi-value  { font-size:1.75rem; font-weight:700; line-height:1; }
.kpi-label  { font-size:0.8rem; color:#6b7280; font-weight:500; margin-top:2px; }
.badge-estado { background:#fff3e0; color:#e65100; font-weight:600; padding:.35em .7em; border-radius:8px; font-size:0.78rem; }
</style>

<div class="container-fluid py-3">
    <!-- Header -->
    <div class="card fwd-card mb-4">
        <div class="fwd-header">
            <div class="row align-items-center">
                <div class="col-md-7 mb-3 mb-md-0">
                    <div class="d-flex align-items-center gap-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-3">
                            <i class="bi bi-arrow-down-circle fs-3"></i>
                        </div>
                        <div>
                            <h3>Webhooks Recibidos</h3>
                            <p class="mb-0 opacity-75">Actualizaciones de estado recibidas vía webhook o sincronización (DovExpress · MailAmericas SV · ShipEdge · C807 · LogisPro · RutaEx)</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="d-flex justify-content-md-end gap-2">
                        <a href="<?= RUTA_URL ?>forwarding" class="btn" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.4);border-radius:10px;">
                            <i class="bi bi-arrow-left me-1"></i> Dashboard
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <div>
                <strong><i class="bi bi-broadcast me-1 text-primary"></i>Endpoint Webhook ShipEdge:</strong>
                <code><?= RUTA_URL ?>api/forwarding/webhook_shipedge.php</code>
                <small class="text-muted ms-2">(Autenticación por encabezado <code>X-ShipEdge-Secret</code> o <code>X-Webhook-Secret</code>)</small>
            </div>
            <div class="mt-1">
                <strong><i class="bi bi-broadcast me-1 text-success"></i>Endpoint Webhook DovExpress:</strong>
                <code><?= RUTA_URL ?>api/forwarding/webhook_dovexpress.php</code>
                <small class="text-muted ms-2">(Autenticación por encabezado <code>api-key</code>)</small>
            </div>
        </div>
        <a href="<?= RUTA_URL ?>forwarding/mapeos" class="btn btn-sm btn-outline-primary">
            <i class="bi bi-diagram-3 me-1"></i>Configurar Homologación de Estados
        </a>
    </div>

    <!-- KPIs -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background:#fff3e0;color:#e65100;"><i class="bi bi-calendar-day"></i></div>
                    <div>
                        <div class="kpi-value"><?= $totalHoy ?></div>
                        <div class="kpi-label">Hoy</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background:#ede9fe;color:#7c3aed;"><i class="bi bi-calendar-week"></i></div>
                    <div>
                        <div class="kpi-value"><?= $totalSem ?></div>
                        <div class="kpi-label">Últimos 7 días</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="kpi-card">
                <div class="d-flex align-items-center gap-3">
                    <div class="kpi-icon" style="background:#d1fae5;color:#059669;"><i class="bi bi-collection"></i></div>
                    <div>
                        <div class="kpi-value"><?= $totalAll ?></div>
                        <div class="kpi-label">Total histórico</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtros -->
    <div class="card fwd-card mb-4">
        <div class="card-body p-4">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Nº Orden</label>
                    <input type="text" name="orden" class="form-control" value="<?= htmlspecialchars($filtroOrden) ?>" placeholder="Buscar orden...">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Estado nuevo</label>
                    <select name="estado" class="form-select">
                        <option value="">— Todos —</option>
                        <?php foreach ($estados as $e): ?>
                        <option value="<?= $e['id'] ?>" <?= $filtroEstado == $e['id'] ? 'selected' : '' ?>><?= htmlspecialchars($e['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Desde</label>
                    <input type="date" name="desde" class="form-control" value="<?= htmlspecialchars($filtroDesde) ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold">Hasta</label>
                    <input type="date" name="hasta" class="form-control" value="<?= htmlspecialchars($filtroHasta) ?>">
                </div>
                <div class="col-md-2 d-flex gap-2">
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search me-1"></i>Filtrar</button>
                    <a href="<?= RUTA_URL ?>forwarding/webhooks" class="btn btn-outline-secondary"><i class="bi bi-x"></i></a>
                </div>
            </form>
        </div>
    </div>

    <!-- Tabla -->
    <div class="card fwd-card">
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-list-ul me-2"></i><?= count($registros) ?> registro(s) encontrado(s)
                </h5>
            </div>

            <?php if (empty($registros)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="bi bi-inbox display-3 opacity-25 d-block mb-3"></i>
                    <h5>Sin webhooks recibidos</h5>
                    <p>Cuando LogisPro o RutaEx envíen actualizaciones de estado vía webhook, aparecerán aquí.</p>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table id="tblWebhooks" class="table table-hover" style="width:100%">
                    <thead>
                        <tr>
                            <th>Fecha / Hora</th>
                            <th>Nº Orden</th>
                            <th>Estado anterior</th>
                            <th>Estado nuevo</th>
                            <th>Proveedor / Usuario</th>
                            <th>Observaciones</th>
                            <th>POD</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($registros as $r):
                        // Extraer proveedor y auditUser de la observación
                        // Soporta: "DovExpress [webhook] → ...", "MailAmericasSV [sync] → ...", "ShipEdge [webhook] → ...", "LogisPro [user] → ...", "RutaEx [user] → ...", "C807 ..."
                        preg_match('/^(DovExpress|MailAmericasSV|ShipEdge|LogisPro|RutaEx|C807)\s*(?:\[([^\]]+)\])?/', $r['observaciones'] ?? '', $mAudit);
                        $proveedor = $mAudit[1] ?? 'Desconocido';
                        $auditUser = $mAudit[2] ?? '-';
                        $badgeColor = ($proveedor === 'RutaEx') ? '#0ea5e9' : (($proveedor === 'ShipEdge') ? '#2563eb' : (($proveedor === 'MailAmericasSV') ? '#7c3aed' : (($proveedor === 'DovExpress') ? '#059669' : '#e65100')));
                        $pidRow = (int)($r['id_pedido'] ?? 0);
                        $rowPods = $pidRow > 0 ? ($podsPorPedido[$pidRow] ?? []) : [];
                    ?>
                        <tr>
                            <td>
                                <small class="text-muted"><?= date('d/m/Y', strtotime($r['created_at'])) ?></small><br>
                                <strong><?= date('H:i:s', strtotime($r['created_at'])) ?></strong>
                            </td>
                            <td>
                                <?php if ($pidRow > 0): ?>
                                    <a href="<?= RUTA_URL ?>pedidos/ver/<?= $pidRow ?>" class="badge bg-light text-dark border fw-semibold text-decoration-none" title="Ver detalle del pedido">#<?= htmlspecialchars($r['numero_orden'] ?? $pidRow) ?></a>
                                <?php else: ?>
                                    <span class="badge bg-light text-dark border fw-semibold">#<?= htmlspecialchars($r['numero_orden'] ?? '-') ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <small class="text-muted"><?= htmlspecialchars($r['estado_anterior_nombre'] ?? '-') ?></small>
                            </td>
                            <td>
                                <span class="badge-estado"><?= htmlspecialchars($r['estado_nuevo_nombre'] ?? '-') ?></span>
                            </td>
                            <td>
                                <span class="badge rounded-pill fw-semibold" style="background:<?= $badgeColor ?>;color:#fff;font-size:0.75rem;"><?= htmlspecialchars($proveedor) ?></span><br>
                                <code class="text-muted" style="font-size:0.78rem;"><?= htmlspecialchars($auditUser) ?></code>
                            </td>
                            <td>
                                <small class="text-muted"><?= htmlspecialchars($r['observaciones'] ?? '') ?></small>
                            </td>
                            <td>
                                <?php if (!empty($rowPods)): ?>
                                <button type="button"
                                        class="btn btn-sm btn-outline-success py-0 px-2 btn-ver-pod-modal text-nowrap"
                                        data-pod-json="<?= htmlspecialchars(json_encode($rowPods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') ?>"
                                        data-pod-titulo="Pedido #<?= htmlspecialchars((string)($r['numero_orden'] ?? $pidRow), ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi bi-camera-fill me-1"></i>Ver POD (<?= count($rowPods) ?>)
                                </button>
                                <?php else: ?>
                                    <span class="text-muted small">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Eventos Webhook Crudos / PODs (forwarding_webhook_events) -->
    <div class="card fwd-card mt-4">
        <div class="card-body p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <h5 class="fw-bold mb-0">
                    <i class="bi bi-camera-fill text-success me-2"></i>Eventos Webhook y Evidencias POD (<code>forwarding_webhook_events</code>)
                </h5>
                <span class="badge bg-light text-dark border"><?= count($eventosCrudos) ?> evento(s) reciente(s)</span>
            </div>

            <?php if (empty($eventosCrudos)): ?>
                <div class="text-center py-4 text-muted">
                    <i class="bi bi-camera display-5 opacity-25 d-block mb-2"></i>
                    <p class="mb-0">No hay eventos registrados aún en <code>forwarding_webhook_events</code>.</p>
                </div>
            <?php else: ?>
            <div class="table-responsive">
                <table id="tblEventosPod" class="table table-hover align-middle" style="width:100%">
                    <thead>
                        <tr>
                            <th>Fecha Evento</th>
                            <th>Proveedor</th>
                            <th>Guía / Orden</th>
                            <th>Código / Estatus</th>
                            <th>Estado Interno</th>
                            <th>Evidencia POD</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($eventosCrudos as $ev):
                        $evPods    = $ev['pod_items'] ?? [];
                        $evPid     = (int)($ev['id_pedido'] ?? 0);
                        $evSlug    = strtolower((string)($ev['provider_slug'] ?? ''));
                        $evBgColor = (strpos($evSlug, 'dovexpress') !== false) ? '#059669'
                            : ((strpos($evSlug, 'mailamericas') !== false) ? '#7c3aed'
                            : ((strpos($evSlug, 'shipedge') !== false) ? '#2563eb' : '#e65100'));
                    ?>
                        <tr>
                            <td>
                                <small class="text-muted"><?= !empty($ev['fecha_evento']) ? date('d/m/Y', strtotime($ev['fecha_evento'])) : '-' ?></small><br>
                                <strong><?= !empty($ev['fecha_evento']) ? date('H:i:s', strtotime($ev['fecha_evento'])) : '-' ?></strong>
                            </td>
                            <td>
                                <span class="badge rounded-pill fw-semibold" style="background:<?= $evBgColor ?>;color:#fff;font-size:0.75rem;">
                                    <?= htmlspecialchars($ev['provider_nombre'] ?? ($ev['provider_slug'] ?: 'Externo')) ?>
                                </span>
                            </td>
                            <td>
                                <div class="font-monospace fw-semibold small"><?= htmlspecialchars($ev['numero_guia'] ?? '-') ?></div>
                                <?php if ($evPid > 0): ?>
                                    <a href="<?= RUTA_URL ?>pedidos/ver/<?= $evPid ?>" class="badge bg-light text-primary border text-decoration-none mt-1">
                                        Pedido #<?= htmlspecialchars($ev['numero_orden'] ?? $evPid) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted small">Sin pedido vinculado</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-secondary font-monospace"><?= htmlspecialchars($ev['codigo_evento'] ?? '') ?></span>
                                <span class="small ms-1"><?= htmlspecialchars($ev['nombre_estatus'] ?? '') ?></span>
                            </td>
                            <td>
                                <?php if (!empty($ev['estado_interno_nombre'])): ?>
                                    <span class="badge-estado"><?= htmlspecialchars($ev['estado_interno_nombre']) ?></span>
                                <?php else: ?>
                                    <span class="text-muted small">Sin homologar</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($evPods)): ?>
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <?php foreach (array_slice($evPods, 0, 2) as $thumb):
                                            if (!empty($thumb['is_image'])): ?>
                                            <img src="<?= htmlspecialchars($thumb['src'], ENT_QUOTES, 'UTF-8') ?>"
                                                 data-fallback="<?= htmlspecialchars($thumb['fallback_url'] ?? $thumb['url'], ENT_QUOTES, 'UTF-8') ?>"
                                                 alt="<?= htmlspecialchars($thumb['label'], ENT_QUOTES, 'UTF-8') ?>"
                                                 loading="lazy"
                                                 class="rounded border wh-pod-thumb"
                                                 style="width:40px;height:40px;object-fit:<?= $thumb['type'] === 'signature' ? 'contain' : 'cover' ?>;background:#fff;cursor:pointer;"
                                                 title="<?= htmlspecialchars($thumb['label'], ENT_QUOTES, 'UTF-8') ?>"
                                                 onclick="this.closest('td').querySelector('.btn-ver-pod-modal').click()">
                                        <?php endif; endforeach; ?>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-success py-0 px-2 btn-ver-pod-modal text-nowrap"
                                                data-pod-json="<?= htmlspecialchars(json_encode($evPods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') ?>"
                                                data-pod-titulo="Guía <?= htmlspecialchars((string)($ev['numero_guia'] ?? ''), ENT_QUOTES, 'UTF-8') ?><?= !empty($ev['numero_orden']) ? (' · Pedido #' . htmlspecialchars((string)$ev['numero_orden'], ENT_QUOTES, 'UTF-8')) : '' ?>">
                                            <i class="bi bi-images me-1"></i>Ver POD (<?= count($evPods) ?>)
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted small">—</span>
                                <?php endif; ?>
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

<!-- Modal Visor POD en Webhooks -->
<div class="modal fade" id="webhookPodModal" tabindex="-1" aria-labelledby="webhookPodModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
                <h5 class="modal-title" id="webhookPodModalTitle">
                    <i class="bi bi-camera-fill me-2"></i><span>Evidencia POD</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body" id="webhookPodModalBody" style="background:#f8fafc;"></div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php") ?>

<script>
$(document).ready(function() {
    if ($('#tblWebhooks').length) {
        $('#tblWebhooks').DataTable({
            responsive: true,
            language: { url: '//cdn.jsdelivr.net/npm/datatables.net-plugins@1.13.7/i18n/es-ES.json' },
            pageLength: 25,
            order: [[0, 'desc']],
            columnDefs: [{ orderable: false, targets: [5, 6] }]
        });
    }
    if ($('#tblEventosPod').length) {
        $('#tblEventosPod').DataTable({
            responsive: true,
            language: { url: '//cdn.jsdelivr.net/npm/datatables.net-plugins@1.13.7/i18n/es-ES.json' },
            pageLength: 15,
            order: [[0, 'desc']],
            columnDefs: [{ orderable: false, targets: [5] }]
        });
    }
});

(function() {
    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    document.querySelectorAll('.wh-pod-thumb').forEach(function(img) {
        img.addEventListener('error', function() {
            const fb = img.getAttribute('data-fallback') || '';
            if (fb && !img.dataset.triedFb && img.src !== fb) {
                img.dataset.triedFb = '1';
                img.src = fb;
            }
        });
    });

    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-ver-pod-modal');
        if (!btn) return;
        e.preventDefault();

        let items = [];
        try {
            items = JSON.parse(btn.getAttribute('data-pod-json') || '[]');
        } catch (err) {
            items = [];
        }

        const titulo = btn.getAttribute('data-pod-titulo') || 'Evidencia POD';
        const titleSpan = document.querySelector('#webhookPodModalTitle span');
        const bodyEl = document.getElementById('webhookPodModalBody');
        if (!bodyEl) return;
        if (titleSpan) titleSpan.textContent = 'Evidencia POD — ' + titulo;

        if (!Array.isArray(items) || items.length === 0) {
            bodyEl.innerHTML = '<div class="text-center text-muted py-4">No se encontraron archivos POD.</div>';
        } else {
            const colClass = items.length === 1 ? 'col-12' : 'col-md-6';
            let html = '<div class="row g-3">';
            items.forEach(function(it) {
                const src = esc(it.src || it.url || '');
                const fb  = esc(it.fallback_url || it.url || '');
                const openUrl = esc(it.fallback_url || it.url || it.src || '#');
                const label = esc(it.label || 'Comprobante POD');
                const isSig = it.type === 'signature';
                const badgeCls = isSig ? 'bg-secondary' : (it.type === 'photo' ? 'bg-primary' : 'bg-info text-dark');

                html += '<div class="' + colClass + '">' +
                    '<div class="card border h-100 shadow-sm overflow-hidden">' +
                    '<div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">' +
                    '<span class="badge ' + badgeCls + '">' + label + '</span>' +
                    '<a href="' + openUrl + '" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:0.78rem;">' +
                    '<i class="bi bi-box-arrow-up-right me-1"></i>Abrir original</a>' +
                    '</div>' +
                    '<div class="card-body p-2 text-center bg-white d-flex align-items-center justify-content-center" style="min-height:220px;">' +
                    (it.is_image && src
                        ? '<img src="' + src + '" data-fallback="' + fb + '" alt="' + label + '" class="img-fluid rounded wh-modal-pod-img" style="max-height:360px;object-fit:contain;">'
                        : '<a href="' + openUrl + '" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success"><i class="bi bi-box-arrow-up-right me-1"></i>Ver comprobante</a>') +
                    '</div></div></div>';
            });
            html += '</div>';
            bodyEl.innerHTML = html;

            bodyEl.querySelectorAll('.wh-modal-pod-img').forEach(function(img) {
                img.addEventListener('error', function() {
                    const fb = img.getAttribute('data-fallback') || '';
                    if (fb && !img.dataset.triedFb && img.src !== fb) {
                        img.dataset.triedFb = '1';
                        img.src = fb;
                    }
                });
            });
        }

        const modalEl = document.getElementById('webhookPodModal');
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    });
})();
</script>
