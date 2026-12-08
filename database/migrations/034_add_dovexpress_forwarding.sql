-- =============================================================================
-- Migración 034: Integración de Proveedor DovExpress Costa Rica (API REST v1)
-- =============================================================================
-- Documentación oficial: https://docs.dovexpresscr.com/openapi.yaml
-- Incluye:
-- 1. Registro inicial del proveedor DovExpress Costa Rica (inactivo hasta configurar api-key).
--    URL Producción:     https://api.dovexpresscr.com
--    Validación/Estados: GET  /api/statuses
--    Creación de guías:  POST /api/orders/create (devuelve 200 OK)
--    Modalidad default:  Legacy (use_pricing_matrix = 0, menos restrictiva)
-- 2. Plantilla inicial configurable de campos y mapeos (forwarding_api_fields / forwarding_api_mappings).
-- 3. Homologación oficial de los 45 códigos DOV activos (5001..5047, excl. 5034 y 5039).
-- =============================================================================

SET NAMES utf8mb4;

-- 1. Insertar proveedor DovExpress Costa Rica (si no existe)
-- Nota: No se almacenan credenciales reales en el repositorio; configurar api-key desde Forwarding -> Proveedores.
INSERT INTO forwarding_providers
    (nombre, slug, base_url, auth_endpoint, order_endpoint, auth_method, credentials, default_config, activo)
SELECT
    'DovExpress Costa Rica',
    'dovexpress',
    'https://api.dovexpresscr.com',
    '/api/statuses',
    '/api/orders/create',
    'api_key',
    '{"userName":"","password":"","api_key":"","webhook_secret":""}',
    '{"enable_cod":1,"use_pricing_matrix":0,"payer":"SENDER","default_country":"CR","default_postal_code":"","default_weight_kg":0.5,"default_length_cm":20,"default_width_cm":15,"default_height_cm":10,"send_expected_pickup_date":0,"replicate_pod_locally":1}',
    0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM forwarding_providers WHERE slug = 'dovexpress'
);

SET @dovexpress_id = (SELECT id FROM forwarding_providers WHERE slug = 'dovexpress' ORDER BY id ASC LIMIT 1);

-- 2. Plantilla inicial de campos y mapeos (POST /api/orders/create)
INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'reference_id', 'Referencia única del pedido (reference_id)', 'string', 0, NULL, 10
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'reference_id');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'numero_orden', 'preserve_string'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'reference_id'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'contactDetails.contactName', 'Destinatario → Nombre (contactName)', 'string', 1, NULL, 20
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'contactDetails.contactName');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'destinatario', NULL
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'contactDetails.contactName'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'contactDetails.contactPhone', 'Destinatario → Teléfono (contactPhone)', 'string', 0, NULL, 30
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'contactDetails.contactPhone');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'telefono', 'Opcional si existe'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'contactDetails.contactPhone'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.address', 'Dirección de entrega (addressDetails.address)', 'string', 1, NULL, 40
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.address');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'direccion', 'limit:2000'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.address'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.postalCode', 'Código Postal Costa Rica (addressDetails.postalCode)', 'string', 1, NULL, 50
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.postalCode');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'codigo_postal|postalCode', 'preserve_leading_zeros'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.postalCode'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.state', 'Provincia CR (addressDetails.state)', 'string', 0, NULL, 60
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.state');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'departamento|departmentName', 'Prioridad: departamento -> departmentName'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.state'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.region', 'Cantón CR (addressDetails.region)', 'string', 0, NULL, 70
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.region');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'municipio_nombre|municipalitiesName', 'Prioridad: municipio_nombre -> municipalitiesName'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.region'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.city', 'Distrito / Barrio (addressDetails.city)', 'string', 0, NULL, 80
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.city');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'barrio_nombre|Location', 'Opcional si existe'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.city'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.country', 'País destino ISO-2 (addressDetails.country)', 'string', 0, 'CR', 90
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.country');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'pais_codigo_iso|pais_nombre|_config_default_country', 'Prioridad: ISO país -> Nombre país -> País config'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.country'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.lat', 'Latitud GPS (addressDetails.lat)', 'float', 0, NULL, 100
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.lat');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'lat', 'Opcional si existe'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.lat'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.lng', 'Longitud GPS (addressDetails.lng)', 'float', 0, NULL, 110
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.lng');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'lng', 'Opcional si existe'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.lng'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'addressDetails.notes', 'Notas de entrega (addressDetails.notes)', 'string', 0, NULL, 120
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.notes');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'comentario', 'Opcional si existe'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'addressDetails.notes'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'packageDetails.products[].product', 'Productos → Nombre/SKU (products[].product)', 'string', 0, NULL, 130
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'packageDetails.products[].product');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'productos[].producto_nombre', NULL
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'packageDetails.products[].product'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'packageDetails.products[].name', 'Productos → Nombre alt. (products[].name)', 'string', 0, NULL, 140
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'packageDetails.products[].name');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'productos[].producto_nombre', NULL
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'packageDetails.products[].name'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'packageDetails.products[].quantity', 'Productos → Cantidad neta (products[].quantity)', 'int', 0, NULL, 150
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'packageDetails.products[].quantity');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'productos[].cantidad_neta', 'to_int'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'packageDetails.products[].quantity'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'cod', 'Monto contra entrega COD (cod)', 'float', 0, NULL, 160
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'cod');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'precio_total_local', 'to_float'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'cod'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @dovexpress_id, 'notes', 'Notas de orden (notes)', 'string', 0, NULL, 170
WHERE @dovexpress_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'notes');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_referencia_extendida', 'Location + betweenStreets + zona'
FROM forwarding_api_fields WHERE id_provider = @dovexpress_id AND field_path = 'notes'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

