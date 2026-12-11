-- Migración: registrar si el cliente ya pagó el pedido web

ALTER TABLE `cc_pedidos_web`
  ADD COLUMN IF NOT EXISTS `pagado` TINYINT(1) NOT NULL DEFAULT 0 AFTER `metodo_pago`;
