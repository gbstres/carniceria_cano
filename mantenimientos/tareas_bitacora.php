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
$id_sucursal_sesion = (int) ($_SESSION["id_sucursal"] ?? 1);
$title = "";
$body = "";

// Sucursal seleccionada para gestionar (por defecto la de la sesión, o GET/POST)
$id_sucursal_sel = isset($_REQUEST['id_sucursal_sel']) ? (int) $_REQUEST['id_sucursal_sel'] : $id_sucursal_sesion;
$filtro_tipo = isset($_REQUEST['filtro_tipo']) ? strtoupper(trim($_REQUEST['filtro_tipo'])) : '';
if (!in_array($filtro_tipo, ['APERTURA', 'CIERRE'], true)) {
    $filtro_tipo = '';
}

// 1. AGREGAR NUEVA TAREA
if (isset($_POST['agregar'])) {
    $sucursal_destino = (int) $_POST['id_sucursal_nueva'];
    $tipo = strtoupper(trim($_POST['tipo']));
    $tarea = mb_strtoupper(trim($_POST['tarea']));
    $descripcion = trim($_POST['descripcion'] ?? '');
    $orden = (int) ($_POST['orden'] ?? 0);
    $requerido = isset($_POST['requerido']) ? 1 : 0;
    $activo = isset($_POST['activo']) ? 1 : 0;
    $aplicar_todas = isset($_POST['aplicar_todas']) && $_POST['aplicar_todas'] == '1';

    if ($tarea === '' || !in_array($tipo, ['APERTURA', 'CIERRE'], true)) {
        $title = "Error";
        $body = "El nombre de la tarea y el tipo son obligatorios.";
    } else {
        $sucursales_insert = [];
        if ($aplicar_todas) {
            $sucursales_insert[] = 0; // plantilla
            $qS = mysqli_query($link, "SELECT id_sucursal FROM cc_sucursales WHERE activo = 1");
            while ($rS = mysqli_fetch_assoc($qS)) {
                $sucursales_insert[] = (int) $rS['id_sucursal'];
            }
        } else {
            $sucursales_insert[] = $sucursal_destino;
        }

        $fecha_ingreso = date('Y-m-d');
        $hora_ingreso = date('H:i:s');
        $insertados = 0;

        foreach ($sucursales_insert as $sId) {
            $sqlIns = "INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, descripcion, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            if ($stmt = mysqli_prepare($link, $sqlIns)) {
                mysqli_stmt_bind_param($stmt, "isssiiiiss", $sId, $tipo, $tarea, $descripcion, $orden, $activo, $requerido, $id_usuario, $fecha_ingreso, $hora_ingreso);
                if (mysqli_stmt_execute($stmt)) {
                    $newId = mysqli_insert_id($link);
                    if (function_exists('cc_sync_enqueue')) {
                        cc_sync_enqueue($link, $sId, 'bitacora_tarea', 'insert', ['id_tarea' => $newId], ['tabla' => 'cc_bitacora_tareas']);
                    }
                    $insertados++;
                }
                mysqli_stmt_close($stmt);
            }
        }

        if ($insertados > 0) {
            $title = "Tarea agregada";
            $body = "Se registró la tarea '$tarea' correctamente.";
            $id_sucursal_sel = $sucursal_destino;
        } else {
            $title = "Error";
            $body = "No fue posible registrar la tarea: " . mysqli_error($link);
        }
    }
}

