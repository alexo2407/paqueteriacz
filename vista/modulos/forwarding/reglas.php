<?php include("vista/includes/header.php") ?>

<?php
$usaDataTables = true;
require_once __DIR__ . '/../../../modelo/forwarding.php';
require_once __DIR__ . '/../../../modelo/usuario.php';
require_once __DIR__ . '/../../../services/ForwardingScheduleService.php';
$reglas = ForwardingModel::obtenerTodasLasReglas();
$proveedores = ForwardingModel::obtenerProveedores(true);
$dbRulesSched = (new Conexion())->conectar();
$schedulerStatus = ForwardingScheduleService::obtenerResumenEstado($dbRulesSched);
$defaultScheduleCfg = ForwardingScheduleService::getDefaultConfig();
// id_cliente en pedidos referencia usuarios.id
// Cargar usuarios con roles que envían pedidos vía API (Proveedor + Cliente)
$um = new UsuarioModel();
$clientesProveedor = $um->obtenerUsuariosPorRolNombre(ROL_NOMBRE_PROVEEDOR);
$clientesCliente   = $um->obtenerUsuariosPorRolNombre(ROL_NOMBRE_CLIENTE);
// Mergear y deduplicar por ID
$clientesMap = [];
foreach (array_merge($clientesProveedor, $clientesCliente) as $u) {
    $clientesMap[$u['id']] = $u;
}
$clientes = array_values($clientesMap);
usort($clientes, function($a, $b) { return strcasecmp($a['nombre'], $b['nombre']); });
?>

