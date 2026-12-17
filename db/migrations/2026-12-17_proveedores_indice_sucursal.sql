-- El consecutivo es por sucursal. La PK compuesta conserva la unicidad.
-- Solo se elimina el índice si contiene únicamente id_sucursal.
SET @corregir_indice = (
    SELECT IF(
        COUNT(*) = 1
        AND SUM(COLUMN_NAME = 'id_sucursal' AND NON_UNIQUE = 0) = 1
        AND EXISTS (
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'cc_proveedores'
              AND INDEX_NAME = 'PRIMARY'
              AND SEQ_IN_INDEX = 1 AND COLUMN_NAME = 'id_sucursal'
        )
        AND EXISTS (
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'cc_proveedores'
              AND INDEX_NAME = 'PRIMARY'
              AND SEQ_IN_INDEX = 2 AND COLUMN_NAME = 'id_proveedor'
        ),
        'ALTER TABLE cc_proveedores DROP INDEX cc_proveedores_index_1',
        'SELECT 1'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'cc_proveedores'
      AND INDEX_NAME = 'cc_proveedores_index_1'
);
PREPARE sentencia FROM @corregir_indice;
EXECUTE sentencia;
DEALLOCATE PREPARE sentencia;
