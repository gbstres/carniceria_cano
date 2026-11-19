<?php
// Initialize the session
session_start();

// Check if the user is logged in, if not then redirect him to login page
if (!isset($_SESSION["loggedin"]) || $_SESSION["loggedin"] !== true) {
    header("location: ../login/login.php");
    exit;
}

require_once "../functions/config.php";
require_once "../functions/bitacora_helper.php";
date_default_timezone_set("America/Mexico_City");

$id_usuario = (int) $_SESSION["id"];
$id_sucursal_sesion = (int) ($_SESSION["id_sucursal"] ?? 1);
$esAdmin = tienePermiso('ver');

// Filtros
$id_sucursal_sel = isset($_GET['id_sucursal']) ? (int) $_GET['id_sucursal'] : ($esAdmin ? 0 : $id_sucursal_sesion);
$tipo_sel = isset($_GET['tipo']) ? strtoupper(trim($_GET['tipo'])) : '';
if (!in_array($tipo_sel, ['APERTURA', 'CIERRE'], true)) {
    $tipo_sel = '';
}

$fecha_fin_default = date('Y-m-d');
$fecha_ini_default = date('Y-m-d', strtotime('-15 days'));
$fecha_ini = isset($_GET['fecha_ini']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['fecha_ini']) ? $_GET['fecha_ini'] : $fecha_ini_default;
$fecha_fin = isset($_GET['fecha_fin']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['fecha_fin']) ? $_GET['fecha_fin'] : $fecha_fin_default;

// Cargar sucursales
$sucursales = [];
$resSuc = mysqli_query($link, "SELECT id_sucursal, desc_sucursal FROM cc_sucursales WHERE activo = 1 ORDER BY id_sucursal ASC");
if ($resSuc) {
    while ($r = mysqli_fetch_assoc($resSuc)) {
        $sucursales[(int) $r['id_sucursal']] = $r['desc_sucursal'];
    }
}

// Construir consulta con filtros
$where = "WHERE r.fecha BETWEEN '$fecha_ini' AND '$fecha_fin'";
if ($id_sucursal_sel > 0) {
    $where .= " AND r.id_sucursal = $id_sucursal_sel";
}
if ($tipo_sel !== '') {
    $where .= " AND r.tipo = '$tipo_sel'";
}

$sql = "SELECT r.*, s.desc_sucursal,
               (SELECT COUNT(*) FROM cc_bitacora_respuestas br WHERE br.id_registro = r.id_registro AND br.respuesta IN ('NO', 'NO CUMPLE')) AS fallas,
               (SELECT COUNT(*) FROM cc_bitacora_respuestas br WHERE br.id_registro = r.id_registro) AS total_items
        FROM cc_bitacora_registros r
        LEFT JOIN cc_sucursales s ON s.id_sucursal = r.id_sucursal
        $where
        ORDER BY r.fecha DESC, r.hora DESC";