<style>
.fwd-card { border: none; border-radius: 16px; box-shadow: 0 4px 24px rgba(0,0,0,0.08); overflow: hidden; }
.fwd-header { background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%); color: white; padding: 1.75rem 2rem; }
.fwd-header h3 { margin: 0; font-weight: 600; }
.rule-status { font-size: 0.8rem; padding: 0.3em 0.75em; border-radius: 8px; font-weight: 600; }
.rule-status.active { background: #d1fae5; color: #065f46; }
.rule-status.inactive { background: #fee2e2; color: #991b1b; }
.form-switch .form-check-input { width: 3em; height: 1.5em; cursor: pointer; }
.form-switch .form-check-input:checked { background-color: #0B4EA2; border-color: #0B4EA2; }
</style>

<div class="container-fluid py-3">
    <div class="card fwd-card mb-4">
        <div class="fwd-header">
            <div class="row align-items-center">
                <div class="col-md-6 mb-3 mb-md-0">
                    <div class="d-flex align-items-center gap-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-3">
                            <i class="bi bi-diagram-3 fs-3"></i>
                        </div>
                        <div>
                            <h3>Reglas de Forwarding</h3>
                            <p class="mb-0 opacity-75">Asigna clientes a proveedores externos</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="d-flex justify-content-md-end gap-2 mt-3 mt-md-0">
                        <a href="<?= RUTA_URL ?>forwarding" class="btn" style="background:rgba(255,255,255,0.2);color:#fff;border:1px solid rgba(255,255,255,0.4);border-radius:10px;">
                            <i class="bi bi-arrow-left me-1"></i> Dashboard
                        </a>
                        <button class="btn" style="background:#fff;color:#0B4EA2;border:none;border-radius:10px;font-weight:600;" data-bs-toggle="modal" data-bs-target="#modalRule">
                            <i class="bi bi-plus-circle-fill me-1"></i> Nueva Regla
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="card-body p-4">
            <!-- Estado del Programador de Cortes -->
            <div class="alert border-0 shadow-sm mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2"
                 style="background: linear-gradient(135deg, #f5f3ff 0%, #ede9fe 100%); border-left: 4px solid #6d28d9 !important; border-radius: 12px;">
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <div class="rounded-circle d-flex align-items-center justify-content-center text-white flex-shrink-0"
                         style="width:38px;height:38px;background:#6d28d9;">
                        <i class="bi bi-clock-history fs-5"></i>
                    </div>
                    <div class="small">
                        <div class="fw-bold" style="color:#4c1d95;">
                            Programador de Cortes (Envíos Programados)
                            <?php if (!empty($schedulerStatus['worker_alive'])): ?>
                                <span class="badge bg-success ms-1"><i class="bi bi-activity me-1"></i>Worker/Cron activo</span>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark ms-1"><i class="bi bi-exclamation-circle me-1"></i>Sin latido reciente</span>
                            <?php endif; ?>
                        </div>
                        <div class="text-dark">
                            <strong><?= (int)($schedulerStatus['rules_scheduled_count'] ?? 0) ?></strong> regla(s) programada(s) ·
                            <strong><?= (int)($schedulerStatus['total_scheduled'] ?? 0) ?></strong> envío(s) en espera ·
                            <strong><?= (int)($schedulerStatus['due_now'] ?? 0) ?></strong> listo(s) para salir
                            <?php if (!empty($schedulerStatus['next_dispatch_local_label'])): ?>
                                · Próximo corte: <strong style="color:#5b21b6;"><?= htmlspecialchars((string)$schedulerStatus['next_dispatch_local_label']) ?></strong>
                            <?php endif; ?>
                            · Ahora CR: <strong><?= htmlspecialchars((string)($schedulerStatus['cr_now_label'] ?? '')) ?></strong>
                        </div>
                    </div>
                </div>
                <a href="<?= RUTA_URL ?>forwarding/logs?status=scheduled" class="btn btn-sm fw-semibold text-white" style="background:#6d28d9;border-radius:8px;">
                    <i class="bi bi-list-task me-1"></i>Ver cola programada
                </a>
            </div>

            <?php if (empty($proveedores)): ?>
            <div class="alert alert-warning d-flex align-items-center">
                <i class="bi bi-exclamation-triangle-fill me-2 fs-5"></i>
                <div>No hay proveedores activos. <a href="<?= RUTA_URL ?>forwarding/proveedores">Crea uno primero</a>.</div>
            </div>
            <?php endif; ?>

            <div class="table-responsive">
                <table id="tblRules" class="table table-hover" style="width:100%">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Cliente</th>
                            <th>Proveedor Externo</th>
                            <th>Modo de Despacho</th>
                            <th>Configuración por Regla</th>
                            <th>Estado</th>
                            <th class="text-center">Activo</th>
                            <th class="text-end">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($reglas as $r):
                        $cfgOverride = is_string($r['config_override'] ?? null)
                            ? (json_decode($r['config_override'], true) ?? [])
                            : (is_array($r['config_override'] ?? null) ? $r['config_override'] : []);
                        $cfgJsonAttr = htmlspecialchars(json_encode($cfgOverride ?: new stdClass()), ENT_QUOTES, 'UTF-8');

                        $rawModo = $r['modo_envio'] ?? 'auto';
                        $modoEnvio = in_array($rawModo, ['auto', 'manual', 'scheduled'], true) ? $rawModo : 'auto';

                        $schedCfg = ForwardingScheduleService::normalizeConfig($r['schedule_config'] ?? null);
                        $schedJsonAttr = htmlspecialchars(json_encode($schedCfg, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                        $schedSummary = $modoEnvio === 'scheduled' ? ForwardingScheduleService::resumirConfigTexto($schedCfg) : '';
                        $nextCorteRule = $modoEnvio === 'scheduled' ? ForwardingScheduleService::calcularProximoCorte($schedCfg) : null;

                        $modoStyle = match ($modoEnvio) {
                            'manual'    => 'background:#fef3c7;color:#92400e;border-color:#f59e0b;',
                            'scheduled' => 'background:#ede9fe;color:#5b21b6;border-color:#8b5cf6;',
                            default     => 'background:#d1fae5;color:#065f46;border-color:#10b981;',
                        };
                    ?>
                        <tr>
                            <td><span class="badge bg-light text-dark border">#<?= $r['id'] ?></span></td>
                            <td class="fw-bold text-primary"><?= htmlspecialchars($r['cliente_nombre'] ?? 'ID:' . $r['id_cliente']) ?></td>
                            <td>
                                <span class="badge bg-info text-dark">
                                    <i class="bi bi-building me-1"></i><?= htmlspecialchars($r['provider_nombre'] ?? $r['provider_slug'] ?? '-') ?>
                                </span>
                            </td>
                            <td>
                                <select class="form-select form-select-sm select-modo-rule fw-semibold"
                                        data-id="<?= $r['id'] ?>"
                                        style="max-width: 215px; border-radius: 8px; <?= $modoStyle ?>">
                                    <option value="auto" <?= $modoEnvio === 'auto' ? 'selected' : '' ?>>🟢 Automático</option>
                                    <option value="manual" <?= $modoEnvio === 'manual' ? 'selected' : '' ?>>🟡 En Pausa / Cola Manual</option>
                                    <option value="scheduled" <?= $modoEnvio === 'scheduled' ? 'selected' : '' ?>>🕒 Programado (Cortes)</option>
                                </select>
                                <?php if ($modoEnvio === 'scheduled' && $nextCorteRule): ?>
                                    <div class="small mt-1 fw-semibold" style="color:#5b21b6;" id="ruleNextLabel_<?= (int)$r['id'] ?>">
                                        <i class="bi bi-clock me-1"></i>Próx: <?= htmlspecialchars($nextCorteRule['local_label']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <?php if ($modoEnvio === 'scheduled'): ?>
                                        <span class="badge" style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;">
                                            <i class="bi bi-clock-fill me-1"></i><?= htmlspecialchars($schedSummary) ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if (!empty($cfgOverride)): ?>
                                        <?php if (!empty($cfgOverride['service'])): ?>
                                            <span class="badge bg-primary">Service: <?= htmlspecialchars($cfgOverride['service']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($cfgOverride['shipping_method'])): ?>
                                            <span class="badge bg-secondary">Method: <?= htmlspecialchars($cfgOverride['shipping_method']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($cfgOverride['shipper_name'])): ?>
                                            <span class="badge bg-light text-dark border">Shipper: <?= htmlspecialchars($cfgOverride['shipper_name']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($cfgOverride['default_country'])): ?>
                                            <span class="badge bg-light text-dark border">País: <?= htmlspecialchars($cfgOverride['default_country']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($cfgOverride['store_channel'])): ?>
                                            <span class="badge bg-light text-dark border">Canal: <?= htmlspecialchars($cfgOverride['store_channel']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($cfgOverride['carrier_name'])): ?>
                                            <span class="badge bg-light text-dark border">Carrier: <?= htmlspecialchars($cfgOverride['carrier_name']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($cfgOverride['payer'])): ?>
                                            <span class="badge bg-light text-dark border">Payer: <?= htmlspecialchars($cfgOverride['payer']) ?></span>
                                        <?php endif; ?>
                                        <?php if (array_key_exists('enable_cod', $cfgOverride)): ?>
                                            <span class="badge bg-light text-dark border">COD: <?= !empty($cfgOverride['enable_cod']) ? 'Sí' : 'No' ?></span>
                                        <?php endif; ?>
                                        <?php if (array_key_exists('use_pricing_matrix', $cfgOverride)): ?>
                                            <span class="badge bg-light text-dark border">Tarifa: <?= !empty($cfgOverride['use_pricing_matrix']) ? 'Matriz' : 'Legacy' ?></span>
                                        <?php endif; ?>
                                    <?php elseif ($modoEnvio !== 'scheduled'): ?>
                                        <small class="text-muted">Por defecto del proveedor</small>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <span class="rule-status <?= $r['activo'] ? 'active' : 'inactive' ?>">
                                    <?= $r['activo'] ? '● Activa' : '● Inactiva' ?>
                                </span>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch d-flex justify-content-center mb-0">
                                    <input class="form-check-input toggle-rule" type="checkbox"
                                           data-id="<?= $r['id'] ?>"
                                           <?= $r['activo'] ? 'checked' : '' ?>>
                                </div>
                            </td>
                            <td class="text-end">
                                <div class="d-flex justify-content-end gap-1">
                                    <a href="<?= RUTA_URL ?>forwarding/logs?id_cliente=<?= (int)$r['id_cliente'] ?>"
                                       class="btn btn-sm btn-outline-warning"
                                       title="Ver cola de envíos de este cliente"
                                       style="border-radius:8px;width:34px;height:34px;display:flex;align-items:center;justify-content:center;">
                                        <i class="bi bi-list-check"></i>
                                    </a>
                                    <button class="btn btn-sm btn-outline-primary btn-edit-rule"
                                            data-id="<?= $r['id'] ?>"
                                            data-cliente="<?= $r['id_cliente'] ?>"
                                            data-provider="<?= $r['id_provider'] ?>"
                                            data-modo="<?= $modoEnvio ?>"
                                            data-config="<?= $cfgJsonAttr ?>"
                                            data-schedule="<?= $schedJsonAttr ?>"
                                            title="Editar" style="border-radius:8px;width:34px;height:34px;display:flex;align-items:center;justify-content:center;">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    <button class="btn btn-sm btn-outline-danger btn-delete-rule" data-id="<?= $r['id'] ?>"
                                            title="Eliminar" style="border-radius:8px;width:34px;height:34px;display:flex;align-items:center;justify-content:center;">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Modal Nueva Regla -->
<div class="modal fade" id="modalRule" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content" style="border:none;border-radius:16px;">
            <div class="modal-header" style="background:linear-gradient(135deg,#0B4EA2,#061C4C);color:#fff;border-radius:16px 16px 0 0;">
                <h5 class="modal-title"><i class="bi bi-diagram-3 me-2"></i>Nueva Regla de Forwarding</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Cliente</label>
                    <select class="form-select" id="ruleCliente">
                        <option value="">— Seleccionar cliente —</option>
                        <?php foreach ($clientes as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['nombre']) ?> (ID: <?= $c['id'] ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Proveedor Externo</label>
                    <select class="form-select" id="ruleProvider">
                        <option value="">— Seleccionar proveedor —</option>
                        <?php foreach ($proveedores as $p): ?>
                        <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['nombre']) ?> (<?= $p['slug'] ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Modo de Despacho</label>
                    <select class="form-select" id="ruleModoEnvio" onchange="toggleSchedulePanel('rule')">
                        <option value="auto">🟢 Automático — Enviar al proveedor al entrar el pedido</option>
                        <option value="manual">🟡 En Pausa / Cola Manual — Retener en cola para decidir o dividir couriers</option>
                        <option value="scheduled">🕒 Programado (Horarios de Corte) — Liberar automáticamente en lotes</option>
                    </select>
                </div>
                <div class="border rounded p-3 mb-3" id="ruleSchedulePanel" style="display:none;background:#f5f3ff;border-color:#c4b5fd !important;">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <h6 class="fw-bold mb-0" style="font-size:0.88rem;color:#4c1d95;">
                            <i class="bi bi-clock-fill me-1"></i>Horarios de Corte Programados
                        </h6>
                        <div class="btn-group btn-group-sm" role="group">
                            <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size:0.72rem;" onclick="applySchedulePreset('rule','dovexpress_cr')">DovExpress CR</button>
                            <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size:0.72rem;" onclick="applySchedulePreset('rule','lun_vie')">Lun–Vie</button>
                            <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size:0.72rem;" onclick="applySchedulePreset('rule','lun_sab')">Lun–Sáb</button>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold mb-1">Zona horaria</label>
                            <select class="form-select form-select-sm" id="ruleSchedTimezone" onchange="previewSchedule('rule')">
                                <option value="America/Costa_Rica">America/Costa_Rica (CR, UTC-6)</option>
                                <option value="America/Managua">America/Managua (NI, UTC-6)</option>
                                <option value="America/El_Salvador">America/El_Salvador (SV, UTC-6)</option>
                                <option value="America/Guatemala">America/Guatemala (GT, UTC-6)</option>
                                <option value="America/Mexico_City">America/Mexico_City (MX)</option>
                                <option value="UTC">UTC</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="ruleSchedSkipTerminal" checked onchange="previewSchedule('rule')">
                                <label class="form-check-label small" for="ruleSchedSkipTerminal">Omitir pedidos cancelados/cerrados</label>
                            </div>
                        </div>
                    </div>
                    <div class="mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label small fw-semibold mb-0">Horas de corte (salida del lote)</label>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.72rem;" onclick="addCutoffRow('rule', '15:00')">
                                <i class="bi bi-plus-lg"></i> Agregar corte
                            </button>
                        </div>
                        <div id="ruleCutoffRows" class="d-flex flex-wrap gap-2"></div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Días de operación</label>
                        <div class="d-flex flex-wrap gap-2" id="ruleDaysWrap">
                            <?php foreach ([1=>'Lun',2=>'Mar',3=>'Mié',4=>'Jue',5=>'Vie',6=>'Sáb',7=>'Dom'] as $dNum => $dLbl): ?>
                            <div class="form-check form-check-inline m-0">
                                <input class="form-check-input rule-sched-day" type="checkbox" id="ruleDay_<?= $dNum ?>" value="<?= $dNum ?>" onchange="onScheduleDaysChange('rule')">
                                <label class="form-check-label small" for="ruleDay_<?= $dNum ?>"><?= $dLbl ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="mb-2 p-2 bg-white rounded border" id="ruleSatBox">
                        <div class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" id="ruleSchedSatSpecial" onchange="toggleSatSpecial('rule')">
                            <label class="form-check-label small fw-semibold" for="ruleSchedSatSpecial">Sábado con horario especial (ej. solo 07:30)</label>
                        </div>
                        <div id="ruleSatCutoffsWrap" style="display:none;">
                            <div class="d-flex flex-wrap gap-2 align-items-center" id="ruleSatCutoffRows"></div>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 mt-1" style="font-size:0.7rem;" onclick="addSatCutoffRow('rule', '07:30')">
                                <i class="bi bi-plus-lg"></i> Corte sábado
                            </button>
                        </div>
                    </div>
                    <div class="p-2 rounded bg-white border small" id="ruleSchedPreviewBox" style="border-color:#c4b5fd !important;">
                        <div class="text-muted"><i class="bi bi-eye me-1"></i>Calculando próximos cortes...</div>
                    </div>
                </div>
                <div class="border rounded p-3 mb-3 bg-light">
                    <h6 class="fw-bold mb-2" style="font-size:0.88rem;"><i class="bi bi-sliders me-1"></i>Sobrescribir Configuración por Regla (Opcional)</h6>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label small mb-1">shipping_method / service (ej: SALNDW00)</label>
                            <input type="text" class="form-control form-control-sm" id="ruleShippingMethod" placeholder="Herencia del proveedor">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">País destino (ISO-2)</label>
                            <input type="text" class="form-control form-control-sm" id="ruleDefaultCountry" placeholder="Ej: SV, CR, GT">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">Tienda / Canal / Remitente (shipper_name)</label>
                            <input type="text" class="form-control form-control-sm" id="ruleStoreChannel" placeholder="Opcional">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">Transportista (carrier_name)</label>
                            <input type="text" class="form-control form-control-sm" id="ruleCarrierName" placeholder="Opcional">
                        </div>
                    </div>
                </div>
                <div class="alert alert-info mb-0">
                    <i class="bi bi-info-circle me-1"></i>
                    Puedes alternar entre modo <strong>Automático</strong>, <strong>En Pausa / Cola Manual</strong> y <strong>Programado (Cortes)</strong> en cualquier momento sin que el cliente lo perciba.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="saveRule()">
                    <i class="bi bi-check-lg me-1"></i>Crear Regla
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Editar Regla -->
<div class="modal fade" id="modalEditRule" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content" style="border:none;border-radius:16px;">
            <div class="modal-header" style="background:linear-gradient(135deg,#0B4EA2,#061C4C);color:#fff;border-radius:16px 16px 0 0;">
                <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Editar Regla de Forwarding</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="editRuleId">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Cliente</label>
                    <select class="form-select" id="editRuleCliente">
                        <option value="">— Seleccionar cliente —</option>
                        <?php foreach ($clientes as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['nombre']) ?> (ID: <?= $c['id'] ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Proveedor Externo</label>
                    <select class="form-select" id="editRuleProvider">
                        <option value="">— Seleccionar proveedor —</option>
                        <?php foreach ($proveedores as $p): ?>
                        <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['nombre']) ?> (<?= $p['slug'] ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Modo de Despacho</label>
                    <select class="form-select" id="editRuleModoEnvio" onchange="toggleSchedulePanel('editRule')">
                        <option value="auto">🟢 Automático — Enviar al proveedor al entrar el pedido</option>
                        <option value="manual">🟡 En Pausa / Cola Manual — Retener en cola para decidir o dividir couriers</option>
                        <option value="scheduled">🕒 Programado (Horarios de Corte) — Liberar automáticamente en lotes</option>
                    </select>
                </div>
                <div class="border rounded p-3 mb-3" id="editRuleSchedulePanel" style="display:none;background:#f5f3ff;border-color:#c4b5fd !important;">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <h6 class="fw-bold mb-0" style="font-size:0.88rem;color:#4c1d95;">
                            <i class="bi bi-clock-fill me-1"></i>Horarios de Corte Programados
                        </h6>
                        <div class="btn-group btn-group-sm" role="group">
                            <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size:0.72rem;" onclick="applySchedulePreset('editRule','dovexpress_cr')">DovExpress CR</button>
                            <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size:0.72rem;" onclick="applySchedulePreset('editRule','lun_vie')">Lun–Vie</button>
                            <button type="button" class="btn btn-outline-primary py-0 px-2" style="font-size:0.72rem;" onclick="applySchedulePreset('editRule','lun_sab')">Lun–Sáb</button>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold mb-1">Zona horaria</label>
                            <select class="form-select form-select-sm" id="editRuleSchedTimezone" onchange="previewSchedule('editRule')">
                                <option value="America/Costa_Rica">America/Costa_Rica (CR, UTC-6)</option>
                                <option value="America/Managua">America/Managua (NI, UTC-6)</option>
                                <option value="America/El_Salvador">America/El_Salvador (SV, UTC-6)</option>
                                <option value="America/Guatemala">America/Guatemala (GT, UTC-6)</option>
                                <option value="America/Mexico_City">America/Mexico_City (MX)</option>
                                <option value="UTC">UTC</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="editRuleSchedSkipTerminal" checked onchange="previewSchedule('editRule')">
                                <label class="form-check-label small" for="editRuleSchedSkipTerminal">Omitir pedidos cancelados/cerrados</label>
                            </div>
                        </div>
                    </div>
                    <div class="mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label small fw-semibold mb-0">Horas de corte (salida del lote)</label>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.72rem;" onclick="addCutoffRow('editRule', '15:00')">
                                <i class="bi bi-plus-lg"></i> Agregar corte
                            </button>
                        </div>
                        <div id="editRuleCutoffRows" class="d-flex flex-wrap gap-2"></div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold mb-1">Días de operación</label>
                        <div class="d-flex flex-wrap gap-2" id="editRuleDaysWrap">
                            <?php foreach ([1=>'Lun',2=>'Mar',3=>'Mié',4=>'Jue',5=>'Vie',6=>'Sáb',7=>'Dom'] as $dNum => $dLbl): ?>
                            <div class="form-check form-check-inline m-0">
                                <input class="form-check-input editRule-sched-day" type="checkbox" id="editRuleDay_<?= $dNum ?>" value="<?= $dNum ?>" onchange="onScheduleDaysChange('editRule')">
                                <label class="form-check-label small" for="editRuleDay_<?= $dNum ?>"><?= $dLbl ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="mb-2 p-2 bg-white rounded border" id="editRuleSatBox">
                        <div class="form-check form-switch mb-1">
                            <input class="form-check-input" type="checkbox" id="editRuleSchedSatSpecial" onchange="toggleSatSpecial('editRule')">
                            <label class="form-check-label small fw-semibold" for="editRuleSchedSatSpecial">Sábado con horario especial (ej. solo 07:30)</label>
                        </div>
                        <div id="editRuleSatCutoffsWrap" style="display:none;">
                            <div class="d-flex flex-wrap gap-2 align-items-center" id="editRuleSatCutoffRows"></div>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 mt-1" style="font-size:0.7rem;" onclick="addSatCutoffRow('editRule', '07:30')">
                                <i class="bi bi-plus-lg"></i> Corte sábado
                            </button>
                        </div>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="editRuleRecalcularPendientes">
                        <label class="form-check-label small fw-semibold" for="editRuleRecalcularPendientes">
                            Recalcular hora de salida de pedidos que ya están programados en esta regla
                        </label>
                    </div>
                    <div class="p-2 rounded bg-white border small" id="editRuleSchedPreviewBox" style="border-color:#c4b5fd !important;">
                        <div class="text-muted"><i class="bi bi-eye me-1"></i>Calculando próximos cortes...</div>
                    </div>
                </div>
                <div class="border rounded p-3 mb-3 bg-light">
                    <h6 class="fw-bold mb-2" style="font-size:0.88rem;"><i class="bi bi-sliders me-1"></i>Sobrescribir Configuración por Regla (Opcional)</h6>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label small mb-1">shipping_method / service (ej: SALNDW00)</label>
                            <input type="text" class="form-control form-control-sm" id="editRuleShippingMethod" placeholder="Herencia del proveedor">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">País destino (ISO-2)</label>
                            <input type="text" class="form-control form-control-sm" id="editRuleDefaultCountry" placeholder="Ej: SV, CR, GT">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">Tienda / Canal / Remitente (shipper_name)</label>
                            <input type="text" class="form-control form-control-sm" id="editRuleStoreChannel" placeholder="Opcional">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small mb-1">Transportista (carrier_name)</label>
                            <input type="text" class="form-control form-control-sm" id="editRuleCarrierName" placeholder="Opcional">
                        </div>
                    </div>
                </div>
                <div class="alert alert-warning mb-0">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    Cambiar el proveedor o el modo afectará los pedidos futuros de este cliente sin que el cliente lo perciba.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-primary" onclick="saveEditRule()">
                    <i class="bi bi-check-lg me-1"></i>Guardar cambios
                </button>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php") ?>

<script>
const BASE = '<?= RUTA_URL ?>';
const DEFAULT_SCHEDULE = <?= json_encode($defaultScheduleCfg, JSON_UNESCAPED_UNICODE) ?>;
let currentEditConfigOverrideBase = {};

function escRuleHtml(s) {
    const d = document.createElement('div');
    d.textContent = s == null ? '' : String(s);
    return d.innerHTML;
}

function collectRuleConfigOverride(prefix, baseObj = null) {
    const cfg = baseObj && typeof baseObj === 'object' ? Object.assign({}, baseObj) : {};
    const sm = document.getElementById(prefix + 'ShippingMethod')?.value?.trim();
    const dc = document.getElementById(prefix + 'DefaultCountry')?.value?.trim();
    const sc = document.getElementById(prefix + 'StoreChannel')?.value?.trim();
    const cn = document.getElementById(prefix + 'CarrierName')?.value?.trim();

    if (sm) cfg.shipping_method = sm; else delete cfg.shipping_method;
    if (dc) cfg.default_country = dc; else delete cfg.default_country;
    if (sc) cfg.store_channel = sc; else delete cfg.store_channel;
    if (cn) cfg.carrier_name = cn; else delete cfg.carrier_name;

    return Object.keys(cfg).length > 0 ? cfg : null;
}

function toggleSchedulePanel(prefix) {
    const modo = document.getElementById(prefix + 'ModoEnvio')?.value || 'auto';
    const panel = document.getElementById(prefix + 'SchedulePanel');
    if (panel) {
        panel.style.display = (modo === 'scheduled') ? 'block' : 'none';
        if (modo === 'scheduled') {
            previewSchedule(prefix);
        }
    }
}

function addCutoffRow(prefix, val = '07:30') {
    const wrap = document.getElementById(prefix + 'CutoffRows');
    if (!wrap) return;
    const item = document.createElement('div');
    item.className = 'input-group input-group-sm';
    item.style.width = '135px';
    item.innerHTML = `<input type="time" class="form-control ${prefix}-cutoff-input" value="${escRuleHtml(val)}" onchange="previewSchedule('${prefix}')">
                      <button type="button" class="btn btn-outline-danger" onclick="removeCutoffRow(this, '${prefix}')" title="Quitar corte"><i class="bi bi-x"></i></button>`;
    wrap.appendChild(item);
    previewSchedule(prefix);
}

function removeCutoffRow(btn, prefix) {
    const wrap = document.getElementById(prefix + 'CutoffRows');
    if (wrap && wrap.children.length <= 1) {
        Swal.fire({ toast: true, position: 'top-end', icon: 'warning', title: 'Debe haber al menos un horario de corte', showConfirmButton: false, timer: 1800 });
        return;
    }
    btn.closest('.input-group')?.remove();
    previewSchedule(prefix);
}

function addSatCutoffRow(prefix, val = '07:30') {
    const wrap = document.getElementById(prefix + 'SatCutoffRows');
    if (!wrap) return;
    const item = document.createElement('div');
    item.className = 'input-group input-group-sm';
    item.style.width = '135px';
    item.innerHTML = `<input type="time" class="form-control ${prefix}-sat-cutoff-input" value="${escRuleHtml(val)}" onchange="previewSchedule('${prefix}')">
                      <button type="button" class="btn btn-outline-danger" onclick="this.closest('.input-group').remove(); previewSchedule('${prefix}');" title="Quitar"><i class="bi bi-x"></i></button>`;
    wrap.appendChild(item);
    previewSchedule(prefix);
}

function onScheduleDaysChange(prefix) {
    const satChk = document.getElementById(prefix + 'Day_6');
    const satBox = document.getElementById(prefix + 'SatBox');
    if (satBox && satChk) {
        satBox.style.display = satChk.checked ? 'block' : 'none';
    }
    previewSchedule(prefix);
}

function toggleSatSpecial(prefix) {
    const chk = document.getElementById(prefix + 'SchedSatSpecial');
    const wrap = document.getElementById(prefix + 'SatCutoffsWrap');
    if (wrap && chk) {
        wrap.style.display = chk.checked ? 'block' : 'none';
        if (chk.checked && document.getElementById(prefix + 'SatCutoffRows')?.children.length === 0) {
            addSatCutoffRow(prefix, '07:30');
        }
    }
    previewSchedule(prefix);
}

function populateScheduleForm(prefix, cfg) {
    const eff = Object.assign({}, DEFAULT_SCHEDULE, cfg || {});
    const tzEl = document.getElementById(prefix + 'SchedTimezone');
    if (tzEl) tzEl.value = eff.timezone || 'America/Costa_Rica';
    const skipEl = document.getElementById(prefix + 'SchedSkipTerminal');
    if (skipEl) skipEl.checked = eff.skip_terminal_states !== false;

    const cutWrap = document.getElementById(prefix + 'CutoffRows');
    if (cutWrap) {
        cutWrap.innerHTML = '';
        const list = (Array.isArray(eff.cutoffs) && eff.cutoffs.length > 0) ? eff.cutoffs : ['07:30', '15:00'];
        list.forEach(t => {
            const item = document.createElement('div');
            item.className = 'input-group input-group-sm';
            item.style.width = '135px';
            item.innerHTML = `<input type="time" class="form-control ${prefix}-cutoff-input" value="${escRuleHtml(t)}" onchange="previewSchedule('${prefix}')">
                              <button type="button" class="btn btn-outline-danger" onclick="removeCutoffRow(this, '${prefix}')" title="Quitar corte"><i class="bi bi-x"></i></button>`;
            cutWrap.appendChild(item);
        });
    }

    const days = Array.isArray(eff.days_of_week) ? eff.days_of_week.map(Number) : [1,2,3,4,5,6];
    for (let d = 1; d <= 7; d++) {
        const cb = document.getElementById(prefix + 'Day_' + d);
        if (cb) cb.checked = days.includes(d);
    }

    const satBox = document.getElementById(prefix + 'SatBox');
    if (satBox) satBox.style.display = days.includes(6) ? 'block' : 'none';

    const satList = Array.isArray(eff.saturday_cutoffs) ? eff.saturday_cutoffs : [];
    const satSpecialChk = document.getElementById(prefix + 'SchedSatSpecial');
    const satWrap = document.getElementById(prefix + 'SatCutoffsWrap');
    const satRows = document.getElementById(prefix + 'SatCutoffRows');
    if (satRows) satRows.innerHTML = '';
    if (satSpecialChk && satWrap) {
        const useSatSpecial = satList.length > 0;
        satSpecialChk.checked = useSatSpecial;
        satWrap.style.display = useSatSpecial ? 'block' : 'none';
        if (useSatSpecial && satRows) {
            satList.forEach(t => {
                const item = document.createElement('div');
                item.className = 'input-group input-group-sm';
                item.style.width = '135px';
                item.innerHTML = `<input type="time" class="form-control ${prefix}-sat-cutoff-input" value="${escRuleHtml(t)}" onchange="previewSchedule('${prefix}')">
                                  <button type="button" class="btn btn-outline-danger" onclick="this.closest('.input-group').remove(); previewSchedule('${prefix}');" title="Quitar"><i class="bi bi-x"></i></button>`;
                satRows.appendChild(item);
            });
        }
    }
}

function collectScheduleConfig(prefix) {
    const timezone = document.getElementById(prefix + 'SchedTimezone')?.value || 'America/Costa_Rica';
    const skipTerminal = !!document.getElementById(prefix + 'SchedSkipTerminal')?.checked;
    const cutoffs = Array.from(document.querySelectorAll('.' + prefix + '-cutoff-input'))
        .map(el => el.value.trim())
        .filter(Boolean);
    const days = Array.from(document.querySelectorAll('.' + prefix + '-sched-day:checked'))
        .map(el => parseInt(el.value, 10))
        .filter(n => n >= 1 && n <= 7);
    const useSatSpecial = !!document.getElementById(prefix + 'SchedSatSpecial')?.checked;
    const satCutoffs = (days.includes(6) && useSatSpecial)
        ? Array.from(document.querySelectorAll('.' + prefix + '-sat-cutoff-input')).map(el => el.value.trim()).filter(Boolean)
        : [];

    return {
        timezone,
        cutoffs: cutoffs.length ? cutoffs : ['07:30', '15:00'],
        days_of_week: days.length ? days : [1, 2, 3, 4, 5, 6],
        saturday_cutoffs: satCutoffs,
        skip_terminal_states: skipTerminal,
    };
}

function applySchedulePreset(prefix, preset) {
    if (preset === 'dovexpress_cr') {
        populateScheduleForm(prefix, { timezone: 'America/Costa_Rica', cutoffs: ['07:30', '15:00'], days_of_week: [1,2,3,4,5,6], saturday_cutoffs: ['07:30'], skip_terminal_states: true });
    } else if (preset === 'lun_vie') {
        populateScheduleForm(prefix, { timezone: 'America/Costa_Rica', cutoffs: ['07:30', '15:00'], days_of_week: [1,2,3,4,5], saturday_cutoffs: [], skip_terminal_states: true });
    } else if (preset === 'lun_sab') {
        populateScheduleForm(prefix, { timezone: 'America/Costa_Rica', cutoffs: ['07:30', '15:00'], days_of_week: [1,2,3,4,5,6], saturday_cutoffs: [], skip_terminal_states: true });
    }
    previewSchedule(prefix);
}

function previewSchedule(prefix) {
    const box = document.getElementById(prefix + 'SchedPreviewBox');
    if (!box) return;
    const modo = document.getElementById(prefix + 'ModoEnvio')?.value || 'auto';
    if (modo !== 'scheduled') return;

    const cfg = collectScheduleConfig(prefix);
    fetch(BASE + 'ajax/forwarding_rules.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ action: 'preview_schedule', schedule_config: cfg })
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            box.innerHTML = `<div class="text-danger">${escRuleHtml(data.message || 'Error al calcular cortes')}</div>`;
            return;
        }
        const itemsHtml = (data.next_cutoffs || []).map((c, idx) =>
            `<span class="badge ${idx === 0 ? 'text-white' : 'bg-light text-dark border'}" ${idx === 0 ? 'style="background:#6d28d9;"' : ''}>${escRuleHtml(c.local_label)}</span>`
        ).join(' ');
        box.innerHTML = `
            <div class="d-flex justify-content-between flex-wrap gap-1 mb-1">
                <span class="fw-semibold" style="color:#4c1d95;"><i class="bi bi-calendar-check me-1"></i>Próximos 4 cortes calculados</span>
                <span class="text-muted">Ahora: ${escRuleHtml(data.now_local_label || '')}</span>
            </div>
            <div class="d-flex flex-wrap gap-1">${itemsHtml}</div>
            <div class="text-muted mt-1" style="font-size:0.72rem;">Resumen: ${escRuleHtml(data.summary || '')}</div>
        `;
    })
    .catch(err => {
        box.innerHTML = `<div class="text-danger">Error de red: ${escRuleHtml(err.message)}</div>`;
    });
}

function saveRule() {
    const idCliente = document.getElementById('ruleCliente').value;
    const idProvider = document.getElementById('ruleProvider').value;
    const modoEnvio = document.getElementById('ruleModoEnvio')?.value || 'auto';
    if (!idCliente || !idProvider) {
        Swal.fire({ icon: 'warning', title: 'Campos requeridos', text: 'Selecciona un cliente y un proveedor.' });
        return;
    }
    const configOverride = collectRuleConfigOverride('rule');
    const scheduleConfig = modoEnvio === 'scheduled' ? collectScheduleConfig('rule') : null;
    fetch(BASE + 'ajax/forwarding_rules.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        credentials: 'same-origin',
        body: JSON.stringify({
            action: 'crear',
            id_cliente: idCliente,
            id_provider: idProvider,
            modo_envio: modoEnvio,
            config_override: configOverride,
            schedule_config: scheduleConfig
        })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({ icon: 'success', title: '¡Regla creada!', text: 'La regla de forwarding fue creada correctamente.', timer: 1500, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire({ icon: 'error', title: 'Error al crear regla', text: data.message || 'No se pudo crear la regla.' });
        }
    })
    .catch(err => Swal.fire({ icon: 'error', title: 'Error de conexión', text: err.message }));
}

// Inicializar modal Nueva Regla con valores por defecto
document.getElementById('modalRule')?.addEventListener('show.bs.modal', function() {
    populateScheduleForm('rule', DEFAULT_SCHEDULE);
    toggleSchedulePanel('rule');
});

// Edit handler
document.querySelectorAll('.btn-edit-rule').forEach(btn => {
    btn.addEventListener('click', function() {
        document.getElementById('editRuleId').value       = this.dataset.id;
        document.getElementById('editRuleCliente').value  = this.dataset.cliente;
        document.getElementById('editRuleProvider').value = this.dataset.provider;
        if (document.getElementById('editRuleModoEnvio')) {
            document.getElementById('editRuleModoEnvio').value = this.dataset.modo || 'auto';
        }
        let cfg = {};
        try { cfg = JSON.parse(this.dataset.config || '{}'); } catch (e) {}
        currentEditConfigOverrideBase = (cfg && typeof cfg === 'object') ? cfg : {};

        document.getElementById('editRuleShippingMethod').value = cfg.shipping_method || '';
        document.getElementById('editRuleDefaultCountry').value = cfg.default_country || '';
        document.getElementById('editRuleStoreChannel').value   = cfg.store_channel || '';
        document.getElementById('editRuleCarrierName').value    = cfg.carrier_name || '';

        let schedCfg = DEFAULT_SCHEDULE;
        try { schedCfg = JSON.parse(this.dataset.schedule || '{}'); } catch (e) {}
        populateScheduleForm('editRule', schedCfg);
        document.getElementById('editRuleRecalcularPendientes').checked = false;
        toggleSchedulePanel('editRule');

        new bootstrap.Modal(document.getElementById('modalEditRule')).show();
    });
});

function saveEditRule() {
    const id         = document.getElementById('editRuleId').value;
    const idCliente  = document.getElementById('editRuleCliente').value;
    const idProvider = document.getElementById('editRuleProvider').value;
    const modoEnvio  = document.getElementById('editRuleModoEnvio')?.value || 'auto';
    if (!idCliente || !idProvider) {
        Swal.fire({ icon: 'warning', title: 'Campos requeridos', text: 'Selecciona un cliente y un proveedor.' });
        return;
    }
    const configOverride = collectRuleConfigOverride('editRule', currentEditConfigOverrideBase);
    const payload = {
        action: 'actualizar',
        id,
        id_cliente: idCliente,
        id_provider: idProvider,
        modo_envio: modoEnvio,
        config_override: configOverride
    };
    if (modoEnvio === 'scheduled') {
        payload.schedule_config = collectScheduleConfig('editRule');
        payload.recalcular_pendientes = !!document.getElementById('editRuleRecalcularPendientes')?.checked;
    }

    fetch(BASE + 'ajax/forwarding_rules.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        credentials: 'same-origin',
        body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({ icon: 'success', title: '¡Regla actualizada!', text: data.message || '', timer: 1600, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo actualizar la regla.' });
        }
    })
    .catch(err => Swal.fire({ icon: 'error', title: 'Error de conexión', text: err.message }));
}

// Selector rápido de Modo (Automático vs En Pausa / Cola Manual vs Programado)
document.querySelectorAll('.select-modo-rule').forEach(sel => {
    sel.addEventListener('change', function() {
        const self = this;
        const nuevoModo = self.value;
        fetch(BASE + 'ajax/forwarding_rules.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            credentials: 'same-origin',
            body: JSON.stringify({ action: 'cambiar_modo', id: self.dataset.id, modo_envio: nuevoModo })
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                if (nuevoModo === 'manual') {
                    self.style.background = '#fef3c7';
                    self.style.color = '#92400e';
                    self.style.borderColor = '#f59e0b';
                } else if (nuevoModo === 'scheduled') {
                    self.style.background = '#ede9fe';
                    self.style.color = '#5b21b6';
                    self.style.borderColor = '#8b5cf6';
                } else {
                    self.style.background = '#d1fae5';
                    self.style.color = '#065f46';
                    self.style.borderColor = '#10b981';
                }
                const titleMsg = nuevoModo === 'manual'
                    ? 'Modo Pausa / Cola Manual activado'
                    : (nuevoModo === 'scheduled'
                        ? ('Modo Programado activado' + (data.next_cutoff_label ? ' · Próx: ' + data.next_cutoff_label : ''))
                        : 'Modo Automático activado');
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: titleMsg,
                    showConfirmButton: false,
                    timer: 2400
                }).then(() => {
                    if (nuevoModo === 'scheduled') location.reload();
                });
            } else {
                Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo cambiar el modo.' });
            }
        })
        .catch(err => Swal.fire({ icon: 'error', title: 'Error de conexión', text: err.message }));
    });
});

// Toggle switch handler
document.querySelectorAll('.toggle-rule').forEach(sw => {
    sw.addEventListener('change', function() {
        const self = this;
        fetch(BASE + 'ajax/forwarding_rules.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            credentials: 'same-origin',
            body: JSON.stringify({ action: 'toggle', id: this.dataset.id, activo: this.checked ? 1 : 0 })
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                self.checked = !self.checked;
                Swal.fire({ icon: 'error', title: 'Error', text: 'No se pudo cambiar el estado de la regla.' });
            }
        })
        .catch(() => { self.checked = !self.checked; });
    });
});

