-- ============================================================================
-- Preconfiguración Modo A: Proveedor fijo oculto (autocontenido e idempotente)
-- Fecha: 2026-12-22
--
-- Seguro para ejecutarse directamente en producción incluso si no se ejecutó
-- antes 2026_12_22_add_proveedor_selection_control.sql:
--  0. Schema guard idempotente: crea columnas/tabla si faltan.
--  1. Bloque 1: 32 emparejamientos explícitos 1-a-1 por email (sin depender de IDs).
--  2. Bloque 2: Everast (multi-país) → selector activo con sus 3 proveedores.
--  3. Bloque 3: Respaldo por historial real de pedidos (1 solo proveedor activo).
--  4. Bloque 4: Respaldo por nombre normalizado único para clientes/proveedores
--     nuevos de producción que aún no tienen pedidos (0 falsos positivos).
--  5. No sobrescribe configuraciones manuales previas (solo actúa donde
--     puede_seleccionar_proveedor = 0 AND id_proveedor_fijo IS NULL).
--  6. Las cuentas con rol Proveedor no requieren cambios (ya ven solo sus pedidos).
--  7. Al final muestra un resumen ejecutivo y un listado ordenado con los
--     pendientes por revisar PRIMERO.
-- ============================================================================

-- ── Bloque 0: Schema guard idempotente (compatible MySQL 5.7/8.0 y MariaDB) ──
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

