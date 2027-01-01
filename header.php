<?php
require_once 'config.php';
$current_page = basename($_SERVER['PHP_SELF']);
$cart_count = isset($_SESSION['cart']) ? array_sum(array_column($_SESSION['cart'], 'qty')) : 0;

// جلب جميع الأقسام الرئيسية والفرعية بشكل هرمي (Tree)
$categories_tree = [];
$main_categories = $pdo->query("SELECT * FROM categories WHERE parent_id IS NULL ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
foreach ($main_categories as $mc) {
    $sub_stmt = $pdo->prepare("SELECT * FROM categories WHERE parent_id = ? ORDER BY name ASC");
    $sub_stmt->execute([$mc['id']]);
    $subs = $sub_stmt->fetchAll(PDO::FETCH_ASSOC);
    $categories_tree[] = [
        'id' => $mc['id'],
        'name' => $mc['name'],
        'image_url' => $mc['image_url'],
        'subs' => $subs
    ];
}

$categories_list = $main_categories;
$all_categories_list = $pdo->query("SELECT c.*, p.name as parent_name FROM categories c LEFT JOIN categories p ON c.parent_id = p.id ORDER BY COALESCE(c.parent_id, c.id) ASC, c.parent_id IS NOT NULL ASC, c.name ASC")->fetchAll(PDO::FETCH_ASSOC);

$announcement_bar = $settings['announcement_bar'] ?? '';

$wishlist_count = 0;
if (isset($_SESSION['user_id'])) {
    $stmt_wish_count = $pdo->prepare("SELECT COUNT(*) FROM wishlist WHERE user_id = ?");
    $stmt_wish_count->execute([$_SESSION['user_id']]);
    $wishlist_count = $stmt_wish_count->fetchColumn();
} else {
    $wishlist_count = isset($_SESSION['wishlist']) ? count($_SESSION['wishlist']) : 0;
}

if (function_exists('trackVisitor')) {
    trackVisitor();
}

// Cache-buster version for updated storefront imagery
if (!defined('SH_ASSET_VER')) {
    define('SH_ASSET_VER', '20261230b');
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <!-- PWA & iOS Configurations -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#231F20">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="المنزل السوري">
    <meta name="application-name" content="المنزل السوري">
    <link rel="icon" type="image/png" href="images/store-icon-96.png?v=20261231">
    <link rel="apple-touch-icon" href="images/store-icon-192.png?v=20261231">

    <title><?php echo htmlspecialchars($settings['store_name'] ?? 'المنزل السوري'); ?><?php echo !empty($settings['store_tagline']) ? ' | ' . htmlspecialchars($settings['store_tagline']) : ' | سوبر ماركت المنزل السوري'; ?></title>

    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Distinctive Arabic Typography: Alexandria (Display) + IBM Plex Sans Arabic (Body) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Alexandria:wght@500;600;700;800&family=IBM+Plex+Sans+Arabic:wght@400;500;600;700&display=swap" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Swiper.js CSS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swiper@11/swiper-bundle.min.css" />

    <!-- Meta Pixel Code -->
    <?php
    $meta_pixel_id = trim($settings['meta_pixel_id'] ?? '');
    $meta_pixel_enabled = ($settings['meta_pixel_enabled'] ?? '1') === '1';
    if ($meta_pixel_enabled && !empty($meta_pixel_id)):
    ?>
    <script>
      !function(f,b,e,v,n,t,s)
      {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
      n.callMethod.apply(n,arguments):n.queue.push(arguments)};
      if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
      n.queue=[];t=b.createElement(e);t.async=!0;
      t.src=v;s=b.getElementsByTagName(e)[0];
      s.parentNode.insertBefore(t,s)}(window, document,'script',
      'https://connect.facebook.net/en_US/fbevents.js');
      fbq('init', '<?php echo htmlspecialchars($meta_pixel_id); ?>');
      fbq('track', 'PageView');
      <?php if (isset($_SESSION['meta_add_to_cart_event'])):
          $added_item = $_SESSION['meta_add_to_cart_event'];
          unset($_SESSION['meta_add_to_cart_event']);
      ?>
      fbq('track', 'AddToCart', {
        content_ids: ['<?php echo $added_item['id']; ?>'],
        content_name: '<?php echo addslashes(htmlspecialchars($added_item['name'])); ?>',
        value: <?php echo (float)($added_item['price'] * $added_item['qty']); ?>,
        currency: 'EGP'
      });
      <?php endif; ?>
    </script>
    <noscript>
      <img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id=<?php echo htmlspecialchars($meta_pixel_id); ?>&ev=PageView&noscript=1"/>
    </noscript>
    <?php endif; ?>

    <?php
    // Calm 60-30-10 Syrian House Palette (Alabaster, Warm Charcoal, Refined Crimson & Muted Gold)
    $theme_primary = '#C99628';
    $theme_secondary = '#231F20';
    $theme_accent = '#B92B2F';
    $theme_header_bg = '#FFFFFF';
    $theme_header_text = '#231F20';
    $theme_body_bg = '#F7F5F2';
    $theme_card_bg = '#FFFFFF';
    $theme_btn_color = '#B92B2F';
    $theme_btn_text = '#FFFFFF';
    ?>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        royal: {
                            dark: '#231F20',
                            charcoal: '#231F20',
                            gold: '#C99628',
                            lightgold: '#EFCC7A',
                            darkgold: '#B92B2F',
                            cream: '#FFFFFF',
                            sand: '#F7F5F2',
                            sumac: '#B92B2F'
                        },
                        sh: {
                            pine: '#231F20',
                            deep: '#231F20',
                            brass: '#C99628',
                            sumac: '#B92B2F',
                            canvas: '#F7F5F2',
                            ink: '#231F20',
                            muted: '#6E6561'
                        }
                    },
                    fontFamily: {
                        sans: ['"IBM Plex Sans Arabic"', 'sans-serif'],
                        serif: ['"Alexandria"', 'sans-serif'],
                        display: ['"Alexandria"', 'sans-serif']
                    }
                }
            }
        }
    </script>
    <style>
        :root {
            --sh-pine: #B92B2F;
            --sh-deep: #231F20;
            --sh-brass: #C99628;
            --sh-sumac: #982025;
            --sh-canvas: #F7F5F2;
            --sh-surface: #FFFFFF;
            --sh-ink: #231F20;
            --sh-muted: #6E6561;
            --primary-color: #C99628;
            --secondary-color: #B92B2F;
            --accent-color: #982025;
            --header-bg: #231F20;
            --header-text: #FFFFFF;
            --body-bg: #F7F5F2;
            --card-bg: #FFFFFF;
            --btn-color: #B92B2F;
            --btn-text: #FFFFFF;
        }

        html, body {
            overflow-x: hidden;
            width: 100%;
            position: relative;
            background-color: var(--sh-canvas);
            scroll-behavior: smooth;
            color: var(--sh-ink);
            font-family: 'IBM Plex Sans Arabic', sans-serif;
        }
        h1, h2, h3, h4, .font-serif, .font-display {
            font-family: 'Alexandria', sans-serif;
        }
        @media (max-width: 1023px) {
            body {
                padding-bottom: 84px;
            }
        }

        /* Modern Sticky Header */
        .sh-header {
            background: rgba(255, 255, 255, 0.94);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            border-bottom: 1px solid #EAE5DE;
        }

        /* Subtle Quiet Charcoal Panel */
        .sh-pine-panel {
            background-color: #231F20;
            background-image: radial-gradient(rgba(239, 204, 122, 0.08) 1px, transparent 1px);
            background-size: 22px 22px;
        }

        /* Product Cards */
        .product-image-container img {
            transition: transform 0.55s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.35s ease;
        }
        .product-image-container .card-primary-img {
            position: relative;
            z-index: 1;
            opacity: 1 !important;
        }
        .product-image-container .card-hover-img {
            position: absolute;
            inset: 0;
            z-index: 2;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.35s ease, transform 0.55s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .product-card:hover .product-image-container img {
            transform: scale(1.045);
        }
        .product-card:hover .product-image-container .card-hover-img,
        .product-image-container:hover .card-hover-img {
            opacity: 1;
        }
        .product-card {
            background: #FFFFFF;
            border: 1px solid rgba(35, 31, 32, 0.05);
            border-radius: 20px;
            box-shadow: 0 4px 18px -12px rgba(35, 31, 32, 0.14);
            transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.28s ease;
        }
        .product-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 28px -16px rgba(35, 31, 32, 0.22);
        }
        /* Smooth auto-cycling product gallery dots */
        .sh-gallery-dots {
            position: absolute;
            bottom: 8px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            align-items: center;
            gap: 4px;
            padding: 3px 6px;
            border-radius: 999px;
            background: rgba(35, 31, 32, 0.45);
            backdrop-filter: blur(6px);
            z-index: 15;
            pointer-events: none;
        }
        .sh-gallery-dot {
            width: 5px;
            height: 5px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.55);
            transition: width 0.25s ease, background-color 0.25s ease;
        }
        .sh-gallery-dot.active {
            width: 13px;
            background: #EFCC7A;
        }
        /* Google Sign-In sleek frame */
        .sh-google-wrap {
            background: #F7F5F2;
            border: 1px solid rgba(35, 31, 32, 0.10);
            border-radius: 20px;
            padding: 12px 14px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        .sh-google-wrap .g_id_signin {
            display: flex;
            justify-content: center;
            max-width: 100%;
            overflow: hidden;
        }
        /* Always show add-to-cart CTA on touch & cleaner layout */
        .add-to-cart-btn {
            transform: none !important;
            opacity: 1 !important;
            position: static !important;
        }

        /* Legacy compatibility helpers mapped to calm Syrian House palette */
        .bg-gold-gradient { background: linear-gradient(135deg, #B92B2F 0%, #982025 100%); color: #FFFFFF; }
        .bg-gold-gradient:hover, .bg-gold-gradient-hover:hover { background: linear-gradient(135deg, #982025 0%, #7F191D 100%); }
        .btn-shine { position: relative; overflow: hidden; }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
        .animate-fade-in { animation: shFadeIn 0.45s ease-out both; }
        @keyframes shFadeIn { from { opacity: 0; } to { opacity: 1; } }

        /* Hide legacy duplicate AI chat widget from footer.php */
        #ai-chat-widget { display: none !important; }

        /* Safety: ensure closed modals NEVER block clicks regardless of Tailwind class order */
        #pwa-ios-modal.hidden,
        #lightbox-modal.hidden,
        #sh-install-guide-modal.hidden,
        #sh-quick-search-modal.hidden {
            display: none !important;
            pointer-events: none !important;
        }

        /* ===== Detached Floating Pill Bottom Navigation Dock (Mobile ONLY) ===== */
        @media (min-width: 1024px) {
            .sh-floating-dock {
                display: none !important;
            }
        }
        @media (max-width: 1023px) {
            .sh-floating-dock {
                position: fixed !important;
                bottom: max(10px, env(safe-area-inset-bottom, 10px)) !important;
                left: 50% !important;
                right: auto !important;
                transform: translateX(-50%) !important;
                width: calc(100% - 36px) !important;
                max-width: 340px !important;
                border-radius: 999px !important;
                background: rgba(35, 31, 32, 0.94) !important;
                backdrop-filter: blur(18px) !important;
                -webkit-backdrop-filter: blur(18px) !important;
                border: 1px solid rgba(255, 255, 255, 0.10) !important;
                box-shadow: 0 14px 32px -10px rgba(35, 31, 32, 0.35) !important;
                padding: 5px 7px !important;
                z-index: 9980 !important;
                display: flex !important;
                justify-content: space-around !important;
                align-items: center !important;
                gap: 2px !important;
            }
        }
        .sh-floating-dock > a,
        .sh-floating-dock > button {
            flex: 1 1 0% !important;
            display: flex !important;
            flex-direction: column !important;
            align-items: center !important;
            justify-content: center !important;
            height: 46px !important;
            min-height: 46px !important;
            margin: 0 !important;
            border: 0 !important;
            background: transparent;
            cursor: pointer !important;
            border-radius: 999px !important;
            padding: 4px !important;
            gap: 3px !important;
            line-height: 1 !important;
            font-family: 'IBM Plex Sans Arabic', sans-serif !important;
            font-size: 13px !important;
            vertical-align: middle !important;
            box-sizing: border-box !important;
            -webkit-appearance: none !important;
            appearance: none !important;
            color: rgba(255, 255, 255, 0.72) !important;
            transition: background-color 0.2s ease, color 0.2s ease, transform 0.2s ease !important;
            transform: none !important;
            text-decoration: none !important;
        }
        .sh-floating-dock > a i,
        .sh-floating-dock > button i {
            display: block !important;
            font-size: 14px !important;
            line-height: 1 !important;
            height: 14px !important;
            margin: 0 !important;
        }
        .sh-floating-dock > a span,
        .sh-floating-dock > button span {
            display: block !important;
            font-size: 9.5px !important;
            font-weight: 600 !important;
            line-height: 1.15 !important;
            margin: 0 !important;
            font-family: 'IBM Plex Sans Arabic', sans-serif !important;
        }
        .sh-floating-dock > a > span.absolute,
        .sh-floating-dock > a .rounded-full {
            top: 2px !important;
            right: calc(50% - 16px) !important;
            min-width: 15px !important;
            height: 15px !important;
            padding: 0 3px !important;
            font-size: 8px !important;
            line-height: 15px !important;
            border: 1.5px solid #231F20 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
        }
        .sh-floating-dock > a.sh-dock-active,
        .sh-floating-dock > a.text-royal-darkgold,
        .sh-floating-dock > button.sh-dock-active {
            background: rgba(255, 255, 255, 0.14) !important;
            color: #FFFFFF !important;
            font-weight: 700 !important;
        }
        .sh-floating-dock > a.sh-dock-active i,
        .sh-floating-dock > a.text-royal-darkgold i,
        .sh-floating-dock > button.sh-dock-active i {
            color: #EFCC7A !important;
        }
        .sh-floating-dock > a.sh-dock-active span,
        .sh-floating-dock > a.text-royal-darkgold span,
        .sh-floating-dock > button.sh-dock-active span {
            color: #FFFFFF !important;
        }
        .sh-floating-dock > a:active,
        .sh-floating-dock > button:active {
            transform: scale(0.95) !important;
        }

        /* Custom Scrollbar */
        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: #F7F5F2; }
        ::-webkit-scrollbar-thumb { background: rgba(35, 31, 32, 0.18); border-radius: 99px; }
        ::-webkit-scrollbar-thumb:hover { background: rgba(35, 31, 32, 0.35); }
    </style>
</head>
<body class="flex flex-col min-h-screen animate-fade-in">

    <!-- ================= شريط الإعلانات العلوي ================= -->
    <?php if(!empty($announcement_bar)): ?>
    <div class="bg-[#231F20] text-[#F2ECE3] text-center py-1.5 px-3 text-[11px] font-medium relative z-50 whitespace-nowrap overflow-x-auto no-scrollbar">
        <?php echo htmlspecialchars($announcement_bar); ?>
    </div>
    <?php endif; ?>

    <!-- ================= شريط التنقل الرئيسي (Header) ================= -->
    <header class="sh-header sticky top-0 z-50 shadow-[0_6px_24px_-16px_rgba(35,31,32,0.22)]">
        <div class="container mx-auto px-4 md:px-6 max-w-7xl py-3 flex justify-between items-center gap-3">

            <!-- الشعار -->
            <a href="index.php" class="flex items-center gap-2 shrink-0">
                <img src="images/logo-icon.png?v=20261230" class="w-10 h-10 object-contain shrink-0" alt="<?php echo htmlspecialchars($settings['store_name'] ?? 'المنزل السوري'); ?>">
                <div class="flex flex-col leading-none">
                    <span class="font-display text-base sm:text-lg text-[#B92B2F] font-extrabold tracking-tight"><?php echo htmlspecialchars($settings['store_name'] ?? 'المنزل السوري'); ?></span>
                    <span class="text-[10px] text-[#6E6561] font-bold tracking-wide mt-0.5">Syrian house</span>
                </div>
            </a>

            <!-- القائمة الرئيسية (كمبيوتر) -->
            <nav class="hidden lg:flex items-center gap-1 text-sm font-semibold text-[#3D3634]">
                <a href="index.php" class="px-3.5 py-2 rounded-full transition <?php echo $current_page=='index.php' ? 'bg-[#231F20] text-white' : 'hover:bg-[#F2EFEA] hover:text-[#231F20]'; ?>">الرئيسية</a>

                <div class="relative group">
                    <button class="px-3.5 py-2 rounded-full transition flex items-center gap-1.5 cursor-pointer <?php echo $current_page=='shop.php' ? 'bg-[#231F20] text-white' : 'hover:bg-[#F2EFEA] hover:text-[#231F20]'; ?>">
                        الأقسام <i class="fa-solid fa-chevron-down text-[9px] transition-transform duration-200 group-hover:rotate-180"></i>
                    </button>
                    <div class="opacity-0 invisible group-hover:opacity-100 group-hover:visible absolute right-0 mt-2 w-72 bg-white border border-[#E6E0D8] shadow-xl rounded-2xl z-50 transition-all duration-200 transform translate-y-2 group-hover:translate-y-0 overflow-hidden">
                        <div class="py-2">
                            <a href="shop.php" class="flex justify-between items-center px-5 py-2.5 text-xs text-[#231F20] hover:bg-[#F7F5F2] font-bold border-b border-gray-100">
                                <span>كل المنتجات والأقسام</span>
                                <i class="fa-solid fa-store text-[#B92B2F]"></i>
                            </a>
                            <div class="max-h-[340px] overflow-y-auto divide-y divide-gray-50">
                                <?php foreach($categories_tree as $cat_item): ?>
                                    <div class="py-2 px-4 hover:bg-[#F7F5F2]/80 transition">
                                        <a href="shop.php?category=<?php echo urlencode($cat_item['name']); ?>" class="font-bold text-xs text-[#231F20] hover:text-[#B92B2F] flex justify-between items-center py-0.5">
                                            <span><?php echo htmlspecialchars($cat_item['name']); ?></span>
                                            <?php if(!empty($cat_item['subs'])): ?>
                                                <span class="text-[10px] text-[#6E6561] bg-[#F2EFEA] px-2 py-0.5 rounded-full"><?php echo count($cat_item['subs']); ?></span>
                                            <?php endif; ?>
                                        </a>
                                        <?php if(!empty($cat_item['subs'])): ?>
                                            <div class="pr-3 mt-1 space-y-1 border-r-2 border-[#E6E0D8]">
                                                <?php foreach($cat_item['subs'] as $sub_item): ?>
                                                    <a href="shop.php?category=<?php echo urlencode($cat_item['name']); ?>&sub_category=<?php echo urlencode($sub_item['name']); ?>" class="block text-[11px] text-[#6E6561] hover:text-[#231F20] py-0.5">
                                                        <?php echo htmlspecialchars($sub_item['name']); ?>
                                                    </a>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <a href="shop.php" class="px-3.5 py-2 rounded-full transition hover:bg-[#F2EFEA] hover:text-[#231F20]">المتجر</a>
                <a href="track.php" class="px-3.5 py-2 rounded-full transition <?php echo $current_page=='track.php' ? 'bg-[#231F20] text-white' : 'hover:bg-[#F2EFEA] hover:text-[#231F20]'; ?>">تتبع الطلب</a>

                <?php if(isAdmin()): ?>
                    <a href="/pos/" target="_blank" class="px-3 py-1.5 rounded-full bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold flex items-center gap-1.5 mr-1">
                        <i class="fa-solid fa-cash-register text-[10px]"></i> الكاشير
                    </a>
                    <a href="admin_orders.php" class="px-3 py-1.5 rounded-full bg-[#F2EFEA] text-[#231F20] hover:bg-[#E6E0D8] text-xs font-bold flex items-center gap-1">
                        <i class="fa-solid fa-crown text-[10px] text-[#C99628]"></i> الإدارة
                    </a>
                <?php endif; ?>
            </nav>

            <!-- البحث والأدوات -->
            <div class="flex items-center gap-2 sm:gap-2.5 flex-1 lg:flex-none justify-end">
                <form method="GET" action="shop.php" class="hidden md:flex relative w-52 xl:w-64">
                    <input type="text" name="search" placeholder="دوّر على منتج..." value="<?php echo isset($_GET['search']) ? htmlspecialchars($_GET['search']) : ''; ?>" class="w-full bg-[#F5F2EE] border border-[#E6E0D8] rounded-full py-2 pr-10 pl-4 text-xs focus:outline-none focus:border-[#231F20] focus:bg-white transition">
                    <button type="submit" class="absolute right-3.5 top-1/2 -translate-y-1/2 text-[#6E6561] hover:text-[#231F20]"><i class="fa-solid fa-magnifying-glass text-xs"></i></button>
                </form>

                <!-- زر تثبيت التطبيق (يعمل فعلياً على أندرويد وآيفون) -->
                <button type="button" data-sh-install-app class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 rounded-full bg-[#F5F2EE] hover:bg-[#231F20] text-[#231F20] hover:text-white text-xs font-bold transition cursor-pointer" title="تثبيت تطبيق المنزل السوري">
                    <i class="fa-solid fa-mobile-screen-button text-xs"></i>
                    <span class="hidden xl:inline">تثبيت التطبيق</span>
                </button>

                <a href="wishlist.php" class="hidden sm:flex relative w-10 h-10 rounded-full bg-[#F5F2EE] hover:bg-[#231F20] text-[#231F20] hover:text-white items-center justify-center transition" title="المفضلة">
                    <i class="fa-regular fa-heart text-sm"></i>
                    <?php if($wishlist_count > 0): ?>
                        <span class="absolute -top-1 -right-1 bg-[#B92B2F] text-white text-[9px] font-bold w-4 h-4 flex items-center justify-center rounded-full border border-white"><?php echo $wishlist_count; ?></span>
                    <?php endif; ?>
                </a>

                <a href="cart.php" class="relative h-10 px-3.5 rounded-full bg-[#B92B2F] hover:bg-[#982025] text-white flex items-center gap-1.5 transition shadow-sm" title="السلة">
                    <i class="fa-solid fa-bag-shopping text-sm"></i>
                    <span class="text-xs font-bold hidden sm:inline">السلة</span>
                    <?php if($cart_count > 0): ?>
                        <span class="bg-white text-[#B92B2F] text-[10px] font-bold min-w-[18px] h-[18px] px-1 flex items-center justify-center rounded-full"><?php echo $cart_count; ?></span>
                    <?php endif; ?>
                </a>

                <a href="<?php echo isset($_SESSION['user_id']) ? 'profile.php' : 'login.php'; ?>" class="hidden sm:flex w-10 h-10 rounded-full bg-[#F5F2EE] hover:bg-[#231F20] text-[#231F20] hover:text-white items-center justify-center transition" title="<?php echo isset($_SESSION['user_id']) ? 'حسابي' : 'تسجيل الدخول'; ?>">
                    <i class="fa-regular fa-user text-sm"></i>
                </a>

                <button id="mobile-menu-btn" type="button" class="lg:hidden w-10 h-10 rounded-full bg-[#F5F2EE] text-[#231F20] flex items-center justify-center text-base hover:bg-[#231F20] hover:text-white transition" aria-label="القائمة">
                    <i class="fa-solid fa-bars-staggered"></i>
                </button>
            </div>
        </div>

        <!-- قائمة الجوال المنسدلة -->
        <div id="mobile-menu" class="hidden lg:hidden bg-white border-t border-[#EAE5DE] absolute w-full shadow-[0_24px_60px_-15px_rgba(35,31,32,0.38)] rounded-b-[28px] z-[99995] max-h-[82vh] overflow-y-auto">
            <div class="flex flex-col p-5 space-y-3 text-right text-[#231F20] font-semibold text-sm">
                <form method="GET" action="shop.php" class="relative w-full mb-1">
                    <input type="text" name="search" placeholder="ابحث عن منتج أو قسم..." value="<?php echo isset($_GET['search']) ? htmlspecialchars($_GET['search']) : ''; ?>" class="w-full bg-[#F7F5F2] border border-[#E6E0D8] rounded-2xl py-3 pr-11 pl-4 text-sm focus:outline-none focus:border-[#231F20] focus:bg-white">
                    <button type="submit" class="absolute right-4 top-1/2 -translate-y-1/2 text-[#6E6561]"><i class="fa-solid fa-magnifying-glass"></i></button>
                </form>

                <!-- زر تثبيت التطبيق داخل قائمة الموبايل -->
                <button type="button" data-sh-install-app class="w-full flex items-center justify-between px-4 py-3 rounded-2xl bg-[#231F20] text-white font-bold text-xs shadow-sm cursor-pointer">
                    <span class="flex items-center gap-2"><i class="fa-solid fa-download text-[#EFCC7A]"></i> تثبيت تطبيق المنزل السوري</span>
                    <span class="bg-white/15 text-white text-[10px] px-2.5 py-0.5 rounded-full">سريع</span>
                </button>

                <a href="index.php" class="px-2 py-2 border-b border-gray-100 flex justify-between items-center"><span>الرئيسية</span><i class="fa-solid fa-chevron-left text-[10px] text-gray-300"></i></a>

                <div class="border-b border-gray-100 pb-2 px-2">
                    <button id="mobile-categories-btn" type="button" class="w-full flex justify-between items-center py-1">
                        <span>الأقسام</span><i class="fa-solid fa-chevron-down text-xs transition-transform" id="mobile-cat-icon"></i>
                    </button>
                    <div id="mobile-categories-menu" class="hidden flex-col pr-3 mt-2 space-y-2 text-xs text-[#6E6561] border-r-2 border-[#DDD7CF] max-h-60 overflow-y-auto">
                        <a href="shop.php" class="py-1 font-bold text-[#231F20]">كل المنتجات</a>
                        <?php foreach($categories_tree as $cat_item): ?>
                            <a href="shop.php?category=<?php echo urlencode($cat_item['name']); ?>" class="block py-1 hover:text-[#231F20]"><?php echo htmlspecialchars($cat_item['name']); ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>

                <a href="shop.php" class="px-2 py-2 border-b border-gray-100 flex justify-between items-center"><span>المتجر الكامل</span><i class="fa-solid fa-chevron-left text-[10px] text-gray-300"></i></a>
                <a href="wishlist.php" class="px-2 py-2 border-b border-gray-100 flex justify-between items-center"><span>المفضلة<?php echo $wishlist_count > 0 ? " ({$wishlist_count})" : ''; ?></span><i class="fa-regular fa-heart text-xs text-[#982025]"></i></a>
                <a href="track.php" class="px-2 py-2 border-b border-gray-100 flex justify-between items-center"><span>تتبع الطلب</span><i class="fa-solid fa-chevron-left text-[10px] text-gray-300"></i></a>

                <?php if(isAdmin()): ?>
                    <div class="flex gap-2 pt-1">
                        <a href="/pos/" target="_blank" class="flex-1 text-center py-2.5 rounded-xl bg-emerald-600 text-white text-xs font-bold">كاشير الويب</a>
                        <a href="admin_orders.php" class="flex-1 text-center py-2.5 rounded-xl bg-[#F2EFEA] text-[#231F20] text-xs font-bold">لوحة الإدارة</a>
                    </div>
                <?php endif; ?>

                <?php if(!isset($_SESSION['user_id'])): ?>
                    <a href="login.php" class="pt-2 text-center text-[#231F20] font-bold flex items-center justify-center gap-2"><i class="fa-regular fa-user"></i> تسجيل الدخول / حساب جديد</a>
                <?php else: ?>
                    <div class="flex justify-between items-center pt-2">
                        <a href="profile.php" class="text-xs font-bold text-[#231F20]"><?php echo htmlspecialchars($_SESSION['username']); ?></a>
                        <a href="login.php?action=logout" class="text-[#982025] text-xs border border-[#982025]/30 px-3 py-1 rounded-full">خروج</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- خلفية ضبابية (Blur Backdrop) خارج الهيدر لتغطية كامل الشاشة بلا قص -->
    <div id="sh-menu-backdrop" class="hidden lg:hidden fixed inset-0 bg-[#231F20]/45 backdrop-blur-md z-[99980]" aria-hidden="true"></div>

    <!-- ================= نافذة البحث السريع (تُفتح من زر البحث في الشريط السفلي) ================= -->
    <div id="sh-quick-search-modal" class="hidden fixed inset-0 bg-[#231F20]/45 backdrop-blur-md z-[100001] items-start justify-center p-4 pt-16" dir="rtl" role="dialog" aria-modal="true" aria-label="البحث عن منتج">
        <div class="bg-white w-full max-w-md rounded-3xl shadow-2xl border border-[#E6E0D8] overflow-hidden">
            <div class="flex items-center justify-between px-5 py-3.5 border-b border-[#EAE5DE] bg-[#F7F5F2]">
                <h4 class="font-bold text-sm text-[#231F20] flex items-center gap-2">
                    <i class="fa-solid fa-magnifying-glass text-[#B92B2F]"></i>
                    ابحث في المنزل السوري
                </h4>
                <button type="button" id="sh-quick-search-close" class="w-8 h-8 rounded-full bg-white border border-[#E6E0D8] text-[#6E6561] hover:text-[#231F20] flex items-center justify-center cursor-pointer" aria-label="إغلاق البحث">
                    <i class="fa-solid fa-xmark text-sm"></i>
                </button>
            </div>
            <div class="p-4 space-y-4">
                <form method="GET" action="shop.php" class="flex items-center gap-2">
                    <div class="relative flex-1">
                        <input id="sh-quick-search-input" type="search" name="search"
                               placeholder="دوّر على مشللة، زيت عفرين، بن الحموي..."
                               value="<?php echo isset($_GET['search']) ? htmlspecialchars($_GET['search']) : ''; ?>"
                               autocomplete="off"
                               class="w-full bg-[#F7F5F2] border border-[#E6E0D8] focus:border-[#231F20] focus:bg-white rounded-full py-3 pr-10 pl-4 text-sm text-[#231F20] outline-none transition">
                        <i class="fa-solid fa-magnifying-glass absolute right-3.5 top-1/2 -translate-y-1/2 text-[#6E6561] text-xs pointer-events-none"></i>
                    </div>
                    <button type="submit" class="shrink-0 h-[44px] px-5 rounded-full bg-[#B92B2F] hover:bg-[#982025] text-white text-xs font-bold shadow-sm transition active:scale-95 cursor-pointer">
                        بحث
                    </button>
                </form>
                <div>
                    <p class="text-[11px] font-bold text-[#6E6561] mb-2">أكثر ما يبحث عنه العملاء:</p>
                    <div class="flex flex-wrap gap-1.5">
                        <?php foreach(['مشللة', 'مسنرة', 'حلوم', 'قشقوان', 'لبنة', 'زيت عفرين', 'بن الحموي', 'زعتر', 'زيتون', 'معلبات'] as $qChip): ?>
                            <a href="shop.php?search=<?php echo urlencode($qChip); ?>" class="px-3 py-1.5 rounded-full bg-[#F5F2EE] hover:bg-[#231F20] hover:text-white border border-[#E6E0D8] text-[#231F20] text-xs font-semibold transition">
                                <?php echo htmlspecialchars($qChip); ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ================= مودال مساعدة التثبيت (للمتصفحات بدون Prompt تلقائي) ================= -->
    <div id="sh-install-guide-modal" class="fixed inset-0 bg-black/55 backdrop-blur-sm z-[100000] hidden items-center justify-center p-4" dir="rtl">
        <div class="bg-white rounded-3xl max-w-sm w-full overflow-hidden shadow-2xl border border-[#E6E0D8]">
            <div class="bg-[#231F20] text-white px-5 py-4 flex justify-between items-center">
                <h4 class="font-bold text-sm flex items-center gap-2"><i class="fa-solid fa-mobile-screen-button text-[#EFCC7A]"></i> تثبيت تطبيق المنزل السوري</h4>
                <button type="button" onclick="document.getElementById('sh-install-guide-modal').classList.add('hidden');document.getElementById('sh-install-guide-modal').classList.remove('flex');" class="text-white/75 hover:text-white"><i class="fa-solid fa-xmark text-lg"></i></button>
            </div>
            <div class="p-5 space-y-3 text-xs leading-relaxed text-[#231F20]" id="sh-install-guide-body"></div>
            <div class="p-4 bg-[#F7F5F2] flex justify-end">
                <button type="button" onclick="document.getElementById('sh-install-guide-modal').classList.add('hidden');document.getElementById('sh-install-guide-modal').classList.remove('flex');" class="bg-[#231F20] text-white font-bold px-6 py-2.5 rounded-full text-xs">تمام</button>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const btn = document.getElementById('mobile-menu-btn');
            const mm = document.getElementById('mobile-menu');
            const bd = document.getElementById('sh-menu-backdrop');
            function setMenuOpen(open) {
                if (!mm) return;
                mm.classList.toggle('hidden', !open);
                if (bd) bd.classList.toggle('hidden', !open);
                document.body.classList.toggle('sh-menu-open', open);
                document.body.style.overflow = open ? 'hidden' : '';
                const hdr = mm.closest('header');
                if (hdr) hdr.style.zIndex = open ? '99990' : '';
            }
            if (btn) btn.addEventListener('click', () => setMenuOpen(mm.classList.contains('hidden')));
            if (bd) bd.addEventListener('click', () => setMenuOpen(false));
        })();
        document.getElementById('mobile-categories-btn').addEventListener('click', function() {
            const menu = document.getElementById('mobile-categories-menu');
            const icon = document.getElementById('mobile-cat-icon');
            menu.classList.toggle('hidden');
            menu.classList.toggle('flex');
            icon.style.transform = menu.classList.contains('hidden') ? 'rotate(0deg)' : 'rotate(180deg)';
        });

        // ===== Real Working PWA Install Handler (Android + iOS + Desktop) =====
        window.__shDeferredPrompt = null;
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            window.__shDeferredPrompt = e;
            document.querySelectorAll('[data-sh-install-app]').forEach(btn => {
                btn.classList.add('sh-install-ready');
            });
        });

        window.triggerSyrianAppInstall = async function(e) {
            if (e) e.preventDefault();
            const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
            const guideModal = document.getElementById('sh-install-guide-modal');
            const guideBody = document.getElementById('sh-install-guide-body');
            const isIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

            if (isStandalone) {
                guideBody.innerHTML = '<p class="text-center font-bold text-[#B92B2F] text-sm py-2">التطبيق متثبت عندك بالفعل على الجهاز!</p>';
                guideModal.classList.remove('hidden');
                guideModal.classList.add('flex');
                return;
            }

            if (window.__shDeferredPrompt) {
                window.__shDeferredPrompt.prompt();
                await window.__shDeferredPrompt.userChoice;
                window.__shDeferredPrompt = null;
                return;
            }

            if (isIOS) {
                const iosModal = document.getElementById('pwa-ios-modal');
                if (iosModal) {
                    iosModal.classList.remove('hidden');
                    return;
                }
            }

            guideBody.innerHTML = isIOS
                ? '<p class="font-bold text-[#B92B2F] mb-2">لتثبيت التطبيق على الآيفون:</p><p>1. افتح الموقع من متصفح <strong>Safari</strong>.</p><p>2. اضغط على زر المشاركة <strong>(Share)</strong> أسفل الشاشة.</p><p>3. اختر <strong>إضافة إلى الشاشة الرئيسية</strong> (Add to Home Screen) ثم اضغط إضافة.</p>'
                : '<p class="font-bold text-[#B92B2F] mb-2">لتثبيت التطبيق على جهازك:</p><p>1. اضغط على أيقونة القائمة <strong>(⋮)</strong> أعلى المتصفح.</p><p>2. اختر <strong>تثبيت التطبيق</strong> أو <strong>إضافة إلى الشاشة الرئيسية</strong>.</p><p class="text-[#6E6561] mt-2">هيظهرلك التطبيق فوراً على شاشة هاتفك كأي تطبيق رسمي بدون مساحة تخزين كبيرة.</p>';
            guideModal.classList.remove('hidden');
            guideModal.classList.add('flex');
        };

        document.addEventListener('DOMContentLoaded', () => {
            // Bind new install buttons
            document.querySelectorAll('[data-sh-install-app]').forEach(btn => {
                btn.addEventListener('click', window.triggerSyrianAppInstall);
            });

            // Fix legacy broken footer "تثبيت التطبيق" (<a href="#" download>) button
            document.querySelectorAll('a[download]').forEach(btn => {
                const href = (btn.getAttribute('href') || '').trim();
                const txt = (btn.textContent || '');
                if (href === '#' || href.includes('HUDUE') || href.endsWith('.apk') || txt.includes('تثبيت')) {
                    btn.removeAttribute('download');
                    btn.setAttribute('href', '#');
                    btn.addEventListener('click', window.triggerSyrianAppInstall);
                }
            });

            // Quick Search Modal controller (for mobile bottom dock Search button)
            const qsModal = document.getElementById('sh-quick-search-modal');
            const qsInput = document.getElementById('sh-quick-search-input');
            const qsClose = document.getElementById('sh-quick-search-close');
            const openQuickSearch = () => {
                if (!qsModal) return;
                qsModal.classList.remove('hidden');
                qsModal.classList.add('flex');
                document.body.style.overflow = 'hidden';
                const dockSearch = document.getElementById('sh-dock-search-btn');
                if (dockSearch) dockSearch.classList.add('sh-dock-active');
                setTimeout(() => {
                    if (qsInput) {
                        qsInput.focus();
                        const len = qsInput.value.length;
                        try { qsInput.setSelectionRange(len, len); } catch (e) {}
                    }
                }, 60);
            };
            const closeQuickSearch = () => {
                if (!qsModal) return;
                qsModal.classList.add('hidden');
                qsModal.classList.remove('flex');
                document.body.style.overflow = '';
                const dockSearch = document.getElementById('sh-dock-search-btn');
                if (dockSearch) dockSearch.classList.remove('sh-dock-active');
            };
            window.openSyrianQuickSearch = openQuickSearch;
            if (qsClose) qsClose.addEventListener('click', closeQuickSearch);
            if (qsModal) {
                qsModal.addEventListener('click', (e) => {
                    if (e.target === qsModal) closeQuickSearch();
                });
            }
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && qsModal && !qsModal.classList.contains('hidden')) {
                    closeQuickSearch();
                }
            });

            // Upgrade legacy attached mobile bottom navigation bar into Detached Floating Pill Dock
            // Replace the duplicate bottom Cart button with a thumb-friendly Search button (top header keeps Cart + live badge)
            document.querySelectorAll('div.fixed.bottom-0').forEach(el => {
                const cartLink = el.querySelector('a[href="cart.php"]');
                if (el.querySelector('a[href="index.php"]') && cartLink) {
                    el.classList.add('sh-floating-dock');

                    const searchBtn = document.createElement('button');
                    searchBtn.type = 'button';
                    searchBtn.id = 'sh-dock-search-btn';
                    searchBtn.className = 'flex flex-col items-center gap-1 transition-all duration-200';
                    searchBtn.setAttribute('aria-label', 'بحث عن منتج');
                    searchBtn.innerHTML = '<i class="fa-solid fa-magnifying-glass text-base"></i><span class="text-[9px] font-sans">بحث</span>';
                    searchBtn.addEventListener('click', openQuickSearch);
                    cartLink.replaceWith(searchBtn);

                    // Mark active link cleanly
                    const cur = location.pathname.split('/').pop() || 'index.php';
                    el.querySelectorAll('a').forEach(a => {
                        const target = (a.getAttribute('href') || '').split('?')[0];
                        if (target === cur || (cur === '' && target === 'index.php')) {
                            a.classList.add('sh-dock-active');
                        }
                    });
                }
            });

            // ===== Auto-cycling product gallery (flavors, scents & extra photos) =====
            document.querySelectorAll('.sh-auto-gallery').forEach((box, cardIdx) => {
                let imgs = [];
                try { imgs = JSON.parse(box.getAttribute('data-images') || '[]'); } catch (e) {}
                if (!Array.isArray(imgs)) return;
                imgs = imgs.filter(Boolean);
                if (imgs.length < 2) return;

                const imgA = box.querySelector('img.card-primary-img');
                if (!imgA) return;

                // Ensure smooth crossfade overlay image exists
                let imgB = box.querySelector('img.card-hover-img');
                if (!imgB) {
                    imgB = document.createElement('img');
                    imgB.className = 'card-hover-img w-full h-full object-cover';
                    imgB.alt = imgA.alt || '';
                    imgA.parentElement.appendChild(imgB);
                }
                imgB.style.opacity = '0';

                // Preload extra photos eagerly and track readiness so transitions NEVER flash white
                const readySet = new Set([imgs[0]]);
                const failedSet = new Set();
                imgs.slice(1).forEach(src => {
                    const pre = new Image();
                    pre.onload = () => { readySet.add(src); };
                    pre.onerror = () => { failedSet.add(src); };
                    pre.src = src;
                });

                const dotsWrap = box.querySelector('.sh-gallery-dots');
                const dots = dotsWrap ? Array.from(dotsWrap.querySelectorAll('.sh-gallery-dot')) : [];

                let idx = 0;
                let showingB = false;
                let paused = false;

                box.addEventListener('mouseenter', () => { paused = true; });
                box.addEventListener('mouseleave', () => { paused = false; });
                box.addEventListener('touchstart', () => { paused = true; }, { passive: true });
                box.addEventListener('touchend', () => { setTimeout(() => { paused = false; }, 2000); }, { passive: true });

                const startDelay = 900 + ((cardIdx % 5) * 400);
                setTimeout(() => {
                    setInterval(() => {
                        if (paused || document.hidden) return;
                        // Find next loaded image (skip any broken/unloaded URL so cards never flash blank)
                        let nextIdx = -1;
                        for (let step = 1; step < imgs.length; step++) {
                            const cand = (idx + step) % imgs.length;
                            if (failedSet.has(imgs[cand])) continue;
                            if (readySet.has(imgs[cand])) { nextIdx = cand; break; }
                        }
                        if (nextIdx === -1) return;

                        idx = nextIdx;
                        const nextSrc = imgs[idx];
                        if (!showingB) {
                            imgB.src = nextSrc;
                            imgB.style.opacity = '1';
                            showingB = true;
                        } else {
                            imgA.src = nextSrc;
                            imgB.style.opacity = '0';
                            showingB = false;
                        }
                        if (dots.length === imgs.length) {
                            dots.forEach((d, di) => d.classList.toggle('active', di === idx));
                        }
                    }, 2500);
                }, startDelay);
            });
            // Real Road Distance (OSRM) + Priority City Override on checkout.php
            // Ensures delivery drivers are never underpaid by straight-line Haversine distance
            window.addEventListener('load', () => {
                // 1. Priority city override so Obour City & 10th of Ramadan match BEFORE Qalyubia / Sharqia
                if (typeof window.matchAndSelectGovernorate === 'function') {
                    const _origMatchGov = window.matchAndSelectGovernorate;
                    window.matchAndSelectGovernorate = function (stateName, fullAddressText, lat, lng) {
                        const hay = String((stateName || '') + ' ' + (fullAddressText || '')).toLowerCase();
                        const select = document.getElementById('gov-select');
                        const priorityRules = [
                            { target: 'مدينة العبور', keys: ['العبور', 'عبور', 'obour', 'el obour', 'al obour'] },
                            { target: 'العاشر من رمضان', keys: ['العاشر من رمضان', 'العاشر', '10th of ramadan', 'tenth of ramadan', 'ramadan city'] },
                            { target: 'الشيخ زايد', keys: ['الشيخ زايد', 'شيخ زايد', 'sheikh zayed', 'zayed'] },
                            { target: '6 أكتوبر', keys: ['6 أكتوبر', '6 اكتوبر', 'السادس من أكتوبر', 'السادس من اكتوبر', '6th of october', 'october city'] },
                        ];
                        if (select) {
                            for (const rule of priorityRules) {
                                if (rule.keys.some(k => hay.includes(k))) {
                                    for (let i = 0; i < select.options.length; i++) {
                                        const opt = select.options[i];
                                        const optName = String((opt.getAttribute('data-name') || '') + ' ' + opt.text).trim();
                                        if (optName.includes(rule.target) && !opt.disabled) {
                                            select.selectedIndex = i;
                                            select.dispatchEvent(new Event('change', { bubbles: true }));
                                            return;
                                        }
                                    }
                                }
                            }
                        }
                        return _origMatchGov(stateName, fullAddressText, lat, lng);
                    };
                }

                // 2. Replace straight-line Haversine with Cairo-adjusted road distance (x1.38) immediately
                //    AND upgrade asynchronously to exact OSRM driving route distance!
                if (typeof window.calculateDistanceKm === 'function') {
                    const _origHaversine = window.calculateDistanceKm;
                    window.__shRoadDistCache = window.__shRoadDistCache || {};
                    window.__shFetchingOsrm = window.__shFetchingOsrm || {};

                    window.calculateDistanceKm = function (lat1, lon1, lat2, lon2) {
                        const key = `${Number(lat2).toFixed(4)},${Number(lon2).toFixed(4)}`;
                        if (typeof window.__shRoadDistCache[key] === 'number') {
                            return window.__shRoadDistCache[key];
                        }
                        const straight = parseFloat(_origHaversine(lat1, lon1, lat2, lon2)) || 0;
                        const estRoad = Math.round(straight * 1.38 * 10) / 10;

                        if (!window.__shFetchingOsrm[key] && !isNaN(lat2) && !isNaN(lon2)) {
                            window.__shFetchingOsrm[key] = true;
                            const url = `https://router.project-osrm.org/route/v1/driving/${lon1},${lat1};${lon2},${lat2}?overview=false`;
                            fetch(url)
                                .then(r => r.ok ? r.json() : null)
                                .then(data => {
                                    const meters = data && data.routes && data.routes[0] ? data.routes[0].distance : 0;
                                    if (meters > 0) {
                                        window.__shRoadDistCache[key] = Math.round((meters / 1000) * 10) / 10;
                                        if (typeof window.recalcShipping === 'function') {
                                            window.recalcShipping();
                                        }
                                        const kmText = document.getElementById('km-distance-text');
                                        if (kmText) {
                                            kmText.innerHTML = `مسافة الطريق الفعلية من متجرنا: <strong>${window.__shRoadDistCache[key]} كم</strong>`;
                                        }
                                    }
                                })
                                .catch(() => {});
                        }
                        return estRoad;
                    };
                }

                // 3. Fixed 250 EGP for مدينة العبور + REQUIRE GPS/Map pin for KM zones (never show bogus 160 EGP flat Cairo fallback!)
                if (typeof window.recalcShipping === 'function') {
                    const _origRecalc = window.recalcShipping;
                    const _applyShippingRules = function () {
                        const sel = document.getElementById('gov-select');
                        const opt = sel && sel.options[sel.selectedIndex];
                        const submitBtn = document.getElementById('submit-order-btn');
                        const shipEl = document.getElementById('shipping-val');
                        const totEl = document.getElementById('total-val');
                        const typeEl = document.getElementById('shipping_type');
                        const badgeEl = document.getElementById('km-distance-badge');
                        const noteEl = document.getElementById('km-distance-note');
                        const latVal = parseFloat((document.getElementById('delivery_lat') || {}).value);
                        const lngVal = parseFloat((document.getElementById('delivery_lng') || {}).value);
                        const hasCoords = !isNaN(latVal) && !isNaN(lngVal) && latVal > 20 && latVal < 35 && lngVal > 24 && lngVal < 38;

                        // Ensure inline required-GPS notice element exists
                        let gpsReqBox = document.getElementById('sh-gps-required-alert');
                        if (!gpsReqBox && submitBtn && submitBtn.parentElement) {
                            gpsReqBox = document.createElement('div');
                            gpsReqBox.id = 'sh-gps-required-alert';
                            gpsReqBox.className = 'hidden my-3 p-3 rounded-xl bg-amber-50 border border-amber-300 text-amber-900 text-xs font-bold text-center leading-relaxed';
                            gpsReqBox.innerHTML = '<i class="fa-solid fa-location-crosshairs ml-1 text-amber-600"></i> يرجى تحديد موقع التوصيل على الخريطة (GPS) أولاً لحساب سعر التوصيل الفعلي بدقة.';
                            submitBtn.parentElement.insertBefore(gpsReqBox, submitBtn);
                        }

                        if (!opt || !opt.value) {
                            if (gpsReqBox) gpsReqBox.classList.add('hidden');
                            return;
                        }
                        const gName = String((opt.getAttribute('data-name') || '') + ' ' + opt.text);
                        const isActive = opt.getAttribute('data-active') === '1';

                        if (!isActive) {
                            if (gpsReqBox) gpsReqBox.classList.add('hidden');
                            return;
                        }

                        // Fixed 250 EGP rule for Obour City
                        if (gName.includes('مدينة العبور')) {
                            const fixedCost = parseFloat(opt.getAttribute('data-cost')) || 250;
                            if (typeEl) typeEl.value = 'flat';
                            if (shipEl) {
                                shipEl.innerText = fixedCost + ' ج.م';
                                shipEl.className = 'font-bold text-royal-darkgold bg-royal-sand px-2 py-0.5 rounded text-[10px]';
                            }
                            if (totEl && typeof baseSubtotal !== 'undefined') {
                                totEl.innerText = (baseSubtotal + fixedCost);
                            }
                            if (badgeEl && noteEl) {
                                noteEl.innerHTML = `سعر توصيل ثابت لمدينة العبور: <strong>${fixedCost} ج.م</strong>`;
                            }
                            if (gpsReqBox) gpsReqBox.classList.add('hidden');
                            if (submitBtn) submitBtn.disabled = false;
                            return;
                        }

                        // All other active zones (القاهرة، الجيزة، 6 أكتوبر، الشيخ زايد، العاشر من رمضان)
                        // REQUIRE valid GPS/map pin so flat 160 EGP is NEVER charged instead of exact road KM!
                        if (!hasCoords) {
                            if (shipEl) {
                                shipEl.innerText = 'حدد موقعك على الخريطة';
                                shipEl.className = 'font-bold text-amber-800 bg-amber-100 px-2 py-0.5 rounded text-[10px]';
                            }
                            if (totEl && typeof baseSubtotal !== 'undefined') {
                                totEl.innerText = baseSubtotal;
                            }
                            if (badgeEl) badgeEl.classList.add('hidden');
                            if (gpsReqBox) gpsReqBox.classList.remove('hidden');
                            if (submitBtn) submitBtn.disabled = true;
                        } else {
                            if (gpsReqBox) gpsReqBox.classList.add('hidden');
                            if (submitBtn) submitBtn.disabled = false;
                        }
                    };

                    window.recalcShipping = function () {
                        _origRecalc();
                        _applyShippingRules();
                    };

                    // Also ensure moving/changing GPS coordinates ALWAYS recalculates immediately
                    const latEl = document.getElementById('delivery_lat');
                    const lngEl = document.getElementById('delivery_lng');
                    const govSel = document.getElementById('gov-select');
                    if (govSel) govSel.addEventListener('change', () => setTimeout(_applyShippingRules, 15));
                    if (latEl) latEl.addEventListener('change', () => window.recalcShipping());
                    if (lngEl) lngEl.addEventListener('change', () => window.recalcShipping());

                    // Extra safety: prevent submitting form without GPS on non-Obour zones
                    const chkForm = document.querySelector('form[action="checkout.php"], form input[name="delivery_lat"]')?.closest('form');
                    if (chkForm) {
                        chkForm.addEventListener('submit', (ev) => {
                            const sel = document.getElementById('gov-select');
                            const opt = sel && sel.options[sel.selectedIndex];
                            const gName = opt ? String((opt.getAttribute('data-name') || '') + ' ' + opt.text) : '';
                            if (gName.includes('مدينة العبور')) return;
                            const lv = parseFloat((document.getElementById('delivery_lat') || {}).value);
                            const nv = parseFloat((document.getElementById('delivery_lng') || {}).value);
                            if (isNaN(lv) || isNaN(nv) || lv <= 20 || nv <= 24) {
                                ev.preventDefault();
                                _applyShippingRules();
                                const gpsBtn = document.querySelector('[onclick*="getGps"], [onclick*="Location"], #gps-btn');
                                if (gpsBtn) gpsBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            }
                        });
                    }
                    setTimeout(_applyShippingRules, 60);
                }
            });
        });
    </script>

    <?php
    if (file_exists(__DIR__ . '/ai_chat_widget.php')) {
        include __DIR__ . '/ai_chat_widget.php';
    }
    ?>
