<?php include("vista/includes/header.php"); ?>

<?php
$params = isset($parametros) ? $parametros : [];
$idUsuario = isset($params[0]) ? (int) $params[0] : 0;

$usuarioCtrl = new UsuariosController();
$usuario = $idUsuario > 0 ? $usuarioCtrl->verUsuario($idUsuario) : null;
$rolesDisponibles = UsuariosController::obtenerRolesDisponibles();

// Obtener roles actuales del usuario (multi-rol)
require_once __DIR__ . '/../../../modelo/usuario.php';
$um = new UsuarioModel();
$rolesUsuario = $idUsuario > 0 ? $um->obtenerRolesDeUsuario($idUsuario) : ['ids' => [], 'nombres' => []];
$rolesUsuarioIds = $rolesUsuario['ids'] ?? [];

// Cargar países para el select
require_once __DIR__ . '/../../../controlador/pais.php';
$paisesCtrl = new PaisesController();
$paises = $paisesCtrl->listar();

// Cargar proveedores activos y proveedores autorizados actuales del usuario
require_once __DIR__ . '/../../../modelo/pedido.php';
$todosProveedores = PedidosModel::obtenerProveedores();
$proveedoresPermitidosIds = $idUsuario > 0 ? $um->obtenerProveedoresPermitidosDeUsuario($idUsuario) : [];

// Colores e iconos para los roles
$roleColors = [
    'Administrador' => 'danger',
    'Proveedor' => 'primary',
    'Repartidor' => 'success',
    'Usuario' => 'secondary'
];
$roleIcons = [
    'Administrador' => 'shield-lock',
    'Proveedor' => 'building',
    'Repartidor' => 'truck',
    'Usuario' => 'person'
];

// Generar iniciales y color del avatar
$nombre = $usuario['nombre'] ?? 'U';
$partes = explode(' ', $nombre);
$iniciales = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$colors = ['#0B4EA2', '#061C4C', '#FF8A00', '#FF8A00', '#0B4EA2', '#0B4EA2', '#43e97b', '#38f9d7', '#FF8A00', '#FF8A00'];
$colorIndex = crc32($nombre) % count($colors);
$avatarColor = $colors[$colorIndex];

// Fecha de registro
$fechaRegistro = isset($usuario['created_at']) ? date('d/m/Y H:i', strtotime($usuario['created_at'])) : '—';
?>

<style>
.edit-user-card {
    border: none;
    border-radius: 16px;
    box-shadow: 0 4px 24px rgba(0,0,0,0.08);
    overflow: hidden;
}
.edit-user-header {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    color: white;
    padding: 2rem;
}
.user-avatar-lg {
    width: 80px;
    height: 80px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 1.75rem;
    color: white;
    border: 4px solid rgba(255,255,255,0.3);
}
.user-header-info h3 {
    margin: 0 0 5px 0;
    font-weight: 600;
}
.user-header-info p {
    margin: 0;
    opacity: 0.85;
}
.user-meta {
    display: flex;
    gap: 1.5rem;
    margin-top: 0.75rem;
}
.user-meta-item {
    font-size: 0.85rem;
    opacity: 0.9;
}
.user-meta-item i {
    margin-right: 5px;
}
.form-section {
    background: #f8f9fa;
    border-radius: 12px;
    padding: 1.25rem;
    margin-bottom: 1.5rem;
}
.form-section-title {
    font-weight: 600;
    color: #061C4C;
    margin-bottom: 1rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.form-section-title i {
    color: #0B4EA2;
}
.input-icon-wrapper {
    position: relative;
}
.input-icon-wrapper .input-icon {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: #6c757d;
    z-index: 4;
}
.input-icon-wrapper input {
    padding-left: 40px;
}
.role-card {
    border: 2px solid #e9ecef;
    border-radius: 12px;
    padding: 1rem;
    cursor: pointer;
    transition: all 0.2s ease;
    background: white;
}
.role-card:hover {
    border-color: #0B4EA2;
    background: #f8f9ff;
}
.role-card.selected {
    border-color: #0B4EA2;
    background: #f0f3ff;
}
.role-card .role-icon {
    width: 40px;
    height: 40px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 0.5rem;
}
.role-card .role-name {
    font-weight: 600;
    margin-bottom: 0.25rem;
}
.role-card .role-desc {
    font-size: 0.8rem;
    color: #6c757d;
}
.role-card input[type="checkbox"] {
    display: none;
}
.btn-submit-user {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    border: none;
    padding: 0.75rem 2rem;
    font-weight: 600;
    border-radius: 10px;
}
.btn-submit-user:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 15px rgba(102, 126, 234, 0.4);
}
</style>

