<?php include("vista/includes/header.php") ?>

<?php
$usaDataTables = true;
require_once __DIR__ . '/../../../modelo/forwarding.php';
require_once __DIR__ . '/../../../modelo/usuario.php';
$proveedores = ForwardingModel::obtenerProveedores();
$proveedoresActivos = ForwardingModel::obtenerProveedores(true);

$um = new UsuarioModel();
$clientesProveedor = $um->obtenerUsuariosPorRolNombre(ROL_NOMBRE_PROVEEDOR);
$clientesCliente   = $um->obtenerUsuariosPorRolNombre(ROL_NOMBRE_CLIENTE);
$clientesMap = [];
foreach (array_merge($clientesProveedor, $clientesCliente) as $u) {
    $clientesMap[$u['id']] = $u;
}
$clientes = array_values($clientesMap);
usort($clientes, function($a, $b) { return strcasecmp($a['nombre'], $b['nombre']); });

$initialCliente = isset($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : '';
$initialStatus  = isset($_GET['status']) ? htmlspecialchars($_GET['status']) : '';
?>

<style>
.fwd-card { border: none; border-radius: 16px; box-shadow: 0 4px 24px rgba(0,0,0,0.08); overflow: hidden; }
.fwd-header { background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%); color: white; padding: 1.75rem 2rem; }
.fwd-header h3 { margin: 0; font-weight: 600; }
.log-status { font-size: 0.75rem; padding: 0.25em 0.6em; border-radius: 6px; font-weight: 600; display: inline-block; }
.log-status.success { background: #d1fae5; color: #065f46; }
.log-status.failed { background: #fee2e2; color: #991b1b; }
.log-status.pending { background: #fef3c7; color: #92400e; }
.log-status.paused { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
.log-status.scheduled { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }
.log-status.cancelled { background: #e5e7eb; color: #4b5563; }
.btn-retry { border-radius: 8px; width: 34px; height: 34px; display: inline-flex; align-items: center; justify-content: center; }
.btn-retry:disabled { opacity: .5; cursor: not-allowed; }
.payload-box { background: #1e1e2e; color: #a6e3a1; border-radius: 10px; padding: 1rem; font-family: 'Fira Code', monospace; font-size: 0.78rem; max-height: 300px; overflow-y: auto; white-space: pre-wrap; word-break: break-all; }
.filter-card { background: #f8f9ff; border-radius: 12px; padding: 1rem 1.25rem; border: 1px solid #e5e7eb; }
</style>

<div class="container-fluid py-3">
    <div class="card fwd-card mb-4">
        <div class="fwd-header">
            <div class="row align-items-center">
                <div class="col-md-6 mb-3 mb-md-0">
                    <div class="d-flex align-items-center gap-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-3">
                            <i class="bi bi-journal-text fs-3"></i>
                        </div>
                        <div>
                            <h3>Cola e Historial de Forwarding</h3>
                            <p class="mb-0 opacity-75">Control manual de despacho, redirección de courier en caliente y logs</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="d-flex justify-content-md-end gap-2 mt-3 mt-md-0">
                        <a href="<?= RUTA_URL ?>forwarding/reglas" class="btn" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.4);border-radius:10px;">
                            <i class="bi bi-diagram-3 me-1"></i> Reglas (Auto / Pausa)
                        </a>
                        <a href="<?= RUTA_URL ?>forwarding" class="btn" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.4);border-radius:10px;">
                            <i class="bi bi-arrow-left me-1"></i> Dashboard
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-body p-4">
            <!-- Estado del Programador de Cortes -->
            <div id="schedulerStatusBanner" class="alert border-0 shadow-sm mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2"
                 style="background: linear-gradient(135deg, #f5f3ff 0%, #ede9fe 100%); border-left: 4px solid #6d28d9 !important; border-radius: 12px;">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <div class="rounded-circle d-flex align-items-center justify-content-center text-white flex-shrink-0"
                         style="width:38px;height:38px;background:#6d28d9;">
                        <i class="bi bi-clock-history fs-5"></i>
                    </div>
                    <div class="small">
                        <div class="fw-bold" style="color:#4c1d95;">
                            Programador de Cortes Automáticos
                            <span id="schedWorkerBadge" class="badge bg-secondary ms-1">Verificando...</span>
                        </div>
                        <div class="text-dark" id="schedStatusText">Cargando estado de envíos programados...</div>
                    </div>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="filterOnlyScheduled()">
                        <i class="bi bi-clock me-1"></i>Ver programados
                    </button>
                    <button type="button" class="btn btn-sm fw-semibold text-white" style="background:#6d28d9;" id="btnRunSchedulerNow" onclick="runSchedulerNow()">
                        <i class="bi bi-play-fill me-1"></i>Ejecutar cortes vencidos ahora
                    </button>
                </div>
            </div>

            <!-- Filtros -->
            <div class="filter-card mb-4">
                <div class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label form-label-sm fw-semibold mb-1">Nº Orden (uno o varios)</label>
                        <input type="text" class="form-control form-control-sm" id="filterNumeroOrden" placeholder="Ej: 1234 o 1234, 1235" onkeydown="if(event.key==='Enter') { currentOffset=0; loadLogs(); }">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label form-label-sm fw-semibold mb-1">Cliente</label>
                        <select class="form-select form-select-sm" id="filterCliente">
                            <option value="">Todos</option>
                            <?php foreach ($clientes as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= ($initialCliente && (int)$initialCliente === (int)$c['id']) ? 'selected' : '' ?>><?= htmlspecialchars($c['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label form-label-sm fw-semibold mb-1">Proveedor</label>
                        <select class="form-select form-select-sm" id="filterProvider">
                            <option value="">Todos</option>
                            <?php foreach ($proveedores as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label form-label-sm fw-semibold mb-1">Ubicación / Code City</label>
                        <input type="text" class="form-control form-control-sm" id="filterUbicacion" placeholder="Depto, Muni o Code City" onkeydown="if(event.key==='Enter') { currentOffset=0; loadLogs(); }">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label form-label-sm fw-semibold mb-1">Estado</label>
                        <select class="form-select form-select-sm" id="filterStatus">
                            <option value="">Todos</option>
                            <option value="scheduled" <?= $initialStatus === 'scheduled' ? 'selected' : '' ?>>🕒 Programado (Corte)</option>
                            <option value="paused" <?= $initialStatus === 'paused' ? 'selected' : '' ?>>🟡 En Pausa / Cola</option>
                            <option value="success" <?= $initialStatus === 'success' ? 'selected' : '' ?>>🟢 Exitoso</option>
                            <option value="failed" <?= $initialStatus === 'failed' ? 'selected' : '' ?>>🔴 Fallido</option>
                            <option value="pending" <?= $initialStatus === 'pending' ? 'selected' : '' ?>>🟠 Pendiente</option>
                            <option value="cancelled" <?= $initialStatus === 'cancelled' ? 'selected' : '' ?>>⚪ Cancelado</option>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex gap-1">
                        <button class="btn btn-sm btn-primary w-100" onclick="currentOffset=0; loadLogs()">
                            <i class="bi bi-funnel me-1"></i>Filtrar
                        </button>
                        <button class="btn btn-sm btn-outline-secondary w-100" onclick="clearFilters()">
                            <i class="bi bi-x-lg"></i>
                        </button>
                    </div>
                </div>
                <div class="row g-2 align-items-center mt-1">
                    <div class="col-md-2">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">Desde</span>
                            <input type="date" class="form-control form-control-sm" id="filterDesde">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text">Hasta</span>
                            <input type="date" class="form-control form-control-sm" id="filterHasta">
                        </div>
                    </div>
                    <div class="col-md-8 d-flex gap-2 justify-content-end flex-wrap">
                        <button class="btn btn-sm fw-semibold" style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;" onclick="filterOnlyScheduled()" title="Ver envíos programados para corte automático">
                            <i class="bi bi-clock-fill me-1"></i>Ver Programados
                        </button>
                        <button class="btn btn-sm btn-outline-primary" onclick="filterOnlyPaused()" title="Ver solo pedidos retenidos en cola">
                            <i class="bi bi-pause-circle me-1"></i>Ver En Pausa / Cola
                        </button>
                        <button class="btn btn-sm btn-outline-warning" onclick="cancelAllLogs()" title="Cancelar todos los logs fallidos/pendientes de la base de datos">
                            <i class="bi bi-x-circle me-1"></i>Cancelar todo
                        </button>
                        <button class="btn btn-sm btn-outline-secondary" onclick="deleteCancelledLogs()" title="Eliminar permanentemente solo los logs cancelados">
                            <i class="bi bi-trash me-1"></i>Eliminar cancelados
                        </button>
                        <button class="btn btn-sm btn-outline-danger" onclick="deleteFailedLogs()" title="Eliminar permanentemente los logs fallidos y cancelados de la base de datos">
                            <i class="bi bi-trash-fill me-1"></i>Eliminar fallas
                        </button>
                    </div>
                </div>
            </div>

            <!-- Acciones Masivas -->
            <div id="bulkActions" class="alert alert-light border justify-content-between align-items-center mb-3 p-2 px-3 flex-wrap gap-2" style="display: none; border-radius: 10px;">
                <span class="fw-semibold text-secondary">
                    <i class="bi bi-check2-square me-1"></i> Seleccionados: <span id="selectedCount" class="badge bg-primary">0</span>
                </span>
                <div class="d-flex gap-2 flex-wrap">
                    <button class="btn btn-sm btn-success d-inline-flex align-items-center gap-1 fw-semibold" onclick="bulkRetry()">
                        <i class="bi bi-send-check-fill"></i> Despachar al Courier asignado
                    </button>
                    <button class="btn btn-sm d-inline-flex align-items-center gap-1 fw-semibold text-white" style="background:#6d28d9;" onclick="bulkReschedule()">
                        <i class="bi bi-clock-fill"></i> Reprogramar corte
                    </button>
                    <button class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1 fw-semibold" onclick="openRedirectModalBulk()">
                        <i class="bi bi-arrow-left-right"></i> Cambiar Courier / Redirigir...
                    </button>
                    <button class="btn btn-sm btn-outline-warning d-inline-flex align-items-center gap-1" onclick="bulkCancel()">
                        <i class="bi bi-x-circle"></i> Cancelar seleccionados
                    </button>
                    <button class="btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-1" onclick="bulkDelete()">
                        <i class="bi bi-trash"></i> Eliminar seleccionados
                    </button>
                </div>
            </div>

            <!-- Tabla de logs -->
            <div class="table-responsive">
                <table id="tblLogs" class="table table-hover align-middle" style="width:100%">
                    <thead>
                        <tr>
                            <th style="width: 40px; text-align: center;">
                                <input type="checkbox" class="form-check-input" id="chkSelectAll" onclick="toggleSelectAll(this)">
                            </th>
                            <th>Fecha</th>
                            <th>Nº Orden</th>
                            <th>Cliente / Destinatario</th>
                            <th>Ubicación</th>
                            <th>Courier Asignado</th>
                            <th>Estado</th>
                            <th>HTTP</th>
                            <th>ID Externo / Guía</th>
                            <th>Intentos</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody id="logsBody">
                        <tr><td colspan="11" class="text-center text-muted py-4">
                            <i class="bi bi-arrow-repeat spin-icon me-2"></i>Cargando logs...
                        </td></tr>
                    </tbody>
                </table>
            </div>

            <!-- Paginación simple -->
            <div class="d-flex justify-content-between align-items-center mt-3">
                <small class="text-muted" id="logsPagInfo">-</small>
                <div class="btn-group btn-group-sm">
                    <button class="btn btn-outline-primary" id="btnPrev" onclick="changePage(-1)" disabled>
                        <i class="bi bi-chevron-left"></i> Anterior
                    </button>
                    <button class="btn btn-outline-primary" id="btnNext" onclick="changePage(1)">
                        Siguiente <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Detalle -->
<div class="modal fade" id="modalDetail" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content" style="border:none;border-radius:16px;">
            <div class="modal-header" style="background:linear-gradient(135deg,#0B4EA2,#061C4C);color:#fff;border-radius:16px 16px 0 0;">
                <h5 class="modal-title"><i class="bi bi-code-slash me-2"></i>Detalle de Forwarding</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-4"><strong>Pedido:</strong> <span id="detailOrder">-</span></div>
                    <div class="col-md-4"><strong>Proveedor:</strong> <span id="detailProvider">-</span></div>
                    <div class="col-md-4"><strong>Estado:</strong> <span id="detailStatus">-</span></div>
                </div>
                <div id="detailError" class="alert alert-danger mb-3" style="display:none;">
                    <i class="bi bi-exclamation-triangle me-1"></i><span id="detailErrorMsg"></span>
                </div>
                <div class="mb-3">
                    <h6 class="fw-bold"><i class="bi bi-arrow-up-right me-1"></i>Request</h6>
                    <div class="payload-box" id="detailRequest">-</div>
                </div>
                <div>
                    <h6 class="fw-bold"><i class="bi bi-arrow-down-left me-1"></i>Response</h6>
                    <div class="payload-box" id="detailResponse">-</div>
                </div>
            </div>
            <div class="modal-footer" id="detailFooter" style="border-top:1px solid #e5e7eb;">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                <a href="#" id="btnModalDownloadLabel" class="btn btn-outline-danger btn-sm" target="_blank" style="display:none;">
                    <i class="bi bi-file-earmark-pdf me-1"></i>Etiqueta PDF
                </a>
                <button type="button" class="btn btn-outline-info btn-sm" id="btnModalEvents" onclick="consultarEventosFromModal()" style="display:none;">
                    <i class="bi bi-clock-history me-1"></i>Ver / Sincronizar Eventos
                </button>
                <button type="button" class="btn btn-outline-danger btn-sm" id="btnModalCancelLabel" onclick="anularEtiquetaMlaSvFromModal()" style="display:none;">
                    <i class="bi bi-slash-circle me-1"></i>Anular Etiqueta
                </button>
                <a href="#" id="btnModalGoPedido" class="btn btn-outline-primary btn-sm" target="_blank">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Ir al pedido
                </a>
                <button type="button" class="btn btn-primary btn-sm" id="btnModalRedirect" onclick="redirectFromModal()">
                    <i class="bi bi-arrow-left-right me-1"></i>Cambiar Courier
                </button>
                <button type="button" class="btn btn-success btn-sm" id="btnModalRetry" onclick="retryFromModal()">
                    <i class="bi bi-send-check me-1"></i>Despachar / Reintentar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Cambiar Courier / Redirigir en Caliente -->
<div class="modal fade" id="modalRedirectCourier" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" style="border:none;border-radius:16px;">
            <div class="modal-header" style="background:linear-gradient(135deg,#0B4EA2,#061C4C);color:#fff;border-radius:16px 16px 0 0;">
                <h5 class="modal-title"><i class="bi bi-arrow-left-right me-2"></i>Cambiar Courier / Redirigir en Caliente</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-light border mb-3 py-2 px-3 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-box-seam text-primary me-1"></i>Pedidos seleccionados:</span>
                    <span class="badge bg-primary fs-6" id="redirectSelectedBadge">0</span>
                </div>
                <div id="redirectOrdersPreview" class="small text-muted mb-3" style="max-height:55px;overflow-y:auto;"></div>

                <div class="mb-3">
                    <label class="form-label fw-bold">1. Selecciona el nuevo Courier destino</label>
                    <select class="form-select" id="redirectTargetProvider" onchange="onRedirectProviderChange()">
                        <option value="">— Seleccionar Courier —</option>
                        <?php foreach ($proveedoresActivos as $pa): ?>
                        <option value="<?= $pa['id'] ?>" data-slug="<?= htmlspecialchars($pa['slug']) ?>">
                            🚚 <?= htmlspecialchars($pa['nombre']) ?> (<?= htmlspecialchars($pa['slug']) ?>)
                        </option>
                        <?php endforeach; ?>
                        <option value="0" data-slug="internal">🏠 Flota Interna / Mensajería Local (Cancelar envío API)</option>
                    </select>
                    <div class="form-text">El cliente no verá ningún cambio en su portal (100% transparente).</div>
                </div>

                <!-- Caja condicional para HL Express cuando algún pedido no tiene code_city -->
                <div id="hlCodeCityBox" class="border rounded p-3 mb-3 bg-warning bg-opacity-10 border-warning" style="display:none;">
                    <label class="form-label fw-bold small text-dark mb-1">
                        <i class="bi bi-geo-alt-fill text-warning me-1"></i>Código de Ciudad HL Express (<code>code_city</code>)
                    </label>
                    <input type="text" class="form-control form-control-sm" id="redirectDefaultCodeCity" value="100075918" placeholder="Ej: 100075918">
                    <div class="form-text small text-dark mt-1" id="hlCodeCityHelp">
                        Se aplicará automáticamente solo a los pedidos seleccionados que aún no tengan <code>code_city</code> asignado.
                    </div>
                </div>

                <!-- Opción para aplicar también a la regla del cliente en caliente -->
                <div class="border rounded p-3 bg-light" id="redirectRuleBox">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="chkAplicarRegla" onchange="onToggleAplicarRegla()">
                        <label class="form-check-label fw-bold text-dark" for="chkAplicarRegla" style="cursor:pointer;">
                            Aplicar este Courier a la regla del cliente para futuros pedidos
                        </label>
                    </div>
                    <div class="small text-muted">
                        Si lo activas, los próximos pedidos que suba este cliente apuntarán automáticamente a este courier. Sin activarlo, solo se redirigen los pedidos seleccionados hoy.
                    </div>
                    <div id="redirectRuleModeBox" class="mt-2 pt-2 border-top" style="display:none;">
                        <label class="form-label small fw-semibold mb-1">¿En qué modo dejar la regla para futuros pedidos?</label>
                        <select class="form-select form-select-sm" id="redirectRuleModoFuturo">
                            <option value="auto">🟢 Automático (enviar directo al nuevo courier al entrar)</option>
                            <option value="manual">🟡 Mantener En Pausa / Cola Manual (seguir revisando en cola)</option>
                            <option value="scheduled">🕒 Programado (Horarios de Corte)</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary fw-semibold" id="btnConfirmRedirect" onclick="confirmRedirectCourier()">
                    <i class="bi bi-send-check me-1"></i>Confirmar y Ejecutar Ahora
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Reprogramar Corte -->
<div class="modal fade" id="modalReschedule" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" style="border:none;border-radius:16px;">
            <div class="modal-header" style="background:linear-gradient(135deg,#6d28d9,#4c1d95);color:#fff;border-radius:16px 16px 0 0;">
                <h5 class="modal-title"><i class="bi bi-clock-fill me-2"></i>Programar / Reprogramar Corte</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-light border mb-3 py-2 px-3 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-box-seam me-1" style="color:#6d28d9;"></i>Envíos seleccionados:</span>
                    <span class="badge fs-6 text-white" style="background:#6d28d9;" id="reschedSelectedBadge">0</span>
                </div>
                <div class="mb-3">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="reschedMode" id="reschedModeNext" value="next_cutoff" checked onchange="onReschedModeChange()">
                        <label class="form-check-label fw-semibold" for="reschedModeNext">
                            Usar próximo corte automático configurado en la regla
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="reschedMode" id="reschedModeCustom" value="custom" onchange="onReschedModeChange()">
                        <label class="form-check-label fw-semibold" for="reschedModeCustom">
                            Elegir fecha y hora específica
                        </label>
                    </div>
                </div>
                <div id="reschedCustomWrap" style="display:none;" class="border rounded p-3 bg-light">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Fecha y hora de salida</label>
                        <input type="datetime-local" class="form-control form-control-sm" id="reschedDatetimeLocal">
                    </div>
                    <div>
                        <label class="form-label small fw-semibold mb-1">Zona horaria</label>
                        <select class="form-select form-select-sm" id="reschedTimezone">
                            <option value="America/Costa_Rica">America/Costa_Rica (CR, UTC-6)</option>
                            <option value="America/Managua">America/Managua (NI, UTC-6)</option>
                            <option value="America/El_Salvador">America/El_Salvador (SV, UTC-6)</option>
                            <option value="America/Guatemala">America/Guatemala (GT, UTC-6)</option>
                            <option value="America/Mexico_City">America/Mexico_City (MX)</option>
                            <option value="UTC">UTC</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn fw-semibold text-white" style="background:#6d28d9;" id="btnConfirmReschedule" onclick="confirmReschedule()">
                    <i class="bi bi-clock-fill me-1"></i>Confirmar programación
                </button>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php") ?>

<script>
const BASE = '<?= RUTA_URL ?>';
let currentOffset = 0;
const PAGE_SIZE = 50;
let allLogs = [];
let redirectTargetLogIds = [];
let rescheduleTargetLogIds = [];

function renderSchedulerStatus(st) {
    const badge = document.getElementById('schedWorkerBadge');
    const txt = document.getElementById('schedStatusText');
    if (!st || !badge || !txt) return;

    if (st.worker_alive) {
        badge.className = 'badge bg-success ms-1';
        badge.innerHTML = '<i class="bi bi-activity me-1"></i>Worker/Cron activo';
    } else {
        badge.className = 'badge bg-warning text-dark ms-1';
        badge.innerHTML = '<i class="bi bi-exclamation-circle me-1"></i>Sin latido reciente';
    }

    const parts = [
        `<strong>${Number(st.total_scheduled || 0)}</strong> programado(s)`,
        `<strong>${Number(st.due_now || 0)}</strong> listo(s)/vencido(s)`,
        `<strong>${Number(st.rules_scheduled_count || 0)}</strong> regla(s) activa(s)`
    ];
    if (st.next_dispatch_local_label) {
        parts.push(`Próximo corte: <strong style="color:#5b21b6;">${escHtml(st.next_dispatch_local_label)}</strong>`);
    }
    if (st.cr_now_label) {
        parts.push(`Ahora CR: <strong>${escHtml(st.cr_now_label)}</strong>`);
    }
    if (st.last_heartbeat_cr_label) {
        parts.push(`<span class="text-muted">Último latido: ${escHtml(st.last_heartbeat_cr_label)}</span>`);
    }
    txt.innerHTML = parts.join(' · ');
}

function loadLogs() {
    const params = new URLSearchParams();
    const numeroOrden = document.getElementById('filterNumeroOrden').value.trim();
    const cliente = document.getElementById('filterCliente')?.value || '';
    const provider = document.getElementById('filterProvider').value;
    const ubicacion = document.getElementById('filterUbicacion')?.value.trim() || '';
    const status = document.getElementById('filterStatus').value;
    const desde = document.getElementById('filterDesde').value;
    const hasta = document.getElementById('filterHasta').value;
    if (numeroOrden) params.set('numero_orden', numeroOrden);
    if (cliente) params.set('id_cliente', cliente);
    if (provider) params.set('id_provider', provider);
    if (ubicacion) params.set('ubicacion', ubicacion);
    if (status) params.set('status', status);
    if (desde) params.set('fecha_desde', desde);
    if (hasta) params.set('fecha_hasta', hasta);
    params.set('limit', PAGE_SIZE);
    params.set('offset', currentOffset);
    params.set('include_status', '1');

    document.getElementById('logsBody').innerHTML = '<tr><td colspan="11" class="text-center text-muted py-4"><i class="bi bi-arrow-repeat spin-icon me-2"></i>Cargando...</td></tr>';

    fetch(BASE + 'ajax/forwarding_logs.php?' + params.toString(), { credentials: 'same-origin' })
    .then(r => r.json())
    .then(data => {
        if (!data.success) { Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo cargar los logs.' }); return; }
        allLogs = data.data;
        if (data.scheduler_status) renderSchedulerStatus(data.scheduler_status);
        renderLogs(data.data, data.total);
    })
    .catch(err => {
        document.getElementById('logsBody').innerHTML = `<tr><td colspan="11" class="text-center text-danger py-4">Error: ${err.message}</td></tr>`;
    });
}

function renderLogs(logs, total) {
    const body = document.getElementById('logsBody');
    
    // Reset control checkboxes
    document.getElementById('chkSelectAll').checked = false;
    updateBulkActionsVisible();

    if (!logs || logs.length === 0) {
        body.innerHTML = '<tr><td colspan="11" class="text-center text-muted py-4"><i class="bi bi-inbox display-6 opacity-25 d-block mb-2"></i>No hay registros que coincidan con el filtro</td></tr>';
        document.getElementById('logsPagInfo').textContent = '0 registros';
        return;
    }

    body.innerHTML = logs.map((l, i) => {
        const ubicParts = [l.departamento_nombre, l.municipio_nombre].filter(Boolean);
        const ubicText = ubicParts.length > 0 ? escHtml(ubicParts.join(' / ')) : '<span class="text-muted">-</span>';
        const extraGeo = l.code_city ? `<span class="badge bg-warning text-dark ms-1" title="Code City HL">CC: ${escHtml(l.code_city)}</span>`
                       : (l.codigo_postal ? `<span class="badge bg-light text-secondary border ms-1">CP: ${escHtml(l.codigo_postal)}</span>` : '');
        const canAct = (l.status === 'scheduled' || l.status === 'paused' || l.status === 'failed' || l.status === 'pending' || l.status === 'cancelled');
        const canDispatch = (l.status === 'scheduled' || l.status === 'paused' || l.status === 'failed' || l.status === 'pending');
        const mlaMeta = extractMlaSvMeta(l);
        const isMlaSvSlug = ((l.provider_slug || '').toLowerCase().includes('mailamericas'));
        const isMlaSvSuccess = (isMlaSvSlug && l.status === 'success');
        const schedInfoHtml = (l.status === 'scheduled' && l.scheduled_local_label)
            ? `<div class="mt-1 fw-semibold" style="font-size:0.72rem;color:${l.scheduled_is_due ? '#b45309' : '#5b21b6'};">${l.scheduled_is_due ? '⚠️ Corte vencido — listo para salir' : '🕒 ' + escHtml(l.scheduled_local_label)}</div>`
            : '';

        return `
        <tr>
            <td class="text-center">
                ${canAct ? `<input type="checkbox" class="form-check-input log-checkbox" value="${l.id}" onchange="updateBulkActionsVisible()">` : ''}
            </td>
            <td><small>${formatDate(l.created_at)}</small></td>
            <td><span class="badge bg-light text-dark border">#${escHtml(l.numero_orden || '-')}</span></td>
            <td>
                <div class="fw-semibold text-primary small">${escHtml(l.cliente_nombre || '-')}</div>
                <div class="text-muted" style="font-size:0.75rem;">${escHtml(l.destinatario || '')}</div>
            </td>
            <td>
                <div class="small">${ubicText}</div>
                <div>${extraGeo}</div>
            </td>
            <td><span class="badge bg-info text-dark">${escHtml(l.provider_nombre || '-')}</span></td>
            <td>
                <span class="log-status ${l.status}">${getStatusLabel(l.status)}</span>
                ${schedInfoHtml}
            </td>
            <td><code>${l.http_status || '-'}</code></td>
            <td><small>${escHtml(l.external_order_id || '-')}</small></td>
            <td class="text-center">${l.attempts}</td>
            <td class="text-end">
                <div class="d-flex justify-content-end gap-1">
                    <button class="btn btn-sm btn-outline-primary btn-retry" onclick="showDetail(${i})" title="Ver detalle">
                        <i class="bi bi-eye"></i>
                    </button>
                    ${(isMlaSvSuccess && (mlaMeta.label_file || mlaMeta.label_url)) ? `
                    <a class="btn btn-sm btn-outline-danger btn-retry" href="${BASE}ajax/forwarding_logs.php?action=descargar_etiqueta&log_id=${l.id}" target="_blank" title="Descargar etiqueta PDF">
                        <i class="bi bi-file-earmark-pdf"></i>
                    </a>` : ''}
                    ${(isMlaSvSuccess && l.external_order_id) ? `
                    <button class="btn btn-sm btn-outline-info btn-retry" onclick="consultarEventosLog(${l.id}, '${escHtml(l.external_order_id)}')" title="Consultar eventos de tracking">
                        <i class="bi bi-clock-history"></i>
                    </button>` : ''}
                    ${canDispatch ? `
                    <button class="btn btn-sm btn-retry" style="border:1px solid #8b5cf6;color:#5b21b6;background:#f5f3ff;"
                            onclick="openRescheduleModal([${l.id}])" title="Programar / Reprogramar corte">
                        <i class="bi bi-clock-fill"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-success btn-retry" id="btn-retry-${l.id}"
                            onclick="retryLog(${l.id}, this)" title="${l.status === 'scheduled' ? 'Adelantar envío ahora' : 'Despachar ahora'} a ${escHtml(l.provider_nombre || 'este courier')}">
                        <i class="bi bi-send-check"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-primary btn-retry"
                            onclick="openRedirectModalSingle(${l.id})" title="Cambiar Courier / Redirigir en caliente">
                        <i class="bi bi-arrow-left-right"></i>
                    </button>
                    <button class="btn btn-sm btn-outline-danger btn-retry" id="btn-cancel-${l.id}"
                            onclick="cancelLog(${l.id}, this)" title="Cancelar e ignorar envío">
                        <i class="bi bi-x-circle"></i>
                    </button>` : ''}
                    ${(l.status === 'cancelled' || l.status === 'failed') ? `
                    <button class="btn btn-sm btn-outline-danger btn-retry" onclick="deleteSingleLog(${l.id})" title="Eliminar este log">
                        <i class="bi bi-trash"></i>
                    </button>` : ''}
                    <a class="btn btn-sm btn-outline-secondary btn-retry" href="${BASE}pedidos/editar/${l.id_pedido}" title="Ir al pedido" target="_blank">
                        <i class="bi bi-box-arrow-up-right"></i>
                    </a>
                </div>
            </td>
        </tr>`;
    }).join('');

    document.getElementById('logsPagInfo').textContent = `Mostrando ${currentOffset + 1}-${currentOffset + logs.length} de ${total}`;
    document.getElementById('btnPrev').disabled = currentOffset === 0;
    document.getElementById('btnNext').disabled = currentOffset + logs.length >= total;
}

function filterOnlyScheduled() {
    document.getElementById('filterStatus').value = 'scheduled';
    currentOffset = 0;
    loadLogs();
}

function filterOnlyPaused() {
    document.getElementById('filterStatus').value = 'paused';
    currentOffset = 0;
    loadLogs();
}

function changePage(dir) {
    currentOffset = Math.max(0, currentOffset + (dir * PAGE_SIZE));
    loadLogs();
}

function clearFilters() {
    document.getElementById('filterNumeroOrden').value = '';
    if (document.getElementById('filterCliente')) document.getElementById('filterCliente').value = '';
    document.getElementById('filterProvider').value = '';
    if (document.getElementById('filterUbicacion')) document.getElementById('filterUbicacion').value = '';
    document.getElementById('filterStatus').value = '';
    document.getElementById('filterDesde').value = '';
    document.getElementById('filterHasta').value = '';
    currentOffset = 0;
    loadLogs();
}

function formatDate(d) { if (!d) return '-'; const dt = new Date(d); return dt.toLocaleDateString('es', {day:'2-digit',month:'2-digit'}) + ' ' + dt.toLocaleTimeString('es', {hour:'2-digit',minute:'2-digit'}); }
function escHtml(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
function capitalize(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : ''; }
function prettyJson(s) { if (!s) return '-'; try { return JSON.stringify(JSON.parse(s), null, 2); } catch { return s; } }

function getStatusLabel(status) {
    const map = {
        'scheduled': 'Programado',
        'paused': 'En Pausa / Cola',
        'success': 'Exitoso',
        'failed': 'Fallido',
        'pending': 'Pendiente',
        'cancelled': 'Cancelado'
    };
    return map[status] || status;
}

function cancelLog(logId, btn) {
    Swal.fire({
        title: '¿Cancelar envío?',
        text: 'Esto cambiará el estado del log a "Cancelado" y detendrá todos los reintentos automáticos asociados a este pedido en segundo plano.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, cancelar',
        cancelButtonText: 'No, mantener'
    }).then((result) => {
        if (result.isConfirmed) {
            const origHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'cancel', id: logId })
            })
            .then(r => r.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = origHtml;

                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Cancelado',
                        text: data.message,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => loadLogs());
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error al cancelar',
                        text: data.message || 'No se pudo cancelar el log.'
                    });
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = origHtml;
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

function toggleSelectAll(masterChk) {
    const checkboxes = document.querySelectorAll('.log-checkbox');
    checkboxes.forEach(chk => chk.checked = masterChk.checked);
    updateBulkActionsVisible();
}

function updateBulkActionsVisible() {
    const checkboxes = document.querySelectorAll('.log-checkbox:checked');
    const bulkDiv = document.getElementById('bulkActions');
    const countSpan = document.getElementById('selectedCount');
    
    if (checkboxes.length > 0) {
        bulkDiv.style.display = 'flex';
        countSpan.textContent = checkboxes.length;
    } else {
        bulkDiv.style.display = 'none';
        const chkAll = document.getElementById('chkSelectAll');
        if (chkAll) chkAll.checked = false;
    }
}

function bulkCancel() {
    const checkedBoxes = document.querySelectorAll('.log-checkbox:checked');
    const ids = Array.from(checkedBoxes).map(chk => parseInt(chk.value));
    
    if (ids.length === 0) {
        Swal.fire({ icon: 'warning', title: 'Atención', text: 'No has seleccionado ningún log apto.' });
        return;
    }

    Swal.fire({
        title: `¿Cancelar ${ids.length} envíos?`,
        text: 'Esto cambiará el estado de todos los logs seleccionados a "Cancelado" y detendrá sus reintentos automáticos asociados en segundo plano.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, cancelar todos',
        cancelButtonText: 'No, mantener'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'cancel', ids: ids })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Cancelados',
                        text: data.message,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => loadLogs());
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error al cancelar',
                        text: data.message || 'No se pudieron cancelar los logs seleccionados.'
                    });
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

function bulkRetry() {
    const checkedBoxes = document.querySelectorAll('.log-checkbox:checked');
    const ids = Array.from(checkedBoxes).map(chk => parseInt(chk.value));
    
    if (ids.length === 0) {
        Swal.fire({ icon: 'warning', title: 'Atención', text: 'No has seleccionado ningún log apto.' });
        return;
    }

    Swal.fire({
        title: `¿Reenviar ${ids.length} envíos seleccionados?`,
        text: 'Esto intentará reenviar manualmente los envíos fallidos o pendientes.',
        icon: 'info',
        showCancelButton: true,
        confirmButtonColor: '#3085d6',
        cancelButtonColor: '#d33',
        confirmButtonText: 'Sí, reenviar todos',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({
                title: 'Procesando...',
                html: 'Reenviando los envíos seleccionados, por favor espera.',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'retry_bulk', ids: ids })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Proceso terminado',
                        text: data.message
                    }).then(() => {
                        document.getElementById('chkSelectAll').checked = false;
                        updateBulkActionsVisible();
                        loadLogs();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: data.message || 'No se pudieron reenviar los logs seleccionados.'
                    }).then(() => loadLogs());
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

function bulkDelete() {
    const checkedBoxes = document.querySelectorAll('.log-checkbox:checked');
    const ids = Array.from(checkedBoxes).map(chk => parseInt(chk.value));
    
    if (ids.length === 0) {
        Swal.fire({ icon: 'warning', title: 'Atención', text: 'No has seleccionado ningún log apto.' });
        return;
    }

    Swal.fire({
        title: `¿Eliminar ${ids.length} registros seleccionados?`,
        text: 'Esta acción ELIMINARÁ DEFINITIVAMENTE los logs seleccionados con estado "Fallido" o "Cancelado" de la base de datos y detendrá sus reintentos. Esta operación no se puede deshacer.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, eliminar seleccionados',
        cancelButtonText: 'No, mantener'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete_logs', ids: ids })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Eliminados con éxito',
                        text: data.message,
                        timer: 2000,
                        showConfirmButton: false
                    }).then(() => {
                        currentOffset = 0;
                        loadLogs();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: data.message || 'No se pudieron eliminar los registros.'
                    });
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

function cancelAllLogs() {
    const provider = document.getElementById('filterProvider').value;
    const providerName = provider ? document.getElementById('filterProvider').options[document.getElementById('filterProvider').selectedIndex].text : 'todos los proveedores';

    Swal.fire({
        title: '¿Cancelar TODOS los envíos?',
        text: `Esta acción cambiará el estado de TODOS los logs fallidos y pendientes para ${providerName} a "Cancelado" y detendrá permanentemente todos sus reintentos en segundo plano.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, cancelar TODOS',
        cancelButtonText: 'No, mantener'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'cancel_all', id_provider: provider ? parseInt(provider) : null })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Cancelados',
                        text: data.message,
                        timer: 3000,
                        showConfirmButton: false
                    }).then(() => {
                        currentOffset = 0;
                        loadLogs();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: data.message || 'No se pudieron cancelar los envíos.'
                    });
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

function deleteCancelledLogs() {
    const provider = document.getElementById('filterProvider').value;
    const providerName = provider ? document.getElementById('filterProvider').options[document.getElementById('filterProvider').selectedIndex].text : 'todos los proveedores';

    Swal.fire({
        title: '¿Eliminar registros cancelados?',
        text: `Esta acción ELIMINARÁ DEFINITIVAMENTE todos los logs con estado "Cancelado" de la base de datos para ${providerName}. Esta operación no se puede deshacer.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, eliminar cancelados',
        cancelButtonText: 'No, mantener'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ 
                    action: 'delete_logs', 
                    status: 'cancelled',
                    id_provider: provider ? parseInt(provider) : null 
                })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Eliminados con éxito',
                        text: data.message,
                        timer: 2500,
                        showConfirmButton: false
                    }).then(() => {
                        currentOffset = 0;
                        loadLogs();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: data.message || 'No se pudieron eliminar los registros cancelados.'
                    });
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

function deleteSingleLog(id) {
    Swal.fire({
        title: '¿Eliminar este registro?',
        text: 'Esta acción eliminará permanentemente este log de la base de datos. Esta operación no se puede deshacer.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();
            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete_logs', ids: [id] })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Eliminado',
                        text: data.message,
                        timer: 1500,
                        showConfirmButton: false
                    }).then(() => loadLogs());
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo eliminar el registro.' });
                }
            })
            .catch(err => Swal.fire({ icon: 'error', title: 'Error de red', text: err.message }));
        }
    });
}

function deleteFailedLogs() {
    const provider = document.getElementById('filterProvider').value;
    const providerName = provider ? document.getElementById('filterProvider').options[document.getElementById('filterProvider').selectedIndex].text : 'todos los proveedores';

    Swal.fire({
        title: '¿Eliminar registros fallidos/cancelados?',
        text: `Esta acción ELIMINARÁ DEFINITIVAMENTE todos los logs con estado "Fallido" o "Cancelado" de la base de datos para ${providerName}. Esta operación no se puede deshacer.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'Sí, eliminar de la base de datos',
        cancelButtonText: 'No, mantener'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();

            fetch(BASE + 'ajax/forwarding_logs.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'delete_logs', id_provider: provider ? parseInt(provider) : null })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Eliminados con éxito',
                        text: data.message,
                        timer: 3000,
                        showConfirmButton: false
                    }).then(() => {
                        currentOffset = 0;
                        loadLogs();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: data.message || 'No se pudieron eliminar los registros.'
                    });
                }
            })
            .catch(err => {
                Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
            });
        }
    });
}

// ── Reintento manual y Redirección de Courier en Caliente ────────────────
let currentModalLogId = null;

function showDetail(idx) {
    const l = allLogs[idx];
    currentModalLogId = l.id;
    document.getElementById('detailOrder').textContent    = '#' + (l.numero_orden || l.id_pedido);
    document.getElementById('detailProvider').textContent = l.provider_nombre || '-';
    document.getElementById('detailStatus').innerHTML     = `<span class="log-status ${l.status}">${getStatusLabel(l.status)}</span>`;

    const errDiv = document.getElementById('detailError');
    if (l.error_message) { errDiv.style.display = 'block'; document.getElementById('detailErrorMsg').textContent = l.error_message; }
    else { errDiv.style.display = 'none'; }

    document.getElementById('detailRequest').textContent  = prettyJson(l.request_payload);
    document.getElementById('detailResponse').textContent = prettyJson(l.response_payload);

    // Botón Ir al pedido
    const btnGo = document.getElementById('btnModalGoPedido');
    btnGo.href = BASE + 'pedidos/editar/' + l.id_pedido;

    // Botones MailAmericas El Salvador (Etiqueta PDF + Consultar Eventos)
    const mlaMeta = extractMlaSvMeta(l);
    const btnLabel = document.getElementById('btnModalDownloadLabel');
    if (btnLabel) {
        if (l.status === 'success' && (mlaMeta.label_file || mlaMeta.label_url)) {
            btnLabel.href = BASE + 'ajax/forwarding_logs.php?action=descargar_etiqueta&log_id=' + l.id;
            btnLabel.style.display = 'inline-flex';
        } else {
            btnLabel.style.display = 'none';
        }
    }
    const isMlaSvModal = ((l.provider_slug || '').toLowerCase().includes('mailamericas'));
    const btnEvents = document.getElementById('btnModalEvents');
    if (btnEvents) {
        if (isMlaSvModal && l.status === 'success' && l.external_order_id) {
            btnEvents.dataset.tracking = l.external_order_id;
            btnEvents.style.display = 'inline-flex';
        } else {
            btnEvents.style.display = 'none';
        }
    }
    const btnCancelLbl = document.getElementById('btnModalCancelLabel');
    if (btnCancelLbl) {
        if (isMlaSvModal && l.status === 'success' && l.external_order_id) {
            btnCancelLbl.dataset.tracking = l.external_order_id;
            btnCancelLbl.style.display = 'inline-flex';
        } else {
            btnCancelLbl.style.display = 'none';
        }
    }

    const canDispatch = (l.status === 'scheduled' || l.status === 'paused' || l.status === 'failed' || l.status === 'pending');
    const btnRetry = document.getElementById('btnModalRetry');
    btnRetry.style.display = canDispatch ? 'inline-flex' : 'none';
    const btnRedirect = document.getElementById('btnModalRedirect');
    if (btnRedirect) btnRedirect.style.display = canDispatch ? 'inline-flex' : 'none';

    new bootstrap.Modal(document.getElementById('modalDetail')).show();
}

function extractMlaSvMeta(logRow) {
    if (!logRow || !logRow.response_payload) return {};
    try {
        const parsed = JSON.parse(logRow.response_payload);
        return (parsed && parsed._paquetemaster_meta) ? parsed._paquetemaster_meta : {};
    } catch (e) {
        return {};
    }
}

function consultarEventosFromModal() {
    if (!currentModalLogId) return;
    const trk = document.getElementById('btnModalEvents')?.dataset.tracking || '';
    consultarEventosLog(currentModalLogId, trk);
}

function consultarEventosLog(logId, trackingLabel, syncStatus = false) {
    Swal.fire({
        title: syncStatus ? 'Sincronizando estado...' : 'Consultando eventos...',
        text: `Tracking: ${trackingLabel || logId}`,
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    fetch(BASE + 'ajax/forwarding_logs.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'consultar_eventos', id: logId, sync_status: syncStatus ? 1 : 0 })
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            Swal.fire({ icon: 'error', title: 'Error al consultar eventos', text: data.message || 'No se pudieron obtener los eventos.' });
            return;
        }
        const events = data.events || [];
        if (events.length === 0) {
            Swal.fire({
                icon: 'info',
                title: `Tracking ${escHtml(data.tracking || trackingLabel)}`,
                text: data.message || 'No hay eventos registrados todavía para este número de tracking.'
            });
            return;
        }
        let syncBanner = '';
        if (data.sync_result) {
            const sr = data.sync_result;
            syncBanner = sr.status_updated
                ? `<div class="alert alert-success py-2 small mb-2"><i class="bi bi-check-circle-fill me-1"></i>Pedido actualizado a <strong>${escHtml(sr.new_state_name || '')}</strong> y notificación enviada.</div>`
                : `<div class="alert alert-light border py-2 small mb-2"><i class="bi bi-info-circle me-1"></i>Eventos sincronizados (${sr.events_recorded || 0} nuevos). El pedido ya tenía el estado correspondiente.</div>`;
        }
        const html = syncBanner + '<div class="text-start" style="max-height:340px;overflow-y:auto;">' +
            events.map(ev => {
                const cat = ev.category_es ? `<span class="badge bg-light text-dark border ms-1">${escHtml(ev.category_es)}</span>` : '';
                const rec = ev.received_by ? `<div class="small text-success"><i class="bi bi-person-check me-1"></i>Recibido por: ${escHtml(ev.received_by)}</div>` : '';
                const pod = ev.delivery_proof_link ? `<div class="small mt-1"><a href="${escHtml(ev.delivery_proof_link)}" target="_blank" rel="noopener" class="btn btn-xs btn-outline-primary py-0 px-2"><i class="bi bi-image me-1"></i>Ver Prueba de Entrega (POD)</a></div>` : '';
                return `
                <div class="border-bottom py-2">
                    <div class="d-flex justify-content-between align-items-center">
                        <div><strong>${escHtml(ev.code || 'EVENTO')}</strong>${cat}</div>
                        <small class="text-muted">${escHtml(ev.date || '-')}</small>
                    </div>
                    <div class="small mt-1">${escHtml(ev.description_es || ev.description || '')}</div>
                    ${ev.location ? `<div class="small text-muted"><i class="bi bi-geo-alt me-1"></i>${escHtml(ev.location)}</div>` : ''}
                    ${rec}
                    ${pod}
                </div>`;
            }).join('') +
            '</div>';
        Swal.fire({
            icon: 'success',
            title: `Eventos — ${escHtml(data.tracking || trackingLabel)}`,
            html: html,
            width: 660,
            showCancelButton: !syncStatus,
            confirmButtonText: syncStatus ? 'Cerrar' : '<i class="bi bi-arrow-repeat me-1"></i>Sincronizar Estado al Pedido',
            cancelButtonText: 'Cerrar'
        }).then(res => {
            if (!syncStatus && res.isConfirmed) {
                consultarEventosLog(logId, trackingLabel, true);
            }
        });
    })
    .catch(err => Swal.fire({ icon: 'error', title: 'Error de red', text: err.message }));
}

function anularEtiquetaMlaSvFromModal() {
    if (!currentModalLogId) return;
    const trk = document.getElementById('btnModalCancelLabel')?.dataset.tracking || '';
    Swal.fire({
        title: `¿Anular etiqueta ${escHtml(trk)} en MailAmericas?`,
        text: 'Se ejecutará PUT /api/v1/package/cancel, se marcará el log como cancelado y el pedido pasará a Cancelado (notificando al cliente).',
        input: 'text',
        inputPlaceholder: 'Motivo de anulación (opcional)',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        confirmButtonText: 'Sí, anular etiqueta',
        cancelButtonText: 'Volver'
    }).then(res => {
        if (!res.isConfirmed) return;
        Swal.showLoading();
        fetch(BASE + 'ajax/forwarding_logs.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'anular_etiqueta_mla_sv', id: currentModalLogId, details: res.value || 'Anulado desde PaqueteMaster' })
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                bootstrap.Modal.getInstance(document.getElementById('modalDetail'))?.hide();
                Swal.fire({ icon: 'success', title: 'Etiqueta anulada', text: data.message, timer: 2200, showConfirmButton: false })
                    .then(() => loadLogs());
            } else {
                Swal.fire({ icon: 'error', title: 'No se pudo anular', text: data.message || 'Error al cancelar etiqueta.' });
            }
        })
        .catch(err => Swal.fire({ icon: 'error', title: 'Error de red', text: err.message }));
    });
}

function retryFromModal() {
    if (!currentModalLogId) return;
    retryLog(currentModalLogId, document.getElementById('btnModalRetry'), true);
}

function redirectFromModal() {
    if (!currentModalLogId) return;
    bootstrap.Modal.getInstance(document.getElementById('modalDetail'))?.hide();
    openRedirectModal([parseInt(currentModalLogId)]);
}

function openRedirectModalSingle(logId) {
    openRedirectModal([parseInt(logId)]);
}

function openRedirectModalBulk() {
    const checkedBoxes = document.querySelectorAll('.log-checkbox:checked');
    const ids = Array.from(checkedBoxes).map(chk => parseInt(chk.value));
    if (ids.length === 0) {
        Swal.fire({ icon: 'warning', title: 'Atención', text: 'Selecciona al menos un pedido de la cola.' });
        return;
    }
    openRedirectModal(ids);
}

function openRedirectModal(ids) {
    redirectTargetLogIds = ids;
    document.getElementById('redirectSelectedBadge').textContent = ids.length;
    document.getElementById('redirectTargetProvider').value = '';
    document.getElementById('chkAplicarRegla').checked = false;
    document.getElementById('redirectRuleModeBox').style.display = 'none';
    document.getElementById('hlCodeCityBox').style.display = 'none';

    // Mostrar preview de órdenes seleccionadas
    const selectedLogs = allLogs.filter(l => ids.includes(parseInt(l.id)));
    const ordNums = selectedLogs.map(l => '#' + (l.numero_orden || l.id_pedido));
    document.getElementById('redirectOrdersPreview').textContent = ordNums.length > 0
        ? 'Órdenes: ' + ordNums.slice(0, 25).join(', ') + (ordNums.length > 25 ? ` ... (+${ordNums.length - 25} más)` : '')
        : '';

    new bootstrap.Modal(document.getElementById('modalRedirectCourier')).show();
}

function onRedirectProviderChange() {
    const sel = document.getElementById('redirectTargetProvider');
    const opt = sel.options[sel.selectedIndex];
    const slug = opt ? (opt.getAttribute('data-slug') || '') : '';

    // Verificar si se eligió HL Express y si alguno de los pedidos seleccionados no tiene code_city
    const hlBox = document.getElementById('hlCodeCityBox');
    if (slug === 'hlexpress') {
        const selectedLogs = allLogs.filter(l => redirectTargetLogIds.includes(parseInt(l.id)));
        const sinCodeCity = selectedLogs.filter(l => !l.code_city || String(l.code_city).trim() === '' || String(l.code_city).trim() === '0');
        if (sinCodeCity.length > 0) {
            hlBox.style.display = 'block';
            document.getElementById('hlCodeCityHelp').innerHTML =
                `<strong>${sinCodeCity.length}</strong> de los ${selectedLogs.length} pedido(s) seleccionados no tienen <code>code_city</code>. Se les asignará este código antes de enviar a HL Express.`;
        } else {
            hlBox.style.display = 'none';
        }
    } else {
        hlBox.style.display = 'none';
    }
}

function onToggleAplicarRegla() {
    const chk = document.getElementById('chkAplicarRegla');
    const sel = document.getElementById('redirectTargetProvider');
    const isInternal = sel.value === '0';
    document.getElementById('redirectRuleModeBox').style.display = (chk.checked && !isInternal) ? 'block' : 'none';
}

function confirmRedirectCourier() {
    const targetProv = document.getElementById('redirectTargetProvider').value;
    if (targetProv === '') {
        Swal.fire({ icon: 'warning', title: 'Selecciona un Courier', text: 'Elige a qué courier deseas redirigir los pedidos seleccionados.' });
        return;
    }

    const defaultCodeCity = document.getElementById('hlCodeCityBox').style.display !== 'none'
        ? document.getElementById('redirectDefaultCodeCity').value.trim()
        : '';
    const aplicarRegla = document.getElementById('chkAplicarRegla').checked;
    const modoReglaFuturo = document.getElementById('redirectRuleModoFuturo').value;

    const btn = document.getElementById('btnConfirmRedirect');
    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Procesando...';

    fetch(BASE + 'ajax/forwarding_logs.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'redirect_or_dispatch',
            ids: redirectTargetLogIds,
            target_provider_id: parseInt(targetProv),
            default_code_city: defaultCodeCity,
            aplicar_a_regla: aplicarRegla,
            modo_regla_futuro: modoReglaFuturo
        })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        bootstrap.Modal.getInstance(document.getElementById('modalRedirectCourier'))?.hide();

        if (data.success) {
            let extraErr = '';
            if (data.errors && data.errors.length > 0) {
                extraErr = `<div class="mt-2 text-start small text-danger"><strong>Detalles:</strong><ul>${data.errors.map(e => `<li>${escHtml(e)}</li>`).join('')}</ul></div>`;
            }
            Swal.fire({
                icon: (data.failed && data.failed > 0) ? 'warning' : 'success',
                title: 'Operación completada',
                html: `<p>${escHtml(data.message || '')}</p>${extraErr}`
            }).then(() => {
                document.getElementById('chkSelectAll').checked = false;
                updateBulkActionsVisible();
                loadLogs();
            });
        } else {
            Swal.fire({
                icon: 'error',
                title: 'Error al redirigir',
                text: data.message || 'No se pudo completar la operación.'
            }).then(() => loadLogs());
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
    });
}

function retryLog(logId, btn, fromModal = false) {
    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

    fetch(BASE + 'ajax/forwarding_logs.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'retry', id: logId })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = origHtml;

        if (data.success) {
            Swal.fire({
                icon: 'success',
                title: '¡Despacho exitoso!',
                text: data.message,
                timer: 2500,
                showConfirmButton: false
            }).then(() => {
                if (fromModal) bootstrap.Modal.getInstance(document.getElementById('modalDetail'))?.hide();
                loadLogs();
            });
        } else {
            Swal.fire({
                icon: 'error',
                title: 'Envío fallido',
                html: `<p>${escHtml(data.message || 'Error al despachar')}</p>`
            }).then(() => loadLogs());
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
    });
}

function openRescheduleModal(ids) {
    rescheduleTargetLogIds = ids.map(Number).filter(n => n > 0);
    if (rescheduleTargetLogIds.length === 0) {
        Swal.fire({ icon: 'warning', title: 'Atención', text: 'Selecciona al menos un envío apto para reprogramar.' });
        return;
    }
    document.getElementById('reschedSelectedBadge').textContent = rescheduleTargetLogIds.length;
    document.getElementById('reschedModeNext').checked = true;
    document.getElementById('reschedCustomWrap').style.display = 'none';
    const dtInput = document.getElementById('reschedDatetimeLocal');
    if (dtInput && !dtInput.value) {
        const refLog = allLogs.find(l => Number(l.id) === rescheduleTargetLogIds[0]);
        if (refLog && refLog.scheduled_local_iso) {
            dtInput.value = refLog.scheduled_local_iso;
        }
    }
    new bootstrap.Modal(document.getElementById('modalReschedule')).show();
}

function bulkReschedule() {
    const checkedBoxes = document.querySelectorAll('.log-checkbox:checked');
    const ids = Array.from(checkedBoxes).map(chk => parseInt(chk.value, 10));
    openRescheduleModal(ids);
}

function onReschedModeChange() {
    const isCustom = !!document.getElementById('reschedModeCustom')?.checked;
    document.getElementById('reschedCustomWrap').style.display = isCustom ? 'block' : 'none';
}

function confirmReschedule() {
    const isCustom = !!document.getElementById('reschedModeCustom')?.checked;
    const mode = isCustom ? 'custom' : 'next_cutoff';
    const scheduledLocal = document.getElementById('reschedDatetimeLocal')?.value || '';
    const timezone = document.getElementById('reschedTimezone')?.value || 'America/Costa_Rica';

    if (isCustom && !scheduledLocal) {
        Swal.fire({ icon: 'warning', title: 'Fecha requerida', text: 'Selecciona una fecha y hora válida.' });
        return;
    }

    const btn = document.getElementById('btnConfirmReschedule');
    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Guardando...';

    fetch(BASE + 'ajax/forwarding_logs.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'reschedule',
            ids: rescheduleTargetLogIds,
            mode,
            scheduled_local: scheduledLocal,
            timezone
        })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        if (data.success) {
            bootstrap.Modal.getInstance(document.getElementById('modalReschedule'))?.hide();
            if (data.status) renderSchedulerStatus(data.status);
            Swal.fire({ icon: 'success', title: 'Programación actualizada', text: data.message, timer: 2000, showConfirmButton: false })
                .then(() => loadLogs());
        } else {
            Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo reprogramar.' });
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = origHtml;
        Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
    });
}

function runSchedulerNow() {
    const provider = document.getElementById('filterProvider')?.value || '';
    Swal.fire({
        title: '¿Ejecutar cortes vencidos ahora?',
        text: 'Se procesarán los envíos programados cuya hora de corte ya llegó o ya venció.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#6d28d9',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Sí, ejecutar ahora',
        cancelButtonText: 'Cancelar'
    }).then(result => {
        if (!result.isConfirmed) return;
        const btn = document.getElementById('btnRunSchedulerNow');
        const origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Ejecutando...';

        fetch(BASE + 'ajax/forwarding_logs.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'run_scheduler_now', id_provider: provider ? parseInt(provider, 10) : null })
        })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = origHtml;
            if (data.status) renderSchedulerStatus(data.status);
            Swal.fire({
                icon: data.success ? (data.failed > 0 ? 'warning' : 'success') : 'error',
                title: data.locked ? 'En progreso' : 'Corrida completada',
                text: data.message || 'Finalizado.'
            }).then(() => loadLogs());
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = origHtml;
            Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
        });
    });
}

// Auto-load on page ready
document.addEventListener('DOMContentLoaded', loadLogs);
</script>
