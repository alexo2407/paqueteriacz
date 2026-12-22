<?php
include("vista/includes/header.php");
require_once __DIR__ . '/../../../controlador/usuario.php';
require_once __DIR__ . '/../../../controlador/pais.php';

$paisesCtrl = new PaisesController();
$paises = $paisesCtrl->listar();

require_once __DIR__ . '/../../../modelo/pedido.php';
$todosProveedores = PedidosModel::obtenerProveedores();

$roles = UsuariosController::obtenerRolesDisponibles();

// Colores para los roles
$roleColors = [
    'Administrador' => 'danger',
    'Proveedor' => 'primary',
    'Repartidor' => 'success',
    'Usuario' => 'secondary'
];

// Iconos para los roles
$roleIcons = [
    'Administrador' => 'shield-lock',
    'Proveedor' => 'building',
    'Repartidor' => 'truck',
    'Usuario' => 'person'
];
?>

<style>
.create-user-card {
    border: none;
    border-radius: 16px;
    box-shadow: 0 4px 24px rgba(0,0,0,0.08);
    overflow: hidden;
}
.create-user-header {
    background: linear-gradient(135deg, #0B4EA2 0%, #38bdf8 100%);
    color: white;
    padding: 1.5rem 2rem;
}
.create-user-header h3 {
    margin: 0;
    font-weight: 600;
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
.input-icon-wrapper input,
.input-icon-wrapper select {
    padding-left: 40px;
}
.password-wrapper {
    position: relative;
}
.password-toggle {
    position: absolute;
    right: 12px;
    top: 50%;
    transform: translateY(-50%);
    background: none;
    border: none;
    color: #6c757d;
    cursor: pointer;
    z-index: 5;
    padding: 0;
}
.password-toggle:hover {
    color: #495057;
}
.password-strength {
    height: 4px;
    border-radius: 2px;
    margin-top: 8px;
    transition: all 0.3s ease;
}
.password-strength-text {
    font-size: 0.75rem;
    margin-top: 4px;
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
    background: linear-gradient(135deg, #0B4EA2 0%, #38bdf8 100%);
    border: none;
    padding: 0.75rem 2rem;
    font-weight: 600;
    border-radius: 10px;
}
.btn-submit-user:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 15px rgba(17, 153, 142, 0.4);
}
</style>

<div class="container py-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="card create-user-card">
                <div class="create-user-header">
                    <div class="d-flex align-items-center gap-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-3">
                            <i class="bi bi-person-plus-fill fs-3"></i>
                        </div>
                        <div>
                            <h3>Crear Nuevo Usuario</h3>
                            <p class="mb-0 opacity-75">Completa los datos para registrar un nuevo usuario</p>
                        </div>
                    </div>
                </div>
                
                <div class="card-body p-4">
                    <form method="post" id="formCrearUsuario">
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
                                               placeholder="Ingrese nombre completo">
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Correo Electrónico <span class="text-danger">*</span></label>
                                    <div class="input-icon-wrapper">
                                        <i class="bi bi-envelope input-icon"></i>
                                        <input type="email" class="form-control" name="email" required 
                                               placeholder="ejemplo@correo.com">
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Teléfono</label>
                                    <div class="input-icon-wrapper">
                                        <i class="bi bi-telephone input-icon"></i>
                                        <input type="text" class="form-control" name="telefono" 
                                               placeholder="Opcional">
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">País</label>
                                    <select class="form-control select2-searchable" name="id_pais" data-placeholder="Buscar país...">
                                        <option value="">-- Seleccione País --</option>
                                        <?php foreach ($paises as $pais): ?>
                                            <option value="<?= $pais['id'] ?>"><?= htmlspecialchars($pais['nombre']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Seguridad -->
                        <div class="form-section">
                            <div class="form-section-title">
                                <i class="bi bi-shield-lock"></i>
                                Seguridad
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Contraseña <span class="text-danger">*</span></label>
                                    <div class="input-icon-wrapper password-wrapper">
                                        <i class="bi bi-lock input-icon"></i>
                                        <input type="password" class="form-control" name="password" id="password" 
                                               required placeholder="Ingrese contraseña" style="padding-right: 40px;">
                                        <button type="button" class="password-toggle" onclick="togglePassword()">
                                            <i class="bi bi-eye" id="toggleIcon"></i>
                                        </button>
                                    </div>
                                    <div class="password-strength bg-secondary" id="passwordStrength"></div>
                                    <div class="password-strength-text text-muted" id="passwordStrengthText">
                                        Ingresa una contraseña segura
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Estado del Usuario</label>
                                    <div class="form-check form-switch mt-2">
                                        <input class="form-check-input" type="checkbox" id="activo" name="activo" checked 
                                               style="width: 50px; height: 26px;">
                                        <label class="form-check-label ms-2" for="activo" style="padding-top: 3px;">
                                            <span class="badge bg-success" id="estadoLabel">Activo</span>
                                        </label>
                                    </div>
                                    <div class="form-text">Define si el usuario puede acceder al sistema</div>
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
                                <?php foreach ($roles as $idRol => $nombreRol): 
                                    $color = $roleColors[$nombreRol] ?? 'secondary';
                                    $icon = $roleIcons[$nombreRol] ?? 'person';
                                ?>
                                <div class="col-md-6 col-lg-3">
                                    <label class="role-card d-block" for="rol_<?= $idRol ?>">
                                        <input type="checkbox" name="roles[]" value="<?= $idRol ?>" id="rol_<?= $idRol ?>">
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
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="mostrar_courier" name="mostrar_courier" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;">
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
                            <div id="wrapper_alias_courier" class="mt-3 ps-md-4" style="display:none;">
                                <label class="form-label small fw-bold text-dark mb-1" for="alias_courier">
                                    <i class="bi bi-tag-fill text-primary me-1"></i>Nombre o Alias personalizado del Courier (Opcional):
                                </label>
                                <div class="col-md-7 px-0">
                                    <input type="text" class="form-control form-control-sm" id="alias_courier" name="alias_courier" 
                                           placeholder="Ej. RutaEx Express, Envío Local, Mensajería Privada">
                                </div>
                                <div class="form-text small text-muted mt-1">
                                    Si escribes un nombre aquí, el cliente verá este texto en sus pedidos en lugar de <em>C807 Xpress</em> o <em>LogisPro</em>. Si lo dejas vacío, verá el nombre original del proveedor. Los administradores siempre verán el nombre real.
                                </div>
                            </div>

                            <hr class="my-3 text-muted opacity-25">

                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="mostrar_tracking" name="mostrar_tracking" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;">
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

                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="puede_editar_pedidos" name="puede_editar_pedidos" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;">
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

                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="mostrar_informes" name="mostrar_informes" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;">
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

                            <div class="form-check form-switch p-0 d-flex align-items-start gap-3">
                                <input class="form-check-input ms-0 mt-1" type="checkbox" role="switch" id="puede_seleccionar_proveedor" name="puede_seleccionar_proveedor" value="1" style="width:2.5rem;height:1.35rem;cursor:pointer;">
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
                            <div id="wrapper_proveedores_permitidos" class="mt-3 ps-md-4" style="display:none;">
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
                                        <option value="<?= (int)$prov['id'] ?>">
                                            <?= htmlspecialchars($prov['nombre']) ?><?= !empty($prov['email']) ? ' — ' . htmlspecialchars($prov['email']) : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text small text-muted mt-1">
                                    Lista blanca estricta: mientras este permiso esté activo, es <strong>obligatorio</strong> elegir al menos un proveedor. El usuario solo verá y podrá asignar los proveedores marcados aquí.
                                </div>
                            </div>

                            <!-- Proveedor fijo oculto (visible solo cuando el switch está OFF) -->
                            <div id="wrapper_proveedor_fijo" class="mt-3 ps-md-4">
                                <label class="form-label small fw-bold text-dark mb-1" for="id_proveedor_fijo">
                                    <i class="bi bi-lock-fill text-secondary me-1"></i>Proveedor fijo oculto (Opcional)
                                </label>
                                <select class="form-select select2-searchable" id="id_proveedor_fijo" name="id_proveedor_fijo" style="width:100%;" data-placeholder="Sin proveedor fijo...">
                                    <option value="">-- Sin proveedor fijo (quedar sin proveedor o usar el del CSV) --</option>
                                    <?php foreach ($todosProveedores as $prov): ?>
                                        <option value="<?= (int)$prov['id'] ?>">
                                            <?= htmlspecialchars($prov['nombre']) ?><?= !empty($prov['email']) ? ' — ' . htmlspecialchars($prov['email']) : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text small text-muted mt-1">
                                    Invisible para el usuario. Si seleccionas uno, se aplicará automáticamente en la importación CSV y al crear pedidos manuales mientras el selector permanezca desactivado.
                                </div>
                                <div id="aviso_cliente_sin_proveedor" class="alert alert-warning py-2 px-3 small mt-2 mb-0" style="display:none;">
                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                    Recuerda asignar un <strong>Proveedor fijo oculto</strong> (o activar el selector arriba) para que los pedidos de este nuevo cliente no queden sin proveedor.
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Botones -->
                        <div class="d-flex justify-content-end gap-3 pt-3">
                            <a href="<?= RUTA_URL ?>usuarios/listar" class="btn btn-outline-secondary px-4">
                                <i class="bi bi-x-lg me-1"></i>Cancelar
                            </a>
                            <button type="submit" class="btn btn-success btn-submit-user">
                                <i class="bi bi-check-lg me-1"></i>Guardar Usuario
                            </button>
                        </div>
                        
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php"); ?>

<?php
// Procesar POST aquí, DESPUÉS del footer (donde ya cargó SweetAlert2)
$crearUsuario = new UsuariosController();
$crearUsuario->crearUsuarioController();
?>

<script>
// Toggle password visibility
function togglePassword() {
    const password = document.getElementById('password');
    const icon = document.getElementById('toggleIcon');
    if (password.type === 'password') {
        password.type = 'text';
        icon.className = 'bi bi-eye-slash';
    } else {
        password.type = 'password';
        icon.className = 'bi bi-eye';
    }
}

// Password strength indicator
document.getElementById('password').addEventListener('input', function() {
    const password = this.value;
    const strengthBar = document.getElementById('passwordStrength');
    const strengthText = document.getElementById('passwordStrengthText');
    
    let strength = 0;
    if (password.length >= 6) strength++;
    if (password.length >= 8) strength++;
    if (/[a-z]/.test(password) && /[A-Z]/.test(password)) strength++;
    if (/[0-9]/.test(password)) strength++;
    if (/[^a-zA-Z0-9]/.test(password)) strength++;
    
    const colors = ['bg-danger', 'bg-warning', 'bg-info', 'bg-primary', 'bg-success'];
    const texts = ['Muy débil', 'Débil', 'Regular', 'Fuerte', 'Muy fuerte'];
    const widths = ['20%', '40%', '60%', '80%', '100%'];
    
    const index = Math.min(strength, 4);
    strengthBar.className = 'password-strength ' + colors[index];
    strengthBar.style.width = widths[index];
    strengthText.textContent = password ? texts[index] : 'Ingresa una contraseña segura';
    strengthText.className = 'password-strength-text ' + (strength >= 3 ? 'text-success' : strength >= 2 ? 'text-warning' : 'text-danger');
});

// Estado toggle label
document.getElementById('activo').addEventListener('change', function() {
    const label = document.getElementById('estadoLabel');
    if (this.checked) {
        label.className = 'badge bg-success';
        label.textContent = 'Activo';
    } else {
        label.className = 'badge bg-danger';
        label.textContent = 'Inactivo';
    }
});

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
const switchCourierCrear = document.getElementById('mostrar_courier');
const wrapperAliasCrear = document.getElementById('wrapper_alias_courier');
if (switchCourierCrear && wrapperAliasCrear) {
    switchCourierCrear.addEventListener('change', function() {
        if (this.checked) {
            wrapperAliasCrear.style.display = 'block';
        } else {
            wrapperAliasCrear.style.display = 'none';
        }
    });
}

// Toggle proveedores permitidos / proveedor fijo según switch
const switchSelProvCrear = document.getElementById('puede_seleccionar_proveedor');
const wrapperProvPermCrear = document.getElementById('wrapper_proveedores_permitidos');
const wrapperProvFijoCrear = document.getElementById('wrapper_proveedor_fijo');
const selectProvPermCrear = document.getElementById('proveedores_permitidos');
const btnSelAllProvCrear = document.getElementById('btnSelectAllProveedores');
const btnClearProvCrear = document.getElementById('btnClearProveedores');

const selectProvFijoCrear = document.getElementById('id_proveedor_fijo');
const avisoCliSinProv = document.getElementById('aviso_cliente_sin_proveedor');

function actualizarAvisoClienteSinProveedor() {
    if (!avisoCliSinProv) return;
    let tieneRolCliente = false;
    let tieneRolAdmin = false;
    document.querySelectorAll('.role-card').forEach(card => {
        const cb = card.querySelector('input[type="checkbox"]');
        const nameEl = card.querySelector('.role-name');
        if (!cb || !nameEl || !cb.checked) return;
        const rn = (nameEl.textContent || '').trim().toLowerCase();
        if (rn === 'cliente') tieneRolCliente = true;
        if (rn === 'administrador') tieneRolAdmin = true;
    });
    const switchOn = !!(switchSelProvCrear && switchSelProvCrear.checked);
    const fijoVal = selectProvFijoCrear ? (selectProvFijoCrear.value || '').trim() : '';
    avisoCliSinProv.style.display = (tieneRolCliente && !tieneRolAdmin && !switchOn && !fijoVal) ? 'block' : 'none';
}

document.querySelectorAll('.role-card input[type="checkbox"]').forEach(cb => {
    cb.addEventListener('change', actualizarAvisoClienteSinProveedor);
});
if (selectProvFijoCrear) {
    selectProvFijoCrear.addEventListener('change', actualizarAvisoClienteSinProveedor);
    if (typeof $ !== 'undefined' && $.fn.select2) {
        $(selectProvFijoCrear).on('select2:select select2:clear', actualizarAvisoClienteSinProveedor);
    }
}

if (switchSelProvCrear && wrapperProvPermCrear && wrapperProvFijoCrear) {
    switchSelProvCrear.addEventListener('change', function() {
        if (this.checked) {
            wrapperProvPermCrear.style.display = 'block';
            wrapperProvFijoCrear.style.display = 'none';
        } else {
            wrapperProvPermCrear.style.display = 'none';
            wrapperProvFijoCrear.style.display = 'block';
        }
        actualizarAvisoClienteSinProveedor();
    });
}
actualizarAvisoClienteSinProveedor();

if (btnSelAllProvCrear && selectProvPermCrear) {
    btnSelAllProvCrear.addEventListener('click', function() {
        const allVals = Array.from(selectProvPermCrear.options).map(o => o.value).filter(Boolean);
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(selectProvPermCrear).val(allVals).trigger('change');
        } else {
            Array.from(selectProvPermCrear.options).forEach(o => { o.selected = !!o.value; });
        }
    });
}

if (btnClearProvCrear && selectProvPermCrear) {
    btnClearProvCrear.addEventListener('click', function() {
        if (typeof $ !== 'undefined' && $.fn.select2) {
            $(selectProvPermCrear).val([]).trigger('change');
        } else {
            Array.from(selectProvPermCrear.options).forEach(o => { o.selected = false; });
        }
    });
}

if (switchSelProvCrear && selectProvPermCrear) {
    const formCrear = document.getElementById('formCrearUsuario');
    if (formCrear) {
        formCrear.addEventListener('submit', function(e) {
            if (!switchSelProvCrear.checked) return;
            const selected = (typeof $ !== 'undefined' && $.fn.select2)
                ? ($(selectProvPermCrear).val() || [])
                : Array.from(selectProvPermCrear.selectedOptions).map(o => o.value);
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
