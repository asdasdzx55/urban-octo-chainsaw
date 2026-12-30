<?php
require_once 'config.php';

if (!isAdmin()) {
    header("Location: login.php");
    exit;
}

include 'header.php';
include 'admin_nav.php';

$currency = htmlspecialchars($settings['store_currency'] ?? 'ج.م');

// Helper for safe queries
$safeScalar = function (string $sql, $default = 0) use ($pdo) {
    try { return $pdo->query($sql)->fetchColumn() ?: $default; } catch (Throwable $e) { return $default; }
};
$safeAll = function (string $sql) use ($pdo) {
    try { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; }
};

// 1. KPI Metrics
$total_sales = (float)$safeScalar("SELECT SUM(total_price) FROM orders WHERE status != 'ملغي'", 0);
$today_date = date('Y-m-d');
$today_sales = (float)$safeScalar("SELECT SUM(total_price) FROM orders WHERE status != 'ملغي' AND DATE(created_at) = '$today_date'", 0);
$total_orders = (int)$safeScalar("SELECT COUNT(*) FROM orders", 0);
$active_orders = (int)$safeScalar("SELECT COUNT(*) FROM orders WHERE status IN ('جديد', 'قيد التنفيذ', 'شُحن')", 0);
$new_orders = (int)$safeScalar("SELECT COUNT(*) FROM orders WHERE status = 'جديد'", 0);
$avg_order_value = round((float)$safeScalar("SELECT AVG(total_price) FROM orders WHERE status != 'ملغي'", 0), 1);
$total_products = (int)$safeScalar("SELECT COUNT(*) FROM products", 0);
$products_with_img = (int)$safeScalar("SELECT COUNT(*) FROM products WHERE image_url IS NOT NULL AND image_url != ''", 0);
$total_visits = (int)$safeScalar("SELECT COUNT(*) FROM visitor_logs", 0);
$today_visits = (int)$safeScalar("SELECT COUNT(*) FROM visitor_logs WHERE DATE(created_at) = '$today_date'", 0);
$unique_visitors = (int)$safeScalar("SELECT COUNT(DISTINCT ip_address) FROM visitor_logs", 0);
$total_users = (int)$safeScalar("SELECT COUNT(*) FROM users WHERE role = 'user'", 0);

// 2. Source Breakdown (storefront vs phone POS vs DreamSoft)
$source_stats = [
    'web' => ['label' => 'المتجر الإلكتروني', 'cnt' => 0, 'total' => 0, 'color' => 'bg-[#CE2C2D]'],
    'phone' => ['label' => 'كاشير الهاتف', 'cnt' => 0, 'total' => 0, 'color' => 'bg-[#FABC2A]'],
    'ds' => ['label' => 'كاشير المحل (دريم سوفت)', 'cnt' => 0, 'total' => 0, 'color' => 'bg-sky-600'],
];
foreach ($safeAll("SELECT source, cashier_name, COUNT(*) as cnt, COALESCE(SUM(total_price),0) as total FROM orders WHERE status != 'ملغي' GROUP BY source, cashier_name") as $row) {
    $src = strtolower(trim((string)($row['source'] ?? '')));
    $cn = trim((string)($row['cashier_name'] ?? ''));
    if ($src === 'pos' || stripos($cn, 'دريم') !== false) {
        $bucket = ($cn === 'كاشير الهاتف' || strpos($cn, 'هاتف') !== false) ? 'phone' : 'ds';
    } elseif ($cn !== '' && $src !== 'web') {
        $bucket = 'phone';
    } else {
        $bucket = 'web';
    }
    $source_stats[$bucket]['cnt'] += (int)$row['cnt'];
    $source_stats[$bucket]['total'] += (float)$row['total'];
}
$max_source_cnt = max(1, max(array_column($source_stats, 'cnt')));

// 3. Status Breakdown
$status_stats = $safeAll("SELECT status, COUNT(*) as cnt, COALESCE(SUM(total_price),0) as total FROM orders GROUP BY status ORDER BY cnt DESC");
$max_status_count = 0;
foreach ($status_stats as $ss) { if ($ss['cnt'] > $max_status_count) $max_status_count = $ss['cnt']; }

