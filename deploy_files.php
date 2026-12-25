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
    'errors' => $errors
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
