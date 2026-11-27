-- =============================================================================
-- Migración 031: Integración de Proveedor MailAmericas El Salvador (API v1)
-- =============================================================================
-- Incluye:
-- 1. Registro inicial del proveedor MailAmericas El Salvador (inactivo hasta configurar access_token).
--    URL QA por defecto: https://qa.shipping.mlasalvador.com
--    URL Producción:     https://shipping.mlasalvador.com
--    Endpoint admisión:  /api/v1/admission?access_token=...
--    Service code:       SALNDW00
-- 2. Plantilla inicial configurable de campos y mapeos (forwarding_api_fields / forwarding_api_mappings).
-- 3. Homologación inicial de estados externos (forwarding_status_mapping).
-- =============================================================================

-- 1. Insertar proveedor MailAmericas El Salvador (si no existe)
-- Nota: No se almacenan tokens reales en el repositorio; configurar access_token desde Forwarding -> Proveedores.
INSERT INTO forwarding_providers
    (nombre, slug, base_url, auth_endpoint, order_endpoint, auth_method, credentials, default_config, activo)
SELECT
    'MailAmericas El Salvador',
    'mailamericas_sv',
    'https://qa.shipping.mlasalvador.com',
    'https://tracking.mlasalvador.com/api/v2/events',
    '/api/v1/admission',
    'api_key',
    '{"userName":"","password":"","access_token":"","webhook_secret":""}',
    '{"service":"SALNDW00","label_format":"pdf","returns_allowed":"N","delivery_duties_paid":"Y","events_endpoint":"https://tracking.mlasalvador.com/api/v2/events","shipper_name":"","shipper_phone":"","shipper_address1":"","shipper_city":"SAN SALVADOR","shipper_state":"SS","shipper_postal_code":"1101","shipper_country":"SV","default_buyer_id":"","default_buyer_email":"notificaciones@rutaex.com","default_city":"SAN SALVADOR","default_state":"SS","default_postal_code":"1101","default_country":"SV","measurement_unit":"cm","weight_unit":"kg","default_height":10,"default_width":10,"default_length":10,"default_weight":0.5,"default_declared_value":10,"default_freight":0,"default_insurance":0,"default_hs_code":"999999"}',
    0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM forwarding_providers WHERE slug = 'mailamericas_sv'
);

SET @mla_sv_id = (SELECT id FROM forwarding_providers WHERE slug = 'mailamericas_sv' ORDER BY id ASC LIMIT 1);

-- 2. Plantilla inicial de campos y mapeos (POST /api/v1/admission)
INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'order_id', 'ID único de orden (order_id)', 'string', 1, NULL, 10
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'order_id');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'numero_orden', 'Único por cada envío'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'order_id'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'sale_date', 'Fecha de venta ISO-8601 (sale_date)', 'string', 1, NULL, 20
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'sale_date');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_sale_date_iso_sv', 'ISO-8601 (-06:00)'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'sale_date'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'service', 'Código de servicio (service)', 'string', 1, 'SALNDW00', 30
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'service');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_config_service', 'SALNDW00 por defecto'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'service'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'label_format', 'Formato de etiqueta (label_format)', 'string', 1, 'pdf', 40
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'label_format');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_config_label_format', 'pdf'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'label_format'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'returns_allowed', 'Devoluciones permitidas (returns_allowed)', 'string', 1, 'N', 50
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'returns_allowed');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_config_returns_allowed', 'Y / N'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'returns_allowed'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'delivery_duties_paid', 'Impuestos pagados DDP (delivery_duties_paid)', 'string', 1, 'Y', 60
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'delivery_duties_paid');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_config_delivery_duties_paid', 'Y / N'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'delivery_duties_paid'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

-- Shipper
INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.name', 'Remitente → Nombre (shipper.name)', 'string', 1, NULL, 70
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.name');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_name', 'Recolección o config'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.name'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.phone', 'Remitente → Teléfono (shipper.phone)', 'string', 1, NULL, 80
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.phone');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_phone', 'Recolección o config'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.phone'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.address1', 'Remitente → Dirección (shipper.address1)', 'string', 1, NULL, 90
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.address1');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_address1', 'Recolección o config'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.address1'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.city', 'Remitente → Ciudad (shipper.city)', 'string', 1, 'SAN SALVADOR', 100
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.city');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_city', 'Recolección o config'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.city'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.state', 'Remitente → Depto ISO-2 (shipper.state)', 'string', 1, 'SS', 110
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.state');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_state', 'ISO-2 SV (ej: SS)'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.state'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.postal_code', 'Remitente → Código Postal (shipper.postal_code)', 'string', 1, '1101', 120
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.postal_code');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_postal_code', NULL
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.postal_code'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'shipper.country', 'Remitente → País ISO-2 (shipper.country)', 'string', 1, 'SV', 130
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.country');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_shipper_country', 'SV'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'shipper.country'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

