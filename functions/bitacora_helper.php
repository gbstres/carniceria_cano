<?php
/**
 * Helper para gestión de Bitácoras de Inicio (Apertura) y Cierre
 * Carnicería Cano / Carnicerías "El Cinco"
 */

if (!function_exists('cc_es_entorno_gcp')) {
    /**
     * Determina si la ejecución actual corresponde al servidor central en la nube (GCP)
     * o a una sucursal física local.
     */
    function cc_es_entorno_gcp(): bool {
        if (defined('IS_GCP') && IS_GCP) {
            return true;
        }
        if (getenv('IS_GCP') === '1' || getenv('ENTORNO_GCP') === '1') {
            return true;
        }
        $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
        $host = preg_replace('/:\d+$/', '', $host);
        if ($host === 'carniceriaselcinco.com' || str_ends_with($host, '.carniceriaselcinco.com') || $host === '34.172.184.194') {
            return true;
        }
        return false;
    }
}

if (!function_exists('cc_obtener_tareas_bitacora')) {
    /**
     * Obtiene las tareas activas para una sucursal y tipo (APERTURA o CIERRE).
     * Si la sucursal no tiene tareas configuradas, recurre a la plantilla base (id_sucursal = 0).
     */
    function cc_obtener_tareas_bitacora(mysqli $link, int $id_sucursal, string $tipo): array {
        $tipo = strtoupper(trim($tipo));
        if (!in_array($tipo, ['APERTURA', 'CIERRE'], true)) {
            return [];
        }

        $id_sucursal = (int) $id_sucursal;
        $sql = "SELECT id_tarea, id_sucursal, tipo, tarea, descripcion, orden, activo, requerido
                FROM cc_bitacora_tareas
                WHERE id_sucursal = $id_sucursal AND tipo = '$tipo' AND activo = 1
                ORDER BY orden ASC, id_tarea ASC";
        $res = mysqli_query($link, $sql);
        $tareas = [];
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $tareas[] = $row;
            }
            mysqli_free_result($res);
        }

        // Si la sucursal específica no tiene tareas y no es la plantilla general, recurrir a id_sucursal = 0
        if (empty($tareas) && $id_sucursal > 0) {
            $sql0 = "SELECT id_tarea, id_sucursal, tipo, tarea, descripcion, orden, activo, requerido
                     FROM cc_bitacora_tareas
                     WHERE id_sucursal = 0 AND tipo = '$tipo' AND activo = 1
                     ORDER BY orden ASC, id_tarea ASC";
            $res0 = mysqli_query($link, $sql0);
            if ($res0) {
                while ($row0 = mysqli_fetch_assoc($res0)) {
                    $tareas[] = $row0;
                }
                mysqli_free_result($res0);
            }
        }

        return $tareas;
    }
}

if (!function_exists('cc_obtener_registro_bitacora')) {
    /**
     * Obtiene el registro de bitácora y sus respuestas para una sucursal, tipo y fecha.
     */
    function cc_obtener_registro_bitacora(mysqli $link, int $id_sucursal, string $tipo, ?string $fecha = null): ?array {
        $tipo = strtoupper(trim($tipo));
        $id_sucursal = (int) $id_sucursal;
        $fecha = $fecha ? trim($fecha) : date('Y-m-d');

        $sql = "SELECT id_registro, id_sucursal, tipo, fecha, hora, id_usuario, nombre_usuario, observaciones, id_cierre
                FROM cc_bitacora_registros
                WHERE id_sucursal = $id_sucursal AND tipo = '$tipo' AND fecha = '$fecha'
                ORDER BY id_registro DESC LIMIT 1";
        $res = mysqli_query($link, $sql);
        if (!$res || mysqli_num_rows($res) === 0) {
            return null;
        }

        $registro = mysqli_fetch_assoc($res);
        mysqli_free_result($res);

        $id_registro = (int) $registro['id_registro'];
        $sqlResp = "SELECT id_respuesta, id_tarea, tarea_nombre, respuesta, observaciones
                    FROM cc_bitacora_respuestas
                    WHERE id_registro = $id_registro";
        $resResp = mysqli_query($link, $sqlResp);
        $respuestas = [];
        if ($resResp) {
            while ($r = mysqli_fetch_assoc($resResp)) {
                $respuestas[(int) $r['id_tarea']] = $r;
            }
            mysqli_free_result($resResp);
        }
        $registro['respuestas'] = $respuestas;

        return $registro;
    }
}

