-- Migración para Bitácoras de Inicio (Apertura) y Cierre con mantenimiento de tareas por sucursal

CREATE TABLE IF NOT EXISTS cc_bitacora_tareas (
    id_tarea INT AUTO_INCREMENT PRIMARY KEY,
    id_sucursal INT NOT NULL DEFAULT 0,
    tipo ENUM('APERTURA', 'CIERRE') NOT NULL,
    tarea VARCHAR(255) NOT NULL,
    descripcion VARCHAR(255) NOT NULL DEFAULT '',
    orden INT NOT NULL DEFAULT 0,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    requerido TINYINT(1) NOT NULL DEFAULT 1,
    id_usuario INT NOT NULL DEFAULT 1,
    fecha_ingreso DATE NOT NULL,
    hora_ingreso TIME NOT NULL,
    id_usuario_act INT DEFAULT NULL,
    fecha_act DATE DEFAULT NULL,
    hora_act TIME DEFAULT NULL,
    INDEX idx_bitacora_tareas_suc (id_sucursal, tipo, activo, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cc_bitacora_registros (
    id_registro INT AUTO_INCREMENT PRIMARY KEY,
    id_sucursal INT NOT NULL,
    tipo ENUM('APERTURA', 'CIERRE') NOT NULL,
    fecha DATE NOT NULL,
    hora TIME NOT NULL,
    id_usuario INT NOT NULL,
    nombre_usuario VARCHAR(150) NOT NULL,
    observaciones TEXT DEFAULT NULL,
    id_cierre INT DEFAULT NULL,
    fecha_ingreso DATE NOT NULL,
    hora_ingreso TIME NOT NULL,
    id_usuario_act INT DEFAULT NULL,
    fecha_act DATE DEFAULT NULL,
    hora_act TIME DEFAULT NULL,
    INDEX idx_bitacora_reg_busqueda (id_sucursal, tipo, fecha),
    INDEX idx_bitacora_reg_cierre (id_sucursal, id_cierre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cc_bitacora_respuestas (
    id_respuesta INT AUTO_INCREMENT PRIMARY KEY,
    id_registro INT NOT NULL,
    id_tarea INT NOT NULL,
    tarea_nombre VARCHAR(255) NOT NULL,
    respuesta VARCHAR(50) NOT NULL,
    observaciones VARCHAR(255) DEFAULT NULL,
    INDEX idx_bitacora_resp_reg (id_registro),
    INDEX idx_bitacora_resp_tarea (id_tarea)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Plantilla base de tareas de APERTURA (id_sucursal = 0)
INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso) VALUES
(0, 'APERTURA', 'CAMARA DE CONGELACION', 1, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'CAMARA DE CONSERVACION', 2, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'CONGELADOR DE BAUL', 3, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'MOLINO', 4, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'SIERRA', 5, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'EMPACADORA', 6, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'MARINADORA', 7, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'REBANADORA', 8, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'PUNTO DE VENTA', 9, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'VITRINA', 10, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'BASCULAS SENCILLAS', 11, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'BASCULA ETIQUETADORA', 12, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'BASCULA DE PISO', 13, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'APERTURA', 'LUCES', 14, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME());

-- Plantilla base de tareas de CIERRE (id_sucursal = 0)
INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso) VALUES
(0, 'CIERRE', 'Lugar de trabajo limpio', 1, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Molino desconectado', 2, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Sierra desconectada', 3, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Basculas apagadas', 4, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Punto de Venta apagada', 5, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Licuadora guardada', 6, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Camara encendida', 7, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Congeladora encendida', 8, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Baúl conectado', 9, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Registro tapado', 10, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Coladeras tapadas', 11, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Llave de agua cerrada', 12, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Cortina grande cerrada', 13, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME()),
(0, 'CIERRE', 'Cortina chica cerrada', 14, 1, 1, 1, CURRENT_DATE(), CURRENT_TIME());

-- Inicializar tareas para Sucursal 1 (ECATEPEC) copiadas de la plantilla
INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso)
SELECT 1, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso
FROM cc_bitacora_tareas WHERE id_sucursal = 0;

-- Inicializar tareas para Sucursal 2 (OLIMPICA) copiadas de la plantilla
INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso)
SELECT 2, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso
FROM cc_bitacora_tareas WHERE id_sucursal = 0;

-- Inicializar tareas para Sucursal 3 (MATRIZ) copiadas de la plantilla
INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso)
SELECT 3, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso
FROM cc_bitacora_tareas WHERE id_sucursal = 0;

-- Inicializar tareas para Sucursal 5 (PRUEBAS) copiadas de la plantilla
INSERT INTO cc_bitacora_tareas (id_sucursal, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso)
SELECT 5, tipo, tarea, orden, activo, requerido, id_usuario, fecha_ingreso, hora_ingreso
FROM cc_bitacora_tareas WHERE id_sucursal = 0;
