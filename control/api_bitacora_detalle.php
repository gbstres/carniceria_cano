<?php
session_start();

if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "No autorizado"]);
    exit;
}

require_once "../functions/config.php";
header('Content-Type: application/json; charset=utf-8');

$id_registro = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id_registro <= 0) {
    echo json_encode(["success" => false, "message" => "ID de registro inválido."]);
    exit;
}

$sql = "SELECT r.*, s.desc_sucursal
        FROM cc_bitacora_registros r
        LEFT JOIN cc_sucursales s ON s.id_sucursal = r.id_sucursal
        WHERE r.id_registro = $id_registro LIMIT 1";
$res = mysqli_query($link, $sql);
if (!$res || mysqli_num_rows($res) === 0) {
    echo json_encode(["success" => false, "message" => "Registro no encontrado."]);
    exit;
}

$reg = mysqli_fetch_assoc($res);

$sqlResp = "SELECT id_respuesta, id_tarea, tarea_nombre, respuesta, observaciones
            FROM cc_bitacora_respuestas
            WHERE id_registro = $id_registro
            ORDER BY id_respuesta ASC";
$resResp = mysqli_query($link, $sqlResp);
$respuestas = [];
$totalSi = 0;
$totalNo = 0;

if ($resResp) {
    while ($r = mysqli_fetch_assoc($resResp)) {
        if ($r['respuesta'] === 'SI' || $r['respuesta'] === 'CUMPLE') {
            $totalSi++;
        } else {
            $totalNo++;
        }
        $respuestas[] = $r;
    }
}

echo json_encode([
    "success" => true,
    "registro" => $reg,
    "total_si" => $totalSi,
    "total_no" => $totalNo,
    "respuestas" => $respuestas
], JSON_UNESCAPED_UNICODE);
