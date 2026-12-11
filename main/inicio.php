<?php
// Initialize the session
session_start();
date_default_timezone_set('America/Mexico_City');

// Check if the user is logged in, if not then redirect him to login page
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    header("location: ../login/login.php");
    exit;
}
require_once "../functions/config.php";
require_once "../functions/bitacora_helper.php";
$id_sucursal = isset($_SESSION["id_sucursal"]) ? (int) $_SESSION["id_sucursal"] : 0;

if ($id_sucursal <= 0) {
    header("location: ../login/cambio_sucursal.php");
    exit;
}

if ((int) ($_SESSION["rol"] ?? 0) === 4) {
    header("location: ../repartidor/pedidos.php");
    exit;
}

// Validación de Bitácora de Inicio (Apertura)
// Solo para sucursales físicas locales; para GCP no debería aplicar.
if (!cc_es_entorno_gcp()) {
    $fecha_hoy_apertura = date('Y-m-d');
    $aperturaSesionValida = (int)($_SESSION['apertura_verificada_sucursal'] ?? 0) === $id_sucursal
        && ($_SESSION['apertura_verificada_fecha'] ?? '') === $fecha_hoy_apertura;
    if (!$aperturaSesionValida && !cc_verificar_bitacora_apertura($link, $id_sucursal, $fecha_hoy_apertura)) {
        header("location: ../control/inicio_dia.php?bloqueado=1");
        exit;
    }
}

$_SESSION['carpeta'] = '';

//Eliminar la venta
if (isset($_GET['accion']) && $_GET['accion'] === 'delete') {
    $fecha_ingreso = date('Y-m-d');
    $hora_ingreso = date('H:i:s');
    $id_usuario = $_SESSION["id"];

    $id_venta = mysqli_real_escape_string($link, (strip_tags($_GET["id"], ENT_QUOTES)));
    $cek = mysqli_query($link, "SELECT * FROM cc_det_ventas WHERE id_sucursal = '$id_sucursal' and id_venta = $id_venta");
    $sqlproductos = mysqli_fetch_assoc($cek);
    if (mysqli_num_rows($cek) == 0) {
        echo '<div class="alert alert-info alert-dismissable"><button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button> No se encontraron datos.</div>';
    } else {
        $movimiento = 2;
        $update2 = mysqli_query($link, "UPDATE cc_ventas SET "
                . "estatus = 2, "
                . "fecha_act='$fecha_ingreso', hora_act='$hora_ingreso', id_usuario_act='$id_usuario' "
                . "WHERE id_sucursal='$id_sucursal' and id_venta='$id_venta'");
        if ($update2) {
            $update3 = mysqli_query($link, "UPDATE cc_det_ventas SET "
                    . "estatus = 1, "
                    . "fecha_act='$fecha_ingreso', hora_act='$hora_ingreso', id_usuario_act='$id_usuario' "
                    . "WHERE id_sucursal='$id_sucursal' and id_venta='$id_venta'");
            $response_array [] = array('id_venta' => 0, 'id_consecutivo' => 0, 'id_cliente' => 0);
        } else {
            
        }
    }
}
// Extrae si se requiere clave externa
$descripcion_corta = 0;
$sql_clave = mysqli_query($link, "SELECT descripcion_corta FROM cc_claves WHERE nombre_clave = 'CLAVE_EXTERNA' and clave = '$id_sucursal'");
if ($sql_clave) {
    $sqlproductos = mysqli_fetch_assoc($sql_clave);
    if ($sqlproductos &&
            isset($sqlproductos['descripcion_corta']) &&
            $sqlproductos['descripcion_corta'] != '0' &&
            $sqlproductos['descripcion_corta'] !== 0 &&
            !empty($sqlproductos['descripcion_corta']) &&
            $sqlproductos['descripcion_corta'] !== null) {
        $descripcion_corta = $sqlproductos['descripcion_corta'];
    }
}

$qr_opiniones = [
    1 => [
        'imagen' => '../img/qr_opiniones_sucursal_1.png',
    ],
    2 => [
        'imagen' => '../img/qr_opiniones_sucursal_2.png',
    ],
];
$qr_opinion = $qr_opiniones[$id_sucursal] ?? null;
$qr_precio_imagen = '../img/qr_precios_sucursal_' . $id_sucursal . '.png';
$qr_precio = file_exists(__DIR__ . '/../img/qr_precios_sucursal_' . $id_sucursal . '.png')
        ? ['imagen' => $qr_precio_imagen]
        : null;
?>