<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <?php if (!$usuario) : ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-triangle me-2"></i>Usuario no encontrado.
                </div>
                <a href="<?= RUTA_URL ?>usuarios/listar" class="btn btn-secondary">
                    <i class="bi bi-arrow-left me-1"></i>Volver al listado
                </a>
            <?php else : ?>
            <div class="card edit-user-card">
                <div class="edit-user-header">
                    <div class="d-flex align-items-center gap-4">
                        <div class="user-avatar-lg" style="background: <?= $avatarColor ?>">
                            <?= $iniciales ?>
                        </div>
                        <div class="user-header-info">
                            <h3><?= htmlspecialchars($usuario['nombre'] ?? '') ?></h3>
                            <p><i class="bi bi-envelope me-1"></i><?= htmlspecialchars($usuario['email'] ?? '') ?></p>
                            <div class="user-meta">
                                <div class="user-meta-item">
                                    <i class="bi bi-calendar3"></i>Registrado: <?= $fechaRegistro ?>
                                </div>
                                <div class="user-meta-item">
                                    <i class="bi bi-hash"></i>ID: <?= $idUsuario ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="card-body p-4">
                    <form method="POST" action="<?= RUTA_URL ?>usuarios/actualizar/<?= $idUsuario; ?>">
                        <?php 
                        require_once __DIR__ . '/../../../utils/csrf.php';
                        echo csrf_field(); 
                        ?>
                        
                        <!-- Información Personal -->
                        <div class="form-section">
                            <div class="form-section-title">
                                <i class="bi bi-person-badge"></i>
                                Información Personal
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Nombre Completo <span class="text-danger">*</span></label>
                                    <div class="input-icon-wrapper">
                                        <i class="bi bi-person input-icon"></i>
                                        <input type="text" class="form-control" name="nombre" required 
                                               value="<?= htmlspecialchars($usuario['nombre'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Correo Electrónico <span class="text-danger">*</span></label>
                                    <div class="input-icon-wrapper">
                                        <i class="bi bi-envelope input-icon"></i>
                                        <input type="email" class="form-control" name="email" required 
                                               value="<?= htmlspecialchars($usuario['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Teléfono</label>
                                    <div class="input-icon-wrapper">
                                        <i class="bi bi-telephone input-icon"></i>
                                        <input type="text" class="form-control" name="telefono" 
                                               value="<?= htmlspecialchars($usuario['telefono'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">País</label>
                                    <select name="id_pais" class="form-control select2-searchable" data-placeholder="Seleccionar país...">
                                        <option value="">-- Seleccione País --</option>
                                        <?php foreach ($paises as $pais): ?>
                                            <option value="<?= $pais['id'] ?>" <?= (isset($usuario['id_pais']) && $usuario['id_pais'] == $pais['id']) ? 'selected' : '' ?>><?= htmlspecialchars($pais['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Roles -->
                        <div class="form-section">
                            <div class="form-section-title">
                                <i class="bi bi-person-gear"></i>
                                Roles y Permisos
                            </div>
                            <p class="text-muted small mb-3">Selecciona uno o más roles para el usuario</p>
                            <div class="row g-3">
                                <?php foreach ($rolesDisponibles as $rolId => $nombreRol): 
                                    $color = $roleColors[$nombreRol] ?? 'secondary';
                                    $icon = $roleIcons[$nombreRol] ?? 'person';
                                    $isSelected = in_array((int)$rolId, $rolesUsuarioIds, true) || ((int)($usuario['id_rol'] ?? 0) === (int)$rolId && empty($rolesUsuarioIds));
                                ?>
                                <div class="col-md-6 col-lg-3">
                                    <label class="role-card d-block <?= $isSelected ? 'selected' : '' ?>" for="rol_<?= $rolId ?>">
                                        <input type="checkbox" name="roles[]" value="<?= (int)$rolId ?>" id="rol_<?= $rolId ?>" <?= $isSelected ? 'checked' : '' ?>>
                                        <div class="role-icon bg-<?= $color ?>-subtle text-<?= $color ?>">
                                            <i class="bi bi-<?= $icon ?>"></i>
                                        </div>
                                        <div class="role-name"><?= htmlspecialchars($nombreRol) ?></div>
                                        <div class="role-desc">
                                            <?php
                                            switch($nombreRol) {
                                                case 'Administrador': echo 'Acceso completo'; break;
                                                case 'Proveedor': echo 'Gestión de productos'; break;
                                                case 'Repartidor': echo 'Gestión de entregas'; break;
                                                default: echo 'Acceso básico';
                                            }
                                            ?>
                                        </div>
                                    </label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="form-text mt-2">El primer rol marcado se usará como rol principal.</div>
                        </div>

                        <!-- Preferencias y Visibilidad Logística -->
                        <?php 
                        require_once __DIR__ . '/../../../utils/permissions.php';
                        if (isAdmin()): 
                        ?>
                        <div class="form-section">
                            <div class="form-section-title">
                                <i class="bi bi-eye"></i>
                                Preferencias y Visibilidad Logística
                            </div>
                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="mostrar_courier" name="mostrar_courier" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;" <?= (!empty($usuario['mostrar_courier'])) ? 'checked' : '' ?>>
                                <div>
                                    <label class="form-check-label fw-bold text-dark mb-0" for="mostrar_courier" style="cursor:pointer;">
                                        Permitir ver Courier / Transportista externo (C807 Xpress, LogisPro, etc.)
                                    </label>
                                    <div class="text-muted small mt-1">
                                        Si está <strong>desactivado</strong> (por defecto), este usuario navegará con <strong>marca blanca</strong> y no verá qué empresa externa de paquetería realiza los envíos.
                                    </div>
                                </div>
                            </div>

                            <!-- Input para alias personalizado -->
                            <div id="wrapper_alias_courier" class="mt-3 ps-md-4" style="<?= empty($usuario['mostrar_courier']) ? 'display:none;' : '' ?>">
                                <label class="form-label small fw-bold text-dark mb-1" for="alias_courier">
                                    <i class="bi bi-tag-fill text-primary me-1"></i>Nombre o Alias personalizado del Courier (Opcional):
                                </label>
                                <div class="col-md-7 px-0">
                                    <input type="text" class="form-control form-control-sm" id="alias_courier" name="alias_courier" 
                                           placeholder="Ej. RutaEx Express, Envío Local, Mensajería Privada" 
                                           value="<?= htmlspecialchars($usuario['alias_courier'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                                </div>
                                <div class="form-text small text-muted mt-1">
                                    Si escribes un nombre aquí, el cliente verá este texto en sus pedidos en lugar de <em>C807 Xpress</em> o <em>LogisPro</em>. Si lo dejas vacío, verá el nombre original del proveedor. Los administradores siempre verán el nombre real.
                                </div>
                            </div>

                            <hr class="my-3 text-muted opacity-25">

                            <?php $mostrarTrackingChecked = !empty($usuario['mostrar_tracking']); ?>
                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="mostrar_tracking" name="mostrar_tracking" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;" <?= $mostrarTrackingChecked ? 'checked' : '' ?>>
                                <div>
                                    <label class="form-check-label fw-bold text-dark mb-0" for="mostrar_tracking" style="cursor:pointer;">
                                        <i class="bi bi-upc-scan text-primary me-1"></i>Permitir ver etiqueta / Número de Tracking (<code>numero_traking</code>)
                                    </label>
                                    <div class="text-muted small mt-1">
                                        Si está <strong>desactivado</strong> (por defecto), este usuario no verá el número de tracking en ninguna interfaz (Pedidos, Portal Logístico, Reportes ni Tracking de Estados). Si lo <strong>activas</strong>, podrá ver la etiqueta de tracking.
                                    </div>
                                </div>
                            </div>

                            <hr class="my-3 text-muted opacity-25">

                            <?php $puedeEditarPedidosChecked = !empty($usuario['puede_editar_pedidos']); ?>
                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="puede_editar_pedidos" name="puede_editar_pedidos" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;" <?= $puedeEditarPedidosChecked ? 'checked' : '' ?>>
                                <div>
                                    <label class="form-check-label fw-bold text-dark mb-0" for="puede_editar_pedidos" style="cursor:pointer;">
                                        <i class="bi bi-pencil-square text-primary me-1"></i>Permitir editar pedidos (API y Web) y agregar comentarios en Tracking
                                    </label>
                                    <div class="text-muted small mt-1">
                                        Si está <strong>desactivado</strong> (por defecto), este cliente no podrá modificar pedidos ya creados ni usar el endpoint de comentarios de seguimiento. Si lo <strong>activas</strong>, podrá editar datos de entrega/contacto/ubicación/peso/fecha (en estados no terminales) y agregar comentarios en el tracking vía API.
                                    </div>
                                </div>
                            </div>

                            <hr class="my-3 text-muted opacity-25">

                            <?php $mostrarInformesChecked = !empty($usuario['mostrar_informes']); ?>
                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="mostrar_informes" name="mostrar_informes" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;" <?= $mostrarInformesChecked ? 'checked' : '' ?>>
                                <div>
                                    <label class="form-check-label fw-bold text-dark mb-0" for="mostrar_informes" style="cursor:pointer;">
                                        <i class="bi bi-graph-up-arrow text-primary me-1"></i>Permitir ver menú de Informes (usuarios tipo Cliente)
                                    </label>
                                    <div class="text-muted small mt-1">
                                        Si está <strong>desactivado</strong> (por defecto), los usuarios con rol <strong>Cliente</strong> no verán el menú ni podrán acceder a los informes analíticos. Si lo <strong>activas</strong>, verá el menú de <strong>Informes</strong> (<em>Estatus de Órdenes</em>, <em>Efectividad por Región</em>, <em>Efectividad por Producto</em> y <em>Tendencia Semanal</em>) con los datos de sus propios pedidos.
                                    </div>
                                </div>
                            </div>

                            <hr class="my-3 text-muted opacity-25">

                            <?php $puedeSelProvChecked = !empty($usuario['puede_seleccionar_proveedor']); ?>
                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="puede_seleccionar_proveedor" name="puede_seleccionar_proveedor" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;" <?= $puedeSelProvChecked ? 'checked' : '' ?>>
                                <div>
                                    <label class="form-check-label fw-bold text-dark mb-0" for="puede_seleccionar_proveedor" style="cursor:pointer;">
                                        <i class="bi bi-building-check text-primary me-1"></i>Permitir ver y seleccionar Proveedor
                                    </label>
                                    <div class="text-muted small mt-1">
                                        Si está <strong>desactivado</strong> (por defecto), el usuario no verá ningún selector de proveedor ni la pestaña de Proveedores en Referencia (los Administradores siempre ven todos). Si lo <strong>activas</strong>, deberás marcar obligatoriamente qué proveedores puede ver y elegir.
                                    </div>
                                </div>
                            </div>

                            <!-- Proveedores permitidos (visible solo cuando el switch está ON) -->
                            <div id="wrapper_proveedores_permitidos" class="mt-3 ps-md-4" style="<?= $puedeSelProvChecked ? '' : 'display:none;' ?>">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                    <label class="form-label small fw-bold text-dark mb-0" for="proveedores_permitidos">
                                        <i class="bi bi-list-check text-primary me-1"></i>Proveedores que este usuario puede ver y seleccionar <span class="text-danger">*</span>
                                    </label>
                                    <div class="btn-group btn-group-sm" role="group">
                                        <button type="button" class="btn btn-outline-primary py-0 px-2" id="btnSelectAllProveedores">Seleccionar todos</button>
                                        <button type="button" class="btn btn-outline-secondary py-0 px-2" id="btnClearProveedores">Limpiar</button>
                                    </div>
                                </div>
                                <select class="form-select select2-searchable" id="proveedores_permitidos" name="proveedores_permitidos[]" multiple="multiple" style="width:100%;" data-placeholder="Buscar y seleccionar uno o más proveedores...">
                                    <?php foreach ($todosProveedores as $prov): ?>
                                        <option value="<?= (int)$prov['id'] ?>" <?= in_array((int)$prov['id'], $proveedoresPermitidosIds, true) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($prov['nombre']) ?><?= !empty($prov['email']) ? ' — ' . htmlspecialchars($prov['email']) : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text small text-muted mt-1">
                                    Lista blanca estricta: mientras este permiso esté activo, es <strong>obligatorio</strong> elegir al menos un proveedor. El usuario solo verá y podrá asignar los proveedores marcados aquí.
                                </div>
                            </div>

                            <!-- Proveedor fijo oculto (visible solo cuando el switch está OFF) -->
                            <div id="wrapper_proveedor_fijo" class="mt-3 ps-md-4" style="<?= $puedeSelProvChecked ? 'display:none;' : '' ?>">
                                <label class="form-label small fw-bold text-dark mb-1" for="id_proveedor_fijo">
                                    <i class="bi bi-lock-fill text-secondary me-1"></i>Proveedor fijo oculto (Opcional)
                                </label>
                                <select class="form-select select2-searchable" id="id_proveedor_fijo" name="id_proveedor_fijo" style="width:100%;" data-placeholder="Sin proveedor fijo...">
                                    <option value="">-- Sin proveedor fijo (quedar sin proveedor o usar el del CSV) --</option>
                                    <?php foreach ($todosProveedores as $prov): ?>
                                        <option value="<?= (int)$prov['id'] ?>" <?= ((int)($usuario['id_proveedor_fijo'] ?? 0) === (int)$prov['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($prov['nombre']) ?><?= !empty($prov['email']) ? ' — ' . htmlspecialchars($prov['email']) : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text small text-muted mt-1">
                                    Invisible para el usuario. Si seleccionas uno, se aplicará automáticamente en la importación CSV y al crear pedidos manuales mientras el selector permanezca desactivado.
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <!-- Seguridad -->
                        <div class="form-section">
                            <div class="form-section-title">
                                <i class="bi bi-shield-lock"></i>
                                Seguridad
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Nueva Contraseña</label>
                                    <div class="input-icon-wrapper">
                                        <i class="bi bi-lock input-icon"></i>
                                        <input type="password" class="form-control" name="contrasena" 
                                               placeholder="Dejar vacío para mantener la actual">
                                    </div>
                                    <div class="form-text">Solo ingresa una contraseña si deseas cambiarla</div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Botones -->
                        <div class="d-flex justify-content-between align-items-center pt-3">
                            <a href="<?= RUTA_URL ?>usuarios/listar" class="btn btn-outline-secondary px-4">
                                <i class="bi bi-arrow-left me-1"></i>Volver al listado
                            </a>
                            <button type="submit" class="btn btn-primary btn-submit-user">
                                <i class="bi bi-check-lg me-1"></i>Guardar Cambios
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php"); ?>

<script>
// Role card selection visual
document.querySelectorAll('.role-card input[type="checkbox"]').forEach(checkbox => {
    checkbox.addEventListener('change', function() {
        if (this.checked) {
            this.closest('.role-card').classList.add('selected');
        } else {
            this.closest('.role-card').classList.remove('selected');
        }
    });
});

// Toggle alias_courier input based on switch
const switchCourier = document.getElementById('mostrar_courier');
const wrapperAlias = document.getElementById('wrapper_alias_courier');
if (switchCourier && wrapperAlias) {
    switchCourier.addEventListener('change', function() {
        if (this.checked) {
            wrapperAlias.style.display = 'block';
        } else {
            wrapperAlias.style.display = 'none';
        }
    });
}

// Toggle proveedores permitidos / proveedor fijo según switch
const switchSelProv = document.getElementById('puede_seleccionar_proveedor');
const wrapperProvPerm = document.getElementById('wrapper_proveedores_permitidos');
const wrapperProvFijo = document.getElementById('wrapper_proveedor_fijo');
const selectProvPerm = document.getElementById('proveedores_permitidos');
const btnSelAllProv = document.getElementById('btnSelectAllProveedores');
const btnClearProv = document.getElementById('btnClearProveedores');

if (switchSelProv && wrapperProvPerm && wrapperProvFijo) {
    switchSelProv.addEventListener('change', function() {
        if (this.checked) {
            wrapperProvPerm.style.display = 'block';
            wrapperProvFijo.style.display = 'none';
        } else {
            wrapperProvPerm.style.display = 'none';
            wrapperProvFijo.style.display = 'block';
        }
    });
}

if (btnSelAllProv && selectProvPerm) {
    btnSelAllProv.addEventListener('click', function() {
        const allVals = Array.from(selectProvPerm.options).map(o => o.value).filter(Boolean);
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(selectProvPerm).val(allVals).trigger('change');
        } else {
            Array.from(selectProvPerm.options).forEach(o => { o.selected = !!o.value; });
        }
    });
}

if (btnClearProv && selectProvPerm) {
    btnClearProv.addEventListener('click', function() {
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(selectProvPerm).val([]).trigger('change');
        } else {
            Array.from(selectProvPerm.options).forEach(o => { o.selected = false; });
        }
    });
}

if (switchSelProv && selectProvPerm) {
    const formEditar = switchSelProv.closest('form');
    if (formEditar) {
        formEditar.addEventListener('submit', function(e) {
            if (!switchSelProv.checked) return;
            const selected = (typeof $ !== 'undefined' && $.fn.select2)
                ? ($(selectProvPerm).val() || [])
                : Array.from(selectProvPerm.selectedOptions).map(o => o.value);
            if (!selected || selected.length === 0) {
                e.preventDefault();
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Proveedores requeridos',
                        text: 'Debes seleccionar al menos un proveedor autorizado cuando activas "Permitir ver y seleccionar Proveedor".'
                    });
                } else {
                    alert('Debes seleccionar al menos un proveedor autorizado.');
                }
            }
        });
    }
}
</script>
