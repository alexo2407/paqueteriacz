-- =============================================================================
-- Migración: Soporte para Compensación / Traspaso entre SKUs (Homologación)
-- Archivo:   database/migrations/038_add_stock_compensacion_sku.sql
--
-- Objetivo:
--   Agregar trazabilidad de grupo, documento textual de referencia y alcance
--   a la tabla `stock`, además de ampliar de forma segura los ENUM existentes
--   (`tipo_movimiento` y `referencia_tipo`) para admitir `'compensacion_sku'`
--   sin eliminar ni alterar valores históricos.
--
-- Idempotente y compatible con MySQL 5.7/8.x y MariaDB.
-- =============================================================================

-- 1. Columna `transfer_group_uuid` en `stock`
SET @exist_col_tgu := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'transfer_group_uuid'
);
SET @sql_col_tgu := IF(
    @exist_col_tgu > 0,
    'DO 0',
    'ALTER TABLE `stock` ADD COLUMN `transfer_group_uuid` VARCHAR(64) NULL DEFAULT NULL COMMENT \'UUID de grupo que vincula piernas de compensación entre SKUs\''
);
PREPARE stmt_col_tgu FROM @sql_col_tgu;
EXECUTE stmt_col_tgu;
DEALLOCATE PREPARE stmt_col_tgu;

-- 1b. Índice `idx_stock_transfer_group_uuid` en `stock`
SET @exist_idx_tgu := (
    SELECT COUNT(*)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND index_name = 'idx_stock_transfer_group_uuid'
);
SET @sql_idx_tgu := IF(
    @exist_idx_tgu > 0,
    'DO 0',
    'ALTER TABLE `stock` ADD INDEX `idx_stock_transfer_group_uuid` (`transfer_group_uuid`)'
);
PREPARE stmt_idx_tgu FROM @sql_idx_tgu;
EXECUTE stmt_idx_tgu;
DEALLOCATE PREPARE stmt_idx_tgu;

-- 2. Columna `referencia_documento` en `stock`
SET @exist_col_refdoc := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'referencia_documento'
);
SET @sql_col_refdoc := IF(
    @exist_col_refdoc > 0,
    'DO 0',
    'ALTER TABLE `stock` ADD COLUMN `referencia_documento` VARCHAR(100) NULL DEFAULT NULL COMMENT \'Código/número textual del documento de referencia (ej. Acta LogisPro)\''
);
PREPARE stmt_col_refdoc FROM @sql_col_refdoc;
EXECUTE stmt_col_refdoc;
DEALLOCATE PREPARE stmt_col_refdoc;

-- 3. Columna `alcance_compensacion` en `stock`
SET @exist_col_alcance := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'alcance_compensacion'
);
SET @sql_col_alcance := IF(
    @exist_col_alcance > 0,
    'DO 0',
    'ALTER TABLE `stock` ADD COLUMN `alcance_compensacion` VARCHAR(40) NULL DEFAULT NULL COMMENT \'Alcance compensación SKU: stock_directo | reasignacion_proceso\''
);
PREPARE stmt_col_alcance FROM @sql_col_alcance;
EXECUTE stmt_col_alcance;
DEALLOCATE PREPARE stmt_col_alcance;

-- 4. Ampliar ENUM `stock.tipo_movimiento` con `'compensacion_sku'` (si es ENUM y no lo contiene)
SET @tm_type := (
    SELECT COLUMN_TYPE
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'tipo_movimiento'
    LIMIT 1
);
SET @tm_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'tipo_movimiento'
    LIMIT 1
);
SET @tm_default := (
    SELECT COLUMN_DEFAULT
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'tipo_movimiento'
    LIMIT 1
);
SET @tm_null_sql := IF(@tm_nullable = 'NO', 'NOT NULL', 'NULL');
SET @tm_def_sql := IF(
    @tm_default IS NULL,
    IF(@tm_nullable = 'YES', 'DEFAULT NULL', ''),
    CONCAT('DEFAULT ', QUOTE(@tm_default))
);
SET @sql_mod_tm := IF(
    @tm_type IS NOT NULL
    AND LOWER(@tm_type) LIKE 'enum(%'
    AND LOWER(@tm_type) NOT LIKE '%''compensacion_sku''%',
    CONCAT(
        'ALTER TABLE `stock` MODIFY COLUMN `tipo_movimiento` ',
        LEFT(@tm_type, CHAR_LENGTH(@tm_type) - 1),
        ',\'compensacion_sku\') ',
        @tm_null_sql,
        IF(@tm_def_sql <> '', CONCAT(' ', @tm_def_sql), '')
    ),
    'DO 0'
);
PREPARE stmt_mod_tm FROM @sql_mod_tm;
EXECUTE stmt_mod_tm;
DEALLOCATE PREPARE stmt_mod_tm;

-- 5. Ampliar ENUM `stock.referencia_tipo` con `'compensacion_sku'` (si es ENUM y no lo contiene)
SET @rt_type := (
    SELECT COLUMN_TYPE
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'referencia_tipo'
    LIMIT 1
);
SET @rt_nullable := (
    SELECT IS_NULLABLE
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'referencia_tipo'
    LIMIT 1
);
SET @rt_default := (
    SELECT COLUMN_DEFAULT
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'stock'
      AND column_name = 'referencia_tipo'
    LIMIT 1
);
SET @rt_null_sql := IF(@rt_nullable = 'NO', 'NOT NULL', 'NULL');
SET @rt_def_sql := IF(
    @rt_default IS NULL,
    IF(@rt_nullable = 'YES', 'DEFAULT NULL', ''),
    CONCAT('DEFAULT ', QUOTE(@rt_default))
);
SET @sql_mod_rt := IF(
    @rt_type IS NOT NULL
    AND LOWER(@rt_type) LIKE 'enum(%'
    AND LOWER(@rt_type) NOT LIKE '%''compensacion_sku''%',
    CONCAT(
        'ALTER TABLE `stock` MODIFY COLUMN `referencia_tipo` ',
        LEFT(@rt_type, CHAR_LENGTH(@rt_type) - 1),
        ',\'compensacion_sku\') ',
        @rt_null_sql,
        IF(@rt_def_sql <> '', CONCAT(' ', @rt_def_sql), '')
    ),
    'DO 0'
);
PREPARE stmt_mod_rt FROM @sql_mod_rt;
EXECUTE stmt_mod_rt;
DEALLOCATE PREPARE stmt_mod_rt;
