-- Migración: identificar cuándo se envió al cliente el importe final por WhatsApp

ALTER TABLE `cc_pedidos_web`
  ADD COLUMN IF NOT EXISTS `importe_enviado` TINYINT(1) NOT NULL DEFAULT 0 AFTER `pagado`;
