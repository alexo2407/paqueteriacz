-- =============================================================================
-- Migración 035: Campo `mostrar_informes` en tabla `usuarios`
-- Permite configurar desde el Admin qué usuarios tipo Cliente (rol ID 4)
-- pueden ver el menú y los informes analíticos de pedidos (estatus, región,
-- producto y tendencia semanal). Por defecto 0 (desactivado).
-- =============================================================================

SET @exist_col := (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'usuarios'
      AND column_name = 'mostrar_informes'
);

SET @sqlstmt := IF(
    @exist_col > 0,
    'DO 0',
    'ALTER TABLE usuarios ADD COLUMN mostrar_informes TINYINT(1) NOT NULL DEFAULT 0 COMMENT \'1 = usuario tipo Cliente puede ver el menú y los informes analíticos; 0 = oculto por defecto\''
);

PREPARE stmt FROM @sqlstmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
