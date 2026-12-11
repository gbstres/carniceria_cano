<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/functions/config.php';

if (!defined('STOREFRONT_SUCURSAL_ID')) {
    define('STOREFRONT_SUCURSAL_ID', 9);
}

if (!defined('GOOGLE_MAPS_API_KEY')) {
    define('GOOGLE_MAPS_API_KEY', '');
}
if (!defined('STOREFRONT_MIN_DELIVERY_AMOUNT')) {
    define('STOREFRONT_MIN_DELIVERY_AMOUNT', 200.00);
}
if (!defined('STOREFRONT_DELIVERY_BASE_COST')) {
    define('STOREFRONT_DELIVERY_BASE_COST', 25.00);
}
if (!defined('STOREFRONT_DELIVERY_BASE_KM')) {
    define('STOREFRONT_DELIVERY_BASE_KM', 1.5);
}
if (!defined('STOREFRONT_DELIVERY_STEP_KM')) {
    define('STOREFRONT_DELIVERY_STEP_KM', 0.5);
}
if (!defined('STOREFRONT_DELIVERY_STEP_COST')) {
    define('STOREFRONT_DELIVERY_STEP_COST', 5.00);
}
if (!defined('STOREFRONT_DELIVERY_MAX_KM')) {
    define('STOREFRONT_DELIVERY_MAX_KM', 30.0);
}
if (!defined('STOREFRONT_DELIVERY_COST')) {
    define('STOREFRONT_DELIVERY_COST', STOREFRONT_DELIVERY_BASE_COST);
}
if (!defined('EVOLUTION_API_URL')) {
    define('EVOLUTION_API_URL', '');
}
if (!defined('EVOLUTION_API_KEY')) {
    define('EVOLUTION_API_KEY', '');
}
if (!defined('EVOLUTION_INSTANCE_NAME')) {
    define('EVOLUTION_INSTANCE_NAME', '');
}

if (!isset($_SESSION['store_cart']) || !is_array($_SESSION['store_cart'])) {
    $_SESSION['store_cart'] = [];
}

if (empty($_SESSION['csrf_token'])) {
    if (function_exists('random_bytes')) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    } else {
        $_SESSION['csrf_token'] = md5(uniqid((string)mt_rand(), true));
    }
}

function storefront_get_default_branch(?mysqli $link = null): array
{
    if (!$link instanceof mysqli) {
        return [];
    }
    $res = mysqli_query($link, "SELECT * FROM cc_sucursales WHERE es_default = 1 AND activo = 1 LIMIT 1");
    if ($res && $row = mysqli_fetch_assoc($res)) {
        return $row;
    }
    $res2 = mysqli_query($link, "SELECT * FROM cc_sucursales WHERE activo = 1 ORDER BY id_sucursal ASC LIMIT 1");
    if ($res2 && $row2 = mysqli_fetch_assoc($res2)) {
        return $row2;
    }
    return [];
}

$feedback = ['type' => '', 'message' => ''];
$orderSuccess = null;
$defaultBranchRow = (isset($link) && $link instanceof mysqli) ? storefront_get_default_branch($link) : [];
$defaultBranchId = !empty($defaultBranchRow['id_sucursal']) ? (string)$defaultBranchRow['id_sucursal'] : '1';

$formData = [
    'cliente_nombre' => '',
    'cliente_telefono' => '',
    'cliente_email' => '',
    'id_sucursal' => $defaultBranchId,
    'tipo_entrega' => 'recoger',
    'direccion_entrega' => '',
    'referencias_ubicacion' => '',
    'latitud' => '',
    'longitud' => '',
    'distancia_km' => '0',
    'metodo_pago' => 'efectivo',
    'monto_pago_efectivo' => '',
    'notas' => '',
];

function storefront_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function storefront_money($value)
{
    return '$' . number_format((float) $value, 2);
}

function storefront_stock_label($stock)
{
    $stock = (float) $stock;
    if ($stock >= 20) {
        return 'Disponible hoy';
    }
    if ($stock > 0) {
        return 'Pocas piezas';
    }
    return '';
}

function storefront_normalize_quantity($value)
{
    $quantity = (float) str_replace(',', '.', (string) $value);
    if ($quantity < 0.25) {
        return 0.25;
    }
    return round($quantity, 2);
}

function storefront_default_product_image()
{
    return 'img/logo_1.jpeg';
}

function storefront_table_exists(mysqli $link, $tableName)
{
    static $tableCache = [];

    if (isset($tableCache[$tableName])) {
        return $tableCache[$tableName];
    }

    $escapedTable = mysqli_real_escape_string($link, $tableName);
    $result = mysqli_query($link, "SHOW TABLES LIKE '" . $escapedTable . "'");
    $tableCache[$tableName] = $result && mysqli_num_rows($result) > 0;

    if ($result instanceof mysqli_result) {
        mysqli_free_result($result);
    }

    return $tableCache[$tableName];
}

function storefront_attach_product_images(mysqli $link, array $products)
{
    if (empty($products)) {
        return $products;
    }

    foreach ($products as &$product) {
        $product['image_small'] = storefront_default_product_image();
        $product['image_large'] = storefront_default_product_image();
        $product['image_alt'] = $product['descripcion'];
        $product['is_fallback_logo'] = true;
    }
    unset($product);

    if (!storefront_table_exists($link, 'cc_productos_fotos')) {
        return $products;
    }

    $codes = array_keys($products);
    $quotedCodes = [];
    foreach ($codes as $code) {
        $quotedCodes[] = "'" . mysqli_real_escape_string($link, $code) . "'";
    }

    if (empty($quotedCodes)) {
        return $products;
    }

    $sql = "
        SELECT codigo, ruta_small, ruta_large, alt_text
        FROM cc_productos_fotos
        WHERE (id_sucursal = " . STOREFRONT_SUCURSAL_ID . " OR id_sucursal = 1)
            AND codigo IN (" . implode(', ', $quotedCodes) . ")
            AND activo = 1
        ORDER BY codigo ASC, (id_sucursal = " . STOREFRONT_SUCURSAL_ID . ") DESC, es_principal DESC, orden ASC, id_foto ASC
    ";

    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $code = $row['codigo'];
            if (!isset($products[$code])) {
                continue;
            }
            if ($products[$code]['image_small'] !== storefront_default_product_image()) {
                continue;
            }

            $products[$code]['image_small'] = trim((string) $row['ruta_small']) !== '' ? trim((string) $row['ruta_small']) : storefront_default_product_image();
            $products[$code]['image_large'] = trim((string) $row['ruta_large']) !== '' ? trim((string) $row['ruta_large']) : $products[$code]['image_small'];
            $products[$code]['image_alt'] = trim((string) $row['alt_text']) !== '' ? trim((string) $row['alt_text']) : $products[$code]['descripcion'];
            $products[$code]['is_fallback_logo'] = (strpos($products[$code]['image_small'], 'logo_1') !== false);
        }
        mysqli_free_result($result);
    }

    return $products;
}

function storefront_fetch_product_gallery(mysqli $link, $productCode)
{
    if (!storefront_table_exists($link, 'cc_productos_fotos')) {
        return [];
    }

    $gallery = [];
    $productCode = mysqli_real_escape_string($link, $productCode);

    $sql = "
        SELECT ruta_small, ruta_large, alt_text, es_principal
        FROM cc_productos_fotos
        WHERE (id_sucursal = " . STOREFRONT_SUCURSAL_ID . " OR id_sucursal = 1)
            AND codigo = '" . $productCode . "'
            AND activo = 1
        ORDER BY (id_sucursal = " . STOREFRONT_SUCURSAL_ID . ") DESC, es_principal DESC, orden ASC, id_foto ASC
    ";

    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $gallery[] = [
                'small' => trim((string) $row['ruta_small']) !== '' ? trim((string) $row['ruta_small']) : storefront_default_product_image(),
                'large' => trim((string) $row['ruta_large']) !== '' ? trim((string) $row['ruta_large']) : storefront_default_product_image(),
                'alt' => trim((string) $row['alt_text']) !== '' ? trim((string) $row['alt_text']) : 'Foto de producto',
                'is_primary' => (int) $row['es_principal'] === 1,
            ];
        }
        mysqli_free_result($result);
    }

    return $gallery;
}

function storefront_product_url($productCode)
{
    return 'producto.php?codigo=' . urlencode((string) $productCode);
}