// 2. EDITAR TAREA
if (isset($_POST['editar'])) {
    $id_tarea = (int) $_POST['id_tarea_e'];
    $sucursal_edit = (int) $_POST['id_sucursal_e'];
    $tipo = strtoupper(trim($_POST['tipo_e']));
    $tarea = mb_strtoupper(trim($_POST['tarea_e']));
    $descripcion = trim($_POST['descripcion_e'] ?? '');
    $orden = (int) ($_POST['orden_e'] ?? 0);
    $requerido = isset($_POST['requerido_e']) ? 1 : 0;
    $activo = isset($_POST['activo_e']) ? 1 : 0;
    $fecha_act = date('Y-m-d');
    $hora_act = date('H:i:s');

    if ($id_tarea <= 0 || $tarea === '' || !in_array($tipo, ['APERTURA', 'CIERRE'], true)) {
        $title = "Error";
        $body = "Datos incompletos para actualizar la tarea.";
    } else {
        $sqlUpd = "UPDATE cc_bitacora_tareas SET
                    id_sucursal = ?, tipo = ?, tarea = ?, descripcion = ?, orden = ?, activo = ?, requerido = ?,
                    id_usuario_act = ?, fecha_act = ?, hora_act = ?
                   WHERE id_tarea = ?";
        if ($stmt = mysqli_prepare($link, $sqlUpd)) {
            mysqli_stmt_bind_param($stmt, "isssiiiissi", $sucursal_edit, $tipo, $tarea, $descripcion, $orden, $activo, $requerido, $id_usuario, $fecha_act, $hora_act, $id_tarea);
            if (mysqli_stmt_execute($stmt)) {
                if (function_exists('cc_sync_enqueue')) {
                    cc_sync_enqueue($link, $sucursal_edit, 'bitacora_tarea', 'update', ['id_tarea' => $id_tarea], ['tabla' => 'cc_bitacora_tareas']);
                }
                $title = "Tarea actualizada";
                $body = "La tarea '$tarea' fue actualizada exitosamente.";
                $id_sucursal_sel = $sucursal_edit;
            } else {
                $title = "Error";
                $body = "Error al actualizar la tarea: " . mysqli_error($link);
            }
            mysqli_stmt_close($stmt);
        }
    }
}

// 3. CAMBIAR ESTATUS / ELIMINAR TAREA
if (isset($_GET['accion']) && isset($_GET['id_tarea'])) {
    $id_tarea = (int) $_GET['id_tarea'];
    $accion = $_GET['accion'];

    $qCheck = mysqli_query($link, "SELECT id_tarea, tarea, id_sucursal, activo FROM cc_bitacora_tareas WHERE id_tarea = $id_tarea");
    if ($qCheck && $rowCheck = mysqli_fetch_assoc($qCheck)) {
        $id_sucursal_sel = (int) $rowCheck['id_sucursal'];
        if ($accion === 'toggle') {
            $nuevoActivo = (int) $rowCheck['activo'] === 1 ? 0 : 1;
            $sqlTog = "UPDATE cc_bitacora_tareas SET activo = $nuevoActivo, id_usuario_act = $id_usuario, fecha_act = CURRENT_DATE(), hora_act = CURRENT_TIME() WHERE id_tarea = $id_tarea";
            if (mysqli_query($link, $sqlTog)) {
                $title = "Estatus modificado";
                $body = "La tarea '" . $rowCheck['tarea'] . "' ahora está " . ($nuevoActivo ? 'ACTIVA' : 'INACTIVA') . ".";
            }
        } elseif ($accion === 'eliminar') {
            // Validar si tiene respuestas históricas
            $qResp = mysqli_query($link, "SELECT COUNT(*) as total FROM cc_bitacora_respuestas WHERE id_tarea = $id_tarea");
            $rResp = mysqli_fetch_assoc($qResp);
            if ((int) ($rResp['total'] ?? 0) > 0) {
                // Si tiene historial, desactivar en lugar de borrar
                mysqli_query($link, "UPDATE cc_bitacora_tareas SET activo = 0, id_usuario_act = $id_usuario, fecha_act = CURRENT_DATE(), hora_act = CURRENT_TIME() WHERE id_tarea = $id_tarea");
                $title = "Tarea desactivada";
                $body = "La tarea '" . $rowCheck['tarea'] . "' tiene registros históricos, por lo que fue DESACTIVADA para preservar la bitácora.";
            } else {
                mysqli_query($link, "DELETE FROM cc_bitacora_tareas WHERE id_tarea = $id_tarea");
                $title = "Tarea eliminada";
                $body = "La tarea '" . $rowCheck['tarea'] . "' fue eliminada correctamente.";
            }
        }
    }
}