<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Carnicerías "EL Cinco"">
        <meta name="author" content="Gerardo Bautista">
        <link rel="shortcut icon" href="../img/logo_1.png">
        <title>Carnicerías "EL Cinco"</title>
        <script src="../js/jquery-3.5.1.js"></script>
        <script src="../js/jquery.dataTables.min.js"></script>
        <script src="../js/sum().js"></script>
        <script src="../js/typeahead.js"></script>
        <script src="../js/jquery-ui.js"></script>
        <script src="../js/jquery.jeditable.js" type="text/javascript"></script>
        <script src="../js/jquery.dataTables.editable.js" type="text/javascript"></script>
        <script src="../js/jquery.jeditable.js" type="text/javascript"></script>
        <script src="../js/jquery.validate.js" type="text/javascript"></script>

        <style>
            @import "../css/bootstrap.css";

            .bd-placeholder-img {
                font-size: 1.125rem;
                text-anchor: middle;
                -webkit-user-select: none;
                -moz-user-select: none;
                user-select: none;
            }

            @media (min-width: 768px) {
                .bd-placeholder-img-lg {
                    font-size: 3.5rem;
                }
            }

            .b-example-divider {
                height: 3rem;
                background-color: rgba(0, 0, 0, .1);
                border: solid rgba(0, 0, 0, .15);
                border-width: 1px 0;
                box-shadow: inset 0 .5em 1.5em rgba(0, 0, 0, .1), inset 0 .125em .5em rgba(0, 0, 0, .15);
            }

            .b-example-vr {
                flex-shrink: 0;
                width: 1.5rem;
                height: 100vh;
            }

            .bi {
                vertical-align: -.125em;
                fill: currentColor;
            }

            .nav-scroller {
                position: relative;
                z-index: 2;
                height: 2.75rem;
                overflow-y: hidden;
            }

            .nav-scroller .nav {
                display: flex;
                flex-wrap: nowrap;
                padding-bottom: 1rem;
                margin-top: -1px;
                overflow-x: auto;
                text-align: center;
                white-space: nowrap;
                -webkit-overflow-scrolling: touch;
            }

            .typeahead {
                border: 1px solid #000;
                border-radius: 4px;
                padding: 8px 12px;
                max-width: 300px;
                min-width: 290px;
                color: #FFF;
            }
            .tt-menu {
                width:300px;
            }
            ul.typeahead{
                margin:0px;
                padding:0px 0px;
            }
            ul.typeahead.dropdown-menu li a {
                padding: 5px !important;
                border-bottom:#CCC 1px solid;
            }
            ul.typeahead.dropdown-menu li:last-child a {
                border-bottom:0px !important;
            }
            .lista-color {
                max-width: 450px;
                min-width: 290px;
                max-height:340px;
                border-radius:4px;
                text-align:left;
                margin:10px;
                margin-bottom:120px;
            }
            .Busca-pais {
                font-size:1.5em;
                color: #686868;
                font-weight: 700;
                text-align:left
            }
            .dropdown-menu>.active>a, .dropdown-menu>.active>a:focus, .dropdown-menu>.active>a:hover {
                text-decoration: none;
                background-color: #bfbfbf;
                outline: 0;
            }
            #tabla_preimpresion, #tabla_preimpresion th, #tabla_preimpresion td {
                border: 1px solid;
                border-collapse: collapse;
                font-size: 16px;
            }
            #preencabezado, #preencabezado tr, #preencabezado td {
                border-collapse: collapse;
                font-size: 16px ;
                text-align: center;
            }
            #venta tbody tr.stock-alerta td {
                background-color: #fff3cd !important;
            }
            #venta tbody tr.stock-agotado td {
                background-color: #f8d7da !important;
            }
            #venta tbody td[data-stock-label]::after {
                content: attr(data-stock-label);
                display: inline-block;
                margin-left: 8px;
                padding: 2px 6px;
                border-radius: 4px;
                font-size: 12px;
                font-weight: 700;
                line-height: 1.2;
                white-space: nowrap;
            }
            #venta tbody tr.stock-alerta td[data-stock-label]::after {
                color: #664d03;
                background-color: #ffec99;
                border: 1px solid #ffd43b;
            }
            #venta tbody tr.stock-agotado td[data-stock-label]::after {
                color: #842029;
                background-color: #f5c2c7;
                border: 1px solid #ea868f;
            }
        </style>


        <!-- Custom styles for this template -->
        <link href="../css/navbar.css" rel="stylesheet">
        <link href="../css/jquery.dataTables.min.css" rel="stylesheet">


    </head>
    <body>
        <main>
            <div class="container">
                <?php require_once "../components/nav.php" ?>
                <?php if ($id_sucursal == 9): ?>
                <!-- Panel Central de Pedidos Web Exclusivo para Sucursal 9: Tienda Online -->
                <div class="card shadow-sm border-danger my-3">
                    <div class="card-header bg-danger text-white d-flex align-items-center justify-content-between flex-wrap gap-2 py-2">
                        <div class="d-flex align-items-center">
                            <i class="bi bi-shop fs-4 me-2"></i>
                            <div>
                                <h5 class="m-0 fw-bold">Monitor Central de Pedidos Web (Todas las Sucursales)</h5>
                                <small class="text-white-50">Visualiza y gestiona todos los pedidos online entrantes en tiempo real</small>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-white text-danger fw-bold fs-6" id="badgeTotalOrders9">0 pedidos</span>
                            <button type="button" class="btn btn-sm btn-light fw-bold" onclick="cargarPedidosSucursal9(true)">
                                <i class="bi bi-arrow-clockwise me-1"></i> Actualizar
                            </button>
                            <a href="../admin_pedidos_web.php" class="btn btn-sm btn-outline-light fw-bold">
                                <i class="bi bi-box-arrow-up-right me-1"></i> Gestión Completa
                            </a>
                        </div>
                    </div>
                    <div class="card-body p-3">
                        <div class="d-flex gap-1 mb-2" id="btnGroupFiltro9">
                            <button type="button" class="btn btn-outline-secondary btn-sm active" onclick="filtrarPedidos9('')" id="btnF9All">Todos</button>
                            <button type="button" class="btn btn-outline-danger btn-sm" onclick="filtrarPedidos9('nuevo')" id="btnF9Nuevo">🔴 Nuevos</button>
                            <button type="button" class="btn btn-outline-warning text-dark btn-sm" onclick="filtrarPedidos9('en_preparacion')" id="btnF9Prep">🟡 En Preparación</button>
                            <button type="button" class="btn btn-outline-success btn-sm" onclick="filtrarPedidos9('completado')" id="btnF9Comp">🟢 Completados</button>
                        </div>
                        <div id="contenedorPedidos9" class="table-responsive" style="max-height: 420px; overflow-y: auto;">
                            <div class="text-center py-4">
                                <div class="spinner-border spinner-border-sm text-danger" role="status"></div>
                                <span class="ms-2 text-muted">Cargando pedidos online...</span>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <?php if ($id_sucursal != 9): ?>
                <div>
                    <div class="bg-light p-2 rounded text-center">
                        <div class="col-sm-8 mx-auto">
                            <h1>Punto de venta</h1>
                        </div>
                        <br>
                        <br>
                        <form>
                            <div class="row justify-content-center mb-3">

                                <div class="col-4 text-end" >
                                    <input type="text" class="form-control" placeholder="Código o descripción de producto" id="codigo" name="codigo" autocomplete="off">
                                </div>
                                <div class="col-4 text-start">
                                    <input class="btn btn-primary black bg-silver" type="submit" value="Agregar" id="addRow">
                                </div>
                            </div>
                        </form>
                        <div class="table-responsive">
                            <table id="venta" class="display" style="width:100%">
                                <thead>
                                    <tr>
                                        <th>Código</th>
                                        <th>Descripción</th>
                                        <th>Precio</th>
                                        <th>Cantidad</th>
                                        <?php
                                        if ($descripcion_corta == 1) {
                                            echo
                                            '<th>CVE E</th>';
                                        }
                                        ?>
                                        <th>Total</th>
                                        <th>Borrar</th>
                                    </tr>
                                </thead>
                                <?php
                                $estatus = 0;
                                if (isset($_GET['id_venta'])) {
                                    $id_venta = $_GET['id_venta'];
                                    $rowdetventas = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_det_ventas WHERE id_sucursal = '$id_sucursal' and id_venta = $id_venta"));
                                    $sqlventas = mysqli_query($link, "select * from cc_ventas where id_sucursal = '$id_sucursal' and id_venta = $id_venta");
                                    while ($rowv = mysqli_fetch_assoc($sqlventas)) {
                                        $codigo = $rowv['codigo'];
                                        $rowproducto = mysqli_fetch_assoc(mysqli_query($link, "SELECT codigo,descripcion,precio_venta FROM cc_productos WHERE id_sucursal = '$id_sucursal' and codigo = $codigo"));
                                        $precio_venta = $rowproducto['descripcion'];
                                        $total = round($rowv['precio_venta'] * $rowv['cantidad'], 2);
                                        echo '
                                    <tr id="' . $rowv['id_venta'] . ',' . $rowv['id_consecutivo'] . '">
                                        <td>' . $rowv['codigo'] . '</td>
                                        <td>' . $rowproducto['descripcion'] . '</td>
                                        <td>' . $rowv['precio_venta'] . '</td>
                                        <td>' . $rowv['cantidad'] . '</td>';
                                        if ($descripcion_corta == 1) {
                                            echo
                                            '<td>' . $rowv['clave_externa'] . '</td>';
                                        }
                                        echo '<td>' . $total . '</td>
                                        <td align="center">
                                            <a href="#" onclick="remove(this,' . $rowv['id_consecutivo'] . ')"><img class="imga" src="../img/icons/trash.svg"></a>
                                        </td>
                                    </tr>';
                                    }
                                    $id_cliente = $rowdetventas["id_cliente"];
                                    $estatus = $rowdetventas["estatus"];
                                    if ($id_cliente != '0') {
                                        $rowcliente = mysqli_fetch_assoc(mysqli_query($link, "SELECT CONCAT(nombre,' ',apellido_paterno,' ',apellido_materno) as nombre, credito FROM cc_clientes WHERE id_sucursal = '$id_sucursal' and id_cliente = $id_cliente"));
                                    }
                                }
                                ?> 
                                <tfoot>
                                    <tr>
                                        <th></th>
                                        <th></th>
                                        <?php
                                        if ($descripcion_corta == 1) {
                                            echo
                                            '<th></th>';
                                        }
                                        ?>
                                        <th></th>
                                        <th>Total de venta</th>
                                        <th id="total_venta"></th>
                                        <th></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <div id="alert_cliente">
                        </div>

                        <br>
                        <div class="align-content-center ">
                            <a href="#" onclick="agrega_cliente()" class="btn btn-primary m-1" role="button">Agrega cliente</a>
                            <a href="inicio.php" class="btn btn-primary m-1" role="button">Nueva venta</a>
                            <a href="#" onclick="elimina_venta()" class="btn btn-primary m-1" role="button">Eliminar venta</a>
                            <a href="#" onclick="abrir_caja()" class="btn btn-primary m-1" role="button" id="btn_abrir">Abrir Caja</a>
                            <a href="#" onclick="cerrar_venta()" class="btn btn-primary m-1" role="button" id="btn_cerrarventa">Cerrar venta</a>

                        </div>
                        <br>
                        <div class="table-responsive" id="div_impresion" style="display:none" >
                            <style>
                                #tabla_impresion, #tabla_impresion th, #tabla_impresion td {
                                    border: 1px solid;
                                    border-collapse: collapse;
                                    font-size: 10px;
                                }
                                #encabezado, #encabezado tr, #encabezado td {
                                    border-collapse: collapse;
                                    font-size: 13px ;
                                    text-align: center;
                                }
                                .ticket_qr {
                                    text-align: center;
                                    margin-top: 10px;
                                    flex: 1 1 0;
                                    min-width: 0;
                                }
                                .ticket_qr p {
                                    margin: 3px 0;
                                    font-size: 10px;
                                }
                                .ticket_qr img {
                                    width: 90px;
                                    height: 90px;
                                }
                                .ticket_qr_grid {
                                    display: flex;
                                    justify-content: center;
                                    gap: 8px;
                                    align-items: flex-start;
                                    flex-wrap: nowrap;
                                    width: 100%;
                                }
                            </style>
                            <div style="text-align: center">
                                <h3><?php echo $_SESSION["desc_sucursal"]; ?></h3>
                            </div>
                            <div style="text-align: center">
                                <div id="header_info">
                                    <table id="encabezado"  style="width:100%;">
                                        <tr><td id="td_venta">Número venta: 
                                                <?php
                                                if (isset($_GET['id_venta'])) {
                                                    echo $id_venta;
                                                }
                                                ?>
                                            </td></tr>
                                        <tr><td id="td_fecha">Fecha: 
                                                <?php
                                                if (isset($_GET['id_venta'])) {
                                                    echo $rowdetventas['fecha_ingreso'];
                                                }
                                                ?>
                                            </td></tr>
                                        <tr><td id="td_hora">Hora: 
                                                <?php
                                                if (isset($_GET['id_venta'])) {
                                                    echo $rowdetventas['hora_ingreso'];
                                                }
                                                ?>
                                            </td></tr>
                                        <tr><td id="td_cliente">
                                                <?php
                                                if (isset($_GET['id_venta'])) {
                                                    if ($id_cliente != '0') {
                                                        echo 'Cliente: ' . $rowcliente["nombre"];
                                                    }
                                                }
                                                ?>
                                            </td></tr>
                                    </table>    
                                </div>
                            </div>
                            <div style="text-align: center">
                                <img src="../img/logo_1.jpeg" alt="MDN" width="100" height="100">
                            </div>
                            <table id="tabla_impresion"  style="width:100%;">
                                <thead>
                                    <tr>
                                        <th>Descripción</th>
                                        <th>Precio</th>
                                        <th>Cantidad</th>
                                        <?php
                                        if ($descripcion_corta == 1) {
                                            echo
                                            '<th>CVE E</th>';
                                        }
                                        ?>
                                        <th>Importe</th>
                                    </tr>
                                </thead>
                                <tbody>
                                </tbody>
                                <tfoot>
                                    <?php
                                    if ($descripcion_corta == 1) {
                                        $colspan = 4;
                                    } else {
                                        $colspan = 3;
                                    }
                                    ?>
                                    <tr>
                                        <th colspan="<?php echo $colspan ?>" style="border-bottom: hidden;border-left: hidden; text-align: right; font-size:15">Total Venta</th>
                                        <th style="font-size:15" id="total_venta_i"></th>
                                    </tr>
                                    <tr>
                                        <th colspan="<?php echo $colspan ?>" style="border-bottom: hidden;border-left: hidden; text-align: right">Importe recibido</th>
                                        <th id="recibido_i"></th>
                                    </tr>
                                    <tr>
                                        <th colspan="<?php echo $colspan ?>" style="border-bottom: hidden;border-left: hidden; text-align: right">Cambio</th>
                                        <th id="cambio_i"></th>
                                    </tr>
                                </tfoot>                            
                            </table>
                            <?php if ($qr_opinion !== null || $qr_precio !== null) { ?>
                                <div class="ticket_qr_grid">
                                    <?php if ($qr_opinion !== null) { ?>
                                        <div class="ticket_qr">
                                            <p><strong>Tu opini&oacute;n nos ayuda a mejorar</strong></p>
                                            <p>Calif&iacute;canos en Google</p>
                                            <img src="<?php echo $qr_opinion['imagen']; ?>" alt="QR opiniones Google">
                                        </div>
                                    <?php } ?>
                                    <?php if ($qr_precio !== null) { ?>
                                        <div class="ticket_qr">
                                            <p><strong>Consulta nuestros precios</strong></p>
                                            <p>Lista de menudeo por sucursal</p>
                                            <img src="<?php echo $qr_precio['imagen']; ?>" alt="QR precios menudeo">
                                        </div>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                            <br><br><br><br>
                        </div>
                        <!-- Div de impresión para abrir caja -->
                        <div class="table-responsive" id="div_impresion_abrir" style="display:none">
                            <style>
                                #tabla_impresion_a, #tabla_impresion_a th, #tabla_impresion_a td {
                                    border: 1px solid;
                                    border-collapse: collapse;
                                    font-size: 10px;
                                }
                                #encabezado_a, #encabezado_a tr, #encabezado_a td {
                                    border-collapse: collapse;
                                    font-size: 13px ;
                                    text-align: center;
                                }
                            </style>
                            <div style="text-align: center">
                                <h3><?php echo $_SESSION["desc_sucursal"]; ?></h3>
                            </div>
                            <div style="text-align: center">
                                <div id="header_info">
                                    <table id="encabezado_a"  style="width:100%;">
                                        <tr><td id="td_fecha_a">Fecha: 
                                            </td></tr>
                                        <tr><td id="td_hora_a">Hora: 
                                            </td></tr>
                                    </table>
                                </div>
                            </div>
                            <div style="text-align: center">
                                <img src="../img/logo_1.jpeg" alt="MDN" width="100" height="100">
                            </div>
                            <table id="tabla_impresion_a"  style="width:100%;">
                                <tr>
                                    <th>Comentarios</th>
                                </tr>
                                <tr>
                                    <td id="td_comentarios_a"></td>
                                </tr>
                            </table>
                            <br><br><br><br>
                        </div>
                        <br>
                        <br>
                        <br>
                        <div class="col-sm-8 mx-auto d-flex justify-content-between align-items-center mb-2" style="max-width: 65%; gap: .5rem;">
                            <h3 class="mb-0">Ventas pendientes</h3>
                            <div class="d-flex align-items-center gap-2 flex-wrap justify-content-end">
                                <button type="button" class="btn btn-outline-danger btn-sm fw-bold shadow-sm" onclick="extraerPedidosGCP()" id="btnSyncGcp" title="Extraer ventas online desde el servidor central de GCP">
                                    <i class="bi bi-cloud-arrow-down-fill me-1"></i> Extraer ventas online
                                </button>
                                <a href="../admin_pedidos_web.php" class="btn btn-outline-primary btn-sm fw-bold shadow-sm" title="Abrir gestión de pedidos web de esta sucursal">
                                    <i class="bi bi-box-arrow-up-right me-1"></i> Gestión de pedidos
                                </a>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table id="det_ventas" class="table_ventas table-striped table-hover" style="width:65%" >
                                <thead>
                                    <tr>
                                        <th>Id</th>
                                        <th>Hora</th>
                                        <th>Online</th>
                                        <th>Acciones</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php
                                $sqldetventas = mysqli_query($link, "select * from cc_det_ventas where id_sucursal = '$id_sucursal' and estatus = 0");
                                while ($rowv = mysqli_fetch_assoc($sqldetventas)) {
                                    echo '
                                    <tr id="fila' . $rowv['id_venta'] . '">
                                        <td>' . $rowv['id_venta'] . '</td>
                                        <td>' . $rowv['hora_ingreso'] . '</td>
                                        <td><span class="badge bg-secondary">No</span></td>
                                        <td align="center">
                                            <a href="?accion=delete&id=' . $rowv['id_venta'] . '" title="Eliminar" onclick="return confirm(\'¿Esta seguro de borrar venta ' . $rowv['id_venta'] . '?\')"><img class="imga" src="../img/icons/trash.svg"></a>
                                            <a href="?id_venta=' . $rowv['id_venta'] . '" title="Seleccionar venta"><img class="imga" src="../img/icons/pencil-square.svg"></a>
                                        </td>
                                    </tr>';
                                }

                                // Pedidos online pendientes
                                $condWeb = ($id_sucursal == 9)
                                    ? "WHERE p.estatus IN ('nuevo', 'en_preparacion')"
                                    : "WHERE p.id_sucursal = '$id_sucursal' AND p.estatus IN ('nuevo', 'en_preparacion')";
                                $sqlweb = mysqli_query($link, "SELECT p.*, s.desc_sucursal 
                                    FROM cc_pedidos_web p 
                                    LEFT JOIN cc_sucursales s ON p.id_sucursal = s.id_sucursal 
                                    $condWeb ORDER BY p.id_pedido DESC");
                                if ($sqlweb) {
                                    while ($roww = mysqli_fetch_assoc($sqlweb)) {
                                        $horaW = date('H:i:s', strtotime($roww['fecha_ingreso']));
                                        $isNuevo = ($roww['estatus'] === 'nuevo');
                                        $badgeClass = $isNuevo ? 'bg-danger text-white' : 'bg-warning text-dark';
                                        $badgeTxt = $isNuevo ? 'Sí (Nuevo)' : 'Sí (En Prep.)';
                                        $sucLabel = ($id_sucursal == 9) ? '<small class="text-danger fw-bold d-block">(' . htmlspecialchars($roww['desc_sucursal'] ?? ('Suc. ' . $roww['id_sucursal'])) . ')</small>' : '';
                                        echo '
                                        <tr id="fila_web_' . $roww['id_pedido'] . '" class="table-warning">
                                            <td>
                                                <strong class="text-danger">#' . $roww['id_pedido'] . '</strong>' . $sucLabel . '
                                                <small class="text-muted d-block">' . htmlspecialchars($roww['cliente_nombre']) . '</small>
                                            </td>
                                            <td>' . $horaW . '</td>
                                            <td><span class="badge ' . $badgeClass . ' fw-bold"><i class="bi bi-globe me-1"></i>' . $badgeTxt . '</span></td>
                                            <td align="center">
                                                <a href="#" onclick="cancelarPedidoWebInicio(' . $roww['id_pedido'] . '); return false;" title="Cancelar pedido web"><img class="imga" src="../img/icons/trash.svg"></a>
                                                <a href="#" onclick="abrirModalPedidoWeb(' . $roww['id_pedido'] . '); return false;" title="Ver detalle e imprimir" class="ms-1 text-danger"><i class="bi bi-eye-fill fs-5"></i></a>
                                                <a href="#" onclick="cargarPedidoAPos(' . $roww['id_pedido'] . '); return false;" title="Cargar / Extraer pedido al Punto de Venta" class="ms-1 text-primary"><i class="bi bi-cart-plus-fill fs-5"></i></a>
                                            </td>
                                        </tr>';
                                    }
                                }
                                ?>  
                                </tbody>
                                <tfoot>  
                                </tfoot>
                            </table> 
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </main>

        <!-- Modal para complementar el producto a vender -->
        <div class="modal fade modal-lg" id="editModal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="ModalLabelTitle1">Agregar producto</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form class="needs-validation" action="#" method="post" novalidate id="form_producto">
                        <?php
                        if (isset($_GET['id_venta'])) {
                            echo'
                            <input type="hidden" name="id_venta" id="id_venta" value = "' . $_GET['id_venta'] . '">';
                        } else {
                            echo'
                            <input type="hidden" name="id_venta" id="id_venta" value = "0">';
                        }
                        ?>
                        <input type="hidden" name="estatus" id="estatus" value = "<?php echo $estatus ?>">
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="descripcion" class="form-label">Código</label>
                                <div class="input-group">
                                    <label for="codigo" class="form-label" id="codigo_e"></label>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="descripcion" class="form-label">Descripción</label>
                                <div class="input-group">
                                    <label for="descripcion" class="form-label" id="descripcion_e"></label>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="precioventa" class="form-label">Precio venta</label>
                                <div class="input-group has-validation">
                                    <input type="number" step="0.01" class="form-control" id="precio_venta_e" name="precio_venta_e" placeholder="Precio de venta" autocomplete="off" required>
                                    <div class="invalid-feedback">
                                        Favor de ingresar precio de venta.
                                    </div>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="almacen" class="form-label">Cantidad</label>
                                <div class="input-group has-validation">
                                    <input type="number" step="0.001" class="form-control" id="cantidad_e" name="almacen_e" placeholder="kg de producto" autocomplete="off" required onkeyup="calculatotal(this.value);" min = 0.01>
                                    <div class="invalid-feedback">
                                        Cantidad
                                    </div>
                                </div>
                            </div>
                            <?php
                            if ($descripcion_corta == 1) {
                                echo
                                '<div class="mb-3" >';
                            } else {
                                echo
                                '<div class="mb-3 d-none">';
                            }
                            ?>
                            <label for="clave_externa" class="form-label">Clave externa</label>
                            <input type="text" class="form-control" id="clave_externa_e" name="clave_ext_e" placeholder="Clave externa" autocomplete="off">
                        </div>
                        <div class="mb-3">
                            <label for="almacen" class="form-label">Total</label>
                            <div class="input-group has-validation">
                                <input type="number" step="0.01" class="form-control" id="total_e" name="total_e" placeholder="Total" autocomplete="off" required onkeyup="calculacantidad(this.value)">
                                <div class="invalid-feedback">
                                    Total
                                </div>
                            </div>
                        </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                    <button type="submit" class="btn btn-primary" name="editar">Guardar</button>
                </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal para consultar y procesar Pedido Online -->
    <div class="modal fade modal-lg" id="modalPedidoWeb" tabindex="-1" aria-labelledby="modalPedidoWebLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow border-0">
                <div class="modal-header bg-danger text-white py-2">
                    <h5 class="modal-title fw-bold" id="modalPedidoWebLabel"><i class="bi bi-basket-fill me-2"></i> Detalle de Pedido Online</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-3" id="modalPedidoWebContent">
                    <div class="text-center py-4"><div class="spinner-border text-danger"></div></div>
                </div>
                <div class="modal-footer bg-light py-2" id="modalPedidoWebFooter">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal para agreagar cliente -->
    <div class="modal fade modal-lg" id="Modalclientes" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="ModalLabelTitle2"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form class="needs-validation" action="#" method="post" novalidate id="form_cliente">
                    <?php
                    if (isset($_GET['id_venta'])) {
                        echo'
                            <input type="hidden" name="id_cliente" id="id_cliente" value = "' . $rowdetventas['id_cliente'] . '">';
                    } else {
                        echo'
                            <input type="hidden" name="id_cliente" id="id_cliente" value = "0">';
                    }
                    ?>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="descripcion" class="form-label">Cliente</label>
                            <div class="input-group">
                                <input type="text" class="form-control" placeholder="Nombre del cliente" id="cliente" name="cliente" autocomplete="off">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal para cierre de venta -->
    <div class="modal fade modal-lg" id="Modalventa" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="ModalLabelTitle3">Nuevo mensaje</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form class="needs-validation" action="#" method="post" novalidate id="form_venta">
                    <input type="hidden" name="id_empleado" id="id_empleado" value = "0">
                    <div class="modal-body">
                        <div class="alert alert-danger mb-3" id="alert_modal_venta" style="display:none;" role="alert"></div>
                        <div class="mb-3">
                            <label for="descripcion" class="form-label">Total de venta:</label>
                            <div class="input-group">
                                <label for="descripcion" class="form-label" id="total_v"></label>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="pago" class="form-label">Pago</label>
                            <div class="input-group has-validation">
                                <!-- Radio Button 1 -->
                                <div class="form-check mb-3 me-3"> <!-- mb-3 agrega un margen inferior -->
                                    <input class="form-check-input" type="radio" name="opcion" id="opcion1" value="1" checked required>
                                    <label class="form-check-label" for="opcion1">
                                        Efectivo
                                    </label>
                                </div>

                                <!-- Radio Button 2 -->
                                <div class="form-check mb-3 me-3"> <!-- mb-3 agrega un margen inferior -->
                                    <input class="form-check-input" type="radio" name="opcion" id="opcion2" value="2" required>
                                    <label class="form-check-label" for="opcion2">
                                        Transferencia
                                    </label>
                                </div>

                                <!-- Radio Button 3 -->
                                <div class="form-check mb-3 me-3"> <!-- mb-3 agrega un margen inferior -->
                                    <input class="form-check-input" type="radio" name="opcion" id="opcion3" value="3" required>
                                    <label class="form-check-label" for="opcion3">
                                        Tarjeta bancaria
                                    </label>
                                </div>
                                <div class="form-check mb-3 me-3">
                                    <input class="form-check-input" type="radio" name="opcion" id="opcion4" value="4" required>
                                    <label class="form-check-label" for="opcion4">Mixto</label>
                                </div>
                            </div>
                        </div>
                                                <div class="row mb-3" id="desglose_mixto" style="display:none">
                            <div class="col-4"><label class="form-label" for="importe_efectivo">Efectivo</label><input type="number" step="0.01" min="0" class="form-control" id="importe_efectivo" value="0"></div>
                            <div class="col-4"><label class="form-label" for="importe_transferencia">Transferencia</label><input type="number" step="0.01" min="0" class="form-control" id="importe_transferencia" value="0"></div>
                            <div class="col-4"><label class="form-label" for="importe_tarjeta">Tarjeta</label><input type="number" step="0.01" min="0" class="form-control" id="importe_tarjeta" value="0"></div>
                            <div class="form-text" id="total_mixto"></div>
                        </div>
                        <div class="mb-3" id="div_importe_recibido">
                            <label for="precioventa" class="form-label">Importe recibido</label>
                            <div class="input-group has-validation">
                                <input type="number" step="0.01" class="form-control" id="pago_v" name="pago_v" placeholder="Efectivo" autocomplete="off" required min="0" onkeyup="calculacambio()">
                                <div class="invalid-feedback">
                                    Mayor que 0
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="almacen" class="form-label">Cambio</label>
                            <div class="input-group has-validation">
                                <label for="descripcion" class="form-label" id="cambio_v">0.00</label>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="descripcion" class="form-label">Empleado:</label>
                            <div class="input-group">
                                <input type="text" class="form-control" placeholder="Ingrese el empleado que atendió" id="empleados" name="cliente" autocomplete="off">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <?php
                            if (tienePermiso('ver')) {
                                echo '
                                <button type="button" class="btn btn-primary" data-bs-dismiss="modal" onclick="preimpresion()">Imprimir</button>';
                            }
                            ?>
                            <button type="submit" class="btn btn-primary">CERRAR VENTA</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal para abrir caja-->
    <div class="modal fade modal-lg" id="Modalabrir" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Abrir caja</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form class="needs-validation" action="#" method="post" novalidate id="form_abrir">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="comentarios" class="form-label">Comentarios</label>
                            <div class="input-group has-validation">
                                <textarea class="form-control" id="comentarios_v" name="comentarios_v" placeholder="Comentarios" autocomplete="off" required></textarea>
                                <div class="invalid-feedback">
                                    Favor de ingresar el comentario
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-primary">Imprimir</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal para previsualizar la impresión-->
    <div class="modal fade modal-lg" id="Modal_pre_impresion" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Previsualización venta</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form class="needs-validation" action="#" method="post" novalidate id="form_pre_imprimir">
                    <div class="modal-body">
                        <div class="mb-3" id="body_pre_impresion">

                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-primary">Aceptar</button>
                        </div>
                    </div>
                </form>';
            </div>
        </div>
    </div>

    <br>
    <br>

    <script src="../js/bootstrap.bundle.min.js"></script>
    <script>
                                    var tD;
                                    var td;
                                    $(document).ready(function () {
                                        if ($('#venta').length) {
                                            $('#venta').DataTable({
                                                paging: false,
                                                ordering: false,
                                                info: false,
                                                searching: false,
                                                footerCallback: function (tfoot, data, start, end, display) {
                                                    if (data.length > 0)
                                                        $('#btn_cerrarventa').removeClass('disabled');
                                                    else
                                                        $('#btn_cerrarventa').addClass('disabled');
                                                },
                                                columnDefs: [
                                                    {width: '70px', targets: [5]},
                                                    {className: 'dt-left', targets: '_all'},
                                                    {className: 'dt-center', targets: [5]}
                                                ],
                                                language: {zeroRecords: 'Sin productos'}
                                            });

                                            makeEditable();
                                            sumaTotal();
                                        }

                                        if ($('#det_ventas').length) {
                                            var t1 = $('#det_ventas').DataTable(
                                                    {
                                                        paging: false,
                                                        ordering: false,
                                                        info: false,
                                                        searching: false,
                                                        columnDefs: [
                                                            {width: '70px', targets: [3]}, {className: 'dt-left', targets: '_all'}, ],
                                                        language: {zeroRecords: 'Sin Ventas pendientes'}
                                                    }
                                            );
                                        }



                                        var counter = 1;
                                        $('#addRow').on('click', function () {
                                            var $this = $(this);
                                            var parametros = {"busqueda": $("#codigo").val()};
                                            $.ajax({
                                                type: "POST", //we are using POST method to submit the data to the server side
                                                url: "../functions/extrae_producto.php", // get the route value
                                                data: parametros, // our serialized array data for server side
                                                dataType: 'json',
                                                //var parametros = {"codigo" : $("#codigo").val()}
                                                beforeSend: function () {//We add this before send to disable the button once we submit it so that we prevent the multiple click
                                                    $this.attr('disabled', true).html("Processing...");
                                                },
                                                success: function (response) {//once the request successfully process to the server side it will return result here
                                                    $this.attr('disabled', false);
                                                    // We will display the result using alert
                                                    // $peso = ( response[0].peso / 1000);
                                                    console.log(response);
                                                    if (response[0].total == 0)
                                                    {
                                                        var myModal = new bootstrap.Modal(document.getElementById("editModal"), {});
                                                        myModal.show();
                                                        $("#ModalLabelTitle1").html("Agregar cantidad y/o total");
                                                        $("#codigo_e").html(response[0].codigo);
                                                        $("#descripcion_e").html(response[0].descripcion);
                                                        $("#precio_venta_e").val(response[0].precio_venta);
                                                        $("#cantidad_e").val("");
                                                        $("#total_e").val("");
                                                        $("#clave_externa_e").val("");
                                                        setTimeout(() => {
                                                            $("#cantidad_e").focus();
                                                        }, 500);

                                                    } else {
                                                        edita_venta(response[0].codigo, response[0].peso, response[0].precio_venta, 0, 1, '', '');
                                                    }
                                                    $("#codigo").val("");
                                                    $("#codigo").focus();
                                                },
                                                error: function (XMLHttpRequest, textStatus, errorThrown, response) {
                                                    console.log(response);
                                                    $this.attr('disabled', false);
                                                    alert('Agregar datos de entrada');
                                                }
                                            });

                                        });
                                        //$('#addRow').click();

                                        $('#codigo').typeahead({
                                            source: function (busqueda, resultado) {
                                                $.ajax({
                                                    url: "../functions/consulta_productos.php",
                                                    data: 'busqueda=' + busqueda,
                                                    dataType: "json",
                                                    type: "POST",
                                                    success: function (data) {
                                                        resultado($.map(data, function (item) {
                                                            return getdesc(item);
                                                        }));
                                                    },
                                                    error: function (response) {
                                                        alert(response);
                                                    }
                                                });
                                            },
                                            minLength: 2,
                                            delay: 600
                                        });

                                        $('#cliente').typeahead({
                                            source: function (busqueda, process) {
                                                $.ajax({
                                                    url: "../functions/consulta_clientes.php",
                                                    data: 'busqueda=' + busqueda,
                                                    dataType: "json",
                                                    type: "POST",
                                                    async: false,
                                                    success: function (data) {
                                                        var suggestions = [];
                                                        process(data);
                                                    },
                                                    error: function (response) {
                                                        console.log(response);
                                                        alert('Error');
                                                    }
                                                });
                                            },
                                            display: 'name',
                                            val: 'id',
                                            afterSelect: function (item) {
                                                agrega_alerta(item.name, item.id, item.credito);
                                                $("#td_cliente").html('Cliente: ' + item.name);
                                            },
                                            minLength: 2,
                                            delay: 600
                                        });
                                        var enterSeleccionoCliente = false;
                                        $('#cliente').on('keydown', function (event) {
                                            if (event.key === 'Enter') {
                                                enterSeleccionoCliente = $('.typeahead.dropdown-menu:visible').length > 0;
                                                event.preventDefault();
                                            }
                                        });
                                        $('#cliente').on('keyup', function (event) {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                if (enterSeleccionoCliente) {
                                                    enterSeleccionoCliente = false;
                                                    return;
                                                }
                                                bootstrap.Modal.getOrCreateInstance(document.getElementById("Modalclientes")).hide();
                                                $("#codigo").focus();
                                            }
                                        });
                                        //Tablajeros cierre de venta
                                        $('#empleados').typeahead({
                                            source: function (busqueda, process) {
                                                $.ajax({
                                                    url: "../functions/consulta_empleados.php",
                                                    data: 'busqueda=' + busqueda,
                                                    dataType: "json",
                                                    type: "POST",
                                                    success: function (data) {
                                                        console.log(data);
                                                        // Procesa los resultados del servidor
                                                        var suggestions = [];
                                                        // Llama a la función de devolución de llamada con las sugerencias
                                                        process(data);
                                                    },
                                                    error: function (response) {
                                                        console.log(response);
                                                        alert('Error');
                                                    }
                                                });
                                            },
                                            display: 'name',
                                            val: 'id',
                                            afterSelect: function (item) {
                                                $("#id_empleado").val(item.id);
                                            },
                                            minLength: 2,
                                            delay: 100
                                        });

                                        $("#codigo").focus();

                                        $('.needs-validation').on('submit', function (event) {
                                            // Verifica si el formulario es válido
                                            if (!this.checkValidity()) {
                                                // Si el formulario no es válido, detiene el envío y muestra los mensajes de validación
                                                event.preventDefault();
                                                event.stopPropagation();
                                                this.classList.add('was-validated');
                                            } else {
                                                // Si el formulario es válido, cierra el modal
                                                $('#this').modal('hide');
                                            }
                                        });
<?php
if (isset($_GET['id_venta'])) {
    if ($id_cliente != '0') {
        echo
        '                                       agrega_alerta(\'' . $rowcliente["nombre"] . '\', ' . $rowdetventas["id_cliente"] . ',' . $rowcliente["credito"] . ');';
    }
}
?>
                                    });

                                    function getdesc(arreglo) {
                                        var desc = [arreglo.id] + ' - ' + [arreglo.name];
                                        return desc;
                                    }
                                    function remove(objeto, consecutivo) {
                                        var table = $('#venta').DataTable();
                                        table.row($(objeto).parents('tr')).remove().draw();
                                        edita_venta(0, 0, 0, consecutivo, 2, '', '');
                                        sumaTotal();
                                    }

                                    function calculatotal(valor)
                                    {
                                        $("#total_e").val((parseFloat($("#precio_venta_e").val()) * valor).toFixed(2));
                                    }

                                    function calculacantidad(valor)
                                    {
                                        $("#cantidad_e").val((valor / parseFloat($("#precio_venta_e").val())).toFixed(3));
                                    }
                                    function calculacambio()
                                    {
                                        var tipo = obtenerValorSeleccionado();
                                        var total_venta = parseFloat($("#total_venta").html()) || 0;

                                        if (tipo === '1') {
                                            var valor = 0;
                                            if (!isNaN($("#pago_v").val()) && $("#pago_v").val() !== '') {
                                                valor = parseFloat($("#pago_v").val());
                                            }
                                            var cambio = valor - total_venta;
                                            if (cambio < 0) {
                                                $("#cambio_v").html('0.00');
                                            } else {
                                                $("#cambio_v").html(cambio.toFixed(2));
                                            }
                                        } else if (tipo === '4') {
                                            var efe = parseFloat($('#importe_efectivo').val()) || 0;
                                            var tra = parseFloat($('#importe_transferencia').val()) || 0;
                                            var tar = parseFloat($('#importe_tarjeta').val()) || 0;
                                            var suma = efe + tra + tar;
                                            var exceso = suma - total_venta;
                                            if (exceso > 0 && efe >= exceso) {
                                                $("#cambio_v").html(exceso.toFixed(2));
                                            } else {
                                                $("#cambio_v").html('0.00');
                                            }
                                        } else {
                                            $("#cambio_v").html('0.00');
                                        }
                                    }

                                    var myForm_prodct = document.getElementById('form_producto');
                                    myForm_prodct.addEventListener('submit', function (event) {
                                        event.preventDefault(); // Evitar que el formulario se envíe automáticamente
                                        // Validar el formulario
                                        if (myForm_prodct.checkValidity() === false) {
                                            // Si hay errores, no hacer nada
                                            event.stopPropagation();
                                        } else {
                                            $('#editModal').modal('hide');
                                            agregarDatos();// Llama a la función JavaScript para agregar a la tabla

                                        }
                                        // Agregar la clase "was-validated" para mostrar los errores
                                        myForm_prodct.classList.add('was-validated');
                                    });
                                    document.getElementById("form_cliente").addEventListener("submit", function (event) {
                                        event.preventDefault(); // Evita que el formulario se envíe automáticamente
                                        bootstrap.Modal.getOrCreateInstance(document.getElementById("Modalclientes")).hide();
                                        $("#codigo").focus();
                                    });

                                    var myForm_venta = document.getElementById('form_venta');
                                    myForm_venta.addEventListener('submit', function (event) {
                                        event.preventDefault(); // Evitar que el formulario se envíe automáticamente
                                        // Validar el formulario
                                        if (myForm_venta.checkValidity() === false) {
                                            event.stopPropagation();
                                        } else {
                                            var btnGuardar = myForm_venta.querySelector('button[type="submit"]');
                                            if (btnGuardar && btnGuardar.disabled) {
                                                return;
                                            }
                                            if (btnGuardar) {
                                                btnGuardar.disabled = true;
                                                btnGuardar.textContent = 'Guardando...';
                                            }
                                            var ok = guarda_venta();
                                            if (ok) {
                                                $('#Modalventa').modal('hide');
                                            } else {
                                                if (btnGuardar) {
                                                    btnGuardar.disabled = false;
                                                    btnGuardar.textContent = 'Guardar';
                                                }
                                            }
                                        }
                                        myForm_venta.classList.add('was-validated');
                                    });

                                    document.addEventListener('keydown', function (event) {
                                        if (event.key === 'Enter' && event.ctrlKey) {
                                            // Acción a ejecutar cuando se presiona Ctrl + Enter
                                            if ($('#venta').DataTable().data().count() > 0)
                                            {
                                                cerrar_venta();
                                            }
                                        }
                                    });
                                    //eventos form pre-impresión
                                    var myForm_preimpresion = document.getElementById('form_pre_imprimir');
                                    myForm_preimpresion.addEventListener('submit', function (event) {
                                        event.preventDefault(); // Evitar que el formulario se envíe automáticamente
                                        abrepaginaimpresion('div_impresion');
                                        $('#Modal_pre_impresion').modal('hide');
                                        var myModal = new bootstrap.Modal(document.getElementById("Modalventa"), {});
                                        myModal.show();
                                        // Agregar la clase "was-validated" para mostrar los errores

                                    });
                                    $('#Modal_pre_impresion').on('hidden.bs.modal', function (e) {
                                        var myModal = new bootstrap.Modal(document.getElementById("Modalventa"), {});
                                        myModal.show();
                                    });

                                    function agregarDatos() {
                                        //$("#precio_venta_e").val();
                                        edita_venta($("#codigo_e").html(), $("#cantidad_e").val(), $("#precio_venta_e").val(), 0, 1, $("#clave_externa_e").val(), '');
                                        $("#codigo").val("");
                                        $("#codigo").focus();
                                    }

                                    function agregarCliente() {
                                        $("#precio_venta_e").val();
                                        edita_venta($("#codigo_e").html(), $("#cantidad_e").val(), $("#precio_venta_e").val(), 0, 1, '', '');
                                        $("#codigo").val("");
                                        $("#codigo").focus();
                                    }
                                    function getClaseAlertaStock(stockRestante, limiteStock) {
                                        stockRestante = parseFloat(stockRestante);
                                        limiteStock = parseFloat(limiteStock);
                                        if (isNaN(stockRestante)) {
                                            return '';
                                        }
                                        if (isNaN(limiteStock)) {
                                            limiteStock = 5;
                                        }
                                        if (stockRestante < 0) {
                                            return 'stock-agotado';
                                        }
                                        if (stockRestante < limiteStock) {
                                            return 'stock-alerta';
                                        }
                                        return '';
                                    }
                                    function aplicaAlertaStock(rowNode, stockRestante, limiteStock) {
                                        stockRestante = parseFloat(stockRestante);
                                        limiteStock = parseFloat(limiteStock);
                                        if (isNaN(stockRestante)) {
                                            return;
                                        }
                                        if (isNaN(limiteStock)) {
                                            limiteStock = 5;
                                        }
                                        var clase = getClaseAlertaStock(stockRestante, limiteStock);
                                        if (clase !== '') {
                                            $(rowNode).addClass(clase);
                                        }
                                        if (stockRestante < 0) {
                                            $(rowNode).find('td').eq(1).attr('data-stock-label', 'Sin stock');
                                        } else if (stockRestante < limiteStock) {
                                            $(rowNode).find('td').eq(1).attr('data-stock-label', 'Stock bajo: ' + stockRestante.toFixed(1));
                                        }
                                    }
                                    function edita_venta(codigo, cantidad, precio_venta, consecutivo, movimiento, clave_externa, tipo_producto)
                                    {
                                        id_cliente = $("#id_cliente").val();
                                        id_venta = $("#id_venta").val();
                                        id_empleado = $("#id_empleado").val();
                                        comentarios = $("#comentarios_v").val();

                                        tipo_pago = obtenerValorSeleccionado();
                                        importe_efectivo = $("#importe_efectivo").val() || 0;
                                        importe_transferencia = $("#importe_transferencia").val() || 0;
                                        importe_tarjeta = $("#importe_tarjeta").val() || 0;

                                        if (tipo_pago === '4') {
                                            importe_recibido = (parseFloat(importe_efectivo) || 0) + (parseFloat(importe_transferencia) || 0) + (parseFloat(importe_tarjeta) || 0);
                                        } else if (tipo_pago === '2' || tipo_pago === '3') {
                                            importe_recibido = parseFloat($("#total_venta").html()) || 0;
                                        } else {
                                            importe_recibido = $("#pago_v").val();
                                        }

                                        //id_consecutivo = $("#id_consecutivo").val();
                                        id_consecutivo = consecutivo;
                                        var parametros = {"codigo": codigo, "precio_venta": precio_venta, "cantidad": cantidad, "id_cliente": id_cliente, "id_venta": id_venta,
                                            "id_consecutivo": id_consecutivo, "movimiento": movimiento, "id_empleado": id_empleado, "importe_recibido": importe_recibido,
                                            "comentarios": comentarios, "tipo_pago": tipo_pago, "importe_efectivo": importe_efectivo, "importe_transferencia": importe_transferencia, "importe_tarjeta": importe_tarjeta, "clave_externa": clave_externa, "tipo_producto": tipo_producto};
                                        var exito = false;
                                        $.ajax({
                                            url: "../functions/edita_venta.php",
                                            data: parametros,
                                            dataType: "json",
                                            type: "POST",
                                            async: false,
                                            success: function (response) {
                                                exito = true;
                                                if (response && response[0] && response[0].id_venta) {
                                                    $("#id_venta").val(response[0].id_venta);
                                                }
                                                console.log(response);
                                                if (movimiento === 1)
                                                {
                                                    total = (parseFloat(precio_venta) * parseFloat(cantidad)).toFixed(2);
                                                    tD = $('#venta').DataTable();
                                                    var descripcionVenta = response[0].descripcion;
                                                    var accionBorrar = '<a href="#" onclick="remove(this,' + response[0].id_consecutivo + ');" title="Eliminar" class=".remove"><img src="../img/icons/trash.svg"></a>';

<?php
if ($descripcion_corta == 1) {
    echo 'var rowNode = tD.row.add([codigo, descripcionVenta, precio_venta, cantidad, response[0].clave_externa, total, accionBorrar]).node();';
} else {
    echo 'var rowNode = tD.row.add([codigo, descripcionVenta, precio_venta, cantidad, total, accionBorrar]).node();';
}
?>

                                                    rowNode.id = response[0].id_venta + ',' + response[0].id_consecutivo;
                                                    aplicaAlertaStock(rowNode, response[0].stock_restante, response[0].limite_stock);

                                                    tD.draw(false);
                                                    makeEditable();
                                                    sumaTotal();
                                                }
                                                if (movimiento === 3)
                                                {
                                                    $("#id_cliente").val(0);
                                                    location.href = "inicio.php";
                                                }
                                                if (movimiento === 5) {
                                                    $("#td_venta").html('Número de venta: ' + response[0].id_venta);
                                                    $("#td_fecha").html('Fecha: ' + response[0].fecha_ingreso);
                                                    $("#td_hora").html('Hora: ' + response[0].hora_ingreso);
                                                    //Realiza la impresión después de almacenar la información
                                                    imprSelec('div_impresion');
                                                    location.href = "inicio.php";
                                                }
                                                if (movimiento === 6) {
                                                    $("#td_comentarios_a").html(response[0].comentarios);
                                                    $("#td_fecha_a").html('Fecha: ' + response[0].fecha_ingreso);
                                                    $("#td_hora_a").html('Hora: ' + response[0].hora_ingreso);
                                                }
                                            },
                                            error: function (xhr) {
                                                console.log(xhr);
                                                exito = false;
                                                var msg = 'Ocurrió un error al guardar la venta.';
                                                if (xhr.responseJSON && xhr.responseJSON.error) {
                                                    msg = xhr.responseJSON.error;
                                                }
                                                if (movimiento === 5) {
                                                    mostrarErrorModalVenta(msg);
                                                }
                                            }
                                        });
                                        return exito;
                                    }
                                    function elimina_venta(codigo, cantidad, precio_venta, consecutivo, movimiento) {
                                        edita_venta(0, 0, 0, 0, 3, '', '');
                                    }
                                    function mostrarErrorModalVenta(mensaje) {
                                        $('#alert_modal_venta').html(mensaje).show();
                                    }
                                    function ocultarErrorModalVenta() {
                                        $('#alert_modal_venta').hide().empty();
                                    }
                                    function cerrar_venta(codigo, cantidad, precio_venta, consecutivo, movimiento) {
                                        ocultarErrorModalVenta();
                                        var btnG = document.querySelector('#form_venta button[type="submit"]');
                                        if (btnG) {
                                            btnG.disabled = false;
                                            btnG.textContent = 'Guardar';
                                        }
                                        var myModal = new bootstrap.Modal(document.getElementById("Modalventa"), {});
                                        myModal.show();
                                        $("#ModalLabelTitle3").html("Cerrar venta");
                                        $("#total_v").html($("#total_venta").html());
                                        var tipo = obtenerValorSeleccionado() || '1';
                                        actualizarVisibilidadFormaPago(tipo);
                                        setTimeout(() => {
                                            if (tipo === '1') {
                                                $("#pago_v").focus();
                                            } else if (tipo === '4') {
                                                $("#importe_efectivo").focus();
                                            }
                                        }, 500);
                                    }
                                    function agrega_cliente() {
                                        var myModal = new bootstrap.Modal(document.getElementById("Modalclientes"), {});
                                        myModal.show();
                                        $("#ModalLabelTitle2").html("Agregar cliente");
                                        $("#cliente").val("");
                                        setTimeout(() => {
                                            $("#cliente").focus();
                                        }, 500);
                                    }
                                    function agrega_alerta(nom_cliente, id_cliente, credito)
                                    {
                                        saldo = 0;
                                        parametros = {"id_cliente": id_cliente};
                                        $.ajax({
                                            url: "../functions/consulta_det_cliente.php",
                                            data: parametros,
                                            dataType: "json",
                                            type: "POST",
                                            async: false,
                                            success: function (data) {
                                                saldo = data[0].saldo;
                                            },
                                            error: function (response) {
                                                console.log(response);
                                                alert('Error');
                                            }
                                        });
                                        $("#id_cliente").val(id_cliente);
                                        edita_venta(0, 0, 0, 0, 4, '', '');
                                        $('#div_alert').remove();
                                        var wrapper = document.createElement('div').innerHTML = '<div class="alert alert-secondary alert-dismissible" role="alert" id="div_alert"><strong>CLIENTE:</strong> ' + nom_cliente + ' | Saldo: ' + saldo + ' <a href="#" onclick="elimina_cliente()" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>'
                                        $('#alert_cliente').append(wrapper);
                                    }
                                    function elimina_cliente() {
                                        $("#id_cliente").val(0);
                                        edita_venta(0, 0, 0, 0, 4, '', '');
                                        $("#td_cliente").html('');
                                    }
                                    function guarda_venta()
                                    {
                                        ocultarErrorModalVenta();
                                        var tipo = obtenerValorSeleccionado();
                                        var total = parseFloat($("#total_venta").html()) || 0;

                                        if (tipo === '1') {
                                            var pago = parseFloat($("#pago_v").val()) || 0;
                                            if (pago < total - 0.009) {
                                                mostrarErrorModalVenta('El importe recibido en efectivo es menor al total de la venta.');
                                                return false;
                                            }
                                        } else if (tipo === '4') {
                                            var efe = parseFloat($("#importe_efectivo").val()) || 0;
                                            var tra = parseFloat($("#importe_transferencia").val()) || 0;
                                            var tar = parseFloat($("#importe_tarjeta").val()) || 0;
                                            var suma = efe + tra + tar;
                                            if (suma < total - 0.009) {
                                                mostrarErrorModalVenta('La suma de efectivo, transferencia y tarjeta no alcanza el total de la venta.');
                                                return false;
                                            }
                                            var exceso = suma - total;
                                            if (exceso > 0.009 && efe < exceso - 0.009) {
                                                mostrarErrorModalVenta('La transferencia y tarjeta no pueden exceder el total de la venta.');
                                                return false;
                                            }
                                        }
                                        return edita_venta(0, 0, 0, 0, 5, '', '');
                                    }
                                    function llenadatosimpresion()
                                    {
                                        var tablaOriginal = document.getElementById('venta');
                                        var tbody = document.querySelector('#tabla_impresion tbody');
                                        $('#tabla_impresion tbody').empty();
                                        var columna2 = tablaOriginal.querySelectorAll('td:nth-child(2)');
                                        var columna3 = tablaOriginal.querySelectorAll('td:nth-child(3)');
                                        var columna4 = tablaOriginal.querySelectorAll('td:nth-child(4)');
                                        var columna5 = tablaOriginal.querySelectorAll('td:nth-child(5)');
<?php
if ($descripcion_corta == 1) {
    echo
    "var columna6 = tablaOriginal.querySelectorAll('td:nth-child(6)');";
}
?>
                                        columna2.forEach(function (elemento, index) {
                                            var nuevaFila = document.createElement('tr');
                                            var nuevaCelda2 = document.createElement('td');
                                            var nuevaCelda3 = document.createElement('td');
                                            var nuevaCelda4 = document.createElement('td');
                                            var nuevaCelda5 = document.createElement('td');
<?php
if ($descripcion_corta == 1) {
    echo
    "var nuevaCelda6 = document.createElement('td');";
}
?>
                                            nuevaCelda2.textContent = elemento.textContent;
                                            nuevaCelda3.textContent = columna3[index].textContent;
                                            nuevaCelda4.textContent = columna4[index].textContent;
                                            nuevaCelda5.textContent = columna5[index].textContent;
<?php
if ($descripcion_corta == 1) {
    echo
    "nuevaCelda6.textContent = columna6[index].textContent;";
}
?>
                                            nuevaFila.appendChild(nuevaCelda2);
                                            nuevaFila.appendChild(nuevaCelda3);
                                            nuevaFila.appendChild(nuevaCelda4);
                                            nuevaFila.appendChild(nuevaCelda5);
<?php
if ($descripcion_corta == 1) {
    echo
    "nuevaFila.appendChild(nuevaCelda6);";
}
?>
                                            tbody.appendChild(nuevaFila);
                                        });

                                        $("#total_venta_i").html($("#total_venta").html());
                                        var tipoPagoSel = obtenerValorSeleccionado();
                                        if (tipoPagoSel === '4') {
                                            var efe = parseFloat($("#importe_efectivo").val()) || 0;
                                            var tra = parseFloat($("#importe_transferencia").val()) || 0;
                                            var tar = parseFloat($("#importe_tarjeta").val()) || 0;
                                            $("#recibido_i").html((efe + tra + tar).toFixed(2));
                                        } else if (tipoPagoSel === '2' || tipoPagoSel === '3') {
                                            $("#recibido_i").html($("#total_venta").html());
                                        } else {
                                            $("#recibido_i").html($("#pago_v").val());
                                        }
                                        calculacambio();
                                        $("#cambio_i").html($("#cambio_v").html());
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
                                    function imprSelec(nombre) {
                                        llenadatosimpresion();
                                        abrepaginaimpresion(nombre)
                                    }
                                    function makeEditable() {
                                        $('#venta').dataTable().makeEditable({
                                            sUpdateURL: "../functions/actualiza_venta_previo.php",
                                            aoColumns: [
                                                null,

                                                null,
                                                {
                                                    type: 'number',
                                                    indicator: 'guardando información...',
                                                    tooltip: 'Click para editar precio',
                                                    cssclass: 'required',
                                                    sColumnName: 'precio_venta',
                                                    width: 110,
                                                },
                                                {
                                                    type: 'number',
                                                    step: '0.001',
                                                    indicator: 'Guardando información...',
                                                    tooltip: 'Click para editar cantidad',
                                                    cssclass: 'required',
                                                    sColumnName: 'cantidad',
                                                    width: 110,
                                                }, null, null
                                            ],
                                            fnOnEdited: function (status, sOldValue, sNewCellDisplayValue, aPos0, aPos1, aPos2, idTr) {
                                                const table = document.getElementById('venta');
                                                const rowId = idTr; // ID de la fila
                                                const rows = table.getElementsByTagName('tr');
                                                let row = null;
                                                for (let i = 0; i < rows.length; i++) {
                                                    if (rows[i].id === rowId) {
                                                        row = rows[i];
                                                        break;
                                                    }
                                                }
                                                const firstCell = row.cells[2];
                                                const secondCell = row.cells[3];
<?php
if ($descripcion_corta == 1) {
    echo
    'const thirdCell = row.cells[5];';
} else {
    echo
    'const thirdCell = row.cells[4];';
}
?>

                                                const firstValue = parseFloat(firstCell.innerText);
                                                const secondValue = parseFloat(secondCell.innerText);
                                                const multiplicationResult = firstValue * secondValue;
                                                const roundedResult = multiplicationResult.toFixed(2);
                                                thirdCell.innerText = roundedResult;
                                                sumaTotal();

                                            }
                                        });

                                    }

                                    function abrir_caja()
                                    {
                                        var myModal = new bootstrap.Modal(document.getElementById("Modalabrir"));
                                        myModal.show();
                                        setTimeout(() => {
                                            $("#comentarios_v").focus();
                                        }, 500);
                                    }
                                    //Eventos para abrir caja
                                    var myForm_abrir = document.getElementById('form_abrir');
                                    myForm_abrir.addEventListener('submit', function (event) {
                                        event.preventDefault(); // Evitar que el formulario se envíe automáticamente
                                        // Validar el formulario
                                        if (myForm_abrir.checkValidity() === false) {
                                            // Si hay errores, no hacer nada
                                            event.stopPropagation();
                                        } else {
                                            edita_venta(0, 0, 0, 0, 6, '', '');// Llama a la función JavaScript para abrir caja
                                            $('#Modalabrir').modal('hide');
                                            imprime_abrir('div_impresion_abrir')
                                        }
                                        // Agregar la clase "was-validated" para mostrar los errores
                                        myForm_abrir.classList.add('was-validated');
                                    });
                                    function imprime_abrir(nombre)
                                    {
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
                                    function sumaTotal()
                                    {
                                        var total = 0;
                                        $("#venta tr").each(function () {
<?php
if ($descripcion_corta == 1) {
    echo
    'var valor = parseFloat($(this).find("td:nth-child(6)").text());';
} else {
    echo
    'var valor = parseFloat($(this).find("td:nth-child(5)").text());';
}
?>



                                            if (!isNaN(valor)) {
                                                total += valor;
                                            }
                                        });
                                        $("#total_venta").html(total.toFixed(2));
                                    }
                                    function preimpresion()
                                    {
                                        llenadatosimpresion();
                                        //alert($('#body_impresion').text());
                                        $('#body_pre_impresion').html($('#div_impresion').html());
                                        $('#body_pre_impresion style').remove();
                                        $('#body_pre_impresion table').eq(0).attr('id', 'preencabezado');
                                        $('#body_pre_impresion table').eq(1).attr('id', 'tabla_preimpresion');
                                        $('#body_pre_impresion table tfoot tr').eq(0).find('th').addClass('fs-4')
                                        var myModal = new bootstrap.Modal(document.getElementById("Modal_pre_impresion"));
                                        myModal.show();
                                    }
                                    function obtenerValorSeleccionado() {
                                        var radioSeleccionado = document.querySelector('input[name="opcion"]:checked');
                                        if (radioSeleccionado) {
                                            return radioSeleccionado.value;
                                        } else {
                                            return null; // En caso de que ningún botón esté seleccionado
                                        }
                                    }
                                    function actualizarVisibilidadFormaPago(val) {
                                        ocultarErrorModalVenta();
                                        var esEfectivo = val === '1';
                                        var esMixto = val === '4';

                                        $('#div_importe_recibido').toggle(esEfectivo);
                                        $('#pago_v').prop('required', esEfectivo);
                                        $('#desglose_mixto').toggle(esMixto);

                                        calculacambio();
                                    }

                                    $('input[name="opcion"]').on('change', function () {
                                        actualizarVisibilidadFormaPago(this.value);
                                        if (this.value === '4') {
                                            $('#importe_efectivo, #importe_transferencia, #importe_tarjeta').val('0.00');
                                            $('#total_mixto').text('Suma: $0.00');
                                        } else if (this.value === '1') {
                                            $('#pago_v').val('');
                                        }
                                    });

                                    $('#pago_v, #importe_efectivo, #importe_transferencia, #importe_tarjeta').on('input change', function () {
                                        ocultarErrorModalVenta();
                                        var efe = parseFloat($('#importe_efectivo').val()) || 0;
                                        var tra = parseFloat($('#importe_transferencia').val()) || 0;
                                        var tar = parseFloat($('#importe_tarjeta').val()) || 0;
                                        var suma = efe + tra + tar;
                                        $('#total_mixto').text('Suma: $' + suma.toFixed(2));
                                        calculacambio();
                                    });

    var currentActiveWebOrder = null;
    var cachedWebOrders = {};
    var currentFilter9 = '';
    var isSucursal9 = <?php echo ($id_sucursal == 9) ? 'true' : 'false'; ?>;
    var alertBranchId = <?php echo ($id_sucursal == 9) ? '0' : (int)($id_sucursal ?? 1); ?>;
    var alertKnownOrderIds = null;
    var alertRequestInFlight = false;

    function checkWebOrdersAlert() {
        if (alertRequestInFlight) return;
        alertRequestInFlight = true;
        var url = '../api_sync_pedidos.php?action=get_orders&id_sucursal=' + alertBranchId + '&estatus=nuevo';
        fetch(url)
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data.success) {
                    var orders = data.orders || [];

                    if (alertKnownOrderIds === null) {
                        // Primera consulta al abrir o cargar la página: memorizar pedidos existentes sin emitir pitido
                        alertKnownOrderIds = {};
                        orders.forEach(function(o) {
                            alertKnownOrderIds[o.id_pedido] = true;
                        });
                    } else {
                        // Consultas periódicas: únicamente pitar si entró un pedido genuinamente NUEVO
                        var tieneVentaNueva = false;
                        orders.forEach(function(o) {
                            if (!alertKnownOrderIds[o.id_pedido]) {
                                tieneVentaNueva = true;
                                alertKnownOrderIds[o.id_pedido] = true;
                            }
                        });

                        // El pitido SOLAMENTE debe ser si hay ventas nuevas nada más
                        if (tieneVentaNueva) {
                            playAlertBeep();
                            setTimeout(function() { location.reload(); }, 1200);
                        }
                    }
                }
            })
            .catch(function(err) { console.log('Error consulta pedidos web: ' + err); })
            .finally(function() { alertRequestInFlight = false; });
    }

    function playAlertBeep() {
        try {
            var ctx = new (window.AudioContext || window.webkitAudioContext)();
            var osc = ctx.createOscillator();
            osc.type = 'sine';
            osc.frequency.value = 880;
            osc.connect(ctx.destination);
            osc.start();
            setTimeout(function() { osc.stop(); }, 400);
        } catch (e) {}
    }

    // Funciones para gestión de Pedidos Web en Sucursal 9
    function filtrarPedidos9(filtro) {
        currentFilter9 = filtro;
        document.querySelectorAll('#btnGroupFiltro9 .btn').forEach(function(b) { b.classList.remove('active'); });
        if (filtro === '') document.getElementById('btnF9All').classList.add('active');
        if (filtro === 'nuevo') document.getElementById('btnF9Nuevo').classList.add('active');
        if (filtro === 'en_preparacion') document.getElementById('btnF9Prep').classList.add('active');
        if (filtro === 'completado') document.getElementById('btnF9Comp').classList.add('active');
        cargarPedidosSucursal9(true);
    }

    function cargarPedidosSucursal9(manual) {
        var url = '../api_sync_pedidos.php?action=get_orders&id_sucursal=0';
        if (currentFilter9 !== '') {
            url += '&estatus=' + encodeURIComponent(currentFilter9);
        }

        var controller = new AbortController();
        var timeoutId = setTimeout(function() { controller.abort(); }, 15000);
        fetch(url, { signal: controller.signal })
            .then(function(res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            })
            .then(function(data) {
                if (!data.success) throw new Error(data.message || 'La API reportó un error.');
                var orders = data.orders || [];
                var countBadge = document.getElementById('badgeTotalOrders9');
                if (countBadge) countBadge.textContent = orders.length + ' pedidos';

                orders.forEach(function(o) { cachedWebOrders[o.id_pedido] = o; });

                var cont = document.getElementById('contenedorPedidos9');
                if (!cont) return;

                if (orders.length === 0) {
                    cont.innerHTML = '<div class="text-center py-4 text-muted"><i class="bi bi-inbox fs-2 d-block mb-1"></i>No hay pedidos web con este filtro.</div>';
                    return;
                }

                var html = '<table class="table table-sm table-hover align-middle small mb-0">' +
                    '<thead class="table-light"><tr>' +
                        '<th>Folio</th><th>Sucursal</th><th>Fecha/Hora</th><th>Cliente</th><th>Tipo Entrega</th><th>Total</th><th>Estado</th><th class="text-end">Acciones</th>' +
                    '</tr></thead><tbody>';

                orders.forEach(function(o) {
                    var statusBadge = '<span class="badge bg-danger">🔴 Nuevo</span>';
                    if (o.estatus === 'en_preparacion') statusBadge = '<span class="badge bg-warning text-dark">🟡 En Prep.</span>';
                    if (o.estatus === 'completado') statusBadge = '<span class="badge bg-success">🟢 Completado</span>';
                    if (o.estatus === 'cancelado') statusBadge = '<span class="badge bg-secondary">⚪ Cancelado</span>';

                    var tipoBadge = (o.tipo_entrega === 'domicilio') 
                        ? '<span class="badge bg-danger"><i class="bi bi-truck me-1"></i>Domicilio</span>' 
                        : '<span class="badge bg-primary"><i class="bi bi-shop me-1"></i>Sucursal</span>';

                    var waBtn = '';
                    var cleanP = (o.cliente_telefono || '').replace(/\D/g, '');
                    if (cleanP) {
                        waBtn = '<a href="https://wa.me/52' + cleanP + '" target="_blank" class="btn btn-outline-success btn-sm p-0 px-1 ms-1" title="WhatsApp"><i class="bi bi-whatsapp"></i></a>';
                    }

                    html += '<tr>' +
                        '<td><strong class="text-dark">#' + o.id_pedido + '</strong></td>' +
                        '<td><span class="badge bg-dark">' + escapeHtmlInicio(o.desc_sucursal || ('Suc. ' + o.id_sucursal)) + '</span></td>' +
                        '<td>' + escapeHtmlInicio(o.fecha_ingreso) + '</td>' +
                        '<td><strong>' + escapeHtmlInicio(o.cliente_nombre) + '</strong><br>' + escapeHtmlInicio(o.cliente_telefono) + waBtn + '</td>' +
                        '<td>' + tipoBadge + '</td>' +
                        '<td><strong class="text-danger">$' + parseFloat(o.total).toFixed(2) + '</strong></td>' +
                        '<td>' + statusBadge + '</td>' +
                        '<td class="text-end">' +
                            '<button class="btn btn-sm btn-outline-dark me-1" onclick="abrirModalPedidoWeb(' + o.id_pedido + ')" title="Ver Detalle"><i class="bi bi-eye"></i></button>' +
                        '</td>' +
                    '</tr>';
                });

                html += '</tbody></table>';
                cont.innerHTML = html;
            })
            .catch(function(err) {
                console.log('Error carga sucursal 9: ' + err);
                var cont = document.getElementById('contenedorPedidos9');
                if (cont) {
                    cont.innerHTML = '<div class="alert alert-warning m-2" role="alert">No se pudieron cargar los pedidos online. <button type="button" class="btn btn-sm btn-outline-dark ms-2" onclick="cargarPedidosSucursal9(true)">Reintentar</button></div>';
                }
            })
            .finally(function() { clearTimeout(timeoutId); });
    }

    // Modal de Pedido Web (para Ventas Pendientes y Sucursal 9)
    function abrirModalPedidoWeb(orderId) {
        var myModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPedidoWeb'));
        myModal.show();

        document.getElementById('modalPedidoWebContent').innerHTML = '<div class="text-center py-4"><div class="spinner-border text-danger"></div><p class="mt-2 text-muted">Cargando pedido #' + orderId + '...</p></div>';

        var url = '../api_sync_pedidos.php?action=get_orders&id_sucursal=0';
        fetch(url)
            .then(function(res) { return res.json(); })
            .then(function(data) {
                var orders = data.orders || [];
                orders.forEach(function(o) { cachedWebOrders[o.id_pedido] = o; });
                var order = cachedWebOrders[orderId];
                if (!order) {
                    document.getElementById('modalPedidoWebContent').innerHTML = '<div class="alert alert-danger">No se encontró el pedido #' + orderId + '</div>';
                    return;
                }
                currentActiveWebOrder = order;

                var cleanP = (order.cliente_telefono || '').replace(/\D/g, '');
                var waLink = cleanP ? '<a href="https://wa.me/52' + cleanP + '" target="_blank" class="btn btn-outline-success btn-sm p-0 px-2 ms-2 fw-bold text-decoration-none"><i class="bi bi-whatsapp me-1"></i>WhatsApp</a>' : '';

                var mapsBtn = '';
                if (order.latitud && order.longitud) {
                    mapsBtn = '<a href="https://www.google.com/maps?q=' + order.latitud + ',' + order.longitud + '" target="_blank" class="btn btn-outline-danger btn-sm p-1 px-2 mt-1"><i class="bi bi-geo-alt-fill me-1"></i>Ver en Google Maps</a>';
                }

                var itemsHtml = '';
                (order.items || []).forEach(function(it) {
                    var note = it.comentario && it.comentario.trim() !== '' ? '<div class="p-1 px-2 mt-1 rounded bg-warning bg-opacity-25 text-dark small"><strong>👉 Corte/Indicación:</strong> ' + escapeHtmlInicio(it.comentario) + '</div>' : '';
                    itemsHtml += '<tr>' +
                        '<td><strong>' + escapeHtmlInicio(it.codigo) + '</strong></td>' +
                        '<td><strong>' + escapeHtmlInicio(it.descripcion) + '</strong>' + note + '</td>' +
                        '<td class="text-center fw-bold text-danger"><input type="number" min="0.01" step="0.01" value="' + parseFloat(it.cantidad).toFixed(2) + '" data-order-id="' + order.id_pedido + '" data-detail-id="' + it.id_detalle + '" data-code="' + escapeHtmlInicio(it.codigo) + '" data-price="' + parseFloat(it.precio_unitario) + '" oninput="recalcularImportePedidoWeb(this)" class="form-control form-control-sm text-center pedido-web-cantidad" ' + (order.estatus !== 'en_preparacion' ? 'disabled' : '') + '> <small>kg/pza</small></td>' +
                        '<td class="text-end">$' + parseFloat(it.precio_unitario).toFixed(2) + '</td>' +
                        '<td class="text-end fw-bold pedido-web-subtotal" data-detail-id="' + it.id_detalle + '">$' + parseFloat(it.subtotal).toFixed(2) + '</td>' +
                    '</tr>';
                });

                var bodyHtml = '<div class="row g-3">' +
                    '<div class="col-md-5 border-end">' +
                        '<h6 class="fw-bold border-bottom pb-1 text-danger"><i class="bi bi-person-fill me-1"></i> Datos del Cliente</h6>' +
                        '<p class="mb-1 small"><strong>Nombre:</strong> ' + escapeHtmlInicio(order.cliente_nombre) + '</p>' +
                        '<p class="mb-1 small"><strong>Teléfono:</strong> <a href="tel:' + escapeHtmlInicio(order.cliente_telefono) + '" class="fw-bold text-decoration-none">' + escapeHtmlInicio(order.cliente_telefono) + '</a>' + waLink + '</p>' +
                        (order.cliente_email ? '<p class="mb-1 small"><strong>Email:</strong> ' + escapeHtmlInicio(order.cliente_email) + '</p>' : '') +
                        '<div class="mt-2 p-2 bg-light rounded border">' +
                            '<strong class="d-block small text-danger"><i class="bi bi-truck me-1"></i> ' + (order.tipo_entrega === 'domicilio' ? 'Entrega a Domicilio' : 'Recoger en Sucursal') + '</strong>' +
                            (order.tipo_entrega === 'domicilio' ? (
                                '<span class="small d-block fw-semibold">' + escapeHtmlInicio(order.direccion_entrega) + '</span>' +
                                (order.referencias_ubicacion ? '<small class="text-muted d-block mt-1">Ref: ' + escapeHtmlInicio(order.referencias_ubicacion) + '</small>' : '') +
                                '<div class="mt-1">' + mapsBtn + '</div>'
                            ) : '<small class="text-muted">El cliente recogerá su pedido en el mostrador de la sucursal.</small>') +
                        '</div>' +
                        (order.notas ? '<div class="mt-2 alert alert-secondary p-2 small mb-0"><strong>Notas:</strong> ' + escapeHtmlInicio(order.notas) + '</div>' : '') +
                    '</div>' +
                    '<div class="col-md-7">' +
                        '<h6 class="fw-bold border-bottom pb-1 text-danger"><i class="bi bi-basket-fill me-1"></i> Productos Solicitados</h6>' +
                        '<div class="table-responsive">' +
                            '<table class="table table-sm table-striped small align-middle mb-2">' +
                                '<thead class="table-light"><tr><th>Código</th><th>Descripción</th><th class="text-center">Cant</th><th class="text-end">Precio</th><th class="text-end">Subtotal</th></tr></thead>' +
                                '<tbody>' + itemsHtml + '</tbody>' +
                            '</table>' +
                        '</div>' +
                        '<div class="d-flex justify-content-between align-items-center bg-light p-2 rounded border mt-2">' +
                            '<span class="fw-bold fs-6">TOTAL A COBRAR:</span>' +
                            '<strong id="pedido-web-total-' + order.id_pedido + '" data-shipping="' + parseFloat(order.costo_envio || 0) + '" class="fs-5 text-danger fw-bold">$' + parseFloat(order.total).toFixed(2) + '</strong>' +
                        '</div>' +
                        '<div class="small text-muted mt-1"><strong>Método de pago:</strong> ' + (order.metodo_pago === 'efectivo' ? 'Efectivo (' + (order.monto_pago_efectivo || 'Exacto') + ')' : 'Transferencia SPEI') + '</div>' +
                    '</div>' +
                '</div>';

                document.getElementById('modalPedidoWebContent').innerHTML = bodyHtml;

                var footerHtml = '<button type="button" class="btn btn-outline-dark fw-bold" onclick="imprimirComandaInicio(' + order.id_pedido + ')"><i class="bi bi-printer-fill me-1"></i> Imprimir Comanda</button>';

                if (order.estatus === 'nuevo') {
                    footerHtml += '<button type="button" class="btn btn-warning text-dark fw-bold" onclick="cambiarEstatusWebInicio(' + order.id_pedido + ', \'en_preparacion\')"><i class="bi bi-clock-history me-1"></i> En Preparación</button>';
                }
                if (order.estatus === 'en_preparacion') footerHtml += '<button type="button" class="btn btn-primary fw-bold" onclick="enviarImportePedidoWeb(' + order.id_pedido + ')"><i class="bi bi-whatsapp me-1"></i> Enviar importe al cliente</button>';

                if (!isSucursal9 && order.estatus !== 'completado' && order.estatus !== 'cancelado') {
                    footerHtml += '<div class="form-check form-check-inline align-middle ms-2"><input class="form-check-input" type="checkbox" id="cliente-pago-' + order.id_pedido + '" onchange="marcarPedidoPagadoInicio(' + order.id_pedido + ', this.checked)" ' + (parseInt(order.pagado || 0, 10) === 1 ? 'checked' : '') + '><label class="form-check-label fw-bold" for="cliente-pago-' + order.id_pedido + '">Cliente ya pagó</label></div>';
                    footerHtml += '<button type="button" class="btn btn-primary fw-bold" onclick="cargarPedidoAPos(' + order.id_pedido + ')"><i class="bi bi-cart-check me-1"></i> Cargar al Punto de Venta</button>';
                }

                if (order.estatus !== 'completado' && order.estatus !== 'cancelado') {
                    footerHtml += '<button type="button" class="btn btn-success fw-bold shadow-sm" onclick="aprobarYDescontarStockInicio(' + order.id_pedido + ', ' + order.id_sucursal + ')"><i class="bi bi-check-circle-fill me-1"></i> Aprobar y Descontar Stock</button>';
                }

                footerHtml += '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>';
                document.getElementById('modalPedidoWebFooter').innerHTML = footerHtml;
            })
            .catch(function(err) {
                document.getElementById('modalPedidoWebContent').innerHTML = '<div class="alert alert-danger">Error al cargar datos del pedido.</div>';
            });
    }

    function imprimirComandaInicio(orderId) {
        var order = cachedWebOrders[orderId] || currentActiveWebOrder;
        if (!order) {
            alert('No se encontró la información del pedido.');
            return;
        }

        // Imprimir la comanda inicia la preparación y avisa al cliente una sola vez.
        var iniciarPreparacion = order.estatus === 'nuevo';
        var continuarImpresion = function() {

        var itemsRows = (order.items || []).map(function(it) {
            var note = it.comentario && it.comentario.trim() !== '' ? '<div style="font-size:11px;padding-left:8px;color:#333;">👉 <em>' + escapeHtmlInicio(it.comentario) + '</em></div>' : '';
            return '<div style="margin-bottom:6px;border-bottom:1px dashed #ccc;padding-bottom:4px;">' +
                '<div style="display:flex;justify-content:space-between;font-weight:bold;">' +
                    '<span>' + parseFloat(it.cantidad).toFixed(2) + ' x ' + escapeHtmlInicio(it.descripcion) + '</span>' +
                    '<span>$' + parseFloat(it.subtotal).toFixed(2) + '</span>' +
                '</div>' +
                note +
            '</div>';
        }).join('');

        var ticketHtml = '<!DOCTYPE html><html><head><title>Comanda #' + order.id_pedido + '</title>' +
            '<meta charset="utf-8">' +
            '<style>' +
            'body{font-family:monospace,sans-serif;margin:0;padding:12px;width:280px;font-size:12px;color:#000;line-height:1.3;}' +
            '.text-center{text-align:center;}' +
            '.divider{border-top:1px dashed #000;margin:8px 0;}' +
            '.fw-bold{font-weight:bold;}' +
            '@media print { body{width:100%;padding:0;} }' +
            '</style></head><body>' +
            '<div class="text-center">' +
                '<h2 style="margin:0;font-size:17px;">CARNICERÍAS "EL CINCO"</h2>' +
                '<div style="font-size:12px;font-weight:bold;margin:2px 0;">COMANDA DE PEDIDO ONLINE</div>' +
                '<div style="font-size:11px;">' + escapeHtmlInicio(order.desc_sucursal || ('Sucursal ' + order.id_sucursal)) + '</div>' +
            '</div>' +
            '<div class="divider"></div>' +
            '<div><strong>FOLIO:</strong> #' + order.id_pedido + '</div>' +
            '<div><strong>FECHA:</strong> ' + escapeHtmlInicio(order.fecha_ingreso) + '</div>' +
            '<div><strong>ENTREGA:</strong> ' + (order.tipo_entrega === 'domicilio' ? 'A DOMICILIO' : 'RECOGER EN SUCURSAL') + '</div>' +
            '<div><strong>CLIENTE:</strong> ' + escapeHtmlInicio(order.cliente_nombre) + '</div>' +
            '<div><strong>TEL:</strong> ' + escapeHtmlInicio(order.cliente_telefono) + '</div>' +
            (order.tipo_entrega === 'domicilio' ? (
                '<div style="margin-top:4px;"><strong>DIRECCIÓN:</strong> ' + escapeHtmlInicio(order.direccion_entrega) + '</div>' +
                (order.referencias_ubicacion ? '<div style="font-size:11px;"><strong>REF:</strong> ' + escapeHtmlInicio(order.referencias_ubicacion) + '</div>' : '')
            ) : '') +
            '<div class="divider"></div>' +
            '<div class="fw-bold" style="margin-bottom:6px;">PRODUCTOS / INDICACIONES:</div>' +
            itemsRows +
            '<div class="divider"></div>' +
            '<div style="display:flex;justify-content:space-between;font-size:13px;font-weight:bold;">' +
                '<span>TOTAL:</span><span>$' + parseFloat(order.total).toFixed(2) + '</span>' +
            '</div>' +
            '<div style="font-size:11px;margin-top:2px;"><strong>PAGO:</strong> ' + (order.metodo_pago === 'efectivo' ? 'Efectivo (' + (order.monto_pago_efectivo || 'Exacto') + ')' : 'Transferencia') + '</div>' +
            (order.notas ? '<div style="font-size:11px;margin-top:4px;"><strong>NOTAS:</strong> ' + escapeHtmlInicio(order.notas) + '</div>' : '') +
            '<div class="divider"></div>' +
            '<div class="text-center" style="font-size:10px;">Ticket de preparación / Comanda</div>' +
            '</body></html>';

        var printWindow = window.open('', '_blank', 'width=380,height=600');
        if (printWindow) {
            printWindow.document.write(ticketHtml);
            printWindow.document.close();
            printWindow.focus();
            setTimeout(function() { printWindow.print(); }, 300);
        }
        };

        if (!iniciarPreparacion) {
            continuarImpresion();
            return;
        }

        var formData = new FormData();
        formData.append('action', 'prepare_order');
        formData.append('id_pedido', orderId);
        fetch('../api_sync_pedidos.php', { method: 'POST', body: formData })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (!data.success) throw new Error(data.message || 'No se pudo iniciar la preparación.');
                order.estatus = 'en_preparacion';
                continuarImpresion();
            })
            .catch(function(err) { alert('No se pudo preparar el pedido: ' + err.message); });
    }

    function cambiarEstatusWebInicio(orderId, nuevoEstatus) {
        var formData = new FormData();
        formData.append('action', 'update_status');
        formData.append('id_pedido', orderId);
        formData.append('id_sucursal', alertBranchId);
        var paidBox = document.getElementById('cliente-pago-' + orderId);
        if (paidBox && paidBox.checked) formData.append('cliente_pago', '1');
        formData.append('estatus', nuevoEstatus);

        fetch('../api_sync_pedidos.php', { method: 'POST', body: formData })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data.success) {
                    location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(function(err) { alert('Error de conexión al actualizar estatus.'); });
    }

    function aprobarYDescontarStockInicio(orderId, idSucursalPedido) {
        var sucTarget = idSucursalPedido || alertBranchId;
        if (!confirm('¿Deseas confirmar este pedido y DESCONTAR EL STOCK?')) {
            return;
        }

        var formData = new FormData();
        formData.append('action', 'complete_order');
        formData.append('id_pedido', orderId);
        formData.append('id_sucursal', sucTarget);

        fetch('../api_sync_pedidos.php', { method: 'POST', body: formData })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data.success) {
                    alert('✅ ' + data.message);
                    location.reload();
                } else {
                    alert('❌ Error: ' + data.message);
                }
            })
            .catch(function(err) { alert('Error al procesar pedido.'); });
    }

    function cancelarPedidoWebInicio(orderId) {
        if (!confirm('¿Estás seguro de CANCELAR el pedido web #' + orderId + '?')) {
            return;
        }

        var formData = new FormData();
        formData.append('action', 'update_status');
        formData.append('id_pedido', orderId);
        formData.append('id_sucursal', alertBranchId);
        formData.append('estatus', 'cancelado');

        fetch('../api_sync_pedidos.php', { method: 'POST', body: formData })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data.success) {
                    location.reload();
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(function(err) { alert('Error al cancelar pedido.'); });
    }

    function cargarPedidoAPos(orderId) {
        if (!confirm('¿Deseas extraer y cargar el Pedido Web #' + orderId + ' al Punto de Venta para cobrar o modificar en caja?')) {
            return;
        }

        var formData = new FormData();
        formData.append('action', 'load_to_pos');
        formData.append('id_pedido', orderId);
        formData.append('id_sucursal', alertBranchId);
        var paidBox = document.getElementById('cliente-pago-' + orderId);
        if (paidBox && paidBox.checked) formData.append('cliente_pago', '1');

        fetch('../api_sync_pedidos.php', { method: 'POST', body: formData })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (data.success && data.redirect_url) {
                    window.location.href = data.redirect_url;
                } else {
                    alert('Error: ' + data.message);
                }
            })
            .catch(function(err) { alert('Error al cargar pedido al POS.'); });
    }

    function marcarPedidoPagadoInicio(orderId, pagado) {
        var box = document.getElementById('cliente-pago-' + orderId);
        var formData = new FormData();
        formData.append('action', 'set_paid');
        formData.append('id_pedido', orderId);
        formData.append('pagado', pagado ? '1' : '0');

        fetch('../api_sync_pedidos.php', { method: 'POST', body: formData })
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (!data.success) {
                    if (box) box.checked = !pagado;
                    alert(data.message || 'No se pudo guardar el estado de pago.');
                    return;
                }
                if (cachedWebOrders[orderId]) cachedWebOrders[orderId].pagado = data.pagado;
                if (currentActiveWebOrder && currentActiveWebOrder.id_pedido == orderId) currentActiveWebOrder.pagado = data.pagado;
                if (!data.gcp_synced) {
                    alert('Se guardó en la sucursal, pero no se pudo sincronizar con GCP.');
                }
            })
            .catch(function() {
                if (box) box.checked = !pagado;
                alert('No se pudo guardar el estado de pago.');
            });
    }

    function extraerPedidosGCP(silencioso) {
        var btn = document.getElementById('btnSyncGcp');
        if (btn && !silencioso) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Extrayendo...';
        }

        fetch('../api_sync_pedidos.php?action=sync_from_gcp&id_sucursal=' + alertBranchId)
            .then(function(res) { return res.json(); })
            .then(function(data) {
                if (btn && !silencioso) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-cloud-arrow-down-fill me-1"></i> Extraer ventas online';
                }
                if (data.success) {
                    if (!silencioso) {
                        alert('✅ ' + data.message);
                        location.reload();
                    } else if ((data.new_orders && data.new_orders > 0) || (data.updated_orders && data.updated_orders > 0)) {
                        location.reload();
                    }
                } else if (!silencioso) {
                    alert('⚠️ ' + data.message);
                }
            })
            .catch(function(err) {
                if (btn && !silencioso) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-cloud-arrow-down-fill me-1"></i> Extraer ventas online';
                    alert('Error de conexión al extraer pedidos desde GCP.');
                }
            });
    }

    function escapeHtmlInicio(str) {
        if (!str) return '';
        return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    $(document).ready(function() {
        if (isSucursal9) {
            cargarPedidosSucursal9(true);
            setInterval(function() { cargarPedidosSucursal9(false); }, 30000);
        } else {
            // Sincronizar ventas nuevas al cargar y después cada 30 segundos.
            extraerPedidosGCP(true);
            setInterval(function() { extraerPedidosGCP(true); }, 30000);
        }
    });
    function recalcularImportePedidoWeb(input) {
        var id = input.dataset.orderId, total = parseFloat(document.getElementById('pedido-web-total-' + id).dataset.shipping) || 0;
        document.querySelectorAll('.pedido-web-cantidad[data-order-id="' + id + '"]').forEach(function(i){ var sub=(parseFloat(i.value)||0)*(parseFloat(i.dataset.price)||0); total += sub; var c=document.querySelector('.pedido-web-subtotal[data-detail-id="'+i.dataset.detailId+'"]'); if(c)c.textContent='$'+sub.toFixed(2); });
        document.getElementById('pedido-web-total-' + id).textContent='$'+total.toFixed(2);
    }
    function enviarImportePedidoWeb(orderId) {
        var f=new FormData(); f.append('action','send_amount'); f.append('id_pedido',orderId);
        var quantities={}; var quantitiesByCode={}; document.querySelectorAll('.pedido-web-cantidad').forEach(function(i){ quantities[i.dataset.detailId]=i.value; quantitiesByCode[i.dataset.code]=i.value; f.append('cantidades['+i.dataset.detailId+']',i.value); }); f.append('cantidades_json',JSON.stringify(quantities)); f.append('cantidades_codigo_json',JSON.stringify(quantitiesByCode));
        fetch('../api_sync_pedidos.php',{method:'POST',body:f}).then(function(r){return r.json();}).then(function(d){if(!d.success) throw new Error(d.message); alert('Importe actualizado. Total: $'+parseFloat(d.total).toFixed(2)); bootstrap.Modal.getOrCreateInstance(document.getElementById('modalPedidoWeb')).hide(); setTimeout(function(){abrirModalPedidoWeb(orderId);},200);}).catch(function(e){alert('Error al enviar el importe: '+e.message);});
    }
    document.getElementById('modalPedidoWeb').addEventListener('hidden.bs.modal', function(){
        document.querySelectorAll('.modal-backdrop').forEach(function(el){el.remove();});
        document.body.classList.remove('modal-open');
        document.body.style.removeProperty('padding-right');
    });
    </script>      
</body>
</html>
