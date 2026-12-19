-- =============================================================================
-- Migración 036: Envíos Programados por Horarios de Corte en Forwarding
-- Permite configurar reglas de forwarding (ej. DovExpress CR 07:30 y 15:00)
-- en modo 'scheduled', retener pedidos en estado 'scheduled' con hora exacta
-- de salida en UTC (scheduled_dispatch_at) y despacharlos automáticamente.
-- =============================================================================

-- 1. Ampliar ENUM modo_envio en forwarding_rules para soportar 'scheduled'
ALTER TABLE `forwarding_rules`
    MODIFY COLUMN `modo_envio` ENUM('auto', 'manual', 'scheduled') NOT NULL DEFAULT 'auto'
    COMMENT 'auto = inmediato, manual = retener en cola (paused), scheduled = retener hasta próximo corte programado (scheduled)';

-- 2. Agregar columna schedule_config en forwarding_rules (idempotente)
SET @exist_schedule_config := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'forwarding_rules'
      AND column_name = 'schedule_config'
);
SET @sql_schedule_config := IF(
    @exist_schedule_config > 0,
    'DO 0',
    'ALTER TABLE forwarding_rules ADD COLUMN schedule_config TEXT NULL COMMENT \'JSON configuración de horarios de corte (timezone, cutoffs, days_of_week, saturday_cutoffs, skip_terminal_states)\' AFTER modo_envio'
);
PREPARE stmt_schedule_config FROM @sql_schedule_config;
EXECUTE stmt_schedule_config;
DEALLOCATE PREPARE stmt_schedule_config;

-- 3. Ampliar ENUM status en forwarding_log para soportar 'scheduled'
ALTER TABLE `forwarding_log`
    MODIFY COLUMN `status` ENUM('success', 'failed', 'pending', 'cancelled', 'paused', 'scheduled') NOT NULL DEFAULT 'pending';

-- 4. Agregar columna scheduled_dispatch_at en forwarding_log (idempotente)
SET @exist_scheduled_dispatch_at := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'forwarding_log'
      AND column_name = 'scheduled_dispatch_at'
);
SET @sql_scheduled_dispatch_at := IF(
    @exist_scheduled_dispatch_at > 0,
    'DO 0',
    'ALTER TABLE forwarding_log ADD COLUMN scheduled_dispatch_at DATETIME NULL COMMENT \'Fecha/hora UTC exacta en que el scheduler debe despachar este log\' AFTER attempts'
);
PREPARE stmt_scheduled_dispatch_at FROM @sql_scheduled_dispatch_at;
EXECUTE stmt_scheduled_dispatch_at;
DEALLOCATE PREPARE stmt_scheduled_dispatch_at;

-- 5. Agregar índice compuesto (status, scheduled_dispatch_at) en forwarding_log (idempotente)
SET @exist_idx_scheduled := (
    SELECT COUNT(*)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'forwarding_log'
      AND index_name = 'idx_forwarding_log_scheduled'
);
SET @sql_idx_scheduled := IF(
    @exist_idx_scheduled > 0,
    'DO 0',
    'ALTER TABLE forwarding_log ADD INDEX idx_forwarding_log_scheduled (status, scheduled_dispatch_at)'
);
PREPARE stmt_idx_scheduled FROM @sql_idx_scheduled;
EXECUTE stmt_idx_scheduled;
DEALLOCATE PREPARE stmt_idx_scheduled;
