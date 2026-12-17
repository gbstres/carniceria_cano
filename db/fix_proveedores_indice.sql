-- La clave primaria (id_sucursal, id_proveedor) ya garantiza la unicidad.
-- El índice único sobre id_sucursal impedía registrar más de un proveedor.
SET @sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'cc_proveedores'
          AND INDEX_NAME = 'cc_proveedores_index_1'
          AND COLUMN_NAME = 'id_sucursal'
          AND NON_UNIQUE = 0
    ),
    'ALTER TABLE cc_proveedores DROP INDEX cc_proveedores_index_1',
    'SELECT 1'
);
PREPARE sentencia FROM @sql;
EXECUTE sentencia;
DEALLOCATE PREPARE sentencia;
