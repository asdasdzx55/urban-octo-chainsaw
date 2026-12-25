<?php
require_once 'config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php?next=profile.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$success_msg = '';
$error_msg = '';
$is_complete_step = isset($_GET['complete']);
$next_param = trim((string)($_GET['next'] ?? $_POST['next'] ?? ''));
$safe_next = '';
if ($next_param !== '' && preg_match('/^[a-zA-Z0-9_\-]+\.php(\?[a-zA-Z0-9_=&%\-]*)?$/', $next_param)) {
    $safe_next = $next_param;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$u = $stmt->fetch(PDO::FETCH_ASSOC);

// القاهرة والجيزة فقط وفق نطاق التوصيل الحالي
$all_govs = [];
try {
    $all_govs = $pdo->query("SELECT * FROM shipping_zones WHERE is_active = 1 AND (gov_name LIKE '%القاهرة%' OR gov_name LIKE '%الجيزة%' OR gov_name LIKE '%جيزة%') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    if (empty($all_govs)) {
        $all_govs = $pdo->query("SELECT * FROM shipping_zones WHERE is_active = 1 ORDER BY gov_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}

if (isset($_POST['update_profile'])) {
    $full_name = trim((string)($_POST['full_name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $phone_raw = trim((string)($_POST['phone'] ?? ''));
    $street = trim((string)($_POST['street'] ?? ''));
    $building = trim((string)($_POST['building'] ?? ''));
    $floor = trim((string)($_POST['floor'] ?? ''));
    $apartment = trim((string)($_POST['apartment'] ?? ''));
    $landmark = trim((string)($_POST['landmark'] ?? ''));
    $gov_id = !empty($_POST['gov_id']) ? (int)$_POST['gov_id'] : null;

    $phone = preg_replace('/[^\d]/', '', $phone_raw);
    if (strpos($phone, '20') === 0 && strlen($phone) === 12) {
        $phone = '0' . substr($phone, 2);
    }

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_msg = "يرجى إدخال بريد إلكتروني صحيح.";
    } elseif ($phone === '' || strlen($phone) < 10) {
        $error_msg = "يرجى إدخال رقم موبايل صحيح للتواصل وقت التوصيل.";
    } else {
        $pdo->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, street = ?, building = ?, floor = ?, apartment = ?, landmark = ?, gov_id = ? WHERE id = ?")
            ->execute([$full_name, $email, $phone, $street, $building, $floor, $apartment, $landmark, $gov_id, $user_id]);

        $_SESSION['full_name'] = $full_name ?: ($u['username'] ?? '');
        $stmt->execute([$user_id]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($safe_next !== '' && $safe_next !== 'profile.php') {
            header("Location: " . $safe_next);
            exit;
        }
        $success_msg = "تم حفظ بياناتك وعنوان التوصيل بنجاح!";
        $is_complete_step = false;
    }
}

if (isset($_POST['change_password'])) {
    $new_pass = (string)($_POST['new_password'] ?? '');
    $conf_pass = (string)($_POST['confirm_password'] ?? '');
    if (strlen($new_pass) < 6) {
        $error_msg = "كلمة المرور يجب ألا تقل عن 6 أحرف.";
    } elseif ($new_pass !== $conf_pass) {
        $error_msg = "كلمتا المرور غير متطابقتين.";
    } else {
        $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
            ->execute([password_hash($new_pass, PASSWORD_DEFAULT), $user_id]);
        $success_msg = "تم تحديث كلمة المرور بنجاح!";
    }
}

$stmt_orders = $pdo->prepare("SELECT * FROM orders WHERE user_id = ? OR (customer_email = ? AND customer_email != '') ORDER BY id DESC");
$stmt_orders->execute([$user_id, $u['email'] ?? '']);
$user_orders = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);

$is_google_linked = !empty($u['google_sub']);

include 'header.php';
?>

<div class="container mx-auto px-4 md:px-6 py-8 sm:py-12 max-w-6xl">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-7">
        <div class="flex items-center gap-3.5">
            <?php if (!empty($u['avatar_url'])): ?>
                <img src="<?php echo htmlspecialchars($u['avatar_url']); ?>" class="w-14 h-14 rounded-2xl object-cover border-2 border-[#C89B3C]" alt="صورة الحساب">
            <?php else: ?>
                <span class="w-14 h-14 rounded-2xl bg-[#163A2E] text-[#E7CB82] flex items-center justify-center text-2xl font-bold shadow-sm">
                    <i class="fa-solid fa-user"></i>
                </span>
            <?php endif; ?>
            <div>
                <h2 class="text-xl sm:text-2xl font-extrabold text-[#0E271E]">أهلاً <?php echo htmlspecialchars($u['full_name'] ?: $u['username']); ?></h2>
                <div class="flex flex-wrap items-center gap-2 mt-1">
                    <span class="text-xs text-[#5B6B65]"><?php echo htmlspecialchars($u['email'] ?? ''); ?></span>
                    <?php if ($is_google_linked): ?>
                        <span class="inline-flex items-center gap-1 text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 px-2 py-0.5 rounded-full">
                            <i class="fa-brands fa-google text-[9px]"></i> مربوط بجوجل
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <a href="login.php?action=logout" class="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-full bg-[#FFF1EE] hover:bg-[#C24B38] text-[#C24B38] hover:text-white text-xs font-bold border border-[#C24B38]/20 transition self-start sm:self-auto">
            <i class="fa-solid fa-arrow-right-from-bracket"></i> تسجيل الخروج
        </a>
    </div>

    <?php if ($is_complete_step || empty(trim((string)($u['phone'] ?? ''))) || empty(trim((string)($u['street'] ?? '')))): ?>
        <div class="bg-[#FFF8EB] border border-[#C89B3C]/45 text-[#5A4315] p-4 mb-6 rounded-2xl text-xs sm:text-sm font-semibold flex items-start gap-2.5">
            <i class="fa-solid fa-circle-info text-[#C89B3C] mt-0.5 shrink-0"></i>
            <span>باقي خطوة واحدة سريعة: كمّل <strong>رقم الموبايل</strong> و<strong>عنوان التوصيل (القاهرة أو الجيزة فقط)</strong> علشان تطلب بسرعة في كل مرة. (جوجل لا يشارك رقم الهاتف أو العنوان تلقائياً للحفاظ على خصوصيتك).</span>
        </div>
    <?php endif; ?>

    <?php if (!empty($success_msg)): ?>
        <div class="bg-emerald-50 text-emerald-800 p-4 mb-6 rounded-2xl border border-emerald-200 text-xs font-bold text-center">
            <i class="fa-solid fa-check-circle ml-1"></i> <?php echo htmlspecialchars($success_msg); ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($error_msg)): ?>
        <div class="bg-[#FFF1EE] text-[#C24B38] p-4 mb-6 rounded-2xl border border-[#C24B38]/25 text-xs font-bold text-center">
            <i class="fa-solid fa-circle-exclamation ml-1"></i> <?php echo htmlspecialchars($error_msg); ?>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <!-- البيانات والعنوان -->
        <div class="lg:col-span-6 space-y-6">
            <div class="bg-white p-6 sm:p-7 border border-[#163A2E]/10 shadow-sm rounded-[24px]">
                <h3 class="font-bold text-base border-b border-gray-100 pb-3 mb-5 text-[#0E271E] flex items-center gap-2">
                    <i class="fa-solid fa-address-card text-[#C89B3C]"></i> بياناتي وعنوان التوصيل
                </h3>

                <form method="POST" action="profile.php" class="space-y-3.5">
                    <?php if ($safe_next !== ''): ?>
                        <input type="hidden" name="next" value="<?php echo htmlspecialchars($safe_next); ?>">
                    <?php endif; ?>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="text-[11px] text-[#5B6B65] font-bold block mb-1">الاسم الكامل *</label>
                            <input type="text" name="full_name" required value="<?php echo htmlspecialchars($u['full_name'] ?? $u['username']); ?>" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-2xl text-xs">
                        </div>
                        <div>
                            <label class="text-[11px] text-[#5B6B65] font-bold block mb-1">رقم الموبايل (واتساب) *</label>
                            <input type="tel" name="phone" required dir="ltr" value="<?php echo htmlspecialchars($u['phone'] ?? ''); ?>" placeholder="01012345678" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-2xl text-xs text-right">
                        </div>
                    </div>

                    <div>
                        <label class="text-[11px] text-[#5B6B65] font-bold block mb-1">البريد الإلكتروني *</label>
                        <input type="email" name="email" required value="<?php echo htmlspecialchars($u['email'] ?? ''); ?>" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-2xl text-xs">
                    </div>

                    <div class="border-t border-gray-100 pt-4 space-y-3">
                        <div class="flex items-center justify-between">
                            <span class="text-xs text-[#163A2E] font-bold"><i class="fa-solid fa-location-dot text-[#C89B3C] ml-1"></i> العنوان الافتراضي</span>
                            <span class="text-[10px] font-bold bg-[#FFF8EB] text-[#8A6720] px-2.5 py-0.5 rounded-full">القاهرة والجيزة فقط</span>
                        </div>

                        <select name="gov_id" required class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-2xl text-xs text-[#182420]">
                            <option value="">اختر المحافظة *</option>
                            <?php foreach ($all_govs as $gov): ?>
                                <option value="<?php echo $gov['id']; ?>" <?php echo (isset($u['gov_id']) && $u['gov_id'] == $gov['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($gov['gov_name']); ?></option>
                            <?php endforeach; ?>
                        </select>

                        <input type="text" name="street" required value="<?php echo htmlspecialchars($u['street'] ?? ''); ?>" placeholder="اسم الشارع / المنطقة / الميدان *" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-2xl text-xs">

                        <div class="grid grid-cols-3 gap-2.5">
                            <input type="text" name="building" value="<?php echo htmlspecialchars($u['building'] ?? ''); ?>" placeholder="عمارة" class="w-full px-3 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-xl text-xs text-center">
                            <input type="text" name="floor" value="<?php echo htmlspecialchars($u['floor'] ?? ''); ?>" placeholder="دور" class="w-full px-3 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-xl text-xs text-center">
                            <input type="text" name="apartment" value="<?php echo htmlspecialchars($u['apartment'] ?? ''); ?>" placeholder="شقة" class="w-full px-3 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-xl text-xs text-center">
                        </div>

                        <input type="text" name="landmark" value="<?php echo htmlspecialchars($u['landmark'] ?? ''); ?>" placeholder="أقرب علامة مميزة (اختياري)" class="w-full px-3.5 py-3 border border-[#163A2E]/15 bg-[#F4F7F4] outline-none focus:bg-white focus:border-[#163A2E] rounded-2xl text-xs">
                    </div>

                    <button type="submit" name="update_profile" class="w-full bg-[#163A2E] hover:bg-[#0E271E] text-white font-bold py-3.5 rounded-full shadow transition text-xs cursor-pointer">
                        <?php echo ($safe_next !== '' && $safe_next !== 'profile.php') ? 'حفظ ومتابعة الطلب' : 'حفظ البيانات والعنوان'; ?>
                    </button>
                </form>
            </div>

            <!-- تغيير كلمة المرور -->
            <div class="bg-white p-6 border border-[#163A2E]/10 shadow-sm rounded-[24px]">
                <h3 class="font-bold text-sm text-[#0E271E] mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-lock text-[#C89B3C]"></i> تعيين / تغيير كلمة المرور
                </h3>
                <form method="POST" action="profile.php" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <input type="password" name="new_password" required minlength="6" placeholder="كلمة مرور جديدة" class="px-3.5 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] rounded-xl text-xs outline-none focus:border-[#163A2E] focus:bg-white">
                    <input type="password" name="confirm_password" required minlength="6" placeholder="تأكيد كلمة المرور" class="px-3.5 py-2.5 border border-[#163A2E]/15 bg-[#F4F7F4] rounded-xl text-xs outline-none focus:border-[#163A2E] focus:bg-white">
                    <button type="submit" name="change_password" class="sm:col-span-2 bg-[#F4F7F4] hover:bg-[#163A2E] text-[#163A2E] hover:text-white font-bold py-2.5 rounded-full text-xs transition cursor-pointer">
                        تحديث كلمة المرور
                    </button>
                </form>
            </div>
        </div>

        <!-- سجل الطلبات -->
        <div class="lg:col-span-6">
            <div class="bg-white p-6 border border-[#163A2E]/10 shadow-sm rounded-[24px]">
                <h3 class="font-bold text-base border-b border-gray-100 pb-3 mb-4 text-[#0E271E] flex items-center gap-2">
                    <i class="fa-solid fa-receipt text-[#C89B3C]"></i> سجل طلباتي (<?php echo count($user_orders); ?>)
                </h3>

                <?php if (empty($user_orders)): ?>
                    <div class="text-center text-[#5B6B65] py-14 text-xs">
                        <i class="fa-solid fa-bag-shopping text-4xl mb-3 block text-gray-300"></i>
                        لسه معملتش أي طلبات معانا.
                        <a href="shop.php" class="text-[#163A2E] font-bold block mt-2 underline">تصفح المتجر الآن</a>
                    </div>
                <?php else: ?>
                    <div class="space-y-3.5 max-h-[640px] overflow-y-auto pl-1">
                        <?php foreach ($user_orders as $ord): ?>
                            <div class="p-4 border border-[#163A2E]/8 bg-[#F4F7F4]/70 rounded-2xl space-y-2.5">
                                <div class="flex justify-between items-center text-xs">
                                    <div>
                                        <span class="font-bold text-[#0E271E]">طلب #<?php echo $ord['id']; ?></span>
                                        <span class="text-[#5B6B65] mr-2"><?php echo date('Y-m-d', strtotime($ord['created_at'])); ?></span>
                                    </div>
                                    <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold <?php echo $ord['status'] == 'ملغي' ? 'bg-red-50 text-red-700' : ($ord['status'] == 'تم التوصيل' ? 'bg-emerald-50 text-emerald-700' : 'bg-[#FFF8EB] text-[#8A6720]'); ?>">
                                        <?php echo htmlspecialchars($ord['status']); ?>
                                    </span>
                                </div>
                                <div class="bg-white p-3 rounded-xl border border-gray-100 text-[11px] text-[#42524C] whitespace-pre-line leading-relaxed">
                                    <?php echo htmlspecialchars(trim($ord['order_details'])); ?>
                                </div>
                                <div class="flex justify-between items-center text-xs pt-1">
                                    <div>
                                        <span class="text-[#5B6B65]">تقريبي:</span>
                                        <span class="font-extrabold text-[#163A2E]"><?php echo htmlspecialchars($ord['total_price']); ?> <?php echo htmlspecialchars($ord['currency'] ?: ($settings['store_currency'] ?? 'ج.م')); ?></span>
                                    </div>
                                    <a href="track.php?view_id=<?php echo $ord['id']; ?>&search_query=<?php echo urlencode($ord['customer_phone']); ?>&track_submit=1" class="bg-[#163A2E] hover:bg-[#0E271E] text-white py-1.5 px-3.5 rounded-full text-[10px] font-bold transition inline-flex items-center gap-1">
                                        <i class="fa-solid fa-truck-fast"></i> تتبع الطلب
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
