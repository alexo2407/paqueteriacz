<?php
/**
 * Parcial de UI y JavaScript para el tab "Estados DovExpress" en el Portal Logística.
 * Permite consultar eventos/POD en vivo (por lotes de 10 guías), comparar historial
 * y aplicar homologaciones de estado sobre pedidos despachados a DovExpress Costa Rica.
 */
$dovEstBaseUrl = defined('RUTA_URL') ? RUTA_URL : '/';
?>

<style>
    .dovest-kpi-card {
        cursor: pointer;
        border-radius: 10px;
        border: 1.5px solid #e9ecef;
        background: #fff;
        transition: all 0.2s ease;
        user-select: none;
    }
    .dovest-kpi-card:hover {
        border-color: #059669;
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(5, 150, 105, 0.14);
    }
    .dovest-kpi-card.active {
        border-color: #059669;
        background: #ecfdf5;
        box-shadow: 0 2px 8px rgba(5, 150, 105, 0.18);
    }
    @keyframes dovEstSpin {
        from { transform: rotate(0deg); }
        to { transform: rotate(360deg); }
    }
    .spin-icon {
        display: inline-block;
        animation: dovEstSpin 0.9s linear infinite;
    }
</style>

<!-- Modal: Historial Completo DovExpress vs Tracking Interno -->
<div class="modal fade" id="modalHistoriaDovExpress" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #065f46 0%, #059669 100%);">
                <div>
                    <h5 class="modal-title fw-bold mb-0">
                        <i class="bi bi-clock-history me-2"></i>Tracking DovExpress Costa Rica vs Sistema Interno
                    </h5>
                    <small class="opacity-75" id="modalHistoriaDovSubtitulo">Consultando tracking...</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body bg-light" id="modalHistoriaDovBody">
                <div class="text-center py-5">
                    <div class="spinner-border text-success" role="status"></div>
                </div>
            </div>
            <div class="modal-footer bg-white">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Visor de Evidencias POD (Fotos / Firmas) DovExpress -->
