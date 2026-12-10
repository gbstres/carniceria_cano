<?php
/**
 * Sincroniza el catálogo comercial de GCP de la sucursal 1 a la 9.
 * No copia inventario ni movimientos operativos.
 *
 * Uso:
 *   php functions/sincroniza_catalogo_1_9.php
 *   php functions/sincroniza_catalogo_1_9.php --apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Este script solo puede ejecutarse desde consola.\n");
    exit(1);
}

require_once __DIR__ . '/config_2.php';

$sourceBranch = 1;
$targetBranch = 9;
$apply = in_array('--apply', $argv, true);

function sync_log(string $message): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
}

function sync_columns(mysqli $link, string $table): array
{
    $columns = [];
    $result = mysqli_query($link, "SHOW COLUMNS FROM `$table`");
    if (!$result) {
        throw new RuntimeException("No se pudieron consultar las columnas de $table: " . mysqli_error($link));
    }
    while ($row = mysqli_fetch_assoc($result)) {
        if (stripos((string)($row['Extra'] ?? ''), 'GENERATED') === false) {
            $columns[] = $row['Field'];
        }
    }
    mysqli_free_result($result);
    return $columns;
}

function sync_value(mysqli $link, $value): string
{
    return $value === null ? 'NULL' : "'" . mysqli_real_escape_string($link, (string)$value) . "'";
}

function sync_table(mysqli $link, string $table, int $sourceBranch, int $targetBranch, array $businessColumns, bool $apply): int
{
    $available = sync_columns($link, $table);
    $columns = array_values(array_intersect($businessColumns, $available));
    if (empty($columns)) {
        throw new RuntimeException("No hay columnas sincronizables para $table");
    }

    $selectColumns = implode(',', array_map(fn($column) => "`$column`", $columns));
    $sourceSql = "SELECT $selectColumns FROM `$table` WHERE id_sucursal = $sourceBranch";
    $result = mysqli_query($link, $sourceSql);
    if (!$result) {
        throw new RuntimeException("Error leyendo $table: " . mysqli_error($link));
    }

    $count = 0;
    while ($row = mysqli_fetch_assoc($result)) {
        $insertColumns = ['id_sucursal'];
        $insertValues = [strval($targetBranch)];
        if (in_array('almacen', $available, true)) {
            $insertColumns[] = 'almacen';
            $insertValues[] = '0';
        }
        $auditDefaults = [
            'id_usuario' => '0',
            'fecha_ingreso' => date('Y-m-d'),
            'hora_ingreso' => date('H:i:s'),
            'id_usuario_act' => '0',
            'fecha_act' => date('Y-m-d'),
            'hora_act' => date('H:i:s'),
        ];
        foreach ($auditDefaults as $auditColumn => $auditValue) {
            if (in_array($auditColumn, $available, true) && !in_array($auditColumn, $insertColumns, true)) {
                $insertColumns[] = $auditColumn;
                $insertValues[] = sync_value($link, $auditValue);
            }
        }
        $insertColumns = array_merge($insertColumns, $columns);
        $insertList = implode(',', array_map(fn($column) => "`$column`", $insertColumns));
        $values = $insertValues;
        foreach ($columns as $column) {
            $values[] = sync_value($link, $row[$column]);
        }

        $updates = [];
        foreach ($columns as $column) {
            $updates[] = "`$column` = VALUES(`$column`)";
        }

        $sql = "INSERT INTO `$table` ($insertList) VALUES (" . implode(',', array_map(fn($value) => is_numeric($value) && $value === (string)(int)$value ? $value : $value, $values)) . ") ON DUPLICATE KEY UPDATE " . implode(',', $updates);
        if ($apply && !mysqli_query($link, $sql)) {
            throw new RuntimeException("Error actualizando $table: " . mysqli_error($link));
        }
        $count++;
    }
    mysqli_free_result($result);
    return $count;
}

sync_log('Origen: GCP sucursal 1 | Destino: GCP sucursal 9');
sync_log($apply ? 'Modo APPLY: se realizarán cambios.' : 'Modo DRY-RUN: no se realizarán cambios. Use --apply para ejecutar.');

try {
    if ($apply) {
        mysqli_begin_transaction($link2);
    }

    $categories = sync_table($link2, 'cc_categorias', $sourceBranch, $targetBranch, [
        'id_categoria', 'desc_categoria', 'precio', 'mayoreo', 'activo', 'publicar_web',
    ], $apply);
    $products = sync_table($link2, 'cc_productos', $sourceBranch, $targetBranch, [
        'codigo', 'descripcion', 'precio_compra', 'precio_venta', 'id_categoria', 'mayoreo',
        'activo', 'centralizar_almacen', 'limite_stock',
    ], $apply);

    if ($apply) {
        mysqli_commit($link2);
    }

    sync_log("Categorías procesadas: $categories");
    sync_log("Productos procesados: $products");
    sync_log('Sincronización terminada correctamente.');
    exit(0);
} catch (Throwable $e) {
    if ($apply) {
        mysqli_rollback($link2);
    }
    sync_log('ERROR: ' . $e->getMessage());
    exit(1);
}
