<?php
ob_start();

require_once __DIR__ . '/../../../utils/session.php';
require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../modelo/usuario.php';

start_secure_session();

$uidApiDoc = (int)($_SESSION['user_id'] ?? $_SESSION['idUsuario'] ?? 0);
$rolesSession = $_SESSION['roles_nombres'] ?? [];
$isAdminApiDoc = in_array(ROL_NOMBRE_ADMIN, $rolesSession, true) || isSuperAdmin() || isAdmin();

if (!$isAdminApiDoc && ($uidApiDoc <= 0 || !canClientEditOrders($uidApiDoc))) {
    set_flash('error', 'No tienes permiso para acceder a esta documentación API.');
    ob_end_clean();
    header('Location: ' . RUTA_URL . 'seguimiento/admin_tracking');
    exit;
}

$usuarioApi = null;
if ($uidApiDoc > 0) {
    try {
        $usuarioApi = (new UsuarioModel())->obtenerPorId($uidApiDoc);
    } catch (Throwable $e) {
        $usuarioApi = null;
    }
}

$apiBaseUrl = rtrim(RUTA_URL, '/') . '/api';
$emailUsuarioApi = trim((string)($usuarioApi['email'] ?? $_SESSION['email'] ?? ''));
$nombreUsuarioApi = trim((string)($usuarioApi['nombre'] ?? $_SESSION['nombre'] ?? 'Usuario'));