CREATE TABLE IF NOT EXISTS `usuario_proveedores_permitidos` (
    `id_usuario` INT(11) NOT NULL,
    `id_proveedor` INT(11) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id_usuario`, `id_proveedor`),
    KEY `idx_upp_proveedor` (`id_proveedor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;

-- ── Bloque 1: 32 emparejamientos explícitos 1-a-1 (Cliente → Proveedor fijo oculto) ──
UPDATE usuarios c
INNER JOIN (
    SELECT '2wtradecolombia@rutaexlatam.com'    AS cliente_email, 'proovedorrutaex2wtradecol@rutaexlatam.com'     AS proveedor_email
    UNION ALL SELECT 'econglobaluruguay@rutaexlatam.com',   'proveedorrutaexteconglobaluyu@rutaexlatam.com'
    UNION ALL SELECT 'boxfulnicaragua@rutaexlatam.com',     'proovedorrutaexboxfulnic@rutaexlatam.com'
    UNION ALL SELECT 'dropicostarica@rutaexlatam.com',      'proovedorrutaexdropicr@rutaexlatam.com'
    UNION ALL SELECT 'econglobalguatemala@rutaexlatam.com', 'proveedorrutaexteconglobalguat@rutaexlatam.com'
    UNION ALL SELECT 'euphomexrumexico@rutaexlatam.com',    'proovedorrutaexeuphomexrumx@rutaexlatam.com'
    UNION ALL SELECT 'logisproargentina@rutaexlatam.com',   'proovedorrutaexlogisproarg@rutaexlatam.com'
    UNION ALL SELECT 'logisprocolombia@rutaexlatam.com',    'proovedorrutaexlogisprocol@rutaexlatam.com'
    UNION ALL SELECT 'logisprocostarica@rutaexlatam.com',   'proovedorrutaexlogisprocr@rutaexlatam.com'
    UNION ALL SELECT 'logisproguatemala@rutaexlatam.com',   'proovedorrutaexlogisproguat@rutaexlatam.com'
    UNION ALL SELECT 'logisprohonduras@rutaexlatam.com',    'proovedorrutaexlogisprohn@rutaexlatam.com'
    UNION ALL SELECT 'logispromexico@rutaexlatam.com',      'proovedorrutaexlogispromx@rutaexlatam.com'
    UNION ALL SELECT 'logispronicaragua@rutaexlatam.com',   'proovedorrutaexlogisnic@rutaexlatam.com'
    UNION ALL SELECT 'logispropanama@rutaexlatam.com',      'proovedorrutaexlogispropan@rutaexlatam.com'
    UNION ALL SELECT 'monadlead@rutaexlatam.com',           'proovedorrutaexmonadlead@rutaexlatam.com'
    UNION ALL SELECT 'naturecodepanama@rutaexlatam.com',    'proveedorrutaexteconglobalpan@rutaexlatam.com'
    UNION ALL SELECT 'nicolelsalvador2025@gmail.com',       'proovedorrutaexyallegosv@rutaexlatam.com'
    UNION ALL SELECT 'nutratrade@rutaexlatam.com',          'proovedorrutaexlnutraguat@rutaexlatam.com'
    UNION ALL SELECT 'nutratrademoovincr@rutaexlatam.com',  'proovedorrutaexlnutramoovincr@rutaexlatam.com'
    UNION ALL SELECT 'nutratradepuloxcr@rutaexlatam.com',   'proovedorrutaexlnutrapuloxcr@rutaexlatam.com'
    UNION ALL SELECT 'nuvocostarica@rutaexlatam.com',       'proovedorrutaexnuvocr@rutaexlatam.com'
    UNION ALL SELECT 'nuvonicaragua@rutaexlatam.com',       'proovedorrutaexnuvonic@rutaexlatam.com'
    UNION ALL SELECT 'pulox@rutaexlatam.com',               'proovedorrutaexpuloxcostarica@rutaexlatam.com'
    UNION ALL SELECT 'verdestreetecuador@rutaexlatam.com',  'proovedorrutaexverdestreetecua@rutaexlatam.com'
    UNION ALL SELECT 'verdestreetnica@rutaexlatam.com',     'proovedorrutaexverdestreetnic@rutaexlatam.com'
    UNION ALL SELECT 'verdestreetpanama@rutaexlatam.com',   'proovedorrutaexverdestreetpan@rutaexlatam.com'
    UNION ALL SELECT 'verdestreetvenezuela@rutaexlatam.com','proovedorrutaexverdestreetven@rutaexlatam.com'
    UNION ALL SELECT 'yallegocolombia@rutaexlatam.com',     'proovedorrutaexyallegocol@rutaexlatam.com'
    UNION ALL SELECT 'yallegocostarica@rutaexlatam.com',    'proovedorrutaexyallegocr@rutaexlatam.com'
    UNION ALL SELECT 'yallegoelsalvador@rutaexlatam.com',   'proovedorrutaexyallegosv@rutaexlatam.com'
    UNION ALL SELECT 'yallegoguatemala@rutaexlatam.com',    'proovedorrutaexyallegoguat@rutaexlatam.com'
    UNION ALL SELECT 'yallegomexico@rutaexlatam.com',       'proovedorrutaexyallegomx@rutaexlatam.com'
) map
    ON LOWER(c.email) = LOWER(map.cliente_email)
INNER JOIN usuarios p
    ON LOWER(p.email) = LOWER(map.proveedor_email)
   AND p.activo = 1
   AND p.id <> c.id
SET c.id_proveedor_fijo = p.id
WHERE c.activo = 1
  AND c.puede_seleccionar_proveedor = 0
  AND c.id_proveedor_fijo IS NULL
  AND EXISTS (
      SELECT 1
      FROM usuarios_roles urc
      INNER JOIN roles rc ON rc.id = urc.id_rol
      WHERE urc.id_usuario = c.id
        AND rc.nombre_rol IN ('Cliente', 'Cliente CRM')
  )
  AND EXISTS (
      SELECT 1
      FROM usuarios_roles urp
      INNER JOIN roles rp ON rp.id = urp.id_rol
      WHERE urp.id_usuario = p.id
        AND rp.nombre_rol IN ('Proveedor', 'Proveedor CRM', 'Proveedor Mensajeria', 'Proveedor Mensajería')
  );

-- ── Bloque 2: Everast (multi-país) → selector habilitado acotado a sus 3 proveedores ──
INSERT IGNORE INTO usuario_proveedores_permitidos (id_usuario, id_proveedor)
SELECT c.id, p.id
FROM usuarios c
INNER JOIN usuarios p
    ON LOWER(p.email) IN (
        'proveedorrutaexteverastcost@rutaexlatam.com',
        'proveedorrutaexteverastguat@rutaexlatam.com',
        'proveedorrutaexteverastpan@rutaexlatam.com'
    )
   AND p.activo = 1
   AND p.id <> c.id
WHERE LOWER(c.email) = 'everast@rutaexlatam.com'
  AND c.activo = 1
  AND EXISTS (
      SELECT 1
      FROM usuarios_roles urc
      INNER JOIN roles rc ON rc.id = urc.id_rol
      WHERE urc.id_usuario = c.id
        AND rc.nombre_rol IN ('Cliente', 'Cliente CRM')
  )
  AND EXISTS (
      SELECT 1
      FROM usuarios_roles urp
      INNER JOIN roles rp ON rp.id = urp.id_rol
      WHERE urp.id_usuario = p.id
        AND rp.nombre_rol IN ('Proveedor', 'Proveedor CRM', 'Proveedor Mensajeria', 'Proveedor Mensajería')
  );

UPDATE usuarios c
SET c.puede_seleccionar_proveedor = 1,
    c.id_proveedor_fijo = NULL
WHERE LOWER(c.email) = 'everast@rutaexlatam.com'
  AND c.activo = 1
  AND EXISTS (
      SELECT 1
      FROM usuario_proveedores_permitidos upp
      WHERE upp.id_usuario = c.id
  );

-- ── Bloque 3: Respaldo por historial real (clientes extra con exactamente 1 proveedor activo) ──
UPDATE usuarios c
INNER JOIN (
    SELECT ped.id_cliente, MIN(ped.id_proveedor) AS unique_prov_id
    FROM pedidos ped
    INNER JOIN usuarios pv
        ON pv.id = ped.id_proveedor
       AND pv.activo = 1
    WHERE ped.id_cliente IS NOT NULL
      AND ped.id_proveedor IS NOT NULL
      AND ped.id_proveedor <> ped.id_cliente
      AND EXISTS (
          SELECT 1
          FROM usuarios_roles urp
          INNER JOIN roles rp ON rp.id = urp.id_rol
          WHERE urp.id_usuario = pv.id
            AND rp.nombre_rol IN ('Proveedor', 'Proveedor CRM', 'Proveedor Mensajeria', 'Proveedor Mensajería')
      )
    GROUP BY ped.id_cliente
    HAVING COUNT(DISTINCT ped.id_proveedor) = 1
) hist
    ON hist.id_cliente = c.id
SET c.id_proveedor_fijo = hist.unique_prov_id
WHERE c.activo = 1
  AND c.puede_seleccionar_proveedor = 0
  AND c.id_proveedor_fijo IS NULL
  AND LOWER(c.email) NOT IN (
      'alexo2407@gmail.com',
      'novads@cruzvalle.website',
      'cliente@rutaexlatam.com',
      'testcliente@rutaexlatam.com',
      'everast@rutaexlatam.com'
  )
  AND EXISTS (
      SELECT 1
      FROM usuarios_roles urc
      INNER JOIN roles rc ON rc.id = urc.id_rol
      WHERE urc.id_usuario = c.id
        AND rc.nombre_rol IN ('Cliente', 'Cliente CRM')
  );

-- ── Bloque 4: Respaldo por nombre normalizado único (clientes/proveedores nuevos sin pedidos) ──
-- Normaliza minúsculas, acentos, prefijos comunes (proveedor/proovedor/rutaext/rutaex/ruteaex/" de ")
-- y separadores (espacios, guiones, puntos). Solo asigna si existe EXACTAMENTE 1 coincidencia única.
UPDATE usuarios c
INNER JOIN (
    SELECT
        cli.id AS id_cliente,
        MIN(prv.id) AS id_proveedor_unico
    FROM (
        SELECT
            u.id,
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                    LOWER(u.nombre),
                    'á', 'a'), 'é', 'e'), 'í', 'i'), 'ó', 'o'), 'ú', 'u'), 'ü', 'u'), 'ñ', 'n'),
                'proveedor', ''), 'proovedor', ''), 'rutaext', ''), 'rutaex', ''), 'ruteaex', ''),
                ' de ', ''), ' ', ''), '-', ''), '_', ''), '.', ''), ',', '') AS norm_nombre
        FROM usuarios u
        WHERE u.activo = 1
          AND u.puede_seleccionar_proveedor = 0
          AND u.id_proveedor_fijo IS NULL
          AND LOWER(u.email) NOT IN (
              'alexo2407@gmail.com',
              'novads@cruzvalle.website',
              'cliente@rutaexlatam.com',
              'testcliente@rutaexlatam.com',
              'everast@rutaexlatam.com'
          )
          AND EXISTS (
              SELECT 1
              FROM usuarios_roles urc
              INNER JOIN roles rc ON rc.id = urc.id_rol
              WHERE urc.id_usuario = u.id
                AND rc.nombre_rol IN ('Cliente', 'Cliente CRM')
          )
    ) cli
    INNER JOIN (
        SELECT
            u.id,
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                    LOWER(u.nombre),
                    'á', 'a'), 'é', 'e'), 'í', 'i'), 'ó', 'o'), 'ú', 'u'), 'ü', 'u'), 'ñ', 'n'),
                'proveedor', ''), 'proovedor', ''), 'rutaext', ''), 'rutaex', ''), 'ruteaex', ''),
                ' de ', ''), ' ', ''), '-', ''), '_', ''), '.', ''), ',', '') AS norm_nombre
        FROM usuarios u
        WHERE u.activo = 1
          AND EXISTS (
              SELECT 1
              FROM usuarios_roles urp
              INNER JOIN roles rp ON rp.id = urp.id_rol
              WHERE urp.id_usuario = u.id
                AND rp.nombre_rol IN ('Proveedor', 'Proveedor CRM', 'Proveedor Mensajeria', 'Proveedor Mensajería')
          )
    ) prv
        ON prv.norm_nombre = cli.norm_nombre
       AND prv.id <> cli.id
    WHERE CHAR_LENGTH(cli.norm_nombre) >= 5
    GROUP BY cli.id
    HAVING COUNT(DISTINCT prv.id) = 1
) matched
    ON matched.id_cliente = c.id