if (!function_exists('cc_verificar_bitacora_apertura')) {
    /**
     * Verifica si la bitácora de apertura del día ya fue completada para la sucursal.
     */
    function cc_verificar_bitacora_apertura(mysqli $link, int $id_sucursal, ?string $fecha = null): bool {
        $id_sucursal = (int) $id_sucursal;
        if ($id_sucursal <= 0) {
            return true;
        }

        $tareas = cc_obtener_tareas_bitacora($link, $id_sucursal, 'APERTURA');
        if (empty($tareas)) {
            // Si la sucursal no tiene tareas configuradas, no se bloquea
            return true;
        }

        $registro = cc_obtener_registro_bitacora($link, $id_sucursal, 'APERTURA', $fecha);
        if (!$registro || empty($registro['respuestas'])) {
            return false;
        }

        // Comparar también por nombre normalizado. Esto cubre bitácoras guardadas
        // con IDs de tarea de la plantilla general y tareas copiadas por sucursal.
        $normalizarTarea = static function ($valor): string {
            $valor = strtoupper(trim((string) $valor));
            $valor = preg_replace('/\s+/', ' ', $valor);
            return $valor;
        };

        $nombresRespondidos = [];
        foreach ($registro['respuestas'] as $respuesta) {
            $nombresRespondidos[$normalizarTarea($respuesta['tarea_nombre'] ?? '')] = true;
        }

        // Verificar que todas las tareas requeridas tengan respuesta
        foreach ($tareas as $t) {
            if ((int) $t['requerido'] === 1) {
                $idTarea = (int) $t['id_tarea'];
                if (!isset($registro['respuestas'][$idTarea])) {
                    if (!isset($nombresRespondidos[$normalizarTarea($t['tarea'])])) {
                        return false;
                    }
                }
            }
        }

        return true;
    }
}

if (!function_exists('cc_verificar_bitacora_cierre')) {
    /**
     * Verifica si la bitácora de cierre del día ya fue completada para la sucursal.
     */
    function cc_verificar_bitacora_cierre(mysqli $link, int $id_sucursal, ?string $fecha = null): bool {
        $id_sucursal = (int) $id_sucursal;
        if ($id_sucursal <= 0) {
            return true;
        }

        $tareas = cc_obtener_tareas_bitacora($link, $id_sucursal, 'CIERRE');
        if (empty($tareas)) {
            return true;
        }

        $registro = cc_obtener_registro_bitacora($link, $id_sucursal, 'CIERRE', $fecha);
        if (!$registro || empty($registro['respuestas'])) {
            return false;
        }

        foreach ($tareas as $t) {
            if ((int) $t['requerido'] === 1) {
                $idTarea = (int) $t['id_tarea'];
                if (!isset($registro['respuestas'][$idTarea])) {
                    $encontrado = false;
                    foreach ($registro['respuestas'] as $r) {
                        if (strcasecmp(trim($r['tarea_nombre']), trim($t['tarea'])) === 0) {
                            $encontrado = true;
                            break;
                        }
                    }
                    if (!$encontrado) {
                        return false;
                    }
                }
            }
        }

        return true;
    }
}

