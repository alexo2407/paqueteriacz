-- Migración: Permiso escalable por cliente para editar pedidos (API/Web) y agregar comentarios de seguimiento
-- Fecha: 2026-12-03
-- Por defecto todos los clientes tienen el permiso desactivado (0); se habilita únicamente para Nuvo Nicaragua (ID 78).

ALTER TABLE `usuarios`
  ADD COLUMN `puede_editar_pedidos` TINYINT(1) NOT NULL DEFAULT 0
  COMMENT '1 = el cliente puede editar pedidos (API/Web) y agregar comentarios de seguimiento; 0 = bloqueado por defecto';

UPDATE `usuarios`
   SET `puede_editar_pedidos` = 1
 WHERE `id` = 78 AND `email` = 'nuvonicaragua@rutaexlatam.com';
