<?php
session_start();

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    $returnTo = $_SERVER['REQUEST_URI'] ?? '/reportes/Ventas_categoria.php';
    header('location: ../login/login.php?return_to=' . rawurlencode($returnTo));
    exit;
}

require_once '../functions/config.php';
date_default_timezone_set('America/Mexico_City');

// Este reporte consolida información de todas las sucursales y es exclusivo del administrador.
if (!tienePermiso('ver')) {
    http_response_code(403);
    exit('No tienes permiso para consultar este reporte.');
}

function ventasGcpFecha($valor, $predeterminada)
{
    $valor = trim((string) $valor);
    $fecha = DateTime::createFromFormat('Y-m-d', $valor);
    return ($fecha && $fecha->format('Y-m-d') === $valor) ? $valor : $predeterminada;
}

function ventasGcpConsulta(mysqli $link, $sql)
{
    $resultado = mysqli_query($link, $sql);
    if (!$resultado) {
        throw new RuntimeException(mysqli_error($link));
    }
    return $resultado;
}

function ventasGcpIdMatriz(mysqli $link)
{
    $resultado = ventasGcpConsulta($link, "
        SELECT clave
        FROM cc_claves
        WHERE nombre_clave = 'MATRIZ_ID_SUCURSAL'
        ORDER BY orden, clave
        LIMIT 1
    ");
    $fila = mysqli_fetch_assoc($resultado);
    $idMatriz = (int) ($fila['clave'] ?? 0);

    if ($idMatriz <= 0) {
        $resultado = ventasGcpConsulta($link, "
            SELECT id_sucursal
            FROM cc_sucursales
            WHERE UPPER(TRIM(desc_sucursal)) = 'MATRIZ'
            ORDER BY id_sucursal
            LIMIT 1
        ");
        $fila = mysqli_fetch_assoc($resultado);
        $idMatriz = (int) ($fila['id_sucursal'] ?? 0);
    }

    if ($idMatriz <= 0) {
        throw new RuntimeException('No está configurada la sucursal Matriz.');
    }
    return $idMatriz;
}

function ventasGcpH($valor)
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$hoy = date('Y-m-d');
$fecha1 = ventasGcpFecha($_GET['fecha1'] ?? $hoy, $hoy);
$fecha2 = ventasGcpFecha($_GET['fecha2'] ?? $hoy, $hoy);
if ($fecha1 > $fecha2) {
    [$fecha1, $fecha2] = [$fecha2, $fecha1];
}

$agrupacion = ($_GET['agrupacion'] ?? 'producto') === 'categoria' ? 'categoria' : 'producto';
$sucursales = [];
$filas = [];
$totalesSucursal = [];
$totalPeso = 0.0;
$totalVenta = 0.0;
$errorReporte = '';

try {
    $idMatriz = ventasGcpIdMatriz($link);
    $resultadoSucursales = ventasGcpConsulta($link, "
        SELECT id_sucursal, desc_sucursal
        FROM cc_sucursales
        WHERE activo = 1
          AND id_sucursal <> $idMatriz
        ORDER BY desc_sucursal, id_sucursal
    ");
    while ($fila = mysqli_fetch_assoc($resultadoSucursales)) {
        $idSucursal = (int) $fila['id_sucursal'];
        $sucursales[$idSucursal] = (string) $fila['desc_sucursal'];
        $totalesSucursal[$idSucursal] = ['peso' => 0.0, 'venta' => 0.0];
    }

    if ($sucursales) {
        $listaSucursales = implode(',', array_map('intval', array_keys($sucursales)));
        if ($agrupacion === 'categoria') {
            $sql = "
                SELECT
                    CONCAT(
                        CASE WHEN cg.id_categoria_global IS NULL THEN 'L:' ELSE 'G:' END,
                        COALESCE(CAST(cg.id_categoria_global AS CHAR), UPPER(TRIM(c.desc_categoria)))
                    ) AS clave_grupo,
                    COALESCE(cg.nombre, c.desc_categoria, 'SIN CATEGORÍA') AS descripcion,
                    dv.id_sucursal,
                    SUM(v.cantidad) AS peso,
                    SUM(ROUND(v.cantidad * v.precio_venta, 2)) AS venta
                FROM cc_det_ventas dv
                INNER JOIN cc_ventas v
                    ON v.id_sucursal = dv.id_sucursal
                   AND v.id_venta = dv.id_venta
                LEFT JOIN cc_productos p
                    ON p.id_sucursal = v.id_sucursal
                   AND p.codigo = v.codigo
                LEFT JOIN cc_categorias c
                    ON c.id_sucursal = p.id_sucursal
                   AND c.id_categoria = p.id_categoria
                LEFT JOIN cc_categorias_homologacion h
                    ON h.id_sucursal = c.id_sucursal
                   AND h.id_categoria = c.id_categoria
                LEFT JOIN cc_categorias_globales cg
                    ON cg.id_categoria_global = h.id_categoria_global
                WHERE dv.id_sucursal IN ($listaSucursales)
                  AND dv.fecha_ingreso BETWEEN ? AND ?
                  AND dv.estatus IN (1, 3)
                  AND v.estatus <> 2
                GROUP BY clave_grupo, descripcion, dv.id_sucursal
                ORDER BY descripcion, clave_grupo, dv.id_sucursal
            ";
        } else {
            $sql = "
                SELECT
                    CONCAT('P:', v.codigo) AS clave_grupo,
                    CONCAT(v.codigo, ' - ', COALESCE(MAX(p.descripcion), 'PRODUCTO SIN CATÁLOGO')) AS descripcion,
                    dv.id_sucursal,
                    SUM(v.cantidad) AS peso,
                    SUM(ROUND(v.cantidad * v.precio_venta, 2)) AS venta
                FROM cc_det_ventas dv
                INNER JOIN cc_ventas v
                    ON v.id_sucursal = dv.id_sucursal
                   AND v.id_venta = dv.id_venta
                LEFT JOIN cc_productos p
                    ON p.id_sucursal = v.id_sucursal
                   AND p.codigo = v.codigo
                WHERE dv.id_sucursal IN ($listaSucursales)
                  AND dv.fecha_ingreso BETWEEN ? AND ?
                  AND dv.estatus IN (1, 3)
                  AND v.estatus <> 2
                GROUP BY v.codigo, dv.id_sucursal
                ORDER BY descripcion, v.codigo, dv.id_sucursal
            ";
        }

        $stmt = mysqli_prepare($link, $sql);
        if (!$stmt) {
            throw new RuntimeException(mysqli_error($link));
        }
        mysqli_stmt_bind_param($stmt, 'ss', $fecha1, $fecha2);
        if (!mysqli_stmt_execute($stmt)) {
            throw new RuntimeException(mysqli_stmt_error($stmt));
        }
        $resultado = mysqli_stmt_get_result($stmt);
        while ($fila = mysqli_fetch_assoc($resultado)) {
            $clave = (string) $fila['clave_grupo'];
            $idSucursal = (int) $fila['id_sucursal'];
            if (!isset($filas[$clave])) {
                $filas[$clave] = [
                    'descripcion' => (string) $fila['descripcion'],
                    'sucursales' => [],
                    'peso' => 0.0,
                    'venta' => 0.0,
                ];
            }
            $peso = (float) $fila['peso'];
            $venta = (float) $fila['venta'];
            $filas[$clave]['sucursales'][$idSucursal] = ['peso' => $peso, 'venta' => $venta];
            $filas[$clave]['peso'] += $peso;
            $filas[$clave]['venta'] += $venta;
            $totalesSucursal[$idSucursal]['peso'] += $peso;
            $totalesSucursal[$idSucursal]['venta'] += $venta;
            $totalPeso += $peso;
            $totalVenta += $venta;
        }
        mysqli_stmt_close($stmt);
    }
} catch (Throwable $e) {
    $errorReporte = $e->getMessage();
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ventas por sucursal</title>
    <link href="../css/bootstrap.min.css" rel="stylesheet">
    <style>
        .reporte-tabla th, .reporte-tabla td { white-space: nowrap; vertical-align: middle; }
        .reporte-tabla thead th { text-align: center; }
        .reporte-tabla .descripcion { position: sticky; left: 0; z-index: 1; background: #fff; }
        .reporte-tabla thead .descripcion, .reporte-tabla tfoot .descripcion { background: #f8f9fa; z-index: 2; }
        @media print { nav, .filtros, .btn { display: none !important; } }
    </style>
</head>
<body>
    <?php include '../components/nav.php'; ?>
    <main class="container-fluid py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
            <div>
                <h1 class="h3 mb-1">Ventas por sucursal</h1>
                <div class="text-muted">Peso e importe de todas las sucursales, excepto Matriz.</div>
            </div>
            <button type="button" class="btn btn-outline-secondary" onclick="window.print()">Imprimir</button>
        </div>

        <form method="get" class="row g-3 align-items-end filtros mb-4">
            <div class="col-sm-6 col-md-3">
                <label for="fecha1" class="form-label">Fecha inicial</label>
                <input type="date" class="form-control" id="fecha1" name="fecha1" value="<?php echo ventasGcpH($fecha1); ?>" required>
            </div>
            <div class="col-sm-6 col-md-3">
                <label for="fecha2" class="form-label">Fecha final</label>
                <input type="date" class="form-control" id="fecha2" name="fecha2" value="<?php echo ventasGcpH($fecha2); ?>" required>
            </div>
            <div class="col-sm-6 col-md-3">
                <label for="agrupacion" class="form-label">Agrupar por</label>
                <select class="form-select" id="agrupacion" name="agrupacion">
                    <option value="producto" <?php echo $agrupacion === 'producto' ? 'selected' : ''; ?>>Producto</option>
                    <option value="categoria" <?php echo $agrupacion === 'categoria' ? 'selected' : ''; ?>>Categoría</option>
                </select>
            </div>
            <div class="col-sm-6 col-md-3">
                <button type="submit" class="btn btn-primary w-100">Consultar</button>
            </div>
        </form>

        <?php if ($errorReporte !== '') { ?>
            <div class="alert alert-danger">No fue posible generar el reporte: <?php echo ventasGcpH($errorReporte); ?></div>
        <?php } elseif (!$sucursales) { ?>
            <div class="alert alert-warning">No hay sucursales activas para mostrar.</div>
        <?php } else { ?>
            <div class="table-responsive">
                <table class="table table-sm table-bordered table-hover reporte-tabla">
                    <thead class="table-light">
                        <tr>
                            <th rowspan="2" class="descripcion text-start"><?php echo $agrupacion === 'producto' ? 'Producto' : 'Categoría'; ?></th>
                            <?php foreach ($sucursales as $nombreSucursal) { ?>
                                <th colspan="2"><?php echo ventasGcpH($nombreSucursal); ?></th>
                            <?php } ?>
                            <th colspan="2">Total sucursales</th>
                        </tr>
                        <tr>
                            <?php foreach ($sucursales as $nombreSucursal) { ?>
                                <th>Peso</th><th>Venta</th>
                            <?php } ?>
                            <th>Peso</th><th>Venta</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$filas) { ?>
                            <tr><td colspan="<?php echo 3 + count($sucursales) * 2; ?>" class="text-center text-muted py-4">No hay ventas en el rango seleccionado.</td></tr>
                        <?php } ?>
                        <?php foreach ($filas as $fila) { ?>
                            <tr>
                                <th scope="row" class="descripcion"><?php echo ventasGcpH($fila['descripcion']); ?></th>
                                <?php foreach ($sucursales as $idSucursal => $nombreSucursal) {
                                    $dato = $fila['sucursales'][$idSucursal] ?? ['peso' => 0, 'venta' => 0];
                                ?>
                                    <td class="text-end"><?php echo number_format($dato['peso'], 3); ?></td>
                                    <td class="text-end">$<?php echo number_format($dato['venta'], 2); ?></td>
                                <?php } ?>
                                <td class="text-end fw-bold"><?php echo number_format($fila['peso'], 3); ?></td>
                                <td class="text-end fw-bold">$<?php echo number_format($fila['venta'], 2); ?></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                    <tfoot class="table-light fw-bold">
                        <tr>
                            <th class="descripcion">Totales</th>
                            <?php foreach ($sucursales as $idSucursal => $nombreSucursal) { ?>
                                <td class="text-end"><?php echo number_format($totalesSucursal[$idSucursal]['peso'], 3); ?></td>
                                <td class="text-end">$<?php echo number_format($totalesSucursal[$idSucursal]['venta'], 2); ?></td>
                            <?php } ?>
                            <td class="text-end"><?php echo number_format($totalPeso, 3); ?></td>
                            <td class="text-end">$<?php echo number_format($totalVenta, 2); ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php } ?>
    </main>
    <script src="../js/bootstrap.bundle.min.js"></script>
</body>
</html>