-- Buyer
INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.name', 'Destinatario → Nombre (buyer.name)', 'string', 1, NULL, 140
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.name');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'destinatario', NULL
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.name'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.buyer_id', 'Destinatario → ID / DUI / NIT (buyer.buyer_id)', 'string', 1, NULL, 150
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.buyer_id');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'nit', 'Fallback: config o teléfono'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.buyer_id'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.address1', 'Destinatario → Dirección (buyer.address1)', 'string', 1, NULL, 160
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.address1');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'direccion', NULL
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.address1'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.city', 'Destinatario → Ciudad (buyer.city)', 'string', 1, 'SAN SALVADOR', 170
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.city');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'municipio_nombre|municipalitiesName', 'Prioridad: municipio_nombre -> municipalitiesName'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.city'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.state', 'Destinatario → Depto ISO-2 (buyer.state)', 'string', 1, 'SS', 180
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.state');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_buyer_state_sv', 'Mapeo automático 14 deptos SV (SS, LI, etc.)'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.state'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.postal_code', 'Destinatario → Código Postal (buyer.postal_code)', 'string', 1, '1101', 190
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.postal_code');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'codigo_postal|postalCode', 'preserve_leading_zeros'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.postal_code'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.country', 'Destinatario → País ISO-2 (buyer.country)', 'string', 1, 'SV', 200
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.country');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'pais_codigo_iso|pais_nombre|_config_default_country', 'SV'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.country'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.email', 'Destinatario → Correo (buyer.email)', 'string', 1, NULL, 210
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.email');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'correo', 'Fallback email config'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.email'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'buyer.phone', 'Destinatario → Teléfono (buyer.phone)', 'string', 1, NULL, 220
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.phone');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'telefono', NULL
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'buyer.phone'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

-- Package
INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'package.weight', 'Paquete → Peso kg (package.weight)', 'float', 1, '0.5', 270
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'package.weight');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'peso', 'Conversión automática a kg'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'package.weight'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'package.declared_value', 'Paquete → Valor declarado (declared_value)', 'float', 1, '10', 300
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'package.declared_value');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'precio_total_local', 'USD'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'package.declared_value'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

-- Items
INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'items[].description', 'Ítems → Descripción (items[].description)', 'string', 1, 'Producto', 340
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].description');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'productos[].producto_nombre', NULL
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].description'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'items[].quantity', 'Ítems → Cantidad (items[].quantity)', 'int', 1, '1', 350
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].quantity');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'productos[].cantidad_neta', 'to_int'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].quantity'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'items[].declared_value', 'Ítems → Valor declarado (items[].declared_value)', 'float', 1, '1', 360
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].declared_value');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, 'productos[].precio_unitario_usd', 'to_float'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].declared_value'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

INSERT INTO forwarding_api_fields (id_provider, field_path, label, field_type, is_required, default_value, sort_order)
SELECT @mla_sv_id, 'items[].hs_code', 'Ítems → Código arancelario (items[].hs_code)', 'string', 1, '999999', 380
WHERE @mla_sv_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].hs_code');
INSERT INTO forwarding_api_mappings (id_api_field, internal_key, transform_rule)
SELECT id, '_config_default_hs_code', 'HS Code configurable'
FROM forwarding_api_fields WHERE id_provider = @mla_sv_id AND field_path = 'items[].hs_code'
ON DUPLICATE KEY UPDATE internal_key = VALUES(internal_key), transform_rule = VALUES(transform_rule);

-- 3. Homologación inicial de estados externos de MailAmericas El Salvador
SET @id_estado_devolucion := (
    SELECT id FROM estados_pedidos WHERE nombre_estado = 'Devolución' LIMIT 1
);

INSERT INTO forwarding_status_mapping
    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
VALUES
    ('mailamericas_sv', 'CREATED',          NULL, 'Etiqueta / admisión creada en MailAmericas SV', 1,  0, 1),
    ('mailamericas_sv', 'ADMITTED',         NULL, 'Paquete admitido en centro operativo',          12, 0, 1),
    ('mailamericas_sv', 'PICKED_UP',        NULL, 'Recolectado por MailAmericas El Salvador',      12, 0, 1),
    ('mailamericas_sv', 'IN_TRANSIT',       NULL, 'En tránsito hacia destino',                     2,  0, 1),
    ('mailamericas_sv', 'OUT_FOR_DELIVERY', NULL, 'En reparto / ruta de entrega',                  2,  0, 1),
    ('mailamericas_sv', 'DELIVERED',        NULL, 'Entregado al destinatario',                     3,  1, 1),
    ('mailamericas_sv', 'DELIVERY_ATTEMPT', NULL, 'Intento de entrega fallido / incidencia',       4,  0, 1),
    ('mailamericas_sv', 'INCIDENT',         NULL, 'Incidencia reportada por courier',              4,  0, 1),
    ('mailamericas_sv', 'CANCELLED',        NULL, 'Envío cancelado',                               6,  0, 1),
    ('mailamericas_sv', 'RETURNED',         NULL, 'Devuelto a origen / remitente', COALESCE(@id_estado_devolucion, 7), 0, 1)
ON DUPLICATE KEY UPDATE
    descripcion_externa = VALUES(descripcion_externa),
    id_estado_interno   = VALUES(id_estado_interno);