// 4. Governorate Breakdown
$gov_stats = $safeAll("SELECT COALESCE(NULLIF(governorate,''),'غير محدد') as governorate, COUNT(*) as cnt, COALESCE(SUM(total_price),0) as total FROM orders WHERE status != 'ملغي' GROUP BY governorate ORDER BY total DESC LIMIT 5");
$max_gov_total = 0;
foreach ($gov_stats as $gs) { if ($gs['total'] > $max_gov_total) $max_gov_total = $gs['total']; }

// 5. Recent Active Orders, Visits, Top Customers
$recent_active = $safeAll("SELECT id, customer_name, customer_phone, governorate, total_price, status, source, created_at FROM orders WHERE status IN ('جديد', 'قيد التنفيذ', 'شُحن') ORDER BY id DESC LIMIT 7");
$recent_visits = $safeAll("SELECT v.page_url, v.device_type, v.ip_address, v.created_at, u.username FROM visitor_logs v LEFT JOIN users u ON v.user_id = u.id ORDER BY v.id DESC LIMIT 8");
$top_customers = $safeAll("SELECT customer_name, customer_phone, COUNT(*) as order_count, SUM(total_price) as total_spent FROM orders WHERE status != 'ملغي' GROUP BY customer_phone ORDER BY total_spent DESC LIMIT 5");

$google_ready = !empty(trim((string)($settings['google_client_id'] ?? '')));
$ai_ready = ($settings['ai_chat_enabled'] ?? '0') === '1' && !empty(trim((string)($settings['gemini_api_key'] ?? '')));
?>

