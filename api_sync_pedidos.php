<?php
header('Content-Type: application/json; charset=utf-8');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Debes iniciar sesión.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$idSucursalSesion = (int)($_SESSION['id_sucursal'] ?? 0);
if ($idSucursalSesion <= 0) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'No hay una sucursal asignada a tu sesión.'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/functions/config.php';
require_once __DIR__ . '/functions/bitacora_helper.php';
$action = $_REQUEST['action'] ?? 'get_orders';
if (!cc_es_entorno_gcp() && $action !== 'get_orders') {
    // En sucursales locales se requiere el enlace remoto para sincronizar.
    // El listado no usa GCP; en producción la base actual ya es la central.
    require_once __DIR__ . '/functions/config_2.php';
}
require_once __DIR__ . '/functions/sync_pedidos_web.php';
require_once __DIR__ . '/functions/sync_queue.php';
require_once __DIR__ . '/functions/whatsapp_helper.php';
require_once __DIR__ . '/storefront_logic.php';
set_exception_handler(function ($e) { http_response_code(500); echo json_encode(['success'=>false,'message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE); });
function instanciaWhatsAppSucursal($link, $idSucursal) {
    // La estructura local no siempre incluye instancia_evolution.
    // Mantener el mapa evita que una consulta opcional rompa la sincronización.
    $idSucursal = (int)$idSucursal;
    return [1=>'ecatepec', 2=>'olimpica', 5=>'test_abstrings'][$idSucursal] ?? 'test_abstrings';
}

$link = $link ?? null;
if (!$link) {
    echo json_encode(['success' => false, 'message' => 'Error de conexión a la base de datos.']);
    exit;
}

storefront_ensure_order_tables($link);

// La sucursal 9 es el monitor central existente; las demás sesiones quedan
// siempre limitadas a su sucursal aunque envíen otro id_sucursal.
$idSucursal = $idSucursalSesion;
if ($idSucursalSesion === 9 && isset($_REQUEST['id_sucursal'])) {
    $idSucursal = max(0, (int)$_REQUEST['id_sucursal']);
}

if ($action === 'get_orders') {
    $statusFilter = isset($_REQUEST['estatus']) ? mysqli_real_escape_string($link, $_REQUEST['estatus']) : '';
    $where = ($idSucursal > 0) ? "WHERE p.id_sucursal = $idSucursal" : "WHERE 1=1";
    if ($statusFilter !== '') {
        $where .= " AND p.estatus = '$statusFilter'";
    }

    $sql = "SELECT p.*, s.desc_sucursal 
            FROM cc_pedidos_web p 
            LEFT JOIN cc_sucursales s ON s.id_sucursal = p.id_sucursal 
            $where 
            ORDER BY p.fecha_ingreso DESC 
            LIMIT 100";

    $orders = [];
    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $orderId = (int)$row['id_pedido'];
            $items = [];
            $itemsSql = "SELECT * FROM cc_det_pedidos_web WHERE id_pedido = $orderId";
            if ($itemsRes = mysqli_query($link, $itemsSql)) {
                while ($itemRow = mysqli_fetch_assoc($itemsRes)) {
                    $itemRow['precio_unitario'] = (float)$itemRow['precio_unitario'];
                    $itemRow['cantidad'] = (float)$itemRow['cantidad'];
                    $itemRow['subtotal'] = (float)$itemRow['subtotal'];
                    $items[] = $itemRow;
                }
                mysqli_free_result($itemsRes);
            }
            $row['items'] = $items;
            $row['subtotal'] = (float)$row['subtotal'];
            $row['total'] = (float)$row['total'];
            $orders[] = $row;
        }
        mysqli_free_result($result);
    }

    echo json_encode(['success' => true, 'id_sucursal' => $idSucursal, 'count' => count($orders), 'orders' => $orders]);
    exit;
}

if ($action === 'prepare_order') {
    $orderId = (int)($_REQUEST['id_pedido'] ?? 0);
    $res = mysqli_query($link, "SELECT p.cliente_telefono, p.id_sucursal FROM cc_pedidos_web p WHERE p.id_pedido = $orderId AND p.id_sucursal = $idSucursal LIMIT 1");
    $order = $res ? mysqli_fetch_assoc($res) : null;
    if (!$order) { echo json_encode(['success'=>false,'message'=>'Pedido no encontrado.']); exit; }
    mysqli_query($link, "UPDATE cc_pedidos_web SET estatus='en_preparacion' WHERE id_pedido=$orderId AND id_sucursal=$idSucursal");
    if (function_exists('cc_sync_notificar_estatus_a_gcp')) {
        cc_sync_notificar_estatus_a_gcp($orderId, 'en_preparacion');
    }
    $wa = enviarWhatsApp($order['cliente_telefono'], 'Su pedido está en preparación, enseguida se le envía el importe exacto.', instanciaWhatsAppSucursal($link, $order['id_sucursal']));
    echo json_encode(['success'=>true,'whatsapp'=>!empty($wa['success'])]); exit;
}

if ($action === 'send_amount') {
    $orderId = (int)($_REQUEST['id_pedido'] ?? 0);
    $res = mysqli_query($link, "SELECT p.* FROM cc_pedidos_web p WHERE p.id_pedido=$orderId AND p.id_sucursal=$idSucursal AND p.estatus='en_preparacion' LIMIT 1");
    $order = $res ? mysqli_fetch_assoc($res) : null;
    if (!$order) { echo json_encode(['success'=>false,'message'=>'El pedido debe estar en preparación.']); exit; }
    $postedQty = isset($_POST['cantidades_json']) ? json_decode($_POST['cantidades_json'], true) : [];
    if (!is_array($postedQty)) $postedQty = [];
    $postedByCode = isset($_POST['cantidades_codigo_json']) ? json_decode($_POST['cantidades_codigo_json'], true) : [];
    if (!is_array($postedByCode)) $postedByCode = [];
    $subtotal = 0; $items = mysqli_query($link, "SELECT * FROM cc_det_pedidos_web WHERE id_pedido=$orderId");
    if (!$items) { echo json_encode(['success'=>false,'message'=>'Error al leer los productos: '.mysqli_error($link)], JSON_UNESCAPED_UNICODE); exit; }
    while ($item = mysqli_fetch_assoc($items)) {
        $id = (int)$item['id_detalle'];
        $codeKey = (string)$item['codigo'];
        $qtyRaw = array_key_exists($codeKey, $postedByCode) ? $postedByCode[$codeKey] : (array_key_exists((string)$id, $postedQty) ? $postedQty[(string)$id] : ($_POST['cantidades'][$id] ?? $item['cantidad']));
        $qty = round((float)$qtyRaw, 2);
        if ($qty <= 0) { echo json_encode(['success'=>false,'message'=>'Cantidad inválida.']); exit; }
        $line = round($qty * (float)$item['precio_unitario'], 2); $subtotal += $line;
        mysqli_query($link, "UPDATE cc_det_pedidos_web SET cantidad=$qty, subtotal=$line WHERE id_detalle=$id AND id_pedido=$orderId");
    }
    $total = round($subtotal + (float)$order['costo_envio'], 2);
    mysqli_query($link, "UPDATE cc_pedidos_web SET subtotal=$subtotal,total=$total WHERE id_pedido=$orderId AND id_sucursal=$idSucursal");
    $remote = function_exists('cc_get_gcp_link') ? cc_get_gcp_link() : null;
    if ($remote) {
        mysqli_query($remote, "UPDATE cc_pedidos_web SET subtotal=$subtotal,total=$total WHERE id_pedido=$orderId AND id_sucursal=$idSucursal");
        $syncItems = mysqli_query($link, "SELECT codigo,cantidad,subtotal FROM cc_det_pedidos_web WHERE id_pedido=$orderId");
        while ($syncItem = mysqli_fetch_assoc($syncItems)) {
            $codigo = mysqli_real_escape_string($remote, (string)$syncItem['codigo']);
            $sq=(float)$syncItem['cantidad']; $ss=(float)$syncItem['subtotal'];
            mysqli_query($remote, "UPDATE cc_det_pedidos_web SET cantidad=$sq,subtotal=$ss WHERE codigo='$codigo' AND id_pedido=$orderId");
        }
    }
    $pedidoLink = 'https://carniceriaselcinco.com/mis_pedidos.php?telefono=' . rawurlencode($order['cliente_telefono']);
    $mensaje = "Su pedido está listo.\n\nImporte exacto: $" . number_format($total, 2, '.', ',') . "\n\nConsulta tu pedido:\n" . $pedidoLink . "\n\nDatos para transferencia SPEI:\nBanco: Banamex\nBeneficiario: Ismael Bautista Serna\nCLABE: 002180700531169120\nConcepto: Pedido #" . $orderId . "\n\nEnvía tu comprobante por WhatsApp al finalizar tu pedido.";
    $wa = enviarWhatsApp($order['cliente_telefono'], $mensaje, instanciaWhatsAppSucursal($link, $order['id_sucursal']));
    $whatsappOk = !empty($wa['success']);
    if ($whatsappOk) {
        mysqli_query($link, "UPDATE cc_pedidos_web SET importe_enviado = 1 WHERE id_pedido = $orderId");
        $remoteAfterWa = function_exists('cc_get_gcp_link') ? cc_get_gcp_link() : null;
        if ($remoteAfterWa) {
            mysqli_query($remoteAfterWa, "UPDATE cc_pedidos_web SET importe_enviado = 1 WHERE id_pedido = $orderId AND id_sucursal = $idSucursal");
        }
    }
    echo json_encode(['success'=>true,'total'=>$total,'whatsapp'=>$whatsappOk,'importe_enviado'=>$whatsappOk ? 1 : 0]); exit;
}

if ($action === 'sync_from_gcp') {
    $res = cc_sync_pedidos_desde_gcp($link, null, $idSucursal);
    echo json_encode($res);
    exit;
}

if ($action === 'complete_order') {
    $orderId = isset($_REQUEST['id_pedido']) ? (int)$_REQUEST['id_pedido'] : 0;
    if ($orderId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Folio de pedido no válido.']);
        exit;
    }

    $res = storefront_process_order_and_deduct_stock($link, $orderId, $idSucursal);
    if (!empty($res['success']) && function_exists('cc_sync_notificar_estatus_a_gcp')) {
        cc_sync_notificar_estatus_a_gcp($orderId, 'completado');
    }
    echo json_encode($res);
    exit;
}

if ($action === 'update_status') {
    $orderId = isset($_REQUEST['id_pedido']) ? (int)$_REQUEST['id_pedido'] : 0;
    $newStatus = isset($_REQUEST['estatus']) ? mysqli_real_escape_string($link, $_REQUEST['estatus']) : '';

    $allowed = ['nuevo', 'en_preparacion', 'en_camino', 'completado', 'cancelado'];
    if ($orderId <= 0 || !in_array($newStatus, $allowed, true)) {
        echo json_encode(['success' => false, 'message' => 'Estatus o folio no válido.']);
        exit;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $idRepartidor = isset($_REQUEST['id_repartidor']) ? (int)$_REQUEST['id_repartidor'] : (int)($_SESSION['id'] ?? 0);

    if ($newStatus === 'completado') {
        $res = storefront_process_order_and_deduct_stock($link, $orderId, $idSucursal);
        if (!empty($res['success'])) {
            $repSql = ($idRepartidor > 0) ? ", id_repartidor = $idRepartidor" : "";
            mysqli_query($link, "UPDATE cc_pedidos_web SET fecha_entrega = NOW() $repSql WHERE id_pedido = $orderId AND id_sucursal = $idSucursal");
            if (function_exists('cc_sync_notificar_estatus_a_gcp')) {
                cc_sync_notificar_estatus_a_gcp($orderId, 'completado');
            }
        }
        echo json_encode($res);
        exit;
    }

    $whereBranch = "AND id_sucursal = $idSucursal";
    $repSet = ($idRepartidor > 0 && in_array($newStatus, ['en_camino', 'en_preparacion'])) ? ", id_repartidor = $idRepartidor" : "";
    $upd = mysqli_query($link, "UPDATE cc_pedidos_web SET estatus = '$newStatus' $repSet WHERE id_pedido = $orderId $whereBranch");
    if ($upd) {
        if (function_exists('cc_sync_notificar_estatus_a_gcp')) {
            cc_sync_notificar_estatus_a_gcp($orderId, $newStatus);
        }
        echo json_encode(['success' => true, 'message' => "Estatus actualizado a '$newStatus'."]);
    } else {
        echo json_encode(['success' => false, 'message' => 'No se pudo actualizar el estatus.']);
    }
    exit;
}

if ($action === 'set_paid') {
    $orderId = (int)($_REQUEST['id_pedido'] ?? 0);
    $pagado = !empty($_REQUEST['pagado']) ? 1 : 0;
    if ($orderId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Folio de pedido inválido.']);
        exit;
    }

    $qOrder = mysqli_query($link, "SELECT id_pedido, estatus, id_venta FROM cc_pedidos_web WHERE id_pedido = $orderId AND id_sucursal = $idSucursal LIMIT 1");
    $order = $qOrder ? mysqli_fetch_assoc($qOrder) : null;
    if (!$order) {
        echo json_encode(['success' => false, 'message' => 'Pedido no encontrado.']);
        exit;
    }

    $updated = mysqli_query($link, "UPDATE cc_pedidos_web SET pagado = $pagado WHERE id_pedido = $orderId AND id_sucursal = $idSucursal");
    if (!$updated) {
        echo json_encode(['success' => false, 'message' => 'No se pudo guardar el pago en la sucursal: ' . mysqli_error($link)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $synced = function_exists('cc_sync_notificar_estatus_a_gcp')
        ? cc_sync_notificar_estatus_a_gcp($orderId, (string)$order['estatus'], (int)($order['id_venta'] ?? 0), $pagado)
        : false;

    echo json_encode(['success' => true, 'pagado' => $pagado, 'gcp_synced' => $synced]);
    exit;
}

if ($action === 'load_to_pos') {
    $orderId = isset($_REQUEST['id_pedido']) ? (int)$_REQUEST['id_pedido'] : 0;
    if ($orderId <= 0) {
        echo json_encode(['success' => false, 'message' => 'Folio de pedido inválido.']);
        exit;
    }

    $qOrder = mysqli_query($link, "SELECT * FROM cc_pedidos_web WHERE id_pedido = $orderId AND id_sucursal = $idSucursal LIMIT 1");
    if (!$qOrder || !($order = mysqli_fetch_assoc($qOrder))) {
        echo json_encode(['success' => false, 'message' => 'Pedido no encontrado.']);
        exit;
    }
    if ((int)($order['id_venta'] ?? 0) > 0) {
        echo json_encode(['success'=>false,'already_loaded'=>true,'id_venta'=>(int)$order['id_venta'],'id_pedido'=>$orderId,'message'=>'El pedido ya está relacionado con la Venta #'.(int)$order['id_venta'].'. No se duplicó.']);
        exit;
    }

    $targetSucursal = $idSucursal;
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $userId = (int)($_SESSION['id'] ?? 1);
    $fecha = date('Y-m-d');
    $hora = date('H:i:s');

    $maxQuery = mysqli_query($link, "SELECT GREATEST(
        COALESCE((SELECT MAX(id_venta) FROM cc_ventas WHERE id_sucursal = $targetSucursal), 0),
        COALESCE((SELECT MAX(id_venta) FROM cc_det_ventas WHERE id_sucursal = $targetSucursal), 0)
    ) as max_id");
    $maxRow = $maxQuery ? mysqli_fetch_assoc($maxQuery) : null;
    $newIdVenta = ((int)($maxRow['max_id'] ?? 0)) + 1;

    $tipoPago = ($order['metodo_pago'] === 'efectivo') ? 1 : 2;
    $clientePago = !empty($_REQUEST['cliente_pago']);
    $pagado = $clientePago ? 1 : 0;
    $total = (float)$order['total'];
    $importeRecibido = $clientePago ? $total : 0;

    mysqli_begin_transaction($link);
    try {
        $insHeader = mysqli_query($link, "INSERT INTO cc_det_ventas 
            (id_sucursal, id_venta, estatus, id_cierre, id_cliente, id_empleado, pagado, importe_recibido, tipo_pago, id_usuario, fecha_ingreso, hora_ingreso, fecha_act, hora_act, id_usuario_act)
            VALUES 
            ($targetSucursal, $newIdVenta, 0, 0, 0, 0, $pagado, $importeRecibido, $tipoPago, $userId, '$fecha', '$hora', '$fecha', '$hora', $userId)");

        if (!$insHeader) {
            throw new Exception("Error al crear encabezado de venta: " . mysqli_error($link));
        }

        $qItems = mysqli_query($link, "SELECT * FROM cc_det_pedidos_web WHERE id_pedido = $orderId");
        $consecutivo = 1;
        while ($item = mysqli_fetch_assoc($qItems)) {
            $codigoEsc = mysqli_real_escape_string($link, $item['codigo']);
            $cant = (float)$item['cantidad'];
            $pu = (float)$item['precio_unitario'];

            $prodQuery = mysqli_query($link, "SELECT precio_compra FROM cc_productos WHERE id_sucursal = $targetSucursal AND codigo = '$codigoEsc' LIMIT 1");
            $prodRow = $prodQuery ? mysqli_fetch_assoc($prodQuery) : null;
            $precioCompra = (float)($prodRow['precio_compra'] ?? 0.00);

            $insItem = mysqli_query($link, "INSERT INTO cc_ventas
                (id_sucursal, id_venta, id_consecutivo, codigo, precio_compra, precio_venta, cantidad, clave_externa, estatus, id_usuario, fecha_ingreso, hora_ingreso, fecha_act, hora_act, id_usuario_act)
                VALUES
                ($targetSucursal, $newIdVenta, $consecutivo, '$codigoEsc', $precioCompra, $pu, $cant, 'ONLINE', 0, $userId, '$fecha', '$hora', '$fecha', '$hora', $userId)");

            if (!$insItem) {
                throw new Exception("Error al insertar partida en POS: " . mysqli_error($link));
            }
            $consecutivo++;
        }

        $estatusPedido = $clientePago ? 'completado' : 'en_preparacion';
        mysqli_query($link, "UPDATE cc_pedidos_web SET estatus = '$estatusPedido', id_venta = $newIdVenta, pagado = $pagado WHERE id_pedido = $orderId AND id_sucursal = $idSucursal");
        if (function_exists('cc_sync_notificar_estatus_a_gcp')) {
            cc_sync_notificar_estatus_a_gcp($orderId, $estatusPedido, $newIdVenta, $pagado);
        }

        mysqli_commit($link);

        // El pedido web y la venta POS son registros distintos. Encolar ambos
        // garantiza que la venta creada (incluida la venta #6) llegue a GCP.
        cc_sync_enqueue($link, $targetSucursal, 'venta', 'upsert', [
            'id_venta' => $newIdVenta,
        ], ['tabla' => 'cc_ventas', 'motivo' => 'pedido_web', 'id_pedido' => $orderId]);
        cc_sync_enqueue($link, $targetSucursal, 'venta_detalle', 'upsert', [
            'id_venta' => $newIdVenta,
        ], ['tabla' => 'cc_det_ventas', 'motivo' => 'pedido_web', 'id_pedido' => $orderId]);

        // Intentar enviarla inmediatamente; si GCP no responde, queda en cola
        // para el respaldo/procesador posterior sin perder la venta local.
        $cc_sync_emit_json_header = false;
        ob_start();
        require __DIR__ . '/functions/run_sync_queue_processor.php';
        ob_end_clean();

        echo json_encode([
            'success' => true,
            'id_venta' => $newIdVenta,
            'id_pedido' => $orderId,
            'redirect_url' => 'inicio.php?id_venta=' . $newIdVenta,
            'message' => "Pedido #$orderId cargado con éxito en Punto de Venta como Venta #$newIdVenta."
        ]);
        exit;
    } catch (Throwable $e) {
        mysqli_rollback($link);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

if ($action === 'get_branch_stock') {
    $sql = "SELECT codigo, descripcion, almacen, precio_venta FROM cc_productos WHERE id_sucursal = $idSucursal AND activo = 1 ORDER BY descripcion ASC";
    $products = [];
    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $row['almacen'] = (float)$row['almacen'];
            $row['precio_venta'] = (float)$row['precio_venta'];
            $products[] = $row;
        }
        mysqli_free_result($result);
    }
    echo json_encode(['success' => true, 'id_sucursal' => $idSucursal, 'products' => $products]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Acción no reconocida.']);
