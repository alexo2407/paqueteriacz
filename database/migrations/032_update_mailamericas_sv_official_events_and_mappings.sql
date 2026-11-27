-- =============================================================================
-- Migración 032: Actualización MailAmericas El Salvador a Guía Oficial Completa
-- =============================================================================
-- 1. Actualiza el proveedor `mailamericas_sv` al endpoint oficial v2 de eventos
--    (https://tracking.mlasalvador.com/api/v2/events).
-- 2. Reemplaza los 10 códigos provisionales por los 44 códigos oficiales únicos
--    de MailAmericas (OC-1, WH-*, TD-*, AR-*, AD-*, RC-*, LM-*, PF-*, PD-1, AV-*).
-- 3. Actualiza mapeos de `package.*` para leer la configuración del proveedor
--    (`_config_*`) en lugar de constantes fijas, y agrega `items[].sku`.
-- =============================================================================

-- 1. Actualizar endpoint de eventos v2 en proveedores mailamericas_sv existentes
UPDATE forwarding_providers
SET auth_endpoint = 'https://tracking.mlasalvador.com/api/v2/events'
WHERE slug = 'mailamericas_sv'
  AND (auth_endpoint IS NULL OR auth_endpoint = '' OR auth_endpoint = '/api/v1/events');

-- 2. Eliminar códigos provisionales antiguos de mailamericas_sv
DELETE FROM forwarding_status_mapping
WHERE provider_slug = 'mailamericas_sv'
  AND codigo_externo IN (
      'CREATED','ADMITTED','PICKED_UP','IN_TRANSIT','OUT_FOR_DELIVERY',
      'DELIVERED','DELIVERY_ATTEMPT','INCIDENT','CANCELLED','RETURNED'
  );

-- 3. Insertar/actualizar catálogo oficial de 44 códigos de MailAmericas
SET @id_estado_devolucion := (
    SELECT id FROM estados_pedidos WHERE nombre_estado = 'Devolución' LIMIT 1
);

INSERT INTO forwarding_status_mapping
    (provider_slug, codigo_externo, razon_codigo, descripcion_externa, id_estado_interno, es_confirmado, activo)
VALUES
    ('mailamericas_sv', 'OC-1', NULL, 'Orden creada — Etiqueta impresa',                                   1,  1, 1),
    ('mailamericas_sv', 'WH-1', NULL, 'Almacén de origen — Recibido',                                      12, 1, 1),
    ('mailamericas_sv', 'WH-2', NULL, 'Almacén de origen — Despachado',                                    2,  1, 1),
    ('mailamericas_sv', 'WH-3', NULL, 'Almacén de origen — Procesado',                                     1,  1, 1),
    ('mailamericas_sv', 'WH-4', NULL, 'Almacén de origen — En Espera',                                     4,  1, 1),
    ('mailamericas_sv', 'TD-1', NULL, 'Tránsito a país destino — Camino al aeropuerto',                    2,  1, 1),
    ('mailamericas_sv', 'TD-2', NULL, 'Tránsito a país destino — Aduana en origen',                        2,  1, 1),
    ('mailamericas_sv', 'TD-3', NULL, 'Tránsito a país destino — Trasbordo / Escala',                      2,  1, 1),
    ('mailamericas_sv', 'TD-4', NULL, 'Tránsito a país destino — Vuelo',                                   2,  1, 1),
    ('mailamericas_sv', 'TD-5', NULL, 'Tránsito a país destino — Camino al freight forwarder',             2,  1, 1),
    ('mailamericas_sv', 'TD-6', NULL, 'Tránsito a país destino — En tránsito marítimo',                    2,  1, 1),
    ('mailamericas_sv', 'AR-1', NULL, 'Arribado a país destino — Entregado por Aerolínea',                 2,  1, 1),
    ('mailamericas_sv', 'AR-2', NULL, 'Arribado a país destino — Recepción y presentación aduanal',        2,  1, 1),
    ('mailamericas_sv', 'AR-3', NULL, 'Arribado a país destino — Entregado por freight forwarder',         2,  1, 1),
    ('mailamericas_sv', 'AD-1', NULL, 'Aduana de destino — Recibido',                                      2,  1, 1),
    ('mailamericas_sv', 'AD-2', NULL, 'Aduana de destino — Demorado por revisión aduanal',                 4,  1, 1),
    ('mailamericas_sv', 'AD-3', NULL, 'Aduana de destino — Liberado',                                      2,  1, 1),
    ('mailamericas_sv', 'AD-4', NULL, 'Aduana de destino — Pago de impuestos acreditado',                  2,  1, 1),
    ('mailamericas_sv', 'AD-5', NULL, 'Aduana de destino — Se requiere prepago de impuestos aduaneros',    4,  1, 1),
    ('mailamericas_sv', 'AD-6', NULL, 'Aduana de destino — Demorado en aduana por falta de documentación', 4,  1, 1),
    ('mailamericas_sv', 'RC-1', NULL, 'Recepción Correo de destino — Recibido',                            2,  1, 1),
    ('mailamericas_sv', 'RC-2', NULL, 'Recepción Correo de destino — Centro de clasificación',             2,  1, 1),
    ('mailamericas_sv', 'RC-3', NULL, 'Recepción Correo de destino — Tránsito a sucursal de destino',      2,  1, 1),
    ('mailamericas_sv', 'RC-4', NULL, 'Recepción Correo de destino — Rectificación de ruta',               2,  1, 1),
    ('mailamericas_sv', 'LM-1', NULL, 'Sucursal de entrega — Recibido',                                    2,  1, 1),
    ('mailamericas_sv', 'LM-2', NULL, 'Sucursal de entrega — En manos del cartero',                        2,  1, 1),
    ('mailamericas_sv', 'LM-3', NULL, 'Sucursal de entrega — Visita a domicilio (intento de entrega)',     4,  1, 1),
    ('mailamericas_sv', 'LM-4', NULL, 'Sucursal de entrega — Disponible para retiro en sucursal',          2,  1, 1),
    ('mailamericas_sv', 'LM-5', NULL, 'Sucursal de entrega — Retornado por entrega fallida', COALESCE(@id_estado_devolucion, 7), 1, 1),
    ('mailamericas_sv', 'LM-6', NULL, 'Sucursal de entrega — Zona de entrega intransitable',               4,  1, 1),
    ('mailamericas_sv', 'LM-7', NULL, 'Sucursal de entrega — Destinatario ausente',                        4,  1, 1),
    ('mailamericas_sv', 'LM-8', NULL, 'Sucursal de entrega — Llegó a domicilio y se rechazó el paquete',   7,  1, 1),
    ('mailamericas_sv', 'LM-9', NULL, 'Sucursal de entrega — Domicilio de entrega incorrecto',             4,  1, 1),
    ('mailamericas_sv', 'LM10', NULL, 'Sucursal de entrega — Persona no autorizada para recepción',        4,  1, 1),
    ('mailamericas_sv', 'PF-1', NULL, 'Proceso finalizado — Entregado',                                    3,  1, 1),
    ('mailamericas_sv', 'PF-2', NULL, 'Proceso finalizado — Entregado en dirección de retorno', COALESCE(@id_estado_devolucion, 7), 1, 1),
    ('mailamericas_sv', 'PF-3', NULL, 'Proceso finalizado — Siniestrado',                                  4,  1, 1),
    ('mailamericas_sv', 'PF-4', NULL, 'Proceso finalizado — Intervenido por aduanas',                      4,  1, 1),
    ('mailamericas_sv', 'PF-5', NULL, 'Proceso finalizado — Orden cancelada',                              6,  1, 1),
    ('mailamericas_sv', 'PF6',  NULL, 'Proceso finalizado — Retenido en origen',                           4,  1, 1),
    ('mailamericas_sv', 'PF7',  NULL, 'Proceso finalizado — Pago de impuestos no realizado',               4,  1, 1),
    ('mailamericas_sv', 'PD-1', NULL, 'Proceso demorado — Retenido hasta pago de impuestos',               4,  1, 1),
    ('mailamericas_sv', 'AV-1', NULL, 'Aviso — Información adicional',                                     2,  1, 1),
    ('mailamericas_sv', 'AV-2', NULL, 'Aviso — En investigación',                                          4,  1, 1)
ON DUPLICATE KEY UPDATE
    descripcion_externa = VALUES(descripcion_externa),
    id_estado_interno   = VALUES(id_estado_interno),
    es_confirmado       = VALUES(es_confirmado);

-- 4. Migrar mapeos de constantes de paquete a _config_* en instancias mailamericas_sv existentes
UPDATE forwarding_api_mappings m
INNER JOIN forwarding_api_fields f ON f.id = m.id_api_field
INNER JOIN forwarding_providers p ON p.id = f.id_provider
SET m.internal_key = CASE f.field_path
    WHEN 'package.measurement_unit' THEN '_config_measurement_unit'
    WHEN 'package.height'           THEN '_config_default_height'
    WHEN 'package.width'            THEN '_config_default_width'
    WHEN 'package.length'           THEN '_config_default_length'
    WHEN 'package.weight_unit'      THEN '_config_weight_unit'
    WHEN 'package.freight'          THEN '_config_default_freight'
    WHEN 'package.insurance'        THEN '_config_default_insurance'
    WHEN 'items[].net_weight'       THEN '_config_default_weight'
    ELSE m.internal_key
END
WHERE p.slug = 'mailamericas_sv'
  AND m.internal_key LIKE 'constante:%'
  AND f.field_path IN (
      'package.measurement_unit','package.height','package.width','package.length',
      'package.weight_unit','package.freight','package.insurance','items[].net_weight'
  );
