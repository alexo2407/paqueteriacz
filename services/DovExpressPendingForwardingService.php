<?php
/**
 * DovExpressPendingForwardingService
 *
 * Servicio centralizado para:
 *  - Detectar y contar pedidos de DovExpress que no fueron enviados por reenvío
 *    (fallidos, en cola/pendientes o nunca enviados).
 *  - Diagnosticar el motivo y los campos faltantes según el feedback de la
 *    integración DovExpress y las validaciones del payload.
 *  - Permitir la edición individual o masiva vía Excel (.xlsx / .csv)
 *    sincronizando codigo_postal <-> postalCode y geografía, y reenviar
 *    automáticamente los pedidos corregidos a DovExpress.
 */

require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../modelo/forwarding.php';
require_once __DIR__ . '/../modelo/auditoria.php';
require_once __DIR__ . '/ForwardingService.php';
require_once __DIR__ . '/ForwardingScheduleService.php';
require_once __DIR__ . '/providers/DovExpressProvider.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DovExpressPendingForwardingService
{
    public const TERMINAL_STATES = [3, 7, 9, 14, 15, 17];
    public const MAX_BULK_ROWS   = 10000;
    public const MAX_BATCH_RETRY = 100;
    public const SHEET_PENDIENTES = 'Pendientes DovExpress';
    public const SHEET_CATALOGO   = 'Catalogo CP CR';

    public const EDITABLE_FIELDS = [
        'codigo_postal' => ['col' => 'codigo_postal',      'max' => 20,   'label' => 'Código Postal'],
        'direccion'     => ['col' => 'direccion',          'max' => 2000, 'label' => 'Dirección'],
        'destinatario'  => ['col' => 'destinatario',       'max' => 255,  'label' => 'Destinatario'],
        'telefono'      => ['col' => 'telefono',           'max' => 20,   'label' => 'Teléfono'],
        'departamento'  => ['col' => 'departmentName',     'max' => 150,  'label' => 'Provincia / Depto'],
        'municipio'     => ['col' => 'municipalitiesName', 'max' => 150,  'label' => 'Cantón / Municipio'],
        'ubicacion'     => ['col' => 'Location',           'max' => 255,  'label' => 'Distrito / Barrio'],
        'entre_calles'  => ['col' => 'betweenStreets',     'max' => 255,  'label' => 'Entre Calles / Señas'],
        'comentario'    => ['col' => 'comentario',         'max' => 1000, 'label' => 'Comentario / Notas'],
        'zona'          => ['col' => 'zona',               'max' => 255,  'label' => 'Zona'],
        'peso'          => ['col' => 'peso',               'max' => 12,   'label' => 'Peso (kg)'],
    ];

    public const READONLY_EXPORT_COLS = [
        'estado_reenvio',
        'motivo_error',
        'campos_faltantes',
        'respuesta_integracion',
        'cliente',
        'estado_pedido',
        'intentos',
        'ultimo_intento',
        'fecha_ingreso',
        'http_status',
    ];

    private const HEADER_ALIASES = [
        'id'                    => 'id_pedido',
        'id_pedido'             => 'id_pedido',
        'pedido_id'             => 'id_pedido',
        'numero_orden'          => 'numero_orden',
        'num_orden'             => 'numero_orden',
        'no_orden'              => 'numero_orden',
        'orden'                 => 'numero_orden',
        'order_number'          => 'numero_orden',
        'reference_id'          => 'numero_orden',
        'codigo_postal'         => 'codigo_postal',
        'postal_code'           => 'codigo_postal',
        'postalcode'            => 'codigo_postal',
        'cp'                    => 'codigo_postal',
        'zip'                   => 'codigo_postal',
        'zip_code'              => 'codigo_postal',
        'direccion'             => 'direccion',
        'direccion_entrega'     => 'direccion',
        'address'               => 'direccion',
        'destinatario'          => 'destinatario',
        'nombre_destinatario'   => 'destinatario',
        'contact_name'          => 'destinatario',
        'contactname'           => 'destinatario',
        'nombre'                => 'destinatario',
        'telefono'              => 'telefono',
        'tel'                   => 'telefono',
        'celular'               => 'telefono',
        'phone'                 => 'telefono',
        'contact_phone'         => 'telefono',
        'contactphone'          => 'telefono',
        'departamento'          => 'departamento',
        'provincia'             => 'departamento',
        'provincia_depto'       => 'departamento',
        'departmentname'        => 'departamento',
        'department_name'       => 'departamento',
        'state'                 => 'departamento',
        'depto'                 => 'departamento',
        'municipio'             => 'municipio',
        'canton'                => 'municipio',
        'canton_municipio'      => 'municipio',
        'municipalitiesname'    => 'municipio',
        'municipalities_name'   => 'municipio',
        'region'                => 'municipio',
        'ubicacion'             => 'ubicacion',
        'distrito'              => 'ubicacion',
        'barrio'                => 'ubicacion',
        'distrito_barrio'       => 'ubicacion',
        'location'              => 'ubicacion',
        'city'                  => 'ubicacion',
        'colonia'               => 'ubicacion',
        'entre_calles'          => 'entre_calles',
        'senas'                 => 'entre_calles',
        'betweenstreets'        => 'entre_calles',
        'between_streets'       => 'entre_calles',
        'comentario'            => 'comentario',
        'comentarios'           => 'comentario',
        'notas'                 => 'comentario',
        'notes'                 => 'comentario',
        'zona'                  => 'zona',
        'peso'                  => 'peso',
        'peso_kg'               => 'peso',
        'weight_kg'             => 'peso',
        'weightkg'              => 'peso',
        // Solo lectura exportados
        'estado_reenvio'        => 'estado_reenvio',
        'motivo_error'          => 'motivo_error',
        'campos_faltantes'      => 'campos_faltantes',
        'respuesta_integracion' => 'respuesta_integracion',
        'cliente'               => 'cliente',
        'estado_pedido'         => 'estado_pedido',
        'intentos'              => 'intentos',
        'ultimo_intento'        => 'ultimo_intento',
        'fecha_ingreso'         => 'fecha_ingreso',
        'http_status'           => 'http_status',
    ];

    /**
     * Construye el FROM/JOIN/WHERE canónico para pedidos pendientes de reenvío DovExpress.
     */
    private static function buildPendingBaseQuery(int $userId, bool $isAdmin, array $filtros = []): array
    {
        $terminalList = implode(',', self::TERMINAL_STATES);
        $params = [];

        $from = "
            FROM pedidos p
            INNER JOIN forwarding_rules fr
                ON fr.id_cliente = p.id_cliente
               AND fr.activo = 1
            INNER JOIN forwarding_providers fp
                ON fp.id = fr.id_provider
               AND fp.activo = 1
               AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
            LEFT JOIN forwarding_log fl_last
                ON fl_last.id = (
                    SELECT fl2.id
                    FROM forwarding_log fl2
                    WHERE fl2.id_pedido = p.id
                      AND fl2.id_provider = fp.id
                    ORDER BY fl2.id DESC
                    LIMIT 1
                )
        ";

        $where = [
            "(p.id_estado IS NULL OR p.id_estado NOT IN ({$terminalList}))",
            "NOT EXISTS (
                SELECT 1 FROM forwarding_log fl_ok
                WHERE fl_ok.id_pedido = p.id
                  AND fl_ok.id_provider = fp.id
                  AND fl_ok.status = 'success'
            )",
            "NOT EXISTS (
                SELECT 1 FROM forwarding_guias fg
                WHERE fg.id_pedido = p.id
                  AND fg.id_provider = fp.id
            )",
            "(fl_last.status IS NULL OR fl_last.status != 'cancelled')",
        ];

        if (!$isAdmin) {
            $where[] = "(p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
            $params[':uid1'] = $userId;
            $params[':uid2'] = $userId;
        }

        $tipo = trim((string)($filtros['tipo'] ?? 'todos'));
        $includeScheduled = !empty($filtros['_include_scheduled']);
        if ($tipo === 'failed') {
            $where[] = "fl_last.status = 'failed'";
        } elseif ($tipo === 'paused') {
            $where[] = "fl_last.status IN ('paused', 'pending')";
        } elseif ($tipo === 'never_sent') {
            $where[] = "fl_last.id IS NULL";
        } elseif ($tipo === 'scheduled') {
            $where[] = "fl_last.status = 'scheduled'";
        } elseif (!$includeScheduled) {
            // Excluir pedidos programados esperando su corte del conteo/listado de alertas rojas
            $where[] = "(fl_last.status IS NULL OR fl_last.status != 'scheduled')";
        }

        if (!empty($filtros['fecha_desde'])) {
            $where[] = "p.fecha_ingreso >= :fecha_desde";
            $params[':fecha_desde'] = $filtros['fecha_desde'] . ' 00:00:00';
        }
        if (!empty($filtros['fecha_hasta'])) {
            $where[] = "p.fecha_ingreso <= :fecha_hasta";
            $params[':fecha_hasta'] = $filtros['fecha_hasta'] . ' 23:59:59';
        }

        if (!empty($filtros['search'])) {
            $s = '%' . trim((string)$filtros['search']) . '%';
            $where[] = "(
                CAST(p.numero_orden AS CHAR) LIKE :s1
                OR p.destinatario LIKE :s2
                OR p.direccion LIKE :s3
                OR COALESCE(p.codigo_postal, '') LIKE :s4
                OR COALESCE(p.postalCode, '') LIKE :s5
                OR COALESCE(fl_last.error_message, '') LIKE :s6
            )";
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
            $params[':s5'] = $s;
            $params[':s6'] = $s;
        }

        if (!empty($filtros['ids']) && is_array($filtros['ids'])) {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $filtros['ids']), fn($v) => $v > 0)));
            if (!empty($cleanIds)) {
                $idPlaceholders = [];
                foreach (array_slice($cleanIds, 0, 500) as $idx => $pid) {
                    $k = ":pid_{$idx}";
                    $idPlaceholders[] = $k;
                    $params[$k] = $pid;
                }
                $where[] = 'p.id IN (' . implode(',', $idPlaceholders) . ')';
            }
        }

        return [
            'from'   => $from,
            'where'  => 'WHERE ' . implode(' AND ', $where),
            'params' => $params,
        ];
    }

    /**
     * Cuenta los pedidos pendientes de reenvío DovExpress por categoría.
     * Los pedidos en estado 'scheduled' se devuelven por separado en `scheduled`
     * y NO inflan `total` (para evitar falsas alarmas antes del corte).
     */
    public static function contarPendientes(PDO $db, int $userId, bool $isAdmin): array
    {
        try {
            $q = self::buildPendingBaseQuery($userId, $isAdmin, ['_include_scheduled' => true]);
            $sql = "
                SELECT
                    COALESCE(SUM(CASE WHEN sub.estado_reenvio = 'failed' THEN 1 ELSE 0 END), 0) AS failed,
                    COALESCE(SUM(CASE WHEN sub.estado_reenvio = 'paused' THEN 1 ELSE 0 END), 0) AS paused,
                    COALESCE(SUM(CASE WHEN sub.estado_reenvio = 'never_sent' THEN 1 ELSE 0 END), 0) AS never_sent,
                    COALESCE(SUM(CASE WHEN sub.estado_reenvio = 'scheduled' THEN 1 ELSE 0 END), 0) AS scheduled
                FROM (
                    SELECT
                        p.id,
                        fp.id AS id_provider,
                        CASE
                            WHEN MAX(fl_last.id) IS NULL THEN 'never_sent'
                            WHEN MAX(CASE WHEN fl_last.status = 'failed' THEN 1 ELSE 0 END) = 1 THEN 'failed'
                            WHEN MAX(CASE WHEN fl_last.status = 'scheduled' THEN 1 ELSE 0 END) = 1 THEN 'scheduled'
                            WHEN MAX(CASE WHEN fl_last.status IN ('paused', 'pending') THEN 1 ELSE 0 END) = 1 THEN 'paused'
                            ELSE 'never_sent'
                        END AS estado_reenvio
                    {$q['from']}
                    {$q['where']}
                    GROUP BY p.id, fp.id
                ) sub
            ";
            $stmt = $db->prepare($sql);
            $stmt->execute($q['params']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $failed    = (int)($row['failed'] ?? 0);
            $paused    = (int)($row['paused'] ?? 0);
            $neverSent = (int)($row['never_sent'] ?? 0);
            $scheduled = (int)($row['scheduled'] ?? 0);

            return [
                'total'      => $failed + $paused + $neverSent,
                'failed'     => $failed,
                'paused'     => $paused,
                'never_sent' => $neverSent,
                'scheduled'  => $scheduled,
            ];
        } catch (Throwable $e) {
            error_log('DovExpressPendingForwardingService::contarPendientes error: ' . $e->getMessage());
            return ['total' => 0, 'failed' => 0, 'paused' => 0, 'never_sent' => 0, 'scheduled' => 0];
        }
    }

    /**
     * Devuelve los IDs de pedidos (del conjunto visible en página) que están
     * pendientes de reenvío, programados para corte o ya enviados exitosamente a DovExpress.
     */
    public static function obtenerMapaEstadoPorPedidos(PDO $db, array $pedidoIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $pedidoIds), fn($v) => $v > 0)));
        if (empty($ids)) {
            return ['pendientes' => [], 'exitosos' => [], 'programados' => []];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $terminalList = implode(',', self::TERMINAL_STATES);
        $exitosos = [];
        $pendientes = [];
        $programados = [];

        try {
            $stOk = $db->prepare("
                SELECT DISTINCT p_id FROM (
                    SELECT fl.id_pedido AS p_id
                    FROM forwarding_log fl
                    INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                    WHERE (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
                      AND fl.status = 'success'
                      AND fl.id_pedido IN ({$placeholders})
                    UNION
                    SELECT fg.id_pedido AS p_id
                    FROM forwarding_guias fg
                    INNER JOIN forwarding_providers fp2 ON fp2.id = fg.id_provider
                    WHERE (fp2.slug = 'dovexpress' OR fp2.slug LIKE '%dovexpress%')
                      AND fg.id_pedido IN ({$placeholders})
                ) t
            ");
            $stOk->execute(array_merge($ids, $ids));
            $exitosos = array_map('intval', $stOk->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) {
            error_log('DovExpressPendingForwardingService::obtenerMapaEstadoPorPedidos ok error: ' . $e->getMessage());
        }

        try {
            $stPend = $db->prepare("
                SELECT DISTINCT p.id
                FROM pedidos p
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente AND fr.activo = 1
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
                LEFT JOIN forwarding_log fl_last ON fl_last.id = (
                    SELECT fl2.id FROM forwarding_log fl2
                    WHERE fl2.id_pedido = p.id AND fl2.id_provider = fp.id
                    ORDER BY fl2.id DESC LIMIT 1
                )
                WHERE p.id IN ({$placeholders})
                  AND (p.id_estado IS NULL OR p.id_estado NOT IN ({$terminalList}))
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_log fl_ok
                      WHERE fl_ok.id_pedido = p.id AND fl_ok.id_provider = fp.id AND fl_ok.status = 'success'
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_guias fg
                      WHERE fg.id_pedido = p.id AND fg.id_provider = fp.id
                  )
                  AND (fl_last.status IS NULL OR fl_last.status NOT IN ('cancelled', 'scheduled'))
            ");
            $stPend->execute($ids);
            $pendientes = array_map('intval', $stPend->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) {
            error_log('DovExpressPendingForwardingService::obtenerMapaEstadoPorPedidos pend error: ' . $e->getMessage());
        }

        try {
            $stProg = $db->prepare("
                SELECT p.id, fl_last.scheduled_dispatch_at, fr.schedule_config
                FROM pedidos p
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente AND fr.activo = 1
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
                INNER JOIN forwarding_log fl_last ON fl_last.id = (
                    SELECT fl2.id FROM forwarding_log fl2
                    WHERE fl2.id_pedido = p.id AND fl2.id_provider = fp.id
                    ORDER BY fl2.id DESC LIMIT 1
                )
                WHERE p.id IN ({$placeholders})
                  AND (p.id_estado IS NULL OR p.id_estado NOT IN ({$terminalList}))
                  AND fl_last.status = 'scheduled'
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_log fl_ok
                      WHERE fl_ok.id_pedido = p.id AND fl_ok.id_provider = fp.id AND fl_ok.status = 'success'
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_guias fg
                      WHERE fg.id_pedido = p.id AND fg.id_provider = fp.id
                  )
            ");
            $stProg->execute($ids);
            $progRows = $stProg->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            foreach ($progRows as $pr) {
                $pid = (int)$pr['id'];
                $cfgS = ForwardingScheduleService::normalizeConfig($pr['schedule_config'] ?? null);
                $fmt = ForwardingScheduleService::formatearDesdeUtc($pr['scheduled_dispatch_at'] ?? null, $cfgS['timezone'], $nowUtc);
                $programados[$pid] = [
                    'scheduled_dispatch_at' => $pr['scheduled_dispatch_at'] ?? null,
                    'scheduled_local_label' => $fmt['local_label'],
                    'is_due'                => $fmt['is_due'],
                ];
            }
        } catch (Throwable $e) {
            error_log('DovExpressPendingForwardingService::obtenerMapaEstadoPorPedidos prog error: ' . $e->getMessage());
        }

        return [
            'pendientes'  => $pendientes,
            'exitosos'    => $exitosos,
            'programados' => $programados,
        ];
    }

    /**
     * Lista los pedidos pendientes (o programados, si `filtros['tipo'] === 'scheduled'`)
     * de reenvío DovExpress con su diagnóstico completo.
     */
    public static function listarPendientes(PDO $db, int $userId, bool $isAdmin, array $filtros = []): array
    {
        $limit = isset($filtros['limit']) ? max(1, min(self::MAX_BULK_ROWS, (int)$filtros['limit'])) : 500;
        $kpis  = self::contarPendientes($db, $userId, $isAdmin);
        $q     = self::buildPendingBaseQuery($userId, $isAdmin, $filtros);

        $sql = "
            SELECT
                p.id,
                p.numero_orden,
                p.destinatario,
                p.telefono,
                p.direccion,
                p.codigo_postal,
                p.postalCode,
                p.departmentName,
                p.municipalitiesName,
                p.Location,
                p.betweenStreets,
                p.comentario,
                p.zona,
                p.peso,
                p.unidad_peso,
                p.precio_total_local,
                p.fecha_ingreso,
                p.id_estado,
                p.id_cliente,
                p.id_proveedor,
                p.id_pais,
                p.id_departamento,
                p.id_municipio,
                p.id_barrio,
                COALESCE(ep.nombre_estado, 'Sin estado') AS nombre_estado,
                COALESCE(uc.nombre, '') AS cliente_nombre,
                COALESCE(NULLIF(dep.nombre, ''), p.departmentName, '') AS departamento_efectivo,
                COALESCE(NULLIF(mun.nombre, ''), p.municipalitiesName, '') AS municipio_efectivo,
                COALESCE(NULLIF(bar.nombre, ''), p.Location, '') AS ubicacion_efectiva,
                fp.id AS id_provider,
                fp.nombre AS provider_nombre,
                fp.slug AS provider_slug,
                fp.default_config AS provider_config,
                fr.id AS id_rule,
                fr.modo_envio,
                fr.schedule_config AS rule_schedule_config,
                fr.config_override AS rule_config_override,
                fl_last.id AS last_log_id,
                fl_last.status AS last_log_status,
                fl_last.http_status,
                fl_last.error_message,
                fl_last.response_payload,
                fl_last.attempts,
                fl_last.scheduled_dispatch_at,
                fl_last.created_at AS last_attempt_at,
                CASE
                    WHEN fl_last.id IS NULL THEN 'never_sent'
                    WHEN fl_last.status = 'failed' THEN 'failed'
                    WHEN fl_last.status = 'scheduled' THEN 'scheduled'
                    WHEN fl_last.status IN ('paused', 'pending') THEN 'paused'
                    ELSE 'never_sent'
                END AS estado_reenvio
            {$q['from']}
            LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
            LEFT JOIN usuarios uc ON uc.id = p.id_cliente
            LEFT JOIN departamentos dep ON dep.id = p.id_departamento
            LEFT JOIN municipios mun ON mun.id = p.id_municipio
            LEFT JOIN barrios bar ON bar.id = p.id_barrio
            {$q['where']}
            ORDER BY COALESCE(fl_last.scheduled_dispatch_at, fl_last.created_at, p.fecha_ingreso) ASC, p.id DESC
            LIMIT {$limit}
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($q['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $items = [];
        $vistos = [];
        foreach ($rows as $row) {
            $dedupKey = (int)$row['id'] . '_' . (int)$row['id_provider'];
            if (isset($vistos[$dedupKey])) {
                continue;
            }
            $vistos[$dedupKey] = true;

            $provCfg = json_decode((string)($row['provider_config'] ?? '{}'), true) ?: [];
            $ruleCfg = json_decode((string)($row['rule_config_override'] ?? '{}'), true) ?: [];
            $cfg     = array_merge($provCfg, $ruleCfg);

            $diag = self::diagnosticarPedido($row, $cfg);

            $schedFmt = null;
            if ((string)$row['estado_reenvio'] === 'scheduled' && !empty($row['scheduled_dispatch_at'])) {
                $schedCfg = ForwardingScheduleService::normalizeConfig($row['rule_schedule_config'] ?? null);
                $schedFmt = ForwardingScheduleService::formatearDesdeUtc((string)$row['scheduled_dispatch_at'], $schedCfg['timezone'], $nowUtc);
                if (!empty($diag['campos_sugeridos_labels'])) {
                    $diag['motivo_resumen'] = 'Corte ' . $schedFmt['local_label'] . ' — ⚠️ Revisa antes del corte: ' . implode(', ', $diag['campos_sugeridos_labels']) . '.';
                } else {
                    $diag['motivo_resumen'] = 'Programado para envío automático en corte: ' . $schedFmt['local_label'];
                }
            }

            $cpEfectivo = self::firstNonEmpty([
                $row['codigo_postal'] ?? '',
                $row['postalCode'] ?? '',
            ]);

            $items[] = [
                'id'                      => (int)$row['id'],
                'numero_orden'            => (string)$row['numero_orden'],
                'destinatario'            => (string)($row['destinatario'] ?? ''),
                'telefono'                => (string)($row['telefono'] ?? ''),
                'direccion'               => (string)($row['direccion'] ?? ''),
                'codigo_postal'           => $cpEfectivo,
                'departamento'            => (string)($row['departamento_efectivo'] ?? ''),
                'municipio'               => (string)($row['municipio_efectivo'] ?? ''),
                'ubicacion'               => (string)($row['ubicacion_efectiva'] ?? ''),
                'entre_calles'            => (string)($row['betweenStreets'] ?? ''),
                'comentario'              => (string)($row['comentario'] ?? ''),
                'zona'                    => (string)($row['zona'] ?? ''),
                'peso'                    => $row['peso'] !== null ? (string)$row['peso'] : '',
                'precio_total_local'      => $row['precio_total_local'],
                'fecha_ingreso'           => $row['fecha_ingreso'],
                'id_estado'               => $row['id_estado'] !== null ? (int)$row['id_estado'] : null,
                'nombre_estado'           => (string)$row['nombre_estado'],
                'cliente_nombre'          => (string)$row['cliente_nombre'],
                'id_provider'             => (int)$row['id_provider'],
                'provider_nombre'         => (string)$row['provider_nombre'],
                'id_rule'                 => (int)$row['id_rule'],
                'modo_envio'              => (string)($row['modo_envio'] ?? 'auto'),
                'estado_reenvio'          => (string)$row['estado_reenvio'],
                'estado_reenvio_label'    => self::labelEstadoReenvio((string)$row['estado_reenvio']),
                'scheduled_dispatch_at'   => $schedFmt ? $schedFmt['utc'] : null,
                'scheduled_local_label'   => $schedFmt ? $schedFmt['local_label'] : null,
                'scheduled_is_due'        => $schedFmt ? $schedFmt['is_due'] : false,
                'last_log_id'             => $row['last_log_id'] ? (int)$row['last_log_id'] : null,
                'http_status'             => $row['http_status'] !== null ? (int)$row['http_status'] : null,
                'attempts'                => (int)($row['attempts'] ?? 0),
                'last_attempt_at'         => $row['last_attempt_at'],
                'motivo_resumen'          => $diag['motivo_resumen'],
                'respuesta_integracion'   => $diag['respuesta_integracion'],
                'campos_sugeridos'        => $diag['campos_sugeridos'],
                'campos_sugeridos_labels' => $diag['campos_sugeridos_labels'],
                'listo_para_reenvio'      => $diag['listo_para_reenvio'],
            ];
        }

        return [
            'items' => $items,
            'kpis'  => $kpis,
        ];
    }

    /**
     * Obtiene el estado de reenvío DovExpress de un pedido específico (para detalle logistica/ver).
     */
    public static function obtenerEstadoPedido(PDO $db, int $idPedido): ?array
    {
        if ($idPedido <= 0) {
            return null;
        }

        try {
            $stmt = $db->prepare("
                SELECT
                    p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                    p.codigo_postal, p.postalCode, p.departmentName, p.municipalitiesName,
                    p.Location, p.betweenStreets, p.comentario, p.zona, p.peso,
                    p.id_estado, p.id_cliente, p.id_proveedor, p.id_pais,
                    COALESCE(NULLIF(dep.nombre, ''), p.departmentName, '') AS departamento_efectivo,
                    COALESCE(NULLIF(mun.nombre, ''), p.municipalitiesName, '') AS municipio_efectivo,
                    COALESCE(NULLIF(bar.nombre, ''), p.Location, '') AS ubicacion_efectiva,
                    fp.id AS id_provider, fp.nombre AS provider_nombre, fp.slug AS provider_slug,
                    fp.default_config AS provider_config,
                    fr.id AS id_rule, fr.activo AS rule_activo, fr.modo_envio,
                    fr.config_override AS rule_config_override
                FROM pedidos p
                LEFT JOIN departamentos dep ON dep.id = p.id_departamento
                LEFT JOIN municipios mun ON mun.id = p.id_municipio
                LEFT JOIN barrios bar ON bar.id = p.id_barrio
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente AND fr.activo = 1
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
                WHERE p.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $idPedido]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                // Fallback: por si tuvo un log previo hacia dovexpress aunque la regla se haya desactivado
                $stOk = $db->prepare("
                    SELECT fl.id, fl.external_order_id, fl.status, fl.created_at, fp.nombre AS provider_nombre
                    FROM forwarding_log fl
                    INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                    WHERE fl.id_pedido = :id
                      AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
                    ORDER BY fl.id DESC
                    LIMIT 1
                ");
                $stOk->execute([':id' => $idPedido]);
                $log = $stOk->fetch(PDO::FETCH_ASSOC);
                if ($log && $log['status'] === 'success') {
                    return [
                        'status'            => 'sent',
                        'external_order_id' => $log['external_order_id'],
                        'created_at'        => $log['created_at'],
                        'provider_nombre'   => $log['provider_nombre'],
                    ];
                }
                return null;
            }

            $idProvider = (int)$row['id_provider'];

            // 1. Verificar éxito en forwarding_log o forwarding_guias
            $stSuccess = $db->prepare("
                SELECT id, external_order_id, created_at
                FROM forwarding_log
                WHERE id_pedido = :pid AND id_provider = :prov AND status = 'success'
                ORDER BY id DESC LIMIT 1
            ");
            $stSuccess->execute([':pid' => $idPedido, ':prov' => $idProvider]);
            $okLog = $stSuccess->fetch(PDO::FETCH_ASSOC);
            if ($okLog) {
                return [
                    'status'            => 'sent',
                    'external_order_id' => $okLog['external_order_id'],
                    'created_at'        => $okLog['created_at'],
                    'provider_nombre'   => $row['provider_nombre'],
                ];
            }

            $stGuia = $db->prepare("
                SELECT id, numero_guia AS external_order_id, created_at
                FROM forwarding_guias
                WHERE id_pedido = :pid AND id_provider = :prov
                ORDER BY id DESC LIMIT 1
            ");
            $stGuia->execute([':pid' => $idPedido, ':prov' => $idProvider]);
            $guia = $stGuia->fetch(PDO::FETCH_ASSOC);
            if ($guia) {
                return [
                    'status'            => 'sent',
                    'external_order_id' => $guia['external_order_id'],
                    'created_at'        => $guia['created_at'],
                    'provider_nombre'   => $row['provider_nombre'],
                ];
            }

            // 2. Consultar último log DovExpress
            $stLast = $db->prepare("
                SELECT id, status, http_status, error_message, response_payload, attempts, scheduled_dispatch_at, created_at
                FROM forwarding_log
                WHERE id_pedido = :pid AND id_provider = :prov
                ORDER BY id DESC LIMIT 1
            ");
            $stLast->execute([':pid' => $idPedido, ':prov' => $idProvider]);
            $lastLog = $stLast->fetch(PDO::FETCH_ASSOC) ?: [];

            if (($lastLog['status'] ?? '') === 'cancelled') {
                return ['status' => 'cancelled', 'provider_nombre' => $row['provider_nombre']];
            }

            if ($row['id_estado'] !== null && in_array((int)$row['id_estado'], self::TERMINAL_STATES, true)) {
                return ['status' => 'terminal', 'provider_nombre' => $row['provider_nombre']];
            }

            $isScheduled = (($lastLog['status'] ?? '') === 'scheduled');
            $rowMerged = array_merge($row, [
                'error_message'    => $lastLog['error_message'] ?? null,
                'response_payload' => $lastLog['response_payload'] ?? null,
                'http_status'      => $lastLog['http_status'] ?? null,
                'last_log_status'  => $lastLog['status'] ?? null,
                'estado_reenvio'   => empty($lastLog)
                    ? 'never_sent'
                    : ($isScheduled ? 'scheduled' : ($lastLog['status'] === 'failed' ? 'failed' : 'paused')),
            ]);

            $provCfg = json_decode((string)($row['provider_config'] ?? '{}'), true) ?: [];
            $ruleCfg = json_decode((string)($row['rule_config_override'] ?? '{}'), true) ?: [];
            $diag    = self::diagnosticarPedido($rowMerged, array_merge($provCfg, $ruleCfg));

            $cpEfectivo = self::firstNonEmpty([
                $row['codigo_postal'] ?? '',
                $row['postalCode'] ?? '',
            ]);

            $schedFmt = null;
            if ($isScheduled && !empty($lastLog['scheduled_dispatch_at'])) {
                $schedCfgRow = null;
                try {
                    $stSc = $db->prepare("SELECT schedule_config FROM forwarding_rules WHERE id = :rid LIMIT 1");
                    $stSc->execute([':rid' => (int)$row['id_rule']]);
                    $schedCfgRow = $stSc->fetchColumn();
                } catch (Throwable $ignored) {}
                $schedCfg = ForwardingScheduleService::normalizeConfig($schedCfgRow);
                $schedFmt = ForwardingScheduleService::formatearDesdeUtc((string)$lastLog['scheduled_dispatch_at'], $schedCfg['timezone']);
                if (!empty($diag['campos_sugeridos_labels'])) {
                    $diag['motivo_resumen'] = 'Programado para ' . $schedFmt['local_label'] . ' — ⚠️ Revisa antes del corte: ' . implode(', ', $diag['campos_sugeridos_labels']) . '.';
                } else {
                    $diag['motivo_resumen'] = 'Programado para envío automático en corte: ' . $schedFmt['local_label'];
                }
            }

            return [
                'status'                  => $isScheduled ? 'scheduled' : 'pending',
                'id_pedido'               => (int)$row['id'],
                'numero_orden'            => (string)$row['numero_orden'],
                'provider_nombre'         => (string)$row['provider_nombre'],
                'estado_reenvio'          => $rowMerged['estado_reenvio'],
                'estado_reenvio_label'    => self::labelEstadoReenvio($rowMerged['estado_reenvio']),
                'scheduled_dispatch_at'   => $schedFmt ? $schedFmt['utc'] : null,
                'scheduled_local_label'   => $schedFmt ? $schedFmt['local_label'] : null,
                'scheduled_is_due'        => $schedFmt ? $schedFmt['is_due'] : false,
                'http_status'             => isset($lastLog['http_status']) ? (int)$lastLog['http_status'] : null,
                'attempts'                => (int)($lastLog['attempts'] ?? 0),
                'last_attempt_at'         => $lastLog['created_at'] ?? null,
                'motivo_resumen'          => $diag['motivo_resumen'],
                'respuesta_integracion'   => $diag['respuesta_integracion'],
                'campos_sugeridos'        => $diag['campos_sugeridos'],
                'campos_sugeridos_labels' => $diag['campos_sugeridos_labels'],
                'listo_para_reenvio'      => $diag['listo_para_reenvio'],
                'campos_actuales'         => [
                    'codigo_postal' => $cpEfectivo,
                    'direccion'     => (string)($row['direccion'] ?? ''),
                    'destinatario'  => (string)($row['destinatario'] ?? ''),
                    'telefono'      => (string)($row['telefono'] ?? ''),
                    'departamento'  => (string)($row['departamento_efectivo'] ?? ''),
                    'municipio'     => (string)($row['municipio_efectivo'] ?? ''),
                    'ubicacion'     => (string)($row['ubicacion_efectiva'] ?? ''),
                    'entre_calles'  => (string)($row['betweenStreets'] ?? ''),
                    'comentario'    => (string)($row['comentario'] ?? ''),
                    'zona'          => (string)($row['zona'] ?? ''),
                    'peso'          => $row['peso'] !== null ? (string)$row['peso'] : '',
                ],
            ];
        } catch (Throwable $e) {
            error_log('DovExpressPendingForwardingService::obtenerEstadoPedido error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Analiza el feedback de la integración DovExpress y los datos locales del pedido
     * para determinar qué campo(s) corregir.
     */
    public static function diagnosticarPedido(array $row, array $providerCfg = []): array
    {
        $errMsg  = trim((string)($row['error_message'] ?? ''));
        $respRaw = trim((string)($row['response_payload'] ?? ''));

        $errClean  = $errMsg !== '' ? (string)DovExpressProvider::sanitizeSensitiveData($errMsg) : '';
        $respDetail = '';

        if ($respRaw !== '') {
            $decoded = json_decode($respRaw, true);
            if (is_array($decoded)) {
                $cleanArr = DovExpressProvider::sanitizeSensitiveData($decoded);
                $parts = [];
                if (!empty($cleanArr['errorCode']) && is_string($cleanArr['errorCode'])) {
                    $parts[] = '[' . trim($cleanArr['errorCode']) . ']';
                }
                if (!empty($cleanArr['message']) && is_string($cleanArr['message'])) {
                    $parts[] = trim($cleanArr['message']);
                }
                if (!empty($cleanArr['data']) && is_array($cleanArr['data']) && array_is_list($cleanArr['data'])) {
                    $issues = [];
                    foreach ($cleanArr['data'] as $iss) {
                        if (!is_array($iss)) continue;
                        $p = !empty($iss['path']) && is_array($iss['path']) ? implode('.', $iss['path']) : '';
                        $m = trim((string)($iss['message'] ?? ''));
                        if ($p !== '' && $m !== '') {
                            $issues[] = "{$p}: {$m}";
                        } elseif ($m !== '') {
                            $issues[] = $m;
                        }
                    }
                    if (!empty($issues)) {
                        $parts[] = implode('; ', $issues);
                    }
                }
                $respDetail = trim(implode(' — ', array_filter($parts)));
                if ($respDetail === '') {
                    $respDetail = (string)json_encode($cleanArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            } else {
                $respDetail = (string)DovExpressProvider::sanitizeSensitiveData(mb_substr($respRaw, 0, 500, 'UTF-8'));
            }
        }

        $textoAnalisis = trim($errClean . ' ' . $respDetail);
        $camposSugeridos = [];

        if ($textoAnalisis !== '') {
            if (preg_match('/addressDetails\.postalCode|postal[_\s]?code|codigo[_\s]?postal|c[oó]digo postal|\bzip\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'codigo_postal';
            }
            if (preg_match('/addressDetails\.address|(?<!addressDetails\.)\baddress\b|direcci[oó]n/i', $textoAnalisis)) {
                $camposSugeridos[] = 'direccion';
            }
            if (preg_match('/contactDetails\.contactName|\bcontactName\b|\bdestinatario\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'destinatario';
            }
            if (preg_match('/contactDetails\.contactPhone|\bcontactPhone2?\b|\btel[eé]fono\b|\bphone\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'telefono';
            }
            if (preg_match('/addressDetails\.state|\bprovincia\b|\bdepartamento\b|\bdepartmentName\b|\bstate\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'departamento';
            }
            if (preg_match('/addressDetails\.region|\bcant[oó]n\b|\bmunicipio\b|\bmunicipalitiesName\b|\bregion\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'municipio';
            }
            if (preg_match('/addressDetails\.city|\bdistrito\b|\bbarrio\b|\bcity\b|\bubicaci[oó]n\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'ubicacion';
            }
            if (preg_match('/addressDetails\.notes|\bnotes\b|\bnotas\b|\bcomentario\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'comentario';
            }
            if (preg_match('/weightKg|lengthCm|widthCm|heightCm|\bpeso\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'peso';
            }
        }

        // Validación local de campos obligatorios según contrato DovExpressProvider
        $cpActual = self::firstNonEmpty([
            $row['codigo_postal'] ?? '',
            $row['postalCode'] ?? '',
        ]);
        $cpConfig = trim((string)($providerCfg['default_postal_code'] ?? ''));
        $dirActual = self::firstNonEmpty([
            $row['direccion'] ?? '',
            $row['Location'] ?? '',
            $row['betweenStreets'] ?? '',
        ]);
        $destActual = trim((string)($row['destinatario'] ?? ''));

        if ($cpActual === '' && $cpConfig === '') {
            $camposSugeridos[] = 'codigo_postal';
        }
        if ($dirActual === '') {
            $camposSugeridos[] = 'direccion';
        }
        if ($destActual === '') {
            $camposSugeridos[] = 'destinatario';
        }
        if (!empty($providerCfg['use_pricing_matrix'])) {
            $pesoActual = isset($row['peso']) && is_numeric($row['peso']) ? (float)$row['peso'] : 0.0;
            $pesoDef    = isset($providerCfg['default_weight_kg']) && is_numeric($providerCfg['default_weight_kg']) ? (float)$providerCfg['default_weight_kg'] : 0.0;
            if ($pesoActual <= 0 && $pesoDef <= 0) {
                $camposSugeridos[] = 'peso';
            }
        }

        $camposSugeridos = array_values(array_unique($camposSugeridos));
        $camposLabels = array_map(
            fn($k) => self::EDITABLE_FIELDS[$k]['label'] ?? $k,
            $camposSugeridos
        );

        // Construir motivo legible
        if ($errClean !== '') {
            $motivoResumen = $errClean;
        } elseif ($respDetail !== '') {
            $motivoResumen = $respDetail;
        } elseif (($row['estado_reenvio'] ?? '') === 'paused') {
            $motivoResumen = 'Pedido retenido en cola o pendiente de envío a DovExpress.';
        } elseif (!empty($camposLabels)) {
            $motivoResumen = 'Faltan datos requeridos para DovExpress: ' . implode(', ', $camposLabels) . '.';
        } else {
            $motivoResumen = 'Pedido aún no enviado a DovExpress (sin intento registrado).';
        }

        $listo = ($destActual !== '' && $dirActual !== '' && ($cpActual !== '' || $cpConfig !== ''));

        return [
            'motivo_resumen'          => $motivoResumen,
            'respuesta_integracion'   => $respDetail !== '' ? $respDetail : $errClean,
            'campos_sugeridos'        => $camposSugeridos,
            'campos_sugeridos_labels' => $camposLabels,
            'listo_para_reenvio'      => $listo,
        ];
    }

    /**
     * Busca códigos postales de Costa Rica (id_pais = 2) para autocompletar en la UI.
     */
    public static function buscarCpCostaRica(PDO $db, string $q = '', int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        $cleanQ = trim($q);

        try {
            $sql = "
                SELECT
                    cp.id,
                    cp.codigo_postal AS codigo_catalogo,
                    COALESCE(d.nombre, '') AS departamento,
                    COALESCE(m.nombre, '') AS municipio,
                    COALESCE(b.nombre, cp.nombre_localidad, '') AS barrio
                FROM codigos_postales cp
                LEFT JOIN departamentos d ON d.id = cp.id_departamento
                LEFT JOIN municipios m ON m.id = cp.id_municipio
                LEFT JOIN barrios b ON b.id = cp.id_barrio
                WHERE cp.id_pais = 2
                  AND (cp.activo IS NULL OR cp.activo = 1)
            ";
            $params = [];
            if ($cleanQ !== '') {
                $qSinCr = preg_replace('/^CR/i', '', strtoupper($cleanQ));
                $sql .= " AND (
                    cp.codigo_postal LIKE :q1
                    OR cp.codigo_postal LIKE :q2
                    OR COALESCE(d.nombre, '') LIKE :q3
                    OR COALESCE(m.nombre, '') LIKE :q4
                    OR COALESCE(b.nombre, cp.nombre_localidad, '') LIKE :q5
                )";
                $likeMain = '%' . $cleanQ . '%';
                $params[':q1'] = $likeMain;
                $params[':q2'] = '%' . $qSinCr . '%';
                $params[':q3'] = $likeMain;
                $params[':q4'] = $likeMain;
                $params[':q5'] = $likeMain;
            }
            $sql .= " ORDER BY cp.codigo_postal ASC LIMIT {$limit}";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $out = [];
            foreach ($rows as $r) {
                $cpCat = (string)$r['codigo_catalogo'];
                $cpClean = (string)preg_replace('/^CR/i', '', $cpCat);
                $out[] = [
                    'id'              => (int)$r['id'],
                    'codigo_postal'   => $cpClean,
                    'codigo_catalogo' => $cpCat,
                    'departamento'    => (string)$r['departamento'],
                    'municipio'       => (string)$r['municipio'],
                    'barrio'          => (string)$r['barrio'],
                ];
            }
            return $out;
        } catch (Throwable $e) {
            error_log('DovExpressPendingForwardingService::buscarCpCostaRica error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Actualiza un pedido individual con los datos corregidos y opcionalmente lo reenvía a DovExpress.
     */
    public static function actualizarPedidoYReenviar(
        PDO $db,
        int $idPedido,
        array $campos,
        int $userId,
        bool $isAdmin,
        bool $reenviar = true
    ): array {
        if ($idPedido <= 0) {
            return ['ok' => false, 'error' => 'ID de pedido inválido.'];
        }

        $pedido = self::cargarPedidoParaEdicion($db, $idPedido);
        if (!$pedido) {
            return ['ok' => false, 'error' => "Pedido #{$idPedido} no encontrado."];
        }

        if (!$isAdmin && (int)$pedido['id_proveedor'] !== $userId && (int)$pedido['id_cliente'] !== $userId) {
            return ['ok' => false, 'error' => 'No tienes permiso para modificar este pedido.'];
        }

        if ($pedido['id_estado'] !== null && in_array((int)$pedido['id_estado'], self::TERMINAL_STATES, true)) {
            return ['ok' => false, 'error' => 'No se puede editar ni reenviar un pedido en estado cerrado/terminal.'];
        }

        $regla = self::obtenerReglaDovExpressCliente($db, (int)$pedido['id_cliente']);
        if (!$regla) {
            return ['ok' => false, 'error' => 'El cliente del pedido no tiene una regla activa de DovExpress.'];
        }

        if (ForwardingModel::yaFueEnviadoExitosamente($idPedido, (int)$regla['id'])) {
            return ['ok' => false, 'error' => 'Este pedido ya fue enviado exitosamente a DovExpress.'];
        }

        // Normalizar entrada de campos (en edición individual, permitir limpiar campos opcionales si vienen)
        $normalizados = self::normalizarCamposEntrada($campos, true);
        if (!$normalizados['ok']) {
            return ['ok' => false, 'error' => $normalizados['error']];
        }

        try {
            $upd = self::aplicarActualizacionCamposPedido($db, $pedido, $normalizados['campos'], $userId, true);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Error al guardar cambios: ' . $e->getMessage()];
        }

        $resReenvio = null;
        if ($reenviar) {
            $resReenvio = self::reenviarPedidoDovExpress($db, $idPedido);
        }

        $estadoPost = self::obtenerEstadoPedido($db, $idPedido);

        return [
            'ok'            => true,
            'id_pedido'     => $idPedido,
            'numero_orden'  => (string)$pedido['numero_orden'],
            'actualizado'   => $upd['actualizado'],
            'cambios'       => $upd['cambios'],
            'reenvio'       => $resReenvio,
            'estado_pedido' => $estadoPost,
        ];
    }

    /**
     * Ejecuta el reenvío de un pedido específico a DovExpress.
     */
    public static function reenviarPedidoDovExpress(PDO $db, int $idPedido): array
    {
        if (!defined('FORWARDING_ENABLED') || !FORWARDING_ENABLED) {
            return [
                'success' => false,
                'skipped' => false,
                'message' => 'El módulo de forwarding está deshabilitado en este entorno.',
            ];
        }

        $stmt = $db->prepare("SELECT id, numero_orden, id_cliente, id_estado FROM pedidos WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $idPedido]);
        $pedido = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pedido) {
            return ['success' => false, 'skipped' => false, 'message' => "Pedido #{$idPedido} no encontrado."];
        }

        if ($pedido['id_estado'] !== null && in_array((int)$pedido['id_estado'], self::TERMINAL_STATES, true)) {
            return ['success' => false, 'skipped' => true, 'message' => 'Pedido en estado cerrado/terminal.'];
        }

        $regla = self::obtenerReglaDovExpressCliente($db, (int)$pedido['id_cliente']);
        if (!$regla) {
            return ['success' => false, 'skipped' => false, 'message' => 'Sin regla DovExpress activa para este cliente.'];
        }

        $idRule     = (int)$regla['id'];
        $idProvider = (int)$regla['id_provider'];

        if (ForwardingModel::yaFueEnviadoExitosamente($idPedido, $idRule)) {
            $okLog = ForwardingModel::obtenerLogExitoso($idPedido, $idRule);
            return [
                'success'  => true,
                'skipped'  => true,
                'tracking' => $okLog['external_order_id'] ?? null,
                'message'  => 'El pedido ya había sido enviado exitosamente a DovExpress.',
            ];
        }

        // Limpiar trabajos pendientes en logistics_queue para evitar colisiones
        if (file_exists(__DIR__ . '/LogisticsQueueService.php')) {
            require_once __DIR__ . '/LogisticsQueueService.php';
            LogisticsQueueService::cancelarTrabajosForwarding($idPedido);
        }

        // Reutilizar el último log no-exitoso para incrementar attempts y actualizar estado
        $stLast = $db->prepare("
            SELECT id FROM forwarding_log
            WHERE id_pedido = :pid
              AND id_provider = :prov
              AND status IN ('failed', 'paused', 'pending', 'scheduled')
            ORDER BY id DESC
            LIMIT 1
        ");
        $stLast->execute([':pid' => $idPedido, ':prov' => $idProvider]);
        $lastLogId = (int)($stLast->fetchColumn() ?: 0) ?: null;

        try {
            $res = ForwardingService::reintentarRegla($idPedido, $idRule, false, $lastLogId);
            $ok  = !empty($res['success']);
            $msg = (string)DovExpressProvider::sanitizeSensitiveData((string)($res['message'] ?? ($ok ? 'Enviado' : 'Error en reenvío')));
            $trk = $res['tracking_number'] ?? $res['numero_guia'] ?? $res['external_order_id'] ?? null;

            return [
                'success'     => $ok,
                'skipped'     => !empty($res['skipped']),
                'tracking'    => $trk ? (string)$trk : null,
                'http_status' => $res['http_status'] ?? null,
                'message'     => $msg,
            ];
        } catch (Throwable $e) {
            $errMsg = (string)DovExpressProvider::sanitizeSensitiveData($e->getMessage());
            return [
                'success' => false,
                'skipped' => false,
                'message' => $errMsg,
            ];
        }
    }

    /**
     * Reenvía un lote de pedidos seleccionados a DovExpress.
     */
    public static function reenviarLoteDovExpress(PDO $db, array $pedidoIds, int $userId, bool $isAdmin): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $pedidoIds), fn($v) => $v > 0)));
        if (empty($ids)) {
            return ['ok' => false, 'error' => 'Selecciona al menos un pedido para reenviar.'];
        }
        if (count($ids) > self::MAX_BATCH_RETRY) {
            $ids = array_slice($ids, 0, self::MAX_BATCH_RETRY);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("SELECT id, numero_orden, id_cliente, id_proveedor FROM pedidos WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        $porId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $porId[(int)$p['id']] = $p;
        }

        $exitosos = 0;
        $fallidos = 0;
        $omitidos = 0;
        $detalles = [];

        foreach ($ids as $pid) {
            $ped = $porId[$pid] ?? null;
            if (!$ped) {
                $fallidos++;
                $detalles[] = [
                    'id_pedido'    => $pid,
                    'numero_orden' => (string)$pid,
                    'status'       => 'error',
                    'tracking'     => null,
                    'message'      => 'Pedido no encontrado.',
                ];
                continue;
            }

            if (!$isAdmin && (int)$ped['id_proveedor'] !== $userId && (int)$ped['id_cliente'] !== $userId) {
                $fallidos++;
                $detalles[] = [
                    'id_pedido'    => $pid,
                    'numero_orden' => (string)$ped['numero_orden'],
                    'status'       => 'error',
                    'tracking'     => null,
                    'message'      => 'Sin permiso sobre este pedido.',
                ];
                continue;
            }

            $res = self::reenviarPedidoDovExpress($db, $pid);
            if (!empty($res['success'])) {
                if (!empty($res['skipped'])) {
                    $omitidos++;
                    $detalles[] = [
                        'id_pedido'    => $pid,
                        'numero_orden' => (string)$ped['numero_orden'],
                        'status'       => 'omitido',
                        'tracking'     => $res['tracking'] ?? null,
                        'message'      => $res['message'],
                    ];
                } else {
                    $exitosos++;
                    $detalles[] = [
                        'id_pedido'    => $pid,
                        'numero_orden' => (string)$ped['numero_orden'],
                        'status'       => 'ok',
                        'tracking'     => $res['tracking'] ?? null,
                        'message'      => $res['message'],
                    ];
                }
            } else {
                $fallidos++;
                $detalles[] = [
                    'id_pedido'    => $pid,
                    'numero_orden' => (string)$ped['numero_orden'],
                    'status'       => 'error',
                    'tracking'     => null,
                    'message'      => $res['message'],
                ];
            }
        }

        return [
            'ok'       => true,
            'total'    => count($ids),
            'exitosos' => $exitosos,
            'fallidos' => $fallidos,
            'omitidos' => $omitidos,
            'detalles' => $detalles,
        ];
    }

    /**
     * Genera el libro Excel (.xlsx) con los pedidos pendientes de DovExpress,
     * feedback exacto de la integración, campos faltantes resaltados y
     * segunda hoja con el catálogo de códigos postales de Costa Rica.
     */
    public static function generarSpreadsheetPendientes(
        PDO $db,
        int $userId,
        bool $isAdmin,
        array $filtros = []
    ): Spreadsheet {
        $filtros['limit'] = self::MAX_BULK_ROWS;
        $data  = self::listarPendientes($db, $userId, $isAdmin, $filtros);
        $items = $data['items'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::SHEET_PENDIENTES);

        $headers = [
            'A1' => 'numero_orden',
            'B1' => 'estado_reenvio',
            'C1' => 'motivo_error',
            'D1' => 'campos_faltantes',
            'E1' => 'codigo_postal',
            'F1' => 'direccion',
            'G1' => 'destinatario',
            'H1' => 'telefono',
            'I1' => 'departamento',
            'J1' => 'municipio',
            'K1' => 'ubicacion',
            'L1' => 'entre_calles',
            'M1' => 'comentario',
            'N1' => 'peso',
        ];

        foreach ($headers as $cell => $label) {
            $sheet->setCellValue($cell, $label);
        }

        // Estilos de encabezado por grupo
        $baseHeaderStyle = [
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
                'wrapText'   => true,
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
        ];

        $sheet->getStyle('A1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '061C4C']],
        ]);
        $sheet->getStyle('B1:D1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '991B1B']],
        ]);
        $sheet->getStyle('E1:N1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F5132']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $fieldToCol = [
            'codigo_postal' => 'E',
            'direccion'     => 'F',
            'destinatario'  => 'G',
            'telefono'      => 'H',
            'departamento'  => 'I',
            'municipio'     => 'J',
            'ubicacion'     => 'K',
            'entre_calles'  => 'L',
            'comentario'    => 'M',
            'peso'          => 'N',
        ];

        $rowNum = 2;
        foreach ($items as $it) {
            $sheet->setCellValueExplicit("A{$rowNum}", (string)$it['numero_orden'], DataType::TYPE_STRING);
            $sheet->setCellValue("B{$rowNum}", $it['estado_reenvio_label']);
            $sheet->setCellValue("C{$rowNum}", $it['motivo_resumen']);
            $sheet->setCellValue("D{$rowNum}", implode(', ', $it['campos_sugeridos_labels']));
            $sheet->setCellValueExplicit("E{$rowNum}", (string)$it['codigo_postal'], DataType::TYPE_STRING);
            $sheet->setCellValue("F{$rowNum}", (string)$it['direccion']);
            $sheet->setCellValue("G{$rowNum}", (string)$it['destinatario']);
            $sheet->setCellValueExplicit("H{$rowNum}", (string)$it['telefono'], DataType::TYPE_STRING);
            $sheet->setCellValue("I{$rowNum}", (string)$it['departamento']);
            $sheet->setCellValue("J{$rowNum}", (string)$it['municipio']);
            $sheet->setCellValue("K{$rowNum}", (string)$it['ubicacion']);
            $sheet->setCellValue("L{$rowNum}", (string)$it['entre_calles']);
            $sheet->setCellValue("M{$rowNum}", (string)$it['comentario']);
            $sheet->setCellValue("N{$rowNum}", $it['peso'] !== '' ? (string)$it['peso'] : '');

            // Formato texto para evitar que Excel elimine ceros iniciales o trunque dígitos
            $sheet->getStyle("A{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getStyle("E{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getStyle("H{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

            // Fondo sutil para columnas de diagnóstico (solo lectura)
            $sheet->getStyle("B{$rowNum}:D{$rowNum}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF2F2']],
            ]);

            // Resaltar celdas editables reportadas por DovExpress o vacías requeridas
            foreach ($it['campos_sugeridos'] as $campo) {
                if (isset($fieldToCol[$campo])) {
                    $colLetter = $fieldToCol[$campo];
                    $sheet->getStyle("{$colLetter}{$rowNum}")->applyFromArray([
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFF3CD']],
                        'borders' => [
                            'outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => 'D97706']],
                        ],
                    ]);
                }
            }

            $sheet->getStyle("C{$rowNum}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("F{$rowNum}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("A{$rowNum}:N{$rowNum}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

            $rowNum++;
        }

        // Configurar formato texto en columnas E y H para nuevas filas si el usuario agrega
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('E:E')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('H:H')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        $colWidths = [
            'A' => 16,
            'B' => 18,
            'C' => 48,
            'D' => 24,
            'E' => 16,
            'F' => 42,
            'G' => 26,
            'H' => 16,
            'I' => 20,
            'J' => 22,
            'K' => 22,
            'L' => 26,
            'M' => 28,
            'N' => 12,
        ];
        foreach ($colWidths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $sheet->freezePane('A2');
        $lastRow = max(1, $rowNum - 1);
        $sheet->setAutoFilter("A1:N{$lastRow}");

        // Hoja 2: Catálogo de códigos postales Costa Rica
        $catSheet = $spreadsheet->createSheet();
        $catSheet->setTitle(self::SHEET_CATALOGO);
        $catSheet->setCellValue('A1', 'codigo_postal');
        $catSheet->setCellValue('B1', 'provincia');
        $catSheet->setCellValue('C1', 'canton');
        $catSheet->setCellValue('D1', 'distrito');
        $catSheet->getStyle('A1:D1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B4EA2']],
        ]);
        $catSheet->getRowDimension(1)->setRowHeight(24);

        $cps = self::buscarCpCostaRica($db, '', 2000);
        $cpRow = 2;
        foreach ($cps as $cpItem) {
            $catSheet->setCellValueExplicit("A{$cpRow}", $cpItem['codigo_postal'], DataType::TYPE_STRING);
            $catSheet->getStyle("A{$cpRow}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $catSheet->setCellValue("B{$cpRow}", $cpItem['departamento']);
            $catSheet->setCellValue("C{$cpRow}", $cpItem['municipio']);
            $catSheet->setCellValue("D{$cpRow}", $cpItem['barrio']);
            $cpRow++;
        }
        $catSheet->getColumnDimension('A')->setWidth(16);
        $catSheet->getColumnDimension('B')->setWidth(22);
        $catSheet->getColumnDimension('C')->setWidth(26);
        $catSheet->getColumnDimension('D')->setWidth(32);
        $catSheet->freezePane('A2');
        $lastCpRow = max(1, $cpRow - 1);
        $catSheet->setAutoFilter("A1:D{$lastCpRow}");

        // Dejar activa siempre la hoja 1
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Envía un Spreadsheet como descarga .xlsx al navegador.
     */
    public static function outputSpreadsheetDownload(Spreadsheet $spreadsheet, string $filename): void
    {
        if (ob_get_length()) {
            ob_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /**
     * Parsea un archivo .xlsx, .xls o .csv subido para corrección de pedidos DovExpress.
     * En archivos Excel lee explícitamente la hoja "Pendientes DovExpress" (o índice 0)
     * aunque el usuario haya guardado estando posicionado en "Catalogo CP CR".
     */
    public static function parseUploadedFile(array $file): array
    {
        if (!isset($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Error al recibir el archivo. Código: ' . ($file['error'] ?? 'desconocido'));
        }

        $tmpPath  = (string)$file['tmp_name'];
        $original = (string)($file['name'] ?? 'archivo.xlsx');
        $ext      = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        if ($ext === 'csv') {
            $rawRows = self::leerCsvCrudo($tmpPath);
        } elseif (in_array($ext, ['xlsx', 'xls'], true)) {
            $rawRows = self::leerExcelCrudo($tmpPath);
        } else {
            throw new RuntimeException("Formato no soportado: .{$ext}. Usa .xlsx, .xls o .csv.");
        }

        if (empty($rawRows)) {
            throw new RuntimeException('El archivo está vacío o no contiene encabezados.');
        }

        $rawHeaders = array_shift($rawRows);
        $headers    = self::normalizarHeaders($rawHeaders);

        $rows    = [];
        $lineNum = 1;
        foreach ($rawRows as $raw) {
            $lineNum++;
            if (!is_array($raw) || empty(array_filter($raw, fn($v) => $v !== null && trim((string)$v) !== ''))) {
                continue;
            }
            if (count($rows) >= self::MAX_BULK_ROWS) {
                throw new RuntimeException('El archivo excede el límite de ' . self::MAX_BULK_ROWS . ' filas.');
            }
            $mapped = self::mapearFila($headers, $raw, $lineNum);
            if ($mapped !== null) {
                $rows[] = $mapped;
            }
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Genera la vista previa y validaciones de un Excel/CSV subido para corregir
     * pedidos pendientes de DovExpress.
     */
    public static function bulkCorreccionPreview(PDO $db, array $file, int $userId, bool $isAdmin): array
    {
        $parsed  = self::parseUploadedFile($file);
        $headers = $parsed['headers'];
        $rows    = $parsed['rows'];

        $hasId    = in_array('id_pedido', $headers, true);
        $hasOrden = in_array('numero_orden', $headers, true);
        if (!$hasId && !$hasOrden) {
            return [
                'ok'    => false,
                'error' => 'El archivo debe incluir la columna numero_orden o id_pedido.',
            ];
        }

        $editableKeys = array_keys(self::EDITABLE_FIELDS);
        $colsEditablesDetectadas = array_values(array_intersect($editableKeys, $headers));
        if (empty($colsEditablesDetectadas)) {
            return [
                'ok'    => false,
                'error' => 'El archivo no contiene ninguna columna editable (ej: codigo_postal, direccion, destinatario, telefono, departamento, municipio, ubicacion, entre_calles, comentario, peso).',
            ];
        }

        if (empty($rows)) {
            return ['ok' => false, 'error' => 'El archivo no contiene filas con datos para procesar.'];
        }

        // Recopilar identificadores para consulta batch
        $idPedidos = [];
        $numOrden  = [];
        foreach ($rows as $row) {
            if (!empty($row['id_pedido']) && is_numeric($row['id_pedido'])) {
                $idPedidos[] = (int)$row['id_pedido'];
            }
            if (!empty($row['numero_orden'])) {
                $numOrden[] = trim((string)$row['numero_orden']);
            }
        }
        $idPedidos = array_values(array_unique($idPedidos));
        $numOrden  = array_values(array_unique($numOrden));

        $selectCols = "
            p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
            p.codigo_postal, p.postalCode, p.departmentName, p.municipalitiesName,
            p.Location, p.betweenStreets, p.comentario, p.zona, p.peso,
            p.id_estado, p.id_cliente, p.id_proveedor, p.id_pais,
            p.id_departamento, p.id_municipio, p.id_barrio,
            COALESCE(NULLIF(dep.nombre, ''), p.departmentName, '') AS departamento_efectivo,
            COALESCE(NULLIF(mun.nombre, ''), p.municipalitiesName, '') AS municipio_efectivo,
            COALESCE(NULLIF(bar.nombre, ''), p.Location, '') AS ubicacion_efectiva
        ";
        $baseJoins = "
            FROM pedidos p
            LEFT JOIN departamentos dep ON dep.id = p.id_departamento
            LEFT JOIN municipios mun ON mun.id = p.id_municipio
            LEFT JOIN barrios bar ON bar.id = p.id_barrio
        ";

        $pedidosById    = [];
        $pedidosByOrden = [];

        if (!empty($idPedidos)) {
            $ph     = implode(',', array_fill(0, count($idPedidos), '?'));
            $sql    = "SELECT {$selectCols} {$baseJoins} WHERE p.id IN ({$ph})";
            $params = $idPedidos;
            if (!$isAdmin) {
                $sql     .= " AND (p.id_proveedor = ? OR p.id_cliente = ?)";
                $params[] = $userId;
                $params[] = $userId;
            }
            $st = $db->prepare($sql);
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $pedidosById[(int)$p['id']] = $p;
            }
        }

        if (!empty($numOrden)) {
            $ph     = implode(',', array_fill(0, count($numOrden), '?'));
            $sql    = "SELECT {$selectCols} {$baseJoins} WHERE CAST(p.numero_orden AS CHAR) IN ({$ph})";
            $params = $numOrden;
            if (!$isAdmin) {
                $sql     .= " AND (p.id_proveedor = ? OR p.id_cliente = ?)";
                $params[] = $userId;
                $params[] = $userId;
            }
            $st = $db->prepare($sql);
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $k = trim((string)$p['numero_orden']);
                if (isset($pedidosByOrden[$k])) {
                    $pedidosByOrden[$k] = 'AMBIGUO';
                } else {
                    $pedidosByOrden[$k] = $p;
                }
            }
        }

        // Precargar reglas DovExpress activas por cliente
        $reglasPorCliente = [];
        $stReg = $db->query("
            SELECT fr.id, fr.id_cliente, fr.id_provider, fr.config_override,
                   fp.default_config AS provider_config
            FROM forwarding_rules fr
            INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
            WHERE fr.activo = 1
              AND fp.activo = 1
              AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
        ");
        foreach ($stReg->fetchAll(PDO::FETCH_ASSOC) as $rr) {
            $reglasPorCliente[(int)$rr['id_cliente']] = $rr;
        }

        // Precargar pedidos ya enviados exitosamente a DovExpress
        $allMatchedIds = array_values(array_unique(array_merge(
            array_keys($pedidosById),
            array_map(fn($p) => is_array($p) ? (int)$p['id'] : 0, array_values($pedidosByOrden))
        )));
        $allMatchedIds = array_values(array_filter($allMatchedIds, fn($v) => $v > 0));
        $mapaEstado = self::obtenerMapaEstadoPorPedidos($db, $allMatchedIds);
        $yaEnviadosSet = array_flip($mapaEstado['exitosos']);

        $errores      = [];
        $advertencias = [];
        $rowsValidadas = [];
        $vistosPedido = [];

        foreach ($rows as $row) {
            $line = (int)($row['_line'] ?? 0);
            $ip   = !empty($row['id_pedido']) && is_numeric($row['id_pedido']) ? (int)$row['id_pedido'] : null;
            $no   = !empty($row['numero_orden']) ? trim((string)$row['numero_orden']) : null;

            if ($ip === null && $no === null) {
                $errores[] = "Fila {$line}: Falta numero_orden o id_pedido.";
                continue;
            }

            $pedido = null;
            if ($ip !== null) {
                $pedido = $pedidosById[$ip] ?? null;
                if (!$pedido) {
                    $errores[] = "Fila {$line}: Pedido id {$ip} no encontrado o sin permiso.";
                    continue;
                }
            } else {
                $match = $pedidosByOrden[$no] ?? null;
                if ($match === null) {
                    $errores[] = "Fila {$line}: Pedido #{$no} no encontrado o sin permiso.";
                    continue;
                }
                if ($match === 'AMBIGUO') {
                    $errores[] = "Fila {$line}: El número de orden #{$no} está duplicado en más de un pedido; usa id_pedido.";
                    continue;
                }
                $pedido = $match;
            }

            $pid = (int)$pedido['id'];
            if (isset($vistosPedido[$pid])) {
                $advertencias[] = "Fila {$line}: Pedido #{$pedido['numero_orden']} repetido en el archivo (se omitirá este duplicado).";
                continue;
            }
            $vistosPedido[$pid] = true;

            if ($pedido['id_estado'] !== null && in_array((int)$pedido['id_estado'], self::TERMINAL_STATES, true)) {
                $errores[] = "Fila {$line} (#{$pedido['numero_orden']}): El pedido está en un estado cerrado/terminal y no puede editarse.";
                continue;
            }

            $regla = $reglasPorCliente[(int)$pedido['id_cliente']] ?? null;
            if (!$regla) {
                $errores[] = "Fila {$line} (#{$pedido['numero_orden']}): El cliente del pedido no tiene regla DovExpress activa.";
                continue;
            }

            $yaEnviado = isset($yaEnviadosSet[$pid]);
            if ($yaEnviado) {
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): Ya fue enviado exitosamente a DovExpress; no se volverá a reenviar.";
            }

            // Extraer campos editables presentes en el archivo (nulos = no sobrescribir)
            $camposPropuestos = [];
            foreach ($colsEditablesDetectadas as $k) {
                if (array_key_exists($k, $row) && $row[$k] !== null) {
                    $val = trim((string)$row[$k]);
                    if ($val !== '') {
                        $camposPropuestos[$k] = $val;
                    }
                }
            }

            $normCheck = self::normalizarCamposEntrada($camposPropuestos, false);
            if (!$normCheck['ok']) {
                $errores[] = "Fila {$line} (#{$pedido['numero_orden']}): " . $normCheck['error'];
                continue;
            }

            $diff = self::calcularDiffCampos($pedido, $normCheck['campos']);

            // Evaluar cómo quedaría el pedido tras aplicar los cambios
            $simRow = $pedido;
            foreach ($normCheck['campos'] as $k => $v) {
                if ($k === 'codigo_postal') {
                    $simRow['codigo_postal'] = $v;
                    $simRow['postalCode']    = $v;
                } elseif (isset(self::EDITABLE_FIELDS[$k])) {
                    $col = self::EDITABLE_FIELDS[$k]['col'];
                    $simRow[$col] = $v;
                }
            }
            $provCfg = json_decode((string)($regla['provider_config'] ?? '{}'), true) ?: [];
            $ruleCfg = json_decode((string)($regla['config_override'] ?? '{}'), true) ?: [];
            $diagDespues = self::diagnosticarPedido($simRow, array_merge($provCfg, $ruleCfg));

            if (empty($diff['cambios']) && !$yaEnviado) {
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): Sin cambios detectados en las columnas editables.";
            }
            if (!$diagDespues['listo_para_reenvio'] && !$yaEnviado) {
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): Aún faltan campos requeridos tras editar (" . implode(', ', $diagDespues['campos_sugeridos_labels']) . ").";
            }

            $rowsValidadas[] = [
                '_line'                   => $line,
                'id_pedido'               => $pid,
                'numero_orden'            => (string)$pedido['numero_orden'],
                'destinatario'            => (string)($simRow['destinatario'] ?? ''),
                'ya_enviado'              => $yaEnviado,
                'campos_nuevos'           => $diff['campos_nuevos'],
                'cambios'                 => $diff['cambios'],
                'tiene_cambios'           => !empty($diff['cambios']),
                'listo_para_reenvio'      => $diagDespues['listo_para_reenvio'],
                'campos_faltantes_labels' => $diagDespues['campos_sugeridos_labels'],
            ];
        }

        $conCambios = count(array_filter($rowsValidadas, fn($r) => !empty($r['tiene_cambios'])));
        $sinCambios = count($rowsValidadas) - $conCambios;

        return [
            'ok'            => true,
            'summary'       => [
                'total'       => count($rowsValidadas) + count($errores),
                'validas'     => count($rowsValidadas),
                'con_cambios' => $conCambios,
                'sin_cambios' => $sinCambios,
                'errores'     => count($errores),
                'advertencias'=> count($advertencias),
            ],
            'cols_detectadas' => $colsEditablesDetectadas,
            'errores'         => $errores,
            'advertencias'    => $advertencias,
            'rows'            => $rowsValidadas,
        ];
    }

    /**
     * Aplica las correcciones validadas del archivo Excel/CSV y ejecuta el reenvío
     * automático a DovExpress.
     */
    public static function bulkCorreccionCommit(
        PDO $db,
        array $job,
        int $userId,
        bool $isAdmin,
        bool $reenviar = true,
        bool $reenviarSinCambios = false
    ): array {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $rows = is_array($job['rows'] ?? null) ? $job['rows'] : [];
        $archivoNombre = (string)($job['archivo'] ?? 'dovexpress_bulk.xlsx');

        $actualizados       = 0;
        $sinCambios         = 0;
        $reenviadosOk       = 0;
        $reenviadosError    = 0;
        $omitidosYaEnviados = 0;
        $detalles           = [];

        foreach ($rows as $row) {
            $idPedido  = (int)($row['id_pedido'] ?? 0);
            $numOrden  = (string)($row['numero_orden'] ?? $idPedido);
            $yaEnviado = !empty($row['ya_enviado']);
            $camposNuevos = is_array($row['campos_nuevos'] ?? null) ? $row['campos_nuevos'] : [];

            $pedido = self::cargarPedidoParaEdicion($db, $idPedido);
            if (!$pedido) {
                $reenviadosError++;
                $detalles[] = [
                    'id_pedido'      => $idPedido,
                    'numero_orden'   => $numOrden,
                    'destinatario'   => (string)($row['destinatario'] ?? ''),
                    'actualizado'    => false,
                    'reenvio_status' => 'error',
                    'tracking'       => null,
                    'mensaje'        => 'Pedido no encontrado al confirmar.',
                ];
                continue;
            }

            if (!$isAdmin && (int)$pedido['id_proveedor'] !== $userId && (int)$pedido['id_cliente'] !== $userId) {
                $reenviadosError++;
                $detalles[] = [
                    'id_pedido'      => $idPedido,
                    'numero_orden'   => $numOrden,
                    'destinatario'   => (string)$pedido['destinatario'],
                    'actualizado'    => false,
                    'reenvio_status' => 'error',
                    'tracking'       => null,
                    'mensaje'        => 'Sin permiso sobre este pedido.',
                ];
                continue;
            }

            $fueActualizado = false;
            if (!empty($camposNuevos)) {
                try {
                    $upd = self::aplicarActualizacionCamposPedido($db, $pedido, $camposNuevos, $userId, false);
                    $fueActualizado = $upd['actualizado'];
                    if ($fueActualizado) {
                        $actualizados++;
                    } else {
                        $sinCambios++;
                    }
                } catch (Throwable $e) {
                    $reenviadosError++;
                    $detalles[] = [
                        'id_pedido'      => $idPedido,
                        'numero_orden'   => $numOrden,
                        'destinatario'   => (string)$pedido['destinatario'],
                        'actualizado'    => false,
                        'reenvio_status' => 'error',
                        'tracking'       => null,
                        'mensaje'        => 'Error al actualizar: ' . $e->getMessage(),
                    ];
                    continue;
                }
            } else {
                $sinCambios++;
            }

            if ($yaEnviado) {
                $omitidosYaEnviados++;
                $detalles[] = [
                    'id_pedido'      => $idPedido,
                    'numero_orden'   => $numOrden,
                    'destinatario'   => (string)($row['destinatario'] ?? $pedido['destinatario']),
                    'actualizado'    => $fueActualizado,
                    'reenvio_status' => 'omitido',
                    'tracking'       => null,
                    'mensaje'        => 'Ya enviado previamente a DovExpress (no reenviado).',
                ];
                continue;
            }

            if (!$reenviar || (!$fueActualizado && !$reenviarSinCambios)) {
                $detalles[] = [
                    'id_pedido'      => $idPedido,
                    'numero_orden'   => $numOrden,
                    'destinatario'   => (string)($row['destinatario'] ?? $pedido['destinatario']),
                    'actualizado'    => $fueActualizado,
                    'reenvio_status' => 'no_solicitado',
                    'tracking'       => null,
                    'mensaje'        => $fueActualizado
                        ? 'Datos actualizados (reenvío no ejecutado).'
                        : 'Sin cambios en el archivo.',
                ];
                continue;
            }

            $resReenvio = self::reenviarPedidoDovExpress($db, $idPedido);
            if (!empty($resReenvio['success'])) {
                if (!empty($resReenvio['skipped'])) {
                    $omitidosYaEnviados++;
                    $detalles[] = [
                        'id_pedido'      => $idPedido,
                        'numero_orden'   => $numOrden,
                        'destinatario'   => (string)($row['destinatario'] ?? $pedido['destinatario']),
                        'actualizado'    => $fueActualizado,
                        'reenvio_status' => 'omitido',
                        'tracking'       => $resReenvio['tracking'] ?? null,
                        'mensaje'        => $resReenvio['message'],
                    ];
                } else {
                    $reenviadosOk++;
                    $detalles[] = [
                        'id_pedido'      => $idPedido,
                        'numero_orden'   => $numOrden,
                        'destinatario'   => (string)($row['destinatario'] ?? $pedido['destinatario']),
                        'actualizado'    => $fueActualizado,
                        'reenvio_status' => 'ok',
                        'tracking'       => $resReenvio['tracking'] ?? null,
                        'mensaje'        => $resReenvio['message'],
                    ];
                }
            } else {
                $reenviadosError++;
                $detalles[] = [
                    'id_pedido'      => $idPedido,
                    'numero_orden'   => $numOrden,
                    'destinatario'   => (string)($row['destinatario'] ?? $pedido['destinatario']),
                    'actualizado'    => $fueActualizado,
                    'reenvio_status' => 'error',
                    'tracking'       => null,
                    'mensaje'        => $resReenvio['message'],
                ];
            }
        }

        // Registrar trazabilidad en importaciones_csv
        try {
            $ins = $db->prepare("
                INSERT INTO importaciones_csv
                    (id_usuario, archivo_nombre, filas_totales, filas_exitosas, filas_error, estado)
                VALUES
                    (:uid, :arch, :total, :ok, :err, 'completado')
            ");
            $ins->execute([
                ':uid'   => $userId,
                ':arch'  => mb_substr('bulk_dovexpress_' . $archivoNombre, 0, 250, 'UTF-8'),
                ':total' => count($rows),
                ':ok'    => $actualizados,
                ':err'   => $reenviadosError,
            ]);
        } catch (Throwable $eLog) {
            error_log('DovExpressPendingForwardingService importaciones_csv log error: ' . $eLog->getMessage());
        }

        return [
            'total'                => count($rows),
            'actualizados'         => $actualizados,
            'sin_cambios'          => $sinCambios,
            'reenviados_ok'        => $reenviadosOk,
            'reenviados_error'     => $reenviadosError,
            'omitidos_ya_enviados' => $omitidosYaEnviados,
            'detalles'             => $detalles,
        ];
    }

    // =========================================================================
    // HELPERS PRIVADOS
    // =========================================================================

    private static function obtenerReglaDovExpressCliente(PDO $db, int $idCliente): ?array
    {
        if ($idCliente <= 0) {
            return null;
        }
        $stmt = $db->prepare("
            SELECT fr.*, fp.nombre AS provider_nombre, fp.slug, fp.default_config AS provider_config
            FROM forwarding_rules fr
            INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
            WHERE fr.id_cliente = :cid
              AND fr.activo = 1
              AND fp.activo = 1
              AND (fp.slug = 'dovexpress' OR fp.slug LIKE '%dovexpress%')
            ORDER BY fr.id ASC
            LIMIT 1
        ");
        $stmt->execute([':cid' => $idCliente]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function cargarPedidoParaEdicion(PDO $db, int $idPedido): ?array
    {
        $stmt = $db->prepare("
            SELECT
                p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                p.codigo_postal, p.postalCode, p.departmentName, p.municipalitiesName,
                p.Location, p.betweenStreets, p.comentario, p.zona, p.peso,
                p.id_estado, p.id_cliente, p.id_proveedor, p.id_pais,
                p.id_departamento, p.id_municipio, p.id_barrio,
                COALESCE(NULLIF(dep.nombre, ''), p.departmentName, '') AS departamento_efectivo,
                COALESCE(NULLIF(mun.nombre, ''), p.municipalitiesName, '') AS municipio_efectivo,
                COALESCE(NULLIF(bar.nombre, ''), p.Location, '') AS ubicacion_efectiva
            FROM pedidos p
            LEFT JOIN departamentos dep ON dep.id = p.id_departamento
            LEFT JOIN municipios mun ON mun.id = p.id_municipio
            LEFT JOIN barrios bar ON bar.id = p.id_barrio
            WHERE p.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $idPedido]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function normalizarCamposEntrada(array $campos, bool $allowEmptyOptional): array
    {
        $out = [];
        foreach (self::EDITABLE_FIELDS as $key => $meta) {
            if (!array_key_exists($key, $campos)) {
                continue;
            }
            $raw = $campos[$key];
            if ($raw === null) {
                continue;
            }
            $val = trim((string)$raw);

            if ($val === '' && !$allowEmptyOptional) {
                continue;
            }

            if ($key === 'peso') {
                if ($val === '') {
                    $out[$key] = '';
                    continue;
                }
                $numStr = str_replace(',', '.', $val);
                if (!is_numeric($numStr) || (float)$numStr <= 0) {
                    return ['ok' => false, 'error' => 'El peso debe ser un número mayor a 0.'];
                }
                $out[$key] = number_format((float)$numStr, 2, '.', '');
                continue;
            }

            if (in_array($key, ['destinatario', 'direccion', 'codigo_postal'], true) && $allowEmptyOptional && $val === '') {
                return ['ok' => false, 'error' => "El campo {$meta['label']} es obligatorio para DovExpress y no puede quedar vacío."];
            }

            if (mb_strlen($val, 'UTF-8') > $meta['max']) {
                return ['ok' => false, 'error' => "{$meta['label']} excede el máximo de {$meta['max']} caracteres."];
            }

            $out[$key] = $val;
        }

        return ['ok' => true, 'campos' => $out];
    }

    private static function calcularDiffCampos(array $pedidoActual, array $camposPropuestos): array
    {
        $cambios = [];
        $nuevos  = [];

        foreach ($camposPropuestos as $key => $nuevoVal) {
            if (!isset(self::EDITABLE_FIELDS[$key])) {
                continue;
            }
            if ($key === 'codigo_postal') {
                $actualCp1 = trim((string)($pedidoActual['codigo_postal'] ?? ''));
                $actualCp2 = trim((string)($pedidoActual['postalCode'] ?? ''));
                if ($nuevoVal !== $actualCp1 || $nuevoVal !== $actualCp2) {
                    $cambios['codigo_postal'] = [
                        'label' => self::EDITABLE_FIELDS[$key]['label'],
                        'antes' => $actualCp1 !== '' ? $actualCp1 : $actualCp2,
                        'nuevo' => $nuevoVal,
                    ];
                    $nuevos['codigo_postal'] = $nuevoVal;
                }
                continue;
            }

            $col = self::EDITABLE_FIELDS[$key]['col'];
            $actualVal = match ($key) {
                'departamento' => trim((string)($pedidoActual['departamento_efectivo'] ?? $pedidoActual['departmentName'] ?? '')),
                'municipio'    => trim((string)($pedidoActual['municipio_efectivo'] ?? $pedidoActual['municipalitiesName'] ?? '')),
                'ubicacion'    => trim((string)($pedidoActual['ubicacion_efectiva'] ?? $pedidoActual['Location'] ?? '')),
                'peso'         => ($pedidoActual['peso'] !== null && $pedidoActual['peso'] !== '')
                    ? number_format((float)$pedidoActual['peso'], 2, '.', '')
                    : '',
                default        => trim((string)($pedidoActual[$col] ?? '')),
            };

            if ((string)$nuevoVal !== (string)$actualVal) {
                $cambios[$key] = [
                    'label' => self::EDITABLE_FIELDS[$key]['label'],
                    'antes' => $actualVal,
                    'nuevo' => (string)$nuevoVal,
                ];
                $nuevos[$key] = (string)$nuevoVal;
            }
        }

        return ['cambios' => $cambios, 'campos_nuevos' => $nuevos];
    }

    /**
     * Aplica actualización en `pedidos` sincronizando:
     *  - `codigo_postal` + `postalCode` (string preservando ceros)
     *  - Geografía (`departmentName` + `id_departamento`, `municipalitiesName` + `id_municipio`, `Location` + `id_barrio`)
     */
    private static function aplicarActualizacionCamposPedido(
        PDO $db,
        array $pedidoActual,
        array $campos,
        int $userId,
        bool $recalcularDiff = true
    ): array {
        $idPedido = (int)$pedidoActual['id'];
        if ($recalcularDiff) {
            $diff = self::calcularDiffCampos($pedidoActual, $campos);
            $camposAplicar = $diff['campos_nuevos'];
            $cambiosMeta   = $diff['cambios'];
        } else {
            $camposAplicar = $campos;
            $cambiosMeta   = [];
            foreach ($campos as $k => $v) {
                $cambiosMeta[$k] = ['antes' => '', 'nuevo' => $v];
            }
        }

        if (empty($camposAplicar)) {
            return ['actualizado' => false, 'cambios' => []];
        }

        $sets   = [];
        $params = [':id' => $idPedido];
        $antes  = [];
        $despues = [];

        $idPais = !empty($pedidoActual['id_pais']) ? (int)$pedidoActual['id_pais'] : 2;
        $effectiveIdDepto = !empty($pedidoActual['id_departamento']) ? (int)$pedidoActual['id_departamento'] : null;
        $effectiveIdMuni  = !empty($pedidoActual['id_municipio']) ? (int)$pedidoActual['id_municipio'] : null;

        if (array_key_exists('codigo_postal', $camposAplicar)) {
            $cpVal = (string)$camposAplicar['codigo_postal'];
            $sets[] = 'codigo_postal = :codigo_postal';
            $sets[] = 'postalCode = :postalCode';
            $params[':codigo_postal'] = $cpVal !== '' ? $cpVal : null;
            $params[':postalCode']    = $cpVal !== '' ? $cpVal : null;
            $antes['codigo_postal']   = $pedidoActual['codigo_postal'] ?? $pedidoActual['postalCode'] ?? null;
            $despues['codigo_postal'] = $cpVal;
            $despues['postalCode']    = $cpVal;
        }

        foreach (['direccion', 'destinatario', 'telefono', 'entre_calles', 'comentario', 'zona'] as $simpleKey) {
            if (!array_key_exists($simpleKey, $camposAplicar)) {
                continue;
            }
            $col = self::EDITABLE_FIELDS[$simpleKey]['col'];
            $val = (string)$camposAplicar[$simpleKey];
            $sets[] = "{$col} = :{$col}";
            $params[":{$col}"] = $val !== '' ? $val : null;
            $antes[$col]   = $pedidoActual[$col] ?? null;
            $despues[$col] = $val !== '' ? $val : null;
        }

        if (array_key_exists('peso', $camposAplicar)) {
            $pesoVal = $camposAplicar['peso'] !== '' ? (float)$camposAplicar['peso'] : null;
            $sets[] = 'peso = :peso';
            $params[':peso'] = $pesoVal;
            $antes['peso']   = $pedidoActual['peso'] ?? null;
            $despues['peso'] = $pesoVal;
        }

        if (array_key_exists('departamento', $camposAplicar)) {
            $deptoTxt = trim((string)$camposAplicar['departamento']);
            $sets[] = 'departmentName = :departmentName';
            $params[':departmentName'] = $deptoTxt !== '' ? $deptoTxt : null;
            $antes['departmentName']   = $pedidoActual['departamento_efectivo'] ?? $pedidoActual['departmentName'] ?? null;
            $despues['departmentName'] = $deptoTxt !== '' ? $deptoTxt : null;

            $newIdDepto = null;
            if ($deptoTxt !== '') {
                $stD = $db->prepare("
                    SELECT id FROM departamentos
                    WHERE id_pais = :id_pais AND LOWER(TRIM(nombre)) = LOWER(TRIM(:nombre))
                    LIMIT 1
                ");
                $stD->execute([':id_pais' => $idPais, ':nombre' => $deptoTxt]);
                $foundD = $stD->fetchColumn();
                $newIdDepto = $foundD ? (int)$foundD : null;
            }
            $sets[] = 'id_departamento = :id_departamento';
            $params[':id_departamento'] = $newIdDepto;
            $effectiveIdDepto = $newIdDepto;
        }

        if (array_key_exists('municipio', $camposAplicar)) {
            $muniTxt = trim((string)$camposAplicar['municipio']);
            $sets[] = 'municipalitiesName = :municipalitiesName';
            $params[':municipalitiesName'] = $muniTxt !== '' ? $muniTxt : null;
            $antes['municipalitiesName']   = $pedidoActual['municipio_efectivo'] ?? $pedidoActual['municipalitiesName'] ?? null;
            $despues['municipalitiesName'] = $muniTxt !== '' ? $muniTxt : null;

            $newIdMuni = null;
            if ($muniTxt !== '') {
                if ($effectiveIdDepto) {
                    $stM = $db->prepare("
                        SELECT id FROM municipios
                        WHERE id_departamento = :id_depto AND LOWER(TRIM(nombre)) = LOWER(TRIM(:nombre))
                        LIMIT 1
                    ");
                    $stM->execute([':id_depto' => $effectiveIdDepto, ':nombre' => $muniTxt]);
                } else {
                    $stM = $db->prepare("
                        SELECT m.id FROM municipios m
                        INNER JOIN departamentos d ON d.id = m.id_departamento
                        WHERE d.id_pais = :id_pais AND LOWER(TRIM(m.nombre)) = LOWER(TRIM(:nombre))
                        LIMIT 1
                    ");
                    $stM->execute([':id_pais' => $idPais, ':nombre' => $muniTxt]);
                }
                $foundM = $stM->fetchColumn();
                $newIdMuni = $foundM ? (int)$foundM : null;
            }
            $sets[] = 'id_municipio = :id_municipio';
            $params[':id_municipio'] = $newIdMuni;
            $effectiveIdMuni = $newIdMuni;
        }

        if (array_key_exists('ubicacion', $camposAplicar)) {
            $locTxt = trim((string)$camposAplicar['ubicacion']);
            $sets[] = 'Location = :Location';
            $params[':Location'] = $locTxt !== '' ? $locTxt : null;
            $antes['Location']   = $pedidoActual['ubicacion_efectiva'] ?? $pedidoActual['Location'] ?? null;
            $despues['Location'] = $locTxt !== '' ? $locTxt : null;

            $newIdBarrio = null;
            if ($locTxt !== '') {
                if ($effectiveIdMuni) {
                    $stB = $db->prepare("
                        SELECT id FROM barrios
                        WHERE id_municipio = :id_muni AND LOWER(TRIM(nombre)) = LOWER(TRIM(:nombre))
                        LIMIT 1
                    ");
                    $stB->execute([':id_muni' => $effectiveIdMuni, ':nombre' => $locTxt]);
                } else {
                    $stB = $db->prepare("
                        SELECT b.id FROM barrios b
                        INNER JOIN municipios m ON m.id = b.id_municipio
                        INNER JOIN departamentos d ON d.id = m.id_departamento
                        WHERE d.id_pais = :id_pais AND LOWER(TRIM(b.nombre)) = LOWER(TRIM(:nombre))
                        LIMIT 1
                    ");
                    $stB->execute([':id_pais' => $idPais, ':nombre' => $locTxt]);
                }
                $foundB = $stB->fetchColumn();
                $newIdBarrio = $foundB ? (int)$foundB : null;
            }
            $sets[] = 'id_barrio = :id_barrio';
            $params[':id_barrio'] = $newIdBarrio;
        }

        if (empty($sets)) {
            return ['actualizado' => false, 'cambios' => []];
        }

        $sql  = 'UPDATE pedidos SET ' . implode(', ', $sets) . ' WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        try {
            AuditoriaModel::registrar(
                'pedidos',
                $idPedido,
                'actualizar_dovexpress',
                $userId,
                $antes,
                $despues,
                $db
            );
        } catch (Throwable $eAudit) {
            error_log('DovExpressPendingForwardingService auditoria aviso: ' . $eAudit->getMessage());
        }

        return ['actualizado' => true, 'cambios' => $cambiosMeta];
    }

    private static function leerExcelCrudo(string $tmpPath): array
    {
        try {
            $reader = IOFactory::createReaderForFile($tmpPath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($tmpPath);
            $sheet = $spreadsheet->getSheetByName(self::SHEET_PENDIENTES) ?? $spreadsheet->getSheet(0);
            return $sheet->toArray(null, true, true, false);
        } catch (Throwable $e) {
            throw new RuntimeException('Error al leer el archivo Excel: ' . $e->getMessage());
        }
    }

    private static function leerCsvCrudo(string $tmpPath): array
    {
        $handle = fopen($tmpPath, 'r');
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir el archivo CSV.');
        }

        $firstLine = fgets($handle) ?: '';
        rewind($handle);
        $sep = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

        $rows = [];
        while (($raw = fgetcsv($handle, 0, $sep)) !== false) {
            if ($raw === [null]) {
                continue;
            }
            $rows[] = $raw;
        }
        fclose($handle);

        return $rows;
    }

    private static function normalizarHeaders(array $rawHeaders): array
    {
        $out = [];
        foreach ($rawHeaders as $i => $h) {
            $s = (string)$h;
            if ($i === 0) {
                $s = (string)preg_replace('/^\xEF\xBB\xBF/', '', $s);
            }
            $s = mb_strtolower(trim($s), 'UTF-8');
            $s = strtr($s, [
                'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            ]);
            $s = (string)preg_replace('/[\s\-\/]+/', '_', $s);
            $s = trim($s, '_');
            $out[] = self::HEADER_ALIASES[$s] ?? $s;
        }
        return $out;
    }

    private static function mapearFila(array $headers, array $raw, int $lineNum): ?array
    {
        $raw = array_pad($raw, count($headers), null);
        $row = [];
        $hasData = false;
        foreach ($headers as $i => $col) {
            if ($col === '') {
                continue;
            }
            $val = isset($raw[$i]) ? trim((string)$raw[$i]) : '';
            if ($val !== '') {
                $hasData = true;
            }
            $row[$col] = $val === '' ? null : $val;
        }

        if (!$hasData) {
            return null;
        }

        $row['_line'] = $lineNum;
        return $row;
    }

    private static function labelEstadoReenvio(string $estado): string
    {
        return match ($estado) {
            'failed'     => 'Error de integración',
            'scheduled'  => 'Programado para corte',
            'paused'     => 'En cola / Pendiente',
            'never_sent' => 'Sin enviar',
            default      => 'Pendiente',
        };
    }

    private static function firstNonEmpty(array $candidates): string
    {
        foreach ($candidates as $c) {
            $v = trim((string)($c ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }
}