SET c.id_proveedor_fijo = matched.id_proveedor_unico
WHERE c.activo = 1
  AND c.puede_seleccionar_proveedor = 0
  AND c.id_proveedor_fijo IS NULL;

COMMIT;

-- ── Auditoría A: Resumen ejecutivo ──
SELECT
    COUNT(*) AS total_clientes_activos,
    SUM(CASE WHEN c.puede_seleccionar_proveedor = 0 AND c.id_proveedor_fijo IS NOT NULL THEN 1 ELSE 0 END) AS ok_proveedor_fijo,
    SUM(CASE WHEN c.puede_seleccionar_proveedor = 1 AND EXISTS (SELECT 1 FROM usuario_proveedores_permitidos upp WHERE upp.id_usuario = c.id) THEN 1 ELSE 0 END) AS ok_selector_acotado,
    SUM(CASE WHEN (c.puede_seleccionar_proveedor = 0 AND c.id_proveedor_fijo IS NULL)
              OR (c.puede_seleccionar_proveedor = 1 AND NOT EXISTS (SELECT 1 FROM usuario_proveedores_permitidos upp WHERE upp.id_usuario = c.id))
             THEN 1 ELSE 0 END) AS pendientes_revisar
FROM usuarios c
INNER JOIN usuarios_roles ur
    ON ur.id_usuario = c.id
   AND ur.id_rol = 4