// Delete handler
document.querySelectorAll('.btn-delete-rule').forEach(btn => {
    btn.addEventListener('click', function() {
        const id = this.dataset.id;
        Swal.fire({
            title: '¿Eliminar esta regla?',
            text: 'Los pedidos futuros de este cliente ya no serán reenviados. Esta acción no se puede deshacer.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d',
            confirmButtonText: 'Sí, eliminar',
            cancelButtonText: 'Cancelar'
        }).then(result => {
            if (!result.isConfirmed) return;
            fetch(BASE + 'ajax/forwarding_rules.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                credentials: 'same-origin',
                body: JSON.stringify({ action: 'eliminar', id })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({ icon: 'success', title: 'Eliminada', text: 'La regla fue eliminada.', timer: 1200, showConfirmButton: false })
                        .then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo eliminar.' });
                }
            })
            .catch(err => Swal.fire({ icon: 'error', title: 'Error de conexión', text: err.message }));
        });
    });
});

$(document).ready(function() {
    if ($('#tblRules').length) {
        $('#tblRules').DataTable({
            responsive: true,
            language: { url: '//cdn.jsdelivr.net/npm/datatables.net-plugins@1.13.7/i18n/es-ES.json' },
            pageLength: 25,
            order: [[0, 'desc']]
        });
    }
});
</script>
