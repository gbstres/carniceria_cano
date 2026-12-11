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

$id_usuario = (int) $_SESSION["id"];
$nombre_usuario_actual = $_SESSION["nombre"] ?? $_SESSION["username"] ?? 'Usuario';
$id_sucursal_sesion = (int) ($_SESSION["id_sucursal"] ?? 1);
$esAdmin = tienePermiso('ver');

// Sucursal seleccionada (permite cambiar si es admin, de lo contrario la de la sesión)
$id_sucursal = $esAdmin && isset($_REQUEST['id_sucursal']) ? (int) $_REQUEST['id_sucursal'] : $id_sucursal_sesion;
if ($id_sucursal <= 0) {
    $id_sucursal = $id_sucursal_sesion > 0 ? $id_sucursal_sesion : 1;
}

$fecha_hoy = date('Y-m-d');
$fecha_sel = isset($_REQUEST['fecha']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_REQUEST['fecha']) ? $_REQUEST['fecha'] : $fecha_hoy;
$hora_actual = date('H:i:s');

$alerta = null;
$bloqueado = isset($_GET['bloqueado']) && $_GET['bloqueado'] == '1';

// Cargar información de la sucursal
$desc_sucursal = "Sucursal " . $id_sucursal;
$qSuc = mysqli_query($link, "SELECT desc_sucursal FROM cc_sucursales WHERE id_sucursal = $id_sucursal");
if ($qSuc && $rSuc = mysqli_fetch_assoc($qSuc)) {
    $desc_sucursal = $rSuc['desc_sucursal'];
}

// Cargar lista de sucursales para el selector (si es admin)
$sucursales = [];
$qAllSuc = mysqli_query($link, "SELECT id_sucursal, desc_sucursal FROM cc_sucursales WHERE activo = 1 ORDER BY id_sucursal ASC");
if ($qAllSuc) {
    while ($r = mysqli_fetch_assoc($qAllSuc)) {
        $sucursales[(int) $r['id_sucursal']] = $r['desc_sucursal'];
    }
}

// 1. PROCESAR GUARDADO DE BITÁCORA DE APERTURA
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_bitacora'])) {
    $nombre_responsable = trim($_POST['nombre_responsable'] ?? $nombre_usuario_actual);
    $observaciones_gen = trim($_POST['observaciones'] ?? '');
    $respuestas_raw = $_POST['respuestas'] ?? [];
    $observaciones_tareas = $_POST['obs_tarea'] ?? [];

    $respuestas_formateadas = [];
    foreach ($respuestas_raw as $idTarea => $respVal) {
        $idT = (int) $idTarea;
        $respuestas_formateadas[$idT] = [
            'tarea_nombre' => trim($_POST['tarea_nombre'][$idT] ?? ''),
            'respuesta' => strtoupper(trim($respVal)),
            'observacion' => trim($observaciones_tareas[$idT] ?? '')
        ];
    }

    $resGuardar = cc_guardar_bitacora(
        $link,
        $id_sucursal,
        'APERTURA',
        $fecha_sel,
        $hora_actual,
        $id_usuario,
        $nombre_responsable,
        $respuestas_formateadas,
        $observaciones_gen
    );

    if ($resGuardar['success']) {
        // La bitácora se guarda localmente y también se encola. Procesar la
        // cola en este mismo flujo evita que quede pendiente indefinidamente.
        $syncApertura = null;
        $cc_sync_emit_json_header = false;
        ob_start();
        require __DIR__ . '/../functions/run_sync_queue_processor.php';
        $syncRaw = trim(ob_get_clean());
        $syncApertura = json_decode($syncRaw, true);

        // Si venía bloqueado el POS y es la fecha de hoy y sucursal de sesión, redirigir al POS
        if ($bloqueado || isset($_POST['ir_pos'])) {
            $syncFlag = (is_array($syncApertura) && (int)($syncApertura['failed'] ?? 0) === 0) ? '1' : '0';
            header("location: ../main/inicio.php?bitacora_ok=1&sync_ok=" . $syncFlag);
            exit;
        }
        $alerta = [
            'tipo' => 'success',
            'mensaje' => (is_array($syncApertura) && (int)($syncApertura['failed'] ?? 0) === 0)
                ? 'Bitácora de Apertura guardada y sincronizada con GCP.'
                : 'Bitácora guardada localmente; la sincronización con GCP quedó pendiente.'
        ];
    } else {
        $alerta = [
            'tipo' => 'danger',
            'mensaje' => $resGuardar['message']
        ];
    }
}

