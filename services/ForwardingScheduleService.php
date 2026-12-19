<?php
/**
 * ForwardingScheduleService
 *
 * Motor de horarios de corte (Envíos Programados) para reglas de Forwarding
 * (ej. DovExpress Costa Rica: 07:30 para salida GAM el mismo día y 15:00 para
 * salida al día siguiente).
 *
 * Principios clave:
 *  - Todas las horas persistidas en `forwarding_log.scheduled_dispatch_at` están en UTC
 *    y se comparan contra `UTC_TIMESTAMP()` en MySQL, evitando desfases por php.ini o
 *    zona horaria de sesión.
 *  - Todos los cálculos de cortes y etiquetas visibles usan la zona horaria configurada
 *    en la regla (por defecto `America/Costa_Rica`).
 *  - La ejecución concurrente se protege con `GET_LOCK` en MySQL y reclamo atómico por fila.
 */

require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../modelo/forwarding.php';

class ForwardingScheduleService
{
    public const DEFAULT_TIMEZONE         = 'America/Costa_Rica';
    public const DEFAULT_CUTOFFS          = ['07:30', '15:00'];
    public const DEFAULT_DAYS_OF_WEEK     = [1, 2, 3, 4, 5, 6]; // ISO-8601: 1=Lun .. 7=Dom
    public const DEFAULT_SATURDAY_CUTOFFS = ['07:30'];

    /**
     * Estados cerrados/terminales en `estados_pedidos`:
     *  3 = Entregado, 7 = Devuelto, 9 = Rechazado,
     * 14 = Entregado – liquidado, 15 = Devolución – entregado a bodega, 17 = Cancelado.
     * (Nota: 6 = "No hay quien reciba en domicilio", NO es terminal.)
     */
    public const TERMINAL_ORDER_STATES = [3, 7, 9, 14, 15, 17];

    public const HEARTBEAT_FILE  = __DIR__ . '/../logs/forwarding_scheduler.heartbeat';
    public const MYSQL_LOCK_NAME = 'paquetemaster_forwarding_scheduler';

    private const DAY_NAMES_SHORT = [
        1 => 'Lun',
        2 => 'Mar',
        3 => 'Mié',
        4 => 'Jue',
        5 => 'Vie',
        6 => 'Sáb',
        7 => 'Dom',
    ];

    private const TZ_SHORT_MAP = [
        'America/Costa_Rica'  => 'CR',
        'America/Managua'     => 'NI',
        'America/El_Salvador' => 'SV',
        'America/Guatemala'   => 'GT',
        'America/Mexico_City' => 'MX',
        'UTC'                 => 'UTC',
    ];

    /**
     * Configuración por defecto de horarios de corte.
     */
    public static function getDefaultConfig(?string $providerSlug = null): array
    {
        return [
            'timezone'             => self::DEFAULT_TIMEZONE,
            'cutoffs'              => self::DEFAULT_CUTOFFS,
            'days_of_week'         => self::DEFAULT_DAYS_OF_WEEK,
            'saturday_cutoffs'     => self::DEFAULT_SATURDAY_CUTOFFS,
            'skip_terminal_states' => true,
        ];
    }

    /**
     * Normaliza y valida una configuración de horarios (JSON string, array o null).
     *
     * @param string|array|null $rawConfig
     * @param string|null $providerSlug
     * @return array
     */
    public static function normalizeConfig($rawConfig, ?string $providerSlug = null): array
    {
        $defaults = self::getDefaultConfig($providerSlug);

        if (is_string($rawConfig)) {
            $trimmed = trim($rawConfig);
            $decoded = $trimmed !== '' ? json_decode($trimmed, true) : null;
            $input = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawConfig)) {
            $input = $rawConfig;
        } else {
            $input = [];
        }

        // Zona horaria válida
        $validTimezones = DateTimeZone::listIdentifiers();
        $tz = trim((string)($input['timezone'] ?? $defaults['timezone']));
        if ($tz === '' || !in_array($tz, $validTimezones, true)) {
            $tz = self::DEFAULT_TIMEZONE;
        }

        // Cortes regulares HH:MM
        $cutoffs = self::normalizeTimeList($input['cutoffs'] ?? null);
        if (empty($cutoffs)) {
            $cutoffs = self::DEFAULT_CUTOFFS;
        }

