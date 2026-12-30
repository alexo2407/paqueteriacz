/**
 * helpdesk_widget.js — Widget contextual global de Soporte RutaEx-Latam.
 *
 * - Interceptor silencioso de últimos 10 errores JS / HTTP >= 400 (sin tokens/bodies).
 * - Drawer lateral accesible desde cualquier interfaz (Bootstrap o Materialize).
 * - Pegado de capturas con Ctrl+V y subida con preview usando FileReader (compatible con CSP).
 * - Captura automática bajo demanda usando html2canvas desde jsDelivr (permitido en CSP).
 */
(function () {
    'use strict';

    var cfg = window.RX_HELPDESK_CONFIG;
    if (!cfg || !document.getElementById('rxHdFab')) return;

    // ── Buffer circular de errores técnicos (máx. 10) ────────────────────────
    var MAX_ERRS = 10;
    var errBuffer = [];

    function sanitizeUrl(raw) {
        if (!raw) return '';
        try {
            var u = new URL(String(raw), window.location.origin);
            // Ocultar posibles tokens/contraseñas en query string
            ['token', 't', 'password', 'pwd', 'key', 'api_key', 'csrf_token'].forEach(function (k) {
                if (u.searchParams.has(k)) u.searchParams.set(k, '[OCULTO]');
            });
            return u.pathname + u.search;
        } catch (e) {
            return String(raw).slice(0, 200);
        }
    }

    function isHelpdeskUrl(url) {
        return String(url || '').indexOf('helpdesk/') !== -1;
    }

    function pushError(entry) {
        try {
            entry.ts = new Date().toISOString();
            errBuffer.push(entry);
            if (errBuffer.length > MAX_ERRS) {
                errBuffer.shift();
            }
            updateErrorIndicators();
        } catch (e) {}
    }

    function updateErrorIndicators() {
        var dot = document.getElementById('rxHdFabDot');
        var pill = document.getElementById('rxHdErrPill');
        if (errBuffer.length > 0) {
            if (dot) dot.classList.add('rx-hd-show');
            if (pill) {
                pill.textContent = errBuffer.length + (errBuffer.length === 1 ? ' error técnico detectado' : ' errores técnicos detectados');
                pill.classList.add('rx-hd-show');
            }
        }
    }

    window.addEventListener('error', function (ev) {
        if (!ev) return;
        pushError({
            tipo: 'js_error',
            mensaje: String(ev.message || 'Error JS').slice(0, 300),
            origen: ev.filename ? sanitizeUrl(ev.filename) : '',
            linea: ev.lineno || 0
        });
    });

    window.addEventListener('unhandledrejection', function (ev) {
        var reason = ev && ev.reason;
        var msg = reason && reason.message ? reason.message : String(reason || 'Promise rejection');
        pushError({
            tipo: 'promise_rejection',
            mensaje: String(msg).slice(0, 300)
        });
    });

    // Interceptar fetch (>= 400) sin alterar su comportamiento ni leer cuerpos
    if (window.fetch && !window.__rxHdFetchWrapped) {
        window.__rxHdFetchWrapped = true;
        var origFetch = window.fetch.bind(window);
        window.fetch = function (input, init) {
            var url = typeof input === 'string' ? input : (input && input.url ? input.url : '');
            var method = (init && init.method) || (input && input.method) || 'GET';
            return origFetch(input, init).then(function (resp) {
                if (resp && resp.status >= 400 && !isHelpdeskUrl(url)) {
                    pushError({
                        tipo: 'http_fetch',
                        status: resp.status,
                        metodo: String(method).toUpperCase(),
                        url: sanitizeUrl(url)
                    });
                }
                return resp;
            }).catch(function (err) {
                if (!isHelpdeskUrl(url)) {
                    pushError({
                        tipo: 'network_fetch',
                        metodo: String(method).toUpperCase(),
                        url: sanitizeUrl(url),
                        mensaje: String(err && err.message || err).slice(0, 200)
                    });
                }
                throw err;
            });
        };
    }

    // Interceptar XMLHttpRequest (>= 400)
    if (window.XMLHttpRequest && !window.__rxHdXhrWrapped) {
        window.__rxHdXhrWrapped = true;
        var origOpen = XMLHttpRequest.prototype.open;
        var origSend = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.open = function (method, url) {
            this.__rxHdMethod = method;
            this.__rxHdUrl = url;
            return origOpen.apply(this, arguments);
        };
        XMLHttpRequest.prototype.send = function () {
            var xhr = this;
            if (!isHelpdeskUrl(xhr.__rxHdUrl)) {
                xhr.addEventListener('loadend', function () {
                    if (xhr.status >= 400) {
                        pushError({
                            tipo: 'http_xhr',
                            status: xhr.status,
                            metodo: String(xhr.__rxHdMethod || 'GET').toUpperCase(),
                            url: sanitizeUrl(xhr.__rxHdUrl)
                        });
                    }
                });
            }
            return origSend.apply(this, arguments);
        };
    }

    // ── Referencias DOM ──────────────────────────────────────────────────────
    var fab = document.getElementById('rxHdFab');
    var backdrop = document.getElementById('rxHdBackdrop');
    var drawer = document.getElementById('rxHdDrawer');
    var closeBtn = document.getElementById('rxHdClose');
    var form = document.getElementById('rxHdForm');
    var footer = document.getElementById('rxHdFooter');
    var submitBtn = document.getElementById('rxHdSubmitBtn');
    var errorBox = document.getElementById('rxHdError');
    var successBox = document.getElementById('rxHdSuccess');
    var successCode = document.getElementById('rxHdSuccessCode');
    var successLink = document.getElementById('rxHdSuccessLink');
    var successClose = document.getElementById('rxHdSuccessClose');
    var tipoInput = document.getElementById('rxHdTipoInput');
    var prioInput = document.getElementById('rxHdPrioInput');
    var catInput = document.getElementById('rxHdCatInput');
    var capB64Input = document.getElementById('rxHdCapB64');
    var asuntoInput = document.getElementById('rxHdAsunto');
    var descInput = document.getElementById('rxHdDesc');
    var ordenInput = document.getElementById('rxHdOrden');
    var ordenList = document.getElementById('rxHdOrdenList');
    var btnCapture = document.getElementById('rxHdBtnCapture');
    var dropzone = document.getElementById('rxHdDropzone');
    var fileInput = document.getElementById('rxHdFileInput');
    var previews = document.getElementById('rxHdPreviews');

    var selectedFiles = [];
    var captureDataUrl = '';
    var MAX_FILES = 3;
    var MAX_BYTES = 5 * 1024 * 1024;

    function openDrawer() {
        drawer.classList.add('rx-hd-open');
        backdrop.classList.add('rx-hd-open');
        updateErrorIndicators();
        setTimeout(function () {
            if (asuntoInput && form.style.display !== 'none') asuntoInput.focus();
        }, 180);
    }

    function closeDrawer() {
        drawer.classList.remove('rx-hd-open');
        backdrop.classList.remove('rx-hd-open');
    }

    function resetFormView() {
        form.reset();
        form.style.display = '';
        footer.style.display = '';
        successBox.classList.remove('rx-hd-show');
        errorBox.classList.remove('rx-hd-show');
        selectedFiles = [];
        captureDataUrl = '';
        capB64Input.value = '';
        renderPreviews();
    }

    // Permitir abrir el drawer desde cualquier botón de la app (ej. "+ Reportar problema")
    window.rxHelpdeskOpen = function (preset) {
        resetFormView();
        if (preset && typeof preset === 'object') {
            if (preset.asunto) asuntoInput.value = preset.asunto;
            if (preset.descripcion) descInput.value = preset.descripcion;
            if (preset.orden) ordenInput.value = preset.orden;
            if (preset.prioridad) setPriority(preset.prioridad);
        }
        openDrawer();
    };

    fab.addEventListener('click', function () {
        if (successBox.classList.contains('rx-hd-show')) {
            resetFormView();
        }
        openDrawer();
    });
    closeBtn.addEventListener('click', closeDrawer);
    backdrop.addEventListener('click', closeDrawer);
    if (successClose) {
        successClose.addEventListener('click', function () {
            closeDrawer();
            setTimeout(resetFormView, 260);
        });
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && drawer.classList.contains('rx-hd-open')) {
            closeDrawer();
        }
    });

    function setPriority(prio) {
        prioInput.value = prio;
        document.querySelectorAll('#rxHdPrioGrid .rx-hd-prio-btn').forEach(function (b) {
            b.classList.toggle('rx-hd-active', b.dataset.prio === prio);
        });
    }

    // Chips rápidos (Paso 1)
    document.querySelectorAll('#rxHdChips .rx-hd-chip').forEach(function (chip) {
        chip.addEventListener('click', function () {
            document.querySelectorAll('#rxHdChips .rx-hd-chip').forEach(function (c) {
                c.classList.remove('rx-hd-active');
            });
            chip.classList.add('rx-hd-active');
            tipoInput.value = chip.dataset.tipo || 'bug_interfaz';
            var slug = chip.dataset.slug || '';
            if (slug && cfg.catBySlug && cfg.catBySlug[slug]) {
                catInput.value = cfg.catBySlug[slug];
            }
            if (chip.dataset.prio) {
                setPriority(chip.dataset.prio === 'baja' ? 'normal' : chip.dataset.prio);
            }
            if (!asuntoInput.value.trim() && chip.dataset.label) {
                asuntoInput.value = chip.dataset.label;
            }
        });
    });

    // Urgencia visual
    document.querySelectorAll('#rxHdPrioGrid .rx-hd-prio-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            setPriority(btn.dataset.prio || 'normal');
        });
    });

    // Autocompletar # de orden
    var ordenTimer = null;
    if (ordenInput && ordenList) {
        ordenInput.addEventListener('input', function () {
            clearTimeout(ordenTimer);
            var q = ordenInput.value.trim();
            if (q.length < 2) {
                ordenList.classList.remove('rx-hd-show');
                ordenList.innerHTML = '';
                return;
            }
            ordenTimer = setTimeout(function () {
                fetch(cfg.baseUrl + 'helpdesk/buscar_orden?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (!data || !data.success || !Array.isArray(data.items) || data.items.length === 0) {
                            ordenList.classList.remove('rx-hd-show');
                            return;
                        }
                        ordenList.innerHTML = '';
                        data.items.forEach(function (it) {
                            var div = document.createElement('div');
                            div.className = 'rx-hd-orden-opt';
                            div.textContent = '#' + (it.numero_orden || it.id) + (it.destinatario ? ' — ' + it.destinatario : '') + (it.nombre_estado ? ' (' + it.nombre_estado + ')' : '');
                            div.addEventListener('click', function () {
                                ordenInput.value = it.numero_orden || '';
                                ordenList.classList.remove('rx-hd-show');
                            });
                            ordenList.appendChild(div);
                        });
                        ordenList.classList.add('rx-hd-show');
                    })
                    .catch(function () {});
            }, 280);
        });
        document.addEventListener('click', function (e) {
            if (!ordenInput.contains(e.target) && !ordenList.contains(e.target)) {
                ordenList.classList.remove('rx-hd-show');
            }
        });
    }

    // ── Previews con FileReader (CSP-safe: NO blob:) ─────────────────────────
    function showError(msg) {
        errorBox.textContent = msg;
        errorBox.classList.add('rx-hd-show');
    }

    function clearError() {
        errorBox.textContent = '';
        errorBox.classList.remove('rx-hd-show');
    }

    function renderPreviews() {
        previews.innerHTML = '';

        if (captureDataUrl) {
            var cItem = document.createElement('div');
            cItem.className = 'rx-hd-prev-item';
            var cImg = document.createElement('img');
            cImg.src = captureDataUrl;
            cImg.alt = 'Captura de pantalla';
            var cRm = document.createElement('button');
            cRm.type = 'button';
            cRm.className = 'rx-hd-prev-rm';
            cRm.innerHTML = '&times;';
            cRm.title = 'Quitar captura';
            cRm.addEventListener('click', function () {
                captureDataUrl = '';
                capB64Input.value = '';
                renderPreviews();
            });
            cItem.appendChild(cImg);
            cItem.appendChild(cRm);
            previews.appendChild(cItem);
        }

        selectedFiles.forEach(function (file, idx) {
            var item = document.createElement('div');
            item.className = 'rx-hd-prev-item';

            if (file.type && file.type.indexOf('image/') === 0) {
                var img = document.createElement('img');
                var reader = new FileReader();
                reader.onload = function (ev) {
                    img.src = ev.target.result;
                };
                reader.readAsDataURL(file);
                item.appendChild(img);
            } else {
                var span = document.createElement('span');
                span.textContent = file.name.slice(0, 18);
                item.appendChild(span);
            }

            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'rx-hd-prev-rm';
            rm.innerHTML = '&times;';
            rm.title = 'Quitar archivo';
            rm.addEventListener('click', function () {
                selectedFiles.splice(idx, 1);
                renderPreviews();
            });
            item.appendChild(rm);
            previews.appendChild(item);
        });
    }

    function addFiles(fileList) {
        clearError();
        Array.prototype.slice.call(fileList || []).forEach(function (f) {
            if (selectedFiles.length >= MAX_FILES) {
                showError('Máximo ' + MAX_FILES + ' archivos adjuntos.');
                return;
            }
            if (f.size > MAX_BYTES) {
                showError('El archivo "' + f.name + '" supera los 5 MB.');
                return;
            }
            selectedFiles.push(f);
        });
        renderPreviews();
    }

    dropzone.addEventListener('click', function () { fileInput.click(); });
    fileInput.addEventListener('change', function () {
        addFiles(fileInput.files);
        fileInput.value = '';
    });
    dropzone.addEventListener('dragover', function (e) {
        e.preventDefault();
        dropzone.classList.add('rx-hd-drag');
    });
    dropzone.addEventListener('dragleave', function () {
        dropzone.classList.remove('rx-hd-drag');
    });
    dropzone.addEventListener('drop', function (e) {
        e.preventDefault();
        dropzone.classList.remove('rx-hd-drag');
        if (e.dataTransfer && e.dataTransfer.files) {
            addFiles(e.dataTransfer.files);
        }
    });

    // Pegar captura con Ctrl+V cuando el drawer esté abierto
    document.addEventListener('paste', function (e) {
        if (!drawer.classList.contains('rx-hd-open')) return;
        var items = e.clipboardData && e.clipboardData.items;
        if (!items) return;
        for (var i = 0; i < items.length; i++) {
            if (items[i].type && items[i].type.indexOf('image/') === 0) {
                var blob = items[i].getAsFile();
                if (blob) {
                    var ext = blob.type === 'image/jpeg' ? 'jpg' : 'png';
                    var pasted = new File([blob], 'captura_pegada_' + Date.now() + '.' + ext, { type: blob.type });
                    addFiles([pasted]);
                }
            }
        }
    });

    // ── Captura automática bajo demanda (html2canvas desde jsDelivr) ─────────
    function loadHtml2Canvas() {
        return new Promise(function (resolve, reject) {
            if (window.html2canvas) {
                resolve(window.html2canvas);
                return;
            }
            var s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js';
            s.crossOrigin = 'anonymous';
            s.onload = function () { resolve(window.html2canvas); };
            s.onerror = function () { reject(new Error('No se pudo cargar el capturador.')); };
            document.head.appendChild(s);
        });
    }

    if (btnCapture) {
        btnCapture.addEventListener('click', function () {
            clearError();
            var origText = btnCapture.textContent;
            btnCapture.disabled = true;
            btnCapture.textContent = 'Capturando pantalla...';

            loadHtml2Canvas()
                .then(function (h2c) {
                    // Ocultar temporalmente el widget para no salir en la foto
                    drawer.style.visibility = 'hidden';
                    backdrop.style.visibility = 'hidden';
                    fab.style.visibility = 'hidden';

                    return new Promise(function (resolve) {
                        setTimeout(resolve, 140);
                    }).then(function () {
                        return h2c(document.body, {
                            useCORS: true,
                            logging: false,
                            scale: Math.min(window.devicePixelRatio || 1, 1.5),
                            width: window.innerWidth,
                            height: window.innerHeight,
                            windowWidth: window.innerWidth,
                            windowHeight: window.innerHeight,
                            x: window.scrollX,
                            y: window.scrollY
                        });
                    });
                })
                .then(function (canvas) {
                    var dataUrl = canvas.toDataURL('image/jpeg', 0.78);
                    // Si excede 4.5MB aprox en base64, bajar calidad
                    if (dataUrl.length > 5800000) {
                        dataUrl = canvas.toDataURL('image/jpeg', 0.52);
                    }
                    captureDataUrl = dataUrl;
                    capB64Input.value = dataUrl;
                    renderPreviews();
                })
                .catch(function () {
                    showError('No se pudo capturar automáticamente. Puedes tomar captura manual y pegarla con Ctrl+V.');
                })
                .finally(function () {
                    drawer.style.visibility = '';
                    backdrop.style.visibility = '';
                    fab.style.visibility = '';
                    btnCapture.disabled = false;
                    btnCapture.textContent = origText;
                });
        });
    }

    // ── Envío del formulario sin salir de la pantalla ────────────────────────
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        clearError();

        var asunto = asuntoInput.value.trim();
        var desc = descInput.value.trim();
        if (asunto.length < 3) {
            showError('Escribe un resumen corto (mínimo 3 caracteres).');
            return;
        }
        if (desc.length < 5) {
            showError('Cuéntanos brevemente qué ocurrió (mínimo 5 caracteres).');
            return;
        }

        submitBtn.disabled = true;
        submitBtn.textContent = 'Enviando reporte...';

        var fd = new FormData(form);
        fd.append('url_origen', window.location.href);

        var ctx = {
            viewport: window.innerWidth + 'x' + window.innerHeight,
            pantalla: (window.screen ? window.screen.width + 'x' + window.screen.height : ''),
            ruta_completa: window.location.pathname + window.location.search,
            titulo_pagina: document.title || '',
            errores_recientes: errBuffer
        };
        fd.append('contexto_tecnico', JSON.stringify(ctx));

        selectedFiles.forEach(function (file) {
            fd.append('adjuntos[]', file, file.name);
        });

        fetch(cfg.baseUrl + 'helpdesk/crear', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': cfg.csrfToken },
            body: fd
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.success) {
                    showError((data && data.message) || 'No se pudo enviar el reporte.');
                    return;
                }
                form.style.display = 'none';
                footer.style.display = 'none';
                successCode.textContent = data.codigo || ('#' + data.id);
                successLink.href = data.url || (cfg.baseUrl + 'helpdesk');
                successBox.classList.add('rx-hd-show');
            })
            .catch(function () {
                showError('Error de conexión al enviar el reporte. Verifica tu internet e intenta nuevamente.');
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Enviar reporte a Soporte';
            });
    });
})();