// Cargar tareas activas de apertura para esta sucursal
$tareasApertura = cc_obtener_tareas_bitacora($link, $id_sucursal, 'APERTURA');

// Consultar si ya existe registro para la fecha seleccionada
$registroExistente = cc_obtener_registro_bitacora($link, $id_sucursal, 'APERTURA', $fecha_sel);
$yaCompletadaHoy = ($fecha_sel === $fecha_hoy && cc_verificar_bitacora_apertura($link, $id_sucursal, $fecha_hoy));
if ($yaCompletadaHoy) {
    // Si un administrador seleccionó otra sucursal, el POS debe validar
    // exactamente la misma sucursal que acaba de abrir en esta pantalla.
    if ($esAdmin && $id_sucursal > 0) {
        $_SESSION['id_sucursal'] = $id_sucursal;
    }
    $_SESSION['apertura_verificada_sucursal'] = $id_sucursal;
    $_SESSION['apertura_verificada_fecha'] = $fecha_hoy;
}

// Consultar historial reciente de aperturas (últimos 10 registros)
$sqlHistorial = "SELECT r.id_registro, r.fecha, r.hora, r.nombre_usuario, r.observaciones,
                        (SELECT COUNT(*) FROM cc_bitacora_respuestas br WHERE br.id_registro = r.id_registro AND br.respuesta = 'NO') as fallas,
                        (SELECT COUNT(*) FROM cc_bitacora_respuestas br WHERE br.id_registro = r.id_registro) as total_respuestas
                 FROM cc_bitacora_registros r
                 WHERE r.id_sucursal = $id_sucursal AND r.tipo = 'APERTURA'
                 ORDER BY r.fecha DESC, r.hora DESC LIMIT 10";