function storefront_calculate_distance($lat1, $lon1, $lat2, $lon2)
{
    $earthRadius = 6371;
    $dLat = deg2rad((float)$lat2 - (float)$lat1);
    $dLon = deg2rad((float)$lon2 - (float)$lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad((float)$lat1)) * cos(deg2rad((float)$lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return round($earthRadius * $c, 2);
}

function storefront_ensure_order_tables(mysqli $link)
{
    $createWebClientes = "CREATE TABLE IF NOT EXISTS cc_web_clientes (
        id_cliente_web INT NOT NULL AUTO_INCREMENT,
        nombre VARCHAR(150) NOT NULL,
        telefono VARCHAR(40) NOT NULL,
        email VARCHAR(120) NOT NULL DEFAULT '',
        verificado INT NOT NULL DEFAULT 0,
        fecha_registro DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id_cliente_web),
        UNIQUE KEY idx_telefono (telefono)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $createWebDirecciones = "CREATE TABLE IF NOT EXISTS cc_web_direcciones (
        id_direccion INT NOT NULL AUTO_INCREMENT,
        id_cliente_web INT NOT NULL,
        alias VARCHAR(50) NOT NULL DEFAULT 'Principal',
        direccion_completa VARCHAR(255) NOT NULL,
        referencias_ubicacion TEXT NULL,
        latitud DECIMAL(10,8) NULL,
        longitud DECIMAL(11,8) NULL,
        distancia_km DECIMAL(5,2) NULL,
        fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id_direccion),
        KEY idx_cliente_web (id_cliente_web),
        CONSTRAINT fk_web_dir_cliente FOREIGN KEY (id_cliente_web)
            REFERENCES cc_web_clientes(id_cliente_web)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $createOrders = "CREATE TABLE IF NOT EXISTS cc_pedidos_web (
        id_pedido INT NOT NULL AUTO_INCREMENT,
        id_cliente_web INT NULL,
        id_direccion INT NULL,
        id_sucursal INT NOT NULL DEFAULT 1,
        cliente_nombre VARCHAR(150) NOT NULL,
        cliente_telefono VARCHAR(40) NOT NULL,
        cliente_email VARCHAR(120) NOT NULL DEFAULT '',
        tipo_entrega VARCHAR(20) NOT NULL DEFAULT 'recoger',
        direccion_entrega VARCHAR(255) NOT NULL DEFAULT '',
        referencias_ubicacion TEXT NULL,
        latitud DECIMAL(10,8) NULL,
        longitud DECIMAL(11,8) NULL,
        distancia_km DECIMAL(5,2) NULL,
        metodo_pago VARCHAR(30) NOT NULL DEFAULT 'efectivo',
        monto_pago_efectivo VARCHAR(50) NULL,
        notas TEXT NULL,
        subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        estatus VARCHAR(30) NOT NULL DEFAULT 'nuevo',
        fecha_ingreso DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id_pedido)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $createOrderItems = "CREATE TABLE IF NOT EXISTS cc_det_pedidos_web (
        id_detalle INT NOT NULL AUTO_INCREMENT,
        id_pedido INT NOT NULL,
        codigo VARCHAR(40) NOT NULL,
        descripcion VARCHAR(180) NOT NULL,
        precio_unitario DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        cantidad DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        comentario TEXT NULL,
        PRIMARY KEY (id_detalle),
        KEY idx_pedido (id_pedido),
        CONSTRAINT fk_det_pedido_web FOREIGN KEY (id_pedido)
            REFERENCES cc_pedidos_web(id_pedido)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    mysqli_set_charset($link, 'utf8mb4');

    if (!mysqli_query($link, $createWebClientes)) {
        return mysqli_error($link);
    }
    if (!mysqli_query($link, $createWebDirecciones)) {
        return mysqli_error($link);
    }
    if (!mysqli_query($link, $createOrders)) {
        return mysqli_error($link);
    }
    if (!mysqli_query($link, $createOrderItems)) {
        return mysqli_error($link);
    }

    // Asegurar codificación utf8mb4 en las columnas de las tablas para emojis
    @mysqli_query($link, "ALTER TABLE cc_pedidos_web CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    @mysqli_query($link, "ALTER TABLE cc_det_pedidos_web CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    @mysqli_query($link, "ALTER TABLE cc_web_clientes CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    @mysqli_query($link, "ALTER TABLE cc_web_direcciones CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $columnsNeeded = [
        'id_cliente_web' => "ALTER TABLE cc_pedidos_web ADD COLUMN id_cliente_web INT NULL",
        'id_direccion' => "ALTER TABLE cc_pedidos_web ADD COLUMN id_direccion INT NULL",
        'id_sucursal' => "ALTER TABLE cc_pedidos_web ADD COLUMN id_sucursal INT NOT NULL DEFAULT 1",
        'referencias_ubicacion' => "ALTER TABLE cc_pedidos_web ADD COLUMN referencias_ubicacion TEXT NULL",
        'latitud' => "ALTER TABLE cc_pedidos_web ADD COLUMN latitud DECIMAL(10,8) NULL",
        'longitud' => "ALTER TABLE cc_pedidos_web ADD COLUMN longitud DECIMAL(11,8) NULL",
        'distancia_km' => "ALTER TABLE cc_pedidos_web ADD COLUMN distancia_km DECIMAL(5,2) NULL",
        'pagado' => "ALTER TABLE cc_pedidos_web ADD COLUMN pagado TINYINT(1) NOT NULL DEFAULT 0 AFTER metodo_pago",
        'importe_enviado' => "ALTER TABLE cc_pedidos_web ADD COLUMN importe_enviado TINYINT(1) NOT NULL DEFAULT 0 AFTER pagado",
        'monto_pago_efectivo' => "ALTER TABLE cc_pedidos_web ADD COLUMN monto_pago_efectivo VARCHAR(50) NULL",
        'costo_envio' => "ALTER TABLE cc_pedidos_web ADD COLUMN costo_envio DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'id_venta' => "ALTER TABLE cc_pedidos_web ADD COLUMN id_venta INT NULL",
        'id_repartidor' => "ALTER TABLE cc_pedidos_web ADD COLUMN id_repartidor INT NULL",
        'fecha_entrega' => "ALTER TABLE cc_pedidos_web ADD COLUMN fecha_entrega DATETIME NULL",
    ];

    foreach ($columnsNeeded as $col => $alterSql) {
        $check = mysqli_query($link, "SHOW COLUMNS FROM cc_pedidos_web LIKE '$col'");
        if ($check && mysqli_num_rows($check) === 0) {
            mysqli_query($link, $alterSql);
        }
    }

    $checkItemCol = mysqli_query($link, "SHOW COLUMNS FROM cc_det_pedidos_web LIKE 'comentario'");
    if ($checkItemCol && mysqli_num_rows($checkItemCol) === 0) {
        mysqli_query($link, "ALTER TABLE cc_det_pedidos_web ADD COLUMN comentario TEXT NULL");
    }

    return true;
}

function storefront_fetch_products(mysqli $link)
{
    $products = [];
    $sql = "
        SELECT
            p.codigo,
            p.descripcion,
            COALESCE(precios_sucursales.precio_maximo, p.precio_venta) AS precio_venta,
            p.almacen,
            COALESCE(c.desc_categoria, 'Especialidad de la casa') AS categoria
        FROM cc_productos p
        LEFT JOIN (
            SELECT codigo, MAX(precio_venta) AS precio_maximo
            FROM cc_productos
            WHERE id_sucursal IN (1, 2)
              AND activo = 1
              AND mayoreo = 0
            GROUP BY codigo
        ) precios_sucursales ON precios_sucursales.codigo = p.codigo
        LEFT JOIN cc_categorias c
            ON c.id_sucursal = p.id_sucursal
            AND c.id_categoria = p.id_categoria
        WHERE p.id_sucursal = " . STOREFRONT_SUCURSAL_ID . "
            AND p.activo = 1
            AND p.mayoreo = 0
            AND (c.activo = 1 OR c.id_categoria IS NULL)
            AND (c.id_categoria IS NULL OR c.publicar_web = 1)
        ORDER BY categoria ASC, p.descripcion ASC
    ";

    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $row['precio_venta'] = (float) $row['precio_venta'];
            $row['almacen'] = (float) $row['almacen'];
            $products[$row['codigo']] = $row;
        }
    }

    if (!empty($products)) {
        return storefront_attach_product_images($link, $products);
    }

    return storefront_attach_product_images($link, [
        '101' => ['codigo' => '101', 'descripcion' => 'Arrachera marinada', 'precio_venta' => 239.00, 'almacen' => 18.5, 'categoria' => 'Cortes premium'],
        '102' => ['codigo' => '102', 'descripcion' => 'Rib eye selecto', 'precio_venta' => 289.00, 'almacen' => 12.0, 'categoria' => 'Cortes premium'],
        '103' => ['codigo' => '103', 'descripcion' => 'Milanesa de res', 'precio_venta' => 174.00, 'almacen' => 26.0, 'categoria' => 'Res'],
        '104' => ['codigo' => '104', 'descripcion' => 'Costilla cargada', 'precio_venta' => 169.00, 'almacen' => 22.0, 'categoria' => 'Parrilla'],
        '105' => ['codigo' => '105', 'descripcion' => 'Chuleta de cerdo', 'precio_venta' => 142.00, 'almacen' => 14.0, 'categoria' => 'Cerdo'],
        '106' => ['codigo' => '106', 'descripcion' => 'Pechuga de pollo', 'precio_venta' => 119.00, 'almacen' => 31.0, 'categoria' => 'Pollo'],
    ]);
}

function storefront_fetch_top_selling_products(mysqli $link, int $limit = 8): array
{
    $cacheKey = 'cano_top_products_cache';
    $cacheTimeKey = 'cano_top_products_time';
    if (
        !empty($_SESSION[$cacheKey]) &&
        !empty($_SESSION[$cacheTimeKey]) &&
        (time() - (int) $_SESSION[$cacheTimeKey] < 1800)
    ) {
        return $_SESSION[$cacheKey];
    }

    $limit = max(1, min(20, (int) $limit));
    $sucursalId = defined('STOREFRONT_SUCURSAL_ID') ? (int) STOREFRONT_SUCURSAL_ID : 9;

    // Consultar solo las ventas de los últimos 30 días de actividad para no saturar el servidor
    $sql = "
        SELECT 
            p.codigo,
            p.descripcion,
            COUNT(v.id_venta) as total_ventas
        FROM cc_ventas v
        JOIN cc_productos p ON p.codigo = v.codigo AND p.id_sucursal = $sucursalId
        WHERE v.fecha_ingreso >= DATE_SUB(COALESCE((SELECT MAX(fecha_ingreso) FROM cc_ventas), CURDATE()), INTERVAL 30 DAY)
          AND v.estatus <> 2
          AND p.activo = 1
        GROUP BY p.codigo, p.descripcion
        ORDER BY total_ventas DESC
        LIMIT $limit
    ";

    $topProducts = [];
    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $rawDesc = trim((string) $row['descripcion']);
            // Limpieza y formato amigable
            $titleDesc = mb_convert_case(mb_strtolower($rawDesc), MB_CASE_TITLE, "UTF-8");
            $titleDesc = preg_replace_callback('/\b(De|Con|Sin|En|Para|La|El)\b/u', function ($m) {
                return mb_strtolower($m[0]);
            }, $titleDesc);

            $topProducts[] = [
                'codigo' => $row['codigo'],
                'descripcion' => $titleDesc,
                'search_term' => $rawDesc,
                'ventas' => (int) $row['total_ventas']
            ];
        }
    }

    if (empty($topProducts)) {
        $fallbacks = ['Bistec de res', 'Costilla', 'Bistec de cerdo', 'Longaniza', 'Carne molida', 'Maciza de cerdo'];
        foreach ($fallbacks as $fb) {
            $topProducts[] = [
                'codigo' => '',
                'descripcion' => $fb,
                'search_term' => $fb,
                'ventas' => 0
            ];
        }
    }

    $_SESSION[$cacheKey] = $topProducts;
    $_SESSION[$cacheTimeKey] = time();

    return $topProducts;
}

