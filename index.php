<?php
require_once 'config.php';
require_once __DIR__ . '/storefront_helpers.php';

$slides = $pdo->query("SELECT * FROM home_slides ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
$featured_products = $pdo->query("SELECT * FROM products WHERE " . storefrontVisibleProductSql() . " ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);

$featured_categories = [];
try {
    $featured_categories = $pdo->query("
        SELECT c.*, COUNT(p.id) as product_count
        FROM categories c
        LEFT JOIN products p ON p.category = c.name AND " . storefrontVisibleProductSql('p') . "
        WHERE c.parent_id IS NULL
        GROUP BY c.id, c.name, c.image_url
        ORDER BY product_count DESC, c.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

include 'header.php';
$img_v = defined('SH_ASSET_VER') ? SH_ASSET_VER : '20261230';
$currency = htmlspecialchars($settings['store_currency'] ?? 'ج.م');
?>
<style>
    .hero-slider .swiper-pagination-bullet {
        background: rgba(255,255,255,0.55) !important;
        opacity: 1 !important;
        transition: all 0.25s ease;
    }
    .hero-slider .swiper-pagination-bullet-active {
        background: #FFFFFF !important;
        width: 26px !important;
        border-radius: 99px !important;
    }
    .hero-slider .swiper-button-next::after,
    .hero-slider .swiper-button-prev::after {
        font-size: 16px !important;
        font-weight: 800;
    }
    .cat-tile img {
        transition: transform 0.5s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .cat-tile:hover img {
        transform: scale(1.08);
    }
</style>

<!-- ================= 1. الهيرو العصري بنظام Bento ================= -->
<section class="pt-4 sm:pt-6 pb-4">
    <div class="container mx-auto px-4 md:px-6 max-w-7xl">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-stretch">

            <!-- السلايدر الرئيسي (8 أعمدة على الكمبيوتر) -->
            <div class="lg:col-span-8 relative group rounded-[28px] overflow-hidden shadow-[0_20px_50px_-24px_rgba(35,31,32,0.45)] bg-[#231F20]">
                <div class="swiper hero-slider h-[340px] sm:h-[420px] lg:h-[460px]">
                    <div class="swiper-wrapper">
                        <?php if(empty($slides)): ?>
                            <div class="swiper-slide relative flex items-end">
                                <img src="images/hero_cheese_sweets.jpg?v=<?php echo $img_v; ?>" class="absolute inset-0 w-full h-full object-cover" alt="أجبان ومؤونة شامية">
                                <div class="absolute inset-0 bg-gradient-to-t from-[#231F20]/85 via-[#231F20]/35 to-transparent"></div>
                                <div class="relative z-10 p-6 sm:p-10 max-w-xl text-white">
                                    <span class="inline-flex items-center gap-1.5 bg-white/95 text-[#231F20] text-[11px] font-bold px-3 py-1 rounded-full mb-3 shadow-sm">
                                        طازج يومياً في المنزل السوري
                                    </span>
                                    <h1 class="text-2xl sm:text-4xl font-extrabold leading-tight mb-3">
                                        أجبان بلدية ومؤونة شامية على أصولها
                                    </h1>
                                    <p class="text-xs sm:text-sm text-[#EDE9E3] mb-5 leading-relaxed">
                                        شلل وحلوم وقشقوان ومكدوس بالجوز وزيت زيتون بكر ممتاز يوصلك لحد باب بيتك.
                                    </p>
                                    <a href="shop.php" class="inline-flex items-center gap-2 bg-[#B92B2F] hover:bg-[#982025] text-white font-bold text-xs sm:text-sm px-6 py-3 rounded-full transition shadow-lg">
                                        تسوق الآن <i class="fa-solid fa-arrow-left text-xs"></i>
                                    </a>
                                </div>
                            </div>
                        <?php else: ?>
                            <?php foreach($slides as $slide): ?>
                            <div class="swiper-slide relative flex items-end">
                                <img src="<?php echo htmlspecialchars($slide['image_url']); ?>" class="absolute inset-0 w-full h-full object-cover" alt="<?php echo htmlspecialchars($slide['title']); ?>">
                                <div class="absolute inset-0 bg-gradient-to-t from-[#231F20]/85 via-[#231F20]/30 to-transparent"></div>
                                <div class="relative z-10 p-6 sm:p-10 max-w-xl text-white">
                                    <?php if(!empty($slide['subtitle'])): ?>
                                        <span class="inline-flex items-center gap-1.5 bg-white/95 text-[#231F20] text-[11px] font-bold px-3 py-1 rounded-full mb-3 shadow-sm">
                                            <?php echo htmlspecialchars($slide['subtitle']); ?>
                                        </span>
                                    <?php endif; ?>
                                    <h2 class="text-2xl sm:text-4xl font-extrabold leading-tight mb-4 drop-shadow">
                                        <?php echo htmlspecialchars($slide['title']); ?>
                                    </h2>
                                    <a href="<?php echo htmlspecialchars($slide['link_url'] ?: 'shop.php'); ?>" class="inline-flex items-center gap-2 bg-[#B92B2F] hover:bg-[#982025] text-white font-bold text-xs sm:text-sm px-6 py-3 rounded-full transition shadow-lg">
                                        تسوق الآن <i class="fa-solid fa-arrow-left text-xs"></i>
                                    </a>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <div class="swiper-pagination !bottom-4 !text-right !px-6"></div>
                    <div class="swiper-button-next !w-10 !h-10 !rounded-full !bg-white/25 !backdrop-blur-md !text-white hover:!bg-white hover:!text-[#231F20] transition hidden md:flex"></div>
                    <div class="swiper-button-prev !w-10 !h-10 !rounded-full !bg-white/25 !backdrop-blur-md !text-white hover:!bg-white hover:!text-[#231F20] transition hidden md:flex"></div>
                </div>
            </div>

            <!-- عمود جانبي مزدوج (4 أعمدة على الكمبيوتر / كارتان أفقيان على الموبايل) -->
            <div class="lg:col-span-4 grid grid-cols-2 lg:grid-cols-1 gap-3.5 sm:gap-4">
                <!-- كارت سلة الإفطار -->
                <a href="shop.php?category=<?php echo urlencode('أجبان وألبان'); ?>" class="group relative rounded-[24px] overflow-hidden min-h-[165px] lg:min-h-0 flex-1 bg-[#231F20] text-white flex items-end shadow-md">
                    <img src="images/special_offer.jpg?v=<?php echo $img_v; ?>" class="absolute inset-0 w-full h-full object-cover group-hover:scale-105 transition duration-500" alt="سلة الإفطار الشامية">
                    <div class="absolute inset-0 bg-gradient-to-t from-[#231F20]/88 via-[#231F20]/30 to-transparent"></div>
                    <div class="relative z-10 p-4 sm:p-5 w-full">
                        <span class="inline-block bg-white/90 text-[#231F20] text-[10px] font-bold px-2.5 py-0.5 rounded-full mb-1.5">عرض مميز</span>
                        <h3 class="text-sm sm:text-lg font-bold leading-snug">سلة الإفطار الشامية</h3>
                        <span class="inline-flex items-center gap-1 text-[11px] text-white/85 font-semibold mt-1">تصفح الأجبان <i class="fa-solid fa-arrow-left text-[9px]"></i></span>
                    </div>
                </a>

                <!-- كارت الحلويات والمؤونة + زر التطبيق -->
                <div class="sh-pine-panel rounded-[24px] p-4 sm:p-6 text-white flex flex-col justify-between shadow-md border border-white/10 min-h-[165px] lg:min-h-0 flex-1">
                    <div>
                        <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-[#EFCC7A] mb-2">
                            <i class="fa-solid fa-truck-fast"></i> توصيل سريع للبيت
                        </span>
                        <h3 class="text-sm sm:text-xl font-extrabold leading-snug mb-1.5">اطلب أسرع من تطبيق الهاتف</h3>
                        <p class="text-[11px] text-white/75 leading-relaxed hidden sm:block">تصفح الأقسام وتابع طلباتك فوراً بدون تحميل ثقيل على جهازك.</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 pt-3">
                        <button type="button" data-sh-install-app class="inline-flex items-center gap-1.5 bg-white hover:bg-[#F2EFEA] text-[#231F20] font-bold text-xs px-4 py-2.5 rounded-full transition shadow cursor-pointer">
                            <i class="fa-solid fa-download text-[11px]"></i> تثبيت التطبيق
                        </button>
                        <a href="shop.php" class="hidden sm:inline-flex items-center gap-1 bg-white/10 hover:bg-white/20 text-white text-xs font-semibold px-4 py-2.5 rounded-full transition">
                            كل الأصناف
                        </a>
                    </div>
                </div>
            </div>

        </div>
    </div>
</section>

<!-- ================= 2. شريط الثقة والمزايا (خفيف ومنظم) ================= -->
<section class="py-4">
    <div class="container mx-auto px-4 md:px-6 max-w-7xl">
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-3.5">
            <div class="bg-white border border-[#EAE5DE] rounded-2xl px-3.5 py-3 flex items-center gap-3">
                <span class="w-10 h-10 shrink-0 rounded-xl bg-[#F5F2EE] text-[#231F20] flex items-center justify-center"><i class="fa-solid fa-award text-base"></i></span>
                <div class="min-w-0">
                    <h4 class="text-xs font-bold text-[#231F20] truncate">جودة أصلية</h4>
                    <p class="text-[10px] text-[#6E6561] truncate">منتجات شامية مضمونة</p>
                </div>
            </div>
            <div class="bg-white border border-[#EAE5DE] rounded-2xl px-3.5 py-3 flex items-center gap-3">
                <span class="w-10 h-10 shrink-0 rounded-xl bg-[#F5F2EE] text-[#231F20] flex items-center justify-center"><i class="fa-solid fa-tag text-base"></i></span>
                <div class="min-w-0">
                    <h4 class="text-xs font-bold text-[#231F20] truncate">أسعار منافسة</h4>
                    <p class="text-[10px] text-[#6E6561] truncate">عروض يومية وتوفير</p>
                </div>
            </div>
            <div class="bg-white border border-[#EAE5DE] rounded-2xl px-3.5 py-3 flex items-center gap-3">
                <span class="w-10 h-10 shrink-0 rounded-xl bg-[#F5F2EE] text-[#231F20] flex items-center justify-center"><i class="fa-solid fa-motorcycle text-base"></i></span>
                <div class="min-w-0">
                    <h4 class="text-xs font-bold text-[#231F20] truncate">القاهرة • الجيزة • العبور • العاشر</h4>
                    <p class="text-[10px] text-[#6E6561] truncate">توصيل سريع لحد باب البيت</p>
                </div>
            </div>
            <div class="bg-white border border-[#EAE5DE] rounded-2xl px-3.5 py-3 flex items-center gap-3">
                <span class="w-10 h-10 shrink-0 rounded-xl bg-[#F5F2EE] text-[#231F20] flex items-center justify-center"><i class="fa-solid fa-money-bill-wave text-base"></i></span>
                <div class="min-w-0">
                    <h4 class="text-xs font-bold text-[#231F20] truncate">الدفع نقداً عند الاستلام</h4>
                    <p class="text-[10px] text-[#6E6561] truncate">المبلغ تقريبي ويُؤكد عند التجهيز</p>
                </div>
            </div>
        </div>
        <!-- تنبيه واضح عن نطاق التوصيل والدفع والمبلغ التقريبي -->
        <div class="mt-3 bg-[#FBF6EA] border border-[#E6D9B8] rounded-2xl px-4 py-3 flex items-start sm:items-center gap-2.5 text-[11px] sm:text-xs text-[#5C4A24]">
            <i class="fa-solid fa-circle-info text-[#B3831E] mt-0.5 sm:mt-0 shrink-0"></i>
            <p class="leading-relaxed">
                <strong>معلومة مهمة:</strong> التوصيل حالياً داخل <strong>القاهرة والجيزة ومدينة العبور والعاشر من رمضان فقط</strong>، والدفع <strong>نقداً عند الاستلام</strong>. <strong>مبلغ الأوردر المعروض تقريبي</strong> لأن أصناف الوزن قد تزيد أو تنقص قليلاً (ربع/نصف كيلو) وبعض الكميات يتم تحديثها، ويُؤكد المبلغ النهائي معكم عند التجهيز قبل التوصيل.
            </p>
        </div>
    </div>
</section>

<!-- ================= 3. الأقسام المصورة (Interactive Stories Strip) ================= -->
<?php
$cats_to_show = !empty($featured_categories) ? $featured_categories : $categories_list;
if(!empty($cats_to_show)):
?>
<section class="py-8 sm:py-10">
    <div class="container mx-auto px-4 md:px-6 max-w-7xl">
        <div class="flex items-center justify-between gap-3 mb-5">
            <div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-[#231F20]">تسوق حسب القسم</h2>
                <p class="text-xs text-[#6E6561] mt-0.5">اختار القسم وتصفح الأصناف المتوفرة مباشرة</p>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" id="cat-scroll-right" class="hidden sm:flex w-9 h-9 rounded-full bg-white text-[#231F20] hover:bg-[#231F20] hover:text-white border border-[#E6E0D8] items-center justify-center transition cursor-pointer" title="السابق"><i class="fa-solid fa-arrow-right text-xs"></i></button>
                <button type="button" id="cat-scroll-left" class="hidden sm:flex w-9 h-9 rounded-full bg-white text-[#231F20] hover:bg-[#231F20] hover:text-white border border-[#E6E0D8] items-center justify-center transition cursor-pointer" title="التالي"><i class="fa-solid fa-arrow-left text-xs"></i></button>
                <a href="shop.php" class="text-xs font-bold text-[#231F20] bg-white hover:bg-[#231F20] hover:text-white border border-[#E6E0D8] px-3.5 py-2 rounded-full transition flex items-center gap-1.5">
                    كل الأقسام <i class="fa-solid fa-angle-left text-[10px]"></i>
                </a>
            </div>
        </div>

        <div class="swiper categories-swiper !py-2 !px-0.5">
            <div class="swiper-wrapper items-stretch">
                <?php foreach($cats_to_show as $cat):
                    $cat_raw_img = !empty($cat['image_url']) ? $cat['image_url'] : 'images/categories/pantry.jpg';
                    $cat_img = htmlspecialchars($cat_raw_img . (strpos($cat_raw_img, '?') === false ? '?v=' . $img_v : ''));
                    $count = isset($cat['product_count']) ? (int)$cat['product_count'] : 0;
                ?>
                <div class="swiper-slide !w-auto">
                    <a href="shop.php?category=<?php echo urlencode($cat['name']); ?>" class="cat-tile block w-[106px] sm:w-[132px] bg-white rounded-[22px] p-2 border border-[#EAE5DE] hover:border-[#231F20]/25 hover:shadow-md transition-all text-center">
                        <div class="w-full aspect-square rounded-[16px] overflow-hidden bg-[#F7F5F2] relative">
                            <img src="<?php echo $cat_img; ?>" class="w-full h-full object-cover" alt="<?php echo htmlspecialchars($cat['name']); ?>" loading="lazy">
                            <?php if($count > 0): ?>
                                <span class="absolute top-1.5 left-1.5 bg-[#231F20]/85 backdrop-blur-sm text-white text-[9px] font-bold px-1.5 py-0.5 rounded-full"><?php echo $count; ?></span>
                            <?php endif; ?>
                        </div>
                        <h4 class="text-[11px] sm:text-xs font-bold text-[#231F20] mt-2 mb-0.5 line-clamp-1 px-0.5">
                            <?php echo htmlspecialchars($cat['name']); ?>
                        </h4>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</section>
<script>
document.addEventListener('DOMContentLoaded', function() {
    if (typeof Swiper !== 'undefined') {
        new Swiper('.categories-swiper', {
            slidesPerView: 'auto',
            spaceBetween: 12,
            freeMode: { enabled: true, sticky: false },
            autoplay: { delay: 3200, disableOnInteraction: false, pauseOnMouseEnter: true },
            navigation: { nextEl: '#cat-scroll-left', prevEl: '#cat-scroll-right' },
            breakpoints: { 640: { spaceBetween: 16 } }
        });
    }
});
</script>
<?php endif; ?>

<!-- ================= 4. أحدث المنتجات المتوفرة (شبكة 2 بالموبايل / 4 بالكمبيوتر) ================= -->
<section class="py-8 sm:py-12">
    <div class="container mx-auto px-4 md:px-6 max-w-7xl">
        <div class="flex items-end justify-between gap-3 mb-6">
            <div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-[#231F20]">تشكيلة المنتجات المميزة</h2>
                <p class="text-xs text-[#6E6561] mt-0.5">أسعار محدثة مباشرة من المتجر — اضغط وأضف لسلتك فوراً</p>
            </div>
            <a href="shop.php" class="text-xs font-bold text-[#231F20] hover:text-[#B92B2F] flex items-center gap-1.5 shrink-0">
                عرض الكل <i class="fa-solid fa-arrow-left text-[10px]"></i>
            </a>
        </div>

        <?php if(!empty($featured_products)): ?>
            <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3 sm:gap-5">
                <?php
                $home_variant_map = getProductVariantSummaryMap($pdo, array_column($featured_products, 'id'));
                foreach ($featured_products as &$fp_ref) {
                    $fp_ref['image_url'] = resolveProductDisplayImage($pdo, $fp_ref);
                }
                unset($fp_ref);
                $home_images_map = getProductAllImagesMap($pdo, $featured_products);
                ?>
                <?php foreach($featured_products as $p):
                    $p_var_info = $home_variant_map[(int)$p['id']] ?? null;
                    $has_discount = ($p['old_price'] && $p['old_price'] > $p['price']);
                    $discount = $has_discount ? round((($p['old_price'] - $p['price']) / $p['old_price']) * 100) : 0;
                    $all_imgs = $home_images_map[(int)$p['id']] ?? [];
                    if (empty($all_imgs) && !empty($p['image_url'])) $all_imgs = [$p['image_url']];
                    $first_img = $all_imgs[0] ?? 'placeholder.php?w=600&h=600';
                    $second_img = $all_imgs[1] ?? '';
                ?>
                    <article class="product-card flex flex-col p-2.5 sm:p-3 overflow-hidden">
                        <div class="product-image-container sh-auto-gallery aspect-square bg-[#F7F5F2] rounded-[16px] overflow-hidden relative" data-images='<?php echo htmlspecialchars(json_encode(array_values($all_imgs), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES); ?>'>
                            <?php if($has_discount): ?>
                                <span class="absolute top-2 right-2 bg-[#B92B2F] text-white text-[10px] font-bold py-0.5 px-2.5 rounded-full z-10 shadow-sm pointer-events-none">-<?php echo $discount; ?>%</span>
                            <?php elseif(!empty($p_var_info)): ?>
                                <span class="absolute top-2 right-2 bg-[#231F20]/85 backdrop-blur-sm text-white text-[10px] font-bold py-0.5 px-2.5 rounded-full z-10 shadow-sm pointer-events-none"><?php echo htmlspecialchars(getVariantCountBadgeLabel($p_var_info)); ?></span>
                            <?php endif; ?>

                            <button type="button" onclick="toggleWishlist(event, <?php echo $p['id']; ?>)" class="absolute top-2 left-2 w-8 h-8 rounded-full bg-white/90 backdrop-blur flex items-center justify-center shadow-sm z-20 hover:scale-105 transition" aria-label="أضف للمفضلة">
                                <i class="<?php echo in_wishlist($p['id']) ? 'fa-solid text-[#982025]' : 'fa-regular text-[#6E6561]'; ?> fa-heart text-xs"></i>
                            </button>

                            <a href="product.php?id=<?php echo $p['id']; ?>" class="block relative w-full h-full">
                                <img src="<?php echo htmlspecialchars($first_img); ?>" class="card-primary-img w-full h-full object-cover" alt="<?php echo htmlspecialchars($p['name']); ?>" loading="lazy">
                                <?php if($second_img !== ''): ?>
                                    <img src="<?php echo htmlspecialchars($second_img); ?>" class="card-hover-img w-full h-full object-cover" alt="<?php echo htmlspecialchars($p['name']); ?>" loading="lazy" onerror="this.style.display='none'">
                                <?php endif; ?>
                            </a>

                            <?php if(count($all_imgs) > 1): ?>
                                <div class="sh-gallery-dots">
                                    <?php foreach($all_imgs as $di => $_unused): ?>
                                        <span class="sh-gallery-dot <?php echo $di === 0 ? 'active' : ''; ?>"></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="pt-3 flex-1 flex flex-col justify-between">
                            <div>
                                <span class="text-[10px] font-semibold text-[#6E6561] block mb-0.5 truncate"><?php echo htmlspecialchars($p['category']); ?></span>
                                <a href="product.php?id=<?php echo $p['id']; ?>" class="block text-xs sm:text-sm font-bold text-[#231F20] hover:text-[#B92B2F] leading-snug line-clamp-2 min-h-[2.4em]">
                                    <?php echo htmlspecialchars($p['name']); ?>
                                </a>
                            </div>

                            <div class="mt-2.5 space-y-2">
                                <div class="flex items-baseline gap-1.5 flex-wrap">
                                    <span class="text-sm sm:text-base font-extrabold text-[#B92B2F]">
                                        <?php echo htmlspecialchars($p['price']); ?> <small class="text-[10px] font-bold"><?php echo $currency; ?></small>
                                    </span>
                                    <?php if(!empty($p['is_weight_based'])): ?>
                                        <span class="text-[10px] text-[#6E6561]">/ كيلو</span>
                                    <?php endif; ?>
                                    <?php if($has_discount): ?>
                                        <span class="text-[10px] text-gray-400 line-through"><?php echo htmlspecialchars($p['old_price']); ?></span>
                                    <?php endif; ?>
                                </div>

                                <div class="add-to-cart-btn">
                                    <?php if(!empty($p['is_weight_based'])): ?>
                                        <a href="product.php?id=<?php echo $p['id']; ?>" class="w-full bg-[#F2EFEA] hover:bg-[#231F20] text-[#231F20] hover:text-white text-[11px] sm:text-xs font-bold py-2.5 px-3 rounded-xl transition flex items-center justify-center gap-1.5">
                                            <i class="fa-solid fa-scale-balanced text-[11px]"></i> اختر الوزن
                                        </a>
                                    <?php elseif(!empty($p_var_info)): ?>
                                        <a href="product.php?id=<?php echo $p['id']; ?>" class="w-full bg-[#F2EFEA] hover:bg-[#231F20] text-[#231F20] hover:text-white text-[11px] sm:text-xs font-bold py-2.5 px-3 rounded-xl transition flex items-center justify-center gap-1.5">
                                            <i class="fa-solid fa-layer-group text-[10px]"></i> <?php echo htmlspecialchars(getVariantChooseButtonLabel($p_var_info)); ?>
                                        </a>
                                    <?php else: ?>
                                        <form method="POST" action="">
                                            <input type="hidden" name="return_page" value="index.php">
                                            <input type="hidden" name="product_id" value="<?php echo $p['id']; ?>">
                                            <input type="hidden" name="product_name" value="<?php echo htmlspecialchars($p['name']); ?>">
                                            <input type="hidden" name="product_price" value="<?php echo $p['price']; ?>">
                                            <input type="hidden" name="product_image" value="<?php echo htmlspecialchars($p['image_url']); ?>">
                                            <button type="submit" name="add_to_cart" class="w-full bg-[#231F20] hover:bg-[#B92B2F] text-white text-[11px] sm:text-xs font-bold py-2.5 px-3 rounded-xl transition flex items-center justify-center gap-1.5 active:scale-[0.98] cursor-pointer">
                                                <i class="fa-solid fa-plus text-[10px]"></i> أضف للسلة
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="text-center py-12 px-4 bg-white rounded-3xl border border-dashed border-[#E6E0D8] max-w-xl mx-auto">
                <i class="fa-solid fa-box-open text-3xl text-[#6E6561] mb-3"></i>
                <h4 class="text-base font-bold text-[#231F20] mb-1">لا توجد منتجات معروضة حالياً</h4>
                <p class="text-xs text-[#6E6561]">سيتم إضافة منتجات جديدة قريباً.</p>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- ================= 5. بطاقة العرض الخاص ================= -->
<section class="py-8">
    <div class="container mx-auto px-4 md:px-6 max-w-7xl">
        <div class="bg-white rounded-[30px] overflow-hidden border border-[#EAE5DE] shadow-sm grid grid-cols-1 md:grid-cols-12 items-center">
            <div class="md:col-span-5 h-64 md:h-full min-h-[280px] relative">
                <img src="images/special_offer.jpg?v=<?php echo $img_v; ?>" class="absolute inset-0 w-full h-full object-cover" alt="سلة الإفطار والمؤونة الشامية" loading="lazy">
            </div>
            <div class="md:col-span-7 p-6 sm:p-10 md:p-12 space-y-4">
                <span class="inline-flex items-center gap-1.5 bg-[#F2EFEA] text-[#231F20] text-[11px] font-bold px-3.5 py-1 rounded-full">
                    باقة البيت الشامي
                </span>
                <h3 class="text-2xl sm:text-3xl font-extrabold text-[#231F20] leading-tight">
                    سلة الإفطار والمؤونة الشامية الكاملة
                </h3>
                <p class="text-xs sm:text-sm text-[#4A4240] leading-relaxed max-w-xl">
                    كل اللي بتحتاجه سفرة الفطور الشامي الأصيلة: أجبان بلدية (شلل وحلوم وقشقوان)، مكدوس بالجوز، زيت زيتون بكر ممتاز، وزعتر حلبي فاخر بتوصيل سريع لحد باب بيتك.
                </p>
                <div class="flex flex-wrap gap-3 pt-1">
                    <a href="shop.php" class="bg-[#B92B2F] hover:bg-[#982025] text-white text-xs sm:text-sm font-bold py-3.5 px-7 rounded-full transition shadow-sm inline-flex items-center gap-2">
                        تصفح العروض والمنتجات <i class="fa-solid fa-arrow-left text-xs"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ================= 6. معرض خيرات المنزل السوري ================= -->
<section class="py-10 sm:py-14">
    <div class="container mx-auto px-4 md:px-6 max-w-7xl">
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-2 mb-6">
            <div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-[#231F20]">من خيرات البيت الشامي</h2>
                <p class="text-xs text-[#6E6561] mt-0.5">تشكيلة مختارة من الأجبان، الحلويات، المكدوس، والزيوت الأصيلة</p>
            </div>
            <a href="shop.php" class="text-xs font-bold text-[#231F20] hover:text-[#B92B2F] hover:underline">اكتشف المزيد</a>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4">
            <?php
            $gallery_items = [
                ['img' => 'images/gallery_1.jpg?v=' . $img_v, 'title' => 'أجبان شامية بلدية', 'sub' => 'شلل وحلوم وقشقوان', 'cat' => 'أجبان وألبان'],
                ['img' => 'images/gallery_2.jpg?v=' . $img_v, 'title' => 'معمول وبرازق دمشقية', 'sub' => 'بالفستق والسمسم', 'cat' => 'حلويات شامية'],
                ['img' => 'images/gallery_3.jpg?v=' . $img_v, 'title' => 'مكدوس سوري بلدي', 'sub' => 'بالجوز وزيت الزيتون', 'cat' => 'معلبات'],
                ['img' => 'images/gallery_4.jpg?v=' . $img_v, 'title' => 'عطارة وزعتر حلبي', 'sub' => 'بهارات وسماق ودبس', 'cat' => 'توابل'],
                ['img' => 'images/gallery_5.jpg?v=' . $img_v, 'title' => 'بن وقهوة بالهيل', 'sub' => 'محمص ومطحون طازج', 'cat' => 'مشروبات ساخنة'],
                ['img' => 'images/gallery_6.jpg?v=' . $img_v, 'title' => 'زيتون وزيت إدلب', 'sub' => 'عصرة أولى بكر ممتاز', 'cat' => 'زيتون']
            ];
            foreach($gallery_items as $g):
            ?>
            <a href="shop.php?category=<?php echo urlencode($g['cat']); ?>" class="aspect-square rounded-[22px] overflow-hidden shadow-sm border border-[#EAE5DE] relative group block">
                <img src="<?php echo htmlspecialchars($g['img']); ?>" class="w-full h-full object-cover group-hover:scale-108 transition duration-500" alt="<?php echo htmlspecialchars($g['title']); ?>" loading="lazy">
                <div class="absolute inset-0 bg-gradient-to-t from-[#231F20]/90 via-[#231F20]/25 to-transparent flex flex-col justify-end p-3 text-white">
                    <span class="text-xs font-bold text-white leading-tight"><?php echo htmlspecialchars($g['title']); ?></span>
                    <span class="text-[10px] text-white/75 mt-0.5"><?php echo htmlspecialchars($g['sub']); ?></span>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ================= 7. سياسات الشحن والاسترجاع ================= -->
<?php if(!empty($settings['policy_shipping']) || !empty($settings['policy_return'])): ?>
<section id="policies" class="py-10 sm:py-14">
    <div class="container mx-auto px-4 md:px-6 max-w-6xl">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
            <?php if(!empty($settings['policy_shipping'])): ?>
            <div class="bg-white p-6 sm:p-7 rounded-[24px] border border-[#EAE5DE] shadow-sm">
                <div class="flex items-center gap-3 mb-3">
                    <span class="w-10 h-10 rounded-xl bg-[#F2EFEA] text-[#231F20] flex items-center justify-center"><i class="fa-solid fa-truck-fast text-base"></i></span>
                    <h4 class="font-bold text-base text-[#231F20]">سياسة الشحن والتوصيل</h4>
                </div>
                <p class="text-[#4A4240] text-xs leading-loose whitespace-pre-wrap"><?php echo htmlspecialchars($settings['policy_shipping']); ?></p>
            </div>
            <?php endif; ?>
            <?php if(!empty($settings['policy_return'])): ?>
            <div class="bg-white p-6 sm:p-7 rounded-[24px] border border-[#EAE5DE] shadow-sm">
                <div class="flex items-center gap-3 mb-3">
                    <span class="w-10 h-10 rounded-xl bg-[#F2EFEA] text-[#231F20] flex items-center justify-center"><i class="fa-solid fa-arrow-rotate-left text-base"></i></span>
                    <h4 class="font-bold text-base text-[#231F20]">سياسة الاستبدال والاسترجاع</h4>
                </div>
                <p class="text-[#4A4240] text-xs leading-loose whitespace-pre-wrap"><?php echo htmlspecialchars($settings['policy_return']); ?></p>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    if (typeof Swiper !== 'undefined') {
        new Swiper('.hero-slider', {
            loop: true,
            autoplay: { delay: 5000, disableOnInteraction: false },
            speed: 750,
            pagination: { el: '.hero-slider .swiper-pagination', clickable: true },
            navigation: { nextEl: '.hero-slider .swiper-button-next', prevEl: '.hero-slider .swiper-button-prev' },
        });
    }
});
</script>

<?php include 'footer.php'; ?>
