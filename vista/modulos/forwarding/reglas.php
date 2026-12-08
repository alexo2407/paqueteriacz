<?php include("vista/includes/header.php") ?>

<?php
$usaDataTables = true;
require_once __DIR__ . '/../../../modelo/forwarding.php';
require_once __DIR__ . '/../../../modelo/usuario.php';
$reglas = ForwardingModel::obtenerTodasLasReglas();
$proveedores = ForwardingModel::obtenerProveedores(true);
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
                        $modoEnvio = ($r['modo_envio'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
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
                                        style="max-width: 195px; border-radius: 8px; <?= $modoEnvio === 'manual' ? 'background:#fef3c7;color:#92400e;border-color:#f59e0b;' : 'background:#d1fae5;color:#065f46;border-color:#10b981;' ?>">
                                    <option value="auto" <?= $modoEnvio === 'auto' ? 'selected' : '' ?>>🟢 Automático</option>
                                    <option value="manual" <?= $modoEnvio === 'manual' ? 'selected' : '' ?>>🟡 En Pausa / Cola Manual</option>
                                </select>
                            </td>
                            <td>
                                <?php if (!empty($cfgOverride)): ?>
                                    <div class="d-flex flex-wrap gap-1">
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
                                    </div>
                                <?php else: ?>
                                    <small class="text-muted">Por defecto del proveedor</small>
                                <?php endif; ?>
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
                    <select class="form-select" id="ruleModoEnvio">
                        <option value="auto">🟢 Automático — Enviar al proveedor al entrar el pedido</option>
                        <option value="manual">🟡 En Pausa / Cola Manual — Retener en cola para decidir o dividir couriers</option>
                    </select>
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
                    Puedes alternar entre modo <strong>Automático</strong> y <strong>En Pausa / Cola Manual</strong> en cualquier momento sin que el cliente lo perciba.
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
    <div class="modal-dialog">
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
                    <select class="form-select" id="editRuleModoEnvio">
                        <option value="auto">🟢 Automático — Enviar al proveedor al entrar el pedido</option>
                        <option value="manual">🟡 En Pausa / Cola Manual — Retener en cola para decidir o dividir couriers</option>
                    </select>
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

function collectRuleConfigOverride(prefix) {
    const cfg = {};
    const sm = document.getElementById(prefix + 'ShippingMethod')?.value?.trim();
    const dc = document.getElementById(prefix + 'DefaultCountry')?.value?.trim();
    const sc = document.getElementById(prefix + 'StoreChannel')?.value?.trim();
    const cn = document.getElementById(prefix + 'CarrierName')?.value?.trim();
    if (sm) cfg.shipping_method = sm;
    if (dc) cfg.default_country = dc;
    if (sc) cfg.store_channel = sc;
    if (cn) cfg.carrier_name = cn;
    return Object.keys(cfg).length > 0 ? cfg : null;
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
    fetch(BASE + 'ajax/forwarding_rules.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        credentials: 'same-origin',
        body: JSON.stringify({ action: 'crear', id_cliente: idCliente, id_provider: idProvider, modo_envio: modoEnvio, config_override: configOverride })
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
        document.getElementById('editRuleShippingMethod').value = cfg.shipping_method || '';
        document.getElementById('editRuleDefaultCountry').value = cfg.default_country || '';
        document.getElementById('editRuleStoreChannel').value   = cfg.store_channel || '';
        document.getElementById('editRuleCarrierName').value    = cfg.carrier_name || '';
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
    const configOverride = collectRuleConfigOverride('editRule');
    fetch(BASE + 'ajax/forwarding_rules.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        credentials: 'same-origin',
        body: JSON.stringify({ action: 'actualizar', id, id_cliente: idCliente, id_provider: idProvider, modo_envio: modoEnvio, config_override: configOverride })
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            Swal.fire({ icon: 'success', title: '¡Regla actualizada!', timer: 1400, showConfirmButton: false })
                .then(() => location.reload());
        } else {
            Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo actualizar la regla.' });
        }
    })
    .catch(err => Swal.fire({ icon: 'error', title: 'Error de conexión', text: err.message }));
}

// Selector rápido de Modo (Automático vs En Pausa / Cola Manual)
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
                } else {
                    self.style.background = '#d1fae5';
                    self.style.color = '#065f46';
                    self.style.borderColor = '#10b981';
                }
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: nuevoModo === 'manual' ? 'Modo Pausa / Cola Manual activado' : 'Modo Automático activado',
                    showConfirmButton: false,
                    timer: 2000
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