// 4. COPIAR TAREAS ENTRE SUCURSALES
if (isset($_POST['copiar_tareas'])) {
    $origen = (int) $_POST['sucursal_origen'];
    $destino = (int) $_POST['sucursal_destino'];
    $reemplazar = isset($_POST['reemplazar_existentes']) && $_POST['reemplazar_existentes'] == '1';

    if ($origen === $destino) {
        $title = "Aviso";
        $body = "La sucursal origen y destino deben ser diferentes.";
    } else {
        if ($reemplazar) {
            mysqli_query($link, "DELETE FROM cc_bitacora_tareas WHERE id_sucursal = $destino");
        }

        $sqlCopy = "INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, descripcion, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso)
                    SELECT $destino, tipo, tarea, descripcion, orden, activo, requerido, $id_usuario, CURRENT_DATE(), CURRENT_TIME()
                    FROM cc_bitacora_tareas
                    WHERE id_sucursal = $origen";
        if (mysqli_query($link, $sqlCopy)) {
            $totalCopiadas = mysqli_affected_rows($link);
            $title = "Tareas copiadas";
            $body = "Se copiaron exitosamente $totalCopiadas tareas a la sucursal seleccionada.";
            $id_sucursal_sel = $destino;
        } else {
            $title = "Error";
            $body = "No se pudieron copiar las tareas: " . mysqli_error($link);
        }
    }
}

// 5. SINCRONIZAR TAREAS DESDE GCP
if (isset($_POST['sincronizar_gcp'])) {
    $suc_gcp = isset($_POST['sucursal_gcp']) ? (int) $_POST['sucursal_gcp'] : -1;
    $reemplazar_gcp = isset($_POST['reemplazar_gcp']) && $_POST['reemplazar_gcp'] == '1';
    $resSync = cc_sincronizar_tareas_desde_gcp($link, $suc_gcp, $reemplazar_gcp);
    $title = $resSync['success'] ? "Sincronización exitosa" : "Error de sincronización";
    $body = $resSync['message'];
    if ($suc_gcp >= 0) {
        $id_sucursal_sel = $suc_gcp;
    }
}

// Cargar sucursales para selectores
$sucursales = [];
$resSuc = mysqli_query($link, "SELECT id_sucursal, desc_sucursal FROM cc_sucursales ORDER BY id_sucursal ASC");
if ($resSuc) {
    while ($rS = mysqli_fetch_assoc($resSuc)) {
        $sucursales[(int) $rS['id_sucursal']] = $rS['desc_sucursal'];
    }
}

// Consultar tareas para la vista actual
$whereClause = "WHERE 1=1";
if ($id_sucursal_sel >= 0) {
    $whereClause .= " AND t.id_sucursal = $id_sucursal_sel";
}
if ($filtro_tipo !== '') {
    $whereClause .= " AND t.tipo = '$filtro_tipo'";
}

$sqlLista = "SELECT t.*, COALESCE(s.desc_sucursal, 'PLANTILLA BASE (TODAS)') AS nombre_sucursal
             FROM cc_bitacora_tareas t
             LEFT JOIN cc_sucursales s ON s.id_sucursal = t.id_sucursal
             $whereClause
             ORDER BY t.tipo ASC, t.orden ASC, t.id_tarea ASC";
$resLista = mysqli_query($link, $sqlLista);
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="shortcut icon" href="../img/logo_1.png">
    <title>Mantenimiento de Tareas de Bitácora - Carnicería Cano</title>
    <link rel="stylesheet" href="../css/bootstrap.css">
    <link rel="stylesheet" href="../css/bootstrap-icons.css">
    <link rel="stylesheet" href="../css/navbar.css">
    <link rel="stylesheet" href="../css/jquery.dataTables.min.css">
    <script src="../js/jquery-3.5.1.js"></script>
    <script src="../js/jquery.dataTables.min.js"></script>
    <style>
        .badge-apertura {
            background-color: #0d6efd;
            color: #fff;
            font-size: 0.85rem;
        }
        .badge-cierre {
            background-color: #6f42c1;
            color: #fff;
            font-size: 0.85rem;
        }
        .table td, .table th {
            vertical-align: middle;
        }
    </style>
