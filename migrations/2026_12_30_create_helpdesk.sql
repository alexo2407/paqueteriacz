-- Migración: Módulo Helpdesk Interno y Contextual por Interfaz (RutaEx-Latam)
-- Fecha: 2026-12-30
-- 100% aditiva e idempotente. No altera tablas ni columnas existentes.

-- 1. Rol 'Soporte' (idempotente)
INSERT INTO `roles` (`nombre_rol`)
SELECT 'Soporte' FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `roles` WHERE `nombre_rol` = 'Soporte'
);

-- 2. Categorías de Helpdesk asociadas a módulos/interfaces
CREATE TABLE IF NOT EXISTS `helpdesk_categorias` (
    `id`                INT NOT NULL AUTO_INCREMENT,
    `slug`              VARCHAR(60)  NOT NULL,
    `nombre`            VARCHAR(120) NOT NULL,
    `descripcion`       VARCHAR(255) NULL,
    `modulo_asociado`   VARCHAR(60)  NOT NULL DEFAULT 'general',
    `icono`             VARCHAR(50)  NOT NULL DEFAULT 'bi-question-circle',
    `prioridad_default` ENUM('baja','normal','alta','critica') NOT NULL DEFAULT 'normal',
    `sla_respuesta_min` INT NOT NULL DEFAULT 120,
    `sla_resolucion_min` INT NOT NULL DEFAULT 1440,
    `id_agente_default` INT NULL COMMENT 'FK lógica a usuarios.id (INT signed)',
    `orden`             INT NOT NULL DEFAULT 0,
    `activo`            TINYINT(1) NOT NULL DEFAULT 1,
    `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_hd_cat_slug` (`slug`),
    KEY `idx_hd_cat_modulo` (`modulo_asociado`, `activo`, `orden`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Categorías del Helpdesk vinculadas a módulos/interfaces de RutaEx-Latam';

-- 3. Tickets de Helpdesk
CREATE TABLE IF NOT EXISTS `helpdesk_tickets` (
    `id`                      INT NOT NULL AUTO_INCREMENT,
    `codigo`                  VARCHAR(24)  NOT NULL,
    `id_usuario_creador`      INT NOT NULL COMMENT 'FK lógica a usuarios.id (INT signed)',
    `rol_creador`             VARCHAR(120) NULL COMMENT 'Snapshot legible de roles del usuario al crear',
    `id_agente_asignado`      INT NULL COMMENT 'FK lógica a usuarios.id (INT signed)',
    `id_categoria`            INT NULL,
    `asunto`                  VARCHAR(200) NOT NULL,
    `descripcion`             TEXT NOT NULL,
    `tipo_problema`           ENUM('bug_interfaz','error_datos','problema_pedido','integracion_courier','consulta_uso','mejora') NOT NULL DEFAULT 'bug_interfaz',
    `estado`                  ENUM('abierto','en_progreso','esperando_usuario','escalado','resuelto','cerrado') NOT NULL DEFAULT 'abierto',
    `prioridad`               ENUM('baja','normal','alta','critica') NOT NULL DEFAULT 'normal',
    -- Contexto de interfaz capturado automáticamente
    `modulo`                  VARCHAR(60)  NOT NULL DEFAULT 'general',
    `interfaz`                VARCHAR(160) NOT NULL DEFAULT 'general',
    `interfaz_nombre`         VARCHAR(160) NULL,
    `url_origen`              VARCHAR(500) NULL,
    `entidad_tipo`            VARCHAR(40)  NULL,
    `entidad_id`              INT NULL,
    `numero_orden_ref`        VARCHAR(80)  NULL,
    `contexto_tecnico`        JSON NULL,
    -- Tracking de lectura para badges
    `ultimo_mensaje_de`       ENUM('usuario','soporte','sistema') NOT NULL DEFAULT 'usuario',
    `leido_por_usuario`       TINYINT(1) NOT NULL DEFAULT 1,
    `leido_por_soporte`       TINYINT(1) NOT NULL DEFAULT 0,
    -- SLA y cierre
    `sla_respuesta_limite`    DATETIME NULL,
    `sla_resolucion_limite`   DATETIME NULL,
    `primera_respuesta_at`    DATETIME NULL,
    `resuelto_at`             DATETIME NULL,
    `cerrado_at`              DATETIME NULL,
    `calificacion`            TINYINT NULL,
    `comentario_calificacion` VARCHAR(500) NULL,
    `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_hd_ticket_codigo` (`codigo`),
    KEY `idx_hd_estado_prioridad` (`estado`, `prioridad`),
    KEY `idx_hd_creador_estado`   (`id_usuario_creador`, `estado`),
    KEY `idx_hd_agente_estado`    (`id_agente_asignado`, `estado`),
    KEY `idx_hd_modulo_interfaz`  (`modulo`, `interfaz`),
    KEY `idx_hd_created_at`       (`created_at`),
    KEY `idx_hd_numero_orden`     (`numero_orden_ref`),
    KEY `idx_hd_categoria`        (`id_categoria`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Tickets del Helpdesk interno con contexto de interfaz';

-- 4. Mensajes, notas internas y eventos de sistema
CREATE TABLE IF NOT EXISTS `helpdesk_mensajes` (
    `id`              INT NOT NULL AUTO_INCREMENT,
    `id_ticket`       INT NOT NULL,
    `id_usuario`      INT NULL COMMENT 'NULL para eventos automáticos del sistema',
    `mensaje`         TEXT NOT NULL,
    `es_nota_interna` TINYINT(1) NOT NULL DEFAULT 0,
    `es_sistema`      TINYINT(1) NOT NULL DEFAULT 0,
    `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_hd_msg_ticket_fecha` (`id_ticket`, `created_at`),
    CONSTRAINT `fk_hd_msg_ticket`
        FOREIGN KEY (`id_ticket`) REFERENCES `helpdesk_tickets` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Hilo de conversación y notas internas del Helpdesk';

-- 5. Adjuntos y capturas automáticas
CREATE TABLE IF NOT EXISTS `helpdesk_adjuntos` (
    `id`              INT NOT NULL AUTO_INCREMENT,
    `id_ticket`       INT NOT NULL,
    `id_mensaje`      INT NULL,
    `id_usuario_subida` INT NULL,
    `nombre_original` VARCHAR(255) NOT NULL,
    `ruta_relativa`   VARCHAR(255) NOT NULL,
    `mime_type`       VARCHAR(100) NOT NULL,
    `tamano_bytes`    INT NOT NULL DEFAULT 0,
    `es_captura_auto` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_hd_adj_ticket`  (`id_ticket`),
    KEY `idx_hd_adj_mensaje` (`id_mensaje`),
    CONSTRAINT `fk_hd_adj_ticket`
        FOREIGN KEY (`id_ticket`) REFERENCES `helpdesk_tickets` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Adjuntos privados del Helpdesk (servidos vía PHP autenticado)';

-- 6. Seed idempotente de categorías por módulo/interfaz de RutaEx-Latam
INSERT IGNORE INTO `helpdesk_categorias`
    (`slug`, `nombre`, `descripcion`, `modulo_asociado`, `icono`, `prioridad_default`, `sla_respuesta_min`, `sla_resolucion_min`, `orden`, `activo`)
VALUES
    ('pedidos_error',        'Error en Pedidos',                           'Fallo al crear, cargar, filtrar o visualizar pedidos.',                        'pedidos',          'bi-box-seam',         'alta',   60,  720,  10, 1),
    ('pedidos_etiquetas',    'Error al generar/imprimir Etiquetas',        'Problemas con PDF, código QR o formato térmico de etiquetas.',                 'pedidos',          'bi-printer-fill',     'alta',   60,  480,  20, 1),
    ('pedidos_estado',       'Problema con Estado o Edición de Pedido',    'No permite cambiar estado, editar dirección o guardar comentarios.',             'pedidos',          'bi-pencil-square',    'normal', 90,  720,  30, 1),
    ('logistica_panel',      'Incidencia en Panel de Logística',           'Errores en dashboard logístico, Excel, plantillas CSV o notificaciones.',       'logistica',        'bi-truck-front',      'alta',   60,  720,  40, 1),
    ('seguimiento_tracking', 'Tracking de Estados / Escáner QR / POD',     'Fallos al escanear guías, subir foto POD o consultar tracking.',                'seguimiento',      'bi-qr-code-scan',     'alta',   60,  480,  50, 1),
    ('forwarding_courier',   'Error de Forwarding / Courier Externo',      'Sincronización fallida con C807, DovExpress, ShipEdge, MailAmericas o webhooks.','forwarding',       'bi-arrows-left-right','critica',30,  360,  60, 1),
    ('crm_relay',            'Error en CRM Relay / Leads / Webhooks',      'Leads no recibidos, asignación errónea o fallos en worker/integraciones CRM.',   'crm',              'bi-people-fill',      'alta',   60,  720,  70, 1),
    ('stock_inventario',     'Diferencia de Stock / Productos / Kardex',   'Cantidades incorrectas, SKU faltante o errores en movimientos de inventario.',   'stock',            'bi-boxes',            'normal', 120, 1440, 80, 1),
    ('cobertura_cp',         'Cobertura / Códigos Postales / Geografía',   'Código postal faltante, municipio/barrio incorrecto o fallo al importar CP.',    'codigos_postales', 'bi-mailbox',          'normal', 120, 1440, 90, 1),
    ('general_visual',       'Error visual o acceso en la plataforma',     'Pantalla en blanco, botón roto, error 500 o problema de inicio de sesión.',      'general',          'bi-bug-fill',         'alta',   60,  720,  100, 1),
    ('general_consulta',     'Duda de uso o capacitación',                 'Preguntas sobre cómo realizar una acción o dónde encontrar una función.',        'general',          'bi-question-circle',  'baja',   240, 2880, 110, 1),
    ('general_mejora',       'Solicitud de mejora',                        'Sugerencia para optimizar una interfaz o añadir una nueva funcionalidad.',       'general',          'bi-lightbulb',        'baja',   480, 4320, 120, 1);
