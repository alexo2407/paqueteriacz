<?php
/**
 * HLExpressPendingForwardingService
 *
 * Servicio centralizado para:
 *  - Detectar y contar pedidos de HL Express que no fueron enviados por reenvío
 *    (fallidos, en cola/pendientes, nunca enviados o programados para corte).
 *  - Diagnosticar el motivo y los campos faltantes según el feedback de la
 *    integración HL Express y las validaciones del payload (code_city, SKU/stock,
 *    destinatario, teléfono y dirección).
 *  - Permitir la edición individual o masiva vía Excel (.xlsx / .csv)
 *    sincronizando code_city, código postal y geografía, y reenviar
 *    automáticamente los pedidos corregidos a HL Express.
 */

require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../modelo/forwarding.php';
require_once __DIR__ . '/../modelo/auditoria.php';
require_once __DIR__ . '/ForwardingService.php';
require_once __DIR__ . '/ForwardingScheduleService.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class HLExpressPendingForwardingService
{
    public const TERMINAL_STATES  = [3, 7, 9, 14, 15, 17];
    public const MAX_BULK_ROWS    = 10000;
    public const MAX_BATCH_RETRY  = 100;
    public const SHEET_PENDIENTES = 'Pendientes HL Express';
    public const SHEET_CATALOGO   = 'Catalogo Code City HL';

    public const EDITABLE_FIELDS = [
        'code_city'     => ['col' => 'code_city',          'max' => 50,   'label' => 'Code City (HL Express)'],
        'destinatario'  => ['col' => 'destinatario',       'max' => 255,  'label' => 'Destinatario'],
        'telefono'      => ['col' => 'telefono',           'max' => 20,   'label' => 'Teléfono'],
        'direccion'     => ['col' => 'direccion',          'max' => 2000, 'label' => 'Dirección'],
        'comentario'    => ['col' => 'comentario',         'max' => 1000, 'label' => 'Referencia / Comentario'],
        'departamento'  => ['col' => 'departmentName',     'max' => 150,  'label' => 'Provincia / Depto'],
        'municipio'     => ['col' => 'municipalitiesName', 'max' => 150,  'label' => 'Distrito / Municipio'],
        'ubicacion'     => ['col' => 'Location',           'max' => 255,  'label' => 'Corregimiento / Barrio'],
        'codigo_postal' => ['col' => 'codigo_postal',      'max' => 20,   'label' => 'Código Postal (Ref.)'],
        'entre_calles'  => ['col' => 'betweenStreets',     'max' => 255,  'label' => 'Entre Calles / Señas'],
    ];

    public const READONLY_EXPORT_COLS = [
        'cuenta_hl',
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
        'code_city'             => 'code_city',
        'codecity'              => 'code_city',
        'city_dane_code'        => 'code_city',
        'city_code'             => 'code_city',
        'codigo_ciudad'         => 'code_city',
        'codigo_de_ciudad'      => 'code_city',
        'ciudad_codigo'         => 'code_city',
        'destinatario'          => 'destinatario',
        'nombre_destinatario'   => 'destinatario',
        'full_name'             => 'destinatario',
        'fullname'              => 'destinatario',
        'contact_name'          => 'destinatario',
        'contactname'           => 'destinatario',
        'nombre'                => 'destinatario',
        'telefono'              => 'telefono',
        'tel'                   => 'telefono',
        'celular'               => 'telefono',
        'phone'                 => 'telefono',
        'phone_number'          => 'telefono',
        'phonenumber'           => 'telefono',
        'direccion'             => 'direccion',
        'direccion_entrega'     => 'direccion',
        'address'               => 'direccion',
        'comentario'            => 'comentario',
        'comentarios'           => 'comentario',
        'referencia'            => 'comentario',
        'referencia_comentario' => 'comentario',
        'address_line'          => 'comentario',
        'addressline'           => 'comentario',
        'notas'                 => 'comentario',
        'notes'                 => 'comentario',
        'departamento'          => 'departamento',
        'provincia'             => 'departamento',
        'provincia_depto'       => 'departamento',
        'departmentname'        => 'departamento',
        'department_name'       => 'departamento',
        'state'                 => 'departamento',
        'depto'                 => 'departamento',
        'municipio'             => 'municipio',
        'distrito'              => 'municipio',
        'distrito_municipio'    => 'municipio',
        'municipalitiesname'    => 'municipio',
        'municipalities_name'   => 'municipio',
        'canton'                => 'municipio',
        'ubicacion'             => 'ubicacion',
        'corregimiento'         => 'ubicacion',
        'corregimiento_barrio'  => 'ubicacion',
        'barrio'                => 'ubicacion',
        'location'              => 'ubicacion',
        'colonia'               => 'ubicacion',
        'codigo_postal'         => 'codigo_postal',
        'codigo_postal_ref'     => 'codigo_postal',
        'postal_code'           => 'codigo_postal',
        'postalcode'            => 'codigo_postal',
        'cp'                    => 'codigo_postal',
        'zip'                   => 'codigo_postal',
        'entre_calles'          => 'entre_calles',
        'senas'                 => 'entre_calles',
        'betweenstreets'        => 'entre_calles',
        'between_streets'       => 'entre_calles',
        // Solo lectura exportados
        'cuenta_hl'             => 'cuenta_hl',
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
     * Construye el FROM/JOIN/WHERE canónico para pedidos pendientes de reenvío HL Express.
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
               AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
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
                INNER JOIN forwarding_providers fp_ok ON fp_ok.id = fl_ok.id_provider
                WHERE fl_ok.id_pedido = p.id
                  AND (fp_ok.slug = 'hlexpress' OR fp_ok.slug LIKE '%hlexpress%')
                  AND fl_ok.status = 'success'
            )",
            "NOT EXISTS (
                SELECT 1 FROM forwarding_guias fg
                INNER JOIN forwarding_providers fp_g ON fp_g.id = fg.id_provider
                WHERE fg.id_pedido = p.id
                  AND (fp_g.slug = 'hlexpress' OR fp_g.slug LIKE '%hlexpress%')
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
                OR COALESCE(p.code_city, '') LIKE :s4
                OR COALESCE(p.codigo_postal, '') LIKE :s5
                OR COALESCE(fp.nombre, '') LIKE :s6
                OR COALESCE(fl_last.error_message, '') LIKE :s7
            )";
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
            $params[':s5'] = $s;
            $params[':s6'] = $s;
            $params[':s7'] = $s;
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
     * Cuenta los pedidos pendientes de reenvío HL Express por categoría.
     * Los pedidos en estado 'scheduled' se devuelven por separado en `scheduled`
     * y NO inflan `total` (evita falsas alarmas antes del corte).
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
            error_log('HLExpressPendingForwardingService::contarPendientes error: ' . $e->getMessage());
            return ['total' => 0, 'failed' => 0, 'paused' => 0, 'never_sent' => 0, 'scheduled' => 0];
        }
    }

    /**
     * Devuelve los IDs de pedidos (del conjunto visible en página) que están
     * pendientes de reenvío, programados para corte o ya enviados exitosamente a HL Express.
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
                    WHERE (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                      AND fl.status = 'success'
                      AND fl.id_pedido IN ({$placeholders})
                    UNION
                    SELECT fg.id_pedido AS p_id
                    FROM forwarding_guias fg
                    INNER JOIN forwarding_providers fp2 ON fp2.id = fg.id_provider
                    WHERE (fp2.slug = 'hlexpress' OR fp2.slug LIKE '%hlexpress%')
                      AND fg.id_pedido IN ({$placeholders})
                ) t
            ");
            $stOk->execute(array_merge($ids, $ids));
            $exitosos = array_map('intval', $stOk->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) {
            error_log('HLExpressPendingForwardingService::obtenerMapaEstadoPorPedidos ok error: ' . $e->getMessage());
        }

        try {
            $stPend = $db->prepare("
                SELECT DISTINCT p.id
                FROM pedidos p
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente AND fr.activo = 1
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                LEFT JOIN forwarding_log fl_last ON fl_last.id = (
                    SELECT fl2.id FROM forwarding_log fl2
                    WHERE fl2.id_pedido = p.id AND fl2.id_provider = fp.id
                    ORDER BY fl2.id DESC LIMIT 1
                )
                WHERE p.id IN ({$placeholders})
                  AND (p.id_estado IS NULL OR p.id_estado NOT IN ({$terminalList}))
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_log fl_ok
                      INNER JOIN forwarding_providers fp_ok ON fp_ok.id = fl_ok.id_provider
                      WHERE fl_ok.id_pedido = p.id
                        AND (fp_ok.slug = 'hlexpress' OR fp_ok.slug LIKE '%hlexpress%')
                        AND fl_ok.status = 'success'
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_guias fg
                      INNER JOIN forwarding_providers fp_g ON fp_g.id = fg.id_provider
                      WHERE fg.id_pedido = p.id
                        AND (fp_g.slug = 'hlexpress' OR fp_g.slug LIKE '%hlexpress%')
                  )
                  AND (fl_last.status IS NULL OR fl_last.status NOT IN ('cancelled', 'scheduled'))
            ");
            $stPend->execute($ids);
            $pendientes = array_map('intval', $stPend->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) {
            error_log('HLExpressPendingForwardingService::obtenerMapaEstadoPorPedidos pend error: ' . $e->getMessage());
        }

        try {
            $stProg = $db->prepare("
                SELECT p.id, fl_last.scheduled_dispatch_at, fr.schedule_config
                FROM pedidos p
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente AND fr.activo = 1
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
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
                      INNER JOIN forwarding_providers fp_ok ON fp_ok.id = fl_ok.id_provider
                      WHERE fl_ok.id_pedido = p.id
                        AND (fp_ok.slug = 'hlexpress' OR fp_ok.slug LIKE '%hlexpress%')
                        AND fl_ok.status = 'success'
                  )
                  AND NOT EXISTS (
                      SELECT 1 FROM forwarding_guias fg
                      INNER JOIN forwarding_providers fp_g ON fp_g.id = fg.id_provider
                      WHERE fg.id_pedido = p.id
                        AND (fp_g.slug = 'hlexpress' OR fp_g.slug LIKE '%hlexpress%')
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
            error_log('HLExpressPendingForwardingService::obtenerMapaEstadoPorPedidos prog error: ' . $e->getMessage());
        }

        return [
            'pendientes'  => $pendientes,
            'exitosos'    => $exitosos,
            'programados' => $programados,
        ];
    }

    /**
     * Lista los pedidos pendientes (o programados, si `filtros['tipo'] === 'scheduled'`)
     * de reenvío HL Express con su diagnóstico completo.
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
                p.code_city,
                p.codigo_postal,
                p.postalCode,
                p.departmentName,
                p.municipalitiesName,
                p.Location,
                p.betweenStreets,
                p.comentario,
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

        $pedidoIds = array_values(array_unique(array_map(fn($r) => (int)$r['id'], $rows)));
        $prodMap   = self::obtenerResumenProductosPorPedidos($db, $pedidoIds);

        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $items  = [];
        $vistos = [];
        foreach ($rows as $row) {
            $dedupKey = (int)$row['id'] . '_' . (int)$row['id_provider'];
            if (isset($vistos[$dedupKey])) {
                continue;
            }
            $vistos[$dedupKey] = true;

            $pid      = (int)$row['id'];
            $prodInfo = $prodMap[$pid] ?? ['items_activos' => 0, 'sin_sku' => []];
            $provCfg  = json_decode((string)($row['provider_config'] ?? '{}'), true) ?: [];
            $ruleCfg  = json_decode((string)($row['rule_config_override'] ?? '{}'), true) ?: [];
            $cfg      = array_merge($provCfg, $ruleCfg);

            $diag = self::diagnosticarPedido($row, $cfg, $prodInfo);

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

            $codeCityEfectivo = self::normalizarCodeCity((string)($row['code_city'] ?? ''));
            $cpEfectivo = self::firstNonEmpty([
                $row['codigo_postal'] ?? '',
                $row['postalCode'] ?? '',
            ]);

            $items[] = [
                'id'                      => $pid,
                'numero_orden'            => (string)$row['numero_orden'],
                'code_city'               => $codeCityEfectivo,
                'destinatario'            => (string)($row['destinatario'] ?? ''),
                'telefono'                => (string)($row['telefono'] ?? ''),
                'direccion'               => (string)($row['direccion'] ?? ''),
                'comentario'              => (string)($row['comentario'] ?? ''),
                'departamento'            => (string)($row['departamento_efectivo'] ?? ''),
                'municipio'               => (string)($row['municipio_efectivo'] ?? ''),
                'ubicacion'               => (string)($row['ubicacion_efectiva'] ?? ''),
                'codigo_postal'           => $cpEfectivo,
                'entre_calles'            => (string)($row['betweenStreets'] ?? ''),
                'precio_total_local'      => $row['precio_total_local'],
                'fecha_ingreso'           => $row['fecha_ingreso'],
                'id_estado'               => $row['id_estado'] !== null ? (int)$row['id_estado'] : null,
                'nombre_estado'           => (string)$row['nombre_estado'],
                'cliente_nombre'          => (string)($row['cliente_nombre'] ?? ''),
                'id_provider'             => (int)$row['id_provider'],
                'provider_nombre'         => (string)($row['provider_nombre'] ?? 'HL Express'),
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
                'items_activos'           => (int)$prodInfo['items_activos'],
                'productos_sin_sku'       => $prodInfo['sin_sku'],
                'alertas_productos'       => $diag['alertas_productos'],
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
     * Obtiene el estado de reenvío HL Express de un pedido específico (para detalle logistica/ver).
     */
    public static function obtenerEstadoPedido(PDO $db, int $idPedido): ?array
    {
        if ($idPedido <= 0) {
            return null;
        }

        try {
            // 1. Verificar éxito previo hacia cualquier proveedor HL Express
            $stSuccess = $db->prepare("
                SELECT fl.id, fl.external_order_id, fl.created_at, fp.nombre AS provider_nombre
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                WHERE fl.id_pedido = :pid
                  AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                  AND fl.status = 'success'
                ORDER BY fl.id DESC LIMIT 1
            ");
            $stSuccess->execute([':pid' => $idPedido]);
            $okLog = $stSuccess->fetch(PDO::FETCH_ASSOC);
            if ($okLog) {
                return [
                    'status'            => 'sent',
                    'external_order_id' => $okLog['external_order_id'],
                    'created_at'        => $okLog['created_at'],
                    'provider_nombre'   => $okLog['provider_nombre'],
                ];
            }

            $stGuia = $db->prepare("
                SELECT fg.id, fg.numero_guia AS external_order_id, fg.created_at, fp.nombre AS provider_nombre
                FROM forwarding_guias fg
                INNER JOIN forwarding_providers fp ON fp.id = fg.id_provider
                WHERE fg.id_pedido = :pid
                  AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                ORDER BY fg.id DESC LIMIT 1
            ");
            $stGuia->execute([':pid' => $idPedido]);
            $guia = $stGuia->fetch(PDO::FETCH_ASSOC);
            if ($guia) {
                return [
                    'status'            => 'sent',
                    'external_order_id' => $guia['external_order_id'],
                    'created_at'        => $guia['created_at'],
                    'provider_nombre'   => $guia['provider_nombre'],
                ];
            }

            // 2. Buscar regla activa HL Express para el cliente del pedido
            $stmt = $db->prepare("
                SELECT
                    p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                    p.code_city, p.codigo_postal, p.postalCode, p.departmentName, p.municipalitiesName,
                    p.Location, p.betweenStreets, p.comentario,
                    p.id_estado, p.id_cliente, p.id_proveedor, p.id_pais,
                    COALESCE(uc.nombre, '') AS cliente_nombre,
                    COALESCE(NULLIF(dep.nombre, ''), p.departmentName, '') AS departamento_efectivo,
                    COALESCE(NULLIF(mun.nombre, ''), p.municipalitiesName, '') AS municipio_efectivo,
                    COALESCE(NULLIF(bar.nombre, ''), p.Location, '') AS ubicacion_efectiva,
                    fp.id AS id_provider, fp.nombre AS provider_nombre, fp.slug AS provider_slug,
                    fp.default_config AS provider_config,
                    fr.id AS id_rule, fr.activo AS rule_activo, fr.modo_envio,
                    fr.schedule_config AS rule_schedule_config,
                    fr.config_override AS rule_config_override
                FROM pedidos p
                LEFT JOIN usuarios uc ON uc.id = p.id_cliente
                LEFT JOIN departamentos dep ON dep.id = p.id_departamento
                LEFT JOIN municipios mun ON mun.id = p.id_municipio
                LEFT JOIN barrios bar ON bar.id = p.id_barrio
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente AND fr.activo = 1
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                WHERE p.id = :id
                ORDER BY fr.id ASC
                LIMIT 1
            ");
            $stmt->execute([':id' => $idPedido]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                return null;
            }

            $idProvider = (int)$row['id_provider'];

            // 3. Consultar último log HL Express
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

            $prodMap  = self::obtenerResumenProductosPorPedidos($db, [$idPedido]);
            $prodInfo = $prodMap[$idPedido] ?? ['items_activos' => 0, 'sin_sku' => []];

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
            $diag    = self::diagnosticarPedido($rowMerged, array_merge($provCfg, $ruleCfg), $prodInfo);

            $codeCityEfectivo = self::normalizarCodeCity((string)($row['code_city'] ?? ''));
            $cpEfectivo = self::firstNonEmpty([
                $row['codigo_postal'] ?? '',
                $row['postalCode'] ?? '',
            ]);

            $schedFmt = null;
            if ($isScheduled && !empty($lastLog['scheduled_dispatch_at'])) {
                $schedCfg = ForwardingScheduleService::normalizeConfig($row['rule_schedule_config'] ?? null);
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
                'cliente_nombre'          => (string)($row['cliente_nombre'] ?? ''),
                'provider_nombre'         => (string)($row['provider_nombre'] ?? 'HL Express'),
                'estado_reenvio'          => $rowMerged['estado_reenvio'],
                'estado_reenvio_label'    => self::labelEstadoReenvio($rowMerged['estado_reenvio']),
                'scheduled_dispatch_at'   => $schedFmt ? $schedFmt['utc'] : null,
                'scheduled_local_label'   => $schedFmt ? $schedFmt['local_label'] : null,
                'scheduled_is_due'        => $schedFmt ? $schedFmt['is_due'] : false,
                'http_status'             => isset($lastLog['http_status']) ? (int)$lastLog['http_status'] : null,
                'attempts'                => (int)($lastLog['attempts'] ?? 0),
                'last_attempt_at'         => $lastLog['created_at'] ?? null,
                'items_activos'           => (int)$prodInfo['items_activos'],
                'productos_sin_sku'       => $prodInfo['sin_sku'],
                'alertas_productos'       => $diag['alertas_productos'],
                'motivo_resumen'          => $diag['motivo_resumen'],
                'respuesta_integracion'   => $diag['respuesta_integracion'],
                'campos_sugeridos'        => $diag['campos_sugeridos'],
                'campos_sugeridos_labels' => $diag['campos_sugeridos_labels'],
                'listo_para_reenvio'      => $diag['listo_para_reenvio'],
                'campos_actuales'         => [
                    'code_city'     => $codeCityEfectivo,
                    'destinatario'  => (string)($row['destinatario'] ?? ''),
                    'telefono'      => (string)($row['telefono'] ?? ''),
                    'direccion'     => (string)($row['direccion'] ?? ''),
                    'comentario'    => (string)($row['comentario'] ?? ''),
                    'departamento'  => (string)($row['departamento_efectivo'] ?? ''),
                    'municipio'     => (string)($row['municipio_efectivo'] ?? ''),
                    'ubicacion'     => (string)($row['ubicacion_efectiva'] ?? ''),
                    'codigo_postal' => $cpEfectivo,
                    'entre_calles'  => (string)($row['betweenStreets'] ?? ''),
                ],
            ];
        } catch (Throwable $e) {
            error_log('HLExpressPendingForwardingService::obtenerEstadoPedido error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Analiza el feedback de la integración HL Express y los datos locales del pedido
     * para determinar qué campo(s) corregir y detectar bloqueos de SKU/stock.
     */
    public static function diagnosticarPedido(array $row, array $providerCfg = [], ?array $prodInfo = null): array
    {
        $errMsg  = trim((string)($row['error_message'] ?? ''));
        $respRaw = trim((string)($row['response_payload'] ?? ''));

        $errClean   = $errMsg !== '' ? self::sanitizeSensitiveText($errMsg) : '';
        $respDetail = '';

        if ($respRaw !== '') {
            $decoded = json_decode($respRaw, true);
            if (is_array($decoded)) {
                $cleanArr = self::sanitizeSensitiveValue($decoded);
                $parts    = [];
                if (isset($cleanArr['error_code']) && $cleanArr['error_code'] !== '') {
                    $parts[] = '[code ' . trim((string)$cleanArr['error_code']) . ']';
                }
                if (!empty($cleanArr['message'])) {
                    $msg = is_array($cleanArr['message'])
                        ? implode('; ', array_map('strval', $cleanArr['message']))
                        : trim((string)$cleanArr['message']);
                    if ($msg !== '') {
                        $parts[] = $msg;
                    }
                }
                if (!empty($cleanArr['error'])) {
                    $err = is_array($cleanArr['error'])
                        ? implode('; ', array_map('strval', $cleanArr['error']))
                        : trim((string)$cleanArr['error']);
                    if ($err !== '') {
                        $parts[] = $err;
                    }
                }
                if (!empty($cleanArr['errors']) && is_array($cleanArr['errors'])) {
                    $subErrs = [];
                    foreach ($cleanArr['errors'] as $k => $v) {
                        $valTxt = is_array($v) ? implode(', ', array_map('strval', $v)) : (string)$v;
                        $subErrs[] = is_string($k) ? "{$k}: {$valTxt}" : $valTxt;
                    }
                    if (!empty($subErrs)) {
                        $parts[] = implode('; ', $subErrs);
                    }
                }
                $respDetail = trim(implode(' — ', array_filter($parts)));
                if ($respDetail === '') {
                    $respDetail = (string)json_encode($cleanArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            } else {
                $respDetail = self::sanitizeSensitiveText(mb_substr($respRaw, 0, 500, 'UTF-8'));
            }
        }

        $textoAnalisis   = trim($errClean . ' ' . $respDetail);
        $camposSugeridos = [];
        $alertasProd     = [];

        if ($textoAnalisis !== '') {
            if (preg_match('/code[_\s]?city|city[_\s]?dane[_\s]?code|city[_\s]?code|c[oó]digo de ciudad/i', $textoAnalisis)) {
                $camposSugeridos[] = 'code_city';
            }
            if (preg_match('/full[_\s]?name|contactName|\bdestinatario\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'destinatario';
            }
            if (preg_match('/phone[_\s]?number|\btel[eé]fono\b|\bphone\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'telefono';
            }
            if (preg_match('/address[_\s]?line|\bcomentario\b|\breferencia\b/i', $textoAnalisis)) {
                $camposSugeridos[] = 'comentario';
            }
            if (preg_match('/shipment_destination\.address\b|(?<!_)address(?!_line)\b|direcci[oó]n/i', $textoAnalisis)) {
                $camposSugeridos[] = 'direccion';
            }
        }

        // Validación local de campos obligatorios según contrato HLExpressProvider::mapearCampos()
        $codeCityActual = self::normalizarCodeCity((string)($row['code_city'] ?? ''));
        $destActual     = trim((string)($row['destinatario'] ?? ''));
        $dirActual      = trim((string)($row['direccion'] ?? ''));
        $telActual      = trim((string)($row['telefono'] ?? ''));

        if ($codeCityActual === '') {
            $camposSugeridos[] = 'code_city';
        }
        if ($destActual === '') {
            $camposSugeridos[] = 'destinatario';
        }
        if ($dirActual === '') {
            $camposSugeridos[] = 'direccion';
        }
        if ($telActual === '') {
            $camposSugeridos[] = 'telefono';
        }

        // Validación de productos (SKU y stock neto > 0)
        $prodBloquea = false;
        if ($prodInfo !== null) {
            $itemsActivos = (int)($prodInfo['items_activos'] ?? 0);
            $sinSku       = is_array($prodInfo['sin_sku'] ?? null) ? array_values(array_filter($prodInfo['sin_sku'])) : [];
            if ($itemsActivos <= 0) {
                $alertasProd[] = 'El pedido no tiene productos con stock disponible para enviar (cantidad neta 0).';
                $prodBloquea   = true;
            }
            if (!empty($sinSku)) {
                $alertasProd[] = 'Producto(s) sin SKU asignado: ' . implode(', ', $sinSku) . '. Asigna el SKU en el catálogo antes de reenviar.';
                $prodBloquea   = true;
            }
        } elseif ($textoAnalisis !== '') {
            if (preg_match('/no tiene sku|sin sku|\bsku\b/i', $textoAnalisis)) {
                $alertasProd[] = 'Uno o más productos requieren SKU asignado en el catálogo.';
                $prodBloquea   = true;
            }
            if (preg_match('/no tiene productos con stock|sin stock/i', $textoAnalisis)) {
                $alertasProd[] = 'El pedido no tiene productos con stock disponible para enviar.';
                $prodBloquea   = true;
            }
        }

        $camposSugeridos = array_values(array_unique(array_intersect($camposSugeridos, array_keys(self::EDITABLE_FIELDS))));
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
            $motivoResumen = $codeCityActual === ''
                ? 'Pedido en cola sin Code City asignado. Asigna el código de ciudad para enviar a HL Express.'
                : 'Pedido retenido en cola o pendiente de envío a HL Express.';
        } elseif (!empty($camposLabels)) {
            $motivoResumen = 'Faltan datos requeridos para HL Express: ' . implode(', ', $camposLabels) . '.';
        } elseif (!empty($alertasProd)) {
            $motivoResumen = $alertasProd[0];
        } else {
            $motivoResumen = 'Pedido aún no enviado a HL Express (sin intento registrado).';
        }

        $listo = (
            $codeCityActual !== ''
            && $destActual !== ''
            && $dirActual !== ''
            && $telActual !== ''
            && !$prodBloquea
        );

        return [
            'motivo_resumen'          => $motivoResumen,
            'respuesta_integracion'   => $respDetail !== '' ? $respDetail : $errClean,
            'campos_sugeridos'        => $camposSugeridos,
            'campos_sugeridos_labels' => $camposLabels,
            'alertas_productos'       => $alertasProd,
            'listo_para_reenvio'      => $listo,
        ];
    }

    /**
     * Busca códigos `code_city` históricos en `pedidos` agrupados por geografía (sin PII).
     */
    public static function buscarCodeCityHL(PDO $db, string $q = '', int $limit = 25): array
    {
        $limit  = max(1, min(1000, $limit));
        $cleanQ = trim($q);

        try {
            $sql = "
                SELECT
                    TRIM(p.code_city) AS code_city,
                    COALESCE(NULLIF(TRIM(d.nombre), ''), NULLIF(TRIM(p.departmentName), ''), '') AS departamento,
                    COALESCE(NULLIF(TRIM(m.nombre), ''), NULLIF(TRIM(p.municipalitiesName), ''), '') AS municipio,
                    COALESCE(NULLIF(TRIM(b.nombre), ''), NULLIF(TRIM(p.Location), ''), '') AS barrio,
                    COUNT(*) AS usos
                FROM pedidos p
                LEFT JOIN departamentos d ON d.id = p.id_departamento
                LEFT JOIN municipios m ON m.id = p.id_municipio
                LEFT JOIN barrios b ON b.id = p.id_barrio
                WHERE p.code_city IS NOT NULL
                  AND TRIM(p.code_city) != ''
                  AND TRIM(p.code_city) != '0'
            ";
            $params = [];
            if ($cleanQ !== '') {
                $like = '%' . $cleanQ . '%';
                $sql .= " AND (
                    p.code_city LIKE :q1
                    OR COALESCE(d.nombre, p.departmentName, '') LIKE :q2
                    OR COALESCE(m.nombre, p.municipalitiesName, '') LIKE :q3
                    OR COALESCE(b.nombre, p.Location, '') LIKE :q4
                )";
                $params[':q1'] = $like;
                $params[':q2'] = $like;
                $params[':q3'] = $like;
                $params[':q4'] = $like;
            }
            $sql .= "
                GROUP BY TRIM(p.code_city), departamento, municipio, barrio
                ORDER BY usos DESC, code_city ASC
                LIMIT {$limit}
            ";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'code_city'    => (string)($r['code_city'] ?? ''),
                    'departamento' => (string)($r['departamento'] ?? ''),
                    'municipio'    => (string)($r['municipio'] ?? ''),
                    'barrio'       => (string)($r['barrio'] ?? ''),
                    'usos'         => (int)($r['usos'] ?? 0),
                ];
            }
            return $out;
        } catch (Throwable $e) {
            error_log('HLExpressPendingForwardingService::buscarCodeCityHL error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Actualiza un pedido individual con los datos corregidos y opcionalmente lo reenvía a HL Express.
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

        $regla = self::obtenerReglaHLExpressCliente($db, (int)$pedido['id_cliente'], $idPedido);
        if (!$regla) {
            return ['ok' => false, 'error' => 'El cliente del pedido no tiene una regla activa de HL Express.'];
        }

        if (self::yaEnviadoAHLExpress($db, $idPedido)) {
            return ['ok' => false, 'error' => 'Este pedido ya fue enviado exitosamente a HL Express.'];
        }

        $normalizados = self::normalizarCamposEntrada($campos, true);
        if (!$normalizados['ok']) {
            return ['ok' => false, 'error' => $normalizados['error']];
        }

        // Permitir "Solo Guardar" dirección/teléfono antes de conseguir el code_city,
        // pero exigir code_city válido cuando se solicita reenviar a HL Express.
        if ($reenviar) {
            $ccFinal = array_key_exists('code_city', $normalizados['campos'])
                ? self::normalizarCodeCity((string)$normalizados['campos']['code_city'])
                : self::normalizarCodeCity((string)($pedido['code_city'] ?? ''));
            if ($ccFinal === '') {
                return ['ok' => false, 'error' => 'El campo Code City (HL Express) es obligatorio para reenviar a HL Express. Puedes usar "Solo Guardar" mientras obtienes el código.'];
            }
        }

        try {
            $upd = self::aplicarActualizacionCamposPedido($db, $pedido, $normalizados['campos'], $userId, true);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Error al guardar cambios: ' . $e->getMessage()];
        }

        $resReenvio = null;
        if ($reenviar) {
            $resReenvio = self::reenviarPedidoHLExpress($db, $idPedido);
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
     * Ejecuta el reenvío de un pedido específico a HL Express.
     */
    public static function reenviarPedidoHLExpress(PDO $db, int $idPedido): array
    {
        if (!defined('FORWARDING_ENABLED') || !FORWARDING_ENABLED) {
            return [
                'success' => false,
                'skipped' => false,
                'message' => 'El módulo de forwarding está deshabilitado en este entorno.',
            ];
        }

        $stmt = $db->prepare("SELECT id, numero_orden, id_cliente, id_estado, code_city FROM pedidos WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $idPedido]);
        $pedido = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pedido) {
            return ['success' => false, 'skipped' => false, 'message' => "Pedido #{$idPedido} no encontrado."];
        }

        if ($pedido['id_estado'] !== null && in_array((int)$pedido['id_estado'], self::TERMINAL_STATES, true)) {
            return ['success' => false, 'skipped' => true, 'message' => 'Pedido en estado cerrado/terminal.'];
        }

        if (self::yaEnviadoAHLExpress($db, $idPedido)) {
            $stOk = $db->prepare("
                SELECT fl.external_order_id
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                WHERE fl.id_pedido = :pid
                  AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                  AND fl.status = 'success'
                ORDER BY fl.id DESC LIMIT 1
            ");
            $stOk->execute([':pid' => $idPedido]);
            $ext = $stOk->fetchColumn();
            return [
                'success'  => true,
                'skipped'  => true,
                'tracking' => $ext ? (string)$ext : null,
                'message'  => 'El pedido ya había sido enviado exitosamente a HL Express.',
            ];
        }

        $regla = self::obtenerReglaHLExpressCliente($db, (int)$pedido['id_cliente'], $idPedido);
        if (!$regla) {
            return ['success' => false, 'skipped' => false, 'message' => 'Sin regla HL Express activa para este cliente.'];
        }

        // Pre-validar code_city para evitar reintentos inútiles en logistics_queue
        $codeCity = self::normalizarCodeCity((string)($pedido['code_city'] ?? ''));
        if ($codeCity === '') {
            return [
                'success' => false,
                'skipped' => false,
                'message' => "HL Express: el pedido #{$pedido['numero_orden']} no tiene code_city asignado. Asigna el código de ciudad antes de reenviar.",
            ];
        }

        $idRule     = (int)$regla['id'];
        $idProvider = (int)$regla['id_provider'];

        if (file_exists(__DIR__ . '/LogisticsQueueService.php')) {
            require_once __DIR__ . '/LogisticsQueueService.php';
            LogisticsQueueService::cancelarTrabajosForwarding($idPedido);
        }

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
            $msg = self::sanitizeSensitiveText((string)($res['message'] ?? ($ok ? 'Enviado' : 'Error en reenvío')));
            $trk = $res['tracking_number'] ?? $res['numero_guia'] ?? $res['external_order_id'] ?? null;

            return [
                'success'     => $ok,
                'skipped'     => !empty($res['skipped']),
                'tracking'    => $trk ? (string)$trk : null,
                'http_status' => $res['http_status'] ?? null,
                'message'     => $msg,
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'skipped' => false,
                'message' => self::sanitizeSensitiveText($e->getMessage()),
            ];
        }
    }

    /**
     * Reenvía un lote de pedidos seleccionados a HL Express.
     */
    public static function reenviarLoteHLExpress(PDO $db, array $pedidoIds, int $userId, bool $isAdmin): array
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

            $res = self::reenviarPedidoHLExpress($db, $pid);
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
     * Genera el libro Excel (.xlsx) con pedidos pendientes de reenvío HL Express
     * y una segunda hoja con el catálogo histórico de Code City.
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
            'B1' => 'cuenta_hl',
            'C1' => 'estado_reenvio',
            'D1' => 'motivo_error',
            'E1' => 'campos_faltantes',
            'F1' => 'code_city',
            'G1' => 'destinatario',
            'H1' => 'telefono',
            'I1' => 'direccion',
            'J1' => 'comentario',
            'K1' => 'departamento',
            'L1' => 'municipio',
            'M1' => 'ubicacion',
            'N1' => 'codigo_postal',
        ];

        foreach ($headers as $cell => $label) {
            $sheet->setCellValue($cell, $label);
        }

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
        $sheet->getStyle('B1:E1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '991B1B']],
        ]);
        $sheet->getStyle('F1:N1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F5132']],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $fieldToCol = [
            'code_city'     => 'F',
            'destinatario'  => 'G',
            'telefono'      => 'H',
            'direccion'     => 'I',
            'comentario'    => 'J',
            'departamento'  => 'K',
            'municipio'     => 'L',
            'ubicacion'     => 'M',
            'codigo_postal' => 'N',
        ];

        $rowNum = 2;
        foreach ($items as $it) {
            $faltantesTxt = array_merge($it['campos_sugeridos_labels'] ?? [], $it['alertas_productos'] ?? []);

            $sheet->setCellValueExplicit("A{$rowNum}", (string)$it['numero_orden'], DataType::TYPE_STRING);
            $sheet->setCellValue("B{$rowNum}", (string)$it['provider_nombre']);
            $sheet->setCellValue("C{$rowNum}", (string)$it['estado_reenvio_label']);
            $sheet->setCellValue("D{$rowNum}", (string)$it['motivo_resumen']);
            $sheet->setCellValue("E{$rowNum}", implode(' | ', $faltantesTxt));
            $sheet->setCellValueExplicit("F{$rowNum}", (string)$it['code_city'], DataType::TYPE_STRING);
            $sheet->setCellValue("G{$rowNum}", (string)$it['destinatario']);
            $sheet->setCellValueExplicit("H{$rowNum}", (string)$it['telefono'], DataType::TYPE_STRING);
            $sheet->setCellValue("I{$rowNum}", (string)$it['direccion']);
            $sheet->setCellValue("J{$rowNum}", (string)$it['comentario']);
            $sheet->setCellValue("K{$rowNum}", (string)$it['departamento']);
            $sheet->setCellValue("L{$rowNum}", (string)$it['municipio']);
            $sheet->setCellValue("M{$rowNum}", (string)$it['ubicacion']);
            $sheet->setCellValueExplicit("N{$rowNum}", (string)$it['codigo_postal'], DataType::TYPE_STRING);

            $sheet->getStyle("A{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getStyle("F{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getStyle("H{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getStyle("N{$rowNum}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

            $sheet->getStyle("B{$rowNum}:E{$rowNum}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FEF2F2']],
            ]);

            foreach ($it['campos_sugeridos'] as $campo) {
                if (isset($fieldToCol[$campo])) {
                    $colLetter = $fieldToCol[$campo];
                    $sheet->getStyle("{$colLetter}{$rowNum}")->applyFromArray([
                        'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFF3CD']],
                        'borders' => [
                            'outline' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => 'D97706']],
                        ],
                    ]);
                }
            }

            $sheet->getStyle("D{$rowNum}:E{$rowNum}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("I{$rowNum}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("A{$rowNum}:N{$rowNum}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            $rowNum++;
        }

        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('F:F')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('H:H')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $sheet->getStyle('N:N')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        $colWidths = [
            'A' => 16,
            'B' => 24,
            'C' => 18,
            'D' => 48,
            'E' => 28,
            'F' => 16,
            'G' => 26,
            'H' => 16,
            'I' => 42,
            'J' => 30,
            'K' => 20,
            'L' => 22,
            'M' => 22,
            'N' => 16,
        ];
        foreach ($colWidths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $sheet->freezePane('A2');
        $lastRow = max(1, $rowNum - 1);
        $sheet->setAutoFilter("A1:N{$lastRow}");

        // Hoja 2: Catálogo histórico de Code City HL Express (sin PII)
        $catSheet = $spreadsheet->createSheet();
        $catSheet->setTitle(self::SHEET_CATALOGO);
        $catSheet->setCellValue('A1', 'code_city');
        $catSheet->setCellValue('B1', 'provincia_depto');
        $catSheet->setCellValue('C1', 'distrito_municipio');
        $catSheet->setCellValue('D1', 'corregimiento_barrio');
        $catSheet->setCellValue('E1', 'usos');
        $catSheet->getStyle('A1:E1')->applyFromArray($baseHeaderStyle + [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B4EA2']],
        ]);
        $catSheet->getRowDimension(1)->setRowHeight(24);

        $codigos = self::buscarCodeCityHL($db, '', 1000);
        $cRow = 2;
        foreach ($codigos as $ccItem) {
            $catSheet->setCellValueExplicit("A{$cRow}", $ccItem['code_city'], DataType::TYPE_STRING);
            $catSheet->getStyle("A{$cRow}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $catSheet->setCellValue("B{$cRow}", $ccItem['departamento']);
            $catSheet->setCellValue("C{$cRow}", $ccItem['municipio']);
            $catSheet->setCellValue("D{$cRow}", $ccItem['barrio']);
            $catSheet->setCellValue("E{$cRow}", $ccItem['usos']);
            $cRow++;
        }
        $catSheet->getColumnDimension('A')->setWidth(18);
        $catSheet->getColumnDimension('B')->setWidth(24);
        $catSheet->getColumnDimension('C')->setWidth(26);
        $catSheet->getColumnDimension('D')->setWidth(30);
        $catSheet->getColumnDimension('E')->setWidth(10);
        $catSheet->freezePane('A2');
        $lastCatRow = max(1, $cRow - 1);
        $catSheet->setAutoFilter("A1:E{$lastCatRow}");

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
     * Parsea un archivo .xlsx, .xls o .csv subido para corrección de pedidos HL Express.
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
     * pedidos pendientes de HL Express.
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
                'error' => 'El archivo no contiene ninguna columna editable (ej: code_city, destinatario, telefono, direccion, comentario, departamento, municipio, ubicacion, codigo_postal).',
            ];
        }

        if (empty($rows)) {
            return ['ok' => false, 'error' => 'El archivo no contiene filas con datos para procesar.'];
        }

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
            p.code_city, p.codigo_postal, p.postalCode, p.departmentName, p.municipalitiesName,
            p.Location, p.betweenStreets, p.comentario,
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

        // Precargar reglas HL Express activas por cliente
        $reglasPorCliente = [];
        $stReg = $db->query("
            SELECT fr.id, fr.id_cliente, fr.id_provider, fr.config_override,
                   fp.default_config AS provider_config
            FROM forwarding_rules fr
            INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
            WHERE fr.activo = 1
              AND fp.activo = 1
              AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
            ORDER BY fr.id ASC
        ");
        foreach ($stReg->fetchAll(PDO::FETCH_ASSOC) as $rr) {
            $cid = (int)$rr['id_cliente'];
            if (!isset($reglasPorCliente[$cid])) {
                $reglasPorCliente[$cid] = $rr;
            }
        }

        $allMatchedIds = array_values(array_unique(array_merge(
            array_keys($pedidosById),
            array_map(fn($p) => is_array($p) ? (int)$p['id'] : 0, array_values($pedidosByOrden))
        )));
        $allMatchedIds = array_values(array_filter($allMatchedIds, fn($v) => $v > 0));
        $mapaEstado    = self::obtenerMapaEstadoPorPedidos($db, $allMatchedIds);
        $yaEnviadosSet = array_flip($mapaEstado['exitosos']);
        $prodMap       = self::obtenerResumenProductosPorPedidos($db, $allMatchedIds);

        $errores       = [];
        $advertencias  = [];
        $rowsValidadas = [];
        $vistosPedido  = [];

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
                $errores[] = "Fila {$line} (#{$pedido['numero_orden']}): El cliente del pedido no tiene regla HL Express activa.";
                continue;
            }

            $yaEnviado = isset($yaEnviadosSet[$pid]);
            if ($yaEnviado) {
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): Ya fue enviado exitosamente a HL Express; no se volverá a reenviar.";
            }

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

            if (isset($normCheck['campos']['code_city']) && $normCheck['campos']['code_city'] !== '' && !ctype_digit($normCheck['campos']['code_city'])) {
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): code_city '{$normCheck['campos']['code_city']}' no es puramente numérico; verifica que coincida con el catálogo de HL Express.";
            }

            $diff = self::calcularDiffCampos($pedido, $normCheck['campos']);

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
            $provCfg     = json_decode((string)($regla['provider_config'] ?? '{}'), true) ?: [];
            $ruleCfg     = json_decode((string)($regla['config_override'] ?? '{}'), true) ?: [];
            $prodInfo    = $prodMap[$pid] ?? ['items_activos' => 0, 'sin_sku' => []];
            $diagDespues = self::diagnosticarPedido($simRow, array_merge($provCfg, $ruleCfg), $prodInfo);

            if (empty($diff['cambios']) && !$yaEnviado) {
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): Sin cambios detectados en las columnas editables.";
            }
            if (!$diagDespues['listo_para_reenvio'] && !$yaEnviado) {
                $motivosPend = array_merge($diagDespues['campos_sugeridos_labels'], $diagDespues['alertas_productos']);
                $advertencias[] = "Fila {$line} (#{$pedido['numero_orden']}): Aún presenta requisitos pendientes tras editar (" . implode('; ', $motivosPend) . ").";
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
                'campos_faltantes_labels' => array_merge($diagDespues['campos_sugeridos_labels'], $diagDespues['alertas_productos']),
            ];
        }

        $conCambios = count(array_filter($rowsValidadas, fn($r) => !empty($r['tiene_cambios'])));
        $sinCambios = count($rowsValidadas) - $conCambios;

        return [
            'ok'      => true,
            'summary' => [
                'total'        => count($rowsValidadas) + count($errores),
                'validas'      => count($rowsValidadas),
                'con_cambios'  => $conCambios,
                'sin_cambios'  => $sinCambios,
                'errores'      => count($errores),
                'advertencias' => count($advertencias),
            ],
            'cols_detectadas' => $colsEditablesDetectadas,
            'errores'         => $errores,
            'advertencias'    => $advertencias,
            'rows'            => $rowsValidadas,
        ];
    }

    /**
     * Aplica las correcciones validadas del archivo Excel/CSV y ejecuta el reenvío
     * automático a HL Express.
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

        $rows          = is_array($job['rows'] ?? null) ? $job['rows'] : [];
        $archivoNombre = (string)($job['archivo'] ?? 'hlexpress_bulk.xlsx');

        $actualizados       = 0;
        $sinCambios         = 0;
        $reenviadosOk       = 0;
        $reenviadosError    = 0;
        $omitidosYaEnviados = 0;
        $detalles           = [];

        foreach ($rows as $row) {
            $idPedido     = (int)($row['id_pedido'] ?? 0);
            $numOrden     = (string)($row['numero_orden'] ?? $idPedido);
            $yaEnviado    = !empty($row['ya_enviado']);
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
                    'mensaje'        => 'Ya enviado previamente a HL Express (no reenviado).',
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

            $resReenvio = self::reenviarPedidoHLExpress($db, $idPedido);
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
                ':arch'  => mb_substr('bulk_hlexpress_' . $archivoNombre, 0, 250, 'UTF-8'),
                ':total' => count($rows),
                ':ok'    => $actualizados,
                ':err'   => $reenviadosError,
            ]);
        } catch (Throwable $eLog) {
            error_log('HLExpressPendingForwardingService importaciones_csv log error: ' . $eLog->getMessage());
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

    private static function yaEnviadoAHLExpress(PDO $db, int $idPedido): bool
    {
        $stLog = $db->prepare("
            SELECT 1
            FROM forwarding_log fl
            INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
            WHERE fl.id_pedido = :pid
              AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
              AND fl.status = 'success'
            LIMIT 1
        ");
        $stLog->execute([':pid' => $idPedido]);
        if ($stLog->fetchColumn()) {
            return true;
        }

        $stGuia = $db->prepare("
            SELECT 1
            FROM forwarding_guias fg
            INNER JOIN forwarding_providers fp ON fp.id = fg.id_provider
            WHERE fg.id_pedido = :pid
              AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
            LIMIT 1
        ");
        $stGuia->execute([':pid' => $idPedido]);
        return (bool)$stGuia->fetchColumn();
    }

    private static function obtenerReglaHLExpressCliente(PDO $db, int $idCliente, int $idPedido = 0): ?array
    {
        if ($idCliente <= 0) {
            return null;
        }

        if ($idPedido > 0) {
            $stPref = $db->prepare("
                SELECT fr.*, fp.nombre AS provider_nombre, fp.slug, fp.default_config AS provider_config
                FROM forwarding_log fl
                INNER JOIN forwarding_rules fr ON fr.id = fl.id_rule AND fr.activo = 1 AND fr.id_cliente = :cid
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider AND fp.activo = 1
                    AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
                WHERE fl.id_pedido = :pid
                  AND fl.status != 'cancelled'
                ORDER BY fl.id DESC
                LIMIT 1
            ");
            $stPref->execute([':cid' => $idCliente, ':pid' => $idPedido]);
            $pref = $stPref->fetch(PDO::FETCH_ASSOC);
            if ($pref) {
                return $pref;
            }
        }

        $stmt = $db->prepare("
            SELECT fr.*, fp.nombre AS provider_nombre, fp.slug, fp.default_config AS provider_config
            FROM forwarding_rules fr
            INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
            WHERE fr.id_cliente = :cid
              AND fr.activo = 1
              AND fp.activo = 1
              AND (fp.slug = 'hlexpress' OR fp.slug LIKE '%hlexpress%')
            ORDER BY fr.id ASC
            LIMIT 1
        ");
        $stmt->execute([':cid' => $idCliente]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Resumen en lote de productos por pedido para validar stock neto y SKU.
     *
     * @return array<int, array{items_activos: int, sin_sku: array<int, string>}>
     */
    private static function obtenerResumenProductosPorPedidos(PDO $db, array $pedidoIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $pedidoIds), fn($v) => $v > 0)));
        if (empty($ids)) {
            return [];
        }

        $out = [];
        foreach ($ids as $pid) {
            $out[$pid] = ['items_activos' => 0, 'sin_sku' => []];
        }

        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $st = $db->prepare("
                    SELECT
                        pp.id_pedido,
                        pp.id_producto,
                        GREATEST(0, COALESCE(pp.cantidad, 0) - COALESCE(pp.cantidad_devuelta, 0)) AS neta,
                        TRIM(COALESCE(pr.sku, '')) AS sku,
                        COALESCE(NULLIF(TRIM(pr.nombre), ''), CONCAT('Producto #', pp.id_producto)) AS producto_nombre
                    FROM pedidos_productos pp
                    LEFT JOIN productos pr ON pr.id = pp.id_producto
                    WHERE pp.id_pedido IN ({$ph})
                ");
                $st->execute($chunk);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $pid  = (int)$r['id_pedido'];
                    $neta = (int)($r['neta'] ?? 0);
                    if ($neta <= 0) {
                        continue;
                    }
                    $out[$pid]['items_activos'] += $neta;
                    if (($r['sku'] ?? '') === '') {
                        $nom = (string)$r['producto_nombre'];
                        if (!in_array($nom, $out[$pid]['sin_sku'], true)) {
                            $out[$pid]['sin_sku'][] = $nom;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('HLExpressPendingForwardingService::obtenerResumenProductosPorPedidos error: ' . $e->getMessage());
        }

        return $out;
    }

    private static function cargarPedidoParaEdicion(PDO $db, int $idPedido): ?array
    {
        $stmt = $db->prepare("
            SELECT
                p.id, p.numero_orden, p.destinatario, p.telefono, p.direccion,
                p.code_city, p.codigo_postal, p.postalCode, p.departmentName, p.municipalitiesName,
                p.Location, p.betweenStreets, p.comentario,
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

    private static function normalizarCodeCity(string $raw): string
    {
        $val = trim($raw);
        return ($val === '' || $val === '0') ? '' : $val;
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
            if ($key === 'code_city' && $val === '0') {
                $val = '';
            }

            if ($val === '' && !$allowEmptyOptional) {
                continue;
            }

            if (in_array($key, ['destinatario', 'direccion'], true) && $allowEmptyOptional && $val === '') {
                return ['ok' => false, 'error' => "El campo {$meta['label']} es obligatorio para HL Express y no puede quedar vacío."];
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
            if ($key === 'code_city') {
                $actualCc = self::normalizarCodeCity((string)($pedidoActual['code_city'] ?? ''));
                $nuevoCc  = self::normalizarCodeCity((string)$nuevoVal);
                if ($nuevoCc !== $actualCc) {
                    $cambios['code_city'] = [
                        'label' => self::EDITABLE_FIELDS[$key]['label'],
                        'antes' => $actualCc,
                        'nuevo' => $nuevoCc,
                    ];
                    $nuevos['code_city'] = $nuevoCc;
                }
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
     *  - `code_city` ('' / '0' -> NULL)
     *  - `codigo_postal` + `postalCode`
     *  - Geografía con país por defecto Panamá (id_pais = 8)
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
            $diff          = self::calcularDiffCampos($pedidoActual, $campos);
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

        $sets    = [];
        $params  = [':id' => $idPedido];
        $antes   = [];
        $despues = [];

        $idPais           = !empty($pedidoActual['id_pais']) ? (int)$pedidoActual['id_pais'] : 8; // Panamá por defecto
        $effectiveIdDepto = !empty($pedidoActual['id_departamento']) ? (int)$pedidoActual['id_departamento'] : null;
        $effectiveIdMuni  = !empty($pedidoActual['id_municipio']) ? (int)$pedidoActual['id_municipio'] : null;

        if (array_key_exists('code_city', $camposAplicar)) {
            $ccVal = self::normalizarCodeCity((string)$camposAplicar['code_city']);
            $sets[] = 'code_city = :code_city';
            $params[':code_city'] = $ccVal !== '' ? $ccVal : null;
            $antes['code_city']   = $pedidoActual['code_city'] ?? null;
            $despues['code_city'] = $ccVal !== '' ? $ccVal : null;
        }

        if (array_key_exists('codigo_postal', $camposAplicar)) {
            $cpVal = (string)$camposAplicar['codigo_postal'];
            $sets[] = 'codigo_postal = :codigo_postal';
            $sets[] = 'postalCode = :postalCode';
            $params[':codigo_postal'] = $cpVal !== '' ? $cpVal : null;
            $params[':postalCode']    = $cpVal !== '' ? $cpVal : null;
            $antes['codigo_postal']   = $pedidoActual['codigo_postal'] ?? $pedidoActual['postalCode'] ?? null;
            $despues['codigo_postal'] = $cpVal !== '' ? $cpVal : null;
            $despues['postalCode']    = $cpVal !== '' ? $cpVal : null;
        }

        foreach (['direccion', 'destinatario', 'telefono', 'entre_calles', 'comentario'] as $simpleKey) {
            if (!array_key_exists($simpleKey, $camposAplicar)) {
                continue;
            }
            $col = self::EDITABLE_FIELDS[$simpleKey]['col'];
            $val = (string)$camposAplicar[$simpleKey];
            $sets[] = "{$col} = :{$col}";
            $params[":{$col}"] = $val !== '' ? $val : null;
            $antes[$col]       = $pedidoActual[$col] ?? null;
            $despues[$col]     = $val !== '' ? $val : null;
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
                'actualizar_hlexpress',
                $userId,
                $antes,
                $despues,
                $db
            );
        } catch (Throwable $eAudit) {
            error_log('HLExpressPendingForwardingService auditoria aviso: ' . $eAudit->getMessage());
        }

        return ['actualizado' => true, 'cambios' => $cambiosMeta];
    }

    /**
     * Enmascara claves/tokens sensibles en mensajes o respuestas de error.
     */
    public static function sanitizeSensitiveText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $patterns = [
            '/(X-API-KEY\s*[:=]\s*)([^\s,"\';\}]+)/i',
            '/(Authorization\s*[:=]\s*(?:Bearer\s+)?)([^\s,"\';\}]+)/i',
            '/(["\']?(?:api[_\-]?key|token|password|secret)["\']?\s*[:=]\s*["\']?)([^"\'\s,;\}]+)/i',
        ];
        return (string)preg_replace($patterns, '$1[REDACTED]', $text);
    }

    /**
     * Enmascara recursivamente claves sensibles en un array decodificado.
     */
    private static function sanitizeSensitiveValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match('/api[_\-]?key|x-api-key|authorization|token|password|secret/i', $k)) {
                    $clean[$k] = '[REDACTED]';
                } else {
                    $clean[$k] = self::sanitizeSensitiveValue($v);
                }
            }
            return $clean;
        }
        if (is_string($value)) {
            return self::sanitizeSensitiveText($value);
        }
        return $value;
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
            $s = (string)preg_replace('/[\s\-\/\(\)\.]+/', '_', $s);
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
