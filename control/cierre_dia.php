<?php
// Initialize the session
session_start();

// Check if the user is logged in, if not then redirect him to login page
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    header("location: ../login/login.php");
    exit;
}

require_once "../functions/config.php";
require_once "../functions/sync_queue.php";
require_once "../functions/bitacora_helper.php";
date_default_timezone_set("America/Mexico_City");
// Define variables and initialize with empty values
$id_sucursal = $_SESSION["id_sucursal"];

function render_stock_bajo_cierre($link, $id_sucursal) {
    $id_sucursal = (int) $id_sucursal;
    $html = '';
    $stockBajo = [];
    $resEquivalencias = mysqli_query($link, "SHOW TABLES LIKE 'cc_equivalencias_productos'");
    $existeTablaEquivalencias = $resEquivalencias && mysqli_num_rows($resEquivalencias) > 0;
    if ($resEquivalencias) {
        mysqli_free_result($resEquivalencias);
    }
    $resLimiteStock = mysqli_query($link, "SHOW COLUMNS FROM cc_productos LIKE 'limite_stock'");
    $tieneLimiteStock = $resLimiteStock && mysqli_num_rows($resLimiteStock) > 0;
    if ($resLimiteStock) {
        mysqli_free_result($resLimiteStock);
    }

    if ($existeTablaEquivalencias) {
        $limiteStockSelect = $tieneLimiteStock ? "COALESCE(p.limite_stock, 5)" : "5";
        $sqlProductos = mysqli_query($link, "
            SELECT
                p.codigo AS codigo,
                p.descripcion AS descripcion,
                COALESCE(c.desc_categoria, '') AS categoria,
                p.almacen AS almacen,
                $limiteStockSelect AS limite_stock
            FROM cc_productos p
            LEFT JOIN cc_categorias c
                ON c.id_sucursal = p.id_sucursal
               AND c.id_categoria = p.id_categoria
            WHERE p.id_sucursal = $id_sucursal
              AND p.centralizar_almacen = 1
              AND p.almacen < $limiteStockSelect
              AND (
                    NOT EXISTS (
                        SELECT 1
                        FROM cc_equivalencias_productos eo
                        WHERE eo.id_sucursal = p.id_sucursal
                          AND eo.codigo_origen = p.codigo
                          AND eo.activo = 1
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM cc_equivalencias_productos ed
                        WHERE ed.id_sucursal = p.id_sucursal
                          AND ed.codigo_destino = p.codigo
                          AND ed.activo = 1
                    )
              )
        ");
    } else {
        $limiteStockSelect = $tieneLimiteStock ? "COALESCE(p.limite_stock, 5)" : "5";
        $sqlProductos = mysqli_query($link, "
            SELECT
                p.codigo AS codigo,
                p.descripcion AS descripcion,
                COALESCE(c.desc_categoria, '') AS categoria,
                p.almacen AS almacen,
                $limiteStockSelect AS limite_stock
            FROM cc_productos p
            LEFT JOIN cc_categorias c
                ON c.id_sucursal = p.id_sucursal
               AND c.id_categoria = p.id_categoria
            WHERE p.id_sucursal = $id_sucursal
              AND p.centralizar_almacen = 1
              AND p.almacen < $limiteStockSelect
        ");
    }

    while ($row = mysqli_fetch_assoc($sqlProductos)) {
        $row['tipo'] = 'Producto';
        $stockBajo[] = $row;
    }

    $sqlCategorias = mysqli_query($link, "
        SELECT
            CAST(id_categoria AS CHAR) AS codigo,
            desc_categoria AS descripcion,
            '' AS categoria,
            almacen,
            5 AS limite_stock
        FROM cc_categorias
        WHERE id_sucursal = $id_sucursal
          AND id_categoria IN (1, 2)
          AND almacen < 5
    ");

    while ($row = mysqli_fetch_assoc($sqlCategorias)) {
        $row['tipo'] = 'Categoría';
        $stockBajo[] = $row;
    }

    usort($stockBajo, function ($a, $b) {
        $cmp = (float) $a['almacen'] <=> (float) $b['almacen'];
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcmp((string) $a['tipo'], (string) $b['tipo']);
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcmp((string) $a['categoria'], (string) $b['categoria']);
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcmp((string) $a['descripcion'], (string) $b['descripcion']);
    });
    $stockBajo = array_slice($stockBajo, 0, 20);

    $html .= '<div class="col-12 d-flex justify-content-center">
        <table class="display w-70 mx-auto stock-bajo-tabla" style="width: 100%;">
            <thead>
                <tr>
                    <th>Tipo</th>
                    <th>Código/ID</th>
                    <th>Descripción</th>
                    <th>Categoría</th>
                    <th>Límite</th>
                    <th>Stock</th>
                </tr>
            </thead>
            <tbody>';

    $totalFilas = 0;
    foreach ($stockBajo as $row) {
        $totalFilas++;
        $html .= '<tr>
            <td>' . htmlspecialchars($row['tipo'], ENT_QUOTES, 'UTF-8') . '</td>
            <td>' . htmlspecialchars($row['codigo'], ENT_QUOTES, 'UTF-8') . '</td>
            <td>' . htmlspecialchars($row['descripcion'], ENT_QUOTES, 'UTF-8') . '</td>
            <td>' . htmlspecialchars($row['categoria'], ENT_QUOTES, 'UTF-8') . '</td>
            <td class="text-end">' . number_format((float) $row['limite_stock'], 3) . '</td>
            <td class="text-end">' . number_format((float) $row['almacen'], 3) . '</td>
        </tr>';
    }

    if ($totalFilas === 0) {
        $html .= '<tr><td colspan="6" class="text-center">Sin productos ni categorías con stock bajo</td></tr>';
    }

    $html .= '</tbody></table></div>';
    return $html;
}

if (isset($_POST['fecha_cierre'])) {
    $hora_ingreso = date('H:i:s');
    $fecha_ingreso = $_POST['fecha_cierre'];
    $comentarios = "";
    $estatus = 0;
    $id_usuario = $id_usuario_act = $_SESSION["id"];
    $fecha_act = date('Y-m-d');
    $hora_act = date('H:i:s');
    $fecha_act_cierre = 0;
    $hora_act_cierre = 0;
    $ejecutar_cierre = false;
    $cierre_lock_obtenido = false;
    $cierre_lock_name = 'cierre_dia_' . (int) $id_sucursal;

    $rowlock = mysqli_fetch_assoc(mysqli_query($link, "SELECT GET_LOCK('$cierre_lock_name', 10) AS cierre_lock"));
    if ((int) ($rowlock['cierre_lock'] ?? 0) !== 1) {
        echo '<script type="text/javascript">alert("Ya hay un cierre en proceso. Intente nuevamente en unos segundos.");</script>';
    } else {
        $cierre_lock_obtenido = true;
        $rowpendientes = mysqli_fetch_assoc(mysqli_query($link, "
            SELECT
                (SELECT COUNT(*) FROM cc_det_ventas WHERE id_sucursal = '$id_sucursal' AND estatus = 1 AND id_cierre = 0) +
                (SELECT COUNT(*) FROM cc_gastos WHERE id_sucursal = '$id_sucursal' AND estatus = 0 AND id_cierre = 0) +
                (SELECT COUNT(*) FROM cc_entradas WHERE id_sucursal = '$id_sucursal' AND estatus = 0 AND id_cierre = 0) +
                (SELECT COUNT(*) FROM cc_pagos_clientes WHERE id_sucursal = '$id_sucursal' AND estatus = 0 AND id_cierre = 0)
                AS total_pendientes"));
        if ((int) ($rowpendientes['total_pendientes'] ?? 0) <= 0) {
            echo '<script type="text/javascript">alert("No hay movimientos pendientes para cerrar. Es posible que el cierre ya se haya ejecutado.");</script>';
        } else {
            $ejecutar_cierre = true;
        }
    }

    if ($ejecutar_cierre) {
        // Validación de Bitácora de Cierre
        $tareas_cierre_val = cc_obtener_tareas_bitacora($link, (int)$id_sucursal, 'CIERRE');
        $respuestas_cierre_post = $_POST['bitacora_cierre_resp'] ?? [];
        $obs_cierre_post = trim($_POST['bitacora_cierre_obs'] ?? '');
        $nombre_resp_cierre = trim($_POST['bitacora_nombre_resp'] ?? ($_SESSION['nombre'] ?? 'Usuario'));
        $obs_tarea_cierre = $_POST['bitacora_cierre_obs_tarea'] ?? [];

        $falta_punto = false;
        $punto_faltante = "";
        if (!empty($tareas_cierre_val)) {
            foreach ($tareas_cierre_val as $tc) {
                if ((int)$tc['requerido'] === 1) {
                    $idTc = (int)$tc['id_tarea'];
                    if (!isset($respuestas_cierre_post[$idTc]) || trim((string)$respuestas_cierre_post[$idTc]) === '') {
                        $falta_punto = true;
                        $punto_faltante = $tc['tarea'];
                        break;
                    }
                }
            }
        }

        if ($falta_punto) {
            $ejecutar_cierre = false;
            echo '<script type="text/javascript">alert("No se puede ejecutar el cierre: Falta responder el punto de bitácora de cierre: ' . addslashes($punto_faltante) . '");</script>';
        }
    }

    if ($ejecutar_cierre) {
    $rowcierre = mysqli_fetch_assoc(mysqli_query($link, "SELECT max(id_cierre) as id_cierre FROM cc_cierre WHERE id_sucursal = '$id_sucursal'"));
    $id_cierre = $rowcierre['id_cierre'];
    if ($id_cierre == null) {
        $id_cierre = 1;
    } else {
        $id_cierre = $ultimo_cierre = $id_cierre + 1;
    }

    // Guardar Bitácora de Cierre vinculada a este cierre
    $respuestas_formateadas_cierre = [];
    foreach ($respuestas_cierre_post as $idTarea => $respVal) {
        $idT = (int) $idTarea;
        $respuestas_formateadas_cierre[$idT] = [
            'tarea_nombre' => trim($_POST['bitacora_tarea_nombre'][$idT] ?? ''),
            'respuesta' => strtoupper(trim($respVal)),
            'observacion' => trim($obs_tarea_cierre[$idT] ?? '')
        ];
    }
    if (!empty($respuestas_formateadas_cierre)) {
        cc_guardar_bitacora(
            $link,
            (int) $id_sucursal,
            'CIERRE',
            $fecha_ingreso,
            $hora_ingreso,
            (int) $id_usuario,
            $nombre_resp_cierre,
            $respuestas_formateadas_cierre,
            $obs_cierre_post,
            (int) $id_cierre
        );
    }

    $exito = "S";
    $sql = "INSERT INTO cc_cierre (id_sucursal, id_cierre, clave, importe, comentarios, estatus, id_usuario, fecha_ingreso, hora_ingreso, id_usuario_act, fecha_act, hora_act) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    for ($i = 1; $i <= 9; $i++) {
        if ($stmt = mysqli_prepare($link, $sql)) {
            // Bind variables to the prepared statement as parameters
            $importe = $_POST['clave_' . strval($i)];
            $clave = $i;
            mysqli_stmt_bind_param($stmt, "iiidsiissiii", $id_sucursal, $id_cierre, $clave, $importe, $comentarios, $estatus, $id_usuario, $fecha_ingreso, $hora_ingreso, $id_usuario_act, $fecha_act_cierre, $hora_act_cierre);
            if (mysqli_stmt_execute($stmt)) {
                cc_sync_enqueue($link, $id_sucursal, 'cierre', 'upsert', [
                    'id_cierre' => (int) $id_cierre,
                    'clave' => (int) $clave,
                ], [
                    'tabla' => 'cc_cierre',
                ]);
            } else {
                $exito = 'N';
            }
        }
    }

    //Insertar saldos de clientes
    $sqlclientes = mysqli_query($link,
            "SELECT  a.id_cliente, b.efectivo_hoy as saldo
                FROM cc_clientes AS a
                JOIN cc_saldos_clientes AS b
                ON a.id_sucursal = b.id_sucursal AND a.id_cliente = b.id_cliente
                WHERE a.id_sucursal = $id_sucursal AND activo = 1 and b.efectivo_hoy >= 100");
    $sql = "INSERT INTO cc_cierre_clientes (id_sucursal, id_cierre, id_cliente, saldo, id_usuario, fecha_ingreso, hora_ingreso, id_usuario_act, fecha_act, hora_act) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    while ($rowcte = mysqli_fetch_assoc($sqlclientes)) {
        if ($stmt = mysqli_prepare($link, $sql)) {
            $id_cliente = $rowcte['id_cliente'];
            $saldo = $rowcte['saldo'];
            mysqli_stmt_bind_param($stmt, "iiidississ", $id_sucursal, $id_cierre, $id_cliente, $saldo, $id_usuario, $fecha_ingreso, $hora_ingreso, $id_usuario_act, $fecha_act, $hora_act);
            if (mysqli_stmt_execute($stmt)) {
                cc_sync_enqueue($link, $id_sucursal, 'cierre_cliente', 'upsert', [
                    'id_cierre' => (int) $id_cierre,
                    'id_cliente' => (int) $id_cliente,
                ], [
                    'tabla' => 'cc_cierre_clientes',
                ]);
            } else {
                $exito = 'N';
            }
        }
    }

    // Asegurar que productos con centralización de categoría (CAT) no mantengan stock individual
    mysqli_query($link, "UPDATE cc_productos SET almacen = 0.000 WHERE id_sucursal = $id_sucursal AND centralizar_almacen = 2 AND almacen <> 0");

    // Insertar snapshot de stock de productos y categorias (Base de datos ligera: almacen <> 0)
    mysqli_query($link, "CREATE TABLE IF NOT EXISTS `cc_cierre_stock` (
        `id_cierre_stock` int(11) NOT NULL AUTO_INCREMENT,
        `id_sucursal` int(11) NOT NULL,
        `id_cierre` int(11) NOT NULL,
        `tipo` enum('PRODUCTO','CATEGORIA') NOT NULL,
        `codigo` varchar(20) NOT NULL,
        `descripcion` varchar(150) NOT NULL,
        `id_categoria` int(11) DEFAULT 0,
        `desc_categoria` varchar(100) DEFAULT '',
        `centraliza` varchar(50) DEFAULT '',
        `stock` decimal(10,3) NOT NULL DEFAULT 0.000,
        `precio_compra` decimal(10,2) NOT NULL DEFAULT 0.00,
        `total` decimal(12,2) NOT NULL DEFAULT 0.00,
        `fecha_ingreso` date NOT NULL,
        `hora_ingreso` time NOT NULL,
        `id_usuario` int(11) NOT NULL,
        PRIMARY KEY (`id_cierre_stock`),
        KEY `idx_cierre_stock_busqueda` (`id_sucursal`,`id_cierre`,`tipo`),
        KEY `idx_cierre_stock_fecha` (`id_sucursal`,`fecha_ingreso`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_spanish_ci;");

    $sqlStockProductos = mysqli_query($link, "
        SELECT
            p.codigo,
            p.descripcion,
            p.almacen,
            p.id_categoria,
            COALESCE(c.desc_categoria, '') AS desc_categoria,
            COALESCE(ca.descripcion_corta, '') AS centraliza,
            COALESCE(eq.precio_compra_origen, p.precio_compra, 0) AS precio_compra
        FROM cc_productos p
        LEFT JOIN cc_categorias c
            ON c.id_sucursal = p.id_sucursal
           AND c.id_categoria = p.id_categoria
        LEFT JOIN cc_claves ca
            ON ca.nombre_clave = 'CENTRALIZAR_ALMACEN'
           AND ca.clave = p.centralizar_almacen
        LEFT JOIN (
            SELECT
                e.id_sucursal,
                e.codigo_destino,
                AVG(po.precio_compra) AS precio_compra_origen
            FROM cc_equivalencias_productos e
            INNER JOIN cc_productos po
                ON po.id_sucursal = e.id_sucursal
               AND po.codigo = e.codigo_origen
            WHERE e.activo = 1
            GROUP BY e.id_sucursal, e.codigo_destino
        ) eq
            ON eq.id_sucursal = p.id_sucursal
           AND eq.codigo_destino = p.codigo
        WHERE p.id_sucursal = $id_sucursal
          AND p.almacen <> 0
          AND (p.centralizar_almacen = 1 OR p.centralizar_almacen IS NULL OR p.centralizar_almacen = 0)
        ORDER BY c.desc_categoria, p.descripcion
    ");

    $sqlInsertStock = "INSERT INTO cc_cierre_stock (id_sucursal, id_cierre, tipo, codigo, descripcion, id_categoria, desc_categoria, centraliza, stock, precio_compra, total, fecha_ingreso, hora_ingreso, id_usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    if ($stmtStock = mysqli_prepare($link, $sqlInsertStock)) {
        $tipoStockProd = 'PRODUCTO';
        while ($rowsp = mysqli_fetch_assoc($sqlStockProductos)) {
            $codProd = (string) $rowsp['codigo'];
            $descProd = (string) $rowsp['descripcion'];
            $idCatProd = (int) ($rowsp['id_categoria'] ?? 0);
            $descCatProd = (string) ($rowsp['desc_categoria'] ?? '');
            $centProd = (string) ($rowsp['centraliza'] ?? '');
            $stockProd = (float) $rowsp['almacen'];
            $costoProd = (float) $rowsp['precio_compra'];
            $totalProd = $stockProd < 0 ? 0 : round($stockProd * $costoProd, 2);

            mysqli_stmt_bind_param($stmtStock, "iisssissdddssi",
                $id_sucursal,
                $id_cierre,
                $tipoStockProd,
                $codProd,
                $descProd,
                $idCatProd,
                $descCatProd,
                $centProd,
                $stockProd,
                $costoProd,
                $totalProd,
                $fecha_ingreso,
                $hora_ingreso,
                $id_usuario
            );
            if (mysqli_stmt_execute($stmtStock)) {
                cc_sync_enqueue($link, $id_sucursal, 'cierre_stock', 'upsert', [
                    'id_cierre' => (int) $id_cierre,
                    'tipo' => $tipoStockProd,
                    'codigo' => $codProd,
                ], [
                    'tabla' => 'cc_cierre_stock',
                ]);
            }
        }

        // Categorias con stock
        $sqlStockCategorias = mysqli_query($link, "
            SELECT
                c.id_categoria,
                c.desc_categoria,
                c.almacen,
                COALESCE(c.precio, 0) AS precio
            FROM cc_categorias c
            WHERE c.id_sucursal = $id_sucursal
              AND c.almacen <> 0
            ORDER BY c.desc_categoria
        ");

        $tipoStockCat = 'CATEGORIA';
        $centralizaCat = '';
        while ($rowsc = mysqli_fetch_assoc($sqlStockCategorias)) {
            $codCat = (string) $rowsc['id_categoria'];
            $descCat = (string) $rowsc['desc_categoria'];
            $idCatVal = (int) $rowsc['id_categoria'];
            $stockCat = (float) $rowsc['almacen'];
            $costoCat = (float) $rowsc['precio'];
            $totalCat = $stockCat < 0 ? 0 : round($stockCat * $costoCat, 2);

            mysqli_stmt_bind_param($stmtStock, "iisssissdddssi",
                $id_sucursal,
                $id_cierre,
                $tipoStockCat,
                $codCat,
                $descCat,
                $idCatVal,
                $descCat,
                $centralizaCat,
                $stockCat,
                $costoCat,
                $totalCat,
                $fecha_ingreso,
                $hora_ingreso,
                $id_usuario
            );
            if (mysqli_stmt_execute($stmtStock)) {
                cc_sync_enqueue($link, $id_sucursal, 'cierre_stock', 'upsert', [
                    'id_cierre' => (int) $id_cierre,
                    'tipo' => $tipoStockCat,
                    'codigo' => $codCat,
                ], [
                    'tabla' => 'cc_cierre_stock',
                ]);
            }
        }
        mysqli_stmt_close($stmtStock);
    }

    if ($exito == 'N') {
        echo '<script type="text/javascript">alert("No se pudo almacenar el cierre");</script>';
    } else {
        $estatus = 3;
        $update1 = mysqli_query($link, "UPDATE cc_det_ventas SET "
                        . "estatus='$estatus', id_cierre=$id_cierre, "
                        . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                        . "WHERE id_sucursal='$id_sucursal' and estatus = 1 and id_cierre = 0")
                or die(mysqli_error());
        $update2 = mysqli_query($link, "UPDATE cc_gastos SET "
                        . "estatus='$estatus', id_cierre=$id_cierre, "
                        . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                        . "WHERE id_sucursal='$id_sucursal' and estatus = 0 and id_cierre = 0")
                or die(mysqli_error());
        $update3 = mysqli_query($link, "UPDATE cc_entradas SET "
                        . "estatus='$estatus', id_cierre=$id_cierre, "
                        . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                        . "WHERE id_sucursal='$id_sucursal' and estatus = 0 and id_cierre = 0")
                or die(mysqli_error());
        $update4 = mysqli_query($link, "UPDATE cc_pagos_clientes SET "
                        . "estatus='$estatus', id_cierre=$id_cierre, "
                        . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                        . "WHERE id_sucursal='$id_sucursal' and estatus = 0 and id_cierre = 0")
                or die(mysqli_error());
        mysqli_query($link, "UPDATE cc_produccion SET "
                        . "id_cierre=$id_cierre, "
                        . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                        . "WHERE id_sucursal='$id_sucursal' and estatus = 1 and id_cierre = 0");

        cc_sync_enqueue_cierre_movimientos($link, (int) $id_sucursal, (int) $id_cierre, (int) $estatus);
    }
    }

    if ($cierre_lock_obtenido) {
        mysqli_query($link, "SELECT RELEASE_LOCK('$cierre_lock_name')");
    }
}

if (isset($_POST['fecha'])) {
    $fecha = $_POST['fecha'];
} else {
    $fecha = date('Y-m-d');
}

$tareas_cierre = cc_obtener_tareas_bitacora($link, (int)$id_sucursal, 'CIERRE');
$registro_cierre_existente = cc_obtener_registro_bitacora($link, (int)$id_sucursal, 'CIERRE', $fecha);
$bitacora_cierre_completada = ($registro_cierre_existente !== null && !empty($registro_cierre_existente['respuestas']));

$estatus = $totalv = $totalc = $efectivo = $entrada_efectivo = $salida_efectivo = $a_cuenta = $a_cuenta_efectivo = $a_cuenta_bancario = $a_cuenta_venta_efectivo = 0;

$total_venta = 0;
$sql = "
    SELECT
        MAX(b.fecha_ingreso),
        SUM(ROUND(b.cantidad * b.precio_venta, 2)) AS totalv,
        SUM(CASE WHEN (a.id_cliente = 0 OR a.id_cliente IS NULL) AND a.tipo_pago = 1 AND NOT EXISTS (SELECT 1 FROM cc_ventas_pagos px WHERE px.id_sucursal=a.id_sucursal AND px.id_venta=a.id_venta) THEN ROUND(b.cantidad*b.precio_venta,2) ELSE 0 END) + (SELECT COALESCE(SUM(vp.importe),0) FROM cc_ventas_pagos vp INNER JOIN cc_det_ventas dv ON dv.id_sucursal=vp.id_sucursal AND dv.id_venta=vp.id_venta WHERE dv.id_sucursal='$id_sucursal' AND dv.estatus=1 AND dv.id_cierre=0 AND (dv.id_cliente = 0 OR dv.id_cliente IS NULL) AND EXISTS (SELECT 1 FROM cc_ventas va WHERE va.id_sucursal=vp.id_sucursal AND va.id_venta=vp.id_venta AND va.estatus <> 2) AND vp.tipo_pago=1) AS clave1,
        SUM(CASE WHEN a.tipo_pago = 2 AND NOT EXISTS (SELECT 1 FROM cc_ventas_pagos px WHERE px.id_sucursal=a.id_sucursal AND px.id_venta=a.id_venta) THEN ROUND(b.cantidad*b.precio_venta,2) ELSE 0 END) + (SELECT COALESCE(SUM(vp.importe),0) FROM cc_ventas_pagos vp INNER JOIN cc_det_ventas dv ON dv.id_sucursal=vp.id_sucursal AND dv.id_venta=vp.id_venta WHERE dv.id_sucursal='$id_sucursal' AND dv.estatus=1 AND dv.id_cierre=0 AND EXISTS (SELECT 1 FROM cc_ventas va WHERE va.id_sucursal=vp.id_sucursal AND va.id_venta=vp.id_venta AND va.estatus <> 2) AND vp.tipo_pago=2) AS clave8,
	SUM(CASE WHEN a.tipo_pago = 3 AND NOT EXISTS (SELECT 1 FROM cc_ventas_pagos px WHERE px.id_sucursal=a.id_sucursal AND px.id_venta=a.id_venta) THEN ROUND(b.cantidad*b.precio_venta,2) ELSE 0 END) + (SELECT COALESCE(SUM(vp.importe),0) FROM cc_ventas_pagos vp INNER JOIN cc_det_ventas dv ON dv.id_sucursal=vp.id_sucursal AND dv.id_venta=vp.id_venta WHERE dv.id_sucursal='$id_sucursal' AND dv.estatus=1 AND dv.id_cierre=0 AND EXISTS (SELECT 1 FROM cc_ventas va WHERE va.id_sucursal=vp.id_sucursal AND va.id_venta=vp.id_venta AND va.estatus <> 2) AND vp.tipo_pago=3) AS clave9,
	SUM(CASE WHEN a.id_cliente > 0 THEN ROUND(b.cantidad * b.precio_venta, 2) END) AS clave4,
	SUM(CASE WHEN a.id_cliente > 0 AND a.tipo_pago = 1 AND NOT EXISTS (SELECT 1 FROM cc_ventas_pagos px WHERE px.id_sucursal=a.id_sucursal AND px.id_venta=a.id_venta) THEN ROUND(b.cantidad*b.precio_venta,2) ELSE 0 END) + (SELECT COALESCE(SUM(vp.importe),0) FROM cc_ventas_pagos vp INNER JOIN cc_det_ventas dv ON dv.id_sucursal=vp.id_sucursal AND dv.id_venta=vp.id_venta WHERE dv.id_sucursal='$id_sucursal' AND dv.estatus=1 AND dv.id_cierre=0 AND dv.id_cliente>0 AND EXISTS (SELECT 1 FROM cc_ventas va WHERE va.id_sucursal=vp.id_sucursal AND va.id_venta=vp.id_venta AND va.estatus <> 2) AND vp.tipo_pago=1) AS clave4_efectivo
    FROM
        cc_det_ventas AS a
    INNER JOIN cc_ventas AS b
    ON
        a.id_sucursal = b.id_sucursal AND a.id_venta = b.id_venta "
        . " where a.id_sucursal = '$id_sucursal' and a.estatus = 1 and a.id_cierre = 0 and b.estatus = 0";
$sqlventa = mysqli_query($link, $sql);
$row_venta = mysqli_fetch_assoc($sqlventa);

$val_claves = array();
for ($i = 0; $i <= 9; $i++) {
    $val_claves[$i] = 0;
}
//efectivo
if (isset($row_venta['clave1'])) {
    $val_claves[1] = $row_venta['clave1'];
}
//Transferencia
if (isset($row_venta['clave8'])) {
    $val_claves[8] = $row_venta['clave8'];
}
//Tarjeta
if (isset($row_venta['clave9'])) {
    $val_claves[9] = $row_venta['clave9'];
}

// A cuenta (venta a clientes)
if (isset($row_venta['clave4'])) {
    $val_claves[4] = $row_venta['clave4'];
}
if (isset($row_venta['clave4_efectivo'])) {
    $a_cuenta_venta_efectivo = $row_venta['clave4_efectivo'];
}

if (isset($row_venta['totalv'])) {
    $totalv = $row_venta['totalv'];
}

if (isset($row_venta['total_venta'])) {
    $efectivo = $row_venta['total_venta'];
}

if (isset($row_venta['total_clientes'])) {
    $a_cuenta = $row_venta['total_clientes'];
}

//Salida efectivo
$sqlgastos = mysqli_query($link, "SELECT sum(ROUND(a.cantidad * a.precio,2)) AS total_gastos "
        . "FROM cc_gastos as a "
        . "WHERE a.id_sucursal = '$id_sucursal' and a.estatus = 0 and a.id_cierre = 0;");
$row_gastos = mysqli_fetch_assoc($sqlgastos);
if (isset($row_gastos['total_gastos'])) {
    $salida_efectivo = $row_gastos['total_gastos'];
    $val_claves[3] = $row_gastos['total_gastos'];
}

//Entrada efectivo
$sqlentradas = mysqli_query($link, "SELECT sum(ROUND(a.cantidad * a.precio,2)) AS total_entradas "
        . "FROM cc_entradas as a "
        . "WHERE a.id_sucursal = '$id_sucursal' and a.estatus = 0 and a.id_cierre = 0;");
$row_entradas = mysqli_fetch_assoc($sqlentradas);
if (isset($row_entradas['total_entradas'])) {
    $val_claves[2] = $row_entradas['total_entradas'];
}


$sqlpagos = mysqli_query($link, "SELECT sum(a.importe) total_pagos "
        . "FROM cc_pagos_clientes as a "
        . "WHERE a.id_sucursal = '$id_sucursal' and a.estatus = 0 and a.id_cierre = 0 and tipo_pago = 1;");
$row_pagos = mysqli_fetch_assoc($sqlpagos);
if (isset($row_pagos['total_pagos']))
    $a_cuenta_efectivo = $row_pagos['total_pagos'];

$sqlpagos_bancario = mysqli_query($link, "
        SELECT
	SUM(CASE WHEN a.tipo_pago = 1 THEN a.importe END) AS efectivo,
	SUM(CASE WHEN a.tipo_pago = 2 THEN a.importe END) AS transferencia,
	SUM(CASE WHEN a.tipo_pago = 3 THEN a.importe END) AS tarjeta 
        FROM cc_pagos_clientes as a  "
        . " WHERE a.id_sucursal = '$id_sucursal' and a.estatus = 0 and a.id_cierre = 0;");
$row_pagos_bancario = mysqli_fetch_assoc($sqlpagos_bancario);
//
if (isset($row_pagos_bancario['efectivo']))
    $val_claves[5] = $row_pagos_bancario['efectivo'];
if (isset($row_pagos_bancario['transferencia']))
    $val_claves[6] = $row_pagos_bancario['transferencia'];
if (isset($row_pagos_bancario['tarjeta']))
    $val_claves[7] = $row_pagos_bancario['tarjeta'];

$totalc = $val_claves[1] + $val_claves[2] + $val_claves[5] - $val_claves[3]
?>
<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Carnicerías "EL Cinco"">
        <meta name="author" content="Gerardo Bautista">
        <link rel="shortcut icon" href="../img/logo_1.png">
        <title>Reporte de caja</title>

        <script src="../js/jquery-3.5.1.js"></script>
        <script src="../js/jquery-ui.js"></script>
        <script src="../js/jquery.dataTables.min.js"></script>
        <script src="../js/sum().js"></script>
        <script src="../js/jquery.jeditable.js" type="text/javascript"></script>
        <script src="../js/jquery.dataTables.editable.js" type="text/javascript"></script>
        <script src="../js/jquery.jeditable.js" type="text/javascript"></script>
        <script src="../js/jquery.validate.js" type="text/javascript"></script>
        <script src="../js/gijgo.min.js" type="text/javascript"></script>




        <style>
            @import "../css/bootstrap.css";
            .spinner-overlay {
                position: fixed;
                top: 0;
                left: 0;
                width: 100%;
                height: 100%;
                background-color: rgba(0, 0, 0, 0.5);
                display: flex;
                justify-content: center;
                align-items: center;
                z-index: 9999;
            }
            .hidden {
                display: none !important;
            }
            .card {
                margin-top: 20px;
            }
            .w-70 {
                width: 70% !important;
            }
        </style>


        <!-- Custom styles for this template -->
        <link href="../css/navbar.css" rel="stylesheet">
        <link href="../css/jquery.dataTables.min.css" rel="stylesheet">
        <link href="../css/gijgo.min.css" rel="stylesheet" type="text/css" />

    </head>
    <body>
        <main>
            <div class="container">
                <?php require_once "../components/nav.php" ?>
                <div>
                    <div class="bg-light p-4 rounded ">
                        <div class="col-sm-8 mx-auto">
                            <h1 class="text-center">Reporte caja</h1>
                        </div>
                        <br>
                        <br>
                        <form class="row g-3 needs-validation" action="#" method="post" novalidate>
                            <div class="row g-3">
                                <div class="col-6">
                                    <label for="Fecha" class="form-label">Seleccione la fecha:</label>
                                    <input name="fecha" id="datepicker" width="276" autocomplete="off" readonly="" value="<?php echo $fecha ?>"/>
                                </div>
                            </div>
                            <div class="col-12 text-center" >
                                <input class="btn btn-primary black bg-silver" type="submit" value="Buscar" id="buscar_fecha">
                            </div>
                            <div class="col-12 text-center">
                                <div id="resultado" class="card mt-4 hidden">
                                    <div class="card-header">
                                        Resultado del respaldo
                                    </div>
                                    <div class="card-body">
                                        <p id="resultadoTexto"></p>
                                    </div>
                                </div>
                            </div>
                        </form>
                        <br>
                        <div class="table-responsive">
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Ventas editadas</h5>
                                </div>
                            </div>
                            <table id="ventas0" class="display" style="width:100%" >
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Fecha</th>
                                        <th>Hora</th>
                                        <th>Código</th>
                                        <th>Descripción</th>
                                        <th>Cliente</th>
                                        <th>Precio V</th>
                                        <th>Cantidad</th>
                                        <th>Imp V</th>
                                        <th>Usuario</th>
                                    </tr>
                                </thead>
                                <?php
                                $fecha1 = $fecha2 = date('Y-m-d');
                                $id_categoria = '0';
                                $sqlventas = mysqli_query($link, "SELECT a.id_venta,a.fecha_ingreso,a.hora_ingreso,b.codigo,b.precio_compra,b.precio_venta,b.cantidad,"
                                        . "round(b.precio_compra * b.cantidad,2) as importec, round(b.precio_venta * b.cantidad,2) as importev, a.id_cliente, b.id_consecutivo,b.estatus,b.id_usuario "
                                        . "FROM cc_det_ventas as a inner join cc_ventas as b on a.id_sucursal = b.id_sucursal and a.id_venta = b.id_venta "
                                        . "WHERE a.id_sucursal = '$id_sucursal' and a.estatus in (1) and a.id_cierre in (0) and b.id_usuario_act > 0 "
                                        . " order by a.id_venta DESC");

                                $renglon = $ganancia = 0;
                                while ($rowc = mysqli_fetch_assoc($sqlventas)) {
                                    $renglon = $renglon + 1;
                                    //$sqlcatalogo = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_catalogos where nombre_clave = 'ROL' and id_clave =" . $rowp['rol']));
                                    $producto = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_productos where id_sucursal = '$id_sucursal' and codigo =" . $rowc['codigo']));
                                    $cliente = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_clientes where id_sucursal = '$id_sucursal' and id_cliente =" . $rowc['id_cliente']));
                                    $usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users where id =" . $rowc['id_usuario']));
                                    if ($id_categoria == '0' or ($producto['id_categoria'] == $id_categoria)) {
                                        if (empty($cliente)) {
                                            $nombre_cliente = '';
                                        } else {
                                            $nombre_cliente = $cliente['nombre'] . ' ' . $cliente['apellido_paterno'];
                                        }
                                        if ($rowc['estatus'] == 2) {
                                            $estatus = "C";
                                            $importeV = 0;
                                        } else {
                                            $estatus = "N";
                                            $importeV = $rowc['importev'];
                                        }

                                        echo '
                                    <tr id="fila' . $renglon . '">
                                        <td>' . $rowc['id_venta'] . '</td>
                                        <td>' . $rowc['fecha_ingreso'] . '</td>
                                        <td>' . $rowc['hora_ingreso'] . '</td>
                                        <td>' . $rowc['codigo'] . '</td>
                                        <td>' . $producto['descripcion'] . '</td>    
                                        <td>' . $nombre_cliente . '</td>
                                        <td>' . $rowc['precio_venta'] . '</td>
                                        <td>' . $rowc['cantidad'] . '</td>
                                        <td>' . $importeV . '</td>
                                        <td>' . $usuario['username'] . '</td>
                                    </tr>
                                        ';
                                    }
                                }
                                ?>  
                            </table>
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Gastos</h5>
                                </div>
                            </div>
                            <table id="gastos0" class="display w-70 mx-auto">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Descripción</th>
                                        <th>Saldo</th>
                                    </tr>
                                </thead>
                                <?php
                                $sqlgastos = mysqli_query($link,
                                        "SELECT
                                        a.id_gasto,
                                        a.descripcion,
                                        a.precio,
                                        a.cantidad
                                    FROM
                                        cc_gastos as a
                                    WHERE
                                        a.id_sucursal = $id_sucursal AND a.estatus = 0 AND a.id_cierre = 0");
                                $totalg = 0;
                                while ($rowgas = mysqli_fetch_assoc($sqlgastos)) {
                                    //$sqlcatalogo = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_catalogos where nombre_clave = 'ROL' and id_clave =" . $rowp['rol']));
                                    //$producto = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_productos where id_sucursal = '$id_sucursal' and codigo =" . $rowc['codigo']));
                                    //$cliente = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_clientes where id_sucursal = '$id_sucursal' and id_cliente =" . $rowc['id_cliente']));
                                    //$usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users where id =" . $rowc['id_usuario']));
                                    echo '
                                    <tr id="">
                                        <td>' . $rowgas['id_gasto'] . '</td>
                                        <td>' . $rowgas['descripcion'] . '</td>
                                        <td>' . $rowgas['precio'] . '</td>
                                    </tr>
                                        ';
                                    $totalg = $totalg + $rowgas['precio'];
                                }
                                ?>
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th id="total_gastos">Total</th>
                                        <th><?php echo number_format($totalg, 2) ?></th>
                                    </tr>
                                </tfoot>
                            </table>  
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Entradas</h5>
                                </div>
                            </div>
                            <table id="entradas0" class="display w-70 mx-auto">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Descripción</th>
                                        <th>Saldo</th>
                                    </tr>
                                </thead>
                                <?php
                                $sqlentradas = mysqli_query($link,
                                        "SELECT
                                        a.id_entrada,
                                        a.descripcion,
                                        ROUND(a.cantidad * a.precio, 2) AS importe
                                    FROM
                                        cc_entradas as a
                                    WHERE
                                        a.id_sucursal = $id_sucursal AND a.estatus = 0 AND a.id_cierre = 0");
                                $totale = 0;
                                while ($rowent = mysqli_fetch_assoc($sqlentradas)) {
                                    echo '
                                    <tr id="">
                                        <td>' . $rowent['id_entrada'] . '</td>
                                        <td>' . $rowent['descripcion'] . '</td>
                                        <td>' . $rowent['importe'] . '</td>
                                    </tr>
                                        ';
                                    $totale = $totale + $rowent['importe'];
                                }
                                ?>
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th id="total_entradas">Total</th>
                                        <th><?php echo number_format($totale, 2) ?></th>
                                    </tr>
                                </tfoot>
                            </table>
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Clientes con saldo</h5>
                                </div>
                            </div>
                            <table id="clientes0" class="display w-70 mx-auto">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Cliente</th>
                                        <th>Saldo</th>
                                    </tr>
                                </thead>
                                <?php
                                $sqlclientes = mysqli_query($link,
                                        "SELECT
                                        a.id_cliente,
                                        a.nombre,
                                        a.apellido_paterno,
                                        b.efectivo_hoy
                                    FROM
                                        cc_clientes AS a
                                    JOIN cc_saldos_clientes AS b
                                    ON
                                        a.id_sucursal = b.id_sucursal AND a.id_cliente = b.id_cliente
                                    WHERE
                                        a.id_sucursal = $id_sucursal AND a.activo = 1 and b.efectivo_hoy >= 100");

                                while ($rowcte = mysqli_fetch_assoc($sqlclientes)) {
                                    //$sqlcatalogo = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_catalogos where nombre_clave = 'ROL' and id_clave =" . $rowp['rol']));
                                    //$producto = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_productos where id_sucursal = '$id_sucursal' and codigo =" . $rowc['codigo']));
                                    //$cliente = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_clientes where id_sucursal = '$id_sucursal' and id_cliente =" . $rowc['id_cliente']));
                                    //$usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users where id =" . $rowc['id_usuario']));


                                    $nombre_cliente = $rowcte['nombre'] . ' ' . $rowcte['apellido_paterno'];
                                    echo '
                                    <tr id="fila' . $renglon . '">
                                        <td>' . $rowcte['id_cliente'] . '</td>
                                        <td>' . $nombre_cliente . '</td>
                                        <td>' . $rowcte['efectivo_hoy'] . '</td>
                                    </tr>
                                        ';
                                }
                                ?>
                            </table>    

                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Resumen</h5>
                                </div>
                            </div>
                            <div class="table-responsive" id="cierr0">
                                <table id="cierre0" class="display" style="width:50%" >
                                    <thead>
                                        <tr>
                                            <th>Descripción</th>
                                            <th>Importe</th>
                                        </tr>
                                    </thead>


                                    <?php
                                    $sqlclaves = mysqli_query($link, "SELECT * FROM `cc_claves` WHERE nombre_clave = 'CIERRE' ORDER BY orden");
                                    while ($rowclave = mysqli_fetch_assoc($sqlclaves)) {
                                        echo'
                                        <tr class="read_only" id="' . $rowclave['clave'] . '">
                                            <td>' . $rowclave['descripcion'] . '</td>
                                            <td class="read_only">' . $val_claves[$rowclave['clave']] . '</td>
                                        </tr>
                                            ';
                                    }
                                    ?>
                                    <tfoot>
                                        <tr>
                                            <th id="total_gasto">Dinero en caja</th>
                                            <th><?php echo $totalc ?></th>
                                        </tr>
                                    </tfoot>
                                </table> 
                            </div>
                            <br>
                            <form  action="#" method="post" novalidate id="form_cierre">
                                <input type="hidden" name="fecha_cierre" id="fecha_cierre" value="<?php echo $fecha ?>">
                                <?php
                                $sqlclaves = mysqli_query($link, "SELECT * FROM `cc_claves` WHERE nombre_clave = 'CIERRE' ORDER BY orden");
                                while ($rowclave = mysqli_fetch_assoc($sqlclaves)) {
                                    echo'
                            <input type="hidden" name="clave_' . $rowclave['clave'] . '" id="clave_' . $rowclave['clave'] . '" value="' . $val_claves[$rowclave['clave']] . '">';
                                }
                                ?>

                                <div class="card shadow-sm border-0 my-4" id="seccion_bitacora_cierre">
                                    <div class="card-header bg-dark text-white d-flex flex-wrap justify-content-between align-items-center py-2 px-3">
                                        <div>
                                            <h5 class="mb-0 fw-bold">
                                                <i class="bi bi-moon-stars-fill text-warning me-2"></i>BITÁCORA DE CIERRE DEL DÍA
                                            </h5>
                                            <small class="text-white-50">Obligatorio: Verifique el cumplimiento de todas las tareas y medidas de seguridad antes de cerrar la caja.</small>
                                        </div>
                                        <div>
                                            <button type="button" class="btn btn-sm btn-outline-light fw-bold" id="btnMarcarTodoCierreSi">
                                                <i class="bi bi-check2-all me-1"></i> Marcar TODOS como "CUMPLE: SÍ"
                                            </button>
                                        </div>
                                    </div>
                                    <div class="card-body bg-light p-3">
                                        <?php if ($bitacora_cierre_completada): ?>
                                            <div class="alert alert-success d-flex align-items-center py-2 px-3 mb-3">
                                                <i class="bi bi-check-circle-fill fs-4 text-success me-2"></i>
                                                <div class="small">
                                                    <strong>Bitácora de Cierre ya registrada:</strong> Completada por <strong><?php echo htmlspecialchars($registro_cierre_existente['nombre_usuario']); ?></strong> a las <strong><?php echo htmlspecialchars($registro_cierre_existente['hora']); ?></strong>.
                                                </div>
                                            </div>
                                        <?php endif; ?>

                                        <div class="row g-2 mb-3">
                                            <div class="col-md-6">
                                                <label class="form-label fw-bold small text-dark mb-1">Nombre del Responsable de Cierre:</label>
                                                <input type="text" name="bitacora_nombre_resp" class="form-control form-control-sm fw-semibold"
                                                    value="<?php echo htmlspecialchars($registro_cierre_existente['nombre_usuario'] ?? ($_SESSION['nombre'] ?? 'Usuario')); ?>" required>
                                            </div>
                                        </div>

                                        <?php if (empty($tareas_cierre)): ?>
                                            <div class="alert alert-info small py-2">
                                                No hay tareas de cierre configuradas para esta sucursal.
                                            </div>
                                        <?php else: ?>
                                            <div class="row g-2">
                                                <?php foreach ($tareas_cierre as $tc): ?>
                                                    <?php
                                                    $idTc = (int) $tc['id_tarea'];
                                                    $respTcVal = $registro_cierre_existente['respuestas'][$idTc]['respuesta'] ?? '';
                                                    $obsTcVal = $registro_cierre_existente['respuestas'][$idTc]['observaciones'] ?? '';
                                                    ?>
                                                    <div class="col-md-6">
                                                        <div class="card p-2 border task-cierre-item <?php echo ($respTcVal === 'NO') ? 'border-danger bg-white' : (($respTcVal === 'SI') ? 'border-success bg-white' : 'bg-white'); ?>" id="card_cierre_<?php echo $idTc; ?>">
                                                            <input type="hidden" name="bitacora_tarea_nombre[<?php echo $idTc; ?>]" value="<?php echo htmlspecialchars($tc['tarea']); ?>">
                                                            
                                                            <div class="d-flex justify-content-between align-items-center">
                                                                <div class="small fw-bold text-dark">
                                                                    <i class="bi bi-check2-square text-primary me-1"></i><?php echo htmlspecialchars($tc['tarea']); ?>
                                                                    <?php if ((int) $tc['requerido'] === 1): ?>
                                                                        <span class="text-danger" title="Obligatorio">*</span>
                                                                    <?php endif; ?>
                                                                </div>
                                                                <div class="btn-group btn-group-sm" role="group">
                                                                    <input type="radio" class="btn-check radio-cierre" name="bitacora_cierre_resp[<?php echo $idTc; ?>]"
                                                                        id="cierre_si_<?php echo $idTc; ?>" value="SI" data-id="<?php echo $idTc; ?>"
                                                                        <?php echo ($respTcVal === 'SI') ? 'checked' : ''; ?> required>
                                                                    <label class="btn btn-outline-success px-2 py-0" for="cierre_si_<?php echo $idTc; ?>">SÍ</label>

                                                                    <input type="radio" class="btn-check radio-cierre" name="bitacora_cierre_resp[<?php echo $idTc; ?>]"
                                                                        id="cierre_no_<?php echo $idTc; ?>" value="NO" data-id="<?php echo $idTc; ?>"
                                                                        <?php echo ($respTcVal === 'NO') ? 'checked' : ''; ?> required>
                                                                    <label class="btn btn-outline-danger px-2 py-0" for="cierre_no_<?php echo $idTc; ?>">NO</label>
                                                                </div>
                                                            </div>
                                                            <?php if (!empty($tc['descripcion'])): ?>
                                                                <div class="text-muted" style="font-size: 11px;"><?php echo htmlspecialchars($tc['descripcion']); ?></div>
                                                            <?php endif; ?>
                                                            <div class="mt-1 <?php echo ($respTcVal === 'NO' || !empty($obsTcVal)) ? '' : 'd-none'; ?>" id="cierre_obs_wrapper_<?php echo $idTc; ?>">
                                                                <input type="text" name="bitacora_cierre_obs_tarea[<?php echo $idTc; ?>]" class="form-control form-control-sm border-warning"
                                                                    placeholder="Observación..." value="<?php echo htmlspecialchars($obsTcVal); ?>" style="font-size: 11px;">
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>

                                        <div class="mt-3">
                                            <label class="form-label fw-bold small text-dark mb-1">Observaciones Generales de Cierre:</label>
                                            <textarea name="bitacora_cierre_obs" class="form-control form-control-sm" rows="2"
                                                placeholder="Observaciones adicionales sobre el cierre del día..."><?php echo htmlspecialchars($registro_cierre_existente['observaciones'] ?? ''); ?></textarea>
                                        </div>
                                    </div>
                                </div>

                                <div class="align-content-center text-center">
                                    <a href="#" onclick="cierre_caja()" class="btn btn-primary m-1" role="button" id="cierra">Cerrar caja</a>
                                </div>
                            </form>
                        </div>
                        <br>
                        <br>


















                        <div class="table-responsive">
                            <?php
                            $sql = "SELECT id_cierre FROM cc_cierre where id_sucursal = '$id_sucursal' and fecha_ingreso = '$fecha' GROUP by id_cierre";
                            $sqlcierres = mysqli_query($link, $sql);
                            while ($rowcierres = mysqli_fetch_assoc($sqlcierres)) {
                                $id_cierre = $rowcierres['id_cierre'];
                                echo '
                            <hr style="border-width: 2px;"><!-- comment -->
                            <div class="col-12 d-flex justify-content-center" >
                                <a href="#" onclick="imprimir(' . $id_cierre . ')" class="btn btn-primary m-1" role="button" id="cierra">Imprimir</a>
                            </div>
                            <br>
                            <div class="col-12 d-flex justify-content-center" style="text-align: center; text-height:15px; font-size: 20px; font-weight: bold;">
                                CIERRE ' . $id_cierre . '
                            </div>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Ventas editadas</h5>
                                </div>
                            </div>
                            <table id="ventas' . $id_cierre . '" class="display" style="width:100%" >
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Fecha</th>
                                        <th>Hora</th>
                                        <th>Código</th>
                                        <th>Descripción</th>
                                        <th>Cliente</th>
                                        <th>Precio V</th>
                                        <th>Cantidad</th>
                                        <th>Imp V</th>
                                        <th>Usuario</th>
                                    </tr>
                                </thead>';

                                $fecha2 = $fecha1 = $fecha;
                                $id_categoria = '0';
                                $sqlventas = mysqli_query($link, "SELECT a.id_venta,a.fecha_ingreso,a.hora_ingreso,b.codigo,b.precio_compra,b.precio_venta,b.cantidad,"
                                        . "round(b.precio_compra * b.cantidad,2) as importec, round(b.precio_venta * b.cantidad,2) as importev, a.id_cliente, b.id_consecutivo,b.estatus,b.id_usuario "
                                        . "FROM cc_det_ventas as a inner join cc_ventas as b on a.id_sucursal = b.id_sucursal and a.id_venta = b.id_venta "
                                        . "WHERE a.id_sucursal = '$id_sucursal' and a.fecha_ingreso between '$fecha1' and '$fecha2' and a.estatus in (1,3) and a.id_cierre in ($id_cierre) and b.id_usuario_act > 0 "
                                        . " order by a.id_venta DESC");

                                $renglon = $ganancia = 0;
                                while ($rowc = mysqli_fetch_assoc($sqlventas)) {
                                    $renglon = $renglon + 1;
                                    //$sqlcatalogo = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_catalogos where nombre_clave = 'ROL' and id_clave =" . $rowp['rol']));
                                    $producto = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_productos where id_sucursal = '$id_sucursal' and codigo =" . $rowc['codigo']));
                                    $cliente = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_clientes where id_sucursal = '$id_sucursal' and id_cliente =" . $rowc['id_cliente']));
                                    $usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users where id =" . $rowc['id_usuario']));
                                    if ($id_categoria == '0' or ($producto['id_categoria'] == $id_categoria)) {
                                        if (empty($cliente)) {
                                            $nombre_cliente = '';
                                        } else {
                                            $nombre_cliente = $cliente['nombre'] . ' ' . $cliente['apellido_paterno'];
                                        }
                                        if ($rowc['estatus'] == 2) {
                                            $estatus = "C";
                                            $importeV = 0;
                                        } else {
                                            $estatus = "N";
                                            $importeV = $rowc['importev'];
                                        }

                                        echo '
                                        <tr id="fila' . $renglon . '">
                                            <td>' . $rowc['id_venta'] . '</td>
                                            <td>' . $rowc['fecha_ingreso'] . '</td>
                                            <td>' . $rowc['hora_ingreso'] . '</td>
                                            <td>' . $rowc['codigo'] . '</td>
                                            <td>' . $producto['descripcion'] . '</td>    
                                            <td>' . $nombre_cliente . '</td>
                                            <td>' . $rowc['precio_venta'] . '</td>
                                            <td>' . $rowc['cantidad'] . '</td>
                                            <td>' . $importeV . '</td>
                                            <td>' . $usuario['username'] . '</td>
                                        </tr>
                                        ';
                                    }
                                }
                                echo '    
                            </table> 
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Gastos</h5>
                                </div>
                            </div>
                            <div class="col-12 d-flex justify-content-center" id=tabla_gastos' . $id_cierre . '>
                            <table id="gastos' . $id_cierre . '" class="display w-70 mx-auto" style="width: 100%;">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Descripción</th>
                                        <th>Saldo</th>
                                    </tr>
                                </thead>';

                                $sqlgastos = mysqli_query($link,
                                        "SELECT
                                        a.id_gasto,
                                        a.descripcion,
                                        a.precio,
                                        a.cantidad
                                    FROM
                                        cc_gastos as a
                                    WHERE
                                        a.id_sucursal = $id_sucursal AND a.id_cierre = $id_cierre");
                                $totalg = 0;
                                while ($rowgas = mysqli_fetch_assoc($sqlgastos)) {
                                    echo '
                                    <tr id="">
                                        <td>' . $rowgas['id_gasto'] . '</td>
                                        <td>' . $rowgas['descripcion'] . '</td>
                                        <td>' . $rowgas['precio'] . '</td>
                                    </tr>
                                        ';
                                    $totalg = $totalg + $rowgas['precio'];
                                }
                                echo '
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th id="total_gastos">Total</th>
                                        <th>' . number_format($totalg, 2) . '</th>
                                    </tr>
                                </tfoot>
                            </table>
                            </div>
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Entradas</h5>
                                </div>
                            </div>
                            <div class="col-12 d-flex justify-content-center" id=tabla_entradas' . $id_cierre . '>
                            <table id="entradas' . $id_cierre . '" class="display w-70 mx-auto" style="width: 100%;">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Descripción</th>
                                        <th>Saldo</th>
                                    </tr>
                                </thead>';

                                $sqlentradas = mysqli_query($link,
                                        "SELECT
                                        a.id_entrada,
                                        a.descripcion,
                                        ROUND(a.cantidad * a.precio, 2) AS importe
                                    FROM
                                        cc_entradas as a
                                    WHERE
                                        a.id_sucursal = $id_sucursal AND a.id_cierre = $id_cierre");
                                $totale = 0;
                                while ($rowent = mysqli_fetch_assoc($sqlentradas)) {
                                    echo '
                                    <tr id="">
                                        <td>' . $rowent['id_entrada'] . '</td>
                                        <td>' . $rowent['descripcion'] . '</td>
                                        <td>' . $rowent['importe'] . '</td>
                                    </tr>
                                        ';
                                    $totale = $totale + $rowent['importe'];
                                }
                                echo '
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th id="total_entradas">Total</th>
                                        <th>' . number_format($totale, 2) . '</th>
                                    </tr>
                                </tfoot>
                            </table>
                            </div>
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Clientes con saldo</h5>
                                </div>
                            </div>
                            <div class="col-12 d-flex justify-content-center" id=tabla_clientes' . $id_cierre . '>
                            <table id="clientes' . $id_cierre . '" class="display w-70 mx-auto" style="width: 100%;">
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Cliente</th>
                                        <th>Saldo</th>
                                    </tr>
                                </thead>';

                                $sqlclientes = mysqli_query($link,
                                        "SELECT
                                        a.id_cliente, a.saldo, b.nombre,b.apellido_paterno
                                    FROM
                                        cc_cierre_clientes as a
                                        JOIN cc_clientes as b
                                    ON
                                        a.id_sucursal = b.id_sucursal and a.id_cliente = b.id_cliente
                                    WHERE
                                        a.id_sucursal = $id_sucursal and a.id_cierre = $id_cierre");

                                while ($rowcte = mysqli_fetch_assoc($sqlclientes)) {
                                    //$sqlcatalogo = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_catalogos where nombre_clave = 'ROL' and id_clave =" . $rowp['rol']));
                                    //$producto = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_productos where id_sucursal = '$id_sucursal' and codigo =" . $rowc['codigo']));
                                    //$cliente = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_clientes where id_sucursal = '$id_sucursal' and id_cliente =" . $rowc['id_cliente']));
                                    //$usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users where id =" . $rowc['id_usuario']));


                                    $nombre_cliente = $rowcte['nombre'] . ' ' . $rowcte['apellido_paterno'];
                                    echo '
                                    <tr id="fila' . $renglon . '">
                                        <td>' . $rowcte['id_cliente'] . '</td>
                                        <td>' . $nombre_cliente . '</td>
                                        <td>' . $rowcte['saldo'] . '</td>
                                    </tr>
                                        ';
                                }
                                echo '
                            </table>
                            </div>
                            <br>
                            <div class="card">
                                <div class="card-header">
                                    <h5 class="card-title mb-0">Resumen</h5>
                                </div>
                            </div>
                            <div class="col-12 d-flex justify-content-center" id=tabla_principal' . $id_cierre . '>
                            <table id="cierre' . $id_cierre . '" class="display table" style="width: 50%;" >
                                <thead>
                                    <tr>
                                        <th>Descripción</th>
                                        <th>Importe</th>
                                    </tr>
                                </thead>';
                                $totalgastoh = 0;
                                $rowCuentaVentaEfectivo = mysqli_fetch_assoc(mysqli_query($link, "
                                    SELECT
                                        SUM(CASE WHEN a.tipo_pago = 1
                                            AND NOT EXISTS (
                                                SELECT 1 FROM cc_ventas_pagos px
                                                WHERE px.id_sucursal = a.id_sucursal
                                                  AND px.id_venta = a.id_venta
                                            )
                                            THEN ROUND(b.cantidad * b.precio_venta, 2)
                                            ELSE 0 END)
                                        + (
                                            SELECT COALESCE(SUM(vp.importe), 0)
                                            FROM cc_ventas_pagos vp
                                            INNER JOIN cc_det_ventas dv
                                                ON dv.id_sucursal = vp.id_sucursal
                                               AND dv.id_venta = vp.id_venta
                                            WHERE dv.id_sucursal = '$id_sucursal'
                                              AND dv.id_cierre = $id_cierre
                                              AND dv.id_cliente > 0
                                              AND vp.tipo_pago = 1
                                        ) AS total
                                    FROM cc_det_ventas AS a
                                    INNER JOIN cc_ventas AS b
                                      ON a.id_sucursal = b.id_sucursal
                                     AND a.id_venta = b.id_venta
                                    WHERE a.id_sucursal = '$id_sucursal'
                                      AND a.id_cierre = $id_cierre
                                      AND a.id_cliente > 0
                                      AND b.estatus NOT IN (2)"));
                                $aCuentaVentaEfectivoHistorico = $rowCuentaVentaEfectivo['total'] ?? 0;
                                $sqlclaves = mysqli_query($link, "SELECT * FROM cc_claves where nombre_clave = 'CIERRE' order by orden");
                                while ($rowclaves = mysqli_fetch_assoc($sqlclaves)) {
                                    $clave = $rowclaves['clave'];
                                    $sqlcierre = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_cierre where id_sucursal = '$id_sucursal' and id_cierre= $id_cierre and clave = '$clave'"));
                                    //$sqluser = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users where id =" . $rowp['id_usuario']));
                                    //$sqlcategorias = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_categorias where id_sucursal = '$id_sucursal' and id_categoria =" . $rowp['id_categoria']));
                                    $importeC = 0;
                                    if (!isset($sqlcierre['importe'])) {
                                        $importeC = 0;
                                    } else {
                                        $importeC = $sqlcierre['importe'];
                                    }

                                    echo '
                                    <tr id="' . $rowclaves['clave'] . '">
                                        <td>' . $rowclaves['descripcion'] . '</td>
                                        <td >' . $importeC . '</td>
                                        ';

                                    switch ($rowclaves['clave']) {
                                        case 1:
                                            $totalgastoh = $totalgastoh + $importeC;
                                            break;
                                        case 2:
                                            $totalgastoh = $totalgastoh + $importeC;
                                            break;
                                        case 3:
                                            $totalgastoh = $totalgastoh - $importeC;
                                            break;
                                        case 5:
                                            $totalgastoh = $totalgastoh + $importeC;
                                            break;
                                        // case 4 omitido para mantener la suma real del arqueo de caja
                                    }
                                }

                                echo '
                                    <tfoot>
                                    <tr>
                                        <th id="total_gasto">Dinero en caja</th>
                                        <th> ' . $totalgastoh . '</th>
                                    </tr>
                                </tfoot>
                            </table>
                            </div><br>';
                            }
                            ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Spinner overlay -->
            <div id="spinnerOverlay" class="spinner-overlay hidden">
                <div class="text-center">
                    <div class="spinner-border text-light" style="width: 3rem; height: 3rem;" role="status">
                        <span class="visually-hidden">Cargando...</span>
                    </div>
                    <p class="text-light mt-2">Procesando petición...</p>
                </div>
            </div>


            <!-- div de impresión -->
            <div id="div_impresion" style="display:none">
                <style>
                    #tabla_principal_cierre, #tabla_principal_cierre table, #tabla_principal_cierre th, #tabla_principal_cierre td, #tabla_movimientos_cierre table, #tabla_movimientos_cierre th, #tabla_movimientos_cierre td,
                    #tabla_gastos_cierre, #tabla_gastos_cierre table, #tabla_gastos_cierre th, #tabla_gastos_cierre td,
                    #tabla_entradas_cierre, #tabla_entradas_cierre table, #tabla_entradas_cierre th, #tabla_entradas_cierre td,
                    #tabla_clientes_cierre, #tabla_clientes_cierre table, #tabla_clientes_cierre th, #tabla_clientes_cierre td
                    {
                        border: 1px solid;
                        border-collapse: collapse;
                        font-size: 10px;
                    }
                    #encabezado, #encabezado tr, #encabezado td {
                        border-collapse: collapse;
                        font-size: 13px ;
                        text-align: center;
                    }
                    h5 {
                        margin: 0;
                    }


                </style>
                <div style="text-align: center">
                    <h3><?php echo $_SESSION["desc_sucursal"]; ?></h3>
                </div>
                <div style="text-align: center">
                    <div id="header_info">
                        <table id="encabezado"  style="width:100%;">
                            <tr><td id="td_fecha">Fecha: 
                                    <?php
                                    echo $fecha;
                                    ?>
                                </td></tr>
                        </table>    
                    </div>
                    <div style="text-align: center">
                        <img src="../img/logo_1.jpeg" alt="MDN" width="100" height="100">
                    </div>
                </div>
                <br>
                <h5>Resumen<h5>
                <div id="tabla_movimientos_cierre">
                </div>
                <br>
                <h5>Gastos<h5>
                <div id="tabla_gastos_cierre">
                </div>
                <br>
                <h5>Entradas<h5>
                <div id="tabla_entradas_cierre">
                </div>
                <br>
                <h5>Clientes con saldo<h5>
                <div id="tabla_clientes_cierre">
                </div>
                <br>
                <h5>Resumen<h5>
                <div id="tabla_principal_cierre">
                </div>

            </div>    
        </main>
        <script src="../js/bootstrap.bundle.min.js"></script>
        <script>
                                        var g;
                                        $(document).ready(function () {
                                            $('#cierre0').dataTable(
                                                    {
                                                        paging: false,
                                                        ordering: false,
                                                        info: false,
                                                        searching: false,
                                                        columnDefs: [
                                                            {className: 'dt-center', targets: [1]}
                                                        ],
                                                    }
                                            );

                                            (function () {
                                                'use strict'
                                                // Fetch all the forms we want to apply custom Bootstrap validation styles to
                                                var forms = document.querySelectorAll('.needs-validation')
                                                // Loop over them and prevent submission
                                                Array.prototype.slice.call(forms)
                                                        .forEach(function (form) {
                                                            form.addEventListener('submit', function (event) {
                                                                if (!form.checkValidity()) {
                                                                    event.preventDefault()
                                                                    event.stopPropagation()
                                                                }
                                                                form.classList.add('was-validated')
                                                            }, false)
                                                        })
                                            })()

<?php
if (isset($_POST['fecha_cierre'])) {
    echo 'imprimir(' . $id_cierre . ');';
    echo 'alert("Fin de cierre ejecutado");';
    echo 'respaldar_informacion();';
}
?>
                                        });
                                        $('#datepicker').datepicker({
                                            uiLibrary: 'bootstrap5',
                                            format: 'yyyy-mm-dd'
                                        });


                                        // Eventos para Bitácora de Cierre
                                        $('#btnMarcarTodoCierreSi').on('click', function() {
                                            $('input.radio-cierre[value="SI"]').prop('checked', true).trigger('change');
                                        });

                                        $('.radio-cierre').on('change', function() {
                                            var id = $(this).data('id');
                                            var val = $(this).val();
                                            var card = $('#card_cierre_' + id);
                                            var obsWrapper = $('#cierre_obs_wrapper_' + id);

                                            if (val === 'NO') {
                                                card.addClass('border-danger').removeClass('border-success');
                                                obsWrapper.removeClass('d-none');
                                            } else {
                                                card.addClass('border-success').removeClass('border-danger');
                                            }
                                        });

                                        function cierre_caja() {
                                            const botonCierre = document.getElementById('cierra');
                                            if (botonCierre && botonCierre.dataset.procesando === '1') {
                                                return;
                                            }

                                            // Validar Bitácora de Cierre
                                            const totalItemsCierre = $('.task-cierre-item').length;
                                            if (totalItemsCierre > 0) {
                                                const contestados = $('input.radio-cierre:checked').length;
                                                if (contestados < totalItemsCierre) {
                                                    alert("⚠️ No se puede realizar el cierre:\nDebe completar y marcar todos los puntos de la Bitácora de Cierre.");
                                                    if ($('#seccion_bitacora_cierre').length) {
                                                        $('html, body').animate({
                                                            scrollTop: $("#seccion_bitacora_cierre").offset().top - 20
                                                        }, 500);
                                                    }
                                                    return;
                                                }
                                            }

                                            if (confirm("¿Desea ejecutar el cierre?")) {
                                                if (botonCierre) {
                                                    botonCierre.dataset.procesando = '1';
                                                    botonCierre.classList.add('disabled');
                                                    botonCierre.setAttribute('aria-disabled', 'true');
                                                    botonCierre.textContent = 'Cerrando...';
                                                }
                                                guardarCierre();
                                                $("#form_cierre").submit();
                                            }
                                        }

                                        function respaldar_informacion() {
                                            if (confirm("¿Desea ejecutar la actualización?")) {
                                                mostrarSpinner();
                                                var parametros = {"fecha": <?php echo "'$fecha'" ?>};
                                                $.ajax({
                                                    url: "../functions/respaldo.php",
                                                    data: parametros,
                                                    dataType: "text",
                                                    type: "POST",
                                                    success: function (response) {
                                                        ocultarSpinner();
                                                        console.log(response);
                                                        const fecha = new Date().toLocaleTimeString();
                                                        mostrarResultado('Respaldo ejecutado correctamente a las ' + fecha);

                                                    },
                                                    error: function (response) {
                                                        ocultarSpinner();
                                                        console.log(response);
                                                        mostrarResultado('No se pudo ejecutar el respaldo.', false);
                                                    }
                                                });
                                            }

                                        }
                                        function abrepaginaimpresion(nombre) {
                                            var ficha = document.getElementById(nombre);
                                            var altura = 480;
                                            var anchura = 630;
                                            var y = parseInt((window.screen.height / 2) - (altura / 2));
                                            var x = parseInt((window.screen.width / 2) - (anchura / 2));
                                            var ventimp = window.open('Imprimir.html', target = 'blank', 'width=' + anchura + ',height=' + altura + ',top=' + y + ',left=' + x + ',toolbar=no,location=no,status=no,menubar=no,scrollbars=no,directories=no,resizable=no')
                                            ventimp.document.write(ficha.innerHTML);
                                            ventimp.document.close();
                                            ventimp.print();
                                            ventimp.close();
                                        }
                                        function imprimir(consecutivo)
                                        {

                                            $('#tabla_movimientos_cierre').empty();
                                            $('#tabla_gastos_cierre').empty();
                                            $('#tabla_entradas_cierre').empty();
                                            $('#tabla_clientes_cierre').empty();
                                            $('#tabla_principal_cierre').empty();
                                            extrae_tabla(consecutivo);

                                            // Copiar contenido, reemplazar '50%' y pegarlo
                                            var miVariable = "tabla_principal" + consecutivo;
                                            var contenidoOriginal = $('#' + miVariable).html();
                                            var contenidoModificado = contenidoOriginal.replace(/50%/g, '100%');
                                            $('#tabla_principal_cierre').html(contenidoModificado);

                                            var miVariable = "tabla_gastos" + consecutivo;
                                            $('#tabla_gastos_cierre').html($('#' + miVariable).html());

                                            var miVariable = "tabla_entradas" + consecutivo;
                                            $('#tabla_entradas_cierre').html($('#' + miVariable).html());

                                            var miVariable = "tabla_clientes" + consecutivo;
                                            $('#tabla_clientes_cierre').html($('#' + miVariable).html());

                                            abrepaginaimpresion("div_impresion");
                                        }

                                        function extrae_tabla(consecutivo) {
                                            const columnasNecesarias = [0, 4, 6, 7, 8]; // Equivalen a las columnas 1,4,5,9 (contando desde 1)
                                            var miVariable = "ventas" + consecutivo;
                                            // 1. Crear nueva tabla
                                            let nuevaTabla = $('<table>');

                                            // 2. Copiar cabecera (si es necesario)
                                            let $headerRow = $('#' + miVariable + ' thead tr').clone();
                                            let $newHeaderRow = $('<tr>');

                                            // Filtrar columnas en la cabecera
                                            $headerRow.children().each(function (index) {
                                                if (columnasNecesarias.includes(index)) {
                                                    $newHeaderRow.append($(this).clone());
                                                }
                                            });
                                            nuevaTabla.append($('<thead>').append($newHeaderRow));

                                            // 3. Copiar filas del cuerpo (solo columnas seleccionadas)
                                            let $nuevoTbody = $('<tbody>');

                                            $('#' + miVariable + ' tbody tr').each(function () {
                                                let $nuevaFila = $('<tr>');
                                                $(this).find('td').each(function (index) {
                                                    if (columnasNecesarias.includes(index)) {
                                                        $nuevaFila.append($(this).clone());
                                                    }
                                                });
                                                $nuevoTbody.append($nuevaFila);
                                            });

                                            nuevaTabla.append($nuevoTbody);
                                            // 4. Pegar la nueva tabla en el div destino
                                            $('#tabla_movimientos_cierre').html(nuevaTabla);
                                            $('#tabla_movimientos_cierre table').attr('style', 'width:100%;');
                                        }

                                        function guardarCierre() {
                                            // Recoger datos de la tabla
                                            const datos = [];
                                            document.querySelectorAll('#cierre0 tr.read_only').forEach(tr => {
                                                const celdas = tr.querySelectorAll('td');
                                                datos.push({
                                                    id: tr.id,
                                                    descripcion: celdas[0].textContent,
                                                    importe: parseFloat(celdas[1].textContent) || 0
                                                });
                                            });

                                            // Enviar a PHP
                                            fetch('guardar_cierre.php', {
                                                method: 'POST',
                                                headers: {
                                                    'Content-Type': 'application/json',
                                                },
                                                body: JSON.stringify(datos)
                                            })
                                                    .then(response => response.json())
                                                    .then(data => {
                                                        alert(data.message);
                                                    });
                                        }
                                        // Función para mostrar resultado
                                        function mostrarResultado(texto, esExito = true) {
                                            resultadoTexto.textContent = texto;
                                            resultado.classList.remove('hidden');

                                            if (esExito) {
                                                resultado.classList.remove('alert-danger');
                                                resultado.classList.add('alert-success');
                                            } else {
                                                resultado.classList.remove('alert-success');
                                                resultado.classList.add('alert-danger');
                                        }
                                        }

                                        // Función para mostrar el spinner
                                        function mostrarSpinner() {
                                            spinnerOverlay.classList.remove('hidden');
                                        }

                                        // Función para ocultar el spinner
                                        function ocultarSpinner() {
                                            spinnerOverlay.classList.add('hidden');
                                        }


        </script> 
    </body>
</html>