if (!function_exists('cc_guardar_bitacora')) {
    /**
     * Guarda o actualiza un registro de bitácora y sus respuestas.
     * $respuestas debe ser un array asociativo [id_tarea => ['respuesta' => 'SI'|'NO'|'CUMPLE'|..., 'observacion' => '...']]
     */
    function cc_guardar_bitacora(
        mysqli $link,
        int $id_sucursal,
        string $tipo,
        string $fecha,
        string $hora,
        int $id_usuario,
        string $nombre_usuario,
        array $respuestas,
        string $observaciones = '',
        ?int $id_cierre = null
    ): array {
        $tipo = strtoupper(trim($tipo));
        if (!in_array($tipo, ['APERTURA', 'CIERRE'], true)) {
            return ['success' => false, 'message' => 'Tipo de bitácora inválido.'];
        }

        $id_sucursal = (int) $id_sucursal;
        $id_usuario = (int) $id_usuario;
        $fecha = trim($fecha);
        $hora = trim($hora);
        $nombre_usuario_clean = mysqli_real_escape_string($link, trim($nombre_usuario));
        $observaciones_clean = mysqli_real_escape_string($link, trim($observaciones));
        $id_cierre_val = $id_cierre !== null ? (int) $id_cierre : "NULL";

        // Obtener tareas activas para validar que no queden pendientes
        $tareasConfiguradas = cc_obtener_tareas_bitacora($link, $id_sucursal, $tipo);
        if (!empty($tareasConfiguradas)) {
            foreach ($tareasConfiguradas as $tarea) {
                if ((int) $tarea['requerido'] === 1) {
                    $idT = (int) $tarea['id_tarea'];
                    if (!isset($respuestas[$idT]) || trim((string)($respuestas[$idT]['respuesta'] ?? '')) === '') {
                        return [
                            'success' => false,
                            'message' => 'Debe responder a todos los puntos requeridos. Falta: ' . $tarea['tarea']
                        ];
                    }
                }
            }
        }

        // Verificar si ya existe un registro para ese día y sucursal
        $sqlExist = "SELECT id_registro FROM cc_bitacora_registros
                     WHERE id_sucursal = $id_sucursal AND tipo = '$tipo' AND fecha = '$fecha'
                     LIMIT 1";
        $resExist = mysqli_query($link, $sqlExist);
        $id_registro = 0;
        $esActualizacion = false;

        if ($resExist && $rowExist = mysqli_fetch_assoc($resExist)) {
            $id_registro = (int) $rowExist['id_registro'];
            $esActualizacion = true;
            $fecha_act = date('Y-m-d');
            $hora_act = date('H:i:s');
            $sqlUpd = "UPDATE cc_bitacora_registros SET
                        hora = '$hora',
                        id_usuario = $id_usuario,
                        nombre_usuario = '$nombre_usuario_clean',
                        observaciones = '$observaciones_clean',
                        id_cierre = " . ($id_cierre !== null ? $id_cierre_val : "id_cierre") . ",
                        id_usuario_act = $id_usuario,
                        fecha_act = '$fecha_act',
                        hora_act = '$hora_act'
                       WHERE id_registro = $id_registro";
            if (!mysqli_query($link, $sqlUpd)) {
                return ['success' => false, 'message' => 'Error al actualizar registro de bitácora: ' . mysqli_error($link)];
            }
            // Borrar respuestas anteriores para reinsertar actualizadas
            mysqli_query($link, "DELETE FROM cc_bitacora_respuestas WHERE id_registro = $id_registro");
        } else {
            $fecha_ingreso = date('Y-m-d');
            $hora_ingreso = date('H:i:s');
            $sqlIns = "INSERT INTO cc_bitacora_registros
                        (id_sucursal, tipo, fecha, hora, id_usuario, nombre_usuario, observaciones, id_cierre, fecha_ingreso, hora_ingreso)
                       VALUES
                        ($id_sucursal, '$tipo', '$fecha', '$hora', $id_usuario, '$nombre_usuario_clean', '$observaciones_clean', $id_cierre_val, '$fecha_ingreso', '$hora_ingreso')";
            if (!mysqli_query($link, $sqlIns)) {
                return ['success' => false, 'message' => 'Error al crear registro de bitácora: ' . mysqli_error($link)];
            }
            $id_registro = (int) mysqli_insert_id($link);
        }

        // Insertar respuestas
        $stmtResp = mysqli_prepare($link, "INSERT INTO cc_bitacora_respuestas
            (id_registro, id_tarea, tarea_nombre, respuesta, observaciones)
            VALUES (?, ?, ?, ?, ?)");

        if ($stmtResp) {
            foreach ($respuestas as $idTarea => $dataResp) {
                $idTareaInt = (int) $idTarea;
                $tareaNombre = trim((string)($dataResp['tarea_nombre'] ?? ''));
                $respVal = trim((string)($dataResp['respuesta'] ?? ''));
                $obsVal = trim((string)($dataResp['observacion'] ?? ''));

                if ($tareaNombre === '') {
                    // Consultar nombre de tarea
                    $qT = mysqli_query($link, "SELECT tarea FROM cc_bitacora_tareas WHERE id_tarea = $idTareaInt LIMIT 1");
                    if ($qT && $rT = mysqli_fetch_assoc($qT)) {
                        $tareaNombre = $rT['tarea'];
                    }
                }

                mysqli_stmt_bind_param($stmtResp, "iisss", $id_registro, $idTareaInt, $tareaNombre, $respVal, $obsVal);
                mysqli_stmt_execute($stmtResp);
            }
            mysqli_stmt_close($stmtResp);
        }

        // Sincronización en cola si la función existe
        if (function_exists('cc_sync_enqueue')) {
            cc_sync_enqueue($link, $id_sucursal, 'bitacora_registro', $esActualizacion ? 'update' : 'insert', [
                'id_registro' => $id_registro
            ], [
                'tabla' => 'cc_bitacora_registros'
            ]);
        }

        return [
            'success' => true,
            'id_registro' => $id_registro,
            'es_actualizacion' => $esActualizacion,
            'message' => 'Bitácora guardada correctamente.'
        ];
    }
}

if (!function_exists('cc_sincronizar_tareas_desde_gcp')) {
    /**
     * Descarga las tareas de bitácora desde GCP hacia la base de datos local.
     * @param int $id_sucursal -1 para todas las sucursales, >= 0 para una específica.
     */
    function cc_sincronizar_tareas_desde_gcp(mysqli $linkLocal, int $id_sucursal = -1, bool $reemplazar = false): array {
        if (!function_exists('cc_get_gcp_link')) {
            require_once __DIR__ . '/sync_pedidos_web.php';
        }
        $linkRemote = cc_get_gcp_link();
        if (!$linkRemote) {
            return [
                'success' => false,
                'message' => 'No se pudo conectar con el servidor central de GCP (tiempo de espera agotado o sin internet).'
            ];
        }

        $where = ($id_sucursal >= 0) ? "WHERE id_sucursal = $id_sucursal" : "";
        $sqlRemote = "SELECT id_tarea, id_sucursal, tipo, tarea, descripcion, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso
                      FROM cc_bitacora_tareas $where ORDER BY id_sucursal ASC, tipo ASC, orden ASC, id_tarea ASC";
        $resRemote = mysqli_query($linkRemote, $sqlRemote);
        if (!$resRemote) {
            return [
                'success' => false,
                'message' => 'Error al consultar tareas en GCP: ' . mysqli_error($linkRemote)
            ];
        }

        $tareasGcp = [];
        while ($row = mysqli_fetch_assoc($resRemote)) {
            $tareasGcp[] = $row;
        }
        mysqli_free_result($resRemote);

        if (empty($tareasGcp)) {
            return [
                'success' => false,
                'message' => 'No se encontraron tareas en GCP para el filtro seleccionado.'
            ];
        }

        if ($reemplazar) {
            $whereDel = ($id_sucursal >= 0) ? "WHERE id_sucursal = $id_sucursal" : "";
            mysqli_query($linkLocal, "DELETE FROM cc_bitacora_tareas $whereDel");
        }

        $insertadas = 0;
        $actualizadas = 0;

        $stmtCheck = mysqli_prepare($linkLocal, "SELECT id_tarea FROM cc_bitacora_tareas WHERE id_sucursal = ? AND tipo = ? AND tarea = ? LIMIT 1");
        $stmtUpd = mysqli_prepare($linkLocal, "UPDATE cc_bitacora_tareas SET descripcion = ?, orden = ?, activo = ?, requerido = ?, fecha_act = CURRENT_DATE(), hora_act = CURRENT_TIME() WHERE id_tarea = ?");
        $stmtIns = mysqli_prepare($linkLocal, "INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, descripcion, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach ($tareasGcp as $t) {
            $suc = (int) $t['id_sucursal'];
            $tipo = (string) $t['tipo'];
            $tarea = (string) $t['tarea'];
            $desc = (string) ($t['descripcion'] ?? '');
            $orden = (int) $t['orden'];
            $activo = (int) $t['activo'];
            $req = (int) $t['requerido'];
            $usr = (int) ($t['id_usuario'] ?? 1);
            $fIng = (string) ($t['fecha_ingreso'] ?: date('Y-m-d'));
            $hIng = (string) ($t['hora_ingreso'] ?: date('H:i:s'));

            $idLocalExistente = 0;
            if (!$reemplazar && $stmtCheck) {
                mysqli_stmt_bind_param($stmtCheck, "iss", $suc, $tipo, $tarea);
                mysqli_stmt_execute($stmtCheck);
                mysqli_stmt_bind_result($stmtCheck, $idLocalExistente);
                mysqli_stmt_fetch($stmtCheck);
                mysqli_stmt_reset($stmtCheck);
            }

            if ($idLocalExistente > 0 && $stmtUpd) {
                mysqli_stmt_bind_param($stmtUpd, "siiii", $desc, $orden, $activo, $req, $idLocalExistente);
                if (mysqli_stmt_execute($stmtUpd)) {
                    $actualizadas++;
                }
            } elseif ($stmtIns) {
                mysqli_stmt_bind_param($stmtIns, "isssiiiiss", $suc, $tipo, $tarea, $desc, $orden, $activo, $req, $usr, $fIng, $hIng);
                if (mysqli_stmt_execute($stmtIns)) {
                    $insertadas++;
                }
            }
        }

        if ($stmtCheck) mysqli_stmt_close($stmtCheck);
        if ($stmtUpd) mysqli_stmt_close($stmtUpd);
        if ($stmtIns) mysqli_stmt_close($stmtIns);

        return [
            'success' => true,
            'message' => "Sincronización desde GCP completada: $insertadas tareas agregadas y $actualizadas actualizadas."
        ];
    }
}
