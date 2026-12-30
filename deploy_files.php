<?php
/**
 * Automated Deployer: copies files from git clone to live pos/ and api_sync.php
 */
error_reporting(E_ALL);
ini_set('display_errors', 1);

$token = $_GET['token'] ?? $_POST['token'] ?? '';
if ($token !== 'syrian_home_pos_secret_token_2026') {
    http_response_code(403);
    die(json_encode(['error' => 'Unauthorized']));
}

$sourceDir = __DIR__;
$targetRoot = dirname(__DIR__); // public_html

$copied = [];
$errors = [];

// 1. Copy api_sync.php
$apiSyncSrc = $sourceDir . '/api_sync.php';
$apiSyncDst = $targetRoot . '/api_sync.php';
if (file_exists($apiSyncSrc)) {
    if (copy($apiSyncSrc, $apiSyncDst)) {
        $copied[] = 'api_sync.php';
    } else {
        $errors[] = 'Failed to copy api_sync.php';
    }
}

// 2. Recursively copy pos/ directory
function copyFolder($src, $dst, &$copied, &$errors) {
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    $dir = opendir($src);
    while (false !== ($file = readdir($dir))) {
        if ($file != '.' && $file != '..' && $file != '.git') {
            if (is_dir($src . '/' . $file)) {
                copyFolder($src . '/' . $file, $dst . '/' . $file, $copied, $errors);
            } else {
                if (copy($src . '/' . $file, $dst . '/' . $file)) {
                    $copied[] = $dst . '/' . $file;
                } else {
                    $errors[] = 'Failed to copy ' . $file;
                }
            }
        }
    }
    closedir($dir);
}

$rootPhpFiles = [
    'storefront_helpers.php',
    'header.php',
    'index.php',
    'shop.php',
    'product.php',
    'wishlist.php',
    'login.php',
    'register.php',
    'profile.php',
    'forgot_password.php',
    'google_auth.php',
    'ajax_wishlist.php',
    'ajax_chat.php',
    'ai_chat_widget.php',
    'admin_products.php',
    'admin_dashboard.php',
    'admin_dormant_products.php',
    'admin_invoices.php',
    'admin_edit_product.php',
    'admin_nav.php',
    'api_barcode.php',
    'ai_helpers.php',
    'ajax_ai_description.php',
    'admin_suppliers.php',
    'web_push_helper.php',
    'manifest.json',
];
foreach ($rootPhpFiles as $rootFile) {
    $srcPath = $sourceDir . '/' . $rootFile;
    $dstPath = $targetRoot . '/' . $rootFile;
    if (file_exists($srcPath)) {
        if (copy($srcPath, $dstPath)) {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($dstPath, true);
            }
            $copied[] = $rootFile;
        } else {
            $errors[] = 'Failed to copy ' . $rootFile;
        }
    }
}
if (file_exists($apiSyncDst) && function_exists('opcache_invalidate')) {
    @opcache_invalidate($apiSyncDst, true);
}

$imgCategoriesSrc = $sourceDir . '/images/categories';
$imgCategoriesDst = $targetRoot . '/images/categories';
if (is_dir($imgCategoriesSrc)) {
    copyFolder($imgCategoriesSrc, $imgCategoriesDst, $copied, $errors);
}

// Copy updated top-level storefront images (special_offer.jpg, gallery_*.jpg, etc.)
$imgRootSrc = $sourceDir . '/images';
$imgRootDst = $targetRoot . '/images';
if (is_dir($imgRootSrc)) {
    if (!is_dir($imgRootDst)) {
        mkdir($imgRootDst, 0755, true);
    }
    foreach (glob($imgRootSrc . '/*.{jpg,jpeg,png,webp}', GLOB_BRACE) as $imgFile) {
        $baseImg = basename($imgFile);
        if (copy($imgFile, $imgRootDst . '/' . $baseImg)) {
            $copied[] = 'images/' . $baseImg;
        } else {
            $errors[] = 'Failed to copy images/' . $baseImg;
        }
    }
}

// Security cleanup: remove any exposed backup/temp files in public_html root
$deletedSecurityFiles = [];
foreach (array_merge(
    glob($targetRoot . '/*.bak*') ?: [],
    glob($targetRoot . '/scan_tg_tmp.php') ?: [],
    glob($targetRoot . '/fix_tg_tmp.php') ?: []
) as $bakFile) {
    if (is_file($bakFile) && @unlink($bakFile)) {
        $deletedSecurityFiles[] = basename($bakFile);
    }
}

