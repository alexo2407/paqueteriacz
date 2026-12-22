-- ============================================================================
-- Preconfiguración Modo A: Proveedor fijo oculto por correo (idempotente)
-- Fecha: 2026-12-22
-- Prerequisito: haber ejecutado migrations/2026_12_22_add_proveedor_selection_control.sql
--
-- Reglas:
--  1. Empareja estrictamente por email (sin depender de IDs numéricos entre entornos).
--  2. Solo aplica a clientes activos con puede_seleccionar_proveedor = 0 AND
--     id_proveedor_fijo IS NULL (no sobrescribe configuraciones manuales previas).
--  3. Everast (multi-país) queda con puede_seleccionar_proveedor = 1 y sus 3
--     proveedores autorizados en usuario_proveedores_permitidos.
--  4. Respaldo automático: cualquier otro cliente activo de producción (excluyendo
--     cuentas internas/prueba) con exactamente 1 proveedor activo en su historial
--     de pedidos recibe ese proveedor como id_proveedor_fijo.
--  5. Las cuentas de rol Proveedor no requieren cambios (ya ven solo sus pedidos).
-- ============================================================================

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

-- ── Bloque 3: Respaldo automático para clientes extra de producción con 1 solo proveedor histórico ──
UPDATE usuarios c
INNER JOIN (
    SELECT ped.id_cliente, MIN(ped.id_proveedor) AS unique_prov_id
    FROM pedidos ped
    INNER JOIN usuarios pv
        ON pv.id = ped.id_proveedor
       AND pv.activo = 1
    WHERE ped.id_cliente IS NOT NULL
      AND ped.id_proveedor IS NOT NULL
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

COMMIT;

-- ── Verificación final ──
SELECT
    c.id,
    c.nombre AS cliente,
    c.email,
    c.puede_seleccionar_proveedor AS selector_activo,
    c.id_proveedor_fijo,
    pf.nombre AS proveedor_fijo,
    GROUP_CONCAT(DISTINCT pp.nombre ORDER BY pp.nombre SEPARATOR ' | ') AS proveedores_permitidos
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
ORDER BY c.puede_seleccionar_proveedor DESC, (c.id_proveedor_fijo IS NULL) ASC, c.nombre ASC;