function storefront_fetch_price_products(mysqli $link, $idSucursal)
{
    $products = [];
    $idSucursal = (int) $idSucursal;
    $sql = "
        SELECT
            p.codigo,
            p.descripcion,
            p.precio_venta,
            p.id_categoria,
            COALESCE(c.desc_categoria, 'Sin categoria') AS categoria
        FROM cc_productos p
        LEFT JOIN cc_categorias c
            ON c.id_sucursal = p.id_sucursal
            AND c.id_categoria = p.id_categoria
        WHERE p.id_sucursal = " . $idSucursal . "
            AND p.activo = 1
            AND p.mayoreo = 0
        ORDER BY p.id_categoria ASC, categoria ASC, p.descripcion ASC
    ";

    if ($result = mysqli_query($link, $sql)) {
        while ($row = mysqli_fetch_assoc($result)) {
            $row['precio_venta'] = (float) $row['precio_venta'];
            $products[] = $row;
        }
        mysqli_free_result($result);
    }

    return $products;
}

function storefront_fetch_branch_name(mysqli $link, $idSucursal)
{
    $idSucursal = (int) $idSucursal;
    $result = mysqli_query($link, "SELECT desc_sucursal FROM cc_sucursales WHERE id_sucursal = " . $idSucursal . " LIMIT 1");
    if ($result && $row = mysqli_fetch_assoc($result)) {
        mysqli_free_result($result);
        return $row['desc_sucursal'];
    }
    return 'Sucursal ' . $idSucursal;
}

function storefront_format_branch_title(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return 'Sucursal';
    }
    if (preg_match('/^SUC\.?\s+/i', $name)) {
        $name = preg_replace('/^SUC\.?\s+/i', '', $name);
    } elseif (preg_match('/^SUCURSAL\s+/i', $name)) {
        $name = preg_replace('/^SUCURSAL\s+/i', '', $name);
    }

    if (mb_strtoupper($name, 'UTF-8') === $name) {
        $name = mb_convert_case(mb_strtolower($name, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    return 'Sucursal ' . $name;
}

function storefront_fetch_active_branches(mysqli $link): array
{
    $branches = [];
    
    // Auto-reparación: asegurar columnas de ubicación y contacto en cc_sucursales si faltan
    $checkCols = mysqli_query($link, "SHOW COLUMNS FROM cc_sucursales LIKE 'direccion'");
    if ($checkCols && mysqli_num_rows($checkCols) === 0) {
        @mysqli_query($link, "ALTER TABLE cc_sucursales 
            ADD COLUMN direccion TEXT NULL,
            ADD COLUMN latitud VARCHAR(50) NULL,
            ADD COLUMN longitud VARCHAR(50) NULL,
            ADD COLUMN horario VARCHAR(150) NULL,
            ADD COLUMN whatsapp VARCHAR(50) NULL");
    }
    if ($checkCols) {
        mysqli_free_result($checkCols);
    }

    $checkInst = mysqli_query($link, "SHOW COLUMNS FROM cc_sucursales LIKE 'wa_instancia'");
    if ($checkInst && mysqli_num_rows($checkInst) === 0) {
        @mysqli_query($link, "ALTER TABLE cc_sucursales ADD COLUMN wa_instancia VARCHAR(100) NULL");
    }
    if ($checkInst) {
        mysqli_free_result($checkInst);
    }

    $result = mysqli_query($link, "SELECT id_sucursal, desc_sucursal, direccion, latitud, longitud, horario, whatsapp, wa_instancia, es_default
        FROM cc_sucursales
        WHERE activo = 1
          AND TRIM(COALESCE(desc_sucursal, '')) <> ''
          AND TRIM(COALESCE(direccion, '')) <> ''
          AND latitud IS NOT NULL
          AND longitud IS NOT NULL
          AND TRIM(COALESCE(latitud, '')) <> ''
          AND TRIM(COALESCE(longitud, '')) <> ''
          AND wa_instancia IS NOT NULL
          AND TRIM(COALESCE(wa_instancia, '')) <> ''
        ORDER BY id_sucursal ASC");
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $branches[(int)$row['id_sucursal']] = $row;
        }
        mysqli_free_result($result);
    }
    return $branches;
}

function storefront_calculate_delivery_cost(float $distanciaKm): float
{
    $baseCost = defined('STOREFRONT_DELIVERY_BASE_COST') ? (float)STOREFRONT_DELIVERY_BASE_COST : 25.00;
    $baseKm = defined('STOREFRONT_DELIVERY_BASE_KM') ? (float)STOREFRONT_DELIVERY_BASE_KM : 1.5;
    $stepKm = defined('STOREFRONT_DELIVERY_STEP_KM') ? (float)STOREFRONT_DELIVERY_STEP_KM : 0.5;
    $stepCost = defined('STOREFRONT_DELIVERY_STEP_COST') ? (float)STOREFRONT_DELIVERY_STEP_COST : 5.00;
    $maxKm = defined('STOREFRONT_DELIVERY_MAX_KM') ? (float)STOREFRONT_DELIVERY_MAX_KM : 30.0;

    if ($distanciaKm <= 0.0) {
        return $baseCost;
    }
    if ($distanciaKm > $maxKm) {
        return -1.0; // Fuera de cobertura (> 30 km)
    }
    if ($distanciaKm <= $baseKm) {
        return $baseCost;
    }
    $extraKm = $distanciaKm - $baseKm;
    $steps = (int) ceil(round($extraKm / $stepKm, 4));
    return round($baseCost + ($steps * $stepCost), 2);
}

function storefront_calculate_haversine_distance(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadius = 6371; // Radio terrestre en km
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return round($earthRadius * $c, 2);
}

function storefront_cart_totals(array $cart, string $tipoEntrega = 'recoger', float $distanciaKm = 0.0)
{
    $totals = [
        'items' => 0,
        'subtotal' => 0.0,
        'costo_envio' => 0.0,
        'total' => 0.0,
    ];
    foreach ($cart as $item) {
        $totals['items']++;
        $totals['subtotal'] += (float) $item['subtotal'];
    }
    $totals['subtotal'] = round($totals['subtotal'], 2);
    
    if ($tipoEntrega === 'domicilio') {
        $costoEnvio = storefront_calculate_delivery_cost($distanciaKm);
        if ($costoEnvio < 0) {
            $costoEnvio = defined('STOREFRONT_DELIVERY_BASE_COST') ? (float)STOREFRONT_DELIVERY_BASE_COST : 25.00;
        }
        $totals['costo_envio'] = $costoEnvio;
        $totals['total'] = round($totals['subtotal'] + $costoEnvio, 2);
    } else {
        $totals['costo_envio'] = 0.0;
        $totals['total'] = $totals['subtotal'];
    }
    return $totals;
}

function storefront_build_url(array $params = [])
{
    $query = [];

    if (isset($_GET['mostrar']) && trim((string) $_GET['mostrar']) !== '') {
        $query['mostrar'] = trim((string) $_GET['mostrar']);
    }

    if (isset($_GET['categoria']) && trim((string) $_GET['categoria']) !== '') {
        $query['categoria'] = trim((string) $_GET['categoria']);
    }

    if (isset($_GET['buscar']) && trim((string) $_GET['buscar']) !== '') {
        $query['buscar'] = trim((string) $_GET['buscar']);
    }

    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($query[$key]);
            continue;
        }
        $query[$key] = $value;
    }

    $queryString = http_build_query($query);
    return 'index.php' . ($queryString !== '' ? '?' . $queryString : '') . '#catalogo';
}

$link = $link ?? ($GLOBALS['link'] ?? null);
if ($link instanceof mysqli) {
    if (empty($_SESSION['cc_tables_ensured'])) {
        storefront_ensure_order_tables($link);
        $_SESSION['cc_tables_ensured'] = true;
    }
    $products = storefront_fetch_products($link);
    // Evita conservar en el carrito productos que fueron ocultados posteriormente.
    foreach (array_keys($_SESSION['store_cart']) as $cartCode) {
        if (!isset($products[$cartCode])) {
            unset($_SESSION['store_cart'][$cartCode]);
        }
    }
    $storefrontBranches = storefront_fetch_active_branches($link);
    if (!empty($storefrontBranches) && !isset($storefrontBranches[(int) ($formData['id_sucursal'] ?? 0)])) {
        $formData['id_sucursal'] = (string) array_key_first($storefrontBranches);
    }
}
function storefront_extract_quantity_and_term(string $rawQuery): array
{
    $text = trim($rawQuery);
    $qty = null;

    // Limpiar saludos y modismos comunes de carnicería ("quiero", "me das", "deme", etc.)
    $text = trim(preg_replace('/^(?:hola|buenos\s+dias|buenas\s+tardes|buenas|a\s+ver)\s+/iu', '', $text));
    $text = trim(preg_replace('/^(?:me\s+das|me\s+da|deme|dame|quiero|quisiera|deseo|busco|tienes|tienen|hay|vendame|véndame|pongame|póngame|ponme|echame|échame)\s+/iu', '', $text));

    $patterns = [
        // Fracciones compuestas (kilo y medio, kilogramo y medio)
        '/^(?:(?:un|1)\s+)?(?:kilos?|kilogramos?|kg)\s+y\s+medio(?:\s+de)?\s+/iu' => 1.5,
        '/^(?:(?:dos|2)\s+)?(?:kilos|kilogramos|kg)\s+y\s+medio(?:\s+de)?\s+/iu' => 2.5,
        '/^(?:(?:tres|3)\s+)?(?:kilos|kilogramos|kg)\s+y\s+medio(?:\s+de)?\s+/iu' => 3.5,

        // Tres cuartos
        '/^(?:tres\s+cuartos|3\/4)(?:\s+de)?(?:\s+(?:kilos?|kilogramos?|kgs?|k))?(?:\s+de)?\s+/iu' => 0.75,

        // Medio kilo / medio kilogramo / medio de / 1/2
        '/^(?:medio|1\/2)(?:\s+de)?(?:\s+(?:kilos?|kilogramos?|kgs?|k))?(?:\s+de)?\s+/iu' => 0.5,

        // Un cuarto / 1/4
        '/^(?:(?:un\s+)?cuarto|1\/4)(?:\s+de)?(?:\s+(?:kilos?|kilogramos?|kgs?|k))?(?:\s+de)?\s+/iu' => 0.25,

        // Kilos enteros
        '/^(?:un|uno|1)\s+(?:kilos?|kilogramos?|kg)(?:\s+de)?\s+/iu' => 1.0,
        '/^(?:kilos?|kilogramos?)\s+(?:de\s+)?/iu' => 1.0,
        '/^(?:dos|2)\s+(?:kilos|kilogramos|kg|k)(?:\s+de)?\s+/iu' => 2.0,
        '/^(?:tres|3)\s+(?:kilos|kilogramos|kg|k)(?:\s+de)?\s+/iu' => 3.0,
        '/^(?:cuatro|4)\s+(?:kilos|kilogramos|kg|k)(?:\s+de)?\s+/iu' => 4.0,
        '/^(?:cinco|5)\s+(?:kilos|kilogramos|kg|k)(?:\s+de)?\s+/iu' => 5.0,
        '/^(\d+(?:\.\d+)?)\s*(?:kilos?|kilogramos?|kgs?|k)(?:\s+de)?\s+/iu' => -1,

        // Gramos
        '/^(\d+)\s*(?:gramos?|grs?|gr|g)(?:\s+de)?\s+/iu' => -2,
    ];

    foreach ($patterns as $pattern => $val) {
        if (preg_match($pattern, $text, $matches)) {
            if ($val === -1) {
                $qty = (float)$matches[1];
            } elseif ($val === -2) {
                $qty = round((float)$matches[1] / 1000, 2);
            } else {
                $qty = $val;
            }
            $text = trim(preg_replace($pattern, '', $text));
            break;
        }
    }

    // Limpieza posterior de remanentes de medida y preposiciones
    $text = trim(preg_replace('/^(?:kilogramos?|kilos?|kgs?|gramos?|grs?|gr|k|g)\s+/iu', '', $text));
    $text = trim(preg_replace('/^(?:de\s+la|de\s+el|del|de)\s+/iu', '', $text));
    $text = trim(preg_replace('/\s+(?:por\s+favor|gracias|muchas\s+gracias)$/iu', '', $text));
    $text = trim(preg_replace('/\s+(?:para\s+llevar|para\s+el\s+domingo|para\s+hoy)$/iu', '', $text));

    return [
        'qty' => $qty,
        'term' => $text
    ];
}

