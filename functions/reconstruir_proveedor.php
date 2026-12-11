<?php

// Initialize the session
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}
// Check if the user is logged in, if not then redirect him to login page
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    exit;
}

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/sync_queue.php";
$id_proveedor = (int) ($_POST['id_proveedor'] ?? 0);
date_default_timezone_set("America/Mexico_City");

if (($_SERVER["REQUEST_METHOD"] ?? '') == "POST") {
    $id_sucursal = (int) $_SESSION["id_sucursal"];
    $saldo = saldo_proveedor($link, $id_sucursal, $id_proveedor);
    $id_usuario_act = $id_usuario = (int) $_SESSION['id'];
    $fecha_act = $fecha_ingreso = date('Y-m-d');
    $hora_act = $hora_ingreso = date('H:i:s');

    $sql1 = "SELECT * FROM cc_saldos_proveedores WHERE id_sucursal = $id_sucursal AND id_proveedor = $id_proveedor";
    $result = mysqli_query($link, $sql1);
    $numero = mysqli_num_rows($result);
    if ($numero == 0) {
        $efectivo_hoy = $saldo;
        $efectivo_ayer = $efectivo_mes = 0;
        $sql2 = "INSERT INTO cc_saldos_proveedores (id_sucursal, id_proveedor, efectivo_hoy, efectivo_ayer, efectivo_mes, id_usuario, fecha_ingreso, hora_ingreso, id_usuario_act, fecha_act, hora_act) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = mysqli_prepare($link, $sql2);
        mysqli_stmt_bind_param($stmt, "iidddississ", $id_sucursal, $id_proveedor, $efectivo_hoy, $efectivo_ayer, $efectivo_mes, $id_usuario, $fecha_ingreso, $hora_ingreso, $id_usuario_act, $fecha_act, $hora_act);
        mysqli_stmt_execute($stmt);
    } else {
        mysqli_query($link, "UPDATE cc_saldos_proveedores SET "
            . "efectivo_hoy = '$saldo', fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act='$id_usuario_act' "
            . "WHERE id_sucursal=$id_sucursal AND id_proveedor = $id_proveedor");
    }

    cc_sync_enqueue($link, $id_sucursal, 'saldo_proveedor', 'upsert', [
        'id_proveedor' => (int) $id_proveedor,
    ], [
        'tabla' => 'cc_saldos_proveedores',
        'motivo' => 'reconstruccion_saldo_proveedor',
    ]);

    $response_array = [];
    $response_array[] = array('saldo' => $saldo);
    echo json_encode($response_array);
}

function saldo_proveedor($link, $id_sucursal, $id_proveedor) {
    // Compras pendientes de pago: pagado = 0, cc_det_compras estatus in (1,3), cc_compras estatus in (0)
    $c_proveedor = mysqli_fetch_assoc(mysqli_query($link, "SELECT round(sum(b.cantidad * b.precio_compra), 2) AS importe 
        FROM cc_det_compras AS a 
        INNER JOIN cc_compras AS b ON a.id_sucursal = b.id_sucursal AND a.id_compra = b.id_compra 
        WHERE a.id_sucursal = $id_sucursal AND a.id_proveedor = $id_proveedor AND a.estatus IN (1,3) AND a.pagado = 0 AND b.estatus IN (0)"));

    // Pagos realizados al proveedor: estatus in (0,3)
    $p_proveedor = mysqli_fetch_assoc(mysqli_query($link, "SELECT sum(importe) AS importe 
        FROM cc_pagos_proveedores 
        WHERE id_sucursal = $id_sucursal AND id_proveedor = $id_proveedor AND estatus IN (0,3)"));

    $co_proveedor = $pa_proveedor = 0;
    if ($c_proveedor && $c_proveedor['importe'] !== null) {
        $co_proveedor = floatval($c_proveedor['importe']);
    }
    if ($p_proveedor && $p_proveedor['importe'] !== null) {
        $pa_proveedor = floatval($p_proveedor['importe']);
    }
    return round($co_proveedor - $pa_proveedor, 2);
}
?>