ob_end_flush();
include("vista/includes/header.php");
?>
<style>
.api-doc-card {
    border: none;
    border-radius: 16px;
    box-shadow: 0 4px 24px rgba(0,0,0,0.08);
    overflow: hidden;
}
.api-doc-header {
    background: linear-gradient(135deg, #0B4EA2 0%, #061C4C 100%);
    color: #ffffff;
    padding: 1.5rem 2rem;
}
.api-doc-header h3 {
    margin: 0;
    font-weight: 600;
}
.api-doc-card i {
    font-size: inherit;
}
.api-config-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
    gap: 0.85rem;
}
.api-config-item {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 0.75rem 0.9rem;
}
.api-config-label {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #64748b;
    margin-bottom: 0.25rem;
}
.api-config-value {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.83rem;
    color: #0f172a;
    word-break: break-all;
}
.api-method-badge {
    display: inline-block;
    min-width: 60px;
    text-align: center;
    padding: 0.22rem 0.55rem;
    border-radius: 6px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.72rem;
    font-weight: 700;
    color: #ffffff;
    letter-spacing: 0.02em;
}
.api-method-post { background: #16a34a; }
.api-method-patch { background: #d97706; }
.api-method-get { background: #0284c7; }
.api-code-wrapper {
    position: relative;
    margin-top: 0.5rem;
}
.api-code-block {
    background: #0f172a;
    color: #e2e8f0;
    border-radius: 10px;
    padding: 0.95rem 1rem;
    padding-top: 2.35rem;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.81rem;
    line-height: 1.5;
    overflow-x: auto;
    margin: 0;
    white-space: pre;
}
.api-copy-btn {
    border: 1px solid #cbd5e1;
    background: #ffffff;
    color: #334155;
    border-radius: 6px;
    font-size: 0.72rem;
    font-weight: 600;
    padding: 0.2rem 0.55rem;
    cursor: pointer;
    transition: all 0.15s ease;
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.api-copy-btn:hover {
    background: #f1f5f9;
    color: #0B4EA2;
    border-color: #93c5fd;
}
.api-code-wrapper .api-copy-btn {
    position: absolute;
    top: 8px;
    right: 8px;
    background: rgba(30, 41, 59, 0.9);
    color: #e2e8f0;
    border-color: rgba(148, 163, 184, 0.35);
}
.api-code-wrapper .api-copy-btn:hover {
    background: #334155;
    color: #ffffff;
    border-color: rgba(148, 163, 184, 0.65);
}
.api-field-chip {
    display: inline-block;
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    color: #1e293b;
    border-radius: 6px;
    padding: 0.14rem 0.48rem;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 0.76rem;
}
#apiDocAccordion .accordion-item {
    border: 1px solid #e2e8f0;
    border-radius: 10px !important;
    overflow: hidden;
    margin-bottom: 0.75rem;
}
#apiDocAccordion .accordion-button {
    background: #f8fafc;
    color: #0f172a;
    font-weight: 600;
    font-size: 0.92rem;
    padding: 0.85rem 1rem;
    box-shadow: none;
}
#apiDocAccordion .accordion-button:not(.collapsed) {
    background: #eff6ff;
    color: #0B4EA2;
}
</style>

<div class="container-fluid py-4">
    <div class="card api-doc-card">
        <div class="api-doc-header">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="bg-white bg-opacity-25 rounded-circle p-3 d-inline-flex align-items-center justify-content-center" style="width: 54px; height: 54px;">
                        <i class="bi bi-code-slash fs-4"></i>
                    </div>
                    <div>
                        <h3>Documentación API — Edición y Comentarios</h3>
                        <p class="mb-0 opacity-75">Guía de configuración y endpoints habilitados para tu cuenta</p>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="badge bg-success rounded-pill px-3 py-2">
                        <i class="bi bi-check-circle-fill me-1"></i>Acceso Habilitado
                    </span>
                    <span class="badge bg-white bg-opacity-25 text-white rounded-pill px-3 py-2 fw-normal">
                        <i class="bi bi-person me-1"></i><?= htmlspecialchars($nombreUsuarioApi, ENT_QUOTES, 'UTF-8') ?><?= $emailUsuarioApi !== '' ? ' &middot; ' . htmlspecialchars($emailUsuarioApi, ENT_QUOTES, 'UTF-8') : '' ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="card-body p-4" id="apiDocMainSection">
            <p class="text-muted mb-4">
                Tu cuenta tiene habilitado el acceso vía API para editar datos permitidos de tus pedidos (en estados no terminales) y agregar comentarios cronológicos al histórico de seguimiento sin alterar el estado del envío.
            </p>

            <!-- Configuración de Conexión -->
            <h6 class="fw-bold text-dark mb-2"><i class="bi bi-gear me-1 text-primary"></i>Configuración de Conexión</h6>
            <div class="api-config-grid mb-4">
                <div class="api-config-item">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="api-config-label mb-0">URL Base</span>
                        <button type="button" class="api-copy-btn" data-copy-value="<?= htmlspecialchars($apiBaseUrl, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="bi bi-clipboard"></i>Copiar
                        </button>
                    </div>
                    <div class="api-config-value"><?= htmlspecialchars($apiBaseUrl, ENT_QUOTES, 'UTF-8') ?></div>
                </div>

                <div class="api-config-item">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="api-config-label mb-0">Usuario / Email</span>
                        <?php if ($emailUsuarioApi !== ''): ?>
                        <button type="button" class="api-copy-btn" data-copy-value="<?= htmlspecialchars($emailUsuarioApi, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="bi bi-clipboard"></i>Copiar
                        </button>
                        <?php endif; ?>
                    </div>
                    <div class="api-config-value"><?= htmlspecialchars($emailUsuarioApi ?: '—', ENT_QUOTES, 'UTF-8') ?></div>
                </div>

                <div class="api-config-item">
                    <div class="api-config-label">Autenticación</div>
                    <div class="api-config-value">Authorization: Bearer &lt;TOKEN_JWT&gt;</div>
                </div>

                <div class="api-config-item">
                    <div class="api-config-label">Formato</div>
                    <div class="api-config-value">Content-Type: application/json</div>
                </div>
            </div>

            <!-- Acordeón de Endpoints -->
            <h6 class="fw-bold text-dark mb-3"><i class="bi bi-diagram-3 me-1 text-primary"></i>Endpoints Disponibles</h6>
            <div class="accordion" id="apiDocAccordion">
                <!-- 1. Autenticación -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="headingApiAuth">
                        <button class="accordion-button collapsed d-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseApiAuth" aria-expanded="false" aria-controls="collapseApiAuth">
                            <span class="api-method-badge api-method-post">POST</span>
                            <span class="font-monospace">/api/auth/login</span>
                            <span class="text-muted fw-normal small ms-1">— Obtener Token JWT</span>
                        </button>
                    </h2>
                    <div id="collapseApiAuth" class="accordion-collapse collapse" aria-labelledby="headingApiAuth" data-bs-parent="#apiDocAccordion">
                        <div class="accordion-body">
                            <p class="small text-muted mb-2">
                                Envía tus credenciales para obtener el token JWT en <code>data.token</code>. Luego inclúyelo en el header <code>Authorization: Bearer &lt;TOKEN_JWT&gt;</code> en cada petición.
                            </p>
                            <div class="api-code-wrapper">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiAuth">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiAuth"><?= htmlspecialchars("curl -X POST \"{$apiBaseUrl}/auth/login\" \\\n  -H \"Content-Type: application/json\" \\\n  -d '{\n    \"email\": \"" . ($emailUsuarioApi ?: 'tu-correo@ejemplo.com') . "\",\n    \"password\": \"TU_CONTRASENA\"\n  }'", ENT_QUOTES, 'UTF-8') ?></pre>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2. Editar Pedido -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="headingApiEditar">
                        <button class="accordion-button collapsed d-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseApiEditar" aria-expanded="false" aria-controls="collapseApiEditar">
                            <span class="api-method-badge api-method-patch">PATCH</span>
                            <span class="font-monospace">/api/pedidos/actualizar</span>
                            <span class="text-muted fw-normal small ms-1">— Editar Pedido</span>
                        </button>
                    </h2>
                    <div id="collapseApiEditar" class="accordion-collapse collapse" aria-labelledby="headingApiEditar" data-bs-parent="#apiDocAccordion">
                        <div class="accordion-body">
                            <p class="small text-muted mb-2">
                                Acepta <code>PATCH</code>, <code>PUT</code> o <code>POST</code> e identifica el pedido por <code>numero_orden</code>, <code>id_pedido</code> o <code>id</code>.
                            </p>
                            <div class="mb-2">
                                <div class="small fw-semibold text-dark mb-1">Campos editables permitidos:</div>
                                <div class="d-flex flex-wrap gap-1">
                                    <span class="api-field-chip">destinatario</span>
                                    <span class="api-field-chip">nombre + apellido</span>
                                    <span class="api-field-chip">telefono</span>
                                    <span class="api-field-chip">correo / email</span>
                                    <span class="api-field-chip">direccion</span>
                                    <span class="api-field-chip">zona</span>
                                    <span class="api-field-chip">codigo_postal</span>
                                    <span class="api-field-chip">id_pais</span>
                                    <span class="api-field-chip">id_departamento</span>
                                    <span class="api-field-chip">id_municipio</span>
                                    <span class="api-field-chip">id_barrio</span>
                                    <span class="api-field-chip">departmentName</span>
                                    <span class="api-field-chip">municipalitiesName</span>
                                    <span class="api-field-chip">Location</span>
                                    <span class="api-field-chip">betweenStreets</span>
                                    <span class="api-field-chip">code_city</span>
                                    <span class="api-field-chip">latitud / longitud / coordenadas</span>
                                    <span class="api-field-chip">comentario</span>
                                    <span class="api-field-chip">fecha_entrega</span>
                                    <span class="api-field-chip">peso</span>
                                    <span class="api-field-chip">unidad_peso</span>
                                    <span class="api-field-chip">bultos</span>
                                    <span class="api-field-chip">observaciones_combo</span>
                                    <span class="api-field-chip">recoleccion</span>
                                </div>
                            </div>
                            <div class="alert alert-light border small py-2 px-3 mb-2">
                                <strong>Protecciones (<code>403</code>):</strong> Productos, precios, moneda, número de orden y estado están protegidos. No se permite editar pedidos bloqueados ni en estado terminal (<em>Entregado</em>, <em>Devuelto</em>, <em>Entregado-liquidado</em>, <em>Devolución-entregado a bodega</em> o <em>Cancelado</em>).
                            </div>
                            <div class="api-code-wrapper">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiActualizar">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiActualizar"><?= htmlspecialchars("curl -X PATCH \"{$apiBaseUrl}/pedidos/actualizar\" \\\n  -H \"Authorization: Bearer <TOKEN_JWT>\" \\\n  -H \"Content-Type: application/json\" \\\n  -d '{\n    \"numero_orden\": \"1043\",\n    \"nombre\": \"Carlos\",\n    \"apellido\": \"Mendoza\",\n    \"telefono\": \"88887777\",\n    \"direccion\": \"Nueva dirección exacta\",\n    \"fecha_entrega\": \"2026-12-10\",\n    \"peso\": 1.5,\n    \"unidad_peso\": \"kg\",\n    \"bultos\": 1\n  }'", ENT_QUOTES, 'UTF-8') ?></pre>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3. Agregar Comentario (abierto por defecto) -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="headingApiComentario">
                        <button class="accordion-button d-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseApiComentario" aria-expanded="true" aria-controls="collapseApiComentario">
                            <span class="api-method-badge api-method-post">POST</span>
                            <span class="font-monospace">/api/pedidos/comentario</span>
                            <span class="text-muted fw-normal small ms-1">— Agregar Comentario al Histórico</span>
                        </button>
                    </h2>
                    <div id="collapseApiComentario" class="accordion-collapse collapse show" aria-labelledby="headingApiComentario" data-bs-parent="#apiDocAccordion">
                        <div class="accordion-body">
                            <p class="small text-muted mb-2">
                                Agrega un nuevo comentario cronológico al seguimiento <strong>sin cambiar el estado del pedido</strong> y sin sobrescribir comentarios anteriores. Acepta <code>numero_orden</code> o <code>id_pedido</code>, y <code>comentario</code> (alias <code>observaciones</code>/<code>motivo</code>, 1–1,000 caracteres).
                            </p>
                            <div class="api-code-wrapper mb-3">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiComentario">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiComentario"><?= htmlspecialchars("curl -X POST \"{$apiBaseUrl}/pedidos/comentario\" \\\n  -H \"Authorization: Bearer <TOKEN_JWT>\" \\\n  -H \"Content-Type: application/json\" \\\n  -d '{\n    \"numero_orden\": \"1043\",\n    \"comentario\": \"Cliente solicita entregar después de las 3:00 PM\"\n  }'", ENT_QUOTES, 'UTF-8') ?></pre>
                            </div>
                            <div class="small fw-semibold text-muted mb-1">Ejemplo de respuesta (200 OK):</div>
                            <div class="api-code-wrapper">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiComentarioResp">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiComentarioResp">{
  "success": true,
  "message": "Comentario agregado al seguimiento del pedido 1043.",
  "data": {
    "id_historial": 51234,
    "id_pedido": 46208,
    "numero_orden": "1043",
    "id_estado": 1,
    "estado": "En bodega",
    "comentario": "Cliente solicita entregar después de las 3:00 PM",
    "realizado_por": "<?= htmlspecialchars($nombreUsuarioApi, ENT_QUOTES, 'UTF-8') ?>",
    "fecha": "2026-12-03 20:13:00"
  }
}</pre>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 4. Consultar Histórico -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="headingApiHistorial">
                        <button class="accordion-button collapsed d-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseApiHistorial" aria-expanded="false" aria-controls="collapseApiHistorial">
                            <span class="api-method-badge api-method-get">GET</span>
                            <span class="font-monospace">/api/pedidos/historial</span>
                            <span class="text-muted fw-normal small ms-1">— Consultar Histórico</span>
                        </button>
                    </h2>
                    <div id="collapseApiHistorial" class="accordion-collapse collapse" aria-labelledby="headingApiHistorial" data-bs-parent="#apiDocAccordion">
                        <div class="accordion-body">
                            <p class="small text-muted mb-2">
                                Devuelve el timeline completo del pedido (cambios de estado y comentarios). Cada elemento incluye <code>"tipo": "comentario"</code> o <code>"tipo": "cambio_estado"</code>.
                            </p>
                            <div class="api-code-wrapper">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiHistorial">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiHistorial"><?= htmlspecialchars("curl -X GET \"{$apiBaseUrl}/pedidos/historial?numero_orden=1043\" \\\n  -H \"Authorization: Bearer <TOKEN_JWT>\"", ENT_QUOTES, 'UTF-8') ?></pre>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 5. Consultar Permisos de Edición -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="headingApiPermisosGet">
                        <button class="accordion-button collapsed d-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseApiPermisosGet" aria-expanded="false" aria-controls="collapseApiPermisosGet">
                            <span class="api-method-badge api-method-get">GET</span>
                            <span class="font-monospace">/api/pedidos/permisos</span>
                            <span class="text-muted fw-normal small ms-1">— Consultar Permisos de Edición</span>
                        </button>
                    </h2>
                    <div id="collapseApiPermisosGet" class="accordion-collapse collapse" aria-labelledby="headingApiPermisosGet" data-bs-parent="#apiDocAccordion">
                        <div class="accordion-body">
                            <p class="small text-muted mb-2">
                                Permite verificar si la cuenta autenticada tiene habilitado <code>puede_editar_pedidos</code>, conocer la lista de <code>campos_editables</code> permitidos y consultar los <code>estados_terminales_bloqueados</code>. Un <strong>Administrador</strong> puede consultar los permisos de otro usuario enviando opcionalmente <code>?id_usuario=&lt;ID&gt;</code>, <code>?id_cliente=&lt;ID&gt;</code> o <code>?email=&lt;CORREO&gt;</code>.
                            </p>
                            <div class="api-code-wrapper mb-3">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiPermisosGet">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiPermisosGet"><?= htmlspecialchars("curl -X GET \"{$apiBaseUrl}/pedidos/permisos\" \\\n  -H \"Authorization: Bearer <TOKEN_JWT>\"", ENT_QUOTES, 'UTF-8') ?></pre>
                            </div>
                            <div class="small fw-semibold text-muted mb-1">Ejemplo de respuesta (200 OK):</div>
                            <div class="api-code-wrapper">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiPermisosGetResp">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiPermisosGetResp">{
  "success": true,
  "message": "Permisos de edición consultados correctamente.",
  "data": {
    "id_usuario": <?= (int)($uidApiDoc ?: 45) ?>,
    "nombre": "<?= htmlspecialchars($nombreUsuarioApi, ENT_QUOTES, 'UTF-8') ?>",
    "email": "<?= htmlspecialchars($emailUsuarioApi ?: 'cliente@ejemplo.com', ENT_QUOTES, 'UTF-8') ?>",
    "es_admin": false,
    "puede_editar_pedidos": true,
    "puede_editar_pedidos_flag": 1,
    "puede_agregar_comentarios": true,
    "todos_los_campos": false,
    "campos_editables": [
      "destinatario", "telefono", "correo", "direccion", "zona",
      "codigo_postal", "postalCode", "id_codigo_postal",
      "id_pais", "id_departamento", "id_municipio", "id_barrio",
      "departmentName", "municipalitiesName", "Location", "betweenStreets",
      "code_city", "latitud", "longitud", "comentario", "fecha_entrega",
      "peso", "unidad_peso", "bultos", "observaciones_combo", "recoleccion"
    ],
    "estados_terminales_bloqueados": [
      { "id": 3, "nombre": "Entregado" },
      { "id": 7, "nombre": "Devuelto" },
      { "id": 14, "nombre": "Entregado-liquidado" },
      { "id": 15, "nombre": "Devuelto a bodega" },
      { "id": 17, "nombre": "Cancelado" }
    ]
  }
}</pre>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 6. Activar / Desactivar Permiso por Cliente (Solo Admin) -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="headingApiPermisosPatch">
                        <button class="accordion-button collapsed d-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#collapseApiPermisosPatch" aria-expanded="false" aria-controls="collapseApiPermisosPatch">
                            <span class="api-method-badge api-method-patch">PATCH</span>
                            <span class="font-monospace">/api/pedidos/permisos</span>
                            <span class="text-muted fw-normal small ms-1">— Activar o Desactivar Permiso por Cliente</span>
                            <span class="badge bg-danger bg-opacity-10 text-danger border border-danger border-opacity-25 ms-1">Solo Admin</span>
                        </button>
                    </h2>
                    <div id="collapseApiPermisosPatch" class="accordion-collapse collapse" aria-labelledby="headingApiPermisosPatch" data-bs-parent="#apiDocAccordion">
                        <div class="accordion-body">
                            <p class="small text-muted mb-2">
                                Acepta <code>PATCH</code>, <code>PUT</code> o <code>POST</code> y permite a un <strong>Administrador</strong> habilitar (<code>true</code> / <code>1</code>) o deshabilitar (<code>false</code> / <code>0</code>) el permiso <code>puede_editar_pedidos</code> de un cliente identificándolo por <code>id_usuario</code>, <code>id_cliente</code> o <code>email</code>. Registra auditoría automática; las cuentas no administrativas reciben <code>403</code>.
                            </p>
                            <div class="api-code-wrapper mb-3">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiPermisosPatch">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiPermisosPatch"><?= htmlspecialchars("curl -X PATCH \"{$apiBaseUrl}/pedidos/permisos\" \\\n  -H \"Authorization: Bearer <TOKEN_JWT_ADMIN>\" \\\n  -H \"Content-Type: application/json\" \\\n  -d '{\n    \"email\": \"" . ($emailUsuarioApi ?: 'cliente@ejemplo.com') . "\",\n    \"puede_editar_pedidos\": true\n  }'", ENT_QUOTES, 'UTF-8') ?></pre>
                            </div>
                            <div class="small fw-semibold text-muted mb-1">Ejemplo de respuesta (200 OK):</div>
                            <div class="api-code-wrapper">
                                <button type="button" class="api-copy-btn" data-copy-target="#codeApiPermisosPatchResp">
                                    <i class="bi bi-clipboard"></i>Copiar
                                </button>
<pre class="api-code-block" id="codeApiPermisosPatchResp">{
  "success": true,
  "message": "Permiso puede_editar_pedidos habilitado correctamente para <?= htmlspecialchars($nombreUsuarioApi, ENT_QUOTES, 'UTF-8') ?>.",
  "data": {
    "id_usuario": <?= (int)($uidApiDoc ?: 45) ?>,
    "nombre": "<?= htmlspecialchars($nombreUsuarioApi, ENT_QUOTES, 'UTF-8') ?>",
    "email": "<?= htmlspecialchars($emailUsuarioApi ?: 'cliente@ejemplo.com', ENT_QUOTES, 'UTF-8') ?>",
    "puede_editar_pedidos": true,
    "puede_editar_pedidos_flag": 1,
    "valor_anterior": 0,
    "actualizado": true
  }
}</pre>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Códigos HTTP -->
            <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top small text-muted align-items-center">
                <span class="fw-semibold text-dark me-1">Códigos HTTP:</span>
                <span><span class="badge bg-success">200</span> Éxito</span>
                <span><span class="badge bg-secondary">400</span> Solicitud inválida</span>
                <span><span class="badge bg-warning text-dark">401</span> Token inválido/faltante</span>
                <span><span class="badge bg-danger">403</span> Sin permiso o estado protegido</span>
                <span><span class="badge bg-dark">404</span> Pedido no encontrado</span>
                <span><span class="badge bg-info text-dark">422</span> Error de validación</span>
            </div>
        </div>
    </div>
</div>

<?php include("vista/includes/footer.php"); ?>

<script>
// Copiar configuración o ejemplos API al portapapeles
(function() {
    function fallbackCopy(text) {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
    }

    document.querySelectorAll('.api-copy-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            let text = '';
            const directVal = this.getAttribute('data-copy-value');
            const targetSel = this.getAttribute('data-copy-target');

            if (directVal !== null) {
                text = directVal;
            } else if (targetSel) {
                const targetEl = document.querySelector(targetSel);
                text = targetEl ? targetEl.textContent : '';
            }
            if (!text) return;

            const showCopied = () => {
                const origHtml = btn.dataset._origHtml || btn.innerHTML;
                btn.dataset._origHtml = origHtml;
                btn.innerHTML = '<i class="bi bi-check2"></i>Copiado';
                clearTimeout(btn._copyTimer);
                btn._copyTimer = setTimeout(() => {
                    btn.innerHTML = origHtml;
                }, 1800);
            };

            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                navigator.clipboard.writeText(text).then(showCopied).catch(() => {
                    fallbackCopy(text);
                    showCopied();
                });
            } else {
                fallbackCopy(text);
                showCopied();
            }
        });
    });
})();
</script>
