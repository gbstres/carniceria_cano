<?php

// Initialize the session
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

// Check if the user is logged in, if not then redirect him to login page
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    header("location: ../login/login.php");
    exit;
}

require_once __DIR__ . "/config.php";
require_once __DIR__ . "/sync_queue.php";
date_default_timezone_set("America/Mexico_City");

$id_sucursal = (int) $_SESSION["id_sucursal"];
$fecha_ingreso = date('Y-m-d');
$hora_ingreso = date('H:i:s');
$id_usuario = (int) $_SESSION["id"];
$id_proveedor = (int) $_POST['id_proveedor'];
$estatus = 0;
$id_cierre = 0;
$id_usuario_act = $id_usuario;
$fecha_act = $fecha_ingreso;
$hora_act = $hora_ingreso;

function asegurarSaldoProveedorPago($link, $id_sucursal, $id_proveedor, $id_usuario, $fecha, $hora)
{
    $id_sucursal = (int) $id_sucursal;
    $id_proveedor = (int) $id_proveedor;
    $id_usuario = (int) $id_usuario;
    if ($id_proveedor <= 0) {
        return;
    }

    mysqli_query($link, "INSERT INTO cc_saldos_proveedores
        (id_sucursal, id_proveedor, efectivo_hoy, efectivo_ayer, efectivo_mes, id_usuario, fecha_ingreso, hora_ingreso)
        SELECT $id_sucursal, $id_proveedor, 0, 0, 0, $id_usuario, '$fecha', '$hora'
        FROM DUAL
        WHERE NOT EXISTS (
            SELECT 1 FROM cc_saldos_proveedores
            WHERE id_sucursal = $id_sucursal
              AND id_proveedor = $id_proveedor
        )");
}

$response_array = [];

if (isset($_POST['movimiento']) && $_POST['movimiento'] == 1) {
    $observaciones = mb_strtoupper($_POST['observaciones'] ?? '', 'UTF-8');
    $importe = (float) ($_POST['importe'] ?? 0);
    $tipo_pago = (int) ($_POST['tipo_pago'] ?? 1);

    $rowpago = mysqli_fetch_assoc(mysqli_query($link, "SELECT max(id_pago) as id_pago FROM cc_pagos_proveedores WHERE id_sucursal = '$id_sucursal' and id_proveedor = $id_proveedor"));
    $id_pago = $rowpago['id_pago'] ? ((int) $rowpago['id_pago'] + 1) : 1;

    $sql = "INSERT INTO cc_pagos_proveedores (id_sucursal, id_proveedor, id_pago, importe, tipo_pago, observaciones, estatus, id_cierre, id_usuario, fecha_ingreso, hora_ingreso, id_usuario_act, fecha_act, hora_act) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    if ($stmt = mysqli_prepare($link, $sql)) {
        mysqli_stmt_bind_param($stmt, "iiidisiiississ", $id_sucursal, $id_proveedor, $id_pago, $importe, $tipo_pago, $observaciones, $estatus, $id_cierre, $id_usuario, $fecha_ingreso, $hora_ingreso, $id_usuario_act, $fecha_act, $hora_act);
        if (mysqli_stmt_execute($stmt)) {
            $usuario = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_users WHERE id = $id_usuario"));
            $desc_pago = mysqli_fetch_assoc(mysqli_query($link, "SELECT * FROM cc_claves WHERE nombre_clave = 'TIPO_PAGO' AND clave = $tipo_pago"));
            $abono = $importe * -1; // Un pago al proveedor reduce el saldo deudor
            $efectivo = recalcula($link, $id_sucursal, $abono, $id_proveedor, $fecha_ingreso, $hora_ingreso, $id_usuario);
            cc_sync_enqueue($link, $id_sucursal, 'pago_proveedor', 'upsert', [
                'id_proveedor' => (int) $id_proveedor,
                'id_pago' => (int) $id_pago,
            ], [
                'tabla' => 'cc_pagos_proveedores',
                'tipo_pago' => (int) $tipo_pago,
            ]);
            $response_array[] = [
                'id_pago' => $id_pago,
                'observaciones' => $observaciones,
                'id_proveedor' => $id_proveedor,
                'fecha' => $fecha_ingreso,
                'hora' => $hora_ingreso,
                'importe' => $importe,
                'usuario' => $usuario['username'] ?? '',
                'efectivo' => $efectivo,
                'desc_pago' => $desc_pago['descripcion_corta'] ?? 'EFE'
            ];
        } else {
            $response_array[] = ['id_pago' => 0, 'id_proveedor' => 0];
        }
    }
    echo json_encode($response_array);
}

if (isset($_POST['movimiento']) && $_POST['movimiento'] == 2) {
    $id_pago = (int) $_POST["id_pago"];
    $row_importe = mysqli_fetch_assoc(mysqli_query($link, "SELECT importe FROM cc_pagos_proveedores WHERE id_sucursal = '$id_sucursal' and id_proveedor = $id_proveedor and id_pago = $id_pago"));
    $abono = (float) ($row_importe['importe'] ?? 0);
    $delete = mysqli_query($link, "DELETE FROM cc_pagos_proveedores WHERE id_sucursal = '$id_sucursal' and id_proveedor = $id_proveedor and id_pago = $id_pago");
    // Al eliminar el pago, el saldo vuelve a aumentar
    $efectivo = recalcula($link, $id_sucursal, $abono, $id_proveedor, $fecha_ingreso, $hora_ingreso, $id_usuario);
    if ($delete) {
        cc_sync_enqueue($link, $id_sucursal, 'pago_proveedor', 'delete', [
            'id_proveedor' => (int) $id_proveedor,
            'id_pago' => (int) $id_pago,
        ], [
            'tabla' => 'cc_pagos_proveedores',
        ]);
        $response_array[] = ['id_pago' => $id_pago, 'id_proveedor' => $id_proveedor, 'efectivo' => $efectivo];
    } else {
        $response_array[] = ['id_pago' => 0, 'id_proveedor' => 0];
    }
    echo json_encode($response_array);
}

// recalcula saldo proveedor
function recalcula($link, $id_sucursal, $abono, $id_proveedor, $fecha_act, $hora_act, $id_usuario_act)
{
    asegurarSaldoProveedorPago($link, $id_sucursal, $id_proveedor, $id_usuario_act, $fecha_act, $hora_act);
    mysqli_query($link, "UPDATE cc_saldos_proveedores SET efectivo_hoy = efectivo_hoy + $abono, fecha_act='$fecha_act', hora_act='$hora_act', id_usuario_act= $id_usuario_act WHERE id_sucursal= $id_sucursal and id_proveedor = $id_proveedor");
    $row_efectivo = mysqli_fetch_assoc(mysqli_query($link, "SELECT sum(efectivo_hoy) as 'efectivo_hoy' FROM cc_saldos_proveedores WHERE id_sucursal = $id_sucursal and id_proveedor = $id_proveedor"));
    $efectivo = $row_efectivo['efectivo_hoy'] ?? 0;
    cc_sync_enqueue($link, (int) $id_sucursal, 'saldo_proveedor', 'upsert', [
        'id_proveedor' => (int) $id_proveedor,
    ], [
        'tabla' => 'cc_saldos_proveedores',
        'motivo' => 'pago_proveedor_actualizacion',
    ]);
    return round((float) $efectivo, 2);
}