-- 3. Homologación oficial de los 45 estados DOV activos en forwarding_status_mapping
--    (5034 y 5039 están retirados oficialmente por DovExpress)
--    Nota: En MySQL UNIQUE(provider_slug, codigo_externo, razon_codigo) permite múltiples NULL;
--    se usa NOT EXISTS (... AND razon_codigo IS NULL) para idempotencia real en re-ejecuciones.
INSERT INTO forwarding_status_mapping
    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
SELECT
    'dovexpress',
    v.codigo_externo,
    NULL,
    v.descripcion_externa,
    v.id_estado_interno,
    1,
    1
FROM (
    SELECT '5001' AS codigo_externo, '2nd Attempt Consignee Not Available — 2do Intento Destinatario No Disponible' AS descripcion_externa, 6  AS id_estado_interno
    UNION ALL SELECT '5002', '2nd attempt Incorrect Adress — 2do Intento Dirección Incorrecta',              8
    UNION ALL SELECT '5003', '2nd Attempt Refused by Consignee — 2do Intento Rehusado por Destinatario',     9
    UNION ALL SELECT '5004', '2nd Attempt Unknown Consignee — 2do Intento Destinatario Desconocido',         8
    UNION ALL SELECT '5005', 'Absent — Ausente',                                                             6
    UNION ALL SELECT '5006', 'Accepted — Aceptado',                                                          2
    UNION ALL SELECT '5007', 'Already Received the Package — Ya Recibió el Paquete',                         16
    UNION ALL SELECT '5008', 'Assigned to Distributor — Asignado a Distribuidor',                            13
    UNION ALL SELECT '5009', 'Assigned to Driver — Asignado a Conductor',                                    2
    UNION ALL SELECT '5010', 'Bought Other Product — Compró Otro Producto',                                  9
    UNION ALL SELECT '5011', 'Call Center Time — Tiempo Call Center',                                        16
    UNION ALL SELECT '5012', 'Cannot Locate — No se Localiza',                                               8
    UNION ALL SELECT '5013', 'Cargo Received — Carga Recibida',                                              12
    UNION ALL SELECT '5014', 'Created — Creado',                                                             11
    UNION ALL SELECT '5015', 'Delivered — Entregado (Final + Foto POD)',                                     3
    UNION ALL SELECT '5016', 'Did Not Request Anything — No Ha Solicitado Nada',                             9
    UNION ALL SELECT '5017', 'Does Not Want It — No lo Quiere',                                              9
    UNION ALL SELECT '5018', 'Duplicate Package — Paquete Repetido (Foto POD)',                              16
    UNION ALL SELECT '5019', 'First Attempt — Primer Intento',                                               4
    UNION ALL SELECT '5020', 'First attempt Consignee Moved — 1er Intento Cambió Domicilio',                 8
    UNION ALL SELECT '5021', 'First attempt Consignee Not Available — 1er Intento Destinatario No Disponible', 6
    UNION ALL SELECT '5022', 'First attempt Inaccessible Delivery Zone — 1er Intento Fuera de Cobertura',    16
    UNION ALL SELECT '5023', 'First attempt Incorrect Adress — 1er Intento Dirección Errónea',               8
    UNION ALL SELECT '5024', 'First attempt Refused by Consignee — 1er Intento Rehusado por Destinatario',   9
    UNION ALL SELECT '5025', 'First attempt Unknown Consignee — 1er Intento Destinatario Desconocido',       8
    UNION ALL SELECT '5026', 'Hospitalized — Hospitalizado',                                                 16
    UNION ALL SELECT '5027', 'Incorrect Phone — Teléfono Incorrecto',                                        16
    UNION ALL SELECT '5028', 'In Transit — En Tránsito',                                                     2
    UNION ALL SELECT '5029', 'No Money — Sin Dinero',                                                        10
    UNION ALL SELECT '5030', 'Other Promotion — Otra Promoción',                                             9
    UNION ALL SELECT '5031', 'Out of Coverage — Fuera de Cobertura',                                         16
    UNION ALL SELECT '5032', 'Out of the country — Fuera del País',                                          6
    UNION ALL SELECT '5033', 'Package in Warehouse — Paquete en Bodega',                                     1
    UNION ALL SELECT '5035', 'Received by Distributor — Recibido por Distribuidor',                          13
    UNION ALL SELECT '5036', 'Rejected — Rechazado',                                                         9
    UNION ALL SELECT '5037', 'Rescheduled — Reprogramado (Foto POD)',                                        4
    UNION ALL SELECT '5038', 'Returned to Sender — Devuelto a Remitente (Final)',                            7
    UNION ALL SELECT '5040', 'Returned to Warehouse (DOV) — Devuelto a Bodega (DOV)',                        1
    UNION ALL SELECT '5041', 'Second Attempt — Segundo Intento',                                             4
    UNION ALL SELECT '5042', 'To Rescue — Para Rescatar',                                                    16
    UNION ALL SELECT '5043', 'Will Buy Later — Comprará Más Adelante',                                       9
    UNION ALL SELECT '5044', 'Wrong Address — Dirección Errónea',                                            8
    UNION ALL SELECT '5045', 'Wrong Price — Precio Incorrecto',                                              16
    UNION ALL SELECT '5046', 'Wrong Product — Producto Incorrecto',                                          16
    UNION ALL SELECT '5047', 'At Pickup Point — En Punto de Recogida',                                       13
) v
WHERE NOT EXISTS (
    SELECT 1
    FROM forwarding_status_mapping m
    WHERE m.provider_slug = 'dovexpress'
      AND m.codigo_externo = v.codigo_externo
      AND m.razon_codigo IS NULL
);
