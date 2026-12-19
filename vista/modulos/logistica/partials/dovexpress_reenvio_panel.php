<?php
/**
 * Parcial de UI y JavaScript para gestión de pedidos no enviados por reenvío a DovExpress.
 *
 * Modos soportados ($dovPanelMode):
 *  - 'dashboard' (default): Modales de edición individual y masiva por Excel + JS completo para tab #pills-dovexpress.
 *  - 'detail': Solo modal de edición individual (#modalEditarDovExpress) + JS para vista logistica/ver/{id}.
 */
$dovPanelMode = $dovPanelMode ?? 'dashboard';
$dovBaseUrl   = defined('RUTA_URL') ? RUTA_URL : '/';
?>

<!-- ===== MODAL: EDITAR PEDIDO Y REENVIAR A DOVEXPRESS ===== -->
<div class="modal fade" id="modalEditarDovExpress" tabindex="-1" aria-labelledby="modalEditarDovExpressLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #061C4C 0%, #0B4EA2 100%);">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="modalEditarDovExpressLabel">
                        <i class="bi bi-pencil-square me-2"></i>Corregir y Reenviar Pedido <span id="dovEditOrdenBadge" class="badge bg-warning text-dark ms-1">#</span>
                    </h5>
                    <small class="opacity-75" id="dovEditSubtitulo">Completa o corrige los datos requeridos por DovExpress</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>

            <div class="modal-body p-4">
                <!-- Alerta con feedback exacto de la integración -->
                <div class="alert alert-danger border-0 shadow-sm mb-3" id="dovEditFeedbackBox">
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-exclamation-octagon-fill fs-5 flex-shrink-0 mt-1"></i>
                        <div class="flex-grow-1">
                            <div class="fw-bold mb-1">Respuesta / Motivo del rechazo o pendiente:</div>
                            <div class="small" id="dovEditMotivoResumen"></div>
                            <div id="dovEditRespuestaDetalleWrap" class="mt-2 d-none">
                                <a class="small text-danger fw-semibold text-decoration-underline" data-bs-toggle="collapse" href="#dovEditRespuestaCollapse" role="button">
                                    Ver detalle técnico de integración
                                </a>
                                <div class="collapse mt-1" id="dovEditRespuestaCollapse">
                                    <pre class="bg-white border rounded p-2 small mb-0 text-dark" style="white-space:pre-wrap;max-height:130px;overflow:auto;" id="dovEditRespuestaDetalle"></pre>
                                </div>
                            </div>
                            <div class="mt-2 d-flex flex-wrap gap-1" id="dovEditCamposSugeridosWrap"></div>
                        </div>
                    </div>
                </div>

                <!-- Buscador de Códigos Postales Costa Rica -->
                <div class="card bg-light border mb-3">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                            <label class="form-label fw-bold small mb-0 text-primary">
                                <i class="bi bi-geo-alt-fill me-1"></i>Buscador rápido de Código Postal Costa Rica
                            </label>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="dovCpAutoFillGeo" checked>
                                <label class="form-check-label small text-muted" for="dovCpAutoFillGeo">Completar Provincia / Cantón / Distrito</label>
                            </div>
                        </div>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                            <input type="text" class="form-control" id="dovCpSearchInput" placeholder="Buscar por distrito, cantón, provincia o código (ej: Escazú, 10203)...">
                            <button class="btn btn-outline-secondary" type="button" onclick="DovExpressReenvio.buscarCp()">Buscar</button>
                        </div>
                        <div id="dovCpResultados" class="list-group mt-2 d-none" style="max-height:170px;overflow-y:auto;"></div>
                    </div>
                </div>

                <!-- Formulario de campos editables -->
                <form id="formEditarDovExpress" onsubmit="return false;">
                    <input type="hidden" id="dovEditIdPedido" value="0">
                    <div class="row g-3">
                        <div class="col-md-4" data-dov-field-wrap="codigo_postal">
                            <label class="form-label small fw-bold" for="dovEditCodigoPostal">
                                Código Postal <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-dov-req-badge="codigo_postal">Falta / Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditCodigoPostal" maxlength="20" placeholder="Ej: 10203">
                        </div>
                        <div class="col-md-5" data-dov-field-wrap="destinatario">
                            <label class="form-label small fw-bold" for="dovEditDestinatario">
                                Destinatario <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-dov-req-badge="destinatario">Falta / Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditDestinatario" maxlength="255">
                        </div>
                        <div class="col-md-3" data-dov-field-wrap="telefono">
                            <label class="form-label small fw-bold" for="dovEditTelefono">
                                Teléfono
                                <span class="badge bg-warning text-dark ms-1 d-none" data-dov-req-badge="telefono">Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditTelefono" maxlength="20">
                        </div>

                        <div class="col-12" data-dov-field-wrap="direccion">
                            <label class="form-label small fw-bold" for="dovEditDireccion">
                                Dirección de entrega <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-dov-req-badge="direccion">Falta / Reportado</span>
                            </label>
                            <textarea class="form-control form-control-sm" id="dovEditDireccion" rows="2" maxlength="2000"></textarea>
                        </div>

                        <div class="col-md-4" data-dov-field-wrap="departamento">
                            <label class="form-label small fw-bold" for="dovEditDepartamento">
                                Provincia / Departamento
                                <span class="badge bg-warning text-dark ms-1 d-none" data-dov-req-badge="departamento">Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditDepartamento" maxlength="150">
                        </div>
                        <div class="col-md-4" data-dov-field-wrap="municipio">
                            <label class="form-label small fw-bold" for="dovEditMunicipio">
                                Cantón / Municipio
                                <span class="badge bg-warning text-dark ms-1 d-none" data-dov-req-badge="municipio">Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditMunicipio" maxlength="150">
                        </div>
                        <div class="col-md-4" data-dov-field-wrap="ubicacion">
                            <label class="form-label small fw-bold" for="dovEditUbicacion">
                                Distrito / Barrio
                                <span class="badge bg-warning text-dark ms-1 d-none" data-dov-req-badge="ubicacion">Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditUbicacion" maxlength="255">
                        </div>

                        <div class="col-md-5" data-dov-field-wrap="entre_calles">
                            <label class="form-label small fw-bold" for="dovEditEntreCalles">Entre Calles / Señas</label>
                            <input type="text" class="form-control form-control-sm" id="dovEditEntreCalles" maxlength="255">
                        </div>
                        <div class="col-md-5" data-dov-field-wrap="comentario">
                            <label class="form-label small fw-bold" for="dovEditComentario">
                                Comentario / Notas de entrega
                                <span class="badge bg-warning text-dark ms-1 d-none" data-dov-req-badge="comentario">Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="dovEditComentario" maxlength="1000">
                        </div>
                        <div class="col-md-2" data-dov-field-wrap="peso">
                            <label class="form-label small fw-bold" for="dovEditPeso">
                                Peso (kg)
                                <span class="badge bg-warning text-dark ms-1 d-none" data-dov-req-badge="peso">Reportado</span>
                            </label>
                            <input type="number" step="0.01" min="0.01" class="form-control form-control-sm" id="dovEditPeso" placeholder="Ej: 0.5">
                        </div>
                    </div>
                </form>

                <div id="dovEditResultadoBox" class="alert d-none mt-3 mb-0"></div>
            </div>

            <div class="modal-footer bg-light d-flex justify-content-between flex-wrap gap-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="dovBtnSoloGuardar" onclick="DovExpressReenvio.guardarEdicion(false)">
                        <i class="bi bi-save me-1"></i>Solo Guardar
                    </button>
                    <button type="button" class="btn btn-success btn-sm fw-semibold" id="dovBtnGuardarYReenviar" onclick="DovExpressReenvio.guardarEdicion(true)">
                        <i class="bi bi-send-check-fill me-1"></i>Guardar y Reenviar a DovExpress
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($dovPanelMode === 'dashboard'): ?>
<!-- ===== MODAL: IMPORTAR EXCEL PARA CORREGIR Y REENVIAR (DOVEXPRESS) ===== -->
<div class="modal fade" id="modalBulkDovExpress" tabindex="-1" aria-labelledby="modalBulkDovExpressLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #061C4C 0%, #0B4EA2 100%);">
                <h5 class="modal-title fw-bold" id="modalBulkDovExpressLabel">
                    <i class="bi bi-file-earmark-spreadsheet me-2"></i>Corrección Masiva por Excel y Reenvío — DovExpress
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>

            <div class="modal-body p-4">
                <!-- Indicador de pasos -->
                <div class="d-flex align-items-center mb-4">
                    <span class="badge rounded-pill bg-primary me-2" id="dovBulkStep1Badge">1</span>
                    <span class="fw-semibold me-3" id="dovBulkStep1Label">Descargar y Subir Excel</span>
                    <div class="flex-grow-1 border-top mx-2"></div>
                    <span class="badge rounded-pill bg-secondary me-2" id="dovBulkStep2Badge">2</span>
                    <span class="text-muted me-3" id="dovBulkStep2Label">Vista Previa</span>
                    <div class="flex-grow-1 border-top mx-2"></div>
                    <span class="badge rounded-pill bg-secondary me-2" id="dovBulkStep3Badge">3</span>
                    <span class="text-muted" id="dovBulkStep3Label">Resultado y Reenvío</span>
                </div>

                <!-- PASO 1 -->
                <div id="dovBulkPaso1">
                    <div class="alert alert-info border-0 shadow-sm mb-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-info-circle-fill fs-5 flex-shrink-0"></i>
                            <div class="small">
                                <strong>Flujo recomendado:</strong>
                                <ol class="mb-1 ps-3">
                                    <li>Descarga el Excel con tus pedidos pendientes/fallidos de DovExpress. Incluye el <strong>motivo de error</strong>, las celdas faltantes resaltadas y una segunda pestaña con el <strong>Catálogo de Códigos Postales de Costa Rica</strong>.</li>
                                    <li>Corrige los campos necesarios (por ejemplo <code>codigo_postal</code>, <code>direccion</code>, <code>departamento</code>, <code>municipio</code>, etc.) y guarda el archivo.</li>
                                    <li>Súbelo aquí para validar los cambios y ejecutar automáticamente el reenvío a DovExpress.</li>
                                </ol>
                                <span class="text-muted">Columnas de diagnóstico (<code>estado_reenvio</code>, <code>motivo_error</code>, <code>campos_faltantes</code>) son informativas y se ignoran al importar.</span>
                            </div>
                        </div>
                    </div>

                    <div class="card bg-light border mb-3">
                        <div class="card-body d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                            <div>
                                <div class="fw-bold text-dark"><i class="bi bi-table me-1 text-success"></i>Plantilla con pedidos pendientes DovExpress (.xlsx)</div>
                                <div class="small text-muted">Exporta únicamente los pedidos que aún no se han enviado por reenvío, con diagnóstico y catálogo CP CR incluido.</div>
                            </div>
                            <button type="button" class="btn btn-success btn-sm fw-semibold flex-shrink-0" onclick="DovExpressReenvio.descargarExcel()">
                                <i class="bi bi-cloud-arrow-down-fill me-1"></i>Descargar Excel (.xlsx)
                            </button>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="dovBulkFileInput" class="form-label fw-bold">Seleccionar archivo Excel o CSV corregido (.xlsx, .xls, .csv)</label>
                        <input type="file" class="form-control form-control-lg" id="dovBulkFileInput" accept=".xlsx,.xls,.csv">
                        <div class="form-text">Máximo 10,000 filas. Columnas requeridas: <code>numero_orden</code> (o <code>id_pedido</code>) y al menos un campo editable.</div>
                    </div>
                    <div id="dovBulkUploadError" class="alert alert-danger d-none"></div>
                </div>

                <!-- PASO 2 -->
                <div id="dovBulkPaso2" class="d-none">
                    <div class="row g-3 mb-3">
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 bg-light shadow-sm">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-dark" id="dovBulkTotalCount">0</div>
                                    <small class="text-secondary">Total Filas</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 shadow-sm" style="background:#d6f0e0;">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-success" id="dovBulkChangedCount">0</div>
                                    <small class="text-success fw-semibold">Con Cambios</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 shadow-sm" style="background:#fadadd;">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-danger" id="dovBulkErrorCount">0</div>
                                    <small class="text-danger fw-semibold">Errores</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 shadow-sm" style="background:#fff4cc;">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-warning" id="dovBulkWarnCount">0</div>
                                    <small class="text-muted fw-semibold">Advertencias</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="dovBulkErrorList" class="mb-3"></div>
                    <div id="dovBulkWarnList" class="mb-3"></div>

                    <div class="card border mb-3 bg-light">
                        <div class="card-body py-2 px-3 d-flex flex-wrap gap-4 align-items-center">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="dovBulkChkReenviar" checked>
                                <label class="form-check-label fw-semibold small text-dark" for="dovBulkChkReenviar">
                                    Reenviar automáticamente a DovExpress los pedidos actualizados
                                </label>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="dovBulkChkSinCambios">
                                <label class="form-check-label small text-muted" for="dovBulkChkSinCambios">
                                    Intentar reenvío también en filas pendientes sin cambios
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive border rounded bg-white" style="max-height:360px;">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>Fila</th>
                                    <th># Orden</th>
                                    <th>Destinatario</th>
                                    <th>Cambios Detectados</th>
                                    <th>Estado Post-Edición</th>
                                </tr>
                            </thead>
                            <tbody id="dovBulkPreviewBody"></tbody>
                        </table>
                    </div>
                </div>

                <!-- PASO 3 -->
                <div id="dovBulkPaso3" class="d-none">
                    <div id="dovBulkResultSummary" class="mb-3"></div>
                    <div class="table-responsive border rounded bg-white" style="max-height:360px;">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th># Orden</th>
                                    <th>Destinatario</th>
                                    <th>Edición</th>
                                    <th>Reenvío DovExpress</th>
                                    <th>Guía / Respuesta</th>
                                </tr>
                            </thead>
                            <tbody id="dovBulkResultBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="dovBulkBtnAtras" onclick="DovExpressReenvio.volverPaso1Bulk()">
                    <i class="bi bi-arrow-left me-1"></i>Volver a subir
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="dovBulkBtnPreview" onclick="DovExpressReenvio.enviarPreviewBulk()">
                    <i class="bi bi-eye me-1"></i>Vista previa
                </button>
                <button type="button" class="btn btn-success btn-sm fw-semibold d-none" id="dovBulkBtnConfirmar" onclick="DovExpressReenvio.confirmarBulk()">
                    <i class="bi bi-send-check-fill me-1"></i>Confirmar, Actualizar y Reenviar
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function() {
    const BASE = <?= json_encode($dovBaseUrl) ?>;
    const MODE = <?= json_encode($dovPanelMode) ?>;

    let _items = [];
    let _loadedOnce = false;
    let _tipoFiltro = 'todos';
    let _bulkJobId = null;
    let _cpSearchTimer = null;

    function escDov(str) {
        const d = document.createElement('div');
        d.textContent = (str == null) ? '' : String(str);
        return d.innerHTML;
    }

    function actualizarBadgesGlobales(resumen) {
        if (!resumen) return;
        const total = Number(resumen.total || 0);
        const failed = Number(resumen.failed || 0);
        const neverSent = Number(resumen.never_sent || 0);
        const paused = Number(resumen.paused || 0);
        const scheduled = Number(resumen.scheduled || 0);

        // Banner superior
        const banner = document.getElementById('dovExpressAlertBanner');
        if (banner) {
            banner.classList.toggle('d-none', total === 0);
            const spTot = document.getElementById('dovBannerTotal');
            const spBtn = document.getElementById('dovBannerBtnCount');
            const desg  = document.getElementById('dovBannerDesglose');
            if (spTot) spTot.textContent = total;
            if (spBtn) spBtn.textContent = total;
            if (desg) {
                const partes = [];
                if (failed > 0)    partes.push('<strong>' + failed + '</strong> con error de integración');
                if (neverSent > 0) partes.push('<strong>' + neverSent + '</strong> sin intento de envío');
                if (paused > 0)    partes.push('<strong>' + paused + '</strong> retenido(s) en cola');
                if (scheduled > 0) partes.push('<strong>' + scheduled + '</strong> programado(s) para corte');
                desg.innerHTML = partes.length
                    ? partes.join(' · ')
                    : 'Todos los pedidos elegibles ya fueron enviados a DovExpress.';
            }
        }

        // Badge del Tab
        const tabBadge = document.getElementById('badgeDovExpressCount');
        const tabIcon  = document.getElementById('iconDovExpressTab');
        if (tabBadge) {
            tabBadge.textContent = total;
            tabBadge.className = 'badge rounded-pill ' + (total > 0 ? 'bg-danger' : 'bg-success');
        }
        if (tabIcon) {
            tabIcon.className = 'bi bi-exclamation-octagon-fill ' + (total > 0 ? 'text-danger' : 'text-success');
        }

        // KPIs internos del tab
        const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setTxt('dovKpiTotal', total);
        setTxt('dovKpiFailed', failed);
        setTxt('dovKpiNeverSent', neverSent);
        setTxt('dovKpiPaused', paused);
        setTxt('dovKpiScheduled', scheduled);
        setTxt('dovHeaderCount', total);
    }

    function renderTabla() {
        const tbody = document.getElementById('dovTablaBody');
        if (!tbody) return;
        const chkAll = document.getElementById('dovChkAll');
        if (chkAll) chkAll.checked = false;
        actualizarContadorSeleccion();

        if (!_items.length) {
            const msgEmpty = _tipoFiltro === 'scheduled'
                ? 'No hay pedidos programados esperando corte en este momento.'
                : '¡Excelente! No hay pedidos pendientes de reenvío a DovExpress con este filtro.';
            tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-muted"><i class="bi bi-check-circle-fill text-success fs-3 d-block mb-2"></i>' + msgEmpty + '</td></tr>';
            return;
        }

        tbody.innerHTML = _items.map(it => {
            const badgeEstado = it.estado_reenvio === 'failed'
                ? '<span class="badge bg-danger"><i class="bi bi-x-circle-fill me-1"></i>Error HTTP ' + escDov(it.http_status || '—') + '</span>'
                : (it.estado_reenvio === 'scheduled'
                    ? '<span class="badge" style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;"><i class="bi bi-clock-fill me-1"></i>Programado</span>'
                      + (it.scheduled_local_label ? '<div class="small fw-semibold mt-1" style="color:#5b21b6;">' + (it.scheduled_is_due ? '⚠️ Corte vencido: ' : 'Sale: ') + escDov(it.scheduled_local_label) + '</div>' : '')
                    : (it.estado_reenvio === 'paused'
                        ? '<span class="badge bg-warning text-dark"><i class="bi bi-pause-circle-fill me-1"></i>En cola / Pendiente</span>'
                        : '<span class="badge bg-secondary"><i class="bi bi-clock-history me-1"></i>Sin enviar</span>'));

            const cpHtml = it.codigo_postal
                ? '<span class="badge bg-light text-dark border font-monospace">CP: ' + escDov(it.codigo_postal) + '</span>'
                : '<span class="badge bg-danger bg-opacity-10 text-danger border border-danger">Sin Código Postal</span>';

            const geoLine = [it.departamento, it.municipio, it.ubicacion].filter(Boolean).map(escDov).join(' · ');

            const chipsSugeridos = (it.campos_sugeridos_labels || []).map(lbl =>
                '<span class="badge bg-warning text-dark me-1 mb-1"><i class="bi bi-exclamation-circle me-1"></i>' + escDov(lbl) + '</span>'
            ).join('');

            const tieneDetalle = it.respuesta_integracion && it.respuesta_integracion !== it.motivo_resumen;
            const motivoCls = (it.estado_reenvio === 'scheduled' && !(it.campos_sugeridos_labels || []).length)
                ? 'small fw-semibold'
                : 'small text-danger fw-semibold';
            const motivoStyle = (it.estado_reenvio === 'scheduled' && !(it.campos_sugeridos_labels || []).length)
                ? 'style="color:#5b21b6;"'
                : '';

            return `
                <tr>
                    <td>
                        <input type="checkbox" class="form-check-input dov-row-chk" value="${it.id}" onchange="DovExpressReenvio.actualizarSeleccion()">
                    </td>
                    <td>
                        <div class="fw-bold">
                            <a href="${BASE}logistica/ver/${it.id}" class="text-decoration-none">#${escDov(it.numero_orden)}</a>
                        </div>
                        <div class="small fw-semibold text-dark">${escDov(it.destinatario || '—')}</div>
                        <div class="text-muted" style="font-size:0.75rem;"><i class="bi bi-telephone me-1"></i>${escDov(it.telefono || '—')}</div>
                        ${it.cliente_nombre ? `<div class="text-muted" style="font-size:0.72rem;">Cliente: ${escDov(it.cliente_nombre)}</div>` : ''}
                    </td>
                    <td>
                        <div class="small text-dark">${escDov(it.direccion || 'Sin dirección')}</div>
                        ${geoLine ? `<div class="text-muted" style="font-size:0.75rem;">${geoLine}</div>` : ''}
                        <div class="mt-1">${cpHtml}</div>
                    </td>
                    <td>
                        <div>${badgeEstado}</div>
                        <div class="text-muted mt-1" style="font-size:0.74rem;">
                            Intentos: <strong>${escDov(it.attempts)}</strong>
                            ${it.last_attempt_at ? '<br>' + escDov(it.last_attempt_at) : ''}
                        </div>
                    </td>
                    <td style="max-width:340px;">
                        <div class="${motivoCls}" ${motivoStyle}>${escDov(it.motivo_resumen)}</div>
                        ${chipsSugeridos ? `<div class="mt-1">${chipsSugeridos}</div>` : ''}
                        ${tieneDetalle ? `
                            <div class="mt-1">
                                <a class="small text-decoration-underline text-secondary" data-bs-toggle="collapse" href="#dovDet_${it.id}">Ver respuesta completa</a>
                                <div class="collapse mt-1" id="dovDet_${it.id}">
                                    <pre class="bg-light border rounded p-2 mb-0" style="font-size:0.72rem;white-space:pre-wrap;max-height:110px;overflow:auto;">${escDov(it.respuesta_integracion)}</pre>
                                </div>
                            </div>` : ''}
                    </td>
                    <td class="text-end">
                        <div class="d-flex justify-content-end gap-1 flex-wrap">
                            <button type="button" class="btn btn-sm btn-primary" onclick="DovExpressReenvio.editarPorId(${it.id})" title="${it.estado_reenvio === 'scheduled' ? 'Corregir datos (guardar o adelantar envío)' : 'Corregir datos y reenviar'}">
                                <i class="bi bi-pencil-square me-1"></i>${it.estado_reenvio === 'scheduled' ? 'Corregir datos' : 'Editar y Reenviar'}
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-success" onclick="DovExpressReenvio.reenviarUno(${it.id}, '${escDov(it.numero_orden)}')" title="${it.estado_reenvio === 'scheduled' ? 'Adelantar envío ahora' : 'Reintentar envío con los datos actuales'}">
                                <i class="bi bi-send-fill"></i>
                            </button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function actualizarContadorSeleccion() {
        const count = document.querySelectorAll('.dov-row-chk:checked').length;
        const btn   = document.getElementById('btnDovReenviarSel');
        const sp    = document.getElementById('dovSelCount');
        if (sp) sp.textContent = count;
        if (btn) btn.classList.toggle('d-none', count === 0);
    }

    function rellenarModalEdicion(item) {
        document.getElementById('dovEditIdPedido').value = item.id || item.id_pedido || 0;
        document.getElementById('dovEditOrdenBadge').textContent = '#' + (item.numero_orden || '');
        document.getElementById('dovEditSubtitulo').textContent =
            (item.estado_reenvio_label || 'Pendiente') + (item.cliente_nombre ? (' · ' + item.cliente_nombre) : '');

        document.getElementById('dovEditMotivoResumen').textContent = item.motivo_resumen || 'Pendiente de envío a DovExpress.';
        const fbBox = document.getElementById('dovEditFeedbackBox');
        if (fbBox) {
            const esProgOk = (item.estado_reenvio === 'scheduled' && !(item.campos_sugeridos_labels || []).length);
            fbBox.classList.toggle('alert-danger', !esProgOk);
            fbBox.classList.toggle('alert-info', esProgOk);
        }

        const respWrap = document.getElementById('dovEditRespuestaDetalleWrap');
        const respPre  = document.getElementById('dovEditRespuestaDetalle');
        if (item.respuesta_integracion && item.respuesta_integracion !== item.motivo_resumen) {
            respPre.textContent = item.respuesta_integracion;
            respWrap.classList.remove('d-none');
        } else {
            respPre.textContent = '';
            respWrap.classList.add('d-none');
        }

        const sugWrap = document.getElementById('dovEditCamposSugeridosWrap');
        const labels  = item.campos_sugeridos_labels || [];
        sugWrap.innerHTML = labels.length
            ? '<span class="small fw-semibold text-dark me-1">Campos a revisar:</span>' +
              labels.map(l => '<span class="badge bg-warning text-dark">' + escDov(l) + '</span>').join(' ')
            : '';

        const c = item.campos_actuales || item;
        document.getElementById('dovEditCodigoPostal').value = c.codigo_postal || '';
        document.getElementById('dovEditDestinatario').value = c.destinatario || '';
        document.getElementById('dovEditTelefono').value     = c.telefono || '';
        document.getElementById('dovEditDireccion').value    = c.direccion || '';
        document.getElementById('dovEditDepartamento').value = c.departamento || '';
        document.getElementById('dovEditMunicipio').value    = c.municipio || '';
        document.getElementById('dovEditUbicacion').value    = c.ubicacion || '';
        document.getElementById('dovEditEntreCalles').value  = c.entre_calles || '';
        document.getElementById('dovEditComentario').value   = c.comentario || '';
        document.getElementById('dovEditPeso').value         = c.peso || '';

        // Limpiar y aplicar resaltado a campos sugeridos
        const sugKeys = item.campos_sugeridos || [];
        document.querySelectorAll('[data-dov-field-wrap]').forEach(wrap => {
            const key   = wrap.getAttribute('data-dov-field-wrap');
            const input = wrap.querySelector('input, textarea');
            const badge = wrap.querySelector('[data-dov-req-badge]');
            const esSug = sugKeys.includes(key);
            if (input) {
                input.classList.toggle('border-danger', esSug);
                input.classList.toggle('border-2', esSug);
                input.classList.toggle('bg-warning-subtle', esSug);
            }
            if (badge) {
                badge.classList.toggle('d-none', !esSug);
            }
        });

        document.getElementById('dovCpSearchInput').value = '';
        const resCp = document.getElementById('dovCpResultados');
        resCp.innerHTML = '';
        resCp.classList.add('d-none');

        const resBox = document.getElementById('dovEditResultadoBox');
        resBox.classList.add('d-none');
        resBox.textContent = '';

        const modalEl = document.getElementById('modalEditarDovExpress');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function setBulkStep(paso) {
        [1, 2, 3].forEach(n => {
            const b = document.getElementById('dovBulkStep' + n + 'Badge');
            const l = document.getElementById('dovBulkStep' + n + 'Label');
            if (!b || !l) return;
            if (n < paso)   { b.className = 'badge rounded-pill bg-success me-2';   l.className = 'text-muted me-3'; }
            if (n === paso) { b.className = 'badge rounded-pill bg-primary me-2';   l.className = 'fw-semibold me-3'; }
            if (n > paso)   { b.className = 'badge rounded-pill bg-secondary me-2'; l.className = 'text-muted'; }
        });
    }

    const api = {
        irATab: function() {
            const tabBtn = document.getElementById('pills-dovexpress-tab');
            if (tabBtn) {
                bootstrap.Tab.getOrCreateInstance(tabBtn).show();
                history.pushState(null, '', '?tab=dovexpress');
                api.cargarLista(false);
                tabBtn.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        },

        seleccionarTipo: function(tipo) {
            _tipoFiltro = tipo || 'todos';
            document.querySelectorAll('.dov-kpi-card').forEach(el => {
                el.classList.toggle('border-primary', el.dataset.dovTipo === _tipoFiltro);
                el.classList.toggle('shadow', el.dataset.dovTipo === _tipoFiltro);
            });
            api.cargarLista(true);
        },

        cargarLista: function(force) {
            if (MODE !== 'dashboard') return;
            if (_loadedOnce && !force) return;

            const tbody = document.getElementById('dovTablaBody');
            const icon  = document.getElementById('dovRefreshIcon');
            if (icon) icon.classList.add('spin-icon');
            if (tbody) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Cargando pedidos pendientes de reenvío DovExpress...</td></tr>';
            }

            const params = new URLSearchParams();
            params.set('tipo', _tipoFiltro);
            const s  = document.getElementById('dovFiltroSearch')?.value.trim() || '';
            const fd = document.getElementById('dovFiltroDesde')?.value || '';
            const fh = document.getElementById('dovFiltroHasta')?.value || '';
            if (s)  params.set('search', s);
            if (fd) params.set('fecha_desde', fd);
            if (fh) params.set('fecha_hasta', fh);

            fetch(BASE + 'logistica/dovexpress/pendientes?' + params.toString(), { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    _loadedOnce = true;
                    if (!data.ok) {
                        if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">' + escDov(data.error || 'Error al cargar') + '</td></tr>';
                        return;
                    }
                    _items = data.items || [];
                    actualizarBadgesGlobales(data.kpis);
                    renderTabla();
                })
                .catch(err => {
                    if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">Error de red: ' + escDov(err.message) + '</td></tr>';
                })
                .finally(() => {
                    if (icon) icon.classList.remove('spin-icon');
                });
        },

        toggleSelectAll: function(master) {
            document.querySelectorAll('.dov-row-chk').forEach(c => { c.checked = !!master.checked; });
            actualizarContadorSeleccion();
        },

        actualizarSeleccion: actualizarContadorSeleccion,

        descargarExcel: function() {
            const params = new URLSearchParams();
            params.set('tipo', _tipoFiltro);
            const s  = document.getElementById('dovFiltroSearch')?.value.trim() || '';
            const fd = document.getElementById('dovFiltroDesde')?.value || '';
            const fh = document.getElementById('dovFiltroHasta')?.value || '';
            if (s)  params.set('search', s);
            if (fd) params.set('fecha_desde', fd);
            if (fh) params.set('fecha_hasta', fh);
            window.location.href = BASE + 'logistica/dovexpress/exportar-excel?' + params.toString();
        },

        abrirModalEditar: function(item) {
            if (!item) return;
            rellenarModalEdicion(item);
        },

        editarPorId: function(idPedido) {
            const found = _items.find(x => Number(x.id) === Number(idPedido));
            if (found) {
                rellenarModalEdicion(found);
                return;
            }
            fetch(BASE + 'logistica/dovexpress/pendientes?tipo=todos&limit=1000', { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    if (data.ok) {
                        _items = data.items || [];
                        _loadedOnce = true;
                        actualizarBadgesGlobales(data.kpis);
                        const f2 = _items.find(x => Number(x.id) === Number(idPedido));
                        if (f2) {
                            rellenarModalEdicion(f2);
                        } else {
                            Swal.fire('Aviso', 'Este pedido ya fue enviado o no requiere corrección en DovExpress.', 'info');
                        }
                    } else {
                        Swal.fire('Error', data.error || 'No se pudo cargar el pedido.', 'error');
                    }
                })
                .catch(err => Swal.fire('Error de red', err.message, 'error'));
        },

        buscarCp: function() {
            const q = document.getElementById('dovCpSearchInput')?.value.trim() || '';
            const list = document.getElementById('dovCpResultados');
            if (!list) return;
            if (!q) {
                list.classList.add('d-none');
                list.innerHTML = '';
                return;
            }
            fetch(BASE + 'logistica/dovexpress/buscar-cp?q=' + encodeURIComponent(q) + '&limit=20', { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    const items = (data.ok && data.items) ? data.items : [];
                    if (!items.length) {
                        list.innerHTML = '<div class="list-group-item small text-muted">Sin resultados para "' + escDov(q) + '"</div>';
                        list.classList.remove('d-none');
                        return;
                    }
                    list.innerHTML = '';
                    items.forEach(cp => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'list-group-item list-group-item-action py-1 px-2 small d-flex justify-content-between align-items-center';
                        btn.innerHTML = '<span><strong class="font-monospace text-primary">' + escDov(cp.codigo_postal) + '</strong> — ' +
                            escDov([cp.departamento, cp.municipio, cp.barrio].filter(Boolean).join(' · ')) +
                            '</span><span class="badge bg-light text-dark border">Usar</span>';
                        btn.addEventListener('click', () => {
                            document.getElementById('dovEditCodigoPostal').value = cp.codigo_postal || '';
                            const autoGeo = document.getElementById('dovCpAutoFillGeo')?.checked;
                            if (autoGeo) {
                                if (cp.departamento) document.getElementById('dovEditDepartamento').value = cp.departamento;
                                if (cp.municipio)    document.getElementById('dovEditMunicipio').value    = cp.municipio;
                                if (cp.barrio)       document.getElementById('dovEditUbicacion').value    = cp.barrio;
                            }
                            list.classList.add('d-none');
                        });
                        list.appendChild(btn);
                    });
                    list.classList.remove('d-none');
                })
                .catch(() => {});
        },

        guardarEdicion: function(reenviar) {
            const idPedido = Number(document.getElementById('dovEditIdPedido').value || 0);
            if (!idPedido) return;

            const campos = {
                codigo_postal: document.getElementById('dovEditCodigoPostal').value.trim(),
                destinatario:  document.getElementById('dovEditDestinatario').value.trim(),
                telefono:      document.getElementById('dovEditTelefono').value.trim(),
                direccion:     document.getElementById('dovEditDireccion').value.trim(),
                departamento:  document.getElementById('dovEditDepartamento').value.trim(),
                municipio:     document.getElementById('dovEditMunicipio').value.trim(),
                ubicacion:     document.getElementById('dovEditUbicacion').value.trim(),
                entre_calles:  document.getElementById('dovEditEntreCalles').value.trim(),
                comentario:    document.getElementById('dovEditComentario').value.trim(),
                peso:          document.getElementById('dovEditPeso').value.trim(),
            };

            const btnSave = document.getElementById('dovBtnSoloGuardar');
            const btnSend = document.getElementById('dovBtnGuardarYReenviar');
            const resBox  = document.getElementById('dovEditResultadoBox');
            btnSave.disabled = true;
            btnSend.disabled = true;
            resBox.classList.add('d-none');

            const oldSendHtml = btnSend.innerHTML;
            if (reenviar) {
                btnSend.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando y reenviando...';
            }

            fetch(BASE + 'logistica/dovexpress/actualizar-pedido', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id_pedido: idPedido, campos: campos, reenviar: !!reenviar })
            })
                .then(r => r.json())
                .then(data => {
                    if (!data.ok) {
                        resBox.className = 'alert alert-danger mt-3 mb-0 small';
                        resBox.textContent = data.error || 'No se pudo actualizar el pedido.';
                        resBox.classList.remove('d-none');
                        return;
                    }

                    if (data.resumen) {
                        actualizarBadgesGlobales(data.resumen);
                    }

                    if (reenviar) {
                        const rv = data.reenvio || {};
                        if (rv.success) {
                            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalEditarDovExpress')).hide();
                            Swal.fire({
                                icon: 'success',
                                title: '¡Reenvío exitoso!',
                                html: 'Orden <strong>#' + escDov(data.numero_orden) + '</strong> enviada a DovExpress.' +
                                      (rv.tracking ? '<br>Guía asignada: <code>' + escDov(rv.tracking) + '</code>' : ''),
                            }).then(() => {
                                if (MODE === 'detail') {
                                    window.location.reload();
                                } else {
                                    api.cargarLista(true);
                                }
                            });
                            return;
                        } else {
                            // Reenvío falló: actualizar feedback en el modal con la nueva respuesta de DovExpress
                            if (data.estado_pedido && data.estado_pedido.status === 'pending') {
                                rellenarModalEdicion(data.estado_pedido);
                            }
                            const boxNow = document.getElementById('dovEditResultadoBox');
                            boxNow.className = 'alert alert-warning mt-3 mb-0 small';
                            boxNow.innerHTML = '<strong>Datos guardados</strong>, pero el reenvío a DovExpress devolvió un error:<br>' + escDov(rv.message || 'Error desconocido');
                            boxNow.classList.remove('d-none');
                            if (MODE === 'dashboard') {
                                api.cargarLista(true);
                            }
                            return;
                        }
                    }

                    // Solo Guardar
                    if (data.estado_pedido && data.estado_pedido.status === 'pending') {
                        rellenarModalEdicion(data.estado_pedido);
                    }
                    const boxSave = document.getElementById('dovEditResultadoBox');
                    boxSave.className = 'alert alert-success mt-3 mb-0 small';
                    boxSave.textContent = data.actualizado
                        ? 'Cambios guardados correctamente. Cuando estés listo presiona "Guardar y Reenviar a DovExpress".'
                        : 'Sin cambios detectados.';
                    boxSave.classList.remove('d-none');
                    if (MODE === 'dashboard') {
                        api.cargarLista(true);
                    }
                })
                .catch(err => {
                    resBox.className = 'alert alert-danger mt-3 mb-0 small';
                    resBox.textContent = 'Error de red: ' + err.message;
                    resBox.classList.remove('d-none');
                })
                .finally(() => {
                    btnSave.disabled = false;
                    btnSend.disabled = false;
                    btnSend.innerHTML = oldSendHtml;
                });
        },

        reenviarUno: function(idPedido, numeroOrden) {
            Swal.fire({
                title: '¿Reenviar pedido #' + escDov(numeroOrden || idPedido) + '?',
                text: 'Se intentará crear la guía nuevamente en DovExpress con los datos actuales del pedido.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Sí, reenviar',
                cancelButtonText: 'Cancelar'
            }).then(res => {
                if (!res.isConfirmed) return;
                api.ejecutarReenvioLote([Number(idPedido)]);
            });
        },

        reenviarSeleccionados: function() {
            const ids = Array.from(document.querySelectorAll('.dov-row-chk:checked')).map(c => Number(c.value)).filter(v => v > 0);
            if (!ids.length) return;
            Swal.fire({
                title: '¿Reenviar ' + ids.length + ' pedido(s) a DovExpress?',
                text: 'Se procesará el reenvío de los pedidos seleccionados uno a uno.',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Sí, reenviar ahora',
                cancelButtonText: 'Cancelar'
            }).then(res => {
                if (!res.isConfirmed) return;
                api.ejecutarReenvioLote(ids);
            });
        },

        ejecutarReenvioLote: function(ids) {
            Swal.fire({
                title: 'Reenviando a DovExpress...',
                text: 'Procesando ' + ids.length + ' pedido(s). Por favor espera.',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            fetch(BASE + 'logistica/dovexpress/reenviar', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ids: ids })
            })
                .then(r => r.json())
                .then(data => {
                    if (!data.ok) {
                        Swal.fire('Error', data.error || 'No se pudo ejecutar el reenvío.', 'error');
                        return;
                    }
                    if (data.resumen) {
                        actualizarBadgesGlobales(data.resumen);
                    }
                    const det = data.detalles || [];
                    const detHtml = det.slice(0, 10).map(d => {
                        const cls = d.status === 'ok' ? 'text-success' : (d.status === 'omitido' ? 'text-secondary' : 'text-danger');
                        return '<li class="small ' + cls + '"><strong>#' + escDov(d.numero_orden) + ':</strong> ' +
                            escDov(d.tracking ? ('Guía ' + d.tracking + ' — ') : '') + escDov(d.message) + '</li>';
                    }).join('');

                    const icon = (data.fallidos === 0 && data.exitosos > 0) ? 'success' : (data.exitosos > 0 ? 'warning' : 'error');
                    Swal.fire({
                        icon: icon,
                        title: 'Resultado del Reenvío',
                        html: '<div class="text-start">Exitosos: <strong>' + data.exitosos + '</strong> · Fallidos: <strong>' + data.fallidos + '</strong>' +
                              (detHtml ? '<ul class="mt-2 mb-0 ps-3">' + detHtml + '</ul>' : '') + '</div>',
                    }).then(() => {
                        if (MODE === 'detail' && data.exitosos > 0) {
                            window.location.reload();
                        } else if (MODE === 'dashboard') {
                            api.cargarLista(true);
                        }
                    });
                })
                .catch(err => Swal.fire('Error de red', err.message, 'error'));
        },

        abrirModalBulk: function() {
            if (MODE !== 'dashboard') return;
            _bulkJobId = null;
            document.getElementById('dovBulkPaso1').classList.remove('d-none');
            document.getElementById('dovBulkPaso2').classList.add('d-none');
            document.getElementById('dovBulkPaso3').classList.add('d-none');
            document.getElementById('dovBulkBtnPreview').classList.remove('d-none');
            document.getElementById('dovBulkBtnConfirmar').classList.add('d-none');
            document.getElementById('dovBulkBtnAtras').classList.add('d-none');
            document.getElementById('dovBulkFileInput').value = '';
            document.getElementById('dovBulkUploadError').classList.add('d-none');
            setBulkStep(1);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalBulkDovExpress')).show();
        },

        volverPaso1Bulk: function() {
            _bulkJobId = null;
            document.getElementById('dovBulkPaso1').classList.remove('d-none');
            document.getElementById('dovBulkPaso2').classList.add('d-none');
            document.getElementById('dovBulkPaso3').classList.add('d-none');
            document.getElementById('dovBulkBtnPreview').classList.remove('d-none');
            document.getElementById('dovBulkBtnConfirmar').classList.add('d-none');
            document.getElementById('dovBulkBtnAtras').classList.add('d-none');
            setBulkStep(1);
        },

        enviarPreviewBulk: function() {
            const fileInput = document.getElementById('dovBulkFileInput');
            const errDiv    = document.getElementById('dovBulkUploadError');
            errDiv.classList.add('d-none');

            if (!fileInput.files.length) {
                errDiv.textContent = 'Selecciona un archivo (.xlsx, .xls o .csv) primero.';
                errDiv.classList.remove('d-none');
                return;
            }

            const btn = document.getElementById('dovBulkBtnPreview');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Analizando...';

            const fd = new FormData();
            fd.append('archivo', fileInput.files[0]);

            fetch(BASE + 'logistica/dovexpress/bulk-preview', {
                method: 'POST',
                credentials: 'same-origin',
                body: fd
            })
                .then(r => r.json())
                .then(data => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-eye me-1"></i>Vista previa';
                    if (!data.ok) {
                        errDiv.textContent = data.error || 'Error al procesar el archivo.';
                        errDiv.classList.remove('d-none');
                        return;
                    }

                    _bulkJobId = data.job_id;
                    const s = data.summary || {};
                    document.getElementById('dovBulkTotalCount').textContent   = s.total || 0;
                    document.getElementById('dovBulkChangedCount').textContent = s.con_cambios || 0;
                    document.getElementById('dovBulkErrorCount').textContent   = s.errores || 0;
                    document.getElementById('dovBulkWarnCount').textContent    = s.advertencias || 0;

                    const errList  = document.getElementById('dovBulkErrorList');
                    const warnList = document.getElementById('dovBulkWarnList');
                    errList.innerHTML = (data.errores && data.errores.length)
                        ? '<div class="alert alert-danger small"><strong>Errores (' + data.errores.length + '):</strong><ul class="mb-0 mt-1">' +
                          data.errores.slice(0, 20).map(e => '<li>' + escDov(e) + '</li>').join('') + '</ul></div>'
                        : '';
                    warnList.innerHTML = (data.advertencias && data.advertencias.length)
                        ? '<div class="alert alert-warning small"><strong>Advertencias (' + data.advertencias.length + '):</strong><ul class="mb-0 mt-1">' +
                          data.advertencias.slice(0, 20).map(w => '<li>' + escDov(w) + '</li>').join('') + '</ul></div>'
                        : '';

                    const tbody = document.getElementById('dovBulkPreviewBody');
                    tbody.innerHTML = (data.preview_rows || []).map(row => {
                        const cambiosArr = Object.values(row.cambios || {});
                        const cambiosHtml = cambiosArr.length
                            ? cambiosArr.map(c => '<div class="small"><strong>' + escDov(c.label) + ':</strong> <span class="text-muted text-decoration-line-through">' + escDov(c.antes || '—') + '</span> → <span class="text-success fw-bold">' + escDov(c.nuevo) + '</span></div>').join('')
                            : '<span class="text-muted small">Sin cambios</span>';

                        let stBadge = '';
                        if (row.ya_enviado) {
                            stBadge = '<span class="badge bg-secondary">Ya enviado</span>';
                        } else if (row.listo_para_reenvio) {
                            stBadge = '<span class="badge bg-success">Listo para reenvío</span>';
                        } else {
                            stBadge = '<span class="badge bg-warning text-dark">Falta: ' + escDov((row.campos_faltantes_labels || []).join(', ')) + '</span>';
                        }

                        return `
                            <tr>
                                <td>${escDov(row._line)}</td>
                                <td><code>#${escDov(row.numero_orden)}</code></td>
                                <td class="small">${escDov(row.destinatario || '—')}</td>
                                <td>${cambiosHtml}</td>
                                <td>${stBadge}</td>
                            </tr>
                        `;
                    }).join('');

                    document.getElementById('dovBulkPaso1').classList.add('d-none');
                    document.getElementById('dovBulkPaso2').classList.remove('d-none');
                    document.getElementById('dovBulkBtnPreview').classList.add('d-none');
                    document.getElementById('dovBulkBtnAtras').classList.remove('d-none');

                    const btnConf = document.getElementById('dovBulkBtnConfirmar');
                    btnConf.classList.remove('d-none');
                    btnConf.disabled = (Number(s.validas || 0) === 0 || Number(s.errores || 0) > 0);
                    setBulkStep(2);
                })
                .catch(() => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-eye me-1"></i>Vista previa';
                    errDiv.textContent = 'Error de red al validar el archivo.';
                    errDiv.classList.remove('d-none');
                });
        },

        confirmarBulk: function() {
            if (!_bulkJobId) return;
            const btn = document.getElementById('dovBulkBtnConfirmar');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Actualizando y reenviando...';

            const reenviar = !!document.getElementById('dovBulkChkReenviar')?.checked;
            const reenviarSinCambios = !!document.getElementById('dovBulkChkSinCambios')?.checked;

            fetch(BASE + 'logistica/dovexpress/bulk-commit', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    job_id: _bulkJobId,
                    reenviar: reenviar,
                    reenviar_sin_cambios: reenviarSinCambios
                })
            })
                .then(r => r.json())
                .then(data => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-send-check-fill me-1"></i>Confirmar, Actualizar y Reenviar';
                    document.getElementById('dovBulkPaso2').classList.add('d-none');
                    document.getElementById('dovBulkBtnConfirmar').classList.add('d-none');
                    document.getElementById('dovBulkBtnAtras').classList.add('d-none');
                    document.getElementById('dovBulkPaso3').classList.remove('d-none');
                    setBulkStep(3);

                    if (!data.ok || !data.summary) {
                        document.getElementById('dovBulkResultSummary').innerHTML =
                            '<div class="alert alert-danger">' + escDov(data.error || 'Error al aplicar los cambios.') + '</div>';
                        return;
                    }

                    if (data.resumen) {
                        actualizarBadgesGlobales(data.resumen);
                    }

                    const s = data.summary;
                    const alertCls = s.reenviados_error > 0 ? 'alert-warning' : 'alert-success';
                    document.getElementById('dovBulkResultSummary').innerHTML = `
                        <div class="alert ${alertCls} mb-0">
                            <h6 class="fw-bold mb-1"><i class="bi bi-check2-all me-1"></i>Proceso completado</h6>
                            <div class="small">
                                Procesados: <strong>${s.total}</strong> ·
                                Actualizados: <strong class="text-primary">${s.actualizados}</strong> ·
                                Reenviados exitosos: <strong class="text-success">${s.reenviados_ok}</strong> ·
                                Errores de reenvío: <strong class="text-danger">${s.reenviados_error}</strong> ·
                                Omitidos: <strong>${s.omitidos_ya_enviados}</strong>
                            </div>
                        </div>
                    `;

                    const tbody = document.getElementById('dovBulkResultBody');
                    tbody.innerHTML = (s.detalles || []).map(d => {
                        const stBadge = d.reenvio_status === 'ok'
                            ? '<span class="badge bg-success">Enviado</span>'
                            : (d.reenvio_status === 'error'
                                ? '<span class="badge bg-danger">Error</span>'
                                : (d.reenvio_status === 'omitido'
                                    ? '<span class="badge bg-secondary">Omitido</span>'
                                    : '<span class="badge bg-info text-dark">Solo guardado</span>'));
                        return `
                            <tr>
                                <td><code>#${escDov(d.numero_orden)}</code></td>
                                <td class="small">${escDov(d.destinatario || '—')}</td>
                                <td>${d.actualizado ? '<span class="badge bg-primary">Actualizado</span>' : '<span class="badge bg-light text-dark border">Sin cambios</span>'}</td>
                                <td>${stBadge}</td>
                                <td class="small">
                                    ${d.tracking ? '<code class="me-1">' + escDov(d.tracking) + '</code><br>' : ''}
                                    <span class="${d.reenvio_status === 'error' ? 'text-danger' : 'text-muted'}">${escDov(d.mensaje || '')}</span>
                                </td>
                            </tr>
                        `;
                    }).join('');

                    api.cargarLista(true);
                })
                .catch(err => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-send-check-fill me-1"></i>Confirmar, Actualizar y Reenviar';
                    document.getElementById('dovBulkPaso2').classList.add('d-none');
                    document.getElementById('dovBulkPaso3').classList.remove('d-none');
                    document.getElementById('dovBulkResultSummary').innerHTML =
                        '<div class="alert alert-danger">Error de red: ' + escDov(err.message) + '</div>';
                });
        }
    };

    window.DovExpressReenvio = api;

    document.addEventListener('DOMContentLoaded', function() {
        const cpInput = document.getElementById('dovCpSearchInput');
        if (cpInput) {
            cpInput.addEventListener('input', function() {
                clearTimeout(_cpSearchTimer);
                _cpSearchTimer = setTimeout(() => api.buscarCp(), 250);
            });
            cpInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    api.buscarCp();
                }
            });
        }

        if (MODE === 'dashboard') {
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('tab') === 'dovexpress') {
                api.cargarLista(true);
            }
        }
    });
})();
</script>
<?php unset($dovPanelMode); ?>
