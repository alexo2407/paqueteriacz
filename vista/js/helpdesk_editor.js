/**
 * helpdesk_editor.js — Editor de texto enriquecido ligero para Helpdesk RutaEx-Latam.
 *
 * - Cero dependencias externas, compatible con CSP, Bootstrap 5 y Materialize.
 * - Prefijo CSS aislado (.rx-ed-*) inyectado una sola vez.
 * - Al pegar imágenes llama a onImagePaste(file) en lugar de incrustar base64 en el HTML.
 * - Al pegar texto/HTML externo inserta texto plano limpio preservando saltos de línea.
 */
(function () {
    'use strict';

    if (window.RxHelpdeskEditor) return;

    function injectStyles() {
        if (document.getElementById('rxHdEditorStyles')) return;
        var css = '' +
            '.rx-ed-wrap{border:1.5px solid #cbd5e1;border-radius:9px;background:#fff;overflow:hidden;margin-bottom:8px;transition:border-color .15s,box-shadow .15s;font-family:inherit;}' +
            '.rx-ed-wrap:focus-within{border-color:#0B4EA2;box-shadow:0 0 0 3px rgba(11,78,162,0.14);}' +
            '.rx-ed-toolbar{display:flex;flex-wrap:wrap;align-items:center;gap:2px;padding:5px 7px;background:#f8fafc;border-bottom:1px solid #e2e8f0;}' +
            '.rx-ed-btn{border:1px solid transparent;background:transparent;color:#334155;border-radius:6px;min-width:28px;height:27px;padding:0 6px;font-size:12.5px;font-weight:700;line-height:1;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;transition:background .12s,color .12s,border-color .12s;}' +
            '.rx-ed-btn:hover{background:#e2e8f0;color:#061C4C;}' +
            '.rx-ed-btn:active{background:#dbeafe;color:#0B4EA2;border-color:#93c5fd;}' +
            '.rx-ed-sep{width:1px;height:18px;background:#cbd5e1;margin:0 4px;}' +
            '.rx-ed-area{padding:9px 12px;font-size:13.5px;line-height:1.52;color:#0f172a;outline:none;overflow-y:auto;max-height:260px;word-break:break-word;}' +
            '.rx-ed-area:empty::before{content:attr(data-placeholder);color:#94a3b8;pointer-events:none;display:block;}' +
            '.rx-ed-area p{margin:0 0 6px;}' +
            '.rx-ed-area p:last-child{margin-bottom:0;}' +
            '.rx-ed-area ul,.rx-ed-area ol{margin:4px 0 8px 20px;padding:0;}' +
            '.rx-ed-area blockquote{border-left:3px solid #0B4EA2;background:#f1f5f9;margin:6px 0;padding:5px 10px;border-radius:0 6px 6px 0;color:#334155;}' +
            '.rx-ed-area code{background:#f1f5f9;color:#be123c;padding:1px 5px;border-radius:4px;font-family:Consolas,Menlo,monospace;font-size:12px;}' +
            '.rx-ed-area pre{background:#0f172a;color:#e2e8f0;padding:8px 10px;border-radius:7px;font-family:Consolas,Menlo,monospace;font-size:12px;overflow-x:auto;margin:6px 0;}' +
            '.rx-ed-area a{color:#0B4EA2;text-decoration:underline;}' +
            '.rx-ed-hint{padding:3px 10px;background:#f8fafc;border-top:1px solid #f1f5f9;font-size:10.5px;color:#64748b;display:flex;justify-content:space-between;gap:8px;}';
        var style = document.createElement('style');
        style.id = 'rxHdEditorStyles';
        style.textContent = css;
        document.head.appendChild(style);
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function sanitizeClientHtml(html) {
        var raw = String(html || '').replace(/&nbsp;|\u00a0/gi, ' ').trim();
        if (!raw) return '';
        var plainCheck = raw
            .replace(/<br\s*\/?>/gi, '')
            .replace(/<[^>]*>/g, '')
            .trim();
        if (!plainCheck) return '';
        return raw;
    }

    function wrapSelectionWithTag(area, tagName) {
        var sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) return;
        var range = sel.getRangeAt(0);
        if (!area.contains(range.commonAncestorContainer)) return;

        var selectedText = sel.toString();
        if (tagName === 'code' && selectedText.indexOf('\n') !== -1) {
            var pre = document.createElement('pre');
            pre.textContent = selectedText;
            range.deleteContents();
            range.insertNode(pre);
            sel.removeAllRanges();
            return;
        }
        var el = document.createElement(tagName);
        if (selectedText) {
            el.textContent = selectedText;
            range.deleteContents();
            range.insertNode(el);
            // Colocar cursor después
            var after = document.createRange();
            after.setStartAfter(el);
            after.collapse(true);
            sel.removeAllRanges();
            sel.addRange(after);
        } else {
            el.textContent = tagName === 'code' ? 'codigo' : 'texto';
            range.insertNode(el);
            var inside = document.createRange();
            inside.selectNodeContents(el);
            sel.removeAllRanges();
            sel.addRange(inside);
        }
    }

    function create(options) {
        injectStyles();
        options = options || {};
        var textarea = options.targetTextarea;
        if (!textarea) return null;

        // Evitar doble inicialización sobre el mismo textarea
        if (textarea.__rxHdEditorInstance) {
            return textarea.__rxHdEditorInstance;
        }

        var placeholder = options.placeholder || textarea.getAttribute('placeholder') || 'Escribe tu mensaje...';
        var minHeight = options.minHeight || '100px';
        var onImagePaste = typeof options.onImagePaste === 'function' ? options.onImagePaste : null;
        var onChange = typeof options.onChange === 'function' ? options.onChange : null;

        // Ocultar textarea y quitar required nativo para evitar errores de focus invisible
        textarea.style.display = 'none';
        textarea.removeAttribute('required');

        var wrap = document.createElement('div');
        wrap.className = 'rx-ed-wrap';

        var toolbar = document.createElement('div');
        toolbar.className = 'rx-ed-toolbar';

        var area = document.createElement('div');
        area.className = 'rx-ed-area';
        area.contentEditable = 'true';
        area.setAttribute('role', 'textbox');
        area.setAttribute('aria-multiline', 'true');
        area.setAttribute('data-placeholder', placeholder);
        area.style.minHeight = minHeight;

        var hint = document.createElement('div');
        hint.className = 'rx-ed-hint';
        hint.innerHTML = '<span>Formato: negrita, listas, citas o código</span><span>Pega capturas con Ctrl+V</span>';

        var buttons = [
            { label: 'B', title: 'Negrita (Ctrl+B)', cmd: 'bold', style: 'font-weight:900;' },
            { label: 'I', title: 'Cursiva (Ctrl+I)', cmd: 'italic', style: 'font-style:italic;' },
            { label: 'U', title: 'Subrayado (Ctrl+U)', cmd: 'underline', style: 'text-decoration:underline;' },
            { label: 'S', title: 'Tachado', cmd: 'strikeThrough', style: 'text-decoration:line-through;' },
            { sep: true },
            { label: '• List', title: 'Lista con viñetas', cmd: 'insertUnorderedList' },
            { label: '1. List', title: 'Lista numerada', cmd: 'insertOrderedList' },
            { sep: true },
            { label: '❝', title: 'Citar error / mensaje', action: 'quote' },
            { label: '</>', title: 'Código / ruta / error técnico', action: 'code' },
            { label: '🔗', title: 'Insertar enlace', action: 'link' },
            { sep: true },
            { label: '✕', title: 'Limpiar formato', cmd: 'removeFormat' }
        ];

        buttons.forEach(function (b) {
            if (b.sep) {
                var sep = document.createElement('span');
                sep.className = 'rx-ed-sep';
                toolbar.appendChild(sep);
                return;
            }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'rx-ed-btn';
            btn.title = b.title;
            btn.textContent = b.label;
            if (b.style) btn.style.cssText += b.style;

            // Evitar perder la selección del editor al hacer clic en toolbar
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                area.focus();
                if (b.cmd) {
                    try { document.execCommand(b.cmd, false, null); } catch (e) {}
                } else if (b.action === 'quote') {
                    try {
                        var fmt = document.queryCommandValue('formatBlock');
                        if (String(fmt).toLowerCase().indexOf('blockquote') !== -1) {
                            document.execCommand('formatBlock', false, 'p');
                        } else {
                            document.execCommand('formatBlock', false, 'blockquote');
                        }
                    } catch (e) {}
                } else if (b.action === 'code') {
                    wrapSelectionWithTag(area, 'code');
                } else if (b.action === 'link') {
                    var url = window.prompt('Pega el enlace (https://...):', 'https://');
                    if (url && /^https?:\/\//i.test(url.trim())) {
                        try {
                            var sel = window.getSelection();
                            if (sel && sel.toString().trim()) {
                                document.execCommand('createLink', false, url.trim());
                            } else {
                                var a = document.createElement('a');
                                a.href = url.trim();
                                a.target = '_blank';
                                a.rel = 'noopener noreferrer';
                                a.textContent = url.trim();
                                if (sel && sel.rangeCount > 0) {
                                    var r = sel.getRangeAt(0);
                                    r.insertNode(a);
                                    r.setStartAfter(a);
                                    r.collapse(true);
                                    sel.removeAllRanges();
                                    sel.addRange(r);
                                }
                            }
                        } catch (e) {}
                    }
                }
                syncToTextarea();
            });
            toolbar.appendChild(btn);
        });

        wrap.appendChild(toolbar);
        wrap.appendChild(area);
        wrap.appendChild(hint);

        textarea.parentNode.insertBefore(wrap, textarea.nextSibling);

        function syncToTextarea() {
            var html = sanitizeClientHtml(area.innerHTML);
            textarea.value = html;
            if (onChange) onChange(html);
        }

        // Contenido inicial si el textarea ya tenía texto
        if (textarea.value && textarea.value.trim() !== '') {
            area.innerHTML = escapeHtml(textarea.value).replace(/\n/g, '<br>');
        }

        area.addEventListener('input', syncToTextarea);
        area.addEventListener('blur', syncToTextarea);

        // Pegado inteligente: imágenes van a adjuntos, texto se inserta limpio sin basura HTML
        area.addEventListener('paste', function (e) {
            var cb = e.clipboardData || window.clipboardData;
            if (!cb) return;

            var items = cb.items;
            if (items && onImagePaste) {
                var handledImg = false;
                for (var i = 0; i < items.length; i++) {
                    if (items[i].type && items[i].type.indexOf('image/') === 0) {
                        var blob = items[i].getAsFile();
                        if (blob) {
                            e.preventDefault();
                            var ext = blob.type === 'image/jpeg' ? 'jpg' : 'png';
                            var file = new File([blob], 'captura_' + Date.now() + '.' + ext, { type: blob.type });
                            onImagePaste(file);
                            handledImg = true;
                        }
                    }
                }
                if (handledImg) return;
            }

            // Pegar texto plano limpio para evitar estilos/scripts de Word/Excel
            var plain = cb.getData('text/plain');
            if (typeof plain === 'string') {
                e.preventDefault();
                try {
                    document.execCommand('insertText', false, plain);
                } catch (err) {
                    var htmlSafe = escapeHtml(plain).replace(/\r\n|\r|\n/g, '<br>');
                    document.execCommand('insertHTML', false, htmlSafe);
                }
                syncToTextarea();
            }
        });

        var instance = {
            element: wrap,
            editorArea: area,
            getHtml: function () {
                syncToTextarea();
                return textarea.value;
            },
            getPlainText: function () {
                return String(area.innerText || area.textContent || '').replace(/\u00a0/g, ' ').trim();
            },
            setHtml: function (html) {
                area.innerHTML = html || '';
                syncToTextarea();
            },
            appendText: function (text) {
                var clean = escapeHtml(text).replace(/\n/g, '<br>');
                var current = sanitizeClientHtml(area.innerHTML);
                area.innerHTML = current ? (current + '<p><br></p><p>' + clean + '</p>') : ('<p>' + clean + '</p>');
                syncToTextarea();
                instance.focus();
            },
            clear: function () {
                area.innerHTML = '';
                textarea.value = '';
                if (onChange) onChange('');
            },
            focus: function () {
                area.focus();
                try {
                    var range = document.createRange();
                    range.selectNodeContents(area);
                    range.collapse(false);
                    var sel = window.getSelection();
                    sel.removeAllRanges();
                    sel.addRange(range);
                } catch (e) {}
            }
        };

        textarea.__rxHdEditorInstance = instance;
        return instance;
    }

    window.RxHelpdeskEditor = { create: create };
})();
