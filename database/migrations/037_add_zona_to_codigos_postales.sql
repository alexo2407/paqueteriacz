-- =============================================================================
-- Migración: Preparar columna `zona` en catálogo `codigos_postales`
-- Archivo:   database/migrations/037_add_zona_to_codigos_postales.sql
--
-- Objetivo:
--   Dejar listo el campo estructurado para migrar gradualmente del parseo de
--   texto (`comentario`/`direccion`) a un mapeo determinista por código postal
--   (ej. CRxxxxx -> 'GAM' | 'Rural'), sin bloquear el despliegue actual.
--
-- Equivalencia territorial para Costa Rica (id_pais = 2):
--   - departamentos = Provincia
--   - municipios    = Cantón
--   - barrios       = Distrito
--   - codigos_postales.zona = Clasificación logística operativa ('GAM', 'Rural')
-- =============================================================================

-- 1. Agregar columna `zona` en `codigos_postales` (idempotente, compatible con MySQL 5.7/8.x y MariaDB)
SET @exist_zona_col := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'codigos_postales'
      AND column_name = 'zona'
);
SET @sql_zona_col := IF(
    @exist_zona_col > 0,
    'DO 0',
    'ALTER TABLE `codigos_postales` ADD COLUMN `zona` VARCHAR(30) NULL DEFAULT NULL COMMENT \'Zona logística operativa (ej. GAM, Rural en Costa Rica)\' AFTER `nombre_localidad`'
);
PREPARE stmt_zona_col FROM @sql_zona_col;
EXECUTE stmt_zona_col;
DEALLOCATE PREPARE stmt_zona_col;

-- 2. Agregar índice `idx_cp_zona` en `codigos_postales` (idempotente, compatible con MySQL 5.7/8.x y MariaDB)
SET @exist_idx_cp_zona := (
    SELECT COUNT(*)
    FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'codigos_postales'
      AND index_name = 'idx_cp_zona'
);
SET @sql_idx_cp_zona := IF(
    @exist_idx_cp_zona > 0,
    'DO 0',
    'ALTER TABLE `codigos_postales` ADD INDEX `idx_cp_zona` (`zona`)'
);
PREPARE stmt_idx_cp_zona FROM @sql_idx_cp_zona;
EXECUTE stmt_idx_cp_zona;
DEALLOCATE PREPARE stmt_idx_cp_zona;
