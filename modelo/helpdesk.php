<?php

require_once __DIR__ . '/conexion.php';

/**
 * HelpdeskModel
 *
 * Modelo centralizado del módulo de Mesa de Ayuda / Helpdesk interno
 * y contextual por interfaz de RutaEx-Latam.
 *
 * Diseñado con degradación segura: `isInstalled()` permite que header/footer
 * verifiquen la existencia de las tablas sin romper el sistema si la migración
 * aún no se ha aplicado en algún entorno.
 */
class HelpdeskModel
{
    /** @var bool|null */
    private static $installedCache = null;

    /**
     * Verifica (con cache por request) si el módulo Helpdesk está instalado en BD.
     */
    public static function isInstalled(bool $forceRefresh = false): bool
    {
        if (!$forceRefresh && self::$installedCache !== null) {
            return self::$installedCache;
        }
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->query("SHOW TABLES LIKE 'helpdesk_tickets'");
            self::$installedCache = ($stmt && $stmt->fetchColumn() !== false);
        } catch (\Throwable $e) {
            self::$installedCache = false;
        }
        return self::$installedCache;
    }

    /**
     * Catálogo de estados del ticket con etiqueta, color y clase de badge.
     */
    public static function getEstadosConfig(): array
    {
        return [
            'abierto' => [
                'label' => 'Abierto',
                'badge' => 'bg-primary',
                'color' => '#0B4EA2',
                'soft'  => '#e0edff',
                'icon'  => 'bi-envelope-open',
            ],
            'en_progreso' => [
                'label' => 'En progreso',
                'badge' => 'bg-info text-dark',
                'color' => '#0284c7',
                'soft'  => '#e0f2fe',
                'icon'  => 'bi-gear-wide-connected',
            ],
            'esperando_usuario' => [
                'label' => 'Esperando respuesta',
                'badge' => 'bg-warning text-dark',
                'color' => '#d97706',
                'soft'  => '#fef3c7',
                'icon'  => 'bi-hourglass-split',
            ],
            'escalado' => [
                'label' => 'Escalado a TI',
                'badge' => 'bg-danger',
                'color' => '#dc2626',
                'soft'  => '#fee2e2',
                'icon'  => 'bi-arrow-up-right-circle',
            ],
            'resuelto' => [
                'label' => 'Resuelto',
                'badge' => 'bg-success',
                'color' => '#16a34a',
                'soft'  => '#dcfce7',
                'icon'  => 'bi-check-circle',
            ],
            'cerrado' => [
                'label' => 'Cerrado',
                'badge' => 'bg-secondary',
                'color' => '#64748b',
                'soft'  => '#e2e8f0',
                'icon'  => 'bi-lock',
            ],
        ];
    }

    /**
     * Catálogo de prioridades.
     */
    public static function getPrioridadesConfig(): array
    {
        return [
            'baja' => [
                'label' => 'Baja',
                'badge' => 'bg-light text-secondary border',
                'color' => '#64748b',
                'icon'  => 'bi-arrow-down-circle',
            ],
            'normal' => [
                'label' => 'Normal',
                'badge' => 'bg-info-subtle text-info-emphasis border border-info-subtle',
                'color' => '#0B4EA2',
                'icon'  => 'bi-dash-circle',
            ],
            'alta' => [
                'label' => 'Urgente',
                'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                'color' => '#FF8A00',
                'icon'  => 'bi-exclamation-circle',
            ],
            'critica' => [
                'label' => 'Crítico',
                'badge' => 'bg-danger text-white',
                'color' => '#dc2626',
                'icon'  => 'bi-fire',
            ],
        ];
    }

    /**
     * Catálogo de tipos de problema.
     */
    public static function getTiposProblemaConfig(): array
    {
        return [
            'bug_interfaz'        => ['label' => 'Error en pantalla / Bug',    'icon' => 'bi-bug',              'color' => '#dc2626'],
            'error_datos'         => ['label' => 'Error de datos / dirección', 'icon' => 'bi-database-x',       'color' => '#d97706'],
            'problema_pedido'     => ['label' => 'Problema con un pedido',     'icon' => 'bi-box-seam',         'color' => '#0B4EA2'],
            'integracion_courier' => ['label' => 'Courier / Integración API',  'icon' => 'bi-arrows-left-right','color' => '#7c3aed'],
            'consulta_uso'        => ['label' => 'Duda de uso',                'icon' => 'bi-question-circle',  'color' => '#0891b2'],
            'mejora'              => ['label' => 'Sugerencia de mejora',       'icon' => 'bi-lightbulb',        'color' => '#16a34a'],
        ];
    }

    /**
     * Respuestas rápidas (macros) para agentes de Soporte.
     */
    public static function getMacrosSoporte(): array
    {
        return [
            [
                'titulo'  => 'Recibido y en revisión',
                'mensaje' => "Hola, ya recibimos tu reporte y nuestro equipo lo está revisando en la interfaz indicada. Te actualizamos apenas tengamos novedades.",
            ],
            [
                'titulo'  => 'Solicitar captura / detalle',
                'mensaje' => "Para poder ayudarte más rápido, ¿podrías confirmarnos el número de orden exacto o adjuntar una captura del mensaje de error que te aparece?",
            ],
            [
                'titulo'  => 'Escalado a Desarrollo / TI',
                'mensaje' => "Confirmamos que se trata de una incidencia técnica. Ya lo escalamos al equipo de Desarrollo/TI con el contexto automático de tu pantalla y te avisaremos apenas quede corregido.",
            ],
            [
                'titulo'  => 'Incidente corregido',
                'mensaje' => "Listo, ya aplicamos la corrección correspondiente. Por favor actualiza la página (Ctrl+F5) y confírmanos si todo funciona correctamente.",
            ],
            [
                'titulo'  => 'Problema externo de courier',
                'mensaje' => "Revisamos la integración y el inconveniente proviene temporalmente del servicio del courier externo. Ya estamos dando seguimiento y reintentaremos la sincronización en cuanto esté estable.",
            ],
        ];
    }

    /**
     * Traduce un módulo técnico a su nombre legible en español.
     */
    public static function resolverNombreModulo(string $modulo): string
    {
        $map = [
            'dashboard'          => 'Dashboard',
            'pedidos'            => 'Pedidos',
            'logistica'          => 'Logística',
            'seguimiento'        => 'Seguimiento',
            'forwarding'         => 'Forwarding',
            'webhooks'           => 'Webhooks',
            'crm'                => 'CRM Relay',
            'productos'          => 'Productos',
            'categorias'         => 'Categorías',
            'stock'              => 'Inventario / Stock',
            'codigos_postales'   => 'Códigos Postales',
            'paises'             => 'Países',
            'departamentos'      => 'Departamentos',
            'municipios'         => 'Municipios',
            'barrios'            => 'Barrios',
            'monedas'            => 'Monedas',
            'usuarios'           => 'Usuarios',
            'auditoria'          => 'Auditoría',
            'helpdesk'           => 'Mesa de Ayuda',
            'general'            => 'General',
        ];
        $m = strtolower(trim($modulo));
        return $map[$m] ?? ucwords(str_replace(['_', '-'], ' ', $m));
    }

    /**
     * Traduce una ruta de interfaz (ej. 'pedidos/editar') a un nombre legible.
     */
    public static function resolverNombreInterfaz(string $interfaz): string
    {
        $clean = trim($interfaz, '/ ');
        if ($clean === '' || $clean === 'general') {
            return 'Plataforma General';
        }
        $parts = array_values(array_filter(explode('/', $clean), fn($p) => $p !== ''));
        // Quitar IDs numéricos finales para agrupar interfaces consistentemente
        $normParts = [];
        foreach ($parts as $i => $seg) {
            if ($i >= 2 && ctype_digit($seg)) {
                continue;
            }
            $normParts[] = $seg;
        }

        $accionesMap = [
            'index'                => 'Inicio',
            'listar'               => 'Listado',
            'crear'                => 'Crear',
            'editar'               => 'Editar',
            'ver'                  => 'Detalle',
            'perfil'               => 'Mi Perfil',
            'dashboard'            => 'Dashboard',
            'crearPedido'          => 'Nuevo Pedido',
            'etiquetas'            => 'Etiquetas',
            'reportes'             => 'Reportes',
            'cambiarEstados'       => 'Cambiar Estados',
            'admin_tracking'       => 'Tracking de Estados',
            'notificaciones'       => 'Notificaciones',
            'integraciones'        => 'Integraciones',
            'integraciones_crear'  => 'Nueva Integración',
            'integraciones_editar' => 'Editar Integración',
            'monitor'              => 'Monitor Worker',
            'logs'                 => 'Logs',
            'reglas'               => 'Reglas',
            'mapeos'               => 'Mapeos',
            'proveedores'          => 'Proveedores',
            'webhooks'             => 'Webhooks',
            'resumen_stock'        => 'Resumen Stock',
            'kardex'               => 'Kardex',
            'movimientos'          => 'Movimientos',
            'saldo'                => 'Saldo por Producto',
            'inventario_periodo'   => 'Inventario Período',
            'historial'            => 'Historial',
            'accesos'              => 'Hist. Accesos',
            'informes'             => 'Informes',
            'estatus'              => 'Estatus de Órdenes',
            'region'               => 'Por Región',
            'producto'             => 'Por Producto',
            'semana'               => 'Tendencia Semanal',
            'pedidos_semanales'    => 'Pedidos Semanales',
            'metricas'             => 'Errores por Interfaz',
            'api_doc'              => 'Documentación API',
        ];

        $labels = [];
        foreach ($normParts as $idx => $seg) {
            if ($idx === 0) {
                $labels[] = self::resolverNombreModulo($seg);
            } else {
                $segClean = preg_replace('/\.php$/i', '', $seg);
                $labels[] = $accionesMap[$segClean] ?? ucwords(str_replace(['_', '-'], ' ', $segClean));
            }
        }

        return implode(' → ', $labels);
    }

    /**
     * Normaliza una ruta de interfaz removiendo IDs numéricos para analítica agrupada.
     * Ej: 'pedidos/ver/1234' -> 'pedidos/ver'
     */
    public static function normalizarInterfazKey(string $enlace): string
    {
        $clean = trim($enlace, '/ ');
        if ($clean === '') {
            return 'general';
        }
        $parts = array_values(array_filter(explode('/', $clean), fn($p) => $p !== ''));
        $out = [];
        foreach ($parts as $i => $seg) {
            if ($i >= 2 && ctype_digit($seg)) {
                break;
            }
            $seg = preg_replace('/[^a-zA-Z0-9_\-]/', '', $seg);
            if ($seg !== '') {
                $out[] = strtolower($seg);
            }
            if (count($out) >= 3) {
                break;
            }
        }
        return !empty($out) ? implode('/', $out) : 'general';
    }

    /**
     * Catálogo de interfaces reales de RutaEx-Latam agrupadas por módulo,
     * usado para que el usuario pueda cambiar la pantalla afectada al reportar.
     */
    public static function obtenerCatalogoInterfaces(): array
    {
        return [
            ['grupo' => 'Pedidos', 'modulo' => 'pedidos', 'interfaz' => 'pedidos/listar', 'nombre' => 'Pedidos → Listado'],
            ['grupo' => 'Pedidos', 'modulo' => 'pedidos', 'interfaz' => 'pedidos/crearPedido', 'nombre' => 'Pedidos → Nuevo Pedido'],
            ['grupo' => 'Pedidos', 'modulo' => 'pedidos', 'interfaz' => 'pedidos/editar', 'nombre' => 'Pedidos → Editar'],
            ['grupo' => 'Pedidos', 'modulo' => 'pedidos', 'interfaz' => 'pedidos/ver', 'nombre' => 'Pedidos → Detalle'],
            ['grupo' => 'Pedidos', 'modulo' => 'pedidos', 'interfaz' => 'pedidos/etiquetas', 'nombre' => 'Pedidos → Etiquetas'],
            ['grupo' => 'Pedidos', 'modulo' => 'pedidos', 'interfaz' => 'pedidos/reportes', 'nombre' => 'Pedidos → Reportes'],
            ['grupo' => 'Logística', 'modulo' => 'logistica', 'interfaz' => 'logistica/dashboard', 'nombre' => 'Logística → Dashboard'],
            ['grupo' => 'Logística', 'modulo' => 'logistica', 'interfaz' => 'logistica/ver', 'nombre' => 'Logística → Detalle'],
            ['grupo' => 'Logística', 'modulo' => 'logistica', 'interfaz' => 'logistica/notificaciones', 'nombre' => 'Logística → Notificaciones'],
            ['grupo' => 'Seguimiento', 'modulo' => 'seguimiento', 'interfaz' => 'seguimiento/admin_tracking', 'nombre' => 'Seguimiento → Tracking de Estados'],
            ['grupo' => 'Seguimiento', 'modulo' => 'seguimiento', 'interfaz' => 'seguimiento/listar', 'nombre' => 'Seguimiento → Listado / Escáner'],
            ['grupo' => 'Integraciones', 'modulo' => 'forwarding', 'interfaz' => 'forwarding', 'nombre' => 'Forwarding'],
            ['grupo' => 'Integraciones', 'modulo' => 'forwarding', 'interfaz' => 'forwarding/logs', 'nombre' => 'Forwarding → Logs'],
            ['grupo' => 'Integraciones', 'modulo' => 'forwarding', 'interfaz' => 'forwarding/reglas', 'nombre' => 'Forwarding → Reglas'],
            ['grupo' => 'Integraciones', 'modulo' => 'webhooks', 'interfaz' => 'webhooks', 'nombre' => 'Webhooks'],
            ['grupo' => 'CRM Relay', 'modulo' => 'crm', 'interfaz' => 'crm/dashboard', 'nombre' => 'CRM Relay → Dashboard'],
            ['grupo' => 'CRM Relay', 'modulo' => 'crm', 'interfaz' => 'crm/listar', 'nombre' => 'CRM Relay → Leads'],
            ['grupo' => 'CRM Relay', 'modulo' => 'crm', 'interfaz' => 'crm/notificaciones', 'nombre' => 'CRM Relay → Notificaciones'],
            ['grupo' => 'CRM Relay', 'modulo' => 'crm', 'interfaz' => 'crm/integraciones', 'nombre' => 'CRM Relay → Integraciones'],
            ['grupo' => 'CRM Relay', 'modulo' => 'crm', 'interfaz' => 'crm/monitor', 'nombre' => 'CRM Relay → Monitor Worker'],
            ['grupo' => 'Inventario', 'modulo' => 'productos', 'interfaz' => 'productos/listar', 'nombre' => 'Productos → Listado'],
            ['grupo' => 'Inventario', 'modulo' => 'stock', 'interfaz' => 'stock/resumen_stock', 'nombre' => 'Inventario → Resumen Stock'],
            ['grupo' => 'Inventario', 'modulo' => 'stock', 'interfaz' => 'stock/kardex', 'nombre' => 'Inventario → Kardex'],
            ['grupo' => 'Inventario', 'modulo' => 'stock', 'interfaz' => 'stock/movimientos', 'nombre' => 'Inventario → Movimientos'],
            ['grupo' => 'Geografía', 'modulo' => 'codigos_postales', 'interfaz' => 'codigos_postales', 'nombre' => 'Códigos Postales'],
            ['grupo' => 'Sistema', 'modulo' => 'dashboard', 'interfaz' => 'dashboard', 'nombre' => 'Dashboard'],
            ['grupo' => 'Sistema', 'modulo' => 'usuarios', 'interfaz' => 'usuarios/listar', 'nombre' => 'Usuarios → Listado'],
            ['grupo' => 'Sistema', 'modulo' => 'helpdesk', 'interfaz' => 'helpdesk', 'nombre' => 'Mesa de Ayuda'],
            ['grupo' => 'Sistema', 'modulo' => 'general', 'interfaz' => 'general', 'nombre' => 'Plataforma General / Otra pantalla'],
        ];
    }

    /**
     * Sanitiza HTML enriquecido de descripciones/mensajes con whitelist estricta (XSS-safe).
     * Si el texto no tiene etiquetas HTML, lo devuelve intacto sin alterar.
     */
    public static function sanitizarHtmlMensaje(string $raw): string
    {
        $raw = str_ireplace(['&nbsp;', "\xC2\xA0"], ' ', $raw);
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (strip_tags($raw) === $raw) {
            return trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (!class_exists('DOMDocument')) {
            return trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $allowedTags = [
            'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'del',
            'ul', 'ol', 'li', 'blockquote', 'code', 'pre', 'a', 'div', 'span',
        ];
        $dropWithContent = [
            'script', 'style', 'iframe', 'object', 'embed', 'svg',
            'form', 'input', 'textarea', 'button', 'link', 'meta', 'img',
        ];

        $prevErrors = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $wrapped = '<?xml encoding="utf-8" ?><div id="__rxhd_root__">' . $raw . '</div>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        $root = $dom->getElementById('__rxhd_root__');
        if (!$root) {
            $root = null;
            foreach ($dom->getElementsByTagName('div') as $d) {
                if ($d->getAttribute('id') === '__rxhd_root__') {
                    $root = $d;
                    break;
                }
            }
        }
        if (!$root) {
            return trim(strip_tags($raw));
        }

        $cleanNode = static function (\DOMNode $node) use (&$cleanNode, $allowedTags, $dropWithContent, $dom): void {
            $children = iterator_to_array($node->childNodes);
            foreach ($children as $child) {
                if ($child->nodeType === XML_COMMENT_NODE) {
                    $node->removeChild($child);
                    continue;
                }
                if ($child->nodeType !== XML_ELEMENT_NODE) {
                    continue;
                }
                /** @var \DOMElement $child */
                $tag = strtolower($child->tagName);

                if (in_array($tag, $dropWithContent, true)) {
                    $node->removeChild($child);
                    continue;
                }

                // Limpiar hijos primero
                $cleanNode($child);

                if (!in_array($tag, $allowedTags, true)) {
                    // Desenvolver etiqueta desconocida conservando solo sus nodos hijos
                    $grandChildren = iterator_to_array($child->childNodes);
                    foreach ($grandChildren as $gc) {
                        $node->insertBefore($gc, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }

                // Eliminar todos los atributos excepto href seguro en <a>
                $safeHref = null;
                if ($tag === 'a' && $child->hasAttribute('href')) {
                    $candidate = trim((string)$child->getAttribute('href'));
                    if (
                        $candidate !== '' &&
                        (str_starts_with($candidate, 'http://') ||
                         str_starts_with($candidate, 'https://') ||
                         str_starts_with($candidate, '/'))
                    ) {
                        $safeHref = $candidate;
                    }
                }

                $attrs = iterator_to_array($child->attributes);
                foreach ($attrs as $attr) {
                    $child->removeAttribute($attr->nodeName);
                }

                if ($tag === 'a' && $safeHref !== null) {
                    $child->setAttribute('href', $safeHref);
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
            }
        };

        $cleanNode($root);

        $out = '';
        foreach ($root->childNodes as $c) {
            $out .= $dom->saveHTML($c);
        }
        $out = str_ireplace(['&nbsp;', "\xC2\xA0"], ' ', $out);
        return trim($out);
    }

    /**
     * Convierte HTML enriquecido (o texto plano) a texto plano limpio para validaciones,
     * notificaciones Web Push y extractos de correo.
     */
    public static function extraerTextoPlano(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $normalized = preg_replace('/<\s*br\s*\/?>/i', "\n", $html);
        $normalized = preg_replace('/<\/\s*(p|div|li|blockquote|pre|tr|h[1-6])\s*>/i', "\n", (string)$normalized);
        $plain = strip_tags((string)$normalized);
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace("/\r\n|\r/", "\n", $plain);
        $plain = preg_replace("/[ \t]+/", " ", (string)$plain);
        $plain = preg_replace("/\n{3,}/", "\n\n", (string)$plain);
        return trim((string)$plain);
    }

    /**
     * Renderiza un mensaje guardado (texto plano histórico o HTML enriquecido) de forma XSS-safe.
     */
    public static function renderMensajeHtml(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        if (!preg_match('/<(p|br|strong|b|em|i|u|s|del|ul|ol|li|blockquote|code|pre|a|div|span)(\s|>|\/)/i', $stored)) {
            $normalized = str_ireplace(['&nbsp;', "\xC2\xA0"], ' ', $stored);
            $normalized = trim($normalized);
            return nl2br(htmlspecialchars($normalized, ENT_QUOTES, 'UTF-8'));
        }
        return self::sanitizarHtmlMensaje($stored);
    }

    /**
     * Obtiene categorías activas; si se pasa $modulo, las coincidentes aparecen primero.
     */
    public static function obtenerCategorias(?string $modulo = null): array
    {
        if (!self::isInstalled()) {
            return [];
        }
        try {
            $db = (new Conexion())->conectar();
            if ($modulo !== null && $modulo !== '') {
                $stmt = $db->prepare("
                    SELECT *
                    FROM helpdesk_categorias
                    WHERE activo = 1
                    ORDER BY
                        CASE
                            WHEN modulo_asociado = :m1 THEN 0
                            WHEN modulo_asociado = 'general' THEN 1
                            ELSE 2
                        END ASC,
                        orden ASC,
                        id ASC
                ");
                $stmt->execute([':m1' => strtolower($modulo)]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
            $stmt = $db->query("
                SELECT *
                FROM helpdesk_categorias
                WHERE activo = 1
                ORDER BY orden ASC, id ASC
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::obtenerCategorias] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Lista agentes activos con rol Soporte o Administrador.
     */
    public static function obtenerAgentesSoporte(): array
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->query("
                SELECT DISTINCT u.id, u.nombre, u.email,
                       GROUP_CONCAT(DISTINCT r.nombre_rol ORDER BY r.id SEPARATOR ', ') AS roles
                FROM usuarios u
                INNER JOIN usuarios_roles ur ON ur.id_usuario = u.id
                INNER JOIN roles r ON r.id = ur.id_rol
                WHERE COALESCE(u.activo, 1) = 1
                  AND r.nombre_rol IN ('Soporte', 'Administrador')
                GROUP BY u.id, u.nombre, u.email
                ORDER BY u.nombre ASC
            ");
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::obtenerAgentesSoporte] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Crea un ticket nuevo con código único HD-YYYY-NNNNN y SLA calculado.
     */
    public static function crearTicket(array $datos): array
    {
        $db = (new Conexion())->conectar();

        $idCategoria = !empty($datos['id_categoria']) ? (int)$datos['id_categoria'] : null;
        $slaRespMin = 120;
        $slaResMin  = 1440;
        $idAgenteDefault = null;

        if ($idCategoria) {
            $stmtCat = $db->prepare("SELECT * FROM helpdesk_categorias WHERE id = :id LIMIT 1");
            $stmtCat->execute([':id' => $idCategoria]);
            $cat = $stmtCat->fetch(PDO::FETCH_ASSOC);
            if ($cat) {
                $slaRespMin = max(15, (int)$cat['sla_respuesta_min']);
                $slaResMin  = max(60, (int)$cat['sla_resolucion_min']);
                if (!empty($cat['id_agente_default'])) {
                    $idAgenteDefault = (int)$cat['id_agente_default'];
                }
                if (empty($datos['prioridad']) && !empty($cat['prioridad_default'])) {
                    $datos['prioridad'] = $cat['prioridad_default'];
                }
            } else {
                $idCategoria = null;
            }
        }

        $prioridadesValidas = array_keys(self::getPrioridadesConfig());
        $prioRaw = (string)($datos['prioridad'] ?? 'normal');
        $prioridad = in_array($prioRaw, $prioridadesValidas, true)
            ? $prioRaw
            : 'normal';

        // Ajustar SLA si el usuario marcó crítico manualmente
        if ($prioridad === 'critica') {
            $slaRespMin = min($slaRespMin, 30);
            $slaResMin  = min($slaResMin, 360);
        } elseif ($prioridad === 'alta') {
            $slaRespMin = min($slaRespMin, 60);
            $slaResMin  = min($slaResMin, 720);
        }

        $tiposValidos = array_keys(self::getTiposProblemaConfig());
        $tipoRaw = (string)($datos['tipo_problema'] ?? 'bug_interfaz');
        $tipoProblema = in_array($tipoRaw, $tiposValidos, true)
            ? $tipoRaw
            : 'bug_interfaz';

        $modulo = strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($datos['modulo'] ?? 'general')));
        if ($modulo === '') {
            $modulo = 'general';
        }
        $interfaz = self::normalizarInterfazKey((string)($datos['interfaz'] ?? $modulo));
        $interfazNombre = trim((string)($datos['interfaz_nombre'] ?? ''));
        if ($interfazNombre === '') {
            $interfazNombre = self::resolverNombreInterfaz($interfaz);
        }

        $slaRespLimite = date('Y-m-d H:i:s', time() + ($slaRespMin * 60));
        $slaResLimite  = date('Y-m-d H:i:s', time() + ($slaResMin * 60));

        $contextoJson = null;
        if (isset($datos['contexto_tecnico'])) {
            $contextoJson = is_string($datos['contexto_tecnico'])
                ? $datos['contexto_tecnico']
                : json_encode($datos['contexto_tecnico'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        $tempCodigo = 'TMP-' . bin2hex(random_bytes(6));

        $db->beginTransaction();
        try {
            $sql = "
                INSERT INTO helpdesk_tickets (
                    codigo, id_usuario_creador, rol_creador, id_agente_asignado, id_categoria,
                    asunto, descripcion, tipo_problema, estado, prioridad,
                    modulo, interfaz, interfaz_nombre, url_origen,
                    entidad_tipo, entidad_id, numero_orden_ref, contexto_tecnico,
                    ultimo_mensaje_de, leido_por_usuario, leido_por_soporte,
                    sla_respuesta_limite, sla_resolucion_limite
                ) VALUES (
                    :codigo, :id_usuario_creador, :rol_creador, :id_agente_asignado, :id_categoria,
                    :asunto, :descripcion, :tipo_problema, 'abierto', :prioridad,
                    :modulo, :interfaz, :interfaz_nombre, :url_origen,
                    :entidad_tipo, :entidad_id, :numero_orden_ref, :contexto_tecnico,
                    'usuario', 1, 0,
                    :sla_resp, :sla_res
                )
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute([
                ':codigo'             => $tempCodigo,
                ':id_usuario_creador' => (int)$datos['id_usuario_creador'],
                ':rol_creador'        => mb_substr((string)($datos['rol_creador'] ?? ''), 0, 120) ?: null,
                ':id_agente_asignado' => $idAgenteDefault,
                ':id_categoria'       => $idCategoria,
                ':asunto'             => mb_substr(trim((string)$datos['asunto']), 0, 200),
                ':descripcion'        => self::sanitizarHtmlMensaje((string)$datos['descripcion']),
                ':tipo_problema'      => $tipoProblema,
                ':prioridad'          => $prioridad,
                ':modulo'             => mb_substr($modulo, 0, 60),
                ':interfaz'           => mb_substr($interfaz, 0, 160),
                ':interfaz_nombre'    => mb_substr($interfazNombre, 0, 160),
                ':url_origen'         => mb_substr((string)($datos['url_origen'] ?? ''), 0, 500) ?: null,
                ':entidad_tipo'       => mb_substr((string)($datos['entidad_tipo'] ?? ''), 0, 40) ?: null,
                ':entidad_id'         => !empty($datos['entidad_id']) ? (int)$datos['entidad_id'] : null,
                ':numero_orden_ref'   => mb_substr(trim((string)($datos['numero_orden_ref'] ?? '')), 0, 80) ?: null,
                ':contexto_tecnico'   => $contextoJson,
                ':sla_resp'           => $slaRespLimite,
                ':sla_res'            => $slaResLimite,
            ]);

            $ticketId = (int)$db->lastInsertId();
            $codigo = sprintf('HD-%s-%05d', date('Y'), $ticketId);

            $stmtUp = $db->prepare("UPDATE helpdesk_tickets SET codigo = :codigo WHERE id = :id");
            $stmtUp->execute([':codigo' => $codigo, ':id' => $ticketId]);

            // Evento inicial del sistema si fue autoasignado
            if ($idAgenteDefault) {
                $stmtMsg = $db->prepare("
                    INSERT INTO helpdesk_mensajes (id_ticket, id_usuario, mensaje, es_nota_interna, es_sistema)
                    VALUES (:t, NULL, :m, 0, 1)
                ");
                $stmtMsg->execute([
                    ':t' => $ticketId,
                    ':m' => 'Ticket asignado automáticamente según la categoría seleccionada.',
                ]);
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // Auditoría no bloqueante
        try {
            if (file_exists(__DIR__ . '/auditoria.php')) {
                require_once __DIR__ . '/auditoria.php';
                AuditoriaModel::registrar(
                    'helpdesk_tickets',
                    $ticketId,
                    'crear',
                    (int)$datos['id_usuario_creador'],
                    null,
                    [
                        'codigo'        => $codigo,
                        'modulo'        => $modulo,
                        'interfaz'      => $interfaz,
                        'prioridad'     => $prioridad,
                        'tipo_problema' => $tipoProblema,
                    ]
                );
            }
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::crearTicket] auditoria error: ' . $e->getMessage());
        }

        return [
            'id'     => $ticketId,
            'codigo' => $codigo,
        ];
    }

    /**
     * Obtiene un ticket por ID enriquecido con nombres de usuarios, categoría y pedido vinculado.
     */
    public static function obtenerTicketPorId(int $id): ?array
    {
        if (!self::isInstalled() || $id <= 0) {
            return null;
        }
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT t.*,
                       u.nombre AS creador_nombre,
                       u.email  AS creador_email,
                       u.telefono AS creador_telefono,
                       a.nombre AS agente_nombre,
                       a.email  AS agente_email,
                       c.nombre AS categoria_nombre,
                       c.icono  AS categoria_icono,
                       c.slug   AS categoria_slug
                FROM helpdesk_tickets t
                LEFT JOIN usuarios u ON u.id = t.id_usuario_creador
                LEFT JOIN usuarios a ON a.id = t.id_agente_asignado
                LEFT JOIN helpdesk_categorias c ON c.id = t.id_categoria
                WHERE t.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $id]);
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ticket) {
                return null;
            }

            // Resolver contexto JSON
            if (!empty($ticket['contexto_tecnico']) && is_string($ticket['contexto_tecnico'])) {
                $decoded = json_decode($ticket['contexto_tecnico'], true);
                $ticket['contexto_tecnico_arr'] = is_array($decoded) ? $decoded : [];
            } else {
                $ticket['contexto_tecnico_arr'] = [];
            }

            // Intentar resolver pedido vinculado si aplica
            $ticket['pedido_vinculado'] = null;
            try {
                if (($ticket['entidad_tipo'] ?? '') === 'pedido' && !empty($ticket['entidad_id'])) {
                    $stP = $db->prepare("
                        SELECT p.id, p.numero_orden, p.destinatario, ep.nombre_estado
                        FROM pedidos p
                        LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                        WHERE p.id = :pid
                        LIMIT 1
                    ");
                    $stP->execute([':pid' => (int)$ticket['entidad_id']]);
                    $ticket['pedido_vinculado'] = $stP->fetch(PDO::FETCH_ASSOC) ?: null;
                } elseif (!empty($ticket['numero_orden_ref'])) {
                    $ordClean = ltrim(trim((string)$ticket['numero_orden_ref']), '#');
                    $stP = $db->prepare("
                        SELECT p.id, p.numero_orden, p.destinatario, ep.nombre_estado
                        FROM pedidos p
                        LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                        WHERE p.numero_orden = :ord
                        LIMIT 1
                    ");
                    $stP->execute([':ord' => $ordClean]);
                    $ticket['pedido_vinculado'] = $stP->fetch(PDO::FETCH_ASSOC) ?: null;
                }
            } catch (\Throwable $e) {
                $ticket['pedido_vinculado'] = null;
            }

            return $ticket;
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::obtenerTicketPorId] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Lista tickets con filtros avanzados.
     * SEGURIDAD: si !$esSoporte, SIEMPRE restringe a t.id_usuario_creador = $userId.
     */
    public static function listarTickets(array $filtros, bool $esSoporte, int $userId, int $limit = 50, int $offset = 0): array
    {
        if (!self::isInstalled()) {
            return ['items' => [], 'total' => 0];
        }

        $where = ['1 = 1'];
        $params = [];

        if (!$esSoporte) {
            $where[] = 't.id_usuario_creador = :owner_uid';
            $params[':owner_uid'] = $userId;
        }

        if (!empty($filtros['estado'])) {
            if ($filtros['estado'] === 'activos') {
                $where[] = "t.estado IN ('abierto','en_progreso','esperando_usuario','escalado')";
            } else {
                $where[] = 't.estado = :estado';
                $params[':estado'] = $filtros['estado'];
            }
        }

        if (!empty($filtros['prioridad'])) {
            $where[] = 't.prioridad = :prioridad';
            $params[':prioridad'] = $filtros['prioridad'];
        }

        if (!empty($filtros['modulo'])) {
            $where[] = 't.modulo = :modulo';
            $params[':modulo'] = strtolower($filtros['modulo']);
        }

        if (!empty($filtros['interfaz'])) {
            $where[] = 't.interfaz = :interfaz';
            $params[':interfaz'] = self::normalizarInterfazKey($filtros['interfaz']);
        }

        if (!empty($filtros['tipo_problema'])) {
            $where[] = 't.tipo_problema = :tipo_problema';
            $params[':tipo_problema'] = $filtros['tipo_problema'];
        }

        if ($esSoporte) {
            if (!empty($filtros['sin_asignar'])) {
                $where[] = "t.id_agente_asignado IS NULL AND t.estado NOT IN ('resuelto','cerrado')";
            } elseif (!empty($filtros['id_agente_asignado'])) {
                if ($filtros['id_agente_asignado'] === 'mio') {
                    $where[] = 't.id_agente_asignado = :agente_mio';
                    $params[':agente_mio'] = $userId;
                } else {
                    $where[] = 't.id_agente_asignado = :id_agente';
                    $params[':id_agente'] = (int)$filtros['id_agente_asignado'];
                }
            }

            if (!empty($filtros['rol_filtro'])) {
                switch ($filtros['rol_filtro']) {
                    case 'crm':
                        $where[] = "t.rol_creador LIKE '%CRM%'";
                        break;
                    case 'cliente':
                        $where[] = "t.rol_creador LIKE '%Cliente%' AND t.rol_creador NOT LIKE '%CRM%'";
                        break;
                    case 'proveedor':
                        $where[] = "t.rol_creador LIKE '%Proveedor%' AND t.rol_creador NOT LIKE '%CRM%'";
                        break;
                    case 'interno':
                        $where[] = "(t.rol_creador LIKE '%Administrador%' OR t.rol_creador LIKE '%Soporte%' OR t.rol_creador LIKE '%Repartidor%' OR t.rol_creador LIKE '%Vendedor%')";
                        break;
                }
            }
        }

        if (!empty($filtros['buscar'])) {
            $q = '%' . trim((string)$filtros['buscar']) . '%';
            $where[] = '(t.codigo LIKE :q1 OR t.asunto LIKE :q2 OR t.interfaz LIKE :q3 OR t.interfaz_nombre LIKE :q4 OR t.numero_orden_ref LIKE :q5 OR u.nombre LIKE :q6)';
            $params[':q1'] = $q;
            $params[':q2'] = $q;
            $params[':q3'] = $q;
            $params[':q4'] = $q;
            $params[':q5'] = $q;
            $params[':q6'] = $q;
        }

        $whereSql = implode(' AND ', $where);
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        try {
            $db = (new Conexion())->conectar();

            $sqlCount = "
                SELECT COUNT(*)
                FROM helpdesk_tickets t
                LEFT JOIN usuarios u ON u.id = t.id_usuario_creador
                WHERE $whereSql
            ";
            $stCount = $db->prepare($sqlCount);
            $stCount->execute($params);
            $total = (int)$stCount->fetchColumn();

            $sql = "
                SELECT t.*,
                       u.nombre AS creador_nombre,
                       a.nombre AS agente_nombre,
                       c.nombre AS categoria_nombre,
                       c.icono  AS categoria_icono,
                       (SELECT COUNT(*) FROM helpdesk_mensajes m
                        WHERE m.id_ticket = t.id AND m.es_sistema = 0 " . ($esSoporte ? '' : 'AND m.es_nota_interna = 0') . ") AS total_mensajes,
                       (SELECT COUNT(*) FROM helpdesk_adjuntos ad WHERE ad.id_ticket = t.id) AS total_adjuntos
                FROM helpdesk_tickets t
                LEFT JOIN usuarios u ON u.id = t.id_usuario_creador
                LEFT JOIN usuarios a ON a.id = t.id_agente_asignado
                LEFT JOIN helpdesk_categorias c ON c.id = t.id_categoria
                WHERE $whereSql
                ORDER BY
                    CASE
                        WHEN t.estado IN ('resuelto','cerrado') THEN 2
                        WHEN t.prioridad = 'critica' THEN 0
                        ELSE 1
                    END ASC,
                    t.updated_at DESC
                LIMIT $limit OFFSET $offset
            ";
            $st = $db->prepare($sql);
            $st->execute($params);
            $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            return ['items' => $items, 'total' => $total];
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::listarTickets] ' . $e->getMessage());
            return ['items' => [], 'total' => 0];
        }
    }

    /**
     * Obtiene los mensajes de un ticket.
     * Si $incluirNotasInternas es false, NUNCA retorna notas internas.
     */
    public static function obtenerMensajes(int $ticketId, bool $incluirNotasInternas): array
    {
        if (!self::isInstalled() || $ticketId <= 0) {
            return [];
        }
        try {
            $db = (new Conexion())->conectar();
            $extra = $incluirNotasInternas ? '' : 'AND m.es_nota_interna = 0';
            $stmt = $db->prepare("
                SELECT m.*,
                       u.nombre AS autor_nombre,
                       u.email  AS autor_email
                FROM helpdesk_mensajes m
                LEFT JOIN usuarios u ON u.id = m.id_usuario
                WHERE m.id_ticket = :tid
                  $extra
                ORDER BY m.created_at ASC, m.id ASC
            ");
            $stmt->execute([':tid' => $ticketId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::obtenerMensajes] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Agrega un mensaje, nota interna o evento de sistema y actualiza banderas de lectura.
     */
    public static function agregarMensaje(
        int $ticketId,
        ?int $userId,
        string $mensaje,
        bool $esNotaInterna = false,
        bool $esSistema = false,
        bool $esDeSoporte = false
    ): int {
        $db = (new Conexion())->conectar();

        $stmt = $db->prepare("
            INSERT INTO helpdesk_mensajes (id_ticket, id_usuario, mensaje, es_nota_interna, es_sistema)
            VALUES (:tid, :uid, :msg, :interno, :sistema)
        ");
        $stmt->execute([
            ':tid'     => $ticketId,
            ':uid'     => $userId,
            ':msg'     => $esSistema ? trim($mensaje) : self::sanitizarHtmlMensaje($mensaje),
            ':interno' => $esNotaInterna ? 1 : 0,
            ':sistema' => $esSistema ? 1 : 0,
        ]);
        $msgId = (int)$db->lastInsertId();

        // Las notas internas y mensajes de sistema no disparan "no leído" para el usuario
        if (!$esSistema && !$esNotaInterna) {
            $stT = $db->prepare("SELECT estado, primera_respuesta_at, id_agente_asignado FROM helpdesk_tickets WHERE id = :id LIMIT 1");
            $stT->execute([':id' => $ticketId]);
            $actual = $stT->fetch(PDO::FETCH_ASSOC);

            if ($actual) {
                $sets = ["updated_at = NOW()"];
                $params = [':id' => $ticketId];

                if ($esDeSoporte) {
                    $sets[] = "ultimo_mensaje_de = 'soporte'";
                    $sets[] = "leido_por_usuario = 0";
                    $sets[] = "leido_por_soporte = 1";
                    if (empty($actual['primera_respuesta_at'])) {
                        $sets[] = "primera_respuesta_at = NOW()";
                    }
                    if (empty($actual['id_agente_asignado']) && $userId) {
                        $sets[] = "id_agente_asignado = :ag";
                        $params[':ag'] = $userId;
                    }
                    if ($actual['estado'] === 'abierto') {
                        $sets[] = "estado = 'en_progreso'";
                    }
                } else {
                    $sets[] = "ultimo_mensaje_de = 'usuario'";
                    $sets[] = "leido_por_usuario = 1";
                    $sets[] = "leido_por_soporte = 0";
                    if ($actual['estado'] === 'esperando_usuario') {
                        $sets[] = "estado = 'en_progreso'";
                        $db->prepare("
                            INSERT INTO helpdesk_mensajes (id_ticket, id_usuario, mensaje, es_nota_interna, es_sistema)
                            VALUES (:tid, NULL, 'El usuario respondió; el ticket volvió automáticamente a En progreso.', 0, 1)
                        ")->execute([':tid' => $ticketId]);
                    }
                }

                $db->prepare("UPDATE helpdesk_tickets SET " . implode(', ', $sets) . " WHERE id = :id")->execute($params);
            }
        } else {
            $db->prepare("UPDATE helpdesk_tickets SET updated_at = NOW() WHERE id = :id")->execute([':id' => $ticketId]);
        }

        return $msgId;
    }

    /**
     * Marca un ticket como leído para el perfil actual.
     */
    public static function marcarTicketLeido(int $ticketId, bool $esSoporte): void
    {
        if (!self::isInstalled() || $ticketId <= 0) {
            return;
        }
        try {
            $db = (new Conexion())->conectar();
            $col = $esSoporte ? 'leido_por_soporte' : 'leido_por_usuario';
            $stmt = $db->prepare("UPDATE helpdesk_tickets SET `$col` = 1 WHERE id = :id AND `$col` = 0");
            $stmt->execute([':id' => $ticketId]);
        } catch (\Throwable $e) {
            // Silencioso
        }
    }

    /**
     * Actualiza estado, prioridad, agente, categoría o tipo de problema y registra trazabilidad.
     */
    public static function actualizarTicket(int $ticketId, array $cambios, int $actorId): array
    {
        $actual = self::obtenerTicketPorId($ticketId);
        if (!$actual) {
            return ['success' => false, 'message' => 'Ticket no encontrado.'];
        }

        $db = (new Conexion())->conectar();
        $estadosCfg = self::getEstadosConfig();
        $priorCfg   = self::getPrioridadesConfig();
        $tiposCfg   = self::getTiposProblemaConfig();

        $sets = [];
        $params = [':id' => $ticketId];
        $notasSistema = [];
        $estadoCambio = null;

        if (isset($cambios['estado']) && isset($estadosCfg[$cambios['estado']]) && $cambios['estado'] !== $actual['estado']) {
            $nuevoEstado = $cambios['estado'];
            $sets[] = 'estado = :estado';
            $params[':estado'] = $nuevoEstado;
            $estadoCambio = $nuevoEstado;

            if ($nuevoEstado === 'resuelto') {
                $sets[] = 'resuelto_at = NOW()';
                $sets[] = 'leido_por_usuario = 0';
            } elseif ($nuevoEstado === 'cerrado') {
                $sets[] = 'cerrado_at = NOW()';
                if (empty($actual['resuelto_at'])) {
                    $sets[] = 'resuelto_at = NOW()';
                }
            } elseif (in_array($actual['estado'], ['resuelto', 'cerrado'], true)) {
                $sets[] = 'resuelto_at = NULL';
                $sets[] = 'cerrado_at = NULL';
            }

            if ($nuevoEstado === 'esperando_usuario') {
                $sets[] = 'leido_por_usuario = 0';
            }

            $lblAnt = $estadosCfg[$actual['estado']]['label'] ?? $actual['estado'];
            $lblNvo = $estadosCfg[$nuevoEstado]['label'] ?? $nuevoEstado;
            $notasSistema[] = "Estado cambiado de «{$lblAnt}» a «{$lblNvo}».";
        }

        if (isset($cambios['prioridad']) && isset($priorCfg[$cambios['prioridad']]) && $cambios['prioridad'] !== $actual['prioridad']) {
            $sets[] = 'prioridad = :prioridad';
            $params[':prioridad'] = $cambios['prioridad'];
            $lblAnt = $priorCfg[$actual['prioridad']]['label'] ?? $actual['prioridad'];
            $lblNvo = $priorCfg[$cambios['prioridad']]['label'] ?? $cambios['prioridad'];
            $notasSistema[] = "Prioridad cambiada de «{$lblAnt}» a «{$lblNvo}».";
        }

        if (isset($cambios['tipo_problema']) && isset($tiposCfg[$cambios['tipo_problema']]) && $cambios['tipo_problema'] !== $actual['tipo_problema']) {
            $sets[] = 'tipo_problema = :tipo_problema';
            $params[':tipo_problema'] = $cambios['tipo_problema'];
            $lblNvo = $tiposCfg[$cambios['tipo_problema']]['label'] ?? $cambios['tipo_problema'];
            $notasSistema[] = "Tipo de problema actualizado a «{$lblNvo}».";
        }

        if (array_key_exists('id_categoria', $cambios)) {
            $newCat = ($cambios['id_categoria'] === '' || $cambios['id_categoria'] === null) ? null : (int)$cambios['id_categoria'];
            $oldCat = $actual['id_categoria'] !== null ? (int)$actual['id_categoria'] : null;
            if ($newCat !== $oldCat) {
                $sets[] = 'id_categoria = :id_categoria';
                $params[':id_categoria'] = $newCat;
                $notasSistema[] = 'Categoría del ticket actualizada.';
            }
        }

        if (array_key_exists('id_agente_asignado', $cambios)) {
            $newAg = ($cambios['id_agente_asignado'] === '' || $cambios['id_agente_asignado'] === null || (int)$cambios['id_agente_asignado'] === 0)
                ? null
                : (int)$cambios['id_agente_asignado'];
            $oldAg = $actual['id_agente_asignado'] !== null ? (int)$actual['id_agente_asignado'] : null;
            if ($newAg !== $oldAg) {
                $sets[] = 'id_agente_asignado = :id_agente';
                $params[':id_agente'] = $newAg;
                if ($newAg !== null) {
                    $stU = $db->prepare("SELECT nombre FROM usuarios WHERE id = :id LIMIT 1");
                    $stU->execute([':id' => $newAg]);
                    $nomAg = $stU->fetchColumn() ?: ('#' . $newAg);
                    $notasSistema[] = "Ticket asignado a {$nomAg}.";
                } else {
                    $notasSistema[] = 'Ticket desasignado.';
                }
            }
        }

        if (empty($sets)) {
            return ['success' => true, 'changed' => false, 'estado_cambio' => null];
        }

        $sets[] = 'updated_at = NOW()';
        $stmt = $db->prepare("UPDATE helpdesk_tickets SET " . implode(', ', $sets) . " WHERE id = :id");
        $stmt->execute($params);

        if (!empty($notasSistema)) {
            self::agregarMensaje($ticketId, $actorId, implode(' ', $notasSistema), false, true, true);
        }

        try {
            if (file_exists(__DIR__ . '/auditoria.php')) {
                require_once __DIR__ . '/auditoria.php';
                AuditoriaModel::registrar(
                    'helpdesk_tickets',
                    $ticketId,
                    'actualizar',
                    $actorId,
                    [
                        'estado'             => $actual['estado'],
                        'prioridad'          => $actual['prioridad'],
                        'id_agente_asignado' => $actual['id_agente_asignado'],
                    ],
                    $cambios
                );
            }
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::actualizarTicket] auditoria error: ' . $e->getMessage());
        }

        return [
            'success'       => true,
            'changed'       => true,
            'estado_cambio' => $estadoCambio,
        ];
    }

    /**
     * Registra la calificación del creador (1-5 estrellas) y cierra el ticket si estaba resuelto.
     */
    public static function calificarTicket(int $ticketId, int $userId, int $calificacion, string $comentario = ''): bool
    {
        $ticket = self::obtenerTicketPorId($ticketId);
        if (!$ticket || (int)$ticket['id_usuario_creador'] !== $userId) {
            return false;
        }
        $cal = max(1, min(5, $calificacion));
        $com = mb_substr(trim($comentario), 0, 500);

        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("
            UPDATE helpdesk_tickets
            SET calificacion = :cal,
                comentario_calificacion = :com,
                cerrado_at = IF(estado = 'resuelto' AND cerrado_at IS NULL, NOW(), cerrado_at),
                estado = IF(estado = 'resuelto', 'cerrado', estado),
                leido_por_usuario = 1,
                updated_at = NOW()
            WHERE id = :id
        ");
        $ok = $stmt->execute([
            ':cal' => $cal,
            ':com' => $com !== '' ? $com : null,
            ':id'  => $ticketId,
        ]);

        if ($ok) {
            $stars = str_repeat('★', $cal) . str_repeat('☆', 5 - $cal);
            $txt = "El usuario confirmó la solución y calificó la atención: {$stars} ({$cal}/5).";
            if ($com !== '') {
                $txt .= " Comentario: \"{$com}\"";
            }
            self::agregarMensaje($ticketId, $userId, $txt, false, true, false);
        }
        return $ok;
    }

    /**
     * Guarda metadatos de un adjunto en BD.
     */
    public static function agregarAdjunto(int $ticketId, ?int $mensajeId, int $userId, array $meta): int
    {
        $db = (new Conexion())->conectar();
        $stmt = $db->prepare("
            INSERT INTO helpdesk_adjuntos
                (id_ticket, id_mensaje, id_usuario_subida, nombre_original, ruta_relativa, mime_type, tamano_bytes, es_captura_auto)
            VALUES
                (:tid, :mid, :uid, :orig, :ruta, :mime, :size, :auto)
        ");
        $stmt->execute([
            ':tid'  => $ticketId,
            ':mid'  => $mensajeId,
            ':uid'  => $userId,
            ':orig' => mb_substr((string)$meta['nombre_original'], 0, 255),
            ':ruta' => mb_substr((string)$meta['ruta_relativa'], 0, 255),
            ':mime' => mb_substr((string)$meta['mime_type'], 0, 100),
            ':size' => (int)($meta['tamano_bytes'] ?? 0),
            ':auto' => !empty($meta['es_captura_auto']) ? 1 : 0,
        ]);
        return (int)$db->lastInsertId();
    }

    /**
     * Obtiene adjuntos de un ticket agrupables por mensaje (id_mensaje NULL = ticket inicial).
     */
    public static function obtenerAdjuntosTicket(int $ticketId): array
    {
        if (!self::isInstalled() || $ticketId <= 0) {
            return [];
        }
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT * FROM helpdesk_adjuntos
                WHERE id_ticket = :tid
                ORDER BY created_at ASC, id ASC
            ");
            $stmt->execute([':tid' => $ticketId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Obtiene un adjunto junto con id_usuario_creador del ticket para validar permisos.
     */
    public static function obtenerAdjuntoPorId(int $adjuntoId): ?array
    {
        if (!self::isInstalled() || $adjuntoId <= 0) {
            return null;
        }
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                SELECT a.*, t.id_usuario_creador
                FROM helpdesk_adjuntos a
                INNER JOIN helpdesk_tickets t ON t.id = a.id_ticket
                WHERE a.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $adjuntoId]);
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Conteo rápido de tickets pendientes para el badge de navbar/sidebar.
     */
    public static function contarPendientesParaUsuario(int $userId, bool $esSoporte): int
    {
        if (!self::isInstalled() || $userId <= 0) {
            return 0;
        }
        try {
            $db = (new Conexion())->conectar();
            if ($esSoporte) {
                $stmt = $db->query("
                    SELECT COUNT(*)
                    FROM helpdesk_tickets
                    WHERE estado IN ('abierto','escalado')
                       OR (estado NOT IN ('resuelto','cerrado') AND leido_por_soporte = 0)
                ");
                return (int)$stmt->fetchColumn();
            }
            $stmt = $db->prepare("
                SELECT COUNT(*)
                FROM helpdesk_tickets
                WHERE id_usuario_creador = :uid
                  AND (leido_por_usuario = 0 OR estado = 'esperando_usuario')
            ");
            $stmt->execute([':uid' => $userId]);
            return (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * KPIs para las tarjetas clicables de la bandeja helpdesk/index.
     */
    public static function obtenerResumenKpis(bool $esSoporte, int $userId): array
    {
        $base = [
            'total'             => 0,
            'abiertos'          => 0,
            'sin_asignar'       => 0,
            'en_progreso'       => 0,
            'esperando_usuario' => 0,
            'escalados'         => 0,
            'criticos'          => 0,
            'resueltos'         => 0,
            'resueltos_hoy'     => 0,
            'cerrados'          => 0,
        ];
        if (!self::isInstalled()) {
            return $base;
        }
        try {
            $db = (new Conexion())->conectar();
            $where = $esSoporte ? '1 = 1' : 'id_usuario_creador = :uid';
            $stmt = $db->prepare("
                SELECT
                    COUNT(*) AS total,
                    SUM(estado = 'abierto') AS abiertos,
                    SUM(id_agente_asignado IS NULL AND estado NOT IN ('resuelto','cerrado')) AS sin_asignar,
                    SUM(estado = 'en_progreso') AS en_progreso,
                    SUM(estado = 'esperando_usuario') AS esperando_usuario,
                    SUM(estado = 'escalado') AS escalados,
                    SUM(prioridad = 'critica' AND estado NOT IN ('resuelto','cerrado')) AS criticos,
                    SUM(estado = 'resuelto') AS resueltos,
                    SUM(estado IN ('resuelto','cerrado') AND DATE(resuelto_at) = CURDATE()) AS resueltos_hoy,
                    SUM(estado = 'cerrado') AS cerrados
                FROM helpdesk_tickets
                WHERE $where
            ");
            $params = $esSoporte ? [] : [':uid' => $userId];
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                foreach ($base as $k => $v) {
                    $base[$k] = (int)($row[$k] ?? 0);
                }
            }
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::obtenerResumenKpis] ' . $e->getMessage());
        }
        return $base;
    }

    /**
     * Métricas y ranking de errores por interfaz (solo Soporte/Admin).
     */
    public static function obtenerMetricasPorInterfaz(int $dias = 30): array
    {
        $res = [
            'resumen' => [
                'total'                  => 0,
                'abiertos'               => 0,
                'resueltos'              => 0,
                'escalados'              => 0,
                'tasa_resolucion'        => 0,
                'avg_min_respuesta'      => null,
                'avg_horas_resolucion'   => null,
                'sla_cumplido_pct'       => null,
                'csat_promedio'          => null,
                'csat_total'             => 0,
            ],
            'por_interfaz'     => [],
            'por_tipo'         => [],
            'por_rol'          => [],
            'por_agente'       => [],
            'tendencia_diaria' => [],
        ];
        if (!self::isInstalled()) {
            return $res;
        }

        $whereFecha = '1 = 1';
        $params = [];
        if ($dias > 0) {
            $whereFecha = 'created_at >= DATE_SUB(NOW(), INTERVAL :dias DAY)';
            $params[':dias'] = $dias;
        }

        try {
            $db = (new Conexion())->conectar();

            // 1. Resumen general
            $stRes = $db->prepare("
                SELECT
                    COUNT(*) AS total,
                    SUM(estado IN ('abierto','en_progreso','esperando_usuario','escalado')) AS abiertos,
                    SUM(estado IN ('resuelto','cerrado')) AS resueltos,
                    SUM(estado = 'escalado') AS escalados,
                    AVG(CASE WHEN primera_respuesta_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, created_at, primera_respuesta_at) END) AS avg_min_respuesta,
                    AVG(CASE WHEN resuelto_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, created_at, resuelto_at) / 60.0 END) AS avg_horas_resolucion,
                    SUM(CASE WHEN primera_respuesta_at IS NOT NULL AND sla_respuesta_limite IS NOT NULL AND primera_respuesta_at <= sla_respuesta_limite THEN 1 ELSE 0 END) AS sla_ok,
                    SUM(CASE WHEN primera_respuesta_at IS NOT NULL AND sla_respuesta_limite IS NOT NULL THEN 1 ELSE 0 END) AS sla_total,
                    AVG(calificacion) AS csat_promedio,
                    COUNT(calificacion) AS csat_total
                FROM helpdesk_tickets
                WHERE $whereFecha
            ");
            $stRes->execute($params);
            $r = $stRes->fetch(PDO::FETCH_ASSOC);
            if ($r) {
                $total = (int)$r['total'];
                $resueltos = (int)$r['resueltos'];
                $res['resumen'] = [
                    'total'                => $total,
                    'abiertos'             => (int)$r['abiertos'],
                    'resueltos'            => $resueltos,
                    'escalados'            => (int)$r['escalados'],
                    'tasa_resolucion'      => $total > 0 ? round(($resueltos / $total) * 100, 1) : 0,
                    'avg_min_respuesta'    => $r['avg_min_respuesta'] !== null ? round((float)$r['avg_min_respuesta'], 0) : null,
                    'avg_horas_resolucion' => $r['avg_horas_resolucion'] !== null ? round((float)$r['avg_horas_resolucion'], 1) : null,
                    'sla_cumplido_pct'     => ((int)$r['sla_total'] > 0) ? round(((int)$r['sla_ok'] / (int)$r['sla_total']) * 100, 1) : null,
                    'csat_promedio'        => $r['csat_promedio'] !== null ? round((float)$r['csat_promedio'], 2) : null,
                    'csat_total'           => (int)$r['csat_total'],
                ];
            }

            // 2. Ranking por interfaz
            $stInt = $db->prepare("
                SELECT
                    modulo,
                    interfaz,
                    COALESCE(NULLIF(interfaz_nombre, ''), interfaz) AS interfaz_nombre,
                    COUNT(*) AS total,
                    SUM(estado IN ('abierto','en_progreso','esperando_usuario','escalado')) AS abiertos,
                    SUM(estado IN ('resuelto','cerrado')) AS resueltos,
                    SUM(tipo_problema IN ('bug_interfaz','integracion_courier')) AS bugs,
                    SUM(prioridad = 'critica') AS criticos,
                    AVG(CASE WHEN resuelto_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, created_at, resuelto_at) / 60.0 END) AS avg_horas_resolucion
                FROM helpdesk_tickets
                WHERE $whereFecha
                GROUP BY modulo, interfaz, COALESCE(NULLIF(interfaz_nombre, ''), interfaz)
                ORDER BY total DESC, bugs DESC
                LIMIT 20
            ");
            $stInt->execute($params);
            $res['por_interfaz'] = $stInt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // 3. Por tipo de problema
            $stTipo = $db->prepare("
                SELECT tipo_problema, COUNT(*) AS total
                FROM helpdesk_tickets
                WHERE $whereFecha
                GROUP BY tipo_problema
                ORDER BY total DESC
            ");
            $stTipo->execute($params);
            $res['por_tipo'] = $stTipo->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // 4. Por rol reportante
            $stRol = $db->prepare("
                SELECT COALESCE(NULLIF(rol_creador, ''), 'Sin rol') AS rol, COUNT(*) AS total
                FROM helpdesk_tickets
                WHERE $whereFecha
                GROUP BY COALESCE(NULLIF(rol_creador, ''), 'Sin rol')
                ORDER BY total DESC
                LIMIT 10
            ");
            $stRol->execute($params);
            $res['por_rol'] = $stRol->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // 5. Por agente de soporte
            $stAg = $db->prepare("
                SELECT
                    COALESCE(u.nombre, 'Sin asignar') AS agente,
                    COUNT(*) AS asignados,
                    SUM(t.estado IN ('resuelto','cerrado')) AS resueltos,
                    SUM(t.estado IN ('abierto','en_progreso','esperando_usuario','escalado')) AS activos,
                    AVG(t.calificacion) AS csat
                FROM helpdesk_tickets t
                LEFT JOIN usuarios u ON u.id = t.id_agente_asignado
                WHERE " . str_replace('created_at', 't.created_at', $whereFecha) . "
                GROUP BY t.id_agente_asignado, COALESCE(u.nombre, 'Sin asignar')
                ORDER BY asignados DESC
            ");
            $stAg->execute($params);
            $res['por_agente'] = $stAg->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // 6. Tendencia diaria (máx últimos 30 días visibles)
            $diasTend = $dias > 0 ? min($dias, 30) : 30;
            $stTen = $db->prepare("
                SELECT DATE(created_at) AS fecha,
                       COUNT(*) AS creados,
                       SUM(estado IN ('resuelto','cerrado')) AS resueltos
                FROM helpdesk_tickets
                WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL :dt DAY)
                GROUP BY DATE(created_at)
                ORDER BY fecha ASC
            ");
            $stTen->execute([':dt' => $diasTend]);
            $res['tendencia_diaria'] = $stTen->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[HelpdeskModel::obtenerMetricasPorInterfaz] ' . $e->getMessage());
        }

        return $res;
    }

    /**
     * Lista módulos que tienen tickets registrados (para filtro dinámico).
     */
    public static function obtenerModulosConTickets(bool $esSoporte, int $userId): array
    {
        if (!self::isInstalled()) {
            return [];
        }
        try {
            $db = (new Conexion())->conectar();
            $where = $esSoporte ? '1 = 1' : 'id_usuario_creador = :uid';
            $stmt = $db->prepare("SELECT DISTINCT modulo FROM helpdesk_tickets WHERE $where ORDER BY modulo ASC");
            $stmt->execute($esSoporte ? [] : [':uid' => $userId]);
            return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Búsqueda rápida de pedidos para autocompletar # de orden en el widget.
     * Respeta ownership del usuario si no es Soporte/Admin.
     */
    public static function buscarPedidosRecientesUsuario(string $q, int $userId, bool $esSoporte): array
    {
        try {
            $db = (new Conexion())->conectar();
            $qClean = '%' . ltrim(trim($q), '#') . '%';
            if ($esSoporte) {
                $stmt = $db->prepare("
                    SELECT p.id, p.numero_orden, p.destinatario, ep.nombre_estado
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                    WHERE p.numero_orden LIKE :q OR p.destinatario LIKE :q2
                    ORDER BY p.id DESC
                    LIMIT 8
                ");
                $stmt->execute([':q' => $qClean, ':q2' => $qClean]);
            } else {
                $stmt = $db->prepare("
                    SELECT p.id, p.numero_orden, p.destinatario, ep.nombre_estado
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                    WHERE (p.id_cliente = :u1 OR p.id_proveedor = :u2)
                      AND (p.numero_orden LIKE :q OR p.destinatario LIKE :q2)
                    ORDER BY p.id DESC
                    LIMIT 8
                ");
                $stmt->execute([':u1' => $userId, ':u2' => $userId, ':q' => $qClean, ':q2' => $qClean]);
            }
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
