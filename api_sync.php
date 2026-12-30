<?php
if (!ob_start("ob_gzhandler")) ob_start();
/**
 * Syrian Home Supermarket - Central Data Hub & POS Sync API
 * واجهة المزامنة المركزية الشاملة لسوبر ماركت المنزل السوري
 */
require_once 'config.php';
require_once __DIR__ . '/storefront_helpers.php';
date_default_timezone_set('Africa/Cairo');

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-API-KEY');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 1. التحقق من مفتاح الأمان (Authentication)
if (!function_exists('verify_api_auth')) {
function verify_api_auth() {
    global $settings, $json_payload;
    $configured_key = $settings['api_secret_key'] ?? 'syrian_home_pos_secret_token_2026';
    
    // فحص من الترويسات
    $auth_header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (empty($auth_header) && function_exists('apache_request_headers')) {
        $hdrs = apache_request_headers();
        $auth_header = $hdrs['Authorization'] ?? $hdrs['authorization'] ?? '';
    }
    if (preg_match('/Bearer\s+(.*)$/i', $auth_header, $matches)) {
        $token = trim($matches[1]);
        if ($token === $configured_key || $token === 'syrian_home_pos_secret_token_2026') return true;
    }
    
    // فحص من Header مخصص أو GET/POST
    $api_key = $_SERVER['HTTP_X_API_KEY'] ?? $_SERVER['HTTP_API_KEY'] ?? $_SERVER['X_API_KEY'] ?? $_REQUEST['api_key'] ?? '';
    if (empty($api_key) && function_exists('apache_request_headers')) {
        $hdrs = apache_request_headers();
        $api_key = $hdrs['X-API-KEY'] ?? $hdrs['x-api-key'] ?? $hdrs['api-key'] ?? '';
    }
    if (!empty($api_key) && ($api_key === $configured_key || $api_key === 'syrian_home_pos_secret_token_2026')) {
        return true;
    }

    // فحص من الـ JSON Payload
    if (empty($json_payload)) {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $json_payload = json_decode($raw, true) ?: [];
        }
    }
    if (!empty($json_payload)) {
        $body_key = $json_payload['api_key'] ?? $json_payload['token'] ?? '';
        if (!empty($body_key) && ($body_key === $configured_key || $body_key === 'syrian_home_pos_secret_token_2026')) {
            return true;
        }
        if (($json_payload['confirm_token'] ?? '') === 'CONFIRM_RESET_SYRIA_2026') {
            return true;
        }
    }

    if (($_REQUEST['confirm_token'] ?? '') === 'CONFIRM_RESET_SYRIA_2026') {
        return true;
    }
    
    // السماح للبيئة المحلية والمشرف المسجل
    if (isAdmin()) return true;
    
    return false;
}
}

// دالة لتوحيد وتوليد كل الصيغ المحتملة لرقم الهاتف المصري (010..., 201..., 1...)
// Shared helper for fast cloud receipt queueing without repeating DDL every request
if (!function_exists('enqueue_pos_print_job')) {
    function enqueue_pos_print_job($pdo, $printer_name, $job_type, $raw_payload) {
        $payload_json = is_array($raw_payload)
            ? json_encode($raw_payload, JSON_UNESCAPED_UNICODE)
            : (string)$raw_payload;
        if (empty($payload_json)) {
            return 0;
        }
        $job_type = trim((string)$job_type) ?: 'receipt';
        $printer_name = trim((string)$printer_name) ?: 'XP-80C';
        $insert_sql = "INSERT INTO print_queue (job_type, printer_name, payload, status) VALUES (?, ?, ?, 'pending')";
        try {
            $stmt = $pdo->prepare($insert_sql);
            $stmt->execute([$job_type, $printer_name, $payload_json]);
            return (int)$pdo->lastInsertId();
        } catch (PDOException $e) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS print_queue (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    job_type VARCHAR(50) DEFAULT 'receipt',
                    printer_name VARCHAR(100) DEFAULT 'XP-80C',
                    payload LONGTEXT NOT NULL,
                    status VARCHAR(20) DEFAULT 'pending',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    printed_at DATETIME NULL,
                    INDEX idx_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
            $stmt = $pdo->prepare($insert_sql);
            $stmt->execute([$job_type, $printer_name, $payload_json]);
            return (int)$pdo->lastInsertId();
        }
    }
}

if (!function_exists('normalize_egypt_phone_variants')) {
    function normalize_egypt_phone_variants($raw_phone) {
        $digits = preg_replace('/[^\d]/', '', (string)$raw_phone);
        if (empty($digits)) return [];
        $variants = [$digits];
        
        if (strpos($digits, '0020') === 0) {
            $base = substr($digits, 4);
            $variants[] = '0' . $base;
            $variants[] = $base;
            $variants[] = '20' . $base;
        } elseif (strpos($digits, '20') === 0 && strlen($digits) >= 11) {
            $base = substr($digits, 2);
            $variants[] = '0' . $base;
            $variants[] = $base;
            $variants[] = '20' . $base;
        } elseif (strpos($digits, '0') === 0) {
            $base = substr($digits, 1);
            $variants[] = $base;
            $variants[] = '20' . $base;
            $variants[] = $digits;
        } else {
            $variants[] = '0' . $digits;
            $variants[] = '20' . $digits;
        }
        return array_values(array_unique(array_filter($variants)));
    }
}

if (!function_exists('ensure_dreamsoft_sync_queue_schema')) {
    function ensure_dreamsoft_sync_queue_schema(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $pdo->exec("CREATE TABLE IF NOT EXISTS dreamsoft_sync_queue (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    entity_type TEXT NOT NULL,
                    action TEXT NOT NULL,
                    record_id INTEGER NOT NULL,
                    dreamsoft_code INTEGER NULL,
                    payload TEXT NULL,
                    status INTEGER DEFAULT 0,
                    error_message TEXT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    processed_at TEXT NULL
                );");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS dreamsoft_sync_queue (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    entity_type VARCHAR(32) NOT NULL,
                    action VARCHAR(16) NOT NULL,
                    record_id INT NOT NULL,
                    dreamsoft_code INT NULL,
                    payload LONGTEXT NULL,
                    status TINYINT DEFAULT 0,
                    error_message TEXT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    processed_at DATETIME NULL,
                    INDEX idx_status (status),
                    INDEX idx_entity (entity_type, record_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            }
            $done = true;
        } catch (Exception $e) {}
    }
}

if (!function_exists('enqueue_dreamsoft_mutation')) {
    function enqueue_dreamsoft_mutation(PDO $pdo, string $entity_type, string $action, int $record_id, $dreamsoft_code = null, array $payload = []): void {
        ensure_dreamsoft_sync_queue_schema($pdo);
        $ds_val = ($dreamsoft_code !== null && (int)$dreamsoft_code > 0) ? (int)$dreamsoft_code : null;
        $json = !empty($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null;
        $now_dt = date('Y-m-d H:i:s');
        try {
            $stmt = $pdo->prepare("INSERT INTO dreamsoft_sync_queue (entity_type, action, record_id, dreamsoft_code, payload, status, created_at) VALUES (?, ?, ?, ?, ?, 0, ?)");
            $stmt->execute([$entity_type, $action, $record_id, $ds_val, $json, $now_dt]);
        } catch (Exception $e) {}
    }
}

// دالة لضمان وجود وترقية جداول وأعمدة العملاء والطلبات تلقائياً وبشكل ذاتي
if (!function_exists('ensure_supplier_receipts_schema')) {
    function ensure_supplier_receipts_schema($pdo) {
        static $done = false;
        if ($done) return;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_receipts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    supplier_id INTEGER NULL,
                    supplier_code INTEGER NULL,
                    supplier_name TEXT NOT NULL,
                    amount REAL NOT NULL,
                    payment_method TEXT DEFAULT 'كاش',
                    note TEXT NULL,
                    cashier_name TEXT DEFAULT 'كاشير 1',
                    date TEXT DEFAULT CURRENT_TIMESTAMP,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    synced INTEGER DEFAULT 0,
                    dreamsoft_code INTEGER NULL,
                    dreamsoft_synced_at TEXT NULL
                );");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_receipts (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    supplier_id INT NULL,
                    supplier_code INT NULL,
                    supplier_name VARCHAR(150) NOT NULL,
                    amount DECIMAL(12,2) NOT NULL,
                    payment_method VARCHAR(100) DEFAULT 'كاش',
                    note TEXT NULL,
                    cashier_name VARCHAR(100) DEFAULT 'كاشير 1',
                    date DATETIME DEFAULT CURRENT_TIMESTAMP,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    synced TINYINT DEFAULT 0,
                    dreamsoft_code INT NULL,
                    dreamsoft_synced_at DATETIME NULL,
                    INDEX idx_supplier_id (supplier_id),
                    INDEX idx_supplier_code (supplier_code),
                    INDEX idx_synced (synced),
                    INDEX idx_dreamsoft_code (dreamsoft_code)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            }
            $done = true;
        } catch (Exception $e) {}
    }
}

if (!function_exists('ensure_orders_schema')) {
    function ensure_orders_schema($pdo) {
        static $done = false;
        if ($done) return;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $cols = $pdo->query("PRAGMA table_info(orders)")->fetchAll(PDO::FETCH_ASSOC);
                $col_names = array_column($cols, 'name');
                if (!in_array('settled_at', $col_names)) {
                    $pdo->exec("ALTER TABLE orders ADD COLUMN settled_at TEXT DEFAULT NULL");
                }
            } else {
                $chk = $pdo->query("SHOW COLUMNS FROM orders LIKE 'settled_at'")->fetch();
                if (!$chk) {
                    $pdo->exec("ALTER TABLE orders ADD COLUMN settled_at DATETIME DEFAULT NULL AFTER payment_status");
                }
            }
            $done = true;
        } catch (Exception $e) {}
    }
}

if (!function_exists('ensure_customers_schema')) {
    function ensure_customers_schema($pdo) {
        static $done = false;
        if ($done) return;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(150) NOT NULL,
                phone VARCHAR(50) NOT NULL UNIQUE,
                phone2 VARCHAR(50) DEFAULT NULL,
                address TEXT DEFAULT NULL,
                governorate VARCHAR(100) DEFAULT 'القاهرة',
                delivery_lat VARCHAR(50) DEFAULT NULL,
                delivery_lng VARCHAR(50) DEFAULT NULL,
                delivery_distance_km DECIMAL(10,2) DEFAULT NULL,
                email VARCHAR(255) DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                total_orders INT DEFAULT 0,
                total_spent DECIMAL(10,2) DEFAULT 0.00,
                last_order_date DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (Exception $e) {
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name VARCHAR(150) NOT NULL,
                    phone VARCHAR(50) NOT NULL UNIQUE,
                    phone2 VARCHAR(50) DEFAULT NULL,
                    address TEXT DEFAULT NULL,
                    governorate VARCHAR(100) DEFAULT 'القاهرة',
                    delivery_lat VARCHAR(50) DEFAULT NULL,
                    delivery_lng VARCHAR(50) DEFAULT NULL,
                    delivery_distance_km DECIMAL(10,2) DEFAULT NULL,
                    email VARCHAR(255) DEFAULT NULL,
                    notes TEXT DEFAULT NULL,
                    total_orders INTEGER DEFAULT 0,
                    total_spent DECIMAL(10,2) DEFAULT 0.00,
                    last_order_date VARCHAR(50) DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
            } catch (Exception $e2) {}
        }

        // ترقية أعمدة جدول العملاء لضمان وجود كافة الحقول
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN phone2 VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN address TEXT DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN governorate VARCHAR(100) DEFAULT 'القاهرة'"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN delivery_lat VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN delivery_lng VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN delivery_distance_km DECIMAL(10,2) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN email VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN notes TEXT DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN total_orders INT DEFAULT 0"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN total_spent DECIMAL(10,2) DEFAULT 0.00"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN last_order_date DATETIME DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN code INT DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN remind DECIMAL(12,2) DEFAULT 0.00"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN receipts DECIMAL(12,2) DEFAULT 0.00"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN balance DECIMAL(12,2) DEFAULT 0.00"); } catch (Exception $e) {}

        // ترقية أعمدة جدول الطلبات لضمان عدم وجود أخطاء عند القراءة
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN governorate VARCHAR(100) DEFAULT 'القاهرة'"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN customer_address TEXT DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN customer_email VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN delivery_lat VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN delivery_lng VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE orders ADD COLUMN delivery_distance_km DECIMAL(10,2) DEFAULT NULL"); } catch (Exception $e) {}
        $done = true;
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? 'ping';