$showAll = isset($_GET['mostrar']) && trim((string) $_GET['mostrar']) === 'todos';
$selectedCategory = isset($_GET['categoria']) ? trim((string) $_GET['categoria']) : '';
$searchTerm = isset($_GET['buscar']) ? trim((string) $_GET['buscar']) : '';
$requestedQty = (isset($_GET['qty']) && is_numeric($_GET['qty'])) ? (float) $_GET['qty'] : null;

// Extracción inteligente de cantidad y producto
$parsedSearch = storefront_extract_quantity_and_term($searchTerm);
if ($requestedQty === null && $parsedSearch['qty'] !== null) {
    $requestedQty = $parsedSearch['qty'];
}
$effectiveSearchTerm = $parsedSearch['term'] !== '' ? $parsedSearch['term'] : $searchTerm;
$defaultSearchQuantity = ($requestedQty !== null && $requestedQty > 0) ? $requestedQty : 1.0;
$currentPage = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = isset($_POST['action']) ? $_POST['action'] : '';

    if ($action === 'check_phone_verification') {
        header('Content-Type: application/json; charset=utf-8');
        $phone = $_POST['phone'] ?? '';
        $direccion = $_POST['direccion'] ?? '';
        $tipoEntrega = $_POST['tipo_entrega'] ?? 'recoger';
        $isVerified = storefront_is_phone_verified($link, $phone, $direccion, $tipoEntrega);
        echo json_encode(['verified' => $isVerified]);
        exit;
    }

    if ($action === 'google_places_autocomplete') {
        header('Content-Type: application/json; charset=utf-8');
        $query = trim((string)($_POST['query'] ?? ''));
        $apiKey = defined('GOOGLE_MAPS_API_KEY') ? trim(GOOGLE_MAPS_API_KEY) : '';
        if ($query === '' || $apiKey === '') {
            echo json_encode(['success' => false, 'suggestions' => []]);
            exit;
        }

        $ch = curl_init('https://places.googleapis.com/v1/places:autocomplete');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'X-Goog-Api-Key: ' . $apiKey
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'input' => $query,
            'includedRegionCodes' => ['mx']
        ]));
        $raw = curl_exec($ch);
        curl_close($ch);

        $data = json_decode($raw, true);
        $suggestions = [];
        if (!empty($data['suggestions'])) {
            foreach ($data['suggestions'] as $s) {
                if (empty($s['placePrediction'])) continue;
                $p = $s['placePrediction'];
                $suggestions[] = [
                    'place_id' => $p['placeId'] ?? '',
                    'full_text' => $p['text']['text'] ?? '',
                    'main_text' => $p['structuredFormat']['mainText']['text'] ?? '',
                    'secondary_text' => $p['structuredFormat']['secondaryText']['text'] ?? '',
                ];
            }
        }

        echo json_encode(['success' => true, 'suggestions' => $suggestions]);
        exit;
    }

    if ($action === 'google_geocode_place') {
        header('Content-Type: application/json; charset=utf-8');
        $placeId = trim((string)($_POST['place_id'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $apiKey = defined('GOOGLE_MAPS_API_KEY') ? trim(GOOGLE_MAPS_API_KEY) : '';

        if ($apiKey === '') {
            echo json_encode(['success' => false]);
            exit;
        }

        $param = $placeId !== '' ? ('place_id=' . urlencode($placeId)) : ('address=' . urlencode($address));
        $url = 'https://maps.googleapis.com/maps/api/geocode/json?' . $param . '&key=' . $apiKey;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $raw = curl_exec($ch);
        curl_close($ch);

        $data = json_decode($raw, true);
        if (!empty($data['results'][0]['geometry']['location'])) {
            $loc = $data['results'][0]['geometry']['location'];
            $fmt = $data['results'][0]['formatted_address'] ?? '';
            echo json_encode([
                'success' => true,
                'lat' => (float)$loc['lat'],
                'lng' => (float)$loc['lng'],
                'formatted_address' => $fmt
            ]);
            exit;
        }

        echo json_encode(['success' => false]);
        exit;
    }

    if ($action === 'send_whatsapp_otp') {
        header('Content-Type: application/json; charset=utf-8');
        $phone = trim((string)($_POST['phone'] ?? ''));
        $direccion = trim((string)($_POST['direccion'] ?? ''));
        $tipoEntrega = trim((string)($_POST['tipo_entrega'] ?? 'recoger'));
        $idSucursal = (int)($_POST['id_sucursal'] ?? 0);
        $context = trim((string)($_POST['context'] ?? 'checkout'));
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);

        if (strlen($cleanPhone) < 10) {
            echo json_encode(['ok' => false, 'message' => 'Ingresa un teléfono válido de al menos 10 dígitos.']);
            exit;
        }

        if ($context !== 'mis_pedidos' && storefront_is_phone_verified($link, $cleanPhone, $direccion, $tipoEntrega)) {
            echo json_encode(['ok' => true, 'already_verified' => true, 'message' => 'Este número y dirección ya están verificados previamente.']);
            exit;
        }

        $code = (string) rand(1000, 9999);
        $_SESSION['otp_code'] = $code;
        $_SESSION['otp_phone'] = $cleanPhone;
        $_SESSION['otp_address'] = $direccion;
        $_SESSION['otp_id_sucursal'] = $idSucursal;
        $_SESSION['otp_context'] = $context;

        $sentViaEvolution = storefront_send_evolution_whatsapp_otp($cleanPhone, $code, $idSucursal, $link, $context);

        $branchPhone = '525514345414';
        if ($link instanceof mysqli) {
            $branchRow = null;
            if ($idSucursal > 0) {
                $resSuc = mysqli_query($link, "SELECT whatsapp FROM cc_sucursales WHERE id_sucursal = " . (int)$idSucursal);
                if ($resSuc) $branchRow = mysqli_fetch_assoc($resSuc);
            }
            if (!$branchRow) {
                $resDef = mysqli_query($link, "SELECT whatsapp FROM cc_sucursales WHERE es_default = 1 LIMIT 1");
                if ($resDef) $branchRow = mysqli_fetch_assoc($resDef);
            }
            if ($branchRow) {
                $bWa = preg_replace('/[^0-9]/', '', (string)($branchRow['whatsapp'] ?? ''));
                if (!empty($bWa)) {
                    $branchPhone = (strlen($bWa) === 10) ? '52' . $bWa : $bWa;
                }
            }
        }
        $introText = ($context === 'mis_pedidos') 
            ? "Hola Carnicerías \"EL Cinco\", mi código para consultar mis compras es: CANO-" . $code
            : "Hola Carnicerías \"EL Cinco\", mi código de verificación para mi pedido online es: CANO-" . $code;
        $text = urlencode($introText);
        $waUrl = "https://api.whatsapp.com/send?phone=" . $branchPhone . "&text=" . $text;

        echo json_encode([
            'ok' => true, 
            'code' => $code, 
            'wa_url' => $waUrl,
            'auto_sent' => $sentViaEvolution,
            'message' => $sentViaEvolution 
                ? '¡Te enviamos un código de 4 dígitos a tu WhatsApp! Ingrésalo a continuación.' 
                : 'Código generado. Envía tu código por WhatsApp o ingresa los 4 dígitos.'
        ]);
        exit;
    }

    if ($action === 'verify_whatsapp_otp') {
        header('Content-Type: application/json; charset=utf-8');
        $userCode = trim((string)($_POST['code'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $direccion = trim((string)($_POST['direccion'] ?? ''));
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);

        $sessCode = (string)($_SESSION['otp_code'] ?? '');
        $sessPhone = (string)($_SESSION['otp_phone'] ?? '');

        if ($userCode !== '' && $sessCode !== '' && $userCode === $sessCode) {
            storefront_mark_phone_as_verified($link, $cleanPhone, $direccion);
            // Revocar/eliminar automáticamente el mensaje en WhatsApp al autenticar
            storefront_revoke_whatsapp_otp();
            echo json_encode(['ok' => true, 'message' => '¡Código verificado con éxito! Acceso autorizado.']);
        } else {
            echo json_encode(['ok' => false, 'message' => 'Código de verificación incorrecto. Intenta de nuevo.']);
        }
        exit;
    }

    if ($action === 'add_to_cart') {
        $productCode = isset($_POST['product_code']) ? trim($_POST['product_code']) : '';
        $quantity = storefront_normalize_quantity(isset($_POST['quantity']) ? $_POST['quantity'] : 1);
        $comentario = isset($_POST['comentario']) ? trim((string)$_POST['comentario']) : '';

        if (!isset($products[$productCode])) {
            $feedback = ['type' => 'danger', 'message' => 'El producto seleccionado ya no está disponible.'];
        } else {
            $product = $products[$productCode];
            if (isset($_SESSION['store_cart'][$productCode])) {
                $quantity += (float) $_SESSION['store_cart'][$productCode]['quantity'];
                if ($comentario !== '') {
                    $existingNotes = isset($_SESSION['store_cart'][$productCode]['comentario']) ? $_SESSION['store_cart'][$productCode]['comentario'] : '';
                    $comentario = $existingNotes !== '' ? $existingNotes . ' | ' . $comentario : $comentario;
                } else if (isset($_SESSION['store_cart'][$productCode]['comentario'])) {
                    $comentario = $_SESSION['store_cart'][$productCode]['comentario'];
                }
            }

            $_SESSION['store_cart'][$productCode] = [
                'codigo' => $product['codigo'],
                'descripcion' => $product['descripcion'],
                'categoria' => $product['categoria'],
                'price' => (float) $product['precio_venta'],
                'quantity' => $quantity,
                'subtotal' => round($quantity * (float) $product['precio_venta'], 2),
                'comentario' => $comentario,
            ];
            $feedback = ['type' => 'success', 'message' => $product['descripcion'] . ' se agregó al carrito.'];
        }

        if (isset($_REQUEST['ajax']) && $_REQUEST['ajax'] == '1') {
            header('Content-Type: application/json; charset=utf-8');
            $cartTotals = storefront_cart_totals($_SESSION['store_cart']);
            echo json_encode([
                'ok' => $feedback['type'] === 'success',
                'type' => $feedback['type'],
                'message' => $feedback['message'],
                'cartTotals' => $cartTotals,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }

    if ($action === 'update_cart' && isset($_POST['quantities']) && is_array($_POST['quantities'])) {
        foreach ($_POST['quantities'] as $code => $quantityValue) {
            if (!isset($_SESSION['store_cart'][$code])) {
                continue;
            }
            $quantity = storefront_normalize_quantity($quantityValue);
            $_SESSION['store_cart'][$code]['quantity'] = $quantity;
            $_SESSION['store_cart'][$code]['subtotal'] = round($quantity * (float) $_SESSION['store_cart'][$code]['price'], 2);
        }
        $feedback = ['type' => 'success', 'message' => 'El carrito se actualizo correctamente.'];
    }

    if ($action === 'checkout') {
        $honeypot = trim((string)($_POST['website_trap'] ?? ''));
        $postedCsrf = trim((string)($_POST['csrf_token'] ?? ''));
        $lastOrderTime = (int)($_SESSION['last_order_time'] ?? 0);

        foreach ($formData as $key => $value) {
            if (isset($_POST[$key])) {
                $formData[$key] = trim((string) $_POST[$key]);
            }
        }

        $formData['tipo_entrega'] = trim((string)($_POST['tipo_entrega'] ?? 'recoger'));
        $minDeliveryAmount = defined('STOREFRONT_MIN_DELIVERY_AMOUNT') ? (float)STOREFRONT_MIN_DELIVERY_AMOUNT : 200.00;
        $maxDeliveryKm = defined('STOREFRONT_DELIVERY_MAX_KM') ? (float)STOREFRONT_DELIVERY_MAX_KM : 30.0;
        $distancia = (float) $formData['distancia_km'];
        $idSucursalInt = (int) $formData['id_sucursal'];
        $latVal = $formData['latitud'] !== '' ? (float)$formData['latitud'] : null;
        $lngVal = $formData['longitud'] !== '' ? (float)$formData['longitud'] : null;

        // Recalcular distancia con Haversine si tenemos coordenadas válidas y sucursal
        if ($formData['tipo_entrega'] === 'domicilio' && $latVal !== null && $lngVal !== null && isset($storefrontBranches[$idSucursalInt])) {
            $branchLat = (float)$storefrontBranches[$idSucursalInt]['latitud'];
            $branchLng = (float)$storefrontBranches[$idSucursalInt]['longitud'];
            if ($branchLat != 0.0 && $branchLng != 0.0) {
                $calcDist = storefront_calculate_haversine_distance($latVal, $lngVal, $branchLat, $branchLng);
                if ($distancia <= 0.0 || abs($distancia - $calcDist) > 0.5) {
                    $distancia = $calcDist;
                    $formData['distancia_km'] = (string)$distancia;
                }
            }
        }

        $cartTotals = storefront_cart_totals($_SESSION['store_cart'], $formData['tipo_entrega'], $distancia);
        $cleanPhone = preg_replace('/[^0-9]/', '', $formData['cliente_telefono']);

        // Regla: Para entrega a domicilio el método de pago es exclusivamente SPEI y no se requiere campo de cambio
        if ($formData['tipo_entrega'] === 'domicilio') {
            $formData['metodo_pago'] = 'transferencia';
            $formData['monto_pago_efectivo'] = '';
        } else {
            $formData['monto_pago_efectivo'] = '';
        }

        if (!empty($honeypot)) {
            $feedback = ['type' => 'danger', 'message' => 'Solicitud rechazada por seguridad (Trampa Anti-Bot activa).'];
        } elseif (!hash_equals($_SESSION['csrf_token'] ?? '', $postedCsrf)) {
            $feedback = ['type' => 'danger', 'message' => 'Token de sesión expirado. Por favor recarga la página.'];
        } elseif (time() - $lastOrderTime < 8) {
            $feedback = ['type' => 'warning', 'message' => 'Por favor espera unos segundos antes de enviar otro pedido.'];
        } elseif (empty($_SESSION['store_cart'])) {
            $feedback = ['type' => 'danger', 'message' => 'Tu carrito está vacío.'];
        } elseif ($formData['cliente_nombre'] === '' || strlen($cleanPhone) < 10) {
            $feedback = ['type' => 'danger', 'message' => 'Ingresa un nombre y un número de teléfono válido a 10 dígitos.'];
        } elseif ($formData['tipo_entrega'] === 'domicilio' && $cartTotals['subtotal'] < $minDeliveryAmount) {
            $feedback = ['type' => 'danger', 'message' => 'El monto mínimo de compra para entrega a domicilio es de ' . storefront_money($minDeliveryAmount) . '. Tu subtotal actual es de ' . storefront_money($cartTotals['subtotal']) . '. Agrega más productos a tu carrito o selecciona Recoger en Sucursal.'];
        } elseif ($formData['tipo_entrega'] === 'domicilio' && $formData['direccion_entrega'] === '') {
            $feedback = ['type' => 'danger', 'message' => 'La dirección es obligatoria para entrega a domicilio.'];
        } elseif ($formData['tipo_entrega'] === 'domicilio' && $formData['referencias_ubicacion'] === '') {
            $feedback = ['type' => 'danger', 'message' => 'Las referencias de ubicación (fachada, entre calles) son obligatorias para el repartidor.'];
        } elseif ($formData['tipo_entrega'] === 'domicilio' && $distancia > $maxDeliveryKm) {
            $feedback = ['type' => 'danger', 'message' => 'La ubicación se encuentra a ' . $distancia . ' km de la Sucursal seleccionada. El límite máximo para entrega a domicilio es de ' . $maxDeliveryKm . ' km. Elige Recoger en Sucursal.'];
        } elseif (!storefront_is_phone_verified($link, $cleanPhone, $formData['direccion_entrega'], $formData['tipo_entrega'])) {
            $feedback = ['type' => 'warning', 'message' => 'Se ha detectado una nueva ubicación o falta de verificación. Por favor presiona "Enviar Código" para validar tus 4 dígitos en WhatsApp.'];
        } else {
            $tableStatus = storefront_ensure_order_tables($link);
            if ($tableStatus !== true) {
                $feedback = ['type' => 'danger', 'message' => 'No se pudo preparar la base para pedidos web: ' . $tableStatus];
            } else {
                mysqli_begin_transaction($link);
                try {
                    $idSucursalInt = (int) $formData['id_sucursal'];
                    $latVal = $formData['latitud'] !== '' ? (float)$formData['latitud'] : null;
                    $lngVal = $formData['longitud'] !== '' ? (float)$formData['longitud'] : null;

                    $idClientWeb = storefront_find_or_create_web_customer($link, $formData['cliente_nombre'], $formData['cliente_telefono'], $formData['cliente_email']);
                    $idDireccionWeb = storefront_find_or_create_web_address($link, $idClientWeb, $formData['direccion_entrega'], $formData['referencias_ubicacion'], $latVal, $lngVal, $distancia);

                    $orderStmt = mysqli_prepare($link, "INSERT INTO cc_pedidos_web (
                        id_cliente_web, id_direccion, id_sucursal, cliente_nombre, cliente_telefono, cliente_email, tipo_entrega, direccion_entrega, referencias_ubicacion, latitud, longitud, distancia_km, metodo_pago, monto_pago_efectivo, notas, subtotal, costo_envio, total, estatus
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'nuevo')");
                    if (!$orderStmt) {
                        throw new Exception(mysqli_error($link));
                    }

                    mysqli_stmt_bind_param($orderStmt, 'iiissssssdddsssddd',
                        $idClientWeb,
                        $idDireccionWeb,
                        $idSucursalInt,
                        $formData['cliente_nombre'],
                        $formData['cliente_telefono'],
                        $formData['cliente_email'],
                        $formData['tipo_entrega'],
                        $formData['direccion_entrega'],
                        $formData['referencias_ubicacion'],
                        $latVal,
                        $lngVal,
                        $distancia,
                        $formData['metodo_pago'],
                        $formData['monto_pago_efectivo'],
                        $formData['notas'],
                        $cartTotals['subtotal'],
                        $cartTotals['costo_envio'],
                        $cartTotals['total']
                    );

                    if (!mysqli_stmt_execute($orderStmt)) {
                        throw new Exception(mysqli_stmt_error($orderStmt));
                    }

                    $orderId = mysqli_insert_id($link);
                    $itemStmt = mysqli_prepare($link, "INSERT INTO cc_det_pedidos_web (
                        id_pedido, codigo, descripcion, precio_unitario, cantidad, subtotal, comentario
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    if (!$itemStmt) {
                        throw new Exception(mysqli_error($link));
                    }

                    foreach ($_SESSION['store_cart'] as $item) {
                        $price = (float) $item['price'];
                        $quantity = (float) $item['quantity'];
                        $subtotal = (float) $item['subtotal'];
                        $itemComment = isset($item['comentario']) ? $item['comentario'] : '';
                        mysqli_stmt_bind_param($itemStmt, 'issddds', $orderId, $item['codigo'], $item['descripcion'], $price, $quantity, $subtotal, $itemComment);
                        if (!mysqli_stmt_execute($itemStmt)) {
                            throw new Exception(mysqli_stmt_error($itemStmt));
                        }
                    }

                    mysqli_commit($link);
                    $_SESSION['last_order_time'] = time();
                    $orderSuccess = [
                        'id' => $orderId,
                        'name' => $formData['cliente_nombre'],
                        'total' => $cartTotals['total'],
                        'id_sucursal' => $idSucursalInt,
                        'tipo_entrega' => $formData['tipo_entrega'],
                        'metodo_pago' => $formData['metodo_pago'],
                        'telefono' => $formData['cliente_telefono']
                    ];
                    $_SESSION['store_cart'] = [];
                    foreach ($formData as $key => $value) {
                        $formData[$key] = $key === 'id_sucursal' ? '1' : ($key === 'tipo_entrega' ? 'recoger' : ($key === 'metodo_pago' ? 'efectivo' : ''));
                    }
                    $feedback = ['type' => 'success', 'message' => '¡Pedido registrado correctamente con folio #' . $orderId . '!'];
                } catch (Exception $exception) {
                    mysqli_rollback($link);
                    $feedback = ['type' => 'danger', 'message' => 'No se pudo guardar el pedido: ' . $exception->getMessage()];
                }
            }
        }
    }
}

if (isset($_GET['remove'])) {
    $removeCode = trim((string) $_GET['remove']);
    if (isset($_SESSION['store_cart'][$removeCode])) {
        unset($_SESSION['store_cart'][$removeCode]);
        $feedback = ['type' => 'warning', 'message' => 'El producto se elimino del carrito.'];
    }
}

$cart = $_SESSION['store_cart'];
$cartTotals = storefront_cart_totals($cart, $formData['tipo_entrega'] ?? 'recoger', (float)($formData['distancia_km'] ?? 0));
$categoryCounts = [];
foreach ($products as $product) {
    if (!isset($categoryCounts[$product['categoria']])) {
        $categoryCounts[$product['categoria']] = 0;
    }
    $categoryCounts[$product['categoria']]++;
}
uksort($categoryCounts, function ($catA, $catB) use ($categoryCounts) {
    $countA = $categoryCounts[$catA];
    $countB = $categoryCounts[$catB];
    if ($countA !== $countB) {
        return $countB <=> $countA;
    }
    return strcasecmp($catA, $catB);
});

if (!function_exists('storefront_clean_accents')) {
    function storefront_clean_accents(string $text): string
    {
        $replacements = [
            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u',
            'Á'=>'a', 'É'=>'e', 'Í'=>'i', 'Ó'=>'o', 'Ú'=>'u',
            'ü'=>'u', 'Ü'=>'u', 'ñ'=>'n', 'Ñ'=>'n'
        ];
        return strtr($text, $replacements);
    }
}

$filteredProducts = [];
$isInitialCatalog = $selectedCategory === '' && $searchTerm === '' && !$showAll;

$searchQueryToMatch = $effectiveSearchTerm !== '' ? $effectiveSearchTerm : $searchTerm;

foreach ($products as $product) {
    if ($isInitialCatalog) {
        continue;
    }

    $matchesCategory = $selectedCategory === '' || $product['categoria'] === $selectedCategory;
    
    $matchesSearch = false;
    if ($searchQueryToMatch === '') {
        $matchesSearch = true;
    } else {
        // 1. Coincidencia directa insensible a mayúsculas
        $directMatch = (stripos($product['descripcion'], $searchQueryToMatch) !== false
            || stripos($product['codigo'], $searchQueryToMatch) !== false
            || stripos($product['categoria'], $searchQueryToMatch) !== false);

        if ($directMatch) {
            $matchesSearch = true;
        } else {
            // 2. Coincidencia normalizada sin acentos (ej. "carbon" -> "CARBÓN")
            $cleanTerm = storefront_clean_accents(mb_strtolower($searchQueryToMatch));
            $cleanHaystack = storefront_clean_accents(mb_strtolower($product['descripcion'] . ' ' . $product['categoria'] . ' ' . $product['codigo']));

            if (strpos($cleanHaystack, $cleanTerm) !== false) {
                $matchesSearch = true;
            } else {
                // 3. Coincidencia inteligente por palabras clave, stop-words, medidas y preparaciones culinarias
                $stopWords = [
                    'para', 'de', 'del', 'la', 'el', 'los', 'las', 'un', 'una', 'unos', 'unas', 'en', 'y', 'o', 'al', 'por', 'con', 'sin',
                    'medio', 'cuarto', 'kilo', 'kilos', 'kilogramo', 'kilogramos', 'kg', 'kgs', 'gramo', 'gramos', 'gr', 'grs', 'k', 'g',
                    'quiero', 'quisiera', 'dame', 'deme', 'busco'
                ];
                $rawWords = array_filter(preg_split('/\s+/', $cleanTerm), function ($w) {
                    return mb_strlen(trim($w)) >= 2;
                });

                $meaningfulWords = array_values(array_filter($rawWords, function ($w) use ($stopWords) {
                    return !in_array($w, $stopWords, true);
                }));

                if (empty($meaningfulWords)) {
                    $meaningfulWords = array_values($rawWords);
                }

                // 3.1 ¿Coinciden TODAS las palabras significativas?
                $allWordsFound = true;
                foreach ($meaningfulWords as $word) {
                    $matchWord = ($word === 'asar') ? 'asad' : $word;
                    if (strpos($cleanHaystack, $matchWord) === false && strpos($cleanHaystack, $word) === false) {
                        $allWordsFound = false;
                        break;
                    }
                }

                if ($allWordsFound && !empty($meaningfulWords)) {
                    $matchesSearch = true;
                } else {
                    // 3.2 Si no coinciden todas, separar palabras de preparación culinaria de cortes de carne
                    $prepWords = [
                        'asar', 'asado', 'asada', 'asados', 'asadas', 'parrilla', 'parrillada',
                        'caldo', 'cocer', 'cocido', 'guisar', 'guisado', 'deshebrar', 'empanizar',
                        'freir', 'frito', 'tacos'
                    ];

                    $productKeywords = array_values(array_filter($meaningfulWords, function ($w) use ($prepWords) {
                        return !in_array($w, $prepWords, true);
                    }));

                    if (!empty($productKeywords)) {
                        $productMatch = true;
                        foreach ($productKeywords as $pw) {
                            if (strpos($cleanHaystack, $pw) === false) {
                                $productMatch = false;
                                break;
                            }
                        }
                        if ($productMatch) {
                            $matchesSearch = true;
                        }
                    } else {
                        foreach ($meaningfulWords as $w) {
                            $matchWord = ($w === 'asar') ? 'asad' : $w;
                            if (strpos($cleanHaystack, $matchWord) !== false || strpos($cleanHaystack, $w) !== false) {
                                $matchesSearch = true;
                                break;
                            }
                        }
                    }
                }
            }
        }
    }

    if ($matchesCategory && $matchesSearch) {
        $filteredProducts[] = $product;
    }
}

$productsPerPage = 9;
$totalFilteredProducts = count($filteredProducts);
$isUniqueSearchResult = ($totalFilteredProducts === 1 && $searchTerm !== '');
$totalPages = max(1, (int) ceil($totalFilteredProducts / $productsPerPage));

if ($currentPage > $totalPages) {
    $currentPage = $totalPages;
}

$offset = ($currentPage - 1) * $productsPerPage;
$paginatedProducts = array_slice($filteredProducts, $offset, $productsPerPage);

function storefront_process_order_and_deduct_stock(mysqli $link, int $orderId, int $idSucursal, int $userId = 1): array
{
    $orderId = (int) $orderId;
    $idSucursal = (int) $idSucursal;
    $userId = (int) $userId;

    $orderResult = mysqli_query($link, "SELECT * FROM cc_pedidos_web WHERE id_pedido = $orderId LIMIT 1");
    if (!$orderResult || !($order = mysqli_fetch_assoc($orderResult))) {
        return ['success' => false, 'message' => 'Pedido no encontrado.'];
    }

    if ($order['estatus'] === 'completado') {
        return ['success' => false, 'message' => 'El pedido ya habia sido completado previamente.'];
    }

    date_default_timezone_set("America/Mexico_City");
    mysqli_begin_transaction($link);
    try {
        $itemsResult = mysqli_query($link, "SELECT * FROM cc_det_pedidos_web WHERE id_pedido = $orderId");
        if ($itemsResult) {
            $fecha_act = date('Y-m-d');
            $hora_act = date('H:i:s');

            // Calcular siguiente id_venta de la sucursal para registrar la venta en el POS
            $maxQuery = mysqli_query($link, "SELECT GREATEST(
                COALESCE((SELECT MAX(id_venta) FROM cc_ventas WHERE id_sucursal = $idSucursal), 0),
                COALESCE((SELECT MAX(id_venta) FROM cc_det_ventas WHERE id_sucursal = $idSucursal), 0)
            ) as max_id");
            $maxRow = $maxQuery ? mysqli_fetch_assoc($maxQuery) : null;
            $idVentaPos = ((int) ($maxRow['max_id'] ?? 0)) + 1;
            $tipoPagoInt = ($order['metodo_pago'] === 'efectivo') ? 1 : 2;
            $totalVenta = (float) $order['total'];

            $insertHeader = mysqli_query($link, "INSERT INTO cc_det_ventas 
                (id_sucursal, id_venta, estatus, id_cierre, id_cliente, id_empleado, pagado, importe_recibido, tipo_pago, id_usuario, fecha_ingreso, hora_ingreso, fecha_act, hora_act, id_usuario_act)
                VALUES 
                ($idSucursal, $idVentaPos, 1, 0, 0, 0, 1, $totalVenta, $tipoPagoInt, $userId, '$fecha_act', '$hora_act', '$fecha_act', '$hora_act', $userId)");

            if (!$insertHeader) {
                throw new Exception("Error al registrar encabezado de venta POS: " . mysqli_error($link));
            }

            $updateOrder = mysqli_query($link, "UPDATE cc_pedidos_web SET estatus = 'completado', id_venta = $idVentaPos WHERE id_pedido = $orderId");
            if (!$updateOrder) {
                throw new Exception("Error actualizando estatus del pedido: " . mysqli_error($link));
            }

            $consecutivo = 1;
            while ($item = mysqli_fetch_assoc($itemsResult)) {
                $codigoSql = mysqli_real_escape_string($link, $item['codigo']);
                $cantidad = (float) $item['cantidad'];
                $precioUnitario = (float) $item['precio_unitario'];

                // Obtener precio compra del producto
                $prodQuery = mysqli_query($link, "SELECT precio_compra FROM cc_productos WHERE id_sucursal = $idSucursal AND codigo = '$codigoSql' LIMIT 1");
                $prodRow = $prodQuery ? mysqli_fetch_assoc($prodQuery) : null;
                $precioCompra = (float) ($prodRow['precio_compra'] ?? 0.00);

                // Insertar partida en cc_ventas marcando clave_externa como ONLINE
                $insertItem = mysqli_query($link, "INSERT INTO cc_ventas
                    (id_sucursal, id_venta, id_consecutivo, codigo, precio_compra, precio_venta, cantidad, clave_externa, estatus, id_usuario, fecha_ingreso, hora_ingreso, fecha_act, hora_act, id_usuario_act)
                    VALUES
                    ($idSucursal, $idVentaPos, $consecutivo, '$codigoSql', $precioCompra, $precioUnitario, $cantidad, 'ONLINE', 1, $userId, '$fecha_act', '$hora_act', '$fecha_act', '$hora_act', $userId)");

                if (!$insertItem) {
                    throw new Exception("Error al registrar partida de venta POS: " . mysqli_error($link));
                }
                $consecutivo++;

                $updateStock = mysqli_query($link, "UPDATE cc_productos 
                    SET almacen = almacen - $cantidad, 
                        fecha_act = '$fecha_act', 
                        hora_act = '$hora_act', 
                        id_usuario_act = $userId 
                    WHERE id_sucursal = $idSucursal AND codigo = '$codigoSql'");

                if (!$updateStock) {
                    throw new Exception("Error al descontar stock del producto $codigoSql: " . mysqli_error($link));
                }

                if (function_exists('cc_sync_enqueue')) {
                    cc_sync_enqueue($link, $idSucursal, 'producto', 'upsert', ['codigo' => $codigoSql], [
                        'motivo' => 'venta_pedido_web',
                        'id_pedido' => $orderId
                    ]);
                }
            }
            mysqli_free_result($itemsResult);

            if (function_exists('cc_sync_enqueue')) {
                cc_sync_enqueue($link, $idSucursal, 'venta', 'upsert', ['id_venta' => $idVentaPos], [
                    'motivo' => 'venta_pedido_web',
                    'id_pedido' => $orderId
                ]);
            }

            if (function_exists('cc_sync_notificar_estatus_a_gcp')) {
                cc_sync_notificar_estatus_a_gcp($orderId, 'completado', $idVentaPos);
            }
        } else {
            $updateOrder = mysqli_query($link, "UPDATE cc_pedidos_web SET estatus = 'completado' WHERE id_pedido = $orderId");
            if (!$updateOrder) {
                throw new Exception("Error actualizando estatus del pedido: " . mysqli_error($link));
            }
        }

        mysqli_commit($link);
        return ['success' => true, 'message' => "Pedido #$orderId procesado correctamente y stock descontado en Sucursal $idSucursal."];
    } catch (Exception $e) {
        mysqli_rollback($link);
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

function storefront_find_or_create_web_customer(mysqli $link, string $nombre, string $telefono, string $email): int
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $telefono);
    $telefonoSql = mysqli_real_escape_string($link, $cleanPhone);
    $nombreSql = mysqli_real_escape_string($link, $nombre);
    $emailSql = mysqli_real_escape_string($link, $email);

    $check = mysqli_query($link, "SELECT id_cliente_web FROM cc_web_clientes WHERE telefono = '$telefonoSql' LIMIT 1");
    if ($check && $row = mysqli_fetch_assoc($check)) {
        $idClient = (int) $row['id_cliente_web'];
        mysqli_query($link, "UPDATE cc_web_clientes SET nombre = '$nombreSql', email = '$emailSql' WHERE id_cliente_web = $idClient");
        return $idClient;
    }

    mysqli_query($link, "INSERT INTO cc_web_clientes (nombre, telefono, email) VALUES ('$nombreSql', '$telefonoSql', '$emailSql')");
    return (int) mysqli_insert_id($link);
}

function storefront_find_or_create_web_address(mysqli $link, int $idClientWeb, string $direccion, string $referencias, ?float $lat, ?float $lng, ?float $distancia): int
{
    $idClientWeb = (int) $idClientWeb;
    $dirSql = mysqli_real_escape_string($link, trim($direccion));
    $refSql = mysqli_real_escape_string($link, trim($referencias));
    $latSql = $lat !== null ? (float)$lat : "NULL";
    $lngSql = $lng !== null ? (float)$lng : "NULL";
    $distSql = $distancia !== null ? (float)$distancia : "NULL";

    if ($dirSql === '') {
        return 0;
    }

    $check = mysqli_query($link, "SELECT id_direccion FROM cc_web_direcciones 
        WHERE id_cliente_web = $idClientWeb AND direccion_completa = '$dirSql' LIMIT 1");
    if ($check && $row = mysqli_fetch_assoc($check)) {
        return (int) $row['id_direccion'];
    }

    $sql = "INSERT INTO cc_web_direcciones (id_cliente_web, alias, direccion_completa, referencias_ubicacion, latitud, longitud, distancia_km) 
        VALUES ($idClientWeb, 'Domicilio', '$dirSql', '$refSql', $latSql, $lngSql, $distSql)";
    mysqli_query($link, $sql);
    return (int) mysqli_insert_id($link);
}

function storefront_is_phone_verified(mysqli $link, string $phone, string $address = '', string $tipoEntrega = 'recoger'): bool
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($cleanPhone) < 10) {
        return false;
    }

    // 1. Verificar si el teléfono ha sido verificado alguna vez en este dispositivo/sesión/BD
    $cookieName = 'cano_ver_' . substr(md5($cleanPhone), 0, 8);
    $hasPhoneCookie = (isset($_COOKIE[$cookieName]) && $_COOKIE[$cookieName] === sha1($cleanPhone . '_cano_verified_salt'));
    $hasSession = isset($_SESSION['verified_phones'][$cleanPhone]) && $_SESSION['verified_phones'][$cleanPhone] === true;

    storefront_ensure_order_tables($link);
    $phoneSql = mysqli_real_escape_string($link, $cleanPhone);
    $hasDbRecord = false;
    $idClientWeb = 0;
    $check = mysqli_query($link, "SELECT id_cliente_web FROM cc_web_clientes WHERE telefono = '$phoneSql' AND verificado = 1 LIMIT 1");
    if ($check && $row = mysqli_fetch_assoc($check)) {
        $hasDbRecord = true;
        $idClientWeb = (int)$row['id_cliente_web'];
    }

    if (!$hasPhoneCookie && !$hasSession && !$hasDbRecord) {
        return false;
    }

    // Si la opción elegida es "recoger" (Recoger en Sucursal), el dispositivo verificado se aprueba de inmediato
    if ($tipoEntrega === 'recoger') {
        return true;
    }

    // Si la opción es "domicilio", validar si la dirección ya fue previamente verificada para este cliente/dispositivo
    $cleanAddr = trim(mb_strtolower($address));
    if ($cleanAddr === '') {
        return false;
    }
    $addrHash = md5($cleanAddr);

    // a) Cookie de direcciones guardadas en este dispositivo
    $dirCookieName = 'cano_dir_' . substr(md5($cleanPhone), 0, 8);
    if (isset($_COOKIE[$dirCookieName]) && strpos($_COOKIE[$dirCookieName], $addrHash) !== false) {
        return true;
    }

    // b) Sesión activa de direcciones verificadas
    if (isset($_SESSION['verified_addresses'][$cleanPhone][$addrHash])) {
        return true;
    }

    // c) Historial de direcciones en BD para este cliente
    if ($idClientWeb > 0) {
        $dirSql = mysqli_real_escape_string($link, $cleanAddr);
        $checkDir = mysqli_query($link, "SELECT id_direccion FROM cc_web_direcciones WHERE id_cliente_web = $idClientWeb AND LOWER(direccion_completa) = '$dirSql' LIMIT 1");
        if ($checkDir && mysqli_num_rows($checkDir) > 0) {
            return true;
        }
    }

    // Si es una dirección de entrega totalmente nueva, solicitar confirmación por OTP
    return false;
}

function storefront_is_device_verified_phone(string $phone): bool
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($cleanPhone) < 10) {
        return false;
    }
    if (isset($_SESSION['verified_phones'][$cleanPhone]) && $_SESSION['verified_phones'][$cleanPhone] === true) {
        return true;
    }
    $cookieName = 'cano_ver_' . substr(md5($cleanPhone), 0, 8);
    if (isset($_COOKIE[$cookieName]) && $_COOKIE[$cookieName] === sha1($cleanPhone . '_cano_verified_salt')) {
        $_SESSION['verified_phones'][$cleanPhone] = true;
        return true;
    }
    return false;
}

function storefront_mark_phone_as_verified(mysqli $link, string $phone, string $address = ''): bool
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($cleanPhone) < 10) {
        return false;
    }

    if (!isset($_SESSION['verified_phones'])) {
        $_SESSION['verified_phones'] = [];
    }
    $_SESSION['verified_phones'][$cleanPhone] = true;

    $cookieName = 'cano_ver_' . substr(md5($cleanPhone), 0, 8);
    $cookieValue = sha1($cleanPhone . '_cano_verified_salt');
    setcookie($cookieName, $cookieValue, time() + (180 * 86400), '/');
    setcookie('cano_last_verified_phone', $cleanPhone, time() + (180 * 86400), '/');

    // Registrar dirección como verificada para esta memoria/dispositivo (180 días)
    $cleanAddr = trim(mb_strtolower($address));
    if ($cleanAddr !== '') {
        $addrHash = md5($cleanAddr);
        if (!isset($_SESSION['verified_addresses'][$cleanPhone])) {
            $_SESSION['verified_addresses'][$cleanPhone] = [];
        }
        $_SESSION['verified_addresses'][$cleanPhone][$addrHash] = true;

        $dirCookieName = 'cano_dir_' . substr(md5($cleanPhone), 0, 8);
        $existingHashes = isset($_COOKIE[$dirCookieName]) ? explode(',', $_COOKIE[$dirCookieName]) : [];
        if (!in_array($addrHash, $existingHashes, true)) {
            $existingHashes[] = $addrHash;
        }
        setcookie($dirCookieName, implode(',', $existingHashes), time() + (180 * 86400), '/');
    }

    storefront_ensure_order_tables($link);
    $phoneSql = mysqli_real_escape_string($link, $cleanPhone);
    mysqli_query($link, "UPDATE cc_web_clientes SET verificado = 1 WHERE telefono = '$phoneSql'");

    return true;
}

function storefront_send_evolution_whatsapp_otp(string $phone, string $code, int $idSucursal = 0, ?mysqli $link = null, string $context = 'checkout'): bool
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($cleanPhone) === 10) {
        $cleanPhone = '521' . $cleanPhone;
    } elseif (strlen($cleanPhone) === 12 && strpos($cleanPhone, '52') === 0 && strpos($cleanPhone, '521') !== 0) {
        $cleanPhone = '521' . substr($cleanPhone, 2);
    }

    $apiUrl = (defined('EVOLUTION_API_URL') && EVOLUTION_API_URL !== '') ? rtrim(EVOLUTION_API_URL, '/') : 'https://wa.abstrings.com';
    $apiKey = (defined('EVOLUTION_API_KEY') && EVOLUTION_API_KEY !== '') ? EVOLUTION_API_KEY : 'CarniceriaCano2026ClaveSegura';
    $instance = '';
    $defaultInstance = '';
    $branchName = 'Carnicerías "EL Cinco"';

    // 1. Si se especificó una sucursal, buscar sus datos e instancia
    if ($link instanceof mysqli && $idSucursal > 0) {
        $stmt = mysqli_prepare($link, "SELECT desc_sucursal, whatsapp, wa_instancia FROM cc_sucursales WHERE id_sucursal = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $idSucursal);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            if ($row = mysqli_fetch_assoc($res)) {
                if (!empty($row['desc_sucursal'])) {
                    $branchName = 'Carnicerías "EL Cinco" (' . $row['desc_sucursal'] . ')';
                }
                if (!empty($row['wa_instancia'])) {
                    $instance = trim((string)$row['wa_instancia']);
                }
            }
            mysqli_stmt_close($stmt);
        }
    }

    // 2. Obtener instancia predeterminada (es_default = 1) como base o fallback
    if ($link instanceof mysqli) {
        $resDef = mysqli_query($link, "SELECT desc_sucursal, whatsapp, wa_instancia FROM cc_sucursales WHERE es_default = 1 AND activo = 1 LIMIT 1");
        if ($resDef && $rowDef = mysqli_fetch_assoc($resDef)) {
            if (!empty($rowDef['wa_instancia'])) {
                $defaultInstance = trim((string)$rowDef['wa_instancia']);
            }
            if (empty($instance) && !empty($defaultInstance)) {
                $instance = $defaultInstance;
                if (!empty($rowDef['desc_sucursal']) && $idSucursal <= 0) {
                    $branchName = 'Carnicerías "EL Cinco" (' . $rowDef['desc_sucursal'] . ')';
                }
            }
        }
    }

    // 3. Fallback a constante global
    $globalFallback = (defined('EVOLUTION_INSTANCE_NAME') && EVOLUTION_INSTANCE_NAME !== '') ? EVOLUTION_INSTANCE_NAME : 'pruebas';
    if (empty($instance)) {
        $instance = $globalFallback;
    }

    if (empty($apiUrl) || empty($apiKey) || empty($instance)) {
        return false;
    }

    if ($context === 'mis_pedidos') {
        $messageText = "🥩 *{$branchName}*\n\nTu código de verificación para consultar tus compras es: *{$code}*\n\nPor favor ingresa este código de 4 dígitos en la pantalla para ver tu historial de pedidos.";
    } else {
        $messageText = "🥩 *{$branchName}*\n\nTu código de verificación de pedido es: *{$code}*\n\nPor favor ingresa este código de 4 dígitos en la pantalla para confirmar tu pedido.";
    }

    $sendAttempt = function(string $inst) use ($apiUrl, $apiKey, $cleanPhone, $messageText): ?array {
        $endpoint = $apiUrl . '/message/sendText/' . rawurlencode($inst);
        $data = [
            'number' => $cleanPhone,
            'text' => $messageText
        ];

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'apikey: ' . $apiKey
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $responseData = json_decode((string)$response, true);
        if ($httpCode === 200 || $httpCode === 201 || isset($responseData['key']['id']) || (isset($responseData['status']) && $responseData['status'] === 'PENDING')) {
            return [
                'success' => true,
                'instance' => $inst,
                'msg_id' => (string)($responseData['key']['id'] ?? ''),
                'remote_jid' => (string)($responseData['key']['remoteJid'] ?? ($cleanPhone . '@s.whatsapp.net'))
            ];
        }
        return null;
    };

    // Intentar con la instancia asignada a la sucursal
    $result = $sendAttempt($instance);

    // Si falló y tenemos una instancia default distinta, intentar con el default
    if (!$result && !empty($defaultInstance) && $defaultInstance !== $instance) {
        $result = $sendAttempt($defaultInstance);
    }

    // Si aún falló y la global es distinta, intentar con la global
    if (!$result && !empty($globalFallback) && $globalFallback !== $instance && $globalFallback !== $defaultInstance) {
        $result = $sendAttempt($globalFallback);
    }

    if ($result && !empty($result['success'])) {
        if (!empty($result['msg_id'])) {
            $_SESSION['otp_msg_id'] = $result['msg_id'];
            $_SESSION['otp_remote_jid'] = $result['remote_jid'];
            $_SESSION['otp_instance'] = $result['instance'];
        }
        return true;
    }

    return false;
}

/**
 * Elimina/revoca el mensaje del código OTP de WhatsApp para todos una vez validado
 */
function storefront_revoke_whatsapp_otp(?string $instance = null, ?string $remoteJid = null, ?string $msgId = null): bool
{
    $inst = $instance ?: ($_SESSION['otp_instance'] ?? '');
    $jid = $remoteJid ?: ($_SESSION['otp_remote_jid'] ?? '');
    $id = $msgId ?: ($_SESSION['otp_msg_id'] ?? '');

    if (empty($inst) || empty($id) || empty($jid)) {
        return false;
    }

    $apiUrl = (defined('EVOLUTION_API_URL') && EVOLUTION_API_URL !== '') ? rtrim(EVOLUTION_API_URL, '/') : 'https://wa.abstrings.com';
    $apiKey = (defined('EVOLUTION_API_KEY') && EVOLUTION_API_KEY !== '') ? EVOLUTION_API_KEY : 'CarniceriaCano2026ClaveSegura';

    $endpoint = $apiUrl . '/chat/deleteMessageForEveryone/' . rawurlencode($inst);
    $payload = [
        'id' => $id,
        'remoteJid' => $jid,
        'fromMe' => true
    ];

    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'apikey: ' . $apiKey
    ]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    unset($_SESSION['otp_msg_id'], $_SESSION['otp_remote_jid'], $_SESSION['otp_instance']);
    return ($httpCode === 200 || $httpCode === 201);
}

function storefront_fetch_customer_orders(mysqli $link, string $phone, string $filterRange = 'all'): array
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($cleanPhone) < 10) {
        return [];
    }

    storefront_ensure_order_tables($link);
    $phoneSql = mysqli_real_escape_string($link, $cleanPhone);

    // Filtro por rango de fechas
    $whereDate = "";
    if ($filterRange === 'last_30_days') {
        // Pedidos de los últimos 30 días
        $whereDate = " AND fecha_ingreso >= DATE_SUB(NOW(), INTERVAL 30 DAY) ";
    } elseif ($filterRange === 'current_month') {
        // Pedidos del mes en curso
        $whereDate = " AND fecha_ingreso >= DATE_FORMAT(CURRENT_DATE, '%Y-%m-01') ";
    }

    $sql = "SELECT p.id_pedido, p.cliente_nombre, p.cliente_telefono, p.cliente_email, p.id_sucursal, 
                   p.tipo_entrega, p.direccion_entrega, p.referencias_ubicacion, p.metodo_pago, 
                   p.monto_pago_efectivo, p.notas, p.subtotal, p.total, p.importe_enviado, p.estatus, p.fecha_ingreso,
                   s.desc_sucursal 
            FROM cc_pedidos_web p 
            LEFT JOIN cc_sucursales s ON p.id_sucursal = s.id_sucursal 
            WHERE p.cliente_telefono = '$phoneSql' {$whereDate}
            ORDER BY p.id_pedido DESC";

    $res = mysqli_query($link, $sql);
    if (!$res) {
        return [];
    }

    $orders = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $orderId = (int) $row['id_pedido'];
        $row['items'] = [];

        $itemSql = "SELECT codigo, descripcion, precio_unitario, cantidad, subtotal, comentario 
                    FROM cc_det_pedidos_web 
                    WHERE id_pedido = $orderId 
                    ORDER BY id_detalle ASC";
        $itemRes = mysqli_query($link, $itemSql);
        if ($itemRes) {
            while ($item = mysqli_fetch_assoc($itemRes)) {
                $row['items'][] = $item;
            }
        }

        $orders[] = $row;
    }

    return $orders;
}