// Domain canonicalization: 301 redirect syrianhouse.almagd555.com -> syrianhouse.weptron.com
$htaccessPath = $targetRoot . '/.htaccess';
$redirectMarker = '# SH_REDIRECT_ALMAGD_TO_WEPTRON';
$redirectUpdated = false;
$redirectBlock = <<<'HT'
# SH_REDIRECT_ALMAGD_TO_WEPTRON
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteCond %{HTTP_HOST} ^(www\.)?syrianhouse\.almagd555\.com$ [NC]
RewriteCond %{REQUEST_URI} !^/git_pos/ [NC]
RewriteRule ^(.*)$ https://syrianhouse.weptron.com/$1 [R=301,L,NE]
</IfModule>
# END SH_REDIRECT_ALMAGD_TO_WEPTRON

HT;
$existingHt = file_exists($htaccessPath) ? file_get_contents($htaccessPath) : '';
if (strpos($existingHt, $redirectMarker) === false) {
    if (file_put_contents($htaccessPath, $redirectBlock . $existingHt) !== false) {
        $redirectUpdated = true;
    } else {
        $errors[] = 'Failed to update .htaccess for 301 redirect';
    }
}

// Upgrade server-side checkout.php to real road driving distance (OSRM, fallback Haversine x 1.38)
$checkoutPath = $targetRoot . '/checkout.php';
$checkoutRoadPatched = 'skipped';
if (file_exists($checkoutPath)) {
    $chkSrc = file_get_contents($checkoutPath);
    if ($chkSrc !== false && strpos($chkSrc, 'router.project-osrm.org') === false) {
        $oldHaversine = '$dist_calc = round($earthRadius * $c, 1);';
        $newRoadBlock = <<<'PHP'
$straight_km = $earthRadius * $c;
        $dist_calc = round($straight_km * 1.38, 1); // عامل طرق القاهرة الاحتياطي
        if (function_exists('curl_init')) {
            $osrm_url = "https://router.project-osrm.org/route/v1/driving/{$store_lng},{$store_lat};" . (float)$delivery_lng . "," . (float)$delivery_lat . "?overview=false";
            $och = curl_init($osrm_url);
            curl_setopt_array($och, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => true]);
            $oresp = curl_exec($och);
            $ocode = curl_getinfo($och, CURLINFO_HTTP_CODE);
            curl_close($och);
            if ($ocode === 200 && $oresp) {
                $odata = json_decode($oresp, true);
                $ometers = (float)($odata['routes'][0]['distance'] ?? 0);
                if ($ometers > 0) {
                    $dist_calc = round($ometers / 1000.0, 1);
                }
            }
        }
PHP;
        if (strpos($chkSrc, $oldHaversine) !== false) {
            $chkSrc = str_replace($oldHaversine, $newRoadBlock, $chkSrc);
            $chkSrc = str_replace('$dist_calc <= 75.0', '$dist_calc <= 90.0', $chkSrc);
            $chkSrc = str_replace('dist <= 75.0', 'dist <= 90.0', $chkSrc);
            if (file_put_contents($checkoutPath, $chkSrc) !== false) {
                if (function_exists('opcache_invalidate')) @opcache_invalidate($checkoutPath, true);
                $checkoutRoadPatched = 'patched';
            } else {
                $checkoutRoadPatched = 'write_failed';
            }
        } else {
            $checkoutRoadPatched = 'marker_not_found';
        }
    } else {
        $checkoutRoadPatched = 'already_patched';
    }
    $chkSrc = file_get_contents($checkoutPath);
    if ($chkSrc !== false && strpos($chkSrc, 'SH_FIXED_OBOUR_250') === false) {
        $anchor = 'if ($is_km_eligible) {';
        $fixedRule = "// SH_FIXED_OBOUR_250\n    if (mb_strpos(\$gov_name, 'مدينة العبور') !== false) { \$is_km_eligible = false; \$shipping_type = 'flat'; \$shipping_cost = (float)\$gov_data['cost']; }\n    if (\$is_km_eligible) {";
        if (strpos($chkSrc, $anchor) !== false) {
            $chkSrc = str_replace($anchor, $fixedRule, $chkSrc);
            if (file_put_contents($checkoutPath, $chkSrc) !== false) {
                if (function_exists('opcache_invalidate')) @opcache_invalidate($checkoutPath, true);
                $checkoutRoadPatched .= '+obour_fixed_250';
            }
        }
    }
    $chkSrc = file_get_contents($checkoutPath);
    if ($chkSrc !== false && strpos($chkSrc, 'SH_REQUIRE_GPS_KM') === false) {
        $reqAnchor = '// SH_FIXED_OBOUR_250';
        $reqCode = <<<'PHP'
// SH_REQUIRE_GPS_KM
    $is_obour_fixed = (mb_strpos($gov_name, 'مدينة العبور') !== false);
    if (!$is_obour_fixed && $enable_km && (empty($delivery_lat) || empty($delivery_lng))) {
        die('<div style="direction:rtl;font-family:sans-serif;text-align:center;padding:40px;max-width:480px;margin:60px auto;border:1px solid #f59e0b;border-radius:16px;background:#fffbeb;"><h3 style="color:#92400e;">تحديد الموقع مطلوب</h3><p>يرجى العودة وتحديد موقع التوصيل على الخريطة (GPS) لحساب سعر التوصيل الفعلي بدقة قبل تأكيد الطلب.</p><a href="checkout.php" style="display:inline-block;margin-top:12px;background:#163A2E;color:#fff;padding:10px 24px;border-radius:99px;text-decoration:none;font-weight:bold;">العودة لصفحة الطلب</a></div>');
    }
    // SH_FIXED_OBOUR_250
PHP;
        if (strpos($chkSrc, $reqAnchor) !== false) {
            $chkSrc = str_replace($reqAnchor, $reqCode, $chkSrc);
            if (file_put_contents($checkoutPath, $chkSrc) !== false) {
                if (function_exists('opcache_invalidate')) @opcache_invalidate($checkoutPath, true);
                $checkoutRoadPatched .= '+gps_required';
            }
        }
    }
    $chkSrc = file_get_contents($checkoutPath);
    if ($chkSrc !== false && strpos($chkSrc, 'SH_WEB_PUSH_HOOK') === false) {
        $tgMarker = 'api.telegram.org/bot';
        $tgPos = strpos($chkSrc, $tgMarker);
        if ($tgPos !== false) {
            $hookCode = "\n// SH_WEB_PUSH_HOOK\ntry {\n    if (file_exists(__DIR__ . '/web_push_helper.php')) {\n        require_once __DIR__ . '/web_push_helper.php';\n        shSendWebPushToAll(\$pdo, 'طلب جديد من المتجر #' . (\$order_id ?? ''), ((\$customer_name ?? 'عميل المتجر') . ' — ' . number_format((float)(\$final_total ?? \$total_amount ?? \$total ?? 0), 2) . ' ج.م'), '/pos/', 'sh-order-' . (\$order_id ?? time()));\n    }\n} catch (Throwable \$__wp_e) {}\n// END SH_WEB_PUSH_HOOK\n";
            $lineStart = strrpos(substr($chkSrc, 0, $tgPos), "\n");
            if ($lineStart !== false) {
                $chkSrc = substr($chkSrc, 0, $lineStart) . $hookCode . substr($chkSrc, $lineStart);
                if (file_put_contents($checkoutPath, $chkSrc) !== false) {
                    if (function_exists('opcache_invalidate')) @opcache_invalidate($checkoutPath, true);
                    $checkoutRoadPatched .= '+web_push_hook';
                }
            }
        } else {
            $checkoutRoadPatched .= '+tg_marker_not_found';
        }
    }
}

$pushCaps = [
    'php' => PHP_VERSION,
    'openssl' => extension_loaded('openssl'),
    'curl' => extension_loaded('curl'),
    'aes_gcm' => function_exists('openssl_get_cipher_methods') && in_array('aes-128-gcm', openssl_get_cipher_methods()),
    'ec_derive' => function_exists('openssl_pkey_derive'),
    'ec_p256' => (function() {
        if (!function_exists('openssl_pkey_new')) return false;
        $k = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        return (bool)$k;
    })(),
];

$posSrc = $sourceDir . '/pos';
$posDst = $targetRoot . '/pos';
if (is_dir($posSrc)) {
    copyFolder($posSrc, $posDst, $copied, $errors);
}

echo json_encode([
    'success' => count($errors) === 0,
    'copied_count' => count($copied),
    'copied' => $copied,
    'security_removed' => $deletedSecurityFiles,
    'redirect_updated' => $redirectUpdated,
    'checkout_road_distance' => $checkoutRoadPatched,
    'push_caps' => $pushCaps,
    'errors' => $errors
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
