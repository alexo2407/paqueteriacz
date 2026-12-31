<?php
include("vista/includes/header.php");

require_once __DIR__ . '/../../../utils/permissions.php';
require_once __DIR__ . '/../../../utils/csrf.php';
require_once __DIR__ . '/../../../modelo/helpdesk.php';

$hdUserId  = (int)(getCurrentUserId() ?? 0);
$esSoporte = canManageHelpdesk();
$ticketId  = isset($parametros[0]) ? (int)$parametros[0] : 0;
$csrfToken = csrf_token();

if (!HelpdeskModel::isInstalled() || $ticketId <= 0) {
    echo '<div class="container py-5 text-center"><h4>Ticket no encontrado</h4><a href="' . RUTA_URL . 'helpdesk" class="btn btn-primary mt-2">Volver a Mesa de Ayuda</a></div>';
    include("vista/includes/footer.php");
    return;
}

$ticket = HelpdeskModel::obtenerTicketPorId($ticketId);
if (!$ticket || !canViewHelpdeskTicket($ticket)) {
    set_flash('error', 'No tienes permiso para ver este ticket.');
    echo '<script>window.location.href = ' . json_encode(RUTA_URL . 'helpdesk') . ';</script>';
    include("vista/includes/footer.php");
    return;
}

// Marcar leído para el rol actual
HelpdeskModel::marcarTicketLeido($ticketId, $esSoporte);

$mensajes = HelpdeskModel::obtenerMensajes($ticketId, $esSoporte);
$todosAdj = HelpdeskModel::obtenerAdjuntosTicket($ticketId);
$adjPorMsg = ['inicial' => []];
foreach ($todosAdj as $adj) {
    $k = $adj['id_mensaje'] !== null ? (string)$adj['id_mensaje'] : 'inicial';
    $adjPorMsg[$k][] = $adj;
}

$estadosCfg = HelpdeskModel::getEstadosConfig();
$priorCfg   = HelpdeskModel::getPrioridadesConfig();
$tiposCfg   = HelpdeskModel::getTiposProblemaConfig();
$stActual   = $estadosCfg[$ticket['estado']] ?? ['label' => $ticket['estado'], 'badge' => 'bg-secondary', 'icon' => 'bi-circle'];
$prActual   = $priorCfg[$ticket['prioridad']] ?? ['label' => $ticket['prioridad'], 'badge' => 'bg-light text-dark'];

$esCreador  = ((int)$ticket['id_usuario_creador'] === $hdUserId);
$agentes    = $esSoporte ? HelpdeskModel::obtenerAgentesSoporte() : [];
$categorias = $esSoporte ? HelpdeskModel::obtenerCategorias() : [];
$macros     = $esSoporte ? HelpdeskModel::getMacrosSoporte() : [];

$ctxArr     = $ticket['contexto_tecnico_arr'] ?? [];
$ctxCli     = $ctxArr['cliente'] ?? [];
$ctxSrv     = $ctxArr['servidor'] ?? [];
$erroresCap = is_array($ctxCli['errores_recientes'] ?? null) ? $ctxCli['errores_recientes'] : [];

// SLA simple
$slaStatus = null;
if (!empty($ticket['sla_respuesta_limite'])) {
    $limTs = strtotime($ticket['sla_respuesta_limite']);
    if (!empty($ticket['primera_respuesta_at'])) {
        $respTs = strtotime($ticket['primera_respuesta_at']);
        $slaStatus = $respTs <= $limTs
            ? ['cls' => 'success', 'txt' => '1ª respuesta dentro de SLA']
            : ['cls' => 'danger',  'txt' => '1ª respuesta fuera de SLA'];
    } elseif (!in_array($ticket['estado'], ['resuelto', 'cerrado', 'esperando_usuario'], true)) {
        $diffMin = (int)round(($limTs - time()) / 60);
        $slaStatus = $diffMin >= 0
            ? ['cls' => ($diffMin <= 20 ? 'warning' : 'info'), 'txt' => "SLA 1ª resp.: quedan {$diffMin} min"]
            : ['cls' => 'danger', 'txt' => 'SLA 1ª resp. vencido (' . abs($diffMin) . ' min)'];
    }
}

function hdRenderAdjuntos(array $lista): void {
    if (empty($lista)) return;
    echo '<div class="d-flex flex-wrap gap-2 mt-2">';
    foreach ($lista as $ad) {
        $url = RUTA_URL . 'helpdesk/adjunto/' . (int)$ad['id'];
        $name = htmlspecialchars($ad['nombre_original'], ENT_QUOTES, 'UTF-8');
        $esImg = str_starts_with((string)$ad['mime_type'], 'image/');
        if ($esImg) {
            echo '<a href="' . $url . '" class="hd-thumb-link" data-img-src="' . $url . '" data-img-title="' . $name . '" title="' . $name . '">';
            echo '<img src="' . $url . '" alt="' . $name . '" class="hd-thumb-img">';
            if (!empty($ad['es_captura_auto'])) {
                echo '<span class="hd-thumb-tag">Auto</span>';
            }
            echo '</a>';
        } else {
            echo '<a href="' . $url . '" target="_blank" class="btn btn-sm btn-outline-secondary py-1 px-2">';
            echo '<i class="bi bi-file-earmark-arrow-down me-1"></i>' . $name . '</a>';
        }
    }
    echo '</div>';
}
?>

