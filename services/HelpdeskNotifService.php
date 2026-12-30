<?php

/**
 * HelpdeskNotifService
 *
 * Envío seguro (no bloqueante) de notificaciones Web Push y Email SMTP
 * para eventos del Helpdesk.
 * - Solo intenta enviar Web Push si VAPID_PUBLIC_KEY está configurado.
 * - Solo intenta enviar Email si utils/email_config.php existe.
 * - Nunca lanza excepciones hacia el flujo principal.
 */
class HelpdeskNotifService
{
    private static function pushDisponible(): bool
    {
        return defined('VAPID_PUBLIC_KEY')
            && VAPID_PUBLIC_KEY !== ''
            && defined('VAPID_PRIVATE_KEY')
            && VAPID_PRIVATE_KEY !== ''
            && file_exists(__DIR__ . '/PushNotificationService.php');
    }

    private static function emailDisponible(): bool
    {
        return file_exists(__DIR__ . '/../utils/email_config.php')
            && file_exists(__DIR__ . '/../utils/mailer.php');
    }

    private static function enviarPush(int $userId, string $titulo, string $cuerpo, string $url): void
    {
        if ($userId <= 0 || !self::pushDisponible()) {
            return;
        }
        try {
            require_once __DIR__ . '/PushNotificationService.php';
            PushNotificationService::sendToUser($userId, $titulo, $cuerpo, $url, ['modulo' => 'helpdesk']);
        } catch (\Throwable $e) {
            error_log('[HelpdeskNotifService::enviarPush] ' . $e->getMessage());
        }
    }

