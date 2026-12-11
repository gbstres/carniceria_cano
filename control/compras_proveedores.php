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
require_once "../functions/inventario_equivalencias.php";
date_default_timezone_set("America/Mexico_City");

$id_sucursal = (int) $_SESSION["id_sucursal"];
$id_proveedor = isset($_GET['id_proveedor']) ? (int) $_GET['id_proveedor'] : 0;
$proveedor = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_proveedores WHERE id_sucursal = $id_sucursal AND id_proveedor = $id_proveedor"));
if (!$proveedor) {
    header("location: ../mantenimientos/proveedores.php");
    exit;
}

$fecha1 = '';

function asegurarSaldoProveedor(mysqli $link, int $idSucursal, int $idProveedor, int $idUsuario, string $fecha, string $hora): void
{
    $sql = "INSERT INTO cc_saldos_proveedores
                (id_sucursal, id_proveedor, efectivo_hoy, efectivo_ayer, efectivo_mes, id_usuario, fecha_ingreso, hora_ingreso)
            SELECT ?, ?, 0, 0, 0, ?, ?, ?
            FROM DUAL
            WHERE NOT EXISTS (
                SELECT 1
                FROM cc_saldos_proveedores
                WHERE id_sucursal = ?
                  AND id_proveedor = ?
            )";

    if ($stmt = mysqli_prepare($link, $sql)) {
        mysqli_stmt_bind_param($stmt, "iiissii", $idSucursal, $idProveedor, $idUsuario, $fecha, $hora, $idSucursal, $idProveedor);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

function recalcula_saldo_prov($link, $id_sucursal, $importe, $id_proveedor, $fecha_act, $hora_act, $id_usuario_act) {
    asegurarSaldoProveedor($link, (int) $id_sucursal, (int) $id_proveedor, (int) $id_usuario_act, $fecha_act, $hora_act);
    $actualizado = mysqli_query($link, "UPDATE cc_saldos_proveedores SET efectivo_hoy = efectivo_hoy + $importe, fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act= $id_usuario_act WHERE id_sucursal= $id_sucursal and id_proveedor = $id_proveedor");
    if ($actualizado) {
        cc_sync_enqueue($link, (int) $id_sucursal, 'saldo_proveedor', 'upsert', [
            'id_proveedor' => (int) $id_proveedor,
        ], [
            'tabla' => 'cc_saldos_proveedores',
            'motivo' => 'compras_proveedores_ajuste',
        ]);
    }
}

function recalcula_almacen_compra_partida($link, $id_sucursal, $id_compra, $id_consecutivo, $fecha_act, $hora_act, $id_usuario_act) {
    $sqlcompras = mysqli_query($link, "
SELECT 
    a.codigo,
    b.centralizar_almacen,
    c.codigo_p,
    c.codigo_d,
    c.porcentaje,
    case a.estatus 
    when 2 THEN a.cantidad * -1
    ELSE a.cantidad
    END cantidad,
    b.id_categoria,
    d.centralizar_almacen as centralizar_almacen_d,
    d.id_categoria as id_categoria_d
FROM cc_compras a 
INNER JOIN cc_productos b ON a.id_sucursal = b.id_sucursal AND a.codigo = b.codigo 
LEFT JOIN cc_derivados c ON a.id_sucursal = c.id_sucursal AND a.codigo = c.codigo_p
LEFT JOIN cc_productos d ON c.id_sucursal = d.id_sucursal AND c.codigo_d = d.codigo
WHERE a.id_sucursal = $id_sucursal AND a.id_compra = $id_compra AND a.id_consecutivo = $id_consecutivo;");
    while ($rowv = mysqli_fetch_assoc($sqlcompras)) {
        if ($rowv['codigo_p'] == null) {
            if ($rowv['centralizar_almacen'] == 1 || cc_codigo_inventario($link, (int) $id_sucursal, (string) $rowv['codigo']) !== (string) $rowv['codigo']) {
                $codigoInventario = cc_codigo_inventario($link, (int) $id_sucursal, (string) $rowv['codigo']);
                $codigoSql = mysqli_real_escape_string($link, $codigoInventario);
                $cant = (float) $rowv['cantidad'];
                mysqli_query($link, "UPDATE cc_productos SET almacen = almacen + $cant, fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act= $id_usuario_act WHERE id_sucursal= $id_sucursal and codigo = '$codigoSql'");
            } else if ($rowv['centralizar_almacen'] == 2) {
                $id_cat = (int) $rowv['id_categoria'];
                $cant = (float) $rowv['cantidad'];
                mysqli_query($link, "UPDATE cc_categorias SET almacen = almacen + $cant, fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act= $id_usuario_act WHERE id_sucursal= $id_sucursal and id_categoria = $id_cat");
            }
        } else {
            if ($rowv['centralizar_almacen_d'] == 1 || cc_codigo_inventario($link, (int) $id_sucursal, (string) $rowv['codigo_d']) !== (string) $rowv['codigo_d']) {
                $codigoInventario = cc_codigo_inventario($link, (int) $id_sucursal, (string) $rowv['codigo_d']);
                $codigoSql = mysqli_real_escape_string($link, $codigoInventario);
                $cant = (float) $rowv['cantidad'];
                mysqli_query($link, "UPDATE cc_productos SET almacen = almacen + $cant, fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act= $id_usuario_act WHERE id_sucursal= $id_sucursal and codigo = '$codigoSql'");
            } else if ($rowv['centralizar_almacen'] == 2) {
                $id_cat_d = (int) $rowv['id_categoria_d'];
                $cant = round($rowv['cantidad'] * $rowv['porcentaje'] / 100, 3);
                mysqli_query($link, "UPDATE cc_categorias SET almacen = almacen + $cant, fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act= $id_usuario_act WHERE id_sucursal= $id_sucursal and id_categoria = $id_cat_d");
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['form_id'])) {
        switch ($_POST['form_id']) {
            case 'form_cancelar':
                if (isset($_POST['movimiento'])) {
                    $fecha1 = $_POST['fecha_v'] ?? '';
                    $movimiento = (int) $_POST['movimiento'];
                    $id_compra = (int) $_POST['id_compra'];
                    $id_consecutivo = (int) $_POST['id_consecutivo'];
                    $id_usuario_act = (int) $_SESSION["id"];
                    $fecha_act = date('Y-m-d');
                    $hora_act = date('H:i:s');

                    $update1 = mysqli_query($link, "UPDATE cc_compras SET "
                                    . "estatus='$movimiento', "
                                    . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                                    . "WHERE id_sucursal='$id_sucursal' and id_compra = '$id_compra' and id_consecutivo = '$id_consecutivo' and estatus <> '$movimiento'");
                    if ($update1 && mysqli_affected_rows($link) > 0) {
                        $row_importe = mysqli_fetch_assoc(mysqli_query($link, "SELECT round(precio_compra * cantidad, 2) as importe FROM cc_compras WHERE id_sucursal='$id_sucursal' and id_compra = '$id_compra' and id_consecutivo = '$id_consecutivo'"));
                        $row_det = mysqli_fetch_assoc(mysqli_query($link, "SELECT pagado FROM cc_det_compras WHERE id_sucursal='$id_sucursal' and id_compra = '$id_compra'"));
                        $importe = (float) ($row_importe['importe'] ?? 0);
                        if ($movimiento == 2) {
                            $importe = $importe * -1;
                        }
                        // Solo ajustar saldo con el proveedor si la compra NO está pagada
                        if ($row_det && (int)$row_det['pagado'] === 0) {
                            recalcula_saldo_prov($link, $id_sucursal, $importe, $id_proveedor, $fecha_act, $hora_act, $id_usuario_act);
                        }
                        recalcula_almacen_compra_partida($link, $id_sucursal, $id_compra, $id_consecutivo, $fecha_act, $hora_act, $id_usuario_act);
                        cc_sync_enqueue($link, $id_sucursal, 'compra', 'upsert', [
                            'id_compra' => $id_compra,
                            'id_consecutivo' => $id_consecutivo,
                        ], [
                            'tabla' => 'cc_compras',
                            'motivo' => $movimiento == 2 ? 'cancelacion_partida' : 'reactivacion_partida',
                        ]);
                    }
                }
                break;
            case 'form_cancelar_pago':
                if (isset($_POST['movimiento_p'])) {
                    $fecha1 = $_POST['fecha_p'] ?? '';
                    $movimiento_p = (int) $_POST['movimiento_p'];
                    $id_pago = (int) $_POST['id_pago'];
                    $id_usuario_act = (int) $_SESSION["id"];
                    $fecha_act = date('Y-m-d');
                    $hora_act = date('H:i:s');
                    $row_importe = mysqli_fetch_assoc(mysqli_query($link, "SELECT importe FROM `cc_pagos_proveedores` WHERE id_sucursal = '$id_sucursal' and id_proveedor = $id_proveedor and id_pago = '$id_pago'"));
                    $importe = (float) ($row_importe['importe'] ?? 0);
                    // Si se cancela el pago (movimiento_p = 2), el saldo deudor vuelve a subir (+)
                    // Si se reactiva (movimiento_p = 0), el saldo deudor vuelve a bajar (-)
                    if ($movimiento_p <> 2) {
                        $importe = $importe * -1;
                    }
                    $update1 = mysqli_query($link, "UPDATE cc_pagos_proveedores SET "
                                    . "estatus='$movimiento_p', "
                                    . "fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
                                    . "WHERE id_sucursal='$id_sucursal' and id_proveedor = '$id_proveedor' and id_pago = '$id_pago'");
                    if ($update1) {
                        cc_sync_enqueue($link, $id_sucursal, 'pago_proveedor', 'upsert', [
                            'id_proveedor' => (int) $id_proveedor,
                            'id_pago' => (int) $id_pago,
                        ], [
                            'tabla' => 'cc_pagos_proveedores',
                            'estatus' => (int) $movimiento_p,
                        ]);
                        recalcula_saldo_prov($link, $id_sucursal, $importe, $id_proveedor, $fecha_act, $hora_act, $id_usuario_act);
                    }
                }
                break;
        }
    }
}

if ($fecha1 == '') {
    if (isset($_POST['fecha1'])) {
        $fecha1 = $_POST['fecha1'];
    } else {
        $fechaActual = date('Y-m-d');
        $fecha1 = date('Y-m-d', strtotime('-3 days', strtotime($fechaActual)));
    }
}
if (isset($_POST['fecha2'])) {
    $fecha2 = $_POST['fecha2'];
} else {
    $fecha2 = date('Y-m-d');
}

$resultSaldo = mysqli_query($link, "SELECT efectivo_hoy FROM cc_saldos_proveedores WHERE id_sucursal = $id_sucursal and id_proveedor = $id_proveedor");
if (mysqli_num_rows($resultSaldo) == 0) {
    $saldo = 0;
} else {
    $saldos = mysqli_fetch_assoc($resultSaldo);
    $saldo = (float) $saldos['efectivo_hoy'];
}
?>

<!doctype html>
<html lang="es">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Carnicerías 'EL Cinco'">
        <meta name="author" content="Gerardo Bautista">
        <link rel="shortcut icon" href="../img/logo_1.png">
        <title>Compras y pagos x proveedor</title>

        <script src="../js/jquery-3.5.1.js"></script>
        <script src="../js/jquery-ui.js"></script>
        <script src="../js/jquery.dataTables.min.js"></script>
        <script src="../js/sum().js"></script>
        <script src="../js/jquery.jeditable.js" type="text/javascript"></script>
        <script src="../js/jquery.dataTables.editable.js" type="text/javascript"></script>
        <script src="../js/jquery.validate.js" type="text/javascript"></script>
        <script src="../js/gijgo.min.js" type="text/javascript"></script>

        <style>
            @import "../css/bootstrap.css";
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
                            <h1 class="text-center">Compras y pagos x proveedor</h1>
                        </div>
                        <br>
                        <br>
                        <div class="col-sm mx-auto">
                            <h3 class="text-left">
                                <?php echo htmlspecialchars($proveedor['nombre_proveedor']); ?>
                            </h3>
                            <h4 class="text-left" id="suma_total">
                                <?php echo 'Saldo: ' . number_format($saldo, 2, '.', ''); ?>
                            </h4>
                        </div>
                        <br>
                        <form class="row g-3 needs-validation" action="#" method="post" novalidate>
                            <input type="hidden" name="saldo" id="saldo" value="<?php echo $saldo ?>">
                            <div class="row g-3">
                                <div class="col-6">
                                    <label for="Fecha" class="form-label">Seleccione la fecha de inicio:</label>
                                    <input name="fecha1" id="datepicker1" autocomplete="off" readonly="" value="<?php echo $fecha1 ?>" style="max-width: 300px;"/>
                                </div>
                                <div class="col-6">
                                    <label for="Fecha" class="form-label">Seleccione la fecha de fin:</label>
                                    <input name="fecha2" id="datepicker2" autocomplete="off" readonly="" value="<?php echo $fecha2 ?>" style="max-width: 300px;"/>
                                </div>
                            </div>
                            <div class="text-center">
                                <input class="btn btn-primary m-1" type="submit" value="Buscar" id="buscar_fecha">
                                <a href="#" onclick="reconstruir()" class="btn btn-primary m-1" role="button">Reconstruir Saldo</a>
                                <a href="#" onclick="regresar()" class="btn btn-primary m-1" role="button">Regresar</a>
                            </div>
                        </form>
                        <br>
                        <div class="col-sm mx-auto">
                            <h3 class="text-left">Detalle de Compras</h3>
                        </div>
                        <br>
                        <div class="table-responsive">
                            <table id="compras" class="display" style="width:100%" >
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Fecha</th>
                                        <th>Hora</th>
                                        <th>Código</th>
                                        <th>Descripción</th>
                                        <th>Estatus</th>
                                        <th>Precio</th>
                                        <th>Cantidad</th>
                                        <th>Importe</th>
                                        <th>T. C.</th>
                                        <th>Pago</th>
                                        <th>...</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php
                                $sqlcompras = mysqli_query($link, "SELECT a.id_compra, a.fecha_ingreso, a.hora_ingreso, a.pagado, a.tipo_pago, b.codigo, b.estatus, b.precio_compra, b.cantidad, "
                                        . "round(b.precio_compra * b.cantidad, 2) as importe, b.id_consecutivo "
                                        . "FROM cc_det_compras as a inner join cc_compras as b on a.id_sucursal = b.id_sucursal and a.id_compra = b.id_compra "
                                        . "WHERE a.id_sucursal = '$id_sucursal' and a.id_proveedor = $id_proveedor and a.fecha_ingreso between '$fecha1' and '$fecha2'"
                                        . " and a.estatus in (1,3) order by a.id_compra DESC");

                                $renglon = 0;

                                while ($rowc = mysqli_fetch_assoc($sqlcompras)) {
                                    $renglon = $renglon + 1;
                                    $producto = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_productos where id_sucursal = $id_sucursal and codigo = '" . mysqli_real_escape_string($link, $rowc['codigo']) . "'"));

                                    $total_id = mysqli_fetch_assoc(mysqli_query($link, "SELECT sum(round(cantidad * precio_compra, 2)) total_id FROM cc_compras WHERE id_sucursal = $id_sucursal and id_compra = " . $rowc['id_compra'] . " and estatus not in (2)"));
                                    if ($rowc['estatus'] == 2) {
                                        $estatus = "C";
                                        $importe = 0;
                                    } else {
                                        $estatus = "N";
                                        $importe = $rowc['importe'];
                                    }

                                    $pagoBadge = ((int)$rowc['pagado'] === 1)
                                        ? '<span class="badge bg-success">PAGADA</span>'
                                        : '<span class="badge bg-warning text-dark">PENDIENTE</span>';

                                    echo '
                                    <tr id="' . $rowc['id_compra'] . ',' . $rowc['id_consecutivo'] . '">
                                        <td class="id_compra">' . $rowc['id_compra'] . '</td>
                                        <td>' . $rowc['fecha_ingreso'] . '</td>
                                        <td>' . $rowc['hora_ingreso'] . '</td>
                                        <td>' . $rowc['codigo'] . '</td>
                                        <td>' . htmlspecialchars($producto['descripcion'] ?? '') . '</td>
                                        <td>' . $estatus . '</td>
                                        <td>' . $rowc['precio_compra'] . '</td>
                                        <td>' . $rowc['cantidad'] . '</td>
                                        <td>' . $importe . '</td>
                                        <td>' . ($total_id['total_id'] ?? 0) . '</td>
                                        <td align="center">' . $pagoBadge . '</td>
                                        <td align="center">
                                        <a href="javascript:compras(' . $rowc['id_compra'] . ')" title="Editar compra"><img class="imga p-1" src="../img/icons/pencil-square.svg"></a>';
                                    if ($rowc['estatus'] == 2) {
                                        echo '<a href="javascript:cancelar_reactivar(' . $rowc['id_compra'] . ',' . $rowc['id_consecutivo'] . ',0)" title="Reactivar"><img class="imga p-1" src="../img/icons/check-circle.svg"></a>';
                                    } else {
                                        echo '<a href="javascript:cancelar_reactivar(' . $rowc['id_compra'] . ',' . $rowc['id_consecutivo'] . ',2)" title="Cancelar" onclick="return confirm(\'¿Está seguro de cancelar esta partida de compra?\')"><img class="imga p-1" src="../img/icons/x-circle.svg"></a>';
                                    }
                                    echo '
                                        </td>
                                    </tr>';
                                }
                                ?>  
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th id="total_compra"></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                    </tr>
                                </tfoot>
                            </table> 
                        </div>
                        <form action="#" method="post" novalidate id="form_cancelar" name="form_cancelar">
                            <input type="hidden" name="form_id" value="form_cancelar">
                            <input type="hidden" name="id_compra" id="id_compra">
                            <input type="hidden" name="id_consecutivo" id="id_consecutivo">
                            <input type="hidden" name="movimiento" id="movimiento">
                            <input type="hidden" name="fecha_v" value="<?php echo $fecha1 ?>">
                        </form>    
                        <br>
                        <div class="col-sm mx-auto">
                            <h3 class="text-left">Detalle de pagos</h3>
                        </div>
                        <br>
                        <div class="table-responsive">
                            <table id="pagos" class="display" style="width:100%" >
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Fecha</th>
                                        <th>Hora</th>
                                        <th>Observaciones</th>
                                        <th>Importe</th>
                                        <th>Tipo</th>
                                        <th>Usuario registro</th>
                                        <th>...</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php
                                $sqlpagos = mysqli_query($link, "SELECT * FROM cc_pagos_proveedores WHERE id_sucursal = '$id_sucursal' and id_proveedor = $id_proveedor and fecha_ingreso between '$fecha1' and '$fecha2' order by id_pago DESC");

                                $renglon = 0;
                                while ($rowp = mysqli_fetch_assoc($sqlpagos)) {
                                    $renglon = $renglon + 1;
                                    $usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users WHERE id = " . (int)$rowp['id_usuario']));
                                    $desc_pago = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_claves WHERE nombre_clave = 'TIPO_PAGO' and clave = " . (int)$rowp['tipo_pago']));
                                    if ($rowp['estatus'] == 2) {
                                        $estatus = "C";
                                        $importe = 0;
                                    } else {
                                        $estatus = "N";
                                        $importe = $rowp['importe'];
                                    }
                                    echo '
                                    <tr id="fila_p_' . $renglon . '">
                                        <td>' . $rowp['id_pago'] . '</td>
                                        <td>' . $rowp['fecha_ingreso'] . '</td>
                                        <td>' . $rowp['hora_ingreso'] . '</td>
                                        <td>' . htmlspecialchars($rowp['observaciones']) . '</td>
                                        <td>' . $importe . '</td>
                                        <td>' . ($desc_pago['descripcion_corta'] ?? 'EFE') . '</td>
                                        <td>' . ($usuario['username'] ?? '') . '</td>
                                        <td align="center">';
                                    if ($rowp['estatus'] == 2) {
                                        echo '<a href="javascript:cancelar_reactivar_pago(' . $rowp['id_pago'] . ',0)" title="Reactivar"><img class="imga p-1" src="../img/icons/check-circle.svg"></a>';
                                    } else {
                                        echo '<a href="javascript:cancelar_reactivar_pago(' . $rowp['id_pago'] . ',2)" title="Cancelar" onclick="return confirm(\'¿Está seguro de cancelar el pago ' . $rowp['id_pago'] . '?\')"><img class="imga p-1" src="../img/icons/x-circle.svg"></a>';
                                    }
                                    echo '
                                        <a href="#" onclick="imprimir(\'' . $rowp['id_pago'] . '\',\'' . $rowp['fecha_ingreso'] . '\',\'' . $rowp['hora_ingreso'] . '\',\'' . $rowp['importe'] . '\',\'' . htmlspecialchars(addslashes($rowp['observaciones'])) . '\')" title="Imprimir"><img class="imga" src="../img/icons/printer.svg"></a>
                                        </td>
                                    </tr>';
                                }
                                ?>  
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                        <th id="total_pago"></th>
                                        <th></th>
                                        <th></th>
                                        <th></th>
                                    </tr>
                                </tfoot>
                            </table> 
                        </div>
                        <form action="#" method="post" novalidate name="form_cancelar_pago" id="form_cancelar_pago">
                            <input type="hidden" name="form_id" value="form_cancelar_pago">
                            <input type="hidden" name="id_pago" id="id_pago">
                            <input type="hidden" name="movimiento_p" id="movimiento_p">
                            <input type="hidden" name="fecha_p" value="<?php echo $fecha1 ?>">
                        </form>
                        <br>
                        <div class="align-content-center text-center">
                            <a href="#" class="btn btn-primary m-1" role="button" id="addRow">Agrega pago</a>
                        </div>
                        <br>
                        <div class="table-responsive" id="div_impresion" style="display:none" >
                            <style>
                                #tabla_impresion, #tabla_impresion th, #tabla_impresion td {
                                    border: 1px solid;
                                    border-collapse: collapse;
                                    font-size: 10px;
                                }
                                #encabezado, #encabezado th, #encabezado td {
                                    border-collapse: collapse;
                                }
                            </style>

                            <div style="text-align: center">
                                <h3><?php echo htmlspecialchars($_SESSION["desc_sucursal"] ?? ''); ?></h3>
                            </div>
                            <div style="text-align: center">
                                <h6 id="header_info">
                                    <table id="encabezado" style="width:100%;">
                                        <tr>
                                            <th id="td_pago_num"></th>
                                        </tr>
                                        <tr>
                                            <th id="td_fecha"></th>
                                        </tr>
                                        <tr>
                                            <th id="td_hora"></th>
                                        </tr>
                                        <tr>
                                            <th id="td_proveedor">
                                                Proveedor: <?php echo htmlspecialchars($proveedor['nombre_proveedor']); ?>
                                            </th>
                                        </tr>
                                        <tr>
                                            <th id="td_saldo"></th>
                                        </tr>
                                    </table>    
                                </h6>
                            </div>
                            <div style="text-align: center">
                                <img src="../img/logo_1.png" alt="Logo" width="100" height="100">
                            </div>
                            <table id="tabla_impresion" style="width:100%;">
                                <tr>
                                    <th>Descripción</th>
                                    <th>Importe</th>
                                    <th>Observaciones</th>
                                </tr>
                                <tr>
                                    <td>Pago a proveedor</td>
                                    <td id="td_importe"></td>
                                    <td id="td_observaciones"></td>
                                </tr>
                            </table>
                            <br><br><br><br>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <div class="modal fade modal-lg" id="agregaModal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="ModalLabelTitle">Agregar pago a proveedor</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form class="needs-validation" action="#" method="post" novalidate id="form_pago">
                        <input type="hidden" name="id_proveedor_e" id="id_proveedor_e" value="<?php echo $id_proveedor ?>">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="Importe" class="form-label">Importe:</label>
                                <div class="input-group has-validation">
                                    <input type="number" step="0.01" class="form-control" id="importe_e" name="importe_e" placeholder="Importe" autocomplete="off" required min="0.01">
                                    <div class="invalid-feedback">
                                        Favor de ingresar importe mayor a 0
                                    </div>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Método de pago:</label>
                                <div class="input-group has-validation">
                                    <div class="form-check mb-3 me-3">
                                        <input class="form-check-input" type="radio" name="opcion" id="opcion1" value="1" checked required>
                                        <label class="form-check-label" for="opcion1">
                                            Efectivo
                                        </label>
                                    </div>
                                    <div class="form-check mb-3 me-3">
                                        <input class="form-check-input" type="radio" name="opcion" id="opcion2" value="2" required>
                                        <label class="form-check-label" for="opcion2">
                                            Transferencia
                                        </label>
                                    </div>
                                    <div class="form-check mb-3 me-3">
                                        <input class="form-check-input" type="radio" name="opcion" id="opcion3" value="3" required>
                                        <label class="form-check-label" for="opcion3">
                                            Tarjeta bancaria
                                        </label>
                                    </div>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Observaciones:</label>
                                <input type="text" class="form-control" id="observaciones_e" name="observaciones_e" placeholder="Observaciones">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                            <button type="submit" class="btn btn-primary" name="guardar_pago">Guardar Pago</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <script src="../js/bootstrap.bundle.min.js"></script>
        <script>
            var p;
            $(document).ready(function () {
                var c = $('#compras').dataTable({
                    language: {
                        "decimal": "",
                        "emptyTable": "No hay información",
                        "info": "Mostrando _START_ a _END_ de _TOTAL_ Entradas",
                        "infoEmpty": "Mostrando 0 to 0 of 0 Entradas",
                        "infoFiltered": "(Filtrado de _MAX_ total entradas)",
                        "infoPostFix": "",
                        "thousands": ",",
                        "lengthMenu": "Mostrar _MENU_ Entradas",
                        "loadingRecords": "Cargando...",
                        "processing": "Procesando...",
                        "search": "Buscar:",
                        "zeroRecords": "Sin resultados encontrados",
                        "paginate": {
                            "first": "Primero",
                            "last": "Ultimo",
                            "next": "Siguiente",
                            "previous": "Anterior"
                        }
                    },
                    footerCallback: function () {
                        var api = this.api();
                        $(api.column(4).footer()).html('Total de compras');
                        $(api.table().column(8).footer()).html(api.column(8, {page: 'current'}).data().sum().toFixed(2));
                    }
                }).makeEditable({
                    sUpdateURL: "../functions/actualiza_compra.php",
                    aoColumns: [
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        {
                            type: 'number',
                            indicator: 'guardando información...',
                            tooltip: 'Click para editar precio',
                            cssclass: 'required',
                            sColumnName: 'precio_compra'
                        },
                        {
                            type: 'number',
                            step: '0.001',
                            indicator: 'Guardando información...',
                            tooltip: 'Click para editar cantidad',
                            cssclass: 'required',
                            sColumnName: 'cantidad'
                        }, null, null, null, null
                    ],
                    fnOnEdited: function (status, sOldValue, sNewCellDisplayValue, aPos0, aPos1, aPos2, idTr) {
                        const table = document.getElementById('compras');
                        const rowId = idTr;
                        const rows = table.getElementsByTagName('tr');
                        let row = null;
                        for (let i = 0; i < rows.length; i++) {
                            if (rows[i].id === rowId) {
                                row = rows[i];
                                break;
                            }
                        }
                        if (row) {
                            const firstCell = row.cells[6];
                            const secondCell = row.cells[7];
                            const thirdCell = row.cells[8];
                            const firstValue = parseFloat(firstCell.innerText);
                            const secondValue = parseFloat(secondCell.innerText);
                            thirdCell.innerText = (firstValue * secondValue).toFixed(2);
                        }
                    }
                });

                p = $('#pagos').DataTable({
                    language: {
                        "decimal": "",
                        "emptyTable": "No hay información",
                        "info": "Mostrando _START_ a _END_ de _TOTAL_ Entradas",
                        "infoEmpty": "Mostrando 0 to 0 of 0 Entradas",
                        "infoFiltered": "(Filtrado de _MAX_ total entradas)",
                        "infoPostFix": "",
                        "thousands": ",",
                        "lengthMenu": "Mostrar _MENU_ Entradas",
                        "loadingRecords": "Cargando...",
                        "processing": "Procesando...",
                        "search": "Buscar:",
                        "zeroRecords": "Sin resultados encontrados",
                        "paginate": {
                            "first": "Primero",
                            "last": "Ultimo",
                            "next": "Siguiente",
                            "previous": "Anterior"
                        }
                    },
                    footerCallback: function () {
                        var api = this.api();
                        $(api.column(3).footer()).html('Total de pagos');
                        $(api.table().column(4).footer()).html(api.column(4, {page: 'current'}).data().sum().toFixed(2));
                    },
                    columnDefs: [
                        {className: 'dt-center', targets: [7]}
                    ]
                });

                $('#addRow').on('click', function () {
                    var myModal = new bootstrap.Modal(document.getElementById("agregaModal"), {});
                    $("#ModalLabelTitle").html("Agregar pago a proveedor");
                    $("#importe_e").val("");
                    $("#observaciones_e").val("");
                    myModal.show();
                    setTimeout(() => {
                        $("#importe_e").focus();
                    }, 500);
                });

                (function () {
                    'use strict'
                    var forms = document.querySelectorAll('.needs-validation')
                    Array.prototype.slice.call(forms).forEach(function (form) {
                        form.addEventListener('submit', function (event) {
                            if (!form.checkValidity()) {
                                event.preventDefault();
                                event.stopPropagation();
                            }
                            form.classList.add('was-validated');
                        }, false);
                    });
                })();
            });

            var myForm_pago = document.getElementById('form_pago');
            myForm_pago.addEventListener('submit', function (event) {
                event.preventDefault();
                if (myForm_pago.checkValidity() === false) {
                    event.stopPropagation();
                } else {
                    guarda_pago();
                    $('#agregaModal').modal('hide');
                }
                myForm_pago.classList.add('was-validated');
            });

            function guarda_pago() {
                var id_proveedor = $("#id_proveedor_e").val();
                var importe = $("#importe_e").val();
                var observaciones = $("#observaciones_e").val();
                var movimiento = 1;
                var tipo_pago = obtenerValorSeleccionado();
                var parametros = {
                    "movimiento": movimiento,
                    "importe": importe,
                    "tipo_pago": tipo_pago,
                    "observaciones": observaciones,
                    "id_proveedor": id_proveedor
                };
                $.ajax({
                    url: "../functions/edita_pagos_proveedor.php",
                    data: parametros,
                    dataType: "json",
                    type: "POST",
                    async: false,
                    success: function (response) {
                        if (response && response[0] && response[0].id_pago > 0) {
                            p.row.add([
                                response[0].id_pago,
                                response[0].fecha,
                                response[0].hora,
                                response[0].observaciones,
                                response[0].importe,
                                response[0].desc_pago,
                                response[0].usuario,
                                '<a href="javascript:cancelar_reactivar_pago(' + response[0].id_pago + ',2)" title="Eliminar" onclick="return confirm(\'¿Está seguro de cancelar el pago ' + response[0].id_pago + '?\')"><img class="imga p-1" src="../img/icons/x-circle.svg"></a> <a href="#" onclick="imprimir(\'' + response[0].id_pago + '\',\'' + response[0].fecha + '\',\'' + response[0].hora + '\',\'' + response[0].importe + '\',\'' + response[0].observaciones + '\')" title="Imprimir"><img class="imga" src="../img/icons/printer.svg"></a>'
                            ]).draw(false);
                            $('#suma_total').html('Saldo: ' + (parseFloat(response[0].efectivo)).toFixed(2));
                            imprimir(response[0].id_pago, response[0].fecha, response[0].hora, response[0].importe, response[0].observaciones);
                        }
                    },
                    error: function (response) {
                        console.log(response);
                        alert('Error al guardar el pago.');
                    }
                });
            }

            function reconstruir() {
                if (confirm('¿Desea reconstruir el saldo del proveedor?')) {
                    var id_proveedor = $("#id_proveedor_e").val();
                    var parametros = {"id_proveedor": id_proveedor};
                    $.ajax({
                        url: "../functions/reconstruir_proveedor.php",
                        data: parametros,
                        dataType: "json",
                        type: "POST",
                        async: false,
                        success: function (response) {
                            if (response && response[0]) {
                                $('#suma_total').html('Saldo: ' + (parseFloat(response[0].saldo)).toFixed(2));
                            }
                        },
                        error: function (response) {
                            console.log(response);
                            alert('Error al reconstruir saldo.');
                        }
                    });
                }
            }

            function cancelar_reactivar(id_compra, id_consecutivo, movimiento) {
                $('#id_compra').val(id_compra);
                $('#id_consecutivo').val(id_consecutivo);
                $('#movimiento').val(movimiento);
                $('#form_cancelar').submit();
            }

            function cancelar_reactivar_pago(id_pago, movimiento_p) {
                $('#id_pago').val(id_pago);
                $('#movimiento_p').val(movimiento_p);
                $('#form_cancelar_pago').submit();
            }

            $('#datepicker1').datepicker({
                uiLibrary: 'bootstrap5',
                format: 'yyyy-mm-dd'
            });
            $('#datepicker2').datepicker({
                uiLibrary: 'bootstrap5',
                format: 'yyyy-mm-dd'
            });

            function imprimir(id, fecha, hora, importe, observaciones) {
                $("#td_pago_num").html('Número de pago: ' + id);
                $("#td_fecha").html('Fecha: ' + fecha);
                $("#td_hora").html('Hora: ' + hora);
                $("#td_importe").html(importe);
                $("#td_observaciones").html(observaciones);
                $("#td_saldo").html($("#suma_total").html());
                var ficha = document.getElementById('div_impresion');
                var altura = 480;
                var anchura = 630;
                var y = parseInt((window.screen.height / 2) - (altura / 2));
                var x = parseInt((window.screen.width / 2) - (anchura / 2));
                var ventimp = window.open('', '_blank', 'width=' + anchura + ',height=' + altura + ',top=' + y + ',left=' + x + ',toolbar=no,location=no,status=no,menubar=no,scrollbars=no,directories=no,resizable=no');
                ventimp.document.write('<html><head><title>Impresión de Pago</title></head><body>' + ficha.innerHTML + '</body></html>');
                ventimp.document.close();
                ventimp.focus();
                ventimp.print();
                ventimp.close();
            }

            function regresar() {
                window.location = "../mantenimientos/proveedores.php";
            }

            function compras(id_compra) {
                window.location = "../reportes/edicion_compras.php?id_compra=" + id_compra;
            }

            function obtenerValorSeleccionado() {
                var radioSeleccionado = document.querySelector('input[name="opcion"]:checked');
                if (radioSeleccionado) {
                    return radioSeleccionado.value;
                } else {
                    return 1;
                }
            }
        </script>      
    </body>
</html>