$resHistorial = mysqli_query($link, $sqlHistorial);
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="shortcut icon" href="../img/logo_1.png">
    <title>Bitácora de Inicio (Apertura) - Carnicería Cano</title>
    <link rel="stylesheet" href="../css/bootstrap.css">
    <link rel="stylesheet" href="../css/bootstrap-icons.css">
    <link rel="stylesheet" href="../css/navbar.css">
    <script src="../js/jquery-3.5.1.js"></script>
    <style>
        .header-bitacora {
            background: linear-gradient(135deg, #1e3a8a 0%, #3b82f6 100%);
            color: #fff;
            border-radius: 8px 8px 0 0;
            padding: 1.25rem 1.5rem;
        }
        .btn-check:checked + .btn-outline-success {
            background-color: #198754;
            color: white;
            font-weight: bold;
        }
        .btn-check:checked + .btn-outline-danger {
            background-color: #dc3545;
            color: white;
            font-weight: bold;
        }
        .task-card {
            transition: all 0.2s ease-in-out;
            border-left: 4px solid #3b82f6;
        }
        .task-card:hover {
            box-shadow: 0 4px 8px rgba(0,0,0,0.06);
        }
        .task-falla {
            border-left-color: #dc3545 !important;
            background-color: #fff5f5;
        }
        .task-ok {
            border-left-color: #198754 !important;
        }
    </style>
</head>
<body class="bg-light">
    <main>
        <div class="container py-3">
            <?php require_once "../components/nav.php"; ?>

            <?php if ($bloqueado): ?>
                <div class="alert alert-danger shadow-sm border-2 border-danger mt-3 d-flex align-items-center" role="alert">
                    <i class="bi bi-shield-lock-fill fs-2 text-danger me-3"></i>
                    <div>
                        <h5 class="alert-heading fw-bold mb-1">Punto de Venta no iniciado</h5>
                        <p class="mb-0">
                            Por política operativa de sucursales, <strong>debe verificar y registrar la Bitácora de Apertura</strong> de los equipos antes de poder realizar ventas en el Punto de Venta.
                        </p>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($alerta): ?>
                <div class="alert alert-<?php echo $alerta['tipo']; ?> alert-dismissible fade show mt-3" role="alert">
                    <i class="bi <?php echo ($alerta['tipo'] === 'success') ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'; ?> me-2"></i>
                    <?php echo htmlspecialchars($alerta['mensaje']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <!-- TARJETA PRINCIPAL DE LA BITÁCORA -->
            <div class="card shadow-sm mt-3 border-0">
                <div class="header-bitacora d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <span class="badge bg-light text-primary fw-bold text-uppercase mb-1">Carnicería Cano</span>
                        <h3 class="mb-0 fw-bold">
                            <i class="bi bi-sun-fill text-warning me-2"></i>BITÁCORA DE APERTURA
                        </h3>
                        <p class="small text-white-50 mb-0">Inspección matutina de funcionamiento de equipos y maquinaria de la sucursal.</p>
                    </div>
                    <div class="text-end">
                        <div class="fs-5 fw-bold text-white"><?php echo htmlspecialchars($desc_sucursal); ?></div>
                        <div class="small text-white-50"><i class="bi bi-calendar3 me-1"></i><?php echo $fecha_sel; ?> | <i class="bi bi-clock me-1"></i><?php echo $hora_actual; ?></div>
                    </div>
                </div>

                <div class="card-body p-4">
                    <!-- Selector de Sucursal y Fecha (para administradores o consulta) -->
                    <form method="GET" class="row g-2 align-items-end mb-4 p-3 bg-light rounded border">
                        <?php if ($esAdmin): ?>
                            <div class="col-md-5">
                                <label class="form-label fw-bold small text-secondary mb-1">
                                    <i class="bi bi-shop me-1"></i>Sucursal:
                                </label>
                                <select name="id_sucursal" class="form-select fw-semibold" onchange="this.form.submit()">
                                    <?php foreach ($sucursales as $sId => $sNom): ?>
                                        <option value="<?php echo $sId; ?>" <?php echo ($id_sucursal === $sId) ? 'selected' : ''; ?>>
                                            Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php else: ?>
                            <input type="hidden" name="id_sucursal" value="<?php echo $id_sucursal; ?>">
                        <?php endif; ?>

                        <div class="col-md-4">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-calendar-event me-1"></i>Fecha de Inspección:
                            </label>
                            <input type="date" name="fecha" class="form-control" value="<?php echo $fecha_sel; ?>" onchange="this.form.submit()">
                        </div>

                        <div class="col-md-3 d-flex gap-2">
                            <?php if ($yaCompletadaHoy && $fecha_sel === $fecha_hoy): ?>
                                <a href="../main/inicio.php" class="btn btn-success w-100 fw-bold">
                                    <i class="bi bi-cart-check-fill me-1"></i> Ir al Punto de Venta
                                </a>
                            <?php else: ?>
                                <button type="submit" class="btn btn-outline-primary w-100">
                                    <i class="bi bi-search me-1"></i> Consultar fecha
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>

                    <!-- Estado actual del registro -->
                    <?php if ($yaCompletadaHoy): ?>
                        <div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between p-3 mb-4 rounded border-2 border-success">
                            <div class="d-flex align-items-center">
                                <i class="bi bi-check-circle-fill fs-2 text-success me-3"></i>
                                <div>
                                    <h6 class="fw-bold mb-1 text-success">
                                        Bitácora de Apertura registrada para esta fecha
                                    </h6>
                                    <span class="small text-muted">
                                        Registrada por <strong><?php echo htmlspecialchars($registroExistente['nombre_usuario']); ?></strong>
                                        a las <strong><?php echo htmlspecialchars($registroExistente['hora']); ?></strong>.
                                    </span>
                                </div>
                            </div>
                            <div class="mt-2 mt-md-0 d-flex gap-2">
                                <a href="../main/inicio.php" class="btn btn-success fw-bold">
                                    <i class="bi bi-cash-coin me-1"></i> Abrir Punto de Venta
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-warning d-flex align-items-center mb-4 py-2">
                            <i class="bi bi-exclamation-circle-fill fs-4 text-warning me-2"></i>
                            <div>
                                <strong>Pendiente de Apertura:</strong> Verifique los equipos listados a continuación antes de arrancar operaciones.
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- FORMULARIO DE CAPTURA DE BITÁCORA -->
                    <form method="POST" action="inicio_dia.php" id="formBitacoraApertura">
                        <input type="hidden" name="id_sucursal" value="<?php echo $id_sucursal; ?>">
                        <input type="hidden" name="fecha" value="<?php echo $fecha_sel; ?>">
                        <?php if ($bloqueado): ?>
                            <input type="hidden" name="bloqueado" value="1">
                        <?php endif; ?>

                        <!-- Datos del Responsable -->
                        <div class="row g-3 mb-4 p-3 bg-white border rounded">
                            <div class="col-md-6">
                                <label class="form-label fw-bold text-dark mb-1">
                                    <i class="bi bi-person-badge me-1"></i>Nombre del Responsable de Apertura:
                                </label>
                                <input type="text" name="nombre_responsable" class="form-control fw-semibold"
                                    value="<?php echo htmlspecialchars($registroExistente['nombre_usuario'] ?? $nombre_usuario_actual); ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-bold text-dark mb-1"><i class="bi bi-calendar3 me-1"></i>Fecha:</label>
                                <input type="text" class="form-control bg-light" value="<?php echo $fecha_sel; ?>" readonly>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-bold text-dark mb-1"><i class="bi bi-clock me-1"></i>Hora:</label>
                                <input type="text" class="form-control bg-light" value="<?php echo $registroExistente['hora'] ?? $hora_actual; ?>" readonly>
                            </div>
                        </div>

                        <!-- Barra de acción rápida -->
                        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                            <h5 class="fw-bold text-dark mb-0">
                                <i class="bi bi-gear-fill text-primary me-2"></i>Lista de Equipos y Maquinaria
                            </h5>
                            <div>
                                <button type="button" class="btn btn-sm btn-outline-success fw-bold" id="btnMarcarTodoSi">
                                    <i class="bi bi-check2-all me-1"></i> Marcar TODOS como "FUNCIONA: SÍ"
                                </button>
                            </div>
                        </div>

                        <!-- Grid de Equipos -->
                        <?php if (empty($tareasApertura)): ?>
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>No hay equipos configurados para la bitácora de apertura de esta sucursal.
                                <?php if ($esAdmin): ?>
                                    <a href="../mantenimientos/tareas_bitacora.php?id_sucursal_sel=<?php echo $id_sucursal; ?>" class="alert-link">
                                        Ir al Mantenimiento de Tareas para agregarlos.
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="row g-3">
                                <?php foreach ($tareasApertura as $t): ?>
                                    <?php
                                    $idT = (int) $t['id_tarea'];
                                    $respVal = $registroExistente['respuestas'][$idT]['respuesta'] ?? '';
                                    $obsVal = $registroExistente['respuestas'][$idT]['observaciones'] ?? '';
                                    ?>
                                    <div class="col-md-6">
                                        <div class="card p-3 task-card <?php echo ($respVal === 'NO') ? 'task-falla' : (($respVal === 'SI') ? 'task-ok' : ''); ?>" id="card_tarea_<?php echo $idT; ?>">
                                            <input type="hidden" name="tarea_nombre[<?php echo $idT; ?>]" value="<?php echo htmlspecialchars($t['tarea']); ?>">
                                            
                                            <div class="d-flex justify-content-between align-items-center mb-2">
                                                <div class="fw-bold text-dark">
                                                    <i class="bi bi-cpu me-1 text-primary"></i><?php echo htmlspecialchars($t['tarea']); ?>
                                                    <?php if ((int) $t['requerido'] === 1): ?>
                                                        <span class="text-danger" title="Obligatorio">*</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="btn-group" role="group">
                                                    <input type="radio" class="btn-check radio-respuesta" name="respuestas[<?php echo $idT; ?>]"
                                                        id="resp_si_<?php echo $idT; ?>" value="SI" data-id="<?php echo $idT; ?>"
                                                        <?php echo ($respVal === 'SI') ? 'checked' : ''; ?> required>
                                                    <label class="btn btn-sm btn-outline-success px-3" for="resp_si_<?php echo $idT; ?>">
                                                        <i class="bi bi-check-lg me-1"></i>SÍ
                                                    </label>

                                                    <input type="radio" class="btn-check radio-respuesta" name="respuestas[<?php echo $idT; ?>]"
                                                        id="resp_no_<?php echo $idT; ?>" value="NO" data-id="<?php echo $idT; ?>"
                                                        <?php echo ($respVal === 'NO') ? 'checked' : ''; ?> required>
                                                    <label class="btn btn-sm btn-outline-danger px-3" for="resp_no_<?php echo $idT; ?>">
                                                        <i class="bi bi-x-lg me-1"></i>NO
                                                    </label>
                                                </div>
                                            </div>

                                            <?php if (!empty($t['descripcion'])): ?>
                                                <div class="small text-muted mb-2"><?php echo htmlspecialchars($t['descripcion']); ?></div>
                                            <?php endif; ?>

                                            <div class="mt-2 <?php echo ($respVal === 'NO' || !empty($obsVal)) ? '' : 'd-none'; ?>" id="obs_wrapper_<?php echo $idT; ?>">
                                                <input type="text" name="obs_tarea[<?php echo $idT; ?>]" class="form-control form-control-sm border-warning"
                                                    placeholder="Detalle de falla u observación del equipo..."
                                                    value="<?php echo htmlspecialchars($obsVal); ?>">
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Observaciones Generales -->
                        <div class="mt-4 p-3 bg-white border rounded">
                            <label class="form-label fw-bold text-dark">
                                <i class="bi bi-chat-left-text me-1"></i>Observaciones Generales de Apertura:
                            </label>
                            <textarea name="observaciones" class="form-control" rows="3"
                                placeholder="Escriba comentarios adicionales sobre el estado de la sucursal, incidencias al llegar, o novedades del personal..."><?php echo htmlspecialchars($registroExistente['observaciones'] ?? ''); ?></textarea>
                        </div>

                        <!-- Botones de Acción -->
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4 pt-3 border-top">
                            <div>
                                <a href="../main/inicio.php" class="btn btn-outline-secondary">
                                    <i class="bi bi-arrow-left me-1"></i> Volver
                                </a>
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" name="guardar_bitacora" class="btn btn-primary btn-lg fw-bold px-4">
                                    <i class="bi bi-save-fill me-2"></i>Guardar Bitácora de Apertura
                                </button>
                                <button type="submit" name="guardar_bitacora" value="1" class="btn btn-success btn-lg fw-bold px-4" onclick="document.getElementById('ir_pos_input').value = '1';">
                                    <i class="bi bi-cart-check-fill me-2"></i>Guardar e Ir al Punto de Venta
                                </button>
                                <input type="hidden" name="ir_pos" id="ir_pos_input" value="0">
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- HISTORIAL DE APERTURAS RECIENTES -->
            <div class="card shadow-sm mt-4 border-0">
                <div class="card-header bg-white py-3 border-bottom">
                    <h5 class="mb-0 fw-bold text-dark">
                        <i class="bi bi-clock-history text-secondary me-2"></i>Historial Reciente de Aperturas (Sucursal <?php echo $id_sucursal; ?>)
                    </h5>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Fecha</th>
                                    <th>Hora</th>
                                    <th>Responsable</th>
                                    <th class="text-center">Estado Equipos</th>
                                    <th>Observaciones</th>
                                    <th class="text-center">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($resHistorial && mysqli_num_rows($resHistorial) > 0): ?>
                                    <?php while ($h = mysqli_fetch_assoc($resHistorial)): ?>
                                        <tr>
                                            <td class="fw-bold"><?php echo htmlspecialchars($h['fecha']); ?></td>
                                            <td class="text-muted"><?php echo htmlspecialchars($h['hora']); ?></td>
                                            <td><i class="bi bi-person me-1"></i><?php echo htmlspecialchars($h['nombre_usuario']); ?></td>
                                            <td class="text-center">
                                                <?php if ((int)$h['fallas'] > 0): ?>
                                                    <span class="badge bg-danger">
                                                        <i class="bi bi-exclamation-triangle-fill me-1"></i><?php echo (int)$h['fallas']; ?> con falla
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-success">
                                                        <i class="bi bi-check-circle-fill me-1"></i>Todos funcionando (<?php echo (int)$h['total_respuestas']; ?>)
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-muted"><?php echo htmlspecialchars($h['observaciones'] ?: '-'); ?></td>
                                            <td class="text-center">
                                                <a href="inicio_dia.php?id_sucursal=<?php echo $id_sucursal; ?>&fecha=<?php echo $h['fecha']; ?>" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-eye me-1"></i> Ver / Editar
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-3">
                                            No hay registros históricos de apertura para esta sucursal.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            // Marcar todos como SI
            $('#btnMarcarTodoSi').on('click', function() {
                $('input[type="radio"][value="SI"]').prop('checked', true).trigger('change');
            });

            // Manejar cambio en radio buttons
            $('.radio-respuesta').on('change', function() {
                var id = $(this).data('id');
                var val = $(this).val();
                var card = $('#card_tarea_' + id);
                var obsWrapper = $('#obs_wrapper_' + id);

                if (val === 'NO') {
                    card.addClass('task-falla').removeClass('task-ok');
                    obsWrapper.removeClass('d-none');
                } else {
                    card.addClass('task-ok').removeClass('task-falla');
                }
            });

            // Validar antes de enviar
            $('#formBitacoraApertura').on('submit', function(e) {
                var totalTareas = $('.task-card').length;
                var contestadas = $('input[type="radio"]:checked').length;
                if (totalTareas > 0 && contestadas < totalTareas) {
                    e.preventDefault();
                    alert('Debe marcar el estado (SÍ o NO) de todos los equipos antes de guardar.');
                    return false;
                }
            });
        });
    </script>
</body>
</html>
