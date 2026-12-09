<?php
/**
 * Tarjeta reutilizable: Prueba de Entrega (POD - Fotos y Firmas)
 *
 * Variables esperadas:
 * - $podsPedido (array): Lista normalizada de evidencias retornada por ForwardingModel::obtenerPodsPorPedido().
 * Opcionales:
 * - $podGridColClass (string): Clase de columna Bootstrap (por defecto 'col-6').
 * - $podCardId (string): ID HTML de la tarjeta (por defecto 'cardPodDetalle').
 * - $podNumeroOrden (string): Número de orden para mostrar en el título del lightbox.
 */
if (empty($podsPedido) || !is_array($podsPedido)) {
    return;
}

$podGridColClass = !empty($podGridColClass) ? (string)$podGridColClass : 'col-6';
$podCardId       = !empty($podCardId) ? (string)$podCardId : 'cardPodDetalle';
$podNumeroOrden  = isset($podNumeroOrden) ? trim((string)$podNumeroOrden) : '';
$totalPods       = count($podsPedido);
$ultimoPod       = $podsPedido[0];
?>
<div class="card shadow border-0 mb-4 overflow-hidden" id="<?= htmlspecialchars($podCardId, ENT_QUOTES, 'UTF-8') ?>">
    <div class="card-header text-white py-3 d-flex justify-content-between align-items-center"
         style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
        <h6 class="m-0 fw-bold">
            <i class="bi bi-camera-fill me-2"></i>Prueba de Entrega (POD)
        </h6>
        <span class="badge bg-white text-success rounded-pill px-2 py-1 fw-bold">
            <?= $totalPods ?> <?= $totalPods === 1 ? 'archivo' : 'archivos' ?>
        </span>
    </div>

    <div class="card-body p-3">
        <div class="row g-3">
            <?php foreach ($podsPedido as $idx => $podItem):
                $type        = (string)($podItem['type'] ?? 'pod');
                $label       = (string)($podItem['label'] ?? 'Comprobante POD');
                $src         = (string)($podItem['src'] ?? $podItem['url'] ?? '');
                $fallbackUrl = (string)($podItem['fallback_url'] ?? $podItem['url'] ?? $src);
                $openUrl     = $fallbackUrl !== '' ? $fallbackUrl : $src;
                $isImage     = !empty($podItem['is_image']);
                $isSignature = ($type === 'signature');
                $fechaRaw    = (string)($podItem['fecha_evento'] ?? '');
                $fechaFmt    = $fechaRaw !== '' ? date('d/m/Y H:i', strtotime($fechaRaw)) : '';
                $estatusStr  = trim((string)($podItem['nombre_estatus'] ?? ''));
                $guiaStr     = trim((string)($podItem['numero_guia'] ?? ''));
                $metaTexto   = implode(' · ', array_filter([
                    $estatusStr !== '' ? $estatusStr : null,
                    $fechaFmt !== '' ? $fechaFmt : null,
                    $guiaStr !== '' ? ('Guía ' . $guiaStr) : null,
                ]));

                if ($isSignature) {
                    $badgeClass = 'bg-secondary';
                    $badgeIcon  = 'bi-pen';
                } elseif ($type === 'photo') {
                    $badgeClass = 'bg-primary';
                    $badgeIcon  = 'bi-image';
                } elseif ($type === 'link') {
                    $badgeClass = 'bg-info text-dark';
                    $badgeIcon  = 'bi-link-45deg';
                } else {
                    $badgeClass = 'bg-info text-dark';
                    $badgeIcon  = 'bi-file-earmark-check';
                }

                $previewBg    = $isSignature ? '#ffffff' : '#f1f5f9';
                $imgStyle     = $isSignature
                    ? 'height:150px; object-fit:contain; padding:8px; background:#ffffff;'
                    : 'height:150px; object-fit:cover; background:#f1f5f9;';
                $modalTitle   = $label . ($podNumeroOrden !== '' ? (' — Pedido #' . $podNumeroOrden) : '');
            ?>
            <div class="<?= htmlspecialchars($podGridColClass, ENT_QUOTES, 'UTF-8') ?>">
                <div class="rounded-3 border bg-white overflow-hidden h-100 d-flex flex-column shadow-sm">
                    <div class="px-2 py-1 border-bottom bg-light d-flex justify-content-between align-items-center">
                        <span class="badge <?= $badgeClass ?>" style="font-size: 0.72rem;">
                            <i class="bi <?= $badgeIcon ?> me-1"></i><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?php if (!empty($podItem['has_local'])): ?>
                        <span class="text-success" title="Copia local disponible" style="font-size: 0.72rem;">
                            <i class="bi bi-hdd-fill"></i>
                        </span>
                        <?php endif; ?>
                    </div>

                    <?php if ($isImage && $src !== ''): ?>
                    <div class="position-relative pod-thumb-trigger"
                         role="button"
                         tabindex="0"
                         style="cursor:pointer; background:<?= $previewBg ?>; height:150px;"
                         data-pod-group="<?= htmlspecialchars($podCardId, ENT_QUOTES, 'UTF-8') ?>"
                         data-pod-index="<?= (int)$idx ?>"
                         data-pod-src="<?= htmlspecialchars($src, ENT_QUOTES, 'UTF-8') ?>"
                         data-pod-fallback="<?= htmlspecialchars($fallbackUrl, ENT_QUOTES, 'UTF-8') ?>"
                         data-pod-open="<?= htmlspecialchars($openUrl, ENT_QUOTES, 'UTF-8') ?>"
                         data-pod-title="<?= htmlspecialchars($modalTitle, ENT_QUOTES, 'UTF-8') ?>"
                         data-pod-type="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>"
                         data-pod-meta="<?= htmlspecialchars($metaTexto, ENT_QUOTES, 'UTF-8') ?>"
                         title="Clic para ampliar">
                        <img src="<?= htmlspecialchars($src, ENT_QUOTES, 'UTF-8') ?>"
                             data-fallback="<?= htmlspecialchars($fallbackUrl, ENT_QUOTES, 'UTF-8') ?>"
                             alt="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>"
                             loading="lazy"
                             class="w-100 d-block pod-thumb-img"
                             style="<?= $imgStyle ?>">
                        <div class="pod-thumb-error d-none flex-column align-items-center justify-content-center text-center p-2 h-100 text-muted"
                             style="height:150px; background:#f8fafc;">
                            <i class="bi bi-image-alt fs-4 mb-1 opacity-50"></i>
                            <span class="small mb-1" style="font-size:0.74rem;">Vista previa no disponible</span>
                            <a href="<?= htmlspecialchars($openUrl, ENT_QUOTES, 'UTF-8') ?>"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="btn btn-xs btn-outline-primary py-0 px-2"
                               style="font-size:0.74rem;"
                               onclick="event.stopPropagation();">
                                Abrir enlace
                            </a>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="d-flex flex-column align-items-center justify-content-center text-center p-3 bg-light" style="height:150px;">
                        <i class="bi bi-file-earmark-check fs-2 text-success mb-2"></i>
                        <a href="<?= htmlspecialchars($openUrl, ENT_QUOTES, 'UTF-8') ?>"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="btn btn-sm btn-outline-success">
                            <i class="bi bi-box-arrow-up-right me-1"></i>Ver comprobante
                        </a>
                    </div>
                    <?php endif; ?>

                    <div class="p-2 bg-light border-top mt-auto d-flex justify-content-between align-items-center gap-1">
                        <?php if ($isImage && $src !== ''): ?>
                        <button type="button"
                                class="btn btn-sm btn-outline-primary py-0 px-2 pod-btn-zoom"
                                style="font-size:0.78rem;"
                                data-pod-group="<?= htmlspecialchars($podCardId, ENT_QUOTES, 'UTF-8') ?>"
                                data-pod-index="<?= (int)$idx ?>"
                                data-pod-src="<?= htmlspecialchars($src, ENT_QUOTES, 'UTF-8') ?>"
                                data-pod-fallback="<?= htmlspecialchars($fallbackUrl, ENT_QUOTES, 'UTF-8') ?>"
                                data-pod-open="<?= htmlspecialchars($openUrl, ENT_QUOTES, 'UTF-8') ?>"
                                data-pod-title="<?= htmlspecialchars($modalTitle, ENT_QUOTES, 'UTF-8') ?>"
                                data-pod-type="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>"
                                data-pod-meta="<?= htmlspecialchars($metaTexto, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="bi bi-zoom-in me-1"></i>Ampliar
                        </button>
                        <?php else: ?>
                        <span class="small text-muted" style="font-size:0.74rem;">Enlace externo</span>
                        <?php endif; ?>

                        <a href="<?= htmlspecialchars($openUrl, ENT_QUOTES, 'UTF-8') ?>"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="btn btn-sm btn-outline-secondary py-0 px-2"
                           style="font-size:0.78rem;"
                           title="Abrir en nueva pestaña">
                            <i class="bi bi-box-arrow-up-right me-1"></i>Abrir
                        </a>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php
        $footerFecha = !empty($ultimoPod['fecha_evento']) ? date('d/m/Y H:i', strtotime((string)$ultimoPod['fecha_evento'])) : '';
        $footerEstatus = trim((string)($ultimoPod['nombre_estatus'] ?? ''));
        $footerGuia = trim((string)($ultimoPod['numero_guia'] ?? ''));
        $footerProv = trim((string)($ultimoPod['provider_name'] ?? ''));
    ?>
    <div class="card-footer bg-light border-top py-2 px-3 small text-muted d-flex flex-wrap justify-content-between align-items-center gap-1">
        <span>
            <?php if ($footerProv !== ''): ?>
                <strong><?= htmlspecialchars($footerProv, ENT_QUOTES, 'UTF-8') ?></strong>
            <?php endif; ?>
            <?php if ($footerEstatus !== ''): ?>
                <?= $footerProv !== '' ? ' · ' : '' ?><?= htmlspecialchars($footerEstatus, ENT_QUOTES, 'UTF-8') ?>
            <?php endif; ?>
        </span>
        <span>
            <?php if ($footerFecha !== ''): ?>
                <i class="bi bi-clock me-1"></i><?= htmlspecialchars($footerFecha, ENT_QUOTES, 'UTF-8') ?>
            <?php endif; ?>
            <?php if ($footerGuia !== ''): ?>
                <span class="ms-2 font-monospace"><?= htmlspecialchars($footerGuia, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
        </span>
    </div>
</div>

<?php if (!defined('POD_LIGHTBOX_MODAL_RENDERED')):
    define('POD_LIGHTBOX_MODAL_RENDERED', true);
?>
<!-- Modal Lightbox POD -->
<div class="modal fade" id="podLightboxModal" tabindex="-1" aria-labelledby="podLightboxTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #059669 0%, #047857 100%);">
                <h5 class="modal-title" id="podLightboxTitle">
                    <i class="bi bi-camera-fill me-2"></i><span>Prueba de Entrega (POD)</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body text-center p-3" id="podLightboxBody" style="background:#f8fafc;">
                <img id="podLightboxImg"
                     src=""
                     alt="Prueba de entrega"
                     class="img-fluid rounded border shadow-sm d-none"
                     style="max-height: 70vh; object-fit: contain; background: #ffffff;">
                <div id="podLightboxError" class="d-none py-5 text-muted">
                    <i class="bi bi-exclamation-circle fs-1 d-block mb-2 opacity-50"></i>
                    <p class="mb-2">No se pudo cargar la vista previa directamente en el navegador.</p>
                    <a id="podLightboxErrLink" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-primary">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Abrir imagen en nueva pestaña
                    </a>
                </div>
                <div id="podLightboxMeta" class="small text-muted mt-2"></div>
            </div>
            <div class="modal-footer bg-light justify-content-between">
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="podLightboxPrev">
                        <i class="bi bi-chevron-left"></i> Anterior
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="podLightboxNext">
                        Siguiente <i class="bi bi-chevron-right"></i>
                    </button>
                </div>
                <div class="d-flex gap-2">
                    <a id="podLightboxOpenBtn" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-primary">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Abrir imagen original
                    </a>
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    if (window.__podLightboxInitDone) return;
    window.__podLightboxInitDone = true;

    function attachThumbFallback(img) {
        if (!img || img.dataset.podFallbackBound) return;
        img.dataset.podFallbackBound = '1';
        img.addEventListener('error', function() {
            const fb = img.getAttribute('data-fallback') || '';
            if (fb && !img.dataset.podFallbackTried && img.src !== fb) {
                img.dataset.podFallbackTried = '1';
                img.src = fb;
                return;
            }
            img.classList.add('d-none');
            const errBox = img.parentElement ? img.parentElement.querySelector('.pod-thumb-error') : null;
            if (errBox) {
                errBox.classList.remove('d-none');
                errBox.classList.add('d-flex');
            }
        });
    }

    document.querySelectorAll('.pod-thumb-img').forEach(attachThumbFallback);

    let activeItems = [];
    let activePos   = 0;

    function renderModalItem(el) {
        const modalEl  = document.getElementById('podLightboxModal');
        const imgEl    = document.getElementById('podLightboxImg');
        const errEl    = document.getElementById('podLightboxError');
        const errLink  = document.getElementById('podLightboxErrLink');
        const titleEl  = document.querySelector('#podLightboxTitle span');
        const metaEl   = document.getElementById('podLightboxMeta');
        const openBtn  = document.getElementById('podLightboxOpenBtn');
        const prevBtn  = document.getElementById('podLightboxPrev');
        const nextBtn  = document.getElementById('podLightboxNext');

        if (!modalEl || !imgEl || !el) return;

        const src      = el.getAttribute('data-pod-src') || '';
        const fallback = el.getAttribute('data-pod-fallback') || src;
        const openUrl  = el.getAttribute('data-pod-open') || fallback || src;
        const title    = el.getAttribute('data-pod-title') || 'Prueba de Entrega (POD)';
        const meta     = el.getAttribute('data-pod-meta') || '';
        const type     = el.getAttribute('data-pod-type') || 'photo';

        if (titleEl) titleEl.textContent = title;
        if (metaEl)  metaEl.textContent  = meta;
        if (openBtn) openBtn.href        = openUrl;
        if (errLink) errLink.href        = openUrl;

        imgEl.style.background = (type === 'signature') ? '#ffffff' : '#f8fafc';
        imgEl.dataset.fallback = fallback;
        delete imgEl.dataset.triedFallback;

        imgEl.classList.remove('d-none');
        if (errEl) errEl.classList.add('d-none');

        imgEl.onerror = function() {
            const fb = imgEl.dataset.fallback || '';
            if (fb && !imgEl.dataset.triedFallback && imgEl.src !== fb) {
                imgEl.dataset.triedFallback = '1';
                imgEl.src = fb;
                return;
            }
            imgEl.classList.add('d-none');
            if (errEl) errEl.classList.remove('d-none');
        };
        imgEl.src = src;

        if (prevBtn && nextBtn) {
            const showNav = activeItems.length > 1;
            prevBtn.classList.toggle('d-none', !showNav);
            nextBtn.classList.toggle('d-none', !showNav);
            prevBtn.disabled = (activePos <= 0);
            nextBtn.disabled = (activePos >= activeItems.length - 1);
        }
    }

    function openLightboxFromTrigger(trigger) {
        const groupId = trigger.getAttribute('data-pod-group') || '';
        const triggers = Array.from(document.querySelectorAll('.pod-thumb-trigger[data-pod-group="' + groupId + '"]'));
        activeItems = triggers.length > 0 ? triggers : [trigger];

        const idxAttr = parseInt(trigger.getAttribute('data-pod-index') || '0', 10);
        const foundPos = activeItems.findIndex(item => parseInt(item.getAttribute('data-pod-index') || '-1', 10) === idxAttr);
        activePos = foundPos >= 0 ? foundPos : 0;

        renderModalItem(activeItems[activePos]);

        const modalEl = document.getElementById('podLightboxModal');
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    }

    document.addEventListener('click', function(e) {
        const trigger = e.target.closest('.pod-thumb-trigger, .pod-btn-zoom');
        if (!trigger) return;
        e.preventDefault();
        openLightboxFromTrigger(trigger);
    });

    document.addEventListener('keydown', function(e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const trigger = e.target.closest('.pod-thumb-trigger');
        if (!trigger) return;
        e.preventDefault();
        openLightboxFromTrigger(trigger);
    });

    const prevBtn = document.getElementById('podLightboxPrev');
    const nextBtn = document.getElementById('podLightboxNext');
    if (prevBtn) {
        prevBtn.addEventListener('click', function() {
            if (activePos > 0) {
                activePos--;
                renderModalItem(activeItems[activePos]);
            }
        });
    }
    if (nextBtn) {
        nextBtn.addEventListener('click', function() {
            if (activePos < activeItems.length - 1) {
                activePos++;
                renderModalItem(activeItems[activePos]);
            }
        });
    }
})();
</script>
<?php endif; ?>