</head>
<body class="bg-light">
    <main>
        <div class="container py-3">
            <?php require_once "../components/nav.php"; ?>

            <div class="card shadow-sm mt-3">
                <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h4 class="mb-1 text-dark fw-bold">
                            <i class="bi bi-card-checklist text-primary me-2"></i>Mantenimiento de Tareas de Bitácora
                        </h4>
                        <p class="text-muted small mb-0">Configure los equipos de apertura y tareas de cierre específicos para cada sucursal.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if (!cc_es_entorno_gcp()): ?>
                            <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#modalSincronizarGcp">
                                <i class="bi bi-cloud-download me-1"></i> Copiar desde GCP
                            </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#modalCopiar">
                            <i class="bi bi-files me-1"></i> Copiar tareas entre sucursales
                        </button>
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalNuevaTarea">
                            <i class="bi bi-plus-circle me-1"></i> Nueva tarea
                        </button>
                    </div>
                </div>

                <div class="card-body">
                    <!-- Filtros -->
                    <form method="GET" class="row g-2 align-items-end mb-4 p-3 bg-light rounded border">
                        <div class="col-md-5">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-shop me-1"></i>Sucursal a gestionar:
                            </label>
                            <select name="id_sucursal_sel" class="form-select fw-semibold" onchange="this.form.submit()">
                                <option value="0" <?php echo ($id_sucursal_sel === 0) ? 'selected' : ''; ?>>
                                    ⭐ PLANTILLA BASE (Por defecto)
                                </option>
                                <?php foreach ($sucursales as $sId => $sNom): ?>
                                    <option value="<?php echo $sId; ?>" <?php echo ($id_sucursal_sel === $sId) ? 'selected' : ''; ?>>
                                        Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-funnel me-1"></i>Tipo de Bitácora:
                            </label>
                            <select name="filtro_tipo" class="form-select" onchange="this.form.submit()">
                                <option value="" <?php echo ($filtro_tipo === '') ? 'selected' : ''; ?>>Todas (Apertura y Cierre)</option>
                                <option value="APERTURA" <?php echo ($filtro_tipo === 'APERTURA') ? 'selected' : ''; ?>>☀️ Apertura (Inicio de día)</option>
                                <option value="CIERRE" <?php echo ($filtro_tipo === 'CIERRE') ? 'selected' : ''; ?>>🌙 Cierre (Fin de día)</option>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex gap-2">
                            <a href="tareas_bitacora.php" class="btn btn-outline-secondary w-100">
                                <i class="bi bi-arrow-clockwise me-1"></i> Limpiar filtros
                            </a>
                        </div>
                    </form>

                    <!-- Tabla de Tareas -->
                    <div class="table-responsive">
                        <table id="tablaTareas" class="table table-hover table-striped align-middle border">
                            <thead class="table-dark">
                                <tr>
                                    <th style="width: 60px;" class="text-center">Orden</th>
                                    <th style="width: 120px;" class="text-center">Tipo</th>
                                    <th>Equipo / Tarea</th>
                                    <th>Descripción / Instrucción</th>
                                    <th style="width: 160px;">Sucursal asignada</th>
                                    <th style="width: 100px;" class="text-center">Obligatorio</th>
                                    <th style="width: 100px;" class="text-center">Estado</th>
                                    <th style="width: 130px;" class="text-center">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($resLista && mysqli_num_rows($resLista) > 0): ?>
                                    <?php while ($t = mysqli_fetch_assoc($resLista)): ?>
                                        <tr>
                                            <td class="text-center fw-bold text-muted"><?php echo (int) $t['orden']; ?></td>
                                            <td class="text-center">
                                                <?php if ($t['tipo'] === 'APERTURA'): ?>
                                                    <span class="badge badge-apertura"><i class="bi bi-sun me-1"></i>Apertura</span>
                                                <?php else: ?>
                                                    <span class="badge badge-cierre"><i class="bi bi-moon me-1"></i>Cierre</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="fw-bold text-dark">
                                                <?php echo htmlspecialchars($t['tarea']); ?>
                                            </td>
                                            <td class="text-muted small">
                                                <?php echo htmlspecialchars($t['descripcion'] ?: '-'); ?>
                                            </td>
                                            <td>
                                                <?php if ((int)$t['id_sucursal'] === 0): ?>
                                                    <span class="badge bg-secondary">Plantilla Base</span>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-dark border">
                                                        Suc. <?php echo (int)$t['id_sucursal']; ?> - <?php echo htmlspecialchars($t['nombre_sucursal']); ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ((int) $t['requerido'] === 1): ?>
                                                    <span class="badge bg-danger">Sí</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">No</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ((int) $t['activo'] === 1): ?>
                                                    <span class="badge bg-success">Activo</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Inactivo</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-outline-primary me-1 btn-editar"
                                                    data-id="<?php echo $t['id_tarea']; ?>"
                                                    data-sucursal="<?php echo $t['id_sucursal']; ?>"
                                                    data-tipo="<?php echo $t['tipo']; ?>"
                                                    data-tarea="<?php echo htmlspecialchars($t['tarea'], ENT_QUOTES); ?>"
                                                    data-descripcion="<?php echo htmlspecialchars($t['descripcion'], ENT_QUOTES); ?>"
                                                    data-orden="<?php echo $t['orden']; ?>"
                                                    data-requerido="<?php echo $t['requerido']; ?>"
                                                    data-activo="<?php echo $t['activo']; ?>"
                                                    title="Editar">
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>
                                                <a href="tareas_bitacora.php?accion=toggle&id_tarea=<?php echo $t['id_tarea']; ?>&id_sucursal_sel=<?php echo $id_sucursal_sel; ?>"
                                                    class="btn btn-sm <?php echo ((int)$t['activo'] === 1) ? 'btn-outline-warning' : 'btn-outline-success'; ?> me-1"
                                                    title="<?php echo ((int)$t['activo'] === 1) ? 'Desactivar' : 'Activar'; ?>">
                                                    <i class="bi <?php echo ((int)$t['activo'] === 1) ? 'bi-pause-circle' : 'bi-play-circle'; ?>"></i>
                                                </a>
                                                <a href="tareas_bitacora.php?accion=eliminar&id_tarea=<?php echo $t['id_tarea']; ?>&id_sucursal_sel=<?php echo $id_sucursal_sel; ?>"
                                                    class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('¿Está seguro de eliminar o desactivar esta tarea?');"
                                                    title="Eliminar">
                                                    <i class="bi bi-trash"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="8" class="text-center text-muted py-4">
                                            <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                                            No hay tareas configuradas para esta sucursal.
                                            <div class="mt-2">
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalCopiar">
                                                    <i class="bi bi-files me-1"></i> Copiar tareas desde otra sucursal o plantilla
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL NUEVA TAREA -->
        <div class="modal fade" id="modalNuevaTarea" tabindex="-1" aria-labelledby="modalNuevaTareaLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="tareas_bitacora.php">
                        <div class="modal-header bg-primary text-white">
                            <h5 class="modal-title" id="modalNuevaTareaLabel"><i class="bi bi-plus-circle me-2"></i>Nueva Tarea de Bitácora</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label fw-bold">Sucursal:</label>
                                <select name="id_sucursal_nueva" class="form-select">
                                    <option value="0" <?php echo ($id_sucursal_sel === 0) ? 'selected' : ''; ?>>Plantilla Base (Por defecto)</option>
                                    <?php foreach ($sucursales as $sId => $sNom): ?>
                                        <option value="<?php echo $sId; ?>" <?php echo ($id_sucursal_sel === $sId) ? 'selected' : ''; ?>>
                                            Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3 form-check">
                                <input type="checkbox" class="form-check-input" id="aplicar_todas" name="aplicar_todas" value="1">
                                <label class="form-check-label text-muted small" for="aplicar_todas">
                                    <strong>Crear también en todas las sucursales existentes</strong>
                                </label>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Tipo de Bitácora:</label>
                                <select name="tipo" class="form-select" required>
                                    <option value="APERTURA" <?php echo ($filtro_tipo === 'APERTURA') ? 'selected' : ''; ?>>☀️ Apertura (Equipo / Maquinaria)</option>
                                    <option value="CIERRE" <?php echo ($filtro_tipo === 'CIERRE') ? 'selected' : ''; ?>>🌙 Cierre (Punto de control / Seguridad)</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Nombre del Equipo / Tarea:</label>
                                <input type="text" name="tarea" class="form-control" placeholder="Ej. CAMARA DE CONGELACION, Sierra desconectada" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Descripción o Instrucciones (Opcional):</label>
                                <input type="text" name="descripcion" class="form-control" placeholder="Ej. Verificar temperatura -18°C, desconectar cable principal">
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label fw-bold">Orden de aparición:</label>
                                    <input type="number" name="orden" class="form-control" value="1" min="0">
                                </div>
                                <div class="col-6 d-flex flex-column justify-content-end">
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" name="requerido" id="req_nuevo" value="1" checked>
                                        <label class="form-check-label" for="req_nuevo">Obligatorio</label>
                                    </div>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="activo" id="act_nuevo" value="1" checked>
                                        <label class="form-check-label" for="act_nuevo">Activo</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <input type="hidden" name="id_sucursal_sel" value="<?php echo $id_sucursal_sel; ?>">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" name="agregar" class="btn btn-primary"><i class="bi bi-save me-1"></i> Guardar Tarea</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- MODAL EDITAR TAREA -->
        <div class="modal fade" id="modalEditarTarea" tabindex="-1" aria-labelledby="modalEditarTareaLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="tareas_bitacora.php">
                        <div class="modal-header bg-dark text-white">
                            <h5 class="modal-title" id="modalEditarTareaLabel"><i class="bi bi-pencil-square me-2"></i>Editar Tarea de Bitácora</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <input type="hidden" name="id_tarea_e" id="id_tarea_e">
                            <div class="mb-3">
                                <label class="form-label fw-bold">Sucursal:</label>
                                <select name="id_sucursal_e" id="id_sucursal_e" class="form-select">
                                    <option value="0">Plantilla Base (Por defecto)</option>
                                    <?php foreach ($sucursales as $sId => $sNom): ?>
                                        <option value="<?php echo $sId; ?>">
                                            Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Tipo de Bitácora:</label>
                                <select name="tipo_e" id="tipo_e" class="form-select" required>
                                    <option value="APERTURA">☀️ Apertura (Equipo / Maquinaria)</option>
                                    <option value="CIERRE">🌙 Cierre (Punto de control / Seguridad)</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Nombre del Equipo / Tarea:</label>
                                <input type="text" name="tarea_e" id="tarea_e" class="form-control" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Descripción o Instrucciones (Opcional):</label>
                                <input type="text" name="descripcion_e" id="descripcion_e" class="form-control">
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label fw-bold">Orden:</label>
                                    <input type="number" name="orden_e" id="orden_e" class="form-control" min="0">
                                </div>
                                <div class="col-6 d-flex flex-column justify-content-end">
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" name="requerido_e" id="requerido_e" value="1">
                                        <label class="form-check-label" for="requerido_e">Obligatorio</label>
                                    </div>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="activo_e" id="activo_e" value="1">
                                        <label class="form-check-label" for="activo_e">Activo</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <input type="hidden" name="id_sucursal_sel" value="<?php echo $id_sucursal_sel; ?>">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" name="editar" class="btn btn-primary"><i class="bi bi-save me-1"></i> Actualizar Tarea</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- MODAL COPIAR TAREAS -->
        <div class="modal fade" id="modalCopiar" tabindex="-1" aria-labelledby="modalCopiarLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="tareas_bitacora.php">
                        <div class="modal-header bg-secondary text-white">
                            <h5 class="modal-title" id="modalCopiarLabel"><i class="bi bi-files me-2"></i>Copiar Tareas entre Sucursales</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-muted small">Copie rápidamente todas las tareas de apertura y cierre desde una sucursal existente o la plantilla hacia otra sucursal para luego personalizarlas.</p>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Copiar desde (Origen):</label>
                                <select name="sucursal_origen" class="form-select" required>
                                    <option value="0">⭐ Plantilla Base (Por defecto)</option>
                                    <?php foreach ($sucursales as $sId => $sNom): ?>
                                        <option value="<?php echo $sId; ?>">
                                            Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold">Hacia (Destino):</label>
                                <select name="sucursal_destino" class="form-select" required>
                                    <?php foreach ($sucursales as $sId => $sNom): ?>
                                        <option value="<?php echo $sId; ?>" <?php echo ($id_sucursal_sel === $sId) ? 'selected' : ''; ?>>
                                            Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" name="reemplazar_existentes" id="reemplazar_existentes" value="1">
                                <label class="form-check-label text-danger fw-semibold small" for="reemplazar_existentes">
                                    Reemplazar tareas existentes en la sucursal destino
                                </label>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <input type="hidden" name="id_sucursal_sel" value="<?php echo $id_sucursal_sel; ?>">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" name="copiar_tareas" class="btn btn-success"><i class="bi bi-check-circle me-1"></i> Copiar Tareas</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- MODAL SINCRONIZAR DESDE GCP -->
        <div class="modal fade" id="modalSincronizarGcp" tabindex="-1" aria-labelledby="modalSincronizarGcpLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" action="tareas_bitacora.php">
                        <div class="modal-header bg-success text-white">
                            <h5 class="modal-title" id="modalSincronizarGcpLabel"><i class="bi bi-cloud-download me-2"></i>Copiar Tareas desde GCP</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-muted small">Descarga las tareas configuradas en el servidor central (GCP) hacia esta sucursal local.</p>
                            <div class="mb-3">
                                <label class="form-label fw-bold">¿Qué sucursal deseas descargar?</label>
                                <select name="sucursal_gcp" class="form-select" required>
                                    <option value="-1">⭐ Todas las sucursales (y plantilla base)</option>
                                    <option value="0" <?php echo ($id_sucursal_sel === 0) ? 'selected' : ''; ?>>Solo Plantilla Base (0)</option>
                                    <?php foreach ($sucursales as $sId => $sNom): ?>
                                        <option value="<?php echo $sId; ?>" <?php echo ($id_sucursal_sel === $sId) ? 'selected' : ''; ?>>
                                            Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" name="reemplazar_gcp" id="reemplazar_gcp" value="1">
                                <label class="form-check-label text-danger fw-semibold small" for="reemplazar_gcp">
                                    Reemplazar las tareas locales existentes con las de GCP
                                </label>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <input type="hidden" name="id_sucursal_sel" value="<?php echo $id_sucursal_sel; ?>">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" name="sincronizar_gcp" class="btn btn-success"><i class="bi bi-cloud-download me-1"></i> Descargar de GCP</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- MODAL NOTIFICACIÓN -->
        <?php if ($title !== ""): ?>
            <div class="modal fade" id="modalFeedback" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header bg-dark text-white">
                            <h5 class="modal-title"><?php echo htmlspecialchars($title); ?></h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-0"><?php echo htmlspecialchars($body); ?></p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Aceptar</button>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#tablaTareas').DataTable({
                "pageLength": 25,
                "language": {
                    "url": "//cdn.datatables.net/plug-ins/1.10.24/i18n/Spanish.json"
                },
                "order": [[ 0, "asc" ]]
            });

            $('.btn-editar').on('click', function() {
                var btn = $(this);
                $('#id_tarea_e').val(btn.data('id'));
                $('#id_sucursal_e').val(btn.data('sucursal'));
                $('#tipo_e').val(btn.data('tipo'));
                $('#tarea_e').val(btn.data('tarea'));
                $('#descripcion_e').val(btn.data('descripcion'));
                $('#orden_e').val(btn.data('orden'));
                $('#requerido_e').prop('checked', parseInt(btn.data('requerido')) === 1);
                $('#activo_e').prop('checked', parseInt(btn.data('activo')) === 1);

                var modal = new bootstrap.Modal(document.getElementById('modalEditarTarea'));
                modal.show();
            });

            <?php if ($title !== ""): ?>
                var modalFeedback = new bootstrap.Modal(document.getElementById('modalFeedback'));
                modalFeedback.show();
            <?php endif; ?>
        });
    </script>
</body>
</html>
