<link rel="stylesheet" href="../css/bootstrap-icons.css">
<?php
$ccHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
$ccHost = preg_replace('/:\d+$/', '', $ccHost);
$ccEntorno = 'SERVIDOR';
$ccEntornoClase = 'bg-secondary';

if (in_array($ccHost, ['localhost', '127.0.0.1', '::1'], true)) {
    $ccEntorno = 'LOCAL';
    $ccEntornoClase = 'bg-warning text-dark';
} else {
    $ccEntorno = 'SERVIDOR';
    $ccEntornoClase = 'bg-success';
}
?>
<nav class="navbar navbar-expand-lg bg-light rounded" aria-label="Eleventh navbar example">
    <div style="position: fixed; top: 8px; right: 8px; z-index: 9999; padding: 4px 10px; border-radius: 4px; font-size: 12px; font-weight: 700;" class="<?php echo $ccEntornoClase; ?>" title="Entorno actual: <?php echo htmlspecialchars($ccHost, ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo htmlspecialchars($ccEntorno, ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <div class="container-fluid">
<?php $esRepartidor = ((int) ($_SESSION['rol'] ?? 0) === 4); ?>
        <?php $navLogoPath = (file_exists('img/logo_1.jpeg')) ? 'img/logo_1.jpeg' : '../img/logo_1.jpeg'; ?>
        <a class="navbar-brand d-inline-flex align-items-center py-0" href="<?php echo $esRepartidor ? '../repartidor/pedidos.php' : '../main/inicio.php'; ?>">
            <img src="<?php echo $navLogoPath; ?>" alt="Carnicerías &quot;EL Cinco&quot;" height="60" style="height: 60px; max-height: 62px; width: auto;" class="d-inline-block align-text-top rounded">
            <?php echo $esRepartidor ? ' <span class="badge bg-primary text-white ms-1 fs-6"><i class="bi bi-bicycle me-1"></i>Repartidor</span>' : ''; ?>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarsExample09" aria-controls="navbarsExample09" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navbarsExample09">
            <?php if ($esRepartidor): ?>
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item">
                    <a class="nav-link fw-bold" href="../repartidor/pedidos.php"><i class="bi bi-box-seam me-1"></i> Pedidos pendientes</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-bold" href="../repartidor/pedidos.php?tab=historial"><i class="bi bi-clock-history me-1"></i> Historial de pedidos</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link disabled"><i class="bi bi-geo-alt me-1"></i> <?php echo htmlspecialchars($_SESSION["desc_sucursal"] ?? ''); ?></a>
                </li>
            </ul>
            <?php else: ?>
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item">
                    <a class="nav-link active" aria-current="page" href="../main/inicio.php">Inicio</a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" aria-expanded="false">Mantenimientos</a>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item" href="../mantenimientos/productos.php">Productos</a></li>
                        <?php
                        if (tienePermiso('ver')) {
                            echo '
                        <li><a class="dropdown-item" href="../mantenimientos/categorias.php">Categorías</a></li>
                        <li><a class="dropdown-item" href="../mantenimientos/homologacion_categorias.php">Homologación de categorías</a></li>
                        <li><a class="dropdown-item" href="../mantenimientos/sucursales.php">Sucursales</a></li>
                        <li><a class="dropdown-item" href="../mantenimientos/tareas_bitacora.php"><i class="bi bi-card-checklist me-1"></i> Tareas de bitácora</a></li>';
                        }
                        ?>
                        <li><a class="dropdown-item" href="../mantenimientos/clientes.php">Clientes</a></li>
                        <li><a class="dropdown-item" href="../mantenimientos/proveedores.php">Proveedores</a></li>
                        <?php
                        if (tienePermiso('ver')) {
                            echo '                 
                        <li><a class="dropdown-item" href="../mantenimientos/empleados.php">Empleados</a></li>';
                        }
                        ?>
                    </ul>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" aria-expanded="false">Reportes</a>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item" href="../reportes/reporte_dia.php">Venta x día</a></li>
                        <li><a class="dropdown-item" href="../reportes/por_fecha.php">Venta x fecha</a></li>
                        <li><a class="dropdown-item" href="../reportes/compra_por_dia.php">Compra x día</a></li>
                        <li><a class="dropdown-item" href="../reportes/compra_por_fecha.php">Compra x fecha</a></li>
                        <li><a class="dropdown-item" href="../reportes/stock.php">Stock</a></li>
                        <li><a class="dropdown-item" href="../reportes/bitacora_stock.php">Bitácora de stock</a></li>
                        <?php
                        if (tienePermiso('ver')) {
                            echo '
                        <li><a class="dropdown-item" href="../reportes/compras_vs_ventas.php">Compras vs Ventas</a></li>
                        <li><a class="dropdown-item" href="../reportes/estadisticas_ventas.php">Estadísticas de Compras</a></li>
                        <li><a class="dropdown-item" href="../reportes/resumen_sucursales.php">Resumen sucursales</a></li>
                        <li><a class="dropdown-item" href="../reportes/Ventas_categoria.php">Ventas x categoría</a></li>
                        <li><a class="dropdown-item" href="../reportes/transferencias_tarjeta.php">Transferencias y tarjetas</a></li>
                        <li><a class="dropdown-item" href="../reportes/inventario_bitacora.php">Inventario y bitácora</a></li>';
                        } elseif ((int) ($_SESSION['rol'] ?? 0) === 3) {
                            echo '
                        <li><a class="dropdown-item" href="../reportes/inventario_bitacora.php">Inventario y bitácora</a></li>';
                        }
                        ?>
                    </ul>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" aria-expanded="false">Control</a>
                    <ul class="dropdown-menu">
                        <?php
                        if (tienePermiso('ver') || (int) ($_SESSION['rol'] ?? 0) === 3) {
                            echo '
                        <li><a class="dropdown-item" href="../control/compras.php">Compras</a></li>';
                        }
                        ?>
                        <li><a class="dropdown-item" href="../control/gastos.php">Gastos</a></li>
                        <li><a class="dropdown-item" href="../control/entradas.php">Entradas</a></li>
                        <li><a class="dropdown-item" href="../control/produccion.php"><i class="bi bi-gear-wide-connected me-1"></i> Producción / Lotes</a></li>
                        <li><a class="dropdown-item" href="../control/respaldo.php">Respaldo</a></li>
                        <li><a class="dropdown-item" href="../control/inicio_dia.php"><i class="bi bi-sun me-1"></i> Bitácora de inicio</a></li>
                        <li><a class="dropdown-item" href="../control/cierre_dia.php"><i class="bi bi-moon me-1"></i> Cierre de día</a></li>
                        <li><a class="dropdown-item" href="../control/bitacoras.php"><i class="bi bi-journal-check me-1"></i> Historial de bitácoras</a></li>
                        <li><a class="dropdown-item" href="../control/reconstruir_stock.php">Reconstruir Stock</a></li>
                        <li><a class="dropdown-item" href="../control/reconstruir_cierre.php">Reconstruir Cierre</a></li>
                        <?php
                        if (tienePermiso('ver')) {
                            echo '
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="../repartidor/pedidos.php"><i class="bi bi-bicycle me-1"></i> Pedidos y repartos</a></li>';
                        }
                        ?>
                    </ul>
                </li>
                <?php
                $esAdministrador = tienePermiso('ver');
                $esCajero = (int) ($_SESSION['rol'] ?? 0) === 3;
                if ($esAdministrador || $esCajero) {
                    echo ' 
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown" aria-expanded="false">Admin y sistemas</a>
                    <ul class="dropdown-menu">';
                    if ($esAdministrador) {
                        echo '
                        <li><a class="dropdown-item" href="../admin/recetas_produccion.php"><i class="bi bi-journal-text me-1"></i> Recetas de producción</a></li>
                        <li><a class="dropdown-item" href="../admin/derivados.php">Derivados</a></li>
                        <li><a class="dropdown-item" href="../admin/equivalencias_productos.php">Equivalencias productos</a></li>
                        <li><a class="dropdown-item" href="../admin/actualiza_info.php">Actualiza inf. del servidor</a></li>';
                    }
                    echo '
                        <li><a class="dropdown-item" href="../admin/importa_ventas_matriz.php">Importar Ventas</a></li>
                    </ul>
                </li>';
                }
                ?>
                <li class="nav-item">
                    <a class="nav-link disabled"><?php echo $_SESSION["desc_sucursal"]; ?></a>
                </li>
            </ul>
            <?php endif; ?>
            <ul class="navbar-nav mb-2 mb-lg-0 ml-auto">
                <li class="nav-item dropdown" >
                    <a href="#" class="dropdown-toggle nav-link" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-person-circle "></i> <?php echo $_SESSION["nombre"]; ?>
                    </a>
                    <ul class="dropdown-menu">
                        <?php
                        if (tienePermiso('ver')) {
                            echo ' 
                        <li><a href="../login/cambio_sucursal.php" class="dropdown-item"><i class="bi bi-building"></i> Cambiar sucursal</a></li>';
                        }
                        ?>
                        <?php
                        if (tienePermiso('ver')) {
                            echo ' 
                        <li><a href="../usuarios/usuarios.php" class="dropdown-item"><i class="bi bi-gear-fill"></i> Usuarios</a></li>';
                        }
                        ?>
                        <li><a href="../manual_usuario.html" class="dropdown-item" target="_blank" rel="noopener"><i class="bi bi-book"></i> Manual de usuario</a></li>
                        <li>
                            <hr class="dropdown-divider">
                        </li>
                        <li><a href="../index.php" class="dropdown-item"><i class="bi bi-shop"></i> Shop Online</a></li>
                        <li><a href="../login/logout.php" class="dropdown-item"><i class="bi bi-box-arrow-right"></i> Cerrar sesión</a></li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>
<script>
    (function () {
        const actionParams = ['accion', 'aksi', 'action'];
        const url = new URL(window.location.href);
        const hasTransactionAction = actionParams.some((param) => {
            const value = (url.searchParams.get(param) || '').toLowerCase();
            return ['delete', 'eliminar', 'principal'].includes(value);
        });

        if (hasTransactionAction && window.history && window.history.replaceState) {
            actionParams.forEach((param) => url.searchParams.delete(param));
            window.history.replaceState(null, document.title, url.pathname + url.search + url.hash);
        }

        document.addEventListener('submit', function (event) {
            const form = event.target;
            if (!form || (form.method || '').toLowerCase() !== 'post') {
                return;
            }

            if (form.dataset.submitted === 'true') {
                event.preventDefault();
                return false;
            }

            window.setTimeout(function () {
                if (event.defaultPrevented || (form.checkValidity && !form.checkValidity())) {
                    return;
                }

                form.dataset.submitted = 'true';
                form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) {
                    button.disabled = true;
                });
            }, 0);
        });
    }());
</script>
