-- Migración: Control por usuario para selección y visibilidad de proveedores
-- Fecha: 2026-12-22
-- Por defecto todos los usuarios no-admin tienen el permiso desactivado (0)
-- y los administradores conservan acceso completo.

-- Columna puede_seleccionar_proveedor en usuarios (idempotente)
SET @col_sel_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'usuarios'
      AND COLUMN_NAME = 'puede_seleccionar_proveedor'
);
SET @sql_sel := IF(
    @col_sel_exists = 0,
    "ALTER TABLE `usuarios` ADD COLUMN `puede_seleccionar_proveedor` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = puede ver y seleccionar proveedores autorizados; 0 = desactivado por defecto'",
    'SELECT 1'
);
PREPARE stmt_sel FROM @sql_sel;
EXECUTE stmt_sel;
DEALLOCATE PREPARE stmt_sel;

-- Columna id_proveedor_fijo en usuarios (idempotente)
SET @col_fijo_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'usuarios'
      AND COLUMN_NAME = 'id_proveedor_fijo'
);
SET @sql_fijo := IF(
    @col_fijo_exists = 0,
    "ALTER TABLE `usuarios` ADD COLUMN `id_proveedor_fijo` INT(11) NULL DEFAULT NULL COMMENT 'Proveedor fijo oculto aplicado automaticamente cuando puede_seleccionar_proveedor = 0 (opcional)'",
    'SELECT 1'
);
PREPARE stmt_fijo FROM @sql_fijo;
EXECUTE stmt_fijo;
DEALLOCATE PREPARE stmt_fijo;

-- Tabla pivote de proveedores permitidos por usuario (idempotente)
CREATE TABLE IF NOT EXISTS `usuario_proveedores_permitidos` (
    `id_usuario` INT(11) NOT NULL,
    `id_proveedor` INT(11) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id_usuario`, `id_proveedor`),
    KEY `idx_upp_proveedor` (`id_proveedor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
