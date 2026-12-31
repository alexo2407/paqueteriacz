<?php
/**
 * Parcial de UI y JavaScript para gestión de pedidos no enviados por reenvío a HL Express.
 *
 * Modos soportados ($hlPanelMode):
 *  - 'dashboard' (default): Modales de edición individual y masiva por Excel + JS completo para tab #pills-hlexpress.
 *  - 'detail': Solo modal de edición individual (#modalEditarHLExpress) + JS para vista logistica/ver/{id}.
 */
$hlPanelMode = $hlPanelMode ?? 'dashboard';
$hlBaseUrl   = defined('RUTA_URL') ? RUTA_URL : '/';
?>

<!-- ===== MODAL: EDITAR PEDIDO Y REENVIAR A HL EXPRESS ===== -->
<div class="modal fade" id="modalEditarHLExpress" tabindex="-1" aria-labelledby="modalEditarHLExpressLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #1f2937 0%, #0f172a 100%);">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="modalEditarHLExpressLabel">
                        <i class="bi bi-truck me-2 text-warning"></i>Corregir y Reenviar Pedido <span id="hlEditOrdenBadge" class="badge bg-warning text-dark ms-1">#</span>
                    </h5>
                    <small class="opacity-75" id="hlEditSubtitulo">Completa o corrige los datos requeridos por HL Express</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>

            <div class="modal-body p-4">
                <!-- Alerta con feedback exacto de la integración -->
                <div class="alert alert-danger border-0 shadow-sm mb-3" id="hlEditFeedbackBox">
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-exclamation-octagon-fill fs-5 flex-shrink-0 mt-1"></i>
                        <div class="flex-grow-1">
                            <div class="fw-bold mb-1">Respuesta / Motivo del rechazo o pendiente:</div>
                            <div class="small" id="hlEditMotivoResumen"></div>
                            <div id="hlEditRespuestaDetalleWrap" class="mt-2 d-none">
                                <a class="small text-danger fw-semibold text-decoration-underline" data-bs-toggle="collapse" href="#hlEditRespuestaCollapse" role="button">
                                    Ver detalle técnico de integración
                                </a>
                                <div class="collapse mt-1" id="hlEditRespuestaCollapse">
                                    <pre class="bg-white border rounded p-2 small mb-0 text-dark" style="white-space:pre-wrap;max-height:130px;overflow:auto;" id="hlEditRespuestaDetalle"></pre>
                                </div>
                            </div>
                            <div class="mt-2 d-flex flex-wrap gap-1" id="hlEditCamposSugeridosWrap"></div>
                            <div class="mt-2 d-none" id="hlEditAlertasProductosWrap"></div>
                        </div>
                    </div>
                </div>

                <!-- Buscador rápido de Code City (HL Express) -->
                <div class="card bg-light border mb-3">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                            <label class="form-label fw-bold small mb-0 text-dark">
                                <i class="bi bi-geo-alt-fill me-1 text-warning"></i>Buscador rápido de Code City (HL Express)
                            </label>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="hlCcAutoFillGeo" checked>
                                <label class="form-check-label small text-muted" for="hlCcAutoFillGeo">Completar Provincia / Distrito / Corregimiento</label>
                            </div>
                        </div>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                            <input type="text" class="form-control" id="hlCcSearchInput" placeholder="Buscar por provincia, distrito, barrio o code_city (ej: PANAMA, 100075950)...">
                            <button class="btn btn-outline-secondary" type="button" onclick="HLExpressReenvio.buscarCodeCity()">Buscar</button>
                        </div>
                        <div id="hlCcResultados" class="list-group mt-2 d-none" style="max-height:170px;overflow-y:auto;"></div>
                    </div>
                </div>

                <!-- Formulario de campos editables -->
                <form id="formEditarHLExpress" onsubmit="return false;">
                    <input type="hidden" id="hlEditIdPedido" value="0">
                    <div class="row g-3">
                        <div class="col-md-4" data-hl-field-wrap="code_city">
                            <label class="form-label small fw-bold" for="hlEditCodeCity">
                                Code City (HL Express) <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-hl-req-badge="code_city">Falta / Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm font-monospace" id="hlEditCodeCity" maxlength="50" placeholder="Ej: 100075950">
                        </div>
                        <div class="col-md-5" data-hl-field-wrap="destinatario">
                            <label class="form-label small fw-bold" for="hlEditDestinatario">
                                Destinatario <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-hl-req-badge="destinatario">Falta / Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="hlEditDestinatario" maxlength="255">
                        </div>
                        <div class="col-md-3" data-hl-field-wrap="telefono">
                            <label class="form-label small fw-bold" for="hlEditTelefono">
                                Teléfono <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-hl-req-badge="telefono">Falta / Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="hlEditTelefono" maxlength="20">
                        </div>

                        <div class="col-12" data-hl-field-wrap="direccion">
                            <label class="form-label small fw-bold" for="hlEditDireccion">
                                Dirección de entrega <span class="text-danger">*</span>
                                <span class="badge bg-danger ms-1 d-none" data-hl-req-badge="direccion">Falta / Reportado</span>
                            </label>
                            <textarea class="form-control form-control-sm" id="hlEditDireccion" rows="2" maxlength="2000"></textarea>
                        </div>

                        <div class="col-12" data-hl-field-wrap="comentario">
                            <label class="form-label small fw-bold" for="hlEditComentario">
                                Referencia / Comentario (<code>address_line</code>)
                                <span class="badge bg-warning text-dark ms-1 d-none" data-hl-req-badge="comentario">Reportado</span>
                            </label>
                            <input type="text" class="form-control form-control-sm" id="hlEditComentario" maxlength="1000">
                        </div>

                        <div class="col-md-4" data-hl-field-wrap="departamento">
                            <label class="form-label small fw-bold" for="hlEditDepartamento">Provincia / Depto</label>
                            <input type="text" class="form-control form-control-sm" id="hlEditDepartamento" maxlength="150">
                        </div>
                        <div class="col-md-4" data-hl-field-wrap="municipio">
                            <label class="form-label small fw-bold" for="hlEditMunicipio">Distrito / Municipio</label>
                            <input type="text" class="form-control form-control-sm" id="hlEditMunicipio" maxlength="150">
                        </div>
                        <div class="col-md-4" data-hl-field-wrap="ubicacion">
                            <label class="form-label small fw-bold" for="hlEditUbicacion">Corregimiento / Barrio</label>
                            <input type="text" class="form-control form-control-sm" id="hlEditUbicacion" maxlength="255">
                        </div>

                        <div class="col-md-4" data-hl-field-wrap="codigo_postal">
                            <label class="form-label small fw-bold" for="hlEditCodigoPostal">Código Postal (Ref.)</label>
                            <input type="text" class="form-control form-control-sm font-monospace" id="hlEditCodigoPostal" maxlength="20" placeholder="Ej: PA7197">
                        </div>
                        <div class="col-md-8" data-hl-field-wrap="entre_calles">
                            <label class="form-label small fw-bold" for="hlEditEntreCalles">Entre Calles / Señas</label>
                            <input type="text" class="form-control form-control-sm" id="hlEditEntreCalles" maxlength="255">
                        </div>
                    </div>
                </form>

                <div id="hlEditResultadoBox" class="alert d-none mt-3 mb-0"></div>
            </div>

            <div class="modal-footer bg-light d-flex justify-content-between flex-wrap gap-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="hlBtnSoloGuardar" onclick="HLExpressReenvio.guardarEdicion(false)">
                        <i class="bi bi-save me-1"></i>Solo Guardar
                    </button>
                    <button type="button" class="btn btn-success btn-sm fw-semibold" id="hlBtnGuardarYReenviar" onclick="HLExpressReenvio.guardarEdicion(true)">
                        <i class="bi bi-send-check-fill me-1"></i>Guardar y Reenviar a HL Express
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($hlPanelMode === 'dashboard'): ?>
<!-- ===== MODAL: IMPORTAR EXCEL PARA CORREGIR Y REENVIAR (HL EXPRESS) ===== -->
<div class="modal fade" id="modalBulkHLExpress" tabindex="-1" aria-labelledby="modalBulkHLExpressLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #1f2937 0%, #0f172a 100%);">
                <h5 class="modal-title fw-bold" id="modalBulkHLExpressLabel">
                    <i class="bi bi-file-earmark-spreadsheet me-2 text-warning"></i>Corrección Masiva por Excel y Reenvío — HL Express
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>

            <div class="modal-body p-4">
                <!-- Indicador de pasos -->
                <div class="d-flex align-items-center mb-4">
                    <span class="badge rounded-pill bg-primary me-2" id="hlBulkStep1Badge">1</span>
                    <span class="fw-semibold me-3" id="hlBulkStep1Label">Descargar y Subir Excel</span>
                    <div class="flex-grow-1 border-top mx-2"></div>
                    <span class="badge rounded-pill bg-secondary me-2" id="hlBulkStep2Badge">2</span>
                    <span class="text-muted me-3" id="hlBulkStep2Label">Vista Previa</span>
                    <div class="flex-grow-1 border-top mx-2"></div>
                    <span class="badge rounded-pill bg-secondary me-2" id="hlBulkStep3Badge">3</span>
                    <span class="text-muted" id="hlBulkStep3Label">Resultado y Reenvío</span>
                </div>

                <!-- PASO 1 -->
                <div id="hlBulkPaso1">
                    <div class="alert alert-info border-0 shadow-sm mb-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-info-circle-fill fs-5 flex-shrink-0"></i>
                            <div class="small">
                                <strong>Flujo recomendado:</strong>
                                <ol class="mb-1 ps-3">
                                    <li>Descarga el Excel con tus pedidos pendientes/fallidos de HL Express. Incluye la <strong>cuenta HL</strong>, el <strong>motivo de error</strong>, las celdas faltantes resaltadas y una segunda pestaña con el <strong>Catálogo histórico de Code City</strong>.</li>
                                    <li>Completa o corrige los campos necesarios (especialmente <code>code_city</code>, <code>direccion</code>, <code>telefono</code>, etc.) y guarda el archivo.</li>
                                    <li>Súbelo aquí para validar los cambios y ejecutar automáticamente el reenvío a HL Express.</li>
                                </ol>
                                <span class="text-muted">Columnas de diagnóstico (<code>cuenta_hl</code>, <code>estado_reenvio</code>, <code>motivo_error</code>, <code>campos_faltantes</code>) son informativas y se ignoran al importar.</span>
                            </div>
                        </div>
                    </div>

                    <div class="card bg-light border mb-3">
                        <div class="card-body d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                            <div>
                                <div class="fw-bold text-dark"><i class="bi bi-table me-1 text-success"></i>Plantilla con pedidos pendientes HL Express (.xlsx)</div>
                                <div class="small text-muted">Exporta únicamente los pedidos que aún no se han enviado por reenvío, con diagnóstico y catálogo de Code City incluido.</div>
                            </div>
                            <button type="button" class="btn btn-success btn-sm fw-semibold flex-shrink-0" onclick="HLExpressReenvio.descargarExcel()">
                                <i class="bi bi-cloud-arrow-down-fill me-1"></i>Descargar Excel (.xlsx)
                            </button>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="hlBulkFileInput" class="form-label fw-bold">Seleccionar archivo Excel o CSV corregido (.xlsx, .xls, .csv)</label>
                        <input type="file" class="form-control form-control-lg" id="hlBulkFileInput" accept=".xlsx,.xls,.csv">
                        <div class="form-text">Máximo 10,000 filas. Columnas requeridas: <code>numero_orden</code> (o <code>id_pedido</code>) y al menos un campo editable (ej. <code>code_city</code>).</div>
                    </div>
                    <div id="hlBulkUploadError" class="alert alert-danger d-none"></div>
                </div>

                <!-- PASO 2 -->
                <div id="hlBulkPaso2" class="d-none">
                    <div class="row g-3 mb-3">
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 bg-light shadow-sm">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-dark" id="hlBulkTotalCount">0</div>
                                    <small class="text-secondary">Total Filas</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 shadow-sm" style="background:#d6f0e0;">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-success" id="hlBulkChangedCount">0</div>
                                    <small class="text-success fw-semibold">Con Cambios</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 shadow-sm" style="background:#fadadd;">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-danger" id="hlBulkErrorCount">0</div>
                                    <small class="text-danger fw-semibold">Errores</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center border-0 shadow-sm" style="background:#fff4cc;">
                                <div class="card-body py-2">
                                    <div class="fs-4 fw-bold text-warning" id="hlBulkWarnCount">0</div>
                                    <small class="text-muted fw-semibold">Advertencias</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="hlBulkErrorList" class="mb-3"></div>
                    <div id="hlBulkWarnList" class="mb-3"></div>

                    <div class="card border mb-3 bg-light">
                        <div class="card-body py-2 px-3 d-flex flex-wrap gap-4 align-items-center">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="hlBulkChkReenviar" checked>
                                <label class="form-check-label fw-semibold small text-dark" for="hlBulkChkReenviar">
                                    Reenviar automáticamente a HL Express los pedidos actualizados
                                </label>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="hlBulkChkSinCambios">
                                <label class="form-check-label small text-muted" for="hlBulkChkSinCambios">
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
                            <tbody id="hlBulkPreviewBody"></tbody>
                        </table>
                    </div>
                </div>

                <!-- PASO 3 -->
                <div id="hlBulkPaso3" class="d-none">
                    <div id="hlBulkResultSummary" class="mb-3"></div>
                    <div class="table-responsive border rounded bg-white" style="max-height:360px;">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th># Orden</th>
                                    <th>Destinatario</th>
                                    <th>Edición</th>
                                    <th>Reenvío HL Express</th>
                                    <th>Guía / Respuesta</th>
                                </tr>
                            </thead>
                            <tbody id="hlBulkResultBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="hlBulkBtnAtras" onclick="HLExpressReenvio.volverPaso1Bulk()">
                    <i class="bi bi-arrow-left me-1"></i>Volver a subir
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="hlBulkBtnPreview" onclick="HLExpressReenvio.enviarPreviewBulk()">
                    <i class="bi bi-eye me-1"></i>Vista previa
                </button>
                <button type="button" class="btn btn-success btn-sm fw-semibold d-none" id="hlBulkBtnConfirmar" onclick="HLExpressReenvio.confirmarBulk()">
                    <i class="bi bi-send-check-fill me-1"></i>Confirmar, Actualizar y Reenviar
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function() {
    const BASE = <?= json_encode($hlBaseUrl) ?>;
    const MODE = <?= json_encode($hlPanelMode) ?>;

    let _items = [];
    let _loadedOnce = false;
    let _tipoFiltro = 'todos';
    let _bulkJobId = null;
    let _ccSearchTimer = null;

    function escHl(str) {
        const d = document.createElement('div');
        d.textContent = (str == null) ? '' : String(str);
        return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function actualizarBadgesGlobales(resumen) {
        if (!resumen) return;
        const total     = Number(resumen.total || 0);
        const failed    = Number(resumen.failed || 0);
        const neverSent = Number(resumen.never_sent || 0);
        const paused    = Number(resumen.paused || 0);
        const scheduled = Number(resumen.scheduled || 0);

        const banner = document.getElementById('hlExpressAlertBanner');
        if (banner) {
            banner.classList.toggle('d-none', total === 0);
            const spTot = document.getElementById('hlBannerTotal');
            const spBtn = document.getElementById('hlBannerBtnCount');
            const desg  = document.getElementById('hlBannerDesglose');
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
                    : 'Todos los pedidos elegibles ya fueron enviados a HL Express.';
            }
        }

        const tabBadge = document.getElementById('badgeHLExpressCount');
        const tabIcon  = document.getElementById('iconHLExpressTab');
        if (tabBadge) {
            tabBadge.textContent = total;
            tabBadge.className = 'badge rounded-pill ' + (total > 0 ? 'bg-danger' : 'bg-success');
        }
        if (tabIcon) {
            tabIcon.className = 'bi bi-exclamation-octagon-fill ' + (total > 0 ? 'text-danger' : 'text-success');
        }

        const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        setTxt('hlKpiTotal', total);
        setTxt('hlKpiFailed', failed);
        setTxt('hlKpiNeverSent', neverSent);
        setTxt('hlKpiPaused', paused);
        setTxt('hlKpiScheduled', scheduled);
        setTxt('hlHeaderCount', total);
    }

    function renderTabla() {
        const tbody = document.getElementById('hlTablaBody');
        if (!tbody) return;
        const chkAll = document.getElementById('hlChkAll');
        if (chkAll) chkAll.checked = false;
        actualizarContadorSeleccion();

        if (!_items.length) {
            const msgEmpty = _tipoFiltro === 'scheduled'
                ? 'No hay pedidos programados esperando corte en este momento.'
                : '¡Excelente! No hay pedidos pendientes de reenvío a HL Express con este filtro.';
            tbody.innerHTML = '<tr><td colspan="6" class="text-center py-5 text-muted"><i class="bi bi-check-circle-fill text-success fs-3 d-block mb-2"></i>' + msgEmpty + '</td></tr>';
            return;
        }

        tbody.innerHTML = _items.map(it => {
            const badgeEstado = it.estado_reenvio === 'failed'
                ? '<span class="badge bg-danger"><i class="bi bi-x-circle-fill me-1"></i>Error HTTP ' + escHl(it.http_status || '—') + '</span>'
                : (it.estado_reenvio === 'scheduled'
                    ? '<span class="badge" style="background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;"><i class="bi bi-clock-fill me-1"></i>Programado</span>'
                      + (it.scheduled_local_label ? '<div class="small fw-semibold mt-1" style="color:#5b21b6;">' + (it.scheduled_is_due ? '⚠️ Corte vencido: ' : 'Sale: ') + escHl(it.scheduled_local_label) + '</div>' : '')
                    : (it.estado_reenvio === 'paused'
                        ? '<span class="badge bg-warning text-dark"><i class="bi bi-pause-circle-fill me-1"></i>En cola / Pendiente</span>'
                        : '<span class="badge bg-secondary"><i class="bi bi-clock-history me-1"></i>Sin enviar</span>'));

            const ccHtml = it.code_city
                ? '<span class="badge bg-dark text-warning border font-monospace">CC: ' + escHl(it.code_city) + '</span>'
                : '<span class="badge bg-danger bg-opacity-10 text-danger border border-danger">Sin Code City</span>';

            const cpRefHtml = it.codigo_postal
                ? '<span class="badge bg-light text-dark border font-monospace ms-1">CP: ' + escHl(it.codigo_postal) + '</span>'
                : '';

            const geoLine = [it.departamento, it.municipio, it.ubicacion].filter(Boolean).map(escHl).join(' · ');

            const chipsSugeridos = (it.campos_sugeridos_labels || []).map(lbl =>
                '<span class="badge bg-warning text-dark me-1 mb-1"><i class="bi bi-exclamation-circle me-1"></i>' + escHl(lbl) + '</span>'
            ).join('');

            const alertasProdHtml = (it.alertas_productos || []).map(al =>
                '<div class="badge bg-danger bg-opacity-10 text-danger border border-danger text-wrap text-start d-block mt-1"><i class="bi bi-box-seam me-1"></i>' + escHl(al) + '</div>'
            ).join('');

            const tieneDetalle = it.respuesta_integracion && it.respuesta_integracion !== it.motivo_resumen;
            const motivoCls = (it.estado_reenvio === 'scheduled' && !(it.campos_sugeridos_labels || []).length && !(it.alertas_productos || []).length)
                ? 'small fw-semibold'
                : 'small text-danger fw-semibold';
            const motivoStyle = (it.estado_reenvio === 'scheduled' && !(it.campos_sugeridos_labels || []).length && !(it.alertas_productos || []).length)
                ? 'style="color:#5b21b6;"'
                : '';

            return `
                <tr>
                    <td>
                        <input type="checkbox" class="form-check-input hl-row-chk" value="${Number(it.id)}" onchange="HLExpressReenvio.actualizarSeleccion()">
                    </td>
                    <td>
                        <div class="fw-bold">
                            <a href="${BASE}logistica/ver/${Number(it.id)}" class="text-decoration-none">#${escHl(it.numero_orden)}</a>
                        </div>
                        <div class="small fw-semibold text-dark">${escHl(it.destinatario || '—')}</div>
                        <div class="text-muted" style="font-size:0.75rem;"><i class="bi bi-telephone me-1"></i>${escHl(it.telefono || '—')}</div>
                        ${it.provider_nombre ? `<div class="mt-1"><span class="badge bg-dark bg-opacity-10 text-dark border" style="font-size:0.68rem;"><i class="bi bi-truck me-1 text-warning"></i>${escHl(it.provider_nombre)}</span></div>` : ''}
                        ${it.cliente_nombre ? `<div class="text-muted" style="font-size:0.72rem;">Cliente: ${escHl(it.cliente_nombre)}</div>` : ''}
                    </td>
                    <td>
                        <div class="small text-dark">${escHl(it.direccion || 'Sin dirección')}</div>
                        ${geoLine ? `<div class="text-muted" style="font-size:0.75rem;">${geoLine}</div>` : ''}
                        <div class="mt-1">${ccHtml}${cpRefHtml}</div>
                    </td>
                    <td>
                        <div>${badgeEstado}</div>
                        <div class="text-muted mt-1" style="font-size:0.74rem;">
                            Intentos: <strong>${escHl(it.attempts)}</strong>
                            ${it.last_attempt_at ? '<br>' + escHl(it.last_attempt_at) : ''}
                        </div>
                    </td>
                    <td style="max-width:340px;">
                        <div class="${motivoCls}" ${motivoStyle}>${escHl(it.motivo_resumen)}</div>
                        ${chipsSugeridos ? `<div class="mt-1">${chipsSugeridos}</div>` : ''}
                        ${alertasProdHtml}
                        ${tieneDetalle ? `
                            <div class="mt-1">
                                <a class="small text-decoration-underline text-secondary" data-bs-toggle="collapse" href="#hlDet_${Number(it.id)}">Ver respuesta completa</a>
                                <div class="collapse mt-1" id="hlDet_${Number(it.id)}">
                                    <pre class="bg-light border rounded p-2 mb-0" style="font-size:0.72rem;white-space:pre-wrap;max-height:110px;overflow:auto;">${escHl(it.respuesta_integracion)}</pre>
                                </div>
                            </div>` : ''}
                    </td>
                    <td class="text-end">
                        <div class="d-flex justify-content-end gap-1 flex-wrap">
                            <button type="button" class="btn btn-sm btn-primary" onclick="HLExpressReenvio.editarPorId(${Number(it.id)})" title="${it.estado_reenvio === 'scheduled' ? 'Corregir datos (guardar o adelantar envío)' : 'Corregir datos y reenviar'}">
                                <i class="bi bi-pencil-square me-1"></i>${it.estado_reenvio === 'scheduled' ? 'Corregir datos' : 'Editar y Reenviar'}
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-success" onclick="HLExpressReenvio.reenviarPorId(${Number(it.id)})" title="${it.estado_reenvio === 'scheduled' ? 'Adelantar envío ahora' : 'Reintentar envío con los datos actuales'}">
                                <i class="bi bi-send-fill"></i>
                            </button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function actualizarContadorSeleccion() {
        const count = document.querySelectorAll('.hl-row-chk:checked').length;
        const btn   = document.getElementById('btnHlReenviarSel');
        const sp    = document.getElementById('hlSelCount');
        if (sp) sp.textContent = count;
        if (btn) btn.classList.toggle('d-none', count === 0);
    }

    function rellenarModalEdicion(item) {
        document.getElementById('hlEditIdPedido').value = item.id || item.id_pedido || 0;
        document.getElementById('hlEditOrdenBadge').textContent = '#' + (item.numero_orden || '');
        const subParts = [item.estado_reenvio_label || 'Pendiente'];
        if (item.provider_nombre) subParts.push(item.provider_nombre);
        if (item.cliente_nombre)  subParts.push(item.cliente_nombre);
        document.getElementById('hlEditSubtitulo').textContent = subParts.join(' · ');

        document.getElementById('hlEditMotivoResumen').textContent = item.motivo_resumen || 'Pendiente de envío a HL Express.';
        const fbBox = document.getElementById('hlEditFeedbackBox');
        if (fbBox) {
            const esProgOk = (item.estado_reenvio === 'scheduled' && !(item.campos_sugeridos_labels || []).length && !(item.alertas_productos || []).length);
            fbBox.classList.toggle('alert-danger', !esProgOk);
            fbBox.classList.toggle('alert-info', esProgOk);
        }

        const respWrap = document.getElementById('hlEditRespuestaDetalleWrap');
        const respPre  = document.getElementById('hlEditRespuestaDetalle');
        if (item.respuesta_integracion && item.respuesta_integracion !== item.motivo_resumen) {
            respPre.textContent = item.respuesta_integracion;
            respWrap.classList.remove('d-none');
        } else {
            respPre.textContent = '';
            respWrap.classList.add('d-none');
        }

        const sugWrap = document.getElementById('hlEditCamposSugeridosWrap');
        const labels  = item.campos_sugeridos_labels || [];
        sugWrap.innerHTML = labels.length
            ? '<span class="small fw-semibold text-dark me-1">Campos a revisar:</span>' +
              labels.map(l => '<span class="badge bg-warning text-dark">' + escHl(l) + '</span>').join(' ')
            : '';

        const prodWrap = document.getElementById('hlEditAlertasProductosWrap');
        const alertasProd = item.alertas_productos || [];
        if (prodWrap) {
            if (alertasProd.length) {
                prodWrap.innerHTML = alertasProd.map(a =>
                    '<div class="small fw-semibold text-danger"><i class="bi bi-box-seam me-1"></i>' + escHl(a) + '</div>'
                ).join('');
                prodWrap.classList.remove('d-none');
            } else {
                prodWrap.innerHTML = '';
                prodWrap.classList.add('d-none');
            }
        }

        const c = item.campos_actuales || item;
        document.getElementById('hlEditCodeCity').value     = c.code_city || '';
        document.getElementById('hlEditDestinatario').value = c.destinatario || '';
        document.getElementById('hlEditTelefono').value     = c.telefono || '';
        document.getElementById('hlEditDireccion').value    = c.direccion || '';
        document.getElementById('hlEditComentario').value   = c.comentario || '';
        document.getElementById('hlEditDepartamento').value = c.departamento || '';
        document.getElementById('hlEditMunicipio').value    = c.municipio || '';
        document.getElementById('hlEditUbicacion').value    = c.ubicacion || '';
        document.getElementById('hlEditCodigoPostal').value = c.codigo_postal || '';
        document.getElementById('hlEditEntreCalles').value  = c.entre_calles || '';

        const sugKeys = item.campos_sugeridos || [];
        document.querySelectorAll('[data-hl-field-wrap]').forEach(wrap => {
            const key   = wrap.getAttribute('data-hl-field-wrap');
            const input = wrap.querySelector('input, textarea');
            const badge = wrap.querySelector('[data-hl-req-badge]');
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

        document.getElementById('hlCcSearchInput').value = '';
        const resCc = document.getElementById('hlCcResultados');
        resCc.innerHTML = '';
        resCc.classList.add('d-none');

        const resBox = document.getElementById('hlEditResultadoBox');
        resBox.classList.add('d-none');
        resBox.textContent = '';

        const modalEl = document.getElementById('modalEditarHLExpress');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function setBulkStep(paso) {
        [1, 2, 3].forEach(n => {
            const b = document.getElementById('hlBulkStep' + n + 'Badge');
            const l = document.getElementById('hlBulkStep' + n + 'Label');
            if (!b || !l) return;
            if (n < paso)   { b.className = 'badge rounded-pill bg-success me-2';   l.className = 'text-muted me-3'; }
            if (n === paso) { b.className = 'badge rounded-pill bg-primary me-2';   l.className = 'fw-semibold me-3'; }
            if (n > paso)   { b.className = 'badge rounded-pill bg-secondary me-2'; l.className = 'text-muted'; }
        });
    }

    const api = {
        irATab: function() {
            const tabBtn = document.getElementById('pills-hlexpress-tab');
            if (tabBtn) {
                bootstrap.Tab.getOrCreateInstance(tabBtn).show();
                history.pushState(null, '', '?tab=hlexpress');
                api.cargarLista(false);
                tabBtn.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        },

        seleccionarTipo: function(tipo) {
            _tipoFiltro = tipo || 'todos';
            document.querySelectorAll('.hl-kpi-card').forEach(el => {
                el.classList.toggle('border-primary', el.dataset.hlTipo === _tipoFiltro);
                el.classList.toggle('shadow', el.dataset.hlTipo === _tipoFiltro);
            });
            api.cargarLista(true);
        },

        cargarLista: function(force) {
            if (MODE !== 'dashboard') return;
            if (_loadedOnce && !force) return;

            const tbody = document.getElementById('hlTablaBody');
            const icon  = document.getElementById('hlRefreshIcon');
            if (icon) icon.classList.add('spin-icon');
            if (tbody) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Cargando pedidos pendientes de reenvío HL Express...</td></tr>';
            }

            const params = new URLSearchParams();
            params.set('tipo', _tipoFiltro);
            const s  = document.getElementById('hlFiltroSearch')?.value.trim() || '';
            const fd = document.getElementById('hlFiltroDesde')?.value || '';
            const fh = document.getElementById('hlFiltroHasta')?.value || '';
            if (s)  params.set('search', s);
            if (fd) params.set('fecha_desde', fd);
            if (fh) params.set('fecha_hasta', fh);

            fetch(BASE + 'logistica/hlexpress/pendientes?' + params.toString(), { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    _loadedOnce = true;
                    if (!data.ok) {
                        if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">' + escHl(data.error || 'Error al cargar') + '</td></tr>';
                        return;
                    }
                    _items = data.items || [];
                    actualizarBadgesGlobales(data.kpis);
                    renderTabla();
                })
                .catch(err => {
                    if (tbody) tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-danger">Error de red: ' + escHl(err.message) + '</td></tr>';
                })
                .finally(() => {
                    if (icon) icon.classList.remove('spin-icon');
                });
        },

        toggleSelectAll: function(master) {
            document.querySelectorAll('.hl-row-chk').forEach(c => { c.checked = !!master.checked; });
            actualizarContadorSeleccion();
        },

        actualizarSeleccion: actualizarContadorSeleccion,

        descargarExcel: function() {
            const params = new URLSearchParams();
            params.set('tipo', _tipoFiltro);
            const s  = document.getElementById('hlFiltroSearch')?.value.trim() || '';
            const fd = document.getElementById('hlFiltroDesde')?.value || '';
            const fh = document.getElementById('hlFiltroHasta')?.value || '';
            if (s)  params.set('search', s);
            if (fd) params.set('fecha_desde', fd);
            if (fh) params.set('fecha_hasta', fh);
            window.location.href = BASE + 'logistica/hlexpress/exportar-excel?' + params.toString();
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
            fetch(BASE + 'logistica/hlexpress/pendientes?tipo=todos&limit=1000', { credentials: 'same-origin' })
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
                            Swal.fire('Aviso', 'Este pedido ya fue enviado o no requiere corrección en HL Express.', 'info');
                        }
                    } else {
                        Swal.fire('Error', data.error || 'No se pudo cargar el pedido.', 'error');
                    }
                })
                .catch(err => Swal.fire('Error de red', err.message, 'error'));
        },

        buscarCodeCity: function() {
            const q    = document.getElementById('hlCcSearchInput')?.value.trim() || '';
            const list = document.getElementById('hlCcResultados');
            if (!list) return;
            if (!q) {
                list.classList.add('d-none');
                list.innerHTML = '';
                return;
            }
            fetch(BASE + 'logistica/hlexpress/buscar-code-city?q=' + encodeURIComponent(q) + '&limit=20', { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    const items = (data.ok && data.items) ? data.items : [];
                    if (!items.length) {
                        list.innerHTML = '<div class="list-group-item small text-muted">Sin resultados para "' + escHl(q) + '"</div>';
                        list.classList.remove('d-none');
                        return;
                    }
                    list.innerHTML = '';
                    items.forEach(cc => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'list-group-item list-group-item-action py-1 px-2 small d-flex justify-content-between align-items-center';
                        const geo = [cc.departamento, cc.municipio, cc.barrio].filter(Boolean).join(' · ');
                        btn.innerHTML = '<span><strong class="font-monospace text-dark">' + escHl(cc.code_city) + '</strong>' +
                            (geo ? (' — ' + escHl(geo)) : '') +
                            (cc.usos ? (' <span class="text-muted">(' + Number(cc.usos) + ')</span>') : '') +
                            '</span><span class="badge bg-light text-dark border">Usar</span>';
                        btn.addEventListener('click', () => {
                            document.getElementById('hlEditCodeCity').value = cc.code_city || '';
                            const autoGeo = document.getElementById('hlCcAutoFillGeo')?.checked;
                            if (autoGeo) {
                                if (cc.departamento) document.getElementById('hlEditDepartamento').value = cc.departamento;
                                if (cc.municipio)    document.getElementById('hlEditMunicipio').value    = cc.municipio;
                                if (cc.barrio)       document.getElementById('hlEditUbicacion').value    = cc.barrio;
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
            const idPedido = Number(document.getElementById('hlEditIdPedido').value || 0);
            if (!idPedido) return;

            const campos = {
                code_city:     document.getElementById('hlEditCodeCity').value.trim(),
                destinatario:  document.getElementById('hlEditDestinatario').value.trim(),
                telefono:      document.getElementById('hlEditTelefono').value.trim(),
                direccion:     document.getElementById('hlEditDireccion').value.trim(),
                comentario:    document.getElementById('hlEditComentario').value.trim(),
                departamento:  document.getElementById('hlEditDepartamento').value.trim(),
                municipio:     document.getElementById('hlEditMunicipio').value.trim(),
                ubicacion:     document.getElementById('hlEditUbicacion').value.trim(),
                codigo_postal: document.getElementById('hlEditCodigoPostal').value.trim(),
                entre_calles:  document.getElementById('hlEditEntreCalles').value.trim(),
            };

            const btnSave = document.getElementById('hlBtnSoloGuardar');
            const btnSend = document.getElementById('hlBtnGuardarYReenviar');
            const resBox  = document.getElementById('hlEditResultadoBox');
            btnSave.disabled = true;
            btnSend.disabled = true;
            resBox.classList.add('d-none');

            const oldSendHtml = btnSend.innerHTML;
            if (reenviar) {
                btnSend.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Guardando y reenviando...';
            }

            fetch(BASE + 'logistica/hlexpress/actualizar-pedido', {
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
                            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalEditarHLExpress')).hide();
                            Swal.fire({
                                icon: 'success',
                                title: '¡Reenvío exitoso!',
                                html: 'Orden <strong>#' + escHl(data.numero_orden) + '</strong> enviada a HL Express.' +
                                      (rv.tracking ? '<br>Guía asignada: <code>' + escHl(rv.tracking) + '</code>' : ''),
                            }).then(() => {
                                if (MODE === 'detail') {
                                    window.location.reload();
                                } else {
                                    api.cargarLista(true);
                                }
                            });
                            return;
                        } else {
                            if (data.estado_pedido && ['pending', 'scheduled'].includes(data.estado_pedido.status)) {
                                rellenarModalEdicion(data.estado_pedido);
                            }
                            const boxNow = document.getElementById('hlEditResultadoBox');
                            boxNow.className = 'alert alert-warning mt-3 mb-0 small';
                            boxNow.innerHTML = '<strong>Datos guardados</strong>, pero el reenvío a HL Express devolvió un error:<br>' + escHl(rv.message || 'Error desconocido');
                            boxNow.classList.remove('d-none');
                            if (MODE === 'dashboard') {
                                api.cargarLista(true);
                            }
                            return;
                        }
                    }

                    if (data.estado_pedido && ['pending', 'scheduled'].includes(data.estado_pedido.status)) {
                        rellenarModalEdicion(data.estado_pedido);
                    }
                    const boxSave = document.getElementById('hlEditResultadoBox');
                    boxSave.className = 'alert alert-success mt-3 mb-0 small';
                    boxSave.textContent = data.actualizado
                        ? 'Cambios guardados correctamente. Cuando estés listo presiona "Guardar y Reenviar a HL Express".'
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

        reenviarPorId: function(idPedido) {
            const found = _items.find(x => Number(x.id) === Number(idPedido));
            api.reenviarUno(Number(idPedido), found ? found.numero_orden : idPedido);
        },

        reenviarUno: function(idPedido, numeroOrden) {
            Swal.fire({
                title: '¿Reenviar pedido #' + escHl(numeroOrden || idPedido) + '?',
                text: 'Se intentará crear la guía nuevamente en HL Express con los datos actuales del pedido.',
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
            const ids = Array.from(document.querySelectorAll('.hl-row-chk:checked')).map(c => Number(c.value)).filter(v => v > 0);
            if (!ids.length) return;
            Swal.fire({
                title: '¿Reenviar ' + ids.length + ' pedido(s) a HL Express?',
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
                title: 'Reenviando a HL Express...',
                text: 'Procesando ' + ids.length + ' pedido(s). Por favor espera.',
                allowOutsideClick: false,
                didOpen: () => Swal.showLoading()
            });

            fetch(BASE + 'logistica/hlexpress/reenviar', {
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
                        return '<li class="small ' + cls + '"><strong>#' + escHl(d.numero_orden) + ':</strong> ' +
                            escHl(d.tracking ? ('Guía ' + d.tracking + ' — ') : '') + escHl(d.message) + '</li>';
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
            document.getElementById('hlBulkPaso1').classList.remove('d-none');
            document.getElementById('hlBulkPaso2').classList.add('d-none');
            document.getElementById('hlBulkPaso3').classList.add('d-none');
            document.getElementById('hlBulkBtnPreview').classList.remove('d-none');
            document.getElementById('hlBulkBtnConfirmar').classList.add('d-none');
            document.getElementById('hlBulkBtnAtras').classList.add('d-none');
            document.getElementById('hlBulkFileInput').value = '';
            document.getElementById('hlBulkUploadError').classList.add('d-none');
            setBulkStep(1);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalBulkHLExpress')).show();
        },

        volverPaso1Bulk: function() {
            _bulkJobId = null;
            document.getElementById('hlBulkPaso1').classList.remove('d-none');
            document.getElementById('hlBulkPaso2').classList.add('d-none');
            document.getElementById('hlBulkPaso3').classList.add('d-none');
            document.getElementById('hlBulkBtnPreview').classList.remove('d-none');
            document.getElementById('hlBulkBtnConfirmar').classList.add('d-none');
            document.getElementById('hlBulkBtnAtras').classList.add('d-none');
            setBulkStep(1);
        },

        enviarPreviewBulk: function() {
            const fileInput = document.getElementById('hlBulkFileInput');
            const errDiv    = document.getElementById('hlBulkUploadError');
            errDiv.classList.add('d-none');

            if (!fileInput.files.length) {
                errDiv.textContent = 'Selecciona un archivo (.xlsx, .xls o .csv) primero.';
                errDiv.classList.remove('d-none');
                return;
            }

            const btn = document.getElementById('hlBulkBtnPreview');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Analizando...';

            const fd = new FormData();
            fd.append('archivo', fileInput.files[0]);

            fetch(BASE + 'logistica/hlexpress/bulk-preview', {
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
                    document.getElementById('hlBulkTotalCount').textContent   = s.total || 0;
                    document.getElementById('hlBulkChangedCount').textContent = s.con_cambios || 0;
                    document.getElementById('hlBulkErrorCount').textContent   = s.errores || 0;
                    document.getElementById('hlBulkWarnCount').textContent    = s.advertencias || 0;

                    const errList  = document.getElementById('hlBulkErrorList');
                    const warnList = document.getElementById('hlBulkWarnList');
                    errList.innerHTML = (data.errores && data.errores.length)
                        ? '<div class="alert alert-danger small"><strong>Errores (' + data.errores.length + '):</strong><ul class="mb-0 mt-1">' +
                          data.errores.slice(0, 20).map(e => '<li>' + escHl(e) + '</li>').join('') + '</ul></div>'
                        : '';
                    warnList.innerHTML = (data.advertencias && data.advertencias.length)
                        ? '<div class="alert alert-warning small"><strong>Advertencias (' + data.advertencias.length + '):</strong><ul class="mb-0 mt-1">' +
                          data.advertencias.slice(0, 20).map(w => '<li>' + escHl(w) + '</li>').join('') + '</ul></div>'
                        : '';

                    const tbody = document.getElementById('hlBulkPreviewBody');
                    tbody.innerHTML = (data.preview_rows || []).map(row => {
                        const cambiosArr = Object.values(row.cambios || {});
                        const cambiosHtml = cambiosArr.length
                            ? cambiosArr.map(c => '<div class="small"><strong>' + escHl(c.label) + ':</strong> <span class="text-muted text-decoration-line-through">' + escHl(c.antes || '—') + '</span> → <span class="text-success fw-bold">' + escHl(c.nuevo) + '</span></div>').join('')
                            : '<span class="text-muted small">Sin cambios</span>';

                        let stBadge = '';
                        if (row.ya_enviado) {
                            stBadge = '<span class="badge bg-secondary">Ya enviado</span>';
                        } else if (row.listo_para_reenvio) {
                            stBadge = '<span class="badge bg-success">Listo para reenvío</span>';
                        } else {
                            stBadge = '<span class="badge bg-warning text-dark">Pendiente: ' + escHl((row.campos_faltantes_labels || []).join('; ')) + '</span>';
                        }

                        return `
                            <tr>
                                <td>${escHl(row._line)}</td>
                                <td><code>#${escHl(row.numero_orden)}</code></td>
                                <td class="small">${escHl(row.destinatario || '—')}</td>
                                <td>${cambiosHtml}</td>
                                <td>${stBadge}</td>
                            </tr>
                        `;
                    }).join('');

                    document.getElementById('hlBulkPaso1').classList.add('d-none');
                    document.getElementById('hlBulkPaso2').classList.remove('d-none');
                    document.getElementById('hlBulkBtnPreview').classList.add('d-none');
                    document.getElementById('hlBulkBtnAtras').classList.remove('d-none');

                    const btnConf = document.getElementById('hlBulkBtnConfirmar');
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
            const btn = document.getElementById('hlBulkBtnConfirmar');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Actualizando y reenviando...';

            const reenviar = !!document.getElementById('hlBulkChkReenviar')?.checked;
            const reenviarSinCambios = !!document.getElementById('hlBulkChkSinCambios')?.checked;

            fetch(BASE + 'logistica/hlexpress/bulk-commit', {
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
                    document.getElementById('hlBulkPaso2').classList.add('d-none');
                    document.getElementById('hlBulkBtnConfirmar').classList.add('d-none');
                    document.getElementById('hlBulkBtnAtras').classList.add('d-none');
                    document.getElementById('hlBulkPaso3').classList.remove('d-none');
                    setBulkStep(3);

                    if (!data.ok || !data.summary) {
                        document.getElementById('hlBulkResultSummary').innerHTML =
                            '<div class="alert alert-danger">' + escHl(data.error || 'Error al aplicar los cambios.') + '</div>';
                        return;
                    }

                    if (data.resumen) {
                        actualizarBadgesGlobales(data.resumen);
                    }

                    const s = data.summary;
                    const alertCls = s.reenviados_error > 0 ? 'alert-warning' : 'alert-success';
                    document.getElementById('hlBulkResultSummary').innerHTML = `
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

                    const tbody = document.getElementById('hlBulkResultBody');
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
                                <td><code>#${escHl(d.numero_orden)}</code></td>
                                <td class="small">${escHl(d.destinatario || '—')}</td>
                                <td>${d.actualizado ? '<span class="badge bg-primary">Actualizado</span>' : '<span class="badge bg-light text-dark border">Sin cambios</span>'}</td>
                                <td>${stBadge}</td>
                                <td class="small">
                                    ${d.tracking ? '<code class="me-1">' + escHl(d.tracking) + '</code><br>' : ''}
                                    <span class="${d.reenvio_status === 'error' ? 'text-danger' : 'text-muted'}">${escHl(d.mensaje || '')}</span>
                                </td>
                            </tr>
                        `;
                    }).join('');

                    api.cargarLista(true);
                })
                .catch(err => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-send-check-fill me-1"></i>Confirmar, Actualizar y Reenviar';
                    document.getElementById('hlBulkPaso2').classList.add('d-none');
                    document.getElementById('hlBulkPaso3').classList.remove('d-none');
                    document.getElementById('hlBulkResultSummary').innerHTML =
                        '<div class="alert alert-danger">Error de red: ' + escHl(err.message) + '</div>';
                });
        }
    };

    window.HLExpressReenvio = api;

    document.addEventListener('DOMContentLoaded', function() {
        const ccInput = document.getElementById('hlCcSearchInput');
        if (ccInput) {
            ccInput.addEventListener('input', function() {
                clearTimeout(_ccSearchTimer);
                _ccSearchTimer = setTimeout(() => api.buscarCodeCity(), 250);
            });
            ccInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    api.buscarCodeCity();
                }
            });
        }

        if (MODE === 'dashboard') {
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('tab') === 'hlexpress') {
                api.cargarLista(true);
            }
        }
    });
})();
</script>
<?php unset($hlPanelMode); ?>
