-- =============================================================================
-- Migración 030: Modo Manual/Pausa en Reglas de Forwarding y Estado 'paused' en Logs
-- Permite retener pedidos en cola (status = 'paused') y redirigirlos manualmente
-- o en caliente a otro courier preconfigurado sin que el cliente lo perciba.
-- =============================================================================

-- 1. Agregar columna modo_envio ('auto' | 'manual') a forwarding_rules
SET @exist_modo_envio := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'forwarding_rules'
      AND column_name = 'modo_envio'
);
SET @sql_modo_envio := IF(
    @exist_modo_envio > 0,
    'DO 0',
    'ALTER TABLE forwarding_rules ADD COLUMN modo_envio ENUM(\'auto\', \'manual\') NOT NULL DEFAULT \'auto\' COMMENT \'auto = despacho inmediato, manual = retener en cola (paused) para decisión manual\' AFTER activo'
);
PREPARE stmt_modo_envio FROM @sql_modo_envio;
EXECUTE stmt_modo_envio;
DEALLOCATE PREPARE stmt_modo_envio;

-- 2. Ampliar ENUM status en forwarding_log para soportar 'paused' (En Pausa / En Cola)
ALTER TABLE `forwarding_log`
    MODIFY COLUMN `status` ENUM('success', 'failed', 'pending', 'cancelled', 'paused') NOT NULL DEFAULT 'pending',
    MODIFY COLUMN `id_rule` INT(11) NOT NULL DEFAULT 0 COMMENT 'FK -> forwarding_rules.id (0 si fue redirigido manualmente sin regla previa)';