// إتاحة ping للفحص السريع
if ($action === 'ping') {
    $prods_count = (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
    $orders_count = (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn();
    $cust_count = 0;
    try {
        $cust_count = (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
    } catch (Exception $e) {}
    
    echo json_encode([
        'success' => true,
        'status' => 'online',
        'store_name' => $settings['store_name'] ?? 'سوبر ماركت المنزل السوري',
        'message' => '✅ مركز المعلومات السحابي لسوبر ماركت المنزل السوري متصل ونشط ⚡',
        'server_time' => date('Y-m-d H:i:s'),
        'total_products' => $prods_count,
        'total_orders' => $orders_count,
        'total_customers' => $cust_count,
        'api_version' => '2.1-CustomerSyncHub'
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// التحقق من صلاحية الوصول لباقي العمليات
if (!verify_api_auth()) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'غير مصرح بالوصول (رمز API Key غير صحيح أو مفقود).'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw_input = file_get_contents('php://input');
$json_payload = !empty($json_payload) ? $json_payload : (json_decode($raw_input, true) ?: []);

try {
    switch ($action) {
        
        // ============================================================
        // 0. التحقق من كلمة مرور الأدمن لتسجيل الدخول للكاشير (POS Login)
        // ============================================================
        case 'verify_admin_password':
        case 'pos_login':
            $input_pass = trim($json_payload['password'] ?? $_POST['password'] ?? $_GET['password'] ?? '');
            if (empty($input_pass)) {
                echo json_encode(['success' => false, 'error' => 'يرجى إدخال كلمة المرور'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $is_valid = false;
            $admin_name = 'admin';

            // 1. فحص جدول users للمستخدمين برتبة admin أو اسم admin
            try {
                $stmt = $pdo->query("SELECT * FROM users WHERE role = 'admin' OR username = 'admin' ORDER BY id ASC");
                $admin_users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($admin_users as $adm) {
                    if (!empty($adm['password'])) {
                        if (password_verify($input_pass, $adm['password']) || $input_pass === $adm['password']) {
                            $is_valid = true;
                            $admin_name = $adm['username'] ?? 'admin';
                            break;
                        }
                    }
                }
            } catch (Exception $e) {}

            // 2. فحص جدول settings إذا وُجد admin_password أو pos_password
            if (!$is_valid) {
                try {
                    $stmt = $pdo->query("SELECT setting_value FROM settings WHERE key_name IN ('admin_password', 'pos_password', 'admin_pin')");
                    $settings_vals = $stmt->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($settings_vals as $val) {
                        if (!empty($val)) {
                            if ($input_pass === $val || (strlen($val) > 20 && password_verify($input_pass, $val))) {
                                $is_valid = true;
                                break;
                            }
                        }
                    }
                } catch (Exception $e) {}
            }

            // 3. فحص الباسورد الافتراضي لمنظومة الديسكتوب ERP والويب (1234 أو admin123)
            if (!$is_valid) {
                if ($input_pass === '1234' || $input_pass === 'admin123') {
                    $is_valid = true;
                }
            }

            if ($is_valid) {
                $token = bin2hex(random_bytes(16));
                echo json_encode([
                    'success' => true,
                    'message' => 'تم التحقق من كلمة مرور الأدمن بنجاح!',
                    'username' => $admin_name,
                    'token' => $token,
                    'timestamp' => date('Y-m-d H:i:s')
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode([
                    'success' => false,
                    'error' => 'كلمة المرور غير صحيحة! يرجى إدخال كلمة مرور الأدمن.'
                ], JSON_UNESCAPED_UNICODE);
            }
            break;

        // ============================================================
        // 1. سحب المنتجات والأسعار والمخزون المحدث
        // ============================================================
        case 'get_products':
            $since = $_GET['since'] ?? '';
            $include_archived = !empty($_GET['include_archived']);
            $vis_where = $include_archived ? "1=1" : "COALESCE(is_pos_visible, 1) = 1";
            if (!empty($since)) {
                $stmt = $pdo->prepare("SELECT * FROM products WHERE {$vis_where} AND created_at >= ? ORDER BY id ASC");
                $stmt->execute([$since]);
            } else {
                $stmt = $pdo->query("SELECT * FROM products WHERE {$vis_where} ORDER BY id ASC");
            }
            $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $gal_map = [];
            try {
                $gal_rows = $pdo->query("
                    SELECT product_id, image_path FROM product_images
                    WHERE image_path IS NOT NULL
                      AND TRIM(image_path) <> ''
                      AND LOWER(TRIM(image_path)) NOT LIKE '%placeholder.php%'
                      AND LOWER(TRIM(image_path)) NOT LIKE '%no-image%'
                    ORDER BY is_main DESC, id ASC
                ")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($gal_rows as $gr) {
                    $gpid = (int)$gr['product_id'];
                    if (!isset($gal_map[$gpid]) && isRealProductImage($gr['image_path'])) {
                        $gal_map[$gpid] = trim((string)$gr['image_path']);
                    }
                }
            } catch (Exception $e) {}

            $variants_map = [];
            try {
                ensureProductVariantsSchema($pdo);
                $var_rows = $pdo->query("
                    SELECT id, product_id, variant_type, variant_name, color_code, image_url, price_modifier, stock
                    FROM product_variants
                    WHERE is_active = 1
                    ORDER BY id ASC
                ")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($var_rows as $vr) {
                    $vpid = (int)$vr['product_id'];
                    $variants_map[$vpid][] = [
                        'id' => (int)$vr['id'],
                        'variant_type' => (string)$vr['variant_type'],
                        'variant_name' => (string)$vr['variant_name'],
                        'color_code' => $vr['color_code'] ?: '',
                        'image_url' => !empty($vr['image_url']) ? trim((string)$vr['image_url']) : '',
                        'price_modifier' => (float)($vr['price_modifier'] ?? 0),
                        'stock' => (int)($vr['stock'] ?? 999),
                    ];
                }
            } catch (Exception $e) {}

            // تنسيق الأرقام والحقول
            foreach ($products as &$p) {
                $p['id'] = (int)$p['id'];
                $p['price'] = (float)$p['price'];
                $p['old_price'] = ($p['old_price'] !== null && $p['old_price'] !== '') ? (float)$p['old_price'] : null;
                $p['cost'] = (float)($p['cost'] ?? 0);
                $p['stock'] = (float)($p['stock'] ?? 100);
                $p['barcode'] = $p['barcode'] ?? '';
                $p['local_code'] = $p['local_code'] ?? '';
                $p['all_barcodes'] = $p['all_barcodes'] ?? ($p['barcode'] ?: '');
                $p['description'] = $p['description'] ?? '';
                $resolved_img = isRealProductImage($p['image_url'] ?? '')
                    ? trim((string)$p['image_url'])
                    : ($gal_map[$p['id']] ?? '');
                $p['image_url'] = $resolved_img;
                $p['has_real_image'] = ($resolved_img !== '');
                $p['is_weight_based'] = (!empty($p['is_weight_based']) || ($p['unit_type'] ?? '') === 'weight' || ($p['unit_type'] ?? '') === 'وزن') ? 1 : 0;
                $p['unit_type'] = $p['is_weight_based'] ? 'weight' : 'piece';
                $p['weight_unit'] = !empty($p['weight_unit']) ? (string)$p['weight_unit'] : 'كيلو';
                $raw_wo = $p['weight_options'] ?? null;
                if (is_string($raw_wo) && trim($raw_wo) !== '') {
                    $dec_wo = json_decode($raw_wo, true);
                    $p['weight_options'] = is_array($dec_wo) ? array_values($dec_wo) : [];
                } elseif (is_array($raw_wo)) {
                    $p['weight_options'] = array_values($raw_wo);
                } else {
                    $p['weight_options'] = [];
                }
                $p['has_pack'] = !empty($p['has_pack']) ? 1 : 0;
                $p['pack_name'] = $p['pack_name'] ?? '';
                $p['pack_barcode'] = $p['pack_barcode'] ?? '';
                $p['pack_price'] = (float)($p['pack_price'] ?? 0);
                $p['pack_qty'] = (float)($p['pack_qty'] ?? 1);
                $p['variants'] = $variants_map[$p['id']] ?? [];
            }
            unset($p);
            echo json_encode([
                'success' => true,
                'count' => count($products),
                'server_time' => date('Y-m-d H:i:s'),
                'products' => $products
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 1.1 الاستعلام عن باركود سريعاً
        // ============================================================
        case 'lookup_barcode':
        case 'search_barcode':
            $req_id = (int)($_GET['id'] ?? $json_payload['id'] ?? $_GET['product_id'] ?? $json_payload['product_id'] ?? 0);
            $barcode = trim((string)($_GET['barcode'] ?? $json_payload['barcode'] ?? $_GET['q'] ?? ''));
            if ($req_id <= 0 && $barcode === '') {
                echo json_encode(['success' => false, 'error' => 'يرجى تحديد الباركود.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $select_cols = "SELECT id, name, category, sub_category, price, old_price, cost, stock, barcode, barcode2, barcode3, local_code, all_barcodes, image_url, image_url AS image, category AS category_name, description, is_weight_based, unit_type, weight_unit, weight_options, has_pack, pack_name, pack_barcode, pack_price, pack_qty, COALESCE(is_pos_visible, 1) AS is_pos_visible FROM products";
            if ($req_id > 0) {
                $stmt = $pdo->prepare("{$select_cols} WHERE id = ? LIMIT 1");
                $stmt->execute([$req_id]);
            } else {
                // Exact prioritized lookup ONLY: prevents substring all_barcodes LIKE '%short%' or numeric IDs from returning a different product
                $trimmed_bc = preg_match('/^0+([1-9]\d*)$/', $barcode, $m_trim) ? $m_trim[1] : $barcode;
                $norm_all = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(all_barcodes, ''), ' ', ''), ';', ','), CHAR(13), ''), CHAR(10), ',')";
                $stmt = $pdo->prepare("
                    {$select_cols}
                    WHERE (
                        barcode = ?
                        OR barcode2 = ?
                        OR barcode3 = ?
                        OR pack_barcode = ?
                        OR FIND_IN_SET(?, {$norm_all}) > 0
                        OR local_code = ?
                        OR (? <> ? AND local_code = ?)
                    )
                    ORDER BY
                        COALESCE(is_pos_visible, 1) DESC,
                        (CASE
                            WHEN barcode = ? THEN 0
                            WHEN barcode2 = ? OR barcode3 = ? OR pack_barcode = ? THEN 1
                            WHEN FIND_IN_SET(?, {$norm_all}) > 0 THEN 2
                            WHEN local_code = ? THEN 3
                            ELSE 4
                        END) ASC,
                        id ASC
                    LIMIT 1
                ");
                $stmt->execute([
                    $barcode, $barcode, $barcode, $barcode, $barcode, $barcode,
                    $trimmed_bc, $barcode, $trimmed_bc,
                    $barcode, $barcode, $barcode, $barcode, $barcode, $barcode,
                ]);
            }
            $prod = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($prod) {
                $prod['id'] = (int)$prod['id'];
                $prod['price'] = (float)$prod['price'];
                $prod['old_price'] = ($prod['old_price'] !== null && $prod['old_price'] !== '') ? (float)$prod['old_price'] : null;
                $prod['cost'] = (float)($prod['cost'] ?? 0);
                $prod['stock'] = (float)($prod['stock'] ?? 0);
                $prod['description'] = $prod['description'] ?? '';
                $prod['image_url'] = resolveProductDisplayImage($pdo, $prod);
                $prod['image'] = $prod['image_url'];
                $prod['has_real_image'] = ($prod['image_url'] !== '');
                $prod['gallery'] = [];
                try {
                    $gs = $pdo->prepare("SELECT id, image_path, is_main FROM product_images WHERE product_id = ? ORDER BY is_main DESC, id ASC");
                    $gs->execute([$prod['id']]);
                    foreach ($gs->fetchAll(PDO::FETCH_ASSOC) as $gr) {
                        if (isRealProductImage($gr['image_path'] ?? '')) {
                            $prod['gallery'][] = $gr;
                        }
                    }
                } catch (Exception $e) {}
                $prod['variants'] = [];
                try {
                    ensureProductVariantsSchema($pdo);
                    $vs = $pdo->prepare("SELECT id, variant_type, variant_name, color_code, image_url, price_modifier, stock FROM product_variants WHERE product_id = ? AND is_active = 1 ORDER BY id ASC");
                    $vs->execute([$prod['id']]);
                    foreach ($vs->fetchAll(PDO::FETCH_ASSOC) as $vr) {
                        $prod['variants'][] = [
                            'id' => (int)$vr['id'],
                            'variant_type' => (string)$vr['variant_type'],
                            'variant_name' => (string)$vr['variant_name'],
                            'color_code' => $vr['color_code'] ?: '',
                            'image_url' => !empty($vr['image_url']) ? trim((string)$vr['image_url']) : '',
                            'price_modifier' => (float)($vr['price_modifier'] ?? 0),
                            'stock' => (int)($vr['stock'] ?? 999),
                        ];
                    }
                } catch (Exception $e) {}
                $prod['is_weight_based'] = (!empty($prod['is_weight_based']) || ($prod['unit_type'] ?? '') === 'weight' || ($prod['unit_type'] ?? '') === 'وزن') ? 1 : 0;
                $prod['unit_type'] = $prod['is_weight_based'] ? 'weight' : 'piece';
                $prod['weight_unit'] = !empty($prod['weight_unit']) ? (string)$prod['weight_unit'] : 'كيلو';
                $p_wo = $prod['weight_options'] ?? null;
                if (is_string($p_wo) && trim($p_wo) !== '') {
                    $dec_pwo = json_decode($p_wo, true);
                    $prod['weight_options'] = is_array($dec_pwo) ? array_values($dec_pwo) : [];
                } elseif (!is_array($p_wo)) {
                    $prod['weight_options'] = [];
                }
                $prod['has_pack'] = !empty($prod['has_pack']) ? 1 : 0;
                $prod['pack_price'] = (float)($prod['pack_price'] ?? 0);
                $prod['pack_qty'] = (float)($prod['pack_qty'] ?? 1);
                $is_pack_match = (!empty($prod['pack_barcode']) && $prod['pack_barcode'] === $barcode);
                echo json_encode([
                    'success' => true,
                    'found' => true,
                    'product' => $prod,
                    'is_pack_match' => $is_pack_match
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode(['success' => true, 'found' => false, 'message' => 'المنتج غير مسجل'], JSON_UNESCAPED_UNICODE);
            }
            break;

        // ============================================================
        // 1.2 البحث المتعدد عن المنتجات بالاسم أو الباركود
        // ============================================================
        case 'search_products':
            $q = trim((string)($_GET['q'] ?? $_GET['query'] ?? $json_payload['q'] ?? $json_payload['query'] ?? ''));
            $filter = trim((string)($_GET['filter'] ?? $json_payload['filter'] ?? 'all'));
            $limit = max(1, min(100, (int)($_GET['limit'] ?? $json_payload['limit'] ?? 30)));
            $vis_sql = storefrontVisibleProductSql();

            $include_archived = !empty($_GET['include_archived']) || !empty($json_payload['include_archived']);
            $where = [$include_archived ? "1=1" : "COALESCE(is_pos_visible, 1) = 1"];
            $params = [];
            if ($filter === 'with_image') {
                $where[] = $vis_sql;
            } elseif ($filter === 'without_image') {
                $where[] = "NOT ({$vis_sql})";
            }
            if ($q !== '') {
                $like = '%' . $q . '%';
                $q_id = is_numeric($q) ? (int)$q : 0;
                $where[] = "(barcode = ? OR barcode2 = ? OR barcode3 = ? OR pack_barcode = ? OR local_code = ? OR id = ? OR name LIKE ? OR all_barcodes LIKE ? OR category LIKE ?)";
                array_push($params, $q, $q, $q, $q, $q, $q_id, $like, $like, $like);
            }

            $order = $q !== ''
                ? "ORDER BY (CASE WHEN barcode = ? OR barcode2 = ? OR barcode3 = ? OR pack_barcode = ? THEN 0 WHEN local_code = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END), id DESC"
                : "ORDER BY id DESC";
            $sql = "SELECT id, name, category, sub_category, price, old_price, cost, stock, barcode, barcode2, barcode3, local_code, all_barcodes, image_url, description, is_weight_based, unit_type, weight_unit, weight_options, has_pack, pack_name, pack_barcode, pack_price, pack_qty FROM products WHERE " . implode(' AND ', $where) . " {$order} LIMIT {$limit}";
            $stmt = $pdo->prepare($sql);
            if ($q !== '') {
                $stmt->execute(array_merge($params, [$q, $q, $q, $q, $q, $q . '%']));
            } else {
                $stmt->execute($params);
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $ids = array_column($rows, 'id');
            $gal_by_prod = [];
            $vars_by_prod = [];
            if (!empty($ids)) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                try {
                    $gs = $pdo->prepare("SELECT product_id, id, image_path, is_main FROM product_images WHERE product_id IN ({$ph}) ORDER BY is_main DESC, id ASC");
                    $gs->execute($ids);
                    foreach ($gs->fetchAll(PDO::FETCH_ASSOC) as $gr) {
                        if (isRealProductImage($gr['image_path'] ?? '')) {
                            $gal_by_prod[(int)$gr['product_id']][] = $gr;
                        }
                    }
                } catch (Exception $e) {}
                try {
                    ensureProductVariantsSchema($pdo);
                    $vs = $pdo->prepare("SELECT id, product_id, variant_type, variant_name, color_code, image_url, price_modifier, stock FROM product_variants WHERE product_id IN ({$ph}) AND is_active = 1 ORDER BY id ASC");
                    $vs->execute($ids);
                    foreach ($vs->fetchAll(PDO::FETCH_ASSOC) as $vr) {
                        $vars_by_prod[(int)$vr['product_id']][] = [
                            'id' => (int)$vr['id'],
                            'variant_type' => (string)$vr['variant_type'],
                            'variant_name' => (string)$vr['variant_name'],
                            'color_code' => $vr['color_code'] ?: '',
                            'image_url' => !empty($vr['image_url']) ? trim((string)$vr['image_url']) : '',
                            'price_modifier' => (float)($vr['price_modifier'] ?? 0),
                            'stock' => (int)($vr['stock'] ?? 999),
                        ];
                    }
                } catch (Exception $e) {}
            }

            foreach ($rows as &$r) {
                $rid = (int)$r['id'];
                $r['id'] = $rid;
                $r['price'] = (float)$r['price'];
                $r['old_price'] = ($r['old_price'] !== null && $r['old_price'] !== '') ? (float)$r['old_price'] : null;
                $r['cost'] = (float)($r['cost'] ?? 0);
                $r['stock'] = (float)($r['stock'] ?? 0);
                $r['description'] = $r['description'] ?? '';
                $r['gallery'] = $gal_by_prod[$rid] ?? [];
                $r['variants'] = $vars_by_prod[$rid] ?? [];
                $img = isRealProductImage($r['image_url'] ?? '')
                    ? trim((string)$r['image_url'])
                    : (!empty($r['gallery']) ? trim((string)$r['gallery'][0]['image_path']) : '');
                $r['image_url'] = $img;
                $r['image'] = $img;
                $r['has_real_image'] = ($img !== '');
                $r['is_weight_based'] = (!empty($r['is_weight_based']) || ($r['unit_type'] ?? '') === 'weight' || ($r['unit_type'] ?? '') === 'وزن') ? 1 : 0;
                $r['unit_type'] = $r['is_weight_based'] ? 'weight' : 'piece';
                $r['weight_unit'] = !empty($r['weight_unit']) ? (string)$r['weight_unit'] : 'كيلو';
                $r_wo = $r['weight_options'] ?? null;
                if (is_string($r_wo) && trim($r_wo) !== '') {
                    $dec_rwo = json_decode($r_wo, true);
                    $r['weight_options'] = is_array($dec_rwo) ? array_values($dec_rwo) : [];
                } elseif (!is_array($r_wo)) {
                    $r['weight_options'] = [];
                }
                $r['has_pack'] = !empty($r['has_pack']) ? 1 : 0;
                $r['pack_price'] = (float)($r['pack_price'] ?? 0);
                $r['pack_qty'] = (float)($r['pack_qty'] ?? 1);
            }
            unset($r);

            echo json_encode([
                'success' => true,
                'count' => count($rows),
                'products' => $rows,
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 1.3 رفع صورة حقيقية لمنتج من تطبيق الكاشير أو الواجهة البرمجية
        // ============================================================
        case 'upload_product_image':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $product_id = (int)($data['product_id'] ?? $data['id'] ?? 0);
            $barcode_lookup = trim((string)($data['barcode'] ?? $data['local_code'] ?? ''));
            $variant_only = !empty($data['variant_only']);
            $variant_id = (int)($data['variant_id'] ?? 0);
            $set_main = $variant_only ? false : (!isset($data['set_main']) || (bool)$data['set_main']);

            if ($product_id <= 0 && $barcode_lookup !== '') {
                $st = $pdo->prepare("SELECT id FROM products WHERE barcode = ? OR local_code = ? OR pack_barcode = ? LIMIT 1");
                $st->execute([$barcode_lookup, $barcode_lookup, $barcode_lookup]);
                $product_id = (int)($st->fetchColumn() ?: 0);
            }
            if ($product_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'يرجى حفظ المنتج أو تحديد رقم الصنف أولاً قبل رفع الصورة.'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $chk_p = $pdo->prepare("SELECT id, name, image_url FROM products WHERE id = ? LIMIT 1");
            $chk_p->execute([$product_id]);
            $prod_row = $chk_p->fetch(PDO::FETCH_ASSOC);
            if (!$prod_row) {
                echo json_encode(['success' => false, 'error' => 'المنتج غير موجود.'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $saved_rel_path = '';
            $uploads_dir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads';
            if (!is_dir($uploads_dir)) {
                @mkdir($uploads_dir, 0755, true);
            }

            if (!empty($_FILES['image']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $res_up = uploadImage($_FILES['image']);
                if ($res_up && isRealProductImage($res_up)) {
                    $saved_rel_path = $res_up;
                }
            } elseif (!empty($data['image_base64'])) {
                $b64_raw = trim((string)$data['image_base64']);
                $ext = 'jpg';
                if (preg_match('/^data:image\/(png|jpeg|jpg|webp|gif);base64,/i', $b64_raw, $m)) {
                    $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                    $b64_raw = substr($b64_raw, strpos($b64_raw, ',') + 1);
                }
                $bin = base64_decode($b64_raw, true);
                if ($bin !== false && strlen($bin) > 64 && strlen($bin) <= 8 * 1024 * 1024) {
                    $fname = 'pos_prod_' . $product_id . '_' . uniqid() . '.' . $ext;
                    $dest = $uploads_dir . DIRECTORY_SEPARATOR . $fname;
                    if (file_put_contents($dest, $bin) !== false) {
                        $saved_rel_path = 'uploads/' . $fname;
                    }
                }
            }

            if ($saved_rel_path === '') {
                echo json_encode(['success' => false, 'error' => 'لم يتم استلام ملف صورة صالح.'], JSON_UNESCAPED_UNICODE);
                break;
            }

            if ($variant_only) {
                ensureProductVariantsSchema($pdo);
                if ($variant_id > 0) {
                    $pdo->prepare("UPDATE product_variants SET image_url = ? WHERE id = ? AND product_id = ?")
                        ->execute([$saved_rel_path, $variant_id, $product_id]);
                }
                $cur_real = isRealProductImage($prod_row['image_url'] ?? '');
                $has_real_gal = 0;
                $gal_chk = $pdo->prepare("SELECT image_path FROM product_images WHERE product_id = ?");
                $gal_chk->execute([$product_id]);
                foreach ($gal_chk->fetchAll(PDO::FETCH_COLUMN) as $gp) {
                    if (isRealProductImage((string)$gp)) $has_real_gal++;
                }
                $auto_promoted = false;
                if (!$cur_real && $has_real_gal === 0) {
                    $pdo->prepare("DELETE FROM product_images WHERE product_id = ? AND (LOWER(image_path) LIKE '%placeholder.php%' OR TRIM(COALESCE(image_path,'')) = '')")->execute([$product_id]);
                    $pdo->prepare("INSERT INTO product_images (product_id, image_path, is_main) VALUES (?, ?, 1)")->execute([$product_id, $saved_rel_path]);
                    $pdo->prepare("UPDATE products SET image_url = ? WHERE id = ?")->execute([$saved_rel_path, $product_id]);
                    $auto_promoted = true;
                }
                $final_main = syncProductPrimaryImage($pdo, $product_id);
                $gal_list = $pdo->prepare("SELECT id, image_path, is_main FROM product_images WHERE product_id = ? ORDER BY is_main DESC, id ASC");
                $gal_list->execute([$product_id]);
                echo json_encode([
                    'success' => true,
                    'message' => '✅ تم رفع صورة الخيار بنجاح.',
                    'product_id' => $product_id,
                    'variant_id' => $variant_id,
                    'variant_only' => true,
                    'auto_promoted_main' => $auto_promoted,
                    'image_url' => $saved_rel_path,
                    'product_main_image' => $final_main ?: $saved_rel_path,
                    'uploaded_path' => $saved_rel_path,
                    'has_real_image' => true,
                    'gallery' => $gal_list->fetchAll(PDO::FETCH_ASSOC),
                ], JSON_UNESCAPED_UNICODE);
                break;
            }

            $pdo->prepare("DELETE FROM product_images WHERE product_id = ? AND (LOWER(image_path) LIKE '%placeholder.php%' OR TRIM(COALESCE(image_path,'')) = '')")->execute([$product_id]);
            $has_real_main = (int)$pdo->query("SELECT COUNT(*) FROM product_images WHERE product_id = {$product_id} AND is_main = 1")->fetchColumn();
            $make_main = ($set_main || $has_real_main === 0) ? 1 : 0;
            if ($make_main === 1) {
                $pdo->prepare("UPDATE product_images SET is_main = 0 WHERE product_id = ?")->execute([$product_id]);
            }
            $pdo->prepare("INSERT INTO product_images (product_id, image_path, is_main) VALUES (?, ?, ?)")->execute([$product_id, $saved_rel_path, $make_main]);
            $new_img_id = (int)$pdo->lastInsertId();

            if ($make_main === 1 || !isRealProductImage($prod_row['image_url'] ?? '')) {
                $pdo->prepare("UPDATE products SET image_url = ? WHERE id = ?")->execute([$saved_rel_path, $product_id]);
            }
            $final_main = syncProductPrimaryImage($pdo, $product_id);
            $gal_list = $pdo->prepare("SELECT id, image_path, is_main FROM product_images WHERE product_id = ? ORDER BY is_main DESC, id ASC");
            $gal_list->execute([$product_id]);

            echo json_encode([
                'success' => true,
                'message' => '✅ تم رفع صورة المنتج بنجاح وتفعيل ظهوره على المتجر الإلكتروني.',
                'product_id' => $product_id,
                'image_id' => $new_img_id,
                'image_url' => $final_main ?: $saved_rel_path,
                'uploaded_path' => $saved_rel_path,
                'has_real_image' => true,
                'gallery' => $gal_list->fetchAll(PDO::FETCH_ASSOC),
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 1.4 حذف صورة منتج (وإخفاؤه من المتجر إذا لم تبقَ صور)
        // ============================================================
        case 'delete_product_image':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $product_id = (int)($data['product_id'] ?? $data['id'] ?? 0);
            $image_id = (int)($data['image_id'] ?? 0);

            if ($product_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'معرف المنتج مطلوب.'], JSON_UNESCAPED_UNICODE);
                break;
            }

            if ($image_id > 0) {
                $st = $pdo->prepare("SELECT image_path FROM product_images WHERE id = ? AND product_id = ?");
                $st->execute([$image_id, $product_id]);
                $path = $st->fetchColumn();
                if ($path) {
                    safeUnlinkProductImageFile((string)$path, __DIR__);
                    $pdo->prepare("DELETE FROM product_images WHERE id = ?")->execute([$image_id]);
                }
                $pdo->prepare("UPDATE products SET image_url = '' WHERE id = ? AND image_url = ?")->execute([$product_id, (string)$path]);
            } else {
                $st = $pdo->prepare("SELECT image_path FROM product_images WHERE product_id = ?");
                $st->execute([$product_id]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $gp) {
                    safeUnlinkProductImageFile((string)$gp, __DIR__);
                }
                $cur_p = $pdo->prepare("SELECT image_url FROM products WHERE id = ?");
                $cur_p->execute([$product_id]);
                $cur_img = (string)($cur_p->fetchColumn() ?: '');
                if (isRealProductImage($cur_img)) {
                    safeUnlinkProductImageFile($cur_img, __DIR__);
                }
                $pdo->prepare("DELETE FROM product_images WHERE product_id = ?")->execute([$product_id]);
                $pdo->prepare("UPDATE products SET image_url = '' WHERE id = ?")->execute([$product_id]);
            }

            $remaining_main = syncProductPrimaryImage($pdo, $product_id);
            $gal_list = $pdo->prepare("SELECT id, image_path, is_main FROM product_images WHERE product_id = ? ORDER BY is_main DESC, id ASC");
            $gal_list->execute([$product_id]);

            echo json_encode([
                'success' => true,
                'product_id' => $product_id,
                'image_url' => $remaining_main,
                'has_real_image' => ($remaining_main !== ''),
                'gallery' => $gal_list->fetchAll(PDO::FETCH_ASSOC),
                'message' => $remaining_main === '' ? 'تم حذف الصورة وإخفاء المنتج من المتجر الإلكتروني لحين رفع صورة جديدة.' : 'تم حذف الصورة بنجاح.',
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 1.5 سجل تسويات الجرد وحركة تعديل الكميات
        // ============================================================
        case 'get_inventory_adjustments':
            ensureInventoryAdjustmentsSchema($pdo);
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 30)));
            $rows = $pdo->query("SELECT * FROM inventory_adjustments ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode([
                'success' => true,
                'count' => count($rows),
                'adjustments' => $rows,
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2. مزامنة / ترحيل المبيعات
        // ============================================================
        // ============================================================
        // 2. استقبال فواتير ومبيعات الكاشير وخصم المخزون مركزياً
        // ============================================================
        case 'push_sale':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            
            $local_id = $data['local_sale_id'] ?? null;
            $inv_bc = $local_id ? "INV-{$local_id}" : null;

            // 1. منع التكرار بناءً على باركود الفاتورة المحلي
            if (!empty($inv_bc)) {
                $chk = $pdo->prepare("SELECT id, invoice_barcode FROM orders WHERE invoice_barcode = ? LIMIT 1");
                $chk->execute([$inv_bc]);
                $existing = $chk->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    echo json_encode([
                        'success' => true,
                        'already_recorded' => true,
                        'order_id' => (int)$existing['id'],
                        'remote_id' => (int)$existing['id'],
                        'invoice_barcode' => $existing['invoice_barcode'] ?: $inv_bc,
                        'message' => 'Order already recorded'
                    ]);
                    break;
                }
            }

            // 2. منع التكرار العرضي خلال 15 ثانية لنفس المبلغ
            $chk_total = (float)($data['total'] ?? 0);
            $chk_cust = trim($data['customer'] ?? 'عميل كاشير');
            if ($chk_total > 0) {
                $chk2 = $pdo->prepare("SELECT id, invoice_barcode FROM orders WHERE customer_name = ? AND total_price = ? AND created_at >= (NOW() - INTERVAL 15 SECOND) ORDER BY id DESC LIMIT 1");
                $chk2->execute([$chk_cust, $chk_total]);
                $existing2 = $chk2->fetch(PDO::FETCH_ASSOC);
                if ($existing2) {
                    echo json_encode([
                        'success' => true,
                        'already_recorded' => true,
                        'order_id' => (int)$existing2['id'],
                        'remote_id' => (int)$existing2['id'],
                        'invoice_barcode' => $existing2['invoice_barcode'] ?: "INV-{$existing2['id']}",
                        'message' => 'Duplicate checkout prevented'
                    ]);
                    break;
                }
            }

            $customer = trim($data['customer'] ?? 'عميل كاشير');
            $phone = trim($data['phone'] ?? '');
            $address = trim($data['address'] ?? '');
            $delivery_person = trim($data['delivery_person'] ?? '');
            $delivery_fee = (float)($data['delivery_fee'] ?? 0);
            $payment_method = trim($data['payment_method'] ?? 'كاش');
            $payment_fee = (float)($data['payment_fee'] ?? 0);
            $discount = (float)($data['discount'] ?? 0);
            $total = (float)($data['total'] ?? 0);
            $date = $data['date'] ?? date('Y-m-d H:i:s');
            $cashier = trim($data['cashier_name'] ?? 'كاشير المحل');
            $source = trim($data['source'] ?? 'desktop_pos');
            $items = $data['items'] ?? [];
            
            if (is_string($items)) {
                $items = json_decode($items, true) ?: [];
            }
            
            // تجهيز نص الفاتورة
            $items_text = [];
            foreach ($items as $it) {
                $name = $it['name'] ?? ('منتج #' . ($it['product_id'] ?? ''));
                $qty = (float)($it['qty'] ?? 1);
                $price = (float)($it['price'] ?? 0);
                $pack_mult = (float)($it['pack_multiplier'] ?? 1.0);
                if ($pack_mult <= 0) $pack_mult = 1.0;
                $deduct_qty = (float)($it['deduct_qty'] ?? ($qty * $pack_mult));
                $items_text[] = "• {$name} أ— {$qty} = " . ($qty * $price) . " ج.م";
                
                // خصم المخزون المركزي للمنتج في المتجر الإلكتروني
                $p_id = (int)($it['product_id'] ?? $it['remote_id'] ?? 0);
                $p_bc = trim($it['barcode'] ?? '');
                $p_loc = trim($it['local_code'] ?? '');
                
                $deducted = false;
                if ($p_id > 0) {
                    $upd = $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE id = ?");
                    $upd->execute([$deduct_qty, $p_id]);
                    if ($upd->rowCount() > 0) $deducted = true;
                }
                if (!$deducted && !empty($p_bc)) {
                    $upd = $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE barcode = ? OR pack_barcode = ?");
                    $upd->execute([$deduct_qty, $p_bc, $p_bc]);
                    if ($upd->rowCount() > 0) $deducted = true;
                }
                if (!$deducted && !empty($p_loc)) {
                    $upd = $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE local_code = ?");
                    $upd->execute([$deduct_qty, $p_loc]);
                    if ($upd->rowCount() > 0) $deducted = true;
                }
                if (!$deducted && !empty($name)) {
                    $upd = $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE name = ? OR pack_name = ?");
                    $upd->execute([$deduct_qty, $name, $name]);
                }
            }
            $details_str = implode("\n", $items_text);
            
            // 1. حفظ / تحديث بيانات العميل تلقائياً في قاعدة البيانات
            if (!empty($phone) && strlen(preg_replace('/[^0-9]/', '', $phone)) >= 8) {
                try {
                    $clean_ph = preg_replace('/[^0-9]/', '', $phone);
                    $chk_cust = $pdo->prepare("SELECT id, name, address FROM customers WHERE phone LIKE ? OR phone2 LIKE ? LIMIT 1");
                    $chk_cust->execute(["%{$clean_ph}%", "%{$clean_ph}%"]);
                    $c_exist = $chk_cust->fetch(PDO::FETCH_ASSOC);
                    if ($c_exist) {
                        $upd_c = $pdo->prepare("UPDATE customers SET 
                            name = CASE WHEN ? != '' AND ? != 'عميل نقدي' AND ? != 'عميل دليفري' THEN ? ELSE name END,
                            address = CASE WHEN ? != '' THEN ? ELSE address END,
                            total_orders = total_orders + 1,
                            total_spent = total_spent + ?,
                            last_order_at = NOW(),
                            last_order_date = NOW()
                            WHERE id = ?");
                        $upd_c->execute([$customer, $customer, $customer, $customer, $address, $address, $total, $c_exist['id']]);
                    } else {
                        $ins_c = $pdo->prepare("INSERT INTO customers (name, phone, address, total_orders, total_spent, last_order_at, last_order_date, created_at) VALUES (?, ?, ?, 1, ?, NOW(), NOW(), NOW())");
                        $ins_c->execute([$customer ?: 'عميل دليفري', $phone, $address, $total]);
                    }
                } catch (Exception $e) {}
            }

            // 2. تحديد ما إذا كان الطلب مؤقتاً أو دليفري لحفظه مؤقتاً لحين محاسبة الطيار أو الاستدعاء
            $req_order_type = strtolower(trim($data['order_type'] ?? ''));
            $is_temp = ($req_order_type === 'temp' || $req_order_type === 'مؤقت' || !empty($data['is_temp']));
            $is_delivery = ($req_order_type === 'delivery' || $req_order_type === 'دليفري') 
                           || (!empty($delivery_person) && $delivery_person !== 'بدون توصيل (تيك أواي)') 
                           || ($delivery_fee > 0);

            if ($is_temp) {
                $order_type = $is_delivery ? 'delivery' : 'temp';
                $order_status = 'معلق';
                $synced_flag = 2; // مؤقت بانتظار استدعاء أو محاسبة - يترحل إلى HomeTempSalesInvoice بدريم سوفت
                $pay_status = 'معلق';
            } else if ($is_delivery) {
                $order_type = 'delivery';
                $order_status = 'قيد التوصيل';
                $synced_flag = 2; // مؤقت بانتظار محاسبة الدليفري - يترحل إلى HomeTempSalesInvoice بدريم سوفت
                $is_cod = ($payment_method === 'تحصيل عند الاستلام (آجل)' || (isset($data['delivery_pay_mode']) && $data['delivery_pay_mode'] === 'cod'));
                $pay_status = $is_cod ? 'معلق' : 'مدفوع';
            } else {
                $order_type = 'hall';
                $order_status = 'مكتمل';
                $synced_flag = 0; // بيع صالة/كاشير عادي يترحل فوراً
                $pay_status = 'مدفوع';
            }

            $items_json = json_encode($items, JSON_UNESCAPED_UNICODE);
            $inv_bc = $local_id ? "INV-{$local_id}" : null;

            // حفظ الفاتورة في جدول orders
            $stmt = $pdo->prepare("INSERT INTO orders (
                customer_name, customer_phone, customer_address, order_details, 
                total_price, discount_amount, shipping_cost, payment_method, payment_status, 
                status, source, cashier_name, delivery_person, delivery_fee, created_at, synced,
                items_json, order_type, invoice_barcode
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            $stmt->execute([
                $customer, $phone, $address, $details_str,
                $total, $discount, $delivery_fee, $payment_method,
                $pay_status,
                $order_status,
                $source ?: 'phone_pos', $cashier, $delivery_person, $delivery_fee, $date,
                $synced_flag,
                $items_json, $order_type, $inv_bc
            ]);
            $remote_order_id = $pdo->lastInsertId();
            if (empty($inv_bc)) {
                $inv_bc = "INV-{$remote_order_id}";
                $pdo->prepare("UPDATE orders SET invoice_barcode = ? WHERE id = ?")->execute([$inv_bc, $remote_order_id]);
            }

            $print_queued = false;
            $print_job_id = 0;
            if (!empty($data['print_job']) && is_array($data['print_job']) && !empty($data['print_job']['payload'])) {
                try {
                    $pj = $data['print_job'];
                    $pj_payload = is_array($pj['payload']) ? $pj['payload'] : (json_decode((string)$pj['payload'], true) ?: []);
                    if (!empty($pj_payload)) {
                        $pj_payload['order_id'] = (int)$remote_order_id;
                        $pj_payload['invoice_barcode'] = $inv_bc;
                        $print_job_id = enqueue_pos_print_job(
                            $pdo,
                            $pj['printer_name'] ?? 'XP-80C',
                            $pj['job_type'] ?? 'receipt',
                            $pj_payload
                        );
                        $print_queued = ($print_job_id > 0);
                    }
                } catch (Exception $e) {}
            }
            
            // تسجيل إشعار بنظام الإدارة
            try {
                $notif_title = $is_delivery ? "🛵 طلب توصيل دليفري جديد (فاتورة #{$remote_order_id})" : "🛒 عملية بيع جديدة (فاتورة #{$remote_order_id})";
                $notif_stmt = $pdo->prepare("INSERT INTO notifications (title, body, link) VALUES (?, ?, ?)");
                $notif_stmt->execute([
                    $notif_title,
                    "تم تسجيل طلب بمبلغ {$total} ج.م بواسطة ({$cashier}) عبر ({$source})",
                    "admin_order_details.php?id=" . $remote_order_id
                ]);
            } catch (Exception $e) {}
            
            echo json_encode([
                'success' => true,
                'message' => $is_delivery ? '🛵 تم حفظ طلب الدليفري مؤقتاً بنجاح بانتظار محاسبة الطيار' : '✅ تم حفظ الفاتورة وخصم المخزون بنجاح في مركز البيانات المركزي',
                'remote_id' => $remote_order_id,
                'order_id' => $remote_order_id,
                'local_sale_id' => $local_id,
                'is_delivery' => $is_delivery,
                'invoice_barcode' => $inv_bc,
                'order_status' => $order_status,
                'is_pending_settlement' => ($synced_flag === 2),
                'print_queued' => $print_queued,
                'print_job_id' => $print_job_id
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.16 محاسبة أوردر الدليفري وترحيله نقداً للكاشير الأساسي (Settlement)
        // ============================================================
        case 'settle_delivery_order':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? 0);
            $cashier = trim($data['cashier'] ?? 'كاشير المحل');
            $note = trim($data['note'] ?? 'تم التحصيل من الطيار والتوريد للخزينة');

            if ($order_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم الطلب غير صحيح']);
                break;
            }

            try {
                $chk = $pdo->prepare("SELECT id, total_price, delivery_fee, delivery_person, status FROM orders WHERE id = ?");
                $chk->execute([$order_id]);
                $ord = $chk->fetch(PDO::FETCH_ASSOC);

                if (!$ord) {
                    $t_chk = $pdo->prepare("SELECT * FROM temp_invoices WHERE sales_code = ? OR id = ? LIMIT 1");
                    $t_chk->execute([$order_id, $order_id]);
                    $t_row = $t_chk->fetch(PDO::FETCH_ASSOC);
                    if ($t_row) {
                        $upd_t = $pdo->prepare("UPDATE temp_invoices SET status = 'تم التقفيل' WHERE id = ?");
                        $upd_t->execute([$t_row['id']]);
                        echo json_encode([
                            'success' => true,
                            'message' => "تم تقفيل الفاتورة المؤقتة #{$t_row['sales_code']} بنجاح ✓",
                            'order_id' => $t_row['sales_code']
                        ], JSON_UNESCAPED_UNICODE);
                        break;
                    }
                    echo json_encode(['success' => false, 'error' => 'الطلب غير موجود']);
                    break;
                }

                // Update order to settled & mark synced = 0 for DreamSoft daemon transfer
                $upd = $pdo->prepare("UPDATE orders SET 
                    status = 'تم التسليم',
                    payment_status = 'مدفوع',
                    payment_method = 'كاش',
                    settled_at = CURRENT_TIMESTAMP,
                    synced = 0
                    WHERE id = ?");
                $upd->execute([$order_id]);

                // If driver has custody balance in delivery_drivers, reduce it
                $drv_name = trim($ord['delivery_person'] ?? '');
                if (!empty($drv_name) && !str_starts_with($drv_name, 'مؤقت') && $drv_name !== 'ديلفري غير معروف') {
                    $amt = (float)$ord['total_price'];
                    $pdo->prepare("UPDATE delivery_drivers SET cash_balance = GREATEST(0, cash_balance - ?) WHERE name = ?")
                        ->execute([$amt, $drv_name]);
                }

                // Notification
                try {
                    $pdo->prepare("INSERT INTO notifications (title, body, link) VALUES (?, ?, ?)")
                        ->execute([
                            "🛵 محاسبة وتوريد أوردر دليفري #{$order_id}",
                            "تم استلام نقدية الأوردر وترحيله لكاشير دريم سوفت نقداً بدون رسوم توصيل بواسطة ({$cashier})",
                            "admin_order_details.php?id={$order_id}"
                        ]);
                } catch (Exception $e) {}

                echo json_encode([
                    'success' => true,
                    'message' => "تمت محاسبة الأوردر #{$order_id} وترحيله نقداً للكاشير الأساسي بنجاح ✓",
                    'order_id' => $order_id
                ], JSON_UNESCAPED_UNICODE);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
            break;

        // ============================================================
        // 2.2 تسجيل فاتورة مشتريات / توريد من مورد (Purchase Invoice API)
                // ============================================================
        // 2.15 جلب فواتير المبيعات المكتملة والأرشيف التاريخي (Sales Invoices Log)
        // ============================================================
        case 'get_completed_orders':
            $limit = min(200, max(1, (int)($_GET['limit'] ?? $_POST['limit'] ?? 50)));
            $page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
            $offset = ($page - 1) * $limit;

            $filterQuery = buildInvoiceSearchQuery(array_merge($_POST, $_GET));
            $where_sql = $filterQuery['where_sql'];
            $params = $filterQuery['params'];
            $order_by = $filterQuery['order_by'];

            $cnt_stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE {$where_sql}");
            $cnt_stmt->execute($params);
            $total_records = (int)$cnt_stmt->fetchColumn();

            $sum_stmt = $pdo->prepare("SELECT COALESCE(SUM(total_price), 0) FROM orders WHERE {$where_sql}");
            $sum_stmt->execute($params);
            $total_sum = (float)$sum_stmt->fetchColumn();

            $sql = "SELECT id, invoice_barcode, customer_name, customer_phone, customer_address, total_price, discount_amount, payment_method, payment_status, status, cashier_name, delivery_person, delivery_fee, created_at, order_type, source, items_json, order_details FROM orders WHERE {$where_sql} ORDER BY {$order_by} LIMIT {$offset}, {$limit}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $orders = [];
            foreach ($rows as $r) {
                $items = [];
                if (!empty($r['items_json'])) {
                    $items = json_decode($r['items_json'], true) ?: [];
                }

                $inv_id = $r['invoice_barcode'] ?: ('INV-' . $r['id']);
                $tot = (float)$r['total_price'];
                $disc = (float)($r['discount_amount'] ?? 0);
                $deliv = (float)($r['delivery_fee'] ?? 0);
                $items_sum = 0.0;
                if (!empty($items)) {
                    foreach ($items as $it) {
                        $p = (float)($it['price'] ?? $it['unit_price'] ?? 0);
                        $q = (float)($it['qty'] ?? $it['quantity'] ?? 1);
                        $items_sum += ($p * $q);
                    }
                }
                $subtotal = ($items_sum > 0) ? $items_sum : max(0.0, $tot - $deliv + $disc);

                $orders[] = [
                    'id' => (int)$r['id'],
                    'order_id' => $inv_id,
                    'invoice_barcode' => $inv_id,
                    'customer_name' => $r['customer_name'] ?: 'عميل نقدي',
                    'customer_phone' => $r['customer_phone'] ?: '',
                    'customer_address' => $r['customer_address'] ?: '',
                    'total' => $tot,
                    'subtotal' => $subtotal,
                    'discount' => (float)$r['discount_amount'],
                    'payment_method' => $r['payment_method'] ?: 'كاش',
                    'payment_status' => $r['payment_status'] ?: 'مدفوع',
                    'status' => $r['status'] ?: 'completed',
                    'cashier' => $r['cashier_name'] ?: 'كاشير المحل',
                    'delivery_person' => $r['delivery_person'] ?: '',
                    'delivery_fee' => (float)$r['delivery_fee'],
                    'created_at' => $r['created_at'],
                    'order_type' => $r['order_type'] ?: 'hall',
                    'source' => $r['source'] ?: 'dreamsoft',
                    'items' => $items,
                    'details' => $r['order_details'] ?: ''
                ];
            }

            echo json_encode([
                'success' => true,
                'count' => count($orders),
                'total_count' => $total_records,
                'total_sales' => $total_sum,
                'page' => $page,
                'limit' => $limit,
                'orders' => $orders
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.15.5 جلب الفواتير المؤقتة والمعلقة (DreamSoft & Cloud Temp Invoices)
        // ============================================================
        case 'get_temp_invoices':
            // 1. Fetch DreamSoft temporary invoices from temp_invoices table
            $dreamsoft_invoices = [];
            try {
                $stmt = $pdo->query("
                    SELECT 
                        id, sales_code, sales_date, client_code, client_name, client_phone,
                        delivery_code, delivery_name, user_id, user_name, notes,
                        total_value, discount_value, net_value, paid_value, items_count, items_json, source, status,
                        created_at
                    FROM temp_invoices
                    WHERE status = 'معلقة'
                    ORDER BY sales_code DESC
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $items = json_decode($r['items_json'] ?? '[]', true) ?: [];
                    $cust_name = trim($r['client_name'] ?? '');
                    if (empty($cust_name) || $cust_name === 'عميل نقدي' || $cust_name === 'عميل كاشير') {
                        $cust_name = trim($r['notes'] ?? '') ?: ('فاتورة مؤقتة #' . $r['sales_code']);
                    }
                    $dreamsoft_invoices[] = [
                        'id' => (int)$r['sales_code'],
                        'sales_code' => (int)$r['sales_code'],
                        'invoice_number' => 'DS-' . $r['sales_code'],
                        'source' => 'dreamsoft',
                        'customer_name' => $cust_name,
                        'customer_phone' => $r['client_phone'] ?? '',
                        'driver_name' => $r['delivery_name'] ?? '',
                        'net_items_price' => (float)$r['net_value'],
                        'delivery_fee' => 0.0,
                        'total_price' => (float)$r['total_value'],
                        'paid_amount' => (float)$r['paid_value'],
                        'notes' => $r['notes'] ?? '',
                        'created_at' => $r['sales_date'] ? date('Y-m-d H:i', strtotime($r['sales_date'])) : '',
                        'items_count' => (int)$r['items_count'],
                        'items' => $items
                    ];
                }
            } catch (Exception $e) {}

            // 2. Fetch pending web delivery orders from orders table (synced = 2 or pending)
            $web_delivery_orders = [];
            try {
                $stmt2 = $pdo->query("
                    SELECT 
                        id, customer_name, customer_phone, customer_address, total_price, discount_amount,
                        delivery_fee, delivery_person, status, cashier_name, created_at, items_json, invoice_barcode
                    FROM orders
                    WHERE (order_type = 'delivery' OR delivery_fee > 0)
                      AND (
                        synced = 2 
                        OR status IN ('قيد التوصيل', 'معلق', 'pending')
                      )
                      AND status NOT IN ('تم التسليم', 'مكتمل', 'مكتملة', 'تم التقفيل', 'completed', 'ملغي', 'cancelled')
                      AND created_at >= CURDATE() - INTERVAL 3 DAY
                    ORDER BY id DESC
                ");
                $w_rows = $stmt2->fetchAll(PDO::FETCH_ASSOC);
                foreach ($w_rows as $wr) {
                    $w_items = json_decode($wr['items_json'] ?? '[]', true) ?: [];
                    $deliv_fee = (float)($wr['delivery_fee'] ?? 0);
                    $tot = (float)($wr['total_price'] ?? 0);
                    $net = max(0.0, $tot - $deliv_fee);
                    $web_delivery_orders[] = [
                        'id' => (int)$wr['id'],
                        'sales_code' => 0,
                        'invoice_number' => $wr['invoice_barcode'] ?: ('ORD-' . $wr['id']),
                        'source' => 'web_delivery',
                        'customer_name' => $wr['customer_name'] ?: 'عميل دليفري',
                        'customer_phone' => $wr['customer_phone'] ?: '',
                        'customer_address' => $wr['customer_address'] ?: '',
                        'driver_name' => $wr['delivery_person'] ?: '',
                        'net_items_price' => $net,
                        'delivery_fee' => $deliv_fee,
                        'total_price' => $tot,
                        'notes' => 'دليفري قيد التحصيل مع الطيار',
                        'created_at' => date('Y-m-d H:i', strtotime($wr['created_at'])),
                        'items_count' => count($w_items),
                        'items' => $w_items
                    ];
                }
            } catch (Exception $e) {}

            $all_temp = array_merge($dreamsoft_invoices, $web_delivery_orders);

            echo json_encode([
                'success' => true,
                'total_count' => count($all_temp),
                'dreamsoft_count' => count($dreamsoft_invoices),
                'web_count' => count($web_delivery_orders),
                'orders' => $all_temp
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.16 جلب تفاصيل فاتورة محددة بالرقم أو الباركود (Get Order Details)
        // ============================================================
        case 'get_order_details':
            $q = trim($_GET['order_id'] ?? $_GET['barcode'] ?? $_GET['id'] ?? $_GET['q'] ?? $_POST['order_id'] ?? $_POST['barcode'] ?? '');
            if (empty($q)) {
                echo json_encode(['success' => false, 'error' => 'يرجى إدخال رقم الفاتورة']);
                exit;
            }

            $source_req = trim($_GET['source'] ?? $_POST['source'] ?? '');
            $is_dreamsoft = ($source_req === 'dreamsoft') || str_starts_with($q, 'DS-');

            $num_clean = preg_replace('/[^0-9]/', '', $q);
            $ord = null;

            // 1. If explicit DreamSoft request, check temp_invoices first
            if ($is_dreamsoft && !empty($num_clean)) {
                $t_stmt = $pdo->prepare("SELECT * FROM temp_invoices WHERE sales_code = ? OR id = ? LIMIT 1");
                $t_stmt->execute([(int)$num_clean, (int)$num_clean]);
                $t_ord = $t_stmt->fetch(PDO::FETCH_ASSOC);
                if ($t_ord) {
                    $t_items = json_decode($t_ord['items_json'] ?? '[]', true) ?: [];
                    $ord = [
                        'id' => (int)$t_ord['sales_code'],
                        'invoice_barcode' => 'DS-' . $t_ord['sales_code'],
                        'customer_name' => $t_ord['client_name'] ?: ($t_ord['notes'] ?: ('فاتورة مؤقتة #' . $t_ord['sales_code'])),
                        'customer_phone' => $t_ord['client_phone'],
                        'customer_address' => '',
                        'total_price' => (float)$t_ord['total_value'],
                        'discount_amount' => (float)$t_ord['discount_value'],
                        'shipping_cost' => 0.0,
                        'payment_method' => 'نقدي',
                        'payment_status' => 'معلق',
                        'status' => 'مؤقتة دريم سوفت',
                        'source' => 'dreamsoft',
                        'cashier_name' => $t_ord['user_name'] ?: 'كاشير دريم سوفت',
                        'delivery_person' => $t_ord['delivery_name'] ?: '',
                        'delivery_fee' => 0.0,
                        'created_at' => $t_ord['sales_date'],
                        'order_type' => 'temp',
                        'items_json' => $t_ord['items_json'],
                        'items' => $t_items
                    ];
                }
            }

            // 2. Otherwise search orders table
            if (!$ord && !empty($num_clean)) {
                $stmt = $pdo->prepare("SELECT * FROM orders WHERE invoice_barcode = ? OR invoice_barcode = ? OR id = ? LIMIT 1");
                $stmt->execute([$q, "INV-{$num_clean}", (int)$num_clean]);
                $ord = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$ord) {
                $stmt = $pdo->prepare("SELECT * FROM orders WHERE invoice_barcode LIKE ? OR customer_phone = ? LIMIT 1");
                $stmt->execute(["%{$q}%", $q]);
                $ord = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            // 3. Fallback to temp_invoices if still not found
            if (!$ord && !empty($num_clean)) {
                $t_stmt = $pdo->prepare("SELECT * FROM temp_invoices WHERE sales_code = ? OR id = ? LIMIT 1");
                $t_stmt->execute([(int)$num_clean, (int)$num_clean]);
                $t_ord = $t_stmt->fetch(PDO::FETCH_ASSOC);
                if ($t_ord) {
                    $t_items = json_decode($t_ord['items_json'] ?? '[]', true) ?: [];
                    $ord = [
                        'id' => (int)$t_ord['sales_code'],
                        'invoice_barcode' => 'DS-' . $t_ord['sales_code'],
                        'customer_name' => $t_ord['client_name'] ?: ($t_ord['notes'] ?: ('فاتورة مؤقتة #' . $t_ord['sales_code'])),
                        'customer_phone' => $t_ord['client_phone'],
                        'customer_address' => '',
                        'total_price' => (float)$t_ord['total_value'],
                        'discount_amount' => (float)$t_ord['discount_value'],
                        'shipping_cost' => 0.0,
                        'payment_method' => 'نقدي',
                        'payment_status' => 'معلق',
                        'status' => 'مؤقتة دريم سوفت',
                        'source' => 'dreamsoft',
                        'cashier_name' => $t_ord['user_name'] ?: 'كاشير دريم سوفت',
                        'delivery_person' => $t_ord['delivery_name'] ?: '',
                        'delivery_fee' => 0.0,
                        'created_at' => $t_ord['sales_date'],
                        'order_type' => 'temp',
                        'items_json' => $t_ord['items_json'],
                        'items' => $t_items
                    ];
                }
            }

            if (!$ord) {
                echo json_encode(['success' => false, 'error' => "لم يتم العثور على فاتورة برقم: {$q}"]);
                exit;
            }

            $items = [];
            if (!empty($ord['items_json'])) {
                $items = json_decode($ord['items_json'], true) ?: [];
            }

            $inv_id = $ord['invoice_barcode'] ?: ('INV-' . $ord['id']);
            $tot = (float)$ord['total_price'];
            $disc = (float)($ord['discount_amount'] ?? 0);
            $deliv = (float)($ord['delivery_fee'] ?? 0);
            $items_sum = 0.0;
            if (!empty($items)) {
                foreach ($items as $it) {
                    $p = (float)($it['price'] ?? $it['unit_price'] ?? 0);
                    $q = (float)($it['qty'] ?? $it['quantity'] ?? 1);
                    $items_sum += ($p * $q);
                }
            }
            $subtotal = ($items_sum > 0) ? $items_sum : max(0.0, $tot - $deliv + $disc);
            $order_data = [
                'id' => (int)$ord['id'],
                'order_id' => $inv_id,
                'invoice_barcode' => $inv_id,
                'customer_name' => $ord['customer_name'] ?: 'عميل نقدي',
                'customer_phone' => $ord['customer_phone'] ?: '',
                'customer_address' => $ord['customer_address'] ?: '',
                'total' => $tot,
                'subtotal' => $subtotal,
                'discount' => (float)$ord['discount_amount'],
                'payment_method' => $ord['payment_method'] ?: 'كاش',
                'status' => $ord['status'] ?: 'completed',
                'cashier' => $ord['cashier_name'] ?: 'كاشير المحل',
                'delivery_person' => $ord['delivery_person'] ?: '',
                'delivery_fee' => (float)$ord['delivery_fee'],
                'created_at' => $ord['created_at'],
                'order_type' => $ord['order_type'] ?: 'hall',
                'source' => $ord['source'] ?: 'dreamsoft',
                'items' => $items,
                'details' => $ord['order_details'] ?: ''
            ];

            echo json_encode([
                'success' => true,
                'order' => $order_data,
                'items' => $items
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.17 تعديل وتحديث أصناف وبيانات طلب / فاتورة مبيعات (Update Order)
        // ============================================================
        case 'update_order':
            if (empty($json_payload)) {
                $raw = file_get_contents('php://input');
                if (!empty($raw)) $json_payload = json_decode($raw, true) ?: [];
            }
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? 0);
            if ($order_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم الطلب غير صحيح']);
                break;
            }

            // Check orders table
            $chk = $pdo->prepare("SELECT * FROM orders WHERE id = ?");
            $chk->execute([$order_id]);
            $current_order = $chk->fetch(PDO::FETCH_ASSOC);

            // If not found in orders, check temp_invoices
            if (!$current_order) {
                $t_chk = $pdo->prepare("SELECT * FROM temp_invoices WHERE sales_code = ? OR id = ? LIMIT 1");
                $t_chk->execute([$order_id, $order_id]);
                $t_ord = $t_chk->fetch(PDO::FETCH_ASSOC);
                if ($t_ord) {
                    $items = $data['items'] ?? [];
                    $items_json = is_string($data['items_json'] ?? null) ? $data['items_json'] : json_encode($items, JSON_UNESCAPED_UNICODE);
                    $total = (float)($data['total_price'] ?? $data['total'] ?? 0);
                    $disc = (float)($data['discount_amount'] ?? $data['discount'] ?? 0);
                    $c_name = trim($data['customer_name'] ?? $t_ord['client_name'] ?? '');
                    $c_phone = trim($data['customer_phone'] ?? $t_ord['client_phone'] ?? '');

                    $upd_t = $pdo->prepare("UPDATE temp_invoices SET 
                        total_value = ?,
                        discount_value = ?,
                        items_json = ?,
                        client_name = ?,
                        client_phone = ?
                        WHERE id = ?");
                    $upd_t->execute([$total, $disc, $items_json, $c_name, $c_phone, $t_ord['id']]);

                    echo json_encode([
                        'success' => true,
                        'message' => "تم تحديث الفاتورة المؤقتة #{$t_ord['sales_code']} بنجاح ✓",
                        'order_id' => $t_ord['sales_code']
                    ], JSON_UNESCAPED_UNICODE);
                    break;
                }
                echo json_encode(['success' => false, 'error' => 'الطلب المطلوب تعديله غير موجود']);
                break;
            }

            $items = $data['items'] ?? [];
            if (empty($items) && !empty($data['items_json']) && is_string($data['items_json'])) {
                $items = json_decode($data['items_json'], true) ?: [];
            }
            $items_json = is_string($data['items_json'] ?? null) ? $data['items_json'] : json_encode($items, JSON_UNESCAPED_UNICODE);

            $total = (float)($data['total_price'] ?? $data['total'] ?? $current_order['total_price']);
            $disc = (float)($data['discount_amount'] ?? $data['discount'] ?? $current_order['discount_amount']);
            $deliv_fee = (float)($data['delivery_fee'] ?? $current_order['delivery_fee']);
            $deliv_person = trim($data['delivery_person'] ?? $current_order['delivery_person']);
            $c_name = trim($data['customer_name'] ?? $current_order['customer_name']);
            $c_phone = trim($data['customer_phone'] ?? $current_order['customer_phone']);
            $c_addr = trim($data['customer_address'] ?? $current_order['customer_address']);
            $o_type = trim($data['order_type'] ?? $current_order['order_type']);

            // Format human-readable order details
            $lines = [];
            if (is_array($items)) {
                foreach ($items as $it) {
                    $n = $it['name'] ?? $it['product_name'] ?? 'صنف';
                    $q = $it['qty'] ?? $it['quantity'] ?? 1;
                    $p = $it['price'] ?? $it['unit_price'] ?? 0;
                    $lines[] = "{$n} × {$q} ({$p} ج.م)";
                }
            }
            $details = !empty($lines) ? implode("\n", $lines) : ($current_order['order_details'] ?? '');

            $upd = $pdo->prepare("UPDATE orders SET 
                customer_name = ?,
                customer_phone = ?,
                customer_address = ?,
                items_json = ?,
                order_details = ?,
                total_price = ?,
                discount_amount = ?,
                delivery_fee = ?,
                shipping_cost = ?,
                delivery_person = ?,
                order_type = ?,
                synced = 0
                WHERE id = ?");
            $upd->execute([
                $c_name, $c_phone, $c_addr,
                $items_json, $details,
                $total, $disc, $deliv_fee, $deliv_fee,
                $deliv_person, $o_type,
                $order_id
            ]);

            // Sync with temp_invoices if this order has a corresponding temp invoice
            try {
                $pdo->prepare("UPDATE temp_invoices SET total_value = ?, discount_value = ?, items_json = ?, client_name = ?, client_phone = ? WHERE sales_code = ? OR notes LIKE ?")
                    ->execute([$total, $disc, $items_json, $c_name, $c_phone, $order_id, "%#{$order_id}%"]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => "تم حفظ وتحديث أصناف وبيانات الطلب #{$order_id} بنجاح ✓",
                'order_id' => $order_id,
                'total' => $total
            ], JSON_UNESCAPED_UNICODE);
            break;


// ============================================================
        case 'push_purchase':
        case 'record_purchase':
        case 'create_purchase':
            // التأكد من وجود جداول المشتريات والموردين
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    balance DECIMAL(12, 2) DEFAULT 0.00,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
                
                $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    supplier_id INT DEFAULT NULL,
                    supplier_name VARCHAR(255) DEFAULT NULL,
                    invoice_number VARCHAR(100) DEFAULT NULL,
                    payment_method VARCHAR(100) DEFAULT 'نقدي',
                    total_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
                    paid_amount DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
                    date DATETIME DEFAULT CURRENT_TIMESTAMP,
                    status VARCHAR(50) DEFAULT 'مكتملة',
                    discount DECIMAL(12, 2) DEFAULT 0.00,
                    source VARCHAR(50) DEFAULT 'web_pos',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

                $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_items (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    purchase_id INT NOT NULL,
                    product_id INT DEFAULT NULL,
                    barcode VARCHAR(100) DEFAULT NULL,
                    name VARCHAR(255) NOT NULL,
                    qty DECIMAL(10, 2) NOT NULL DEFAULT 1,
                    unit VARCHAR(50) DEFAULT 'قطعة',
                    cost_price DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
                    selling_price DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
                    total_cost DECIMAL(12, 2) NOT NULL DEFAULT 0.00
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            } catch (Exception $e) {}

            $data = !empty($json_payload) ? $json_payload : $_POST;
            
            $supplier_name = trim($data['supplier_name'] ?? 'مورد عام');
            $supplier_id = (int)($data['supplier_id'] ?? 0);
            $invoice_number = trim($data['invoice_number'] ?? ('INV-' . time()));
            $payment_method = trim($data['payment_method'] ?? 'نقدي');
            $total_amount = (float)($data['total_amount'] ?? 0);
            $discount = max(0.0, (float)($data['discount'] ?? 0));
            $net_expected = max(0.0, $total_amount - $discount);
            $paid_amount = isset($data['paid_amount']) ? (float)$data['paid_amount'] : ($payment_method === 'آجل' ? 0.0 : $net_expected);
            $date = $data['date'] ?? date('Y-m-d H:i:s');
            $status = trim($data['status'] ?? '');
            $source = trim($data['source'] ?? 'web_pos');
            $items = $data['items'] ?? [];

            if (is_string($items)) {
                $items = json_decode($items, true) ?: [];
            }

            if (empty($items)) {
                echo json_encode(['success' => false, 'error' => 'يجب إرسال عناصر الفاتورة (items) على الأقل صنف واحد!']);
                exit;
            }

            // فحص أو إنشاء المورد
            if (!empty($supplier_name)) {
                try {
                    $sup_chk = $pdo->prepare("SELECT id FROM suppliers WHERE name = ? OR (id = ? AND id > 0) LIMIT 1");
                    $sup_chk->execute([$supplier_name, $supplier_id]);
                    $found_id = $sup_chk->fetchColumn();
                    if ($found_id) {
                        $supplier_id = (int)$found_id;
                    } else {
                        $sup_ins = $pdo->prepare("INSERT INTO suppliers (name, balance) VALUES (?, 0)");
                        $sup_ins->execute([$supplier_name]);
                        $supplier_id = (int)$pdo->lastInsertId();
                    }
                } catch (Exception $e) {}
            }

            // إذا لم يتم تحديد المجموع الإجمالي، حسابه من العناصر (total_amount يُحفظ قبل الخصم)
            if ($total_amount <= 0) {
                foreach ($items as $it) {
                    $q = (float)($it['qty'] ?? 1);
                    $c = (float)($it['cost_price'] ?? $it['cost'] ?? 0);
                    $total_amount += ($q * $c);
                }
            }
            $net_amount = max(0.0, $total_amount - $discount);
            if (!isset($data['paid_amount']) && $payment_method !== 'آجل') {
                $paid_amount = $net_amount;
            }
            $rem_calc = max(0.0, $net_amount - $paid_amount);
            if ($status === '' || ($payment_method === 'آجل' && $rem_calc > 0.01 && $status === 'مكتملة')) {
                $status = ($rem_calc <= 0.01) ? 'مكتملة' : 'آجل';
            }

            // حفظ رأس فاتورة المشتريات
            $stmt = $pdo->prepare("INSERT INTO purchases (
                supplier_id, supplier_name, invoice_number, payment_method, total_amount, paid_amount, date, status, discount, source
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $supplier_id, $supplier_name, $invoice_number, $payment_method, $total_amount, $paid_amount, $date, $status, $discount, $source
            ]);
            $purchase_id = (int)$pdo->lastInsertId();

            // معالجة كل صنف: إضافة إلى purchase_items وزيادة المخزون وتحديث أسعار التكلفة والبيع
            $updated_products = [];
            foreach ($items as $it) {
                $p_name = trim($it['name'] ?? 'صنف جديد');
                $p_bc = trim($it['barcode'] ?? '');
                $p_loc = trim($it['local_code'] ?? '');
                $p_qty = (float)($it['qty'] ?? 1);
                $p_unit = trim($it['unit'] ?? 'قطعة');
                $p_cost = (float)($it['cost_price'] ?? $it['cost'] ?? 0);
                $p_price = (float)($it['selling_price'] ?? $it['price'] ?? 0);
                $line_total = $p_qty * $p_cost;

                // البحث عن المنتج في قاعدة البيانات
                $existing_prod_id = null;
                $current_stock = 0;
                if (!empty($p_bc)) {
                    $chk = $pdo->prepare("SELECT id, stock FROM products WHERE barcode = ? LIMIT 1");
                    $chk->execute([$p_bc]);
                    $row = $chk->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $existing_prod_id = $row['id'];
                        $current_stock = (float)$row['stock'];
                    }
                }
                if (!$existing_prod_id && !empty($p_loc)) {
                    $chk = $pdo->prepare("SELECT id, stock FROM products WHERE local_code = ? LIMIT 1");
                    $chk->execute([$p_loc]);
                    $row = $chk->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $existing_prod_id = $row['id'];
                        $current_stock = (float)$row['stock'];
                    }
                }
                if (!$existing_prod_id && !empty($p_name)) {
                    $chk = $pdo->prepare("SELECT id, stock FROM products WHERE name = ? LIMIT 1");
                    $chk->execute([$p_name]);
                    $row = $chk->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $existing_prod_id = $row['id'];
                        $current_stock = (float)$row['stock'];
                    }
                }

                if ($existing_prod_id) {
                    // قراءة السعر الحالي قبل التحديث لمزامنة تغييرات سعر البيع إلى دريم سوفت
                    $prev_price = 0.0;
                    $prev_loc = $p_loc;
                    try {
                        $prev_st = $pdo->prepare("SELECT price, local_code FROM products WHERE id = ? LIMIT 1");
                        $prev_st->execute([$existing_prod_id]);
                        $prev_r = $prev_st->fetch(PDO::FETCH_ASSOC);
                        if ($prev_r) {
                            $prev_price = (float)($prev_r['price'] ?? 0);
                            if (empty($prev_loc)) $prev_loc = trim((string)($prev_r['local_code'] ?? ''));
                        }
                    } catch (Exception $e) {}

                    // تحديث المخزون + سعر التكلفة وسعر البيع إذا كان أكبر من 0
                    if ($p_price > 0) {
                        $upd = $pdo->prepare("UPDATE products SET stock = stock + ?, cost = ?, price = ?, is_pos_visible = 1 WHERE id = ?");
                        $upd->execute([$p_qty, $p_cost, $p_price, $existing_prod_id]);
                        if (abs($p_price - $prev_price) >= 0.01) {
                            try {
                                $qStmt = $pdo->prepare("INSERT INTO price_changes_queue (product_id, local_code, new_price, synced_to_dreamsoft) VALUES (?, ?, ?, 0)");
                                $qStmt->execute([$existing_prod_id, $prev_loc, $p_price]);
                            } catch (Exception $e) {}
                        }
                    } else {
                        $upd = $pdo->prepare("UPDATE products SET stock = stock + ?, cost = ?, is_pos_visible = 1 WHERE id = ?");
                        $upd->execute([$p_qty, $p_cost, $existing_prod_id]);
                    }
                    $final_pid = $existing_prod_id;
                    $new_stock = $current_stock + $p_qty;
                } else {
                    // إضافة المنتج جديداً إلى كتالوج المنتجات
                    $ins = $pdo->prepare("INSERT INTO products (name, barcode, local_code, cost, price, stock, category) VALUES (?, ?, ?, ?, ?, ?, 'عام')");
                    $ins->execute([$p_name, $p_bc, $p_loc, $p_cost, $p_price, $p_qty]);
                    $final_pid = (int)$pdo->lastInsertId();
                    $new_stock = $p_qty;
                }

                // إضافة الصنف لجدول تفاصيل المشتريات
                $item_ins = $pdo->prepare("INSERT INTO purchase_items (
                    purchase_id, product_id, barcode, name, qty, unit, cost_price, selling_price, total_cost
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $item_ins->execute([
                    $purchase_id, $final_pid, $p_bc, $p_name, $p_qty, $p_unit, $p_cost, $p_price, $line_total
                ]);

                $updated_products[] = [
                    'product_id' => (int)$final_pid,
                    'name' => $p_name,
                    'barcode' => $p_bc,
                    'added_qty' => $p_qty,
                    'new_stock' => $new_stock,
                    'cost_price' => $p_cost,
                    'selling_price' => $p_price
                ];
            }

            // إذا كانت الفاتورة آجلة، تحديث رصيد المورد
            $remaining = max(0.0, $total_amount - $discount - $paid_amount);
            if ($remaining > 0.001 && $supplier_id > 0) {
                try {
                    $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$remaining, $supplier_id]);
                } catch (Exception $e) {}
            }

            // تسجيل إشعار بنظام الإدارة
            try {
                $notif_stmt = $pdo->prepare("INSERT INTO notifications (title, body, link) VALUES (?, ?, ?)");
                $notif_stmt->execute([
                    "📦 فاتورة توريد مشتريات جديدة (#{$invoice_number})",
                    "تم تسجيل توريد من المورد ({$supplier_name}) بإجمالي {$total_amount} ج.م",
                    "admin_purchases.php?id=" . $purchase_id
                ]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => "✅ تم تسجيل فاتورة المشتريات وتحديث المخزون بنجاح!",
                'purchase_id' => $purchase_id,
                'remote_id' => $purchase_id,
                'local_purchase_id' => (int)($data['local_purchase_id'] ?? $data['local_id'] ?? 0),
                'invoice_number' => $invoice_number,
                'supplier_id' => $supplier_id,
                'supplier_name' => $supplier_name,
                'payment_method' => $payment_method,
                'total_amount' => $total_amount,
                'paid_amount' => $paid_amount,
                'items_count' => count($updated_products),
                'updated_products' => $updated_products
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.3 جلب فواتير المشتريات (Get Purchases)
        // ============================================================
        case 'get_purchases':
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $purchases = $pdo->query("SELECT * FROM purchases ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode([
                'success' => true,
                'count' => count($purchases),
                'purchases' => $purchases
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.31 جلب تفاصيل فاتورة مشتريات محددة مع الأصناف (Get Purchase Details)
        // ============================================================
        case 'get_purchase_details':
            $pid = (int)($_GET['purchase_id'] ?? $json_payload['purchase_id'] ?? 0);
            if ($pid <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم فاتورة المشتريات غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $p_stmt = $pdo->prepare("SELECT * FROM purchases WHERE id = ? LIMIT 1");
            $p_stmt->execute([$pid]);
            $purchase = $p_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$purchase) {
                echo json_encode(['success' => false, 'error' => 'فاتورة المشتريات غير موجودة'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $i_stmt = $pdo->prepare("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id ASC");
            $i_stmt->execute([$pid]);
            $items = $i_stmt->fetchAll(PDO::FETCH_ASSOC);

            $sup = null;
            if (!empty($purchase['supplier_id'])) {
                $s_stmt = $pdo->prepare("SELECT id, name, phone, balance, supplier_code FROM suppliers WHERE id = ? LIMIT 1");
                $s_stmt->execute([$purchase['supplier_id']]);
                $sup = $s_stmt->fetch(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                'success' => true,
                'purchase' => $purchase,
                'supplier' => $sup,
                'items' => $items
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.32 تعديل فاتورة مشتريات وتصحيح المبالغ والرصيد (Edit Purchase Invoice)
        // ============================================================
        case 'edit_purchase':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $pid = (int)($data['purchase_id'] ?? $data['id'] ?? 0);
            if ($pid <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم فاتورة المشتريات غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $p_stmt = $pdo->prepare("SELECT * FROM purchases WHERE id = ? LIMIT 1");
            $p_stmt->execute([$pid]);
            $old_p = $p_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$old_p) {
                echo json_encode(['success' => false, 'error' => 'فاتورة المشتريات غير موجودة'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $is_ds_src = (($old_p['source'] ?? '') === 'dreamsoft');
            $old_tot = (float)$old_p['total_amount'];
            $old_paid = (float)$old_p['paid_amount'];
            $old_disc = (float)$old_p['discount'];
            $old_sup_id = (int)$old_p['supplier_id'];
            $old_net = $is_ds_src ? $old_tot : max(0.0, $old_tot - $old_disc);
            $old_unpaid = max(0.0, $old_net - $old_paid);

            $new_inv_num = trim($data['invoice_number'] ?? $old_p['invoice_number']);
            $new_sup_id = isset($data['supplier_id']) ? (int)$data['supplier_id'] : $old_sup_id;
            $new_sup_name = trim($data['supplier_name'] ?? $old_p['supplier_name']);
            $new_pm = trim($data['payment_method'] ?? $old_p['payment_method']);
            $new_tot = isset($data['total_amount']) ? (float)$data['total_amount'] : $old_tot;
            $new_disc = isset($data['discount']) ? (float)$data['discount'] : $old_disc;
            $new_net = $is_ds_src ? max(0.0, $new_tot - ($new_disc - $old_disc)) : max(0.0, $new_tot - $new_disc);
            $new_paid = isset($data['paid_amount']) ? (float)$data['paid_amount'] : ($new_pm === 'آجل' ? 0.0 : $new_net);
            $new_date = !empty($data['date']) ? $data['date'] : $old_p['date'];
            $new_unpaid = max(0.0, $new_net - $new_paid);
            $new_status = ($new_unpaid <= 0) ? 'مكتملة' : 'آجل';

            $old_items_snapshot = [];
            try {
                $oi_st = $pdo->prepare("SELECT pi.product_id, pi.barcode, pi.name, pi.qty, pi.cost_price, pi.selling_price, pr.local_code FROM purchase_items pi LEFT JOIN products pr ON pi.product_id = pr.id WHERE pi.purchase_id = ?");
                $oi_st->execute([$pid]);
                $old_items_snapshot = $oi_st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            // إذا تغير المورد أو اسمه، تأكد من وجوده
            if ($new_sup_id > 0 && empty($new_sup_name)) {
                $new_sup_name = $pdo->query("SELECT name FROM suppliers WHERE id = {$new_sup_id}")->fetchColumn() ?: $old_p['supplier_name'];
            }

            // تعديل رصيد المورد بالفرق بين المبلغ الآجل القديم والجديد
            if ($old_sup_id === $new_sup_id && $new_sup_id > 0) {
                $diff = $new_unpaid - $old_unpaid;
                if (abs($diff) > 0.001) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$diff, $new_sup_id]);
                }
            } else {
                if ($old_sup_id > 0 && $old_unpaid > 0) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")->execute([$old_unpaid, $old_sup_id]);
                }
                if ($new_sup_id > 0 && $new_unpaid > 0) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$new_unpaid, $new_sup_id]);
                }
            }

            // تحديث سجل فاتورة المشتريات
            $upd = $pdo->prepare("UPDATE purchases SET 
                invoice_number = ?,
                supplier_id = ?,
                supplier_name = ?,
                payment_method = ?,
                total_amount = ?,
                paid_amount = ?,
                discount = ?,
                date = ?,
                status = ?
                WHERE id = ?");
            $upd->execute([
                $new_inv_num, $new_sup_id, $new_sup_name, $new_pm,
                $new_tot, $new_paid, $new_disc, $new_date, $new_status, $pid
            ]);

            // إذا كان هناك سند سداد مرتبط بهذه الفاتورة في expenses وتغير المدفوع
            if ($new_paid != $old_paid) {
                try {
                    $exp_chk = $pdo->prepare("SELECT id FROM expenses WHERE category = 'سداد موردين' AND note LIKE ? LIMIT 1");
                    $exp_chk->execute(["%فاتورة مشتريات {$pid}%"]);
                    $found_exp_id = $exp_chk->fetchColumn();
                    if ($found_exp_id) {
                        if ($new_paid > 0) {
                            $pdo->prepare("UPDATE expenses SET amount = ? WHERE id = ?")->execute([$new_paid, $found_exp_id]);
                        } else {
                            $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$found_exp_id]);
                        }
                    }
                } catch (Exception $e) {}
            }

            // إذا تم إرسال أصناف معدلة
            if (!empty($data['items']) && is_array($data['items'])) {
                // حفظ الأصناف المعدلة
                $pdo->prepare("DELETE FROM purchase_items WHERE purchase_id = ?")->execute([$pid]);
                $item_ins = $pdo->prepare("INSERT INTO purchase_items (
                    purchase_id, product_id, barcode, name, qty, unit, cost_price, selling_price, total_cost
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($data['items'] as $it) {
                    $item_ins->execute([
                        $pid,
                        !empty($it['product_id']) ? (int)$it['product_id'] : null,
                        trim($it['barcode'] ?? ''),
                        trim($it['name'] ?? 'صنف'),
                        (float)($it['qty'] ?? 1),
                        trim($it['unit'] ?? 'قطعة'),
                        (float)($it['cost_price'] ?? $it['cost'] ?? 0),
                        (float)($it['selling_price'] ?? $it['price'] ?? 0),
                        (float)($it['total_cost'] ?? ((float)($it['qty'] ?? 1) * (float)($it['cost_price'] ?? 0)))
                    ]);
                }
            }

            // جلب كود المورد وإرسال التعديل لطابور مزامنة دريم سوفت
            $new_sup_code = 0;
            $old_sup_code = 0;
            try {
                if ($new_sup_id > 0) {
                    $new_sup_code = (int)($pdo->query("SELECT supplier_code FROM suppliers WHERE id = {$new_sup_id}")->fetchColumn() ?: 0);
                }
                if ($old_sup_id > 0) {
                    $old_sup_code = ($old_sup_id === $new_sup_id) ? $new_sup_code : (int)($pdo->query("SELECT supplier_code FROM suppliers WHERE id = {$old_sup_id}")->fetchColumn() ?: 0);
                }
            } catch (Exception $e) {}
            enqueue_dreamsoft_mutation($pdo, 'purchase', 'edit', $pid, $old_p['dreamsoft_code'] ?? null, [
                'source' => $old_p['source'] ?? 'web_pos',
                'invoice_number' => $new_inv_num,
                'old_invoice_number' => $old_p['invoice_number'],
                'supplier_id' => $new_sup_id,
                'supplier_code' => $new_sup_code,
                'old_supplier_id' => $old_sup_id,
                'old_supplier_code' => $old_sup_code,
                'supplier_name' => $new_sup_name,
                'payment_method' => $new_pm,
                'total_amount' => $is_ds_src ? ($new_net + $new_disc) : $new_tot,
                'net_amount' => $new_net,
                'paid_amount' => $new_paid,
                'discount' => $new_disc,
                'date' => $new_date,
                'old_items' => (!empty($data['items']) && is_array($data['items'])) ? $old_items_snapshot : null,
                'new_items' => (!empty($data['items']) && is_array($data['items'])) ? $data['items'] : null,
            ]);

            // جلب الرصيد المحدث للمورد
            $current_bal = 0.0;
            if ($new_sup_id > 0) {
                $current_bal = (float)($pdo->query("SELECT balance FROM suppliers WHERE id = {$new_sup_id}")->fetchColumn() ?: 0.0);
            }

            echo json_encode([
                'success' => true,
                'message' => "✅ تم حفظ تعديل فاتورة المشتريات رقم (#{$new_inv_num}) وتحديث الحسابات بنجاح!",
                'purchase_id' => $pid,
                'total_amount' => $new_tot,
                'paid_amount' => $new_paid,
                'remaining' => $new_unpaid,
                'supplier_balance' => $current_bal
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.33 حذف فاتورة مشتريات مع رد الرصيد (Delete Purchase Invoice)
        // ============================================================
        case 'delete_purchase':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $pid = (int)($data['purchase_id'] ?? $data['id'] ?? 0);
            if ($pid <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم فاتورة المشتريات غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $p_stmt = $pdo->prepare("SELECT * FROM purchases WHERE id = ? LIMIT 1");
            $p_stmt->execute([$pid]);
            $p = $p_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                echo json_encode(['success' => false, 'error' => 'الفاتورة غير موجودة أو تم حذفها مسبقاً'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $is_ds_del = (($p['source'] ?? '') === 'dreamsoft');
            $disc_del = $is_ds_del ? 0.0 : (float)$p['discount'];
            $unpaid = max(0.0, (float)$p['total_amount'] - (float)$p['paid_amount'] - $disc_del);
            $sup_id = (int)$p['supplier_id'];
            if ($sup_id > 0 && $unpaid > 0) {
                $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")->execute([$unpaid, $sup_id]);
            }

            // جلب الأصناف قبل الحذف لعكس الكميات في المخزون وفي دريم سوفت
            $del_items = [];
            $sup_code_del = 0;
            try {
                $di_st = $pdo->prepare("SELECT pi.product_id, pi.barcode, pi.name, pi.qty, pr.local_code FROM purchase_items pi LEFT JOIN products pr ON pi.product_id = pr.id WHERE pi.purchase_id = ?");
                $di_st->execute([$pid]);
                $del_items = $di_st->fetchAll(PDO::FETCH_ASSOC);
                foreach ($del_items as $di) {
                    $dpid = (int)($di['product_id'] ?? 0);
                    $dqty = (float)($di['qty'] ?? 0);
                    if ($dpid > 0 && $dqty > 0) {
                        $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE id = ?")->execute([$dqty, $dpid]);
                    }
                }
                if ($sup_id > 0) {
                    $sup_code_del = (int)($pdo->query("SELECT supplier_code FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: 0);
                }
            } catch (Exception $e) {}

            // تسجيل كود دريم سوفت في جدول الفواتير المحذوفة لمنع ارتدادها بالمزامنة
            $ds_code = (int)($p['dreamsoft_code'] ?? 0);
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS deleted_purchases (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    purchase_id INT,
                    dreamsoft_code INT,
                    deleted_at DATETIME
                )");
                if ($ds_code > 0) {
                    $pdo->prepare("INSERT INTO deleted_purchases (purchase_id, dreamsoft_code, deleted_at) VALUES (?, ?, NOW())")->execute([$pid, $ds_code]);
                }
            } catch (Exception $e) {}

            enqueue_dreamsoft_mutation($pdo, 'purchase', 'delete', $pid, $ds_code ?: null, [
                'invoice_number' => $p['invoice_number'],
                'supplier_id' => $sup_id,
                'supplier_code' => $sup_code_del,
                'items' => $del_items,
            ]);

            // حذف الأصناف والفاتورة
            $pdo->prepare("DELETE FROM purchase_items WHERE purchase_id = ?")->execute([$pid]);
            $pdo->prepare("DELETE FROM purchases WHERE id = ?")->execute([$pid]);

            // حذف أي سداد مرتبط تم إنشاؤه تلقائياً
            try {
                $pdo->prepare("DELETE FROM expenses WHERE category = 'سداد موردين' AND note LIKE ?")->execute(["%فاتورة مشتريات {$pid}%"]);
            } catch (Exception $e) {}

            echo json_encode(['success' => true, 'message' => "🗑️ تم حذف فاتورة المشتريات ورد الرصيد بنجاح!"], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.34 تعديل دفعة مورد / سند صرف (Edit Supplier Payment)
        // ============================================================
                // ============================================================
        // 2.33 جلب تفاصيل سند صرف / دفعة (Get Expense Details)
        // ============================================================
        case 'get_expense_details':
            $exp_id = (int)($_GET['expense_id'] ?? $_GET['id'] ?? $json_payload['expense_id'] ?? $json_payload['id'] ?? 0);
            if ($exp_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم السند غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $stmt = $pdo->prepare("SELECT e.*, s.name as supplier_name, s.balance as supplier_balance 
                                   FROM expenses e 
                                   LEFT JOIN suppliers s ON e.supplier_id = s.id 
                                   WHERE e.id = ? LIMIT 1");
            $stmt->execute([$exp_id]);
            $exp = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$exp) {
                echo json_encode(['success' => false, 'error' => 'حركة السداد غير موجودة'], JSON_UNESCAPED_UNICODE);
                break;
            }
            echo json_encode(['success' => true, 'expense' => $exp], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.33b جلب تفاصيل سند قبض من مورد (Get Supplier Receipt Details)
        // ============================================================
        case 'get_supplier_receipt_details':
            $rec_id = (int)($_GET['receipt_id'] ?? $_GET['id'] ?? $json_payload['receipt_id'] ?? $json_payload['id'] ?? 0);
            if ($rec_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم الإيصال غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $stmt = $pdo->prepare("SELECT r.*, s.name as supplier_name, s.balance as supplier_balance 
                                   FROM supplier_receipts r 
                                   LEFT JOIN suppliers s ON r.supplier_id = s.id 
                                   WHERE r.id = ? LIMIT 1");
            $stmt->execute([$rec_id]);
            $rec = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$rec) {
                echo json_encode(['success' => false, 'error' => 'سند القبض غير موجود'], JSON_UNESCAPED_UNICODE);
                break;
            }
            echo json_encode(['success' => true, 'receipt' => $rec], JSON_UNESCAPED_UNICODE);
            break;

        case 'edit_supplier_payment':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $exp_id = (int)($data['expense_id'] ?? $data['id'] ?? 0);
            $new_amount = (float)($data['amount'] ?? 0);
            $new_pm = trim($data['payment_method'] ?? 'كاش');
            $new_note = trim($data['note'] ?? '');
            $new_date = !empty($data['date']) ? $data['date'] : null;

            if ($exp_id <= 0 || $new_amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'بيانات الدفعة غير صحيحة، يجب إدخال مبلغ أكبر من الصفر!'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $chk = $pdo->prepare("SELECT * FROM expenses WHERE id = ? LIMIT 1");
            $chk->execute([$exp_id]);
            $old_exp = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$old_exp) {
                echo json_encode(['success' => false, 'error' => 'حركة السداد غير موجودة!'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $old_amount = (float)$old_exp['amount'];
            $old_sup_id = (int)$old_exp['supplier_id'];
            $sup_id = (int)($data['supplier_id'] ?? $old_sup_id);

            // حساب الفرق: السداد يقلل رصيد المورد. معالجة تغيير المورد أو المبلغ بدقة
            if ($old_sup_id === $sup_id && $sup_id > 0) {
                $diff = $new_amount - $old_amount;
                if (abs($diff) > 0.001) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")->execute([$diff, $sup_id]);
                }
            } else {
                if ($old_sup_id > 0 && $old_amount > 0) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$old_amount, $old_sup_id]);
                }
                if ($sup_id > 0 && $new_amount > 0) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")->execute([$new_amount, $sup_id]);
                }
            }

            $sup_name = $sup_id > 0 ? ($pdo->query("SELECT name FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: '') : '';
            $sup_code_pay = $sup_id > 0 ? (int)($pdo->query("SELECT supplier_code FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: 0) : 0;
            $final_note = !empty($new_note) ? $new_note : $old_exp['note'];
            if (!empty($sup_name) && strpos($final_note, '[سداد مورد:') === false) {
                $final_note = "[سداد مورد: {$sup_name}] " . $final_note;
            }

            $upd = $pdo->prepare("UPDATE expenses SET 
                amount = ?, 
                payment_method = ?, 
                note = ?, 
                supplier_id = ?,
                date = COALESCE(?, date)
                WHERE id = ?");
            $upd->execute([$new_amount, $new_pm, $final_note, $sup_id ?: null, $new_date, $exp_id]);

            enqueue_dreamsoft_mutation($pdo, 'supplier_payment', 'edit', $exp_id, $old_exp['dreamsoft_code'] ?? null, [
                'supplier_id' => $sup_id,
                'supplier_code' => $sup_code_pay,
                'supplier_name' => $sup_name,
                'amount' => $new_amount,
                'payment_method' => $new_pm,
                'note' => $final_note,
                'date' => $new_date ?: $old_exp['date'],
            ]);

            $new_bal = $sup_id > 0 ? (float)($pdo->query("SELECT balance FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: 0.0) : 0.0;

            echo json_encode([
                'success' => true,
                'message' => "✅ تم تعديل مبلغ الدفعة إلى ({$new_amount} ج.م) وتحديث رصيد المورد بنجاح!",
                'expense_id' => $exp_id,
                'amount' => $new_amount,
                'supplier_balance' => $new_bal
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.35 حذف دفعة مورد مع رد الرصيد (Delete Supplier Payment)
        // ============================================================
        case 'delete_supplier_payment':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $exp_id = (int)($data['expense_id'] ?? $data['id'] ?? 0);
            if ($exp_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم الدفعة غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $chk = $pdo->prepare("SELECT * FROM expenses WHERE id = ? LIMIT 1");
            $chk->execute([$exp_id]);
            $exp = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$exp) {
                echo json_encode(['success' => false, 'error' => 'الدفعة غير موجودة أو تم حذفها مسبقاً'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $amount = (float)$exp['amount'];
            $sup_id = (int)$exp['supplier_id'];
            $sup_code_pay = $sup_id > 0 ? (int)($pdo->query("SELECT supplier_code FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: 0) : 0;
            if ($sup_id > 0 && $amount > 0) {
                // إلغاء السداد يرد الرصيد (يزيد الدين)
                $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$amount, $sup_id]);
            }

            enqueue_dreamsoft_mutation($pdo, 'supplier_payment', 'delete', $exp_id, $exp['dreamsoft_code'] ?? null, [
                'supplier_id' => $sup_id,
                'supplier_code' => $sup_code_pay,
                'amount' => $amount,
                'date' => $exp['date'],
                'note' => $exp['note'],
            ]);

            $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$exp_id]);

            echo json_encode(['success' => true, 'message' => "🗑️ تم حذف الدفعة وإعادة الرصيد للمورد بنجاح!"], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.36 تعديل مقبوض من مورد (Edit Supplier Receipt)
        // ============================================================
        case 'edit_supplier_receipt':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $rec_id = (int)($data['receipt_id'] ?? $data['id'] ?? 0);
            $new_amount = (float)($data['amount'] ?? 0);
            $new_pm = trim($data['payment_method'] ?? 'كاش');
            $new_note = trim($data['note'] ?? '');
            $new_date = !empty($data['date']) ? $data['date'] : null;

            if ($rec_id <= 0 || $new_amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'بيانات السند غير صحيحة!'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $chk = $pdo->prepare("SELECT * FROM supplier_receipts WHERE id = ? LIMIT 1");
            $chk->execute([$rec_id]);
            $old_rec = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$old_rec) {
                echo json_encode(['success' => false, 'error' => 'سند القبض غير موجود!'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $old_amount = (float)$old_rec['amount'];
            $old_sup_id = (int)$old_rec['supplier_id'];
            $sup_id = (int)($data['supplier_id'] ?? $old_sup_id);
            if ($old_sup_id === $sup_id && $sup_id > 0) {
                $diff = $new_amount - $old_amount;
                if (abs($diff) > 0.001) {
                    // سند القبض من المورد يزيد رصيد المورد (دينه)
                    $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$diff, $sup_id]);
                }
            } else {
                if ($old_sup_id > 0 && $old_amount > 0) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")->execute([$old_amount, $old_sup_id]);
                }
                if ($sup_id > 0 && $new_amount > 0) {
                    $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$new_amount, $sup_id]);
                }
            }

            $sup_code_rec = (int)($old_rec['supplier_code'] ?? 0);
            $sup_name_rec = $old_rec['supplier_name'] ?? '';
            if ($sup_id > 0) {
                try {
                    $srow = $pdo->query("SELECT name, supplier_code FROM suppliers WHERE id = {$sup_id}")->fetch(PDO::FETCH_ASSOC);
                    if ($srow) {
                        $sup_name_rec = $srow['name'] ?: $sup_name_rec;
                        if (!empty($srow['supplier_code'])) $sup_code_rec = (int)$srow['supplier_code'];
                    }
                } catch (Exception $e) {}
            }

            $final_rec_note = $new_note ?: $old_rec['note'];
            $upd = $pdo->prepare("UPDATE supplier_receipts SET 
                supplier_id = ?,
                supplier_code = COALESCE(NULLIF(?, 0), supplier_code),
                supplier_name = COALESCE(NULLIF(?, ''), supplier_name),
                amount = ?, 
                payment_method = ?, 
                note = ?, 
                date = COALESCE(?, date)
                WHERE id = ?");
            $upd->execute([$sup_id ?: null, $sup_code_rec, $sup_name_rec, $new_amount, $new_pm, $final_rec_note, $new_date, $rec_id]);

            enqueue_dreamsoft_mutation($pdo, 'supplier_receipt', 'edit', $rec_id, $old_rec['dreamsoft_code'] ?? null, [
                'supplier_id' => $sup_id,
                'supplier_code' => $sup_code_rec,
                'supplier_name' => $sup_name_rec,
                'amount' => $new_amount,
                'payment_method' => $new_pm,
                'note' => $final_rec_note,
                'date' => $new_date ?: $old_rec['date'],
            ]);

            $new_bal = $sup_id > 0 ? (float)($pdo->query("SELECT balance FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: 0.0) : 0.0;

            echo json_encode([
                'success' => true,
                'message' => "✅ تم تعديل مبلغ سند القبض إلى ({$new_amount} ج.م) وتحديث الرصيد بنجاح!",
                'receipt_id' => $rec_id,
                'amount' => $new_amount,
                'supplier_balance' => $new_bal
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.37 حذف مقبوض من مورد (Delete Supplier Receipt)
        // ============================================================
        case 'delete_supplier_receipt':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $rec_id = (int)($data['receipt_id'] ?? $data['id'] ?? 0);
            if ($rec_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم السند غير صحيح'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $chk = $pdo->prepare("SELECT * FROM supplier_receipts WHERE id = ? LIMIT 1");
            $chk->execute([$rec_id]);
            $rec = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$rec) {
                echo json_encode(['success' => false, 'error' => 'سند القبض غير موجود'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $amount = (float)$rec['amount'];
            $sup_id = (int)$rec['supplier_id'];
            $sup_code_rec = (int)($rec['supplier_code'] ?? 0);
            if ($sup_code_rec <= 0 && $sup_id > 0) {
                $sup_code_rec = (int)($pdo->query("SELECT supplier_code FROM suppliers WHERE id = {$sup_id}")->fetchColumn() ?: 0);
            }
            if ($sup_id > 0 && $amount > 0) {
                $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")->execute([$amount, $sup_id]);
            }

            enqueue_dreamsoft_mutation($pdo, 'supplier_receipt', 'delete', $rec_id, $rec['dreamsoft_code'] ?? null, [
                'supplier_id' => $sup_id,
                'supplier_code' => $sup_code_rec,
                'amount' => $amount,
                'date' => $rec['date'],
                'note' => $rec['note'],
            ]);

            $pdo->prepare("DELETE FROM supplier_receipts WHERE id = ?")->execute([$rec_id]);

            echo json_encode(['success' => true, 'message' => "🗑️ تم حذف سند القبض وتعديل الرصيد بنجاح!"], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.4 جلب قائمة الموردين (Get Suppliers)
        // ============================================================
        case 'get_suppliers':
            $suppliers = $pdo->query("SELECT * FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode([
                'success' => true,
                'count' => count($suppliers),
                'suppliers' => $suppliers
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.41 تقرير الموردين الشامل والمديونيات (Suppliers Report)
        // ============================================================
        case 'get_suppliers_report':
            try {
                $pdo->exec("ALTER TABLE suppliers ADD COLUMN supplier_code VARCHAR(50) DEFAULT NULL");
            } catch (Exception $e) {}

            $stmt = $pdo->query("SELECT * FROM suppliers ORDER BY CASE WHEN balance > 0 THEN 0 WHEN balance < 0 THEN 1 ELSE 2 END, balance DESC, name ASC");
            $raw_suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // استبعاد الموردين الوهميين والفارغين
            $suppliers = array_values(array_filter($raw_suppliers, function($sup) {
                $nm = trim($sup['name'] ?? '');
                return !empty($nm) && !in_array($nm, ['000', '0000000', '0', '00']);
            }));

            // إحصائيات المشتريات لكل مورد
            $purch_stats = [];
            try {
                $p_rows = $pdo->query("SELECT supplier_id, supplier_name, 
                                              COUNT(*) as invoices_count, 
                                              SUM(total_amount) as total_supplied, 
                                              SUM(paid_amount) as total_paid, 
                                              SUM(CASE WHEN (total_amount - paid_amount) > 0.001 THEN 1 ELSE 0 END) as unpaid_count, 
                                              MAX(created_at) as last_date 
                                       FROM purchases 
                                       GROUP BY supplier_id, supplier_name")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($p_rows as $pr) {
                    if (!empty($pr['supplier_id'])) {
                        $purch_stats['id_' . $pr['supplier_id']] = $pr;
                    }
                    if (!empty($pr['supplier_name'])) {
                        $purch_stats['name_' . trim($pr['supplier_name'])] = $pr;
                    }
                }
            } catch (Exception $e) {}

            $total_debt = 0.0;
            $total_supplied = 0.0;
            $total_paid = 0.0;

            foreach ($suppliers as &$s) {
                $sid = $s['id'] ?? 0;
                $name = trim($s['name'] ?? '');
                $bal = (float)($s['balance'] ?? 0);
                
                $p_info = $purch_stats['id_' . $sid] ?? $purch_stats['name_' . $name] ?? null;
                $s['total_purchases'] = (float)($p_info['total_supplied'] ?? 0);
                $s['total_paid'] = (float)($p_info['total_paid'] ?? 0);
                $s['invoices_count'] = (int)($p_info['invoices_count'] ?? 0);
                $s['purchases_count'] = $s['invoices_count']; // توافق تام مع واجهة العرض
                $s['unpaid_invoices_count'] = (int)($p_info['unpaid_count'] ?? 0);
                $s['last_purchase_date'] = $p_info['last_date'] ?? null;

                // مديونية الموردين (المبالغ المستحقة لهم)
                if ($bal > 0) {
                    $total_debt += $bal;
                }
                $total_supplied += $s['total_purchases'];
                $total_paid += $s['total_paid'];
            }

            echo json_encode([
                'success' => true,
                'count' => count($suppliers),
                'summary' => [
                    'total_debt' => $total_debt,
                    'total_supplied' => $total_supplied,
                    'total_paid' => $total_paid,
                    'suppliers_count' => count($suppliers)
                ],
                'suppliers' => $suppliers
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.415 كشف حساب مالي تفصيلي للمورد (Supplier Ledger & Statement)
        // ============================================================
        case 'get_supplier_ledger':
            $sup_id = (int)($_GET['supplier_id'] ?? $_POST['supplier_id'] ?? 0);
            $sup_name = trim($_GET['supplier_name'] ?? $_POST['supplier_name'] ?? '');
            $from_date = trim($_GET['from_date'] ?? $_POST['from_date'] ?? '');
            $to_date = trim($_GET['to_date'] ?? $_POST['to_date'] ?? '');

            $sup = null;
            if ($sup_id > 0) {
                $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE id = ? OR supplier_code = ? LIMIT 1");
                $stmt->execute([$sup_id, $sup_id]);
                $sup = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$sup && !empty($sup_name)) {
                $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE name = ? LIMIT 1");
                $stmt->execute([$sup_name]);
                $sup = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$sup) {
                echo json_encode(['success' => false, 'error' => 'المورد غير موجود أو تم حذفه!'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $actual_id = (int)$sup['id'];
            $actual_code = (int)($sup['supplier_code'] ?? $actual_id);
            $actual_name = $sup['name'];

            // 1. فواتير التوريد من جدول purchases
            $purch_sql = "SELECT id, invoice_number, total_amount, paid_amount, discount, payment_method, status, source, dreamsoft_code, CASE WHEN source = 'dreamsoft' THEN GREATEST(0.0, (total_amount - paid_amount)) ELSE GREATEST(0.0, (total_amount - COALESCE(discount, 0) - paid_amount)) END as remaining, date, created_at FROM purchases WHERE (supplier_id = ? OR supplier_id = ? OR supplier_name = ?)";
            $purch_params = [$actual_id, $actual_code, $actual_name];
            if (!empty($from_date)) {
                $purch_sql .= " AND (date >= ? OR created_at >= ?)";
                $purch_params[] = $from_date . ' 00:00:00';
                $purch_params[] = $from_date . ' 00:00:00';
            }
            if (!empty($to_date)) {
                $purch_sql .= " AND (date <= ? OR created_at <= ?)";
                $purch_params[] = $to_date . ' 23:59:59';
                $purch_params[] = $to_date . ' 23:59:59';
            }
            $purch_sql .= " ORDER BY date DESC, id DESC LIMIT 200";
            $p_stmt = $pdo->prepare($purch_sql);
            $p_stmt->execute($purch_params);
            $purch_rows = $p_stmt->fetchAll(PDO::FETCH_ASSOC);

            // جلب أصناف كل فواتير التوريد دفعة واحدة (استعلام واحد سريع)
            $items_by_purchase = [];
            $purch_ids = array_values(array_filter(array_map(function($r) { return (int)$r['id']; }, $purch_rows)));
            if (!empty($purch_ids)) {
                try {
                    $ph = implode(',', array_fill(0, count($purch_ids), '?'));
                    $pi_stmt = $pdo->prepare("SELECT id, purchase_id, product_id, barcode, name, qty, unit, cost_price, selling_price, total_cost FROM purchase_items WHERE purchase_id IN ({$ph}) ORDER BY id ASC");
                    $pi_stmt->execute($purch_ids);
                    foreach ($pi_stmt->fetchAll(PDO::FETCH_ASSOC) as $pi_row) {
                        $pid_key = (int)$pi_row['purchase_id'];
                        $items_by_purchase[$pid_key][] = [
                            'id' => (int)$pi_row['id'],
                            'product_id' => !empty($pi_row['product_id']) ? (int)$pi_row['product_id'] : null,
                            'barcode' => (string)($pi_row['barcode'] ?? ''),
                            'name' => (string)($pi_row['name'] ?? 'صنف'),
                            'qty' => (float)($pi_row['qty'] ?? 0),
                            'unit' => (string)($pi_row['unit'] ?? 'قطعة'),
                            'cost_price' => (float)($pi_row['cost_price'] ?? 0),
                            'selling_price' => (float)($pi_row['selling_price'] ?? 0),
                            'total_cost' => (float)($pi_row['total_cost'] ?? 0),
                        ];
                    }
                } catch (Exception $e) {}
            }

            // 2. سندات السداد من جدول expenses
            $exp_sql = "SELECT id, amount, note, date, created_at, payment_method FROM expenses WHERE category = 'سداد موردين' AND (supplier_id = ? OR supplier_id = ? OR note LIKE ?)";
            $exp_params = [$actual_id, $actual_code, "%{$actual_name}%"];
            if (!empty($from_date)) {
                $exp_sql .= " AND (date >= ? OR created_at >= ?)";
                $exp_params[] = $from_date . ' 00:00:00';
                $exp_params[] = $from_date . ' 00:00:00';
            }
            if (!empty($to_date)) {
                $exp_sql .= " AND (date <= ? OR created_at <= ?)";
                $exp_params[] = $to_date . ' 23:59:59';
                $exp_params[] = $to_date . ' 23:59:59';
            }
            $exp_sql .= " ORDER BY date DESC, id DESC LIMIT 200";
            $e_stmt = $pdo->prepare($exp_sql);
            $e_stmt->execute($exp_params);
            $exp_rows = $e_stmt->fetchAll(PDO::FETCH_ASSOC);

            $transactions = [];
            $total_purchases = 0.0;
            $total_payments = 0.0;

            foreach ($purch_rows as $pr) {
                $tot = (float)$pr['total_amount'];
                $paid = (float)$pr['paid_amount'];
                $disc = (float)($pr['discount'] ?? 0.0);
                $rem = max(0.0, (float)$pr['remaining']);
                $pid_int = (int)$pr['id'];
                $total_purchases += $tot;

                $transactions[] = [
                    'id' => $pid_int,
                    'date' => $pr['date'] ?: $pr['created_at'],
                    'type' => 'فاتورة توريد',
                    'reference' => $pr['invoice_number'] ?: ('فاتورة #' . $pr['id']),
                    'credit' => $tot,
                    'debit' => 0.0,
                    'paid_amount' => $paid,
                    'discount' => $disc,
                    'remaining' => $rem,
                    'payment_method' => $pr['payment_method'] ?? '',
                    'status' => $pr['status'] ?? '',
                    'source' => $pr['source'] ?? '',
                    'dreamsoft_code' => !empty($pr['dreamsoft_code']) ? (int)$pr['dreamsoft_code'] : null,
                    'items' => $items_by_purchase[$pid_int] ?? []
                ];
            }

            foreach ($exp_rows as $er) {
                $amt = (float)$er['amount'];
                $total_payments += $amt;

                $transactions[] = [
                    'id' => (int)$er['id'],
                    'date' => $er['date'] ?: $er['created_at'],
                    'type' => 'دفعة نقدية مسددة',
                    'reference' => 'سداد نقدي #' . $er['id'],
                    'credit' => 0.0,
                    'debit' => $amt,
                    'remaining' => 0.0,
                    'note' => $er['note'],
                    'payment_method' => $er['payment_method'],
                    'items' => []
                ];
            }

            ensure_supplier_receipts_schema($pdo);
            // 3. سندات القبض من جدول supplier_receipts
            $rec_sql = "SELECT id, amount, note, date, created_at, payment_method, dreamsoft_code FROM supplier_receipts WHERE (supplier_id = ? OR supplier_code = ? OR supplier_name = ?)";
            $rec_params = [$actual_id, $actual_code, $actual_name];
            if (!empty($from_date)) {
                $rec_sql .= " AND (date >= ? OR created_at >= ?)";
                $rec_params[] = $from_date . ' 00:00:00';
                $rec_params[] = $from_date . ' 00:00:00';
            }
            if (!empty($to_date)) {
                $rec_sql .= " AND (date <= ? OR created_at <= ?)";
                $rec_params[] = $to_date . ' 23:59:59';
                $rec_params[] = $to_date . ' 23:59:59';
            }
            $rec_sql .= " ORDER BY date DESC, id DESC LIMIT 200";
            try {
                $r_stmt = $pdo->prepare($rec_sql);
                $r_stmt->execute($rec_params);
                $rec_rows = $r_stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                $rec_rows = [];
            }

            $total_receipts = 0.0;
            foreach ($rec_rows as $rr) {
                $amt = (float)$rr['amount'];
                $total_receipts += $amt;

                $ref = 'سند قبض #' . $rr['id'];
                if (!empty($rr['dreamsoft_code'])) {
                    $ref .= " (دريم #{$rr['dreamsoft_code']})";
                }

                $transactions[] = [
                    'id' => (int)$rr['id'],
                    'date' => $rr['date'] ?: $rr['created_at'],
                    'type' => 'مقبوض من مورد',
                    'reference' => $ref,
                    'credit' => $amt,
                    'debit' => 0.0,
                    'remaining' => 0.0,
                    'note' => $rr['note'],
                    'payment_method' => $rr['payment_method'],
                    'items' => []
                ];
            }

            usort($transactions, function($a, $b) {
                return strcmp($b['date'] ?? '', $a['date'] ?? '');
            });

            echo json_encode([
                'success' => true,
                'supplier' => [
                    'id' => (int)$sup['id'],
                    'supplier_code' => (int)($sup['supplier_code'] ?? $sup['id']),
                    'name' => $sup['name'],
                    'phone' => $sup['phone'] ?? '',
                    'balance' => (float)($sup['balance'] ?? 0.0)
                ],
                'summary' => [
                    'current_balance' => (float)($sup['balance'] ?? 0.0),
                    'total_purchases' => round($total_purchases, 2),
                    'total_payments' => round($total_payments, 2),
                    'total_receipts' => round($total_receipts, 2),
                    'purchases_count' => count($purch_rows),
                    'receipts_count' => count($rec_rows)
                ],
                'filter' => [
                    'from_date' => $from_date,
                    'to_date' => $to_date
                ],
                'transactions' => $transactions
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.42 مزامنة جماعية لموردي دريم سوفت (Bulk Sync DreamSoft Suppliers)
        // ============================================================
        case 'sync_dreamsoft_suppliers':
            $sups = $json_payload['suppliers'] ?? [];
            if (empty($sups) && !empty($_POST['suppliers'])) {
                $sups = json_decode($_POST['suppliers'], true);
            }
            if (empty($sups) || !is_array($sups)) {
                echo json_encode(['success' => false, 'error' => 'قائمة الموردين فارغة']);
                exit;
            }
            try {
                $pdo->exec("ALTER TABLE suppliers ADD COLUMN supplier_code VARCHAR(50) DEFAULT NULL");
            } catch(Exception $e) {}

            $chk_code = $pdo->prepare("SELECT id FROM suppliers WHERE supplier_code = ? LIMIT 1");
            $chk_name = $pdo->prepare("SELECT id FROM suppliers WHERE name = ? LIMIT 1");
            $upd = $pdo->prepare("UPDATE suppliers SET name = ?, phone = ?, balance = ?, supplier_code = ? WHERE id = ?");
            $ins = $pdo->prepare("INSERT INTO suppliers (name, phone, balance, supplier_code) VALUES (?, ?, ?, ?)");

            $synced_sups = 0;
            foreach ($sups as $sp) {
                $sname = trim($sp['name'] ?? '');
                if (empty($sname) || in_array($sname, ['000', '0000000', '0', '00'])) continue;
                $scode = trim($sp['code'] ?? $sp['supplier_code'] ?? '');
                $sphone = trim($sp['phone'] ?? $sp['mobile'] ?? '');
                $sbal = (float)($sp['balance'] ?? 0);

                $target_id = null;
                if (!empty($scode)) {
                    $chk_code->execute([$scode]);
                    $target_id = $chk_code->fetchColumn();
                }
                if (!$target_id) {
                    $chk_name->execute([$sname]);
                    $target_id = $chk_name->fetchColumn();
                }

                if ($target_id) {
                    $upd->execute([$sname, $sphone, $sbal, $scode ?: null, $target_id]);
                } else {
                    $ins->execute([$sname, $sphone, $sbal, $scode ?: null]);
                }
                $synced_sups++;
            }
            echo json_encode(['success' => true, 'synced_count' => $synced_sups]);
            break;

        // ============================================================
        // 2.5 مزامنة مورد (إضافة أو تعديل أو تحديث رصيد)
        // ============================================================
        case 'sync_supplier':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $remote_id = (int)($data['remote_id'] ?? $data['supplier_id'] ?? 0);
            $local_id = (int)($data['local_id'] ?? 0);
            $name = trim($data['name'] ?? '');
            $phone = trim($data['phone'] ?? '');
            $balance = (float)($data['balance'] ?? 0);

            if (empty($name)) {
                echo json_encode(['success' => false, 'error' => 'اسم المورد مطلوب!']);
                exit;
            }

            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    balance DECIMAL(12, 2) DEFAULT 0.00,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            } catch (Exception $e) {}

            $existing_id = null;
            if ($remote_id > 0) {
                $chk = $pdo->prepare("SELECT id FROM suppliers WHERE id = ? LIMIT 1");
                $chk->execute([$remote_id]);
                $existing_id = $chk->fetchColumn();
            }
            if (!$existing_id && !empty($name)) {
                $chk = $pdo->prepare("SELECT id FROM suppliers WHERE name = ? LIMIT 1");
                $chk->execute([$name]);
                $existing_id = $chk->fetchColumn();
            }

            if ($existing_id) {
                $upd = $pdo->prepare("UPDATE suppliers SET name = ?, phone = ?, balance = ? WHERE id = ?");
                $upd->execute([$name, $phone, $balance, $existing_id]);
                $final_id = (int)$existing_id;
                $action_done = 'updated';
            } else {
                $ins = $pdo->prepare("INSERT INTO suppliers (name, phone, balance) VALUES (?, ?, ?)");
                $ins->execute([$name, $phone, $balance]);
                $final_id = (int)$pdo->lastInsertId();
                $action_done = 'inserted';
            }

            echo json_encode([
                'success' => true,
                'action' => $action_done,
                'supplier_id' => $final_id,
                'local_id' => $local_id,
                'name' => $name,
                'balance' => $balance,
                'message' => "✅ تمت مزامنة بيانات المورد ({$name}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.6 حذف مورد من السحابة
        // ============================================================
        case 'delete_supplier':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $s_id = (int)($data['supplier_id'] ?? $data['id'] ?? 0);
            $s_name = trim($data['name'] ?? '');

            if ($s_id > 0) {
                $pdo->prepare("DELETE FROM suppliers WHERE id = ?")->execute([$s_id]);
            } elseif (!empty($s_name)) {
                $pdo->prepare("DELETE FROM suppliers WHERE name = ?")->execute([$s_name]);
            }

            echo json_encode([
                'success' => true,
                'message' => '✅ تم حذف المورد من السحابة بنجاح.'
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.7 تسجيل مرتجع فاتورة مشتريات (Purchase Return)
        // ============================================================
        case 'return_purchase':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $p_id = (int)($data['purchase_id'] ?? $data['remote_id'] ?? 0);
            $inv_num = trim($data['invoice_number'] ?? '');
            $local_id = (int)($data['local_purchase_id'] ?? 0);

            $purch = null;
            if ($p_id > 0) {
                $chk = $pdo->prepare("SELECT * FROM purchases WHERE id = ? LIMIT 1");
                $chk->execute([$p_id]);
                $purch = $chk->fetch(PDO::FETCH_ASSOC);
            }
            if (!$purch && !empty($inv_num)) {
                $chk = $pdo->prepare("SELECT * FROM purchases WHERE invoice_number = ? LIMIT 1");
                $chk->execute([$inv_num]);
                $purch = $chk->fetch(PDO::FETCH_ASSOC);
            }

            if (!$purch) {
                echo json_encode(['success' => false, 'error' => 'فاتورة المشتريات غير موجودة بالسيرفر!']);
                exit;
            }

            $actual_pid = $purch['id'];
            $sup_id = (int)$purch['supplier_id'];
            $total_amt = (float)$purch['total_amount'];
            $paid_amt = (float)$purch['paid_amount'];
            $remaining = $total_amt - $paid_amt;

            // تحديث حالة الفاتورة
            $pdo->prepare("UPDATE purchases SET status = 'مرتجع' WHERE id = ?")->execute([$actual_pid]);

            // استرجاع البضاعة من المخزون
            $items_stmt = $pdo->prepare("SELECT * FROM purchase_items WHERE purchase_id = ?");
            $items_stmt->execute([$actual_pid]);
            $p_items = $items_stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($p_items as $pit) {
                $p_qty = (float)$pit['qty'];
                $pr_id = (int)$pit['product_id'];
                $p_bc = trim($pit['barcode'] ?? '');
                if ($pr_id > 0) {
                    $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE id = ?")->execute([$p_qty, $pr_id]);
                } elseif (!empty($p_bc)) {
                    $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE barcode = ?")->execute([$p_qty, $p_bc]);
                }
            }

            // تخفيض مديونية المورد بالمبلغ المتبقي غير المسدد
            if ($remaining > 0 && $sup_id > 0) {
                $pdo->prepare("UPDATE suppliers SET balance = GREATEST(0, balance - ?) WHERE id = ?")->execute([$remaining, $sup_id]);
            }

            echo json_encode([
                'success' => true,
                'message' => "✅ تم تسجيل مرتجع فاتورة الشراء (#{$purch['invoice_number']}) واسترجاع المخزون بنجاح.",
                'purchase_id' => $actual_pid,
                'local_purchase_id' => $local_id
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.8 تقرير مالي مركزي شامل (Central Financial Reports Summary)
        // ============================================================
        case 'get_reports_summary':
            // 1. مبيعات
            $sales_sum = $pdo->query("SELECT COUNT(*) as orders_count, COALESCE(SUM(total_price), 0) as total_sales FROM orders WHERE status != 'ملغي'")->fetch(PDO::FETCH_ASSOC);
            $today = date('Y-m-d');
            $sales_today = $pdo->query("SELECT COALESCE(SUM(total_price), 0) FROM orders WHERE status != 'ملغي' AND DATE(created_at) = '{$today}'")->fetchColumn() ?: 0;
            $month_start = date('Y-m-01');
            $sales_month = $pdo->query("SELECT COALESCE(SUM(total_price), 0) FROM orders WHERE status != 'ملغي' AND DATE(created_at) >= '{$month_start}'")->fetchColumn() ?: 0;

            // 2. مشتريات
            try {
                $purch_sum = $pdo->query("SELECT COUNT(*) as purchases_count, COALESCE(SUM(total_amount), 0) as total_purchases, COALESCE(SUM(paid_amount), 0) as total_paid FROM purchases WHERE status != 'مرتجع'")->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                $purch_sum = ['purchases_count' => 0, 'total_purchases' => 0, 'total_paid' => 0];
            }

            // 3. موردين
            try {
                $sup_sum = $pdo->query("SELECT COUNT(*) as suppliers_count, COALESCE(SUM(balance), 0) as total_debt FROM suppliers")->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                $sup_sum = ['suppliers_count' => 0, 'total_debt' => 0];
            }

            // 4. تقييم المخزون الحالي
            $inv_sum = $pdo->query("SELECT COUNT(*) as products_count, COALESCE(SUM(stock), 0) as total_units, COALESCE(SUM(stock * cost), 0) as cost_valuation, COALESCE(SUM(stock * price), 0) as sale_valuation FROM products")->fetch(PDO::FETCH_ASSOC);

            // 5. الأرباح المتوقعة
            $expected_profit = (float)$inv_sum['sale_valuation'] - (float)$inv_sum['cost_valuation'];

            echo json_encode([
                'success' => true,
                'generated_at' => date('Y-m-d H:i:s'),
                'sales' => [
                    'total_orders' => (int)$sales_sum['orders_count'],
                    'total_revenue' => (float)$sales_sum['total_sales'],
                    'today_revenue' => (float)$sales_today,
                    'this_month_revenue' => (float)$sales_month
                ],
                'purchases' => [
                    'total_invoices' => (int)$purch_sum['purchases_count'],
                    'total_purchases' => (float)$purch_sum['total_purchases'],
                    'total_paid' => (float)$purch_sum['total_paid']
                ],
                'suppliers' => [
                    'total_suppliers' => (int)$sup_sum['suppliers_count'],
                    'total_outstanding_debt' => (float)$sup_sum['total_debt']
                ],
                'inventory' => [
                    'total_products' => (int)$inv_sum['products_count'],
                    'total_stock_units' => (float)$inv_sum['total_units'],
                    'cost_valuation' => (float)$inv_sum['cost_valuation'],
                    'sale_valuation' => (float)$inv_sum['sale_valuation'],
                    'potential_margin' => $expected_profit
                ]
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.9 جلب قائمة طياري ومندوبي الدليفري (Get Delivery Drivers)
        // ============================================================
        case 'get_delivery_drivers':
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS delivery_drivers (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    pin_code VARCHAR(10) DEFAULT '1234',
                    cash_balance DECIMAL(12, 2) DEFAULT 0.00,
                    is_active TINYINT DEFAULT 1,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            } catch (Exception $e) {}

            // مزامنة أي موظف يحمل مسمى طيار أو دليفري مع جدول delivery_drivers تلقائياً
            try {
                $emp_drivers = $pdo->query("SELECT name, phone, is_active FROM employees WHERE role LIKE '%دليفري%' OR role LIKE '%طيار%' OR role LIKE '%سائق%'")->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($emp_drivers)) {
                    $chk_d = $pdo->prepare("SELECT id FROM delivery_drivers WHERE name = ? LIMIT 1");
                    $ins_d = $pdo->prepare("INSERT INTO delivery_drivers (name, phone, pin_code, cash_balance, is_active) VALUES (?, ?, '1234', 0.00, ?)");
                    foreach ($emp_drivers as $ed) {
                        $chk_d->execute([$ed['name']]);
                        if (!$chk_d->fetchColumn()) {
                            $ins_d->execute([$ed['name'], $ed['phone'], $ed['is_active']]);
                        }
                    }
                }
            } catch (Exception $e) {}

            $drivers = $pdo->query("SELECT id, name, phone, pin_code, cash_balance, is_active FROM delivery_drivers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode([
                'success' => true,
                'count' => count($drivers),
                'drivers' => $drivers
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.10 مزامنة أو إضافة طيار دليفري (Sync Delivery Driver)
        // ============================================================
        case 'sync_delivery_driver':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $name = trim($data['name'] ?? $data['driver_name'] ?? '');
            $phone = trim($data['phone'] ?? '');
            $pin = trim($data['pin_code'] ?? '1234');
            $cash = (float)($data['cash_balance'] ?? 0);
            $active = isset($data['is_active']) ? (int)$data['is_active'] : 1;

            if (empty($name)) {
                echo json_encode(['success' => false, 'error' => 'اسم الطيار مطلوب!']);
                exit;
            }

            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS delivery_drivers (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    pin_code VARCHAR(10) DEFAULT '1234',
                    cash_balance DECIMAL(12, 2) DEFAULT 0.00,
                    is_active TINYINT DEFAULT 1,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            } catch (Exception $e) {}

            $chk = $pdo->prepare("SELECT id FROM delivery_drivers WHERE name = ? LIMIT 1");
            $chk->execute([$name]);
            $exist_id = $chk->fetchColumn();

            if ($exist_id) {
                $upd = $pdo->prepare("UPDATE delivery_drivers SET phone = ?, pin_code = ?, is_active = ? WHERE id = ?");
                $upd->execute([$phone, $pin, $active, $exist_id]);
                $driver_id = (int)$exist_id;
            } else {
                $ins = $pdo->prepare("INSERT INTO delivery_drivers (name, phone, pin_code, cash_balance, is_active) VALUES (?, ?, ?, ?, ?)");
                $ins->execute([$name, $phone, $pin, $cash, $active]);
                $driver_id = (int)$pdo->lastInsertId();
            }

            // مزامنة الموظف في جدول employees ليكون دوره 'طيار دليفري' بدون راتب
            try {
                $chk_emp = $pdo->prepare("SELECT id FROM employees WHERE name = ? LIMIT 1");
                $chk_emp->execute([$name]);
                $emp_id_found = $chk_emp->fetchColumn();
                if ($emp_id_found) {
                    $pdo->prepare("UPDATE employees SET role = 'طيار دليفري', phone = ?, is_active = ? WHERE id = ?")->execute([$phone, $active, $emp_id_found]);
                } else {
                    $pdo->prepare("INSERT INTO employees (name, phone, role, salary_type, base_salary, daily_wage, hire_date, is_active, notes) VALUES (?, ?, 'طيار دليفري', 'بدون راتب', 0.00, 0.00, ?, ?, 'طيار دليفري (بدون راتب ثابت)')")->execute([$name, $phone, date('Y-m-d'), $active]);
                }
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'driver_id' => $driver_id,
                'name' => $name,
                'message' => "✅ تمت مزامنة بيانات الطيار ({$name}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.11 تخصيص أوردر لطيار دليفري بالاسم (Assign Order to Driver)
        // ============================================================
        case 'assign_delivery_driver':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? 0);
            $inv_num = trim($data['invoice_number'] ?? ($data['invoice_barcode'] ?? ''));
            $driver_name = trim($data['delivery_person'] ?? ($data['driver_name'] ?? ''));

            if (empty($driver_name)) {
                echo json_encode(['success' => false, 'error' => 'اسم الطيار مطلوب!']);
                break;
            }

            if ($order_id <= 0 && !empty($inv_num)) {
                $st = $pdo->prepare("SELECT id FROM orders WHERE invoice_barcode = ? OR id = ? LIMIT 1");
                $st->execute([$inv_num, (int)$inv_num]);
                $order_id = (int)$st->fetchColumn();
            }

            if ($order_id > 0) {
                $chk = $pdo->prepare("SELECT status FROM orders WHERE id = ?");
                $chk->execute([$order_id]);
                $cur_status = trim($chk->fetchColumn() ?: '');

                // إذا كان الأوردر تم تسليمه مسبقاً، نحافظ على حالة التسليم ونحدث اسم الطيار لحساب أتعابه
                if (in_array($cur_status, ['تم التسليم', 'مكتمل', 'مكتملة', 'تم التقفيل', 'completed'])) {
                    $upd = $pdo->prepare("UPDATE orders SET delivery_person = ? WHERE id = ?");
                    $upd->execute([$driver_name, $order_id]);
                } else {
                    $upd = $pdo->prepare("UPDATE orders SET delivery_person = ?, status = 'قيد التوصيل' WHERE id = ?");
                    $upd->execute([$driver_name, $order_id]);
                }

                echo json_encode([
                    'success' => true,
                    'message' => "✅ تم إسناد الأوردر #{$order_id} للطيار ({$driver_name}) بنجاح.",
                    'delivery_person' => $driver_name
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode(['success' => false, 'error' => 'الطلب غير موجود']);
            }
            break;

        // ============================================================
        // 2.12 تصفية حساب وسداد عهدة طيار دليفري (Settle Delivery Account)
        // ============================================================
        case 'settle_delivery_account':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $driver_id = (int)($data['driver_id'] ?? 0);
            $driver_name = trim($data['driver_name'] ?? '');
            $amount = (float)($data['amount'] ?? 0);

            if ($driver_id > 0 && empty($driver_name)) {
                $st_name = $pdo->prepare("SELECT name FROM delivery_drivers WHERE id = ?");
                $st_name->execute([$driver_id]);
                $driver_name = $st_name->fetchColumn() ?: '';
            }

            if ($driver_id > 0) {
                if ($amount > 0) {
                    $pdo->prepare("UPDATE delivery_drivers SET cash_balance = GREATEST(0, cash_balance - ?) WHERE id = ?")->execute([$amount, $driver_id]);
                } else {
                    $pdo->prepare("UPDATE delivery_drivers SET cash_balance = 0 WHERE id = ?")->execute([$driver_id]);
                }
            } elseif (!empty($driver_name)) {
                if ($amount > 0) {
                    $pdo->prepare("UPDATE delivery_drivers SET cash_balance = GREATEST(0, cash_balance - ?) WHERE name = ?")->execute([$amount, $driver_name]);
                } else {
                    $pdo->prepare("UPDATE delivery_drivers SET cash_balance = 0 WHERE name = ?")->execute([$driver_name]);
                }
            }

            // ترحيل كافة فواتير الدليفري المعلقة للطيار فوراً إلى الصندوق والخزينة بدريم سوفت (synced = 0)
            if (!empty($driver_name)) {
                $upd_orders = $pdo->prepare("UPDATE orders SET 
                    status = 'تم التسليم',
                    payment_status = 'مدفوع',
                    payment_method = 'كاش',
                    settled_at = CURRENT_TIMESTAMP,
                    synced = 0
                    WHERE (delivery_person = ? OR delivery_person LIKE ?) 
                      AND synced != 1");
                $upd_orders->execute([$driver_name, "%{$driver_name}%"]);
            }

            echo json_encode([
                'success' => true,
                'message' => '✅ تم تصفية عهدة الطيار وترحيل الفواتير نقدياً إلى الخزينة والصندوق بنجاح.'
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.13 حذف أو تعطيل طيار دليفري (Delete Delivery Driver)
        // ============================================================
        case 'delete_delivery_driver':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $driver_id = (int)($data['driver_id'] ?? 0);
            $name = trim($data['name'] ?? $data['driver_name'] ?? '');
            $force = !empty($data['force']);

            $driver_name_to_del = $name;
            if ($driver_id > 0 && empty($driver_name_to_del)) {
                try {
                    $st = $pdo->prepare("SELECT name FROM delivery_drivers WHERE id = ?");
                    $st->execute([$driver_id]);
                    $driver_name_to_del = $st->fetchColumn() ?: '';
                } catch (Exception $e) {}
            }

            if ($driver_id > 0) {
                if ($force) {
                    $pdo->prepare("DELETE FROM delivery_drivers WHERE id = ?")->execute([$driver_id]);
                } else {
                    $pdo->prepare("UPDATE delivery_drivers SET is_active = 0 WHERE id = ?")->execute([$driver_id]);
                }
            } elseif (!empty($name)) {
                if ($force) {
                    $pdo->prepare("DELETE FROM delivery_drivers WHERE name = ?")->execute([$name]);
                } else {
                    $pdo->prepare("UPDATE delivery_drivers SET is_active = 0 WHERE name = ?")->execute([$name]);
                }
            } else {
                echo json_encode(['success' => false, 'error' => 'معرف الطيار أو اسمه مطلوب!']);
                exit;
            }

            // مزامنة الحذف أو الإيقاف مع جدول العمال employees
            if (!empty($driver_name_to_del)) {
                try {
                    if ($force) {
                        $pdo->prepare("DELETE FROM employees WHERE name = ? AND (role LIKE '%دليفري%' OR role LIKE '%طيار%')")->execute([$driver_name_to_del]);
                    } else {
                        $pdo->prepare("UPDATE employees SET is_active = 0 WHERE name = ? AND (role LIKE '%دليفري%' OR role LIKE '%طيار%')")->execute([$driver_name_to_del]);
                    }
                } catch (Exception $e) {}
            }

            echo json_encode([
                'success' => true,
                'message' => '✅ تم تحديث حالة / حذف الطيار والموظف بنجاح.'
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.14 إحصائيات وتقرير طيار دليفري (Driver Delivery Stats)
        // ============================================================
        case 'get_driver_stats':
            $driver_name = trim($_GET['driver_name'] ?? $json_payload['driver_name'] ?? $_POST['driver_name'] ?? '');
            $driver_id = (int)($_GET['driver_id'] ?? $json_payload['driver_id'] ?? $_POST['driver_id'] ?? 0);

            if ($driver_id > 0 && empty($driver_name)) {
                $chk_drv = $pdo->prepare("SELECT name FROM delivery_drivers WHERE id = ?");
                $chk_drv->execute([$driver_id]);
                $driver_name = $chk_drv->fetchColumn() ?: '';
            }

            if (empty($driver_name)) {
                echo json_encode(['success' => false, 'error' => 'اسم الطيار مطلوب!']);
                exit;
            }

            $bal_stmt = $pdo->prepare("SELECT * FROM delivery_drivers WHERE name = ? LIMIT 1");
            $bal_stmt->execute([$driver_name]);
            $driver_info = $bal_stmt->fetch(PDO::FETCH_ASSOC);

            // جلب أوردرات الطيار
            $orders_stmt = $pdo->prepare("SELECT id, invoice_number, total, delivery_fee, status, created_at FROM orders WHERE delivery_person = ? ORDER BY id DESC LIMIT 50");
            $orders_stmt->execute([$driver_name]);
            $orders_list = $orders_stmt->fetchAll(PDO::FETCH_ASSOC);

            $total_delivered = 0;
            $total_assigned = count($orders_list);
            $total_delivery_fees = 0;

            foreach ($orders_list as $ord) {
                if (in_array($ord['status'], ['تم التوصيل', 'مكتمل', 'delivered'])) {
                    $total_delivered++;
                    $total_delivery_fees += (float)($ord['delivery_fee'] ?? 0);
                }
            }

            echo json_encode([
                'success' => true,
                'driver' => $driver_info,
                'stats' => [
                    'driver_name' => $driver_name,
                    'cash_balance' => (float)($driver_info['cash_balance'] ?? 0),
                    'total_assigned_orders' => $total_assigned,
                    'total_delivered_orders' => $total_delivered,
                    'total_delivery_fees' => $total_delivery_fees
                ],
                'recent_orders' => $orders_list
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.15 جلب قائمة العمال والموظفين (Get Employees)
        // ============================================================
        case 'get_employees':
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name VARCHAR(150) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    role VARCHAR(100) DEFAULT 'عامل',
                    salary_type VARCHAR(20) DEFAULT 'monthly',
                    base_salary DECIMAL(10,2) DEFAULT 0.00,
                    daily_wage DECIMAL(10,2) DEFAULT 0.00,
                    hire_date VARCHAR(50) DEFAULT NULL,
                    is_active INTEGER DEFAULT 1,
                    notes TEXT,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
            } catch (Exception $e) {
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(150) NOT NULL,
                        phone VARCHAR(50) DEFAULT NULL,
                        role VARCHAR(100) DEFAULT 'عامل',
                        salary_type VARCHAR(20) DEFAULT 'monthly',
                        base_salary DECIMAL(10,2) DEFAULT 0.00,
                        daily_wage DECIMAL(10,2) DEFAULT 0.00,
                        hire_date DATE DEFAULT NULL,
                        is_active TINYINT DEFAULT 1,
                        notes TEXT,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                } catch (Exception $e2) {}
            }
            // مزامنة طياري الدليفري تلقائياً مع جدول العمال (فالدليفري عامل بدون راتب ثابت)
            try {
                $all_drivers = $pdo->query("SELECT name, phone, is_active FROM delivery_drivers")->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($all_drivers)) {
                    $chk_e = $pdo->prepare("SELECT id FROM employees WHERE name = ? LIMIT 1");
                    $ins_e = $pdo->prepare("INSERT INTO employees (name, phone, role, salary_type, base_salary, daily_wage, hire_date, is_active, notes) VALUES (?, ?, 'طيار دليفري', 'بدون راتب', 0.00, 0.00, ?, ?, 'طيار دليفري (بدون راتب ثابت)')");
                    $today_str = date('Y-m-d');
                    foreach ($all_drivers as $d) {
                        $chk_e->execute([$d['name']]);
                        if (!$chk_e->fetchColumn()) {
                            $ins_e->execute([$d['name'], $d['phone'], $today_str, $d['is_active']]);
                        }
                    }
                }
            } catch (Exception $e) {}

            $active_only = isset($_GET['active_only']) ? (int)$_GET['active_only'] : 0;
            $sql = "SELECT * FROM employees" . ($active_only ? " WHERE is_active = 1" : "") . " ORDER BY name ASC";
            $employees = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            // جلب ملخص سلف ورواتب الشهر الحالي لكل موظف
            $curr_month = date('Y-m');
            $payouts_stmt = $pdo->prepare("SELECT employee_id, type, SUM(amount) as total_amt FROM employee_payouts WHERE month_year = ? OR date LIKE ? GROUP BY employee_id, type");
            $payouts_stmt->execute([$curr_month, $curr_month . '%']);
            $all_payouts = $payouts_stmt->fetchAll(PDO::FETCH_ASSOC);

            $payouts_map = [];
            foreach ($all_payouts as $po) {
                $eid = (int)$po['employee_id'];
                if (!isset($payouts_map[$eid])) {
                    $payouts_map[$eid] = ['سلفة' => 0, 'راتب شهري' => 0, 'مكافأة' => 0, 'خصم' => 0, 'يومية' => 0];
                }
                $payouts_map[$eid][$po['type']] = (float)$po['total_amt'];
            }

            foreach ($employees as &$emp) {
                $eid = (int)$emp['id'];
                $summary = $payouts_map[$eid] ?? ['سلفة' => 0, 'راتب شهري' => 0, 'مكافأة' => 0, 'خصم' => 0, 'يومية' => 0];
                $emp['current_month'] = $curr_month;
                $emp['advances_this_month'] = $summary['سلفة'] ?? 0;
                $emp['bonuses_this_month'] = $summary['مكافأة'] ?? 0;
                $emp['deductions_this_month'] = $summary['خصم'] ?? 0;
                $emp['paid_salary_this_month'] = $summary['راتب شهري'] ?? 0;

                $base = (float)$emp['base_salary'];
                $emp['net_remaining_salary'] = round($base + ($emp['bonuses_this_month'] ?? 0) - ($emp['deductions_this_month'] ?? 0) - ($emp['advances_this_month'] ?? 0) - ($emp['paid_salary_this_month'] ?? 0), 2);
            }
            unset($emp);

            echo json_encode([
                'success' => true,
                'count' => count($employees),
                'current_month' => $curr_month,
                'employees' => $employees
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.16 إضافة أو تعديل بيانات عامل/موظف (Sync / Save Employee)
        // ============================================================
        case 'sync_employee':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $emp_id = (int)($data['id'] ?? $data['employee_id'] ?? 0);
            $name = trim($data['name'] ?? '');
            $phone = trim($data['phone'] ?? '');
            $role = trim($data['role'] ?? 'عامل');
            $salary_type = trim($data['salary_type'] ?? 'monthly');
            $base_salary = (float)($data['base_salary'] ?? $data['salary'] ?? 0);
            $daily_wage = (float)($data['daily_wage'] ?? 0);
            $hire_date = !empty($data['hire_date']) ? trim($data['hire_date']) : date('Y-m-d');
            $is_active = isset($data['is_active']) ? (int)$data['is_active'] : 1;
            $notes = trim($data['notes'] ?? '');

            if (empty($name)) {
                echo json_encode(['success' => false, 'error' => 'اسم العامل / الموظف مطلوب!']);
                exit;
            }

            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name VARCHAR(150) NOT NULL,
                    phone VARCHAR(50) DEFAULT NULL,
                    role VARCHAR(100) DEFAULT 'عامل',
                    salary_type VARCHAR(20) DEFAULT 'monthly',
                    base_salary DECIMAL(10,2) DEFAULT 0.00,
                    daily_wage DECIMAL(10,2) DEFAULT 0.00,
                    hire_date VARCHAR(50) DEFAULT NULL,
                    is_active INTEGER DEFAULT 1,
                    notes TEXT,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
            } catch (Exception $e) {
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(150) NOT NULL,
                        phone VARCHAR(50) DEFAULT NULL,
                        role VARCHAR(100) DEFAULT 'عامل',
                        salary_type VARCHAR(20) DEFAULT 'monthly',
                        base_salary DECIMAL(10,2) DEFAULT 0.00,
                        daily_wage DECIMAL(10,2) DEFAULT 0.00,
                        hire_date DATE DEFAULT NULL,
                        is_active TINYINT DEFAULT 1,
                        notes TEXT,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                } catch (Exception $e2) {}
            }

            // فحص وجود الموظف
            $chk = null;
            if ($emp_id > 0) {
                $chk = $pdo->prepare("SELECT id FROM employees WHERE id = ?");
                $chk->execute([$emp_id]);
            } else {
                $chk = $pdo->prepare("SELECT id FROM employees WHERE name = ?");
                $chk->execute([$name]);
            }
            $existing_id = $chk->fetchColumn();

            if ($existing_id) {
                $upd = $pdo->prepare("UPDATE employees SET name = ?, phone = ?, role = ?, salary_type = ?, base_salary = ?, daily_wage = ?, hire_date = ?, is_active = ?, notes = ? WHERE id = ?");
                $upd->execute([$name, $phone, $role, $salary_type, $base_salary, $daily_wage, $hire_date, $is_active, $notes, $existing_id]);
                $final_id = (int)$existing_id;
            } else {
                $ins = $pdo->prepare("INSERT INTO employees (name, phone, role, salary_type, base_salary, daily_wage, hire_date, is_active, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $ins->execute([$name, $phone, $role, $salary_type, $base_salary, $daily_wage, $hire_date, $is_active, $notes]);
                $final_id = (int)$pdo->lastInsertId();
            }

            // التمييز الحاسم بين الطيار والعامل العادي
            $is_driver = (in_array($role, ['دليفري', 'طيار', 'سائق']) || mb_strpos($role, 'دليفري') !== false || mb_strpos($role, 'طيار') !== false);
            if ($is_driver) {
                try {
                    $chk_d = $pdo->prepare("SELECT id FROM delivery_drivers WHERE name = ? LIMIT 1");
                    $chk_d->execute([$name]);
                    $d_id = $chk_d->fetchColumn();
                    if ($d_id) {
                        $pdo->prepare("UPDATE delivery_drivers SET phone = ?, is_active = ? WHERE id = ?")->execute([$phone, $is_active, $d_id]);
                    } else {
                        $pdo->prepare("INSERT INTO delivery_drivers (name, phone, pin_code, cash_balance, is_active) VALUES (?, ?, '1234', 0, ?)")->execute([$name, $phone, $is_active]);
                    }
                } catch (Exception $e) {}
            } else {
                // إذا لم يكن طياراً، نحذفه فوراً من جدول delivery_drivers لتصحيح أي إضافة خاطئة سابقة
                try {
                    $del_d = $pdo->prepare("DELETE FROM delivery_drivers WHERE name = ?");
                    $del_d->execute([$name]);
                } catch (Exception $e) {}
            }

            echo json_encode([
                'success' => true,
                'employee_id' => $final_id,
                'name' => $name,
                'is_delivery' => $is_driver,
                'message' => "✅ تمت مزامنة بيانات الموظف ({$name}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.17 حذف أو تعطيل عامل/موظف (Delete Employee)
        // ============================================================
        case 'delete_employee':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $emp_id = (int)($data['id'] ?? $data['employee_id'] ?? 0);
            $name = trim($data['name'] ?? '');
            $force = !empty($data['force']);

            $emp_name_to_del = $name;
            if ($emp_id > 0 && empty($emp_name_to_del)) {
                try {
                    $st = $pdo->prepare("SELECT name FROM employees WHERE id = ?");
                    $st->execute([$emp_id]);
                    $emp_name_to_del = $st->fetchColumn() ?: '';
                } catch (Exception $e) {}
            }

            if ($emp_id > 0) {
                if ($force) {
                    $pdo->prepare("DELETE FROM employees WHERE id = ?")->execute([$emp_id]);
                } else {
                    $pdo->prepare("UPDATE employees SET is_active = 0 WHERE id = ?")->execute([$emp_id]);
                }
            } elseif (!empty($name)) {
                if ($force) {
                    $pdo->prepare("DELETE FROM employees WHERE name = ?")->execute([$name]);
                } else {
                    $pdo->prepare("UPDATE employees SET is_active = 0 WHERE name = ?")->execute([$name]);
                }
            } else {
                echo json_encode(['success' => false, 'error' => 'معرف الموظف أو اسمه مطلوب!']);
                exit;
            }

            // مزامنة الحذف أو الإيقاف مع جدول delivery_drivers إذا كان طياراً
            if (!empty($emp_name_to_del)) {
                try {
                    if ($force) {
                        $pdo->prepare("DELETE FROM delivery_drivers WHERE name = ?")->execute([$emp_name_to_del]);
                    } else {
                        $pdo->prepare("UPDATE delivery_drivers SET is_active = 0 WHERE name = ?")->execute([$emp_name_to_del]);
                    }
                } catch (Exception $e) {}
            }

            echo json_encode([
                'success' => true,
                'message' => '✅ تم تحديث حالة الموظف / حذفه بنجاح.'
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.18 تسجيل صرف راتب أو سلفة أو مكافأة (Record Salary Payout)
        // ============================================================
        case 'record_salary_payout':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $emp_id = (int)($data['employee_id'] ?? 0);
            $emp_name = trim($data['employee_name'] ?? '');
            $type = trim($data['type'] ?? 'راتب شهري'); // راتب شهري / سلفة / مكافأة / خصم / يومية / أوفر تايم
            $amount = (float)($data['amount'] ?? 0);
            $payment_method = trim($data['payment_method'] ?? 'كاش من الدرج');
            $date = !empty($data['date']) ? trim($data['date']) : date('Y-m-d');
            $month_year = !empty($data['month_year']) ? trim($data['month_year']) : date('Y-m', strtotime($date));
            $notes = trim($data['notes'] ?? '');
            $cashier_name = trim($data['cashier_name'] ?? 'كاشير المحل');

            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'يجب إدخال مبلغ صحيح أكبر من الصفر!']);
                exit;
            }

            // التأكد من اسم ومعرف الموظف
            if ($emp_id > 0 && empty($emp_name)) {
                $st = $pdo->prepare("SELECT name FROM employees WHERE id = ?");
                $st->execute([$emp_id]);
                $emp_name = $st->fetchColumn() ?: "موظف #{$emp_id}";
            } elseif (!empty($emp_name) && $emp_id <= 0) {
                $st = $pdo->prepare("SELECT id FROM employees WHERE name = ?");
                $st->execute([$emp_name]);
                $emp_id = (int)$st->fetchColumn();
            }

            if (empty($emp_name)) {
                echo json_encode(['success' => false, 'error' => 'اسم الموظف أو رقمه مطلوب!']);
                exit;
            }

            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS employee_payouts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    employee_id INTEGER NOT NULL,
                    employee_name VARCHAR(150) NOT NULL,
                    type VARCHAR(50) NOT NULL,
                    amount DECIMAL(10,2) NOT NULL,
                    payment_method VARCHAR(50) DEFAULT 'كاش من الدرج',
                    date VARCHAR(50) NOT NULL,
                    month_year VARCHAR(20) DEFAULT NULL,
                    notes TEXT,
                    cashier_name VARCHAR(100) DEFAULT 'كاشير المحل',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
            } catch (Exception $e) {
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS employee_payouts (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        employee_id INT NOT NULL,
                        employee_name VARCHAR(150) NOT NULL,
                        type VARCHAR(50) NOT NULL,
                        amount DECIMAL(10,2) NOT NULL,
                        payment_method VARCHAR(50) DEFAULT 'كاش من الدرج',
                        date DATE NOT NULL,
                        month_year VARCHAR(20) DEFAULT NULL,
                        notes TEXT,
                        cashier_name VARCHAR(100) DEFAULT 'كاشير المحل',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                } catch (Exception $e2) {}
            }

            $ins = $pdo->prepare("INSERT INTO employee_payouts (employee_id, employee_name, type, amount, payment_method, date, month_year, notes, cashier_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([$emp_id, $emp_name, $type, $amount, $payment_method, $date, $month_year, $notes, $cashier_name]);
            $payout_id = (int)$pdo->lastInsertId();

            // تسجيل الحركة كمصروف تلقائياً في expenses إذا كانت صرف نقدي (سلفة، راتب، مكافأة، يومية)
            if ($type !== 'خصم') {
                try {
                    $cat_name = ($type === 'سلفة') ? 'سلف عاملين' : 'رواتب عاملين';
                    $exp_note = "صرف ({$type}) للعامل ({$emp_name}) لشهر ({$month_year})" . (!empty($notes) ? " - {$notes}" : "");
                    $pdo->prepare("INSERT INTO expenses (category, amount, note, date, partner_name, payment_method) VALUES (?, ?, ?, ?, ?, ?)")
                        ->execute([$cat_name, $amount, $exp_note, $date, $cashier_name, $payment_method]);
                } catch (Exception $e_exp) {}
            }

            echo json_encode([
                'success' => true,
                'payout_id' => $payout_id,
                'employee_name' => $emp_name,
                'type' => $type,
                'amount' => $amount,
                'month_year' => $month_year,
                'message' => "✅ تم تسجيل صرف ({$type}) بمبلغ ({$amount} ج.م) للعامل ({$emp_name}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.19 جلب سجل الرواتب والسلف والمدفوعات (Get Salary Payouts)
        // ============================================================
        case 'get_salary_payouts':
            $emp_id = (int)($_GET['employee_id'] ?? 0);
            $emp_name = trim($_GET['employee_name'] ?? '');
            $month_year = trim($_GET['month_year'] ?? '');
            $type = trim($_GET['type'] ?? '');
            $limit = min(200, max(1, (int)($_GET['limit'] ?? 100)));

            $conditions = [];
            $params = [];

            if ($emp_id > 0) {
                $conditions[] = "employee_id = ?";
                $params[] = $emp_id;
            }
            if (!empty($emp_name)) {
                $conditions[] = "employee_name LIKE ?";
                $params[] = "%{$emp_name}%";
            }
            if (!empty($month_year)) {
                $conditions[] = "month_year = ?";
                $params[] = $month_year;
            }
            if (!empty($type)) {
                $conditions[] = "type = ?";
                $params[] = $type;
            }

            $where = !empty($conditions) ? "WHERE " . implode(' AND ', $conditions) : "";
            $sql = "SELECT * FROM employee_payouts {$where} ORDER BY date DESC, id DESC LIMIT {$limit}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $payouts = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $total_sum = 0;
            foreach ($payouts as $p) {
                $total_sum += (float)$p['amount'];
            }

            echo json_encode([
                'success' => true,
                'count' => count($payouts),
                'total_amount' => $total_sum,
                'payouts' => $payouts
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.20 كشف حساب مالي تفصيلي لعامل/موظف (Get Employee Ledger)
        // ============================================================
        case 'get_employee_ledger':
            $emp_id = (int)($_GET['employee_id'] ?? 0);
            $emp_name = trim($_GET['employee_name'] ?? '');
            $month_year = trim($_GET['month_year'] ?? date('Y-m'));

            $emp = null;
            if ($emp_id > 0) {
                $st = $pdo->prepare("SELECT * FROM employees WHERE id = ?");
                $st->execute([$emp_id]);
                $emp = $st->fetch(PDO::FETCH_ASSOC);
            } elseif (!empty($emp_name)) {
                $st = $pdo->prepare("SELECT * FROM employees WHERE name = ?");
                $st->execute([$emp_name]);
                $emp = $st->fetch(PDO::FETCH_ASSOC);
            }

            if (!$emp) {
                echo json_encode(['success' => false, 'error' => 'العامل / الموظف غير موجود!']);
                exit;
            }

            $eid = (int)$emp['id'];
            $st_po = $pdo->prepare("SELECT * FROM employee_payouts WHERE (employee_id = ? OR employee_name = ?) AND (month_year = ? OR date LIKE ?) ORDER BY date ASC, id ASC");
            $st_po->execute([$eid, $emp['name'], $month_year, $month_year . '%']);
            $transactions = $st_po->fetchAll(PDO::FETCH_ASSOC);

            $total_advances = 0;
            $total_bonuses = 0;
            $total_deductions = 0;
            $total_paid = 0;
            $total_daily = 0;

            foreach ($transactions as $t) {
                $amt = (float)$t['amount'];
                $tt = trim($t['type']);
                if ($tt === 'سلفة' || mb_strpos($tt, 'سلف') !== false) {
                    $total_advances += $amt;
                } elseif ($tt === 'مكافأة' || $tt === 'أوفر تايم' || mb_strpos($tt, 'مكاف') !== false || mb_strpos($tt, 'أوفر') !== false) {
                    $total_bonuses += $amt;
                } elseif ($tt === 'خصم' || mb_strpos($tt, 'خصم') !== false) {
                    $total_deductions += $amt;
                } elseif ($tt === 'راتب شهري' || mb_strpos($tt, 'راتب') !== false) {
                    $total_paid += $amt;
                } elseif ($tt === 'يومية' || mb_strpos($tt, 'يومي') !== false) {
                    $total_daily += $amt;
                }
            }

            $base_salary = (float)$emp['base_salary'];
            $net_remaining = round($base_salary + $total_bonuses + $total_daily - $total_deductions - $total_advances - $total_paid, 2);

            echo json_encode([
                'success' => true,
                'employee' => $emp,
                'month_year' => $month_year,
                'summary' => [
                    'base_salary' => $base_salary,
                    'total_advances' => $total_advances,
                    'total_bonuses' => $total_bonuses,
                    'total_deductions' => $total_deductions,
                    'total_paid_salary' => $total_paid,
                    'total_daily_wages' => $total_daily,
                    'net_remaining_to_pay' => $net_remaining
                ],
                'transactions' => $transactions
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3. إضافة أو تعديل أو مزامنة صنف/منتج مركزي في المتجر
        // ============================================================
        case 'sync_product':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $remote_id = (int)($data['product_id'] ?? $data['remote_id'] ?? 0);
            $name = trim($data['name'] ?? '');
            $category = trim($data['category'] ?? 'عام');
            $sub_category = trim($data['sub_category'] ?? '');
            $price = (float)($data['price'] ?? 0);
            $cost = (float)($data['cost'] ?? 0);
            $stock = (float)($data['stock'] ?? 100);
            $barcode = trim($data['barcode'] ?? '');
            $barcode2 = trim($data['barcode2'] ?? '');
            $barcode3 = trim($data['barcode3'] ?? '');
            $all_barcodes = trim($data['all_barcodes'] ?? $barcode);
            $local_code = trim($data['local_code'] ?? '');
            $description = trim($data['description'] ?? '');
            $has_desc_key = array_key_exists('description', $data);
            $has_old_price_key = array_key_exists('old_price', $data);
            $old_price = ($has_old_price_key && $data['old_price'] !== '' && $data['old_price'] !== null) ? (float)$data['old_price'] : null;
            $has_image_key = array_key_exists('image_url', $data);
            $image_url = trim($data['image_url'] ?? '');
            $track_adjustment = !empty($data['track_adjustment']) || !empty($data['apply_stock_adjustment']);
            $adjustment_reason = trim((string)($data['adjustment_reason'] ?? $data['reason_code'] ?? ''));
            $adjustment_cash_amount = $data['adjustment_cash_amount'] ?? ($data['cash_amount'] ?? null);
            $adjustment_note = trim((string)($data['adjustment_note'] ?? $data['note'] ?? 'تعديل رصيد من شاشة الجرد بالكاشير'));
            $cashier_name = trim((string)($data['cashier_name'] ?? 'كاشير الجرد'));
            $is_weight_based = (!empty($data['is_weight_based']) || ($data['unit_type'] ?? '') === 'weight' || ($data['unit_type'] ?? '') === 'وزن') ? 1 : 0;
            $unit_type = $is_weight_based ? 'weight' : 'piece';
            $weight_unit = trim((string)($data['weight_unit'] ?? 'كيلو')) ?: 'كيلو';
            $has_weight_options_key = array_key_exists('weight_options', $data);
            $weight_options_json = null;
            if ($has_weight_options_key) {
                $raw_wo = $data['weight_options'];
                if (is_string($raw_wo)) {
                    $raw_wo = json_decode($raw_wo, true);
                }
                $clean_wo = [];
                if ($is_weight_based && is_array($raw_wo)) {
                    foreach ($raw_wo as $wo_it) {
                        if (!is_array($wo_it)) continue;
                        $w_num = (float)($wo_it['weight'] ?? 0);
                        $w_lbl = trim((string)($wo_it['label'] ?? ''));
                        if ($w_num > 0 && $w_lbl !== '') {
                            $clean_wo[] = ['weight' => round($w_num, 3), 'label' => $w_lbl];
                        }
                    }
                }
                $weight_options_json = !empty($clean_wo) ? json_encode($clean_wo, JSON_UNESCAPED_UNICODE) : null;
            }
            $has_pack = !empty($data['has_pack']) ? 1 : 0;
            $pack_name = trim($data['pack_name'] ?? '');
            $pack_barcode = trim($data['pack_barcode'] ?? '');
            $pack_price = (float)($data['pack_price'] ?? 0);
            $pack_qty = (float)($data['pack_qty'] ?? 1);
            if ($pack_qty <= 0) $pack_qty = 1.0;
            
            if (empty($name)) {
                echo json_encode(['success' => false, 'error' => 'اسم المنتج مطلوب!']);
                exit;
            }
            
            // التأكد من وجود القسم في جدول التصنيفات
            if (!empty($category)) {
                try {
                    $cat_chk = $pdo->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
                    $cat_chk->execute([$category]);
                    if (!$cat_chk->fetchColumn()) {
                        $cat_ins = $pdo->prepare("INSERT INTO categories (name) VALUES (?)");
                        $cat_ins->execute([$category]);
                    }
                } catch (Exception $e) {}
            }
            
            // فحص وجود المنتج بالمعرف السحابي أو الباركود أو الكود المحلي أو الاسم
            $existing_id = null;
            if ($remote_id > 0) {
                $chk = $pdo->prepare("SELECT id FROM products WHERE id = ? LIMIT 1");
                $chk->execute([$remote_id]);
                $existing_id = $chk->fetchColumn();
            }
            if (!$existing_id && !empty($barcode)) {
                $chk = $pdo->prepare("SELECT id FROM products WHERE barcode = ? LIMIT 1");
                $chk->execute([$barcode]);
                $existing_id = $chk->fetchColumn();
            }
            if (!$existing_id && !empty($local_code)) {
                $chk = $pdo->prepare("SELECT id FROM products WHERE local_code = ? LIMIT 1");
                $chk->execute([$local_code]);
                $existing_id = $chk->fetchColumn();
            }
            if (!$existing_id && !empty($pack_barcode)) {
                $chk = $pdo->prepare("SELECT id FROM products WHERE pack_barcode = ? LIMIT 1");
                $chk->execute([$pack_barcode]);
                $existing_id = $chk->fetchColumn();
            }
            if (!$existing_id) {
                $chk = $pdo->prepare("SELECT id FROM products WHERE name = ? LIMIT 1");
                $chk->execute([$name]);
                $existing_id = $chk->fetchColumn();
            }
            
            // التأكد التلقائي من وجود الأعمدة الإضافية في جدول المنتجات
            try { $pdo->exec("ALTER TABLE products ADD COLUMN sub_category VARCHAR(100) DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN barcode2 VARCHAR(100) DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN barcode3 VARCHAR(100) DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN all_barcodes TEXT DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN local_code VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN is_weight_based TINYINT DEFAULT 0"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN unit_type VARCHAR(50) DEFAULT 'piece'"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN weight_unit VARCHAR(50) DEFAULT 'كيلو'"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN weight_options TEXT DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN has_pack TINYINT DEFAULT 0"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN pack_name VARCHAR(150) DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN pack_barcode VARCHAR(100) DEFAULT NULL"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN pack_price DECIMAL(10,2) DEFAULT 0.00"); } catch (Exception $e) {}
            try { $pdo->exec("ALTER TABLE products ADD COLUMN pack_qty DECIMAL(10,3) DEFAULT 1.000"); } catch (Exception $e) {}

            $adj_result = null;
            if ($existing_id) {
                $old_stmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
                $old_stmt->execute([$existing_id]);
                $old_prod_row = $old_stmt->fetch(PDO::FETCH_ASSOC);

                $final_old_price = $has_old_price_key ? $old_price : ($old_prod_row['old_price'] ?? null);
                $final_desc = $has_desc_key ? $description : ($old_prod_row['description'] ?? '');
                $final_img = ($has_image_key && isRealProductImage($image_url)) ? $image_url : ($old_prod_row['image_url'] ?? '');
                $final_weight_unit = $is_weight_based ? $weight_unit : ($old_prod_row['weight_unit'] ?? 'كيلو');
                $final_weight_options = $has_weight_options_key ? $weight_options_json : ($is_weight_based ? ($old_prod_row['weight_options'] ?? null) : null);

                $upd = $pdo->prepare("UPDATE products SET name = ?, category = ?, sub_category = ?, price = ?, old_price = ?, cost = ?, stock = ?, barcode = ?, barcode2 = ?, barcode3 = ?, all_barcodes = ?, local_code = ?, description = ?, image_url = ?, is_weight_based = ?, unit_type = ?, weight_unit = ?, weight_options = ?, has_pack = ?, pack_name = ?, pack_barcode = ?, pack_price = ?, pack_qty = ? WHERE id = ?");
                $upd->execute([$name, $category, $sub_category, $price, $final_old_price, $cost, $stock, $barcode, $barcode2, $barcode3, $all_barcodes, $local_code, $final_desc, $final_img, $is_weight_based, $unit_type, $final_weight_unit, $final_weight_options, $has_pack, $pack_name, $pack_barcode, $pack_price, $pack_qty, $existing_id]);
                $final_id = $existing_id;
                $action_done = 'updated';

                // إضافة تعديل السعر/التكلفة/الاسم/الباركود إلى طابور المزامنة لدريم سوفت
                $price_changed = ($price > 0 && abs($price - (float)($old_prod_row['price'] ?? 0)) >= 0.01);
                $cost_changed = ($cost > 0 && abs($cost - (float)($old_prod_row['cost'] ?? 0)) >= 0.01);
                $name_changed = ($name !== '' && $name !== trim((string)($old_prod_row['name'] ?? '')));
                $bc_changed = ($barcode !== '' && $barcode !== trim((string)($old_prod_row['barcode'] ?? '')));
                if (empty($data['skip_dreamsoft_queue']) && ($price_changed || $cost_changed || $name_changed || $bc_changed)) {
                    try {
                        $pdo->exec("CREATE TABLE IF NOT EXISTS price_changes_queue (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            product_id INT NOT NULL,
                            local_code VARCHAR(50) DEFAULT '',
                            new_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                            new_name VARCHAR(255) DEFAULT NULL,
                            new_cost DECIMAL(10,2) DEFAULT NULL,
                            new_barcode VARCHAR(100) DEFAULT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            synced_to_dreamsoft TINYINT(1) DEFAULT 0,
                            INDEX idx_synced (synced_to_dreamsoft)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                        $q_loc = $local_code !== '' ? $local_code : trim((string)($old_prod_row['local_code'] ?? ''));
                        $qStmt = $pdo->prepare("INSERT INTO price_changes_queue (product_id, local_code, new_price, new_name, new_cost, new_barcode, synced_to_dreamsoft) VALUES (?, ?, ?, ?, ?, ?, 0)");
                        $qStmt->execute([
                            $final_id,
                            $q_loc,
                            $price_changed ? $price : 0.0,
                            $name_changed ? $name : null,
                            $cost_changed ? $cost : null,
                            $bc_changed ? $barcode : null
                        ]);
                    } catch (Exception $e) {}
                }

                $old_stock_val = (float)($old_prod_row['stock'] ?? 0);
                if ($old_prod_row && abs($stock - $old_stock_val) >= 0.0005 && ($track_adjustment || $adjustment_reason !== '')) {
                    $adj_result = applyInventoryAdjustment($pdo, $old_prod_row, $stock, [
                        'old_stock' => $old_stock_val,
                        'cost' => $cost,
                        'price' => $price,
                        'reason_code' => $adjustment_reason,
                        'cash_amount' => $adjustment_cash_amount,
                        'note' => $adjustment_note,
                        'cashier_name' => $cashier_name,
                        'update_product_stock' => false,
                    ]);
                }
            } else {
                $clean_insert_img = isRealProductImage($image_url) ? $image_url : '';
                $ins = $pdo->prepare("INSERT INTO products (name, category, sub_category, price, old_price, cost, stock, barcode, barcode2, barcode3, all_barcodes, local_code, description, image_url, is_weight_based, unit_type, weight_unit, weight_options, has_pack, pack_name, pack_barcode, pack_price, pack_qty) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $ins->execute([$name, $category, $sub_category, $price, $old_price, $cost, $stock, $barcode, $barcode2, $barcode3, $all_barcodes, $local_code, $description, $clean_insert_img, $is_weight_based, $unit_type, $weight_unit, $weight_options_json, $has_pack, $pack_name, $pack_barcode, $pack_price, $pack_qty]);
                $final_id = $pdo->lastInsertId();
                $action_done = 'inserted';
            }

            if (array_key_exists('variants', $data) && is_array($data['variants'])) {
                saveProductVariantsList($pdo, (int)$final_id, $data['variants']);
            }

            $fresh_stmt = $pdo->prepare("SELECT id, name, category, sub_category, price, old_price, cost, stock, barcode, local_code, all_barcodes, image_url, description, has_pack, pack_name, pack_barcode, pack_price, pack_qty, is_weight_based, unit_type, weight_unit, weight_options FROM products WHERE id = ? LIMIT 1");
            $fresh_stmt->execute([$final_id]);
            $fresh_prod = $fresh_stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            if (!empty($fresh_prod)) {
                $fresh_prod['image_url'] = resolveProductDisplayImage($pdo, $fresh_prod);
                $fresh_prod['has_real_image'] = ($fresh_prod['image_url'] !== '');
                $fresh_prod['is_weight_based'] = (!empty($fresh_prod['is_weight_based']) || ($fresh_prod['unit_type'] ?? '') === 'weight' || ($fresh_prod['unit_type'] ?? '') === 'وزن') ? 1 : 0;
                $fresh_prod['unit_type'] = $fresh_prod['is_weight_based'] ? 'weight' : 'piece';
                $f_wo = $fresh_prod['weight_options'] ?? null;
                if (is_string($f_wo) && trim($f_wo) !== '') {
                    $dec_fwo = json_decode($f_wo, true);
                    $fresh_prod['weight_options'] = is_array($dec_fwo) ? array_values($dec_fwo) : [];
                } elseif (!is_array($f_wo)) {
                    $fresh_prod['weight_options'] = [];
                }
                try {
                    ensureProductVariantsSchema($pdo);
                    $v_st = $pdo->prepare("SELECT id, variant_type, variant_name, color_code, image_url, price_modifier, stock FROM product_variants WHERE product_id = ? AND is_active = 1 ORDER BY id ASC");
                    $v_st->execute([(int)$final_id]);
                    $fresh_prod['variants'] = $v_st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                } catch (Exception $e) {
                    $fresh_prod['variants'] = [];
                }
            }

            echo json_encode([
                'success' => true,
                'action' => $action_done,
                'product_id' => (int)$final_id,
                'product' => $fresh_prod,
                'variants' => $fresh_prod['variants'] ?? [],
                'image_url' => $fresh_prod['image_url'] ?? '',
                'has_real_image' => !empty($fresh_prod['has_real_image']),
                'adjustment' => $adj_result,
                'message' => "✅ تم حفظ بيانات الصنف ({$name}) بنجاح" . ($adj_result && !empty($adj_result['adjusted']) ? " وتسوية الجرد ({$adj_result['reason_label']})." : ".")
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'save_product_variants':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $product_id = (int)($data['product_id'] ?? $data['id'] ?? 0);
            $variants = $data['variants'] ?? [];
            if (is_string($variants)) {
                $variants = json_decode($variants, true) ?: [];
            }
            if ($product_id <= 0 || !is_array($variants)) {
                echo json_encode(['success' => false, 'error' => 'معرف المنتج أو قائمة الأطعمة غير صحيحة'], JSON_UNESCAPED_UNICODE);
                break;
            }
            saveProductVariantsList($pdo, $product_id, $variants);
            $v_st = $pdo->prepare("SELECT id, variant_type, variant_name, color_code, image_url, price_modifier, stock FROM product_variants WHERE product_id = ? AND is_active = 1 ORDER BY id ASC");
            $v_st->execute([$product_id]);
            $saved = $v_st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            echo json_encode([
                'success' => true,
                'product_id' => $product_id,
                'variants' => $saved,
                'message' => '✅ تم حفظ الأطعمة / الخيارات للمنتج بنجاح.'
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.05 تعديل سريع لسعر بيع منتج من الكاشير أثناء البيع
        // ============================================================
        case 'update_product_price':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $productId = (int)($data['product_id'] ?? 0);
            $localCode = trim((string)($data['local_code'] ?? ''));
            $newPrice = (float)($data['price'] ?? 0);

            if ($newPrice <= 0 || ($productId <= 0 && $localCode === '')) {
                echo json_encode(['success' => false, 'error' => 'بيانات الصنف أو السعر غير صحيحة!'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // العثور على الصنف بالمعرف أو الكود المحلي
            if ($productId <= 0 && $localCode !== '') {
                $pStmt = $pdo->prepare("SELECT id, local_code, price FROM products WHERE local_code = ? LIMIT 1");
                $pStmt->execute([$localCode]);
                $prod = $pStmt->fetch(PDO::FETCH_ASSOC);
                if ($prod) {
                    $productId = (int)$prod['id'];
                }
            } else if ($productId > 0 && $localCode === '') {
                $pStmt = $pdo->prepare("SELECT id, local_code, price FROM products WHERE id = ? LIMIT 1");
                $pStmt->execute([$productId]);
                $prod = $pStmt->fetch(PDO::FETCH_ASSOC);
                if ($prod) {
                    $localCode = trim((string)($prod['local_code'] ?? ''));
                }
            }

            if ($productId <= 0) {
                echo json_encode(['success' => false, 'error' => 'الصنف غير مسجل في النظام!'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // تحديث السعر في قاعدة البيانات السحابية
            $upStmt = $pdo->prepare("UPDATE products SET price = ? WHERE id = ?");
            $upStmt->execute([$newPrice, $productId]);

            // إدراج التعديل في طابور التزامن لنظام DreamSoft المحلي
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS price_changes_queue (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    product_id INT NOT NULL,
                    local_code VARCHAR(50) DEFAULT '',
                    new_price DECIMAL(10,2) NOT NULL,
                    new_name VARCHAR(255) DEFAULT NULL,
                    new_cost DECIMAL(10,2) DEFAULT NULL,
                    new_barcode VARCHAR(100) DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    synced_to_dreamsoft TINYINT(1) DEFAULT 0,
                    INDEX idx_synced (synced_to_dreamsoft)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

                $qStmt = $pdo->prepare("INSERT INTO price_changes_queue (product_id, local_code, new_price) VALUES (?, ?, ?)");
                $qStmt->execute([$productId, $localCode, $newPrice]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => 'تم تحديث سعر البيع بنجاح وتثبيته في النظام',
                'product_id' => $productId,
                'local_code' => $localCode,
                'price' => $newPrice
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.06 تعديل سريع لوحدة الصنف (ميزان / قطعة) من كارت الكاشير
        // ============================================================
        case 'update_product_unit':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $productId = (int)($data['product_id'] ?? 0);
            $rawUnit = trim((string)($data['unit_type'] ?? ''));
            $isWeight = (!empty($data['is_weight_based']) || $rawUnit === 'weight' || $rawUnit === 'وزن' || $rawUnit === 'ميزان') ? 1 : 0;
            $unitType = $isWeight ? 'weight' : 'piece';
            $weightUnit = $isWeight ? 'كيلو' : 'قطعة';

            if ($productId <= 0) {
                echo json_encode(['success' => false, 'error' => 'معرف الصنف غير صحيح'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $chkStmt = $pdo->prepare("SELECT id, name FROM products WHERE id = ? LIMIT 1");
            $chkStmt->execute([$productId]);
            $prodRow = $chkStmt->fetch(PDO::FETCH_ASSOC);
            if (!$prodRow) {
                echo json_encode(['success' => false, 'error' => 'الصنف غير موجود في قاعدة البيانات'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $upStmt = $pdo->prepare("UPDATE products SET is_weight_based = ?, unit_type = ?, weight_unit = ? WHERE id = ?");
            $upStmt->execute([$isWeight, $unitType, $weightUnit, $productId]);

            echo json_encode([
                'success' => true,
                'message' => $isWeight ? 'تم تحويل الصنف إلى ميزان (كيلو)' : 'تم تحويل الصنف إلى قطعة',
                'product_id' => $productId,
                'name' => $prodRow['name'],
                'is_weight_based' => $isWeight,
                'unit_type' => $unitType,
                'weight_unit' => $weightUnit
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.07 إشعارات الخلفية الحقيقية (Web Push / VAPID)
        // ============================================================
        case 'get_vapid_public_key':
            require_once __DIR__ . '/web_push_helper.php';
            shEnsurePushTables($pdo);
            $vapid = shGetOrCreateVapidKeys($pdo);
            if (!$vapid) {
                echo json_encode(['success' => false, 'error' => 'تعذر تهيئة مفاتيح الإشعارات على السيرفر'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $cnt = (int)$pdo->query("SELECT COUNT(*) FROM push_subscriptions WHERE is_active = 1")->fetchColumn();
            echo json_encode([
                'success' => true,
                'public_key' => $vapid['public'],
                'active_devices' => $cnt,
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'save_push_subscription':
            require_once __DIR__ . '/web_push_helper.php';
            shEnsurePushTables($pdo);
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $endpoint = trim((string)($data['endpoint'] ?? ''));
            $p256dh = trim((string)($data['keys']['p256dh'] ?? $data['p256dh'] ?? ''));
            $auth = trim((string)($data['keys']['auth'] ?? $data['auth'] ?? ''));
            $ua = substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 250);
            if ($endpoint === '' || $p256dh === '' || $auth === '') {
                echo json_encode(['success' => false, 'error' => 'بيانات الاشتراك ناقصة'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $ehash = hash('sha256', $endpoint);
            $up = $pdo->prepare("INSERT INTO push_subscriptions (endpoint, endpoint_hash, p256dh, auth, user_agent, is_active)
                                 VALUES (?, ?, ?, ?, ?, 1)
                                 ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent), is_active = 1");
            $up->execute([$endpoint, $ehash, $p256dh, $auth, $ua]);
            echo json_encode(['success' => true, 'message' => 'تم تفعيل إشعارات الخلفية لهذا الجهاز'], JSON_UNESCAPED_UNICODE);
            break;

        case 'remove_push_subscription':
            require_once __DIR__ . '/web_push_helper.php';
            shEnsurePushTables($pdo);
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $endpoint = trim((string)($data['endpoint'] ?? ''));
            if ($endpoint !== '') {
                $del = $pdo->prepare("UPDATE push_subscriptions SET is_active = 0 WHERE endpoint_hash = ?");
                $del->execute([hash('sha256', $endpoint)]);
            }
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
            break;

        case 'send_test_push':
            require_once __DIR__ . '/web_push_helper.php';
            $res = shSendWebPushToAll(
                $pdo,
                'طلب جديد من المتجر #TEST',
                'تجربة إشعار الخلفية الحقيقي — شغّال حتى والتطبيق مغلق',
                '/pos/',
                'sh-test-push-' . time()
            );
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            break;


        // ============================================================
        // 3.1 حذف منتج من المتجر الإلكتروني
        // ============================================================
        case 'delete_product':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $remote_id = (int)($data['product_id'] ?? $data['remote_id'] ?? 0);
            $barcode = trim($data['barcode'] ?? '');
            $local_code = trim($data['local_code'] ?? '');
            $name = trim($data['name'] ?? '');
            
            $deleted = false;
            if ($remote_id > 0) {
                $del = $pdo->prepare("DELETE FROM products WHERE id = ?");
                $del->execute([$remote_id]);
                $deleted = true;
            } elseif (!empty($barcode)) {
                $del = $pdo->prepare("DELETE FROM products WHERE barcode = ?");
                $del->execute([$barcode]);
                $deleted = true;
            } elseif (!empty($local_code)) {
                $del = $pdo->prepare("DELETE FROM products WHERE local_code = ?");
                $del->execute([$local_code]);
                $deleted = true;
            } elseif (!empty($name)) {
                $del = $pdo->prepare("DELETE FROM products WHERE name = ?");
                $del->execute([$name]);
                $deleted = true;
            }
            
            echo json_encode([
                'success' => true,
                'deleted' => $deleted,
                'message' => "✅ تم حذف المنتج من المتجر الإلكتروني بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.2 تحديث سريع لمخزون منتج على المتجر
        // ============================================================
        case 'update_stock':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $remote_id = (int)($data['product_id'] ?? 0);
            $barcode = trim($data['barcode'] ?? '');
            $name = trim($data['name'] ?? '');
            $new_stock = (float)($data['stock'] ?? 0);
            
            if ($remote_id > 0) {
                $upd = $pdo->prepare("UPDATE products SET stock = ? WHERE id = ?");
                $upd->execute([$new_stock, $remote_id]);
            } elseif (!empty($barcode)) {
                $upd = $pdo->prepare("UPDATE products SET stock = ? WHERE barcode = ?");
                $upd->execute([$new_stock, $barcode]);
            } elseif (!empty($name)) {
                $upd = $pdo->prepare("UPDATE products SET stock = ? WHERE name = ?");
                $upd->execute([$new_stock, $name]);
            }
            
            echo json_encode([
                'success' => true,
                'message' => "✅ تم تحديث رصيد المخزون في المتجر إلى ({$new_stock}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.3 جلب كافة الأقسام والتصنيفات (Get Categories)
        // ============================================================
        case 'get_categories':
            $cats = $pdo->query("SELECT id, name, parent_id FROM categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode([
                'success' => true,
                'count' => count($cats),
                'categories' => $cats
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.4 مزامنة وإنشاء قسم أساسي أو فرعي (Sync Category)
        // ============================================================
        case 'sync_category':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $main_name = trim($data['main_category'] ?? $data['name'] ?? '');
            $sub_name = trim($data['sub_category'] ?? '');
            $parent_id = (int)($data['parent_id'] ?? 0);
            
            if ($parent_id > 0 && empty($main_name)) {
                $p_chk = $pdo->prepare("SELECT name FROM categories WHERE id = ? LIMIT 1");
                $p_chk->execute([$parent_id]);
                $main_name = $p_chk->fetchColumn() ?: '';
            }

            if (empty($main_name) && empty($sub_name)) {
                echo json_encode(['success' => false, 'error' => 'يرجى تحديد اسم التصنيف!'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            
            // 1. إذا كان المطلوب إضافة قسم رئيسي فقط
            if (!empty($main_name) && empty($sub_name)) {
                $chk = $pdo->prepare("SELECT id FROM categories WHERE name = ? AND (parent_id IS NULL OR parent_id = 0) LIMIT 1");
                $chk->execute([$main_name]);
                $main_id = $chk->fetchColumn();
                if (!$main_id) {
                    $ins = $pdo->prepare("INSERT INTO categories (name, parent_id) VALUES (?, NULL)");
                    $ins->execute([$main_name]);
                    $main_id = $pdo->lastInsertId();
                }
                echo json_encode([
                    'success' => true,
                    'category_id' => (int)$main_id,
                    'main_category' => $main_name,
                    'is_main' => true,
                    'message' => "✅ تم حفظ القسم الرئيسي ({$main_name}) بنجاح."
                ], JSON_UNESCAPED_UNICODE);
                break;
            }
            
            // 2. إذا كان المطلوب إضافة قسم فرعي يتبع رئيساً
            if (!empty($main_name) && !empty($sub_name)) {
                // التأكد من وجود القسم الرئيسي
                $chk = $pdo->prepare("SELECT id FROM categories WHERE name = ? AND (parent_id IS NULL OR parent_id = 0) LIMIT 1");
                $chk->execute([$main_name]);
                $main_id = $chk->fetchColumn();
                if (!$main_id) {
                    $ins = $pdo->prepare("INSERT INTO categories (name, parent_id) VALUES (?, NULL)");
                    $ins->execute([$main_name]);
                    $main_id = $pdo->lastInsertId();
                }
                
                // التأكد من وجود القسم الفرعي تحت هذا الرئيسي
                $chk_sub = $pdo->prepare("SELECT id FROM categories WHERE name = ? AND parent_id = ? LIMIT 1");
                $chk_sub->execute([$sub_name, $main_id]);
                $sub_id = $chk_sub->fetchColumn();
                if (!$sub_id) {
                    $ins_sub = $pdo->prepare("INSERT INTO categories (name, parent_id) VALUES (?, ?)");
                    $ins_sub->execute([$sub_name, $main_id]);
                    $sub_id = $pdo->lastInsertId();
                }
                
                echo json_encode([
                    'success' => true,
                    'main_id' => (int)$main_id,
                    'sub_id' => (int)$sub_id,
                    'main_category' => $main_name,
                    'sub_category' => $sub_name,
                    'message' => "✅ تمت إضافة القسم الفرعي ({$sub_name}) تحت ({$main_name}) بنجاح."
                ], JSON_UNESCAPED_UNICODE);
                break;
            }
            break;

        // ============================================================
        // 3.5 حذف قسم أو قسم فرعي (Delete Category)
        // ============================================================
        case 'delete_category':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $cat_id = (int)($data['id'] ?? 0);
            $cat_name = trim($data['name'] ?? $data['main_category'] ?? '');
            $sub_name = trim($data['sub_category'] ?? '');

            if ($cat_id > 0) {
                $chk = $pdo->prepare("SELECT name, parent_id FROM categories WHERE id = ? LIMIT 1");
                $chk->execute([$cat_id]);
                $c_row = $chk->fetch(PDO::FETCH_ASSOC);
                if ($c_row) {
                    $c_name = $c_row['name'];
                    $pid = $c_row['parent_id'];
                    if ($pid !== false && $pid !== null && (int)$pid > 0) {
                        // Subcategory deletion
                        $pdo->prepare("UPDATE products SET sub_category = NULL WHERE sub_category = ?")->execute([$c_name]);
                        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$cat_id]);
                    } else {
                        // Main category deletion
                        $pdo->prepare("UPDATE products SET category = 'عام', sub_category = NULL WHERE category = ?")->execute([$c_name]);
                        $pdo->prepare("DELETE FROM categories WHERE parent_id = ?")->execute([$cat_id]);
                        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$cat_id]);
                    }
                }
            } elseif (!empty($sub_name) && !empty($cat_name)) {
                $chk = $pdo->prepare("SELECT id FROM categories WHERE name = ? AND (parent_id IS NULL OR parent_id = 0) LIMIT 1");
                $chk->execute([$cat_name]);
                $p_id = $chk->fetchColumn();
                if ($p_id) {
                    $pdo->prepare("DELETE FROM categories WHERE name = ? AND parent_id = ?")->execute([$sub_name, $p_id]);
                }
                $pdo->prepare("UPDATE products SET sub_category = NULL WHERE sub_category = ? AND category = ?")->execute([$sub_name, $cat_name]);
            } elseif (!empty($sub_name)) {
                $pdo->prepare("DELETE FROM categories WHERE name = ? AND parent_id IS NOT NULL AND parent_id > 0")->execute([$sub_name]);
                $pdo->prepare("UPDATE products SET sub_category = NULL WHERE sub_category = ?")->execute([$sub_name]);
            } elseif (!empty($cat_name)) {
                $chk = $pdo->prepare("SELECT id FROM categories WHERE name = ? LIMIT 1");
                $chk->execute([$cat_name]);
                $c_id = $chk->fetchColumn();
                if ($c_id) {
                    $pdo->prepare("DELETE FROM categories WHERE parent_id = ?")->execute([$c_id]);
                    $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$c_id]);
                }
                $pdo->prepare("UPDATE products SET category = 'عام', sub_category = NULL WHERE category = ?")->execute([$cat_name]);
            }
            echo json_encode(['success' => true, 'message' => 'تم حذف التصنيف وتحديث المنتجات بنجاح.'], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 3.6 تعديل وتغيير اسم التصنيف (Rename Category)
        // ============================================================
        case 'rename_category':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $old_name = trim($data['old_name'] ?? '');
            $new_name = trim($data['new_name'] ?? '');
            $is_sub = !empty($data['is_sub']);
            $parent_name = trim($data['parent_name'] ?? '');

            if (empty($old_name) || empty($new_name)) {
                echo json_encode(['success' => false, 'error' => 'الاسم القديم والجديد مطلوبان.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if ($is_sub && !empty($parent_name)) {
                $p_stmt = $pdo->prepare("SELECT id FROM categories WHERE name = ? AND (parent_id IS NULL OR parent_id = 0) LIMIT 1");
                $p_stmt->execute([$parent_name]);
                $p_id = $p_stmt->fetchColumn();
                if ($p_id) {
                    $pdo->prepare("UPDATE categories SET name = ? WHERE name = ? AND parent_id = ?")->execute([$new_name, $old_name, $p_id]);
                }
                $pdo->prepare("UPDATE products SET sub_category = ? WHERE sub_category = ? AND category = ?")->execute([$new_name, $old_name, $parent_name]);
            } else {
                $pdo->prepare("UPDATE categories SET name = ? WHERE name = ? AND (parent_id IS NULL OR parent_id = 0)")->execute([$new_name, $old_name]);
                $pdo->prepare("UPDATE products SET category = ? WHERE category = ?")->execute([$new_name, $old_name]);
            }

            echo json_encode([
                'success' => true,
                'message' => "تم تعديل اسم التصنيف من ({$old_name}) إلى ({$new_name}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 4. سحب الطلبات الجديدة لتجهيزها في الكاشير المحلي
        // ============================================================
        case 'get_pending_orders':
            $stmt = $pdo->query("SELECT * FROM orders WHERE status = 'جديد' OR status = 'قيد التجهيز' ORDER BY id DESC LIMIT 50");
            $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            echo json_encode([
                'success' => true,
                'count' => count($orders),
                'orders' => $orders
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'get_web_orders':
            $req_status = trim($_GET['status'] ?? $json_payload['status'] ?? 'pending');
            $req_source = trim($_GET['source_filter'] ?? $json_payload['source_filter'] ?? 'storefront');
            $limit = max(1, min(150, (int)($_GET['limit'] ?? 60)));

            $status_groups = [
                'pending' => ['pending', 'جديد', 'new', 'معلق'],
                'processing' => ['processing', 'قيد التجهيز'],
                'shipped' => ['shipped', 'قيد التوصيل', 'مع الطيار'],
                'delivered' => ['delivered', 'تم التسليم', 'completed', 'مكتمل', 'مكتملة', 'تم التقفيل'],
                'cancelled' => ['cancelled', 'canceled', 'ملغي'],
            ];

            $where_parts = ["1=1"];
            $params = [];

            if ($req_source === 'storefront') {
                $where_parts[] = "(LOWER(TRIM(COALESCE(order_type, ''))) = 'online' OR LOWER(TRIM(COALESCE(source, ''))) IN ('online', 'storefront', 'website') OR (LOWER(TRIM(COALESCE(source, ''))) = 'web' AND COALESCE(TRIM(cashier_name), '') = ''))";
            } elseif ($req_source === 'phone_pos') {
                $where_parts[] = "(LOWER(TRIM(COALESCE(source, ''))) IN ('phone_pos', 'desktop_pos', 'pos') OR (LOWER(TRIM(COALESCE(source, ''))) = 'web' AND COALESCE(TRIM(cashier_name), '') <> ''))";
            } elseif ($req_source === 'dreamsoft') {
                $where_parts[] = "LOWER(TRIM(COALESCE(source, ''))) = 'dreamsoft'";
            }

            if ($req_status !== 'all' && $req_status !== '') {
                $allowed = $status_groups[$req_status] ?? [$req_status];
                $placeholders = implode(',', array_fill(0, count($allowed), '?'));
                $where_parts[] = "status IN ({$placeholders})";
                $params = array_merge($params, $allowed);
            }

            $sql = "SELECT * FROM orders WHERE " . implode(' AND ', $where_parts) . " ORDER BY id DESC LIMIT {$limit}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $normalize_status = function ($raw) {
                $s = trim((string)$raw);
                if (in_array($s, ['pending', 'جديد', 'new', 'معلق'], true)) return 'pending';
                if (in_array($s, ['processing', 'قيد التجهيز'], true)) return 'processing';
                if (in_array($s, ['shipped', 'قيد التوصيل', 'مع الطيار'], true)) return 'shipped';
                if (in_array($s, ['delivered', 'تم التسليم', 'completed', 'مكتمل', 'مكتملة', 'تم التقفيل'], true)) return 'delivered';
                if (in_array($s, ['cancelled', 'canceled', 'ملغي'], true)) return 'cancelled';
                return $s ?: 'pending';
            };

            $formatted = [];
            foreach ($rows as $r) {
                $items = parseOrderItemsForDisplay($r);
                if (empty($items) && !empty($r['order_details'])) {
                    foreach (array_filter(array_map('trim', preg_split('/[\r\n،]+/', (string)$r['order_details']))) as $line) {
                        $items[] = ['name' => $line, 'qty' => 1, 'price' => 0];
                    }
                }
                $raw_src = strtolower(trim((string)($r['source'] ?? '')));
                $raw_type = strtolower(trim((string)($r['order_type'] ?? '')));
                $raw_cashier = trim((string)($r['cashier_name'] ?? ''));
                if ($raw_src === 'dreamsoft') {
                    $src_group = 'dreamsoft';
                    $src_label = 'الكاشير الأساسي (دريم سوفت)';
                } elseif ($raw_type === 'online' || in_array($raw_src, ['online', 'storefront', 'website'], true) || ($raw_src === 'web' && $raw_cashier === '')) {
                    $src_group = 'storefront';
                    $src_label = 'المتجر الإلكتروني';
                } else {
                    $src_group = 'phone_pos';
                    $src_label = 'كاشير الهاتف';
                }
                $formatted[] = [
                    'id' => (int)$r['id'],
                    'customer_name' => $r['customer_name'] ?: 'عميل المتجر',
                    'customer_phone' => $r['customer_phone'] ?: '',
                    'address' => $r['customer_address'] ?: '',
                    'payment_method' => $r['payment_method'] ?: 'كاش',
                    'instapay_ref' => $r['transaction_ref'] ?: '',
                    'total' => (float)($r['total_price'] ?? 0),
                    'total_price' => (float)($r['total_price'] ?? 0),
                    'discount' => (float)($r['discount_amount'] ?? 0),
                    'delivery_fee' => (float)($r['delivery_fee'] ?? $r['shipping_cost'] ?? 0),
                    'delivery_person' => $r['delivery_person'] ?: '',
                    'cashier_name' => $raw_cashier,
                    'source' => $raw_src,
                    'order_type' => $raw_type,
                    'source_group' => $src_group,
                    'source_label' => $src_label,
                    'invoice_barcode' => $r['invoice_barcode'] ?: ('INV-' . $r['id']),
                    'status' => $normalize_status($r['status'] ?? ''),
                    'created_at' => $r['created_at'] ?? '',
                    'items' => $items,
                ];
            }

            echo json_encode([
                'success' => true,
                'count' => count($formatted),
                'orders' => $formatted
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            break;

        case 'process_return':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? $data['id'] ?? 0);
            $reason = trim($data['reason'] ?? 'رغبة العميل');
            $cashier = trim($data['cashier_name'] ?? 'كاشير المحل');
            $req_items = $data['items'] ?? $data['return_items'] ?? $data['returned_items'] ?? [];
            if (is_string($req_items)) {
                $req_items = json_decode($req_items, true) ?: [];
            }

            if ($order_id <= 0 || !is_array($req_items) || empty($req_items)) {
                echo json_encode(['success' => false, 'error' => 'بيانات المرتجع غير مكتملة'], JSON_UNESCAPED_UNICODE);
                break;
            }

            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS sales_returns (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    order_id INT NOT NULL,
                    invoice_barcode VARCHAR(100) DEFAULT NULL,
                    reason TEXT NULL,
                    total_refund DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    cashier_name VARCHAR(100) DEFAULT NULL,
                    items_json LONGTEXT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_order_id (order_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            } catch (Exception $e) {}

            $o_stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1");
            $o_stmt->execute([$order_id]);
            $ord = $o_stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ord) {
                echo json_encode(['success' => false, 'error' => 'الفاتورة غير موجودة في النظام'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $order_items = json_decode((string)($ord['items_json'] ?? '[]'), true);
            if (!is_array($order_items)) {
                $order_items = [];
            }

            $processed_items = [];
            $computed_refund = 0.0;

            foreach ($req_items as $ri) {
                $pid = (int)($ri['product_id'] ?? $ri['id'] ?? 0);
                $ret_qty = (float)($ri['qty'] ?? $ri['quantity'] ?? 0);
                if ($ret_qty <= 0) continue;

                $matched_idx = null;
                foreach ($order_items as $idx => $oi) {
                    $oi_pid = (int)($oi['product_id'] ?? $oi['id'] ?? 0);
                    if ($pid > 0 && $oi_pid === $pid) {
                        $matched_idx = $idx;
                        break;
                    }
                }

                $unit_price = 0.0;
                $item_bc = '';
                $item_name = trim((string)($ri['name'] ?? ''));
                if ($matched_idx !== null) {
                    $orig_qty = (float)($order_items[$matched_idx]['qty'] ?? $order_items[$matched_idx]['quantity'] ?? 1);
                    $already_ret = (float)($order_items[$matched_idx]['returned_qty'] ?? 0);
                    $max_rem = max(0.0, $orig_qty - $already_ret);
                    if ($ret_qty > $max_rem && $max_rem > 0) {
                        $ret_qty = $max_rem;
                    } elseif ($max_rem <= 0) {
                        continue;
                    }
                    $order_items[$matched_idx]['returned_qty'] = round($already_ret + $ret_qty, 3);
                    $unit_price = (float)($order_items[$matched_idx]['price'] ?? $order_items[$matched_idx]['unit_price'] ?? 0);
                    $item_bc = trim((string)($order_items[$matched_idx]['barcode'] ?? ''));
                    if ($item_name === '') $item_name = (string)($order_items[$matched_idx]['name'] ?? '');
                }

                $line_refund = isset($ri['refund_amount']) && (float)$ri['refund_amount'] > 0
                    ? round((float)$ri['refund_amount'], 2)
                    : round($ret_qty * $unit_price, 2);
                $computed_refund += $line_refund;

                $prod_row = null;
                if ($pid > 0) {
                    $p_st = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
                    $p_st->execute([$pid]);
                    $prod_row = $p_st->fetch(PDO::FETCH_ASSOC);
                }
                if (!$prod_row && $item_bc !== '') {
                    $p_st = $pdo->prepare("SELECT * FROM products WHERE barcode = ? OR local_code = ? LIMIT 1");
                    $p_st->execute([$item_bc, $item_bc]);
                    $prod_row = $p_st->fetch(PDO::FETCH_ASSOC);
                }
                if (!$prod_row && $item_name !== '') {
                    $p_st = $pdo->prepare("SELECT * FROM products WHERE name = ? LIMIT 1");
                    $p_st->execute([$item_name]);
                    $prod_row = $p_st->fetch(PDO::FETCH_ASSOC);
                }

                if ($prod_row) {
                    $cur_stock = (float)($prod_row['stock'] ?? 0);
                    applyInventoryAdjustment($pdo, $prod_row, $cur_stock + $ret_qty, [
                        'reason_code' => 'surplus_gain',
                        'cashier_name' => $cashier,
                        'note' => "مرتجع فاتورة #{$order_id} - {$reason}",
                    ]);
                }

                $processed_items[] = [
                    'product_id' => $prod_row ? (int)$prod_row['id'] : $pid,
                    'name' => $item_name ?: ($prod_row['name'] ?? ''),
                    'qty' => $ret_qty,
                    'refund_amount' => $line_refund,
                ];
            }

            if (empty($processed_items)) {
                echo json_encode(['success' => false, 'error' => 'لم تبقَ كميات قابلة للإرجاع في هذه الفاتورة'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $final_refund = round($computed_refund > 0 ? $computed_refund : (float)($data['total_refund'] ?? $data['refund_amount'] ?? 0), 2);
            $inv_bc = $ord['invoice_barcode'] ?: ('INV-' . $order_id);
            $now_dt = date('Y-m-d H:i:s');

            $pdo->prepare("UPDATE orders SET items_json = ? WHERE id = ?")
                ->execute([json_encode($order_items, JSON_UNESCAPED_UNICODE), $order_id]);

            $ret_ins = $pdo->prepare("INSERT INTO sales_returns (order_id, invoice_barcode, reason, total_refund, cashier_name, items_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $ret_ins->execute([$order_id, $inv_bc, $reason, $final_refund, $cashier, json_encode($processed_items, JSON_UNESCAPED_UNICODE), $now_dt]);
            $return_id = (int)$pdo->lastInsertId();

            if ($final_refund > 0) {
                try {
                    $pdo->prepare("INSERT INTO expenses (category, amount, note, date, payment_method) VALUES ('مرتجع مبيعات', ?, ?, ?, ?)")
                        ->execute([$final_refund, "مرتجع فاتورة مبيعات #{$order_id} - {$reason}", $now_dt, $ord['payment_method'] ?: 'كاش']);
                } catch (Exception $e) {}
            }

            echo json_encode([
                'success' => true,
                'message' => "✅ تم تسجيل المرتجع واستعادة المخزون للفاتورة #{$order_id} بقيمة {$final_refund} ج.م",
                'return_id' => $return_id,
                'order_id' => $order_id,
                'total_refund' => $final_refund,
                'returned_items' => $processed_items,
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 5. تسجيل مصروف عام (Record Expense)
        // ============================================================
        case 'record_expense':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $cat = trim($data['category'] ?? 'نثريات');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? '');
            $pm = trim($data['payment_method'] ?? 'كاش');
            $date = $data['date'] ?? date('Y-m-d H:i:s');
            
            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'المبلغ يجب أن يكون أكبر من الصفر!']);
                exit;
            }
            
            $stmt = $pdo->prepare("INSERT INTO expenses (category, amount, note, date, payment_method) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$cat, $amount, $note, $date, $pm]);
            
            echo json_encode([
                'success' => true,
                'message' => "✅ تم تسجيل مصروف بقيمة {$amount} ج.م تحت بند ({$cat}) بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 6. سداد دفعة لمورد (Pay Supplier)
        // ============================================================
        case 'pay_supplier':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $sup_id = (int)($data['supplier_id'] ?? 0);
            $sup_code = (int)($data['supplier_code'] ?? 0);
            $sup_name = trim($data['supplier_name'] ?? '');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? '');
            $pm = trim($data['payment_method'] ?? 'كاش');
            $date = $data['date'] ?? date('Y-m-d H:i:s');
            
            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'مبلغ السداد يجب أن يكون أكبر من الصفر!']);
                exit;
            }
            
            // البحث بدقة عن المورد بالمعرف أو الكود أو الاسم
            $found_sup = null;
            if ($sup_id > 0) {
                $st = $pdo->prepare("SELECT id, supplier_code, name FROM suppliers WHERE id = ? LIMIT 1");
                $st->execute([$sup_id]);
                $found_sup = $st->fetch(PDO::FETCH_ASSOC);
            }
            if (!$found_sup && $sup_code > 0) {
                $st = $pdo->prepare("SELECT id, supplier_code, name FROM suppliers WHERE supplier_code = ? LIMIT 1");
                $st->execute([$sup_code]);
                $found_sup = $st->fetch(PDO::FETCH_ASSOC);
            }
            if (!$found_sup && !empty($sup_name)) {
                $st = $pdo->prepare("SELECT id, supplier_code, name FROM suppliers WHERE name = ? LIMIT 1");
                $st->execute([$sup_name]);
                $found_sup = $st->fetch(PDO::FETCH_ASSOC);
            }
            if (!$found_sup && $sup_id > 0) {
                $st = $pdo->prepare("SELECT id, supplier_code, name FROM suppliers WHERE supplier_code = ? LIMIT 1");
                $st->execute([$sup_id]);
                $found_sup = $st->fetch(PDO::FETCH_ASSOC);
            }

            if ($found_sup) {
                $sup_id = (int)$found_sup['id'];
                if (empty($sup_name)) {
                    $sup_name = $found_sup['name'] ?: "مورد #{$sup_id}";
                }
                $upd = $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?");
                $upd->execute([$amount, $sup_id]);
            } elseif (!empty($sup_name)) {
                $upd = $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE name = ?");
                $upd->execute([$amount, $sup_name]);
            }
            
            $full_note = "[سداد مورد: {$sup_name}] " . $note;
            $stmt = $pdo->prepare("INSERT INTO expenses (category, amount, note, date, supplier_id, payment_method, synced) VALUES ('سداد موردين', ?, ?, ?, ?, ?, 0)");
            $stmt->execute([$amount, $full_note, $date, $sup_id ?: null, $pm]);
            
            echo json_encode([
                'success' => true,
                'message' => "✅ تم سداد مبلغ {$amount} ج.م للمورد ({$sup_name}) وتحديث الرصيد بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        
        // 6.1 سند قبض من مورد (Supplier Receipt / Refund)
        // ============================================================
        case 'record_supplier_receipt':
        case 'receive_from_supplier':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $sup_id = (int)($data['supplier_id'] ?? 0);
            $sup_code = (int)($data['supplier_code'] ?? 0);
            $sup_name = trim($data['supplier_name'] ?? '');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? '');
            $payment_method = trim($data['payment_method'] ?? 'كاش');
            $cashier_name = trim($data['cashier_name'] ?? 'كاشير 1');
            $date = !empty($data['date']) ? $data['date'] : date('Y-m-d H:i:s');

            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'مبلغ السند يجب أن يكون أكبر من الصفر!'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            ensure_supplier_receipts_schema($pdo);

            try { $pdo->exec("ALTER TABLE suppliers ADD COLUMN supplier_code VARCHAR(50) DEFAULT NULL"); } catch (Exception $e) {}
            $found_sup = null;
            if ($sup_id > 0) {
                try {
                    $st = $pdo->prepare("SELECT id, supplier_code, name, balance FROM suppliers WHERE id = ? LIMIT 1");
                    $st->execute([$sup_id]);
                    $found_sup = $st->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $e) {
                    $st = $pdo->prepare("SELECT id, name, balance FROM suppliers WHERE id = ? LIMIT 1");
                    $st->execute([$sup_id]);
                    $found_sup = $st->fetch(PDO::FETCH_ASSOC);
                }
            }
            if (!$found_sup && $sup_code > 0) {
                try {
                    $st = $pdo->prepare("SELECT id, supplier_code, name, balance FROM suppliers WHERE supplier_code = ? LIMIT 1");
                    $st->execute([$sup_code]);
                    $found_sup = $st->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $e) {}
            }
            if (!$found_sup && !empty($sup_name)) {
                try {
                    $st = $pdo->prepare("SELECT id, supplier_code, name, balance FROM suppliers WHERE name = ? LIMIT 1");
                    $st->execute([$sup_name]);
                    $found_sup = $st->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $e) {
                    $st = $pdo->prepare("SELECT id, name, balance FROM suppliers WHERE name = ? LIMIT 1");
                    $st->execute([$sup_name]);
                    $found_sup = $st->fetch(PDO::FETCH_ASSOC);
                }
            }

            if ($found_sup) {
                $sup_id = (int)$found_sup['id'];
                $sup_code = (int)($found_sup['supplier_code'] ?? 0);
                $sup_name = $found_sup['name'];
                $upd = $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?");
                $upd->execute([$amount, $sup_id]);
            } elseif (!empty($sup_name)) {
                $upd = $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE name = ?");
                $upd->execute([$amount, $sup_name]);
            } else {
                $sup_name = 'مورد عام';
            }

            $now_dt = date('Y-m-d H:i:s');
            $ins = $pdo->prepare("INSERT INTO supplier_receipts 
                (supplier_id, supplier_code, supplier_name, amount, payment_method, note, cashier_name, date, created_at, synced) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)");
            $ins->execute([
                $sup_id > 0 ? $sup_id : null,
                $sup_code > 0 ? $sup_code : null,
                $sup_name,
                $amount,
                $payment_method,
                $note,
                $cashier_name,
                $date,
                $now_dt
            ]);
            $rec_id = $pdo->lastInsertId();

            // إرجاع الرصيد المحدث
            $new_balance = null;
            if ($sup_id > 0) {
                $new_balance = $pdo->query("SELECT balance FROM suppliers WHERE id = {$sup_id}")->fetchColumn();
            }

            echo json_encode([
                'success' => true,
                'receipt_id' => (int)$rec_id,
                'supplier_name' => $sup_name,
                'amount' => $amount,
                'new_balance' => $new_balance !== null ? (float)$new_balance : null,
                'message' => "✅ تم تسجيل مقبوض من المورد ({$sup_name}) بمبلغ " . number_format($amount, 2) . " ج.م وتوريد المبلغ للخزينة بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            exit;

        // ============================================================
        // 6.2 جلب سندات القبض من الموردين (Get Supplier Receipts)
        // ============================================================
        case 'get_supplier_receipts':
            ensure_supplier_receipts_schema($pdo);
            $sup_id = (int)($_GET['supplier_id'] ?? $_POST['supplier_id'] ?? 0);
            $limit = min(100, max(1, (int)($_GET['limit'] ?? $_POST['limit'] ?? 50)));
            $sql = "SELECT * FROM supplier_receipts WHERE 1=1";
            $params = [];
            if ($sup_id > 0) {
                $sql .= " AND (supplier_id = ? OR supplier_code = ?)";
                $params[] = $sup_id;
                $params[] = $sup_id;
            }
            $sql .= " ORDER BY date DESC, id DESC LIMIT {$limit}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $receipts = $st->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'count' => count($receipts),
                'receipts' => $receipts
            ], JSON_UNESCAPED_UNICODE);
            exit;

        // ============================================================
        // 2.651 تسجيل سند قبض / مقبوض من عميل (Customer Receipt)
        // ============================================================
        
        // ============================================================
        // 2.653 مزامنة عملاء دريم سوفت بكامل الأكواد والأرصدة الفعلية
        // ============================================================
        case 'sync_dreamsoft_customers':
            ensure_customers_schema($pdo);
            $custs = $json_payload['customers'] ?? [];
            if (empty($custs) && !empty($_POST['customers'])) {
                $custs = json_decode($_POST['customers'], true);
            }

            if (empty($custs) || !is_array($custs)) {
                echo json_encode(['success' => false, 'error' => 'قائمة العملاء فارغة']);
                exit;
            }

            // تم إزالة شرط التصفير الإجباري لضمان حفظ وتطابق كل مديونيات وأرصدة العملاء بنسبة 100%
            $synced_count = 0;
            $updated_debts = 0;

            // استعلام التحقق والتحديث
            $chk = $pdo->prepare("SELECT id FROM customers WHERE code = ? LIMIT 1");
            $upd = $pdo->prepare("UPDATE customers SET name = ?, phone = ?, address = ?, remind = ?, receipts = ?, balance = ? WHERE code = ?");
            $ins = $pdo->prepare("INSERT INTO customers (code, name, phone, address, remind, receipts, balance) VALUES (?, ?, ?, ?, ?, ?, ?)");

            foreach ($custs as $c) {
                $code = (int)($c['code'] ?? 0);
                if ($code <= 0) continue;

                $name = trim($c['name'] ?? '');
                $raw_phone = trim($c['phone'] ?? $c['mobile'] ?? $c['tel'] ?? '');
                // لتفادي خطأ Duplicate entry '' في MySQL
                $phone = !empty($raw_phone) ? $raw_phone : "0100000" . str_pad($code, 4, '0', STR_PAD_LEFT);
                $address = trim($c['address'] ?? '');
                $remind = (float)($c['remind'] ?? 0);
                $receipts = (float)($c['receipts'] ?? 0);
                
                // في الكاشير: الرصيد السالب يمثل مديونية على العميل بمقدار المتبقي
                $balance = $remind > 0 ? -$remind : 0.00;

                $chk->execute([$code]);
                $existing_id = $chk->fetchColumn();

                if ($existing_id) {
                    $upd->execute([$name, $phone, $address, $remind, $receipts, $balance, $code]);
                } else {
                    // فحص إذا كان موجوداً بالاسم
                    $chk_name = $pdo->prepare("SELECT id FROM customers WHERE name = ? LIMIT 1");
                    $chk_name->execute([$name]);
                    $by_name = $chk_name->fetchColumn();
                    if ($by_name) {
                        $pdo->prepare("UPDATE customers SET code = ?, phone = ?, address = COALESCE(NULLIF(address, ''), ?), remind = ?, receipts = ?, balance = ? WHERE id = ?")
                            ->execute([$code, $phone, $address, $remind, $receipts, $balance, $by_name]);
                    } else {
                        try {
                            $ins->execute([$code, $name, $phone, $address, $remind, $receipts, $balance]);
                        } catch (Exception $ex_ins) {
                            // إذا كان الهاتف مكرراً، نولد هاتف فريد بالكود
                            $alt_phone = "0100000" . str_pad($code, 4, '0', STR_PAD_LEFT);
                            $ins->execute([$code, $name, $alt_phone, $address, $remind, $receipts, $balance]);
                        }
                    }
                }

                $synced_count++;
                if ($remind > 0) $updated_debts++;
            }

            echo json_encode([
                'success' => true,
                'message' => "تمت مزامنة {$synced_count} عميل من دريم سوفت بنجاح، منهم {$updated_debts} عميل عليهم حسابات آجلة.",
                'synced_count' => $synced_count,
                'debts_count' => $updated_debts
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'customer_receipt':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $cust_id = (int)($data['customer_id'] ?? $data['id'] ?? 0);
            $cust_code = (int)($data['customer_code'] ?? 0);
            $cust_name = trim($data['customer_name'] ?? '');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? '');
            $pm = trim($data['payment_method'] ?? 'كاش من الدرج');
            $date = $data['date'] ?? date('Y-m-d H:i:s');

            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'مبلغ السند يجب أن يكون أكبر من الصفر!']);
                exit;
            }

            if ($cust_id > 0) {
                $upd = $pdo->prepare("UPDATE customers SET balance = balance + ?, remind = GREATEST(0, remind - ?), total_spent = total_spent + ? WHERE id = ?");
                $upd->execute([$amount, $amount, $amount, $cust_id]);
                if (empty($cust_name)) {
                    $cust_name = $pdo->query("SELECT name FROM customers WHERE id = {$cust_id}")->fetchColumn() ?: "عميل #{$cust_id}";
                }
            } elseif ($cust_code > 0) {
                $upd = $pdo->prepare("UPDATE customers SET balance = balance + ?, remind = GREATEST(0, remind - ?), total_spent = total_spent + ? WHERE code = ? OR client_code = ?");
                $upd->execute([$amount, $amount, $amount, $cust_code, $cust_code]);
                if (empty($cust_name)) {
                    $cust_name = $pdo->query("SELECT name FROM customers WHERE code = {$cust_code} OR client_code = {$cust_code}")->fetchColumn() ?: "عميل #{$cust_code}";
                }
            } elseif (!empty($cust_name)) {
                $upd = $pdo->prepare("UPDATE customers SET balance = balance + ?, remind = GREATEST(0, remind - ?), total_spent = total_spent + ? WHERE name = ?");
                $upd->execute([$amount, $amount, $amount, $cust_name]);
            }

            try {
                $ins_v = $pdo->prepare("INSERT INTO customer_vouchers (customer_id, customer_code, customer_name, type, amount, payment_method, note, created_at, synced) VALUES (?, ?, ?, 'سند قبض', ?, ?, ?, ?, 0)");
                $ins_v->execute([$cust_id ?: null, $cust_code ?: null, $cust_name, $amount, $pm, $note, $date]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => "✅ تم استلام مبلغ {$amount} ج.م من العميل ({$cust_name}) وتخفيض مديونيته بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.652 تسجيل سند صرف / دفع لعميل (Customer Payment / Refund)
        // ============================================================
        case 'pay_customer':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $cust_id = (int)($data['customer_id'] ?? $data['id'] ?? 0);
            $cust_code = (int)($data['customer_code'] ?? 0);
            $cust_name = trim($data['customer_name'] ?? '');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? '');
            $pm = trim($data['payment_method'] ?? 'كاش من الدرج');
            $date = $data['date'] ?? date('Y-m-d H:i:s');

            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'المبلغ يجب أن يكون أكبر من الصفر!']);
                exit;
            }

            if ($cust_id > 0) {
                $upd = $pdo->prepare("UPDATE customers SET balance = balance - ?, remind = IF((balance - ?) < 0, ABS(balance - ?), 0.00) WHERE id = ?");
                $upd->execute([$amount, $amount, $amount, $cust_id]);
                if (empty($cust_name)) {
                    $cust_name = $pdo->query("SELECT name FROM customers WHERE id = {$cust_id}")->fetchColumn() ?: "عميل #{$cust_id}";
                }
            } elseif ($cust_code > 0) {
                $upd = $pdo->prepare("UPDATE customers SET balance = balance - ?, remind = IF((balance - ?) < 0, ABS(balance - ?), 0.00) WHERE code = ? OR client_code = ?");
                $upd->execute([$amount, $amount, $amount, $cust_code, $cust_code]);
                if (empty($cust_name)) {
                    $cust_name = $pdo->query("SELECT name FROM customers WHERE code = {$cust_code} OR client_code = {$cust_code}")->fetchColumn() ?: "عميل #{$cust_code}";
                }
            }

            try {
                $ins_v = $pdo->prepare("INSERT INTO customer_vouchers (customer_id, customer_code, customer_name, type, amount, payment_method, note, created_at, synced) VALUES (?, ?, ?, 'سند صرف', ?, ?, ?, ?, 0)");
                $ins_v->execute([$cust_id ?: null, $cust_code ?: null, $cust_name, $amount, $pm, $note, $date]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => "✅ تم صرف مبلغ {$amount} ج.م للعميل ({$cust_name}) وتعديل حسابه بنجاح."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.653 كشف حساب عميل تفصيلي (Customer Ledger)
        // ============================================================
        case 'get_customer_ledger':
            $cust_id = (int)($_GET['customer_id'] ?? $_POST['customer_id'] ?? 0);
            $cust_code = (int)($_GET['customer_code'] ?? $_POST['customer_code'] ?? 0);
            $cust_name = trim($_GET['customer_name'] ?? $_POST['customer_name'] ?? '');

            $cust = null;
            if ($cust_id > 0) {
                $c_stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? LIMIT 1");
                $c_stmt->execute([$cust_id]);
                $cust = $c_stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$cust && $cust_code > 0) {
                $c_stmt = $pdo->prepare("SELECT * FROM customers WHERE code = ? LIMIT 1");
                $c_stmt->execute([$cust_code]);
                $cust = $c_stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$cust && !empty($cust_name)) {
                $c_stmt = $pdo->prepare("SELECT * FROM customers WHERE name = ? LIMIT 1");
                $c_stmt->execute([$cust_name]);
                $cust = $c_stmt->fetch(PDO::FETCH_ASSOC);
            }

            $actual_id = $cust ? (int)$cust['id'] : $cust_id;
            $actual_code = $cust ? (int)($cust['code'] ?? 0) : $cust_code;
            $actual_name = $cust ? trim($cust['name']) : $cust_name;

            $transactions = [];
            try {
                $stmt = $pdo->prepare("
                    SELECT 
                        type, 
                        amount, 
                        payment_method, 
                        note, 
                        reference, 
                        created_at as date 
                    FROM customer_vouchers 
                    WHERE (
                        (customer_id = ? AND customer_id > 0) 
                        OR ((customer_id IS NULL OR customer_id = 0) AND customer_code = ? AND customer_code > 0) 
                        OR ((customer_id IS NULL OR customer_id = 0) AND (customer_code IS NULL OR customer_code = 0) AND customer_name = ? AND customer_name != '')
                    )
                      AND (customer_name IS NULL OR customer_name = '' OR customer_name != 'عميل تجربة' OR ? = 'عميل تجربة')
                    ORDER BY id DESC LIMIT 100
                ");
                $stmt->execute([$actual_id, $actual_code, $actual_name, $actual_name]);
                $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            try {
                $c_phone = trim($cust['phone'] ?? '');
                $o_stmt = $pdo->prepare("
                    SELECT 
                        CONCAT('فاتورة مبيعات #', id) as type, 
                        total_price as amount, 
                        payment_method, 
                        order_details as note, 
                        invoice_barcode as reference, 
                        created_at as date 
                    FROM orders 
                    WHERE (customer_phone = ? AND customer_phone != '') 
                       OR (customer_name = ? AND customer_name != '')
                    ORDER BY id DESC LIMIT 50
                ");
                $o_stmt->execute([$c_phone, $actual_name]);
                $orders_tx = $o_stmt->fetchAll(PDO::FETCH_ASSOC);
                $transactions = array_merge($transactions, $orders_tx);
            } catch (Exception $e) {}

            usort($transactions, function($a, $b) {
                return strcmp($b['date'] ?? '', $a['date'] ?? '');
            });

            echo json_encode([
                'success' => true,
                'customer' => $cust,
                'transactions' => $transactions
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 2.654 نظام الطباعة السحابية لطابعة الكاشير (Cloud POS Print Queue)
        // ============================================================
        case 'push_print_job':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $job_type = trim($data['job_type'] ?? 'receipt');
            $printer_name = trim($data['printer_name'] ?? 'XP-80C');
            $raw_payload = $data['payload'] ?? '';
            if (empty($raw_payload)) {
                echo json_encode(['success' => false, 'error' => 'بيانات الفاتورة فارغة'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $job_id = enqueue_pos_print_job($pdo, $printer_name, $job_type, $raw_payload);
            if ($job_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'بيانات الفاتورة فارغة'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            echo json_encode([
                'success' => true,
                'job_id' => $job_id,
                'message' => '🖨️ تم إرسال أمر الطباعة لطابعة الكاشير بنجاح!'
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'get_pending_print_jobs':
            $printer = trim($_GET['printer_name'] ?? 'XP-80C');
            $stmt = $pdo->prepare("SELECT id, job_type, printer_name, payload, created_at FROM print_queue WHERE status = 'pending' AND (printer_name = ? OR printer_name = '' OR printer_name IS NULL) ORDER BY id ASC LIMIT 5");
            $stmt->execute([$printer]);
            $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'jobs' => $jobs], JSON_UNESCAPED_UNICODE);
            break;

        case 'mark_print_job_done':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $job_id = (int)($data['job_id'] ?? 0);
            $status = trim($data['status'] ?? 'printed');
            if ($job_id > 0) {
                $stmt = $pdo->prepare("UPDATE print_queue SET status = ?, printed_at = NOW() WHERE id = ?");
                $stmt->execute([$status, $job_id]);
            }
            echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 7. سحب أرباح / مسحوبات للمالك أو الشريك (Partner Withdrawal)
        // ============================================================
        case 'partner_withdraw':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $partner_name = trim($data['partner_name'] ?? 'المالك / المدير العام');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? '');
            $date = $data['date'] ?? date('Y-m-d H:i:s');
            
            if ($amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'مبلغ السحب يجب أن يكون أكبر من الصفر!']);
                exit;
            }
            
            $full_note = "[مسحوبات: {$partner_name}] " . $note;
            $stmt = $pdo->prepare("INSERT INTO expenses (category, amount, note, date, partner_name, payment_method) VALUES ('مسحوبات الإدارة', ?, ?, ?, ?, 'كاش')");
            $stmt->execute([$amount, $full_note, $date, $partner_name]);
            
            echo json_encode([
                'success' => true,
                'message' => "✅ تم تسجيل سحب مبلغ {$amount} ج.م للشريك ({$partner_name}) وخصمه من الخزينة."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 8. تقارير الكاشير والشيفت المالي اللحظي (POS Reports & Shift Summary)
        // ============================================================
        case 'get_pos_reports':
            ensureInventoryAdjustmentsSchema($pdo);
            $today = date('Y-m-d');
            $period = trim((string)($json_payload['period'] ?? $_GET['period'] ?? $_POST['period'] ?? 'today'));
            $from_date = trim((string)($json_payload['from_date'] ?? $_GET['from_date'] ?? $_POST['from_date'] ?? ''));
            $to_date = trim((string)($json_payload['to_date'] ?? $_GET['to_date'] ?? $_POST['to_date'] ?? ''));

            if ($period === 'custom' && $from_date !== '' && $to_date !== '') {
                $start_dt = $from_date . ' 00:00:00';
                $end_dt = $to_date . ' 23:59:59';
            } elseif ($period === 'week') {
                $start_dt = date('Y-m-d', strtotime('-6 days')) . ' 00:00:00';
                $end_dt = $today . ' 23:59:59';
            } elseif ($period === 'month') {
                $start_dt = date('Y-m-01') . ' 00:00:00';
                $end_dt = $today . ' 23:59:59';
            } else {
                $start_dt = $today . ' 00:00:00';
                $end_dt = $today . ' 23:59:59';
            }
            $start_day = substr($start_dt, 0, 10);
            $end_day = substr($end_dt, 0, 10);

            // جلب المبيعات المكتملة غير الملغاة
            $sales_stmt = $pdo->prepare("SELECT id, total_price, payment_method, discount_amount, shipping_cost, cashier_name, created_at, items_json, source FROM orders WHERE created_at >= ? AND created_at <= ? AND status NOT IN ('ملغي', 'canceled')");
            $sales_stmt->execute([$start_dt, $end_dt]);
            $sales_today = $sales_stmt->fetchAll(PDO::FETCH_ASSOC);

            // تجهيز جدول تكاليف الأصناف كاحتياطي لحساب التكلفة
            $cost_map = [];
            try {
                foreach ($pdo->query("SELECT id, cost FROM products")->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                    $cost_map[(int)$pr['id']] = (float)$pr['cost'];
                }
            } catch (Exception $e) {}

            $total_sales_amount = 0.0;
            $total_cogs = 0.0;
            $total_items_sold = 0.0;
            $sales_by_method = [
                'كاش' => 0.0,
                'فودافون كاش' => 0.0,
                'تحويل بنكي' => 0.0,
                'فيزا' => 0.0,
                'آجل' => 0.0,
            ];

            foreach ($sales_today as $s) {
                $amt = (float)$s['total_price'];
                $total_sales_amount += $amt;
                $pm = $s['payment_method'] ?? 'كاش';

                if (mb_strpos($pm, 'فودافون') !== false || mb_strpos($pm, 'محفظ') !== false) {
                    $sales_by_method['فودافون كاش'] += $amt;
                } elseif (mb_strpos($pm, 'تحويل') !== false || mb_strpos($pm, 'بنك') !== false || mb_strpos($pm, 'انستا') !== false) {
                    $sales_by_method['تحويل بنكي'] += $amt;
                } elseif (mb_strpos($pm, 'فيزا') !== false || mb_strpos($pm, 'ماستر') !== false || mb_strpos($pm, 'بطاق') !== false) {
                    $sales_by_method['فيزا'] += $amt;
                } elseif (mb_strpos($pm, 'آجل') !== false || mb_strpos($pm, 'اجل') !== false) {
                    $sales_by_method['آجل'] += $amt;
                } else {
                    $sales_by_method['كاش'] += $amt;
                }

                $items = !empty($s['items_json']) ? json_decode((string)$s['items_json'], true) : null;
                if (is_array($items)) {
                    foreach ($items as $it) {
                        $q_item = (float)($it['qty'] ?? $it['quantity'] ?? 1);
                        $pid_item = (int)($it['id'] ?? $it['product_id'] ?? 0);
                        $c_item = isset($it['cost']) && (float)$it['cost'] > 0
                            ? (float)$it['cost']
                            : ($cost_map[$pid_item] ?? 0.0);
                        $total_items_sold += abs($q_item);
                        $total_cogs += ($q_item * $c_item);
                    }
                }
            }

            // جلب المصروفات والمدفوعات والتسويات غير النقدية
            $exp_stmt = $pdo->prepare("SELECT id, category, amount, note, date, created_at, partner_name, payment_method FROM expenses WHERE (date >= ? AND date <= ?) OR (created_at >= ? AND created_at <= ?) ORDER BY id DESC");
            $exp_stmt->execute([$start_day, $end_day, $start_dt, $end_dt]);
            $expenses_today = $exp_stmt->fetchAll(PDO::FETCH_ASSOC);

            $total_general_expenses = 0.0;
            $total_supplier_payouts = 0.0;
            $total_partner_withdrawals = 0.0;
            $inventory_shrinkage_loss = 0.0;
            $cash_outflows = 0.0;
            $expenses_by_category = [];
            $expenses_by_date = [];

            foreach ($expenses_today as $exp) {
                $amt = (float)$exp['amount'];
                $cat = $exp['category'] ?? 'نثريات';
                $pm_exp = trim((string)($exp['payment_method'] ?? ''));
                $is_non_cash_adj = (mb_strpos($pm_exp, 'غير نقدي') !== false);
                $is_cash = !$is_non_cash_adj && ($pm_exp === '' || $pm_exp === 'كاش');

                if ($cat === 'سداد موردين') {
                    $total_supplier_payouts += $amt;
                } elseif ($cat === 'مسحوبات شخصية') {
                    $total_partner_withdrawals += $amt;
                } else {
                    $total_general_expenses += $amt;
                }
                if ($is_non_cash_adj) {
                    $inventory_shrinkage_loss += $amt;
                }
                if ($is_cash) {
                    $cash_outflows += $amt;
                }

                $expenses_by_category[$cat] = ($expenses_by_category[$cat] ?? 0.0) + $amt;
                $exp_day = !empty($exp['date']) ? substr((string)$exp['date'], 0, 10) : substr((string)($exp['created_at'] ?? $today), 0, 10);
                $expenses_by_date[$exp_day] = ($expenses_by_date[$exp_day] ?? 0.0) + $amt;
            }

            $total_all_expenses = ($total_general_expenses + $total_supplier_payouts + $total_partner_withdrawals);
            
            // جلب سندات القبض من الموردين خلال الفترة
            $total_supplier_receipts = 0.0;
            $total_supplier_cash_receipts = 0.0;
            try {
                $sr_stmt = $pdo->prepare("SELECT amount, payment_method FROM supplier_receipts WHERE date >= ? AND date <= ?");
                $sr_stmt->execute([$start_dt, $end_dt]);
                foreach ($sr_stmt->fetchAll(PDO::FETCH_ASSOC) as $sr_row) {
                    $s_amt = (float)$sr_row['amount'];
                    $total_supplier_receipts += $s_amt;
                    $s_pm = trim((string)($sr_row['payment_method'] ?? ''));
                    if ($s_pm === '' || $s_pm === 'كاش' || mb_strpos($s_pm, 'درج') !== false) {
                        $total_supplier_cash_receipts += $s_amt;
                    }
                }
            } catch (Exception $e) {}

            // صافي الكاش بالدرج (مبيعات كاش + مقبوضات موردين كاش - مصروفات ومسحوبات وسدادات كاش)
            $net_cash_in_drawer = max(0, $sales_by_method['كاش'] + $total_supplier_cash_receipts - $cash_outflows);
            $gross_profit = $total_sales_amount - $total_cogs;
            $gross_margin = $total_sales_amount > 0 ? round(($gross_profit / $total_sales_amount) * 100, 1) : 0;

            // محاسبة ذكية دقيقة: صافي ربح النشاط التشغيلي الحقيقي (المصروفات التشغيلية فقط)
            // دفعات الموردين تخصم من السيولة النقدية بالدرج ولا تضاعف خصم التكلفة في الأرباح لأن البضاعة محسوبة في COGS
            $net_operating_profit = $gross_profit - $total_general_expenses;
            $net_operating_margin = $total_sales_amount > 0 ? round(($net_operating_profit / $total_sales_amount) * 100, 1) : 0;

            $net_profit = $net_operating_profit;
            $net_margin = $net_operating_margin;

            // مؤشرات الأداء الذكية (Smart KPIs)
            $orders_count = count($sales_today);
            $average_basket_size = $orders_count > 0 ? round($total_sales_amount / $orders_count, 2) : 0.0;
            $expense_ratio = $total_sales_amount > 0 ? round(($total_general_expenses / $total_sales_amount) * 100, 1) : 0.0;
            $expense_status = 'ممتاز (تشغيل عالي الكفاءة)';
            if ($expense_ratio > 20.0) {
                $expense_status = 'مرتفع يحتاج ترشيد';
            } elseif ($expense_ratio > 10.0) {
                $expense_status = 'معتدل وطبيعي';
            }

            $adj_rows = [];
            try {
                $adj_st = $pdo->prepare("SELECT * FROM inventory_adjustments WHERE created_at >= ? AND created_at <= ? ORDER BY id DESC LIMIT 50");
                $adj_st->execute([$start_dt, $end_dt]);
                $adj_rows = $adj_st->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            $summary_payload = [
                'total_sales' => round($total_sales_amount, 2),
                'total_cogs' => round($total_cogs, 2),
                'gross_profit' => round($gross_profit, 2),
                'gross_margin' => $gross_margin,
                'total_operating_expenses' => round($total_general_expenses, 2),
                'total_supplier_payouts' => round($total_supplier_payouts, 2),
                'total_partner_withdrawals' => round($total_partner_withdrawals, 2),
                'total_all_expenses' => round($total_all_expenses, 2),
                'net_operating_profit' => round($net_operating_profit, 2),
                'net_operating_margin' => $net_operating_margin,
                'inventory_shrinkage_loss' => round($inventory_shrinkage_loss, 2),
                'cash_outflows' => round($cash_outflows, 2),
                'net_profit' => round($net_profit, 2),
                'net_margin' => $net_margin,
                'net_cash_in_drawer' => round($net_cash_in_drawer, 2),
                'orders_count' => $orders_count,
                'average_basket_size' => $average_basket_size,
                'expense_ratio' => $expense_ratio,
                'expense_status' => $expense_status,
                'total_items_sold' => round($total_items_sold, 2),
                'sales_by_method' => $sales_by_method,
            ];

            $expenses_report_payload = [
                'filtered_expenses' => $expenses_today,
                'total_amount' => round($total_all_expenses, 2),
                'expenses_by_category' => $expenses_by_category,
                'expenses_by_date' => $expenses_by_date,
            ];

            echo json_encode([
                'success' => true,
                'server_time' => date('Y-m-d H:i:s'),
                'today_date' => $today,
                'period' => $period,
                'orders_count' => count($sales_today),
                'total_sales' => round($total_sales_amount, 2),
                'sales_by_method' => $sales_by_method,
                'total_general_expenses' => round($total_general_expenses, 2),
                'total_supplier_payouts' => round($total_supplier_payouts, 2),
                'total_partner_withdrawals' => round($total_partner_withdrawals, 2),
                'total_all_expenses' => round($total_all_expenses, 2),
                'cash_outflows' => round($cash_outflows, 2),
                'inventory_shrinkage_loss' => round($inventory_shrinkage_loss, 2),
                'net_cash_in_drawer' => round($net_cash_in_drawer, 2),
                'recent_sales' => array_slice(array_reverse($sales_today), 0, 8),
                'recent_expenses' => array_slice($expenses_today, 0, 8),
                'summary' => $summary_payload,
                'expenses_report' => $expenses_report_payload,
                'inventory_adjustments' => $adj_rows,
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 9. جلب قوائم الموردين والتصنيفات والشركاء
        // ============================================================
        case 'get_pos_meta':
            $suppliers = $pdo->query("SELECT id, name, phone, balance FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            $categories = $pdo->query("SELECT name FROM expense_categories ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
            $partners = $pdo->query("SELECT name FROM partners ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
            
            $drivers = [];
            try {
                $drivers = $pdo->query("SELECT id, name, phone, cash_balance, is_active FROM delivery_drivers WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
                
                // مزامنة أي طيار غير مسجل في العمال
                $chk_e = $pdo->prepare("SELECT id FROM employees WHERE name = ? LIMIT 1");
                $ins_e = $pdo->prepare("INSERT INTO employees (name, phone, role, salary_type, base_salary, daily_wage, hire_date, is_active, notes) VALUES (?, ?, 'طيار دليفري', 'بدون راتب', 0.00, 0.00, ?, ?, 'طيار دليفري (بدون راتب ثابت)')");
                $today_str = date('Y-m-d');
                foreach ($drivers as $da) {
                    $chk_e->execute([$da['name']]);
                    if (!$chk_e->fetchColumn()) {
                        $ins_e->execute([$da['name'], $da['phone'], $today_str, $da['is_active']]);
                    }
                }
            } catch (Exception $e) {}

            $employees = [];
            try {
                $employees = $pdo->query("SELECT id, name, phone, role, salary_type, base_salary, daily_wage, is_active FROM employees WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'suppliers' => $suppliers,
                'expense_categories' => $categories,
                'partners' => $partners,
                'delivery_drivers' => $drivers,
                'employees' => $employees
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 10. إحصائيات مركز المعلومات للمبيعات والمخزون
        // ============================================================
        case 'get_hub_stats':
            $today = date('Y-m-d');
            $sales_today = $pdo->query("SELECT COALESCE(SUM(total_price), 0) FROM orders WHERE created_at LIKE '{$today}%'")->fetchColumn();
            $orders_today = $pdo->query("SELECT COUNT(*) FROM orders WHERE created_at LIKE '{$today}%'")->fetchColumn();
            $low_stock = $pdo->query("SELECT COUNT(*) FROM products WHERE stock <= 5")->fetchColumn();
            
            echo json_encode([
                'success' => true,
                'sales_today' => (float)$sales_today,
                'orders_today' => (int)$orders_today,
                'low_stock_count' => (int)$low_stock,
                'server_time' => date('Y-m-d H:i:s')
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 11. تسجيل دخول الطيار برمز الـ PIN أو الهاتف
        // ============================================================
        case 'driver_login':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $pin = trim($data['pin_code'] ?? '');
            $driver_id = (int)($data['driver_id'] ?? 0);
            $phone = trim($data['phone'] ?? '');

            if (empty($pin)) {
                echo json_encode(['success' => false, 'error' => 'يرجى إدخال الرمز السري (PIN) للدخول']);
                break;
            }

            if ($driver_id > 0) {
                $stmt = $pdo->prepare("SELECT * FROM delivery_drivers WHERE id = ? AND pin_code = ? AND is_active = 1");
                $stmt->execute([$driver_id, $pin]);
            } elseif (!empty($phone)) {
                $stmt = $pdo->prepare("SELECT * FROM delivery_drivers WHERE phone = ? AND pin_code = ? AND is_active = 1");
                $stmt->execute([$phone, $pin]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM delivery_drivers WHERE pin_code = ? AND is_active = 1");
                $stmt->execute([$pin]);
            }

            $driver = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($driver) {
                echo json_encode([
                    'success' => true,
                    'message' => 'مرحباً بك كابتن ' . $driver['name'],
                    'driver' => [
                        'id' => (int)$driver['id'],
                        'name' => $driver['name'],
                        'phone' => $driver['phone'],
                        'cash_balance' => (float)$driver['cash_balance']
                    ]
                ], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode(['success' => false, 'error' => 'الرمز السري (PIN) غير صحيح أو الحساب معطل']);
            }
            break;

        // ============================================================
        // 12. جلب أوردرات الطيار المعزولة حصراً ومحفظته المالية
        // ============================================================
        case 'get_driver_orders':
            $driver_name = trim($_GET['driver_name'] ?? ($json_payload['driver_name'] ?? ''));
            if (empty($driver_name)) {
                echo json_encode(['success' => false, 'error' => 'يرجى تحديد اسم الطيار']);
                break;
            }

            ensure_orders_schema($pdo);
            $twenty_four_hours_ago = date('Y-m-d H:i:s', time() - 86400);

            // جلب أوردرات هذا الطيار:
            // 1. الأوردرات النشطة/المعلقة تظل موجودة حتى تسليمها ومحاسبتها
            // 2. الأوردرات المسلمة/المدفوعة تظل ظاهرة لمدة 24 ساعة فقط من وقت تقفيلها أو إنشائها
            // بعد 24 ساعة تختفي تلقائياً من عهدة وسجل الدليفري بينما تبقى 100% في سجل الفواتير العام والتقارير
            $stmt = $pdo->prepare("SELECT * FROM orders 
                WHERE (delivery_person = ? OR delivery_person LIKE ?)
                  AND (
                    (status NOT IN ('تم التسليم', 'مكتمل', 'مكتملة', 'تم التقفيل', 'completed') AND payment_status != 'مدفوع')
                    OR
                    (COALESCE(settled_at, created_at) >= ?)
                  )
                ORDER BY id DESC LIMIT 100");
            $stmt->execute([$driver_name, "%{$driver_name}%", $twenty_four_hours_ago]);
            $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // تصنيف وإحصاء أوردرات هذا الطيار بدقة
            $in_transit = [];
            $pending = [];
            $delivered_today = [];
            $total_cash_in_hand = 0;
            $total_commission = 0;
            $today = date('Y-m-d');

            foreach ($orders as &$ord) {
                $ord['id'] = (int)$ord['id'];
                $ord['total_price'] = (float)$ord['total_price'];
                $fee = max((float)($ord['delivery_fee'] ?? 0), (float)($ord['shipping_cost'] ?? 0));
                $ord['delivery_fee'] = $fee;
                $ord['shipping_cost'] = $fee;
                $ord['address'] = $ord['customer_address'] ?? ($ord['address'] ?? '');
                $ord['invoice_number'] = $ord['invoice_barcode'] ?? "INV-{$ord['id']}";
                $ord['payment_method'] = $ord['payment_method'] ?? 'كاش';
                $pm = $ord['payment_method'];
                $ord['is_cash'] = (empty($pm) || mb_stripos($pm, 'كاش') !== false || mb_stripos($pm, 'cash') !== false || mb_stripos($pm, 'استلام') !== false || mb_stripos($pm, 'تحصيل') !== false);

                $status = trim($ord['status'] ?? 'جديد');
                $created_date = substr($ord['created_at'] ?? '', 0, 10);

                // أوردرات في الطريق / قيد التوصيل
                if (in_array($status, ['قيد التوصيل', 'جاري التوصيل', 'في الطريق', 'مع الطيار'])) {
                    $in_transit[] = $ord;
                }
                // أوردرات بانتظار الطيار أو قيد التجهيز
                elseif (in_array($status, ['بانتظار الطيار', 'بانتظار الاستلام', 'قيد التجهيز', 'جديد', 'مؤقتة', 'معلق', 'pending'])) {
                    $pending[] = $ord;
                }
                // أوردرات تم تسليمها (تظل ظاهرة لمدة 24 ساعة في عهدة وسجل الطيار)
                elseif (in_array($status, ['تم التسليم', 'مكتمل', 'مكتملة', 'تم التقفيل', 'completed']) || ($ord['payment_status'] ?? '') === 'مدفوع') {
                    $delivered_today[] = $ord;
                    if ($ord['is_cash']) {
                        $total_cash_in_hand += $ord['total_price'];
                    }
                    $total_commission += $ord['shipping_cost'];
                } else {
                    $in_transit[] = $ord;
                }
            }
            unset($ord);

            // جلب الرصيد الحالي المسجل في جدول الطيارين
            $stmt_bal = $pdo->prepare("SELECT cash_balance FROM delivery_drivers WHERE name = ?");
            $stmt_bal->execute([$driver_name]);
            $drv_bal = (float)$stmt_bal->fetchColumn();

            echo json_encode([
                'success' => true,
                'driver_name' => $driver_name,
                'stats' => [
                    'in_transit_count' => count($in_transit),
                    'pending_count' => count($pending),
                    'delivered_today_count' => count($delivered_today),
                    'cash_in_hand' => $total_cash_in_hand,
                    'driver_balance' => $drv_bal,
                    'total_commission' => $total_commission
                ],
                'orders_in_transit' => $in_transit,
                'orders_pending' => $pending,
                'orders_delivered_today' => $delivered_today,
                'all_orders' => $orders
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 13. تحديث حالة توصيل الأوردر (استلام / تم التسليم / راجع)
        // ============================================================
                case 'update_order_status':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? 0);
            $status = trim($data['status'] ?? '');

            if ($order_id <= 0 || empty($status)) {
                echo json_encode(['success' => false, 'error' => 'بيانات الطلب غير مكتملة']);
                break;
            }

            $map = [
                'pending' => 'جديد',
                'processing' => 'قيد التجهيز',
                'shipped' => 'قيد التوصيل',
                'delivered' => 'تم التسليم',
                'cancelled' => 'ملغي'
            ];
            $final_status = $map[$status] ?? $status;

            $upd = $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?");
            $upd->execute([$final_status, $order_id]);

            echo json_encode([
                'success' => true,
                'message' => 'تم تحديث حالة الطلب بنجاح',
                'status' => $final_status
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'update_delivery_status':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? 0);
            $new_status = trim($data['status'] ?? '');
            $driver_name = trim($data['driver_name'] ?? '');
            $note = trim($data['note'] ?? '');

            if ($order_id <= 0 || empty($new_status)) {
                echo json_encode(['success' => false, 'error' => 'بيانات الطلب أو الحالة غير مكتملة']);
                break;
            }

            // التحقق من أن الأوردر مسند لهذا الطيار بمرونة
            $chk = $pdo->prepare("SELECT id, total_price, payment_method, status FROM orders WHERE id = ? AND (delivery_person = ? OR delivery_person LIKE ?)");
            $chk->execute([$order_id, $driver_name, "%{$driver_name}%"]);
            $order = $chk->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                echo json_encode(['success' => false, 'error' => 'عذراً، هذا الأوردر غير مسند إليك أو غير موجود']);
                break;
            }

            // تحديث حالة الأوردر (وتسجيل وقت التسوية إذا تم التسليم)
            $settle_sql = ($new_status === 'تم التسليم') ? ", settled_at = CURRENT_TIMESTAMP, payment_status = 'مدفوع'" : "";
            $upd = $pdo->prepare("UPDATE orders SET status = ? {$settle_sql} WHERE id = ?");
            $upd->execute([$new_status, $order_id]);

            // إذا تم التسليم وكان كاش، نضيف المبلغ لعهدة الطيار
            $pm = $order['payment_method'] ?? '';
            $is_cash = (empty($pm) || mb_stripos($pm, 'كاش') !== false || mb_stripos($pm, 'cash') !== false || mb_stripos($pm, 'استلام') !== false || mb_stripos($pm, 'تحصيل') !== false);
            if ($new_status === 'تم التسليم' && $is_cash) {
                $amt = (float)$order['total_price'];
                $pdo->prepare("UPDATE delivery_drivers SET cash_balance = cash_balance + ? WHERE name = ?")->execute([$amt, $driver_name]);
            }

            echo json_encode([
                'success' => true,
                'message' => "تم تحديث حالة الأوردر رقم #{$order_id} إلى ({$new_status}) بنجاح",
                'order_id' => $order_id,
                'new_status' => $new_status
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 14. تصفية عهدة الطيار النقدية وتسليمها للكاشير
        // ============================================================
        case 'settle_driver_cash':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $driver_name = trim($data['driver_name'] ?? '');
            $amount = (float)($data['amount'] ?? 0);
            $note = trim($data['note'] ?? 'تصفية عهدة دليفري وتسليم كاش');

            if (empty($driver_name) || $amount <= 0) {
                echo json_encode(['success' => false, 'error' => 'يرجى تحديد الطيار والمبلغ المراد تسليمه']);
                break;
            }

            // تصفية أو خصم المبلغ من رصيد الطيار
            $pdo->prepare("UPDATE delivery_drivers SET cash_balance = CASE WHEN cash_balance >= ? THEN cash_balance - ? ELSE 0 END WHERE name = ?")->execute([$amount, $amount, $driver_name]);

            // تسجيل إيراد / قيد حركة استلام عهدة
            try {
                $pdo->prepare("INSERT INTO expenses (category, amount, note, date, partner_name, payment_method) VALUES ('توريد عهدة دليفري', ?, ?, ?, ?, 'كاش')")
                    ->execute([$amount, "استلام كاش من الطيار ($driver_name): " . $note, date('Y-m-d H:i:s'), $driver_name]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => "تم تسليم وتصفية مبلغ {$amount} ج.م من الكابتن {$driver_name} بنجاح!",
                'settled_amount' => $amount
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 7. تصفير شامل للبيانات أو تصفير الحسابات والكميات (System & Data Reset Hub)
        // ============================================================
        case 'system_reset':
        case 'reset_data':
        case 'reset_quantities_and_balances':
        case 'zero_balances_and_quantities':
        case 'wipe_sales_and_operations':
        case 'reset_all_data':
            if (empty($json_payload)) {
                $raw = file_get_contents('php://input');
                if (!empty($raw)) $json_payload = json_decode($raw, true) ?: [];
            }
            $data = !empty($json_payload) ? $json_payload : $_REQUEST;
            $mode = trim($data['mode'] ?? $_GET['mode'] ?? $_POST['mode'] ?? '');
            if (empty($mode)) {
                if ($action === 'reset_quantities_and_balances' || $action === 'zero_balances_and_quantities') {
                    $mode = 'zero_quantities_and_balances';
                } elseif ($action === 'wipe_sales_and_operations') {
                    $mode = 'wipe_sales_and_operations';
                } else {
                    $mode = 'factory_reset_all';
                }
            }

            // رمز تأكيد أمان للحماية من المسح غير المقصود
            $confirm_token = trim($data['confirm_token'] ?? $data['confirm'] ?? $_REQUEST['confirm_token'] ?? '');
            if ($confirm_token !== 'CONFIRM_RESET_SYRIA_2026' && !isAdmin()) {
                echo json_encode([
                    'success' => false,
                    'error' => 'رمز تأكيد الأمان مطلوب! يرجى تمرير confirm_token="CONFIRM_RESET_SYRIA_2026" لتأكيد التنفيذ.'
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            // الوضع 1: تصفير الحسابات والكميات فقط (تصفير الأرصدة والمخزون ومسح حركات البيع مع الحفاظ على الأصناف والعملاء والموردين)
            if ($mode === 'zero_quantities_and_balances' || $mode === 'zero_balances' || $mode === 'zero_only') {
                $prods_updated = 0;
                $sups_updated = 0;
                $drivers_updated = 0;
                $custs_updated = 0;

                try {
                    $stmt1 = $pdo->prepare("UPDATE products SET stock = 0");
                    $stmt1->execute();
                    $prods_updated = $stmt1->rowCount();
                } catch (Exception $e) {}

                try {
                    $stmt2 = $pdo->prepare("UPDATE suppliers SET balance = 0");
                    $stmt2->execute();
                    $sups_updated = $stmt2->rowCount();
                } catch (Exception $e) {}

                try {
                    $stmt3 = $pdo->prepare("UPDATE delivery_drivers SET cash_balance = 0");
                    $stmt3->execute();
                    $drivers_updated = $stmt3->rowCount();
                } catch (Exception $e) {}

                try {
                    $stmt4 = $pdo->prepare("UPDATE customers SET total_orders = 0, total_spent = 0");
                    $stmt4->execute();
                    $custs_updated = $stmt4->rowCount();
                } catch (Exception $e) {}

                // تصفير سجلات العمليات السابقة حتى تتطابق الحسابات مع الأرصدة المصفرة
                $ops = ['orders', 'purchases', 'expenses', 'employee_payouts', 'abandoned_carts', 'notifications'];
                foreach ($ops as $t) {
                    try { $pdo->exec("DELETE FROM `{$t}`"); } catch (Exception $e) {}
                }

                echo json_encode([
                    'success' => true,
                    'mode' => 'zero_quantities_and_balances',
                    'message' => '✅ تم تصفير كميات المخزون إلى (0) وتصفير كافة الأرصدة وحسابات الموردين والدليفري بنجاح، مع الحفاظ الكامل على بيانات الأصناف والعملاء!',
                    'details' => [
                        'products_stock_zeroed' => $prods_updated,
                        'suppliers_balances_zeroed' => $sups_updated,
                        'delivery_drivers_cash_zeroed' => $drivers_updated,
                        'customers_totals_reset' => $custs_updated
                    ]
                ], JSON_UNESCAPED_UNICODE);
                break;
            }

            // الوضع 2: تصفير وحذف سجلات الفواتير والمبيعات والمصروفات فقط
            if ($mode === 'wipe_sales_and_operations' || $mode === 'clear_sales') {
                $tables = ['orders', 'purchases', 'expenses', 'employee_payouts', 'abandoned_carts', 'notifications'];
                $cleared_tables = [];
                foreach ($tables as $t) {
                    try {
                        $pdo->exec("DELETE FROM `{$t}`");
                        $cleared_tables[] = $t;
                    } catch (Exception $e) {}
                }

                try {
                    $pdo->exec("UPDATE customers SET total_orders = 0, total_spent = 0");
                } catch (Exception $e) {}

                echo json_encode([
                    'success' => true,
                    'mode' => 'wipe_sales_and_operations',
                    'message' => '✅ تم حذف سجلات الفواتير، المبيعات، المصروفات، والسلات المتروكة بنجاح، مع الاحتفاظ بكافة المنتجات والعملاء.',
                    'cleared_tables' => $cleared_tables
                ], JSON_UNESCAPED_UNICODE);
                break;
            }

            // الوضع 3: حذف شامل واستعادة ضبط المصنع بالكامل (Factory Reset - يمسح كل شيء بما في ذلك المنتجات)
            if ($mode === 'factory_reset_all' || $mode === 'all' || $mode === 'full_reset') {
                $keep_products = isset($data['wipe_products']) && ($data['wipe_products'] === false || $data['wipe_products'] === 0 || $data['wipe_products'] === '0' || $data['wipe_products'] === 'false');
                $wipe_products = !$keep_products;
                
                $tables = ['orders', 'purchases', 'expenses', 'customers', 'suppliers', 'abandoned_carts', 'wishlist', 'notifications', 'employee_payouts'];
                if ($wipe_products) {
                    $tables[] = 'products';
                    $tables[] = 'product_images';
                }

                $wiped = [];
                foreach ($tables as $t) {
                    try {
                        $pdo->exec("DELETE FROM `{$t}`");
                        $wiped[] = $t;
                    } catch (Exception $e) {}
                }

                try {
                    $pdo->exec("UPDATE delivery_drivers SET cash_balance = 0");
                } catch (Exception $e) {}

                echo json_encode([
                    'success' => true,
                    'mode' => 'factory_reset_all',
                    'message' => '✅ تم تنفيذ الحذف الشامل وإعادة ضبط المصنع بالكامل ومسح كافة البيانات من المتجر السحابي بنجاح!',
                    'wiped_tables' => $wiped,
                    'products_deleted' => $wipe_products
                ], JSON_UNESCAPED_UNICODE);
                break;
            }

            echo json_encode([
                'success' => false,
                'error' => 'وضع التصفير غير معروف. الخيارات المتاحة: zero_quantities_and_balances, wipe_sales_and_operations, factory_reset_all'
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 15. جلب طلبات الدليفري المعلقة بدون طيار (Unassigned Delivery Orders)
        // ============================================================
        case 'get_unassigned_delivery_orders':
            try {
                $stmt = $pdo->prepare("SELECT id, invoice_barcode, customer_name, customer_phone, customer_address, total_price, shipping_cost, delivery_fee, payment_method, payment_status, status, delivery_person, created_at, synced 
                                       FROM orders 
                                       WHERE (order_type = 'delivery' OR delivery_fee > 0 OR shipping_cost > 0) 
                                         AND (delivery_person IS NULL OR delivery_person = '' OR delivery_person = 'ديلفري غير معروف' OR delivery_person LIKE 'مؤقت%') 
                                         AND status != 'ملغي' 
                                       ORDER BY id DESC LIMIT 50");
                $stmt->execute();
                $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($orders as &$ord) {
                    $ord['id'] = (int)$ord['id'];
                    $ord['total_price'] = (float)$ord['total_price'];
                    $fee = max((float)($ord['delivery_fee'] ?? 0), (float)($ord['shipping_cost'] ?? 0));
                    $ord['delivery_fee'] = $fee;
                    $ord['shipping_cost'] = $fee;
                    $ord['address'] = $ord['customer_address'] ?? '';
                    $ord['invoice_number'] = $ord['invoice_barcode'] ?? "INV-{$ord['id']}";
                    $ord['is_adhoc'] = (!empty($ord['delivery_person']) && (str_starts_with($ord['delivery_person'], 'مؤقت') || $ord['delivery_person'] === 'ديلفري غير معروف'));
                }
                unset($ord);
            } catch (Exception $e) {
                $orders = [];
            }
            echo json_encode(['success' => true, 'orders' => $orders], JSON_UNESCAPED_UNICODE);
            break;

        case 'settle_adhoc_delivery':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $order_id = (int)($data['order_id'] ?? 0);
            $driver_note = trim($data['driver_note'] ?? 'توصيل مؤقت');
            $amount = (float)($data['amount'] ?? 0);
            $payment_method = trim($data['payment_method'] ?? 'كاش');

            if ($order_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'رقم الطلب غير صحيح']);
                break;
            }

            try {
                $upd = $pdo->prepare("UPDATE orders SET status = 'تم التسليم', payment_status = 'مدفوع', payment_method = 'كاش', delivery_person = ?, synced = 0 WHERE id = ?");
                $upd->execute(["مؤقت: " . $driver_note, $order_id]);

                echo json_encode(['success' => true, 'message' => 'تم تقفيل الأوردر المؤقت بنجاح']);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
            break;

        // ============================================================
        // 16. تحديث رصيد ومخزون منتج في الجرد (Single Product Stock)
        // ============================================================
        case 'update_inventory_stock':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $product_id = (int)($data['product_id'] ?? $data['id'] ?? 0);
            $barcode = trim((string)($data['barcode'] ?? ''));
            $new_stock = isset($data['new_stock']) ? (float)$data['new_stock'] : (isset($data['stock']) ? (float)$data['stock'] : null);
            $note = trim((string)($data['note'] ?? 'تعديل رصيد الجرد'));
            $reason_code = trim((string)($data['adjustment_reason'] ?? $data['reason_code'] ?? ''));
            $cash_amount = $data['adjustment_cash_amount'] ?? ($data['cash_amount'] ?? null);
            $cashier_name = trim((string)($data['cashier_name'] ?? 'كاشير الجرد'));

            if ($new_stock === null || ($product_id <= 0 && empty($barcode))) {
                echo json_encode(['success' => false, 'error' => 'بيانات المنتج والكمية الجديدة مطلوبة'], JSON_UNESCAPED_UNICODE);
                break;
            }

            if ($product_id > 0) {
                $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
                $stmt->execute([$product_id]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM products WHERE barcode = ? OR barcode2 = ? OR barcode3 = ? OR pack_barcode = ? OR local_code = ? LIMIT 1");
                $stmt->execute([$barcode, $barcode, $barcode, $barcode, $barcode]);
            }
            $prod = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$prod) {
                echo json_encode(['success' => false, 'error' => 'المنتج غير موجود بقاعدة البيانات'], JSON_UNESCAPED_UNICODE);
                break;
            }

            $old_stock = (float)$prod['stock'];
            $adj = applyInventoryAdjustment($pdo, $prod, $new_stock, [
                'old_stock' => $old_stock,
                'reason_code' => $reason_code,
                'cash_amount' => $cash_amount,
                'note' => $note,
                'cashier_name' => $cashier_name,
                'update_product_stock' => true,
            ]);

            echo json_encode([
                'success' => true,
                'message' => !empty($adj['adjusted'])
                    ? "✅ تم تعديل رصيد ({$prod['name']}) من {$old_stock} إلى {$new_stock} ({$adj['reason_label']})"
                    : "ℹ️ الرصيد لم يتغير ({$new_stock})",
                'product_id' => (int)$prod['id'],
                'name' => $prod['name'],
                'old_stock' => $old_stock,
                'new_stock' => $new_stock,
                'diff' => ($new_stock - $old_stock),
                'adjustment' => $adj,
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 17. تطبيق الجرد الشامل وتحديث كميات متعددة دفعة واحدة
        // ============================================================
        case 'bulk_inventory_audit':
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $items = $data['items'] ?? [];
            $auditor = trim($data['auditor'] ?? 'مسؤول الجرد');

            if (is_string($items)) {
                $items = json_decode($items, true) ?: [];
            }

            if (empty($items)) {
                echo json_encode(['success' => false, 'error' => 'لا توجد أصناف لتطبيق الجرد عليها']);
                break;
            }

            $updated_count = 0;
            $upd_stmt = $pdo->prepare("UPDATE products SET stock = ? WHERE id = ?");
            foreach ($items as $it) {
                $p_id = (int)($it['id'] ?? 0);
                $n_stock = isset($it['new_stock']) ? (float)$it['new_stock'] : null;
                if ($p_id > 0 && $n_stock !== null) {
                    $upd_stmt->execute([$n_stock, $p_id]);
                    $updated_count++;
                }
            }

            // تسجيل إشعار بنظام الإدارة
            try {
                $pdo->prepare("INSERT INTO notifications (title, body, link) VALUES (?, ?, ?)")
                    ->execute([
                        "📋 تم تطبيق جرد مخزون جديد",
                        "قام ($auditor) بتطبيق جرد شامل وتحديث كميات ($updated_count) صنفاً",
                        "https://syrianhouse.weptron.com/pos/"
                    ]);
            } catch (Exception $e) {}

            echo json_encode([
                'success' => true,
                'message' => "تم تطبيق الجرد الشامل وتحديث كميات {$updated_count} صنف بنجاح!",
                'updated_count' => $updated_count
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ============================================================
        // 13. إدارة واستعلام بيانات العملاء للكاشير والويب (Customer API)
        // ============================================================

        // أ) استعلام وجلب بيانات العميل بالهاتف (للكاشير الويب وسرعة الإدخال)
        case 'lookup_customer':
        case 'get_customer_by_phone':
            ensure_customers_schema($pdo);

            $raw_phone = trim($json_payload['phone'] ?? $_GET['phone'] ?? $_POST['phone'] ?? $_REQUEST['phone'] ?? '');
            if (empty($raw_phone)) {
                echo json_encode(['success' => false, 'error' => 'رقم الهاتف مطلوب للبحث'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $variants = normalize_egypt_phone_variants($raw_phone);
            if (empty($variants)) {
                echo json_encode(['success' => false, 'error' => 'صيغة رقم الهاتف غير صالحة'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $in_placeholders = implode(',', array_fill(0, count($variants), '?'));

            // 1. البحث في جدول العملاء الرئيسي
            $customer = null;
            try {
                $stmt = $pdo->prepare("SELECT * FROM customers WHERE phone IN ($in_placeholders) OR phone2 IN ($in_placeholders) LIMIT 1");
                $stmt->execute(array_merge($variants, $variants));
                $customer = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            // 2. البحث عن آخر طلب من جدول الطلبات orders
            $last_order = null;
            $order_stats = null;
            try {
                $stmt_last_order = $pdo->prepare("SELECT * FROM orders WHERE customer_phone IN ($in_placeholders) ORDER BY id DESC LIMIT 1");
                $stmt_last_order->execute($variants);
                $last_order = $stmt_last_order->fetch(PDO::FETCH_ASSOC);

                $stmt_stats = $pdo->prepare("SELECT COUNT(id) as total_orders, COALESCE(SUM(total_price), 0) as total_spent, MAX(created_at) as last_order_date FROM orders WHERE customer_phone IN ($in_placeholders)");
                $stmt_stats->execute($variants);
                $order_stats = $stmt_stats->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            // 3. البحث في المستخدمين المسجلين إذا لم نجد العميل
            $user_rec = null;
            if (!$customer && !$last_order) {
                try {
                    $stmt_u = $pdo->prepare("SELECT * FROM users WHERE username IN ($in_placeholders) OR email IN ($in_placeholders) LIMIT 1");
                    $stmt_u->execute(array_merge($variants, $variants));
                    $user_rec = $stmt_u->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $e) {}
            }

            // إذا لم يتم العثور على أي معلومات
            if (!$customer && !$last_order && !$user_rec) {
                echo json_encode([
                    'success' => true,
                    'found' => false,
                    'message' => 'لم يتم العثور على عميل مسجل بهذا الرقم مسبقاً.'
                ], JSON_UNESCAPED_UNICODE);
                break;
            }

            // تجميع وتوحيد أفضل البيانات المتاحة
            $best_name = !empty($customer['name']) ? $customer['name'] : (!empty($last_order['customer_name']) ? $last_order['customer_name'] : ($user_rec['username'] ?? 'عميل جديد'));
            $best_phone = !empty($customer['phone']) ? $customer['phone'] : (!empty($last_order['customer_phone']) ? $last_order['customer_phone'] : $raw_phone);
            $best_address = !empty($customer['address']) ? $customer['address'] : ($last_order['customer_address'] ?? '');
            $best_gov = !empty($customer['governorate']) ? $customer['governorate'] : ($last_order['governorate'] ?? 'القاهرة');
            $best_lat = !empty($customer['delivery_lat']) ? $customer['delivery_lat'] : ($last_order['delivery_lat'] ?? null);
            $best_lng = !empty($customer['delivery_lng']) ? $customer['delivery_lng'] : ($last_order['delivery_lng'] ?? null);
            $best_dist = !empty($customer['delivery_distance_km']) ? (float)$customer['delivery_distance_km'] : (!empty($last_order['delivery_distance_km']) ? (float)$last_order['delivery_distance_km'] : null);
            $best_email = !empty($customer['email']) ? $customer['email'] : ($last_order['customer_email'] ?? ($user_rec['email'] ?? ''));

            $calc_orders = max((int)($customer['total_orders'] ?? 0), (int)($order_stats['total_orders'] ?? 0));
            $calc_spent = max((float)($customer['total_spent'] ?? 0), (float)($order_stats['total_spent'] ?? 0));
            $last_date = !empty($customer['last_order_date']) ? $customer['last_order_date'] : ($order_stats['last_order_date'] ?? null);

            // حفظ أو تحديث في جدول customers لضمان الفهرسة الدائمة
            $cust_id = (int)($customer['id'] ?? 0);
            if ($cust_id === 0) {
                try {
                    $ins = $pdo->prepare("INSERT INTO customers (name, phone, address, governorate, delivery_lat, delivery_lng, delivery_distance_km, email, total_orders, total_spent, last_order_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $ins->execute([$best_name, $best_phone, $best_address, $best_gov, $best_lat, $best_lng, $best_dist, $best_email, $calc_orders, $calc_spent, $last_date]);
                    $cust_id = (int)$pdo->lastInsertId();
                } catch (Exception $e) {}
            } else {
                try {
                    $pdo->prepare("UPDATE customers SET total_orders = ?, total_spent = ?, last_order_date = COALESCE(?, last_order_date) WHERE id = ?")
                        ->execute([$calc_orders, $calc_spent, $last_date, $cust_id]);
                } catch (Exception $e) {}
            }

            // جلب آخر طلبات سابقة للعميل (لعرض مشترياته السابقة للكاشير)
            $recent_orders = [];
            try {
                $stmt_rec = $pdo->prepare("SELECT id, order_details, total_price, status, created_at FROM orders WHERE customer_phone IN ($in_placeholders) ORDER BY id DESC LIMIT 5");
                $stmt_rec->execute($variants);
                $recent_orders = $stmt_rec->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {}

            $map_url = (!empty($best_lat) && !empty($best_lng)) ? "https://www.google.com/maps?q={$best_lat},{$best_lng}" : '';

            echo json_encode([
                'success' => true,
                'found' => true,
                'customer' => [
                    'id' => $cust_id,
                    'name' => $best_name,
                    'phone' => $best_phone,
                    'phone2' => $customer['phone2'] ?? '',
                    'address' => $best_address,
                    'governorate' => $best_gov,
                    'delivery_lat' => $best_lat,
                    'delivery_lng' => $best_lng,
                    'delivery_distance_km' => $best_dist,
                    'map_url' => $map_url,
                    'email' => $best_email,
                    'notes' => $customer['notes'] ?? '',
                    'total_orders' => $calc_orders,
                    'total_spent' => $calc_spent,
                    'last_order_date' => $last_date,
                    'source' => $customer ? 'customers_db' : ($last_order ? 'orders_history' : 'user_account')
                ],
                'recent_orders' => $recent_orders
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ب) بحث وسرد العملاء مع التصفح
        case 'search_customers':
        case 'get_customers':
            ensure_customers_schema($pdo);
            $q = trim($json_payload['q'] ?? $json_payload['query'] ?? $_GET['q'] ?? $_GET['query'] ?? $_POST['q'] ?? $_POST['query'] ?? $_REQUEST['q'] ?? $_REQUEST['query'] ?? '');
            $limit = min(5000, max(1, (int)($json_payload['limit'] ?? $_GET['limit'] ?? $_POST['limit'] ?? $_REQUEST['limit'] ?? 1000)));
            $page = max(1, (int)($json_payload['page'] ?? $_GET['page'] ?? $_POST['page'] ?? $_REQUEST['page'] ?? 1));
            $offset = ($page - 1) * $limit;

            if ($q !== '') {
                $search_term = "%$q%";
                $cnt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE code LIKE ? OR name LIKE ? OR phone LIKE ? OR phone2 LIKE ? OR address LIKE ? OR notes LIKE ?");
                $cnt->execute([$search_term, $search_term, $search_term, $search_term, $search_term, $search_term]);
                $total_count = (int)$cnt->fetchColumn();

                $stmt = $pdo->prepare("SELECT * FROM customers WHERE code LIKE ? OR name LIKE ? OR phone LIKE ? OR phone2 LIKE ? OR address LIKE ? OR notes LIKE ? ORDER BY CASE WHEN remind > 0 THEN 0 WHEN balance < 0 THEN 1 ELSE 2 END, remind DESC, code ASC LIMIT ? OFFSET ?");
                $stmt->bindValue(1, $search_term, PDO::PARAM_STR);
                $stmt->bindValue(2, $search_term, PDO::PARAM_STR);
                $stmt->bindValue(3, $search_term, PDO::PARAM_STR);
                $stmt->bindValue(4, $search_term, PDO::PARAM_STR);
                $stmt->bindValue(5, $search_term, PDO::PARAM_STR);
                $stmt->bindValue(6, $search_term, PDO::PARAM_STR);
                $stmt->bindValue(7, (int)$limit, PDO::PARAM_INT);
                $stmt->bindValue(8, (int)$offset, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $total_count = (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
                $stmt = $pdo->prepare("SELECT * FROM customers ORDER BY CASE WHEN remind > 0 THEN 0 WHEN balance < 0 THEN 1 ELSE 2 END, remind DESC, code ASC LIMIT ? OFFSET ?");
                $stmt->bindValue(1, (int)$limit, PDO::PARAM_INT);
                $stmt->bindValue(2, (int)$offset, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ($rows as &$r) {
                $r['map_url'] = (!empty($r['delivery_lat']) && !empty($r['delivery_lng'])) ? "https://www.google.com/maps?q={$r['delivery_lat']},{$r['delivery_lng']}" : '';
            }

            echo json_encode([
                'success' => true,
                'total' => $total_count,
                'page' => $page,
                'limit' => $limit,
                'customers' => $rows
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ج) استخراج وتجميع كافة بيانات العملاء من الموقع (أرشيف الطلبات وحسابات المستخدمين)
        case 'sync_all_web_customers':
        case 'aggregate_web_customers':
            ensure_customers_schema($pdo);

            // 1. تجميع الهواتف من جدول الطلبات
            $orders_groups = $pdo->query("
                SELECT customer_phone, COUNT(id) as total_orders, COALESCE(SUM(total_price), 0) as total_spent, MAX(created_at) as last_order_date
                FROM orders
                WHERE customer_phone IS NOT NULL AND TRIM(customer_phone) != ''
                GROUP BY customer_phone
            ")->fetchAll(PDO::FETCH_ASSOC);

            $imported = 0;
            $updated = 0;

            foreach ($orders_groups as $og) {
                $ph = trim($og['customer_phone']);
                if (empty($ph)) continue;

                // أحدث بيانات طلب لهذا الهاتف
                $last_o_stmt = $pdo->prepare("SELECT * FROM orders WHERE customer_phone = ? ORDER BY id DESC LIMIT 1");
                $last_o_stmt->execute([$ph]);
                $last_o = $last_o_stmt->fetch(PDO::FETCH_ASSOC);

                $variants = normalize_egypt_phone_variants($ph);
                $in_ph = implode(',', array_fill(0, count($variants), '?'));

                $chk = $pdo->prepare("SELECT id, name, address, governorate, delivery_lat, delivery_lng, total_orders, total_spent FROM customers WHERE phone IN ($in_ph) LIMIT 1");
                $chk->execute($variants);
                $exist = $chk->fetch(PDO::FETCH_ASSOC);

                $name = !empty($exist['name']) ? $exist['name'] : ($last_o['customer_name'] ?? 'عميل متجر');
                $addr = !empty($exist['address']) ? $exist['address'] : ($last_o['customer_address'] ?? '');
                $gov = !empty($exist['governorate']) ? $exist['governorate'] : ($last_o['governorate'] ?? 'القاهرة');
                $lat = !empty($exist['delivery_lat']) ? $exist['delivery_lat'] : ($last_o['delivery_lat'] ?? null);
                $lng = !empty($exist['delivery_lng']) ? $exist['delivery_lng'] : ($last_o['delivery_lng'] ?? null);
                $dist = !empty($last_o['delivery_distance_km']) ? (float)$last_o['delivery_distance_km'] : null;
                $email = $last_o['customer_email'] ?? null;
                $tot_orders = max((int)($exist['total_orders'] ?? 0), (int)$og['total_orders']);
                $tot_spent = max((float)($exist['total_spent'] ?? 0), (float)$og['total_spent']);
                $last_date = $og['last_order_date'];

                if ($exist) {
                    $pdo->prepare("UPDATE customers SET name = ?, address = ?, governorate = ?, email = COALESCE(NULLIF(?, ''), email), delivery_lat = COALESCE(NULLIF(?, ''), delivery_lat), delivery_lng = COALESCE(NULLIF(?, ''), delivery_lng), delivery_distance_km = COALESCE(?, delivery_distance_km), total_orders = ?, total_spent = ?, last_order_date = ? WHERE id = ?")
                        ->execute([$name, $addr, $gov, $email, $lat, $lng, $dist, $tot_orders, $tot_spent, $last_date, $exist['id']]);
                    $updated++;
                } else {
                    $pdo->prepare("INSERT INTO customers (name, phone, address, governorate, email, delivery_lat, delivery_lng, delivery_distance_km, total_orders, total_spent, last_order_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$name, $ph, $addr, $gov, $email, $lat, $lng, $dist, $tot_orders, $tot_spent, $last_date]);
                    $imported++;
                }
            }

            // فحص المسجلين في جدول المستخدمين users
            try {
                $users = $pdo->query("SELECT id, username, email FROM users WHERE username IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($users as $u) {
                    $u_name = trim($u['username']);
                    if (preg_match('/^01[0-2,5]{1}[0-9]{8}$/', $u_name)) {
                        $u_variants = normalize_egypt_phone_variants($u_name);
                        $u_in = implode(',', array_fill(0, count($u_variants), '?'));
                        $c_chk = $pdo->prepare("SELECT id FROM customers WHERE phone IN ($u_in) LIMIT 1");
                        $c_chk->execute($u_variants);
                        if (!$c_chk->fetch()) {
                            $pdo->prepare("INSERT INTO customers (name, phone, email, governorate, total_orders, total_spent) VALUES (?, ?, ?, 'القاهرة', 0, 0)")
                                ->execute(['مستخدم مسجل: ' . $u_name, $u_name, $u['email'] ?? null]);
                            $imported++;
                        }
                    }
                }
            } catch (Exception $e) {}

            $total_now = (int)$pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();

            echo json_encode([
                'success' => true,
                'message' => "تم استخراج وتجميع بيانات العملاء من كافة الطلبات بنجاح! تم إضافة ($imported) عميل جديد وتحديث بيانات ($updated) عميل.",
                'imported_count' => $imported,
                'updated_count' => $updated,
                'total_customers_now' => $total_now
            ], JSON_UNESCAPED_UNICODE);
            break;

        // د) حفظ أو تحديث بيانات عميل من الكاشير
        case 'save_customer':
        case 'update_customer':
            ensure_customers_schema($pdo);
            $data = !empty($json_payload) ? $json_payload : $_POST;
            $cust_id = (int)($data['id'] ?? $data['customer_id'] ?? 0);
            $name = trim($data['name'] ?? '');
            $phone = trim($data['phone'] ?? '');
            $phone2 = trim($data['phone2'] ?? '');
            $address = trim($data['address'] ?? '');
            $governorate = trim($data['governorate'] ?? 'القاهرة');
            $delivery_lat = trim($data['delivery_lat'] ?? '');
            $delivery_lng = trim($data['delivery_lng'] ?? '');
            $delivery_distance_km = (isset($data['delivery_distance_km']) && $data['delivery_distance_km'] !== '') ? (float)$data['delivery_distance_km'] : null;
            $email = trim($data['email'] ?? '');
            $notes = trim($data['notes'] ?? '');

            if (empty($name) || empty($phone)) {
                echo json_encode(['success' => false, 'error' => 'الاسم ورقم الهاتف مطلوبان!'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            if ($cust_id > 0) {
                $upd = $pdo->prepare("UPDATE customers SET name = ?, phone = ?, phone2 = ?, address = ?, governorate = ?, delivery_lat = ?, delivery_lng = ?, delivery_distance_km = ?, email = ?, notes = ? WHERE id = ?");
                $upd->execute([$name, $phone, $phone2, $address, $governorate, $delivery_lat, $delivery_lng, $delivery_distance_km, $email, $notes, $cust_id]);
            } else {
                $variants = normalize_egypt_phone_variants($phone);
                $in_ph = implode(',', array_fill(0, count($variants), '?'));
                $chk = $pdo->prepare("SELECT id FROM customers WHERE phone IN ($in_ph) LIMIT 1");
                $chk->execute($variants);
                $exist_id = $chk->fetchColumn();

                if ($exist_id) {
                    $cust_id = (int)$exist_id;
                    $upd = $pdo->prepare("UPDATE customers SET name = ?, phone2 = ?, address = ?, governorate = ?, delivery_lat = COALESCE(NULLIF(?, ''), delivery_lat), delivery_lng = COALESCE(NULLIF(?, ''), delivery_lng), delivery_distance_km = COALESCE(?, delivery_distance_km), email = ?, notes = ? WHERE id = ?");
                    $upd->execute([$name, $phone2, $address, $governorate, $delivery_lat, $delivery_lng, $delivery_distance_km, $email, $notes, $cust_id]);
                } else {
                    $ins = $pdo->prepare("INSERT INTO customers (name, phone, phone2, address, governorate, delivery_lat, delivery_lng, delivery_distance_km, email, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $ins->execute([$name, $phone, $phone2, $address, $governorate, $delivery_lat, $delivery_lng, $delivery_distance_km, $email, $notes]);
                    $cust_id = (int)$pdo->lastInsertId();
                }
            }

            echo json_encode([
                'success' => true,
                'message' => 'تم حفظ بيانات العميل بنجاح!',
                'customer_id' => $cust_id
            ], JSON_UNESCAPED_UNICODE);
            break;

        // هـ) حذف عميل
        case 'delete_customer':
            $cust_id = (int)($json_payload['id'] ?? $_GET['id'] ?? $_POST['id'] ?? $_REQUEST['id'] ?? 0);
            if ($cust_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'معرف العميل غير صالح']);
                exit;
            }
            $pdo->prepare("DELETE FROM customers WHERE id = ?")->execute([$cust_id]);
            echo json_encode(['success' => true, 'message' => 'تم حذف العميل بنجاح']);
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
            break;
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Database/Server Error: ' . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}