        // Días de la semana ISO (1..7)
        $days = [];
        if (isset($input['days_of_week']) && is_array($input['days_of_week'])) {
            foreach ($input['days_of_week'] as $d) {
                $di = (int)$d;
                if ($di >= 1 && $di <= 7 && !in_array($di, $days, true)) {
                    $days[] = $di;
                }
            }
        }
        sort($days);
        if (empty($days)) {
            $days = self::DEFAULT_DAYS_OF_WEEK;
        }

        // Cortes especiales de sábado:
        // Si la clave existe explícitamente (incluso []), respetarla;
        // si no viene en el arreglo de entrada, usar default solo si la config viene vacía.
        if (array_key_exists('saturday_cutoffs', $input)) {
            $satCutoffs = self::normalizeTimeList($input['saturday_cutoffs']);
        } elseif (empty($input)) {
            $satCutoffs = self::DEFAULT_SATURDAY_CUTOFFS;
        } else {
            $satCutoffs = [];
        }

        $skipTerminal = array_key_exists('skip_terminal_states', $input)
            ? filter_var($input['skip_terminal_states'], FILTER_VALIDATE_BOOLEAN)
            : true;

        return [
            'timezone'             => $tz,
            'cutoffs'              => $cutoffs,
            'days_of_week'         => $days,
            'saturday_cutoffs'     => $satCutoffs,
            'skip_terminal_states' => $skipTerminal,
        ];
    }

    /**
     * Limpia, valida HH:MM, deduplica y ordena ascendentemente una lista de horas.
     */
    private static function normalizeTimeList($rawList): array
    {
        if (is_string($rawList)) {
            $rawList = preg_split('/[\s,;]+/', trim($rawList)) ?: [];
        }
        if (!is_array($rawList)) {
            return [];
        }

        $valid = [];
        foreach ($rawList as $t) {
            $clean = trim((string)$t);
            if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $clean, $m)) {
                $hhmm = $m[1] . ':' . $m[2];
                if (!in_array($hhmm, $valid, true)) {
                    $valid[] = $hhmm;
                }
            }
        }
        sort($valid);
        return $valid;
    }

    /**
     * Devuelve un código corto legible para una zona horaria.
     */
    public static function getTzShort(string $timezone): string
    {
        return self::TZ_SHORT_MAP[$timezone] ?? $timezone;
    }

    /**
     * Genera un resumen breve en español de la configuración de horarios.
     * Ej: "07:30 · 15:00 (CR) · Lun–Vie, Sáb 07:30"
     */
    public static function resumirConfigTexto($rawConfig): string
    {
        $cfg = self::normalizeConfig($rawConfig);
        $cutoffsStr = implode(' · ', $cfg['cutoffs']);
        $tzShort = self::getTzShort($cfg['timezone']);

        $days = $cfg['days_of_week'];
        $hasSat = in_array(6, $days, true);
        $hasSatSpecial = $hasSat && !empty($cfg['saturday_cutoffs']) && $cfg['saturday_cutoffs'] !== $cfg['cutoffs'];

        $regularDays = $hasSatSpecial
            ? array_values(array_filter($days, fn($d) => $d !== 6))
            : $days;

        $daysPart = self::formatDayRanges($regularDays);
        if ($hasSatSpecial) {
            $satStr = 'Sáb ' . implode('/', $cfg['saturday_cutoffs']);
            $daysPart = $daysPart !== '' ? ($daysPart . ', ' . $satStr) : $satStr;
        }

        return "{$cutoffsStr} ({$tzShort})" . ($daysPart !== '' ? " · {$daysPart}" : '');
    }

    private static function formatDayRanges(array $days): string
    {
        if (empty($days)) {
            return '';
        }
        sort($days);
        $ranges = [];
        $start = $days[0];
        $prev  = $days[0];

        for ($i = 1, $n = count($days); $i < $n; $i++) {
            $cur = $days[$i];
            if ($cur === $prev + 1) {
                $prev = $cur;
                continue;
            }
            $ranges[] = self::formatSingleRange($start, $prev);
            $start = $cur;
            $prev  = $cur;
        }
        $ranges[] = self::formatSingleRange($start, $prev);

        return implode(', ', $ranges);
    }

    private static function formatSingleRange(int $start, int $end): string
    {
        $sName = self::DAY_NAMES_SHORT[$start] ?? (string)$start;
        $eName = self::DAY_NAMES_SHORT[$end] ?? (string)$end;
        if ($start === $end) {
            return $sName;
        }
        if ($end === $start + 1) {
            return "{$sName}, {$eName}";
        }
        return "{$sName}–{$eName}";
    }

    /**
     * Calcula el próximo corte válido estrictamente posterior a `$ahoraUtc`.
     *
     * @param string|array|null $scheduleConfig
     * @param DateTimeImmutable|null $ahoraUtc
     * @return array{utc:string,local:string,local_iso:string,local_label:string,cutoff_hhmm:string,timezone:string}
     */
    public static function calcularProximoCorte($scheduleConfig, ?DateTimeImmutable $ahoraUtc = null): array
    {
        $cfg = self::normalizeConfig($scheduleConfig);
        $utcTz = new DateTimeZone('UTC');
        $localTz = new DateTimeZone($cfg['timezone']);

        $nowUtc = $ahoraUtc
            ? $ahoraUtc->setTimezone($utcTz)
            : new DateTimeImmutable('now', $utcTz);
        $nowLocal = $nowUtc->setTimezone($localTz);

        $baseDateStr = $nowLocal->format('Y-m-d');
        $chosenLocal = null;
        $chosenHHMM  = null;

        for ($offset = 0; $offset <= 14; $offset++) {
            $dayObj = (new DateTimeImmutable($baseDateStr . ' 00:00:00', $localTz))
                ->modify("+{$offset} days");
            $isoDow = (int)$dayObj->format('N');

            if (!in_array($isoDow, $cfg['days_of_week'], true)) {
                continue;
            }

            $dayCutoffs = ($isoDow === 6 && !empty($cfg['saturday_cutoffs']))
                ? $cfg['saturday_cutoffs']
                : $cfg['cutoffs'];

            $ymd = $dayObj->format('Y-m-d');
            foreach ($dayCutoffs as $hhmm) {
                $candidate = new DateTimeImmutable("{$ymd} {$hhmm}:00", $localTz);
                if ($candidate > $nowLocal) {
                    $chosenLocal = $candidate;
                    $chosenHHMM  = $hhmm;
                    break 2;
                }
            }
        }

        // Fallback de seguridad extrema (nunca debería ocurrir con config normalizada)
        if ($chosenLocal === null) {
            $chosenHHMM = $cfg['cutoffs'][0];
            $chosenLocal = $nowLocal->modify('+1 day')->setTime(
                (int)substr($chosenHHMM, 0, 2),
                (int)substr($chosenHHMM, 3, 2),
                0
            );
        }

        $chosenUtc = $chosenLocal->setTimezone($utcTz);
        $fmt = self::formatearDesdeUtc($chosenUtc->format('Y-m-d H:i:s'), $cfg['timezone'], $nowUtc);

        return [
            'utc'         => $chosenUtc->format('Y-m-d H:i:s'),
            'local'       => $chosenLocal->format('Y-m-d H:i:s'),
            'local_iso'   => $chosenLocal->format('Y-m-d\TH:i'),
            'local_label' => $fmt['local_label'],
            'cutoff_hhmm' => $chosenHHMM,
            'timezone'    => $cfg['timezone'],
        ];
    }

    /**
     * Calcula los próximos N cortes consecutivos.
     *
     * @param string|array|null $scheduleConfig
     * @param int $cantidad
     * @param DateTimeImmutable|null $ahoraUtc
     * @return array<int, array>
     */
    public static function calcularProximosCortes($scheduleConfig, int $cantidad = 4, ?DateTimeImmutable $ahoraUtc = null): array
    {
        $cantidad = max(1, min(12, $cantidad));
        $utcTz = new DateTimeZone('UTC');
        $cursor = $ahoraUtc
            ? $ahoraUtc->setTimezone($utcTz)
            : new DateTimeImmutable('now', $utcTz);

        $cortes = [];
        for ($i = 0; $i < $cantidad; $i++) {
            $proximo = self::calcularProximoCorte($scheduleConfig, $cursor);
            $cortes[] = $proximo;
            $cursor = (new DateTimeImmutable($proximo['utc'], $utcTz))->modify('+1 second');
        }

        return $cortes;
    }

    /**
     * Formatea una fecha/hora UTC hacia la zona horaria indicada con etiqueta en español.
     *
     * @return array{utc:string,local:string,local_iso:string,local_label:string,timezone:string,tz_short:string,is_due:bool}
     */
    public static function formatearDesdeUtc(?string $utcDatetime, string $timezone = self::DEFAULT_TIMEZONE, ?DateTimeImmutable $ahoraUtc = null): array
    {
        $validTimezones = DateTimeZone::listIdentifiers();
        $tz = in_array($timezone, $validTimezones, true) ? $timezone : self::DEFAULT_TIMEZONE;
        $tzShort = self::getTzShort($tz);

        $clean = trim((string)($utcDatetime ?? ''));
        if ($clean === '') {
            return [
                'utc'         => '',
                'local'       => '',
                'local_iso'   => '',
                'local_label' => '—',
                'timezone'    => $tz,
                'tz_short'    => $tzShort,
                'is_due'      => false,
            ];
        }

        $utcTz = new DateTimeZone('UTC');
        $localTz = new DateTimeZone($tz);

        try {
            $dtUtc = new DateTimeImmutable($clean, $utcTz);
        } catch (Throwable $e) {
            return [
                'utc'         => $clean,
                'local'       => $clean,
                'local_iso'   => '',
                'local_label' => $clean,
                'timezone'    => $tz,
                'tz_short'    => $tzShort,
                'is_due'      => false,
            ];
        }

        $nowUtc = $ahoraUtc
            ? $ahoraUtc->setTimezone($utcTz)
            : new DateTimeImmutable('now', $utcTz);
        $dtLocal = $dtUtc->setTimezone($localTz);
        $nowLocal = $nowUtc->setTimezone($localTz);

        $ymdLocal = $dtLocal->format('Y-m-d');
        $ymdToday = $nowLocal->format('Y-m-d');
        $ymdTomorrow = $nowLocal->modify('+1 day')->format('Y-m-d');
        $hhmm = $dtLocal->format('H:i');

        if ($ymdLocal === $ymdToday) {
            $prefix = 'Hoy';
        } elseif ($ymdLocal === $ymdTomorrow) {
            $prefix = 'Mañana';
        } else {
            $dowName = self::DAY_NAMES_SHORT[(int)$dtLocal->format('N')] ?? '';
            $prefix = trim("{$dowName} " . $dtLocal->format('d/m'));
        }

        $label = "{$prefix} {$hhmm} ({$tzShort})";

        return [
            'utc'         => $dtUtc->format('Y-m-d H:i:s'),
            'local'       => $dtLocal->format('Y-m-d H:i:s'),
            'local_iso'   => $dtLocal->format('Y-m-d\TH:i'),
            'local_label' => $label,
            'timezone'    => $tz,
            'tz_short'    => $tzShort,
            'is_due'      => ($dtUtc <= $nowUtc),
        ];
    }

    /**
     * Convierte una fecha/hora local (ej. desde <input type="datetime-local">) a UTC `Y-m-d H:i:s`.
     */
    public static function parsearLocalAUtc(string $localDatetime, string $timezone = self::DEFAULT_TIMEZONE): ?string
    {
        $clean = trim($localDatetime);
        if ($clean === '') {
            return null;
        }

        $validTimezones = DateTimeZone::listIdentifiers();
        $tz = in_array($timezone, $validTimezones, true) ? $timezone : self::DEFAULT_TIMEZONE;
        $localTz = new DateTimeZone($tz);
        $utcTz = new DateTimeZone('UTC');

        $formats = ['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s'];
        foreach ($formats as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $clean, $localTz);
            if ($dt instanceof DateTimeImmutable) {
                $errs = DateTimeImmutable::getLastErrors();
                if ($errs === false || ($errs['warning_count'] === 0 && $errs['error_count'] === 0)) {
                    return $dt->setTimezone($utcTz)->format('Y-m-d H:i:s');
                }
            }
        }

        return null;
    }

    /**
     * Recalcula `scheduled_dispatch_at` de todos los logs actualmente en estado 'scheduled'
     * pertenecientes a una regla, usando la nueva configuración de horarios.
     */
    public static function recalcularLogsProgramadosDeRegla(PDO $db, int $idRule, array $scheduleConfig): int
    {
        if ($idRule <= 0) {
            return 0;
        }

        $corte = self::calcularProximoCorte($scheduleConfig);
        $motivo = "Programado para corte {$corte['cutoff_hhmm']} ({$corte['timezone']}) — {$corte['local_label']}";

        $stmt = $db->prepare("
            UPDATE forwarding_log
            SET scheduled_dispatch_at = :utc,
                error_message = :motivo
            WHERE id_rule = :id_rule
              AND status = 'scheduled'
        ");
        $stmt->execute([
            ':utc'     => $corte['utc'],
            ':motivo'  => $motivo,
            ':id_rule' => $idRule,
        ]);

        return $stmt->rowCount();
    }

    /**
     * Registra un latido (heartbeat) del programador de cortes para monitoreo en la UI.
     */
    public static function registrarHeartbeat(array $meta = []): void
    {
        try {
            $dir = dirname(self::HEARTBEAT_FILE);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $payload = [
                'updated_at_utc' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'pid'            => function_exists('getmypid') ? getmypid() : null,
                'meta'           => $meta,
            ];
            @file_put_contents(self::HEARTBEAT_FILE, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
            error_log('ForwardingScheduleService::registrarHeartbeat aviso: ' . $e->getMessage());
        }
    }

    /**
     * Obtiene un resumen operativo del estado del programador de cortes para la UI.
     */
    public static function obtenerResumenEstado(PDO $db): array
    {
        $utcTz = new DateTimeZone('UTC');
        $nowUtc = new DateTimeImmutable('now', $utcTz);
        $crFmtNow = self::formatearDesdeUtc($nowUtc->format('Y-m-d H:i:s'), self::DEFAULT_TIMEZONE, $nowUtc);

        $totalScheduled = 0;
        $dueNow = 0;
        $rulesScheduledCount = 0;
        $nextDispatchUtc = null;
        $nextDispatchTz = self::DEFAULT_TIMEZONE;

        try {
            $stCounts = $db->query("
                SELECT
                    COUNT(*) AS total_scheduled,
                    COALESCE(SUM(CASE WHEN scheduled_dispatch_at IS NOT NULL AND scheduled_dispatch_at <= UTC_TIMESTAMP() THEN 1 ELSE 0 END), 0) AS due_now
                FROM forwarding_log
                WHERE status = 'scheduled'
            ");
            $cRow = $stCounts->fetch(PDO::FETCH_ASSOC) ?: [];
            $totalScheduled = (int)($cRow['total_scheduled'] ?? 0);
            $dueNow = (int)($cRow['due_now'] ?? 0);
        } catch (Throwable $e) {
            error_log('ForwardingScheduleService::obtenerResumenEstado counts aviso: ' . $e->getMessage());
        }

        try {
            $stRules = $db->query("SELECT COUNT(*) FROM forwarding_rules WHERE activo = 1 AND modo_envio = 'scheduled'");
            $rulesScheduledCount = (int)$stRules->fetchColumn();
        } catch (Throwable $e) {
            error_log('ForwardingScheduleService::obtenerResumenEstado rules aviso: ' . $e->getMessage());
        }

        try {
            $stNext = $db->query("
                SELECT fl.scheduled_dispatch_at, fr.schedule_config
                FROM forwarding_log fl
                LEFT JOIN forwarding_rules fr ON fr.id = fl.id_rule
                WHERE fl.status = 'scheduled'
                  AND fl.scheduled_dispatch_at IS NOT NULL
                ORDER BY fl.scheduled_dispatch_at ASC
                LIMIT 1
            ");
            $nRow = $stNext->fetch(PDO::FETCH_ASSOC);
            if ($nRow && !empty($nRow['scheduled_dispatch_at'])) {
                $nextDispatchUtc = (string)$nRow['scheduled_dispatch_at'];
                if (!empty($nRow['schedule_config'])) {
                    $cfg = self::normalizeConfig($nRow['schedule_config']);
                    $nextDispatchTz = $cfg['timezone'];
                }
            }
        } catch (Throwable $e) {
            error_log('ForwardingScheduleService::obtenerResumenEstado next aviso: ' . $e->getMessage());
        }

        // Revisar el heartbeat más reciente entre forwarding_scheduler.heartbeat y logistics_worker.heartbeat
        $workerHeartbeat = __DIR__ . '/../logs/logistics_worker.heartbeat';
        $latestMtime = null;
        $latestSource = null;

        foreach ([
            'scheduler'        => self::HEARTBEAT_FILE,
            'logistics_worker' => $workerHeartbeat,
        ] as $src => $path) {
            if (is_file($path)) {
                $mt = @filemtime($path);
                if ($mt !== false && ($latestMtime === null || $mt > $latestMtime)) {
                    $latestMtime = $mt;
                    $latestSource = $src;
                }
            }
        }

        $lastHeartbeatUtc = null;
        $lastHeartbeatCrLabel = null;
        $heartbeatAgeSeconds = null;
        $workerAlive = false;

        if ($latestMtime !== null) {
            $hbDt = (new DateTimeImmutable('@' . $latestMtime))->setTimezone($utcTz);
            $lastHeartbeatUtc = $hbDt->format('Y-m-d H:i:s');
            $hbFmt = self::formatearDesdeUtc($lastHeartbeatUtc, self::DEFAULT_TIMEZONE, $nowUtc);
            $lastHeartbeatCrLabel = $hbFmt['local_label'];
            $heartbeatAgeSeconds = max(0, $nowUtc->getTimestamp() - $latestMtime);
            $workerAlive = ($heartbeatAgeSeconds <= 600);
        }

        $nextFmt = $nextDispatchUtc !== null
            ? self::formatearDesdeUtc($nextDispatchUtc, $nextDispatchTz, $nowUtc)
            : null;

        return [
            'total_scheduled'          => $totalScheduled,
            'due_now'                  => $dueNow,
            'rules_scheduled_count'    => $rulesScheduledCount,
            'next_dispatch_utc'        => $nextDispatchUtc,
            'next_dispatch_local_label'=> $nextFmt ? $nextFmt['local_label'] : null,
            'last_heartbeat_utc'       => $lastHeartbeatUtc,
            'last_heartbeat_cr_label'  => $lastHeartbeatCrLabel,
            'last_heartbeat_source'    => $latestSource,
            'heartbeat_age_seconds'    => $heartbeatAgeSeconds,
            'worker_alive'             => $workerAlive,
            'cr_now_label'             => $crFmtNow['local_label'],
            'server_utc_now'           => $nowUtc->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Procesa todos los logs en estado 'scheduled' cuyo `scheduled_dispatch_at <= UTC_TIMESTAMP()`.
     *
     * @param PDO|null $db
     * @param array $options ['limit'=>150, 'id_provider'=>?int, 'id_rule'=>?int, 'throttle_ms'=>150, 'dry_run'=>bool]
     * @return array Resumen completo de la corrida
     */
    public static function procesarCortesVencidos(?PDO $db = null, array $options = []): array
    {
        $db = $db ?: (new Conexion())->conectar();

        $limit      = isset($options['limit']) ? max(1, min(500, (int)$options['limit'])) : 150;
        $idProvider = isset($options['id_provider']) && (int)$options['id_provider'] > 0 ? (int)$options['id_provider'] : null;
        $idRule     = isset($options['id_rule']) && (int)$options['id_rule'] > 0 ? (int)$options['id_rule'] : null;
        $throttleMs = isset($options['throttle_ms']) ? max(0, min(5000, (int)$options['throttle_ms'])) : 150;
        $dryRun     = !empty($options['dry_run']);

        $summary = [
            'success'              => true,
            'locked'               => false,
            'dry_run'              => $dryRun,
            'found'                => 0,
            'dispatched_ok'        => 0,
            'failed'               => 0,
            'skipped_terminal'     => 0,
            'skipped_inactive'     => 0,
            'skipped_already_sent' => 0,
            'moved_to_paused'      => 0,
            'deferred_rate_limit'  => 0,
            'errors'               => [],
            'preview'              => [],
        ];

        $lockAcquired = false;
        try {
            $stLock = $db->prepare("SELECT GET_LOCK(:name, 0)");
            $stLock->execute([':name' => self::MYSQL_LOCK_NAME]);
            $lockVal = $stLock->fetchColumn();
            if ((int)$lockVal !== 1) {
                $summary['locked'] = true;
                $summary['message'] = 'Otra ejecución del programador de cortes está en progreso.';
                return $summary;
            }
            $lockAcquired = true;

            $where = [
                "fl.status = 'scheduled'",
                "fl.scheduled_dispatch_at IS NOT NULL",
                "fl.scheduled_dispatch_at <= UTC_TIMESTAMP()",
            ];
            $params = [];

            if ($idProvider !== null) {
                $where[] = "fl.id_provider = :id_provider";
                $params[':id_provider'] = $idProvider;
            }
            if ($idRule !== null) {
                $where[] = "fl.id_rule = :id_rule";
                $params[':id_rule'] = $idRule;
            }

            $sql = "
                SELECT
                    fl.id,
                    fl.id_pedido,
                    fl.id_provider,
                    fl.id_rule,
                    fl.scheduled_dispatch_at,
                    p.id AS pedido_existe_id,
                    p.numero_orden,
                    p.id_estado,
                    p.id_cliente,
                    fp.nombre AS provider_nombre,
                    fp.slug AS provider_slug,
                    fp.activo AS provider_activo,
                    fr.id AS rule_existe_id,
                    fr.activo AS rule_activo,
                    fr.modo_envio AS rule_modo_envio,
                    fr.schedule_config AS rule_schedule_config
                FROM forwarding_log fl
                LEFT JOIN pedidos p ON p.id = fl.id_pedido
                LEFT JOIN forwarding_providers fp ON fp.id = fl.id_provider
                LEFT JOIN forwarding_rules fr ON fr.id = fl.id_rule
                WHERE " . implode(' AND ', $where) . "
                ORDER BY fl.scheduled_dispatch_at ASC, fl.id ASC
                LIMIT {$limit}
            ";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $summary['found'] = count($rows);

            if ($dryRun) {
                foreach ($rows as $r) {
                    $cfg = self::normalizeConfig($r['rule_schedule_config'] ?? null);
                    $fmt = self::formatearDesdeUtc((string)$r['scheduled_dispatch_at'], $cfg['timezone']);
                    $summary['preview'][] = [
                        'log_id'                => (int)$r['id'],
                        'id_pedido'             => (int)$r['id_pedido'],
                        'numero_orden'          => (string)($r['numero_orden'] ?? ''),
                        'provider'              => (string)($r['provider_nombre'] ?? $r['provider_slug'] ?? ''),
                        'id_estado'             => $r['id_estado'] !== null ? (int)$r['id_estado'] : null,
                        'scheduled_dispatch_at' => (string)$r['scheduled_dispatch_at'],
                        'scheduled_local_label' => $fmt['local_label'],
                    ];
                }
                $summary['message'] = "Dry-run: {$summary['found']} envío(s) programado(s) vencido(s) listo(s) para despachar.";
                return $summary;
            }

            require_once __DIR__ . '/ForwardingService.php';
            $hasQueueService = is_file(__DIR__ . '/LogisticsQueueService.php');
            if ($hasQueueService) {
                require_once __DIR__ . '/LogisticsQueueService.php';
            }

            $stClaim = $db->prepare("
                UPDATE forwarding_log
                SET status = 'pending'
                WHERE id = :id
                  AND status = 'scheduled'
            ");
            $stDefer = $db->prepare("
                UPDATE forwarding_log
                SET status = 'scheduled',
                    scheduled_dispatch_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE),
                    error_message = :msg
                WHERE id = :id
            ");

            $rateLimitedProviders = [];
            $totalRows = count($rows);

            foreach ($rows as $idx => $row) {
                $logId      = (int)$row['id'];
                $idPedido   = (int)$row['id_pedido'];
                $idProv     = (int)$row['id_provider'];
                $idRuleRow  = (int)$row['id_rule'];
                $ordLabel   = (string)($row['numero_orden'] ?? $idPedido);
                $cfg        = self::normalizeConfig($row['rule_schedule_config'] ?? null);

                // 1. Si este proveedor ya devolvió HTTP 429 en esta corrida, reprogramar +2 min sin reclamar a 'pending'
                if (!empty($rateLimitedProviders[$idProv])) {
                    $stDefer->execute([
                        ':id'  => $logId,
                        ':msg' => 'Reprogramado +2 min por límite de tasa (HTTP 429) del proveedor en el lote actual.',
                    ]);
                    $summary['deferred_rate_limit']++;
                    continue;
                }

                // 2. Reclamo atómico anti-duplicado
                $stClaim->execute([':id' => $logId]);
                if ($stClaim->rowCount() === 0) {
                    continue;
                }

                // 3. Verificar si el pedido ya no existe o pasó a estado cerrado/cancelado
                $skipTerminal = !empty($cfg['skip_terminal_states']);
                $idEstado = $row['id_estado'] !== null ? (int)$row['id_estado'] : null;
                if (empty($row['pedido_existe_id']) || ($skipTerminal && $idEstado !== null && in_array($idEstado, self::TERMINAL_ORDER_STATES, true))) {
                    ForwardingModel::actualizarLog($logId, [
                        'status'        => 'cancelled',
                        'error_message' => 'Omitido en corte programado: pedido cancelado o en estado cerrado.',
                    ]);
                    $summary['skipped_terminal']++;
                    continue;
                }

                // 4. Verificar si el proveedor o la regla fueron desactivados antes del corte
                $providerInactive = empty($row['provider_activo']);
                $ruleInactive = !empty($row['rule_existe_id']) && empty($row['rule_activo']);
                if ($providerInactive || $ruleInactive) {
                    ForwardingModel::actualizarLog($logId, [
                        'status'        => 'cancelled',
                        'error_message' => 'Omitido en corte programado: regla o proveedor desactivado antes del corte.',
                    ]);
                    $summary['skipped_inactive']++;
                    continue;
                }

                // 5. Si la regla pasó a Modo Manual antes del corte, mover a 'paused'
                if (!empty($row['rule_existe_id']) && ($row['rule_modo_envio'] ?? '') === 'manual') {
                    ForwardingModel::actualizarLog($logId, [
                        'status'        => 'paused',
                        'error_message' => 'Movido a cola manual: la regla cambió a Modo Manual antes del corte.',
                    ]);
                    $summary['moved_to_paused']++;
                    continue;
                }

                // 6. Candado de idempotencia: verificar si ya fue enviado exitosamente
                if (ForwardingModel::yaFueEnviadoExitosamente($idPedido, $idRuleRow)) {
                    ForwardingModel::actualizarLog($logId, [
                        'status'        => 'cancelled',
                        'error_message' => 'Omitido en corte programado: pedido ya enviado exitosamente con anterioridad.',
                    ]);
                    $summary['skipped_already_sent']++;
                    continue;
                }

                // 7. Ejecutar envío con los datos frescos del pedido
                try {
                    $res = ForwardingService::reintentarRegla($idPedido, $idRuleRow, true, $logId);
                    if (!empty($res['success'])) {
                        if (!empty($res['skipped'])) {
                            $summary['skipped_already_sent']++;
                        } else {
                            $summary['dispatched_ok']++;
                        }
                    } else {
                        $httpStatus = (int)($res['http_status'] ?? 0);
                        $errMsg = (string)($res['message'] ?? 'Error desconocido al despachar en corte.');

                        if ($httpStatus === 429) {
                            $rateLimitedProviders[$idProv] = true;
                            $stDefer->execute([
                                ':id'  => $logId,
                                ':msg' => 'Reprogramado +2 min por límite de tasa (HTTP 429) del proveedor.',
                            ]);
                            $summary['deferred_rate_limit']++;
                        } else {
                            $summary['failed']++;
                            $summary['errors'][] = "Orden #{$ordLabel}: {$errMsg}";

                            // Error transitorio (red o 5xx): encolar reintento con backoff
                            if ($hasQueueService && ($httpStatus === 0 || $httpStatus >= 500)) {
                                LogisticsQueueService::queue('forwarding_retry', $idPedido, [
                                    'id_rule'       => $idRuleRow,
                                    'id_provider'   => $idProv,
                                    'slug'          => (string)($row['provider_slug'] ?? ''),
                                    'error_message' => mb_substr($errMsg, 0, 500, 'UTF-8'),
                                ]);
                            }
                        }
                    }
                } catch (Throwable $exRow) {
                    $errMsg = $exRow->getMessage();
                    ForwardingModel::actualizarLog($logId, [
                        'status'        => 'failed',
                        'error_message' => mb_substr($errMsg, 0, 1000, 'UTF-8'),
                    ]);
                    $summary['failed']++;
                    $summary['errors'][] = "Orden #{$ordLabel}: {$errMsg}";
                }

                // 8. Throttling entre envíos para proteger rate-limit de proveedores externos
                if ($throttleMs > 0 && $idx < ($totalRows - 1)) {
                    usleep($throttleMs * 1000);
                }
            }

            $summary['message'] = sprintf(
                'Cortes procesados: encontrados=%d, enviados=%d, fallidos=%d, omitidos_cerrados=%d, omitidos_inactivos=%d, ya_enviados=%d, a_manual=%d, pospuestos_429=%d',
                $summary['found'],
                $summary['dispatched_ok'],
                $summary['failed'],
                $summary['skipped_terminal'],
                $summary['skipped_inactive'],
                $summary['skipped_already_sent'],
                $summary['moved_to_paused'],
                $summary['deferred_rate_limit']
            );

            self::registrarHeartbeat([
                'found'         => $summary['found'],
                'dispatched_ok' => $summary['dispatched_ok'],
                'failed'        => $summary['failed'],
            ]);

            return $summary;
        } catch (Throwable $e) {
            error_log('ForwardingScheduleService::procesarCortesVencidos error: ' . $e->getMessage());
            $summary['success'] = false;
            $summary['errors'][] = $e->getMessage();
            $summary['message'] = 'Error en programador de cortes: ' . $e->getMessage();
            return $summary;
        } finally {
            if ($lockAcquired) {
                try {
                    $stRel = $db->prepare("SELECT RELEASE_LOCK(:name)");
                    $stRel->execute([':name' => self::MYSQL_LOCK_NAME]);
                } catch (Throwable $ignored) {}
            }
        }
    }
}