<div class="modal fade" id="modalPodDovExpress" tabindex="-1" aria-hidden="true" style="z-index: 1065;">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #047857 0%, #10b981 100%);">
                <h5 class="modal-title fw-bold mb-0" id="modalPodDovTitle">
                    <i class="bi bi-camera-fill me-2"></i><span>Evidencia POD — DovExpress</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body bg-light" id="modalPodDovBody"></div>
            <div class="modal-footer bg-white">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    const BASE_URL = <?= json_encode($dovEstBaseUrl, JSON_UNESCAPED_SLASHES) ?>;

    let loadedOnce = false;
    let etapaActual = 'todos';
    let itemsList = [];
    let orderIdsList = [];
    let estadosDisponibles = [];
    let apiConfigured = true;
    let isSyncing = false;
    let cancelRequested = false;

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function bindPodImageFallbacks(container) {
        if (!container) return;
        container.querySelectorAll('img[data-fallback]').forEach(function(img) {
            img.addEventListener('error', function() {
                const fb = img.getAttribute('data-fallback') || '';
                if (fb && !img.dataset.triedFb && img.src !== fb) {
                    img.dataset.triedFb = '1';
                    img.src = fb;
                }
            });
        });
    }

    function mostrarAlerta(html, tipo) {
        const el = document.getElementById('dovEstAlerts');
        if (!el) return;
        if (!html) {
            el.innerHTML = '';
            return;
        }
        const cls = tipo === 'danger' ? 'alert-danger'
            : (tipo === 'warning' ? 'alert-warning'
            : (tipo === 'success' ? 'alert-success' : 'alert-info'));
        el.innerHTML = `<div class="alert ${cls} py-2 small mb-3">${html}</div>`;
    }

    function buildSelectOptions(selectedId) {
        let html = '<option value="">— Mantener actual —</option>';
        estadosDisponibles.forEach(function(est) {
            const sel = (selectedId && Number(selectedId) === Number(est.id)) ? 'selected' : '';
            html += `<option value="${est.id}" ${sel}>${esc(est.nombre_estado)}</option>`;
        });
        return html;
    }

    function actualizarContadorSeleccion() {
        const count = document.querySelectorAll('.dov-est-chk:checked').length;
        const btn = document.getElementById('btnDovEstAplicarMasivo');
        const sp = document.getElementById('dovEstSelectedCount');
        if (sp) sp.textContent = count;
        if (btn) btn.classList.toggle('d-none', count === 0);
    }

    function renderTabla() {
        const tbody = document.getElementById('dovEstTableBody');
        const chkAll = document.getElementById('dovEstChkAll');
        if (chkAll) chkAll.checked = false;
        actualizarContadorSeleccion();
        if (!tbody) return;

        if (!itemsList.length) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No hay pedidos despachados a DovExpress que coincidan con este filtro.</td></tr>';
            return;
        }

        tbody.innerHTML = itemsList.map(function(it) {
            const rowClass = it.tiene_cambio_pendiente ? 'table-success bg-opacity-10' : '';
            const pods = Array.isArray(it.pods) ? it.pods : [];
            const podBtnHtml = pods.length > 0
                ? `<div class="mt-1">
                       <button type="button" class="btn btn-xs btn-outline-success py-0 px-2" style="font-size:0.74rem;" onclick="DovExpressEstados.verPodPedido(${it.id})">
                           <i class="bi bi-camera-fill me-1"></i>Ver POD (${pods.length})
                       </button>
                   </div>`
                : '';

            const eventoHtml = it.ultimo_evento_codigo
                ? `<div>
                       <span class="badge bg-dark me-1">${esc(it.ultimo_evento_codigo)}</span>
                       <span class="small fw-semibold">${esc(it.ultimo_evento_desc || '')}</span>
                   </div>
                   <div class="text-muted" style="font-size:0.74rem;">
                       ${esc(it.ultimo_evento_fecha || '')}${it.total_eventos > 1 ? ` · ${it.total_eventos} evento(s)` : ''}
                   </div>
                   ${podBtnHtml}`
                : '<span class="text-muted small">Sin eventos registrados aún</span>';

            const selectDisabled = it.bloqueado_entregado ? 'disabled' : '';
            const selInicial = it.tiene_cambio_pendiente ? it.estado_sugerido_id : '';

            let sugeridoHint = '';
            if (it.bloqueado_entregado) {
                sugeridoHint = '<div class="text-muted mt-1" style="font-size:0.72rem;"><i class="bi bi-lock-fill me-1"></i>Estado entregado protegido</div>';
            } else if (it.tiene_cambio_pendiente && it.estado_sugerido_nombre) {
                sugeridoHint = `<div class="text-success mt-1" style="font-size:0.72rem;"><i class="bi bi-stars me-1"></i>Sugerido: <strong>${esc(it.estado_sugerido_nombre)}</strong></div>`;
            }

            return `
            <tr class="${rowClass}">
                <td>
                    <input type="checkbox" class="form-check-input dov-est-chk"
                           data-id="${it.id}"
                           data-pendiente="${it.tiene_cambio_pendiente ? '1' : '0'}"
                           ${selectDisabled}
                           onchange="DovExpressEstados.actualizarContadorSeleccion()">
                </td>
                <td>
                    <div class="fw-bold">
                        <a href="${BASE_URL}logistica/ver/${it.id}" class="text-decoration-none text-dark">#${esc(it.numero_orden)}</a>
                    </div>
                    <div class="small">${esc(it.destinatario)}</div>
                    ${it.ubicacion ? `<div class="text-muted" style="font-size:0.74rem;">${esc(it.ubicacion)}</div>` : ''}
                </td>
                <td>
                    ${it.tracking_number ? `<div><code class="small">${esc(it.tracking_number)}</code></div>` : '<span class="text-muted small">Sin guía</span>'}
                    <div class="text-muted" style="font-size:0.72rem;">${esc(it.nombre_cliente || '')}</div>
                </td>
                <td><span class="badge bg-secondary">${esc(it.estado_actual)}</span></td>
                <td>${eventoHtml}</td>
                <td>
                    <select class="form-select form-select-sm dov-est-sel" id="dovEstSel_${it.id}" ${selectDisabled}>
                        ${buildSelectOptions(selInicial)}
                    </select>
                    ${sugeridoHint}
                </td>
                <td class="text-end text-nowrap">
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-secondary" onclick="DovExpressEstados.consultarUnoEnVivo(${it.id})" title="Consultar estado en vivo en DovExpress">
                            <i class="bi bi-cloud-arrow-down"></i>
                        </button>
                        <button type="button" class="btn btn-outline-primary" onclick="DovExpressEstados.verHistoria(${it.id})" title="Ver historial DovExpress vs Interno">
                            <i class="bi bi-clock-history"></i>
                        </button>
                        <button type="button" class="btn btn-outline-success" onclick="DovExpressEstados.aplicarUno(${it.id})" title="Aplicar estado al pedido y notificar" ${selectDisabled}>
                            <i class="bi bi-check-lg"></i>
                        </button>
                    </div>
                </td>
            </tr>`;
        }).join('');
    }

    function buildCambioPayload(idPedido) {
        const it = itemsList.find(x => Number(x.id) === Number(idPedido));
        const selVal = document.getElementById('dovEstSel_' + idPedido)?.value || '';
        let obs = '';
        if (it && it.ultimo_evento_codigo) {
            obs = `[${it.ultimo_evento_codigo}] ${it.ultimo_evento_desc || ''}`;
            if (it.tracking_number) {
                obs += ` (${it.tracking_number})`;
            }
        }
        return {
            id_pedido: Number(idPedido),
            tracking_number: it ? (it.tracking_number || '') : '',
            codigo_dov: it ? (it.ultimo_evento_codigo || '') : '',
            id_estado_nuevo: selVal ? Number(selVal) : 0,
            observaciones: obs
        };
    }

    function enviarCambios(cambios) {
        if (!cambios.length) return;
        Swal.fire({
            title: 'Sincronizando estados...',
            text: `Actualizando ${cambios.length} pedido(s) y enviando notificaciones...`,
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        fetch(BASE_URL + 'logistica/dovexpress/aplicar-estados', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ cambios })
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                Swal.fire({
                    icon: 'success',
                    title: '¡Sincronizado!',
                    text: data.message,
                    timer: 2200,
                    showConfirmButton: false
                }).then(() => api.cargarLista(true));
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'Aviso',
                    text: data.message || 'No se pudieron aplicar los cambios.'
                });
            }
        })
        .catch(err => {
            Swal.fire({ icon: 'error', title: 'Error de red', text: err.message });
        });
    }

    const api = {
        seleccionarEtapa: function(etapa) {
            etapaActual = etapa;
            document.querySelectorAll('#dovEstKpiRow .dovest-kpi-card').forEach(function(c) {
                c.classList.toggle('active', c.dataset.etapa === etapa);
            });
            api.cargarLista(true);
        },

        cargarLista: function(forceRefresh) {
            if (loadedOnce && !forceRefresh) return Promise.resolve();

            const tbody = document.getElementById('dovEstTableBody');
            const icon = document.getElementById('dovEstRefreshIcon');
            if (icon) icon.classList.add('spin-icon');
            if (tbody) {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>Cargando pedidos de DovExpress...</td></tr>';
            }

            const params = new URLSearchParams();
            params.set('etapa', etapaActual);
            const ord = document.getElementById('dovEstFiltroOrden')?.value.trim() || '';
            const trk = document.getElementById('dovEstFiltroTracking')?.value.trim() || '';
            const inc = document.getElementById('dovEstIncluirFinales')?.checked ? '1' : '0';
            if (ord) params.set('order_number', ord);
            if (trk) params.set('tracking_number', trk);
            params.set('incluir_finales', inc);

            return fetch(BASE_URL + 'logistica/dovexpress/estados?' + params.toString(), { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    loadedOnce = true;
                    if (!data.success) {
                        if (tbody) {
                            tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">${esc(data.message || 'Error al cargar estados')}</td></tr>`;
                        }
                        return;
                    }

                    itemsList = Array.isArray(data.items) ? data.items : [];
                    orderIdsList = Array.isArray(data.order_ids) ? data.order_ids : itemsList.map(i => i.id);
                    estadosDisponibles = Array.isArray(data.estados_disponibles) ? data.estados_disponibles : [];
                    apiConfigured = Boolean(data.api_configured);

                    const k = data.kpis || {};
                    const setTxt = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
                    setTxt('dovEstKpiTodos', k.todos ?? 0);
                    setTxt('dovEstKpiPendientes', k.pendientes ?? 0);
                    setTxt('dovEstKpiEnRuta', k.en_ruta ?? 0);
                    setTxt('dovEstKpiEntregados', k.entregados ?? 0);
                    setTxt('dovEstKpiIncidencias', k.incidencias ?? 0);
                    setTxt('dovEstHeaderCount', itemsList.length);
                    setTxt('badgeDovEstadosCount', (k.pendientes > 0) ? k.pendientes : (k.todos ?? 0));
                    setTxt('dovEstLastRefreshLabel', data.last_refresh ? ('Actualizado: ' + data.last_refresh) : '');

                    if (!apiConfigured && !isSyncing) {
                        mostrarAlerta(
                            '<i class="bi bi-key me-1"></i>La <strong>API Key</strong> de DovExpress aún no está configurada en <em>Forwarding → Proveedores</em>. Se muestran únicamente los eventos almacenados localmente.',
                            'warning'
                        );
                    } else if (!isSyncing) {
                        const alertsEl = document.getElementById('dovEstAlerts');
                        if (alertsEl && alertsEl.dataset.keepBanner !== '1') {
                            alertsEl.innerHTML = '';
                        }
                        if (alertsEl) delete alertsEl.dataset.keepBanner;
                    }

                    renderTabla();
                })
                .catch(err => {
                    if (tbody) {
                        tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">Error de red: ${esc(err.message)}</td></tr>`;
                    }
                })
                .finally(() => {
                    if (icon && !isSyncing) icon.classList.remove('spin-icon');
                });
        },

        refrescarDesdeApi: async function() {
            if (isSyncing) return;
            if (!apiConfigured) {
                Swal.fire({
                    icon: 'warning',
                    title: 'API Key no configurada',
                    text: 'Configura el api-key de DovExpress en Forwarding → Proveedores antes de consultar en vivo.'
                });
                return;
            }

            if (!loadedOnce) {
                await api.cargarLista(true);
            }

            const targets = orderIdsList.slice(0, 200);
            if (!targets.length) {
                mostrarAlerta('<i class="bi bi-info-circle me-1"></i>No hay pedidos despachados a DovExpress en este filtro para consultar en vivo.', 'info');
                return;
            }

            isSyncing = true;
            cancelRequested = false;

            const btnRefresh = document.getElementById('btnDovEstRefreshLive');
            const icon = document.getElementById('dovEstRefreshIcon');
            const progWrap = document.getElementById('dovEstProgressWrap');
            const progText = document.getElementById('dovEstProgressText');
            const progBar = document.getElementById('dovEstProgressBar');

            if (btnRefresh) btnRefresh.disabled = true;
            if (icon) icon.classList.add('spin-icon');
            if (progWrap) progWrap.classList.remove('d-none');
            if (progBar) progBar.style.width = '0%';

            const chunkSize = 10;
            const total = targets.length;
            let processed = 0;
            let totalChecked = 0;
            let totalEvents = 0;
            let totalNotFound = 0;
            let stoppedReason = '';
            const errors = [];

            for (let i = 0; i < total; i += chunkSize) {
                if (cancelRequested) {
                    stoppedReason = 'Consulta cancelada por el usuario.';
                    break;
                }

                const chunk = targets.slice(i, i + chunkSize);
                if (progText) {
                    progText.textContent = `Consultando ${Math.min(i + chunk.length, total)} de ${total} guía(s) en DovExpress...`;
                }

                try {
                    const resp = await fetch(BASE_URL + 'logistica/dovexpress/consultar-lote', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ ids: chunk })
                    });
                    const data = await resp.json();

                    if (!data.success && !data.ok) {
                        errors.push(data.message || 'Error al consultar lote.');
                        if (data.auth_error) {
                            stoppedReason = data.message || 'Error de autenticación DovExpress.';
                            break;
                        }
                    } else {
                        totalChecked += Number(data.checked || 0);
                        totalEvents += Number(data.events_recorded || 0);
                        totalNotFound += Number(data.not_found || 0);
                        if (Array.isArray(data.errors) && data.errors.length) {
                            data.errors.forEach(e => errors.push(e));
                        }
                        if (data.auth_error || data.rate_limited) {
                            stoppedReason = data.rate_limited
                                ? 'Se alcanzó temporalmente el límite de peticiones de DovExpress (HTTP 429).'
                                : 'Error de autenticación (HTTP 401) con la API Key de DovExpress.';
                            break;
                        }
                    }
                } catch (err) {
                    errors.push('Error de red en lote: ' + err.message);
                }

                processed = Math.min(i + chunk.length, total);
                if (progBar) {
                    progBar.style.width = Math.round((processed / total) * 100) + '%';
                }
            }

            isSyncing = false;
            if (btnRefresh) btnRefresh.disabled = false;
            if (icon) icon.classList.remove('spin-icon');
            if (progWrap) progWrap.classList.add('d-none');

            const alertsEl = document.getElementById('dovEstAlerts');
            if (alertsEl) alertsEl.dataset.keepBanner = '1';

            const resumenTxt = `<i class="bi bi-cloud-check me-1"></i><strong>Consulta finalizada:</strong> ${totalChecked} guía(s) verificada(s), ${totalEvents} evento(s) nuevo(s)/POD registrado(s)${totalNotFound > 0 ? `, ${totalNotFound} aún sin registro en DovExpress` : ''}.`
                + (stoppedReason ? `<br><span class="text-danger">${esc(stoppedReason)}</span>` : '')
                + (errors.length ? `<br><small class="text-muted">${esc(errors.slice(0, 3).join(' | '))}</small>` : '');

            mostrarAlerta(resumenTxt, (stoppedReason || errors.length) ? 'warning' : 'success');
            await api.cargarLista(true);
        },

        cancelarSync: function() {
            cancelRequested = true;
        },

        consultarUnoEnVivo: function(idPedido) {
            if (!apiConfigured) {
                Swal.fire({
                    icon: 'warning',
                    title: 'API Key no configurada',
                    text: 'Configura el api-key de DovExpress en Forwarding → Proveedores.'
                });
                return;
            }
            const icon = document.getElementById('dovEstRefreshIcon');
            if (icon) icon.classList.add('spin-icon');

            fetch(BASE_URL + 'logistica/dovexpress/consultar-lote', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ids: [Number(idPedido)] })
            })
            .then(r => r.json())
            .then(data => {
                const alertsEl = document.getElementById('dovEstAlerts');
                if (alertsEl) alertsEl.dataset.keepBanner = '1';
                if (!data.success && !data.ok) {
                    mostrarAlerta(`<i class="bi bi-exclamation-triangle me-1"></i>${esc(data.message || 'No se pudo consultar en DovExpress.')}`, 'warning');
                } else if (Array.isArray(data.errors) && data.errors.length) {
                    mostrarAlerta(`<i class="bi bi-exclamation-triangle me-1"></i>${esc(data.errors.join(' | '))}`, 'warning');
                } else if (Number(data.not_found || 0) > 0) {
                    mostrarAlerta('<i class="bi bi-info-circle me-1"></i>La guía todavía no aparece en DovExpress (401 Orden no encontrada).', 'info');
                } else {
                    mostrarAlerta(`<i class="bi bi-check-circle me-1"></i>Guía consultada en vivo (${Number(data.events_recorded || 0)} evento(s) nuevo(s) guardado(s)).`, 'success');
                }
                return api.cargarLista(true);
            })
            .catch(err => {
                mostrarAlerta('Error de red al consultar DovExpress: ' + esc(err.message), 'danger');
            })
            .finally(() => {
                if (icon) icon.classList.remove('spin-icon');
            });
        },

        verHistoria: function(idPedido) {
            const modalEl = document.getElementById('modalHistoriaDovExpress');
            const subEl = document.getElementById('modalHistoriaDovSubtitulo');
            const bodyEl = document.getElementById('modalHistoriaDovBody');
            if (!modalEl || !bodyEl) return;

            if (subEl) subEl.textContent = 'Consultando DovExpress...';
            bodyEl.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-success"></div></div>';
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();

            fetch(BASE_URL + 'logistica/dovexpress/eventos/' + Number(idPedido), { credentials: 'same-origin' })
                .then(r => r.json())
                .then(data => {
                    if (!data.success) {
                        bodyEl.innerHTML = `<div class="alert alert-danger mb-0">${esc(data.message || 'Error al obtener historial.')}</div>`;
                        return;
                    }

                    if (subEl) {
                        subEl.textContent = `Orden #${data.numero_orden} · ${data.destinatario}${data.tracking_number ? ' · Guía: ' + data.tracking_number : ''}`;
                    }

                    const evDov = Array.isArray(data.eventos_dov) ? data.eventos_dov : [];
                    const evInt = Array.isArray(data.historial_interno) ? data.historial_interno : [];

                    const warningHtml = data.api_warning
                        ? `<div class="alert alert-warning py-2 small mb-3"><i class="bi bi-exclamation-triangle me-1"></i>${esc(data.api_warning)}</div>`
                        : '';

                    const htmlDov = evDov.length === 0
                        ? '<p class="text-muted small p-3 mb-0">Sin eventos reportados aún en DovExpress.</p>'
                        : '<div class="list-group list-group-flush">' + evDov.map(function(ev, idx) {
                            const pods = Array.isArray(ev.pods) ? ev.pods : [];
                            const podHtml = pods.length > 0
                                ? `<div class="mt-1">
                                       <button type="button" class="btn btn-xs btn-outline-success py-0 px-2 dov-hist-pod-btn" data-ev-idx="${idx}">
                                           <i class="bi bi-camera-fill me-1"></i>Ver POD (${pods.length})
                                       </button>
                                   </div>`
                                : '';
                            return `
                                <div class="list-group-item px-3 py-2">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <span class="badge bg-dark me-1">${esc(ev.code || '')}</span>
                                            ${ev.es_actual ? '<span class="badge bg-success">Actual</span>' : ''}
                                        </div>
                                        <small class="text-muted">${esc(ev.fecha || '')}</small>
                                    </div>
                                    <div class="small mt-1 fw-semibold">${esc(ev.status_name || '')}</div>
                                    ${podHtml}
                                </div>`;
                        }).join('') + '</div>';

                    const htmlInt = evInt.length === 0
                        ? '<p class="text-muted small p-3 mb-0">Sin historial interno registrado.</p>'
                        : '<div class="list-group list-group-flush">' + evInt.map(function(hi) {
                            return `
                                <div class="list-group-item px-3 py-2">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="badge bg-success">${esc(hi.nombre_estado || '')}</span>
                                        <small class="text-muted">${esc(hi.created_at || '')}</small>
                                    </div>
                                    ${hi.observaciones ? `<div class="small mt-1">${esc(hi.observaciones)}</div>` : ''}
                                    ${hi.usuario_nombre ? `<div class="text-muted" style="font-size:0.72rem;">Por: ${esc(hi.usuario_nombre)}</div>` : ''}
                                </div>`;
                        }).join('') + '</div>';

                    bodyEl.innerHTML = warningHtml + `
                        <div class="row g-3">
                            <div class="col-md-7">
                                <div class="card border-0 shadow-sm h-100">
                                    <div class="card-header bg-white fw-bold small"><i class="bi bi-cloud-download text-success me-1"></i>Eventos en DovExpress (${evDov.length})</div>
                                    <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">${htmlDov}</div>
                                </div>
                            </div>
                            <div class="col-md-5">
                                <div class="card border-0 shadow-sm h-100">
                                    <div class="card-header bg-white fw-bold small"><i class="bi bi-hdd-stack text-primary me-1"></i>Nuestro Tracking Interno (${evInt.length})</div>
                                    <div class="card-body p-0" style="max-height:420px;overflow-y:auto;">${htmlInt}</div>
                                </div>
                            </div>
                        </div>`;

                    bodyEl.querySelectorAll('.dov-hist-pod-btn').forEach(function(btn) {
                        btn.addEventListener('click', function() {
                            const idx = Number(btn.getAttribute('data-ev-idx'));
                            const ev = evDov[idx];
                            if (ev && Array.isArray(ev.pods)) {
                                api.abrirModalPod(ev.pods, `Orden #${data.numero_orden} · [${ev.code}]`);
                            }
                        });
                    });
                })
                .catch(err => {
                    bodyEl.innerHTML = `<div class="alert alert-danger mb-0">Error de red: ${esc(err.message)}</div>`;
                });
        },

        verPodPedido: function(idPedido) {
            const it = itemsList.find(x => Number(x.id) === Number(idPedido));
            if (!it || !Array.isArray(it.pods) || !it.pods.length) return;
            api.abrirModalPod(it.pods, `Orden #${it.numero_orden}${it.tracking_number ? ' · ' + it.tracking_number : ''}`);
        },

        abrirModalPod: function(pods, titulo) {
            const modalEl = document.getElementById('modalPodDovExpress');
            const titleSpan = document.querySelector('#modalPodDovTitle span');
            const bodyEl = document.getElementById('modalPodDovBody');
            if (!modalEl || !bodyEl) return;

            if (titleSpan) titleSpan.textContent = 'Evidencia POD — ' + (titulo || 'DovExpress');

            if (!Array.isArray(pods) || !pods.length) {
                bodyEl.innerHTML = '<div class="text-center text-muted py-4">No se encontraron evidencias POD.</div>';
            } else {
                const colClass = pods.length === 1 ? 'col-12' : 'col-md-6';
                let html = '<div class="row g-3">';
                pods.forEach(function(p) {
                    const src = esc(p.src || p.url || '');
                    const fb = esc(p.fallback_url || p.url || '');
                    const openUrl = esc(p.fallback_url || p.url || p.src || '#');
                    const label = esc(p.label || 'Comprobante POD');
                    const isSig = p.type === 'signature';
                    const badgeCls = isSig ? 'bg-secondary' : (p.type === 'photo' ? 'bg-primary' : 'bg-info text-dark');

                    html += `<div class="${colClass}">
                        <div class="card border h-100 shadow-sm overflow-hidden">
                            <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                                <span class="badge ${badgeCls}">${label}</span>
                                <a href="${openUrl}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:0.78rem;">
                                    <i class="bi bi-box-arrow-up-right me-1"></i>Abrir original
                                </a>
                            </div>
                            <div class="card-body p-2 text-center bg-white d-flex align-items-center justify-content-center" style="min-height:220px;">
                                ${(p.is_image && src)
                                    ? `<img src="${src}" data-fallback="${fb}" alt="${label}" class="img-fluid rounded" style="max-height:360px;object-fit:contain;">`
                                    : `<a href="${openUrl}" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success"><i class="bi bi-box-arrow-up-right me-1"></i>Ver comprobante</a>`}
                            </div>
                        </div>
                    </div>`;
                });
                html += '</div>';
                bodyEl.innerHTML = html;
                bindPodImageFallbacks(bodyEl);
            }

            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        },

        toggleSelectAll: function(master) {
            document.querySelectorAll('.dov-est-chk:not(:disabled)').forEach(function(c) {
                c.checked = Boolean(master.checked);
            });
            actualizarContadorSeleccion();
        },

        seleccionarTodosPendientes: function() {
            document.querySelectorAll('.dov-est-chk:not(:disabled)').forEach(function(c) {
                c.checked = (c.dataset.pendiente === '1');
            });
            actualizarContadorSeleccion();
        },

        actualizarContadorSeleccion: actualizarContadorSeleccion,

        aplicarUno: function(idPedido) {
            enviarCambios([buildCambioPayload(idPedido)]);
        },

        aplicarSeleccionados: function() {
            const checked = Array.from(document.querySelectorAll('.dov-est-chk:checked'));
            if (!checked.length) return;
            enviarCambios(checked.map(c => buildCambioPayload(c.dataset.id)));
        }
    };

    window.DovExpressEstados = api;

    document.addEventListener('DOMContentLoaded', function() {
        // Carga inicial ligera solo desde BD local para poblar badge y tabla sin disparar llamadas a la API externa.
        api.cargarLista(true);
    });
})();
</script>