$resRegistros = mysqli_query($link, $sql);
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="shortcut icon" href="../img/logo_1.png">
    <title>Historial de Bitácoras - Carnicería Cano</title>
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

            <div class="card shadow-sm mt-3 border-0">
                <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h4 class="mb-1 text-dark fw-bold">
                            <i class="bi bi-journal-check text-primary me-2"></i>Historial de Bitácoras de Inicio y Cierre
                        </h4>
                        <p class="text-muted small mb-0">Consulte las inspecciones de apertura y medidas de cierre registradas por sucursal y fecha.</p>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="inicio_dia.php" class="btn btn-outline-primary">
                            <i class="bi bi-sun me-1"></i> Ir a Bitácora de Inicio
                        </a>
                        <a href="cierre_dia.php" class="btn btn-outline-dark">
                            <i class="bi bi-moon me-1"></i> Ir a Cierre de Día
                        </a>
                    </div>
                </div>

                <div class="card-body">
                    <!-- Filtros -->
                    <form method="GET" class="row g-2 align-items-end mb-4 p-3 bg-light rounded border">
                        <div class="col-md-3">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-shop me-1"></i>Sucursal:
                            </label>
                            <select name="id_sucursal" class="form-select" onchange="this.form.submit()">
                                <?php if ($esAdmin): ?>
                                    <option value="0" <?php echo ($id_sucursal_sel === 0) ? 'selected' : ''; ?>>⭐ Todas las sucursales</option>
                                <?php endif; ?>
                                <?php foreach ($sucursales as $sId => $sNom): ?>
                                    <option value="<?php echo $sId; ?>" <?php echo ($id_sucursal_sel === $sId) ? 'selected' : ''; ?>>
                                        Sucursal <?php echo $sId; ?> - <?php echo htmlspecialchars($sNom); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-funnel me-1"></i>Tipo:
                            </label>
                            <select name="tipo" class="form-select" onchange="this.form.submit()">
                                <option value="" <?php echo ($tipo_sel === '') ? 'selected' : ''; ?>>Todos</option>
                                <option value="APERTURA" <?php echo ($tipo_sel === 'APERTURA') ? 'selected' : ''; ?>>☀️ Apertura</option>
                                <option value="CIERRE" <?php echo ($tipo_sel === 'CIERRE') ? 'selected' : ''; ?>>🌙 Cierre</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-calendar-event me-1"></i>Fecha Inicio:
                            </label>
                            <input type="date" name="fecha_ini" class="form-control" value="<?php echo $fecha_ini; ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-bold small text-secondary mb-1">
                                <i class="bi bi-calendar-event me-1"></i>Fecha Fin:
                            </label>
                            <input type="date" name="fecha_fin" class="form-control" value="<?php echo $fecha_fin; ?>">
                        </div>
                        <div class="col-md-1">
                            <button type="submit" class="btn btn-primary w-100" title="Buscar">
                                <i class="bi bi-search"></i>
                            </button>
                        </div>
                    </form>

                    <!-- Tabla de Resultados -->
                    <div class="table-responsive">
                        <table id="tablaBitacoras" class="table table-hover table-striped align-middle border">
                            <thead class="table-dark">
                                <tr>
                                    <th>Fecha</th>
                                    <th>Hora</th>
                                    <th>Sucursal</th>
                                    <th class="text-center">Tipo</th>
                                    <th>Responsable</th>
                                    <th class="text-center">Resultado</th>
                                    <th>Observaciones</th>
                                    <th class="text-center">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($resRegistros && mysqli_num_rows($resRegistros) > 0): ?>
                                    <?php while ($r = mysqli_fetch_assoc($resRegistros)): ?>
                                        <tr>
                                            <td class="fw-bold"><?php echo htmlspecialchars($r['fecha']); ?></td>
                                            <td class="text-muted small"><?php echo htmlspecialchars($r['hora']); ?></td>
                                            <td>
                                                <span class="badge bg-light text-dark border">
                                                    Suc. <?php echo (int) $r['id_sucursal']; ?> - <?php echo htmlspecialchars($r['desc_sucursal'] ?? ''); ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <?php if ($r['tipo'] === 'APERTURA'): ?>
                                                    <span class="badge badge-apertura"><i class="bi bi-sun me-1"></i>Apertura</span>
                                                <?php else: ?>
                                                    <span class="badge badge-cierre"><i class="bi bi-moon me-1"></i>Cierre</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <i class="bi bi-person me-1 text-secondary"></i><?php echo htmlspecialchars($r['nombre_usuario']); ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ((int) $r['fallas'] > 0): ?>
                                                    <span class="badge bg-danger">
                                                        <i class="bi bi-exclamation-triangle-fill me-1"></i><?php echo (int)$r['fallas']; ?> con falla
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-success">
                                                        <i class="bi bi-check-circle-fill me-1"></i><?php echo (int)$r['total_items']; ?>/<?php echo (int)$r['total_items']; ?> OK
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-muted" style="max-width: 250px;">
                                                <?php echo htmlspecialchars($r['observaciones'] ?: '-'); ?>
                                            </td>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-outline-primary btn-ver-detalle"
                                                    data-id="<?php echo $r['id_registro']; ?>" title="Ver reporte completo">
                                                    <i class="bi bi-eye me-1"></i> Detalle
                                                </button>
                                                <?php if ($r['tipo'] === 'APERTURA'): ?>
                                                    <a href="inicio_dia.php?id_sucursal=<?php echo $r['id_sucursal']; ?>&fecha=<?php echo $r['fecha']; ?>"
                                                        class="btn btn-sm btn-outline-secondary" title="Editar apertura">
                                                        <i class="bi bi-pencil"></i>
                                                    </a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL DETALLE DE BITÁCORA -->
        <div class="modal fade" id="modalDetalleBitacora" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title" id="modalDetalleTitulo">
                            <i class="bi bi-card-checklist me-2"></i>Detalle de Bitácora
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4" id="modalDetalleContenido">
                        <div class="text-center py-4">
                            <div class="spinner-border text-primary" role="status">
                                <span class="visually-hidden">Cargando...</span>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#tablaBitacoras').DataTable({
                "pageLength": 25,
                "language": {
                    "url": "//cdn.datatables.net/plug-ins/1.10.24/i18n/Spanish.json"
                },
                "order": [[ 0, "desc" ], [ 1, "desc" ]]
            });

            $('.btn-ver-detalle').on('click', function() {
                var id = $(this).data('id');
                var modal = new bootstrap.Modal(document.getElementById('modalDetalleBitacora'));
                modal.show();

                $('#modalDetalleContenido').html('<div class="text-center py-4"><div class="spinner-border text-primary"></div></div>');

                $.getJSON('api_bitacora_detalle.php?id=' + id, function(data) {
                    if (!data.success) {
                        $('#modalDetalleContenido').html('<div class="alert alert-danger">' + data.message + '</div>');
                        return;
                    }

                    var reg = data.registro;
                    var badgeTipo = reg.tipo === 'APERTURA'
                        ? '<span class="badge bg-primary fs-6">☀️ Apertura</span>'
                        : '<span class="badge bg-purple text-white fs-6" style="background:#6f42c1;">🌙 Cierre</span>';

                    var html = `
                        <div class="d-flex justify-content-between align-items-center pb-3 mb-3 border-bottom">
                            <div>
                                <h5 class="fw-bold mb-1">Sucursal: ${reg.desc_sucursal || ('ID ' + reg.id_sucursal)}</h5>
                                <div class="text-muted small">
                                    <i class="bi bi-calendar3 me-1"></i>Fecha: <strong>${reg.fecha}</strong> | 
                                    <i class="bi bi-clock me-1"></i>Hora: <strong>${reg.hora}</strong>
                                </div>
                            </div>
                            <div class="text-end">
                                ${badgeTipo}
                                <div class="small text-muted mt-1">Responsable: <strong>${reg.nombre_usuario}</strong></div>
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <div class="p-2 bg-success bg-opacity-10 rounded border border-success text-center">
                                    <span class="text-success fw-bold fs-5">${data.total_si}</span>
                                    <div class="small text-success">Puntos OK / Funcionando</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-2 ${data.total_no > 0 ? 'bg-danger bg-opacity-10 border-danger text-danger' : 'bg-light text-muted'} rounded border text-center">
                                    <span class="fw-bold fs-5">${data.total_no}</span>
                                    <div class="small">Puntos con Falla / No Cumple</div>
                                </div>
                            </div>
                        </div>

                        <h6 class="fw-bold text-dark mb-2"><i class="bi bi-list-check me-1"></i>Items Inspeccionados:</h6>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm table-bordered align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Equipo / Tarea</th>
                                        <th style="width: 110px;" class="text-center">Respuesta</th>
                                        <th>Observaciones</th>
                                    </tr>
                                </thead>
                                <tbody>
                    `;

                    data.respuestas.forEach(function(item, idx) {
                        var esOk = (item.respuesta === 'SI' || item.respuesta === 'CUMPLE');
                        var badgeResp = esOk
                            ? '<span class="badge bg-success"><i class="bi bi-check-lg me-1"></i>SÍ</span>'
                            : '<span class="badge bg-danger"><i class="bi bi-x-lg me-1"></i>NO</span>';

                        html += `
                            <tr class="${!esOk ? 'table-danger' : ''}">
                                <td class="text-muted text-center" style="width:40px;">${idx + 1}</td>
                                <td class="fw-semibold">${item.tarea_nombre}</td>
                                <td class="text-center">${badgeResp}</td>
                                <td class="small text-muted">${item.observaciones || '-'}</td>
                            </tr>
                        `;
                    });

                    html += `
                                </tbody>
                            </table>
                        </div>

                        <div class="p-3 bg-light rounded border">
                            <strong class="d-block text-dark small mb-1"><i class="bi bi-chat-left-text me-1"></i>Observaciones Generales:</strong>
                            <p class="mb-0 text-muted small">${reg.observaciones || 'Sin observaciones registradas.'}</p>
                        </div>
                    `;

                    $('#modalDetalleContenido').html(html);
                }).fail(function() {
                    $('#modalDetalleContenido').html('<div class="alert alert-danger">Error al cargar los detalles de la bitácora.</div>');
                });
            });
        });
    </script>
</body>
</html>
