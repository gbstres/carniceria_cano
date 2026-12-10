-- Controla si una categoría se publica en el catálogo web.
-- Las categorías existentes quedan visibles por defecto, excepto MERMAS MAY.

SET @cc_categorias_publicar_web_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'cc_categorias'
      AND COLUMN_NAME = 'publicar_web'
);

SET @cc_categorias_publicar_web_sql = IF(
    @cc_categorias_publicar_web_exists = 0,
    'ALTER TABLE cc_categorias ADD COLUMN publicar_web TINYINT(1) NOT NULL DEFAULT 1 AFTER activo',
    'SELECT 1'
);

PREPARE cc_categorias_publicar_web_stmt FROM @cc_categorias_publicar_web_sql;
EXECUTE cc_categorias_publicar_web_stmt;
DEALLOCATE PREPARE cc_categorias_publicar_web_stmt;

UPDATE cc_categorias
SET publicar_web = 0
WHERE UPPER(TRIM(desc_categoria)) = 'MERMAS MAY';
