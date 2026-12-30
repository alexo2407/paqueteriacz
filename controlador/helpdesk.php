<?php

require_once __DIR__ . '/../utils/session.php';
require_once __DIR__ . '/../utils/permissions.php';
require_once __DIR__ . '/../utils/csrf.php';
require_once __DIR__ . '/../modelo/helpdesk.php';
require_once __DIR__ . '/../services/HelpdeskNotifService.php';

/**
 * HelpdeskController
 *
 * Controlador de acciones AJAX, formularios POST y descarga autenticada
 * de adjuntos privados del módulo Helpdesk.
 */
class HelpdeskController
{
    private const MAX_FILES = 3;
    private const MAX_FILE_BYTES = 5 * 1024 * 1024; // 5 MB
    private const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'csv', 'txt'];
    private const ALLOWED_MIME = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'application/pdf',
        'text/csv',
        'text/plain',
        'application/vnd.ms-excel',
    ];

    /**
     * Respuesta JSON limpia sin warnings previos.
     */
    private function jsonResponse(array $data, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /**
     * Garantiza sesión activa para endpoints JSON.
     */
    private function requireAuthJson(): int
    {
        start_secure_session();
        $uid = getCurrentUserId();
        if (empty($_SESSION['registrado']) || !$uid) {
            $this->jsonResponse(['success' => false, 'message' => 'Tu sesión expiró. Por favor inicia sesión nuevamente.'], 401);
        }
        return (int)$uid;
    }

    /**
     * Valida CSRF desde POST o header X-CSRF-Token.
     */
    private function requireCsrfJson(): void
    {
        $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!verify_csrf_token(is_string($token) ? $token : null)) {
            $this->jsonResponse(['success' => false, 'message' => 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.'], 403);
        }
    }

    /**
     * Elimina recursivamente cualquier clave sensible del contexto técnico.
     */
    private function sanitizarContexto($data, int $depth = 0)
    {
        if ($depth > 5) {
            return null;
        }
        if (is_array($data)) {
            $clean = [];
            foreach ($data as $k => $v) {
                if (is_string($k) && preg_match('/(pass|pwd|token|secret|auth|cookie|csrf|session|bearer|api_?key)/i', $k)) {
                    $clean[$k] = '[OCULTO]';
                    continue;
                }
                $clean[$k] = $this->sanitizarContexto($v, $depth + 1);
            }
            return $clean;
        }
        if (is_string($data)) {
            return mb_substr($data, 0, 1000);
        }
        if (is_scalar($data) || $data === null) {
            return $data;
        }
        return null;
    }

    /**
     * Construye el directorio privado de almacenamiento storage/helpdesk/YYYY/MM/.
     */
    private function obtenerDirectorioAdjuntos(): array
    {
        $subDir = date('Y') . '/' . date('m');
        $baseDir = realpath(__DIR__ . '/../storage/helpdesk');
        if ($baseDir === false) {
            $targetBase = __DIR__ . '/../storage/helpdesk';
            if (!is_dir($targetBase)) {
                mkdir($targetBase, 0750, true);
            }
            $baseDir = realpath($targetBase);
        }
        $fullDir = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $subDir);
        if (!is_dir($fullDir)) {
            mkdir($fullDir, 0750, true);
        }
        return ['abs' => $fullDir, 'rel' => $subDir];
    }

    /**
     * Procesa archivos adjuntos subidos y/o captura automática en base64.
     * Retorna array de ['nombre' => ..., 'error' => ...] para avisar si algo se omitió.
     */
    private function procesarAdjuntosSubidos(int $ticketId, ?int $mensajeId, int $userId): array
    {
        $guardados = [];
        $errores = [];
        $dirInfo = $this->obtenerDirectorioAdjuntos();
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;

        // 1. Captura automática de pantalla (base64 data URL)
        $capturaB64 = $_POST['captura_auto_base64'] ?? '';
        if (is_string($capturaB64) && $capturaB64 !== '') {
            if (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,(.+)$/s', $capturaB64, $m)) {
                $ext = $m[1] === 'jpeg' ? 'jpg' : $m[1];
                $raw = base64_decode($m[2], true);
                if ($raw !== false && strlen($raw) > 0 && strlen($raw) <= self::MAX_FILE_BYTES) {
                    $imgInfo = @getimagesizefromstring($raw);
                    if ($imgInfo !== false && !empty($imgInfo['mime']) && str_starts_with($imgInfo['mime'], 'image/')) {
                        $filename = "hd_{$ticketId}_cap_" . bin2hex(random_bytes(5)) . ".{$ext}";
                        $destAbs = $dirInfo['abs'] . DIRECTORY_SEPARATOR . $filename;
                        if (file_put_contents($destAbs, $raw) !== false) {
                            HelpdeskModel::agregarAdjunto($ticketId, $mensajeId, $userId, [
                                'nombre_original' => "captura_pantalla_{$ticketId}.{$ext}",
                                'ruta_relativa'   => $dirInfo['rel'] . '/' . $filename,
                                'mime_type'       => $imgInfo['mime'],
                                'tamano_bytes'    => strlen($raw),
                                'es_captura_auto' => 1,
                            ]);
                            $guardados[] = "captura_pantalla_{$ticketId}.{$ext}";
                        }
                    } else {
                        $errores[] = 'La captura automática no es una imagen válida.';
                    }
                } elseif ($raw !== false && strlen($raw) > self::MAX_FILE_BYTES) {
                    $errores[] = 'La captura de pantalla supera el límite de 5 MB.';
                }
            }
        }

        // 2. Archivos adjuntos estándar ($_FILES['adjuntos'])
        if (!empty($_FILES['adjuntos']) && is_array($_FILES['adjuntos']['name'])) {
            $total = min(self::MAX_FILES, count($_FILES['adjuntos']['name']));
            for ($i = 0; $i < $total; $i++) {
                $errCode = $_FILES['adjuntos']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
                if ($errCode === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $origName = basename((string)($_FILES['adjuntos']['name'][$i] ?? 'archivo'));
                $tmpName  = (string)($_FILES['adjuntos']['tmp_name'][$i] ?? '');
                $size     = (int)($_FILES['adjuntos']['size'][$i] ?? 0);

                if ($errCode !== UPLOAD_ERR_OK) {
                    $errores[] = "No se pudo subir {$origName}.";
                    continue;
                }
                if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
                    $errores[] = "{$origName} supera el máximo de 5 MB.";
                    continue;
                }

                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if (!in_array($ext, self::ALLOWED_EXT, true)) {
                    $errores[] = "Formato no permitido en {$origName}.";
                    continue;
                }

                $mime = $finfo ? (string)finfo_file($finfo, $tmpName) : (string)($_FILES['adjuntos']['type'][$i] ?? 'application/octet-stream');
                if (!in_array($mime, self::ALLOWED_MIME, true)) {
                    $errores[] = "Tipo de archivo inválido en {$origName}.";
                    continue;
                }

                $safeOrig = preg_replace('/[^\w.\-áéíóúÁÉÍÓÚñÑ ]+/u', '_', $origName);
                $filename = "hd_{$ticketId}_" . bin2hex(random_bytes(6)) . ".{$ext}";
                $destAbs = $dirInfo['abs'] . DIRECTORY_SEPARATOR . $filename;

                if (move_uploaded_file($tmpName, $destAbs)) {
                    HelpdeskModel::agregarAdjunto($ticketId, $mensajeId, $userId, [
                        'nombre_original' => $safeOrig ?: $filename,
                        'ruta_relativa'   => $dirInfo['rel'] . '/' . $filename,
                        'mime_type'       => $mime,
                        'tamano_bytes'    => $size,
                        'es_captura_auto' => 0,
                    ]);
                    $guardados[] = $safeOrig ?: $filename;
                } else {
                    $errores[] = "Error al guardar {$origName}.";
                }
            }
        }

        if ($finfo) {
            finfo_close($finfo);
        }

        return ['guardados' => $guardados, 'errores' => $errores];
    }

    /**
     * POST /helpdesk/crear
     */
    public function crear(): void
    {
        $uid = $this->requireAuthJson();
        $this->requireCsrfJson();

        if (!HelpdeskModel::isInstalled()) {
            $this->jsonResponse(['success' => false, 'message' => 'El módulo de Helpdesk aún no está inicializado en la base de datos.'], 503);
        }

        $asunto = trim((string)($_POST['asunto'] ?? ''));
        $descripcion = trim((string)($_POST['descripcion'] ?? ''));
        $descPlana = HelpdeskModel::extraerTextoPlano($descripcion);

        if (mb_strlen($asunto) < 3 || mb_strlen($asunto) > 200) {
            $this->jsonResponse(['success' => false, 'message' => 'Escribe un asunto breve (entre 3 y 200 caracteres).'], 422);
        }
        if (mb_strlen($descPlana) < 5 || mb_strlen($descPlana) > 5000 || mb_strlen($descripcion) > 15000) {
            $this->jsonResponse(['success' => false, 'message' => 'Cuéntanos un poco más del problema (mínimo 5 caracteres).'], 422);
        }

        $rolesNombres = $_SESSION['roles_nombres'] ?? [];
        $rolSnapshot = is_array($rolesNombres) && !empty($rolesNombres)
            ? implode(', ', $rolesNombres)
            : (string)($_SESSION['rol_nombre'] ?? 'Usuario');

        // Construir y sanitizar contexto técnico automático
        $ctxCliente = [];
        $rawCtx = $_POST['contexto_tecnico'] ?? '';
        if (is_string($rawCtx) && $rawCtx !== '') {
            $decoded = json_decode($rawCtx, true);
            if (is_array($decoded)) {
                $ctxCliente = $this->sanitizarContexto($decoded) ?? [];
            }
        }

        $ctxServer = [];
        try {
            if (file_exists(__DIR__ . '/../modelo/auditoria.php')) {
                require_once __DIR__ . '/../modelo/auditoria.php';
                $ctxServer = AuditoriaModel::getContextoAuditoria();
            }
        } catch (\Throwable $e) {
            $ctxServer = [];
        }

        $contextoFinal = [
            'cliente' => $ctxCliente,
            'servidor' => [
                'ip'         => $ctxServer['ipAddress'] ?? null,
                'pais'       => $ctxServer['paisOrigen'] ?? null,
                'os'         => $ctxServer['deviceOs'] ?? null,
                'browser'    => $ctxServer['deviceBrowser'] ?? null,
                'user_agent' => $ctxServer['userAgent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? null),
            ],
            'capturado_en' => date('Y-m-d H:i:s'),
        ];

        try {
            $rawUrlOrigen = trim((string)($_POST['url_origen'] ?? ''));
            $safeUrlOrigen = '';
            if ($rawUrlOrigen !== '' && (str_starts_with($rawUrlOrigen, 'http://') || str_starts_with($rawUrlOrigen, 'https://') || str_starts_with($rawUrlOrigen, '/'))) {
                $safeUrlOrigen = $rawUrlOrigen;
            }

            $creado = HelpdeskModel::crearTicket([
                'id_usuario_creador' => $uid,
                'rol_creador'        => $rolSnapshot,
                'id_categoria'       => $_POST['id_categoria'] ?? null,
                'asunto'             => $asunto,
                'descripcion'        => $descripcion,
                'tipo_problema'      => $_POST['tipo_problema'] ?? 'bug_interfaz',
                'prioridad'          => $_POST['prioridad'] ?? 'normal',
                'modulo'             => $_POST['modulo'] ?? 'general',
                'interfaz'           => $_POST['interfaz'] ?? 'general',
                'interfaz_nombre'    => $_POST['interfaz_nombre'] ?? '',
                'url_origen'         => $safeUrlOrigen,
                'entidad_tipo'       => $_POST['entidad_tipo'] ?? '',
                'entidad_id'         => $_POST['entidad_id'] ?? null,
                'numero_orden_ref'   => $_POST['numero_orden_ref'] ?? '',
                'contexto_tecnico'   => $contextoFinal,
            ]);

            $ticketId = (int)$creado['id'];
            $adjRes = $this->procesarAdjuntosSubidos($ticketId, null, $uid);

            $ticketFull = HelpdeskModel::obtenerTicketPorId($ticketId);
            if ($ticketFull) {
                HelpdeskNotifService::notificarNuevoTicket($ticketFull);
            }

            $base = defined('RUTA_URL') ? RUTA_URL : '/';
            $this->jsonResponse([
                'success'           => true,
                'id'                => $ticketId,
                'codigo'            => $creado['codigo'],
                'url'               => $base . 'helpdesk/ver/' . $ticketId,
                'adjuntos_guardados'=> $adjRes['guardados'],
                'adjuntos_errores'  => $adjRes['errores'],
                'message'           => "Ticket {$creado['codigo']} creado correctamente.",
            ]);
        } catch (\Throwable $e) {
            error_log('[HelpdeskController::crear] ' . $e->getMessage());
            $this->jsonResponse(['success' => false, 'message' => 'No pudimos guardar tu reporte. Intenta nuevamente en un momento.'], 500);
        }
    }

    /**
     * POST /helpdesk/responder
     */
    public function responder(): void
    {
        $uid = $this->requireAuthJson();
        $this->requireCsrfJson();

        $ticketId = (int)($_POST['id_ticket'] ?? 0);
        $mensaje = trim((string)($_POST['mensaje'] ?? ''));
        $msgPlano = HelpdeskModel::extraerTextoPlano($mensaje);
        $esNotaInterna = !empty($_POST['es_nota_interna']) && canManageHelpdesk();

        if ($ticketId <= 0) {
            $this->jsonResponse(['success' => false, 'message' => 'Ticket inválido.'], 422);
        }
        $ticket = HelpdeskModel::obtenerTicketPorId($ticketId);
        if (!$ticket || !canViewHelpdeskTicket($ticket)) {
            $this->jsonResponse(['success' => false, 'message' => 'No tienes permiso para responder este ticket.'], 403);
        }
        if (mb_strlen($msgPlano) < 2 || mb_strlen($msgPlano) > 5000 || mb_strlen($mensaje) > 15000) {
            $this->jsonResponse(['success' => false, 'message' => 'Escribe un mensaje antes de enviar.'], 422);
        }

        $esDeSoporte = canManageHelpdesk() && ((int)$ticket['id_usuario_creador'] !== $uid || $esNotaInterna);
        // Si el propio Soporte/Admin responde como creador de su ticket, mantener esDeSoporte según intención
        if (canManageHelpdesk() && isset($_POST['responder_como']) && $_POST['responder_como'] === 'soporte') {
            $esDeSoporte = true;
        }

        try {
            $msgId = HelpdeskModel::agregarMensaje($ticketId, $uid, $mensaje, $esNotaInterna, false, $esDeSoporte);
            $adjRes = $this->procesarAdjuntosSubidos($ticketId, $msgId, $uid);

            if (!$esNotaInterna) {
                $ticketAct = HelpdeskModel::obtenerTicketPorId($ticketId) ?? $ticket;
                HelpdeskNotifService::notificarRespuesta(
                    $ticketAct,
                    ['id' => $uid, 'nombre' => $_SESSION['nombre'] ?? 'Usuario'],
                    $msgPlano,
                    $esDeSoporte
                );
            }

            $this->jsonResponse([
                'success'          => true,
                'id_mensaje'       => $msgId,
                'es_nota_interna'  => $esNotaInterna,
                'adjuntos_errores' => $adjRes['errores'],
                'message'          => $esNotaInterna ? 'Nota interna guardada.' : 'Respuesta enviada.',
            ]);
        } catch (\Throwable $e) {
            error_log('[HelpdeskController::responder] ' . $e->getMessage());
            $this->jsonResponse(['success' => false, 'message' => 'Error al enviar el mensaje.'], 500);
        }
    }

    /**
     * POST /helpdesk/actualizar (Solo Soporte / Admin)
     */
    public function actualizar(): void
    {
        $uid = $this->requireAuthJson();
        $this->requireCsrfJson();

        if (!canManageHelpdesk()) {
            $this->jsonResponse(['success' => false, 'message' => 'Solo Soporte o Administración pueden actualizar estos campos.'], 403);
        }

        $ticketId = (int)($_POST['id_ticket'] ?? 0);
        $cambios = [];
        foreach (['estado', 'prioridad', 'tipo_problema', 'id_categoria', 'id_agente_asignado'] as $field) {
            if (array_key_exists($field, $_POST)) {
                $cambios[$field] = $_POST[$field];
            }
        }

        try {
            $res = HelpdeskModel::actualizarTicket($ticketId, $cambios, $uid);
            if (empty($res['success'])) {
                $this->jsonResponse(['success' => false, 'message' => $res['message'] ?? 'No se pudo actualizar.'], 404);
            }
            if (!empty($res['estado_cambio'])) {
                $ticketAct = HelpdeskModel::obtenerTicketPorId($ticketId);
                if ($ticketAct) {
                    HelpdeskNotifService::notificarCambioEstado($ticketAct, (string)$res['estado_cambio']);
                }
            }
            $this->jsonResponse([
                'success' => true,
                'changed' => !empty($res['changed']),
                'message' => !empty($res['changed']) ? 'Ticket actualizado.' : 'Sin cambios pendientes.',
            ]);
        } catch (\Throwable $e) {
            error_log('[HelpdeskController::actualizar] ' . $e->getMessage());
            $this->jsonResponse(['success' => false, 'message' => 'Error al actualizar el ticket.'], 500);
        }
    }

    /**
     * POST /helpdesk/tomar (Solo Soporte / Admin)
     */
    public function tomar(): void
    {
        $uid = $this->requireAuthJson();
        $this->requireCsrfJson();

        if (!canManageHelpdesk()) {
            $this->jsonResponse(['success' => false, 'message' => 'No autorizado.'], 403);
        }

        $ticketId = (int)($_POST['id_ticket'] ?? 0);
        $ticket = HelpdeskModel::obtenerTicketPorId($ticketId);
        if (!$ticket) {
            $this->jsonResponse(['success' => false, 'message' => 'Ticket no encontrado.'], 404);
        }

        $cambios = ['id_agente_asignado' => $uid];
        if ($ticket['estado'] === 'abierto') {
            $cambios['estado'] = 'en_progreso';
        }
        HelpdeskModel::actualizarTicket($ticketId, $cambios, $uid);

        $this->jsonResponse(['success' => true, 'message' => 'Te asignaste este ticket.']);
    }

    /**
     * POST /helpdesk/calificar (Creador del ticket)
     */
    public function calificar(): void
    {
        $uid = $this->requireAuthJson();
        $this->requireCsrfJson();

        $ticketId = (int)($_POST['id_ticket'] ?? 0);
        $calificacion = (int)($_POST['calificacion'] ?? 0);
        $comentario = (string)($_POST['comentario'] ?? '');

        if ($calificacion < 1 || $calificacion > 5) {
            $this->jsonResponse(['success' => false, 'message' => 'Selecciona una calificación entre 1 y 5 estrellas.'], 422);
        }

        $ok = HelpdeskModel::calificarTicket($ticketId, $uid, $calificacion, $comentario);
        if (!$ok) {
            $this->jsonResponse(['success' => false, 'message' => 'No se pudo registrar la calificación.'], 403);
        }
        $this->jsonResponse(['success' => true, 'message' => '¡Gracias por tu calificación!']);
    }

    /**
     * POST /helpdesk/reabrir (Creador o Soporte)
     */
    public function reabrir(): void
    {
        $uid = $this->requireAuthJson();
        $this->requireCsrfJson();

        $ticketId = (int)($_POST['id_ticket'] ?? 0);
        $motivo = trim((string)($_POST['motivo'] ?? ''));

        $ticket = HelpdeskModel::obtenerTicketPorId($ticketId);
        if (!$ticket || !canViewHelpdeskTicket($ticket)) {
            $this->jsonResponse(['success' => false, 'message' => 'No autorizado.'], 403);
        }
        if (mb_strlen($motivo) < 5) {
            $this->jsonResponse(['success' => false, 'message' => 'Indica brevemente por qué necesitas reabrir el ticket.'], 422);
        }

        HelpdeskModel::actualizarTicket($ticketId, ['estado' => 'en_progreso'], $uid);
        $esDeSoporte = canManageHelpdesk() && (int)$ticket['id_usuario_creador'] !== $uid;
        HelpdeskModel::agregarMensaje($ticketId, $uid, "Ticket reabierto: {$motivo}", false, false, $esDeSoporte);

        $this->jsonResponse(['success' => true, 'message' => 'Ticket reabierto correctamente.']);
    }

    /**
     * GET /helpdesk/adjunto/{id} — sirve adjuntos privados validando sesión y permisos.
     */
    public function descargarAdjunto(int $adjuntoId): void
    {
        start_secure_session();
        $uid = getCurrentUserId();
        if (empty($_SESSION['registrado']) || !$uid) {
            http_response_code(401);
            exit('No autenticado');
        }

        $adj = HelpdeskModel::obtenerAdjuntoPorId($adjuntoId);
        if (!$adj || !canViewHelpdeskTicket($adj)) {
            http_response_code(403);
            exit('Acceso denegado');
        }

        $baseReal = realpath(__DIR__ . '/../storage/helpdesk');
        $fileReal = realpath(__DIR__ . '/../storage/helpdesk/' . $adj['ruta_relativa']);
        if ($baseReal === false || $fileReal === false || !str_starts_with($fileReal, $baseReal . DIRECTORY_SEPARATOR) || !is_file($fileReal)) {
            http_response_code(404);
            exit('Archivo no encontrado');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $mime = $adj['mime_type'] ?: 'application/octet-stream';
        $inline = str_starts_with($mime, 'image/') || $mime === 'application/pdf';
        $disp = $inline ? 'inline' : 'attachment';
        $safeName = str_replace(['"', "\r", "\n"], '', basename((string)$adj['nombre_original']));

        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($fileReal));
        header('Content-Disposition: ' . $disp . '; filename="' . $safeName . '"');
        header('Cache-Control: private, max-age=3600');
        readfile($fileReal);
        exit;
    }

    /**
     * GET /helpdesk/listar_ajax
     */
    public function listarAjax(): void
    {
        $uid = $this->requireAuthJson();
        $esSoporte = canManageHelpdesk();

        $filtros = [
            'estado'             => $_GET['estado'] ?? '',
            'prioridad'          => $_GET['prioridad'] ?? '',
            'modulo'             => $_GET['modulo'] ?? '',
            'interfaz'           => $_GET['interfaz'] ?? '',
            'tipo_problema'      => $_GET['tipo_problema'] ?? '',
            'id_agente_asignado' => $_GET['agente'] ?? '',
            'sin_asignar'        => !empty($_GET['sin_asignar']),
            'rol_filtro'         => $_GET['rol_filtro'] ?? '',
            'buscar'             => $_GET['buscar'] ?? '',
        ];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(10, min(100, (int)($_GET['limit'] ?? 25)));
        $offset = ($page - 1) * $limit;

        $data = HelpdeskModel::listarTickets($filtros, $esSoporte, $uid, $limit, $offset);
        $this->jsonResponse([
            'success' => true,
            'items'   => $data['items'],
            'total'   => $data['total'],
            'page'    => $page,
            'pages'   => max(1, (int)ceil($data['total'] / $limit)),
        ]);
    }

    /**
     * GET /helpdesk/buscar_orden?q=...
     */
    public function buscarOrdenAjax(): void
    {
        $uid = $this->requireAuthJson();
        $q = trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            $this->jsonResponse(['success' => true, 'items' => []]);
        }
        $items = HelpdeskModel::buscarPedidosRecientesUsuario($q, $uid, canManageHelpdesk());
        $this->jsonResponse(['success' => true, 'items' => $items]);
    }

    /**
     * GET /helpdesk/resumen_badge
     */
    public function resumenBadgeAjax(): void
    {
        $uid = $this->requireAuthJson();
        $count = HelpdeskModel::contarPendientesParaUsuario($uid, canManageHelpdesk());
        $this->jsonResponse(['success' => true, 'count' => $count]);
    }
}