    private static function enviarCorreo(string $email, string $asunto, string $html): void
    {
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !self::emailDisponible()) {
            return;
        }
        try {
            require_once __DIR__ . '/../utils/mailer.php';
            Mailer::enviarEmail($email, $asunto, $html);
        } catch (\Throwable $e) {
            error_log('[HelpdeskNotifService::enviarCorreo] ' . $e->getMessage());
        }
    }

    private static function obtenerUrlTicket(int $ticketId): string
    {
        $base = defined('RUTA_URL') ? rtrim(RUTA_URL, '/') . '/' : '/';
        return $base . 'helpdesk/ver/' . $ticketId;
    }

    private static function plantillaHtml(string $titulo, string $codigo, string $subtitulo, string $cuerpo, string $url): string
    {
        $t = htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8');
        $c = htmlspecialchars($codigo, ENT_QUOTES, 'UTF-8');
        $s = htmlspecialchars($subtitulo, ENT_QUOTES, 'UTF-8');
        $b = nl2br(htmlspecialchars($cuerpo, ENT_QUOTES, 'UTF-8'));
        $u = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

        return "<div style=\"font-family:Inter,Arial,sans-serif;max-width:600px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
            <div style=\"background:linear-gradient(135deg,#061C4C,#0B4EA2);color:#fff;padding:18px 24px;\">
                <div style=\"font-size:12px;opacity:.8;letter-spacing:.5px;\">RUTAEX | LATAM — MESA DE AYUDA</div>
                <h2 style=\"margin:4px 0 0;font-size:18px;\">{$t}</h2>
            </div>
            <div style=\"padding:22px 24px;color:#1e293b;background:#fff;\">
                <p style=\"margin:0 0 8px;font-size:13px;color:#64748b;\">Ticket <strong>{$c}</strong> · {$s}</p>
                <div style=\"background:#f8fafc;border-left:3px solid #FF8A00;padding:12px 14px;border-radius:6px;margin:14px 0;font-size:14px;line-height:1.5;\">{$b}</div>
                <a href=\"{$u}\" style=\"display:inline-block;background:#0B4EA2;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;font-size:14px;margin-top:6px;\">Ver ticket</a>
            </div>
        </div>";
    }

    /**
     * Notifica al equipo de Soporte/Admin cuando se crea un nuevo ticket.
     */
    public static function notificarNuevoTicket(array $ticket): void
    {
        try {
            require_once __DIR__ . '/../modelo/helpdesk.php';
            $ticketId = (int)($ticket['id'] ?? 0);
            if ($ticketId <= 0) {
                return;
            }
            $url = self::obtenerUrlTicket($ticketId);
            $codigo = $ticket['codigo'] ?? ('#' . $ticketId);
            $interfaz = $ticket['interfaz_nombre'] ?? ($ticket['interfaz'] ?? 'General');
            $prioridad = $ticket['prioridad'] ?? 'normal';
            $asunto = $ticket['asunto'] ?? 'Nuevo ticket';
            $tituloPush = ($prioridad === 'critica' ? '🔥 Crítico ' : '🎫 ') . "Ticket {$codigo}";
            $cuerpoPush = "{$asunto} ({$interfaz})";

            $agentes = HelpdeskModel::obtenerAgentesSoporte();
            $creadorId = (int)($ticket['id_usuario_creador'] ?? 0);
            foreach ($agentes as $ag) {
                $agId = (int)$ag['id'];
                if ($agId === $creadorId) {
                    continue;
                }
                self::enviarPush($agId, $tituloPush, $cuerpoPush, $url);
                // Por correo solo cuando es crítico/alta o si tiene asignación directa
                if (in_array($prioridad, ['critica', 'alta'], true) || (int)($ticket['id_agente_asignado'] ?? 0) === $agId) {
                    $descPlana = HelpdeskModel::extraerTextoPlano((string)($ticket['descripcion'] ?? ''));
                    $html = self::plantillaHtml(
                        $prioridad === 'critica' ? 'Ticket crítico reportado' : 'Nuevo reporte en Mesa de Ayuda',
                        $codigo,
                        "Interfaz: {$interfaz}",
                        $asunto . "\n\n" . mb_substr($descPlana, 0, 280),
                        $url
                    );
                    self::enviarCorreo((string)($ag['email'] ?? ''), "[RutaEx Helpdesk] {$codigo} - {$asunto}", $html);
                }
            }
        } catch (\Throwable $e) {
            error_log('[HelpdeskNotifService::notificarNuevoTicket] ' . $e->getMessage());
        }
    }

    /**
     * Notifica una nueva respuesta pública (nunca notas internas).
     */
    public static function notificarRespuesta(array $ticket, array $autor, string $extracto, bool $esDeSoporte): void
    {
        try {
            $ticketId = (int)($ticket['id'] ?? 0);
            if ($ticketId <= 0) {
                return;
            }
            $url = self::obtenerUrlTicket($ticketId);
            $codigo = $ticket['codigo'] ?? ('#' . $ticketId);
            $asuntoTicket = $ticket['asunto'] ?? '';
            $autorNombre = $autor['nombre'] ?? 'Usuario';
            require_once __DIR__ . '/../modelo/helpdesk.php';
            $resumen = mb_substr(HelpdeskModel::extraerTextoPlano($extracto), 0, 220);

            if ($esDeSoporte) {
                $destUid = (int)($ticket['id_usuario_creador'] ?? 0);
                self::enviarPush($destUid, "💬 Respuesta en {$codigo}", "{$autorNombre}: {$resumen}", $url);
                $html = self::plantillaHtml(
                    'Soporte respondió tu ticket',
                    $codigo,
                    $asuntoTicket,
                    "{$autorNombre}:\n{$resumen}",
                    $url
                );
                self::enviarCorreo((string)($ticket['creador_email'] ?? ''), "[RutaEx Helpdesk] Respuesta en {$codigo}", $html);
            } else {
                $destUid = (int)($ticket['id_agente_asignado'] ?? 0);
                if ($destUid > 0) {
                    self::enviarPush($destUid, "💬 Usuario respondió {$codigo}", "{$autorNombre}: {$resumen}", $url);
                    $html = self::plantillaHtml(
                        'Nueva respuesta del usuario',
                        $codigo,
                        $asuntoTicket,
                        "{$autorNombre}:\n{$resumen}",
                        $url
                    );
                    self::enviarCorreo((string)($ticket['agente_email'] ?? ''), "[RutaEx Helpdesk] Respuesta del usuario en {$codigo}", $html);
                }
            }
        } catch (\Throwable $e) {
            error_log('[HelpdeskNotifService::notificarRespuesta] ' . $e->getMessage());
        }
    }

    /**
     * Notifica al creador cuando cambia el estado del ticket (ej. resuelto, esperando respuesta).
     */
    public static function notificarCambioEstado(array $ticket, string $estadoNuevo): void
    {
        try {
            require_once __DIR__ . '/../modelo/helpdesk.php';
            $ticketId = (int)($ticket['id'] ?? 0);
            if ($ticketId <= 0 || !in_array($estadoNuevo, ['resuelto', 'esperando_usuario', 'escalado'], true)) {
                return;
            }
            $estados = HelpdeskModel::getEstadosConfig();
            $lbl = $estados[$estadoNuevo]['label'] ?? $estadoNuevo;
            $codigo = $ticket['codigo'] ?? ('#' . $ticketId);
            $url = self::obtenerUrlTicket($ticketId);
            $destUid = (int)($ticket['id_usuario_creador'] ?? 0);

            self::enviarPush($destUid, "🔔 Ticket {$codigo} → {$lbl}", (string)($ticket['asunto'] ?? ''), $url);

            if ($estadoNuevo === 'resuelto' || $estadoNuevo === 'esperando_usuario') {
                $html = self::plantillaHtml(
                    "Tu ticket cambió a: {$lbl}",
                    $codigo,
                    (string)($ticket['asunto'] ?? ''),
                    $estadoNuevo === 'resuelto'
                        ? "Hemos marcado tu reporte como resuelto. Ingresa al ticket para confirmar la solución y calificar nuestra atención, o reabrirlo si aún necesitas ayuda."
                        : "Nuestro equipo necesita una confirmación o dato adicional para continuar con tu ticket.",
                    $url
                );
                self::enviarCorreo((string)($ticket['creador_email'] ?? ''), "[RutaEx Helpdesk] {$codigo} - {$lbl}", $html);
            }
        } catch (\Throwable $e) {
            error_log('[HelpdeskNotifService::notificarCambioEstado] ' . $e->getMessage());
        }
    }
}
