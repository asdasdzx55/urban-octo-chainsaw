<?php
if (!isAdmin()) {
    header("Location: login.php");
    exit;
}
$current_admin_page = basename($_SERVER['PHP_SELF']);
$current_tab = $_GET['tab'] ?? '';

$nav_groups = [
    'التشغيل' => [
        ['href' => 'admin_dashboard.php', 'icon' => 'fa-chart-pie', 'label' => 'الإحصائيات', 'active' => $current_admin_page === 'admin_dashboard.php'],
        ['href' => 'admin_orders.php', 'icon' => 'fa-receipt', 'label' => 'الطلبات', 'active' => in_array($current_admin_page, ['admin_orders.php', 'admin_order_details.php'], true)],
        ['href' => 'admin_invoices.php', 'icon' => 'fa-file-invoice-dollar', 'label' => 'الفواتير', 'active' => $current_admin_page === 'admin_invoices.php'],
        ['href' => 'admin_customers.php', 'icon' => 'fa-users', 'label' => 'العملاء', 'active' => $current_admin_page === 'admin_customers.php'],
        ['href' => 'admin_purchases.php', 'icon' => 'fa-truck-ramp-box', 'label' => 'المشتريات', 'active' => $current_admin_page === 'admin_purchases.php'],
        ['href' => 'admin_suppliers.php', 'icon' => 'fa-handshake', 'label' => 'الموردين', 'active' => $current_admin_page === 'admin_suppliers.php'],
        ['href' => 'admin_delivery.php', 'icon' => 'fa-motorcycle', 'label' => 'الدليفري', 'active' => $current_admin_page === 'admin_delivery.php'],
        ['href' => 'admin_abandoned_carts.php', 'icon' => 'fa-cart-arrow-down', 'label' => 'السلات المتروكة', 'active' => $current_admin_page === 'admin_abandoned_carts.php'],
    ],
    'الكتالوج' => [
        ['href' => 'admin_products.php', 'icon' => 'fa-box-open', 'label' => 'المنتجات', 'active' => in_array($current_admin_page, ['admin_products.php', 'admin_edit_product.php'], true)],
        ['href' => 'admin_dormant_products.php', 'icon' => 'fa-broom', 'label' => 'الراكد', 'active' => $current_admin_page === 'admin_dormant_products.php'],
        ['href' => 'admin_coupons.php', 'icon' => 'fa-tags', 'label' => 'الكوبونات', 'active' => $current_admin_page === 'admin_coupons.php'],
        ['href' => 'admin_settings.php?tab=categories', 'icon' => 'fa-layer-group', 'label' => 'الأقسام', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'categories'],
        ['href' => 'admin_settings.php?tab=theme', 'icon' => 'fa-images', 'label' => 'السلايدر', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'theme'],
    ],
    'الإعدادات' => [
        ['href' => 'admin_settings.php?tab=general', 'icon' => 'fa-store', 'label' => 'الهوية', 'active' => $current_admin_page === 'admin_settings.php' && ($current_tab === '' || $current_tab === 'general')],
        ['href' => 'admin_settings.php?tab=payments', 'icon' => 'fa-wallet', 'label' => 'الدفع', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'payments'],
        ['href' => 'admin_settings.php?tab=shipping', 'icon' => 'fa-truck-fast', 'label' => 'الشحن', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'shipping'],
        ['href' => 'admin_settings.php?tab=colors', 'icon' => 'fa-palette', 'label' => 'الألوان', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'colors'],
        ['href' => 'admin_info.php', 'icon' => 'fa-robot', 'label' => 'الذكاء والسياسات', 'active' => $current_admin_page === 'admin_info.php'],
        ['href' => 'admin_notifications.php', 'icon' => 'fa-bell', 'label' => 'الإشعارات', 'active' => $current_admin_page === 'admin_notifications.php'],
        ['href' => 'admin_backup.php', 'icon' => 'fa-cloud-arrow-down', 'label' => 'النسخ الاحتياطي', 'active' => $current_admin_page === 'admin_backup.php'],
        ['href' => 'admin_settings.php?tab=meta', 'icon' => 'fa-bullhorn', 'label' => 'الإعلانات', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'meta'],
        ['href' => 'admin_settings.php?tab=security', 'icon' => 'fa-shield-halved', 'label' => 'الأمان', 'active' => $current_admin_page === 'admin_settings.php' && $current_tab === 'security'],
    ],
];
?>
<div class="bg-[#231F20] text-white border-b border-white/10">
    <div class="container mx-auto max-w-7xl px-4 md:px-6 py-3 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <span class="w-10 h-10 rounded-xl bg-white p-1 flex items-center justify-center shadow-sm shrink-0">
                <img src="images/logo-icon.png?v=20261230" class="w-full h-full object-contain" alt="المنزل السوري">
            </span>
            <div class="leading-tight">
                <div class="font-bold text-sm text-white">لوحة إدارة <?php echo htmlspecialchars($settings['store_name'] ?? 'المنزل السوري'); ?></div>
                <div class="text-[11px] text-white/65">تحكم كامل بالمبيعات والكتالوج والإعدادات</div>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="/pos/" target="_blank" class="inline-flex items-center gap-1.5 bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-bold px-3.5 py-2 rounded-full transition shadow-sm">
                <i class="fa-solid fa-cash-register text-[11px]"></i> كاشير الويب
            </a>
            <a href="index.php" target="_blank" class="inline-flex items-center gap-1.5 bg-white/10 hover:bg-white/20 text-white text-xs font-semibold px-3.5 py-2 rounded-full transition">
                <i class="fa-solid fa-arrow-up-right-from-square text-[10px]"></i> المتجر
            </a>
            <a href="login.php?action=logout" class="inline-flex items-center gap-1.5 bg-white/10 hover:bg-[#B92B2F] text-white/85 hover:text-white text-xs font-semibold px-3 py-2 rounded-full transition" title="تسجيل الخروج">
                <i class="fa-solid fa-right-from-bracket text-[11px]"></i>
                <span class="hidden sm:inline">خروج</span>
            </a>
        </div>
    </div>
</div>

<div class="bg-white border-b border-[#EAE5DE] shadow-[0_6px_20px_-16px_rgba(35,31,32,0.14)]">
    <div class="container mx-auto max-w-7xl px-4 md:px-6 py-2.5 space-y-2">
        <?php foreach ($nav_groups as $group_label => $items): ?>
            <div class="flex items-center gap-2 overflow-x-auto no-scrollbar py-0.5">
                <span class="shrink-0 text-[10px] font-bold text-[#6E6561] bg-[#F5F2EE] border border-[#EAE5DE] px-2.5 py-1 rounded-full min-w-[58px] text-center">
                    <?php echo $group_label; ?>
                </span>
                <div class="flex items-center gap-1.5 shrink-0">
                    <?php foreach ($items as $item): ?>
                        <a href="<?php echo $item['href']; ?>"
                           class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-[11px] font-semibold transition whitespace-nowrap <?php echo $item['active'] ? 'bg-[#231F20] text-white shadow-sm' : 'text-[#4A4240] hover:bg-[#F5F2EE] hover:text-[#231F20] border border-transparent hover:border-[#E6E0D8]'; ?>">
                            <i class="fa-solid <?php echo $item['icon']; ?> text-[11px] <?php echo $item['active'] ? 'text-[#EFCC7A]' : 'text-[#6E6561]'; ?>"></i>
                            <span><?php echo $item['label']; ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
