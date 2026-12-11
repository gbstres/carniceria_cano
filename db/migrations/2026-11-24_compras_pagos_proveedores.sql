-- Migration: Add pagado and importe_recibido to cc_det_compras, and create cc_pagos_proveedores table
ALTER TABLE cc_det_compras ADD COLUMN IF NOT EXISTS pagado TINYINT(1) NOT NULL DEFAULT 1 AFTER id_empleado;
ALTER TABLE cc_det_compras ADD COLUMN IF NOT EXISTS importe_recibido DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER pagado;

CREATE TABLE IF NOT EXISTS `cc_pagos_proveedores` (
  `id_sucursal` int(3) NOT NULL,
  `id_proveedor` int(5) NOT NULL,
  `id_pago` int(10) NOT NULL,
  `importe` decimal(10,2) NOT NULL,
  `tipo_pago` int(10) NOT NULL,
  `observaciones` varchar(100) NOT NULL,
  `estatus` int(2) NOT NULL DEFAULT 0,
  `id_cierre` int(5) NOT NULL DEFAULT 0,
  `id_usuario` int(5) NOT NULL,
  `fecha_ingreso` date NOT NULL,
  `hora_ingreso` time NOT NULL,
  `id_usuario_act` int(5) DEFAULT NULL,
  `fecha_act` date DEFAULT NULL,
  `hora_act` time DEFAULT NULL,
  PRIMARY KEY (`id_sucursal`,`id_proveedor`,`id_pago`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