<div class="container mx-auto px-4 md:px-6 py-7 max-w-7xl space-y-6">

    <!-- Executive Header Card -->
    <div class="sh-pine-panel rounded-[26px] p-6 sm:p-7 text-white border border-[#FABC2A]/25 shadow-[0_20px_48px_-22px_rgba(143,29,30,0.45)] flex flex-col lg:flex-row lg:items-center justify-between gap-5">
        <div class="space-y-2.5">
            <div class="flex flex-wrap items-center gap-2 text-[11px] font-bold">
                <span class="bg-[#FABC2A] text-[#8F1D1E] px-3 py-1 rounded-full">اليوم: <?php echo date('Y-m-d'); ?></span>
                <span class="bg-white/10 text-[#FFE8E3] px-3 py-1 rounded-full">التوصيل: القاهرة • الجيزة • العبور • العاشر • كاش</span>
                <span class="<?php echo $ai_ready ? 'bg-emerald-500/20 text-emerald-200 border border-emerald-400/30' : 'bg-white/10 text-gray-300'; ?> px-3 py-1 rounded-full">
                    مساعد المتجر AI: <?php echo $ai_ready ? 'شغال' : 'متوقف'; ?>
                </span>
                <span class="<?php echo $google_ready ? 'bg-emerald-500/20 text-emerald-200 border border-emerald-400/30' : 'bg-[#FABC2A]/20 text-[#FFF0B3] border border-[#FABC2A]/30'; ?> px-3 py-1 rounded-full">
                    دخول جوجل: <?php echo $google_ready ? 'مفعّل' : 'بانتظار Client ID'; ?>
                </span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold leading-tight">مركز متابعة المبيعات والطلبات</h1>
            <p class="text-xs sm:text-sm text-[#FFE8E3] max-w-2xl">
                ملخص فوري لحركة المتجر الإلكتروني والكاشير، الطلبات الجارية، وحالة المنتجات والتصفح.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
            <a href="admin_orders.php" class="bg-white text-[#8F1D1E] hover:bg-[#FABC2A] font-bold px-5 py-3 rounded-full text-xs transition inline-flex items-center gap-2 shadow">
                <i class="fa-solid fa-receipt"></i> طلبات العملاء
                <?php if ($new_orders > 0): ?>
                    <span class="bg-[#A61C1E] text-white text-[10px] px-2 py-0.5 rounded-full"><?php echo $new_orders; ?> جديد</span>
                <?php endif; ?>
            </a>
            <a href="/pos/" target="_blank" class="bg-emerald-600 hover:bg-emerald-500 text-white font-bold px-5 py-3 rounded-full text-xs transition inline-flex items-center gap-2 shadow">
                <i class="fa-solid fa-cash-register text-[#FFF0B3]"></i> فتح الكاشير
            </a>
            <a href="api_sync.php?action=ping" target="_blank" class="bg-white/10 hover:bg-white/20 text-white font-semibold px-4 py-3 rounded-full text-xs transition inline-flex items-center gap-1.5 border border-white/15">
                <i class="fa-solid fa-satellite-dish text-emerald-300"></i> فحص المزامنة
            </a>
        </div>
    </div>

    <!-- Primary KPI Cards (4) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5 sm:gap-4">
        <div class="bg-white p-5 rounded-[22px] border border-[#CE2C2D]/10 shadow-sm flex items-start justify-between gap-2">
            <div>
                <span class="text-[11px] text-[#6E5B59] font-semibold block mb-1">إجمالي المبيعات</span>
                <span class="text-xl sm:text-2xl font-extrabold text-[#8F1D1E] block leading-tight"><?php echo number_format($total_sales); ?> <small class="text-xs font-bold text-[#CE2C2D]"><?php echo $currency; ?></small></span>
                <span class="text-[10px] text-emerald-700 font-bold mt-1.5 inline-block">اليوم: <?php echo number_format($today_sales); ?> <?php echo $currency; ?></span>
            </div>
            <span class="w-11 h-11 shrink-0 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center text-lg"><i class="fa-solid fa-coins"></i></span>
        </div>

        <div class="bg-white p-5 rounded-[22px] border border-[#CE2C2D]/10 shadow-sm flex items-start justify-between gap-2">
            <div>
                <span class="text-[11px] text-[#6E5B59] font-semibold block mb-1">إجمالي الطلبات</span>
                <span class="text-xl sm:text-2xl font-extrabold text-[#8F1D1E] block leading-tight"><?php echo number_format($total_orders); ?></span>
                <span class="text-[10px] text-[#A61C1E] font-bold mt-1.5 inline-block">جارية الآن: <?php echo number_format($active_orders); ?></span>
            </div>
            <span class="w-11 h-11 shrink-0 rounded-2xl bg-[#FFF8EB] text-[#9E6E08] flex items-center justify-center text-lg"><i class="fa-solid fa-bag-shopping"></i></span>
        </div>

        <div class="bg-white p-5 rounded-[22px] border border-[#CE2C2D]/10 shadow-sm flex items-start justify-between gap-2">
            <div>
                <span class="text-[11px] text-[#6E5B59] font-semibold block mb-1">متوسط قيمة السلة</span>
                <span class="text-xl sm:text-2xl font-extrabold text-[#8F1D1E] block leading-tight"><?php echo number_format($avg_order_value); ?> <small class="text-xs font-bold text-[#CE2C2D]"><?php echo $currency; ?></small></span>
                <span class="text-[10px] text-[#6E5B59] font-semibold mt-1.5 inline-block">باستثناء الطلبات الملغاة</span>
            </div>
            <span class="w-11 h-11 shrink-0 rounded-2xl bg-[#CE2C2D]/8 text-[#CE2C2D] flex items-center justify-center text-lg"><i class="fa-solid fa-chart-column"></i></span>
        </div>

        <div class="bg-white p-5 rounded-[22px] border border-[#CE2C2D]/10 shadow-sm flex items-start justify-between gap-2">
            <div>
                <span class="text-[11px] text-[#6E5B59] font-semibold block mb-1">المنتجات بالنظام</span>
                <span class="text-xl sm:text-2xl font-extrabold text-[#8F1D1E] block leading-tight"><?php echo number_format($total_products); ?></span>
                <span class="text-[10px] text-sky-700 font-bold mt-1.5 inline-block">معروضة بصورة: <?php echo number_format($products_with_img); ?></span>
            </div>
            <span class="w-11 h-11 shrink-0 rounded-2xl bg-sky-50 text-sky-700 flex items-center justify-center text-lg"><i class="fa-solid fa-boxes-stacked"></i></span>
        </div>
    </div>

    <!-- Audience Strip (4 compact cards) -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5 sm:gap-4">
        <div class="bg-[#FFF4E0] px-4 py-3.5 rounded-2xl border border-[#CE2C2D]/10 flex items-center justify-between">
            <div>
                <span class="text-[10px] font-bold text-[#4F3B3A] block">زيارات اليوم</span>
                <span class="text-lg font-extrabold text-[#8F1D1E]"><?php echo number_format($today_visits); ?></span>
            </div>
            <i class="fa-solid fa-eye text-[#CE2C2D] text-lg opacity-75"></i>
        </div>
        <div class="bg-[#FFF4E0] px-4 py-3.5 rounded-2xl border border-[#CE2C2D]/10 flex items-center justify-between">
            <div>
                <span class="text-[10px] font-bold text-[#4F3B3A] block">إجمالي التصفح</span>
                <span class="text-lg font-extrabold text-[#8F1D1E]"><?php echo number_format($total_visits); ?></span>
            </div>
            <i class="fa-solid fa-chart-line text-[#CE2C2D] text-lg opacity-75"></i>
        </div>
        <div class="bg-[#FFF4E0] px-4 py-3.5 rounded-2xl border border-[#CE2C2D]/10 flex items-center justify-between">
            <div>
                <span class="text-[10px] font-bold text-[#4F3B3A] block">زوار فريدون</span>
                <span class="text-lg font-extrabold text-[#8F1D1E]"><?php echo number_format($unique_visitors); ?></span>
            </div>
            <i class="fa-solid fa-globe text-[#CE2C2D] text-lg opacity-75"></i>
        </div>
        <div class="bg-[#FFF4E0] px-4 py-3.5 rounded-2xl border border-[#CE2C2D]/10 flex items-center justify-between">
            <div>
                <span class="text-[10px] font-bold text-[#4F3B3A] block">حسابات العملاء</span>
                <span class="text-lg font-extrabold text-[#8F1D1E]"><?php echo number_format($total_users); ?></span>
            </div>
            <i class="fa-solid fa-user-check text-[#CE2C2D] text-lg opacity-75"></i>
        </div>
    </div>

    <!-- Analytics Trio: Source Breakdown / Order Status / Areas -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        <!-- Sources -->
        <div class="bg-white p-6 rounded-[24px] border border-[#CE2C2D]/10 shadow-sm">
            <h3 class="font-bold text-sm text-[#8F1D1E] mb-4 pb-3 border-b border-gray-100 flex items-center gap-2">
                <i class="fa-solid fa-code-branch text-[#FABC2A]"></i> مصادر الطلبات
            </h3>
            <div class="space-y-4">
                <?php foreach ($source_stats as $st):
                    $pct = round(($st['cnt'] / $max_source_cnt) * 100);
                ?>
                    <div class="space-y-1.5">
                        <div class="flex justify-between text-xs font-semibold">
                            <span class="text-[#2A1A1A]"><?php echo $st['label']; ?></span>
                            <span class="text-[#6E5B59]"><?php echo number_format($st['cnt']); ?> طلب • <?php echo number_format($st['total']); ?> <?php echo $currency; ?></span>
                        </div>
                        <div class="w-full h-2.5 bg-[#FBF7F2] rounded-full overflow-hidden">
                            <div class="h-full <?php echo $st['color']; ?> rounded-full transition-all" style="width: <?php echo max($st['cnt'] > 0 ? 4 : 0, $pct); ?>%"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Status -->
        <div class="bg-white p-6 rounded-[24px] border border-[#CE2C2D]/10 shadow-sm">
            <h3 class="font-bold text-sm text-[#8F1D1E] mb-4 pb-3 border-b border-gray-100 flex items-center gap-2">
                <i class="fa-solid fa-bars-progress text-[#FABC2A]"></i> حالات الطلبات
            </h3>
            <?php if (empty($status_stats)): ?>
                <div class="text-center py-8 text-[#6E5B59] text-xs">لا توجد بيانات كافية.</div>
            <?php else: ?>
                <div class="space-y-3.5">
                    <?php foreach ($status_stats as $ss):
                        $pct = $max_status_count > 0 ? round(($ss['cnt'] / $max_status_count) * 100) : 0;
                        $bc = 'bg-[#CE2C2D]';
                        if ($ss['status'] === 'جديد') $bc = 'bg-[#A61C1E]';
                        elseif ($ss['status'] === 'تم التوصيل') $bc = 'bg-emerald-600';
                        elseif ($ss['status'] === 'ملغي') $bc = 'bg-gray-300';
                        elseif ($ss['status'] === 'قيد التنفيذ') $bc = 'bg-[#FABC2A]';
                        elseif ($ss['status'] === 'شُحن') $bc = 'bg-sky-600';
                    ?>
                        <div class="space-y-1">
                            <div class="flex justify-between text-xs font-semibold">
                                <span class="text-[#2A1A1A]"><?php echo htmlspecialchars($ss['status']); ?></span>
                                <span class="text-[#6E5B59]"><?php echo $ss['cnt']; ?> طلب</span>
                            </div>
                            <div class="w-full h-2.5 bg-[#FBF7F2] rounded-full overflow-hidden">
                                <div class="h-full <?php echo $bc; ?> rounded-full" style="width: <?php echo max(3, $pct); ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Governorates -->
        <div class="bg-white p-6 rounded-[24px] border border-[#CE2C2D]/10 shadow-sm">
            <h3 class="font-bold text-sm text-[#8F1D1E] mb-4 pb-3 border-b border-gray-100 flex items-center gap-2">
                <i class="fa-solid fa-map-location-dot text-[#FABC2A]"></i> أعلى المناطق مبيعاً
            </h3>
            <?php if (empty($gov_stats)): ?>
                <div class="text-center py-8 text-[#6E5B59] text-xs">لا توجد بيانات كافية.</div>
            <?php else: ?>
                <div class="space-y-3.5">
                    <?php foreach ($gov_stats as $gs):
                        $pct = $max_gov_total > 0 ? round(($gs['total'] / $max_gov_total) * 100) : 0;
                    ?>
                        <div class="space-y-1">
                            <div class="flex justify-between text-xs font-semibold">
                                <span class="text-[#2A1A1A]"><?php echo htmlspecialchars($gs['governorate']); ?></span>
                                <span class="text-[#6E5B59]"><?php echo number_format($gs['total']); ?> <?php echo $currency; ?></span>
                            </div>
                            <div class="w-full h-2.5 bg-[#FBF7F2] rounded-full overflow-hidden">
                                <div class="h-full bg-gradient-to-l from-[#CE2C2D] to-[#FABC2A] rounded-full" style="width: <?php echo max(3, $pct); ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Active Orders Table -->
    <div class="bg-white border border-[#CE2C2D]/10 shadow-sm rounded-[24px] overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
            <h3 class="font-bold text-base text-[#8F1D1E] flex items-center gap-2">
                <i class="fa-solid fa-clock text-[#FABC2A]"></i> الطلبات الجارية الأخيرة
            </h3>
            <a href="admin_orders.php" class="text-xs font-bold text-[#CE2C2D] hover:text-[#A61C1E]">عرض كل الطلبات <i class="fa-solid fa-arrow-left text-[10px]"></i></a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead class="bg-[#FBF7F2] text-[#6E5B59] font-bold">
                    <tr>
                        <th class="px-5 py-3.5">#</th>
                        <th class="px-5 py-3.5">العميل</th>
                        <th class="px-5 py-3.5">المنطقة</th>
                        <th class="px-5 py-3.5">الإجمالي</th>
                        <th class="px-5 py-3.5 text-center">الحالة</th>
                        <th class="px-5 py-3.5 text-center">التاريخ</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 font-medium">
                    <?php if (empty($recent_active)): ?>
                        <tr><td colspan="6" class="p-8 text-center text-[#6E5B59]">لا توجد طلبات جارية حالياً.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recent_active as $ra):
                            $pill = 'bg-[#FFF8EB] text-[#9E6E08]';
                            if ($ra['status'] === 'جديد') $pill = 'bg-[#FEF2F2] text-[#A61C1E]';
                            elseif ($ra['status'] === 'شُحن') $pill = 'bg-sky-50 text-sky-700';
                        ?>
                            <tr class="hover:bg-[#FBF7F2]/60 transition">
                                <td class="px-5 py-3.5 font-bold text-[#6E5B59]">#<?php echo $ra['id']; ?></td>
                                <td class="px-5 py-3.5 font-bold text-[#8F1D1E]">
                                    <a href="admin_order_details.php?id=<?php echo $ra['id']; ?>" class="hover:text-[#A61C1E]"><?php echo htmlspecialchars($ra['customer_name']); ?></a>
                                </td>
                                <td class="px-5 py-3.5 text-[#4F3B3A]"><?php echo htmlspecialchars($ra['governorate'] ?: '—'); ?></td>
                                <td class="px-5 py-3.5 font-extrabold text-[#CE2C2D]"><?php echo number_format((float)$ra['total_price'], 2); ?> <?php echo $currency; ?></td>
                                <td class="px-5 py-3.5 text-center"><span class="px-3 py-1 rounded-full text-[10px] font-bold <?php echo $pill; ?>"><?php echo htmlspecialchars($ra['status']); ?></span></td>
                                <td class="px-5 py-3.5 text-center text-[#6E5B59]" dir="ltr"><?php echo date('m-d h:i A', strtotime($ra['created_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Live Visits & VIP Customers -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        <div class="lg:col-span-2 bg-white border border-[#CE2C2D]/10 shadow-sm rounded-[24px] overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 flex justify-between items-center">
                <h3 class="font-bold text-sm text-[#8F1D1E] flex items-center gap-2">
                    <i class="fa-solid fa-wave-square text-[#FABC2A]"></i> أحدث الزيارات بالموقع
                </h3>
                <span class="text-[10px] bg-emerald-50 text-emerald-700 border border-emerald-200 px-2.5 py-0.5 rounded-full font-bold">مباشر</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-right text-xs">
                    <thead class="bg-[#FBF7F2] text-[#6E5B59] font-bold">
                        <tr>
                            <th class="px-5 py-3">الزائر</th>
                            <th class="px-5 py-3">الصفحة</th>
                            <th class="px-5 py-3 text-center">الجهاز</th>
                            <th class="px-5 py-3 text-center">الوقت</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if (empty($recent_visits)): ?>
                            <tr><td colspan="4" class="p-8 text-center text-[#6E5B59]">لا توجد زيارات حديثة.</td></tr>
                        <?php else: ?>
                            <?php foreach ($recent_visits as $rv): ?>
                                <tr class="hover:bg-[#FBF7F2]/50">
                                    <td class="px-5 py-3 font-semibold text-[#2A1A1A]"><?php echo !empty($rv['username']) ? htmlspecialchars($rv['username']) : '<span class="text-[#6E5B59]">زائر</span>'; ?></td>
                                    <td class="px-5 py-3 text-[11px] text-[#4F3B3A] max-w-[200px] truncate" dir="ltr"><?php echo htmlspecialchars($rv['page_url']); ?></td>
                                    <td class="px-5 py-3 text-center">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?php echo ($rv['device_type'] ?? '') === 'جوال' ? 'bg-indigo-50 text-indigo-700' : 'bg-gray-100 text-gray-600'; ?>">
                                            <?php echo htmlspecialchars($rv['device_type'] ?? 'جهاز'); ?>
                                        </span>
                                    </td>
                                    <td class="px-5 py-3 text-center text-[11px] text-[#6E5B59]" dir="ltr"><?php echo date('m-d h:i A', strtotime($rv['created_at'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="bg-white border border-[#CE2C2D]/10 shadow-sm rounded-[24px] overflow-hidden flex flex-col">
            <div class="px-6 py-4 border-b border-gray-100">
                <h3 class="font-bold text-sm text-[#8F1D1E] flex items-center gap-2">
                    <i class="fa-solid fa-crown text-[#FABC2A]"></i> كبار العملاء
                </h3>
            </div>
            <div class="divide-y divide-gray-100 p-2 flex-1">
                <?php if (empty($top_customers)): ?>
                    <div class="p-8 text-center text-[#6E5B59] text-xs">لا توجد بيانات كافية بعد.</div>
                <?php else: ?>
                    <?php foreach ($top_customers as $idx => $tc): ?>
                        <div class="p-3 flex items-center justify-between gap-3 hover:bg-[#FBF7F2]/60 rounded-xl transition">
                            <div class="flex items-center gap-3 min-w-0">
                                <span class="w-8 h-8 shrink-0 rounded-full bg-[#CE2C2D] text-[#FDE08B] font-bold text-xs flex items-center justify-center">
                                    <?php echo $idx + 1; ?>
                                </span>
                                <div class="min-w-0">
                                    <div class="font-bold text-xs text-[#8F1D1E] truncate"><?php echo htmlspecialchars($tc['customer_name']); ?></div>
                                    <div class="text-[10px] text-[#6E5B59]" dir="ltr"><?php echo htmlspecialchars($tc['customer_phone']); ?></div>
                                </div>
                            </div>
                            <div class="text-left shrink-0">
                                <div class="font-extrabold text-xs text-[#CE2C2D]"><?php echo number_format((float)$tc['total_spent']); ?> <?php echo $currency; ?></div>
                                <div class="text-[10px] text-[#6E5B59]"><?php echo (int)$tc['order_count']; ?> طلب</div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