WHERE c.activo = 1;

-- ── Auditoría B: Detalle (pendientes por revisar PRIMERO) ──
SELECT
    CASE
        WHEN c.puede_seleccionar_proveedor = 1 AND COUNT(DISTINCT upp.id_proveedor) > 0 THEN 'OK - SELECTOR ACOTADO'
        WHEN c.puede_seleccionar_proveedor = 0 AND c.id_proveedor_fijo IS NOT NULL THEN 'OK - PROVEEDOR FIJO'
        ELSE 'REVISAR - SIN PROVEEDOR'
    END AS estado,
    c.id,
    c.nombre AS cliente,
    c.email,
    c.puede_seleccionar_proveedor AS selector_activo,
    c.id_proveedor_fijo,
    pf.nombre AS proveedor_fijo,
    GROUP_CONCAT(DISTINCT pp.nombre ORDER BY pp.nombre SEPARATOR ' | ') AS proveedores_permitidos,
    (
        SELECT GROUP_CONCAT(DISTINCT CONCAT(hp.id, ':', hp.nombre) ORDER BY hp.id SEPARATOR ' | ')
        FROM pedidos hped
        INNER JOIN usuarios hp ON hp.id = hped.id_proveedor
        WHERE hped.id_cliente = c.id
          AND hped.id_proveedor IS NOT NULL
    ) AS proveedores_en_historial
FROM usuarios c
INNER JOIN usuarios_roles ur
    ON ur.id_usuario = c.id
   AND ur.id_rol = 4
LEFT JOIN usuarios pf
    ON pf.id = c.id_proveedor_fijo
LEFT JOIN usuario_proveedores_permitidos upp
    ON upp.id_usuario = c.id
LEFT JOIN usuarios pp
    ON pp.id = upp.id_proveedor
WHERE c.activo = 1
GROUP BY c.id, c.nombre, c.email, c.puede_seleccionar_proveedor, c.id_proveedor_fijo, pf.nombre
ORDER BY
    CASE
        WHEN c.puede_seleccionar_proveedor = 1 AND COUNT(DISTINCT upp.id_proveedor) > 0 THEN 2
        WHEN c.puede_seleccionar_proveedor = 0 AND c.id_proveedor_fijo IS NOT NULL THEN 3
        ELSE 1
    END ASC,
    c.nombre ASC;
