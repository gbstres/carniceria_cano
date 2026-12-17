-- Alinear la estructura usada por el respaldo con la base local.
ALTER TABLE cc_proveedores
    MODIFY COLUMN id_usuario_act INT(5) NULL DEFAULT NULL,
    MODIFY COLUMN fecha_act DATE NULL DEFAULT NULL,
    MODIFY COLUMN hora_act TIME NULL DEFAULT NULL;

ALTER TABLE cc_det_compras
    ADD COLUMN IF NOT EXISTS pagado TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS importe_recibido DECIMAL(10,2) NOT NULL DEFAULT 0.00;