<style>
.hd-ver-card {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    box-shadow: 0 3px 14px rgba(15, 23, 42, 0.05);
    overflow: hidden;
}
.hd-msg-bubble {
    border-radius: 12px;
    padding: 13px 16px;
    margin-bottom: 12px;
    border: 1px solid #e2e8f0;
    background: #fff;
}
.hd-msg-soporte {
    background: #f0f6ff;
    border-color: #bfdbfe;
    border-left: 4px solid #0B4EA2;
}
.hd-msg-usuario {
    background: #ffffff;
    border-left: 4px solid #64748b;
}
.hd-msg-interno {
    background: #fef9c3;
    border-color: #fde047;
    border-left: 4px solid #ca8a04;
}
.hd-msg-sistema {
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    font-size: .8rem;
    color: #475569;
    padding: 7px 12px;
    text-align: center;
}
.hd-thumb-link {
    position: relative;
    display: inline-block;
    width: 112px;
    height: 82px;
    border-radius: 8px;
    overflow: hidden;
    border: 1.5px solid #cbd5e1;
    background: #f1f5f9;
    transition: transform .15s, border-color .15s;
}
.hd-thumb-link:hover { transform: scale(1.03); border-color: #0B4EA2; }
.hd-thumb-img { width: 100%; height: 100%; object-fit: cover; }
.hd-thumb-tag {
    position: absolute;
    bottom: 3px;
    left: 3px;
    background: rgba(6, 28, 76, 0.85);
    color: #fff;
    font-size: .62rem;
    font-weight: 700;
    padding: 1px 5px;
    border-radius: 4px;
}
.hd-star-btn {
    background: none;
    border: none;
    font-size: 1.7rem;
    color: #cbd5e1;
    cursor: pointer;
    padding: 0 3px;
    transition: transform .12s, color .12s;
}
.hd-star-btn.active, .hd-star-btn:hover { color: #FF8A00; transform: scale(1.12); }
.hd-reply-mode-btn.active[data-mode="publico"] { background: #0B4EA2; color: #fff; border-color: #0B4EA2; }
.hd-reply-mode-btn.active[data-mode="interno"] { background: #ca8a04; color: #fff; border-color: #ca8a04; }
.hd-ctx-kv { font-size: .82rem; border-bottom: 1px solid #f1f5f9; padding: 6px 0; display: flex; justify-content: space-between; gap: 10px; }
.hd-ctx-kv:last-child { border-bottom: none; }
.hd-rich-content { font-size: .92rem; line-height: 1.56; color: #1e293b; word-break: break-word; }
.hd-rich-content p { margin: 0 0 .5rem; }
.hd-rich-content p:last-child { margin-bottom: 0; }
.hd-rich-content ul, .hd-rich-content ol { margin: .35rem 0 .6rem 1.35rem; padding: 0; }
.hd-rich-content blockquote {
    border-left: 3px solid #0B4EA2;
    background: #f1f5f9;
    padding: .45rem .75rem;
    border-radius: 0 7px 7px 0;
    margin: .5rem 0;
    color: #334155;
}
.hd-rich-content code {
    background: #f1f5f9;
    color: #be123c;
    padding: 1px 5px;
    border-radius: 4px;
    font-family: Consolas, Menlo, monospace;
    font-size: .82rem;
}
.hd-rich-content pre {
    background: #0f172a;
    color: #e2e8f0;
    padding: .65rem .8rem;
    border-radius: 8px;
    font-family: Consolas, Menlo, monospace;
    font-size: .8rem;
    overflow-x: auto;
    margin: .5rem 0;
}
.hd-rich-content a { color: #0B4EA2; text-decoration: underline; }
</style>

<div class="container-fluid py-3">
    <div class="mb-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
        <a href="<?= RUTA_URL ?>helpdesk" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Volver a <?= $esSoporte ? 'Mesa de Ayuda' : 'Mis Tickets' ?>
        </a>
        <div class="d-flex align-items-center gap-2">
            <span class="badge <?= $stActual['badge'] ?> fs-6 px-3 py-2">
                <i class="bi <?= $stActual['icon'] ?> me-1"></i><?= htmlspecialchars($stActual['label']) ?>
            </span>
            <span class="badge <?= $prActual['badge'] ?> fs-6 px-3 py-2"><?= htmlspecialchars($prActual['label']) ?></span>
        </div>
    </div>

    <div class="row g-3">
        <!-- ═══════ COLUMNA IZQUIERDA: CONVERSACIÓN ═══════ -->
        <div class="col-12 col-lg-8">
            <!-- Encabezado y descripción inicial -->
            <div class="hd-ver-card mb-3">
                <div class="p-3 p-md-4 border-bottom" style="background:linear-gradient(135deg,#f8fafc,#eef4ff);">
                    <div class="small fw-bold text-primary mb-1"><?= htmlspecialchars($ticket['codigo']) ?> · <?= htmlspecialchars($ticket['categoria_nombre'] ?? ($tiposCfg[$ticket['tipo_problema']]['label'] ?? '')) ?></div>
                    <h4 class="fw-bold mb-2" style="color:#061C4C;"><?= htmlspecialchars($ticket['asunto']) ?></h4>
                    <div class="d-flex flex-wrap align-items-center gap-3 small text-muted">
                        <span><i class="bi bi-person-circle me-1"></i><strong><?= htmlspecialchars($ticket['creador_nombre'] ?? ('Usuario #' . $ticket['id_usuario_creador'])) ?></strong> (<?= htmlspecialchars($ticket['rol_creador'] ?? 'Usuario') ?>)</span>
                        <span><i class="bi bi-clock me-1"></i><?= function_exists('humanizeDate') ? htmlspecialchars(humanizeDate($ticket['created_at'])) : htmlspecialchars($ticket['created_at']) ?></span>
                    </div>
                </div>
                <div class="p-3 p-md-4">
                    <div class="hd-rich-content"><?= HelpdeskModel::renderMensajeHtml((string)$ticket['descripcion']) ?></div>
                    <?php hdRenderAdjuntos($adjPorMsg['inicial'] ?? []); ?>
                </div>
            </div>

            <!-- Banner de calificación / confirmación (cuando está resuelto) -->
            <?php if ($esCreador && $ticket['estado'] === 'resuelto'): ?>
            <div class="hd-ver-card mb-3 border-success" style="border-width:2px;">
                <div class="p-3 p-md-4 bg-success bg-opacity-10">
                    <h5 class="fw-bold text-success mb-1"><i class="bi bi-check-circle-fill me-2"></i>¿Quedó resuelto tu problema?</h5>
                    <p class="small text-muted mb-3">Califica la atención para cerrar el ticket, o reábrelo si todavía persiste el error.</p>
                    <form id="hdFormCalificar">
                        <div class="mb-2" id="hdStars">
                            <?php for ($s = 1; $s <= 5; $s++): ?>
                            <button type="button" class="hd-star-btn" data-val="<?= $s ?>" aria-label="<?= $s ?> estrellas">★</button>
                            <?php endfor; ?>
                            <input type="hidden" id="hdCalVal" value="0">
                        </div>
                        <div class="mb-2">
                            <input type="text" id="hdCalCom" class="form-control form-control-sm" maxlength="500" placeholder="Comentario opcional sobre la solución...">
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-success btn-sm fw-bold px-3">Confirmar y cerrar ticket</button>
                            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="collapse" data-bs-target="#hdReabrirBox">
                                No se resolvió, reabrir
                            </button>
                        </div>
                    </form>
                    <div class="collapse mt-3" id="hdReabrirBox">
                        <div class="input-group input-group-sm">
                            <input type="text" id="hdReabrirMotivo" class="form-control" placeholder="Cuéntanos qué sigue fallando...">
                            <button type="button" id="hdBtnReabrir" class="btn btn-danger fw-semibold">Reabrir ticket</button>
                        </div>
                    </div>
                </div>
            </div>
            <?php elseif (!empty($ticket['calificacion'])): ?>
            <div class="alert alert-success d-flex align-items-center justify-content-between py-2 px-3 mb-3">
                <span>
                    <strong>Atención calificada:</strong>
                    <span class="text-warning fs-6 ms-1"><?= str_repeat('★', (int)$ticket['calificacion']) . str_repeat('☆', 5 - (int)$ticket['calificacion']) ?></span>
                    <?php if (!empty($ticket['comentario_calificacion'])): ?>
                    <span class="small ms-2 text-dark">"<?= htmlspecialchars($ticket['comentario_calificacion']) ?>"</span>
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>

            <!-- Hilo de mensajes -->
            <div class="mb-3">
                <?php if (empty($mensajes)): ?>
                <div class="text-center text-muted small py-3 bg-white rounded-3 border">
                    Aún no hay respuestas en este ticket. <?= $esSoporte ? 'Sé el primero en responder.' : 'Nuestro equipo revisará tu caso pronto.' ?>
                </div>
                <?php endif; ?>

                <?php foreach ($mensajes as $m):
                    if (!empty($m['es_sistema'])) {
                        echo '<div class="hd-msg-bubble hd-msg-sistema"><i class="bi bi-info-circle me-1"></i>'
                            . htmlspecialchars($m['mensaje'])
                            . ' <span class="opacity-75">· ' . htmlspecialchars(function_exists('humanizeDate') ? humanizeDate($m['created_at']) : $m['created_at']) . '</span></div>';
                        continue;
                    }
                    $esInterno = !empty($m['es_nota_interna']);
                    $esAutorCreador = ((int)$m['id_usuario'] === (int)$ticket['id_usuario_creador']);
                    $cls = $esInterno ? 'hd-msg-interno' : ($esAutorCreador ? 'hd-msg-usuario' : 'hd-msg-soporte');
                ?>
                <div class="hd-msg-bubble <?= $cls ?>">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <div class="d-flex align-items-center gap-2">
                            <strong class="small" style="color:#061C4C;"><?= htmlspecialchars($m['autor_nombre'] ?? 'Sistema') ?></strong>
                            <?php if ($esInterno): ?>
                            <span class="badge bg-warning text-dark"><i class="bi bi-lock-fill me-1"></i>Nota interna (solo Soporte/Admin)</span>
                            <?php elseif (!$esAutorCreador): ?>
                            <span class="badge bg-primary" style="background:#0B4EA2!important;">Soporte</span>
                            <?php else: ?>
                            <span class="badge bg-secondary bg-opacity-25 text-dark">Reportante</span>
                            <?php endif; ?>
                        </div>
                        <small class="text-muted"><?= function_exists('humanizeDate') ? htmlspecialchars(humanizeDate($m['created_at'])) : htmlspecialchars($m['created_at']) ?></small>
                    </div>
                    <div class="hd-rich-content"><?= HelpdeskModel::renderMensajeHtml((string)$m['mensaje']) ?></div>
                    <?php hdRenderAdjuntos($adjPorMsg[(string)$m['id']] ?? []); ?>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Caja de respuesta -->
            <?php if ($ticket['estado'] !== 'cerrado' || $esSoporte): ?>
            <div class="hd-ver-card">
                <div class="p-3">
                    <form id="hdFormResponder">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="id_ticket" value="<?= (int)$ticket['id'] ?>">
                        <input type="hidden" name="es_nota_interna" id="hdEsInterno" value="0">

                        <?php if ($esSoporte): ?>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" class="btn btn-outline-primary hd-reply-mode-btn active" data-mode="publico">
                                    <i class="bi bi-reply-fill me-1"></i> Respuesta al usuario
                                </button>
                                <button type="button" class="btn btn-outline-warning hd-reply-mode-btn" data-mode="interno">
                                    <i class="bi bi-lock-fill me-1"></i> Nota interna
                                </button>
                            </div>
                            <select id="hdMacroSelect" class="form-select form-select-sm" style="max-width:240px;">
                                <option value="">⚡ Respuestas rápidas...</option>
                                <?php foreach ($macros as $idx => $mac): ?>
                                <option value="<?= $idx ?>"><?= htmlspecialchars($mac['titulo']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <textarea name="mensaje" id="hdReplyText" rows="3" class="form-control mb-2" required
                                  placeholder="Escribe tu respuesta... (también puedes pegar capturas con Ctrl+V)"></textarea>

                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <label class="btn btn-sm btn-outline-secondary mb-0" style="cursor:pointer;">
                                    <i class="bi bi-paperclip me-1"></i> Adjuntar archivo
                                    <input type="file" id="hdReplyFiles" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.csv,.txt" style="display:none">
                                </label>
                                <span id="hdReplyFileInfo" class="small text-muted"></span>
                            </div>
                            <button type="submit" id="hdReplySubmit" class="btn btn-sm fw-bold text-white px-4 py-2" style="background:#0B4EA2;border:none;">
                                <i class="bi bi-send-fill me-1"></i> Enviar respuesta
                            </button>
                        </div>
                        <div id="hdReplyPreviews" class="d-flex flex-wrap gap-2 mt-2"></div>
                    </form>
                </div>
            </div>
            <?php else: ?>
            <div class="hd-ver-card p-3 text-center bg-light">
                <span class="text-muted small me-2">Este ticket está cerrado. ¿Volvió a ocurrir el mismo problema?</span>
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#hdReabrirClosed">Reabrir ticket</button>
                <div class="collapse mt-2 text-start" id="hdReabrirClosed">
                    <div class="input-group input-group-sm">
                        <input type="text" id="hdReabrirMotivo" class="form-control" placeholder="Explica brevemente el motivo...">
                        <button type="button" id="hdBtnReabrir" class="btn btn-danger">Reabrir</button>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- ═══════ COLUMNA DERECHA: CONTEXTO Y GESTIÓN ═══════ -->
        <div class="col-12 col-lg-4">
            <!-- Ficha de Interfaz -->
            <div class="hd-ver-card mb-3">
                <div class="px-3 py-2 border-bottom fw-bold small" style="background:#061C4C;color:#fff;">
                    <i class="bi bi-window me-1"></i> Dónde ocurrió el error
                </div>
                <div class="p-3">
                    <div class="fw-bold mb-1" style="color:#061C4C;font-size:.98rem;">
                        <?= htmlspecialchars($ticket['interfaz_nombre'] ?: $ticket['interfaz']) ?>
                    </div>
                    <div class="small text-muted mb-2">
                        Módulo: <strong><?= htmlspecialchars(HelpdeskModel::resolverNombreModulo($ticket['modulo'])) ?></strong><br>
                        Ruta: <code><?= htmlspecialchars($ticket['interfaz']) ?></code>
                    </div>

                    <?php if (!empty($ticket['pedido_vinculado'])):
                        $pv = $ticket['pedido_vinculado'];
                        $pedidoUrl = RUTA_URL . ($esSoporte ? 'pedidos/ver/' : 'logistica/ver/') . (int)$pv['id'];
                    ?>
                    <div class="p-2 rounded-3 mb-2" style="background:#eef4ff;border:1px solid #bfdbfe;">
                        <div class="small fw-bold text-primary">Pedido vinculado #<?= htmlspecialchars($pv['numero_orden']) ?></div>
                        <div class="small text-muted"><?= htmlspecialchars($pv['destinatario'] ?? '') ?> · <?= htmlspecialchars($pv['nombre_estado'] ?? '') ?></div>
                        <a href="<?= $pedidoUrl ?>" class="btn btn-sm btn-outline-primary py-0 px-2 mt-1" style="font-size:.75rem">Abrir pedido &rarr;</a>
                    </div>
                    <?php elseif (!empty($ticket['numero_orden_ref'])): ?>
                    <div class="p-2 rounded-3 bg-light border mb-2 small">
                        <strong>Referencia # Orden:</strong> <?= htmlspecialchars($ticket['numero_orden_ref']) ?>
                    </div>
                    <?php endif; ?>

                    <?php
                    $hdSafeOrigen = (string)($ticket['url_origen'] ?? '');
                    $hdOrigenValido = ($hdSafeOrigen !== '' && (str_starts_with($hdSafeOrigen, 'http://') || str_starts_with($hdSafeOrigen, 'https://') || str_starts_with($hdSafeOrigen, '/')));
                    if ($esSoporte && $hdOrigenValido):
                    ?>
                    <a href="<?= htmlspecialchars($hdSafeOrigen, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"
                       class="btn btn-sm btn-outline-primary w-100 mt-1">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Abrir pantalla exacta
                    </a>
                    <?php endif; ?>

                    <?php if ($slaStatus): ?>
                    <div class="alert alert-<?= $slaStatus['cls'] ?> py-1 px-2 small mb-0 mt-2 fw-semibold">
                        <i class="bi bi-stopwatch me-1"></i><?= htmlspecialchars($slaStatus['txt']) ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Panel de gestión (SOLO Soporte / Admin) -->
            <?php if ($esSoporte): ?>
            <div class="hd-ver-card mb-3">
                <div class="px-3 py-2 border-bottom fw-bold small bg-light d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-sliders me-1 text-primary"></i> Gestión del Ticket</span>
                    <?php if ((int)$ticket['id_agente_asignado'] !== $hdUserId): ?>
                    <button type="button" id="hdBtnAsignarme" class="btn btn-link btn-sm p-0 fw-semibold text-decoration-none">Asignarme a mí</button>
                    <?php endif; ?>
                </div>
                <div class="p-3">
                    <form id="hdFormGestion">
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Estado</label>
                            <select name="estado" class="form-select form-select-sm">
                                <?php foreach ($estadosCfg as $k => $st): ?>
                                <option value="<?= $k ?>" <?= $ticket['estado'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($st['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Prioridad</label>
                            <select name="prioridad" class="form-select form-select-sm">
                                <?php foreach ($priorCfg as $k => $pr): ?>
                                <option value="<?= $k ?>" <?= $ticket['prioridad'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($pr['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Agente asignado</label>
                            <select name="id_agente_asignado" class="form-select form-select-sm">
                                <option value="">— Sin asignar —</option>
                                <?php foreach ($agentes as $ag): ?>
                                <option value="<?= (int)$ag['id'] ?>" <?= (int)$ticket['id_agente_asignado'] === (int)$ag['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ag['nombre']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Categoría</label>
                            <select name="id_categoria" class="form-select form-select-sm">
                                <option value="">— Sin categoría —</option>
                                <?php foreach ($categorias as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>" <?= (int)$ticket['id_categoria'] === (int)$cat['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($cat['nombre']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold mb-1">Tipo de problema</label>
                            <select name="tipo_problema" class="form-select form-select-sm">
                                <?php foreach ($tiposCfg as $k => $tp): ?>
                                <option value="<?= $k ?>" <?= $ticket['tipo_problema'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($tp['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary btn-sm fw-bold" style="background:#0B4EA2;border:none;">
                                Guardar cambios
                            </button>
                            <?php if ($ticket['estado'] !== 'escalado'): ?>
                            <button type="button" id="hdBtnEscalar" class="btn btn-outline-danger btn-sm fw-semibold">
                                <i class="bi bi-arrow-up-right-circle me-1"></i> Escalar bug a TI
                            </button>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Diagnóstico técnico automático (SOLO Soporte / Admin) -->
            <div class="hd-ver-card">
                <a class="px-3 py-2 border-bottom fw-bold small bg-light d-flex justify-content-between align-items-center text-decoration-none text-dark"
                   data-bs-toggle="collapse" href="#hdDiagBox" role="button" aria-expanded="<?= !empty($erroresCap) ? 'true' : 'false' ?>">
                    <span>
                        <i class="bi bi-cpu me-1 text-danger"></i> Diagnóstico Técnico
                        <?php if (!empty($erroresCap)): ?>
                        <span class="badge bg-danger ms-1"><?= count($erroresCap) ?> err</span>
                        <?php endif; ?>
                    </span>
                    <i class="bi bi-chevron-down"></i>
                </a>
                <div class="collapse <?= !empty($erroresCap) ? 'show' : '' ?>" id="hdDiagBox">
                    <div class="p-3">
                        <div class="hd-ctx-kv"><span class="text-muted">Navegador</span><span class="fw-semibold text-end"><?= htmlspecialchars($ctxSrv['browser'] ?? 'N/D') ?></span></div>
                        <div class="hd-ctx-kv"><span class="text-muted">Sistema</span><span class="fw-semibold text-end"><?= htmlspecialchars($ctxSrv['os'] ?? 'N/D') ?></span></div>
                        <div class="hd-ctx-kv"><span class="text-muted">Ventana</span><span class="fw-semibold text-end"><?= htmlspecialchars($ctxCli['viewport'] ?? 'N/D') ?></span></div>
                        <div class="hd-ctx-kv"><span class="text-muted">Pantalla</span><span class="fw-semibold text-end"><?= htmlspecialchars($ctxCli['pantalla'] ?? 'N/D') ?></span></div>
                        <div class="hd-ctx-kv"><span class="text-muted">IP / País</span><span class="fw-semibold text-end"><?= htmlspecialchars(trim(($ctxSrv['ip'] ?? '') . ' ' . ($ctxSrv['pais'] ?? '')) ?: 'N/D') ?></span></div>

                        <?php if (!empty($erroresCap)): ?>
                        <div class="mt-3">
                            <div class="small fw-bold text-danger mb-1">Errores JS / HTTP capturados:</div>
                            <div style="max-height:240px;overflow-y:auto;">
                                <?php foreach ($erroresCap as $er): ?>
                                <div class="p-2 mb-1 rounded border bg-danger bg-opacity-10" style="font-size:.73rem;word-break:break-word;">
                                    <strong><?= htmlspecialchars($er['tipo'] ?? 'error') ?></strong>
                                    <?php if (!empty($er['status'])): ?>
                                    <span class="badge bg-danger ms-1">HTTP <?= (int)$er['status'] ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($er['metodo']) || !empty($er['url'])): ?>
                                    <div><code><?= htmlspecialchars(trim(($er['metodo'] ?? '') . ' ' . ($er['url'] ?? ''))) ?></code></div>
                                    <?php endif; ?>
                                    <?php if (!empty($er['mensaje'])): ?>
                                    <div class="text-dark"><?= htmlspecialchars($er['mensaje']) ?></div>
                                    <?php endif; ?>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="small text-muted mt-2">Sin errores JS ni HTTP &ge; 400 registrados antes del reporte.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Lightbox modal para capturas -->
<div class="modal fade" id="hdImgModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title" id="hdImgModalTitle">Vista previa</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center bg-dark p-2">
                <img id="hdImgModalEl" src="" alt="Captura" style="max-width:100%;max-height:80vh;border-radius:6px;">
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const csrf = <?= json_encode($csrfToken) ?>;
    const ticketId = <?= (int)$ticket['id'] ?>;
    const macros = <?= json_encode($macros, JSON_UNESCAPED_UNICODE) ?>;

    // Lightbox
    document.querySelectorAll('.hd-thumb-link').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            document.getElementById('hdImgModalEl').src = this.dataset.imgSrc;
            document.getElementById('hdImgModalTitle').textContent = this.dataset.imgTitle || 'Adjunto';
            new bootstrap.Modal(document.getElementById('hdImgModal')).show();
        });
    });

    // Modo respuesta vs nota interna + macros
    const esInternoInput = document.getElementById('hdEsInterno');
    const replySubmit = document.getElementById('hdReplySubmit');
    document.querySelectorAll('.hd-reply-mode-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.hd-reply-mode-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            const isInt = this.dataset.mode === 'interno';
            if (esInternoInput) esInternoInput.value = isInt ? '1' : '0';
            if (replySubmit) {
                replySubmit.style.background = isInt ? '#ca8a04' : '#0B4EA2';
                replySubmit.innerHTML = isInt
                    ? '<i class="bi bi-lock-fill me-1"></i> Guardar nota interna'
                    : '<i class="bi bi-send-fill me-1"></i> Enviar respuesta';
            }
        });
    });
    const macroSel = document.getElementById('hdMacroSelect');
    const replyTxt = document.getElementById('hdReplyText');
    let replyEditor = null;

    if (window.RxHelpdeskEditor && replyTxt) {
        replyEditor = window.RxHelpdeskEditor.create({
            targetTextarea: replyTxt,
            placeholder: 'Escribe tu respuesta... (puedes usar negrita, listas, citas, código o pegar capturas con Ctrl+V)',
            minHeight: '115px',
            onImagePaste: function (file) {
                if (replyFiles.length < 3 && file.size <= 5 * 1024 * 1024) {
                    replyFiles.push(file);
                    renderReplyFiles();
                }
            }
        });
    }

    if (macroSel && replyTxt) {
        macroSel.addEventListener('change', function () {
            const idx = parseInt(this.value, 10);
            if (!isNaN(idx) && macros[idx]) {
                if (replyEditor) {
                    replyEditor.appendText(macros[idx].mensaje);
                } else {
                    replyTxt.value = (replyTxt.value ? replyTxt.value + "\n\n" : '') + macros[idx].mensaje;
                    replyTxt.focus();
                }
            }
            this.value = '';
        });
    }

    // Archivos adjuntos + Ctrl+V en respuesta (CSP-safe con FileReader)
    const replyFilesInput = document.getElementById('hdReplyFiles');
    const replyFileInfo = document.getElementById('hdReplyFileInfo');
    const replyPreviews = document.getElementById('hdReplyPreviews');
    let replyFiles = [];

    function renderReplyFiles() {
        if (!replyPreviews) return;
        replyPreviews.innerHTML = '';
        if (replyFileInfo) {
            replyFileInfo.textContent = replyFiles.length ? replyFiles.length + ' archivo(s) listo(s)' : '';
        }
        replyFiles.forEach(function (f, i) {
            const wrap = document.createElement('div');
            wrap.className = 'position-relative border rounded overflow-hidden bg-light d-flex align-items-center justify-content-center';
            wrap.style.cssText = 'width:70px;height:52px;font-size:10px;padding:2px;';
            if (f.type && f.type.indexOf('image/') === 0) {
                const img = document.createElement('img');
                img.style.cssText = 'width:100%;height:100%;object-fit:cover;';
                const r = new FileReader();
                r.onload = ev => img.src = ev.target.result;
                r.readAsDataURL(f);
                wrap.appendChild(img);
            } else {
                wrap.textContent = f.name.slice(0, 14);
            }
            const rm = document.createElement('button');
            rm.type = 'button';
            rm.innerHTML = '&times;';
            rm.className = 'btn btn-dark btn-sm p-0 position-absolute top-0 end-0';
            rm.style.cssText = 'width:18px;height:18px;line-height:1;font-size:11px;';
            rm.onclick = () => { replyFiles.splice(i, 1); renderReplyFiles(); };
            wrap.appendChild(rm);
            replyPreviews.appendChild(wrap);
        });
    }

    if (replyFilesInput) {
        replyFilesInput.addEventListener('change', function () {
            Array.from(this.files || []).forEach(f => {
                if (replyFiles.length < 3 && f.size <= 5 * 1024 * 1024) replyFiles.push(f);
            });
            this.value = '';
            renderReplyFiles();
        });
    }
    if (replyTxt && !replyEditor) {
        replyTxt.addEventListener('paste', function (e) {
            const items = e.clipboardData && e.clipboardData.items;
            if (!items) return;
            for (const it of items) {
                if (it.type && it.type.indexOf('image/') === 0 && replyFiles.length < 3) {
                    const blob = it.getAsFile();
                    if (blob) {
                        const ext = blob.type === 'image/jpeg' ? 'jpg' : 'png';
                        replyFiles.push(new File([blob], 'captura_' + Date.now() + '.' + ext, { type: blob.type }));
                        renderReplyFiles();
                    }
                }
            }
        });
    }

    // Helper modal de éxito contextual antes de recargar
    function hdShowSuccessAndReload(title, text) {
        if (window.Swal) {
            Swal.fire({
                icon: 'success',
                title: title,
                text: text,
                confirmButtonText: 'Aceptar',
                confirmButtonColor: '#0B4EA2',
                timer: 2400,
                timerProgressBar: true
            }).then(() => window.location.reload());
        } else {
            window.location.reload();
        }
    }

    // Enviar respuesta
    const formResp = document.getElementById('hdFormResponder');
    if (formResp) {
        formResp.addEventListener('submit', function (e) {
            e.preventDefault();
            if (replyEditor) {
                const plain = replyEditor.getPlainText();
                if (plain.length < 2) {
                    Swal.fire({ icon: 'warning', title: 'Mensaje vacío', text: 'Escribe una respuesta antes de enviar.' });
                    replyEditor.focus();
                    return;
                }
                replyTxt.value = replyEditor.getHtml();
            }
            const fd = new FormData(formResp);
            replyFiles.forEach(f => fd.append('adjuntos[]', f, f.name));
            replySubmit.disabled = true;
            fetch(RUTA_URL + 'helpdesk/responder', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf },
                body: fd
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    if (data.es_nota_interna) {
                        hdShowSuccessAndReload('¡Nota interna agregada!', 'La nota interna se guardó para el equipo de soporte.');
                    } else {
                        hdShowSuccessAndReload('¡Mensaje enviado!', 'Tu respuesta se agregó correctamente al ticket.');
                    }
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo enviar.' });
                    replySubmit.disabled = false;
                }
            })
            .catch(() => {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión.' });
                replySubmit.disabled = false;
            });
        });
    }

    // Panel de gestión (Soporte/Admin)
    function enviarActualizacion(payload) {
        const fd = new FormData();
        fd.append('csrf_token', csrf);
        fd.append('id_ticket', ticketId);
        Object.keys(payload).forEach(k => fd.append(k, payload[k]));
        return fetch(RUTA_URL + 'helpdesk/actualizar', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrf },
            body: fd
        }).then(r => r.json());
    }

    const formGestion = document.getElementById('hdFormGestion');
    if (formGestion) {
        formGestion.addEventListener('submit', function (e) {
            e.preventDefault();
            const submitBtnGestion = formGestion.querySelector('button[type="submit"]');
            if (submitBtnGestion) submitBtnGestion.disabled = true;
            const fd = new FormData(formGestion);
            const payload = {};
            fd.forEach((v, k) => payload[k] = v);
            enviarActualizacion(payload)
                .then(data => {
                    if (data.success) {
                        if (data.changed) {
                            hdShowSuccessAndReload('¡Cambios guardados!', 'La gestión del ticket se actualizó correctamente.');
                        } else {
                            if (submitBtnGestion) submitBtnGestion.disabled = false;
                            Swal.fire({
                                icon: 'info',
                                title: 'Sin cambios',
                                text: 'No modificaste ningún campo del ticket.',
                                confirmButtonColor: '#0B4EA2'
                            });
                        }
                    } else {
                        if (submitBtnGestion) submitBtnGestion.disabled = false;
                        Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo actualizar.' });
                    }
                })
                .catch(() => {
                    if (submitBtnGestion) submitBtnGestion.disabled = false;
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión al guardar los cambios.' });
                });
        });
    }
    const btnAsignarme = document.getElementById('hdBtnAsignarme');
    if (btnAsignarme) {
        btnAsignarme.addEventListener('click', function () {
            btnAsignarme.disabled = true;
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id_ticket', ticketId);
            fetch(RUTA_URL + 'helpdesk/tomar', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf },
                body: fd
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    hdShowSuccessAndReload('¡Ticket asignado!', 'Te asignaste este ticket correctamente.');
                } else {
                    btnAsignarme.disabled = false;
                    Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo asignar el ticket.' });
                }
            })
            .catch(() => {
                btnAsignarme.disabled = false;
                Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión al asignar el ticket.' });
            });
        });
    }
    const btnEscalar = document.getElementById('hdBtnEscalar');
    if (btnEscalar) {
        btnEscalar.addEventListener('click', function () {
            btnEscalar.disabled = true;
            enviarActualizacion({ estado: 'escalado', prioridad: 'alta', tipo_problema: 'bug_interfaz' })
                .then(data => {
                    if (data.success) {
                        hdShowSuccessAndReload('¡Ticket escalado a TI!', 'El ticket fue escalado con prioridad Urgente.');
                    } else {
                        btnEscalar.disabled = false;
                        Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'No se pudo escalar el ticket.' });
                    }
                })
                .catch(() => {
                    btnEscalar.disabled = false;
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión al escalar el ticket.' });
                });
        });
    }

    // Calificación de estrellas
    const calInput = document.getElementById('hdCalVal');
    document.querySelectorAll('#hdStars .hd-star-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const v = parseInt(this.dataset.val, 10);
            calInput.value = v;
            document.querySelectorAll('#hdStars .hd-star-btn').forEach(b => {
                b.classList.toggle('active', parseInt(b.dataset.val, 10) <= v);
            });
        });
    });
    const formCal = document.getElementById('hdFormCalificar');
    if (formCal) {
        formCal.addEventListener('submit', function (e) {
            e.preventDefault();
            const val = parseInt(calInput.value, 10) || 0;
            if (val < 1) {
                Swal.fire({ icon: 'warning', title: 'Selecciona una calificación', text: 'Elige entre 1 y 5 estrellas.' });
                return;
            }
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id_ticket', ticketId);
            fd.append('calificacion', val);
            fd.append('comentario', document.getElementById('hdCalCom').value || '');
            fetch(RUTA_URL + 'helpdesk/calificar', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf },
                body: fd
            }).then(r => r.json()).then(d => {
                if (d.success) hdShowSuccessAndReload('¡Calificación guardada!', 'Gracias por tu valoración. El ticket fue cerrado.');
                else Swal.fire({ icon: 'error', title: 'Error', text: d.message });
            }).catch(() => {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión al guardar la calificación.' });
            });
        });
    }

    // Reabrir
    const btnReabrir = document.getElementById('hdBtnReabrir');
    if (btnReabrir) {
        btnReabrir.addEventListener('click', function () {
            const motivo = (document.getElementById('hdReabrirMotivo').value || '').trim();
            if (motivo.length < 5) {
                Swal.fire({ icon: 'warning', title: 'Falta motivo', text: 'Indica brevemente qué sigue fallando.' });
                return;
            }
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id_ticket', ticketId);
            fd.append('motivo', motivo);
            fetch(RUTA_URL + 'helpdesk/reabrir', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf },
                body: fd
            }).then(r => r.json()).then(d => {
                if (d.success) hdShowSuccessAndReload('Ticket reabierto', 'El ticket volvió a estado En progreso.');
                else Swal.fire({ icon: 'error', title: 'Error', text: d.message });
            }).catch(() => {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Fallo de conexión al reabrir el ticket.' });
            });
        });
    }
});
</script>

<?php include("vista/includes/footer.php"); ?>
